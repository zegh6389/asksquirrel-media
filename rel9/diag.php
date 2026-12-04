<?php
ini_set('display_errors','0'); error_reporting(E_ALL);
$t = $_GET['t'] ?? '';
if ($t !== '977963ae69cb63bbc579c65f87533a41') { http_response_code(403); exit('no'); }
$base = dirname(dirname(__DIR__));
$cfg = [];
foreach ([$base . '/.env', dirname($base) . '/.env.persistent'] as $f) {
    if (!is_file($f)) continue;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $cfg[trim($k)] = trim($v, " \t\"'");
    }
}
$out = [];
try {
    $db = new mysqli(
        $cfg['database.default.hostname'] ?? 'localhost',
        $cfg['database.default.username'] ?? '',
        $cfg['database.default.password'] ?? '',
        $cfg['database.default.database'] ?? '',
        (int) ($cfg['database.default.port'] ?? 3306)
    );
    $db->set_charset('utf8mb4');
} catch (\Throwable $e) { echo json_encode(['db_error' => $e->getMessage()]); exit; }

function q($db, $sql, $mask = []) {
    try {
        $r = $db->query($sql);
        if (!$r) return ['error' => $db->error];
        $rows = [];
        while ($x = $r->fetch_assoc()) {
            foreach ($mask as $m) if (isset($x[$m])) $x[$m] = preg_replace('/(^.).*(@.*$)/', '$1***$2', $x[$m]);
            $rows[] = $x;
        }
        return $rows;
    } catch (\Throwable $e) { return ['exception' => $e->getMessage()]; }
}

$out['users'] = q($db, "SELECT userID, email, username, status FROM sg_users WHERE LOWER(email) IN ('awaiszegham374@gmail.com','contact@asksquirrel.tech','davidobrain888@gmail.com') ORDER BY userID", ['email']);
$out['overlap_check'] = q($db, "SELECT COUNT(*) c FROM sg_users WHERE LOWER(email)='awaiszegham374@gmail.com'");
$out['pending_cols'] = q($db, "SHOW COLUMNS FROM sg_user_email_change");
$out['pending'] = q($db, "SELECT * FROM sg_user_email_change ORDER BY created_at DESC LIMIT 8", ['old_email','new_email']);
$out['log_cols'] = q($db, "SHOW COLUMNS FROM sg_email_log");
$out['email_log'] = q($db, "SELECT * FROM sg_email_log ORDER BY 1 DESC LIMIT 10", ['to_email','recipient','email']);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
