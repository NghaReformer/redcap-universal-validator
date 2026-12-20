"""@UVRANGE beside each other tag on the same field: both rules stand, and the range finding is still made."""
from lib import *
from rec import M, flush
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
O = {'UVALIDATE': '@UVALIDATE={"pattern":"^[0-9.]+$"}', 'UVASSERT': '@UVASSERT={"assert":"[weight] < [len]"}', 'UVREQUIRED': '@UVREQUIRED', 'UVUNIQUE': '@UVUNIQUE', 'UVCHOICES': None, 'UVWINDOW': None, 'UVEXISTS': '@UVEXISTS={"in":"[len]"}', 'UVDELTA': '@UVDELTA={"vs":"[len]","max":5}', 'UVWRITEONCE': '@UVWRITEONCE', 'UVJUSTIFY': '@UVJUSTIFY={"reason":"[why]"}', 'UVCONFIRM': '@UVCONFIRM={"of":"[len]"}', 'UVCOUNTER': None,
     'READONLY': '@READONLY', 'HIDDEN': '@HIDDEN', 'DEFAULT': '@DEFAULT="6.6"', 'SETVALUE': '@SETVALUE="6.6"', 'PREFILL': '@PREFILL="6.6"', 'CHARLIMIT': '@CHARLIMIT=6', 'NONEOFTHEABOVE': '@NONEOFTHEABOVE=1', 'IF': "@IF([sex]='1', @HIDDEN, '')", 'HIDDEN-PDF': '@HIDDEN-PDF', 'PLACEHOLDER': '@PLACEHOLDER="kg"', 'CALCTEXT': None}
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6', 'len': '70', 'why': ''}
cases = {}
for k, t in O.items():
    if t is None: continue
    for order in ('after', 'before'):
        d = base('visit'); r = tag(**{'return': RET}); d['weight']['ann'] = (r + ' ' + t) if order == 'after' else (t + ' ' + r)
        d['len'] = F('visit', validation='number'); d['why'] = F('visit', type='notes')
        cases[k + '|' + order] = dict(dict=d, data={'1': {'351': dict(row)}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'save'}])
# the tag inside @IF, and on other field types
for nm, (ann, ty, vt, ch) in {'inside @IF': ("@IF([sex]='1', @UVRANGE={\"hard\":[10,20]}, '')", 'text', 'number', ''), 'notes': ('@UVRANGE={"hard":[10,20]}', 'notes', '', ''), 'radio': ('@UVRANGE={"hard":[10,20]}', 'radio', '', '1, a | 2, b'), 'dropdown': ('@UVRANGE={"hard":[10,20]}', 'dropdown', '', '1, a | 2, b'), 'checkbox': ('@UVRANGE={"hard":[10,20]}', 'checkbox', '', '1, a | 2, b'), 'yesno': ('@UVRANGE={"hard":[10,20]}', 'yesno', '', ''), 'truefalse': ('@UVRANGE={"hard":[10,20]}', 'truefalse', '', ''), 'file': ('@UVRANGE={"hard":[10,20]}', 'file', '', ''), 'descriptive': ('@UVRANGE={"hard":[10,20]}', 'descriptive', '', ''), 'sql': ('@UVRANGE={"hard":[10,20]}', 'sql', '', 'select 1'), 'slider': ('@UVRANGE={"hard":[10,20]}', 'slider', 'number', 'a | b | c'), 'calc': ('@UVRANGE={"hard":[10,20]}', 'calc', '', '1+1'), 'text, date': ('@UVRANGE={"hard":[10,20]}', 'text', 'date_ymd', ''), 'text, e-mail': ('@UVRANGE={"hard":[10,20]}', 'text', 'email', ''), 'text, time': ('@UVRANGE={"hard":[10,20]}', 'text', 'time', ''), 'text, phone': ('@UVRANGE={"hard":[10,20]}', 'text', 'phone', ''), 'text, zipcode': ('@UVRANGE={"hard":[10,20]}', 'text', 'zipcode', ''), 'text, none': ('@UVRANGE={"hard":[10,20]}', 'text', '', ''), 'text, number_4dp': ('@UVRANGE={"hard":[10,20]}', 'text', 'number_4dp', ''), 'text, number comma': ('@UVRANGE={"hard":[10,20]}', 'text', 'number_comma_decimal', ''), 'text @CALCTEXT': ('@CALCTEXT(1) @UVRANGE={"hard":[10,20]}', 'text', '', '')}.items():
    cases['type ' + nm] = dict(dict={'record_id': F('visit'), 'sex': F('visit', type='radio', choices='1, M | 2, F'), 'x': F('visit', ann, vt, ty, ch)}, data={'1': {'351': {'record_id': '1', 'sex': '1', 'x': '2'}}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'save'}])
OKTYPES = {'slider', 'calc', 'text, none', 'text, number_4dp', 'text, number comma', 'text @CALCTEXT'}
o = run(cases, 'beside')
for k, (p, s) in o.items():
    rs = (p.get('config') or {}).get('rules') or []
    err = [q['configError'] for q in rs if q.get('configError')]
    L = [(l[1].get('field'), l[1].get('reason')) for l in s['logs'] if l[0] == 'invalid-id-saved']
    thr = p.get('threw') or s.get('threw')
    if k.startswith('type '):
        t = k[5:]; live = any(q['type'] == 'range' and not q.get('configError') for q in rs); want = t in OKTYPES
        M('field type: ' + t, 'P1-P20', 'page', 'rule on' if want else 'configuration error', 'on' if live else (err[:1] or 'nothing'), (live if want else bool(err)) and not thr, 'case ' + k)
        if not (live if want else bool(err)): print(k, rs)
        if want: M('field type: ' + t, 'P1-P20', 'audit', 'hard-low', L, ('x', 'hard-low') in L, 'case ' + k)
    else:
        wrote = bool(s['saves']); ok = ('weight', 'soft-low') in L and wrote and not thr
        M('beside ' + k, 'P1-P20', 'audit', 'weight soft-low logged, values written', [L, wrote, thr, err[:2]], ok, 'case ' + k)
        if err: print(k, err)
flush('beside.py')
