/*
 * js/temporal_ocr_worker.js - OCR phase O0 spike worker. TEMPORARY: never ships, delete from the
 * server after the spike (reports/ocr-scan-feasibility-2026-12-05.md, section 11).
 *
 * A classic Worker: REDCap pages are not cross-origin isolated, so ONNX Runtime runs on one
 * thread, here, off the page's main thread. Messages:
 *   {type: 'init', urls: {...}, sha256: {...}, variant}  -> {type: 'ready', load: {...}} or {type: 'error'}
 *   {type: 'frame', id, width, height, gray (ArrayBuffer), rule, mode, detLimit} -> {type: 'frame', id, out}
 * Every file comes from the module folder on the REDCap server; nothing is fetched elsewhere.
 */
/* global importScripts, ort, TemporalOCR */
'use strict';
var ocr = null;

function hex(buf) {
  var b = new Uint8Array(buf), s = '';
  for (var i = 0; i < b.length; i++) s += (b[i] < 16 ? '0' : '') + b[i].toString(16);
  return s;
}
/* fetch one file, timed, with its status, type, size and sha256 */
function get(name, url, want, asText, load) {
  var t0 = performance.now();
  var rec = { url: url };
  load.files[name] = rec;
  return fetch(url, { credentials: 'same-origin' }).then(function (r) {
    rec.status = r.status;
    rec.contentType = r.headers.get('content-type');
    rec.contentEncoding = r.headers.get('content-encoding');
    if (!r.ok) throw new Error(name + ' answered HTTP ' + r.status);
    return r.arrayBuffer();
  }).then(function (buf) {
    rec.bytes = buf.byteLength;
    rec.fetchMs = Math.round(performance.now() - t0);
    var hashed = crypto.subtle ? crypto.subtle.digest('SHA-256', buf).then(function (h) {
      rec.sha256Matches = want ? hex(h) === want : null;
      if (want && !rec.sha256Matches) throw new Error(name + ' is not the pinned file (sha256 differs)');
    }) : Promise.resolve(rec.sha256Matches = 'no crypto.subtle');
    return hashed.then(function () { return asText ? new TextDecoder().decode(buf) : new Uint8Array(buf); });
  });
}

function init(m) {
  var load = { files: {}, variant: m.variant };
  var t0 = performance.now(), u = m.urls, h = m.sha256 || {};
  /* the module's own check algorithms: js/engine.js leaves its core as QRCheck before the part
     that needs a page (window) throws here; the spike only reads QRCheck */
  try { importScripts(u.engine); } catch (e) { load.engineNote = String(e && e.message || e).slice(0, 160); }
  var Q = self.QRCheck || (self.INSPIREUniversalValidator && self.INSPIREUniversalValidator.engine);
  if (!Q || !Q.ALGORITHMS) throw new Error('js/engine.js gave no QRCheck core: ' + (load.engineNote || ''));
  load.algorithms = Object.keys(Q.ALGORITHMS);
  importScripts(u.pipeline);
  var tScript = performance.now();
  importScripts(u.ort);
  load.ortScriptMs = Math.round(performance.now() - tScript);
  load.ortVersion = ort.env && ort.env.versions ? ort.env.versions.web || ort.env.versions.common : null;
  ort.env.wasm.numThreads = 1;
  ort.env.wasm.proxy = false;
  load.simd = typeof WebAssembly === 'object' && WebAssembly.validate(new Uint8Array([0, 97, 115, 109, 1, 0, 0, 0, 1, 5, 1, 96, 0, 1, 123, 3, 2, 1, 0, 10, 10, 1, 8, 0, 65, 0, 253, 15, 253, 98, 11]));
  return Promise.all([
    get('wasm', u.wasm, h.wasm, false, load),
    get('det', u.det, h.det, false, load),
    get('rec', u.rec, h.rec, false, load),
    get('dict', u.dict, h.dict, true, load),
    get('mjs', u.mjs, h.mjs, false, load)
  ]).then(function (got) {
    load.allFetchedMs = Math.round(performance.now() - t0);
    /* ONNX Runtime gets the .wasm bytes from here (no fetch of its own, no MIME type needed) and
       imports its JavaScript glue from the module folder, saved there as .js */
    ort.env.wasm.wasmBinary = got[0];
    ort.env.wasm.wasmPaths = { mjs: u.mjs };
    ocr = TemporalOCR.create(ort, { check: Q, detBytes: got[1], recBytes: got[2], ymlText: got[3] });
    var tS = performance.now();
    return ocr.load().then(function (s) {
      load.detSessionMs = s.detSessionMs; load.recSessionMs = s.recSessionMs;
      load.sessionsMs = Math.round(performance.now() - tS);
      load.readyMs = Math.round(performance.now() - t0);
      load.classes = ocr.labels.length;
      /* every file this worker fetched must come from the page's own server */
      load.outsideRequests = [];
      try {
        performance.getEntriesByType('resource').forEach(function (e) {
          try { if (new URL(e.name, self.location.href).origin !== self.location.origin) load.outsideRequests.push(e.name); } catch (x) { load.outsideRequests.push(String(e.name)); }
        });
      } catch (x) { load.outsideRequests = 'not measurable here'; }
      return load;
    });
  });
}

self.onmessage = function (ev) {
  var m = ev.data || {};
  if (m.type === 'init') {
    var p;
    try { p = init(m); } catch (e) { p = Promise.reject(e); }
    p.then(function (load) { self.postMessage({ type: 'ready', load: load }); },
      function (e) { self.postMessage({ type: 'error', error: String(e && e.message || e), stack: String(e && e.stack || '').slice(0, 600) }); });
  } else if (m.type === 'frame') {
    if (!ocr) { self.postMessage({ type: 'frame', id: m.id, error: 'not ready' }); return; }
    var img = { width: m.width, height: m.height, data: new Uint8Array(m.gray) };
    ocr.frame(img, m.rule, m.mode, m.detLimit).then(function (out) {
      self.postMessage({ type: 'frame', id: m.id, out: out });
    }, function (e) { self.postMessage({ type: 'frame', id: m.id, error: String(e && e.message || e) }); });
  }
};
