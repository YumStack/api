<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleDriveToken extends Model
{
    protected $fillable = [
        'access_token',
        'refresh_token',
        'expires_in',
        'expires_at',
        'account_email',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}
