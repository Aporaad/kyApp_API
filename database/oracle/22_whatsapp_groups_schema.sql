-- ============================================================
-- WhatsApp groups — schema objects
-- ============================================================
-- W_MSG_GROUP already exists (SEQ, CODE, G_NAME, G_NUMBER, NOTE, IS_ACTIVE, ACC_NO).
-- G_NUMBER stores the group id only (without @g.us).
-- Apply as ACCOUNTS. Safe to re-run.

DECLARE
  l_cnt NUMBER;
BEGIN
  SELECT COUNT(*) INTO l_cnt
    FROM user_tab_columns
   WHERE table_name = 'W_MSG_QUEUE' AND column_name = 'GROUP_ID';
  IF l_cnt = 0 THEN
    EXECUTE IMMEDIATE 'ALTER TABLE W_MSG_QUEUE ADD (GROUP_ID NUMBER)';
  END IF;

  SELECT COUNT(*) INTO l_cnt
    FROM user_tab_columns
   WHERE table_name = 'W_MSG_ARCHIVE' AND column_name = 'GROUP_ID';
  IF l_cnt = 0 THEN
    EXECUTE IMMEDIATE 'ALTER TABLE W_MSG_ARCHIVE ADD (GROUP_ID NUMBER)';
  END IF;

  SELECT COUNT(*) INTO l_cnt
    FROM user_sequences
   WHERE sequence_name = 'W_MSG_GROUP_SEQ';
  IF l_cnt = 0 THEN
    EXECUTE IMMEDIATE 'CREATE SEQUENCE W_MSG_GROUP_SEQ START WITH 1 INCREMENT BY 1 NOCACHE';
  END IF;
END;
/

CREATE OR REPLACE TRIGGER W_MSG_GROUP_BI
BEFORE INSERT ON W_MSG_GROUP
FOR EACH ROW
BEGIN
  IF :NEW.SEQ IS NULL THEN
    SELECT W_MSG_GROUP_SEQ.NEXTVAL INTO :NEW.SEQ FROM DUAL;
  END IF;
END;
/
