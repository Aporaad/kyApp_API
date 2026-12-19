<?php

namespace App\Support;

/**
 * تعريف تهيئة التطبيق — المصدر الوحيد لمفاتيح الهوية/المظهر وقيمها الافتراضية وحمولتها العامة
 * Application configuration definition — the single source of truth for the branding/theming
 * setting keys, their defaults, and the shape of the public payload served to the Flutter client.
 *
 * تُخزَّن القيم كلها في `APP_SETTINGS` القائمة (لا جدول جديد)، وهنا نُعرِّف أيّها يُكتب من
 * الواجهة، وأيّها يُقرأ عاماً، وأي صيغة تُقبل (ألوان `#RRGGBB` وخطوط ضمن قائمة مسموحة).
 * All values live in the existing `APP_SETTINGS` table (no new table); this class decides which
 * keys are writable from the UI, which are served publicly, and what formats are accepted.
 *
 * ⚠️ مفتاح `api_settings_password` حساس: لا يظهر في الحمولة العامة أبداً، ولا يُكتب إلا من
 * نقطة نهاية مخصّصة خلف `permission:app_config.api_manage`.
 * The `api_settings_password` key is sensitive: it never appears in the public payload and is only
 * written through a dedicated endpoint behind `permission:app_config.api_manage`.
 */
final class AppConfig
{
    /**
     * مفاتيح معلومات الشركة واسم التطبيق
     * Company information and application-name keys
     */
    public const COMPANY_NAME = 'company_name';

    /**
     * الصيغة الإنجليزية لاسم الشركة وعنوانها — تظهر في الجهة اليسرى من ترويسة التقارير
     * English variants of the company name and address — they fill the left side of the report letterhead.
     */
    public const COMPANY_NAME_EN = 'company_name_en';

    public const COMPANY_ADDRESS = 'company_address';

    public const COMPANY_ADDRESS_EN = 'company_address_en';

    public const COMPANY_WEBSITE = 'company_website';

    public const COMPANY_PHONE = 'company_phone';

    /**
     * نبذة قصيرة عن خدمات الشركة — تُعرض في شاشة «معلومات البرنامج والدعم» بالعميل
     * A short brief about the company's services, shown on the client's app-info screen.
     *
     * حدّها 400 محرف (AppConfigController::textLimit) لأن SETTING_VALUE سعته 500 بايت فقط.
     * Capped at 400 chars because SETTING_VALUE is only 500 bytes wide.
     */
    public const COMPANY_SERVICES = 'company_services';

    public const APP_NAME = 'app_name';

    /**
     * مفاتيح المظهر (خمسة ألوان + الخط)
     * Theming keys (five colors plus the font family)
     */
    public const THEME_PRIMARY_COLOR = 'theme_primary_color';

    public const THEME_SECONDARY_COLOR = 'theme_secondary_color';

    public const THEME_BACKGROUND_COLOR = 'theme_background_color';

    public const THEME_TEXT_PRIMARY_COLOR = 'theme_text_primary_color';

    public const THEME_TEXT_SECONDARY_COLOR = 'theme_text_secondary_color';

    public const THEME_FONT_FAMILY = 'theme_font_family';

    /**
     * مفتاح كلمة سر إعدادات اتصال API (مقفل ومجزّأ — لا يُكتب من مسار التهيئة العام)
     * The API-connection settings password key (locked and hashed — never written via the general path)
     */
    public const API_SETTINGS_PASSWORD = 'api_settings_password';

    /**
     * مفتاح الطباعة التلقائية لفاتورة الكاشير بعد الحفظ (bool: '0' معطّل / '1' مفعّل)
     * The cashier auto-print switch after saving a bill (bool: '0' off / '1' on)
     */
    public const THERMAL_AUTO_PRINT = 'thermal_auto_print';

    /**
     * مقاس ورق فاتورة الكاشير الافتراضية ('80' أو '58' — مم)
     * The default cashier receipt paper size ('80' or '58' in millimetres)
     */
    public const THERMAL_PAPER_SIZE = 'thermal_paper_size';

    /**
     * القيم الافتراضية: تطابق ألوان `AppColors` القائمة واسم الشركة الحالي في العميل
     * Defaults, matching the client's existing `AppColors` palette and current company name.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        self::COMPANY_NAME => 'الكبودي للخياطة الرجالية',
        // الاسم الإنجليزي لا يُترك فارغاً: ترويسة التقارير تعرضه في الجهة اليسرى دائماً
        // The English name is never blank: the report letterhead always prints its left column.
        self::COMPANY_NAME_EN => "ALKABODI FOR MEN's TAILORING",
        // العنوان والهاتف: هوية الشركة المعلومة، تُخدَم حين يكون الصف فارغاً في القاعدة كي لا
        // يفقد العميل وسيلة الاتصال — عمود «معلومات الشركة» وشاشة الدخول تقرآن من هنا.
        // Address and phone: the company's known identity, served when the row is blank so the
        // client never loses its contact channel — the company card and the login screen read them.
        self::COMPANY_ADDRESS => 'الجراف- جوار بيت الشايف',
        self::COMPANY_ADDRESS_EN => 'Airport Street - Next to Al-shayef House',
        self::COMPANY_WEBSITE => '',
        self::COMPANY_PHONE => '780154000',
        // نبذة الخدمات تبدأ فارغة: الشاشة تُخفي القسم كاملاً بدل عرض بطاقة بيضاء
        // The services brief starts blank; the screen hides the block rather than show a blank card.
        self::COMPANY_SERVICES => '',
        self::APP_NAME => 'الكبودي للخياطة الرجاليه',
        self::THEME_PRIMARY_COLOR => '#A27E4E',
        self::THEME_SECONDARY_COLOR => '#0D9488',
        self::THEME_BACKGROUND_COLOR => '#F8FAFC',
        self::THEME_TEXT_PRIMARY_COLOR => '#0F172A',
        self::THEME_TEXT_SECONDARY_COLOR => '#475569',
        self::THEME_FONT_FAMILY => 'Cairo',
        self::THERMAL_AUTO_PRINT => '0',
        self::THERMAL_PAPER_SIZE => '80',
    ];

    /**
     * الخطوط المسموحة (عربية عبر google_fonts) — أي خط خارجها مرفوض
     * Allowed font families (Arabic-capable, via google_fonts); anything else is rejected.
     *
     * @var list<string>
     */
    public const ALLOWED_FONTS = ['Cairo', 'Tajawal', 'Almarai', 'Amiri', 'Changa'];

    /**
     * المفاتيح القابلة للكتابة من شاشة التهيئة (تستثني كلمة سر API المقفلة)
     * Keys writable from the branding screen (excludes the locked API password).
     *
     * @var list<string>
     */
    public const WRITABLE_KEYS = [
        self::COMPANY_NAME,
        self::COMPANY_NAME_EN,
        self::COMPANY_ADDRESS,
        self::COMPANY_ADDRESS_EN,
        self::COMPANY_WEBSITE,
        self::COMPANY_PHONE,
        self::COMPANY_SERVICES,
        self::APP_NAME,
        self::THEME_PRIMARY_COLOR,
        self::THEME_SECONDARY_COLOR,
        self::THEME_BACKGROUND_COLOR,
        self::THEME_TEXT_PRIMARY_COLOR,
        self::THEME_TEXT_SECONDARY_COLOR,
        self::THEME_FONT_FAMILY,
    ];

    /**
     * مفاتيح إعدادات الفواتير والطباعة — تُقرأ في الحمولة العامة وتُكتب من مسارها المخصّص
     * `PUT /app-config/print-settings` خلف `app_config.print_settings_update`، ولا تُقبل في
     * `PUT /app-config` حتى لا يعدّلها حامل `app_config.update` وحده.
     * Invoice & print settings keys — served in the public payload and written only through their
     * own route behind `app_config.print_settings_update`; refused on `PUT /app-config` so an
     * `app_config.update` holder cannot change them.
     *
     * @var list<string>
     */
    public const PRINT_KEYS = [
        self::THERMAL_AUTO_PRINT,
        self::THERMAL_PAPER_SIZE,
    ];

    /**
     * المقاسات المسموحة لورق فاتورة الكاشير (مم)
     * Allowed cashier receipt paper sizes (mm)
     *
     * @var list<string>
     */
    public const ALLOWED_PAPER_SIZES = ['80', '58'];

    /**
     * المفاتيح التي تحمل لوناً بصيغة `#RRGGBB`
     * The keys that must hold a `#RRGGBB` color.
     *
     * @var list<string>
     */
    public const COLOR_KEYS = [
        self::THEME_PRIMARY_COLOR,
        self::THEME_SECONDARY_COLOR,
        self::THEME_BACKGROUND_COLOR,
        self::THEME_TEXT_PRIMARY_COLOR,
        self::THEME_TEXT_SECONDARY_COLOR,
    ];

    /**
     * الحمولة العامة الآمنة: تُقدَّم للعميل عند الإقلاع ولشاشة الدخول بلا مصادقة
     * The safe public payload: served to the client at startup and to the login screen unauthenticated.
     *
     * لا تحتوي كلمة سر API ولا أي إعداد أمان؛ القيم الشاغرة تُعوَّض بالافتراضي حتى يرسم العميل
     * هوية صحيحة حتى قبل أول حفظ.
     * It carries no API password and no security setting; blank values fall back to the defaults so
     * the client can render a correct identity even before the first save.
     *
     * @return array<string, string>
     */
    public static function publicPayload(SettingsStore $settings): array
    {
        $payload = [];

        foreach (array_merge(self::WRITABLE_KEYS, self::PRINT_KEYS) as $key) {
            $value = $settings->get($key, self::DEFAULTS[$key] ?? '');
            $value = is_string($value) ? trim($value) : (string) $value;

            $payload[$key] = $value !== '' ? $value : (self::DEFAULTS[$key] ?? '');
        }

        return $payload;
    }

    /**
     * كل مفاتيح التهيئة بما فيها كلمة سر API — تُستخدم لعزلها عن شاشة «إعدادات الأمان»
     * Every app-config key including the API password — used to keep them off the security screen.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_merge(self::WRITABLE_KEYS, self::PRINT_KEYS, [self::API_SETTINGS_PASSWORD]);
    }

    /**
     * هل النص لون صالح بصيغة `#RRGGBB`؟
     * Is this a valid `#RRGGBB` color string?
     */
    public static function isValidColor(string $value): bool
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1;
    }

    /**
     * هل الخط ضمن القائمة المسموحة؟
     * Is the font family in the allow-list?
     */
    public static function isValidFont(string $value): bool
    {
        return in_array($value, self::ALLOWED_FONTS, true);
    }
}
