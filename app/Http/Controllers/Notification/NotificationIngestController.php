<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Models\UserDevice;
use App\Support\ArabicEncoding;
use App\Support\Notifications\FcmSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class NotificationIngestController extends Controller
{
    public function __construct(private readonly FcmSender $sender) {}

    public function ingest(Request $request): JsonResponse
    {
        $expected = (string) config('notifications.ingest_token');
        $provided = (string) $request->header('X-Notification-Ingest-Token', '');
        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized', 'errors' => ['token' => 'Invalid ingest token']], 401);
        }

        $validator = Validator::make($request->all(), [
            'notifications' => ['required', 'array', 'min:1', 'max:50'],
            'notifications.*.notif_id' => ['required', 'integer', 'min:1'],
            // Oracle serializes a NULL target as 0; it is a valid non-recipient generic row.
            'notifications.*.user_id' => ['nullable', 'integer', 'min:0'],
            'notifications.*.title' => ['nullable', 'string', 'max:200'],
            'notifications.*.body' => ['nullable', 'string', 'max:1000'],
            'notifications.*.event_type' => ['required', 'string', 'max:30'],
            'notifications.*.ref_type' => ['nullable', 'string', 'max:30'],
            'notifications.*.ref_id' => ['nullable', 'integer'],
            'notifications.*.created_on' => ['nullable', 'string', 'max:30'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Invalid notification batch', 'errors' => $validator->errors()], 422);
        }

        $results = [];
        foreach ($request->input('notifications') as $item) {
            $notifId = (int) $item['notif_id'];
            if (DB::table('APP_NOTIFICATIONS_ARCHIVE')->where('NOTIF_ID', $notifId)->exists()) {
                $results[] = ['notif_id' => $notifId, 'fcm_msg_id' => null, 'sent' => 0, 'failed' => 0, 'already_archived' => true];
                continue;
            }
            $title = (string) ArabicEncoding::cleanData($item['title'] ?? 'إشعار جديد');
            $body = (string) ArabicEncoding::cleanData($item['body'] ?? '');
            $devices = UserDevice::query()
                ->where('USER_ID', (int) ($item['user_id'] ?? 0))
                ->where('IS_ACTIVATED', 1)
                ->where('NOTIF_ENABLED', 1)
                ->whereNotNull('FCM_TOKEN')
                ->orderByDesc('LAST_SEEN_AT')
                ->orderByDesc('DEVICE_ID')
                ->limit(1)
                ->get();
            $sent = 0;
            $errors = [];
            $messageIds = [];
            foreach ($devices as $device) {
                $token = (string) ($device->getAttribute('FCM_TOKEN') ?? $device->getAttribute('fcm_token') ?? '');
                if ($token === '') {
                    continue;
                }
                $result = $this->sender->send($token, $title, $body, [
                    'notif_id' => (string) $item['notif_id'],
                    'event_type' => (string) $item['event_type'],
                    'ref_type' => (string) ($item['ref_type'] ?? ''),
                    'ref_id' => (string) ($item['ref_id'] ?? ''),
                ]);
                if ($result['sent']) {
                    $sent++;
                    if ($result['msg_id']) {
                        $messageIds[] = $result['msg_id'];
                    }
                } else {
                    $errors[] = (string) ($result['error'] ?? 'FCM send failed');
                    if ($result['unregistered']) {
                        $device->setAttribute('FCM_TOKEN', null);
                        $device->save();
                    }
                }
            }
            $results[] = ['notif_id' => (int) $item['notif_id'], 'fcm_msg_id' => $messageIds[0] ?? null, 'sent' => $sent, 'failed' => count($errors)];
            if ($errors !== []) {
                Log::warning('Notification delivery partially failed', ['notif_id' => $item['notif_id'], 'errors' => $errors]);
            }
        }

        $hasFailures = collect($results)->contains(
            fn (array $row): bool => $row['sent'] === 0 && $row['failed'] > 0
        );

        return response()->json([
            'success' => ! $hasFailures,
            'message' => $hasFailures ? 'One or more notifications failed' : 'Notifications accepted',
            'results' => $results,
        ], $hasFailures ? 503 : 200);
    }
}
