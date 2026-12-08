/*
 * scanner_dom_js.cjs - the camera scan button and the code scanner on a fake page.
 *
 * Loads js/engine.js with a page config that names scan fields
 * (php/CodeScanner.php writes "scanFields" and "scanner"), presses the
 * button, and lets the engine load js/camera.js and js/scanner.js as it does
 * on a REDCap form. The camera (getUserMedia, its track's zoom and torch),
 * the dialog, the canvas, the audio context and the decoder are fakes the
 * test drives; js/scanner-worker.js with the real decoder is tested by
 * tests/scan_decoder_js.cjs.
 *
 * Covers (plan reports/camera-scan-plan-2026-12-04.md, phases 2 and 3): where the
 * button goes and when it is left off; typing is untouched; the camera is
 * asked for inside the press; one code replaces the value through the
 * engine's writer (input and change, calculate, doBranching, the field's own
 * check); 1D codes need two reads; refused codes; the camera stops on close,
 * Escape, a hidden page and after a read; focus goes back to the box; what
 * the dialog says when the camera or the decoder cannot start; zoom (the
 * camera's own, else a centre crop), the light, switching cameras, the
 * mirrored webcam; the photo path; the decoder in a worker and in the page;
 * no file is loaded from outside the module. Several codes into a pooled
 * field: a rack of 12 tubes read in random order, a label held in view, a
 * tube read again, Undo last, the box for a typed code, expectedIds, codes
 * the rule reads as two IDs or as a bad ID, no rule to read them, a Notes
 * field, the photo; Enter in a pooled box adds the separator, not a save.
 *
 * Run:  node tests/scanner_dom_js.cjs
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let n = 0, fail = 0;
function check(label, cond, got) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (got !== undefined ? ' (got ' + JSON.stringify(got) + ')' : '')); }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
/* what a camera request asks, its advanced sets read as one (zoom, light and focus each have a set: review P3W-12) */
const asked = (c) => Object.assign({}, ...((c && c.advanced) || []));
async function until(fn, ms) {
  const end = Date.now() + (ms || 3000);
  while (Date.now() < end) { if (fn()) return true; await sleep(10); }
  return !!fn();
}

const ROOT = path.join(__dirname, '..');
/* the module's defaults, as the server sends them (rules inherit them: without them a check-character rule is a configuration error) */
const PAGE_DEFAULTS = require('./page_defaults.json').defaults;
const ASSETS = {
  camera: '/m/js/camera.js?v=1', scanner: '/m/js/scanner.js?v=1', worker: '/m/js/scanner-worker.js?v=1',
  decoder: '/m/js/vendor/zxing-wasm/zxing-reader.js?v=1', wasm: '/m/js/vendor/zxing-wasm/zxing_reader.wasm?v=1',
};
const FILE_OF = { [ASSETS.camera]: 'js/camera.js', [ASSETS.scanner]: 'js/scanner.js', [ASSETS.worker]: 'js/scanner-worker.js' };

// ---- a small fake DOM ------------------------------------------------------------
function makeStyle() {
  const s = { transform: '', display: '' };
  Object.defineProperty(s, 'cssText', {
    get() { return this._css || ''; },
    set(v) {
      this._css = String(v);
      const m = /(?:^|;)\s*display\s*:\s*([^;]+)/.exec(this._css);
      this.display = m ? m[1].trim() : '';
    },
  });
  return s;
}
function boot(opts) {
  opts = opts || {};
  const all = [];
  const env = { scripts: [], gum: [], tracks: [], audio: [], decodes: [], maxAsked: [], draws: [], vibrations: 0, calcs: [], branching: [], workers: [],
    bitmaps: [], bitmapsClosed: 0, langHooks: [], lang: opts.lang || '' };
  function makeEl(tag) {
    const e = {
      tagName: String(tag || 'div').toUpperCase(), id: '', name: '', value: '', type: '', className: '', hidden: false,
      innerHTML: '', textContent: '', checked: false, readOnly: false, disabled: false,
      style: makeStyle(), _attrs: {}, children: [], parentNode: null, _handlers: {},
      setAttribute(k, v) { this._attrs[k] = String(v); if (k === 'id') this.id = String(v); },
      getAttribute(k) { return (k in this._attrs) ? this._attrs[k] : (k === 'id' ? (this.id || null) : null); },
      removeAttribute(k) { delete this._attrs[k]; },
      hasAttribute(k) { return k in this._attrs; },
      addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
      removeEventListener(type, fn) { const h = this._handlers[type] || []; const i = h.indexOf(fn); if (i >= 0) h.splice(i, 1); },
      fire(type, ev) {
        ev = ev || {};
        if (!ev.type) ev.type = type;
        if (!ev.preventDefault) { ev.defaultPrevented = false; ev.preventDefault = function () { this.defaultPrevented = true; }; }
        (this._handlers[type] || []).slice().forEach((fn) => fn.call(this, ev));
        return ev;
      },
      dispatchEvent(ev) { this.fire(ev.type, ev); return true; },
      appendChild(c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); all.push(c); if (this._onAppend) this._onAppend(c); return c; },
      removeChild(c) { const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; },
      insertBefore(node, ref) {
        if (node.parentNode) node.parentNode.removeChild(node);
        node.parentNode = this; all.push(node);
        const i = ref ? this.children.indexOf(ref) : -1;
        if (i >= 0) this.children.splice(i, 0, node); else this.children.push(node);
        return node;
      },
      closest() { return null; },
      querySelectorAll() { return []; },
      focus() { env.focused = this; },
      setSelectionRange(a, b) { this.selectionStart = a; this.selectionEnd = b; },
      click() { this.fire('click'); },
      get nextSibling() { const i = this.parentNode ? this.parentNode.children.indexOf(this) : -1; return i >= 0 ? (this.parentNode.children[i + 1] || null) : null; },
      get firstChild() { return this.children[0] || null; },
    };
    if (e.tagName === 'DIALOG' && !opts.noShowModal) {
      e.open = false;
      e.showModal = function () { this.open = true; env.modalShown = (env.modalShown || 0) + 1; };
      e.close = function () { this.open = false; };
    }
    if (e.tagName === 'VIDEO') {
      let src = null;
      Object.defineProperty(e, 'srcObject', {
        get() { return src; },
        set(v) { src = v; const vs = opts.videoSize || [1280, 720]; e.videoWidth = v ? vs[0] : 0; e.videoHeight = v ? vs[1] : 0; },
      });
      e.videoWidth = 0; e.videoHeight = 0;
      e.play = () => Promise.resolve();
    }
    if (e.tagName === 'CANVAS') {
      e.width = 0; e.height = 0;
      let lastDraw = null;
      e.getContext = () => ({
        drawImage(...a) { lastDraw = a; env.draws.push(a); },
        getImageData(x, y, w, h) { return { width: w, height: h, data: new Uint8ClampedArray(4), draw: lastDraw }; },
      });
    }
    return e;
  }
  const body = makeEl('body'), head = makeEl('head');
  all.push(body, head);
  const inputs = {};
  for (const f of (opts.fields || [{ name: 'sid', tag: 'input', label: 'Specimen ID' }])) {
    const row = makeEl('div');
    const label = makeEl('label'); label.id = 'label-' + f.name; label.textContent = f.label || f.name;
    const input = makeEl(f.tag || 'input');
    input.name = f.name; input.type = f.tag === 'textarea' ? '' : 'text'; input.value = f.value || '';
    if (f.readOnly) input.readOnly = true;
    if (f.disabled) input.disabled = true;
    if (f.maxLength) input.maxLength = f.maxLength;
    if (f.describedBy) input.setAttribute('aria-describedby', f.describedBy);
    if (f.ariaReadonly) input.setAttribute('aria-readonly', 'true');
    row.appendChild(label); row.appendChild(input); body.appendChild(row);
    /* f.note: REDCap's field note under the box, a sibling after it */
    if (f.note) { const nt = makeEl('div'); nt.className = 'note'; nt.textContent = f.note; row.appendChild(nt); }
    if (f.hiddenTwin) { const h = makeEl('input'); h.type = 'hidden'; h.name = f.name; row.insertBefore(h, input); }
    inputs[f.name] = input;
  }
  const doc = {
    body, head, readyState: 'complete', visibilityState: 'visible', _handlers: {},
    get activeElement() { return env.focused || body; },
    /* opts.policyBlocks: the page's permissions policy forbids the camera */
    permissionsPolicy: { allowsFeature: (f) => !(opts.policyBlocks && f === 'camera') },
    createElement(t) { const e = makeEl(t); if (e.tagName === 'SCRIPT') env.scripts.push(e); return e; },
    getElementById(id) { return all.find((e) => e.id === id && (e.parentNode || e === body)) || null; },
    getElementsByName(name) { return all.filter((e) => e.name === name && e.parentNode); },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener(type, fn) { const h = this._handlers[type] || []; const i = h.indexOf(fn); if (i >= 0) h.splice(i, 1); },
    fire(type, ev) { (this._handlers[type] || []).slice().forEach((fn) => fn(ev || { type })); },
  };
  /* a script appended to the page runs when its URL is one of the module's files */
  head._onAppend = body._onAppend = (c) => {
    if (c.tagName !== 'SCRIPT') return;
    setTimeout(() => {
      if ((opts.failScripts || []).some((s) => c.src.indexOf(s) >= 0) || !FILE_OF[c.src]) { if (c.onerror) c.onerror(new Error('404')); return; }
      vm.runInThisContext(fs.readFileSync(path.join(ROOT, FILE_OF[c.src]), 'utf8'), { filename: FILE_OF[c.src] });
      if (c.onload) c.onload();
    }, 1);
  };

  // the camera
  function makeTrack(settings, caps) {
    const t = {
      stopped: false, constraints: [], settings: Object.assign({ deviceId: 'cam-back', facingMode: 'environment' }, settings),
      stop() { this.stopped = true; },
      getSettings() { return this.settings; },
      /* opts.lateCaps: how many first asks get no capabilities (phones that list the torch late) */
      getCapabilities() { this.capAsks = (this.capAsks || 0) + 1; return opts.lateCaps && this.capAsks <= opts.lateCaps ? {} : (caps || {}); },
      applyConstraints(c) { this.constraints.push(c); return opts.refuseConstraints ? Promise.reject(new Error('no')) : Promise.resolve(); },
    };
    env.tracks.push(t);
    return t;
  }
  const later = (ms, v) => new Promise((r) => setTimeout(() => r(v), ms));
  const mediaDevices = opts.noCamera ? undefined : {
    getUserMedia(c) {
      env.gum.push({ constraints: c, inClick: !!env.inClick });
      if (opts.oldGum) return {};                 /* a browser with the callback form only: no promise back */
      if (opts.cameraError) { const e = new Error('x'); e.name = opts.cameraError; return Promise.reject(e); }
      const dev = c.video && c.video.deviceId ? c.video.deviceId.exact : null;
      const t = makeTrack(dev === 'cam-front' ? { deviceId: 'cam-front', facingMode: 'user' } : opts.settings, opts.caps);
      const s = { getTracks: () => [t], getVideoTracks: () => [t] };
      /* opts.gumDelay: ms before the camera answers, or a function of the request's number */
      const d = typeof opts.gumDelay === 'function' ? opts.gumDelay(env.gum.length) : opts.gumDelay;
      return d ? later(d, s) : Promise.resolve(s);
    },
    enumerateDevices() {
      const list = (opts.devices || [{ kind: 'videoinput', deviceId: 'cam-back' }]).concat([{ kind: 'audioinput', deviceId: 'mic' }]);
      return opts.slowDevices ? later(opts.slowDevices, list) : Promise.resolve(list);
    },
  };
  const nav = { mediaDevices, maxTouchPoints: opts.touch ? 5 : 0, vibrate() { env.vibrations++; return true; } };
  if (opts.untouched) nav.userActivation = { hasBeenActive: false, isActive: false };   /* a page no one has tapped */
  Object.defineProperty(global, 'navigator', { value: nav, configurable: true, writable: true });

  class FakeAudio {
    constructor() { this.closed = false; this.state = opts.audioSuspended ? 'suspended' : 'running'; this.currentTime = 0; this.destination = {}; this.inClick = !!env.inClick; env.audio.push(this); }
    resume() { this.resumed = true; this.state = 'running'; return Promise.resolve(); }
    /* env.tones: the pitch of every tone started, in order */
    createOscillator() { return { frequency: {}, connect() {}, start() { env.beeped = true; (env.tones = env.tones || []).push(this.frequency.value); }, stop() {} }; }
    createGain() { return { gain: {}, connect() {} }; }
    close() { this.closed = true; return Promise.resolve(); }
  }
  const win = {
    isSecureContext: opts.insecure ? false : true,
    _handlers: {},
    addEventListener(type, fn) { (this._handlers[type] = this._handlers[type] || []).push(fn); },
    removeEventListener(type, fn) { const h = this._handlers[type] || []; const i = h.indexOf(fn); if (i >= 0) h.splice(i, 1); },
    fire(type, ev) { (this._handlers[type] || []).slice().forEach((fn) => fn(ev || { type })); },
    AudioContext: opts.noAudio ? undefined : FakeAudio,
    calculate(f) { env.calcs.push(f); },
    doBranching(f) { env.branching.push(f); },
    createImageBitmap(file, o) {
      env.bitmaps.push({ file, o: o || null });
      if (file && file.bad) return Promise.reject(new Error('unreadable'));
      const size = opts.photoSize || [4000, 3000];
      const w = o && o.resizeWidth ? o.resizeWidth : size[0], h = o && o.resizeWidth ? Math.round(size[1] * o.resizeWidth / size[0]) : size[1];
      return Promise.resolve({ width: w, height: h, close() { env.bitmapsClosed++; } });
    },
    INSPIRE_VALIDATOR_CONFIG: Object.assign({
      singleFields: [], pooledFields: [], rules: opts.rules || [],
      scanFields: opts.scanFields || { sid: { mode: 'single' } },
      scanner: opts.scanner === undefined ? ASSETS : opts.scanner,
    }, PAGE_DEFAULTS, opts.config || {}),
  };
  win.top = opts.inFrame ? {} : win;
  /* Multi-Language Management, when opts.lang is given */
  if (opts.lang !== undefined) {
    win.REDCap = { MultiLanguage: { getCurrentLanguage: () => env.lang, onLangChanged: (fn) => { env.langHooks.push(fn); } } };
  }
  if (opts.worker) win.Worker = opts.worker(env);
  /* opts.pointer: the main pointer, 'coarse' (a finger) or 'fine' (a mouse); unset, no media queries */
  if (opts.pointer) win.matchMedia = (q) => ({ matches: q === '(pointer: coarse)' && opts.pointer === 'coarse' });
  global.document = doc; global.window = win;
  /* the scripts the engine loads read these from the page's global scope: a
     picture whose header gives opts.photoSize (default 4000x3000), or fails
     to load when opts.photoSize is null */
  global.Image = function () {
    const im = this;
    im.naturalWidth = 0; im.naturalHeight = 0;
    Object.defineProperty(im, 'src', {
      get() { return im._src; },
      set(v) {
        im._src = v;
        setTimeout(() => {
          if (opts.photoSize === null) { if (im.onerror) im.onerror(); return; }
          const s = opts.photoSize || [4000, 3000];
          im.naturalWidth = s[0]; im.naturalHeight = s[1];
          if (im.onload) im.onload();
        }, 1);
      },
    });
  };
  global.URL.createObjectURL = () => 'blob:x';
  global.URL.revokeObjectURL = () => {};
  const enginePath = path.join(ROOT, 'js', 'engine.js');
  delete require.cache[require.resolve(enginePath)];
  require(enginePath);
  const NS = win.INSPIREUniversalValidator;
  if (opts.timing) NS.scanTiming = opts.timing;
  env.NS = NS; env.win = win; env.doc = doc; env.inputs = inputs; env.all = all;
  /* the decoder in the page: answers with env.scene(img) */
  env.scene = null;
  if (!opts.worker && !opts.realDecoderPath) {
    NS.scanDecoder = {
      init() {
        env.inits = (env.inits || 0) + 1;
        /* opts.decoderFails: the error's name (true for CompileError); opts.decoderFailsOnce: only the first time */
        if (opts.decoderFails && !(opts.decoderFailsOnce && env.inits > 1)) {
          return Promise.reject(Object.assign(new Error('blocked'), { name: opts.decoderFails === true ? 'CompileError' : opts.decoderFails }));
        }
        return opts.slowInit ? later(opts.slowInit) : Promise.resolve();
      },
      decode(img) { env.decodes.push(img); const r = typeof env.scene === 'function' ? env.scene(img) : env.scene; return Promise.resolve((Array.isArray(r) ? r[0] : r) || null); },
      /* env.scene: one code, a list of codes (with x, y, w, h), or null */
      decodeAll(img, max) {
        env.decodes.push(img); env.maxAsked.push(max);
        const r = typeof env.scene === 'function' ? env.scene(img) : env.scene;
        return Promise.resolve((r == null ? [] : Array.isArray(r) ? r : [r]).slice(0, max));
      },
    };
  }
  env.button = (f) => { const i = inputs[f || 'sid']; return i.parentNode ? i.parentNode.children.find((c) => /uv-scan-btn/.test(c.className)) || null : null; };
  env.press = (f) => { env.inClick = true; try { env.button(f).fire('click'); } finally { env.inClick = false; } };
  env.dialog = () => all.find((e) => /(^| )uvcam( |$)/.test(e.className) && e.parentNode) || null;
  env.find = (root, pred) => { const out = []; (function walk(x) { if (pred(x)) out.push(x); x.children.forEach(walk); })(root); return out; };
  env.status = () => { const d = env.dialog(); const s = d && env.find(d, (x) => /uvcam-status/.test(x.className))[0]; return s ? s.textContent : null; };
  env.btn = (text) => { const d = env.dialog(); return d ? env.find(d, (x) => x.tagName === 'BUTTON' && x.textContent === text)[0] || null : null; };
  env.video = () => { const d = env.dialog(); return d ? env.find(d, (x) => x.tagName === 'VIDEO')[0] : null; };
  env.events = [];
  for (const k in inputs) for (const t of ['input', 'change']) inputs[k].addEventListener(t, () => env.events.push(k + ':' + t));
  return env;
}

(async () => {
  // ---- 1) the button -----------------------------------------------------------------
  {
    const env = boot({ fields: [{ name: 'sid', label: 'Specimen ID' }, { name: 'notes_id', tag: 'textarea', label: 'Notes ID' }, { name: 'rack', label: 'Rack' }],
      scanFields: { sid: { mode: 'single' }, notes_id: { mode: 'single' }, rack: { mode: 'multiple', separator: ', ' } } });
    const b = env.button('sid');
    check('a Text field gets a button right after its box', b && env.inputs.sid.nextSibling === b);
    check('...a Notes field after its textarea', env.button('notes_id') && env.inputs.notes_id.nextSibling === env.button('notes_id'));
    check('the button is type="button", out of the Tab order, named for the field',
      b.type === 'button' && b.getAttribute('tabindex') === '-1' && b.getAttribute('aria-label') === 'Scan a code into Specimen ID', b && b._attrs);
    check('the box names its shortcut, Alt+Down Arrow', env.inputs.sid.getAttribute('aria-keyshortcuts') === 'Alt+ArrowDown');
    check('the button shows', b.hidden === false && b.style.display === '');
    check('a pooled field ("multiple") gets a button named for several codes', env.button('rack') && env.inputs.rack.nextSibling === env.button('rack')
      && env.button('rack').getAttribute('aria-label') === 'Scan codes into Rack' && env.button('rack').getAttribute('tabindex') === '-1');
    check('the box itself is unchanged: not read-only, its value as it was', env.inputs.sid.readOnly === false && env.inputs.sid.value === '');
    check('no script loads before a press', env.scripts.length === 0);
  }
  {
    const env = boot({ fields: [{ name: 'sid', hiddenTwin: true }] });
    check('a hidden input of the same name is passed over for the text box', env.button('sid') && env.inputs.sid.nextSibling === env.button('sid'));
  }
  for (const [what, o] of [
    ['a read-only box (@READONLY)', { fields: [{ name: 'sid', readOnly: true }] }],
    ['a disabled box (a locked form)', { fields: [{ name: 'sid', disabled: true }] }],
    ['a form the person may only read (formReadOnly)', { config: { formReadOnly: true } }],
  ]) {
    const env = boot(o);
    const b = env.button('sid');
    check(what + ': the button is hidden', b && b.hidden === true && b.style.display === 'none');
    env.press();
    check(what + ': a press asks for no camera', env.gum.length === 0 && env.scripts.length === 0);
  }
  {
    const env = boot();
    env.inputs.sid.readOnly = true;             /* REDCap's own start-up, or the write-once lock */
    env.inputs.sid.__qridLockSetRO = true;
    env.win.fire('load');
    check('a box made read-only after start (write-once lock) loses its button at load', env.button().hidden === true);
    env.press();
    check('...and a press on it does nothing', env.gum.length === 0);
    env.inputs.sid.readOnly = false;
    env.win.fire('load');
    check('...and the button comes back when the box can be written again', env.button().hidden === false);
  }
  for (const [what, o] of [
    ['no scanner block', { scanner: null }],
    ['a scanner block missing the worker', { scanner: Object.assign({}, ASSETS, { worker: '' }) }],
    ['a page that is not secure (http)', { insecure: true }],
    ['a scanFields list instead of a map', { scanFields: ['sid'] }],
    ['a mode the page does not know', { scanFields: { sid: { mode: 'triple' } } }],
  ]) {
    const env = boot(o);
    check(what + ': no button', env.button('sid') === null);
  }
  {
    const env = boot({ scanFields: { sid: { mode: 'single' }, elsewhere: { mode: 'single' } } });
    check('a scan field not on this page is passed over', env.button('sid') !== null);
  }

  // ---- 2) typing is never touched ------------------------------------------------------
  {
    const env = boot({ fields: [{ name: 'sid', value: 'FC1-05' }] });
    const keys = ['a', 'Enter', 'ArrowDown', 'Backspace', 'v'];
    let prevented = 0;
    for (const k of keys) { const ev = env.inputs.sid.fire('keydown', { key: k, ctrlKey: k === 'v' }); if (ev.defaultPrevented) prevented++; }
    const alt = env.inputs.sid.fire('keydown', { key: 'ArrowDown', altKey: true, shiftKey: true });
    check('keys, Ctrl+V and Alt+Shift+Down pass through untouched', prevented === 0 && !alt.defaultPrevented && env.gum.length === 0);
    check('the value is left exactly as typed', env.inputs.sid.value === 'FC1-05');
    env.inputs.sid.value = 'FC1-0589C pasted';
    env.inputs.sid.fire('input');
    check('a paste is left as it is', env.inputs.sid.value === 'FC1-0589C pasted');
    env.inClick = true;
    const ev = env.inputs.sid.fire('keydown', { key: 'ArrowDown', altKey: true });
    env.inClick = false;
    check('Alt+Down Arrow opens the scanner, and only that key is held back', ev.defaultPrevented && env.gum.length === 1);
    await until(() => env.dialog());
    env.btn('Close').fire('click');
  }

  // ---- 3) the press ----------------------------------------------------------------------------
  {
    const env = boot({ fields: [{ name: 'sid', value: 'FC1-0589X', label: 'Specimen ID' }] });
    env.press();
    check('the camera is asked for inside the press, before any script loads', env.gum.length === 1 && env.gum[0].inClick && env.scripts.length === 1);
    const v = env.gum[0].constraints.video;
    check('it asks for the back camera as ideal, never exact, at an ideal 1920x1080',
      env.gum[0].constraints.audio === false && v.facingMode && v.facingMode.ideal === 'environment' && v.facingMode.exact === undefined
      && v.width.ideal === 1920 && v.height.ideal === 1080, env.gum[0].constraints);
    check('an audio context is made inside the press (for the sound after a read)', env.audio.length === 1 && env.audio[0].inClick);
    check('the button says it is busy', env.button().getAttribute('aria-busy') === 'true');
    check('camera.js loads first', env.scripts[0].src === ASSETS.camera);
    await until(() => env.dialog());
    const d = env.dialog();
    check('then scanner.js, and a dialog opens as a modal', env.scripts.length === 2 && env.scripts[1].src === ASSETS.scanner && d && d.open === true && env.modalShown === 1);
    const title = env.find(d, (x) => x.tagName === 'H2')[0];
    check('the dialog is named "Scan a code into Specimen ID"', title && title.textContent === 'Scan a code into Specimen ID' && d.getAttribute('aria-labelledby') === title.id);
    check('...and says which value it replaces', env.find(d, (x) => /uvcam-note/.test(x.className))[0].textContent === 'Replaces FC1-0589X');
    const st = env.find(d, (x) => /uvcam-status/.test(x.className))[0];
    check('the status line is a polite live region', st.getAttribute('role') === 'status' && st.getAttribute('aria-live') === 'polite');
    check('a second press while it is open does nothing', (env.press(), env.gum.length === 1));
    await until(() => /Point the camera/.test(env.status() || ''));
    check('once the camera and the decoder are ready it says to point the camera', /Point the camera at a code/.test(env.status()), env.status());
    check('focus goes to the dialog', env.focused && env.focused.textContent === 'Close');
    check('every file loaded is one the server named', env.scripts.every((s) => Object.values(ASSETS).indexOf(s.src) >= 0));

    // ---- 4) one code: a 2D code reads at once ----
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('a QR code replaces the value', env.inputs.sid.value === 'FC1-0589C', env.inputs.sid.value);
    check('REDCap hears input and change, as from typing', env.events.join() === 'sid:input,sid:change', env.events);
    check('calculations and branching logic run for the field', env.calcs.indexOf('sid') >= 0 && env.branching.indexOf('sid') >= 0);
    check('the camera stopped and the dialog closed', env.tracks.every((t) => t.stopped) && !env.dialog());
    check('focus is back in the box', env.focused === env.inputs.sid);
    check('the audio context is closed, after a sound and a buzz', env.audio[0].closed && env.beeped === true && env.vibrations === 1);
    check('the button is idle again', env.button().getAttribute('aria-busy') === null);
    const before = env.scripts.length;
    env.press();
    await until(() => env.dialog());
    check('a second scan loads no script again, and asks for the camera again', env.scripts.length === before && env.gum.length === 2);
    env.btn('Close').fire('click');
  }
  {
    // the field's own check judges the scanned value as a typed one
    const env = boot({ rules: [{ type: 'single', fields: ['sid'] }] });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'DataMatrix' };
    await until(() => !env.dialog());
    await sleep(250);
    /* review SR-24: with the page defaults the rule is sound, and the line must say the ID passed (not "Validator configuration error") */
    const text = env.inputs.sid.parentNode.children.map((c) => (c.innerHTML || '').replace(/<[^>]+>/g, '')).join(' | ');
    check('the field\'s check runs on the scanned value: "ID verified"', env.inputs.sid.value === 'FC1-0589C' && /ID verified/.test(text) && !/configuration error/i.test(text), text);
    const note = env.inputs.sid.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('...and the line under the button says what went in, as a status (review SR-12)',
      note && note.textContent === 'Read FC1-0589C.' && note.getAttribute('role') === 'status' && /3c763d/.test(note.style.cssText), note && note.textContent);
  }
  {
    /* review SR-2: a label made in Word or Excel: an en dash, a byte order mark, a no-break space */
    for (const [what, payload] of [['an en dash (U+2013)', 'FC1–0589C'], ['a hyphen (U+2010)', 'FC1‐0589C'], ['a byte order mark', '﻿FC1-0589C'],
      ['a no-break space after it', 'FC1-0589C '], ['a zero-width space', 'FC1-​0589C'], ['a right-to-left override', '‮FC1-0589C']]) {
      const env = boot({ rules: [{ type: 'single', fields: ['sid'] }] });
      env.press();
      await until(() => /Point the camera/.test(env.status() || ''));
      env.scene = { text: payload, format: 'QRCode' };
      await until(() => !env.dialog());
      check(what + ': the stored value is the plain ID the check passed', env.inputs.sid.value === 'FC1-0589C', JSON.stringify(env.inputs.sid.value));
    }
  }

  // ---- 5) a 1D code without a check character of its own needs two reads in a row ----------------------------------
  {
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    let calls = 0;
    env.scene = () => (++calls === 1 ? { text: 'TB-0042', format: 'Code39' } : null);   /* one stray read */
    await until(() => env.decodes.length >= 8);
    check('one read of a Code 39 code is not taken', env.inputs.sid.value === '' && env.dialog() !== null);
    env.scene = { text: 'TB-0042', format: 'Code39' };
    await until(() => !env.dialog());
    check('the same Code 39 text on two frames in a row is taken', env.inputs.sid.value === 'TB-0042');
  }
  {
    /* review U-2: Code 128 carries a check character, and the reader already wants two scan lines to agree */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    let calls = 0;
    env.scene = () => (++calls === 1 ? { text: 'TB-0042', format: 'Code128' } : null);
    await until(() => !env.dialog());
    check('a Code 128 code is taken on its first read (review U-2)', env.inputs.sid.value === 'TB-0042' && calls <= 3, calls);
  }

  // ---- 6) codes refused, and what is cleaned ---------------------------------------------------------
  {
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'AB\ncd', format: 'QRCode' };
    await until(() => /line break/.test(env.status() || ''));
    check('a line break in a Text field is refused; the dialog stays open and says why',
      env.inputs.sid.value === '' && env.dialog() && /which this box cannot hold/.test(env.status()), env.status());
    env.scene = { text: 'X'.repeat(1001), format: 'QRCode' };
    await until(() => /1,000/.test(env.status() || ''));
    check('a code over 1,000 characters is refused', env.inputs.sid.value === '' && /not an ID label/.test(env.status()));
    env.scene = { text: '\x1d01\x1d0950600013437\x07 ', format: 'DataMatrix' };
    await until(() => !env.dialog());
    check('control characters (the GS1 separator too) and outer spaces are dropped', env.inputs.sid.value === '010950600013437', env.inputs.sid.value);
  }
  {
    const env = boot({ fields: [{ name: 'n1', tag: 'textarea', label: 'Note' }], scanFields: { n1: { mode: 'single' } } });
    env.press('n1');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'line one\r\nline two', format: 'QRCode' };
    await until(() => !env.dialog());
    check('a Notes field takes a code with a line break, kept as one LF', env.inputs.n1.value === 'line one\nline two', env.inputs.n1.value);
  }
  {
    const clean = (t, c) => boot().NS && null;   /* placeholder kept out: clean() is reached through a loaded scanner below */
    void clean;
    const env = boot();
    env.press();
    await until(() => env.NS.scanner);
    const c = env.NS.scanner.clean;
    check('clean: a code of spaces only is refused', !!c('   ', { textarea: false }).why);
    check('clean: tabs and DEL go', c('A\tB\x7fC', { textarea: false }).text === 'ABC');
    check('clean: 1,000 characters pass, 1,001 do not', c('Y'.repeat(1000), {}).text.length === 1000 && !!c('Y'.repeat(1001), {}).why);
    check('clean: a line break is refused in multiple mode even in a textarea', !!c('a\nb', { textarea: true, mode: 'multiple' }).why);
    check('clean: a URL stays text (never opened)', c('https://example.org/x', {}).text === 'https://example.org/x');
    check('formatName names the format in words', env.NS.scanner.formatName('Code128') === 'Code 128' && env.NS.scanner.formatName('QRCode') === 'QR code');
    env.btn('Close').fire('click');
  }

  // ---- 7) the camera stops ---------------------------------------------------------------------------------
  for (const [what, act] of [
    ['Close', (env) => env.btn('Close').fire('click')],
    ['the × button', (env) => env.find(env.dialog(), (x) => x.getAttribute && x.getAttribute('aria-label') === 'Close')[0].fire('click')],
    ['Escape (the dialog\'s cancel)', (env) => env.dialog().fire('cancel')],
    ['a hidden page', (env) => { env.doc.visibilityState = 'hidden'; env.doc.fire('visibilitychange'); }],
    ['pagehide', (env) => env.win.fire('pagehide')],
  ]) {
    const env = boot({ fields: [{ name: 'sid', value: 'OLD' }] });
    env.press();
    await until(() => env.tracks.length === 1 && /Point the camera/.test(env.status() || ''));
    act(env);
    await sleep(5);
    check(what + ': the camera stops and the dialog goes', env.tracks[0].stopped && !env.dialog());
    /* review SR-18: the user kept the plan's rule, focus back in the box on every device */
    check(what + ': the value is untouched, focus back in the box', env.inputs.sid.value === 'OLD' && env.focused === env.inputs.sid);
    const left = env.decodes.length;
    await sleep(200);
    check(what + ': no frame is read after it', env.decodes.length === left);
  }
  {
    // a camera that answers after the dialog closed is stopped at once
    const env = boot();
    let release;
    env.win.navigator = null;
    global.navigator.mediaDevices.getUserMedia = function (c) {
      env.gum.push({ constraints: c });
      return new Promise((r) => { release = r; });
    };
    env.press();
    await until(() => env.dialog());
    env.btn('Close').fire('click');
    const t = { stopped: false, stop() { this.stopped = true; }, getSettings: () => ({}), getCapabilities: () => ({}) };
    release({ getTracks: () => [t], getVideoTracks: () => [t] });
    await sleep(10);
    check('a camera that opens after the dialog closed is stopped at once', t.stopped);
  }

  // ---- 8) when the camera cannot open -------------------------------------------------------------------------
  for (const [err, re] of [['NotAllowedError', /refused\. Allow the camera/], ['NotFoundError', /No camera was found/],
    ['NotReadableError', /in use by another app/], ['OverconstrainedError', /No camera was found/], ['TypeError', /did not open/]]) {
    const env = boot({ cameraError: err });
    env.press();
    await until(() => re.test(env.status() || ''));
    check(err + ': the dialog says so in plain words', re.test(env.status()), env.status());
    check(err + ': it offers a photo and Close, and no zoom', env.btn('Use a photo instead') !== null && env.btn('Close') !== null
      && env.find(env.dialog(), (x) => /uvcam-zoom/.test(x.className))[0].hidden === true);
    env.btn('Close').fire('click');
    check(err + ': the box is untouched and still editable', env.inputs.sid.value === '' && env.inputs.sid.readOnly === false);
  }
  {
    const env = boot({ noCamera: true });
    check('a browser with no camera interface still gets the button (a photo works)', env.button() !== null);
    env.press();
    await until(() => env.dialog());
    check('...and the dialog says to open the page in Safari or Chrome, or use a photo', /Safari or Chrome, or use a photo/.test(env.status()), env.status());
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ decoderFails: true });
    env.press();
    await until(() => /not available on this server/.test(env.status() || ''));
    check('a decoder WebAssembly may not run: "Scanning is not available on this server"', /Type the code, or use a hand-held scanner/.test(env.status()), env.status());
    env.btn('Close').fire('click');
    check('...the box is untouched', env.inputs.sid.value === '' && env.inputs.sid.readOnly === false);
  }
  {
    const env = boot({ failScripts: ['scanner.js'] });
    env.press();
    await until(() => env.button().getAttribute('aria-busy') === null);
    const note = env.inputs.sid.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('scripts that do not load: a line under the button says to type the code', note && /could not start on this page\. Type the code/.test(note.textContent));
    check('...the camera asked for in the press is stopped again', await until(() => env.tracks.length === 1 && env.tracks[0].stopped));
    check('...and the audio context closed', env.audio[0].closed);
    const s = env.scripts.length;
    env.press();
    await sleep(20);
    check('a later press tries the scripts again', env.scripts.length > s);
  }

  // ---- 9) zoom, light, switching, mirror ---------------------------------------------------------------------------------
  {
    const env = boot({ caps: { zoom: { min: 1, max: 8 }, torch: true }, devices: [{ kind: 'videoinput', deviceId: 'cam-back' }, { kind: 'videoinput', deviceId: 'cam-front' }] });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const t = env.tracks[0];
    env.btn('2×').fire('click');
    check('a camera with its own zoom gets it: applyConstraints zoom 2', t.constraints.slice(-1).map(asked)[0].zoom === 2, t.constraints);
    check('...and the picture is not scaled', !/scale\(/.test(env.video().style.transform));
    env.draws.length = 0;
    await until(() => env.draws.length >= 2);
    const full = env.draws.find((a) => a[3] === 1280);
    check('...and frames go whole to the decoder', !!full);
    const light = env.btn('Light');
    check('a torch shows the Light button', light && light.hidden === false);
    light.fire('click');
    await sleep(5);
    check('Light turns the torch on and says so, keeping the zoom in the same request', t.constraints.slice(-1).map(asked)[0].torch === true
      && t.constraints.slice(-1).map(asked)[0].zoom === 2 && light.getAttribute('aria-pressed') === 'true', t.constraints);
    env.btn('4×').fire('click');
    check('a zoom asked after the light keeps the light on', t.constraints.slice(-1).map(asked)[0].torch === true && t.constraints.slice(-1).map(asked)[0].zoom === 4, t.constraints);
    const sw = env.btn('Switch camera');
    await until(() => sw.hidden === false);
    check('two cameras show Switch camera', sw.hidden === false);
    sw.fire('click');
    await until(() => env.tracks.length === 2);
    check('Switch camera stops the running one first, then asks for the other by id',
      t.stopped && env.gum[1].constraints.video.deviceId.exact === 'cam-front' && env.gum[1].constraints.video.facingMode === undefined, env.gum[1]);
    await sleep(10);
    check('the front camera\'s picture is mirrored', /scaleX\(-1\)/.test(env.video().style.transform));
    check('the light stays on: the next camera gets its torch turned on too',
      env.tracks[1].constraints.slice(-1).map(asked)[0].torch === true && light.getAttribute('aria-pressed') === 'true', env.tracks[1].constraints);
    light.fire('click');
    await sleep(5);
    check('Light again turns it off', env.tracks[1].constraints.slice(-1).map(asked)[0].torch === false && light.getAttribute('aria-pressed') === 'false');
    light.fire('click');
    await sleep(5);
    env.btn('Close').fire('click');
    check('the light is kept for the page visit', env.NS.camera.light() === true);
    env.press();
    await until(() => env.tracks.length === 3 && /Point the camera/.test(env.status() || ''));
    await sleep(5);
    check('...so the next scan starts with the torch on', env.tracks[2].constraints.slice(-1).map(asked)[0].torch === true
      && env.btn('Light').getAttribute('aria-pressed') === 'true', env.tracks[2].constraints);
    env.btn('Close').fire('click');
  }
  {
    /* a phone that lists its torch only once the picture runs */
    const env = boot({ caps: { torch: true }, lateCaps: 2 });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('a torch not listed yet: no Light button at first', env.btn('Light').hidden === true);
    await until(() => env.btn('Light').hidden === false, 2000);
    check('...the camera is asked again a moment later and the Light button shows', env.btn('Light').hidden === false);
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ caps: { torch: true }, refuseConstraints: true });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.btn('Light').fire('click');
    await sleep(5);
    check('a torch that refuses to turn on: the Light button goes', env.btn('Light').hidden === true && env.NS.camera.light() === false);
    env.btn('Close').fire('click');
  }
  {
    /* several codes: the Light button too, and the light back on after the camera was off at expectedIds */
    const env = boot({ caps: { torch: true }, fields: [{ name: 'rack', label: 'Rack' }],
      scanFields: { rack: { mode: 'multiple', separator: ', ' } },
      rules: [{ type: 'pooled', fields: ['rack'], algorithm: 'iso7064_mod37_36', idPattern: '[0-9A-Z]{9}', idLengths: [9], expectedIds: 1 }] });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const light = env.btn('Light');
    check('the Light button is there in multiple mode too', light && light.hidden === false);
    light.fire('click');
    await sleep(5);
    check('...and turns the torch on', light.getAttribute('aria-pressed') === 'true');
    const MINT = env.NS.engine.makeScheme({ algorithm: 'iso7064_mod37_36', source: 'normalized_id', placement: 'append', enabled: true,
      normalize_rules: { strip_delimiters: '', uppercase: true, unify_unicode_dashes: true, keep_only: null } });
    env.scene = { text: env.NS.engine.appendCheck('TB000077', MINT), format: 'QRCode' };
    await until(() => /camera is off/.test(env.status() || ''));
    check('...the camera off at expectedIds takes the light and its button away', light.hidden === true && env.tracks[0].stopped);
    env.scene = null;
    env.btn('Undo last').fire('click');
    await until(() => env.tracks.length === 2 && /Point the camera/.test(env.status() || ''));
    await sleep(5);
    check('...Undo last opens the camera again with the light on', env.tracks[1].constraints.slice(-1).map(asked)[0].torch === true
      && light.hidden === false && light.getAttribute('aria-pressed') === 'true', env.tracks[1].constraints);
    env.btn('Done').fire('click');
  }
  {
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('a back camera without zoom: one camera, no Light, no Switch', env.btn('Light').hidden === true && env.btn('Switch camera').hidden === true);
    check('the back camera is not mirrored', env.video().style.transform === '');
    env.btn('4×').fire('click');
    check('no camera zoom: the picture is scaled 4 times', env.video().style.transform === 'scale(4)', env.video().style.transform);
    env.draws.length = 0;
    await until(() => env.draws.length >= 1);
    const a = env.draws[0];
    check('...and the decoder gets the centre quarter, drawn back at frame size',
      a[1] === 480 && a[2] === 270 && a[3] === 320 && a[4] === 180 && a[7] === 1280 && a[8] === 720, a.slice(1));
    const slider = env.find(env.dialog(), (x) => x.type === 'range')[0];
    slider.value = '9'; slider.fire('input');
    check('the slider stops at 4', env.video().style.transform === 'scale(4)');
    env.btn('Close').fire('click');
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('the zoom is kept for the next scan of the page visit', env.video().style.transform === 'scale(4)');
    env.btn('1×').fire('click');
    env.btn('Close').fire('click');
  }
  {
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.draws.length = 0;
    await until(() => env.draws.length >= 4);
    const crops = env.draws.slice(0, 4).map((a) => a[3]);
    check('at 1x every other frame looks again at the centre, enlarged twice', crops.indexOf(1280) >= 0 && crops.indexOf(640) >= 0, crops);
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ settings: { deviceId: 'cam', facingMode: undefined } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('a webcam that names no direction, on a computer, is mirrored', /scaleX\(-1\)/.test(env.video().style.transform));
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ settings: { deviceId: 'cam', facingMode: undefined }, touch: true, pointer: 'fine' });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('a laptop with a touch screen, mouse first, mirrors its webcam', /scaleX\(-1\)/.test(env.video().style.transform), env.video().style.transform);
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    check('... and its photo box opens a file chooser, not a camera app', fileInput.getAttribute('capture') === null);
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ settings: { deviceId: 'cam', facingMode: undefined }, touch: true, pointer: 'coarse' });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('a phone camera that names no direction is not mirrored', env.video().style.transform === '', env.video().style.transform);
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ caps: { zoom: { min: 1, max: 3 } }, refuseConstraints: true });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.btn('2×').fire('click');
    await sleep(10);
    check('a camera that refuses its own zoom falls back to scaling the picture', env.video().style.transform === 'scale(2)', env.video().style.transform);
    env.btn('Close').fire('click');
  }
  {
    // pinch
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const stage = env.find(env.dialog(), (x) => /uvcam-stage/.test(x.className))[0];
    stage.fire('pointerdown', { pointerId: 1, clientX: 100, clientY: 100 });
    stage.fire('pointerdown', { pointerId: 2, clientX: 200, clientY: 100 });
    stage.fire('pointermove', { pointerId: 2, clientX: 300, clientY: 100 });
    check('two fingers spread twice as far zoom 2 times', env.video().style.transform === 'scale(2)', env.video().style.transform);
    stage.fire('pointerup', { pointerId: 2 });
    env.btn('1×').fire('click');
    env.btn('Close').fire('click');
  }

  // ---- 10) the photo path ---------------------------------------------------------------------------------------------
  {
    const env = boot({ cameraError: 'NotAllowedError', touch: true });
    env.press();
    await until(() => /refused/.test(env.status() || ''));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    check('on a phone the photo box opens the back camera app', fileInput.accept === 'image/*' && fileInput.getAttribute('capture') === 'environment');
    let opened = 0;
    fileInput.addEventListener('click', () => opened++);
    env.btn('Use a photo instead').fire('click');
    check('"Use a photo instead" opens it', opened === 1);
    env.scene = (img) => (img.draw && img.draw[1] > 0 ? { text: 'FC3-0179J', format: 'DataMatrix' } : null);   /* found in the centre only */
    fileInput.files = [{ name: 'IMG_1.jpg' }];
    fileInput.fire('change');
    await until(() => !env.dialog());
    check('a photo whose code is found in its enlarged centre fills the field', env.inputs.sid.value === 'FC3-0179J', env.inputs.sid.value);
    check('...the photo is read at most 2560 pixels long', env.draws.some((a) => a.length === 5 && a[3] === 2560 && a[4] === 1920));
  }
  {
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    check('on a computer the photo box is a plain file picker', fileInput.getAttribute('capture') === null);
    env.scene = null;
    fileInput.files = [{ name: 'label.png' }];
    fileInput.fire('change');
    await until(() => /No code was found/.test(env.status() || ''));
    check('a photo with no code says to take it closer', /No code was found in the photo/.test(env.status()) && env.dialog() !== null);
    fileInput.files = [{ name: 'x.heic', bad: true }];
    env.win.createImageBitmap = () => Promise.reject(new Error('no'));
    global.Image = function () { const im = this; setTimeout(() => im.onerror && im.onerror(), 1); };
    global.URL.createObjectURL = () => 'blob:x'; global.URL.revokeObjectURL = () => {};
    fileInput.fire('change');
    await until(() => /cannot be read here/.test(env.status() || ''));
    check('a picture the browser cannot read says to choose a JPEG or PNG', /JPEG or PNG/.test(env.status()), env.status());
    env.btn('Close').fire('click');
  }

  // ---- 11) the decoder in a worker -------------------------------------------------------------------------------------------
  {
    const made = [];
    const env = boot({
      worker: (env0) => class FakeWorker {
        constructor(url) { this.url = url; this.posted = []; made.push(this); env0.workers.push(this); }
        postMessage(m, transfer) {
          this.posted.push({ m, transfer });
          setTimeout(() => {
            if (m.type === 'init') this.onmessage({ data: { type: 'ready' } });
            if (m.type === 'decode') this.onmessage({ data: { type: 'result', id: m.id, result: env0.scene } });
          }, 1);
        }
        terminate() { this.ended = true; }
      },
    });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('the decoder starts in a worker from the module\'s own file', made.length === 1 && made[0].url === ASSETS.worker);
    check('...told where the reader and its .wasm are', made[0].posted[0].m.decoder === ASSETS.decoder && made[0].posted[0].m.wasm === ASSETS.wasm);
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    const dec = made[0].posted.find((p) => p.m.type === 'decode');
    check('frames are handed over, not copied', dec && dec.transfer && dec.transfer.length === 1 && dec.transfer[0] === dec.m.buffer);
    check('a read through the worker fills the field', env.inputs.sid.value === 'FC1-0589C');
  }
  {
    // a worker the page may not start: the page decodes itself
    const env = boot({
      realDecoderPath: true,
      worker: () => class { constructor() { throw new Error('CSP worker-src'); } },
    });
    let inits = 0;
    /* js/scanner-worker.js loads into the page and publishes scanDecoder; its decoder is faked here */
    const origRun = vm.runInThisContext;
    env.press();
    await until(() => env.scripts.some((s) => s.src === ASSETS.worker) || /not available/.test(env.status() || ''), 2000);
    check('no worker: scanner-worker.js loads into the page', env.scripts.some((s) => s.src === ASSETS.worker));
    void inits; void origRun;
    await until(() => env.scripts.some((s) => s.src === ASSETS.decoder) || /not available/.test(env.status() || ''), 2000);
    check('...and asks for the reader from the module, never a CDN', env.scripts.filter((s) => /zxing/.test(s.src)).every((s) => s.src === ASSETS.decoder));
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    const env = boot({
      worker: (env0) => class {
        constructor() { env0.workers.push(this); }
        postMessage(m) { if (m.type === 'init') setTimeout(() => this.onmessage({ data: { type: 'failed', error: { name: 'CompileError', message: 'wasm-unsafe-eval' } } }), 1); }
        terminate() {}
      },
      realDecoderPath: true,
    });
    env.press();
    await until(() => /not available on this server/.test(env.status() || ''));
    check('WebAssembly refused in the worker: no second try in the page, and the dialog says scanning is not available',
      /not available on this server/.test(env.status()) && !env.scripts.some((s) => s.src === ASSETS.worker));
    env.btn('Close').fire('click');
  }

  // ---- 12) the stand-in dialog where <dialog> has no showModal -------------------------------------------------------------------
  {
    const env = boot({ noShowModal: true });
    env.press();
    await until(() => env.dialog());
    const d = env.dialog();
    check('without showModal: role dialog, aria-modal, and a shade behind it',
      d.getAttribute('role') === 'dialog' && d.getAttribute('aria-modal') === 'true' && env.doc.body.children.some((c) => c.className === 'uvcam-shade'));
    await until(() => env.tracks.length === 1);
    /* review SR-17: the page behind is hidden from screen readers and Tab, Tab goes round the dialog, Escape works from anywhere */
    const rows = env.doc.body.children.filter((c) => c !== d && c.className !== 'uvcam-shade');
    check('...the page behind is aria-hidden and inert while it is open', rows.length > 0 && rows.every((r) => r.getAttribute('aria-hidden') === 'true' && r.inert === true));
    env.focused = env.inputs.sid;                 /* focus left behind the dialog */
    let ev = { key: 'Tab', preventDefault() { this.prevented = true; } };
    env.doc.fire('keydown', ev);
    const ctrls = env.find(d, (x) => x.tagName === 'BUTTON' && !x.hidden && x.style.display !== 'none' && !x.disabled);
    check('...Tab from outside brings focus to the dialog\'s first control', ev.prevented && env.focused === ctrls[0], env.focused && env.focused.textContent);
    env.focused = ctrls[ctrls.length - 1];
    ev = { key: 'Tab', preventDefault() { this.prevented = true; } };
    env.doc.fire('keydown', ev);
    check('...Tab on the last control goes round to the first', ev.prevented && env.focused === ctrls[0]);
    ev = { key: 'Tab', shiftKey: true, preventDefault() { this.prevented = true; } };
    env.doc.fire('keydown', ev);
    check('...Shift+Tab on the first goes to the last', ev.prevented && env.focused === ctrls[ctrls.length - 1]);
    env.focused = ctrls[0];
    ev = { key: 'Tab', preventDefault() { this.prevented = true; } };
    env.doc.fire('keydown', ev);
    check('...Tab in the middle is left to the browser', !ev.prevented);
    env.doc.fire('keydown', { key: 'Enter', preventDefault() {} });
    check('...a key other than Escape leaves it open', env.dialog() !== null);
    env.doc.fire('keydown', { key: 'Escape', preventDefault() {} });
    await sleep(5);
    check('...Escape on the page closes it, the shade and the camera', !env.dialog() && !env.doc.body.children.some((c) => c.className === 'uvcam-shade') && env.tracks[0].stopped);
    check('...and the page behind is given back as it was', rows.every((r) => r.getAttribute('aria-hidden') === null && r.inert === false));
  }
  {
    const env = boot({ noShowModal: true });
    env.press();
    await until(() => env.dialog() && /Point the camera/.test(env.status() || ''));
    env.doc.fire('keydown', { key: 'Esc', preventDefault() {} });
    await sleep(5);
    check('the stand-in closes on "Esc" too (old Edge)', !env.dialog() && env.tracks[0].stopped);
  }
  {
    const env = boot({ noAudio: true });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('no Web Audio: the read still goes in, shown and announced without sound', env.inputs.sid.value === 'FC1-0589C');
  }
  {
    const env = boot({ untouched: true });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('a page no one has touched yet gets no buzz (Chrome would log an error), the read still goes in', env.vibrations === 0 && env.inputs.sid.value === 'FC1-0589C');
  }

  // ---- 13) several codes into a pooled field (phase 3) ---------------------------------------------------------------------
  /* The scanner holds a code in view for 1.5 s; the clock moves on here instead of the test waiting. */
  const realNow = Date.now.bind(Date);
  let skew = 0;
  Date.now = () => realNow() + skew;
  const later = () => { skew += 2000; };
  const RACK_RULE = { type: 'pooled', fields: ['rack'], algorithm: 'iso7064_mod37_36', idPattern: '[0-9A-Z]{9}', idLengths: [9] };
  function rackEnv(o) {
    o = o || {};
    const env = boot(Object.assign({
      fields: [{ name: 'rack', label: 'Rack', value: o.value || '' }],
      scanFields: { rack: { mode: 'multiple', separator: ', ' } },
      rules: o.noRule ? [] : [Object.assign({}, RACK_RULE, o.rule || {})],
    }, o.boot || {}));
    const MINT = env.NS.engine.makeScheme({ algorithm: 'iso7064_mod37_36', source: 'normalized_id', placement: 'append', enabled: true,
      normalize_rules: { strip_delimiters: '', uppercase: true, unify_unicode_dashes: true, keep_only: null } });
    env.id = (k) => env.NS.engine.appendCheck('TB' + String(k).padStart(6, '0'), MINT);
    env.count = () => { const d = env.dialog(); const c = d && env.find(d, (x) => /uvcam-count/.test(x.className))[0]; return c ? c.textContent : null; };
    env.items = () => { const d = env.dialog(); const l = d && env.find(d, (x) => x.tagName === 'OL')[0]; return l ? l.children : []; };
    env.typeBox = () => { const d = env.dialog(); return d ? env.find(d, (x) => x.tagName === 'INPUT' && x.type === 'text')[0] : null; };
    env.members = () => env.inputs.rack.value.split(', ').filter(Boolean);
    return env;
  }
  /* A key press as the browser sends it: window (capture) first, then the box, then REDCap's save on a plain Enter. */
  function key(env, input, k, mods) {
    const ev = Object.assign({ key: k, keyCode: k === 'Enter' ? 13 : 0, target: input, defaultPrevented: false, stopped: false,
      preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; } }, mods || {});
    env.win.fire('keydown', ev);
    if (!ev.stopped) {
      input.fire('keydown', ev);
      if (!ev.defaultPrevented && k === 'Enter') env.saves = (env.saves || 0) + 1;
    }
    return ev;
  }
  {
    const env = rackEnv({ rule: { expectedIds: 12 } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const d = env.dialog();
    const title = env.find(d, (x) => x.tagName === 'H2')[0];
    check('several codes: the dialog is "Scan codes into Rack", with Done and Undo last', title.textContent === 'Scan codes into Rack'
      && env.btn('Done') && !env.btn('Close') && env.btn('Undo last') && env.btn('Undo last').disabled === true);
    check('...it counts against expectedIds from the start', env.count() === '0 of 12 IDs in this field', env.count());
    check('...it says every code in view is added by itself', /Every code in view is added by itself/.test(env.status()), env.status());
    /* a rack of 12 tubes in an order no one planned */
    let seed = 20261204;
    const rnd = () => { seed = (seed * 1103515245 + 12345) % 2147483648; return seed / 2147483648; };
    const order = Array.from({ length: 12 }, (_, k) => k + 1);
    for (let i = order.length - 1; i > 0; i--) { const j = Math.floor(rnd() * (i + 1)); [order[i], order[j]] = [order[j], order[i]]; }
    const read = [];
    let heldOk = true, againOk = false, linearOk = true;
    for (let i = 0; i < order.length; i++) {
      const code = env.id(order[i]);
      const linear = i % 3 === 0;
      if (linear) {
        /* a Code 39 label read once only is not taken */
        let calls = 0;
        env.scene = () => (++calls === 1 ? { text: code, format: 'Code39' } : null);
        const d0 = env.decodes.length;
        await until(() => env.decodes.length >= d0 + 6);
        if (env.members().indexOf(code) >= 0) linearOk = false;
      }
      env.scene = { text: code, format: linear ? 'Code39' : 'QRCode' };
      await until(() => env.members().indexOf(code) >= 0);
      read.push(code);
      if (i < order.length - 1) {
        /* the label stays in view for a while: added once, no "already" report */
        const d1 = env.decodes.length;
        await until(() => env.decodes.length >= d1 + 5);
        if (env.members().filter((m) => m === code).length !== 1 || /Already/.test(env.status() || '')) heldOk = false;
      }
      if (i === 6) {
        /* the first tube comes back under the camera after it had gone */
        env.scene = null;
        later();
        env.scene = { text: read[0], format: 'QRCode' };
        againOk = await until(() => /Already in this field/.test(env.status() || ''));
        env.scene = null;
        later();
      }
    }
    check('12 tubes in random order: each is added once, in the order read, after ", "', env.inputs.rack.value === read.join(', '), env.inputs.rack.value);
    check('...a label held in view is added once and not reported as already there', heldOk);
    check('...a Code 39 label read on one frame only is not taken', linearOk);
    check('...a tube read again later is refused: "Already in this field"', againOk && env.members().filter((m) => m === read[0]).length === 1);
    check('...the list shows 12 codes, newest first', env.items().length === 12 && env.items()[0].textContent === read[11] && env.items()[11].textContent === read[0]);
    check('...the count reaches 12 of 12', env.count() === '12 of 12 IDs in this field', env.count());
    check('...then the camera stops, the dialog stays open and says why',
      env.tracks.every((t) => t.stopped) && env.dialog() !== null && /uvcam-paused/.test(env.dialog().className)
      && /every ID this field expects, so the camera is off/.test(env.status()), env.status());
    check('...each code went in as typing would: input and change, calculations and branching',
      env.events.filter((e) => e === 'rack:input').length === 12 && env.events.filter((e) => e === 'rack:change').length === 12
      && env.calcs.filter((f) => f === 'rack').length === 12 && env.branching.indexOf('rack') >= 0);
    check('...Undo last is on', env.btn('Undo last').disabled === false);
    // Undo last
    const gum0 = env.gum.length;
    env.btn('Undo last').fire('click');
    check('Undo last takes the last code out of the field and the list', env.inputs.rack.value === read.slice(0, 11).join(', ')
      && env.items().length === 11 && env.items()[0].textContent === read[10], env.inputs.rack.value);
    check('...the count goes back to 11 of 12', env.count() === '11 of 12 IDs in this field', env.count());
    check('...and the camera opens again, the same camera', env.gum.length === gum0 + 1
      && env.gum[gum0].constraints.video.deviceId && env.gum[gum0].constraints.video.deviceId.exact === 'cam-back'
      && !env.gum[gum0].constraints.video.facingMode, env.gum[gum0] && env.gum[gum0].constraints);
    const looks0 = env.decodes.length;
    await until(() => env.decodes.length >= looks0 + 2);
    check('...and reads again, the line still saying what Undo last did (review L6)', /Took .* out of the field\. 11 of 12 IDs/.test(env.status() || '')
      && env.dialog() !== null && !/uvcam-paused/.test(env.dialog().className), env.status());
    later();
    env.scene = { text: read[11], format: 'QRCode' };
    await until(() => env.members().length === 12);
    check('the undone tube scanned again goes back in, and the camera stops again', env.inputs.rack.value === read.join(', ')
      && env.dialog() !== null && /uvcam-paused/.test(env.dialog().className), [env.inputs.rack.value, env.status()]);
    env.scene = null;
    // the field changed behind the dialog: Undo last leaves it alone
    env.inputs.rack.value += ', TYPED';
    env.btn('Undo last').fire('click');
    check('Undo last after the field changed otherwise leaves it as it is, and says so',
      env.inputs.rack.value === read.join(', ') + ', TYPED' && /Undo last left it as it is/.test(env.status()), env.status());
    env.btn('Done').fire('click');
    check('Done closes the dialog and puts the cursor back in the box', !env.dialog() && env.focused === env.inputs.rack);
  }
  {
    /* IDs already in the field, written another way: the rule reads them the same */
    const env = rackEnv({ value: '', rule: { expectedIds: 4 } });
    env.inputs.rack.value = env.id(1).toLowerCase() + ' ; ' + env.id(2);
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const note = env.find(env.dialog(), (x) => /uvcam-note/.test(x.className))[0];
    check('the dialog says how many IDs the field holds already', note && note.textContent === 'Adds to the 2 IDs already in this field', note && note.textContent);
    check('...and counts them', env.count() === '2 of 4 IDs in this field', env.count());
    env.scene = { text: env.id(1), format: 'DataMatrix' };
    await until(() => /Already in this field/.test(env.status() || ''));
    check('an ID the field holds in lower case is still "already in this field"', /Already in this field/.test(env.status())
      && env.inputs.rack.value === env.id(1).toLowerCase() + ' ; ' + env.id(2), env.inputs.rack.value);
    env.scene = { text: env.id(3), format: 'DataMatrix' };
    await until(() => /2 of 4|3 of 4/.test(env.count() || '') && env.inputs.rack.value.indexOf(env.id(3)) >= 0);
    check('a new one goes after the value with one separator, the odd one before it kept as typed',
      env.inputs.rack.value === env.id(1).toLowerCase() + ' ; ' + env.id(2) + ', ' + env.id(3), env.inputs.rack.value);
    // two IDs in one code, and an ID with a wrong check character
    env.scene = { text: env.id(10) + env.id(11), format: 'QRCode' };
    await until(() => /holds 2 IDs/.test(env.status() || ''));
    check('a code the rule reads as two IDs is refused', /holds 2 IDs, so it was not added/.test(env.status()) && env.inputs.rack.value.indexOf(env.id(10)) < 0);
    const good = env.id(12), bad = good.slice(0, 8) + (good.charAt(8) === 'A' ? 'B' : 'A');
    env.scene = { text: bad, format: 'QRCode' };
    await until(() => env.inputs.rack.value.indexOf(bad) >= 0);
    check('a code that fails the check character still goes in, as a typed one would, marked in the list and the status',
      env.items()[0].className === 'uvcam-bad' && /not a valid ID/.test(env.items()[0].textContent) && /not a valid ID for this field: check the label/.test(env.status()), env.status());
    env.scene = null;
    // typed by hand in the dialog
    const box = env.typeBox();
    check('a box in the dialog takes a code typed by hand', box && box.id === 'uvcam-type-rack' && env.find(env.dialog(), (x) => x.tagName === 'LABEL' && x.getAttribute('for') === box.id).length === 1);
    env.btn('Add').fire('click');
    check('...Add with the box empty says to type a code first', /Type a code in the box first/.test(env.status()));
    box.value = '  ' + env.id(13) + ' ';
    env.btn('Add').fire('click');
    check('...Add puts the typed code in, trimmed, and empties the box', env.inputs.rack.value.endsWith(', ' + env.id(13)) && box.value === '' && env.focused === box, env.inputs.rack.value);
    box.value = env.id(13);
    env.btn('Add').fire('click');
    check('...a typed code the field holds is refused too', /Already in this field/.test(env.status()) && box.value === env.id(13));
    env.scene = null;
    env.btn('Done').fire('click');
  }
  {
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    check('without expectedIds the count is of the codes added', env.count() === '0 codes added', env.count());
    const box = env.typeBox();
    box.value = env.id(5);
    const ev = box.fire('keydown', { key: 'Enter', stopPropagation() { this.stopped = true; } });
    check('Enter in the typing box adds the code, and goes no further (never the form\'s save)',
      env.inputs.rack.value === env.id(5) && ev.defaultPrevented && ev.stopped === true);
    check('...the count says 1 code added', env.count() === '1 code added', env.count());
    env.btn('Done').fire('click');
  }
  {
    /* no rule to read the codes (none applies): codes compared as text */
    const env = rackEnv({ noRule: true });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'A1', format: 'QRCode' };
    await until(() => env.inputs.rack.value === 'A1');
    env.scene = { text: 'B2', format: 'QRCode' };
    await until(() => env.inputs.rack.value === 'A1, B2');
    check('no rule: codes still go in after the separator, counted as added', env.inputs.rack.value === 'A1, B2' && env.count() === '2 codes added', env.count());
    later();
    env.scene = { text: 'A1', format: 'QRCode' };
    await until(() => /Already in this field/.test(env.status() || ''));
    check('...a code already there as text is refused', /Already in this field: A1/.test(env.status()) && env.inputs.rack.value === 'A1, B2');
    env.scene = { text: 'X1, Y2', format: 'QRCode' };
    await until(() => /would read as two/.test(env.status() || ''));
    check('...a code that holds the separator is refused', /would read as two/.test(env.status()) && env.inputs.rack.value === 'A1, B2');
    env.btn('Done').fire('click');
  }
  {
    /* a Notes field: one code a line */
    const env = boot({ fields: [{ name: 'tubes', tag: 'textarea', label: 'Tubes' }], scanFields: { tubes: { mode: 'multiple', separator: '\n' } },
      config: { enterFields: { tubes: '\n' } } });
    env.press('tubes');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'C1', format: 'QRCode' };
    await until(() => env.inputs.tubes.value === 'C1');
    env.scene = { text: 'C2', format: 'QRCode' };
    await until(() => env.inputs.tubes.value === 'C1\nC2');
    check('a Notes field takes one code a line', env.inputs.tubes.value === 'C1\nC2', env.inputs.tubes.value);
    env.scene = { text: 'D1\nD2', format: 'QRCode' };
    await until(() => /line break/.test(env.status() || ''));
    check('...a code with a line break is refused there (it would read as two)', env.inputs.tubes.value === 'C1\nC2');
    env.btn('Done').fire('click');
    const ev = key(env, env.inputs.tubes, 'Enter');
    check('...and Enter in it is left to the textarea', !ev.defaultPrevented && !ev.stopped);
  }
  {
    /* a refused camera: the photo and the typing box still fill the field, and the dialog stays open */
    const env = rackEnv({ rule: { expectedIds: 1 }, boot: { cameraError: 'NotAllowedError' } });
    env.press('rack');
    await until(() => /refused/.test(env.status() || ''));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    const code = env.id(7);
    env.scene = { text: code, format: 'QRCode' };
    fileInput.files = [{ name: 'IMG_2.jpg' }];
    fileInput.fire('change');
    await until(() => env.inputs.rack.value === code);
    check('several codes, camera refused: a photo adds its code and the dialog stays open', env.inputs.rack.value === code && env.dialog() !== null);
    check('...reaching expectedIds without a camera stops nothing and asks for no camera', env.gum.length === 1 && /every ID this field expects/.test(env.status()));
    env.btn('Undo last').fire('click');
    check('...Undo last then asks for no camera either', env.inputs.rack.value === '' && env.gum.length === 1);
    env.btn('Done').fire('click');
  }

  // ---- 14) Enter in a pooled text box: the separator, not a save -----------------------------------------------------------
  {
    const env = rackEnv({ boot: { fields: [{ name: 'rack', label: 'Rack' }, { name: 'sid', label: 'Specimen ID' }],
      scanFields: { rack: { mode: 'multiple', separator: ', ' }, sid: { mode: 'single' } }, config: { enterFields: { rack: ', ' } } } });
    const r = env.inputs.rack;
    r.value = env.id(1);
    let ev = key(env, r, 'Enter');
    check('Enter after a code adds the separator instead of saving the form', r.value === env.id(1) + ', ' && ev.defaultPrevented && ev.stopped && !env.saves, r.value);
    check('...the caret goes after it, and the box hears input and change, as from a scan (P3-5)',
      r.selectionStart === r.value.length && r.selectionEnd === r.value.length && env.events.join() === 'rack:input,rack:change', env.events);
    env.events.length = 0;
    ev = key(env, r, 'Enter');
    check('...a second Enter adds no second separator, fires nothing and still does not save',
      r.value === env.id(1) + ', ' && ev.defaultPrevented && !env.saves && env.events.length === 0, env.events);
    r.value = env.id(1) + ',';
    key(env, r, 'Enter');
    check('...nor after a comma typed by hand', r.value === env.id(1) + ',' && !env.saves);
    r.value = '';
    ev = key(env, r, 'Enter');
    check('...in an empty box Enter does nothing, and does not save', r.value === '' && ev.defaultPrevented && !env.saves);
    r.value = 'AB'; r.selectionStart = 0; r.selectionEnd = 1;
    key(env, r, 'Enter');
    check('...with text selected nothing typed is deleted', r.value === 'A, B', r.value);
    ev = key(env, r, 'Enter', { shiftKey: true });
    check('Shift+Enter is left to REDCap', !ev.defaultPrevented && env.saves === 1);
    ev = key(env, r, 'Enter', { isComposing: true });
    check('Enter that ends an input-method composition is left alone', !ev.defaultPrevented && env.saves === 2);
    ev = key(env, env.inputs.sid, 'Enter');
    check('Enter in a single-value field still saves as before', !ev.defaultPrevented && env.saves === 3);
    r.readOnly = true;
    r.value = env.id(1);
    ev = key(env, r, 'Enter');
    check('Enter in a pooled box that cannot be written is left to REDCap', !ev.defaultPrevented && r.value === env.id(1) && env.saves === 4);
  }
  {
    const env = rackEnv({ boot: { scanFields: { rack: { mode: 'multiple' } } } });
    check('a pooled field the server gave no separator gets no button', env.button('rack') === null);
    env.inputs.rack.value = 'X';
    const ev = key(env, env.inputs.rack, 'Enter');
    check('...and its Enter is left to REDCap', !ev.defaultPrevented && env.saves === 1);
  }
  {
    /* P3-5: Enter is the server's call per field (enterFields), not the camera button's */
    const env = rackEnv({ boot: { config: { scanFields: undefined, scanner: undefined, enterFields: { rack: ', ' } } } });
    check('no camera button (scan off, project or system setting): no button on the pooled field', env.button('rack') === null);
    env.inputs.rack.value = 'A';
    const ev = key(env, env.inputs.rack, 'Enter');
    check('...and Enter still adds the separator there', env.inputs.rack.value === 'A, ' && ev.defaultPrevented && !env.saves, env.inputs.rack.value);
  }
  {
    const env = rackEnv({ boot: { insecure: true, config: { enterFields: { rack: '; ' } } } });
    check('a plain http page: no camera button', env.button('rack') === null);
    env.inputs.rack.value = 'A';
    key(env, env.inputs.rack, 'Enter');
    check('...and Enter adds the separator the server chose', env.inputs.rack.value === 'A; ', env.inputs.rack.value);
  }
  {
    const env = rackEnv({ boot: { scanFields: { rack: { mode: 'multiple', separator: ', ' } } } });
    check('a camera button without enterFields ("enter":"save"): the button shows', env.button('rack') !== null);
    env.inputs.rack.value = 'A';
    const ev = key(env, env.inputs.rack, 'Enter');
    check('...and Enter saves the form, as REDCap has it', !ev.defaultPrevented && env.inputs.rack.value === 'A' && env.saves === 1);
  }
  for (const [label, ef] of [['a list', ['rack']], ['a separator that is not text', { rack: 1 }], ['an empty separator', { rack: '' }],
                             ['a field not on the page', { gone: ', ' }]]) {
    const env = rackEnv({ boot: { config: { scanFields: undefined, scanner: undefined, enterFields: ef } } });
    env.inputs.rack.value = 'A';
    const ev = key(env, env.inputs.rack, 'Enter');
    check('enterFields as ' + label + ': Enter is left to REDCap', !ev.defaultPrevented && env.inputs.rack.value === 'A' && env.saves === 1);
  }
  // ---- SR-32: a wrong "scan" or "enter" is a warning under the field, not an error ------------------------------------------
  {
    const said = ['"scan" must be true, false, "single" or "multiple" (true and false unquoted). The field shows no scan button until this is fixed; its checks run as usual.'];
    const env = boot({ fields: [{ name: 'sid', label: 'Specimen ID', note: 'From the tube label' }, { name: 'other', label: 'Other', note: 'Optional' }],
      scanFields: { other: { mode: 'single' } }, config: { scanWarnings: { sid: said, other: ['"enter" applies to pooled fields only.'], gone: said } } });
    const sid = env.inputs.sid;
    const line = env.all.find((e) => e.id && /-scanwarn$/.test(e.id) && e.parentNode === sid.parentNode);
    check('SR-32: the field gets an amber warning line, not the red configuration error',
      !!line && /configuration warning/.test(line.textContent) && line.textContent.indexOf(said[0]) >= 0 && /#fff8e6/.test(line.style.cssText) && !/#fbeceb/.test(line.style.cssText),
      line && line.textContent);
    check('...the box names it in its description', (sid.getAttribute('aria-describedby') || '').split(' ').indexOf(line && line.id) >= 0, sid.getAttribute('aria-describedby'));
    check('...it sits right after the box, before the field note', sid.parentNode.children.indexOf(line) === sid.parentNode.children.indexOf(sid) + 1
      && sid.parentNode.children.indexOf(line) < sid.parentNode.children.findIndex((e) => e.className === 'note'));
    check('...and the field has no camera button', env.button('sid') === null);
    const o = env.inputs.other, kids = o.parentNode.children;
    const oline = kids.find((e) => /-scanwarn$/.test(e.id || ''));
    check('a warning beside a camera button goes after the button and its hint, before the field note',
      !!oline && kids.indexOf(oline) > kids.indexOf(env.button('other')) && kids.indexOf(oline) < kids.findIndex((e) => e.className === 'note'), kids.map((k) => k.className || k.tagName));
    check('a warning for a field not on the page shows nothing and breaks nothing', env.all.filter((e) => /-scanwarn$/.test(e.id || '') && e.parentNode).length === 2);
  }
  {
    const env = boot({ config: { context: 'survey', scanWarnings: { sid: ['x'] } } });
    check('SR-32: a survey shows no warning (the server sends none either)', !env.all.some((e) => /-scanwarn$/.test(e.id || '')));
  }
  {
    const env = boot({ config: { scanFields: undefined, scanner: undefined, scanWarnings: { sid: ['"enter" must be "separator" or "save".'] } } });
    check('SR-32: a warning shows on a page with no camera button at all', env.all.some((e) => /-scanwarn$/.test(e.id || '') && e.parentNode));
  }
  {
    const env = boot({ scanFields: { sid: { mode: 'single' } } });
    const ev = key(env, env.inputs.sid, 'Enter');
    check('a page with no pooled scan field listens to no Enter key', !ev.defaultPrevented && !(env.win._handlers.keydown || []).length);
  }
  {
    const env = boot();
    env.press();
    await until(() => env.NS.scanner);
    const a = env.NS.scanner.appended;
    check('appended: into an empty field, the code alone', a('', 'X', ', ') === 'X');
    check('appended: after a value, one separator', a('A', 'X', ', ') === 'A, X');
    check('appended: a separator left at the end is not doubled', a('A, ', 'X', ', ') === 'A, X' && a('A,', 'X', ', ') === 'A, X' && a('A ,  ', 'X', ', ') === 'A, X');
    check('appended: a line break between codes in a Notes field', a('A\n', 'X', '\n') === 'A\nX' && a('A', 'X', '\n') === 'A\nX');
    check('appended: a field of separators only is empty', a(' , ', 'X', ', ') === 'X');
    env.btn('Close').fire('click');
  }
  // ---- 15) every code in view at once (multiple mode) -------------------------------------------------------------------
  {
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const at = (k, x, y, format) => ({ text: env.id(k), format: format || 'QRCode', x, y, w: 40, h: 40 });
    /* four tubes in two rows, the reader's order shuffled, one of them twice */
    env.scene = [at(3, 300, 100), at(1, 100, 108), at(2, 200, 95), at(4, 100, 200), at(1, 100, 108)];
    await until(() => env.members().length === 4);
    check('a frame with four codes adds all four, row by row, left to right', env.inputs.rack.value === [1, 2, 3, 4].map(env.id).join(', '), env.inputs.rack.value);
    check('...with one write: REDCap hears one input and one change', env.events.filter((e) => e === 'rack:input').length === 1 && env.events.filter((e) => e === 'rack:change').length === 1, env.events);
    check('...a code twice in the frame goes in once', env.members().filter((m) => m === env.id(1)).length === 1);
    check('...the status names them', /^Read 4 codes: /.test(env.status()) && env.status().indexOf(env.id(4)) >= 0, env.status());
    check('...the list shows each, the last of the row order on top', env.items().length === 4 && env.items()[0].textContent === env.id(4));
    check('...the reader is asked for up to 255 codes a frame', env.maxAsked.length > 0 && env.maxAsked.every((m) => m === 255), env.maxAsked.slice(0, 3));
    env.btn('Undo last').fire('click');
    check('Undo last after a frame of four takes out the last one only', env.inputs.rack.value === [1, 2, 3].map(env.id).join(', '), env.inputs.rack.value);
    /* a frame with a code already there and a new one */
    later();
    env.scene = [at(1, 100, 100), at(5, 200, 100)];
    await until(() => env.inputs.rack.value.indexOf(env.id(5)) >= 0);
    check('a frame with one new code and one already there adds the new one and says so',
      /^Read RK|^Read TB/.test(env.status()) && /1 was in the field already/.test(env.status()), env.status());
    /* a 1D code beside a QR code: the QR code at once, the 1D one on the next frame */
    later();
    env.scene = [at(6, 100, 300), at(7, 200, 300, 'Code39')];
    await until(() => env.inputs.rack.value.indexOf(env.id(7)) >= 0);
    const v = env.inputs.rack.value;
    check('a Code 39 label beside a QR code goes in a frame later, after it', v.indexOf(env.id(6)) >= 0 && v.indexOf(env.id(6)) < v.indexOf(env.id(7)), v);
    env.btn('Done').fire('click');
  }
  {
    /* another script on the page puts the old value back on every input event */
    const env = rackEnv({ value: '' });
    env.inputs.rack.addEventListener('input', () => { env.inputs.rack.value = ''; });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const buzzes = env.vibrations;
    env.scene = [{ text: env.id(1), format: 'QRCode', x: 100, y: 100, w: 40, h: 40 }];
    await until(() => /cannot be changed now/.test(env.status() || ''));
    check('a write the page undoes is reported, not listed as added', env.inputs.rack.value === '' && env.items().length === 0, env.status());
    check('...with no buzz and Undo last still off', env.vibrations === buzzes && env.btn('Undo last').disabled === true);
    env.btn('Done').fire('click');
  }
  {
    /* more codes in view than the field expects */
    const env = rackEnv({ rule: { expectedIds: 3 } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [1, 2, 3, 4, 5].map((k) => ({ text: env.id(k), format: 'DataMatrix', x: k * 100, y: 50, w: 30, h: 30 }));
    await until(() => /none was added/.test(env.status() || ''));
    /* review P3W-2: which three is not knowable (the next rack's tubes may be among them) */
    check('five codes in view, three expected: none goes in, and the dialog says to move closer', env.inputs.rack.value === ''
      && env.status() === '5 new codes are in view, but this field takes 3 more, so none was added. Move closer, so that only the codes for this field are in view.'
      && env.tracks.every((t) => !t.stopped), env.status());
    const d0 = env.decodes.length;
    await until(() => env.decodes.length >= d0 + 4);
    check('...and keeps saying so while the five stay in view', env.inputs.rack.value === '' && /none was added/.test(env.status()));
    env.scene = [1, 2, 3].map((k) => ({ text: env.id(k), format: 'DataMatrix', x: k * 100, y: 50, w: 30, h: 30 }));
    await until(() => /camera is off/.test(env.status() || ''));
    check('...once only three are in view they go in at once, though they never left the picture, and the camera stops',
      env.inputs.rack.value === [1, 2, 3].map(env.id).join(', ') && env.tracks.every((t) => t.stopped), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* a webcam: its picture is mirrored on screen, but a rack's order is the one on its label side */
    const env = rackEnv({ boot: { settings: { deviceId: 'cam', facingMode: 'user' } } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [1, 2, 3].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 50, w: 30, h: 30 }));
    await until(() => env.members().length === 3);
    check('a webcam (mirrored on screen) still adds a row left to right as the labels face the camera', env.inputs.rack.value === [1, 2, 3].map(env.id).join(', '), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* a photo of several tubes */
    const env = rackEnv({ boot: { cameraError: 'NotAllowedError' } });
    env.press('rack');
    await until(() => /refused/.test(env.status() || ''));
    await until(() => env.inits >= 1);
    await sleep(5);
    env.scene = [2, 1].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 50, w: 30, h: 30 }));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_3.jpg' }];
    fileInput.fire('change');
    await until(() => env.members().length === 2);
    check('a photo of several tubes adds every code in it, in reading order', env.inputs.rack.value === [1, 2].map(env.id).join(', '), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* a field that holds its expectedIds already when the dialog opens */
    const env = rackEnv({ rule: { expectedIds: 2 } });
    env.inputs.rack.value = [1, 2].map(env.id).join(', ');
    env.press('rack');
    await until(() => /every ID it expects already/.test(env.status() || ''));
    check('a field full when the dialog opens: the camera goes off at once and the dialog says why',
      /2 of 2 IDs in this field/.test(env.status()) && env.tracks.length > 0 && env.tracks.every((t) => t.stopped), env.status());
    env.typeBox().value = env.id(3);
    env.btn('Add').fire('click');
    check('...a code typed by hand still goes in', env.inputs.rack.value === [1, 2, 3].map(env.id).join(', '), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* a photo when the field is full already */
    const env = rackEnv({ rule: { expectedIds: 1 }, boot: { cameraError: 'NotAllowedError' } });
    env.inputs.rack.value = env.id(1);
    env.press('rack');
    await until(() => /refused/.test(env.status() || ''));
    await until(() => env.inits >= 1);
    await sleep(5);
    env.scene = [2, 3].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 50, w: 30, h: 30 }));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_4.jpg' }];
    fileInput.fire('change');
    await until(() => /not added/.test(env.status() || ''));
    check('a photo when the field is full adds nothing and says why, instead of "Reading the photo…"',
      env.inputs.rack.value === env.id(1) && /^2 more codes were not added: the field has every ID it expects\.$/.test(env.status()), env.status());
    env.btn('Done').fire('click');
  }
  {
    /* single mode asks for a few codes, to know whether more than one is in the aiming frame (review SR-1) */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [{ text: 'FC1-0589C', format: 'QRCode' }, { text: 'FC3-0179J', format: 'QRCode' }];
    await until(() => /2 IDs are inside the frame/.test(env.status() || ''));
    check('single mode asks the reader for every code a frame (255), so the aimed one is among them in a rack (review P3W-5)', env.maxAsked.length > 0 && env.maxAsked.every((m) => m === 255), env.maxAsked.slice(0, 3));
    const picks = env.find(env.dialog(), (x) => /uvcam-pick\b/.test(x.className));
    check('...two different codes the reader gave no place for: nothing goes in, they are offered in the list only (review U-4)',
      env.inputs.sid.value === '' && env.dialog() !== null && picks.length === 0 && env.btn('FC1-0589C, QR code') && env.btn('FC3-0179J, QR code'), env.status());
    env.btn('Back to the camera').fire('click');
    const d0 = env.decodes.length;
    await until(() => /Move closer/.test(env.status() || '') && env.decodes.length >= d0 + 4);
    check('...Back to the camera: the same two are not offered again while they stay in view, the dialog says to move closer',
      env.inputs.sid.value === '' && /Move closer/.test(env.status() || '') && !env.btn('FC1-0589C, QR code'), env.status());
    env.scene = [{ text: 'FC1-0589C', format: 'QRCode' }, { text: 'FC1-0589C', format: 'DataMatrix' }];
    await until(() => !env.dialog());
    check('...the same ID twice (a QR code and a Data Matrix on one label) is one code, and goes in', env.inputs.sid.value === 'FC1-0589C');
  }
  Date.now = realNow;

  // ---- 16) review 2026-12-04 (reports/scan-review-2026-12-04.md): each fix, with the case that showed the defect ----------
  const TWO_CAMS = [{ kind: 'videoinput', deviceId: 'cam-back' }, { kind: 'videoinput', deviceId: 'cam-front' }];
  const photoOnly = (img) => (img.draw && img.draw.length === 5);    /* a photo's whole picture, not a camera frame */
  {
    /* SR-1: a rack, the aimed Data Matrix in the middle, the next tube's QR code in a corner */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const stage = env.find(env.dialog(), (x) => /uvcam-stage/.test(x.className))[0];
    stage.clientWidth = 560; stage.clientHeight = 340;
    env.decodes.length = 0;
    await until(() => env.decodes.some((im) => im.draw && im.draw[3] === 1280) && env.decodes.some((im) => im.draw && im.draw[3] === 640));
    const whole = env.decodes.find((im) => im.draw && im.draw[3] === 1280), centre = env.decodes.find((im) => im.draw && im.draw[3] === 640);
    const s = Math.max(560 / 1280, 340 / 720), hx = 0.32 * 560 / s, hy = 0.28 * 340 / s;
    check('the frame handed over says where the aiming frame lies in it (object-fit: cover of a 560x340 box)',
      whole.aim && Math.abs(whole.aim.x0 - (640 - hx)) < 0.01 && Math.abs(whole.aim.x1 - (640 + hx)) < 0.01
      && Math.abs(whole.aim.y0 - (360 - hy)) < 0.01 && Math.abs(whole.aim.y1 - (360 + hy)) < 0.01, whole.aim);
    check('...the centre look lies inside the aiming frame whole', centre.aim && centre.aim.x0 === 0 && centre.aim.x1 === 1280 && centre.aim.y0 === 0 && centre.aim.y1 === 720, centre.aim);
    env.scene = (img) => (img.draw[3] === 1280
      ? [{ text: 'FC1-0589C', format: 'QRCode', x: 620, y: 350, w: 80, h: 80 }, { text: 'FC3-0179J', format: 'DataMatrix', x: 700, y: 380, w: 60, h: 60 }] : []);
    await until(() => /2 IDs are inside the frame/.test(env.status() || ''));
    check('two different codes inside the aiming frame: nothing goes in, the person chooses (review SR-1, U-4)', env.inputs.sid.value === '' && env.dialog() !== null);
    env.btn('Back to the camera').fire('click');
    env.scene = (img) => (img.draw[3] === 1280
      ? [{ text: 'FC1-0589C', format: 'QRCode', x: 100, y: 80, w: 80, h: 80 }, { text: 'FC3-0179J', format: 'DataMatrix', x: 640, y: 360, w: 60, h: 60 }]
      : [{ text: 'FC3-0179J', format: 'DataMatrix', x: 640, y: 360, w: 120, h: 120 }]);
    await until(() => !env.dialog());
    check('...the next tube\'s QR code outside the aiming frame is passed over, the aimed Data Matrix goes in', env.inputs.sid.value === 'FC3-0179J', env.inputs.sid.value);
  }
  {
    /* P3-2: multiple mode takes every code the screen shows, not the frame's edges the picture box cuts off */
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const stage = env.find(env.dialog(), (x) => /uvcam-stage/.test(x.className))[0];
    stage.clientWidth = 300; stage.clientHeight = 340;          /* a phone held upright: the frame's sides are off screen */
    env.decodes.length = 0;
    await until(() => env.decodes.some((im) => im.draw && im.draw[3] === 1280));
    const whole = env.decodes.find((im) => im.draw && im.draw[3] === 1280);
    const s = Math.max(300 / 1280, 340 / 720), hv = 0.5 * 300 / s;
    check('the frame handed over says which part the screen shows', whole.view && Math.abs(whole.view.x0 - (640 - hv)) < 0.01 && Math.abs(whole.view.x1 - (640 + hv)) < 0.01
      && whole.view.y0 === 0 && whole.view.y1 === 720, whole.view);
    env.scene = (img) => (img.draw[3] === 1280
      ? [{ text: env.id(1), format: 'QRCode', x: 100, y: 360, w: 40, h: 40 }, { text: env.id(2), format: 'QRCode', x: 600, y: 360, w: 40, h: 40 }, { text: env.id(3), format: 'QRCode', x: 700, y: 360, w: 40, h: 40 }]
      : []);
    await until(() => env.members().length === 2);
    await sleep(200);
    check('multiple mode: the codes on screen go in, a tube off the screen\'s edge does not (P3-2)', env.inputs.rack.value === [2, 3].map(env.id).join(', '), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* SR-1, photo: two different codes in a photo of one field */
    const env = boot({ cameraError: 'NotAllowedError' });
    env.press();
    await until(() => /refused/.test(env.status() || '') && env.inits >= 1);
    await sleep(5);
    env.scene = (img) => (photoOnly(img) ? [{ text: 'FC1-0589C', format: 'QRCode' }, { text: 'FC3-0179J', format: 'QRCode' }] : null);
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_rack.jpg' }];
    fileInput.fire('change');
    await until(() => /The photo holds 2 IDs/.test(env.status() || ''));
    check('a photo with two different IDs, single mode: nothing goes in yet, both are offered in a list (review U-4)', env.inputs.sid.value === '' && env.dialog() !== null
      && env.btn('FC1-0589C, QR code') && env.btn('FC3-0179J, QR code') && env.focused === env.btn('FC1-0589C, QR code'), env.status());
    check('...with nothing drawn on a picture (a photo is not on the screen)', env.find(env.dialog(), (x) => /uvcam-pick\b/.test(x.className)).length === 0);
    env.btn('FC3-0179J, QR code').fire('click');
    await until(() => !env.dialog());
    check('...the one chosen goes in, and the dialog closes', env.inputs.sid.value === 'FC3-0179J', env.inputs.sid.value);
  }
  {
    /* SR-2, SR-25, SR-28: what clean() keeps */
    const env = boot();
    env.press();
    await until(() => env.NS.scanner);
    const c = env.NS.scanner.clean;
    check('clean: every dash the check reads as "-" becomes "-"', c('A‐‑‒–—―−B', {}).text === 'A-------B');
    check('clean: a byte order mark, zero-width and direction characters, the soft hyphen and C1 controls go',
      c('﻿A​B‎‮C⁦D­E\u0081F', {}).text === 'ABCDEF', c('﻿A​B‎‮C⁦D­E\u0081F', {}));
    check('clean: a no-break space and the other spaces become a space, trimmed at the ends', c(' A B　', {}).text === 'A B');
    check('clean: U+2028, U+2029 and NEL are line breaks: refused in a Text box, one LF in a Notes field',
      !!c('A B', { textarea: false }).why && c('A B', { textarea: true }).text === 'A\nB' && c('A\u0085B', { textarea: true }).text === 'A\nB');
    check('clean: "<" or ">" is refused (review SR-28)', /"<" or ">"/.test(c('FC1-0589<b>C</b>', {}).why || '') && !!c('a>b', {}).why);
    check('clean: a code longer than the box\'s maxlength is refused, naming the limit (review SR-25)',
      /9 characters; this box takes at most 5/.test(c('FC1-0589C', { maxLength: 5 }).why || '') && c('FC1-0589C', { maxLength: 9 }).text === 'FC1-0589C');
    check('clean: in multiple mode the length is the whole field\'s, checked as a code is added', c('FC1-0589C', { maxLength: 5, mode: 'multiple' }).text === 'FC1-0589C');
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ fields: [{ name: 'sid', maxLength: 5, label: 'Specimen ID' }] });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => /at most 5/.test(env.status() || ''));
    check('a box with maxlength 5 (@CHARLIMIT): a 9-character code is refused, the box untouched', env.inputs.sid.value === '' && env.dialog() !== null);
    env.btn('Close').fire('click');
  }
  {
    const env = rackEnv({ boot: { fields: [{ name: 'rack', label: 'Rack', maxLength: 19 }] } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: env.id(1), format: 'QRCode' };
    await until(() => env.inputs.rack.value === env.id(1));
    env.scene = { text: env.id(2), format: 'QRCode' };
    await until(() => /limit of 19 characters/.test(env.status() || ''));
    check('multiple mode: a code that would take the field past its maxlength is not added, and the dialog says so',
      env.inputs.rack.value === env.id(1), env.status());
    env.btn('Done').fire('click');
  }
  /* REDCap 17: @CHARLIMIT is a counter, the box has no maxlength; the server
     sends the limit as config.charLimits (live test 2026-12-08, check 13) */
  {
    const env = boot({ config: { charLimits: { sid: 5 } } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => /at most 5/.test(env.status() || ''));
    check('charLimits 5 on a box with no maxlength: a 9-character code is refused, the box untouched', env.inputs.sid.value === '' && env.dialog() !== null);
    env.btn('Close').fire('click');
  }
  for (const [label, f, limits, max] of [
    ['maxlength 30, charLimits 5: the smaller, 5, counts', { maxLength: 30 }, { sid: 5 }, 5],
    ['maxlength 5, charLimits 30: the smaller, 5, counts', { maxLength: 5 }, { sid: 30 }, 5],
    ['charLimits for another field: this box has no limit', {}, { other: 3 }, 0],
  ]) {
    const env = boot({ fields: [Object.assign({ name: 'sid', label: 'Specimen ID' }, f)], config: { charLimits: limits } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => (max ? new RegExp('at most ' + max).test(env.status() || '') : env.inputs.sid.value !== ''));
    check(label, max ? env.inputs.sid.value === '' : env.inputs.sid.value === 'FC1-0589C', [env.inputs.sid.value, env.status()]);
    if (env.dialog()) env.btn('Close').fire('click');
  }
  for (const bad of ['5', 0, -5, 5.5, null, [5], { n: 5 }, true]) {
    const env = boot({ config: { charLimits: { sid: bad } } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => env.inputs.sid.value !== '' || /at most/.test(env.status() || ''));
    check('charLimits ' + JSON.stringify(bad) + ' is not a limit: the code goes in', env.inputs.sid.value === 'FC1-0589C', [env.inputs.sid.value, env.status()]);
    if (env.dialog()) env.btn('Close').fire('click');
  }
  for (const bad of [[{ sid: 5 }], 'sid', 5]) {
    const env = boot({ config: { charLimits: bad } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => env.inputs.sid.value !== '' || /at most/.test(env.status() || ''));
    check('charLimits as ' + JSON.stringify(bad) + ' (not an object of fields) is ignored', env.inputs.sid.value === 'FC1-0589C', env.status());
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    const env = rackEnv({ boot: { config: { charLimits: { rack: 19 } } } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: env.id(1), format: 'QRCode' };
    await until(() => env.inputs.rack.value === env.id(1));
    env.scene = { text: env.id(2), format: 'QRCode' };
    await until(() => /limit of 19 characters/.test(env.status() || ''));
    check('multiple mode, charLimits 19 and no maxlength: the second code is not added, and the dialog says so',
      env.inputs.rack.value === env.id(1), env.status());
    env.btn('Done').fire('click');
  }
  {
    const env = rackEnv({ boot: { config: { enterFields: { rack: ', ' }, charLimits: { rack: 10 } } } });
    const r = env.inputs.rack;
    r.value = env.id(1);
    r.selectionStart = r.selectionEnd = r.value.length;
    const ev = key(env, r, 'Enter');
    check('Enter with charLimits 10 and no maxlength: no separator past the limit, and no save', r.value === env.id(1) && ev.defaultPrevented && !env.saves, r.value);
    r.value = env.id(1).slice(0, 7);
    r.selectionStart = r.selectionEnd = r.value.length;
    key(env, r, 'Enter');
    check('...a separator that fits still goes in', r.value === env.id(1).slice(0, 7) + ', ', r.value);
  }
  {
    const env = rackEnv({ boot: { config: { enterFields: { rack: ', ' }, charLimits: { rack: 11 } } } });
    const r = env.inputs.rack;
    r.value = env.id(1);
    r.selectionStart = r.selectionEnd = r.value.length;
    key(env, r, 'Enter');
    r.fire('blur');
    r.selectionStart = r.selectionEnd = r.value.length;
    const ev = key(env, r, 'T');
    check('P3W-6 with charLimits 11: the separator is not put back when it and the key would pass the limit', r.value === env.id(1) && !ev.defaultPrevented, r.value);
  }
  {
    /* SR-3: Android hands "Use a photo instead" to the camera app, which hides the page */
    const env = boot({ touch: true, pointer: 'coarse' });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    env.btn('Use a photo instead').fire('click');
    env.doc.visibilityState = 'hidden'; env.doc.fire('visibilitychange');
    await sleep(5);
    check('the photo picker hides the page: the camera stops, the dialog stays for the photo (review SR-3)', env.dialog() !== null && env.tracks[0].stopped);
    env.doc.visibilityState = 'visible'; env.doc.fire('visibilitychange');
    await until(() => env.gum.length === 2);
    check('...the page shows again: the camera opens again', env.gum.length === 2);
    env.scene = (img) => (photoOnly(img) ? { text: 'FC3-0179J', format: 'DataMatrix' } : null);
    fileInput.files = [{ name: 'IMG_9.jpg' }];
    fileInput.fire('change');
    await until(() => !env.dialog());
    check('...and the photo that comes back fills the field, every camera stopped', env.inputs.sid.value === 'FC3-0179J' && env.tracks.every((t) => t.stopped), env.inputs.sid.value);
    check('...focus goes back into the box on a phone too (review SR-18: the user kept the plan\'s rule)', env.focused === env.inputs.sid);
  }
  {
    const env = boot({ touch: true });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    env.btn('Use a photo instead').fire('click');
    fileInput.fire('cancel');
    env.doc.visibilityState = 'hidden'; env.doc.fire('visibilitychange');
    await sleep(5);
    check('a photo picker the person cancelled: a hidden page closes the dialog as before', !env.dialog() && env.tracks[0].stopped);
  }
  {
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.doc.fire('visibilitychange');                 /* the page is still visible */
    check('a visibilitychange to visible leaves the dialog and the camera alone', env.dialog() !== null && !env.tracks[0].stopped);
    env.btn('Close').fire('click');
  }
  {
    /* SR-4: two presses on Switch camera, the first answered last */
    const env = boot({ devices: TWO_CAMS, gumDelay: (k) => (k === 2 ? 60 : k === 3 ? 20 : 0) });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const sw = env.btn('Switch camera');
    await until(() => sw.hidden === false);
    sw.fire('click');
    check('Switch camera is off while its request is on its way', sw.disabled === true);
    sw.fire('click');                                  /* as a click the fake page lets through */
    await until(() => env.tracks.length === 3);
    await sleep(90);
    const live = env.tracks.filter((t) => !t.stopped);
    check('two presses on Switch camera: one camera runs, the answer to the older request is stopped (review SR-4)',
      live.length === 1 && live[0] === env.tracks[2], env.tracks.map((t) => t.stopped));
    check('...Switch camera is on again', sw.disabled === false);
    env.btn('Close').fire('click');
    check('...and Close leaves no camera running', env.tracks.every((t) => t.stopped));
  }
  {
    /* SR-5: two buttons pressed before the scripts load */
    const env = boot({ fields: [{ name: 'a1', label: 'A' }, { name: 'b1', label: 'B' }], scanFields: { a1: { mode: 'single' }, b1: { mode: 'single' } } });
    env.press('a1');
    env.press('b1');
    check('a second field\'s button pressed while the first loads asks for no second camera (review SR-5)', env.gum.length === 1);
    await until(() => env.dialog());
    await sleep(20);
    const open = env.all.filter((e) => /(^| )uvcam( |$)/.test(e.className) && e.parentNode);
    check('...one dialog, for the first field', open.length === 1 && /into A$/.test(env.find(open[0], (x) => x.tagName === 'H2')[0].textContent));
    env.btn('Close').fire('click');
    env.press('b1');
    await until(() => env.dialog());
    check('...once it closes, the other button opens its own', /into B$/.test(env.find(env.dialog(), (x) => x.tagName === 'H2')[0].textContent));
    env.btn('Close').fire('click');
  }
  {
    /* SR-6: the decode size */
    const env = boot({ videoSize: [1920, 1080] });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.draws.length = 0;
    await until(() => env.draws.length >= 4);
    const whole = env.draws.find((a) => a[3] === 1920), centre = env.draws.find((a) => a[3] === 960);
    check('a 1920x1080 camera: the whole frame goes to the decoder at 1280x720 (review SR-6)', whole && whole[7] === 1280 && whole[8] === 720, whole && whole.slice(1));
    check('...and the centre look (960x540) is enlarged to 1280x720, no more', centre && centre[7] === 1280 && centre[8] === 720, centre && centre.slice(1));
    env.btn('Close').fire('click');
  }
  {
    /* SR-7: WebAssembly refused, as the reader reports it */
    let made = 0;
    const W = (env0) => class {
      constructor() { made++; env0.workers.push(this); }
      postMessage(m) {
        if (m.type === 'init') setTimeout(() => this.onmessage({ data: { type: 'failed', error: { name: 'RuntimeError',
          message: "Aborted(CompileError: WebAssembly.instantiate(): Refused to compile or instantiate WebAssembly module because 'unsafe-eval' is not an allowed source of script)" } } }), 1);
      }
      terminate() {}
    };
    const env = boot({ worker: W, realDecoderPath: true });
    env.press();
    await until(() => /not available on this server/.test(env.status() || ''));
    check('WebAssembly refused as "RuntimeError: Aborted(CompileError ...)": no second download in the page (review SR-7)',
      !env.scripts.some((s) => s.src === ASSETS.worker), env.scripts.map((s) => s.src));
    env.btn('Close').fire('click');
    env.press();
    await until(() => env.dialog() && /not available on this server/.test(env.status() || ''));
    check('...and a second press starts no new worker: the page remembers for the visit', made === 1 && !env.scripts.some((s) => s.src === ASSETS.worker), made);
    env.btn('Close').fire('click');
  }
  {
    /* SR-8: a weak link; the worker runs, the reader takes too long to arrive */
    const W = (env0) => class {
      constructor() { env0.workers.push(this); }
      postMessage(m) { if (m.type === 'init') setTimeout(() => this.onmessage({ data: { type: 'alive' } }), 1); }
      terminate() { this.ended = true; }
    };
    const env = boot({ worker: W, realDecoderPath: true, timing: { workerStart: 50, workerReady: 150 } });
    env.press();
    await until(() => /did not load/.test(env.status() || ''), 2000);
    check('a worker that runs but whose reader does not arrive in time: no second download in the page, a plain message (review SR-8)',
      /Check the connection/.test(env.status() || '') && !env.scripts.some((s) => s.src === ASSETS.worker) && env.workers[0].ended, env.status());
    env.btn('Close').fire('click');
  }
  {
    const W = (env0) => class { constructor() { env0.workers.push(this); } postMessage() {} terminate() { this.ended = true; } };
    const env = boot({ worker: W, realDecoderPath: true, timing: { workerStart: 50 } });
    env.press();
    await until(() => env.scripts.some((s) => s.src === ASSETS.worker), 2000);
    check('a worker that says nothing within the start limit is ended, and the page loads the reader itself', env.workers[0].ended && env.scripts.some((s) => s.src === ASSETS.worker));
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    /* the default limits wait for a worker that takes its time (mutant S9) */
    const W = (env0) => class {
      constructor() { env0.workers.push(this); }
      postMessage(m) {
        if (m.type === 'init') { setTimeout(() => this.onmessage({ data: { type: 'alive' } }), 30); setTimeout(() => this.onmessage({ data: { type: 'ready' } }), 80); }
        if (m.type === 'decode') setTimeout(() => this.onmessage({ data: { type: 'result', id: m.id, results: env0.scene ? [env0.scene] : [] } }), 1);
      }
      terminate() { this.ended = true; }
    };
    const env = boot({ worker: W });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    await new Promise((r) => setTimeout(r, 400));
    check('frames the worker reads as an empty list keep "Point the camera" (review P3-6: [] is not a code with no text)',
      /Point the camera/.test(env.status() || '') && env.inputs.sid.value === '' && env.dialog() !== null, env.status());
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('a worker alive after 30 ms and ready after 80 ms is the one used', env.inputs.sid.value === 'FC1-0589C' && !env.workers[0].ended && !env.inits);
  }
  {
    /* SR-10: a refused code held in view, and a box locked while the dialog is open */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const st = env.find(env.dialog(), (x) => /uvcam-status/.test(x.className))[0];
    let writes = 0, text = st.textContent;
    Object.defineProperty(st, 'textContent', { get: () => text, set: (v) => { writes++; text = v; } });
    env.scene = { text: 'AB\ncd', format: 'QRCode' };
    const d0 = env.decodes.length;
    await until(() => env.decodes.length >= d0 + 10);
    check('a refused code held in view: the status line is written once, not on every frame (review SR-10)', writes === 1 && /line break/.test(text), writes);
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    env.inputs.sid.readOnly = true;                    /* the write-once lock, or another script */
    await until(() => /cannot be changed now/.test(text));
    const d1 = env.decodes.length;
    await sleep(250);
    check('a box locked while the dialog is open: nothing goes in, the camera stops, and no frame is read after',
      env.inputs.sid.value === '' && env.tracks[0].stopped && env.decodes.length === d1, [env.decodes.length, d1]);
    env.btn('Close').fire('click');
  }
  {
    /* the box locked during the decode of the frame that holds the code */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = () => { env.inputs.sid.readOnly = true; return { text: 'FC1-0589C', format: 'QRCode' }; };
    await until(() => /cannot be changed now/.test(env.status() || ''));
    check('a box locked while its frame was being read: the code is not written', env.inputs.sid.value === '');
    env.btn('Close').fire('click');
  }
  {
    /* SR-11: the page is hidden while the scripts load */
    const env = boot();
    env.press();
    env.doc.visibilityState = 'hidden';
    env.doc.fire('visibilitychange');
    await until(() => env.button().getAttribute('aria-busy') === null, 2000);
    await sleep(20);
    check('a page hidden while the scripts load gets no dialog, and the camera asked for in the press stops (review SR-11)',
      !env.dialog() && env.tracks.length === 1 && env.tracks[0].stopped);
  }
  {
    /* SR-13: a worker that stops answering after it started */
    const W = (env0) => class {
      constructor() { env0.workers.push(this); }
      postMessage(m) { if (m.type === 'init') setTimeout(() => this.onmessage({ data: { type: 'ready' } }), 1); }
      terminate() { this.ended = true; }
    };
    const env = boot({ worker: W, timing: { decode: 100 } });
    env.press();
    await until(() => /stopped answering/.test(env.status() || ''), 2000);
    check('a worker that stops answering: the dialog says so, and the worker is ended (review SR-13)', env.workers[0].ended, env.status());
    env.btn('Close').fire('click');
    env.press();
    await until(() => env.workers.length === 2, 2000);
    check('...the next press starts a new worker', env.workers.length === 2);
    env.btn('Close').fire('click');
  }
  {
    /* SR-14: the dialog throws as it opens */
    const env = boot();
    env.press();
    await until(() => env.dialog());
    env.btn('Close').fire('click');
    env.NS.scanner.open = () => { throw new Error('showModal refused'); };
    env.press();
    await until(() => env.button().getAttribute('aria-busy') === null);
    await sleep(10);
    const note = env.inputs.sid.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('a dialog that throws as it opens: the button is free, the camera asked for stops, the line says to type the code (review SR-14)',
      env.tracks.length === 2 && env.tracks[1].stopped && note && /could not start/.test(note.textContent));
    env.press();
    check('...and a later press is not held up', env.gum.length === 3);
    await until(() => env.button().getAttribute('aria-busy') === null);
  }
  {
    /* SR-15: the shortcut in the box's description */
    const env = boot({ fields: [{ name: 'sid', label: 'Specimen ID', describedBy: 'qrid-msg-sid' }] });
    const hint = env.find(env.doc.body, (x) => /uv-scan-hint/.test(x.className))[0];
    check('the box\'s description gains a sentence naming the shortcut, beside its own line (review SR-15)',
      hint && hint.textContent === 'Alt+Down Arrow opens the camera scanner.' && env.inputs.sid.getAttribute('aria-describedby') === 'qrid-msg-sid ' + hint.id,
      env.inputs.sid.getAttribute('aria-describedby'));
    env.inputs.sid.readOnly = true;
    env.win.fire('load');
    check('...a read-only box (no button) names no shortcut', env.inputs.sid.getAttribute('aria-describedby') === 'qrid-msg-sid' && env.inputs.sid.getAttribute('aria-keyshortcuts') === null);
    env.inputs.sid.readOnly = false;
    env.win.fire('load');
    check('...and names it again once it can be written', env.inputs.sid.getAttribute('aria-describedby') === 'qrid-msg-sid ' + hint.id && env.inputs.sid.getAttribute('aria-keyshortcuts') === 'Alt+ArrowDown');
  }
  {
    /* SR-16: target sizes; the dialog's own CSS */
    const env = boot();
    const st = env.doc.getElementById('uv-scan-style');
    check('the button is at least 24 px, 44 px under a finger (review SR-16)', st && /\.uv-scan-btn\{min-height:24px;min-width:24px\}/.test(st.textContent)
      && /pointer:coarse\)\{\.uv-scan-btn\{min-height:44px;min-width:44px\}/.test(st.textContent));
    env.press();
    await until(() => env.dialog());
    const cs = env.doc.getElementById('uvcam-style');
    check('...the dialog\'s × at least 32 px, and its buttons and × 44 px under a finger',
      cs && /pointer:coarse\)\{\.uvcam-btn,\.uvcam-x\{min-height:44px;min-width:44px\}/.test(cs.textContent) && /\.uvcam-x\{[^}]*min-width:32px;min-height:32px/.test(cs.textContent));
    check('...two fingers on the picture zoom the camera, not the page (touch-action:none)', /\.uvcam-stage\{[^}]*touch-action:none/.test(cs.textContent));
    check('...the aiming frame is drawn from the numbers the scanner reads (18% and 22%)', /\.uvcam-aim\{position:absolute;left:18%;right:18%;top:22%;bottom:22%;/.test(cs.textContent));
    const v = env.video(), d = env.dialog();
    check('...the video plays inline (iOS) and muted, as attributes and as properties', v.hasAttribute('playsinline') && v.playsInline === true && v.hasAttribute('muted') && v.muted === true);
    check('...the dialog is described by its status line', d.getAttribute('aria-describedby') === env.find(d, (x) => /uvcam-status/.test(x.className))[0].id);
    env.btn('Close').fire('click');
    check('...and Close lets the video go (srcObject null)', v.srcObject === null);
  }
  {
    /* SR-19: the permissions policy forbids the camera */
    const env = boot({ policyBlocks: true });
    env.press();
    await until(() => /does not let pages use the camera/.test(env.status() || ''));
    check('a Permissions-Policy without the camera: no camera request, the dialog says the server forbids it, the photo stays (review SR-19)',
      env.gum.length === 0 && env.btn('Use a photo instead') !== null, env.status());
    env.btn('Close').fire('click');
    const f = boot({ policyBlocks: true, inFrame: true });
    f.press();
    await until(() => /inside another site/.test(f.status() || ''));
    check('...inside another site\'s frame: open the survey in its own tab', f.gum.length === 0 && /its own tab/.test(f.status()), f.status());
    f.btn('Close').fire('click');
  }
  {
    /* SR-20: a phone's 48 megapixel photo */
    const env = boot({ cameraError: 'NotAllowedError', photoSize: [8000, 6000] });
    env.press();
    await until(() => /refused/.test(env.status() || '') && env.inits >= 1);
    await sleep(5);
    env.scene = (img) => (photoOnly(img) ? { text: 'FC1-0589C', format: 'QRCode' } : null);
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_48MP.jpg' }];
    fileInput.fire('change');
    await until(() => !env.dialog());
    const b = env.bitmaps[env.bitmaps.length - 1];
    check('an 8000x6000 photo is decoded at 2560 wide by the browser, from its header size (review SR-20)', b && b.o && b.o.resizeWidth === 2560 && b.o.imageOrientation === 'from-image', b && b.o);
    check('...read, and its bitmap released', env.inputs.sid.value === 'FC1-0589C' && env.bitmapsClosed >= 1);
  }
  {
    const env = boot({ cameraError: 'NotAllowedError', photoSize: [2000, 1500] });
    env.press();
    await until(() => /refused/.test(env.status() || '') && env.inits >= 1);
    await sleep(5);
    env.scene = (img) => (photoOnly(img) ? { text: 'FC1-0589C', format: 'QRCode' } : null);
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_small.jpg' }];
    fileInput.fire('change');
    await until(() => !env.dialog());
    const b = env.bitmaps[env.bitmaps.length - 1];
    check('a photo within 2560 pixels is decoded at its own size', b && b.o && b.o.resizeWidth === undefined && env.inputs.sid.value === 'FC1-0589C', b && b.o);
  }
  {
    /* SR-21: a photo picked while the reader loads */
    const env = boot({ cameraError: 'NotAllowedError', slowInit: 150 });
    env.press();
    await until(() => /refused/.test(env.status() || ''));
    env.scene = (img) => (photoOnly(img) ? { text: 'FC1-0589C', format: 'QRCode' } : null);
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_5.jpg' }];
    fileInput.fire('change');
    check('a photo picked while the reader loads is kept, and the dialog says so (review SR-21)', /read as soon as it is ready/.test(env.status() || ''), env.status());
    await until(() => !env.dialog(), 3000);
    check('...and read once the reader is ready, with no second pick', env.inputs.sid.value === 'FC1-0589C');
  }
  {
    /* SR-26 (c): continuous focus where the camera has it */
    const env = boot({ caps: { focusMode: ['manual', 'continuous'] } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('a camera that can keep refocusing is asked to (focusMode continuous)', env.tracks[0].constraints.some((c) => asked(c).focusMode === 'continuous'), env.tracks[0].constraints);
    env.btn('Close').fire('click');
    const e2 = boot({ caps: { focusMode: ['manual', 'continuous'], zoom: { min: 1, max: 4 } } });
    e2.press();
    await until(() => /Point the camera/.test(e2.status() || ''));
    e2.btn('2×').fire('click');
    const last = e2.tracks[0].constraints.slice(-1).map(asked)[0];
    check('...asked again with every zoom, since each request replaces the last', last.focusMode === 'continuous' && last.zoom === 2, last);
    e2.btn('Close').fire('click');
    const e3 = boot({ caps: { focusMode: ['manual'] } });
    e3.press();
    await until(() => /Point the camera/.test(e3.status() || ''));
    check('...and a camera without it is asked nothing', e3.tracks[0].constraints.length === 0, e3.tracks[0].constraints);
    e3.btn('Close').fire('click');
  }
  {
    /* SR-30: Alt+Down Arrow goes no further once it opened the scanner */
    const env = boot();
    let stoppedImm = false;
    env.inClick = true;
    const ev = env.inputs.sid.fire('keydown', { key: 'ArrowDown', altKey: true, stopImmediatePropagation() { stoppedImm = true; }, stopPropagation() {} });
    env.inClick = false;
    check('Alt+Down Arrow that opens the scanner goes no further: no autofill list, no autocomplete menu (review SR-30)', ev.defaultPrevented && stoppedImm);
    await until(() => env.dialog());
    env.btn('Close').fire('click');
  }
  {
    /* SR-9: the words in the page's language (camera-scan-text) */
    const fr = { 'engine.button': 'Scanner', 'engine.buttonNameOne': 'Scanner un code dans {field}', 'scanner.titleOne': 'Scanner un code dans {field}',
      'scanner.pointOne': 'Visez un code dans le cadre.', 'camera.close': 'Fermer', 'engine.read': 'Lu {code}.' };
    const env = boot({ lang: 'fr-ca', config: { scannerText: { fr, default: { 'camera.light': 'Lamp' } } } });
    const b = env.button();
    check('the button speaks the page\'s language, a variant falling back to its language (review SR-9)', /Scanner$/.test(b.innerHTML) && b.getAttribute('aria-label') === 'Scanner un code dans Specimen ID', b.innerHTML);
    env.press();
    await until(() => /Visez/.test(env.status() || ''));
    const d = env.dialog();
    check('...and so does the dialog: title, status line, Close, with {field} filled in', env.find(d, (x) => x.tagName === 'H2')[0].textContent === 'Scanner un code dans Specimen ID'
      && env.btn('Fermer') !== null && /Visez un code/.test(env.status()));
    check('...a key given for "default" only is used in every language', env.btn('Lamp') !== null);
    check('...a key not given stays English', env.btn('Use a photo instead') !== null);
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    const note = env.inputs.sid.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('...the line after a read too', note && note.textContent === 'Lu FC1-0589C.', note && note.textContent);
    env.lang = 'en';
    env.langHooks.forEach((f) => f());
    check('Multi-Language Management switches to English: the button follows', /Scan$/.test(env.button().innerHTML) && env.button().getAttribute('aria-label') === 'Scan a code into Specimen ID', env.button().innerHTML);
  }
  {
    /* every sentence the scanner shows has its key and English in php/scanner_text.json, and the file names no other */
    const cat = JSON.parse(fs.readFileSync(path.join(ROOT, 'php', 'scanner_text.json'), 'utf8')).texts;
    const found = {}, clash = [];
    const note = (k, t) => { if (found[k] !== undefined && found[k] !== t) clash.push(k); found[k] = t; };
    const unq = (s) => s.replace(/\\(.)/g, '$1');
    for (const f of ['js/camera.js', 'js/scanner.js']) {
      const src = fs.readFileSync(path.join(ROOT, f), 'utf8');
      for (const m of src.matchAll(/\bT\('([A-Za-z.]+)',\s*'((?:[^'\\]|\\.)*)'/g)) note(m[1], unq(m[2]));
    }
    for (const m of fs.readFileSync(path.join(ROOT, 'js', 'engine.js'), 'utf8').matchAll(/QRID_scanText\("([A-Za-z.]+)",\s*"((?:[^"\\]|\\.)*)"/g)) note(m[1], unq(m[2]));
    const env = boot();
    env.press();
    await until(() => env.NS.camera && env.NS.scanner);
    for (const [k, t] of Object.entries(env.NS.camera.messages)) note('camera.' + k, t);
    env.btn('Close').fire('click');
    const missing = Object.keys(found).filter((k) => cat[k] !== found[k]);
    const extra = Object.keys(cat).filter((k) => found[k] === undefined);
    check('php/scanner_text.json lists every key the scanner asks for, with the same English (' + Object.keys(found).length + ' keys)', missing.length === 0 && clash.length === 0, { missing, clash });
    check('...and no key the scanner does not use', extra.length === 0, extra);
  }
  {
    /* mutants E8, E9: the shortcut's modifiers and its old names */
    const env = boot();
    for (const mods of [{ ctrlKey: true }, { metaKey: true }]) {
      const ev = env.inputs.sid.fire('keydown', Object.assign({ key: 'ArrowDown', altKey: true }, mods));
      check('Alt+Down Arrow with ' + Object.keys(mods)[0] + ' held does not open the scanner', !ev.defaultPrevented && env.gum.length === 0);
    }
    let ev = env.inputs.sid.fire('keydown', { key: 'Down', altKey: true });
    check('the old key name "Down" (old Edge and Safari) opens it', ev.defaultPrevented && env.gum.length === 1);
    await until(() => env.dialog());
    env.btn('Close').fire('click');
    ev = env.inputs.sid.fire('keydown', { keyCode: 40, altKey: true });
    check('...and so does a key event that gives keyCode 40 only', ev.defaultPrevented && env.gum.length === 2);
    await until(() => env.dialog());
    env.btn('Close').fire('click');
  }
  {
    /* mutant E2: the write-once lock by itself */
    const env = boot({ fields: [{ name: 'sid', value: 'X1' }], rules: [{ type: 'writeonce', fields: ['sid'], writeonceSaved: { sid: 'X1' } }] });
    await sleep(20);
    env.inputs.sid.readOnly = false; env.inputs.sid.disabled = false;    /* another script makes the box writable again */
    env.win.fire('load');
    check('a box under the write-once lock gets no button, even made writable by another script', env.button().hidden === true);
  }
  {
    /* mutant E3 */
    const env = boot({ fields: [{ name: 'sid', ariaReadonly: true }] });
    check('a box marked aria-readonly="true" gets no button', env.button().hidden === true);
    env.press();
    check('...and a press asks for no camera', env.gum.length === 0);
  }
  {
    /* mutant E14: the press looks again */
    const env = boot();
    env.inputs.sid.disabled = true;                    /* locked by a script, no load event since */
    env.press();
    check('the press itself sees a box locked since load: the button hides, no camera', env.button().hidden === true && env.gum.length === 0);
  }
  {
    /* mutant E18: written as read */
    const env = boot({ fields: [{ name: 'sid', value: '7' }] });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: '007', format: 'QRCode' };
    await until(() => !env.dialog());
    check('"007" read over "7" is written as read, not taken as the same number', env.inputs.sid.value === '007', env.inputs.sid.value);
  }
  {
    /* mutant C2: the page's listeners go with the dialog */
    const env = boot();
    const count = () => [(env.doc._handlers.visibilitychange || []).length, (env.win._handlers.pagehide || []).length];
    const base = count();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('an open dialog listens for a hidden page', count()[0] === base[0] + 1 && count()[1] === base[1] + 1, count());
    env.btn('Close').fire('click');
    check('...and a closed one leaves no listener on the page', count()[0] === base[0] && count()[1] === base[1], count());
  }
  {
    /* mutant C13: a camera list that arrives after Close */
    const env = boot({ devices: TWO_CAMS, slowDevices: 60 });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const sw = env.btn('Switch camera');
    env.btn('Close').fire('click');
    await sleep(90);
    check('a camera list that arrives after Close shows no Switch camera', sw.hidden === true);
  }
  {
    /* mutant C28: a getUserMedia that answers with no promise */
    const env = boot({ oldGum: true });
    env.press();
    await until(() => env.dialog());
    check('a getUserMedia that returns no promise (an old browser): the dialog says this browser cannot use the camera', /Safari or Chrome/.test(env.status() || ''), env.status());
    env.btn('Close').fire('click');
  }
  {
    /* mutant S2: each look keeps its own count */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = (img) => (img.draw[3] === 1280 ? { text: 'TB-0042', format: 'Code39' } : null);
    await until(() => !env.dialog(), 2000);
    check('a 1D code the whole frame reads and the centre look misses is taken on two whole-frame reads in a row', env.inputs.sid.value === 'TB-0042');
  }
  {
    /* mutant S2, the other way round: the centre look keeps its own count across the whole-frame looks between */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = (img) => (img.draw[3] !== 1280 ? { text: 'TB-0043', format: 'Code39' } : null);
    await until(() => !env.dialog(), 2000);
    check('a 1D code only the enlarged centre reads is taken on two centre reads in a row', env.inputs.sid.value === 'TB-0043', env.status());
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    const env = boot();
    env.press();
    await until(() => env.NS.scanner);
    check('the default time limits: 10 s for the worker to start, 2 minutes for the reader to load, 8 s a picture (review SR-8, SR-13)',
      JSON.stringify(env.NS.scanner.limits) === JSON.stringify({ workerStart: 10000, workerReady: 120000, decode: 8000, hint: 4000, idle: 60000, readHold: 250 }), env.NS.scanner.limits);
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    /* mutant S3: two reads in a row, not two reads */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    let whole = 0;
    env.scene = (img) => (img.draw[3] === 1280 ? ((++whole % 2) ? { text: 'TB-0042', format: 'Code39' } : null) : null);
    await until(() => whole >= 10, 3000);
    check('a 1D code read on every other whole frame only is never taken', env.inputs.sid.value === '' && env.dialog() !== null);
    env.btn('Close').fire('click');
  }
  {
    /* mutant S15: no centre look at 4x */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.btn('4×').fire('click');
    env.draws.length = 0;
    await until(() => env.draws.length >= 4);
    check('at 4x zoom every frame is the zoomed centre: no second, deeper look', env.draws.slice(0, 4).every((a) => a[3] === 320), env.draws.slice(0, 4).map((a) => a[3]));
    env.btn('1×').fire('click');
    env.btn('Close').fire('click');
  }
  {
    /* mutant S17: a long value is shortened in the note */
    const env = boot({ fields: [{ name: 'sid', value: 'Y'.repeat(100) }] });
    env.press();
    await until(() => env.dialog());
    const note = env.find(env.dialog(), (x) => /uvcam-note/.test(x.className))[0];
    check('a long value is shortened in "Replaces ..."', note && note.textContent === 'Replaces ' + 'Y'.repeat(57) + '…', note && note.textContent);
    env.btn('Close').fire('click');
  }
  {
    /* mutant S23: an audio context the browser started suspended */
    const env = boot({ audioSuspended: true });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('a suspended audio context is resumed for the sound', env.audio[0].resumed === true && env.beeped === true);
  }
  {
    /* mutant S24: a reader that failed to load is asked again on the next press */
    const env = boot({ decoderFails: 'Error', decoderFailsOnce: true });
    env.press();
    await until(() => /did not load/.test(env.status() || ''));
    check('a reader that did not load (not blocked): the dialog says to check the connection', /Check the connection/.test(env.status()), env.status());
    env.btn('Close').fire('click');
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    check('...and the next press loads it again', env.inits === 2);
    env.btn('Close').fire('click');
  }
  {
    /* mutant S25: a reader that failed before the camera opened */
    const env = boot({ decoderFails: true, gumDelay: 80 });
    env.press();
    await until(() => env.dialog());
    await sleep(150);
    check('a reader blocked before the camera opened: once the camera runs, the dialog still says scanning is not available', /not available on this server/.test(env.status() || ''), env.status());
    env.btn('Close').fire('click');
  }

  // ---- 17) phase 3 wargame 2026-12-05 (reports/scan-p3-wargame-2026-12-05.md): each fix, with the case that showed the defect ----
  const realNow2 = Date.now.bind(Date);
  let skew2 = 0;
  Date.now = () => realNow2() + skew2;
  /* the scanner's own readings of a text through the field's rule, counted: one press loads the
     scripts, then what the engine hands the scanner's open() is wrapped */
  async function spied(env, field) {
    env.press(field);
    await until(() => env.dialog());
    (env.btn('Done') || env.btn('Close')).fire('click');
    await until(() => !env.dialog());
    const real = env.NS.scanner.open;
    env.reads = [];
    env.NS.scanner.open = function (ctx) {
      const m = ctx.members;
      ctx.members = function (t) { env.reads.push(String(t)); return m(t); };
      return real(ctx);
    };
  }
  /* real-time waits while the scanner's clock is skewed (until() reads Date.now) */
  async function looks(env, more) {
    const d0 = env.decodes.length;
    for (let i = 0; i < 400 && env.decodes.length < d0 + more; i++) await sleep(10);
  }
  {
    /* P3W-1: a rack of 96 tubes read on one frame */
    const env = rackEnv({ rule: { expectedIds: 96 } });
    await spied(env, 'rack');
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const codes = [];
    for (let r = 0; r < 8; r++) for (let c = 0; c < 12; c++) codes.push({ text: env.id(r * 12 + c + 1), format: 'DataMatrix', x: 50 + c * 100, y: 50 + r * 80, w: 40, h: 40 });
    env.reads.length = 0;
    const t0 = realNow2();
    env.scene = codes.slice().reverse();
    await until(() => env.members().length === 96, 30000);
    const whole = env.reads.filter((t) => t.length > 200).length;
    check('P3W-1: a rack of 96 read on one frame goes in, in rack order, reading the whole field at most 3 times (it was twice a code)',
      env.inputs.rack.value === codes.map((c) => c.text).join(', ') && whole <= 3, { whole, ms: realNow2() - t0 });
    check('...the count is right and the camera stops', /96 of 96 IDs in this field/.test(env.status() || '') && env.tracks.every((t) => t.stopped), env.status());
    env.btn('Done').fire('click');
  }
  {
    /* P3W-2: a photo with more new codes than the field takes */
    const env = rackEnv({ rule: { expectedIds: 2 }, boot: { cameraError: 'NotAllowedError' } });
    env.press('rack');
    await until(() => /refused/.test(env.status() || ''));
    await until(() => env.inits >= 1);
    await sleep(5);
    env.scene = [1, 2, 3].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 50, w: 30, h: 30 }));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_5.jpg' }];
    fileInput.fire('change');
    await until(() => /none was added/.test(env.status() || ''));
    check('P3W-2: a photo of three tubes for a field that takes two adds none, and says to take it again',
      env.inputs.rack.value === '' && env.status() === 'The photo holds 3 new codes, but this field takes 2 more, so none was added. Take the photo again with only the codes for this field in it.', env.status());
    env.btn('Done').fire('click');
  }
  {
    /* P3W-2: two racks side by side, the field half full: the room counts the IDs already in it */
    const env = rackEnv({ rule: { expectedIds: 4 } });
    env.inputs.rack.value = [1, 2].map(env.id).join(', ');
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [1, 2, 3, 4, 11, 12].map((k, i) => ({ text: env.id(k), format: 'QRCode', x: 100 + i * 100, y: 50, w: 30, h: 30 }));
    await until(() => /none was added/.test(env.status() || ''));
    check('P3W-2: two IDs in, four new in view, room for two: none goes in, and the two in the field are not counted as new',
      env.inputs.rack.value === [1, 2].map(env.id).join(', ') && env.status() === 'Already in this field: ' + [1, 2].map(env.id).join(', ') + '. 4 new codes are in view, but this field takes 2 more, so none was added. Move closer, so that only the codes for this field are in view.', env.status());
    env.btn('Done').fire('click');
  }
  {
    /* P3W-3: two rows of 12, the rack turned 3 degrees counter-clockwise; the reader gives each code's angle */
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const tilted = (deg, sideways) => {
      const a = deg * Math.PI / 180, out = [];
      for (let r = 0; r < 2; r++) for (let c = 0; c < 12; c++) {
        const x0 = 50 + c * 100, y0 = 200 + r * 100;
        /* every third code is printed a quarter turn round on its tube */
        out.push({ text: env.id(r * 12 + c + 1), format: 'DataMatrix', x: x0 * Math.cos(a) - y0 * Math.sin(a), y: x0 * Math.sin(a) + y0 * Math.cos(a),
          w: 40, h: 40, a: a + (sideways && c % 3 === 0 ? Math.PI / 2 : 0) });
      }
      return out;
    };
    const codes = tilted(-3, true);
    env.scene = codes.slice().reverse();
    await until(() => env.members().length === 24);
    check('P3W-3: a rack held 3 degrees askew still goes in row by row, left to right', env.inputs.rack.value === codes.map((c) => c.text).join(', '),
      env.members().map((m) => m.slice(5, 8)).join(' '));
    env.btn('Done').fire('click');
    const order = env.NS.scanner.order;
    const ids = (l) => l.map((c) => c.text).join(',');
    for (const deg of [3, -8, 8]) {
      const l = tilted(deg, false);
      check('P3W-3: order() puts a rack turned ' + deg + ' degrees back in rack order', ids(order(l.slice().reverse())) === ids(l), ids(order(l.slice().reverse())));
    }
    /* the camera under the rack: every label reads upside down, its angle near pi or -pi */
    const flip = (a) => Math.atan2(Math.sin(a + Math.PI), Math.cos(a + Math.PI));
    for (const deg of [-8, 8]) {
      const l = tilted(deg, true).map((c) => Object.assign({}, c, { a: flip(c.a) }));
      check('P3W-3: ...and with every label upside down (' + deg + ' degrees)', ids(order(l.slice().reverse())) === ids(l), ids(order(l.slice().reverse())));
    }
    /* two labels stuck on 40 degrees crooked: the median angle, not the smallest */
    const crooked = tilted(8, false);
    crooked[5].a -= 40 * Math.PI / 180;
    crooked[17].a -= 40 * Math.PI / 180;
    check('P3W-3: ...and two crooked labels do not turn the rack', ids(order(crooked.slice().reverse())) === ids(crooked), ids(order(crooked.slice().reverse())));
  }
  {
    /* P3W-4: Undo last at the expectedIds stop, the code still in view while the camera starts again */
    const env = rackEnv({ rule: { expectedIds: 2 }, boot: { gumDelay: (k) => (k > 1 ? 300 : 0) } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [1, 2].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 50, w: 30, h: 30 }));
    await until(() => /camera is off/.test(env.status() || ''));
    skew2 += 2000;                          /* the person reads the list for two seconds, the tubes still under the camera */
    env.btn('Undo last').fire('click');
    await until(() => env.tracks.length === 2 && /Point the camera/.test(env.status() || ''), 3000);
    await looks(env, 6);
    check('P3W-4: the undone code, still in view when the camera comes back, stays out', env.inputs.rack.value === env.id(1), env.inputs.rack.value);
    env.scene = null;
    await looks(env, 2);
    skew2 += 2000;
    env.scene = [{ text: env.id(2), format: 'QRCode', x: 200, y: 50, w: 30, h: 30 }];
    await until(() => /camera is off/.test(env.status() || ''));
    check('...once it has been out of view it goes back in', env.inputs.rack.value === [1, 2].map(env.id).join(', '), env.inputs.rack.value);
    /* a second stop soon after: the time the camera was off is no gap between looks either, so it does not stretch the hold (P3W-11) */
    skew2 += 5000;
    env.btn('Undo last').fire('click');
    await until(() => env.tracks.length === 3 && /Point the camera/.test(env.status() || ''), 3000);
    env.scene = null;
    await looks(env, 2);
    skew2 += 2000;
    env.scene = [{ text: env.id(2), format: 'QRCode', x: 200, y: 50, w: 30, h: 30 }];
    await until(() => /camera is off/.test(env.status() || ''), 3000);
    check('...and after a second stop and Undo, a code out of view for 2 s goes back in: the time off does not stretch the hold',
      env.inputs.rack.value === [1, 2].map(env.id).join(', '), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* P3W-5: one tube aimed at in a rack of 20 (the reader lists it last) */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const stage = env.find(env.dialog(), (x) => /uvcam-stage/.test(x.className))[0];
    stage.clientWidth = 560; stage.clientHeight = 340;
    const list = [];
    for (let i = 0; i < 19; i++) list.push({ text: 'X' + i, format: 'QRCode', x: 20 + (i % 5) * 20, y: 20 + Math.floor(i / 5) * 20, w: 10, h: 10 });
    list.push({ text: 'FC1-0589C', format: 'QRCode', x: 640, y: 360, w: 40, h: 40 });
    env.scene = (img) => (img.draw[3] === 1280 ? list : []);
    await until(() => !env.dialog(), 3000);
    check('P3W-5: single mode reads the tube in the aiming frame with 19 others in the picture', env.inputs.sid.value === 'FC1-0589C', env.inputs.sid.value);
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    /* P3W-6, P3W-10: Enter from a hand-held scanner */
    const env = rackEnv({ boot: { fields: [{ name: 'rack', label: 'Rack', maxLength: 30 }], config: { enterFields: { rack: ', ' } } } });
    const r = env.inputs.rack;
    const atEnd = () => { r.selectionStart = r.selectionEnd = r.value.length; };
    r.value = env.id(1);
    key(env, r, 'Enter');
    env.events.length = 0;
    r.fire('blur');
    check('P3W-6: the separator the last Enter left at the end comes off when the box loses focus, with input and change',
      r.value === env.id(1) && env.events.join() === 'rack:input,rack:change', [r.value, env.events]);
    atEnd();
    let ev = key(env, r, 'T');
    check('...a key typed at the end afterwards puts it back first, and is not held back', r.value === env.id(1) + ', ' && !ev.defaultPrevented, r.value);
    r.value += 'T';                       /* what the browser types then */
    r.fire('blur');
    check('...a box changed since that Enter is left as it is', r.value === env.id(1) + ', T', r.value);
    r.value = env.id(2);
    key(env, r, 'Enter');
    ev = key(env, r, 'Enter', { shiftKey: true });
    check('...an Enter with Shift, left to REDCap, takes it off first', r.value === env.id(2) && !ev.defaultPrevented && env.saves === 1, r.value);
    r.value = env.id(3) + ', ';
    r.fire('blur');
    check('...a separator typed by hand stays', r.value === env.id(3) + ', ', r.value);
    r.value = env.id(4);
    key(env, r, 'Enter');
    r.fire('blur');
    atEnd();
    key(env, r, ',');
    check('...nor is it put back before a separator character the person types', r.value === env.id(4), r.value);
    key(env, r, 'Z');              /* the comma did not land (a page handler stopped it): the first key at the end still decided */
    check('...and that first key spends it: the key after it does not put it back either', r.value === env.id(4), r.value);
    r.value = env.id(5);
    key(env, r, 'Enter');
    r.fire('blur');
    r.selectionStart = r.selectionEnd = 2;
    key(env, r, 'X');
    check('...nor before a key typed with the caret inside the box', r.value === env.id(5), r.value);
    r.value = env.id(1) + ', ' + env.id(2) + ', ABCDEFGH';      /* 30 characters, the box's limit */
    ev = key(env, r, 'Enter');
    check('P3W-10: Enter in a box at its @CHARLIMIT adds no separator past it, and still does not save', r.value.length === 30 && ev.defaultPrevented && env.saves === 1, r.value.length);
    const scanned = (v) => { r.value = v; atEnd(); key(env, r, 'Enter'); };
    scanned(env.id(6));
    r.value = env.id(6) + ', ' + env.id(7) + ', ';          /* typed on by hand after the Enter */
    r.fire('blur');
    check('P3W-6: ...a box changed by hand since the Enter keeps the separator it ends with', r.value === env.id(6) + ', ' + env.id(7) + ', ', r.value);
    r.value = env.id(8) + ', ';
    r.selectionStart = r.selectionEnd = env.id(8).length;
    key(env, r, 'Enter');
    const mid = r.value;
    r.fire('blur');
    check('...an Enter with the caret inside the box is not undone on blur', r.value === mid && mid !== env.id(8) + ', ', mid);
    scanned(env.id(1));
    r.fire('blur');
    atEnd();
    key(env, r, 'v', { ctrlKey: true });
    check('...a paste (Ctrl+V) at the end does not put the separator back', r.value === env.id(1), r.value);
    key(env, r, 'Shift');
    check('...nor a key that types nothing (Shift)', r.value === env.id(1), r.value);
    r.value = env.id(1).slice(0, -1);                       /* the person deletes the last character */
    atEnd();
    key(env, r, 'X');
    check('...nor a key once the box was edited', r.value === env.id(1).slice(0, -1), r.value);
    scanned(env.id(1) + ', ' + env.id(2) + ', ABCDEF');    /* 28 characters and the separator: 30 */
    const fits = r.value.length;
    r.fire('blur');
    atEnd();
    key(env, r, 'G');
    check('P3W-10: ...nor where the separator and the key would pass @CHARLIMIT', fits === 30 && r.value.length === 28, [fits, r.value.length]);
  }
  {
    /* P3W-7: no rule reads the value now; a code holding one character of the separator */
    const env = rackEnv({ noRule: true });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [{ text: 'AB12,CD34', format: 'QRCode', x: 100, y: 100, w: 30, h: 30 }];
    await until(() => /holds ","/.test(env.status() || ''));
    check('P3W-7: with no rule, a code holding "," of the separator ", " is refused, as the field would cut it there',
      env.inputs.rack.value === '' && env.status() === 'That code holds ",", which this field puts between codes, so it would read as two. Type it instead.', env.status());
    env.btn('Done').fire('click');
  }
  {
    /* P3W-8: a box's EAN-8 beside a tube (too short to hold a 9-character ID); P3W-9: a letter from another script */
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [{ text: env.id(1), format: 'DataMatrix', x: 100, y: 100, w: 30, h: 30 }, { text: '96385074', format: 'EAN8', x: 300, y: 100, w: 80, h: 30 }];
    await until(() => env.members().length === 1 && /holds no ID/.test(env.status() || ''), 3000);
    check('P3W-8: a code the rule reads no ID in stays out; the tube goes in', env.inputs.rack.value === env.id(1)
      && /That code holds no ID this field takes, so it was not added\./.test(env.status()), [env.inputs.rack.value, env.status()]);
    const clean = env.NS.scanner.clean;
    const odd = clean('Ѕ' + env.id(2), { mode: 'multiple', separator: ', ' });
    check('P3W-9: multiple mode refuses a code with a character outside printable ASCII, and names it',
      !odd.text && odd.why === 'That code holds "Ѕ", a character this field\'s check does not read, so it was not added. Type the ID instead.', odd);
    check('...a degree sign too', !!clean('TB-12°C', { mode: 'multiple' }).why);
    check('...single mode leaves it to its check, which reads every character', clean('Ѕ' + env.id(2), { mode: 'single' }).text === 'Ѕ' + env.id(2));
    env.scene = [{ text: 'Ѕ' + env.id(2), format: 'QRCode', x: 100, y: 200, w: 30, h: 30 }];
    await until(() => /a character this field's check does not read/.test(env.status() || ''));
    check('...and from the camera it does not go in', env.inputs.rack.value === env.id(1), env.inputs.rack.value);
    env.btn('Done').fire('click');
  }
  {
    /* P3W-11: a slow phone (each look takes 800 ms); a tube at the edge that only the whole-frame look sees, already in the field */
    const env = rackEnv();
    await spied(env, 'rack');
    const edge = { text: env.id(1), format: 'QRCode', x: 50, y: 50, w: 30, h: 30 };
    env.inputs.rack.value = env.id(9) + ', ' + env.id(1);
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.reads.length = 0;
    env.scene = (img) => { skew2 += 800; return img.draw[3] === 1280 ? [edge] : []; };
    await looks(env, 24);
    const again = env.reads.filter((t) => t === edge.text).length;
    check('P3W-11: on a slow phone an edge code is judged at most 3 times over 12 whole-frame looks (it was every look)', again <= 3, again);
    env.scene = null;
    env.btn('Done').fire('click');
    /* 6 s a look, 12 s between two whole-frame looks: past the 10 s the hold may last, so a code that left is not held on */
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.reads.length = 0;
    env.scene = (img) => { skew2 += 6000; return img.draw[3] === 1280 ? [edge] : []; };
    await looks(env, 24);
    const each = env.reads.filter((t) => t === edge.text).length;
    check('P3W-11: ...but the hold stops at 10 s: with 12 s between whole-frame looks the code is judged on each', each >= 11, each);
    env.scene = null;
    env.btn('Done').fire('click');
  }
  {
    /* P3W-12: zoom, light and focus each in a set of their own */
    const env = boot({ caps: { zoom: { min: 1, max: 8 }, torch: true, focusMode: ['continuous'] }, devices: TWO_CAMS });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    const t = env.tracks[0];
    env.btn('Light').fire('click');
    await sleep(5);
    const last = t.constraints[t.constraints.length - 1];
    check('P3W-12: one request, a set each: zoom, torch, focus', JSON.stringify(last) === JSON.stringify({ advanced: [{ zoom: 1 }, { torch: true }, { focusMode: 'continuous' }] }), last);
    const lit = t.constraints.length;
    env.video().fire('loadedmetadata');
    await sleep(5);
    check('...a light the camera turned on is not asked for again when its picture is reported again', t.constraints.length === lit, t.constraints.slice(lit));
    /* from now on this camera refuses every request that turns its light on */
    t.applyConstraints = function (c) { this.constraints.push(c); return (c.advanced || []).some((s) => s.torch === true) ? Promise.reject(new Error('busy')) : Promise.resolve(); };
    env.btn('2×').fire('click');
    await sleep(20);
    const tail = t.constraints.slice(-3).map(asked), end = tail[2];
    check('...a request refused as a whole is asked again without the focus, then without the light: the camera keeps its own zoom',
      tail[0].focusMode === 'continuous' && tail[0].torch === true && tail[1].focusMode === undefined && tail[1].torch === true
      && end.zoom === 2 && end.torch === undefined && end.focusMode === undefined
      && !/scale\(/.test(env.video().style.transform) && env.btn('Light').hidden === true && env.NS.camera.light() === false, t.constraints.slice(-3));
    env.video().fire('loadedmetadata');
    await sleep(5);
    check('...Light stays hidden on that camera when its picture is reported again', env.btn('Light').hidden === true);
    const sw = env.btn('Switch camera');
    await until(() => sw.hidden === false);
    sw.fire('click');
    await until(() => env.tracks.length === 2);
    await sleep(10);
    check('...and the next camera, after Switch camera, shows its own Light', env.btn('Light').hidden === false);
    env.btn('Close').fire('click');
  }
  {
    /* P3W-13: a slider dragged while the camera is still busy */
    const env = boot({ caps: { zoom: { min: 1, max: 8 } } });
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    await sleep(5);
    const t = env.tracks[0];
    let answer = null;
    t.applyConstraints = function (c) { this.constraints.push(c); return new Promise((r) => { answer = r; }); };
    const slider = env.find(env.dialog(), (x) => x.type === 'range')[0];
    const n0 = t.constraints.length;
    for (const z of [1.2, 1.5, 1.8, 2.1, 2.5, 3]) { slider.value = String(z); slider.fire('input'); }
    check('P3W-13: six slider moves while the camera is busy send one request', t.constraints.length === n0 + 1, t.constraints.length - n0);
    answer();
    await sleep(5);
    check('...and, once it answers, one more with the last level only', t.constraints.length === n0 + 2 && asked(t.constraints[n0 + 1]).zoom === 3, t.constraints.slice(n0));
    answer();
    await sleep(5);
    check('...and no more', t.constraints.length === n0 + 2, t.constraints.length - n0);
    env.btn('Close').fire('click');
  }
  {
    /* P3W-14: no project wording; Multi-Language Management switches the page to French */
    const env = boot({ lang: 'en' });
    env.doc.getElementById('label-sid').textContent = 'Identifiant';
    env.lang = 'fr';
    env.langHooks.forEach((f) => f());
    check('P3W-14: the button\'s name follows the field label into the new language, without camera-scan-text',
      env.langHooks.length > 0 && env.button().getAttribute('aria-label') === 'Scan a code into Identifiant', env.button().getAttribute('aria-label'));
  }
  {
    /* P3W-16, P3W-15, P3W-19, CF-1 on a computer */
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    check('P3W-16: with a mouse, the dialog opens with focus in "Type a code"', env.focused === env.typeBox(), env.focused && env.focused.tagName);
    env.typeBox().value = env.id(4);
    env.typeBox().fire('keydown', { key: 'Enter', keyCode: 13, stopPropagation() {} });
    check('...so a hand-held scanner\'s code and Enter go in there, and Done is not pressed', env.inputs.rack.value === env.id(4) && env.dialog() !== null);
    env.typeBox().value = env.id(5) + ', ' + env.id(6);
    env.btn('Add').fire('click');
    check('P3W-19: a typed entry with two IDs is told to type one at a time', env.status() === 'That entry holds 2 IDs, so it was not added. Type one ID at a time.', env.status());
    env.btn('Undo last').focus();
    env.btn('Undo last').fire('click');
    check('P3W-15: Undo last turned off under focus hands focus to Done', env.inputs.rack.value === '' && env.btn('Undo last').disabled && env.focused === env.btn('Done'),
      env.focused && env.focused.textContent);
    env.scene = [1, 2].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 50, w: 30, h: 30 }));
    await until(() => env.members().length === 2);
    env.btn('Done').fire('click');
    const note = env.inputs.rack.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('CF-1: after Done the line under the button says how many codes went in', note && note.textContent === 'Added 2 codes.', note && note.textContent);
    env.inputs.rack.value = env.id(1);
    env.inputs.rack.fire('input');
    check('P3W-18: ...and clears once the box is edited', !!note && note.textContent === '');
  }
  {
    const env = rackEnv({ boot: { pointer: 'coarse' } });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    check('P3W-16: ...on a phone focus stays on Done, so no keyboard covers the picture', env.focused === env.btn('Done'), env.focused && env.focused.tagName);
    const css = env.doc.getElementById('uvcam-style').textContent;
    check('P3W-17: the zoom slider is 24 px tall at least, 44 px for a finger, and the read flash does not animate under reduced motion',
      /input\[type=range\]\{[^}]*min-height:24px/.test(css) && /pointer:coarse\)\{[^@]*input\[type=range\]\{min-height:44px/.test(css)
      && /prefers-reduced-motion:reduce\)\{\.uvcam-aim\{transition:none/.test(css));
    env.btn('Done').fire('click');
  }
  {
    /* P3W-18: single mode's "Read X." line */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    const note = env.inputs.sid.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('P3W-18: "Read FC1-0589C." under the button after a read', note && note.textContent === 'Read FC1-0589C.', note && note.textContent);
    env.inputs.sid.value = 'FC1-0589C';
    env.inputs.sid.fire('input');
    check('...stays while the box holds that value', !!note && note.textContent === 'Read FC1-0589C.');
    env.inputs.sid.value = 'FC3-0179J';
    env.inputs.sid.fire('input');
    check('...and clears once the person types another value', !!note && note.textContent === '', note && note.textContent);
  }
  {
    /* P3W-21: a format name that is also a key every object has */
    const env = boot();
    env.press();
    await until(() => /Point the camera/.test(env.status() || ''));
    let calls = 0;
    env.scene = () => (++calls === 1 ? { text: 'FC1-0589C', format: 'constructor' } : null);
    await until(() => !env.dialog(), 1500);
    check('P3W-21: a format named "constructor" is not taken for a 1D code: one read is enough',
      env.inputs.sid.value === 'FC1-0589C' && env.NS.scanner.isLinear('constructor') === false, env.inputs.sid.value);
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    /* CF-1 with one code; P3W-1: two codes for one ID in one frame (one printed in lower case, which the rule reads as the same ID) */
    const env = rackEnv();
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    const a = env.id(1);
    env.scene = [{ text: a, format: 'QRCode', x: 100, y: 50, w: 30, h: 30 }, { text: a.toLowerCase(), format: 'QRCode', x: 300, y: 50, w: 30, h: 30 }];
    await until(() => env.members().length >= 1 && /was in the field already/.test(env.status() || ''));
    check('P3W-1: (the rule reads the lower-case code as the same ID)', env.status() === 'Read ' + a + ', QR code. 1 code added. 1 was in the field already.', env.status());
    check('P3W-1: two codes for one ID in one frame put it in once', env.inputs.rack.value === a, [env.inputs.rack.value, env.status()]);
    env.btn('Done').fire('click');
    const note = env.inputs.rack.parentNode.children.find((c) => c.className === 'uv-scan-note');
    check('CF-1: one code in: "Added 1 code."', !!note && note.textContent === 'Added 1 code.', note && note.textContent);
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.btn('Done').fire('click');
    check('...and when nothing goes in, no line', note.textContent === '', note.textContent);
  }
  {
    /* P3W-1 with no rule: the same code twice in one frame, once with a space after it */
    const env = rackEnv({ noRule: true });
    env.press('rack');
    await until(() => /Point the camera/.test(env.status() || ''));
    env.scene = [{ text: 'AB12', format: 'QRCode', x: 100, y: 50, w: 30, h: 30 }, { text: 'AB12 ', format: 'QRCode', x: 300, y: 50, w: 30, h: 30 }];
    await until(() => env.members().length >= 1 && /Already in this field/.test(env.status() || ''));
    check('P3W-1: with no rule, one code read twice in a frame goes in once', env.inputs.rack.value === 'AB12', [env.inputs.rack.value, env.status()]);
    env.btn('Done').fire('click');
  }
  Date.now = realNow2;

  // ---- 18) UX review 2026-12-05 (reports/scan-ux-review-2026-12-05.md): the cheap wins and tap-to-pick -----------------------
  const SINGLE = [{ type: 'single', fields: ['sid'] }];
  /* a rule that knows the shape of its IDs: the scanner can tell a code that is no ID at all */
  const SHAPED = [{ type: 'single', fields: ['sid'], idPattern: 'FC[0-9]-[0-9]{4}[0-9A-Z]' }];
  const POINT = (env) => /Point the camera/.test(env.status() || '');
  /* the picture box at a size, so codes can be drawn on it: 560 x 340, a computer's dialog */
  const sized = (env) => { const st = env.find(env.dialog(), (x) => /uvcam-stage/.test(x.className))[0]; st.clientWidth = 560; st.clientHeight = 340; return st; };
  const shownBtn = (env, text) => { const d = env.dialog(); return d ? env.find(d, (x) => x.tagName === 'BUTTON' && x.textContent === text && !x.hidden)[0] || null : null; };
  const targets = (root) => root.children.filter((x) => /uvcam-pick\b/.test(x.className));
  /* the device's storage (localStorage), as a map */
  const store = () => { const m = {}; return { m, getItem: (k) => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); }, removeItem: (k) => { delete m[k]; } }; };
  {
    /* U-2: one count for both views, and which formats wait for a second look */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    let looks = 0;
    env.scene = () => (++looks <= 2 ? { text: 'TB-0044', format: 'Code39' } : null);
    await until(() => !env.dialog(), 1500);
    check('U-2: a Code 39 code read on two looks in a row, one in each view, is taken', env.inputs.sid.value === 'TB-0044', looks);
    const sc = env.NS.scanner;
    check('U-2: Codabar, Code 39 and ITF wait for a second look; Code 128, EAN-13 and 2D codes do not',
      sc.twoReads('Code39') && sc.twoReads('Codabar') && sc.twoReads('ITF') && sc.twoReads('ITF14') && !sc.twoReads('Code128') && !sc.twoReads('EAN13')
      && !sc.twoReads('QRCode') && !sc.twoReads('constructor') && sc.isLinear('Code128') && sc.isLinear('DataBarExp') && !sc.isLinear('QRCode'));
    check('U-23: the QR names come from the wording, the rest are names', sc.formatName('MicroQRCode') === 'Micro QR code' && sc.formatName('RMQRCode') === 'rMQR code'
      && sc.formatName('QRCodeModel2') === 'QR code' && sc.formatName('ITF14') === 'ITF-14' && sc.formatName('DataBarExp') === 'DataBar Expanded');
    if (env.dialog()) env.btn('Close').fire('click');
  }
  {
    /* U-4, decision 8: single mode refuses a code in which the field's rule finds no ID */
    const env = boot({ rules: SHAPED });
    env.press();
    await until(() => POINT(env));
    env.scene = { text: 'https://example.org/lot/42', format: 'QRCode' };
    await until(() => /not an ID for this field/.test(env.status() || ''));
    const d0 = env.decodes.length;
    await until(() => env.decodes.length >= d0 + 6);
    check('U-4: a URL in a field of IDs is refused, the camera stays on, the box is unchanged',
      env.inputs.sid.value === '' && env.dialog() !== null && env.tracks.some((t) => !t.stopped), env.status());
    check('...with the low tone once, not on every look', JSON.stringify(env.tones) === '[220]', env.tones);
    env.scene = [{ text: 'https://example.org/lot/42', format: 'QRCode' }, { text: 'FC1-0589C', format: 'DataMatrix' }];
    await until(() => !env.dialog());
    check('...the ID beside it goes in: the URL does not count as a second code', env.inputs.sid.value === 'FC1-0589C', env.inputs.sid.value);
  }
  {
    const env = boot({ rules: SHAPED });
    env.press();
    await until(() => POINT(env));
    env.scene = { text: 'FC1-0589X', format: 'QRCode' };
    await until(() => !env.dialog());
    check('U-4: an ID with a wrong check character is still an ID: it goes in, and the field\'s check says so', env.inputs.sid.value === 'FC1-0589X', env.status());
    const e2 = boot({ rules: SINGLE });
    e2.press();
    await until(() => POINT(e2));
    e2.scene = { text: 'https://example.org/lot/42', format: 'QRCode' };
    await until(() => !e2.dialog());
    check('U-4: a rule with no ID shape cannot tell a URL from an ID: it goes in, and the check under the box flags it', e2.inputs.sid.value === 'https://example.org/lot/42', e2.status());
  }
  {
    /* U-4: two IDs inside the aiming frame: the picture holds still, each is numbered on it, a tap puts that one in */
    const env = boot({ rules: SINGLE });
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    env.scene = (img) => (img.draw[3] === 1280
      ? [{ text: 'FC1-0589C', format: 'QRCode', x: 560, y: 330, w: 80, h: 80 }, { text: 'FC3-0179J', format: 'DataMatrix', x: 720, y: 390, w: 60, h: 60 }] : []);
    await until(() => /2 IDs are inside the frame/.test(env.status() || ''));
    const d = env.dialog(), marks = targets(stage);
    const s = Math.max(560 / 1280, 340 / 720);
    const at = (x, y) => [Math.round(280 + (x - 640) * s) + 'px', Math.round(170 + (y - 360) * s) + 'px'];
    check('U-4: the picture holds still, the camera stays on, nothing goes in yet', /uvcam-frozen/.test(d.className) && env.inputs.sid.value === '' && env.tracks.some((t) => !t.stopped), d.className);
    check('...each ID is a numbered target on the picture, over its code', marks.length === 2 && marks[0].style.left === at(560, 330)[0] && marks[0].style.top === at(560, 330)[1]
      && marks[1].style.left === at(720, 390)[0] && marks[1].style.top === at(720, 390)[1] && marks[0].children[0].textContent === '1' && marks[1].children[0].textContent === '2',
      marks.map((m) => [m.style.left, m.style.top]));
    check('...44 px to a side at least, out of the Tab order (the list is the keyboard\'s way)', parseInt(marks[1].style.width, 10) >= 44 && parseInt(marks[1].style.height, 10) >= 44
      && marks[0].getAttribute('tabindex') === '-1' && marks[0].getAttribute('aria-hidden') === 'true');
    check('...the same IDs in a list under it, in the same order, focus on the first', !!env.btn('FC1-0589C, QR code') && !!env.btn('FC3-0179J, Data Matrix') && env.focused === env.btn('FC1-0589C, QR code'));
    check('...the zoom is put away while the picture holds still', /\.uvcam-frozen \.uvcam-zoom\{display:none\}|\.uvcam-frozen \.uvcam-zoom\{display:none/.test(env.doc.getElementById('uvcam-style').textContent));
    const decoded = env.decodes.length;
    await sleep(250);
    check('...no more looks while the person chooses', env.decodes.length === decoded, env.decodes.length - decoded);
    marks[1].fire('click');
    check('...a tap on the second puts it in at once', env.inputs.sid.value === 'FC3-0179J', env.inputs.sid.value);
    const green = stage.children.filter((x) => /uvcam-mark\b/.test(x.className));
    check('...a green box stays on it, the targets gone, before the dialog closes (U-7)', green.length === 1 && green[0].style.left === at(720, 390)[0] && targets(stage).length === 0 && env.dialog() !== null);
    await until(() => !env.dialog());
    check('...then the dialog closes and focus is back in the box', !env.dialog() && env.focused === env.inputs.sid);
  }
  {
    /* U-4 by keyboard: Back to the camera, and the list */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    const two = [{ text: 'A1', format: 'QRCode', x: 600, y: 360, w: 60, h: 60 }, { text: 'B2', format: 'QRCode', x: 700, y: 360, w: 60, h: 60 }];
    env.scene = (img) => (img.draw[3] === 1280 ? two : []);
    await until(() => /2 IDs are inside the frame/.test(env.status() || ''));
    env.btn('Back to the camera').fire('click');
    check('U-4: Back to the camera lets the picture run, takes the targets off, and focus goes to Close',
      !/uvcam-frozen/.test(env.dialog().className) && targets(stage).length === 0 && env.focused && env.focused.textContent === 'Close' && !env.btn('A1, QR code'));
    const d0 = env.decodes.length;
    await until(() => /Move closer/.test(env.status() || '') && env.decodes.length >= d0 + 4);
    check('...the same two in view are not offered again', !env.btn('A1, QR code') && env.inputs.sid.value === '', env.status());
    env.scene = (img) => (img.draw[3] === 1280 ? two.concat([{ text: 'C3', format: 'QRCode', x: 650, y: 420, w: 60, h: 60 }]) : []);
    await until(() => /3 IDs are inside the frame/.test(env.status() || ''));
    check('...a new set is offered', !!env.btn('C3, QR code') && targets(stage).length === 3);
    const list = env.find(env.dialog(), (x) => /uvcam-choices/.test(x.className))[0];
    const named = list && list.getAttribute('aria-labelledby');
    check('...the list is named by the question over it, said once (review Info)', !!named && list.getAttribute('aria-label') === null
      && !!env.doc.getElementById(named) && env.doc.getElementById(named).textContent === 'Which ID goes in the field?', named);
    env.btn('C3, QR code').fire('click');
    await until(() => !env.dialog());
    check('...a choice from the list goes in', env.inputs.sid.value === 'C3', env.inputs.sid.value);
  }
  {
    /* U-4: an ID still waiting for its second look holds the other back: it may be the next tube's */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    sized(env);
    env.scene = (img) => (img.draw[3] === 1280
      ? [{ text: 'A1', format: 'QRCode', x: 600, y: 360, w: 60, h: 60 }, { text: 'B2', format: 'Code39', x: 700, y: 360, w: 90, h: 40 }] : []);
    await until(() => /2 IDs are inside the frame/.test(env.status() || '') || env.inputs.sid.value !== '');
    check('U-4: a QR ID beside a Code 39 ID not yet read twice is not taken alone: both are offered once both count',
      env.inputs.sid.value === '' && !!env.btn('A1, QR code') && !!env.btn('B2, Code 39'), [env.inputs.sid.value, env.status()]);
    env.btn('Close').fire('click');
  }
  {
    /* U-4: codes the enlarged centre look finds are drawn where they are on the screen */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    env.scene = (img) => (img.draw[3] === 640
      ? [{ text: 'A1', format: 'QRCode', x: 540, y: 360, w: 80, h: 80 }, { text: 'B2', format: 'QRCode', x: 740, y: 400, w: 80, h: 80 }] : []);
    await until(() => /2 IDs are inside the frame/.test(env.status() || ''));
    const m = targets(stage), s = Math.max(560 / 1280, 340 / 720);
    /* the centre look is the middle half of the frame drawn at twice the size: a picture pixel is half a frame pixel */
    const at = (x, y) => [Math.round(280 + (x - 640) * s / 2) + 'px', Math.round(170 + (y - 360) * s / 2) + 'px'];
    check('U-4: a target for a code found in the enlarged centre sits over that code on the screen, at its size',
      m.length === 2 && m[0].style.left === at(540, 360)[0] && m[0].style.top === at(540, 360)[1] && m[1].style.left === at(740, 400)[0]
      && m[1].style.top === at(740, 400)[1] && m[0].style.width === Math.round(Math.max(44, 80 * s / 2 + 12)) + 'px', m.map((x) => [x.style.left, x.style.top, x.style.width]));
    env.btn('Close').fire('click');
  }
  {
    /* U-4 on a webcam, whose picture is mirrored on the screen: the numbers run as the person sees the codes */
    const env = boot({ settings: { deviceId: 'cam-user', facingMode: 'user' } });
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    env.scene = (img) => (img.draw[3] === 1280
      ? [{ text: 'A1', format: 'QRCode', x: 600, y: 360, w: 60, h: 60 }, { text: 'B2', format: 'QRCode', x: 700, y: 360, w: 60, h: 60 }] : []);
    await until(() => /2 IDs are inside the frame/.test(env.status() || ''));
    const m = targets(stage), s = Math.max(560 / 1280, 340 / 720);
    const choices = env.find(env.dialog(), (x) => x.tagName === 'BUTTON' && /uvcam-choice\b/.test(x.className)).map((b) => b.textContent);
    check('U-4: on a mirrored webcam, number 1 is the code on the left of the screen, in the list too',
      m.length === 2 && m[0].style.left === Math.round(560 - (280 + (700 - 640) * s)) + 'px' && m[1].style.left === Math.round(560 - (280 + (600 - 640) * s)) + 'px'
      && choices.join('|') === 'B2, QR code|A1, QR code', [m.map((x) => x.style.left), choices]);
    env.btn('Close').fire('click');
  }
  /* two IDs inside the frame, for the review's tests of a choice */
  const TWO = [{ text: 'A1', format: 'QRCode', x: 600, y: 360, w: 60, h: 60 }, { text: 'B2', format: 'QRCode', x: 700, y: 360, w: 60, h: 60 }];
  const PICK2 = (env) => /2 IDs are inside the frame/.test(env.status() || '');
  const OFF = (env) => /turned off after a minute/.test(env.status() || '');
  {
    /* review L3: the held picture is read once more, and each number sits on its code there */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    let whole = 0;
    const placed = (dx) => [{ text: 'A1', format: 'QRCode', x: 560 + dx, y: 330, w: 80, h: 80 }, { text: 'B2', format: 'QRCode', x: 720 + dx, y: 390, w: 60, h: 60 }];
    env.scene = (img) => (img.draw[3] === 1280 ? placed(++whole > 1 ? 40 : 0) : []);
    await until(() => PICK2(env));
    const d0 = env.decodes.length;
    await sleep(250);
    const s = Math.max(560 / 1280, 340 / 720);
    const at = (x, y) => [Math.round(280 + (x - 640) * s) + 'px', Math.round(170 + (y - 360) * s) + 'px'];
    const m = targets(stage);
    check('review L3: the held picture is read once, no more', whole === 2 && env.decodes.length === d0, [whole, env.decodes.length - d0]);
    check('...the numbers move onto the codes where the held picture shows them', m.length === 2 && m[0].style.left === at(600, 330)[0] && m[1].style.left === at(760, 390)[0]
      && m[1].style.top === at(760, 390)[1] && m[0].children[0].textContent === '1', m.map((x) => [x.style.left, x.style.top]));
    m[1].fire('click');
    const green = stage.children.filter((x) => /uvcam-mark\b/.test(x.className));
    check('...a tap puts that one in, the green box where it was tapped', env.inputs.sid.value === 'B2' && green.length === 1 && green[0].style.left === at(760, 390)[0]);
    await until(() => !env.dialog());
  }
  {
    const env = boot();
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    let whole = 0;
    env.scene = (img) => (img.draw[3] === 1280 ? (++whole > 1 ? [{ text: 'A1', format: 'QRCode', x: 640, y: 330, w: 80, h: 80 }]
      : [{ text: 'A1', format: 'QRCode', x: 560, y: 330, w: 80, h: 80 }, { text: 'B2', format: 'QRCode', x: 720, y: 390, w: 60, h: 60 }]) : []);
    await until(() => PICK2(env));
    await sleep(100);
    const s = Math.max(560 / 1280, 340 / 720), m = targets(stage);
    check('review L3: an ID the held picture does not show again: every number stays where it was read', m.length === 2
      && m[0].style.left === Math.round(280 + (560 - 640) * s) + 'px' && m[1].style.left === Math.round(280 + (720 - 640) * s) + 'px', m.map((x) => x.style.left));
    env.btn('Close').fire('click');
  }
  {
    /* the numbers are drawn once the list is in: the list takes room from the picture (found in the browser check of review L3) */
    const env = boot();
    let ro = null;
    env.win.ResizeObserver = class { constructor(cb) { this.cb = cb; ro = this; } observe(el) { this.el = el; } disconnect() { this.off = true; } };
    env.press();
    await until(() => POINT(env));
    const st = env.find(env.dialog(), (x) => /uvcam-stage/.test(x.className))[0];
    const panel = () => env.find(env.dialog(), (x) => /uvcam-pickpanel/.test(x.className))[0];
    let tall = 500;
    st.clientWidth = 560;
    Object.defineProperty(st, 'clientHeight', { get: () => (panel() && !panel().hidden ? 340 : tall), configurable: true });
    let whole = 0;
    /* the held picture shows only one of the two again, so the second read moves nothing */
    env.scene = (img) => (img.draw[3] === 1280 ? (++whole > 1 ? [{ text: 'A1', format: 'QRCode', x: 560, y: 330, w: 80, h: 80 }]
      : [{ text: 'A1', format: 'QRCode', x: 560, y: 330, w: 80, h: 80 }, { text: 'B2', format: 'QRCode', x: 720, y: 390, w: 60, h: 60 }]) : []);
    await until(() => PICK2(env));
    const top = (h, y) => Math.round(h / 2 + (y - 360) * Math.max(560 / 1280, h / 720)) + 'px';
    let m = targets(st);
    check('the numbers are placed on the picture as it is once the list of IDs is under it', m.length === 2 && m[0].style.top === top(340, 330) && m[1].style.top === top(340, 390),
      m.map((x) => x.style.top));
    check('...the camera watches the picture box\'s size', !!ro && ro.el === st);
    Object.defineProperty(st, 'clientHeight', { get: () => 400, configurable: true });
    ro.cb();
    m = targets(st);
    check('...and the numbers follow when the box changes size', m.length === 2 && m[0].style.top === top(400, 330) && m[1].style.top === top(400, 390), m.map((x) => x.style.top));
    env.btn('Close').fire('click');
    check('...the watch ends with the dialog', ro.off === true);
  }
  {
    /* review M1: the minute with nothing read runs while a choice waits */
    const env = boot({ timing: { idle: 600 } });
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    env.scene = (img) => (img.draw[3] === 1280 ? TWO : []);
    await until(() => PICK2(env));
    await until(() => OFF(env), 3000);
    const d = env.dialog();
    check('review M1: a choice left waiting: the camera turns off, the picture lets go, the list goes, focus on Close',
      env.tracks.every((t) => t.stopped) && /uvcam-paused/.test(d.className) && !/uvcam-frozen/.test(d.className) && targets(stage).length === 0
      && !env.btn('A1, QR code') && !!env.focused && env.focused.textContent === 'Close', [env.status(), d.className]);
    shownBtn(env, 'Turn the camera on').fire('click');
    await until(() => PICK2(env));
    check('...turned on again, the same IDs are offered again: the person never went back from them', !!env.btn('A1, QR code') && targets(stage).length === 2, env.status());
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ timing: { idle: 600 } });
    env.press();
    await until(() => POINT(env));
    env.scene = (img) => (photoOnly(img) ? [{ text: 'FC1-0589C', format: 'QRCode' }, { text: 'FC3-0179J', format: 'QRCode' }] : null);
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_rack.jpg' }];
    fileInput.fire('change');
    await until(() => /The photo holds 2 IDs/.test(env.status() || ''));
    await until(() => OFF(env), 3000);
    check('review M1: a photo\'s list left waiting: the camera still turns off, the list stays', env.tracks.every((t) => t.stopped) && !!env.btn('FC1-0589C, QR code'), env.status());
    shownBtn(env, 'Turn the camera on').fire('click');
    await until(() => env.tracks.some((t) => !t.stopped));
    await sleep(60);
    check('...turned on again, the list keeps its words (review M2)', /The photo holds 2 IDs/.test(env.status() || '') && !!env.btn('FC1-0589C, QR code'), env.status());
    env.btn('FC3-0179J, QR code').fire('click');
    await until(() => !env.dialog());
    check('...and a choice from it still goes in', env.inputs.sid.value === 'FC3-0179J', env.inputs.sid.value);
  }
  {
    const env = boot({ decoderFails: 'NetworkError', timing: { idle: 300 } });
    env.press();
    await until(() => /did not load/.test(env.status() || ''));
    await until(() => OFF(env), 2500);
    check('review M1: the reader did not load and nothing was pressed: the camera still turns off, Reload the code reader stays',
      env.tracks.every((t) => t.stopped) && !!shownBtn(env, 'Reload the code reader') && !!shownBtn(env, 'Turn the camera on'), env.status());
    env.btn('Close').fire('click');
  }
  {
    /* review M2: the camera stops and starts while a choice waits (the photo picker hid the page) */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    const stage = sized(env);
    env.scene = (img) => (img.draw[3] === 1280 ? TWO : []);
    await until(() => PICK2(env));
    env.btn('Use a photo instead').fire('click');
    env.doc.visibilityState = 'hidden';
    env.doc.fire('visibilitychange');
    check('review M2: the picker hides the page: the camera stops, the dialog waits', env.tracks.every((t) => t.stopped) && env.dialog() !== null);
    env.scene = () => [];
    env.doc.visibilityState = 'visible';
    env.doc.fire('visibilitychange');
    await until(() => POINT(env));
    const d0 = env.decodes.length;
    await until(() => env.decodes.length >= d0 + 2);
    check('review M2: back with no photo: the choice goes with the held picture, and the camera reads again',
      !env.btn('A1, QR code') && !/uvcam-frozen/.test(env.dialog().className) && targets(stage).length === 0 && POINT(env), env.status());
    env.scene = (img) => (img.draw[3] === 1280 ? TWO : []);
    await until(() => PICK2(env));
    check('...the same IDs are offered again', !!env.btn('A1, QR code') && targets(stage).length === 2);
    env.btn('Close').fire('click');
  }
  {
    /* review M3: two codes refused for different reasons, reported in turn: one low tone, one reason on the line */
    const env = boot({ rules: SHAPED });
    env.press();
    await until(() => POINT(env));
    const url = { text: 'https://example.org/lot/42', format: 'QRCode' }, broken = { text: 'AB\ncd', format: 'QRCode' };
    let k = 0;
    const said = [];
    env.scene = () => { if (k++ > 1) said.push(env.status()); return k % 2 ? [url, broken] : [broken, url]; };
    await until(() => said.length >= 6);
    check('review M3: codes refused for different reasons: one low tone', JSON.stringify(env.tones) === '[220]', env.tones);
    check('...and the line keeps one reason, not each in turn', said.every((x) => x === said[0]) && /not an ID for this field/.test(said[0]), said);
    env.btn('Close').fire('click');
  }
  {
    /* review M3: each view sees another refused code */
    const env = boot({ rules: SHAPED });
    env.press();
    await until(() => POINT(env));
    const url = { text: 'https://example.org/lot/42', format: 'QRCode' }, broken = { text: 'AB\ncd', format: 'QRCode' };
    let k = 0;
    const said = [];
    env.scene = (img) => { if (k++ > 1) said.push(env.status()); return img.draw[3] === 1280 ? [url] : [broken]; };
    await until(() => said.length >= 6);
    check('review M3: the whole picture and its centre each see another refused code: one low tone, one reason',
      JSON.stringify(env.tones) === '[220]' && said.every((x) => x === said[0]) && /not an ID for this field/.test(said[0]), [env.tones, said]);
    env.scene = () => [broken];
    await until(() => /line break/.test(env.status() || ''), 3000);
    check('...once the first is gone for 1.5 s, the other\'s reason shows, with its own tone', /line break/.test(env.status() || '') && JSON.stringify(env.tones) === '[220,220]', [env.status(), env.tones]);
    env.btn('Close').fire('click');
  }
  {
    /* review L1: the reader stops answering on a photo: the reader is at fault, not the picture */
    const env = boot();
    env.press();
    await until(() => POINT(env));
    const sd = env.NS.scanDecoder, real = sd.decodeAll;
    sd.decodeAll = (img, max) => (photoOnly(img) ? Promise.reject(Object.assign(new Error('x'), { name: 'StalledError' })) : real.call(sd, img, max));
    const fileInput = env.find(env.dialog(), (x) => x.type === 'file')[0];
    fileInput.files = [{ name: 'IMG_1.jpg' }];
    fileInput.fire('change');
    await until(() => /stopped answering/.test(env.status() || ''));
    const reload = shownBtn(env, 'Reload the code reader');
    check('review L1: a photo the reader never answered: the reader stopped, Reload the code reader, a low tone; the picture is not blamed',
      !!reload && !/cannot be read here/.test(env.status()) && JSON.stringify(env.tones) === '[220]', [env.status(), env.tones]);
    const d0 = env.decodes.length;
    await sleep(250);
    check('...the camera\'s looks stop with the reader', env.decodes.length === d0, env.decodes.length - d0);
    sd.decodeAll = real;
    reload.fire('click');
    await until(() => POINT(env));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('...reloaded, it reads', env.inputs.sid.value === 'FC1-0589C');
  }
  {
    /* review L2: the camera's Try again and the reader's button, both on at once, are told apart */
    const env = boot({ cameraError: 'NotAllowedError', decoderFails: 'NetworkError' });
    env.press();
    await until(() => !!shownBtn(env, 'Reload the code reader') && !!shownBtn(env, 'Try again'));
    check('review L2: a refused camera and a reader that did not load: two buttons, two names', !!shownBtn(env, 'Try again') && !!shownBtn(env, 'Reload the code reader'));
    env.btn('Close').fire('click');
  }
  {
    /* review L4: a code back in view takes the hint away, even one outside the frame */
    const env = boot({ timing: { hint: 150 } });
    env.press();
    await until(() => POINT(env));
    sized(env);
    await until(() => /No code found yet/.test(env.status() || ''), 2000);
    check('the hint says to change the zoom (it may be too far in or too far out)', /or change the zoom\.$/.test(env.status()), env.status());
    env.scene = (img) => (img.draw[3] === 1280 ? [{ text: 'FC1-0589C', format: 'QRCode', x: 30, y: 30, w: 40, h: 40 }] : []);
    await until(() => POINT(env));
    check('review L4: a code in view outside the frame takes the hint away, and does not go in', POINT(env) && env.inputs.sid.value === '', env.status());
    env.btn('Close').fire('click');
  }
  {
    /* review L5: a control under the focus that hides takes the focus to Close */
    const env = boot({ timing: { idle: 300 } });
    env.press();
    await until(() => POINT(env));
    env.btn('2×').focus();
    await until(() => OFF(env), 2500);
    check('review L5: focus on the zoom when the camera turns off: it moves to Close', !!env.focused && env.focused.textContent === 'Close', env.focused && env.focused.textContent);
    env.btn('Close').fire('click');
    const e2 = boot({ devices: TWO_CAMS });
    e2.press();
    await until(() => POINT(e2) && e2.btn('Switch camera') && !e2.btn('Switch camera').hidden);
    sized(e2);
    const sw = e2.btn('Switch camera');
    e2.scene = (img) => (img.draw[3] === 1280 ? TWO : []);
    await until(() => PICK2(e2));
    check('...Switch camera hides while the picture holds still', sw.hidden === true);
    e2.btn('Back to the camera').fire('click');
    check('...and shows again with the camera running', sw.hidden === false);
    e2.btn('Close').fire('click');
  }
  {
    /* review H1: a rule whose "when" is false now refuses no code by its shape */
    const rules = [{ type: 'single', fields: ['sid'], idPattern: 'FC[0-9]-[0-9]{4}[0-9A-Z]', when: "[stype]='1'" }];
    const env = boot({ rules, fields: [{ name: 'sid', label: 'Specimen ID' }, { name: 'stype', value: '2' }] });
    env.press();
    await until(() => POINT(env));
    env.scene = { text: 'https://example.org/lot/42', format: 'QRCode' };
    await until(() => !env.dialog());
    check('review H1: the rule does not apply now ("when" false): a code of another shape goes in', env.inputs.sid.value === 'https://example.org/lot/42', env.status());
    const e2 = boot({ rules, fields: [{ name: 'sid', label: 'Specimen ID' }, { name: 'stype', value: '1' }] });
    e2.press();
    await until(() => POINT(e2));
    e2.scene = { text: 'https://example.org/lot/42', format: 'QRCode' };
    await until(() => /not an ID for this field/.test(e2.status() || ''));
    check('...the same rule with "when" true refuses it', e2.inputs.sid.value === '' && e2.dialog() !== null, e2.status());
    e2.btn('Close').fire('click');
  }
  {
    /* U-12: a hint when nothing is in view */
    const env = boot({ timing: { hint: 150 } });
    env.press();
    await until(() => POINT(env));
    await until(() => /No code found yet/.test(env.status() || ''), 2000);
    check('U-12: nothing in view for a while: a hint on distance and light', /10 to 20 cm/.test(env.status() || ''), env.status());
    env.btn('Close').fire('click');
    const e2 = rackEnv({ boot: { timing: { hint: 150 } } });
    e2.press('rack');
    await until(() => POINT(e2));
    e2.scene = [{ text: e2.id(1), format: 'QRCode', x: 100, y: 100, w: 40, h: 40 }];
    await until(() => e2.members().length === 1);
    e2.scene = null;
    await sleep(450);
    check('...and none once a code went in (multiple mode moves from rack to rack)', !/No code found yet/.test(e2.status() || ''), e2.status());
    e2.btn('Done').fire('click');
  }
  {
    /* U-13: the camera turns off after a while with nothing read and nothing pressed */
    const env = boot({ timing: { idle: 300 } });
    env.press();
    await until(() => POINT(env));
    await until(() => /turned off after a minute/.test(env.status() || ''), 2500);
    check('U-13: nothing read, nothing pressed: the camera turns off, the dialog stays open and says so',
      env.tracks.every((t) => t.stopped) && env.dialog() !== null && /uvcam-paused/.test(env.dialog().className), env.status());
    const on = shownBtn(env, 'Turn the camera on');
    check('...with a button that turns it on again', !!on);
    const asks = env.gum.length;
    on.fire('click');
    await until(() => POINT(env));
    check('...which asks for the camera again and hides itself', env.gum.length === asks + 1 && on.hidden === true && env.tracks.some((t) => !t.stopped));
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ timing: { idle: 300 } });
    env.press();
    await until(() => POINT(env));
    const d = env.dialog();
    const iv = setInterval(() => d.fire('keydown', { key: 'Shift' }), 80);
    await sleep(800);
    clearInterval(iv);
    check('U-13: a key in the dialog is the person at work: the camera stays on', env.tracks.some((t) => !t.stopped) && !/turned off/.test(env.status() || ''), env.status());
    env.btn('Close').fire('click');
  }
  {
    /* U-18: the reader again, in the dialog; its button is named apart from the camera's Try again (review L2) */
    const env = boot({ decoderFails: 'NetworkError', decoderFailsOnce: true });
    env.press();
    await until(() => /did not load/.test(env.status() || ''));
    const again = shownBtn(env, 'Reload the code reader');
    check('U-18: the reader did not load: the dialog offers Reload the code reader', !!again && /press Reload the code reader/.test(env.status()) && !shownBtn(env, 'Try again'), env.status());
    again.fire('click');
    await until(() => POINT(env));
    check('...which loads it again in the same dialog, and hides itself', env.inits === 2 && again.hidden === true, env.inits);
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('...then a code goes in', env.inputs.sid.value === 'FC1-0589C');
    const e2 = boot({ decoderFails: true });
    e2.press();
    await until(() => /not available on this server/.test(e2.status() || ''));
    check('...a server that forbids WebAssembly gets no Reload the code reader: it would fail the same way', !shownBtn(e2, 'Reload the code reader'));
    e2.btn('Close').fire('click');
  }
  {
    const o = { cameraError: 'NotAllowedError' };
    const env = boot(o);
    env.press();
    await until(() => /refused/.test(env.status() || ''));
    const again = shownBtn(env, 'Try again');
    check('U-18: the camera refused: where to allow it, and Try again', !!again && /icon to the left of the address/.test(env.status()), env.status());
    o.cameraError = null;
    again.fire('click');
    await until(() => POINT(env));
    check('...once allowed, Try again opens the camera in the same dialog', env.gum.length === 2 && env.tracks.some((t) => !t.stopped) && again.hidden === true
      && !/uvcam-off/.test(env.dialog().className));
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('...and reads', env.inputs.sid.value === 'FC1-0589C');
  }
  for (const [ua, re, what] of [['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)', /Website Settings/, 'an iPhone'],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', /Website Settings/, 'an iPad that says it is a Mac'],
    ['Mozilla/5.0 (Linux; Android 15; Pixel 9)', /open Permissions/, 'an Android phone']]) {
    const env = boot({ cameraError: 'NotAllowedError', touch: /Mac/.test(ua) });
    navigator.userAgent = ua;
    env.press();
    await until(() => /refused/.test(env.status() || ''));
    check('U-18: on ' + what + ' the refusal names its own settings', re.test(env.status() || ''), env.status());
    env.btn('Close').fire('click');
  }
  {
    const env = boot({ cameraError: 'NotFoundError' });
    env.press();
    await until(() => /No camera was found/.test(env.status() || ''));
    check('U-18: no camera at all: no Try again', !shownBtn(env, 'Try again'));
    env.btn('Close').fire('click');
  }
  {
    /* U-11: the camera that read a code, and the zoom, kept on this device */
    const st = store();
    const env = boot({ devices: TWO_CAMS });
    env.win.localStorage = st;
    env.press();
    check('U-11: nothing kept yet: the first press asks for the back camera', env.gum[0].constraints.video.facingMode.ideal === 'environment' && !env.gum[0].constraints.video.deviceId);
    await until(() => POINT(env) && env.btn('Switch camera') && !env.btn('Switch camera').hidden);
    env.btn('Switch camera').fire('click');
    await until(() => env.gum.length === 2 && env.tracks.length === 2 && POINT(env));
    env.btn('2×').fire('click');
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('U-11: the camera that read the code, the way it faces and the zoom are kept', st.m['uv.scan.camera'] === 'cam-front' && st.m['uv.scan.facing'] === 'user' && st.m['uv.scan.zoom'] === '2', st.m);
    check('...and nothing else: no value, no picture', Object.keys(st.m).every((k) => k === 'uv.scan.camera' || k === 'uv.scan.facing' || k === 'uv.scan.zoom'), Object.keys(st.m));
    const e2 = boot({ devices: TWO_CAMS });
    e2.win.localStorage = st;
    e2.press();
    const v = e2.gum[0].constraints.video;
    check('...the next press asks for that camera first, as an ideal, then a camera facing the same way, not the back camera (review M4)',
      !!v.deviceId && v.deviceId.ideal === 'cam-front' && v.deviceId.exact === undefined && !!v.facingMode && v.facingMode.ideal === 'user' && v.facingMode.exact === undefined, v);
    await until(() => POINT(e2));
    check('...and opens at the zoom kept', e2.NS.camera.zoom() === 2 && e2.btn('2×').getAttribute('aria-pressed') === 'true');
    e2.btn('1×').fire('click');
    e2.btn('Close').fire('click');
    check('...a zoom back at 1 is not kept', st.m['uv.scan.zoom'] === undefined, st.m);
    const e3 = boot();
    e3.win.localStorage = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('full'); }, removeItem() {} };
    e3.press();
    await until(() => POINT(e3));
    e3.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !e3.dialog());
    check('...storage that refuses changes nothing: the scan works', e3.inputs.sid.value === 'FC1-0589C' && !e3.gum[0].constraints.video.deviceId);
    /* a camera that does not say which way it faces: its id alone is kept */
    const s4 = store();
    const e4 = boot({ settings: { deviceId: 'cam-usb', facingMode: undefined } });
    e4.win.localStorage = s4;
    s4.m['uv.scan.facing'] = 'user';
    e4.press();
    await until(() => POINT(e4));
    e4.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !e4.dialog());
    check('...a camera that names no direction: the id is kept, and a direction kept before is dropped', s4.m['uv.scan.camera'] === 'cam-usb' && s4.m['uv.scan.facing'] === undefined, s4.m);
    const e5 = boot();
    e5.win.localStorage = s4;
    e5.press();
    const v5 = e5.gum[0].constraints.video;
    check('...and the next press asks for it with no direction', v5.deviceId.ideal === 'cam-usb' && v5.facingMode === undefined, v5);
    await until(() => POINT(e5));
    e5.btn('Close').fire('click');
    /* a direction kept with no camera id is not used alone */
    const s6 = store();
    s6.m['uv.scan.facing'] = 'user';
    const e6 = boot();
    e6.win.localStorage = s6;
    e6.press();
    check('...a direction kept without a camera changes nothing: the back camera first', e6.gum[0].constraints.video.facingMode.ideal === 'environment' && !e6.gum[0].constraints.video.deviceId);
    await until(() => POINT(e6));
    e6.btn('Close').fire('click');
  }
  {
    /* U-7: the Sound button */
    const st = store();
    const env = boot();
    env.win.localStorage = st;
    env.press();
    await until(() => POINT(env));
    const snd = env.btn('Sound');
    check('U-7: a Sound button, on to start with', !!snd && snd.getAttribute('aria-pressed') === 'true');
    snd.fire('click');
    check('...turned off, it shows so and the choice is kept on this device', snd.getAttribute('aria-pressed') === 'false' && st.m['uv.scan.sound'] === 'off');
    env.scene = { text: 'FC1-0589C', format: 'QRCode' };
    await until(() => !env.dialog());
    check('...a read then makes no sound, and still buzzes', !env.tones && env.vibrations === 1 && env.inputs.sid.value === 'FC1-0589C', env.tones);
    const e2 = boot();
    e2.win.localStorage = st;
    e2.press();
    await until(() => POINT(e2));
    check('...the next scan starts with it off', e2.btn('Sound').getAttribute('aria-pressed') === 'false');
    e2.btn('Sound').fire('click');
    check('...turned on again, nothing is kept', st.m['uv.scan.sound'] === undefined, st.m);
    e2.btn('Close').fire('click');
  }
  {
    /* U-7: what each outcome sounds like, and the count on the picture */
    const env = rackEnv({ rule: { expectedIds: 4 } });
    env.press('rack');
    await until(() => POINT(env));
    const tally = () => env.find(env.dialog(), (x) => /uvcam-tally/.test(x.className))[0];
    check('U-7: the count against expectedIds is on the picture from the start, hidden from screen readers (the status line says it)', tally().textContent === '0 / 4' && tally().hidden === false && tally().getAttribute('aria-hidden') === 'true', tally().textContent);
    env.scene = [{ text: env.id(1), format: 'QRCode', x: 100, y: 100, w: 40, h: 40 }];
    await until(() => env.members().length === 1);
    env.scene = null;
    check('...a code in: one high tone, and "1 / 4" on the picture', JSON.stringify(env.tones) === '[880]' && tally().textContent === '1 / 4' && tally().hidden === false,
      [env.tones, tally().textContent]);
    env.typeBox().value = env.id(1);
    env.btn('Add').fire('click');
    check('...a code in the field already: two middle tones', JSON.stringify(env.tones) === '[880,660,660]', env.tones);
    env.typeBox().value = 'https://example.org/lot/42';
    env.btn('Add').fire('click');
    check('...a code refused: one low tone', JSON.stringify(env.tones) === '[880,660,660,220]', env.tones);
    env.btn('Undo last').fire('click');
    check('...Undo last takes the count back down', tally().textContent === '0 / 4', tally().textContent);
    env.btn('Done').fire('click');
  }
  {
    /* no expectedIds: no count on the picture until a code goes in, and none again after Undo last */
    const env = rackEnv({ noRule: true });
    env.press('rack');
    await until(() => POINT(env));
    const tally = () => env.find(env.dialog(), (x) => /uvcam-tally/.test(x.className))[0];
    check('U-7: with no expectedIds the picture shows no count before a code', tally().hidden === true && tally().textContent === '');
    env.scene = [{ text: 'AB12', format: 'QRCode', x: 100, y: 100, w: 40, h: 40 }];
    await until(() => env.inputs.rack.value === 'AB12');
    env.scene = null;
    check('...then the codes added: "1"', tally().hidden === false && tally().textContent === '1', tally().textContent);
    env.btn('Undo last').fire('click');
    check('...and none again after Undo last', tally().hidden === true && tally().textContent === '', tally().textContent);
    env.btn('Done').fire('click');
  }
  {
    const env = rackEnv({ rule: { expectedIds: 1 } });
    env.press('rack');
    await until(() => POINT(env));
    env.scene = [1, 2].map((k) => ({ text: env.id(k), format: 'QRCode', x: k * 100, y: 100, w: 40, h: 40 }));
    await until(() => /none was added/.test(env.status() || ''));
    const d0 = env.decodes.length;
    await until(() => env.decodes.length >= d0 + 6);
    check('U-7: a crowded frame, said again on every look, sounds once', JSON.stringify(env.tones) === '[220]', env.tones);
    env.btn('Done').fire('click');
  }
  {
    /* U-19: a survey says where the picture goes */
    const env = boot({ config: { context: 'survey' } });
    env.press();
    await until(() => env.dialog());
    const p = env.find(env.dialog(), (x) => /uvcam-privacy/.test(x.className))[0];
    check('U-19: on a survey the dialog says the camera picture stays on the device', !!p && /stays on this device/.test(p.textContent), p && p.textContent);
    env.btn('Close').fire('click');
    const e2 = boot();
    e2.press();
    await until(() => e2.dialog());
    check('...a data entry form does not', e2.find(e2.dialog(), (x) => /uvcam-privacy/.test(x.className)).length === 0);
    e2.btn('Close').fire('click');
  }
  {
    /* U-1: the controls stay on screen */
    const env = rackEnv();
    env.press('rack');
    await until(() => env.dialog());
    const box = env.find(env.dialog(), (x) => /uvcam-box/.test(x.className))[0];
    const side = box.children[2];
    check('U-1: under the picture one part holds the status line, the zoom, the list and the buttons, the buttons last',
      box.children.length === 3 && /uvcam-side/.test(side.className) && /uvcam-status/.test(side.children[0].className)
      && /uvcam-actions/.test(side.children[side.children.length - 1].className), box.children.map((c) => c.className));
    const css = env.doc.getElementById('uvcam-style').textContent;
    check('...the buttons stick to the bottom, and a phone on its side puts the picture beside the rest',
      /\.uvcam-actions\{position:sticky;bottom:0/.test(css) && /@media \(max-height:500px\) and \(min-width:500px\)/.test(css) && /grid-row:1 \/ span 2/.test(css));
    env.btn('Done').fire('click');
  }
  {
    /* U-23: the configuration warning in the page's language */
    const env = boot({ config: { scanWarnings: { sid: ['"scan" must be true or false.'] }, scannerText: { default: { 'engine.configWarning': 'Avertissement de configuration :' } } } });
    const line = env.all.find((e) => /-scanwarn$/.test(e.id || '') && e.parentNode);
    check('U-23: the warning under a field comes from the wording too', !!line && /Avertissement de configuration :/.test(line.textContent) && !/Validator configuration warning/.test(line.textContent), line && line.textContent);
  }

  console.log((fail ? 'FAILED' : 'OK') + ' — scanner_dom_js: ' + n + ' checks, ' + fail + ' failure(s)');
  process.exit(fail ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
