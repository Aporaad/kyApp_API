-- =====================================================================
-- 20_auto_backup_accounts.sql
-- نسخ احتياطي تلقائي لمخطط ACCOUNTS كل 30 دقيقة عبر DBMS_SCHEDULER + DBMS_DATAPUMP
-- Automatic 30-minute Data Pump backup of the ACCOUNTS schema
-- (مكافئ لأمر: expdp system/axa@orcl schemas=accounts directory=BACKUP_DIR ...)
-- تاريخ الإنشاء: 2026-12-19 — Buffy (Freebuff)
-- تحديث 2026-12-19: عمود BACKUP_TYPE في APP_BACKUP_HISTORY لفصل نسخ 30MIN عن 5MIN
-- =====================================================================

-- 1) جدول سجل النسخ الاحتياطي (مشترك بين جدولتي الـ 30 دقيقة والـ 5 دقائق)
CREATE TABLE APP_BACKUP_HISTORY (
  BACKUP_ID   NUMBER        PRIMARY KEY,
  DUMPFILE    VARCHAR2(100) NOT NULL,
  LOGFILE     VARCHAR2(100),
  STARTED_ON  DATE,
  FINISHED_ON DATE,
  STATUS      VARCHAR2(20),
  ERROR_MSG   VARCHAR2(4000),
  FILE_BYTES  NUMBER,
  BACKUP_TYPE VARCHAR2(10)  DEFAULT '30MIN'
);

CREATE SEQUENCE SEQ_APP_BACKUP_HISTORY START WITH 1 INCREMENT BY 1 NOCACHE;

-- 2) الإجراء الذي ينفذ التصدير + يحتفظ بآخر p_keep نسخة من نوع 30MIN (الافتراضي 8)
CREATE OR REPLACE PROCEDURE APP_ACCOUNTS_BACKUP(p_keep IN NUMBER DEFAULT 8) AS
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
  v_dump := 'FULLEXPDP11_'||v_ts||'.DMP';
  v_log  := 'EXP_DATA11_'||v_ts||'.LOG';
  SELECT SEQ_APP_BACKUP_HISTORY.NEXTVAL INTO v_id FROM dual;
  INSERT INTO APP_BACKUP_HISTORY(BACKUP_ID, DUMPFILE, LOGFILE, STARTED_ON, STATUS, BACKUP_TYPE)
  VALUES (v_id, v_dump, v_log, SYSDATE, 'RUNNING', '30MIN');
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
  -- حذف أقدم النسخ الناجحة الزائدة عن p_keep من نوع 30MIN فقط (لا يمس نسخ 5MIN)
  FOR r IN (SELECT BACKUP_ID, DUMPFILE, LOGFILE FROM APP_BACKUP_HISTORY
            WHERE STATUS='SUCCESS' AND BACKUP_TYPE='30MIN' AND BACKUP_ID NOT IN
              (SELECT BACKUP_ID FROM (SELECT BACKUP_ID FROM APP_BACKUP_HISTORY WHERE STATUS='SUCCESS' AND BACKUP_TYPE='30MIN' ORDER BY BACKUP_ID DESC) WHERE ROWNUM <= p_keep)
            ORDER BY BACKUP_ID) LOOP
    BEGIN UTL_FILE.FREMOVE('BACKUP_DIR', r.DUMPFILE); EXCEPTION WHEN OTHERS THEN NULL; END;
    BEGIN UTL_FILE.FREMOVE('BACKUP_DIR', r.LOGFILE); EXCEPTION WHEN OTHERS THEN NULL; END;
    DELETE FROM APP_BACKUP_HISTORY WHERE BACKUP_ID = r.BACKUP_ID;
  END LOOP;
  COMMIT;
END;
/

-- 3) المهمة المجدولة كل 30 دقيقة
BEGIN
  DBMS_SCHEDULER.CREATE_JOB(
    job_name        => 'APP_ACCOUNTS_BACKUP_JOB',
    job_type        => 'STORED_PROCEDURE',
    job_action      => 'APP_ACCOUNTS_BACKUP',
    number_of_arguments => 0,
    start_date      => SYSTIMESTAMP,
    repeat_interval => 'FREQ=MINUTELY; INTERVAL=30',
    enabled         => TRUE,
    comments        => 'Automatic Data Pump export of ACCOUNTS schema every 30 minutes to BACKUP_DIR; keeps last 8 backups');
END;
/

-- استعلامات التحقق:
-- SELECT JOB_NAME, ENABLED, STATE, RUN_COUNT, FAILURE_COUNT, NEXT_RUN_DATE FROM USER_SCHEDULER_JOBS WHERE JOB_NAME='APP_ACCOUNTS_BACKUP_JOB';
-- SELECT * FROM APP_BACKUP_HISTORY ORDER BY BACKUP_ID DESC;
-- SELECT LOG_DATE, STATUS, ERROR#, ADDITIONAL_INFO FROM USER_SCHEDULER_JOB_RUN_DETAILS WHERE JOB_NAME='APP_ACCOUNTS_BACKUP_JOB' ORDER BY LOG_DATE DESC;
-- DIR = C:\ultramsg-bridge\public (BACKUP_DIR)

-- Rollback (اختياري):
-- BEGIN DBMS_SCHEDULER.DROP_JOB('APP_ACCOUNTS_BACKUP_JOB'); END;
-- DROP PROCEDURE APP_ACCOUNTS_BACKUP;
-- DROP SEQUENCE SEQ_APP_BACKUP_HISTORY;
-- DROP TABLE APP_BACKUP_HISTORY;
