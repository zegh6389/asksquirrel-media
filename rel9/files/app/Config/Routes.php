<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */
// $routes->get('/', 'Home::index');

// Root dispatch:
//   - White-label tenant on a verified custom domain → that tenant's landing.
//   - Otherwise → MarketingController::root() — coming-soon by default;
//     new home page when LAUNCH_PHASE=public OR a valid preview token is
//     present (env LAUNCH_PREVIEW_TOKEN, ?preview= or cookie). The gate
//     can't sit on `/` as a filter because tenant resolution must run first.
$routes->get('/', static function () {
    $tenant = service('tenant')->get();
    if ($tenant && ($tenant['status'] ?? '') === 'active' && !empty($tenant['slug'])) {
        return (new \App\Controllers\LandingController())->show($tenant['slug']);
    }
    $request = service('request');
    $host = strtolower($request->getHeaderLine('Host'));
    if ($host === 'asksquirrel.tech' || $host === 'www.asksquirrel.tech') {
        if (session()->get('isLoggedIn')) {
            return redirect()->to('/agent_builder/dashboard')->setHeader('Cache-Control', 'private, no-store');
        }
        if ($host === 'asksquirrel.tech') {
            $query = (string) $request->getServer('QUERY_STRING');
            return redirect()->to('https://www.asksquirrel.tech/' . ($query === '' ? '' : '?' . $query))
                ->setHeader('Cache-Control', 'private, no-store');
        }
    }

    // First-touch landing stickiness: anonymous visitors whose first touch
    // was /goe1u (legacy) OR /prelaunch get bounced back into that funnel.
    // /goe1u itself now redirects to /prelaunch — point both first-touch
    // cohorts directly at the canonical URL to skip the extra hop.
    if (!session()->get('isLoggedIn')) {
        $firstTouch = $_COOKIE['sg_landing_first'] ?? '';
        if ($firstTouch === 'goe1u' || $firstTouch === 'prelaunch') {
            return redirect()->to(site_url('prelaunch'));
        }
    }
    return (new \App\Controllers\MarketingController())->root();
});
// Public agency landing pages
$routes->get('p/(:segment)',                'LandingController::show/$1');
$routes->get('landing/preview/(:segment)',  'LandingController::preview/$1', ['filter' => 'authGuard']);
// $routes->get('/front_login', 'FrontController::front_login');   // disabled — redirected to /login at line ~274
$routes->post('front_loginAuth', 'AuthController::login_auth', ['filter' => 'csrf']);
$routes->post('/submit_reg_new', static fn () => redirect()->to(site_url('register'), 303));
$routes->get('/front_product', 'FrontController::product');
$routes->get('/front_solutions', 'FrontController::solutions');
$routes->get('/front_pricing', 'FrontController::pricing');
$routes->get('/front_privacy', static fn () => redirect()->to(site_url('legal/privacy'), 301));
$routes->get('/front_terms', static fn () => redirect()->to(site_url('legal/terms'), 301));

// Phase 1 marketing surface.
$routes->get('/coming-soon', 'MarketingController::comingSoon');
$routes->get('/beta', 'MarketingController::betaLanding');
// /goe1u landing + register + BTC preview URL all 301-redirect to /prelaunch,
// preserving any ?ref= and other query params. Replaces the old goe1u funnel.
$goe1uRedirect = static function () {
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    return redirect()->to(site_url('prelaunch') . ($qs !== '' ? '?' . $qs : ''), 301);
};
$routes->get('/goe1u', $goe1uRedirect);
// /prelaunch — clean prelaunch landing for the $25 Lift Lifetime offer.
// No Go E1U Life branding, normal /register endpoint for signup, BTC option
// always visible. sg_users.src='prelaunch' auto-enables BTC payment via
// BTCPayService::isUserAllowed.
$routes->get( '/prelaunch',                       'MarketingController::prelaunchLanding');
$routes->get( '/prelaunch/checkout',              'MarketingController::prelaunchCheckout');
$routes->match(['get','post'], '/prelaunch/checkout-btc', 'MarketingController::prelaunchCheckoutBtc');
$routes->get( '/prelaunch/checkout/return-btc',   'MarketingController::prelaunchCheckoutReturnBtc');
$routes->get( '/prelaunch/checkout/success',      'MarketingController::prelaunchCheckoutSuccess');

// Single-use admin-minted invite → register + pay the $25 Lift Lifetime offer.
// Public: validates the token, pins src='prelaunch' (Lift-offer-only lockout),
// then hands off to /register?next=/prelaunch/checkout. Admin generator lives
// at /admin/lift-invites (see the admin block below).
$routes->get( '/lift-invite/(:segment)',          'LiftInviteController::redeem/$1');
// French entry points — pin swfly_lang=fr then hand off to the canonical pages
// (home + prelaunch). Lets French ad/email traffic land in French directly.
$routes->get( '/fr',                              'MarketingController::homeFr');
$routes->get( '/fr/prelaunch',                    'MarketingController::prelaunchLandingFr');
// BTC preview URL + register (both GET and POST) also redirect to /prelaunch.
$routes->get('/goe1u-btc-preview-9a3f', $goe1uRedirect);
$routes->get('/goe1u/register',         $goe1uRedirect, ['as' => 'goe1u_register']);
$routes->post('/goe1u/register',        $goe1uRedirect, ['as' => 'goe1u_register_post']);

// The AskSquirrel Sprint — contest leaderboard. Logged-in only; unpaid users see
// it with a "Get Started" join CTA instead of the personal status engine.
$routes->get('sprint',             'SprintController::index',       ['filter' => 'authGuard']);
$routes->get('sprint/me',          'SprintController::me',          ['filter' => 'authGuard']);
$routes->get('sprint/leaderboard', 'SprintController::leaderboard', ['filter' => 'authGuard']);
$routes->get('sprint/community',   'SprintController::community',   ['filter' => 'authGuard']);

// Launchpad — guided onboarding (Config\Launchpad::isEnabledFor gates per-user access inside the controller).
$routes->get ('launchpad',                  'LaunchpadController::index',        ['filter' => 'authGuard']);
$routes->post('launchpad/save-persona',     'LaunchpadController::savePersona',  ['filter' => 'authGuard']);
$routes->post('launchpad/clone-voice',      'LaunchpadController::cloneVoice',   ['filter' => 'authGuard']);
$routes->post('launchpad/draft',            'LaunchpadController::draft',        ['filter' => 'authGuard']);
$routes->post('launchpad/setup',            'LaunchpadController::setup',        ['filter' => 'authGuard']);
$routes->post('launchpad/create-funnel',    'LaunchpadController::createFunnel', ['filter' => 'authGuard']);
$routes->get ('launchpad/voice-sample',     'LaunchpadController::voiceSample',  ['filter' => 'authGuard']);
$routes->get ('launchpad/win-status',       'LaunchpadController::winStatus',    ['filter' => 'authGuard']);
$routes->post('launchpad/complete',         'LaunchpadController::complete',     ['filter' => 'authGuard']);
$routes->get ('launchpad/skip',             'LaunchpadController::skip',         ['filter' => 'authGuard']);

// /goe1u/checkout family — checkout-CREATION routes REMOVED. Superseded by
// /prelaunch/checkout and /prelaunch/checkout-btc.
//
// The post-payment LANDING routes below are kept alive on purpose: Stripe
// bakes success_url (and BTCPay bakes redirectURL) into the session/invoice
// at CREATION time. Any session minted with the old URLs — including ones
// already in flight when the funnel migrated — must still resolve, or a
// paying customer lands on a 404 right after a successful charge. New
// sessions point at the /prelaunch/* equivalents; these are the backstop.
$routes->get('/goe1u/checkout/success',    'MarketingController::goe1uCheckoutSuccess');
$routes->get('/goe1u/checkout/return-btc', 'MarketingController::goe1uCheckoutReturnBtc');
$routes->post('/waitlist/subscribe', 'MarketingController::captureWaitlistEmail');
// Cohort 2 waitlist optin (static waitlist page -> tagged CRM contact).
// Public, cross-origin; CORS + preflight handled in-controller.
$routes->post('/webhook/waitlist',    'WaitlistWebhook::ingest');
$routes->options('/webhook/waitlist', 'WaitlistWebhook::options');
$routes->get('/api/lifetime-slots', 'MarketingController::lifetimeSlotsApi');

// Public, unauthenticated A2P SMS opt-in pages. Carriers + the public must be
// able to reach these — do NOT add authGuard. Each brand's compliant opt-in
// form lives at /optin/{slug}; it is the registered opt-in surface for the
// brand's A2P campaign (see OptInController + A2PConsentTemplate::messageFlow).
$routes->get('optin/(:segment)',  'OptInController::index/$1');
$routes->post('optin/(:segment)', 'OptInController::submit/$1');

// Phase 3 — launch-day marketing site. Pre-launch, the launchGate filter
// gates these on env LAUNCH_PREVIEW_TOKEN; post-launch (LAUNCH_PHASE=public)
// it's a no-op and these become the public canonical URLs.
$routes->get('/platform',    'MarketingController::platform',    ['filter' => 'launchGate']);
$routes->get('/voice',       'MarketingController::voicePage',   ['filter' => 'launchGate']);
$routes->get('/chat',        'MarketingController::chatPage',    ['filter' => 'launchGate']);
$routes->get('/swiftstream', 'MarketingController::swiftstream', ['filter' => 'launchGate']);
$routes->get('/pricing',     'MarketingController::pricing',     ['filter' => 'launchGate']);

// Affiliate tier sales pages — cold-traffic landing per plan, shareable as
// asksquirrel.tech/{lift,ascend,apex}?ref=<userId>. Same launchGate as /pricing.
$routes->get('/lift',        'MarketingController::tierLift',     ['filter' => 'launchGate']);
$routes->get('/ascend',      'MarketingController::tierAscend',   ['filter' => 'launchGate']);
$routes->get('/apex',        'MarketingController::tierApex',     ['filter' => 'launchGate']);
// Apex Lifetime landing — same design as /apex but the offers point at the
// one-time Apex lifetime purchase; CTAs route to /lifetime/checkout?plan_id=3.
$routes->get('/apex-lifetime', 'MarketingController::tierApexLifetime', ['filter' => 'launchGate']);
$routes->get('/opportunity', 'MarketingController::tierOpportunity', ['filter' => 'launchGate']);
// 14-day-trial variants (same views, trialMode=true → trial checkout).
$routes->get('/lift-trial',        'MarketingController::tierLiftTrial',        ['filter' => 'launchGate']);
$routes->get('/ascend-trial',      'MarketingController::tierAscendTrial',      ['filter' => 'launchGate']);
$routes->get('/apex-trial',        'MarketingController::tierApexTrial',        ['filter' => 'launchGate']);
$routes->get('/opportunity-trial', 'MarketingController::tierOpportunityTrial', ['filter' => 'launchGate']);

// Public affiliate-recruitment landing. Shareable as asksquirrel.tech/earn?ref=<userId>.
// Sponsor attribution flows through SponsorResolver to swiftly_sponsor cookie,
// then to sg_users.refID on signup via AuthController::register().
$routes->get('/earn', 'EarnController::landing');

// Public unsubscribe landing for AI-nudge / marketing emails. Token-gated
// (HMAC over userID), no login required. CAN-SPAM compliance.
$routes->get ('/unsubscribe', 'UnsubscribeController::show');
$routes->post('/unsubscribe', 'UnsubscribeController::submit');
// Contact-level unsubscribe for agent/CRM emails (List-Unsubscribe target, RFC 8058 one-click)
$routes->get ('/e/unsubscribe', 'ContactUnsubscribeController::index');
$routes->post('/e/unsubscribe', 'ContactUnsubscribeController::submit');
// Post-signup welcome for affiliates coming through /earn. Auth-gated only —
// avoids the accountOwnerOnly + workspace checks that the full /affiliate
// dashboard layers on top (which break freshly-registered sessions that
// don't yet have user_role / accessible_sub_account_ids populated).
$routes->get('/earn/welcome', 'EarnController::welcome', ['filter' => 'authGuard']);

// Public paid-signup flow: pricing page → Stripe Checkout → webhook creates
// account → onboarding/welcome (token-gated) finishes setup. None of these
// require auth; the onboarding token IS the auth for that step.
$routes->post('/checkout/start',     'MarketingController::startCheckout', ['filter' => 'launchGate']);
// GET initiator for the post-registration pay-now redirect. register() stashes
// next=/checkout/go?tier=&cycle=(&trial=1); popSafeNext() sends the just-created,
// logged-in account here to start Stripe Checkout. Also the target AuthGuard
// bounces checkout_required accounts to. Without this route the whole pay-now /
// trial-with-card flow 404s.
$routes->get( '/checkout/go',        'MarketingController::startCheckoutGet', ['filter' => 'launchGate']);
// GET checkout entry for post-registration + lead-magnet CTAs, e.g.
// /checkout/go?tier=ascend&cycle=monthly&promo=first50. Public + sponsor-aware;
// the public_signup webhook dedupes the account by email.
$routes->get('/checkout/return', 'MarketingController::tierCheckoutReturn', ['filter' => 'authGuard']);
$routes->get('/onboarding/welcome',  'OnboardingController::welcome');
$routes->post('/onboarding/welcome', 'OnboardingController::saveWelcome', ['filter' => 'csrf']);

// AskSquirrel Scout lead magnet (public): email gate → 5 free Scout Reports → 50%-off
// subscribe. Metered server-side by the signed lead cookie, so no auth filter.
// Canonical public URL is /scout.
$routes->get ('/scout',        'ProspectorLeadController::landing');
$routes->post('/scout/start',  'ProspectorLeadController::start');
$routes->post('/scout/enrich', 'ProspectorLeadController::enrich');
$routes->get ('/scout/lists',  'ProspectorLeadController::lists');
$routes->post('/scout/lists',  'ProspectorLeadController::saveLists');
$routes->post('/scout/login',  'ProspectorLeadController::login');   // passwordless magic-link request
$routes->get ('/scout/resume', 'ProspectorLeadController::resume');  // consume magic link → restore cookie
$routes->get ('/scout/offer',  'ProspectorLeadController::offer');   // email offer link → log in + auto-open 50%-off plan chooser
// Retired /tool landing → permanent redirect to /scout. The XHR POST endpoints
// + /tool/resume stay live below for already-open tabs and in-flight magic links.
$routes->addRedirect('tool', 'scout', 301);
$routes->post('/tool/start',  'ProspectorLeadController::start');
$routes->post('/tool/enrich', 'ProspectorLeadController::enrich');
$routes->get ('/tool/lists',  'ProspectorLeadController::lists');
$routes->post('/tool/lists',  'ProspectorLeadController::saveLists');
$routes->post('/tool/login',  'ProspectorLeadController::login');
$routes->get ('/tool/resume', 'ProspectorLeadController::resume');

// Phase 2 — lifetime founding-member sale.
$routes->get('/lifetime',          'MarketingController::lifetimeSales');
$routes->get('/lifetime/faq',      'MarketingController::lifetimeFaq');
$routes->get('/lifetime/success',  'MarketingController::lifetimeSuccess');
$routes->post('/lifetime/checkout','SubscriptionController::createLifetimeCheckout');
// GET path so post-login `?next=/lifetime/checkout` lands here too — handler
// is auth-gated and reads from session, not POST body.
$routes->get('/lifetime/checkout', 'SubscriptionController::createLifetimeCheckout');

// AskSquirrel legal documents share the public marketing layout.
$routes->get('/legal/privacy', 'LegalController::privacy');
$routes->get('/legal/terms', 'LegalController::terms');
$routes->get('/legal/affiliate-agreement', 'LegalController::affiliate');
$routes->get('/legal/six-month-commitment', 'LegalController::commitment');
$routes->get('/legal/income-disclosure', 'LegalController::incomeDisclosure');
$routes->get('/legal/accessibility', 'LegalController::accessibility');
$routes->get('/accessibility', static fn () => redirect()->to(site_url('legal/accessibility'), 301));

// Public AskSquirrel compensation calculator — projects earnings under the
// comp plan based on visitor inputs. No authGuard; affiliates demo to
// prospects in real time. The Affiliate Agreement clauses on Calculator
// use (sharing, screenshot rules) bind affiliates' downstream behavior.
// The /income-disclosure alias is a courtesy redirect for prospects who
// see the bare URL referenced in marketing copy.
$routes->get('/calculator',         'CalculatorController::index');
$routes->get('/income-disclosure', static function () {
    return redirect()->to('/legal/income-disclosure', 301);
});

// Gray-label "Agent Integrator" privacy + ToS — pasted into provider OAuth
// app registrations (Google Cloud Console, HubSpot, etc.). Self-contained
// pages with no AskSquirrel chrome.
$routes->get('/legal/integrator/privacy', 'LegalController::integratorPrivacy');
$routes->get('/legal/integrator/terms',   'LegalController::integratorTerms');

// Onboarding tour completion ping — Driver.js POSTs here when the tour
// finishes or is dismissed, flipping sg_users.onboarded = 1 so the tour
// never fires again for that account.
$routes->post('/users/mark-onboarded', 'UsersController::markOnboarded', ['filter' => 'authGuard']);

// Welcome-video popup completion ping — first-login Zight modal POSTs here
// when the user closes it, flipping sg_users.welcome_video_shown = 1.
$routes->post('/users/mark-welcome-video-seen', 'UsersController::markWelcomeVideoSeen', ['filter' => 'authGuard']);
$routes->get('/front_forgot_password', static fn() => redirect()->to(site_url('forgot-password')));
$routes->post('front_forgot_password_store', 'PasswordResetController::requestSend', ['filter' => 'csrf']);




// $routes->get('/', 'Home::new_dashboard');
// /login + /register canonical routes registered later — see line ~257.
// $routes->get('/login', 'HomeNewController::new_login');         // disabled — duplicates AuthController
$routes->post('new_loginAuth', 'AuthController::login_auth', ['filter' => 'csrf']);

$routes->get('/forgot_password', static fn() => redirect()->to(site_url('forgot-password')));
$routes->post('forgot_password_store', 'PasswordResetController::requestSend', ['filter' => 'csrf']);

// new
$routes->match(['get', 'post'], 'Home/new_store', static fn () => redirect()->to(site_url('register'), 303));

$routes->get('/make_payment', 'Home::make_payment', ['filter' => 'authGuard']);
$routes->post('/updateBTCAddress', 'Home::updateBTCAddress');

//$routes->get('/dashboard',  'AgentBuilderController::index', ['filter'=> 'authGuard']);
$routes->group('agent_builder', ['filter' => 'subAccountAccess'], function ($routes) {
    $routes->get('/', 'AgentBuilderController::index');

    $routes->get('step1', 'AgentBuilderController::step1');
    $routes->post('saveStep1', 'AgentBuilderController::saveStep1');
    $routes->get('step2', 'AgentBuilderController::step2');
    $routes->post('saveStep2', 'AgentBuilderController::saveStep2');
    // Add the new routes here
    $routes->get('step3', 'AgentBuilderController::step3');
    $routes->post('saveStep3', 'AgentBuilderController::saveStep3');
    $routes->get('step4', 'AgentBuilderController::step4');// Skipping step 3
    $routes->post('saveStep4', 'AgentBuilderController::saveStep4');
    $routes->get('step5', 'AgentBuilderController::step5');
    $routes->post('saveStep5', 'AgentBuilderController::saveStep5');
    $routes->get('step6', 'AgentBuilderController::step6');
    $routes->post('saveStep6', 'AgentBuilderController::saveStep6');
    $routes->get('step7', 'AgentBuilderController::step7');
    $routes->post('saveStep7', 'AgentBuilderController::saveStep7');
    $routes->get('final_step', 'AgentBuilderController::final_step');
    $routes->post('launchAgent', 'AgentBuilderController::launchAgent');
    $routes->get('launch_success', 'AgentBuilderController::launch_success');
    $routes->get('step8', 'AgentBuilderController::step8');
    // Legacy list_session_history route removed — GHL-style /conversations
    // is the new UI; the old path is preserved as a redirect further down.
    $routes->post('update_campaign_calls', 'AgentBuilderController::update_campaign_calls');
    $routes->post('assign_agent', 'AgentBuilderController::assignAgent');
    $routes->post('unassign_agent/(:num)', 'AgentBuilderController::unassignAgent/$1');
    $routes->post('unassignAgent', 'AgentBuilderController::unassignAgent');
    $routes->post('update_nickname', 'AgentBuilderController::updateNickname');

});
$routes->get('voice-runtime/widget-module', 'VoiceWidgetController::module');
$routes->post('voice-runtime/widget-session', 'VoiceWidgetController::session');
$routes->post('voice-runtime/widget-cancel', 'VoiceWidgetController::cancel');
$routes->match(['get', 'post'], 'voice-runtime/unassigned-number', 'VoiceWidgetController::unassignedNumber');
$routes->get('voice-pilot/fish-audio', 'FishAudioPilotController::index', ['filter' => ['subAccountAccess', 'planFeature:channel_voice']]);
$routes->post('voice-pilot/fish-audio/session', 'FishAudioPilotController::session', ['filter' => ['subAccountAccess', 'planFeature:channel_voice', 'csrf']]);
$routes->get('voice-pilot/fish-audio/sales', 'FishAudioPilotController::index/sales', ['filter' => ['subAccountAccess', 'planFeature:channel_voice']]);
$routes->post('voice-pilot/fish-audio/sales/session', 'FishAudioPilotController::session/sales', ['filter' => ['subAccountAccess', 'planFeature:channel_voice', 'csrf']]);

// VAPI Integration Routes within Agent Builder
// VAPI Integration Routes (New Controller: VapiController)
$routes->get('agent/phone_number', 'VapiController::index', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('agent/import-twilio-number', 'VapiController::importTwilioNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('agent/connect-number-to-assistant', 'VapiController::connectNumberToAssistant', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('agent/delete-phone-number', 'VapiController::deletePhoneNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('agent/disconnect-phone-number', 'VapiController::disconnectPhoneNumberFromAssistant', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('agent_builder/playVoiceSample', 'VapiController::playVoiceSample', ['filter' => 'authGuard']);
$routes->post('agent_builder/generatePromptPreview', 'AgentBuilderController::generatePromptPreview', ['filter' => ['authGuard', 'openaiThrottle:builder']]);
$routes->get('agent_builder/generatePromptPreview', 'AgentBuilderController::generatePromptPreview', ['filter' => ['authGuard', 'openaiThrottle:builder']]);

$routes->get('agent_builder/agents', 'AgentBuilderController::agents', ['filter' => 'subAccountAccess']);
$routes->post('getVapiData/(:segment)', 'AgentBuilderController::getVapiData/$1');
// v2 is now the default at /agent_builder/dashboard — every existing menu/sidebar
// link continues to work. v1 is preserved at /agent_builder/dashboard/v1 as a fallback.
$routes->get('agent_builder/dashboard', 'AgentBuilderController::dashboardV2', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/dashboard/v1', 'AgentBuilderController::dashboard', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/dashboard/v2', 'AgentBuilderController::dashboardV2', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/dashboard/v2/export', 'AgentBuilderController::dashboardV2Export', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/dashboard/export', 'AgentBuilderController::dashboardV2Export', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/view_widget/(:num)', 'AgentBuilderController::view_widget/$1', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/testf', 'AgentBuilderController::testf', ['filter' => 'authGuard']);

$routes->get('agent_builder/credit_logs', 'AgentBuilderController::credit_logs', ['filter' => 'subAccountAccess']);
$routes->get('agent_builder/call_history', 'AgentBuilderController::callHistory', ['filter' => 'subAccountAccess']);
$routes->get('api/call_history', 'AgentBuilderController::callHistoryJson', ['filter' => 'authGuard']);
$routes->post('agent_builder/paymey_now_stripe', 'AgentBuilderController::paymey_now_stripe', ['filter' => 'authGuard']);
$routes->get('agent_builder/payment_success', 'AgentBuilderController::payment_success', ['filter' => 'authGuard']);

$routes->get('agent_builder/billing', 'AgentBuilderController::billing', ['filter' => 'authGuard']);
$routes->get('billing', 'AgentBuilderController::billing', ['filter' => 'authGuard']);
$routes->get('billing/plans', 'PlansController::compare', ['filter' => 'authGuard']);
$routes->post('agent_builder/manual_topup_credits', 'AgentBuilderController::manual_topup_credits', ['filter' => 'authGuard']);
$routes->post('agent_builder/save_autocharge_settings', 'AgentBuilderController::save_autocharge_settings', ['filter' => 'authGuard']);
$routes->get('agent_builder/get_autocharge_settings', 'AgentBuilderController::get_autocharge_settings', ['filter' => 'authGuard']);
$routes->post('agent_builder/setup_autocharge_payment', 'AgentBuilderController::setup_autocharge_payment', ['filter' => 'authGuard']);
$routes->post('agent_builder/confirm_autocharge_payment', 'AgentBuilderController::confirm_autocharge_payment', ['filter' => 'authGuard']);
$routes->post('agent_builder/test_autocharge', 'AgentBuilderController::test_autocharge', ['filter' => 'authGuard']);
$routes->post('agent_builder/process_manual_payment', 'AgentBuilderController::process_manual_payment', ['filter' => 'authGuard']);
$routes->get('agent_builder/get_saved_payment_methods', 'AgentBuilderController::get_saved_payment_methods', ['filter' => 'authGuard']);
$routes->get('agent_builder/affiliate_dashboard', 'AffiliateDashboardController::affiliate_dashboard', ['filter' => 'authGuard']);
$routes->post('agent_builder/delete_payment_method', 'AgentBuilderController::delete_payment_method', ['filter' => 'authGuard']);
$routes->post('agent_builder/cleanup_duplicate_payment_methods', 'AgentBuilderController::cleanup_duplicate_payment_methods', ['filter' => 'authGuard']);
$routes->get('agent_builder/get_card_count', 'AgentBuilderController::get_card_count', ['filter' => 'authGuard']);
$routes->get('agent_builder/get_payment_method/(:num)', 'AgentBuilderController::get_payment_method/$1', ['filter' => 'authGuard']);
$routes->post('agent_builder/save_payment_method', 'AgentBuilderController::save_payment_method', ['filter' => 'authGuard']);
$routes->post('agent_builder/update_payment_method_settings', 'AgentBuilderController::update_payment_method_settings', ['filter' => 'authGuard']);

// Sub-account management routes - require paid subscription
$routes->group('sub_accounts', ['filter' => 'subscriptionAccess'], function ($routes) {
    $routes->get('/', 'SubAccountController::index');
    $routes->post('create', 'SubAccountController::create');
    $routes->post('rename/(:num)', 'SubAccountController::rename/$1');
    $routes->post('delete/(:num)', 'SubAccountController::delete/$1');
    $routes->get('switch/(:num)', 'SubAccountController::switchTo/$1');
    $routes->get('switch/parent', 'SubAccountController::switchTo/parent');
    $routes->get('user_access', 'SubAccountController::userAccess');
    $routes->post('user_access/change_role', 'SubAccountController::changeUserRole');
    $routes->post('user_access/update_capabilities', 'SubAccountController::updateCapabilities');
    $routes->post('user_access/update_profile', 'SubAccountController::updateUserProfile');
    $routes->post('user_access/send_password_reset', 'SubAccountController::sendUserPasswordReset');
    $routes->post('user_access/revoke', 'SubAccountController::revokeAccess');
    $routes->post('invite', 'SubAccountController::invite');
    $routes->post('invitations/resend/(:num)', 'SubAccountController::resendInvitation/$1');
    $routes->post('invitations/cancel/(:num)', 'SubAccountController::cancelInvitation/$1');
    $routes->post('invite_parent_admin', 'SubAccountController::inviteParentAdmin');
    $routes->get('parent_admins', 'SubAccountController::listParentAdmins');
    $routes->delete('parent_admin/(:num)', 'SubAccountController::revokeParentAdminAccess/$1');
});

// Subscription plan management routes
$routes->group('subscription', ['filter' => 'authGuard'], function ($routes) {
    $routes->post('upgrade-plan', 'SubscriptionController::upgradePlan');
    $routes->post('downgrade-plan', 'SubscriptionController::downgradePlan');
    $routes->post('switch-plan', 'AgentBuilderController::switchPlan');
});

$routes->get('integration_connection', 'IntegrationsController::integration_connection', ['filter' => 'authGuard']);
$routes->post('saveActiveCampaign', 'IntegrationsController::saveActiveCampaign', ['filter' => 'authGuard']);



// Bare /outboundcampaigns → land on the index (legacy bookmarks / typed URLs).
$routes->get('outboundcampaigns', static fn() => redirect()->to('/outboundcampaigns/index'));
$routes->get('outboundcampaigns/', static fn() => redirect()->to('/outboundcampaigns/index'));
$routes->get('outboundcampaigns/index', 'OutboundCampaignsController::index', ['filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);

// Display the form to create a new campaign
$routes->get('outboundcampaigns/create', 'OutboundCampaignsController::create', ['filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);

// Handle the submission of the new campaign form
$routes->post('outboundcampaigns/store', 'OutboundCampaignsController::store', ['filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);

// Campaign CRUD + lifecycle. Each route declared once with a route name.
$routes->get( 'outboundcampaigns/edit/(:num)',                'OutboundCampaignsController::edit/$1',                ['as' => 'campaigns_edit',        'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->post('outboundcampaigns/update/(:num)',              'OutboundCampaignsController::update/$1',              ['as' => 'campaigns_update',      'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->get( 'outboundcampaigns/delete/(:num)',              'OutboundCampaignsController::delete/$1',              ['as' => 'campaigns_delete',      'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->post('outboundcampaigns/start_campaign/(:num)',      'OutboundCampaignsController::start_campaign/$1',      ['as' => 'campaigns_start',       'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->post('outboundcampaigns/pause_campaign/(:num)',      'OutboundCampaignsController::pause_campaign/$1',      ['as' => 'campaigns_pause',       'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->post('outboundcampaigns/resume_campaign/(:num)',     'OutboundCampaignsController::resume_campaign/$1',     ['as' => 'campaigns_resume',      'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->post('outboundcampaigns/retry_failed_calls/(:num)',  'OutboundCampaignsController::retry_failed_calls/$1',  ['as' => 'campaigns_retry',       'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->get( 'outboundcampaigns/view/(:num)',                'OutboundCampaignsController::view_campaign_details/$1',['as' => 'view_campaign_details','filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->get( 'outboundcampaigns/test/(:num)',                'OutboundCampaignsController::test_campaign_calls/$1', ['as' => 'test_campaign_calls',   'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);

// Unified webhook endpoint for all VAPI calls (regular and campaign). Unauthed — VAPI posts here.
$routes->post('vapi/webhook', 'AgentBuilderController::unified_webhook', ['as' => 'unified_webhook']);

// Meta (Facebook Messenger + Instagram DM) webhook. Unauthed — Meta delivers here.
// GET handles the subscribe-challenge; POST handles signed message events.
$routes->get( 'meta/webhook', 'MetaWebhookController::verify',  ['as' => 'meta_verify']);
$routes->post('meta/webhook', 'MetaWebhookController::inbound', ['as' => 'meta_inbound', 'filter' => 'openaiThrottle:webhook']);

// Meta Pages admin — bind FB / IG accounts to agents.
// NOTE: registered as flat routes (not a group) so the bare-path version
// matches without Apache's directory-style 301 redirect that drops POST bodies.
$routes->get( 'meta/pages',                  'MetaPagesController::index',     ['filter' => ['authGuard', 'planFeature:channel_facebook']]);
$routes->post('meta/pages',                  'MetaPagesController::create',    ['filter' => ['authGuard', 'planFeature:channel_facebook']]);
$routes->post('meta/pages/(:num)/update',    'MetaPagesController::update/$1',    ['filter' => ['authGuard', 'planFeature:channel_facebook']]);
$routes->post('meta/pages/(:num)/delete',    'MetaPagesController::delete/$1',    ['filter' => ['authGuard', 'planFeature:channel_facebook']]);
$routes->post('meta/pages/(:num)/subscribe', 'MetaPagesController::subscribe/$1', ['filter' => ['authGuard', 'planFeature:channel_facebook']]);

// Twilio WhatsApp webhook (separate from SMS so the smsUrl + whatsAppUrl
// configured in the Twilio console can route to clean controllers).
$routes->post('twilio/webhook/whatsapp', 'TwilioWhatsappWebhookController::inbound', ['filter' => 'openaiThrottle:webhook']);

// VAPI agent tool endpoints — called by VAPI during a call when the assistant
// invokes a function/tool. No auth filter (VAPI doesn't sign these).
//
// Route variants (all map to the same controller method, which detects the
// shape of the URL segment(s) to pick a workspace-resolution strategy):
//
//   /lookup_caller_context                       — bare (workspace from envelope)
//   /lookup_caller_context/<vapi-assistant-uuid> — legacy / manually-configured tools
//   /lookup_caller_context/by-agent/<agent_id>   — auto-created tools (modern path)
//
// The URL-segment forms exist because VAPI's Static Body Field Liquid
// templates don't interpolate at request time — the literal "{{call.assistantId}}"
// string arrives instead of the value, so we bake context into the URL itself.
$routes->post('agent/tools/lookup_caller_context/by-agent/(:num)', 'AgentToolsController::lookupCallerContext/by-agent/$1');
$routes->post('agent/tools/lookup_caller_context/(:segment)',      'AgentToolsController::lookupCallerContext/$1');
$routes->post('agent/tools/lookup_caller_context',                 'AgentToolsController::lookupCallerContext');

// Agency dashboard (KPI rollup) + agency settings (white-label tenant +
// custom domain + branding). Parent users only.
$routes->get( 'agency/dashboard',                'AgencyDashboardController::index',             ['filter' => ['authGuard', 'planFeature:agency_admin']]);
// Slice E — SaaS Mode (per-workspace billing). Routes registered before
// the catch-all /agency settings page.
// SaaS Mode (rebilling) is APEX-only per swiftly.txt — gated by saas_builder flag.
$routes->get( 'agency/saas-mode',                'SaasModeController::index',                    ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-mode',                'SaasModeController::save',                     ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-mode/workspace/(:num)/suspend',    'SaasModeController::suspendWorkspace/$1',    ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-mode/workspace/(:num)/reactivate', 'SaasModeController::reactivateWorkspace/$1', ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-mode/workspace/(:num)/cancel',     'SaasModeController::cancelWorkspace/$1',     ['filter' => 'planFeature:saas_builder']);

// SaaS Builder — package catalog the agency sells to its clients (Apex-only).
$routes->get( 'agency/saas-builder',                  'SaasBuilderController::index',              ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/saas-builder/new',              'SaasBuilderController::create',             ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/saas-builder/subscriptions',    'SaasBuilderController::subscriptions',      ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/save',             'SaasBuilderController::save',               ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/saas-builder/(:num)/edit',      'SaasBuilderController::edit/$1',            ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/(:num)/publish',   'SaasBuilderController::publish/$1',         ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/(:num)/archive',   'SaasBuilderController::archive/$1',         ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/(:num)/delete',    'SaasBuilderController::delete/$1',          ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/saas-builder/(:num)/checkout-link', 'SaasBuilderController::checkoutLink/$1',['filter' => 'planFeature:saas_builder']);

// Agency Stripe Connect onboarding (Apex-only).
$routes->match(['get','post'], 'agency/stripe-connect/start',     'AgencyStripeConnectController::start',     ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/stripe-connect/return',    'AgencyStripeConnectController::return',    ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/stripe-connect/refresh',   'AgencyStripeConnectController::refresh',   ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/stripe-connect/dashboard', 'AgencyStripeConnectController::dashboard', ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/stripe-connect/disconnect','AgencyStripeConnectController::disconnect',['filter' => 'planFeature:saas_builder']);

// Hosted, branded checkout page — public (no authGuard); signature is parent-id + slug.
// `p/checkout/*` routes must come BEFORE `p/(:num)/(:segment)` so they don't get
// captured by the catch-all package landing route. Same with `p/invite/*`.
$routes->get( 'p/checkout/success',                   'PackageCheckoutController::success');
$routes->get( 'p/checkout/cancel',                    'PackageCheckoutController::cancel');
$routes->get( 'p/invite/(:segment)',                  'PackageCheckoutController::inviteAccept/$1');
$routes->post('p/invite/(:segment)/checkout',         'PackageCheckoutController::inviteCheckout/$1');
$routes->get( 'p/(:num)/(:segment)',                  'PackageCheckoutController::landing/$1/$2');
$routes->get( 'p/(:num)/(:segment)/checkout',         'PackageCheckoutController::checkoutForm/$1/$2');
$routes->post('p/(:num)/(:segment)/checkout',         'PackageCheckoutController::createCheckoutSession/$1/$2');

// Apex-owner package invitations (in /agency/saas-builder/* group).
$routes->post('agency/saas-builder/(:num)/invite',         'SaasBuilderController::invite/$1',         ['filter' => 'planFeature:saas_builder']);
$routes->get( 'agency/saas-builder/(:num)/invitations',    'SaasBuilderController::invitations/$1',    ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/invitation/(:num)/revoke', 'SaasBuilderController::revokeInvite/$1', ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/invitation/(:num)/resend', 'SaasBuilderController::resendInvite/$1', ['filter' => 'planFeature:saas_builder']);

// Subscription lifecycle controls (apex owner manages a client's subscription).
$routes->post('agency/saas-builder/subscription/(:num)/cancel',     'SaasBuilderController::cancelSubscription/$1',     ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/subscription/(:num)/suspend',    'SaasBuilderController::suspendSubscription/$1',    ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/subscription/(:num)/reactivate', 'SaasBuilderController::reactivateSubscription/$1', ['filter' => 'planFeature:saas_builder']);

// The /agency screen IS the white-label settings surface (domain/branding/landing).
// It's APEX-only (whitelabel). ASCEND has agency_admin but their agency console
// lives at /agency/dashboard; they must not see or submit white-label settings.
$routes->get( 'agency',                          'AgencyController::index',                      ['filter' => ['authGuard', 'planFeature:whitelabel']]);
// Agency custom domains require APEX (whitelabel feature). LIFT/ASCEND see CTA, not the form.
$routes->post('agency/domain',                   'AgencyController::domainAdd',                  ['filter' => 'planFeature:whitelabel']);
$routes->post('agency/domain/(:segment)/verify', 'AgencyController::domainVerify/$1',            ['filter' => 'planFeature:whitelabel']);
$routes->get( 'agency/domain/(:segment)/status', 'AgencyController::domainStatus/$1',            ['filter' => 'planFeature:whitelabel']);
$routes->post('agency/domain/(:segment)/delete', 'AgencyController::domainDelete/$1',            ['filter' => 'planFeature:whitelabel']);
$routes->post('agency/branding',                 'AgencyController::brandingUpdate',             ['filter' => ['authGuard', 'planFeature:whitelabel']]);
$routes->post('agency/update-slug',              'AgencyController::updateSlug',                  ['filter' => ['authGuard', 'planFeature:whitelabel']]);
$routes->post('agency/select-template',          'AgencyController::selectTemplate',              ['filter' => ['authGuard', 'planFeature:whitelabel']]);
$routes->post('agency/save-featured-packages',   'AgencyController::saveFeaturedPackages',        ['filter' => ['authGuard', 'planFeature:whitelabel']]);
$routes->post('agency/save-login-url',           'AgencyController::saveLoginUrl',                ['filter' => ['authGuard', 'planFeature:whitelabel']]);
$routes->post('agency/test-mode/toggle',         'AgencyController::toggleTestMode',              ['filter' => ['authGuard']]);
$routes->post('agency/saas-builder/test-signups/(:num)/delete', 'SaasBuilderController::deleteTestSignup/$1',  ['filter' => 'planFeature:saas_builder']);
$routes->post('agency/saas-builder/test-signups/delete-all',    'SaasBuilderController::bulkDeleteTestSignups', ['filter' => 'planFeature:saas_builder']);


$routes->post('outboundcampaigns/create_and_test_campaign', 'OutboundCampaignsController::create_and_test_campaign', ['as' => 'create_and_test_campaign', 'filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);

// Subscription management routes
$routes->post('subscription/cancel', 'SubscriptionController::cancel', ['filter' => 'authGuard']);
$routes->post('subscription/downgrade', 'SubscriptionController::downgrade', ['filter' => 'authGuard']);
$routes->post('subscription/create-checkout', 'SubscriptionController::createCheckout', ['filter' => 'authGuard']);
$routes->post('subscription/create-with-payment-method', 'SubscriptionController::createWithPaymentMethod', ['filter' => 'authGuard']);
$routes->get('subscription/success', 'SubscriptionController::success', ['filter' => 'authGuard']);

// Sub-account management routes - require paid subscription
$routes->get('sub_accounts', 'SubAccountController::manage', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/manage', 'SubAccountController::manage', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/users/(:num)', 'SubAccountController::users/$1', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/switch/(:segment)', 'SubAccountController::switchWorkspace/$1', ['filter' => 'subscriptionAccess']);
// Owner "sign in as" a child / agency-subscriber user (authorization enforced in-controller).
// POST + csrf so a cross-site GET (e.g. an <img> tag) can't silently force an
// identity switch; the UI submits an inline form with a csrf token.
// stop-impersonating runs while scoped as the child, so it only needs authGuard.
$routes->post('team/login-as/(:num)',     'TeamImpersonationController::start/$1', ['filter' => ['authGuard', 'subAccountAccess', 'csrf']]);
$routes->get('team/stop-impersonating',   'TeamImpersonationController::stop',     ['filter' => 'authGuard']);
$routes->post('sub_accounts/create', 'SubAccountController::create', ['filter' => 'subscriptionAccess']);
$routes->post('sub_accounts/update/(:num)', 'SubAccountController::rename/$1', ['filter' => 'subscriptionAccess']);
$routes->post('sub_accounts/delete/(:num)', 'SubAccountController::delete/$1', ['filter' => 'subscriptionAccess']);
// Slice B — workspace profile (industry / contact / branding override)
$routes->get( 'sub_accounts/(:num)/profile', 'SubAccountController::editProfile/$1',   ['filter' => 'subscriptionAccess']);
$routes->post('sub_accounts/(:num)/profile', 'SubAccountController::updateProfile/$1', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/active', 'SubAccountController::getActive', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/stats', 'SubAccountController::stats', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/stats/(:num)', 'SubAccountController::stats/$1', ['filter' => 'subscriptionAccess']);
$routes->get('sub_accounts/api/list', 'SubAccountController::index', ['filter' => 'subscriptionAccess']);
$routes->post('sub_accounts/check-name', 'SubAccountController::checkName', ['filter' => 'subscriptionAccess']);
$routes->post('sub_accounts/checkName', 'SubAccountController::checkName', ['filter' => 'subscriptionAccess']);

// Invitation management routes
$routes->post('invitations/invite', 'InvitationController::invite', ['filter' => 'authGuard']);
$routes->post('invitations/resend/(:num)', 'InvitationController::resend/$1', ['filter' => 'authGuard']);
$routes->post('invitations/revoke/(:num)', 'InvitationController::revoke/$1', ['filter' => 'authGuard']);
$routes->get('invitations/pending/(:num)', 'InvitationController::listPending/$1', ['filter' => 'authGuard']);
$routes->get('invitations/users/(:num)', 'InvitationController::listActiveUsers/$1', ['filter' => 'authGuard']);
$routes->post('invitations/remove-user', 'InvitationController::removeUser', ['filter' => 'authGuard']);
$routes->post('invitations/check', 'InvitationController::check', ['filter' => 'authGuard']);
$routes->get('invitations/debug_access/(:num)', 'InvitationController::debugAccess/$1', ['filter' => 'authGuard']);

// Invitation metrics and cleanup routes (admin only)
$routes->get('invitations/metrics', 'InvitationController::metrics', ['filter' => 'authGuard']);
$routes->post('invitations/cleanup', 'InvitationController::cleanupNow', ['filter' => 'authGuard']);

$routes->post('contactapi', 'AgentBuilderController::contactapi', ['as' => 'contactapi']);



// In-app Prospector (Ascend/Apex only). The page is plan-gated; the enrich
// endpoint meters monthly quota + credit overage in-controller (returns JSON,
// so it carries no planFeature filter to avoid a redirect on an AJAX call).
$routes->get('prospector',         'ProspectorController::index',  ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:prospector_tool']]);
$routes->post('prospector/enrich', 'ProspectorController::enrich', ['filter' => 'authGuard']);
// Background scout queue: enqueue a batch, then page-nudge (work) + poll (status).
$routes->post('prospector/scout/enqueue', 'ProspectorController::scoutEnqueue', ['filter' => 'authGuard']);
$routes->match(['get', 'post'], 'prospector/scout/work',   'ProspectorController::scoutWork',   ['filter' => 'authGuard']);
$routes->match(['get', 'post'], 'prospector/scout/status', 'ProspectorController::scoutStatus', ['filter' => 'authGuard']);
// Shared 45-day Places-details cache (read-through).
$routes->match(['get', 'post'], 'prospector/place-details', 'ProspectorController::placeDetails', ['filter' => 'authGuard']);
// Restore saved lists from the background scout queue (recovers a desynced/shrunk list blob).
$routes->match(['get', 'post'], 'prospector/scout/rebuild', 'ProspectorController::scoutRebuild', ['filter' => 'authGuard']);
// Backfill Places phone/website into already-done scouts (batched; call until remaining=0).
$routes->match(['get', 'post'], 'prospector/scout/backfill', 'ProspectorController::scoutBackfill', ['filter' => 'authGuard']);
// Re-attach cached Scout reports to the slim saved-list blob on load.
$routes->match(['get', 'post'], 'prospector/scout/reports', 'ProspectorController::scoutReports', ['filter' => 'authGuard']);
$routes->get('prospector/lists',   'ProspectorController::lists',     ['filter' => 'authGuard']);
$routes->post('prospector/lists',  'ProspectorController::saveLists',  ['filter' => 'authGuard']);
// Compose & send outreach (email/sms/call) to selected prospects through the
// user's own account. authGuard only — active workspace read from session.
$routes->post('prospector/outreach/preflight', 'ProspectorOutreachController::preflight', ['filter' => 'authGuard']);
$routes->post('prospector/outreach/preflight-batch', 'ProspectorOutreachController::preflightBatch', ['filter' => 'authGuard']);
$routes->get ('prospector/outreach/agents',    'ProspectorOutreachController::agents',    ['filter' => 'authGuard']);
$routes->post('prospector/outreach/draft',     'ProspectorOutreachController::draft',     ['filter' => 'authGuard']);
$routes->post('prospector/outreach/preview',   'ProspectorOutreachController::preview',   ['filter' => 'authGuard']);
$routes->post('prospector/outreach/send',      'ProspectorOutreachController::send',      ['filter' => 'authGuard']);
$routes->post('prospector/outreach/sequence/start',   'ProspectorOutreachController::sequenceStart',   ['filter' => 'authGuard']);
// Cron (token-guarded, no auth): release due out-of-window SMS to their 8am local.
$routes->get('webhook/prospector-outreach-dispatch', 'ProspectorOutreachController::dispatch');

// i18n — cookie-based language switcher used by the globe dropdown.
$routes->get('set-language/(:segment)', 'LocaleController::set/$1');

// Auth screens
// Canonical auth surfaces. /login + /register are the only entry points
// users should hit. All legacy paths redirect here (see addRedirect below).
$routes->post('auth/social/google', 'AuthController::socialStart/google', ['filter' => 'csrf']);
$routes->post('auth/social/apple', 'AuthController::socialStart/apple', ['filter' => 'csrf']);
$routes->get('auth/social/google/callback', 'AuthController::socialGoogleCallback');
$routes->post('auth/social/apple/callback', 'AuthController::socialAppleCallback');
$routes->get('auth/social/apple/finish', 'AuthController::socialAppleFinish');
$routes->post('auth/social/register', 'AuthController::registerSocial', ['filter' => 'csrf']);
$routes->post('auth/social/link/cancel', 'AuthController::cancelSocialLink', ['filter' => 'csrf']);
$routes->get('login/email-code', 'AuthController::emailCodeForm');
$routes->post('login/email-code/send', 'AuthController::sendEmailCode', ['filter' => 'csrf']);
$routes->post('login/email-code/verify', 'AuthController::verifyEmailCode', ['filter' => 'csrf']);
$routes->get( 'verify-email', static fn () => redirect()->to(site_url('register'), 303));
$routes->post('register/verify', 'AuthController::verifyEmail', ['filter' => 'csrf']);
$routes->post('register/verify/resend', 'AuthController::resendEmailVerification', ['filter' => 'csrf']);
$routes->get( 'login',    'AuthController::showLogin');
$routes->post('login',    'AuthController::login_auth', ['filter' => 'csrf']);
$routes->get( 'register', 'AuthController::showRegister');
$routes->post('register', 'AuthController::register', ['filter' => 'csrf']);

// Old back-compat path kept while we migrate any legacy embeds.
$routes->get( 'loginn',   'AuthController::showLogin');
$routes->post('loginn',   'AuthController::login_auth', ['filter' => 'csrf']);

// Password reset (single-use sha256 token, 1h TTL).
$routes->get( 'forgot-password', 'PasswordResetController::requestForm');
$routes->post('forgot-password', 'PasswordResetController::requestSend', ['filter' => 'csrf']);
$routes->get( 'reset-password',  'PasswordResetController::resetForm');
$routes->post('reset-password',  'PasswordResetController::resetSubmit', ['filter' => 'csrf']);

// Legacy paths → canonical surfaces. Use closures so CI4 doesn't try to
// resolve the destination as a named route (addRedirect with a non-route
// string mangles into the controller-class encoded URL).
$routes->get('front_login',  static fn() => redirect()->to('/login',    301));
$routes->get('new_login',    static fn() => redirect()->to('/login',    301));
$routes->get('registration', static fn() => redirect()->to('/register', 301));
$routes->get('logout', 'AuthController::logout');

// Invitation acceptance routes (no auth required)
$routes->get('invite/accept/(:segment)', 'AuthController::showAcceptInvite/$1');
$routes->post('invite/accept', 'AuthController::acceptInvite');
$routes->get('invite/magic-link/(:segment)', 'InvitationController::verifyMagicLinkInvitation/$1');






// Optional: a simple dashboard route to land on after login


// /dashboard used to render the legacy whitelabel-tenant view that has its
// own bare <html> chrome and no platform branding — domain management has
// since moved to /agency, so /dashboard is dead. Forward to the real,
// branded SaaS dashboard. The redirect preserves the host (white-label
// custom domain stays put) so customers land on a branded page.
$routes->get('dashboard', static fn() => redirect()->to('/agent_builder/dashboard'));
$routes->post('dashboard/add-domain', 'DashboardController::addDomain', ['filter' => ['requireLogin', 'tenantAccessSession', 'csrf']]);
$routes->post('dashboard/verify-domain', 'DashboardController::verifyDomain', ['filter' => ['requireLogin', 'tenantAccessSession', 'csrf']]);


// Owner admin (users + branding)
//$routes->group('admin', ['filter' => 'requireLogin,tenantAccessSession,ownerOnly'], static function($routes) {
$routes->get('admin/users', 'OwnerUsersController::index', ['filter' => ['requireLogin', 'tenantAccessSession', 'ownerOnly']]);
$routes->get('admin/users/create', 'OwnerUsersController::create', ['filter' => ['requireLogin', 'tenantAccessSession', 'ownerOnly']]);
$routes->post('admin/users', 'OwnerUsersController::store', ['filter' => ['requireLogin', 'tenantAccessSession', 'csrf', 'ownerOnly']]);
$routes->post('admin/users/delete', 'OwnerUsersController::delete', ['filter' => ['requireLogin', 'tenantAccessSession', 'csrf', 'ownerOnly']]);


// Whitelabel branding is APEX-only per swiftly.txt — gated by `whitelabel` flag.
$routes->get('admin/branding', 'BrandingController::edit', ['filter' => ['requireLogin', 'tenantAccessSession', 'ownerOnly', 'planFeature:whitelabel']]);
$routes->post('admin/branding', 'BrandingController::update', ['filter' => ['requireLogin', 'tenantAccessSession', 'csrf', 'ownerOnly', 'planFeature:whitelabel']]);
//});

// $routes->get('admin/pixel-settings', 'PixelSettingsController::index', ['filter' => ['requireLogin', 'tenantAccessSession', 'ownerOnly']]);
// $routes->post('admin/pixel-settings/update', 'PixelSettingsController::update', ['filter' => ['requireLogin', 'tenantAccessSession', 'csrf', 'ownerOnly']]);
// $routes->post('admin/pixel-settings/test', 'PixelSettingsController::test', ['filter' => ['requireLogin', 'tenantAccessSession', 'ownerOnly']]);
// $routes->get('admin/pixel-settings-test', function () {
//     return view('admin/pixel_settings_simple');
// });

// $routes->post('admin/pixel-settings-test/update', function () {
//     // Simple test update - just show the posted data
//     $data = [
//         'pixel_id' => $_POST['pixel_id'] ?? '',
//         'access_token' => $_POST['access_token'] ?? '',
//         'api_version' => $_POST['api_version'] ?? '',
//         'enabled' => isset($_POST['enabled']) ? 'Yes' : 'No',
//         'log_events' => isset($_POST['log_events']) ? 'Yes' : 'No'
//     ];

//     return view('admin/pixel_settings_simple', ['success_message' => 'Settings received!', 'form_data' => $data]);
// });

// // Debug route - no filters at all
// $routes->get('admin/pixel-debug', function () {
//     $session = session();
//     $allSession = $session->get();

//     return 'Debug Session Info:<br>' .
//         'userID: ' . ($session->get('userID') ?? 'none') . '<br>' .
//         'user_id: ' . ($session->get('user_id') ?? 'none') . '<br>' .
//         'active_tenant_id: ' . ($session->get('active_tenant_id') ?? 'none') . '<br>' .
//         'email: ' . ($session->get('email') ?? 'none') . '<br>' .
//         'isLoggedIn: ' . ($session->get('isLoggedIn') ?? 'none') . '<br>' .
//         'All session data: ' . print_r($allSession, true);
// });

// // Completely open pixel settings test (no login required)
// $routes->get('admin/pixel-open', function () {
//     return view('admin/pixel_settings_simple');
// });

// // Test pixel events
// $routes->get('admin/pixel-test-events', function () {
//     $metaPixel = new \App\Helpers\MetaPixelHelper();

//     // Test user registration event
//     $metaPixel->trackUserRegistration(144740, 'contact@asksquirrel.tech');

//     return 'Pixel test events sent! Check Facebook Events Manager.';
// });

$routes->group('new_agent_builder', function ($routes) {
    $routes->get('/', 'SinglePageAgentBuilderController::index', ['as' => 'new_agent_builder_index'], ['filter' => 'authGuard']);
    $routes->get('redesigned', 'SinglePageAgentBuilderController::redesigned', ['as' => 'new_agent_builder_redesigned'], ['filter' => 'authGuard']);
    $routes->post('save_step1', 'SinglePageAgentBuilderController::saveStep1', ['as' => 'new_agent_builder_save_step1'], ['filter' => 'authGuard']);
    $routes->post('save_step2', 'SinglePageAgentBuilderController::saveStep2', ['as' => 'new_agent_builder_save_step2'], ['filter' => 'authGuard']);
    $routes->post('save_step3', 'SinglePageAgentBuilderController::saveStep3', ['as' => 'new_agent_builder_save_step3'], ['filter' => 'authGuard']);
    $routes->post('kb_process/(:num)', 'SinglePageAgentBuilderController::kbProcess/$1', ['as' => 'new_agent_builder_kb_process'], ['filter' => 'authGuard']);
    $routes->get('kb_status/(:num)',  'SinglePageAgentBuilderController::kbStatus/$1',  ['as' => 'new_agent_builder_kb_status'],  ['filter' => 'authGuard']);
    $routes->post('delete_draft/(:num)', 'SinglePageAgentBuilderController::deleteDraft/$1', ['as' => 'new_agent_builder_delete_draft'], ['filter' => 'authGuard']);
    $routes->post('save_step4', 'SinglePageAgentBuilderController::saveStep4', ['as' => 'new_agent_builder_save_step4'], ['filter' => 'authGuard']);
    $routes->post('launch_agent', 'SinglePageAgentBuilderController::launchAgent', ['as' => 'new_agent_builder_launch_agent'], ['filter' => 'authGuard']);
    $routes->post('generate_prompt_preview', 'SinglePageAgentBuilderController::generatePromptPreview', ['as' => 'new_agent_builder_generate_prompt_preview', 'filter' => ['authGuard', 'openaiThrottle:builder']]);
    $routes->post('editAgent', 'SinglePageAgentBuilderController::editAgent', ['as' => 'new_agent_builder_editAgent'], ['filter' => 'authGuard']);
    $routes->post('draft_agent', 'SinglePageAgentBuilderController::DraftAgent', ['as' => 'new_agent_builder_draft_agent'], ['filter' => 'authGuard']);
    // $routes->get('launch_success', 'SinglePageAgentBuilderController::launch_success', ['as' => 'new_agent_builder_launch_success']); // New success page
});

$routes->get('launch_success', 'SinglePageAgentBuilderController::view_widget', ['as' => 'new_agent_builder_launch_success', 'filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('agent_builder/widget_appearance/save', 'SinglePageAgentBuilderController::saveWidgetAppearance', ['filter' => 'authGuard']);

// Clone an existing agent into a new draft. Opens the builder pre-populated.
$routes->post('agents/clone/(:num)', 'SinglePageAgentBuilderController::cloneAgent/$1', ['as' => 'agents_clone', 'filter' => 'authGuard']);
// Agent image upload (widget launcher image + builder avatar). Used by the
// Customize panel and the single-page builder; auto-routing is off so it needs
// an explicit route.
$routes->post('agents/upload-image', 'SinglePageAgentBuilderController::uploadAgentImage', ['filter' => 'authGuard']);
// Widget launcher image → saved to local uploads/ (no S3). Used by the Customize panel.
$routes->post('agents/upload-launcher-image', 'SinglePageAgentBuilderController::uploadLauncherImage', ['filter' => 'authGuard']);
// Widget appearance templates (save / apply / delete) — reusable across agents.
$routes->post('widget-templates/save', 'SinglePageAgentBuilderController::saveWidgetTemplate', ['filter' => 'authGuard']);
$routes->post('widget-templates/delete', 'SinglePageAgentBuilderController::deleteWidgetTemplate', ['filter' => 'authGuard']);

// Affiliate portal + Stripe Connect onboarding. All behind authGuard — the
// page relies on session userID.
$routes->get ('affiliate',                    'AffiliateController::index',             ['as' => 'affiliate_index',             'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/matrix',             'AffiliateController::matrixPage',        ['as' => 'affiliate_matrix',            'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/referrals',          'AffiliateController::referralsPage',     ['as' => 'affiliate_referrals',         'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/commissions',        'AffiliateController::commissionsPage',   ['as' => 'affiliate_commissions',       'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/payouts',            'AffiliateController::payoutsPage',       ['as' => 'affiliate_payouts',           'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/wise-payout',        'AffiliateController::wisePayoutPage',    ['as' => 'affiliate_wise_payout_page',  'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/transactions',       'AffiliateController::transactionsPage',  ['as' => 'affiliate_transactions',      'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/resources',          'AffiliateController::resourcesPage',     ['as' => 'affiliate_resources',         'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/resources/bundle',   'AffiliateController::resourcesBundle',   ['as' => 'affiliate_resources_bundle',  'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/vsfunnel/save',      'AffiliateController::saveVsfunnel',      ['as' => 'affiliate_vsfunnel_save',     'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->match(['get','post'], 'affiliate/connect/start', 'AffiliateController::connectStart', ['as' => 'affiliate_connect_start', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/connect/return',     'AffiliateController::connectReturn',     ['as' => 'affiliate_connect_return',    'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/connect/refresh',    'AffiliateController::connectRefresh',    ['as' => 'affiliate_connect_refresh',   'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/connect/dashboard',  'AffiliateController::connectDashboard',  ['as' => 'affiliate_connect_dashboard', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/connect/disconnect', 'AffiliateController::connectDisconnect', ['as' => 'affiliate_connect_disconnect', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/btc-address/save',  'AffiliateController::btcAddressSave',  ['as' => 'affiliate_btc_address_save',  'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/btc-address/clear', 'AffiliateController::btcAddressClear', ['as' => 'affiliate_btc_address_clear', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/btc-address/confirm/(:any)', 'AffiliateController::btcAddressConfirm/$1', ['as' => 'affiliate_btc_address_confirm']);
$routes->post('affiliate/wise/select',                   'AffiliateController::wiseSelectMethod',         ['as' => 'affiliate_wise_select',            'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/wise/requirements',             'AffiliateController::wiseRequirements',         ['as' => 'affiliate_wise_requirements',      'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/wise/requirements/refresh',     'AffiliateController::wiseRequirementsRefresh',  ['as' => 'affiliate_wise_requirements_refresh', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/wise/recipient/save',           'AffiliateController::wiseRecipientSave',        ['as' => 'affiliate_wise_recipient_save',    'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/wise/recipient/clear',          'AffiliateController::wiseRecipientClear',       ['as' => 'affiliate_wise_recipient_clear',   'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/wise/recipient/confirm/(:any)', 'AffiliateController::wiseRecipientConfirm/$1',  ['as' => 'affiliate_wise_recipient_confirm']);

// MFA / TOTP
$routes->get ('mfa/setup',         'MfaController::setup',          ['filter' => 'authGuard']);
$routes->post('mfa/setup/verify',  'MfaController::setupVerify',    ['filter' => 'authGuard']);
$routes->get ('mfa/status',        'MfaController::status',         ['filter' => 'authGuard']);
$routes->get ('mfa/disable',       'MfaController::disableForm',    ['filter' => 'authGuard']);
$routes->post('mfa/disable',       'MfaController::disableSubmit',  ['filter' => 'authGuard']);

// Plan purchase — picks a plan/cycle → Stripe Checkout → success fires
// invoice.payment_succeeded → MlmWebhookHandler → activation + matrix + commissions.
$routes->post('affiliate/purchase/start',      'AffiliateController::purchaseStart',      ['as' => 'affiliate_purchase_start',      'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/purchase/return',     'AffiliateController::purchaseReturn',     ['as' => 'affiliate_purchase_return',     'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/purchase/start-btc',          'AffiliateController::purchaseStartBtc',         ['as' => 'affiliate_purchase_start_btc',          'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/purchase/start-btc-lifetime', 'AffiliateController::purchaseStartBtcLifetime', ['as' => 'affiliate_purchase_start_btc_lifetime', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->get ('affiliate/purchase/return-btc',         'AffiliateController::purchaseReturnBtc',         ['as' => 'affiliate_purchase_return_btc',         'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/subscription/manage', 'AffiliateController::manageSubscription', ['as' => 'affiliate_subscription_manage', 'filter' => ['authGuard', 'accountOwnerOnly']]);
$routes->post('affiliate/sync',                'AffiliateController::syncFromStripe',     ['as' => 'affiliate_sync',                'filter' => ['authGuard', 'accountOwnerOnly']]);

// MLM test tool — synthetic activations for QA/demo. NO Stripe involvement.
$routes->get ('mlm-test',                      'MlmTestToolController::index');
$routes->post('mlm-test/create',               'MlmTestToolController::create');
$routes->get ('mlm-test/transactions/(:num)',  'MlmTestToolController::transactions/$1');
$routes->get ('mlm-test/matrix/(:num)',        'MlmTestToolController::matrix/$1');
$routes->post('mlm-test/reset',                'MlmTestToolController::reset');

$routes->post('getVapiData/(:num)', 'AgentBuilderController::getVapiData/$1');
$routes->post('getVapiData', 'AgentBuilderController::getVapiData/144737'); // Catch-all webhook route
$routes->post('webhook/fish/voice/([a-f0-9]{32})', 'FishCallWebhookController::receive/$1');
$routes->post('webhook/fish/inbound/([a-f0-9]{32})', 'FishCallWebhookController::inbound/$1');
$routes->post('webhook/fish/tool/([a-f0-9]{32})/([a-z_]{1,31})', 'IntegrationsController::fishVoiceTool/$1/$2');
$routes->post('webhook/agent-tools/vapi/(:num)/([a-z_]{1,31})', 'IntegrationsController::vapiWorkspaceTool/$1/$2');
$routes->post('webhook/agent-tools/tavus', 'IntegrationsController::tavusWorkspaceTool');
$routes->post('webhook/outbound-call', 'OutboundCampaignsController::vapi_webhook'); // Outbound webhook route
// Token-guarded (admin.token) backfill: mirror historical campaign calls into
// sg_conversations so old voice calls appear in the Conversations inbox. Safe to
// re-run (idempotent); batched via ?limit=&offset=. Self-guarded (like the other
// webhook/* endpoints) so it stays off the subAccountAccess-required campaign path.
$routes->get('webhook/reconcile-campaign-conversations', 'OutboundCampaignsController::reconcile_conversations');
// Background poller (token-guarded, cron every 1–2 min): mirror recently-finished
// campaign calls into Conversations/Contacts as they happen, independent of the
// VAPI end-of-call webhook or anyone opening the campaign detail page.
$routes->get('webhook/reconcile-recent-calls', 'OutboundCampaignsController::reconcile_recent');
$routes->get('updateMissingSummaries/(:segment)', 'AgentBuilderController::updateMissingSummaries/$1');
$routes->get('updateMissingCampaignSummaries/(:segment)', 'AgentBuilderController::updateMissingCampaignSummaries/$1');


$routes->post('saveHubSpotSubmit', 'IntegrationsController::saveHubSpotSubmit', ['filter' => 'authGuard']);

$routes->get('/start', 'Home::new_dashboard');
$routes->get('/product', 'MarketingController::platform', ['filter' => 'launchGate']);
$routes->get('/solutions', 'MarketingController::platform', ['filter' => 'launchGate']);
$routes->get('/resources', 'MarketingController::pricing', ['filter' => 'launchGate']);
$routes->get('/company', static fn () => redirect()->to('/', 302));
$routes->get('/pricing', 'Home::pricing');
// /registration → /register handled by closure at line ~275. Don't override.
// $routes->get('/registration', 'Home::registration');     // disabled — duplicate of /register
$routes->post('/submit_reg', static fn () => redirect()->to(site_url('register'), 303));
$routes->get('/psuccess', static fn () => redirect()->to(site_url('agent_builder/billing')), ['filter' => 'authGuard']);
$routes->get('/ponesuccess', 'AgentBuilderController::payment_success', ['filter' => 'authGuard']);
$routes->get('/privacy', static fn () => redirect()->to(site_url('legal/privacy'), 301));
$routes->get('/terms', static fn () => redirect()->to(site_url('legal/terms'), 301));
$routes->post('stripe/webhook', 'Webhook::stripe');
$routes->post('stripe/connect-webhook', 'Webhook::stripeConnect');
$routes->post('btcpay/webhook', 'BTCPayWebhook::ingest');
$routes->post('wise/webhook', 'WiseWebhook::ingest');

// BTCPay test tool — gated by BTCPAY_ALLOWED_USER_IDS, 404s for everyone else.
$routes->get ('btcpay-test',         'BTCPayTestController::index',            ['filter' => 'authGuard']);
$routes->post('btcpay-test/create',  'BTCPayTestController::create',           ['filter' => 'authGuard']);
$routes->get ('btcpay-test/return',  'BTCPayTestController::returnFromBtcpay', ['filter' => 'authGuard']);

$routes->post('agent/add_balcne', 'AgentBuilderController::paymey_now_stripe', ['filter' => 'authGuard']);

// $routes->get('new_login', 'Home::login');   // disabled — redirected to /login at line ~273


// The filtered edit-agent group below owns the editor GET and POST routes.





// The editor uses the canonical asset even when public/ is the document root.
$routes->get('assets/agent-editor.js', static function () {
    $path = ROOTPATH . 'cdn/single_page_agent_builder_redesigned.js';
    return service('response')->setContentType('application/javascript', 'UTF-8')
        ->setHeader('Cache-Control', 'public, max-age=86400')
        ->setBody(file_get_contents($path));
});

$routes->group('edit-agent', ['filter' => ['authGuard', 'subAccountAccess', 'openaiThrottle:builder']], function ($routes) {
    // Route for displaying the edit page for a specific agent ID (GET request)
    // This allows you to load the page like: your_site_url/edit-agent/123
    $routes->get('(:segment)', 'EditAgentController::index/$1');
    // Routes for saving individual steps (POST requests)
    // The agentId is expected to be part of the POST data, not the URL segment for these.
    $routes->post('stage_fields', 'EditAgentController::stageFields', ['filter' => 'csrf']);
    $routes->post('update_step1', 'EditAgentController::update_step1');
    $routes->post('update_step2', 'EditAgentController::update_step2');
    $routes->post('update_step3', 'EditAgentController::update_step3'); // For processing knowledge and saving step 3 data
    $routes->post('update_step4', 'EditAgentController::update_step4');
    // Specific actions
    $routes->post('process_knowledge', 'EditAgentController::processKnowledge'); // For the "Process Knowledge" button
    $routes->post('generatePromptPreview', 'EditAgentController::generatePromptPreview'); // For dynamic prompt generation
    // Final save/update action (could be the same as updateStep4 or a dedicated endpoint)
    $routes->post('save_agent_updates', 'EditAgentController::saveAgentUpdates'); // The final button to save all changes
    $routes->post('launchAgent', 'EditAgentController::launchAgent'); // If there's a specific "launch" after editing flow
    $routes->post('get_session_data', 'EditAgentController::get_session_data'); // Get current session data
    $routes->post('toggle-sms', 'EditAgentController::toggle_sms');
});

$routes->get('agent_builder/my_integration', 'IntegrationsController::my_integration', ['filter' => 'authGuard']);
$routes->post('saveHubSpotSubmit', 'IntegrationsController::saveHubSpotSubmit', ['filter' => 'authGuard']);
// Sending Domains — SendGrid domain authentication (own-domain email), workspace-scoped
$routes->group('email/domains', ['filter' => ['authGuard', 'subAccountAccess']], function ($routes) {
    $routes->get('/',               'SendingDomainsController::index');
    $routes->post('add',            'SendingDomainsController::add');
    $routes->post('agent-sender',   'SendingDomainsController::agentSender');
    $routes->post('(:num)/verify',  'SendingDomainsController::verify/$1');
    $routes->post('(:num)/receiving', 'SendingDomainsController::setupReceiving/$1');
    $routes->post('(:num)/sender',  'SendingDomainsController::setSender/$1');
    $routes->post('(:num)/delete',  'SendingDomainsController::delete/$1');
});

// Account Settings hub — Email Setup / Domain Setup / Phone Settings / Integrations
// share the CRM-style left sidebar (settings/_account_layout). Domain Setup manages
// per-workspace public "content domains" for funnels / booking / video-call pages.
$routes->get ('settings/account',         static function () { return redirect()->to(base_url('settings/account/email')); });
$routes->get ('settings/account/email',   'SendingDomainsController::index',       ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->get ('settings/account/domains', 'WorkspaceDomainController::index',       ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('settings/account/domains/add',               'WorkspaceDomainController::add',       ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('settings/account/domains/(:segment)/verify', 'WorkspaceDomainController::verify/$1', ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->get ('settings/account/domains/(:segment)/status', 'WorkspaceDomainController::status/$1', ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('settings/account/domains/(:segment)/delete', 'WorkspaceDomainController::delete/$1', ['filter' => ['authGuard', 'subAccountAccess']]);
// Custom-path → product mappings (go.acme.com/optin → a funnel/booking page).
$routes->post('settings/account/domains/(:segment)/routes',              'WorkspaceDomainController::addRoute/$1',       ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('settings/account/domains/(:segment)/routes/(:num)/delete', 'WorkspaceDomainController::deleteRoute/$1/$2', ['filter' => ['authGuard', 'subAccountAccess']]);

// v2 is now the default at /manage_contact — every existing menu/sidebar link
// picks up v2 without changes. /v1 kept as a fallback while we settle in.
$routes->get('manage_contact', 'ContactController::indexV2', ['filter' => 'subAccountAccess']);
$routes->post('manage_contact/delete', 'ContactController::deleteContacts', ['filter' => 'subAccountAccess']);

// One-off maintenance utilities (hard-gated to 145310 in-controller; dry-run by default)
$routes->get('admin/maint/dedupe-contacts',      'MaintenanceController::dedupeContacts',    ['filter' => 'authGuard']);
$routes->get('admin/maint/backfill-email-times', 'MaintenanceController::backfillEmailTimes', ['filter' => 'authGuard']);
$routes->get('admin/maint/reprovision-agent-dates', 'MaintenanceController::reprovisionAgentDates', ['filter' => 'authGuard']);
$routes->get('manage_contact/v1', 'ContactController::index', ['filter' => 'authGuard']);
$routes->get('manage_contact/v2', 'ContactController::indexV2', ['filter' => 'subAccountAccess']);
$routes->get('manage_contact/(:num)', 'ContactController::detail/$1', ['filter' => 'authGuard']);
$routes->post('submit_contact_info', 'ContactController::submit_contact_info', ['filter' => 'authGuard']);
$routes->get('download_contact', 'ContactController::download_contact', ['filter' => 'authGuard']);
$routes->post('search_contact', 'ContactController::search_contact', ['filter' => 'authGuard']);
$routes->post('agent_builder/deleteAgent/(:num)', 'AgentBuilderController::deleteAgentVapiAssistant/$1', ['filter' => ['authGuard', 'csrf']]);
$routes->get('agent_builder/deleteAgentToken', 'AgentBuilderController::deleteAgentToken', ['filter' => 'authGuard']);

$routes->post('deleteHubSpotSubmit', 'IntegrationsController::deleteHubSpotSubmit', ['filter' => 'authGuard']);

// Generic gray-label "Agent Integrator" OAuth flow — replaces manual paste-key
// forms with click-Connect for providers that support OAuth. The {provider}
// segment is dispatched in IntegrationConnectionsController against a
// registry; unknown providers 404. Coexists with the legacy runtime proxy
// routes below (different verbs and action names, no collision).
// Per-integration gating — the (:segment) is the provider key (twilio, hubspot,
// ghl, calendly, zoho, gcal, shopify, stripe, mailchimp). The
// integrationFeature filter reads the segment, looks up
// `integration_<provider>` against the user's package, and bounces to /billing
// when the package doesn't include it.
$routes->get('integrations/(:segment)/connect',           'IntegrationConnectionsController::start/$1',                ['filter' => ['authGuard', 'integrationFeature']]);
// Callback is intentionally NOT behind authGuard. The cross-domain redirect
// from the OAuth provider can drop the session cookie (SameSite enforcement),
// which would otherwise bounce the user to /login before our handler can
// resolve the state token from the DB and re-establish the session.
$routes->get('integrations/(:segment)/callback',          'IntegrationConnectionsController::callback/$1');
$routes->post('integrations/(:segment)/disconnect/(:num)', 'IntegrationConnectionsController::disconnect/$1/$2',         ['filter' => ['authGuard', 'integrationFeature']]);
$routes->post('integrations/(:segment)/test/(:num)',       'IntegrationConnectionsController::test/$1/$2',               ['filter' => ['authGuard', 'integrationFeature']]);

// Google Calendar proxy endpoints (called by AI agent tools)
$routes->post('integrations/gcal/check_slots', 'IntegrationsController::gcalCheckSlots');
$routes->post('integrations/gcal/book_appointment', 'IntegrationsController::gcalBookAppointment');

// Zoho Bookings proxy endpoints (called by AI agent tools)
$routes->post('integrations/zoho/check_slots', 'IntegrationsController::zohoCheckSlots');
$routes->post('integrations/zoho/book_appointment', 'IntegrationsController::zohoBookAppointment');

// ClickFunnels proxy endpoints (called by AI agent tools)
$routes->post('integrations/clickfunnels/create_contact', 'IntegrationsController::clickfunnelsCreateContact');
$routes->post('integrations/clickfunnels/lookup_contact', 'IntegrationsController::clickfunnelsLookupContact');
$routes->post('integrations/clickfunnels/apply_tag',      'IntegrationsController::clickfunnelsApplyTag');
$routes->post('integrations/clickfunnels/list_products',  'IntegrationsController::clickfunnelsListProducts');
$routes->post('integrations/clickfunnels/create_order',   'IntegrationsController::clickfunnelsCreateOrder');

// Zoom proxy endpoints (called by AI agent tools)
$routes->post('integrations/zoom/create_meeting',  'IntegrationsController::zoomCreateMeeting');
$routes->post('integrations/zoom/list_meetings',   'IntegrationsController::zoomListMeetings');
$routes->post('integrations/zoom/get_meeting',     'IntegrationsController::zoomGetMeeting');
$routes->post('integrations/zoom/update_meeting',  'IntegrationsController::zoomUpdateMeeting');
$routes->post('integrations/zoom/delete_meeting',  'IntegrationsController::zoomDeleteMeeting');
$routes->post('integrations/zoom/get_recordings',  'IntegrationsController::zoomGetRecordings');
$routes->post('integrations/zoom/list_upcoming',   'IntegrationsController::zoomListUpcoming');

// Stripe proxy endpoints (called by AI agent tools)
$routes->post('integrations/stripe/create_payment_link', 'IntegrationsController::stripeCreatePaymentLink');
$routes->post('integrations/stripe/check_payment', 'IntegrationsController::stripeCheckPayment');

// Shopify proxy endpoints (called by AI agent tools)
$routes->post('integrations/shopify/products', 'IntegrationsController::shopifyFetchProducts');
$routes->post('integrations/shopify/order_status', 'IntegrationsController::shopifyGetOrderStatus');
$routes->post('integrations/shopify/agent_tool', 'IntegrationsController::shopifyAgentTool');

// SendGrid — agent-sent email (called server-to-server by VAPI voice/chat + Tavus)
$routes->post('integrations/sendgrid/send_email', 'IntegrationsController::sendgridSendEmail');

// HubSpot proxy endpoints (called by AI agent tools)
$routes->post('integrations/hubspot/get_contact',           'IntegrationsController::hubspotGetContact');
$routes->post('integrations/hubspot/create_contact',        'IntegrationsController::hubspotCreateContact');
$routes->post('integrations/hubspot/update_contact',        'IntegrationsController::hubspotUpdateContact');
$routes->post('integrations/hubspot/search_contacts',       'IntegrationsController::hubspotSearchContacts');
$routes->post('integrations/hubspot/create_deal',           'IntegrationsController::hubspotCreateDeal');
$routes->post('integrations/hubspot/update_deal',           'IntegrationsController::hubspotUpdateDeal');
$routes->post('integrations/hubspot/log_note',              'IntegrationsController::hubspotLogNote');
$routes->post('integrations/hubspot/associate_contact_deal','IntegrationsController::hubspotAssociateContactDeal');
$routes->post('integrations/hubspot/create_appointment',    'IntegrationsController::hubspotCreateAppointment');
$routes->post('integrations/hubspot/update_appointment',    'IntegrationsController::hubspotUpdateAppointment');
$routes->post('integrations/hubspot/cancel_appointment',    'IntegrationsController::hubspotCancelAppointment');
$routes->post('integrations/hubspot/get_appointment',       'IntegrationsController::hubspotGetAppointment');
$routes->post('integrations/hubspot/search_appointments',   'IntegrationsController::hubspotSearchAppointments');

// GoHighLevel proxy endpoints (called by AI agent tools)
$routes->post('integrations/ghl/get_free_slots',      'IntegrationsController::ghlGetFreeSlots');
$routes->post('integrations/ghl/get_contacts',        'IntegrationsController::ghlGetContacts');
$routes->post('integrations/ghl/create_contact',      'IntegrationsController::ghlCreateContact');
$routes->post('integrations/ghl/book_appointment',    'IntegrationsController::ghlBookAppointment');
$routes->post('integrations/ghl/update_appointment',  'IntegrationsController::ghlUpdateAppointment');

// Calendly proxy endpoints (called by AI agent tools)
$routes->post('integrations/calendly/default_event_type/(:num)', 'IntegrationConnectionsController::setCalendlyDefaultEventType/$1', ['filter' => 'authGuard']);
$routes->post('integrations/calendly/get_event_types',      'IntegrationsController::calendlyGetEventTypes');
$routes->post('integrations/calendly/create_booking_link',  'IntegrationsController::calendlyCreateBookingLink');
$routes->post('integrations/calendly/get_scheduled_events', 'IntegrationsController::calendlyGetScheduledEvents');
$routes->post('integrations/calendly/cancel_event',         'IntegrationsController::calendlyCancelEvent');

// Twilio proxy endpoints (called by AI agent tools)
$routes->post('integrations/twilio/send_sms',      'IntegrationsController::twilioSendSms');
$routes->post('integrations/twilio/send_whatsapp', 'IntegrationsController::twilioSendWhatsapp');

// AskSquirrel contact-capture proxy — channel-agnostic write-path called by every
// chat / voice / video agent's tool to write captured contact info back to
// sg_swiftly_contacts. Unauthed (matches the rest of /integrations/*) — the
// userID in the payload identifies the workspace and the resolver enforces
// ownership before any write.
$routes->post('integrations/swiftly/save_contact', 'IntegrationsController::swiftlySaveContact');
// Platform-managed SMS — called by the VAPI inline tool installed by
// AgentSmsVapiSync when an agent's can_send_sms toggle is on. Uses platform
// Twilio creds + the agent's attached number; gated on workspace A2P.
$routes->post('integrations/swiftly/agent-send-sms', 'IntegrationsController::swiftlyAgentSendSms');
// AskSquirrel native calendar tools (DoMyWork AI agent)
$routes->post('integrations/swiftly/calendar_check_slots',   'IntegrationsController::swiftlyCalendarCheckSlots');
$routes->post('integrations/swiftly/calendar_book',          'IntegrationsController::swiftlyCalendarBook');
$routes->post('integrations/swiftly/calendar_cancel',        'IntegrationsController::swiftlyCalendarCancel');
$routes->post('integrations/swiftly/calendar_update',        'IntegrationsController::swiftlyCalendarUpdate');
$routes->post('integrations/swiftly/calendar_list_bookings', 'IntegrationsController::swiftlyCalendarListBookings');
$routes->post('integrations/swiftly/connect_integration',   'IntegrationsController::swiftlyConnectIntegration');
// AskSquirrel native CRM tools
$routes->post('integrations/swiftly/search_contacts',       'IntegrationsController::swiftlySearchContacts');
$routes->post('integrations/swiftly/get_contact',           'IntegrationsController::swiftlyGetContact');
$routes->post('integrations/swiftly/update_contact',        'IntegrationsController::swiftlyUpdateContact');
$routes->post('integrations/swiftly/add_tag',               'IntegrationsController::swiftlyAddTag');
// AskSquirrel native email tools
$routes->post('integrations/swiftly/send_email',            'IntegrationsController::swiftlySendEmail');
$routes->post('integrations/swiftly/create_draft_campaign', 'IntegrationsController::swiftlyCreateDraftCampaign');
// AskSquirrel native automation tools
$routes->post('integrations/swiftly/list_automations',      'IntegrationsController::swiftlyListAutomations');
$routes->post('integrations/swiftly/create_automation',     'IntegrationsController::swiftlyCreateAutomation');
$routes->post('integrations/swiftly/toggle_automation',     'IntegrationsController::swiftlyToggleAutomation');

// Test Integration endpoint
$routes->post('testIntegration',    'IntegrationsController::testIntegration',    ['filter' => 'authGuard']);
$routes->post('testCredentialsDry', 'IntegrationsController::testCredentialsDry', ['filter' => 'authGuard']);

$routes->post('outboundcampaigns/add_contacts', 'OutboundCampaignsController::add_contacts', ['filter' => ['subAccountAccess', 'planFeature:outbound_campaigns']]);

$routes->get('agent_builder/get_help', 'IntegrationsController::get_help', ['filter' => 'authGuard']);
$routes->post('api/user_credits/', 'AgentBuilderController::getUserCreditPoints');

// Profile management routes
$routes->get('profile', 'ProfileController::index', ['filter' => 'authGuard']);
$routes->get('profile/setup', 'ProfileController::setup', ['filter' => 'authGuard']);
$routes->post('profile/setup', 'ProfileController::processSetup', ['filter' => 'authGuard']);
$routes->post('profile/update', 'ProfileController::update', ['filter' => 'authGuard']);
$routes->post('profile/email/request', 'ProfileController::requestEmailChange', ['filter' => ['authGuard', 'csrf']]);
$routes->post('profile/email/confirm', 'ProfileController::confirmEmailChange', ['filter' => ['authGuard', 'csrf']]);
$routes->post('profile/email/resend',  'ProfileController::resendEmailChange',  ['filter' => ['authGuard', 'csrf']]);
$routes->post('profile/email/cancel',  'ProfileController::cancelEmailChange',  ['filter' => ['authGuard', 'csrf']]);
// The two emailed links are token-authorised: no session required, so they work
// from a phone or any browser. Do NOT add authGuard here.
$routes->get ('profile/email-change/confirm-new/(:any)', 'ProfileController::confirmNewEmail/$1');
$routes->get ('profile/email-change/revoke/(:any)',      'ProfileController::revokeEmailChange/$1');
$routes->post('profile/update-password', 'ProfileController::updatePassword', ['filter' => ['authGuard', 'csrf']]);
$routes->post('profile/regenerate-api-key', 'ProfileController::regenerateApiKey', ['filter' => 'authGuard']);
$routes->post('profile/upload-photo', 'ProfileController::uploadPhoto', ['filter' => 'authGuard']);
$routes->post('profile/delete', 'ProfileController::deleteAccount', ['filter' => 'authGuard']);

$routes->get('/contest', 'Home::contest');

$routes->post('call_flow_structure', 'SinglePageAgentBuilderController::call_flow_structure', ['filter' => ['authGuard', 'openaiThrottle:builder']]);
$routes->post('new_agent_builder/generate_launch_content', 'SinglePageAgentBuilderController::generateLaunchContent', ['filter' => 'subAccountAccess']);
$routes->get('getCall', 'SinglePageAgentBuilderController::getCall');

$routes->get('agent_builder/my_voices', 'MyVoicesController::index', ['filter' => 'authGuard']);
$routes->post('agent_builder/my_voices/preview', 'MyVoicesController::previewVoice', ['filter' => 'authGuard']);
$routes->get('agent_builder/my_voices/fish-library', 'MyVoicesController::fishLibrary', ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('agent_builder/my_voices/select', 'MyVoicesController::selectVoice', ['filter' => 'authGuard']);
$routes->post('agent_builder/my_voices/cleanup', 'MyVoicesController::cleanupAudio', ['filter' => 'authGuard']);
$routes->get('agent_builder/my_voices/tts_status/(:segment)', 'MyVoicesController::ttsStatus/$1', ['filter' => 'authGuard']);
$routes->get('agent_builder/debug_session', 'MyVoicesController::debugSession', ['filter' => 'authGuard']);

$routes->get('/voice-clone', 'CartesiaController::index', ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:voice_cloning']]);
$routes->post('/voice-clone', 'CartesiaController::cloneVoice', ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:voice_cloning', 'csrf']]);

$routes->post('voices/delete/(:segment)', 'CartesiaController::deleteVoice/$1', ['filter' => 'authGuard']);
$routes->post('voices/fish/delete/(:segment)', 'CartesiaController::deleteFishVoice/$1', ['filter' => ['authGuard', 'subAccountAccess', 'csrf']]);
$routes->get('my-voices', 'MyVoicesController::index', ['filter' => 'authGuard']);
$routes->post('cartesia/cleanupVoiceClonePreview', 'CartesiaController::cleanupVoiceClonePreview', ['filter' => ['authGuard', 'planFeature:voice_cloning']]);



$routes->get('contacts', 'ContactController::indexV2', ['filter' => 'subAccountAccess']);
$routes->get('contacts/(:num)', 'ContactController::detail/$1', ['filter' => 'authGuard']);
$routes->post('contacts/add', 'ContactController::addContact');
$routes->post('contacts/delete', 'ContactController::deleteContact');
$routes->post('contacts/export', 'ContactController::exportContacts', ['filter' => 'authGuard']);
$routes->post('contacts/upload-csv', 'ContactController::uploadCsv');
$routes->post('contacts/bulk-tag', 'ContactController::bulkTag');
$routes->post('contacts/(:num)/assign-agent', 'ContactController::assignAgent/$1');
$routes->post('contacts/bulk-assign-agent',   'ContactController::bulkAssignAgent');
$routes->get ('contacts/import-template', 'ContactController::importTemplate', ['filter' => 'authGuard']);
$routes->post('contacts/import-preview',  'ContactController::importPreview');
$routes->post('contacts/import-commit',   'ContactController::importCommit');
$routes->get('contacts/match-ids', 'ContactController::matchIds', ['filter' => 'subAccountAccess']);
$routes->post('contacts/bulk-dial', 'ContactController::bulkDial', ['filter' => 'subAccountAccess']);

// Phase 7 — tags / custom fields / activity timeline / assignment / notes
$routes->group('contacts', ['filter' => 'authGuard'], function ($routes) {
    $routes->post('(:num)/update',               'ContactController::updateContact/$1');
    $routes->post('(:num)/tags',                 'ContactController::tagAttach/$1');
    $routes->post('(:num)/tags/(:num)/delete',   'ContactController::tagDetach/$1/$2');
    $routes->post('(:num)/fields',               'ContactController::customFieldUpsert/$1');
    $routes->post('(:num)/fields/(:num)/delete', 'ContactController::customFieldDelete/$1/$2');
    $routes->post('(:num)/assign',               'ContactController::assign/$1');
    $routes->post('(:num)/notes',                'ContactController::noteAdd/$1');
    $routes->post('(:num)/profile-notes',        'ContactController::saveProfileNotes/$1');
    $routes->get( '(:num)/activities',           'ContactController::activities/$1');
});

// Tag autocomplete + saved filters (per-user)
$routes->get( 'contacts/tags/suggestions',  'ContactController::tagSuggestions',  ['filter' => 'authGuard']);
$routes->get( 'saved_filters',              'ContactController::savedFiltersList',['filter' => 'authGuard']);
$routes->post('saved_filters',              'ContactController::savedFilterCreate',['filter' => 'authGuard']);
$routes->post('saved_filters/(:num)/delete','ContactController::savedFilterDelete/$1',['filter' => 'authGuard']);
$routes->post('saved_filters/(:num)/default','ContactController::savedFilterDefault/$1',['filter' => 'authGuard']);
//api
$routes->get('api_key', 'ContactController::api_key', ['filter' => 'authGuard']);
$routes->post('/campaigns_webhook', 'OutboundCampaignsController::campaigns_webhook');


$routes->post('chat-proxy/create-session', 'ChatProxy::createSession');
$routes->post('chat-proxy/send-message', 'ChatProxy::sendMessage');
$routes->post('chat-proxy/end-session',  'ChatProxy::endSession');
$routes->post('chat-proxy/poll-messages','ChatProxy::pollMessages');

// Conversations (GHL-style inbox) — replaces legacy /agent_builder/list_session_history
$routes->group('conversations', ['filter' => 'subAccountAccess'], function ($routes) {
    $routes->get('/',                     'ConversationsController::inbox');
    $routes->get('(:num)',                'ConversationsController::detail/$1');
    $routes->post('(:num)/view',          'ConversationsController::markViewed/$1');
    $routes->post('(:num)/unread',        'ConversationsController::markUnread/$1');
    $routes->post('(:num)/close',         'ConversationsController::closeSession/$1');
    $routes->post('(:num)/pause',         'ConversationsController::pause/$1');
    $routes->post('(:num)/resume',        'ConversationsController::resume/$1');
    $routes->post('(:num)/reply',         'ConversationsController::reply/$1');
    $routes->post('contact/(:num)/send',  'ConversationsController::sendToContact/$1');
    $routes->post('contact/(:num)/view',  'ConversationsController::markContactViewed/$1');
    $routes->post('contact/(:num)/unread','ConversationsController::markContactUnread/$1');
    $routes->post('bulk-send',            'ConversationsController::bulkSend');
    $routes->post('bulk-delete',          'ConversationsController::bulkDelete');
    $routes->post('bulk-mark-read',       'ConversationsController::bulkMarkRead');
    $routes->post('bulk-mark-unread',     'ConversationsController::bulkMarkUnread');
    $routes->get('contact/(:num)',        'ConversationsController::byContact/$1');
    $routes->get('api/messages/(:num)',   'ConversationsController::apiMessages/$1');
    $routes->get('api/timeline/(:num)',   'ConversationsController::apiTimeline/$1');
    $routes->get('api/contact-timeline/(:num)', 'ConversationsController::apiContactTimeline/$1');
    $routes->get('api/transcript/(:num)', 'ConversationsController::apiTranscript/$1');
    $routes->get('api/recordings/(:num)', 'ConversationsController::fishRecordings/$1');
    $routes->get('api/list',              'ConversationsController::apiList');
});
// Authenticated proxy for Vapi call recordings (public URLs retired 2026-07-25).
// subAccountAccess supplies accessible_sub_account_ids for the ownership check.
$routes->get('recordings/vapi/(:segment)', 'ConversationsController::vapiRecording/$1', ['filter' => 'subAccountAccess']);
// Redirect old sidebar URL so existing bookmarks still work
$routes->get('agent_builder/list_session_history', static function () {
    return redirect()->to('/conversations');
});

// HTTP-triggered replacement for the conversations:close-stale cron on hosts
// without shell access. Protected by CRON_SECRET_KEY in .env.
$routes->match(['get', 'post'], '_cron/close-stale', 'ConversationsController::runCloseStale');

// Promotes scheduled email changes (48h delay) to sg_users.email and expires
// abandoned requests. Same shared secret; also `php spark email:activate`.
$routes->match(['get', 'post'], '_cron/email-change/activate', 'EmailChangeCronController::activate');

$routes->get('documentation', 'DocumentationController::index', ['filter' => 'authGuard']);

// Help Center — public, standalone how-to articles (no auth, no app chrome).
$routes->get('help-center', 'HelpCenterController::index');
$routes->get('help-center/(:segment)', 'HelpCenterController::article/$1');

// Twilio Number Purchase Routes
$routes->post('search-twilio-numbers', 'VapiController::searchTwilioNumbers', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('purchase-twilio-number', 'VapiController::purchaseTwilioNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('release-twilio-number', 'VapiController::releaseTwilioNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->get('my-twilio-numbers', 'VapiController::getMyTwilioNumbers', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('twilio-pricing', 'VapiController::getTwilioPricing', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('suspend-twilio-number', 'VapiController::suspendTwilioNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('reactivate-twilio-number', 'VapiController::reactivateTwilioNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('refund-twilio-credits', 'VapiController::refundCredits', ['filter' => ['authGuard', 'planFeature:channel_voice']]);

// VAPI Integration Routes
$routes->get('vapi-integration', 'VapiController::index', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('vapi-integration/import-twilio-number', 'VapiController::importTwilioNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('vapi-integration/connect-number-to-assistant', 'VapiController::connectNumberToAssistant', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('vapi-integration/disconnect-phone-number', 'VapiController::disconnectPhoneNumberFromAssistant', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->post('vapi-integration/delete-phone-number', 'VapiController::deletePhoneNumber', ['filter' => ['authGuard', 'planFeature:channel_voice']]);
$routes->get('vapi-integration/check-phone-records', 'VapiController::checkPhoneRecords', ['filter' => 'authGuard']);
$routes->get('vapi-integration/fix-phone-record/(:num)', 'VapiController::fixPhoneRecord/$1', ['filter' => 'authGuard']);
$routes->get('vapi-integration/fix-all-phone-records', 'VapiController::fixAllPhoneRecords', ['filter' => 'authGuard']);
// Cron-hittable self-heal + monitor for the shared VAPI org. No auth filter:
// guarded in-controller by ?token=<app.reconcileToken>. See VapiController::reconcilePhoneNumbers.
$routes->get('vapi-integration/reconcile', 'VapiController::reconcilePhoneNumbers');
$routes->post('vapi-integration/refresh-twilio-oauth-token', 'VapiController::refreshTwilioOAuthToken', ['filter' => 'authGuard']);

// Twilio A2P 10DLC registration (brand + campaign) — workspace-scoped.
// `a2pGate` keeps the feature behind an allowlist (env: A2P_ALLOWED_USER_IDS)
// during soft launch. Remove that filter to flip the feature on for everyone.
$routes->group('a2p', ['filter' => ['authGuard', 'a2pGate']], function ($routes) {
    $routes->get('start',            'TwilioA2pController::start');
    $routes->get('resume',           'TwilioA2pController::resume');
    $routes->post('save-tier',       'TwilioA2pController::saveTier');
    $routes->get('business',         'TwilioA2pController::business');
    $routes->post('save-business',   'TwilioA2pController::saveBusiness');
    $routes->get('contact',          'TwilioA2pController::contact');
    $routes->post('save-contact',    'TwilioA2pController::saveContact');
    $routes->get('campaign',         'TwilioA2pController::campaign');
    $routes->post('save-campaign',   'TwilioA2pController::saveCampaign');
    $routes->get('review',           'TwilioA2pController::review');
    $routes->post('submit',          'TwilioA2pController::submit');
    $routes->get('resubmit-campaign',  'TwilioA2pController::resubmitCampaign');
    $routes->post('resubmit-campaign', 'TwilioA2pController::resubmitCampaignSubmit');
    $routes->post('refresh-status',  'TwilioA2pController::refreshStatus');
    $routes->post('imported-status', 'TwilioA2pController::importedStatus');
    $routes->get('diagnostic',       'TwilioA2pController::diagnostic');
});

// Tavus Video Integration Routes
$routes->group('tavus', ['filter' => 'authGuard'], function ($routes) {
    $routes->get('replicas', 'TavusController::listReplicas');
    $routes->get('replicas/(:any)', 'TavusController::getReplicaDetails/$1');
    $routes->get('personas', 'TavusController::listPersonas');
    $routes->get('personas/(:any)', 'TavusController::getPersonaDetails/$1');
    $routes->post('persona', 'TavusController::createPersona');
});

// Separate route for replica creation without auth filter to avoid session issues
$routes->post('tavus/replicas', 'TavusController::createReplica');

// Tavus token endpoint for video widgets (no auth filter to allow widget access)
// The video/* aliases hide the Tavus vendor name from public embed snippets.
$routes->post('server/tavus-token.php', 'TavusController::createToken');
$routes->post('tavus/token', 'TavusController::createToken');
$routes->post('video/token', 'TavusController::createToken');
$routes->options('video/token', 'TavusController::createToken');

// Tavus tool execution endpoint (called by video widgets for tool calls)
$routes->post('tavus/executeTool', 'TavusController::executeTool');
$routes->post('video/executeTool', 'TavusController::executeTool');
$routes->options('video/executeTool', 'TavusController::executeTool');
// Tavus tool logs viewer (auth required)
$routes->get('tavus/toolLogs', 'TavusController::toolLogs', ['filter' => 'authGuard']);

// Tavus webhook endpoint for billing events (no auth filter to allow webhook access)
$routes->post('tavus/webhook', 'TavusController::webhook');

// Tavus knowledge base management (auth required)
$routes->post('tavus/researchCompany', 'TavusController::researchCompany', ['filter' => 'authGuard']);
$routes->post('tavus/updatePersonaKb', 'TavusController::updatePersonaKb', ['filter' => 'authGuard']);

// Tavus test endpoint for development (remove in production)
$routes->post('tavus/test-webhook', 'TavusController::testWebhook');
$routes->get('tavus/testApi', 'TavusController::testApi');
$routes->get('tavus/testPersonaRaw', 'TavusController::testPersonaRaw');
$routes->get('tavus/test-credit', 'TavusController::testCredit');

// My Avatars Page
$routes->get('my-avatars', 'MyAvatarsController::index', ['filter' => ['authGuard', 'planFeature:avatar_videos']]);

// Avatar creation routes
$routes->get('create-avatar', 'AvatarCreationController::index', ['filter' => ['authGuard', 'planFeature:avatar_videos']]);
$routes->post('create-avatar', 'AvatarCreationController::create', ['filter' => ['authGuard', 'planFeature:avatar_videos']]);
$routes->get('avatars/list', 'AvatarCreationController::listUserAvatars', ['filter' => ['authGuard', 'planFeature:avatar_videos']]);
$routes->get('avatars/stock', 'SwiftStreamBuilderController::fetchStockAvatars', ['filter' => ['authGuard', 'planFeature:avatar_videos']]);
$routes->get('avatars/custom', 'SwiftStreamBuilderController::fetchCustomAvatars', ['filter' => ['authGuard', 'planFeature:avatar_videos']]);

// SwiftStream Builder Routes
$routes->group('swiftstream', ['filter' => ['authGuard', 'planFeature:avatar_videos']], function ($routes) {
    $routes->get('builder', 'SwiftStreamBuilderController::index');
    $routes->get('avatars/custom', 'SwiftStreamBuilderController::fetchCustomAvatars');
    $routes->get('avatars/stock', 'SwiftStreamBuilderController::fetchStockAvatars');
    $routes->get('agents/list', 'SwiftStreamBuilderController::listUserAgents');
    $routes->post('import-agent', 'SwiftStreamBuilderController::importAgent');
    $routes->post('launch', 'SwiftStreamBuilderController::launchAgent');
    $routes->post('clear-wizard', 'SwiftStreamBuilderController::clearWizard');

    // Legacy routes for backward compatibility (can be removed later)
    $routes->post('select-avatar', 'SwiftStreamBuilderController::selectAvatar');
    $routes->get('configuration', 'SwiftStreamBuilderController::configurationChoice');
    $routes->post('import-agent-settings', 'SwiftStreamBuilderController::importAgentSettings');
    $routes->get('edit', 'SwiftStreamBuilderController::editForm');
    $routes->post('save-config', 'SwiftStreamBuilderController::saveConfig');
    $routes->get('confirm', 'SwiftStreamBuilderController::confirmLaunch');
    $routes->get('success', 'SwiftStreamBuilderController::launchSuccess');
});

// Twilio Webhook Routes (no auth required - Twilio calls these)
$routes->post('twilio-webhook/monthly-billing', 'TwilioWebhookController::handleMonthlyBilling');

// Inbound SMS → chat-agent. Configure this URL on the Twilio number's smsUrl.
// No auth filter — Twilio doesn't carry our session. Production should add
// X-Twilio-Signature verification.
$routes->post('twilio/webhook/sms', 'TwilioSmsWebhookController::inbound', ['filter' => 'openaiThrottle:webhook']);
$routes->post('twilio-webhook/trigger-billing', 'TwilioWebhookController::triggerMonthlyBilling', ['filter' => ['authGuard', 'csrf']]);



// Replica / Avatar routes (all auth-guarded)
// Kling.ai avatar video generation — pre-rendered talking-head clips. Distinct
// from Tavus (live video chat) and from SwiftStream / MyAvatars (legacy stock).
$routes->group('avatars/videos', ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:avatar_videos']], function ($routes) {
    $routes->get('',                       'KlingController::dashboard');
    $routes->post('upload',                'KlingController::uploadAssetUrl');
    $routes->post('import-image',          'KlingController::importGeneratedImage');
    $routes->post('generate',              'KlingController::generate');
    $routes->post('combine',               'KlingController::combine');
    $routes->get('relocalize',             'KlingController::relocalizeVideo'); // TEMP — re-pull truncated local videos; remove after use
    $routes->get('status/(:num)',          'KlingController::status/$1');
    $routes->get('list',                   'KlingController::listVideos');
    $routes->get('(:num)/download',        'KlingController::download/$1');
    $routes->post('(:num)/rename',         'KlingController::rename/$1');
    $routes->post('(:num)/delete',         'KlingController::deleteVideo/$1');
    $routes->get('audio/library',          'KlingController::audioLibrary');
    $routes->post('audio/(:num)/delete',   'KlingController::deleteSavedAudio/$1');
});
// Avatar Images — FAL/FLUX Kontext image creator. Outputs feed the Avatar
// Clone + Avatar Video source-image pickers. Gated by the avatar_videos
// entitlement (free to users; we absorb the fal cost).
$routes->group('avatar-images', ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:avatar_images']], function ($routes) {
    $routes->get('',               'ImageCreatorController::index');
    $routes->post('upload',        'ImageCreatorController::uploadSource');
    $routes->post('generate',      'ImageCreatorController::generate');
    $routes->get('list',           'ImageCreatorController::listImages');
    $routes->post('(:num)/rename', 'ImageCreatorController::rename/$1');
    $routes->post('(:num)/delete', 'ImageCreatorController::deleteImage/$1');
});
// Music Studio — FAL/ACE-Step text-to-music creator. Prompt + genre/mood tags,
// optional lyrics, duration. Billed to the user at 115% of our fal cost.
$routes->group('music', ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:music_studio']], function ($routes) {
    $routes->get('',               'MusicController::index');
    $routes->get('inspire',        'MusicController::inspire');
    $routes->post('generate',      'MusicController::generate');
    $routes->get('list',           'MusicController::listTracks');
    $routes->get('(:num)/status',  'MusicController::status/$1');
    $routes->post('(:num)/rename', 'MusicController::rename/$1');
    $routes->post('(:num)/delete', 'MusicController::deleteTrack/$1');
});
// VSFlow — branching video funnel builder (intro video → live AI agent handoff).
// Admin surface gated to allow-listed users via vsflowAccess. The PUBLIC
// hosted page (/vsflow/{slug}) is intentionally outside the group so
// visitors don't need to be logged in.
$routes->group('vsflow', ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:vsflow']], function ($routes) {
    $routes->get('',                       'VsflowController::index',     ['as' => 'vsflow_index']);
    $routes->get('new',                    'VsflowController::create',    ['as' => 'vsflow_new']);
    $routes->post('new',                   'VsflowController::store',     ['as' => 'vsflow_store']);
    $routes->get('(:num)/edit',            'VsflowController::edit/$1',   ['as' => 'vsflow_edit']);
    $routes->post('(:num)/edit',           'VsflowController::update/$1', ['as' => 'vsflow_update']);
    $routes->post('(:num)/delete',         'VsflowController::destroy/$1',['as' => 'vsflow_delete']);
    $routes->post('(:num)/publish',        'VsflowController::publish/$1',['as' => 'vsflow_publish']);
    $routes->post('(:num)/unpublish',      'VsflowController::unpublish/$1',['as' => 'vsflow_unpublish']);
    $routes->get('intro-sources/kling',    'VsflowController::introSourcesKling', ['as' => 'vsflow_kling_library']);
    $routes->get('resync-intros',          'VsflowController::resyncIntroVideos');
    $routes->post('upload-intro',          'VsflowController::uploadIntro', ['as' => 'vsflow_upload_intro']);
    $routes->get('analytics',              'VsflowController::analyticsOverview', ['as' => 'vsflow_analytics_overview']);
    $routes->get('(:num)/analytics',       'VsflowController::analytics/$1', ['as' => 'vsflow_analytics']);
    $routes->post('folders',               'VsflowController::folderCreate', ['as' => 'vsflow_folder_create']);
    $routes->post('folders/(:num)/rename', 'VsflowController::folderRename/$1', ['as' => 'vsflow_folder_rename']);
    $routes->post('folders/(:num)/delete', 'VsflowController::folderDelete/$1', ['as' => 'vsflow_folder_delete']);
    $routes->post('bulk/move',             'VsflowController::bulkMove',    ['as' => 'vsflow_bulk_move']);
    $routes->post('bulk/archive',          'VsflowController::bulkArchive', ['as' => 'vsflow_bulk_archive']);
    $routes->post('bulk/restore',          'VsflowController::bulkRestore', ['as' => 'vsflow_bulk_restore']);
    $routes->post('bulk/delete',           'VsflowController::bulkDelete',  ['as' => 'vsflow_bulk_delete']);
});

// Public POST — invoked by the live widget after each agent turn to fetch
// 3 contextual reply chips. No auth filter: slug + funnel-published check
// inside the controller is the rate limiter.
$routes->post('vsflow/suggest-replies', 'VsflowController::suggestReplies', ['as' => 'vsflow_suggest_replies', 'filter' => 'openaiThrottle:public']);

// Public lead capture from the funnel widget (prefilled URL params or submitted
// lead form). No auth filter: slug + funnel-published check is the gate.
$routes->post('vsflow/(:segment)/lead', 'VsflowController::captureLead/$1', ['as' => 'vsflow_capture_lead']);

// Public analytics beacon from the widget. No auth: published-funnel check gates it.
$routes->post('vsflow/(:segment)/event', 'VsflowController::trackEvent/$1', ['as' => 'vsflow_track_event']);

$routes->get('vsflow/(:segment)', 'VsflowController::publicShow/$1', ['as' => 'vsflow_public_show']);

// Promo Video Generator — alpha, gated to allow-listed users via promoAccess.
$routes->group('promo', ['filter' => ['authGuard', 'subAccountAccess', 'promoAccess']], function ($routes) {
    $routes->get('',                    'PromoVideoController::index',             ['as' => 'promo_index']);
    $routes->get('new',                 'PromoVideoController::create',            ['as' => 'promo_new']);
    $routes->post('new',                'PromoVideoController::store',             ['as' => 'promo_store']);
    $routes->post('generate-storyboard','PromoVideoController::generateStoryboard',['as' => 'promo_generate']);
    $routes->post('transcribe',         'PromoVideoController::transcribe',        ['as' => 'promo_transcribe']);
    $routes->get('audios',              'PromoVideoController::audios',            ['as' => 'promo_audios']);
    $routes->post('audios/use',         'PromoVideoController::audioUse',          ['as' => 'promo_audio_use']);
    $routes->post('audios/(:num)/delete','PromoVideoController::audioDelete/$1',   ['as' => 'promo_audio_delete']);
    $routes->post('assets/upload',      'PromoVideoController::assetUpload',       ['as' => 'promo_asset_upload']);
    $routes->get('avatar-images',       'PromoVideoController::avatarImages',      ['as' => 'promo_avatar_images']);
    $routes->get('(:num)/edit',         'PromoVideoController::edit/$1',           ['as' => 'promo_edit']);
    $routes->post('(:num)/edit',        'PromoVideoController::update/$1',         ['as' => 'promo_update']);
    $routes->post('(:num)/render',      'PromoVideoController::render/$1',         ['as' => 'promo_render']);
    $routes->get('(:num)/render-status','PromoVideoController::renderStatus/$1',   ['as' => 'promo_render_status']);
    $routes->post('(:num)/delete',      'PromoVideoController::destroy/$1',        ['as' => 'promo_delete']);
});

// AskSquirrel Studio — browser video editor. Alpha, gated via the same promoAccess
// allow-list. `media` must be declared before the (:num) routes.
$routes->group('studio', ['filter' => ['authGuard', 'subAccountAccess', 'promoAccess']], function ($routes) {
    $routes->get('',              'StudioController::index',       ['as' => 'studio_index']);
    $routes->get('new',           'StudioController::create',      ['as' => 'studio_new']);
    $routes->get('media',         'StudioController::media',       ['as' => 'studio_media']);
    $routes->get('media-proxy',   'StudioController::proxy',       ['as' => 'studio_proxy']);
    $routes->get('(:num)/edit',   'StudioController::edit/$1',     ['as' => 'studio_edit']);
    $routes->post('(:num)/save',  'StudioController::save/$1',     ['as' => 'studio_save']);
    $routes->post('(:num)/upload','StudioController::upload/$1',   ['as' => 'studio_upload']);
    $routes->post('(:num)/transcribe','StudioController::transcribe/$1', ['as' => 'studio_transcribe']);
    $routes->post('(:num)/render',    'StudioController::render/$1',        ['as' => 'studio_render']);
    $routes->get('(:num)/render-status','StudioController::renderStatus/$1',['as' => 'studio_render_status']);
    $routes->post('(:num)/delete','StudioController::destroy/$1',  ['as' => 'studio_delete']);
});

// Webhook from fal — no auth filter; Ed25519 signature verified in-controller.
$routes->post('kling/webhook', 'KlingController::webhook');

$routes->get('avatars/my_replicas',     'ReplicaController::my_replicas',     ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->get('avatars/create_replicas', 'ReplicaController::create_replicas', ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->post('avatars/getUploadUrl',     'ReplicaController::getUploadUrl',    ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->post('avatars/createReplicaAPI', 'ReplicaController::createReplicaAPI', ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->post('avatars/createReplicaFromImageAPI', 'ReplicaController::createReplicaFromImageAPI', ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->get('avatars/replicaStatus/(:num)',  'ReplicaController::replicaStatus/$1',  ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->get('avatars/myReplicasApi',         'ReplicaController::myReplicasApi',     ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);
$routes->post('avatars/deleteReplica/(:num)', 'ReplicaController::deleteReplica/$1',  ['filter' => ['authGuard', 'planFeature:video_avatar_clone']]);

// Tavus replica training webhook (no auth — Tavus posts here)
$routes->post('tavus/replica-webhook', 'TavusController::replicaWebhook');



// In-app notification bell — fed by App\Services\NotificationDispatcher.
// All endpoints require auth; the controller also validates session userID
// defensively in case the filter chain ever changes upstream.
$routes->group('api/notifications', ['filter' => 'authGuard'], function ($routes) {
    $routes->get ('unread_count',          'Api\NotificationApiController::unreadCount');
    $routes->get ('recent',                'Api\NotificationApiController::recent');
    $routes->post('mark_all_read',         'Api\NotificationApiController::markAllRead');
    $routes->post('dismiss_all',           'Api\NotificationApiController::dismissAll');
    $routes->post('(:num)/read',           'Api\NotificationApiController::markRead/$1');
    $routes->post('(:num)/dismiss',        'Api\NotificationApiController::dismiss/$1');
});

// User-facing notification preferences page (per-event opt-out).
$routes->get ('settings/notifications',         'SettingsController::notifications',       ['filter' => 'authGuard']);
$routes->post('settings/notifications/toggle',  'SettingsController::toggleNotification',  ['filter' => 'authGuard']);

// AskSquirrel AI Builder — Lovable-shape prompt-to-app, hosted in AskSquirrel,
// powered by e2b sandboxes + Claude. Workspace-scoped via subAccountAccess
// (same pattern as outbound campaigns). The builderGate filter hides the
// surface entirely (404s) for anyone not in env builder.allowedUserIds
// while we're pre-launch; flip env builder.enabled=1 to open it up.
// Streaming + sandbox I/O lives in the Node side-service (server/builder/);
// PHP owns auth, persistence, publishing, billing.
$routes->get ('builder',                       'BuilderController::index',         ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->get ('builder/new',                   'BuilderController::newSession',    ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->post('builder/sessions',              'BuilderController::createSession', ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->get ('builder/(:num)/edit',           'BuilderController::edit/$1',       ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->get ('builder/(:num)/messages',       'BuilderController::messages/$1',   ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->post('builder/(:num)/resume',         'BuilderController::resume/$1',     ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->post('builder/(:num)/pause',          'BuilderController::pause/$1',      ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->post('builder/(:num)/publish',        'BuilderController::publish/$1',    ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->post('builder/(:num)/unpublish',      'BuilderController::unpublish/$1',  ['filter' => ['subAccountAccess', 'builderGate']]);
$routes->delete('builder/(:num)',              'BuilderController::deleteSession/$1', ['filter' => ['subAccountAccess', 'builderGate']]);

// Internal Builder endpoints — called by the Node side-service. Auth via
// X-AskSquirrel-Builder-Secret header verified in-controller (constant-time
// compare). No subAccountAccess or builderGate filter — the gate is for
// hiding from end users; the Node service is server-side and always has
// the shared secret.
$routes->post('builder/internal/usage',        'BuilderController::internalUsage');
$routes->post('builder/internal/message',      'BuilderController::internalMessage');





// admin route
$routes->get('/admin/login',                 'AdminController::login');
$routes->post('/admin/login',                'AdminController::login', ['filter' => 'csrf']);
$routes->get('/admin/logout',                'AdminController::logout');
$routes->get('/admin/dashboard',             'AdminController::dashboard',        ['filter' => 'adminAuth']);
$routes->get ('/admin/sprint',               'SprintAdminController::index',     ['filter' => 'adminAuth']);
$routes->post('/admin/sprint/award',         'SprintAdminController::award',     ['filter' => 'adminAuth']);
$routes->get('/admin/revenue-report',        'AdminRevenueReportController::index',  ['filter' => 'adminAuth']);
$routes->get('/admin/scout-usage',           'AdminScoutUsageController::index',     ['filter' => 'adminAuth']);
$routes->get ('/admin/lift-invites',              'AdminLiftInvitesController::index',     ['filter' => 'adminAuth']);
$routes->post('/admin/lift-invites/create',       'AdminLiftInvitesController::create',    ['filter' => 'adminAuth']);
$routes->post('/admin/lift-invites/(:num)/revoke','AdminLiftInvitesController::revoke/$1', ['filter' => 'adminAuth']);
$routes->get ('/admin/platform-balances',         'AdminPlatformBalancesController::index',      ['filter' => 'adminAuth']);
$routes->post('/admin/platform-balances/refresh', 'AdminPlatformBalancesController::refresh',    ['filter' => 'adminAuth']);
$routes->post('/admin/platform-balances/save',    'AdminPlatformBalancesController::saveManual', ['filter' => 'adminAuth']);
$routes->get('/admin/topaffiliate',          'AdminOverviewController::index',       ['filter' => 'adminAuth']);
$routes->get('/admin/refresh-cartesia-voices',  'CartesiaCatalogController::refresh',  ['filter' => 'adminAuth']);
$routes->get('/admin/download-cartesia-voices', 'CartesiaCatalogController::download', ['filter' => 'adminAuth']);
$routes->get('/admin/audit',                 'AdminAuditController::index',       ['filter' => 'adminAuth']);
$routes->get('/admin/audit/replay/(:num)',   'AdminAuditController::replay/$1',   ['filter' => 'adminAuth']);
$routes->get('/admin/audit/row/(:num)',      'AdminAuditController::row/$1',      ['filter' => 'adminAuth']);

// Persistent admin alerts inbox (sg_admin_alerts). Acknowledging silences
// the resend cron until the same condition recurs.
$routes->get ('/admin/alerts',                          'AdminAlertsController::index',                ['filter' => 'adminAuth']);
$routes->post('/admin/alerts/(:num)/acknowledge',       'AdminAlertsController::acknowledge/$1',       ['filter' => 'adminAuth']);
$routes->post('/admin/alerts/acknowledge-all',          'AdminAlertsController::acknowledgeAll',       ['filter' => 'adminAuth']);
$routes->get ('/admin/alerts/(:num)',                   'AdminAlertsController::detail/$1',            ['filter' => 'adminAuth']);

// System email templates — list all touchpoints + edit subject/body for the
// view-rendered ones. Webhook-only entries are read-only with a deep-link to
// their GHL workflow (body is composed in LeadConnector, not here).
$routes->get ('/admin/emails',                       'EmailTemplatesController::index',          ['filter' => 'adminAuth']);
$routes->get ('/admin/email-log',                    'AdminEmailLogController::index',           ['filter' => 'adminAuth']);
$routes->get ('/admin/emails/(:num)/edit',           'EmailTemplatesController::edit/$1',        ['filter' => 'adminAuth']);
$routes->post('/admin/emails/(:num)/save',           'EmailTemplatesController::save/$1',        ['filter' => 'adminAuth']);
$routes->post('/admin/emails/(:num)/restore',        'EmailTemplatesController::restore/$1',     ['filter' => 'adminAuth']);
$routes->get ('/admin/emails/(:num)/preview',        'EmailTemplatesController::preview/$1',     ['filter' => 'adminAuth']);

// AI emailer — generated personalized nudges. Kill-switch + dry-run gated;
// nothing sends until the master switch flips in the admin UI.
$routes->get ('/admin/ai-emails',                       'AiEmailsController::index',         ['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/settings',              'AiEmailsController::saveSettings',  ['filter' => 'adminAuth']);
$routes->get ('/admin/ai-emails/log',                   'AiEmailsController::log',           ['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/preview',               'AiEmailsController::preview',       ['filter' => 'adminAuth']);
$routes->get ('/admin/ai-emails/(:num)',                'AiEmailsController::row/$1',        ['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/(:num)/approve-send',   'AiEmailsController::approveSend/$1',['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/(:num)/skip',           'AiEmailsController::skip/$1',       ['filter' => 'adminAuth']);
// Manual "Run now" — same orchestrator the cron spark commands use.
$routes->post('/admin/ai-emails/run/scan',              'AiEmailsController::runScan',       ['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/run/generate',          'AiEmailsController::runGenerate',   ['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/run/send',              'AiEmailsController::runSend',       ['filter' => 'adminAuth']);
$routes->post('/admin/ai-emails/rotate-secret',         'AiEmailsController::rotateSecret',  ['filter' => 'adminAuth']);
$routes->get ('/admin/ai-emails/candidates',            'AiEmailsController::candidates',    ['filter' => 'adminAuth']);

// Ad-hoc email blast composer — admin types a prompt, AI drafts, blast to a
// cohort via the LeadConnector webhook (event key: admin_email_blast).
$routes->get ('/admin/email-composer',                  'AdminEmailComposerController::index',       ['filter' => 'adminAuth']);
$routes->post('/admin/email-composer/generate',         'AdminEmailComposerController::generate',    ['filter' => 'adminAuth']);
$routes->post('/admin/email-composer/recipients',       'AdminEmailComposerController::recipients',  ['filter' => 'adminAuth']);
$routes->post('/admin/email-composer/preview',          'AdminEmailComposerController::previewShell',['filter' => 'adminAuth']);
$routes->post('/admin/email-composer/send',             'AdminEmailComposerController::send',        ['filter' => 'adminAuth']);
$routes->get ('/admin/ai-emails/candidates/(:segment)', 'AiEmailsController::candidates/$1', ['filter' => 'adminAuth']);

// Public token-gated cron-ping endpoints. The secret in the query string IS
// the auth — no filter. Use these with cron-job.org / Cloudflare Workers /
// any external scheduler when you don't have shell cron access.
$routes->match(['get','post'], '/webhook/ai-emailer/scan',     'AiEmailerWebhookController::scan');
$routes->match(['get','post'], '/webhook/ai-emailer/generate', 'AiEmailerWebhookController::generate', ['filter' => 'openaiThrottle:bulk']);
$routes->match(['get','post'], '/webhook/ai-emailer/send',     'AiEmailerWebhookController::send');
$routes->get('/admin/all-users',             'AdminController::users',            ['filter' => 'adminAuth']);
$routes->get('/admin/child-users',           'AdminController::childUsers',        ['filter' => 'adminAuth']);
$routes->match(['get', 'post'], '/admin/new_users_list',        'AdminController::new_users_list',       ['filter' => 'adminAuth']);
$routes->get('/admin/phone-numbers',         'AdminController::phone_numbers',    ['filter' => 'adminAuth']);
$routes->get('/admin/voice-providers',       'AdminVoiceProviderController::index', ['filter' => 'adminAuth']);
$routes->post('/admin/voice-providers/default', 'AdminVoiceProviderController::saveDefault', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/stage', 'AdminVoiceProviderController::stage/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/prepare', 'AdminVoiceProviderController::prepare/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/apply', 'AdminVoiceProviderController::apply/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/publish', 'AdminVoiceProviderController::publish/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/inspect', 'AdminVoiceProviderController::inspect/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/cancel', 'AdminVoiceProviderController::cancel/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/recording', 'AdminVoiceProviderController::saveRecording/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/echo-guard', 'AdminVoiceProviderController::saveInboundEchoGuard/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/voice-providers/agents/(:num)/restore-version', 'AdminVoiceProviderController::restoreFishVersion/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->get('/admin/voice-providers/agents/(:num)/sessions', 'AdminVoiceProviderController::fishSessions/$1', ['filter' => 'adminAuth']);
$routes->get('/admin/whitelabel-health',     'WhitelabelHealthController::index', ['filter' => 'adminAuth']);
$routes->get('/admin/transactions',          'AdminController::adminTransactions',['filter' => 'adminAuth']);
$routes->get('/admin/all-users/(:num)',                   'AdminController::userDetail/$1',      ['filter' => 'adminAuth']);
$routes->post('/admin/all-users/(:num)/block',            'AdminController::blockUser/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/all-users/(:num)/adjust-credits',   'AdminController::adjustCredits/$1',   ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/users/(:num)/login-as',              'AdminController::loginAsUser/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/stop-impersonating',                 'AdminController::stopImpersonating', ['filter' => ['adminAuth', 'csrf']]);
$routes->get('/admin/tree',                               'AdminController::tree',               ['filter' => 'adminAuth']);

// MLM admin console
$routes->get ('/admin/mlm',                                'AdminMlmController::index',              ['filter' => 'adminAuth']);
$routes->get ('/admin/mlm/compressions',                   'AdminMlmController::compressions',       ['filter' => 'adminAuth']);
$routes->get ('/admin/mlm/watchlist',                      'AdminMlmController::watchlist',          ['filter' => 'adminAuth']);
$routes->get ('/admin/mlm/tree',                           'AdminMlmController::tree',               ['filter' => 'adminAuth']);
$routes->post('/admin/mlm/commission/(:num)/adjust',       'AdminMlmController::adjustCommission/$1', ['filter' => 'adminAuth']);

// SaaS Configurator — DB-backed plan catalog + per-plan feature toggles.
$routes->get ('/admin/mlm/revenue',                        'AdminMlmController::revenue',           ['filter' => 'adminAuth']);
$routes->get ('/admin/mlm/plans',                          'AdminPlanConfiguratorController::index',   ['filter' => 'adminAuth']);
$routes->post('/admin/mlm/plans',                          'AdminPlanConfiguratorController::create',  ['filter' => ['adminAuth', 'csrf']]);
$routes->get ('/admin/mlm/plans/(:num)',                   'AdminPlanConfiguratorController::edit/$1', ['filter' => 'adminAuth']);
$routes->post('/admin/mlm/plans/(:num)/update',            'AdminPlanConfiguratorController::update/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/mlm/plans/(:num)/features',          'AdminPlanConfiguratorController::saveFeatures/$1', ['filter' => ['adminAuth', 'csrf']]);
$routes->post('/admin/mlm/plans/(:num)/delete',            'AdminPlanConfiguratorController::delete/$1', ['filter' => ['adminAuth', 'csrf']]);

// Admin-initiated refunds. Preview returns JSON impact summary for the
// confirmation modal; execute calls Stripe Refund + writes informational
// sg_credits_logs rows for every recipient whose commission is reversed.
$routes->get ('/admin/refund/preview/(:num)',              'AdminRefundController::preview/$1', ['filter' => 'adminAuth']);
$routes->post('/admin/refund/execute/(:num)',              'AdminRefundController::execute/$1', ['filter' => 'adminAuth']);

// Admin manual activation — replays a synthetic activation event through
// MlmWebhookHandler so matrix placement + commissions run as if Stripe paid.
$routes->get ('/admin/manual-activate',                    'AdminManualActivateController::form',        ['filter' => 'adminAuth']);
$routes->get ('/admin/manual-activate/search-users',       'AdminManualActivateController::searchUsers', ['filter' => 'adminAuth']);
$routes->post('/admin/manual-activate',                    'AdminManualActivateController::submit',      ['filter' => ['adminAuth', 'csrf']]);

// Step-up password challenge endpoint. Returns a single-use token bound to
// an action string (refund:42, pause:user:123, cancel:user:123, …). The
// destructive endpoint validates+consumes the token before executing.
$routes->post('/admin/stepup/challenge',                   'AdminStepUpController::challenge',           ['filter' => 'adminAuth']);

// Pause / resume / cancel subscriptions. Each requires a fresh step-up token.
$routes->post('/admin/subscription/(:num)/pause',          'AdminSubscriptionController::pause/$1',      ['filter' => 'adminAuth']);
$routes->post('/admin/subscription/(:num)/resume',         'AdminSubscriptionController::resume/$1',     ['filter' => 'adminAuth']);
$routes->post('/admin/subscription/(:num)/cancel',         'AdminSubscriptionController::cancel/$1',     ['filter' => 'adminAuth']);

// Admin MLM payouts dashboard. Pending + paid commission rows, grouped by
// recipient. Joins sg_mlm_user_state (Stripe Connect readiness) and the
// latest sg_bank_collection_submissions row (Mercury fallback) per user.
$routes->get('/admin/payouts',                         'PayoutsController::index',              ['filter' => 'adminAuth']);
$routes->get('/admin/payouts/export.csv',              'PayoutsController::exportPendingCsv',   ['filter' => 'adminAuth']);
$routes->get('/admin/payouts/user/(:num)',             'PayoutsController::userDetail/$1',      ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/run-batch',              'PayoutsController::runBatchNow',        ['filter' => 'adminAuth']);
$routes->get ('/admin/payouts/wise',                   'PayoutsController::wisePending',        ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/wise/approve',           'PayoutsController::wiseApprove',        ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/wise/pay-one/(:num)',    'PayoutsController::wisePayUserNow/$1',  ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/pay-one/(:num)',         'PayoutsController::payOneNow/$1',       ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/release-holds',          'PayoutsController::releaseHoldsNow',    ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/sync-connect-state',     'PayoutsController::syncConnectStateNow',  ['filter' => 'adminAuth']);
$routes->get ('/admin/payouts/sync-connect-state',     'PayoutsController::syncConnectStateCron', ['filter' => 'cronAuth']);
$routes->post('/admin/payouts/pay-all-due-btc',                'PayoutsController::payAllDueBtcNow',            ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/send-btc-wallet-reminders',      'PayoutsController::sendBtcWalletReminders',     ['filter' => 'adminAuth']);
$routes->post('/admin/payouts/send-stripe-connect-reminders',  'PayoutsController::sendStripeConnectReminders', ['filter' => 'adminAuth']);

// Bank-collection admin surface. Admins issue magic-link bank-detail collection
// requests to users blocked on Stripe Connect, review submissions (decrypted),
// download tax PDFs, and push recipients into Mercury. Whole area sits behind
// adminAuth + a 10-minute step-up password gate (BankCollectStepUpFilter).
// The unlock endpoints themselves are NOT behind the step-up filter — they ARE
// the step-up. Admin sees /admin/bank-collect-unlock when the gate fires.
$routes->get ('/admin/bank-collect-unlock',                       'BankCollectionController::unlockForm',   ['filter' => 'adminAuth']);
$routes->post('/admin/bank-collect-unlock',                       'BankCollectionController::unlockVerify', ['filter' => 'adminAuth']);
$routes->get ('/admin/bank-collect',                              'BankCollectionController::adminIndex',           ['filter' => ['adminAuth', 'bankCollectStepUp']]);
$routes->match(['get','post'], '/admin/bank-collect/issue',       'BankCollectionController::adminIssue',           ['filter' => ['adminAuth', 'bankCollectStepUp']]);
$routes->get ('/admin/bank-collect/view/(:num)',                  'BankCollectionController::adminView/$1',         ['filter' => ['adminAuth', 'bankCollectStepUp']]);
$routes->post('/admin/bank-collect/mark-processed/(:num)',        'BankCollectionController::adminMarkProcessed/$1',['filter' => ['adminAuth', 'bankCollectStepUp']]);
$routes->get ('/admin/bank-collect/tax-form/(:num)',              'BankCollectionController::adminDownloadTaxForm/$1',['filter' => ['adminAuth', 'bankCollectStepUp']]);
$routes->post('/admin/bank-collect/push-to-mercury/(:num)',       'BankCollectionController::adminPushToMercury/$1',  ['filter' => ['adminAuth', 'bankCollectStepUp']]);

// Public-facing bank-collection endpoints (token-gated in the controller —
// the token is the magic link the admin emailed to the user). No auth filter.
$routes->get ('/bank-collect/(:segment)',              'BankCollectionController::form/$1');
$routes->post('/bank-collect/(:segment)/submit',       'BankCollectionController::submit/$1');
$routes->post('/bank-collect/(:segment)/validate-tin', 'BankCollectionController::validateTinEndpoint/$1');

// ---------------------------------------------------------------------------
// DoMyWork — AI task automation module (/domywork)
// Hidden URL — not linked in sidebar/nav. Auth-gated via authGuard + subAccountAccess.
// ---------------------------------------------------------------------------
$dw_filters = ['domyworkLogin', 'subAccountAccess'];

$routes->get ('domywork',                                        'Domywork\DomyworkController::index',                        ['filter' => $dw_filters]);

// Chat
$routes->get ('domywork/chat',                                   'Domywork\DomyworkChatController::index',                    ['filter' => $dw_filters]);
$routes->post('domywork/chat/send',                              'Domywork\DomyworkChatController::send',                     ['filter' => $dw_filters]);
$routes->get ('domywork/chat/history/(:num)',                    'Domywork\DomyworkChatController::history/$1',               ['filter' => $dw_filters]);
$routes->post('domywork/chat/delete/(:num)',                     'Domywork\DomyworkChatController::delete/$1',                ['filter' => $dw_filters]);
$routes->get ('domywork/chat/widget-thread',                     'Domywork\DomyworkChatController::widgetThread',              ['filter' => $dw_filters]);
$routes->post('domywork/chat/upload-file',                       'Domywork\DomyworkChatController::uploadFile',                ['filter' => $dw_filters]);
$routes->get ('domywork/chat/voice-preview/(:segment)',          'Domywork\DomyworkChatController::voicePreview/$1',           ['filter' => $dw_filters]);

// Projects
$routes->get ('domywork/projects',                               'Domywork\DomyworkProjectController::index',                 ['filter' => $dw_filters]);
$routes->get ('domywork/projects/new',                           'Domywork\DomyworkProjectController::create',                ['filter' => $dw_filters]);
$routes->post('domywork/projects/store',                         'Domywork\DomyworkProjectController::store',                 ['filter' => $dw_filters]);
$routes->get ('domywork/projects/(:num)',                        'Domywork\DomyworkProjectController::dashboard/$1',          ['filter' => $dw_filters]);
$routes->post('domywork/projects/(:num)/update',                 'Domywork\DomyworkProjectController::update/$1',             ['filter' => $dw_filters]);
$routes->post('domywork/projects/(:num)/upload',                 'Domywork\DomyworkProjectController::uploadFile/$1',         ['filter' => $dw_filters]);
$routes->post('domywork/projects/(:num)/delete-file/(:num)',     'Domywork\DomyworkProjectController::deleteFile/$1/$2',      ['filter' => $dw_filters]);
$routes->post('domywork/projects/(:num)/new-chat',               'Domywork\DomyworkProjectController::newChat/$1',            ['filter' => $dw_filters]);
$routes->get ('domywork/projects/(:num)/chat/(:num)',            'Domywork\DomyworkProjectController::chat/$1/$2',            ['filter' => $dw_filters]);
$routes->post('domywork/projects/(:num)/delete',                 'Domywork\DomyworkProjectController::delete/$1',             ['filter' => $dw_filters]);

// Autopilot
$routes->get ('domywork/autopilot',                              'Domywork\DomyworkAutopilotController::index',               ['filter' => $dw_filters]);
$routes->get ('domywork/autopilot/create',                       'Domywork\DomyworkAutopilotController::create',              ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/store',                        'Domywork\DomyworkAutopilotController::store',               ['filter' => $dw_filters]);
$routes->get ('domywork/autopilot/edit/(:num)',                  'Domywork\DomyworkAutopilotController::edit/$1',             ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/update/(:num)',                'Domywork\DomyworkAutopilotController::update/$1',           ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/delete/(:num)',                'Domywork\DomyworkAutopilotController::delete/$1',           ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/pause/(:num)',                 'Domywork\DomyworkAutopilotController::pause/$1',            ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/resume/(:num)',                'Domywork\DomyworkAutopilotController::resume/$1',           ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/activate/(:num)',              'Domywork\DomyworkAutopilotController::activate/$1',         ['filter' => $dw_filters]);
$routes->post('domywork/autopilot/run-now/(:num)',               'Domywork\DomyworkAutopilotController::runNow/$1',           ['filter' => $dw_filters]);
$routes->get ('domywork/autopilot/run-status/(:num)',            'Domywork\DomyworkAutopilotController::runStatus/$1',        ['filter' => $dw_filters]);
$routes->get ('domywork/autopilot/integrations-status',          'Domywork\DomyworkAutopilotController::integrationsStatus',  ['filter' => $dw_filters]);
$routes->get ('domywork/autopilot/runs/(:num)',                  'Domywork\DomyworkAutopilotController::runs/$1',             ['filter' => $dw_filters]);
// Webhook trigger — no auth filter, token-gated in controller
$routes->post('domywork/autopilot/webhook/(:segment)',           'Domywork\DomyworkAutopilotWebhookController::handle/$1');

// Playbooks
$routes->get ('domywork/playbooks',                              'Domywork\DomyworkPlaybookController::index',                ['filter' => $dw_filters]);
$routes->get ('domywork/playbooks/new',                          'Domywork\DomyworkPlaybookController::create',               ['filter' => $dw_filters]);
$routes->post('domywork/playbooks/store',                        'Domywork\DomyworkPlaybookController::store',                ['filter' => $dw_filters]);
$routes->get ('domywork/playbooks/edit/(:num)',                  'Domywork\DomyworkPlaybookController::edit/$1',              ['filter' => $dw_filters]);
$routes->post('domywork/playbooks/update/(:num)',                'Domywork\DomyworkPlaybookController::update/$1',            ['filter' => $dw_filters]);
$routes->post('domywork/playbooks/delete/(:num)',                'Domywork\DomyworkPlaybookController::delete/$1',            ['filter' => $dw_filters]);
$routes->post('domywork/playbooks/run-block/(:num)',             'Domywork\DomyworkPlaybookController::runBlock/$1',          ['filter' => $dw_filters]);
$routes->post('domywork/playbooks/run-all/(:num)',               'Domywork\DomyworkPlaybookController::runAll/$1',            ['filter' => $dw_filters]);
$routes->get ('domywork/playbooks/history/(:num)',               'Domywork\DomyworkPlaybookController::history/$1',           ['filter' => $dw_filters]);

// ---------------------------------------------------------------------------
// CRM — Calendar, Email Campaigns, Sequences, Automations
// ---------------------------------------------------------------------------
$crm_filters      = ['authGuard', 'subAccountAccess'];
$crm_cal_filters  = ['authGuard', 'subAccountAccess', 'planFeature:calendars'];
$crm_email_filters = ['authGuard', 'subAccountAccess', 'planFeature:ai_emailer'];
$crm_auto_filters = ['authGuard', 'subAccountAccess', 'planFeature:automations'];

$routes->get ('crm',                              'Crm\CrmDashboardController::index',            ['filter' => $crm_filters]);
// Inbox (CRM-skinned Conversations + Contacts — originals at /conversations and /manage_contact are untouched)
$routes->get ('crm/conversations',                'Crm\CrmInboxController::conversations',        ['filter' => $crm_filters]);
// Contacts list + profile are framed by the CRM sidebar (same shell as the
// conversations pages); the wrappers embed the standard list/profile views so
// all their actions + selection are preserved.
$routes->get ('crm/contacts',                     'Crm\CrmInboxController::contacts',             ['filter' => $crm_filters]);
// Outbound call campaigns, framed by the CRM sidebar (embeds the outbound sub-app).
// Plan gate mirrors the embedded /outboundcampaigns sub-app so the frame can't be
// reached without the outbound_campaigns entitlement (nav already hides it).
$routes->get ('crm/outbound',                     'Crm\CrmInboxController::outbound',             ['filter' => ['authGuard', 'subAccountAccess', 'planFeature:outbound_campaigns']]);
$routes->get ('crm/conversations/(:num)',         'Crm\CrmInboxController::conversation/$1',       ['filter' => $crm_filters]);
$routes->get ('crm/contacts/(:num)',              'Crm\CrmInboxController::contactProfile/$1',     ['filter' => $crm_filters]);
// Calendar
$routes->get ('crm/calendar',                     'Crm\CrmCalendarController::index',             ['filter' => $crm_cal_filters]);
$routes->get ('crm/appointments',                 'Crm\CrmCalendarController::appointments',      ['filter' => $crm_cal_filters]);
$routes->get ('crm/appointments/events',          'Crm\CrmCalendarController::appointmentsFeed',  ['filter' => $crm_cal_filters]);
$routes->post('crm/blocked-time/store',           'Crm\CrmCalendarController::storeBlock',        ['filter' => $crm_cal_filters]);
$routes->post('crm/blocked-time/(:num)/delete',   'Crm\CrmCalendarController::deleteBlock/$1',    ['filter' => $crm_cal_filters]);
$routes->get ('crm/calendar/new',                 'Crm\CrmCalendarController::create',            ['filter' => $crm_cal_filters]);
$routes->post('crm/calendar/store',               'Crm\CrmCalendarController::store',             ['filter' => $crm_cal_filters]);
$routes->get ('crm/calendar/(:num)',              'Crm\CrmCalendarController::view/$1',           ['filter' => $crm_cal_filters]);
$routes->get ('crm/calendar/(:num)/edit',         'Crm\CrmCalendarController::edit/$1',           ['filter' => $crm_cal_filters]);
$routes->post('crm/calendar/(:num)/update',       'Crm\CrmCalendarController::update/$1',         ['filter' => $crm_cal_filters]);
$routes->post('crm/calendar/(:num)/delete',       'Crm\CrmCalendarController::delete/$1',         ['filter' => $crm_cal_filters]);
$routes->get ('crm/calendar/(:num)/slots',        'Crm\CrmCalendarController::slots/$1',          ['filter' => $crm_cal_filters]);
$routes->get ('crm/calendar/(:num)/events',       'Crm\CrmCalendarController::eventsFeed/$1',     ['filter' => $crm_cal_filters]);
$routes->post('crm/calendar/book',                'Crm\CrmCalendarController::book',              ['filter' => $crm_cal_filters]);
$routes->get ('crm/calendar/appointment/(:num)',        'Crm\CrmCalendarController::apptDetail/$1', ['filter' => $crm_cal_filters]);
$routes->post('crm/calendar/appointment/(:num)/cancel', 'Crm\CrmCalendarController::cancel/$1',  ['filter' => $crm_cal_filters]);
$routes->post('crm/calendar/appointment/(:num)/reschedule', 'Crm\CrmCalendarController::reschedule/$1', ['filter' => $crm_cal_filters]);
// Email campaigns
$routes->get ('crm/email',                        'Crm\CrmEmailCampaignController::index',        ['filter' => $crm_email_filters]);
$routes->get ('crm/email/compose',                'Crm\CrmEmailCampaignController::create',       ['filter' => $crm_email_filters]);
$routes->post('crm/email/store',                  'Crm\CrmEmailCampaignController::store',        ['filter' => $crm_email_filters]);
$routes->post('crm/email/test',                   'Crm\CrmEmailCampaignController::sendTest',     ['filter' => $crm_email_filters]);
$routes->post('crm/email/ai-generate',            'Crm\CrmEmailCampaignController::aiGenerate',   ['filter' => $crm_email_filters]);
$routes->get ('crm/email/recipient-count',        'Crm\CrmEmailCampaignController::recipientCount', ['filter' => $crm_email_filters]);

// Email footer settings (auto-append unsubscribe + postal address; gated 145310 in-controller)
$routes->get ('settings/email-footer',      'EmailSettingsController::footer',     ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->post('settings/email-footer/save', 'EmailSettingsController::saveFooter', ['filter' => ['authGuard', 'subAccountAccess']]);
$routes->get ('crm/email/(:num)',                 'Crm\CrmEmailCampaignController::detail/$1',    ['filter' => $crm_email_filters]);
$routes->get ('crm/email/(:num)/send',            'Crm\CrmEmailCampaignController::confirmSend/$1', ['filter' => $crm_email_filters]);
$routes->post('crm/email/(:num)/send',            'Crm\CrmEmailCampaignController::send/$1',     ['filter' => $crm_email_filters]);
$routes->get ('crm/email/(:num)/confirm-send',    'Crm\CrmEmailCampaignController::confirmSend/$1', ['filter' => $crm_email_filters]);
$routes->post('crm/email/(:num)/cancel',          'Crm\CrmEmailCampaignController::cancel/$1',    ['filter' => $crm_email_filters]);
$routes->post('crm/email/(:num)/delete',          'Crm\CrmEmailCampaignController::delete/$1',    ['filter' => $crm_email_filters]);
// Email sequences
$routes->get ('crm/sequences',                       'Crm\CrmSequenceController::index',             ['filter' => $crm_email_filters]);
$routes->get ('crm/sequences/new',                   'Crm\CrmSequenceController::create',            ['filter' => $crm_email_filters]);
$routes->get ('crm/sequences/ai-builder',            'Crm\CrmSequenceController::aiBuilder',         ['filter' => $crm_email_filters]);
$routes->get ('crm/sequences/search-contacts',       'Crm\CrmSequenceController::searchContacts',    ['filter' => $crm_email_filters]);
$routes->post('crm/sequences/ai-generate',           'Crm\CrmSequenceController::aiGenerate',        ['filter' => $crm_email_filters]);
$routes->post('crm/sequences/store',                 'Crm\CrmSequenceController::store',             ['filter' => $crm_email_filters]);
$routes->post('crm/sequences/store-ai',              'Crm\CrmSequenceController::storeAiGenerated',  ['filter' => $crm_email_filters]);
$routes->get ('crm/sequences/(:num)',                'Crm\CrmSequenceController::detail/$1',         ['filter' => $crm_email_filters]);
$routes->post('crm/sequences/(:num)/enroll',         'Crm\CrmSequenceController::enroll/$1',         ['filter' => $crm_email_filters]);
$routes->post('crm/sequences/(:num)/toggle',         'Crm\CrmSequenceController::toggle/$1',         ['filter' => $crm_email_filters]);
// Automations — graph builder (branch-capable). Legacy linear routes kept below.
$routes->get ('automations',                      'AutomationBuilderController::index',           ['filter' => $crm_auto_filters]);
$routes->get ('automations/new',                  'AutomationBuilderController::create',          ['filter' => $crm_auto_filters]);
$routes->post('automations/save',                 'AutomationBuilderController::save',            ['filter' => $crm_auto_filters]);
$routes->get ('automations/csrf',                 'AutomationBuilderController::csrf',            ['filter' => $crm_auto_filters]);
$routes->get ('automations/voice-agents',         'AutomationBuilderController::voiceAgents',     ['filter' => $crm_auto_filters]);
$routes->get ('automations/contacts-search',      'AutomationBuilderController::contactsSearch',  ['filter' => $crm_auto_filters]);
$routes->post('automations/test-sms',             'AutomationBuilderController::testSms',         ['filter' => $crm_auto_filters]);
$routes->post('automations/test-call',            'AutomationBuilderController::testCall',        ['filter' => $crm_auto_filters]);
$routes->post('automations/test-email',           'AutomationBuilderController::testEmail',       ['filter' => $crm_auto_filters]);
$routes->get ('automations/(:num)/edit',          'AutomationBuilderController::edit/$1',         ['filter' => $crm_auto_filters]);
$routes->get ('automations/(:num)/graph',         'AutomationBuilderController::graphJson/$1',    ['filter' => $crm_auto_filters]);
$routes->post('automations/(:num)/enroll',        'AutomationBuilderController::enroll/$1',       ['filter' => $crm_auto_filters]);
$routes->post('automations/(:num)/toggle',        'AutomationBuilderController::toggle/$1',       ['filter' => $crm_auto_filters]);
$routes->post('automations/(:num)/delete',        'AutomationBuilderController::deleteAutomation/$1', ['filter' => $crm_auto_filters]);
$routes->get ('automations/(:num)/step-counts',   'AutomationBuilderController::stepCounts/$1',   ['filter' => $crm_auto_filters]);
$routes->get ('automations/(:num)/step-contacts', 'AutomationBuilderController::stepContacts/$1', ['filter' => $crm_auto_filters]);
$routes->post('automations/(:num)/step-action',   'AutomationBuilderController::stepAction/$1',   ['filter' => $crm_auto_filters]);
$routes->post('automations/(:num)/duplicate',     'AutomationBuilderController::duplicate/$1',    ['filter' => $crm_auto_filters]);
// Folders
$routes->post('automations/folders',              'AutomationBuilderController::folderCreate',    ['filter' => $crm_auto_filters]);
$routes->post('automations/folders/(:num)/rename','AutomationBuilderController::folderRename/$1',  ['filter' => $crm_auto_filters]);
$routes->post('automations/folders/(:num)/delete','AutomationBuilderController::folderDelete/$1',  ['filter' => $crm_auto_filters]);
// Bulk actions (move / archive / restore / permanent delete)
$routes->post('automations/bulk/move',            'AutomationBuilderController::bulkMove',         ['filter' => $crm_auto_filters]);
$routes->post('automations/bulk/archive',         'AutomationBuilderController::bulkArchive',      ['filter' => $crm_auto_filters]);
$routes->post('automations/bulk/restore',         'AutomationBuilderController::bulkRestore',      ['filter' => $crm_auto_filters]);
$routes->post('automations/bulk/delete',          'AutomationBuilderController::bulkDelete',       ['filter' => $crm_auto_filters]);
// Legacy linear automation (kept for existing records)
$routes->post('automations/store',                'AutomationController::store',                  ['filter' => $crm_auto_filters]);
$routes->get ('automations/(:num)',               'AutomationController::detail/$1',              ['filter' => $crm_auto_filters]);
// Public booking page — no auth (shareable link)
$routes->get ('book/(:num)/slots',                'Crm\CrmCalendarController::publicSlots/$1');
$routes->get ('book/(:segment)',                  'Crm\CrmCalendarController::bookingPage/$1');
$routes->post('book/(:segment)',                  'Crm\CrmCalendarController::bookPublic/$1');
// Inbound email webhook — no auth (SendGrid Inbound Parse)
$routes->post('webhook/email-inbound',            'Webhook::emailInbound');
// The Direct Line uses a shared platform billing and caller identity.
$routes->get ('direct-line',        'DirectLineController::index', ['filter' => 'adminAuth']);
$routes->post('direct-line/token',  'DirectLineController::token', ['filter' => ['adminAuth', 'csrf']]);
