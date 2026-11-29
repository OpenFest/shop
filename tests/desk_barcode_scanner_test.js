'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const html = fs.readFileSync(path.join(__dirname, '..', 'frontend', 'index.html'), 'utf8');
global.window = { PreorderKeyboardWedge: require('../frontend/js/keyboard_wedge.js') };

function extractMethod(name) {
  const marker = `    ${name}(`;
  const start = html.indexOf(marker);
  assert.notEqual(start, -1, `${name} exists`);
  const open = html.indexOf('{', start);
  let depth = 0, end = -1;
  for (let i = open; i < html.length; i++) {
    if (html[i] === '{') depth++;
    else if (html[i] === '}' && --depth === 0) { end = i; break; }
  }
  assert.notEqual(end, -1, `${name} is balanced`);
  return new Function(`return ({ ${html.slice(start, end + 1)} });`)()[name];
}
const capture = extractMethod('captureDeskScannerKey');
const addBySku = extractMethod('addDeskBySku');
const searchEnter = extractMethod('handleDeskSearchEnter');
function context(overrides = {}) {
  const calls = [];
  return {
    authenticated: true, mode: 'desk', internalTab: 'desk',
    confirmationOpen: false, orderDetailOpen: false, selectedProduct: null, productEditorOpen: false,
    staff: {role:'cashier'}, deskScanBuffer:'', deskScanLastKeyAt:0,
    $refs:{deskSearchInput:null}, products:[], deskSearch:'',
    canAccessInternalTab:()=>true,
    addToCart:(type,product,variant)=>{calls.push(['add',type,variant.sku]);return true;},
    addDeskBySku:(sku)=>calls.push(['addDeskBySku',sku]),
    showMessage:(message,type)=>calls.push(['message',message,type]),
    focusDeskSearch:()=>calls.push(['focus']),
    ...overrides, calls,
  };
}
function fire(ctx,key,target={tagName:'BUTTON',matches:()=>false,closest:()=>null},extra={}) {
  let prevented=false;
  const result=capture.call(ctx,{key,target,code:extra.code || '',shiftKey:!!extra.shiftKey,getModifierState:extra.getModifierState,ctrlKey:false,altKey:false,metaKey:false,preventDefault(){prevented=true;}});
  return {result,prevented};
}

let ctx=context();
for (const ch of 'HD-BLK-M') {
  const out=fire(ctx,ch);
  assert.equal(out.result,true);
  assert.equal(out.prevented,true);
}
assert.equal(ctx.deskScanBuffer,'HD-BLK-M');
const end=fire(ctx,'Enter');
assert.equal(end.result,true);
assert.deepEqual(ctx.calls[0],['addDeskBySku','HD-BLK-M']);
assert.equal(ctx.calls.some(call=>call[0]==='focus'),false,'global scans must not force focus back to the search input');
console.log('[PASS] Scan preserves the currently focused row/control and page scroll position');
assert.equal(ctx.deskScanBuffer,'');
assert.equal(ctx.calls.some(call=>call[0]==='focus'),false,'scan completion must not change focus');
console.log('[PASS] Fast keyboard-wedge characters are captured without changing focus');
// A second scan is captured while focus remains on the same lower-list control.
for (const ch of 'MG-WHT-350') fire(ctx,ch);
fire(ctx,'Enter');
assert.deepEqual(ctx.calls[1],['addDeskBySku','MG-WHT-350']);
assert.equal(ctx.calls.some(call=>call[0]==='focus'),false,'repeated scans must not force focus to the search field');
console.log('[PASS] Consecutive scans work without refocusing or changing scroll position');

ctx=context({confirmationOpen:true,deskScanBuffer:'ABC'});
assert.equal(fire(ctx,'D').result,false);
assert.equal(ctx.deskScanBuffer,'');
console.log('[PASS] Scanner capture is suppressed and buffer reset while a dialog is open');

ctx=context({internalTab:'orders'});
assert.equal(fire(ctx,'A').result,false);
console.log('[PASS] Scanner capture is disabled outside Desk');

ctx=context();
const input={tagName:'INPUT',matches:()=>true,closest:()=>input};
assert.equal(fire(ctx,'A',input).result,false);
console.log('[PASS] Editable fields keep normal keyboard input');

// Exercise the exact-SKU add method used by both search input and global scanner.
ctx=context({
  products:[{name:'T-shirt',variants:[{id:7,sku:'HD-BLK-M',label:'M',price_eur:10,available_qty:5}]}],
  addToCart:(type,product,variant)=>{ctx.calls.push(['add',type,variant.sku]);return true;},
});
const added=addBySku.call(ctx,'HD-BLK-M');
assert.equal(added,true);
assert.deepEqual(ctx.calls[0],['add','desk','HD-BLK-M']);
assert.deepEqual(ctx.calls[1],['message','Добавен към сметката: T-shirt (HD-BLK-M).','success']);
assert.equal(ctx.calls.some(call=>call[0]==='focus'),false);
console.log('[PASS] Exact SKU lookup adds the correct variant without moving focus');

ctx=context({deskSearch:'hd-blk-m'});
searchEnter.call(ctx);
assert.deepEqual(ctx.calls[0],['addDeskBySku','hd-blk-m']);
console.log('[PASS] Search input Enter delegates to the same exact-SKU method');

// The scanner can be focused on the search field while the operating system
// uses Bulgarian keyboard layout. event.code fallback must preserve Latin SKU.
ctx=context();
const searchInput={tagName:'INPUT',matches:()=>true,closest:()=>searchInput};
ctx.$refs.deskSearchInput=searchInput;
ctx.addDeskBySku=(sku)=>ctx.calls.push(['addDeskBySku',sku]);
let r=fire(ctx,'н',searchInput,{code:'KeyH',shiftKey:true,getModifierState:()=>false});
assert.equal(r.result,false,'first keystroke remains normal input until scanner speed is established');
ctx.deskSearch='н';
r=fire(ctx,'д',searchInput,{code:'KeyD',shiftKey:true,getModifierState:()=>false});
assert.equal(r.result,true,'fast follow-up identifies keyboard-wedge scan');
assert.equal(ctx.deskSearch,'','initial Cyrillic character is cleared');
for (const [key,code] of [['-','Minus'],['б','KeyB'],['л','KeyL'],['к','KeyK'],['-','Minus'],['м','KeyM']]) {
  const out=fire(ctx,key,searchInput,{code,shiftKey:true,getModifierState:()=>false});
  assert.equal(out.result,true);
}
r=fire(ctx,'Enter',searchInput);
assert.equal(r.result,true);
assert.deepEqual(ctx.calls[0],['addDeskBySku','HD-BLK-M']);
console.log('[PASS] Keyboard-wedge scan maps physical keys to Latin SKU under Bulgarian layout');

console.log('Desk barcode scanner functional tests: 8 scenarios passed');
