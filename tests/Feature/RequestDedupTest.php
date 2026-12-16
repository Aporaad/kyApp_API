<?php

use App\Support\ActivityLogger;
use App\Support\ArabicEncoding;
use App\Support\RequestDedup;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * اختبارات طبقة التعرّف على الطلب المكرر (Idempotency) على APP_USER_ACTIVITY
 * Request-dedup (idempotency) layer tests against APP_USER_ACTIVITY.
 *
 * الكتابة مقصورة على `APP_USER_ACTIVITY` حصراً — لا صف واحد في جداول الإرث (سياسة §8).
 * كل صف اختباري يُحذف في النهاية بمعرّفاته الفريدة الخاصة بالتشغيل.
 * Writes are confined to `APP_USER_ACTIVITY` alone — not a single legacy row. Every test
 * row is deleted afterwards by its own run-unique request ids.
 */
function dedupOracleAlive(): void
{
    try {
        DB::connection('oracle')->selectOne('SELECT 1 FROM DUAL');
    } catch (Throwable $e) {
        test()->markTestSkipped('اختبار يتطلب قاعدة oracle الحية: '.$e->getMessage());
    }
}

function dedupRequestId(): string
{
    return 'pest-'.bin2hex(random_bytes(8));
}

function dedupCleanup(array $ids): void
{
    foreach ($ids as $id) {
        DB::connection('oracle')->delete(
            'DELETE FROM ACCOUNTS.APP_USER_ACTIVITY WHERE CLIENT_REQUEST_ID = :rid',
            ['rid' => $id]
        );
    }
}

test('resolve reads the id from the header or the body and sanitizes it', function () {
    $header = Request::create('/api/tailoring/create/bills', 'POST');
    $header->headers->set('X-Client-Request-Id', '  ABC-123_ok.9 ');

    expect(RequestDedup::resolve($header))->toBe('ABC-123_ok.9');

    $body = Request::create('/api/tailoring/create/bills', 'POST', ['client_request_id' => 'body-uuid-1']);
    expect(RequestDedup::resolve($body))->toBe('body-uuid-1');

    $none = Request::create('/api/tailoring/create/bills', 'POST');
    expect(RequestDedup::resolve($none))->toBeNull();

    // المحارف الخارج عن العقد تُنقّى؛ الفراغ كله يعامل كغياب (مسار قديم)
    // Out-of-contract chars are stripped; an all-empty value counts as absent.
    $dirty = Request::create('/api/tailoring/create/bills', 'POST', ['client_request_id' => '   ***   ']);
    expect(RequestDedup::resolve($dirty))->toBeNull();

    $long = Request::create('/api/tailoring/create/bills', 'POST',
        ['client_request_id' => str_repeat('a', 80).'@!']);
    expect(strlen((string) RequestDedup::resolve($long)))->toBeLessThanOrEqual(64);
});

test('a guard insert and its read-back round-trip Arabic through the write contract', function () {
    dedupOracleAlive();
    $id = dedupRequestId();

    $result = ['bill_no' => 1, 'manual_bill_no' => 2, 'cust_name' => 'خالد سالم', 'total' => 150.5];

    RequestDedup::guardInsert(99999, 'tailoring.create.bills', $id, null,
        json_encode($result, JSON_UNESCAPED_UNICODE), [
            'module_code' => 'tailoring',
            'entity_type' => 'cutting_bill',
            'entity_id' => '1/2026',
            'description_ar' => 'إنشاء فاتورة تفصيل رقم 2 — عميل خالد سالم',
        ]);

    $row = RequestDedup::findByRequestId($id);

    expect($row)->not->toBeNull()
        ->and($row['status'])->toBe('success')
        ->and($row['user_id'])->toBe(99999)
        ->and($row['result_msg'])->toContain('خالد سالم');

    $decoded = json_decode((string) $row['result_msg'], true);
    expect($decoded['cust_name'])->toBe('خالد سالم');

    dedupCleanup([$id]);
});

test('a second guard insert with the same id throws the guard-index duplicate and the row stays one', function () {
    dedupOracleAlive();
    $id = dedupRequestId();

    RequestDedup::guardInsert(99999, 'tailoring.create.bills', $id, null, '{"bill_no":1}');

    $thrown = null;

    try {
        RequestDedup::guardInsert(99999, 'tailoring.create.bills', $id, null, '{"bill_no":2}');
    } catch (QueryException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(QueryException::class)
        ->and(RequestDedup::isGuardDuplicate($thrown))->toBeTrue();

    // صف واحد فقط بقي — الحارس الفريد هو الضمانة لا فحص القراءة
    // Exactly one row survived — the unique guard is the guarantee, not the read check.
    expect(RequestDedup::findByRequestId($id)['result_msg'])->toContain('"bill_no":1');

    dedupCleanup([$id]);
});

test('duplicateResponse returns the committed result flagged as duplicate', function () {
    dedupOracleAlive();
    $id = dedupRequestId();

    RequestDedup::guardInsert(99999, 'tailoring.create.bills', $id, null,
        json_encode(['bill_no' => 7, 'cust_name' => 'عميل الاختبار'], JSON_UNESCAPED_UNICODE),
        ['description_ar' => 'إنشاء فاتورة تفصيل رقم 7']);

    $response = RequestDedup::duplicateResponse(RequestDedup::findByRequestId($id));

    expect($response->status())->toBe(200)
        ->and($response->getData(true)['success'])->toBeTrue()
        ->and($response->getData(true)['duplicate'])->toBeTrue()
        ->and($response->getData(true)['data']['bill_no'])->toBe(7)
        ->and($response->getData(true)['data']['cust_name'])->toBe('عميل الاختبار');

    dedupCleanup([$id]);
});

test('statusOf scopes the id to its owner and treats foreign ids as not committed', function () {
    dedupOracleAlive();
    $id = dedupRequestId();

    RequestDedup::guardInsert(99999, 'tailoring.create.bills', $id, null, '{"bill_no":9}');

    expect(RequestDedup::statusOf($id, 99999)['committed'])->toBeTrue()
        ->and(RequestDedup::statusOf($id, 99999)['duplicate'])->toBeTrue()
        ->and(RequestDedup::statusOf($id, 99999)['data']['bill_no'])->toBe(9)
        // معرّف مستخدم آخر يُقرأ كغير ملتزم (خصوصية) / another user's id reads as not committed
        ->and(RequestDedup::statusOf($id, 88888)['committed'])->toBeFalse()
        // معرّف مجهول / an unknown id
        ->and(RequestDedup::statusOf(dedupRequestId(), 99999)['committed'])->toBeFalse();

    dedupCleanup([$id]);
});

test('device ids resolve from the X-Device-Id token or fall back to null', function () {
    dedupOracleAlive();
    RequestDedup::resetCache();

    // بلا ترويسة ⇒ null فوراً / no header ⇒ null at once
    $plain = Request::create('/api/tailoring/create/bills', 'POST');
    expect(RequestDedup::deviceIdOf($plain, 1))->toBeNull();

    // ترويسة بلا جهاز مطابق ⇒ null (العمود nullable والقيد يقبل null)
    // A header with no matching device ⇒ null (nullable column, nullable-accepting FK).
    $unknown = Request::create('/api/tailoring/create/bills', 'POST');
    $unknown->headers->set('X-Device-Id', 'pest-no-such-device-token-'.bin2hex(random_bytes(6)));
    expect(RequestDedup::deviceIdOf($unknown, 99999))->toBeNull();
});

test('activity logger carries the dedup columns through its own path', function () {
    dedupOracleAlive();
    $id = dedupRequestId();

    app(ActivityLogger::class)->failed('tailoring.invoice_create_failed', [
        'user_id' => 99999,
        'module_code' => 'tailoring',
        'description_ar' => 'فشل إنشاء فاتورة تفصيل: اختبار',
        'client_request_id' => $id,
        'device_id' => null,
        'result_msg' => 'رسالة الخطأ المرجعية — عميل الاختبار',
    ]);

    $row = DB::connection('oracle')->selectOne(
        'SELECT STATUS, DESCRIPTION_AR, RESULT_MSG, CLIENT_REQUEST_ID
           FROM ACCOUNTS.APP_USER_ACTIVITY
          WHERE CLIENT_REQUEST_ID = :rid',
        ['rid' => $id]
    );

    $row = (array) $row;
    expect($row)->not->toBeEmpty()
        ->and(reset($row) !== false)->toBeTrue();

    $status = '';
    $resultMsg = '';

    foreach ($row as $k => $v) {
        if (strcasecmp($k, 'STATUS') === 0) {
            $status = (string) $v;
        }
        if (strcasecmp($k, 'RESULT_MSG') === 0) {
            $resultMsg = (string) $v;
        }
    }

    expect($status)->toBe('failed')
        ->and(ArabicEncoding::fixMojibake($resultMsg))->toContain('عميل الاختبار');

    dedupCleanup([$id]);
});
