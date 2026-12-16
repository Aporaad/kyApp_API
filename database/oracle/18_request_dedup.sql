-- =====================================================================
-- 18_request_dedup.sql — أعمدة التعرّف على الطلب المكرر على APP_USER_ACTIVITY
-- Request-dedup (idempotency) columns on APP_USER_ACTIVITY — no new table.
--
-- القرار المعتمد (خطة معالجة تكرار فاتورة التفصيل v2):
--   CLIENT_REQUEST_ID — مفتاح Idempotency من العميل (UUID) وفهرس فريد = حارس التكرار.
--   DEVICE_ID         — ربط منطقي بقيد FK إلى APP_USER_DEVICES.DEVICE_ID (قرار المستخدم)،
--                       nullable ولا يمنع سجلات التدقيق القديمة، وON DELETE SET NULL
--                       حتى لا يمنع حذف جهاز من محو تدقيق نشاطه.
--   RESULT_MSG        — نتيجة الطلب الملتزمة (JSON مركّز) أو رسالة الخطأ المرجعية.
--
-- الفهرس الفريد في Oracle 11g يسمح بصفوف متعددة قيمة العمود فيها NULL، فلا تتعارض
-- سجلات التدقيق العادية (بلا معرّف) مع الحارس إطلاقاً — الجدول الواحد للاستخدامين.
-- يُنفَّذ يدوياً ويُسجَّل سطراً سطراً في db_commends.md — سابقة IBAC.
-- =====================================================================

ALTER TABLE ACCOUNTS.APP_USER_ACTIVITY ADD (
  CLIENT_REQUEST_ID VARCHAR2(64 BYTE) NULL,
  DEVICE_ID         NUMBER(10)        NULL,
  RESULT_MSG        VARCHAR2(2000 BYTE) NULL
);

-- الحارس القاطع: إدراج متعارض يرمي ORA-00001 داخل معاملة الحفظ فتراجع المعاملة الثانية بالكامل
CREATE UNIQUE INDEX ACCOUNTS.IX_APP_USER_ACTIVITY_REQID
    ON ACCOUNTS.APP_USER_ACTIVITY (CLIENT_REQUEST_ID);

-- تقارير النشاط لكل جهاز
CREATE INDEX ACCOUNTS.IX_APP_USER_ACTIVITY_DEVICE
    ON ACCOUNTS.APP_USER_ACTIVITY (DEVICE_ID, CREATED_ON);

-- الربط المنطقي بصف الجهاز: NULL مسموح (طلبات بلا جهاز مسجّل / تطبيق قديم)،
-- وحذف الجهاز يترك صف التدقيق قائماً بجهاز NULL
ALTER TABLE ACCOUNTS.APP_USER_ACTIVITY ADD CONSTRAINT FK_APP_USER_ACT_DEVICE
    FOREIGN KEY (DEVICE_ID) REFERENCES ACCOUNTS.APP_USER_DEVICES (DEVICE_ID)
    ON DELETE SET NULL;

COMMENT ON COLUMN ACCOUNTS.APP_USER_ACTIVITY.CLIENT_REQUEST_ID IS
  'Idempotency key (UUID) sent by the client; unique index = the duplicate-write guard';
COMMENT ON COLUMN ACCOUNTS.APP_USER_ACTIVITY.DEVICE_ID IS
  'FK to APP_USER_DEVICES.DEVICE_ID resolved from the X-Device-Id header; ON DELETE SET NULL';
COMMENT ON COLUMN ACCOUNTS.APP_USER_ACTIVITY.RESULT_MSG IS
  'Compact JSON of the committed result, or the reference failure message (CP1256 bytes)';

-- =====================================================================
-- التراجع / Rollback (كتعليقات — يُنفَّذ يدوياً عند الحاجة فقط)
-- =====================================================================
-- ALTER TABLE ACCOUNTS.APP_USER_ACTIVITY DROP CONSTRAINT FK_APP_USER_ACT_DEVICE;
-- DROP INDEX ACCOUNTS.IX_APP_USER_ACTIVITY_DEVICE;
-- DROP INDEX ACCOUNTS.IX_APP_USER_ACTIVITY_REQID;
-- ALTER TABLE ACCOUNTS.APP_USER_ACTIVITY DROP (CLIENT_REQUEST_ID, DEVICE_ID, RESULT_MSG);
