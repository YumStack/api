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

        // Reset fare settings to two clear groups (car type + time based).
        // Keep it non-destructive outside fare_settings table.
        DB::table('fare_settings')->delete();

        $rows = [
            // Car type payment (for later integration; inactive by default now)
            ['id'=>'fare_car_normal','category'=>'car_normal','schedule_key'=>null,'label'=>'Yeha-Normal (Car Type)','start_time'=>null,'end_time'=>null,'base_fare'=>130,'per_km'=>40,'per_minute'=>3,'minimum_fare'=>130,'commission_percent'=>15,'currency'=>'ETB','is_active'=>false,'sort_order'=>1],
            ['id'=>'fare_car_standard','category'=>'car_standard','schedule_key'=>null,'label'=>'Yeha-Standard (Car Type)','start_time'=>null,'end_time'=>null,'base_fare'=>150,'per_km'=>50,'per_minute'=>5,'minimum_fare'=>150,'commission_percent'=>15,'currency'=>'ETB','is_active'=>false,'sort_order'=>2],
            ['id'=>'fare_car_comfort','category'=>'car_comfort','schedule_key'=>null,'label'=>'Yeha-Comfort (Car Type)','start_time'=>null,'end_time'=>null,'base_fare'=>140,'per_km'=>60,'per_minute'=>7,'minimum_fare'=>140,'commission_percent'=>15,'currency'=>'ETB','is_active'=>false,'sort_order'=>3],

            // Time based payment (active now)
            ['id'=>'fare_time_normal','category'=>'time_normal','schedule_key'=>'normal','label'=>'Normal Time','start_time'=>'06:00','end_time'=>'14:00','base_fare'=>130,'per_km'=>40,'per_minute'=>3,'minimum_fare'=>130,'commission_percent'=>15,'currency'=>'ETB','is_active'=>true,'sort_order'=>10],
            ['id'=>'fare_time_afternoon','category'=>'time_afternoon','schedule_key'=>'afternoon','label'=>'Afternoon Time','start_time'=>'14:00','end_time'=>'16:00','base_fare'=>150,'per_km'=>50,'per_minute'=>5,'minimum_fare'=>150,'commission_percent'=>15,'currency'=>'ETB','is_active'=>true,'sort_order'=>11],
            ['id'=>'fare_time_evening_night','category'=>'time_evening_night','schedule_key'=>'evening_night','label'=>'Evening/Night Time','start_time'=>'16:00','end_time'=>'06:00','base_fare'=>170,'per_km'=>70,'per_minute'=>8,'minimum_fare'=>170,'commission_percent'=>15,'currency'=>'ETB','is_active'=>true,'sort_order'=>12],
        ];

        foreach ($rows as $row) {
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            DB::table('fare_settings')->insert($row);
        }
    }

    public function down(): void
    {
        // no-op (data reset migration)
    }
};
