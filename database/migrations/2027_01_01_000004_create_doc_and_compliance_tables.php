<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Plugins\Nautobot\Services\ComplianceTrendStore;
use LibreNMS\Plugins\Nautobot\Services\DocumentationScoreStore;
use LibreNMS\Plugins\Nautobot\Services\StateTableHelper;

return new class () extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nautobot_doc_exceptions')) {
            Schema::create('nautobot_doc_exceptions', function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('target', 255);
                $table->string('category', 128)->default('General');
                $table->text('reason');
                $table->string('owner', 128)->default('');
                $table->string('expires_at', 32)->nullable();
                $table->string('created_at', 32)->default('');
            });
        }

        if (! Schema::hasTable('nautobot_doc_monthly')) {
            Schema::create('nautobot_doc_monthly', function (Blueprint $table): void {
                $table->string('month', 7)->primary();
                $table->unsignedTinyInteger('score');
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (! Schema::hasTable('nautobot_compliance_trends')) {
            Schema::create('nautobot_compliance_trends', function (Blueprint $table): void {
                $table->string('trend_date', 10)->primary();
                $table->unsignedTinyInteger('pct');
                $table->timestamp('updated_at')->nullable();
            });
        }

        StateTableHelper::resetCache();
        DocumentationScoreStore::importLegacyJson();
        ComplianceTrendStore::importLegacyJson();
    }

    public function down(): void
    {
        Schema::dropIfExists('nautobot_compliance_trends');
        Schema::dropIfExists('nautobot_doc_monthly');
        Schema::dropIfExists('nautobot_doc_exceptions');
    }
};
