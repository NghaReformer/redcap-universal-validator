"""The live test dictionary of @UVASSERT (pid 169). Made-up fields only."""
import csv, json, os
HEAD = ['Variable / Field Name', 'Form Name', 'Section Header', 'Field Type', 'Field Label', 'Choices, Calculations, OR Slider Labels',
        'Field Note', 'Text Validation Type OR Show Slider Number', 'Text Validation Min', 'Text Validation Max', 'Identifier?',
        'Branching Logic (Show field only if...)', 'Required Field?', 'Custom Alignment', 'Question Number (surveys only)',
        'Matrix Group Name', 'Matrix Ranking?', 'Field Annotation']
A = lambda **k: '@UVASSERT=' + json.dumps(k, ensure_ascii=False)
rows = []
def f(name, form, label, kind='text', choices='', val='', branch='', ann=''):
    rows.append([name, form, '', kind, label, choices, '', val, '', '', '', branch, '', '', '', '', '', ann])
M = 't_main'
f('record_id', M, 'Record ID')
f('a', M, 'A: lowest value allowed', val='integer')
f('h', M, 'H: must be at least A (compulsory)', val='integer', ann=A(assert_='[h]>=[a]', message='H must be at least A.', blockSave='hard').replace('assert_', 'assert'))
f('d1', M, 'First visit', val='date_dmy')
f('d2', M, 'Second visit, on or after the first (advisory)', val='date_mdy', ann=A(assert_='[d2]>=[d1]', message='The second visit is before the first.', blockSave='confirm').replace('assert_', 'assert'))
f('yn', M, 'Consent given?', 'yesno')
f('r', M, 'Arm: C needs consent', 'radio', '1, A | 2, B | 3, C', ann=A(assert_="[r]<>'3' or [yn]='1'", message='Arm C needs consent.', blockSave='hard').replace('assert_', 'assert'))
f('cb', M, 'Symptoms', 'checkbox', '1, Cough | 2, Fever | 99, None')
f('other', M, 'Text only with Cough ticked', ann=A(assert_="[cb(1)]='1'", message='Tick Cough first.', blockSave='hard').replace('assert_', 'assert'))
f('hb', M, 'Shown with consent: must be under 10', val='integer', branch="[yn]='1'", ann=A(assert_='[hb]<10', message='Must be under 10.', blockSave='hard').replace('assert_', 'assert'))
f('p1', M, 'Part 1', val='integer')
f('p2', M, 'Part 2', val='integer')
f('total', M, 'Total (calculated)', 'calc', '[p1]+[p2]')
f('cap', M, 'Cap: at least the total', val='integer', ann=A(assert_='[cap]>=[total]', message='The cap is below the total.', blockSave='hard').replace('assert_', 'assert'))
f('m_low', M, 'At least LOW, which is on the form Secret', val='integer', ann=A(assert_='[m_low]>=[low]', message='Below the value of the other form.', blockSave='hard').replace('assert_', 'assert'))
f('probe', M, 'Any text: compares GUESS (form Other) with SECRET (form Secret)', ann=A(assert_='[guess]>=[secret]', message='Guess is below.').replace('assert_', 'assert'))
PAIR = A(assert_='[v_f]>=[e_f]', message='V is before E.').replace('assert_', 'assert')
f('e_f', M, 'E: one tag on two forms', val='date_ymd', ann=PAIR)
f('ml', M, 'Message in two languages: at least A', val='integer', ann=A(assert_='[ml]>=[a]', message={'default': 'Below A.', 'fr': 'Plus petit que A.'}).replace('assert_', 'assert'))
f('fixed', M, 'Any text: ARM (form Secret) must be 2', ann=A(assert_="[arm]='2'", message='Not for this person.', blockSave='hard').replace('assert_', 'assert'))
f('req', M, 'Needed when ARM (form Secret) is 2', ann='@UVREQUIRED=' + json.dumps({'when': "[arm]='2'", 'message': 'Needed in arm 2.', 'blockSave': 'hard'}))
f('html', M, 'Message with markup: never true', ann=A(assert_="[html]='never'", message='<img src=x onerror=window.uvHit=1> <b>bold</b> & "quotes" [a] {x}').replace('assert_', 'assert'))
f('guess', 't_other', 'Guess', val='integer')
f('v_f', 't_other', 'V: one tag on two forms', val='date_ymd', ann=PAIR)
f('arm', 't_secret', 'Arm', 'radio', '1, Placebo | 2, Treatment')
f('low', 't_secret', 'Low', val='integer')
f('secret', 't_secret', 'Secret', val='integer')
with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'dictionary_169.csv'), 'w', newline='', encoding='utf-8') as out:
    w = csv.writer(out); w.writerow(HEAD); w.writerows(rows)
print(len(rows), 'fields')
