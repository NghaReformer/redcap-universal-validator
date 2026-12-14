"""Test points for the independent @UVRANGE growth oracle. Reads only the published tables (data/references/who)."""
import json, random, sys, io
from decimal import Decimal as D
random.seed(20261212)
root = sys.argv[1]; out = sys.argv[2]
idx = json.load(open(root + '/data/references/index.json', encoding='utf-8'))['references']
pts = []
def add(ref, sex, kind, ax, y, lo='-2', hi='2', dec=1, extra=0):
    pts.append([ref, sex, kind, ax, y, lo, hi, dec, extra])
for rid, e in idx.items():
    t = json.load(open(root + '/data/references/' + e['file'], encoding='utf-8'))
    sc, first = t['scale'], t['first']
    kind = 'by' if e['axis'] != 'age' else e['axisUnit']
    restricted = e['adjust'] != 'none'
    for sex in ('male', 'female'):
        rows = t[sex]
        for i, (L, M, S) in enumerate(rows):
            key = first + i
            ax = D(key) / D(sc)
            axt = format(ax.normalize(), 'f')
            # every table position: five spread values and values near the usual cut-offs
            zs = [random.uniform(-7, 7) for _ in range(3)] + [random.choice([-3, -2, 2, 3]) + random.uniform(-.02, .02), random.uniform(-3, 3)]
            for n, z in enumerate(zs):
                b = 1 + L * S * z
                y = M * (b ** (1 / L) if L and b > 0 else pow(2.718281828459045, S * z)) if b > 0 else M * .3
                d = random.choice([1, 2, 2, 3])
                yt = format(D(repr(y)).quantize(D(1).scaleb(-d)), 'f')
                if D(yt) <= 0: yt = '0.1'
                add(rid, sex, kind, axt, yt, random.choice(['-2', '-3', '-1.5', '-2.25']), random.choice(['2', '3', '1.5', '2.345']),
                    random.choice([0, 1, 2]), 1 if n == 0 and (i % 5 == 0) else 0)
            # between positions
            fr = random.choice([D('0.5'), D('0.49'), D('0.51'), D('0.25'), D('0.999'), D('0.001')]) / D(sc)
            add(rid, sex, kind, format((ax + fr).normalize(), 'f'), format(D(repr(M * random.uniform(.8, 1.2))).quantize(D('0.01')), 'f'))
        # the other age unit, both ends and beyond
        if kind == 'days':
            for m in ['0', '0.5', '1', '2.5', '12', '24', '23.99', '24.01', '59.99', '59.999', '60', '60.1', '-1', '2.97', '2.98', '2.973']:
                add(rid, sex, 'months', m, format(D(repr(rows[len(rows)//2][1])).quantize(D('0.1')), 'f'))
            for d in ['-1', '-0.4', '0', '0.4', '0.5', '90', '90.4', '90.5', '91', '1826', '1826.2', '1826.24', '1826.25', '1827', '1856', '1e3', '1.0E2']:
                add(rid, sex, 'days', d, format(D(repr(rows[-1][1])).quantize(D('0.1')), 'f'))
        elif kind == 'months':
            for d in ['1826', '1826.25', '1827', '2000', '3652', '3653', '3500.5', '5000', '6940', '6969', '6970', '6971', '7000']:
                add(rid, sex, 'days', d, format(D(repr(rows[len(rows)//2][1])).quantize(D('0.1')), 'f'))
            for m in ['59.9', '60', '60.0001', '120', '120.5', '121', '228', '228.9', '228.999', '229', '230']:
                add(rid, sex, 'months', m, format(D(repr(rows[len(rows)//2][1])).quantize(D('0.1')), 'f'))
        else:
            for c in ['44.9', '44.99', '45', '45.04', '64.9', '65', '65.05', '79.95', '110', '110.01', '119.99', '120', '120.1', '0', '-5', '85.55', '1e2']:
                add(rid, sex, 'by', c, format(D(repr(rows[len(rows)//2][1])).quantize(D('0.1')), 'f'))
with open(out, 'w', encoding='utf-8') as f:
    json.dump(pts, f)
print(len(pts))
