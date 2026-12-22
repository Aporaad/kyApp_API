<?php

use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\PermissionCatalog;
use App\Support\SequenceGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * إعدادات خدمة واتساب — قراءة ورفض فقط دون أي كتابة على القاعدة الحية
 * WhatsApp service settings — read and refusal paths only, no writes to the live schema.
 */
function whatsappConfigAdmin(): User
{
    $user = User::query()->where('IS_ADMIN', 1)->where('IS_ACTIVATED', 1)->first();

    if (! $user) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: لا يوجد مستخدم مدير.');

        return new User;
    }

    return $user;
}

function whatsappConfigUngranted(): User
{
    $user = new User;
    $user->setAttribute('USER_ID', 999997);
    $user->setAttribute('IS_ADMIN', 0);
    $user->setAttribute('IS_ACTIVATED', 1);

    return $user;
}

/**
 * تعطيل تسجيل النشاط في اختبارات الرفض كي تبقى قراءة فقط على القاعدة الحية
 * Silence the activity logger in refusal tests so they stay read-only on the live schema.
 */
function whatsappConfigSilenceActivity(): void
{
    $logger = new class(app(SequenceGuard::class)) extends ActivityLogger
    {
        public function record(string $actionCode, array $context = [], ?Request $request = null): void {}
    };

    app()->instance(ActivityLogger::class, $logger);
}

test('whatsapp config routes require a session', function () {
    $this->getJson('/api/whatsapp/config')->assertUnauthorized();
    $this->putJson('/api/whatsapp/config', ['changes' => ['BATCH_SIZE' => 20]])->assertUnauthorized();
});

test('whatsapp config routes refuse a caller without the settings grant', function () {
    Sanctum::actingAs(whatsappConfigUngranted(), ['*']);

    $this->getJson('/api/whatsapp/config')
        ->assertForbidden()
        ->assertJsonPath('errors.permission', ['whatsapp.settings_manage']);

    $this->putJson('/api/whatsapp/config', ['changes' => ['BATCH_SIZE' => 20]])
        ->assertForbidden()
        ->assertJsonPath('errors.permission', ['whatsapp.settings_manage']);
});

test('whatsapp.settings_manage is part of the catalog', function () {
    expect(PermissionCatalog::knows('whatsapp.settings_manage'))->toBeTrue()
        ->and(PermissionCatalog::arabicName('whatsapp.settings_manage'))->toBe('إدارة إعدادات خدمة واتساب');
});

test('the config read answers the 14 known keys with bounds and labels', function () {
    Sanctum::actingAs(whatsappConfigAdmin(), ['*']);

    $response = $this->getJson('/api/whatsapp/config');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'data' => [
                'keys' => ['*' => [
                    'key', 'value', 'type', 'label_ar', 'description_ar', 'min', 'max', 'note', 'updated_at',
                ]],
                'updated_at',
            ],
        ]);

    $keys = collect($response->json('data.keys'))->pluck('key')->all();

    expect($keys)->toHaveCount(14)
        ->and($keys)->toContain('BATCH_SIZE', 'WELCOME_ENABLED', 'CONTACT_CACHE_DAYS');
});

test('invalid config changes are refused before writing anything', function () {
    whatsappConfigSilenceActivity();
    Sanctum::actingAs(whatsappConfigAdmin(), ['*']);

    $before = DB::connection('oracle')->select('SELECT CKEY, CVAL FROM ACCOUNTS.W_MSG_CONFIG ORDER BY CKEY');

    $this->putJson('/api/whatsapp/config', ['changes' => []])
        ->assertStatus(422);

    $this->putJson('/api/whatsapp/config', ['changes' => ['NO_SUCH_KEY' => 1]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('changes.NO_SUCH_KEY');

    $this->putJson('/api/whatsapp/config', ['changes' => ['BATCH_SIZE' => 999]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('changes.BATCH_SIZE');

    $this->putJson('/api/whatsapp/config', ['changes' => ['BATCH_SIZE' => 'abc']])
        ->assertStatus(422)
        ->assertJsonValidationErrors('changes.BATCH_SIZE');

    $this->putJson('/api/whatsapp/config', ['changes' => ['REQUEST_ID_ENABLED' => 'maybe']])
        ->assertStatus(422)
        ->assertJsonValidationErrors('changes.REQUEST_ID_ENABLED');

    $after = DB::connection('oracle')->select('SELECT CKEY, CVAL FROM ACCOUNTS.W_MSG_CONFIG ORDER BY CKEY');

    expect($after)->toEqual($before);
});
