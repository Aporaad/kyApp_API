<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Models\UserDevice;
use App\Support\OracleError;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NotificationDeviceController extends Controller
{
    /**
     * عدد محاولات تسجيل الجهاز عند تصادم مفتاح فريد متزامن
     * Number of registration attempts on a concurrent unique-key collision
     */
    private const REGISTER_ATTEMPTS = 3;

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_token' => ['required', 'string', 'size:64'],
            'fcm_token' => ['required', 'string', 'max:512'],
            'platform' => ['required', 'in:android,ios'],
            'device_name' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = (int) $request->user()->getAttribute('USER_ID');

        $attempts = 0;

        while (true) {
            try {
                $this->persistRegistration($data, $userId);

                break;
            } catch (QueryException $e) {
                // تصادم متزامن على فهرس فريد: `IX_APP_USER_DEV_FCM` (أو `UK_APP_USER_DEV_TOKEN`).
                // نعيد المعاملة كاملة فيمرّ التصادم الثاني على مسار التحديث لا الإدراج.
                // A concurrent unique-index collision: `IX_APP_USER_DEV_FCM` (or
                // `UK_APP_USER_DEV_TOKEN`). Retry the whole transaction so the second pass
                // takes the update path instead of inserting again.
                if (! OracleError::isUniqueViolation($e)) {
                    throw $e;
                }

                if ($attempts >= self::REGISTER_ATTEMPTS - 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'تعارض في تسجيل الجهاز، يرجى إعادة المحاولة / Device registration conflict, please retry.',
                    ], 409);
                }

                $attempts++;
                usleep(50_000 * $attempts);
            }
        }

        return response()->json(['success' => true, 'message' => 'Device registered', 'data' => ['registered' => true]]);
    }

    /**
     * حفظ/تحديث صف الجهاز في معاملة واحدة
     * Create or update the device row in one transaction.
     *
     * @param  array<string, mixed>  $data
     */
    private function persistRegistration(array $data, int $userId): void
    {
        DB::connection('oracle')->transaction(function () use ($data, $userId): void {
            // FCM permits one active owner per registration token: clear the token from every
            // row that holds it — another account, or an older device row of the same user —
            // before writing it, so IX_APP_USER_DEV_FCM can never collide.
            UserDevice::query()
                ->where('FCM_TOKEN', $data['fcm_token'])
                ->update(['FCM_TOKEN' => null]);

            $deviceQuery = UserDevice::query()
                ->where('USER_ID', $userId)
                ->where('DEVICE_TOKEN', $data['device_token']);

            if ($deviceQuery->exists()) {
                $deviceQuery->update([
                    'FCM_TOKEN' => $data['fcm_token'],
                    'PLATFORM' => $data['platform'],
                    'DEVICE_NAME' => $data['device_name'] ?? null,
                    'IS_ACTIVATED' => 1,
                    'NOTIF_ENABLED' => 1,
                    'LAST_SEEN_AT' => now(),
                ]);

                return;
            }

            UserDevice::query()->create([
                'USER_ID' => $userId,
                'DEVICE_TOKEN' => $data['device_token'],
                'FCM_TOKEN' => $data['fcm_token'],
                'PLATFORM' => $data['platform'],
                'DEVICE_NAME' => $data['device_name'] ?? null,
                'IS_ACTIVATED' => 1,
                'BIOMETRIC_ENABLED' => 0,
                'NOTIF_ENABLED' => 1,
                'LAST_SEEN_AT' => now(),
            ]);
        });
    }

    public function unregister(Request $request): JsonResponse
    {
        $data = $request->validate(['device_token' => ['required', 'string', 'size:64']]);
        UserDevice::query()->where('USER_ID', (int) $request->user()->getAttribute('USER_ID'))
            ->where('DEVICE_TOKEN', $data['device_token'])->update(['FCM_TOKEN' => null]);

        return response()->json(['success' => true, 'message' => 'Device push token removed', 'data' => ['unregistered' => true]]);
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_token' => ['required', 'string', 'size:64'],
            'enabled' => ['required', 'boolean'],
        ]);
        $updated = UserDevice::query()->where('USER_ID', (int) $request->user()->getAttribute('USER_ID'))
            ->where('DEVICE_TOKEN', $data['device_token'])->update(['NOTIF_ENABLED' => $data['enabled'] ? 1 : 0]);
        if ($updated === 0) {
            throw ValidationException::withMessages(['device_token' => 'Device is not registered to this user.']);
        }

        return response()->json(['success' => true, 'message' => 'Notification settings updated', 'data' => ['enabled' => (bool) $data['enabled']]]);
    }
}
