<?php

namespace App\Http\Controllers\Production;

use App\Support\Production\TailorLine\TailorLineWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * التحويل بين الخياطين — 6 ⇒ 6
 * Transferring between tailors — 6 ⇒ 6.
 */
final class TailorTransferController extends TailorBaseController
{
    public function __construct(
        private readonly TailorLineWriter $writer
    ) {}

    public function transfer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ohdid' => ['required', 'integer', 'min:1'],
            'new_tailor_no' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->fail(
                'بيانات التحويل غير صالحة: رقم القماش والخياط الجديد وسبب التحويل (حتى 100 حرف) مطلوبة / '
                .'The transfer payload is invalid: fabric id, new tailor number and a reason (up to 100 chars) are required',
                422,
                $validator->errors()->toArray()
            );
        }

        $data = $validator->validated();
        [$userId, $userName] = $this->actor($request);

        try {
            $result = $this->writer->transferToTailor(
                (int) $data['ohdid'],
                (int) $data['new_tailor_no'],
                (string) $data['reason'],
                $userId,
                $userName,
                $request
            );

            return $this->ok(
                $result,
                'تم تحويل القماش إلى الخياط الجديد — السند '.$result['document_no']
            );
        } catch (Throwable $e) {
            return $this->handle($e, 'تعذر تحويل القماش / Failed to transfer the fabric');
        }
    }
}
