<?php

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * قراءة/كتابة كاش آمنة تحت التزامن لجدول `CACHE` على أوراكل
 * Concurrency-safe cache read/write for the Oracle `CACHE` table.
 *
 * لماذا؟ عند انتهاء صلاحية المفتاح تتزامن عدة طلبات، فيحسب كل منها القيمة ثم يكتبها عبر
 * `MERGE` الإدراجي، فيصطدم الثاني بـ `ORA-00001` على `CACHE_KEY_PK` ويُنفق جلسة Oracle
 * على محاولة فاشلة. القفل القصير يجعل طلباً واحداً يحسب ويكتب والبقية تقرأ نتيجته،
 * والتقاط `ORA-00001` عند الكتابة يجعل أي سباق متبقٍ بلا أثر.
 * Why: on a cache miss, several concurrent requests compute the value and write it through
 * the insert half of `MERGE`; the second one fails with `ORA-00001` on `CACHE_KEY_PK` and
 * wastes an Oracle session. A short per-key lock lets one request compute and write while
 * the others read its result, and catching `ORA-00001` on the write makes any remaining
 * race silent.
 */
class CacheOnce
{
    /**
     * مدة القفل القصير (ثوانٍ) — أطول من زمن حساب القيمة بكثير
     * Short lock lifetime in seconds — far longer than computing the value
     */
    private const LOCK_SECONDS = 10;

    /**
     * أقصى انتظار للقفل (ثوانٍ) قبل الحساب بلا قفل
     * Maximum wait for the lock in seconds before computing without it
     */
    private const LOCK_WAIT_SECONDS = 3;

    /**
     * إرجاع القيمة من الكاش أو حسابها مرة واحدة ثم تخزينها
     * Return the cached value, or compute it once and store it.
     *
     * @param  callable(): array<mixed>  $compute
     * @return array<mixed>
     */
    public static function remember(string $key, int $ttl, int $maxBytes, callable $compute): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $lock = null;

        try {
            $lock = Cache::lock($key.':lock', self::LOCK_SECONDS);
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            $lock = null;
        } catch (Throwable) {
            // مخزن الأقفال غير متاح — نكمل بلا قفل بدل إفشال الطلب.
            // Lock store unavailable — continue without the lock instead of failing the request.
            $lock = null;
        }

        if ($lock === null) {
            return self::computeAndPut($key, $ttl, $maxBytes, $compute);
        }

        try {
            // طلب سابق قد يكون كتب القيمة بينما كنا ننتظر القفل.
            // An earlier request may have stored the value while we waited for the lock.
            $cached = Cache::get($key);

            if (is_array($cached)) {
                return $cached;
            }

            return self::computeAndPut($key, $ttl, $maxBytes, $compute);
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // فشل التحرير لا يُفشل الطلب؛ القفل ينتهي تلقائياً.
                // A failed release must never fail the request; the lock expires on its own.
            }
        }
    }

    /**
     * حساب القيمة وتخزينها ضمن السقف مع تجاهل سباق `ORA-00001` فقط
     * Compute the value and store it within the byte cap, ignoring only an `ORA-00001` race.
     *
     * @param  callable(): array<mixed>  $compute
     * @return array<mixed>
     */
    private static function computeAndPut(string $key, int $ttl, int $maxBytes, callable $compute): array
    {
        $value = $compute();

        if (strlen(serialize($value)) > $maxBytes) {
            return $value;
        }

        try {
            Cache::put($key, $value, $ttl);
        } catch (Throwable $e) {
            if (! OracleError::isUniqueViolation($e)) {
                throw $e;
            }

            // طلب متزامن أدرج المفتاح أولاً (`CACHE_KEY_PK`): الصف موجود الآن بنفس القيمة.
            // A concurrent request inserted the key first (`CACHE_KEY_PK`); the row exists now.
        }

        return $value;
    }
}
