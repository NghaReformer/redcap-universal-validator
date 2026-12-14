"""Notes, save paths and returned values in Chromium, all inputs on the page."""
from lib import *
from web import *
from rec import M, flush
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
base_row = {'record_id': '1', 'sex': '1', 'dob': '10-01-2025', 'visit_date': '2026-01-10', 'weight': '', 'hb': '', 'temp': '', 'sbp': '', 'bmi': '3'}
d = base('visit')
d['hb'] = F('visit', '@UVRANGE={"soft":[12,15.5],"hard":[3,25],"unit":"g/dL","when":"[sex]=\'2\'"} @UVRANGE={"soft":[13.5,17.5],"hard":[3,25],"unit":"g/dL","when":"[sex]=\'1\'"}', 'number', label='Haemoglobin')
d['temp'] = F('visit', '@UVRANGE={"soft":[36,37.5],"softBlock":"off","hard":[30,43],"hardBlock":"confirm","unit":"°C","message":"Check the temperature and the unit (°C, not °F)."}', 'number_1dp_comma_decimal', label='Temperature')
d['sbp'] = F('visit', '@UVRANGE={"hard":[40,250]}', 'integer', label='Systolic')
d['bmi'] = F('visit', '@UVRANGE={"hard":[10,60]}', type='calc', choices='1+1', label='BMI')
ro = json.loads(json.dumps(d)); ro['sbp']['ann'] += ' @READONLY'
hid = json.loads(json.dumps(d)); hid['sbp']['hide'] = True
saved = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'sbp': '300', 'bmi': '3'}
o = run({'a': dict(dict=d, data={'1': {'351': saved}}, user='clerk', rights=R130, do=[{'op': 'page'}]), 'ro': dict(dict=ro, data={'1': {'351': saved}}, user='clerk', rights=R130, do=[{'op': 'page'}]),
         'sv': dict(dict=d, data={'1': {'351': saved}}, user=None, do=[{'op': 'survey'}])}, 'dom2')
A = o['a'][0]['html']
W_ = ('wz', 'wlo', 'whi', 'wrng', 'wpct', 'wp50')
val = lambda pg, f: pg.input_value(f'input[name="{f}"]:not([type=radio])')
note = lambda pg, f: pg.evaluate(f'''() => {{ const t = document.getElementById("{f}-tr"); return Array.from(t.querySelectorAll('[id^="uvalidate-msg"]')).filter(e => e.offsetParent).map(e => e.innerText.trim()).join(' | ') }}''')
outline = lambda pg, f: pg.evaluate(f'document.querySelector(\'input[name="{f}"]\').style.outline')
P = 'P1-P20'
with Web() as w:
    op = lambda html=A, row=base_row, dd=d, **k: w.open(doc(dd, row, html, **{a: k.pop(a) for a in ('extra', 'survey', 'css') if a in k}), **k)
    pg = op()
    M('first fill of the returned bounds before a weight', P, 'page', '7.8 11.9 "7.8 to 11.9 kg", z and percentile empty', [val(pg, f) for f in W_], [val(pg, f) for f in W_] == ['', '7.8', '11.9', '7.8 to 11.9 kg', '', '9.6'], 'dom2 1')
    e = pg.locator('input[name=hb]'); e.click(); pg.keyboard.type('1'); pg.wait_for_timeout(900)
    M('no note while a number is typed', P, 'page', '', note(pg, 'hb'), note(pg, 'hb') == '', 'dom2 2')
    e.press('Tab'); pg.wait_for_timeout(80)
    n = note(pg, 'hb'); M('note after leaving: below the plausible range', P, 'page', '✗ … below the plausible range (allowed 3 to 25 g/dL)', n, 'below the plausible range' in n and '3 to 25 g/dL' in n, 'dom2 3')
    type_(pg, 'hb', '13'); n = note(pg, 'hb'); M('limits of the branch (man 13)', P, 'page', 'lower than usual, 13.5 to 17.5', n, 'lower than usual' in n and '13.5 to 17.5' in n, 'dom2 4')
    pg.click('#opt-sex_2'); pg.wait_for_timeout(120); n = note(pg, 'hb'); M('limits follow the sex when it changes (woman 13)', P, 'page', 'no note', n, n in ('',) or 'ok' in n.lower() or '✓' in n, 'dom2 5')
    g = [val(pg, f) for f in W_]; M('returned bounds follow the sex', P, 'page', '7.1 11.5', g, g[1:4] == ['7.1', '11.5', '7.1 to 11.5 kg'], 'dom2 6')
    type_(pg, 'weight', '6.6'); g = [val(pg, f) for f in W_]; M('returned z and percentile after typing', P, 'page', '-2.56 0.5', g, g[0] == '-2.56' and g[4] == '0.5', 'dom2 7')
    type_(pg, 'dob', ''); g = [val(pg, f) for f in W_]; M('returned values empty after the date of birth is cleared', P, 'page', 'all empty', g, not any(g), 'dom2 8'); n = note(pg, 'weight'); M('note says why nothing was checked', P, 'page', 'Not checked against Weight-for-age …', n, 'Not checked' in n or 'not checked' in n.lower(), 'dom2 9')
    type_(pg, 'dob', '10-01-2025'); type_(pg, 'weight', ''); g = [val(pg, f) for f in W_]; M('z and percentile empty after the weight is cleared', P, 'page', 'empty', g, g[0] == '' and g[4] == '' and g[1] == '7.1', 'dom2 10')
    for v, want in (('6,6', 'not a number'), ('1e3', 'above'), ('0', 'above 0'), ('-5', 'above 0'), ('abc', 'not a number'), ('6.6 kg', 'not a number')):
        type_(pg, 'weight', v); n = note(pg, 'weight'); M(f'weight typed as {v}', P, 'page', want, n, '✗' in n, 'dom2 11'); print('   ', v, '=>', n)
    type_(pg, 'temp', '38,2'); n = note(pg, 'temp'); M('own message', P, 'page', 'Check the temperature …', n, 'Check the temperature' in n, 'dom2 12'); print('    temp', n)
    # save paths
    def saves(fill, act, answer=False, row=base_row, html=A, dd=d, **k):
        g = op(html, row, dd, **k); g.answer = answer
        for f, v in fill: type_(g, f, v)
        act(g); g.wait_for_timeout(400); r = (g.evaluate('saved.length'), list(g.dialogs), g.console_); return r
    click = lambda b: (lambda g: g.click('#' + b))
    for b in ('submit-btn-saverecord', 'submit-btn-savecontinue'):
        r = saves([('sbp', '300')], click(b)); M(f'hard value, {b}', P, 'page', 'not saved, 1 message', r, r[0] == 0 and len(r[1]) == 1, 'dom2 save')
    r = saves([('sbp', '300')], lambda g: g.evaluate('dataEntrySubmit(document.getElementById("submit-btn-saverecord"))')); M('hard value, REDCap\'s own save call', P, 'page', 'not saved', r, r[0] == 0, 'dom2 save')
    r = saves([('sbp', '300')], lambda g: g.evaluate('dataEntrySubmit("submit-btn-saverecord")')); M('hard value, save call by name (Save changes and leave)', P, 'page', 'not saved', r, r[0] == 0, 'dom2 save')
    r = saves([('sbp', '300')], lambda g: g.dblclick('#submit-btn-saverecord')); M('hard value, double click on Save', P, 'page', 'not saved', r, r[0] == 0, 'dom2 save')
    r = saves([], lambda g: g.evaluate('(document.querySelector("input[name=sbp]").value="300", dataEntrySubmit("submit-btn-saverecord"))')); M('hard value set by a script with no event', P, 'page', 'not saved', r, r[0] == 0, 'dom2 save')
    r = saves([('sbp', '300')], click('submit-btn-cancel')); M('hard value, Cancel', P, 'page', 'not held', r, r[0] == 1, 'dom2 save')
    r = saves([('hb', '12.5')], click('submit-btn-saverecord')); M('soft value, answer No', P, 'page', 'asked, not saved', r, r[0] == 0 and len(r[1]) == 1, 'dom2 save')
    r = saves([('hb', '12.5')], click('submit-btn-saverecord'), True); M('soft value, answer Yes', P, 'page', 'asked once, saved once', r, r[0] == 1 and len(r[1]) == 1, 'dom2 save'); print('    dialog', r[1])
    r = saves([('temp', '39,0')], click('submit-btn-saverecord')); M('soft value with softBlock off', P, 'page', 'saved, no question', r, r[0] == 1 and not r[1], 'dom2 save')
    r = saves([('temp', '50,0')], click('submit-btn-saverecord')); M('hard value with hardBlock confirm, No', P, 'page', 'asked, not saved', r, r[0] == 0 and len(r[1]) == 1, 'dom2 save')
    r = saves([('weight', '6.6')], click('submit-btn-saverecord'), True); M('soft z-score, answer Yes', P, 'page', 'asked once, saved once', r, r[0] == 1 and len(r[1]) == 1, 'dom2 save')
    r = saves([('weight', '1')], click('submit-btn-saverecord')); M('hard z-score', P, 'page', 'not saved', r, r[0] == 0 and len(r[1]) == 1, 'dom2 save')
    bad = dict(base_row, sbp='300')
    r = saves([], click('submit-btn-saverecord'), row=bad); M('hard value already saved, page opened and saved untouched', P, 'page', 'not saved', r, r[0] == 0, 'dom2 save')
    r = saves([], click('submit-btn-saverecord'), row=bad, dd=ro, html=o['ro'][0]['html']); M('hard value in a read-only field', P, 'page', 'saved', r, r[0] == 1 and not r[1], 'dom2 save')
    r = saves([], click('submit-btn-saverecord'), row=bad, dd=hid); M('hard value in a field hidden by branching', P, 'page', 'saved (nobody can correct it)', r, r[0] == 1, 'dom2 save')
    r = saves([], click('submit-btn-saverecord')); M('calc outside its hard range', P, 'page', 'saved, with a note', r, r[0] == 1 and not r[1], 'dom2 save')
    r = saves([('sbp', '300')], click('submit-btn-saverecord'), html=o['sv'][0]['html'], row=base_row, survey=True); M('survey: hard value', 'P16', 'survey', 'not saved', r, r[0] == 0 and len(r[1]) == 1, 'dom2 save')
    g = op(o['sv'][0]['html'], base_row, survey=True); type_(g, 'weight', '6.6'); M('survey: z-score note and returned values', 'P16', 'survey', '-3.40', [note(g, 'weight'), val(g, 'wz')], val(g, 'wz') == '-3.40' and '-3.40' in note(g, 'weight'), 'dom2 survey')
    type_(g, 'dob', ''); M('survey: no reason shown when nothing is checked', 'P16', 'survey', '', note(g, 'weight'), note(g, 'weight') == '', 'dom2 survey')
    g = op(row=base_row); ch = g.evaluate('window.dataEntryFormValuesChanged'); M('the first fill does not mark the form as changed', P, 'page', 'not true', ch, ch is not True, 'dom2')
    M('no script error on any page', P, 'page', 'none', pg.console_, not pg.console_, 'dom2')
    flush('dom2.py')
