<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RestoreHistory extends Model
{
    protected $table = 'restore_history';

    protected $fillable = [
        'filename',
        'status',
        'error_message',
        'restored_at',
    ];

    protected $casts = [
        'restored_at' => 'datetime',
    ];
}
