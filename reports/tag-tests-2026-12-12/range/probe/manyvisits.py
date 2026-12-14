"""Correcting the date of birth of a child with many visits: how many writes does one save of the enrolment form make?"""
from lib import *
from rec import M, flush
EV = {'351': 'enrolment_arm_1', '352': 'visit_arm_1'}
d = base(); d['weight']['ann'] = tag(sex='[enrolment_arm_1][sex]', age={'dob': '[enrolment_arm_1][dob]', 'at': '[visit_date]'}, **{'return': RET})
C = {}
for n in (1, 10, 50, 200, 600):
    C[str(n)] = dict(dict=d, events=EV, eventsForms={'351': ['enrol'], '352': ['visit']}, mappings=[{'arm_num': 1, 'unique_event_name': 'enrolment_arm_1', 'form': 'enrol'}, {'arm_num': 1, 'unique_event_name': 'visit_arm_1', 'form': 'visit'}], repeats={'352': {'visit': ''}}, settings={'enable-event-instance-refs': True},
        data={'1': {'351': {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'enrol_complete': '2'}, 'repeat_instances': {'352': {'visit': {str(i): {'visit_date': f'2026-{1 + i % 12:02d}-{1 + i % 28:02d}', 'weight': '9.6', 'visit_complete': '2'} for i in range(1, n + 1)}}}}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'save', 'form': 'enrol', 'event': 351}])
o = run(C, 'many')
for n, r in o.items():
    x = r[0]; k = len(x['saves']); other = [l for l in x['logs'] if l[0] != 'invalid-id-saved']
    print(n, 'visits', k, 'REDCap::saveData calls', x['gets'], 'getData', x['ms'], 'ms', [json.dumps(l)[:260] for l in other[:2]])
    M(f'date of birth corrected, {n} visits', 'P1-P20', 'save', 'one save per visit (documented), at most 500, the rest reported', f'{k} saveData calls, {len(other)} notices', k == min(int(n), 500) and (int(n) <= 500 or bool(other)), 'case ' + n)
flush('manyvisits.py')
