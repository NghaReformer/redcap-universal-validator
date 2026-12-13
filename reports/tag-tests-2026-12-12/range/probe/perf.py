"""Forms of 50 to 2,000 @UVRANGE fields: server page, save, scan; browser first run, one change, first chart. Run while holding the bench slot."""
from lib import *
import re, subprocess
import statistics as st, sys, csv
OUT = os.path.join(HERE, '..', 'perf.csv')
rows = []
def put(what, size, ms, q='', b=''):
    s = sorted(ms); rows.append([what, size, round(st.median(s), 2), round(s[min(len(s) - 1, int(.95 * len(s)))], 2), q, b]); print(*rows[-1], flush=True)
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
def form(n, kind):
    d = base('visit', ann='@READONLY'); [d.pop(t) for t in ('wz', 'wlo', 'whi', 'wrng', 'wpct', 'wp50', 'weight')]
    row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10'}
    refs = ('who-wfa', 'who-lhfa', 'who-bfa', 'who-hcfa')
    for i in range(n):
        f = f'x{i}'
        if kind == 'fixed': a = '@UVRANGE=' + json.dumps({'soft': [10 + i % 5, 20], 'hard': [1, 100 + i], 'unit': 'kg'})
        elif kind == 'branch': a = ''.join(' @UVRANGE=' + json.dumps({'soft': [10 + i % 5 + s, 20], 'hard': [1, 100 + i], 'when': f"[sex]='{s}'"}) for s in (1, 2))
        elif kind == 'growth': a = tag(reference=refs[i % 4], soft=[-2 - (i % 50) / 100, 2])
        elif kind == 'return':
            a = tag(reference=refs[i % 4], **{'return': {'z': f'[z{i}]', 'range': f'[r{i}]'}}); d[f'z{i}'] = F('visit', '@READONLY'); d[f'r{i}'] = F('visit', '@READONLY')
        elif kind == 'chart': a = tag(reference=refs[i % 4], show={'chart': True, 'table': True})
        d[f] = F('visit', a, 'number'); row[f] = '9.6'
    return d, row
SIZES = {'fixed': (50, 300, 500, 2000), 'branch': (50, 500), 'growth': (50, 300, 500, 2000), 'return': (50, 300), 'chart': (1, 4, 50, 300)}
html_ = {}; PART = sys.argv[1]
for kind, sizes in SIZES.items():
    for n in sizes:
        d, row = form(n, kind)
        k = (3 if n >= 2000 else 7) if PART == 'server' else 1
        o = run({'p': dict(dict=d, data={'1': {'351': row}}, user='clerk', rights=R130, do=[{'op': 'page'}] * k + [{'op': 'save', 'noHtml': 1}] * k)}, 'perf')['p']
        pg, sv = o[:k], o[k:]
        html_[kind, n] = (d, row, pg[0]['html'])
        if PART != 'server': continue
        put(f'server: page, {kind}', n, [x['ms'] for x in pg], f"{pg[-1]['queries']} + {pg[-1]['gets']} getData", len(pg[0]['html'].encode()))
        put(f'server: save audit, {kind}', n, [x['ms'] for x in sv], f"{sv[-1]['queries']} + {sv[-1]['gets']} getData")
# scan: 10 growth rules over more and more records
for recs in (100, 1000, 5000) if PART == 'server' else ():
    d, row = form(10, 'growth')
    o = run({'s': dict(dict=d, data={str(i): {'351': dict(row, record_id=str(i))} for i in range(1, recs + 1)}, user='root', admin=True, do=[{'op': 'scan'}] * 2)}, 'perf')['s']
    put('server: scan, 10 growth rules', f'{recs} records', [x['ms'] for x in o], f"{o[-1]['queries']} + {o[-1]['gets']} getData")
def write():
    old = []
    if os.path.exists(OUT): old = [r for r in csv.reader(open(OUT, encoding='utf-8'))][1:]
    old = [r for r in old if not r[0].startswith(PART if PART == 'server' else 'page script')]
    with open(OUT, 'w', encoding='utf-8', newline='') as f: x = csv.writer(f); x.writerow(['what', 'size', 'ms_median', 'ms_p95', 'queries', 'bytes']); x.writerows(old + rows)
if PART == 'server': write(); sys.exit()
inp, outp = os.path.join(TMP, 'pp_in.json'), os.path.join(TMP, 'pp_out.json')
json.dump([dict(kind=k, n=n, html=h, fields=[dict(name=f, value='10-01-2025' if f == 'dob' else row.get(f, ''), readOnly='@READONLY' in m['ann']) for f, m in d.items() if m['form'] == 'visit']) for (k, n), (d, row, h) in html_.items()], open(inp, 'w', encoding='utf-8'))
print(subprocess.run(['node', os.path.join(HERE, 'perf_page.cjs'), inp, outp], capture_output=True, text=True, encoding='utf-8').stdout)
rows += [r + ['', ''] for r in json.load(open(outp))]; PART = 'page script'; write()
