<?php

namespace App\Http\Controllers;

use App\Models\GoogleDriveToken;
use Google\Client;
use Google\Service\Drive;
use Google\Service\Oauth2;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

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
        $client->addScope(Oauth2::USERINFO_EMAIL);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        return $client;
    }

    public function redirectToGoogle(Request $request)
    {
        try {
            $client = $this->makeClient();
            $state = Str::random(40);
            $request->session()->put('google_oauth_state', $state);
            $client->setState($state);

            return redirect()->away($client->createAuthUrl());
        } catch (Throwable $e) {
            Log::error('Google Drive auth redirect failed', ['error' => $e->getMessage()]);

            return response('Google Drive connection failed: ' . $e->getMessage(), 500);
        }
    }

    public function handleCallback(Request $request)
    {
        try {
            $state = (string) $request->get('state', '');
            $savedState = (string) $request->session()->get('google_oauth_state', '');

            if ($state === '' || $savedState === '' || ! hash_equals($savedState, $state)) {
                return response()->json(['error' => 'Invalid OAuth state security validation. Please reconnect Google Drive.'], 403);
            }

            if ($request->has('error')) {
                return response('Google Drive connection cancelled: ' . (string) $request->get('error'), 400);
            }

            if (! $request->has('code')) {
                return response('Authentication failed: missing authorization code.', 400);
            }

            if (! Schema::hasTable('google_drive_tokens')) {
                return response('Google Drive sign-in completed, but the backup tables are missing. Run "php artisan migrate --force" on the server, then reconnect Google Drive.', 500);
            }

            $client = $this->makeClient();
            $token = $client->fetchAccessTokenWithAuthCode((string) $request->get('code'));

            if (isset($token['error'])) {
                Log::warning('Google Drive OAuth token error', ['error' => $token['error']]);

                return response('Authentication failed: ' . ($token['error_description'] ?? $token['error']), 400);
            }

            $email = null;
            try {
                $oauth2 = new Oauth2($client);
                $email = $oauth2->userinfo->get()->getEmail();
            } catch (Throwable $e) {
                Log::info('Google Drive account email lookup skipped', ['error' => $e->getMessage()]);
            }

            $existing = GoogleDriveToken::query()->latest()->first();
            $tokenRecord = $existing ?? new GoogleDriveToken();
            $tokenRecord->access_token = (string) ($token['access_token'] ?? '');
            $tokenRecord->refresh_token = ! empty($token['refresh_token'])
                ? (string) $token['refresh_token']
                : $tokenRecord->refresh_token;
            $tokenRecord->expires_in = (int) ($token['expires_in'] ?? 3600);
            $tokenRecord->expires_at = now()->addSeconds($tokenRecord->expires_in);
            if ($email) {
                $tokenRecord->account_email = $email;
            }
            $tokenRecord->save();

            $request->session()->forget('google_oauth_state');

            if (! $tokenRecord->refresh_token) {
                return redirect('/settings/backups?google=reconnect')
                    ->with('google_error', 'Google did not return a refresh token. Please disconnect the app in your Google account and reconnect.');
            }

            return redirect('/settings/backups?google=connected');
        } catch (Throwable $e) {
            Log::error('Google Drive auth callback failed', ['error' => $e->getMessage()]);

            return response('Google Drive callback failed: ' . $e->getMessage(), 500);
        }
    }
}
