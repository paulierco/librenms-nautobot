<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nautobot_topology_state')) {
            Schema::table('nautobot_topology_state', function (Blueprint $table): void {
                $table->text('peer')->change();
            });
        }
        if (Schema::hasTable('nautobot_topology_events')) {
            Schema::table('nautobot_topology_events', function (Blueprint $table): void {
                $table->text('remote')->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('nautobot_topology_state')) {
            Schema::table('nautobot_topology_state', function (Blueprint $table): void {
                $table->string('peer', 255)->change();
            });
        }
        if (Schema::hasTable('nautobot_topology_events')) {
            Schema::table('nautobot_topology_events', function (Blueprint $table): void {
                $table->string('remote', 255)->change();
            });
        }
    }
};
