<?php

namespace App\Http\Controllers\Production;

use App\Support\ActivityLogger;
use App\Support\Production\TailorLine\TailorLineWriter;
use App\Support\Production\TailorLine\TailorPolicy;
use App\Support\Production\TailorLine\TailorQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;

/**
 * التسليم إلى الخياط — 4 ⇒ 6
 * Delivering to the tailor — 4 ⇒ 6.
 */
final class TailorDeliveryController extends TailorBaseController
{
    public function __construct(
        private readonly TailorQuery $query,
        private readonly TailorLineWriter $writer,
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
                'تم جلب الطلبات الجاهزة للخياطة / Requests ready for tailoring retrieved',
                $this->meta($total, $page, $limit)
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الطلبات الجاهزة للخياطة / Failed to load delivery requests');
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

            $rows = $this->query->pieces(TailorPolicy::SECTION_TO_TAILOR, $ohid);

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

    public function tailors(): JsonResponse
    {
        try {
            $rows = $this->query->tailorsForDelivery();

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب قائمة الخياطين / Tailors retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب قائمة الخياطين / Failed to load tailors');
        }
    }

    public function deliver(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tailor_no' => ['required', 'integer', 'min:1'],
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
                (int) $data['tailor_no'],
                $data['date'] ?? null,
                $data['items'],
                $userId,
                $userName,
                $request
            );

            return $this->ok(
                $result,
                'تم تسليم '.$result['pieces'].' قطعة إلى الخياط — السند '.$result['document_no']
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر تسليم القطع إلى الخياط / Failed to deliver pieces');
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

    public function reportDet(Request $request): JsonResponse
    {
        $tailorNo = $request->input('tailor_no');

        try {
            [$from, $to] = $this->range($request);

            if ($tailorNo !== null && $tailorNo !== '') {
                $rows = $this->query->tailorReportDetFor((int) $tailorNo, $from, $to);
            } else {
                $rows = $this->query->tailorReportDet($from, $to);
            }

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات المسلمة للخياطين / Delivered-to-tailors report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف التسليم / Failed to load the delivery report');
        }
    }

    public function reportUn(Request $request): JsonResponse
    {
        $tailorNo = $request->input('tailor_no');

        try {
            $to = $this->dateParam($request, 'to');
            $rows = $this->query->tailorReportUn(
                $to,
                $tailorNo !== null && $tailorNo !== '' ? (int) $tailorNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات غير المنجزة / Unfinished report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف غير المنجز / Failed to load the unfinished report');
        }
    }

    public function reportQty(Request $request): JsonResponse
    {
        $tailorNo = $request->input('tailor_no');

        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->tailorReportQty(
                $from,
                $to,
                $tailorNo !== null && $tailorNo !== '' ? (int) $tailorNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب خلاص التسليم حسب الموديل / Quantities-per-model report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب خلاص التسليم / Failed to load the quantity report');
        }
    }

    public function distributed(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tailor_no' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'رقم الخياط مطلوب / A tailor number is required',
                422,
                $validator->errors()->toArray()
            );
        }

        try {
            $rows = $this->query->distributedFabrics((int) $validator->validated()['tailor_no']);

            return $this->ok(
                $this->cleanRows($rows),
                $rows === []
                    ? 'لا توجد أقمشة موزعة لهذا الخياط / No fabrics distributed to this tailor'
                    : 'تم جلب الأقمشة الموزعة / Distributed fabrics retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الأقمشة الموزعة / Failed to load distributed fabrics');
        }
    }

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

            $this->audit->success('production.tailor_bill_printed', [
                'user_id' => $userId,
                'module_code' => 'prod_to_tailor',
                'entity_type' => 'production_bill',
                'entity_id' => $billNo.':'.$year,
                'description_ar' => 'طباعة فاتورة التفصيل '.$billNo.'/'.$year.' من قسم التسليم للخياط',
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
     * @return array{0: string, 1: string}
     */
    private function range(Request $request): array
    {
        return [$this->dateParam($request, 'from'), $this->dateParam($request, 'to')];
    }

    private function dateParam(Request $request, string $key): string
    {
        $value = (string) $request->input($key, '');

        if (! preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $value)) {
            throw new InvalidArgumentException('التاريخ مطلوب بصيغة DD/MM/YYYY في الحقل '.$key);
        }

        return $value;
    }
}
