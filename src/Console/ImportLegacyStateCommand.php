<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Nautobot\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Nautobot\Services\StateTableHelper;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;

/**
 * Re-runnable command to import legacy JSON suppression (`owned.json`) and topology
 * (`device-*.json`) files into the plugin's SQL state tables.
 *
 * Exits non-zero if any file failed to read, parse, import, or rename.
 */
final class ImportLegacyStateCommand extends Command
{
    protected $signature = 'nautobot:import-legacy-state';

    protected $description = 'Import legacy Nautobot plugin JSON state files into SQL state tables';

    public function handle(): int
    {
        StateTableHelper::resetCache();

        $sup = SuppressionStateStore::importLegacyJson();
        $topo = TopologyHistoryStore::importLegacyJson();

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

        $errors = array_merge($sup['errors'], $topo['errors']);
        foreach ($errors as $err) {
            $this->error($err);
        }

        return ($sup['failed'] + $topo['failed']) > 0 ? self::FAILURE : self::SUCCESS;
    }
}
