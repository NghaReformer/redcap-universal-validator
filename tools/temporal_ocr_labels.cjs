#!/usr/bin/env node
/*
 * tools/temporal_ocr_labels.cjs - OCR phase O0 spike: the printable test labels and their truth
 * list (reports/ocr-scan-feasibility-2026-12-05.md, section 11). TEMPORARY: delete after the spike.
 *
 * Writes, from one seed:
 *   docs/testbed/temporal_ocr_test_labels.html  the sheet to print at 100% (A4 or Letter)
 *   js/temporal_ocr_labels.json                 every printed ID, its family, font and size;
 *                                               the spike page scores reads against it
 * Check characters come from the module's own algorithms (the QRCheck core of js/engine.js),
 * read in a vm as the tests do. The families and the sheet's layout are in FAMILIES and PAGES.
 *
 * Usage: node tools/temporal_ocr_labels.cjs [path/to/engine.js]
 *   (default js/engine.js; pass a copy of the committed file while another session edits it)
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..');
const SEED = 20261205;
/* The rule families of the feasibility study (report section 4). chars: what the generator
   draws the payload from (family B is drawn from look-alike-heavy characters on purpose). */
const FAMILIES = {
  A: { pattern: '[A-Z]{2}[0-9]-[0-9]{4}[0-9A-Z]', algorithm: 'iso7064_mod37_36',
    parts: [['ABCDEFGHIJKLMNOPQRSTUVWXYZ', 2], ['0123456789', 1], ['-', 1], ['0123456789', 4]] },
  B: { pattern: '[0-9A-Z]{3}-[0-9A-Z]{4}[0-9A-Z]', algorithm: 'iso7064_mod37_36',
    parts: [['0O1I5S8B2Z6GDQ', 3], ['-', 1], ['0O1I5S8B2Z6GDQ', 4]] },
  C: { pattern: '[0-9]{9}', algorithm: 'damm',
    parts: [['0123456789', 8]] }
};
/* Fonts that print on a Windows or Mac PC without installing anything, and that tube-label
   printers resemble (a plain sans, a condensed sans, two monospaced faces). */
const FONTS = [
  { name: 'Arial', css: 'Arial, Helvetica, sans-serif' },
  { name: 'Arial Narrow', css: '"Arial Narrow", "Helvetica Neue Condensed", Arial, sans-serif' },
  { name: 'Consolas', css: 'Consolas, Menlo, monospace' },
  { name: 'Courier New', css: '"Courier New", Courier, monospace' }
];
/* Each page: a title, a family (or "mixed"), labels per font, the text size in points, the
   label box in mm. Racks are grids of small labels read in multiple mode. */
const PAGES = [
  { key: 'A', title: 'Family A, 10 pt', family: 'A', perFont: 12, pt: 10, box: [44, 15] },
  { key: 'B', title: 'Family B (look-alike characters), 10 pt', family: 'B', perFont: 12, pt: 10, box: [44, 15] },
  { key: 'C', title: 'Family C (digits, Damm check), 10 pt', family: 'C', perFont: 12, pt: 10, box: [44, 15] },
  { key: 'S', title: 'Small text, 7 pt (tube labels), families A, B and C in turn', family: 'mixed', perFont: 12, pt: 7, box: [32, 11] },
  { key: 'R', title: 'Racks, 8 pt (multiple mode)', racks: [{ family: 'A', font: 0 }, { family: 'C', font: 2 }, { family: 'B', font: 1 }], rows: 3, cols: 4, pt: 8, box: [26, 11] }
];
const CONTEXT = ['Site 04  Box 12', 'Visit 2  Serum', 'Cryo 1.8 mL', 'Lot 7731  Exp 2027-06', 'Pos C4', 'Tube 3 of 5'];

function engine(file) {
  const ctx = { console: { log() {}, warn() {}, error() {} } };
  ctx.globalThis = ctx;
  vm.createContext(ctx);
  try { vm.runInContext(fs.readFileSync(file, 'utf8'), ctx); } catch (e) { /* the page part needs a DOM */ }
  if (!ctx.QRCheck) throw new Error('no QRCheck core in ' + file);
  return ctx.QRCheck;
}
function rng(seed) {
  let a = seed >>> 0;
  return () => { a = (a + 0x6D2B79F5) >>> 0; let t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
}
function makeId(Q, fam, rand) {
  const f = FAMILIES[fam];
  let body = '';
  for (const [chars, n] of f.parts) for (let i = 0; i < n; i++) body += chars[Math.floor(rand() * chars.length)];
  const a = Q.ALGORITHMS[f.algorithm];
  const id = body + a.compute(body.replace(/-/g, ''));
  /* the pattern must hold: a payload whose check character falls outside it is drawn again */
  return new RegExp('^' + f.pattern + '$').test(id) ? id : null;
}
function esc(s) { return String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]); }

function main() {
  const Q = engine(process.argv[2] || path.join(ROOT, 'js', 'engine.js'));
  const rand = rng(SEED);
  const used = new Set();
  const next = fam => { for (;;) { const id = makeId(Q, fam, rand); if (id && !used.has(id)) { used.add(id); return id; } } };
  const labels = [], racks = [];
  for (const pg of PAGES) {
    if (pg.racks) {
      pg.racks.forEach((rk, i) => {
        const ids = [];
        for (let k = 0; k < pg.rows * pg.cols; k++) ids.push(next(rk.family));
        racks.push({ name: 'R' + (i + 1), family: rk.family, font: FONTS[rk.font].name, pt: pg.pt, ids });
      });
      continue;
    }
    /* a mixed page is laid out family by family, so the tester changes the rule once per block */
    const fams = pg.family === 'mixed' ? Object.keys(FAMILIES) : [pg.family];
    let n = 0;
    fams.forEach(fam => {
      FONTS.forEach(font => {
        for (let k = 0; k < pg.perFont / fams.length; k++) {
          n++;
          labels.push({ n: pg.key + String(n).padStart(2, '0'), page: pg.key, family: fam, id: next(fam), font: font.name, pt: pg.pt, context: CONTEXT[Math.floor(rand() * CONTEXT.length)] });
        }
      });
    });
  }
  const families = {};
  /* each family's example is its first printed ID, so it passes the family's check by construction */
  for (const [k, f] of Object.entries(FAMILIES)) families[k] = { pattern: f.pattern, algorithm: f.algorithm, example: labels.concat(...racks.map(r => r.ids.map(id => ({ id, family: r.family })))).find(l => l.family === k).id };
  const truth = { _comment: 'Written by tools/temporal_ocr_labels.cjs (OCR phase O0 spike). TEMPORARY.', seed: SEED, families, labels, racks };
  fs.writeFileSync(path.join(ROOT, 'js', 'temporal_ocr_labels.json'), JSON.stringify(truth, null, 1) + '\n');

  const fontCss = name => FONTS.find(f => f.name === name).css;
  const label = (l, box) => '<div class="lab" style="width:' + box[0] + 'mm;height:' + box[1] + 'mm;font-family:' + esc(fontCss(l.font)) + ';font-size:' + l.pt + 'pt">' +
    '<span class="no">' + esc(l.n) + '</span><span class="ctx">' + esc(l.context || '') + '</span><span class="id">' + esc(l.id) + '</span></div>';
  let body = '';
  for (const pg of PAGES) {
    body += '<section class="page"><h2>' + esc(pg.title) + '</h2>';
    if (pg.racks) {
      racks.forEach(rk => {
        body += '<h3>Rack ' + esc(rk.name) + ': family ' + rk.family + ', ' + esc(rk.font) + '</h3><div class="rack" style="grid-template-columns:repeat(' + pg.cols + ',' + pg.box[0] + 'mm)">';
        rk.ids.forEach((id, i) => { body += '<div class="lab cap" style="width:' + pg.box[0] + 'mm;height:' + pg.box[1] + 'mm;font-family:' + esc(fontCss(rk.font)) + ';font-size:' + pg.pt + 'pt"><span class="id">' + esc(id) + '</span><span class="no">' + (i + 1) + '</span></div>'; });
        body += '</div>';
      });
    } else if (pg.family === 'mixed') {
      Object.keys(FAMILIES).forEach(fam => {
        body += '<h3>Family ' + fam + ' (rule ' + fam + '), four fonts</h3><div class="grid">' + labels.filter(l => l.page === pg.key && l.family === fam).map(l => label(l, pg.box)).join('') + '</div>';
      });
    } else {
      FONTS.forEach(font => {
        body += '<h3>' + esc(font.name) + '</h3><div class="grid">' + labels.filter(l => l.page === pg.key && l.font === font.name).map(l => label(l, pg.box)).join('') + '</div>';
      });
    }
    body += '</section>';
  }
  const fam = Object.entries(families).map(([k, f]) => '<tr><td>' + k + '</td><td><code>' + esc(f.pattern) + '</code></td><td>' + esc(f.algorithm) + '</td><td>' + esc(f.example) + '</td></tr>').join('');
  const list = labels.map(l => '<tr><td>' + esc(l.n) + '</td><td>' + l.family + '</td><td><code>' + esc(l.id) + '</code></td><td>' + esc(l.font) + '</td><td>' + l.pt + '</td></tr>').join('') +
    racks.map(r => r.ids.map((id, i) => '<tr><td>' + r.name + '-' + (i + 1) + '</td><td>' + r.family + '</td><td><code>' + esc(id) + '</code></td><td>' + esc(r.font) + '</td><td>' + r.pt + '</td></tr>').join('')).join('');
  const html = '<!DOCTYPE html>\n<html lang="en">\n<head>\n<meta charset="utf-8">\n<title>OCR scan test labels (phase O0)</title>\n<style>\n' +
    '@page { margin: 10mm; }\n' +
    'body { font: 10pt/1.35 Arial, sans-serif; color: #000; margin: 0; }\n' +
    '.page { page-break-after: always; break-after: page; }\n' +
    'h1 { font-size: 14pt; margin: 0 0 2mm; } h2 { font-size: 12pt; margin: 0 0 2mm; } h3 { font-size: 9pt; margin: 3mm 0 1mm; color: #444; }\n' +
    '.note { font-size: 8.5pt; color: #333; margin: 0 0 3mm; max-width: 180mm; }\n' +
    '.grid { display: flex; flex-wrap: wrap; gap: 2mm; }\n' +
    '.rack { display: grid; gap: 1.5mm; margin-bottom: 4mm; }\n' +
    '.lab { box-sizing: border-box; border: 0.2mm solid #888; border-radius: 1mm; padding: 1mm 1.5mm; position: relative; display: flex; flex-direction: column; justify-content: center; overflow: hidden; }\n' +
    '.lab .no { position: absolute; top: 0.4mm; right: 1mm; font: 5pt Arial, sans-serif; color: #666; }\n' +
    '.lab .ctx { font-size: 0.7em; color: #222; white-space: nowrap; }\n' +
    '.lab .id { white-space: nowrap; letter-spacing: 0.02em; }\n' +
    '.lab.cap { align-items: center; }\n' +
    'table { border-collapse: collapse; font-size: 8pt; } td, th { border-bottom: 0.2mm solid #ccc; padding: 0.5mm 2mm; text-align: left; }\n' +
    '@media screen { body { margin: 12px; } .page { border-bottom: 2px dashed #bbb; padding-bottom: 12px; margin-bottom: 16px; } }\n' +
    '</style>\n</head>\n<body>\n' +
    '<section class="page"><h1>OCR scan test labels, phase O0</h1>' +
    '<p class="note">Print at 100% ("actual size", no "fit to page"), in black, on plain paper. Run sheet: <code>docs/testbed/OCR_SCAN_PHASE0_SPIKE.md</code>. The spike page knows every ID here (<code>js/temporal_ocr_labels.json</code>) and scores each read against them. Generated by <code>tools/temporal_ocr_labels.cjs</code>, seed ' + SEED + '; check characters by the module\'s own algorithms. Temporary: delete after the spike.</p>' +
    '<table><tr><th>Family</th><th>Pattern</th><th>Check</th><th>Example</th></tr>' + fam + '</table>' +
    '<p class="note">Pages: A, B and C carry 48 labels each (12 in each of 4 fonts) at 10 pt; page S carries 48 labels at 7 pt, 16 of each family in turn; page R carries 3 racks of 12 labels at 8 pt for multiple mode. The small number in each label\'s corner is its name in the results.</p></section>\n' +
    body +
    '<section><h2>Truth list</h2><table><tr><th>Label</th><th>Family</th><th>ID</th><th>Font</th><th>pt</th></tr>' + list + '</table></section>\n</body>\n</html>\n';
  fs.writeFileSync(path.join(ROOT, 'docs', 'testbed', 'temporal_ocr_test_labels.html'), html);
  console.log('labels ' + labels.length + ', racks ' + racks.length + ' x ' + racks[0].ids.length + '; wrote js/temporal_ocr_labels.json and docs/testbed/temporal_ocr_test_labels.html');
}
main();
