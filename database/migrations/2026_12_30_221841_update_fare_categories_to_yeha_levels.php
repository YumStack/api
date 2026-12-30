<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('fare_settings')) return;
        $now = now();

        // Deactivate old time-based schedules (no longer used as call-center categories)
        DB::table('fare_settings')
            ->whereIn('category', ['schedule_normal','schedule_afternoon','schedule_evening_night'])
            ->update(['is_active' => false, 'updated_at' => $now]);

        $rows = [
            [
                'id' => 'fare_yeha_normal',
                'category' => 'yeha_normal',
                'schedule_key' => null,
                'label' => 'Yeha-Normal',
                'start_time' => null,
                'end_time' => null,
                'base_fare' => 130,
                'per_km' => 40,
                'per_minute' => 3,
                'minimum_fare' => 130,
                'commission_percent' => 15,
                'currency' => 'ETB',
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'id' => 'fare_yeha_standard',
                'category' => 'yeha_standard',
                'schedule_key' => null,
                'label' => 'Yeha-Standard',
                'start_time' => null,
                'end_time' => null,
                'base_fare' => 150,
                'per_km' => 50,
                'per_minute' => 5,
                'minimum_fare' => 150,
                'commission_percent' => 15,
                'currency' => 'ETB',
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'id' => 'fare_yeha_comfort',
                'category' => 'yeha_comfort',
                'schedule_key' => null,
                'label' => 'Yeha-Comfort',
                'start_time' => null,
                'end_time' => null,
                'base_fare' => 140,
                'per_km' => 60,
                'per_minute' => 7,
                'minimum_fare' => 140,
                'commission_percent' => 15,
                'currency' => 'ETB',
                'is_active' => true,
                'sort_order' => 3,
            ],
        ];

        foreach ($rows as $row) {
            $existing = DB::table('fare_settings')->where('category', $row['category'])->first();
            $payload = array_merge($row, ['updated_at' => $now]);
            if (!$existing) {
                $payload['created_at'] = $now;
                DB::table('fare_settings')->insert($payload);
            } else {
                DB::table('fare_settings')->where('category', $row['category'])->update($payload);
            }
        }

        // Keep legacy ride_standard inactive as fallback only if needed.
        DB::table('fare_settings')->where('category', 'ride_standard')->update(['is_active' => false, 'updated_at' => $now]);
    }

    public function down(): void
    {
        if (!Schema::hasTable('fare_settings')) return;
        DB::table('fare_settings')->whereIn('category', ['yeha_normal','yeha_standard','yeha_comfort'])->delete();
    }
};
