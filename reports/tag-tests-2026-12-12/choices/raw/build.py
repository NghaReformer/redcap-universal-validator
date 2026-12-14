"""Builds ../matrix.csv and ../perf.csv from the raw results of the test scripts. Run in this folder."""
import csv, os, re
H = ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence']
rows = list(csv.reader(open('matrix_php.csv', encoding='utf-8')))[1:]
rows += list(csv.reader(open('matrix_js.csv', encoding='utf-8')))
T, F, J = 'browser/rights_choices_js.cjs', 'tests/rights_choices_findings_php.php', 'browser/rights_choices_findings_js.cjs'
P = 'probe in real Chromium 151 before 23:20, no test file kept'
def add(case, person, surface, expected, actual, result, evidence): rows.append([case, person, surface, expected, actual, result, evidence])
A = 'all'
for c, p, s, e, a, r, v in [
    ('CHOICES-1 20 fields x 5,000 choices x 200 branches, any form, 512 MB', A, 'page', 'the page opens', 'out of memory, the page dies', 'fail', 'tests/rights_choices_memory_php.php'),
    ('CHOICES-1 10 fields of that size', A, 'page', 'the page opens', 'opens, 283 MB', 'pass', 'tests/rights_choices_memory_php.php'),
    ('CHOICES-2 lookups of the parent in one change, 500 filtered dropdowns', A, 'page', 'a fixed number', '500, one for each field', 'fail', 'tests/rights_choices_steps_js.cjs'),
    ('CHOICES-3 deferred filter says so on a staff form', 'P2 P8 P11 P12 P13 P15 P18 P20 without rights to the parent form', 'page', 'a notice', 'nothing', 'fail', F + ' A'),
    ('CHOICES-4 identical tag on another form is re-checked when the parent is saved', A, 'audit', 'a_other=2 logged', 'nothing logged', 'fail', F + ' D'),
    ('tag that differs in one key on another form is re-checked', A, 'audit', 'a_other=2 logged', 'a_other=2 logged', 'pass', F + ' D control'),
    ('CHOICES-5 condition with a code the parent does not have', 'P3', 'page', 'a set-up message', 'no message', 'fail', F + ' C'),
    ('CHOICES-5 condition with a label in place of the code', 'P3', 'page', 'a set-up message', 'no message', 'fail', F + ' C'),
    ('CHOICES-6 Back after parent and site were changed: the answer comes back', A, 'page', 'country 2, site 201', 'country 2, site blank, save sends blank', 'fail', J + ' G'),
    ('Back, seven other cases and a radio field', A, 'page', 'the answer comes back', 'the answer comes back', 'pass', J + ' G and ' + P),
    ('CHOICES-7 notice about the check after the save, cascade over another event', 'P11 P12 without rights', 'page', 'says it is checked after the save', 'says it is not checked after saving either', 'fail', F + ' B'),
    ('CHOICES-8 ticked box that is a Missing Data Code', A, 'page', 'left alone', 'flagged, save held', 'fail', J + ' I'),
    ('CHOICES-9 "show":[1.10]', 'P3', 'page', '1.10 or a set-up message', '1.1 is offered', 'fail', F + ' E'),
    ('CHOICES-10 the page gives the answer alone, not the condition beside it', 'P11 no access to t_secret', 'page', 'the answer alone', 'condition text beside the answer', 'fail', F + ' F'),
    ('CHOICES-11 checkbox message names the box and says untick', A, 'page', 'names it', '"pick one of the choices shown"', 'fail', J + ' L'),
    ('CHOICES-11 read-only field does not say pick', 'P11 read only, P14 locked', 'page', 'no instruction to pick', '"pick one of the choices shown"', 'fail', J + ' L'),
    ('CHOICES-12 focus after Space on a hidden ticked box', A, 'page', 'in the field', 'BODY', 'fail', J + ' J'),
    ('CHOICES-13 375 px, condition with long field names', A, 'page', 'at most 375 px wide', '409 px wide', 'fail', J + ' K'),
    ('odd codes 1, 01, 1.0, 1.5, -1, 0, a, A, "s 1", x_1, é1, <b>, 20 digits: dropdown, radio, checkbox', A, 'page', 'only the listed codes', 'only the listed codes', 'pass', P),
    ('five-level cascade: each level follows, a stale answer is kept, hard holds and names the field', A, 'page', 'as documented', 'as documented', 'pass', P),
    ('two true branches: conflict shown, every choice shown, save not held', A, 'page', 'as documented', 'as documented', 'pass', P),
    ('fallback tag without when', A, 'page', 'applies when no branch is true', 'applies', 'pass', P),
    ('text parent typed and Save pressed at once', A, 'save', 'held', 'held', 'pass', P),
    ('field hidden by branching, stale answer', A, 'save', 'not held, value sent', 'not held, value sent', 'pass', P),
    ('option added to the page by hand, Save', A, 'save', 'held', 'held', 'pass', P),
    ('radio and checkbox answer set by hand, no event, Save', A, 'save', 'held', 'held', 'pass', P),
    ('confirm: Cancel keeps the form, OK saves the hidden answer as it was', A, 'save', 'as documented', 'as documented', 'pass', P),
    ('beside @UVJUSTIFY: held without a reason, saved with one', A, 'save', 'as documented', 'as documented', 'pass', P),
    ('beside a @UVWRITEONCE lock: the save is not held for an answer nobody can change', A, 'save', 'not held', 'not held', 'pass', P),
    ('radio group with the arrow keys: hidden choices are skipped', A, 'page', 'skipped', 'skipped', 'pass', P),
    ('aria-invalid, aria-describedby and a live region on dropdown, radio, checkbox', A, 'page', 'present', 'present', 'pass', P),
    ('language switch reaches hidden options; message per language', A, 'page', 'translated', 'translated', 'pass', 'tests/mlm_dom_js.cjs, tests/mlm_messages_dom_js.cjs'),
    ('autocomplete with a modelled widget: released choices offered, a hidden label typed in full is taken out', A, 'page', 'as documented', 'as documented', 'pass', 'tests/choices_dom_js.cjs'),
    ('a wrong branch beside a fallback: the fallback is not applied in its place', 'P5', 'page', 'fallback left out, message shown', 'fallback left out, message shown', 'pass', 'probe with the PHP stubs'),
    ('the scan finds the choice CHOICES-4 leaves out', 'P17', 'scan', 'a_other listed', 'a_other listed', 'pass', 'probe with the PHP stubs'),
    ('set-up errors: wrong types, unknown or double codes, show and hide, hide all, matrix, yes/no, true/false, sql, text, calc, slider, file, notes', 'P3', 'page', 'a message that names the fix', 'a message for each', 'pass', 'probe with the PHP stubs, tests/choices_php.php'),
]: add(c, p, s, e, a, r, v)
W = 'test browsers stay closed until the coordinator opens them again'
for c, p, s in [('page checks above once more after a restart, one browser at a time', A, 'page'), ('timings of page and server on a quiet computer', A, 'page')]:
    add(c, p, s, '', 'not run: ' + W, 'not-run', '')
V = 'live, pid 172, REDCap 17.0.6, module 2.6.2, 2026-12-13'
for c, e, a, r in [
    ('autocomplete dropdown: typing, arrow key, Enter', 'allowed choices only', 'allowed choices only', 'pass'),
    ('autocomplete dropdown: a hidden label typed in full', 'not accepted', "REDCap's own Invalid value dialog", 'pass'),
    ('hidden saved answer: kept, message, hard holds the save', 'as documented', 'as documented', 'pass'),
    ('@NONEOFTHEABOVE, @MAXCHOICE, @RANDOMORDER, @HIDECHOICE, @READONLY, @DEFAULT beside the tag', 'both tags work', 'both tags work', 'pass'),
    ('embedded fields, horizontal and vertical radio, checkbox in real markup', 'filtered', 'filtered', 'pass'),
    ('matrix field', 'refused with a message', 'refused with a message', 'pass'),
    ('CHOICES-5 condition with a label in place of the code', 'a set-up message', 'no message', 'fail'),
    ('CHOICES-6 Back after parent and fields were changed', 'country 2, region 201, site s04', 'country 2, region and site blank', 'fail'),
    ('CHOICES-14 @SHOWCHOICE 1,2 and a rule that shows 3,4', 'a set-up message', 'no choice offered, no message', 'fail')]:
    add(c, 'P1', 'live page', e, a, r, V)
L = 'not run live'
for c, p, s in [
    ('every rights check on chpr-redcap.org', 'P2 to P9, P11 to P15', 'page'), ('record in another group', 'P10', 'page'),
    ('public survey link, save and return, enhanced choices', 'P16', 'survey'), ('Data Import Tool and the validation scan page', 'P17', 'import'),
    ('e-signed form, draft changes in production', 'P14 P19', 'page'), ('survey queue, participant link', 'P16', 'survey'), ('mobile app sync', 'P17', 'import')]:
    add(c, p, s, '', L, 'not-run', '')
extra = 'matrix_more.csv'
if os.path.exists(extra): rows += [r for r in csv.reader(open(extra, encoding='utf-8')) if r]
with open('../matrix.csv', 'w', encoding='utf-8', newline='') as f:
    w = csv.writer(f); w.writerow(H); w.writerows(rows)
# perf
out = []
for r in csv.reader(open('perf_js3.csv', encoding='utf-8')):
    if len(r) == 6: out.append([r[0] + ' [busy computer, to be repeated]'] + r[1:])
num = lambda s: s.replace(',', '')
for line in open('perf_php.out', encoding='utf-8'):
    m = re.match(r'(.+?) \| page ([\d.]+) p95 ([\d.]+) ms \| save ([\d.]+) p95 ([\d.]+) ms \| html (\d+) KB.*mem (\d+) MB', line)
    if m:
        out.append(['server: page hook [busy computer, to be repeated]', m[1], m[2], m[3], '', int(m[6]) * 1024])
        out.append(['server: save hook [busy computer, to be repeated]', m[1], m[4], m[5], '', ''])
for size, mb in [('1 x 5000 x 200', 43), ('5 x 5000 x 200', 150), ('10 x 5000 x 200', 283), ('20 x 5000 x 200', 'over 512, the page dies')]:
    out.append(['server: peak memory in MB of a page without a filtered field: ' + str(mb), size + ' (fields x choices x branches)', '', '', '', mb * 1048576 if isinstance(mb, int) else ''])
for n, c, k, m in [(50, 150, 50, 2000), (100, 300, 100, 4000), (200, 600, 200, 8000), (500, 1500, 500, 20000)]:
    out.append([f'engine: one parent change, steps: {c} lookups by name, {k} of them after the page changed, {m} options moved', f'{n} dropdown x 20 choices x 2 branches, one parent', '', '', '', ''])
for nf in (1, 50, 500):
    for what in ('page', 'save'):
        out.append([f'server: {what}, record reads (REDCap::getData), one record read whatever the project holds', f'{nf} filtered fields, 1 and 1,000 records', '', '', 1, ''])
with open('../perf.csv', 'w', encoding='utf-8', newline='') as f:
    w = csv.writer(f); w.writerow(['what', 'size', 'ms_median', 'ms_p95', 'queries', 'bytes']); w.writerows(out)
from collections import Counter
print(len(rows), Counter(r[5] for r in rows), len(out), 'perf rows')
bad = [r for r in rows if len(r) != 7]; print('rows with a wrong number of columns:', len(bad))
need = {f'P{i}' for i in range(1, 21)}; have = set()
for r in rows:
    for x in re.findall(r'P(\d+)', r[1]): have.add('P' + x)
print('persons without a row:', sorted(need - have))
