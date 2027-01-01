<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('drivers', 'driver_code')) {
            Schema::table('drivers', function (Blueprint $table): void {
                $table->string('driver_code', 32)->nullable()->unique()->after('id');
            });
        }

        $drivers = DB::table('drivers')
            ->select('id', 'driver_code', 'created_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $used = [];
        $max = 0;
        foreach ($drivers as $driver) {
            $code = is_string($driver->driver_code) ? trim($driver->driver_code) : '';
            if ($code !== '' && preg_match('/^Yeha-(\d+)$/', $code, $m)) {
                $used[$code] = true;
                $max = max($max, (int) $m[1]);
            }
        }

        foreach ($drivers as $driver) {
            $code = is_string($driver->driver_code) ? trim($driver->driver_code) : '';
            if ($code !== '') {
                continue;
            }
            do {
                $max++;
                $code = 'Yeha-' . str_pad((string) $max, 4, '0', STR_PAD_LEFT);
            } while (isset($used[$code]));

            DB::table('drivers')->where('id', $driver->id)->update(['driver_code' => $code]);
            $used[$code] = true;
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('drivers', 'driver_code')) {
            Schema::table('drivers', function (Blueprint $table): void {
                $table->dropUnique(['driver_code']);
                $table->dropColumn('driver_code');
            });
        }
    }
};
