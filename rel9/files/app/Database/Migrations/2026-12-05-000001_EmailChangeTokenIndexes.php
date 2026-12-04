<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Lookup indexes for the two emailed tokens.
 *
 * Both confirmation links resolve a row by token hash:
 *   - confirm-new : WHERE new_token_hash    = ?
 *   - revoke      : WHERE revoke_token_hash = ?
 *
 * Without these the queries fall back to a full table scan of
 * sg_user_email_change on every click. Idempotent so it is safe to re-run.
 */
class EmailChangeTokenIndexes extends Migration
{
    public function up()
    {
        $table = $this->db->prefixTable('user_email_change');

        $this->addIndex($table, 'new_token_hash', 'idx_email_change_new_token');
        $this->addIndex($table, 'revoke_token_hash', 'idx_email_change_revoke_token');
    }

    public function down()
    {
        $table = $this->db->prefixTable('user_email_change');

        $this->dropIndex($table, 'idx_email_change_new_token');
        $this->dropIndex($table, 'idx_email_change_revoke_token');
    }

    private function addIndex(string $table, string $column, string $name): void
    {
        if ($this->hasIndex($table, $name)) {
            return;
        }

        $this->db->query("ALTER TABLE `{$table}` ADD INDEX `{$name}` (`{$column}`)");
    }

    private function dropIndex(string $table, string $name): void
    {
        if (!$this->hasIndex($table, $name)) {
            return;
        }

        $this->db->query("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
    }

    private function hasIndex(string $table, string $name): bool
    {
        try {
            $rows = $this->db->query('SHOW INDEX FROM `' . $table . '` WHERE Key_name = ?', [$name])->getResultArray();
        } catch (\Throwable $e) {
            return false;
        }

        return $rows !== [];
    }
}
