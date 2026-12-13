<?php

namespace App\Support\Notifications;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Laravel\Firebase\Facades\Firebase;
use Throwable;

/**
 * غلاف إرسال إشعارات FCM (HTTP v1) — جسر واحد بين Laravel وFirebase.
 * FCM HTTP v1 sender — the single bridge between Laravel and Firebase.
 *
 * يعتمد `kreait/laravel-firebase` إن كان مثبتاً، وإلا يرسل عبر HTTP v1 مباشرة
 * باستخدام OAuth2 لحساب خدمة Google (مفاتيح `FIREBASE_CREDENTIALS` في `.env` فقط).
 * Uses kreait/laravel-firebase when installed; otherwise talks to FCM HTTP v1
 * directly with an OAuth2 service-account assertion (credentials from `.env` only).
 *
 * يكتشف توكن الجهاز المرفوض `UNREGISTERED` فيعطّله على مستوى المتحكم.
 * Detects the `UNREGISTERED` rejection so the controller can disable the device row.
 */
class FcmSender
{
    /**
     * إرسال إشعار واحد إلى توكن جهاز.
     * Send one notification to one device token.
     *
     * @param  array<string, mixed>  $data  حقول التنقل: event_type/ref_type/ref_id
     * @return array{sent: bool, msg_id: ?string, unregistered: bool, error: ?string}
     */
    public function send(string $token, string $title, string $body, array $data = []): array
    {
        try {
            if (class_exists(Firebase::class)) {
                return $this->sendViaKreait($token, $title, $body, $data);
            }

            return $this->sendViaHttpV1($token, $title, $body, $data);
        } catch (Throwable $e) {
            Log::warning('FCM send failed', ['error' => $e->getMessage()]);

            return ['sent' => false, 'msg_id' => null, 'unregistered' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{sent: bool, msg_id: ?string, unregistered: bool, error: ?string}
     */
    private function sendViaKreait(string $token, string $title, string $body, array $data): array
    {
        $messaging = Firebase::messaging();

        $message = CloudMessage::withTarget('token', $token)
            ->withNotification(['title' => $title, 'body' => $body])
            ->withData($data)
            ->withHighestPossiblePriority();

        $result = $messaging->send($message);

        return ['sent' => true, 'msg_id' => is_string($result) ? $result : null, 'unregistered' => false, 'error' => null];
    }

    /**
     * مسار HTTP v1 المباشر: OAuth2 من حساب الخدمة ثم POST إلى fcm.googleapis.com.
     * Direct HTTP v1 path: OAuth2 from the service account, then POST to fcm.googleapis.com.
     *
     * @param  array<string, mixed>  $data
     * @return array{sent: bool, msg_id: ?string, unregistered: bool, error: ?string}
     */
    private function sendViaHttpV1(string $token, string $title, string $body, array $data): array
    {
        $credentialsPath = (string) config('notifications.firebase_credentials', env('FIREBASE_CREDENTIALS', ''));
        if ($credentialsPath === '' || ! is_file($credentialsPath)) {
            return ['sent' => false, 'msg_id' => null, 'unregistered' => false, 'error' => 'FIREBASE_CREDENTIALS not configured'];
        }

        $credentials = json_decode((string) file_get_contents($credentialsPath), true);
        $projectId = is_array($credentials) ? ($credentials['project_id'] ?? null) : null;
        $accessToken = $this->oauthToken($credentials);
        if (! $projectId || ! $accessToken) {
            return ['sent' => false, 'msg_id' => null, 'unregistered' => false, 'error' => 'Invalid FIREBASE_CREDENTIALS'];
        }

        $response = Http::withToken($accessToken)
            ->timeout((int) config('notifications.http_timeout', 10))
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => [
                    'token' => $token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => array_map(fn ($v) => (string) $v, $data),
                    'android' => [
                        'priority' => 'HIGH',
                        'notification' => [
                            'channel_id' => 'ky_notifications',
                            'color' => '#7C2D12',
                            'sound' => 'default',
                        ],
                    ],
                    'apns' => ['headers' => ['apns-priority' => '10']],
                ],
            ]);

        $json = $response->json() ?? [];

        if ($response->successful()) {
            return [
                'sent' => true,
                'msg_id' => $json['name'] ?? null,
                'unregistered' => false,
                'error' => null,
            ];
        }

        $error = $json['error']['status'] ?? ($json['error']['message'] ?? 'HTTP '.$response->status());

        return [
            'sent' => false,
            'msg_id' => null,
            // INVALID_ARGUMENT may be a malformed payload; only FCM's explicit UNREGISTERED
            // status proves that this installation token is no longer usable.
            'unregistered' => str_contains((string) $error, 'UNREGISTERED'),
            'error' => (string) $error,
        ];
    }

    /**
     * OAuth2 bearer من حساب الخدمة: JWT RS256 يُوقَّع بمفتاح الحساب مقابل oauth2.googleapis.com.
     * Service-account OAuth2 bearer: RS256 JWT swapped at oauth2.googleapis.com.
     */
    private function oauthToken(?array $credentials): ?string
    {
        if (! is_array($credentials)
            || ! isset($credentials['client_email'], $credentials['private_key'])) {
            return null;
        }

        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $b64 = fn (array $payload) => rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $signingInput = $b64($header).'.'.$b64($claims);

        $key = openssl_pkey_get_private($credentials['private_key']);
        if ($key === false) {
            return null;
        }

        openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256);

        $response = Http::asForm()->timeout((int) config('notifications.http_timeout', 10))
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $signingInput.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '='),
            ]);

        return is_array($response->json()) ? ($response->json()['access_token'] ?? null) : null;
    }
}
