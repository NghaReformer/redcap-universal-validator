"""Ages from two dates: every date and datetime validation, leap days, clock changes, 6 time zones; page (DOM stub) and save against Python's calendar."""
from lib import *
from rec import M, flush
import datetime as dt, itertools, subprocess
FMT = {'date_ymd': '%Y-%m-%d', 'date_mdy': '%m-%d-%Y', 'date_dmy': '%d-%m-%Y', 'datetime_ymd': '%Y-%m-%d %H:%M', 'datetime_mdy': '%m-%d-%Y %H:%M', 'datetime_dmy': '%d-%m-%Y %H:%M', 'datetime_seconds_ymd': '%Y-%m-%d %H:%M:%S', 'datetime_seconds_mdy': '%m-%d-%Y %H:%M:%S', 'datetime_seconds_dmy': '%d-%m-%Y %H:%M:%S'}
PAIRS = [('2024-02-29', '2025-02-28'), ('2024-02-29', '2025-03-01'), ('2025-03-29', '2025-03-30'), ('2025-10-25', '2025-10-26'), ('2025-12-31', '2026-01-01'), ('2026-01-10', '2026-01-10'), ('2021-01-10', '2026-01-10'), ('2021-01-11', '2026-01-10'), ('2011-12-29', '2011-12-31')]
rows = {s: json.load(open(os.path.join(HERE, '../../../../data/references/who/who-wfa.json'))) for s in ('t',)}['t']
def cases():
    for (v1, v2), (a, b) in itertools.product([(x, x) for x in FMT] + [('date_dmy', 'datetime_seconds_ymd'), ('datetime_mdy', 'date_ymd')], PAIRS):
        yield f'{v1}|{v2}|{a}|{b}', v1, v2, dt.datetime.fromisoformat(a + 'T23:59:59'), dt.datetime.fromisoformat(b + 'T00:00:00')
C, want, pages = {}, {}, {}
iso = lambda v, t: t.strftime(FMT[v.rsplit('_', 1)[0] + '_ymd'])
for k, v1, v2, a, b in cases():
    d = base('visit'); d['dob']['validation'] = v1; d['visit_date']['validation'] = v2; d['weight']['ann'] = tag(**{'return': {'z': '[wz]', 'valueAtZ:0': '[wp50]'}, 'decimals': 4})
    C[k] = dict(dict=d, data={'1': {'351': {'record_id': '1', 'sex': '1', 'dob': iso(v1, a), 'visit_date': iso(v2, b), 'weight': '9.6'}}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'page'}, {'op': 'save'}])
    n = (b.date() - a.date()).days; want[k] = format(rows['male'][n][1], '.4f') if 0 <= n <= 1826 else None
    pages[k] = [a.strftime(FMT[v1]), b.strftime(FMT[v2])]
o = run(C, 'dates'); bad = []
for k in C:
    got = {f: v for s in o[k][1]['saves'] for f, v in s['1']['351'].items()}.get('wp50'); 
    if (got or None) != want[k]: bad.append((k, want[k], got))
M('age from two dates on save, 11 pairs of validations x 9 pairs of days', 'P1-P20', 'save', '0 wrong', bad[:3] or '0 wrong of %d' % len(C), not bad, 'calendar days, median at that day')
inp = os.path.join(TMP, 'dates_page.json'); json.dump([dict(k=k, html=o[k][0]['html'], dob=pages[k][0], at=pages[k][1], want=want[k]) for k in C], open(inp, 'w', encoding='utf-8'))
JS = '''const {open}=require(%r);const fs=require('fs');let bad=[],n=0;for(const c of JSON.parse(fs.readFileSync(%r,'utf8'))){const p=open({html:c.html,fields:['sex','dob','visit_date','weight','wz','wp50'].map(x=>({name:x,value:{sex:'1',dob:c.dob,visit_date:c.at,weight:'9.6'}[x]||''}))});n++;if((p.val('wp50')||null)!==c.want)bad.push([c.k,c.dob,c.at,c.want,p.val('wp50')])}console.log(JSON.stringify([n,bad]))''' % (os.path.join(TESTS, 'support', 'rights_range_page.cjs').replace('\\', '/'), inp.replace('\\', '/'))
for tz in ('UTC', 'America/Sao_Paulo', 'Pacific/Apia', 'Africa/Lagos', 'Asia/Kathmandu', 'America/New_York'):
    p = subprocess.run(['node', '-e', JS], env=dict(os.environ, TZ=tz), capture_output=True, text=True, encoding='utf-8'); r = json.loads(p.stdout.strip().splitlines()[-1]) if p.stdout.strip() else [0, [p.stderr[-300:]]]
    M('age from two dates on the page, browser in ' + tz, 'P1-P20', 'page', '0 wrong', r[1][:2] or '0 wrong of %d' % r[0], r[0] > 0 and not r[1], 'DOM stub')
flush('dates.py')
