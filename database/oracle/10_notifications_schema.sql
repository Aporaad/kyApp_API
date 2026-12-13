-- =====================================================================
-- 10_notifications_schema.sql — جداول نظام الإشعارات الفورية
-- Local/Instant Notifications schema — queue, archive, config tables.
--
-- طريقة التنفيذ: يُنفَّذ عبر اتصال Oracle (oracledb MCP) على مخطط ACCOUNTS.
-- كل عبارات هذا الملف ASCII خالصة — لا نص عربي مباشر (الترميز WE8MSWIN1252).
-- سُجِّل في db_commends.md سطرياً بعد التنفيذ.
--
-- Queue/archive/config tables for the local notifications system.
-- Executed via the oracledb MCP connection (schema ACCOUNTS).
-- =====================================================================

-- ---------------------------------------------------------------------
-- 1) جدول الطابور APP_NOTIFICATIONS_QUEUE
-- ---------------------------------------------------------------------
CREATE TABLE APP_NOTIFICATIONS_QUEUE (
  NOTIF_ID       NUMBER(12)      NOT NULL,
  TARGET_USER_ID NUMBER(10)          NULL,
  TARGET_ACC_NO  VARCHAR2(30 BYTE)   NULL,
  TITLE          VARCHAR2(200 BYTE)  NULL,
  BODY           VARCHAR2(1000 BYTE) NULL,
  EVENT_TYPE     VARCHAR2(30 BYTE)   NOT NULL,
  REF_TYPE       VARCHAR2(30 BYTE)   NULL,
  REF_ID         NUMBER              NULL,
  STATUS         VARCHAR2(15 BYTE)   DEFAULT 'NEW' NOT NULL,
  ATTEMPTS       NUMBER(3)           DEFAULT 0 NOT NULL,
  LAST_ERROR     VARCHAR2(500 BYTE)  NULL,
  CREATED_ON     DATE                DEFAULT SYSDATE NOT NULL,
  PUSHED_AT      DATE                NULL,
  CONSTRAINT PK_APP_NOTIF_QUEUE PRIMARY KEY (NOTIF_ID),
  CONSTRAINT FK_APP_NOTIF_Q_USER FOREIGN KEY (TARGET_USER_ID)
    REFERENCES APP_USERS (USER_ID) ON DELETE CASCADE,
  CONSTRAINT CK_APP_NOTIF_Q_STATUS CHECK (STATUS IN ('NEW', 'PUSHED', 'FAILED'))
);

COMMENT ON TABLE  APP_NOTIFICATIONS_QUEUE IS 'Notification queue - rows waiting to be pushed to the Laravel API';
COMMENT ON COLUMN APP_NOTIFICATIONS_QUEUE.TARGET_USER_ID IS 'Target APP_USERS.USER_ID (FK, ON DELETE CASCADE)';
COMMENT ON COLUMN APP_NOTIFICATIONS_QUEUE.TARGET_ACC_NO  IS 'Financial account number tied to the event (targeting key)';
COMMENT ON COLUMN APP_NOTIFICATIONS_QUEUE.EVENT_TYPE     IS 'INVOICE_CREATED/INVOICE_UPDATED/ENTRY_CREATED/VOUCHER_CREATED/GENERIC';
COMMENT ON COLUMN APP_NOTIFICATIONS_QUEUE.REF_TYPE       IS 'Source table: SALES_BILL/ENTRY_SUB/CASH_RECEIVE/CASH_SARF/BANK_RECEIVE/BANK_SARF';

-- ---------------------------------------------------------------------
-- 2) جدول الأرشيف APP_NOTIFICATIONS_ARCHIVE
-- ---------------------------------------------------------------------
CREATE TABLE APP_NOTIFICATIONS_ARCHIVE (
  ARCHIVE_ID      NUMBER(12)      NOT NULL,
  NOTIF_ID        NUMBER(12)      NULL,
  TARGET_USER_ID  NUMBER(10)      NULL,
  TARGET_ACC_NO   VARCHAR2(30 BYTE)   NULL,
  TITLE           VARCHAR2(200 BYTE)  NULL,
  BODY            VARCHAR2(1000 BYTE) NULL,
  EVENT_TYPE      VARCHAR2(30 BYTE)   NULL,
  REF_TYPE        VARCHAR2(30 BYTE)   NULL,
  REF_ID          NUMBER              NULL,
  STATUS          VARCHAR2(15 BYTE)   NULL,
  ATTEMPTS        NUMBER(3)           DEFAULT 0 NOT NULL,
  LAST_ERROR      VARCHAR2(500 BYTE)  NULL,
  CREATED_ON      DATE            NULL,
  PUSHED_AT       DATE            NULL,
  SENT_AT         DATE            NULL,
  FCM_MSG_ID      VARCHAR2(200 BYTE)  NULL,
  DELIVERED_AT    DATE            NULL,
  RECIPIENT_COUNT NUMBER(5)           DEFAULT 0 NOT NULL,
  CONSTRAINT PK_APP_NOTIF_ARCHIVE PRIMARY KEY (ARCHIVE_ID),
  CONSTRAINT FK_APP_NOTIF_A_USER FOREIGN KEY (TARGET_USER_ID)
    REFERENCES APP_USERS (USER_ID) ON DELETE CASCADE
);

COMMENT ON TABLE APP_NOTIFICATIONS_ARCHIVE IS 'Final archive of every notification that left the queue (sent or failed)';

CREATE INDEX IX_APP_NOTIF_A_USER ON APP_NOTIFICATIONS_ARCHIVE (TARGET_USER_ID, CREATED_ON);
CREATE INDEX IX_APP_NOTIF_A_STATUS ON APP_NOTIFICATIONS_ARCHIVE (STATUS);

-- ---------------------------------------------------------------------
-- 3) جدول الإعدادات APP_NOTIF_CONFIG (قناة الإرسال من أوراكل إلى Laravel)
-- ---------------------------------------------------------------------
CREATE TABLE APP_NOTIF_CONFIG (
  CONFIG_KEY    VARCHAR2(50 BYTE)  NOT NULL,
  CONFIG_VALUE  VARCHAR2(500 BYTE) NULL,
  CONSTRAINT PK_APP_NOTIF_CONFIG PRIMARY KEY (CONFIG_KEY)
);

COMMENT ON TABLE APP_NOTIF_CONFIG IS 'Oracle-to-Laravel notification channel settings (read by KY_NOTIFICATIONS)';

-- البذور — INGEST_TOKEN يُستبدل برمز عشوائي 40 حرفاً عند التنفيذ، ويُنسخ إلى .env
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('API_BASE_URL', 'http://192.168.0.11:8000/api');
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('INGEST_PATH', '/notifications/ingest');
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('INGEST_TOKEN', 'CHANGE_ME_RANDOM_40_CHARS');
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('BATCH_SIZE', '20');
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('HTTP_TIMEOUT', '10');
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('MAX_ATTEMPTS', '5');
INSERT INTO APP_NOTIF_CONFIG (CONFIG_KEY, CONFIG_VALUE) VALUES ('STUCK_MINUTES', '30');
COMMIT;

-- ---------------------------------------------------------------------
-- 4) التسلسلات والـ Triggers التقنية (أسماء التسلسلات غير مؤهلة داخل PL/SQL)
-- ---------------------------------------------------------------------
CREATE SEQUENCE SEQ_APP_NOTIF      START WITH 1 INCREMENT BY 1 NOCACHE;
CREATE SEQUENCE SEQ_APP_NOTIF_ARC  START WITH 1 INCREMENT BY 1 NOCACHE;

CREATE OR REPLACE TRIGGER TRG_APP_NOTIF_QUEUE_BI
  BEFORE INSERT ON APP_NOTIFICATIONS_QUEUE
  FOR EACH ROW
BEGIN
  IF :new.NOTIF_ID IS NULL THEN
    SELECT SEQ_APP_NOTIF.NEXTVAL INTO :new.NOTIF_ID FROM dual;
  END IF;
  IF :new.STATUS IS NULL THEN
    :new.STATUS := 'NEW';
  END IF;
  IF :new.CREATED_ON IS NULL THEN
    :new.CREATED_ON := SYSDATE;
  END IF;
END;
/

CREATE OR REPLACE TRIGGER TRG_APP_NOTIF_ARCHIVE_BI
  BEFORE INSERT ON APP_NOTIFICATIONS_ARCHIVE
  FOR EACH ROW
BEGIN
  IF :new.ARCHIVE_ID IS NULL THEN
    SELECT SEQ_APP_NOTIF_ARC.NEXTVAL INTO :new.ARCHIVE_ID FROM dual;
  END IF;
END;
/

-- ---------------------------------------------------------------------
-- 5) الفهارس
-- ---------------------------------------------------------------------
CREATE INDEX IX_APP_NOTIF_Q_STATUS ON APP_NOTIFICATIONS_QUEUE (STATUS, NOTIF_ID);
CREATE INDEX IX_APP_NOTIF_Q_REF    ON APP_NOTIFICATIONS_QUEUE (REF_TYPE, REF_ID);
CREATE INDEX IX_APP_NOTIF_Q_USER   ON APP_NOTIFICATIONS_QUEUE (TARGET_USER_ID, CREATED_ON);
