-- =====================================================================
-- 17_notifications_admin_updates.sql
-- 1) Allow 'PAUSED' status in APP_NOTIFICATIONS_QUEUE
-- 2) Seed additional IBAC permissions for notifications management
-- =====================================================================

ALTER TABLE APP_NOTIFICATIONS_QUEUE DROP CONSTRAINT CK_APP_NOTIF_Q_STATUS;
ALTER TABLE APP_NOTIFICATIONS_QUEUE ADD CONSTRAINT CK_APP_NOTIF_Q_STATUS
  CHECK (STATUS IN ('NEW', 'PUSHED', 'FAILED', 'PAUSED'));

INSERT INTO APP_PERMISSIONS
  (PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE,
   NAME_AR, NAME_EN, IS_CORE, SORT_ORDER, IS_ACTIVE, DESCRIPTION_AR, CREATED_ON)
VALUES
  (478, 'notifications.create', 'notifications', 'create',
   'Create notification', 'Create notification', 0, 4, 1,
   'Send direct notification or queue a new notification', SYSDATE);

INSERT INTO APP_PERMISSIONS
  (PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE,
   NAME_AR, NAME_EN, IS_CORE, SORT_ORDER, IS_ACTIVE, DESCRIPTION_AR, CREATED_ON)
VALUES
  (479, 'notifications.delete', 'notifications', 'delete',
   'Delete notification', 'Delete notification', 0, 5, 1,
   'Delete notification from queue or archive', SYSDATE);

INSERT INTO APP_PERMISSIONS
  (PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE,
   NAME_AR, NAME_EN, IS_CORE, SORT_ORDER, IS_ACTIVE, DESCRIPTION_AR, CREATED_ON)
VALUES
  (480, 'notifications.toggle', 'notifications', 'toggle',
   'Toggle notification', 'Toggle notification', 0, 6, 1,
   'Pause, resume, resend, or send-now notifications', SYSDATE);

INSERT INTO APP_PERMISSIONS
  (PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE,
   NAME_AR, NAME_EN, IS_CORE, SORT_ORDER, IS_ACTIVE, DESCRIPTION_AR, CREATED_ON)
VALUES
  (481, 'notifications.settings_manage', 'notifications', 'settings_manage',
   'Manage notification settings', 'Manage notification settings', 0, 7, 1,
   'View/update APP_NOTIF_CONFIG and test connection', SYSDATE);

COMMIT;
