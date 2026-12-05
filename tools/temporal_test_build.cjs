#!/usr/bin/env node
/*
 * tools/temporal_test_build.cjs - one test deployment of this branch. TEMPORARY: delete when the
 * camera and OCR spikes are over.
 *
 * Writes one zip whose single folder, universal_validator_v<version>/, is unzipped into REDCap's
 * modules/ folder and holds everything a test needs:
 *   - the module as the release package would ship it, taken from the working tree (uncommitted
 *     work included): tracked and untracked files, less those .gitattributes marks export-ignore,
 *     less untracked files tools/package_rules.json refuses;
 *   - checked as .github/workflows/parity.yml's package job checks a release: its list of required
 *     files and its Python checks (growth tables, engine.min.js, scanner assets, vendored files)
 *     are read from the workflow itself and run on the staged folder, then
 *     tools/package_contents.cjs; the zip is not written when one fails;
 *   - then the spike pages still being run: the camera spike (docs/testbed/CAMERA_SCAN_PHASE0_SPIKE.md)
 *     and the OCR spike (docs/testbed/OCR_SCAN_PHASE0_SPIKE.md, files from
 *     tools/temporal_ocr_spike_build.cjs).
 *
 * The version names the folder, and REDCap reads the module's version from it. It must be above
 * the first version in CHANGELOG.md, not a tag, and not a number tools/release_reserved_versions.json
 * lists: a test build must never share a folder with other code.
 *
 * Usage: node tools/temporal_test_build.cjs --version=X.Y.Z --out=<zip> [--pinroot=DIR] [--q=FILE]
 *   --pinroot, --q: as for tools/temporal_ocr_spike_build.cjs
 */
'use strict';
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const ocr = require('./temporal_ocr_spike_build.cjs');

const ROOT = path.join(__dirname, '..');
const arg = name => { const a = process.argv.find(x => x.startsWith('--' + name + '=')); return a ? a.slice(name.length + 3) : null; };
/* the camera spike's files (tracked, export-ignore): docs/testbed/CAMERA_SCAN_PHASE0_SPIKE.md, section 1 */
const CAMERA_SPIKE = ['pages/temporal_camera_spike.php', 'js/temporal_camera_spike.js'];

const git = (args, input) => execFileSync('git', args, { cwd: ROOT, input, maxBuffer: 1 << 28 });
const z0 = buf => buf.toString('utf8').split('\0').filter(Boolean);
const num = v => v.split('.').map(Number);
const above = (a, b) => { const x = num(a), y = num(b); for (let i = 0; i < 3; i++) if (x[i] !== y[i]) return x[i] > y[i]; return false; };

function checkVersion(v) {
  if (!/^\d+\.\d+\.\d+$/.test(v || '')) throw new Error('--version=X.Y.Z is required (digits only)');
  const changelog = execFileSync(process.execPath, [path.join(ROOT, 'tools', 'release_version.cjs')], { cwd: ROOT }).toString().trim();
  if (!above(v, changelog)) throw new Error('version ' + v + ' is not above ' + changelog + ', the first version in CHANGELOG.md: REDCap would offer it as an older build');
  if (git(['tag', '-l', 'v' + v]).toString().trim()) throw new Error('v' + v + ' is a tag: its folder holds the tagged code');
  const reserved = JSON.parse(fs.readFileSync(path.join(ROOT, 'tools', 'release_reserved_versions.json'), 'utf8')).reserved.map(r => r.version);
  if (reserved.includes(v)) throw new Error(v + ' is reserved in tools/release_reserved_versions.json: a server already holds other code under it');
  return changelog;
}

/* the release's files from the working tree */
function releaseFiles() {
  const tracked = new Set(z0(git(['ls-files', '-z'])));
  const all = z0(git(['ls-files', '-z', '-co', '--exclude-standard'])).filter(p => fs.existsSync(path.join(ROOT, p)) && fs.statSync(path.join(ROOT, p)).isFile());
  /* git archive leaves out a path marked export-ignore, and everything under a folder so marked
     (".github export-ignore" matches the folder, not the files in it) */
  const ancestors = new Set();
  for (const p of all) { const parts = p.split('/'); for (let i = 1; i < parts.length; i++) ancestors.add(parts.slice(0, i).join('/')); }
  const asked = all.concat([...ancestors]);
  const attr = z0(git(['check-attr', '-z', '--stdin', 'export-ignore'], asked.join('\0') + '\0'));
  const ignored = new Set();
  for (let i = 0; i + 2 < attr.length; i += 3) if (attr[i + 2] === 'set') ignored.add(attr[i]);
  const underIgnored = p => { const parts = p.split('/'); for (let i = 1; i <= parts.length; i++) if (ignored.has(parts.slice(0, i).join('/'))) return true; return false; };
  const refuse = JSON.parse(fs.readFileSync(path.join(ROOT, 'tools', 'package_rules.json'), 'utf8')).refuse.map(r => new RegExp(r.pattern));
  const out = [], leftOut = [];
  for (const p of all) {
    if (underIgnored(p)) continue;
    if (!tracked.has(p) && refuse.some(re => re.test(p))) { leftOut.push(p); continue; }
    out.push(p);
  }
  return { files: out.sort(), untrackedIn: out.filter(p => !tracked.has(p)), leftOut };
}

/* the package job of the CI workflow: its required-file list and its Python checks */
function ciChecks(stage) {
  const yml = fs.readFileSync(path.join(ROOT, '.github', 'workflows', 'parity.yml'), 'utf8');
  const job = yml.slice(yml.indexOf('\n  package:'));
  const req = /for f in ([^;]+); do/.exec(job);
  if (!req) throw new Error('the package job of parity.yml has no required-file list');
  const missing = req[1].trim().split(/\s+/).filter(f => !fs.existsSync(path.join(stage, f)));
  if (missing.length) throw new Error('required files missing from the package: ' + missing.join(', '));
  const py = /python3 - <<'PY'\n([\s\S]*?)\n\s*PY\n/.exec(job);
  if (!py) throw new Error('the package job of parity.yml has no Python check block');
  const lines = py[1].split('\n');
  const indent = Math.min(...lines.filter(l => l.trim()).map(l => l.match(/^ */)[0].length));
  const script = path.join(os.tmpdir(), 'temporal_package_checks_' + process.pid + '.py');
  fs.writeFileSync(script, lines.map(l => l.slice(indent)).join('\n') + '\n');
  try { process.stdout.write(execFileSync('python', [script], { cwd: stage })); } finally { fs.rmSync(script, { force: true }); }
  const dev = /for d in ([^;]+); do/.exec(job);
  for (const d of dev ? dev[1].trim().split(/\s+/) : []) if (fs.existsSync(path.join(stage, d))) throw new Error('development-only path in the package: ' + d);
  process.stdout.write(execFileSync(process.execPath, [path.join(ROOT, 'tools', 'package_contents.cjs'), stage]));
  const cfg = JSON.parse(fs.readFileSync(path.join(stage, 'config.json'), 'utf8'));
  if (cfg.namespace !== 'INSPIRE\\UniversalValidator') throw new Error('config.json namespace mismatch');
}

function main() {
  const version = arg('version'), out = arg('out');
  if (!out) throw new Error('--out=<zip> is required');
  const changelog = checkVersion(version);
  const dir = 'universal_validator_v' + version;
  const rel = releaseFiles();
  const stage = fs.mkdtempSync(path.join(os.tmpdir(), 'temporal_test_build_'));
  try {
    for (const p of rel.files) { const t = path.join(stage, p); fs.mkdirSync(path.dirname(t), { recursive: true }); fs.copyFileSync(path.join(ROOT, p), t); }
    execFileSync(process.execPath, [path.join(ROOT, 'tools', 'vendor.cjs'), '--check'], { cwd: ROOT, stdio: 'inherit' });
    ciChecks(stage);
  } finally { fs.rmSync(stage, { recursive: true, force: true }); }

  const files = rel.files.map(p => [p, fs.readFileSync(path.join(ROOT, p))]);
  const have = new Set(rel.files);
  const spikes = CAMERA_SPIKE.map(p => [p, fs.readFileSync(path.join(ROOT, p))]).concat(ocr.spikeFiles(arg('pinroot'), arg('q')));
  for (const [p, buf] of spikes) { if (have.has(p)) throw new Error(p + ' is a release file: a spike adds files, it never replaces one'); have.add(p); files.push([p, buf]); }

  const entries = [], dirs = new Set();
  for (const [p, buf] of files.sort((a, b) => a[0] < b[0] ? -1 : 1)) {
    const parts = (dir + '/' + p).split('/');
    for (let i = 1; i < parts.length; i++) { const d = parts.slice(0, i).join('/') + '/'; if (!dirs.has(d)) { dirs.add(d); entries.push([d, Buffer.alloc(0)]); } }
    entries.push([dir + '/' + p, buf]);
  }
  const head = git(['rev-parse', '--short', 'HEAD']).toString().trim(), branch = git(['rev-parse', '--abbrev-ref', 'HEAD']).toString().trim();
  const changed = z0(git(['diff', '--name-only', '-z', 'HEAD'])).filter(p => have.has(p));
  const comment = 'TEST BUILD, not a release. Branch ' + branch + ' at ' + head + ' with ' + changed.length + ' uncommitted changed file(s) and ' + rel.untrackedIn.length +
    ' untracked file(s), as version ' + version + ' (CHANGELOG.md: ' + changelog + '), plus the camera spike and the OCR spike pages; built ' + new Date().toISOString().slice(0, 16) +
    'Z. Delete the temporal_ files after the spikes, and list ' + version + ' in tools/release_reserved_versions.json once a server holds this folder.';
  const z = ocr.zip(entries, comment);
  fs.mkdirSync(path.dirname(path.resolve(out)), { recursive: true });
  fs.writeFileSync(out, z);
  console.log([
    'release files ' + rel.files.length + ' (' + changed.length + ' with uncommitted changes, ' + rel.untrackedIn.length + ' untracked: ' + rel.untrackedIn.join(', ') + ')',
    'untracked files left out by the package rules: ' + rel.leftOut.length,
    'spike files ' + spikes.length + ' (camera ' + CAMERA_SPIKE.length + ', OCR ' + (spikes.length - CAMERA_SPIKE.length) + ')',
    'zip ' + out + ': ' + entries.length + ' entries, ' + z.length + ' bytes, sha256 ' + ocr.sha256(z),
    'folder ' + dir + '/', comment
  ].join('\n'));
}
try { main(); } catch (e) { console.error('temporal_test_build: ' + e.message); process.exit(1); }
