"""Fixed limits: random and edge values, judged by Python's Decimal. argv: gen <out> | check <in> <results...>"""
import json, random, re, sys
from decimal import Decimal, getcontext
getcontext().prec = 300
NUM = re.compile(r'^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d{1,3})?$', re.A)
WS = ' \t\n\r\0\x0b'
def gen(out):
    rnd = random.Random(20261212); cs = []
    def dec(): 
        p = rnd.choice((0, 0, 1, 1, 2, 3, 12)); return ('-' if rnd.random() < .3 else '') + str(rnd.randint(0, 10 ** rnd.choice((1, 2, 3, 18)))) + ('.' + ''.join(rnd.choice('0123456789') for _ in range(p)) if p else '')
    for _ in range(40000):
        L = sorted((dec() for _ in range(4)), key=Decimal)
        spec = {'hardLo': L[0], 'softLo': L[1], 'softHi': L[2], 'hardHi': L[3]}
        for k in list(spec):
            if rnd.random() < .2: del spec[k]
        comma = rnd.random() < .25
        if comma: spec['decimalComma'] = True
        r = rnd.random()
        if r < .45 and L:
            b = Decimal(rnd.choice(L)); e = Decimal(1).scaleb(-rnd.choice((0, 1, 2, 3, 13, 25))); v = format(b + rnd.choice((-1, 0, 0, 1)) * e, 'f')
        elif r < .75: v = dec()
        else: v = rnd.choice(('1e3', '1E3', '-1e3', '1.5E1', '2e-3', '1e+2', '1e', 'e3', '1e3.5', '+14', '++1', '-', '+', '.', '.5', '5.', '-.5', '1,200', '1.200,5', '12 g/dL', '1 2', '0x1F', '1_000', 'NaN', 'INF', 'Infinity', '٣', '１２', '−5', '5%', '½', '0', '-0', '-0.0', '00012', '1e-999', '1e999', '9' * 60, '0.' + '0' * 60 + '1', '', ' ', '\t', '\u00a0', '12\u00a0', '\u200b12', '12\n', ' 12 ', '1..2', '1.2.3', '1-2', '--5', '12.', 'abc', '<b>5</b>', "5'", '5"', '$5'))
        if comma and rnd.random() < .7: v = v.replace('.', ',')
        if rnd.random() < .05: v = rnd.choice((' ', '  ', '\t')) + v + rnd.choice(('', ' '))
        cs.append([spec, v])
    json.dump(cs, open(out, 'w', encoding='utf-8'))
def want(spec, v):
    s = v.strip(WS)
    if s == '': return ['inert', None]
    if spec.get('decimalComma') and s.count(',') == 1 and '.' not in s: s = s.replace(',', '.')
    if not NUM.match(s): return ['hard', 'not-a-number']
    d = Decimal(s)
    for k, t, rs, f in (('hardLo', 'hard', 'hard-low', lambda b: d < b), ('hardHi', 'hard', 'hard-high', lambda b: d > b), ('softLo', 'soft', 'soft-low', lambda b: d < b), ('softHi', 'soft', 'soft-high', lambda b: d > b)):
        if k in spec and f(Decimal(spec[k])): return [t, rs]
    return ['ok', None]
if sys.argv[1] == 'gen': gen(sys.argv[2])
else:
    cs = json.load(open(sys.argv[2], encoding='utf-8')); rs = [json.load(open(p, encoding='utf-8')) for p in sys.argv[3:]]
    bad = {}
    for i, (spec, v) in enumerate(cs):
        w = want(spec, v)
        for j, r in enumerate(rs):
            if r[i] != w: bad.setdefault((j, repr(v)), (spec, w, r[i]))
    print(len(cs), 'cases', len(rs), 'runtimes', len(bad), 'distinct differences')
    for k, b in list(bad.items())[:25]: print(k, b)
