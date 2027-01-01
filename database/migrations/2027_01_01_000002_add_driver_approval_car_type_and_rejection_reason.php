<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('drivers')) {
            return;
        }

        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'approved_car_type')) {
                $table->string('approved_car_type', 64)->nullable()
                    ->after('approved_ride_category');
            }
            if (! Schema::hasColumn('drivers', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()
                    ->after('verification_note');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('drivers')) {
            return;
        }

        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'approved_car_type')) {
                $table->dropColumn('approved_car_type');
            }
            if (Schema::hasColumn('drivers', 'rejection_reason')) {
                $table->dropColumn('rejection_reason');
            }
        });
    }
};