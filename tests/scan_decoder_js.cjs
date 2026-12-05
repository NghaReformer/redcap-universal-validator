/*
 * scan_decoder_js.cjs - js/scanner-worker.js with the real, vendored decoder.
 *
 * Runs js/scanner-worker.js in a Node vm sandbox shaped like a Web Worker
 * (importScripts, fetch, postMessage, ImageData, no document), starts it the
 * way js/scanner.js does, and decodes the committed corpus
 * (tests/scan_corpus/, written by tools/gen_scan_corpus.py from the label
 * sheet's symbols): a QR label, a turned Data Matrix cap, Code 128, Code 39,
 * an EAN-13 box at an angle, a photo-like QR code, a QR code too small for
 * the whole frame that reads in the scanner's enlarged centre, and a picture
 * with no code. Then the same file in page mode (scanDecoder), as when no
 * worker may start.
 *
 * Also checks that no request leaves for the reader's CDN, that a .wasm the
 * server does not serve is reported (not hung on), and that every format the
 * decoder names is one js/scanner.js knows (two reads for 1D codes). A fake
 * reader then checks what the worker asks of the real one, which the corpus
 * cannot show (review 2026-12-04, mutants W1 to W7): the .wasm URL it gives
 * locateFile, the cookies of its fetch, tryHarder, the symbol limit, the
 * symbols it drops, and a second start after a failed one.
 *
 * Run:  node tests/scan_decoder_js.cjs
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const zlib = require('zlib');

let n = 0, fail = 0;
function check(label, cond, got) {
  n++;
  if (!cond) { fail++; console.error('FAIL: ' + label + (got !== undefined ? ' (got ' + JSON.stringify(got) + ')' : '')); }
}
const ROOT = path.join(__dirname, '..');
const VENDOR = path.join(ROOT, 'js', 'vendor', 'zxing-wasm');
const BASE = 'https://redcap.example/modules/universal_validator_v9/';
const DECODER = BASE + 'js/vendor/zxing-wasm/zxing-reader.js?v=1';
const WASM = BASE + 'js/vendor/zxing-wasm/zxing_reader.wasm?v=1';
const FILES = { [DECODER]: path.join(VENDOR, 'zxing-reader.js'), [WASM]: path.join(VENDOR, 'zxing_reader.wasm') };

/* ---- PNG (8-bit grayscale, gray+alpha, RGB or RGBA, not interlaced) to RGBA ---- */
function readPng(file) {
  const b = fs.readFileSync(file);
  let p = 8, w = 0, h = 0, type = 0;
  const idat = [];
  while (p < b.length) {
    const len = b.readUInt32BE(p), kind = b.toString('latin1', p + 4, p + 8), d = b.subarray(p + 8, p + 8 + len);
    if (kind === 'IHDR') {
      w = d.readUInt32BE(0); h = d.readUInt32BE(4); type = d[9];
      if (d[8] !== 8 || d[12] !== 0) throw new Error(file + ': only 8-bit, non-interlaced PNG');
    } else if (kind === 'IDAT') idat.push(d);
    p += 12 + len;
  }
  const ch = { 0: 1, 4: 2, 2: 3, 6: 4 }[type];
  if (!ch) throw new Error(file + ': colour type ' + type);
  const raw = zlib.inflateSync(Buffer.concat(idat)), stride = w * ch, px = Buffer.alloc(stride * h);
  for (let y = 0; y < h; y++) {
    const f = raw[y * (stride + 1)], src = y * (stride + 1) + 1, row = y * stride, up = row - stride;
    for (let x = 0; x < stride; x++) {
      const a = x >= ch ? px[row + x - ch] : 0, c = y ? px[up + x] : 0, d = (x >= ch && y) ? px[up + x - ch] : 0;
      let v = raw[src + x];
      if (f === 1) v += a; else if (f === 2) v += c; else if (f === 3) v += (a + c) >> 1;
      else if (f === 4) { const q = a + c - d, pa = Math.abs(q - a), pb = Math.abs(q - c), pc = Math.abs(q - d); v += (pa <= pb && pa <= pc) ? a : (pb <= pc ? c : d); }
      px[row + x] = v & 255;
    }
  }
  const out = new Uint8ClampedArray(w * h * 4);
  for (let i = 0; i < w * h; i++) {
    const s = i * ch;
    if (ch === 1 || ch === 2) { out[i * 4] = out[i * 4 + 1] = out[i * 4 + 2] = px[s]; out[i * 4 + 3] = ch === 2 ? px[s + 1] : 255; }
    else { out[i * 4] = px[s]; out[i * 4 + 1] = px[s + 1]; out[i * 4 + 2] = px[s + 2]; out[i * 4 + 3] = ch === 4 ? px[s + 3] : 255; }
  }
  return { data: out, width: w, height: h };
}
/* The scanner's second look (js/camera.js frame(2)): the centre half, drawn back at full size. */
function centreTwice(img) {
  const { data, width: w, height: h } = img, cw = Math.floor(w / 2), ch = Math.floor(h / 2), x0 = Math.floor(w / 4), y0 = Math.floor(h / 4);
  const out = new Uint8ClampedArray(w * h * 4);
  for (let y = 0; y < h; y++) {
    const sy = y0 + (y + 0.5) * ch / h - 0.5, iy = Math.max(0, Math.floor(sy)), fy = sy - iy, iy1 = Math.min(h - 1, iy + 1);
    for (let x = 0; x < w; x++) {
      const sx = x0 + (x + 0.5) * cw / w - 0.5, ix = Math.max(0, Math.floor(sx)), fx = sx - ix, ix1 = Math.min(w - 1, ix + 1);
      for (let k = 0; k < 4; k++) {
        const a = data[(iy * w + ix) * 4 + k], b = data[(iy * w + ix1) * 4 + k], c = data[(iy1 * w + ix) * 4 + k], d = data[(iy1 * w + ix1) * 4 + k];
        out[(y * w + x) * 4 + k] = (a * (1 - fx) + b * fx) * (1 - fy) + (c * (1 - fx) + d * fx) * fy;
      }
    }
  }
  return { data: out, width: w, height: h };
}

class ImageData {
  constructor(data, width, height) {
    if (data.length !== width * height * 4) throw new RangeError('ImageData size');
    this.data = data; this.width = width; this.height = height; this.colorSpace = 'srgb';
  }
}
/* A sandbox shaped like a worker (or, with page, like a page holding the module's namespace). */
function sandbox(opts) {
  const requests = [], inits = [];
  const sb = {
    console, WebAssembly, TextDecoder, TextEncoder, URL, Uint8Array, Uint8ClampedArray, Promise, ImageData,
    setTimeout, clearTimeout, performance, Error, Object, Array, JSON, Math, RegExp, String, Number,
    location: { href: BASE + 'js/scanner-worker.js' },
    fetch(u, init) {
      requests.push(String(u));
      inits.push(init);
      if (opts.wasm404 && String(u) === WASM) return Promise.resolve({ ok: false, status: 404 });
      if (!FILES[u]) return Promise.reject(new Error('refused in the test: ' + u));
      const buf = fs.readFileSync(FILES[u]);
      return Promise.resolve({ ok: true, status: 200, arrayBuffer: () => Promise.resolve(buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength)) });
    },
    posted: [],
  };
  sb.self = sb; sb.globalThis = sb;
  vm.createContext(sb);
  const run = (u) => {
    requests.push(String(u));
    if (!FILES[u]) throw new Error('refused in the test: ' + u);
    if (opts.fake && u === DECODER) { vm.runInContext(FAKE_READER, sb, { filename: 'fake-reader.js' }); return; }
    vm.runInContext(fs.readFileSync(FILES[u], 'utf8'), sb, { filename: path.basename(FILES[u]) });
  };
  if (opts.page) {
    sb.window = sb;
    sb.INSPIREUniversalValidator = {};
    const headEl = { appendChild(s) { setTimeout(() => { try { run(s.src); s.onload(); } catch (e) { s.onerror(e); } }, 0); } };
    sb.document = { head: headEl, body: headEl, createElement: () => ({}) };
  } else {
    sb.importScripts = (u) => run(u);
    sb.postMessage = (m) => { sb.posted.push(m); if (sb._wait) sb._wait(m); };
  }
  vm.runInContext(fs.readFileSync(path.join(ROOT, 'js', 'scanner-worker.js'), 'utf8'), sb, { filename: 'scanner-worker.js' });
  return { sb, requests, inits };
}
/* A stand-in for the vendored reader: it keeps what the worker asks of it.
   self.FAIL_PREPARE fails the first start; self.FAKE_LIST is what a read finds. */
const FAKE_READER = `
if (!self.ZXingWASM) self.ZXingWASM = {
  calls: [], reads: [],
  prepareZXingModule(o) {
    this.calls.push(o);
    if (self.FAIL_PREPARE && this.calls.length === 1) return Promise.reject(Object.assign(new Error('Aborted(CompileError: blocked)'), { name: 'RuntimeError' }));
    return Promise.resolve({});
  },
  readBarcodes(img, o) { this.reads.push(o); return Promise.resolve(self.FAKE_LIST || []); }
};`;
function ask(sb, msg, want) {
  return new Promise((ok) => {
    sb._wait = (m) => { if (want(m)) { sb._wait = null; ok(m); } };
    sb.onmessage({ data: msg });
  });
}

(async () => {
  const corpus = JSON.parse(fs.readFileSync(path.join(__dirname, 'scan_corpus', 'cases.json'), 'utf8')).cases;
  check('the corpus has its nine scenes', corpus.length === 9, corpus.length);

  // the format names the scanner knows, from js/scanner.js itself
  const pageNs = { camera: {} };
  const scannerSb = { window: { INSPIREUniversalValidator: pageNs }, document: {}, navigator: {}, console, setTimeout, clearTimeout, Promise, Object, String, Math };
  vm.createContext(scannerSb);
  vm.runInContext(fs.readFileSync(path.join(ROOT, 'js', 'scanner.js'), 'utf8'), scannerSb, { filename: 'scanner.js' });
  const scanner = pageNs.scanner;
  check('js/scanner.js loads beside a camera and publishes its helpers', scanner && typeof scanner.isLinear === 'function');

  // ---- the worker ----
  const { sb, requests } = sandbox({});
  check('in a worker it answers messages and publishes nothing on a page', typeof sb.onmessage === 'function' && sb.INSPIREUniversalValidator === undefined);
  const t0 = Date.now();
  const r0 = await ask(sb, { type: 'init', decoder: DECODER, wasm: WASM }, (m) => m.type === 'ready' || m.type === 'failed');
  check('the worker starts the reader from the module\'s own two files (' + (Date.now() - t0) + ' ms)', r0.type === 'ready', r0);
  check('...and asks for nothing else: no CDN', requests.every((u) => u === DECODER || u === WASM) && requests.length === 2, requests);

  let id = 1;
  for (const c of corpus) {
    if (c.all) continue;                       /* read together below */
    let img = readPng(path.join(__dirname, 'scan_corpus', c.name + '.png'));
    if (c.view === 2) img = centreTwice(img);
    const buf = img.data.buffer;
    const t = Date.now();
    const m = await ask(sb, { type: 'decode', id: id++, width: img.width, height: img.height, buffer: buf }, (x) => x.type === 'result');
    const ms = Date.now() - t;
    if (c.expect === null) {
      check(c.name + ': ' + c.note + ' -> nothing read', m.result === null, m.result);
    } else {
      check(c.name + ': ' + c.note + ' -> ' + c.expect.text + ' (' + ms + ' ms)',
        m.result && m.result.text === c.expect.text && m.result.format === c.expect.format, m.result);
      if (m.result) {
        check(c.name + ': js/scanner.js has a name for ' + m.result.format, scanner.formatName(m.result.format) !== m.result.format || m.result.format === 'ITF');
        const oneD = ['Code128', 'Code39', 'EAN13'].indexOf(c.expect.format) >= 0;
        check(c.name + ': ' + m.result.format + (oneD ? ' is a 1D format' : ' is a 2D format'), scanner.isLinear(m.result.format) === oneD);
        /* review U-2: only a 1D code with no check character of its own waits for a second look */
        const two = c.expect.format === 'Code39';
        check(c.name + ': ' + m.result.format + (two ? ' needs two reads' : ' reads at once'), scanner.twoReads(m.result.format) === two);
      }
    }
  }
  // several codes in one picture (multiple mode): all of them, with their places, in reading order
  for (const c of corpus.filter((x) => x.all)) {
    const img = readPng(path.join(__dirname, 'scan_corpus', c.name + '.png'));
    const t = Date.now();
    const m = await ask(sb, { type: 'decode', id: id++, width: img.width, height: img.height, buffer: img.data.buffer, max: 255 }, (x) => x.type === 'result');
    const ms = Date.now() - t;
    const got = (m.results || []).map((r) => r.text).sort();
    const want = c.all.map((r) => r.text).sort();
    check(c.name + ': ' + c.note + ' -> all ' + want.length + ' codes (' + ms + ' ms)', JSON.stringify(got) === JSON.stringify(want), got);
    check(c.name + ': each code comes with its place in the picture and its angle', (m.results || []).every((r) => typeof r.x === 'number' && typeof r.y === 'number' && r.w > 0 && r.h > 0 && typeof r.a === 'number' && Math.abs(r.a) <= Math.PI));
    check(c.name + ': result is the first of results', m.result && m.results && m.result.text === m.results[0].text);
    const ordered = scanner.order(m.results || []).map((r) => r.text);
    check(c.name + ': js/scanner.js puts them in reading order, row by row', JSON.stringify(ordered) === JSON.stringify(c.all.map((r) => r.text)), ordered);
    const one = await ask(sb, { type: 'decode', id: id++, width: img.width, height: img.height, buffer: readPng(path.join(__dirname, 'scan_corpus', c.name + '.png')).data.buffer }, (x) => x.type === 'result');
    check(c.name + ': without max the worker reads one code, as single mode asks', one.results && one.results.length === 1);
  }
  {
    const img = readPng(path.join(__dirname, 'scan_corpus', 'qr_far.png'));
    const m = await ask(sb, { type: 'decode', id: id++, width: img.width, height: img.height, buffer: img.data.buffer }, (x) => x.type === 'result');
    console.log('note: qr_far in the whole frame ' + (m.result ? 'also reads' : 'does not read') + ' (the enlarged centre is what the scanner relies on)');
  }
  {
    const m = await ask(sb, { type: 'decode', id: 99, width: 10, height: 10, buffer: new Uint8ClampedArray(12).buffer }, (x) => x.type === 'result');
    check('a frame of the wrong size answers null with the error, and the worker keeps going', m.id === 99 && m.result === null && m.error && m.error.name === 'RangeError', m);
  }

  // ---- a server that does not serve the .wasm ----
  {
    const bad = sandbox({ wasm404: true });
    const r = await ask(bad.sb, { type: 'init', decoder: DECODER, wasm: WASM }, (m) => m.type === 'ready' || m.type === 'failed');
    check('a .wasm the server does not serve: "failed", with the HTTP status', r.type === 'failed' && /HTTP 404/.test(r.error.message) && r.error.name === 'MissingError', r);
  }

  // ---- what the worker asks of the reader (a fake reader; mutants W1 to W7) ----
  {
    const f = sandbox({ fake: true });
    f.sb.FAIL_PREPARE = true;
    f.sb._wait = null;
    const first = await ask(f.sb, { type: 'init', decoder: DECODER, wasm: WASM }, (m) => m.type === 'ready' || m.type === 'failed');
    check('the worker says "alive" as soon as init arrives, before the .wasm is in', f.sb.posted[0] && f.sb.posted[0].type === 'alive', f.sb.posted);
    check('a failed start says "failed", with the reader\'s error', first.type === 'failed' && first.error.name === 'RuntimeError', first);
    const Z = f.sb.ZXingWASM;
    const o = Z.calls[0] || {};
    const ov = o.overrides || {};
    check('W1: the reader\'s locateFile answers the module\'s own .wasm URL, never its CDN',
      typeof ov.locateFile === 'function' && ov.locateFile('zxing_reader.wasm', 'https://cdn.example/') === WASM && ov.locateFile('other.data') === 'other.data');
    check('...and it is handed the bytes it was fetched as', ov.wasmBinary && ov.wasmBinary.byteLength === fs.statSync(FILES[WASM]).size && o.fireImmediately === true);
    check('W6: the .wasm is fetched with the page\'s own cookies (same-origin), as the module folder may want them',
      f.inits[0] && f.inits[0].credentials === 'same-origin', f.inits);
    const second = await ask(f.sb, { type: 'init', decoder: DECODER, wasm: WASM }, (m) => m.type === 'ready' || m.type === 'failed');
    check('W7: a failed start is asked again on the next init, not kept', second.type === 'ready' && Z.calls.length === 2
      && f.requests.filter((u) => u === WASM).length === 2, { second, calls: Z.calls.length });
    const third = await ask(f.sb, { type: 'init', decoder: DECODER, wasm: WASM }, (m) => m.type === 'ready' || m.type === 'failed');
    check('...and a started reader is not started again', third.type === 'ready' && Z.calls.length === 2);

    const corner = (x, y) => ({ x, y });
    f.sb.FAKE_LIST = [
      { text: 'BAD', format: 'QRCode', isValid: false },
      { text: '', format: 'QRCode', isValid: true },
      { text: 5, format: 'QRCode', isValid: true },
      null,
      { text: 'A1', format: 'QRCode', isValid: true, position: { topLeft: corner(10, 20), topRight: corner(30, 20), bottomRight: corner(30, 60), bottomLeft: corner(10, 60) } },
      { text: 'B2', format: 'Code128', position: { topLeft: corner(1, 1) } },
      { text: 'C3', format: 'DataMatrix', isValid: true },
    ];
    const px = () => new Uint8ClampedArray(2 * 2 * 4).buffer;
    let m = await ask(f.sb, { type: 'decode', id: 1, width: 2, height: 2, buffer: px(), max: 8 }, (x) => x.type === 'result');
    check('W3: a symbol the reader marks invalid, an empty one and one that is not text are dropped',
      JSON.stringify((m.results || []).map((r) => r.text)) === '["A1","B2","C3"]', m.results);
    const a1 = (m.results || [])[0] || {};
    check('...a code with four corners gets its centre and size', a1.x === 20 && a1.y === 40 && a1.w === 20 && a1.h === 40, a1);
    check('...one without four corners gets no place', !('x' in ((m.results || [])[1] || {})), m.results);
    check('P3W-3: ...and the angle of its top edge, 0 for an upright code', a1.a === 0, a1);
    check('W5: every read asks the reader to try harder (rotated, low-contrast labels)', Z.reads.every((r) => r.tryHarder === true) && Z.reads.length === 1, Z.reads);
    check('W4: the reader is asked for the codes the page asks for (8)', Z.reads[0].maxNumberOfSymbols === 8, Z.reads[0]);
    m = await ask(f.sb, { type: 'decode', id: 2, width: 2, height: 2, buffer: px(), max: 2 }, (x) => x.type === 'result');
    check('...and no more come back than asked, whatever the reader finds', (m.results || []).length === 2 && Z.reads[1].maxNumberOfSymbols === 2, m.results);
    for (const [max, want] of [[undefined, 1], [0, 1], [-3, 1], ['x', 1], [3.7, 3], [1000, 255], [255, 255]]) {
      await ask(f.sb, { type: 'decode', id: 3, width: 2, height: 2, buffer: px(), max }, (x) => x.type === 'result');
      const got = Z.reads[Z.reads.length - 1].maxNumberOfSymbols;
      check('W4: max ' + JSON.stringify(max) + ' asks the reader for ' + want, got === want, got);
    }
    m = await ask(f.sb, { type: 'decode', id: 4, width: 2, height: 2, buffer: px() }, (x) => x.type === 'result');
    check('without max: one code, the first sound one', (m.results || []).length === 1 && m.result && m.result.text === 'A1', m);
    /* a code printed a quarter turn round, and one tilted 3 degrees: the top edge's angle comes back */
    const t3 = 3 * Math.PI / 180;
    f.sb.FAKE_LIST = [
      { text: 'R90', format: 'QRCode', isValid: true, position: { topLeft: corner(30, 20), topRight: corner(30, 40), bottomRight: corner(10, 40), bottomLeft: corner(10, 20) } },
      { text: 'T3', format: 'QRCode', isValid: true, position: { topLeft: corner(0, 0), topRight: corner(100 * Math.cos(t3), 100 * Math.sin(t3)), bottomRight: corner(90, 100), bottomLeft: corner(-5, 100) } },
    ];
    m = await ask(f.sb, { type: 'decode', id: 6, width: 2, height: 2, buffer: px(), max: 8 }, (x) => x.type === 'result');
    const [r90, tt3] = m.results || [];
    check('P3W-3: a code a quarter turn round reads at pi/2, one tilted 3 degrees at 3 degrees', r90 && Math.abs(r90.a - Math.PI / 2) < 1e-9 && tt3 && Math.abs(tt3.a - t3) < 1e-9, m.results);
    f.sb.FAKE_LIST = [];
    m = await ask(f.sb, { type: 'decode', id: 5, width: 2, height: 2, buffer: px(), max: 8 }, (x) => x.type === 'result');
    check('nothing read: result null, results empty', m.result === null && Array.isArray(m.results) && m.results.length === 0, m);
  }
  {
    const f = sandbox({ fake: true });
    const m = await ask(f.sb, { type: 'decode', id: 7, width: 2, height: 2, buffer: new Uint8ClampedArray(16).buffer }, (x) => x.type === 'result');
    check('a decode before the reader started answers null with NotReadyError', m.id === 7 && m.result === null && m.error && m.error.name === 'NotReadyError', m);
  }

  // ---- page mode ----
  {
    const page = sandbox({ page: true });
    const dec = page.sb.INSPIREUniversalValidator.scanDecoder;
    check('in a page it publishes scanDecoder and sets no message handler', dec && typeof dec.init === 'function' && page.sb.onmessage === undefined);
    await dec.init(DECODER, WASM);
    const img = readPng(path.join(__dirname, 'scan_corpus', 'qr_label.png'));
    const r = await dec.decode(new ImageData(img.data, img.width, img.height));
    check('page mode reads the QR label too', r && r.text === 'FC1-0589C' && r.format === 'QRCode', r);
    const rack = readPng(path.join(__dirname, 'scan_corpus', 'rack_grid.png'));
    const all = await dec.decodeAll(new ImageData(rack.data, rack.width, rack.height), 255);
    check('page mode reads every code of the rack with decodeAll', all.length === 12, all.length);
    check('page mode asks only for the module\'s files', page.requests.every((u) => u === DECODER || u === WASM), page.requests);
    const again = await dec.init(DECODER, WASM).then(() => 'same');
    check('a second init reuses the started reader', again === 'same' && page.requests.filter((u) => u === WASM).length === 1);
  }

  console.log((fail ? 'FAILED' : 'OK') + ' — scan_decoder_js: ' + n + ' checks, ' + fail + ' failure(s)');
  process.exit(fail ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
