<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Short-lived token binding an unauthenticated registration upload session
 * to a phone number (and, once registered, to a driver.id). Uploads are only
 * accepted when they carry a valid, unexpired session that owns the phone.
 */
class DriverRegistrationToken extends Model
{
    protected $table = 'driver_registration_tokens';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'token_hash',
        'phone',
        'driver_id',
        'expires_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];
}
