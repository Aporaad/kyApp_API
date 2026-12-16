<?php

namespace App\Support\Finance;

use Illuminate\Support\Facades\DB;

/**
 * كاتب مستندات الصرف/السحبيات في جدولي PAYABLE_DOC و PAYABLED_DOC
 * Writer for payable documents (worker withdrawals) in PAYABLE_DOC and PAYABLED_DOC.
 */
final class PayableDocumentWriter
{
    /**
     * إدراج رأس وسطر السحبية في PAYABLE_DOC و PAYABLED_DOC
     *
     * @param  array<string, mixed>  $payload
     */
    public static function insert(array $payload, int $entryNo, int $userId, string $boxName): int
    {
        $conn = DB::connection('oracle');
        $paymId = (int) (($conn->selectOne('SELECT NVL(MAX(PAYM_ID), 0) + 1 AS N FROM ACCOUNTS.PAYABLE_DOC')->n ?? null)
            ?? ($conn->selectOne('SELECT NVL(MAX(PAYM_ID), 0) + 1 AS N FROM ACCOUNTS.PAYABLE_DOC')->N ?? 1));
        $paydId = (int) (($conn->selectOne('SELECT NVL(MAX(PAYD_ID), 0) + 1 AS N FROM ACCOUNTS.PAYABLED_DOC')->n ?? null)
            ?? ($conn->selectOne('SELECT NVL(MAX(PAYD_ID), 0) + 1 AS N FROM ACCOUNTS.PAYABLED_DOC')->N ?? 1));

        $year = (int) substr((string) $payload['date'], 0, 4);
        $curNo = (int) ($payload['cur_no'] ?? FinancePolicy::LOCAL_CURRENCY);
        $price = (float) ($payload['price'] ?? 1.0);
        $total = (float) ($payload['total'] ?? 0);
        $payType = EntryLedger::arabic('نقد');
        $details = EntryLedger::arabic((string) ($payload['details'] ?? ''));
        $notes = EntryLedger::arabic((string) ($payload['notes'] ?? 'سلف العاملين'));
        $bplus = EntryLedger::arabic('سحبيات');

        $boxRow = $conn->selectOne(
            'SELECT b.B_NAME, NVL(u.COSTCN_ID, b.COSTCN_ID) AS COST_ID
               FROM ACCOUNTS.BOX_USR u
               JOIN ACCOUNTS.BANK_BOX b ON b.B_ID = u.BOX_ID
              WHERE u.USRID = :user_id AND b.ACC_ID = :acc_id AND NVL(u.ACTIVE, 1) = 1 AND ROWNUM = 1',
            ['user_id' => $userId, 'acc_id' => (int) $payload['box_acc_no']]
        );
        $boxArr = $boxRow === null ? [] : (array) $boxRow;
        $costId = $boxArr['COST_ID'] ?? $boxArr['cost_id'] ?? null;
        $rawBoxName = $boxArr['B_NAME'] ?? $boxArr['b_name'] ?? null;
        $encodedBox = is_string($rawBoxName) && $rawBoxName !== '' ? $rawBoxName : EntryLedger::arabic($boxName);

        $conn->insert(
            "INSERT INTO ACCOUNTS.PAYABLE_DOC (
                PAYM_ID, DOC_NO, PAY_DATE, BOX, BOX_ID, TOTAL, SUM_T, TOTAL_B,
                DECLARATION, NOTES, BPLUS, PAY_TYP, CURR_ID, CURR_PRICE, BCURR_ID, BCURR_PRICE,
                COSTID, POSTED, GLH_ID, YEAR, USR_C, USR_CDATE
            ) VALUES (
                :paym_id, :doc_no, TO_DATE(:pay_date, 'YYYY-MM-DD'), :box_name, :box_id, :total, :sum_t, 0,
                :declaration, :notes, :bplus, :pay_typ, :curr_id, :curr_price, :bcurr_id, :bcurr_price,
                :cost_id, 0, :glh_id, :yr, :usr_c, TRUNC(SYSDATE)
            )",
            [
                'paym_id' => $paymId,
                'doc_no' => $paymId,
                'pay_date' => (string) $payload['date'],
                'box_name' => $encodedBox,
                'box_id' => (int) $payload['box_acc_no'],
                'total' => $total,
                'sum_t' => $total,
                'declaration' => $details,
                'notes' => $notes,
                'bplus' => $bplus,
                'pay_typ' => $payType,
                'curr_id' => $curNo,
                'curr_price' => $price,
                'bcurr_id' => $curNo,
                'bcurr_price' => $price,
                'cost_id' => $costId,
                'glh_id' => $entryNo,
                'yr' => $year,
                'usr_c' => $userId,
            ]
        );

        $accNo = (int) ($payload['acc_no'] ?? $payload['entry_lines'][0]['acc_no'] ?? 0);
        if ($accNo > 0) {
            $subDetails = (string) ($payload['details'] ?? '');

            $costRow = $conn->selectOne(
            'SELECT NVL(u.COSTCN_ID, b.COSTCN_ID) AS COST_ID
               FROM ACCOUNTS.BOX_USR u
               JOIN ACCOUNTS.BANK_BOX b ON b.B_ID = u.BOX_ID
              WHERE u.USRID = :user_id AND b.ACC_ID = :acc_id AND NVL(u.ACTIVE, 1) = 1 AND ROWNUM = 1',
            ['user_id' => $userId, 'acc_id' => (int) $payload['box_acc_no']]
        );
        $costId = $costRow === null ? null : ((array) $costRow)['COST_ID'] ?? ((array) $costRow)['cost_id'] ?? null;

        $conn->insert(
                'INSERT INTO ACCOUNTS.PAYABLED_DOC (
                    PAYD_ID, PAYM_ID, ACC_ID, AMOUNT, AMOUNTD, AMOUNTB,
                    DISCRETION, PTYPE, CURRID, BCURRID, BCURRPRICE, COSTCN_ID, USR_C, USR_CDATE
                ) VALUES (
                    :payd_id, :paym_id, :acc_id, :amount, :amountd, 0,
                    :discretion, :ptype, :currid, :bcurrid, :bcurrprice, :costcn_id, :usr_c, TRUNC(SYSDATE)
                )',
                [
                    'payd_id' => $paydId,
                    'paym_id' => $paymId,
                    'acc_id' => $accNo,
                    'amount' => $total,
                    'amountd' => $total,
                    'discretion' => EntryLedger::arabic($subDetails),
                    'ptype' => $payType,
                    'currid' => $curNo,
                    'bcurrid' => $curNo,
                    'bcurrprice' => $price,
                    'costcn_id' => $costId,
                    'usr_c' => $userId,
                ]
            );
        }

        $conn->update(
            'UPDATE ACCOUNTS.ENTRY_SUB SET INVOICE_NO = :paym_id WHERE ENTRY_NO = :entry_no',
            ['paym_id' => $paymId, 'entry_no' => $entryNo]
        );

        return $paymId;
    }

    /**
     * تحديث رأس وسطر السحبية عند تعديلها
     *
     * @param  array<string, mixed>  $payload
     */
    public static function updateByEntry(int $entryNo, array $payload, int $userId, string $boxName): void
    {
        $conn = DB::connection('oracle');
        $row = $conn->selectOne('SELECT PAYM_ID FROM ACCOUNTS.PAYABLE_DOC WHERE GLH_ID = :entry_no', ['entry_no' => $entryNo]);
        if ($row === null) {
            return;
        }
        $r = (array) $row;
        $paymId = (int) ($r['PAYM_ID'] ?? $r['paym_id'] ?? 0);
        if ($paymId < 1) {
            return;
        }

        $curNo = (int) ($payload['cur_no'] ?? FinancePolicy::LOCAL_CURRENCY);
        $price = (float) ($payload['price'] ?? 1.0);
        $total = (float) ($payload['total'] ?? 0);

        $boxRow = $conn->selectOne(
            'SELECT b.B_NAME
               FROM ACCOUNTS.BOX_USR u
               JOIN ACCOUNTS.BANK_BOX b ON b.B_ID = u.BOX_ID
              WHERE u.USRID = :user_id AND b.ACC_ID = :acc_id AND NVL(u.ACTIVE, 1) = 1 AND ROWNUM = 1',
            ['user_id' => $userId, 'acc_id' => (int) $payload['box_acc_no']]
        );
        $boxArr = $boxRow === null ? [] : (array) $boxRow;
        $rawBoxName = $boxArr['B_NAME'] ?? $boxArr['b_name'] ?? null;
        $encodedBox = is_string($rawBoxName) && $rawBoxName !== '' ? $rawBoxName : EntryLedger::arabic($boxName);

        $conn->update(
            "UPDATE ACCOUNTS.PAYABLE_DOC
                SET PAY_DATE = TO_DATE(:pay_date, 'YYYY-MM-DD'),
                    BOX = :box_name,
                    BOX_ID = :box_id,
                    TOTAL = :total,
                    SUM_T = :sum_t,
                    DECLARATION = :declaration,
                    NOTES = :notes,
                    BPLUS = :bplus,
                    CURR_ID = :curr_id,
                    CURR_PRICE = :curr_price,
                    BCURR_ID = :bcurr_id,
                    BCURR_PRICE = :bcurr_price,
                    USR_U = :usr_u,
                    USR_UDATE = TRUNC(SYSDATE)
              WHERE PAYM_ID = :paym_id",
            [
                'pay_date' => (string) $payload['date'],
                'box_name' => $encodedBox,
                'box_id' => (int) $payload['box_acc_no'],
                'total' => $total,
                'sum_t' => $total,
                'declaration' => EntryLedger::arabic((string) ($payload['details'] ?? '')),
                'notes' => EntryLedger::arabic((string) ($payload['notes'] ?? 'سلف العاملين')),
                'bplus' => EntryLedger::arabic('سحبيات'),
                'curr_id' => $curNo,
                'curr_price' => $price,
                'bcurr_id' => $curNo,
                'bcurr_price' => $price,
                'usr_u' => $userId,
                'paym_id' => $paymId,
            ]
        );

        $accNo = (int) ($payload['acc_no'] ?? 0);
        if ($accNo > 0) {
            $subDetails = (string) ($payload['details'] ?? '');

            $conn->update(
                'UPDATE ACCOUNTS.PAYABLED_DOC
                    SET ACC_ID = :acc_id,
                        AMOUNT = :amount,
                        AMOUNTD = :amountd,
                        DISCRETION = :discretion,
                        CURRID = :currid,
                        BCURRID = :bcurrid,
                        BCURRPRICE = :bcurrprice,
                        USR_U = :usr_u,
                        USR_UDATE = TRUNC(SYSDATE)
                  WHERE PAYM_ID = :paym_id',
                [
                    'acc_id' => $accNo,
                    'amount' => $total,
                    'amountd' => $total,
                    'discretion' => EntryLedger::arabic($subDetails),
                    'currid' => $curNo,
                    'bcurrid' => $curNo,
                    'bcurrprice' => $price,
                    'usr_u' => $userId,
                    'paym_id' => $paymId,
                ]
            );
        }
    }

    /** حذف صفوف السحبية المرتبطة بالقيد */
    public static function deleteByEntry(int $entryNo): void
    {
        $conn = DB::connection('oracle');
        $conn->delete(
            'DELETE FROM ACCOUNTS.PAYABLED_DOC WHERE PAYM_ID IN (SELECT PAYM_ID FROM ACCOUNTS.PAYABLE_DOC WHERE GLH_ID = :entry_no)',
            ['entry_no' => $entryNo]
        );
        $conn->delete(
            'DELETE FROM ACCOUNTS.PAYABLE_DOC WHERE GLH_ID = :entry_no',
            ['entry_no' => $entryNo]
        );
    }
}
