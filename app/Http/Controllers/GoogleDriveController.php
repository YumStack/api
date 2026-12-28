<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Google\Client;
use Google\Service\Drive;
use App\Models\GoogleDriveToken;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoogleDriveController extends Controller
{
    protected function makeClient(): Client
    {
        $clientId = (string) config('services.google_drive.client_id', '');
        $clientSecret = (string) config('services.google_drive.client_secret', '');
        $redirect = (string) config('services.google_drive.redirect', '');

        if ($clientId === '' || $clientSecret === '' || $redirect === '') {
            abort(500, 'Google Drive is not configured. Set GOOGLE_DRIVE_CLIENT_ID, GOOGLE_DRIVE_CLIENT_SECRET, and GOOGLE_DRIVE_REDIRECT in .env.');
        }

        $client = new Client();
        $client->setClientId($clientId);
        $client->setClientSecret($clientSecret);
        $client->setRedirectUri($redirect);
        $client->addScope(Drive::DRIVE_FILE);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        return $client;
    }

    public function redirectToGoogle(Request $request)
    {
        try {
            $client = $this->makeClient();
            $state = Str::random(40);
            session(['google_oauth_state' => $state]);
            $client->setState($state);

            return redirect()->away($client->createAuthUrl());
        } catch (\Throwable $e) {
            Log::error('Google Drive auth redirect failed', ['error' => $e->getMessage()]);
            return response('Google Drive connection failed: ' . $e->getMessage(), 500);
        }
    }

    public function handleCallback(Request $request)
    {
        try {
            $state = (string) $request->get('state', '');
            $savedState = (string) session('google_oauth_state', '');

            if ($state === '' || $savedState === '' || !hash_equals($savedState, $state)) {
                return response()->json(['error' => 'Invalid OAuth state security validation.'], 403);
            }

            if (!$request->has('code')) {
                return response('Authentication failed: missing code.', 400);
            }

            $client = $this->makeClient();
            $token = $client->fetchAccessTokenWithAuthCode((string) $request->get('code'));

            if (isset($token['error'])) {
                Log::warning('Google Drive OAuth token error', ['error' => $token['error']]);
                return response('Authentication failed: ' . ($token['error_description'] ?? $token['error']), 400);
            }

            $tokenRecord = GoogleDriveToken::query()->first() ?? new GoogleDriveToken();
            $tokenRecord->access_token = $token['access_token'] ?? null;
            $tokenRecord->refresh_token = $token['refresh_token'] ?? $tokenRecord->refresh_token;
            $tokenRecord->expires_in = $token['expires_in'] ?? null;
            $tokenRecord->expires_at = now()->addSeconds((int) ($token['expires_in'] ?? 0));
            $tokenRecord->save();

            session()->forget('google_oauth_state');

            return redirect('/settings/backups?google=connected');
        } catch (\Throwable $e) {
            Log::error('Google Drive auth callback failed', ['error' => $e->getMessage()]);
            return response('Google Drive callback failed: ' . $e->getMessage(), 500);
        }
    }
}
