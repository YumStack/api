<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverRegistrationToken;
use App\Rules\EthiopianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Issues a short-lived registration session that owns temporary document
 * uploads before a driver record is created. Stolen or guessed tokens cannot
 * upload into another registration's folder.
 */
class PublicDriverRegistrationSessionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
        ]);

        $driver = Driver::where('phone', $data['phone'])->first();
        if ($driver && in_array(strtolower((string) $driver->verification_status), ['approved', 'active'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'This phone number is already registered and approved.',
            ], 409);
        }

        $token = Str::random(48);
        $id = 'reg_'.Str::lower(Str::random(16));

        DriverRegistrationToken::create([
            'id' => $id,
            'token_hash' => hash('sha256', $token),
            'phone' => $data['phone'],
            'driver_id' => $driver?->id,
            'expires_at' => now()->addHours(24),
        ]);

        return response()->json([
            'ok' => true,
            'registrationId' => $id,
            'registrationToken' => $token,
            'expiresAt' => now()->addHours(24)->toISOString(),
            'driverId' => $driver?->id,
        ], 201);
    }
}
