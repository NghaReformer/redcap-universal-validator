"""P14, P17, P18, P19, P10: locks, completed response, import, double data entry, rules that another form's save changes."""
from lib import *
from rec import M, flush
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6'}
WANT = {'wz': '-3.40', 'wlo': '7.8', 'whi': '11.9', 'wrng': '7.8 to 11.9 kg', 'wpct': '0.1', 'wp50': '9.6'}
r130 = {'forms': {'visit': '130', 'enrol': '130'}}
C = {}
def case(k, do, data=None, **x): C[k] = dict(dict=x.pop('dict', base()), data=data or {'1': {'351': dict(row)}}, user=x.pop('user', 'clerk'), rights=x.pop('rights', r130), do=do, **x)
case('form locked', [{'op': 'page'}], locked=['1|351|visit|1'])
case('other form locked', [{'op': 'page'}], locked=['1|351|enrol|1'])
case('record locked', [{'op': 'page'}], lockedRecords=['1@1'])
case('form locked, saving enrol', [{'op': 'save', 'form': 'enrol'}], locked=['1|351|visit|1'], saveErrors=['The form is locked'])
case('completed response', [{'op': 'page'}], completed=['visit|351|1|1'], surveysMeta={'1': {'form_name': 'visit'}})
case('completed response, editing', [{'op': 'page'}], completed=['visit|351|1|1'], surveysMeta={'1': {'form_name': 'visit'}}, get={'editresp': '1'}, rights={'forms': {'visit': '138', 'enrol': '130'}})
case('completed response, editresp without the right', [{'op': 'page'}], completed=['visit|351|1|1'], surveysMeta={'1': {'form_name': 'visit'}}, get={'editresp': '1'})
case('saving enrol', [{'op': 'save', 'form': 'enrol'}])
case('saving enrol, visit view only', [{'op': 'save', 'form': 'enrol'}], rights={'forms': {'visit': '129', 'enrol': '130'}})
case('saving enrol, visit no access', [{'op': 'save', 'form': 'enrol'}], rights={'forms': {'visit': '128', 'enrol': '130'}})
case('import, no person', [{'op': 'save', 'form': None}], user=None, rights=None)
case('mobile app sync', [{'op': 'save'}], user='app_user')
case('scan after an import', [{'op': 'scan'}])
case('setting: no write on save', [{'op': 'save'}], settings={'range-return-no-save': True})
for t in ('1--1', '1--2', '1'):
    case('double entry ' + t, [{'op': 'page', 'record': t}, {'op': 'save', 'record': t}], data={t: {'351': dict(row, record_id=t)}})
# cleared inputs and bad values
filled = dict(row, **WANT)
for k, ch in {'weight cleared': {'weight': ''}, 'sex cleared': {'sex': ''}, 'dob cleared': {'dob': ''}, 'dob missing code': {'dob': '-99'}, 'weight missing code': {'weight': '-99'}, 'sex missing code': {'sex': '-99'}, 'dob unreadable': {'dob': '10/01/2025x'}, 'dob after visit': {'dob': '2026-02-01'}, 'too old': {'dob': '2015-01-01'},
              'weight text': {'weight': 'abc'}, 'weight 0': {'weight': '0'}, 'weight -5': {'weight': '-5'}, 'weight 1e3': {'weight': '1e3'}, 'weight 6,6': {'weight': '6,6'}, 'weight spaces': {'weight': '  6.6 '}, 'weight arabic digits': {'weight': '٦.٦'}, 'weight +6.6': {'weight': '+6.6'}, 'weight .5': {'weight': '.5'}, 'weight 6.': {'weight': '6.'}, 'weight 0006.6': {'weight': '0006.6'}, 'weight long': {'weight': '6.' + '6' * 400}, 'weight huge': {'weight': '9' * 400}, 'weight hex': {'weight': '0x10'}, 'weight inf': {'weight': 'INF'}, 'weight 6.6kg': {'weight': '6.6kg'}}.items():
    case('value: ' + k, [{'op': 'save'}, {'op': 'scan'}], data={'1': {'351': dict(filled, **ch)}}, codes='-99, Unknown')
o = run(C, 'locks')
def wrote(x): return {f: v for s in x['saves'] for e in s.values() for rr in e.values() for f, v in rr.items()}
def logs(x): return [(l[0], l[1].get('reason') or l[1].get('why') or l[1].get('detail') or l[1].get('errors') or l[1].get('error')) for l in x['logs']]
for k, p, want in (('form locked', 'P14', True), ('other form locked', 'P14', False), ('record locked', 'P14', True), ('completed response', 'P14', True), ('completed response, editing', 'P11', False), ('completed response, editresp without the right', 'P11', True)):
    g = bool(o[k][0]['config'].get('formReadOnly')); M('page marked read only: ' + k, p, 'page', want, g, g == want, 'case ' + k)
x = o['form locked, saving enrol'][0]; M('write into a locked form', 'P14', 'audit', 'refusal logged', logs(x), any(l[0] == 'uvalidate-audit-error' for l in x['logs']), json.dumps([l for l in x['logs'] if l[0] != 'invalid-id-saved'])[:300])
for k, p, w in (('saving enrol', 'P5', WANT), ('saving enrol, visit view only', 'P11', {}), ('saving enrol, visit no access', 'P11', {}), ('mobile app sync', 'P17', WANT), ('setting: no write on save', 'P5', {})):
    x = o[k][0]; g = wrote(x); M('returned values: ' + k, p, 'save', w, g, g == w and (w != {} or k.startswith('setting') or any('may not edit' in str(l[1]) for l in logs(x))), 'case ' + k)
    M('finding logged: ' + k, p, 'audit', 'weight soft-low', logs(x)[:1], ('invalid-id-saved', 'soft-low') in logs(x), 'case ' + k)
for t in ('1--1', '1--2', '1'):
    a, b = o['double entry ' + t]
    M('limits and age on the page of record ' + t, 'P18', 'page', 'growth check on', a['config']['rules'][0].get('rangeSexOp'), a['config']['rules'][0].get('rangeSexOp') == ['lit', '1'], 'case double entry ' + t)
    M('returned values of record ' + t, 'P18', 'save', WANT, wrote(b), wrote(b) == WANT, 'case double entry ' + t)
EXP = {'weight cleared': None, 'sex cleared': 'the sex is blank', 'dob cleared': 'blank', 'dob missing code': 'blank', 'weight missing code': None, 'sex missing code': 'the sex is blank', 'dob unreadable': 'not a date', 'dob after visit': 'before the birth', 'too old': 'outside the reference',
  'weight text': 'not-a-number', 'weight 0': 'not-positive', 'weight -5': 'not-positive', 'weight 1e3': 'hard-high', 'weight 6,6': 'not-a-number', 'weight spaces': 'soft-low', 'weight arabic digits': 'not-a-number', 'weight +6.6': 'soft-low', 'weight .5': 'hard-low', 'weight 6.': 'soft-low', 'weight 0006.6': 'soft-low', 'weight long': 'soft-low', 'weight huge': 'hard-high', 'weight hex': 'not-a-number', 'weight inf': 'not-a-number', 'weight 6.6kg': 'not-a-number'}
for k, w in EXP.items():
    s, c = o['value: ' + k]; L = logs(s); v = [x['reason'] for x in c['scan']['violations']]
    M('value: ' + k, 'P1-P20', 'audit', w or 'nothing', L, (not L) if w is None else (len(L) == 1 and w in str(L[0][1])), 'case value: ' + k)
    M('value: ' + k, 'P17', 'scan', (w if w in ('not-a-number', 'not-positive', 'hard-high', 'hard-low', 'soft-low') else 'nothing'), v, v == ([w] if w in ('not-a-number', 'not-positive', 'hard-high', 'hard-low', 'soft-low') else []), 'case value: ' + k)
flush('locks.py')
print(json.dumps([l for l in o['form locked, saving enrol'][0]['logs']])[:900])
