<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotificationJob;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\DriverNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = NotificationCampaign::query()->orderByDesc('created_at');

        if ($tenantId = $this->tenantId($request)) {
            $query->where('company_id', $tenantId);
        }

        return response()->json([
            'data' => $query->get()->map(fn (NotificationCampaign $campaign) => $campaign->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:190'],
            'message' => ['required', 'string', 'max:2000'],
            'audience' => ['required', 'string', 'max:50'],
            'channel' => ['required', 'string', 'max:50'],
            'recipientCount' => ['sometimes', 'integer'],
            'test' => ['sometimes', 'boolean'],
        ]);

        $test = (bool) ($data['test'] ?? false);
        $audience = strtolower((string) $data['audience']);
        $companyId = $this->tenantId($request) ?? $request->user()->company_id;

        $driverQuery = Driver::query();
        if ($companyId) $driverQuery->where('company_id', $companyId);
        if ($test) $driverQuery->limit(1);

        $drivers = $driverQuery->get(['id', 'company_id', 'name']);
        $targetDrivers = $this->targetsDrivers($audience);

        $recipientCount = 0;
        $driversWithTokens = 0;
        $pushAccepted = 0;
        $pushFailed = 0;
        $pushSkipped = 0;
        $pushErrors = [];

        $fcm = app(\App\Services\FcmService::class);
        $fcmDiagnostic = $fcm->diagnose();

        if ($targetDrivers) {
            foreach ($drivers as $driver) {
                $recipientCount++;
                DriverNotification::create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $driver->company_id ?: $companyId,
                    'driver_id' => $driver->id,
                    'title' => $data['title'],
                    'body' => $data['message'],
                    'type' => 'info',
                    'category' => 'admin',
                    'data' => ['type' => 'admin_broadcast', 'audience' => $audience, 'screen' => 'notifications'],
                    'read' => false,
                ]);

                $hasToken = DeviceToken::where('owner_type', 'driver')->where('owner_id', $driver->id)->whereNotNull('token')->exists();
                if (!$hasToken) {
                    continue;
                }

                $driversWithTokens++;
                $job = new SendPushNotificationJob(
                    'driver',
                    (string) $driver->id,
                    (string) $data['title'],
                    (string) $data['message'],
                    [
                        'type' => 'admin_broadcast',
                        'screen' => 'notifications',
                        'audience' => $audience,
                    ]
                );

                // Send synchronously for reliability on cPanel/shared hosting (no queue worker needed).
                $result = $job->handle($fcm);
                if (is_array($result)) {
                    $pushAccepted += (int) ($result['sent'] ?? 0);
                    $pushFailed += (int) ($result['failed'] ?? 0);
                    $pushSkipped += (int) ($result['skipped'] ?? 0);
                    foreach (($result['results'] ?? []) as $item) {
                        if (is_array($item) && !($item['ok'] ?? false) && !empty($item['message'])) {
                            $pushErrors[] = (string) $item['message'];
                        }
                    }
                }
            }
        }

        $campaignId = 'not_'.now()->getTimestampMs();
        $campaignPayload = [
            'id' => $campaignId,
            'company_id' => $companyId,
            'title' => $data['title'],
            'message' => $data['message'],
            'audience' => $data['audience'],
            'channel' => $data['channel'],
            'recipient_count' => $recipientCount > 0 ? $recipientCount : (int) ($data['recipientCount'] ?? 0),
            'status' => $test ? 'test_sent' : 'sent',
            'sent_at' => now(),
        ];

        try {
            $campaign = NotificationCampaign::create($campaignPayload);
            $payload = $campaign->toApiArray();
        } catch (\Throwable $e) {
            // Keep broadcast/test-send working even if campaign table is missing on server.
            \Illuminate\Support\Facades\Log::warning('NotificationCampaign create failed', ['error' => $e->getMessage()]);
            $payload = [
                'id' => $campaignId,
                'companyId' => $companyId,
                'title' => $data['title'],
                'message' => $data['message'],
                'audience' => $data['audience'],
                'channel' => $data['channel'],
                'recipientCount' => $recipientCount > 0 ? $recipientCount : (int) ($data['recipientCount'] ?? 0),
                'status' => $test ? 'test_sent' : 'sent',
                'sentAt' => now()->toISOString(),
            ];
        }

        $fcmConfigured = (bool) ($fcmDiagnostic['configured'] ?? false);
        $pushErrors = array_values(array_unique(array_filter($pushErrors)));
        $fcmMessage = (string) ($fcmDiagnostic['message'] ?? '');

        if (!$targetDrivers) {
            $fcmMessage = 'No driver audience selected.';
        } elseif ($recipientCount === 0) {
            $fcmMessage = 'No drivers matched this notification.';
        } elseif ($driversWithTokens === 0) {
            $fcmMessage = 'Driver selected, but no registered device token was found for the selected driver(s).';
        } elseif ($pushAccepted > 0 && $pushFailed === 0) {
            $fcmMessage = 'Firebase accepted the notification for delivery. Device delivery depends on the device being online, notification permissions, and Android background restrictions.';
        } elseif ($pushAccepted > 0 && $pushFailed > 0) {
            $fcmMessage = 'Firebase accepted some notifications, but some requests failed.';
        } elseif ($pushFailed > 0 && !empty($pushErrors)) {
            $fcmMessage = $pushErrors[0];
        } elseif (!$fcmConfigured) {
            $fcmMessage = (string) ($fcmDiagnostic['message'] ?? 'Firebase is not configured on the server.');
        }

        $meta = [
            'targetedDrivers' => $recipientCount,
            'driversWithTokens' => $driversWithTokens,
            'pushAcceptedByFirebase' => $pushAccepted,
            'pushFailed' => $pushFailed,
            'pushSkipped' => $pushSkipped,
            'fcmConfigured' => $fcmConfigured,
            'fcmReason' => $fcmDiagnostic['reason'] ?? null,
            'fcmMessage' => $fcmMessage,
            'fcmErrors' => $pushErrors,
            'test' => $test,
        ];
        $payload['meta'] = $meta;

        return response()->json([
            'data' => $payload,
            'meta' => $meta,
        ], 201);
    }

    public function testSend(Request $request): JsonResponse
    {
        $request->merge(['test' => true]);
        return $this->store($request);
    }

    public function templates(): JsonResponse
    {
        return response()->json([
            'data' => NotificationTemplate::query()
                ->orderBy('name')
                ->get()
                ->map(fn (NotificationTemplate $template) => $template->toApiArray()),
        ]);
    }

    private function targetsDrivers(string $audience): bool
    {
        return in_array($audience, ['all', 'drivers', 'all_drivers', 'all drivers', 'driver'], true);
    }
}
