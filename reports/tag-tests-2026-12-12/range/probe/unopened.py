"""A form never opened must stay empty; hard and soft together in one save dialog; a save during the 2 seconds after 'Save anyway'."""
from lib import *
from rec import M, flush
import subprocess
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
d = base(); d['edate'] = F('enrol', validation='date_ymd'); d['weight']['ann'] = tag(age={'dob': '[dob]', 'at': '[edate]'}, **{'return': RET})
en = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'edate': '2026-01-10', 'enrol_complete': '0'}
C = {'never opened': dict(dict=d, data={'1': {'351': dict(en)}}, user='clerk', rights=R130, do=[{'op': 'save', 'form': 'enrol'}, {'op': 'scan'}]),
     'opened, weight blank': dict(dict=d, data={'1': {'351': dict(en, visit_complete='0', visit_date='2026-01-10')}}, user='clerk', rights=R130, do=[{'op': 'save', 'form': 'enrol'}, {'op': 'scan'}])}
pg = base('visit'); pg['sbp'] = F('visit', '@UVRANGE={"hard":[40,250]}', 'integer')
C['page'] = dict(dict=pg, data={'1': {'351': {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10'}}}, user='clerk', rights=R130, do=[{'op': 'page'}])
o = run(C, 'unopened')
w = [x for s in o['never opened'][0]['saves'] for x in s['1']['351'].items()]; M('a form never opened stays empty when the enrolment form is saved', 'P1-P20', 'save', 'nothing written', w, not w, 'never opened')
M('scan of a form never opened', 'P17', 'scan', 'nothing', [v['reason'] for v in o['never opened'][1]['scan']['violations']], not o['never opened'][1]['scan']['violations'], 'never opened')
w = dict(x for s in o['opened, weight blank'][0]['saves'] for x in s['1']['351'].items()); M('an opened form with a blank weight gets the bounds', 'P1-P20', 'save', '7.8 11.9', w, w.get('wlo') == '7.8' and not w.get('wz'), 'opened')
JS = '''const {open}=require(%r);const html=%s;const mk=(c)=>open({html,confirm:c,fields:['sex','dob','visit_date','weight','sbp','wz'].map(x=>({name:x,value:{sex:'1',dob:'10-01-2025',visit_date:'2026-01-10'}[x]||''}))});
let p=mk(false),out={};p.set('weight','6.6');p.set('sbp','300');window.dataEntrySubmit('submit-btn-saverecord');out.both=[window.alerts,window.saved.length,document.activeElement&&document.activeElement.name];
p=mk(true);p.set('weight','6.6');window.dataEntrySubmit('submit-btn-savecontinue');const a=window.saved.length;p.set('sbp','300');window.dataEntrySubmit('submit-btn-savecontinue');out.pass=[a,window.saved.length,window.alerts];console.log(JSON.stringify(out))''' % (os.path.join(TESTS, 'support', 'rights_range_page.cjs').replace('\\', '/'), json.dumps(o['page'][0]['html']))
open(os.path.join(TMP, 'un.cjs'), 'w', encoding='utf-8').write(JS); p = subprocess.run(['node', os.path.join(TMP, 'un.cjs')], capture_output=True, text=True, encoding='utf-8'); r = json.loads(p.stdout.strip().splitlines()[-1])
print(r)
M('one implausible and one unusual value: the dialog asks to fix only the implausible one, and goes to it', 'P1-P20', 'page', 'names sbp, cursor in sbp', r['both'], 'weight' not in r['both'][0][0] and r['both'][2] == 'sbp', 'DOM stub')
M('a hard value typed within 2 seconds after Save anyway', 'P1-P20', 'page', 'held', r['pass'], r['pass'][0] == 1 and r['pass'][1] == 1, 'DOM stub')
flush('unopened.py')
