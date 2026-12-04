<?php
namespace App\Filters;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Filters\FilterInterface;
use App\Models\UserModel;

class AuthGuard implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $session = session();
        $userModel = new UserModel();
        if (!$session->get('isLoggedIn')) {
            return $this->loginRedirect($request);
        } else {
            $userId = (int) ($session->get('userID') ?? $session->get('user_id') ?? 0);
            $userdata = $userId > 0 ? $userModel->where('userID', $userId)->first() : null;

            if (!$userdata || !\App\Services\AuthenticatedSession::isCurrent($userdata)) {
                session()->destroy();
                return $this->loginRedirect($request);
            }

            $ses_data = ['refID' => $userdata['refID'], 'userID' => $userId, 'user_id' => $userId];
            if (!empty($userdata['email'])) {
                $ses_data['email'] = $ses_data['user_email'] = $userdata['email'];
            }
            $session->set($ses_data);

            // Auto-reconcile MLM ↔ legacy plan columns. Affiliate package
            // and agent-app package are the same single subscription — when
            // a Stripe webhook fires (activate / upgrade / cancel) the legacy
            // sg_users columns are mirrored. This guard runs on every auth'd
            // request so even paths that bypass /billing pick up the update
            // immediately. Idempotent: noop when already in sync.
            try {
                $changed = \Config\Services::mlmWebhookHandler()
                    ->reconcileLegacyForUser((int) ($userdata['userID'] ?? 0));
                if ($changed) {
                    // Re-read userdata so the marketing_plan / exp checks
                    // below see fresh values in the same request.
                    $userdata = $userModel->where('userID', $userId)->first() ?? $userdata;
                    // Refresh session keys in case other code reads from session.
                    $session->set([
                        'marketing_plan'  => (int) ($userdata['marketing_plan']  ?? 0),
                        'account_plan_id' => $userdata['account_plan_id'] ?? null,
                        'marketing_exp'   => (int) ($userdata['marketing_exp']   ?? 0),
                    ]);
                }
            } catch (\Throwable $e) {
                log_message('warning', 'AuthGuard MLM reconcile failed: ' . $e->getMessage());
            }

            // Lifetime founding members never expire — skip the /billing gate.
            if (!empty($userdata['lifetime_purchased_at'])) {
                return;
            }

            // Private Lift-invite recipients: hard-route to the $25 checkout on
            // EVERY request until they pay (shared with subAccountAccess so no
            // corner of the app is left unguarded). Runs before the generic
            // prelaunch gate below so they land on /prelaunch/checkout, not the
            // /lift sales page.
            if ($resp = \App\Filters\Support\LiftInviteGate::redirect($request, $userdata)) {
                return $resp;
            }

            if ($resp = \App\Filters\Support\FunnelAccess::redirect($request, $userdata)) {
                return $resp;
            }

            // Pay-now lockout — users who signed up through a "Pay now" page
            // (checkoutBound at registration → checkout_required=1) get NO access
            // until they pay. Every authed request bounces them to their tier's
            // checkout; abandoning it (cancel_url → /lifetime or /pricing) drops
            // them somewhere unguarded, but the next authed request bounces them
            // right back here. Shared with SubAccountAccessFilter (agent builder /
            // dashboard / contacts / campaigns — AuthGuard doesn't run on those)
            // so there's no unguarded corner of the app, same pattern as LiftInviteGate.
            if ($resp = \App\Filters\Support\CheckoutRequiredGate::redirect($request, $userdata)) {
                return $resp;
            }

            // Trial + subscription-expiry paywall. Extracted into a shared gate so
            // SubAccountAccessFilter (which guards the agent builder / dashboard /
            // contacts / campaigns — routes AuthGuard never sees) enforces the exact
            // same rules. Lazy-stamps free_trial_exp, hard-locks expired trials to
            // the checkout for the tier they signed up with, and renews lapsed paid
            // plans. Self-contained: short-circuits lifetime/child/special-src users.
            if ($resp = \App\Filters\Support\TrialGate::enforce($request, $userdata, $userModel)) {
                return $resp;
            }
        }
    }

    /**
     * Where to send a guest who hits a protected page.
     *
     * A GET deep link is preserved as ?next= so the user lands back where they
     * were after signing in. Without this, an emailed app link (and any shared
     * URL) dead-ended on the dashboard. Only same-site paths are ever produced
     * here, and AuthController::isSafeNextPath() re-validates the value before
     * using it, so this stays closed to open redirects.
     */
    private function loginRedirect(RequestInterface $request): ResponseInterface
    {
        $login = site_url('login');
        $path = trim($request->getUri()->getPath(), '/');
        if (in_array($path, ['checkout/return', 'ponesuccess', 'agent_builder/payment_success', 'subscription/success'], true)) {
            $id = $request->getGet('session_id');
            if (is_string($id) && preg_match('/^cs_[a-zA-Z0-9_]+$/D', $id)) {
                $login .= '?next=' . rawurlencode('/' . $path . '?session_id=' . $id);
            }
        } elseif ($request->getMethod() === 'GET' && $path !== '' && !$this->isAuthPath($path)) {
            $next = '/' . $path;
            $query = $request->getUri()->getQuery();
            if ($query !== '') {
                $next .= '?' . $query;
            }
            $login .= '?next=' . rawurlencode($next);
        }
        return redirect()->to($login);
    }

    /** Auth surfaces themselves must never be used as a ?next= target. */
    private function isAuthPath(string $path): bool
    {
        foreach (['login', 'logout', 'register', 'signup', 'password', 'forgot', 'reset', '2fa', 'mfa', 'verify'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Disable browser cache + bfcache for every authed response. Without
        // this, an unpaid goe1u user who briefly saw the dashboard (e.g. via
        // a stale tab) could hit the back button and see the cached HTML
        // even though the gate above would otherwise bounce them.
        // `no-store` is the canonical signal that disables Safari/Firefox
        // bfcache; the other directives cover older HTTP/1.0 proxies.
        if (session()->get('isLoggedIn')) {
            $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->setHeader('Pragma', 'no-cache');
            $response->setHeader('Expires', '0');
        }
    }
}