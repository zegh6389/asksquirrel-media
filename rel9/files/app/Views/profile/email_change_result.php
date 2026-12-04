<?php
/**
 * Standalone result page for the two emailed links:
 *   - confirm-new (the new address confirms it can receive mail)
 *   - revoke      (the old address cancels a scheduled change)
 *
 * Rendered without the dashboard chrome because these links are opened from
 * mail clients, often on a device where the user is not signed in.
 *
 * @var string $action 'confirm' | 'revoke'
 * @var string $result 'ok' | 'invalid' | 'expired'
 * @var string $title
 */
$ok      = ($result === 'ok');
$expired = ($result === 'expired');

if ($action === 'revoke') {
    $heading = $ok ? 'Email change cancelled' : ($expired ? 'Too late to cancel' : 'This link is not valid');
    // `expired` here means the cancellation deadline passed — it does NOT prove
    // the sweep has already applied the change, so never say it has.
    $body    = $ok
        ? 'The scheduled change was cancelled. Your AskSquirrel account keeps its current email address and nothing else has changed.'
        : ($expired
            ? 'The deadline to cancel this change has passed. Check your profile for the current status of your address — if the change has not been applied yet, contact support immediately.'
            : 'This cancellation link is invalid or has already been used. Check the status of your email change on your profile, and contact support if you did not expect it.');
} else {
    $heading = $ok ? 'Email address confirmed' : ($expired ? 'This link has expired' : 'This link is not valid');
    // Confirming the NEW address is only one of the two required steps, so the
    // "ok" copy must not claim the change is already scheduled.
    $body    = $ok
        ? 'Thank you — your new address is confirmed. The change is scheduled once the code sent to your current address is also confirmed; both addresses are emailed when it takes effect. If you have not entered that code yet, do it from your profile.'
        : ($expired
            ? 'This confirmation link has expired. Start the change again from your profile and we will send a fresh link.'
            : 'This confirmation link is invalid or has already been used. Check the status of your email change on your profile.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= esc($heading) ?> · AskSquirrel</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #f6f7f9;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            color: #1f2937;
        }
        .card {
            width: 100%;
            max-width: 520px;
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 14px;
            padding: 32px 28px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, .06);
        }
        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 44px;
            height: 44px;
            border-radius: 50%;
            font-size: 22px;
            margin-bottom: 16px;
            background: <?= $ok ? '#e8f5ee' : ($expired ? '#fdf3e3' : '#fdecec') ?>;
            color: <?= $ok ? '#1f7a4d' : ($expired ? '#9a6205' : '#b3261e') ?>;
        }
        h1 { font-size: 21px; line-height: 1.3; margin: 0 0 12px; }
        p { font-size: 15px; line-height: 1.6; margin: 0 0 20px; color: #4b5563; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; }
        a.btn {
            display: inline-block;
            padding: 10px 18px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            background: #111827;
            color: #ffffff;
        }
        a.btn.secondary { background: #ffffff; color: #111827; border: 1px solid #d1d5db; }
        .brand { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: #9ca3af; margin-bottom: 22px; }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">AskSquirrel</div>
        <div class="badge"><?= $ok ? '&#10003;' : ($expired ? '&#33;' : '&#215;') ?></div>
        <h1><?= esc($heading) ?></h1>
        <p><?= esc($body) ?></p>
        <div class="actions">
            <a class="btn" href="<?= esc(site_url('profile')) ?>">Go to my profile</a>
            <a class="btn secondary" href="<?= esc(site_url('login')) ?>">Sign in</a>
        </div>
    </main>
</body>
</html>
