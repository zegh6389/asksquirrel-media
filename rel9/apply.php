<?php
/**
 * One-shot release applier for the email-change fix.
 * Copied the staged tree into the app root, ensures the two tables exist with
 * the right shape, adds the lookup indexes, widens the audit ENUM, then can
 * remove itself and the staged tree.
 */
$TOKEN = '977963ae69cb63bbc579c65f87533a41';
if (!hash_equals($TOKEN, (string) ($_GET['t'] ?? ''))) {
    http_response_code(403);
    exit('forbidden');
}

$base = __DIR__;

// The staged tree is cloned under the document root (_rel9/rel9), so walk up
// until the real application root is found instead of assuming one level.
$root = $base;
while ($root !== '/' && $root !== '' && !is_file($root . '/index.php')) {
    $root = dirname($root);
}

header('Content-Type: application/json');
$out = ['apply_version' => 'v7', 'files' => [], 'db' => [], 'table' => []];

/* ---------- 1. files ---------- */
$src = $base . '/files';
$it  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel  = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
    $dest = $root . '/' . $rel;
    if (!is_dir(dirname($dest))) {
        @mkdir(dirname($dest), 0755, true);
    }
    $ok = copy($f->getPathname(), $dest);
    clearstatcache(true, $dest);
    $out['files'][$rel] = [
        'copy'   => $ok ? 'ok' : 'FAIL',
        'sha256' => $ok ? hash_file('sha256', $dest) : null,
        'bytes'  => $ok ? filesize($dest) : 0,
    ];
}

/* ---------- 2. database ---------- */
$envPath = dirname($root) . '/.env.persistent';
$out['root'] = $root;
$out['env_readable'] = is_readable($envPath);
$cfg = [];
if (is_readable($envPath)) {
    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $cfg[trim($k)] = trim(trim($v), "\"'");
    }
}

$host = $cfg['database.default.hostname'] ?? 'localhost';
$port = $cfg['database.default.port'] ?? '3306';
$name = $cfg['database.default.database'] ?? '';
$user = $cfg['database.default.username'] ?? '';
$pass = $cfg['database.default.password'] ?? '';
$pref = $cfg['database.default.DBPrefix'] ?? 'sg_';

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 15,
    ]);

    $tChange = $pref . 'user_email_change';
    $tAudit  = $pref . 'user_email_audit';

    $pdo->exec("CREATE TABLE IF NOT EXISTS `{$tChange}` (
        `user_id`           INT          NOT NULL,
        `old_email`         VARCHAR(255) NOT NULL,
        `new_email`         VARCHAR(255) NOT NULL,
        `old_code_hash`     CHAR(60)     NULL DEFAULT NULL,
        `old_verified_at`   DATETIME     NULL DEFAULT NULL,
        `new_token_hash`    CHAR(64)     NULL DEFAULT NULL,
        `new_verified_at`   DATETIME     NULL DEFAULT NULL,
        `activates_at`      DATETIME     NULL DEFAULT NULL,
        `revoke_token_hash` CHAR(64)     NULL DEFAULT NULL,
        `expires_at`        DATETIME     NOT NULL,
        `attempts`          TINYINT UNSIGNED NOT NULL DEFAULT 0,
        `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`user_id`),
        KEY `idx_email_change_activates` (`activates_at`),
        KEY `idx_email_change_expires`   (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `{$tAudit}` (
        `audit_id`   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id`    INT             NOT NULL,
        `action`     ENUM('request_change','old_verified','new_verified','activated',
                          'revoked','expired','cancelled','admin_override',
                          'code_resent','link_resent') NOT NULL,
        `old_email`  VARCHAR(255) NULL DEFAULT NULL,
        `new_email`  VARCHAR(255) NULL DEFAULT NULL,
        `source`     VARCHAR(32)  NOT NULL,
        `ip`         VARCHAR(45)  NULL DEFAULT NULL,
        `user_agent` VARCHAR(255) NULL DEFAULT NULL,
        `notes`      TEXT         NULL DEFAULT NULL,
        `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`audit_id`),
        KEY `idx_eaudit_user` (`user_id`, `created_at`),
        KEY `idx_eaudit_action` (`action`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $idx = [];
    foreach ($pdo->query("SHOW INDEX FROM `{$tChange}`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $idx[$r['Key_name']] = true;
    }
    foreach ([
        'idx_email_change_new_token'    => 'new_token_hash',
        'idx_email_change_revoke_token' => 'revoke_token_hash',
    ] as $iname => $col) {
        if (!isset($idx[$iname])) {
            $pdo->exec("ALTER TABLE `{$tChange}` ADD INDEX `{$iname}` (`{$col}`)");
            $out['db'][] = "added index {$iname}";
        } else {
            $out['db'][] = "index {$iname} present";
        }
    }

    $pdo->exec("ALTER TABLE `{$tAudit}` MODIFY `action` ENUM(
        'request_change','old_verified','new_verified','activated',
        'revoked','expired','cancelled','admin_override',
        'code_resent','link_resent') NOT NULL");
    $out['db'][] = 'audit enum widened';

    $out['env_keys'] = array_values(array_filter(array_keys($cfg), static function ($k) {
        return (bool) preg_match('/(CRON|EMAIL_CHANGE|SMTP|mail)/i', $k);
    }));
    $out['table']['pending_rows'] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tChange}`")->fetchColumn();
    $out['table']['audit_rows']   = (int) $pdo->query("SELECT COUNT(*) FROM `{$tAudit}`")->fetchColumn();
    $out['db'][] = 'ok';
} catch (Throwable $e) {
    $out['db'][] = 'ERR: ' . $e->getMessage();
}

/* ---------- 2b. env keys (opt-in) ---------- */
if (($_GET['setkey'] ?? '') === '1') {
    // index.php may restore .env from .env.persistent (or not), so write the
    // key to every env file that exists and is writable.
    $envFiles = array_values(array_filter(
        [$root . '/.env', dirname($root) . '/.env.persistent'],
        static function ($f) { return is_file($f) && is_writable($f); }
    ));
    $out['env_files'] = array_map(static function ($f) { return basename($f); }, $envFiles);

    $newKey = null;
    foreach ($envFiles as $file) {
        $body = (string) file_get_contents($file);

        // Rewrite, never append: duplicate keys make dotenv and any other
        // parser disagree about which value wins.
        $body = preg_replace('/^\s*CRON_SECRET_KEY\s*=.*$/m', '', $body);
        $body = preg_replace('/^\s*EMAIL_CHANGE_DELAY_HOURS\s*=.*$/m', '', $body);

        if ($newKey === null) {
            $newKey = bin2hex(random_bytes(24));
        }

        $buf = (substr($body, -1) === "\n" || $body === '' ? '' : "\n")
             . "CRON_SECRET_KEY={$newKey}\n"
             . "EMAIL_CHANGE_DELAY_HOURS=48\n";

        $ok = file_put_contents($file, $body . $buf, LOCK_EX);
        $out['env_write'][basename($file)] = $ok === false ? 'FAIL' : 'rewritten';
        $cfg['CRON_SECRET_KEY'] = $newKey;
        $cfg['EMAIL_CHANGE_DELAY_HOURS'] = '48';
    }
    $out['cron_key_len'] = $newKey === null ? 0 : strlen($newKey);
}

if (($_GET['selftest'] ?? '') === '1') {
    $k = (string) ($cfg['CRON_SECRET_KEY'] ?? '');
    $out['cron_key_len'] = strlen($k);
    $u = 'https://www.asksquirrel.tech/_cron/email-change/activate?key=' . urlencode($k);
    $ctx = stream_context_create([
        'http' => ['timeout' => 90, 'ignore_errors' => true, 'header' => "User-Agent: release-selftest\r\n"],
        'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
    ]);
    $resp = @file_get_contents($u, false, $ctx);
    $out['selftest_http'] = $http_response_header[0] ?? 'no-response';
    $out['selftest_body'] = substr((string) $resp, 0, 400);
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

/* ---------- 3. cleanup ---------- */
if (($_GET['clean'] ?? '') === '1') {
    $rm = function (string $p) use (&$rm) {
        if (is_dir($p)) {
            foreach (scandir($p) as $e) {
                if ($e !== '.' && $e !== '..') {
                    $rm($p . '/' . $e);
                }
            }
            @rmdir($p);
        } elseif (is_file($p)) {
            @unlink($p);
        }
    };
    $rm($base);
    exit;
}
