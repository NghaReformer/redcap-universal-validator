#!/usr/bin/env node
/*
 * tools/vendor.cjs - copy the pinned third-party files the module ships into
 * js/vendor/, and check them.
 *
 * What is pinned, from where, and which files are copied live in
 * tools/vendor_pins.json, one entry per library; this script holds no library
 * name. A library is added there, not here.
 *
 * Without arguments: for each library, download its npm tarball, refuse it
 * unless its sha512 equals the pinned npm integrity, unpack the listed files
 * (a small ustar reader; no dependency), download each extra file and refuse
 * it unless its sha256 equals the pinned one, check any embedded hash (the
 * zxing-wasm script names the sha256 of the .wasm it was built with), then
 * write the files into dest with a NOTICE.md and a VENDOR.json that records
 * the sha256 of every file.
 *
 * --check: download nothing. Fail when a file in dest is missing or differs
 * from the sha256 the pin holds for it (VENDOR.json is written by this same
 * tool, so it is compared with the pin too, never trusted on its own), when
 * VENDOR.json does not match the pin, or when dest holds a file VENDOR.json
 * does not list. CI runs this.
 *
 * --root=DIR reads the pins and writes or checks js/vendor/ under DIR instead
 * of the module folder (tests/vendor_check_js.cjs checks a tampered copy).
 *
 * Usage: node tools/vendor.cjs [--check] [--root=DIR] [library ...]
 */
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const zlib = require('zlib');

const args = process.argv.slice(2);
const rootArg = args.find(a => a.startsWith('--root='));
const root = rootArg ? path.resolve(rootArg.slice(7)) : path.join(__dirname, '..');
const pins = JSON.parse(fs.readFileSync(path.join(root, 'tools', 'vendor_pins.json'), 'utf8')).libraries;
const check = args.includes('--check');
const only = args.filter(a => !a.startsWith('--'));

const sha256 = buf => crypto.createHash('sha256').update(buf).digest('hex');
const sha512b64 = buf => 'sha512-' + crypto.createHash('sha512').update(buf).digest('base64');

function fail(msg) { console.error('vendor: ' + msg); process.exitCode = 1; }

/* A destination must stay inside js/vendor/, and a copied name must be a
   plain file name: the pin file is trusted, but a typo must not write
   elsewhere in the module. */
function destOf(lib, pin) {
  const dest = path.resolve(root, pin.dest);
  const base = path.resolve(root, 'js', 'vendor') + path.sep;
  if (!dest.startsWith(base)) throw new Error(lib + ': dest must be under js/vendor/');
  return dest;
}
function plainName(name) {
  if (!/^[A-Za-z0-9._-]+$/.test(name) || name === '.' || name === '..') throw new Error('not a plain file name: ' + name);
  return name;
}

async function download(url) {
  if (!/^https:\/\//.test(url)) throw new Error('only https downloads: ' + url);
  const res = await fetch(url, { redirect: 'follow' });
  if (!res.ok) throw new Error('HTTP ' + res.status + ' for ' + url);
  return Buffer.from(await res.arrayBuffer());
}

/* The entries of a gzipped ustar archive whose names are wanted, as
   name => Buffer. pax ('x', 'g') and GNU long-name ('L') headers are read
   for their path only. */
function untar(tgz, wanted) {
  const tar = zlib.gunzipSync(tgz);
  const out = new Map();
  let off = 0, longName = null;
  const str = (b, s, n) => { const t = b.subarray(s, s + n); const z = t.indexOf(0); return t.subarray(0, z < 0 ? n : z).toString('utf8'); };
  while (off + 512 <= tar.length) {
    const h = tar.subarray(off, off + 512);
    if (h.every(b => b === 0)) break;
    const size = parseInt(str(h, 124, 12).trim() || '0', 8);
    const type = String.fromCharCode(h[156] || 48);
    const prefix = str(h, 345, 155);
    let name = longName || (prefix ? prefix + '/' : '') + str(h, 0, 100);
    longName = null;
    const body = tar.subarray(off + 512, off + 512 + size);
    if (type === 'L') longName = str(body, 0, size);
    else if (type === 'x') {
      const m = /\d+ path=([^\n]*)\n/.exec(body.toString('utf8'));
      if (m) longName = m[1];
    } else if ((type === '0' || type === '\0') && wanted.has(name)) out.set(name, Buffer.from(body));
    off += 512 + Math.ceil(size / 512) * 512;
  }
  return out;
}

function noticeText(lib, pin) {
  return '# ' + lib + ' ' + pin.version + '\n\n' +
    'Copied by `tools/vendor.cjs` from the pins in `tools/vendor_pins.json`. Do not edit these files by hand.\n\n' +
    pin.notice.map(l => '- ' + l).join('\n') + '\n';
}

async function vendor(lib, pin) {
  const dest = destOf(lib, pin);
  const tgz = await download(pin.tarball);
  const got = sha512b64(tgz);
  if (got !== pin.integrity) throw new Error(lib + ': tarball integrity ' + got + ' is not the pinned ' + pin.integrity);
  const wanted = new Set(Object.keys(pin.files));
  const entries = untar(tgz, wanted);
  const files = new Map();
  for (const [from, to] of Object.entries(pin.files)) {
    if (!entries.has(from)) throw new Error(lib + ': ' + from + ' is not in the tarball');
    const buf = entries.get(from), want = pinnedHash(pin, to);
    if (want === null) throw new Error(lib + ': ' + to + ' has no sha256 in the pin; read the file, then add "' + to + '": "' + sha256(buf) + '" to its "sha256"');
    if (sha256(buf) !== want) throw new Error(lib + ': ' + to + ' in the tarball has sha256 ' + sha256(buf) + ', pinned ' + want);
    files.set(plainName(to), buf);
  }
  for (const x of pin.extra || []) {
    const buf = await download(x.url);
    if (sha256(buf) !== x.sha256) throw new Error(lib + ': ' + x.url + ' has sha256 ' + sha256(buf) + ', pinned ' + x.sha256);
    files.set(plainName(x.to), buf);
  }
  verifyEmbedded(lib, pin, name => files.get(name));
  files.set('NOTICE.md', Buffer.from(noticeText(lib, pin), 'utf8'));
  fs.mkdirSync(dest, { recursive: true });
  for (const old of fs.readdirSync(dest)) fs.rmSync(path.join(dest, old), { recursive: true });
  const record = { library: lib, version: pin.version, tarball: pin.tarball, integrity: pin.integrity, files: {} };
  for (const [name, buf] of [...files.entries()].sort()) {
    fs.writeFileSync(path.join(dest, name), buf);
    record.files[name] = { sha256: sha256(buf), bytes: buf.length };
  }
  fs.writeFileSync(path.join(dest, 'VENDOR.json'), JSON.stringify(record, null, 2) + '\n');
  console.log('vendor: ' + lib + ' ' + pin.version + ' -> ' + path.relative(root, dest) + ' (' + files.size + ' files)');
}

/* The reviewed sha256 of a copied file: the pin's "sha256" entry, or an
   extra file's own; null when the pin holds none. */
function pinnedHash(pin, name) {
  if (pin.sha256 && typeof pin.sha256[name] === 'string') return pin.sha256[name];
  const x = (pin.extra || []).find(e => e.to === name);
  return x ? x.sha256 : null;
}

function verifyEmbedded(lib, pin, read) {
  const e = pin.embeddedHash;
  if (!e) return;
  const text = read(e.file), bin = read(e.of);
  if (!text || !bin) throw new Error(lib + ': embeddedHash names a file that was not copied');
  const m = new RegExp(e.pattern).exec(text.toString('utf8'));
  if (!m) throw new Error(lib + ': ' + e.file + ' does not carry the hash its pin describes');
  if (m[1] !== sha256(bin)) throw new Error(lib + ': ' + e.file + ' was built for a .wasm with sha256 ' + m[1] + ', not ' + e.of + ' (' + sha256(bin) + ')');
}

function checkLib(lib, pin) {
  const dest = destOf(lib, pin);
  const recPath = path.join(dest, 'VENDOR.json');
  if (!fs.existsSync(recPath)) return fail(lib + ': ' + path.relative(root, recPath) + ' is missing; run node tools/vendor.cjs');
  const rec = JSON.parse(fs.readFileSync(recPath, 'utf8'));
  for (const k of ['version', 'tarball', 'integrity']) {
    if (rec[k] !== pin[k]) fail(lib + ': VENDOR.json ' + k + ' "' + rec[k] + '" is not the pinned "' + pin[k] + '"; run node tools/vendor.cjs');
  }
  const expected = new Set([...Object.values(pin.files), ...(pin.extra || []).map(x => x.to), 'NOTICE.md']);
  for (const name of expected) if (!rec.files[name]) fail(lib + ': VENDOR.json does not list ' + name);
  for (const [name, meta] of Object.entries(rec.files)) {
    const p = path.join(dest, plainName(name));
    if (!fs.existsSync(p)) { fail(lib + ': ' + name + ' is missing'); continue; }
    const buf = fs.readFileSync(p);
    if (sha256(buf) !== meta.sha256) fail(lib + ': ' + name + ' differs from VENDOR.json (edited by hand, or line endings changed)');
    /* VENDOR.json is this tool's own record: the pin is the reviewed one */
    const want = name === 'NOTICE.md' ? sha256(Buffer.from(noticeText(lib, pin), 'utf8')) : pinnedHash(pin, name);
    if (want === null) fail(lib + ': ' + name + ' has no sha256 in tools/vendor_pins.json');
    else if (sha256(buf) !== want) fail(lib + ': ' + name + ' differs from the sha256 pinned in tools/vendor_pins.json');
  }
  for (const name of fs.readdirSync(dest)) {
    if (name !== 'VENDOR.json' && !rec.files[name]) fail(lib + ': ' + name + ' is in ' + pin.dest + ' but VENDOR.json does not list it');
  }
  const notice = path.join(dest, 'NOTICE.md');
  if (fs.existsSync(notice) && fs.readFileSync(notice, 'utf8') !== noticeText(lib, pin)) fail(lib + ': NOTICE.md does not match the pin\'s notice; run node tools/vendor.cjs');
  try { verifyEmbedded(lib, pin, name => { const p = path.join(dest, name); return fs.existsSync(p) ? fs.readFileSync(p) : null; }); }
  catch (e) { fail(e.message); }
}

(async () => {
  const libs = Object.keys(pins).filter(l => !only.length || only.includes(l));
  for (const l of only) if (!pins[l]) fail('no pin named ' + l);
  for (const lib of libs) {
    if (check) checkLib(lib, pins[lib]);
    else {
      try { await vendor(lib, pins[lib]); } catch (e) { fail(e.message); }
    }
  }
  if (check && !process.exitCode) console.log('vendor: ' + libs.length + ' library(ies) match their pins');
})();
