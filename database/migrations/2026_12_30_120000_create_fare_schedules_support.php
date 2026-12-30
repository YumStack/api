<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fare_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('fare_settings', 'schedule_key')) {
                $table->string('schedule_key')->nullable()->after('category');
            }
            if (!Schema::hasColumn('fare_settings', 'start_time')) {
                $table->string('start_time', 5)->nullable()->after('label'); // HH:MM (24h, Africa/Addis_Ababa)
            }
            if (!Schema::hasColumn('fare_settings', 'end_time')) {
                $table->string('end_time', 5)->nullable()->after('start_time'); // HH:MM
            }
            if (!Schema::hasColumn('fare_settings', 'sort_order')) {
                $table->integer('sort_order')->default(0)->after('is_active');
            }
        });

        $now = now();

        // Time-based schedules (Africa/Addis_Ababa). Existing category rows remain for backward compatibility.
        $schedules = [
            [
                'id' => 'fare_schedule_normal',
                'category' => 'schedule_normal',
                'schedule_key' => 'normal',
                'label' => 'Normal (06:00-14:00)',
                'start_time' => '06:00',
                'end_time' => '14:00',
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
                'id' => 'fare_schedule_afternoon',
                'category' => 'schedule_afternoon',
                'schedule_key' => 'afternoon',
                'label' => 'Afternoon (14:00-16:00)',
                'start_time' => '14:00',
                'end_time' => '16:00',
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
                'id' => 'fare_schedule_evening_night',
                'category' => 'schedule_evening_night',
                'schedule_key' => 'evening_night',
                'label' => 'Evening/Night (16:00-06:00)',
                'start_time' => '16:00',
                'end_time' => '06:00',
                'base_fare' => 170,
                'per_km' => 70,
                'per_minute' => 8,
                'minimum_fare' => 170,
                'commission_percent' => 15,
                'currency' => 'ETB',
                'is_active' => true,
                'sort_order' => 3,
            ],
        ];

        foreach ($schedules as $s) {
            $existing = DB::table('fare_settings')->where('category', $s['category'])->first();
            $payload = array_merge($s, ['updated_at' => $now]);
            if (!$existing) {
                $payload['created_at'] = $now;
                DB::table('fare_settings')->insert($payload);
            } else {
                // Do not overwrite admin-configured prices; only ensure schedule metadata exists.
                DB::table('fare_settings')->where('category', $s['category'])->update([
                    'schedule_key' => $existing->schedule_key ?: $s['schedule_key'],
                    'start_time' => $existing->start_time ?: $s['start_time'],
                    'end_time' => $existing->end_time ?: $s['end_time'],
                    'sort_order' => $existing->sort_order ?: $s['sort_order'],
                    'updated_at' => $now,
                ]);
            }
        }

        // Keep legacy ride_standard as fallback but do not let it conflict with time schedules.
        // It remains active for backward compatibility if no schedule matches.
    }

    public function down(): void
    {
        Schema::table('fare_settings', function (Blueprint $table) {
            if (Schema::hasColumn('fare_settings', 'sort_order')) $table->dropColumn('sort_order');
            if (Schema::hasColumn('fare_settings', 'end_time')) $table->dropColumn('end_time');
            if (Schema::hasColumn('fare_settings', 'start_time')) $table->dropColumn('start_time');
            if (Schema::hasColumn('fare_settings', 'schedule_key')) $table->dropColumn('schedule_key');
        });
        DB::table('fare_settings')->whereIn('category', ['schedule_normal','schedule_afternoon','schedule_evening_night'])->delete();
    }
};
