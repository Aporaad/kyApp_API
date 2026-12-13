<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Models\UserDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NotificationDeviceController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_token' => ['required', 'string', 'size:64'],
            'fcm_token' => ['required', 'string', 'max:512'],
            'platform' => ['required', 'in:android,ios'],
            'device_name' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = (int) $request->user()->getAttribute('USER_ID');

        DB::connection('oracle')->transaction(function () use ($data, $userId): void {
            // FCM permits one active owner per registration token: logging into a shared device
            // transfers its push token away from the previous account without deleting biometrics.
            UserDevice::query()->where('FCM_TOKEN', $data['fcm_token'])
                ->where('USER_ID', '!=', $userId)->update(['FCM_TOKEN' => null]);

            $device = UserDevice::query()->where('USER_ID', $userId)
                ->where('DEVICE_TOKEN', $data['device_token'])->first();
            if ($device) {
                $device->setAttribute('FCM_TOKEN', $data['fcm_token']);
                $device->setAttribute('PLATFORM', $data['platform']);
                $device->setAttribute('DEVICE_NAME', $data['device_name'] ?? null);
                $device->setAttribute('IS_ACTIVATED', 1);
                $device->setAttribute('NOTIF_ENABLED', 1);
                $device->setAttribute('LAST_SEEN_AT', now());
                $device->save();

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

        return response()->json(['success' => true, 'message' => 'Device registered', 'data' => ['registered' => true]]);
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
