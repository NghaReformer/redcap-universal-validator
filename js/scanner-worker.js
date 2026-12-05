/* js/scanner-worker.js - reads QR codes and barcodes from pictures with the
 * vendored zxing-wasm reader (js/vendor/zxing-wasm/, pinned by
 * tools/vendor_pins.json).
 *
 * js/scanner.js starts it as a Web Worker, so decoding never holds up the
 * page. Where a page may not start a worker (a Content Security Policy
 * without worker-src), scanner.js loads this same file into the page, and it
 * publishes the same two functions as INSPIREUniversalValidator.scanDecoder.
 *
 * The .wasm is fetched from the module folder and handed to the reader as
 * bytes; locateFile answers the module's own URL, so the reader never asks
 * its default CDN. Pictures are read where they are and dropped: nothing is
 * sent, stored or logged.
 *
 * Worker messages in: {type:"init", decoder, wasm}, {type:"decode", id,
 * width, height, buffer, max}. Out: {type:"alive"} as soon as init arrives
 * (the page then knows the worker runs, and waits longer for the .wasm on a
 * slow link), {type:"ready"}, {type:"failed", error},
 * {type:"result", id, result, results}: results lists up to max codes found
 * in the picture (one when max is not given), each {text, format, x, y, w,
 * h, a} with x, y its centre, w, h its size in the picture's pixels and a
 * the angle of its top edge; result is the first of them, or null.
 */
(function (root) {
  'use strict';
  var Z = null;
  var ready = null;

  function named(name, message) {
    var e = new Error(message);
    e.name = name;
    return e;
  }
  function errorOf(e) {
    return { name: (e && e.name) || 'Error', message: String((e && e.message) || e) };
  }

  /* Fetch the .wasm, load the reader script, start the reader. A failure is
     asked again on the next call. */
  function prepare(decoderUrl, wasmUrl, loadScript) {
    if (ready) return ready;
    ready = root.fetch(wasmUrl, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw named('MissingError', 'the decoder file answered HTTP ' + r.status);
      return r.arrayBuffer();
    }).then(function (buf) {
      return loadScript(decoderUrl).then(function () {
        Z = root.ZXingWASM;
        if (!Z || typeof Z.prepareZXingModule !== 'function') throw named('MissingError', 'the decoder script did not load');
        return Z.prepareZXingModule({
          overrides: {
            wasmBinary: buf,
            /* asked even when the bytes are given: never the CDN */
            locateFile: function (p) { return /\.wasm$/.test(p) ? wasmUrl : p; }
          },
          fireImmediately: true
        });
      });
    });
    ready.then(null, function () { ready = null; Z = null; });
    return ready;
  }

  /* The reader's own limit on codes in one picture. */
  var MAX_SYMBOLS = 255;
  /* Where a code sits in the picture, from its four corners, and the angle
     of its top edge in radians (y down), which js/scanner.js reads to put a
     rack held askew back in row order. */
  function placed(out, pos) {
    var c = pos ? [pos.topLeft, pos.topRight, pos.bottomRight, pos.bottomLeft] : [];
    var xs = [], ys = [];
    for (var i = 0; i < c.length; i++) {
      if (c[i] && typeof c[i].x === 'number' && typeof c[i].y === 'number') { xs.push(c[i].x); ys.push(c[i].y); }
    }
    if (xs.length !== 4) return out;
    out.x = (xs[0] + xs[1] + xs[2] + xs[3]) / 4;
    out.y = (ys[0] + ys[1] + ys[2] + ys[3]) / 4;
    out.w = Math.max.apply(null, xs) - Math.min.apply(null, xs);
    out.h = Math.max.apply(null, ys) - Math.min.apply(null, ys);
    out.a = Math.atan2(ys[1] - ys[0], xs[1] - xs[0]);
    return out;
  }
  /* Up to max codes read in the picture (1 when max is not given), as the reader found them. */
  function decodeAll(img, max) {
    if (!Z) return Promise.reject(named('NotReadyError', 'the decoder is not ready'));
    var n = Math.max(1, Math.min(MAX_SYMBOLS, Math.floor(Number(max) || 1)));
    return Z.readBarcodes(img, { tryHarder: true, maxNumberOfSymbols: n }).then(function (list) {
      var out = [];
      for (var i = 0; i < (list || []).length && out.length < n; i++) {
        var r = list[i];
        if (r && r.isValid !== false && typeof r.text === 'string' && r.text !== '') {
          out.push(placed({ text: r.text, format: String(r.format || '') }, r.position));
        }
      }
      return out;
    });
  }
  /* The first code read in the picture, or null. */
  function decode(img) {
    return decodeAll(img, 1).then(function (list) { return list[0] || null; });
  }

  var inWorker = typeof root.importScripts === 'function' && typeof root.document === 'undefined';
  if (inWorker) {
    var load = function (u) {
      try { root.importScripts(u); return Promise.resolve(); } catch (e) { return Promise.reject(e); }
    };
    root.onmessage = function (e) {
      var m = (e && e.data) || {};
      if (m.type === 'init') {
        root.postMessage({ type: 'alive' });
        prepare(m.decoder, m.wasm, load).then(function () {
          root.postMessage({ type: 'ready' });
        }, function (x) {
          root.postMessage({ type: 'failed', error: errorOf(x) });
        });
      } else if (m.type === 'decode') {
        var img;
        try {
          img = new root.ImageData(new Uint8ClampedArray(m.buffer), m.width, m.height);
        } catch (x) {
          root.postMessage({ type: 'result', id: m.id, result: null, error: errorOf(x) });
          return;
        }
        decodeAll(img, m.max).then(function (list) {
          root.postMessage({ type: 'result', id: m.id, result: list[0] || null, results: list });
        }, function (x) {
          root.postMessage({ type: 'result', id: m.id, result: null, results: [], error: errorOf(x) });
        });
      }
    };
  } else if (root.INSPIREUniversalValidator && !root.INSPIREUniversalValidator.scanDecoder) {
    var loadInPage = function (src) {
      return new Promise(function (ok, no) {
        if (root.ZXingWASM) { ok(); return; }
        var s = root.document.createElement('script');
        s.src = src;
        s.onload = function () { ok(); };
        s.onerror = function () { no(named('MissingError', 'did not load: ' + src)); };
        (root.document.head || root.document.body).appendChild(s);
      });
    };
    root.INSPIREUniversalValidator.scanDecoder = {
      init: function (decoderUrl, wasmUrl) { return prepare(decoderUrl, wasmUrl, loadInPage); },
      decode: decode,
      decodeAll: decodeAll
    };
  }
})(typeof self !== 'undefined' ? self : this);
