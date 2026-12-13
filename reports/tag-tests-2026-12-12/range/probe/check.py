"""Independent oracle: LMS z-score, percentile and bounds at 40 digits (mpmath), from the tables and the documents only."""
import json, sys
from decimal import Decimal as D
from mpmath import mp, mpf, ncdf, erfinv, sqrt, floor, exp, log, power
mp.dps = 40
root, ptsf = sys.argv[1], sys.argv[2]; outs = sys.argv[3:]
idx = json.load(open(root + '/data/references/index.json', encoding='utf-8'))['references']
T = {}
for rid, e in idx.items():
    raw = json.loads(open(root + '/data/references/' + e['file'], encoding='utf-8').read(), parse_float=str, parse_int=str)
    T[rid] = {'scale': int(raw['scale']), 'first': int(raw['first']), 'male': raw['male'], 'female': raw['female']}
MONTH = mpf('30.4375')
def where(e, kind, ax):
    v = mpf(str(D(ax)))
    if kind == 'by': x = v
    else:
        if v < 0: return None
        x = v if kind == e['axisUnit'] else (v * MONTH if kind == 'months' else v / MONTH)
    v = e['valid']
    if x < mpf(v['min']): return None
    if 'max' in v and x > mpf(v['max']): return None
    if 'below' in v and x >= mpf(v['below']): return None
    return x
def row(e, t, sex, x):
    g = x * t['scale']; R = lambda k: [mpf(a) for a in t[sex][int(k) - t['first']]]
    if e['lookup'] == 'round': return R(floor(g + mpf('0.5')))
    k = floor(g); f = g - k; a = R(k)
    if e['lookup'] == 'floor' or f == 0: return a
    b = R(k + 1); return [a[i] + f * (b[i] - a[i]) for i in range(3)]
def sd(k, r):
    L, M, S = r
    if L == 0: return M * exp(S * k)
    b = 1 + L * S * k
    return M * power(b, 1 / L) if b > 0 else None
def zraw(e, r, y):
    L, M, S = r
    z = log(y / M) / S if L == 0 else (power(y / M, L) - 1) / (L * S)
    if e['adjust'] == 'who-restricted':
        if z > 3: z = 3 + (y - sd(3, r)) / (sd(3, r) - sd(2, r))
        elif z < -3: z = -3 + (y - sd(-3, r)) / (sd(-2, r) - sd(-3, r))
    return z
def val(e, r, z):
    if e['adjust'] == 'who-restricted' and z > 3: return sd(3, r) + (z - 3) * (sd(3, r) - sd(2, r))
    if e['adjust'] == 'who-restricted' and z < -3: return sd(-3, r) + (z + 3) * (sd(-2, r) - sd(-3, r))
    return sd(z, r)
def rnd(v, d):
    s = v * mpf(10) ** d; n = floor(abs(s) + mpf('0.5')); tie = abs((abs(s) + mpf('0.5')) - floor(abs(s) + mpf('0.5') + mpf('0.5')))
    return (int(n) if v >= 0 else -int(n)), tie
def txt(n, d):
    return ('-' if n < 0 else '') + (format(D(abs(n)).scaleb(-d), 'f') if d else str(abs(n)))
def pct(z, d):
    n, tie = rnd(ncdf(z) * 100, d); return txt(max(1, min(10 ** (d + 2) - 1, n)), d), tie
def q(p): return sqrt(mpf(2)) * erfinv(2 * mpf(p) / 100 - 1)
Q97, Q01 = q('97'), q('0.1')
pts = json.load(open(ptsf)); res = [json.load(open(o)) for o in outs]
bad, near, n, par = [], 0, 0, 0
for i, (rid, sex, kind, ax, y, lo, hi, dec, extra) in enumerate(pts):
    e, t = idx[rid], T[rid]
    x = where(e, kind, ax)
    got = [r[i] for r in res]
    if any(g != got[0] for g in got[1:]): par += 1; bad.append(('PHP/JS differ', pts[i], got))
    g = got[0]
    if x is None:
        n += 1
        if g[0] == 'ok': bad.append(('outside but scored', pts[i], g))
        continue
    if g[0] != 'ok': bad.append(('inside but not scored', pts[i], g)); continue
    r = row(e, t, sex, x); z = zraw(e, r, mpf(y))
    def cmp(what, want, tie, have):
        global near, n
        n += 1
        if want != have:
            if tie < mpf('1e-8'): near += 1
            else: bad.append((what + ' want ' + str(want), pts[i], have))
    a, tie = rnd(max(mpf('-999.99'), min(mpf('999.99'), z)), 2); cmp('z', txt(a, 2) if a else '0.00', tie, g[1])
    for k, d in ((2, 1), (3, 3)):
        w, tie = pct(z, d); cmp('pct' + str(d), w, tie, g[k])
    if extra:
        z2 = lambda kk: mpf(rnd(zraw(e, r, mpf(kk) / mpf(10) ** dec), 2)[0]) / 100 if kk >= 1 else None
        for which, have, lim in (('lower', g[4], lo), ('upper', g[5], hi)):
            n += 1
            if have is None: bad.append((which + ' missing', pts[i], g)); continue
            k = int(D(have).scaleb(dec)); L = mpf(lim); step = -1 if which == 'lower' else 1
            ok = (lambda v: v is not None and (v >= L if which == 'lower' else v <= L))
            if not ok(z2(k)): bad.append((which + ' does not pass', pts[i], have))
            if ok(z2(k + step)): bad.append((which + ' is not the last that passes', pts[i], have))
        for j, zz in enumerate((mpf(-2), mpf('3.5'), Q97, Q01)):
            v = val(e, r, zz)
            if v is None or v <= 0: cmp('valueAt', None, mpf(1), g[7 + j]); continue
            a, tie = rnd(v, 2); cmp('valueAt' + str(j), txt(a, 2) if a else None, tie, g[7 + j])
print('checks', n, 'bad', len(bad), 'near ties', near, 'php/js differ', par)
for b in bad[:25]: print(b)
