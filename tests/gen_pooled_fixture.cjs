/*
 * gen_pooled_fixture.cjs — freeze the browser pooled-parser behavior.
 *
 * Loads the verified js/engine.js, drives its pooled factory (QRIDPooledInit)
 * over a set of representative configs/inputs, and records parse() output as
 * tests/pooled_fixture.json. Both runtimes then recompute these segments and
 * fail on any mismatch (tests/pooled_js.cjs and tests/pooled_php.php), which is
 * what lets the PHP port claim parity with the browser parser.
 *
 * Deterministic: valid members are minted with the engine's own appendCheck, so
 * the fixture never hard-codes a check character. Run:
 *   node tests/gen_pooled_fixture.cjs        # rewrites tests/pooled_fixture.json
 */
'use strict';
const fs = require('fs');
const path = require('path');

global.window = {};
global.document = {
  addEventListener() {},
  getElementsByName() { return []; },
  createElement() { return { style: {}, setAttribute() {}, appendChild() {}, insertBefore() {} }; },
  readyState: 'complete',
  body: { addEventListener() {} },
};
require(path.join(__dirname, '..', 'js', 'engine.js'));
const NS = global.window.INSPIREUniversalValidator;
const Q = NS.engine;
const mod37 = 'iso7064_mod37_36';
// makeScheme() computes the .active flag appendCheck needs — a raw literal would
// be treated as inactive and mint no check character.
const MINT = Q.makeScheme({ algorithm: mod37, source: 'normalized_id', placement: 'append', enabled: true,
  normalize_rules: { strip_delimiters: '', uppercase: true, unify_unicode_dashes: true, keep_only: null } });
const app = (id) => Q.appendCheck(id, MINT);

function parseWith(config, input) {
  NS.pooledInit(Object.assign({ fields: [] }, config));
  return NS.lastPooled.parse(input);
}

// ---- representative valid members (minted, so they carry real check chars) ----
const A = app('0ABC0000'), B = app('0ABC0001'), C = app('0DEF0009');   // 9-char mod37,36 IDs
// (each is 9 chars: 8-char base + 1 check char)
const cases = [];
function add(label, config, input) { cases.push({ label, config, input, segs: parseWith(config, input) }); }

const checkCfg = { algorithm: mod37, source: 'normalized_id', strip: '-/ _|\\', idLengths: [9] };

add('clean pool of three', checkCfg, A + B + C);
add('pool with trailing junk', checkCfg, A + B + 'ZZ');
add('pool with a duplicate', checkCfg, A + B + A);
add('space/comma separated', checkCfg, A + ', ' + B + ' ' + C);
add('single member only', checkCfg, B);
add('all junk (no member)', checkCfg, 'ZZZZZZZZ');

// check + format pattern: a well-formed-but-wrong-check member surfaces as its own bad chip
const patCfg = { algorithm: mod37, source: 'normalized_id', strip: '-/ _|\\',
                 idPattern: '[0-9A-Z]{9}', idLengths: [9] };
const badB = B.slice(0, -1) + (B.slice(-1) === 'X' ? 'Y' : 'X');   // valid shape, broken check
add('check+pattern with a bad member', patCfg, A + badB + C);

// regex-only legacy project (no check character): shape is the whole test
const regexCfg = { algorithm: 'none', source: 'normalized_id', strip: '-/ _|\\',
                   idPattern: 'FC[0-9]{4}', idMinLen: 6, idMaxLen: 6 };
add('regex-only pool', regexCfg, 'FC0001FC0002XY');

// The junk re-scan must only offer lengths the rule DECLARES. It used to walk
// the contiguous range minLen..maxLen, so a non-contiguous idLengths set let it
// stamp an "invalid ID" chip at a length the segmentation pass can never
// produce. The pattern below matches at exactly 11 characters; the first rule
// declares only 10 and 12, so 11 must never be reported, while the second rule
// declares the whole 10..12 range and therefore SHOULD report it. The pair is
// what makes this a real lock rather than a coincidence.
const gapPat = 'Z[0-9A-Z]{10}';                       // matches only at length 11
const gapJunk = 'ZQQQQQQQQQQ';                        // 11 chars, matches gapPat
add('idLengths gap: re-scan must skip the undeclared length',
    { algorithm: 'iso7064_mod37_36', source: 'normalized_id', strip: '-/ _|\\',
      idPattern: gapPat, idLengths: [10, 12] }, gapJunk);
add('idMinLen/idMaxLen range: the same length IS declared, so it is reported',
    { algorithm: 'iso7064_mod37_36', source: 'normalized_id', strip: '-/ _|\\',
      idPattern: gapPat, idMinLen: 10, idMaxLen: 12 }, gapJunk);

// ---- multi-format rules: one field, four ID families -----------------------
// The sample-transportation case. GHIT carries NO check character, the other
// three carry ISO 7064 Mod 37,36, and all four arrive in one box. These freeze
// the (alternate, length) candidate walk, the union KEEP set, and the per-
// alternate junk re-scan across BOTH runtimes.
const MINT_DASH = Q.makeScheme({ algorithm: mod37, source: 'normalized_id', placement: 'append', enabled: true,
  normalize_rules: { strip_delimiters: '-', uppercase: true, unify_unicode_dashes: true, keep_only: null } });
const appD = (id) => Q.appendCheck(id, MINT_DASH);
const FC = 'FC1-0589', FC2 = 'FC3-0179';
const SK = appD('SK1-0123'), DT = appD('DT1-12345'), ST = appD('ST3-77012');
const altCfg = { strip: '-', alternates: [
  { label: 'GHIT',       pattern: 'FC[1-9]-[0-9]{4}',         algorithm: 'none', lengths: [8] },
  { label: 'START4KIDS', pattern: 'SK[1-5]-[0-9]{4}[0-9A-Z]', algorithm: mod37,  lengths: [9] },
  { label: 'DARETB',     pattern: 'DT[1-2]-[0-9]{5}[0-9A-Z]', algorithm: mod37,  lengths: [10] },
  { label: 'SCREENTB',   pattern: 'ST[1-5]-[0-9]{5}[0-9A-Z]', algorithm: mod37,  lengths: [10] },
] };
add('mixed manifest, jammed with no separators', altCfg, FC + SK + DT + ST);
add('mixed manifest, comma/space separated', altCfg, FC + ', ' + SK + ' ' + DT + '  ' + ST);
// a mis-scanned START4KIDS member must be CAUGHT, never swallowed into a
// neighbour: this is the protection regex-only mode cannot give
add('mixed manifest, one broken check character', altCfg,
    FC + ' ' + SK.slice(0, 5) + (SK[5] === '9' ? '8' : '9') + SK.slice(6) + ' ' + DT);
add('mixed manifest with junk between members', altCfg, FC + 'ZZ' + DT);
// two 8-char format-only members back to back: 16 is not a declared length, so
// the union sum-swallow reasoning must keep them apart
add('two adjacent format-only members stay two', altCfg, FC + FC2);

// Shape ownership: a format-only alternate may share a length with a
// check-bearing one. A token the check-bearing pattern shapes must pass that
// check; the format-only alternate takes only tokens no check-bearing pattern
// shapes. Disjoint shapes (the HIV viral-load codes) and overlapping ones (the
// 2026-08-27 round-3 LEGACY/MINTED pair) both have to hold in both runtimes.
const brk = (id) => id.slice(0, -1) + (id.slice(-1) === 'A' ? 'B' : 'A');   // same class, broken check
const C1 = app('C1234'), Z9 = app('Z9876');
const hivCfg = { strip: '-', alternates: [
  { label: 'CHECKED', pattern: '[C-Z][0-9]{4}[0-9A-Z]', algorithm: mod37,  lengths: [6] },
  { label: 'LEGACY',  pattern: '[AB][0-9]{5}',          algorithm: 'none', lengths: [6] },
] };
add('ownership: disjoint same-length run', hivCfg, C1 + 'A12345' + Z9 + 'B00001');
add('ownership: broken check member is caught', hivCfg, brk(C1) + 'A12345');
add('ownership: broken check member alone', hivCfg, brk(Z9));
const M9 = app('ABCDEFGH');
const overlapCfg = { strip: '-', alternates: [
  { label: 'LEGACY', pattern: '[0-9A-Z]{9}',   algorithm: 'none', lengths: [9] },
  { label: 'MINTED', pattern: '\\D[0-9A-Z]{8}', algorithm: mod37,  lengths: [9] },
] };
add('ownership: overlapping shapes, good minted ID', overlapCfg, M9);
add('ownership: overlapping shapes, broken minted ID', overlapCfg, brk(M9));
add('ownership: overlapping shapes, legacy-only shape', overlapCfg, '123456789');
add('ownership: overlapping shapes, mixed run', overlapCfg, '123456789' + brk(M9) + M9);
// declaration order is irrelevant: the format-only alternate listed first
// still cannot take a token the check-bearing one shapes
add('ownership: format-only declared first', { strip: '-', alternates: [
  overlapCfg.alternates[0], overlapCfg.alternates[1]] }, brk(M9) + ' ' + M9);
add('ownership: format-only declared last', { strip: '-', alternates: [
  overlapCfg.alternates[1], overlapCfg.alternates[0]] }, brk(M9) + ' ' + M9);
// regex syntax is not a separator: the comma of {6,7} and the ":" of (?:...)
// must not survive cleaning, so commas typed between members are dropped
add('keep: {n,m} comma is syntax, not a separator',
  { algorithm: 'none', idPattern: '[A-Z][0-9]{6,7}', idLengths: [7, 8] }, 'A123456,B1234567, C765432');
add('keep: (?:...) prefix is syntax, not a separator', { strip: '-', alternates: [
  { label: 'GRP', pattern: '(?:SK)[1-5][0-9]{4}[0-9A-Z]', algorithm: mod37,  lengths: [8] },
  { label: 'OLD', pattern: 'FC[1-9][0-9]{4}',             algorithm: 'none', lengths: [7] },
] }, appD('SK10123') + ':FC10589');
// an escaped separator is literal: "\\:" and "\\x3A" both match ":"
add('keep: escaped separator \\: is kept', { algorithm: 'none', idPattern: 'A\\:B[0-9]{3}', idLengths: [6] },
  'A:B123 A:B456');
add('keep: hex-escaped separator \\x3A is kept', { algorithm: 'none', idPattern: 'A\\x3AB[0-9]{3}', idLengths: [6] },
  'A:B123,A:B456');
// ownership is per declared length: CHK's pattern also matches 8 characters,
// but CHK only produces 9, so the 8-character token stays OLD's
add('ownership: owners only at declared lengths', { strip: '-', alternates: [
  { label: 'CHK', pattern: '[A-Z][0-9A-Z]{7}[0-9A-Z]?', algorithm: mod37,  lengths: [9] },
  { label: 'OLD', pattern: '[A-Z][0-9]{7}',             algorithm: 'none', lengths: [8] },
] }, 'A1234567 ' + M9);

// A separator the person typed keeps two IDs apart (VALIDATE-1). With the
// default lengths 8 to 14 a wrong ID and its neighbour were cut up into other,
// valid IDs: 93 of 30,000 boxes of two IDs of 10 characters, one mistyped, read
// "all verified", and 45 of 4,000 boxes of twelve IDs of 8.
const sepCfg = { algorithm: mod37 };
const D = [0, 1, 2, 3, 4, 5].map((i) => app('KP' + String(70413 + 977 * i) + 'QR'));   // 10 characters each
for (const [name, sep] of [['comma', ', '], ['semicolon', ';'], ['line break', '\n'], ['tab', '\t'], ['space', ' '], ['bar', ' | ']]) {
  add('separator: ' + name + ', every ID of the box with one wrong one', sepCfg,
    D.map((id, i) => (i === 2 ? id.slice(0, 4) + (id[4] === '7' ? '8' : '7') + id.slice(5) : id)).join(sep));
}
add('separator: an ID in groups of characters is one ID', sepCfg, D[0].slice(0, 3) + ' ' + D[0].slice(3, 7) + ' ' + D[0].slice(7) + ', ' + D[1]);
add('separator: no ID runs past a comma', sepCfg, D[0].slice(0, 5) + ',' + D[0].slice(5));
add('separator: one the pattern uses is part of the ID', { algorithm: 'none', idPattern: 'A,[0-9]{3}', idLengths: [5] }, 'A,123 A,456');
add('separator: jammed IDs are still read apart', sepCfg, D[0] + D[1]);
add('separator: words that are no IDs', checkCfg, 'two IDs: ' + A + ' and ' + B);

const out = {
  generated_by: 'tests/gen_pooled_fixture.cjs',
  note: 'Frozen browser pooled-parser output; recomputed by pooled_js.cjs and pooled_php.php.',
  cases,
};
fs.writeFileSync(path.join(__dirname, 'pooled_fixture.json'), JSON.stringify(out, null, 2) + '\n');
console.log('wrote tests/pooled_fixture.json with ' + cases.length + ' cases');
for (const c of cases) {
  const ids = c.segs.filter((s) => s.type === 'id');
  console.log('  ' + c.label.padEnd(34) + ' -> ' +
    ids.length + ' id(s), ' + c.segs.filter((s) => s.type === 'junk').length + ' junk run(s)');
}
