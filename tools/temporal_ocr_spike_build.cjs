#!/usr/bin/env node
/*
 * tools/temporal_ocr_spike_build.cjs - builds the OCR phase O0 spike deployment
 * (docs/testbed/OCR_SCAN_PHASE0_SPIKE.md). TEMPORARY: delete after the spike.
 *
 * With --base=<module zip> (a release zip whose entries all sit in one folder such as
 * universal_validator_v2.5.0/), the output is that zip with the spike's files added inside the
 * same folder: one zip, unzipped into REDCap's modules/ folder, puts every file in its place.
 * Without --base, the output holds the spike's files alone, by their path in the module folder.
 *
 * The third-party files go through tools/vendor.cjs unchanged, with the pins in
 * tools/temporal_ocr_vendor_pins.json: this script writes them as tools/vendor_pins.json into a
 * scratch root and runs `node tools/vendor.cjs --root=<scratch>` there (download, npm integrity,
 * sha256 of every file), then `--check`. They are never written into this checkout's js/vendor/.
 *
 * The optional INT8 detector (--q=<file>) is the spike's own static quantisation of the pinned
 * detector; its sha256 and how it was made go into js/temporal_ocr_q/temporal_q.json.
 *
 * Usage:
 *   node tools/temporal_ocr_spike_build.cjs --out=<zip> [--base=<module zip>]
 *        [--pinroot=<dir already vendored>] [--q=<det int8 .onnx>]
 *        [--stage=<dir: also write the unzipped tree here>]
 */
'use strict';
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
const crypto = require('crypto');
const { execFileSync } = require('child_process');

const ROOT = path.join(__dirname, '..');
const arg = name => { const a = process.argv.find(x => x.startsWith('--' + name + '=')); return a ? a.slice(name.length + 3) : null; };
const sha256 = b => crypto.createHash('sha256').update(b).digest('hex');

/* the spike's own files, by their path in the module folder */
const OWN = ['pages/temporal_ocr_spike.php', 'js/temporal_ocr_spike.js', 'js/temporal_ocr_worker.js', 'js/temporal_ocr_pipeline.js', 'js/temporal_ocr_labels.json'];
const VDIR = 'js/vendor/temporal_ocr';
const QDIR = 'js/temporal_ocr_q';
const Q_NOTE = 'Static INT8 quantisation of temporal_ppocrv5_mobile_det.onnx.bin (QDQ, per-channel int8 weights, uint8 activations, MinMax calibration on 64 synthetic label frames, seed 31337) with onnxruntime.quantization.quantize_static 1.26.0. On the 400-frame study corpus: 73.5% right IDs against 77.0% for the float model, no wrong write without a tap, no speed gain in Node. Made by the OCR spike; not a pinned download.';

function vendored(pinroot) {
  let root = pinroot;
  if (!root) {
    root = fs.mkdtempSync(path.join(os.tmpdir(), 'temporal_ocr_pins_'));
    fs.mkdirSync(path.join(root, 'tools'));
    fs.copyFileSync(path.join(ROOT, 'tools', 'temporal_ocr_vendor_pins.json'), path.join(root, 'tools', 'vendor_pins.json'));
    execFileSync(process.execPath, [path.join(ROOT, 'tools', 'vendor.cjs'), '--root=' + root], { stdio: 'inherit' });
  } else {
    const a = fs.readFileSync(path.join(ROOT, 'tools', 'temporal_ocr_vendor_pins.json'));
    const b = fs.readFileSync(path.join(root, 'tools', 'vendor_pins.json'));
    if (!a.equals(b)) throw new Error('--pinroot holds other pins than tools/temporal_ocr_vendor_pins.json');
  }
  execFileSync(process.execPath, [path.join(ROOT, 'tools', 'vendor.cjs'), '--check', '--root=' + root], { stdio: 'inherit' });
  return path.join(root, VDIR);
}

/* a plain zip (deflate; folders as empty stored entries), enough for unzip, Windows Explorer and
   PHP's ZipArchive */
const CRC = (() => { const t = new Int32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c; } return t; })();
function crc32(b) { let c = -1; for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]) & 255] ^ (c >>> 8); return (c ^ -1) >>> 0; }
function zip(entries, comment) {
  const parts = [], central = [];
  let off = 0;
  const d = new Date(), dosT = (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1), dosD = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
  for (const [name, data] of entries) {
    const dir = name.endsWith('/');
    const nb = Buffer.from(name, 'utf8'), z = dir ? Buffer.alloc(0) : zlib.deflateRawSync(data, { level: 9 }), crc = dir ? 0 : crc32(data), method = dir ? 0 : 8;
    const h = Buffer.alloc(30);
    h.writeUInt32LE(0x04034b50, 0); h.writeUInt16LE(20, 4); h.writeUInt16LE(0x0800, 6); h.writeUInt16LE(method, 8);
    h.writeUInt16LE(dosT, 10); h.writeUInt16LE(dosD, 12); h.writeUInt32LE(crc, 14); h.writeUInt32LE(z.length, 18); h.writeUInt32LE(data.length, 22);
    h.writeUInt16LE(nb.length, 26); h.writeUInt16LE(0, 28);
    parts.push(h, nb, z);
    const c = Buffer.alloc(46);
    c.writeUInt32LE(0x02014b50, 0); c.writeUInt16LE(20, 4); c.writeUInt16LE(20, 6); c.writeUInt16LE(0x0800, 8); c.writeUInt16LE(method, 10);
    c.writeUInt16LE(dosT, 12); c.writeUInt16LE(dosD, 14); c.writeUInt32LE(crc, 16); c.writeUInt32LE(z.length, 20); c.writeUInt32LE(data.length, 24);
    c.writeUInt16LE(nb.length, 28); c.writeUInt32LE(dir ? 0x10 : 0, 38); c.writeUInt32LE(off, 42);
    central.push(c, nb);
    off += 30 + nb.length + z.length;
  }
  const cm = Buffer.from(comment || '', 'utf8');
  const cd = Buffer.concat(central), e = Buffer.alloc(22);
  e.writeUInt32LE(0x06054b50, 0); e.writeUInt16LE(entries.length, 8); e.writeUInt16LE(entries.length, 10);
  e.writeUInt32LE(cd.length, 12); e.writeUInt32LE(off, 16); e.writeUInt16LE(cm.length, 20);
  return Buffer.concat(parts.concat([cd, e, cm]));
}
/* The entries of a zip as [name, Buffer] in their order, and its comment. Stored and deflated
   entries only (what release zips hold); every entry's CRC is checked. */
function unzip(buf) {
  let e = -1;
  for (let i = buf.length - 22; i >= Math.max(0, buf.length - 65557); i--) if (buf.readUInt32LE(i) === 0x06054b50) { e = i; break; }
  if (e < 0) throw new Error('not a zip: no end of central directory');
  const n = buf.readUInt16LE(e + 10), cdOff = buf.readUInt32LE(e + 16), comment = buf.toString('utf8', e + 22, e + 22 + buf.readUInt16LE(e + 20));
  const out = [];
  let p = cdOff;
  for (let k = 0; k < n; k++) {
    if (buf.readUInt32LE(p) !== 0x02014b50) throw new Error('bad central directory entry ' + k);
    const method = buf.readUInt16LE(p + 10), crc = buf.readUInt32LE(p + 16), csize = buf.readUInt32LE(p + 20), size = buf.readUInt32LE(p + 24);
    const nlen = buf.readUInt16LE(p + 28), xlen = buf.readUInt16LE(p + 30), clen = buf.readUInt16LE(p + 32), lo = buf.readUInt32LE(p + 42);
    const name = buf.toString('utf8', p + 46, p + 46 + nlen);
    const ds = lo + 30 + buf.readUInt16LE(lo + 26) + buf.readUInt16LE(lo + 28), raw = buf.subarray(ds, ds + csize);
    const data = method === 0 ? Buffer.from(raw) : method === 8 ? zlib.inflateRawSync(raw) : null;
    if (!data) throw new Error(name + ': compression method ' + method + ' is not read here');
    if (data.length !== size || (!name.endsWith('/') && crc32(data) !== crc)) throw new Error(name + ': size or CRC does not match');
    out.push([name, data]);
    p += 46 + nlen + xlen + clen;
  }
  return { entries: out, comment };
}

/* The spike's files as [path in the module folder, Buffer]: its own scripts and page, the pinned
   third-party files (checked by tools/vendor.cjs), and the INT8 detector when q names it. */
function spikeFiles(pinroot, q) {
  const files = [];
  for (const rel of OWN) files.push([rel, fs.readFileSync(path.join(ROOT, rel))]);
  const vdir = vendored(pinroot);
  for (const name of fs.readdirSync(vdir).sort()) files.push([VDIR + '/' + name, fs.readFileSync(path.join(vdir, name))]);
  if (q) {
    const buf = fs.readFileSync(q), name = 'temporal_det_int8_static.onnx.bin';
    files.push([QDIR + '/' + name, buf]);
    files.push([QDIR + '/temporal_q.json', Buffer.from(JSON.stringify({ _comment: 'OCR spike only. ' + Q_NOTE, files: { [name]: { variant: 'int8 detector', model: 'det', sha256: sha256(buf), bytes: buf.length } } }, null, 2) + '\n')]);
  }
  return files;
}

function main() {
  const out = arg('out');
  if (!out) { console.error('usage: node tools/temporal_ocr_spike_build.cjs --out=<zip> [--base=ZIP] [--pinroot=DIR] [--q=FILE] [--stage=DIR]'); process.exit(2); }
  const files = spikeFiles(arg('pinroot'), arg('q'));
  const stage = arg('stage');
  if (stage) for (const [rel, buf] of files) { const p = path.join(stage, rel); fs.mkdirSync(path.dirname(p), { recursive: true }); fs.writeFileSync(p, buf); }
  const manifest = files.map(([rel, buf]) => rel + '  ' + buf.length + '  ' + sha256(buf)).join('\n');
  let entries = files, comment = 'OCR phase O0 spike files, ' + new Date().toISOString().slice(0, 10) + '. Not a release: delete them after the spike (docs/testbed/OCR_SCAN_PHASE0_SPIKE.md).';
  const base = arg('base');
  if (base) {
    /* the release zip, untouched, with the spike's files added inside its module folder */
    const b = unzip(fs.readFileSync(base));
    const tops = new Set(b.entries.map(([n]) => n.split('/')[0]));
    if (tops.size !== 1) throw new Error(base + ' does not hold exactly one top folder: ' + [...tops].join(', '));
    const top = [...tops][0];
    if (!/^[a-z0-9_]+_v\d+\.\d+\.\d+$/.test(top)) throw new Error(base + ': top folder ' + top + ' is not a REDCap module folder name (prefix_vX.Y.Z)');
    const have = new Set(b.entries.map(([n]) => n));
    entries = b.entries.slice();
    const dirs = new Set();
    for (const [rel, buf] of files) {
      const parts = rel.split('/');
      for (let i = 1; i < parts.length; i++) {
        const d = top + '/' + parts.slice(0, i).join('/') + '/';
        if (!have.has(d) && !dirs.has(d)) { dirs.add(d); entries.push([d, Buffer.alloc(0)]); }
      }
      const name = top + '/' + rel;
      if (have.has(name)) throw new Error(name + ' is already in ' + base + ': the spike adds files, it never replaces one');
      entries.push([name, buf]);
    }
    comment = (b.comment ? b.comment + ' ' : '') + '+ ' + comment;
    console.log('base ' + path.basename(base) + ': ' + b.entries.length + ' entries in ' + top + '/');
  }
  const z = zip(entries, comment);
  fs.mkdirSync(path.dirname(path.resolve(out)), { recursive: true });
  fs.writeFileSync(out, z);
  console.log(manifest + '\n' + files.length + ' spike files, ' + entries.length + ' entries, zip ' + z.length + ' bytes, sha256 ' + sha256(z) + ' -> ' + out);
}
if (require.main === module) main();
module.exports = { spikeFiles, zip, unzip, sha256 };
