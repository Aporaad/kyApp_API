-- ============================================================
-- WhatsApp groups — W_MSG_QUEUE_BI trigger
-- ============================================================
-- Defaults IS_GROUP to 0 and adds IS_GROUP / GROUP_ID to the REQUEST_ID hash.
-- Mobile rows keep the same hash inputs plus IS_GROUP=0 and GROUP_ID=0.
-- Apply as ACCOUNTS.

CREATE OR REPLACE TRIGGER W_MSG_QUEUE_BI
BEFORE INSERT ON W_MSG_QUEUE
FOR EACH ROW
BEGIN
  IF :NEW.CREATED_AT IS NULL THEN :NEW.CREATED_AT := SYSDATE; END IF;
  IF :NEW.UPDATED_AT IS NULL THEN :NEW.UPDATED_AT := SYSDATE; END IF;
  IF :NEW.IS_SENT IS NULL THEN :NEW.IS_SENT := 'N'; END IF;
  IF :NEW.STATUS IS NULL THEN :NEW.STATUS := 'NEW'; END IF;
  IF :NEW.NEXT_ATTEMPT_AT IS NULL THEN :NEW.NEXT_ATTEMPT_AT := SYSDATE; END IF;
  IF :NEW.IS_GROUP IS NULL THEN :NEW.IS_GROUP := 0; END IF;
  IF :NEW.REQUEST_ID IS NULL THEN
    :NEW.REQUEST_ID := 'WMSG-' || TO_CHAR(:NEW.ID) || '-' || TO_CHAR(
      DBMS_UTILITY.GET_HASH_VALUE(
        TO_CHAR(:NEW.ID) || '|' ||
        TO_CHAR(NVL(:NEW.IS_GROUP, 0)) || '|' ||
        TO_CHAR(NVL(:NEW.GROUP_ID, 0)) || '|' ||
        TO_CHAR(:NEW.MOBILE_NO) || '|' ||
        NVL(:NEW.MSG_TEXT, ' ') || '|' ||
        NVL(:NEW.FILE_NAME, ' '),
        1, 1073741823
      ), 'FMXXXXXXXX');
  END IF;
EXCEPTION
  WHEN OTHERS THEN NULL;
END;
/
