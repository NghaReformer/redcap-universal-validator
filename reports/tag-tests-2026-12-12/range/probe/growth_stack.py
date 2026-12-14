"""Returned values through the real save: scale, position, decimals, months, custom tables; judged at 40 digits from the tables."""
import random, sys, os
sys.argv = [sys.argv[0], '../../../..', 'NUL']
from lib import *
from rec import M, flush
src = open('check.py', encoding='utf-8').read().split("pts = json.load")[0]
g = {}; exec(src, g)
D, mpf, mp, idx, T, where, row_, zraw, val, rnd, txt, pct, q = (g[k] for k in ('D', 'mpf', 'mp', 'idx', 'T', 'where', 'row', 'zraw', 'val', 'rnd', 'txt', 'pct', 'q'))
EX = '../../../../data/references/examples/'
for rid, e in json.load(open(EX + 'index.json', encoding='utf-8'))['references'].items():
    raw = json.loads(open(EX + e['file'], encoding='utf-8').read(), parse_float=str, parse_int=str)
    idx[rid] = e; T[rid] = {'scale': int(raw['scale']), 'first': int(raw['first']), 'male': raw['male'], 'female': raw['female']}
rnd_ = random.Random(7); N = 3000; cases, spec = {}, {}
for i in range(N):
    rid = rnd_.choice(list(idx)); e = idx[rid]; sex = rnd_.choice(('male', 'female')); t = T[rid]; n = len(t[sex])
    ax = D(t['first'] + rnd_.randint(0, n - 1)) / D(t['scale'])
    if rnd_.random() < .4: ax += D(rnd_.choice(('0.1', '0.25', '0.5', '0.7')))
    unit = e.get('axisUnit') if e['axis'] == 'age' else 'by'
    kind = unit if unit in ('by',) or rnd_.random() < .7 else ('months' if unit == 'days' else 'days')
    if unit == 'days' and kind == 'months': ax = (ax / D('30.4375')).quantize(D('0.01'))
    if unit == 'months' and kind == 'days': ax = (ax * D('30.4375')).quantize(D('1'))
    r = t[sex][min(n - 1, n // 2 + rnd_.randint(-n // 4, n // 4))]
    sc = rnd_.choice((None, None, '0.001', '0.1', '10', '0.45359237'))
    med = D(t[sex][max(0, min(n - 1, int((ax if kind == unit else ax) * t['scale']) - t['first']))][1]) if kind == unit else D(r[1])
    y = med * D(str(rnd_.uniform(.6, 1.5))) / D(sc or '1'); dec = rnd_.choice((0, 1, 2, 3)); y = max(y.quantize(D(1).scaleb(-dec)), D(1).scaleb(-dec))
    lo, hi = rnd_.choice((('-2', '2'), ('-3', '3'), ('-2.005', '1.5'), ('-1', '2.33')))
    pos = rnd_.choice((None, '1', '2', '9', '')) if rid in ('who-lhfa', 'who-wfl', 'who-wfh') else None
    odec = rnd_.choice((None, 0, 1, 2, 4)); pd = rnd_.choice((0, 1, 2, 3)); lim = rnd_.choice(('soft', 'hard')); ht = ('-5', '5')
    rule = {'reference': rid, 'sex': '[sex]', 'male': '1', 'female': '2', 'soft': [lo, hi], 'hard': list(ht), 'returnLimits': lim, 'percentileDecimals': pd,
            'return': {'z': '[wz]', 'lower': '[wlo]', 'upper': '[whi]', 'range': '[wrng]', 'percentile': '[wpct]', 'valueAtPercentile:50': '[wp50]', 'valueAtZ:-2.5': '[wm25]', 'valueAtPercentile:99.9': '[w999]'}}
    if odec is not None: rule['decimals'] = odec
    if kind == 'by': rule['by'] = '[ax]'
    else: rule['age'] = {kind: '[ax]'}
    if sc: rule['measureScale'] = float(sc)
    if pos is not None: rule['measured'] = {'field': '[pos]', 'lying': '1', 'standing': '2'}
    d = {'record_id': F('visit'), 'sex': F('visit', type='radio', choices='1, Male | 2, Female'), 'ax': F('visit', validation='number'), 'pos': F('visit', type='radio', choices='1, Lying | 2, Standing | 9, Not known'),
         'weight': F('visit', '@UVRANGE=' + json.dumps(rule), {0: 'integer', 1: 'number_1dp', 2: 'number_2dp', 3: 'number_3dp'}[dec])}
    for f in ('wz', 'wlo', 'whi', 'wrng', 'wpct', 'wp50', 'wm25', 'w999'): d[f] = F('visit', '@READONLY')
    k = f'g{i}'; cases[k] = dict(dict=d, system={'reference-data-dir': os.path.abspath(EX)}, data={'1': {'351': {'record_id': '1', 'sex': '1' if sex == 'male' else '2', 'ax': format(ax, 'f'), 'pos': pos or '', 'weight': format(y, 'f')}}}, user='root', admin=True, do=[{'op': 'save'}])
    spec[k] = (rid, sex, kind, format(ax, 'f'), format(y, 'f'), lo, hi, ht, lim, odec if odec is not None else dec, pd, sc, pos)
o = run(cases, 'gstack')
bad, scored, near, errs = [], 0, 0, 0
for k, s in spec.items():
    rid, sex, kind, ax, y, lo, hi, ht, lim, od, pd, sc, pos = s; e, t = idx[rid], T[rid]
    x = o[k][0]; wrote = {f: v for q_ in x['saves'] for f, v in q_['1']['351'].items()}; bf = x['logs']
    ce = [l for l in bf if l[0] == 'uvalidate-unconfigurable']
    if ce: errs += 1; continue
    add = D(0)
    X = where(e, kind, ax)
    if pos in ('1', '2') and rid in ('who-wfl', 'who-wfh'):
        a = D('0.7') if (rid == 'who-wfl' and pos == '2') else D('-0.7') if (rid == 'who-wfh' and pos == '1') else D(0)
        X = where(e, kind, format(D(ax) + a, 'f'))
    if X is None:
        if wrote: bad.append(('wrote outside the reference', s, wrote))
        continue
    r = row_(e, t, sex, X); Y = mpf(y) * mpf(sc or '1')
    if pos in ('1', '2') and rid == 'who-lhfa':
        day = int(mp.floor(X + mpf('0.5')))
        if pos == '2' and day < 731: Y += mpf('0.7')
        if pos == '1' and day >= 731: Y -= mpf('0.7')
    z = zraw(e, r, Y); scored += 1
    a, tie = rnd(max(mpf('-999.99'), min(mpf('999.99'), z)), 2)
    want = {'wz': (txt(a, 2) if a else '0.00', tie)}; want['wpct'] = pct(z, pd)
    for f, zz in (('wp50', mpf(0)), ('wm25', mpf('-2.5')), ('w999', q('99.9'))):
        v = val(e, r, zz)
        if v is None or v <= 0: want[f] = (None, mpf(1)); continue
        u, tie = rnd(v / mpf(sc or '1'), od); want[f] = (txt(u, od) if u else None, tie)
    for f, (w, tie) in want.items():
        if wrote.get(f) != w:
            if tie < mpf('1e-8'): near += 1
            else: bad.append((f, s, w, wrote.get(f)))
    L, H = (lo, hi) if lim == 'soft' else ht
    z2 = lambda kk: mpf(rnd(zraw(e, r, mpf(kk) / mpf(10) ** od * mpf(sc or '1')), 2)[0]) / 100 if kk >= 1 else None
    for f, lv, step in (('wlo', mpf(L), -1), ('whi', mpf(H), 1)):
        have = wrote.get(f); ok = lambda v: v is not None and (v >= lv if step < 0 else v <= lv)
        if have is None:
            if f == 'whi' and not ok(z2(1)) : continue
            bad.append((f + ' missing', s, None)); continue
        kk = int(D(have).scaleb(od))
        raw = lambda kk: zraw(e, r, mpf(kk) / mpf(10) ** od * mpf(sc or '1')) * 100
        exact = lambda kk: kk >= 1 and abs(abs(raw(kk)) - mp.floor(abs(raw(kk))) - mpf('0.5')) < mpf('1e-9')
        if exact(kk) or exact(kk + step): near += 1; continue   # z is exactly half a hundredth
        if not ok(z2(kk)) or ok(z2(kk + step)): bad.append((f + ' is not the last that passes', s, have, str(z2(kk)), str(z2(kk + step))))
    # the verdict in the log
    zt = mpf(a) / 100; exp = 'hard-low' if zt < -5 else 'hard-high' if zt > 5 else 'soft-low' if zt < mpf(lo) else 'soft-high' if zt > mpf(hi) else None
    got = [l[1]['reason'] for l in bf if l[0] == 'invalid-id-saved']
    if got != ([exp] if exp else []): bad.append(('verdict', s, exp, got, str(zt)))
print(N, 'saves', scored, 'scored', errs, 'configuration errors', near, 'near ties', len(bad), 'bad')
for b in bad[:15]: print(b)
if errs: print([o[k][0]['logs'][0][1]['why'][:300] for k in spec if any(l[0] == 'uvalidate-unconfigurable' for l in o[k][0]['logs'])][:3])
M('returned values and verdict of 3,000 random rules (scale, position, decimals, months, custom tables)', 'P1-P20', 'save', '0 differences from the 40-digit calculation', f'{len(bad)} differences, {scored} scored, {errs} refused', not bad, 'seed 7')
# second pass: the module's own verdict on each bound it wrote, and one unit of the last decimal beyond it
c2 = {}
for k, s in spec.items():
    rid, sex, kind, ax, y, lo, hi, ht, lim, od, pd, sc, pos = s
    if pos in ('1', '2'): continue
    wrote = {f: v for q_ in o[k][0]['saves'] for f, v in q_['1']['351'].items()}
    for f, st in (('wlo', -1), ('whi', 1)):
        if not wrote.get(f): continue
        for nm, v in (('at', D(wrote[f])), ('beyond', D(wrote[f]) + st * D(1).scaleb(-od))):
            if v <= 0: continue
            c = json.loads(json.dumps(cases[k])); c['data']['1']['351']['weight'] = format(v, 'f'); c2[f'{k}|{f}|{nm}'] = c
o2 = {}; ks = list(c2)
for i in range(0, len(ks), 4000): o2.update(run({k: c2[k] for k in ks[i:i + 4000]}, 'gstack2'))
wrong = []
for k in ks:
    g_, f, nm = k.split('|'); lim = spec[g_][8]; R_ = [l[1]['reason'] for l in o2[k][0]['logs'] if l[0] == 'invalid-id-saved']
    side = '-low' if f == 'wlo' else '-high'; hit = (lim + side) in R_ or (lim == 'soft' and ('hard' + side) in R_)
    if hit != (nm == 'beyond'): wrong.append((k, spec[g_], c2[k]['data']['1']['351']['weight'], R_))
print(len(ks), 'bounds judged by the rule itself', len(wrong), 'wrong'); [print(x) for x in wrong[:10]]
M('each written bound passes the rule and the next value beyond it is flagged', 'P1-P20', 'audit', '0 wrong', f'{len(wrong)} of {len(ks)} wrong', not wrong, 'seed 7, second pass')
flush('growth_stack.py')
