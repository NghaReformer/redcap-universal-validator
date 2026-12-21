# rights_delta_oracle.py: an independent model of the arithmetic of @UVDELTA, and its random cases.
"""Independent model of @UVDELTA, written from docs/action_tag_validation_examples.md alone.
Writes cases with the answer the document promises. Exact fractions, no floats."""
import json, random, re, sys
from fractions import Fraction
random.seed(20261212)
NUM = re.compile(r'^[+-]?(\d+(\.\d*)?|\.\d+)$', re.A)
EXP = re.compile(r'^([+-]?)(\d+(?:\.\d*)?|\.\d+)[eE]([+-]?\d+)$', re.A)
def read(s, comma):
    """Fraction, '' blank, None not a number"""
    v = s.strip(' \t\r\n')
    if v == '': return ''
    if comma and v.count(',') == 1 and '.' not in v: v = v.replace(',', '.')
    if NUM.match(v): return frac(v)
    m = EXP.match(v)
    if m: return frac(m.group(1) + m.group(2)) * Fraction(10) ** int(m.group(3))
    return None
def frac(v):
    neg = v.startswith('-'); v = v.lstrip('+-')
    a, _, b = v.partition('.')
    f = Fraction(int(a or '0')) + (Fraction(int(b), 10 ** len(b)) if b else 0)
    return -f if neg else f
def expect(c):
    v, e = read(c['value'], c['comma']), read(c['earlier'], c['ecomma'])
    if v == '': return 'inert'
    if v is None and c['strict']: return 'invalid'
    if e == '': return 'inert'
    if v is None: return 'unknown'
    if e is None: return 'unknown'
    ch = v - e
    mx = frac(c['max']) if c['max'] is not None else None
    pc = frac(c['maxPct']) if c['maxPct'] is not None else None
    if e == 0:
        if mx is None: return 'inert'      # no percent, no other limit: nothing is judged
        pc = None
    if ch == 0: return 'ok'
    way = 'up' if ch > 0 else 'down'
    if c['dir'] != 'both' and c['dir'] != way: return 'ok'
    if mx is not None and abs(ch) > mx: return way
    if pc is not None and abs(ch) * 100 > pc * abs(e): return way
    return 'ok'
def dec(n, places, scale):   # integer n scaled by 10^-places, as text
    s = str(abs(n)).rjust(places + 1, '0')
    t = s if places == 0 else s[:-places] + '.' + s[-places:]
    return ('-' if n < 0 else '') + t
def dress(t, comma):
    r = random.random()
    if r < .05 and not t.startswith('-'): t = '+' + t
    if r > .93: t = t.replace('-', '-00') if t.startswith('-') else '00' + t
    if '.' in t and random.random() < .1: t = t + '0' * random.randint(1, 4)
    if t.startswith('0.') and random.random() < .2: t = t[1:]
    if '.' not in t and random.random() < .03: t += '.'
    if random.random() < .04: t = random.choice([' ', '\t', '\n', '  ']) + t + random.choice([' ', '\r\n', ''])
    if random.random() < .03 and NUM.match(t.strip()):
        k = random.randint(-8, 8); t = t.strip() + 'e' + str(k)
    if comma and random.random() < .7: t = t.replace('.', ',')
    return t
JUNK = ['', ' ', 'abc', '700kg', '1 000', '1,000.5', '1.000,5', '--5', '5-', '.', '-', '+', 'e5', '1e', 'NaN', 'Infinity', '0x10', '１２', '٣٤', '7 0', '70 ', '1_000', '5%', '½']
cases = []
N = int(sys.argv[2])
for i in range(N):
    comma, ecomma = random.random() < .25, random.random() < .25
    pe, pv = random.choice([0, 0, 1, 1, 2, 3, 6, 12]), random.choice([0, 1, 1, 2, 3, 6, 12])
    mag = random.choice([1, 10, 100, 1000, 10 ** 6, 10 ** 15, 10 ** 25])
    e_i = random.choice([0, random.randint(-mag, mag), random.randint(0, mag), random.randint(0, mag), 1, -1]) * 1
    E = Fraction(e_i, 10 ** pe)
    mx = None; pc = None
    if random.random() < .6: p = random.choice([0, 0, 1, 2, 4]); mx = dec(random.choice([0, random.randint(0, 50), random.randint(0, mag)]), p, 0)
    if mx is None or random.random() < .5: p = random.choice([0, 0, 1, 2, 4]); pc = dec(random.choice([1, random.randint(1, 100), random.randint(1, 5000)]), p, 0)
    kind = random.random()
    if kind < .45:        # at the limit, or one last place past it or inside it
        lims = [frac(mx)] if mx is not None else []
        if pc is not None: lims.append(frac(pc) * abs(E) / 100)
        ch = random.choice(lims); sgn = random.choice([1, -1])
        places = 18
        nudge = random.choice([0, 0, 1, -1]) * Fraction(1, 10 ** random.choice([1, 2, 6, places]))
        V = E + sgn * (ch + nudge)
        n = V * 10 ** (places + 12)
        n = n.numerator // n.denominator
        t = dec(n, places + 12, 0).rstrip('0').rstrip('.') or '0'
        if t in ('-', '-0', ''): t = '0'
    else:
        v_i = random.choice([random.randint(-mag, mag), e_i + random.randint(-20, 20), 0, random.randint(0, mag)])
        t = dec(v_i, pv, 0)
    c = {'value': dress(t, comma), 'earlier': dress(dec(e_i, pe, 0), ecomma), 'max': mx, 'maxPct': pc,
         'dir': random.choice(['both', 'both', 'up', 'down']), 'comma': comma, 'ecomma': ecomma, 'strict': random.random() < .3}
    if random.random() < .04: c['value'] = random.choice(JUNK)
    if random.random() < .04: c['earlier'] = random.choice(JUNK)
    c['want'] = expect(c)
    cases.append(c)
json.dump(cases, open(sys.argv[1], 'w', encoding='utf-8'), ensure_ascii=True)
from collections import Counter
print(len(cases), Counter(c['want'] for c in cases))
