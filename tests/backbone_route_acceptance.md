# Hidden staff entry - acceptance checklist

1. Open `/frontend/` in a private/incognito browser. Only the customer storefront is visible; there is no link or tab to the staff area.
2. Inspect the storefront top bar. It contains no `Вътрешна част` switch or link to `/backbone`.
3. Open `/backbone` directly. Apache serves the same frontend shell internally while the browser address remains `/backbone`.
4. Without an authenticated staff session, `/backbone` shows the existing staff login screen.
5. Log in with an existing admin account. Existing session, CSRF and session-version handling work unchanged; the admin modules appear.
6. Log in with an existing cashier account. Only Гише and Поръчки appear, preserving the current role restrictions.
7. Refresh `/backbone` while authenticated. The staff session is restored as before.
8. Log out. The browser remains on `/backbone` and displays the staff login screen.
9. Open `/frontend/` while a staff session exists. It still shows only the public storefront; an authenticated cookie does not reveal the internal UI there.
10. Call an admin-only API action directly as an unauthenticated user or cashier. The API must continue returning 401/403 as applicable; knowing `/backbone` must not grant access.
11. Test `/backbone/` with trailing slash; it should load the same staff entry.
12. Confirm Vue and API requests resolve from `/frontend/` and `/backend/api.php`, respectively.
