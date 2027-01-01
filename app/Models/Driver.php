<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Driver extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'drivers';

    protected $fillable = [
        'id',
        'driver_code',
        'public_driver_id',
        'registration_id',
        'registration_token_hash',
        'company_id',
        'first_name',
        'last_name',
        'name',
        'phone',
        'email',
        'password',
        'api_token_hash',
        'api_token_expires_at',
        'first_login_verified_at',
        'avatar_url',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relation',
        'car_image',
        'driver_license_image',
        'driver_license_back_image',
        'libre_image',
        'insurance_image',
        'national_id_front_image',
        'national_id_back_image',
        'vehicle_model',
        'vehicle_color',
        'plate_number',
        'driving_license_number',
        'vehicle_type',
        'service_types',
        'approved_ride_category',
        'approved_car_type',
        'availability',
        'online_intent',
        'availability_version',
        'last_intent_seq',
        'connection_status',
        'verification_status',
        'verification_note',
        'rejection_reason',
        'requested_document_categories',
        'verified_at',
        'location',
        'last_location_at',
        'last_heartbeat_at',
        'last_seen_at',
        'active_trip_id',
        'offline_reason',
        'rating',
        'total_rides',
        'earnings_today',
        'wallet_balance',
        'complaints_count',
        'joined_at',
        'documents',
        'document_metadata',
    ];

    protected $casts = [
        'first_login_verified_at' => 'datetime',
        'api_token_expires_at' => 'datetime',
        'location' => 'array',
        'documents' => 'array',
        'document_metadata' => 'array',
        'service_types' => 'array',
        'requested_document_categories' => 'array',
        'verified_at' => 'datetime',
        'online_intent' => 'boolean',
        'availability_version' => 'integer',
        'last_intent_seq' => 'integer',
        'last_location_at' => 'datetime',
        'last_heartbeat_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'rating' => 'float',
        'total_rides' => 'integer',
        'earnings_today' => 'float',
        'wallet_balance' => 'float',
        'complaints_count' => 'integer',
    ];

    protected $hidden = ['created_at', 'updated_at', 'password', 'api_token_hash'];

    protected static function booted(): void
    {
        static::creating(function (self $driver): void {
            if (! empty($driver->driver_code)) {
                return;
            }
            if (! \Illuminate\Support\Facades\Schema::hasColumn('drivers', 'driver_code')) {
                return;
            }

            $max = 0;
            $codes = static::query()
                ->whereNotNull('driver_code')
                ->pluck('driver_code');

            foreach ($codes as $code) {
                if (is_string($code) && preg_match('/^Yeha-(\d+)$/', $code, $m)) {
                    $max = max($max, (int) $m[1]);
                }
            }

            do {
                $max++;
                $candidate = 'Yeha-' . str_pad((string) $max, 4, '0', STR_PAD_LEFT);
            } while (static::query()->where('driver_code', $candidate)->exists());

            $driver->driver_code = $candidate;
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function rides()
    {
        return $this->hasMany(Ride::class, 'driver_id');
    }
}
