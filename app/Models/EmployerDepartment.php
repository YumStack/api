<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployerDepartment extends Model
{
    use HasFactory;

    protected $fillable = [
        'employer_id',
        'name',
        'code',
        'manager_name',
        'budget_monthly',
        'is_active',
    ];

    protected $casts = [
        'budget_monthly' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(EmployerEmployee::class, 'department_id');
    }
}
