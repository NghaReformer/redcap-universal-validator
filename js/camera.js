/* js/camera.js - the camera dialog of the Universal REDCap Validation Toolkit.
 *
 * Loaded on the first press of a scan button (js/engine.js QRID_scanOpen),
 * before js/scanner.js, which reads codes with it; document capture will
 * share it (plan reports/camera-scan-plan-2026-12-04.md, sections 2 and 9.4).
 * It owns the dialog, the camera stream, zoom (the camera's own where it has
 * one, else a centre crop), the light, switching cameras, the photo picker,
 * and stopping the camera whenever the dialog closes or the page is hidden.
 * Frames stay in the browser: nothing here sends, stores or logs a picture.
 *
 * Public: window.INSPIREUniversalValidator.camera = { open, messages, zoom, light, touch }.
 */
(function () {
  'use strict';
  var NS = typeof window !== 'undefined' ? window.INSPIREUniversalValidator : null;
  if (!NS || NS.camera) return;

  /* A sentence of the dialog in the page's language: the project's wording
     for the language on screen (setting camera-scan-text, read by js/engine.js
     scanText), else the English given here. {name} takes vars.name. Every
     key and its English are listed in php/scanner_text.json. */
  function T(key, def, vars) {
    if (typeof NS.scanText === 'function') return NS.scanText(key, def, vars);
    return String(def).replace(/\{([A-Za-z0-9_]+)\}/g, function (m, k) {
      return vars && Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : m;
    });
  }
  /* What the dialog says when the camera does not open (plan, section 2). */
  var MESSAGES = {
    refused: 'Camera access was refused. Allow the camera for this site with the icon to the left of the address, then press Try again. Or use a photo.',
    /* the steps differ by system (review U-18) */
    refusedIos: 'Camera access was refused. In Safari, open the page menu beside the address, choose Website Settings and set Camera to Allow; in another browser, allow the camera for it in the Settings app. Then press Try again, or use a photo.',
    refusedAndroid: 'Camera access was refused. Tap the icon to the left of the address, open Permissions and allow the camera. Then press Try again, or use a photo.',
    none: 'No camera was found on this device. Use a photo, or type the code.',
    busy: 'The camera is in use by another app. Close that app, then press Try again.',
    noApi: 'This browser cannot use the camera here. Open the page in Safari or Chrome, or use a photo.',
    other: 'The camera did not open. Use a photo, or type the code.',
    /* the server's Permissions-Policy, or a site that shows the survey in a frame, forbids the camera */
    policy: 'This server does not let pages use the camera. Use a photo, or type the code.',
    frame: 'This page is inside another site that does not let it use the camera. Use a photo, or open the survey in its own tab.'
  };
  /* 'Ios', 'Android' or '': the system whose camera settings a refusal names */
  function system() {
    var nav = typeof navigator !== 'undefined' ? navigator : {}, ua = String(nav.userAgent || '');
    if (/iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && nav.maxTouchPoints > 1)) return 'Ios';
    return /Android/.test(ua) ? 'Android' : '';
  }
  function message(why) {
    var k = why === 'refused' && MESSAGES['refused' + system()] ? 'refused' + system() : why;
    return T('camera.' + k, MESSAGES[k]);
  }
  /* What the person can change before Try again: a refusal, an app holding
     the camera, a camera that did not open for some other reason. */
  var RETRY = { refused: 1, busy: 1, other: 1 };
  /* A choice kept on this device (js/engine.js scanPref), or null. */
  function pref(key, value) {
    return typeof NS.scanPref === 'function' ? NS.scanPref(key, value) : null;
  }
  var REASON_OF_ERROR = {
    NotAllowedError: 'refused', SecurityError: 'refused', PermissionDeniedError: 'refused',
    NotFoundError: 'none', DevicesNotFoundError: 'none', OverconstrainedError: 'none',
    NotReadableError: 'busy', TrackStartError: 'busy', AbortError: 'busy'
  };
  var ZOOM_MIN = 1, ZOOM_MAX = 4;
  /* The longest side of a frame handed to the decoder. A 1920x1080 frame of
     a textured scene costs 2 to 4 times as long to decode as 1280x720; the
     centre look still enlarges a small code, up to this size. */
  var FRAME_MAX = 1280;
  /* The aiming frame's inset from each side of the picture, as a share of
     its width and height. The CSS draws it from these numbers, and frame()
     tells the scanner where it lies in the picture it hands over, so in
     single mode only a code the person aims at counts. */
  var AIM_X = 0.18, AIM_Y = 0.22;
  /* How long a hidden page counts as the photo picker (a phone's camera app)
     after "Use a photo instead": the camera pauses then, and the dialog waits
     for the photo, instead of closing. */
  var PICK_MS = 30000;
  /* The zoom chosen last, kept on this device for the next scan (review U-11). */
  var keptZoom = clampZoom(pref('zoom') || 1);
  /* Whether the person turned the light on, kept for the rest of the page
     visit: the next scan in the dark starts with it on. */
  var keptLight = false;
  /* Some phones list the torch only once the picture runs: ask again this
     long after the camera opens. */
  var LIGHT_RECHECK_MS = 700;
  var dialogs = 0;

  var CSS = [
    '.uvcam{padding:0;border:0;border-radius:8px;width:560px;max-width:96vw;max-height:96vh;background:#fff;color:#222;',
    'box-shadow:0 8px 32px rgba(0,0,0,.35);font:14px/1.4 Arial,Helvetica,sans-serif;overflow:auto}',
    '.uvcam::backdrop{background:rgba(0,0,0,.55)}',
    '.uvcam.uvcam-fallback{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:100001}',
    '.uvcam-shade{position:fixed;inset:0;left:0;top:0;right:0;bottom:0;background:rgba(0,0,0,.55);z-index:100000}',
    '.uvcam-box{display:flex;flex-direction:column}',
    '.uvcam-head{display:flex;align-items:flex-start;padding:10px 12px;border-bottom:1px solid #ddd}',
    '.uvcam-titles{flex:1;min-width:0}',
    '.uvcam-title{font-size:16px;font-weight:bold;margin:0;overflow-wrap:anywhere}',
    '.uvcam-note{margin:2px 0 0;font-size:13px;color:#555;overflow-wrap:anywhere}',
    '.uvcam-x{border:0;background:none;font-size:24px;line-height:1;cursor:pointer;padding:6px 10px;min-width:32px;min-height:32px;color:#333}',
    '.uvcam-stage{position:relative;overflow:hidden;background:#000;height:340px;touch-action:none;user-select:none;-webkit-user-select:none}',
    '.uvcam-stage video{width:100%;height:100%;object-fit:cover;transform-origin:50% 50%;display:block}',
    '.uvcam-aim{position:absolute;left:' + (AIM_X * 100) + '%;right:' + (AIM_X * 100) + '%;top:' + (AIM_Y * 100) + '%;bottom:' + (AIM_Y * 100) + '%;',
    'border:2px solid rgba(255,255,255,.9);border-radius:6px;',
    'box-shadow:0 0 0 9999px rgba(0,0,0,.25);pointer-events:none;transition:border-color .15s}',
    '.uvcam-aim.uvcam-hit{border-color:#4caf50;border-width:4px}',
    '@media (prefers-reduced-motion:reduce){.uvcam-aim{transition:none}}',
    /* a code to tap in a still picture (several IDs in the aiming frame), and the code just read */
    '.uvcam-pick,.uvcam-mark{position:absolute;transform:translate(-50%,-50%);box-sizing:border-box;border-radius:6px}',
    '.uvcam-pick{border:3px solid #ffeb3b;background:rgba(0,0,0,.2);padding:0;cursor:pointer;text-align:left;vertical-align:top}',
    '.uvcam-pick span{position:absolute;left:0;top:0;background:#ffeb3b;color:#000;font:bold 15px/1 Arial,Helvetica,sans-serif;padding:3px 7px;border-radius:0 0 4px 0}',
    '.uvcam-pick:focus-visible{outline:3px solid #fff;outline-offset:2px}',
    '.uvcam-mark{border:4px solid #4caf50;box-shadow:0 0 0 2px rgba(0,0,0,.45);pointer-events:none}',
    '.uvcam-tally{position:absolute;right:8px;top:8px;background:rgba(0,0,0,.65);color:#fff;font:bold 18px/1.2 Arial,Helvetica,sans-serif;padding:4px 10px;border-radius:14px;pointer-events:none}',
    '.uvcam-off .uvcam-stage,.uvcam-paused .uvcam-stage,.uvcam-paused .uvcam-zoom,.uvcam-frozen .uvcam-zoom{display:none}',
    '.uvcam-panel{padding:0 12px 8px}',
    '.uvcam-count{margin:0 0 4px;font-weight:bold}',
    '.uvcam-list{margin:0 0 8px;padding-left:22px;max-height:132px;overflow:auto;font-family:monospace;overflow-wrap:anywhere}',
    '.uvcam-list .uvcam-bad{color:#a94442}',
    '.uvcam-choices{margin:0 0 8px;padding-left:26px}',
    '.uvcam-choices li{margin:0 0 6px}',
    '.uvcam-choice{width:100%;text-align:left;white-space:normal;overflow-wrap:anywhere;font-family:monospace;font-size:15px}',
    '.uvcam-type{padding:0}',
    '.uvcam-type input{flex:1;min-width:140px;font-size:16px;padding:4px 6px}',
    '.uvcam-status{margin:0;padding:8px 12px;min-height:1.4em}',
    '.uvcam-status.uvcam-error{color:#a94442;font-weight:bold}',
    '.uvcam-row{display:flex;flex-wrap:wrap;align-items:center;padding:0 12px 10px}',
    '.uvcam-row>*{margin:0 6px 6px 0}',
    /* WCAG 2.2 target size: 24 px at least, 44 px for a finger (review P3W-17) */
    '.uvcam-row input[type=range]{flex:1;min-width:120px;min-height:24px}',
    '.uvcam-btn{font-size:14px;padding:6px 10px;min-height:36px;cursor:pointer}',
    '.uvcam-btn[aria-pressed=true]{font-weight:bold}',
    /* Close, Done and Undo last stay on screen however long the rest grows
       (review U-1: below the screen on a 375 x 812 phone) */
    '.uvcam-actions{position:sticky;bottom:0;z-index:3;background:#fff;border-top:1px solid #e5e5e5;padding:8px 12px 4px}',
    /* a phone held upright: the picture takes the room the controls leave */
    '@media (max-width:600px){.uvcam{width:100vw;max-width:100vw;height:100%;max-height:100%;border-radius:0;margin:0;overflow:hidden}',
    '.uvcam-box{height:100%}.uvcam-stage{flex:1 1 0;height:auto;min-height:160px}',
    '.uvcam-side{flex:0 1 auto;max-height:60%;overflow:auto}.uvcam-list{max-height:22vh}',
    '.uvcam-off .uvcam-side,.uvcam-paused .uvcam-side{flex:1 1 auto;max-height:none}}',
    /* a phone on its side: the picture on the left, the rest beside it */
    '@media (max-height:500px) and (min-width:500px){.uvcam{width:100vw;max-width:100vw;height:100%;max-height:100%;border-radius:0;margin:0;overflow:hidden}',
    '.uvcam-box{display:grid;height:100%;grid-template-columns:minmax(0,3fr) minmax(240px,2fr);grid-template-rows:auto minmax(0,1fr)}',
    '.uvcam-stage{grid-column:1;grid-row:1 / span 2;height:auto;min-height:0}',
    '.uvcam-head{grid-column:2;grid-row:1}',
    '.uvcam-side{grid-column:2;grid-row:2;max-height:none;overflow:auto;min-height:0}.uvcam-list{max-height:none}',
    '.uvcam-off .uvcam-box,.uvcam-paused .uvcam-box{grid-template-columns:minmax(0,1fr)}',
    '.uvcam-off .uvcam-head,.uvcam-off .uvcam-side,.uvcam-paused .uvcam-head,.uvcam-paused .uvcam-side{grid-column:1}}',
    /* a finger, perhaps in a glove, needs a bigger target than a mouse */
    '@media (pointer:coarse){.uvcam-btn,.uvcam-x{min-height:44px;min-width:44px}.uvcam-row input[type=range]{min-height:44px}}'
  ].join('');

  function css() {
    if (document.getElementById('uvcam-style')) return;
    var s = document.createElement('style');
    s.id = 'uvcam-style';
    s.textContent = CSS;
    (document.head || document.body).appendChild(s);
  }
  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }
  function button(text, cls) {
    var b = el('button', 'btn btn-defaultrc btn-sm uvcam-btn' + (cls ? ' ' + cls : ''), text);
    b.type = 'button';
    return b;
  }
  function clampZoom(z) {
    z = Number(z);
    if (!isFinite(z)) z = 1;
    return Math.max(ZOOM_MIN, Math.min(ZOOM_MAX, z));
  }
  /* A phone or tablet: the finger is the main pointer. A laptop with a touch
     screen also has touch points, but its main pointer is the mouse, and its
     webcam faces the person, so ask about the main pointer first. */
  function touchDevice() {
    if (typeof window.matchMedia === 'function') {
      try { return window.matchMedia('(pointer: coarse)').matches; } catch (e) { /* no media queries: count touch points */ }
    }
    return (typeof navigator !== 'undefined' && navigator.maxTouchPoints > 0) || ('ontouchstart' in window);
  }
  function stopStream(stream) {
    if (!stream || typeof stream.getTracks !== 'function') return;
    stream.getTracks().forEach(function (t) { try { t.stop(); } catch (e) { /* already stopped */ } });
  }
  function reasonOf(err) {
    /* js/engine.js asks the page's permissions policy before it asks for the camera */
    if (err && err.name === 'PolicyError') return err.inFrame ? 'frame' : 'policy';
    return (err && REASON_OF_ERROR[err.name]) || 'other';
  }
  /* The controls of the stand-in dialog that Tab may reach, in order. */
  function focusables(root) {
    var out = [];
    (function walk(x) {
      var kids = x.children || [];
      for (var i = 0; i < kids.length; i++) {
        var k = kids[i], tag = String(k.tagName || '').toUpperCase();
        if (k.hidden || (k.style && k.style.display === 'none')) continue;
        /* a code to tap on the picture is also a button in the list under it: Tab reaches that one */
        if ((tag === 'BUTTON' || tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') && !k.disabled
            && !(k.getAttribute && k.getAttribute('tabindex') === '-1')
            && !(tag === 'INPUT' && String(k.type).toLowerCase() === 'file')) out.push(k);
        walk(k);
      }
    })(root);
    return out;
  }

  /**
   * Open the dialog and the camera.
   * opts: title, note (a second line, or ''), video (getUserMedia video
   * constraints), stream (the promise of a stream asked inside the click, or
   * null when the browser has no camera interface), photo (offer a photo),
   * closeLabel (the close button's word, 'Close' when unset), panel (an
   * element of the caller's, shown under the status line), actions (buttons
   * of the caller's, put before the close button), privacy (a line under
   * the title, or ''), onPhoto(file), onStart(info), onClose(reason), focus
   * (an element of the caller's that takes focus first, instead of Close).
   * onStart runs again after resume() and after Try again.
   */
  function open(opts) {
    css();
    var n = ++dialogs;
    var closed = false, paused = false, stream = null, track = null, hwZoom = null, mirror = false, cams = [], torchOn = false, torchCap = false;
    /* the picture held still while the person taps a code on it (freeze) */
    var frozen = false;
    /* the codes drawn on the picture: {geo, items, onPick}, and their elements */
    var markSet = null, markEls = [];
    /* sound after a read, the person's choice kept on this device (review U-7) */
    var soundOn = pref('sound') !== 'off';
    var focusCap = false, lastDevice = null, broken = false, wantLight = keptLight;
    /* the camera now running refused its light: no Light button until another camera */
    var torchBroken = false;
    /* the track a request is open on, and whether another was asked meanwhile (apply) */
    var applyingOn = null, applyAgain = false;
    var level = keptZoom;
    var listeners = [];
    var canvas = null, ctx2d = null;
    /* Each camera request has a number; a stream that answers a request
       other than the latest (two presses on Switch camera) is stopped. */
    var req = 0;
    /* The photo picker is open: a hidden page pauses the camera, not the dialog. */
    var picking = false, pickTimer = null, pausedForPick = false;
    /* The stand-in dialog: what it hid from screen readers and Tab, to give back. */
    var hiddenBehind = [];

    var dlg = el('dialog', 'uvcam');
    var modal = typeof dlg.showModal === 'function';
    var shade = null;
    if (!modal) {
      dlg = el('div', 'uvcam uvcam-fallback');
      dlg.setAttribute('role', 'dialog');
      dlg.setAttribute('aria-modal', 'true');
      shade = el('div', 'uvcam-shade');
    }
    dlg.setAttribute('aria-labelledby', 'uvcam-title-' + n);
    dlg.setAttribute('aria-describedby', 'uvcam-status-' + n);
    var box = el('div', 'uvcam-box');
    var head = el('div', 'uvcam-head');
    var titles = el('div', 'uvcam-titles');
    var title = el('h2', 'uvcam-title', opts.title || T('camera.title', 'Scan a code'));
    title.id = 'uvcam-title-' + n;
    titles.appendChild(title);
    if (opts.note) titles.appendChild(el('p', 'uvcam-note', opts.note));
    if (opts.privacy) titles.appendChild(el('p', 'uvcam-note uvcam-privacy', opts.privacy));
    var xBtn = el('button', 'uvcam-x', '×');
    xBtn.type = 'button';
    xBtn.setAttribute('aria-label', T('camera.close', 'Close'));
    head.appendChild(titles);
    head.appendChild(xBtn);

    var stage = el('div', 'uvcam-stage');
    var video = el('video');
    video.setAttribute('playsinline', '');
    video.setAttribute('muted', '');
    video.setAttribute('autoplay', '');
    video.muted = true;
    video.playsInline = true;
    var aim = el('div', 'uvcam-aim');
    /* multiple mode: how many codes the field holds, on the picture itself */
    var tallyEl = el('div', 'uvcam-tally');
    tallyEl.setAttribute('aria-hidden', 'true');
    tallyEl.hidden = true;
    tallyEl.style.display = 'none';
    stage.appendChild(video);
    stage.appendChild(aim);
    stage.appendChild(tallyEl);

    var status = el('p', 'uvcam-status');
    status.id = 'uvcam-status-' + n;
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');

    var zoomRow = el('div', 'uvcam-row uvcam-zoom');
    var zoomLabel = el('label', null, T('camera.zoom', 'Zoom') + ' ');
    var slider = el('input');
    slider.type = 'range';
    slider.min = String(ZOOM_MIN); slider.max = String(ZOOM_MAX); slider.step = '0.1';
    slider.value = String(level);
    slider.setAttribute('aria-label', T('camera.zoom', 'Zoom'));
    zoomLabel.appendChild(slider);
    zoomRow.appendChild(zoomLabel);
    var zoomBtns = [1, 2, 4].map(function (z) {
      var b = button(z + '×');
      b.setAttribute('aria-label', T('camera.zoomTimes', 'Zoom {n} times', { n: z }));
      b.addEventListener('click', function () { setZoom(z); });
      zoomRow.appendChild(b);
      return b;
    });
    var soundBtn = button(T('camera.sound', 'Sound'));
    soundBtn.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
    zoomRow.appendChild(soundBtn);

    var actions = el('div', 'uvcam-row uvcam-actions');
    /* after a refusal or a busy camera, once the person has changed what stopped it */
    var retryBtn = button(T('camera.retry', 'Try again'));
    retryBtn.hidden = true;
    var lightBtn = button(T('camera.light', 'Light'));
    lightBtn.setAttribute('aria-pressed', 'false');
    lightBtn.hidden = true;
    var switchBtn = button(T('camera.switch', 'Switch camera'));
    switchBtn.hidden = true;
    var photoBtn = button(T('camera.photo', 'Use a photo instead'));
    var file = el('input');
    file.type = 'file';
    file.accept = 'image/*';
    if (touchDevice()) file.setAttribute('capture', 'environment');
    file.hidden = true;
    file.style.display = 'none';
    var closeBtn = button(opts.closeLabel || T('camera.close', 'Close'));
    actions.appendChild(retryBtn);
    actions.appendChild(lightBtn);
    actions.appendChild(switchBtn);
    if (opts.photo !== false) { actions.appendChild(photoBtn); actions.appendChild(file); }
    (opts.actions || []).forEach(function (b) { actions.appendChild(b); });
    actions.appendChild(closeBtn);

    /* everything under the picture: beside it on a phone held sideways (review U-1) */
    var side = el('div', 'uvcam-side');
    side.appendChild(status);
    side.appendChild(zoomRow);
    if (opts.panel) side.appendChild(opts.panel);
    side.appendChild(actions);
    box.appendChild(head);
    box.appendChild(stage);
    box.appendChild(side);
    dlg.appendChild(box);
    if (shade) document.body.appendChild(shade);
    document.body.appendChild(dlg);

    function on(target, type, fn, capture) {
      target.addEventListener(type, fn, !!capture);
      listeners.push([target, type, fn, !!capture]);
    }
    /* The status line, a live region: written only when its words or their
       kind change, so a screen reader does not hear the same sentence again
       on every frame. */
    function say(text, error) {
      var cls = 'uvcam-status' + (error ? ' uvcam-error' : '');
      if (status.textContent === text && status.className === cls) return;
      status.textContent = text;
      status.className = cls;
    }
    function showTransform() {
      var t = [];
      if (!hwZoom && level !== 1) t.push('scale(' + level + ')');
      if (mirror) t.push('scaleX(-1)');
      video.style.transform = t.join(' ');
    }
    /* The zoom level and what shows it, without asking the camera. */
    function zoomTo(z) {
      level = clampZoom(z);
      keptZoom = level;
      slider.value = String(level);
      zoomBtns.forEach(function (b, i) { b.setAttribute('aria-pressed', [1, 2, 4][i] === level ? 'true' : 'false'); });
      showTransform();
    }
    function setZoom(z) {
      zoomTo(z);
      if (hwZoom) apply();
    }
    /* The zoom, the light and the focus asked for in one request, each in a
       set of its own. One request: each applyConstraints replaces the
       settings asked for before it, so a zoom asked alone would turn the
       light off. A set each: a set of advanced constraints is met whole or
       skipped whole, without an error, so one set for all three dropped all
       three when one of them could not be met (review P3W-12). */
    function settingsNow() {
      var sets = [];
      if (hwZoom) sets.push({ zoom: Math.max(hwZoom.min, Math.min(hwZoom.max, level)) });
      if (torchCap) sets.push({ torch: wantLight });
      if (focusCap) sets.push({ focusMode: 'continuous' });
      return { advanced: sets };
    }
    /* Ask the camera for settingsNow(). One request at a time: a slider
       dragged or a pinch asks dozens of times a second, which a slow camera
       queues; while one request is open only the latest wish waits for it
       (review P3W-13). A request refused as a whole is asked again without
       one setting at a time: the focus first, then the light, then the
       camera's own zoom (the picture zooms instead). */
    function apply() {
      if (!track || typeof track.applyConstraints !== 'function' || closed) return;
      if (applyingOn === track) { applyAgain = true; return; }
      var asked = settingsNow();
      if (!asked.advanced.length) return;
      applyAgain = false;
      var t = applyingOn = track, light = !!(torchCap && wantLight), p;
      try { p = t.applyConstraints(asked); } catch (e) { p = Promise.reject(e); }
      Promise.resolve(p).then(function () {
        if (t !== track || !torchCap) return;
        torchOn = light;
        lightBtn.setAttribute('aria-pressed', light ? 'true' : 'false');
      }, function () {
        if (t !== track) return;
        if (focusCap) focusCap = false;
        else if (light) {
          torchBroken = true; torchCap = false; torchOn = false;
          hideButton(lightBtn);
          lightBtn.setAttribute('aria-pressed', 'false');
          wantLight = keptLight = false;
        } else if (hwZoom) {
          hwZoom = null;
          showTransform();
        } else return;
        applyAgain = true;
      }).then(function () {
        if (applyingOn === t) applyingOn = null;
        if (applyAgain && t === track) apply();
      });
    }
    function describe() {
      var s = track && typeof track.getSettings === 'function' ? track.getSettings() : {};
      var c = track && typeof track.getCapabilities === 'function' ? track.getCapabilities() : {};
      hwZoom = (c && c.zoom && typeof c.zoom.max === 'number' && c.zoom.max > (c.zoom.min || 1)) ? { min: c.zoom.min || 1, max: c.zoom.max } : null;
      /* a camera that can keep refocusing does so, for a label brought close */
      focusCap = !!(c && c.focusMode && typeof c.focusMode.indexOf === 'function' && c.focusMode.indexOf('continuous') >= 0);
      /* A webcam faces the person: its picture is mirrored, as in a call. */
      mirror = s.facingMode === 'user' || (!s.facingMode && !touchDevice());
      torchOn = false; torchBroken = false;
      applyAgain = false;                       /* a wish for the camera before is asked of this one below */
      lightBtn.setAttribute('aria-pressed', 'false');
      lightShow();
      zoomTo(level);
      /* one request for the zoom, the light the person wants and the focus */
      apply();
      return { settings: s, zoom: hwZoom ? 'camera' : 'digital', mirror: mirror };
    }
    /* The Light button for the camera now running: shown when it lists a
       torch that has not refused. */
    function lightShow() {
      var c = track && typeof track.getCapabilities === 'function' ? track.getCapabilities() : {};
      var has = !!(c && c.torch) && !torchBroken && !paused && !closed;
      torchCap = has;
      lightBtn.hidden = !has;
      return has;
    }
    /* Asked again a moment after the camera opens (some phones list the
       torch only once the picture runs): the torch put back on when the
       person wants it (a new camera after Switch camera, or after the
       camera was paused). */
    function lightCheck() {
      if (lightShow() && wantLight && !torchOn) apply();
    }
    function attach(s) {
      if (closed || paused) { stopStream(s); return null; }   /* closed or paused while the camera opened */
      if (stream && stream !== s) stopStream(stream);           /* never two cameras at once */
      stream = s;
      track = s.getVideoTracks ? s.getVideoTracks()[0] : null;
      var set = track && typeof track.getSettings === 'function' ? track.getSettings() : null;
      if (set && set.deviceId) lastDevice = set.deviceId;
      video.srcObject = s;
      var played = video.play ? video.play() : null;
      if (played && typeof played.then === 'function') played.then(null, function () { /* autoplay muted: a refusal still shows frames once allowed */ });
      var info = describe();
      var t = track;
      setTimeout(function () { if (t === track) lightCheck(); }, LIGHT_RECHECK_MS);
      var md = navigator.mediaDevices;
      if (md && typeof md.enumerateDevices === 'function') {
        md.enumerateDevices().then(function (list) {
          cams = list.filter(function (d) { return d.kind === 'videoinput'; });
          switchBtn.hidden = closed || cams.length < 2;
        }, function () { switchBtn.hidden = true; });
      }
      return info;
    }
    function failed(err) {
      if (closed) return;
      var why = err === 'noApi' ? 'noApi' : reasonOf(err);
      broken = true;
      var lost = controlsLose();
      if (!/\buvcam-off\b/.test(dlg.className)) dlg.className += ' uvcam-off';
      zoomRow.hidden = true; zoomRow.style.display = 'none';
      lightBtn.hidden = true; switchBtn.hidden = true;
      if (lost) focusClose();
      retryBtn.hidden = !RETRY[why];
      say(message(why), true);
      if (opts.onStart) opts.onStart({ ok: false, reason: why, error: err && err.name });
    }
    /* A button hidden under the person's focus drops it out of the dialog:
       focus goes to Close instead (review P3W-15). */
    function hideButton(b) {
      var had = !b.hidden && document.activeElement === b;
      b.hidden = true;
      if (had) focusClose();
    }
    function focusClose() { try { closeBtn.focus(); } catch (e) { /* focus is best effort */ } }
    /* Whether focus is on a control that a pause, a hold or a failure hides:
       the zoom row (the Sound button among them), Light, Switch camera. The
       caller hands focus to Close after hiding them (review L5). */
    function controlsLose() {
      var a = document.activeElement;
      if (!a) return false;
      if (a === lightBtn || a === switchBtn) return true;
      for (var x = a; x; x = x.parentNode) if (x === zoomRow) return true;
      return false;
    }
    /* Try again: ask for the camera again, in this press, once the person
       allowed it or closed the app that held it (review U-18). */
    function retry() {
      var md = navigator.mediaDevices;
      if (closed || !broken || !md || typeof md.getUserMedia !== 'function') return;
      broken = false;
      hideButton(retryBtn);
      dlg.className = dlg.className.replace(/\s*\buvcam-off\b/g, '');
      zoomRow.hidden = false; zoomRow.style.display = '';
      var p;
      try {
        p = md.getUserMedia({ audio: false, video: lastDevice ? deviceVideo(lastDevice) : opts.video });
      } catch (e) { p = Promise.reject(e); }
      start(p);
    }
    function start(p) {
      var mine = ++req;
      say(T('camera.starting', 'Starting the camera…'));
      switchBtn.disabled = true;     /* one camera request at a time */
      p.then(function (s) {
        if (mine !== req) { stopStream(s); return; }
        switchBtn.disabled = false;
        var info = attach(s);
        if (info && opts.onStart) opts.onStart({ ok: true, zoom: info.zoom, mirror: info.mirror });
      }, function (err) {
        if (mine !== req) return;
        switchBtn.disabled = false;
        failed(err);
      });
    }
    /* The constraints for one named camera: the caller's, without the direction. */
    function deviceVideo(id) {
      var v = {};
      for (var k in opts.video) if (Object.prototype.hasOwnProperty.call(opts.video, k) && k !== 'facingMode') v[k] = opts.video[k];
      v.deviceId = { exact: id };
      return v;
    }
    function switchCamera() {
      /* a held picture keeps its camera: its codes are drawn on it */
      if (paused || frozen || cams.length < 2 || !navigator.mediaDevices) return;
      var cur = track && track.getSettings ? track.getSettings().deviceId : null;
      var at = -1;
      cams.forEach(function (d, i) { if (d.deviceId === cur) at = i; });
      var next = cams[(at + 1) % cams.length];
      stopStream(stream);
      stream = null; track = null;
      start(navigator.mediaDevices.getUserMedia({ audio: false, video: deviceVideo(next.deviceId) }));
    }
    /* The camera off with the dialog still open (its light goes off too);
       resume() opens the same camera again. */
    function pause() {
      if (closed || paused || broken) return;   /* a camera that did not open stays as it is */
      var lost = controlsLose();
      thaw();
      paused = true;
      stopStream(stream);
      stream = null; track = null;
      try { video.srcObject = null; } catch (e) { /* nothing to release */ }
      dlg.className += ' uvcam-paused';
      lightBtn.hidden = true; switchBtn.hidden = true;
      if (lost) focusClose();
    }
    function resume() {
      if (closed || !paused) return;
      paused = false;
      dlg.className = dlg.className.replace(/\s*\buvcam-paused\b/g, '');
      var md = navigator.mediaDevices;
      if (!md || typeof md.getUserMedia !== 'function') { failed('noApi'); return; }
      var p;
      try {
        p = md.getUserMedia({ audio: false, video: lastDevice ? deviceVideo(lastDevice) : opts.video });
      } catch (e) { p = Promise.reject(e); }
      start(p);
    }
    /* the person's last wish, not the torch's state: a second press while
       the first is still on its way turns it back off */
    function toggleLight() {
      wantLight = keptLight = !wantLight;
      apply();
    }
    function close(reason) {
      if (closed) return;
      closed = true;
      /* the zoom for the next scan on this device; 1 needs no keeping */
      pref('zoom', level > ZOOM_MIN ? String(level) : null);
      stopStream(stream);
      stream = null; track = null;
      if (pickTimer) { clearTimeout(pickTimer); pickTimer = null; }
      if (sizeWatch) { try { sizeWatch.disconnect(); } catch (e) { /* gone */ } sizeWatch = null; }
      try { video.srcObject = null; } catch (e) { /* nothing to release */ }
      listeners.forEach(function (l) { l[0].removeEventListener(l[1], l[2], l[3]); });
      listeners = [];
      hiddenBehind.forEach(function (h) {
        if (h.aria === null) h.el.removeAttribute('aria-hidden'); else h.el.setAttribute('aria-hidden', h.aria);
        h.el.inert = h.inert;
      });
      hiddenBehind = [];
      try { if (modal && dlg.open) dlg.close(); } catch (e) { /* already closed */ }
      if (dlg.parentNode) dlg.parentNode.removeChild(dlg);
      if (shade && shade.parentNode) shade.parentNode.removeChild(shade);
      if (opts.onClose) opts.onClose(reason || 'closed');
    }
    /* The picture the decoder reads: unmirrored; under digital zoom the
       centre 1/zoom of the frame, drawn back at frame size, at most
       FRAME_MAX on the long side. extra zooms the crop further (the
       scanner's second look at a small code). The picture carries aim and
       view, {x0, y0, x1, y1} in its pixels: where the aiming frame lies in
       it, and the part of it the picture box shows (object-fit: cover cuts
       the rest off the screen). */
    function frame(extra) {
      var w = video.videoWidth, h = video.videoHeight;
      if (closed || !stream || !w || !h) return null;
      var ex = extra || 1;
      var z = (hwZoom ? 1 : level) * ex;
      z = Math.max(1, Math.min(8, z));
      var cw = Math.max(1, Math.round(w / z)), ch = Math.max(1, Math.round(h / z));
      var scale = Math.min(Math.max(w, h), FRAME_MAX) / Math.max(cw, ch);
      var ow = Math.max(1, Math.round(cw * scale)), oh = Math.max(1, Math.round(ch * scale));
      if (!canvas) { canvas = document.createElement('canvas'); ctx2d = canvas.getContext('2d', { willReadFrequently: true }); }
      if (!ctx2d) return null;
      canvas.width = ow; canvas.height = oh;
      ctx2d.drawImage(video, Math.round((w - cw) / 2), Math.round((h - ch) / 2), cw, ch, 0, 0, ow, oh);
      var img = ctx2d.getImageData(0, 0, ow, oh);
      /* The picture box shows the frame with object-fit: cover, at s screen
         pixels a frame pixel, then the digital zoom; the crop above takes the
         same zoom, so it drops out. Mirroring does not move the aiming frame,
         which sits in the middle. A box of unknown size counts as showing the
         whole frame. */
      var sw = stage.clientWidth || 0, sh = stage.clientHeight || 0;
      var s = sw > 0 && sh > 0 ? Math.max(sw / w, sh / h) : 0;
      /* half the width and height of a box inset by (ix, iy) of the screen's picture box, in this picture's pixels */
      function region(ix, iy) {
        var hx = s ? (0.5 - ix) * sw / s * ex * ow / w : (0.5 - ix) * ex * ow;
        var hy = s ? (0.5 - iy) * sh / s * ex * oh / h : (0.5 - iy) * ex * oh;
        return { x0: Math.max(0, ow / 2 - hx), y0: Math.max(0, oh / 2 - hy), x1: Math.min(ow, ow / 2 + hx), y1: Math.min(oh, oh / 2 + hy) };
      }
      img.aim = region(AIM_X, AIM_Y);
      img.view = region(0, 0);
      /* what place() needs to find a point of this picture on the screen */
      img.geo = { w: w, h: h, ow: ow, oh: oh, z: z, l: hwZoom ? 1 : level, mirror: mirror, ex: ex };
      return img;
    }
    function flash() {
      aim.className = 'uvcam-aim uvcam-hit';
      setTimeout(function () { aim.className = 'uvcam-aim'; }, 400);
    }
    /* A point (x, y) of a picture frame() handed over, in the picture box's
       CSS pixels, from its geo: back through the crop to the camera's frame,
       then as the box shows it (object-fit: cover, the digital zoom about
       the middle, the mirror). k: box pixels a picture pixel. Null when the
       box has no size. */
    function place(geo, x, y) {
      var sw = stage.clientWidth || 0, sh = stage.clientHeight || 0;
      if (!geo || !sw || !sh || typeof x !== 'number' || typeof y !== 'number') return null;
      var s = Math.max(sw / geo.w, sh / geo.h);
      var kx = geo.w / (geo.z * geo.ow) * s * geo.l, ky = geo.h / (geo.z * geo.oh) * s * geo.l;
      var px = sw / 2 + (x - geo.ow / 2) * kx, py = sh / 2 + (y - geo.oh / 2) * ky;
      if (geo.mirror) px = sw - px;
      /* a target stays wholly on the box */
      return { x: Math.max(22, Math.min(sw - 22, px)), y: Math.max(22, Math.min(sh - 22, py)), kx: kx, ky: ky };
    }
    function drawMarks() {
      markEls.forEach(function (m) { if (m.parentNode) m.parentNode.removeChild(m); });
      markEls = [];
      if (!markSet) return;
      markSet.items.forEach(function (it, i) {
        var p = place(markSet.geo, it.x, it.y);
        if (!p) return;
        var pick = typeof markSet.onPick === 'function', m;
        if (pick) {
          m = el('button', 'uvcam-pick');
          m.type = 'button';
          m.appendChild(el('span', null, String(i + 1)));
          /* the list under the picture is the way for a keyboard and a screen reader */
          m.setAttribute('tabindex', '-1');
          m.setAttribute('aria-hidden', 'true');
          m.addEventListener('click', function () { if (markSet && markSet.onPick) markSet.onPick(i); });
        } else {
          m = el('div', 'uvcam-mark');
          m.setAttribute('aria-hidden', 'true');
        }
        m.style.left = Math.round(p.x) + 'px';
        m.style.top = Math.round(p.y) + 'px';
        m.style.width = Math.round(Math.max(44, (it.w || 0) * p.kx + 12)) + 'px';
        m.style.height = Math.round(Math.max(44, (it.h || 0) * p.ky + 12)) + 'px';
        stage.appendChild(m);
        markEls.push(m);
      });
    }
    /* Codes drawn on the picture, numbered from 1: items [{x, y, w, h}] in
       the pixels of the picture whose geo is given. With onPick(i) each is a
       target to tap; without, a green box around the code just read. */
    function marks(geo, items, onPick) {
      markSet = geo && items && items.length ? { geo: geo, items: items, onPick: onPick || null } : null;
      drawMarks();
    }
    function clearMarks() {
      markSet = null;
      drawMarks();
    }
    /* The picture held still, the camera still on: the codes drawn on it stay
       over their labels while the person chooses (review U-4). False when
       there is no picture to hold. */
    function freeze() {
      if (closed || paused || broken || !stream) return false;
      if (frozen) return true;
      var lost = controlsLose();
      frozen = true;
      try { if (typeof video.pause === 'function') video.pause(); } catch (e) { /* the picture runs on */ }
      dlg.className += ' uvcam-frozen';
      /* the zoom hides, and Switch camera too: a held picture keeps its camera */
      switchBtn.hidden = true;
      if (lost) focusClose();
      return true;
    }
    /* the codes off the picture and the hold let go, without playing it (pause() stops it next) */
    function thaw() {
      clearMarks();
      if (!frozen) return false;
      frozen = false;
      dlg.className = dlg.className.replace(/\s*\buvcam-frozen\b/g, '');
      switchBtn.hidden = closed || paused || broken || cams.length < 2;
      return true;
    }
    function unfreeze() {
      if (!thaw() || closed || paused || typeof video.play !== 'function') return;
      try {
        var played = video.play();
        if (played && typeof played.then === 'function') played.then(null, function () { /* shown once allowed */ });
      } catch (e) { /* the next frame shows it */ }
    }
    /* The short count on the picture, '' for none. */
    function tally(text) {
      text = text ? String(text) : '';
      tallyEl.textContent = text;
      tallyEl.hidden = !text;
      tallyEl.style.display = text ? '' : 'none';
    }

    /* two fingers on the picture zoom the camera, not the page */
    var pts = {}, startDist = 0, startLevel = 1;
    function spread() {
      var k = Object.keys(pts);
      return Math.sqrt(Math.pow(pts[k[0]].x - pts[k[1]].x, 2) + Math.pow(pts[k[0]].y - pts[k[1]].y, 2));
    }
    on(stage, 'pointerdown', function (e) {
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      if (Object.keys(pts).length === 2) { startDist = spread(); startLevel = level; }
    });
    on(stage, 'pointermove', function (e) {
      if (!pts[e.pointerId] || frozen) return;   /* a held picture keeps its scale: its codes are drawn on it */
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      if (Object.keys(pts).length === 2 && startDist > 0) setZoom(startLevel * spread() / startDist);
    });
    ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (t) {
      on(stage, t, function (e) { delete pts[e.pointerId]; startDist = 0; });
    });
    on(slider, 'input', function () { setZoom(slider.value); });
    on(soundBtn, 'click', function () {
      soundOn = !soundOn;
      soundBtn.setAttribute('aria-pressed', soundOn ? 'true' : 'false');
      pref('sound', soundOn ? null : 'off');
    });
    on(retryBtn, 'click', retry);
    /* a phone turned: the codes drawn on the picture move with it */
    on(window, 'resize', function () { if (markSet) drawMarks(); });
    /* the picture box changes size as the controls under it come and go (the
       list of IDs to choose from): the codes drawn on it follow */
    var sizeWatch = null;
    if (typeof window.ResizeObserver === 'function') {
      try {
        sizeWatch = new window.ResizeObserver(function () { if (markSet && !closed) drawMarks(); });
        sizeWatch.observe(stage);
      } catch (e) { sizeWatch = null; }
    }
    on(lightBtn, 'click', toggleLight);
    on(video, 'loadedmetadata', function () { lightCheck(); });
    on(switchBtn, 'click', switchCamera);
    function picked() {
      picking = false;
      if (pickTimer) { clearTimeout(pickTimer); pickTimer = null; }
    }
    on(photoBtn, 'click', function () {
      /* A phone hands the picker to its camera app, and the page is hidden
         until the photo comes back: the dialog has to be there to take it. */
      picking = true;
      if (pickTimer) clearTimeout(pickTimer);
      pickTimer = setTimeout(function () { pickTimer = null; picking = false; }, PICK_MS);
      file.click();
    });
    on(file, 'change', function () {
      picked();
      var f = file.files && file.files[0];
      file.value = '';
      if (f && opts.onPhoto) opts.onPhoto(f);
    });
    on(file, 'cancel', picked);
    on(closeBtn, 'click', function () { close('closed'); });
    on(xBtn, 'click', function () { close('closed'); });
    /* Escape: the native dialog's cancel; the stand-in listens on the whole
       page, since focus may be outside it */
    if (modal) {
      on(dlg, 'cancel', function (e) {
        if (e.preventDefault) e.preventDefault();
        close('closed');
      });
    } else {
      on(document, 'keydown', function (e) {
        if (e.key === 'Escape' || e.key === 'Esc') {
          if (e.preventDefault) e.preventDefault();
          close('closed');
          return;
        }
        if (e.key !== 'Tab') return;
        /* Tab and Shift+Tab go round the dialog's own controls */
        var list = focusables(dlg);
        if (!list.length) return;
        var at = list.indexOf(document.activeElement), next;
        if (at < 0) next = e.shiftKey ? list[list.length - 1] : list[0];
        else if (e.shiftKey && at === 0) next = list[list.length - 1];
        else if (!e.shiftKey && at === list.length - 1) next = list[0];
        if (next) {
          if (e.preventDefault) e.preventDefault();
          try { next.focus(); } catch (x) { /* focus is best effort */ }
        }
      }, true);
    }
    /* The camera never runs behind a hidden page. While the photo picker is
       open the camera stops and the dialog waits; it starts again when the
       page shows. */
    on(document, 'visibilitychange', function () {
      if (document.visibilityState === 'hidden') {
        if (!picking) { close('hidden'); return; }
        if (!paused && !broken) { pause(); pausedForPick = true; }
      } else if (pausedForPick) {
        pausedForPick = false;
        resume();
      }
    });
    on(window, 'pagehide', function () { close('hidden'); });

    var api = {
      status: say,
      flash: flash,
      frame: frame,
      close: close,
      /* focus on Close (Done), when a control of the caller's that had it goes away */
      focusClose: function () { try { closeBtn.focus(); } catch (e) { /* focus is best effort */ } },
      zoom: function () { return level; },
      pause: pause,
      resume: resume,
      freeze: freeze,
      unfreeze: unfreeze,
      marks: marks,
      clearMarks: clearMarks,
      tally: tally,
      /* the camera that read a code: the next press on this device asks for it first (review U-11) */
      remember: function () {
        if (!lastDevice) return;
        pref('camera', lastDevice);
        /* the way it faces, so a camera that is gone gives way to one on the same side (review M4) */
        var s = track && typeof track.getSettings === 'function' ? track.getSettings() : {};
        pref('facing', s && (s.facingMode === 'user' || s.facingMode === 'environment') ? s.facingMode : null);
      },
      element: dlg,
      get running() { return !closed && !!stream; },
      get paused() { return paused; },
      get frozen() { return frozen; },
      get closed() { return closed; },
      /* whether the person wants a sound after a read */
      get sound() { return soundOn; }
    };
    /* a page hidden while the scripts loaded: no dialog, and the camera asked for in the press stops */
    if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
      if (opts.stream && typeof opts.stream.then === 'function') opts.stream.then(stopStream, function () { /* refused: nothing to stop */ });
      close('hidden');
      return api;
    }
    if (modal) dlg.showModal();
    else {
      /* the stand-in has no top layer: the rest of the page is hidden from
         screen readers and taken out of Tab while it is open */
      var kids = document.body.children || [];
      for (var i = 0; i < kids.length; i++) {
        var k = kids[i];
        if (k === dlg || k === shade) continue;
        hiddenBehind.push({ el: k, aria: k.getAttribute ? k.getAttribute('aria-hidden') : null, inert: !!k.inert });
        k.setAttribute('aria-hidden', 'true');
        k.inert = true;
      }
    }
    /* the caller's first control (the box for a typed code), else Close */
    try { (opts.focus && opts.focus.parentNode ? opts.focus : closeBtn).focus(); } catch (e) { /* focus is best effort */ }
    if (opts.stream && typeof opts.stream.then === 'function') start(opts.stream);
    else failed('noApi');

    return api;
  }
  NS.camera = { open: open, messages: MESSAGES, zoom: function () { return keptZoom; }, light: function () { return keptLight; }, touch: touchDevice };
})();
