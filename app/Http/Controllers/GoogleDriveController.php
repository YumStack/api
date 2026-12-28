<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Google\Client;
use Google\Service\Drive;
use App\Models\GoogleDriveToken;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

class GoogleDriveController extends Controller
{
    protected $client;

    public function __construct()
    {
        $this->client = new Client();
        $this->client->setClientId(Config::get('services.google_drive.client_id'));
        $this->client->setClientSecret(Config::get('services.google_drive.client_secret'));
        $this->client->setRedirectUri(Config::get('services.google_drive.redirect'));
        $this->client->addScope(Drive::DRIVE_FILE);
        $this->client->setAccessType('offline');
        $this->client->setPrompt('consent');
    }

    public function redirectToGoogle(Request $request)
    {
        $state = Str::random(40);
        session(['google_oauth_state' => $state]);
        $this->client->setState($state);

        $authUrl = $this->client->createAuthUrl();
        return redirect()->away($authUrl);
    }

    public function handleCallback(Request $request)
    {
        $state = $request->get('state');
        $savedState = session('google_oauth_state');

        if (!$state || !$savedState || $state !== $savedState) {
            return response()->json(['error' => 'Invalid OAuth state security validation.'], 403);
        }

        if ($request->has('code')) {
            $token = $this->client->fetchAccessTokenWithAuthCode($request->get('code'));

            if (!isset($token['error'])) {
                $tokenRecord = GoogleDriveToken::firstOrNew([]);
                $tokenRecord->access_token = $token['access_token'];
                $tokenRecord->refresh_token = $token['refresh_token'] ?? $tokenRecord->refresh_token;
                $tokenRecord->expires_in = $token['expires_in'];
                $tokenRecord->expires_at = now()->addSeconds($token['expires_in']);
                $tokenRecord->save();

                return "Google Drive connected successfully! You can close this window.";
            }
        }
        return "Authentication failed.", 400;
    }
}
