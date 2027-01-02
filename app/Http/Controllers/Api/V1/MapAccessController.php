<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\MapAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Authorization oracle for the self-hosted TileServer GL map at Nginx,
 * plus admin controls for limits, revocation, and abuse telemetry.
 */
class MapAccessController extends Controller
{
    public function authorize(Request $request, MapAccessService $access): JsonResponse
    {
        $token = $request->query('mt');
        if (! is_string($token) || $token === '') {
            $token = $request->header('X-Map-Access-Token');
        }

        $ip = $this->clientIp($request);
        $result = $access->authorize(is_string($token) ? $token : null, $ip);
        $kind = $this->kindFor($request);

        if (! ($result['ok'] ?? false)) {
            $access->recordTelemetry([
                'status' => (int) ($result['status'] ?? 401),
                'reason' => (string) ($result['reason'] ?? 'denied'),
                'ip' => $ip,
                'subject' => (string) ($result['subject'] ?? ''),
                'kind' => $kind,
                'path' => (string) $request->path(),
            ]);
        }

        $headers = [
            'Cache-Control' => 'no-store, private',
            'X-Map-Reason' => (string) ($result['reason'] ?? 'ok'),
        ];
        if (isset($result['subject'])) {
            $headers['X-Map-Subject'] = (string) $result['subject'];
        }
        if (isset($result['retry_after'])) {
            $headers['Retry-After'] = (string) $result['retry_after'];
        }

        return response()->json(
            $result['ok'] ? ['ok' => true] : ['ok' => false, 'reason' => $result['reason'] ?? 'denied'],
            (int) ($result['status'] ?? 401),
            $headers,
        );
    }

    public function driverToken(Request $request, MapAccessService $access): JsonResponse
    {
        /** @var \App\Models\Driver $driver */
        $driver = $request->attributes->get('driver');
        $issued = $access->issueForDriver($driver);

        if ($issued === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Self-hosted map access is unavailable.',
            ], 403);
        }

        return response()->json($issued, 200, ['Cache-Control' => 'no-store, private']);
    }

    public function staffToken(Request $request, MapAccessService $access): JsonResponse
    {
        $issued = $access->issueForStaff($request->user());

        if ($issued === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Self-hosted map access is unavailable.',
            ], 403);
        }

        return response()->json($issued, 200, ['Cache-Control' => 'no-store, private']);
    }

    public function settings(MapAccessService $access): JsonResponse
    {
        return response()->json($access->settings());
    }

    public function updateSettings(Request $request, MapAccessService $access): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'ip_rps' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'ip_burst' => ['sometimes', 'integer', 'min:1', 'max:2000'],
            'subject_rps' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'subject_burst' => ['sometimes', 'integer', 'min:1', 'max:2000'],
            'token_ttl_seconds' => ['sometimes', 'integer', 'min:60', 'max:3600'],
        ]);

        $settings = $access->updateSettings($data);
        $this->audit($request, 'settings.map_security_updated', 'Map security limits: '.json_encode($settings));

        return response()->json($settings);
    }

    public function stats(Request $request, MapAccessService $access): JsonResponse
    {
        $hours = (int) $request->query('hours', 24);

        return response()->json($access->stats($hours));
    }

    public function revoke(Request $request, MapAccessService $access): JsonResponse
    {
        $data = $request->validate(['subject' => ['required', 'string', 'max:80']]);
        $access->revokeSubject($data['subject']);
        $this->audit($request, 'map_security.access_revoked', 'Revoked map subject '.$data['subject']);

        return response()->json(['ok' => true, 'subject' => $data['subject']]);
    }

    public function restore(Request $request, MapAccessService $access): JsonResponse
    {
        $data = $request->validate(['subject' => ['required', 'string', 'max:80']]);
        $access->restoreSubject($data['subject']);
        $this->audit($request, 'map_security.access_restored', 'Restored map subject '.$data['subject']);

        return response()->json(['ok' => true, 'subject' => $data['subject']]);
    }

    public function rotateEpoch(Request $request, MapAccessService $access): JsonResponse
    {
        $epoch = $access->rotateEpoch();
        $this->audit($request, 'map_security.epoch_rotated', 'Rotated global map token epoch to '.$epoch);

        return response()->json(['ok' => true, 'epoch' => $epoch]);
    }

    public function telemetry(Request $request, MapAccessService $access): JsonResponse
    {
        $secret = (string) config('map_security.telemetry_secret', '');
        $provided = (string) $request->header('X-Map-Telemetry-Secret', '');
        if ($secret === '' || ! hash_equals($secret, $provided)) {
            return response()->json(['ok' => false], 403);
        }

        $entries = $request->input('batch');
        if (! is_array($entries)) {
            $entries = [$request->all()];
        }

        $accepted = 0;
        foreach (array_slice($entries, 0, 200) as $entry) {
            if (is_array($entry) && $access->recordTelemetry($entry)) {
                $accepted++;
            }
        }

        return response()->json(['ok' => true, 'accepted' => $accepted]);
    }

    private function clientIp(Request $request): string
    {
        // Cloudflare sets CF-Connecting-IP on the legitimate edge hop; only trust
        // it when the request came from Cloudflare's edge or the local proxy.
        $remote = (string) $request->ip();
        $cf = (string) $request->header('CF-Connecting-IP', '');

        return $cf !== '' && (str_starts_with($remote, '127.') || str_starts_with($remote, '::1') || $this->isCloudflareIp($remote))
            ? substr($cf, 0, 64)
            : substr($remote, 0, 64);
    }

    private function isCloudflareIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            $ranges = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '172.64.0.0/13', '131.0.72.0/22'];
            $addr = unpack('N', $packed)[1];
            foreach ($ranges as $cidr) {
                [$net, $bits] = explode('/', $cidr);
                $mask = $bits === 0 ? 0 : (~0 << (32 - (int) $bits)) & 0xffffffff;
                if (($addr & $mask) === (ip2long($net) & $mask)) {
                    return true;
                }
            }

            return false;
        }

        if (strlen($packed) === 16) {
            foreach (['2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'] as $cidr) {
                [$net, $bits] = explode('/', $cidr);
                $netPacked = @inet_pton($net);
                if ($netPacked === false || strlen($netPacked) !== 16) {
                    continue;
                }
                $bytes = (int) floor((int) $bits / 8);
                $rem = (int) $bits % 8;
                if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($netPacked, 0, $bytes)) {
                    continue;
                }
                if ($rem === 0 || (ord($packed[$bytes]) >> (8 - $rem)) === (ord($netPacked[$bytes]) >> (8 - $rem))) {
                    return true;
                }
            }
        }

        return false;
    }

    private function kindFor(Request $request): string
    {
        $path = $request->path();

        if (str_contains($path, 'data.json')) {
            return 'metadata';
        }
        if (str_contains($path, '/styles/')) {
            return 'style';
        }

        return 'tile';
    }

    private function audit(Request $request, string $action, string $details): void
    {
        try {
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $request->user()?->company_id,
                'actor_name' => $request->user()?->name ?? 'Admin',
                'actor_role' => $request->user()?->role ?? 'super_admin',
                'action' => $action,
                'resource' => 'map_security',
                'details' => $details,
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            // Settings and revocation must succeed even when audit storage is down.
        }
    }
}
