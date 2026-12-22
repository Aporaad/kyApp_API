-- =====================================================================
-- 25_whatsapp_config_permission.sql
-- Seed one IBAC permission: whatsapp.settings_manage
-- (manage WhatsApp service settings in ACCOUNTS.W_MSG_CONFIG).
--
-- Pure ASCII file: Arabic labels are stored as CP1256 hex bytes, same
-- convention as 16_notifications_permissions.sql (NLS_CHARACTERSET =
-- WE8MSWIN1252; reads repair them with ArabicEncoding::cleanData).
-- Safe to re-run: inserts only when the code is absent.
-- =====================================================================

DECLARE
  l_cnt NUMBER;
BEGIN
  SELECT COUNT(*) INTO l_cnt
    FROM ACCOUNTS.APP_PERMISSIONS
   WHERE PERMISSION_CODE = 'whatsapp.settings_manage';

  IF l_cnt = 0 THEN
    INSERT INTO ACCOUNTS.APP_PERMISSIONS
      (PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE,
       NAME_AR, NAME_EN, IS_CORE, SORT_ORDER, IS_ACTIVE, DESCRIPTION_AR, CREATED_ON)
    VALUES
      (498, 'whatsapp.settings_manage', 'whatsapp', 'settings_manage',
       UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('C5CFC7D1C920C5DACFC7CFC7CA20CECFE3C920E6C7CAD3C7C8')),
       'Manage WhatsApp service settings', 0, 2106, 1,
       UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('C5CFC7D1C920E3DDC7CAEDCD20D6C8D820CECFE3C920E6C7CAD3C7C82028575F4D53475F434F4E46494729')),
       SYSDATE);
  END IF;
END;
/

COMMIT;

-- Verification:
-- SELECT PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE, SORT_ORDER
--   FROM ACCOUNTS.APP_PERMISSIONS
--  WHERE PERMISSION_CODE = 'whatsapp.settings_manage';
-- Expected: one row (498, whatsapp.settings_manage, whatsapp, settings_manage, 2106).

-- Rollback (only after removing the code from PermissionCatalog and the client):
-- DELETE FROM ACCOUNTS.APP_PERMISSIONS WHERE PERMISSION_CODE = 'whatsapp.settings_manage';
-- COMMIT;
