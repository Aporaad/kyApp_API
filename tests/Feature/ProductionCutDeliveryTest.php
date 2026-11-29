<?php

/**
 * اختبارات قسم «التسليم إلى القص» — الرقابة والغلاف وتقارير القصاصين
 * Cut-delivery section tests — permission gates, envelope shape, and cutter reports.
 *
 * الفلسفة نفسها الموروثة عن `BusinessRoutesSealedTest`: الرقابتان تسبقان المتحكم، فتُغطى
 * المسارات الجديدة بالرفض دون لمس صفوف الإرث. القراءات الحيّة (التقارير والتوزيع) تُغطى
 * بأوراكل الحيّة وتُتخطّى بأدب إن غاب الاتصال. لا يوجد أي إرسال كاتب هنا إطلاقاً.
 * Same philosophy inherited from BusinessRoutesSealedTest: the two gates run ahead of the
 * controller, so the new routes are covered by refusal without touching legacy rows. The
 * live reads (reports + distributed fabrics) use the live Oracle and politely skip if absent.
 * No write verb is ever exercised here.
 */

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * مستخدم مدير من أوراكل الحيّة — لقراءة شكل الغلاف (يتخطّى إن غاب الاتصال)
 * A live-Oracle admin for envelope-shape reads; skipped when the connection is missing.
 */
function cutDeliveryAdminUser(): User
{
    $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();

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
function cutDeliveryUngrantedUser(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999997);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

// ─────────────────────────────────────────────────────────
// بلا جلسة: كل المسارات الجديدة تُردّ 401 قبل أي فحص صلاحية أو قراءة إرث
// Unauthenticated: every new route answers 401 ahead of any permission check or legacy read.
// ─────────────────────────────────────────────────────────
test('every cut-delivery report route requires a session', function () {
    $paths = [
        ['get', '/api/production/cut-delivery/reports/det?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/cut-delivery/reports/un?to=31/01/2026'],
        ['get', '/api/production/cut-delivery/reports/qty?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/cut-delivery/distributed?cutter_no=1'],
        ['post', '/api/production/cut-delivery/1/2026/printed'],
    ];

    foreach ($paths as [$verb, $path]) {
        $this->json($verb, $path)->assertStatus(401);
    }
});

// ─────────────────────────────────────────────────────────
// بلا منحة `prod_to_cut.view`: رفض مسمّى بالصلاحية لكل مسار جديد
// Without `prod_to_cut.view`: a named 403 refusal on every new route.
// ─────────────────────────────────────────────────────────
test('an ungranted caller is refused on the new cut-delivery routes', function () {
    Sanctum::actingAs(cutDeliveryUngrantedUser(), ['*']);

    $paths = [
        ['get', '/api/production/cut-delivery/reports/det?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/cut-delivery/reports/un?to=31/01/2026'],
        ['get', '/api/production/cut-delivery/reports/qty?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/cut-delivery/distributed?cutter_no=1'],
        ['post', '/api/production/cut-delivery/1/2026/printed'],
    ];

    foreach ($paths as [$verb, $path]) {
        $response = $this->json($verb, $path);
        $response->assertStatus(403);
        expect($response->json('message'))->toContain('prod_to_cut.view');
    }
});

// ─────────────────────────────────────────────────────────
// تحقق التواريخ: صيغة خاطئة ⇒ 422 قبل أي استعلام إرث
// Date validation: a bad format ⇒ 422 before any legacy query.
// ─────────────────────────────────────────────────────────
test('report dates must be DD/MM/YYYY', function () {
    Sanctum::actingAs(cutDeliveryAdminUser(), ['*']);

    $paths = [
        '/api/production/cut-delivery/reports/det?from=2026-01-01&to=31/01/2026',
        '/api/production/cut-delivery/reports/det?from=01/01/2026&to=',
        '/api/production/cut-delivery/reports/un?to=nope',
        '/api/production/cut-delivery/reports/qty?from=01/01/2026',
    ];

    foreach ($paths as $path) {
        $this->getJson($path)->assertStatus(422);
    }
});

// ─────────────────────────────────────────────────────────
// قراءة حيّة: الغلاف الموحّد وشكل صفوف التقارير والتوزيع
// Live reads: the unified envelope and the report/distributed row shape.
// ─────────────────────────────────────────────────────────
test('the cutter reports and distributed fabrics answer the unified envelope', function () {
    Sanctum::actingAs(cutDeliveryAdminUser(), ['*']);

    $det = $this->getJson('/api/production/cut-delivery/reports/det?from=01/01/2026&to=31/12/2030')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    expect($det->json('data'))->toBeArray();
    $row = $det->json('data.0');
    if ($row !== null) {
        // حالة أعمدة أوراكل غير موثوقة — مقارنة بلا حساس للحالة كقراءة العميل ثنائية الحالة
        // Oracle column case is unreliable — compare case-insensitively like the client.
        expect(array_change_key_case((array) $row, CASE_UPPER))
            ->toHaveKeys(['OHDID', 'OHID', 'CUTTER_NO1', 'CUTTER_NAME', 'DDATE', 'QTY']);
    }

    $qty = $this->getJson('/api/production/cut-delivery/reports/qty?from=01/01/2026&to=31/12/2030')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    $qtyRow = $qty->json('data.0');
    if ($qtyRow !== null) {
        expect(array_change_key_case((array) $qtyRow, CASE_UPPER))
            ->toHaveKeys(['CUTTER_NO', 'CUTTER_NAME', 'DDATE', 'STYLE_NAME', 'SQTY']);
    }

    $distributed = $this->getJson('/api/production/cut-delivery/distributed?cutter_no=999999')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    expect($distributed->json('data'))->toBeArray()->toBeEmpty();
});

// ─────────────────────────────────────────────────────────
// تسجيل الطباعة لفاتورة غير موجودة ⇒ 404 قبل أي كتابة
// Recording a print for an unknown bill ⇒ 404 before any write.
// ─────────────────────────────────────────────────────────
test('recording a print for an unknown bill answers 404', function () {
    Sanctum::actingAs(cutDeliveryAdminUser(), ['*']);

    $this->postJson('/api/production/cut-delivery/999999999/1900/printed')
        ->assertStatus(404);
});
