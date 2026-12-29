<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employers', function (Blueprint $table) {
            $table->id();
            $table->string('company_id', 64)->nullable()->index();
            $table->string('name', 160);
            $table->string('code', 40)->nullable()->unique();
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email', 160)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('status', 30)->default('active'); // active, inactive, suspended
            $table->date('contract_start')->nullable();
            $table->date('contract_end')->nullable();
            $table->string('billing_cycle', 30)->default('monthly'); // monthly, weekly, per_trip
            $table->decimal('credit_limit', 12, 2)->nullable();
            $table->unsignedInteger('monthly_trip_limit')->nullable();
            $table->text('notes')->nullable();
            $table->string('created_by', 64)->nullable()->index();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'name']);
        });

        Schema::create('employer_departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->constrained('employers')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('code', 40)->nullable();
            $table->string('manager_name', 120)->nullable();
            $table->decimal('budget_monthly', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['employer_id', 'name']);
            $table->index(['employer_id', 'is_active']);
        });

        Schema::create('employer_employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->constrained('employers')->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('employer_departments')->nullOnDelete();
            $table->string('passenger_id', 64)->nullable()->index();
            $table->string('name', 120);
            $table->string('phone', 40)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('employee_code', 40)->nullable();
            $table->string('title', 120)->nullable();
            $table->string('status', 30)->default('active'); // active, inactive, suspended
            $table->unsignedInteger('monthly_trip_limit')->nullable();
            $table->text('notes')->nullable();
            $table->date('hired_at')->nullable();
            $table->date('terminated_at')->nullable();
            $table->timestamps();

            $table->index(['employer_id', 'status']);
            $table->index(['employer_id', 'department_id']);
            $table->unique(['employer_id', 'employee_code']);
        });

        Schema::create('employer_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->nullable()->constrained('employers')->nullOnDelete();
            $table->string('actor_user_id', 64)->nullable()->index();
            $table->string('action', 60);
            $table->string('entity_type', 60);
            $table->string('entity_id', 80)->nullable();
            $table->string('summary', 255);
            $table->json('meta')->nullable();
            $table->string('ip', 64)->nullable();
            $table->timestamps();

            $table->index(['employer_id', 'created_at']);
            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employer_audit_logs');
        Schema::dropIfExists('employer_employees');
        Schema::dropIfExists('employer_departments');
        Schema::dropIfExists('employers');
    }
};
