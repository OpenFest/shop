'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const html = fs.readFileSync(path.join(__dirname, '..', 'frontend', 'index.html'), 'utf8');
const marker = '    handleGlobalKeydown(event) {';
const start = html.indexOf(marker);
assert.notEqual(start, -1, 'handleGlobalKeydown method must exist');

const openBrace = html.indexOf('{', start);
let depth = 0;
let closeBrace = -1;
for (let i = openBrace; i < html.length; i += 1) {
  if (html[i] === '{') depth += 1;
  else if (html[i] === '}') {
    depth -= 1;
    if (depth === 0) {
      closeBrace = i;
      break;
    }
  }
}
assert.notEqual(closeBrace, -1, 'Could not locate end of key handler');

const methodSource = html.slice(start, closeBrace + 1);
const componentMethods = new Function(`return ({ ${methodSource} });`)();
const handleGlobalKeydown = componentMethods.handleGlobalKeydown;

function makeContext(overrides = {}) {
  const calls = [];
  const context = {
    authenticated: true,
    mode: 'desk',
    internalTab: 'orders',
    confirmationOpen: false,
    orderDetailOpen: false,
    selectedProduct: null,
    productEditorOpen: false,
    canAccessInternalTab(tab) { return tab === 'desk'; },
    captureDeskScannerKey() { return false; },
    focusDeskSearch() { calls.push('focus'); },
    switchInternalTab(tab) {
      calls.push(`switch:${tab}`);
      this.internalTab = tab;
      if (tab === 'desk') this.focusDeskSearch();
    },
    closeOrderConfirmation() { calls.push('escape:confirmation'); },
    closeOrderDetail() { calls.push('escape:order'); },
    closeProductDetail() { calls.push('escape:product'); },
    closeProductEditor() { calls.push('escape:editor'); },
    calls,
    ...overrides,
  };
  return context;
}

function fire(context, key = 'F2', extra = {}) {
  let prevented = false;
  handleGlobalKeydown.call(context, {
    key,
    repeat: false,
    preventDefault() { prevented = true; },
    ...extra,
  });
  return prevented;
}

let context = makeContext({ internalTab: 'orders' });
assert.equal(fire(context), true, 'F2 should prevent browser default on internal pages');
assert.deepEqual(context.calls, ['switch:desk', 'focus'], 'F2 from Orders should switch to Desk and focus search');
console.log('[PASS] F2 from another internal tab switches to Desk and focuses search');

context = makeContext({ internalTab: 'statistics' });
fire(context);
assert.deepEqual(context.calls, ['switch:desk', 'focus'], 'F2 from an admin tab should switch to Desk and focus');
console.log('[PASS] F2 from admin modules switches to Desk and focuses search');

context = makeContext({ internalTab: 'desk' });
fire(context);
assert.deepEqual(context.calls, ['focus'], 'F2 on Desk should only focus search');
console.log('[PASS] F2 on Desk focuses search without changing tab');

context = makeContext({ internalTab: 'orders' });
fire(context, 'F2', { target: { tagName: 'INPUT' } });
assert.deepEqual(context.calls, ['switch:desk', 'focus'], 'F2 should work while another module input has focus');
console.log('[PASS] F2 works while an input on another module has focus');

context = makeContext({ authenticated: false, internalTab: 'orders' });
assert.equal(fire(context), false, 'Unauthenticated F2 must not be intercepted');
assert.deepEqual(context.calls, [], 'Unauthenticated user must not navigate to Desk');
console.log('[PASS] F2 does nothing for unauthenticated users');

context = makeContext({ mode: 'storefront', authenticated: true, internalTab: 'desk' });
assert.equal(fire(context), false, 'Public storefront F2 must not be intercepted');
assert.deepEqual(context.calls, [], 'Public storefront must not expose internal navigation');
console.log('[PASS] F2 does nothing on the public storefront');

context = makeContext({ internalTab: 'orders', orderDetailOpen: true });
assert.equal(fire(context), true, 'F2 is prevented while a dialog is open');
assert.deepEqual(context.calls, [], 'F2 must not navigate behind an open dialog');
console.log('[PASS] F2 does not navigate behind an open dialog');

context = makeContext({ internalTab: 'orders' });
fire(context, 'F2', { repeat: true });
assert.deepEqual(context.calls, [], 'Key repeat must not trigger repeated navigation');
console.log('[PASS] Held F2 key does not trigger repeated navigation');

context = makeContext({ confirmationOpen: true });
fire(context, 'Escape');
assert.deepEqual(context.calls, ['escape:confirmation'], 'Existing Escape behaviour must remain intact');
console.log('[PASS] Existing Escape shortcuts are preserved');

console.log('All F2 global-focus functional tests passed.');
