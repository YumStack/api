<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FareSetting;
use App\Services\FareCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class FareController extends Controller
{
    /**
     * Public fare categories/schedules. Only active entries are exposed.
     * Includes time-based schedules; clients can display or estimate by time.
     */
    public function index(): JsonResponse
    {
        $settings = FareSetting::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get();

        $resolved = FareSetting::resolveForTime(now());

        return response()->json([
            'data' => $settings->map(fn (FareSetting $setting) => $this->serialize($setting))->values(),
            'meta' => [
                'currentCategory' => $resolved?->category,
                'timezone' => 'Africa/Addis_Ababa',
            ],
        ]);
    }

    /**
     * Admin list (includes inactive).
     */
    public function adminIndex(): JsonResponse
    {
        $settings = FareSetting::query()
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get();

        $resolved = FareSetting::resolveForTime(now());

        return response()->json([
            'data' => $settings->map(fn (FareSetting $setting) => $this->serialize($setting))->values(),
            'meta' => [
                'currentCategory' => $resolved?->category,
                'timezone' => 'Africa/Addis_Ababa',
            ],
        ]);
    }

    /**
     * Server-side fare calculation. The app may show its own copy of the
     * numbers, but the booking endpoint recalculates again before saving.
     */
    public function estimate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'distanceKm' => ['required', 'numeric', 'min:0', 'max:2000'],
            'durationMin' => ['required', 'numeric', 'min:0', 'max:1440'],
            'category' => ['nullable', 'string', 'max:80'],
            'scheduledAt' => ['nullable', 'string', 'max:64'],
        ]);

        $setting = $this->setting($data['category'] ?? null, $data['scheduledAt'] ?? null);
        if (! $setting) {
            return response()->json([
                'ok' => false,
                'message' => 'Fare settings are not available yet.',
            ], 503);
        }

        $breakdown = FareCalculator::breakdown(
            (float) $data['distanceKm'],
            (float) $data['durationMin'],
            $setting->toFareConfig(),
        );

        return response()->json(['data' => $breakdown]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:80'],
            'scheduleKey' => ['nullable', 'string', 'max:80'],
            'label' => ['required', 'string', 'max:120'],
            'startTime' => ['nullable', 'date_format:H:i'],
            'endTime' => ['nullable', 'date_format:H:i'],
            'baseFare' => ['required', 'numeric', 'min:0', 'max:100000'],
            'perKm' => ['required', 'numeric', 'min:0', 'max:100000'],
            'perMinute' => ['required', 'numeric', 'min:0', 'max:100000'],
            'minimumFare' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'commissionPercent' => ['required', 'numeric', 'min:0', 'max:100'],
            'currency' => ['nullable', 'string', 'size:3'],
            'isActive' => ['sometimes', 'boolean'],
            'sortOrder' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);

        $category = trim((string) ($data['category'] ?? ''));
        if ($category === '') {
            $key = trim((string) ($data['scheduleKey'] ?? Str::slug($data['label'], '_')));
            $category = 'schedule_' . $key . '_' . Str::lower(Str::random(4));
        }
        if (FareSetting::where('category', $category)->exists()) {
            return response()->json(['ok' => false, 'message' => 'Fare category already exists.'], 422);
        }

        $setting = new FareSetting();
        $setting->id = 'fare_' . Str::lower(Str::random(12));
        $setting->category = $category;
        $setting->schedule_key = $data['scheduleKey'] ?? null;
        $setting->label = $data['label'];
        $setting->start_time = $data['startTime'] ?? null;
        $setting->end_time = $data['endTime'] ?? null;
        $setting->base_fare = $data['baseFare'];
        $setting->per_km = $data['perKm'];
        $setting->per_minute = $data['perMinute'];
        $setting->minimum_fare = $data['minimumFare'] ?? $data['baseFare'];
        $setting->commission_percent = $data['commissionPercent'];
        $setting->currency = $data['currency'] ?? 'ETB';
        $setting->is_active = $data['isActive'] ?? true;
        $setting->sort_order = $data['sortOrder'] ?? 0;
        $setting->save();
        $this->forgetCache($setting);

        return response()->json(['data' => $this->serialize($setting->fresh())], 201);
    }

    /**
     * Admin-only pricing update. Guarded by the staff sanctum session.
     */
    public function update(Request $request, string $category): JsonResponse
    {
        $category = trim($category);
        $setting = FareSetting::where('category', $category)->first();
        if (! $setting && $category === 'ride_standard') {
            $setting = FareSetting::where('is_active', true)
                ->orderByRaw("CASE WHEN category = 'ride_standard' THEN 0 ELSE 1 END")
                ->orderBy('label')
                ->first();
        }
        if (! $setting) {
            return response()->json(['ok' => false, 'message' => 'Fare category not found.'], 404);
        }

        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:120'],
            'scheduleKey' => ['sometimes', 'nullable', 'string', 'max:80'],
            'startTime' => ['sometimes', 'nullable', 'date_format:H:i'],
            'endTime' => ['sometimes', 'nullable', 'date_format:H:i'],
            'baseFare' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'perKm' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'perMinute' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'minimumFare' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'commissionPercent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'isActive' => ['sometimes', 'boolean'],
            'sortOrder' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);

        $map = [
            'label' => 'label',
            'scheduleKey' => 'schedule_key',
            'startTime' => 'start_time',
            'endTime' => 'end_time',
            'baseFare' => 'base_fare',
            'perKm' => 'per_km',
            'perMinute' => 'per_minute',
            'minimumFare' => 'minimum_fare',
            'commissionPercent' => 'commission_percent',
            'currency' => 'currency',
            'isActive' => 'is_active',
            'sortOrder' => 'sort_order',
        ];

        foreach ($map as $input => $column) {
            if (! array_key_exists($input, $data)) {
                continue;
            }
            $setting->{$column} = $data[$input];
        }
        $setting->save();
        $this->forgetCache($setting);

        return response()->json(['data' => $this->serialize($setting->fresh())]);
    }

    public function destroy(string $category): JsonResponse
    {
        $setting = FareSetting::where('category', trim($category))->first();
        if (! $setting) {
            return response()->json(['ok' => false, 'message' => 'Fare category not found.'], 404);
        }
        // Safety: keep at least one active fare setting.
        $activeCount = FareSetting::where('is_active', true)->count();
        if ($setting->is_active && $activeCount <= 1) {
            return response()->json(['ok' => false, 'message' => 'Cannot delete the last active fare schedule.'], 422);
        }
        $setting->delete();
        $this->forgetCache($setting);
        return response()->json(['ok' => true]);
    }

    private function setting(?string $category, $scheduledAt = null): ?FareSetting
    {
        return FareSetting::resolveForTime($scheduledAt, $category);
    }

    private function forgetCache(FareSetting $setting): void
    {
        try {
            $c = app(\App\Services\YehaCacheService::class);
            $c->forget($c->fareSettingsKey(null, $setting->category));
            $c->forget($c->fareSettingsKey($setting->company_id ?? null, $setting->category));
        } catch (\Throwable $e) {
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(FareSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'category' => $setting->category,
            'scheduleKey' => $setting->schedule_key,
            'label' => $setting->label,
            'startTime' => $setting->start_time,
            'endTime' => $setting->end_time,
            'baseFare' => $setting->base_fare,
            'perKm' => $setting->per_km,
            'perMinute' => $setting->per_minute,
            'minimumFare' => $setting->minimum_fare,
            'commissionPercent' => $setting->commission_percent,
            'currency' => $setting->currency,
            'isActive' => $setting->is_active,
            'sortOrder' => $setting->sort_order,
        ];
    }
}
