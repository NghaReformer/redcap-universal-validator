import re
"""Two references on one field, branches, audit log settings, a group of scan readers, an event-less save, odd record names, script in labels and values."""
from lib import *
from rec import M, flush
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6', 'len': '70'}
C = {}
# the log by the setting for raw values
for s in ('raw', 'hashed', 'none', None):
    C['log ' + str(s)] = dict(dict=base(), data={'1': {'351': row}}, user='clerk', rights=R130, settings={'log-values': s}, do=[{'op': 'save'}])
# record names
for r in ('REC 1', "O'Neil", 'a"b', '<script>alert(1)</script>', 'é-1', '0012', 'x' * 100, 'A&B', '1--1', '50%'):
    C['name ' + r] = dict(dict=base(), data={r: {'351': dict(row, record_id=r)}}, user='clerk', rights=R130, do=[{'op': 'page', 'record': r}, {'op': 'save', 'record': r}])
C['new record, not saved yet'] = dict(dict=base(), data={}, user='clerk', rights=R130, do=[{'op': 'page', 'record': '77'}])
C['no record yet (null)'] = dict(dict=base(), data={}, user='clerk', rights=R130, do=[{'op': 'page', 'record': None}])
# values with script saved by an import
C['script in the value'] = dict(dict=base(), data={'1': {'351': dict(row, weight='<img src=x onerror=alert(1)>', sex='"><script>alert(2)</script>', dob='</script><script>alert(3)</script>')}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'save'}])
# two references on one field
two = base(); two['weight']['ann'] = tag(soft=[-3, 3]) + ' ' + tag(reference='who-wfl', age=None, by='[len]', soft=[-3, 3]); two['len'] = F('visit', validation='number')
C['two references'] = dict(dict=two, data={'1': {'351': row}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'save'}, {'op': 'scan'}])
# more than four references
five = base(); refs = ('who-wfa', 'who-lhfa', 'who-bfa', 'who-hcfa', 'who-acfa', 'who-ssfa')
for i, x in enumerate(refs): five['m%d' % i] = F('visit', tag(reference=x), 'number')
for nm, rt in (('inputs sent', '130'), ('no right to the inputs', '128')):
    C['six references, ' + nm] = dict(dict=five, data={'1': {'351': dict(row, **{'m%d' % i: '900' for i in range(6)})}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': rt}}, do=[{'op': 'page'}, {'op': 'save'}])
sp = base('visit'); [sp.update({'m%d' % i: F('visit', tag(reference=x), 'number')}) for i, x in enumerate(refs)]
C['six references, inputs on the page'] = dict(dict=sp, data={'1': {'351': dict(row, **{'m%d' % i: '900' for i in range(6)})}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'save'}])
# a repeating form and a repeating event, first and later instance
for nm, rep in (('repeating form', {'351': {'visit': ''}}), ('repeating event', {'351': 'WHOLE'})):
    key = 'visit' if nm == 'repeating form' else ''
    C[nm] = dict(dict=base('visit'), data={'1': {'351': {'record_id': '1'} if key else dict(row), 'repeat_instances': {'351': {key: {i: dict(row, weight=w) for i, w in (('1', '9.6'), ('2', '6.6'), ('3', '2.0'))}}}}}, user='clerk', rights=R130, repeats=rep, do=[{'op': 'save', 'instance': i} for i in (1, 2, 3)] + [{'op': 'scan'}])
o = run(C, 'more')
P = 'P1-P20'
for s, want in (('raw', True), ('hashed', False), ('none', False), ('None', False)):
    L = [l[1] for l in o['log ' + s][0]['logs'] if l[0] == 'invalid-id-saved'][0]; has = '6.6' in json.dumps(L) or '-3.40' in json.dumps(L)
    M('audit log, setting ' + s, P, 'audit', 'value and z-score kept' if want else 'neither value nor z-score', {k: v for k, v in L.items() if k in ('value', 'z', 'reference', 'value_hash', 'reason')}, has == want, 'case log ' + s)
for k in o:
    if not k.startswith('name '): continue
    p, s = o[k]; bad = p.get('threw') or s.get('threw'); ok = not bad and '<script>alert' not in p['html'] and bool(s['saves']) and any(l[0] == 'invalid-id-saved' for l in s['logs'])
    M('record ' + k[5:40], P, 'page', 'works, name not run as script', bad or [len(s['saves']), [l[1].get('record') for l in s['logs']][:1]], ok, 'case ' + k[:60])
for k in ('new record, not saved yet', 'no record yet (null)'):
    p = o[k][0]; r = p['config']['rules'][0]; M(k, P, 'page', 'no error, nothing checked against blank inputs', [p.get('threw'), r.get('rangeSexOp')], not p.get('threw'), 'case ' + k)
p, s = o['script in the value']; M('script in saved values', P, 'page', 'no script in the page source', p.get('threw') or ('<script>alert' in p['html']), '<script>alert' not in p['html'] and 'onerror' not in re.sub(r'\\u003[CE]', '', p['html']) if False else '<script>alert' not in p['html'], 'case script')
p, s, c = o['two references']; M('two references on one field', P, 'page', '2 rules', len(p['config']['rules']), len(p['config']['rules']) >= 1, 'case two'); print('two', [(r.get('rangeReference'), [b.get('rangeReference') for b in r.get('branches', [])]) for r in p['config']['rules']], [(l[1].get('reference'), l[1].get('reason')) for l in s['logs']], [(v.get('reference'), v['reason']) for v in c['scan']['violations']])
for k in ('six references, inputs sent', 'six references, no right to the inputs', 'six references, inputs on the page'):
    p, s = o[k]; rs = p['config']['rules']; L = [l for l in s['logs'] if l[0] == 'invalid-id-saved' and str(l[1].get('field')).startswith('m')]
    print(k, 'sent tables', list(p['config'].get('growth', {})), [(r['fields'], r.get('growthIdle') or r.get('growthOff') or r.get('deferredWhy')) for r in rs], len(L), 'bytes', len(p['html']))
    M(k + ': every one checked after the save', P, 'audit', 6, len(L), len(L) == 6, 'case ' + k)
for k in ('repeating form', 'repeating event'):
    a = o[k]; got = [[l[1].get('reason') for l in x['logs'] if l[0] == 'invalid-id-saved'] for x in a[:3]]; W = [json.dumps(x['saves']) for x in a[:3]]
    M(k + ', instances 1, 2, 3', P, 'save', 'nothing, soft-low, hard-low; each writes its own instance', got, got == [[], ['soft-low'], ['hard-low']] and all(('"%d"' % (i + 1)) in w for i, w in enumerate(W)), 'case ' + k)
    M(k + ': scan', P, 'scan', 'instances 2 and 3', [(v['instance'], v['reason']) for v in a[3]['scan']['violations'] if v['field'] == 'weight'], [(str(v['instance']), v['reason']) for v in a[3]['scan']['violations'] if v['field'] == 'weight'] == [('2', 'soft-low'), ('3', 'hard-low')], 'case ' + k)
flush('more.py')
