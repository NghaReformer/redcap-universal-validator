/* rights_confirm_fuzz.cjs - random hostile pairs of entries through the page's
   verdict (js/engine.js) and the server's (php/Logic.php), compared one by one.
   Run:  node tests/rights_confirm_fuzz.cjs [--pairs N] [--seed N] */
'use strict';
const fs = require('fs'), os = require('os'), path = require('path'), cp = require('child_process');
global.window = {};
global.document = { addEventListener() {}, getElementsByName() { return []; }, readyState: 'complete', body: { appendChild() {} } };
require('../js/engine.js');
const L = window.INSPIREUniversalValidator.confirmLogic;
const arg = (n, d) => { const i = process.argv.indexOf(n); return i < 0 ? d : +process.argv[i + 1]; };
const N = arg('--pairs', 200000); let s = arg('--seed', 20261212);
const rnd = n => { s = (s * 1103515245 + 12345) % 2147483648; return Math.floor(s / 2147483648 * n); };
const A = [...'0123456789', ...'0000111', ...'.,,..+-+-  ', ...'eExXabAB', '\t', '\n', '\r', '\0', '\x0b', '\x0c', '\u00a0', '\u2003', '\u3000', '\ufeff', '\u200b', '\u200e', '\u202a', '\u202c',
  '\u0085', '\u1680', '\u180e', 'é', 'e\u0301', 'É', 'İ', 'ı', 'ß', 'ſ', 'K', '\u0663', '\u0967', '\uff11', '\uff21', '\ud835\udfd9', '\ud83d\ude00', '\u00b2', '\u2460', '\u0e51', '(', ')', '/', '\'', '"', '<', '&', '%', '#', '='];
const word = () => { let t = ''; for (let i = rnd(8); i > 0; i--) t += A[rnd(A.length)]; return t; };
const bend = t => { const k = rnd(9); return k === 0 ? t : k === 1 ? ' ' + t + ' ' : k === 2 ? '0' + t : k === 3 ? t + '0' : k === 4 ? t + '.0' : k === 5 ? t.toUpperCase() : k === 6 ? t.normalize('NFD') : k === 7 ? t.replace(/\D/g, '') : '+' + t; };
const SPECS = [{}, { mark: 'point' }, { mark: 'comma' }, { digits: true }, { caseSensitive: true }, { caseSensitive: true, digits: true }];
const rows = [];
for (let i = 0; i < N; i++) { const a = word(); rows.push([rnd(SPECS.length), a, rnd(3) ? bend(a) : word()]); }
const codes = Object.assign(Object.create(null), { '-9': true, NA: true, '99.0': true });
const mine = rows.map(r => L.verdict(SPECS[r[0]], r[1], r[2], codes));
const f = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'uvfz-')), 'in.json');
fs.writeFileSync(f, JSON.stringify({ specs: SPECS, rows }));
fs.writeFileSync(f + '.php', `<?php ini_set('memory_limit','2G'); require ${JSON.stringify(path.resolve(__dirname, '../php/Logic.php').replace(/\\/g, '/'))};
$c = current(array_filter(get_declared_classes(), function ($k) { return substr($k, -6) === '\\\\Logic' || $k === 'Logic'; }));
$d = json_decode(file_get_contents($argv[1]), true); $o = [];
foreach ($d['rows'] as $r) $o[] = $c::confirmVerdict($d['specs'][$r[0]], $r[1], $r[2], ['-9' => true, 'NA' => true, '99.0' => true]);
echo json_encode($o);`);
const r = cp.spawnSync('php', [f + '.php', f], { maxBuffer: 1 << 30, encoding: 'utf8' });
if (r.status) { console.error(r.stdout.slice(0, 500), r.stderr.slice(0, 500)); process.exit(2); }
const yours = JSON.parse(r.stdout), count = {}; let bad = 0;
mine.forEach((m, i) => { count[m] = (count[m] || 0) + 1; if (m !== yours[i] && bad++ < 12) console.log('DIFFERS', JSON.stringify(SPECS[rows[i][0]]), JSON.stringify(rows[i].slice(1)), 'page', m, 'server', yours[i]); });
console.log(`rights_confirm_fuzz: ${N} pairs, ${bad} where page and server disagree; verdicts ${JSON.stringify(count)}`);
process.exit(bad ? 1 : 0);
