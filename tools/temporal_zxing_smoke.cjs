#!/usr/bin/env node
/*
 * tools/temporal_zxing_smoke.cjs - camera scan spike, phase 0 (2026-12-04).
 * Temporary: delete once phase 2's decoder corpus test exists.
 *
 * Loads the vendored browser build js/vendor/zxing-wasm/zxing-reader.js in a
 * Node vm context whose fetch throws, hands it the vendored .wasm as bytes
 * (the override the module will use), and decodes raw RGBA images written by
 * a generator. Proves three things offline: the vendored script and .wasm
 * belong together, the locateFile/wasmBinary override stops the CDN fetch,
 * and the reader build decodes QR codes, rotated and small ones included.
 *
 * Usage: node tools/temporal_zxing_smoke.cjs <dir with cases.json and *.rgba>
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const dir = process.argv[2];
if (!dir) { console.error('usage: node tools/temporal_zxing_smoke.cjs <dir>'); process.exit(2); }
const vendor = path.join(__dirname, '..', 'js', 'vendor', 'zxing-wasm');

const fetched = [];
class ImageData {
  constructor(data, width, height) { this.data = data; this.width = width; this.height = height; this.colorSpace = 'srgb'; }
}
const sandbox = {
  console, WebAssembly, TextDecoder, TextEncoder, URL, Uint8Array, Uint8ClampedArray, Promise,
  setTimeout, clearTimeout, ImageData, performance,
  fetch: (u) => { fetched.push(String(u)); return Promise.reject(new Error('network refused in smoke test: ' + u)); },
  location: { href: 'https://redcap.example/modules/x/' },
};
sandbox.self = sandbox; sandbox.globalThis = sandbox; sandbox.window = sandbox;
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(path.join(vendor, 'zxing-reader.js'), 'utf8'), sandbox, { filename: 'zxing-reader.js' });
const Z = sandbox.ZXingWASM;

/* The centre 1/zoom of an RGBA frame, scaled back up by zoom with bilinear
   sampling: what the scanner hands the decoder at a digital zoom level. */
function zoomCrop(px, w, h, zoom) {
  const cw = Math.floor(w / zoom), ch = Math.floor(h / zoom);
  const x0 = Math.floor((w - cw) / 2), y0 = Math.floor((h - ch) / 2);
  const ow = cw * zoom, oh = ch * zoom, out = new Uint8ClampedArray(ow * oh * 4);
  for (let y = 0; y < oh; y++) {
    const sy = y0 + (y + 0.5) / zoom - 0.5, iy = Math.max(0, Math.floor(sy)), fy = sy - iy, iy1 = Math.min(h - 1, iy + 1);
    for (let x = 0; x < ow; x++) {
      const sx = x0 + (x + 0.5) / zoom - 0.5, ix = Math.max(0, Math.floor(sx)), fx = sx - ix, ix1 = Math.min(w - 1, ix + 1);
      for (let k = 0; k < 4; k++) {
        const a = px[(iy * w + ix) * 4 + k], b = px[(iy * w + ix1) * 4 + k];
        const c = px[(iy1 * w + ix) * 4 + k], d = px[(iy1 * w + ix1) * 4 + k];
        out[(y * ow + x) * 4 + k] = (a * (1 - fx) + b * fx) * (1 - fy) + (c * (1 - fx) + d * fx) * fy;
      }
    }
  }
  return { data: out, w: ow, h: oh };
}

(async () => {
  const t0 = performance.now();
  const wasm = fs.readFileSync(path.join(vendor, 'zxing_reader.wasm'));
  await Z.prepareZXingModule({
    overrides: {
      wasmBinary: wasm.buffer.slice(wasm.byteOffset, wasm.byteOffset + wasm.byteLength),
      // Emscripten asks for the path even when it is given the bytes; with
      // wasmBinary set it must not fetch it (the sandbox's fetch records and refuses).
      locateFile: (p) => 'https://redcap.example/modules/x/js/vendor/zxing-wasm/' + p,
    },
    fireImmediately: true,
  });
  console.log('ready in ' + Math.round(performance.now() - t0) + ' ms');
  const cases = JSON.parse(fs.readFileSync(path.join(dir, 'cases.json'), 'utf8'));
  let bad = 0;
  for (const c of cases) {
    const px = new Uint8ClampedArray(fs.readFileSync(path.join(dir, c.name + '.rgba')));
    const t = performance.now();
    const res = await Z.readBarcodes(new ImageData(px, c.w, c.h), { formats: ['QRCode'], tryHarder: true, maxNumberOfSymbols: 1 });
    const ms = (performance.now() - t).toFixed(1);
    let got = res.length ? res[0].text : null;
    let how = '';
    if (got !== c.text) {
      // Digital zoom as the plan describes it: the centre half of the frame,
      // enlarged 2x, so a far-away code's modules are wide enough to read.
      const z = zoomCrop(px, c.w, c.h, 2);
      const t2 = performance.now();
      const res2 = await Z.readBarcodes(new ImageData(z.data, z.w, z.h), { formats: ['QRCode'], tryHarder: true, maxNumberOfSymbols: 1 });
      got = res2.length ? res2[0].text : null;
      how = ' (missed at 1x, read with 2x digital zoom in ' + (performance.now() - t2).toFixed(1) + ' ms)';
    }
    const ok = got === c.text;
    if (!ok) bad++;
    console.log((ok ? 'ok   ' : 'FAIL ') + c.name + ' -> ' + JSON.stringify(got) + ' ' + ms + ' ms' + how);
  }
  if (fetched.length) { console.log('FAIL fetch was called: ' + fetched.join(', ')); bad++; }
  else console.log('ok   no network request made');
  process.exitCode = bad ? 1 : 0;
})().catch(e => { console.error('FAIL ' + (e && e.stack || e)); process.exitCode = 1; });
