<?php

use App\Models\User;
use App\Support\ArabicEncoding;
use App\Support\PermissionCatalog;
use App\Support\PermissionResolver;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * اختبارات قسم التفصيل — قراءة فقط على الواجهة الحيّة
 * Tailoring feature tests — read-only over the live cutting-bill view.
 *
 * كل الحالات قراءة: لا صف يُكتب في أي جدول إرث. الجلسة تُصنع بالتوكن لا بكلمة سر، والمستخدم
 * المدير يُقرأ من الجدول الحقيقي لأن المحلّ يفحص `IS_ADMIN` قبل أي منح.
 * Every case reads: no legacy row is written. Sessions are minted by token rather than password,
 * and the administrator is read from the real table because the resolver checks `IS_ADMIN` first.
 */
function tailoringAdminUser(): User
{
    $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();

    if (! $user) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: لا يوجد مستخدم مدير.');

        return new User;
    }

    return $user;
}

/**
 * مستخدم حقيقي بلا أي منح — الرفض الافتراضي
 * A real user with no grants — deny by default.
 */
function tailoringUngrantedUser(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999999);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

test('the tailoring permissions are part of the catalog and nowhere near the old count', function () {
    // ثلاث صلاحيات للتفصيل + ثلاث لمقاسات العملاء + 26 للمخازن + 9 للمبيعات رفعت الكتالوج إلى 182.
    // Three tailoring grants, three for customer measurements, 26 for stores and 9 for sales
    // bring the catalog to 182; the entries & vouchers modules (+35) bring it to 217.
    // 240 = 217 + 23 للمشتريات (22 فعلاً + صف منح عام)، ثم وحدات خط الإنتاج وtailoring.cash_boxes_view ترفعه إلى 285.
    // 240 = 217 plus purchases (22 actions and one wildcard); production-line modules plus the new cash_boxes_view grant raise it to 285.
    // 298 = 296 السابق + صلاحيتا إعدادات الفواتير والطباعة.
    // 298 = the previous 296 plus the invoice & print settings grants.
    // 299 = 298 + صلاحية إضافة عربون للفاتورة (tailoring.deposit_manage).
    // 300 = 299 plus known-customer marking (tailoring.known_customer).
    // 300 = 299 plus known-customer marking; manual cashier printing raises the total to 301.
    // صلاحية الطباعة اليدوية للكاشير (tailoring.cashier_print) هي الإضافة رقم 301.
    // 302 = 301 + صلاحية إعدادات خدمة واتساب (whatsapp.settings_manage).
    // 302 = 301 plus the WhatsApp service settings grant (whatsapp.settings_manage).
    expect(PermissionCatalog::count())->toBe(302)
        ->and(PermissionCatalog::knows('tailoring.payments_view'))->toBeTrue()
        ->and(PermissionCatalog::knows('tailoring.deposit_manage'))->toBeTrue()
        ->and(PermissionCatalog::knows('tailoring.known_customer'))->toBeTrue()
        ->and(PermissionCatalog::knows('tailoring.cashier_print'))->toBeTrue()
        ->and(PermissionCatalog::knows('tailoring.export'))->toBeTrue()
        ->and(PermissionCatalog::knows('tailoring.progress'))->toBeTrue()
        ->and(PermissionCatalog::arabicName('tailoring.payments_view'))->toBe('عرض تفاصيل دفع فاتورة التفصيل')
        ->and(PermissionCatalog::arabicName('tailoring.known_customer'))->toBe('تمييز عميل معروف')
        ->and(PermissionCatalog::arabicName('tailoring.cashier_print'))->toBe('طباعة فاتورة كاشير التفصيل يدوياً');
});

test('the tailoring reads demand a session', function () {
    $samples = [
        ['get', '/api/tailoring/bills'],
        ['get', '/api/tailoring/bills/filters'],
        ['get', '/api/tailoring/bills/21394/2026'],
        ['get', '/api/tailoring/bills/21394/2026/movements?ohd_ids=262133'],
        ['get', '/api/tailoring/reference'],
        ['post', '/api/tailoring/bills/21394/2026/activity'],
    ];

    foreach ($samples as [$verb, $path]) {
        $this->json($verb, $path)->assertUnauthorized();
    }
});

test('an ungranted caller is refused on every tailoring route', function () {
    Sanctum::actingAs(tailoringUngrantedUser(), ['*']);

    $cases = [
        ['get', '/api/tailoring/bills', ['tailoring.view']],
        ['get', '/api/tailoring/bills/filters', ['tailoring.view']],
        ['get', '/api/tailoring/bills/21394/2026', ['tailoring.view']],
        ['get', '/api/tailoring/bills/21394/2026/movements?ohd_ids=262133', ['tailoring.view']],
        ['get', '/api/tailoring/reference', ['tailoring.view', 'tailoring.create', 'tailoring.update']],
        ['post', '/api/tailoring/bills/21394/2026/activity', ['tailoring.print', 'tailoring.export']],
    ];

    foreach ($cases as [$verb, $path, $expected]) {
        $this->json($verb, $path)
            ->assertForbidden()
            ->assertJsonPath('errors.permission', $expected);
    }
});

test('the bill list answers the shared envelope with newest first', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $response = $this->getJson('/api/tailoring/bills?limit=3');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'success',
            'message',
            'data',
            'meta' => ['total', 'page', 'limit', 'pages'],
        ]);

    $rows = $response->json('data');
    expect($rows)->toBeArray();

    if ($rows === []) {
        return;
    }

    // الترتيب تنازلي بالتاريخ: قاعدة القسم أن الأحدث يظهر أولاً.
    // Newest first is the section's rule.
    $dates = array_map(static fn (array $row): string => (string) ($row['raw_date'] ?? ''), $rows);
    $sorted = $dates;
    rsort($sorted);
    expect($dates)->toBe($sorted);

    // الأسماء العربية تمرّ عبر ترميم الترميز، فلا تُعرض بايتات CP1256 مكسورة.
    // Arabic names pass through the encoding repair, never raw CP1256 bytes.
    //
    // الفحص على المحارف لا على البايتات: صنفٌ بلا `u` يطابق بايتات عشوائية من منتصف الحروف
    // العربية (0x82 مثلاً بايت ثانٍ في «ق») فيفشل الاختبار على نصّ سليم.
    // The check is on characters, not bytes: a class without `u` matches stray continuation
    // bytes inside valid Arabic letters and fails on correct text.
    foreach ($rows as $row) {
        $name = (string) ($row['cust_name'] ?? '');

        if ($name !== '') {
            expect(mb_check_encoding($name, 'UTF-8'))->toBeTrue()
                ->and(preg_match('/[\x{00C3}\x{00C2}\x{00BF}\x{00CE}\x{00D0}]/u', $name))->toBe(0);
        }
    }
});

test('the bill list filters by date range and by free-text search', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $bill = $page[0];
    $date = (string) $bill['raw_date'];

    // نطاق يوم واحد يضمّ الفاتورة نفسها: الفلترة تحترم الوقت داخل اليوم.
    // A single-day window must still contain the bill: the filter respects the time of day.
    $sameDay = $this->getJson('/api/tailoring/bills?from_date='.$date.'&to_date='.$date.'&limit=50')
        ->assertOk()
        ->json('data');

    $numbers = array_map(static fn (array $row): string => $row['bill_no'].'/'.$row['year'], $sameDay);
    expect($numbers)->toContain($bill['bill_no'].'/'.$bill['year']);

    // البحث بالرقم الداخلي يعيد نفس الفاتورة.
    // Searching by the internal number returns the same bill.
    $byNumber = $this->getJson('/api/tailoring/bills?search='.$bill['bill_no'])
        ->assertOk()
        ->json('data');

    $again = array_map(static fn (array $row): string => $row['bill_no'].'/'.$row['year'], $byNumber);
    expect($again)->toContain($bill['bill_no'].'/'.$bill['year']);
});

test('the bill detail folds pieces into models and carries measurements', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $billNo = $page[0]['bill_no'];
    $year = $page[0]['year'];

    $response = $this->getJson("/api/tailoring/bills/{$billNo}/{$year}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.header.bill_no', $billNo)
        ->assertJsonStructure([
            'data' => [
                'header' => [
                    'bill_no', 'year', 'ohid', 'measurements_by', 'manual_bill_no', 'date', 'cust_name',
                    'ordsdid', 'models_count', 'pieces_count', 'urgent',
                ],
                'payment',
                'models' => [['seq_no', 'beneficiary', 'type_name', 'qty', 'measurements', 'specs', 'pieces']],
                'measure_labels',
            ],
        ]);

    // رقم الطلب الرئيسي يصل من SALES_BILL.OHID نفسه، لا من اشتقاق رقم الطلب الفرعي.
    // The main order id arrives from SALES_BILL.OHID itself, never derived from a sub-order id.
    $billIdentity = array_change_key_case((array) DB::connection('oracle')->selectOne(
        'SELECT OHID FROM ACCOUNTS.SALES_BILL WHERE BILL_NO = :bill_no AND YEAR = :year',
        ['bill_no' => $billNo, 'year' => $year]
    ), CASE_UPPER);
    expect($response->json('data.header.ohid'))->toBe(
        isset($billIdentity['OHID']) ? (int) $billIdentity['OHID'] : null
    );

    // اسم من أخذ المقاسات يصل من VOUCHER_NO نفسه، لا من رقم السند أو التخمين.
    // The measurement taker arrives from VOUCHER_NO itself, never from a voucher number or guesswork.
    $measurementTaker = array_change_key_case((array) DB::connection('oracle')->selectOne(
        'SELECT VOUCHER_NO FROM ACCOUNTS.SALES_BILL WHERE BILL_NO = :bill_no AND YEAR = :year',
        ['bill_no' => $billNo, 'year' => $year]
    ), CASE_UPPER);
    expect($response->json('data.header.measurements_by'))->toBe(
        isset($measurementTaker['VOUCHER_NO']) ? ArabicEncoding::fixMojibake((string) $measurementTaker['VOUCHER_NO']) : null
    );

    $models = $response->json('data.models');
    expect($models)->toBeArray()->not->toBeEmpty();

    foreach ($models as $model) {
        expect(array_keys($model['measurements']))->toContain('L1', 'L5', 'L12')
            ->and(array_keys($model['specs']))->toContain('neck_type', 'button_type', 'notes')
            ->and($model['pieces'])->toBeArray()->not->toBeEmpty();

        foreach ($model['pieces'] as $piece) {
            expect(array_keys($piece))->toContain('seq_no1', 'cloth_name', 'cutter_name', 'tailor_name', 'cutting_done', 'ordsdid', 'ords_name');
        }
    }

    // رقم الطلب الفرعي وكميته يصلان من صف MULTI_CLOTHS المطابق للقطعة نفسها.
    // The sub-order id and quantity arrive from the MULTI_CLOTHS row matching this exact piece.
    $firstPiece = $models[0]['pieces'][0];
    $clothRow = array_change_key_case((array) DB::connection('oracle')->selectOne(
        'SELECT m.OHDID, m.QTY, m.ORDSDID, os.ORDSNAME
           FROM ACCOUNTS.MULTI_CLOTHS m
           LEFT JOIN ACCOUNTS.ORDSTATE os ON os.ORDSID = m.ORDSDID
          WHERE m.BILL_NO = :bill_no AND m.YEAR = :year AND m.SEQ_NO = :seq_no AND m.SEQ_NO1 = :seq_no1',
        [
            'bill_no' => $billNo,
            'year' => $year,
            'seq_no' => $models[0]['seq_no'],
            'seq_no1' => $firstPiece['seq_no1'],
        ]
    ), CASE_UPPER);
    expect($firstPiece['ohdid'])->toBe(isset($clothRow['OHDID']) ? (int) $clothRow['OHDID'] : null)
        ->and($firstPiece['qty'])->toBe(isset($clothRow['QTY']) ? (int) $clothRow['QTY'] : null)
        ->and($firstPiece['ordsdid'])->toBe(isset($clothRow['ORDSDID']) ? (int) $clothRow['ORDSDID'] : null)
        ->and($firstPiece['ords_name'])->toBe(
            isset($clothRow['ORDSNAME']) ? ArabicEncoding::fixMojibake((string) $clothRow['ORDSNAME']) : null
        );

    // التسميات تأتي من GENERAL_LABELS_CODING لا من ثوابت في الشاشة.
    // The labels come from GENERAL_LABELS_CODING, not from constants in the screen.
    expect($response->json('data.measure_labels.L1'))->toBe('الطول')
        ->and($response->json('data.measure_labels.L2'))->toBe('الكتف')
        ->and($response->json('data.measure_labels.L10'))->toBe('طول الكبك');

    // المدير يملك كل الصلاحيات، فخانات المال تصل فعلاً.
    // The admin holds every grant, so the money fields do arrive.
    expect($response->json('data.payment'))->toBeArray()
        ->and(array_keys($response->json('data.payment')))->toContain('total', 'paid', 'remaining');
});

test('payment shows total, deposit and remaining = total minus deposit only', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $payment = $this
        ->getJson("/api/tailoring/bills/{$page[0]['bill_no']}/{$page[0]['year']}")
        ->json('data.payment');

    if ($payment === null) {
        test()->markTestSkipped('لا كتلة دفع / No payment block.');
    }

    // قرار صاحب المؤسسة: المتبقي = الإجمالي − العربون (AMOUNT_PAID) وحده.
    // The owner's call: remaining = total − deposit (AMOUNT_PAID) alone.
    $total = (float) ($payment['total'] ?? 0);
    $paid = (float) ($payment['paid'] ?? 0);
    $remaining = (float) ($payment['remaining'] ?? 0);

    $billRow = DB::connection('oracle')->selectOne(
        'SELECT ENTRY_NO FROM ACCOUNTS.SALES_BILL WHERE BILL_NO = :bill_no AND YEAR = :year',
        ['bill_no' => $page[0]['bill_no'], 'year' => $page[0]['year']]
    );
    $bill = array_change_key_case((array) $billRow, CASE_UPPER);
    $expectedEntryNo = isset($bill['ENTRY_NO']) ? (int) $bill['ENTRY_NO'] : null;

    expect($remaining)->toBe($total - $paid)
        // رقم القيد يأتي من SALES_BILL.ENTRY_NO نفسه، لا من رقم السند.
        // The entry number comes from SALES_BILL.ENTRY_NO itself, never the voucher number.
        ->and($payment)->toHaveKey('entry_no')
        ->and($payment['entry_no'])->toBe($expectedEntryNo)
        // لا خصم ولا صافي ولا مدفوعات أخرى في الحمولة الجديدة
        // No discount, net or other payments in the new payload.
        ->and($payment)->not->toHaveKey('discount')
        ->and($payment)->not->toHaveKey('net')
        ->and($payment)->not->toHaveKey('others_payments');
});

test('the money block is withheld from the server when the grant is missing', function () {
    // صلاحية view وحدها بلا payments_view: الفاتورة تُعرض والمال لا يصل.
    // `view` alone without `payments_view`: the bill is shown, the money never arrives.
    $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();

    if (! $user) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: لا يوجد مستخدم مدير.');
    }

    Sanctum::actingAs($user, ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $billNo = $page[0]['bill_no'];
    $year = $page[0]['year'];

    // نحاكي غياب الصلاحية بالمحلّ نفسه: هذه هي نقطة الحجب الحقيقية، وهي تُخدم للوسيط وللمتحكم
    // معاً فتظل بوابة `tailoring.view` مفتوحة ويُحجب المال وحده.
    // The missing grant is simulated at the resolver: that is the real gate point, and it serves
    // both the middleware and the controller, so `tailoring.view` stays open and only money closes.
    $resolver = Mockery::mock(PermissionResolver::class);
    $resolver->shouldReceive('canAny')->andReturnTrue();
    $resolver->shouldReceive('can')->andReturnUsing(
        static fn ($user, string $code): bool => $code !== 'tailoring.payments_view'
    );
    app()->instance(PermissionResolver::class, $resolver);

    $response = $this->getJson("/api/tailoring/bills/{$billNo}/{$year}")->assertOk();

    expect($response->json('data.payment'))->toBeNull()
        // والترويسة تبقى كاملة: الحجب على المال وحده لا على الفاتورة.
        // The header stays whole: only the money is withheld, not the bill.
        ->and($response->json('data.header.cust_name'))->not->toBeNull();
});

test('a bill outside the view answers 404 with an explicit flag', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    // رقم فاتورة لا وجود له في الواجهة إطلاقاً.
    // A bill number that does not exist in the view at all.
    $this->getJson('/api/tailoring/bills/999999/1999')
        ->assertNotFound()
        ->assertJsonPath('success', false)
        ->assertJsonPath('not_found_in_view', true);
});

test('the movement log answers the fabrics the client already holds', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $billNo = $page[0]['bill_no'];
    $year = $page[0]['year'];
    $detail = $this->getJson("/api/tailoring/bills/{$billNo}/{$year}")->json('data');

    // سجل الحركة يُطلب بأرقام طلبات الأقمشة (OHDID) لا بأرقام الموديلات
    // The log is requested by fabric order ids (OHDID), not by model numbers.
    $ohdIds = [];
    foreach ($detail['models'] as $model) {
        foreach ($model['pieces'] as $piece) {
            expect($piece)->toHaveKey('ohdid');
            if ($piece['ohdid'] !== null) {
                $ohdIds[] = (int) $piece['ohdid'];
            }
        }
    }

    if ($ohdIds === []) {
        test()->markTestSkipped('لا أقمشة تحمل رقم طلب في هذه البيئة / No piece carries an order id.');
    }

    $response = $this->getJson("/api/tailoring/bills/{$billNo}/{$year}/movements?ohd_ids=".implode(',', $ohdIds));

    $response->assertOk()->assertJsonPath('success', true);

    $movements = $response->json('data');
    expect($movements)->toBeArray();

    foreach ($movements as $movement) {
        expect(array_keys($movement))->toContain('tr_inv_d_id', 'ohdid', 'date', 'ords_name', 'qty', 'executor')
            ->and($ohdIds)->toContain((int) $movement['ohdid']);
    }

    // طلب بلا أرقام أقمشة يُرفض بصراحة بدل أن يعيد سجلاً لكل القطع.
    // A request without fabric ids is refused instead of returning the whole log.
    $this->getJson("/api/tailoring/bills/{$billNo}/{$year}/movements")
        ->assertStatus(422)
        ->assertJsonPath('success', false);
});

test('the reference payload carries labels, types, shapes and stages', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $response = $this->getJson('/api/tailoring/reference');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.measure_labels.L1', 'الطول')
        ->assertJsonStructure([
            'data' => [
                'measure_labels',
                'types' => [['type_no', 'type_name', 'active']],
                'styles' => [['shape_style_no', 'style_name']],
                'stages' => [['ordsid', 'ordsname']],
            ],
        ]);

    // مراحل السير تأتي من ORDSTATE نفسها فلا تُكتب في العميل قائمة مخترعة.
    // Workflow stages come from ORDSTATE, so the client never invents a list.
    $stages = $response->json('data.stages');
    expect($stages)->not->toBeEmpty();

    foreach ($stages as $stage) {
        expect(preg_match('/[\x{00C3}\x{00C2}\x{00BF}\x{00CE}\x{00D0}]/u', (string) $stage['ordsname']))->toBe(0);
    }
});

test('print and export leave one activity row and never touch a legacy table', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $billNo = $page[0]['bill_no'];
    $year = $page[0]['year'];

    $before = DB::connection('oracle')->table('ACCOUNTS.APP_USER_ACTIVITY')->count();

    $this->postJson("/api/tailoring/bills/{$billNo}/{$year}/activity", ['action' => 'print'])
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->postJson("/api/tailoring/bills/{$billNo}/{$year}/activity", ['action' => 'export'])
        ->assertOk()
        ->assertJsonPath('success', true);

    $after = DB::connection('oracle')->table('ACCOUNTS.APP_USER_ACTIVITY')->count();

    expect($after)->toBe($before + 2);

    // نتائج أوراكل تعيد أسماء الأعمدة بحالة الأحرف التي كُتبت بها، فنقرأ الصف كمصفوفة.
    // Oracle returns column names in the case they were written, so rows are read as arrays.
    $latest = DB::connection('oracle')
        ->select(
            'SELECT ACTION_CODE FROM ACCOUNTS.APP_USER_ACTIVITY
              WHERE ENTITY_ID = :entity ORDER BY ACTIVITY_ID DESC',
            ['entity' => $billNo.'/'.$year]
        );

    $codes = array_map(
        static fn ($row): string => strtolower((string) (((array) $row)['ACTION_CODE'] ?? ((array) $row)['action_code'] ?? '')),
        array_slice($latest, 0, 2)
    );

    expect($codes)->toBe(['tailoring.bills_exported', 'tailoring.bill_printed']);

    // القيمة غير المدعومة تُرفض ولا تكتب شيئاً.
    // An unsupported action is refused and writes nothing.
    $this->postJson("/api/tailoring/bills/{$billNo}/{$year}/activity", ['action' => 'delete'])
        ->assertStatus(422)
        ->assertJsonPath('success', false);
});

// ================================================================
// الفلترة الموسّعة والفرز — القائمة المطوّرة
// Extended filtering and sorting — the upgraded list.
// ================================================================

test('the bill list sorts ascending and descending by the whitelisted fields', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    // كل حقل رقمي/زمني يُفحص اتجاهه فعلياً؛ اسم العميل يُفحص وجوده فقط لأن ترتيب
    // أوراكل على بايتات CP1256 لا يقارن كنصوص UTF-8 في PHP.
    // Every numeric/date field has its direction actually checked; the customer name is
    // only checked for presence because Oracle orders CP1256 bytes, not PHP UTF-8 text.
    $cases = [
        ['bill_no', static fn (array $r): int => (int) $r['bill_no']],
        ['net', static fn (array $r): ?float => isset($r['net']) ? (float) $r['net'] : null],
        ['date', static fn (array $r): string => (string) ($r['raw_date'] ?? '')],
        ['year', static fn (array $r): int => (int) $r['year']],
    ];

    foreach ($cases as [$field, $read]) {
        foreach (['asc', 'desc'] as $dir) {
            $rows = $this->getJson("/api/tailoring/bills?sort={$field}&dir={$dir}&limit=8")
                ->assertOk()
                ->assertJsonPath('success', true)
                ->json('data');

            $values = array_values(array_filter(array_map($read, $rows), static fn ($v): bool => $v !== null && $v !== ''));
            $sorted = $values;
            $dir === 'asc' ? sort($sorted) : rsort($sorted);
            expect($values)->toBe($sorted);
        }
    }

    // الفرز بالاسم يعيد قائمة صالحة بالأسماء نفسها.
    // Sorting by name returns a valid list carrying the same names.
    $this->getJson('/api/tailoring/bills?sort=customer&dir=asc&limit=3')
        ->assertOk()
        ->assertJsonPath('success', true);
});

test('an unknown sort key or direction falls back to the default instead of reaching SQL', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    // قيم غريبة (ومحاولة حقن) تعود إلى الافتراضي: الأحدث أولاً، بلا خطأ SQL.
    // Odd values (and an injection attempt) fall back to the default: newest first, no SQL error.
    $rows = $this->getJson('/api/tailoring/bills?sort=1;DROP TABLE x&dir=sideways&limit=3')
        ->assertOk()
        ->json('data');

    $dates = array_map(static fn (array $row): string => (string) ($row['raw_date'] ?? ''), $rows);
    $sorted = $dates;
    rsort($sorted);
    expect($dates)->toBe($sorted);
});

test('the bill list filters by delivery state, stage, year and bill kind', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $page = $this->getJson('/api/tailoring/bills?limit=1')->json('data');

    if ($page === []) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $bill = $page[0];
    $key = $bill['bill_no'].'/'.$bill['year'];
    $delivery = ((int) ($bill['handing_done'] ?? 0)) !== 0 ? 'delivered' : 'pending';

    // فلتر التسليم يعيد الفاتورة نفسها وكل الصفوف مطابقة للحالة المطلوبة.
    // The delivery filter returns the same bill and every row matches the requested state.
    $rows = $this->getJson("/api/tailoring/bills?delivery={$delivery}&limit=50")
        ->assertOk()->json('data');

    $keys = array_map(static fn (array $r): string => $r['bill_no'].'/'.$r['year'], $rows);
    expect($keys)->toContain($key);

    foreach ($rows as $row) {
        $done = ((int) ($row['handing_done'] ?? 0)) !== 0;
        expect($done)->toBe($delivery === 'delivered');
    }

    // السنة والمرحلة والنوع: كل فلتر يعيد الفاتورة المطابقة ويحصر الصفوف فيها.
    // Year, stage and kind: each filter returns the matching bill and confines rows to it.
    $stage = (int) ($bill['ordsdid'] ?? 0);
    $yearRows = $this->getJson('/api/tailoring/bills?year='.$bill['year'].'&stage='.$stage.'&limit=50')
        ->assertOk()->json('data');

    foreach ($yearRows as $row) {
        expect((int) $row['year'])->toBe((int) $bill['year'])
            ->and((int) $row['ordsdid'])->toBe($stage);
    }

    if (($bill['bill_kind'] ?? null) !== null) {
        $kindRows = $this->getJson('/api/tailoring/bills?bill_kind='.$bill['bill_kind'].'&limit=50')
            ->assertOk()->json('data');

        foreach ($kindRows as $row) {
            expect((int) $row['bill_kind'])->toBe((int) $bill['bill_kind']);
        }
    }
});

test('the payment filter splits paid, partial and unpaid and the parts sum to the whole', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $total = (int) $this->getJson('/api/tailoring/bills?limit=1')->assertOk()->json('meta.total');

    if ($total === 0) {
        test()->markTestSkipped('الواجهة فارغة في هذه البيئة / The view is empty here.');
    }

    $sum = 0;

    foreach (['paid', 'partial', 'unpaid'] as $status) {
        $response = $this->getJson("/api/tailoring/bills?payment={$status}&limit=5")->assertOk();
        $sum += (int) $response->json('meta.total');

        // كل صف في النتيجة يحمل الحالة المطلوبة فعلاً — الفلتر والحمولة متطابقان.
        // Every returned row really carries the requested state — filter and payload agree.
        foreach ($response->json('data') as $row) {
            expect($row['payment_status'])->toBe($status);
        }
    }

    expect($sum)->toBe($total);
});

test('the list money fields and the payment filter are withheld without the grant', function () {
    $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();

    if (! $user) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: لا يوجد مستخدم مدير.');
    }

    Sanctum::actingAs($user, ['*']);

    $resolver = Mockery::mock(PermissionResolver::class);
    $resolver->shouldReceive('canAny')->andReturnTrue();
    $resolver->shouldReceive('can')->andReturnUsing(
        static fn ($user, string $code): bool => $code !== 'tailoring.payments_view'
    );
    app()->instance(PermissionResolver::class, $resolver);

    $response = $this->getJson('/api/tailoring/bills?limit=3')->assertOk();

    foreach ($response->json('data') as $row) {
        // المال لا يصل: لا مدفوع ولا متبقٍ ولا حالة دفع، والاستعجال/الفرع يبقيان.
        // No money arrives: no paid, remaining or payment status; urgency/branch stay.
        expect($row)->not->toHaveKey('paid')
            ->and($row)->not->toHaveKey('remaining')
            ->and($row)->not->toHaveKey('payment_status')
            ->and($row)->toHaveKey('urgent')
            ->and($row)->toHaveKey('branch_no');
    }

    // فلتر الدفع يُتجاهل بلا صلاحية: العدد الكلي لا يتغير.
    // The payment filter is ignored without the grant: the total stays unchanged.
    $plain = (int) $this->getJson('/api/tailoring/bills?limit=1')->json('meta.total');
    $filtered = (int) $this->getJson('/api/tailoring/bills?payment=paid&limit=1')->json('meta.total');
    expect($filtered)->toBe($plain);
});

test('the urgent and branch filters read the single bill row', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $urgentRows = $this->getJson('/api/tailoring/bills?urgent=1&limit=10')
        ->assertOk()->json('data');

    foreach ($urgentRows as $row) {
        expect((int) $row['urgent'])->toBe(1);
    }

    $facets = $this->getJson('/api/tailoring/bills/filters')->assertOk()->json('data');
    $branches = $facets['branches'] ?? [];

    if ($branches === []) {
        return; // لا فروع معبأة في هذه البيئة / no branches populated here
    }

    $branchRows = $this->getJson('/api/tailoring/bills?branch='.$branches[0].'&limit=10')
        ->assertOk()->json('data');

    foreach ($branchRows as $row) {
        expect((int) $row['branch_no'])->toBe((int) $branches[0]);
    }
});

test('the filter options endpoint serves distinct kinds, years and branches', function () {
    Sanctum::actingAs(tailoringAdminUser(), ['*']);

    $response = $this->getJson('/api/tailoring/bills/filters');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'data' => ['bill_kinds', 'years', 'branches'],
        ]);

    $data = $response->json('data');

    // السنوات تنازلية ومميزة، والأنواع أكواد رقمية كما هي في القاعدة.
    // Years are descending and distinct; kinds are numeric codes exactly as stored.
    $years = $data['years'];
    $sorted = $years;
    rsort($sorted);
    expect($years)->toBe($sorted)
        ->and($years)->toBe(array_values(array_unique($years)));

    foreach ($data['bill_kinds'] as $kind) {
        expect($kind)->toBeInt();
    }
});
