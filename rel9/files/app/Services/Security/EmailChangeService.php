<?php

namespace App\Services\Security;

use App\Services\NotificationDispatcher;
use DateTimeImmutable;

/**
 * Two-stage email change with a delayed activation window.
 *
 *   1. Code  -> OLD address  (proves continued control of the mailbox on file)
 *   2. Link  -> NEW address  (proves the new mailbox is reachable)
 *   3. Timer -> EMAIL_CHANGE_DELAY_HOURS (default 48h) during which the OLD
 *              address can revoke the change with a single click.
 *   4. Sweep -> activatePending() promotes matured requests to sg_users.email.
 *              Run by `php spark email:activate` / `_cron/email-change/activate`.
 *
 * The pending row is the single source of truth. Sessions are only used for
 * flash messages — every confirmation link carries its own authority so it
 * works from any device, logged in or not.
 *
 * Audit log: every state transition writes to sg_user_email_audit.
 *
 * All DB access is raw via the default CI4 db connection — no model layer, to
 * keep the service self-contained (parallel structure to BTC's
 * PayoutAddressChangeService).
 */
class EmailChangeService
{
    /** Optional injected connection — tests point this at a disposable schema. */
    private ?\CodeIgniter\Database\BaseConnection $db = null;

    public function __construct(?\CodeIgniter\Database\BaseConnection $db = null)
    {
        $this->db = $db;
    }

    private function db(): \CodeIgniter\Database\BaseConnection
    {
        return $this->db ??= \Config\Database::connect();
    }

    public const STAGE_CODE  = 'code';   // waiting for the code sent to the old address
    public const STAGE_LINK  = 'link';   // waiting for the link sent to the new address
    public const STAGE_TIMER = 'timer';  // both confirmed, change scheduled

    public const RESULT_OK      = 'ok';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_EXPIRED = 'expired';

    private const CODE_LIFETIME_MIN  = 15;  // 6-digit code from the old address
    private const REQUEST_LIFETIME_H = 48;  // whole request window (either step)
    private const REVOKE_LIFETIME_H  = 72;  // covers the delay window + buffer
    private const MAX_CODE_ATTEMPTS  = 5;
    private const TOKEN_BYTES        = 32;

    private const DELAY_ENV_KEY   = 'EMAIL_CHANGE_DELAY_HOURS';
    private const DELAY_DEFAULT_H = 48;

    /**
     * Start (or restart) a change request.
     *
     * A second request deliberately overwrites the pending row, invalidating
     * the previous code and link.
     *
     * @return array{old_email: string}
     */
    public function requestChange(int $userId, string $newEmail, string $oldEmail, ?string $ip, ?string $userAgent): array
    {
        $newEmail = strtolower(trim($newEmail));
        $oldEmail = strtolower(trim($oldEmail));

        if ($newEmail === $oldEmail) {
            throw new \InvalidArgumentException('New email is the same as the current one');
        }
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid new email');
        }
        if ($this->isEmailTaken($newEmail, $userId)) {
            throw new \InvalidArgumentException('That email address is already in use');
        }

        $code         = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash     = password_hash($code, PASSWORD_BCRYPT);
        $newToken     = bin2hex(random_bytes(self::TOKEN_BYTES));
        $newTokenHash = hash('sha256', $newToken);

        $expires = date('Y-m-d H:i:s', time() + self::REQUEST_LIFETIME_H * 3600);
        $db      = $this->db();

        $existing = $db->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();
        if ($existing && strtotime((string) $existing['created_at']) > (time() - 60)) {
            throw new \InvalidArgumentException('A request was just sent. Please wait a minute before starting again.');
        }
        $row = [
            'old_email'         => $oldEmail,
            'new_email'         => $newEmail,
            'old_code_hash'     => $codeHash,
            'old_verified_at'   => null,
            'new_token_hash'    => $newTokenHash,
            'new_verified_at'   => null,
            'activates_at'      => null,
            'revoke_token_hash' => null,
            'expires_at'        => $expires,
            'attempts'          => 0,
            // Anchor for both the 60s resend throttle and the 15-minute code
            // window — it must move on every (re)request, not just the first.
            'created_at'        => date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            $db->table('sg_user_email_change')->where('user_id', $userId)->update($row);
        } else {
            $row['user_id'] = $userId;
            $db->table('sg_user_email_change')->insert($row);
        }

        $this->audit(
            $userId,
            'request_change',
            $oldEmail,
            $newEmail,
            'web_self_serve',
            $ip,
            $userAgent,
            'Code emailed to old address; link emailed to new address'
        );

        $this->sendOldEmailCode($oldEmail, $code);
        $this->sendNewEmailConfirmLink($newEmail, $newToken, $oldEmail);

        return ['old_email' => $oldEmail];
    }

    /**
     * Verify the 6-digit code sent to the OLD address.
     *
     * The code is valid for CODE_LIFETIME_MIN minutes from the request, not the
     * full request window; a verified code cannot be replayed.
     */
    public function verifyOldEmailCode(int $userId, string $submittedCode, ?string $ip = null, ?string $userAgent = null): bool
    {
        $db  = $this->db();
        $row = $db->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();
        if (!$row) {
            return false;
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            return false;
        }
        if (!empty($row['old_verified_at'])) {
            return false; // already used — no replay
        }
        if ($this->codeExpired((string) $row['created_at'])) {
            return false;
        }

        $codeHash = (string) $row['old_code_hash'];

        // Claim one attempt BEFORE the (deliberately slow) bcrypt check and bind
        // it to the code hash we read. N parallel guesses then serialise on this
        // row instead of all observing attempts = 0, so the cap is real even
        // under concurrency, and a request replaced meanwhile is left alone.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('old_code_hash', $codeHash)
            ->where('old_verified_at IS NULL', null, false)
            ->where('attempts <', self::MAX_CODE_ATTEMPTS)
            ->set('attempts', 'attempts + 1', false)
            ->update();

        if ($db->affectedRows() !== 1) {
            return false; // exhausted, already used, or replaced
        }

        if (!password_verify(trim($submittedCode), $codeHash)) {
            return false;
        }

        // Bind success to the code that was actually checked: a re-request that
        // landed during bcrypt must not be marked verified by the old code.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('old_code_hash', $codeHash)
            ->update([
                'old_verified_at' => date('Y-m-d H:i:s'),
                'old_code_hash'   => null,
            ]);

        if ($db->affectedRows() < 1) {
            return false;
        }

        $this->audit($userId, 'old_verified', (string) $row['old_email'], (string) $row['new_email'], 'web_self_serve', $ip, $userAgent);
        $this->maybeStartActivationTimer($userId);

        return true;
    }

    /**
     * Confirm the NEW address from the emailed link.
     *
     * Session-independent on purpose: the token itself is the authority, so the
     * link works from a phone or a device where the user is not signed in.
     */
    public function confirmNewEmailByToken(string $token, ?string $ip = null, ?string $userAgent = null): string
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return self::RESULT_INVALID;
        }

        $db        = $this->db();
        $tokenHash = hash('sha256', $token);
        $row       = $db->table('sg_user_email_change')->where('new_token_hash', $tokenHash)->get()->getRowArray();
        if (!$row) {
            return self::RESULT_INVALID;
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            return self::RESULT_EXPIRED;
        }

        $userId = (int) $row['user_id'];

        // Bind the write to the token we just read: a concurrent requestChange()
        // replaces the row (and issues a fresh token), and we must not mark the
        // replacement as verified on the strength of the old link.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('new_token_hash', $tokenHash)
            ->update([
                'new_verified_at' => date('Y-m-d H:i:s'),
                'new_token_hash'  => null,
            ]);

        if ($db->affectedRows() < 1) {
            return self::RESULT_INVALID;
        }

        $this->audit($userId, 'new_verified', (string) $row['old_email'], (string) $row['new_email'], 'email_link', $ip, $userAgent);
        $this->maybeStartActivationTimer($userId);

        return self::RESULT_OK;
    }

    /**
     * Session-scoped variant for callers that already know the user.
     */
    public function confirmNewEmail(int $userId, string $submittedToken, ?string $ip = null, ?string $userAgent = null): bool
    {
        $row = $this->getPending($userId);
        if (!$row) {
            return false;
        }
        if (!hash_equals((string) $row['new_token_hash'], hash('sha256', trim($submittedToken)))) {
            return false;
        }

        return $this->confirmNewEmailByToken($submittedToken, $ip, $userAgent) === self::RESULT_OK;
    }

    /**
     * Cancel an in-flight change from the signed-in profile (user changed their
     * mind, typo in the new address, or lost access to the new mailbox).
     *
     * Returns ok | none.
     */
    public function cancelPending(int $userId, ?string $ip = null, ?string $userAgent = null): string
    {
        $db  = $this->db();
        $row = $db->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();
        if (!$row) {
            return 'none';
        }

        // Delete inside the same statement family and require a hit: the sweep
        // may have promoted (and removed) this row between the read and now.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('new_email', (string) $row['new_email'])
            ->delete();

        if ($db->affectedRows() < 1) {
            return 'none';
        }

        $this->audit($userId, 'cancelled', (string) $row['old_email'], (string) $row['new_email'], 'self', $ip, $userAgent);
        $this->sendRevokedNotice((string) $row['old_email'], (string) $row['new_email']);

        return 'ok';
    }

    /**
     * Revoke a scheduled change from the emailed link (no session required).
     */
    public function revokeByToken(string $token, ?string $ip = null, ?string $userAgent = null): string
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return self::RESULT_INVALID;
        }

        $db        = $this->db();
        $tokenHash = hash('sha256', $token);
        $row       = $db->table('sg_user_email_change')->where('revoke_token_hash', $tokenHash)->get()->getRowArray();
        if (!$row) {
            return self::RESULT_INVALID;
        }
        if (!empty($row['activates_at']) && strtotime((string) $row['activates_at']) <= time()) {
            return self::RESULT_EXPIRED; // change already applied — too late
        }

        $userId = (int) $row['user_id'];

        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('revoke_token_hash', $tokenHash)
            ->delete();

        if ($db->affectedRows() < 1) {
            // The sweep promoted the change (or it was replaced) first.
            return self::RESULT_EXPIRED;
        }

        $this->audit($userId, 'revoked', (string) $row['old_email'], (string) $row['new_email'], 'email_link', $ip, $userAgent);
        $this->sendRevokedNotice((string) $row['old_email'], (string) $row['new_email']);

        return self::RESULT_OK;
    }

    /**
     * Session-scoped revoke for callers that know the user.
     */
    public function revokeChange(int $userId, string $submittedRevokeToken, ?string $ip = null, ?string $userAgent = null): bool
    {
        $row = $this->getPending($userId);
        if (!$row) {
            return false;
        }
        if (!hash_equals((string) $row['revoke_token_hash'], hash('sha256', trim($submittedRevokeToken)))) {
            return false;
        }

        return $this->revokeByToken($submittedRevokeToken, $ip, $userAgent) === self::RESULT_OK;
    }

    /**
     * Cron sweep.
     *
     *   - expires abandoned requests (never fully confirmed)
     *   - activates confirmed requests past their delay window
     *
     * @return array{activated: list<int>, cancelled: list<int>, expired: list<int>, failed: list<int>}
     */
    public function activatePending(?DateTimeImmutable $now = null): array
    {
        $now    = $now ?? new DateTimeImmutable();
        $nowStr = $now->format('Y-m-d H:i:s');
        $db     = $this->db();

        $result = ['activated' => [], 'cancelled' => [], 'expired' => [], 'failed' => []];

        // 1. Abandoned requests (never fully confirmed) — clear and audit.
        $stale = $db->table('sg_user_email_change')
            ->where('activates_at IS NULL', null, false)
            ->where('expires_at <', $nowStr)
            ->get()->getResultArray();

        foreach ($stale as $row) {
            $userId = (int) $row['user_id'];
            $db->table('sg_user_email_change')->where('user_id', $userId)->delete();
            $this->audit($userId, 'expired', (string) $row['old_email'], (string) $row['new_email'], 'activation_cron', null, null, 'Request window lapsed before both confirmations');
            $result['expired'][] = $userId;
        }

        // 2. Confirmed requests past their activation time.
        $rows = $db->table('sg_user_email_change')
            ->where('activates_at IS NOT NULL', null, false)
            ->where('activates_at <=', $nowStr)
            ->where('new_verified_at IS NOT NULL', null, false)
            ->where('old_verified_at IS NOT NULL', null, false)
            ->get()->getResultArray();

        foreach ($rows as $snapshot) {
            $userId   = (int) $snapshot['user_id'];
            $oldEmail = (string) $snapshot['old_email'];
            $newEmail = (string) $snapshot['new_email'];

            $inTransaction = false;

            try {
                $db->transBegin();
                $inTransaction = true;

                // Claim the row atomically. Without the lock a cancel (or a new
                // request) landing between the SELECT above and this write was
                // overwritten: the sweep would promote an address the user had
                // just cancelled. The snapshot check also rejects a row that was
                // replaced with a different request.
                $claim = $db->query(
                    'SELECT * FROM ' . $db->prefixTable('user_email_change') . ' WHERE user_id = ? FOR UPDATE',
                    [$userId]
                )->getRowArray();

                if (! $claim
                    || $claim['activates_at'] === null
                    || strtotime((string) $claim['activates_at']) > $now->getTimestamp()
                    || (string) $claim['new_email'] !== $newEmail
                    || ($claim['new_token_hash'] ?? null) !== ($snapshot['new_token_hash'] ?? null)
                    || empty($claim['old_verified_at'])
                    || empty($claim['new_verified_at'])) {
                    $db->transRollback();
                    $inTransaction = false;
                    continue; // cancelled, replaced, or no longer due
                }

                // Lock the user row too: an admin override that commits between
                // this read and the update below would otherwise be silently
                // overwritten by the promotion.
                $current = $db->query(
                    'SELECT email FROM ' . $db->prefixTable('users') . ' WHERE userID = ? FOR UPDATE',
                    [$userId]
                )->getRowArray();

                if (! $current) {
                    $db->transRollback();
                    $inTransaction = false;
                    $db->table('sg_user_email_change')->where('user_id', $userId)->delete();
                    $this->audit($userId, 'cancelled', $oldEmail, $newEmail, 'activation_cron', null, null, 'User no longer exists');
                    $result['cancelled'][] = $userId;
                    continue;
                }

                if (strcasecmp((string) $current['email'], $newEmail) === 0) {
                    // Already applied out-of-band; just clear the row.
                    $db->transRollback();
                    $inTransaction = false;
                    $db->table('sg_user_email_change')->where('user_id', $userId)->delete();
                    continue;
                }

                if (strcasecmp((string) $current['email'], $oldEmail) !== 0) {
                    // The live address moved on (admin override, manual edit).
                    // Promoting now would silently overwrite that correction.
                    $db->transRollback();
                    $inTransaction = false;
                    $db->table('sg_user_email_change')->where('user_id', $userId)->delete();
                    $this->audit($userId, 'cancelled', $oldEmail, $newEmail, 'activation_cron', null, null, 'Live address changed before activation');
                    $this->sendCancelledNotice($oldEmail, $newEmail, 'superseded');
                    $result['cancelled'][] = $userId;
                    continue;
                }

                if ($this->isEmailTaken($newEmail, $userId)) {
                    $db->transRollback();
                    $inTransaction = false;
                    $db->table('sg_user_email_change')->where('user_id', $userId)->delete();
                    $this->audit($userId, 'cancelled', $oldEmail, $newEmail, 'activation_cron', null, null, 'New email taken by another user before activation');
                    $this->sendCancelledNotice($oldEmail, $newEmail, 'taken');
                    $result['cancelled'][] = $userId;
                    continue;
                }

                $mailWritten = $db->table('sg_users')->where('userID', $userId)->update(['email' => $newEmail]);
                $db->table('sg_user_email_change')->where('user_id', $userId)->delete();
                $rowDeleted  = $db->affectedRows() > 0;

                // CI4 reports query failures without throwing inside a
                // transaction, and transCommit() does not consult transStatus(),
                // so a failed UPDATE followed by a successful DELETE would
                // otherwise commit a deletion while the address never changed.
                if (! $mailWritten || ! $rowDeleted || $db->transStatus() === false) {
                    $db->transRollback();
                    $db->resetTransStatus();
                    $inTransaction = false;
                    log_message('error', "Email-change activation could not write user {$userId}; request kept for the next sweep");
                    $result['failed'][] = $userId;

                    continue;
                }

                // Audit inside the transaction: if the audit row cannot be
                // written the address change must roll back rather than ship
                // untracked. Notices stay after the commit.
                $this->audit($userId, 'activated', $oldEmail, $newEmail, 'activation_cron');

                if ($db->transStatus() === false) {
                    $db->transRollback();
                    $db->resetTransStatus();
                    $inTransaction = false;
                    log_message('error', "Email-change activation audit failed for user {$userId}; request kept");
                    $result['failed'][] = $userId;

                    continue;
                }

                $db->transCommit();
                $inTransaction = false;

                $this->sendActivationNotice($oldEmail, $newEmail);
                $result['activated'][] = $userId;
            } catch (\Throwable $e) {
                if ($inTransaction) {
                    $db->transRollback();
                }
                log_message('error', "Email-change activation threw for user {$userId}: " . $e->getMessage());
                $result['failed'][] = $userId;
            }
        }

        return $result;
    }

    /**
     * Re-send the code to the OLD address without restarting the whole request.
     *
     * Refreshing the code restarts its 15-minute window and resets the attempt
     * counter, so "resend" cannot be used to burn through the attempt cap.
     *
     * @return string 'ok' | 'none' | 'verified' | 'throttled'
     */
    public function resendOldCode(int $userId, ?string $ip = null, ?string $userAgent = null): string
    {
        $db  = $this->db();
        $row = $db->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();
        if (!$row) {
            return 'none';
        }
        if (!empty($row['old_verified_at'])) {
            return 'verified';
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            // Sending a fresh code for a lapsed request would hand the user a
            // credential that verifyOldEmailCode() rejects on arrival.
            return 'expired';
        }
        if (strtotime((string) $row['created_at']) > (time() - 60)) {
            return 'throttled';
        }

        $code     = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = (string) $row['old_code_hash'];

        // Bind the write to the request we read: a re-request landing in between
        // must not receive this code (and its hash) as its own.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('old_code_hash', $codeHash)
            ->update([
                'old_code_hash' => password_hash($code, PASSWORD_BCRYPT),
                'attempts'      => 0,
                'created_at'    => date('Y-m-d H:i:s'),
            ]);

        if ($db->affectedRows() < 1) {
            return 'none'; // request replaced while the resend was being built
        }

        $this->audit($userId, 'code_resent', (string) $row['old_email'], (string) $row['new_email'], 'web_self_serve', $ip, $userAgent);
        $this->sendOldEmailCode((string) $row['old_email'], $code);

        return 'ok';
    }

    /**
     * Re-send the confirmation link to the NEW address, keeping the completed
     * old-address step intact (a full re-request would undo it).
     *
     * @return string 'ok' | 'none' | 'verified' | 'throttled'
     */
    public function resendNewLink(int $userId, ?string $ip = null, ?string $userAgent = null): string
    {
        $db  = $this->db();
        $row = $db->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();
        if (!$row) {
            return 'none';
        }
        if (!empty($row['new_verified_at'])) {
            return 'verified';
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            return 'expired';
        }
        // The first link goes out with requestChange(), so its send time counts
        // towards the throttle — otherwise an immediate resend burns the link
        // that was just emailed and the user's first click fails.
        $lastLink = max(
            $this->lastAuditAt($userId, 'link_resent'),
            $this->lastAuditAt($userId, 'request_change')
        );
        if ($lastLink > (time() - 60)) {
            return 'throttled';
        }

        $token = bin2hex(random_bytes(self::TOKEN_BYTES));

        // Bind to the request that was read (same destination, still pending):
        // a replacement for a different address must never receive this token.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('new_email', (string) $row['new_email'])
            ->where('new_verified_at IS NULL', null, false)
            ->update([
                'new_token_hash' => hash('sha256', $token),
            ]);

        if ($db->affectedRows() < 1) {
            return 'none'; // replaced or confirmed while the resend was being built
        }

        $this->audit($userId, 'link_resent', (string) $row['old_email'], (string) $row['new_email'], 'web_self_serve', $ip, $userAgent);
        $this->sendNewEmailConfirmLink((string) $row['new_email'], $token, (string) $row['old_email']);

        return 'ok';
    }

    private function lastAuditAt(int $userId, string $action): int
    {
        $row = $this->db()->table('sg_user_email_audit')
            ->select('created_at')
            ->where('user_id', $userId)
            ->where('action', $action)
            ->orderBy('audit_id', 'DESC')
            ->limit(1)
            ->get()->getRowArray();

        return $row ? (int) strtotime((string) $row['created_at']) : 0;
    }

    public function getPending(int $userId): ?array
    {
        $row = $this->db()->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();

        return $row ?: null;
    }

    /**
     * Everything the profile view needs to render the right step, or null when
     * no change is in flight.
     *
     * @return array{stage: string, old_email: string, new_email: string, expires_at: string, activates_at: ?string, attempts_left: int, expired: bool}|null
     */
    public function getPendingState(int $userId): ?array
    {
        $row = $this->getPending($userId);
        if (!$row) {
            return null;
        }

        // A lapsed request that was never fully confirmed is treated as absent:
        // the row is cleared by the sweep, but shared hosting may have no cron,
        // so the profile must not trap the user on a dead code box.
        $expired = strtotime((string) $row['expires_at']) < time();
        // Only an unfinished request is treated as absent when it lapses: the
        // sweep clears those, but a host without cron may never run it, and the
        // profile must not trap the user on a dead code box. A fully confirmed
        // request keeps showing as awaiting activation — activatePending() still
        // owns it and will promote it.
        if ($expired && empty($row['activates_at'])) {
            return null;
        }

        if (empty($row['old_verified_at'])) {
            $stage = self::STAGE_CODE;
        } elseif (empty($row['new_verified_at'])) {
            $stage = self::STAGE_LINK;
        } else {
            $stage = self::STAGE_TIMER;
        }

        return [
            'stage'         => $stage,
            'old_email'     => (string) $row['old_email'],
            'new_email'     => (string) $row['new_email'],
            'expires_at'    => (string) $row['expires_at'],
            'activates_at'  => $row['activates_at'] !== null ? (string) $row['activates_at'] : null,
            'attempts_left' => max(0, self::MAX_CODE_ATTEMPTS - (int) $row['attempts']),
            'expired'       => $expired,
        ];
    }

    /**
     * Record an email change performed directly by an administrator so the
     * audit trail stays complete and the old address is told what happened.
     */
    public function recordAdminChange(int $userId, string $oldEmail, string $newEmail, ?string $actor = null): void
    {
        $oldEmail = strtolower(trim($oldEmail));
        $newEmail = strtolower(trim($newEmail));
        $notes    = ($actor !== null && $actor !== '') ? 'Changed by admin: ' . $actor : 'Changed by admin';

        $this->audit($userId, 'admin_override', $oldEmail, $newEmail, 'admin_panel', null, null, $notes);

        // Drop any self-serve request still in flight, otherwise the sweep would
        // later overwrite the admin's correction with the pending address.
        $pending = $this->getPending($userId);
        if ($pending !== null) {
            $this->db()->table('sg_user_email_change')->where('user_id', $userId)->delete();
            $this->audit(
                $userId,
                'cancelled',
                (string) $pending['old_email'],
                (string) $pending['new_email'],
                'admin_panel',
                null,
                null,
                $notes . ' — pending change discarded'
            );
        }

        $this->sendActivationNotice($oldEmail, $newEmail);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────

    private function codeExpired(string $createdAt): bool
    {
        $ts = strtotime($createdAt);
        if ($ts === false) {
            return false;
        }

        return ($ts + self::CODE_LIFETIME_MIN * 60) < time();
    }

    private function isEmailTaken(string $email, int $excludeUserId): bool
    {
        $db  = $this->db();
        $row = $db->query(
            'SELECT userID FROM sg_users WHERE LOWER(email) = ? AND userID <> ? LIMIT 1',
            [$email, $excludeUserId]
        )->getRowArray();

        return $row !== null;
    }

    private function delayHours(): int
    {
        $hours = (int) (env(self::DELAY_ENV_KEY) ?: self::DELAY_DEFAULT_H);

        return $hours > 0 ? $hours : self::DELAY_DEFAULT_H;
    }

    private function maybeStartActivationTimer(int $userId): void
    {
        $db  = $this->db();
        $row = $db->table('sg_user_email_change')->where('user_id', $userId)->get()->getRowArray();
        if (!$row) {
            return;
        }
        if (empty($row['old_verified_at']) || empty($row['new_verified_at'])) {
            return;
        }
        if (!empty($row['activates_at'])) {
            return; // already started
        }

        $activates   = date('Y-m-d H:i:s', time() + $this->delayHours() * 3600);
        $revokeToken = bin2hex(random_bytes(self::TOKEN_BYTES));
        $revokeHash  = hash('sha256', $revokeToken);
        $expires     = date('Y-m-d H:i:s', time() + self::REVOKE_LIFETIME_H * 3600);

        // Bind the timer to the request that was read. A replacement landing
        // between the read and this write (same user_id, new row) must keep its
        // own 48h window instead of inheriting a timer started by the old one.
        $db->table('sg_user_email_change')
            ->where('user_id', $userId)
            ->where('created_at', (string) $row['created_at'])
            ->where('activates_at IS NULL', null, false)
            ->update([
                'activates_at'      => $activates,
                'revoke_token_hash' => $revokeHash,
                'expires_at'        => $expires,
            ]);

        if ($db->affectedRows() < 1) {
            return; // replaced, or the timer was already started
        }

        $this->sendScheduledNoticeToOld(
            (string) $row['old_email'],
            (string) $row['new_email'],
            $activates,
            $revokeToken,
        );
    }

    private function sendOldEmailCode(string $oldEmail, string $code): void
    {
        $html = '<p>You requested a change to the email address on your AskSquirrel account.</p>'
            . '<p>Enter this 6-digit code on the profile page to confirm:</p>'
            . '<p style="font-size:28px;font-weight:700;letter-spacing:6px;margin:18px 0;">' . esc($code) . '</p>'
            . '<p>The code expires in ' . self::CODE_LIFETIME_MIN . ' minutes. If you did not request this, ignore this email — your address will not change.</p>';
        $this->safeSend($oldEmail, '', '', 'Confirm your AskSquirrel email change (code)', $html, 'profile.email_change_old_code');
    }

    private function sendNewEmailConfirmLink(string $newEmail, string $token, string $oldEmail): void
    {
        $confirmUrl = site_url('profile/email-change/confirm-new/' . $token);
        $html = '<p>Someone (hopefully you) nominated this email address to replace <strong>' . esc($this->maskEmail($oldEmail)) . '</strong> on their AskSquirrel account.</p>'
            . '<p>To accept the change, click below:</p>'
            . '<p><a href="' . esc($confirmUrl) . '">Confirm this email address</a></p>'
            . '<p>The link expires in ' . self::REQUEST_LIFETIME_H . ' hours. If you do not recognise this request, ignore this email — nothing will happen.</p>';
        $this->safeSend($newEmail, '', '', 'Confirm your new AskSquirrel email address', $html, 'profile.email_change_new_confirm');
    }

    private function sendScheduledNoticeToOld(string $oldEmail, string $newEmail, string $activatesAt, string $revokeToken): void
    {
        $revokeUrl = site_url('profile/email-change/revoke/' . $revokeToken);
        $html = '<p>Both confirmations are in. Your AskSquirrel account email is scheduled to change from <strong>' . esc($oldEmail)
            . '</strong> to <strong>' . esc($newEmail) . '</strong>.</p>'
            . '<p><strong>Activates at:</strong> ' . esc($activatesAt) . ' (about ' . $this->delayHours() . ' hours from now)</p>'
            . '<p>If this <strong>wasn\'t you</strong>, click below to cancel the change immediately:</p>'
            . '<p><a href="' . esc($revokeUrl) . '">Revoke this email change</a></p>'
            . '<p>If you do nothing, the new address takes effect at the scheduled time.</p>';
        $this->safeSend($oldEmail, '', '', 'AskSquirrel email change scheduled — action needed if not you', $html, 'profile.email_change_scheduled');
    }

    private function sendActivationNotice(string $oldEmail, string $newEmail): void
    {
        $html = '<p>Your AskSquirrel account email is now <strong>' . esc($newEmail) . '</strong>.</p>'
            . '<p>The previous address <strong>' . esc($oldEmail) . '</strong> no longer receives account notifications.</p>'
            . '<p>If this wasn\'t you, contact support immediately.</p>';
        $this->safeSend($newEmail, '', '', 'Your AskSquirrel email has been changed', $html, 'profile.email_change_activated_new');
        $this->safeSend($oldEmail, '', '', 'Your AskSquirrel email was changed', $html, 'profile.email_change_activated_old');
    }

    private function sendCancelledNotice(string $oldEmail, string $newEmail, string $reason): void
    {
        $why = match ($reason) {
            'taken'      => 'The new address was claimed by another account before the change could be applied.',
            'superseded' => 'The account email was changed by support before this request completed, so the pending change was discarded.',
            default      => 'The change could not be applied.',
        };
        // For 'superseded' the live address is no longer $oldEmail (support moved
        // it), so promising "your account still uses <old>" would be false.
        $current = $reason === 'superseded'
            ? '<p>Your account keeps the address support set. You can start a new change from your profile at any time.</p>'
            : '<p>Your account still uses <strong>' . esc($oldEmail) . '</strong>. You can start a new change from your profile at any time.</p>';

        $html = '<p>The scheduled change of your AskSquirrel account email to <strong>' . esc($newEmail) . '</strong> was cancelled.</p>'
            . '<p>' . esc($why) . '</p>'
            . $current;
        $this->safeSend($oldEmail, '', '', 'AskSquirrel email change cancelled', $html, 'profile.email_change_cancelled_old');
        $this->safeSend($newEmail, '', '', 'AskSquirrel email change cancelled', $html, 'profile.email_change_cancelled_new');
    }

    private function sendRevokedNotice(string $oldEmail, string $newEmail): void
    {
        $html = '<p>The scheduled change of your AskSquirrel account email to <strong>' . esc($newEmail) . '</strong> was revoked.</p>'
            . '<p>Your account keeps using <strong>' . esc($oldEmail) . '</strong>. No further action is needed.</p>';
        $this->safeSend($oldEmail, '', '', 'AskSquirrel email change revoked', $html, 'profile.email_change_revoked_old');
        $this->safeSend($newEmail, '', '', 'AskSquirrel email change revoked', $html, 'profile.email_change_revoked_new');
    }

    /** Mask an email for outbound copy: jo***@example.com */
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
     * Protected so tests can capture outbound mail without touching SMTP.
     */
    protected function safeSend(string $to, string $first, string $last, string $subject, string $html, string $eventKey): void
    {
        try {
            NotificationDispatcher::sendEmail(
                NotificationDispatcher::EMAIL_BRAND_SWIFTLY,
                $to,
                $first,
                $last,
                $subject,
                $html,
                '',
                ['event_key' => $eventKey]
            );
        } catch (\Throwable $e) {
            log_message('error', "Email-change notification failed [{$eventKey}]: " . $e->getMessage());
        }
    }

    private function audit(int $userId, string $action, ?string $oldEmail, ?string $newEmail, string $source, ?string $ip = null, ?string $userAgent = null, ?string $notes = null): void
    {
        $this->db()->table('sg_user_email_audit')->insert([
            'user_id'    => $userId,
            'action'     => $action,
            'old_email'  => $oldEmail,
            'new_email'  => $newEmail,
            'source'     => $source,
            'ip'         => $ip,
            'user_agent' => $userAgent ? substr($userAgent, 0, 255) : null,
            'notes'      => $notes,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
