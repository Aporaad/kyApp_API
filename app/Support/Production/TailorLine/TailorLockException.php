<?php

namespace App\Support\Production\TailorLine;

use RuntimeException;

/**
 * تعارض قفل الترقيم في أقسام الخياطين في خط الإنتاج — يترجم إلى 409 بلا تفاصيل
 * A tailor-line numbering lock conflict — translated to 409 with no details.
 */
final class TailorLockException extends RuntimeException {}
