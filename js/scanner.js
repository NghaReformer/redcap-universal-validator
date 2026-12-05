/* js/scanner.js - the code scanner of the Universal REDCap Validation Toolkit.
 *
 * Loaded on the first press of a scan button, after js/camera.js. It reads
 * frames from the camera dialog, has them decoded off the page
 * (js/scanner-worker.js), and puts the code it reads into the field through
 * the engine's one writer (QRID_writeReturned): REDCap hears input and change
 * as from typing, its calculations and branching run, and the field's own
 * check judges the value as it would a typed one. Plan:
 * reports/camera-scan-plan-2026-12-04.md, Part A, sections 2 and 5.
 *
 * "single" mode: the first confirmed read inside the aiming frame replaces
 * the field's value, stops the camera and closes the dialog; two different
 * codes inside it are refused (the next tube's label).
 * "multiple" mode (a pooled field): the camera stays on and every new code
 * the screen shows (the picture box crops the frame's edges off), up to the
 * reader's limit of 255 a frame, is added to the end of the
 * field at once, in reading order (row by row), after the separator the
 * server chose (php/CodeScanner.php). The dialog lists the codes added, newest
 * first; a code already in the field is not added again; "Undo last" takes
 * the last one out; a box in the dialog adds a code by hand; once the field
 * holds the rule's expectedIds the camera stops. Which IDs a value holds is
 * the field's own pooled parser's answer (ctx.members), so "already in the
 * field" and "4 of 4" agree with the check under the box.
 *
 * Public: window.INSPIREUniversalValidator.scanner = { open, clean, formatName, appended, order, limits, isLinear }.
 */
(function () {
  'use strict';
  var NS = typeof window !== 'undefined' ? window.INSPIREUniversalValidator : null;
  if (!NS || NS.scanner || !NS.camera) return;

  /* A sentence in the page's language: the project's wording for the
     language on screen (setting camera-scan-text, js/engine.js scanText),
     else the English given here. {name} takes vars.name. Every key and its
     English are listed in php/scanner_text.json. */
  function T(key, def, vars) {
    if (typeof NS.scanText === 'function') return NS.scanText(key, def, vars);
    return String(def).replace(/\{([A-Za-z0-9_]+)\}/g, function (m, k) {
      return vars && Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : m;
    });
  }

  /* 1D formats carry no error correction: a read counts once the same text
     comes back on two frames in a row. 2D codes count on the first read. */
  var LINEAR = { Codabar: 1, Code39: 1, Code93: 1, Code128: 1, EAN8: 1, EAN13: 1, ITF: 1, UPCA: 1, UPCE: 1,
    DataBar: 1, DataBarExpanded: 1, DataBarLimited: 1, DXFilmEdge: 1 };
  var FORMAT_NAMES = { QRCode: 'QR code', MicroQRCode: 'Micro QR code', rMQRCode: 'rMQR code', DataMatrix: 'Data Matrix',
    Aztec: 'Aztec', PDF417: 'PDF417', MaxiCode: 'MaxiCode', Codabar: 'Codabar', Code39: 'Code 39', Code93: 'Code 93',
    Code128: 'Code 128', EAN8: 'EAN-8', EAN13: 'EAN-13', ITF: 'ITF', UPCA: 'UPC-A', UPCE: 'UPC-E',
    DataBar: 'DataBar', DataBarExpanded: 'DataBar Expanded', DataBarLimited: 'DataBar Limited' };
  /* An ID label is a few dozen characters; a long payload is the wrong code. */
  var MAX_CODE = 1000;
  /* The pause between two decodes of the live picture. */
  var TICK_MS = 80;
  /* The longest side a photo is read at. */
  var PHOTO_MAX = 2560;
  /* How long the worker may take to run its script before the page decodes
     itself; then how long it may take to fetch and start the reader (the
     .wasm is about 1 MB: a weak mobile link needs a minute); then how long
     one picture may take. tests/scanner_dom_js.cjs shortens them through
     INSPIREUniversalValidator.scanTiming. */
  var TIMING = NS.scanTiming || {};
  var WORKER_START_MS = TIMING.workerStart || 10000;
  var WORKER_READY_MS = TIMING.workerReady || 120000;
  var DECODE_MS = TIMING.decode || 8000;
  /* Multiple mode: a code in view is taken once. It counts again only after
     it has been out of view this long, so a label held in front of the
     camera is not added, or reported as already there, on every frame. */
  var HOLD_MS = 1500;
  /* Multiple mode: the most codes taken from one frame (the reader's own limit). */
  var MAX_PER_FRAME = 255;
  /* Single mode: the codes asked of the reader a frame. Only one inside the
     aiming frame counts, so the reader has to report the others to tell. */
  var MAX_SINGLE = 8;
  /* What a decoded text may not keep. Dashes the check reads as "-"
     (js/engine.js DASHES), so the stored value is the plain ID the check
     passed; format characters (zero-width, direction marks, the byte order
     mark, the soft hyphen) and C1 controls, which no label shows; other
     spaces become a space, other line ends a line feed. */
  var DASHES = /[\u2010\u2011\u2012\u2013\u2014\u2015\u2212]/g;
  var FORMAT_CHARS = /[\u00AD\u200B-\u200F\u202A-\u202E\u2060-\u2069\uFEFF\u0080-\u0084\u0086-\u009F]/g;
  var SPACES = /[\u00A0\u1680\u2000-\u200A\u202F\u205F\u3000]/g;
  var LINE_ENDS = /[\u0085\u2028\u2029]/g;

  function blockedText() {
    return T('scanner.blocked', 'Scanning is not available on this server. Type the code, or use a hand-held scanner.');
  }
  function failedText() {
    return T('scanner.loadFailed', 'The code reader did not load. Check the connection, then close this and press Scan again, or type the code.');
  }
  function stalledText() {
    return T('scanner.stalled', 'The code reader stopped answering. Close this and press Scan again, or type the code.');
  }
  /* A decoder WebAssembly may not run: a Content-Security-Policy without
     'wasm-unsafe-eval'. The reader's loader wraps the browser's CompileError
     ("RuntimeError: Aborted(CompileError: ...)"), so the name alone does not tell. */
  function isBlocked(err) {
    return !!err && /CompileError/.test(String(err.name || '') + ' ' + String(err.message || ''));
  }
  function named(name, message) {
    var e = new Error(message);
    e.name = name;
    return e;
  }

  var decoderLoading = null;   /* the decoder, shared by every scan of the page visit */
  var decoderBlocked = null;   /* the CompileError, kept for the page visit: no second download */

  function warn(text) {
    if (typeof console !== 'undefined' && console.warn) console.warn('Universal REDCap Validation Toolkit: ' + text);
  }
  function loadScript(src) {
    return new Promise(function (ok, no) {
      var s = document.createElement('script');
      s.src = src;
      s.onload = function () { ok(); };
      s.onerror = function () { no(new Error('did not load: ' + src)); };
      (document.head || document.body).appendChild(s);
    });
  }

  /* The decoder in a Web Worker: {decode(ImageData, max) -> Promise of the
     codes found, [] for none}. The worker has WORKER_START_MS to say it
     runs ("alive"), else the page decodes itself; then WORKER_READY_MS to
     fetch and start the reader, else a TimeoutError, with no second download
     in the page. A picture unanswered after DECODE_MS ends the worker: the
     decode rejects with a StalledError and the next press starts a new one. */
  function workerDecoder(assets) {
    return new Promise(function (ok, no) {
      var w;
      try { w = new window.Worker(assets.worker); } catch (e) { no(e); return; }
      var pending = {}, nextId = 1, alive = false, started = false, dead = false;
      function end() {
        dead = true;
        try { w.terminate(); } catch (e) { /* gone */ }
        if (decoderLoading === me) decoderLoading = null;
        for (var k in pending) { var p = pending[k]; delete pending[k]; clearTimeout(p.timer); p.no(named('StalledError', 'the code reader stopped answering')); }
      }
      /* cleared by the first "alive" or "ready" */
      var timer = setTimeout(function () {
        try { w.terminate(); } catch (e) { /* gone */ }
        no(new Error('the worker did not start'));
      }, WORKER_START_MS);
      var readyTimer = null;
      var me = null;
      w.onmessage = function (e) {
        var m = (e && e.data) || {};
        if (m.type === 'alive' || m.type === 'ready') {
          if (!alive) {
            alive = true;
            clearTimeout(timer);
            readyTimer = setTimeout(function () {
              if (started) return;
              try { w.terminate(); } catch (x) { /* gone */ }
              no(named('TimeoutError', 'the code reader did not finish loading'));
            }, WORKER_READY_MS);
          }
          if (m.type !== 'ready' || started) return;
          started = true;
          clearTimeout(readyTimer);
          me = decoderLoading;
          ok({
            decode: function (img, max) {
              return new Promise(function (res, rej) {
                if (dead) { rej(named('StalledError', 'the code reader stopped answering')); return; }
                var id = nextId++;
                pending[id] = { ok: res, no: rej, timer: setTimeout(end, DECODE_MS) };
                var buf = img.data.buffer;
                w.postMessage({ type: 'decode', id: id, width: img.width, height: img.height, buffer: buf, max: max || 1 }, [buf]);
              });
            },
            kind: 'worker'
          });
        } else if (m.type === 'failed') {
          clearTimeout(timer);
          clearTimeout(readyTimer);
          try { w.terminate(); } catch (x) { /* gone */ }
          no(named((m.error && m.error.name) || 'Error', m.error && m.error.message || 'the decoder did not start'));
        } else if (m.type === 'result' && pending[m.id]) {
          var p = pending[m.id];
          delete pending[m.id];
          clearTimeout(p.timer);
          p.ok(m.results || (m.result ? [m.result] : []));
        }
      };
      w.onerror = function (e) {
        if (started) return;
        clearTimeout(timer);
        clearTimeout(readyTimer);
        no(new Error('the worker failed: ' + (e && e.message || 'blocked')));
      };
      w.postMessage({ type: 'init', decoder: assets.decoder, wasm: assets.wasm });
    });
  }
  /* The decoder in the page, where no worker may start. */
  function pageDecoder(assets) {
    var have = NS.scanDecoder ? Promise.resolve() : loadScript(assets.worker);
    return have.then(function () {
      if (!NS.scanDecoder) throw new Error('the decoder did not load');
      return NS.scanDecoder.init(assets.decoder, assets.wasm);
    }).then(function () {
      var sd = NS.scanDecoder;
      return {
        decode: function (img, max) {
          if (typeof sd.decodeAll === 'function') return sd.decodeAll(img, max || 1);
          return sd.decode(img).then(function (r) { return r ? [r] : []; });
        },
        kind: 'page'
      };
    });
  }
  function decoder(assets) {
    if (decoderBlocked) return Promise.reject(decoderBlocked);
    if (decoderLoading) return decoderLoading;
    var viaWorker = typeof window.Worker === 'function' && !NS.scanDecoder
      ? workerDecoder(assets) : Promise.reject(new Error('no worker'));
    var loading = viaWorker.then(null, function (err) {
      /* WebAssembly itself is blocked: the page cannot do better. A reader
         still downloading on a slow link would only download again. */
      if (isBlocked(err) || (err && err.name === 'TimeoutError')) throw err;
      return pageDecoder(assets);
    });
    decoderLoading = loading;
    loading.then(null, function (err) {
      if (decoderLoading === loading) decoderLoading = null;   /* asked again on the next press */
      if (isBlocked(err)) decoderBlocked = err;
    });
    return loading;
  }

  /**
   * A decoded text as a field value, or why it is refused: {text} | {why}.
   * Control and format characters go (the GS between GS1 fields among
   * them), dashes become "-", other spaces a space; line breaks are kept as
   * one LF and only where the box can hold one. "<" and ">" are refused: no
   * ID holds them, and a value of the field may be piped into the page.
   * ctx.maxLength, the box's own limit (REDCap's @CHARLIMIT), refuses a
   * longer code in single mode.
   */
  function clean(text, ctx) {
    ctx = ctx || {};
    var t = String(text == null ? '' : text).replace(/\r\n?/g, '\n').replace(LINE_ENDS, '\n')
      .replace(DASHES, '-').replace(SPACES, ' ').replace(FORMAT_CHARS, '')
      .replace(/[\x00-\x09\x0B-\x1F\x7F]/g, '');
    t = t.replace(/^[ \n]+/, '').replace(/[ \n]+$/, '');
    if (!t) return { why: T('scanner.empty', 'That code holds no text. Scan another code.') };
    if (t.length > MAX_CODE) return { why: T('scanner.tooLong', 'That code is longer than 1,000 characters, so it is not an ID label. Scan the ID code.') };
    if (/[<>]/.test(t)) return { why: T('scanner.angle', 'That code holds "<" or ">", which an ID never does. Scan the ID code, or type it.') };
    if (t.indexOf('\n') >= 0 && (!ctx.textarea || ctx.mode === 'multiple')) {
      return { why: T('scanner.lineBreak', 'That code holds a line break, which this box cannot hold. Scan another code, or type the ID.') };
    }
    if (ctx.mode !== 'multiple' && typeof ctx.maxLength === 'number' && ctx.maxLength > 0 && t.length > ctx.maxLength) {
      return { why: T('scanner.overLimit', 'That code has {n} characters; this box takes at most {max}. Scan the ID code, or type it.', { n: t.length, max: ctx.maxLength }) };
    }
    return { text: t };
  }
  /* The field's value with one more code at its end, after the separator.
     Separator characters already at the end are not doubled: none of them
     can belong to an ID, since the server picks a separator the rule's
     parser drops (php/CodeScanner.php). */
  function appended(current, code, sep) {
    var base = String(current == null ? '' : current), end = base.length;
    while (end > 0 && sep.indexOf(base.charAt(end - 1)) >= 0) end--;
    base = base.slice(0, end);
    return base ? base + sep + code : code;
  }
  /* The codes of a value cut at the separator's characters, when no rule
     can read it (no rule applies right now, or two do). */
  function pieces(value, sep) {
    var out = [], cur = '', v = String(value == null ? '' : value);
    for (var i = 0; i < v.length; i++) {
      var ch = v.charAt(i);
      if (sep.indexOf(ch) >= 0) { if (cur) out.push(cur); cur = ''; } else cur += ch;
    }
    if (cur) out.push(cur);
    return out;
  }
  /* The codes of one frame in reading order: row by row from the top, left
     to right in a row, as the camera sees the labels. A webcam's picture is
     mirrored on screen, but a rack's positions (A1, A2, ...) are the ones on
     its label side, which the camera's own picture shows. Two codes are in
     one row when their centres are closer in height than half the taller of
     them. Codes the reader gave no place for keep the reader's order, after
     the others. */
  function order(list) {
    var placed = [], rest = [];
    for (var i = 0; i < list.length; i++) {
      var r = list[i];
      if (r && typeof r.x === 'number' && typeof r.y === 'number') placed.push(r); else rest.push(r);
    }
    placed.sort(function (a, b) { return a.y - b.y; });
    var rows = [], row = null;
    for (var j = 0; j < placed.length; j++) {
      var p = placed[j];
      var tol = Math.max(p.h || 0, row ? row.h : 0) / 2;
      if (row && p.y - row.y <= tol) { row.items.push(p); row.h = Math.max(row.h, p.h || 0); } else {
        row = { y: p.y, h: p.h || 0, items: [p] };
        rows.push(row);
      }
    }
    var out = [];
    rows.forEach(function (rw) {
      rw.items.sort(function (a, b) { return a.x - b.x; });
      out = out.concat(rw.items);
    });
    return out.concat(rest);
  }
  /* "A, B, C and 2 more" */
  function listed(codes) {
    var shown = codes.slice(0, 5).join(', ');
    return codes.length > 5 ? T('scanner.andMore', '{list} and {n} more', { list: shown, n: codes.length - 5 }) : shown;
  }
  function formatName(f) {
    return Object.prototype.hasOwnProperty.call(FORMAT_NAMES, f) ? FORMAT_NAMES[f] : String(f || '');
  }
  function shorten(v) {
    v = String(v).replace(/\s+/g, ' ').trim();
    return v.length > 60 ? v.slice(0, 57) + '…' : v;
  }
  function beep(audio) {
    if (!audio || typeof audio.createOscillator !== 'function') return;
    try {
      if (audio.state === 'suspended' && audio.resume) audio.resume();
      var o = audio.createOscillator(), g = audio.createGain();
      o.frequency.value = 880;
      g.gain.value = 0.08;
      o.connect(g);
      g.connect(audio.destination);
      o.start();
      o.stop(audio.currentTime + 0.08);
    } catch (e) { /* no sound: the picture and the status line say it */ }
  }

  /* A photo's width and height, read from its header without decoding its
     pixels, or null: a phone's 50 to 200 megapixel photo decoded whole needs
     hundreds of MB. */
  function photoSize(file) {
    return new Promise(function (ok) {
      var url = null, im, settled = false, timer = null;
      function done(v) {
        if (settled) return;
        settled = true;
        if (timer) clearTimeout(timer);
        if (url) try { URL.revokeObjectURL(url); } catch (e) { /* released */ }
        ok(v);
      }
      try {
        url = URL.createObjectURL(file);
        im = new Image();
        im.onload = function () { done(im.naturalWidth && im.naturalHeight ? { w: im.naturalWidth, h: im.naturalHeight } : null); };
        im.onerror = function () { done(null); };
        im.src = url;
      } catch (e) { done(null); return; }
      if (!settled) timer = setTimeout(function () { done(null); }, 3000);
    });
  }
  /* A photo as ImageData, whole and its centre half enlarged: {full, centre}.
     A photo larger than PHOTO_MAX is decoded at that size where the browser
     can (createImageBitmap's resizeWidth), else whole and then scaled. */
  function photoImages(file) {
    var bitmap = typeof window.createImageBitmap !== 'function' ? Promise.reject(new Error('no createImageBitmap'))
      : photoSize(file).then(function (size) {
        var o = { imageOrientation: 'from-image' };
        if (size && Math.max(size.w, size.h) > PHOTO_MAX) {
          /* one side only: the browser keeps the proportions, turned or not */
          o.resizeWidth = Math.max(1, Math.round(size.w * PHOTO_MAX / Math.max(size.w, size.h)));
          o.resizeQuality = 'high';
        }
        return window.createImageBitmap(file, o);
      }).then(null, function () { return window.createImageBitmap(file); });
    return bitmap.then(null, function () {
      return new Promise(function (ok, no) {
        var url = URL.createObjectURL(file), im = new Image();
        im.onload = function () { URL.revokeObjectURL(url); ok(im); };
        im.onerror = function () { URL.revokeObjectURL(url); no(new Error('not a picture this browser reads')); };
        im.src = url;
      });
    }).then(function (src) {
      var w = src.width || src.naturalWidth, h = src.height || src.naturalHeight;
      if (!w || !h) throw new Error('empty picture');
      var s = Math.min(1, PHOTO_MAX / Math.max(w, h));
      var cw = Math.max(1, Math.round(w * s)), ch = Math.max(1, Math.round(h * s));
      var c = document.createElement('canvas'), g = c.getContext('2d', { willReadFrequently: true });
      c.width = cw; c.height = ch;
      g.drawImage(src, 0, 0, cw, ch);
      var full = g.getImageData(0, 0, cw, ch);
      g.drawImage(src, w / 4, h / 4, w / 2, h / 2, 0, 0, cw, ch);
      var centre = g.getImageData(0, 0, cw, ch);
      if (src.close) try { src.close(); } catch (e) { /* released */ }
      return { full: full, centre: centre };
    });
  }

  /**
   * Scan into one field. ctx comes from js/engine.js QRID_scanOpen: field,
   * label, mode, separator, current, textarea, assets, video, stream, audio,
   * write(text), value(), editable(), done(reason), and for a pooled field
   * members(text) (the IDs the field's rule reads in text, [{id, valid}], or
   * null when no one rule applies now) and expected() (its expectedIds or null).
   */
  function open(ctx) {
    var dec = null, decFailed = null, done = false, finished = false, timer = null, tick = 0;
    /* per view (1: the whole frame, 2: its centre enlarged): format + text
       => on how many frames in a row it was read */
    var counts = { 1: Object.create(null), 2: Object.create(null) };
    var cam = null;
    var multi = ctx.mode === 'multiple' && typeof ctx.separator === 'string' && ctx.separator !== '';
    var added = [];                      /* multiple: {code, before, after, item}, oldest first */
    var heldAt = Object.create(null);    /* multiple: code => when it was last in view */
    var ui = multi ? panel() : null;
    var lastRead = null;                 /* single: the code written, for the engine to announce */
    var waitingPhoto = null;             /* a photo picked while the reader was loading */

    function finish(reason) {
      if (finished) return;
      finished = true;
      done = true;
      waitingPhoto = null;
      if (timer) { clearTimeout(timer); timer = null; }
      if (ctx.audio && typeof ctx.audio.close === 'function') { try { ctx.audio.close(); } catch (e) { /* closed */ } }
      if (ctx.done) ctx.done(reason, lastRead);
    }
    function failText() {
      return isBlocked(decFailed) ? blockedText() : decFailed && decFailed.name === 'StalledError' ? stalledText() : failedText();
    }
    function ready() {
      if (!dec || !cam || !cam.running) return;
      /* a field that holds its expectedIds already: the camera would only find codes it may not add */
      if (multi && full(ctx.value())) {
        cam.pause();
        cam.status(T('scanner.fullAlready', 'This field has every ID it expects already: {count}. The camera is off. Type a code below to add one anyway, or press Done.', { count: countText() }));
        return;
      }
      cam.status(multi ? T('scanner.pointMany', 'Point the camera at the codes. Every code in view is added by itself; press Done when the last one is in.')
        : T('scanner.pointOne', 'Point the camera at a code inside the frame. It is read by itself.'));
      loop();
    }
    function loop() {
      if (timer || done || !dec || !cam || !cam.running) return;
      timer = setTimeout(step, TICK_MS);
    }
    /* the box was locked while the dialog is open: no more reads, and the camera off */
    function locked() {
      cam.status(T('scanner.locked', 'This field cannot be changed now.'), true);
      if (timer) { clearTimeout(timer); timer = null; }
      cam.pause();
    }
    function step() {
      timer = null;
      if (done || !cam.running) return;
      if (!ctx.editable()) { locked(); return; }
      /* every other frame looks again at the centre, enlarged twice more:
         a small or far code reads there when the whole frame misses it */
      var view = (tick++ % 2 === 1 && cam.zoom() < 4) ? 2 : 1;
      var img = cam.frame(view);
      if (!img) { loop(); return; }
      /* single mode counts what is inside the aiming frame; multiple mode
         every code the person can see on the screen */
      var area = (multi ? img.view : img.aim) || null;
      dec.decode(img, multi ? MAX_PER_FRAME : MAX_SINGLE).then(function (list) {
        if (done) return;
        seen(list || [], view, area);
        loop();
      }, function (err) {
        if (done) return;
        if (err && err.name === 'StalledError') {
          /* the worker is gone: the next press starts a new one */
          dec = null;
          decFailed = err;
          cam.status(stalledText(), true);
          return;
        }
        loop();
      });
    }
    /* Whether a code's centre lies inside an area of the picture. A code
       the reader gave no place for counts as inside: nothing tells otherwise. */
    function inside(r, area) {
      if (!area || typeof r.x !== 'number' || typeof r.y !== 'number') return true;
      return r.x >= area.x0 && r.x <= area.x1 && r.y >= area.y0 && r.y <= area.y1;
    }
    /* The codes of one frame inside area (single mode: the aiming frame;
       multiple mode: the part of the frame on screen). A code counts once
       it was read on enough frames in a row in this view: one for a 2D
       code, two for a 1D code. Single mode reads nothing while two
       different codes are in the aiming frame: the next tube's code must
       not go in. */
    function seen(list, view, area) {
      var prev = counts[view], next = Object.create(null), confirmed = [];
      var shown = list.filter(function (r) { return r && inside(r, area); });
      var sorted = multi ? order(shown) : shown;
      if (!multi) {
        var texts = Object.create(null), distinct = 0;
        for (var d = 0; d < sorted.length; d++) {
          var tx = sorted[d] && typeof sorted[d].text === 'string' ? sorted[d].text : null;
          if (tx !== null && !texts[tx]) { texts[tx] = true; distinct++; }
        }
        if (distinct > 1) {
          counts[view] = next;
          cam.status(T('scanner.twoInFrame', 'Two codes are inside the frame. Move closer, so that only the one to read is inside.'), true);
          return;
        }
      }
      for (var i = 0; i < sorted.length; i++) {
        var r = sorted[i];
        if (!r || typeof r.text !== 'string') continue;
        var key = r.format + '\u0000' + r.text;
        if (next[key]) continue;                    /* the same code twice in one frame */
        next[key] = (prev[key] || 0) + 1;
        if (next[key] >= (LINEAR[r.format] ? 2 : 1)) confirmed.push(r);
      }
      counts[view] = next;
      if (!confirmed.length) return;
      if (multi) take(confirmed, 'live');
      else accept(confirmed[0].text, confirmed[0].format);
    }
    function signal() {
      cam.flash();
      beep(ctx.audio);
      /* Chrome refuses a buzz, with a console error, before the person has touched the page */
      var ua = navigator.userActivation;
      try { if (navigator.vibrate && !(ua && ua.hasBeenActive === false)) navigator.vibrate(60); } catch (e) { /* no vibration */ }
    }
    /* Single mode: the code replaces the value and the dialog closes. */
    function accept(text, format) {
      if (done) return false;
      var c = clean(text, ctx);
      if (c.why) {
        cam.status(c.why, true);
        return false;
      }
      if (!ctx.editable()) {
        cam.status(T('scanner.locked', 'This field cannot be changed now.'), true);
        return false;
      }
      signal();
      cam.status(format ? T('scanner.readAs', 'Read {code}, {format}.', { code: c.text, format: formatName(format) })
        : T('scanner.read', 'Read {code}.', { code: c.text }));
      ctx.write(c.text);
      lastRead = c.text;
      cam.close('read');
      return true;
    }

    /* ---- multiple mode ---- */
    function members(text) {
      if (typeof ctx.members !== 'function') return null;
      try { return ctx.members(text); } catch (e) { return null; }
    }
    function expected() {
      var n = typeof ctx.expected === 'function' ? ctx.expected() : null;
      return typeof n === 'number' && n > 0 ? n : null;
    }
    /* Why code may not go into a field holding cur ({why}), whether it is
       there already ({dup}), and what the rule makes of it ({ids}, null when
       no rule reads it). */
    function judge(code, cur) {
      var mine = members(code);
      if (mine) {
        if (mine.length > 1) return { why: T('scanner.manyIds', 'That code holds {n} IDs, so it was not added. Scan one ID at a time.', { n: mine.length }) };
        if (mine.length === 1) {
          var have = members(cur) || [];
          for (var i = 0; i < have.length; i++) if (have[i].id === mine[0].id) return { dup: true, ids: mine };
          return { ids: mine };
        }
      } else if (code.indexOf(ctx.separator) >= 0) {
        return { why: T('scanner.holdsSeparator', 'That code holds "{sep}", which this field puts between codes, so it would read as two. Type it instead.', { sep: ctx.separator.replace(/\n/g, '\\n') }) };
      }
      return { dup: pieces(cur, ctx.separator).indexOf(code) >= 0, ids: mine };
    }
    function countText() {
      var e = expected(), ids = e ? members(ctx.value()) : null;
      if (e && ids) return T('scanner.countOf', '{n} of {expected} IDs in this field', { n: ids.length, expected: e });
      return added.length === 1 ? T('scanner.countOne', '1 code added') : T('scanner.countMany', '{n} codes added', { n: added.length });
    }
    function full(value) {
      var e = expected(), ids = e ? members(value) : null;
      return !!(e && ids && ids.length >= e);
    }
    /* Codes read together (one frame, one photo) or one typed code, in
       reading order. Every new one goes in, after the separator, with one
       write for all of them; the dialog then says what happened to each.
       source: 'live' (the camera), 'photo' or 'typed'. True when any went in. */
    function take(items, source) {
      if (done) return false;
      var start = ctx.value(), cur = start, now = Date.now();
      var adds = [], dups = [], whys = [], over = 0;
      var limit = typeof ctx.maxLength === 'number' && ctx.maxLength > 0 ? ctx.maxLength : 0;
      for (var i = 0; i < items.length; i++) {
        var text = String(items[i].text);
        if (source === 'live') {
          var held = heldAt[text] !== undefined && now - heldAt[text] < HOLD_MS;
          heldAt[text] = now;
          if (held) continue;
        }
        var c = clean(text, ctx);
        if (c.why) { whys.push(c.why); continue; }
        var j = judge(c.text, cur);
        if (j.why) { whys.push(j.why); continue; }
        if (j.dup) { dups.push(c.text); continue; }
        /* the camera may see the next rack's tubes too; a code typed by hand is meant */
        if (source !== 'typed' && full(cur)) { over++; continue; }
        var next = appended(cur, c.text, ctx.separator);
        /* the box's own limit (REDCap's @CHARLIMIT): the browser would cut the value */
        if (limit && next.length > limit) {
          whys.push(T('scanner.fieldFull', 'Adding {code} would make the field longer than its limit of {max} characters.', { code: c.text, max: limit }));
          continue;
        }
        adds.push({ code: c.text, format: items[i].format, before: cur, after: next,
                    bad: !!(j.ids && (j.ids.length !== 1 || !j.ids[0].valid)) });
        cur = next;
      }
      if (!adds.length && !dups.length && !whys.length && !over) return false;   /* only codes still in view */
      if (adds.length) {
        if (!ctx.editable()) { cam.status(T('scanner.locked', 'This field cannot be changed now.'), true); return false; }
        ctx.write(cur);
        if (ctx.value() !== cur) { cam.status(T('scanner.locked', 'This field cannot be changed now.'), true); return false; }
        adds.forEach(function (a) {
          var item = document.createElement('li');
          item.textContent = a.code + (a.bad ? '  ✗ ' + T('scanner.listBad', 'not a valid ID for this field') : '');
          if (a.bad) item.className = 'uvcam-bad';
          ui.list.insertBefore(item, ui.list.firstChild);
          added.push({ code: a.code, before: a.before, after: a.after, item: item });
        });
        signal();
        show();
      }
      var bad = adds.filter(function (a) { return a.bad; }).map(function (a) { return a.code; });
      var said;
      if (adds.length === 1) {
        said = (adds[0].format ? T('scanner.readAs', 'Read {code}, {format}.', { code: adds[0].code, format: formatName(adds[0].format) })
          : T('scanner.added', 'Added {code}.', { code: adds[0].code })) + ' ' + countText() + '.';
        if (bad.length) said += ' ' + T('scanner.badOne', 'It is not a valid ID for this field: check the label.');
      } else if (adds.length) {
        said = T('scanner.readMany', 'Read {n} codes: {list}.', { n: adds.length, list: listed(adds.map(function (a) { return a.code; })) }) + ' ' + countText() + '.';
        if (bad.length) said += ' ' + T('scanner.badMany', 'Not a valid ID for this field: {list}. Check the labels.', { list: listed(bad) });
      }
      if (dups.length) {
        said = said ? said + ' ' + (dups.length === 1 ? T('scanner.dupOne', '1 was in the field already.') : T('scanner.dupMany', '{n} were in the field already.', { n: dups.length }))
                    : T('scanner.already', 'Already in this field: {list}.', { list: listed(dups) });
      }
      if (whys.length) said = said ? said + ' ' + T('scanner.notAdded', '{n} not added: {why}', { n: whys.length, why: whys[0] }) : whys[0];
      if (over) said = (said ? said + ' ' : '') + (over === 1 ? T('scanner.overOne', '1 more code was not added: the field has every ID it expects.')
        : T('scanner.overMany', '{n} more codes were not added: the field has every ID it expects.', { n: over }));
      if (adds.length && full(cur)) {
        cam.pause();
        if (timer) { clearTimeout(timer); timer = null; }
        said += ' ' + T('scanner.fullNow', 'That is every ID this field expects, so the camera is off. Press Done, or Undo last to scan again.');
      }
      cam.status(said, !adds.length || bad.length > 0);
      return adds.length > 0;
    }
    function undo() {
      if (done) return;
      var e = added[added.length - 1];
      if (!e) { cam.status(T('scanner.nothingToUndo', 'Nothing to undo.')); return; }
      if (!ctx.editable()) { cam.status(T('scanner.locked', 'This field cannot be changed now.'), true); return; }
      if (ctx.value() !== e.after) {
        cam.status(T('scanner.undoChanged', 'The field changed after the last code went in, so Undo last left it as it is. Edit the box after Done.'), true);
        return;
      }
      ctx.write(e.before);
      added.pop();
      if (e.item.parentNode) e.item.parentNode.removeChild(e.item);
      show();
      cam.status(T('scanner.undone', 'Took {code} out of the field.', { code: e.code }) + ' ' + countText() + '.');
      if (cam.paused && !full(ctx.value())) cam.resume();
    }
    function typed() {
      var v = ui.input.value;
      if (!String(v).replace(/\s+/g, '')) { cam.status(T('scanner.typeFirst', 'Type a code in the box first.'), true); return; }
      if (take([{ text: v, format: null }], 'typed')) ui.input.value = '';
      try { ui.input.focus(); } catch (e) { /* focus is best effort */ }
    }
    function show() {
      ui.count.textContent = countText();
      ui.undo.disabled = !added.length;
    }
    /* The list of codes, the count, the box for a code typed by hand, and Undo last. */
    function panel() {
      var p = document.createElement('div');
      p.className = 'uvcam-panel';
      var count = document.createElement('p');
      count.className = 'uvcam-count';
      var list = document.createElement('ol');
      list.className = 'uvcam-list';
      list.setAttribute('reversed', '');
      list.setAttribute('aria-label', T('scanner.listLabel', 'Codes added, newest first'));
      var row = document.createElement('div');
      row.className = 'uvcam-row uvcam-type';
      var label = document.createElement('label');
      label.textContent = T('scanner.typeLabel', 'Type a code');
      var input = document.createElement('input');
      input.type = 'text';
      input.setAttribute('autocomplete', 'off');
      input.setAttribute('spellcheck', 'false');
      input.id = 'uvcam-type-' + String(ctx.field).replace(/[^A-Za-z0-9_-]/g, '_');
      label.setAttribute('for', input.id);
      var addBtn = document.createElement('button');
      addBtn.type = 'button';
      addBtn.className = 'btn btn-defaultrc btn-sm uvcam-btn';
      addBtn.textContent = T('scanner.add', 'Add');
      row.appendChild(label);
      row.appendChild(input);
      row.appendChild(addBtn);
      p.appendChild(count);
      p.appendChild(list);
      p.appendChild(row);
      var undoBtn = document.createElement('button');
      undoBtn.type = 'button';
      undoBtn.className = 'btn btn-defaultrc btn-sm uvcam-btn';
      undoBtn.textContent = T('scanner.undo', 'Undo last');
      undoBtn.disabled = true;
      addBtn.addEventListener('click', function () { typed(); });
      input.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.keyCode !== 13) return;
        /* the dialog's own Enter: never the form's save */
        if (e.preventDefault) e.preventDefault();
        if (e.stopPropagation) e.stopPropagation();
        typed();
      });
      undoBtn.addEventListener('click', function () { undo(); });
      return { element: p, count: count, list: list, input: input, add: addBtn, undo: undoBtn };
    }

    /* A photo: every code in it (several in multiple mode), else in its
       centre enlarged. Single mode asks for one code: a photo with two
       different ones is refused, as two codes in the aiming frame are. A
       photo picked while the reader loads is read once it is ready. */
    function photo(file) {
      if (done) return;
      if (!dec) {
        if (decFailed) { cam.status(failText(), true); return; }
        waitingPhoto = file;
        cam.status(T('scanner.photoWaits', 'The code reader is loading. The photo is read as soon as it is ready.'));
        return;
      }
      var max = multi ? MAX_PER_FRAME : MAX_SINGLE;
      cam.status(T('scanner.readingPhoto', 'Reading the photo…'));
      photoImages(file).then(function (im) {
        return dec.decode(im.full, max).then(function (list) { return (list && list.length) ? list : dec.decode(im.centre, max); });
      }).then(function (list) {
        if (done) return;
        list = list || [];
        var distinct = Object.create(null), n = 0;
        list.forEach(function (r) { if (r && typeof r.text === 'string' && !distinct[r.text]) { distinct[r.text] = true; n++; } });
        if (!list.length) cam.status(T('scanner.photoNone', 'No code was found in the photo. Take it closer, with the code in the middle, and try again.'), true);
        else if (multi) take(order(list), 'photo');
        else if (n > 1) cam.status(T('scanner.photoTwo', 'The photo holds {n} different codes. Take it again with only the ID code in it.', { n: n }), true);
        else accept(list[0].text, list[0].format);
      }, function () {
        if (!done) cam.status(T('scanner.photoUnreadable', 'This picture cannot be read here. Take a new photo, or choose a JPEG or PNG picture.'), true);
      });
    }

    var label = ctx.label || ctx.field, note = '';
    if (multi) {
      var already = ctx.current ? members(ctx.current) : null;
      if (already && already.length) note = already.length === 1 ? T('scanner.addsToOne', 'Adds to the ID already in this field')
        : T('scanner.addsToMany', 'Adds to the {n} IDs already in this field', { n: already.length });
      else if (ctx.current) note = T('scanner.addsTo', 'Adds to {value}', { value: shorten(ctx.current) });
    } else if (ctx.current) note = T('scanner.replaces', 'Replaces {value}', { value: shorten(ctx.current) });
    cam = NS.camera.open({
      title: multi ? T('scanner.titleMany', 'Scan codes into {field}', { field: label }) : T('scanner.titleOne', 'Scan a code into {field}', { field: label }),
      note: note,
      video: ctx.video,
      stream: ctx.stream,
      photo: true,
      closeLabel: multi ? T('scanner.done', 'Done') : T('camera.close', 'Close'),
      panel: ui ? ui.element : null,
      actions: ui ? [ui.undo] : null,
      onPhoto: photo,
      onStart: function (info) {
        if (!info.ok || done) return;
        if (decFailed) cam.status(failText(), true);
        else if (!dec) cam.status(T('scanner.loading', 'Loading the code reader…'));
        else ready();
      },
      onClose: finish
    });
    if (ui) show();
    decoder(ctx.assets).then(function (d) {
      dec = d;
      if (done) return;
      ready();
      if (waitingPhoto) { var f = waitingPhoto; waitingPhoto = null; photo(f); }
    }, function (err) {
      decFailed = err || new Error('the code reader did not load');
      warn('the code reader did not load: ' + (err && (err.name + ': ' + err.message) || err));
      if (done) return;
      /* said over the camera's own words too: a photo cannot be read either */
      if (!cam.paused || waitingPhoto) cam.status(failText(), true);
      waitingPhoto = null;
    });
    return cam;
  }

  NS.scanner = {
    open: open, clean: clean, formatName: formatName, appended: appended, order: order,
    /* the time limits in force, in ms (NS.scanTiming overrides them; tests/scanner_dom_js.cjs pins the defaults) */
    limits: { workerStart: WORKER_START_MS, workerReady: WORKER_READY_MS, decode: DECODE_MS },
    /* whether a format needs two reads in a row (tests/scan_decoder_js.cjs checks the decoder's names) */
    isLinear: function (f) { return Object.prototype.hasOwnProperty.call(LINEAR, f); }
  };
})();
