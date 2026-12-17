<?php

namespace App\Http\Controllers\Production;

use App\Support\Production\ProductionLineWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * التحويل بين القصاصين — 2 ⇒ 2
 * Transferring between cutters — 2 ⇒ 2.
 *
 * القراءة تعاد من نقطة التسليم الموزَّعة `/production/cut-delivery/distributed` — لا نقطة قراءة هنا.
 * Reads are served by the extended distributed endpoint — no read endpoint lives here.
 *
 * القديم لا يلغي أي حركة: التحويل = حركة تسليم جديدة للقصاص الجديد + كتابة
 * `CUTTER_NO_OLD` و`RESON_CHANG` في القطعة فقط.
 * The legacy flow cancels nothing: a transfer is a fresh delivery movement for the new
 * cutter plus `CUTTER_NO_OLD` and `RESON_CHANG` written on the piece only.
 */
final class CutTransferController extends ProductionBaseController
{
    public function __construct(
        private readonly ProductionLineWriter $writer
    ) {}

    public function transfer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ohdid' => ['required', 'integer', 'min:1'],
            'new_cutter_no' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'بيانات التحويل غير صالحة: رقم القماش والقصاص الجديد وسبب التحويل (حتى 100 حرف) مطلوبة / '
                .'The transfer payload is invalid: fabric id, new cutter number and a reason (up to 100 chars) are required',
                422,
                $validator->errors()->toArray()
            );
        }

        $data = $validator->validated();
        [$userId, $userName] = $this->actor($request);

        try {
            $result = $this->writer->transferToCutter(
                (int) $data['ohdid'],
                (int) $data['new_cutter_no'],
                (string) $data['reason'],
                $userId,
                $userName,
                $request
            );

            return $this->ok(
                $result,
                'تم تحويل القماش إلى القصاص الجديد — السند '.$result['document_no']
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر تحويل القماش / Failed to transfer the fabric');
        }
    }
}
