<?php

/**
 * اختبارات قسم «التحويل بين الخياطين» — الرقابة وتحقق الإدخال
 * Tailor-transfer section tests — permission gates and payload validation.
 *
 * نفس فلسفة ProductionCutTransferTest: لا يوجد أي إرسال كاتب ناجح هنا إطلاقاً.
 * Same philosophy as ProductionCutTransferTest: no successful write is ever exercised.
 */

use App\Models\User;
use App\Support\PermissionResolver;
use Laravel\Sanctum\Sanctum;

function tailorTransferUngrantedUser(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999994);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

function tailorTransferStubPermissionResolver(bool $allowed): void
{
    $resolver = Mockery::mock(PermissionResolver::class);
    $resolver->shouldReceive('canAny')->andReturn($allowed);
    app()->instance(PermissionResolver::class, $resolver);
}

test('the tailor-transfer route requires a session', function () {
    $this->postJson('/api/production/tailor-transfer/transfer', [
        'ohdid' => 1,
        'new_tailor_no' => 1,
        'reason' => 'تجربة',
    ])->assertStatus(401);
});

test('an ungranted caller is refused on the tailor-transfer route', function () {
    Sanctum::actingAs(tailorTransferUngrantedUser(), ['*']);
    tailorTransferStubPermissionResolver(false);

    $response = $this->postJson('/api/production/tailor-transfer/transfer', [
        'ohdid' => 1,
        'new_tailor_no' => 1,
        'reason' => 'تجربة',
    ]);

    $response->assertStatus(403);
    expect($response->json('message'))->toContain('prod_tailor_transfer.transfer');
});

test('the transfer payload is validated before any legacy query', function () {
    $user = new User;
    $user->setAttribute('USER_ID', 999995);
    $user->setAttribute('IS_ADMIN', 1);
    $user->setAttribute('IS_ACTIVATED', 1);
    Sanctum::actingAs($user, ['*']);
    tailorTransferStubPermissionResolver(true);

    $this->postJson('/api/production/tailor-transfer/transfer', [
        'new_tailor_no' => 1,
        'reason' => 'تجربة',
    ])->assertStatus(422);

    $this->postJson('/api/production/tailor-transfer/transfer', [
        'ohdid' => 1,
        'reason' => 'تجربة',
    ])->assertStatus(422);

    $this->postJson('/api/production/tailor-transfer/transfer', [
        'ohdid' => 1,
        'new_tailor_no' => 1,
    ])->assertStatus(422);

    $this->postJson('/api/production/tailor-transfer/transfer', [
        'ohdid' => 1,
        'new_tailor_no' => 1,
        'reason' => str_repeat('س', 101),
    ])->assertStatus(422);
});
