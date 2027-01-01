<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverRegistrationToken;
use App\Services\DriverDocumentStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicDriverUploadController extends Controller
{
    public function __construct(private readonly DriverDocumentStorageService $storage)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'in:'.implode(',', array_keys(DriverDocumentStorageService::CATEGORIES))],
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            // New session flow:
            'registration_id' => ['nullable', 'string', 'max:64'],
            'registration_token' => ['nullable', 'string', 'min:16', 'max:128'],
            // Legacy STEP 1 flow (random client token, no session endpoint):
            'upload_token' => ['nullable', 'string', 'min:16', 'max:128'],
        ]);

        $tokenHash = null;
        $registrationId = null;
        $ownerDriverId = null;

        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '') {
            $driver = Driver::where('api_token_hash', hash('sha256', $bearer))->first();
            if (! $driver) {
                abort(401, 'Authentication required.');
            }
            $ownerDriverId = $driver->id;
            $registrationId = $driver->registration_id ?: $driver->id;
            $tokenHash = hash('sha256', $bearer);
        } elseif (! empty($data['registration_id']) && ! empty($data['registration_token'])) {
            $session = DriverRegistrationToken::where('id', $data['registration_id'])
                ->where('token_hash', hash('sha256', $data['registration_token']))
                ->first();

            if (! $session || $session->expires_at?->isPast()) {
                abort(401, 'Invalid or expired registration session. Restart registration.');
            }
            if ($session->driver_id) {
                $owner = Driver::where('id', $session->driver_id)->first();
                if (! $owner || $owner->phone !== $session->phone
                    || in_array(strtolower((string) $owner->verification_status), ['approved', 'active'], true)) {
                    abort(403, 'Registration session is no longer valid.');
                }
            }

            $registrationId = $session->id;
            $ownerDriverId = $session->driver_id;
            $tokenHash = $session->token_hash;
        } elseif (! empty($data['upload_token'])) {
            // Legacy compatibility: the STEP 1 app generates a random token per
            // registration attempt and sends it as upload_token. We derive a
            // stable private temp folder from the token hash so ownership is
            // provable at registration time without exposing a public path.
            $tokenHash = hash('sha256', $data['upload_token']);
            $registrationId = 'reg_'.substr($tokenHash, 0, 24);
        } else {
            abort(422, 'registration_token or upload_token is required.');
        }

        $result = $this->storage->storeTemp(
            $request->file('file'),
            $data['category'],
            $registrationId,
            $tokenHash,
            $ownerDriverId,
        );
        $upload = $result['upload'];

        return response()->json([
            'ok' => true,
            'upload' => [
                'id' => $upload->upload_uuid,
                'category' => $upload->category,
                'registrationId' => $upload->registration_id,
                'originalName' => $upload->original_name,
                'mimeType' => $upload->processed_mime_type ?: $upload->mime_type,
                'size' => $upload->processed_size ?: $upload->file_size,
                'originalBytes' => $result['originalBytes'],
                'compressed' => $result['compressed'],
                'expiresAt' => $upload->expires_at?->toISOString(),
            ],
        ], 201);
    }
}
