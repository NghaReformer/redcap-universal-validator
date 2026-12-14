"""Sex and date of birth in another event or instance, for every form-rights code; nothing of them may reach a person without the right."""
from lib import *
from rec import M, flush
import sys
EV = {'351': 'enrolment_arm_1', '352': 'visit1_arm_1', '353': 'visit2_arm_1'}
EF = {'351': ['enrol', 'prem'], '352': ['visit'], '353': ['visit']}
MAP = [{'arm_num': 1, 'unique_event_name': EV[e], 'form': f} for e in EF for f in EF[e]]
X = dict(events=EV, eventsForms=EF, mappings=MAP, settings={'enable-event-instance-refs': True})
def dic(ref_event='[enrolment_arm_1]', **k):
    d = base(); d['weight']['ann'] = tag(sex=ref_event + '[sex]', age={'dob': ref_event + '[dob]', 'at': '[visit_date]'}, **dict({'return': RET, 'show': {'chart': True, 'table': True}, 'plausible': [0.5, 60]}, **k)); return d
def data(**en): return {'1': {'351': dict({'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'enrol_complete': '2'}, **en), '352': {'visit_date': '2026-01-10', 'weight': '6.6', 'visit_complete': '2'}, '353': {'visit_date': '2026-03-10', 'weight': '9.6', 'visit_complete': '2'}}}
CODES = ['0', '1', '2', '3', '128', '129', '130', '138', '146', '154', 'MISSING']
R = lambda c: str(c) in ('1', '2', '3', '129', '130', '138', '146', '154')
cases = {}
for c in CODES:
    f = {'visit': '130'};
    if c != 'MISSING': f['enrol'] = c
    for nm, en in (('filled', {}), ('girl', {'sex': '2'}), ('blank', {'sex': '', 'dob': ''}), ('no entry', None)):
        dt = data(**en) if en is not None else {'1': {k: v for k, v in data()['1'].items() if k != '351'}}
        cases[f'{c}|{nm}'] = dict(dict=dic(), data=dt, user='clerk', rights={'forms': f}, do=[{'op': 'page', 'event': 352}, {'op': 'survey', 'event': 352}], **X)
cases['save visit1'] = dict(dict=dic(), data=data(), user='clerk', rights={'forms': {'visit': '130', 'enrol': '128'}}, do=[{'op': 'save', 'event': 352}], **X)
cases['save enrol'] = dict(dict=dic(), data=data(), user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'save', 'event': 351, 'form': 'enrol'}], **X)
cases['save enrol, visit view only'] = dict(dict=dic(), data=data(), user='clerk', rights={'forms': {'visit': '129', 'enrol': '130'}}, do=[{'op': 'save', 'event': 351, 'form': 'enrol'}], **X)
cases['refs off'] = dict(dict=dic(), data=data(), user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'page', 'event': 352}, {'op': 'save', 'event': 352}], **dict(X, settings={}))
cases['shared fields, plain'] = dict(dict=base(ann=tag(**{'return': RET})), data={'1': {'351': {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6'}}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '128'}}, settings={'shared-reference-fields': 'sex, dob'}, do=[{'op': 'page'}, {'op': 'survey'}])
cases['shared fields, event'] = dict(dict=dic(), data=data(), user='clerk', rights={'forms': {'visit': '130', 'enrol': '128'}}, do=[{'op': 'page', 'event': 352}, {'op': 'survey', 'event': 352}], **dict(X, settings={'enable-event-instance-refs': True, 'shared-reference-fields': 'sex, dob'}))
# repeating instances: the visit repeats in event 352, sex and dob on a repeating prem form
REP = {'352': {'visit': ''}, '351': {'prem': ''}}
d2 = dic(); d2['sex']['form'] = d2['dob']['form'] = 'prem'
d2['weight']['ann'] = tag(sex='[enrolment_arm_1][sex][last-instance]', age={'dob': '[enrolment_arm_1][dob][last-instance]', 'at': '[visit_date]'}, **{'return': RET})
dr = {'1': {'351': {'record_id': '1'}, 'repeat_instances': {'351': {'prem': {'1': {'sex': '2', 'dob': '2024-01-10', 'prem_complete': '2'}, '3': {'sex': '1', 'dob': '2025-01-10', 'prem_complete': '2'}}}, '352': {'visit': {'1': {'visit_date': '2026-01-10', 'weight': '6.6', 'visit_complete': '2'}, '2': {'visit_date': '2026-01-10', 'weight': '9.6', 'visit_complete': '2'}}}}}}
for r in ('130', '128'):
    cases['instances ' + r] = dict(dict=d2, data=dr, user='clerk', rights={'forms': {'visit': '130', 'prem': r, 'enrol': '130'}}, do=[{'op': 'page', 'event': 352, 'instance': 2}, {'op': 'save', 'event': 352, 'instance': 2}, {'op': 'page', 'event': 352, 'instance': 3}], **dict(X, repeats=REP))
o = run(cases, 'xref')
if len(sys.argv) > 1: print(json.dumps(o[sys.argv[1]], indent=1)[:6000]); sys.exit()
base_html = {}
for k, res in o.items():
    if '|' not in k: continue
    c, nm = k.split('|'); pg, sv = res
    r = pg['config']['rules'][0]; ev = 'case ' + k
    if R(c):
        M(f'input in another event, level {c}, {nm}', 'P11 P12', 'page', 'age and sex sent', [r.get('rangeSexOp'), r.get('rangeAgeDobOp')], ('2025-01-10' in pg['html']) == (nm in ('filled', 'girl')), ev)
    else:
        leak = [x for x in ('2025-01-10',) if x in pg['html']] + [x for x in ('growth', 'growthCurves') if x in pg['config']]
        M(f'input in another event, level {c}, {nm}', 'P11 P12', 'page', 'nothing of the other event', leak or [r.get('rangeSexOp'), r.get('rangeAgeDobOp')], not leak, ev)
        base_html.setdefault('page', {}).setdefault(pg['html'], []).append(k)
    leak = [x for x in ('2025-01-10',) if x in sv['html']] + [x for x in ('growth', 'growthCurves') if x in sv['config']]
    M(f'input in another event, survey, {nm}', 'P16', 'survey', 'nothing of the other event', leak, not leak, ev)
    base_html.setdefault('survey', {}).setdefault(sv['html'], []).append(k)
for w, h in base_html.items():
    M('the page source is the same for a boy, a girl, blank inputs and no entry', 'P11 P16', w, 1, len(h), len(h) == 1, 'all cases without the right')
    if len(h) > 1:
        for t, ks in h.items(): print(w, len(ks), ks[:6])
for k in ('save visit1', 'save enrol', 'save enrol, visit view only', 'refs off', 'shared fields, plain', 'shared fields, event', 'instances 130', 'instances 128'):
    print('==', k)
    for x in o[k]:
        r = (x.get('config') or {}).get('rules', [{}]); r = r[0] if r else {}
        print('  ops', r.get('rangeSexOp'), r.get('rangeAgeDobOp'), 'err', r.get('configError'), 'defer', r.get('deferredWhy') or r.get('deferred'), '| saves', json.dumps(x['saves'])[:420], '| logs', [(l[0], l[1].get('event_id'), l[1].get('reason') or l[1].get('why'), l[1].get('z')) for l in x['logs']], x.get('threw') or '')
flush('xref.py')
