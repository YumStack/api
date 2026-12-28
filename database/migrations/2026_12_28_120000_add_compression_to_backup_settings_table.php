<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('backup_settings') && ! Schema::hasColumn('backup_settings', 'compression')) {
            Schema::table('backup_settings', function (Blueprint $table) {
                $table->string('compression', 10)->default('gz')->after('retention_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('backup_settings') && Schema::hasColumn('backup_settings', 'compression')) {
            Schema::table('backup_settings', function (Blueprint $table) {
                $table->dropColumn('compression');
            });
        }
    }
};
