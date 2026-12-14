"""P17: values an import left behind. The scan must report every returned field that is out of date."""
from lib import *
from rec import M, flush
W = {'wz': '-3.40', 'wlo': '7.8', 'whi': '11.9', 'wrng': '7.8 to 11.9 kg', 'wpct': '0.1', 'wp50': '9.6'}
row = dict({'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '6.6'}, **W)
all6 = sorted(W)
T = {'nothing changed': ({}, []), 'weight changed': ({'weight': '9.6'}, ['wpct', 'wz']), 'weight cleared': ({'weight': ''}, ['wpct', 'wz']), 'sex cleared': ({'sex': ''}, all6), 'dob cleared': ({'dob': ''}, all6),
     'sex changed': ({'sex': '2'}, ['whi', 'wlo', 'wp50', 'wpct', 'wrng', 'wz']), 'dob missing code': ({'dob': '-99'}, all6), 'dob after visit': ({'dob': '2026-02-01'}, all6), 'weight is text': ({'weight': 'abc'}, ['wpct', 'wz']),
     'same number, other spelling': ({'wz': '-3.4', 'wlo': '7.80'}, []), 'all six emptied': ({k: '' for k in W}, all6), 'a person typed another z': ({'wz': '1.00'}, ['wz'])}
o = run({k: dict(dict=base(), data={'1': {'351': dict(row, **c)}}, user='root', admin=True, codes='-99, Unknown', do=[{'op': 'scan'}]) for k, (c, _) in T.items()}, 'stale')
for k, (c, want) in T.items():
    got = sorted(v['field'] for v in o[k][0]['scan']['violations'] if v['reason'] == 'returned-stale')
    M('scan after an import: ' + k, 'P17', 'scan', want, got, got == want, 'case ' + k)
flush('stale.py')
