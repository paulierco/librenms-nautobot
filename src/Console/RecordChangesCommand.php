<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\Services\IssueHistoryStore;
use LibreNMS\Plugins\Nautobot\Services\NautobotClient;
use LibreNMS\Plugins\Nautobot\Services\NautobotDataService;
use LibreNMS\Plugins\Nautobot\Services\StateTableHelper;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;

/**
 * Hourly scheduled command (`php artisan nautobot:record-changes`) that records
 * fleet reconciliation issues in `nautobot_issues` for the Fleet Overview
 * "Last 24 hours" card.
 */
final class RecordChangesCommand extends Command
{
    protected $signature = 'nautobot:record-changes
        {--dry-run : Preview issue changes without writing to the database}';

    protected $description = 'Record newly detected and no longer reported fleet issues for the Last 24 hours card';

    public function handle(NautobotClient $client, NautobotDataService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured.');

            return self::FAILURE;
        }

        StateTableHelper::resetCache();
        if (! IssueHistoryStore::tableExists()) {
            $this->error('Database table nautobot_issues does not exist. Run ./lnms migrate first.');

            return self::FAILURE;
        }

        $lock = SuppressionStateStore::acquireLock(IssueHistoryStore::LOCK_NAME);
        if ($lock === null) {
            if (SuppressionStateStore::lastLockErrorKind() === 'io') {
                $this->error(SuppressionStateStore::formatLockFailure(IssueHistoryStore::LOCK_NAME, 0));

                return self::FAILURE;
            }
            $this->warn('Another nautobot:record-changes process is already running. Skipping.');

            return self::SUCCESS;
        }

        try {
            $fleet = $service->fleetOverview(true);

            if (empty($fleet['connected']) || ! empty($fleet['error'])) {
                $err = trim((string) ($fleet['error'] ?? 'Nautobot is not connected.'));
                $this->error('Cannot record changes: '.$err);

                return self::FAILURE;
            }

            if (! empty($fleet['stale'])) {
                $reason = trim((string) ($fleet['stale_reason'] ?? ''));
                $this->error('Cannot record changes: Fleet overview returned stale cached data'.($reason !== '' ? ' ('.$reason.')' : '.'));

                return self::FAILURE;
            }

            if (IssueHistoryStore::isDevicesDatasetTruncated($fleet)) {
                $this->error('Cannot record changes: Nautobot Devices dataset is truncated (pagination cap reached).');

                return self::FAILURE;
            }

            $devCounts = IssueHistoryStore::fleetDeviceCounts($fleet);
            $openStored = IssueHistoryStore::countOpenIssues();
            if (($devCounts['nautobot'] === 0 || $devCounts['librenms'] === 0) && $openStored > 0) {
                $side = $devCounts['nautobot'] === 0 ? 'Nautobot' : 'LibreNMS';
                $this->error("Cannot record changes: {$side} returned zero devices while {$openStored} open issue(s) are stored.");

                return self::FAILURE;
            }

            $res = IssueHistoryStore::recordFromFleet($fleet, $dryRun);
            $prefix = $dryRun ? '[DRY-RUN] ' : '';

            if ($res['first_run']) {
                $this->info("{$prefix}Baseline recorded: {$res['baselined']} issue(s) stored as baseline (0 shown as new).");
            } else {
                $this->info(
                    "{$prefix}Recorded changes at {$res['checked_at']} UTC: "
                    ."new={$res['new']}, reopened={$res['reopened']}, still_open={$res['still_open']}, "
                    ."pending_gone={$res['pending_gone']}, no_longer_reported={$res['gone']}, pruned={$res['pruned']}."
                );
            }

            return self::SUCCESS;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }
}
