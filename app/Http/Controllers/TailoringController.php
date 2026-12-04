<?php

namespace App\Http\Controllers;

use App\Support\ActivityLogger;
use App\Support\ArabicEncoding;
use App\Support\CuttingViewReader;
use App\Support\PermissionResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * متحكم قسم التفصيل — قراءة فقط من واجهة ACCOUNTS.CUTTING_SALES_BILL_VIEW
 * Tailoring controller — read-only over ACCOUNTS.CUTTING_SALES_BILL_VIEW.
 *
 * مصدر البيانات المتفق عليه هو الواجهة حصراً للقائمة والموديلات والمقاسات والأقمشة والحالة الحالية.
 * The agreed data source is the view alone for the list, models, measurements, fabrics and the
 * current stage.
 *
 * ثلاثة استثناءات موثّقة، وكلها قراءة لجداول لا تحملها الواجهة:
 * Three documented exceptions, all reads of tables the view does not carry:
 *  1. SALES_BILL — صف واحد بهوية الفاتورة لخانات الدفع والطلب والتسليم.
 *     One SALES_BILL row by the bill's identity, for payment/order/delivery fields.
 *  2. CUTING_TRANSD + ORDSTATE — سجل الحركة، لأن الواجهة تحمل الحالة الحالية فقط.
 *     The movement log, because the view only carries the current stage.
 *  3. SALES_DETAILES_SHAPES + STYLE — نصوص المواصفات واسم الشكل، وهي أعمدة غير موجودة في الواجهة
 *     إطلاقاً (الواجهة تمرّر المقاسات L1..L12 ونوع الموديل فقط). بلا هذه القراءة يسقط مطلب
 *     «المواصفات الخاصة بالموديل» من الشاشة.
 *     Spec texts and the shape name, columns the view does not expose at all (it passes the
 *     L1..L12 measurements and the type name only). Without this read the "model
 *     specifications" requirement cannot be shown.
 *
 * قاعدة التقييد: مفتاح الفاتورة مركّب (BILL_NO, YEAR). كل مسار هنا يحمل الرقمين معاً، لأن
 * BILL_NO وحده غير فريد (87,345 صفاً مقابل 28,975 رقماً مميزاً) و`InvoiceController::show()`
 * يعيد أول صف مطابق — وهذا خطأ لا يجوز تكراره.
 * Key rule: the bill identity is the composite (BILL_NO, YEAR). Every route carries both numbers,
 * because BILL_NO alone is not unique and taking the first match would return another year's bill.
 */
class TailoringController extends Controller
{
    private const VIEW_CUTTING_BILL = CuttingViewReader::VIEW_BILL;

    private const TABLE_SALES_BILL = 'ACCOUNTS.SALES_BILL';

    private const TABLE_SHAPES = 'ACCOUNTS.SALES_DETAILES_SHAPES';

    private const TABLE_STYLE = 'ACCOUNTS.STYLE';

    private const TABLE_TYPES = 'ACCOUNTS.TYPES';

    private const TABLE_ORDSTATE = 'ACCOUNTS.ORDSTATE';

    private const TABLE_TRANSD = 'ACCOUNTS.CUTING_TRANSD';

    private const TABLE_DEPTS = 'ACCOUNTS.DEPTS';

    /** جدول القطع الذي يحمل عرض القماش (58/45/38) خارج الواجهة */
    private const TABLE_MULTI_CLOTHS = 'ACCOUNTS.MULTI_CLOTHS';

    /** أسماء محتملة لعرض القماش — يُختار أول اسم موجود فعلاً في القاموس */
    private const CLOTH_WIDTH_CANDIDATES = ['CLOTH_WIDTH', 'WIDTH', 'CLOTH_W', 'W', 'CLOTH_SIZE'];

    private const TABLE_LABELS = 'ACCOUNTS.GENERAL_LABELS_CODING';

    private const DEFAULT_LIMIT = 50;

    private const MAX_LIMIT = 200;

    /** أقصى عدد قطع يُقبل في طلب سجل الحركة — سقف صريح كي لا تُبنى قائمة ربط ضخمة
     *  Upper bound on pieces per movement request, so no huge bind list is ever built. */
    private const MAX_MOVEMENT_SEQ_NOS = 200;

    /**
     * قاموس الفرز المسموح: مفتاح الطلب ⇒ تعبير التجميع على الواجهة.
     * The allowed sort dictionary: request key ⇒ aggregate expression over the view.
     *
     * قائمة بيضاء مغلقة — لا يصل أي نص من المستخدم إلى SQL، والمفتاح الغريب يعود
     * إلى الافتراضي (التاريخ). الترتيب بالاسم المستعار SRT لا بالتعبير حفاظاً على
     * قطع الصفوف (stopkey) المقيس على القاعدة الحيّة.
     * A closed whitelist — no user text ever reaches SQL, and an unknown key falls back to
     * the default (date). Ordering uses the SRT alias, not the expression, preserving the
     * stopkey row-cutting measured on the live database.
     */
    private const LIST_SORTS = [
        'date' => 'MAX(v.DAT)',
        'bill_no' => 'v.BILL_NO',
        'manual_no' => 'MAX(v.MANUAL_BILL_NO)',
        'year' => 'v.YEAR',
        'customer' => 'MAX(v.CUST_NAME)',
        'total' => 'MAX(v.TOTAL)',
        'net' => 'MAX(v.NET)',
        'models' => 'COUNT(DISTINCT v.SEQ_NO)',
        'pieces' => 'COUNT(*)',
        'stage' => 'MAX(v.ORDSDID)',
    ];

    /**
     * قائمة الفواتير: بحث وفلاتر (تاريخ، نوع، تسليم، مرحلة، دفع، استعجال، فرع، سنة)
     * وفرز تصاعدي/تنازلي بأي حقل مدعوم، مع التصفح.
     * Invoice list: search plus filters (date, kind, delivery, stage, payment, urgency,
     * branch, year) and ascending/descending sort on any supported field, with paging.
     *
     * كل التجميع يقع على الواجهة نفسها؛ فلاتر الدفع والاستعجال والفرع تمرّ عبر EXISTS
     * على صف SALES_BILL الوحيد (قراءة تكميلية موثّقة) بلا مضاعفة صفوف.
     * All aggregation happens on the view itself; the payment/urgency/branch filters pass
     * through EXISTS over the single SALES_BILL row (a documented supplementary read)
     * without multiplying rows.
     */
    public function index(Request $request): JsonResponse
    {
        // الأرقام العربية المشرقية تُطبَّع إلى لاتينية أولاً — الهاتف والأرقام تُخزَّن لاتينياً
        // والكيبورد العربي يكتبها مشرقية، وبلا تطبيع يفشل البحث كلياً.
        // Arabic-Indic digits normalize to Latin first — phones and numbers are stored Latin
        // while an Arabic keyboard types Eastern ones; without this search never matches.
        $search = strtr(trim((string) ($request->input('search') ?? '')), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $limit = (int) ($request->input('limit') ?? self::DEFAULT_LIMIT);
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $page = max((int) ($request->input('page') ?? 1), 1);
        $offset = ($page - 1) * $limit;

        try {
            $canPayments = $this->canSeePayments($request);
            $filters = $this->listFilters($request, $search, $canPayments);
            $where = $filters['where'];
            $having = $filters['having'];
            $bindings = $filters['bindings'];
            $sort = $this->listSort($request);

            // ثلاثة استعلامات بدل استعلام واحد، لأن كل واحد منها قيس على القاعدة الحيّة:
            //  · العدّ على مفتاحين فقط (0.8s) بدل تجميع 14 عموداً لكل الفواتير (4.8s).
            //  · مفاتيح الصفحة وترتيبها (1s) — الترتيب بالاسم المستعار D لا بالتعبير، وإلا فشل
            //    قطع الصفوف (stopkey) وسقط الأداء إلى 6s.
            //  · تجميع صفحة واحدة فقط بقائمة زوج (رقم، سنة) مربوطة (1s) بدل مسح كامل (4.9s).
            // Three queries rather than one, each measured on the live database: the count over
            // the key only, the page keys ordered by the alias (stopkey needs the alias), and the
            // aggregates for one page of composite keys.
            $from = ' FROM '.self::VIEW_CUTTING_BILL.' v'
                .($where === '' ? '' : ' WHERE '.$where)
                .' GROUP BY v.BILL_NO, v.YEAR'
                .($having === '' ? '' : ' HAVING '.$having);

            $totalRow = DB::connection('oracle')->selectOne(
                'SELECT COUNT(*) AS AGGREGATE FROM (SELECT v.BILL_NO, v.YEAR'.$from.') t',
                $bindings
            );

            $total = (int) ($this->value((array) $totalRow, 'AGGREGATE') ?? 0);

            // Oracle 11g بلا OFFSET/FETCH: التصفح بـ ROWNUM داخل غلافين.
            // Oracle 11g has no OFFSET/FETCH: paging is done with ROWNUM in two wrappers.
            // عمود الفرز SRT يُحسب هنا وحده؛ الاتجاه من القائمة البيضاء لا من نص المستخدم.
            // The sort column SRT is computed here alone; the direction comes from the
            // whitelist, never from user text.
            $keyRows = DB::connection('oracle')->select(
                'SELECT * FROM (
                    SELECT p.BILL_NO, p.YEAR, ROWNUM AS RN FROM (
                        SELECT v.BILL_NO, v.YEAR, '.$sort['expr'].' AS SRT'.$from.'
                        ORDER BY SRT '.$sort['dir'].', v.BILL_NO DESC, v.YEAR DESC
                    ) p WHERE ROWNUM <= :row_max
                 ) WHERE RN > :row_min',
                array_merge($bindings, [
                    'row_max' => $offset + $limit,
                    'row_min' => $offset,
                ])
            );

            $items = $this->pageSummaries($keyRows, $canPayments);

            return response()->json([
                'success' => true,
                'message' => 'تم جلب فواتير التفصيل بنجاح / Cutting bills retrieved',
                'data' => $items,
                'meta' => [
                    'total' => $total,
                    'page' => $page,
                    'limit' => $limit,
                    'pages' => (int) ceil($total / $limit),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب فواتير التفصيل / Failed to retrieve cutting bills', $e);
        }
    }

    /**
     * خيارات الفلترة (facets): القيم المميزة للأنواع والسنوات والفروع.
     * Filter options (facets): the distinct bill kinds, years and branches.
     *
     * مسار منفصل عن البيانات كما في سجل النشاط: القوائم المنسدلة تُملأ من الخادم
     * لا من تخمين العميل، والأنواع تبقى أكواداً لأن لا قاموس أسماء لها في القاعدة.
     * A separate endpoint from the data, as with the activity trail: dropdowns are filled
     * from the server rather than client guesses, and kinds stay codes because the
     * database holds no name dictionary for them.
     */
    public function filterOptions(): JsonResponse
    {
        try {
            $kindRows = DB::connection('oracle')->select(
                'SELECT DISTINCT BILLS_KINDS FROM '.self::VIEW_CUTTING_BILL.'
                  WHERE BILLS_KINDS IS NOT NULL ORDER BY BILLS_KINDS'
            );

            $yearRows = DB::connection('oracle')->select(
                'SELECT DISTINCT YEAR FROM '.self::VIEW_CUTTING_BILL.' ORDER BY YEAR DESC'
            );

            $branchRows = DB::connection('oracle')->select(
                'SELECT DISTINCT BRANCH_NO FROM '.self::TABLE_SALES_BILL.'
                  WHERE BRANCH_NO IS NOT NULL ORDER BY BRANCH_NO'
            );

            $ints = static fn (array $rows, string $key): array => array_values(array_filter(
                array_map(static fn ($row): ?int => (($v = CuttingViewReader::num((array) $row, $key)) === null) ? null : (int) $v, $rows),
                static fn (?int $n): bool => $n !== null
            ));

            return response()->json([
                'success' => true,
                'message' => 'تم جلب خيارات الفلترة بنجاح / Filter options retrieved',
                'data' => [
                    'bill_kinds' => $ints($kindRows, 'BILLS_KINDS'),
                    'years' => $ints($yearRows, 'YEAR'),
                    'branches' => $ints($branchRows, 'BRANCH_NO'),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب خيارات الفلترة / Failed to retrieve filter options', $e);
        }
    }

    /**
     * تجميع صفحة واحدة من المفاتيح المرتّبة، مع الحفاظ على ترتيب الصفحة
     * Aggregate one page of ordered keys, preserving the page order.
     *
     * @param  array<int, mixed>  $keyRows
     * @return array<int, array<string, mixed>>
     */
    private function pageSummaries(array $keyRows, bool $withPayments): array
    {
        $keys = CuttingViewReader::billKeys($keyRows);

        if ($keys === []) {
            return [];
        }

        $pairs = [];
        $bindings = [];

        foreach ($keys as $index => $key) {
            $pairs[] = '(:b'.$index.', :y'.$index.')';
            $bindings['b'.$index] = (int) $key['bill_no'];
            $bindings['y'.$index] = (int) $key['year'];
        }

        $rows = DB::connection('oracle')->select(
            'SELECT v.BILL_NO,
                    v.YEAR,
                    TO_CHAR(MAX(v.DAT), \'YYYY-MM-DD\') AS DAT_ISO,
                    TO_CHAR(MAX(v.DAT), \'DD/MM/YYYY\') AS DAT_TXT,
                    MAX(v.MANUAL_BILL_NO) AS MANUAL_BILL_NO,
                    MAX(v.CUST_NO) AS CUST_NO,
                    MAX(v.CUST_NAME) AS CUST_NAME,
                    MAX(v.TEL_NO1) AS TEL_NO1,
                    COUNT(DISTINCT v.SEQ_NO) AS MODELS_COUNT,
                    COUNT(*) AS PIECES_COUNT,
                    MAX(v.TOTAL) AS TOTAL,
                    MAX(v.DISCOUNT) AS DISCOUNT,
                    MAX(v.NET) AS NET,
                    MAX(v.HANDING_DONE) AS HANDING_DONE,
                    MAX(v.ORDSDID) AS ORDSDID,
                    MAX(v.BILLS_KINDS) AS BILLS_KINDS
               FROM '.self::VIEW_CUTTING_BILL.' v
              WHERE (v.BILL_NO, v.YEAR) IN ('.implode(', ', $pairs).')
              GROUP BY v.BILL_NO, v.YEAR',
            $bindings
        );

        // الاستعلام لا يضمن ترتيب الصفوف، فالترتيب يُعاد من قائمة المفاتيح نفسها.
        // The batch query carries no order, so the page order is restored from the key list.
        $byKey = [];

        foreach ($rows as $row) {
            $summary = $this->billSummary((array) $row);
            $byKey[$summary['bill_no'].'/'.$summary['year']] = $summary;
        }

        $ordered = [];

        foreach ($keys as $key) {
            $lookup = $key['bill_no'].'/'.$key['year'];

            if (isset($byKey[$lookup])) {
                $ordered[] = $byKey[$lookup];
            }
        }

        return $this->enrichWithSalesBill($ordered, $withPayments);
    }

    /**
     * إثراء صفوف الصفحة من صف SALES_BILL الوحيد لكل فاتورة: الاستعجال والفرع،
     * وخانات الدفع (المدفوع/المتبقي/حالة الدفع) فقط لمن يملك `tailoring.payments_view`.
     * Enrich the page rows from each bill's single SALES_BILL row: urgency and branch,
     * plus the money fields (paid/remaining/payment status) only for holders of
     * `tailoring.payments_view`.
     *
     * قراءة دفعة واحدة بمفاتيح الصفحة (20 صفاً) لا ربطاً في استعلام التجميع، فيبقى
     * مسار القائمة السريع كما قيس على القاعدة الحيّة.
     * One batch read over the page keys (20 rows), not a join inside the aggregation
     * query, so the measured fast list path stays untouched.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function enrichWithSalesBill(array $items, bool $withPayments): array
    {
        if ($items === []) {
            return $items;
        }

        $pairs = [];
        $bindings = [];

        foreach ($items as $index => $item) {
            $pairs[] = '(:b'.$index.', :y'.$index.')';
            $bindings['b'.$index] = (int) $item['bill_no'];
            $bindings['y'.$index] = (int) $item['year'];
        }

        $rows = DB::connection('oracle')->select(
            'SELECT s.BILL_NO, s.YEAR, s.URGENT, s.BRANCH_NO, s.BILLS_KINDS,
                    s.TOTAL, s.AMOUNT_PAID
               FROM '.self::TABLE_SALES_BILL.' s
              WHERE (s.BILL_NO, s.YEAR) IN ('.implode(', ', $pairs).')',
            $bindings
        );

        $byKey = [];

        foreach ($rows as $row) {
            $record = (array) $row;
            $key = ((int) $this->num($record, 'BILL_NO')).'/'.((int) $this->num($record, 'YEAR'));
            $byKey[$key] = $record;
        }

        foreach ($items as &$item) {
            $record = $byKey[$item['bill_no'].'/'.$item['year']] ?? [];

            $item['urgent'] = (int) ($this->num($record, 'URGENT') ?? 0);
            $item['branch_no'] = $this->num($record, 'BRANCH_NO');
            // النوع من الواجهة أولاً، وصف SALES_BILL احتياط عند غيابه.
            // The kind comes from the view first, with the SALES_BILL row as fallback.
            $item['bill_kind'] ??= $this->num($record, 'BILLS_KINDS');

            if ($withPayments) {
                // قرار صاحب المؤسسة: المدفوع = AMOUNT_PAID وحده، والمتبقي = الإجمالي − المدفوع.
                // The owner's call: paid = AMOUNT_PAID alone, remaining = total − paid.
                $total = $this->num($record, 'TOTAL') ?? $item['total'];
                $paid = $this->num($record, 'AMOUNT_PAID');

                $totalValue = (float) ($total ?? 0);
                $paidValue = (float) ($paid ?? 0);

                $item['paid'] = $paid !== null ? $paidValue : 0.0;
                $item['remaining'] = ($total === null && $paid === null) ? null : $totalValue - $paidValue;
                $item['payment_status'] = $this->paymentStatusOf($totalValue, $paidValue);
            }
        }
        unset($item);

        return $items;
    }

    /**
     * حالة الدفع من الإجمالي والمدفوع — مطابقة تماماً لشروط فلتر EXISTS.
     * The payment status from total and paid — exactly mirroring the EXISTS filter terms.
     */
    private function paymentStatusOf(float $total, float $paid): string
    {
        if ($paid <= 0) {
            return 'unpaid';
        }

        return $paid >= $total ? 'paid' : 'partial';
    }

    /**
     * مفتاح الفرز واتجاهه من القائمة البيضاء — أي قيمة غريبة تعود إلى الافتراضي.
     * The sort key and direction from the whitelist — any odd value falls back to default.
     *
     * @return array{expr: string, dir: string}
     */
    private function listSort(Request $request): array
    {
        $key = (string) ($request->input('sort') ?? 'date');

        if (! isset(self::LIST_SORTS[$key])) {
            $key = 'date';
        }

        $dir = strtolower((string) ($request->input('dir') ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

        return ['expr' => self::LIST_SORTS[$key], 'dir' => $dir];
    }

    /**
     * تفصيل فاتورة واحدة: الترويسة + الموديلات بقطعها + المقاسات + المواصفات + الدفع
     * One bill in full: header, models with their pieces, measurements, specs and payment.
     */
    public function show(Request $request, int $billNo, int $year): JsonResponse
    {
        try {
            $rows = DB::connection('oracle')->select(
                $this->detailSql(),
                ['bill_no' => $billNo, 'year' => $year]
            );

            if ($rows === []) {
                return response()->json([
                    'success' => false,
                    'message' => "فاتورة التفصيل رقم [{$billNo}] لسنة [{$year}] غير موجودة في قائمة الفواتير المُسندة "
                        .'/ Cutting bill not found among the assigned bills',
                    'not_found_in_view' => true,
                ], 404);
            }

            $records = array_map(static fn ($row): array => (array) $row, $rows);
            $models = $this->groupModels($records);
            $headerRow = $records[0];

            $orderState = $this->orderStateOf(
                $headerRow['ORDSDID'] ?? $headerRow['ordsdid'] ?? null
            );

            $header = [
                'bill_no' => $billNo,
                'year' => $year,
                'manual_bill_no' => $this->num($headerRow, 'MANUAL_BILL_NO'),
                'date' => $this->txt($headerRow, 'DAT_TXT'),
                'raw_date' => $this->txt($headerRow, 'DAT_ISO'),
                'cust_no' => $this->num($headerRow, 'CUST_NO'),
                'cust_name' => $this->txt($headerRow, 'CUST_NAME'),
                'tel_no1' => $this->txt($headerRow, 'TEL_NO1'),
                'acc_no' => $this->num($headerRow, 'ACC_NO'),
                'group_no' => $this->num($headerRow, 'GROUP_NO'),
                'giving_date' => $this->txt($headerRow, 'GIVING_DATE_TXT'),
                'handing_done' => $this->num($headerRow, 'HANDING_DONE'),
                'handing_date' => $this->txt($headerRow, 'HANDING_DATE_TXT'),
                'ordsdid' => (int) ($headerRow['ORDSDID'] ?? $headerRow['ordsdid'] ?? 0),
                'ords_name' => $orderState['name'],
                'models_count' => count($models),
                'pieces_count' => count($records),
            ];

            // قراءة تكميلية (1): صف SALES_BILL الوحيد بهوية الفاتورة لما لا تحمله الواجهة.
            // Supplementary read (1): the single SALES_BILL row for what the view lacks.
            // تاريخ الطباعة يُنسَّق هنا لا في الواجهة، فأوراكل يعيده كائن تاريخ خام.
            // The print timestamp is formatted here, not in the UI: Oracle returns a raw date.
            $billRows = DB::connection('oracle')->select(
                'SELECT s.*, TO_CHAR(s.PRINT_DATE, \'DD/MM/YYYY HH24:MI\') AS PRINT_DATE_TXT
                   FROM '.self::TABLE_SALES_BILL.' s
                  WHERE s.BILL_NO = :bill_no
                    AND s.YEAR = :year',
                ['bill_no' => $billNo, 'year' => $year]
            );

            $billRow = $billRows === [] ? [] : (array) $billRows[0];

            // بيانات الطلب من صف الفاتورة — تُدمج في الترويسة بدل حقل منفصل في الواجهة.
            // Order data from the bill row, merged into the header rather than a separate box.
            $header = array_merge($header, [
                // رقم الطلب الرئيسي من SALES_BILL نفسه، لا من اشتقاق OHDID أو من الواجهة.
                // The main order id comes from SALES_BILL itself, never derived from OHDID or the view.
                'ohid' => $this->lower($billRow, 'OHID'),
                // اسم من أخذ المقاسات محفوظ في VOUCHER_NO كما في نموذج الإنشاء والتعديل.
                // The measurement taker is stored in VOUCHER_NO, matching the create/edit form.
                'measurements_by' => $this->lower($billRow, 'VOUCHER_NO'),
                'tel_no2' => $this->lower($billRow, 'TEL_NO2'),
                'address' => $this->lower($billRow, 'ADDRESS'),
                'ref_no' => $this->lower($billRow, 'REF_NO'),
                'details' => $this->lower($billRow, 'DETAILES'),
                'urgent' => (int) ($this->lower($billRow, 'URGENT') ?? 0),
                'cur_no' => $this->lower($billRow, 'CUR_NO'),
                'cur_price' => $this->lower($billRow, 'CUR_PRICE'),
                'branch_no' => $this->lower($billRow, 'BRANCH_NO'),
                'created_by' => $this->lower($billRow, 'CREATED_BY_NAME'),
                'last_updated_by' => $this->lower($billRow, 'LAST_UPDATED_BY_NAME'),
                // نوع الفاتورة: كود رقمي في SALES_BILL بلا قاموس أسماء في القاعدة، فيُعرض كما هو
                // Bill kind: a numeric SALES_BILL code with no name dictionary in the database,
                // so it is shown exactly as stored rather than invented.
                'bill_kind' => $this->lower($billRow, 'BILLS_KINDS')
                    ?? $this->num($headerRow, 'BILLS_KINDS'),
                // ملاحظة المستعجل: نص GIVING_IN، ولا يُعرض إلا على الفاتورة المستعجلة
                // The urgent note: the GIVING_IN text, shown only on an urgent bill.
                'urgent_note' => $this->lower($billRow, 'GIVING_IN'),
                // بيانات الطبع: متى ومن طبع الفاتورة — تظهر فقط إن طُبعت فعلاً
                // Print data: when and who printed the bill — present only if it really was.
                'printed_at' => $this->lower($billRow, 'PRINT_DATE_TXT'),
                'printed_by' => $this->lower($billRow, 'PRINT_USER'),
            ]);

            // الحجب على الخادم لا في الواجهة: بلا `tailoring.payments_view` لا تصل المبالغ أصلاً.
            // The block is server-side: without `tailoring.payments_view` no amount ever arrives.
            $payment = $this->canSeePayments($request) ? $this->paymentPayload($billRow, $headerRow) : null;

            $this->logActivity($request, 'tailoring.bill_viewed', $billNo, $year, 'عرض فاتورة تفصيل');

            return response()->json([
                'success' => true,
                'message' => 'تم جلب فاتورة التفصيل بنجاح / Cutting bill retrieved',
                'data' => [
                    'header' => $header,
                    'payment' => $payment,
                    'models' => $models,
                    'measure_labels' => $this->measureLabels(),
                    'pieces_count_by_model' => array_sum(array_map(
                        static fn (array $m): int => count($m['pieces']),
                        $models
                    )),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب فاتورة التفصيل / Failed to retrieve cutting bill', $e);
        }
    }

    /**
     * سجل حركة الأقمشة المختارة فقط — القراءة التكميلية (2)
     * Movement log for the selected fabrics only — supplementary read (2).
     *
     * `ohd_ids` هي أرقام طلبات الأقمشة (OHDID) التي يحملها العميل فعلاً من صفوف الواجهة،
     * فسجل الحركة يخصّ القماش لا الموديل.
     * `ohd_ids` are the fabric order ids (OHDID) the client already holds from the view rows,
     * so the log belongs to the fabric rather than the model.
     */
    public function movements(Request $request, int $billNo, int $year): JsonResponse
    {
        // السجل يخصّ القماش (OHDID) لا الموديل (SEQ_NO): كل قماش له طلبه وحركته.
        // The log belongs to the fabric (OHDID), not the model (SEQ_NO): each fabric has its
        // own order id and its own movement history.
        $raw = trim((string) ($request->input('ohd_ids') ?? ''));

        // الأرقام فقط: أي محرف آخر يُسقَط قبل بناء قائمة الربط.
        // Digits only: anything else is dropped before the bind list is built.
        $ohdIds = array_values(array_unique(array_filter(
            array_map('intval', preg_split('/[,\s]+/', $raw) ?: []),
            static fn (int $n): bool => $n > 0
        )));

        if ($ohdIds === []) {
            return response()->json([
                'success' => false,
                'message' => 'معامل ohd_ids مطلوب ويحمل أرقام طلبات الأقمشة / ohd_ids is required and must hold fabric order ids',
            ], 422);
        }

        $ohdIds = array_slice($ohdIds, 0, self::MAX_MOVEMENT_SEQ_NOS);

        try {
            $placeholders = [];
            $bindings = ['bill_no' => $billNo, 'year' => $year];

            foreach ($ohdIds as $index => $ohdId) {
                $key = 'ohd'.$index;
                $placeholders[] = ':'.$key;
                $bindings[$key] = $ohdId;
            }

            // جدول CUTING_TRANSD يخزّن كل حركة مرتين بأصفاد متطابقة (18 صفاً ↔ 9 معرّفات فريدة)،
            // فالتكرار في البيانات لا في الربط (ORDSID و DEPTID فريدان). DISTINCT يُسقط
            // الصفوف المكرّرة المتطابقة لأن TR_INV_D_ID ضمن الأعمدة المختارة.
            // CUTING_TRANSD stores every movement twice with identical values (18 rows ↔ 9 distinct
            // ids); the duplication is in the data, not the join (ORDSID/DEPTID are unique). DISTINCT
            // drops the identical repeats because TR_INV_D_ID is in the projection.
            $sql = 'SELECT DISTINCT ct.TR_INV_D_ID,
                           TO_CHAR(ct.DDATE, \'DD/MM/YYYY\') AS DDATE_TXT,
                           TO_CHAR(ct.DDATE, \'YYYY-MM-DD\') AS DDATE_ISO,
                           os.ORDSNAME,
                           ct.ORDSID,
                           dp.DEPTNAME,
                           ct.DETAILE,
                           ct.QTY,
                           ct.PQTY,
                           ct.SQTY,
                           ct.SEQ_NO,
                           ct.OHDID,
                           ct.POST,
                           ct.CREATED_BY_NAME,
                           ct.UPDATED_BY_NAME
                      FROM '.self::TABLE_TRANSD.' ct
                      JOIN '.self::TABLE_ORDSTATE.' os ON os.ORDSID = ct.ORDSID
                      LEFT JOIN '.self::TABLE_DEPTS.' dp ON dp.DEPTID = ct.DEPTID
                     WHERE ct.BILL_NO = :bill_no
                       AND ct.YEAR = :year
                       AND NVL(ct.CANCEL, 0) <> 1
                       AND ct.OHDID IN ('.implode(', ', $placeholders).')
                     ORDER BY DDATE_ISO, ct.TR_INV_D_ID';

            $rows = DB::connection('oracle')->select($sql, $bindings);

            $movements = array_map(fn ($row): array => $this->movementRow((array) $row), $rows);

            return response()->json([
                'success' => true,
                'message' => 'تم جلب سجل الحركة بنجاح / Movements retrieved',
                'data' => $movements,
                'meta' => [
                    'total' => count($movements),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب سجل حركة الفاتورة / Failed to retrieve movements', $e);
        }
    }

    /**
     * المرجعيات المشتركة بين شاشة الاستعراض ونموذج الإضافة: تسميات المقاسات وأنواع الموديلات
     * وأشكالها وحالات السير.
     * Reference data shared by the view screen and the add form: measurement labels, model types,
     * shapes and workflow stages.
     */
    public function reference(): JsonResponse
    {
        try {
            $types = DB::connection('oracle')
                ->table(self::TABLE_TYPES)
                ->select(['TYPE_NO', 'TYPE_NAME', 'GROUP_NO', 'ACTIVE'])
                ->orderBy('TYPE_NO')
                ->get()
                ->map(static fn ($row): array => (array) $row)
                ->all();

            $styles = DB::connection('oracle')
                ->table(self::TABLE_STYLE)
                ->select(['SHAPE_STYLE_NO', 'STYLE_NAME', 'TYPE_NO'])
                ->orderBy('SHAPE_STYLE_NO')
                ->get()
                ->map(static fn ($row): array => (array) $row)
                ->all();

            $stages = DB::connection('oracle')
                ->table(self::TABLE_ORDSTATE)
                ->select(['ORDSID', 'ORDSNAME', 'ORDS_NEXT', 'ACTIVE'])
                ->orderBy('ORDSID')
                ->get()
                ->map(static fn ($row): array => (array) $row)
                ->all();

            return response()->json([
                'success' => true,
                'message' => 'تم جلب المرجعيات بنجاح / Reference data retrieved',
                'data' => [
                    'measure_labels' => $this->measureLabels(),
                    'types' => ArabicEncoding::cleanData(array_map(
                        fn (array $row): array => [
                            'type_no' => $this->num($row, 'TYPE_NO'),
                            'type_name' => $this->txt($row, 'TYPE_NAME'),
                            'group_no' => $this->num($row, 'GROUP_NO'),
                            'active' => (int) ($this->num($row, 'ACTIVE') ?? 0),
                        ],
                        $types
                    )),
                    'styles' => ArabicEncoding::cleanData(array_map(
                        fn (array $row): array => [
                            'shape_style_no' => $this->num($row, 'SHAPE_STYLE_NO'),
                            'style_name' => $this->txt($row, 'STYLE_NAME'),
                            'type_no' => $this->num($row, 'TYPE_NO'),
                        ],
                        $styles
                    )),
                    'stages' => ArabicEncoding::cleanData(array_map(
                        fn (array $row): array => [
                            'ordsid' => (int) ($this->num($row, 'ORDSID') ?? 0),
                            'ordsname' => $this->txt($row, 'ORDSNAME'),
                            'next_ordsid' => $this->num($row, 'ORDS_NEXT'),
                            'active' => (int) ($this->num($row, 'ACTIVE') ?? 0),
                        ],
                        $stages
                    )),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return $this->errorResponse('خطأ في جلب مرجعيات التفصيل / Failed to retrieve reference data', $e);
        }
    }

    /**
     * تسجيل حدث طباعة أو تصدير في سجل نشاط المستخدم فقط
     * Record a print or export event in the user activity trail only.
     *
     * لا يمسّ أي جدول إرث: الحدث صف واحد في APP_USER_ACTIVITY عبر ActivityLogger.
     * Nothing in the legacy tables is touched: one APP_USER_ACTIVITY row through ActivityLogger.
     */
    public function activity(Request $request, int $billNo, int $year): JsonResponse
    {
        $action = (string) ($request->input('action') ?? '');

        $map = [
            'print' => ['tailoring.bill_printed', 'طباعة فاتورة تفصيل'],
            'export' => ['tailoring.bills_exported', 'تصدير فاتورة تفصيل'],
        ];

        if (! isset($map[$action])) {
            return response()->json([
                'success' => false,
                'message' => 'قيمة action غير مدعومة / Unsupported action value',
            ], 422);
        }

        $this->logActivity($request, $map[$action][0], $billNo, $year, $map[$action][1]);

        return response()->json([
            'success' => true,
            'message' => 'تم تسجيل الحدث / Event recorded',
        ], 200);
    }

    /**
     * شروط القائمة وقيم الربط — تُبنى شرطياً فتبقى كل القيم مربوطة
     * List filters and bind values — built conditionally so every value stays bound.
     *
     * التصفية الزمنية في `WHERE` لأنها على عمود الصف، والبحث في `HAVING` لأن المستفيد يقيم على
     * صف الموديل داخل نفس الفاتورة. البحث بالتجميع الشرطي (`MAX(CASE …)`) قيس على القاعدة
     * الحيّة: 0.8 ثانية، مقابل 300 ثانية للاستعلام المترابط المتكرر على الواجهة.
     * The date filter lives in `WHERE` (a row column); the search lives in `HAVING` because the
     * beneficiary sits on the model row of the same bill. The conditional-aggregate search was
     * measured live at 0.8s against 300s for the correlated EXISTS form.
     *
     * فلاتر الدفع والاستعجال والفرع تعيش في SALES_BILL لا في الواجهة، فتُقرأ عبر EXISTS
     * على مفتاح الفاتورة المركّب (صف واحد لكل فاتورة، بلا مضاعفة صفوف). فلتر الدفع
     * يُتجاهل بلا صلاحية `tailoring.payments_view` — الحجب على الخادم لا في العميل.
     * The payment/urgency/branch filters live in SALES_BILL, not the view, so they are read
     * through EXISTS over the composite bill key (one row per bill, no row multiplication).
     * The payment filter is ignored without `tailoring.payments_view` — the gate is
     * server-side, never the client.
     *
     * @return array{where: string, having: string, bindings: array<string, mixed>}
     */
    private function listFilters(Request $request, string $search, bool $canPayments): array
    {
        $clauses = [];
        $conditions = [];
        $aggregates = [];
        $bindings = [];

        $from = $this->parseDateToIso((string) ($request->input('from_date') ?? ''));
        $to = $this->parseDateToIso((string) ($request->input('to_date') ?? ''));

        if ($from !== null) {
            $clauses[] = 'v.DAT >= TO_DATE(:from_date, \'YYYY-MM-DD\')';
            $bindings['from_date'] = $from;
        }

        // `< اليوم التالي` بدل `<= اليوم`: عمود DAT يحمل وقتاً، فالمقارنة بالتساوي تُسقط فواتير اليوم.
        // `< the next day` instead of `<= the day`: DAT carries a time, so equality drops today.
        if ($to !== null) {
            $clauses[] = 'v.DAT < TO_DATE(:to_date, \'YYYY-MM-DD\') + 1';
            $bindings['to_date'] = $to;
        }

        // نوع الفاتورة: كود رقمي في الواجهة — يُصفّى كما هو بلا ترجمة مخترعة.
        // Bill kind: a numeric view code — filtered as stored, with no invented translation.
        $billKind = $request->input('bill_kind');

        if ($billKind !== null && $billKind !== '' && is_numeric($billKind)) {
            $clauses[] = 'v.BILLS_KINDS = :bill_kind';
            $bindings['bill_kind'] = (int) $billKind;
        }

        // حالة التسليم: مسلّمة (HANDING_DONE ≠ 0) أو قيد التنفيذ.
        // Delivery state: delivered (HANDING_DONE ≠ 0) or still in progress.
        $delivery = (string) ($request->input('delivery') ?? '');

        if ($delivery === 'delivered') {
            $clauses[] = 'NVL(v.HANDING_DONE, 0) <> 0';
        } elseif ($delivery === 'pending') {
            $clauses[] = 'NVL(v.HANDING_DONE, 0) = 0';
        }

        // مرحلة السير الحالية من قاموس ORDSTATE — الشرط على تجميع الفاتورة لا على صف القطعة،
        // لأن قطع الفاتورة الواحدة قد تكون في مراحل مختلفة، والمعروض هو MAX(ORDSDID).
        // فلتر WHERE على صف واحد كان يعيد فاتورة مرحلتها المعروضة غيرها.
        // The current workflow stage from ORDSTATE — the term sits on the bill aggregate,
        // not a piece row, because one bill's pieces can be at different stages and the
        // displayed value is MAX(ORDSDID). A row-level WHERE term returned bills whose
        // displayed stage was another one.
        $stage = $request->input('stage');

        if ($stage !== null && $stage !== '' && is_numeric($stage)) {
            $aggregates[] = 'MAX(v.ORDSDID) = :stage';
            $bindings['stage'] = (int) $stage;
        }

        // سنة الفاتورة — جزء من الهوية المركّبة.
        // The bill year — part of the composite identity.
        $year = $request->input('year');

        if ($year !== null && $year !== '' && is_numeric($year)) {
            $clauses[] = 'v.YEAR = :f_year';
            $bindings['f_year'] = (int) $year;
        }

        // حالة الدفع: مدفوعة/جزئية/غير مدفوعة — من AMOUNT_PAID مقابل TOTAL في SALES_BILL.
        // Payment state: paid/partial/unpaid — from AMOUNT_PAID against TOTAL in SALES_BILL.
        $payment = (string) ($request->input('payment') ?? '');

        if ($canPayments && in_array($payment, ['paid', 'partial', 'unpaid'], true)) {
            $term = match ($payment) {
                'paid' => 'NVL(s.AMOUNT_PAID, 0) > 0 AND NVL(s.AMOUNT_PAID, 0) >= NVL(s.TOTAL, 0)',
                'partial' => 'NVL(s.AMOUNT_PAID, 0) > 0 AND NVL(s.AMOUNT_PAID, 0) < NVL(s.TOTAL, 0)',
                default => 'NVL(s.AMOUNT_PAID, 0) <= 0',
            };
            $clauses[] = $this->salesBillExists($term);
        }

        // الاستعجال: علم URGENT في صف الفاتورة.
        // Urgency: the URGENT flag on the bill row.
        $urgent = (string) ($request->input('urgent') ?? '');

        if ($urgent === '1') {
            $clauses[] = $this->salesBillExists('NVL(s.URGENT, 0) = 1');
        } elseif ($urgent === '0') {
            $clauses[] = $this->salesBillExists('NVL(s.URGENT, 0) = 0');
        }

        // الفرع: رقم الفرع في صف الفاتورة.
        // Branch: the branch number on the bill row.
        $branch = $request->input('branch');

        if ($branch !== null && $branch !== '' && is_numeric($branch)) {
            $clauses[] = $this->salesBillExists('s.BRANCH_NO = :branch_no');
            $bindings['branch_no'] = (int) $branch;
        }

        if ($search !== '') {
            $oracleSearch = ArabicEncoding::toOracleSearchChars($search);

            // الصيغتان معاً لأن العربية مخزّنة بايتات CP1256 فالنص المكتوب UTF-8 لا يطابقها.
            // Both forms: Arabic is stored as CP1256 bytes, so typed UTF-8 does not match it.
            $bindings['search_oracle'] = '%'.($oracleSearch ?? $search).'%';
            $bindings['search_plain'] = '%'.$search.'%';

            $conditions[] = 'MAX(CASE WHEN v.CUST_NAME LIKE :search_oracle
                                        OR v.CUST_NAME LIKE :search_plain
                                        OR v.TEL_NO1 LIKE :search_plain
                                   THEN 1 ELSE 0 END) = 1';

            // المستفيد يقيم في صف الموديل لا في الترويسة، فالشرط يُقيَّم على كل قطع الفاتورة.
            // The beneficiary lives on the model row, so the test covers every piece of the bill.
            $conditions[] = 'MAX(CASE WHEN v.BENEFICIARY_NAME LIKE :search_beneficiary
                                        OR v.BENEFICIARY_NAME LIKE :search_plain
                                   THEN 1 ELSE 0 END) = 1';

            $bindings['search_beneficiary'] = '%'.($oracleSearch ?? $search).'%';

            // أرقام الفواتير: الرقم الداخلي والرقم اليدوي المطبوع على الكرت.
            // Bill numbers: the internal number, the manual number printed on the card,
            // and the order number (OHID) — the last one lives on SALES_BILL, not the view,
            // so it is reached through the shared indexed EXISTS wrapper.
            if (is_numeric($search)) {
                $conditions[] = 'MAX(CASE WHEN v.BILL_NO = :search_bill_no'
                    .' OR v.MANUAL_BILL_NO = :search_manual_no'
                    .' OR '.$this->salesBillExists('s.OHID = :search_ohid')
                    .' THEN 1 ELSE 0 END) = 1';
                $bindings['search_bill_no'] = (int) $search;
                $bindings['search_manual_no'] = (int) $search;
                $bindings['search_ohid'] = (int) $search;
            }
        }

        // مجموعة البحث تُربط بـ OR، وشروط التجميع (المرحلة) تُربط بـ AND معها.
        // بلا شروط تبقى السلسلة فارغة فلا يُضاف `HAVING` أصلاً — `()` ليست SQL صحيحة.
        // The search group is OR-joined; aggregate terms (stage) AND-join with it.
        // With no terms the string stays empty so no HAVING is emitted — `()` is not valid SQL.
        $havingParts = [];

        if ($conditions !== []) {
            $havingParts[] = '('.implode(' OR ', $conditions).')';
        }

        foreach ($aggregates as $aggregate) {
            $havingParts[] = $aggregate;
        }

        return [
            'where' => implode(' AND ', $clauses),
            'having' => implode(' AND ', $havingParts),
            'bindings' => $bindings,
        ];
    }

    /**
     * غلاف EXISTS موحّد على صف SALES_BILL بمفتاح الفاتورة المركّب.
     * The shared EXISTS wrapper over the SALES_BILL row by the composite bill key.
     */
    private function salesBillExists(string $term): string
    {
        return 'EXISTS (SELECT 1 FROM '.self::TABLE_SALES_BILL.' s'
            .' WHERE s.BILL_NO = v.BILL_NO AND s.YEAR = v.YEAR AND '.$term.')';
    }

    /**
     * استعلام التفصيل الكامل لفاتورة واحدة بهويتها المركّبة
     * The full detail query for one bill by its composite identity.
     */
    private function detailSql(): string
    {
        // عرض القماش ومرحلة القطعة ليسا في الواجهة: يُقرآن من MULTI_CLOTHS على مفتاح القطعة،
        // وتُقرأ معهما «خبنة دبل» و«رقم التطريز» واسم المرحلة من قاموس ORDSTATE.
        // Cloth width and piece stage are absent from the view: they come from MULTI_CLOTHS on the
        // piece key, with double habna, embroidery number and the stage name from ORDSTATE.
        $widthColumn = $this->clothWidthColumn();
        $widthSelect = $widthColumn === null
            ? 'CAST(NULL AS VARCHAR2(20)) AS CLOTH_WIDTH'
            : 'm.'.$widthColumn.' AS CLOTH_WIDTH';

        // الربط دائم الآن: القطعة في الواجهة تقابل صفاً واحداً في MULTI_CLOTHS بنفس المفتاح
        // الرباعي، فالزيادة لا تُضاعف الصفوف.
        // The join is unconditional now: a view row maps to exactly one MULTI_CLOTHS row on the
        // same four-column key, so the extra columns cannot duplicate rows.
        $widthJoin = '
                  LEFT JOIN '.self::TABLE_MULTI_CLOTHS.' m
                         ON m.BILL_NO = v.BILL_NO
                        AND m.YEAR = v.YEAR
                        AND m.SEQ_NO = v.SEQ_NO
                        AND m.SEQ_NO1 = v.SEQ_NO1
                  LEFT JOIN '.self::TABLE_ORDSTATE.' os
                         ON os.ORDSID = m.ORDSDID';

        return 'SELECT v.SEQ_NO, v.SEQ_NO1,
                       m.OHDID AS CLOTH_OHDID, m.QTY AS CLOTH_QTY,
                       m.ORDSDID AS CLOTH_ORDSDID, os.ORDSNAME AS CLOTH_ORDS_NAME,
                       v.BENEFICIARY_NAME, v.QTY AS PIECE_QTY,
                       '.$widthSelect.',
                       v.FIXED_FLEXED, m.HABNA_DUABL, m.TATRYZ_NO,
                       v.SHAPE_STYLE_NO, v.STYLE_NAME, st.STYLE_NAME AS SHAPE_NAME,
                       v.CLOTH_NAME, v.CLOTH_TYPE, v.CLOTHS_COLOR, v.CLOTHS_COLOR2,
                       v.CONSUMED_CLOTH_QTY_HINSH, v.CONSUMED_CLOTH_QTY_YARDS,
                       v.CLOTH_FRM_LOCAL_STORE, v.CLOTHS_OUR_SELECTION, v.SHELF_NO,
                       v.CUTTER_NAME, v.TAILOR_NAME1, v.CUTTER_NO1, v.TAILOR_NO1,
                       v.CUTTER_PCS_PRICE1, v.TAILOR_PCS_PRICE1,
                       v.CUTTING_DONE, v.CUTTING_DATE, v.TAILOR_DONE, v.TAILOR_DATE,
                       v.HANDING_DONE1, v.HANDING_DATE1, v.TIME1,
                       NVL(v.SANFPRICE, v.SANF_PRICE) AS SANF_PRICE, v.SANF_NO, v.SANF_DNO,
                       v.MANUAL_BILL_NO, v.DAT, v.CUST_NO, v.CUST_NAME, v.TEL_NO1,
                       v.ACC_NO, v.GROUP_NO, v.TOTAL, v.DISCOUNT, v.NET,
                       v.HANDING_DONE, v.ORDSDID, v.BILLS_KINDS, v.BATCH_NO_PRINT,
                       TO_CHAR(v.DAT, \'YYYY-MM-DD\') AS DAT_ISO,
                       TO_CHAR(v.DAT, \'DD/MM/YYYY\') AS DAT_TXT,
                       TO_CHAR(v.GIVING_DATE, \'DD/MM/YYYY\') AS GIVING_DATE_TXT,
                       TO_CHAR(v.HANDING_DATE, \'DD/MM/YYYY\') AS HANDING_DATE_TXT,
                       v.L1, v.L2, v.L3, v.L4, v.L5, v.L6,
                       v.L7, v.L8, v.L9, v.L10, v.L11, v.L12,
                       s.QTY AS MODEL_QTY,
                       s.NECK_TYPE, s.TIPPER_TYPE, s.COM_CABAK_TYPE, s.POCKET_OR_WITHOUT,
                       s.GABZOR_TYPE, s.BUTTON_TYPE, s.BUTTON_NO, s.MOBILE_POCKET,
                       s.PEN_POCKET, s.HEGAZI_TYPE, v.MODEL_NOTES AS NOTES2,
                       s.NECK_SHAPE_NO, s.SHAPE_GABROZ_NO, s.SHAPE_COM_CABAK_NO,
                       s.SHAPE_POCKET_UP_NO, s.SHAPE_POCKET_DOWN_NO
                  FROM '.self::VIEW_CUTTING_BILL.' v
                  LEFT JOIN '.self::TABLE_SHAPES.' s
                         ON s.BILL_NO = v.BILL_NO
                        AND s.YEAR = v.YEAR
                        AND s.SEQ_NO = v.SEQ_NO
                  LEFT JOIN '.self::TABLE_STYLE.' st
                         ON st.SHAPE_STYLE_NO = v.SHAPE_STYLE_NO'.
            $widthJoin.'
                 WHERE v.BILL_NO = :bill_no
                   AND v.YEAR = :year
                 ORDER BY v.SEQ_NO, v.SEQ_NO1';
    }

    /**
     * عمود عرض القماش الحقيقي في `MULTI_CLOTHS` — يُكتشف مرة واحدة من قاموس القاعدة
     * The real cloth-width column in MULTI_CLOTHS — discovered once from the database dictionary.
     *
     * التخمين ممنوع: إن لم يوجد عمود عرض واضح تُعاد `null` فتُعرض الخانة فارغة بدل كلمة
     * لا معنى لها، ولا يُسقط خطأٌ واحد الفاتورة كلها.
     * Guessing is not allowed: when no clear width column exists this returns null so the cell
     * stays empty instead of showing a meaningless word, and one error never fails the whole bill.
     */
    private function clothWidthColumn(): ?string
    {
        static $resolved = false;
        static $column = null;

        if ($resolved) {
            return $column;
        }
        $resolved = true;

        try {
            $rows = DB::connection('oracle')->select(
                "SELECT COLUMN_NAME FROM ALL_TAB_COLUMNS
                  WHERE OWNER = 'ACCOUNTS' AND TABLE_NAME = 'MULTI_CLOTHS'"
            );

            $names = array_map(
                static fn ($row): string => strtoupper((string) (((array) $row)['COLUMN_NAME']
                    ?? ((array) $row)['column_name']
                    ?? '')),
                $rows
            );

            foreach (self::CLOTH_WIDTH_CANDIDATES as $candidate) {
                if (in_array($candidate, $names, true)) {
                    $column = $candidate;
                    break;
                }
            }
        } catch (\Throwable) {
            $column = null;
        }

        return $column;
    }

    /**
     * تجميع صفوف القطع إلى موديلات، وكل موديل يحمل قطعه
     * Fold piece rows into models, each model carrying its pieces.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array<int, array<string, mixed>>
     */
    private function groupModels(array $records): array
    {
        $models = [];

        foreach ($records as $row) {
            $seqNo = (int) ($row['SEQ_NO'] ?? $row['seq_no'] ?? 0);

            if (! isset($models[$seqNo])) {
                $models[$seqNo] = [
                    'seq_no' => $seqNo,
                    'beneficiary' => $this->txt($row, 'BENEFICIARY_NAME'),
                    'type_name' => $this->txt($row, 'STYLE_NAME'),
                    'shape_name' => $this->txt($row, 'SHAPE_NAME'),
                    'shape_style_no' => $this->num($row, 'SHAPE_STYLE_NO'),
                    // عدد الموديل من صف الموديل؛ وإن غاب فعدد قطعه هو الصورة الصادقة.
                    // The model quantity from the model row; when absent the piece count is honest.
                    'qty' => (int) ($this->num($row, 'MODEL_QTY') ?? 0),
                    'measurements' => $this->measurements($row),
                    'specs' => $this->specs($row),
                    'pieces' => [],
                ];
            }

            $models[$seqNo]['pieces'][] = [
                'seq_no1' => $this->num($row, 'SEQ_NO1'),
                // رقم الطلب الفرعي من MULTI_CLOTHS نفسه — مصدر البطاقة والباركود وسجل الحركة.
                // The sub-order id comes from MULTI_CLOTHS itself — the card, barcode and movement key.
                'ohdid' => $this->num($row, 'CLOTH_OHDID'),
                // مرحلة القطعة من صف MULTI_CLOTHS نفسه، واسمها من ORDSTATE لا من أعلام الإنجاز.
                // The piece stage comes from its MULTI_CLOTHS row and its name from ORDSTATE,
                // never inferred from completion flags.
                'ordsdid' => $this->num($row, 'CLOTH_ORDSDID'),
                'ords_name' => $this->txt($row, 'CLOTH_ORDS_NAME'),
                // كمية صف القماش نفسه، حتى لا يتكرر عدد الموديل على بطاقة كل قماش.
                // The fabric row's own quantity, so a model total is never repeated on every cloth card.
                'qty' => $this->num($row, 'CLOTH_QTY'),
                // عرض القماش بالأرقام (58/45/38) من MULTI_CLOTHS — فارغ إن غاب العمود
                // The numeric cloth width (58/45/38) from MULTI_CLOTHS — empty when absent.
                'cloth_width' => $this->txt($row, 'CLOTH_WIDTH'),
                // نوع التجهيز: نص محفوظ كما هو في الواجهة (مثل «1-ثابت» / «2-مرن»)
                // The preparation type: the stored view text as-is (e.g. "1-fixed" / "2-flexed").
                'fix_type' => $this->txt($row, 'FIXED_FLEXED'),
                // خبنة دبل: 1 أو 0 — الواجهة تُخفي العمود كلياً عند 0
                // Double habna: 1 or 0 — the UI hides the whole column when it is 0.
                'habna_duabl' => $this->num($row, 'HABNA_DUABL'),
                // رقم التطريز من MULTI_CLOTHS — فارغ غالباً لأن العمود غير معبأ في القاعدة
                // The embroidery number from MULTI_CLOTHS — usually empty, the column is unused.
                'embroidery_no' => $this->num($row, 'TATRYZ_NO'),
                'sanf_no' => $this->num($row, 'SANF_NO'),
                'sanf_dno' => $this->num($row, 'SANF_DNO'),
                'cloth_name' => $this->txt($row, 'CLOTH_NAME'),
                'cloth_type' => $this->txt($row, 'CLOTH_TYPE'),
                'color_no' => $this->num($row, 'CLOTHS_COLOR'),
                'color_text' => $this->txt($row, 'CLOTHS_COLOR2'),
                'hinsh' => $this->num($row, 'CONSUMED_CLOTH_QTY_HINSH'),
                'yards' => $this->num($row, 'CONSUMED_CLOTH_QTY_YARDS'),
                'from_local_store' => $this->num($row, 'CLOTH_FRM_LOCAL_STORE'),
                'our_selection' => $this->num($row, 'CLOTHS_OUR_SELECTION'),
                'shelf_no' => $this->txt($row, 'SHELF_NO'),
                'cutter_name' => $this->txt($row, 'CUTTER_NAME'),
                'cutter_no' => $this->num($row, 'CUTTER_NO1'),
                'tailor_name' => $this->normalizeTailorName($this->txt($row, 'TAILOR_NAME1')),
                'tailor_no' => $this->num($row, 'TAILOR_NO1'),
                'cutting_price' => $this->num($row, 'CUTTER_PCS_PRICE1'),
                'tailor_price' => $this->num($row, 'TAILOR_PCS_PRICE1'),
                'cutting_done' => (int) ($this->num($row, 'CUTTING_DONE') ?? 0),
                'cutting_date' => $this->dateTxt($row, 'CUTTING_DATE'),
                'tailor_done' => (int) ($this->num($row, 'TAILOR_DONE') ?? 0),
                'tailor_date' => $this->dateTxt($row, 'TAILOR_DATE'),
                'handing_done' => (int) ($this->num($row, 'HANDING_DONE1') ?? 0),
                'handing_date' => $this->dateTxt($row, 'HANDING_DATE1'),
                'handing_time' => $this->txt($row, 'TIME1'),
                'price' => $this->num($row, 'SANF_PRICE'),
            ];
        }

        // الموديل الذي لا يحمل عدداً من صف الموديل يُعرض بعدد قطعه بدل صفر مضلّل.
        // A model with no stored quantity shows its piece count instead of a misleading zero.
        foreach ($models as $seqNo => $model) {
            if ($model['qty'] <= 0) {
                $models[$seqNo]['qty'] = count($model['pieces']);
            }
        }

        return array_values($models);
    }

    /**
     * المقاسات L1..L12 كما هي — التسمية تأتي من GENERAL_LABELS_CODING لا من الشاشة
     * Measurements L1..L12 as stored; their labels come from GENERAL_LABELS_CODING.
     *
     * المنطق في `CuttingViewReader` وحده لأن مقاسات العملاء تقرأ الواجهة نفسها.
     * The logic lives in `CuttingViewReader` alone, because customer measurements read this view.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, float|null>
     */
    private function measurements(array $row): array
    {
        return CuttingViewReader::measurements($row);
    }

    /**
     * المواصفات النصية والأكواد الرقمية كما هي بلا ترجمة مخترعة
     * Spec texts and numeric codes exactly as stored, with no invented translation.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function specs(array $row): array
    {
        return CuttingViewReader::specs($row);
    }

    /**
     * كتلة الدفع: تُبنى من صف SALES_BILL وتُترك `null` حين لا يملك المستخدم الصلاحية
     * The payment block, built from the SALES_BILL row and null when the grant is missing.
     *
     * @param  array<string, mixed>  $billRow
     * @param  array<string, mixed>  $headerRow
     * @return array<string, mixed>
     */
    private function paymentPayload(array $billRow, array $headerRow): array
    {
        // قرار صاحب المؤسسة: ثلاثة حقول مالية فقط — الإجمالي، العربون، المتبقي — مع رقم القيد.
        // العربون = المبلغ المدفوع (AMOUNT_PAID) وحده بلا مدفوعات أخرى، والمتبقي = الإجمالي −
        // العربون فقط، بلا خصم ولا صافي ولا حسابات أخرى.
        // The owner's call: three money fields only — total, deposit, remaining — plus the entry no.
        // The deposit is AMOUNT_PAID alone (no other payments); remaining = total − deposit, with
        // no discount, no net and no other maths.
        $total = $this->lower($billRow, 'TOTAL') ?? $this->num($headerRow, 'TOTAL');
        $paid = $this->lower($billRow, 'AMOUNT_PAID');
        $entryNo = $this->num($billRow, 'ENTRY_NO');

        $totalValue = (float) ($total ?? 0);
        $paidValue = (float) ($paid ?? 0);

        $remaining = ($total === null && $paid === null)
            ? null
            : $totalValue - $paidValue;

        return [
            'total' => $total !== null ? $totalValue : null,
            // العربون هو المدفوع نقداً في الفاتورة — عمود AMOUNT_PAID
            // The deposit is the amount paid on the bill — the AMOUNT_PAID column.
            'paid' => $paid !== null ? $paidValue : null,
            'remaining' => $remaining,
            'is_giving' => $this->lower($billRow, 'IS_GIVING'),
            'giving_date' => $this->txt($headerRow, 'GIVING_DATE_TXT'),
            'payment_method' => $this->lower($billRow, 'PAYMENT_METHOD'),
            // رقم القيد المحاسبي المرتبط بالفاتورة، وليس رقم السند أو من أخذ المقاسات.
            // The bill's accounting entry number, never the voucher or measurement-taker number.
            'entry_no' => $entryNo === null ? null : (int) $entryNo,
            'voucher_no' => $this->lower($billRow, 'VOUCHER_NO'),
            'currency_no' => $this->lower($billRow, 'CUR_NO'),
            'currency_price' => $this->lower($billRow, 'CUR_PRICE'),
        ];
    }

    /**
     * صف حركة واحدة بالشكل الذي تقرأه الشاشة
     * One movement row in the shape the screen reads.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function movementRow(array $row): array
    {
        // المنفذ: من أنشأ الحركة، وإلا قسم التنفيذ، وإلا رقم القسم كما هو
        // The executor: the creator, else the executing department, else its raw number.
        $deptId = $this->num($row, 'DEPTID');
        $executor = $this->txt($row, 'CREATED_BY_NAME')
            ?? $this->txt($row, 'DEPTNAME')
            ?? ($deptId === null ? null : (string) (int) $deptId);

        return [
            'tr_inv_d_id' => $this->num($row, 'TR_INV_D_ID'),
            'ohdid' => $this->num($row, 'OHDID'),
            'date' => $this->txt($row, 'DDATE_TXT'),
            'raw_date' => $this->txt($row, 'DDATE_ISO'),
            'ordsid' => (int) ($this->num($row, 'ORDSID') ?? 0),
            'ords_name' => $this->txt($row, 'ORDSNAME'),
            'dept_name' => $this->txt($row, 'DEPTNAME'),
            'executor' => $executor,
            'details' => $this->txt($row, 'DETAILE'),
            'qty' => $this->num($row, 'QTY'),
            'posted_qty' => $this->num($row, 'PQTY'),
            'signed_qty' => $this->num($row, 'SQTY'),
            'seq_no' => $this->num($row, 'SEQ_NO'),
            'posted' => (int) ($this->num($row, 'POST') ?? 0),
            'created_by' => $this->txt($row, 'CREATED_BY_NAME'),
            'updated_by' => $this->txt($row, 'UPDATED_BY_NAME'),
        ];
    }

    /**
     * صف قائمة الفاتورة
     * One row of the invoice list.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function billSummary(array $row): array
    {
        return [
            'bill_no' => $this->num($row, 'BILL_NO'),
            'year' => $this->num($row, 'YEAR'),
            'manual_bill_no' => $this->num($row, 'MANUAL_BILL_NO'),
            'date' => $this->txt($row, 'DAT_TXT'),
            'raw_date' => $this->txt($row, 'DAT_ISO'),
            'cust_no' => $this->num($row, 'CUST_NO'),
            'cust_name' => $this->txt($row, 'CUST_NAME'),
            'tel_no1' => $this->txt($row, 'TEL_NO1'),
            'models_count' => (int) ($this->num($row, 'MODELS_COUNT') ?? 0),
            'pieces_count' => (int) ($this->num($row, 'PIECES_COUNT') ?? 0),
            'total' => $this->num($row, 'TOTAL'),
            'discount' => $this->num($row, 'DISCOUNT'),
            'net' => $this->num($row, 'NET'),
            'handing_done' => $this->num($row, 'HANDING_DONE'),
            'ordsdid' => (int) ($this->num($row, 'ORDSDID') ?? 0),
            'bill_kind' => $this->num($row, 'BILLS_KINDS'),
        ];
    }

    /**
     * اسم الحالة الحالية من قاموس ORDSTATE
     * The current stage name from the ORDSTATE dictionary.
     *
     * @return array{name: string|null}
     */
    private function orderStateOf(mixed $ordsdid): array
    {
        return ['name' => CuttingViewReader::orderStateName($ordsdid)];
    }

    /**
     * تسميات المقاسات الحقيقية من GENERAL_LABELS_CODING (L1..L12)
     * The real measurement labels from GENERAL_LABELS_CODING (L1..L12).
     *
     * @return array<string, string|null>
     */
    private function measureLabels(): array
    {
        return CuttingViewReader::measureLabels();
    }

    /**
     * هل يملك المستخدم صلاحية رؤية خانات المال؟
     * Does the user hold the payment-details grant?
     */
    private function canSeePayments(Request $request): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        return app(PermissionResolver::class)->can($user, 'tailoring.payments_view');
    }

    /**
     * تسجيل حدث في سجل النشاط — لا يُفشل الطلب عند فشله
     * Write an activity event — never breaks the request.
     */
    private function logActivity(Request $request, string $actionCode, int $billNo, int $year, string $description): void
    {
        try {
            app(ActivityLogger::class)->success($actionCode, [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'module_code' => 'tailoring',
                'entity_type' => 'cutting_bill',
                'entity_id' => $billNo.'/'.$year,
                'description_ar' => $description.' '.$billNo.'/'.$year,
                'platform' => 'mobile',
            ], $request);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * «لا يوجد» قيمة حرفية يكتبها النظام القديم حين لا يُسند خيّاط — تُعرض «غير مسند»
     * "لا يوجد" is a literal the legacy system writes when no tailor is assigned.
     */
    private function normalizeTailorName(?string $name): ?string
    {
        return CuttingViewReader::normalizeTailorName($name);
    }

    /**
     * قراءة حقل يُحتمل وروده بالحالتين (ORACLE يعيد المفاتيح صغيرة أحياناً)
     * Read a field that may arrive in either case (Oracle sometimes returns lowercase keys).
     *
     * @param  array<string, mixed>  $row
     */
    private function value(array $row, string $key): mixed
    {
        return CuttingViewReader::value($row, $key);
    }

    /**
     * حقل نصي مُصلَّح الترميز
     * A text field with its encoding repaired.
     *
     * @param  array<string, mixed>  $row
     */
    private function txt(array $row, string $key): ?string
    {
        return CuttingViewReader::txt($row, $key);
    }

    /**
     * حقل رقمي — أرقام أوراكل قد تصل نصوصاً
     * A numeric field — Oracle numbers may arrive as strings.
     *
     * @param  array<string, mixed>  $row
     */
    private function num(array $row, string $key): float|int|null
    {
        return CuttingViewReader::num($row, $key);
    }

    /**
     * قيمة صف SALES_BILL بحروف صغيرة مُصلَّحة
     * A SALES_BILL value with its text repaired.
     *
     * @param  array<string, mixed>  $row
     */
    private function lower(array $row, string $key): string|int|float|null
    {
        return CuttingViewReader::lower($row, $key);
    }

    /**
     * تاريخ للعرض (يوم/شهر/سنة) من عمود DATE أو من صف يحمل الحقل مسبقاً
     * A display date (DD/MM/YYYY) from a DATE column or a pre-formatted field.
     *
     * @param  array<string, mixed>  $row
     */
    private function dateTxt(array $row, string $key): ?string
    {
        return CuttingViewReader::dateTxt($row, $key);
    }

    /**
     * تحويل التواريخ بأشكالها المختلفة إلى YYYY-MM-DD — مطابق لسائر المتحكمات
     * Normalise the accepted date shapes to YYYY-MM-DD, as the other controllers do.
     */
    private function parseDateToIso(string $dateStr): ?string
    {
        $d = trim($dateStr);

        if ($d === '') {
            return null;
        }

        try {
            if (str_contains($d, '/')) {
                $parts = explode('/', $d);

                if (count($parts) === 3) {
                    $year = strlen($parts[0]) === 4 ? (int) $parts[0] : (int) $parts[2];
                    $month = (int) $parts[1];
                    $day = strlen($parts[0]) === 4 ? (int) $parts[2] : (int) $parts[0];

                    if ($year < 1900 || $year > 2100 || $month < 1 || $month > 12 || $day < 1 || $day > 31) {
                        return null;
                    }

                    return sprintf('%04d-%02d-%02d', $year, $month, $day);
                }
            }

            // 'Y-m-d' لا 'YYYY-MM-DD': الحروف المكرّرة في PHP تُنتج سلسلة مشوهة.
            // 'Y-m-d' rather than 'YYYY-MM-DD': repeated letters produce garbage.
            $parsed = Carbon::parse($d);

            if ($parsed->year < 1900 || $parsed->year > 2100) {
                return null;
            }

            return $parsed->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * معالج الأخطاء المركزي
     * Central error response.
     */
    private function errorResponse(string $msg, \Throwable $e): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $msg.' / Database error.',
            'error' => config('app.debug') ? $e->getMessage() : null,
        ], 500);
    }
}
