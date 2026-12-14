"""P16: survey saves by every identity the framework can report, with the rule's inputs on this page or on another form."""
from lib import *
import itertools
row = {'record_id': '1', 'sex': '2', 'dob': '2025-01-11', 'visit_date': '2026-01-10', 'weight': '6.0'}
cases = {}
for where in ('enrol', 'visit'):
    for who, extra in {'null': {'user': None}, 'throws': {'user': 'throws'}, 'survey name, no rights': {'user': '[survey respondent]', 'rights': None},
                       'survey name, rights throw': {'user': '[survey respondent]', 'rights': 'throws'}, 'survey name, static rights empty': {'user': '[survey respondent]', 'rights': []},
                       'admin signed in': {'user': 'root', 'admin': True}, 'clerk without visit': {'user': 'clerk', 'rights': {'forms': {'visit': '128', 'enrol': '128'}}},
                       'clerk view only': {'user': 'clerk', 'rights': {'forms': {'visit': '129', 'enrol': '129'}}}}.items():
        cases[f'{where}|{who}'] = dict(dict=base(where), data={'1': {'351': dict(row)}}, do=[{'op': 'survey'}, {'op': 'save', 'hash': 'HASH', 'noHtml': 1}], **extra)
o = run(cases, 'surveys')
for k, (p, s) in o.items():
    r = p['config']['rules'][0]
    print(k, '| dob in page', '2025-01-11' in p['html'], '| ops', r.get('rangeSexOp'), r.get('rangeAgeDobOp'), '| saves', [x['1']['351'] for x in s['saves']], '| logs', [(l[0], l[1].get('reason') or l[1].get('detail') or l[1]) for l in s['logs']], s.get('threw'))
from rec import M, flush
FULL = {'null', 'throws', 'admin signed in'}
for k, (p, s) in o.items():
    where, who = k.split('|'); wrote = [x['1']['351'] for x in s['saves']]
    M(f'sex and date of birth on "{where}", reported user: {who}', 'P16', 'survey', 'no saved date of birth in the page' if where == 'enrol' else 'inputs are questions of this page, no literal', 'in page' if '2025-01-11' in p['html'] else 'not in page', '2025-01-11' not in p['html'], k)
    M(f'sex and date of birth on "{where}", reported user: {who}', 'P16', 'save', 'returned values written on a survey save (examples.md:3909)', wrote or 'nothing written', bool(wrote), k + ' RANGE-1')
    M(f'sex and date of birth on "{where}", reported user: {who}', 'P16', 'audit', 'the low weight is logged', [l[1].get('reason') for l in s['logs'] if l[0] == 'invalid-id-saved'], any(l[0] == 'invalid-id-saved' for l in s['logs']), k)
flush('surveys.py')
