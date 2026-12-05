#!/usr/bin/env node
/*
 * tools/temporal_test_labels.cjs - camera scan spike, phase 0 (2026-12-04).
 * Temporary: delete with the other spike files.
 *
 * Writes docs/testbed/camera-scan-test-labels.html, a printable sheet of the
 * codes phase 0 must read: QR at three sizes, Data Matrix at cryovial sizes,
 * Code 128 and Code 39 at tube-label widths, EAN-13, and a rack of eight small
 * QR codes for the several-codes mode. The symbols are drawn by the zxing-wasm
 * 3.1.8 writer build, taken from the same npm tarball tools/vendor.cjs
 * verifies (not shipped; extracted to a scratch folder).
 *
 * Usage: node tools/temporal_test_labels.cjs <folder holding package/dist/iife/writer/index.js and package/dist/writer/zxing_writer.wasm>
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const dir = process.argv[2];
if (!dir) { console.error('usage: node tools/temporal_test_labels.cjs <writer folder>'); process.exit(2); }
const sandbox = {
  console, WebAssembly, TextDecoder, TextEncoder, URL, Blob, Promise, setTimeout, clearTimeout, performance,
  fetch: (u) => Promise.reject(new Error('network refused: ' + u)),
  location: { href: 'https://redcap.example/' },
};
sandbox.self = sandbox; sandbox.globalThis = sandbox; sandbox.window = sandbox;
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(path.join(dir, 'package/dist/iife/writer/index.js'), 'utf8'), sandbox);
const W = sandbox.ZXingWASM;

const labels = [
  { group: 'QR code (participant ID labels)', items: [
    { text: 'FC1-0589C', format: 'QRCode', mm: 30, note: '30 mm: reads at arm\'s length' },
    { text: 'FC3-0179J', format: 'QRCode', mm: 15, note: '15 mm: a typical sticker' },
    { text: 'FC1-0589C', format: 'QRCode', mm: 8, note: '8 mm: try from 40 cm at 1x, then 2x and 4x zoom' },
  ] },
  { group: 'Data Matrix (cryovial tops)', items: [
    { text: 'FC1-0589C', format: 'DataMatrix', mm: 10, note: '10 mm' },
    { text: 'FC3-0179J', format: 'DataMatrix', mm: 6, note: '6 mm: a cryovial cap' },
  ] },
  { group: '1D codes (tube labels and packages)', items: [
    { text: 'FC1-0589C', format: 'Code128', mm: 40, h: 10, note: 'Code 128, 40 mm wide' },
    { text: 'FC3-0179J', format: 'Code128', mm: 25, h: 8, note: 'Code 128, 25 mm wide: a tube label' },
    { text: 'FC1-0589C', format: 'Code39', mm: 45, h: 10, note: 'Code 39, 45 mm wide' },
    { text: '4006381333931', format: 'EAN13', mm: 37, h: 20, note: 'EAN-13, a valid GTIN (medicine box)' },
  ] },
  { group: 'Rack of eight (several codes into one field, later phases)', items:
    Array.from({ length: 8 }, (_, i) => ({ text: 'RACK-0' + (i + 1), format: 'QRCode', mm: 12, note: 'RACK-0' + (i + 1) })) },
];

function sized(svg, mmW, mmH) {
  // The writer's SVG gives its size in pixels and no viewBox: drop the XML
  // prolog, turn that size into a viewBox, and print it in millimetres.
  svg = svg.slice(svg.indexOf('<svg'));
  const w = /<svg[^>]*\swidth="([\d.]+)"/.exec(svg), h = /<svg[^>]*\sheight="([\d.]+)"/.exec(svg);
  if (!w || !h) throw new Error('writer SVG without a size');
  return svg.replace(/(<svg[^>]*?)\swidth="[^"]*"/, '$1').replace(/(<svg[^>]*?)\sheight="[^"]*"/, '$1')
    .replace('<svg', '<svg width="' + mmW + 'mm" height="' + mmH + 'mm" viewBox="0 0 ' + w[1] + ' ' + h[1] + '" preserveAspectRatio="none" role="img" aria-label="code"');
}

(async () => {
  const wasm = fs.readFileSync(path.join(dir, 'package/dist/writer/zxing_writer.wasm'));
  await W.prepareZXingModule({
    overrides: { wasmBinary: wasm.buffer.slice(wasm.byteOffset, wasm.byteOffset + wasm.byteLength), locateFile: (p) => 'https://redcap.example/' + p },
    fireImmediately: true,
  });
  let body = '';
  for (const g of labels) {
    body += '<h2>' + g.group + '</h2>\n<div class="grid">\n';
    for (const it of g.items) {
      const r = await W.writeBarcode(it.text, { format: it.format, withQuietZones: true, withHRT: false });
      if (r.error || !r.svg) throw new Error(it.format + ' ' + it.text + ': ' + (r.error || 'no svg'));
      const square = it.format === 'QRCode' || it.format === 'DataMatrix';
      body += '<figure>' + sized(r.svg, it.mm, square ? it.mm : it.h) + '<figcaption><b>' + it.text + '</b><br>' + it.note + '</figcaption></figure>\n';
    }
    body += '</div>\n';
  }
  const html = '<!DOCTYPE html>\n<html lang="en"><head><meta charset="utf-8"><title>Camera scan spike: test labels</title>\n' +
    '<style>body{font:13px/1.4 system-ui,sans-serif;color:#141b22;margin:12mm}h1{font-size:18px;margin:0 0 4px}h2{font-size:14px;margin:18px 0 6px;border-top:1px solid #d9dee2;padding-top:8px}' +
    '.grid{display:flex;flex-wrap:wrap;gap:8mm;align-items:flex-end}figure{margin:0;text-align:center}figcaption{font-size:11px;margin-top:2mm}p{color:#5b6670;max-width:170mm}' +
    '@media print{body{margin:10mm}h2{break-after:avoid}figure{break-inside:avoid}}</style></head><body>\n' +
    '<h1>Camera scan spike: test labels</h1>\n<p>Print at 100% (no "fit to page"). Phase 0 of reports/camera-scan-plan-2026-12-04.md. Drawn by the zxing-wasm 3.1.8 writer. Each code holds the text printed under it.</p>\n' +
    body + '</body></html>\n';
  const out = path.join(__dirname, '..', 'docs', 'testbed', 'camera-scan-test-labels.html');
  fs.writeFileSync(out, html);
  console.log('wrote ' + path.relative(path.join(__dirname, '..'), out) + ' (' + html.length + ' bytes)');
})().catch(e => { console.error(e && e.stack || e); process.exitCode = 1; });
