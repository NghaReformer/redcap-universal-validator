"""The growth chart and table in Chromium: missing inputs, edges, phone, zoom, print, forced colours, screen reader text, a survey."""
from lib import *
from web import *
from rec import M, flush
R130 = {'forms': {'visit': '130', 'enrol': '130'}}
d = base('visit')
d['weight']['ann'] = tag(**{'return': RET, 'show': {'chart': {'bands': True}, 'table': True}})
d['length'] = F('visit', tag(reference='who-lhfa', show={'chart': {'y': 'z', 'lines': {'z': [-3, -2, 0, 2, 3]}}}), 'number_1dp', label='Length (cm)')
d['wc'] = F('visit', tag(show={'chart': {'lines': {'percentiles': [3, 15, 50, 85, 97]}, 'labels': {'title': '<img src=x onerror=alert(1)>Poids'}}, 'table': {'rows': 'curve', 'step': 30, 'span': [0, 365]}}), 'number_1dp', label='Weight again')
row = {'record_id': '1', 'sex': '1', 'dob': '10-01-2025', 'visit_date': '2026-01-10', 'weight': '9.6', 'length': '75', 'wc': '9.6'}
sv = {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10', 'weight': '9.6', 'length': '75', 'wc': '9.6'}
w2 = base('enrol', tag(**{'return': RET, 'show': {'chart': {'bands': True}, 'table': True}}))
o = run({'a': dict(dict=d, data={'1': {'351': sv}}, user='clerk', rights=R130, do=[{'op': 'page'}, {'op': 'survey'}]),
         'norights': dict(dict=w2, data={'1': {'351': sv}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '128'}}, do=[{'op': 'page'}, {'op': 'survey'}]),
         'other': dict(dict=w2, data={'1': {'351': sv}}, user='clerk', rights=R130, do=[{'op': 'page'}])}, 'chart')
print('page bytes', len(o['a'][0]['html']), 'no rights', len(o['norights'][0]['html']), 'inputs on another form', len(o['other'][0]['html']))
P = 'P1-P20'
desc = lambda pg, f: pg.evaluate(f'(() => {{ const s = document.querySelector("#{f}-tr svg"); return s ? s.querySelector("desc").textContent : null }})()')
mark = lambda pg, f: pg.evaluate(f'(() => {{ const s = document.querySelector("#{f}-tr svg"); if(!s) return null; const c = s.querySelector("circle"), a = s.querySelector("polygon"); return [c.getAttribute("visibility"), a.getAttribute("visibility"), c.getAttribute("cx"), c.getAttribute("cy")] }})()')
table = lambda pg, f: pg.evaluate(f'Array.from(document.querySelectorAll("#{f}-tr table tr")).map(r => Array.from(r.cells).map(c => c.textContent).join("|"))')
over = lambda pg: pg.evaluate('[document.documentElement.scrollWidth, document.documentElement.clientWidth]')
A = o['a'][0]['html']
with Web() as w:
    pg = w.open(doc(d, row, A)); pg.wait_for_timeout(200)
    t = desc(pg, 'weight'); M('text for a screen reader', P, 'page', 'title, source, sex, lines, this visit with its age, z-score and percentile', t, all(x in t for x in ('Weight-for-age', 'male', 'This visit: 9.6 kg at', 'z-score -0.04', 'percentile 48.3')), 'chart 1'); print(t)
    M('the chart is an image with a name', P, 'page', 'role img, aria-labelledby', None, pg.evaluate('(() => { const s = document.querySelector("#weight-tr svg"); return s.getAttribute("role") === "img" && !!document.getElementById(s.getAttribute("aria-labelledby")) })()'), 'chart 1')
    M('table of this visit', P, 'page', 'age, value, z, percentile', table(pg, 'weight'), '-0.04' in json.dumps(table(pg, 'weight')), 'chart 1'); print(table(pg, 'weight'), table(pg, 'wc')[:4])
    M('a label with HTML stays text', P, 'page', 'no image element, no alert', pg.dialogs, not pg.dialogs and pg.evaluate('document.querySelectorAll("#wc-tr img").length') == 0, 'chart 1')
    pg.locator('#weight-tr').screenshot(path=TMP + '/chart_desktop.png')
    for f, v, want in (('weight', '', 'No measurement'), ('weight', 'abc', 'not a number'), ('weight', '0', 'not above 0'), ('weight', '900', 'outside the chart'), ('weight', '0.1', 'This visit'), ('dob', '', 'not placed'), ('dob', '10-01-2', 'dates are complete'), ('dob', '10-01-2015', 'outside the reference'), ('dob', '11-01-2026', 'before the birth'), ('dob', '10-01-2026', 'This visit: ')):
        type_(pg, 'weight', '9.6'); type_(pg, 'dob', '10-01-2025'); type_(pg, f, v); pg.wait_for_timeout(60); t = desc(pg, 'weight')
        M(f'chart with {f} = {v!r}', P, 'page', want, [t[-160:], mark(pg, 'weight')], want in t, 'chart 2')
    type_(pg, 'dob', '10-01-2025'); pg.evaluate('(() => { document.querySelector("input[name=sex]").value = ""; document.querySelectorAll("input[name=sex___radio]").forEach(r => r.checked = false); document.querySelector("input[name=sex]").dispatchEvent(new Event("change", {bubbles: true})) })()'); pg.wait_for_timeout(700)
    t = pg.evaluate('document.querySelector("#weight-tr svg").textContent'); M('chart without a sex', P, 'page', 'says the curves show once the sex is entered, no curve drawn', [t[-120:], pg.evaluate('document.querySelectorAll("#weight-tr svg path").length')], 'once the sex is entered' in t and pg.evaluate('document.querySelectorAll("#weight-tr svg path").length') == 0, 'chart 2')
    pg.click('#opt-sex_2'); pg.wait_for_timeout(300); t = desc(pg, 'weight'); M('chart after the sex changes', P, 'page', 'female curves', t[:140], 'female' in t, 'chart 2')
    for nm, kw in {'phone 375': dict(width=375, height=700, device_scale_factor=2, is_mobile=True, has_touch=True), '200 % zoom (640 px)': dict(width=640, height=450, device_scale_factor=2), 'narrow 320': dict(width=320, height=700)}.items():
        g = w.open(doc(d, row, A), **kw); g.wait_for_timeout(200); s = over(g); q = g.evaluate('(() => { const r = document.querySelector("#weight-tr svg").getBoundingClientRect(), c = document.querySelector("#weight-tr td.data").getBoundingClientRect(); return [Math.round(r.width), Math.round(c.width), Math.round(r.left), Math.round(r.right)] })()')
        M('chart at ' + nm, P, 'page', 'no sideways scrolling', [s, q], s[0] <= s[1] + 1, 'chart 3'); print(nm, s, q); g.screenshot(path=TMP + '/chart_' + nm.split()[0] + '.png', full_page=True)
    g = w.open(doc(d, row, A)); g.emulate_media(media='print'); g.wait_for_timeout(150); g.screenshot(path=TMP + '/chart_print.png', full_page=True); M('print: chart visible', P, 'page', 'curves and marker present', mark(g, 'weight'), mark(g, 'weight')[0] == 'visible', 'chart_print.png')
    g = w.open(doc(d, row, A), color_scheme='dark', forced_colors='active'); g.wait_for_timeout(150); g.locator('#weight-tr').screenshot(path=TMP + '/chart_forced.png')
    g = w.open(doc(d, row, A, css='body{background:#1e1e1e;color:#eee}td.labelrc{background:#2b2b2b}'), color_scheme='dark'); g.wait_for_timeout(150); type_(g, 'weight', '6.6'); g.locator('#weight-tr').screenshot(path=TMP + '/chart_dark.png')
    col = g.evaluate('Array.from(document.querySelectorAll("#weight-tr details div, #weight-tr details table, #weight-tr details summary")).map(e => [e.tagName, getComputedStyle(e).color, e.textContent.slice(0, 30)])'); print(col)
    g = w.open(doc(d, row, o['a'][1]['html'], survey=True)); g.wait_for_timeout(150); op_ = g.evaluate('Array.from(document.querySelectorAll("details")).map(e => e.open)'); M('survey: chart box starts closed', 'P16', 'survey', 'closed', op_, op_ and not any(op_), 'chart 4')
    g.evaluate('document.querySelectorAll("details").forEach(e => e.open = true)'); t = desc(g, 'weight'); M('survey: chart of inputs on the page', 'P16', 'survey', 'this visit placed', t, 'z-score -0.04' in (t or ''), 'chart 4')
    for who, html_, p, sv_ in (('no right to the form of the inputs', o['norights'][0]['html'], 'P11', False), ('survey, inputs on another form', o['norights'][1]['html'], 'P16', True)):
        g = w.open(doc(w2, row, html_, survey=sv_)); g.wait_for_timeout(200); t = g.evaluate('document.getElementById("weight-tr").innerText'); src = g.content()
        M('chart: ' + who, p, 'survey' if sv_ else 'page', 'no sex, no date of birth, no curve', t[-300:], '2025-01-10' not in src and not any(x in t.lower() for x in (' male', 'female', '7.8', '11.9')), 'chart 5'); print(who, '=>', t)
    g = w.open(doc(w2, row, o['other'][0]['html'])); g.wait_for_timeout(200); t = desc(g, 'weight'); M('chart with the inputs on another form, right held', P, 'page', 'this visit placed', t, 'z-score -0.04' in t, 'chart 6')
    M('no script error', P, 'page', 'none', pg.console_, not [x for x in pg.console_ if 'error' in x.lower()], 'chart 7')
    flush('chart.py')
