-- ═══════════════════════════════════════════════════════════════════════════
-- 19_thermal_auto_print.sql
-- صفّان جديدان في APP_SETTINGS لإعدادات الفواتير والطباعة
-- Two new APP_SETTINGS rows for invoice & print settings.
--
-- لماذا؟ ميزة الطباعة التلقائية لفاتورة الكاشير تحتاج مفتاحين مشتركين على مستوى
-- الخادم: «طباعة الكاشير تلقائياً بعد الحفظ» (bool) و«مقاس فاتورة الكاشير
-- الافتراضية» (string: '80' أو '58'). الطابعة الافتراضية نفسها تبقى محلية على
-- الجهاز ولا تُخزَّن في القاعدة.
-- Why: the cashier auto-print feature needs two shared server-side keys: the
-- auto-print switch (bool) and the default paper size (string: '80' or '58').
-- The default printer itself stays local on the device and is not stored here.
--
-- APPLIED? هذا الملف مكافئ لبذر 02_ibac_seed.php (idempotent)؛ نفّذه إن لم تشغّل
-- البذر أولاً. SETTING_ID يُمنَح من TRG_APP_SETTINGS / SEQ_APP_SETTINGS تلقائياً.
-- Equivalent to the 02_ibac_seed.php seed; SETTING_ID comes from the trigger.
--
-- ⚠️ التسميات العربية مكتوبة كما تُخزَّن فعلاً: بايتات Windows-1256 العربية كما
-- تظهر بأحرف لاتينية (نفس أسلوب 05_app_settings_company_en.sql)، لأن القاعدة
-- NLS_CHARACTERSET = WE8MSWIN1252 والطبقة-php تصلحها عند القراءة بـ fixMojibake.
-- نفّذ الملف من عميل ينقل تلك الأحرف بترميز WE8MSWIN1252 (SQL*Plus مع
-- NLS_LANG=ARABIC_SA.WE8MSWIN1252 أو موصل oracledb)، وإلا تحوّلت إلى علامات استفهام.
-- Arabic labels are CP-1256 bytes rendered as Latin-1 letters — same convention as
-- row labels before them. Run from a WE8MSWIN1252 client or the oracledb MCP.
-- ═══════════════════════════════════════════════════════════════════════════

-- 1) مفتاح الطباعة التلقائية بعد الحفظ / Auto-print switch
INSERT INTO ACCOUNTS.APP_SETTINGS (
    SETTING_KEY, SETTING_VALUE, VALUE_TYPE, NAME_AR, DESCRIPTION_AR,
    MIN_VALUE, MAX_VALUE, IS_LOCKABLE, SORT_ORDER, UPDATED_ON
) VALUES (
    'thermal_auto_print',
    '0',
    'bool',
    'ØÈÇÚÉ ÇáßÇÔíÑ ÊáÞÇÆíÇð ÈÚÏ ÇáÍÝÙ',
    'ÊÝÚíá ØÈÇÚÉ ÓäÏ ÇáßÇÔíÑ ãÈÇÔÑÉ ÚäÏ ÍÝÙ ÝÇÊæÑÉ ÇáÊÝÕíá',
    NULL, NULL, 0, 150, SYSDATE
);

-- 2) مقاس فاتورة الكاشير الافتراضية / Default cashier paper size
INSERT INTO ACCOUNTS.APP_SETTINGS (
    SETTING_KEY, SETTING_VALUE, VALUE_TYPE, NAME_AR, DESCRIPTION_AR,
    MIN_VALUE, MAX_VALUE, IS_LOCKABLE, SORT_ORDER, UPDATED_ON
) VALUES (
    'thermal_paper_size',
    '80',
    'string',
    'ãÞÇÓ ÝÇÊæÑÉ ÇáßÇÔíÑ ÇáÇÝÊÑÇÖíÉ',
    'ãÞÇÓ æÑÞ ØÇÈÚÉ ÇáßÇÔíÑ: 80 ãã Ãæ 58 ãã',
    NULL, NULL, 0, 155, SYSDATE
);

COMMIT;

-- ── تحقّق / verification ────────────────────────────────────────────────────
-- SELECT SETTING_ID, SETTING_KEY, SETTING_VALUE, VALUE_TYPE, SORT_ORDER, IS_LOCKABLE
--   FROM ACCOUNTS.APP_SETTINGS
--  WHERE SETTING_KEY IN ('thermal_auto_print', 'thermal_paper_size')
--  ORDER BY SORT_ORDER;
--   المتوقع: thermal_auto_print='0' / bool / SORT_ORDER 150،
--            thermal_paper_size='80' / string / SORT_ORDER 155.
--
-- SELECT PERMISSION_CODE FROM ACCOUNTS.APP_PERMISSIONS
--  WHERE MODULE_CODE = 'app_config' ORDER BY SORT_ORDER;
--   المتوقع أن يشمل app_config.print_settings_view و app_config.print_settings_update
--   (يُدرجهما البذر 02_ibac_seed.php idempotent).
--   The two new permission rows come from 02_ibac_seed.php (idempotent).

-- ── تراجع / rollback ────────────────────────────────────────────────────────
-- DELETE FROM ACCOUNTS.APP_SETTINGS
--  WHERE SETTING_KEY IN ('thermal_auto_print', 'thermal_paper_size');
-- COMMIT;
-- لا تحذف الصفّين قبل إزالة المفتاحين من AppConfig والعميل، وإلا فشل حفظ شاشة
-- إعدادات الفواتير والطباعة برسالة «الإعداد غير معروف».
-- Do not delete these rows while the keys remain in AppConfig: every print-settings
-- save would throw "Unknown setting".
