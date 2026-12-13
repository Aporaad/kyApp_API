-- =====================================================================
-- 12_notifications_dispatcher.sql ? ???? KY_NOTIFICATIONS + ???? KY_SEND_NOTIF
-- Oracle -> Laravel dispatcher package + scheduler job (pattern of W_MSG_DISPATCHER).
--
-- ?? ?????? ??? ????? ASCII ?????: ?????? CP1256-hex ????? ???? PL/SQL.
-- Pure ASCII: Arabic literals are CP1256 hex decoded via UTL_RAW.
-- =====================================================================

CREATE OR REPLACE PACKAGE KY_NOTIFICATIONS AS
  ------------------------------------------------------------------
  -- ????? ?????? ??????? (CP1256-hex) / Arabic constants (CP1256 hex)
  ------------------------------------------------------------------
  C_T_INVOICE_NEW  CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('DDC7CAE6D1C920C8EDDA20CCCFEDCFC920D1DEE320'));
  C_T_INVOICE_UPD  CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('CADACFEDE120DAE1EC20C7E1DDC7CAE6D1C920D1DEE320'));
  C_T_ENTRY_NEW    CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('DEEDCF20CCCFEDCF209720D3D8D120'));
  C_T_ENTRY_ACC    CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('20C7E1CDD3C7C820'));
  C_T_VOU_RCPT     CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('D3E4CF20DEC8D620CCCFEDCF20D1DEE320'));
  C_T_VOU_PAY      CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('D3E4CF20D5D1DD20CCCFEDCF20D1DEE320'));
  C_T_GENERIC      CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('C5D4DAC7D120E4D9C7E3'));
  C_T_ERR          CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('DDD4E120CAE6E1EDCF20C5D4DAC7D13A20'));
  C_B_AMOUNT       CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('20C8E3C8E1DB20'));
  C_B_CUST         CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('20E1E1DAE3EDE120'));
  C_B_ENTRY_IN     CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('20DDED20C7E1DEEDCF20D1DEE320'));
  C_B_FROM         CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('20E1E1CDD3C7C820'));
  C_E_NO_OWNER     CONSTANT VARCHAR2(200) := UTL_RAW.CAST_TO_VARCHAR2(HEXTORAW('E1C720EDE6CCCF20E3D3CACECFE320E1CDD3C7C820C7E1CDCFCBA120C3F5C8E1DB20C7E1C5CFC7D1C9'));

  ------------------------------------------------------------------
  -- ??????? ?????? / unified enqueue entry points (called by triggers)
  ------------------------------------------------------------------
  PROCEDURE ENQUEUE_INVOICE(p_bill_no  NUMBER, p_updated NUMBER,
                            p_cust_name VARCHAR2, p_acc_no VARCHAR2, p_amount NUMBER);
  PROCEDURE ENQUEUE_ENTRY  (p_entry_no NUMBER, p_seq NUMBER, p_acc_no VARCHAR2);
  PROCEDURE ENQUEUE_VOUCHER(p_ref_type VARCHAR2, p_no NUMBER,
                            p_acc_no VARCHAR2, p_amount NUMBER, p_is_receipt NUMBER);
  PROCEDURE ENQUEUE_ERROR  (p_error VARCHAR2);

  ------------------------------------------------------------------
  -- ????????? ???? ?????? ?????? (???? ????????) / account-number targeting
  -- ???? ?? ?????? ????? APP_USERS.ACC_NO ???????? ??? ?? ????: IS_ADMIN.
  ------------------------------------------------------------------
  PROCEDURE PUSH_ONE_ROW(p_event_type VARCHAR2, p_ref_type VARCHAR2, p_ref_id NUMBER,
                         p_acc_no VARCHAR2, p_title VARCHAR2, p_body VARCHAR2);
  FUNCTION  HAS_RECENT(p_user_id NUMBER, p_event_type VARCHAR2, p_ref_id NUMBER)
            RETURN NUMBER;

  ------------------------------------------------------------------
  -- ???? ??????? / dispatch cycle (called by job KY_SEND_NOTIF)
  ------------------------------------------------------------------
  FUNCTION  GET_CONFIG(p_key VARCHAR2) RETURN VARCHAR2;
  PROCEDURE PUSH_QUEUE;
  PROCEDURE ARCHIVE_ROW(p_notif_id NUMBER, p_fcm_msg_id VARCHAR2, p_recipients NUMBER);
  PROCEDURE RECOVER_STUCK;
END KY_NOTIFICATIONS;
/
CREATE OR REPLACE PACKAGE BODY KY_NOTIFICATIONS AS

  ------------------------------------------------------------------
  FUNCTION GET_CONFIG(p_key VARCHAR2) RETURN VARCHAR2 IS
    l_val APP_NOTIF_CONFIG.CONFIG_VALUE%TYPE;
  BEGIN
    SELECT CONFIG_VALUE INTO l_val FROM APP_NOTIF_CONFIG
     WHERE CONFIG_KEY = UPPER(p_key);
    RETURN l_val;
  EXCEPTION
    WHEN NO_DATA_FOUND THEN RETURN NULL;
  END GET_CONFIG;

  ------------------------------------------------------------------
  FUNCTION HAS_RECENT(p_user_id NUMBER, p_event_type VARCHAR2, p_ref_id NUMBER)
    RETURN NUMBER IS
    l_cnt NUMBER := 0;
  BEGIN
    SELECT COUNT(*) INTO l_cnt FROM APP_NOTIFICATIONS_QUEUE
     WHERE TARGET_USER_ID = p_user_id AND EVENT_TYPE = p_event_type
       AND NVL(REF_ID, -1) = NVL(p_ref_id, -1)
       AND CREATED_ON > SYSDATE - (60 / 86400);
    RETURN l_cnt;
  END HAS_RECENT;

  ------------------------------------------------------------------
  -- ?????????: ???? ?????? ?????? ?????? ?? ??????? ???? ?????????
  -- Target: owner of the financial account (APP_USERS.ACC_NO); fallback: admins.
  ------------------------------------------------------------------
  PROCEDURE PUSH_ONE_ROW(p_event_type VARCHAR2, p_ref_type VARCHAR2, p_ref_id NUMBER,
                         p_acc_no VARCHAR2, p_title VARCHAR2, p_body VARCHAR2) IS
    l_targeted  NUMBER := 0;
    l_acc       NUMBER;
  BEGIN
    -- 1) ???? ?????? / account owner (APP_USERS.ACC_NO is NUMBER, nullable)
    IF p_acc_no IS NOT NULL THEN
      BEGIN
        l_acc := TO_NUMBER(p_acc_no);
      EXCEPTION WHEN OTHERS THEN l_acc := NULL;
      END;
      IF l_acc IS NOT NULL THEN
        FOR r IN (SELECT USER_ID FROM APP_USERS
                   WHERE ACC_NO = l_acc AND IS_ACTIVATED = 1) LOOP
          IF HAS_RECENT(r.USER_ID, p_event_type, p_ref_id) = 0 THEN
            INSERT INTO APP_NOTIFICATIONS_QUEUE
              (TARGET_USER_ID, TARGET_ACC_NO, TITLE, BODY,
               EVENT_TYPE, REF_TYPE, REF_ID)
            VALUES (r.USER_ID, p_acc_no, p_title, p_body,
                    p_event_type, p_ref_type, p_ref_id);
            l_targeted := l_targeted + 1;
          END IF;
        END LOOP;
      END IF;
    END IF;

    -- 2) ????? ???????????: ??????? ??????? / fallback: active admins
    IF l_targeted = 0 THEN
      FOR r IN (SELECT USER_ID FROM APP_USERS
                 WHERE IS_ADMIN = 1 AND IS_ACTIVATED = 1) LOOP
        IF HAS_RECENT(r.USER_ID, p_event_type, p_ref_id) = 0 THEN
          INSERT INTO APP_NOTIFICATIONS_QUEUE
            (TARGET_USER_ID, TARGET_ACC_NO, TITLE, BODY,
             EVENT_TYPE, REF_TYPE, REF_ID)
          VALUES (r.USER_ID, p_acc_no, p_title, p_body,
                  p_event_type, p_ref_type, p_ref_id);
        END IF;
      END LOOP;
    END IF;
  END PUSH_ONE_ROW;

  ------------------------------------------------------------------
  PROCEDURE ENQUEUE_INVOICE(p_bill_no NUMBER, p_updated NUMBER,
                            p_cust_name VARCHAR2, p_acc_no VARCHAR2, p_amount NUMBER) IS
    l_title VARCHAR2(200);
    l_body  VARCHAR2(1000);
  BEGIN
    IF p_updated = 1 THEN
      l_title := C_T_INVOICE_UPD || TO_CHAR(p_bill_no);
    ELSE
      l_title := C_T_INVOICE_NEW || TO_CHAR(p_bill_no);
    END IF;
    l_body := l_title || C_B_CUST || p_cust_name || C_B_AMOUNT || TO_CHAR(p_amount);
    PUSH_ONE_ROW(CASE WHEN p_updated = 1 THEN 'INVOICE_UPDATED' ELSE 'INVOICE_CREATED' END,
                 'SALES_BILL', p_bill_no, p_acc_no, l_title, l_body);
  EXCEPTION
    WHEN OTHERS THEN ENQUEUE_ERROR(SQLERRM);
  END ENQUEUE_INVOICE;

  ------------------------------------------------------------------
  PROCEDURE ENQUEUE_ENTRY(p_entry_no NUMBER, p_seq NUMBER, p_acc_no VARCHAR2) IS
    l_title VARCHAR2(200);
    l_body  VARCHAR2(1000);
  BEGIN
    l_title := C_T_ENTRY_NEW || TO_CHAR(p_seq) || C_T_ENTRY_ACC || p_acc_no;
    l_body  := l_title || C_B_ENTRY_IN || TO_CHAR(p_entry_no);
    PUSH_ONE_ROW('ENTRY_CREATED', 'ENTRY_SUB', p_entry_no, p_acc_no, l_title, l_body);
  EXCEPTION
    WHEN OTHERS THEN ENQUEUE_ERROR(SQLERRM);
  END ENQUEUE_ENTRY;

  ------------------------------------------------------------------
  PROCEDURE ENQUEUE_VOUCHER(p_ref_type VARCHAR2, p_no NUMBER,
                            p_acc_no VARCHAR2, p_amount NUMBER, p_is_receipt NUMBER) IS
    l_title VARCHAR2(200);
  BEGIN
    IF p_is_receipt = 1 THEN
      l_title := C_T_VOU_RCPT || TO_CHAR(p_no);
    ELSE
      l_title := C_T_VOU_PAY || TO_CHAR(p_no);
    END IF;
    l_title := l_title || C_B_FROM || p_acc_no;
    PUSH_ONE_ROW('VOUCHER_CREATED', p_ref_type, p_no, p_acc_no, l_title,
                 l_title || C_B_AMOUNT || TO_CHAR(p_amount));
  EXCEPTION
    WHEN OTHERS THEN ENQUEUE_ERROR(SQLERRM);
  END ENQUEUE_VOUCHER;

  ------------------------------------------------------------------
  -- ?? ??? ??? ??? ?????? (Q1: ?? ???? ????? ???????? ??????? ?????)
  ------------------------------------------------------------------
  PROCEDURE ENQUEUE_ERROR(p_error VARCHAR2) IS
    PRAGMA AUTONOMOUS_TRANSACTION;
  BEGIN
    INSERT INTO APP_NOTIFICATIONS_QUEUE
      (TARGET_USER_ID, TITLE, BODY, EVENT_TYPE)
    VALUES (NULL, C_T_GENERIC, C_T_ERR || SUBSTR(p_error, 1, 400), 'GENERIC');
    COMMIT;
  EXCEPTION
    WHEN OTHERS THEN ROLLBACK;  -- Q1: swallow ? the business insert must never fail
  END ENQUEUE_ERROR;

  ------------------------------------------------------------------
  -- JSON escaping (CP1256 bytes pass through; quotes/backslashes escaped)
  ------------------------------------------------------------------
  FUNCTION JESC(p VARCHAR2) RETURN VARCHAR2 IS
    l VARCHAR2(4000) := p;
  BEGIN
    IF l IS NULL THEN RETURN ''; END IF;
    l := REPLACE(l, CHR(92), CHR(92) || CHR(92));
    l := REPLACE(l, CHR(34), CHR(92) || CHR(34));
    l := REPLACE(l, CHR(10), ' ');
    l := REPLACE(l, CHR(13), ' ');
    l := REPLACE(l, CHR(9), ' ');
    RETURN l;
  END JESC;

  ------------------------------------------------------------------
  -- ????? ?? ???? ??? Laravel ??? UTL_HTTP ?? ???????
  -- Send one row to the Laravel ingest endpoint, archive on success.
  ------------------------------------------------------------------
  PROCEDURE ARCHIVE_ROW(p_notif_id NUMBER, p_fcm_msg_id VARCHAR2, p_recipients NUMBER) IS
  BEGIN
    INSERT INTO APP_NOTIFICATIONS_ARCHIVE
      (NOTIF_ID, TARGET_USER_ID, TARGET_ACC_NO, TITLE, BODY, EVENT_TYPE,
       REF_TYPE, REF_ID, STATUS, ATTEMPTS, LAST_ERROR, CREATED_ON, PUSHED_AT,
       SENT_AT, FCM_MSG_ID, RECIPIENT_COUNT)
    SELECT NOTIF_ID, TARGET_USER_ID, TARGET_ACC_NO, TITLE, BODY, EVENT_TYPE,
           REF_TYPE, REF_ID, 'PUSHED', ATTEMPTS, LAST_ERROR, CREATED_ON, PUSHED_AT,
           SYSDATE, p_fcm_msg_id, p_recipients
      FROM APP_NOTIFICATIONS_QUEUE WHERE NOTIF_ID = p_notif_id;

    DELETE FROM APP_NOTIFICATIONS_QUEUE WHERE NOTIF_ID = p_notif_id;
  END ARCHIVE_ROW;

  PROCEDURE SEND_ONE(p_notif_id NUMBER, p_batch_ok IN OUT NUMBER) IS
    l_req    UTL_HTTP.req;
    l_resp   UTL_HTTP.resp;
    l_url    VARCHAR2(1000);
    l_token  VARCHAR2(200);
    l_body   VARCHAR2(32767);
    l_out    VARCHAR2(32767);
    l_line   VARCHAR2(32767);
    l_ok     BOOLEAN := FALSE;
    l_err    VARCHAR2(500);
    l_title  APP_NOTIFICATIONS_QUEUE.TITLE%TYPE;
    l_bodytxt APP_NOTIFICATIONS_QUEUE.BODY%TYPE;
    l_evt    APP_NOTIFICATIONS_QUEUE.EVENT_TYPE%TYPE;
    l_ref_t  APP_NOTIFICATIONS_QUEUE.REF_TYPE%TYPE;
    l_ref_id APP_NOTIFICATIONS_QUEUE.REF_ID%TYPE;
    l_uid    APP_NOTIFICATIONS_QUEUE.TARGET_USER_ID%TYPE;
    l_accno  APP_NOTIFICATIONS_QUEUE.TARGET_ACC_NO%TYPE;
    l_created DATE;
  BEGIN
    SELECT TITLE, BODY, EVENT_TYPE, REF_TYPE, REF_ID, TARGET_USER_ID,
           TARGET_ACC_NO, CREATED_ON
      INTO l_title, l_bodytxt, l_evt, l_ref_t, l_ref_id, l_uid,
           l_accno, l_created
      FROM APP_NOTIFICATIONS_QUEUE WHERE NOTIF_ID = p_notif_id FOR UPDATE;

    l_url   := GET_CONFIG('API_BASE_URL') || GET_CONFIG('INGEST_PATH');
    l_token := GET_CONFIG('INGEST_TOKEN');

    l_body := '{"notifications":[{"notif_id":' || TO_CHAR(p_notif_id)
           || ',"user_id":'        || NVL(TO_CHAR(l_uid), '0')
           || ',"title":"'         || JESC(l_title)
           || '","body":"'         || JESC(l_bodytxt)
           || '","event_type":"'   || JESC(l_evt)
           || '","ref_type":"'     || JESC(NVL(l_ref_t, ''))
           || '","ref_id":'        || NVL(TO_CHAR(l_ref_id), '0')
           || ',"acc_no":"'        || JESC(NVL(l_accno, ''))
           || '","created_on":"'   || TO_CHAR(l_created, 'YYYY-MM-DD HH24:MI:SS')
           || '"}]}';

    l_req := UTL_HTTP.begin_request(l_url, 'POST', 'HTTP/1.1');
    UTL_HTTP.set_header(l_req, 'Content-Type', 'application/json; charset=utf-8');
    UTL_HTTP.set_header(l_req, 'X-Notification-Ingest-Token', l_token);
    UTL_HTTP.set_body_charset(l_req, 'AL32UTF8');
    UTL_HTTP.set_transfer_timeout(l_req, NVL(TO_NUMBER(GET_CONFIG('HTTP_TIMEOUT')), 10));
    UTL_HTTP.set_header(l_req, 'Content-Length', LENGTHB(CONVERT(l_body, 'AL32UTF8')));
    UTL_HTTP.write_text(l_req, l_body);
    l_resp := UTL_HTTP.get_response(l_req);

    BEGIN
      LOOP
        UTL_HTTP.read_text(l_resp, l_line, 4000);
        IF NVL(LENGTHB(l_out), 0) < 4000 THEN
          l_out := l_out || SUBSTRB(l_line, 1, 4000 - NVL(LENGTHB(l_out), 0));
        END IF;
      END LOOP;
    EXCEPTION
      WHEN UTL_HTTP.end_of_body THEN NULL;
    END;
    UTL_HTTP.end_response(l_resp);

    -- ????: {"success":true,...} ? ????? ?? ??? ?? ??? 200 ??? ?? ????
    IF INSTR(SUBSTRB(l_out, 1, 200), '"success":true') > 0 THEN
      l_ok := TRUE;
    END IF;

    IF l_ok THEN
      ARCHIVE_ROW(p_notif_id, SUBSTRB(l_out, 1, 200), 1);
      p_batch_ok := p_batch_ok + 1;
    ELSE
      UPDATE APP_NOTIFICATIONS_QUEUE
         SET ATTEMPTS   = ATTEMPTS + 1,
             LAST_ERROR = 'HTTP ' || SUBSTRB(l_out, 1, 490),
             STATUS     = CASE WHEN ATTEMPTS + 1 >= NVL(TO_NUMBER(GET_CONFIG('MAX_ATTEMPTS')), 5)
                               THEN 'FAILED' ELSE 'NEW' END
       WHERE NOTIF_ID = p_notif_id;
    END IF;
  EXCEPTION
    WHEN OTHERS THEN
      l_err := SUBSTRB(SQLERRM || ' | ' || DBMS_UTILITY.FORMAT_ERROR_BACKTRACE, 1, 500);
      BEGIN
        UPDATE APP_NOTIFICATIONS_QUEUE
           SET ATTEMPTS   = ATTEMPTS + 1,
               LAST_ERROR = SUBSTRB(l_err, 1, 500),
               STATUS     = CASE WHEN ATTEMPTS + 1 >= NVL(TO_NUMBER(GET_CONFIG('MAX_ATTEMPTS')), 5)
                                 THEN 'FAILED' ELSE 'NEW' END
         WHERE NOTIF_ID = p_notif_id;
      EXCEPTION WHEN OTHERS THEN NULL;
      END;
      BEGIN
        UTL_HTTP.end_response(l_resp);
      EXCEPTION WHEN OTHERS THEN NULL;
      END;
  END SEND_ONE;

  ------------------------------------------------------------------
  PROCEDURE PUSH_QUEUE IS
    l_batch   NUMBER := NVL(TO_NUMBER(GET_CONFIG('BATCH_SIZE')), 20);
    l_ok      NUMBER := 0;
    l_errors  NUMBER := 0;
    l_done    NUMBER := 0;
    TYPE t_id_tab IS TABLE OF NUMBER;
    l_ids     t_id_tab := t_id_tab();
  BEGIN
    RECOVER_STUCK;

    FOR r IN (SELECT NOTIF_ID FROM APP_NOTIFICATIONS_QUEUE
               WHERE STATUS = 'NEW' ORDER BY NOTIF_ID) LOOP
      UPDATE APP_NOTIFICATIONS_QUEUE
         SET STATUS = 'PUSHED', PUSHED_AT = SYSDATE
       WHERE NOTIF_ID = r.NOTIF_ID AND STATUS = 'NEW';
      IF SQL%ROWCOUNT = 1 THEN
        l_ids.EXTEND;
        l_ids(l_ids.COUNT) := r.NOTIF_ID;
      END IF;
      l_done := l_done + 1;
      EXIT WHEN l_done >= l_batch;
    END LOOP;

    IF l_ids.COUNT > 0 THEN
      COMMIT;
    END IF;

    FOR i IN 1 .. l_ids.COUNT LOOP
      BEGIN
        SEND_ONE(l_ids(i), l_ok);
      EXCEPTION WHEN OTHERS THEN l_errors := l_errors + 1;
      END;
    END LOOP;

    IF l_ids.COUNT > 0 THEN
      COMMIT;
    END IF;

    IF l_errors >= 3 THEN
      -- ???? ????? ?????: 3 ????? ??????? ?? ???? ????? ?????? ??? GENERIC
      ENQUEUE_ERROR('PUSH_QUEUE cycle had ' || l_errors || ' errors');
    END IF;
  END PUSH_QUEUE;

  ------------------------------------------------------------------
  PROCEDURE RECOVER_STUCK IS
  BEGIN
    DELETE FROM APP_NOTIFICATIONS_QUEUE q
     WHERE q.STATUS = 'PUSHED'
       AND EXISTS (SELECT 1 FROM APP_NOTIFICATIONS_ARCHIVE a WHERE a.NOTIF_ID = q.NOTIF_ID);

    UPDATE APP_NOTIFICATIONS_QUEUE
       SET ATTEMPTS   = ATTEMPTS + 1,
           LAST_ERROR = SUBSTR(NVL(LAST_ERROR, 'stuck in PROCESSING'), 1, 500),
           STATUS     = CASE WHEN ATTEMPTS + 1 >= NVL(TO_NUMBER(GET_CONFIG('MAX_ATTEMPTS')), 5)
                             THEN 'FAILED' ELSE 'NEW' END
     WHERE STATUS = 'PUSHED'
       AND PUSHED_AT < SYSDATE - (2 / 1440);

    UPDATE APP_NOTIFICATIONS_QUEUE
       SET STATUS = 'FAILED',
           LAST_ERROR = SUBSTR(NVL(LAST_ERROR, 'stuck'), 1, 500)
     WHERE STATUS = 'NEW'
       AND CREATED_ON < SYSDATE - NVL(TO_NUMBER(GET_CONFIG('STUCK_MINUTES')), 30) / 1440
       AND ATTEMPTS >= NVL(TO_NUMBER(GET_CONFIG('MAX_ATTEMPTS')), 5);
    COMMIT;
  END RECOVER_STUCK;

END KY_NOTIFICATIONS;
/

-- ---------------------------------------------------------------------
-- ?????? ???????? KY_SEND_NOTIF ? ?? 15 ????? (???? ????? ?4)
-- ---------------------------------------------------------------------
BEGIN
  DBMS_SCHEDULER.CREATE_JOB(
    job_name        => 'KY_SEND_NOTIF',
    job_type        => 'PLSQL_BLOCK',
    job_action      => 'begin KY_NOTIFICATIONS.PUSH_QUEUE; end;',
    repeat_interval => 'FREQ=SECONDLY; INTERVAL=15',
    enabled         => TRUE,
    comments        => 'Push notification queue to Laravel ingest endpoint every 15 seconds');
END;
/



