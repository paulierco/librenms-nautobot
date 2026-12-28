<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Nautobot\Services\StateTableHelper;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;

/**
 * 1. Adds `nautobot_topology_meta` to track each device's `last_discovered` timestamp.
 *    (Database errors creating this table still fail normally.)
 * 2. Resets StateTableHelper's table-existence cache so a cached "table missing" result
 *    from earlier in the same migration process cannot silently skip the import.
 * 3. Safely imports legacy JSON state files (`owned.json` and `device-*.json`). File
 *    read/parse/rename errors are logged and never abort `lnms migrate`. Admins can re-run
 *    `php artisan nautobot:import-legacy-state` after repairing any bad file.
 */
return new class () extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nautobot_topology_meta')) {
            Schema::create('nautobot_topology_meta', function (Blueprint $table): void {
                $table->unsignedInteger('device_id')->primary();
                $table->string('last_discovered', 64)->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }

        StateTableHelper::resetCache();
        SuppressionStateStore::importLegacyJson();
        TopologyHistoryStore::importLegacyJson();
    }

    public function down(): void
    {
        Schema::dropIfExists('nautobot_topology_meta');
    }
};
