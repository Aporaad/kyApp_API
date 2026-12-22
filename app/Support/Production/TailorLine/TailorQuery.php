<?php

namespace App\Support\Production\TailorLine;

use App\Support\ArabicEncoding;
use Illuminate\Support\Facades\DB;

/**
 * استعلامات أقسام الخياطين في خط الإنتاج — قراءة مستقلة من الجداول الأساسية وواجهات الخياطين
 * Tailor-line queries — independent reads from the base tables and the tailor views.
 */
final class TailorQuery
{
    private const INVOICE_GROUP_BY = ' GROUP BY sb.OHID, sb.BILL_NO, sb.YEAR, sb.MANUAL_BILL_NO,
        sb.DAT, sb.CUST_NO, sb.CUST_NAME, sb.TEL_NO1, sb.BENEFICIARY_NAME,
        sb.GROUP_NO, sb.BILLS_KINDS, sb.ORDSID, sb.BILL_TYPE, sb.TOTAL, sb.NET, sb.AMOUNT_PAID,
        sb.PRINT_DATE, sb.PRINT_USER, sb.CREATED_BY_NAME, sb.CREATED_ON,
        sb.LAST_UPDATED_BY_NAME, sb.LAST_UPDATED_ON';

    /**
     * عدادات محطات الخياط الثلاث
     * The three tailor-station counters.
     *
     * @return array<string, array{pieces: int, invoices: int}>
     */
    public function summary(): array
    {
        $conn = DB::connection('oracle');

        $toTailor = (array) $conn->selectOne(
            'SELECT COUNT(*) AS PIECES, COUNT(DISTINCT mc.OHID) AS INVOICES
               FROM ACCOUNTS.SALES_BILL sb
               JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
              WHERE mc.ORDSDID = 4
                AND NVL(mc.F_CANCEL, 0) = 0
                AND sb.BILLS_KINDS NOT IN (2, 3, 4)'
        );

        $fromTailor = (array) $conn->selectOne(
            'SELECT COUNT(*) AS PIECES, COUNT(DISTINCT mc.OHID) AS INVOICES
               FROM ACCOUNTS.SALES_BILL sb
               JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
              WHERE mc.ORDSDID = 6
                AND NVL(mc.F_CANCEL, 0) = 0
                AND sb.BILLS_KINDS NOT IN (2, 3, 4)
                AND EXISTS (
                    SELECT 1 FROM ACCOUNTS.CUTING_TRANSD ct
                     WHERE ct.OHDID = mc.OHDID
                       AND ct.ORDSID = 6
                       AND NVL(ct.CANCEL, 0) <> 1
                )'
        );

        return [
            TailorPolicy::SECTION_TO_TAILOR => [
                'pieces' => (int) ($toTailor['PIECES'] ?? $toTailor['pieces'] ?? 0),
                'invoices' => (int) ($toTailor['INVOICES'] ?? $toTailor['invoices'] ?? 0),
            ],
            TailorPolicy::SECTION_FROM_TAILOR => [
                'pieces' => (int) ($fromTailor['PIECES'] ?? $fromTailor['pieces'] ?? 0),
                'invoices' => (int) ($fromTailor['INVOICES'] ?? $fromTailor['invoices'] ?? 0),
            ],
            TailorPolicy::SECTION_TAILOR_TRANSFER => [
                'pieces' => (int) ($fromTailor['PIECES'] ?? $fromTailor['pieces'] ?? 0),
                'invoices' => (int) ($fromTailor['INVOICES'] ?? $fromTailor['invoices'] ?? 0),
            ],
        ];
    }

    /**
     * فواتير التسليم إلى الخياط — قطع مستلمة من القص (حالة 4)
     *
     * @param  array{search?: string, status?: string, classification?: string, sort?: string}  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function deliveryInvoices(array $filters, int $page, int $limit): array
    {
        $binds = [];
        $search = trim((string) ($filters['search'] ?? ''));
        $sort = ($filters['sort'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $status = (string) ($filters['status'] ?? 'all');
        $classification = (string) ($filters['classification'] ?? 'all');

        $where = ' FROM ACCOUNTS.SALES_BILL sb
                   JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
                   LEFT JOIN ACCOUNTS.CHART_ACC ca ON ca.ACC_NO = sb.ACC_NO
                  WHERE mc.ORDSDID = 4
                    AND NVL(mc.F_CANCEL, 0) = 0';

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
     * فواتير الاستلام من الخياط — قطع عند خياط مع حركة تسليم سارية (ORDSID=6)
     *
     * @param  array{search?: string, tailor_no?: int|null, status?: string, classification?: string, sort?: string}  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function receiptInvoices(array $filters, int $page, int $limit): array
    {
        $binds = [];
        $search = trim((string) ($filters['search'] ?? ''));
        $tailorNo = $filters['tailor_no'] ?? null;
        $sort = ($filters['sort'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $status = (string) ($filters['status'] ?? 'all');
        $classification = (string) ($filters['classification'] ?? 'all');

        $where = ' FROM ACCOUNTS.SALES_BILL sb
                   JOIN ACCOUNTS.MULTI_CLOTHS mc ON mc.OHID = sb.OHID
                   LEFT JOIN ACCOUNTS.CHART_ACC ca ON ca.ACC_NO = sb.ACC_NO
                   JOIN (
                        SELECT OHDID, MIN(DDATE) AS FIRST_D
                          FROM ACCOUNTS.CUTING_TRANSD
                         WHERE ORDSID = 6
                           AND NVL(CANCEL, 0) <> 1
                         GROUP BY OHDID
                   ) mv ON mv.OHDID = mc.OHDID
                  WHERE mc.ORDSDID = 6
                    AND NVL(mc.F_CANCEL, 0) = 0
                    AND sb.BILLS_KINDS NOT IN (2, 3, 4)';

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

        if ($classification === 'ready') {
            $where .= ' AND NVL(ca.GROUP_ID, 5) = 6';
        } elseif ($classification === 'orders' || $classification === 'detail') {
            $where .= ' AND NVL(ca.GROUP_ID, 5) = 5';
        } elseif ($classification === 'urgent') {
            $where .= ' AND NVL(sb.URGENT, 0) = 1';
        }

        if ($tailorNo !== null) {
            $where .= ' AND mc.TAILOR_NO1 = :tailor_no';
            $binds['tailor_no'] = $tailorNo;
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
                          MIN(TO_CHAR(mv.FIRST_D, \'YYYY-MM-DD\')) AS DELIVERED_ISO,
                          MAX(ROUND(SYSDATE - mv.FIRST_D)) AS OLDEST_DAYS,
                          MAX(mc.TAILOR_NO1) AS TAILOR_NO';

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
     * قطع فاتورة واحدة حسب المحطة
     *
     * @return list<array<string, mixed>>
     */
    public function pieces(string $section, int $ohid, ?int $tailorNo = null): array
    {
        $binds = ['ohid' => $ohid];
        $where = ' WHERE mc.OHID = :ohid AND NVL(mc.F_CANCEL, 0) = 0';

        switch ($section) {
            case TailorPolicy::SECTION_TO_TAILOR:
                $where .= ' AND mc.ORDSDID = 4 AND sb.BILLS_KINDS NOT IN (2, 3, 4)';
                break;

            case TailorPolicy::SECTION_FROM_TAILOR:
                $where .= ' AND mc.ORDSDID = 6 AND sb.BILLS_KINDS NOT IN (2, 3, 4)
                            AND EXISTS (
                                SELECT 1 FROM ACCOUNTS.CUTING_TRANSD ct
                                 WHERE ct.OHDID = mc.OHDID
                                   AND ct.ORDSID = 6
                                   AND NVL(ct.CANCEL, 0) <> 1
                            )';
                if ($tailorNo !== null) {
                    $where .= ' AND mc.TAILOR_NO1 = :tailor_no';
                    $binds['tailor_no'] = $tailorNo;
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
                       mc.TAILOR_NO1, mc.TAILOR_PCS_PRICE1,
                       TO_CHAR(mc.TAILOR_DATE, \'YYYY-MM-DD\') AS TAILOR_DATE_ISO,
                       TO_CHAR(mc.TAILOR_DATE, \'DD/MM/YYYY\') AS TAILOR_DATE_TXT,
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
     * كل الخياطين لاختيار وجهة التسليم أو التحويل
     *
     * @return list<array<string, mixed>>
     */
    public function tailorsForDelivery(): array
    {
        return DB::connection('oracle')->select(
            'SELECT TAILOR_NO, TAILOR_NAME, TAILOR_PHONE1, TAILOR_STATUS
               FROM ACCOUNTS.TAILOR
              WHERE TRIM(TAILOR_STATUS) IS NOT NULL
              ORDER BY TAILOR_NAME'
        );
    }

    /**
     * الخياطون الذين لديهم قطع فعلية (حالة 6) مع العدد وأقدم يوم
     *
     * @return list<array<string, mixed>>
     */
    public function tailorsWithWork(): array
    {
        // TAILOR_STATUS VARCHAR2: فلترة 'فعال'/'معطل' (من الإضافة/التبديل) في PHP
        // لتجنّب استبعاد خياطين نشطين أُضيفوا عبر التطبيق (كما في cuttersWithWork).
        // TAILOR_STATUS is VARCHAR2: filter 'فعال'/'معطل' (from add/toggle) in PHP
        // so app-added active tailors are not silently excluded (mirrors cuttersWithWork).
        $rows = DB::connection('oracle')->select(
            'SELECT t.TAILOR_NO, t.TAILOR_NAME, t.TAILOR_PHONE1, t.TAILOR_STATUS,
                    w.PIECES, w.INVOICES, w.OLDEST_DAYS
               FROM (
                    SELECT mc.TAILOR_NO1 AS NO,
                           COUNT(*) AS PIECES,
                           COUNT(DISTINCT mc.OHID) AS INVOICES,
                           MAX(ROUND(SYSDATE - mv.FIRST_D)) AS OLDEST_DAYS
                      FROM ACCOUNTS.MULTI_CLOTHS mc
                      LEFT JOIN (
                           SELECT OHDID, MIN(DDATE) AS FIRST_D
                             FROM ACCOUNTS.CUTING_TRANSD
                            WHERE ORDSID = 6
                              AND NVL(CANCEL, 0) <> 1
                            GROUP BY OHDID
                      ) mv ON mv.OHDID = mc.OHDID
                     WHERE mc.ORDSDID = 6
                       AND NVL(mc.F_CANCEL, 0) = 0
                     GROUP BY mc.TAILOR_NO1
               ) w
               JOIN ACCOUNTS.TAILOR t ON t.TAILOR_NO = w.NO
              ORDER BY w.PIECES DESC, t.TAILOR_NAME'
        );

        $active = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $status = ArabicEncoding::fixMojibake(
                trim((string) ($r['TAILOR_STATUS'] ?? $r['tailor_status'] ?? ''))
            );
            if ($status === '1' || str_contains($status, 'فعال')) {
                $active[] = $row;
            }
        }

        return $active;
    }

    /**
     * الأقمشة الموزَّعة على خياط محدد — قطع الحالة 6 مع حالة الإلغاء
     *
     * @return list<array<string, mixed>>
     */
    public function distributedFabrics(int $tailorNo): array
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
                    TO_CHAR(NVL(mc.TAILOR_DATE, ct.DDATE), \'YYYY-MM-DD\') AS DELIVERED_ISO,
                    TO_CHAR(NVL(mc.TAILOR_DATE, ct.DDATE), \'DD/MM/YYYY\') AS DELIVERED_TXT,
                    s.L1, s.L5,
                    ct.CANCEL, ct.CANCEL_NOTE,
                    TO_CHAR(ct.CANCEL_DATE, \'DD/MM/YYYY\') AS CANCEL_DATE_TXT,
                    mc.TAILOR_NO_OLD, mc.RESON_CHANG2
               FROM ACCOUNTS.MULTI_CLOTHS mc
               JOIN ACCOUNTS.SALES_BILL sb ON sb.OHID = mc.OHID
               LEFT JOIN ACCOUNTS.CHART_ACC ca ON ca.ACC_NO = sb.ACC_NO
               LEFT JOIN ACCOUNTS.SALES_DETAILES_SHAPES s
                      ON s.OHID = mc.OHID AND s.SEQ_NO = mc.SEQ_NO
               LEFT JOIN (
                    SELECT OHDID, MAX(TR_INV_D_ID) AS LATEST_D_ID
                      FROM ACCOUNTS.CUTING_TRANSD
                     WHERE ORDSID = 6
                     GROUP BY OHDID
               ) latest ON latest.OHDID = mc.OHDID
               LEFT JOIN ACCOUNTS.CUTING_TRANSD ct
                      ON ct.TR_INV_D_ID = latest.LATEST_D_ID
              WHERE mc.ORDSDID = 6
                AND mc.TAILOR_NO1 = :tailor_no
                AND NVL(mc.F_CANCEL, 0) = 0
              ORDER BY CASE WHEN NVL(sb.URGENT, 0) = 1 THEN 0 ELSE 1 END ASC,
                       sb.DAT ASC,
                       mc.OHDID ASC,
                       mc.SEQ_NO1 ASC',
            ['tailor_no' => $tailorNo]
        );
    }

    /**
     * الأقمشة المستلمة من خياط — قطع الحالة 8 مع حالة إلغاء آخر حركة ORDSID=8
     *
     * @return list<array<string, mixed>>
     */
    public function receivedFabrics(int $tailorNo): array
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
                    TO_CHAR(mc.TAILOR_DATE, \'YYYY-MM-DD\') AS DELIVERED_ISO,
                    TO_CHAR(mc.TAILOR_DATE, \'DD/MM/YYYY\') AS DELIVERED_TXT,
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
                     WHERE ORDSID = 8
                     GROUP BY OHDID
               ) latest ON latest.OHDID = mc.OHDID
               LEFT JOIN ACCOUNTS.CUTING_TRANSD ct
                      ON ct.TR_INV_D_ID = latest.LATEST_D_ID
              WHERE mc.ORDSDID = 8
                AND mc.TAILOR_NO1 = :tailor_no
                AND NVL(mc.F_CANCEL, 0) = 0
              ORDER BY mc.TAILOR_DATE DESC, mc.OHDID DESC',
            ['tailor_no' => $tailorNo]
        );
    }

    /**
     * كشف الطلبات المسلَّمة للخياطين في فترة (CUTTING_BILL_IN_TAILOR)
     *
     * @return list<array<string, mixed>>
     */
    public function tailorReportDet(string $from, string $to): array
    {
        return $this->tailorReportDetFor(null, $from, $to);
    }

    /**
     * كشف التسليم لخياط واحد أو للجميع
     *
     * @return list<array<string, mixed>>
     */
    public function tailorReportDetFor(?int $tailorNo, string $from, string $to): array
    {
        $binds = ['fd' => $from, 'td' => $to];
        $where = '';
        if ($tailorNo !== null) {
            $where = ' AND TAILOR_NO1 = :tailor_no';
            $binds['tailor_no'] = $tailorNo;
        }

        return DB::connection('oracle')->select(
            'SELECT TAILOR_NO1, TAILOR_NAME1 AS TAILOR_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    TO_CHAR(DAT, \'DD/MM/YYYY\') AS DAT,
                    STYLE_NAME, QTY, MANUAL_BILL_NO, OHID, CUST_NAME, POST,
                    ORDSTAT_NAME, OHDID
               FROM ACCOUNTS.CUTTING_BILL_IN_TAILOR
              WHERE DDATE >= TO_DATE(:fd, \'DD/MM/YYYY\')
                AND DDATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                '.$where.'
              ORDER BY OHDID',
            $binds
        );
    }

    /**
     * كشف الطلبات غير المنجَزة عند الخياطين حتى تاريخ
     *
     * @return list<array<string, mixed>>
     */
    public function tailorReportUn(string $to, ?int $tailorNo = null): array
    {
        $binds = ['td' => $to];
        $where = '';
        if ($tailorNo !== null) {
            $where = ' AND TAILOR_NO1 = :tailor_no';
            $binds['tailor_no'] = $tailorNo;
        }

        return DB::connection('oracle')->select(
            'SELECT TAILOR_NO1, TAILOR_NAME1 AS TAILOR_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    TO_CHAR(DAT, \'DD/MM/YYYY\') AS DAT,
                    STYLE_NAME, QTY, MANUAL_BILL_NO, OHID, CUST_NAME, POST,
                    ORDSTAT_NAME, OHDID, TIME1
               FROM ACCOUNTS.CUTTING_BILL_IN_TAILOR
              WHERE DDATE <= TO_DATE(:td, \'DD/MM/YYYY\')
                AND POST = 0
                '.$where.'
              ORDER BY DDATE',
            $binds
        );
    }

    /**
     * خلاص تسليم الخياطين حسب الموديل (TAILOR_TO_QTY)
     *
     * @return list<array<string, mixed>>
     */
    public function tailorReportQty(string $from, string $to, ?int $tailorNo = null): array
    {
        $binds = ['fd' => $from, 'td' => $to];
        $where = '';
        if ($tailorNo !== null) {
            $where = ' AND TAILOR_NO = :tailor_no';
            $binds['tailor_no'] = $tailorNo;
        }

        return DB::connection('oracle')->select(
            'SELECT TAILOR_NO, TAILOR_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    STYLE_NAME, SUM(SQTY) AS SQTY
               FROM ACCOUNTS.TAILOR_TO_QTY
              WHERE DDATE >= TO_DATE(:fd, \'DD/MM/YYYY\')
                AND DDATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                '.$where.'
              GROUP BY TAILOR_NO, TAILOR_NAME, DDATE, STYLE_NAME
              ORDER BY TAILOR_NAME, DDATE, STYLE_NAME',
            $binds
        );
    }

    /**
     * خلاص استلام خياط واحد — رصيد مرحّل + حركات الفترة (TAILOR_FROM_QTY)
     *
     * @return list<array<string, mixed>>
     */
    public function tailorReceiptReportQtyOne(string $from, string $to, int $tailorNo): array
    {
        return DB::connection('oracle')->select(
            'SELECT D, TAILOR_NO, TAILOR_NAME, DDATE, PAL, STYLE_NAME, SQTY, AMT, POSTED, UN, ACC_NO
               FROM (
                    SELECT 1 AS D, q.TAILOR_NO, q.TAILOR_NAME, NULL AS DDATE, SUM(q.SQTY) AS PAL,
                           q.STYLE_NAME, SUM(q.SQTY) AS SQTY, 0 AS AMT, 0 AS POSTED, 0 AS UN, t.ACC_NO
                      FROM ACCOUNTS.TAILOR_FROM_QTY q
                      JOIN ACCOUNTS.TAILOR t ON t.TAILOR_NO = q.TAILOR_NO
                     WHERE q.TAILOR_DATE < TO_DATE(:fd1, \'DD/MM/YYYY\')
                       AND NVL(q.POST, 0) = 0
                       AND q.TAILOR_NO = :tailor_no1
                     GROUP BY q.TAILOR_NO, q.TAILOR_NAME, q.STYLE_NAME, t.ACC_NO
                    HAVING NVL(SUM(DECODE(q.POST, 0, 0, q.SQTY)), 0) = 0
                    UNION ALL
                    SELECT 2 AS D, q.TAILOR_NO, q.TAILOR_NAME,
                           TO_CHAR(q.DDATE, \'DD/MM/YYYY\'), 0 AS PAL,
                           q.STYLE_NAME, SUM(q.SQTY) AS SQTY, 0 AS AMT,
                           NVL(SUM(DECODE(q.POST, 0, 0, q.SQTY)), 0) AS POSTED,
                           NVL(SUM(q.UN), 0) AS UN, t.ACC_NO
                      FROM ACCOUNTS.TAILOR_FROM_QTY q
                      JOIN ACCOUNTS.TAILOR t ON t.TAILOR_NO = q.TAILOR_NO
                     WHERE q.TAILOR_DATE >= TO_DATE(:fd2, \'DD/MM/YYYY\')
                       AND q.TAILOR_DATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                       AND q.TAILOR_NO = :tailor_no2
                     GROUP BY q.TAILOR_NO, q.TAILOR_NAME, TO_CHAR(q.DDATE, \'DD/MM/YYYY\'), q.STYLE_NAME, t.ACC_NO
               ) r
              ORDER BY D, DDATE, STYLE_NAME',
            [
                'fd1' => $from, 'tailor_no1' => $tailorNo,
                'fd2' => $from, 'td' => $to, 'tailor_no2' => $tailorNo,
            ]
        );
    }

    /**
     * كشف الطلبات المنجَزة للخياطين في فترة — بعمود المحتسب للخياط
     *
     * @return list<array<string, mixed>>
     */
    public function tailorReceiptReportDone(string $from, string $to, ?int $tailorNo = null): array
    {
        $binds = ['fd' => $from, 'td' => $to];
        $where = '';
        if ($tailorNo !== null) {
            $where = ' AND TAILOR_NO1 = :tailor_no';
            $binds['tailor_no'] = $tailorNo;
        }

        return DB::connection('oracle')->select(
            'SELECT TAILOR_NO1, TAILOR_NAME1 AS TAILOR_NAME,
                    TO_CHAR(DDATE, \'DD/MM/YYYY\') AS DDATE,
                    TO_CHAR(DAT, \'DD/MM/YYYY\') AS DAT,
                    STYLE_NAME, QTY, MANUAL_BILL_NO, OHID, CUST_NAME, POST,
                    ORDSTAT_NAME, OHDID, CALC_TAILOR
               FROM ACCOUNTS.CUTTING_BILL_IN_TAILOR
              WHERE DDATE >= TO_DATE(:fd, \'DD/MM/YYYY\')
                AND DDATE < TO_DATE(:td, \'DD/MM/YYYY\') + 1
                AND NVL(TAILOR_DONE, 0) = 1
                '.$where.'
              ORDER BY OHDID',
            $binds
        );
    }

    /**
     * صفحة Oracle 11g: عدّاد المجموعة ثم ROWNUM داخل غلافين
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

        $rows = array_map(static function (object|array $row): array {
            $array = (array) $row;
            unset($array['RN'], $array['rn']);

            return $array;
        }, $rows);

        return [$rows, $total];
    }

    /**
     * شرط بحث عربي بالصيغتين ورقم الفاتورة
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
