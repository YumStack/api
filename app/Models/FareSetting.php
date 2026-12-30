<?php

namespace App\Models;

use App\Models\Concerns\ApiModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FareSetting extends Model
{
    use ApiModel, HasFactory;

    protected $table = 'fare_settings';

    protected $fillable = [
        'id',
        'category',
        'schedule_key',
        'label',
        'start_time',
        'end_time',
        'base_fare',
        'per_km',
        'per_minute',
        'minimum_fare',
        'commission_percent',
        'currency',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'base_fare' => 'float',
        'per_km' => 'float',
        'per_minute' => 'float',
        'minimum_fare' => 'float',
        'commission_percent' => 'float',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $hidden = ['created_at', 'updated_at'];

    public function isTimeSchedule(): bool
    {
        return !empty($this->start_time) && !empty($this->end_time);
    }

    /**
     * Check if a local HH:MM time falls within [start_time, end_time).
     * Handles overnight windows (e.g. 16:00 -> 06:00).
     */
    public function matchesTime(string $hhmm): bool
    {
        if (!$this->isTimeSchedule()) return false;
        $start = $this->start_time;
        $end = $this->end_time;
        if ($start === $end) return true;
        if ($start < $end) {
            return $hhmm >= $start && $hhmm < $end;
        }
        // Overnight: e.g. 16:00-06:00 means >=16:00 OR <06:00
        return $hhmm >= $start || $hhmm < $end;
    }

    /**
     * Resolve the active fare setting for a given moment.
     * Prefers time-based schedules (Africa/Addis_Ababa). Falls back to category/default.
     */
    public static function resolveForTime($at = null, ?string $category = null): ?self
    {
        // Explicit non-default category request keeps backward compatibility.
        if ($category !== null && $category !== '' && $category !== 'ride_standard') {
            $explicit = static::where('category', $category)->where('is_active', true)->first();
            if ($explicit) return $explicit;
        }

        $tz = 'Africa/Addis_Ababa';
        try {
            $moment = $at ? Carbon::parse($at, $tz)->setTimezone($tz) : Carbon::now($tz);
        } catch (\Throwable $e) {
            $moment = Carbon::now($tz);
        }
        $hhmm = $moment->format('H:i');

        $schedules = static::where('is_active', true)
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get();

        foreach ($schedules as $schedule) {
            if ($schedule->matchesTime($hhmm)) {
                return $schedule;
            }
        }

        // Fallback to default active category (Yeha-Normal preferred).
        return static::where('is_active', true)
            ->orderByRaw("CASE WHEN category = 'yeha_normal' THEN 0 WHEN category = 'ride_standard' THEN 1 ELSE 2 END")
            ->orderBy('sort_order')
            ->orderBy('label')
            ->first();
    }

    /**
     * Camel-cased pricing array consumed by [\App\Services\FareCalculator].
     *
     * @return array<string, mixed>
     */
    public function toFareConfig(): array
    {
        return [
            'category' => $this->category,
            'scheduleKey' => $this->schedule_key,
            'label' => $this->label,
            'startTime' => $this->start_time,
            'endTime' => $this->end_time,
            'baseFare' => $this->base_fare,
            'perKm' => $this->per_km,
            'perMinute' => $this->per_minute,
            'minimumFare' => $this->minimum_fare,
            'commissionPercent' => $this->commission_percent,
            'currency' => $this->currency,
        ];
    }
}
