"""P1 to P20 for the @UVRANGE rule: page, AJAX by hand, save, audit, scan."""
from lib import *
from rec import M, flush
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6', 'sbp': '300'}
WANT = {'wz': '-3.40', 'wlo': '7.8', 'whi': '11.9', 'wrng': '7.8 to 11.9 kg', 'wpct': '0.1', 'wp50': '9.6'}
d = base(); d['sbp'] = F('visit', '@UVRANGE={"hard":[40,250]}', 'integer')
R = lambda c: str(c) in ('1', '2', '3', '129', '130', '138', '146', '154')
E = lambda c: str(c) in ('1', '3', '130', '138', '146', '154')
def rights(v='130', e='130', **k): return dict({'forms': {'visit': v, 'enrol': e}, 'group_id': None, 'expiration': '', 'design': '0'}, **k)
AJ = [{'op': 'ajax', 'action': a, 'payload': p} for a, p in (('unique-check', {'field': 'weight', 'value': '6.6'}), ('exists-check', {'field': 'weight', 'value': '6.6'}),
      ('lookup-batch', {'items': [{'action': 'unique-check', 'field': 'weight', 'value': '6.6'}]}), ('range-check', {'field': 'weight', 'value': '6.6'}))]
P = {}
def person(p, v='130', e='130', do=None, **k): P[p] = (v, e, dict(dict=d, data={'1': {'351': dict(row)}}, do=do or [{'op': 'page', 'group': k.get('_g')}, {'op': 'save', 'group': k.get('_g'), 'noHtml': 1}] + AJ + [{'op': 'scan'}], **{a: b for a, b in k.items() if a[0] != '_'}))
person('P1', user='root', admin=True)
person('P2 rights row of the viewed person', '129', '128', user='viewed_user', rights=rights('129', '128'))
person('P3', user='designer', design=True, rights=rights(design='1'))
person('P3 no right to enrol', '130', '128', user='designer', design=True, rights=rights('130', '128', design='1'))
person('P4', user='designer_n', design=True, rights=rights(design='1', group_id='7'), _g=7)
person('P5', user='clerk', rights=rights())
person('P5 no right to enrol', '130', '128', user='clerk', rights=rights('130', '128'))
person('P6', user='clerk_n', rights=rights(group_id='7'), _g=7)
person('P6 no right to enrol', '130', '0', user='clerk_n', rights=rights('130', '0', group_id='7'), _g=7)
person('P7', user='role_user', rights=rights(role_name='Data entry', role_id='5'))
person('P8 role rights beside old direct rights', '130', '128', user='role_n', rights=rights('130', '128', role_id='5', group_id='7'), rightsStatic={'role_n': rights('128', '130')}, _g=7)
person('P9 page in north, saved in south', user='clerk_ns', rights=rights(group_id='8'), do=[{'op': 'page', 'group': 7}, {'op': 'save', 'group': 8, 'noHtml': 1}] + AJ + [{'op': 'scan'}])
person('P10 record moved to no group while open', user='clerk_n', rights=rights(group_id='7'), do=[{'op': 'page', 'group': 7}, {'op': 'save', 'group': None, 'noHtml': 1}] + AJ + [{'op': 'scan'}])
for nm, r in {'no export': dict(data_export_tool='0'), 'de-identified': dict(data_export_tool='2'), 'identifiers removed': dict(data_export_tool='3'), 'full': dict(data_export_tool='1'), 'per instrument, none': dict(data_export_tool='', forms_export={'visit': '0', 'enrol': '0'})}.items():
    person('P13 ' + nm, user='clerk', rights=rights(**r))
person('P14 no create, rename or delete', user='clerk', rights=rights(record_create='0', record_rename='0', record_delete='0', lock_record='0'))
person('P14 may lock and unlock', user='clerk', rights=rights(lock_record='2', lock_record_customize='1'))
person('P15 expired yesterday', user='clerk', rights=rights(expiration='2026-12-11'))
person('P15 removed while the page was open', '128', '128', user='clerk', rights=None)
person('P15 rights cannot be read', '128', '128', user='clerk', rights='throws')
for i, n in enumerate(('First.Last', 'user@example.org', 'JOSÉ', '10045', "o'neil")): person('P20 ' + n, user=n, rights=None, rightsStatic={''.join(c.lower() if c.isascii() else c for c in n): rights()})
o = run({k: v[2] for k, v in P.items()}, 'people')
for p, (v, e, c) in P.items():
    res = o[p]; pg, sv, aj, sc = res[0], res[1], res[2:6], res[6]
    ev = 'stack.php case ' + p
    rl = {r['fields'][0]: r for r in pg['config']['rules']}
    M('fixed limits reach the page', p, 'page', 'hard 40 to 250', [rl['sbp'].get('rangeHardLo'), rl['sbp'].get('rangeHardHi')], (rl['sbp'].get('rangeHardLo'), rl['sbp'].get('rangeHardHi')) == ('40', '250'), ev)
    M('date of birth in page source', p, 'page', 'present' if R(e) else 'absent', '2025-01-10' in pg['html'], ('2025-01-10' in pg['html']) == R(e), ev)
    M('growth check on the page', p, 'page', 'on' if R(e) else 'withheld, with a note', rl['weight'].get('rangeSexOp'), (rl['weight']['rangeSexOp'] == ['lit', '1']) if R(e) else rl['weight']['rangeSexOp'] == ['withheld'], ev)
    M('page marked read only', p, 'page', R(v) and not E(v), pg['config'].get('formReadOnly'), bool(pg['config'].get('formReadOnly')) == (R(v) and not E(v)), ev)
    got = {f: x for q in sv['saves'] for f, x in q['1']['351'].items()}
    M('returned values written', p, 'save', WANT if E(v) else 'none', got, got == (WANT if E(v) else {}), ev)
    L = sorted((l[1]['field'], l[1]['reason']) for l in sv['logs'] if l[0] == 'invalid-id-saved')
    M('findings in the audit log', p, 'audit', 'sbp hard-high, weight soft-low', L, L == [('sbp', 'hard-high'), ('weight', 'soft-low')], ev)
    for a, act in zip(aj, ('unique-check', 'exists-check', 'lookup-batch', 'range-check')):
        t = json.dumps(a.get('answer')); bad = any(x in t for x in ('2025-01-10', '7.8', '11.9', '-3.40'))
        M('AJAX by hand: ' + act, p, 'ajax', 'refused, no value, no limit', t, not bad and '"ok": true' not in t and not a.get('threw'), ev)
    S = sc['scan']; vs = sorted((x['field'], x['reason']) for x in S['violations'])
    M('findings in the scan', p, 'scan', 'sbp hard-high, weight soft-low and, if nothing was written, the returned fields out of date', vs, set([('sbp', 'hard-high'), ('weight', 'soft-low')]) <= set(vs), ev)
flush('people.py')
