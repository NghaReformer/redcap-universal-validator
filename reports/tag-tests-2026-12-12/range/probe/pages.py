"""A survey on several pages: the inputs of the growth rule are on an earlier page, so this page does not hold them. And a limit named as a field."""
from lib import *
from rec import M, flush
import subprocess
d = base('visit'); d['sbp'] = F('visit', '@UVRANGE={"soft":["[lo]","[hi]"]}', 'integer'); d['lo'] = F('visit'); d['hi'] = F('visit')
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '', 'wz': '-1.00', 'wlo': '7.8', 'whi': '11.9'}
EX = dict(surveysMeta={'9': {'question_by_section': 1, 'form_name': 'visit'}}, formsMeta={'visit': {'survey_id': '9'}}, user=None)
def two(first):   # the fields of page 1; the rest is page 2
    x = {k: d[k] for k in ['record_id'] + first}; rest = [k for k in d if k not in x]; x.update({k: d[k] for k in rest}); x[rest[0]] = dict(x[rest[0]], section='Page 2'); return x
P = {'all': [], 'sex on page 1': ['sex'], 'sex and both dates on page 1': ['sex', 'dob', 'visit_date'], 'weight on page 1, returned fields on page 2': ['sex', 'dob', 'visit_date', 'weight']}
C = {}
for k, first in P.items():
    dd = two(first) if first else d
    C[k] = dict(dict=dd, data={'1': {'351': row}}, do=[{'op': 'survey'}], **(dict(EX, get={'__page__': '1' if k.startswith('weight') else '2'}) if first else dict(EX, user=None)))
    C[k + ' save'] = dict(dict=dd, data={'1': {'351': dict(row, weight='6.6')}}, do=[{'op': 'save', 'hash': 'HASH'}], **EX)
C['page unknown'] = dict(dict=two(['sex']), data={'1': {'351': row}}, do=[{'op': 'survey'}], **EX)
o = run(C, 'pages')
V = {'sex': '1', 'dob': '10-01-2025', 'visit_date': '2026-01-10', 'weight': '', 'wz': '-1.00', 'wlo': '7.8', 'whi': '11.9'}
def on(k):
    g = C[k]['get']['__page__'] if 'get' in C[k] else None; first = P.get(k, ['sex'])
    return [f for f in V if (g is None and k == 'all') or (f in first) == (g == '1')]
inp = {k: dict(html=o[k][0]['html'], fields=[dict(name=f, value=V[f]) for f in on(k)]) for k in list(P) + ['page unknown']}
JS = """const {open}=require(%r);const C=%s;const out={};
for(const [k,c] of Object.entries(C)){const p=open({html:c.html,fields:c.fields});const g=n=>{const e=p.el(n);return e?e.value:null};
p.set('weight','6.6');window.dataEntrySubmit('submit-btn-saverecord');out[k]=[g('wz'),g('wlo'),p.note('weight').slice(0,200),window.alerts.length,window.confirms.length,window.saved.length];}
console.log(JSON.stringify(out))""" % (os.path.join(TESTS, 'support', 'rights_range_page.cjs').replace('\\', '/'), json.dumps(inp))
f = os.path.join(TMP, 'pages.cjs'); open(f, 'w', encoding='utf-8').write(JS); p = subprocess.run(['node', f], capture_output=True, text=True, encoding='utf-8'); print(p.stderr[-500:]); r = json.loads(p.stdout.strip().splitlines()[-1])
for k, v in r.items(): print(k, '|', v, '| ops', [(x.get('rangeSexOp'), x.get('rangeAgeDobOp'), x.get('configError')) for x in o[k][0]['config']['rules'] if x.get('fields') == ['weight']], '| dob in page', '2025-01-10' in o[k][0]['html'])
M('inputs on the same survey page', 'P16', 'survey', 'z -3.40 and the question', r['all'], r['all'][0] == '-3.40' and r['all'][4] == 1, 'all')
for k in ('sex on page 1', 'sex and both dates on page 1', 'page unknown'):
    M('survey, ' + k, 'P16', 'survey', 'returned fields left as they are, save not held, no date of birth in the source', r[k] + ['dob in page' if '2025-01-10' in o[k][0]['html'] else 'no dob'], r[k][:2] == ['-1.00', '7.8'] and r[k][5] == 1 and '2025-01-10' not in o[k][0]['html'], k)
for k in P: w = {a: b for s in o[k + ' save'][0]['saves'] for a, b in s['1']['351'].items()}; M('survey, ' + k, 'P16', 'save', 'z -3.40 and the finding', [w, [l[1].get('reason') for l in o[k + ' save'][0]['logs'] if l[0] == 'invalid-id-saved']], w.get('wz') == '-3.40' and any(l[0] == 'invalid-id-saved' for l in o[k + ' save'][0]['logs']), k)
cfg = o['all'][0]['config']; bad = [x for x in cfg['rules'] if 'sbp' in x.get('fields', [])]; M('a limit named as a field is refused with a message', 'P1-P20', 'page', 'refused, not read as a limit', bad, bool(bad) and 'configError' in bad[0], 'limit from a field')
flush('pages.py')
