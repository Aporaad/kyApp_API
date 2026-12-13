-- =====================================================================
-- 11_notifications_devices.sql — APP_USER_DEVICES مصدر الأجهزة الوحيد
-- Single source of truth for user devices: biometric token + FCM token.
--
-- قرار المستخدم: توكن FCM وحقول البايومتري تنتقل من APP_USERS إلى هذا الجدول،
-- وبعده تعطيل ناعم لأعمدة APP_USERS (أسبوع) ثم DROP في سكربت لاحق.
-- FK على USER_ID مع ON DELETE CASCADE (قرار المستخدم).
-- =====================================================================

-- 1) الجدول
CREATE TABLE APP_USER_DEVICES (
  DEVICE_ID                NUMBER(10)          NOT NULL,
  USER_ID                  NUMBER(10)          NOT NULL,
  DEVICE_TOKEN             VARCHAR2(512 BYTE)  NOT NULL,
  DEVICE_NAME              VARCHAR2(200 BYTE)  NULL,
  PLATFORM                 VARCHAR2(20 BYTE)   NULL,
  FCM_TOKEN                VARCHAR2(512 BYTE)  NULL,
  IS_ACTIVATED             NUMBER(1)           DEFAULT 0 NOT NULL,
  BIOMETRIC_ENABLED        NUMBER(1)           DEFAULT 0 NOT NULL,
  BIOMETRIC_REGISTERED_AT  DATE                NULL,
  BIOMETRIC_LAST_USED      DATE                NULL,
  NOTIF_ENABLED            NUMBER(1)           DEFAULT 1 NOT NULL,
  LAST_SEEN_AT             DATE                NULL,
  NOTE                     VARCHAR2(200 BYTE)  NULL,
  CREATED_ON               DATE                DEFAULT SYSDATE NOT NULL,
  CONSTRAINT PK_APP_USER_DEVICES PRIMARY KEY (DEVICE_ID),
  CONSTRAINT UK_APP_USER_DEV_TOKEN UNIQUE (USER_ID, DEVICE_TOKEN),
  CONSTRAINT FK_APP_USER_DEV_USER FOREIGN KEY (USER_ID)
    REFERENCES APP_USERS (USER_ID) ON DELETE CASCADE
);

COMMENT ON TABLE  APP_USER_DEVICES IS 'Single registry of user devices: biometric device_token + push FCM_TOKEN per device';
COMMENT ON COLUMN APP_USER_DEVICES.DEVICE_TOKEN  IS 'sha256(rawDeviceId + ":ky_apps_biometric_v1_2026") - unchanged contract';
COMMENT ON COLUMN APP_USER_DEVICES.FCM_TOKEN     IS 'Firebase push token (nullable until the device registers for notifications)';
COMMENT ON COLUMN APP_USER_DEVICES.IS_ACTIVATED  IS '1 = active device for biometric/notifications';
COMMENT ON COLUMN APP_USER_DEVICES.NOTIF_ENABLED IS '1 = push notifications enabled for this device';

-- فهرس فريد على FCM_TOKEN (Oracle 11g: فهرس قائم على دالة — NULL مستثنى)
CREATE UNIQUE INDEX IX_APP_USER_DEV_FCM ON APP_USER_DEVICES
  (CASE WHEN FCM_TOKEN IS NOT NULL THEN FCM_TOKEN END);

CREATE INDEX IX_APP_USER_DEV_USER ON APP_USER_DEVICES (USER_ID, IS_ACTIVATED);

-- 2) التسلسل والـ Trigger التقني (اسم التسلسل غير مؤهل داخل PL/SQL)
CREATE SEQUENCE SEQ_APP_USER_DEVICES START WITH 1 INCREMENT BY 1 NOCACHE;

CREATE OR REPLACE TRIGGER TRG_APP_USER_DEVICES_BI
  BEFORE INSERT ON APP_USER_DEVICES
  FOR EACH ROW
BEGIN
  IF :new.DEVICE_ID IS NULL THEN
    SELECT SEQ_APP_USER_DEVICES.NEXTVAL INTO :new.DEVICE_ID FROM dual;
  END IF;
  IF :new.CREATED_ON IS NULL THEN
    :new.CREATED_ON := SYSDATE;
  END IF;
  IF :new.IS_ACTIVATED IS NULL THEN
    :new.IS_ACTIVATED := 0;
  END IF;
END;
/

-- 3) الترحيل من APP_USERS (قرار المستخدم: APP_USER_DEVICES مصدر وحيد)
INSERT INTO APP_USER_DEVICES
  (USER_ID, DEVICE_TOKEN, DEVICE_NAME, PLATFORM,
   IS_ACTIVATED, BIOMETRIC_ENABLED, BIOMETRIC_REGISTERED_AT, BIOMETRIC_LAST_USED, CREATED_ON)
SELECT USER_ID, DEVICE_TOKEN, DEVICE_NAME, PLATFORM,
       1, NVL(BIOMETRIC_ENABLED, 0), BIOMETRIC_REGISTERED_AT, BIOMETRIC_LAST_USED, SYSDATE
  FROM APP_USERS
 WHERE DEVICE_TOKEN IS NOT NULL;

COMMIT;

-- 4) مطابقة الترحيل — يجب أن يعيد 0 قبل المتابعة
-- SELECT COUNT(*) FROM APP_USERS u
--  WHERE u.DEVICE_TOKEN IS NOT NULL
--    AND NOT EXISTS (SELECT 1 FROM APP_USER_DEVICES d
--                     WHERE d.USER_ID = u.USER_ID AND d.DEVICE_TOKEN = u.DEVICE_TOKEN);

-- 5) التعطيل الناعم لحقول APP_USERS (قرار Q2): تتوقف الكتابة عليها من الكود فوراً.
--    لا ALTER هنا — حذف الأعمدة بعد أسبوع في سكربت لاحق موثّق في db_commends.md:
--    ALTER TABLE APP_USERS DROP COLUMN DEVICE_TOKEN;
--    ALTER TABLE APP_USERS DROP COLUMN DEVICE_NAME;
--    ALTER TABLE APP_USERS DROP COLUMN PLATFORM;
--    ALTER TABLE APP_USERS DROP COLUMN BIOMETRIC_ENABLED;
--    ALTER TABLE APP_USERS DROP COLUMN BIOMETRIC_REGISTERED_AT;
--    ALTER TABLE APP_USERS DROP COLUMN BIOMETRIC_LAST_USED;
