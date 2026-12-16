<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * طبقة التعرّف على الطلب المكرر (Idempotency) — عامة لكل أقسام النظام لا لفاتورة التفصيل وحدها
 * The request-dedup (idempotency) layer — shared by every module, not tailoring alone.
 *
 * البنية: أعمدة على `APP_USER_ACTIVITY` (سكربت 18_request_dedup.sql) بلا جدول جديد.
 * الحارس القاطع هو الفهرس الفريد `IX_APP_USER_ACTIVITY_REQID` على `CLIENT_REQUEST_ID`:
 * صف الحماية يُدرَج **داخل معاملة العمل نفسها** عبر `guardInsert()`، فإدراج متعارض يرمي
 * `ORA-00001` وتتراجع المعاملة الثانية بالكامل قبل أن تلمس أي جدول أعمال — التكرار
 * مستحيل رياضياً لا مجرد نادر.
 *
 * قاعدة أمان: غياب المعرّف في الطلب ⇒ سلوك قديم كامل بلا انكسار (الحماية اختيارية).
 * عمداً لا يبتلع هذا الكلاس فشل `guardInsert()` — عكس `ActivityLogger::record()` —
 * لأنه إدراج حارس لا سجل؛ ابتلاعه يفتح نافذة التكرار من جديد.
 */
class RequestDedup
{
    /** اسم فهرس الحارس — التعرف على ORA-00001 الصادرة منه تحديداً لا من أي فهرس آخر */
    private const GUARD_INDEX = 'IX_APP_USER_ACTIVITY_REQID';

    /** نقاط الكتابة المسجلة — ACTION_CODE يُبنى منها / registered endpoints → action codes */
    private const ENDPOINT_ACTIONS = [
        'tailoring.create.bills' => 'tailoring.invoice_created',
    ];

    /** كاش الجهاز لكل طلب — حلّ واحد لكل ترويسة / per-request device cache */
    private static array $deviceCache = [];

    /**
     * معرّف الطلب من ترويسة `X-Client-Request-Id` أو حقل الجسم `client_request_id`، أو null
     * The request id from the `X-Client-Request-Id` header or the body field, or null.
     *
     * المعرّف يُنظَّف ويُقص على حجم العمود؛ الفراغ يعامل كغياب (مسار قديم).
     * The id is sanitized and clipped to the column size; an empty value counts as absent.
     */
    public static function resolve(Request $request): ?string
    {
        $raw = $request->header('X-Client-Request-Id')
            ?? $request->input('client_request_id');

        if (! is_string($raw)) {
            return null;
        }

        $id = preg_replace('/[^A-Za-z0-9._-]/', '', trim($raw));

        return ($id === '' || $id === false) ? null : substr($id, 0, 64);
    }

    /**
     * تحليل ترويسة `X-Device-Id` (device_token) إلى `APP_USER_DEVICES.DEVICE_ID`
     * Resolve the `X-Device-Id` header (device_token) to `APP_USER_DEVICES.DEVICE_ID`.
     *
     * بلا ترويسة أو بلا صف مطابق ⇒ null — العمود nullable والقيد FK يقبل null.
     * No header or no matching row ⇒ null — the column is nullable and the FK accepts it.
     */
    public static function deviceIdOf(Request $request, ?int $userId): ?int
    {
        $token = $request->header('X-Device-Id');

        if (! is_string($token) || trim($token) === '' || $userId === null) {
            return null;
        }

        $key = $userId.':'.sha1($token);

        if (array_key_exists($key, self::$deviceCache)) {
            return self::$deviceCache[$key];
        }

        try {
            $row = (array) DB::connection('oracle')->selectOne(
                'SELECT DEVICE_ID FROM ACCOUNTS.APP_USER_DEVICES
                  WHERE DEVICE_TOKEN = :token AND USER_ID = :user_id',
                ['token' => substr(trim($token), 0, 512), 'user_id' => $userId]
            );
        } catch (\Throwable) {
            // فشل حلّ الجهاز لا يُفشل الطلب — العمود nullable بالتصميم
            // A resolution failure never fails the request — the column is nullable by design.
            $row = [];
        }

        $deviceId = null;

        foreach ($row as $k => $v) {
            if (strcasecmp($k, 'DEVICE_ID') === 0 && $v !== null && is_numeric($v)) {
                $deviceId = (int) $v;
            }
        }

        self::$deviceCache[$key] = $deviceId;

        return $deviceId;
    }

    /**
     * إعادة تعيين كاش الجهاز (اختباراً أساساً) / Reset the device cache (mainly for tests).
     */
    public static function resetCache(): void
    {
        self::$deviceCache = [];
    }

    /**
     * صف الحماية القائم بمعرّف الطلب، أو null
     * The existing guard row for a request id, or null.
     *
     * @return array{status: string, result_msg: ?string, created_on: ?string,
     *               user_id: ?int, device_id: ?int, action_code: string}|null
     */
    public static function findByRequestId(string $requestId): ?array
    {
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT STATUS, RESULT_MSG, CREATED_ON, USER_ID, DEVICE_ID, ACTION_CODE
               FROM ACCOUNTS.APP_USER_ACTIVITY
              WHERE CLIENT_REQUEST_ID = :rid',
            ['rid' => $requestId]
        );

        if ($row === []) {
            return null;
        }

        $resultMsg = self::pick($row, 'RESULT_MSG');

        return [
            'status' => (string) (self::pick($row, 'STATUS') ?? 'success'),
            // نتيجة النجاح تُقرأ بجهاز الإصلاح نفسه الذي كُتبت به — العقد ثنائي الاتجاه
            // A committed result reads through the same repair it was written with.
            'result_msg' => ArabicEncoding::fixMojibake($resultMsg),
            'created_on' => self::pick($row, 'CREATED_ON'),
            'user_id' => self::pickInt($row, 'USER_ID'),
            'device_id' => self::pickInt($row, 'DEVICE_ID'),
            'action_code' => (string) (self::pick($row, 'ACTION_CODE') ?? ''),
        ];
    }

    /**
     * الإدراج الداخلي للمعاملة — يرمي QueryException بـ ORA-00001 على التكرار
     * The in-transaction guard insert — throws a QueryException with ORA-00001 on duplicates.
     *
     * استدعِه **كآخر خطوة قبل الالتزام** داخل معاملة العمل؛ فشله يتراجع المعاملة كاملة.
     * Call it as the last step before COMMIT inside the work transaction; its failure
     * rolls the whole transaction back.
     *
     * @param  array{description_ar?: ?string, entity_type?: ?string, entity_id?: ?string,
     *               module_code?: ?string}  $context
     */
    public static function guardInsert(
        int $userId,
        string $endpoint,
        string $requestId,
        ?int $deviceId,
        string $resultJson,
        array $context = [],
    ): void {
        $actionCode = self::ENDPOINT_ACTIONS[$endpoint] ?? $endpoint;
        $description = isset($context['description_ar'])
            ? ArabicEncoding::toOracleSearchChars($context['description_ar'])
            : null;

        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.APP_USER_ACTIVITY
                (USER_ID, ACTION_CODE, MODULE_CODE, ENTITY_TYPE, ENTITY_ID,
                 DESCRIPTION_AR, STATUS, CLIENT_REQUEST_ID, DEVICE_ID, RESULT_MSG, CREATED_ON)
             VALUES
                (:user_id, :action_code, :module_code, :entity_type, :entity_id,
                 :description_ar, :status, :client_request_id, :device_id, :result_msg, SYSDATE)',
            [
                'user_id' => $userId,
                'action_code' => substr($actionCode, 0, 60),
                'module_code' => isset($context['module_code']) ? substr($context['module_code'], 0, 30) : null,
                'entity_type' => isset($context['entity_type']) ? substr($context['entity_type'], 0, 40) : null,
                'entity_id' => isset($context['entity_id']) ? substr((string) $context['entity_id'], 0, 60) : null,
                'description_ar' => $description === null ? null : substr($description, 0, 1000),
                'status' => 'success',
                'client_request_id' => substr($requestId, 0, 64),
                'device_id' => $deviceId,
                // العربية تُخزَّن كبايتات CP1256 متوافقة مع النظام القديم وتُقص على حجم العمود
                // Arabic lands as CP1256 bytes and is clipped to the column size.
                'result_msg' => self::clipResult($resultJson),
            ]
        );
    }

    /**
     * رد «محفوظة مسبقاً» — نفس نتيجة الحفظ الأول مع علامة duplicate
     * The "already saved" response — the first save's result flagged as duplicate.
     */
    public static function duplicateResponse(array $row): JsonResponse
    {
        $data = null;

        if (isset($row['result_msg']) && is_string($row['result_msg']) && $row['result_msg'] !== '') {
            $decoded = json_decode($row['result_msg'], true);
            $data = is_array($decoded) ? $decoded : null;
        }

        return response()->json([
            'success' => true,
            'duplicate' => true,
            'message' => 'هذه الفاتورة محفوظة مسبقاً — أعيدت نتيجة الحفظ الأول'
                .' / Already committed — the original result is returned',
            'data' => $data,
            'meta' => [
                'duplicate' => true,
                'committed_on' => $row['created_on'] ?? null,
                'user_id' => $row['user_id'] ?? null,
            ],
        ], 200);
    }

    /**
     * هل الاستثناء قادم من فهرس الحارس تحديداً؟ (لا من قيود الترقيم الأخرى)
     * Did this exception come from the guard index specifically (not other numbering constraints)?
     */
    public static function isGuardDuplicate(QueryException $e): bool
    {
        return str_contains($e->getMessage(), self::GUARD_INDEX);
    }

    /**
     * نقطة الحالة: نهاية الغموض للعميل — ملتزمة أم لا
     * The status endpoint answer: committed or not.
     *
     * المعرّف مقتصر على مستخدمه — معرّف مستخدم آخر يُقرأ كغير ملتزم (خصوصية).
     * The id is scoped to its owner — another user's id reads as not committed (privacy).
     *
     * @return array{committed: bool, duplicate: bool, data: ?array<string, mixed>, committed_on: ?string}
     */
    public static function statusOf(string $requestId, int $userId): array
    {
        $row = self::findByRequestId($requestId);

        if ($row === null || (int) ($row['user_id'] ?? 0) !== $userId) {
            return ['committed' => false, 'duplicate' => false, 'data' => null, 'committed_on' => null];
        }

        $data = null;

        if (isset($row['result_msg']) && is_string($row['result_msg']) && $row['result_msg'] !== '') {
            $decoded = json_decode($row['result_msg'], true);
            $data = is_array($decoded) ? $decoded : null;
        }

        return [
            'committed' => true,
            'duplicate' => true,
            'data' => $data,
            'committed_on' => $row['created_on'] ?? null,
        ];
    }

    /**
     * JSON النتيجة مقصوصاً على حجم العمود — CP1256 بايت واحد لكل محرف عربي فالقص بالبايت آمن
     * The result JSON clipped to the column size — one CP1256 byte per Arabic char, so byte-clipping is safe.
     */
    private static function clipResult(string $resultJson): ?string
    {
        $encoded = ArabicEncoding::toOracleSearchChars($resultJson);

        if ($encoded === null || $encoded === '') {
            return null;
        }

        return strlen($encoded) <= 2000 ? $encoded : substr($encoded, 0, 2000);
    }

    /**
     * قراءة نصية بحالة غير حساسة / case-insensitive string read.
     *
     * @param  array<string, mixed>  $row
     */
    private static function pick(array $row, string $key): ?string
    {
        foreach ($row as $k => $v) {
            if (strcasecmp($k, $key) === 0 && $v !== null) {
                return (string) $v;
            }
        }

        return null;
    }

    /**
     * قراءة رقمية بحالة غير حساسة / case-insensitive numeric read.
     *
     * @param  array<string, mixed>  $row
     */
    private static function pickInt(array $row, string $key): ?int
    {
        foreach ($row as $k => $v) {
            if (strcasecmp($k, $key) === 0 && $v !== null && is_numeric($v)) {
                return (int) $v;
            }
        }

        return null;
    }
}
