<?php

namespace App\Http\Controllers\Production;

use App\Support\ActivityLogger;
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
 * التسليم إلى القص — 1 ⇒ 2
 * Delivering to cutting — 1 ⇒ 2.
 */
final class CutDeliveryController extends ProductionBaseController
{
    public function __construct(
        private readonly ProductionQuery $query,
        private readonly ProductionLineWriter $writer,
        private readonly ActivityLogger $audit
    ) {}

    public function invoices(Request $request): JsonResponse
    {
        [$page, $limit] = $this->page($request);

        try {
            [$rows, $total] = $this->query->deliveryInvoices([
                'search' => trim((string) $request->input('search', '')),
                'status' => (string) $request->input('status', 'all'),
                'classification' => (string) $request->input('classification', 'all'),
                'sort' => (string) $request->input('sort', 'asc'),
            ], $page, $limit);

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب الطلبات الجاهزة للقص / Requests ready for cutting retrieved',
                $this->meta($total, $page, $limit)
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الطلبات الجاهزة للقص / Failed to load delivery requests');
        }
    }

    public function pieces(Request $request, int $ohid): JsonResponse
    {
        try {
            $exists = (array) DB::connection('oracle')->selectOne(
                'SELECT COUNT(*) AS C FROM ACCOUNTS.SALES_BILL WHERE OHID = :ohid',
                ['ohid' => $ohid]
            );

            if ((int) ($exists['C'] ?? $exists['c'] ?? 0) === 0) {
                return $this->fail('الفاتورة غير موجودة / The bill was not found', 404);
            }

            $rows = $this->query->pieces(ProductionPolicy::SECTION_TO_CUT, $ohid);

            return $this->ok(
                $this->cleanRows($rows),
                $rows === []
                    ? 'لا توجد قطع جاهزة للتسليم في هذه الفاتورة / No pieces ready for delivery'
                    : 'تم جلب قطع الفاتورة / Bill pieces retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب قطع الفاتورة / Failed to load bill pieces');
        }
    }

    public function cutters(): JsonResponse
    {
        try {
            $rows = $this->query->cuttersForDelivery();

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب قائمة القصاصين / Cutters retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب قائمة القصاصين / Failed to load cutters');
        }
    }

    public function deliver(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cutter_no' => ['required', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.ohid' => ['required', 'integer', 'min:1'],
            'items.*.ohdids' => ['nullable', 'array'],
            'items.*.ohdids.*' => ['integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'بيانات التسليم غير صالحة / The delivery payload is invalid',
                422,
                $validator->errors()->toArray()
            );
        }

        $data = $validator->validated();
        [$userId, $userName] = $this->actor($request);

        try {
            $result = $this->writer->deliver(
                (int) $data['cutter_no'],
                $data['date'] ?? null,
                $data['items'],
                $userId,
                $userName,
                $request
            );

            return $this->ok(
                $result,
                'تم تسليم '.$result['pieces'].' قطعة إلى القص — السند '.$result['document_no']
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر تسليم القطع إلى القص / Failed to deliver pieces');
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
            $result = $this->writer->undoDelivery(
                $data['items'],
                $data['reason'] ?? null,
                $userId,
                $userName,
                $request
            );

            return $this->ok($result, 'تم التراجع عن تسليم '.$result['pieces'].' قطعة');
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر التراجع عن التسليم / Failed to undo the delivery');
        }
    }

    /**
     * كشف الطلبات المسلَّمة للقصاصين في فترة (CUTTING_TO_DET)
     * Delivered-to-cutters report over a range (CUTTING_TO_DET).
     */
    public function reportDet(Request $request): JsonResponse
    {
        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->cutReportDet($from, $to);

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات المسلمة للقصاصين / Delivered-to-cutters report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف التسليم / Failed to load the delivery report');
        }
    }

    /**
     * كشف الطلبات غير المنجَزة حتى تاريخ (CUTTING_TO_UN)
     * Unfinished-at-cutters report up to a date (CUTTING_TO_UN).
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
     * خلاص تسليم القصاصين حسب الموديل (CUTTING_TO_QTY / CUTTING_TO_QTY_ONE)
     * Delivered quantities per model (CUTTING_TO_QTY / CUTTING_TO_QTY_ONE).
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
                'تم جلب خلاص التسليم حسب الموديل / Quantities-per-model report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب خلاص التسليم / Failed to load the quantity report');
        }
    }

    /**
     * الأقمشة الموزَّعة على قصاص محدد
     * Fabrics distributed to one cutter.
     */
    public function distributed(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cutter_no' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'رقم القصاص مطلوب / A cutter number is required',
                422,
                $validator->errors()->toArray()
            );
        }

        try {
            $rows = $this->query->distributedFabrics((int) $validator->validated()['cutter_no']);

            return $this->ok(
                $this->cleanRows($rows),
                $rows === []
                    ? 'لا توجد أقمشة موزعة لهذا القصاص / No fabrics distributed to this cutter'
                    : 'تم جلب الأقمشة الموزعة / Distributed fabrics retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الأقمشة الموزعة / Failed to load distributed fabrics');
        }
    }

    /**
     * تسجيل طباعة الفاتورة — حقول الطباعة في جدول الفاتورة
     * Record an invoice print — the print fields on the bill table.
     */
    public function printed(Request $request, int $billNo, int $year): JsonResponse
    {
        [$userId, $userName] = $this->actor($request);

        try {
            $conn = DB::connection('oracle');
            $updated = $conn->update(
                'UPDATE ACCOUNTS.SALES_BILL
                    SET PRINT_DATE = SYSDATE,
                        PRINT_USER = :user_name,
                        PRINT_TIMES = NVL(PRINT_TIMES, 0) + 1
                  WHERE BILL_NO = :bill_no AND YEAR = :year_no',
                [
                    'user_name' => $userName,
                    'bill_no' => $billNo,
                    'year_no' => $year,
                ]
            );

            if ($updated === 0) {
                return $this->fail('الفاتورة غير موجودة / The bill was not found', 404);
            }

            $this->audit->success('production.bill_printed', [
                'user_id' => $userId,
                'module_code' => 'prod_to_cut',
                'entity_type' => 'production_bill',
                'entity_id' => $billNo.':'.$year,
                'description_ar' => 'طباعة فاتورة التفصيل '.$billNo.'/'.$year.' من قسم التسليم للقص',
            ], $request);

            return $this->ok([
                'bill_no' => $billNo,
                'year' => $year,
                'printed_at' => now()->format('Y-m-d H:i'),
                'printed_by' => $userName,
            ], 'تم تسجيل طباعة الفاتورة / Bill print recorded');
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر تسجيل طباعة الفاتورة / Failed to record the bill print');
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
