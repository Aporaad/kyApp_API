<?php

/**
 * اختبارات قسم «التحويل بين القصاصين» — الرقابة والغلاف وتحقق الإدخال
 * Cut-transfer section tests — permission gates, envelope shape and payload validation.
 *
 * نفس فلسفة `ProductionCutDeliveryTest`: الرقابتان تسبقان المتحكم، فتُغطى المسارات الجديدة
 * بالرفض دون لمس صفوف الإرث. القراءة الحيّة تعاد من نقطة التوزيع الموسّعة، والكتابة تُغطى
 * بفروع رفضها فقط (422) — لا يوجد أي إرسال كاتب هنا إطلاقاً.
 * Same philosophy as ProductionCutDeliveryTest: the two gates run ahead of the controller,
 * so the new routes are covered by refusal without touching legacy rows. The live read comes
 * from the extended distributed endpoint, and the write is covered by its refusal branches
 * (422) only — no write verb is ever exercised here.
 */

use App\Models\User;
use App\Support\PermissionResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * مستخدم مدير من أوراكل الحيّة — لقراءة شكل الغلاف (يتخطّى إن غاب الاتصال)
 * A live-Oracle admin for envelope-shape reads; skipped when the connection is missing.
 */
function cutTransferAdminUser(): User
{
    try {
        $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();
    } catch (Throwable $e) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: '.$e->getMessage());

        return new User;
    }

    if (! $user) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: لا يوجد مستخدم مدير.');

        return new User;
    }

    return $user;
}

/**
 * مستخدم عادي بلا أي منحة — اصطناعي في الذاكرة، فلا يحتاج قاعدة، ويُنتج 403 مسمّى
 * A synthetic grant-less non-admin — no database needed, and it yields the named 403.
 */
function cutTransferUngrantedUser(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999998);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

/**
 * عزل قرار الحارس عن Oracle لاختبارات القبول والرفض — لا يبدل منطق التطبيق.
 * Isolate the guard decision from Oracle in allow/deny tests; application behavior is unchanged.
 */
function cutTransferStubPermissionResolver(bool $allowed): void
{
    $resolver = Mockery::mock(PermissionResolver::class);
    $resolver->shouldReceive('canAny')->andReturn($allowed);
    app()->instance(PermissionResolver::class, $resolver);
}

// ─────────────────────────────────────────────────────────
// بلا جلسة: مسار التحويل يرد 401 قبل أي فحص صلاحية أو قراءة إرث
// Unauthenticated: the transfer route answers 401 ahead of any permission check.
// ─────────────────────────────────────────────────────────
test('the cut-transfer route requires a session', function () {
    $this->postJson('/api/production/cut-transfer/transfer', [
        'ohdid' => 1,
        'new_cutter_no' => 1,
        'reason' => 'تجربة',
    ])->assertStatus(401);
});

test('shared cutter reads allow either delivery-view or transfer-view permission', function () {
    $paths = [
        '/api/production/cut-delivery/cutters',
        '/api/production/cut-delivery/distributed',
        '/api/production/cut-delivery/reports/det',
        '/api/production/cut-delivery/reports/un',
        '/api/production/cut-delivery/reports/qty',
    ];

    foreach ($paths as $path) {
        $route = app('router')->getRoutes()->match(Request::create($path, 'GET'));

        expect($route->gatherMiddleware())
            ->toContain('permission:prod_to_cut.view,prod_cut_transfer.view');
    }
});

// ─────────────────────────────────────────────────────────
// بلا منحة `prod_cut_transfer.transfer`: رفض مسمّى بالصلاحية
// Without `prod_cut_transfer.transfer`: a named 403 refusal.
// ─────────────────────────────────────────────────────────
test('an ungranted caller is refused on the cut-transfer route', function () {
    Sanctum::actingAs(cutTransferUngrantedUser(), ['*']);
    cutTransferStubPermissionResolver(false);

    $response = $this->postJson('/api/production/cut-transfer/transfer', [
        'ohdid' => 1,
        'new_cutter_no' => 1,
        'reason' => 'تجربة',
    ]);

    $response->assertStatus(403);
    expect($response->json('message'))->toContain('prod_cut_transfer.transfer');
});

// ─────────────────────────────────────────────────────────
// تحقق الإدخال: حقل مفقود أو سبب أطول من 100 ⇒ 422 قبل أي استعلام إرث
// Payload validation: a missing field or a reason over 100 chars ⇒ 422 before any legacy query.
// ─────────────────────────────────────────────────────────
test('the transfer payload is validated before any legacy query', function () {
    $user = new User;
    $user->setAttribute('USER_ID', 999996);
    $user->setAttribute('IS_ADMIN', 1);
    $user->setAttribute('IS_ACTIVATED', 1);
    Sanctum::actingAs($user, ['*']);
    cutTransferStubPermissionResolver(true);

    $this->postJson('/api/production/cut-transfer/transfer', [
        'new_cutter_no' => 1,
        'reason' => 'تجربة',
    ])->assertStatus(422);

    $this->postJson('/api/production/cut-transfer/transfer', [
        'ohdid' => 1,
        'reason' => 'تجربة',
    ])->assertStatus(422);

    $this->postJson('/api/production/cut-transfer/transfer', [
        'ohdid' => 1,
        'new_cutter_no' => 1,
    ])->assertStatus(422);

    $this->postJson('/api/production/cut-transfer/transfer', [
        'ohdid' => 1,
        'new_cutter_no' => 1,
        'reason' => str_repeat('س', 101),
    ])->assertStatus(422);
});

// ─────────────────────────────────────────────────────────
// قراءة حيّة: نقطة التوزيع الموسّعة تعيد حقول الجدول الجديد كاملة
// Live read: the extended distributed endpoint carries the new table's fields.
// ─────────────────────────────────────────────────────────
test('the distributed fabrics endpoint carries the transfer-table fields', function () {
    Sanctum::actingAs(cutTransferAdminUser(), ['*']);

    $distributed = $this->getJson('/api/production/cut-delivery/distributed?cutter_no=999999')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    expect($distributed->json('data'))->toBeArray()->toBeEmpty();

    // قصاص له أقمشة فعلية — التحقق من الحقول الجديدة إن وُجدت صفوف (قراءة فقط)
    // A cutter with real fabrics — assert the new fields when rows exist (read-only).
    try {
        $firstCutter = (array) DB::connection('oracle')->selectOne(
            'SELECT CUTTER_NO FROM (
                SELECT mc.CUTTER_NO1 AS CUTTER_NO, COUNT(*) AS C
                  FROM ACCOUNTS.MULTI_CLOTHS mc
                 WHERE mc.ORDSDID = 2 AND NVL(mc.F_CANCEL, 0) = 0
                 GROUP BY mc.CUTTER_NO1
                 ORDER BY COUNT(*) DESC
             ) WHERE ROWNUM = 1'
        );
    } catch (Throwable $e) {
        test()->markTestSkipped('اختبار يتطلب قراءة قاعدة oracle الحية: '.$e->getMessage());

        return;
    }

    $cutterNo = $firstCutter === null ? null : ($firstCutter['CUTTER_NO'] ?? $firstCutter['cutter_no'] ?? null);

    if ($cutterNo === null || (int) $cutterNo <= 0) {
        test()->markTestSkipped('لا توجد أقمشة موزعة في أوراكل الحية للتحقق من الحقول.');

        return;
    }

    $rows = $this->getJson('/api/production/cut-delivery/distributed?cutter_no='.(int) $cutterNo)
        ->assertStatus(200)
        ->assertJsonPath('success', true)
        ->json('data');

    $row = $rows[0] ?? null;

    if ($row !== null) {
        expect(array_change_key_case((array) $row, CASE_UPPER))
            ->toHaveKeys([
                'OHDID', 'BILL_NO', 'YEAR', 'MANUAL_BILL_NO', 'CLOTHS_COLOR',
                'BENEFICIARY_NAME', 'CUSTOMER_GROUP_ID',
            ]);
    }
});
