'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const projectRoot = path.resolve(__dirname, '..');
const htmlPath = path.join(projectRoot, 'frontend', 'index.html');
const html = fs.readFileSync(htmlPath, 'utf8');

const scriptTags = [...html.matchAll(/<script\b[^>]*\bsrc=["']([^"']+)["'][^>]*>/gi)];
assert.equal(scriptTags.length, 4, 'The frontend should load exactly four local scripts: Vue, QR code, Code 128 and keyboard-wedge normalization.');

const vueTag = scriptTags.find(match => /vue\.global\.prod\.js$/.test(match[1]));
assert(vueTag, 'The local Vue bundle script tag is missing.');
const barcodeTag = scriptTags.find(match => /\.\/js\/code128\.js$/.test(match[1]));
assert(barcodeTag, 'The local Code 128 renderer script tag is missing.');
const keyboardTag = scriptTags.find(match => /\.\/js\/keyboard_wedge\.js$/.test(match[1]));
assert(keyboardTag, 'The local keyboard-wedge normalizer script tag is missing.');

const vueSrc = vueTag[1];
assert(!/^https?:\/\//i.test(vueSrc), 'Vue must not be loaded from a remote URL.');
const versionMatch = vueSrc.match(/^\.\/vendor\/vue\/(\d+\.\d+\.\d+)\/vue\.global\.prod\.js$/);
assert(versionMatch, 'Vue must use a versioned local vendor path.');
const expectedVueVersion = versionMatch[1];

const vuePath = path.resolve(path.dirname(htmlPath), vueSrc);
assert(vuePath.startsWith(path.join(projectRoot, 'frontend', 'vendor', 'vue') + path.sep), 'Vue bundle must stay inside the project vendor directory.');
assert(fs.existsSync(vuePath), `Missing local Vue bundle: ${vuePath}`);

const vueSource = fs.readFileSync(vuePath, 'utf8');
assert.match(vueSource.slice(0, 220), new RegExp('vue v' + expectedVueVersion.replace(/\./g, '\\.') , 'i'), 'Vendored Vue version header must match the pinned directory version.');

const sandbox = {
  console,
  setTimeout,
  clearTimeout,
  setInterval,
  clearInterval,
  Promise,
  Map,
  Set,
  WeakMap,
  WeakSet,
  Symbol,
  Array,
  Object,
  Number,
  String,
  Boolean,
  RegExp,
  Date,
  Error,
  JSON,
  Math,
  Reflect,
  Proxy,
  Intl,
  BigInt,
  parseInt,
  parseFloat,
  isNaN,
  encodeURIComponent,
  decodeURIComponent,
};
sandbox.globalThis = sandbox;
vm.runInNewContext(vueSource, sandbox, { filename: 'vue.global.prod.js', timeout: 5000 });

assert.equal(sandbox.Vue?.version, expectedVueVersion, 'Vue global should expose the version pinned in the local path.');
assert.equal(typeof sandbox.Vue?.createApp, 'function', 'Vue createApp API is required.');
assert.equal(typeof sandbox.Vue?.compile, 'function', 'Full global build with in-browser template compiler is required.');
assert.equal(typeof sandbox.Vue?.reactive, 'function', 'Vue reactivity API is required.');

const localScriptReferences = scriptTags.map(match => match[1]);
assert(localScriptReferences.every(src => !/^https?:\/\//i.test(src)), 'No external script references are allowed in the app shell.');
const barcodePath = path.resolve(path.dirname(htmlPath), barcodeTag[1]);
assert(barcodePath.startsWith(path.join(projectRoot, 'frontend', 'js') + path.sep), 'Barcode renderer must be served from the local frontend/js directory.');
assert(fs.existsSync(barcodePath), `Missing local Code 128 renderer: ${barcodePath}`);
const keyboardPath = path.resolve(path.dirname(htmlPath), keyboardTag[1]);
assert(keyboardPath.startsWith(path.join(projectRoot, 'frontend', 'js') + path.sep), 'Keyboard-wedge normalizer must be served locally.');
assert(fs.existsSync(keyboardPath), `Missing local keyboard-wedge normalizer: ${keyboardPath}`);

console.log('[PASS] Vue is loaded from the local versioned asset.');
console.log('[PASS] Vue version: ' + sandbox.Vue.version);
console.log('[PASS] Global createApp, compile and reactive APIs are available.');
console.log('[PASS] Local Code 128 renderer and keyboard-wedge normalizer are bundled; no remote script dependency remains.');
