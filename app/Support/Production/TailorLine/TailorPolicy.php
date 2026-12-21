<?php

namespace App\Support\Production\TailorLine;

/**
 * سياسة أقسام الخياطين في خط الإنتاج — خريطة مستقلة لثلاث محطات وحالات القطعة عند الخياط
 * Tailor-line policy — an independent map for the three tailor stations and piece states.
 */
final class TailorPolicy
{
    public const STATUS_RECEIVED_FROM_CUT = 4;

    public const STATUS_TO_TAILOR = 5;

    public const STATUS_AT_TAILOR = 6;

    public const STATUS_TAILOR_DONE = 7;

    public const STATUS_RECEIVED_FROM_TAILOR = 8;

    public const SECTION_TO_TAILOR = 'to_tailor';

    public const SECTION_FROM_TAILOR = 'from_tailor';

    public const SECTION_TAILOR_TRANSFER = 'tailor_transfer';

    /**
     * المحطات الثلاث بأكواد عرضها وعملياتها وحالاتها
     * The three stations with view/action codes and from/to states.
     *
     * @var array<string, array{
     *     title: string, subtitle: string, view: string, action: string,
     *     action_label: string, from: int, to: int, available: bool
     * }>
     */
    public const SECTIONS = [
        self::SECTION_TO_TAILOR => [
            'title' => 'التسليم إلى الخياطين',
            'subtitle' => 'قطع جاهزة للخياطة',
            'view' => 'prod_to_tailor.view',
            'action' => 'prod_to_tailor.deliver',
            'action_label' => 'تسليم المحدد',
            'from' => self::STATUS_RECEIVED_FROM_CUT,
            'to' => self::STATUS_AT_TAILOR,
            'available' => true,
        ],
        self::SECTION_FROM_TAILOR => [
            'title' => 'استلام من الخياط',
            'subtitle' => 'قطع عند الخياطين',
            'view' => 'prod_from_tailor.view',
            'action' => 'prod_from_tailor.receive',
            'action_label' => 'استلام المحدد',
            'from' => self::STATUS_AT_TAILOR,
            'to' => self::STATUS_RECEIVED_FROM_TAILOR,
            'available' => true,
        ],
        self::SECTION_TAILOR_TRANSFER => [
            'title' => 'التحويل بين الخياطين',
            'subtitle' => 'نقل قطعة من خياط إلى آخر',
            'view' => 'prod_tailor_transfer.view',
            'action' => 'prod_tailor_transfer.transfer',
            'action_label' => 'تحويل المحدد',
            'from' => self::STATUS_AT_TAILOR,
            'to' => self::STATUS_AT_TAILOR,
            'available' => true,
        ],
    ];

    /**
     * أكواد عرض المحطات الثلاث
     * The three station view codes.
     *
     * @return list<string>
     */
    public static function viewCodes(): array
    {
        return array_values(array_map(
            static fn (array $section): string => $section['view'],
            self::SECTIONS
        ));
    }

    public static function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_RECEIVED_FROM_CUT => 'استلام من القص',
            self::STATUS_TO_TAILOR => 'تم التجهيز1',
            self::STATUS_AT_TAILOR => 'تسليم للخياط',
            self::STATUS_TAILOR_DONE => 'تم الخياط',
            self::STATUS_RECEIVED_FROM_TAILOR => 'استلام من الخياط',
            default => 'حالة '.$status,
        };
    }

    public static function clip(?string $text, int $limit): ?string
    {
        if ($text === null) {
            return null;
        }

        return mb_strlen($text) <= $limit ? $text : mb_substr($text, 0, $limit);
    }
}
