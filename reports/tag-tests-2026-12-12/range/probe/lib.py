import json, subprocess, os, tempfile, copy
HERE = os.path.dirname(os.path.abspath(__file__))
TESTS = os.path.abspath(os.path.join(HERE, '../../../../tests'))
TMP = os.environ.get('RTMP') or tempfile.gettempdir()
def run(cases, tag='x'):
    a, b = os.path.join(TMP, f'{tag}_in.json'), os.path.join(TMP, f'{tag}_out.json')
    os.path.exists(b) and os.remove(b)
    json.dump(cases, open(a, 'w', encoding='utf-8'))
    p = subprocess.run(['php', '-d', 'memory_limit=2G', os.path.join(TESTS, 'rights_range_mock.php'), a, b], capture_output=True, text=True, encoding='utf-8')
    if p.returncode or p.stdout.strip() or p.stderr.strip(): print('PHP:', p.returncode, p.stdout[-1500:], p.stderr[-1500:])
    return json.load(open(b, encoding='utf-8'))
REF = {"reference": "who-wfa", "sex": "[sex]", "male": "1", "female": "2", "age": {"dob": "[dob]", "at": "[visit_date]"}, "soft": [-2, 2], "hard": [-5, 5]}
def tag(**k):
    r = dict(REF); r.update(k); return '@UVRANGE=' + json.dumps({a: b for a, b in r.items() if b is not None}, ensure_ascii=False)
RET = {"z": "[wz]", "lower": "[wlo]", "upper": "[whi]", "range": "[wrng]", "percentile": "[wpct]", "valueAtPercentile:50": "[wp50]"}
def F(form, ann='', validation='', type='text', choices='', **k):
    return dict(form=form, ann=ann, validation=validation, type=type, choices=choices, **k)
def base(inputs_form='enrol', ann=None):
    d = {'record_id': F('enrol'), 'sex': F(inputs_form, type='radio', choices='1, Male | 2, Female'), 'dob': F(inputs_form, validation='date_dmy', identifier='y')}
    d['visit_date'] = F('visit', validation='date_ymd')
    d['weight'] = F('visit', ann or tag(**{"return": RET}), 'number_1dp', label='Weight (kg)')
    for t in ('wz', 'wlo', 'whi', 'wrng', 'wpct', 'wp50'): d[t] = F('visit', '@READONLY')
    return d
