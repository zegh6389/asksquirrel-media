<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Extend the audit action ENUM with the two resend markers.
 *
 * The service records `code_resent` and `link_resent` when a user asks for a
 * fresh code or link without restarting the request. Writing those values into
 * the original ENUM would be truncated (or rejected under strict mode), which
 * would silently break the resend audit trail — and the resend throttle reads
 * that trail.
 */
class EmailChangeAuditActions extends Migration
{
    private const ACTIONS = [
        'request_change', 'old_verified', 'new_verified', 'activated',
        'revoked', 'expired', 'cancelled', 'admin_override',
        'code_resent', 'link_resent',
    ];

    public function up(): void
    {
        $list = "'" . implode("','", self::ACTIONS) . "'";

        // Honour the configured prefix instead of hardcoding `sg_`.
        $table = $this->db->prefixTable('user_email_audit');
        $this->db->query("ALTER TABLE `{$table}` MODIFY `action` ENUM({$list}) NOT NULL");
    }

    public function down(): void
    {
        // No-op on purpose: narrowing the ENUM again would fail (or corrupt
        // rows) once any resend has been recorded. Leave history intact.
    }
}
