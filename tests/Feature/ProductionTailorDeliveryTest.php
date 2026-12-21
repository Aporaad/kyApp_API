<?php

/**
 * اختبارات قسم «التسليم إلى الخياط» — الرقابة والغلاف وتقارير الخياطين
 * Tailor-delivery section tests — permission gates, envelope shape, and tailor reports.
 *
 * نفس فلسفة ProductionCutDeliveryTest: الرقابتان تسبقان المتحكم، والقراءات الحيّة تُغطى
 * بأوراكل الحيّة وتُتخطّى بأدب إن غابت. لا يوجد أي إرسال كاتب هنا إطلاقاً.
 * Same philosophy as ProductionCutDeliveryTest: both gates run ahead of the controller,
 * live reads use the live Oracle and skip politely when absent. No write verb is exercised.
 */

use App\Models\User;
use Laravel\Sanctum\Sanctum;

function tailorDeliveryAdminUser(): User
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

function tailorDeliveryUngrantedUser(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999991);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

test('every tailor-delivery route requires a session', function () {
    $paths = [
        ['get', '/api/production/tailor-delivery/tailors'],
        ['get', '/api/production/tailor-delivery/invoices'],
        ['get', '/api/production/tailor-delivery/reports/det?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-delivery/reports/un?to=31/01/2026'],
        ['get', '/api/production/tailor-delivery/reports/qty?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-delivery/distributed?tailor_no=1'],
        ['post', '/api/production/tailor-delivery/deliver'],
        ['post', '/api/production/tailor-delivery/undo'],
        ['post', '/api/production/tailor-delivery/1/2026/printed'],
    ];

    foreach ($paths as [$verb, $path]) {
        $this->json($verb, $path)->assertStatus(401);
    }
});

test('an ungranted caller is refused on the tailor-delivery view routes', function () {
    Sanctum::actingAs(tailorDeliveryUngrantedUser(), ['*']);

    $paths = [
        ['get', '/api/production/tailor-delivery/tailors'],
        ['get', '/api/production/tailor-delivery/invoices'],
        ['get', '/api/production/tailor-delivery/reports/det?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-delivery/reports/un?to=31/01/2026'],
        ['get', '/api/production/tailor-delivery/reports/qty?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-delivery/distributed?tailor_no=1'],
    ];

    foreach ($paths as [$verb, $path]) {
        $response = $this->json($verb, $path);
        $response->assertStatus(403);
        expect($response->json('message'))->toContain('prod_to_tailor.view');
    }
});

test('an ungranted caller is refused on tailor-delivery deliver and undo', function () {
    Sanctum::actingAs(tailorDeliveryUngrantedUser(), ['*']);

    $deliver = $this->postJson('/api/production/tailor-delivery/deliver', []);
    $deliver->assertStatus(403);
    expect($deliver->json('message'))->toContain('prod_to_tailor.deliver');

    $undo = $this->postJson('/api/production/tailor-delivery/undo', []);
    $undo->assertStatus(403);
    expect($undo->json('message'))->toContain('prod_to_tailor.undo');
});

test('tailor-delivery report dates must be DD/MM/YYYY', function () {
    Sanctum::actingAs(tailorDeliveryAdminUser(), ['*']);

    $paths = [
        '/api/production/tailor-delivery/reports/det?from=2026-01-01&to=31/01/2026',
        '/api/production/tailor-delivery/reports/det?from=01/01/2026&to=',
        '/api/production/tailor-delivery/reports/un?to=nope',
        '/api/production/tailor-delivery/reports/qty?from=01/01/2026',
    ];

    foreach ($paths as $path) {
        $this->getJson($path)->assertStatus(422);
    }
});

test('the tailor delivery reports and distributed fabrics answer the unified envelope', function () {
    Sanctum::actingAs(tailorDeliveryAdminUser(), ['*']);

    $det = $this->getJson('/api/production/tailor-delivery/reports/det?from=01/01/2026&to=31/12/2030')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    expect($det->json('data'))->toBeArray();
    $row = $det->json('data.0');
    if ($row !== null) {
        expect(array_change_key_case((array) $row, CASE_UPPER))
            ->toHaveKeys(['OHDID', 'OHID', 'TAILOR_NO1', 'TAILOR_NAME', 'DDATE', 'QTY']);
    }

    $qty = $this->getJson('/api/production/tailor-delivery/reports/qty?from=01/01/2026&to=31/12/2030')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    $qtyRow = $qty->json('data.0');
    if ($qtyRow !== null) {
        expect(array_change_key_case((array) $qtyRow, CASE_UPPER))
            ->toHaveKeys(['TAILOR_NO', 'TAILOR_NAME', 'DDATE', 'STYLE_NAME', 'SQTY']);
    }

    $distributed = $this->getJson('/api/production/tailor-delivery/distributed?tailor_no=999999')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    expect($distributed->json('data'))->toBeArray()->toBeEmpty();
});

test('recording a print for an unknown tailor bill answers 404', function () {
    Sanctum::actingAs(tailorDeliveryAdminUser(), ['*']);

    $this->postJson('/api/production/tailor-delivery/999999999/1900/printed')
        ->assertStatus(404);
});
