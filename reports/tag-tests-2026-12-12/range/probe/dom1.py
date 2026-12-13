from lib import *
from web import *
row = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': ''}
d = base(); d['sbp'] = F('visit', '@UVRANGE={"soft":[90,140],"hard":[40,250],"unit":"mmHg"}', 'integer', label='Systolic')
o = run({'a': dict(dict=d, data={'1': {'351': row}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'page'}])}, 'dom1')
with Web() as w:
    pg = w.open(doc(d, row, o['a'][0]['html']))
    type_(pg, 'weight', '6.6'); type_(pg, 'sbp', '300')
    print(notes(pg)); print(pg.console_, pg.reqs)
    print({f: pg.input_value(f'input[name={f}]') for f in ('wz', 'wlo', 'whi', 'wrng', 'wpct', 'wp50')})
    print(pg.evaluate("document.getElementById('weight-tr').outerHTML"))
    pg.click('#submit-btn-saverecord'); print(pg.dialogs, pg.evaluate('saved'), pg.evaluate('document.activeElement.name'))
    pg.screenshot(path=TMP + '/dom1.png')
