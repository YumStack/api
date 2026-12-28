<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupSetting extends Model
{
    protected $fillable = [
        'is_enabled',
        'frequency',
        'retention_count',
        'compression',
        'backup_folder_id',
    ];
}
