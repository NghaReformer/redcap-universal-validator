"""Which part makes the page wider than a phone: the note, the chart, this visit's table, a table of reference values."""
from lib import *
from web import *
from rec import M, flush
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
row = {'record_id': '1', 'sex': '1', 'dob': '10-01-2025', 'visit_date': '2026-01-10', 'weight': '6.6'}
P = {'no tag': None, 'note only': tag(), 'chart': tag(show={'chart': True}), 'table of this visit, 4 columns': tag(show={'table': True}),
     'table of this visit, 7 columns': tag(show={'table': {'columns': ['age', 'value', 'z', 'percentile', 'range', 'valueAtPercentile:3', 'valueAtPercentile:97']}}),
     'table of reference values, 6 columns': tag(show={'chart': {'lines': {'percentiles': [3, 15, 50, 85, 97]}}, 'table': {'rows': 'curve', 'step': 30, 'span': [0, 365]}})}
C = {}
for k, a in P.items():
    d = base('visit', a or '@HIDDEN-PDF'); C[k] = dict(dict=d, data={'1': {'351': dict(row, dob='2025-01-10')}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'survey'}])
o = run(C, 'phone')
# REDCap shows a survey question on a phone with its label over its field
STACK = '@media (max-width:767px){#questiontable td{display:block;width:auto!important;box-sizing:border-box}}'
with Web() as w:
    for k in P:
        for nm, sv, css, width in (('data entry, 375 px', 0, '', 375), ('survey, 375 px, label over field', 1, STACK, 375), ('data entry, 1280 px at 200 % zoom', 0, '', 640)):
            g = w.open(doc(C[k]['dict'], row, o[k][sv].get('html') or '', survey=bool(sv), css=css) if P[k] else doc(C[k]['dict'], row, '<script>window.INSPIREUniversalValidator={}</script>', survey=bool(sv), css=css), width=width, height=700)
            g.evaluate('document.querySelectorAll("details").forEach(e => e.open = true)'); g.wait_for_timeout(250)
            s = g.evaluate('[document.documentElement.scrollWidth, document.documentElement.clientWidth]'); ok = s[0] <= s[1]
            M(f'{k}: {nm}', 'P16' if sv else 'P1-P20', 'survey' if sv else 'page', 'page not wider than the screen', s, ok, 'phone'); print(k, '|', nm, s, flush=True)
            if k != 'no tag' and not sv and width == 375: g.screenshot(path=TMP + f'/phone_{list(P).index(k)}.png', full_page=True)
    flush('phone.py')
