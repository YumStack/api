<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'approved_ride_category')) {
                $table->string('approved_ride_category', 32)->nullable()->after('service_types');
            }
            if (! Schema::hasColumn('drivers', 'verification_note')) {
                $table->text('verification_note')->nullable()->after('verification_status');
            }
            if (! Schema::hasColumn('drivers', 'requested_document_categories')) {
                $table->json('requested_document_categories')->nullable()->after('verification_note');
            }
            if (! Schema::hasColumn('drivers', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('requested_document_categories');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            foreach (['approved_ride_category', 'verification_note', 'requested_document_categories', 'verified_at'] as $col) {
                if (Schema::hasColumn('drivers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
