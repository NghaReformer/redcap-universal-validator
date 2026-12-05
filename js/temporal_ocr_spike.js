/*
 * js/temporal_ocr_spike.js - the browser half of pages/temporal_ocr_spike.php (OCR plan, phase O0,
 * reports/ocr-scan-feasibility-2026-12-05.md, section 11; 2026-12-05). TEMPORARY: never ships,
 * delete from the server after the spike.
 *
 * Measures on each device what phase O0 must settle: the cold load of the reader from the REDCap
 * server (each file's time, size and sha256, the sessions' start), the time a frame takes, and
 * how the four outcomes (auto, confirm, choose, refuse) fall on printed labels whose IDs the page
 * knows (js/temporal_ocr_labels.json). "Read label" runs one attempt under the A5 policy: write on
 * the first frame that gives auto, within 5 frames; a correction needs two frames that agree.
 * "Read rack" reads the whole visible picture once in multiple mode. Every frame's result is kept,
 * so other policies can be scored later from the copied results.
 */
(function () {
  'use strict';
  var cfg = JSON.parse(document.getElementById('ocr-spike-config').textContent);
  var $ = function (id) { return document.getElementById(id); };
  var results = { when: new Date().toISOString(), env: null, loads: [], attempts: [], racks: [], photos: [], errors: [], outsideRequests: [] };
  var worker = null, ready = false, loadInfo = null, frameSeq = 0, pending = Object.create(null);
  var labelsDoc = null, truth = new Map();         /* ID -> {n, family, font, pt} */
  var stream = null, track = null, cams = [], camIndex = -1, torchOn = false;
  var busy = false, looping = false, lastAttemptId = null;
  var canvas = document.createElement('canvas');
  var ctx = canvas.getContext('2d', { willReadFrequently: true });
  var MAX_FRAMES = 5;

  function show(id, obj) { $(id).textContent = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2); refresh(); }
  function refresh() {
    results.outsideRequests = outside();
    results.summary = summary();
    $('summary').textContent = JSON.stringify(results.summary, null, 1);
    $('results').value = JSON.stringify(results, null, 1);
  }
  function outside() {
    var list = [];
    try {
      performance.getEntriesByType('resource').forEach(function (e) {
        try { if (new URL(e.name, location.href).origin !== location.origin) list.push(e.name); } catch (x) { list.push(String(e.name)); }
      });
    } catch (x) {}
    if (loadInfo && Array.isArray(loadInfo.outsideRequests)) list = list.concat(loadInfo.outsideRequests);
    return list;
  }
  function err(where, e) {
    var msg = String(e && e.message || e);
    results.errors.push({ where: where, error: msg, at: new Date().toISOString() });
    refresh();
    return msg;
  }
  function median(a) { if (!a.length) return null; var s = a.slice().sort(function (x, y) { return x - y; }); return s[s.length >> 1]; }

  /* ---- 1. environment ---- */
  function env() {
    var e = {
      userAgent: navigator.userAgent,
      secureContext: window.isSecureContext,
      crossOriginIsolated: !!window.crossOriginIsolated,
      hardwareConcurrency: navigator.hardwareConcurrency || null,
      deviceMemoryGB: navigator.deviceMemory || null,
      mediaDevices: !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia),
      webgpu: !!navigator.gpu,
      worker: typeof Worker === 'function',
      createImageBitmap: typeof window.createImageBitmap === 'function',
      screen: screen.width + 'x' + screen.height + ' @' + (window.devicePixelRatio || 1),
      viewport: window.innerWidth + 'x' + window.innerHeight,
      server: cfg.server,
      vendorVersion: cfg.vendorVersion,
      missingFiles: cfg.missing
    };
    if (window.performance && performance.memory) e.jsHeapLimitMB = Math.round(performance.memory.jsHeapSizeLimit / 1048576);
    results.env = e;
    show('envOut', e);
  }

  /* ---- labels and rules ---- */
  function rules() {
    var out = {};
    var fams = labelsDoc ? labelsDoc.families : {};
    Object.keys(fams).forEach(function (k) { out[k] = { pattern: fams[k].pattern, algorithm: fams[k].algorithm }; });
    return out;
  }
  function currentRule() {
    var k = $('rule').value;
    if (k === 'custom') return { key: 'custom', pattern: $('cPattern').value.trim(), algorithm: $('cAlg').value.trim() || 'none' };
    var r = rules()[k];
    return r ? { key: k, pattern: r.pattern, algorithm: r.algorithm } : null;
  }
  function loadLabels() {
    return fetch(cfg.urls.labels, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('labels answered HTTP ' + r.status);
      return r.json();
    }).then(function (doc) {
      labelsDoc = doc;
      doc.labels.forEach(function (l) { truth.set(l.id, { n: l.n, family: l.family, font: l.font, pt: l.pt }); });
      doc.racks.forEach(function (rk) { rk.ids.forEach(function (id, i) { truth.set(id, { n: rk.name + '-' + (i + 1), family: rk.family, font: rk.font, pt: rk.pt }); }); });
      var sel = $('rule');
      Object.keys(doc.families).forEach(function (k) {
        var o = document.createElement('option');
        o.value = k; o.textContent = 'Family ' + k + ' (' + doc.families[k].example + ')';
        sel.appendChild(o);
      });
      var c = document.createElement('option'); c.value = 'custom'; c.textContent = 'Custom'; sel.appendChild(c);
      ruleNote();
    }, function (e) { err('labels', e); });
  }
  function ruleNote() {
    $('customRow').hidden = $('rule').value !== 'custom';
    var r = currentRule();
    $('ruleNote').textContent = r ? 'Pattern ' + r.pattern + ', check ' + r.algorithm : '';
  }
  function owned(id) {
    if (!id) return null;
    if (truth.has(id)) return truth.get(id);
    var own = $('ownTruth').value.split(/\s+/).filter(Boolean);
    return own.indexOf(id) >= 0 ? { n: 'own', family: 'custom' } : null;
  }

  /* ---- 2. reader ---- */
  function variants() {
    var sel = $('variant');
    Object.keys(cfg.variants).forEach(function (k) {
      var o = document.createElement('option'); o.value = k; o.textContent = k === 'float' ? 'float (pinned)' : k; sel.appendChild(o);
    });
  }
  function loadReader() {
    if (worker) { worker.terminate(); worker = null; ready = false; }
    var v = cfg.variants[$('variant').value] || cfg.variants.float;
    var t0 = performance.now();
    show('loadOut', 'Loading... (about 27 MB the first time on this device)');
    $('loadBtn').disabled = true;
    return new Promise(function (ok) {
      try { worker = new Worker(cfg.urls.worker); } catch (e) { show('loadOut', 'Worker did not start: ' + err('worker', e)); $('loadBtn').disabled = false; return ok(); }
      worker.onerror = function (e) { show('loadOut', 'Worker error: ' + err('worker', e.message || e)); $('loadBtn').disabled = false; ok(); };
      worker.onmessage = function (ev) {
        var m = ev.data || {};
        if (m.type === 'ready') {
          ready = true;
          loadInfo = m.load;
          loadInfo.clickToReadyMs = Math.round(performance.now() - t0);
          if (window.performance && performance.memory) loadInfo.pageHeapMB = Math.round(performance.memory.usedJSHeapSize / 1048576);
          loadInfo.firstFrameMs = null;
          results.loads.push(loadInfo);
          show('loadOut', loadInfo);
          $('loadBtn').disabled = false;
          enable();
          ok();
        } else if (m.type === 'error') {
          results.loads.push({ variant: $('variant').value, error: m.error, stack: m.stack });
          show('loadOut', 'Reader did not load: ' + m.error);
          $('loadBtn').disabled = false;
          ok();
        } else if (m.type === 'frame' && pending[m.id]) {
          var cb = pending[m.id]; delete pending[m.id]; cb(m);
        }
      };
      worker.postMessage({ type: 'init', variant: $('variant').value, sha256: { wasm: cfg.sha256.wasm, mjs: cfg.sha256.mjs, dict: cfg.sha256.dict, det: v.detSha, rec: v.recSha },
        urls: { engine: cfg.urls.engine, pipeline: cfg.urls.pipeline, ort: cfg.urls.ort, mjs: cfg.urls.mjs, wasm: cfg.urls.wasm, dict: cfg.urls.dict, det: v.det, rec: v.rec } });
    });
  }
  function runFrame(img, mode, detLimit) {
    return new Promise(function (ok, no) {
      var id = ++frameSeq, t0 = performance.now();
      pending[id] = function (m) {
        if (m.error) return no(new Error(m.error));
        m.out.roundTripMs = Math.round(performance.now() - t0);
        if (loadInfo && loadInfo.firstFrameMs === null) { loadInfo.firstFrameMs = m.out.roundTripMs; show('loadOut', loadInfo); }
        ok(m.out);
      };
      worker.postMessage({ type: 'frame', id: id, width: img.width, height: img.height, gray: img.data.buffer, rule: currentRule(), mode: mode, detLimit: detLimit }, [img.data.buffer]);
    });
  }

  /* ---- 4. camera ---- */
  function enable() {
    var on = !!(stream && ready);
    $('readBtn').disabled = !on || busy;
    $('rackBtn').disabled = !on || busy;
    $('loopBtn').disabled = !on;
  }
  function startCamera(deviceId) {
    stopCamera();
    var video = deviceId ? { deviceId: { exact: deviceId }, width: { ideal: 1920 }, height: { ideal: 1080 } }
      : { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } };
    return navigator.mediaDevices.getUserMedia({ video: video, audio: false }).then(function (s) {
      stream = s;
      track = s.getVideoTracks()[0];
      $('video').srcObject = s;
      var info = { label: track.label, settings: track.getSettings ? track.getSettings() : null };
      var caps = track.getCapabilities ? track.getCapabilities() : {};
      info.capabilities = { zoom: caps.zoom || null, torch: !!caps.torch, focusMode: caps.focusMode || null, width: caps.width || null, height: caps.height || null };
      results.camera = info;
      if (caps.zoom) { var z = $('zoom'); z.min = caps.zoom.min; z.max = Math.min(caps.zoom.max, 8); z.step = caps.zoom.step || 0.1; z.value = (info.settings && info.settings.zoom) || caps.zoom.min; z.disabled = false; }
      $('torchBtn').disabled = !caps.torch;
      $('stopBtn').disabled = false;
      return navigator.mediaDevices.enumerateDevices();
    }).then(function (list) {
      cams = list.filter(function (d) { return d.kind === 'videoinput'; });
      $('switchBtn').disabled = cams.length < 2;
      enable();
      refresh();
    }, function (e) { show('detail', 'Camera: ' + err('camera', e)); });
  }
  function stopCamera() {
    looping = false; $('loopBtn').setAttribute('aria-pressed', 'false');
    if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
    stream = null; track = null; torchOn = false;
    $('stopBtn').disabled = true; $('torchBtn').disabled = true; $('zoom').disabled = true;
    enable();
  }
  /* The part of the video frame under a part of the stage (object-fit: cover), in video pixels. */
  function videoRect(fx0, fy0, fx1, fy1) {
    var v = $('video'), st = $('stage'), vw = v.videoWidth, vh = v.videoHeight, cw = st.clientWidth, ch = st.clientHeight;
    var k = Math.max(cw / vw, ch / vh), ox = (cw - vw * k) / 2, oy = (ch - vh * k) / 2;
    var x0 = Math.max(0, Math.round((fx0 * cw - ox) / k)), y0 = Math.max(0, Math.round((fy0 * ch - oy) / k));
    var x1 = Math.min(vw, Math.round((fx1 * cw - ox) / k)), y1 = Math.min(vh, Math.round((fy1 * ch - oy) / k));
    return { x: x0, y: y0, w: x1 - x0, h: y1 - y0, videoW: vw, videoH: vh };
  }
  /* the part (sx, sy, sw, sh) of a video or picture as gray pixels, scaled to dw x dh */
  function gray(source, sx, sy, sw, sh, dw, dh) {
    dw = dw || sw; dh = dh || sh;
    canvas.width = dw; canvas.height = dh;
    ctx.drawImage(source, sx, sy, sw, sh, 0, 0, dw, dh);
    var px = ctx.getImageData(0, 0, dw, dh).data, out = new Uint8Array(dw * dh);
    for (var i = 0, j = 0; j < out.length; i += 4, j++) out[j] = (px[i] * 77 + px[i + 1] * 150 + px[i + 2] * 29) >> 8;
    return { width: dw, height: dh, data: out };
  }
  function grab(whole) {
    var r = whole ? videoRect(0, 0, 1, 1) : videoRect(0.18, 0.22, 0.82, 0.78);
    var t0 = performance.now(), img = gray($('video'), r.x, r.y, r.w, r.h);
    img.grabMs = Math.round(performance.now() - t0);
    img.rect = r;
    return img;
  }
  function flash(kind) {
    var a = $('aim');
    a.className = 'aim ' + kind;
    setTimeout(function () { a.className = 'aim'; }, 600);
  }

  /* ---- one attempt (A5) ---- */
  function attempt() {
    if (busy || !ready || !stream) return Promise.resolve();
    busy = true; enable();
    var rule = currentRule(), detLimit = +$('detLimit').value;
    var rec = { n: results.attempts.length + 1, at: new Date().toISOString(), rule: rule, detLimit: detLimit, variant: loadInfo.variant, zoom: track && track.getSettings ? track.getSettings().zoom || null : null, torch: torchOn, frames: [] };
    var agree = Object.create(null);
    $('outcome').className = ''; $('outcome').textContent = 'Reading...'; $('detail').textContent = '';
    function step(i) {
      if (i >= MAX_FRAMES) return Promise.resolve(null);
      var img = grab(false);
      var grabMs = img.grabMs, size = [img.width, img.height];
      return runFrame(img, 'single', detLimit).then(function (o) {
        rec.frames.push({ verdict: o.verdict, text: o.text, choices: o.choices, swaps: o.swaps, read: o.read, twin: o.twin, greedy: o.greedy, ms: o.totalMs, detMs: o.detMs, recMs: o.recMs, postMs: o.postMs, roundTripMs: o.roundTripMs, grabMs: grabMs, size: size, detSize: o.detSize, boxes: o.nBoxes });
        $('detail').textContent = 'frame ' + (i + 1) + ': ' + o.verdict + (o.text ? ' ' + o.text : '') + ' (' + o.roundTripMs + ' ms)';
        if (o.verdict === 'auto') return { outcome: 'auto', text: o.text, frame: i + 1 };
        if (o.verdict === 'confirm') {
          agree[o.text] = (agree[o.text] || 0) + 1;
          if (agree[o.text] >= 2) return { outcome: 'confirm', text: o.text, frame: i + 1, swaps: o.swaps, read: o.read };
        }
        return step(i + 1);
      });
    }
    return step(0).then(function (end) {
      if (!end) {
        var ch = rec.frames.filter(function (f) { return f.verdict === 'choose'; });
        var cf = rec.frames.filter(function (f) { return f.verdict === 'confirm'; });
        end = ch.length ? { outcome: 'choose', choices: ch[ch.length - 1].choices, frame: MAX_FRAMES } :
          cf.length ? { outcome: 'refuse', note: 'one confirm frame, no second to agree', offered: cf[0].text, frame: MAX_FRAMES } : { outcome: 'refuse', frame: MAX_FRAMES };
      }
      rec.outcome = end.outcome; rec.text = end.text || null; rec.framesUsed = end.frame; rec.choices = end.choices || null; rec.offered = end.offered || null;
      var t = owned(rec.text);
      rec.truth = rec.text ? (t ? 'right' : 'WRONG') : null;
      rec.label = t ? t.n : null;
      if (end.choices) rec.choicesTruth = end.choices.map(function (c) { return owned(c) ? c + ' (on sheet)' : c; });
      rec.repeat = !!(rec.text && rec.text === lastAttemptId);
      if (rec.text) lastAttemptId = rec.text;
      rec.msPerFrame = median(rec.frames.map(function (f) { return f.roundTripMs; }));
      results.attempts.push(rec);
      var o = $('outcome');
      o.className = rec.truth === 'WRONG' ? 'wrong' : rec.outcome;
      o.textContent = rec.outcome === 'auto' ? 'Written: ' + rec.text :
        rec.outcome === 'confirm' ? 'Tap to confirm: ' + rec.text + ' (read ' + (end.read || '?') + ')' :
        rec.outcome === 'choose' ? 'Choose: ' + rec.choices.join(' or ') : 'Not read';
      if (rec.truth === 'WRONG') o.textContent += '  (NOT on the sheet)';
      flash(rec.outcome);
      if (navigator.vibrate && rec.outcome === 'auto') navigator.vibrate(60);
      addRow(rec);
    }, function (e) { $('outcome').textContent = 'Error: ' + err('attempt', e); }).then(function () { busy = false; enable(); refresh(); });
  }
  function addRow(rec) {
    var tr = document.createElement('tr');
    [rec.n + (rec.repeat ? ' (again)' : ''), rec.outcome, rec.text || (rec.choices ? rec.choices.join(' / ') : ''), rec.truth ? rec.truth + (rec.label ? ' ' + rec.label : '') : '', rec.framesUsed, rec.msPerFrame].forEach(function (v, i) {
      var td = document.createElement('td'); td.textContent = v === null || v === undefined ? '' : String(v);
      if (i === 2) td.className = 'mono';
      if (i === 3 && rec.truth === 'WRONG') td.className = 'bad';
      tr.appendChild(td);
    });
    $('reads').insertBefore(tr, $('reads').firstChild);
  }
  function loop() {
    if (!looping) return;
    attempt().then(function () { if (looping) setTimeout(loop, 1500); });
  }

  /* ---- rack (multiple mode): one frame of the whole visible picture ---- */
  function rack() {
    if (busy || !ready || !stream) return;
    busy = true; enable();
    var rule = currentRule(), detLimit = Math.max(1280, +$('detLimit').value);
    $('outcome').className = ''; $('outcome').textContent = 'Reading the whole picture...';
    var img = grab(true), size = [img.width, img.height];
    runFrame(img, 'multiple', detLimit).then(function (o) {
      var rec = scoreRack(o, rule, detLimit, size);
      results.racks.push(rec);
      $('outcome').className = rec.writtenWrong ? 'wrong' : 'auto';
      $('outcome').textContent = 'Rack: ' + rec.written.length + ' written (' + rec.writtenWrong + ' not on the sheet), ' + rec.toConfirm.length + ' to check, ' + o.roundTripMs + ' ms';
      $('detail').textContent = rec.written.join(', ');
    }, function (e) { $('outcome').textContent = 'Error: ' + err('rack', e); }).then(function () { busy = false; enable(); refresh(); });
  }
  function scoreRack(o, rule, detLimit, size) {
    var rec = { n: results.racks.length + 1, at: new Date().toISOString(), rule: rule, detLimit: detLimit, size: size, ms: o.totalMs, roundTripMs: o.roundTripMs, detMs: o.detMs, recMs: o.recMs, lines: o.lines, written: o.written };
    rec.writtenWrong = o.written.filter(function (t) { return !owned(t); }).length;
    rec.toConfirm = o.lines.filter(function (l) { return l.verdict === 'confirm'; }).map(function (l) { return l.text; });
    rec.toChoose = o.lines.filter(function (l) { return l.verdict === 'choose'; }).map(function (l) { return l.choices; });
    /* the rack the written IDs belong to, and whether they came in its order */
    if (labelsDoc) {
      labelsDoc.racks.forEach(function (rk) {
        var idx = o.written.map(function (t) { return rk.ids.indexOf(t); }).filter(function (i) { return i >= 0; });
        if (idx.length && (!rec.rack || idx.length > rec.rackHits)) {
          rec.rack = rk.name; rec.rackHits = idx.length; rec.rackSize = rk.ids.length;
          rec.inOrder = idx.every(function (v, i) { return i === 0 || v > idx[i - 1]; });
        }
      });
    }
    return rec;
  }

  /* ---- 5. photo ---- */
  function photo(file) {
    if (!file) return;
    if (!ready) { show('photoOut', 'Load the reader first (section 2).'); return; }
    var info = { name: file.name, type: file.type, bytes: file.size };
    var t0 = performance.now();
    file.slice(0, 16).arrayBuffer().then(function (b) {
      info.magic = Array.prototype.map.call(new Uint8Array(b), function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
      return createImageBitmap(file);
    }).then(function (bmp) {
      info.decodeMs = Math.round(performance.now() - t0);
      info.size = [bmp.width, bmp.height];
      var k = Math.min(1, 2048 / Math.max(bmp.width, bmp.height)), w = Math.round(bmp.width * k), h = Math.round(bmp.height * k);
      var img = gray(bmp, 0, 0, bmp.width, bmp.height, w, h);
      if (bmp.close) bmp.close();
      var asRack = $('photoRack').checked;
      return runFrame(img, asRack ? 'multiple' : 'single', 1280).then(function (o) {
        if (asRack) { info.rack = scoreRack(o, currentRule(), 1280, [w, h]); }
        else { info.verdict = o.verdict; info.text = o.text; info.choices = o.choices; info.greedy = o.greedy; info.truth = o.text ? (owned(o.text) ? 'right' : 'WRONG') : null; }
        info.ms = o.totalMs;
        results.photos.push(info);
        show('photoOut', info);
      });
    }).catch(function (e) { info.error = err('photo', e); results.photos.push(info); show('photoOut', info); });
  }

  /* ---- summary ---- */
  function summary() {
    var at = results.attempts.filter(function (a) { return !a.repeat; });
    var s = { attempts: at.length, repeatsLeftOut: results.attempts.length - at.length };
    var by = {};
    at.forEach(function (a) {
      var k = (a.rule && a.rule.key) || '?';
      var g = by[k] = by[k] || { n: 0, autoRight: 0, autoWRONG: 0, confirmRight: 0, confirmWrong: 0, choose: 0, refuse: 0, autoWithin5: 0 };
      g.n++;
      if (a.outcome === 'auto') { if (a.truth === 'right') g.autoRight++; else g.autoWRONG++; g.autoWithin5++; }
      else if (a.outcome === 'confirm') { if (a.truth === 'right') g.confirmRight++; else g.confirmWrong++; }
      else g[a.outcome]++;
    });
    Object.keys(by).forEach(function (k) { by[k].autoRate = by[k].n ? Math.round(1000 * by[k].autoRight / by[k].n) / 10 + '%' : null; });
    s.byRule = by;
    var fr = [];
    at.forEach(function (a) { a.frames.forEach(function (f) { fr.push(f.roundTripMs); }); });
    s.frames = fr.length;
    s.medianFrameMs = median(fr);
    s.racks = results.racks.length;
    s.rackWrittenWrong = results.racks.reduce(function (t, r) { return t + r.writtenWrong; }, 0);
    return s;
  }

  function copy() {
    refresh();
    var t = $('results');
    var done = function () { $('copyBtn').textContent = 'Copied'; setTimeout(function () { $('copyBtn').textContent = 'Copy results'; }, 1500); };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(t.value).then(done, function () { t.select(); document.execCommand('copy'); done(); });
    else { t.select(); document.execCommand('copy'); done(); }
  }

  /* ---- wiring ---- */
  env();
  variants();
  loadLabels();
  $('loadBtn').onclick = loadReader;
  $('rule').onchange = ruleNote;
  $('cPattern').oninput = ruleNote; $('cAlg').oninput = ruleNote;
  $('camBtn').onclick = function () { startCamera(); };
  $('stopBtn').onclick = stopCamera;
  $('switchBtn').onclick = function () { if (!cams.length) return; camIndex = (camIndex + 1) % cams.length; startCamera(cams[camIndex].deviceId); };
  $('torchBtn').onclick = function () {
    if (!track) return;
    torchOn = !torchOn;
    track.applyConstraints({ advanced: [{ torch: torchOn }] }).then(function () { $('torchBtn').setAttribute('aria-pressed', String(torchOn)); }, function (e) { torchOn = false; err('torch', e); });
  };
  $('zoom').oninput = function () { if (track) track.applyConstraints({ advanced: [{ zoom: +$('zoom').value }] }).catch(function (e) { err('zoom', e); }); };
  $('readBtn').onclick = attempt;
  $('stage').onclick = attempt;
  $('rackBtn').onclick = rack;
  $('loopBtn').onclick = function () {
    looping = !looping;
    $('loopBtn').setAttribute('aria-pressed', String(looping));
    if (looping) loop();
  };
  document.addEventListener('keydown', function (e) { if (e.code === 'Space' && e.target === document.body) { e.preventDefault(); attempt(); } });
  $('photoCam').onchange = function () { photo(this.files[0]); this.value = ''; };
  $('photoPick').onchange = function () { photo(this.files[0]); this.value = ''; };
  $('copyBtn').onclick = copy;
  refresh();
})();
