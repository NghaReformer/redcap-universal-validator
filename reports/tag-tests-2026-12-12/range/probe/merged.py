"""Two fields on two forms with the same tag: saving the form of the input must re-check both."""
from lib import *
from rec import M, flush
def dic(t1, t2):
    d = {'record_id': F('enrol'), 'sex': F('enrol', type='radio', choices='1, Male | 2, Female'), 'dob': F('enrol', validation='date_ymd'), 'hb1': F('enrol', t1, 'number'), 'hb2': F('visit', t2, 'number'), 'visit_date': F('visit', validation='date_ymd')}
    return d
T = '@UVRANGE={"soft":[13.5,17.5],"when":"[sex]=\'1\'"}'
T2 = '@UVRANGE={"soft":[13.5,17.6],"when":"[sex]=\'1\'"}'
G = tag(age={'dob': '[dob]', 'at': '[visit_date]'}); G2 = tag(age={'dob': '[dob]', 'at': '[visit_date]'}, soft=[-2, 2.1])
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'hb1': '14', 'hb2': '12'}
grow = dict(row, hb1='9.6', hb2='6.6')
C = {}
for nm, (a, b, r) in {'fixed, same tag': (T, T, row), 'fixed, another limit': (T, T2, row), 'growth, same tag': (G, G, grow), 'growth, another limit': (G, G2, grow)}.items():
    C[nm] = dict(dict=dic(a, b), data={'1': {'351': r}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'save', 'form': 'enrol'}, {'op': 'save', 'form': 'visit'}, {'op': 'scan'}])
o = run(C, 'merged')
for k, (s, v, c) in o.items():
    L = [(l[1]['field'], l[1]['reason']) for l in s['logs'] if l[0] == 'invalid-id-saved']
    M('saving the input\'s form re-checks the other form: ' + k, 'P1-P20', 'audit', "hb2 soft-low", L, ('hb2', 'soft-low') in L, 'case ' + k)
    M('saving the other form: ' + k, 'P1-P20', 'audit', "hb2 soft-low", [(l[1].get('field'), l[1].get('reason')) for l in v['logs']], any(l[1].get('field') == 'hb2' for l in v['logs']), 'case ' + k)
    M('scan: ' + k, 'P17', 'scan', "hb2 soft-low", [(x['field'], x['reason']) for x in c['scan']['violations']], any(x['field'] == 'hb2' for x in c['scan']['violations']), 'case ' + k)
flush('merged.py')
