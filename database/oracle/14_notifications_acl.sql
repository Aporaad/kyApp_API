-- =====================================================================
-- 14_notifications_acl.sql — منح UTL_HTTP لعنوان خادم Laravel
-- Grant the ACCOUNTS schema the right to call the Laravel ingest endpoint.
--
-- ⚠️ يُنفَّذ بصلاحية DBA (مثل SYS) — وليس من مخطط ACCOUNTS.
-- يُنفَّذ فقط بعد التحقق من عدم وجود ACL قائم يغطي المضيف نفسه
-- (نظام واتساب يرسل عبر 127.0.0.1:2785 — تحقّق أولاً).
-- Requires DBA privileges. Check existing ACLs for the host first.
-- =====================================================================

-- 1) تحقق قبل التنفيذ (يُشغَّل كـ DBA):
--    SELECT host, lower_port, upper_port, acl FROM dba_network_acls;
--    SELECT acl, principal, privilege FROM dba_network_acl_privileges
--     WHERE principal = 'ACCOUNTS';

-- 2) المنح — Oracle 11g:
BEGIN
  DBMS_NETWORK_ACL_ADMIN.assign_acl(
    acl         => 'ky_notifications_acl.xml',
    host        => '192.168.0.11',
    lower_port  => 8000,
    upper_port  => 8000);
  COMMIT;
END;
/

BEGIN
  DBMS_NETWORK_ACL_ADMIN.add_privilege(
    acl         => 'ky_notifications_acl.xml',
    principal   => 'ACCOUNTS',
    is_grant    => TRUE,
    privilege   => 'connect');
  DBMS_NETWORK_ACL_ADMIN.add_privilege(
    acl         => 'ky_notifications_acl.xml',
    principal   => 'ACCOUNTS',
    is_grant    => TRUE,
    privilege   => 'resolve');
  COMMIT;
END;
/

-- 3) تحقق بعد التنفيذ (كـ DBA):
--    SELECT host, lower_port, upper_port, acl FROM dba_network_acls
--     WHERE host = '192.168.0.11';

-- ملاحظة: إن وُجد ACL قائم يغطي 192.168.0.11 (أو *:0-65535) بميزة connect
-- للمخطط ACCOUNTS فلا حاجة لهذا السكربت إطلاقاً — اختبر بـ:
--   SELECT KY_NOTIFICATIONS.GET_CONFIG('API_BASE_URL') FROM dual;
--   ثم استدعاء KY_NOTIFICATIONS.PUSH_QUEUE يدوياً بوجود Laravel يعمل.
