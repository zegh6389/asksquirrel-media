<?php

namespace App\Services\Security;

/**
 * Poor-man's cron for the scheduled email-change sweep.
 *
 * Hostinger shared hosting exposes no crontab to the app, so the 48h delay is
 * enforced by a self-throttling sweep that runs after the response has been
 * flushed (post_system). The lock lives in the cache so a busy site still runs
 * at most one sweep per window, and a failed sweep never breaks a page: every
 * path here is wrapped and logged.
 */
class EmailChangeSweepHook
{
    /** Minimum seconds between two sweeps. */
    private const INTERVAL = 600;

    /** Cache key guarding the sweep. */
    private const LOCK = 'email_change_sweep_lock';

    public static function run(): void
    {
        try {
            if (cache(self::LOCK) !== null) {
                return;
            }

            // Claim the slot first: a slow sweep must not be entered twice by
            // two concurrent requests. save() reports failure by returning
            // false, so a cache that cannot be written must skip the sweep
            // rather than run it on every request.
            if (cache()->save(self::LOCK, time(), self::INTERVAL) === false) {
                log_message('warning', 'email-change sweep skipped: cache lock not acquired');

                return;
            }

            $result = (new EmailChangeService())->activatePending();

            $counts = [
                'activated' => count($result['activated'] ?? []),
                'cancelled' => count($result['cancelled'] ?? []),
                'expired'   => count($result['expired'] ?? []),
                'failed'    => count($result['failed'] ?? []),
            ];

            if (array_sum($counts) > 0) {
                log_message('info', 'email-change sweep: ' . json_encode($counts));
            }
        } catch (\Throwable $e) {
            log_message('error', 'email-change sweep failed: ' . $e->getMessage());
        }
    }
}
