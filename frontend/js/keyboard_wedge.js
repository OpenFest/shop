/*
 * Keyboard-wedge scanner key normalization.
 * Uses event.key when it is printable ASCII; otherwise maps event.code to
 * US-layout ASCII so scanner input keeps the encoded SKU characters even
 * when the operator's active keyboard layout is Cyrillic.
 */
(function (global) {
  'use strict';

  function character(event) {
    if (!event) return '';
    if (typeof event.key === 'string' && /^[\x20-\x7E]$/.test(event.key)) return event.key;

    const code = String(event.code || '');
    const shift = !!event.shiftKey;
    const caps = typeof event.getModifierState === 'function' && event.getModifierState('CapsLock');
    const upper = shift !== !!caps;
    const letter = /^Key([A-Z])$/.exec(code);
    if (letter) return upper ? letter[1] : letter[1].toLowerCase();

    const digit = /^Digit([0-9])$/.exec(code);
    if (digit) {
      if (!shift) return digit[1];
      return ')!@#$%^&*('[Number(digit[1])];
    }

    const numpad = /^Numpad([0-9])$/.exec(code);
    if (numpad) return numpad[1];

    const punctuation = {
      Space: [' ', ' '],
      Minus: ['-', '_'],
      Equal: ['=', '+'],
      BracketLeft: ['[', '{'],
      BracketRight: [']', '}'],
      Backslash: ['\\', '|'],
      Semicolon: [';', ':'],
      Quote: ["'", '"'],
      Backquote: ['`', '~'],
      Comma: [',', '<'],
      Period: ['.', '>'],
      Slash: ['/', '?'],
    };
    if (punctuation[code]) return punctuation[code][shift ? 1 : 0];
    return '';
  }

  const api = Object.freeze({ character });
  global.PreorderKeyboardWedge = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
