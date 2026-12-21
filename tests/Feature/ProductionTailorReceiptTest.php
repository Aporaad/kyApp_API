<?php

/**
 * اختبارات قسم «الاستلام من الخياط» — الرقابة والتحقق والغلاف
 * Tailor-receipt section tests — permission gates, payload validation and envelope shape.
 *
 * الرقابتان تسبقان المتحكم، والكتابة تُغطّى بفروع رفضها (422/403) فقط قبل أي INSERT.
 * Both gates run ahead of the controller; writes are covered only by refusal branches
 * (422/403) that return before any INSERT.
 */

use App\Models\User;
use App\Support\PermissionResolver;
use Laravel\Sanctum\Sanctum;

function tailorReceiptAdminUser(): User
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

function tailorReceiptUngrantedUser(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999992);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

function tailorReceiptStubPermissionResolver(bool $allowed): void
{
    $resolver = Mockery::mock(PermissionResolver::class);
    $resolver->shouldReceive('canAny')->andReturn($allowed);
    app()->instance(PermissionResolver::class, $resolver);
}

test('every tailor-receipt route requires a session', function () {
    $paths = [
        ['get', '/api/production/tailor-receipt/tailors'],
        ['get', '/api/production/tailor-receipt/invoices'],
        ['get', '/api/production/tailor-receipt/received?tailor_no=1'],
        ['get', '/api/production/tailor-receipt/reports/det?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/qty?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/qty-one?tailor_no=1&from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/done?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/un?to=31/01/2026'],
        ['post', '/api/production/tailor-receipt/receive'],
        ['post', '/api/production/tailor-receipt/undo'],
    ];

    foreach ($paths as [$verb, $path]) {
        $this->json($verb, $path)->assertStatus(401);
    }
});

test('an ungranted caller is refused on the tailor-receipt view routes', function () {
    Sanctum::actingAs(tailorReceiptUngrantedUser(), ['*']);

    $paths = [
        ['get', '/api/production/tailor-receipt/tailors'],
        ['get', '/api/production/tailor-receipt/invoices'],
        ['get', '/api/production/tailor-receipt/received?tailor_no=1'],
        ['get', '/api/production/tailor-receipt/reports/det?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/qty?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/qty-one?tailor_no=1&from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/done?from=01/01/2026&to=31/01/2026'],
        ['get', '/api/production/tailor-receipt/reports/un?to=31/01/2026'],
    ];

    foreach ($paths as [$verb, $path]) {
        $response = $this->json($verb, $path);
        $response->assertStatus(403);
        expect($response->json('message'))->toContain('prod_from_tailor.view');
    }
});

test('an ungranted caller is refused on tailor-receipt receive and undo', function () {
    Sanctum::actingAs(tailorReceiptUngrantedUser(), ['*']);

    $receive = $this->postJson('/api/production/tailor-receipt/receive', []);
    $receive->assertStatus(403);
    expect($receive->json('message'))->toContain('prod_from_tailor.receive');

    $undo = $this->postJson('/api/production/tailor-receipt/undo', []);
    $undo->assertStatus(403);
    expect($undo->json('message'))->toContain('prod_from_tailor.undo');
});

test('the receipt payload is validated before any legacy query', function () {
    $user = new User;
    $user->setAttribute('USER_ID', 999993);
    $user->setAttribute('IS_ADMIN', 1);
    $user->setAttribute('IS_ACTIVATED', 1);
    Sanctum::actingAs($user, ['*']);
    tailorReceiptStubPermissionResolver(true);

    // رقم الخياط مفقود
    $this->postJson('/api/production/tailor-receipt/receive', [
        'date' => '2026-12-20',
        'items' => [['ohid' => 1]],
    ])->assertStatus(422);

    // التاريخ مفقود
    $this->postJson('/api/production/tailor-receipt/receive', [
        'tailor_no' => 1,
        'items' => [['ohid' => 1]],
    ])->assertStatus(422);

    // التاريخ بصيغة خاطئة
    $this->postJson('/api/production/tailor-receipt/receive', [
        'tailor_no' => 1,
        'date' => '20/12/2026',
        'items' => [['ohid' => 1]],
    ])->assertStatus(422);

    // البنود مفقودة
    $this->postJson('/api/production/tailor-receipt/receive', [
        'tailor_no' => 1,
        'date' => '2026-12-20',
    ])->assertStatus(422);

    // البنود فارغة
    $this->postJson('/api/production/tailor-receipt/receive', [
        'tailor_no' => 1,
        'date' => '2026-12-20',
        'items' => [],
    ])->assertStatus(422);

    // التراجع بلا بنود
    $this->postJson('/api/production/tailor-receipt/undo', [])->assertStatus(422);
});

test('tailor-receipt report dates must be DD/MM/YYYY', function () {
    Sanctum::actingAs(tailorReceiptAdminUser(), ['*']);

    $paths = [
        '/api/production/tailor-receipt/reports/det?from=2026-01-01&to=31/01/2026',
        '/api/production/tailor-receipt/reports/qty?from=01/01/2026&to=',
        '/api/production/tailor-receipt/reports/un?to=nope',
        '/api/production/tailor-receipt/reports/done?from=01/01/2026',
    ];

    foreach ($paths as $path) {
        $this->getJson($path)->assertStatus(422);
    }
});

test('the tailor receipt reads answer the unified envelope', function () {
    Sanctum::actingAs(tailorReceiptAdminUser(), ['*']);

    $tailors = $this->getJson('/api/production/tailor-receipt/tailors')
        ->assertStatus(200)
        ->assertJsonPath('success', true);
    expect($tailors->json('data'))->toBeArray();

    $first = $tailors->json('data.0');
    if ($first !== null) {
        expect(array_change_key_case((array) $first, CASE_UPPER))
            ->toHaveKeys(['TAILOR_NO', 'TAILOR_NAME']);
    }

    $det = $this->getJson('/api/production/tailor-receipt/reports/det?from=01/01/2026&to=31/12/2030')
        ->assertStatus(200)
        ->assertJsonPath('success', true);
    expect($det->json('data'))->toBeArray();

    $row = $det->json('data.0');
    if ($row !== null) {
        expect(array_change_key_case((array) $row, CASE_UPPER))
            ->toHaveKeys(['OHDID', 'OHID', 'TAILOR_NO1', 'TAILOR_NAME', 'DDATE', 'QTY']);
    }

    $received = $this->getJson('/api/production/tailor-receipt/received?tailor_no=999999')
        ->assertStatus(200)
        ->assertJsonPath('success', true);
    expect($received->json('data'))->toBeArray()->toBeEmpty();
});
