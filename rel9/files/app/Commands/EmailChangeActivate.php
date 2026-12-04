<?php

namespace App\Commands;

use App\Services\Security\EmailChangeService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Promotes matured email changes to sg_users.email and clears abandoned ones.
 *
 *   php spark email:activate
 *
 * Must run at least hourly: the 48h delay is measured from the moment both
 * confirmations land, and nothing else writes sg_users.email for this flow.
 * On hosts without shell access use /_cron/email-change/activate?key=...
 */
class EmailChangeActivate extends BaseCommand
{
    protected $group       = 'Email';
    protected $name        = 'email:activate';
    protected $description = 'Activate scheduled email changes and expire abandoned requests';

    public function run(array $params): int
    {
        $started = microtime(true);

        try {
            $result = (new EmailChangeService())->activatePending();
        } catch (\Throwable $e) {
            CLI::error('email:activate failed: ' . $e->getMessage());
            log_message('error', 'email:activate failed: ' . $e->getMessage());

            // CLI::error() only writes to STDERR; without an integer return the
            // runner treats the sweep as successful and cron never notices.
            return EXIT_ERROR;
        }

        $fmt = static fn(array $ids): string => $ids === []
            ? 'none'
            : implode(', ', array_map(static fn($id) => '#' . $id, $ids));

        CLI::write('Activated : ' . $fmt($result['activated']), 'green');
        CLI::write('Cancelled : ' . $fmt($result['cancelled']), 'yellow');
        CLI::write('Expired   : ' . $fmt($result['expired']), 'yellow');
        if ($result['failed'] !== []) {
            CLI::write('Failed    : ' . $fmt($result['failed']), 'red');
        }

        CLI::write(sprintf('Done in %.2fs.', microtime(true) - $started), 'green');

        // A sweep where every due activation failed must not look successful to
        // cron just because the process exited cleanly.
        return $result['failed'] === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
