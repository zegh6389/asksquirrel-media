<?php
ini_set('display_errors','1'); error_reporting(E_ALL);
$t = $_GET['t'] ?? '';
if ($t !== '977963ae69cb63bbc579c65f87533a41') { http_response_code(403); exit('no'); }
$base = dirname(dirname(__DIR__));           // docroot
$envCandidates = [$base . '/.env', dirname($base) . '/.env.persistent'];
$cfg = [];
foreach ($envCandidates as $f) {
    if (!is_file($f)) continue;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $cfg[trim($k)] = trim($v, " \t\"'");
    }
}
$out = ['env_files' => array_map('basename', array_filter($envCandidates, 'is_file'))];
$host = $cfg['database.default.hostname'] ?? ($cfg['database.hostname'] ?? 'localhost');
$user = $cfg['database.default.username'] ?? ($cfg['database.username'] ?? '');
$pass = $cfg['database.default.password'] ?? ($cfg['database.password'] ?? '');
$name = $cfg['database.default.database'] ?? ($cfg['database.database'] ?? '');
$port = (int) ($cfg['database.default.port'] ?? ($cfg['database.port'] ?? 3306));
try { $db = @new mysqli($host, $user, $pass, $name, $port);
if ($db->connect_errno) { echo json_encode(['db_error' => $db->connect_error]); exit; }
$db->set_charset('utf8mb4'); } catch (\Throwable $e) { echo json_encode(['fatal'=>$e->getMessage()]); exit; }
$out['db'] = $name;

$want = ['awaiszegham374@gmail.com', 'contact@asksquirrel.tech', 'davidobrain888@gmail.com'];
$in = implode(',', array_fill(0, count($want), '?'));
$sql = "SELECT userID, email, LOWER(email) le, username FROM sg_users WHERE LOWER(email) IN ($in) ORDER BY userID";
$st = $db->prepare($sql);
$refs = []; foreach ($want as $i => $v) { $refs[$i] = &$want[$i]; }
$st->bind_param(str_repeat('s', count($want)), ...$refs);
$st->execute();
$res = $st->get_result();
$rows = [];
while ($r = $res->fetch_assoc()) { $r['email'] = preg_replace('/(^.).*(@.*$)/', '$1***$2', $r['email']); $rows[] = $r; }
$out['users'] = $rows;

$out['pending'] = [];
if ($r2 = $db->query("SELECT id, user_id, old_email, new_email, old_verified_at, new_verified_at, activates_at, created_at, expires_at, attempts FROM sg_user_email_change ORDER BY id DESC LIMIT 10")) {
    while ($x = $r2->fetch_assoc()) {
        $x['old_email'] = preg_replace('/(^.).*(@.*$)/', '$1***$2', $x['old_email']);
        $x['new_email'] = preg_replace('/(^.).*(@.*$)/', '$1***$2', $x['new_email']);
        $out['pending'][] = $x;
    }
}
$out['email_log'] = [];
if ($r3 = $db->query("SELECT id, to_email, subject, status, created_at FROM sg_email_log ORDER BY id DESC LIMIT 12")) {
    while ($x = $r3->fetch_assoc()) {
        $x['to_email'] = preg_replace('/(^.).*(@.*$)/', '$1***$2', $x['to_email']);
        $out['email_log'][] = $x;
    }
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
