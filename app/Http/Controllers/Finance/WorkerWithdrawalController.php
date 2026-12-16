<?php

namespace App\Http\Controllers\Finance;

use App\Support\Finance\ArabicTafkeet;
use App\Support\Finance\EntryAudit;
use App\Support\Finance\EntryLedger;
use App\Support\Finance\FinancePolicy;
use App\Support\Finance\PayableDocumentWriter;
use App\Support\SessionPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * متحكم مسحوبات العاملين المستقل — مبني على PAYABLE_DOC و PAYABLED_DOC فقط
 * Independent worker withdrawals controller — backed solely by PAYABLE_DOC & PAYABLED_DOC.
 */
class WorkerWithdrawalController extends FinanceBaseController
{
    private const ENTRY_TYPE = 3; // TYPE_CASH_SARF

    /** قائمة مسحوبات العاملين / paginated worker withdrawals list */
    public function index(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->input('page', 1));
        $limit = max(1, min((int) $request->input('limit', 20), 100));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $bindings = [];

        $from = (string) $request->input('from_date', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $where[] = "p.PAY_DATE >= TO_DATE(?, 'YYYY-MM-DD')";
            $bindings[] = $from;
        }
        $to = (string) $request->input('to_date', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $where[] = "p.PAY_DATE <= TO_DATE(?, 'YYYY-MM-DD')";
            $bindings[] = $to;
        }
        if (($year = $request->input('year')) !== null && ctype_digit((string) $year)) {
            $where[] = 'p.YEAR = ?';
            $bindings[] = (int) $year;
        }
        if (($accNo = $request->input('acc_no')) !== null && ctype_digit((string) $accNo)) {
            $where[] = 'd.ACC_ID = ?';
            $bindings[] = (int) $accNo;
        }
        if (is_numeric($request->input('min_amount'))) {
            $where[] = 'p.TOTAL >= ?';
            $bindings[] = (float) $request->input('min_amount');
        }
        if (is_numeric($request->input('max_amount'))) {
            $where[] = 'p.TOTAL <= ?';
            $bindings[] = (float) $request->input('max_amount');
        }
        if ((string) $request->input('mine') === '1' && ($me = $request->user()?->getAuthIdentifier()) !== null) {
            $where[] = '(p.USR_C = ? OR p.USR_U = ?)';
            array_push($bindings, (int) $me, (int) $me);
        }

        $search = $this->text($request, 'search');
        if ($search !== '') {
            if (ctype_digit($search)) {
                $where[] = '(p.PAYM_ID = ? OR p.GLH_ID = ?)';
                array_push($bindings, (int) $search, (int) $search);
            } else {
                [$likeName, $b1] = $this->likeBoth('c.ACC_NAME', $search);
                [$likeDecl, $b2] = $this->likeBoth('p.DECLARATION', $search);
                $where[] = "({$likeName} OR {$likeDecl})";
                array_push($bindings, ...$b1, ...$b2);
            }
        }

        $sortMap = [
            'date' => 'p.PAY_DATE',
            'no' => 'p.PAYM_ID',
            'amount' => 'p.TOTAL',
            'name' => 'c.ACC_NAME',
        ];
        $sortCol = $sortMap[(string) $request->input('sort', 'date')] ?? 'p.PAY_DATE';
        $dir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'ASC' : 'DESC';

        $whereSql = implode(' AND ', $where);
        $baseFrom = 'FROM ACCOUNTS.PAYABLE_DOC p
                     LEFT JOIN ACCOUNTS.PAYABLED_DOC d ON d.PAYM_ID = p.PAYM_ID
                     LEFT JOIN ACCOUNTS.CHART_ACC c ON c.ACC_NO = d.ACC_ID';

        try {
            $countRow = (array) DB::connection('oracle')->selectOne(
                "SELECT COUNT(*) AS CNT {$baseFrom} WHERE {$whereSql}",
                $bindings
            );
            $total = (int) (reset($countRow) ?: 0);

            $rows = DB::connection('oracle')->select(
                "SELECT * FROM (
                    SELECT inner_q.*, ROWNUM AS RN FROM (
                        SELECT p.PAYM_ID, p.YEAR, TO_CHAR(p.PAY_DATE, 'YYYY-MM-DD') AS PAY_DATE_ISO,
                               p.TOTAL, p.DECLARATION, p.BOX, p.BOX_ID, p.CURR_ID, p.GLH_ID, p.POSTED,
                               d.ACC_ID AS WORKER_ACC_NO, c.ACC_NAME AS WORKER_NAME,
                               (SELECT u.USER_NAME_AR FROM ACCOUNTS.APP_USERS u WHERE u.USER_ID = p.USR_C AND ROWNUM = 1) AS CREATED_BY_NAME,
                               (SELECT COUNT(*) FROM ACCOUNTS.ENTRY_SUB s WHERE s.ENTRY_NO = p.GLH_ID) AS LINES_COUNT
                          {$baseFrom}
                         WHERE {$whereSql}
                         ORDER BY {$sortCol} {$dir}, p.PAYM_ID DESC
                    ) inner_q WHERE ROWNUM <= ?
                 ) WHERE RN > ?",
                [...$bindings, $offset + $limit, $offset]
            );

            $names = EntryLedger::currencyNames();
            $items = array_map(function ($row) use ($names): array {
                $r = (array) $row;
                $curNo = (int) ($this->int($r, 'CURR_ID') ?? FinancePolicy::LOCAL_CURRENCY);

                return [
                    'direction' => 'payment',
                    'source' => 'cash',
                    'no' => $this->int($r, 'PAYM_ID'),
                    'year' => $this->int($r, 'YEAR'),
                    'date' => $this->str($r, 'PAY_DATE_ISO'),
                    'acc_no' => $this->int($r, 'WORKER_ACC_NO'),
                    'acc_name' => $this->str($r, 'WORKER_NAME'),
                    'amount' => round((float) ($this->num($r, 'TOTAL') ?? 0), 2),
                    'cur_no' => $curNo,
                    'cur_name' => $names[$curNo] ?? null,
                    'details' => $this->str($r, 'DECLARATION'),
                    'entry_no' => $this->int($r, 'GLH_ID'),
                    'box_acc_no' => $this->int($r, 'BOX_ID'),
                    'box_name' => $this->str($r, 'BOX'),
                    'lines_count' => (int) ($this->int($r, 'LINES_COUNT') ?? 2),
                    'is_multi' => false,
                    'editable' => ((int) ($this->int($r, 'POSTED') ?? 0)) === 0,
                    'read_only_reason' => ((int) ($this->int($r, 'POSTED') ?? 0)) !== 0 ? 'posted' : null,
                    'created_by_name' => $this->str($r, 'CREATED_BY_NAME'),
                ];
            }, $rows);

            return $this->ok('تم جلب مسحوبات العاملين / Worker withdrawals retrieved', $items, 200, [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'pages' => (int) ceil($total / max(1, $limit)),
            ]);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب مسحوبات العاملين / Failed to retrieve worker withdrawals', $e);
        }
    }

    /** عرض تفاصيل مسحوبة عاملية / show a single worker withdrawal */
    public function show(int $no, int $year): JsonResponse
    {
        try {
            $row = DB::connection('oracle')->selectOne(
                "SELECT p.PAYM_ID, p.YEAR, TO_CHAR(p.PAY_DATE, 'YYYY-MM-DD') AS PAY_DATE_ISO,
                        p.TOTAL, p.DECLARATION, p.BOX, p.BOX_ID, p.CURR_ID, p.CURR_PRICE, p.GLH_ID, p.POSTED,
                        d.ACC_ID AS WORKER_ACC_NO, c.ACC_NAME AS WORKER_NAME,
                        (SELECT u.USER_NAME_AR FROM ACCOUNTS.APP_USERS u WHERE u.USER_ID = p.USR_C AND ROWNUM = 1) AS CREATED_BY_NAME
                   FROM ACCOUNTS.PAYABLE_DOC p
                   LEFT JOIN ACCOUNTS.PAYABLED_DOC d ON d.PAYM_ID = p.PAYM_ID
                   LEFT JOIN ACCOUNTS.CHART_ACC c ON c.ACC_NO = d.ACC_ID
                  WHERE p.PAYM_ID = :no AND p.YEAR = :yr",
                ['no' => $no, 'yr' => $year]
            );

            if ($row === null) {
                return $this->fail('المسحوبة غير موجودة / Worker withdrawal not found', 404);
            }

            $r = (array) $row;
            $entryNo = (int) ($this->int($r, 'GLH_ID') ?? 0);
            $lines = $entryNo > 0 ? EntryLedger::readLines($entryNo) : [];
            $curNo = (int) ($this->int($r, 'CURR_ID') ?? FinancePolicy::LOCAL_CURRENCY);
            $amount = round((float) ($this->num($r, 'TOTAL') ?? 0), 2);
            $names = EntryLedger::currencyNames();
            $boxId = $this->int($r, 'BOX_ID');
            $boxName = $this->str($r, 'BOX');
            $workerAccNo = $this->int($r, 'WORKER_ACC_NO');
            $workerName = $this->str($r, 'WORKER_NAME');
            $details = $this->str($r, 'DECLARATION');

            $voucherLines = [];
            if ($workerAccNo !== null) {
                $voucherLines[] = [
                    'acc_no' => $workerAccNo,
                    'acc_name' => $workerName,
                    'amount' => $amount,
                    'sub_details' => $details,
                    'cur_no' => $curNo,
                    'cur_name' => $names[$curNo] ?? null,
                ];
            }

            return $this->ok('تم جلب المسحوبة / Worker withdrawal retrieved', [
                'direction' => 'payment',
                'source' => 'cash',
                'no' => $this->int($r, 'PAYM_ID'),
                'year' => $this->int($r, 'YEAR'),
                'date' => $this->str($r, 'PAY_DATE_ISO'),
                'acc_no' => $workerAccNo,
                'acc_name' => $workerName,
                'amount' => $amount,
                'cur_no' => $curNo,
                'cur_name' => $names[$curNo] ?? null,
                'cur_price' => (float) ($this->num($r, 'CURR_PRICE') ?? 1.0),
                'details' => $details,
                'entry_no' => $entryNo,
                'box_acc_no' => $boxId,
                'box_name' => $boxName,
                'box' => $boxId !== null ? [
                    'acc_no' => $boxId,
                    'acc_name' => $boxName,
                    'cur_no' => $curNo,
                ] : null,
                'voucher_lines' => $voucherLines,
                'editable' => ((int) ($this->int($r, 'POSTED') ?? 0)) === 0,
                'created_by_name' => $this->str($r, 'CREATED_BY_NAME'),
                'amount_words' => ArabicTafkeet::forCurrency((float) $amount, $curNo),
                'entry' => [
                    'entry_no' => $entryNo,
                    'lines' => $lines,
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب المسحوبة / Failed to retrieve worker withdrawal', $e);
        }
    }

    /** إنشاء مسحوبة عاملية جديدة / create a new worker withdrawal */
    public function store(Request $request): JsonResponse
    {
        $payload = $this->payload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        try {
            $result = $this->withNumberRetry(fn (): array => DB::connection('oracle')->transaction(function () use ($payload, $request): array {
                $year = (int) substr((string) $payload['date'], 0, 4);
                $entryNo = FinancePolicy::nextVoucherEntryNo('payment', 'cash', $year);

                EntryLedger::insertHeader($entryNo, (string) $payload['details'], (string) $payload['date'], self::ENTRY_TYPE);
                EntryLedger::insertLines($entryNo, $payload['entry_lines']);
                EntryAudit::created($entryNo, $request);

                [$creatorId] = EntryAudit::who($request, 50);
                $paymId = PayableDocumentWriter::insert($payload, $entryNo, (int) $creatorId, (string) ($payload['box_name'] ?? ''));

                return ['no' => $paymId, 'year' => $year, 'entry_no' => $entryNo, 'source' => 'cash'];
            }));

            $this->logActivity($request, 'worker_withdrawals', 'created', 'worker_withdrawal', "{$result['no']}/{$result['year']}",
                'مسحوبة عاملية — إنشاء سند '.$result['no'].' بمبلغ '.$payload['total']);

            return $this->ok('تم حفظ المسحوبة / Worker withdrawal saved', $result, 201);
        } catch (\Throwable $e) {
            $this->logActivity($request, 'worker_withdrawals', 'create_failed', 'worker_withdrawal', '-', 'فشل إنشاء مسحوبة عاملية', true);

            return $this->errorResponse('خطأ في حفظ المسحوبة / Failed to save worker withdrawal', $e);
        }
    }

    /** تعديل مسحوبة عاملية / update a worker withdrawal */
    public function update(Request $request, int $no, int $year): JsonResponse
    {
        $row = DB::connection('oracle')->selectOne(
            'SELECT PAYM_ID, GLH_ID, POSTED FROM ACCOUNTS.PAYABLE_DOC WHERE PAYM_ID = :no AND YEAR = :yr',
            ['no' => $no, 'yr' => $year]
        );
        if ($row === null) {
            return $this->fail('المسحوبة غير موجودة / Worker withdrawal not found', 404);
        }
        $r = (array) $row;
        if (((int) ($this->int($r, 'POSTED') ?? 0)) !== 0) {
            return $this->fail('المسحوبة مرحّلة ولا يمكن تعديلها / Posted withdrawal cannot be edited', 403);
        }
        $entryNo = (int) ($this->int($r, 'GLH_ID') ?? 0);

        $payload = $this->payload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        try {
            DB::connection('oracle')->transaction(function () use ($payload, $entryNo, $request): void {
                if ($entryNo > 0) {
                    EntryLedger::updateHeader($entryNo, (string) $payload['details'], (string) $payload['date']);
                    EntryLedger::deleteLines($entryNo);
                    EntryLedger::insertLines($entryNo, $payload['entry_lines']);
                    EntryAudit::updated($entryNo, $request);
                }
                [$userId] = EntryAudit::who($request, 50);
                PayableDocumentWriter::updateByEntry($entryNo, $payload, (int) $userId, (string) ($payload['box_name'] ?? ''));
            });

            $this->logActivity($request, 'worker_withdrawals', 'updated', 'worker_withdrawal', "{$no}/{$year}",
                'مسحوبة عاملية — تعديل سند '.$no.' بمبلغ '.$payload['total']);

            return $this->ok('تم تعديل المسحوبة / Worker withdrawal updated', ['no' => $no, 'year' => $year, 'entry_no' => $entryNo, 'source' => 'cash']);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في تعديل المسحوبة / Failed to update worker withdrawal', $e);
        }
    }

    /** حذف مسحوبة عاملية مع قيدها / delete a worker withdrawal and its entry */
    public function destroy(Request $request, int $no, int $year): JsonResponse
    {
        $row = DB::connection('oracle')->selectOne(
            'SELECT PAYM_ID, GLH_ID, POSTED, TOTAL FROM ACCOUNTS.PAYABLE_DOC WHERE PAYM_ID = :no AND YEAR = :yr',
            ['no' => $no, 'yr' => $year]
        );
        if ($row === null) {
            return $this->fail('المسحوبة غير موجودة / Worker withdrawal not found', 404);
        }
        $r = (array) $row;
        if (((int) ($this->int($r, 'POSTED') ?? 0)) !== 0) {
            return $this->fail('المسحوبة مرحّلة ولا يمكن حذفها / Posted withdrawal cannot be deleted', 403);
        }
        $entryNo = (int) ($this->int($r, 'GLH_ID') ?? 0);

        try {
            DB::connection('oracle')->transaction(function () use ($entryNo): void {
                if ($entryNo > 0) {
                    PayableDocumentWriter::deleteByEntry($entryNo);
                    EntryLedger::deleteEntry($entryNo);
                }
            });

            $this->logActivity($request, 'worker_withdrawals', 'deleted', 'worker_withdrawal', "{$no}/{$year}",
                "مسحوبة عاملية — حذف سند {$no}/{$year} بمبلغ ".$this->num($r, 'TOTAL')." — قيد {$entryNo}");

            return $this->ok('تم حذف المسحوبة وقيدها / Worker withdrawal and entry deleted', ['no' => $no, 'year' => $year]);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في حذف المسحوبة / Failed to delete worker withdrawal', $e);
        }
    }

    /** تسجيل طباعة/تصدير مسحوبة / log a print/export activity */
    public function activity(Request $request, int $no, int $year): JsonResponse
    {
        $action = (string) $request->input('action');
        if (! in_array($action, ['printed', 'exported'], true)) {
            return $this->fail('إجراء غير صالح / Invalid activity action', 422);
        }
        $this->logActivity($request, 'worker_withdrawals', $action, 'worker_withdrawal', "{$no}/{$year}",
            ($action === 'printed' ? 'طباعة' : 'تصدير')." مسحوبة عاملية {$no}/{$year}");

        return $this->ok('تم التسجيل / Logged');
    }

    /**
     * التحقق من حمولة المسحوبة وبناء سطور قيدها
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function payload(Request $request): array|JsonResponse
    {
        $date = app(SessionPolicy::class)->dbNow()->format('Y-m-d');
        $validator = Validator::make($request->all(), [
            'details' => 'required|string|max:500',
            'notes' => 'nullable|string|max:500',
            'box_acc_no' => 'required|integer|min:1',
            'lines' => 'required|array|min:1|max:1',
            'lines.*.acc_no' => 'required|integer|min:1',
            'lines.*.amount' => 'required|numeric|gt:0',
            'lines.*.sub_details' => 'nullable|string|max:200',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'بيانات المسحوبة غير صالحة / The worker withdrawal payload is invalid',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $boxAcc = (int) $data['box_acc_no'];
        $userId = (int) ($request->user()?->getAuthIdentifier() ?? 0);

        $custodyAccs = $userId > 0 ? array_map(
            static fn ($r): int => (int) (((array) $r)['ACC_ID'] ?? ((array) $r)['acc_id'] ?? 0),
            DB::connection('oracle')->select(
                'SELECT DISTINCT b.ACC_ID
                   FROM ACCOUNTS.BOX_USR u
                   JOIN ACCOUNTS.BANK_BOX b ON b.B_ID = u.BOX_ID
                  WHERE u.USRID = :user_id AND NVL(u.ACTIVE, 1) = 1 AND b.ACC_ID IS NOT NULL',
                ['user_id' => $userId]
            )
        ) : [];

        if ($custodyAccs === []) {
            return $this->fail('لا توجد حسابات عهد مربوطة بالمستخدم / No custody accounts assigned to the user', 422, ['box_acc_no' => 'missing']);
        }
        if (! in_array($boxAcc, $custodyAccs, true)) {
            return $this->fail('حساب الصندوق المختار ليس من عهد المستخدم / Selected box is not in user custody accounts', 422, ['box_acc_no' => 'invalid_custody']);
        }

        $line = $data['lines'][0];
        $workerAcc = (int) $line['acc_no'];
        $amount = round((float) $line['amount'], 2);

        $isWorker = DB::connection('oracle')->selectOne(
            'SELECT 1 AS OK FROM DUAL WHERE :acc IN (
                SELECT ACC_NO FROM ACCOUNTS.TAILOR_EMPLOYEES WHERE ACC_NO IS NOT NULL
                UNION SELECT ACC_NO FROM ACCOUNTS.CUTTER WHERE ACC_NO IS NOT NULL
                UNION SELECT ACC_NO FROM ACCOUNTS.TAILOR WHERE ACC_NO IS NOT NULL
            )',
            ['acc' => $workerAcc]
        );
        if ($isWorker === null) {
            return $this->fail('الحساب المقابل يجب أن يكون حساب عامل / Counter account must be a worker account', 422, ['acc_no' => 'not_worker']);
        }

        $accounts = EntryLedger::accounts([$boxAcc, $workerAcc]);
        foreach ([$boxAcc, $workerAcc] as $accNo) {
            if (! isset($accounts[$accNo])) {
                return $this->fail("الحساب {$accNo} غير موجود / Unknown account {$accNo}", 422, ['acc_no' => (string) $accNo]);
            }
            if ($accounts[$accNo]['stopped']) {
                return $this->fail("الحساب {$accNo} موقوف / Account {$accNo} is stopped", 422, ['acc_no' => (string) $accNo]);
            }
        }

        $curNo = FinancePolicy::currencyOf($boxAcc);
        $rate = $curNo === FinancePolicy::LOCAL_CURRENCY ? ['price' => 1.0, 'seq' => null] : EntryLedger::latestPrice($curNo);
        $price = (float) ($rate['price'] ?? 1.0);
        $localAmount = round($amount * $price, 2);
        $details = (string) $data['details'];
        $subDetails = (string) ($line['sub_details'] ?? $details);

        $seqPrice = $rate['seq'] ?? null;

        return [
            'date' => $date,
            'details' => $details,
            'notes' => (string) ($data['notes'] ?? 'سلف العاملين'),
            'box_acc_no' => $boxAcc,
            'box_name' => $accounts[$boxAcc]['acc_name'],
            'acc_no' => $workerAcc,
            'total' => $amount,
            'cur_no' => $curNo,
            'price' => $price,
            'entry_lines' => [
                [
                    'acc_no' => $workerAcc,
                    'acc_name' => $accounts[$workerAcc]['acc_name'],
                    'debit' => $localAmount,
                    'credit' => 0.0,
                    'sub_details' => $subDetails,
                    'cur_no' => $curNo,
                    'price' => $price,
                    'seq_price' => $seqPrice,
                    'amount' => $amount,
                    'debit_cur' => $amount,
                    'credit_cur' => 0.0,
                ],
                [
                    'acc_no' => $boxAcc,
                    'acc_name' => $accounts[$boxAcc]['acc_name'],
                    'debit' => 0.0,
                    'credit' => $localAmount,
                    'sub_details' => $details,
                    'cur_no' => $curNo,
                    'price' => $price,
                    'seq_price' => $seqPrice,
                    'amount' => -$amount,
                    'debit_cur' => 0.0,
                    'credit_cur' => $amount,
                ],
            ],
        ];
    }
}
