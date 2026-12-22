<?php

namespace App\Support\Production;

use App\Support\ArabicEncoding;
use Illuminate\Support\Facades\DB;

/**
 * استعلامات خط الإنتاج — قراءة مباشرة من الجداول الأساسية لا من الواجهات القديمة
 * Production-line queries — direct reads from the base tables, never the legacy views.
 *
 * الواجهات القديمة تربط 5–7 جداول بلا فهارس مناسبة، وتُرجع الحركات المكرّرة كما هي.
 * هنا ننسخ شروطها حرفياً (الملحق ب في الخطة) مع صفحات وترتيب مضبوطين.
 * The legacy views join 5–7 unindexed tables and return duplicated movements; here their
 * filters are copied verbatim while paging and ordering stay under our control.
 */
final class ProductionQuery
{
    /**
     * تجميع الفاتورة: أعمدة الرأس كلها، لأن OHID فهرس فريد لا قيد PK يمنح الاعتماد الوظيفي
     * Invoice grouping: every header column, because OHID is a unique index, not a PK constraint.
     */
    private const INVOICE_GROUP_BY = ' GROUP BY sb.OHID, sb.BILL_NO, sb.YEAR, sb.MANUAL_BILL_NO,
        sb.DAT, sb.CUST_NO, sb.CUST_NAME, sb.TEL_NO1, sb.BENEFICIARY_NAME,
        sb.GROUP_NO, sb.BILLS_KINDS, sb.ORDSID, sb.BILL_TYPE, sb.TOTAL, sb.NET, sb.AMOUNT_PAID,
        sb.PRINT_DATE, sb.PRINT_USER, sb.CREATED_BY_NAME, sb.CREATED_ON,
        sb.LAST_UPDATED_BY_NAME, sb.LAST_UPDATED_ON';

    /**
     * عدادات الأقسام المنفّذة — التحويل يشارك عدد القطع الموجودة حالياً لدى القصاصين
     * Implemented station counts — cutter transfer shares the current at-cutters count.
     *
     * @return array<string, array{pieces: int, invoices: int}>
     */
    public function summary(): array
    {
        $conn = DB::connection('oracle');

        $approval = (array) $conn->selectOne(
            'SELECT COUNT(*) AS PIECES, COUNT(DISTINCT mc.OHID) AS INVOICES
               FROM ACCOUNTS.SALES_BILL sb
               JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
              WHERE mc.ORDSDID = 0
                AND NVL(mc.F_CANCEL, 0) = 0
                AND NVL(sb.HANDING_DONE, 0) <> 1
                AND NVL(mc.CUTTING_DONE, 0) <> 1
                AND sb.BILLS_KINDS = 1'
        );

        $toCut = (array) $conn->selectOne(
            'SELECT COUNT(*) AS PIECES, COUNT(DISTINCT mc.OHID) AS INVOICES
               FROM ACCOUNTS.SALES_BILL sb
               JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
              WHERE mc.ORDSDID = 1
                AND NVL(mc.F_CANCEL, 0) = 0
                AND sb.BILLS_KINDS NOT IN (2, 3, 4)'
        );

        $fromCut = (array) $conn->selectOne(
            'SELECT COUNT(*) AS PIECES, COUNT(DISTINCT mc.OHID) AS INVOICES
               FROM ACCOUNTS.SALES_BILL sb
               JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
              WHERE mc.ORDSDID = 2
                AND NVL(mc.F_CANCEL, 0) = 0
                AND sb.BILLS_KINDS NOT IN (2, 3, 4)
                AND EXISTS (
                    SELECT 1 FROM ACCOUNTS.CUTING_TRANSD ct
                     WHERE ct.OHDID = mc.OHDID
                       AND ct.ORDSID = 2
                       AND NVL(ct.CANCEL, 0) <> 1
                )'
        );

        return [
            ProductionPolicy::SECTION_APPROVAL => [
                'pieces' => (int) ($approval['PIECES'] ?? $approval['pieces'] ?? 0),
                'invoices' => (int) ($approval['INVOICES'] ?? $approval['invoices'] ?? 0),
            ],
            ProductionPolicy::SECTION_TO_CUT => [
                'pieces' => (int) ($toCut['PIECES'] ?? $toCut['pieces'] ?? 0),
                'invoices' => (int) ($toCut['INVOICES'] ?? $toCut['invoices'] ?? 0),
            ],
            ProductionPolicy::SECTION_FROM_CUT => [
                'pieces' => (int) ($fromCut['PIECES'] ?? $fromCut['pieces'] ?? 0),
                'invoices' => (int) ($fromCut['INVOICES'] ?? $fromCut['invoices'] ?? 0),
            ],
            'cut_transfer' => [
                'pieces' => (int) ($fromCut['PIECES'] ?? $fromCut['pieces'] ?? 0),
                'invoices' => (int) ($fromCut['INVOICES'] ?? $fromCut['invoices'] ?? 0),
            ],
        ];
    }

    /**
     * فواتير الاعتماد — النشطة افتراضياً، والموقوفة/الملغية في تبويب قراءة فقط
     * Approval invoices — active by default, stopped/cancelled in a read-only tab.
     *
     * @param  array{search?: string, kind?: string}  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    /**
     * فواتير الاعتماد — بحث وحالة وتصنيف وترتيب، مع المدفوع والمبلغ والقطع المعلّقة
     * Approval invoices — search, status, classification and sort, with paid/total/pending pieces.
     *
     * @param  array{search?: string, status?: string, classification?: string, sort?: string}  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function approvalInvoices(array $filters, int $page, int $limit): array
    {
        $binds = [];
        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? 'unapproved');
        $classification = (string) ($filters['classification'] ?? 'all');
        $sort = ($filters['sort'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

        $where = ' FROM ACCOUNTS.SALES_BILL sb
                   JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
                   LEFT JOIN ACCOUNTS.ORDSTATE os ON os.ORDSID = sb.ORDSID
                  WHERE NVL(mc.F_CANCEL, 0) = 0
                    AND NVL(sb.HANDING_DONE, 0) <> 1';

        switch ($status) {
            case 'approved':
                $where .= ' AND sb.BILLS_KINDS = 1 AND sb.ORDSID = 1';
                break;

            case 'stopped':
                $where .= ' AND sb.BILLS_KINDS = 2';
                break;

            case 'cancelled':
                $where .= ' AND sb.BILLS_KINDS = 3';
                break;

            case 'pending':
                $where .= ' AND sb.BILLS_KINDS = 4';
                break;

            case 'all':
                break;

            case 'unapproved':
            default:
                $where .= ' AND sb.BILLS_KINDS = 1 AND NVL(sb.ORDSID, 0) = 0';
                break;
        }

        if ($classification === 'orders') {
            $where .= ' AND sb.BILL_TYPE = 2';
        } elseif ($classification === 'ready') {
            $where .= ' AND sb.BILL_TYPE = 1';
        }

        $where .= $this->searchClause($binds, $search, [
            'sb.CUST_NAME',
            'sb.BENEFICIARY_NAME',
            'sb.TEL_NO1',
        ], 'sb.BILL_NO', 'sb.OHID');

        $where .= self::INVOICE_GROUP_BY;

        // «غير معتمدة» لا تعرض فاتورة انتهت قطعها فعلاً وإن تأخر عمود حالتها.
        // Unapproved never lists an invoice whose pieces are all approved, even if the
        // legacy header status lagged behind.
        if ($status === 'unapproved') {
            $where .= ' HAVING SUM(CASE WHEN mc.ORDSDID = 0 THEN 1 ELSE 0 END) > 0';
        }

        $select = 'SELECT sb.OHID, sb.BILL_NO, sb.YEAR, sb.MANUAL_BILL_NO,
                          TO_CHAR(sb.DAT, \'YYYY-MM-DD\') AS DAT_ISO,
                          TO_CHAR(sb.DAT, \'DD/MM/YYYY\') AS DAT_TXT,
                          sb.CUST_NO, sb.CUST_NAME, sb.TEL_NO1, sb.BENEFICIARY_NAME,
                          sb.GROUP_NO, sb.BILLS_KINDS, sb.ORDSID, MAX(os.ORDSNAME) AS ORDSNAME, sb.BILL_TYPE,
                          MAX(NVL(sb.URGENT, 0)) AS URGENT,
                          NVL(sb.TOTAL, 0) AS TOTAL, NVL(sb.NET, 0) AS NET,
                          NVL(sb.AMOUNT_PAID, 0) AS AMOUNT_PAID,
                          COUNT(*) AS PIECES,
                          SUM(CASE WHEN mc.ORDSDID = 0 THEN 1 ELSE 0 END) AS PENDING_PIECES,
                          SUM(CASE WHEN NVL(mc.GABZOR_HAND, 0) = 1 THEN 1 ELSE 0 END) AS GABZOR_COUNT,
                          SUM(CASE WHEN NVL(mc.TATRYZ_IN, 0) = 1 THEN 1 ELSE 0 END) AS TATRYZ_COUNT';

        $order = 'CASE WHEN MAX(NVL(sb.URGENT, 0)) = 1 THEN 0 ELSE 1 END ASC, sb.DAT '.$sort.', sb.BILL_NO '.$sort;

        return $this->page($select, $where, $binds, $order, $page, $limit);
    }

    /**
     * فواتير التسليم إلى القص — قطع معتمدة فقط، والفواتير غير الموقوفة/الملغية
     * Delivery-to-cut invoices — approved pieces only, non-stopped bills.
     *
     * @param  array{search?: string}  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function deliveryInvoices(array $filters, int $page, int $limit): array
    {
        $binds = [];
        $search = trim((string) ($filters['search'] ?? ''));
        $sort = ($filters['sort'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $status = (string) ($filters['status'] ?? 'all');
        $classification = (string) ($filters['classification'] ?? 'all');

        // التصنيف يقرأ مجموعة حساب العميل المالي المرتبط بالفاتورة (CHART_ACC.GROUP_ID)
        // Classification reads the linked customer account's group (CHART_ACC.GROUP_ID).
        $where = ' FROM ACCOUNTS.SALES_BILL sb
                   JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
                   LEFT JOIN ACCOUNTS.CHART_ACC ca ON ca.ACC_NO = sb.ACC_NO
                  WHERE mc.ORDSDID = 1
                    AND NVL(mc.F_CANCEL, 0) = 0';

        // الفلاتر تُطبَّق على الفاتورة لا على القطعة، فالفقرة تُقيَّم قبل التجميع عبر HAVING
        // Filters apply to the bill, not the piece — hence evaluated after grouping via HAVING.
        switch ($status) {
            case 'approved':
                $where .= ' AND sb.BILLS_KINDS = 1 AND sb.ORDSID >= 1';
                break;

            case 'stopped':
                $where .= ' AND sb.BILLS_KINDS = 2';
                break;

            case 'cancelled':
                $where .= ' AND sb.BILLS_KINDS = 3';
                break;

            case 'pending':
                $where .= ' AND sb.BILLS_KINDS = 4';
                break;

            case 'all':
            default:
                $where .= ' AND sb.BILLS_KINDS NOT IN (2, 3)';
                break;
        }

        // المجموعة 6 = جاهز، و5 أو الفارغة = تفصيل (الافتراض)
        // Group 6 = ready, 5 or empty = tailoring (the default).
        if ($classification === 'ready') {
            $where .= ' AND NVL(ca.GROUP_ID, 5) = 6';
        } elseif ($classification === 'orders' || $classification === 'detail') {
            $where .= ' AND NVL(ca.GROUP_ID, 5) = 5';
        } elseif ($classification === 'urgent') {
            $where .= ' AND NVL(sb.URGENT, 0) = 1';
        }

        $where .= $this->searchClause($binds, $search, [
            'sb.CUST_NAME',
            'sb.BENEFICIARY_NAME',
            'sb.TEL_NO1',
        ], 'sb.BILL_NO');

        $where .= self::INVOICE_GROUP_BY;

        $select = 'SELECT sb.OHID, sb.BILL_NO, sb.YEAR, sb.MANUAL_BILL_NO,
                          TO_CHAR(sb.DAT, \'YYYY-MM-DD\') AS DAT_ISO,
                          TO_CHAR(sb.DAT, \'DD/MM/YYYY\') AS DAT_TXT,
                          sb.CUST_NO, sb.CUST_NAME, sb.TEL_NO1, sb.BENEFICIARY_NAME,
                          sb.GROUP_NO, sb.BILLS_KINDS, sb.ORDSID,
                          MAX(NVL(sb.URGENT, 0)) AS URGENT,
                          COUNT(*) AS PIECES,
                          SUM(CASE WHEN NVL(mc.GABZOR_HAND, 0) = 1 THEN 1 ELSE 0 END) AS GABZOR_COUNT,
                          SUM(CASE WHEN NVL(mc.TATRYZ_IN, 0) = 1 THEN 1 ELSE 0 END) AS TATRYZ_COUNT,
                          TO_CHAR(sb.PRINT_DATE, \'YYYY-MM-DD HH24:MI\') AS PRINTED_AT,
                          sb.PRINT_USER,
                          sb.CREATED_BY_NAME,
                          TO_CHAR(sb.CREATED_ON, \'YYYY-MM-DD HH24:MI\') AS CREATED_ON,
                          sb.LAST_UPDATED_BY_NAME,
                          TO_CHAR(sb.LAST_UPDATED_ON, \'YYYY-MM-DD HH24:MI\') AS LAST_UPDATED_ON';

        return $this->page(
            $select,
            $where,
            $binds,
            'CASE WHEN MAX(NVL(sb.URGENT, 0)) = 1 THEN 0 ELSE 1 END ASC, sb.DAT '.$sort.', sb.BILL_NO '.$sort,
            $page,
            $limit
        );
    }

    /**
     * كشف الطلبات المسلَّمة للقصاصين في فترة (قالب CUTTING_TO_DET القديم)
     * Delivered-to-cutters report for a date range (the legacy CUTTING_TO_DET template).
     *
     * @return list<array<string, mixed>>
     */
    public function cutReportDet(string $from, string $to): array
    {
        return DB::connection('oracle')->select(
            'SELECT CUTTER_NO1, CUTTER_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    TO_CHAR(DAT, \'DD/MM/YYYY\') AS DAT,
                    STYLE_NAME, QTY, MANUAL_BILL_NO, OHID, CUST_NAME, POST,
                    ORDSTAT_NAME, OHDID
               FROM ACCOUNTS.CUTTING_BILL_IN_CUT
              WHERE DDATE >= TO_DATE(:fd, \'DD/MM/YYYY\')
                AND DDATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
              ORDER BY OHDID',
            ['fd' => $from, 'td' => $to]
        );
    }

    /**
     * كشف الطلبات غير المنجَزة عند القصاصين حتى تاريخ (قالب CUTTING_TO_UN القديم)
     * Unfinished-at-cutters report up to a date (the legacy CUTTING_TO_UN template).
     *
     * @return list<array<string, mixed>>
     */
    public function cutReportUn(string $to, ?int $cutterNo = null): array
    {
        $binds = ['td' => $to];
        $where = '';
        if ($cutterNo !== null) {
            $where = ' AND CUTTER_NO1 = :cutter_no';
            $binds['cutter_no'] = $cutterNo;
        }

        return DB::connection('oracle')->select(
            'SELECT CUTTER_NO1, CUTTER_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    TO_CHAR(DAT, \'DD/MM/YYYY\') AS DAT,
                    STYLE_NAME, QTY, MANUAL_BILL_NO, OHID, CUST_NAME, POST,
                    ORDSTAT_NAME, OHDID, TIME1
               FROM ACCOUNTS.CUTTING_BILL_IN_CUT
              WHERE DDATE <= TO_DATE(:td, \'DD/MM/YYYY\')
                AND POST = 0
                '.$where.'
              ORDER BY DDATE',
            $binds
        );
    }

    /**
     * خلاص تسليم القصاصين حسب الموديل (قالبا CUTTING_TO_QTY و CUTTING_TO_QTY_ONE القديمان)
     * Delivered quantities per model (the legacy CUTTING_TO_QTY / QTY_ONE templates).
     *
     * @return list<array<string, mixed>>
     */
    public function cutReportQty(string $from, string $to, ?int $cutterNo = null): array
    {
        $binds = ['fd' => $from, 'td' => $to];
        $where = '';
        if ($cutterNo !== null) {
            $where = ' AND CUTTER_NO = :cutter_no';
            $binds['cutter_no'] = $cutterNo;
        }

        return DB::connection('oracle')->select(
            'SELECT CUTTER_NO, CUTTER_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    STYLE_NAME, SUM(SQTY) AS SQTY
               FROM ACCOUNTS.CUTTER_TO_QTY
              WHERE DDATE >= TO_DATE(:fd, \'DD/MM/YYYY\')
                AND DDATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                '.$where.'
              GROUP BY CUTTER_NO, CUTTER_NAME, DDATE, STYLE_NAME
              ORDER BY CUTTER_NAME, DDATE, STYLE_NAME',
            $binds
        );
    }

    /**
     * خلاص استلام قصاص واحد — رصيد مرحّل + حركات الفترة (قالب CUTTING_FROM_QTY_ONE القديم)
     * One-cutter receipt summary — carry-forward balance + in-range movements (legacy CUTTING_FROM_QTY_ONE).
     *
     * @return list<array<string, mixed>>
     */
    public function cutReceiptReportQtyOne(string $from, string $to, int $cutterNo): array
    {
        return DB::connection('oracle')->select(
            'SELECT D, CUTTER_NO, CUTTER_NAME, DDATE, PAL, STYLE_NAME, SQTY, AMT, POSTED, UN, ACC_NO
               FROM (
                    SELECT 1 AS D, q.CUTTER_NO, q.CUTTER_NAME, NULL AS DDATE, SUM(q.SQTY) AS PAL,
                           q.STYLE_NAME, SUM(q.SQTY) AS SQTY, 0 AS AMT, 0 AS POSTED, 0 AS UN, c.ACC_NO
                      FROM ACCOUNTS.CUTTER_FROM_QTY_N q
                      JOIN ACCOUNTS.CUTTER c ON c.CUTTER_NO = q.CUTTER_NO
                     WHERE TO_DATE(q.CUTTING_DATE, \'DD/MM/YYYY\') < TO_DATE(:fd1, \'DD/MM/YYYY\')
                       AND NVL(q.POST, 0) = 0
                       AND q.CUTTER_NO = :cutter_no1
                     GROUP BY q.CUTTER_NO, q.CUTTER_NAME, q.STYLE_NAME, c.ACC_NO
                    HAVING NVL(SUM(DECODE(q.POST, 0, 0, q.SQTY)), 0) = 0
                    UNION ALL
                    SELECT 2 AS D, q.CUTTER_NO, q.CUTTER_NAME,
                           TO_CHAR(q.DDATE, \'DD/MM/YYYY\'), 0 AS PAL,
                           q.STYLE_NAME, SUM(q.SQTY) AS SQTY, 0 AS AMT,
                           NVL(SUM(DECODE(q.POST, 0, 0, q.SQTY)), 0) AS POSTED,
                           NVL(SUM(q.UN), 0) AS UN, c.ACC_NO
                      FROM ACCOUNTS.CUTTER_FROM_QTY_N q
                      JOIN ACCOUNTS.CUTTER c ON c.CUTTER_NO = q.CUTTER_NO
                     WHERE TO_DATE(q.CUTTING_DATE, \'DD/MM/YYYY\') >= TO_DATE(:fd2, \'DD/MM/YYYY\')
                       AND TO_DATE(q.CUTTING_DATE, \'DD/MM/YYYY\') < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                       AND q.CUTTER_NO = :cutter_no2
                     GROUP BY q.CUTTER_NO, q.CUTTER_NAME, TO_CHAR(q.DDATE, \'DD/MM/YYYY\'), q.STYLE_NAME, c.ACC_NO
               ) r
              ORDER BY D, DDATE, STYLE_NAME',
            [
                'fd1' => $from, 'cutter_no1' => $cutterNo,
                'fd2' => $from, 'td' => $to, 'cutter_no2' => $cutterNo,
            ]
        );
    }

    /**
     * كشف الطلبات المنجَزة للقصاصين في فترة (قالب CUTTING_FROM_DONE_AMT القديم)
     * Finished-at-cutters report for a range (legacy CUTTING_FROM_DONE_AMT).
     *
     * @return list<array<string, mixed>>
     */
    public function cutReceiptReportDone(string $from, string $to, ?int $cutterNo = null): array
    {
        $binds = ['fd' => $from, 'td' => $to];
        $where = '';
        if ($cutterNo !== null) {
            $where = ' AND CUTTER_NO1 = :cutter_no';
            $binds['cutter_no'] = $cutterNo;
        }

        return DB::connection('oracle')->select(
            'SELECT CUTTER_NO1, CUTTER_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    TO_CHAR(DAT, \'DD/MM/YYYY\') AS DAT,
                    STYLE_NAME, QTY, MANUAL_BILL_NO, OHID, CUST_NAME, POST,
                    ORDSTAT_NAME, OHDID, CALC_CUTTER
               FROM ACCOUNTS.CUTTING_BILL_CUT_DONE
              WHERE DDATE >= TO_DATE(:fd, \'DD/MM/YYYY\')
                AND DDATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                '.$where.'
              ORDER BY OHDID',
            $binds
        );
    }

    /**
     * الأقمشة الموزَّعة على قصاص محدد — قطع المحطة 2 مع حالة إلغاء التسليم
     * Fabrics distributed to one cutter — station-2 pieces with the delivery-cancel state.
     *
     * @return list<array<string, mixed>>
     */
    public function distributedFabrics(int $cutterNo): array
    {
        return DB::connection('oracle')->select(
            'SELECT mc.OHDID, mc.OHID, mc.BILL_NO, mc.YEAR, mc.SEQ_NO1, mc.SEQ_NO,
                    mc.STYLE_NAME, mc.CLOTH_NAME, mc.CLOTHS_COLOR,
                    mc.CONSUMED_CLOTH_QTY_HINSH AS HINSH,
                    mc.CONSUMED_CLOTH_QTY_YARDS AS YARDS,
                    mc.QTY,
                    sb.MANUAL_BILL_NO, sb.CUST_NAME,
                    sb.BILLS_KINDS, sb.GROUP_NO, ca.GROUP_ID AS CUSTOMER_GROUP_ID,
                    NVL(sb.URGENT, 0) AS URGENT,
                    NVL(s.BENEFICIARYNAME, sb.BENEFICIARY_NAME) AS BENEFICIARY_NAME,
                    TO_CHAR(sb.DAT, \'YYYY-MM-DD\') AS DAT_ISO,
                    TO_CHAR(sb.DAT, \'DD/MM/YYYY\') AS DAT_TXT,
                    TO_CHAR(NVL(mc.CUTTING_DATE, ct.DDATE), \'YYYY-MM-DD\') AS DELIVERED_ISO,
                    TO_CHAR(NVL(mc.CUTTING_DATE, ct.DDATE), \'DD/MM/YYYY\') AS DELIVERED_TXT,
                    s.L1, s.L5,
                    ct.CANCEL, ct.CANCEL_NOTE,
                    TO_CHAR(ct.CANCEL_DATE, \'DD/MM/YYYY\') AS CANCEL_DATE_TXT
               FROM ACCOUNTS.MULTI_CLOTHS mc
               JOIN ACCOUNTS.SALES_BILL sb ON sb.OHID = mc.OHID
               LEFT JOIN ACCOUNTS.CHART_ACC ca ON ca.ACC_NO = sb.ACC_NO
               LEFT JOIN ACCOUNTS.SALES_DETAILES_SHAPES s
                      ON s.OHID = mc.OHID AND s.SEQ_NO = mc.SEQ_NO
               LEFT JOIN (
                    SELECT OHDID, MAX(TR_INV_D_ID) AS LATEST_D_ID
                      FROM ACCOUNTS.CUTING_TRANSD
                     WHERE ORDSID = 2
                     GROUP BY OHDID
               ) latest ON latest.OHDID = mc.OHDID
               LEFT JOIN ACCOUNTS.CUTING_TRANSD ct
                      ON ct.TR_INV_D_ID = latest.LATEST_D_ID
              WHERE mc.ORDSDID = 2
                AND mc.CUTTER_NO1 = :cutter_no
                AND NVL(mc.F_CANCEL, 0) = 0
              ORDER BY CASE WHEN NVL(sb.URGENT, 0) = 1 THEN 0 ELSE 1 END ASC,
                       sb.DAT ASC,
                       mc.OHDID ASC,
                       mc.SEQ_NO1 ASC',
            ['cutter_no' => $cutterNo]
        );
    }

    /**
     * الأقمشة المسلَّمة من قصاص — قطع المحطة 4 (استُلمت من القص ولم تنتقل للتالي)
     * مع حالة إلغاء الاستلام من آخر حركة ORDSID=4.
     * Fabrics handed over by one cutter — station-4 pieces (received from cutting,
     * not yet moved on) with the receipt-cancel state of the latest ORDSID=4 movement.
     *
     * @return list<array<string, mixed>>
     */
    public function receivedFabrics(int $cutterNo): array
    {
        return DB::connection('oracle')->select(
            'SELECT mc.OHDID, mc.OHID, mc.BILL_NO, mc.YEAR, mc.SEQ_NO1, mc.SEQ_NO,
                    mc.STYLE_NAME, mc.CLOTH_NAME, mc.CLOTHS_COLOR,
                    mc.CONSUMED_CLOTH_QTY_HINSH AS HINSH,
                    mc.CONSUMED_CLOTH_QTY_YARDS AS YARDS,
                    mc.QTY,
                    sb.MANUAL_BILL_NO, sb.CUST_NAME,
                    TO_CHAR(sb.DAT, \'YYYY-MM-DD\') AS DAT_ISO,
                    TO_CHAR(sb.DAT, \'DD/MM/YYYY\') AS DAT_TXT,
                    TO_CHAR(mc.CUTTING_DATE, \'YYYY-MM-DD\') AS DELIVERED_ISO,
                    TO_CHAR(mc.CUTTING_DATE, \'DD/MM/YYYY\') AS DELIVERED_TXT,
                    s.L1, s.L5,
                    ct.CANCEL, ct.CANCEL_NOTE,
                    TO_CHAR(ct.CANCEL_DATE, \'DD/MM/YYYY\') AS CANCEL_DATE_TXT
               FROM ACCOUNTS.MULTI_CLOTHS mc
               JOIN ACCOUNTS.SALES_BILL sb ON sb.OHID = mc.OHID
               LEFT JOIN ACCOUNTS.SALES_DETAILES_SHAPES s
                      ON s.OHID = mc.OHID AND s.SEQ_NO = mc.SEQ_NO
               LEFT JOIN (
                    SELECT OHDID, MAX(TR_INV_D_ID) AS LATEST_D_ID
                      FROM ACCOUNTS.CUTING_TRANSD
                     WHERE ORDSID = 4
                     GROUP BY OHDID
               ) latest ON latest.OHDID = mc.OHDID
               LEFT JOIN ACCOUNTS.CUTING_TRANSD ct
                      ON ct.TR_INV_D_ID = latest.LATEST_D_ID
              WHERE mc.ORDSDID = 4
                AND mc.CUTTER_NO1 = :cutter_no
                AND NVL(mc.F_CANCEL, 0) = 0
              ORDER BY mc.CUTTING_DATE DESC, mc.OHDID DESC',
            ['cutter_no' => $cutterNo]
        );
    }

    /**
     * فواتير الاستلام من القص — القطع عند قصاص، مع حركة سارية
     * Receipt-from-cut invoices — pieces at a cutter with an open movement.
     *
     * @param  array{search?: string, cutter_no?: int|null, status?: string, classification?: string, sort?: string}  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function receiptInvoices(array $filters, int $page, int $limit): array
    {
        $binds = [];
        $search = trim((string) ($filters['search'] ?? ''));
        $cutterNo = $filters['cutter_no'] ?? null;
        $sort = ($filters['sort'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $status = (string) ($filters['status'] ?? 'all');
        $classification = (string) ($filters['classification'] ?? 'all');

        $where = ' FROM ACCOUNTS.SALES_BILL sb
                   JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
                   LEFT JOIN ACCOUNTS.CHART_ACC ca ON ca.ACC_NO = sb.ACC_NO
                   JOIN (
                        SELECT OHDID, MIN(DDATE) AS FIRST_D
                          FROM ACCOUNTS.CUTING_TRANSD
                         WHERE ORDSID = 2
                           AND NVL(CANCEL, 0) <> 1
                         GROUP BY OHDID
                   ) mv ON mv.OHDID = mc.OHDID
                  WHERE mc.ORDSDID = 2
                    AND NVL(mc.F_CANCEL, 0) = 0
                    AND sb.BILLS_KINDS NOT IN (2, 3, 4)';

        // حالة الفاتورة تُقرأ من نوعها كما في واجهة التسليم
        // Bill status reads from its kind, like the delivery screen.
        switch ($status) {
            case 'approved':
                $where .= ' AND sb.BILLS_KINDS = 1 AND sb.ORDSID >= 1';
                break;

            case 'stopped':
                $where .= ' AND sb.BILLS_KINDS = 2';
                break;

            case 'cancelled':
                $where .= ' AND sb.BILLS_KINDS = 3';
                break;

            case 'pending':
                $where .= ' AND sb.BILLS_KINDS = 4';
                break;

            case 'all':
            default:
                $where .= ' AND sb.BILLS_KINDS NOT IN (2, 3, 4)';
                break;
        }

        // المجموعة 6 = جاهز، و5 أو الفارغة = تفصيل (الافتراض)
        // Group 6 = ready, 5 or empty = tailoring (the default).
        if ($classification === 'ready') {
            $where .= ' AND NVL(ca.GROUP_ID, 5) = 6';
        } elseif ($classification === 'orders' || $classification === 'detail') {
            $where .= ' AND NVL(ca.GROUP_ID, 5) = 5';
        } elseif ($classification === 'urgent') {
            $where .= ' AND NVL(sb.URGENT, 0) = 1';
        }

        if ($cutterNo !== null) {
            $where .= ' AND mc.CUTTER_NO1 = :cutter_no';
            $binds['cutter_no'] = $cutterNo;
        }

        $where .= $this->searchClause($binds, $search, [
            'sb.CUST_NAME',
            'sb.BENEFICIARY_NAME',
            'sb.TEL_NO1',
        ], 'sb.BILL_NO');

        $where .= self::INVOICE_GROUP_BY;

        $select = 'SELECT sb.OHID, sb.BILL_NO, sb.YEAR, sb.MANUAL_BILL_NO,
                          TO_CHAR(sb.DAT, \'YYYY-MM-DD\') AS DAT_ISO,
                          TO_CHAR(sb.DAT, \'DD/MM/YYYY\') AS DAT_TXT,
                          sb.CUST_NO, sb.CUST_NAME, sb.TEL_NO1, sb.BENEFICIARY_NAME,
                          sb.GROUP_NO, sb.BILLS_KINDS, sb.ORDSID,
                          MAX(NVL(sb.URGENT, 0)) AS URGENT,
                          COUNT(*) AS PIECES,
                          SUM(CASE WHEN NVL(mc.GABZOR_HAND, 0) = 1 THEN 1 ELSE 0 END) AS GABZOR_COUNT,
                          SUM(CASE WHEN NVL(mc.TATRYZ_IN, 0) = 1 THEN 1 ELSE 0 END) AS TATRYZ_COUNT,
                          TO_CHAR(sb.PRINT_DATE, \'YYYY-MM-DD HH24:MI\') AS PRINTED_AT,
                          sb.PRINT_USER,
                          sb.CREATED_BY_NAME,
                          TO_CHAR(sb.CREATED_ON, \'YYYY-MM-DD HH24:MI\') AS CREATED_ON,
                          sb.LAST_UPDATED_BY_NAME,
                          TO_CHAR(sb.LAST_UPDATED_ON, \'YYYY-MM-DD HH24:MI\') AS LAST_UPDATED_ON,
                          MIN(TO_CHAR(NVL(mc.CUTTING_DATE, mv.FIRST_D), \'YYYY-MM-DD\')) AS DELIVERED_ISO,
                          MAX(ROUND(SYSDATE - NVL(mc.CUTTING_DATE, mv.FIRST_D))) AS OLDEST_DAYS,
                          MAX(mc.CUTTER_NO1) AS CUTTER_NO';

        return $this->page(
            $select,
            $where,
            $binds,
            'CASE WHEN MAX(NVL(sb.URGENT, 0)) = 1 THEN 0 ELSE 1 END ASC, sb.DAT '.$sort.', sb.BILL_NO '.$sort,
            $page,
            $limit
        );
    }

    /**
     * قطع فاتورة واحدة حسب القسم — الشروط تمنع عرض قطعة خرجت من المحطة
     * Pieces of one invoice per section — the conditions keep a piece that already moved out.
     *
     * @return list<array<string, mixed>>
     */
    public function pieces(string $section, int $ohid, ?int $cutterNo = null): array
    {
        $binds = ['ohid' => $ohid];
        $where = ' WHERE mc.OHID = :ohid AND NVL(mc.F_CANCEL, 0) = 0';

        switch ($section) {
            case ProductionPolicy::SECTION_APPROVAL:
                $where .= ' AND mc.ORDSDID = 0
                            AND NVL(sb.HANDING_DONE, 0) <> 1
                            AND NVL(mc.CUTTING_DONE, 0) <> 1';
                break;

            case ProductionPolicy::SECTION_TO_CUT:
                $where .= ' AND mc.ORDSDID = 1 AND sb.BILLS_KINDS NOT IN (2, 3, 4)';
                break;

            case ProductionPolicy::SECTION_FROM_CUT:
                $where .= ' AND mc.ORDSDID = 2 AND sb.BILLS_KINDS NOT IN (2, 3, 4)
                            AND EXISTS (
                                SELECT 1 FROM ACCOUNTS.CUTING_TRANSD ct
                                 WHERE ct.OHDID = mc.OHDID
                                   AND ct.ORDSID = 2
                                   AND NVL(ct.CANCEL, 0) <> 1
                            )';
                if ($cutterNo !== null) {
                    $where .= ' AND mc.CUTTER_NO1 = :cutter_no';
                    $binds['cutter_no'] = $cutterNo;
                }
                break;

            default:
                return [];
        }

        $sql = 'SELECT mc.OHDID, mc.OHID, mc.BILL_NO, mc.YEAR, mc.SEQ_NO1, mc.SEQ_NO,
                       mc.SANF_NO, mc.SANF_DNO, mc.CLOTH_NAME, mc.CLOTH_TYPE,
                       mc.CLOTHS_COLOR, mc.CLOTHS_COLOR2,
                       mc.CONSUMED_CLOTH_QTY_HINSH, mc.CONSUMED_CLOTH_QTY_YARDS,
                       mc.CLOTH_FRM_LOCAL_STORE, mc.CLOTHS_OUR_SELECTION, mc.SHELF_NO,
                       mc.QTY, mc.SHAPE_STYLE_NO, mc.STYLE_NAME, mc.ORDSDID,
                       mc.CUTTER_NO1, mc.CUTTER_PCS_PRICE1,
                       TO_CHAR(mc.CUTTING_DATE, \'YYYY-MM-DD\') AS CUTTING_DATE_ISO,
                       TO_CHAR(mc.CUTTING_DATE, \'DD/MM/YYYY\') AS CUTTING_DATE_TXT,
                       mc.TIME1, mc.GABZOR_HAND, mc.GABZOR_HAND_AMT,
                       mc.TATRYZ_IN, mc.TATRYZ_AMT, mc.FIXED_FLEXED,
                       s.L1, s.L5,
                       NVL(s.BENEFICIARYNAME, sb.BENEFICIARY_NAME) AS BENEFICIARY_NAME
                  FROM ACCOUNTS.MULTI_CLOTHS mc
                  JOIN ACCOUNTS.SALES_BILL sb ON sb.OHID = mc.OHID
                  LEFT JOIN ACCOUNTS.SALES_DETAILES_SHAPES s
                         ON s.OHID = mc.OHID AND s.SEQ_NO = mc.SEQ_NO
                 '.$where.'
                 ORDER BY mc.SEQ_NO1';

        return DB::connection('oracle')->select($sql, $binds);
    }

    /**
     * كل القصاصين لاختيار وجهة التسليم
     * All cutters, for choosing a delivery destination.
     *
     * @return list<array<string, mixed>>
     */
    public function cuttersForDelivery(): array
    {
        return DB::connection('oracle')->select(
            'SELECT CUTTER_NO, CUTTER_NAME, CUTTER_PHONE1, CUTTER_STATUS
               FROM ACCOUNTS.CUTTER
              WHERE TRIM(CUTTER_STATUS) IS NOT NULL
              ORDER BY CUTTER_NAME'
        );
    }

    /**
     * القصاصون الذين لديهم قطع فعلية، مع عدد القطع والفواتير وأقدم يوم
     * Cutters holding pieces, with piece/invoice counts and the oldest day.
     *
     * @return list<array<string, mixed>>
     */
    public function cuttersWithWork(): array
    {
        // الحالة VARCHAR2: NVL(status,0)=1 يحوّل ضمنياً إلى رقم ويُطلق ORA-01722
        // عندما يحتوي الصف على نص (مثل 'فعال'/'معطل' من إضافة/تبديل العمال).
        // لذا نجلب كل الصفوف ثم نرشّح النشطين في PHP (أرقام '1' أو نص 'فعال').
        // CUTTER_STATUS is VARCHAR2: NVL(status,0)=1 implicitly casts to a number
        // and raises ORA-01722 when a row holds text ('فعال'/'معطل' from worker
        // add/toggle). Fetch every row, then filter active ones in PHP.
        $rows = DB::connection('oracle')->select(
            'SELECT c.CUTTER_NO, c.CUTTER_NAME, c.CUTTER_PHONE1, c.CUTTER_STATUS,
                    t.PIECES, t.INVOICES, t.OLDEST_DAYS
               FROM (
                    SELECT mc.CUTTER_NO1 AS NO,
                           COUNT(*) AS PIECES,
                           COUNT(DISTINCT mc.OHID) AS INVOICES,
                           MAX(ROUND(SYSDATE - NVL(mc.CUTTING_DATE, mv.FIRST_D))) AS OLDEST_DAYS
                      FROM ACCOUNTS.MULTI_CLOTHS mc
                      LEFT JOIN (
                           SELECT OHDID, MIN(DDATE) AS FIRST_D
                             FROM ACCOUNTS.CUTING_TRANSD
                            WHERE ORDSID = 2
                              AND NVL(CANCEL, 0) <> 1
                            GROUP BY OHDID
                      ) mv ON mv.OHDID = mc.OHDID
                     WHERE mc.ORDSDID = 2
                       AND NVL(mc.F_CANCEL, 0) = 0
                     GROUP BY mc.CUTTER_NO1
               ) t
               JOIN ACCOUNTS.CUTTER c ON c.CUTTER_NO = t.NO
              ORDER BY t.PIECES DESC, c.CUTTER_NAME'
        );

        $active = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $status = ArabicEncoding::fixMojibake(
                trim((string) ($r['CUTTER_STATUS'] ?? $r['cutter_status'] ?? ''))
            );
            // النشط: '1' (البيانات القديمة) أو 'فعال' (من الإضافة/التبديل)
            // Active: '1' (legacy rows) or 'فعال' (from add/toggle).
            if ($status === '1' || str_contains($status, 'فعال')) {
                $active[] = $row;
            }
        }

        return $active;
    }

    /**
     * صفحة Oracle 11g: عدّاد على المجموعة، ثم ROWNUM داخل غلافين
     * Oracle 11g page: count the grouped set, then ROWNUM in two wrappers.
     *
     * @param  array<string, mixed>  $binds
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function page(
        string $select,
        string $fromWhere,
        array $binds,
        string $orderBy,
        int $page,
        int $limit
    ): array {
        $conn = DB::connection('oracle');

        $countRow = (array) $conn->selectOne(
            'SELECT COUNT(*) AS C FROM (SELECT 1 '.$fromWhere.') t',
            $binds
        );
        $total = (int) ($countRow['C'] ?? $countRow['c'] ?? 0);

        $offset = max(0, ($page - 1) * $limit);
        $bindings = array_merge($binds, [
            'row_max' => $offset + $limit,
            'row_min' => $offset,
        ]);

        $rows = $conn->select(
            'SELECT * FROM (
                 SELECT p.*, ROWNUM AS RN FROM (
                     '.$select.$fromWhere.'
                     ORDER BY '.$orderBy.'
                 ) p WHERE ROWNUM <= :row_max
             ) WHERE RN > :row_min',
            $bindings
        );

        // ROWNUM أداة تصفح لا حقل في العقد — يُزال قبل الرد
        // ROWNUM is a paging device, not a payload field — strip it before responding.
        $rows = array_map(static function (object|array $row): array {
            $array = (array) $row;
            unset($array['RN'], $array['rn']);

            return $array;
        }, $rows);

        return [$rows, $total];
    }

    /**
     * شرط بحث عربي يحاول الصيغتين (بايتات CP1256 والنص UTF-8) ورقم الفاتورة
     * Arabic search across both byte forms plus an exact bill-number match.
     *
     * @param  array<string, mixed>  $binds
     * @param  list<string>  $textColumns
     */
    private function searchClause(
        array &$binds,
        string $search,
        array $textColumns,
        string $billColumn,
        ?string $orderColumn = null
    ): string {
        if ($search === '') {
            return '';
        }

        $raw = '%'.$search.'%';
        $encoded = '%'.ArabicEncoding::toOracleSearchChars($search).'%';
        $parts = [];

        foreach ($textColumns as $index => $column) {
            $rawKey = 's'.$index.'_raw';
            $encodedKey = 's'.$index.'_enc';
            $binds[$rawKey] = $raw;
            $binds[$encodedKey] = $encoded;
            $parts[] = $column.' LIKE :'.$rawKey.' OR '.$column.' LIKE :'.$encodedKey;
        }

        if (ctype_digit($search)) {
            $binds['s_bill_no'] = (int) $search;
            $binds['s_manual_no'] = (int) $search;
            $parts[] = $billColumn.' = :s_bill_no OR sb.MANUAL_BILL_NO = :s_manual_no';

            if ($orderColumn !== null) {
                $binds['s_order_no'] = (int) $search;
                $parts[] = $orderColumn.' = :s_order_no';
            }
        }

        return ' AND ('.implode(' OR ', $parts).')';
    }
}
