<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Nautobot\Services\SuppressionStateStore;
use LibreNMS\Plugins\Nautobot\Services\TopologyHistoryStore;

/**
 * 1. Adds `nautobot_topology_meta` to track each device's `last_discovered` timestamp
 *    so `nautobot:record-topology` never counts repeated runs after a single missed discovery.
 * 2. Idempotently imports legacy JSON state files (`owned.json` and `device-*.json`) into
 *    the SQL tables created in 2026_12_28_000001, merging existing rows so JSON's
 *    `manual_preexisting` wins (repairing 1.27.0/1.27.1 upgrades that lost mute ownership).
 *    Renames each legacy file to `.migrated` only after a successful import.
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

        SuppressionStateStore::importLegacyJson();
        TopologyHistoryStore::importLegacyJson();
    }

    public function down(): void
    {
        Schema::dropIfExists('nautobot_topology_meta');
    }
};
