<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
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
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        $dryRun = (bool) $this->option('dry-run');

        if (! $client->isConfigured()) {
            $this->error('Nautobot is not configured.');
            ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $startedAt, 'ok' => false, 'error' => 'Nautobot is not configured.']);

            return self::FAILURE;
        }

        StateTableHelper::resetCache();
        if (! IssueHistoryStore::tableExists()) {
            $err = 'Database table nautobot_issues does not exist. Run ./lnms migrate first.';
            $this->error($err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        $lock = SuppressionStateStore::acquireLock(IssueHistoryStore::LOCK_NAME);
        if ($lock === null) {
            if (SuppressionStateStore::lastLockErrorKind() === 'io') {
                $err = SuppressionStateStore::formatLockFailure(IssueHistoryStore::LOCK_NAME, 0);
                $this->error($err);
                if (! $dryRun) {
                    ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $startedAt, 'ok' => false, 'error' => $err]);
                }

                return self::FAILURE;
            }
            $this->warn('Another nautobot:record-changes process is already running. Skipping.');

            return self::SUCCESS;
        }

        try {
            $fleet = $service->fleetOverview(true, false);

            return $this->recordFleet($fleet, $dryRun, $startedAt);
        } catch (\Throwable $e) {
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $startedAt, 'ok' => false, 'error' => $e->getMessage()]);
            }
            throw $e;
        } finally {
            SuppressionStateStore::releaseLock($lock);
        }
    }

    /**
     * Validate a `fleetOverview()` snapshot and record changes (or preview on `$dryRun = true`).
     *
     * @param array<string, mixed> $fleet
     */
    public function recordFleet(array $fleet, bool $dryRun = false, ?string $startedAt = null): int
    {
        $ts = $startedAt ?? gmdate('Y-m-d\TH:i:s\Z');
        if (empty($fleet['connected']) || ! empty($fleet['error'])) {
            $err = trim((string) ($fleet['error'] ?? 'Nautobot is not connected.'));
            $this->error('Cannot record changes: '.$err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        if (! empty($fleet['stale'])) {
            $reason = trim((string) ($fleet['stale_reason'] ?? ''));
            $err = 'Fleet overview returned stale cached data'.($reason !== '' ? ' ('.$reason.')' : '.');
            $this->error('Cannot record changes: '.$err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        if (IssueHistoryStore::isDevicesDatasetTruncated($fleet)) {
            $err = 'Nautobot Devices dataset is truncated (pagination cap reached).';
            $this->error('Cannot record changes: '.$err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }

        $devCounts = IssueHistoryStore::fleetDeviceCounts($fleet);
        if ($devCounts['nautobot'] === 0) {
            $err = 'Nautobot returned zero devices. Check the API token permissions.';
            $this->error('Cannot record changes: '.$err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

            return self::FAILURE;
        }
        if ($devCounts['librenms'] === 0) {
            $err = 'LibreNMS returned zero devices.';
            $this->error('Cannot record changes: '.$err);
            if (! $dryRun) {
                ApiMetricsStore::recordTaskRun('nautobot:record-changes', ['started_at' => $ts, 'ok' => false, 'error' => $err]);
            }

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

        if (! $dryRun) {
            ApiMetricsStore::recordTaskRun('nautobot:record-changes', [
                'started_at' => $startedAt ?? gmdate('Y-m-d\TH:i:s\Z'),
                'ok' => true,
                'counts' => [
                    'new' => (int) ($res['new'] ?? 0),
                    'gone' => (int) ($res['gone'] ?? 0),
                    'still_open' => (int) ($res['still_open'] ?? 0),
                ],
            ]);
        }

        return self::SUCCESS;
    }
}
