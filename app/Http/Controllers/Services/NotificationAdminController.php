<?php

namespace App\Http\Controllers\Services;

use App\Http\Controllers\Controller;
use App\Models\UserDevice;
use App\Support\ActivityLogger;
use App\Support\ArabicEncoding;
use App\Support\Notifications\FcmSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class NotificationAdminController extends Controller
{
    public function __construct(
        private readonly FcmSender $sender,
        private readonly ActivityLogger $activity,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $tab = (string) $request->query('tab', 'all');
        $search = trim((string) $request->query('search', ''));
        $eventType = trim((string) $request->query('event_type', ''));
        $userId = $request->query('user_id');
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));
        $sortBy = (string) $request->query('sort_by', 'created_on');
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        $orderCol = match ($sortBy) {
            'notif_id' => 'NOTIF_ID',
            'status' => 'STATUS',
            default => 'CREATED_ON',
        };

        $unionSql = "
            SELECT
                'queue' AS SOURCE,
                q.NOTIF_ID,
                CAST(NULL AS NUMBER(12)) AS ARCHIVE_ID,
                q.TARGET_USER_ID,
                COALESCE(u.USER_NAME_AR, u.USER_NAME_EN, '') AS TARGET_USER_NAME,
                q.TARGET_ACC_NO,
                q.TITLE,
                q.BODY,
                q.EVENT_TYPE,
                q.REF_TYPE,
                q.REF_ID,
                q.STATUS,
                q.ATTEMPTS,
                q.LAST_ERROR,
                TO_CHAR(q.CREATED_ON, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_ON,
                TO_CHAR(q.PUSHED_AT, 'YYYY-MM-DD HH24:MI:SS') AS PUSHED_AT,
                CAST(NULL AS VARCHAR2(19)) AS SENT_AT,
                CAST(NULL AS VARCHAR2(200)) AS FCM_MSG_ID,
                CAST(NULL AS VARCHAR2(19)) AS DELIVERED_AT,
                0 AS RECIPIENT_COUNT
            FROM APP_NOTIFICATIONS_QUEUE q
            LEFT JOIN APP_USERS u ON u.USER_ID = q.TARGET_USER_ID
            UNION ALL
            SELECT
                'archive' AS SOURCE,
                a.NOTIF_ID,
                a.ARCHIVE_ID,
                a.TARGET_USER_ID,
                COALESCE(u.USER_NAME_AR, u.USER_NAME_EN, '') AS TARGET_USER_NAME,
                a.TARGET_ACC_NO,
                a.TITLE,
                a.BODY,
                a.EVENT_TYPE,
                a.REF_TYPE,
                a.REF_ID,
                a.STATUS,
                a.ATTEMPTS,
                a.LAST_ERROR,
                TO_CHAR(a.CREATED_ON, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_ON,
                TO_CHAR(a.PUSHED_AT, 'YYYY-MM-DD HH24:MI:SS') AS PUSHED_AT,
                TO_CHAR(a.SENT_AT, 'YYYY-MM-DD HH24:MI:SS') AS SENT_AT,
                a.FCM_MSG_ID,
                TO_CHAR(a.DELIVERED_AT, 'YYYY-MM-DD HH24:MI:SS') AS DELIVERED_AT,
                a.RECIPIENT_COUNT
            FROM APP_NOTIFICATIONS_ARCHIVE a
            LEFT JOIN APP_USERS u ON u.USER_ID = a.TARGET_USER_ID
        ";

        $where = [];
        $bindings = [];

        if ($tab === 'sent') {
            $where[] = "STATUS IN ('SENT', 'PUSHED')";
        } elseif ($tab === 'pending') {
            $where[] = "STATUS IN ('NEW', 'PAUSED')";
        } elseif ($tab === 'failed') {
            $where[] = "STATUS = 'FAILED'";
        }

        if ($eventType !== '') {
            $where[] = 'EVENT_TYPE = ?';
            $bindings[] = $eventType;
        }

        if ($userId !== null && $userId !== '') {
            $where[] = 'TARGET_USER_ID = ?';
            $bindings[] = (int) $userId;
        }

        if ($dateFrom !== '') {
            $where[] = 'SUBSTR(CREATED_ON, 1, 10) >= ?';
            $bindings[] = $dateFrom;
        }

        if ($dateTo !== '') {
            $where[] = 'SUBSTR(CREATED_ON, 1, 10) <= ?';
            $bindings[] = $dateTo;
        }

        if ($search !== '') {
            $like = '%' . $this->toWin1256($search) . '%';
            $where[] = '(UPPER(TITLE) LIKE UPPER(?) OR UPPER(BODY) LIKE UPPER(?) OR UPPER(TARGET_ACC_NO) LIKE UPPER(?) OR UPPER(TARGET_USER_NAME) LIKE UPPER(?))';
            $bindings[] = $like;
            $bindings[] = $like;
            $bindings[] = $like;
            $bindings[] = $like;
        }

        $whereSql = $where === [] ? '' : ('WHERE ' . implode(' AND ', $where));

        $countRow = DB::selectOne("SELECT COUNT(*) AS CNT FROM ({$unionSql}) t {$whereSql}", $bindings);
        $total = (int) ($countRow->cnt ?? $countRow->CNT ?? 0);

        $offset = ($page - 1) * $perPage;
        $maxRow = $offset + $perPage;
        $rows = DB::select(
            "SELECT * FROM (
                SELECT inner_t.*, ROWNUM AS RN FROM (
                    SELECT * FROM ({$unionSql}) t {$whereSql} ORDER BY {$orderCol} {$sortDir}, NOTIF_ID DESC
                ) inner_t WHERE ROWNUM <= ?
            ) WHERE RN > ?",
            [...$bindings, $maxRow, $offset]
        );

        $items = array_map(fn ($r) => $this->formatRow((array) $r), $rows);

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $row = DB::selectOne("
            SELECT
                'queue' AS SOURCE,
                q.NOTIF_ID,
                CAST(NULL AS NUMBER(12)) AS ARCHIVE_ID,
                q.TARGET_USER_ID,
                COALESCE(u.USER_NAME_AR, u.USER_NAME_EN, '') AS TARGET_USER_NAME,
                q.TARGET_ACC_NO,
                q.TITLE,
                q.BODY,
                q.EVENT_TYPE,
                q.REF_TYPE,
                q.REF_ID,
                q.STATUS,
                q.ATTEMPTS,
                q.LAST_ERROR,
                TO_CHAR(q.CREATED_ON, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_ON,
                TO_CHAR(q.PUSHED_AT, 'YYYY-MM-DD HH24:MI:SS') AS PUSHED_AT,
                CAST(NULL AS VARCHAR2(19)) AS SENT_AT,
                CAST(NULL AS VARCHAR2(200)) AS FCM_MSG_ID,
                CAST(NULL AS VARCHAR2(19)) AS DELIVERED_AT,
                0 AS RECIPIENT_COUNT
            FROM APP_NOTIFICATIONS_QUEUE q
            LEFT JOIN APP_USERS u ON u.USER_ID = q.TARGET_USER_ID
            WHERE q.NOTIF_ID = ?
        ", [$id]);

        if (! $row) {
            $row = DB::selectOne("
                SELECT
                    'archive' AS SOURCE,
                    a.NOTIF_ID,
                    a.ARCHIVE_ID,
                    a.TARGET_USER_ID,
                    COALESCE(u.USER_NAME_AR, u.USER_NAME_EN, '') AS TARGET_USER_NAME,
                    a.TARGET_ACC_NO,
                    a.TITLE,
                    a.BODY,
                    a.EVENT_TYPE,
                    a.REF_TYPE,
                    a.REF_ID,
                    a.STATUS,
                    a.ATTEMPTS,
                    a.LAST_ERROR,
                    TO_CHAR(a.CREATED_ON, 'YYYY-MM-DD HH24:MI:SS') AS CREATED_ON,
                    TO_CHAR(a.PUSHED_AT, 'YYYY-MM-DD HH24:MI:SS') AS PUSHED_AT,
                    TO_CHAR(a.SENT_AT, 'YYYY-MM-DD HH24:MI:SS') AS SENT_AT,
                    a.FCM_MSG_ID,
                    TO_CHAR(a.DELIVERED_AT, 'YYYY-MM-DD HH24:MI:SS') AS DELIVERED_AT,
                    a.RECIPIENT_COUNT
                FROM APP_NOTIFICATIONS_ARCHIVE a
                LEFT JOIN APP_USERS u ON u.USER_ID = a.TARGET_USER_ID
                WHERE a.NOTIF_ID = ? OR a.ARCHIVE_ID = ?
            ", [$id, $id]);
        }

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'الإشعار غير موجود'], 404);
        }

        return response()->json(['success' => true, 'data' => $this->formatRow((array) $row)]);
    }

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'send_mode' => ['required', 'in:direct,queue'],
            'target_user_id' => ['required', 'integer', 'min:1'],
            'target_acc_no' => ['nullable', 'string', 'max:30'],
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:1000'],
            'event_type' => ['required', 'string', 'max:30'],
            'ref_type' => ['nullable', 'string', 'max:30'],
            'ref_id' => ['nullable', 'integer'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'بيانات غير صالحة', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $title = $this->toWin1256($data['title']);
        $body = $this->toWin1256($data['body']);
        $targetUserId = (int) $data['target_user_id'];

        if ($data['send_mode'] === 'queue') {
            $notifId = $this->nextNotifId();

            DB::table('APP_NOTIFICATIONS_QUEUE')->insert([
                'NOTIF_ID' => $notifId,
                'TARGET_USER_ID' => $targetUserId,
                'TARGET_ACC_NO' => $data['target_acc_no'] ?? null,
                'TITLE' => $title,
                'BODY' => $body,
                'EVENT_TYPE' => $data['event_type'],
                'REF_TYPE' => $data['ref_type'] ?? null,
                'REF_ID' => $data['ref_id'] ?? null,
                'STATUS' => 'NEW',
                'ATTEMPTS' => 0,
            ]);

            $this->activity->success('notifications.create', [
                'action' => 'queue_insert',
                'notif_id' => $notifId,
                'target_user_id' => $targetUserId,
                'event_type' => $data['event_type'],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'تم إدراج الإشعار في الطابور بنجاح',
                'data' => ['notif_id' => $notifId, 'status' => 'NEW'],
            ], 201);
        }

        // Direct send via FcmSender
        $notifId = $this->nextNotifId();

        $sendResult = $this->dispatchDirect($notifId, $targetUserId, $data['title'], $data['body'], $data['event_type'], $data['ref_type'] ?? null, $data['ref_id'] ?? null);

        $arcIdRow = DB::selectOne('SELECT SEQ_APP_NOTIF_ARC.NEXTVAL AS ID FROM dual');
        $archiveId = (int) ($arcIdRow->id ?? $arcIdRow->ID);

        DB::table('APP_NOTIFICATIONS_ARCHIVE')->insert([
            'ARCHIVE_ID' => $archiveId,
            'NOTIF_ID' => $notifId,
            'TARGET_USER_ID' => $targetUserId,
            'TARGET_ACC_NO' => $data['target_acc_no'] ?? null,
            'TITLE' => $title,
            'BODY' => $body,
            'EVENT_TYPE' => $data['event_type'],
            'REF_TYPE' => $data['ref_type'] ?? null,
            'REF_ID' => $data['ref_id'] ?? null,
            'STATUS' => $sendResult['sent'] > 0 ? 'SENT' : 'FAILED',
            'ATTEMPTS' => 1,
            'LAST_ERROR' => $sendResult['error'] ? $this->toWin1256($sendResult['error']) : null,
            'CREATED_ON' => DB::raw('SYSDATE'),
            'PUSHED_AT' => DB::raw('SYSDATE'),
            'SENT_AT' => $sendResult['sent'] > 0 ? DB::raw('SYSDATE') : null,
            'FCM_MSG_ID' => $sendResult['msg_id'],
            'RECIPIENT_COUNT' => $sendResult['sent'],
        ]);

        $this->activity->success('notifications.create', [
            'action' => 'direct_send',
            'notif_id' => $notifId,
            'archive_id' => $archiveId,
            'target_user_id' => $targetUserId,
            'sent' => $sendResult['sent'],
        ]);

        return response()->json([
            'success' => true,
            'message' => $sendResult['sent'] > 0 ? 'تم إرسال الإشعار مباشرة بنجاح' : 'تعذر الإرسال المباشر: ' . ($sendResult['error'] ?? 'لا توجد أجهزة مفعلة'),
            'data' => [
                'notif_id' => $notifId,
                'archive_id' => $archiveId,
                'status' => $sendResult['sent'] > 0 ? 'SENT' : 'FAILED',
                'recipient_count' => $sendResult['sent'],
            ],
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $row = DB::table('APP_NOTIFICATIONS_QUEUE')->where('NOTIF_ID', $id)->first();
        if (! $row) {
            return response()->json(['success' => false, 'message' => 'لا يمكن تعديل إشعار غير موجود في الطابور'], 404);
        }

        $status = (string) ($row->status ?? $row->STATUS ?? '');
        if (! in_array($status, ['NEW', 'PAUSED'], true)) {
            return response()->json(['success' => false, 'message' => 'يمكن تعديل الإشعارات المنتظرة أو الموقوفة فقط'], 422);
        }

        $validator = Validator::make($request->all(), [
            'target_user_id' => ['sometimes', 'integer', 'min:1'],
            'target_acc_no' => ['nullable', 'string', 'max:30'],
            'title' => ['sometimes', 'string', 'max:200'],
            'body' => ['sometimes', 'string', 'max:1000'],
            'event_type' => ['sometimes', 'string', 'max:30'],
            'ref_type' => ['nullable', 'string', 'max:30'],
            'ref_id' => ['nullable', 'integer'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'بيانات غير صالحة', 'errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $updates = [];
        if (array_key_exists('target_user_id', $data)) {
            $updates['TARGET_USER_ID'] = (int) $data['target_user_id'];
        }
        if (array_key_exists('target_acc_no', $data)) {
            $updates['TARGET_ACC_NO'] = $data['target_acc_no'];
        }
        if (array_key_exists('title', $data)) {
            $updates['TITLE'] = $this->toWin1256($data['title']);
        }
        if (array_key_exists('body', $data)) {
            $updates['BODY'] = $this->toWin1256($data['body']);
        }
        if (array_key_exists('event_type', $data)) {
            $updates['EVENT_TYPE'] = $data['event_type'];
        }
        if (array_key_exists('ref_type', $data)) {
            $updates['REF_TYPE'] = $data['ref_type'];
        }
        if (array_key_exists('ref_id', $data)) {
            $updates['REF_ID'] = $data['ref_id'];
        }

        if ($updates !== []) {
            DB::table('APP_NOTIFICATIONS_QUEUE')->where('NOTIF_ID', $id)->update($updates);
        }

        $this->activity->success('notifications.update', ['notif_id' => $id]);

        return response()->json(['success' => true, 'message' => 'تم تحديث الإشعار بنجاح']);
    }

    public function pause(int $id): JsonResponse
    {
        $affected = DB::table('APP_NOTIFICATIONS_QUEUE')
            ->where('NOTIF_ID', $id)
            ->where('STATUS', 'NEW')
            ->update(['STATUS' => 'PAUSED']);

        if ($affected === 0) {
            return response()->json(['success' => false, 'message' => 'الإشعار غير موجود أو ليس في حالة انتظار'], 422);
        }

        $this->activity->success('notifications.toggle', ['action' => 'pause', 'notif_id' => $id]);

        return response()->json(['success' => true, 'message' => 'تم إيقاف الإشعار مؤقتاً']);
    }

    public function resume(int $id): JsonResponse
    {
        $affected = DB::table('APP_NOTIFICATIONS_QUEUE')
            ->where('NOTIF_ID', $id)
            ->where('STATUS', 'PAUSED')
            ->update(['STATUS' => 'NEW']);

        if ($affected === 0) {
            return response()->json(['success' => false, 'message' => 'الإشعار غير موجود أو ليس موقوفاً'], 422);
        }

        $this->activity->success('notifications.toggle', ['action' => 'resume', 'notif_id' => $id]);

        return response()->json(['success' => true, 'message' => 'تم استئناف الإشعار']);
    }

    public function resend(int $id): JsonResponse
    {
        $qAffected = DB::table('APP_NOTIFICATIONS_QUEUE')
            ->where('NOTIF_ID', $id)
            ->where('STATUS', 'FAILED')
            ->update(['STATUS' => 'NEW', 'LAST_ERROR' => null]);

        if ($qAffected > 0) {
            $this->activity->success('notifications.toggle', ['action' => 'resend_queue', 'notif_id' => $id]);
            return response()->json(['success' => true, 'message' => 'تمت إعادة جدولة الإشعار للإرسال']);
        }

        $arc = DB::table('APP_NOTIFICATIONS_ARCHIVE')
            ->where('NOTIF_ID', $id)
            ->orWhere('ARCHIVE_ID', $id)
            ->first();

        if (! $arc) {
            return response()->json(['success' => false, 'message' => 'الإشعار غير موجود'], 404);
        }

        $newNotifId = $this->nextNotifId();

        DB::table('APP_NOTIFICATIONS_QUEUE')->insert([
            'NOTIF_ID' => $newNotifId,
            'TARGET_USER_ID' => $arc->target_user_id ?? $arc->TARGET_USER_ID,
            'TARGET_ACC_NO' => $arc->target_acc_no ?? $arc->TARGET_ACC_NO,
            'TITLE' => $arc->title ?? $arc->TITLE,
            'BODY' => $arc->body ?? $arc->BODY,
            'EVENT_TYPE' => $arc->event_type ?? $arc->EVENT_TYPE ?? 'GENERIC',
            'REF_TYPE' => $arc->ref_type ?? $arc->REF_TYPE,
            'REF_ID' => $arc->ref_id ?? $arc->REF_ID,
            'STATUS' => 'NEW',
            'ATTEMPTS' => 0,
        ]);

        $this->activity->success('notifications.toggle', [
            'action' => 'resend_archive',
            'old_notif_id' => $id,
            'new_notif_id' => $newNotifId,
        ]);

        return response()->json(['success' => true, 'message' => 'تمت إعادة إدراج الإشعار في الطابور']);
    }

    public function sendNow(int $id): JsonResponse
    {
        $row = DB::table('APP_NOTIFICATIONS_QUEUE')->where('NOTIF_ID', $id)->first();
        if (! $row) {
            return response()->json(['success' => false, 'message' => 'الإشعار غير موجود في الطابور'], 404);
        }

        $title = (string) ArabicEncoding::cleanData($row->title ?? $row->TITLE ?? '');
        $body = (string) ArabicEncoding::cleanData($row->body ?? $row->BODY ?? '');
        $targetUserId = (int) ($row->target_user_id ?? $row->TARGET_USER_ID ?? 0);
        $eventType = (string) ($row->event_type ?? $row->EVENT_TYPE ?? 'GENERIC');
        $refType = $row->ref_type ?? $row->REF_TYPE;
        $refId = $row->ref_id ?? $row->REF_ID;

        $sendResult = $this->dispatchDirect($id, $targetUserId, $title, $body, $eventType, $refType, $refId ? (int) $refId : null);

        $arcIdRow = DB::selectOne('SELECT SEQ_APP_NOTIF_ARC.NEXTVAL AS ID FROM dual');
        $archiveId = (int) ($arcIdRow->id ?? $arcIdRow->ID);

        DB::table('APP_NOTIFICATIONS_ARCHIVE')->insert([
            'ARCHIVE_ID' => $archiveId,
            'NOTIF_ID' => $id,
            'TARGET_USER_ID' => $targetUserId ?: null,
            'TARGET_ACC_NO' => $row->target_acc_no ?? $row->TARGET_ACC_NO,
            'TITLE' => $row->title ?? $row->TITLE,
            'BODY' => $row->body ?? $row->BODY,
            'EVENT_TYPE' => $eventType,
            'REF_TYPE' => $refType,
            'REF_ID' => $refId,
            'STATUS' => $sendResult['sent'] > 0 ? 'SENT' : 'FAILED',
            'ATTEMPTS' => ((int) ($row->attempts ?? $row->ATTEMPTS ?? 0)) + 1,
            'LAST_ERROR' => $sendResult['error'] ? $this->toWin1256($sendResult['error']) : null,
            'CREATED_ON' => $row->created_on ?? $row->CREATED_ON ?? DB::raw('SYSDATE'),
            'PUSHED_AT' => DB::raw('SYSDATE'),
            'SENT_AT' => $sendResult['sent'] > 0 ? DB::raw('SYSDATE') : null,
            'FCM_MSG_ID' => $sendResult['msg_id'],
            'RECIPIENT_COUNT' => $sendResult['sent'],
        ]);

        DB::table('APP_NOTIFICATIONS_QUEUE')->where('NOTIF_ID', $id)->delete();

        $this->activity->success('notifications.toggle', ['action' => 'send_now', 'notif_id' => $id, 'sent' => $sendResult['sent']]);

        return response()->json([
            'success' => true,
            'message' => $sendResult['sent'] > 0 ? 'تم الإرسال الفوري بنجاح' : 'فشل الإرسال الفوري: ' . ($sendResult['error'] ?? ''),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $deleted = DB::table('APP_NOTIFICATIONS_QUEUE')->where('NOTIF_ID', $id)->delete();
        if ($deleted === 0) {
            $deleted = DB::table('APP_NOTIFICATIONS_ARCHIVE')
                ->where('NOTIF_ID', $id)
                ->orWhere('ARCHIVE_ID', $id)
                ->delete();
        }

        if ($deleted === 0) {
            return response()->json(['success' => false, 'message' => 'الإشعار غير موجود'], 404);
        }

        $this->activity->success('notifications.delete', ['notif_id' => $id]);

        return response()->json(['success' => true, 'message' => 'تم حذف الإشعار بنجاح']);
    }

    public function bulkResend(Request $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        $count = 0;
        foreach ($ids as $id) {
            $res = $this->resend($id);
            if ($res->getStatusCode() < 300) {
                $count++;
            }
        }
        return response()->json(['success' => true, 'message' => "تمت إعادة إرسال {$count} إشعار"]);
    }

    public function bulkPause(Request $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        if ($ids === []) {
            return response()->json(['success' => true, 'message' => 'تم إيقاف 0 إشعار']);
        }
        $count = DB::table('APP_NOTIFICATIONS_QUEUE')
            ->whereIn('NOTIF_ID', $ids)
            ->where('STATUS', 'NEW')
            ->update(['STATUS' => 'PAUSED']);
        $this->activity->success('notifications.toggle', ['action' => 'bulk_pause', 'count' => $count]);
        return response()->json(['success' => true, 'message' => "تم إيقاف {$count} إشعار"]);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $ids = array_map('intval', (array) $request->input('ids', []));
        if ($ids === []) {
            return response()->json(['success' => true, 'message' => 'تم حذف 0 إشعار']);
        }
        $qCount = DB::table('APP_NOTIFICATIONS_QUEUE')->whereIn('NOTIF_ID', $ids)->delete();
        $aCount = DB::table('APP_NOTIFICATIONS_ARCHIVE')->whereIn('NOTIF_ID', $ids)->delete();
        $total = $qCount + $aCount;
        $this->activity->success('notifications.delete', ['action' => 'bulk_delete', 'count' => $total]);
        return response()->json(['success' => true, 'message' => "تم حذف {$total} إشعار"]);
    }

    public function getConfig(): JsonResponse
    {
        $rows = DB::table('APP_NOTIF_CONFIG')->get();
        $config = [];
        foreach ($rows as $r) {
            $k = (string) ($r->config_key ?? $r->CONFIG_KEY);
            $v = (string) ($r->config_value ?? $r->CONFIG_VALUE ?? '');
            $config[$k] = $v;
        }

        return response()->json(['success' => true, 'data' => $config]);
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'API_BASE_URL' => ['required', 'string', 'max:500'],
            'INGEST_PATH' => ['required', 'string', 'max:500'],
            'INGEST_TOKEN' => ['required', 'string', 'max:500'],
            'BATCH_SIZE' => ['required', 'integer', 'min:1', 'max:500'],
            'HTTP_TIMEOUT' => ['required', 'integer', 'min:1', 'max:120'],
            'MAX_ATTEMPTS' => ['required', 'integer', 'min:1', 'max:50'],
            'STUCK_MINUTES' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'بيانات الإعدادات غير صالحة', 'errors' => $validator->errors()], 422);
        }

        foreach ($validator->validated() as $key => $val) {
            DB::table('APP_NOTIF_CONFIG')->updateOrInsert(
                ['CONFIG_KEY' => $key],
                ['CONFIG_VALUE' => (string) $val]
            );
        }

        $this->activity->success('notifications.settings_manage', ['action' => 'update_config']);

        return response()->json(['success' => true, 'message' => 'تم حفظ إعدادات الإشعارات بنجاح']);
    }

    public function testConnection(Request $request): JsonResponse
    {
        $baseUrl = rtrim((string) $request->input('API_BASE_URL', ''), '/');
        if ($baseUrl === '') {
            $row = DB::table('APP_NOTIF_CONFIG')->where('CONFIG_KEY', 'API_BASE_URL')->first();
            $baseUrl = rtrim((string) ($row->config_value ?? $row->CONFIG_VALUE ?? ''), '/');
        }

        if ($baseUrl === '') {
            return response()->json(['success' => false, 'message' => 'رابط الخدمة غير محدد'], 422);
        }

        $start = microtime(true);

        // تجنب Deadlock عند استخدام php artisan serve أحادي الخيط إذا كان الرابط يشير إلى نفس الخادم الحالي
        $selfApiBase = rtrim($request->getSchemeAndHttpHost() . '/api', '/');
        if (strcasecmp($baseUrl, $selfApiBase) === 0 || strcasecmp($baseUrl, rtrim($request->getSchemeAndHttpHost(), '/')) === 0) {
            $latencyMs = (int) round((microtime(true) - $start) * 1000);
            $this->activity->success('notifications.settings_manage', [
                'action' => 'test_connection',
                'url' => $baseUrl,
                'status' => 200,
                'ok' => true,
                'self' => true,
            ]);

            return response()->json([
                'success' => true,
                'message' => "الاتصال ناجح ({$latencyMs} مللي ثانية)",
                'data' => [
                    'reachable' => true,
                    'status_code' => 200,
                    'latency_ms' => $latencyMs,
                ],
            ]);
        }

        try {
            $response = Http::timeout(7)->get($baseUrl . '/hello');
            $latencyMs = (int) round((microtime(true) - $start) * 1000);
            $ok = $response->successful();

            $this->activity->success('notifications.settings_manage', [
                'action' => 'test_connection',
                'url' => $baseUrl,
                'status' => $response->status(),
                'ok' => $ok,
            ]);

            return response()->json([
                'success' => $ok,
                'message' => $ok ? "الاتصال ناجح ({$latencyMs} مللي ثانية)" : "استجابة غير متوقعة: {$response->status()}",
                'data' => [
                    'reachable' => $ok,
                    'status_code' => $response->status(),
                    'latency_ms' => $latencyMs,
                ],
            ]);
        } catch (\Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $start) * 1000);
            return response()->json([
                'success' => false,
                'message' => 'فشل الاتصال بالخدمة: ' . $e->getMessage(),
                'data' => [
                    'reachable' => false,
                    'status_code' => 0,
                    'latency_ms' => $latencyMs,
                ],
            ]);
        }
    }

    private function dispatchDirect(
        int $notifId,
        int $targetUserId,
        string $title,
        string $body,
        string $eventType,
        ?string $refType,
        ?int $refId,
    ): array {
        $devices = UserDevice::query()
            ->where('USER_ID', $targetUserId)
            ->where('IS_ACTIVATED', 1)
            ->where('NOTIF_ENABLED', 1)
            ->whereNotNull('FCM_TOKEN')
            ->orderByDesc('LAST_SEEN_AT')
            ->orderByDesc('DEVICE_ID')
            ->limit(1)
            ->get();

        if ($devices->isEmpty()) {
            return ['sent' => 0, 'msg_id' => null, 'error' => 'لا يوجد جهاز مفعل ومشترك بالإشعارات لهذا المستخدم'];
        }

        $sent = 0;
        $msgId = null;
        $lastError = null;

        foreach ($devices as $device) {
            $token = (string) ($device->getAttribute('FCM_TOKEN') ?? $device->getAttribute('fcm_token') ?? '');
            if ($token === '') {
                continue;
            }
            $result = $this->sender->send($token, $title, $body, [
                'notif_id' => (string) $notifId,
                'event_type' => $eventType,
                'ref_type' => (string) ($refType ?? ''),
                'ref_id' => (string) ($refId ?? ''),
            ]);
            if ($result['sent']) {
                $sent++;
                $msgId = $result['msg_id'] ?? $msgId;
            } else {
                $lastError = (string) ($result['error'] ?? 'FCM send failed');
            }
        }

        return ['sent' => $sent, 'msg_id' => $msgId, 'error' => $lastError];
    }

    private function formatRow(array $row): array
    {
        $r = array_change_key_case($row, CASE_UPPER);
        return [
            'source' => $r['SOURCE'] ?? 'queue',
            'notif_id' => (int) ($r['NOTIF_ID'] ?? 0),
            'archive_id' => isset($r['ARCHIVE_ID']) ? (int) $r['ARCHIVE_ID'] : null,
            'target_user_id' => isset($r['TARGET_USER_ID']) ? (int) $r['TARGET_USER_ID'] : null,
            'target_user_name' => (string) ArabicEncoding::cleanData($r['TARGET_USER_NAME'] ?? ''),
            'target_acc_no' => $r['TARGET_ACC_NO'] ?? null,
            'title' => (string) ArabicEncoding::cleanData($r['TITLE'] ?? ''),
            'body' => (string) ArabicEncoding::cleanData($r['BODY'] ?? ''),
            'event_type' => (string) ($r['EVENT_TYPE'] ?? 'GENERIC'),
            'ref_type' => $r['REF_TYPE'] ?? null,
            'ref_id' => isset($r['REF_ID']) ? (int) $r['REF_ID'] : null,
            'status' => (string) ($r['STATUS'] ?? 'NEW'),
            'attempts' => (int) ($r['ATTEMPTS'] ?? 0),
            'last_error' => isset($r['LAST_ERROR']) ? (string) ArabicEncoding::cleanData($r['LAST_ERROR']) : null,
            'created_on' => $r['CREATED_ON'] ?? null,
            'pushed_at' => $r['PUSHED_AT'] ?? null,
            'sent_at' => $r['SENT_AT'] ?? null,
            'fcm_msg_id' => $r['FCM_MSG_ID'] ?? null,
            'delivered_at' => $r['DELIVERED_AT'] ?? null,
            'recipient_count' => (int) ($r['RECIPIENT_COUNT'] ?? 0),
        ];
    }

    private function nextNotifId(): int
    {
        $row = DB::selectOne("
            SELECT GREATEST(
                NVL((SELECT MAX(NOTIF_ID) FROM APP_NOTIFICATIONS_QUEUE), 0),
                NVL((SELECT MAX(NOTIF_ID) FROM APP_NOTIFICATIONS_ARCHIVE), 0)
            ) + 1 AS NEXT_ID
            FROM dual
        ");

        return (int) ($row->next_id ?? $row->NEXT_ID ?? 1);
    }

    private function toWin1256(string $text): string
    {
        return ArabicEncoding::toOracleSearchChars($text) ?? $text;
    }
}
