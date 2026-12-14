<?php

namespace App\Support\Tailoring;

use App\Support\ArabicEncoding;
use Illuminate\Support\Facades\DB;

/**
 * ترحيل فاتورة التفصيل إلى القيود المحاسبية القديمة
 * Posting a cutting bill into the legacy journal.
 *
 * ── القيد المقيس من آخر الفواتير الحيّة (22095/22096، 15464/15457):
 *    عربون 0 ⇒ سطران: مدين حساب العميل بالكامل، دائن 41210001 بالكامل.
 *    عربون > 0 ⇒ أربعة أسطر: السطران أعلاه، ثم مدين الصندوق بالعربون ودائن العميل به.
 *    ENTRY_TYPE_NO = 6 (تفصيل)، بادئة ENTRY_NO = 5، INVOICE_NO = الرقم اليدوي،
 *    GIVING = CUST_NO في كل الأطراف، ولكل طرف بيانه الفرعي الخاص به.
 * ── The measured entries: zero deposit ⇒ two lines (customer debit, 41210001 credit);
 *    a paid deposit adds the cash debit and the customer credit. Entry type 6, prefix 5.
 *
 * ── ENTRY_SUB.BALANCE_S لقطة رصيد جارية لا يقرأها هذا التطبيق لكنها تُحدَّث هنا كما في
 *    SalesPosting كي لا يرى المحاسب لقطة مبتورة.
 * ── BALANCE_S is a running snapshot this API never reads, maintained exactly as SalesPosting
 *    does so the accountant's desktop keeps a coherent snapshot.
 */
final class TailoringPosting
{
    /**
     * إنشاء رأس قيد للمسودة الموقوفة بلا أي أطراف في ENTRY_SUB.
     * Create a journal header for a stopped draft without any ENTRY_SUB lines.
     */
    public static function createEmptyEntry(string $date, string $details): int
    {
        $year = (int) substr($date, 0, 4);
        $entryNo = TailoringNumbering::nextEntryNo($year);

        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.ENTRY_MAIN (ENTRY_NO, DETAILS, ENTRY_DATE, ENTRY_TYPE_NO)
             VALUES (:entry_no, :details, TO_DATE(:entry_date, \'YYYY-MM-DD\'), :type_no)',
            [
                'entry_no' => $entryNo,
                'details' => self::arabic(self::clip($details, 250)),
                'entry_date' => $date,
                'type_no' => TailoringPolicy::ENTRY_TYPE_TAILORING,
            ]
        );

        return $entryNo;
    }

    /**
     * ترحيل فاتورة التفصيل — يُرجع رقم القيد المُنشأ
     * Post a cutting bill — returns the created entry number.
     *
     * @param  array{date: string, manual_no: int, cust_no: int|null, cust_name: string, total: float,
     *               paid: float, party_account: int, credit_account: int, cash_account: int|null,
     *               deposit_only?: bool,
     *               note: string}  $doc
     */
    public static function postBill(array $doc): int
    {
        $year = (int) substr((string) $doc['date'], 0, 4);

        $entryNo = TailoringNumbering::nextEntryNo($year);

        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.ENTRY_MAIN (ENTRY_NO, DETAILS, ENTRY_DATE, ENTRY_TYPE_NO)
             VALUES (:entry_no, :details, TO_DATE(:entry_date, \'YYYY-MM-DD\'), :type_no)',
            [
                'entry_no' => $entryNo,
                'details' => self::arabic(self::clip((string) $doc['note'], 250)),
                'entry_date' => (string) $doc['date'],
                'type_no' => TailoringPolicy::ENTRY_TYPE_TAILORING,
            ]
        );

        $total = round((float) $doc['total'], 2);
        $paid = round((float) $doc['paid'], 2);
        $giving = $doc['cust_no'];
        $invoiceNo = (int) $doc['manual_no'];
        $customerName = trim((string) ($doc['cust_name'] ?? ''));
        $pieces = max(1, (int) ($doc['pieces'] ?? 1));
        $texts = self::lineTexts($invoiceNo, $customerName, $pieces);

        if (! ($doc['deposit_only'] ?? false)) {
            // 1) مبيعات آجلة دائنة بالإجمالي أولاً — بصياغة القديم «فاتورة مبيعات رقم …»
            // 1) Revenue credited with the total first — the legacy wording «فاتورة مبيعات رقم …».
            self::insertLine($entryNo, (int) $doc['credit_account'], -$total, $giving, $invoiceNo, $texts['revenue']);

            // 2) أطراف حساب العميل/المستفيدين مدينة — GIVING رقم العميل الرئيسي دائماً
            // 2) Customer/beneficiary debit lines — GIVING is always the main customer No.
            $partyLines = $doc['party_lines'] ?? null;
            if (is_array($partyLines) && $partyLines !== []) {
                foreach ($partyLines as $line) {
                    $lineName = trim((string) ($line['name'] ?? '')) ?: $customerName;
                    $linePieces = max(1, (int) ($line['pieces'] ?? 1));
                    $lineAmount = round((float) ($line['amount'] ?? 0), 2);
                    $lineTexts = self::lineTexts($invoiceNo, $lineName, $linePieces);
                    self::insertLine($entryNo, (int) $doc['party_account'], $lineAmount, $giving, $invoiceNo, $lineTexts['sale']);
                }
            } else {
                self::insertLine($entryNo, (int) $doc['party_account'], $total, $giving, $invoiceNo, $texts['sale']);
            }
        }

        // 3 و 4) العربون: الصندوق مدين والعميل دائن به / the deposit: cash debit, party credit
        if ($paid > 0 && $doc['cash_account'] !== null) {
            self::insertLine($entryNo, (int) $doc['cash_account'], $paid, $giving, $invoiceNo, $texts['cash']);
            self::insertLine($entryNo, (int) $doc['party_account'], -$paid, $giving, $invoiceNo, $texts['deposit']);
        }

        return $entryNo;
    }

    /**
     * تجميع أقمشة الفاتورة حسب المستفيد (أو العميل الرئيسي إذا كان المستفيد فارغاً).
     * Group invoice pieces by beneficiary (or main customer when beneficiary is empty).
     *
     * @param  array<int, array<string, mixed>>  $models
     * @return array<int, array{name: string, amount: float, pieces: int}>
     */
    public static function groupBeneficiaryLines(array $models, string $mainCustomerName, ?float $expectedTotal = null): array
    {
        $mainName = trim($mainCustomerName);
        $groups = [];

        foreach ($models as $model) {
            $beneficiary = trim((string) ($model['beneficiary'] ?? ''));
            $name = $beneficiary !== '' ? $beneficiary : $mainName;
            $key = mb_strtolower($name, 'UTF-8');

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'name' => $name,
                    'amount' => 0.0,
                    'pieces' => 0,
                ];
            }

            foreach ($model['pieces'] ?? [] as $piece) {
                $groups[$key]['amount'] += round((float) ($piece['price'] ?? 0), 2);
                $groups[$key]['pieces']++;
            }
        }

        $result = [];
        foreach ($groups as $group) {
            if ($group['pieces'] > 0) {
                $group['amount'] = round($group['amount'], 2);
                $result[] = $group;
            }
        }

        if ($expectedTotal !== null && $result !== []) {
            $sum = round(array_sum(array_column($result, 'amount')), 2);
            $diff = round($expectedTotal - $sum, 2);
            if ($diff !== 0.0) {
                $lastIdx = count($result) - 1;
                $result[$lastIdx]['amount'] = round($result[$lastIdx]['amount'] + $diff, 2);
            }
        }

        return $result;
    }

    /**
     * نصوص البيان الفرعي لكل طرف — دالة نقية قابلة للاختبار بلا قاعدة، بصياغة النظام
     * القديم المقيس من القيد 5260007867 (فاتورة تفصيل رقم 15470):
     *   العميل مديناً:   «عليكم فاتورة تفصيل رقم {no} ل {name} عدد {pieces}»
     *   المبيعات دائناً: «فاتورة مبيعات رقم {no} - {name}»
     *   الصندوق/البنك:   «واصل من /{name} فاتورة رقم {no}»
     *   العميل دائناً:   «واصل من فاتورة رقم {no} - {name}»
     * The per-side sub-detail texts — a pure, database-free function, in the exact
     * wording measured on legacy entry 5260007867 (bill 15470).
     *
     * @return array{sale: string, revenue: string, cash: string, deposit: string}
     */
    public static function lineTexts(int $invoiceNo, string $customerName, int $pieces = 1): array
    {
        $name = trim($customerName);

        return [
            'sale' => 'عليكم فاتورة تفصيل رقم '.$invoiceNo.' ل '.$name.' عدد '.$pieces,
            'revenue' => 'فاتورة مبيعات رقم '.$invoiceNo.' - '.$name,
            'cash' => 'واصل من /'.$name.' فاتورة رقم '.$invoiceNo,
            'deposit' => 'واصل من فاتورة رقم '.$invoiceNo.' - '.$name,
        ];
    }

    /**
     * إدراج سطر قيد واحد (موجب = مدين، سالب = دائن) — بنفس منطق SalesPosting
     * Insert one journal line (positive = debit, negative = credit), as SalesPosting does.
     */
    private static function insertLine(int $entryNo, int $accNo, float $amount, ?int $giving, ?int $invoiceNo, string $details): void
    {
        $seq = TailoringNumbering::nextEntrySeq();
        $text = self::arabic(self::clip($details, 250));

        DB::connection('oracle')->insert(
            'INSERT INTO ACCOUNTS.ENTRY_SUB
                 (SEQ, ENTRY_NO, ACC_NO, ENTRY_MNT, BALANCE_S, SUB_DETAILS, INVOICE_NO, GIVING)
             VALUES (:seq, :entry_no, :acc_no, :amount, :balance, :details, :invoice_no, :giving)',
            [
                'seq' => $seq,
                'entry_no' => $entryNo,
                'acc_no' => $accNo,
                'amount' => round($amount, 2),
                'balance' => round(self::snapshot($accNo) + $amount, 2),
                'details' => $text,
                'invoice_no' => $invoiceNo,
                'giving' => $giving,
            ]
        );
    }

    /**
     * آخر لقطة رصيد للحساب قبل هذا السطر / the account's latest BALANCE_S snapshot.
     */
    private static function snapshot(int $accNo): float
    {
        $row = (array) DB::connection('oracle')->selectOne(
            'SELECT NVL(MAX(BALANCE_S) KEEP (DENSE_RANK LAST ORDER BY SEQ), 0) AS B
               FROM ACCOUNTS.ENTRY_SUB
              WHERE ACC_NO = :a',
            ['a' => $accNo]
        );

        return (float) (reset($row) ?: 0);
    }

    /**
     * تحويل النص العربي إلى صيغة الكتابة الصحيحة في أوراكل
     * Convert Arabic to the correct Oracle write form.
     */
    private static function arabic(string $text): string
    {
        return (string) ArabicEncoding::toOracleSearchChars($text);
    }

    /**
     * قصّ النص لسعة العمود بلا كسر محرف / clip text to the column capacity.
     */
    private static function clip(string $text, int $limit): string
    {
        return mb_strlen($text) <= $limit ? $text : mb_substr($text, 0, $limit);
    }
}
