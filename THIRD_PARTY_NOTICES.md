# Third-party notices

## Vue.js 3.5.13

This project vendors the Vue.js full global production browser build at:

`frontend/vendor/vue/3.5.13/vue.global.prod.js`

The script is loaded locally by `frontend/index.html`. It includes Vue's runtime
and in-browser template compiler and does not require a CDN or another Vue
runtime file. The upstream version identifier is retained in the source header.

Vue.js is distributed under the MIT License. See the adjacent `LICENSE` file.

Upstream project: https://github.com/vuejs/core
Documentation: https://vuejs.org/
Package: https://www.npmjs.com/package/vue

The vendored build is pinned to 3.5.13. Updating Vue is an explicit dependency
update: replace the entire versioned directory with a verified official global
production build, update the script path and this notice, then run
`node tests/vue_local_bundle_test.js` and the full regression suite.

## Code 128 barcode renderer

`frontend/js/code128.js` is a small project-authored SVG renderer for the standardized Code 128-B symbology. It has no third-party runtime dependency and does not load code from a CDN. The codeword patterns are the standard Code 128 symbology data; the encoder, checksum calculation, SVG rendering and scanner integration were written for this project.

## qrcode-generator 2.0.4

`frontend/vendor/qrcode-generator/2.0.4/qrcode.js` is the unmodified `dist/qrcode.js` from the npm package `qrcode-generator` 2.0.4 by Kazuhiko Arase, distributed under the MIT License. It is loaded locally by `frontend/index.html` to draw the pre-order QR code in the browser. QR Code is a registered trademark of Denso Wave Incorporated.

Package: https://www.npmjs.com/package/qrcode-generator
