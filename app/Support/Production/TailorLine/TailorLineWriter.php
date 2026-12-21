<?php

namespace App\Support\Production\TailorLine;

use App\Support\ActivityLogger;
use App\Support\ArabicEncoding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * كاتب مستندات أقسام الخياطين في خط الإنتاج — كل كتابة تمر من هنا
 * The tailor-line document writer — every write passes through here.
 *
 * الحركات تُكتب في نفس جدولي CUTING_TRANSM/D بعمود CUTTER_NO يحمل رقم الخياط (مقيس من القديم).
 * Movements go into the same CUTING_TRANSM/D tables with CUTTER_NO carrying the tailor number
 * (measured from the legacy system).
 */
final class TailorLineWriter
{
    public function __construct(private readonly ActivityLogger $audit) {}

    /**
     * تسليم قطع إلى خياط — 4 ⇒ 6، رأس واحد وتفصيلان لكل قطعة (صرف من الرئيسي + توريد للخياطة)
     * Deliver pieces to a tailor — 4 ⇒ 6, one header and two details per piece
     * (issue from main + receipt into tailoring), matching the legacy rows.
     *
     * @param  list<array{ohid: int, ohdids?: list<int>}>  $items
     * @return array{document_no: int, pieces: int, invoices: int}
     */
    public function deliver(
        int $tailorNo,
        ?string $date,
        array $items,
        ?int $userId,
        ?string $userName,
        ?Request $request
    ): array {
        $tailor = $this->tailor($tailorNo);
        $date = $this->dateOrToday($date);
        $conn = DB::connection('oracle');

        $conn->beginTransaction();

        try {
            $this->lockNumbering();

            $pieces = $this->resolvePieces(TailorPolicy::SECTION_TO_TAILOR, $items);
            $masterId = $this->nextMasterId();
            $first = $pieces[0];

            $this->insertMaster([
                'mid' => $masterId,
                'bill_no' => (int) $this->value($first, 'BILL_NO'),
                'year' => (int) $this->value($first, 'YEAR'),
                'date' => $date,
                'dept' => $this->dept('tailoring'),
                'ordsid' => TailorPolicy::STATUS_AT_TAILOR,
                'cutter_no' => $tailorNo,
                'pieces' => count($pieces),
                'details' => $this->arabic('تسليم للخياط   '.$tailor, 200),
                'user_id' => $userId,
                'user_name' => $userName,
            ]);

            foreach ($pieces as $piece) {
                $ohdid = (int) $this->value($piece, 'OHDID');
                $ohid = (int) $this->value($piece, 'OHID');
                $billNo = (int) $this->value($piece, 'BILL_NO');
                $year = (int) $this->value($piece, 'YEAR');

                // 1) صرف من المخزن الرئيسي (تم التجهيز1) — الحالة الوسيطة 5
                $this->insertDetail([
                    'did' => $this->nextDetailId(),
                    'mid' => $masterId,
                    'bill_no' => $billNo,
                    'year' => $year,
                    'type' => $this->type('out'),
                    'date' => $date,
                    'dept' => $this->dept('main'),
                    'detail' => $this->arabic('تم التجهيز 1   '.$ohdid, 100),
                    'sanf_no' => $this->numeric($this->value($piece, 'SANF_NO')),
                    'sanf_dno' => $this->numeric($this->value($piece, 'SANF_DNO')),
                    'ohid' => $ohid,
                    'ohdid' => $ohdid,
                    'ordsid' => TailorPolicy::STATUS_TO_TAILOR,
                    'cutter_no' => $tailorNo,
                    'user_id' => $userId,
                    'user_name' => $userName,
                ]);

                // 2) توريد إلى مخزن الخياطة — الحالة 6
                $this->insertDetail([
                    'did' => $this->nextDetailId(),
                    'mid' => $masterId,
                    'bill_no' => $billNo,
                    'year' => $year,
                    'type' => $this->type('in'),
                    'date' => $date,
                    'dept' => $this->dept('tailoring'),
                    'detail' => $this->arabic('تسليم للخياط   '.$tailor, 100),
                    'sanf_no' => $this->numeric($this->value($piece, 'SANF_NO')),
                    'sanf_dno' => $this->numeric($this->value($piece, 'SANF_DNO')),
                    'ohid' => $ohid,
                    'ohdid' => $ohdid,
                    'ordsid' => TailorPolicy::STATUS_AT_TAILOR,
                    'cutter_no' => $tailorNo,
                    'user_id' => $userId,
                    'user_name' => $userName,
                ]);

                $affected = $conn->update(
                    'UPDATE ACCOUNTS.MULTI_CLOTHS
                        SET ORDSDID = 6,
                            TIME1 = TO_CHAR(SYSDATE, \'HH24:MI\'),
                            TAILOR_NO1 = :tailor_no,
                            UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSDID = 4',
                    [
                        'tailor_no' => $tailorNo,
                        'ohdid' => $ohdid,
                        'user_name' => $this->oracleText($userName, 20),
                    ]
                );

                if ($affected !== 1) {
                    throw new TailorConflictException(
                        'تغيّرت حالة إحدى القطع قبل التسليم، حدّث القائمة.',
                        ['ohdid' => $ohdid, 'expected' => TailorPolicy::STATUS_RECEIVED_FROM_CUT]
                    );
                }
            }

            $invoiceIds = $this->invoiceIds($pieces);
            foreach ($invoiceIds as $ohid) {
                $this->recomputeInvoiceStatus($ohid);
            }

            $this->audit->success('production.deliver_tailor', [
                'user_id' => $userId,
                'module_code' => 'prod_to_tailor',
                'entity_type' => 'production_document',
                'entity_id' => $masterId,
                'description_ar' => $this->clip(
                    'تسليم '.count($pieces).' قطعة إلى الخياط '.$tailor.' — السند '.$masterId,
                    480
                ),
            ], $request);

            $conn->commit();

            return [
                'document_no' => $masterId,
                'pieces' => count($pieces),
                'invoices' => count($invoiceIds),
            ];
        } catch (Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }

    /**
     * استلام قطع من خياط — 6 ⇒ 8، صرف من الخياطة + توريد للرئيسي، مع تسعير TAILOR_DETAILS
     * Receive pieces from a tailor — 6 ⇒ 8, issue from tailoring + receipt into main,
     * pricing from TAILOR_DETAILS when unset.
     *
     * @param  list<array{ohid: int, ohdids?: list<int>}>  $items
     * @return array{document_no: int, pieces: int, invoices: int}
     */
    public function receive(
        int $tailorNo,
        string $date,
        array $items,
        ?int $userId,
        ?string $userName,
        ?Request $request
    ): array {
        $tailor = $this->tailor($tailorNo);
        $conn = DB::connection('oracle');

        $conn->beginTransaction();

        try {
            $this->lockNumbering();

            $pieces = $this->resolvePieces(
                TailorPolicy::SECTION_FROM_TAILOR,
                $items,
                $tailorNo
            );
            $masterId = $this->nextMasterId();
            $first = $pieces[0];

            $this->insertMaster([
                'mid' => $masterId,
                'bill_no' => (int) $this->value($first, 'BILL_NO'),
                'year' => (int) $this->value($first, 'YEAR'),
                'dat' => $date,
                'dept' => $this->dept('main'),
                'ordsid' => TailorPolicy::STATUS_RECEIVED_FROM_TAILOR,
                'cutter_no' => $tailorNo,
                'pieces' => count($pieces),
                'details' => $this->arabic('استلام من الخياط   '.$tailor, 200),
                'user_id' => $userId,
                'user_name' => $userName,
            ]);

            foreach ($pieces as $piece) {
                $ohdid = (int) $this->value($piece, 'OHDID');
                $ohid = (int) $this->value($piece, 'OHID');
                $billNo = (int) $this->value($piece, 'BILL_NO');
                $year = (int) $this->value($piece, 'YEAR');

                // تاريخ التسليم إلى الخياط = تاريخ حركة ORDSID=6
                $deliveredRow = (array) $conn->selectOne(
                    'SELECT TO_CHAR(MAX(DDATE), \'YYYY-MM-DD\') AS D FROM ACCOUNTS.CUTING_TRANSD
                      WHERE OHDID = :ohdid AND ORDSID = 6 AND NVL(CANCEL, 0) <> 1',
                    ['ohdid' => $ohdid]
                );
                $deliveredAt = (string) ($deliveredRow['D'] ?? $deliveredRow['d'] ?? '');

                if ($deliveredAt !== '' && $date < $deliveredAt) {
                    throw new TailorConflictException(
                        'تاريخ الاستلام لا يسبق تاريخ التسليم إلى الخياط.',
                        ['ohdid' => $ohdid, 'delivered_at' => $deliveredAt, 'date' => $date]
                    );
                }

                // 1) صرف من مخزن الخياطة (تم الخياط) — الحالة الوسيطة 7
                $this->insertDetail([
                    'did' => $this->nextDetailId(),
                    'mid' => $masterId,
                    'bill_no' => $billNo,
                    'year' => $year,
                    'type' => $this->type('out'),
                    'date' => $date,
                    'dept' => $this->dept('tailoring'),
                    'detail' => $this->arabic('تم الخياط   '.$tailor, 100),
                    'sanf_no' => $this->numeric($this->value($piece, 'SANF_NO')),
                    'sanf_dno' => $this->numeric($this->value($piece, 'SANF_DNO')),
                    'ohid' => $ohid,
                    'ohdid' => $ohdid,
                    'ordsid' => TailorPolicy::STATUS_TAILOR_DONE,
                    'cutter_no' => $tailorNo,
                    'user_id' => $userId,
                    'user_name' => $userName,
                ]);

                // 2) توريد إلى المخزن الرئيسي — الحالة 8
                $this->insertDetail([
                    'did' => $this->nextDetailId(),
                    'mid' => $masterId,
                    'bill_no' => $billNo,
                    'year' => $year,
                    'type' => $this->type('in'),
                    'date' => $date,
                    'dept' => $this->dept('main'),
                    'detail' => $this->arabic('استلام من الخياط   '.$tailor, 100),
                    'sanf_no' => $this->numeric($this->value($piece, 'SANF_NO')),
                    'sanf_dno' => $this->numeric($this->value($piece, 'SANF_DNO')),
                    'ohid' => $ohid,
                    'ohdid' => $ohdid,
                    'ordsid' => TailorPolicy::STATUS_RECEIVED_FROM_TAILOR,
                    'cutter_no' => $tailorNo,
                    'user_id' => $userId,
                    'user_name' => $userName,
                ]);

                $affected = $conn->update(
                    'UPDATE ACCOUNTS.MULTI_CLOTHS
                        SET ORDSDID = 8,
                            TAILOR_DONE = 1,
                            TAILOR_DATE = TO_DATE(:dat, \'YYYY-MM-DD\'),
                            TIME1 = TO_CHAR(SYSDATE, \'HH24:MI\'),
                            TAILOR_PCS_PRICE1 = NVL(TAILOR_PCS_PRICE1,
                                (SELECT MAX(td.PIECE_PRICE)
                                   FROM ACCOUNTS.TAILOR_DETAILS td, ACCOUNTS.SALES_BILL sb
                                  WHERE td.TAILOR_NO = :tailor_no
                                    AND td.STYLE_NO = MULTI_CLOTHS.SHAPE_STYLE_NO
                                    AND td.CUST_GROUP_ID = sb.GROUP_NO
                                    AND sb.OHID = MULTI_CLOTHS.OHID)),
                            UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSDID = 6',
                    [
                        'dat' => $date,
                        'tailor_no' => $tailorNo,
                        'ohdid' => $ohdid,
                        'user_name' => $this->oracleText($userName, 20),
                    ]
                );

                if ($affected !== 1) {
                    throw new TailorConflictException(
                        'تغيّرت حالة إحدى القطع قبل الاستلام، حدّث القائمة.',
                        ['ohdid' => $ohdid, 'expected' => TailorPolicy::STATUS_AT_TAILOR]
                    );
                }
            }

            $invoiceIds = $this->invoiceIds($pieces);
            foreach ($invoiceIds as $ohid) {
                $this->recomputeInvoiceStatus($ohid);
            }

            $this->audit->success('production.receive_tailor', [
                'user_id' => $userId,
                'module_code' => 'prod_from_tailor',
                'entity_type' => 'production_document',
                'entity_id' => $masterId,
                'description_ar' => $this->clip(
                    'استلام '.count($pieces).' قطعة من الخياط '.$tailor.' — السند '.$masterId,
                    480
                ),
            ], $request);

            $conn->commit();

            return [
                'document_no' => $masterId,
                'pieces' => count($pieces),
                'invoices' => count($invoiceIds),
            ];
        } catch (Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }

    /**
     * تحويل قطعة من خياط إلى آخر — 6 ⇒ 6، حركة جديدة بلا إلغاء القديمة
     * Transfer a piece between tailors — 6 ⇒ 6, a fresh movement with history kept.
     *
     * @return array{document_no: int, ohdid: int, old_tailor_no: int, new_tailor_no: int}
     */
    public function transferToTailor(
        int $ohdid,
        int $newTailorNo,
        string $reason,
        ?int $userId,
        ?string $userName,
        ?Request $request
    ): array {
        $newTailor = $this->tailor($newTailorNo);
        $conn = DB::connection('oracle');

        $conn->beginTransaction();

        try {
            $this->lockNumbering();

            $piece = (array) $conn->selectOne(
                'SELECT mc.OHDID, mc.OHID, mc.BILL_NO, mc.YEAR, mc.SANF_NO, mc.SANF_DNO,
                        mc.ORDSDID, mc.TAILOR_NO1,
                        NVL(sb.BILLS_KINDS, 1) AS BILLS_KINDS
                   FROM ACCOUNTS.MULTI_CLOTHS mc
                   JOIN ACCOUNTS.SALES_BILL sb ON sb.OHID = mc.OHID
                  WHERE mc.OHDID = :ohdid
                    AND NVL(mc.F_CANCEL, 0) = 0',
                ['ohdid' => $ohdid]
            );

            if ($piece === [] || $this->value($piece, 'OHDID') === null) {
                throw new TailorConflictException('القطعة غير موجودة.', ['ohdid' => $ohdid]);
            }

            if ((int) $this->value($piece, 'ORDSDID') !== TailorPolicy::STATUS_AT_TAILOR) {
                throw new TailorConflictException(
                    'القطعة لم تعد عند الخياط، حدّث القائمة.',
                    ['ohdid' => $ohdid, 'expected' => TailorPolicy::STATUS_AT_TAILOR]
                );
            }

            $kinds = (int) $this->value($piece, 'BILLS_KINDS');

            if (in_array($kinds, [2, 3, 4], true)) {
                throw new TailorConflictException(
                    'الفاتورة موقوفة أو ملغية أو معلقة، لا يمكن تحويل قطعها.',
                    ['ohdid' => $ohdid, 'bills_kinds' => $kinds]
                );
            }

            $oldTailorNo = (int) $this->value($piece, 'TAILOR_NO1');

            if ($oldTailorNo <= 0) {
                throw new TailorConflictException(
                    'القطعة غير مرتبطة بخياط، لا يمكن تحويلها.',
                    ['ohdid' => $ohdid]
                );
            }

            $oldTailor = $this->tailor($oldTailorNo);

            if ($newTailorNo === $oldTailorNo) {
                throw new \InvalidArgumentException('الخياط الجديد هو نفسه الخياط الحالي.');
            }

            // أحدث حركة تسليم (ORDSID=6) يجب أن تكون للخياط الحالي
            $latest = (array) $conn->selectOne(
                'SELECT CUTTER_NO
                   FROM (SELECT CUTTER_NO
                           FROM ACCOUNTS.CUTING_TRANSD
                          WHERE OHDID = :ohdid AND ORDSID = :ordsid
                          ORDER BY TR_INV_D_ID DESC)
                  WHERE ROWNUM = 1',
                ['ohdid' => $ohdid, 'ordsid' => TailorPolicy::STATUS_AT_TAILOR]
            );

            if ($latest === [] || (int) $this->value($latest, 'CUTTER_NO') !== $oldTailorNo) {
                throw new TailorConflictException(
                    'تحوّلت القطعة للتو أو تغيّرت حركتها، حدّث القائمة.',
                    ['ohdid' => $ohdid]
                );
            }

            $masterId = $this->nextMasterId();
            $date = $this->dateOrToday(null);

            $this->insertMaster([
                'mid' => $masterId,
                'bill_no' => (int) $this->value($piece, 'BILL_NO'),
                'year' => (int) $this->value($piece, 'YEAR'),
                'date' => $date,
                'dept' => $this->dept('tailoring'),
                'ordsid' => TailorPolicy::STATUS_AT_TAILOR,
                'cutter_no' => $newTailorNo,
                'pieces' => 1,
                'details' => $this->arabic('تحويل للخياط   '.$newTailor, 200),
                'user_id' => $userId,
                'user_name' => $userName,
            ]);

            $this->insertDetail([
                'did' => $this->nextDetailId(),
                'mid' => $masterId,
                'bill_no' => (int) $this->value($piece, 'BILL_NO'),
                'year' => (int) $this->value($piece, 'YEAR'),
                'type' => $this->type('in'),
                'date' => $date,
                'dept' => $this->dept('tailoring'),
                'detail' => $this->arabic('تحويل للخياط   '.$newTailor, 100),
                'sanf_no' => $this->numeric($this->value($piece, 'SANF_NO')),
                'sanf_dno' => $this->numeric($this->value($piece, 'SANF_DNO')),
                'ohid' => (int) $this->value($piece, 'OHID'),
                'ohdid' => $ohdid,
                'ordsid' => TailorPolicy::STATUS_AT_TAILOR,
                'cutter_no' => $newTailorNo,
                'user_id' => $userId,
                'user_name' => $userName,
            ]);

            $affected = $conn->update(
                'UPDATE ACCOUNTS.MULTI_CLOTHS
                    SET TAILOR_NO1 = :new_tailor_no,
                        TAILOR_NO_OLD = :old_tailor_no,
                        RESON_CHANG2 = :reason
                  WHERE OHDID = :ohdid AND ORDSDID = 6 AND TAILOR_NO1 = :old_tailor_no',
                [
                    'new_tailor_no' => $newTailorNo,
                    'old_tailor_no' => $oldTailorNo,
                    'reason' => $this->oracleText($reason, 100),
                    'ohdid' => $ohdid,
                ]
            );

            if ($affected !== 1) {
                throw new TailorConflictException(
                    'تغيّرت حالة القطعة قبل التحويل، حدّث القائمة.',
                    ['ohdid' => $ohdid, 'expected' => TailorPolicy::STATUS_AT_TAILOR]
                );
            }

            $this->audit->success('production.transfer_tailor', [
                'user_id' => $userId,
                'module_code' => 'prod_tailor_transfer',
                'entity_type' => 'production_document',
                'entity_id' => $masterId,
                'description_ar' => $this->clip(
                    'تحويل القماش '.$ohdid.' من الخياط '.$oldTailor.' إلى '.$newTailor
                    .' — السبب: '.$reason.' — السند '.$masterId,
                    480
                ),
            ], $request);

            $conn->commit();

            return [
                'document_no' => $masterId,
                'ohdid' => $ohdid,
                'old_tailor_no' => $oldTailorNo,
                'new_tailor_no' => $newTailorNo,
            ];
        } catch (Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }

    /**
     * تراجع عن التسليم للخياط — 6 ⇒ 4، بشرط عدم وجود استلام أو تحويل
     *
     * @param  list<array{ohid: int, ohdids?: list<int>}>  $items
     * @return array{pieces: int, invoices: int}
     */
    public function undoDelivery(
        array $items,
        ?string $reason,
        ?int $userId,
        ?string $userName,
        ?Request $request
    ): array {
        $conn = DB::connection('oracle');
        $conn->beginTransaction();

        try {
            $pieces = $this->resolvePieces(TailorPolicy::SECTION_FROM_TAILOR, $items);
            $invoiceIds = [];

            foreach ($pieces as $piece) {
                $ohdid = (int) $this->value($piece, 'OHDID');
                $ohid = (int) $this->value($piece, 'OHID');
                $invoiceIds[$ohid] = true;

                $later = (array) $conn->selectOne(
                    'SELECT COUNT(*) AS C FROM ACCOUNTS.CUTING_TRANSD
                      WHERE OHDID = :ohdid AND ORDSID IN (7, 8) AND NVL(CANCEL, 0) <> 1',
                    ['ohdid' => $ohdid]
                );
                $count = (int) ($later['C'] ?? $later['c'] ?? 0);

                if ($count > 0) {
                    throw new TailorConflictException(
                        'لا يمكن التراجع عن التسليم بعد الاستلام من الخياط.',
                        ['ohdid' => $ohdid, 'later_movements' => $count]
                    );
                }

                $transfer = (array) $conn->selectOne(
                    'SELECT TAILOR_NO_OLD FROM ACCOUNTS.MULTI_CLOTHS WHERE OHDID = :ohdid',
                    ['ohdid' => $ohdid]
                );

                if ($this->value($transfer, 'TAILOR_NO_OLD') !== null) {
                    throw new TailorConflictException(
                        'لا يمكن التراجع عن التسليم بعد تحويل القطعة بين الخياطين.',
                        ['ohdid' => $ohdid, 'transferred' => true]
                    );
                }

                $conn->update(
                    'UPDATE ACCOUNTS.CUTING_TRANSD
                        SET CANCEL = 1, CANCEL_NOTE = :reason, CANCEL_DATE = SYSDATE,
                            UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSID IN (5, 6) AND NVL(CANCEL, 0) <> 1',
                    [
                        'ohdid' => $ohdid,
                        'reason' => $this->oracleText($reason, 50),
                        'user_name' => $this->oracleText($userName, 20),
                    ]
                );

                $affected = $conn->update(
                    'UPDATE ACCOUNTS.MULTI_CLOTHS
                        SET ORDSDID = 4, TAILOR_DONE = NULL, TAILOR_DATE = NULL,
                            TIME1 = NULL, TAILOR_NO1 = NULL, TAILOR_PCS_PRICE1 = NULL,
                            UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSDID = 6',
                    ['ohdid' => $ohdid, 'user_name' => $this->oracleText($userName, 20)]
                );

                if ($affected !== 1) {
                    throw new TailorConflictException(
                        'تغيّرت حالة إحدى القطع قبل التراجع، حدّث القائمة.',
                        ['ohdid' => $ohdid, 'expected' => TailorPolicy::STATUS_AT_TAILOR]
                    );
                }
            }

            foreach (array_keys($invoiceIds) as $ohid) {
                $this->recomputeInvoiceStatus((int) $ohid);
            }

            $this->audit->success('production.undo_tailor_delivery', [
                'user_id' => $userId,
                'module_code' => 'prod_to_tailor',
                'entity_type' => 'sales_bill',
                'entity_id' => implode(',', array_slice(array_keys($invoiceIds), 0, 10)),
                'description_ar' => 'تراجع عن تسليم '.count($pieces).' قطعة إلى الخياط',
            ], $request);

            $conn->commit();

            return ['pieces' => count($pieces), 'invoices' => count($invoiceIds)];
        } catch (Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }

    /**
     * تراجع عن الاستلام من الخياط — 8 ⇒ 6، وإعادة فتح حركة التسليم
     *
     * @param  list<array{ohid: int, ohdids?: list<int>}>  $items
     * @return array{pieces: int, invoices: int}
     */
    public function undoReceipt(
        array $items,
        ?string $reason,
        ?int $userId,
        ?string $userName,
        ?Request $request
    ): array {
        $conn = DB::connection('oracle');
        $conn->beginTransaction();

        try {
            $pieces = $this->resolvePiecesByStatus(TailorPolicy::STATUS_RECEIVED_FROM_TAILOR, $items);
            $invoiceIds = [];

            foreach ($pieces as $piece) {
                $ohdid = (int) $this->value($piece, 'OHDID');
                $ohid = (int) $this->value($piece, 'OHID');
                $invoiceIds[$ohid] = true;

                $later = (array) $conn->selectOne(
                    'SELECT COUNT(*) AS C FROM ACCOUNTS.CUTING_TRANSD
                      WHERE OHDID = :ohdid AND ORDSID >= 9 AND NVL(CANCEL, 0) <> 1',
                    ['ohdid' => $ohdid]
                );
                $count = (int) ($later['C'] ?? $later['c'] ?? 0);

                if ($count > 0) {
                    throw new TailorConflictException(
                        'لا يمكن التراجع عن الاستلام بعد تجهيز القطعة.',
                        ['ohdid' => $ohdid, 'later_movements' => $count]
                    );
                }

                $conn->update(
                    'UPDATE ACCOUNTS.CUTING_TRANSD
                        SET CANCEL = 1, CANCEL_NOTE = :reason, CANCEL_DATE = SYSDATE,
                            UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSID IN (7, 8) AND NVL(CANCEL, 0) <> 1',
                    [
                        'ohdid' => $ohdid,
                        'reason' => $this->oracleText($reason, 50),
                        'user_name' => $this->oracleText($userName, 20),
                    ]
                );

                $conn->update(
                    'UPDATE ACCOUNTS.CUTING_TRANSD
                        SET POST = 0, UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSID = 6 AND NVL(CANCEL, 0) <> 1',
                    ['ohdid' => $ohdid, 'user_name' => $this->oracleText($userName, 20)]
                );

                $affected = $conn->update(
                    'UPDATE ACCOUNTS.MULTI_CLOTHS
                        SET ORDSDID = 6, TAILOR_DONE = NULL, TAILOR_DATE = NULL,
                            UPDATED_BY_NAME = :user_name
                      WHERE OHDID = :ohdid AND ORDSDID = 8',
                    ['ohdid' => $ohdid, 'user_name' => $this->oracleText($userName, 20)]
                );

                if ($affected !== 1) {
                    throw new TailorConflictException(
                        'تغيّرت حالة إحدى القطع قبل التراجع، حدّث القائمة.',
                        ['ohdid' => $ohdid, 'expected' => TailorPolicy::STATUS_RECEIVED_FROM_TAILOR]
                    );
                }
            }

            foreach (array_keys($invoiceIds) as $ohid) {
                $this->recomputeInvoiceStatus((int) $ohid);
            }

            $this->audit->success('production.undo_tailor_receipt', [
                'user_id' => $userId,
                'module_code' => 'prod_from_tailor',
                'entity_type' => 'sales_bill',
                'entity_id' => implode(',', array_slice(array_keys($invoiceIds), 0, 10)),
                'description_ar' => 'تراجع عن استلام '.count($pieces).' قطعة من الخياط',
            ], $request);

            $conn->commit();

            return ['pieces' => count($pieces), 'invoices' => count($invoiceIds)];
        } catch (Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }

    /**
     * @param  list<array{ohid: int, ohdids?: list<int>}>  $items
     * @return list<array<string, mixed>>
     */
    private function resolvePieces(
        string $section,
        array $items,
        ?int $tailorNo = null
    ): array {
        return $this->resolvePiecesByStatus(
            (int) TailorPolicy::SECTIONS[$section]['from'],
            $items,
            $tailorNo,
            $section
        );
    }

    /**
     * تحديد القطع المطلوبة والتحقق من حالتها المتوقعة
     *
     * @param  list<array{ohid: int, ohdids?: list<int>}>  $items
     * @return list<array<string, mixed>>
     */
    private function resolvePiecesByStatus(
        int $expected,
        array $items,
        ?int $tailorNo = null,
        ?string $section = null
    ): array {
        $rows = [];
        $seen = [];
        $requestedTotal = 0;

        foreach ($items as $item) {
            $ohid = (int) ($item['ohid'] ?? 0);
            if ($ohid <= 0) {
                throw new \InvalidArgumentException('رقم الفاتورة غير صالح.');
            }

            $requested = array_values(array_unique(array_map(
                'intval',
                is_array($item['ohdids'] ?? null) ? $item['ohdids'] : []
            )));
            $requested = array_values(array_filter($requested, static fn (int $id): bool => $id > 0));

            $binds = ['ohid' => $ohid];
            $sql = 'SELECT mc.OHDID, mc.OHID, mc.BILL_NO, mc.YEAR, mc.SANF_NO, mc.SANF_DNO,
                           mc.SHAPE_STYLE_NO, mc.TAILOR_PCS_PRICE1, mc.ORDSDID,
                           TO_CHAR(mc.TAILOR_DATE, \'YYYY-MM-DD\') AS TAILOR_DATE_ISO,
                           NVL(mc.F_CANCEL, 0) AS F_CANCEL,
                           NVL(mc.TAILOR_DONE, 0) AS TAILOR_DONE,
                           NVL(sb.BILLS_KINDS, 1) AS BILLS_KINDS,
                           NVL(sb.HANDING_DONE, 0) AS HANDING_DONE,
                           mc.TAILOR_NO1
                      FROM ACCOUNTS.MULTI_CLOTHS mc
                      JOIN ACCOUNTS.SALES_BILL sb ON sb.OHID = mc.OHID
                     WHERE mc.OHID = :ohid AND NVL(mc.F_CANCEL, 0) = 0';

            $sql .= ' AND mc.ORDSDID = :status';
            $binds['status'] = $expected;

            if ($tailorNo !== null) {
                $sql .= ' AND mc.TAILOR_NO1 = :tailor_no';
                $binds['tailor_no'] = $tailorNo;
            }

            if ($requested !== []) {
                $placeholders = [];
                foreach ($requested as $index => $ohdid) {
                    $key = 'ohdid'.$index;
                    $placeholders[] = ':'.$key;
                    $binds[$key] = $ohdid;
                }
                $sql .= ' AND mc.OHDID IN ('.implode(',', $placeholders).')';
            }

            $found = DB::connection('oracle')->select($sql, $binds);

            if ($requested !== []) {
                $foundOhdids = array_unique(array_map(
                    fn ($row): int => (int) $this->value((array) $row, 'OHDID'),
                    $found
                ));
                if (count($foundOhdids) !== count($requested)) {
                    throw new TailorConflictException(
                        'بعض القطع لم تعد في الحالة المتوقعة، حدّث القائمة.',
                        ['ohid' => $ohid, 'requested' => count($requested), 'found' => count($found), 'expected' => $expected]
                    );
                }
            }

            if ($found === []) {
                throw new TailorConflictException(
                    'لا توجد قطع مؤهلة في هذه الفاتورة، ربما عالجها مستخدم آخر.',
                    ['ohid' => $ohid, 'expected' => $expected]
                );
            }

            foreach ($found as $row) {
                $candidate = (array) $row;
                $this->assertInvoiceRules($candidate);

                if ($expected === TailorPolicy::STATUS_RECEIVED_FROM_TAILOR && $section === null) {
                    // لا قواعد خاصة لتراجع الاستلام عدا رفض الفواتير الموقوفة/الملغية
                }

                $key = (int) $this->value($candidate, 'OHDID');

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $rows[] = $candidate;
            }

            $requestedTotal += count($found);
            if ($requestedTotal > (int) config('production.limits.max_pieces', 200)) {
                throw new \InvalidArgumentException('عدد القطع في العملية يتجاوز الحد المسموح.');
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function assertInvoiceRules(array $row): void
    {
        $kinds = (int) $this->value($row, 'BILLS_KINDS');

        if (in_array($kinds, [2, 3, 4], true)) {
            throw new TailorConflictException(
                'الفاتورة موقوفة أو ملغية أو معلقة، لا يمكن تنفيذ العملية على قطعها.',
                ['ohid' => (int) $this->value($row, 'OHID'), 'bills_kinds' => $kinds]
            );
        }
    }

    /**
     * إعادة حساب حالة الفاتورة = أدنى حالة قطعة نشطة
     */
    private function recomputeInvoiceStatus(int $ohid): void
    {
        DB::connection('oracle')->update(
            'UPDATE ACCOUNTS.SALES_BILL sb
                SET ORDSID = COALESCE((
                    SELECT MIN(mc.ORDSDID)
                      FROM ACCOUNTS.MULTI_CLOTHS mc
                     WHERE mc.OHID = sb.OHID
                       AND NVL(mc.F_CANCEL, 0) = 0
                       AND mc.ORDSDID IN (0, 1, 2, 4, 6, 8, 10, 11)
                ), sb.ORDSID)
              WHERE sb.OHID = :ohid AND sb.BILLS_KINDS = 1',
            ['ohid' => $ohid]
        );
    }

    private function lockNumbering(): void
    {
        $wait = (int) config('production.lock_wait_seconds', 5);

        try {
            DB::connection('oracle')->statement(
                'LOCK TABLE ACCOUNTS.CUTING_TRANSM IN SHARE ROW EXCLUSIVE MODE WAIT '.$wait
            );
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'ORA-00054')) {
                throw new TailorLockException(
                    'النظام القديم ينفّذ عملية على نفس الجداول، أعد المحاولة بعد لحظات.'
                );
            }

            throw $e;
        }
    }

    private function nextMasterId(): int
    {
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT NVL(MAX(TR_INV_M_ID), 0) + 1 AS N FROM ACCOUNTS.CUTING_TRANSM'
        );

        return (int) ($row['N'] ?? $row['n'] ?? 1);
    }

    private function nextDetailId(): int
    {
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT NVL(MAX(TR_INV_D_ID), 0) + 1 AS N FROM ACCOUNTS.CUTING_TRANSD'
        );

        return (int) ($row['N'] ?? $row['n'] ?? 1);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertMaster(array $data): void
    {
        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.CUTING_TRANSM
                (TR_INV_M_ID, BILL_NO, YEAR, BILL_TYPE, TYPENO, DAT, GOV_NO, STORE_NO,
                 DETAILES, COSTCN_ID, TOTAL, SANF_NUMS, CUR_NO, CUR_PRICE, NET,
                 CUR_NO1, CUR_PRICE1, SELECT1, ACC_NO, ACC_NO1, SEQ_BILL, PROCESS_NO,
                 FLAG_POST, FLAG_CANCEL, RCV_DONE, CREATE_DATE, CREATED_ON, BRANCH_NO,
                 ORDSID, DEPTID, CUTTER_NO)
             VALUES
                (:mid, :bill_no, :year, 1, 4, TO_DATE(:dat, \'YYYY-MM-DD\'), 1, :dept_store,
                 :details, 1, 0, :pieces, 1, 1, 0,
                 1, 1, 2, 12310000, 41210001, :mid_seq, :mid_proc,
                 0, 0, 0, TO_CHAR(SYSDATE, \'DD-MON-YY\', \'NLS_DATE_LANGUAGE=ENGLISH\'), SYSDATE, NULL,
                 :ordsid, :dept_id, :cutter_no)',
            [
                'mid' => $data['mid'],
                'bill_no' => $data['bill_no'],
                'year' => $data['year'],
                'dat' => $data['date'] ?? $data['dat'],
                'dept_store' => $data['dept'],
                'details' => $data['details'],
                'pieces' => $data['pieces'],
                'mid_seq' => $data['mid'],
                'mid_proc' => $data['mid'],
                'ordsid' => $data['ordsid'],
                'dept_id' => $data['dept'],
                'cutter_no' => $data['cutter_no'],
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertDetail(array $data): void
    {
        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.CUTING_TRANSD
                (TR_INV_D_ID, TR_INV_M_ID, BILL_NO, YEAR, TYPENO, DDATE, DEPTID,
                 STORENO, DETAILE, SANF_NO, SANF_DNO, QTY, PCS, OHID, OHDID,
                 ORDSID, CUTTER_NO, POST, CANCEL, CREATEBY, CREATEDATE, CREATED_BY_NAME)
             VALUES
                (:did, :mid, :bill_no, :year, :typeno, TO_DATE(:dat, \'YYYY-MM-DD\'),
                 :dept_id, :dept_store, :detail, :sanf_no, :sanf_dno, NULL, 1, :ohid, :ohdid,
                 :ordsid, :cutter_no, 1, 0, :user_id, TO_CHAR(SYSDATE, \'DD-MON-YY\', \'NLS_DATE_LANGUAGE=ENGLISH\'), :user_name)',
            [
                'did' => $data['did'],
                'mid' => $data['mid'],
                'bill_no' => $data['bill_no'],
                'year' => $data['year'],
                'typeno' => $data['type'],
                'dat' => $data['date'] ?? $data['dat'],
                'dept_id' => $data['dept'],
                'dept_store' => $data['dept'],
                'detail' => $data['detail'],
                'sanf_no' => $data['sanf_no'],
                'sanf_dno' => $data['sanf_dno'],
                'ohid' => $data['ohid'],
                'ohdid' => $data['ohdid'],
                'ordsid' => $data['ordsid'],
                'cutter_no' => $data['cutter_no'],
                'user_id' => $data['user_id'],
                'user_name' => $this->oracleText($data['user_name'], 20),
            ]
        );
    }

    private function tailor(int $tailorNo): string
    {
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT TAILOR_NAME FROM ACCOUNTS.TAILOR WHERE TAILOR_NO = :no',
            ['no' => $tailorNo]
        );

        $name = $this->value($row, 'TAILOR_NAME');

        if ($name === null || $name === '') {
            throw new \InvalidArgumentException('الخياط غير موجود.');
        }

        return (string) $name;
    }

    private function dateOrToday(?string $date): string
    {
        if ($date !== null && $date !== '') {
            return $date;
        }

        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT TO_CHAR(SYSDATE, \'YYYY-MM-DD\') AS D FROM dual'
        );

        return (string) ($row['D'] ?? $row['d'] ?? date('Y-m-d'));
    }

    private function dept(string $key): int
    {
        return (int) config('production.departments.'.$key);
    }

    private function type(string $key): int
    {
        return (int) config('production.types.'.$key);
    }

    /**
     * @param  list<array<string, mixed>>  $pieces
     * @return list<int>
     */
    private function invoiceIds(array $pieces): array
    {
        $ids = [];

        foreach ($pieces as $piece) {
            $ids[(int) $this->value($piece, 'OHID')] = true;
        }

        return array_keys($ids);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function value(array $row, string $key): mixed
    {
        return $row[$key] ?? $row[strtolower($key)] ?? null;
    }

    private function numeric(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    private function arabic(string $text, int $limit): string
    {
        return (string) ArabicEncoding::toOracleSearchChars($this->clip($text, $limit));
    }

    private function oracleText(?string $text, int $limit): ?string
    {
        if ($text === null) {
            return null;
        }

        $clipped = $this->clip($text, $limit);

        return preg_match('/[\x{0600}-\x{06FF}]/u', $clipped) === 1
            ? ArabicEncoding::toOracleSearchChars($clipped)
            : $clipped;
    }

    private function clip(?string $text, int $limit): ?string
    {
        if ($text === null) {
            return null;
        }

        return mb_strlen($text) <= $limit ? $text : mb_substr($text, 0, $limit);
    }
}
