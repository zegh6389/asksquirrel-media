<?php

namespace App\Controllers;

use App\Services\Security\EmailChangeService;

/**
 * HTTP-triggered activation sweep for scheduled email changes.
 *
 * The 48h delay only means something if something actually promotes matured
 * requests to sg_users.email. This controller is that something on hosts
 * without shell access (Hostinger has no crontab): point the panel's cron at
 *
 *     /_cron/email-change/activate?key=<CRON_SECRET_KEY>
 *
 * and it behaves exactly like `php spark email:activate`.
 *
 * Auth mirrors ConversationsController::runCloseStale — shared secret in
 * CRON_SECRET_KEY, compared with hash_equals so no timing signal leaks.
 */
class EmailChangeCronController extends BaseController
{
    public function activate()
    {
        $provided = (string) (
            $this->request->getGet('key')
            ?? $this->request->getHeaderLine('X-Cron-Key')
            ?? ''
        );
        $expected = (string) env('CRON_SECRET_KEY', '');

        if ($expected === '' || !hash_equals($expected, $provided)) {
            return $this->response->setStatusCode(403)->setJSON(['error' => 'forbidden']);
        }

        try {
            $result = (new EmailChangeService())->activatePending();

            $failed = $result['failed'] ?? [];

            // Surface partial failure to the scheduler: successful users stay
            // committed, but a run where activations failed is not a 200.
            return $this->response
                ->setStatusCode($failed === [] ? 200 : 500)
                ->setJSON([
                    'ok'        => $failed === [],
                    'activated' => $result['activated'],
                    'cancelled' => $result['cancelled'],
                    'expired'   => $result['expired'],
                    'failed'    => $failed,
                    'counts'    => [
                        'activated' => count($result['activated']),
                        'cancelled' => count($result['cancelled']),
                        'expired'   => count($result['expired']),
                        'failed'    => count($failed),
                    ],
                    'at'        => gmdate('c'),
                ]);
        } catch (\Throwable $e) {
            log_message('error', 'email-change activate failed: ' . $e->getMessage());

            // Never echo exception text to the caller: it can carry SQL/table
            // details. The log line above is the operator-facing record.
            return $this->response->setStatusCode(500)->setJSON(['error' => 'internal']);
        }
    }
}
