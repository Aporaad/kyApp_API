<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * مجموعات واتساب — قراءة ورفض فقط دون أي كتابة على القاعدة الحية
 * WhatsApp groups — read and refusal paths only, no writes to the live schema.
 */
function whatsappGroupsAdmin(): User
{
    $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();

    if (! $user) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: لا يوجد مستخدم مدير.');

        return new User;
    }

    return $user;
}

function whatsappGroupsUngranted(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999998);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

test('group routes require a session', function () {
    $this->getJson('/api/whatsapp/groups')->assertUnauthorized();
    $this->postJson('/api/whatsapp/groups')->assertUnauthorized();
    $this->postJson('/api/whatsapp/groups/1/toggle')->assertUnauthorized();
});

test('group routes refuse a caller without whatsapp grants', function () {
    Sanctum::actingAs(whatsappGroupsUngranted(), ['*']);

    $this->getJson('/api/whatsapp/groups')
        ->assertForbidden()
        ->assertJsonPath('errors.permission', ['whatsapp.view']);

    $this->postJson('/api/whatsapp/groups', ['g_name' => 'x', 'g_number' => '123'])
        ->assertForbidden()
        ->assertJsonPath('errors.permission', ['whatsapp.create']);
});

test('the group list answers the shared envelope with group fields', function () {
    Sanctum::actingAs(whatsappGroupsAdmin(), ['*']);

    $response = $this->getJson('/api/whatsapp/groups');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'data' => ['*' => ['seq', 'code', 'g_name', 'g_number', 'note', 'is_active']],
            'meta' => ['total', 'page', 'limit', 'pages'],
        ]);

    $this->getJson('/api/whatsapp/groups?sort=password')->assertStatus(422);
});

test('group validation and refusal branches return before writing', function () {
    Sanctum::actingAs(whatsappGroupsAdmin(), ['*']);

    $this->postJson('/api/whatsapp/groups', [])->assertStatus(422);

    $this->postJson('/api/whatsapp/groups', ['g_name' => 'x', 'g_number' => 'bad id'])
        ->assertStatus(422);

    // خلط الأرقام والمجموعات مرفوض / Mixing numbers and groups is refused.
    $this->postJson('/api/whatsapp/messages', [
        'msg_text' => 'x',
        'mobile_no' => '967711507016',
        'group_ids' => [1],
    ])->assertStatus(422);

    // المجموعات لقناة واتساب فقط / Groups are for WhatsApp only.
    $this->postJson('/api/sms/messages', [
        'msg_text' => 'x',
        'group_ids' => [1],
    ])->assertStatus(422);

    $this->putJson('/api/whatsapp/groups/987654321', ['g_name' => 'x', 'g_number' => '123'])
        ->assertNotFound();
    $this->deleteJson('/api/whatsapp/groups/987654321')->assertNotFound();
    $this->postJson('/api/whatsapp/groups/987654321/toggle')->assertNotFound();
});

test('the message log exposes group fields and accepts the destination filter', function () {
    Sanctum::actingAs(whatsappGroupsAdmin(), ['*']);

    $response = $this->getJson('/api/whatsapp/messages?limit=5&destination=all');
    $response->assertOk();

    foreach ($response->json('data') as $row) {
        expect($row)->toHaveKeys(['is_group', 'group_id', 'group_name']);
    }

    $this->getJson('/api/whatsapp/messages?destination=groups')->assertStatus(422);
    $this->getJson('/api/whatsapp/messages?destination=group')->assertOk();
});
