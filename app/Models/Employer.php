<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Employer extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'contact_name',
        'contact_phone',
        'contact_email',
        'address',
        'status',
        'contract_start',
        'contract_end',
        'billing_cycle',
        'credit_limit',
        'monthly_trip_limit',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'contract_start' => 'date',
        'contract_end' => 'date',
        'credit_limit' => 'decimal:2',
        'monthly_trip_limit' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function departments(): HasMany
    {
        return $this->hasMany(EmployerDepartment::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(EmployerEmployee::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(EmployerAuditLog::class);
    }
}
