"""Runs both oracles again from the published tables and records the result: growth (40 digits) and fixed limits (Python Decimal)."""
import subprocess, sys, re, os
from lib import HERE, TMP
from rec import M, flush
ROOT = os.path.join(HERE, '..', '..'); t = lambda n: os.path.join(TMP, n)
def sh(*a):
    p = subprocess.run(a, capture_output=True, text=True, encoding='utf-8', cwd=HERE); print(' '.join(os.path.basename(x) for x in a[:2]), p.returncode, (p.stdout + p.stderr)[-400:], flush=True); return p.stdout
for f in ('o_pts.json', 'o_php.json', 'o_js.json', 'o_min.json', 'f_in.json', 'f_php.json', 'f_js.json', 'f_min.json'): os.path.exists(t(f)) and os.remove(t(f))
sh(sys.executable, 'points.py', ROOT, t('o_pts.json')); sh('php', 'eval_php.php', t('o_pts.json'), t('o_php.json')); sh('node', 'eval_js.cjs', t('o_pts.json'), t('o_js.json')); sh('node', 'eval_js.cjs', t('o_pts.json'), t('o_min.json'), 'engine.min.js')
g = sh(sys.executable, 'check.py', ROOT, t('o_pts.json'), t('o_php.json'), t('o_js.json'), t('o_min.json')); m = re.search(r'checks (\d+) bad (\d+)', g)
for sf, ev in (('save', 'PHP'), ('page', 'engine.js and engine.min.js')): M('z-score, percentile, bounds and values at a z-score, 12 references, every table row, between rows, both ends, outside', 'P1-P20', sf, '0 wrong', g.strip().splitlines()[-1] if g else 'no output', bool(m) and m[2] == '0' and int(m[1]) > 500000, ev)
sh(sys.executable, 'fixed_gen.py', 'gen', t('f_in.json')); sh('php', 'fixed_eval.php', t('f_in.json'), t('f_php.json')); sh('node', 'fixed_eval.cjs', t('f_in.json'), t('f_js.json')); sh('node', 'fixed_eval.cjs', t('f_in.json'), t('f_min.json'), '../../../../js/engine.min.js')
f = sh(sys.executable, 'fixed_gen.py', 'check', t('f_in.json'), t('f_php.json'), t('f_js.json'), t('f_min.json')); ok = ' 0 distinct differences' in f and ' 3 runtimes' in f
for sf, ev in (('save', 'PHP'), ('page', 'engine.js and engine.min.js')): M('fixed limits: exact decimals, at the limit, negative, 1e3, comma, blanks', 'P1-P20', sf, '0 differences', f.strip().splitlines()[0] if f else 'no output', ok, ev)
flush('oracle.py')
