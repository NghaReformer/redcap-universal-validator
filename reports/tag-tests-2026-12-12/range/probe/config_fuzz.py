"""Each key of the tag with a wrong value: refused with a reason (page, audit) and never half on; and the accepted forms."""
from lib import *
from rec import M, flush
import html
G = dict(REF); G.update({'return': {'z': '[wz]'}})
def g(**k):
    r = dict(G); r.update(k); return {a: b for a, b in r.items() if b is not Ellipsis}
E, OK = 'error', 'ok'
T = []
LOOSE = {'sex is the date', 'male number', 'plausible one end', 'plausible 0', 'soft three decimals', 'text: spaces round =', 'text: text after'}  # the documents allow these
def t(name, tagtext, want, has=''):
    if name in LOOSE: want = 'ok'
    T.append((name, tagtext if isinstance(tagtext, str) else '@UVRANGE=' + json.dumps(tagtext, ensure_ascii=False), want, has))
J = lambda **k: k
for nm, v in {'string': '12-17', 'number': 12, 'object': {'low': 1, 'high': 2}, 'one item': [1], 'three items': [1, 2, 3], 'null': None, 'true': True, 'texts': ['a', 'b'], 'reversed': [17, 12], 'both null': [None, None], 'nested': [[1], [2]], 'comma decimals': ['1,5', '2,5'], 'empty list': [], 'empty texts': ['', ''], 'bools': [True, False], 'NaN': ['NaN', '5'], 'Infinity': ['-Infinity', '5']}.items():
    for key in ('soft', 'hard'): t(f'{key}: {nm}', {key: v}, E)
t('soft wider than hard', J(soft=[1, 30], hard=[3, 25]), E); t('soft equal to hard', J(soft=[3, 25], hard=[3, 25]), OK)
t('low equal to high', J(soft=[5, 5]), OK); t('limits as texts', J(soft=['12', '17.5']), OK); t('limits with exponent', J(soft=['1e1', '2E1']), OK); t('negative limits', J(soft=[-5, -1]), OK)
t('64-character limit', J(hard=['0.' + '1' * 62, 5]), OK); t('65-character limit', J(hard=['0.' + '1' * 63, 5]), E); t('limit 1e70', J(hard=[0, '1e70']), E)
for k, vs in {'softBlock': ['hard', 'yes', True, None, '', 'OFF'], 'hardBlock': ['off', 'soft', True, None, ''], 'unit': [5, None, True, ['kg'], {'en': 'kg'}], 'message': [5, None, True, ['a']], 'when': [5, None, True, '', "[nofield]='1'", "[sex]=", ['a']], 'caseSensitive': ['yes', 1, None, 'true']}.items():
    for v in vs: t(f'{k}: {json.dumps(v)}', J(soft=[1, 5], **{k: v}), E)
for k in ('blockSave', 'assert', 'references', 'Soft', 'sofft', 'min', 'max', 'algorithm', 'type', 'source', 'scan', 'fields', ''): t(f'unknown key {k!r}', {'soft': [1, 5], k: 'hard'}, E)
t('growth keys without reference', J(soft=[1, 5], sex='[sex]'), E); t('measureScale without reference', J(soft=[1, 5], measureScale=0.001), E); t('return without reference', {'soft': [1, 5], 'return': {'z': '[wz]'}}, E); t('show without reference', J(soft=[1, 5], show={'chart': True}), E); t('plausible without reference', J(soft=[1, 5], plausible=[1, 2]), E)
for nm, r in {'reference unknown': g(reference='who-xyz'), 'reference number': g(reference=5), 'reference null': g(reference=None), 'reference path': g(reference='../who-wfa'), 'reference upper case': g(reference='WHO-WFA'), 'reference empty': g(reference=''), 'no sex': g(sex=...), 'sex not a field': g(sex='[nosex]'), 'sex without brackets': g(sex='sex'), 'sex is the date': g(sex='[dob]'), 'sex the field itself': g(sex='[weight]'),
   'male code unknown': g(male='9'), 'male equals female': g(male='1', female='1'), 'no male': g(male=...), 'male number': g(male=1, female=2), 'age text': g(age='[dob]'), 'age without at': g(age={'dob': '[dob]'}), 'age two ways': g(age={'dob': '[dob]', 'at': '[visit_date]', 'days': '[len]'}), 'age unknown part': g(age={'weeks': '[len]'}), 'age empty': g(age={}), 'no age': g(age=...), 'age days is a date': g(age={'days': '[dob]'}), 'age days is free text': g(age={'days': '[free]'}), 'age and by': g(by='[len]'), 'dob is a number': g(age={'dob': '[len]', 'at': '[visit_date]'}),
   'by on an age reference': g(age=..., by='[len]'), 'measured on weight-for-age': g(measured={'field': '[sex]', 'lying': '1', 'standing': '2'}), 'plausible reversed': g(plausible=[30, 1]), 'plausible one end': g(plausible=[1, None]), 'plausible 0': g(plausible=[0, 30]), 'measureScale 0': g(measureScale=0), 'measureScale negative': g(measureScale=-1), 'measureScale text': g(measureScale='x'), 'measureScale too large': g(measureScale=1000001), 'soft 21': g(soft=[-2, 21]), 'soft three decimals': g(soft=[-2.005, 2]),
   'return list': g(**{'return': ['z']}), 'return unknown value': g(**{'return': {'zz': '[wz]'}}), 'return to itself': g(**{'return': {'z': '[weight]'}}), 'return to an input': g(**{'return': {'z': '[visit_date]'}}), 'return to another form': g(**{'return': {'z': '[free2]'}}), 'return to no field': g(**{'return': {'z': '[nope]'}}), 'return two to one': g(**{'return': {'z': '[wz]', 'lower': '[wz]'}}), 'return to an editable field': g(**{'return': {'z': '[free]'}}), 'return empty': g(**{'return': {}}), 'return record id': g(**{'return': {'z': '[record_id]'}}), 'return percentile 0': g(**{'return': {'valueAtPercentile:0': '[wz]'}}), 'return percentile 100': g(**{'return': {'valueAtPercentile:100': '[wz]'}}), 'return z 6.1': g(**{'return': {'valueAtZ:6.1': '[wz]'}}), 'return z three decimals': g(**{'return': {'valueAtZ:1.005': '[wz]'}}), 'return twice one key': g(**{'return': {'valueAtZ:2': '[wz]', 'valueAtZ:2.0': '[wlo]'}}), 'return lower without soft': g(soft=..., **{'return': {'lower': '[wz]'}}), 'returnLimits for nothing': g(returnLimits='hard'), 'returnLimits wrong': g(returnLimits='x', **{'return': {'lower': '[wlo]'}}), 'decimals 7': g(decimals=7, **{'return': {'lower': '[wlo]'}}), 'decimals -1': g(decimals=-1, **{'return': {'lower': '[wlo]'}}), 'decimals for nothing': g(decimals=2), 'percentileDecimals 4': g(percentileDecimals=4, **{'return': {'percentile': '[wz]'}}),
   'show true': g(show=True), 'show empty': g(show={}), 'show unknown': g(show={'graph': True}), 'chart 10 lines': g(show={'chart': {'lines': {'z': list(range(-5, 5))}}}), 'chart z 7': g(show={'chart': {'lines': {'z': [7]}}}), 'chart y wrong': g(show={'chart': {'y': 'w'}}), 'chart span reversed': g(show={'chart': {'span': [10, 5]}}), 'table step 0': g(show={'table': {'rows': 'curve', 'step': 0}}), 'table step missing': g(show={'table': {'rows': 'curve'}}), 'table step on history': g(show={'table': {'step': 5}}), 'chart open text': g(show={'chart': {'open': 'yes'}}), 'table column unknown': g(show={'table': {'columns': ['bmi']}})}.items(): t(nm, r, E)
t('growth rule', g(), OK); t('measureScale 0.001', g(measureScale=0.001), OK); t('chart and table', g(show={'chart': True, 'table': {'rows': 'curve', 'step': 30}}), OK); t('return only z, no limits', g(soft=..., hard=...), OK)
for nm, s in {'shorthand': '@UVRANGE=12-17', 'no value': '@UVRANGE', 'equals only': '@UVRANGE=', 'cut off': '@UVRANGE={"soft":[1,5]', 'single quotes': "@UVRANGE={'soft':[1,5]}", 'trailing comma': '@UVRANGE={"soft":[1,5],}', 'curly quotes': '@UVRANGE={“soft”:[1,5]}', 'a list': '@UVRANGE=[1,5]', 'spaces round =': '@UVRANGE = {"soft":[1,5]}', 'quoted JSON': '@UVRANGE="{\\"soft\\":[1,5]}"', 'duplicate key': '@UVRANGE={"soft":[1,5],"soft":[2,6]}', 'bare NaN': '@UVRANGE={"soft":[NaN,5]}', 'text after': '@UVRANGE={"soft":[1,5]}x', 'comment inside': '@UVRANGE={"soft":[1,5] /* usual */}'}.items(): t('text: ' + nm, s, E)
t('text: line breaks inside', '@UVRANGE={\n  "soft": [1,\n 5]\n}', OK); t('text: CRLF and tabs', '@UVRANGE={\r\n\t"soft":\t[1,5]}', OK); t('text: after another tag', '@HIDDEN-PDF @UVRANGE={"soft":[1,5]} @CHARLIMIT=5', OK); t('text: lower case tag', '@uvrange={"soft":[1,5]}', '?')
t('two fixed tags, no when', '@UVRANGE={"soft":[1,5]} @UVRANGE={"soft":[2,6]}', E); t('two tags, one else', '@UVRANGE={"soft":[1,5],"when":"[sex]=\'1\'"} @UVRANGE={"soft":[2,6]}', OK); t('same tag twice', '@UVRANGE={"soft":[1,5]} @UVRANGE={"soft":[1,5]}', '?')
t('very large message', J(soft=[1, 5], message='x' * 100000), '?'); t('emoji message', J(soft=[1, 5], message='⚠️ بالعربية'), OK); t('message by language', J(soft=[1, 5], message={'en': 'a', 'fr': 'b'}), OK); t('script in message', J(soft=[1, 5], message='</script><script>alert(1)</script><img src=x onerror=alert(2)>'), OK); t('script in unit', J(soft=[1, 5], unit='</script><b>x'), OK)
def dic(ann):
    d = base(); d['weight']['ann'] = ann; d['len'] = F('visit', validation='number'); d['free'] = F('visit'); d['free2'] = F('enrol', '@READONLY'); return d
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '1000000'}
o = run({'c' + str(i): dict(dict=dic(x[1]), data={'1': {'351': row}}, user='root', admin=True, do=[{'op': 'page'}, {'op': 'save'}]) for i, x in enumerate(T)}, 'cfg')
for i, (nm, tx, want, has) in enumerate(T):
    pg, sv = o['c' + str(i)]; rs = (pg.get('config') or {}).get('rules') or []
    errs = [r['configError'] for r in rs if r.get('configError')]
    thrown = pg.get('threw') or sv.get('threw')
    live = [r for r in rs if not r.get('configError')]
    state = 'threw ' + thrown if thrown else (E if errs and not live else OK if live and not errs else 'mixed' if live else 'nothing')
    logs = [l for l in sv['logs'] if l[0] == 'uvalidate-unconfigurable']
    esc = '<script>alert' not in pg['html'] and '<b>x' not in pg['html']
    M('configuration: ' + nm, 'P1', 'page', want, state + (': ' + errs[0] if errs else ''), state == want and esc if want != '?' else 'pass', 'case ' + str(i))
    if want == E: M('configuration: ' + nm, 'P1', 'audit', 'rule problem logged', len(logs), len(logs) >= 1, 'case ' + str(i))
    if want == '?': print('?', nm, state, errs[:1], len(pg['html']))
flush('config_fuzz.py')
json.dump([(x[0], x[1][:200], [r.get('configError') for r in (o['c' + str(i)][0].get('config') or {}).get('rules') or []]) for i, x in enumerate(T)], open(os.path.join(TMP, 'cfg_msgs.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=1)
