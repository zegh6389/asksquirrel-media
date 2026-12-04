<?php

namespace Config;

use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\FrameworkException;
use CodeIgniter\HotReloader\HotReloader;

/*
 * --------------------------------------------------------------------
 * Application Events
 * --------------------------------------------------------------------
 * Events allow you to tap into the execution of the program without
 * modifying or extending core files. This file provides a central
 * location to define your events, though they can always be added
 * at run-time, also, if needed.
 *
 * You create code that can execute by subscribing to events with
 * the 'on()' method. This accepts any form of callable, including
 * Closures, that will be executed when the event is triggered.
 *
 * Example:
 *      Events::on('create', [$myInstance, 'myMethod']);
 */

Events::on('pre_system', static function (): void {
    if (ENVIRONMENT !== 'testing') {
        if (ini_get('zlib.output_compression')) {
            throw FrameworkException::forEnabledZlibOutputCompression();
        }

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        ob_start(static fn ($buffer) => $buffer);
    }

    // Align MySQL session clock with the PHP default tz (America/New_York).
    // Without this, NOW() / CURRENT_TIMESTAMP / TIMESTAMP defaults run on the
    // server's tz (UTC on prod), and dates written by raw SQL drift 4–5h from
    // dates written by PHP's date()/Time::now(). Offset is computed from the
    // PHP tz so DST flips are handled automatically; named-zone form would
    // require mysql.time_zone tables to be loaded on prod, which they are not.
    try {
        $offset = (new \DateTime('now', new \DateTimeZone(date_default_timezone_get())))->format('P');
        \Config\Database::connect()->query("SET time_zone = '{$offset}'");
    } catch (\Throwable $e) {
        log_message('warning', 'MySQL session tz align failed: ' . $e->getMessage());
    }

    // Presentational view helpers that must be defined for EVERY request, no matter
    // which controller renders the page (CI4's helper() loader is unreliable on this
    // prod host — see branding_helper; a plain require_once is not). Each file has an
    // internal function_exists guard so this is idempotent.
    require_once APPPATH . 'Helpers/agent_helper.php';

    /*
     * --------------------------------------------------------------------
     * Debug Toolbar Listeners.
     * --------------------------------------------------------------------
     * If you delete, they will no longer be collected.
     */
    if (CI_DEBUG && ! is_cli()) {
        Events::on('DBQuery', 'CodeIgniter\Debug\Toolbar\Collectors\Database::collect');
        service('toolbar')->respond();
        // Hot Reload route - for framework use on the hot reloader.
        if (ENVIRONMENT === 'development') {
            service('routes')->get('__hot-reload', static function (): void {
                (new HotReloader())->run();
            });
        }
    }
});

// Scheduled email-change sweep for hosts without a crontab: runs after the
// response has been flushed, at most once per window (see the hook).
Events::on('post_system', static function (): void {
    if (is_cli() || ! class_exists(\App\Services\Security\EmailChangeSweepHook::class)) {
        return;
    }

    \App\Services\Security\EmailChangeSweepHook::run();
});
