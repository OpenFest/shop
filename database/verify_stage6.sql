-- Run after 006_stage6_audit_security.sql.
SELECT to_regclass('public.audit_log') AS audit_log_table,
       to_regclass('public.staff_login_throttles') AS login_throttle_table;

SELECT indexname
FROM pg_indexes
WHERE schemaname = 'public'
  AND tablename IN ('audit_log', 'staff_login_throttles')
ORDER BY tablename, indexname;

SELECT column_name, data_type, is_nullable
FROM information_schema.columns
WHERE table_schema = 'public' AND table_name = 'audit_log'
ORDER BY ordinal_position;
