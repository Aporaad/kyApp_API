<?php

namespace App\Support;

use PDOException;
use Throwable;

/**
 * أدوات مشتركة لتمييز أخطاء أوراكل
 * Shared helpers to recognize Oracle errors.
 *
 * أوراكل ترمي `ORA-00001` عندما يسبقنا طلب متزامن إلى إدراج المفتاح نفسه (صف كاش أو جهاز).
 * Oracle raises `ORA-00001` when a concurrent request inserts the same key first.
 */
class OracleError
{
    public const UNIQUE_VIOLATION = 'ORA-00001';

    /**
     * هل الخطأ انتهاك قيد فريد (`ORA-00001`)؟ يفحص سلسلة الاستثناء كلها حتى الجذر.
     * Is this a unique constraint violation (`ORA-00001`)? Walks the whole exception chain.
     */
    public static function isUniqueViolation(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (str_contains($current->getMessage(), self::UNIQUE_VIOLATION)) {
                return true;
            }

            if ($current instanceof PDOException && is_array($current->errorInfo)) {
                if ((int) ($current->errorInfo[1] ?? 0) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
