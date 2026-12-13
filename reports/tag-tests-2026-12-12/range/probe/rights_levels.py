"""Every form-rights code on (visit: tag) x (enrol: sex, dob) x (gate: "when"), page and save. Expected from the documents."""
from lib import *
import itertools, sys, collections
from rec import M, flush
CODES = ['0', '1', '2', '3', '128', '129', '130', '138', '146', '154', 128, 129, 130, 154, 1, '136', '255', 'MISSING']
R = lambda c: str(c) in ('1', '2', '3', '129', '130', '138', '146', '154')
E = lambda c: str(c) in ('1', '3', '130', '138', '146', '154')
row = {'record_id': '1', 'sex': '2', 'dob': '2025-01-11', 'visit_date': '2026-01-10', 'weight': '6.0', 'oedema': '0', 'hb': '13'}
d = base()
d['oedema'] = F('gate', type='radio', choices='1, Yes | 0, No')
d['weight']['ann'] = tag(**{"return": RET, "when": "[oedema]<>'1'", "show": {"chart": True, "table": True}})
d['hb'] = F('visit', '@UVRANGE={"soft":[12,15.5],"hard":[3,25],"unit":"g/dL","when":"[sex]=\'2\'"} @UVRANGE={"soft":[13.5,17.5],"hard":[3,25],"unit":"g/dL","when":"[sex]=\'1\'"}', 'number')
d['sbp'] = F('visit', '@UVRANGE={"hard":[40,250]}', 'integer')
d['len'] = F('visit', tag(reference='who-lhfa', show={"chart": True}), 'number')
cases = {}
for v, e, g in itertools.product(CODES, CODES, CODES):
    if CODES.index(g) > 11 and CODES.index(e) > 11: continue
    forms = {k: c for k, c in (('visit', v), ('enrol', e), ('gate', g)) if c != 'MISSING'}
    cases[json.dumps([v, e, g])] = dict(dict=d, data={'1': {'351': dict(row, sbp='300', len='60')}}, user='clerk', rights={'forms': forms, 'group_id': None, 'expiration': ''},
        do=[{'op': 'page'}, {'op': 'save', 'noHtml': 1}])
for nm, r in (('forms empty', {'forms': []}), ('no forms key', {'design': '0'}), ('rights null', None), ('rights throw', 'throws'), ('row keyed by pid', {'149': {'forms': {'visit': '130', 'enrol': '130', 'gate': '130'}}})):
    cases[nm] = dict(dict=d, data={'1': {'351': dict(row, sbp='300', len='60')}}, user='clerk', rights=r, do=[{'op': 'page'}, {'op': 'save', 'noHtml': 1}])
cases['admin'] = dict(dict=d, data={'1': {'351': dict(row, sbp='300', len='60')}}, user='root', admin=True, do=[{'op': 'page'}, {'op': 'save', 'noHtml': 1}])
print(len(cases)); o = run(cases, 'levels')
bad = collections.Counter(); ex = {}
def fail(w, k, got): bad[w] += 1; ex.setdefault(w, (k, got))
n = 0
for k, (p, s) in o.items():
    if k.startswith('['): v, e, g = json.loads(k)
    elif k in ('admin', 'row keyed by pid'): v = e = g = '130'
    else: v = e = g = 'MISSING'
    rules = {r['fields'][0]: r for r in p['config']['rules']}
    def ck(w, ok, got=None):
        global n; n += 1
        if not ok: fail(w, k, got)
    html = p['html']
    ck('dob shown only when enrol may be read', ('2025-01-11' in html) == R(e), None)
    ck('the rule on this form alone is live', rules['sbp'].get('rangeHardLo') == '40' and not rules['sbp'].get('deferred'), rules['sbp'])
    ck('formReadOnly', bool(p['config'].get('formReadOnly')) == (R(v) and not E(v)), p['config'].get('formReadOnly'))
    ops = [rules['weight'].get('rangeSexOp'), rules['weight'].get('rangeAgeDobOp'), rules['weight'].get('rangeAgeAtOp')]
    ck('sex and dob withheld without rights', R(e) or (ops[0] == ['withheld'] and ops[1] == ['withheld']), ops)
    ck('no curves or rows without rights to enrol', R(e) or not any(x in p['config'] for x in ('growth', 'growthCurves')), list(p['config']))
    ck('curves when all is readable', not (R(e) and R(g)) or 'growthCurves' in p['config'], list(p['config']))
    L = {(l[1].get('field'), l[1].get('reason')) for l in s['logs'] if l[0] == 'invalid-id-saved'}
    ck('audit finds all four for everybody', L == {('weight', 'soft-low'), ('sbp', 'hard-high'), ('len', 'hard-low')} or None or L == {('weight','soft-low'),('sbp','hard-high'),('len','hard-low')}, sorted(map(str, L)))
    wrote = {f: x for q in s['saves'] for f, x in q['1']['351'].items()}
    ck('returned values written for who may edit visit', bool(wrote) == E(v), wrote)
    U = [l[1] for l in s['logs'] if l[0] == 'uvalidate-unconfigurable']
    ck('a barred write is logged', E(v) or any('may not edit the form' in json.dumps(u) for u in U), U)
    ck('no other problem', not E(v) or not U, U)
print(n, 'checks', sum(bad.values()), 'failed')
for w in bad: print(bad[w], w, ex[w][0], json.dumps(ex[w][1])[:700])
# one matrix row per right on each form and per behaviour
def lv(c): return f'{c} ({type(c).__name__})' if c != 'MISSING' else 'missing key'
for pos, form in ((0, 'form of the tag'), (1, 'form of sex and date of birth'), (2, 'form named only in "when"')):
    for c in CODES:
        sel = [k for k in o if k.startswith('[') and json.loads(k)[pos] == c and type(json.loads(k)[pos]) is type(c)]
        if not sel: continue
        dob = {('2025-01-11' in o[k][0]['html']) == R(json.loads(k)[1]) for k in sel}; wr = {bool(o[k][1]['saves']) == E(json.loads(k)[0]) for k in sel}; au = {sum(l[0] == 'invalid-id-saved' for l in o[k][1]['logs']) for k in sel}
        who = 'P12' if str(c) in ('136', '255', 'MISSING') or isinstance(c, int) else 'P11'
        M(f'level {lv(c)} on the {form}', who, 'page', 'date of birth in the page only with a right to its form', f'{len(sel)} combinations right', dob == {True}, 'rights_levels')
        M(f'level {lv(c)} on the {form}', who, 'save', 'returned values written only with edit right on their form', f'{len(sel)} combinations right', wr == {True}, 'rights_levels')
        M(f'level {lv(c)} on the {form}', who, 'audit', '3 findings whoever saves', f'{sorted(au)} findings in {len(sel)} combinations', au == {3}, 'rights_levels')
for nm in ('forms empty', 'no forms key', 'rights null', 'rights throw', 'row keyed by pid'): M('rights row: ' + nm, 'P12', 'page', 'closed, except the row keyed by project', '2025-01-11' in o[nm][0]['html'], ('2025-01-11' in o[nm][0]['html']) == (nm == 'row keyed by pid'), 'rights_levels')
flush('rights_levels.py')
