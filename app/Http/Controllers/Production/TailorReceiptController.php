<?php

namespace App\Http\Controllers\Production;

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
 * الاستلام من الخياط — 6 ⇒ 8، مع حركتي صرف وتوريد
 * Receiving from the tailor — 6 ⇒ 8, with an issue/receipt pair.
 */
final class TailorReceiptController extends TailorBaseController
{
    public function __construct(
        private readonly TailorQuery $query,
        private readonly TailorLineWriter $writer
    ) {}

    public function tailors(): JsonResponse
    {
        try {
            $rows = $this->query->tailorsWithWork();

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب الخياطين الذين لديهم قطع / Tailors holding pieces retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الخياطين / Failed to load tailors');
        }
    }

    public function invoices(Request $request): JsonResponse
    {
        [$page, $limit] = $this->page($request);
        $tailorNo = $request->filled('tailor_no') ? (int) $request->input('tailor_no') : null;

        try {
            [$rows, $total] = $this->query->receiptInvoices([
                'search' => trim((string) $request->input('search', '')),
                'tailor_no' => $tailorNo !== null && $tailorNo > 0 ? $tailorNo : null,
                'status' => (string) $request->input('status', 'all'),
                'classification' => (string) $request->input('classification', 'all'),
                'sort' => (string) $request->input('sort', 'asc'),
            ], $page, $limit);

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب القطع الموجودة عند الخياطين / Pieces at tailors retrieved',
                $this->meta($total, $page, $limit)
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب القطع من الخياط / Failed to load pieces from the tailor');
        }
    }

    public function pieces(Request $request, int $ohid): JsonResponse
    {
        $tailorNo = $request->filled('tailor_no') ? (int) $request->input('tailor_no') : null;

        try {
            $exists = (array) DB::connection('oracle')->selectOne(
                'SELECT COUNT(*) AS C FROM ACCOUNTS.SALES_BILL WHERE OHID = :ohid',
                ['ohid' => $ohid]
            );

            if ((int) ($exists['C'] ?? $exists['c'] ?? 0) === 0) {
                return $this->fail('الفاتورة غير موجودة / The bill was not found', 404);
            }

            $rows = $this->query->pieces(
                TailorPolicy::SECTION_FROM_TAILOR,
                $ohid,
                $tailorNo !== null && $tailorNo > 0 ? $tailorNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                $rows === []
                    ? 'لا توجد قطع عند هذا الخياط في الفاتورة / No pieces at this tailor'
                    : 'تم جلب قطع الفاتورة / Bill pieces retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب قطع الفاتورة / Failed to load bill pieces');
        }
    }

    public function receive(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tailor_no' => ['required', 'integer', 'min:1'],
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
                (int) $data['tailor_no'],
                (string) $data['date'],
                $data['items'],
                $userId,
                $userName,
                $request
            );

            return $this->ok(
                $result,
                'تم استلام '.$result['pieces'].' قطعة من الخياط — السند '.$result['document_no']
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر استلام القطع من الخياط / Failed to receive pieces');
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

    public function received(Request $request): JsonResponse
    {
        $tailorNo = (int) $request->input('tailor_no', 0);

        if ($tailorNo < 1) {
            return $this->fail('رقم الخياط مطلوب / The tailor number is required', 422);
        }

        try {
            return $this->ok(
                $this->cleanRows($this->query->receivedFabrics($tailorNo)),
                'تم جلب الأقمشة المستلمة من الخياط / Fabrics handed over by the tailor retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب الأقمشة المستلمة / Failed to load the handed-over fabrics');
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
                'تم جلب كشف الطلبات المستلمة من الخياطين / Received-from-tailors report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف الاستلام / Failed to load the receipt report');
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
                'تم جلب خلاص الاستلام حسب الموديل / Received quantities-per-model report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب خلاص الاستلام / Failed to load the receipt quantity report');
        }
    }

    public function reportQtyOne(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tailor_no' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->fail('رقم الخياط مطلوب / The tailor number is required', 422,
                $validator->errors()->toArray());
        }

        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->tailorReceiptReportQtyOne($from, $to, (int) $request->input('tailor_no'));

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب خلاص استلام الخياط / One-tailor receipt summary retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب خلاص استلام الخياط / Failed to load the one-tailor receipt summary');
        }
    }

    public function reportDone(Request $request): JsonResponse
    {
        $tailorNo = $request->input('tailor_no');

        try {
            [$from, $to] = $this->range($request);
            $rows = $this->query->tailorReceiptReportDone(
                $from,
                $to,
                $tailorNo !== null && $tailorNo !== '' ? (int) $tailorNo : null
            );

            return $this->ok(
                $this->cleanRows($rows),
                'تم جلب كشف الطلبات المنجزة / Finished-orders report retrieved'
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر جلب كشف المنجز / Failed to load the finished report');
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
