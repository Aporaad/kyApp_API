<?php

namespace App\Http\Controllers\Services;

use App\Support\ActivityLogger;
use App\Support\PermissionResolver;
use App\Support\WhatsAppGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * إدارة مجموعات واتساب — CRUD وتفعيل/تعطيل على W_MSG_GROUP
 * WhatsApp group administration — CRUD and toggle on W_MSG_GROUP.
 */
class WhatsAppGroupController extends ServiceBaseController
{
    public function __construct(
        private readonly PermissionResolver $permissions,
        private readonly ActivityLogger $activity,
        private readonly WhatsAppGroup $groups,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'search' => ['nullable', 'string', 'max:200'],
            'active' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['seq', 'g_name', 'g_number', 'is_active'])],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'بيانات البحث غير صالحة / Invalid query parameters.',
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        try {
            [$page, $limit] = $this->pagination($request);
            $limit = min($limit, 200);
            $result = $this->groups->paginate(
                trim((string) $request->input('search', '')),
                $request->has('active') ? $request->boolean('active') : null,
                (string) $request->input('sort', 'seq'),
                (string) $request->input('dir', 'asc'),
                $page,
                $limit
            );

            return response()->json([
                'success' => true,
                'data' => $result['rows'],
                'meta' => $this->meta($result['total'], $result['page'], $result['limit']),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في جلب مجموعات واتساب', $e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $validator = $this->validator($request, true);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $data = $this->data($request);

        if (! $this->validNumber($data['g_number'])) {
            return $this->invalid(['g_number' => ['معرّف المجموعة غير صالح / Invalid group id.']]);
        }

        try {
            $group = $this->groups->create($data);

            $this->activity->success('whatsapp_group.create', [
                'user_id' => $request->user()?->getAttribute('USER_ID'),
                'module_code' => 'whatsapp',
                'entity_type' => 'W_MSG_GROUP',
                'entity_id' => $group['seq'] ?? null,
                'description_ar' => 'إضافة مجموعة واتساب #'.($group['seq'] ?? ''),
            ], $request);

            return response()->json([
                'success' => true,
                'message' => 'تمت إضافة المجموعة / Group created.',
                'data' => $group,
            ], 201);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في إضافة المجموعة', $e);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validator = $this->validator($request, false);
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->toArray());
        }

        $existing = $this->groups->find($id);
        if ($existing === null) {
            return $this->notFound($id);
        }

        $data = $this->data($request, $existing);

        if (! $this->validNumber($data['g_number'])) {
            return $this->invalid(['g_number' => ['معرّف المجموعة غير صالح / Invalid group id.']]);
        }

        try {
            $group = $this->groups->update($id, $data);
            if ($group === null) {
                return $this->notFound($id);
            }

            $this->activity->success('whatsapp_group.update', [
                'user_id' => $request->user()?->getAttribute('USER_ID'),
                'module_code' => 'whatsapp',
                'entity_type' => 'W_MSG_GROUP',
                'entity_id' => $id,
                'description_ar' => "تعديل مجموعة واتساب #{$id}",
            ], $request);

            return response()->json([
                'success' => true,
                'message' => 'تم تعديل المجموعة / Group updated.',
                'data' => $group,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في تعديل المجموعة', $e);
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            if ($this->groups->findRaw($id) === null) {
                return $this->notFound($id);
            }

            $this->groups->delete($id);

            $this->activity->success('whatsapp_group.delete', [
                'user_id' => $request->user()?->getAttribute('USER_ID'),
                'module_code' => 'whatsapp',
                'entity_type' => 'W_MSG_GROUP',
                'entity_id' => $id,
                'description_ar' => "حذف مجموعة واتساب #{$id}",
            ], $request);

            return response()->json(['success' => true, 'message' => 'تم حذف المجموعة / Group deleted.']);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في حذف المجموعة', $e);
        }
    }

    public function toggle(Request $request, int $id): JsonResponse
    {
        try {
            $group = $this->groups->toggle($id);
            if ($group === null) {
                return $this->notFound($id);
            }

            $this->activity->success('whatsapp_group.toggle', [
                'user_id' => $request->user()?->getAttribute('USER_ID'),
                'module_code' => 'whatsapp',
                'entity_type' => 'W_MSG_GROUP',
                'entity_id' => $id,
                'description_ar' => 'تغيير حالة مجموعة واتساب #'.$id.' إلى '.($group['is_active'] ? 'نشطة' : 'معطلة'),
            ], $request);

            return response()->json([
                'success' => true,
                'message' => $group['is_active'] ? 'تم تفعيل المجموعة / Group enabled.' : 'تم تعطيل المجموعة / Group disabled.',
                'data' => $group,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('خطأ في تغيير حالة المجموعة', $e);
        }
    }

    private function validator(Request $request, bool $creating): \Illuminate\Contracts\Validation\Validator
    {
        return Validator::make($request->all(), [
            'g_name' => [$creating ? 'required' : 'sometimes', 'string', 'max:100'],
            'g_number' => [$creating ? 'required' : 'sometimes', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:200'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $existing
     * @return array{g_name: string, g_number: string, code: ?string, note: ?string, is_active: int}
     */
    private function data(Request $request, ?array $existing = null): array
    {
        $gName = $request->has('g_name') ? trim((string) $request->input('g_name')) : (string) ($existing['g_name'] ?? '');
        $gNumber = $request->has('g_number')
            ? WhatsAppGroup::normalizeNumber((string) $request->input('g_number'))
            : (string) ($existing['g_number'] ?? '');
        $code = $request->has('code') ? trim((string) $request->input('code')) : (string) ($existing['code'] ?? '');
        $note = $request->has('note') ? trim((string) $request->input('note')) : (string) ($existing['note'] ?? '');

        return [
            'g_name' => $gName,
            'g_number' => $gNumber,
            'code' => $code !== '' ? $code : null,
            'note' => $note !== '' ? $note : null,
            'is_active' => $request->has('is_active')
                ? ($request->boolean('is_active') ? 1 : 0)
                : (int) ($existing['is_active'] ?? 1),
        ];
    }

    private function validNumber(string $number): bool
    {
        return $number !== '' && preg_match('/^[0-9A-Za-z._-]+$/', $number) === 1;
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     */
    private function invalid(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'بيانات المجموعة غير صالحة / Validation failed.',
            'errors' => $errors,
        ], 422);
    }

    private function notFound(int $id): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => "المجموعة رقم [{$id}] غير موجودة / Group [{$id}] not found.",
        ], 404);
    }
}
