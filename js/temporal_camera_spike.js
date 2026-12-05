/*
 * js/temporal_camera_spike.js - the browser half of pages/temporal_camera_spike.php
 * (camera scan plan, phase 0, 2026-12-04). TEMPORARY: never ships, delete after the spike.
 *
 * Measures what phase 0 must settle on each device: the camera interface, the
 * response headers (CSP, Permissions-Policy), whether the vendored zxing-wasm
 * loads from the module folder with no outside request, the camera's
 * resolution and its zoom/torch/focus capabilities, how fast and how often
 * codes read with camera zoom and with digital zoom, and the photo path.
 * Everything ends up in one JSON block the tester copies back.
 *
 * Decoding runs on the main thread here; the feature moves it to a Worker.
 */
(function () {
  'use strict';
  var cfg = JSON.parse(document.getElementById('spike-config').textContent);
  var $ = function (id) { return document.getElementById(id); };
  var results = { when: new Date().toISOString(), env: null, headers: null, decoder: null, camera: null, reads: [], photos: [], uploads: [], outsideRequests: [] };
  var Z = null;            // window.ZXingWASM once loaded
  var stream = null, track = null, cams = [], camIndex = -1;
  var zoomLevel = 1, hwZoom = null, torchOn = false;
  var loopTimer = null, startedAt = 0, frames = 0, decodeMsTotal = 0;
  var lastRead = { text: null, format: null, count: 0 };
  var seen = Object.create(null);
  var canvas = document.createElement('canvas');
  var ctx = canvas.getContext('2d', { willReadFrequently: true });
  var LINEAR = { Codabar: 1, Code39: 1, Code93: 1, Code128: 1, EAN8: 1, EAN13: 1, ITF: 1, UPCA: 1, UPCE: 1, DataBar: 1, DataBarExpanded: 1, DataBarLimited: 1 };

  function show(id, obj) { $(id).textContent = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2); refresh(); }
  function refresh() {
    results.outsideRequests = outside();
    $('results').value = JSON.stringify(results, null, 2);
  }
  function outside() {
    var list = [];
    try {
      performance.getEntriesByType('resource').forEach(function (e) {
        try { if (new URL(e.name, location.href).origin !== location.origin) list.push(e.name); } catch (x) { list.push(String(e.name)); }
      });
    } catch (x) {}
    return list;
  }
  function status(text, hit) {
    $('status').textContent = text;
    var f = $('frame');
    if (hit) { f.classList.add('hit'); setTimeout(function () { f.classList.remove('hit'); }, 300); }
  }

  /* ---- 1. environment ---- */
  function env() {
    var e = {
      userAgent: navigator.userAgent,
      secureContext: window.isSecureContext,
      mediaDevices: !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia),
      nativeBarcodeDetector: typeof window.BarcodeDetector === 'function',
      offscreenCanvas: typeof window.OffscreenCanvas === 'function',
      createImageBitmap: typeof window.createImageBitmap === 'function',
      dataTransferConstructor: (function () { try { return !!new DataTransfer(); } catch (x) { return false; } })(),
      compressionStream: typeof window.CompressionStream === 'function',
      vibrate: typeof navigator.vibrate === 'function',
      dialogElement: typeof window.HTMLDialogElement === 'function',
      imageCapture: typeof window.ImageCapture === 'function',
      screen: screen.width + 'x' + screen.height + ' @' + (window.devicePixelRatio || 1),
      viewport: window.innerWidth + 'x' + window.innerHeight,
      server: cfg.server,
      decoderVersion: cfg.decoderVersion
    };
    results.env = e;
    if (e.nativeBarcodeDetector && window.BarcodeDetector.getSupportedFormats) {
      window.BarcodeDetector.getSupportedFormats().then(function (f) { e.nativeFormats = f; show('envOut', e); }, function () {});
    }
    show('envOut', e);
  }

  /* ---- 2. headers ---- */
  function headers() {
    var pages = {};
    Object.keys(cfg.headerPages).forEach(function (k) { pages[k] = cfg.headerPages[k] || location.href; });
    pages['decoder .wasm'] = cfg.wasmUrl;
    var s = $('surveyUrl').value.trim();
    if (s) {
      try {
        if (new URL(s, location.href).origin === location.origin) pages['survey'] = s;
        else results.headersNote = 'survey link is on another server; its headers cannot be read from here';
      } catch (x) { results.headersNote = 'survey link is not a URL'; }
    }
    var out = {};
    var names = ['content-security-policy', 'content-security-policy-report-only', 'permissions-policy', 'feature-policy', 'x-frame-options', 'content-type', 'content-length', 'server'];
    return Promise.all(Object.keys(pages).map(function (k) {
      var isWasm = k === 'decoder .wasm';
      return fetch(pages[k], { method: isWasm ? 'HEAD' : 'GET', credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
        var h = { status: r.status };
        names.forEach(function (n) { var v = r.headers.get(n); if (v !== null) h[n] = v; });
        out[k] = h;
      }, function (err) { out[k] = { error: String(err) }; });
    })).then(function () { results.headers = out; show('headersOut', out); });
  }

  /* ---- 3. decoder ---- */
  function hex(buf) { return Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }
  function loadScript(src) {
    return new Promise(function (ok, no) {
      var s = document.createElement('script');
      s.src = src; s.onload = ok; s.onerror = function () { no(new Error('script did not load: ' + src)); };
      document.head.appendChild(s);
    });
  }
  function loadDecoder() {
    if (Z) return Promise.resolve(Z);
    var d = { wasmUrl: cfg.wasmUrl }, t0 = performance.now();
    results.decoder = d;
    show('decoderOut', 'Loading...');
    return fetch(cfg.wasmUrl, { credentials: 'same-origin' }).then(function (r) {
      d.wasmStatus = r.status;
      d.wasmContentType = r.headers.get('content-type');
      if (!r.ok) throw new Error('the .wasm answered HTTP ' + r.status + ' (on IIS: add a MIME mapping for .wasm)');
      return r.arrayBuffer();
    }).then(function (buf) {
      d.wasmBytes = buf.byteLength;
      d.wasmFetchMs = Math.round(performance.now() - t0);
      return crypto.subtle.digest('SHA-256', buf).then(function (h) {
        d.wasmSha256 = hex(h);
        d.wasmShaMatches = d.wasmSha256 === cfg.wasmSha256;
        var t1 = performance.now();
        return loadScript(cfg.readerUrl).then(function () {
          d.scriptMs = Math.round(performance.now() - t1);
          var t2 = performance.now();
          Z = window.ZXingWASM;
          return Z.prepareZXingModule({
            overrides: {
              wasmBinary: buf,
              locateFile: function (p) { return p.slice(-5) === '.wasm' ? cfg.wasmUrl : p; }
            },
            fireImmediately: true
          }).then(function () { d.instantiateMs = Math.round(performance.now() - t2); });
        });
      });
    }).then(function () {
      d.readyMs = Math.round(performance.now() - t0);
      d.ok = true;
      show('decoderOut', d);
      return Z;
    }, function (err) {
      d.ok = false;
      d.error = String(err && err.message || err);
      d.wasmCompileError = !!(err && err.name === 'CompileError');
      Z = null;
      show('decoderOut', d);
      throw err;
    });
  }

  /* ---- 4. live camera ---- */
  function constraints() {
    var v = { width: { ideal: 1920 }, height: { ideal: 1080 } };
    if (camIndex >= 0 && cams[camIndex]) v.deviceId = { exact: cams[camIndex].deviceId };
    else v.facingMode = { ideal: 'environment' };
    return { audio: false, video: v };
  }
  function startCamera() {
    status('Opening the camera...');
    // getUserMedia is asked inside the click, as iOS requires; the decoder loads beside it.
    var cam = navigator.mediaDevices.getUserMedia(constraints());
    return Promise.all([cam, loadDecoder()]).then(function (got) {
      stream = got[0];
      track = stream.getVideoTracks()[0];
      var v = $('video');
      v.srcObject = stream;
      return v.play().catch(function () {});
    }).then(function () {
      return navigator.mediaDevices.enumerateDevices().then(function (list) {
        cams = list.filter(function (d) { return d.kind === 'videoinput'; });
      }, function () {});
    }).then(function () {
      describeCamera();
      setControls(true);
      startedAt = performance.now(); frames = 0; decodeMsTotal = 0;
      loop();
      status('Point the camera at a code.');
    }).catch(function (err) {
      var name = err && err.name;
      var why = {
        NotAllowedError: 'Camera access was refused. Allow the camera for this site in the browser settings, or use a photo.',
        NotFoundError: 'No camera was found on this device. Use a photo instead.',
        NotReadableError: 'The camera is in use by another app. Close it and try again.',
        OverconstrainedError: 'The camera cannot give the asked size.',
        SecurityError: 'The page is not allowed to use the camera (HTTPS, or a Permissions-Policy).'
      }[name] || ('The camera did not open: ' + (err && err.message || err));
      results.camera = { error: name || String(err), message: why };
      status(why);
      show('camOut', results.camera);
    });
  }
  function describeCamera() {
    var s = track.getSettings ? track.getSettings() : {};
    var c = track.getCapabilities ? track.getCapabilities() : {};
    hwZoom = (c && c.zoom && typeof c.zoom.max === 'number' && c.zoom.max > (c.zoom.min || 1)) ? c.zoom : null;
    $('video').style.transform = s.facingMode === 'user' ? 'scaleX(-1)' : '';
    results.camera = {
      label: track.label,
      cameras: cams.map(function (d) { return d.label || '(no label)'; }),
      settings: { width: s.width, height: s.height, frameRate: s.frameRate, facingMode: s.facingMode, zoom: s.zoom, torch: s.torch, focusMode: s.focusMode },
      capabilities: { zoom: c.zoom || null, torch: c.torch || null, focusMode: c.focusMode || null, width: c.width || null, height: c.height || null },
      zoomKind: hwZoom ? 'camera' : 'digital'
    };
    $('torchBtn').disabled = !(c && c.torch);
    $('switchBtn').disabled = cams.length < 2;
    $('zoomInfo').textContent = hwZoom ? 'camera zoom ' + hwZoom.min + '-' + hwZoom.max : 'digital zoom';
    show('camOut', results.camera);
  }
  function setControls(on) {
    $('stopBtn').disabled = !on; $('zoom').disabled = !on;
    Array.prototype.forEach.call(document.querySelectorAll('[data-zoom]'), function (b) { b.disabled = !on; });
    $('camBtn').disabled = on;
    if (!on) { $('torchBtn').disabled = true; $('switchBtn').disabled = true; }
  }
  function stopCamera() {
    if (loopTimer) clearTimeout(loopTimer);
    loopTimer = null;
    if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
    stream = null; track = null;
    $('video').srcObject = null;
    setControls(false);
    if (results.camera && frames) {
      results.camera.frames = frames;
      results.camera.meanDecodeMs = Math.round(decodeMsTotal / frames);
      results.camera.seconds = Math.round((performance.now() - startedAt) / 100) / 10;
    }
    status('Camera stopped.');
    refresh();
  }
  function setZoom(z) {
    zoomLevel = Math.max(1, Math.min(4, z));
    $('zoom').value = String(zoomLevel);
    if (hwZoom && track) {
      var target = Math.min(hwZoom.max, Math.max(hwZoom.min, zoomLevel));
      track.applyConstraints({ advanced: [{ zoom: target }] }).then(function () {
        $('zoomInfo').textContent = 'camera zoom ' + target.toFixed(1);
      }, function (e) { $('zoomInfo').textContent = 'camera zoom refused: ' + e.name; });
      $('video').style.transform = '';
    } else {
      var mirror = results.camera && results.camera.settings && results.camera.settings.facingMode === 'user';
      $('video').style.transform = 'scale(' + zoomLevel + ')' + (mirror ? ' scaleX(-1)' : '');
      $('zoomInfo').textContent = 'digital zoom ' + zoomLevel.toFixed(1) + 'x';
    }
  }

  /* The frame to decode: whole frame, or under digital zoom the centre
     1/zoom of it drawn back at full size (the plan's centre crop, enlarged). */
  function grab() {
    var v = $('video'), w = v.videoWidth, h = v.videoHeight;
    if (!w || !h) return null;
    var z = hwZoom ? 1 : zoomLevel;
    var cw = Math.round(w / z), ch = Math.round(h / z);
    canvas.width = Math.min(w, 1920); canvas.height = Math.round(canvas.width * ch / cw);
    ctx.drawImage(v, Math.round((w - cw) / 2), Math.round((h - ch) / 2), cw, ch, 0, 0, canvas.width, canvas.height);
    return ctx.getImageData(0, 0, canvas.width, canvas.height);
  }
  function loop() {
    if (!stream || !Z) return;
    var img = grab();
    if (!img) { loopTimer = setTimeout(loop, 100); return; }
    var t = performance.now();
    Z.readBarcodes(img, { tryHarder: true, maxNumberOfSymbols: 4 }).then(function (list) {
      var ms = performance.now() - t;
      frames++; decodeMsTotal += ms;
      list.forEach(function (r) { if (r && r.isValid !== false && r.text) onRead(r, ms); });
      if (!list.length) lastRead = { text: null, format: null, count: 0 };
      loopTimer = setTimeout(loop, 60);
    }, function (err) {
      results.camera.decodeError = String(err && err.message || err);
      loopTimer = setTimeout(loop, 500);
    });
  }
  function onRead(r, ms) {
    // 1D codes need the same text on two frames in a row; 2D codes carry error correction.
    if (r.text === lastRead.text && r.format === lastRead.format) lastRead.count++;
    else lastRead = { text: r.text, format: r.format, count: 1 };
    var need = LINEAR[r.format] ? 2 : 1;
    if (lastRead.count !== need) return;
    var key = r.format + '|' + r.text;
    if (seen[key]) { status('Already read: ' + r.text); return; }
    seen[key] = true;
    var how = (hwZoom ? 'camera zoom ' : 'digital zoom ') + zoomLevel.toFixed(1) + 'x, ' + need + ' frame(s)';
    addRead(r.text, r.format, how, Math.round(performance.now() - startedAt), Math.round(ms));
    status('Read ' + r.text + ', ' + r.format, true);
    if (navigator.vibrate) try { navigator.vibrate(60); } catch (x) {}
  }
  function addRead(text, format, how, msSinceStart, decodeMs) {
    results.reads.push({ text: text, format: format, how: how, msSinceStart: msSinceStart, decodeMs: decodeMs });
    var tr = document.createElement('tr');
    [String(results.reads.length), text, format, how, String(msSinceStart)].forEach(function (c) {
      var td = document.createElement('td'); td.textContent = c; tr.appendChild(td);
    });
    $('reads').appendChild(tr);
    refresh();
  }

  /* Pinch on the picture sets the zoom (touch-action: none keeps the page still). */
  (function pinch() {
    var pts = {}, startDist = 0, startZoom = 1;
    var stage = $('stage');
    function dist() { var p = Object.keys(pts).map(function (k) { return pts[k]; }); return Math.hypot(p[0].x - p[1].x, p[0].y - p[1].y); }
    stage.addEventListener('pointerdown', function (e) { pts[e.pointerId] = { x: e.clientX, y: e.clientY }; if (Object.keys(pts).length === 2) { startDist = dist(); startZoom = zoomLevel; } });
    stage.addEventListener('pointermove', function (e) {
      if (!pts[e.pointerId]) return;
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      if (Object.keys(pts).length === 2 && startDist > 0 && stream) setZoom(startZoom * dist() / startDist);
    });
    ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (t) { stage.addEventListener(t, function (e) { delete pts[e.pointerId]; startDist = 0; }); });
  })();

  /* ---- 5. photo ---- */
  function photo(input, how) {
    var f = input.files && input.files[0];
    if (!f) return;
    var p = { how: how, name: f.name, type: f.type, bytes: f.size };
    results.photos.push(p);
    show('photoOut', 'Reading the picture...');
    var head = f.slice(0, 16).arrayBuffer().then(function (b) {
      var u = new Uint8Array(b);
      p.magic = (u[0] === 0xFF && u[1] === 0xD8) ? 'jpeg' : (u[0] === 0x89 && u[1] === 0x50) ? 'png'
        : (String.fromCharCode.apply(null, u.subarray(4, 12)).indexOf('ftyphei') === 0 || String.fromCharCode.apply(null, u.subarray(4, 12)).indexOf('ftypmif1') === 0) ? 'heic' : 'other';
    });
    var t0 = performance.now();
    Promise.all([head, loadDecoder()]).then(function () {
      return createImageBitmap(f, { imageOrientation: 'from-image' });
    }).then(function (bmp) {
      p.size = bmp.width + 'x' + bmp.height;
      var scale = Math.min(1, 2560 / Math.max(bmp.width, bmp.height));
      var c = document.createElement('canvas');
      c.width = Math.round(bmp.width * scale); c.height = Math.round(bmp.height * scale);
      c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
      if (bmp.close) bmp.close();
      p.decodedAt = c.width + 'x' + c.height;
      p.prepareMs = Math.round(performance.now() - t0);
      var t1 = performance.now();
      return Z.readBarcodes(c.getContext('2d').getImageData(0, 0, c.width, c.height), { tryHarder: true, maxNumberOfSymbols: 8 }).then(function (list) {
        p.decodeMs = Math.round(performance.now() - t1);
        p.found = list.map(function (r) { return { text: r.text, format: r.format }; });
        list.forEach(function (r) { addRead(r.text, r.format, how, 0, p.decodeMs); });
        c.width = c.height = 1;
      });
    }).then(function () { show('photoOut', p); }, function (err) { p.error = String(err && err.message || err); show('photoOut', p); });
    input.value = '';
  }

  /* ---- 7. upload into a File Upload field (Part B, phase B0) ---- */

  /* A PDF of JPEG pages, written by hand as the plan's own writer will be:
     Catalog, Pages, and per page a Page, a content stream and an image
     XObject (DCTDecode). Built from byte parts so every offset in the xref is
     a byte offset; each xref entry is exactly 20 bytes. pages: [{jpeg:
     Uint8Array, w, h, dpi}]. */
  function pdfFromJpegs(pages) {
    var enc = new TextEncoder(), parts = [], offset = 0, offsets = [];
    function put(x) { var b = typeof x === 'string' ? enc.encode(x) : x; parts.push(b); offset += b.length; }
    function obj(n, body, stream) {
      offsets[n] = offset;
      put(n + ' 0 obj\n' + body);
      if (stream) { put('\nstream\n'); put(stream); put('\nendstream'); }
      put('\nendobj\n');
    }
    put('%PDF-1.4\n'); put(new Uint8Array([0x25, 0xE2, 0xE3, 0xCF, 0xD3, 0x0A]));
    var kids = pages.map(function (_, i) { return (3 + i * 3) + ' 0 R'; }).join(' ');
    obj(1, '<< /Type /Catalog /Pages 2 0 R >>');
    obj(2, '<< /Type /Pages /Kids [' + kids + '] /Count ' + pages.length + ' >>');
    pages.forEach(function (p, i) {
      var n = 3 + i * 3, W = +(p.w * 72 / p.dpi).toFixed(2), H = +(p.h * 72 / p.dpi).toFixed(2);
      var content = enc.encode('q ' + W + ' 0 0 ' + H + ' 0 0 cm /Im0 Do Q');
      obj(n, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + W + ' ' + H + '] /Resources << /XObject << /Im0 ' + (n + 2) + ' 0 R >> >> /Contents ' + (n + 1) + ' 0 R >>');
      obj(n + 1, '<< /Length ' + content.length + ' >>', content);
      obj(n + 2, '<< /Type /XObject /Subtype /Image /Width ' + p.w + ' /Height ' + p.h + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + p.jpeg.length + ' >>', p.jpeg);
    });
    var count = 3 + pages.length * 3, xref = offset;
    var x = 'xref\n0 ' + count + '\n0000000000 65535 f \n';
    for (var k = 1; k < count; k++) x += ('000000000' + offsets[k]).slice(-10) + ' 00000 n \n';
    put(x + 'trailer\n<< /Size ' + count + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF\n');
    return new Blob(parts, { type: 'application/pdf' });
  }
  /* One A4 page at 150 dpi as a JPEG: the size document capture uses by default. */
  function testPage() {
    var c = document.createElement('canvas'); c.width = 1240; c.height = 1754;
    var g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    g.strokeStyle = '#0b6e69'; g.lineWidth = 6; g.strokeRect(60, 60, c.width - 120, c.height - 120);
    g.fillStyle = '#141b22'; g.font = 'bold 56px sans-serif'; g.fillText('Camera spike: upload test', 120, 220);
    g.font = '36px sans-serif';
    [new Date().toString().slice(0, 33), navigator.userAgent.slice(0, 60), 'Written by js/temporal_camera_spike.js.', 'Safe to delete.'].forEach(function (t, i) { g.fillText(t, 120, 320 + i * 60); });
    return new Promise(function (ok) { c.toBlob(function (b) { ok({ blob: b, w: c.width, h: c.height }); }, 'image/jpeg', 0.75); });
  }
  /* The plan's name cleaning (section 11): accents folded to plain letters
     (é to e), a typed .pdf/.jpg/.jpeg dropped (the extension is added after),
     white space to "_", anything else outside A-Z a-z 0-9 . _ - dropped,
     runs of "_" collapsed, at most 100 characters. */
  function cleanName(s) {
    s = String(s || '');
    if (s.normalize) s = s.normalize('NFD').replace(/[̀-ͯ]/g, '');
    s = s.trim().replace(/\.(pdf|jpe?g)$/i, '').replace(/\s+/g, '_').replace(/[^A-Za-z0-9._-]/g, '')
      .replace(/_{2,}/g, '_').replace(/\.{2,}/g, '.').replace(/^[._-]+/, '').replace(/[._-]+$/, '').slice(0, 100);
    return s || 'spike_upload_test';
  }
  function uploadUrl() {
    var u = cfg.upload, f = fieldOf($('upField').value);
    if (!f) return null;
    var q = 'pid=' + encodeURIComponent(u.pid) + '&id=' + encodeURIComponent($('upRecord').value.trim()) + '&page=' + encodeURIComponent(f.form) +
      '&instance=' + encodeURIComponent(Math.max(1, parseInt($('upInstance').value, 10) || 1));
    if (u.longitudinal && $('upEvent').value) q += '&event_id=' + encodeURIComponent($('upEvent').value);
    return u.dataEntry + '?' + q;
  }
  function fieldOf(name) { return (cfg.upload.fileFields || []).filter(function (f) { return f.field === name; })[0] || null; }
  function frameWin() { var fr = $('upFrame'); try { return fr.contentWindow && fr.contentWindow.document ? fr.contentWindow : null; } catch (x) { return null; } }
  function waitFor(test, ms) {
    return new Promise(function (ok) {
      var t0 = Date.now();
      (function tick() { var v; try { v = test(); } catch (x) { v = null; } if (v) return ok(v); if (Date.now() - t0 > ms) return ok(null); setTimeout(tick, 200); })();
    });
  }
  function visibleDialogs(d) {
    return Array.prototype.filter.call(d.querySelectorAll('.ui-dialog'), function (el) { return el.offsetParent !== null; })
      .map(function (el) { return el.textContent.replace(/\s+/g, ' ').trim().slice(0, 300); });
  }
  function openForm() {
    var url = uploadUrl();
    if (!url || !$('upRecord').value.trim()) { show('upOut', 'Choose a field and type a record name first.'); return; }
    var fr = $('upFrame');
    fr.style.display = 'block';
    show('upOut', 'Opening the form...');
    fr.onload = function () {
      var w = frameWin();
      var d = w && w.document;
      var f = $('upField').value;
      var row = d && d.getElementById(f + '-tr');
      var info = {
        url: url,
        opened: !!d,
        formFound: !!(d && d.forms && d.forms.form),
        fieldRowFound: !!row,
        uploadLinkShown: !!(row && Array.prototype.some.call(row.querySelectorAll('a.fileuploadlink'), function (a) { return a.offsetParent !== null; })),
        valueNow: (function () { var h = d && d.querySelector('input[name="' + f + '"]'); return h ? h.value : null; })(),
        functions: w ? { filePopUp: typeof w.filePopUp, uploadFilePreProcess: typeof w.uploadFilePreProcess, startUpload: typeof w.startUpload, stopUpload: typeof w.stopUpload, fileTypeAllowed: typeof w.fileTypeAllowed, jQuery: typeof w.jQuery } : null,
        restricted_upload_file_types: w && 'restricted_upload_file_types' in w ? w.restricted_upload_file_types : '(not defined)',
        redcapVersionInPage: w && typeof w.redcap_version !== 'undefined' ? w.redcap_version : null
      };
      results.uploadForm = info;
      $('upPdf').disabled = $('upJpg').disabled = !(info.functions && info.functions.filePopUp === 'function');
      $('upReload').disabled = false;
      show('upOut', info);
      if (pendingReload) { var p = pendingReload; pendingReload = null; p.afterReloadValue = info.valueNow; p.keptWithoutSave = !!p.docId && info.valueNow === p.docId; show('upOut', p); }
    };
    fr.src = url;
  }
  var pendingReload = null;
  function upload(kind) {
    var w = frameWin(), f = $('upField').value;
    var rep = { kind: kind, field: f, record: $('upRecord').value.trim(), instance: $('upInstance').value, event: $('upEvent').value || null };
    results.uploads.push(rep);
    if (!w) { rep.error = 'the form is not open (or not readable from this page)'; show('upOut', rep); return; }
    var d = w.document;
    var hidden = d.querySelector('input[name="' + f + '"]');
    rep.valueBefore = hidden ? hidden.value : null;
    var es = d.getElementById('field_validation_error_state');
    rep.fieldValidationErrorState = es ? es.value : null;
    show('upOut', 'Building the test file...');
    testPage().then(function (pg) {
      return pg.blob.arrayBuffer().then(function (buf) {
        var name = cleanName($('upName').value);
        if (kind === 'pdf') return { blob: pdfFromJpegs([{ jpeg: new Uint8Array(buf), w: pg.w, h: pg.h, dpi: 150 }]), name: name + '.pdf', type: 'application/pdf' };
        return { blob: pg.blob, name: name + '.jpg', type: 'image/jpeg' };
      });
    }).then(function (file) {
      rep.fileName = file.name; rep.fileBytes = file.blob.size;
      w.filePopUp(f, 0, 0);
      return waitFor(function () { return d.querySelector('#form_file_upload input[name="myfile"]') || d.querySelector('input[type="file"][name="myfile"]'); }, 6000).then(function (input) {
        if (!input) throw new Error('REDCap\'s upload dialog did not show its file input (myfile)');
        var box = d.getElementById('file_upload');
        rep.dialogText = box ? box.textContent.replace(/\s+/g, ' ').trim().slice(0, 400) : null;
        var dt = new w.DataTransfer();
        dt.items.add(new w.File([file.blob], file.name, { type: file.type }));
        input.files = dt.files;
        rep.fileSet = input.files.length === 1 && input.files[0].name === file.name;
        rep.inputValue = input.value;
        var t0 = performance.now();
        if (typeof w.uploadFilePreProcess !== 'function') throw new Error('uploadFilePreProcess is not defined in this REDCap');
        w.uploadFilePreProcess();
        show('upOut', 'Uploading through REDCap\'s dialog... (answer REDCap\'s password prompt if it shows one)');
        return waitFor(function () { var h = d.querySelector('input[name="' + f + '"]'); return h && h.value && h.value !== rep.valueBefore ? h.value : null; }, 90000).then(function (val) {
          rep.ms = Math.round(performance.now() - t0);
          rep.docId = val;
          rep.ok = !!val;
          var row = d.getElementById(f + '-tr');
          var a = row && row.querySelector('a[href*="file_download"], a.filedownloadlink, #' + f + '-link a, a[id^="' + f + '-link"]');
          rep.shownName = a ? a.textContent.trim() : null;
          rep.shownTitle = a ? (a.getAttribute('title') || null) : null;
          rep.rowText = row ? row.textContent.replace(/\s+/g, ' ').trim().slice(0, 200) : null;
          rep.dialogsAfter = visibleDialogs(d);
          rep.valueChangedFlag = typeof w.dataEntryFormValuesChanged !== 'undefined' ? w.dataEntryFormValuesChanged : null;
          show('upOut', rep);
        });
      });
    }).catch(function (err) {
      rep.ok = false; rep.error = String(err && err.message || err);
      try { rep.dialogsAfter = visibleDialogs(d); } catch (x) {}
      show('upOut', rep);
    });
  }
  /* Reload the form without saving it: does the uploaded file stay in the
     record (REDCap wrote it at upload), or does it wait for a form save? */
  function reloadForm() {
    var w = frameWin();
    pendingReload = results.uploads.length ? results.uploads[results.uploads.length - 1] : { note: 'reload before any upload' };
    if (w) { try { w.dataEntryFormValuesChanged = false; w.onbeforeunload = null; if (w.jQuery) w.jQuery(w).off('beforeunload'); } catch (x) {} }
    openForm();
  }
  (function fillUploadControls() {
    var u = cfg.upload || {};
    var sel = $('upField');
    (u.fileFields || []).forEach(function (f) {
      var o = document.createElement('option'); o.value = f.field; o.textContent = f.field + ' (' + f.form + ')' + (f.label ? ': ' + f.label : ''); sel.appendChild(o);
    });
    if (!(u.fileFields || []).length) { var o = document.createElement('option'); o.textContent = 'No File Upload field in this project'; sel.appendChild(o); $('upOpen').disabled = true; }
    if (u.longitudinal) {
      $('upEventWrap').hidden = false;
      (u.events || []).forEach(function (e) { var o = document.createElement('option'); o.value = e.id; o.textContent = e.name; $('upEvent').appendChild(o); });
    }
    $('upName').value = 'spike_upload_test_' + new Date().toISOString().slice(0, 10);
  })();

  // For checking the spike itself from a console: the PDF writer and the name cleaner.
  window.__cameraSpike = { pdfFromJpegs: pdfFromJpegs, cleanName: cleanName, testPage: testPage };

  /* ---- wiring ---- */
  $('upOpen').addEventListener('click', openForm);
  $('upPdf').addEventListener('click', function () { upload('pdf'); });
  $('upJpg').addEventListener('click', function () { upload('jpeg'); });
  $('upReload').addEventListener('click', reloadForm);
  $('headersBtn').addEventListener('click', headers);
  $('decoderBtn').addEventListener('click', function () { loadDecoder().catch(function () {}); });
  $('camBtn').addEventListener('click', startCamera);
  $('stopBtn').addEventListener('click', stopCamera);
  $('switchBtn').addEventListener('click', function () {
    if (cams.length < 2) return;
    var cur = track && track.getSettings ? track.getSettings().deviceId : null;
    var at = cams.findIndex(function (d) { return d.deviceId === cur; });
    camIndex = (at + 1) % cams.length;
    stopCamera(); startCamera();
  });
  $('torchBtn').addEventListener('click', function () {
    if (!track) return;
    torchOn = !torchOn;
    track.applyConstraints({ advanced: [{ torch: torchOn }] }).then(function () {
      $('torchBtn').setAttribute('aria-pressed', String(torchOn));
    }, function (e) { torchOn = !torchOn; status('Light refused: ' + e.name); });
  });
  $('zoom').addEventListener('input', function () { setZoom(parseFloat(this.value)); });
  Array.prototype.forEach.call(document.querySelectorAll('[data-zoom]'), function (b) {
    b.addEventListener('click', function () { setZoom(parseFloat(b.getAttribute('data-zoom'))); });
  });
  $('photoCam').addEventListener('change', function () { photo(this, 'photo from camera app'); });
  $('photoPick').addEventListener('change', function () { photo(this, 'picture chosen'); });
  $('copyBtn').addEventListener('click', function () {
    refresh();
    var ta = $('results');
    var done = function () { $('copyBtn').textContent = 'Copied'; setTimeout(function () { $('copyBtn').textContent = 'Copy results'; }, 1500); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(ta.value).then(done, function () { ta.select(); document.execCommand('copy'); done(); });
    else { ta.select(); document.execCommand('copy'); done(); }
  });
  document.addEventListener('visibilitychange', function () { if (document.hidden && stream) stopCamera(); });
  window.addEventListener('pagehide', function () { if (stream) stopCamera(); });

  env();
  refresh();
})();
