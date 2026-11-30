<?php

namespace App\Http\Controllers\Production;

use App\Support\Production\ProductionLineWriter;
use App\Support\Production\ProductionPolicy;
use App\Support\Production\ProductionQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

/**
 * الاستلام من القص — 2 ⇒ 4، مع حركتي صرف وتوريد
 * Receiving from cutting — 2 ⇒ 4, with an issue/receipt pair.
 */
final class CutReceiptController extends ProductionBaseController
{
    public function __construct(
        private readonly ProductionQuery $query,
        private readonly ProductionLineWriter $writer
    ) {}

    public function cutters(): JsonResponse
    {
        try {
            $rows = $this->query->cuttersWithWork();

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب القصاصين الذين لديهم قطع / Cutters holding pieces retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب القصاصين / Failed to load cutters');
        }
    }

    public function invoices(Request $request): JsonResponse
    {
        [$page, $limit] = $this->page($request);
        $cutterNo = $request->filled('cutter_no') ? (int) $request->input('cutter_no') : null;

        try {
            [$rows, $total] = $this->query->receiptInvoices([
                'search' => trim((string) $request->input('search', '')),
                'cutter_no' => $cutterNo !== null && $cutterNo > 0 ? $cutterNo : null,
                'status' => (string) $request->input('status', 'all'),
                'classification' => (string) $request->input('classification', 'all'),
                'sort' => (string) $request->input('sort', 'asc'),
            ], $page, $limit);

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب القطع الموجودة عند القصاصين / Pieces at cutters retrieved',
                $this->meta($total, $page, $limit)
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب القطع من القص / Failed to load pieces from cutting');
        }
    }

    public function pieces(Request $request, int $ohid): JsonResponse
    {
        $cutterNo = $request->filled('cutter_no') ? (int) $request->input('cutter_no') : null;

        try {
            $exists = (array) DB::connection('oracle')->selectOne(
                'SELECT COUNT(*) AS C FROM ACCOUNTS.SALES_BILL WHERE OHID = :ohid',
                ['ohid' => $ohid]
            );

            if ((int) ($exists['C'] ?? $exists['c'] ?? 0) === 0) {
                return $this->fail('الفاتورة غير موجودة / The bill was not found', 404);
            }

            $rows = $this->query->pieces(
                ProductionPolicy::SECTION_FROM_CUT,
                $ohid,
                $cutterNo !== null && $cutterNo > 0 ? $cutterNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                $rows === []
                    ? 'لا توجد قطع عند هذا القصاص في الفاتورة / No pieces at this cutter'
                    : 'تم جلب قطع الفاتورة / Bill pieces retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب قطع الفاتورة / Failed to load bill pieces');
        }
    }

    public function receive(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cutter_no' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.ohid' => ['required', 'integer', 'min:1'],
            'items.*.ohdids' => ['nullable', 'array'],
            'items.*.ohdids.*' => ['integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'بيانات الاستلام غير صالحة / The receipt payload is invalid',
                422,
                $validator->errors()->toArray()
            );
        }

        $data = $validator->validated();
        [$userId, $userName] = $this->actor($request);

        try {
            $result = $this->writer->receive(
                (int) $data['cutter_no'],
                (string) $data['date'],
                $data['items'],
                $userId,
                $userName,
                $request
            );

            return $this->ok(
                $result,
                'تم استلام '.$result['pieces'].' قطعة من القص — السند '.$result['document_no']
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر استلام القطع من القص / Failed to receive pieces');
        }
    }

    public function undo(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.ohid' => ['required', 'integer', 'min:1'],
            'items.*.ohdids' => ['nullable', 'array'],
            'items.*.ohdids.*' => ['integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'بيانات التراجع غير صالحة / The undo payload is invalid',
                422,
                $validator->errors()->toArray()
            );
        }

        $data = $validator->validated();
        [$userId, $userName] = $this->actor($request);

        try {
            $result = $this->writer->undoReceipt(
                $data['items'],
                $data['reason'] ?? null,
                $userId,
                $userName,
                $request
            );

            return $this->ok($result, 'تم التراجع عن استلام '.$result['pieces'].' قطعة');
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر التراجع عن الاستلام / Failed to undo the receipt');
        }
    }

    /**
     * الأقمشة المسلَّمة من قصاص — المستلمة من القص والتي لم تنتقل للمرحلة التالية
     * Fabrics handed over by one cutter — received, not yet moved on.
     */
    public function received(Request $request): JsonResponse
    {
        $cutterNo = (int) $request->input('cutter_no', 0);

        if ($cutterNo < 1) {
            return $this->fail('رقم القصاص مطلوب / The cutter number is required', 422);
        }

        try {
            return $this->ok(
                $this->cleanRows($this->query->receivedFabrics($cutterNo)),
                'تم جلب الأقمشة المسلمة من القصاص / Fabrics handed over by the cutter retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الأقمشة المسلمة / Failed to load the handed-over fabrics');
        }
    }

    /**
     * كشف الطلبات المستلمه من القصاصين في فترة (CUTTING_TO_DET)
     * Received-from-cutters report over a range (CUTTING_TO_DET).
     */
    public function reportDet(Request $request): JsonResponse
    {
        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->cutReportDet($from, $to);

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات المستلمة من القصاصين / Received-from-cutters report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف الاستلام / Failed to load the receipt report');
        }
    }

    /**
     * خلاص استلام القصاصين حسب الموديل (CUTTING_TO_QTY)
     * Received quantities per model (CUTTING_TO_QTY).
     */
    public function reportQty(Request $request): JsonResponse
    {
        $cutterNo = $request->input('cutter_no');

        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->cutReportQty(
                $from,
                $to,
                $cutterNo !== null && $cutterNo !== '' ? (int) $cutterNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب خلاص الاستلام حسب الموديل / Received quantities-per-model report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب خلاص الاستلام / Failed to load the receipt quantity report');
        }
    }

    /**
     * خلاص استلام قصاص واحد — رصيد مرحّل وحركات الفترة (CUTTING_FROM_QTY_ONE)
     * One-cutter receipt summary (CUTTING_FROM_QTY_ONE).
     */
    public function reportQtyOne(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cutter_no' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->fail('رقم القصاص مطلوب / The cutter number is required', 422,
                $validator->errors()->toArray());
        }

        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->cutReceiptReportQtyOne($from, $to, (int) $request->input('cutter_no'));

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب خلاص استلام القصاص / One-cutter receipt summary retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب خلاص استلام القصاص / Failed to load the one-cutter receipt summary');
        }
    }

    /**
     * كشف الطلبات المنجَزة للقصاصين في فترة (CUTTING_FROM_DONE_AMT)
     * Finished-at-cutters report for a range (CUTTING_FROM_DONE_AMT).
     */
    public function reportDone(Request $request): JsonResponse
    {
        $cutterNo = $request->input('cutter_no');

        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->cutReceiptReportDone(
                $from,
                $to,
                $cutterNo !== null && $cutterNo !== '' ? (int) $cutterNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات المنجزة / Finished-orders report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف المنجز / Failed to load the finished report');
        }
    }

    /**
     * كشف الطلبات غير المنجَزة حتى تاريخ (CUTTING_TO_UN)
     * Unfinished-orders report up to a date (CUTTING_TO_UN).
     */
    public function reportUn(Request $request): JsonResponse
    {
        $cutterNo = $request->input('cutter_no');

        try {
            $to = $this->dateParam($request, 'to');
            $rows = $this->query->cutReportUn(
                $to,
                $cutterNo !== null && $cutterNo !== '' ? (int) $cutterNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات غير المنجزة / Unfinished report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف غير المنجز / Failed to load the unfinished report');
        }
    }

    /**
     * فترة من تاريخين بصيغة DD/MM/YYYY — التحقق مع رسالة عربية
     * A from/to range in DD/MM/YYYY — validated with an Arabic message.
     *
     * @return array{0: string, 1: string}
     */
    private function range(Request $request): array
    {
        return [$this->dateParam($request, 'from'), $this->dateParam($request, 'to')];
    }

    /**
     * تاريخ مفرد بصيغة DD/MM/YYYY
     * A single DD/MM/YYYY date parameter.
     */
    private function dateParam(Request $request, string $key): string
    {
        $value = (string) $request->input($key, '');

        if (! preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $value)) {
            throw new InvalidArgumentException('التاريخ مطلوب بصيغة DD/MM/YYYY في الحقل '.$key);
        }

        return $value;
    }
}
