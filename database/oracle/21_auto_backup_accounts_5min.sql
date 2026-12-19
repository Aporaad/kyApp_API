-- =====================================================================
-- 21_auto_backup_accounts_5min.sql
-- نسخ احتياطي تلقائي إضافي لمخطط ACCOUNTS كل 5 دقائق عبر DBMS_SCHEDULER + DBMS_DATAPUMP
-- Automatic 5-minute Data Pump backup of the ACCOUNTS schema (keeps last 10)
-- يستخدم نفس جدول السجل APP_BACKUP_HISTORY والتسلسل SEQ_APP_BACKUP_HISTORY
-- مع تمييز النوع BACKUP_TYPE='5MIN' عن نسخ الـ 30 دقيقة ('30MIN')
-- تاريخ الإنشاء: 2026-12-19 — Buffy (Freebuff)
-- =====================================================================

-- (يتطلب وجود جدول APP_BACKUP_HISTORY من الملف 20 مع عمود BACKUP_TYPE)
-- ALTER TABLE APP_BACKUP_HISTORY ADD (BACKUP_TYPE VARCHAR2(10) DEFAULT '30MIN');

-- الإجراء الذي ينفذ التصدير + يحتفظ بآخر p_keep نسخة من نوع 5MIN (الافتراضي 10)
CREATE OR REPLACE PROCEDURE APP_ACCOUNTS_BACKUP_5M(p_keep IN NUMBER DEFAULT 10) AS
  PRAGMA AUTONOMOUS_TRANSACTION;
  v_handle NUMBER;
  v_state  VARCHAR2(30);
  v_ts     VARCHAR2(30);
  v_dump   VARCHAR2(100);
  v_log    VARCHAR2(100);
  v_id     NUMBER;
  v_exists BOOLEAN;
  v_len    PLS_INTEGER;
  v_blk    PLS_INTEGER;
  v_err    VARCHAR2(4000);
BEGIN
  v_ts   := TO_CHAR(SYSDATE,'YYYYMMDD_HH24MI');
  v_dump := 'FULLEXPDP11_5M_'||v_ts||'.DMP';
  v_log  := 'EXP_DATA11_5M_'||v_ts||'.LOG';
  SELECT SEQ_APP_BACKUP_HISTORY.NEXTVAL INTO v_id FROM dual;
  INSERT INTO APP_BACKUP_HISTORY(BACKUP_ID, DUMPFILE, LOGFILE, STARTED_ON, STATUS, BACKUP_TYPE)
  VALUES (v_id, v_dump, v_log, SYSDATE, 'RUNNING', '5MIN');
  COMMIT;
  BEGIN
    v_handle := DBMS_DATAPUMP.OPEN('EXPORT','SCHEMA',NULL,NULL,'LATEST');
    DBMS_DATAPUMP.ADD_FILE(v_handle, v_dump, 'BACKUP_DIR');
    DBMS_DATAPUMP.ADD_FILE(v_handle, v_log, 'BACKUP_DIR', NULL, DBMS_DATAPUMP.KU$_FILE_TYPE_LOG_FILE);
    DBMS_DATAPUMP.METADATA_FILTER(v_handle, 'SCHEMA_EXPR', 'IN (''ACCOUNTS'')');
    DBMS_DATAPUMP.START_JOB(v_handle);
    -- ملاحظة: الوسيط الثاني في 11gR2 هو job_state OUT VARCHAR2 وليس timeout
    DBMS_DATAPUMP.WAIT_FOR_JOB(v_handle, v_state);
    DBMS_DATAPUMP.DETACH(v_handle);
    v_handle := 0;
    IF v_state <> 'COMPLETED' THEN
      RAISE_APPLICATION_ERROR(-20001, 'Data Pump job ended with state ' || v_state);
    END IF;
    UTL_FILE.FGETATTR('BACKUP_DIR', v_dump, v_exists, v_len, v_blk);
    UPDATE APP_BACKUP_HISTORY SET STATUS='SUCCESS', FINISHED_ON=SYSDATE, FILE_BYTES=v_len WHERE BACKUP_ID=v_id;
    COMMIT;
  EXCEPTION WHEN OTHERS THEN
    v_err := SUBSTR(SQLERRM,1,1000)||' BT: '||SUBSTR(DBMS_UTILITY.FORMAT_ERROR_BACKTRACE,1,2900);
    BEGIN IF v_handle IS NOT NULL AND v_handle > 0 THEN DBMS_DATAPUMP.DETACH(v_handle); END IF; EXCEPTION WHEN OTHERS THEN NULL; END;
    UPDATE APP_BACKUP_HISTORY SET STATUS='FAILED', FINISHED_ON=SYSDATE, ERROR_MSG=v_err WHERE BACKUP_ID=v_id;
    COMMIT;
    RAISE;
  END;
  -- حذف أقدم النسخ الناجحة الزائدة عن p_keep من نوع 5MIN فقط (لا يمس نسخ 30MIN)
  FOR r IN (SELECT BACKUP_ID, DUMPFILE, LOGFILE FROM APP_BACKUP_HISTORY
            WHERE STATUS='SUCCESS' AND BACKUP_TYPE='5MIN' AND BACKUP_ID NOT IN
              (SELECT BACKUP_ID FROM (SELECT BACKUP_ID FROM APP_BACKUP_HISTORY WHERE STATUS='SUCCESS' AND BACKUP_TYPE='5MIN' ORDER BY BACKUP_ID DESC) WHERE ROWNUM <= p_keep)
            ORDER BY BACKUP_ID) LOOP
    BEGIN UTL_FILE.FREMOVE('BACKUP_DIR', r.DUMPFILE); EXCEPTION WHEN OTHERS THEN NULL; END;
    BEGIN UTL_FILE.FREMOVE('BACKUP_DIR', r.LOGFILE); EXCEPTION WHEN OTHERS THEN NULL; END;
    DELETE FROM APP_BACKUP_HISTORY WHERE BACKUP_ID = r.BACKUP_ID;
  END LOOP;
  COMMIT;
END;
/

-- المهمة المجدولة كل 5 دقائق
BEGIN
  DBMS_SCHEDULER.CREATE_JOB(
    job_name        => 'APP_ACCOUNTS_BACKUP_5M_JOB',
    job_type        => 'STORED_PROCEDURE',
    job_action      => 'APP_ACCOUNTS_BACKUP_5M',
    number_of_arguments => 0,
    start_date      => SYSTIMESTAMP,
    repeat_interval => 'FREQ=MINUTELY; INTERVAL=5',
    enabled         => TRUE,
    comments        => 'Automatic Data Pump export of ACCOUNTS schema every 5 minutes to BACKUP_DIR; keeps last 10 backups');
END;
/

-- استعلامات التحقق:
-- SELECT JOB_NAME, ENABLED, STATE, RUN_COUNT, FAILURE_COUNT, NEXT_RUN_DATE FROM USER_SCHEDULER_JOBS WHERE JOB_NAME='APP_ACCOUNTS_BACKUP_5M_JOB';
-- SELECT * FROM APP_BACKUP_HISTORY WHERE BACKUP_TYPE='5MIN' ORDER BY BACKUP_ID DESC;
-- SELECT LOG_DATE, STATUS, ERROR#, ADDITIONAL_INFO FROM USER_SCHEDULER_JOB_RUN_DETAILS WHERE JOB_NAME='APP_ACCOUNTS_BACKUP_5M_JOB' ORDER BY LOG_DATE DESC;

-- Rollback (اختياري):
-- BEGIN DBMS_SCHEDULER.DROP_JOB('APP_ACCOUNTS_BACKUP_5M_JOB'); END;
-- DROP PROCEDURE APP_ACCOUNTS_BACKUP_5M;
