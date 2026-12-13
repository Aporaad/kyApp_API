<?php

namespace App\Http\Controllers;

use App\Support\ActivityLogger;
use App\Support\ArabicEncoding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * إدارة تسعيرات القصاصين والخياطين في جداول Oracle الإرثية.
 * Pricing management for cutters and tailors in the existing Oracle legacy tables.
 */
class WorkerPricingController extends Controller
{
    /** أسماء الجداول وأعمدة الربط مصادر ثابتة؛ لا يدخل معامل المسار إلى SQL. */
    private const CONFIG = [
        'cutters' => [
            'table' => 'ACCOUNTS.CUTTER_DETAILS',
            'worker_table' => 'ACCOUNTS.CUTTER',
            'worker_column' => 'CUTTER_NO',
            'worker_name' => 'CUTTER_NAME',
            'style_length' => 100,
            'has_costs' => false,
            'label' => 'القصاص',
        ],
        'tailors' => [
            'table' => 'ACCOUNTS.TAILOR_DETAILS',
            'worker_table' => 'ACCOUNTS.TAILOR',
            'worker_column' => 'TAILOR_NO',
            'worker_name' => 'TAILOR_NAME',
            'style_length' => 120,
            'has_costs' => true,
            'label' => 'الخياط',
        ],
    ];

    public function index(Request $request, int $id): JsonResponse
    {
        $type = $this->workerTypeFromRoute($request);
        $cfg = $this->config($type);
        if ($cfg === null) {
            return $this->notFound();
        }

        try {
            if (! $this->workerExists($cfg, $id)) {
                return $this->notFound('لم يتم العثور على العامل / Worker not found');
            }

            $rows = DB::connection('oracle')->table($cfg['table'])
                ->where($cfg['worker_column'], $id)
                ->orderBy('SEQ')
                ->get()
                ->map(fn ($row) => $this->normalizeRow((array) $row, $cfg))
                ->values()
                ->all();
            $max = DB::connection('oracle')->table($cfg['table'])->max('SEQ');

            return response()->json([
                'success' => true,
                'message' => 'تم جلب التسعيرات / Pricing retrieved',
                'data' => ArabicEncoding::cleanData($rows),
                'meta' => ['total' => count($rows), 'next_seq' => ((int) $max) + 1],
            ]);
        } catch (\Throwable $e) {
            return $this->failure('تعذر جلب التسعيرات / Unable to retrieve pricing', $e);
        }
    }

    public function modelTypes(Request $request): JsonResponse
    {
        $type = $this->workerTypeFromRoute($request);
        $cfg = $this->config($type);
        if ($cfg === null) {
            return $this->notFound();
        }

        try {
            $types = DB::connection('oracle')->select(
                'SELECT TYPE_NO, TYPE_NAME FROM ACCOUNTS.TYPES WHERE GROUP_NO = :group_no ORDER BY TYPE_NO',
                ['group_no' => 3]
            );
            $groups = DB::connection('oracle')->select(
                'SELECT GROUP_ID AS GROUP_NO,ACC_GROUP_NAME AS GROUP_NAME FROM ACCOUNTS.ACC_SUB_GROUP WHERE GROUP_ID IN (:group_five, :group_six) ORDER BY GROUP_ID',
                ['group_five' => 5, 'group_six' => 6]
            );

            return response()->json([
                'success' => true,
                'message' => 'تم جلب القوائم / Lookups retrieved',
                'data' => ArabicEncoding::cleanData([
                    'model_types' => array_map(static fn ($row) => (array) $row, $types),
                    'request_types' => array_map(static fn ($row) => (array) $row, $groups),
                    'next_seq' => ((int) DB::connection('oracle')->table($cfg['table'])->max('SEQ')) + 1,
                ]),
                'meta' => ['total' => count($types)],
            ]);
        } catch (\Throwable $e) {
            return $this->failure('تعذر جلب القوائم / Unable to retrieve lookups', $e);
        }
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $type = $this->workerTypeFromRoute($request);
        $cfg = $this->config($type);
        if ($cfg === null) {
            return $this->notFound();
        }
        if (! $this->workerExists($cfg, $id)) {
            return $this->notFound('لم يتم العثور على العامل / Worker not found');
        }

        $validator = Validator::make($request->all(), $this->rules($cfg), [
            'cust_group_id.required' => 'نوع الطلب مطلوب / Request type is required',
            'cust_group_id.in' => 'نوع الطلب غير صالح / Invalid request type',
            'style_no.required' => 'الموديل مطلوب / Model is required',
            'style_no.exists' => 'الموديل غير صالح / Invalid model',
            'piece_price.required' => 'سعر القطعة مطلوب / Piece price is required',
            'piece_price.min' => 'يجب ألا يكون السعر سالباً / Price must not be negative',
        ]);
        if ($validator->fails()) {
            return $this->validationFailure($validator->errors()->toArray());
        }

        $data = $validator->validated();
        try {
            $styleName = $this->modelName((int) $data['style_no']);
            if ($styleName === null) {
                return $this->validationFailure(['style_no' => ['الموديل غير صالح / Invalid model']]);
            }

            $seq = ((int) DB::connection('oracle')->table($cfg['table'])->max('SEQ')) + 1;
            $row = $this->writeData($data, $cfg, $id, $seq, $styleName);
            DB::connection('oracle')->table($cfg['table'])->insert($row);
            $this->log($request, $cfg, $id, $seq, 'worker_pricing_created', 'إضافة تسعيرة');

            return response()->json([
                'success' => true,
                'message' => 'تم حفظ التسعيرة / Pricing saved',
                'data' => ['seq' => $seq],
                'meta' => ['total' => 1],
            ], 201);
        } catch (\Throwable $e) {
            return $this->failure('تعذر حفظ التسعيرة / Unable to save pricing', $e);
        }
    }

    public function update(Request $request, int $id, int $seq): JsonResponse
    {
        $type = $this->workerTypeFromRoute($request);
        $cfg = $this->config($type);
        if ($cfg === null) {
            return $this->notFound();
        }
        $query = DB::connection('oracle')->table($cfg['table'])->where($cfg['worker_column'], $id)->where('SEQ', $seq);
        $old = $query->first();
        if ($old === null) {
            return $this->notFound('لم يتم العثور على التسعيرة / Pricing not found');
        }

        $validator = Validator::make($request->all(), $this->rules($cfg));
        if ($validator->fails()) {
            return $this->validationFailure($validator->errors()->toArray());
        }

        try {
            $data = $validator->validated();
            $styleName = $this->modelName((int) $data['style_no']);
            if ($styleName === null) {
                return $this->validationFailure(['style_no' => ['الموديل غير صالح / Invalid model']]);
            }
            $row = $this->writeData($data, $cfg, $id, $seq, $styleName);
            unset($row['SEQ'], $row[$cfg['worker_column']]);
            DB::connection('oracle')->table($cfg['table'])->where($cfg['worker_column'], $id)->where('SEQ', $seq)->update($row);
            $this->log($request, $cfg, $id, $seq, 'worker_pricing_updated', 'تعديل تسعيرة');

            return response()->json(['success' => true, 'message' => 'تم تعديل التسعيرة / Pricing updated', 'data' => ['seq' => $seq], 'meta' => ['total' => 1]]);
        } catch (\Throwable $e) {
            return $this->failure('تعذر تعديل التسعيرة / Unable to update pricing', $e);
        }
    }

    public function destroy(Request $request, int $id, int $seq): JsonResponse
    {
        $type = $this->workerTypeFromRoute($request);
        $cfg = $this->config($type);
        if ($cfg === null) {
            return $this->notFound();
        }
        try {
            $query = DB::connection('oracle')->table($cfg['table'])->where($cfg['worker_column'], $id)->where('SEQ', $seq);
            if (! $query->exists()) {
                return $this->notFound('لم يتم العثور على التسعيرة / Pricing not found');
            }
            $query->delete();
            $this->log($request, $cfg, $id, $seq, 'worker_pricing_deleted', 'حذف تسعيرة');

            return response()->json(['success' => true, 'message' => 'تم حذف التسعيرة / Pricing deleted', 'data' => ['seq' => $seq], 'meta' => ['total' => 1]]);
        } catch (\Throwable $e) {
            return $this->failure('تعذر حذف التسعيرة / Unable to delete pricing', $e);
        }
    }

    private function rules(array $cfg): array
    {
        return [
            'cust_group_id' => ['required', 'integer', 'in:5,6'],
            // GROUP_NO=3 is enforced by modelName(); the generic exists rule is unreliable for this Oracle schema.
            'style_no' => ['required', 'integer'],
            'piece_price' => ['required', 'numeric', 'min:0'],
            'notes1' => ['nullable', 'string', 'max:150'],
            ...($cfg['has_costs'] ? [
                'add_cost1' => ['nullable', 'numeric', 'min:0'],
                'add_cost2' => ['nullable', 'numeric', 'min:0'],
                'add_cost3' => ['nullable', 'numeric', 'min:0'],
            ] : []),
        ];
    }

    private function writeData(array $data, array $cfg, int $id, int $seq, mixed $styleName): array
    {
        $row = [
            'SEQ' => $seq,
            $cfg['worker_column'] => $id,
            'CUST_GROUP_ID' => $data['cust_group_id'],
            'STYLE_NO' => $data['style_no'],
            'STYLE_NAME' => ArabicEncoding::toOracleSearchChars((string) ArabicEncoding::fixMojibake((string) $styleName)),
            'PIECE_PRICE' => $data['piece_price'],
            'NOTES1' => isset($data['notes1']) ? ArabicEncoding::toOracleSearchChars($data['notes1']) : null,
            'SPECIFY_DATE' => null,
        ];
        if ($cfg['has_costs']) {
            foreach (['ADD_COST1' => 'add_cost1', 'ADD_COST2' => 'add_cost2', 'ADD_COST3' => 'add_cost3'] as $column => $key) {
                $row[$column] = $data[$key] ?? 0;
            }
        }

        return $row;
    }

    private function normalizeRow(array $row, array $cfg): array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[strtolower((string) $key)] = $value;
        }
        if (! $cfg['has_costs']) {
            $normalized['add_cost1'] = null;
            $normalized['add_cost2'] = null;
            $normalized['add_cost3'] = null;
        }

        return $normalized;
    }

    private function workerExists(array $cfg, int $id): bool
    {
        return DB::connection('oracle')->table($cfg['worker_table'])->where($cfg['worker_column'], $id)->exists();
    }

    /** Return the Arabic model name only when TYPE_NO belongs to GROUP_NO=3. */
    private function modelName(int $styleNo): mixed
    {
        $name = DB::connection('oracle')->table('ACCOUNTS.TYPES')
            ->where('TYPE_NO', $styleNo)
            ->where('GROUP_NO', 3)
            ->value('TYPE_NAME');

        return $name === null ? null : ArabicEncoding::fixMojibake((string) $name);
    }

    private function log(Request $request, array $cfg, int $id, int $seq, string $action, string $verb): void
    {
        app(ActivityLogger::class)->success($action, [
            'user_id' => $request->user()?->getAuthIdentifier(),
            'module_code' => $this->workerTypeFromRoute($request),
            'entity_type' => 'worker_pricing',
            'entity_id' => $seq,
            'description_ar' => "$verb {$cfg['label']} رقم {$id}، تسلسل {$seq}",
        ], $request);
    }

    private function config(string $type): ?array
    {
        return self::CONFIG[$type] ?? null;
    }

    private function workerTypeFromRoute(Request $request): string
    {
        $uri = (string) $request->route()?->uri();
        if (preg_match('~(?:^|/)workers/(cutters|tailors)(?:/|$)~', $uri, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    private function notFound(string $message = 'المسار غير موجود / Resource not found'): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'errors' => []], 404);
    }

    private function validationFailure(array $errors): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'بيانات غير صالحة / Invalid data', 'errors' => $errors], 422);
    }

    private function failure(string $message, \Throwable $e): JsonResponse
    {
        report($e);

        return response()->json(['success' => false, 'message' => $message], 500);
    }
}
