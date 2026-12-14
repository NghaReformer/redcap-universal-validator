"""P19: the same page, save and scan whatever the state of the project."""
from lib import *
from rec import M, flush
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6'}
S = {'development': {'status': '0', 'draft_mode': '0'}, 'production': {'status': '1', 'draft_mode': '0'}, 'production with draft changes': {'status': '1', 'draft_mode': '1'}, 'production, changes waiting for approval': {'status': '1', 'draft_mode': '2'}, 'analysis': {'status': '2', 'draft_mode': '0'}, 'completed': {'status': '2', 'completed_time': '2026-12-01 10:00:00'}}
o = run({k: dict(dict=base(), projectRow=v, data={'1': {'351': dict(row)}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'page'}, {'op': 'save'}, {'op': 'scan'}]) for k, v in S.items()}, 'status')
f = lambda r: [json.dumps(r[0]['config']), json.dumps(r[1]['saves']), [(l[0], l[1].get('reason')) for l in r[1]['logs']], [v['reason'] for v in r[2]['scan']['violations']]]
for k in S:
    for i, sf in ((0, 'page'), (1, 'save'), (2, 'audit'), (3, 'scan')): M('project in ' + k, 'P19', sf, 'the same as in development', 'same' if f(o[k])[i] == f(o['development'])[i] else f(o[k])[i], f(o[k])[i] == f(o['development'])[i], 'REDCap itself closes the forms of a completed project')
flush('status.py')
