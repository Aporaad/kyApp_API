<?php

namespace App\Http\Controllers\Sales;

use App\Support\ArabicEncoding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * متحكم تقارير المبيعات — تجميعات وإحصاءات للقراءة فقط
 * Sales report controller — aggregate statistics, read-only.
 *
 * كل الأرقام تُحسب على الخادم من نفس مصدر الحقيقة (SALES_BILL بتمييز المبيعات + RETURN_SALES)،
 * ولا يقبل العميل أي مبلغ جاهز. عند تفعيل فلاتر الأصناف (المجموعات الرئيسية/الفرعية/الفئات)
 * تُحصر المجاميع والتوزيعات ضمن نطاق السطور المطابقة فقط.
 */
class SalesReportController extends SalesBaseController
{
    private const TABLE = 'ACCOUNTS.SALES_BILL';

    private const TABLE_DETAILS = 'ACCOUNTS.SALES_DETAILES';

    private const TABLE_RETURNS = 'ACCOUNTS.RETURN_SALES';

    private const TABLE_RETURN_DETAILS = 'ACCOUNTS.RETURN_SALES_DETAILES';

    private const TABLE_SANFS = 'ACCOUNTS.SANFS';

    private const TABLE_GROUPS = 'ACCOUNTS.GROUP1';

    private const TABLE_TYPES = 'ACCOUNTS.TYPES';

    private const TABLE_CATEGORIES = 'ACCOUNTS.CATEGORY';

    public function report(Request $request): JsonResponse
    {
        try {
            $mainGroups = $this->parseIntList($request, 'main_groups');
            $subGroups = $this->parseIntList($request, 'sub_groups');
            $categories = $this->parseIntList($request, 'categories');
            $hasItemFilters = $mainGroups !== [] || $subGroups !== [] || $categories !== [];

            $periodType = $this->resolvePeriodType((string) ($request->input('period_type') ?? 'monthly'));

            // 1) شروط الرأس للفواتير + شروط الأصناف
            $billBindings = [];
            $billWhere = $this->buildBillWhere($request, $billBindings, 'b', $mainGroups, $subGroups, $categories);

            // شروط السطور (للاستعلامات التي تربط SALES_DETAILES + SANFS)
            $lineBindings = [];
            $lineWhere = $this->buildLineWhere($request, $lineBindings, 'b', 's', $mainGroups, $subGroups, $categories);

            // 2) المجاميع الرئيسية لفواتير المبيعات
            if ($hasItemFilters) {
                $agg = DB::connection('oracle')->selectOne(
                    'SELECT COUNT(DISTINCT b.BILL_NO || \'-\' || b.YEAR) AS BILLS,
                            NVL(SUM(NVL(d.TOTAL, 0)), 0) AS TOTAL,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.DISCOUNT, 0) / b.TOTAL) ELSE 0 END), 0) AS DISCOUNT,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS NET,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.AMOUNT_PAID, 0) / b.TOTAL) ELSE 0 END), 0) AS PAID
                       FROM '.self::TABLE_DETAILS.' d
                       JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                      WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere,
                    array_merge([self::CUTTING_OR_SALES], $lineBindings)
                );
                $agg = array_change_key_case((array) $agg);
                $net = (float) ($agg['net'] ?? 0);
                $paid = (float) ($agg['paid'] ?? 0);
                $remaining = max(0.0, $net - $paid);
            } else {
                $agg = DB::connection('oracle')->selectOne(
                    'SELECT COUNT(*) AS BILLS,
                            NVL(SUM(b.TOTAL),0) AS TOTAL,
                            NVL(SUM(b.DISCOUNT),0) AS DISCOUNT,
                            NVL(SUM(b.NET),0) AS NET,
                            NVL(SUM(b.AMOUNT_PAID),0) AS PAID,
                            NVL(SUM(NVL(b.NET,0) - NVL(b.AMOUNT_PAID,0)),0) AS REMAINING
                       FROM '.self::TABLE.' b
                      WHERE b.CUTTING_OR_SLAES = ?'.$billWhere,
                    array_merge([self::CUTTING_OR_SALES], $billBindings)
                );
                $agg = array_change_key_case((array) $agg);
                $net = (float) ($agg['net'] ?? 0);
                $paid = (float) ($agg['paid'] ?? 0);
                $remaining = (float) ($agg['remaining'] ?? 0);
            }

            // 3) المجاميع وجدول مردودات المبيعات ضمن نفس النطاق
            $retBindings = [];
            $retWhere = $this->buildReturnWhere($request, $retBindings, 'r', $mainGroups, $subGroups, $categories);

            if ($hasItemFilters) {
                $retLineBindings = [];
                $retLineWhere = $this->buildReturnLineWhere($request, $retLineBindings, 'r', 's', $mainGroups, $subGroups, $categories);
                $retAgg = DB::connection('oracle')->selectOne(
                    'SELECT COUNT(DISTINCT r.RETURN_NO || \'-\' || r.YEAR) AS BILLS,
                            NVL(SUM(CASE WHEN NVL(r.RETURN_TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(r.NET, 0) / r.RETURN_TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS NET
                       FROM '.self::TABLE_RETURN_DETAILS.' d
                       JOIN '.self::TABLE_RETURNS.' r ON r.RETURN_NO = d.RETURN_NO AND r.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                      WHERE 1=1'.$retLineWhere,
                    $retLineBindings
                );
            } else {
                $retAgg = DB::connection('oracle')->selectOne(
                    'SELECT COUNT(*) AS BILLS, NVL(SUM(r.NET),0) AS NET
                       FROM '.self::TABLE_RETURNS.' r
                      WHERE 1=1'.$retWhere,
                    $retBindings
                );
            }
            $retAgg = array_change_key_case((array) $retAgg);
            $retNet = (float) ($retAgg['net'] ?? 0);

            $summary = [
                'bills_count' => (int) ($agg['bills'] ?? 0),
                'returns_count' => (int) ($retAgg['bills'] ?? 0),
                'total' => (float) ($agg['total'] ?? 0),
                'discount' => (float) ($agg['discount'] ?? 0),
                'net' => $net,
                'paid' => $paid,
                'remaining' => $remaining,
                'returns_total' => $retNet,
                'net_after_returns' => $net - $retNet,
            ];

            // 4) التوزيع حسب حالة السداد
            $statusExpr = "CASE
                WHEN NVL(b.NET,0) <= 0 THEN 'paid'
                WHEN NVL(b.AMOUNT_PAID,0) >= NVL(b.NET,0) THEN 'paid'
                WHEN NVL(b.AMOUNT_PAID,0) > 0 THEN 'partial'
                ELSE 'unpaid' END";

            if ($hasItemFilters) {
                $statusRows = DB::connection('oracle')->select(
                    "SELECT {$statusExpr} AS ST,
                            COUNT(DISTINCT b.BILL_NO || '-' || b.YEAR) AS C,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS AMT
                       FROM ".self::TABLE_DETAILS.' d
                       JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                      WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere."
                      GROUP BY {$statusExpr}",
                    array_merge([self::CUTTING_OR_SALES], $lineBindings)
                );
            } else {
                $statusRows = DB::connection('oracle')->select(
                    "SELECT {$statusExpr} AS ST,
                            COUNT(*) AS C, NVL(SUM(b.NET),0) AS AMT
                       FROM ".self::TABLE.' b
                      WHERE b.CUTTING_OR_SLAES = ?'.$billWhere."
                      GROUP BY {$statusExpr}",
                    array_merge([self::CUTTING_OR_SALES], $billBindings)
                );
            }
            $byStatus = array_map(static function ($r): array {
                $a = array_change_key_case((array) $r);

                return [
                    'status' => (string) $a['st'],
                    'count' => (int) $a['c'],
                    'amount' => (float) $a['amt'],
                ];
            }, $statusRows);

            // 4b) التوزيع حسب نوع الفاتورة (1 نقدي، 2 آجل، 3 متعدد)
            if ($hasItemFilters) {
                $billTypeRows = DB::connection('oracle')->select(
                    'SELECT NVL(b.BILL_TYPE, 0) AS BT,
                            COUNT(DISTINCT b.BILL_NO || \'-\' || b.YEAR) AS C,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS AMT
                       FROM '.self::TABLE_DETAILS.' d
                       JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                      WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere.'
                      GROUP BY NVL(b.BILL_TYPE, 0)
                      ORDER BY AMT DESC',
                    array_merge([self::CUTTING_OR_SALES], $lineBindings)
                );
            } else {
                $billTypeRows = DB::connection('oracle')->select(
                    'SELECT NVL(b.BILL_TYPE, 0) AS BT, COUNT(*) AS C, NVL(SUM(b.NET),0) AS AMT
                       FROM '.self::TABLE.' b
                      WHERE b.CUTTING_OR_SLAES = ?'.$billWhere.'
                      GROUP BY NVL(b.BILL_TYPE, 0)
                      ORDER BY AMT DESC',
                    array_merge([self::CUTTING_OR_SALES], $billBindings)
                );
            }
            $byBillType = array_map(static function ($r): array {
                $a = array_change_key_case((array) $r);
                $bt = (int) ($a['bt'] ?? 0);
                $label = match ($bt) {
                    1 => 'نقدي',
                    2 => 'آجل',
                    3 => 'متعدد',
                    0 => 'غير محدد',
                    default => 'نوع '.$bt,
                };

                return [
                    'bill_type' => $bt,
                    'label' => $label,
                    'count' => (int) ($a['c'] ?? 0),
                    'amount' => (float) ($a['amt'] ?? 0),
                ];
            }, $billTypeRows);

            // 5) التوزيع حسب الفئة (ضمن نطاق المعطيات)
            $catRows = DB::connection('oracle')->select(
                'SELECT NVL(s.CAT_NO, 0) AS CAT_NO,
                        NVL(MAX(NVL(c.CATEGORY, c.CAT_NAME)), \'بدون فئة\') AS CAT_NAME,
                        COUNT(DISTINCT b.BILL_NO || \'-\' || b.YEAR) AS C,
                        NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS AMT
                   FROM '.self::TABLE_DETAILS.' d
                   JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                   LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                   LEFT JOIN '.self::TABLE_CATEGORIES.' c ON c.CAT_NO = s.CAT_NO
                  WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere.'
                  GROUP BY NVL(s.CAT_NO, 0)
                  ORDER BY AMT DESC',
                array_merge([self::CUTTING_OR_SALES], $lineBindings)
            );
            $byCategory = array_map(static function ($r): array {
                $a = array_change_key_case((array) $r);

                return [
                    'category_no' => (int) ($a['cat_no'] ?? 0),
                    'category' => (string) ($a['cat_name'] ?? 'بدون فئة'),
                    'count' => (int) ($a['c'] ?? 0),
                    'amount' => (float) ($a['amt'] ?? 0),
                ];
            }, $catRows);

            // 6) المبيعات حسب الفترة (يومي / أسبوعي / شهري / سنوي)
            // نجلب التجميع اليومي مرة واحدة ونشتق منه الفترات الأربع مع ملء النطاق الزمني عند تحديده.
            if ($hasItemFilters) {
                $dailyRows = DB::connection('oracle')->select(
                    "SELECT TO_CHAR(b.DAT,'YYYY-MM-DD') AS P,
                            COUNT(DISTINCT b.BILL_NO || '-' || b.YEAR) AS C,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS AMT
                       FROM ".self::TABLE_DETAILS.' d
                       JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                      WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere."
                      GROUP BY TO_CHAR(b.DAT,'YYYY-MM-DD')
                      ORDER BY P",
                    array_merge([self::CUTTING_OR_SALES], $lineBindings)
                );
            } else {
                $dailyRows = DB::connection('oracle')->select(
                    "SELECT TO_CHAR(b.DAT,'YYYY-MM-DD') AS P, COUNT(*) AS C, NVL(SUM(b.NET),0) AS AMT
                       FROM ".self::TABLE.' b
                      WHERE b.CUTTING_OR_SLAES = ?'.$billWhere."
                      GROUP BY TO_CHAR(b.DAT,'YYYY-MM-DD')
                      ORDER BY P",
                    array_merge([self::CUTTING_OR_SALES], $billBindings)
                );
            }
            $byPeriods = $this->buildPeriodSeries(
                $dailyRows,
                $request->input('from_date'),
                $request->input('to_date')
            );
            $byPeriod = $byPeriods[$periodType] ?? $byPeriods['monthly'];

            // 7) المجموعات الرئيسية (عند تحديد أكثر من مجموعة رئيسية)
            $mainGroupsStats = [];
            if (count($mainGroups) > 1) {
                $mgRows = DB::connection('oracle')->select(
                    'SELECT NVL(s.GROUPNO, 0) AS ID,
                            NVL(MAX(g.GROUP_NAME), \'بدون مجموعة\') AS NM,
                            COUNT(DISTINCT b.BILL_NO || \'-\' || b.YEAR) AS SALES_CNT,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS NET_AMT
                       FROM '.self::TABLE_DETAILS.' d
                       JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                       LEFT JOIN '.self::TABLE_GROUPS.' g ON g.GROUP_NO = s.GROUPNO
                      WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere.'
                      GROUP BY NVL(s.GROUPNO, 0)
                      ORDER BY NET_AMT DESC',
                    array_merge([self::CUTTING_OR_SALES], $lineBindings)
                );
                $mainGroupsStats = array_map(static function ($r): array {
                    $a = array_change_key_case((array) $r);

                    return [
                        'id' => (int) ($a['id'] ?? 0),
                        'name' => (string) ($a['nm'] ?? 'بدون مجموعة'),
                        'sales_count' => (int) ($a['sales_cnt'] ?? 0),
                        'net_amount' => (float) ($a['net_amt'] ?? 0),
                    ];
                }, $mgRows);
            }

            // 8) المجموعات الفرعية (عند تحديد أكثر من مجموعة فرعية)
            $subGroupsStats = [];
            if (count($subGroups) > 1) {
                $sgRows = DB::connection('oracle')->select(
                    'SELECT NVL(s.TYPE_NO, 0) AS ID,
                            NVL(MAX(t.TYPE_NAME), \'بدون مجموعة فرعية\') AS NM,
                            COUNT(DISTINCT b.BILL_NO || \'-\' || b.YEAR) AS SALES_CNT,
                            NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END), 0) AS NET_AMT
                       FROM '.self::TABLE_DETAILS.' d
                       JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                       LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                       LEFT JOIN '.self::TABLE_TYPES.' t ON t.TYPE_NO = s.TYPE_NO
                      WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere.'
                      GROUP BY NVL(s.TYPE_NO, 0)
                      ORDER BY NET_AMT DESC',
                    array_merge([self::CUTTING_OR_SALES], $lineBindings)
                );
                $subGroupsStats = array_map(static function ($r): array {
                    $a = array_change_key_case((array) $r);

                    return [
                        'id' => (int) ($a['id'] ?? 0),
                        'name' => (string) ($a['nm'] ?? 'بدون مجموعة فرعية'),
                        'sales_count' => (int) ($a['sales_cnt'] ?? 0),
                        'net_amount' => (float) ($a['net_amt'] ?? 0),
                    ];
                }, $sgRows);
            }

            // 9) أعلى الأصناف مبيعاً (بدون قصر على 10، ليتاح التمرير داخل القسم)
            $itemRows = DB::connection('oracle')->select(
                'SELECT d.SANF_NO AS NO,
                        MAX(s.SANF_NAME) AS NM,
                        COUNT(DISTINCT b.BILL_NO || \'-\' || b.YEAR) AS BILLS_CNT,
                        NVL(SUM(d.QTY),0) AS Q,
                        NVL(SUM(CASE WHEN NVL(b.TOTAL, 0) > 0 THEN NVL(d.TOTAL, 0) * (NVL(b.NET, 0) / b.TOTAL) ELSE NVL(d.TOTAL, 0) END),0) AS AMT
                   FROM '.self::TABLE_DETAILS.' d
                   JOIN '.self::TABLE.' b ON b.BILL_NO = d.BILL_NO AND b.YEAR = d.YEAR
                   LEFT JOIN '.self::TABLE_SANFS.' s ON s.SANF_NO = d.SANF_NO
                  WHERE b.CUTTING_OR_SLAES = ?'.$lineWhere.'
                  GROUP BY d.SANF_NO
                  ORDER BY AMT DESC',
                array_merge([self::CUTTING_OR_SALES], $lineBindings)
            );
            $topItems = array_map(static function ($r): array {
                $a = array_change_key_case((array) $r);

                return [
                    'sanf_no' => (int) $a['no'],
                    'sanf_name' => $a['nm'] ?? null,
                    'bills_count' => (int) ($a['bills_cnt'] ?? 0),
                    'qty' => (float) ($a['q'] ?? 0),
                    'amount' => (float) ($a['amt'] ?? 0),
                ];
            }, array_slice($itemRows, 0, 100));

            // 10) أعلى العملاء (قيمة)
            $custRows = DB::connection('oracle')->select(
                'SELECT MAX(b.CUST_NAME) AS NM, NVL(SUM(b.NET),0) AS AMT, COUNT(*) AS C
                   FROM '.self::TABLE.' b
                  WHERE b.CUTTING_OR_SLAES = ? AND b.CUST_NO IS NOT NULL'.$billWhere.'
                  GROUP BY b.CUST_NO
                  ORDER BY AMT DESC',
                array_merge([self::CUTTING_OR_SALES], $billBindings)
            );
            $topCustomers = array_map(static function ($r): array {
                $a = array_change_key_case((array) $r);

                return [
                    'cust_name' => $a['nm'] ?? null,
                    'amount' => (float) $a['amt'],
                    'count' => (int) $a['c'],
                ];
            }, array_slice($custRows, 0, 10));

            // 11) جدول الفواتير ضمن العوامل
            $rows = DB::connection('oracle')->select(
                'SELECT b.BILL_NO, b.YEAR, TO_CHAR(b.DAT,\'YYYY-MM-DD\') AS D, b.CUST_NAME, b.TOTAL, b.DISCOUNT, b.NET, b.AMOUNT_PAID,
                        (NVL(b.NET,0) - NVL(b.AMOUNT_PAID,0)) AS REMAINING, b.BILL_TYPE, b.PAYMENT_METHOD
                   FROM '.self::TABLE.' b
                  WHERE b.CUTTING_OR_SLAES = ?'.$billWhere.'
                  ORDER BY b.DAT DESC, b.BILL_NO DESC',
                array_merge([self::CUTTING_OR_SALES], $billBindings)
            );
            $rows = array_map(function ($r): array {
                $a = array_change_key_case((array) $r);
                $net = (float) ($a['net'] ?? 0);
                $paid = (float) ($a['amount_paid'] ?? 0);

                return [
                    'bill_no' => (int) $a['bill_no'],
                    'year' => (int) $a['year'],
                    'date' => $a['d'] ?? null,
                    'cust_name' => $a['cust_name'] ?? null,
                    'total' => (float) ($a['total'] ?? 0),
                    'discount' => (float) ($a['discount'] ?? 0),
                    'net' => $net,
                    'amount_paid' => $paid,
                    'remaining' => (float) ($a['remaining'] ?? 0),
                    'bill_type' => isset($a['bill_type']) ? (int) $a['bill_type'] : null,
                    'payment_method' => $a['payment_method'] ?? null,
                    'payment_status' => $this->paymentStatus($net, $paid),
                ];
            }, $rows);

            // 12) جدول مردودات المبيعات ضمن العوامل
            $returnRows = DB::connection('oracle')->select(
                'SELECT r.RETURN_NO, r.YEAR, TO_CHAR(r.RET_DATE,\'YYYY-MM-DD\') AS D, r.CUST_NAME,
                        r.RETURN_TOTAL, r.DISCOUNT, r.NET, r.BILL_TYPE
                   FROM '.self::TABLE_RETURNS.' r
                  WHERE 1=1'.$retWhere.'
                  ORDER BY r.RET_DATE DESC, r.RETURN_NO DESC',
                $retBindings
            );
            $returnRows = array_map(static function ($r): array {
                $a = array_change_key_case((array) $r);

                return [
                    'return_no' => (int) $a['return_no'],
                    'year' => (int) $a['year'],
                    'date' => $a['d'] ?? null,
                    'cust_name' => $a['cust_name'] ?? null,
                    'total' => (float) ($a['return_total'] ?? 0),
                    'discount' => (float) ($a['discount'] ?? 0),
                    'net' => (float) ($a['net'] ?? 0),
                    'bill_type' => isset($a['bill_type']) ? (int) $a['bill_type'] : null,
                ];
            }, $returnRows);

            return response()->json([
                'success' => true,
                'message' => 'تم إنشاء تقرير المبيعات / Sales report generated',
                'data' => ArabicEncoding::cleanData([
                    'summary' => $summary,
                    'by_status' => $byStatus,
                    'by_bill_type' => $byBillType,
                    'by_category' => $byCategory,
                    'by_period' => $byPeriod,
                    'by_periods' => $byPeriods,
                    'by_month' => $byPeriod,
                    'period_type' => $periodType,
                    'main_groups_stats' => $mainGroupsStats,
                    'sub_groups_stats' => $subGroupsStats,
                    'top_items' => $topItems,
                    'top_customers' => $topCustomers,
                    'rows' => $rows,
                    'return_rows' => $returnRows,
                ]),
                'meta' => ['generated_at' => now()->toDateTimeString()],
            ], 200);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في إنشاء تقرير المبيعات / Failed to build sales report', $e);
        }
    }

    public function activity(Request $request): JsonResponse
    {
        $action = (string) ($request->input('action') ?? '');
        $map = [
            'print' => ['sales.report_printed', 'طباعة تقرير مبيعات'],
            'export' => ['sales.report_exported', 'تصدير تقرير مبيعات'],
        ];

        if (! isset($map[$action])) {
            return response()->json(['success' => false, 'message' => 'قيمة action غير مدعومة / Unsupported action value'], 422);
        }

        $this->logActivity($request, $map[$action][0], self::ENTITY_REPORT, '', $map[$action][1]);

        return response()->json(['success' => true, 'message' => 'تم التسجيل / Logged'], 200);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * بناء سلاسل الفترات الأربع (يومي/أسبوعي/شهري/سنوي) من التجميع اليومي،
     * مع تعبئة كل الأيام/الأسابيع/الأشهر/السنوات في النطاق الزمني المحدد.
     *
     * @param  list<object|array<string, mixed>>  $dailyRows
     * @return array<string, list<array{period: string, count: int, amount: float}>>
     */
    private function buildPeriodSeries(array $dailyRows, mixed $rawFrom, mixed $rawTo): array
    {
        $dailyMap = [];
        foreach ($dailyRows as $r) {
            $a = array_change_key_case((array) $r);
            $day = trim((string) ($a['p'] ?? ''));
            if ($day === '') {
                continue;
            }
            $dailyMap[$day] = [
                'count' => (int) ($a['c'] ?? 0),
                'amount' => (float) ($a['amt'] ?? 0),
            ];
        }

        $fromDt = is_string($rawFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFrom) === 1
            ? \DateTimeImmutable::createFromFormat('Y-m-d', $rawFrom) ?: null
            : null;
        $toDt = is_string($rawTo) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawTo) === 1
            ? \DateTimeImmutable::createFromFormat('Y-m-d', $rawTo) ?: null
            : null;

        // 1) اليومي
        $daily = [];
        if ($fromDt !== null && $toDt !== null && $fromDt <= $toDt && $fromDt->diff($toDt)->days <= 120) {
            for ($d = $fromDt; $d <= $toDt; $d = $d->modify('+1 day')) {
                $key = $d->format('Y-m-d');
                $v = $dailyMap[$key] ?? ['count' => 0, 'amount' => 0.0];
                $daily[] = ['period' => $key, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        } else {
            ksort($dailyMap);
            foreach ($dailyMap as $key => $v) {
                $daily[] = ['period' => $key, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        }

        // 2) الأسبوعي (بداية الأسبوع من الإثنين — مطابق لـ TRUNC(DAT,'IW'))
        $weeklyMap = [];
        foreach ($dailyMap as $day => $v) {
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $day);
            if ($dt === false) {
                continue;
            }
            $weekStart = $dt->modify('monday this week')->format('Y-m-d');
            if (! isset($weeklyMap[$weekStart])) {
                $weeklyMap[$weekStart] = ['count' => 0, 'amount' => 0.0];
            }
            $weeklyMap[$weekStart]['count'] += $v['count'];
            $weeklyMap[$weekStart]['amount'] += $v['amount'];
        }
        $weekly = [];
        if ($fromDt !== null && $toDt !== null && $fromDt <= $toDt) {
            $startWeek = $fromDt->modify('monday this week');
            $endWeek = $toDt->modify('monday this week');
            $steps = 0;
            for ($w = $startWeek; $w <= $endWeek && $steps < 104; $w = $w->modify('+7 days'), $steps++) {
                $key = $w->format('Y-m-d');
                $wEnd = $w->modify('+6 days');
                $label = $w->format('m/d').' - '.$wEnd->format('m/d');
                $v = $weeklyMap[$key] ?? ['count' => 0, 'amount' => 0.0];
                $weekly[] = ['period' => $label, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        } else {
            ksort($weeklyMap);
            foreach ($weeklyMap as $key => $v) {
                $w = \DateTimeImmutable::createFromFormat('Y-m-d', $key);
                $label = $w !== false ? $w->format('m/d').' - '.$w->modify('+6 days')->format('m/d') : $key;
                $weekly[] = ['period' => $label, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        }

        // 3) الشهري
        $monthlyMap = [];
        foreach ($dailyMap as $day => $v) {
            $mKey = substr($day, 0, 7);
            if (! isset($monthlyMap[$mKey])) {
                $monthlyMap[$mKey] = ['count' => 0, 'amount' => 0.0];
            }
            $monthlyMap[$mKey]['count'] += $v['count'];
            $monthlyMap[$mKey]['amount'] += $v['amount'];
        }
        $monthly = [];
        if ($fromDt !== null && $toDt !== null && $fromDt <= $toDt) {
            $cur = $fromDt->modify('first day of this month');
            $end = $toDt->modify('first day of this month');
            $steps = 0;
            for (; $cur <= $end && $steps < 60; $cur = $cur->modify('+1 month'), $steps++) {
                $key = $cur->format('Y-m');
                $v = $monthlyMap[$key] ?? ['count' => 0, 'amount' => 0.0];
                $monthly[] = ['period' => $key, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        } else {
            ksort($monthlyMap);
            foreach ($monthlyMap as $key => $v) {
                $monthly[] = ['period' => $key, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        }

        // 4) السنوي
        $yearlyMap = [];
        foreach ($dailyMap as $day => $v) {
            $yKey = substr($day, 0, 4);
            if (! isset($yearlyMap[$yKey])) {
                $yearlyMap[$yKey] = ['count' => 0, 'amount' => 0.0];
            }
            $yearlyMap[$yKey]['count'] += $v['count'];
            $yearlyMap[$yKey]['amount'] += $v['amount'];
        }
        $yearly = [];
        if ($fromDt !== null && $toDt !== null && $fromDt <= $toDt) {
            $yStart = (int) $fromDt->format('Y');
            $yEnd = (int) $toDt->format('Y');
            for ($y = $yStart; $y <= $yEnd && ($y - $yStart) < 20; $y++) {
                $key = (string) $y;
                $v = $yearlyMap[$key] ?? ['count' => 0, 'amount' => 0.0];
                $yearly[] = ['period' => $key, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        } else {
            ksort($yearlyMap);
            foreach ($yearlyMap as $key => $v) {
                $yearly[] = ['period' => $key, 'count' => $v['count'], 'amount' => $v['amount']];
            }
        }

        return [
            'daily' => $daily,
            'weekly' => $weekly,
            'monthly' => $monthly,
            'yearly' => $yearly,
        ];
    }

    private function resolvePeriodType(string $raw): string
    {
        return in_array($raw, ['daily', 'weekly', 'monthly', 'yearly'], true) ? $raw : 'monthly';
    }

    /**
     * @return list<int>
     */
    private function parseIntList(Request $request, string $pluralKey, ?string $singularKey = null): array
    {
        $raw = $request->input($pluralKey);
        if ($raw === null && $singularKey !== null) {
            $raw = $request->input($singularKey);
        }
        if ($raw === null || $raw === '') {
            return [];
        }
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $out = [];
        foreach ($items as $item) {
            if ($item === null || $item === '' || ! is_numeric($item)) {
                continue;
            }
            $out[] = (int) $item;
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  list<string>  $whitelist
     * @return list<string>
     */
    private function parseStringList(Request $request, string $pluralKey, ?string $singularKey, array $whitelist): array
    {
        $raw = $request->input($pluralKey);
        if ($raw === null && $singularKey !== null) {
            $raw = $request->input($singularKey);
        }
        if ($raw === null || $raw === '') {
            return [];
        }
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $out = [];
        foreach ($items as $item) {
            $val = trim((string) $item);
            if ($val !== '' && in_array($val, $whitelist, true)) {
                $out[] = $val;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<int>  $mainGroups
     * @param  list<int>  $subGroups
     * @param  list<int>  $categories
     */
    private function buildBillWhere(
        Request $request,
        array &$bindings,
        string $alias,
        array $mainGroups,
        array $subGroups,
        array $categories,
    ): string {
        $sql = $this->buildCommonHeaderWhere($request, $bindings, $alias, 'DAT', false);

        if ($mainGroups !== [] || $subGroups !== [] || $categories !== []) {
            $itemCond = $this->buildSanfConditions($bindings, 's', $mainGroups, $subGroups, $categories);
            $sql .= ' AND EXISTS (SELECT 1 FROM '.self::TABLE_DETAILS.' d JOIN '.self::TABLE_SANFS." s ON s.SANF_NO = d.SANF_NO WHERE d.BILL_NO = {$alias}.BILL_NO AND d.YEAR = {$alias}.YEAR{$itemCond})";
        }

        return $sql;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<int>  $mainGroups
     * @param  list<int>  $subGroups
     * @param  list<int>  $categories
     */
    private function buildLineWhere(
        Request $request,
        array &$bindings,
        string $billAlias,
        string $sanfAlias,
        array $mainGroups,
        array $subGroups,
        array $categories,
    ): string {
        $sql = $this->buildCommonHeaderWhere($request, $bindings, $billAlias, 'DAT', false);
        $sql .= $this->buildSanfConditions($bindings, $sanfAlias, $mainGroups, $subGroups, $categories);

        return $sql;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<int>  $mainGroups
     * @param  list<int>  $subGroups
     * @param  list<int>  $categories
     */
    private function buildReturnWhere(
        Request $request,
        array &$bindings,
        string $alias,
        array $mainGroups,
        array $subGroups,
        array $categories,
    ): string {
        $sql = $this->buildCommonHeaderWhere($request, $bindings, $alias, 'RET_DATE', true);

        if ($mainGroups !== [] || $subGroups !== [] || $categories !== []) {
            $itemCond = $this->buildSanfConditions($bindings, 's', $mainGroups, $subGroups, $categories);
            $sql .= ' AND EXISTS (SELECT 1 FROM '.self::TABLE_RETURN_DETAILS.' d JOIN '.self::TABLE_SANFS." s ON s.SANF_NO = d.SANF_NO WHERE d.RETURN_NO = {$alias}.RETURN_NO AND d.YEAR = {$alias}.YEAR{$itemCond})";
        }

        return $sql;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<int>  $mainGroups
     * @param  list<int>  $subGroups
     * @param  list<int>  $categories
     */
    private function buildReturnLineWhere(
        Request $request,
        array &$bindings,
        string $retAlias,
        string $sanfAlias,
        array $mainGroups,
        array $subGroups,
        array $categories,
    ): string {
        $sql = $this->buildCommonHeaderWhere($request, $bindings, $retAlias, 'RET_DATE', true);
        $sql .= $this->buildSanfConditions($bindings, $sanfAlias, $mainGroups, $subGroups, $categories);

        return $sql;
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function buildCommonHeaderWhere(
        Request $request,
        array &$bindings,
        string $alias,
        string $dateCol,
        bool $forReturns,
    ): string {
        $sql = '';

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($request->input('from_date') ?? '')) === 1) {
            $sql .= " AND {$alias}.{$dateCol} >= TO_DATE(?, 'YYYY-MM-DD')";
            $bindings[] = (string) $request->input('from_date');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($request->input('to_date') ?? '')) === 1) {
            $sql .= " AND {$alias}.{$dateCol} < TO_DATE(?, 'YYYY-MM-DD') + 1";
            $bindings[] = (string) $request->input('to_date');
        }

        $billTypes = $this->parseIntList($request, 'bill_types', 'bill_type');
        if ($billTypes !== []) {
            $placeholders = implode(',', array_fill(0, count($billTypes), '?'));
            $sql .= " AND {$alias}.BILL_TYPE IN ({$placeholders})";
            array_push($bindings, ...$billTypes);
        }

        if (($year = $request->input('year')) !== null && $year !== '' && is_numeric($year)) {
            $sql .= " AND {$alias}.YEAR = ?";
            $bindings[] = (int) $year;
        }
        if (($branch = $request->input('branch')) !== null && $branch !== '' && is_numeric($branch)) {
            $sql .= " AND {$alias}.BRANCH_NO = ?";
            $bindings[] = (int) $branch;
        }
        if (! $forReturns && ($method = trim((string) ($request->input('payment_method') ?? ''))) !== '') {
            $sql .= " AND {$alias}.PAYMENT_METHOD LIKE ?";
            $bindings[] = '%'.ArabicEncoding::toOracleSearchChars($method).'%';
        }
        if (($min = $request->input('min_amount')) !== null && $min !== '' && is_numeric($min)) {
            $sql .= " AND {$alias}.NET >= ?";
            $bindings[] = (float) $min;
        }
        if (($max = $request->input('max_amount')) !== null && $max !== '' && is_numeric($max)) {
            $sql .= " AND {$alias}.NET <= ?";
            $bindings[] = (float) $max;
        }

        if (! $forReturns) {
            $statuses = $this->parseStringList($request, 'payment_statuses', 'payment_status', ['paid', 'partial', 'unpaid']);
            if ($statuses !== []) {
                $parts = [];
                foreach ($statuses as $st) {
                    $parts[] = match ($st) {
                        'paid' => "(NVL({$alias}.NET,0) <= 0 OR NVL({$alias}.AMOUNT_PAID,0) >= NVL({$alias}.NET,0))",
                        'partial' => "(NVL({$alias}.AMOUNT_PAID,0) > 0 AND NVL({$alias}.AMOUNT_PAID,0) < NVL({$alias}.NET,0))",
                        'unpaid' => "(NVL({$alias}.AMOUNT_PAID,0) <= 0 AND NVL({$alias}.NET,0) > 0)",
                        default => null,
                    };
                }
                $parts = array_values(array_filter($parts));
                if ($parts !== []) {
                    $sql .= ' AND ('.implode(' OR ', $parts).')';
                }
            }
        }

        return $sql;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<int>  $mainGroups
     * @param  list<int>  $subGroups
     * @param  list<int>  $categories
     */
    private function buildSanfConditions(
        array &$bindings,
        string $sanfAlias,
        array $mainGroups,
        array $subGroups,
        array $categories,
    ): string {
        $sql = '';
        if ($mainGroups !== []) {
            $ph = implode(',', array_fill(0, count($mainGroups), '?'));
            $sql .= " AND NVL({$sanfAlias}.GROUPNO, 0) IN ({$ph})";
            array_push($bindings, ...$mainGroups);
        }
        if ($subGroups !== []) {
            $ph = implode(',', array_fill(0, count($subGroups), '?'));
            $sql .= " AND NVL({$sanfAlias}.TYPE_NO, 0) IN ({$ph})";
            array_push($bindings, ...$subGroups);
        }
        if ($categories !== []) {
            $ph = implode(',', array_fill(0, count($categories), '?'));
            $sql .= " AND NVL({$sanfAlias}.CAT_NO, 0) IN ({$ph})";
            array_push($bindings, ...$categories);
        }

        return $sql;
    }
}
