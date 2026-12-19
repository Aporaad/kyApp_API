<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * حارس تسلسلات جداول IBAC — يمنع `ORA-00001` (APP_UQ_PK) مهما كان مصدر الصفوف
 * IBAC sequence guard — prevents `ORA-00001` (APP_UQ_PK) no matter where rows came from.
 *
 * الجذر: المفاتيح تولّد من تسلسلات Oracle، لكن الصفوف قد تُضاف خارج التسلسل (يدوياً من النظام
 * القديم أو SQL مباشر)، فيتأخر التسلسل عن `MAX(pk)` وينكسر كل إدراج جديد. هنا الفحص والإصلاح
 * داخل مسار الكتابة نفسه: قبل الإدراج نتأكد أن قيمة التسلسل القادمة أكبر من أكبر مفتاح موجود،
 * وإن لم تكن نرفع التسلسل مؤقتاً (INCREMENT BY الفرق) ونستهلك قيمة ثم نعيده لخطوة واحدة.
 * Root cause: keys come from Oracle sequences, but rows may be added outside the sequence
 * (manual SQL / legacy ERP), leaving the sequence behind `MAX(pk)` so every new insert breaks.
 * The check and the repair live inside the write path itself: before inserting, ensure the
 * sequence's next value exceeds the largest existing key; if not, bump the sequence
 * (INCREMENT BY the gap), consume one value, then restore INCREMENT BY 1.
 *
 * لا كائنات جديدة على قاعدة البيانات: كل شيء استعلامات مربوطة + `ALTER SEQUENCE` ديناميكي،
 * والمعرّفات تأتي حصراً من خريطة ثابتة هنا — لا شيء من إدخال المستخدم يلمس SQL.
 * No new database objects: bound queries plus dynamic `ALTER SEQUENCE` only, and every
 * identifier comes exclusively from the static map below — user input never reaches the SQL.
 */
class SequenceGuard
{
    /**
     * خريطة جداول IBAC: المفتاح الأساسي والتسلسل المخصص لكل جدول
     * The IBAC table map: primary key and dedicated sequence per table
     */
    private const PAIRS = [
        'APP_USERS_PERMISSIONS' => ['pk' => 'ID', 'sequence' => 'SEQ_APP_USERS_PERM'],
        'APP_USERS' => ['pk' => 'USER_ID', 'sequence' => 'SEQ_APP_USERS_ID'],
        'APP_USER_ACTIVITY' => ['pk' => 'ACTIVITY_ID', 'sequence' => 'SEQ_APP_ACTIVITY'],
        'APP_SETTINGS' => ['pk' => 'SETTING_ID', 'sequence' => 'SEQ_APP_SETTINGS'],
        'APP_PERMISSIONS' => ['pk' => 'PERMISSION_ID', 'sequence' => 'SEQ_APP_PERMISSIONS'],
    ];

    /**
     * ضمان أن التسلسل فوق أكبر مفتاح موجود قبل إدراج يعتمد محفِّزاً على التسلسل
     * Ensure the sequence sits above the largest existing key before a trigger-driven insert
     *
     * استهلاك قيمة واحد هنا لا يضر: NUMBER(9) والفجوات مقبولة، والبديل (تعطيل الفحص) يكلّف
     * فشل إدراج كامل.
     * Consuming one value here is harmless: NUMBER(9) tolerates gaps, and the alternative
     * (skipping the check) costs a failed insert.
     */
    public function ensureAhead(string $table): void
    {
        try {
            [$pk, $sequence] = $this->pairOf($table);

            $oracle = DB::connection('oracle');

            $max = $this->scalar($oracle, "SELECT NVL(MAX({$pk}), 0) AS M FROM ACCOUNTS.{$table}", 'M');
            $next = $this->scalar($oracle, "SELECT {$sequence}.NEXTVAL AS N FROM DUAL", 'N');

            if ($next > $max) {
                return;
            }

            $this->bump($oracle, $sequence, $max - $next + 1);
        } catch (Throwable) {
            // فشل الحارس لا يجوز أن يكسر الكتابة؛ إعادة المحاولة عند التعارض هي شبكة الأمان الثانية
            // The guard itself must never break the write; the retry-on-conflict is the second net.
        }
    }

    /**
     * معرّف آمن من التسلسل لإدراج يُسند المفتاح يدوياً (مثل APP_USERS)
     * A safe id from the sequence for inserts that assign the key explicitly (e.g. APP_USERS)
     */
    public function nextId(string $table): int
    {
        [$pk, $sequence] = $this->pairOf($table);

        $oracle = DB::connection('oracle');

        $next = $this->scalar($oracle, "SELECT {$sequence}.NEXTVAL AS N FROM DUAL", 'N');
        $max = $this->scalar($oracle, "SELECT NVL(MAX({$pk}), 0) AS M FROM ACCOUNTS.{$table}", 'M');

        if ($next <= $max) {
            $this->bump($oracle, $sequence, $max - $next + 1);

            $next = $this->scalar($oracle, "SELECT {$sequence}.NEXTVAL AS N FROM DUAL", 'N');
        }

        return $next;
    }

    /**
     * قراءة قيمة رقمية واحدة بقراءة مزدوجة الحالة — Oracle قد يعيد مفاتيح UPPER أو lower
     * Read one numeric value with dual-case keys — Oracle may return UPPER or lower keys
     */
    private function scalar($oracle, string $sql, string $key): int
    {
        $row = (array) ($oracle->selectOne($sql) ?? []);

        return (int) ($row[$key] ?? $row[strtolower($key)] ?? 0);
    }

    /**
     * رفع التسلسل بمقدار الفرق ثم إعادته لخطوة واحدة — نفس الطريقة الموثقة في db_commends.md
     * Bump the sequence by the gap then restore its step to one — the method recorded in db_commends.md
     */
    private function bump($oracle, string $sequence, int $gap): void
    {
        if ($gap < 1) {
            return;
        }

        $oracle->statement("ALTER SEQUENCE {$sequence} INCREMENT BY {$gap}");
        $oracle->selectOne("SELECT {$sequence}.NEXTVAL AS N FROM DUAL");
        $oracle->statement("ALTER SEQUENCE {$sequence} INCREMENT BY 1");
    }

    /**
     * [pk, sequence] للجدول — يرفض أي جدول خارج الخريطة بدل تخمين المعرفات
     * [pk, sequence] for the table — rejects anything outside the map rather than guessing ids
     *
     * @return array{0: string, 1: string}
     */
    private function pairOf(string $table): array
    {
        if (! isset(self::PAIRS[$table])) {
            throw new \InvalidArgumentException("Unknown guarded table [{$table}].");
        }

        return [self::PAIRS[$table]['pk'], self::PAIRS[$table]['sequence']];
    }
}
