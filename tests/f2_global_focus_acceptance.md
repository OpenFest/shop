# F2 global focus - acceptance tests

Run as an authenticated user at `/backbone`.

1. Open **Поръчки**, press F2: the active module changes to **Гише** and the SKU/product search input receives focus.
2. Repeat from **Каталог**, **Склад**, **Плащания**, **Статистики**, **Екип** and **Одит** using an admin account.
3. Repeat from **Поръчки** using a cashier account.
4. While on **Гише**, press F2: the search input receives focus again without changing the current cart.
5. While focused in a search/filter input on another module, press F2: navigation to **Гише** still works (F2 is a non-text accelerator).
6. With the order confirmation, order detail, product detail or product editor dialog open, press F2: the dialog stays open and navigation does not happen.
7. Hold F2 down: repeated keydown events do not trigger repeated tab switches.
8. On the public `/frontend/` storefront, F2 does not expose or navigate to the staff area.
9. After logout, F2 does not navigate to the internal Desk.

Automated source regression: `php tests/f2_global_focus_test.php`.
