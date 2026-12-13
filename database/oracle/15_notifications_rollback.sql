-- =====================================================================
-- 15_notifications_rollback.sql — تراجع كامل عن نظام الإشعارات
-- Full rollback (DROP statements as trailing comments — like 08 pattern).
-- لا تُنفَّذ إلا بقرار المستخدم — ترتيب التراجع: Job ثم Triggers ثم الحزمة
-- ثم الجداول والتسلسلات (الترحيل لا يُعكس آلياً — بيانات APP_USER_DEVICES تبقى).
-- =====================================================================

-- BEGIN DBMS_SCHEDULER.DROP_JOB('KY_SEND_NOTIF'); END;
-- /

-- DROP TRIGGER TRG_SALES_BILL_NOTIF_AI;
-- DROP TRIGGER TRG_SALES_BILL_NOTIF_AU;
-- DROP TRIGGER TRG_ENTRY_SUB_NOTIF_AI;
-- DROP TRIGGER TRG_CASH_RECEIVE_NOTIF_AI;
-- DROP TRIGGER TRG_CASH_SARF_NOTIF_AI;
-- DROP TRIGGER TRG_BANK_RECEIVE_NOTIF_AI;
-- DROP TRIGGER TRG_BANK_SARF_NOTIF_AI;

-- DROP PACKAGE BODY KY_NOTIFICATIONS;
-- DROP PACKAGE KY_NOTIFICATIONS;

-- DROP TABLE APP_NOTIFICATIONS_QUEUE CASCADE CONSTRAINTS;
-- DROP TABLE APP_NOTIFICATIONS_ARCHIVE CASCADE CONSTRAINTS;
-- DROP TABLE APP_NOTIF_CONFIG;
-- DROP TABLE APP_USER_DEVICES CASCADE CONSTRAINTS;

-- DROP SEQUENCE SEQ_APP_NOTIF;
-- DROP SEQUENCE SEQ_APP_NOTIF_ARC;
-- DROP SEQUENCE SEQ_APP_USER_DEVICES;

-- DROP INDEX IX_APP_NOTIF_Q_STATUS;
-- DROP INDEX IX_APP_NOTIF_Q_REF;
-- DROP INDEX IX_APP_NOTIF_Q_USER;
-- DROP INDEX IX_APP_NOTIF_A_USER;
-- DROP INDEX IX_APP_NOTIF_A_STATUS;
-- DROP INDEX IX_APP_USER_DEV_FCM;
-- DROP INDEX IX_APP_USER_DEV_USER;

-- DELETE FROM APP_PERMISSIONS WHERE PERMISSION_CODE IN
--   ('notifications.*', 'notifications.view', 'notifications.update');

-- (ACL يُحذف كـ DBA: DBMS_NETWORK_ACL_ADMIN.drop_acl('ky_notifications_acl.xml'))
