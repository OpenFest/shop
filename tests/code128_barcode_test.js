'use strict';
const assert = require('node:assert/strict');
const Code128 = require('../frontend/js/code128.js');

// A known Code 128-B sequence for SKU HD-BLK-M, including checksum and stop.
assert.deepEqual(
  Code128.encode('HD-BLK-M'),
  [104, 40, 36, 13, 34, 44, 43, 13, 45, 84, 106]
);
assert.equal(Code128.encode('tbruxxl').at(0), 104, 'starts in Code Set B');
assert.equal(Code128.encode('tbruxxl').at(-1), 106, 'ends with STOP');
assert.equal(Code128.encode(''), null, 'empty SKU is not encoded');
assert.equal(Code128.encode('ХУДИ'), null, 'non-ASCII SKU is not encoded');
assert.equal(Code128.encode('A'.repeat(65)), null, 'SKU over database limit is not encoded');

const svg = Code128.toSvg('HD-BLK-M');
assert.match(svg, /^<svg /);
assert.match(svg, /viewBox="0 0 /);
assert.match(svg, /<rect width="100%" height="100%" fill="#fff"\/>/, 'white background preserves scanner contrast');
assert.match(svg, /shape-rendering="crispEdges"/);
assert.ok((svg.match(/<rect x=/g) || []).length > 20, 'barcode contains bars');
assert.match(Code128.toDataUri('HD-BLK-M'), /^data:image\/svg\+xml;charset=UTF-8,/);
assert.equal(Code128.toSvg('SKU-😀'), '', 'unsupported Unicode returns no barcode');

// Screen geometry: integer-pixel modules and a bounded width for typical SKUs.
assert.equal(Code128.moduleCount('OF-MUG-BROKEN'), 198);
assert.deepEqual(Code128.screenMetrics('OF-MUG-BROKEN'), {
  modules: 198, moduleWidth: 3, width: 594, height: 42,
});
assert.equal(Code128.moduleCount('OF-BAG'), 121);
assert.deepEqual(Code128.screenMetrics('OF-BAG'), {
  modules: 121, moduleWidth: 4, width: 484, height: 42,
});
const longSvg = Code128.toSvg('OF-MUG-BROKEN');
assert.match(longSvg, /width=\"594\" height=\"42\"/);
assert.match(longSvg, /preserveAspectRatio=\"none\"/);
assert.match(longSvg, /fill=\"#000\"/);
const longViewBox = Number(longSvg.match(/viewBox=\"0 0 (\d+) 42\"/)[1]);
const longIntrinsicWidth = Number(longSvg.match(/<svg[^>]*width=\"(\d+)\"/)[1]);
assert.equal(longIntrinsicWidth / longViewBox, 3, 'long SKU has exactly 3 CSS pixels per module');
const shortSvg = Code128.toSvg('OF-BAG');
const shortViewBox = Number(shortSvg.match(/viewBox=\"0 0 (\d+) 42\"/)[1]);
const shortIntrinsicWidth = Number(shortSvg.match(/<svg[^>]*width=\"(\d+)\"/)[1]);
assert.equal(shortIntrinsicWidth / shortViewBox, 4, 'short SKU has exactly 4 CSS pixels per module');
assert.deepEqual(Code128.screenMetrics('TBR-OPENFEST-2026-XXL'), { modules: 286, moduleWidth: 2, width: 572, height: 42 });
console.log('Code 128 barcode tests passed, including screen module geometry');
