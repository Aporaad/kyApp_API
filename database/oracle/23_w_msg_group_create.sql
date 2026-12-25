-- ============================================================
-- WhatsApp groups — create the missing ACCOUNTS.W_MSG_GROUP table
-- ============================================================
-- The original `22_whatsapp_groups_schema.sql` assumed `W_MSG_GROUP` already
-- existed (it only added columns/sequence/trigger). On databases where it was
-- never created, every WhatsApp read/write that touches groups (and the
-- `/api/whatsapp/messages` list, which joins it) fails with ORA-00942.
--
-- Apply as ACCOUNTS. Safe to re-run: each object is created only if missing.
-- Run with: sqlplus ACCOUNTS/<pwd>@<host>:<port>/<service> @23_w_msg_group_create.sql

DECLARE
  l_cnt NUMBER;
BEGIN
  SELECT COUNT(*) INTO l_cnt
    FROM user_tables
   WHERE table_name = 'W_MSG_GROUP';
  IF l_cnt = 0 THEN
    EXECUTE IMMEDIATE 'CREATE TABLE W_MSG_GROUP (
        SEQ       NUMBER        NOT NULL,
        CODE      VARCHAR2(50),
        G_NAME    VARCHAR2(200),
        G_NUMBER  VARCHAR2(100),
        NOTE      VARCHAR2(500),
        IS_ACTIVE NUMBER(1)     DEFAULT 1,
        ACC_NO    NUMBER,
        CONSTRAINT PK_W_MSG_GROUP PRIMARY KEY (SEQ)
    )';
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
