<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nautobot_task_runs')) {
            Schema::create('nautobot_task_runs', function (Blueprint $table): void {
                $table->string('task', 64)->primary();
                $table->string('started_at', 32)->nullable();
                $table->string('finished_at', 32)->nullable();
                $table->boolean('ok')->default(false);
                $table->text('counts_json')->nullable();
                $table->text('error')->nullable();
                $table->string('last_success_at', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nautobot_task_runs');
    }
};
