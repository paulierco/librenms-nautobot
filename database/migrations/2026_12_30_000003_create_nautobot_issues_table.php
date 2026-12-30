<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nautobot_issues')) {
            Schema::create('nautobot_issues', function (Blueprint $table): void {
                $table->id();
                $table->string('issue_key', 191)->unique();
                $table->string('issue_type', 64);
                $table->string('subject', 255);
                $table->unsignedInteger('device_id')->nullable();
                $table->string('url', 512)->nullable();
                $table->boolean('baseline')->default(false);
                $table->unsignedSmallInteger('miss_count')->default(0);
                $table->dateTime('first_seen_at')->index();
                $table->dateTime('last_seen_at');
                $table->dateTime('gone_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('nautobot_issues');
    }
};
