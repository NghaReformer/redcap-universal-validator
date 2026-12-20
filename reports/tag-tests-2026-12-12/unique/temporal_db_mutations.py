"""The 43 database mutants not run before: 40 of tests/lookup_index_mutations.py, 3 of tests/counter_mutations.py.
Code from a git ref, one PHP process in my container, one engine. Finished ones are in the log and are skipped, so a
stopped run goes on. A file temporal_rest43.stop beside this script ends it after the running mutant.
Usage: temporal_rest43.py <ref> <engine> [--dry]"""
import importlib.util, os, pathlib, subprocess, sys, time
os.environ['MSYS_NO_PATHCONV'] = '1'
HERE = pathlib.Path(__file__).parent
ref, engine, dry = sys.argv[1], sys.argv[2], '--dry' in sys.argv
sha = subprocess.run(['git', 'rev-parse', '--short', ref + '^{commit}'], capture_output=True, text=True, check=True).stdout.strip()
LOG = HERE / f'rest43_{sha}_{engine}.log'
BOX, W = 'uvtag-unique-run', '/r43'
def show(f): return subprocess.run(['git', 'show', f'{sha}:{f}'], capture_output=True, check=True).stdout.decode('utf-8')
def runner(n):
    p = HERE / f'temporal_{n}_{sha}.py'; p.write_text(show(f'tests/{n}_mutations.py'), encoding='utf-8', newline='')
    sp = importlib.util.spec_from_file_location(n, p); m = importlib.util.module_from_spec(sp); sp.loader.exec_module(m); return m
li, co = runner('lookup_index'), runner('counter')
DONE = {'a composite key leaves out the project', 'the key leaves out the project', 'a composite key is the MD5 of its material',
        'the repeat buckets merged', "the event's row is no entry", 'a field that does not repeat counts on any instance', 'a slot of only spaces is keyed'}
new = {x[0] for x in li.MUTATIONS[-9:]}
todo = [(x, 'lookup_index,lookup_walk') for x in li.MUTATIONS if x[-1] == li.MYSQL]   # every one; those in the log are skipped
todo += [(x, 'counter') for x in co.MUTATIONS if x[-1] == co.MYSQL]
src = {}
for (name, f, a, b, _), _c in todo:
    src.setdefault(f, show(f)); n = src[f].count(a)
    if n != 1: sys.exit(f'{name}: anchor found {n} times in {f}')
print(f'{sha} {engine}: {len(todo)} mutants, every anchor found once, files {sorted(src)}', flush=True)
if dry: sys.exit()
def sh(*a, inp=None): return subprocess.run(['docker', 'exec', '-i', BOX, *a], input=inp, capture_output=True, check=True)
def run(cases):
    p = subprocess.run(['docker', 'exec', '-w', W, '-e', 'UV_DB_HOST=uvtag-' + engine, '-e', 'UV_DB_PORT=3306', '-e', 'UV_DB_USER=root', '-e', 'UV_DB_PASS=uvtest',
        '-e', 'UV_DB_NAME=uv_test', '-e', 'UV_DB_SCHEMA_PREFIX=uv_unique', '-e', 'UV_CASES=' + cases, '-e', 'UV_WALK_SEEDS=2', '-e', 'UV_WALK_STEPS=40',
        BOX, 'php', 'tests/mysql/run.php'], stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    out = p.stdout.decode('utf-8', 'replace').splitlines()
    fails = [l.strip()[:170] for l in out if 'FAIL' in l or 'Fatal' in l or 'threw' in l]
    # The counter race of 2.9.0 (fails about one run in three, unchanged code): these two lines alone prove nothing.
    real = [l for l in fails if not any(r in l for r in RACE)]
    return p.returncode, (real or fails or [None])[0], (out or [''])[-1][:120], bool(fails) and not real
RACE = ('each deleted record retired exactly once', 'and each made again holds one new number')
def judged(cases):
    for i in range(3):
        code, hit, last, race = run(cases)
        if code == 0 or not race: return code, hit, last, i + 1
    return code, hit + ' (the race lines, 3 of 3 runs)', last, 3
def say(t): print(t, flush=True); LOG.open('a', encoding='utf-8').write(t + '\n')
sh('sh', '-c', f'rm -rf {W}; mkdir {W}')
# git archive leaves tests/ out (export-ignore): send the checkout, which must be this commit and clean
head = subprocess.run(['git', 'rev-parse', '--short', 'HEAD'], capture_output=True, text=True, check=True).stdout.strip()
if head != sha or subprocess.run(['git', 'status', '--porcelain', '--', 'php', 'js', 'tests', 'UniversalValidator.php'], capture_output=True, text=True).stdout.strip():
    sys.exit(f'the checkout is {head}, not a clean {sha}')
sh('tar', '-C', W, '-xf', '-', inp=subprocess.run(['tar', '-cf', '-', 'UniversalValidator.php', 'php', 'js', 'tests', 'data', 'config.json', 'docs', 'README.md'], capture_output=True, check=True).stdout)
for c in ('lookup_index,lookup_walk', 'counter'):
    code, hit, last, n = judged(c); say(f'BASE {c}: exit {code} {last} (runs: {n})')
    if code: sys.exit(f'the unchanged code fails: {hit}')
have = {l.split('\t')[1] for l in LOG.read_text(encoding='utf-8').splitlines() if l.startswith(('killed\t', 'SURVIVED\t'))}
for (name, f, a, b, _), c in todo:
    if name in have: continue
    if (HERE / 'temporal_rest43.stop').exists(): say('stopped by the stop file'); break
    import ctypes
    class M(ctypes.Structure): _fields_ = [('l', ctypes.c_ulong), ('load', ctypes.c_ulong)] + [(k, ctypes.c_ulonglong) for k in ('tp', 'ap', 'tf', 'af', 'tv', 'av', 'ae')]
    st = M(); st.l = ctypes.sizeof(M); ctypes.windll.kernel32.GlobalMemoryStatusEx(ctypes.byref(st))
    if st.ap < 3 * 2**30: say(f'stopped: only {st.ap / 2**30:.1f} GB memory free'); break
    sh('sh', '-c', f'cat > {W}/{f}', inp=src[f].replace(a, b).encode('utf-8'))
    t = time.time(); code, hit, last, n = judged(c)
    sh('sh', '-c', f'cat > {W}/{f}', inp=src[f].encode('utf-8'))
    # no FAIL line and no clean end: the container or the server went away, which proves nothing
    say(f"{'SURVIVED' if code == 0 else 'killed' if hit else 'UNCLEAR'}\t{name}\t{time.time()-t:.0f}s, {n} run(s)\t{hit or last}")
n = LOG.read_text(encoding='utf-8')
say(f"end: {sum(l.startswith('killed') for l in n.splitlines())} killed, {sum(l.startswith('SURVIVED') for l in n.splitlines())} survived of {len(todo)}")
