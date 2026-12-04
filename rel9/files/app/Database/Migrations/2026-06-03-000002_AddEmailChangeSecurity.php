<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Email-change security stack.
 *
 *   - sg_user_email_change: pending change state (old, new, both confirmation
 *     tokens, expiry, attempt counter)
 *   - sg_user_email_audit: append-only audit log
 *
 * Two-stage confirmation:
 *   1. Code emailed to OLD address (proves they still control it)
 *   2. Link emailed to NEW address (proves they control it)
 *
 * When BOTH confirmed: a delayed activation window starts
 * (EMAIL_CHANGE_DELAY_HOURS, default 48h) during which the OLD address can
 * revoke with one click. EmailChangeService::activatePending() promotes the
 * change to sg_users.email when the window elapses; it is driven by
 * `php spark email:activate` or /_cron/email-change/activate.
 */
class AddEmailChangeSecurity extends Migration
{
    public function up(): void
    {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `sg_user_email_change` (
                `user_id`                  INT          NOT NULL,
                `old_email`                VARCHAR(255) NOT NULL,
                `new_email`                VARCHAR(255) NOT NULL,
                `old_code_hash`            CHAR(60)     NULL DEFAULT NULL,
                `old_verified_at`          DATETIME     NULL DEFAULT NULL,
                `new_token_hash`           CHAR(64)     NULL DEFAULT NULL,
                `new_verified_at`          DATETIME     NULL DEFAULT NULL,
                `activates_at`             DATETIME     NULL DEFAULT NULL,
                `revoke_token_hash`        CHAR(64)     NULL DEFAULT NULL,
                `expires_at`               DATETIME     NOT NULL,
                `attempts`                 TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `created_at`               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`),
                KEY `idx_email_change_activates` (`activates_at`),
                KEY `idx_email_change_expires`   (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->query("
            CREATE TABLE IF NOT EXISTS `sg_user_email_audit` (
                `audit_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id`      INT             NOT NULL,
                `action`       ENUM(
                    'request_change','old_verified','new_verified','activated',
                    'revoked','expired','cancelled','admin_override'
                ) NOT NULL,
                `old_email`    VARCHAR(255) NULL DEFAULT NULL,
                `new_email`    VARCHAR(255) NULL DEFAULT NULL,
                `source`       VARCHAR(32)  NOT NULL,
                `ip`           VARCHAR(45)  NULL DEFAULT NULL,
                `user_agent`   VARCHAR(255) NULL DEFAULT NULL,
                `notes`        TEXT         NULL DEFAULT NULL,
                `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`audit_id`),
                KEY `idx_eaudit_user` (`user_id`, `created_at`),
                KEY `idx_eaudit_action` (`action`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public function down(): void
    {
        // No-op. Down would destroy in-flight email changes + audit history.
    }
}
