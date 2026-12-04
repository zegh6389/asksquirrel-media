<?php

namespace App\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\Request;
use Exception;
use CodeIgniter\Database\ConnectionInterface;

use App\Models\AdminModel;
use App\Models\UserModel;
use App\Models\UsertreeModel;
use App\Models\TransactionModel;
use App\Models\TransactionusedModel;
use App\Models\UsergotreeModel;

class AdminController extends BaseController
{

    protected $db;

    public function __construct()
    {
        $this->db        = \Config\Database::connect();
        $this->slaveDB   = \Config\Database::connect('slave');       
        $this->userModel = new UserModel($this->slaveDB);     
        $this->adminModel= new AdminModel($this->db);
    }

    /**
     * GET /admin/users — clean paginated user list with search + filters.
     * Replaces the legacy new_users_list view; the old route still works.
     */
    public function users()
    {
        helper(['form', 'url']);
        $req        = $this->request;
        $search     = trim((string) $req->getGet('q'));
        $status     = (string) $req->getGet('status');      // active|freemium|inactive|blocked|''
        $role       = (string) $req->getGet('role');        // parent|child|''
        $planFilter = (string) $req->getGet('plan');        // numeric plan_id or ''
        $sort       = (string) ($req->getGet('sort') ?: 'u.userID');
        $dir        = strtolower((string) ($req->getGet('dir') ?: 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $page       = max(1, (int) ($req->getGet('page') ?: 1));
        $perPage    = 50;

        // Whitelist sort columns (qualified with table alias).
        $sortable = [
            'u.userID', 'u.username', 'u.firstname', 'u.email',
            'u.registered_at', 'u.marketing_exp', 'u.credit_point',
            'u.role', 'u.account_plan_id', 'mp.name',
        ];
        // Accept unqualified names from old bookmarks too.
        if (!in_array($sort, $sortable, true)) {
            $sort = in_array('u.' . $sort, $sortable, true) ? 'u.' . $sort : 'u.userID';
        }

        $now = time();

        // Global stat counters (one aggregate query — not filtered by current search).
        // Each row is counted in exactly one of: blocked / free_beta / freemium /
        // active_paid / expired. The "paid" signal is `lifetime_purchased_at IS
        // NOT NULL` (they bought Lift lifetime, $97 retail / $25 goe1u prelaunch)
        // OR an `active`/`trialing` row in sg_mlm_subscriptions (recurring tier
        // beyond Lift). This replaces the old `account_plan_id > 1` heuristic,
        // which mis-classified every paid goe1u/beta Lift purchaser as Free Beta
        // because Lift itself is plan_id=1.
        $stats = $this->slaveDB->query("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN u.isblock = 1 THEN 1 ELSE 0 END) AS blocked,
                SUM(CASE WHEN u.isblock = 0 AND u.isInactive = 0
                         AND (u.lifetime_purchased_at IS NOT NULL
                              OR EXISTS (
                                  SELECT 1 FROM sg_mlm_subscriptions s
                                  WHERE s.user_id = u.userID
                                    AND s.status IN ('active', 'trialing')
                              ))
                         THEN 1 ELSE 0 END) AS active_paid,
                SUM(CASE WHEN u.isblock = 0 AND u.isInactive = 0
                         AND u.lifetime_purchased_at IS NULL
                         AND NOT EXISTS (
                             SELECT 1 FROM sg_mlm_subscriptions s
                             WHERE s.user_id = u.userID
                               AND s.status IN ('active', 'trialing')
                         )
                         AND LOWER(COALESCE(u.src, '')) IN ('beta', 'goe1u')
                         THEN 1 ELSE 0 END) AS free_beta,
                SUM(CASE WHEN u.isblock = 0 AND u.isInactive = 0
                         AND u.lifetime_purchased_at IS NULL
                         AND NOT EXISTS (
                             SELECT 1 FROM sg_mlm_subscriptions s
                             WHERE s.user_id = u.userID
                               AND s.status IN ('active', 'trialing')
                         )
                         AND LOWER(COALESCE(u.src, '')) NOT IN ('beta', 'goe1u')
                         THEN 1 ELSE 0 END) AS freemium,
                SUM(CASE WHEN u.marketing_exp IS NOT NULL AND u.marketing_exp > 0
                         AND u.marketing_exp <= {$now} AND u.isInactive = 0 AND u.isblock = 0
                         AND u.lifetime_purchased_at IS NULL
                         AND NOT EXISTS (
                             SELECT 1 FROM sg_mlm_subscriptions s
                             WHERE s.user_id = u.userID
                               AND s.status IN ('active', 'trialing')
                         )
                         THEN 1 ELSE 0 END) AS expired
            FROM sg_users u
            WHERE u.role != 'child'
        ")->getRowArray() ?: [];
        $stats['free_total'] = (int) ($stats['freemium'] ?? 0) + (int) ($stats['free_beta'] ?? 0);

        // All plans for filter dropdown.
        $plans = $this->slaveDB->table('sg_mlm_plans')
            ->select('plan_id, name')
            ->where('is_active', 1)
            ->orderBy('sort_order', 'ASC')
            ->get()->getResultArray();

        // Main query — LEFT JOIN plans so users with no plan still appear.
        // - mp:  paid plan tier (account_plan_id, e.g. Lift)
        // - mpm: marketing_plan comp grant (e.g. Apex tier for beta/goe1u users
        //        in the launch window)
        // - sponsor: refID2x2 → owner of the user's matrix slot (display only)
        // active_sub_plan_id / active_sub_plan_name come from a correlated
        // subquery on sg_mlm_subscriptions because that table is the canonical
        // "is this user currently on a paid recurring tier" signal — the
        // sg_users.subscription_status column defaults to 'active' for every
        // row and is therefore not safe to filter on.
        //
        // PAID classification: `lifetime_purchased_at IS NOT NULL` OR
        // an active sg_mlm_subscriptions row. Both signals are surfaced into
        // the SELECT so the view can render badges without a second query.
        $activeSubPlanIdSql = "(SELECT s.plan_id FROM sg_mlm_subscriptions s
                                 WHERE s.user_id = u.userID
                                   AND s.status IN ('active', 'trialing')
                                 ORDER BY s.subscription_id DESC LIMIT 1)";
        $activeSubPlanNameSql = "(SELECT mp2.name FROM sg_mlm_subscriptions s2
                                   JOIN sg_mlm_plans mp2 ON mp2.plan_id = s2.plan_id
                                   WHERE s2.user_id = u.userID
                                     AND s2.status IN ('active', 'trialing')
                                   ORDER BY s2.subscription_id DESC LIMIT 1)";
        $b = $this->slaveDB->table('sg_users u')
            ->select("u.userID, u.username, u.firstname, u.lastname, u.email, u.mobile,
                      u.role, u.parent_id, u.is_parent_admin, u.marketing_plan, u.marketing_exp,
                      u.credit_point, u.account_plan_id, u.registered_at, u.free_trial_exp,
                      u.isInactive, u.isblock, u.customer_id_stripe, u.subscription_status, u.src,
                      u.refID2x2, u.lifetime_purchased_at,
                      (SELECT ssp.first_cycle_ends_at FROM sg_mlm_subscriptions ssp
                         WHERE ssp.user_id = u.userID AND ssp.status = 'trialing'
                         ORDER BY ssp.subscription_id DESC LIMIT 1) AS trial_ends_at,
                      mp.name  AS paid_plan_name,
                      mpm.name AS comp_grant_plan_name,
                      {$activeSubPlanIdSql}   AS active_sub_plan_id,
                      {$activeSubPlanNameSql} AS active_sub_plan_name,
                      sponsor.userID    AS sponsor_user_id,
                      sponsor.username  AS sponsor_username,
                      sponsor.firstname AS sponsor_firstname,
                      sponsor.lastname  AS sponsor_lastname", false)
            ->join('sg_mlm_plans mp',  'mp.plan_id = u.account_plan_id',  'left')
            ->join('sg_mlm_plans mpm', 'mpm.plan_id = u.marketing_plan',  'left')
            ->join('sg_users sponsor', 'sponsor.userID = u.refID2x2',     'left')
            ->where('u.role !=', 'child');

        // Reusable WHERE fragments for the new paid signal.
        $paidWhereSql = "(u.lifetime_purchased_at IS NOT NULL OR EXISTS (
            SELECT 1 FROM sg_mlm_subscriptions ssp
            WHERE ssp.user_id = u.userID AND ssp.status IN ('active', 'trialing')
        ))";
        $notPaidWhereSql = "(u.lifetime_purchased_at IS NULL AND NOT EXISTS (
            SELECT 1 FROM sg_mlm_subscriptions ssp
            WHERE ssp.user_id = u.userID AND ssp.status IN ('active', 'trialing')
        ))";

        if ($search !== '') {
            $b->groupStart()
              ->like('u.username',  $search)
              ->orLike('u.firstname', $search)
              ->orLike('u.lastname',  $search)
              ->orLike('u.email',     $search)
              ->orLike('u.mobile',    $search)
              ->orLike('u.userID',    $search)
              ->groupEnd();
        }
        if ($status === 'active') {
            // "Active (paid)" — Lift lifetime purchase OR an active recurring sub.
            $b->where($paidWhereSql, null, false)
              ->where('u.isblock', 0)
              ->where('u.isInactive', 0);
        } elseif ($status === 'freemium') {
            // Not paid, not a beta/goe1u early-adopter, not blocked/inactive.
            $b->where($notPaidWhereSql, null, false)
              ->where("LOWER(COALESCE(u.src, '')) NOT IN ('beta', 'goe1u')", null, false)
              ->where('u.isInactive', 0)
              ->where('u.isblock', 0);
        } elseif ($status === 'free_beta') {
            // beta/goe1u early-adopter who hasn't paid yet.
            $b->where("LOWER(COALESCE(u.src, '')) IN ('beta', 'goe1u')", null, false)
              ->where($notPaidWhereSql, null, false)
              ->where('u.isblock', 0)
              ->where('u.isInactive', 0);
        } elseif ($status === 'free') {
            // Combined "free" bucket on the stat card: freemium OR free_beta.
            $b->where('u.isblock', 0)
              ->where('u.isInactive', 0)
              ->where($notPaidWhereSql, null, false);
        } elseif ($status === 'inactive') {
            $b->where("(u.marketing_exp IS NOT NULL AND u.marketing_exp <= {$now}) OR u.isInactive = 1", null, false);
        } elseif ($status === 'blocked') {
            $b->where('u.isblock', 1);
        }
        if ($role === 'parent') {
            $b->where('u.role', 'parent');
        }
        if ($planFilter !== '') {
            if ($planFilter === '0') {
                $b->where('u.account_plan_id IS NULL', null, false);
            } elseif (ctype_digit($planFilter)) {
                $b->where('u.account_plan_id', (int) $planFilter);
            }
        }

        $total = (clone $b)->countAllResults(false);
        $rows  = $b->orderBy($sort, $dir)
                   ->limit($perPage, ($page - 1) * $perPage)
                   ->get()->getResultArray();

        return view('admin_new/layout', [
            'page_request'  => 'users',
            'page_title'    => 'Users',
            'users'         => $rows,
            'total_users'   => $total,
            'stats'         => $stats,
            'plans'         => $plans,
            'page'          => $page,
            'per_page'      => $perPage,
            'pages'         => max(1, (int) ceil($total / $perPage)),
            'q'             => $search,
            'status'        => $status,
            'role_filter'   => $role,
            'plan_filter'   => $planFilter,
            'sort'          => $sort,
            'dir'           => strtolower($dir),
            'flash_success' => session()->getFlashdata('success'),
            'flash_error'   => session()->getFlashdata('error'),
        ]);
    }

    /**
     * GET /admin/child-users — paginated list of role=child users with their
     * parent account and workspace access details.
     */
    public function childUsers()
    {
        $req     = $this->request;
        $search  = trim((string) $req->getGet('q'));
        $page    = max(1, (int) ($req->getGet('page') ?: 1));
        $perPage = 50;

        $b = $this->slaveDB->table('sg_users u')
            ->select("u.userID, u.username, u.firstname, u.lastname, u.email,
                      u.registered_at, u.isInactive, u.isblock, u.parent_id,
                      pu.username   AS parent_username,
                      pu.firstname  AS parent_firstname,
                      pu.lastname   AS parent_lastname,
                      pu.email      AS parent_email,
                      GROUP_CONCAT(DISTINCT sa.name ORDER BY sa.name SEPARATOR ', ') AS workspace_names,
                      GROUP_CONCAT(DISTINCT ua.sub_account_id ORDER BY ua.sub_account_id SEPARATOR ',') AS workspace_ids,
                      GROUP_CONCAT(DISTINCT ua.role ORDER BY ua.sub_account_id SEPARATOR ', ') AS workspace_roles", false)
            ->join('sg_users pu',        'pu.userID = u.parent_id',          'left')
            ->join('sg_user_access ua',  'ua.user_id = u.userID',            'left')
            ->join('sg_sub_accounts sa', 'sa.id = ua.sub_account_id',        'left')
            ->where('u.role', 'child')
            ->groupBy('u.userID');

        if ($search !== '') {
            $b->groupStart()
              ->like('u.username',  $search)
              ->orLike('u.firstname', $search)
              ->orLike('u.lastname',  $search)
              ->orLike('u.email',     $search)
              ->orLike('u.userID',    $search)
              ->groupEnd();
        }

        $total = (clone $b)->countAllResults(false);
        $rows  = $b->orderBy('u.userID', 'DESC')
                   ->limit($perPage, ($page - 1) * $perPage)
                   ->get()->getResultArray();

        return view('admin_new/layout', [
            'page_request'  => 'child_users',
            'page_title'    => 'Child Users',
            'users'         => $rows,
            'total_users'   => $total,
            'page'          => $page,
            'per_page'      => $perPage,
            'pages'         => max(1, (int) ceil($total / $perPage)),
            'q'             => $search,
            'flash_success' => session()->getFlashdata('success'),
            'flash_error'   => session()->getFlashdata('error'),
        ]);
    }

    /**
     * GET /admin/users/(:num)/login-as — start impersonation.
     *
     * Stashes admin context so we can restore on stop. Sets user-side
     * session keys exactly the way HomeNewController::new_loginAuth would
     * after a real login — every authGuard + subAccountAccess check passes.
     */
    public function loginAsUser($userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return redirect()->to('/admin/all-users')->with('error', 'Invalid user id.');
        }
        $session = session();
        if (!$session->get('isAdminLoggedIn')) {
            return redirect()->to('/admin/login');
        }

        $user = $this->slaveDB->table('sg_users')->where('userID', $userId)->get()->getRowArray();
        if (!$user) {
            return redirect()->to('/admin/all-users')->with('error', 'User not found.');
        }

        if (!empty($user['isblock'])) {
            return redirect()->to('/admin/all-users')->with('error', 'This account is blocked.');
        }
        $session->regenerate(true);
        $session->remove('credential_version');
        $session->set('authenticated_at_us', \App\Services\AuthenticatedSession::now());
        $session->set('user_id', $userId);
        // Stash admin context for the return trip.
        $session->set('impersonator_admin_id',       $session->get('adminUsername'));
        $session->set('impersonator_admin_firstname',$session->get('adminFirstname'));
        $session->set('impersonator_admin_lastname', $session->get('adminLastname'));
        $session->set('impersonator_started_at',     time());
        $session->set('is_impersonating',            true);

        // User-side session keys (mirrors HomeNewController login).
        $session->set('userID',          (int) $user['userID']);
        $session->set('username',        (string) $user['username']);
        $session->set('email',           (string) $user['email']);
        $session->set('isLoggedIn',      true);
        $session->set('user_role',       (string) ($user['role'] ?? 'parent'));
        $session->set('is_parent_admin', (int) ($user['is_parent_admin'] ?? 0) === 1);
        $session->set('parent_id',       $user['parent_id'] ? (int) $user['parent_id'] : null);
        $session->set('account_plan_id', $user['account_plan_id'] ?? null);
        $session->set('marketing_exp',   $user['marketing_exp']   ?? null);
        $session->set('marketing_plan',  $user['marketing_plan']  ?? null);

        log_message('info', "ADMIN IMPERSONATE: admin={$session->get('impersonator_admin_id')} → userID={$userId}");

        audit_log('admin.impersonate_started', [
            'category'    => 'admin',
            'user_id'     => (int) $userId,
            'target_type' => 'user',
            'target_id'   => (int) $userId,
            'payload'     => ['admin' => $session->get('impersonator_admin_id'), 'target_username' => $user['username'] ?? null],
        ]);

        return redirect()->to('/agent_builder/dashboard')
            ->with('success', 'Now logged in as ' . ($user['username'] ?? ('user #' . $userId)) . '.');
    }

    /**
     * GET /admin/stop-impersonating — restore admin session.
     */
    public function stopImpersonating()
    {
        $session = session();
        if (!$session->get('is_impersonating') || !$session->get('impersonator_admin_id')) {
            return redirect()->to('/admin/dashboard');
        }

        $impersonator = $session->get('impersonator_admin_id');
        $wasUserId    = $session->get('userID');
        log_message('info', "ADMIN IMPERSONATE END: admin={$impersonator} ← userID={$wasUserId}");

        audit_log('admin.impersonate_stopped', [
            'category'    => 'admin',
            'user_id'     => (int) $wasUserId,
            'target_type' => 'user',
            'target_id'   => (int) $wasUserId,
            'payload'     => ['admin' => $impersonator, 'duration_seconds' => max(0, time() - (int) $session->get('impersonator_started_at'))],
        ]);

        $session->regenerate(true);
        // Re-assert admin keys before nuking the user-side stash.
        $stashUser  = $session->get('impersonator_admin_id');
        $stashFirst = $session->get('impersonator_admin_firstname');
        $stashLast  = $session->get('impersonator_admin_lastname');

        foreach ([
            'userID','user_id','authenticated_at_us','user_email','username','email','isLoggedIn','user_role','is_parent_admin',
            'parent_id','account_plan_id','marketing_exp','marketing_plan',
            'active_sub_account_id','accessible_sub_account_ids','active_workspace_name',
            'is_impersonating','impersonator_started_at',
            'impersonator_admin_id','impersonator_admin_firstname','impersonator_admin_lastname',
        ] as $k) {
            $session->remove($k);
        }
        $session->set('isAdminLoggedIn', true);
        $session->set('adminUsername',   $stashUser);
        $session->set('adminFirstname',  $stashFirst);
        $session->set('adminLastname',   $stashLast);

        return redirect()->to('/admin/all-users')->with('success', 'Returned to admin session.');
    }

    public function login()
    {
        if (!$this->request->is('post')) {
            return view('admin_new/admin_login');
        }
        $username = $this->request->getPost('username');
        $password = $this->request->getPost('password');
        $otp = $this->request->getPost('otp');
        $failure = static fn () => redirect()->to(site_url('admin/login'))->with('error', 'Invalid sign-in details.');
        if (!is_string($username) || !is_string($password) || !is_string($otp)) {
            return $failure();
        }
        $throttle = service('throttler');
        if (!$throttle->check('admin_ip_' . md5($this->request->getIPAddress()), 20, 900)
            || !$throttle->check('admin_name_' . hash('sha256', strtolower(trim($username))), 8, 900)) {
            return $failure();
        }
        $admin = $this->db->table('admin')->where('username', $username)->get()->getRowArray();
        $passwords = new \App\Services\PasswordService();
        if (!$admin || (int) $admin['g_auth'] !== 1 || !$passwords->verify($password, $admin['password'])) {
            return $failure();
        }
        $step = \App\Services\Security\MfaService::matchingStep((string) $admin['secret_key'], $otp);
        if ($step === null) {
            return $failure();
        }
        $hash = $passwords->needsRehash($admin['password'], $password) ? $passwords->hash($password) : $admin['password'];
        $ok = $this->db->table('admin')->where('asid', $admin['asid'])->where('password', $admin['password'])
            ->where('secret_key', $admin['secret_key'])->where('g_auth', 1)->where('last_totp_step <', $step)
            ->update(['password' => $hash, 'last_totp_step' => $step, 'lastLogin' => time()]);
        if (!$ok || $this->db->affectedRows() !== 1) {
            return $failure();
        }
        $session = session();
        $session->remove(array_keys($session->get() ?? []));
        $session->regenerate(true);
        $admin['password'] = $hash;
        $session->set([
            'isAdminLoggedIn' => true, 'adminUsername' => $admin['username'], 'admin_id' => $admin['asid'],
            'adminFirstname' => $admin['firstname'], 'adminLastname' => $admin['lastname'],
            'admin_auth_stamp' => \App\Filters\AdminAuth::stamp($admin),
        ]);
        return redirect()->to(site_url('admin/mlm'));
    }

    public function dashboard()
    {
        $currentTime = time();

        // // // Query to get the total number of active users
        // $query1 = $this->slaveDB->query("SELECT COUNT(userID) as active_users_count FROM sg_users WHERE package25 = 1");
        // $activeUsersCount = $query1->getRow()->active_users_count ?? 0;;

        // // // Query to get the sum of packages for active users
        // //$query2 = $this->db->query("SELECT SUM(active_package) as total_packages_sum FROM sg_users WHERE marketing_exp > $currentTime");
        // $totalPackagesSum =0;// $query2->getRow()->total_packages_sum ?? 0;;

        // // Query to get the total number of users
        // $query3 = $this->slaveDB->query("SELECT COUNT(userID) as total_users_count FROM sg_users");
        // $totalUsersCount = $query3->getRow()->total_users_count ?? 0;;
        
        

        
        //  // Query to get the total number of users
        // $query25 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package25 = 1");
        // $totalUsersCount1 = $query25->getRow()->total_users_count ?? 0;;
        
        // // Query to get the total number of users
        // $query100 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package100 = 1");
        // $totalUsersCount2 = $query100->getRow()->total_users_count ?? 0;;
        
        // // Query to get the total number of users
        // $query500 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package500 = 1");
        // $totalUsersCount3 = $query500->getRow()->total_users_count ?? 0;;
        
        
        // $query1000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package1000 = 1");
        // $totalUsersCount4 = $query1000->getRow()->total_users_count ?? 0;;
        
        
        // $query4000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package4000 = 1");
        // $totalUsersCount5 = $query4000->getRow()->total_users_count ?? 0;;
        
        // $query8000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package8000 = 1");
        // $totalUsersCount6 = $query8000->getRow()->total_users_count ?? 0;;
        
        
        // $queryAI = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where aiprofit_status = 1");
        // $totalUsersCountAI = $queryAI->getRow()->total_users_count ?? 0;;


        // $query2x225 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where matrix25 = 1");
        // $totalUsersCount2x225 = $query2x225->getRow()->total_users_count ?? 0;;


        // $query2x2100 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where matrix100 = 1");
        // $totalUsersCount2x2100 = $query2x2100->getRow()->total_users_count ?? 0;;

        // $query2x2500 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where matrix500 = 1");
        // $totalUsersCount2x2500 = $query2x2500->getRow()->total_users_count ?? 0;;
       
        // $data['totalUsersCount1']=$totalUsersCount1;
        // $data['totalUsersCount2']=$totalUsersCount2;
        // $data['totalUsersCount3']=$totalUsersCount3;
        // $data['totalUsersCount4']=$totalUsersCount4;
        // $data['totalUsersCount5']=$totalUsersCount5;
        // $data['totalUsersCount6']=$totalUsersCount6;
        // $data['totalUsersCountAI']=$totalUsersCountAI;

        // $data['totalUsersCount2x225']=$totalUsersCount2x225;
        // $data['totalUsersCount2x2100']=$totalUsersCount2x2100;
        // $data['totalUsersCount2x2500']=$totalUsersCount2x2500;
        
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct3652x2= $query->getResultArray();
        // $data['ct365252x2']=@$ct3652x2[0]['ct'];
        
        
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct72x2= $query->getResultArray();
        // $data['ct725x2x2']=@$ct72x2[0]['ct'];
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct12x2= $query->getResultArray();
        // $data['ct1252x2']=@$ct12x2[0]['ct'];

        // //100 matri 2x2

        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct3652x2= $query->getResultArray();
        // $data['ct3651002x2']=@$ct3652x2[0]['ct'];
        
        
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct72x2= $query->getResultArray();
        // $data['ct7100x2x2']=@$ct72x2[0]['ct'];
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct12x2= $query->getResultArray();
        // $data['ct11002x2']=@$ct12x2[0]['ct'];



        // //500 matri 2x2

        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct3652x2= $query->getResultArray();
        // $data['ct3655002x2']=@$ct3652x2[0]['ct'];
        
        
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct72x2= $query->getResultArray();
        // $data['ct7500x2x2']=@$ct72x2[0]['ct'];
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF GoAgent %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct12x2= $query->getResultArray();
        // $data['ct15002x2']=@$ct12x2[0]['ct'];
      
        


        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        
        // $data['ct365']=@$ct365[0]['ct'];
        
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct7']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct1']=@$ct1[0]['ct'];

        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        // $data['ct36510']=@$ct365[0]['ct'];
        
        // $days=30;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct30= $query->getResultArray();
        // $data['ct3010']=@$ct30[0]['ct'];
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct710']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";

       

        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct110']=@$ct1[0]['ct'];
        
        
        
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        // $data['ct36525']=@$ct365[0]['ct'];
        
     
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct725']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct125']=@$ct1[0]['ct'];
        
        
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        // $data['ct365100']=@$ct365[0]['ct'];
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct7100']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct1100']=@$ct1[0]['ct'];
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        // $data['ct365500']=@$ct365[0]['ct'];
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct7500']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct1500']=@$ct1[0]['ct'];
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        // $data['ct3651000']=@$ct365[0]['ct'];
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct71000']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct11000']=@$ct1[0]['ct'];
        
        
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct365= $query->getResultArray();
        // $data['ct3654000']=@$ct365[0]['ct'];
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct7= $query->getResultArray();
        // $data['ct74000']=@$ct7[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ct1= $query->getResultArray();
        // $data['ct14000']=@$ct1[0]['ct'];

 
        // $days=365;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF AI Profit System%'  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ctai= $query->getResultArray();
        // $data['ct365AI']=@$ctai[0]['ct'];
        
        // $days=7;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF AI Profit System%'  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ctai= $query->getResultArray();
        // $data['ct7AI']=@$ctai[0]['ct'];
        
        // $days=1;
        // $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF AI Profit System%'  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        // $query = $this->slaveDB->query($sql, [$days]);
        // $ctai= $query->getResultArray();
        // $data['ct1AI']=@$ctai[0]['ct'];


        $statsRow = $this->slaveDB->query("
            SELECT
                COUNT(*) AS total_users,
                SUM(CASE WHEN marketing_exp > UNIX_TIMESTAMP() THEN 1 ELSE 0 END) AS active_users,
                SUM(CASE WHEN marketing_plan > 0 THEN 1 ELSE 0 END) AS paid_users
            FROM sg_users
        ")->getRow();

        $agentsCount = (int) ($this->slaveDB->query("SELECT COUNT(*) AS c FROM sg_agents")->getRow()->c ?? 0);
        $convsCount  = (int) ($this->slaveDB->query("SELECT COUNT(*) AS c FROM sg_conversations")->getRow()->c ?? 0);

        $recentBilling = $this->slaveDB->query("
            SELECT be.event_type, be.amount_cents, be.occurred_at,
                   u.username, u.email, u.userID
            FROM sg_mlm_billing_events be
            JOIN sg_users u ON u.userID = be.user_id
            ORDER BY be.occurred_at DESC
            LIMIT 10
        ")->getResult();

        $usersQuery = $this->slaveDB->query("SELECT * FROM sg_users ORDER BY userID DESC LIMIT 5");
        $users = $usersQuery->getResult();

        $data['totalUsersCount']  = (int) ($statsRow->total_users  ?? 0);
        $data['activeUsersCount'] = (int) ($statsRow->active_users ?? 0);
        $data['paidUsersCount']   = (int) ($statsRow->paid_users   ?? 0);
        $data['agentsCount']      = $agentsCount;
        $data['convsCount']       = $convsCount;
        $data['purchases']        = $recentBilling;
        $data['users']            = $users;
        $data['totalPackagesSum'] = 0;

        $data['totalUsersCount1'] = 0;
        $data['totalUsersCount2'] = 0;
        $data['totalUsersCount3'] = 0;
        $data['totalUsersCount4'] = 0;
        $data['totalUsersCount5'] = 0;
        $data['totalUsersCount6'] = 0;
        $data['totalUsersCountAI'] = 0;
        $data['totalUsersCount2x225'] = 0;
        $data['totalUsersCount2x2100'] = 0;
        $data['totalUsersCount2x2500'] = 0;

        $data['page_request'] = 'dashboard';
        return view('admin_new/dashboard', $data);

    }

    public function new_users_list()
    {
        $req    = $this->request;
        $page   = max(1, (int) ($req->getGet('page') ?: 1));
        $act    = (string) ($req->getGet('act') ?: '');
        $perPage = 10;
        $offset  = ($page - 1) * $perPage;

        $db = $this->slaveDB;
        $cols = 'userID, refID, orgRefID, email, username, firstname, lastname, marketing_plan';

        if ($req->getMethod() === 'post') {
            $search  = trim((string) ($req->getPost('search') ?: ''));
            $soption = (string) ($req->getPost('soption') ?: '2');

            if ($soption === '1') {
                $uid = (int) $search;
                $actWhere = $act === 'free'  ? ' AND marketing_plan = 0'
                          : ($act === 'paid' ? ' AND marketing_plan > 0' : '');
                $sql           = "SELECT {$cols} FROM sg_users WHERE userID = ? {$actWhere} ORDER BY userID DESC LIMIT ?,?";
                $sqlTotalCount = "SELECT COUNT(userID) AS tatalacount FROM sg_users WHERE userID = ? {$actWhere}";
                $rows  = $db->query($sql, [$uid, $offset, $perPage])->getResult();
                $total = (int) $db->query($sqlTotalCount, [$uid])->getRow()->tatalacount;
            } elseif ($soption === '3') {
                $actWhere = $act === 'free'  ? ' AND marketing_plan = 0'
                          : ($act === 'paid' ? ' AND marketing_plan > 0' : '');
                $sql           = "SELECT {$cols} FROM sg_users WHERE email = ? {$actWhere} ORDER BY userID DESC LIMIT ?,?";
                $sqlTotalCount = "SELECT COUNT(userID) AS tatalacount FROM sg_users WHERE email = ? {$actWhere}";
                $rows  = $db->query($sql, [$search, $offset, $perPage])->getResult();
                $total = (int) $db->query($sqlTotalCount, [$search])->getRow()->tatalacount;
            } else {
                // soption 2 = username (default)
                $actWhere = $act === 'free'  ? ' AND marketing_plan = 0'
                          : ($act === 'paid' ? ' AND marketing_plan > 0' : '');
                $sql           = "SELECT {$cols} FROM sg_users WHERE username = ? {$actWhere} ORDER BY userID DESC LIMIT ?,?";
                $sqlTotalCount = "SELECT COUNT(userID) AS tatalacount FROM sg_users WHERE username = ? {$actWhere}";
                $rows  = $db->query($sql, [$search, $offset, $perPage])->getResult();
                $total = (int) $db->query($sqlTotalCount, [$search])->getRow()->tatalacount;
            }
        } else {
            $actWhere = $act === 'free'  ? ' WHERE marketing_plan = 0'
                      : ($act === 'paid' ? ' WHERE marketing_plan > 0' : '');
            $sql           = "SELECT {$cols} FROM sg_users {$actWhere} ORDER BY userID DESC LIMIT ?,?";
            $sqlTotalCount = "SELECT COUNT(userID) AS tatalacount FROM sg_users {$actWhere}";
            $rows  = $db->query($sql, [$offset, $perPage])->getResult();
            $total = (int) $db->query($sqlTotalCount)->getRow()->tatalacount;
        }

        return view('admin_new/layout', [
            'users'        => $rows,
            'count'        => ceil($total / $perPage),
            'page'         => $page,
            'menu'         => 'Users List',
            'page_request' => 'user_list',
        ]);
    }
    

    public function transaction_list() 
    {
        
        $str=@$_GET['str'];
        //$sql = "SELECT userID,purTime,details,amount FROM sg_purches_history  WHERE `details` LIKE '%ACTIVATION OF PRODUCT%'";
        $sql = "SELECT userID,purTime,details,amount FROM `sg_purches_history` WHERE `details` NOT LIKE '%Confirmation%' ORDER BY `purTime` DESC, `phID` DESC limit 300";
        if($str=='all')
        {
            
            $sql = "SELECT userID,purTime,details,amount  FROM `sg_purches_history` WHERE `details` LIKE '%ACTIVATION OF PRODUCT%' or `details` LIKE '%Matrix cycle completed%' ORDER BY `purTime` DESC, `phID` DESC";
        }
        if($str=='commission')
        {
            $sql = "SELECT userID,purTime,details,amount FROM `sg_purches_history` WHERE `type` LIKE '%110%' ORDER BY `purTime` DESC, `phID` DESC";
        }
        if($str=='Confirmation')
        {
            $sql = "SELECT userID,purTime,details,amount FROM `sg_purches_history` WHERE `details` LIKE '%Confirmation%' ORDER BY `purTime` DESC, `phID` DESC";
        }
        
        
        $query = $this->slaveDB->query($sql);
        $rsQ = $query->getResult();
        $data['purInfo']  = json_decode(json_encode($rsQ), true);
        $data['menu']     = 'All Transactions';
        
        $data['page_request']='transaction_list';
        return view('admin/dashboard',$data);
    }
    public function payments_recv() 
    {
        
        $str=@$_GET['str'];
        $sql = "SELECT * FROM sg_used_transaction_ids ";
       
        
        
        $query = $this->slaveDB->query($sql);
        $rsQ = $query->getResult();
        $data['purInfo']  = json_decode(json_encode($rsQ), true);
        $data['menu']     = 'All Transactions';
        
        $data['page_request']='payments_recv';
        return view('admin/dashboard',$data);
    }
    public function commissions() 
    {
                
        $sql = "SELECT * FROM sg_cc_payments";
        $query = $this->slaveDB->query($sql);
        $rsQ = $query->getResult();
        $data['purInfo']  = json_decode(json_encode($rsQ), true);
        $data['menu']     = 'All Commissions';
        
        $data['page_request']='cc_payments';
        return view('admin/dashboard',$data);
    }
    public function free_report() 
    {
         
        $sql = "SELECT * FROM sg_purches_history where type = 151";
        $query = $this->slaveDB->query($sql);
        $rsQ = $query->getResult();
        $data['purInfo']  = json_decode(json_encode($rsQ), true);
        $data['menu']     = 'All Transactions';
        
        $data['page_request']='free_report';
        return view('admin/dashboard',$data);
    }
    public function users_list()
    {
       
    
        $where = NULL;
        $where = array(
            'userID != ' => 0
        );
        if($_GET && $_GET['act']=='free')
        {
           $where = array(
            'package25' => 0
            ); 
        }
        if($_GET && $_GET['act']=='paid')
        {
           $where = array(
            'package25' => 1
            ); 
        }
        $data['users'] = $this->userModel->where($where)->orderBy('userID', 'DESC')->findAll();
        $data['menu'] = 'Users List';
        $data['page_request']='users';
        return view('admin/dashboard',$data);
    }
    public function admin_profile(){
        $adminID=$id=session()->get('adminId');
        $query = $this->slaveDB->query('SELECT * FROM sg_admin where asid = '.$_SESSION['adminId']);
        $data['admin'] = $query->getResult();
        $data['page_request']='admin_profile';
        return view('admin/dashboard',$data);
    }
    
    
    public function admin_store()
    {
        $adminModel          = new AdminModel($this->db);
        $adminID=$id=session()->get('adminId');
        if($_POST) {
            
            $rules = [
                'firstname' => 'required|min_length[3]',
                'lastname'  => 'required|min_length[3]',
                'adminEmail' => 'required|valid_email',
                'phone'     => 'required|min_length[10]',
                'profile'   => 'is_image[profile]|max_size[profile,2048]|mime_in[profile,image/jpg,image/jpeg,image/png]',
            ];

            if ($this->validate($rules)) {
                $data = [
                    'firstname' => $this->request->getPost('firstname'),
                    'lastname'  => $this->request->getPost('lastname'),
                    'adminEmail' => $this->request->getPost('adminEmail'),
                    'phone'     => $this->request->getPost('phone'),
                ];

                $profile = $this->request->getFile('profile');
                if ($profile && $profile->isValid() && !$profile->hasMoved()) {
                    $profileName = $profile->getRandomName();
                  //  echo WRITEPATH . 'uploads', $profileName;
                  // echo $profile->move(WRITEPATH . 'uploads/', $profileName);
                   $profile->move(FCPATH . 'public/admin/dist/img/', $profileName);  
                    $data['profile'] = $profileName;
                }
                $adminModel->update($id, $data);
    
                return redirect()->to('/admin/admin_profile')->with('success', 'Admin info updated successfully.');
            } else {
                $data['validation'] = $this->validator;
                
            }
            
        }
        else{
            echo 0;
        }
        $query = $this->slaveDB->query('SELECT * FROM sg_admin where asid = '.$_SESSION['adminId']);
                $data['admin'] = $query->getResult();
                $data['page_request']='admin_profile';
                return view('admin/dashboard',$data);
    }   
     
    
    
    public function index()

    {
        $currentTime = time();

        // Query to get the total number of active users
        $query1 = $this->slaveDB->query("SELECT COUNT(*) as active_users_count FROM sg_users WHERE marketing_exp > $currentTime AND marketing_plan > 0");
        $activeUsersCount = $query1->getRow()->active_users_count ?? 0;;

        // Query to get the sum of packages for active users
        $query2 = $this->slaveDB->query("SELECT SUM(marketing_plan) as total_packages_sum FROM sg_users WHERE marketing_exp > $currentTime");
        $totalPackagesSum = $query2->getRow()->total_packages_sum ?? 0;;

        // Query to get the total number of users
        $query3 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users");
        $totalUsersCount = $query3->getRow()->total_users_count ?? 0;;
       // exit;
       
       // Query to get the total number of users
        $query25 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package25 = 1");
        echo $totalUsersCount1 = $query25->getRow()->total_users_count ?? 0;;
        exit();
        // Query to get the total number of users
        $query100 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package100 = 1");
        $totalUsersCount2 = $query100->getRow()->total_users_count ?? 0;;
        
        // Query to get the total number of users
        $query500 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package500 = 1");
        $totalUsersCount3 = $query500->getRow()->total_users_count ?? 0;;
        
        
        $query1000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package1000 = 1");
        $totalUsersCount4 = $query1000->getRow()->total_users_count ?? 0;;
        
        
        $query4000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package4000 = 1");
        $totalUsersCount5 = $query4000->getRow()->total_users_count ?? 0;;
        
        $query8000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package8000 = 1");
        $totalUsersCount6 = $query8000->getRow()->total_users_count ?? 0;;
       
           $data['totalUsersCount1']=$totalUsersCount1;
           $data['totalUsersCount2']=$totalUsersCount2;
           $data['totalUsersCount3']=$totalUsersCount3;
           $data['totalUsersCount4']=$totalUsersCount4;
           $data['totalUsersCount5']=$totalUsersCount5;
           $data['totalUsersCount6']=$totalUsersCount6;
       print_r($data);
       
       
        $data['activeUsersCount']=$activeUsersCount;
        $data['totalPackagesSum']=$totalPackagesSum;
        $data['totalUsersCount']=$totalUsersCount;

        $data['page_request']='dashboard';
        return view('admin/dashboard',$data);

    }
    public function logout()
    {
        (new \App\Services\RememberMeService())->clear();
        session()->destroy();

        return redirect()->to('/admin/login');
    }
    
    public function list_user()
    {
        
        
        
        $query = $this->slaveDB->query('SELECT * FROM sg_users');
        $data['users'] = $query->getResult();
        $data['page_request']='userlist';
        return view('admin/dashboard',$data);
    }
    public function list_txns()
    {
        $query = $this->slaveDB->query('SELECT * FROM sg_purches_history');
        $data['users'] = $query->getResult();
        $data['title']='All Transactions';
        $data['page_request']='purches_history';
        return view('admin/dashboard',$data);
    }
    public function user_transactions()
    {
        $userID=$_GET['userid'];
        $query = $this->slaveDB->query('SELECT * FROM sg_purches_history where userID = '.$userID);
        $data['users'] = $query->getResult();
        
        $userID=$_GET['userid'];
        $query = $this->slaveDB->query('SELECT * FROM sg_point_history where userID = '.$userID);
        $data['points'] = $query->getResult();
        
        $data['title']='User Transactions';
        $data['page_request']='purches_history';
        return view('admin/dashboard',$data);
    }


   function activate_user_tree($userID,$username,$refID,$package,$txn)
    {
        $packagex="package".$package;
        $txnModel = new TransactionModel();              
        
        $data=null;                                
        
        $usermodel = new UserModel($this->db);
        $usertreemodel = new UsertreeModel($this->db);
        $refIDx=$OrefID=$usertreemodel->getActiveSponsor($refID,$package);
        //$usertreemodel->addUserToTree($userID,$username,$refIDx,$package);
        
        
        
        
        
        $usertreemodel->placeUserInTree($refIDx, $userID,$username, $package);//exit(0);
        $transactionID=$txn;
        $payU=$usertreemodel->getPayline($userID,$package,1);
        $this->db->query("UPDATE sg_users SET $packagex  = 1 WHERE userID = $userID  limit 1");
        $amountBtc=$usermodel->usd_to_btc($package);
        if(!isset($payU) || @$payU!=0 )
        {
            if($usertreemodel->getPaylineCount($payU,$package, 1))
            {
                        $userdata=$usermodel->getUserdata($payU);
                        //print_r($userdata);
                        //echo $userdata['autorenew']==0;exit(0);
                        if($userdata['autorenew']=='ram'){
                            $payUsername=$usermodel->getUsername($payU);
                            $txnModel = new TransactionModel();
                            $data=null;
                            $data = [
                                'userID'          => $payU,
                                'purTime'     => time(),
                                'details'      => 'Matrix cycle completed:'.$username.' $'.$package.' ' ,
                                'amount'         => $package,
                                'type'         => 110,
                                'platform'      => 'PC',
                                'txID'         => $transactionID,
                            ];
                            $txnModel->save($data);
                            $row=$usertreemodel->getpaylinesp($userdata['userID'],$package,1);
                            $downline_string = json_encode($row);
                            $this->db->query("UPDATE sg_tree SET status  = 0, isComplete  = 1 , tree ='".$downline_string."' WHERE package = $package and userID = ".$payU."  limit 1");
                        }
                        else{
                            $paySP=$usertreemodel->getPayline($payU,$package,1);
                            //print_r($userdata); exit;
                            $txnModel = new TransactionModel();
                            $data=null;
                            $data = [
                                'userID'          => $payU,
                                'purTime'     => time(),
                                'details'      => 'Matrix cycle completed:'.$username.' $'.$package.' Commission used to autorenew ' ,
                                'amount'         => $package,
                                'type'         => 110,
                                'platform'      => 'PC',
                                'txID'         => $transactionID,
                            ];
                            $txnModel->save($data);
                            
                            
                            $points=$usermodel->getPoints($package);
                            $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$payU."  limit 1");
                                                                
                            
                            $builder = $this->db->table('sg_point_history');
                            $testC = [
                                'userID'   => $payU,
                                'points'   =>$points,
                                'details' => 'Points earned for Matrix Cycle On User : '.$username,
                                'insTIme' => time(),
                            ];
                            $inserted = $builder->insert($testC);
                            
                            
                            
                        
                            $refIDx=$userdata['orgRefID'];
                            $row=$usertreemodel->getpaylinesp($userdata['userID'],$package,1);
                            $downline_string = json_encode($row);
                            $this->db->query("UPDATE sg_tree SET status  = 0,isComplete  = 1 , tree ='".$downline_string."' WHERE status = 1 and package = $package and userID = ".$payU."  limit 1");
                            
                            // $usertreemodel->addUserToTree($payU,$userdata['username'],$refIDx,$package);
                            $usertreemodel->placeUserInTree($refIDx, $payU,$userdata['username'], $package);
                            $this->getRecCom($refIDx,$package,$transactionID,$userdata['username'],$amountBtc);
                            
                            
                            
                            /*
                            $refIDx=$usertreemodel->getActiveSponsor($userdata['orgRefID'],$package);
                            $row=$usertreemodel->getDownlineTillPayline($userdata['userID'],$package,1);
                            $downline_string = json_encode($row);
                            $db->query("UPDATE sg_tree SET status  = 0,isComplete  = 1 , tree ='".$downline_string."' WHERE package = $package and userID = ".$userdata['userID']."  limit 1");
                            $usertreemodel->addUserToTree($userdata['userID'],$userdata['username'],$refIDx,$package);
                            */
                        }
            }else{
                        
                        $downline=$usertreemodel->getpaylinesp($payU,$package);
                            
                            $array =($downline['level3']);
                            print_r($downline['level3']);
                            $filtered_array = array_filter($array, function($value) {
                                return $value !== 0;
                            });
                            echo count($filtered_array);
                            
                            $count = $usertreemodel->countTreeIDs($payU,$package);
                        if($count>0 && count($filtered_array) == 2)
                        {
                            
                            $percent=0.10;$comm=0.90;
                                if($package>3999){ $percent=0.05;$comm=0.95;}
                                if($package==10){ $percent=0.25;$comm=0.75;}
                                $txnModel = new TransactionModel();
                                $data=null;
                                $data = [
                                    'userID'          => $payU,
                                    'purTime'     => time(),
                                    'details'      => 'A Payline commission earned user:'.$username.' $'.$package.' ' ,
                                    'amount'         => $package*$comm,
                                    'type'         => 110,
                                    'platform'      => 'PC',
                                    'txID'         => $transactionID,
                                ];
                                $txnModel->save($data);
                                $testX=null;
                                    $builder = $this->db->table('sg_testx');
                                    $testX = [
                                        'userID'   => $payU,
                                        'amount'   =>$amountBtc*$comm,
                                        'rcv_txn' => $transactionID,
                                        'purpose' => $data['details'],
                                        'rcvTIme' => time(),
                                        'package'=> $package,
                                    ];
                                $inserted = $builder->insert($testX);
                                
                            
                                $data=null;
                                $data = [
                                    'userID'          => $payU,
                                    'purTime'     => time(),
                                    'details'      => 'Admin Fees deducted for Matrix Renewal ' ,
                                    'amount'         => $package*$percent,
                                    'type'         => 110,
                                    'platform'      => 'PC',
                                    'txID'         => $transactionID,
                                ];
                                $txnModel->save($data);
                                
                                $user=$usermodel->getUsername($payU);
                                $data=null;
                                $data = [
                                    'userID'          => 1,
                                    'purTime'     => time(),
                                    'details'      => 'Admin Fees Earned for Matrix Renewal  '.$user ,
                                    'amount'         => $package*$percent,
                                    'type'         => 110,
                                    'platform'      => 'PC',
                                    'txID'         => $transactionID,
                                ];
                                $txnModel->save($data);
                                $testX=null;
                                    $builder = $this->db->table('sg_testx');
                                    $testX = [
                                        'userID'   => 1,
                                        'amount'   =>$amountBtc*$percent,
                                        'rcv_txn' => $transactionID,
                                        'purpose' => 'Admin Fees Earned for Matrix Renewal  '.$user ,
                                        'rcvTIme' => time(),
                                        'package'=> $package,
                                    ];
                                $inserted = $builder->insert($testX);
                                
                    
                                
                            
                        }
                        else{
                            
                            
                            $txnModel = new TransactionModel();
                            $data=null;
                            $data = [
                                'userID'          => $payU,
                                'purTime'     => time(),
                                'details'      => 'P Payline commission earned user:'.$username.' $'.$package.' ' ,
                                'amount'         => $package,
                                'type'         => 110,
                                'platform'      => 'PC',
                                'txID'         => $transactionID,
                            ];
                            $testX=null;
                                $builder = $this->db->table('sg_testx');
                                $testX = [
                                    'userID'   => $payU,
                                    'amount'   =>$amountBtc,
                                    'rcv_txn' => $transactionID,
                                    'purpose' => $data['details'],
                                    'rcvTIme' => time(),
                                    'package'=> $package,
                                ];
                            $inserted = $builder->insert($testX);
                            $txnModel->save($data);
                            
                
                            
                            
                        }
                        //exit(0);
            }
        }
        $points=$usermodel->getPoints($package);
        $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$OrefID."  limit 1");
        $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$userID."  limit 1");                                     
        
        $builder = $this->db->table('sg_point_history');
        $testP = [
            'userID'   => $OrefID,
            'points'   =>$points,
            'details' => 'Points earned for user '.$username,
            'insTIme' => time(),
        ];
        $inserted = $builder->insert($testP);
        
        $builder = $this->db->table('sg_point_history');$testP=null;
        $testP = [
            'userID'   => $userID,
            'points'   =>$points,
            'details' => 'Points earned for Activation $'.$package,
            'insTIme' => time(),
        ];
        $inserted = $builder->insert($testP);
        
        
        $uprefID=$usermodel->getReforgID($OrefID);
        $points=$usermodel->getPointspayu($package);
        
        $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$uprefID."  limit 1");                                     
        
        $builder = $this->db->table('sg_point_history');$testP=null;
        $testP = [
            'userID'   => $uprefID,
            'points'   =>$points,
            'details' => 'Points earned for user indirect referral '.$username,
            'insTIme' => time(),
        ];
        $inserted = $builder->insert($testP);
    }
    
    public function getRecCom($ref1,$package,$transactionID,$username,$amBTC)
    {           $amountBtc=$amBTC;                
                $usermodel = new UserModel();
                $usertreemodel = new UsertreeModel();
                $txnModel = new TransactionModel();
                $usertreemodel->getPaylineCountPostion($ref1,$package, 1);
                $row=$usertreemodel->getpaylinesp($ref1,$package);
                $nonZeroCount = count(array_filter($row['level3'], function($value) {
                    return $value != 0;
                }));
                if($nonZeroCount==8)
                {
                    $downline_string = json_encode($row);
                    $r1=$usermodel->getUserdata($ref1);
                    $this->db->query("UPDATE sg_tree SET status  = 0,isComplete  = 1 , tree ='".$downline_string."' WHERE status = 1 and package = $package and userID = ".$ref1."  limit 1");
                    //$usertreemodel->addUserToTree($ref1,$r1['username'],$r1['orgRefID'],$package); 
                    echo '<br>';
                    echo $usertreemodel->placeUserInTree($r1['orgRefID'], $ref1,$r1['username'], $package);//exit(0);
                    $data=null;
                    $data = [
                        'userID'          => $ref1,
                        'purTime'     => time(),
                        'details'      => 'Matrix X cycle completed:'.$username.' $'.$package.' Commission used to autorenew 2 ' ,
                        'amount'         => $package,
                        'type'         => 110,
                        'platform'      => 'PC',
                        'txID'         => $transactionID,
                    ];
                    $points=$usermodel->getPoints($package);
                     $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$ref1."  limit 1");
                                                                        
                                    $testC=null;
                                    $builder = $this->slaveDB->table('sg_point_history');
                                    $testC = [
                                        'userID'   => $ref1,
                                        'points'   =>$points,
                                        'details' => 'Matrix cycle completed autorenew 2 On User : '.$username,
                                        'insTIme' => time(),
                                    ];
                                    $inserted = $builder->insert($testC);
                    $txnModel->save($data);
                    //if($r1['orgRefID']!=1)
                    {
                        $this->getRecCom($r1['orgRefID'],$package,$transactionID,$r1['username'],$amBTC);
                    }
                    
                }
                else{       $dx='matrix completed c';
                            $usertreemodel->insetLog($ref1,$dx,$package);
                            $r1=$usermodel->getUserdata($ref1);
                            $userID=$usermodel->getuserID($username);
                            $paySP=$usertreemodel->getPayline($userID,$package,1);
                            $payU=$usertreemodel->getPayline($userID,$package,1);
                            
                            $downline=$usertreemodel->getpaylinesp($payU,$package);
                                    
                                    $array =($downline['level3']);
                                    //print_r($downline['level3']);
                                    $filtered_array = array_filter($array, function($value) {
                                        return $value !== 0;
                                    });
                                    //echo count($filtered_array);
                                    
                                    
                                    if(count($filtered_array) == 8)
                            {   
                                $dx='third sale executed';
                                $usertreemodel->insetLog($ref1,$dx,$package);
                                $downline_string = json_encode($downline);
                                //$r1=$usermodel->getUserdata($ref1);
                                $this->db->query("UPDATE sg_tree SET status  = 0,isComplete  = 1 , tree ='".$downline_string."' WHERE status = 1 and package = $package and userID = ".$paySP."  limit 1");
                                $userdata=$usermodel->getUserdata($payU);
                                $usertreemodel->placeUserInTree($userdata['orgRefID'], $paySP,$userdata['username'], $package);//exit(0);
                                
                                
                                $data=null;
                                $data = [
                                    'userID'          => $paySP,
                                    'purTime'     => time(),
                                    'details'      => 'Matrix AC cycle completed:'.$userdata['username'].' $'.$package.' Commission used to autorenew 3 ' ,
                                    'amount'         => $package,
                                    'type'         => 110,
                                    'platform'      => 'PC',
                                    'txID'         => $transactionID,
                                ];
                                $txnModel->save($data);
                                //if($r1['orgRefID']!=1)
                                {
                                    $this->getRecCom($userdata['orgRefID'],$package,$transactionID,$userdata['username'],$amBTC);
                                }
                                $points=$usermodel->getPoints($package);
                                $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$paySP."  limit 1");
                                                                        
                                    
                                    $builder = $this->db->table('sg_point_history');
                                    $testC = [
                                        'userID'   => $paySP,
                                        'points'   =>$points,
                                        'details' => 'Points earned for Matrix Cycle On User : '.$username,
                                        'insTIme' => time(),
                                    ];
                                    $inserted = $builder->insert($testC);
                                
                            }
                            else{
                                 $dx='matrix completed 1';
                            $usertreemodel->insetLog($ref1,$dx,$package);   
                                 $count = $usertreemodel->countTreeIDs($payU,$package);
                                if($count>0 && count($filtered_array) == 2)
                                {
                                        $percent=0.10;$comm=0.90;
                                        if($package==10){ $percent=0.25;$comm=0.75;}
                                        if($package>3999){ $percent=0.05;$comm=0.95;}
                                        $txnModel = new TransactionModel($this->db);
                                        $data=null;
                                        $data = [
                                            'userID'          => $payU,
                                            'purTime'     => time(),
                                            'details'      => 'A Payline commission earned user:'.$username.' $'.$package.' ' ,
                                            'amount'         => $package*$comm,
                                            'type'         => 110,
                                            'platform'      => 'PC',
                                            'txID'         => $transactionID,
                                        ];
                                        $txnModel->save($data);
                                        $testX=null;
                                            $builder = $this->db->table('sg_testx');
                                            $testX = [
                                                'userID'   => $payU,
                                                'amount'   =>$amountBtc*$comm,
                                                'rcv_txn' => $transactionID,
                                                'purpose' => $data['details'],
                                                'rcvTIme' => time(),
                                                'package'=> $package,
                                            ];
                                        $inserted = $builder->insert($testX);
                                        
                                    
                                        $data=null;
                                        $data = [
                                            'userID'          => $payU,
                                            'purTime'     => time(),
                                            'details'      => 'Admin Fees deducted for Matrix Renewal ' ,
                                            'amount'         => $package*$percent,
                                            'type'         => 110,
                                            'platform'      => 'PC',
                                            'txID'         => $transactionID,
                                        ];
                                        $txnModel->save($data);
                                        
                                        $user=$usermodel->getUsername($payU);
                                        $data=null;
                                        $data = [
                                            'userID'          => 1,
                                            'purTime'     => time(),
                                            'details'      => 'Admin Fees Earned for Matrix Renewal  '.$user ,
                                            'amount'         => $package*$percent,
                                            'type'         => 110,
                                            'platform'      => 'PC',
                                            'txID'         => $transactionID,
                                        ];
                                        $txnModel->save($data);
                                        
                                        
                                        
                                        
                                        $testX=null;
                                            $builder = $this->db->table('sg_testx');
                                            $testX = [
                                                'userID'   => 1,
                                                'amount'   =>$amountBtc*$percent,
                                                'rcv_txn' => $transactionID,
                                                'purpose' => 'Admin Fees Earned for Matrix Renewal  '.$user ,
                                                'rcvTIme' => time(),
                                                'package'=> $package,
                                            ];
                                        $inserted = $builder->insert($testX);
                                        
                                        
                                        
                                        
                                    
                                }
                                else{
                                    
                                    
                                    $txnModel = new TransactionModel($this->db);
                                    $data=null;
                                    $data = [
                                        'userID'          => $payU,
                                        'purTime'     => time(),
                                        'details'      => 'P Payline commission 2 earned user:'.$username.' $'.$package.' ' ,
                                        'amount'         => $package,
                                        'type'         => 110,
                                        'platform'      => 'PC',
                                        'txID'         => $transactionID,
                                    ];
                                    $testX=null;
                                        $builder = $this->db->table('sg_testx');
                                        $testX = [
                                            'userID'   => $payU,
                                            'amount'   =>$amountBtc,
                                            'rcv_txn' => $transactionID,
                                            'purpose' => $data['details'],
                                            'rcvTIme' => time(),
                                            'package'=> $package,
                                        ];
                                    $inserted = $builder->insert($testX);
                                    $txnModel->save($data);
                                    
                                    $points=$usermodel->getPointspayu($package);
                                        $this->db->query("UPDATE sg_users SET points  = points + $points WHERE userID = ".$payU."  limit 1");
                                                                     
                                        $testv=null;
                                        $builder = $this->db->table('sg_point_history');
                                        $testP = [
                                            'userID'   => $payU,
                                            'points'   =>$points,
                                            'details' => 'Points earned for PayCline user '.$username,
                                            'insTIme' => time(),
                                        ];
                                        $inserted = $builder->insert($testP);
                                    
                                }
                            
                            } 
                            
                            
                }
    }  
    
    public function view_user()
    {
        
        $query = $this->slaveDB->query('SELECT * FROM sg_users where userID='.$_GET['userid']);
        $user = $query->getResult();
        // Load the database        
        
        // Get the user ID from the GET parameter
        $userID = $this->request->getGet('userid');
        
        // Check if the form is submitted


         if ($this->request->getPost('activate_package')) {
            
              $package = $this->request->getPost('package_to_activate');
              $TXID = $this->request->getPost('txnhash');//.rand(999,9999999);
              $udata = $this->userModel->where('userID', $userID)->first();
           
            
            
                            $sqll ="SELECT userID FROM sg_used_transaction_ids WHERE userID = $userID and txnID = '$TXID'";
                            $queryy = $this->slaveDB->query($sqll);
                            $resultt=$queryy->getResult();

                             if ($queryy->resultID->num_rows > 0) {
                                 session()->setFlashdata('error', 'Hash Already Used');
                             }
                             else{
                                 $totalConf = 1;
                                 if($totalConf >= 1){ 

                                     $btcV= $this->userModel->usd_to_btc($package);
                                     
                                     $btc_value= $this->userModel->btc_value();                          
                                     $txnModelused = new TransactionusedModel($this->db);
                                      $ins = NULL;
                                      $ins['txnID'] = $TXID;
                                      $ins['amount'] = $btcV;
                                      $ins['userID'] = $_GET['userid'];
                                      $ins['purpose'] = 1;
                                      $ins['insTime'] = time();
                                      $ins['btc_value'] = $btc_value;
                                      $txnModelused->save($ins);
                                      $txnModel = new TransactionModel($this->db);
                                      
                                      $pay = NULL;
                                      $pay['userID']= $_GET['userid'];
                                      $pay['purTime']=time();
                                      $pay['details']="**ACTIVATION OF PRODUCT <b>" ;
                                      $pay['amount']=$package;
                                      $pay['type']=1;// type = product activation
                                      $txnModel->save($pay);
                                      
                                      $this->db->query("UPDATE sg_users SET package".$package."= 1 WHERE  userID = ".$userID."  limit 1");
                                      
                                      $this->activate_user_tree($userID,$udata['username'],$udata['orgRefID'],$package,$TXID);
                                      
                                         $ip=$this->get_client_ip();

                                         $username=@session()->get('adminUsername');
                                //print_r($user);exit(0);
                                         $details=$package.' Package Activated for this user '.$udata['username'].' using hash '.$TXID;
                                        
                                         $this->userModel->insert_admin_log($username, $details,$ip);
                                      
                                      
                                      session()->setFlashdata('success', 'Package Activated successfully.');
                                      
                                      
                                 }
                                 else{
                                    session()->setFlashdata('error', 'Hash Not Confirmed Yet');
                                 }
                             }
            
            
            //exit;
        }
        

         if ($this->request->getPost('activate_matrix')) {
            
              $package = $this->request->getPost('matrix_to_activate');
              $TXID = $this->request->getPost('txnhash');//.rand(999,9999999);
              $udata = $this->userModel->where('userID', $userID)->first();
           
            

                $sqll ="SELECT userID FROM sg_used_transaction_ids WHERE userID = $userID and txnID = '$TXID'";
                $queryy = $this->slaveDB->query($sqll);
                $resultt=$queryy->getResult();

                 if ($queryy->resultID->num_rows > 0) {
                     session()->setFlashdata('error', 'Hash Already Used');
                 }
                 else{
                     $totalConf = 1;
                     if($totalConf >= 1){ 

                         $btcV= $this->userModel->usd_to_btc($package);
                         
                         $btc_value= $this->userModel->btc_value();                          
                         $txnModelused = new TransactionusedModel($this->db);
                          $ins = NULL;
                          $ins['txnID'] = $TXID;
                          $ins['amount'] = $btcV;
                          $ins['userID'] = $_GET['userid'];
                          $ins['purpose'] = 1;
                          $ins['insTime'] = time();
                          $ins['btc_value'] = $btc_value;
                          $txnModelused->save($ins);
                          $txnModel = new TransactionModel($this->db);
                          
                          $pay = NULL;
                          $pay['userID']= $_GET['userid'];
                          $pay['purTime']=time();
                          $pay['details']="**ACTIVATION OF GoAgent <b>" ;
                          $pay['amount']=$package;
                          $pay['type']=999;// type = product activation
                          $txnModel->save($pay);
                          
                          $this->db->query("UPDATE sg_users SET matrix".$package."= 1 WHERE  userID = ".$userID."  limit 1");


                            $goTreemodel = new UsergotreeModel();

                            $refID =$udata['refID2x2'];
                            $username = $udata['username'];

                             $REFXID = $goTreemodel->getPaidSponsorForLevel($package,$refID,1);
                            
                             $spillOverIDs[] = $goTreemodel->getActiveUAID($REFXID,$package);

                             $randx = "TX_W_ID_".rand(999,9999999);

                        
                             $goTreemodel->insertIntoTree2x2($userID,$refID,$spillOverIDs,$username,$package,$userID,$randx);

                             $ip=$this->get_client_ip();

                             $username=@session()->get('adminUsername');
                    //print_r($user);exit(0);
                             $details=$package.' Matrix Activated for this user '.$udata['username'].' using hash '.$TXID;
                            
                             $this->userModel->insert_admin_log($username, $details,$ip);
                          
                          
                          session()->setFlashdata('success', 'Package Activated successfully.');
                          
                          
                     }
                     else{
                        session()->setFlashdata('error', 'Hash Not Confirmed Yet');
                     }
                 }
            
            
            //exit;
        }

         if ($this->request->getPost('activate_sub')) {
            
             
              $udata = $this->userModel->where('userID', $userID)->first();
           
            
                     $totalConf = 1;
                     if($totalConf >= 1){ 

                          
                          $time = time();
                          $thirtyDaysLater = $time + (30 * 24 * 60 * 60);
     
                           $this->db->query("UPDATE sg_users SET subExpire= $thirtyDaysLater  WHERE  userID = ".$userID."  limit 1");

                            $username=@session()->get('adminUsername');
                    //print_r($user);exit(0);
                            $details='Subscription updated for the user '.$udata['username'];

                            $ip=$this->get_client_ip();
                            
                             $this->userModel->insert_admin_log($username, $details,$ip);
                          
                          
                          session()->setFlashdata('success', 'Subscription Activated successfully.');
                          
                          
                     }
                     else{
                        session()->setFlashdata('error', 'Hash Not Confirmed Yet');
                     }
               
            
            //exit;
        }
        if ($this->request->getPost('update_sp')) {
            
            $sponsor="BitcoinKing";
            $spID=1002;
            $data['refID']=$sponsor;
            $data['orgRefID']=$spID;
            $builder = $this->db->table('sg_users');
            $builder->where('userID', $userID);
            $builder->update($data);

            $userModel = new UserModel($this->db);
            $ip=$this->get_client_ip();
            $username=@session()->get('adminUsername');
        
            $details=$user[0]->username.' : Sponsor Changed to BitcoinKing from '.$user[0]->refID.'  ';
                
            $userModel->insert_admin_log($username, $details,$ip);

            session()->setFlashdata('success', 'Sponsor updated successfully.');
            
            
            
            
        }

        
        if ($this->request->getPost('update_profile')) {
            // Retrieve form data
            $firstName = $this->request->getPost('firstname');
            $lastName = $this->request->getPost('lastname');
            $agent_id = $this->request->getPost('agent_id');
            $phone_id = $this->request->getPost('phone_id');
            
            // Validate form data
            if (!empty($userID) && !empty($firstName) && !empty($lastName)) {
                // Update the user record in the database
                $data = [
                    'firstname' => $firstName,
                    'lastname' => $lastName,
                    'agent_id' => $agent_id,
                    'phone_id' => $phone_id
                ];
                
                $builder = $this->db->table('sg_users');
                $builder->where('userID', $userID);
                $builder->update($data);

                 $userModel = new UserModel($this->db);
                 $ip=$this->get_client_ip();

                 $username=@session()->get('adminUsername');
        //print_r($user);exit(0);
                 $details='Name Changed '.$user[0]->username.' from '.$user[0]->firstname.' '.$user[0]->lastname.' to '.$firstName.' '.$lastName;
                
                 $userModel->insert_admin_log($username, $details,$ip);


                
                // Set a success message
                session()->setFlashdata('success', 'Profile updated successfully.');
            } else {
                // Set an error message
                session()->setFlashdata('error', 'Please fill in all fields.');
            }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }
        
        // Check if the form is submitted
        if ($this->request->getPost('update_package')) {
            // Retrieve form data
            $package = $this->request->getPost('package');
            if($package!=0){
                if($package>899)
                {
                    $to=strtotime("+365 days");
                    
                }
                else{
                    $to=strtotime("+30 days");
                }
                
                // Validate form data
                if (!empty($package)) {
                    // Update the user record in the database
                    $data = [
                        'active_package' => $package,
                        'marketing_exp' => $to
                    ];
                    
                    $builder = $this->db->table('sg_users');
                    $builder->where('userID', $userID);
                    $builder->update($data);
                    $userModel = new UserModel($this->db);
                    $packageName=$userModel->getPacakgeName($package);
                    $insTime=time();
                    $purpose='Activation Of Package <b>'.$packageName.'</b> By Admin';
                    $builder = $this->db->table('sg_purches_history');
                                 $dataX = [
                                'txID '    => rand(99,99999),
                                'amount'   => $package,
                                'userID'   => $userID,
                                'details'  => $purpose,
                                'purTime'  => $insTime,
                                'type'   => 401,
                                'paymethod' => '100',
                                ];
                                $builder->insert($dataX);
                    
                    $url = "https://www.alpha-apis.link/program";

                    $queryx = <<<GQL
                    mutation (\$input: Credit!) {
                    credit(input: \$input) {
                        code
                        success
                        message
                        result {
                        id
                        }
                    }
                    }
                    GQL;

                    $variables = [
                        "input" => [
                            "programid" => 736268,
                            "email" => $this->request->getPost('email'),
                            "units" => $package,
                            "currency" => "USD",
                            "comments" => "TSV"
                        ]
                    ];

                    $dataz = json_encode([
                        "query" => $queryx,
                        "variables" => $variables
                    ]);

                    $ch = curl_init($url);

                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, [
                        "Content-Type: application/json",
                        "x-api-key: e45f07013a92db89",
                        "x-secret: 3e45f07013a92db8",
                        "type: MEMBER"
                    ]);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $dataz);

                    $response = curl_exec($ch);
                    curl_close($ch);

                    //echo $response;
                    // Set a success message
                    session()->setFlashdata('success', 'Package updated successfully.');
                } else {
                    // Set an error message
                    session()->setFlashdata('error', 'Please fill in all fields.');
                }
            }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }
        
        if ($this->request->getPost('update_password')) {
            $password = $this->request->getPost('new_password');
            if ($userID && is_string($password) && !str_contains($password, "\0") && strlen($password) >= 8 && strlen($password) <= 255
                && (new \App\Services\PasswordService())->replace((int) $userID, $password)) {
                (new UserModel($this->db))->insert_admin_log(session()->get('adminUsername'),
                    'Password changed for user ' . (int) $userID, $this->get_client_ip());
                // Set a success message
                session()->setFlashdata('success', 'Password updated successfully.');
            } else {
                // Set an error message
                session()->setFlashdata('error', 'Please fill in Password field.');
            }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }
        
        
        if(@session()->get('adminUsername') == 'david' || @session()->get('adminUsername') == 'Lesliew' || @session()->get('adminUsername') == 'Maryo'  || @session()->get('adminUsername') == 'ram' || @session()->get('adminUsername') == 'natasha') { 


         if ($this->request->getPost('update_email')) {
            // Retrieve form data
            $email = $this->request->getPost('new_email');
            
            
            // Validate form data
            if (!empty($userID) && !empty($email)) {
                $email    = strtolower(trim((string) $email));
                $oldEmail = (is_array($user) && isset($user[0]->email)) ? strtolower((string) $user[0]->email) : '';

                // Guard rails: a malformed or duplicate address set here would
                // break sign-in and mail delivery for the user, and there is no
                // self-serve way for them to fix it.
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    session()->setFlashdata('error', 'Email not changed: that is not a valid address.');
                } elseif ($this->db->query('SELECT userID FROM sg_users WHERE LOWER(email) = ? AND userID <> ? LIMIT 1', [$email, (int) $userID])->getRowArray()) {
                    session()->setFlashdata('error', 'Email not changed: that address is already in use.');
                } else {
                    $this->db->table('sg_users')->where('userID', $userID)->update(['email' => $email]);

                    $userModel = new UserModel($this->db);
                    $ip = $this->get_client_ip();
                    $username = @session()->get('adminUsername');
                    $details = 'Email Changed ' . ($user[0]->username ?? '') . ' from ' . $oldEmail . ' to ' . $email;
                    $userModel->insert_admin_log($username, $details, $ip);

                    // Complete the security trail and tell the old address, the
                    // same way the self-serve flow does.
                    try {
                        (new \App\Services\Security\EmailChangeService())
                            ->recordAdminChange((int) $userID, $oldEmail, $email, (string) $username);
                    } catch (\Throwable $e) {
                        log_message('error', 'admin email change audit failed: ' . $e->getMessage());
                        // The address did change, but the trail/notices did not.
                        // Never report a clean success for a half-applied change.
                        session()->setFlashdata('warning', 'Email updated, but the audit trail or notices could not be completed. Check the pending change for this user.');
                    }

                    // Set a success message
                    session()->setFlashdata('success', 'Email updated successfully.');
                }
            } else {
                // Set an error message
                session()->setFlashdata('error', 'Please fill in the email field.');
            }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }
        

          if ($this->request->getPost('update_ai_link')) {
            // Retrieve form data
            $ai_link = $this->request->getPost('ai_link');
            
            
            // Validate form data
            if (!empty($userID) && !empty($ai_link)) {
                // Update the user record in the database
                $data = [
                    'ai_link' => $ai_link,
                   
                ];
                
                $builder = $this->db->table('sg_users');
                $builder->where('userID', $userID);
                $builder->update($data);


                 $userModel = new UserModel($this->db);
                 $ip=$this->get_client_ip();

                 $username=@session()->get('adminUsername');
        //print_r($user);exit(0);
                 $details='AI Link Added   '.$user[0]->username.' this '.$ai_link;
                
                 $userModel->insert_admin_log($username, $details,$ip);
                
                // Set a success message
                session()->setFlashdata('success', 'AI link updated successfully.');
            } else {
                // Set an error message
                session()->setFlashdata('error', 'Please fill in AI  field.');
            }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }

         if ($this->request->getPost('update_gauth')) {
            // Retrieve form data
            $gauth = $this->request->getPost('gauth');
            
            
            // Validate form data
            if (!empty($userID) && !empty($gauth)) {
                // Update the user record in the database
                $data = [
                    'secret_key' => '',
                    'isAuth' => 0
                ];
                
                
                $builder = $this->db->table('sg_users');
                $builder->where('userID', $userID);
                $builder->update($data);


                 $userModel = new UserModel($this->db);
                 $ip=$this->get_client_ip();

                 $username=@session()->get('adminUsername');
        //print_r($user);exit(0);
                 $details='Rest Gauth   '.$user[0]->username;
                
                 $userModel->insert_admin_log($username, $details,$ip);
                
                // Set a success message
                session()->setFlashdata('success', 'Gauth reset successfully.');
            } else {
                // Set an error message
                session()->setFlashdata('error', 'Please fill in Gauth.');
            }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }
        
        


        if ($this->request->getPost('update_bta')) {
            // Retrieve form data
            $password = $this->request->getPost('new_bta');

           // $old_bta = $this->request->getPost('old_bta');
            
            
            $userModel = new UserModel($this->db);
            $ip=$this->get_client_ip();

            $validaddr = XAPI_URL."xapi.php/?act=validate-".$password;
            $geturlval = $userModel->fetchUrl($validaddr);

            $jsondec = json_decode($geturlval);
            
            if($jsondec->isvalid =='1'){
            
            // Validate form data
            if (!empty($userID) && !empty($password)) {
                // Update the user record in the database
                $data = [
                    'bta_own' => $password
                ];
                
                $builder = $this->db->table('sg_users');
                $builder->where('userID', $userID);
                $builder->update($data);
                $username=@session()->get('adminUsername');
        //print_r($user);exit(0);
                 $details='Wallete changed for '.$user[0]->username.' from '.$user[0]->bta_own.' to '.$password;
                
                $userModel->insert_admin_log($username, $details,$ip);
                // Set a success message
                session()->setFlashdata('success', 'Wallet updated successfully.');
            } else {
                // Set an error message
                session()->setFlashdata('error', 'Please fill in Wallet field.');
            }
         }else{

            session()->setFlashdata('error', 'Invalid wallet Address.');
         }
            // Redirect back to the form page (or another page)
        //return redirect()->back();
        }
        if ($this->request->getPost('create_ghl')) {
                
            $userModel = new UserModel($this->db);

            $userModel->createGHLadmin($userID);
            

            
            
            $ip=$this->get_client_ip();
            $username=@session()->get('adminUsername');
    //print_r($user);exit(0);
             $details='Created GHL  Account for '.$user[0]->username;
            
            $userModel->insert_admin_log($username, $details,$ip);
            // Set a success message
            session()->setFlashdata('success', 'GHL Account crated successfully.');
        
     
     
    }
    
    }
    
    $query = $this->db->query('SELECT * FROM sg_users where userID='.$_GET['userid']);
    
      $data['users'] = $query->getResult();
        $data['page_request']='view_user';
        return view('admin/dashboard',$data);
        
    }
    function xget_appointment()
    {
        

        $curl = curl_init();
        
        curl_setopt_array($curl, [
          CURLOPT_URL => "https://services.leadconnectorhq.com/oauth/locationToken",
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_ENCODING => "",
          CURLOPT_MAXREDIRS => 10,
          CURLOPT_TIMEOUT => 30,
          CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
          CURLOPT_CUSTOMREQUEST => "POST",
          CURLOPT_POSTFIELDS => "companyId=DGA Systems&locationId=dPsmCycygMWkmaEQS1gY",
          CURLOPT_HTTPHEADER => [
            "Accept: application/json",
            "Authorization: Bearer 123",
            "Content-Type: application/x-www-form-urlencoded",
            "Version: 2021-07-28"
          ],
        ]);
        
        $response = curl_exec($curl);
        $err = curl_error($curl);
        
        curl_close($curl);
        
        if ($err) {
          echo "cURL Error #:" . $err;
        } else {
          echo $response;
        }
        exit;
        $curl = curl_init();
        
        curl_setopt_array($curl, [
          CURLOPT_URL => "https://services.leadconnectorhq.com/calendars/events/appointments/ocQHyuzHvysMo5N5VsXc",
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_ENCODING => "",
          CURLOPT_MAXREDIRS => 10,
          CURLOPT_TIMEOUT => 30,
          CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
          CURLOPT_CUSTOMREQUEST => "GET",
          CURLOPT_HTTPHEADER => [
            "Accept: application/json",
            "Authorization: Bearer 123",
            "Version: 2021-04-15"
          ],
        ]);
        
        $response = curl_exec($curl);
        $err = curl_error($curl);
        
        curl_close($curl);
        
        if ($err) {
          echo "cURL Error #:" . $err;
        } else {
          echo $response;
        }
        
        $data['page_request']='get_appointment';
        return view('admin/dashboard',$data);
    }
    
    
    public function activate_member()
    {
        $email=$_POST['email'];
        $url = "https://www.alpha-apis.link/member";

// The updated query for the GraphQL mutation
$query = <<<GQL
mutation Active(\$email: String!) {
  active(email: \$email) {
    code
    success
    message
    result {
      id
      clubid
      tierid
      frequency
      externalid
      parentid
      parent
      firstname
      lastname
      username
      email
      callingcode
      phone
      enrolledat
      password
      createdat
      tierchangedat
      statuschangedat
      address1
      address2
      city
      state
      country
      postalcode
      currency
      language
      referred
      verified
      status
      expiredat
      debug
      agreed
      billable
    }
  }
}
GQL;

        // Input data as variables
        $variables = [
            "email" => $email,  // The email of the member to be activated
            "clubid"  => 358267
        ];

        // Build the payload
        $data = json_encode([
            "query" => $query,
            "variables" => $variables
        ]);
        
        // Initialize cURL
        $ch = curl_init($url);
        
        // Set cURL options
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Content-Type: application/json",
            "x-api-key: " . "e45f07013a92db89",
            "x-secret: " . "3e45f07013a92db8",
            "type: Member"
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        
        // Execute the request and get the response
        $response = curl_exec($ch);
        
        // Close cURL
        curl_close($ch);
        $file = 'api_results.txt';
                            if (file_put_contents($file, $response . PHP_EOL, FILE_APPEND))
        // Output the response
        //echo $response;
        $responseArray = json_decode($response, true);

        // Check if the decoding was successful and the "message" key exists
        if (isset($responseArray['data']['active']['message'])) {
            // Fetch the message
            $message = $responseArray['data']['active']['message'];
             session()->setFlashdata('success', $message);
            //echo "Message: " . $message;
        } else {
            $message= "Message not found!";
             session()->setFlashdata('error', $message);
        }
         return redirect()->to('/admin/view_user?userid='.$_POST['userID'])->with('message', '<div class="alert alert-success">Active '.$message.'</div>');
         
            
    }
    public function inactivate_member()
    {
        $email=$_POST['email'];
        $url = "https://www.alpha-apis.link/member";

// The updated query for the GraphQL mutation
$query = <<<GQL
mutation Inactive(\$email: String!, \$clubid: Int) {
  inactive(email: \$email, clubid: \$clubid) {
    code
    success
    message
    result {
      id
      clubid
      club
      tierid
      tier
      frequency
      externalid
      parentid
      parent
      firstname
      lastname
      username
      email
      callingcode
      phone
      enrolledat
      password
      createdat
      tierchangedat
      statuschangedat
      address1
      address2
      city
      state
      country
      postalcode
      currency
      language
      referred
      verified
      status
      expiredat
      debug
      agreed
      billable
    }
  }
}
GQL;



        // Input data as variables
        $variables = [
            "email" => $email,  // The email of the member to be activated
            "clubid"  => 358267
        ];

        // Build the payload
        $data = json_encode([
            "query" => $query,
            "variables" => $variables
        ]);
        
        // Initialize cURL
        $ch = curl_init($url);
        
        // Set cURL options
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Content-Type: application/json",
            "x-api-key: " . "e45f07013a92db89",
            "x-secret: " . "3e45f07013a92db8",
            "type: Member"
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        
        // Execute the request and get the response
        $response = curl_exec($ch);
        
        // Close cURL
        curl_close($ch);
        
        // Output the response
        //echo $response;exit;
        $responseArray = json_decode($response, true);

        // Check if the decoding was successful and the "message" key exists
        if (isset($responseArray['data']['inactive']['message'])) {
            // Fetch the message
            $message = $responseArray['data']['inactive']['message'];
             session()->setFlashdata('success', $message);
            //echo "Message: " . $message;
        } else {
            $message= "Message not found!";
             session()->setFlashdata('error', $message);
        }
         return redirect()->to('/admin/view_user?userid='.$_POST['userID'])->with('message', '<div class="alert alert-success">Inactive '.$message.'</div>');
         
            
    }
    function get_client_ip() {
    $ipaddress = '';
    if (isset($_SERVER['HTTP_CLIENT_IP']))
        $ipaddress = $_SERVER['HTTP_CLIENT_IP'];
    else if(isset($_SERVER['HTTP_X_FORWARDED_FOR']))
        $ipaddress = $_SERVER['HTTP_X_FORWARDED_FOR'];
    else if(isset($_SERVER['HTTP_X_FORWARDED']))
        $ipaddress = $_SERVER['HTTP_X_FORWARDED'];
    else if(isset($_SERVER['HTTP_FORWARDED_FOR']))
        $ipaddress = $_SERVER['HTTP_FORWARDED_FOR'];
    else if(isset($_SERVER['HTTP_FORWARDED']))
        $ipaddress = $_SERVER['HTTP_FORWARDED'];
    else if(isset($_SERVER['REMOTE_ADDR']))
        $ipaddress = $_SERVER['REMOTE_ADDR'];
    else
        $ipaddress = 'UNKNOWN';
    return $ipaddress;
}

    public function reports()
    {
      
        $currentTime = time();

        // // Query to get the total number of active users
        $query1 = $this->slaveDB->query("SELECT COUNT(userID) as active_users_count FROM sg_users WHERE package25 = 1");
        $activeUsersCount = $query1->getRow()->active_users_count ?? 0;;

        // // Query to get the sum of packages for active users
        //$query2 = $this->db->query("SELECT SUM(active_package) as total_packages_sum FROM sg_users WHERE marketing_exp > $currentTime");
        $totalPackagesSum =0;// $query2->getRow()->total_packages_sum ?? 0;;

        // Query to get the total number of users
        $query3 = $this->slaveDB->query("SELECT COUNT(userID) as total_users_count FROM sg_users");
        $totalUsersCount = $query3->getRow()->total_users_count ?? 0;;
        
        $purchasesQuery = $this->slaveDB->query("SELECT * FROM sg_purches_history ORDER BY purTime DESC, phID DESC LIMIT 10");
        $purchases = $purchasesQuery->getResult();

        // // Fetch 10 records from sg_user in descending order
        $usersQuery = $this->slaveDB->query("SELECT * FROM sg_users ORDER BY userID DESC LIMIT 5");
        $users = $usersQuery->getResult();
         // Query to get the total number of users

        $query10 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package10 = 1");
        $totalUsersCount0 = $query10->getRow()->total_users_count ?? 0;;


        $query25 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package25 = 1");
        $totalUsersCount1 = $query25->getRow()->total_users_count ?? 0;;
        
        // Query to get the total number of users
        $query100 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package100 = 1");
        $totalUsersCount2 = $query100->getRow()->total_users_count ?? 0;;
        
        // Query to get the total number of users
        $query500 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package500 = 1");
        $totalUsersCount3 = $query500->getRow()->total_users_count ?? 0;;
        
        
        $query1000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package1000 = 1");
        $totalUsersCount4 = $query1000->getRow()->total_users_count ?? 0;;
        
        
        $query4000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package4000 = 1");
        $totalUsersCount5 = $query4000->getRow()->total_users_count ?? 0;;
        
        $query8000 = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where package8000 = 1");
        $totalUsersCount6 = $query8000->getRow()->total_users_count ?? 0;;
        
        
        $queryAI = $this->slaveDB->query("SELECT COUNT(*) as total_users_count FROM sg_users where aiprofit_status = 1");
        $totalUsersCountAI = $queryAI->getRow()->total_users_count ?? 0;;
       
           $data['totalUsersCount0']=$totalUsersCount0;
           $data['totalUsersCount1']=$totalUsersCount1;
           $data['totalUsersCount2']=$totalUsersCount2;
           $data['totalUsersCount3']=$totalUsersCount3;
           $data['totalUsersCount4']=$totalUsersCount4;
           $data['totalUsersCount5']=$totalUsersCount5;
           $data['totalUsersCount6']=$totalUsersCount6;
           $data['totalUsersCountAI']=$totalUsersCountAI;
           
           
           
      
        $data['purchases']=@$purchases;
        $data['users']=@$users;
        $data['activeUsersCount']=@$activeUsersCount;
        $data['totalPackagesSum']=@$totalPackagesSum;
        $data['totalUsersCount']=@$totalUsersCount;


        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        
        $data['ct365']=@$ct365[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and  purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct30']=@$ct30[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct7']=@$ct7[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct1']=@$ct1[0]['ct'];


         $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        $data['ct36510']=@$ct365[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct3010']=@$ct30[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct710']=@$ct7[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 10.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";



        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct110']=@$ct1[0]['ct'];
        


        
        
        
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        $data['ct36525']=@$ct365[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct3025']=@$ct30[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct725']=@$ct7[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 25.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct125']=@$ct1[0]['ct'];
        
        
        
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        $data['ct365100']=@$ct365[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct30100']=@$ct30[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct7100']=@$ct7[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 100.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct1100']=@$ct1[0]['ct'];
        
        
        
        
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        $data['ct365500']=@$ct365[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct30500']=@$ct30[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct7500']=@$ct7[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 500.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct1500']=@$ct1[0]['ct'];
        
        
        
        
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        $data['ct3651000']=@$ct365[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct71000']=@$ct7[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct301000']=@$ct30[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 1000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct11000']=@$ct1[0]['ct'];
        
        
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct365= $query->getResultArray();
        $data['ct3654000']=@$ct365[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct7= $query->getResultArray();
        $data['ct74000']=@$ct7[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct30= $query->getResultArray();
        $data['ct304000']=@$ct30[0]['ct'];
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 4000.00 and `details` LIKE '%ACTIVATION OF PRODUCT %' and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ct1= $query->getResultArray();
        $data['ct14000']=@$ct1[0]['ct'];

 
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 299.00  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct365AI']=@$ctai[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 299.00  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct7AI']=@$ctai[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 299.00  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct30AI']=@$ctai[0]['ct'];
        
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = 299.00  and purTime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct1AI']=@$ctai[0]['ct'];
        
        
        
        
        $days=365;
        $sql = "SELECT count(userID) as ct FROM sg_users WHERE  datetime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct365d']=@$ctai[0]['ct'];
        
        $days=7;
        $sql = "SELECT count(userID) as ct FROM sg_users WHERE  datetime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct7d']=@$ctai[0]['ct'];
        
        $days=30;
        $sql = "SELECT count(userID) as ct FROM sg_users WHERE  datetime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct30d']=@$ctai[0]['ct'];
        
        
        $days=1;
        $sql = "SELECT count(userID) as ct FROM sg_users WHERE  datetime >= UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))";
        $query = $this->slaveDB->query($sql, [$days]);
        $ctai= $query->getResultArray();
        $data['ct1d']=@$ctai[0]['ct'];
        
        $data['page_request']='reports';
        echo view('admin/dashboard', $data);
    }
    public function reports_by_date_range($startDate=1738819531, $endDate=1741238731)
    {
        
    
        // Convert dates to timestamps
        $startTimestamp =$timestamp = strtotime('-365 days');// $startDate;//strtotime($startDate);
        $endTimestamp = time();//$endDate;//strtotime($endDate);
        if($_GET)
        {
             $selectDate=$this->request->getGet('range');
             $startTimestamp  = strtotime("- $selectDate days");// $startDate;//strtotime($startDate);
             $endTimestamp = time();//$endDate;//strtotime($endDate);
        }
        if($_POST)
        {
            $startTimestamp=$this->request->getPost('startTime');
            $endTimestamp=$this->request->getPost('endTime');
            $startTimestamp = strtotime($startTimestamp);
            $endTimestamp = strtotime($endTimestamp);
            //exit(0);
        }
        
    
        $data = [];
        if($_POST || $_GET)
        {
            $query = $this->slaveDB->query("SELECT COUNT(userID) as newusers FROM sg_users WHERE  datetime BETWEEN ? AND ?", [$startTimestamp, $endTimestamp]);
            $data['newusers'] = $query->getRow()->newusers ?? 0;
            
            // Query for active users within date range
            $query = $this->slaveDB->query("SELECT COUNT(userID) as active_users_count FROM sg_users WHERE package25 = 1 AND datetime BETWEEN ? AND ?", [$startTimestamp, $endTimestamp]);
            $data['activeUsersCount'] = $query->getRow()->active_users_count ?? 0;
        }
        else{
            $query = $this->slaveDB->query("SELECT COUNT(userID) as newusers FROM sg_users");
            $data['newusers'] = $query->getRow()->newusers ?? 0;
            
            // Query for active users within date range
            $query = $this->slaveDB->query("SELECT COUNT(userID) as active_users_count FROM sg_users WHERE package25 = 1");
            $data['activeUsersCount'] = $query->getRow()->active_users_count ?? 0;
        }    
        // // Query for purchase history within date range
        // $purchasesQuery = $this->slaveDB->query("SELECT * FROM sg_purches_history WHERE purTime BETWEEN ? AND ? ORDER BY phID DESC", [$startTimestamp, $endTimestamp]);
        // $data['purchases'] = $purchasesQuery->getResult();
    
        // // Query for user details within date range
        // $usersQuery = $this->slaveDB->query("SELECT * FROM sg_users WHERE datetime BETWEEN ? AND ? ORDER BY userID DESC", [$startTimestamp, $endTimestamp]);
        // $data['users'] = $usersQuery->getResult();
    
        // Fetch package sales within date range
        $packageAmounts = [25, 100, 500, 1000, 4000, 8000, 299];
        foreach ($packageAmounts as $amount) {
            
            if($amount==299)
            {
                $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = ?  AND purTime BETWEEN ? AND ?";
                $query = $this->slaveDB->query($sql, [$amount, $startTimestamp, $endTimestamp]);
                $data['ct' . $amount] = $query->getRow()->ct ?? 0;   
            }
            else{
                $sql = "SELECT count(userID) as ct FROM sg_purches_history WHERE amount = ? and `details` LIKE '%ACTIVATION OF PRODUCT %' AND purTime BETWEEN ? AND ?";
                $query = $this->slaveDB->query($sql, [$amount, $startTimestamp, $endTimestamp]);
                $data['ct' . $amount] = $query->getRow()->ct ?? 0;
            }
        }
        
        //print_r($data);
        
        $data['page_request'] = 'reports_by_date_range';
    
        echo view('admin/dashboard', $data);
    }
    public function rotator()
    {
        if($_POST)
        {
        
        $longUrl = $this->request->getPost('long_url');
        $clicks = $this->request->getPost('click');

        if (filter_var($longUrl, FILTER_VALIDATE_URL)) {
            $shortCode = $this->generateShortCode();
            
            // Insert data using Query Builder
            $this->db->table('sg_short_urls')->insert([
                'short_code' => $shortCode,
                'long_url' => $longUrl,
                'clicks' => $clicks,
                'remain_clicks' => $clicks,
            ]);

            
        }

        echo "Invalid URL provided!";
        }
        $builder = $this->db->table('short_urls');
        $query = $builder->select('short_code,id,  long_url, clicks,remain_clicks, created_at')
                     ->get();

        $data['links'] = $query->getResultArray();
        $data['page_request'] = 'rotator';
    
        echo view('admin/dashboard', $data);
    }
    
     public function allVisitLogs()
    {
        $db = $this->slaveDB;
    
        $builder = $db->table('sg_visit_history vh');
        $builder->select('vh.id as visit_id, vh.short_code, vh.ip_address, vh.visit_time, vh.country,vh.url,
                          su.userID, u.username, u.email');
        $builder->join('sg_short_urls su', 'su.short_code = vh.short_code');
        $builder->join('sg_users u', 'u.userID = su.userID');
        $builder->orderBy('vh.visit_time', 'DESC');
        
        $data['visit_logs'] = $builder->get()->getResultArray();
        $data['page_request'] = 'allVisitLogs';
      
    
        echo view('admin/dashboard', $data);
    }
     private function generateShortCode($length = 6)
    {
        return substr(str_shuffle('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'), 0, $length);
    }
    public function redirectUrl($shortCode)
    {
        $builder = $this->db->table('short_urls');
        $query = $builder->getWhere(['short_code' => $shortCode]);

        $url = $query->getRowArray();
        $urlvisit = $url['long_url'];
        if ($url) {
            
            $ipAddress = $this->getUserIP();//$this->request->getIPAddress();    
            $visitCheck = $this->db->table('visit_history')
                ->where('short_code', $shortCode)
                ->where('ip_address', $ipAddress)
                ->where('visit_time >=', date('Y-m-d H:i:s', strtotime('-12 hours')))
                ->get()
                ->getRowArray();
            if (!$visitCheck) {
                // Update click count with raw query
                $builder->set('remain_clicks', 'remain_clicks - 1', false)
                        ->where('id', $url['id'])
                        ->update();
                $this->db->table('visit_history')->insert([
                'short_code' => $shortCode,
                'ip_address' => $ipAddress,
                'url' => $urlvisit,
                'country' => $this->getCountryByIP($ipAddress)
                ]);
            }
            //echo $url['long_url'];
            ob_clean();
            header('location:'.$url['long_url']);exit;
            return redirect()->to($url['long_url']);
        }

        echo "URL not found!";
    }
    public function showVisitHistory($shortCode)
    {
        $builder = $this->db->table('visit_history');
        $query = $builder->getWhere(['short_code' => $shortCode]);
        $data['visits'] = $query->getResultArray();
    
        
        $data['page_request'] = 'visit_history';
    
        echo view('admin/dashboard', $data);
    }

    function getUserIP()
    {
        // Get real visitor IP behind CloudFlare network
        if (isset($_SERVER["HTTP_CF_CONNECTING_IP"])) {
                  $_SERVER['REMOTE_ADDR'] = $_SERVER["HTTP_CF_CONNECTING_IP"];
                  $_SERVER['HTTP_CLIENT_IP'] = $_SERVER["HTTP_CF_CONNECTING_IP"];
        }
        $client  = @$_SERVER['HTTP_CLIENT_IP'];
        $forward = @$_SERVER['HTTP_X_FORWARDED_FOR'];
        $remote  = $_SERVER['REMOTE_ADDR'];
    
        if(filter_var($client, FILTER_VALIDATE_IP))
        {
            $ip = $client;
        }
        elseif(filter_var($forward, FILTER_VALIDATE_IP))
        {
            $ip = $forward;
        }
        else
        {
            $ip = $remote;
        }
    
        return $ip;
    }
  
    function getCountryByIP($ip) {
        $url = "http://ip-api.com/json/{$ip}?fields=country";
        $response = @file_get_contents($url);
        
        if ($response === FALSE) {
            return null;
        }
        
        $data = json_decode($response, true);
        
        return $data['country'] ?? null;
    }


   public function rotateRedirect()
    {
    $builder = $this->db->table('sg_short_urls');
    // Get all active URLs
    $urls = $builder->select('id, long_url, short_code')
        ->where('remain_clicks >', 0)
        ->orderBy('id')
        ->get()
        ->getResultArray();
    if (empty($urls)) {
       // return "No URLs found!";

        ob_clean();
        header('location:https://app.e1ulife.com/v2/preview/YVKkKxavb1sMZGl2TvCo');exit;
    }
    // Get current_id instead of index
    $indexRow = $builder->select('current_id')->limit(1)->get()->getRowArray();
    $currentId = $indexRow['current_id'] ?? $urls[0]['id']; // Default to first URL's ID
    // Find current URL by ID
    $currentUrl = null;
    $nextId = $urls[0]['id']; // fallback
    $found = false;
    foreach ($urls as $key => $url) {
        if ($url['id'] == $currentId) {
            $currentUrl = $url;
            $found = true;
            // Set next ID in list, loop back if at end
            $nextId = $urls[($key + 1) % count($urls)]['id'];
            break;
        }
    }
    if (!$found) {
        $currentUrl = $urls[0]; // fallback to first
        $nextId = $urls[1 % count($urls)]['id'];
    }
    // Update the current_id
    $builder->set('current_id', $nextId)->update();
    // Redirect
    $this->redirectUrl($currentUrl['short_code']);
}

    public function set_popup(){
        if($_POST) {
            $data = [
                'userID' => 1,
                'message' => $_POST['message'],
                'enable' => $_POST['enable'],
                'popup_status' => 1
            ];
            $builder = $this->db->table('sg_popupmsg');
            $builder->where('wpID', 1);
            $builder->update($data);
        }
        $builder = $this->db->table('sg_popupmsg');
        $query = $builder->getWhere(['wpID' => 1]);
        $adminPopupInfo = $query->getResultArray();
        $data['adminPopupInfo'] = $adminPopupInfo[0];
        $data['page_request']='set_popup';
        return view('admin/dashboard',$data);
    }

    public function tree()
    {
        $UserModel= new UserModel();
        $userID=$_GET['userID'];
        $username=$userID;
        $username=$UserModel->getUsername($userID);
        $where = array(
            'orgRefID' => $username,
        );
        $data['userID']=$UserModel->getUserID($username);
        $data['username']=$username;
        $data['users'] = $this->userModel->select('userID','username')->where($where)->orderBy('userID', 'DESC')->findAll();
        $data['page_request']='load_tree';
        return view('admin/dashboard',$data);
    }
    public function load_tree()
    {
        $UserModel= new UserModel();
        $userID=$_GET['userID'];
        $ls=$_GET['ls'];
        $username=$userID;
        //$username=$UserModel->getUsername($userID);
        $where = array(
            'orgRefID' => $userID,
        );
        $ls++;
        $referals = $this->userModel->where($where)->orderBy('userID', 'DESC')->findAll();
        if(!empty($referals)){
            foreach($referals as $row){
                $salesType=$UserModel->getUserSaleType($row['userID']);
                if($ls<=4){
            ?>
            <li onclick="loadtree('<?=$row['username']?>','<?=$row['userID']?>',<?=$ls?>);" style="padding-top:10px;"><p><b
            <?php if($salesType=='paid' || $salesType=='faststart'){?>
            style="padding:5px;color:white;background:#FF4801;border-radius:8px;border:1px solid black"
            <?php }else{?>
            style="padding:5px;color:black;"
            <?php }?>
            ><?=$row['username']?><?=$salesType?></b></p></li>
            <ul style="padding-top:5px;" id="<?=$row['username']?>"></ul>
            <?php }
            }
        }else{
            echo 'no referrals';
            }
    }

    /**
     * Admin dashboard: all phone numbers across all users/workspaces.
     * Read-only view. For actions, admins use the existing "Login as user"
     * flow and act within that user's phone settings page.
     *
     * Filters via GET:
     *   ?status=active|suspended|inactive
     *   ?assigned=yes|no
     *   ?owner=<userID>
     *   ?q=<search: phone / email / username>
     */
    public function phone_numbers()
    {
        $db = $this->slaveDB;
        $status   = trim((string) ($_GET['status']   ?? ''));
        $assigned = trim((string) ($_GET['assigned'] ?? ''));
        $owner    = (int) ($_GET['owner'] ?? 0);
        $q        = trim((string) ($_GET['q']        ?? ''));

        $builder = $db->table('sg_agent_phone_numbers p')
            ->select('p.phone_number_id, p.phone_number, p.status, p.agent_id, p.provider, p.twilio_sid,
                      p.vapi_phone_number_id, p.cost_credits, p.monthly_cost_credits, p.purchase_date,
                      p.sub_account_id, p.userID, p.created_at,
                      u.username AS owner_username, u.email AS owner_email,
                      a.agent_name, a.agent_type,
                      s.name AS sub_account_name')
            ->join('sg_users u',         'u.userID = p.userID', 'left')
            ->join('sg_agents a',        'a.agent_id = p.agent_id', 'left')
            ->join('sg_sub_accounts s',  's.id = p.sub_account_id', 'left');

        if ($status !== '') {
            $builder->where('p.status', $status);
        }
        if ($assigned === 'yes') {
            $builder->where('p.agent_id IS NOT NULL', null, false)->where('p.agent_id > 0');
        } elseif ($assigned === 'no') {
            $builder->groupStart()
                    ->where('p.agent_id IS NULL', null, false)
                    ->orWhere('p.agent_id', 0)
                    ->groupEnd();
        }
        if ($owner > 0) {
            $builder->where('p.userID', $owner);
        }
        if ($q !== '') {
            $builder->groupStart()
                    ->like('p.phone_number', $q)
                    ->orLike('u.username', $q)
                    ->orLike('u.email', $q)
                    ->orLike('a.agent_name', $q)
                    ->groupEnd();
        }

        $numbers = $builder->orderBy('p.created_at', 'DESC')->limit(500)->get()->getResultArray();

        // Aggregate health counters shown as stat cards at the top of the dashboard.
        $counters = $db->query("
            SELECT
                COUNT(*)                                            AS total,
                SUM(CASE WHEN status='active'    THEN 1 ELSE 0 END) AS active_count,
                SUM(CASE WHEN status='suspended' THEN 1 ELSE 0 END) AS suspended_count,
                SUM(CASE WHEN agent_id IS NULL OR agent_id = 0 THEN 1 ELSE 0 END) AS unassigned_count,
                COALESCE(SUM(monthly_cost_credits), 0)              AS monthly_credits_total
            FROM sg_agent_phone_numbers
        ")->getRowArray() ?: [];

        $data = [
            'menu'         => 'Phone Numbers',
            'page_request' => 'phone_numbers',
            'numbers'      => $numbers,
            'counters'     => $counters,
            'filters'      => [
                'status'   => $status,
                'assigned' => $assigned,
                'owner'    => $owner,
                'q'        => $q,
            ],
        ];
        return view('admin_new/layout', $data);
    }

    // =========================================================================
    // Phase B — per-user detail
    // =========================================================================

    public function userDetail(int $userId)
    {
        $userId = max(1, $userId);

        $user = $this->slaveDB->table('sg_users')
            ->select('userID, username, firstname, lastname, email, mobile, role, parent_id,
                      is_parent_admin, marketing_plan, marketing_exp, credit_point,
                      account_plan_id, registered_at, isInactive, isblock, customer_id_stripe,
                      subscription_status, stripe_subscription_id, created_at,
                      src, refID, how_heard, signup_url, utm_source, utm_medium,
                      utm_campaign, utm_content, utm_term')
            ->where('userID', $userId)
            ->get()->getRowArray();

        if (!$user) {
            return redirect()->to('/admin/all-users')->with('error', 'User not found.');
        }

        $creditPage    = max(1, (int) ($this->request->getGet('cp') ?: 1));
        $creditPerPage = 25;

        $creditBase = $this->slaveDB->table('sg_credits_logs')->where('userID', $userId);
        $creditTotal = (clone $creditBase)->countAllResults(false);
        $creditLogs  = $this->slaveDB->table('sg_credits_logs')
            ->where('userID', $userId)
            ->orderBy('cID', 'DESC')
            ->limit($creditPerPage, ($creditPage - 1) * $creditPerPage)
            ->get()->getResultArray();

        $billingEvents = $this->slaveDB->table('sg_mlm_billing_events')
            ->where('user_id', $userId)
            ->orderBy('occurred_at', 'DESC')
            ->limit(50)
            ->get()->getResultArray();

        $subscription = $this->slaveDB->table('sg_mlm_subscriptions')
            ->where('user_id', $userId)
            ->orderBy('subscription_id', 'DESC')
            ->limit(1)
            ->get()->getRowArray();

        $plan = null;
        if (!empty($user['account_plan_id'])) {
            $plan = $this->slaveDB->table('sg_mlm_plans')
                ->where('plan_id', $user['account_plan_id'])
                ->get()->getRowArray();
        }

        return view('admin_new/layout', [
            'page_request'    => 'user_detail',
            'page_title'      => 'User — ' . esc($user['username'] ?? ('ID ' . $userId)),
            'active'          => 'users',
            'user'            => $user,
            'plan'            => $plan,
            'signup'          => $this->buildSignupContext($user),
            'credit_logs'     => $creditLogs,
            'credit_total'    => $creditTotal,
            'credit_page'     => $creditPage,
            'credit_per_page' => $creditPerPage,
            'credit_pages'    => max(1, (int) ceil($creditTotal / $creditPerPage)),
            'billing_events'  => $billingEvents,
            'subscription'    => $subscription,
            'flash_success'   => session()->getFlashdata('success'),
            'flash_error'     => session()->getFlashdata('error'),
        ]);
    }

    /**
     * Reconstruct the public link a user signed up through, from the attribution
     * columns captured at registration (src funnel + refID sponsor + utm_*).
     * Works retroactively for every existing user — nothing extra is stored at
     * signup. The canonical public host is asksquirrel.tech (where the funnels live).
     */
    private function buildSignupContext(array $user): array
    {
        $srcPaths = [
            'coming_soon' => '/coming-soon',
            'beta'        => '/beta',
            'goe1u'       => '/goe1u',
            'prelaunch'   => '/prelaunch',
        ];
        $srcLabels = [
            'coming_soon' => 'Coming Soon',
            'beta'        => 'Beta',
            'goe1u'       => 'GOE1U',
            'prelaunch'   => 'Prelaunch ($25 Lift)',
        ];

        $src  = (string) ($user['src'] ?? '');
        $path = $srcPaths[$src] ?? '/register';

        $params = [];
        $ref = (string) ($user['refID'] ?? '');
        if ($ref !== '' && $ref !== '0') {
            $params['ref'] = $ref;
        }
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $k) {
            $v = trim((string) ($user[$k] ?? ''));
            if ($v !== '') {
                $params[$k] = $v;
            }
        }

        // Real captured landing URL (recorded at signup) wins; otherwise fall
        // back to a best-effort reconstruction from src + ref + utm. Older
        // accounts predate capture, so they only ever show the reconstruction.
        $captured = trim((string) ($user['signup_url'] ?? ''));
        if ($captured !== '') {
            $url = $captured;
        } else {
            $url = 'https://asksquirrel.tech' . $path;
            if ($params) {
                $url .= '?' . http_build_query($params);
            }
        }

        return [
            'url'       => $url,
            'captured'  => $captured !== '',
            'funnel'    => $srcLabels[$src] ?? 'Direct signup',
            'ref'       => $ref,
            'how_heard' => trim((string) ($user['how_heard'] ?? '')),
            'utm'       => array_filter([
                'utm_source'   => trim((string) ($user['utm_source']   ?? '')),
                'utm_medium'   => trim((string) ($user['utm_medium']   ?? '')),
                'utm_campaign' => trim((string) ($user['utm_campaign'] ?? '')),
                'utm_content'  => trim((string) ($user['utm_content']  ?? '')),
                'utm_term'     => trim((string) ($user['utm_term']     ?? '')),
            ], static fn($v) => $v !== ''),
        ];
    }

    // =========================================================================
    // Phase C — global credit transaction log
    // =========================================================================

    public function adminTransactions()
    {
        $req     = $this->request;
        $tab     = (string) ($req->getGet('tab') ?: 'transactions');
        $q       = trim((string) ($req->getGet('q') ?: ''));
        $type    = (string) ($req->getGet('type') ?: '');
        $from    = (string) ($req->getGet('from') ?: '');
        $to      = (string) ($req->getGet('to') ?: '');
        $page    = max(1, (int) ($req->getGet('page') ?: 1));
        $perPage = 50;

        // ── Revenue Report tab ────────────────────────────────────────────────
        if ($tab === 'revenue') {
            $db  = db_connect();
            $now = new \DateTime();
            $revenueCtrl = new \App\Controllers\AdminRevenueReportController();
            $revenueData = $this->buildRevenueData($db, $now);

            return view('admin_new/layout', array_merge([
                'page_request' => 'transactions',
                'page_title'   => 'Transactions — Revenue Report',
                'active'       => 'transactions',
                'tab'          => 'revenue',
                // empty txn vars so the view doesn't crash
                'rows' => [], 'total' => 0, 'page' => 1,
                'per_page' => 50, 'pages' => 1,
                'q' => '', 'type_filter' => '', 'from' => '', 'to' => '',
            ], $revenueData));
        }

        // Build WHERE fragments from filters
        $userWhere   = '';
        $typeWhere   = '';
        $dateFromSub = '';
        $dateToSub   = '';
        $dateFromBil = '';
        $dateToBil   = '';

        if ($q !== '') {
            $qEsc      = $this->slaveDB->escapeString($q);
            $userWhere = " AND (u.username LIKE '%{$qEsc}%' OR u.email LIKE '%{$qEsc}%')";
        }

        if ($from !== '') {
            $ts = strtotime($from);
            if ($ts !== false) {
                $dtFrom      = date('Y-m-d H:i:s', $ts);
                $dateFromSub = " AND FROM_UNIXTIME(cl.insITime) >= '{$dtFrom}'";
                $dateFromBil = " AND be.occurred_at >= '{$dtFrom}'";
            }
        }
        if ($to !== '') {
            $ts = strtotime($to);
            if ($ts !== false) {
                $dtTo      = date('Y-m-d 23:59:59', $ts);
                $dateToSub = " AND FROM_UNIXTIME(cl.insITime) <= '{$dtTo}'";
                $dateToBil = " AND be.occurred_at <= '{$dtTo}'";
            }
        }

        // Subscription events branch — skip if type filter is 'topup'
        $subSelect = '';
        if ($type !== 'topup') {
            $eventWhere = '';
            if ($type !== '') {
                $typeEsc    = $this->slaveDB->escapeString($type);
                $eventWhere = " AND be.event_type = '{$typeEsc}'";
            }
            $subSelect = "
                SELECT
                    be.event_id                                      AS txn_id,
                    'subscription'                                   AS source,
                    be.user_id,
                    u.username,
                    u.email,
                    be.event_type                                    AS type,
                    ROUND(be.amount_cents / 100, 2)                 AS amount,
                    COALESCE(be.amount_sats, 0)                     AS amount_sats,
                    COALESCE(be.payment_rail, 'stripe')             AS payment_rail,
                    COALESCE(pb.name, '')                           AS plan_before,
                    COALESCE(pa.name, '')                           AS plan_after,
                    COALESCE(be.btcpay_invoice_id, be.stripe_invoice_id, be.stripe_event_id) AS reference,
                    be.occurred_at                                   AS occurred_at
                FROM sg_mlm_billing_events be
                LEFT JOIN sg_users u  ON u.userID      = be.user_id
                LEFT JOIN sg_mlm_plans pb ON pb.plan_id = be.plan_id_before
                LEFT JOIN sg_mlm_plans pa ON pa.plan_id = be.plan_id_after
                WHERE 1=1{$userWhere}{$eventWhere}{$dateFromBil}{$dateToBil}";
        }

        // Credit top-up branch — skip if type filter is a subscription event type
        $subscriptionTypes = ['activation','recurring','upgrade_delta','downgrade_delta','refund','chargeback'];
        $topupSelect = '';
        if ($type === '' || $type === 'topup') {
            $topupSelect = "
                SELECT
                    cl.cID                                            AS txn_id,
                    'topup'                                           AS source,
                    cl.userID                                        AS user_id,
                    u.username,
                    u.email,
                    'topup'                                          AS type,
                    cl.credits                                       AS amount,
                    0                                                AS amount_sats,
                    CASE WHEN cl.call_type = 'btc_topup' THEN 'btcpay' ELSE 'stripe' END AS payment_rail,
                    ''                                               AS plan_before,
                    ''                                               AS plan_after,
                    CASE
                        WHEN cl.call_type = 'btc_topup'
                            THEN REGEXP_REPLACE(cl.log, '.*invoice ([A-Za-z0-9]+).*', '\\\\1')
                        ELSE REGEXP_REPLACE(cl.log, '.*(pi_[A-Za-z0-9]+).*', '\\\\1')
                    END                                              AS reference,
                    FROM_UNIXTIME(cl.insITime)                       AS occurred_at
                FROM sg_credits_logs cl
                LEFT JOIN sg_users u ON u.userID = cl.userID
                WHERE (cl.log LIKE 'Manual credit purchase%' OR cl.call_type = 'btc_topup'){$userWhere}{$dateFromSub}{$dateToSub}";
        }

        // Combine
        if ($subSelect !== '' && $topupSelect !== '') {
            $unionSql = "({$subSelect}) UNION ALL ({$topupSelect})";
        } elseif ($subSelect !== '') {
            $unionSql = $subSelect;
        } else {
            $unionSql = $topupSelect;
        }

        $countSql = "SELECT COUNT(*) AS cnt FROM ({$unionSql}) t";
        $total    = (int) ($this->slaveDB->query($countSql)->getRowArray()['cnt'] ?? 0);

        $offset = ($page - 1) * $perPage;
        $rows   = $this->slaveDB->query(
            "SELECT * FROM ({$unionSql}) t ORDER BY occurred_at DESC LIMIT {$perPage} OFFSET {$offset}"
        )->getResultArray();

        return view('admin_new/layout', [
            'page_request' => 'transactions',
            'page_title'   => 'Transactions',
            'active'       => 'transactions',
            'tab'          => 'transactions',
            'rows'         => $rows,
            'total'        => $total,
            'page'         => $page,
            'per_page'     => $perPage,
            'pages'        => max(1, (int) ceil($total / $perPage)),
            'q'            => $q,
            'type_filter'  => $type,
            'from'         => $from,
            'to'           => $to,
        ]);
    }

    private function buildRevenueData(\CodeIgniter\Database\BaseConnection $db, \DateTime $now): array
    {
        $todayStart = $now->format('Y-m-d') . ' 00:00:00';
        $weekStart  = (clone $now)->modify('monday this week')->format('Y-m-d') . ' 00:00:00';
        $monthStart = $now->format('Y-m') . '-01 00:00:00';
        $yearStart  = $now->format('Y') . '-01-01 00:00:00';
        $base = "SELECT SUM(amount_cents)/100 AS rev, COUNT(*) AS cnt FROM sg_mlm_billing_events WHERE event_type NOT IN ('refund','chargeback')";

        $kpi = [
            'today'      => $db->query("{$base} AND occurred_at >= '{$todayStart}'")->getRowArray(),
            'this_week'  => $db->query("{$base} AND occurred_at >= '{$weekStart}'")->getRowArray(),
            'this_month' => $db->query("{$base} AND occurred_at >= '{$monthStart}'")->getRowArray(),
            'this_year'  => $db->query("{$base} AND occurred_at >= '{$yearStart}'")->getRowArray(),
            'all_time'   => $db->query("{$base}")->getRowArray(),
            'refunds'    => $db->query("SELECT SUM(amount_cents)/100 AS rev, COUNT(*) AS cnt FROM sg_mlm_billing_events WHERE event_type IN ('refund','chargeback')")->getRowArray(),
        ];

        $daily = $db->query("SELECT DATE(occurred_at) AS day, SUM(amount_cents)/100 AS rev, COUNT(*) AS cnt
            FROM sg_mlm_billing_events WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND event_type NOT IN ('refund','chargeback')
            GROUP BY day ORDER BY day")->getResultArray();
        $dailyMap = array_column($daily, null, 'day');
        $dailyFilled = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $dailyFilled[] = $dailyMap[$d] ?? ['day' => $d, 'rev' => 0, 'cnt' => 0];
        }

        $weekly  = $db->query("SELECT YEARWEEK(occurred_at,1) AS yw, MIN(DATE(occurred_at)) AS wk_start, SUM(amount_cents)/100 AS rev, COUNT(*) AS cnt
            FROM sg_mlm_billing_events WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 12 WEEK) AND event_type NOT IN ('refund','chargeback')
            GROUP BY yw ORDER BY yw")->getResultArray();

        $monthly = $db->query("SELECT DATE_FORMAT(occurred_at,'%Y-%m') AS mo, SUM(amount_cents)/100 AS rev, COUNT(*) AS cnt
            FROM sg_mlm_billing_events WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH) AND event_type NOT IN ('refund','chargeback')
            GROUP BY mo ORDER BY mo")->getResultArray();

        $yearly  = $db->query("SELECT YEAR(occurred_at) AS yr,
            SUM(CASE WHEN event_type NOT IN ('refund','chargeback') THEN amount_cents ELSE 0 END)/100 AS rev,
            SUM(CASE WHEN event_type IN ('refund','chargeback') THEN amount_cents ELSE 0 END)/100 AS refunds,
            COUNT(CASE WHEN event_type NOT IN ('refund','chargeback') THEN 1 END) AS cnt
            FROM sg_mlm_billing_events GROUP BY yr ORDER BY yr DESC")->getResultArray();

        $byType  = $db->query("SELECT event_type, COUNT(*) AS cnt, SUM(amount_cents)/100 AS rev
            FROM sg_mlm_billing_events GROUP BY event_type ORDER BY rev DESC")->getResultArray();

        $byRail  = $db->query("SELECT payment_rail, COUNT(*) AS cnt,
            SUM(CASE WHEN event_type NOT IN ('refund','chargeback') THEN amount_cents ELSE 0 END)/100 AS rev
            FROM sg_mlm_billing_events GROUP BY payment_rail")->getResultArray();

        $byPlan  = $db->query("SELECT COALESCE(p.name, CONCAT('Plan #', be.plan_id_after)) AS plan_name,
            be.event_type, COUNT(*) AS cnt, SUM(be.amount_cents)/100 AS rev
            FROM sg_mlm_billing_events be LEFT JOIN sg_mlm_plans p ON p.plan_id = be.plan_id_after
            WHERE be.event_type NOT IN ('refund','chargeback')
            GROUP BY be.plan_id_after, be.event_type ORDER BY rev DESC")->getResultArray();

        $recent  = $db->query("SELECT be.event_id, be.occurred_at, u.email, u.userID, be.event_type, be.payment_rail,
            be.amount_cents/100 AS amount, COALESCE(p.name, CONCAT('Plan #', be.plan_id_after)) AS plan_name
            FROM sg_mlm_billing_events be
            LEFT JOIN sg_users u ON u.userID = be.user_id
            LEFT JOIN sg_mlm_plans p ON p.plan_id = be.plan_id_after
            ORDER BY be.occurred_at DESC LIMIT 100")->getResultArray();

        return compact('kpi','dailyFilled','weekly','monthly','yearly','byType','byRail','byPlan','recent');
    }

    // =========================================================================
    // Phase D — block/unblock + credit adjustment (JSON responses)
    // =========================================================================

    public function blockUser(int $userId)
    {
        $this->response->setHeader('X-Admin-CSRF', csrf_hash());
        $userId = max(1, $userId);
        $user   = $this->slaveDB->table('sg_users')
            ->select('userID, username, isblock')
            ->where('userID', $userId)
            ->get()->getRowArray();

        if (!$user) {
            return $this->response->setJSON(['success' => false, 'message' => 'User not found.']);
        }

        $newVal = (int) $user['isblock'] === 1 ? 0 : 1;
        $this->db->table('sg_users')->where('userID', $userId)
            ->set('session_valid_after_us', \App\Services\AuthenticatedSession::revocationSql(), false)->update(['isblock' => $newVal]);

        $action = $newVal ? 'blocked' : 'unblocked';
        audit_log('admin.user_' . $action, [
            'category'    => 'admin',
            'user_id'     => $userId,
            'target_type' => 'user',
            'target_id'   => $userId,
            'payload'     => ['admin' => session()->get('adminUsername'), 'target_username' => $user['username']],
        ]);

        return $this->response->setJSON(['success' => true, 'blocked' => $newVal, 'message' => 'User ' . $action . '.']);
    }

    public function adjustCredits(int $userId)
    {
        $this->response->setHeader('X-Admin-CSRF', csrf_hash());
        $input = $this->request->getPost('amount');
        $amount = is_numeric($input) ? (float) $input : 0.0;
        $note = trim((string) ($this->request->getPost('note') ?: 'Admin adjustment'));

        if ($userId <= 0 || !is_finite($amount) || round($amount, 4) === 0.0) {
            return $this->response->setJSON(['success' => false, 'message' => 'Enter a valid non-zero adjustment.']);
        }
        try {
            $result = credit_adjust_account($userId, $amount, $note . ' (admin: ' . session()->get('adminUsername') . ')');
        } catch (\Throwable $error) {
            log_message('error', 'Admin credit adjustment failed for user {id}: {type}', [
                'id' => $userId, 'type' => get_class($error),
            ]);
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Could not save the adjustment.']);
        }
        if ($result === null) {
            return $this->response->setJSON(['success' => false, 'message' => 'User not found.']);
        }
        $newBalance = $result['balance'];

        audit_log('admin.credit_adjusted', [
            'category'    => 'admin',
            'user_id'     => $userId,
            'target_type' => 'user',
            'target_id'   => $userId,
            'payload'     => ['admin' => session()->get('adminUsername'), 'amount' => $result['delta'], 'new_balance' => $newBalance, 'note' => $note],
        ]);

        return $this->response->setJSON(['success' => true, 'new_balance' => $newBalance, 'message' => 'Credits adjusted.']);
    }
}