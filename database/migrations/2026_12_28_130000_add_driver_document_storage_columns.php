<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (! Schema::hasColumn('drivers', 'driver_license_back_image')) {
                $table->string('driver_license_back_image')->nullable()->after('driver_license_image');
            }
            if (! Schema::hasColumn('drivers', 'registration_id')) {
                $table->string('registration_id', 64)->nullable()->index()->after('public_driver_id');
            }
            if (! Schema::hasColumn('drivers', 'registration_token_hash')) {
                $table->string('registration_token_hash', 128)->nullable()->index()->after('registration_id');
            }
            if (! Schema::hasColumn('drivers', 'document_metadata')) {
                $table->json('document_metadata')->nullable()->after('documents');
            }
        });

        Schema::table('driver_uploads', function (Blueprint $table) {
            if (! Schema::hasColumn('driver_uploads', 'registration_id')) {
                $table->string('registration_id', 64)->nullable()->index()->after('upload_token_hash');
            }
            if (! Schema::hasColumn('driver_uploads', 'owner_driver_id')) {
                $table->string('owner_driver_id', 64)->nullable()->index()->after('registration_id');
            }
            if (! Schema::hasColumn('driver_uploads', 'processed_mime_type')) {
                $table->string('processed_mime_type', 100)->nullable()->after('mime_type');
            }
            if (! Schema::hasColumn('driver_uploads', 'processed_size')) {
                $table->unsignedBigInteger('processed_size')->nullable()->after('file_size');
            }
            if (! Schema::hasColumn('driver_uploads', 'thumbnail_path')) {
                $table->string('thumbnail_path')->nullable()->after('path');
            }
            if (! Schema::hasColumn('driver_uploads', 'permanent_path')) {
                $table->string('permanent_path')->nullable()->after('thumbnail_path');
            }
        });

        if (! Schema::hasTable('driver_registration_tokens')) {
            Schema::create('driver_registration_tokens', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('token_hash', 128)->unique();
                $table->string('phone', 32)->index();
                $table->string('driver_id', 64)->nullable()->index();
                $table->timestamp('expires_at')->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_registration_tokens');

        Schema::table('driver_uploads', function (Blueprint $table) {
            foreach (['registration_id', 'owner_driver_id', 'processed_mime_type', 'processed_size', 'thumbnail_path', 'permanent_path'] as $col) {
                if (Schema::hasColumn('driver_uploads', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('drivers', function (Blueprint $table) {
            foreach (['driver_license_back_image', 'registration_id', 'registration_token_hash', 'document_metadata'] as $col) {
                if (Schema::hasColumn('drivers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
