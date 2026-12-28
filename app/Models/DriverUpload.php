<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DriverUpload extends Model
{
    protected $fillable = [
        'upload_uuid',
        'upload_token_hash',
        'registration_id',
        'owner_driver_id',
        'category',
        'original_name',
        'mime_type',
        'file_size',
        'processed_mime_type',
        'processed_size',
        'disk',
        'path',
        'thumbnail_path',
        'permanent_path',
        'expires_at',
        'used_at',
        'used_by_driver_id',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'file_size' => 'integer',
        'processed_size' => 'integer',
    ];
}
