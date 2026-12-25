<?php

namespace App\Support\Tailoring;

use App\Support\ArabicEncoding;
use App\Support\CuttingViewReader;
use Illuminate\Support\Facades\DB;

/**
 * تحديث الجانب المالي لفاتورة التفصيل في جميع المراحل.
 * The tailoring invoice financial updater, available in every workflow stage.
 *
 * ── التعديل المالي يستبدل حركات الفاتورة في القيد دائماً: تُحذف حركات القيد القديمة
 *    المملوكة للفاتورة وتُكتب الحركات المعدلة الجديدة مكانها — لا أسطر فارق ولا تسوية
 *    إضافية (طلب المستخدم الحرفي).
 * ── A financial edit always replaces the invoice's journal lines: the old invoice-owned
 *    lines are deleted and the modified lines are written in their place — no delta
 *    or settlement lines (literal request).
 */
final class TailoringFinancialUpdate
{
    /**
     * إزالة أثر الفاتورة عند إلغائها، مع إبقاء طرفي العربون إن وُجد.
     * Remove the invoice posting on cancellation, retaining both deposit sides when present.
     */
    public static function cancelBill(array $snapshot): void
    {
        $entryNo = (int) ($snapshot['identity']['entry_no'] ?? 0);
        if ($entryNo <= 0) {
            throw new \RuntimeException('لا يوجد قيد لإلغائه / No journal entry is linked for cancellation');
        }

        $locked = (array) DB::connection('oracle')->selectOne(
            'SELECT ENTRY_NO FROM ACCOUNTS.ENTRY_MAIN WHERE ENTRY_NO = :entry_no FOR UPDATE',
            ['entry_no' => $entryNo]
        );
        if ($locked === []) {
            throw new \RuntimeException('القيد المرتبط غير موجود / The linked journal entry no longer exists');
        }

        // الفاتورة الموقوفة تملك رأساً فارغاً فقط؛ يبقى مرتبطاً لأن SALES_BILL.ENTRY_NO إلزامي.
        // A stopped bill has only an empty header; keep it linked because SALES_BILL.ENTRY_NO is required.
        if ((int) ($snapshot['identity']['bill_kind'] ?? 0) === 2
            && ($snapshot['journal']['lines'] ?? []) === []) {
            return;
        }

        if (! self::matchesInvoice($snapshot)) {
            throw new \RuntimeException('حركات القيد لا تطابق الفاتورة بأمان / Journal lines do not match the invoice safely');
        }

        $billNo = (int) $snapshot['identity']['bill_no'];
        $year = (int) $snapshot['identity']['year'];
        $paid = (float) ($snapshot['finance']['paid'] ?? 0);

        if ($paid <= 0) {
            $links = $snapshot['external_links'] ?? [];
            foreach ($links as $name => $count) {
                if ($name !== 'entry_audit' && (int) $count > 0) {
                    throw new \RuntimeException('لا يمكن حذف القيد لوجود مستندات مرتبطة به / The journal has linked documents');
                }
            }

            $affectedAccounts = array_map(
                static fn (array $line): int => (int) CuttingViewReader::num($line, 'ACC_NO'),
                $snapshot['journal']['lines'] ?? []
            );
            // يبقى رأس القيد مرتبطاً لأن SALES_BILL.ENTRY_NO إلزامي (NOT NULL)؛ تُحذف الأسطر فقط.
            // Keep ENTRY_MAIN linked because SALES_BILL.ENTRY_NO is NOT NULL; delete sub-lines only.
            DB::connection('oracle')->delete(
                'DELETE FROM ACCOUNTS.ENTRY_SUB WHERE ENTRY_NO = :entry_no',
                ['entry_no' => $entryNo]
            );
            self::rebalance($entryNo, $affectedAccounts);

            return;
        }

        $manualNo = (int) $snapshot['identity']['manual_bill_no'];
        $custNo = (int) $snapshot['header']['cust_no'];
        $texts = TailoringPosting::lineTexts($manualNo, (string) $snapshot['header']['cust_name']);
        $depositTexts = [$texts['cash'], $texts['deposit']];
        $kept = [];
        foreach (($snapshot['journal']['lines'] ?? []) as $line) {
            $text = ArabicEncoding::fixMojibake((string) CuttingViewReader::txt($line, 'SUB_DETAILS'));
            if (in_array($text, $depositTexts, true)) {
                $kept[] = (int) CuttingViewReader::num($line, 'SEQ');
            }
        }
        if (count($kept) !== 2 || count($snapshot['journal']['lines'] ?? []) !== 4) {
            throw new \RuntimeException('تركيب قيد العربون غير متوقع / Unexpected deposit journal structure');
        }

        $affectedAccounts = array_fill_keys(array_map(
            static fn (array $line): int => (int) CuttingViewReader::num($line, 'ACC_NO'),
            $snapshot['journal']['lines'] ?? []
        ), true);
        foreach (($snapshot['journal']['lines'] ?? []) as $line) {
            $seq = (int) CuttingViewReader::num($line, 'SEQ');
            if (in_array($seq, $kept, true)) {
                continue;
            }
            DB::connection('oracle')->delete(
                'DELETE FROM ACCOUNTS.ENTRY_SUB WHERE ENTRY_NO = :entry_no AND SEQ = :seq',
                ['entry_no' => $entryNo, 'seq' => $seq]
            );
        }

        self::rebalance($entryNo, array_keys($affectedAccounts));
    }

    /**
     * تطبيق التعديل المالي على القيد الحالي.
     * Apply a financial change to the existing journal entry.
     */
    public static function apply(
        array $oldSnapshot,
        array $newFinance,
        string $details,
        ?string $date,
        int $manualNo,
        int $custNo,
        string $custName,
        bool $depositOnly = false
    ): void {
        $entryNo = (int) $oldSnapshot['identity']['entry_no'];
        if ($entryNo <= 0) {
            throw new \RuntimeException('لا يوجد قيد مرتبط بفاتورة التفصيل / No journal entry is linked to the cutting bill');
        }
        $lockedEntry = (array) DB::connection('oracle')->selectOne(
            'SELECT ENTRY_NO FROM ACCOUNTS.ENTRY_MAIN WHERE ENTRY_NO = :entry_no FOR UPDATE',
            ['entry_no' => $entryNo]
        );
        if ($lockedEntry === []) {
            throw new \RuntimeException('القيد المرتبط غير موجود / The linked journal entry does not exist');
        }

        DB::connection('oracle')->update(
            'UPDATE ACCOUNTS.ENTRY_MAIN
                SET DETAILS = :details,
                    ENTRY_DATE = TO_DATE(:entry_date, \'YYYY-MM-DD\')
              WHERE ENTRY_NO = :entry_no',
            [
                'details' => ArabicEncoding::toOracleSearchChars(mb_substr($details, 0, 250)),
                'entry_date' => $date ?? (string) $oldSnapshot['identity']['date'],
                'entry_no' => $entryNo,
            ]
        );

        $oldFinance = $oldSnapshot['finance'];
        $oldManual = (int) $oldSnapshot['identity']['manual_bill_no'];
        $oldCustNo = (int) $oldSnapshot['header']['cust_no'];
        $newFinance = array_merge($oldFinance, $newFinance);
        if (! $depositOnly && empty($newFinance['party_lines']) && ! empty($oldSnapshot['models'])) {
            $newFinance['party_lines'] = TailoringPosting::groupBeneficiaryLines(
                $oldSnapshot['models'],
                $custName,
                (float) ($newFinance['total'] ?? 0)
            );
        }
        $affectedAccounts = [];

        // الاستبدال الحرفي: حركات الفاتورة القديمة في القيد تُحذف، والحركات المعدلة
        // الجديدة تُكتب مكانها فقط — بلا أسطر فارق ولا تسوية إضافية.
        // Literal replacement: the bill's old journal lines are deleted and the modified
        // lines are written in their place — no delta or settlement lines.
        foreach (self::ownedLines($oldSnapshot, $oldManual, $oldCustNo) as $line) {
            $affectedAccounts[(int) CuttingViewReader::num($line, 'ACC_NO')] = true;
        }
        DB::connection('oracle')->delete(
            'DELETE FROM ACCOUNTS.ENTRY_SUB
              WHERE ENTRY_NO = :entry_no
                AND (INVOICE_NO = :invoice_no OR GIVING = :cust_no)',
            ['entry_no' => $entryNo, 'invoice_no' => $oldManual, 'cust_no' => $oldCustNo]
        );
        foreach (self::targetLines($newFinance, $manualNo, $custNo, $custName, $depositOnly) as $line) {
            self::appendLine($entryNo, $line['acc_no'], $line['amount'], $line['seq_price'], $manualNo, $custNo, $line['details']);
            $affectedAccounts[(int) $line['acc_no']] = true;
        }

        self::rebalance($entryNo, array_keys($affectedAccounts));
        self::balanceDifference($entryNo, $manualNo, $custNo, $custName, $affectedAccounts);
        self::rebalance($entryNo, array_keys($affectedAccounts));
        $sum = (float) self::first(DB::connection('oracle')->selectOne(
            'SELECT NVL(SUM(ENTRY_MNT), 0) AS N FROM ACCOUNTS.ENTRY_SUB WHERE ENTRY_NO = :entry_no',
            ['entry_no' => $entryNo]
        ));
        if (abs($sum) >= 0.01) {
            throw new \RuntimeException('القيد غير متوازن بعد التعديل / The journal is unbalanced after editing');
        }
    }

    /**
     * هل القيد مطابق تماماً لأطراف فاتورة قياسية ويمكن إعادة بناؤه بأمان؟
     * Does the journal exactly match a standard invoice and safely allow a rebuild?
     */
    public static function matchesInvoice(array $snapshot): bool
    {
        $entry = $snapshot['journal']['entry'] ?? [];
        $lines = $snapshot['journal']['lines'] ?? [];
        if ((int) CuttingViewReader::num($entry, 'ENTRY_TYPE_NO') !== TailoringPolicy::ENTRY_TYPE_TAILORING) {
            return false;
        }
        $finance = $snapshot['finance'];
        $manual = (int) $snapshot['identity']['manual_bill_no'];
        $custNo = (int) $snapshot['header']['cust_no'];
        $custName = (string) $snapshot['header']['cust_name'];
        // الموقوفة (2) والملغية (3) بعربون فقط؛ العادية (1) والمعلقة (4) بطرفي الفاتورة.
        // الحالة تُقرأ من الهوية (حيث يخزنها القارئ) مع الرأس كاحتياط.
        // Stopped (2) and cancelled (3) are deposit-only; ordinary (1) and pending (4)
        // carry both invoice-value sides. The kind is read from identity (where the
        // reader stores it), with the header as a fallback.
        $billKind = (int) ($snapshot['identity']['bill_kind'] ?? $snapshot['header']['bill_kind'] ?? 1);
        $depositOnly = in_array($billKind, [2, 3], true);

        $expectedSingle = self::targetLines($finance, $manual, $custNo, $custName, $depositOnly);
        $expectedMulti = null;
        if (! $depositOnly && ! empty($snapshot['models'])) {
            $multiFinance = array_merge($finance, [
                'party_lines' => TailoringPosting::groupBeneficiaryLines(
                    $snapshot['models'],
                    $custName,
                    (float) ($finance['total'] ?? 0)
                ),
            ]);
            $expectedMulti = self::targetLines($multiFinance, $manual, $custNo, $custName, false);
        }

        $candidates = array_values(array_filter([$expectedMulti, $expectedSingle]));
        $matchedCandidate = null;
        foreach ($candidates as $candidate) {
            if (count($lines) === count($candidate)) {
                $matchedCandidate = $candidate;
                break;
            }
        }
        if ($matchedCandidate === null) {
            return false;
        }
        $expected = $matchedCandidate;
        $remaining = [];
        foreach ($lines as $line) {
            if (CuttingViewReader::num($line, 'SEQ_PRICE') !== null
                || (int) CuttingViewReader::num($line, 'INVOICE_NO') !== $manual
                || (int) CuttingViewReader::num($line, 'GIVING') !== $custNo) {
                return false;
            }
            $remaining[] = $line;
        }
        foreach ($expected as $line) {
            $matched = null;
            foreach ($remaining as $index => $actual) {
                if ((int) CuttingViewReader::num($actual, 'ACC_NO') === (int) $line['acc_no']
                    && abs((float) CuttingViewReader::num($actual, 'ENTRY_MNT') - (float) $line['amount']) < 0.01) {
                    $matched = $index;
                    break;
                }
            }
            if ($matched === null) {
                return false;
            }
            unset($remaining[$matched]);
        }

        return $remaining === [];
    }

    // / السطور المملوكة للفاتورة داخل القيد الحالي.
    // / Invoice-owned lines inside the current journal entry.
    private static function ownedLines(array $snapshot, int $manualNo, int $custNo): array
    {
        return array_values(array_filter(
            $snapshot['journal']['lines'] ?? [],
            static function (array $line) use ($manualNo, $custNo): bool {
                $invoice = CuttingViewReader::num($line, 'INVOICE_NO');
                $giving = CuttingViewReader::num($line, 'GIVING');
                if ($invoice === null && $giving === null) {
                    return true;
                }

                return ($invoice === null || (int) $invoice === $manualNo)
                    && ($giving === null || (int) $giving === $custNo);
            }
        ));
    }

    /**
     * أطراف الفاتورة المستهدفة كما يكتبها النظام القديم.
     * Target invoice journal lines, matching the legacy document shape.
     */
    private static function targetLines(array $finance, int $manualNo, int $custNo, string $custName, bool $depositOnly = false): array
    {
        $total = round((float) $finance['total'], 2);
        $paid = round((float) $finance['paid'], 2);
        $texts = TailoringPosting::lineTexts($manualNo, $custName);
        $lines = [];
        if (! $depositOnly) {
            $lines['credit_sale'] = [
                'acc_no' => (int) $finance['acc_no1'],
                'amount' => -self::accountAmount((int) $finance['acc_no1'], $total, $finance, true),
                'seq_price' => self::sequencePrice((int) $finance['acc_no1'], $finance),
                'details' => $texts['revenue'],
            ];

            $partyLines = $finance['party_lines'] ?? null;
            if (is_array($partyLines) && $partyLines !== []) {
                foreach ($partyLines as $idx => $partyLine) {
                    $lineName = trim((string) ($partyLine['name'] ?? '')) ?: $custName;
                    $linePieces = max(1, (int) ($partyLine['pieces'] ?? 1));
                    $lineAmount = round((float) ($partyLine['amount'] ?? 0), 2);
                    $lineTexts = TailoringPosting::lineTexts($manualNo, $lineName, $linePieces);
                    $lines['party_sale_'.$idx] = [
                        'acc_no' => (int) $finance['acc_no'],
                        'amount' => self::accountAmount((int) $finance['acc_no'], $lineAmount, $finance, false),
                        'seq_price' => self::sequencePrice((int) $finance['acc_no'], $finance),
                        'details' => $lineTexts['sale'],
                    ];
                }
            } else {
                $lines['party_sale'] = [
                    'acc_no' => (int) $finance['acc_no'],
                    'amount' => self::accountAmount((int) $finance['acc_no'], $total, $finance, false),
                    'seq_price' => self::sequencePrice((int) $finance['acc_no'], $finance),
                    'details' => $texts['sale'],
                ];
            }
        }
        if ($paid > 0) {
            $lines['cash_deposit'] = [
                'acc_no' => (int) $finance['acc_no2'],
                'amount' => self::accountAmount((int) $finance['acc_no2'], $paid, $finance, false),
                'seq_price' => self::sequencePrice((int) $finance['acc_no2'], $finance),
                'details' => $texts['cash'],
            ];
            $lines['party_deposit'] = [
                'acc_no' => (int) $finance['acc_no'],
                'amount' => -self::accountAmount((int) $finance['acc_no'], $paid, $finance, true),
                'seq_price' => self::sequencePrice((int) $finance['acc_no'], $finance),
                'details' => $texts['deposit'],
            ];
        }

        return $lines;
    }

    /**
     * تحويل المبلغ إلى عملة الحساب وفق SELECT1 وأسعار الصرف.
     * Convert an amount into the account currency using SELECT1 and FX rates.
     */
    private static function accountAmount(int $accNo, float $amount, array $finance, bool $creditSide): float
    {
        $currency = (int) substr((string) $accNo, 3, 1);
        $rate = (float) ($creditSide ? ($finance['cur_price1'] ?? 1) : ($finance['cur_price'] ?? 1));
        $rate = $rate > 0 ? $rate : 1.0;
        if ($currency === 1) {
            return round((int) ($finance['select1'] ?? 1) === 1 ? $amount : $amount * $rate, 2);
        }

        return round((int) ($finance['select1'] ?? 1) === 1 ? $amount / $rate : $amount, 2);
    }

    /**
     * مرجع سعر العملة: السعر الحالي للفاتورة أو آخر سطر مناسب.
     * FX sequence reference: current invoice rate or the latest matching line.
     */
    private static function sequencePrice(int $accNo, array $finance): ?int
    {
        $currency = (int) substr((string) $accNo, 3, 1);
        if ($currency === 1) {
            return null;
        }
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT SEQ FROM ACCOUNTS.CUR_PRICE
              WHERE CUR_NO = :cur_no
              ORDER BY DAY_DATE DESC, SEQ DESC',
            ['cur_no' => $currency]
        );

        return $row === [] ? null : (int) reset($row);
    }

    /**
     * إضافة سطر قيد مع لقطة الرصيد قبل الإدراج.
     * Append one journal line with the pre-insert balance snapshot.
     */
    private static function appendLine(
        int $entryNo,
        int $accNo,
        float $amount,
        ?int $seqPrice,
        int $manualNo,
        int $custNo,
        string $details
    ): void {
        $amount = round($amount, 2);
        if (abs($amount) < 0.01) {
            return;
        }
        $snapshot = (array) DB::connection('oracle')->selectOne(
            'SELECT NVL(MAX(BALANCE_S) KEEP (DENSE_RANK LAST ORDER BY SEQ), 0) AS B
               FROM ACCOUNTS.ENTRY_SUB WHERE ACC_NO = :acc_no',
            ['acc_no' => $accNo]
        );
        $balance = (float) self::first($snapshot);
        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.ENTRY_SUB
                (SEQ, ENTRY_NO, ACC_NO, ENTRY_MNT, BALANCE_S, SEQ_PRICE, SUB_DETAILS, INVOICE_NO, GIVING)
             VALUES (:seq, :entry_no, :acc_no, :amount, :balance, :seq_price, :details, :invoice_no, :cust_no)',
            [
                'seq' => TailoringNumbering::nextEntrySeq(),
                'entry_no' => $entryNo,
                'acc_no' => $accNo,
                'amount' => $amount,
                'balance' => round($balance + $amount, 2),
                'seq_price' => $seqPrice,
                'details' => ArabicEncoding::toOracleSearchChars(mb_substr($details, 0, 250)),
                'invoice_no' => $manualNo,
                'cust_no' => $custNo,
            ]
        );
    }

    private static function first(mixed $row): mixed
    {
        return $row === null ? null : array_values((array) $row)[0] ?? null;
    }

    /**
     * إعادة حساب BALANCE_S لكل الحسابات المتأثرة كما في CHECK_BALANCE.
     * Recompute BALANCE_S for affected accounts, matching CHECK_BALANCE.
     */
    private static function rebalance(int $entryNo, array $accounts): void
    {
        $accounts = array_values(array_filter(array_map('intval', $accounts), static fn (int $n): bool => $n > 0));
        if ($accounts === []) {
            return;
        }
        $marks = [];
        $bindings = [];
        foreach ($accounts as $i => $account) {
            $marks[] = ':acc'.$i;
            $bindings['acc'.$i] = $account;
        }
        DB::connection('oracle')->statement(
            'MERGE INTO ACCOUNTS.ENTRY_SUB e
             USING (
                SELECT es.ROWID AS RID,
                       SUM(es.ENTRY_MNT) OVER (
                           PARTITION BY es.ACC_NO
                           ORDER BY em.ENTRY_DATE, es.SEQ
                           ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW
                       ) AS NEW_BALANCE
                  FROM ACCOUNTS.ENTRY_SUB es
                  JOIN ACCOUNTS.ENTRY_MAIN em ON em.ENTRY_NO = es.ENTRY_NO
                 WHERE es.ACC_NO IN ('.implode(', ', $marks).')
             ) s
                ON (e.ROWID = s.RID)
             WHEN MATCHED THEN UPDATE SET e.BALANCE_S = ROUND(s.NEW_BALANCE, 2)',
            $bindings
        );
    }

    /**
     * إضافة سطر فروقات عملة عند بقاء فرق غير صفري.
     * Append an exchange-difference line when a non-zero remainder remains.
     */
    private static function balanceDifference(int $entryNo, int $manualNo, int $custNo, string $custName, array &$affectedAccounts): void
    {
        $sum = (float) self::first(DB::connection('oracle')->selectOne(
            'SELECT NVL(SUM(ENTRY_MNT), 0) AS N FROM ACCOUNTS.ENTRY_SUB WHERE ENTRY_NO = :entry_no',
            ['entry_no' => $entryNo]
        ));
        if (abs($sum) < 0.01) {
            return;
        }
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT ACC_NO FROM ACCOUNTS.CASH_ACC WHERE TYPE_NO = 12 AND ROWNUM <= 1'
        );
        if ($row === []) {
            throw new \RuntimeException('حساب فروقات العملة غير مهيأ / The exchange-difference account is not configured');
        }
        $accNo = (int) self::first($row);
        self::appendLine($entryNo, $accNo, -$sum, null, $manualNo, $custNo, 'فروقات تعديل فاتورة تفصيل');
        $affectedAccounts[$accNo] = true;
    }
}
