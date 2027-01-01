<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive migration: existing driver sessions remain valid until their next
 * login, when a bounded expiry timestamp is assigned.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('drivers', 'api_token_expires_at')) {
            Schema::table('drivers', function (Blueprint $table) {
                $table->timestamp('api_token_expires_at')->nullable()->after('api_token_hash');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('drivers', 'api_token_expires_at')) {
            Schema::table('drivers', function (Blueprint $table) {
                $table->dropColumn('api_token_expires_at');
            });
        }
    }
};
