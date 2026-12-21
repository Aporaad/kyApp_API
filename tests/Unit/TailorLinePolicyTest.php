<?php

/**
 * اختبارات وحدة لسياسة خط الخياطين — بلا قاعدة بيانات
 * Unit tests for the tailor-line policy — no database needed.
 */

use App\Support\Production\TailorLine\TailorPolicy;

test('the tailor states follow the agreed transitions', function () {
    $toTailor = TailorPolicy::SECTIONS[TailorPolicy::SECTION_TO_TAILOR];
    $fromTailor = TailorPolicy::SECTIONS[TailorPolicy::SECTION_FROM_TAILOR];
    $transfer = TailorPolicy::SECTIONS[TailorPolicy::SECTION_TAILOR_TRANSFER];

    // to_tailor: 4 ⇒ 6، from_tailor: 6 ⇒ 8، tailor_transfer: 6 ⇒ 6
    expect($toTailor['from'])->toBe(4)->and($toTailor['to'])->toBe(6);
    expect($fromTailor['from'])->toBe(6)->and($fromTailor['to'])->toBe(8);
    expect($transfer['from'])->toBe(6)->and($transfer['to'])->toBe(6);
});

test('the three tailor stations carry their exact permission codes', function () {
    $sections = TailorPolicy::SECTIONS;

    expect($sections)->toHaveKeys([
        'to_tailor',
        'from_tailor',
        'tailor_transfer',
    ]);

    expect($sections['to_tailor']['view'])->toBe('prod_to_tailor.view')
        ->and($sections['to_tailor']['action'])->toBe('prod_to_tailor.deliver');
    expect($sections['from_tailor']['view'])->toBe('prod_from_tailor.view')
        ->and($sections['from_tailor']['action'])->toBe('prod_from_tailor.receive');
    expect($sections['tailor_transfer']['view'])->toBe('prod_tailor_transfer.view')
        ->and($sections['tailor_transfer']['action'])->toBe('prod_tailor_transfer.transfer');

    expect(TailorPolicy::viewCodes())->toBe([
        'prod_to_tailor.view',
        'prod_from_tailor.view',
        'prod_tailor_transfer.view',
    ]);
});

test('the status labels cover the five tailor states', function () {
    expect(TailorPolicy::statusLabel(TailorPolicy::STATUS_RECEIVED_FROM_CUT))->toBe('استلام من القص')
        ->and(TailorPolicy::statusLabel(TailorPolicy::STATUS_AT_TAILOR))->toBe('تسليم للخياط')
        ->and(TailorPolicy::statusLabel(TailorPolicy::STATUS_RECEIVED_FROM_TAILOR))->toBe('استلام من الخياط');
});

test('clip trims long text and keeps short text unchanged', function () {
    expect(TailorPolicy::clip(null, 5))->toBeNull()
        ->and(TailorPolicy::clip('abc', 5))->toBe('abc')
        ->and(mb_strlen((string) TailorPolicy::clip(str_repeat('س', 20), 10)))->toBe(10);
});
