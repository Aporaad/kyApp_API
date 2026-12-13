<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Support\ArabicEncoding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationInboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(100, max(1, (int) $request->query('limit', 30)));
        $userId = (int) $request->user()->getAttribute('USER_ID');
        $connection = DB::connection('oracle');
        $base = $connection->table('APP_NOTIFICATIONS_ARCHIVE')->where('TARGET_USER_ID', $userId);
        $total = (clone $base)->count();
        $rows = (clone $base)->orderByDesc('CREATED_ON')->orderByDesc('ARCHIVE_ID')
            ->offset(($page - 1) * $limit)->limit($limit)->get()->map(static fn ($row) => (array) $row)->all();

        return response()->json(ArabicEncoding::cleanData([
            'success' => true,
            'message' => 'تم جلب الإشعارات / Notifications retrieved',
            'data' => $rows,
            'meta' => ['total' => $total, 'page' => $page, 'limit' => $limit, 'pages' => (int) ceil($total / $limit)],
        ]));
    }

    public function acknowledge(Request $request, int $id): JsonResponse
    {
        $userId = (int) $request->user()->getAttribute('USER_ID');
        DB::connection('oracle')->table('APP_NOTIFICATIONS_ARCHIVE')
            ->where('ARCHIVE_ID', $id)->where('TARGET_USER_ID', $userId)
            ->whereNull('DELIVERED_AT')->update(['DELIVERED_AT' => DB::raw('SYSDATE')]);

        return response()->json(['success' => true, 'message' => 'تم تأكيد قراءة الإشعار / Notification acknowledged', 'data' => ['acknowledged' => true]]);
    }
}
