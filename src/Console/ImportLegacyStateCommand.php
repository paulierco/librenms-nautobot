<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\NautobotServiceProvider;
use LibreNMS\Plugins\Nautobot\Services\ApiMetricsStore;
use LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore;
use LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore;
use LibreNMS\Plugins\Nautobot\Services\StateTableHelper;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;

/**
 * Re-runnable command to import legacy JSON suppression (`owned.json`), topology
 * (`device-*.json`), documentation score (`doc-score.json`), and compliance trend
 * (`trends.json`) files into the plugin's SQL state tables.
 *
 * Exits non-zero if any file failed to read, parse, import, or rename.
 */
final class ImportLegacyStateCommand extends Command
{
    protected $signature = 'nautobot:import-legacy-state';

    protected $description = 'Import legacy Nautobot plugin JSON state files into SQL state tables';

    public function handle(): int
    {
        if (! NautobotServiceProvider::isEnabledFresh()) {
            $this->error('Nautobot plugin is disabled in LibreNMS. Skipping.');

            return self::FAILURE;
        }
        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        StateTableHelper::resetCache();

        $sup = SuppressionStateStore::importLegacyJson();
        $topo = TopologyHistoryStore::importLegacyJson();
        $docOk = DocumentationScoreStore::importLegacyJson();
        $trendOk = ComplianceTrendStore::importLegacyJson();

        $this->info(sprintf(
            'Suppression: imported=%d merged=%d renamed=%s failed=%d',
            $sup['imported'],
            $sup['merged'],
            $sup['renamed'] ? 'yes' : 'no',
            $sup['failed']
        ));
        $this->info(sprintf(
            'Topology: files=%d events_imported=%d failed=%d',
            $topo['files'],
            $topo['events_imported'],
            $topo['failed']
        ));
        $this->info('Documentation score JSON import: '.($docOk ? 'ok' : 'failed'));
        $this->info('Compliance trends JSON import: '.($trendOk ? 'ok' : 'failed'));

        $errors = array_merge($sup['errors'], $topo['errors']);
        foreach ($errors as $err) {
            $this->error($err);
        }

        $totalFailed = $sup['failed'] + $topo['failed'] + ($docOk ? 0 : 1) + ($trendOk ? 0 : 1);
        ApiMetricsStore::recordTaskRun('nautobot:import-legacy-state', [
            'started_at' => $startedAt,
            'ok' => $totalFailed === 0,
            'counts' => [
                'suppression_imported' => $sup['imported'],
                'topology_events' => $topo['events_imported'],
                'failed' => $totalFailed,
            ],
            'error' => $errors !== [] ? implode('; ', array_slice($errors, 0, 3)) : '',
        ]);

        return $totalFailed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
