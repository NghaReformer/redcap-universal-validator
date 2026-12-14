"""Every input of a growth rule on a form the person may not open: none of the saved values may be in the page source. And what the returned values give away."""
from lib import *
from rec import M, flush
V = {'sex': '2', 'days': '777', 'mon': '25.528', 'len': '87.6543', 'pos': '2', 'dob': '2023-11-25', 'gate': 'Zq7secret'}
def dic(a): 
    d = {'record_id': F('visit'), 'sex': F('enrol', type='radio', choices='1, Male | 2, Female'), 'days': F('enrol', validation='integer'), 'mon': F('enrol', validation='number'), 'len': F('enrol', validation='number'), 'pos': F('enrol', type='radio', choices='1, Lying | 2, Standing'), 'dob': F('enrol', validation='date_ymd'), 'gate': F('enrol'), 'at': F('visit', validation='date_ymd'), 'w': F('visit', a, 'number')}
    return d
T = {'age in days': tag(age={'days': '[days]'}, show={'chart': True, 'table': {'rows': 'curve', 'step': 60}}), 'age in months': tag(age={'months': '[mon]'}, show={'chart': True}), 'length and position': tag(reference='who-wfl', age=None, by='[len]', measured={'field': '[pos]', 'lying': '1', 'standing': '2'}, show={'chart': True, 'table': True}),
     'date of birth': tag(age={'dob': '[dob]', 'at': '[at]'}, show={'chart': True}), 'a text in "when"': '@UVRANGE={"soft":[1,5],"when":"[gate]=\'Zq7secret\'"}', 'a comparison in "when"': '@UVRANGE={"soft":[1,5],"when":"[len] > [w]"}', 'two references': tag(age={'days': '[days]'}) + ' ' + tag(reference='who-wfl', age=None, by='[len]')}
C = {f'{k}|{c}': dict(dict=dic(a), data={'1': {'351': dict(V, record_id='1', at='2026-01-10', w='11')}}, user='clerk', rights={'forms': dict({'visit': '130'}, **({'enrol': c} if c else {}))}, do=[{'op': 'page'}, {'op': 'survey'}]) for k, a in T.items() for c in ('0', '128', 128, '', '129')}
o = run(C, 'leak')
for k, (p, s) in o.items():
    a, c = k.split('|')
    for nm, x, who in (('page', p, 'P11'), ('survey', s, 'P16')):
        h = x['html']; body = h.replace('[gate]', ''); lk = [f for f in ('days', 'mon', 'len', 'dob') if V[f] in h] + (['sex'] if '["lit","2"]' in h and nm == 'survey' else []) + (['gate'] if nm == 'survey' and V['gate'] in h else [])
        if c == '129' and nm == 'page': M(f'{a}: inputs sent to a person who may read their form', who, nm, 'sent', lk, 'when' in a or bool(lk), k); continue
        M(f'{a}: saved inputs in the source, level {c or "missing"}', who, nm, 'none', lk, not lk, k)
# what the returned values say to a person who sees only the visit form
rows = json.load(open(os.path.join(HERE, '../../../../data/references/who/who-wfa.json')))
from collections import defaultdict
for dec in (1, 2, 4):
    g = defaultdict(list)
    for s in ('male', 'female'):
        for day, (L, Mm, S) in enumerate(rows[s]): g[round(Mm + 1e-12, dec)].append((s, day))
    sizes = sorted(len(v) for v in g.values()); one = sum(len(v) == 1 for v in g.values())
    print(dec, 'decimals: medians', len(g), 'fit exactly one sex and day', one, 'median number of days that fit', sizes[len(sizes) // 2])
flush('leak.py')
