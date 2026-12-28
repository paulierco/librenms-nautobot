<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nautobot_api_metrics')) {
            Schema::create('nautobot_api_metrics', function (Blueprint $table): void {
                $table->string('metric_key', 64)->primary();
                $table->bigInteger('int_val')->default(0);
                $table->string('text_val', 255)->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('nautobot_api_samples')) {
            Schema::create('nautobot_api_samples', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('recorded_at')->index();
                $table->unsignedInteger('latency_ms')->default(0);
                $table->boolean('ok')->default(true);
                $table->unsignedSmallInteger('status_code')->default(200);
            });
        }

        if (! Schema::hasTable('nautobot_suppression_state')) {
            Schema::create('nautobot_suppression_state', function (Blueprint $table): void {
                $table->unsignedInteger('device_id')->primary();
                $table->boolean('manual_preexisting')->default(false);
                $table->text('reasons_json');
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('nautobot_topology_state')) {
            Schema::create('nautobot_topology_state', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('device_id')->index();
                $table->string('local_port', 191);
                $table->string('peer', 255);
                $table->unsignedSmallInteger('miss_count')->default(0);
                $table->boolean('disappeared')->default(false);
                $table->timestamp('updated_at')->nullable();
                $table->unique(['device_id', 'local_port'], 'nb_topo_dev_port_uq');
            });
        }

        if (! Schema::hasTable('nautobot_topology_events')) {
            Schema::create('nautobot_topology_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('device_id')->index();
                $table->string('event_date', 32);
                $table->string('local_port', 191);
                $table->string('remote', 255);
                $table->string('event_type', 64);
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nautobot_topology_events');
        Schema::dropIfExists('nautobot_topology_state');
        Schema::dropIfExists('nautobot_suppression_state');
        Schema::dropIfExists('nautobot_api_samples');
        Schema::dropIfExists('nautobot_api_metrics');
    }
};
