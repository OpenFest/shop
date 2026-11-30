# Local Vue bundle acceptance - v1.7.2

- [ ] Open the storefront with external network access disabled; the Vue application still initializes.
- [ ] In browser DevTools Network, confirm Vue loads from `/vendor/vue/<pinned-version>/vue.global.prod.js` on the same origin.
- [ ] Confirm there is no request to `unpkg.com`, `jsdelivr.net`, `cdnjs.com` or another CDN for Vue.
- [ ] Verify the frontend, product detail modal, image gallery, cart and order confirmation dialog still work.
- [ ] Verify the staff login and internal tabs load normally.
- [ ] Confirm browser console has no Vue runtime errors.
- [ ] If the project is deployed below a subdirectory, verify the relative path `./vendor/vue/<pinned-version>/vue.global.prod.js` resolves under that same frontend directory.
