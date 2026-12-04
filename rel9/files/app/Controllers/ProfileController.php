<?php

namespace App\Controllers;

use App\Models\UserModel;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Validation\Validation;

class ProfileController extends BaseController
{
    protected $userModel;
    protected $validation;

    public function __construct()
    {
        $this->userModel = new UserModel();
        $this->validation = \Config\Services::validation();
        helper(['form', 'url', 'session']);
    }

    /**
     * Display the user profile page
     */
    public function index()
    {
        $userID = session()->get('userID');

        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to access your profile.');
        }

        $user = $this->userModel->getUserById($userID);

        if (!$user) {
            return redirect()->to('/login')->with('error', 'User not found.');
        }

        // Determine subscription level based on marketing_plan
        $subscriptionLevel = $this->getSubscriptionLevel($user['marketing_plan'] ?? 0);
        $user['subscription_level'] = $subscriptionLevel;

        // Surface the in-flight email change from the database. The pending row
        // is the single source of truth — the session only ever carried a flash,
        // which is why the panel used to vanish on refresh.
        $emailChange  = (new \App\Services\Security\EmailChangeService())->getPendingState((int) $userID);
        $pendingEmail = $emailChange['new_email'] ?? null;

        // The code box is only meaningful for accounts that actually have 2FA.
        $mfaEnabled = (new \App\Services\Security\MfaService(
            new \App\Models\Security\UserMfaModel(),
            new \App\Services\Crypto\PayoutAddressVault(),
        ))->isEnabled((int) $userID);

        $data = [
            'title' => 'My Profile',
            'user' => $user,
            'current_email_masked' => $this->maskEmail((string) ($user['email'] ?? '')),
            'pending_email' => $pendingEmail,
            'email_change' => $emailChange,
            'mfa_enabled'  => $mfaEnabled,
            'page_request' => 'my_profile',
            'is_dashboard' => true,
            'include_header' => true,
            'header_title' => 'My Profile',
            'sidebar_view' => 'components/sidebar',
            'sidebar_type' => 'dashboard',
            'base_url' => base_url()
        ];

        return view('profile/index_consolidated', $data);
    }

    /**
     * Get subscription level name based on marketing_plan amount
     */
    private function getSubscriptionLevel($marketingPlan)
    {
        // marketing_plan stores account_plan_id (1=LIFT, 2=ASCEND, 3=APEX) or 0=Freemium
        switch ((int) $marketingPlan) {
            case 1:  return 'AskSquirrel LIFT';
            case 2:  return 'AskSquirrel ASCEND';
            case 3:  return 'AskSquirrel APEX';
            default: return 'Freemium';
        }
    }

    /**
     * Update user profile information
     */
    public function update()
    {
        $userID = session()->get('userID');

        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to update your profile.');
        }

        $user = $this->userModel->getUserById($userID);

        if (!$user) {
            return redirect()->to('/login')->with('error', 'User not found.');
        }

        // Email is NOT editable here — it changes only through the verified
        // code flow (requestEmailChange / confirmEmailChange). Username is
        // permanent and never accepted from the form. Everything else is free
        // to edit.
        $rules = [
            'firstname' => 'required|min_length[2]|max_length[50]',
            'lastname' => 'required|min_length[2]|max_length[50]',
            'mobile' => 'permit_empty|min_length[7]|max_length[20]',
            'country' => 'permit_empty|max_length[50]',
            'state' => 'permit_empty|max_length[50]',
            'city' => 'permit_empty|max_length[50]',
            'zip' => 'permit_empty|max_length[20]',
            'address' => 'permit_empty|max_length[255]'
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validation->getErrors());
        }

        // Prepare update data — email and username intentionally excluded.
        $updateData = [
            'firstname' => $this->request->getPost('firstname'),
            'lastname' => $this->request->getPost('lastname'),
            'mobile' => $this->request->getPost('mobile'),
            'country' => $this->request->getPost('country'),
            'state' => $this->request->getPost('state'),
            'city' => $this->request->getPost('city'),
            'zip' => $this->request->getPost('zip'),
            'address' => $this->request->getPost('address'),
            'datetime' => time() // Use datetime field (Unix timestamp) as per existing system
        ];

        // Update user profile
        if ($this->userModel->update($userID, $updateData)) {
            // Keep the session in sync so the new name takes effect immediately
            // (nav greeting, etc. read these).
            session()->set([
                'firstname' => $updateData['firstname'],
                'lastname'  => $updateData['lastname'],
            ]);
            return redirect()->to('/profile')->with('success', 'Profile updated successfully!');
        } else {
            return redirect()->back()->withInput()->with('error', 'Failed to update profile. Please try again.');
        }
    }

    /**
     * Step 1: user submits new email + MFA code.
     * Creates pending row, emails 6-digit code to OLD address, emails confirm
     * link to NEW address. Both must be acted on before the 48h delay timer
     * starts.
     */
    public function requestEmailChange()
    {
        $userID = session()->get('userID');
        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to change your email.');
        }
        $user = $this->userModel->getUserById($userID);
        if (!$user) {
            return redirect()->to('/login')->with('error', 'User not found.');
        }

        // 2FA is an ADDITIONAL check, not a prerequisite: the change already
        // proves control of both mailboxes (code to the old address, link to
        // the new one), so accounts without 2FA must still be able to change
        // their email. Verify only when the account really has it enabled.
        $mfa = new \App\Services\Security\MfaService(
            new \App\Models\Security\UserMfaModel(),
            new \App\Services\Crypto\PayoutAddressVault(),
        );
        if ($mfa->isEnabled((int) $userID)
            && !$mfa->verify((int) $userID, trim((string) $this->request->getPost('mfa_code')))) {
            return redirect()->to('/profile')->with('email_error', lang('Mfa.flash_verify_failed'));
        }

        $rules = [
            'new_email' => 'required|valid_email|max_length[100]|is_unique[sg_users.email,userID,' . $userID . ']',
        ];
        if (!$this->validate($rules)) {
            return redirect()->to('/profile')->with('email_error', implode(' ', $this->validation->getErrors()));
        }

        $newEmail = trim((string) $this->request->getPost('new_email'));
        $original = (string) ($user['email'] ?? '');

        $svc = new \App\Services\Security\EmailChangeService();
        try {
            $svc->requestChange(
                (int) $userID,
                $newEmail,
                $original,
                $this->request->getIPAddress(),
                $this->request->getUserAgent()?->getAgentString(),
            );
        } catch (\Throwable $e) {
            return redirect()->to('/profile')->with('email_error', $e->getMessage());
        }

        return redirect()->to('/profile')->with('email_code_sent', $this->maskEmail($original));
    }

    /**
     * Re-send either the old-address code or the new-address link.
     *
     * Deliberately separate from requestEmailChange: a full re-request resets
     * the row (and would undo a step the user already completed), so "resend"
     * has to touch only the piece that is actually missing.
     */
    public function resendEmailChange()
    {
        $userID = session()->get('userID');
        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to change your email.');
        }

        $which = (string) $this->request->getPost('which');
        $svc   = new \App\Services\Security\EmailChangeService();
        $ip    = $this->request->getIPAddress();
        $ua    = $this->request->getUserAgent()?->getAgentString();

        $result = $which === 'link'
            ? $svc->resendNewLink((int) $userID, $ip, $ua)
            : $svc->resendOldCode((int) $userID, $ip, $ua);

        if ($result === 'ok') {
            $msg = $which === 'link'
                ? 'Confirmation link re-sent to your new address.'
                : 'A new code is on its way to your current address.';

            return redirect()->to('/profile')->with('success', $msg);
        }

        $errors = [
            'none'      => 'There is no email change in progress.',
            'verified'  => 'That step is already confirmed.',
            'throttled' => 'Please wait a minute before requesting another email.',
            'expired'   => 'That request has expired. Please start a new email change.',
        ];

        return redirect()->to('/profile')->with('email_error', $errors[$result] ?? 'Could not resend that email.');
    }

    /**
     * Cancel an in-flight change from the profile page.
     */
    public function cancelEmailChange()
    {
        $userID = session()->get('userID');
        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to change your email.');
        }

        $svc    = new \App\Services\Security\EmailChangeService();
        $result = $svc->cancelPending(
            (int) $userID,
            $this->request->getIPAddress(),
            $this->request->getUserAgent()?->getAgentString()
        );

        if ($result === 'ok') {
            return redirect()->to('/profile')->with('success', 'Email change cancelled. Your current address stays active.');
        }

        return redirect()->to('/profile')->with('email_error', 'There is no email change in progress.');
    }

    /**
     * Step 2: user submits the 6-digit code from the OLD email address.
     */
    public function confirmEmailChange()
    {
        $userID = session()->get('userID');
        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to change your email.');
        }

        $code = trim((string) $this->request->getPost('code'));
        $svc  = new \App\Services\Security\EmailChangeService();
        $ok   = $svc->verifyOldEmailCode(
            (int) $userID,
            $code,
            $this->request->getIPAddress(),
            $this->request->getUserAgent()?->getAgentString(),
        );

        if (!$ok) {
            return redirect()->to('/profile')->with('email_error', 'That code is incorrect, expired, or already used. Try again or request a new change.');
        }

        // Both confirmations may already be in (link clicked first) — then the
        // change is scheduled and the timer is running. Otherwise the user still
        // has to open the link sent to the NEW address.
        $state = $svc->getPendingState((int) $userID);
        if ($state === null || $state['stage'] === \App\Services\Security\EmailChangeService::STAGE_TIMER) {
            return redirect()->to('/profile')->with('success', 'Code verified. The change is scheduled — both addresses will be notified when it takes effect.');
        }

        return redirect()->to('/profile')->with('success', 'Code verified. Now open the link we sent to your NEW address to confirm it.');
    }

    /**
     * Step 3: the NEW address confirms via the emailed link.
     *
     * Deliberately NOT behind authGuard: the token is the authority, so the link
     * works from a phone or any browser. Requiring a session here was the reason
     * a click from another device dead-ended at the login page.
     */
    public function confirmNewEmail(string $token)
    {
        $svc    = new \App\Services\Security\EmailChangeService();
        $result = $svc->confirmNewEmailByToken(
            $token,
            $this->request->getIPAddress(),
            $this->request->getUserAgent()?->getAgentString(),
        );

        if ($result === \App\Services\Security\EmailChangeService::RESULT_OK && session()->get('isLoggedIn')) {
            $fresh = $this->userModel->getUserById((int) session()->get('userID'));
            if ($fresh && !empty($fresh['email'])) {
                session()->set(['email' => $fresh['email'], 'user_email' => $fresh['email']]);
            }
        }

        return view('profile/email_change_result', [
            'title'  => 'Email confirmation',
            'result' => $result,
            'action' => 'confirm',
        ]);
    }

    /**
     * Revoke a scheduled change from the emailed link (session-independent).
     */
    public function revokeEmailChange(string $token)
    {
        $svc    = new \App\Services\Security\EmailChangeService();
        $result = $svc->revokeByToken(
            $token,
            $this->request->getIPAddress(),
            $this->request->getUserAgent()?->getAgentString(),
        );

        return view('profile/email_change_result', [
            'title'  => 'Email change',
            'result' => $result,
            'action' => 'revoke',
        ]);
    }


    /** Mask an email for display: jo***@example.com */
    private function maskEmail(string $email): string
    {
        $at = strpos($email, '@');
        if ($at === false || $at < 1) {
            return $email;
        }
        $local  = substr($email, 0, $at);
        $domain = substr($email, $at);
        $keep   = min(2, strlen($local));
        return substr($local, 0, $keep) . str_repeat('*', max(1, strlen($local) - $keep)) . $domain;
    }

    /**
     * Update user password
     */
    public function updatePassword()
    {
        $userID = session()->get('userID');

        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to update your password.');
        }

        $user = $this->userModel->getUserById($userID);

        if (!$user) {
            return redirect()->to('/login')->with('error', 'User not found.');
        }

        // Set validation rules for password update
        $rules = [
            'current_password' => 'required',
            'new_password' => 'required|min_length[8]|max_length[255]',
            'confirm_password' => 'required|matches[new_password]'
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->with('password_errors', $this->validation->getErrors());
        }

        $currentPassword = $this->request->getPost('current_password');
        $newPassword = $this->request->getPost('new_password');

        $passwords = new \App\Services\PasswordService();
        if (!$passwords->verify($currentPassword, $user['password'])) {
            return redirect()->back()->with('password_error', 'Current password is incorrect.');
        }
        if (!$passwords->replace((int) $userID, $newPassword, $user['password'])) {
            return redirect()->back()->with('password_error', 'Password changed or update failed. Please sign in again.');
        }
        (new \App\Services\RememberMeService())->clear();
        session()->destroy();
        return redirect()->to(site_url('login'));
    }

    /**
     * Upload profile photo
     */
    public function uploadPhoto()
    {
        $userID = session()->get('userID');

        if (!$userID) {
            return redirect()->to('/login')->with('error', 'Please log in to upload a photo.');
        }

        $file = $this->request->getFile('profile_photo');

        if (!$file->isValid()) {
            return redirect()->back()->with('photo_error', 'Please select a valid image file.');
        }

        // Validate file type and size
        if (!$file->hasMoved() && $file->isValid()) {
            $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'];
            $maxSize = 2 * 1024 * 1024; // 2MB

            if (!in_array($file->getMimeType(), $allowedTypes)) {
                return redirect()->back()->with('photo_error', 'Please upload a valid image file (JPEG, PNG, or GIF).');
            }

            if ($file->getSize() > $maxSize) {
                return redirect()->back()->with('photo_error', 'Image file size must be less than 2MB.');
            }

            // Generate unique filename
            $newName = 'profile_' . $userID . '_' . time() . '.' . $file->getExtension();

            // Move file to uploads directory
            if ($file->move(ROOTPATH . 'public/uploads/profiles/', $newName)) {
                $updateData = [
                    'profilePhoto' => 'uploads/profiles/' . $newName,
                    'profile_photo' => 1,
                    'datetime' => time() // Use datetime field (Unix timestamp) as per existing system
                ];

                if ($this->userModel->update($userID, $updateData)) {
                    return redirect()->to('/profile')->with('success', 'Profile photo updated successfully!');
                } else {
                    return redirect()->back()->with('photo_error', 'Failed to update profile photo. Please try again.');
                }
            } else {
                return redirect()->back()->with('photo_error', 'Failed to upload image. Please try again.');
            }
        }

        return redirect()->back()->with('photo_error', 'Please select a valid image file.');
    }

    public function setup()
    {
        $userID = session()->get('userID');
        if (!$userID) return redirect()->to('/login');

        $user = $this->userModel->getUserById($userID);
        if (!$user) return redirect()->to('/login');

        if (!empty($user['onboarded'])) {
            return redirect()->to('/dashboard');
        }

        return view('profile/setup', [
            'title'        => lang('ProfileSetup.title'),
            'user'         => $user,
            'is_dashboard' => false,
        ]);
    }

    public function processSetup()
    {
        $userID = session()->get('userID');
        if (!$userID) return redirect()->to('/login');

        $rules = [
            'firstname' => 'required|min_length[2]|max_length[50]',
            'lastname'  => 'required|min_length[2]|max_length[50]',
            'mobile'    => 'permit_empty|max_length[20]',
        ];

        if (!$this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validation->getErrors());
        }

        $db = \Config\Database::connect();
        $db->table('sg_users')->where('userID', $userID)->update([
            'firstname' => $this->request->getPost('firstname'),
            'lastname'  => $this->request->getPost('lastname'),
            'mobile'    => $this->request->getPost('mobile') ?? '',
            'onboarded' => 1,
            'datetime'  => time(),
        ]);

        return redirect()->to('/dashboard')->with('success', 'Profile set up!');
    }

    public function regenerateApiKey()
    {
        $userID = session()->get('userID');
        if (!$userID) {
            return $this->response->setStatusCode(401)->setJSON(['error' => 'Unauthorized']);
        }

        $newKey = bin2hex(random_bytes(32));

        $db = \Config\Database::connect();
        $db->table('sg_users')->where('userID', $userID)->update([
            'apiKey'   => $newKey,
            'datetime' => time(),
        ]);

        return $this->response->setJSON(['success' => true, 'api_key' => $newKey]);
    }
}
