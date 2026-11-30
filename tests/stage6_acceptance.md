# Stage 6 acceptance tests - v1.5.0

## Migration
- Run `database/006_stage6_audit_security.sql` once after migrations 001–005.
- Run `database/verify_stage6.sql`; confirm `audit_log` and `staff_login_throttles` exist.

## Authentication and HTTPS
- Set `APP_ENV=production`, a random `APP_SECRET` of at least 32 bytes and `APP_TIMEZONE=Europe/Sofia`.
- Confirm staff login over HTTPS works and login over plain HTTP is rejected.
- Confirm session cookie has `Secure`, `HttpOnly`, and `SameSite=Lax`.
- Confirm a session expires after the configured idle timeout and absolute lifetime.
- Change another staff member’s role, deactivate the account or reset its password; confirm their previous session is rejected on the next request.
- Confirm requests with a mismatched Origin scheme/host/port are rejected when an Origin header is present.
- Fail login repeatedly for one username/source address; confirm the 8th failed attempt blocks further attempts for 15 minutes by default.
- Confirm a successful login clears the throttle record.
- Confirm passwords and raw IP addresses are not in `audit_log` or `staff_login_throttles`.

## Staff administration
- Admin can create a cashier/admin profile with a 12+ character password.
- Password hashes are never returned by the staff list endpoint.
- Admin can change roles, activate/deactivate accounts and reset passwords.
- A user cannot disable/demote their own current admin profile.
- The last active admin cannot be demoted/deactivated.
- Cashier cannot access `staff_users` or mutate staff accounts (403).

## Audit log
- Successful and failed login attempts are recorded.
- Logout is recorded.
- Pre-order/desk order creation, payment outcomes, payment reconciliation, cancellation, stock adjustment, product/variant creation, product policy change and Pre-order toggle are recorded.
- Admin can filter and paginate audit entries.
- Cashier cannot access audit endpoint/module.
- Audit details contain no passwords, bearer tokens, DB credentials, raw IPs or QR payloads.
- Simulate audit insert failure in staging; confirm a completed payment response is not converted into an HTTP failure and the audit issue is written to PHP error log.

## Backup and restore
- Run `php tools/backup_database.php` from CLI; verify a `0600` custom-format dump is created outside DOCUMENT_ROOT.
- Run `php tools/restore_database.php /var/backups/preorder-shop/<backup>.dump` without `--apply`; confirm dry-run only.
- Restore into a disposable staging database using the restore procedure and verify the application, not into production as a test.
- Confirm backup retention removes only old `preorder-*.dump` regular files.

## Health and production headers
- Run `php tools/health_check.php`; resolve every failed check, including `proc_open`, `pg_dump` and `pg_restore` availability.
- If using separate operational database accounts, verify the backup account can dump all application objects and the restore account can restore into a disposable database.
- Confirm production API responses include `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Cache-Control: no-store` and HSTS over HTTPS.
- Confirm `/database`, `/tools`, `/tests`, `/docs`, `/config` and `/backend/config` cannot be downloaded through Apache.
- Confirm `POS_MOCK_ENABLED=0` in production.

## Existing business behaviour
- Re-run the existing Stage 2–5 acceptance scenarios.
- Run one controlled cash and one low-value card transaction on staging only.
- Confirm FIFO, reservation, receipt and payment finalization behaviour is unchanged.

## Static regression guards
- Run `php tests/stage6_static_security_test.php`; confirm auth session-version lookup, HSTS ordering, request correlation, restricted backup child environment and optional operational DB credentials remain wired.
