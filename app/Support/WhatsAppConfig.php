<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * إعدادات خدمة واتساب — جدول ACCOUNTS.W_MSG_CONFIG
 * WhatsApp service settings — the ACCOUNTS.W_MSG_CONFIG table.
 *
 * القائمة مغلقة على 14 مفتاحاً معروفاً بأنواعها وحدودها؛ لا إضافة ولا حذف مفاتيح من الواجهة،
 * ولا كتابة على عمود NOTE إطلاقاً. `W_MSG_DISPATCHER` يقرأ الجدول في كل دورة، فالتعديل يسري
 * على الدورة التالية مباشرة.
 * The list is closed on the 14 known keys with their types and bounds; the UI can neither add
 * nor delete keys, and NOTE is never written. W_MSG_DISPATCHER reads the table every cycle, so
 * a change applies on the very next cycle.
 */
final class WhatsAppConfig
{
    public const TABLE = 'ACCOUNTS.W_MSG_CONFIG';

    public const TYPE_INT = 'int';

    public const TYPE_BOOL = 'bool';

    /**
     * المفاتيح المعروفة بترتيب العرض — المصدر الوحيد للحقيقة
     * The known keys in display order — the single source of truth.
     *
     * @var array<string, array{type: string, label_ar: string, description_ar: string, min: ?int, max: ?int}>
     */
    private const KEYS = [
        'BATCH_SIZE' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'حجم الدفعة في الدورة',
            'description_ar' => 'أقصى عدد رسائل تعالجها الدورة الواحدة',
            'min' => 1,
            'max' => 500,
        ],
        'CYCLE_SECONDS' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'دورية الدورة (ثانية)',
            'description_ar' => 'الفاصل الزمني بين دورات المعالجة',
            'min' => 5,
            'max' => 3600,
        ],
        'MAX_PER_MINUTE' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'سقف الإرسال في الدقيقة',
            'description_ar' => 'أقصى عدد رسائل تُرسل خلال الدقيقة الواحدة',
            'min' => 1,
            'max' => 60,
        ],
        'MAX_CONSECUTIVE_ERRORS' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'قاطع الدائرة (أخطاء متتالية)',
            'description_ar' => 'إيقاف الدورة بعد هذا العدد من الأخطاء المتتالية',
            'min' => 1,
            'max' => 50,
        ],
        'MAX_ATTEMPTS' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'أقصى محاولات قبل DEAD',
            'description_ar' => 'عدد المحاولات قبل اعتبار الرسالة ميتة',
            'min' => 1,
            'max' => 20,
        ],
        'DEAD_RETRY_HOURS' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'أقل عمر لإحياء الرسالة الميتة (ساعة)',
            'description_ar' => 'لا تُحيى الرسالة الميتة قبل مرور هذه المدة',
            'min' => 1,
            'max' => 168,
        ],
        'DEAD_MAX_REVIVE' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'أقصى مرات الإحياء',
            'description_ar' => 'أقصى عدد مرات إعادة الرسالة الميتة إلى الطابور',
            'min' => 0,
            'max' => 20,
        ],
        'DEAD_RETRY_BATCH' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'حجم دفعة الإحياء',
            'description_ar' => 'أقصى عدد رسائل ميتة تُحيى في الدفعة الواحدة',
            'min' => 1,
            'max' => 500,
        ],
        'STALE_CLAIM_MIN' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'تحرير الاستلام المتأخر (دقيقة)',
            'description_ar' => 'تحرير الصف المستلم إذا تجاوز استلامه هذه المدة',
            'min' => 1,
            'max' => 240,
        ],
        'REQUEST_ID_ENABLED' => [
            'type' => self::TYPE_BOOL,
            'label_ar' => 'إرسال بصمة الطلب للبوابة',
            'description_ar' => 'إرسال clientRequestId مع كل رسالة لمنع التكرار',
            'min' => null,
            'max' => null,
        ],
        'WELCOME_ENABLED' => [
            'type' => self::TYPE_BOOL,
            'label_ar' => 'إرسال رسالة الترحيب',
            'description_ar' => 'إرسال رسالة الترحيب للرقم الجديد مرة واحدة',
            'min' => null,
            'max' => null,
        ],
        'DEDUP_WINDOW_MIN' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'نافذة منع تكرار النص (دقيقة)',
            'description_ar' => 'صفر يعني تعطيل منع تكرار النص',
            'min' => 0,
            'max' => 1440,
        ],
        'NUMBER_CACHE_DAYS' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'صلاحية كاش الأرقام (يوم)',
            'description_ar' => 'مدة الاعتماد على نتيجة فحص وجود الرقم',
            'min' => 1,
            'max' => 3650,
        ],
        'CONTACT_CACHE_DAYS' => [
            'type' => self::TYPE_INT,
            'label_ar' => 'صلاحية كاش جهات الاتصال (يوم)',
            'description_ar' => 'مدة الاعتماد على جهة الاتصال المحفوظة',
            'min' => 1,
            'max' => 3650,
        ],
    ];

    /**
     * @return list<string>
     */
    public static function keyNames(): array
    {
        return array_keys(self::KEYS);
    }

    public static function knows(string $key): bool
    {
        return array_key_exists($key, self::KEYS);
    }

    /**
     * قراءة كل المفاتيح المعروفة بقيمها وحدودها وملاحظاتها
     * Read every known key with its value, bounds, and note.
     *
     * @return array{keys: list<array<string, mixed>>, updated_at: ?string}
     */
    public function all(): array
    {
        $rows = DB::connection('oracle')->select(
            'SELECT CKEY, CVAL, NOTE, TO_CHAR(UPDATED_AT, \'YYYY-MM-DD HH24:MI:SS\') AS UPDATED_AT
               FROM '.self::TABLE
        );

        $byKey = [];
        foreach ($rows as $row) {
            $raw = array_change_key_case((array) $row, CASE_UPPER);
            $byKey[(string) ($raw['CKEY'] ?? '')] = $raw;
        }

        $keys = [];
        $latest = null;

        foreach (self::KEYS as $key => $def) {
            $raw = $byKey[$key] ?? null;
            $stored = $raw !== null ? (string) ($raw['CVAL'] ?? '') : null;
            $updatedAt = $raw['UPDATED_AT'] ?? null;
            $note = $raw['NOTE'] ?? null;

            if ($updatedAt !== null && $updatedAt !== false && $updatedAt !== ''
                && ($latest === null || strcmp((string) $updatedAt, $latest) > 0)) {
                $latest = (string) $updatedAt;
            }

            $keys[] = [
                'key' => $key,
                'value' => $this->castForRead($def['type'], $stored),
                'type' => $def['type'],
                'label_ar' => $def['label_ar'],
                'description_ar' => $def['description_ar'],
                'min' => $def['min'],
                'max' => $def['max'],
                'note' => $note !== null && $note !== false
                    ? (string) ArabicEncoding::cleanData((string) $note)
                    : null,
                'updated_at' => $updatedAt !== null && $updatedAt !== false && $updatedAt !== ''
                    ? (string) $updatedAt
                    : null,
            ];
        }

        return ['keys' => $keys, 'updated_at' => $latest];
    }

    /**
     * التحقق من التغييرات وتطبيعها إلى نصوص CVAL
     * Validate the changes and normalise them to CVAL strings.
     *
     * @param  array<string, mixed>  $changes
     * @return array{normalized: array<string, string>, errors: array<string, list<string>>}
     */
    public function validateChanges(array $changes): array
    {
        $normalized = [];
        $errors = [];

        foreach ($changes as $key => $value) {
            $key = (string) $key;

            if (! self::knows($key)) {
                $errors['changes.'.$key] = ["المفتاح [{$key}] غير معروف / Unknown setting key."];

                continue;
            }

            $def = self::KEYS[$key];

            if ($def['type'] === self::TYPE_BOOL) {
                $bool = $this->parseBool($value);
                if ($bool === null) {
                    $errors['changes.'.$key] = ["قيمة [{$key}] يجب أن تكون Y أو N / Value must be Y or N."];

                    continue;
                }
                $normalized[$key] = $bool ? 'Y' : 'N';

                continue;
            }

            $int = $this->parseInt($value);
            if ($int === null) {
                $errors['changes.'.$key] = ["قيمة [{$key}] يجب أن تكون عدداً صحيحاً / Value must be an integer."];

                continue;
            }

            if ($int < $def['min'] || $int > $def['max']) {
                $errors['changes.'.$key] = [
                    "قيمة [{$key}] يجب أن تكون بين {$def['min']} و {$def['max']} / Value out of range.",
                ];

                continue;
            }

            $normalized[$key] = (string) $int;
        }

        return ['normalized' => $normalized, 'errors' => $errors];
    }

    /**
     * تحديث المفاتيح المتغيّرة فقط ضمن معاملة واحدة — لا كتابة على NOTE
     * Update only the changed keys inside one transaction — NOTE is never written.
     *
     * @param  array<string, string>  $normalized
     * @return list<array{key: string, old: ?string, new: string}>
     */
    public function update(array $normalized): array
    {
        if ($normalized === []) {
            return [];
        }

        $connection = DB::connection('oracle');
        $connection->beginTransaction();

        try {
            $rows = $connection->select(
                'SELECT CKEY, CVAL FROM '.self::TABLE.' WHERE CKEY IN ('.implode(',', array_fill(0, count($normalized), '?')).') FOR UPDATE',
                array_keys($normalized)
            );

            $current = [];
            foreach ($rows as $row) {
                $raw = array_change_key_case((array) $row, CASE_UPPER);
                $current[(string) $raw['CKEY']] = (string) ($raw['CVAL'] ?? '');
            }

            $changed = [];
            foreach ($normalized as $key => $newValue) {
                $oldValue = array_key_exists($key, $current) ? $current[$key] : null;

                if ($oldValue === $newValue) {
                    continue;
                }

                if ($oldValue === null) {
                    throw new RuntimeException("المفتاح [{$key}] غير موجود في جدول الإعدادات / Setting key is missing.");
                }

                $connection->update(
                    'UPDATE '.self::TABLE.' SET CVAL = ?, UPDATED_AT = SYSDATE WHERE CKEY = ?',
                    [$newValue, $key]
                );

                $changed[] = ['key' => $key, 'old' => $oldValue, 'new' => $newValue];
            }

            $connection->commit();

            return $changed;
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
    }

    private function castForRead(string $type, ?string $stored): int|bool|null
    {
        if ($stored === null) {
            return null;
        }

        if ($type === self::TYPE_BOOL) {
            return $this->parseBool($stored) ?? false;
        }

        $int = $this->parseInt($stored);

        return $int;
    }

    private function parseInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return null;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }

        return null;
    }

    private function parseBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $text = strtoupper(trim($value));
            if (in_array($text, ['Y', '1', 'TRUE'], true)) {
                return true;
            }
            if (in_array($text, ['N', '0', 'FALSE'], true)) {
                return false;
            }
        }

        return null;
    }
}
