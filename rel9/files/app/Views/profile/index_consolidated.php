<?php
$uri_path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri_segments = explode('/', $uri_path);

$this->db = \Config\Database::connect();
$this->slaveDB = \Config\Database::connect('slave');
$userModel = new \App\Models\UserModel();

$userID = @$_SESSION['userID'];
$userdata1 = $this->slaveDB->table('sg_users')
    ->where('userID', $userID)
    ->get()
    ->getResult();
$userdata = $resultVal = $userdata1['0'] ?? null;
$userdata = json_decode(json_encode($userdata), true);
?>

<!DOCTYPE html>
<html <?= locale_html_attrs() ?>>

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="User Profile Management">
    <meta name="keywords" content="profile,settings">
    <meta name="author" content="swiftly">
    <base href="<?= base_url() ?>cdn/assets/">
    <title><?= esc(lang('Profile.title_with_brand')) ?></title>

    <!-- Styles -->
    <link href="https://fonts.googleapis.com/css?family=Poppins:400,500,700,800&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
    <!-- Bootstrap 5.3 CSS + JS bundle in <head> so top_navigation dropdowns
         work and the global is available to inline body scripts. -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= base_url('cdn/assets/css/brand-tokens.css') ?>?v=<?= ASSET_TOKENS_V ?>">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <link href="<?= base_url() ?>cdn/assets/plugins/fontawesome2/css/all.min.css" rel="stylesheet">
    <link href="<?= base_url() ?>cdn/assets/plugins/perfectscroll/perfect-scrollbar.css" rel="stylesheet">
    <link href="<?= base_url() ?>cdn/assets/plugins/pace/pace.css" rel="stylesheet">
    <link href="<?= base_url() ?>cdn/assets/css/main.min.css?v=<?= ASSET_CSS_V ?>" rel="stylesheet">
    <link href="<?= base_url() ?>cdn/assets/css/custom.css?v=<?= ASSET_CUSTOM_V ?>" rel="stylesheet">

    <link rel="icon" href="<?= base_url() ?>cdn/assets/images/favicon.png">

    <style>
        .profile-section {
            background: #fff;
            border-radius: 10px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
        }

        .profile-photo {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            object-fit: cover;
            border: 4px solid #eae2d7;
        }

        .form-label {
            font-weight: 600;
            color: #332e29;
        }

        .btn-primary {
            background: linear-gradient(135deg, #983523, #822a1a);
            border: none;
            font-weight: 600;
        }

        .danger-zone {
            border: 2px solid #dc3545;
            background: #fff5f5;
        }

        .api-key-display {
            font-family: 'Courier New', monospace;
            word-break: break-all;
        }

        /* Clean layout without sidebar */
        html,
        body {
            height: 100%;
            margin: 0;
            padding: 0;
        }

        body {
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        .main-content {
            flex: 1;
            display: flex;
            flex-direction: column;
        }

        .main-wrapper {
            flex: 1;
        }

        /* Fix navbar title stacking */
        .navbar-title {
            display: inline-block !important;
            white-space: nowrap !important;
            vertical-align: middle !important;
        }

        .navbar-brand {
            display: flex !important;
            align-items: center !important;
        }
    </style>

    <!-- AskSquirrel tour engine — auto-detects page from URL and fires the
         matching tour. This view doesn't include the global header so the
         engine has to be loaded explicitly. -->
    <script src="<?= base_url('cdn/marketing/js/onboarding/onboarding_tour.js') ?>?v=2026050315" defer></script>
</head>

<body class="">
    <!-- Load jQuery first for top navigation dropdowns -->
    <script src="<?= base_url() ?>cdn/assets/plugins/jquery/jquery-3.4.1.min.js"></script>

    <!-- Top Navigation Layout -->
    <?= view('components/top_navigation', [
        'userdata' => $userdata ?? [],
        'base_url' => base_url(),
        'page_title' => lang('Profile.title')
    ]) ?>

    <!-- Main Content Container -->
    <div class="main-content">
        <div class="container-fluid" style="padding-top: 1rem; padding-left: 1rem; padding-right: 1rem;">

            <div class="main-wrapper">
                <div class="page-header-row">
                    <div>
                        <h4 style="margin:0;font-weight:700;color:#332e29;font-size:1.5rem;line-height:1.2;letter-spacing:-0.01em"><i class="fas fa-user-circle me-2" style="color:#983523"></i><?= esc(lang('Profile.title')) ?></h4>
                        <p class="text-muted mb-0" style="font-size:13px"><?= esc(lang('Profile.subtitle')) ?></p>
                    </div>
                </div>

                <div class="row">
                    <div class="col-12">

                        <!-- Success/Error Messages -->
                        <?php if (session()->getFlashdata('success')): ?>
                            <div class="alert alert-success alert-dismissible fade show" role="alert">
                                <i class="fas fa-check-circle me-2"></i>
                                <?= session()->getFlashdata('success') ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php endif; ?>

                        <?php if (session()->getFlashdata('error')): ?>
                            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                <i class="fas fa-exclamation-circle me-2"></i>
                                <?= session()->getFlashdata('error') ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php endif; ?>

                        <!-- Profile Photo Section - HIDDEN (Non-functional) -->
                        <?php /*
<div class="profile-section">
<div class="border-bottom pb-3 mb-4">
<h4 class="mb-0 d-flex align-items-center">
<i class="fas fa-user-circle me-2"></i>Profile Photo
</h4>
</div>
<div class="row align-items-center">
<div class="col-md-3 text-center">
<img src="<?= base_url() . ($user['profilePhoto'] ?: 'cdn/assets/images/avatars/profile-image.png') ?>"
alt="Profile Photo" class="profile-photo" id="profile-photo-preview">
</div>
<div class="col-md-9">
<form action="<?= site_url('profile/upload-photo') ?>" method="post"
enctype="multipart/form-data" id="photo-upload-form">
<?= csrf_field() ?>
<div class="mb-3">
<label for="profile_photo" class="form-label">Upload New Photo</label>
<input type="file" class="form-control" id="profile_photo"
   name="profile_photo" accept="image/*" onchange="previewPhoto(this)">
<div class="form-text">Supported formats: JPEG, PNG, GIF. Max size: 2MB
</div>
</div>
<button type="submit" class="btn btn-primary">
<i class="fas fa-upload me-2"></i>Upload Photo
</button>
</form>
<?php if (session()->getFlashdata('photo_error')): ?>
<div class="alert alert-danger mt-2">
<?= session()->getFlashdata('photo_error') ?>
</div>
<?php endif; ?>
</div>
</div>
</div>
*/ ?>

                        <!-- Personal Information Section - HIDDEN (Non-functional) -->
                        <?php /*
<div class="profile-section">
<div class="border-bottom pb-3 mb-4">
<h4 class="mb-0 d-flex align-items-center">
<i class="fas fa-user me-2"></i>Personal Information
</h4>
</div>
<form action="<?= site_url('profile/update') ?>" method="post" id="profile-form">
<?= csrf_field() ?>
<div class="row">
<div class="col-md-6">
<div class="mb-3">
<label for="firstname" class="form-label">First Name *</label>
<input type="text" class="form-control" id="firstname" name="firstname"
   value="<?= old('firstname', $user['firstname'] ?? '') ?>" required>
<?php if (session()->getFlashdata('errors')['firstname'] ?? false): ?>
   <div class="invalid-feedback d-block">
       <?= session()->getFlashdata('errors')['firstname'] ?>
   </div>
<?php endif; ?>
</div>
</div>
<div class="col-md-6">
<div class="mb-3">
<label for="lastname" class="form-label">Last Name *</label>
<input type="text" class="form-control" id="lastname" name="lastname"
   value="<?= old('lastname', $user['lastname'] ?? '') ?>" required>
<?php if (session()->getFlashdata('errors')['lastname'] ?? false): ?>
   <div class="invalid-feedback d-block">
       <?= session()->getFlashdata('errors')['lastname'] ?>
   </div>
<?php endif; ?>
</div>
</div>
</div>
<div class="row">
<div class="col-md-6">
<div class="mb-3">
<label for="email" class="form-label">Email Address *</label>
<input type="email" class="form-control" id="email" name="email"
   value="<?= old('email', $user['email'] ?? '') ?>" required>
<?php if (session()->getFlashdata('errors')['email'] ?? false): ?>
   <div class="text-danger small mt-1">
       <?= session()->getFlashdata('errors')['email'] ?>
   </div>
<?php endif; ?>
</div>
</div>
<div class="col-md-6">
<div class="mb-3">
<label for="mobile" class="form-label">Mobile Phone *</label>
<input type="tel" class="form-control" id="mobile" name="mobile"
   value="<?= old('mobile', $user['mobile'] ?? '') ?>" required>
<?php if (session()->getFlashdata('errors')['mobile'] ?? false): ?>
   <div class="text-danger small mt-1">
       <?= session()->getFlashdata('errors')['mobile'] ?>
   </div>
<?php endif; ?>
</div>
</div>
</div>
<div class="row">
<div class="col-md-6">
<div class="mb-3">
<label for="username" class="form-label">Username *</label>
<input type="text" class="form-control" id="username" name="username"
   value="<?= old('username', $user['username'] ?? '') ?>" required>
<?php if (session()->getFlashdata('errors')['username'] ?? false): ?>
   <div class="text-danger small mt-1">
       <?= session()->getFlashdata('errors')['username'] ?>
   </div>
<?php endif; ?>
</div>
</div>
</div>
<div class="text-end">
<button type="submit" class="btn btn-primary">
<i class="fas fa-save me-2"></i>Save Changes
</button>
</div>
</form>
</div>
*/ ?>

                        <!-- Contact Information Section - HIDDEN (Non-functional) -->
                        <?php /*
<div class="profile-section">
<div class="border-bottom pb-3 mb-4">
<h4 class="mb-0 d-flex align-items-center">
<i class="fas fa-map-marker-alt me-2"></i>Contact Information
</h4>
</div>
<form action="<?= site_url('profile/update') ?>" method="post" id="contact-form">
<?= csrf_field() ?>
<div class="row">
<div class="col-md-6">
<div class="mb-3">
<label for="country" class="form-label">Country</label>
<input type="text" class="form-control" id="country" name="country"
   value="<?= old('country', $user['country'] ?? '') ?>">
</div>
</div>
<div class="col-md-6">
<div class="mb-3">
<label for="state" class="form-label">State/Province</label>
<input type="text" class="form-control" id="state" name="state"
   value="<?= old('state', $user['state'] ?? '') ?>">
</div>
</div>
</div>
<div class="row">
<div class="col-md-6">
<div class="mb-3">
<label for="city" class="form-label">City</label>
<input type="text" class="form-control" id="city" name="city"
   value="<?= old('city', $user['city'] ?? '') ?>">
</div>
</div>
<div class="col-md-6">
<div class="mb-3">
<label for="zip" class="form-label">ZIP/Postal Code</label>
<input type="text" class="form-control" id="zip" name="zip"
   value="<?= old('zip', $user['zip'] ?? '') ?>">
</div>
</div>
</div>
<div class="mb-3">
<label for="address" class="form-label">Full Address</label>
<textarea class="form-control" id="address" name="address"
rows="3"><?= old('address', $user['address'] ?? '') ?></textarea>
</div>
<div class="text-end">
<button type="submit" class="btn btn-primary">
<i class="fas fa-save me-2"></i>Save Changes
</button>
</div>
</form>
</div>
*/ ?>

                        <!-- Personal Information Section -->
                        <div class="profile-section">
                            <div class="border-bottom pb-3 mb-4">
                                <h4 class="mb-0 d-flex align-items-center">
                                    <i class="fas fa-user me-2"></i><?= esc(lang('Profile.personal_info')) ?>
                                </h4>
                                <p class="text-muted mb-0 mt-1" style="font-size:13px"><?= esc(lang('Profile.personal_info_subtitle')) ?></p>
                            </div>
                            <form action="<?= site_url('profile/update') ?>" method="post" id="profile-form">
                                <?= csrf_field() ?>
                                <?php $pErrors = session()->getFlashdata('errors') ?: []; ?>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="firstname" class="form-label"><?= esc(lang('Profile.first_name')) ?> *</label>
                                            <input type="text" class="form-control" id="firstname" name="firstname"
                                                value="<?= esc(old('firstname', $user['firstname'] ?? ''), 'attr') ?>"
                                                title="<?= esc(lang('Profile.tt_first_name'), 'attr') ?>" required>
                                            <?php if (!empty($pErrors['firstname'])): ?><div class="text-danger small mt-1"><?= esc($pErrors['firstname']) ?></div><?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="lastname" class="form-label"><?= esc(lang('Profile.last_name')) ?> *</label>
                                            <input type="text" class="form-control" id="lastname" name="lastname"
                                                value="<?= esc(old('lastname', $user['lastname'] ?? ''), 'attr') ?>"
                                                title="<?= esc(lang('Profile.tt_last_name'), 'attr') ?>" required>
                                            <?php if (!empty($pErrors['lastname'])): ?><div class="text-danger small mt-1"><?= esc($pErrors['lastname']) ?></div><?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="mobile" class="form-label"><?= esc(lang('Profile.mobile_phone')) ?></label>
                                            <input type="tel" class="form-control" id="mobile" name="mobile"
                                                value="<?= esc(old('mobile', $user['mobile'] ?? ''), 'attr') ?>"
                                                title="<?= esc(lang('Profile.tt_mobile'), 'attr') ?>">
                                            <?php if (!empty($pErrors['mobile'])): ?><div class="text-danger small mt-1"><?= esc($pErrors['mobile']) ?></div><?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="username" class="form-label"><?= esc(lang('Profile.username')) ?></label>
                                            <input type="text" class="form-control" id="username"
                                                value="<?= esc($user['username'] ?? '', 'attr') ?>"
                                                title="<?= esc(lang('Profile.tt_username'), 'attr') ?>" readonly disabled>
                                            <div class="form-text"><?= esc(lang('Profile.username_locked')) ?></div>
                                        </div>
                                    </div>
                                </div>
                                <div class="text-end">
                                    <button type="submit" class="btn btn-primary" title="<?= esc(lang('Profile.tt_save_personal'), 'attr') ?>">
                                        <i class="fas fa-save me-2"></i><?= esc(lang('Profile.save_changes')) ?>
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Email Address Section (verified change) -->
                        <?php
                            $emailErr    = session()->getFlashdata('email_error');
                            $stage       = $email_change['stage'] ?? null;
                            $pendingMail = $email_change['new_email'] ?? null;
                            $activatesAt = $email_change['activates_at'] ?? null;
                            $attempts    = $email_change['attempts_left'] ?? 5;
                        ?>
                        <div class="profile-section">
                            <div class="border-bottom pb-3 mb-4">
                                <h4 class="mb-0 d-flex align-items-center">
                                    <i class="fas fa-envelope me-2"></i><?= esc(lang('Profile.email_address')) ?>
                                </h4>
                                <p class="text-muted mb-0 mt-1" style="font-size:13px"><?= esc(lang('Profile.email_section_subtitle')) ?></p>
                            </div>

                            <?php if ($emailErr): ?>
                                <div class="alert alert-danger"><i class="fas fa-exclamation-circle me-2"></i><?= esc($emailErr) ?></div>
                            <?php endif; ?>

                            <div class="mb-3">
                                <label class="form-label"><?= esc(lang('Profile.current_email')) ?></label>
                                <div class="form-control-plaintext"><?= esc($user['email'] ?? lang('Profile.na')) ?></div>
                            </div>

                            <?php if ($stage === 'code'): ?>
                                <!-- Step 2 of 3: prove control of the OLD mailbox -->
                                <div class="alert alert-info" data-persist="1">
                                    <i class="fas fa-info-circle me-2"></i>
                                    <?= esc(lang('Profile.code_sent_to')) ?>
                                    <strong><?= esc($user['email'] ?? lang('Profile.your_current_email')) ?></strong>.
                                    <br><?= esc(lang('Profile.changing_to')) ?> <strong><?= esc((string) $pendingMail) ?></strong>
                                    <br><small>Enter the 6-digit code to confirm. It expires 15 minutes after it was sent &middot; <?= (int) $attempts ?> attempt(s) left.</small>
                                </div>
                                <form action="<?= site_url('profile/email/confirm') ?>" method="post" id="emailConfirmForm">
                                    <?= csrf_field() ?>
                                    <label for="code" class="form-label"><?= esc(lang('Profile.verification_code')) ?> *</label>
                                    <div class="row g-2 align-items-start">
                                        <div class="col-md-7">
                                            <input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6"
                                                   class="form-control" id="code" name="code" autocomplete="one-time-code"
                                                   title="<?= esc(lang('Profile.tt_verification_code'), 'attr') ?>" required>
                                        </div>
                                        <div class="col-md-5">
                                            <button type="submit" class="btn btn-success w-100"
                                                    title="<?= esc(lang('Profile.tt_confirm_email'), 'attr') ?>">
                                                <i class="fas fa-check me-2"></i><?= esc(lang('Profile.confirm_change')) ?>
                                            </button>
                                        </div>
                                    </div>
                                </form>
                                <form action="<?= site_url('profile/email/resend') ?>" method="post" class="mt-2">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="which" value="code">
                                    <button type="submit" class="btn btn-link p-0 small"><?= esc(lang('Profile.resend_code')) ?></button>
                                </form>

                                <form action="<?= site_url('profile/email/cancel') ?>" method="post" class="mt-2"
                                      onsubmit="return confirm('Cancel this email change? Your current address stays active.');">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-link p-0 small text-danger">Cancel this change</button>
                                </form>

                            <?php elseif ($stage === 'link'): ?>
                                <!-- Step 3 of 3: prove the NEW mailbox receives mail -->
                                <div class="alert alert-info" data-persist="1">
                                    <i class="fas fa-paper-plane me-2"></i>
                                    We sent a confirmation link to <strong><?= esc((string) $pendingMail) ?></strong>.
                                    <br><small>Open it on any device — you do not need to be signed in. The link expires in 48 hours.</small>
                                </div>
                                <form action="<?= site_url('profile/email/resend') ?>" method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="which" value="link">
                                    <button type="submit" class="btn btn-outline-primary btn-sm">
                                        <i class="fas fa-redo me-2"></i>Resend the confirmation link
                                    </button>
                                </form>

                                <form action="<?= site_url('profile/email/cancel') ?>" method="post" class="mt-2"
                                      onsubmit="return confirm('Cancel this email change? Your current address stays active.');">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-link p-0 small text-danger">Cancel this change</button>
                                </form>

                            <?php elseif ($stage === 'timer'): ?>
                                <!-- Scheduled: the old address has 48h to revoke -->
                                <div class="alert alert-success" data-persist="1">
                                    <i class="fas fa-clock me-2"></i>
                                    <strong>Change scheduled.</strong>
                                    Your account will switch to <strong><?= esc((string) $pendingMail) ?></strong>
                                    <?php if (!empty($activatesAt)): ?>
                                        at <strong><?= esc(date('M j, Y H:i', strtotime((string) $activatesAt))) ?></strong>
                                    <?php endif; ?>.
                                    <br><small>A cancellation link was emailed to your current address. Until then you can cancel the change from that email or right here.</small>
                                </div>

                                <form action="<?= site_url('profile/email/cancel') ?>" method="post" class="mt-2"
                                      onsubmit="return confirm('Cancel this email change? Your current address stays active.');">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-link p-0 small text-danger">Cancel this change</button>
                                </form>

                            <?php else: ?>
                                <!-- Step 1: request -->
                                <div id="emailChangePanel">
                                    <button type="button" class="btn btn-outline-primary" id="emailChangeToggle"
                                            title="<?= esc(lang('Profile.tt_change_email'), 'attr') ?>">
                                        <i class="fas fa-pen me-2"></i><?= esc(lang('Profile.change_email')) ?>
                                    </button>
                                    <form action="<?= site_url('profile/email/request') ?>" method="post" id="emailRequestForm" class="d-none mt-3">
                                        <?= csrf_field() ?>
                                        <label for="new_email" class="form-label"><?= esc(lang('Profile.new_email')) ?> *</label>
                                        <div class="row g-2 align-items-start">
                                            <div class="col-md-7">
                                                <input type="email" class="form-control mb-2" id="new_email" name="new_email"
                                                       title="<?= esc(lang('Profile.tt_new_email'), 'attr') ?>" required>
                                                <?php if (!empty($mfa_enabled)): ?>
                                                    <label for="mfa_code" class="form-label"><?= esc(lang('Profile.mfa_code_placeholder')) ?> *</label>
                                                    <input type="text" class="form-control" id="mfa_code" name="mfa_code"
                                                           maxlength="10" inputmode="numeric" autocomplete="one-time-code"
                                                           pattern="[0-9A-Z]{6,10}" required
                                                           style="font-family:monospace; letter-spacing:4px;">
                                                <?php endif; ?>
                                            </div>
                                            <div class="col-md-5">
                                                <button type="submit" class="btn btn-primary w-100"
                                                        title="<?= esc(lang('Profile.tt_send_code'), 'attr') ?>">
                                                    <i class="fas fa-paper-plane me-2"></i><?= esc(lang('Profile.send_code')) ?>
                                                </button>
                                            </div>
                                        </div>
                                        <div class="form-text"><?= esc(lang('Profile.email_change_help')) ?></div>
                                        <div class="form-text text-info small"><?= esc(lang('Profile.email_change_dual_confirm_notice')) ?></div>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Account Information Section -->
                        <div class="profile-section">
                            <div class="border-bottom pb-3 mb-4">
                                <h4 class="mb-0 d-flex align-items-center">
                                    <i class="fas fa-info-circle me-2"></i><?= esc(lang('Profile.account_info')) ?>
                                </h4>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.user_id')) ?></label>
                                        <div class="form-control-plaintext"><?= $user['userID'] ?? esc(lang('Profile.na')) ?></div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.account_status')) ?></label>
                                        <div>
                                            <span
                                                class="badge <?= ($user['isblock'] ?? 0) == 0 ? 'bg-success' : 'bg-danger' ?>">
                                                <?= ($user['isblock'] ?? 0) == 0 ? esc(lang('Profile.status_active')) : esc(lang('Profile.status_blocked')) ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.subscription_level')) ?></label>
                                        <div class="form-control-plaintext">
                                            <?= $user['subscription_level'] ?? esc(lang('Profile.subscription_freemium')) ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.member_since')) ?></label>
                                        <div class="form-control-plaintext">
                                            <?php
                                            $memberSince = lang('Profile.na');
                                            if (isset($user['registered_at']) && !empty($user['registered_at'])) {
                                                $memberSince = date('F j, Y', strtotime($user['registered_at']));
                                            } elseif (isset($user['created_at']) && !empty($user['created_at'])) {
                                                // Handle both timestamp and datetime string formats
                                                if (is_numeric($user['created_at'])) {
                                                    $memberSince = date('F j, Y', (int) $user['created_at']);
                                                } else {
                                                    $memberSince = date('F j, Y', strtotime($user['created_at']));
                                                }
                                            } elseif (isset($user['datetime']) && !empty($user['datetime'])) {
                                                // Handle both timestamp and datetime string formats
                                                if (is_numeric($user['datetime'])) {
                                                    $memberSince = date('F j, Y', (int) $user['datetime']);
                                                } else {
                                                    $memberSince = date('F j, Y', strtotime($user['datetime']));
                                                }
                                            }
                                            echo $memberSince;
                                            ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.last_updated')) ?></label>
                                        <div class="form-control-plaintext">
                                            <?php
                                            $lastUpdated = lang('Profile.na');
                                            if (isset($user['updated_at']) && !empty($user['updated_at'])) {
                                                // Handle both timestamp and datetime string formats
                                                if (is_numeric($user['updated_at'])) {
                                                    $lastUpdated = date('F j, Y', (int) $user['updated_at']);
                                                } else {
                                                    $lastUpdated = date('F j, Y', strtotime($user['updated_at']));
                                                }
                                            } elseif (isset($user['datetime']) && !empty($user['datetime'])) {
                                                // Handle both timestamp and datetime string formats
                                                if (is_numeric($user['datetime'])) {
                                                    $lastUpdated = date('F j, Y', (int) $user['datetime']);
                                                } else {
                                                    $lastUpdated = date('F j, Y', strtotime($user['datetime']));
                                                }
                                            }
                                            echo $lastUpdated;
                                            ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>


                        <!-- Quick Links Section -->
                        <div class="profile-section">
                            <div class="border-bottom pb-3 mb-4">
                                <h4 class="mb-0 d-flex align-items-center">
                                    <i class="fas fa-external-link-alt me-2"></i><?= esc(lang('Profile.quick_links')) ?>
                                </h4>
                            </div>
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="text-center">
                                        <?php if ((session()->get('user_role') === 'parent') && !(session()->get('is_parent_admin') ?? false)) : ?>
                                            <a href="<?= site_url('agent_builder/billing') ?>"
                                                class="btn btn-outline-primary w-100 mb-2">
                                                <i class="fas fa-credit-card me-2"></i><?= esc(lang('Profile.billing_credits')) ?>
                                            </a>
                                        <?php endif; ?>
                                        <small class="text-muted"><?= esc(lang('Profile.billing_subtitle')) ?></small>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="text-center">
                                        <a href="<?= site_url('agent_builder/my_integration') ?>"
                                            class="btn btn-outline-info w-100 mb-2">
                                            <i class="fas fa-plug me-2"></i><?= esc(lang('Profile.integrations')) ?>
                                        </a>
                                        <small class="text-muted"><?= esc(lang('Profile.integrations_subtitle')) ?></small>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="text-center">
                                        <a href="<?= site_url('agent/phone_number') ?>"
                                            class="btn btn-outline-success w-100 mb-2">
                                            <i class="fas fa-phone me-2"></i><?= esc(lang('Profile.phone_settings')) ?>
                                        </a>
                                        <small class="text-muted"><?= esc(lang('Profile.phone_subtitle')) ?></small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Security Section -->
                        <div class="profile-section">
                            <div class="border-bottom pb-3 mb-4">
                                <h4 class="mb-0 d-flex align-items-center">
                                    <i class="fas fa-shield-alt me-2"></i><?= esc(lang('Profile.security')) ?>
                                </h4>
                            </div>
                            <form action="<?= site_url('profile/update-password') ?>" method="post" id="password-form">
                                <?= csrf_field() ?>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="current_password" class="form-label"><?= esc(lang('Profile.current_password')) ?> *</label>
                                            <input type="password" class="form-control" id="current_password"
                                                name="current_password" required>
                                            <?php if (session()->getFlashdata('password_error')): ?>
                                                <div class="text-danger small mt-1">
                                                    <?= session()->getFlashdata('password_error') ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="new_password" class="form-label"><?= esc(lang('Profile.new_password')) ?> *</label>
                                            <input type="password" class="form-control" id="new_password"
                                                name="new_password" required>
                                            <div class="form-text"><?= esc(lang('Profile.password_min_chars')) ?></div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label for="confirm_password" class="form-label"><?= esc(lang('Profile.confirm_password')) ?> *</label>
                                            <input type="password" class="form-control" id="confirm_password"
                                                name="confirm_password" required>
                                        </div>
                                    </div>
                                </div>
                                <?php if (session()->getFlashdata('password_errors')): ?>
                                    <div class="alert alert-danger">
                                        <ul class="mb-0">
                                            <?php foreach (session()->getFlashdata('password_errors') as $error): ?>
                                                <li><?= $error ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                                <div class="text-end">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-key me-2"></i><?= esc(lang('Profile.update_password')) ?>
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Account Actions Section -->
                        <div class="profile-section danger-zone">
                            <div class="border-bottom border-danger pb-3 mb-4">
                                <h4 class="mb-0 text-danger d-flex align-items-center">
                                    <i class="fas fa-exclamation-triangle me-2"></i><?= esc(lang('Profile.account_actions')) ?>
                                </h4>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.export_data')) ?></label>
                                        <div class="form-text"><?= esc(lang('Profile.export_data_subtitle')) ?></div>
                                        <button type="button" class="btn btn-outline-info mt-2" onclick="exportData()">
                                            <i class="fas fa-download me-2"></i><?= esc(lang('Profile.export_data')) ?>
                                        </button>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label"><?= esc(lang('Profile.delete_account')) ?></label>
                                        <div class="form-text text-danger"><?= esc(lang('Profile.delete_account_subtitle')) ?></div>
                                        <button type="button" class="btn btn-outline-danger mt-2"
                                            onclick="deleteAccount()">
                                            <i class="fas fa-trash me-2"></i><?= esc(lang('Profile.delete_account')) ?>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://unpkg.com/feather-icons"></script>
    <script src="<?= base_url() ?>cdn/assets/plugins/perfectscroll/perfect-scrollbar.min.js"></script>
    <script src="<?= base_url() ?>cdn/assets/plugins/pace/pace.min.js"></script>
    <script src="<?= base_url() ?>cdn/assets/js/main.min.js"></script>

    <script>
        window.swProfileI18n = <?= json_encode([
            'js_export_confirm'        => lang('Profile.js_export_confirm'),
            'js_export_soon'           => lang('Profile.js_export_soon'),
            'js_delete_confirm'        => lang('Profile.js_delete_confirm'),
            'js_delete_final_warning'  => lang('Profile.js_delete_final_warning'),
            'js_delete_soon'           => lang('Profile.js_delete_soon'),
            'js_password_mismatch'     => lang('Profile.js_password_mismatch'),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        // Ensure jQuery is loaded
        if (typeof jQuery === 'undefined') {
            console.error('jQuery is not loaded. Some functionality may not work properly.');
        }

        // Initialize Feather icons
        document.addEventListener('DOMContentLoaded', function () {
            if (typeof feather !== 'undefined') {
                feather.replace();
            }
        });

        function previewPhoto(input) {
            if (input.files && input.files[0]) {
                const reader = new FileReader();
                reader.onload = function (e) {
                    document.getElementById('profile-photo-preview').src = e.target.result;
                }
                reader.readAsDataURL(input.files[0]);
            }
        }

        function exportData() {
            if (confirm(window.swProfileI18n.js_export_confirm)) {
                alert(window.swProfileI18n.js_export_soon);
            }
        }

        function deleteAccount() {
            if (confirm(window.swProfileI18n.js_delete_confirm)) {
                if (confirm(window.swProfileI18n.js_delete_final_warning)) {
                    alert(window.swProfileI18n.js_delete_soon);
                }
            }
        }

        // Reveal the "change email" request form
        (function () {
            var toggle = document.getElementById('emailChangeToggle');
            var form = document.getElementById('emailRequestForm');
            if (toggle && form) {
                toggle.addEventListener('click', function () {
                    form.classList.toggle('d-none');
                    var input = document.getElementById('new_email');
                    if (input && !form.classList.contains('d-none')) input.focus();
                });
            }
        })();

        // Form validation
        document.getElementById('password-form').addEventListener('submit', function (e) {
            const newPassword = document.getElementById('new_password').value;
            const confirmPassword = document.getElementById('confirm_password').value;

            if (newPassword !== confirmPassword) {
                e.preventDefault();
                alert(window.swProfileI18n.js_password_mismatch);
                return false;
            }
        });

        // Auto-hide FLASH alerts after 5 seconds. Persistent stage panels carry
        // state the user still needs (destination address, activation time), so
        // they opt out with data-persist.
        setTimeout(function () {
            const alerts = document.querySelectorAll('.alert:not([data-persist])');
            alerts.forEach(function (alert) {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);
    </script>

    </div> <!-- Close main-content -->
    </div> <!-- Close container-fluid -->

    <?= view('components/footer', ['variant' => 'compact']) ?>
</body>

</html>