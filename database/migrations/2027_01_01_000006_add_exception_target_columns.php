<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nautobot_doc_exceptions')) {
            Schema::table('nautobot_doc_exceptions', function (Blueprint $table): void {
                if (! Schema::hasColumn('nautobot_doc_exceptions', 'target_type')) {
                    $table->string('target_type', 32)->nullable();
                }
                if (! Schema::hasColumn('nautobot_doc_exceptions', 'target_id')) {
                    $table->string('target_id', 191)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('nautobot_doc_exceptions')) {
            Schema::table('nautobot_doc_exceptions', function (Blueprint $table): void {
                if (Schema::hasColumn('nautobot_doc_exceptions', 'target_id')) {
                    $table->dropColumn('target_id');
                }
                if (Schema::hasColumn('nautobot_doc_exceptions', 'target_type')) {
                    $table->dropColumn('target_type');
                }
            });
        }
    }
};
