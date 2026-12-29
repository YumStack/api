<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployerEmployee extends Model
{
    use HasFactory;

    protected $fillable = [
        'employer_id',
        'department_id',
        'passenger_id',
        'name',
        'phone',
        'email',
        'employee_code',
        'title',
        'status',
        'monthly_trip_limit',
        'notes',
        'hired_at',
        'terminated_at',
    ];

    protected $casts = [
        'monthly_trip_limit' => 'integer',
        'hired_at' => 'date',
        'terminated_at' => 'date',
    ];

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(EmployerDepartment::class, 'department_id');
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(Passenger::class);
    }
}
