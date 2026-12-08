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
 * the field's value, stops the camera and closes the dialog. A code the
 * field's own rule finds no ID in (ctx.verdict: a rack's EAN-13, a URL) is
 * refused, and the camera stays on. When two or more IDs are inside the
 * frame, the picture holds still and the person taps the one to put in, on
 * the picture or in a list under it (review U-4).
 * "multiple" mode (a pooled field): the camera stays on and every new code
 * the screen shows (the picture box crops the frame's edges off), up to the
 * reader's limit of 255 a frame, is added to the end of the
 * field at once, in reading order (row by row), after the separator the
 * server chose (php/CodeScanner.php). The dialog lists the codes added, newest
 * first; a code already in the field is not added again; "Undo last" takes
 * the last one out; a box in the dialog adds a code by hand; once the field
 * holds the rule's expectedIds the camera stops, and a frame with more new
 * codes than the field still takes adds none of them. Which IDs a value holds is
 * the field's own pooled parser's answer (ctx.members), so "already in the
 * field" and "4 of 4" agree with the check under the box.
 *
 * Public: window.INSPIREUniversalValidator.scanner = { open, clean, formatName, appended, order, limits, isLinear, twoReads }.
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

  /* Every 1D format the reader names (zxing-wasm 3.1.8). */
  var LINEAR = { Codabar: 1, Code39: 1, Code39Std: 1, Code39Ext: 1, Code32: 1, PZN: 1, Code93: 1, Code128: 1,
    ITF: 1, ITF14: 1, DataBar: 1, DataBarOmni: 1, DataBarStk: 1, DataBarStkOmni: 1, DataBarLtd: 1, DataBarExp: 1,
    DataBarExpStk: 1, DataBarExpanded: 1, DataBarLimited: 1, EANUPC: 1, EAN13: 1, EAN8: 1, EAN5: 1, EAN2: 1,
    ISBN: 1, UPCA: 1, UPCE: 1, Telepen: 1, TelepenAlpha: 1, TelepenNumeric: 1, DXFilmEdge: 1 };
  /* The 1D formats that count only once the same text comes back on a
     second look: no check character, or one the format leaves optional
     (Codabar, Code 39 and the codes built on it, ITF), or too few bars to
     tell (the EAN add-ons). The reader already wants two scan lines of a 1D
     code to agree, and Code 128, Code 93, EAN/UPC, DataBar and Telepen carry
     a check character, so they count on the first look, as 2D codes do
     (review U-2: every Code 128 label took three decodes). */
  var TWO_READS = { Codabar: 1, Code39: 1, Code39Std: 1, Code39Ext: 1, Code32: 1, PZN: 1, ITF: 1, ITF14: 1,
    EAN2: 1, EAN5: 1, DXFilmEdge: 1 };
  /* Format names that are names in every language. The QR names hold the
     word "code" and come from the wording (formatName). */
  var FORMAT_NAMES = { DataMatrix: 'Data Matrix', Aztec: 'Aztec', AztecCode: 'Aztec', AztecRune: 'Aztec Rune',
    PDF417: 'PDF417', CompactPDF417: 'Compact PDF417', MicroPDF417: 'MicroPDF417', MaxiCode: 'MaxiCode',
    Codabar: 'Codabar', Code39: 'Code 39', Code39Std: 'Code 39', Code39Ext: 'Code 39 Extended', Code32: 'Code 32',
    PZN: 'PZN', Code93: 'Code 93', Code128: 'Code 128', EAN8: 'EAN-8', EAN13: 'EAN-13', EAN5: 'EAN-5', EAN2: 'EAN-2',
    EANUPC: 'EAN/UPC', ISBN: 'ISBN', ITF: 'ITF', ITF14: 'ITF-14', UPCA: 'UPC-A', UPCE: 'UPC-E',
    DataBar: 'DataBar', DataBarOmni: 'DataBar', DataBarStk: 'DataBar Stacked', DataBarStkOmni: 'DataBar Stacked',
    DataBarLtd: 'DataBar Limited', DataBarLimited: 'DataBar Limited', DataBarExp: 'DataBar Expanded',
    DataBarExpanded: 'DataBar Expanded', DataBarExpStk: 'DataBar Expanded Stacked', Telepen: 'Telepen',
    TelepenAlpha: 'Telepen', TelepenNumeric: 'Telepen', DXFilmEdge: 'DX film edge' };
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
  function timing(name, ms) { return typeof TIMING[name] === 'number' && TIMING[name] >= 0 ? TIMING[name] : ms; }
  /* No code anywhere in view this long after the camera starts, before
     anything was read: a hint on distance and light (review U-12). */
  var HINT_MS = timing('hint', 4000);
  /* Nothing read and nothing pressed this long: the camera turns off, for
     the battery and for what it sees (review U-13). */
  var IDLE_MS = timing('idle', 60000);
  /* Single mode: how long the green box stays on the code read before the
     dialog closes; the value is in the field already (review U-7). */
  var READ_HOLD_MS = timing('readHold', 250);
  /* A refusal still in view sounds again only after this long (review U-7). */
  var CHIME_MS = 4000;
  /* Multiple mode: a code in view is taken once. It counts again only after
     it has been out of view this long, or for 2.5 looks at the same part of
     the picture when the looks come slower than that (a slow phone: review
     P3W-11), at most HOLD_MAX_MS. Time with the camera off does not count
     (P3W-4). So a label held in front of the camera is not added, or
     reported as already there, on every frame. */
  var HOLD_MS = 1500;
  var HOLD_MAX_MS = 10000;
  /* The codes asked of the reader a frame: its own limit. Multiple mode
     takes them all; single mode keeps the one inside the aiming frame, so
     the reader has to report every code to tell, the aimed one among them
     when a rack is in view (P3W-5). */
  var MAX_CODES = 255;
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
    return T('scanner.loadFailed', 'The code reader did not load. Check the connection, then press Reload the code reader, or type the code.');
  }
  function stalledText() {
    return T('scanner.stalled', 'The code reader stopped answering. Press Reload the code reader, or type the code.');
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
   * ctx.maxLength, the box's own limit (REDCap's @CHARLIMIT: the box's
   * maxlength, or the server's config.charLimits where REDCap 17 sets none),
   * refuses a longer code in single mode.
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
    /* A pooled rule reads printable ASCII only: a letter from another
       script that looks Latin would be stored, unseen by the check (P3W-9).
       A single-value check reads every character, and fails such a code. */
    var odd = ctx.mode === 'multiple' ? /[^\x20-\x7E]/.exec(t) : null;
    if (odd) return { why: T('scanner.notAscii', 'That code holds "{char}", a character this field\'s check does not read, so it was not added. Type the ID instead.', { char: odd[0] }) };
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
     its label side, which the camera's own picture shows. A rack held a
     little askew is turned level first, by the median angle of its codes'
     top edges (r.a, from js/scanner-worker.js) folded into a quarter turn,
     so a code printed sideways on its tube does not count (review P3W-3).
     Two codes are in one row when their centres are closer in height than
     half the taller of them. Codes the reader gave no place for keep the
     reader's order, after the others. */
  function tilt(placed) {
    var as = [];
    for (var i = 0; i < placed.length; i++) {
      var a = placed[i].a;
      if (typeof a !== 'number' || !isFinite(a)) continue;
      a = a % (Math.PI / 2);
      if (a >= Math.PI / 4) a -= Math.PI / 2; else if (a < -Math.PI / 4) a += Math.PI / 2;
      as.push(a);
    }
    if (!as.length) return 0;
    as.sort(function (p, q) { return p - q; });
    var m = as.length >> 1;
    return as.length % 2 ? as[m] : (as[m - 1] + as[m]) / 2;
  }
  function order(list) {
    var placed = [], rest = [];
    for (var i = 0; i < list.length; i++) {
      var r = list[i];
      if (r && typeof r.x === 'number' && typeof r.y === 'number') placed.push(r); else rest.push(r);
    }
    /* each code's place in the rack turned level: lx along the rows, ly down them */
    var t = tilt(placed), cos = Math.cos(t), sin = Math.sin(t);
    var level = placed.map(function (p) { return { r: p, lx: p.x * cos + p.y * sin, ly: p.y * cos - p.x * sin, h: p.h || 0 }; });
    level.sort(function (a, b) { return a.ly - b.ly; });
    var rows = [], row = null;
    for (var j = 0; j < level.length; j++) {
      var p = level[j];
      var tol = Math.max(p.h, row ? row.h : 0) / 2;
      if (row && p.ly - row.ly <= tol) { row.items.push(p); row.h = Math.max(row.h, p.h); } else {
        row = { ly: p.ly, h: p.h, items: [p] };
        rows.push(row);
      }
    }
    var out = [];
    rows.forEach(function (rw) {
      rw.items.sort(function (a, b) { return a.lx - b.lx; });
      for (var k = 0; k < rw.items.length; k++) out.push(rw.items[k].r);
    });
    return out.concat(rest);
  }
  /* "A, B, C and 2 more" */
  function listed(codes) {
    var shown = codes.slice(0, 5).join(', ');
    return codes.length > 5 ? T('scanner.andMore', '{list} and {n} more', { list: shown, n: codes.length - 5 }) : shown;
  }
  function formatName(f) {
    if (f === 'QRCode' || f === 'QRCodeModel1' || f === 'QRCodeModel2') return T('scanner.formatQr', 'QR code');
    if (f === 'MicroQRCode') return T('scanner.formatMicroQr', 'Micro QR code');
    if (f === 'rMQRCode' || f === 'RMQRCode') return T('scanner.formatRmqr', 'rMQR code');
    return Object.prototype.hasOwnProperty.call(FORMAT_NAMES, f) ? FORMAT_NAMES[f] : String(f || '');
  }
  /* Whether a format is a 1D code, and whether it needs a second look: own
     keys only, so a name such as "constructor" is not taken for one (review
     P3W-21). */
  function isLinear(f) {
    return Object.prototype.hasOwnProperty.call(LINEAR, f);
  }
  function twoReads(f) {
    return Object.prototype.hasOwnProperty.call(TWO_READS, f);
  }
  function shorten(v) {
    v = String(v).replace(/\s+/g, ' ').trim();
    return v.length > 60 ? v.slice(0, 57) + '…' : v;
  }
  /* The sound of each outcome, as tones [Hz, start s, length s] (review
     U-7): a code in, one high tone; a code in the field already, two middle
     ones; a code refused, one low and longer. A phone's buzz matches. */
  var TONES = { added: [[880, 0, 0.09]], already: [[660, 0, 0.06], [660, 0.12, 0.06]], refused: [[220, 0, 0.3]] };
  var BUZZ = { added: 60, already: [40, 60, 40], refused: 250 };
  var VOLUME = 0.3;
  function own(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
  function beep(audio, kind) {
    var tones = own(TONES, kind) ? TONES[kind] : null;
    if (!tones || !audio || typeof audio.createOscillator !== 'function') return;
    try {
      if (audio.state === 'suspended' && audio.resume) audio.resume();
      var t0 = typeof audio.currentTime === 'number' ? audio.currentTime : 0;
      for (var i = 0; i < tones.length; i++) {
        var o = audio.createOscillator(), g = audio.createGain();
        o.frequency.value = tones[i][0];
        g.gain.value = VOLUME;
        o.connect(g);
        g.connect(audio.destination);
        o.start(t0 + tones[i][1]);
        o.stop(t0 + tones[i][1] + tones[i][2]);
      }
    } catch (e) { /* no sound: the picture and the status line say it */ }
  }
  function makeButton(text) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn btn-defaultrc btn-sm uvcam-btn';
    b.textContent = text;
    return b;
  }
  /* whether node is root or inside it */
  function within(root, node) {
    for (; node; node = node.parentNode) if (node === root) return true;
    return false;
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
   * label, mode, separator, current, textarea, survey, assets, video,
   * stream, audio, write(text), value(), editable(), done(reason),
   * verdict(text) (the field's single-value rule on text, {ok, kind}, or
   * null), and for a pooled field members(text) (the IDs the field's rule
   * reads in text, [{id, valid}], or null when no one rule applies now) and
   * expected() (its expectedIds or null).
   */
  function open(ctx) {
    var dec = null, decFailed = null, done = false, finished = false, timer = null, tick = 0;
    /* format + text of a code that needs a second look => the look it was last read on */
    var reads = Object.create(null);
    var cam = null;
    var multi = ctx.mode === 'multiple' && typeof ctx.separator === 'string' && ctx.separator !== '';
    var added = [];                      /* multiple: {code, before, after, item}, oldest first */
    var heldAt = Object.create(null);    /* multiple: code => when it was last in view */
    /* multiple: per view, when it was last looked at and the times between
       its last looks (three at most); and when the camera was last looked
       at at all */
    var lookAt = {}, lookGap = { 1: [], 2: [] }, lastLook = 0;
    var ui = multi ? panel() : null;
    var lastRead = null;                 /* single: the code written, for the engine to announce */
    var waitingPhoto = null;             /* a photo picked while the reader was loading */
    /* single: the list of IDs to choose from; the IDs offered while the
       person chooses; the set they went back from, {set, at} (not offered
       again while it stays in view); and a code put in, the dialog closing
       in a moment */
    var pickUi = multi ? null : choicesPanel();
    /* choosingFrom: where the IDs offered came from, 'live' or 'photo' */
    var choosing = null, choosingFrom = null, declined = null, closing = false;
    /* when a code was last anywhere in view, whether the hint was given, and
       the timer that turns the camera off after IDLE_MS with nothing read
       and nothing pressed (U-12, U-13) */
    var seenAt = Date.now(), hinted = false, idleTimer = null;
    var lastChime = { key: null, at: 0 };
    /* single mode: the refusal said last for a code in view, and when a look
       last gave it (review M3); multiple mode: what Undo last said, said
       again when the camera it turned on is running (review L6) */
    var lastWhy = null, lastWhyAt = 0, resumeNote = null;
    /* the reader again after it failed (U-18), named apart from the camera's
       own Try again (review L2); Turn the camera on after it went off by itself (U-13) */
    var retryBtn = makeButton(T('scanner.retry', 'Reload the code reader'));
    var resumeBtn = makeButton(T('scanner.resume', 'Turn the camera on'));
    retryBtn.hidden = true;
    resumeBtn.hidden = true;
    retryBtn.addEventListener('click', function () { retry(); });
    resumeBtn.addEventListener('click', function () {
      conceal(resumeBtn);
      touch();
      if (cam && cam.paused) cam.resume();
    });

    function finish(reason) {
      if (finished) return;
      finished = true;
      done = true;
      waitingPhoto = null;
      if (timer) { clearTimeout(timer); timer = null; }
      if (idleTimer) { clearTimeout(idleTimer); idleTimer = null; }
      if (ctx.audio && typeof ctx.audio.close === 'function') { try { ctx.audio.close(); } catch (e) { /* closed */ } }
      /* multiple mode: how many codes went in, for the line under the button (review CF-1) */
      if (ctx.done) ctx.done(reason, lastRead, multi ? added.length : null);
    }
    function failText() {
      return isBlocked(decFailed) ? blockedText() : decFailed && decFailed.name === 'StalledError' ? stalledText() : failedText();
    }
    /* The camera runs again (the first start, a resume, another camera):
       the time it was off is not time out of view, so a code still in view,
       an undone one among them, is not taken again for it (review P3W-4). */
    function started() {
      var now = Date.now();
      if (lastLook) {
        var gap = now - lastLook;
        for (var k in heldAt) heldAt[k] += gap;
        lastLook = now;
      }
      lookAt = {};
      lookGap = { 1: [], 2: [] };
    }
    function pointText() {
      return multi ? T('scanner.pointMany', 'Point the camera at the codes. Every code in view is added by itself; press Done when the last one is in.')
        : T('scanner.pointOne', 'Point the camera at a code inside the frame. It is read by itself.');
    }
    function pickPhotoText(n) {
      return T('scanner.pickPhoto', 'The photo holds {n} IDs for this field. Choose the one to put in.', { n: n });
    }
    function ready() {
      if (!dec || !cam || !cam.running || closing) return;
      conceal(resumeBtn);
      var note = resumeNote;
      resumeNote = null;
      if (choosing) {
        /* a list of IDs to choose from, from a photo, keeps its words over the camera's (review M2) */
        if (choosingFrom === 'photo') { cam.status(pickPhotoText(choosing.length)); return; }
        /* the picture held for a choice went when the camera stopped: the
           choice goes too, and the IDs may be offered again (review M2) */
        back(true);
        declined = null;
      }
      /* a field that holds its expectedIds already: the camera would only find codes it may not add */
      var t = multi ? tally(ctx.value()) : null;
      if (t && t.full) {
        cam.pause();
        cam.status(T('scanner.fullAlready', 'This field has every ID it expects already: {count}. The camera is off. Type a code below to add one anyway, or press Done.', { count: t.text }));
        return;
      }
      seenAt = Date.now();
      hinted = false;
      touch();
      cam.status(note || pointText());
      loop();
    }
    function loop() {
      if (timer || done || closing || choosing || !dec || !cam || !cam.running) return;
      timer = setTimeout(step, TICK_MS);
    }
    /* The person did something, or heard an outcome: the camera stays on
       for IDLE_MS more. The time runs whatever else happens (a choice
       waiting, a reader that failed), so the camera never stays on for good
       unattended (review M1). */
    function touch() {
      if (done) return;
      if (idleTimer) clearTimeout(idleTimer);
      idleTimer = setTimeout(idle, IDLE_MS);
    }
    function idle() {
      idleTimer = null;
      if (done || closing || !cam || !cam.running) return;
      /* a picture held for a choice lets go; the list of a photo stays */
      if (choosing && choosingFrom === 'live') { back(true); declined = null; }
      if (idleTimer) { clearTimeout(idleTimer); idleTimer = null; }
      if (timer) { clearTimeout(timer); timer = null; }
      cam.pause();
      reveal(resumeBtn);
      cam.status(T('scanner.idle', 'The camera turned off after a minute with nothing read. Press Turn the camera on to go on.'));
    }
    function reveal(b) { b.hidden = false; }
    /* a button hidden under the person's focus drops it out of the dialog:
       focus goes to Close (Done) instead (review P3W-15) */
    function conceal(b) {
      var had = !b.hidden && document.activeElement === b;
      b.hidden = true;
      if (had && cam) cam.focusClose();
    }
    /* After each look: the hint when no code has been in view for a while,
       before anything was read (U-12). A code back in view takes the hint
       away, even one outside the frame, which nothing else answers (review L4). */
    function watch(any) {
      var now = Date.now();
      if (any) {
        seenAt = now;
        if (hinted) { hinted = false; cam.status(pointText()); }
      } else if (!hinted && !added.length && now - seenAt >= HINT_MS) {
        hinted = true;
        cam.status(T('scanner.noneYet', 'No code found yet. Hold the code 10 to 20 cm from the camera, flat and in good light, or change the zoom.'));
      }
    }
    /* the box was locked while the dialog is open: no more reads, and the camera off */
    function locked() {
      cam.status(T('scanner.locked', 'This field cannot be changed now.'), true);
      if (timer) { clearTimeout(timer); timer = null; }
      cam.pause();
    }
    /* The worker is gone (a picture went unanswered): Reload the code reader
       (or the next press) starts a new one. The live looks stop with it. */
    function stalled(err) {
      if (timer) { clearTimeout(timer); timer = null; }
      dec = null;
      decFailed = err;
      reveal(retryBtn);
    }
    function step() {
      timer = null;
      if (done || closing || choosing || !dec || !cam.running) return;
      if (!ctx.editable()) { locked(); return; }
      /* every other frame looks again at the centre, enlarged twice more:
         a small or far code reads there when the whole frame misses it */
      var view = (tick++ % 2 === 1 && cam.zoom() < 4) ? 2 : 1, look = tick;
      var img = cam.frame(view);
      if (!img) { loop(); return; }
      var now = Date.now();
      if (lookAt[view]) {
        lookGap[view].push(now - lookAt[view]);
        if (lookGap[view].length > 3) lookGap[view].shift();
      }
      lookAt[view] = lastLook = now;
      /* single mode counts what is inside the aiming frame; multiple mode
         every code the person can see on the screen */
      var area = (multi ? img.view : img.aim) || null;
      var geo = img.geo || null;
      dec.decode(img, MAX_CODES).then(function (list) {
        if (done || closing || choosing) return;
        list = list || [];
        watch(list.length > 0);
        seen(list, area, look, geo);
        loop();
      }, function (err) {
        if (done || closing) return;
        if (err && err.name === 'StalledError') {
          stalled(err);
          if (!choosing) cam.status(stalledText(), true);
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
    /* The codes of one look inside area (single mode: the aiming frame;
       multiple mode: the part of the frame on screen). */
    function seen(list, area, look, geo) {
      var shown = list.filter(function (r) { return r && typeof r.text === 'string' && inside(r, area); });
      if (multi) {
        var confirmed = confirm(order(shown), look);
        if (confirmed.length) take(confirmed, 'live');
        return;
      }
      single(shown, confirm(shown, look), geo);
    }
    /* The codes of one look that count: a 2D code, and a 1D code with a
       check character, at once; the other 1D codes once read on this look
       and on one of the two before it, in either view (review U-2: counted
       per view, a code read on looks 1 and 2 waited for look 3). */
    function confirm(list, look) {
      var out = [], here = Object.create(null), k;
      for (var i = 0; i < list.length; i++) {
        var r = list[i], key = r.format + '\u0000' + r.text;
        if (here[key]) continue;                    /* the same code twice in one frame */
        here[key] = true;
        if (!twoReads(r.format)) { out.push(r); continue; }
        var before = reads[key];
        reads[key] = look;
        if (before !== undefined && look - before <= 2) out.push(r);
      }
      for (k in reads) if (look - reads[k] > 2) delete reads[k];
      return out;
    }
    /* Whether a code may go into a single-value field: false when the
       field's own rule finds no ID in it at all (the wrong shape, characters
       no ID has, too long). An ID whose check character fails goes in, and
       the check under the box says so. No rule, or one that cannot judge
       now: it goes in (review U-4). */
    function fits(text) {
      if (typeof ctx.verdict !== 'function') return true;
      var v = null;
      try { v = ctx.verdict(text); } catch (e) { return true; }
      return !(v && v.ok === false && (v.kind === 'shape' || v.kind === 'chars' || v.kind === 'long'));
    }
    /* The IDs for this field among codes, cleaned and once each:
       {offer: [{text, raw, format, x, y, w, h, geo}], why, whys} (why: the
       first refusal, when a code was refused; whys: every refusal). */
    function offers(codes, geo, notId) {
      var offer = [], have = Object.create(null), whys = [];
      for (var i = 0; i < codes.length; i++) {
        var r = codes[i], c = clean(r.text, ctx);
        if (c.why) { whys.push(c.why); continue; }
        if (!fits(c.text)) { whys.push(notId); continue; }
        if (have[c.text]) continue;                 /* a label's 1D code and QR code of one ID */
        have[c.text] = true;
        offer.push({ text: c.text, raw: r.text, format: r.format, x: r.x, y: r.y, w: r.w, h: r.h, a: r.a, geo: geo });
      }
      return { offer: offer, why: whys.length ? whys[0] : null, whys: whys };
    }
    /* IDs to choose from, numbered as the person sees them: row by row, left
       to right on the screen, which a webcam shows mirrored. */
    function screenOrder(offer) {
      var m = !!(offer[0] && offer[0].geo && offer[0].geo.mirror);
      return order(offer.map(function (c) {
        return { x: m && typeof c.x === 'number' ? -c.x : c.x, y: c.y, h: c.h, a: m && typeof c.a === 'number' ? -c.a : c.a, c: c };
      })).map(function (p) { return p.c; });
    }
    function sameSet(offer, set) {
      if (!set) return false;
      for (var i = 0; i < offer.length; i++) if (!set[offer[i].text]) return false;
      return true;
    }
    /* Single mode, one look. One ID for this field in the frame goes in;
       two or more are offered to choose from; codes that are no ID for the
       field are refused, with the camera on. An ID still waiting for its
       second look holds the other back: it may be the next tube's. */
    function single(shown, confirmed, geo) {
      var inFrame = offers(shown, geo, '').offer, now = Date.now();
      var o = offers(confirmed, geo, T('scanner.notId', 'That code is not an ID for this field, so it was not put in. Point the camera at the ID code.'));
      /* the IDs the person went back from count as gone once none of them was in the frame for HOLD_MS */
      if (declined) {
        for (var i = 0; i < inFrame.length; i++) if (declined.set[inFrame[i].text]) declined.at = now;
        if (now - declined.at > HOLD_MS) declined = null;
      }
      if (o.offer.length > 1) {
        /* the person went back from these: they move the camera, or come closer */
        if (declined && sameSet(o.offer, declined.set)) cam.status(T('scanner.twoInFrame', 'Several IDs are inside the frame. Move closer, so that only the one to read is inside.'));
        else pick(o.offer, 'live');
      } else if (o.offer.length === 1) {
        if (inFrame.length <= 1) accept(o.offer[0].raw, o.offer[0].format, o.offer[0]);
      } else if (o.why) {
        /* Two codes refused for different reasons, read in turn (the order
           changes, or each view sees one): the line keeps the reason it shows,
           and so sounds once, until no look has given that reason for HOLD_MS
           (review M3). */
        if (lastWhy === null || (o.whys.indexOf(lastWhy) < 0 && now - lastWhyAt > HOLD_MS)) lastWhy = o.why;
        if (o.whys.indexOf(lastWhy) >= 0) lastWhyAt = now;
        refuse(lastWhy, true);
      }
    }
    /* A refusal said, with its sound; live, the same refusal still in view
       sounds again only after CHIME_MS (it would on every look). */
    function refuse(why, live) {
      cam.status(why, true);
      if (live) chime('refused', why);
      else { touch(); signal('refused'); }
    }
    function chime(kind, key) {
      var now = Date.now(), again = key === lastChime.key && now - lastChime.at < CHIME_MS;
      lastChime = { key: key, at: now };
      if (again) return;
      touch();
      signal(kind);
    }
    /* What the person sees, hears and feels for an outcome: 'added',
       'already' or 'refused' (review U-7). The Sound button turns the
       sound off; the buzz stays. */
    function signal(kind) {
      if (kind === 'added') cam.flash();
      if (cam.sound !== false) beep(ctx.audio, kind);
      /* Chrome refuses a buzz, with a console error, before the person has touched the page */
      var ua = navigator.userActivation;
      try { if (navigator.vibrate && !(ua && ua.hasBeenActive === false)) navigator.vibrate(BUZZ[kind] || 60); } catch (e) { /* no vibration */ }
    }
    /* Single mode: the code replaces the value at once; a green box stays
       on it for READ_HOLD_MS, then the dialog closes. spot: the code's place
       in the picture, when the camera read it. */
    function accept(text, format, spot) {
      if (done || closing) return false;
      var c = clean(text, ctx);
      if (c.why) { refuse(c.why, !!spot); return false; }
      if (!ctx.editable()) {
        cam.status(T('scanner.locked', 'This field cannot be changed now.'), true);
        return false;
      }
      closing = true;
      if (timer) { clearTimeout(timer); timer = null; }
      if (spot && spot.geo && typeof cam.marks === 'function') cam.marks(spot.geo, [spot]);
      signal('added');
      cam.status(format ? T('scanner.readAs', 'Read {code}, {format}.', { code: c.text, format: formatName(format) })
        : T('scanner.read', 'Read {code}.', { code: c.text }));
      ctx.write(c.text);
      lastRead = c.text;
      if (typeof cam.remember === 'function') cam.remember();
      if (READ_HOLD_MS > 0) setTimeout(function () { cam.close('read'); }, READ_HOLD_MS);
      else cam.close('read');
      return true;
    }
    /* Single mode: two or more IDs to choose from. Live, the picture holds
       still with each ID numbered on it, to tap; the same numbers in a list
       under it, for a keyboard and a screen reader, take focus. A photo has
       the list only. */
    function pick(offer, source) {
      if (timer) { clearTimeout(timer); timer = null; }
      offer = screenOrder(offer);
      choosing = offer;
      choosingFrom = source;
      touch();
      var held = source === 'live' && offer[0].geo && typeof cam.freeze === 'function' && cam.freeze();
      cam.status(source === 'photo' ? pickPhotoText(offer.length)
        : T('scanner.pick', '{n} IDs are inside the frame. Tap the one to put in the field, or choose it in the list.', { n: offer.length }));
      pickUi.show(offer);
      /* drawn once the list is in: the list takes room from the picture, and the numbers go where the codes then are */
      if (held) {
        cam.marks(offer[0].geo, offer, choose);
        refine(offer);
      }
    }
    /* The picture held still is a moment later than the one the IDs were
       read from, and a hand moves: read it once more, in the same view, and
       put each number on its code there. Only when every ID offered is
       found again, so that all numbers sit on one picture (review L3). */
    function refine(offer) {
      var geo0 = offer[0].geo, img = dec ? cam.frame(geo0.ex || 1) : null;
      if (!img || !img.geo) return;
      var geo = img.geo;
      dec.decode(img, MAX_CODES).then(function (list) {
        if (choosing !== offer || done || closing) return;
        var at = Object.create(null);
        (list || []).forEach(function (r) {
          if (!r || typeof r.text !== 'string' || typeof r.x !== 'number' || typeof r.y !== 'number') return;
          var c = clean(r.text, ctx);
          if (!c.why && !at[c.text]) at[c.text] = r;
        });
        for (var i = 0; i < offer.length; i++) if (!at[offer[i].text]) return;
        offer.forEach(function (c) {
          var r = at[c.text];
          c.x = r.x; c.y = r.y; c.w = r.w; c.h = r.h; c.a = r.a; c.geo = geo;
        });
        cam.marks(geo, offer, choose);
      }, function (err) {
        /* the choice needs no reader; the next look after it does */
        if (err && err.name === 'StalledError' && !done) stalled(err);
      });
    }
    function choose(i) {
      var c = choosing && choosing[i];
      if (!c || done || closing) return;
      choosing = null;
      choosingFrom = null;
      var had = pickUi.hide();
      if (typeof cam.clearMarks === 'function') cam.clearMarks();
      /* the picture stays still under the green box until the dialog closes */
      if (accept(c.raw, c.format, c.geo ? c : null)) return;
      choosing = [c];
      back();
      if (had) cam.focusClose();
    }
    /* Back to the camera: the IDs offered are not offered again while they
       stay in view. quiet: a photo replaces the choice, and says its own words. */
    function back(quiet) {
      if (done || closing) return;
      var offered = choosing || [];
      var had = pickUi.hide();
      choosing = null;
      choosingFrom = null;
      declined = { set: Object.create(null), at: Date.now() };
      offered.forEach(function (c) { declined.set[c.text] = true; });
      if (typeof cam.unfreeze === 'function') cam.unfreeze();
      touch();
      if (had) cam.focusClose();
      if (!quiet && cam.running) {
        if (dec) cam.status(pointText());
        /* the reader stopped while the person chose */
        else if (decFailed) cam.status(failText(), true);
      }
      loop();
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
    /* The IDs a field value holds, read once a frame: {ids, have, pieces}.
       ids is what the rule reads ([{id, valid}], or null when no one rule
       reads the value now); have the IDs as a set, or, with no rule, pieces
       the value cut at the separator's characters. take() adds each code it
       puts in, so the codes after it in the same frame are judged against it
       without reading the field again (review P3W-1: a frame of 96 tubes read
       the whole field twice a code). */
    function fieldIds(value) {
      var ids = members(value), st = { ids: ids, have: Object.create(null), pieces: Object.create(null) };
      if (ids) for (var i = 0; i < ids.length; i++) st.have[ids[i].id] = true;
      else pieces(value, ctx.separator).forEach(function (p) { st.pieces[p] = true; });
      return st;
    }
    /* Why code may not go into a field whose IDs are st ({why}), whether it
       is there already ({dup}), and what the rule makes of it ({ids}, null
       when no rule reads it). */
    function judge(code, st, source) {
      var mine = members(code);
      if (mine && mine.length > 1) {
        return { why: source === 'typed' ? T('scanner.manyIdsTyped', 'That entry holds {n} IDs, so it was not added. Type one ID at a time.', { n: mine.length })
          : T('scanner.manyIds', 'That code holds {n} IDs, so it was not added. Scan one ID at a time.', { n: mine.length }) };
      }
      /* a rack's own label, a box's EAN-13, a URL: no ID in it at all (P3W-8) */
      if (mine && !mine.length) return { why: T('scanner.noId', 'That code holds no ID this field takes, so it was not added. Scan the ID code, or type it.') };
      if (!mine) {
        /* no rule to read the value: pieces() cuts it at each of the separator's characters (P3W-7) */
        for (var i = 0; i < ctx.separator.length; i++) {
          var ch = ctx.separator.charAt(i);
          if (code.indexOf(ch) >= 0) {
            return { why: T('scanner.holdsSeparator', 'That code holds "{sep}", which this field puts between codes, so it would read as two. Type it instead.', { sep: ch === '\n' ? '\\n' : ch }) };
          }
        }
      }
      if (mine && st.ids) return { dup: st.have[mine[0].id] === true, ids: mine };
      return { dup: st.pieces[code] === true, ids: mine };
    }
    /* What the count line says for a field value, and whether the value
       holds the rule's expectedIds: one reading of the value. */
    function tally(value) {
      var e = expected(), ids = e ? members(value) : null;
      return {
        full: !!(e && ids && ids.length >= e),
        text: e && ids ? T('scanner.countOf', '{n} of {expected} IDs in this field', { n: ids.length, expected: e })
          : added.length === 1 ? T('scanner.countOne', '1 code added') : T('scanner.countMany', '{n} codes added', { n: added.length }),
        /* the count on the picture (review U-7): "3 / 8", or the codes added */
        short: e && ids ? ids.length + ' / ' + e : added.length ? String(added.length) : ''
      };
    }
    /* How long a code that was in view stays held: HOLD_MS, longer when the
       looks come slower (P3W-11). The median of a view's last three gaps,
       and only once there are three: one slow look (a pause of the page)
       does not stretch it. */
    function holdMs() {
      function median(gs) {
        if (gs.length < 3) return 0;
        var s = gs.slice().sort(function (a, b) { return a - b; });
        return s[(s.length - 1) >> 1];
      }
      var g = Math.max(median(lookGap[1]), median(lookGap[2]));
      return Math.max(HOLD_MS, Math.min(HOLD_MAX_MS, 2.5 * g));
    }
    /* Codes read together (one frame, one photo) or one typed code, in
       reading order. Every new one goes in, after the separator, with one
       write for all of them; the dialog then says what happened to each.
       source: 'live' (the camera), 'photo' or 'typed'. True when any went in.
       A frame or photo with more new IDs than the field still takes adds
       none: the next rack's tubes may be among them, and reading order
       cannot tell which (review P3W-2). A code typed by hand is meant, and
       is never capped. */
    function take(items, source) {
      if (done) return false;
      var start = ctx.value(), cur = start, now = Date.now(), hold = holdMs();
      var adds = [], dups = [], whys = [], over = 0, crowd = 0, st = null;
      var limit = typeof ctx.maxLength === 'number' && ctx.maxLength > 0 ? ctx.maxLength : 0;
      for (var i = 0; i < items.length; i++) {
        var text = String(items[i].text);
        if (source === 'live') {
          var held = heldAt[text] !== undefined && now - heldAt[text] < hold;
          heldAt[text] = now;
          if (held) continue;
        }
        var c = clean(text, ctx);
        if (c.why) { whys.push(c.why); continue; }
        if (!st) st = fieldIds(start);
        var j = judge(c.text, st, source);
        if (j.why) { whys.push(j.why); continue; }
        if (j.dup) { dups.push(c.text); continue; }
        var next = appended(cur, c.text, ctx.separator);
        /* the box's own limit (REDCap's @CHARLIMIT, as maxlength or from the
           server on REDCap 17): a longer value would be cut or stored too long */
        if (limit && next.length > limit) {
          whys.push(T('scanner.fieldFull', 'Adding {code} would make the field longer than its limit of {max} characters.', { code: c.text, max: limit }));
          continue;
        }
        adds.push({ code: c.text, raw: text, format: items[i].format, before: cur, after: next, bad: !!(j.ids && !j.ids[0].valid) });
        if (j.ids) st.have[j.ids[0].id] = true; else st.pieces[c.text] = true;
        cur = next;
      }
      var e = source !== 'typed' && st && st.ids ? expected() : null;
      if (e && adds.length) {
        var room = e - st.ids.length;
        if (room <= 0) over = adds.length;
        else if (adds.length > room) {
          crowd = adds.length;
          /* not held: once only this field's codes are in view, they go in */
          if (source === 'live') adds.forEach(function (a) { delete heldAt[a.raw]; });
        }
        if (over || crowd) { adds = []; cur = start; }
      }
      if (!adds.length && !dups.length && !whys.length && !over && !crowd) return false;   /* only codes still in view */
      var t = null;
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
        t = tally(cur);
        touch();
        signal('added');
        if (typeof cam.remember === 'function') cam.remember();
        show(t);
      } else if (crowd && source === 'live') {
        /* not held, so said again on every look: it sounds once while it stays */
        chime('refused', 'crowd');
      } else {
        /* a code held in view is said once (heldAt); a photo and a typed code each time */
        touch();
        signal(dups.length && !whys.length && !over ? 'already' : 'refused');
      }
      var bad = adds.filter(function (a) { return a.bad; }).map(function (a) { return a.code; });
      var said;
      if (adds.length === 1) {
        said = (adds[0].format ? T('scanner.readAs', 'Read {code}, {format}.', { code: adds[0].code, format: formatName(adds[0].format) })
          : T('scanner.added', 'Added {code}.', { code: adds[0].code })) + ' ' + t.text + '.';
        if (bad.length) said += ' ' + T('scanner.badOne', 'It is not a valid ID for this field: check the label.');
      } else if (adds.length) {
        said = T('scanner.readMany', 'Read {n} codes: {list}.', { n: adds.length, list: listed(adds.map(function (a) { return a.code; })) }) + ' ' + t.text + '.';
        if (bad.length) said += ' ' + T('scanner.badMany', 'Not a valid ID for this field: {list}. Check the labels.', { list: listed(bad) });
      }
      if (dups.length) {
        said = said ? said + ' ' + (dups.length === 1 ? T('scanner.dupOne', '1 was in the field already.') : T('scanner.dupMany', '{n} were in the field already.', { n: dups.length }))
                    : T('scanner.already', 'Already in this field: {list}.', { list: listed(dups) });
      }
      if (whys.length) said = said ? said + ' ' + T('scanner.notAdded', '{n} not added: {why}', { n: whys.length, why: whys[0] }) : whys[0];
      if (over) said = (said ? said + ' ' : '') + (over === 1 ? T('scanner.overOne', '1 more code was not added: the field has every ID it expects.')
        : T('scanner.overMany', '{n} more codes were not added: the field has every ID it expects.', { n: over }));
      if (crowd) {
        said = (said ? said + ' ' : '') + (source === 'photo'
          ? T('scanner.crowdPhoto', 'The photo holds {n} new codes, but this field takes {room} more, so none was added. Take the photo again with only the codes for this field in it.', { n: crowd, room: room })
          : T('scanner.crowd', '{n} new codes are in view, but this field takes {room} more, so none was added. Move closer, so that only the codes for this field are in view.', { n: crowd, room: room }));
      }
      if (t && t.full) {
        cam.pause();
        if (timer) { clearTimeout(timer); timer = null; }
        said += ' ' + T('scanner.fullNow', 'That is every ID this field expects, so the camera is off. Press Done, or Undo last to scan again.');
      }
      cam.status(said, !adds.length || bad.length > 0);
      return adds.length > 0;
    }
    function undo() {
      if (done) return;
      touch();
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
      var t = tally(ctx.value());
      show(t);
      var said = T('scanner.undone', 'Took {code} out of the field.', { code: e.code }) + ' ' + t.text + '.';
      /* the camera that comes on says this again, not its own first words (review L6) */
      if (cam.paused && !t.full) { resumeNote = said; cam.resume(); }
      cam.status(said);
    }
    function typed() {
      var v = ui.input.value;
      if (!String(v).replace(/\s+/g, '')) { cam.status(T('scanner.typeFirst', 'Type a code in the box first.'), true); return; }
      if (take([{ text: v, format: null }], 'typed')) ui.input.value = '';
      try { ui.input.focus(); } catch (e) { /* focus is best effort */ }
    }
    /* The count and Undo last; t is tally() of the field when the caller has it. */
    function show(t) {
      t = t || tally(ctx.value());
      ui.count.textContent = t.text;
      if (cam && typeof cam.tally === 'function') cam.tally(t.short);
      /* a button turned off under the person's focus drops it out of the
         dialog: focus goes to Done instead (review P3W-15) */
      var had = !added.length && !ui.undo.disabled && document.activeElement === ui.undo;
      ui.undo.disabled = !added.length;
      if (had && cam) cam.focusClose();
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
       centre enlarged. In single mode one ID for the field goes in, and two
       or more are offered in a list, as in the aiming frame. A photo picked
       while the reader loads is read once it is ready. */
    function photo(file) {
      if (done || closing) return;
      if (choosing) back(true);
      touch();
      if (!dec) {
        if (decFailed) { cam.status(failText(), true); return; }
        waitingPhoto = file;
        cam.status(T('scanner.photoWaits', 'The code reader is loading. The photo is read as soon as it is ready.'));
        return;
      }
      cam.status(T('scanner.readingPhoto', 'Reading the photo…'));
      photoImages(file).then(function (im) {
        return dec.decode(im.full, MAX_CODES).then(function (list) { return (list && list.length) ? list : dec.decode(im.centre, MAX_CODES); });
      }).then(function (list) {
        if (done || closing) return;
        /* a choice from the camera came up while the photo was read: the photo answers */
        if (choosing) back(true);
        list = (list || []).filter(function (r) { return r && typeof r.text === 'string'; });
        if (!list.length) { refuse(T('scanner.photoNone', 'No code was found in the photo. Take it closer, with the code in the middle, and try again.')); return; }
        if (multi) { take(order(list), 'photo'); return; }
        var o = offers(list, null, T('scanner.photoNotId', 'The photo holds no ID for this field. Take it again with the ID code in the middle.'));
        if (o.offer.length > 1) pick(o.offer, 'photo');
        else if (o.offer.length === 1) accept(o.offer[0].raw, o.offer[0].format);
        else refuse(o.why);
      }, function (err) {
        if (done || closing) return;
        /* the reader stopped, not the picture: the photo may be read once it is reloaded (review L1) */
        if (err && err.name === 'StalledError') {
          stalled(err);
          if (choosing) back(true);
          cam.status(stalledText(), true);
          touch();
          signal('refused');
          return;
        }
        refuse(T('scanner.photoUnreadable', 'This picture cannot be read here. Take a new photo, or choose a JPEG or PNG picture.'));
      });
    }
    /* Single mode: the list of IDs to choose from, shown by pick(). */
    function choicesPanel() {
      var p = document.createElement('div');
      p.className = 'uvcam-panel uvcam-pickpanel';
      p.hidden = true;
      p.style.display = 'none';
      var head = document.createElement('p');
      head.className = 'uvcam-count';
      head.textContent = T('scanner.pickTitle', 'Which ID goes in the field?');
      head.id = 'uvcam-pick-' + String(ctx.field).replace(/[^A-Za-z0-9_-]/g, '_');
      var list = document.createElement('ol');
      list.className = 'uvcam-choices';
      /* the question names the list, said once (review Info) */
      list.setAttribute('aria-labelledby', head.id);
      var backBtn = makeButton(T('scanner.back', 'Back to the camera'));
      backBtn.addEventListener('click', function () { back(); });
      p.appendChild(head);
      p.appendChild(list);
      p.appendChild(backBtn);
      function empty() { while (list.firstChild) list.removeChild(list.firstChild); }
      return {
        element: p,
        show: function (offer) {
          empty();
          var first = null;
          offer.forEach(function (c, i) {
            var item = document.createElement('li');
            var b = makeButton(c.format ? T('scanner.choice', '{code}, {format}', { code: c.text, format: formatName(c.format) }) : c.text);
            b.className += ' uvcam-choice';
            b.addEventListener('click', function () { choose(i); });
            item.appendChild(b);
            list.appendChild(item);
            if (!first) first = b;
          });
          p.hidden = false;
          p.style.display = '';
          try { if (first) first.focus(); } catch (e) { /* focus is best effort */ }
        },
        /* true when focus was inside the list: it goes to Close then */
        hide: function () {
          var had = within(p, document.activeElement);
          p.hidden = true;
          p.style.display = 'none';
          empty();
          return had;
        }
      };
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
      /* a survey's respondent may not know the camera picture is not sent (review U-19) */
      privacy: ctx.survey ? T('scanner.privacy', 'The camera picture stays on this device; only the code it reads goes into the form.') : '',
      video: ctx.video,
      stream: ctx.stream,
      photo: true,
      closeLabel: multi ? T('scanner.done', 'Done') : T('camera.close', 'Close'),
      panel: ui ? ui.element : pickUi.element,
      actions: ui ? [ui.undo, resumeBtn, retryBtn] : [resumeBtn, retryBtn],
      /* With a mouse, the box for a typed code takes focus first: a hand-held
         scanner then types its code there, and its Enter adds it instead of
         pressing Done (review P3W-16). On a phone that would raise the
         keyboard over the picture, so Done keeps it. */
      focus: ui && !NS.camera.touch() ? ui.input : null,
      onPhoto: photo,
      onStart: function (info) {
        if (done) return;
        if (!info.ok) { resumeNote = null; return; }
        started();
        /* the minute with nothing read counts from here, whether or not the reader is ready (review M1) */
        touch();
        if (decFailed) cam.status(failText(), true);
        else if (!dec) cam.status(T('scanner.loading', 'Loading the code reader…'));
        else ready();
      },
      onClose: finish
    });
    if (ui) show();
    /* a tap or a key in the dialog is the person at work: the camera stays on */
    if (cam.element && typeof cam.element.addEventListener === 'function') {
      cam.element.addEventListener('pointerdown', touch, true);
      cam.element.addEventListener('keydown', touch, true);
    }
    function load() {
      decoder(ctx.assets).then(function (d) {
        dec = d;
        decFailed = null;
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
        /* a server that forbids WebAssembly forbids it again */
        if (!isBlocked(decFailed)) reveal(retryBtn);
      });
    }
    /* Reload the code reader: a new reader, in this dialog (review U-18). */
    function retry() {
      if (done || dec || !decFailed || isBlocked(decFailed)) return;
      conceal(retryBtn);
      decFailed = null;
      touch();
      cam.status(T('scanner.loading', 'Loading the code reader…'));
      load();
    }
    load();
    return cam;
  }

  NS.scanner = {
    open: open, clean: clean, formatName: formatName, appended: appended, order: order,
    /* the time limits in force, in ms (NS.scanTiming overrides them; tests/scanner_dom_js.cjs pins the defaults) */
    limits: { workerStart: WORKER_START_MS, workerReady: WORKER_READY_MS, decode: DECODE_MS, hint: HINT_MS, idle: IDLE_MS, readHold: READ_HOLD_MS },
    /* whether a format is 1D, and whether it needs a second look (tests/scan_decoder_js.cjs checks the decoder's names) */
    isLinear: isLinear,
    twoReads: twoReads
  };
})();
