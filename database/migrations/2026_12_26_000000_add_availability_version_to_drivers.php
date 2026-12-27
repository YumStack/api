<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable monotonic availability version used to reject stale ONLINE requests
 * that were sent before a newer OFFLINE decision (e.g. rapid toggle / offline
 * notification action racing with a delayed network request).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'availability_version')) {
                $table->unsignedBigInteger('availability_version')->default(0)->after('online_intent');
            }
            if (! Schema::hasColumn('drivers', 'last_intent_seq')) {
                $table->unsignedBigInteger('last_intent_seq')->default(0)->after('availability_version');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'availability_version')) {
                $table->dropColumn('availability_version');
            }
            if (Schema::hasColumn('drivers', 'last_intent_seq')) {
                $table->dropColumn('last_intent_seq');
            }
        });
    }
};
