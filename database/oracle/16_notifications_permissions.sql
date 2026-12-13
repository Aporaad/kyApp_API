-- =====================================================================
-- 16_notifications_permissions.sql ? ??? ???? ????????? ?? APP_PERMISSIONS
-- Seed the notifications module (3 rows) ? CP1256-hex Arabic (pure ASCII file).
-- IDs ????? ??? MAX(PERMISSION_ID) ??????? ?? ??? ??????? ?????.
-- =====================================================================

INSERT INTO APP_PERMISSIONS
  (PERMISSION_ID, PERMISSION_CODE, MODULE_CODE, ACTION_CODE,
   NAME_AR, NAME_EN, IS_CORE, SORT_ORDER, IS_ACTIVE, DESCRIPTION_AR, CREATED_ON)
VALUES
  (475, 'notifications.*', 'notifications', '*',
   UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('C7E1C5D4DAC7D1C7CA')),
   'Notifications', 0, 1, 1,
   UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('E6CDCFC920C7E1C5D4DAC7D1C7CA20C7E1DDE6D1EDC92028DED3E320DFC7E3E129')), SYSDATE),
  (476, 'notifications.view', 'notifications', 'view',
   UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('DAD1D620C7E1C5D4DAC7D1C7CA')),
   'View notifications', 1, 2, 1,
   UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('DAD1D620D5E4CFE6DE20C7E1C5D4DAC7D1C7CA20DDED20C8E6C7C8C920C7E1E3E6D9DD')), SYSDATE),
  (477, 'notifications.update', 'notifications', 'update',
   UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('CACDCFEDCB20C7E1C5D4DAC7D1C7CA')),
   'Update notifications', 0, 3, 1,
   UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('CAD4DBEDE12FC5D8DDC7C120C7E1C5D4DAC7D1C7CA20E1E1CCE5C7D2')), SYSDATE);

COMMIT;

-- ??? ??????? ??? ???????? ??????? ?????? (??? ??? IBAC ???????)
DECLARE
  l_diff NUMBER;
BEGIN
  SELECT MAX(PERMISSION_ID) - SEQ_APP_PERMISSIONS.CURRVAL + 1 INTO l_diff FROM APP_PERMISSIONS;
  FOR i IN 1 .. l_diff LOOP
    SELECT SEQ_APP_PERMISSIONS.NEXTVAL INTO l_diff FROM dual;
  END LOOP;
  SELECT SEQ_APP_PERMISSIONS.CURRVAL INTO l_diff FROM dual;
END;
/
