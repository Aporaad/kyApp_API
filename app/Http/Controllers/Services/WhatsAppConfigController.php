<?php

namespace App\Http\Controllers\Services;

use App\Support\ActivityLogger;
use App\Support\WhatsAppConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * إعدادات خدمة واتساب — قراءة وتحديث مفاتيح ACCOUNTS.W_MSG_CONFIG
 * WhatsApp service settings — read and update the ACCOUNTS.W_MSG_CONFIG keys.
 *
 * كل تعديل ناجح يُسجَّل في APP_USER_ACTIVITY بحدث whatsapp_config.update، والفشل عند 422
 * يُسجَّل بحالة failed مع سبب الرفض. لا تسجيل عند عدم تغيّر أي قيمة.
 * Every successful change logs whatsapp_config.update to APP_USER_ACTIVITY; a 422 refusal logs
 * status failed with the reason. A save with no actual change logs nothing.
 */
class WhatsAppConfigController extends ServiceBaseController
{
    public function __construct(
        private readonly ActivityLogger $activity,
        private readonly WhatsAppConfig $config,
    ) {}

    public function show(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->config->all(),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في جلب إعدادات واتساب', $e);
        }
    }

    public function update(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'changes' => ['required', 'array', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'بيانات إعدادات واتساب غير صالحة / Invalid WhatsApp settings payload.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        /** @var array<string, mixed> $changes */
        $changes = (array) $request->input('changes', []);
        $checked = $this->config->validateChanges($changes);

        if ($checked['errors'] !== []) {
            $this->activity->failed('whatsapp_config.update', [
                'user_id' => $request->user()?->getAttribute('USER_ID'),
                'module_code' => 'whatsapp',
                'entity_type' => 'W_MSG_CONFIG',
                'entity_id' => implode(',', array_keys($checked['errors'])),
                'description_ar' => 'رفض تعديل إعدادات واتساب: '.implode('، ', array_map(
                    static fn (array $messages): string => (string) ($messages[0] ?? ''),
                    $checked['errors']
                )),
            ], $request);

            return response()->json([
                'success' => false,
                'message' => 'قيم إعدادات واتساب غير صالحة / Invalid WhatsApp setting values.',
                'errors' => $checked['errors'],
            ], 422);
        }

        try {
            $changed = $this->config->update($checked['normalized']);

            if ($changed !== []) {
                $summary = implode('، ', array_map(
                    static fn (array $c): string => "{$c['key']} {$c['old']}→{$c['new']}",
                    $changed
                ));

                $this->activity->success('whatsapp_config.update', [
                    'user_id' => $request->user()?->getAttribute('USER_ID'),
                    'module_code' => 'whatsapp',
                    'entity_type' => 'W_MSG_CONFIG',
                    'entity_id' => implode(',', array_column($changed, 'key')),
                    'description_ar' => 'تعديل إعدادات واتساب: '.$summary,
                ], $request);
            }

            return response()->json([
                'success' => true,
                'message' => $changed === []
                    ? 'لا توجد تغييرات لحفظها / No changes to save.'
                    : 'تم حفظ إعدادات واتساب / WhatsApp settings saved.',
                'data' => $this->config->all(),
                'changed' => $changed,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في حفظ إعدادات واتساب', $e);
        }
    }
}
