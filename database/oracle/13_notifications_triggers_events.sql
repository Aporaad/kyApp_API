-- =====================================================================
-- 13_notifications_triggers_events.sql ? ??????? ??????? (?????? ????????)
-- Event triggers: ENTRY trigger on ENTRY_SUB (details, NOT main) per user decision;
-- targeting by the financial account number of the event.
-- ?? ?????? ??? ????? ASCII ????? ? ???????? ??????? ?????? ???????? ????.
-- =====================================================================

-- 1) ???????? ? ????? (???? ?????? ?? CUST: ??????? PK ???? ????? ???? ??? Trigger)
CREATE OR REPLACE TRIGGER TRG_SALES_BILL_NOTIF_AI
  AFTER INSERT ON SALES_BILL
  FOR EACH ROW
DECLARE
  l_acc  VARCHAR2(30);
  l_name SALES_BILL.CUST_NAME%TYPE;
BEGIN
  BEGIN
    SELECT TO_CHAR(c.ACC_NO), :new.CUST_NAME
      INTO l_acc, l_name
      FROM CUST c
     WHERE c.CUST_NO = :new.CUST_NO;
  EXCEPTION
    WHEN OTHERS THEN l_acc := NULL; l_name := NULL;
  END;
  KY_NOTIFICATIONS.ENQUEUE_INVOICE(:new.BILL_NO, 0, l_name, l_acc, :new.TOTAL);
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1: swallow ? the invoice insert must never fail
END;
/

-- 2) ???????? ? ????? (????? ??????/????? ???????)
CREATE OR REPLACE TRIGGER TRG_SALES_BILL_NOTIF_AU
  AFTER UPDATE OF TOTAL, ENTRY_NO, DETAILES ON SALES_BILL
  FOR EACH ROW
DECLARE
  l_acc  VARCHAR2(30);
  l_name SALES_BILL.CUST_NAME%TYPE;
BEGIN
  BEGIN
    SELECT TO_CHAR(c.ACC_NO), :new.CUST_NAME
      INTO l_acc, l_name
      FROM CUST c
     WHERE c.CUST_NO = :new.CUST_NO;
  EXCEPTION
    WHEN OTHERS THEN l_acc := NULL; l_name := NULL;
  END;
  KY_NOTIFICATIONS.ENQUEUE_INVOICE(:new.BILL_NO, 1, l_name, l_acc, :new.TOTAL);
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1
END;
/

-- 3) ?????? ??????? ? ????? (???? ????????: Trigger ??? ENTRY_SUB ?? ENTRY_MAIN)
CREATE OR REPLACE TRIGGER TRG_ENTRY_SUB_NOTIF_AI
  AFTER INSERT ON ENTRY_SUB
  FOR EACH ROW
BEGIN
  KY_NOTIFICATIONS.ENQUEUE_ENTRY(:new.ENTRY_NO, :new.SEQ, TO_CHAR(:new.ACC_NO));
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1
END;
/

-- 4) ??? ??? ????
CREATE OR REPLACE TRIGGER TRG_CASH_RECEIVE_NOTIF_AI
  AFTER INSERT ON CASH_RECEIVE
  FOR EACH ROW
BEGIN
  KY_NOTIFICATIONS.ENQUEUE_VOUCHER('CASH_RECEIVE', :new.C_NO, TO_CHAR(:new.ACC_NO), NULL, 1);
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1
END;
/

-- 5) ??? ??? ????
CREATE OR REPLACE TRIGGER TRG_CASH_SARF_NOTIF_AI
  AFTER INSERT ON CASH_SARF
  FOR EACH ROW
BEGIN
  KY_NOTIFICATIONS.ENQUEUE_VOUCHER('CASH_SARF', :new.C_NO, TO_CHAR(:new.ACC_NO), NULL, 0);
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1
END;
/

-- 6) ??? ??? ????
CREATE OR REPLACE TRIGGER TRG_BANK_RECEIVE_NOTIF_AI
  AFTER INSERT ON BANK_RECEIVE
  FOR EACH ROW
BEGIN
  KY_NOTIFICATIONS.ENQUEUE_VOUCHER('BANK_RECEIVE', :new.B_NO, TO_CHAR(:new.ACC_NO), NULL, 1);
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1
END;
/

-- 7) ??? ??? ????
CREATE OR REPLACE TRIGGER TRG_BANK_SARF_NOTIF_AI
  AFTER INSERT ON BANK_SARF
  FOR EACH ROW
BEGIN
  KY_NOTIFICATIONS.ENQUEUE_VOUCHER('BANK_SARF', :new.B_NO, TO_CHAR(:new.ACC_NO), NULL, 0);
EXCEPTION
  WHEN OTHERS THEN NULL;  -- Q1
END;
/
