<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nautobot_doc_monthly')) {
            Schema::table('nautobot_doc_monthly', function (Blueprint $table): void {
                if (! Schema::hasColumn('nautobot_doc_monthly', 'calc_version')) {
                    $table->unsignedSmallInteger('calc_version')->default(1);
                }
                if (! Schema::hasColumn('nautobot_doc_monthly', 'measured_categories')) {
                    $table->text('measured_categories')->nullable();
                }
            });
        }

        if (Schema::hasTable('nautobot_issues')) {
            Schema::table('nautobot_issues', function (Blueprint $table): void {
                if (! Schema::hasColumn('nautobot_issues', 'accepted')) {
                    $table->boolean('accepted')->default(false);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('nautobot_doc_monthly')) {
            Schema::table('nautobot_doc_monthly', function (Blueprint $table): void {
                if (Schema::hasColumn('nautobot_doc_monthly', 'measured_categories')) {
                    $table->dropColumn('measured_categories');
                }
                if (Schema::hasColumn('nautobot_doc_monthly', 'calc_version')) {
                    $table->dropColumn('calc_version');
                }
            });
        }

        if (Schema::hasTable('nautobot_issues')) {
            Schema::table('nautobot_issues', function (Blueprint $table): void {
                if (Schema::hasColumn('nautobot_issues', 'accepted')) {
                    $table->dropColumn('accepted');
                }
            });
        }
    }
};
