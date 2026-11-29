/*
 * Lightweight Code 128-B SVG renderer.
 * Encodes printable ASCII SKU values (characters 32–126), including the
 * mandatory modulo-103 checksum and standard 10-module quiet zones.
 * Screen output uses integer-width modules to avoid fractional resampling.
 * No CDN, npm runtime, canvas or external dependency is required.
 */
(function (global) {
  'use strict';

  const PATTERNS = ["212222","222122","222221","121223","121322","131222","122213","122312","132212","221213","221312","231212","112232","122132","122231","113222","123122","123221","223211","221132","221231","213212","223112","312131","311222","321122","321221","312212","322112","322211","212123","212321","232121","111323","131123","131321","112313","132113","132311","211313","231113","231311","112133","112331","132131","113123","113321","133121","313121","211331","231131","213113","213311","213131","311123","311321","331121","312113","312311","332111","314111","221411","431111","111224","111422","121124","121421","141122","141221","112214","112412","122114","122411","142112","142211","241211","221114","413111","241112","134111","111242","121142","121241","114212","124112","124211","411212","421112","421211","212141","214121","412121","111143","111341","131141","114113","114311","411113","411311","113141","114131","311141","411131","211412","211214","211232","2331112"];
  const START_B = 104;
  const STOP = 106;
  const QUIET_ZONE = 10;
  const SVG_HEIGHT = 42;
  const VIEWBOX_HEIGHT = 42;
  const MAX_SCREEN_WIDTH = 640;
  const MODULE_WIDTH_LARGE = 4;
  const MODULE_WIDTH_COMPACT = 3;
  const MODULE_WIDTH_VERY_LONG = 2;

  function encode(value) {
    const text = String(value ?? '');
    if (!text || text.length > 64) return null;

    const data = [];
    for (let i = 0; i < text.length; i++) {
      const code = text.charCodeAt(i);
      if (code < 32 || code > 126) return null;
      data.push(code - 32);
    }

    let checksum = START_B;
    for (let i = 0; i < data.length; i++) checksum += (i + 1) * data[i];
    checksum %= 103;

    return [START_B, ...data, checksum, STOP];
  }

  function moduleCount(value) {
    const codewords = encode(value);
    if (!codewords) return 0;

    let total = QUIET_ZONE * 2;
    for (const codeword of codewords) {
      const pattern = PATTERNS[codeword];
      if (!pattern) return 0;
      for (let i = 0; i < pattern.length; i++) total += Number(pattern[i]);
    }
    return total;
  }

  function screenMetrics(value) {
    const modules = moduleCount(value);
    if (!modules) return null;

    // Keep modules on an integer CSS-pixel grid. Short codes use 4 px/module; medium codes use 3 px/module; very long codes use
    // 2 px/module to keep the barcode within the cashier's available column.
    const moduleWidth = modules * MODULE_WIDTH_LARGE <= MAX_SCREEN_WIDTH
      ? MODULE_WIDTH_LARGE
      : modules * MODULE_WIDTH_COMPACT <= MAX_SCREEN_WIDTH
        ? MODULE_WIDTH_COMPACT
        : MODULE_WIDTH_VERY_LONG;

    return Object.freeze({
      modules,
      moduleWidth,
      width: modules * moduleWidth,
      height: SVG_HEIGHT,
    });
  }

  function toSvg(value) {
    const codewords = encode(value);
    const metrics = screenMetrics(value);
    if (!codewords || !metrics) return '';

    let x = QUIET_ZONE;
    const bars = [];
    for (const codeword of codewords) {
      const pattern = PATTERNS[codeword];
      if (!pattern) return '';
      let isBar = true;
      for (let i = 0; i < pattern.length; i++) {
        const width = Number(pattern[i]);
        if (isBar) bars.push(`<rect x="${x}" y="1" width="${width}" height="40"/>`);
        x += width;
        isBar = !isBar;
      }
    }

    const totalWidth = x + QUIET_ZONE;
    if (totalWidth !== metrics.modules) return '';

    // Explicit intrinsic dimensions plus preserveAspectRatio="none" make the
    // module width exactly 3 or 4 CSS px. CSS must not stretch this image.
    return `<svg xmlns="http://www.w3.org/2000/svg" width="${metrics.width}" height="${SVG_HEIGHT}" viewBox="0 0 ${totalWidth} ${VIEWBOX_HEIGHT}" preserveAspectRatio="none" role="img" aria-label="Code 128 barcode for SKU" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/><g fill="#000">${bars.join('')}</g></svg>`;
  }

  function toDataUri(value) {
    const svg = toSvg(value);
    return svg ? `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}` : '';
  }

  const api = Object.freeze({
    encode,
    moduleCount,
    screenMetrics,
    toSvg,
    toDataUri,
    symbology: 'Code 128-B',
  });
  global.PreorderCode128 = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
