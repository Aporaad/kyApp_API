<?php

namespace App\Support\Production\TailorLine;

use RuntimeException;

/**
 * تعارض حالة قطعة في أقسام الخياطين في خط الإنتاج — يترجم إلى 409 مع التفاصيل
 * A tailor-line piece-state conflict — translated to 409 with details.
 */
final class TailorConflictException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
