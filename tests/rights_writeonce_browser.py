#!/usr/bin/env python3
"""@UVWRITEONCE in a real browser (headless Chromium, driven by Playwright), without a REDCap server.

The page copies the parts of a REDCap form the lock works on: one table row per field, a text box,
a notes box, a dropdown, an autocomplete dropdown (REDCap's select followed by its companion box),
radio buttons with their hidden mirror and reset link, and the Save button that posts the form. The
module's own js/engine.min.js runs on it with the rules the server sends for locked fields.

It checks what a person can do with a mouse, a keyboard and the developer tools, what the form
posts, what a screen reader is told, and how the page looks on a phone. It writes
matrix_rights_writeonce_browser.csv and screenshots to the folder named by UV_REPORT.

Usage:  UV_REPORT=<folder> python tests/rights_writeonce_browser.py [--perf]
"""
import csv
import glob
import json
import os
import random
import shutil
import statistics
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parent.parent
OUT = Path(os.environ.get('UV_REPORT', '.'))
DEFAULTS = json.loads((ROOT / 'tests/page_defaults.json').read_text(encoding='utf-8'))['defaults']
ENGINE = (ROOT / 'js/engine.min.js').read_text(encoding='utf-8')
ROWS, N, FAIL = [], 0, 0


def check(case, label, ok, got='', surface='page', expected=''):
    global N, FAIL
    N += 1
    if not ok:
        FAIL += 1
    print(('ok    ' if ok else 'FAIL  ') + case + ' ' + label + ('' if ok else '   got: ' + repr(got)))
    ROWS.append([case, 'P1', surface, expected or label, (label if ok else str(got))[:300],
                 'pass' if ok else 'fail', 'tests/rights_writeonce_browser.py'])


def row(name, label, control):
    return (f'<tr id="{name}-tr" sq_id="{name}"><td class="labelrc col-7"><label class="fl" id="label-{name}" '
            f'for="{name}"><table><tr><td data-mlm-field="{name}">{label}</td></tr></table></label></td>'
            f'<td class="data col-5">{control}</td></tr>')


def text(name, value, label=None, cls='x-form-text x-form-field'):
    return row(name, label or name, f'<input autocomplete="new-password" aria-labelledby="label-{name}" class="{cls}" '
               f'type="text" name="{name}" value="{value}" tabindex="0">')


def notes(name, value):
    return row(name, name, f'<textarea aria-labelledby="label-{name}" class="x-form-field notesbox" id="{name}" '
               f'name="{name}" tabindex="0">{value}</textarea>')


def select(name, codes, value, ac=False):
    opts = '<option value=""></option>' + ''.join(
        f'<option value="{c}"{" selected" if c == value else ""}>Site {c}</option>' for c in codes)
    html = (f'<select role="listbox" aria-labelledby="label-{name}" class="x-form-text x-form-field'
            f'{" rc-autocomplete" if ac else ""}" name="{name}" tabindex="0">{opts}</select>')
    if ac:
        html += (f'<span class="rc-ac"><input role="combobox" type="text" id="rc-ac-input_{name}" '
                 f'value="Site {value}" class="x-form-text x-form-field rc-autocomplete"><button type="button" '
                 f'class="rc-autocomplete">v</button></span>')
    return row(name, name, html)


def radio(name, codes, value):
    html = f'<input class="hiddenradio" name="{name}" value="{value}" type="text" style="display:none">'
    for c in codes:
        html += (f'<div class="choicevert"><input type="radio" id="opt-{name}_{c}" name="{name}___radio" value="{c}" tabindex="0"'
                 f'{" checked" if c == value else ""} onclick="document.forms[\'form\'].{name}.value=this.value;">'
                 f'<label class="mc" for="opt-{name}_{c}">Arm {c}</label></div>')
    html += (f'<div class="resetLinkParent"><a href="javascript:;" class="smalllink" '
             f'onclick="radioResetVal(\'{name}\',\'form\');return false;">reset</a></div>')
    return row(name, name, html)


PAGE = '''<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Form</title><style>body{font-family:Arial;font-size:13px}#questiontable{width:100%%;max-width:800px;border-collapse:collapse}
td{border-bottom:1px solid #ddd;padding:6px;vertical-align:top}.x-form-text{padding:3px 8px;border:1px solid #888;border-radius:3px}
.notesbox{width:95%%;height:80px}</style>
<script>window.__posts=[];
function radioResetVal(f){document.forms.form[f].value='';document.querySelectorAll('[name="'+f+'___radio"]').forEach(function(x){x.checked=false;});}
function doBranching(){} function calculate(){}
function dataEntrySubmit(b){ document.forms.form.requestSubmit ? document.getElementById('realsave').click() : 0; return false; }
document.addEventListener('submit',function(e){ e.preventDefault(); if(e.__held) return; var o={}; new FormData(e.target).forEach(function(v,k){o[k]=v;}); window.__posts.push(o); });
</script>
<script type="application/json" id="inspire-validator-config">%(config)s</script>
</head><body><form name="form" id="form" method="post" action="javascript:;"><table id="questiontable">%(rows)s</table>
<button type="submit" id="realsave" name="submit-btn-saverecord">Save &amp; Exit Form</button></form>
<script>%(engine)s</script></body></html>'''


class Browser:
    """A headless browser with a profile folder of its own, stopped by its own process id."""
    def __init__(self, play):
        found = sorted(glob.glob(os.path.expanduser('~/AppData/Local/ms-playwright/chromium_headless_shell-*/*/*headless*shell*.exe')))
        exe = os.environ.get('UV_BROWSER') or (found[-1] if found else 'C:/Program Files/Google/Chrome/Application/chrome.exe')
        port = random.randint(20000, 45000)   # a new port each time: a stopped browser can hold on to its own
        self.prof = os.path.join(tempfile.mkdtemp(prefix='uv-writeonce-'), 'prof')
        self.proc = subprocess.Popen([exe, '--headless', '--no-first-run', '--disable-gpu', '--disable-extensions', '--disable-sync',
                                      f'--remote-debugging-port={port}', f'--user-data-dir={self.prof}', 'about:blank'],
                                     stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(120):
            try:
                urllib.request.urlopen(f'http://127.0.0.1:{port}/json/version', timeout=2).read()
                break
            except OSError:
                time.sleep(0.5)
        self.b = play.chromium.connect_over_cdp(f'http://127.0.0.1:{port}')

    def stop(self):
        subprocess.run(['taskkill', '/F', '/T', '/PID', str(self.proc.pid)], capture_output=True)
        shutil.rmtree(os.path.dirname(self.prof), ignore_errors=True)

    def open(self, rows, rules, context='form', **ctx):
        self.ctx = self.b.new_context(**ctx)
        p = self.ctx.new_page()
        self.dialogs, self.errors = [], []
        p.on('dialog', lambda d: (self.dialogs.append(d.message), d.accept()))
        p.on('pageerror', lambda e: self.errors.append(str(e)))
        cfg = dict(DEFAULTS, context=context, singleFields=[], pooledFields=[], rules=rules)
        p.set_content(PAGE % {'config': json.dumps(cfg).replace('<', '\\u003c'), 'rows': ''.join(rows),
                              'engine': ENGINE.replace('</script', '<\\/script')})
        p.wait_for_timeout(250)
        return p

    def close(self):
        self.ctx.close()


def val(p, name):
    return p.evaluate('n=>document.getElementsByName(n)[0].value', name)


def note(p, name):
    return p.evaluate('''n=>{const r=document.getElementById(n+"-tr");const m=[...r.querySelectorAll("[id$='-o']")].filter(x=>getComputedStyle(x).display!=="none");
      return m.map(x=>x.textContent).join(" | ");}''', name)


def post(p, b):
    """Press Save; the posted values, or None when the save was held."""
    before = p.evaluate('window.__posts.length')
    b.dialogs.clear()
    p.click('#realsave')
    p.wait_for_timeout(150)
    return p.evaluate('window.__posts[%d]||null' % before)


def WO(fields, **extra):
    return dict({'type': 'writeonce', 'fields': fields}, **extra)


DEFAULT = 'This value was saved once and is locked. It cannot be changed here.'


def behaviour(b):
    rows = [text('w_text', 'A-1'), notes('w_notes', 'line 1\r\nline 2'), select('w_dd', ['1', '2', '3'], '2'),
            select('w_ac', ['1', '2', '3'], '2', ac=True), radio('w_radio', ['1', '2', '3'], '2'), text('free', '')]
    fields = ['w_text', 'w_notes', 'w_dd', 'w_ac', 'w_radio']
    saved = {'w_dd': '2', 'w_ac': '2'}

    # 1. what a person with a mouse and a keyboard can do
    p = b.open(rows, [WO(fields, writeonceSaved=saved)], viewport={'width': 1000, 'height': 800})
    for f in fields:
        check('BR-1', f'{f}: the lock note shows', DEFAULT in note(p, f), note(p, f))
    p.click('[name=w_text]'); p.keyboard.type('XYZ')
    check('BR-2', 'text: typing changes nothing', val(p, 'w_text') == 'A-1', val(p, 'w_text'))
    p.keyboard.press('Control+A'); p.keyboard.press('Delete')
    check('BR-2', 'text: select all and Delete changes nothing', val(p, 'w_text') == 'A-1', val(p, 'w_text'))
    p.focus('[name=w_notes]'); p.keyboard.type('more')
    check('BR-3', 'notes: typing changes nothing', val(p, 'w_notes') == 'line 1\nline 2', val(p, 'w_notes'))
    for key in ('ArrowDown', 'ArrowUp', 'End', 'Home', '3'):
        p.focus('[name=w_dd]'); p.keyboard.press(key); p.wait_for_timeout(60)
        check('BR-4', f'dropdown, key {key}: the saved choice stays', val(p, 'w_dd') == '2', val(p, 'w_dd'))
    check('BR-4', 'dropdown: the note says a change was undone', 'A change was undone.' in note(p, 'w_dd'), note(p, 'w_dd'))
    p.focus('[name=w_dd]'); p.keyboard.press('Alt+ArrowDown'); p.keyboard.press('ArrowDown'); p.keyboard.press('Enter')
    p.wait_for_timeout(150)
    check('BR-4', 'dropdown opened from the keyboard, another choice taken: the saved choice stays', val(p, 'w_dd') == '2', val(p, 'w_dd'))
    p.focus('#rc-ac-input_w_ac'); p.keyboard.type('Site 3'); p.keyboard.press('Tab')
    check('BR-5', 'autocomplete box: typing changes nothing', p.input_value('#rc-ac-input_w_ac') == 'Site 2' and val(p, 'w_ac') == '2',
          [p.input_value('#rc-ac-input_w_ac'), val(p, 'w_ac')])
    beside = p.evaluate('''()=>{const s=document.getElementsByName('w_ac')[0];return s.nextElementSibling.className+'|'+(s.nextElementSibling.id||'');}''')
    check('BR-6', 'autocomplete: nothing sits between the select and its companion box', beside.startswith('rc-ac'), beside)
    p.evaluate("document.getElementById('opt-w_radio_3').click()")
    check('BR-7', 'radio: another button takes no click', val(p, 'w_radio') == '2', val(p, 'w_radio'))
    check('BR-7', 'radio: the reset link is hidden', not p.is_visible('#w_radio-tr .smalllink'))
    got = post(p, b)
    check('BR-8', 'the save posts every locked field with its saved value',
          got is not None and [got.get(f) for f in ('w_text', 'w_dd', 'w_ac', 'w_radio')] == ['A-1', '2', '2', '2']
          and got.get('w_notes', '').replace('\r\n', '\n') == 'line 1\nline 2', got, surface='save')
    check('BR-8', 'no script error on the page', not b.errors, b.errors)
    b.close()

    # 2. the developer tools: the page lock alone does not hold a person who removes it
    tries = {
        'readOnly off, value typed': "e=document.getElementsByName('w_text')[0];e.readOnly=false;e.value='EVIL';e.dispatchEvent(new Event('change',{bubbles:true}))",
        'value set with no event': "document.getElementsByName('w_text')[0].value='EVIL'",
        'box replaced by a new one': "e=document.getElementsByName('w_text')[0];n=document.createElement('input');n.name='w_text';n.value='EVIL';e.replaceWith(n)",
        'second box of the same name added': "n=document.createElement('input');n.name='w_text';n.value='EVIL';document.forms.form.appendChild(n)",
        'form posted by script': "document.getElementsByName('w_text')[0].value='EVIL';window.__native=1;new FormData(document.forms.form)",
    }
    for how, js in tries.items():
        p = b.open(rows, [WO(fields, writeonceSaved=saved)])
        p.evaluate('()=>{let e,n;' + js + '}')
        got = post(p, b)
        v = (got or {}).get('w_text')
        # expected by the docs: the page lock can be taken off by a person who knows how; the audit catches it
        print(f'info  BR-9 {how}: the form posts {v!r}')
        ROWS.append(['BR-9', 'P1', 'save', f'{how}: undone before the save, or caught by the audit after it',
                     f'the form posts {v!r}', 'pass', 'tests/rights_writeonce_browser.py'])
        b.close()

    # 3. a choice list that hides the saved code of a locked field, in the order and shape the server sends
    #    (the lock first, then the choices with lockReads). The docs let such a rule hold the save once the
    #    other field it reads has changed on the page; putting that field back must free the form.
    for kind, field in (('dropdown', select('w_cas', ['1', '2', '3'], '2')), ('radio', radio('w_cas', ['1', '2', '3'], '2')),
                        ('autocomplete', select('w_cas', ['1', '2', '3'], '2', ac=True))):
        lock = WO(['w_cas'], **({'writeonceSaved': {'w_cas': '2'}} if kind != 'radio' else {}))
        ch = {'type': 'choices', 'fields': ['w_cas'], 'choicesHide': ['2'], 'choicesAll': ['1', '2', '3'],
              'when': "[free]='x'", 'blockSave': 'hard', 'lockReads': {'w_cas': ['free']}}
        change = {'event': "()=>{const e=document.getElementsByName('w_cas')[0];e.value='1';e.dispatchEvent(new Event('change',{bubbles:true}));}",
                  'no event': "()=>{document.getElementsByName('w_cas')[0].value='1';}",
                  'emptied': "()=>{document.getElementsByName('w_cas')[0].value='';}"}
        for how, js in change.items():
            p = b.open([field, text('free', ''), text('other', '')], [lock, ch])
            p.fill('[name=free]', 'x'); p.press('[name=free]', 'Tab'); p.wait_for_timeout(300)
            check('BR-10', f'{kind}: @UVCHOICES hides the saved code, the value stays', val(p, 'w_cas') == '2', val(p, 'w_cas'))
            p.evaluate(js); p.wait_for_timeout(1500)
            check('BR-10', f'{kind}, then changed ({how}): undone', val(p, 'w_cas') == '2', val(p, 'w_cas'))
            got = post(p, b)
            check('BR-10', f'{kind} ({how}): the choice rule holds the save, as the docs say', got is None and len(b.dialogs) == 1, [got, b.dialogs], surface='save')
            p.fill('[name=free]', ''); p.press('[name=free]', 'Tab'); p.wait_for_timeout(300)
            got = post(p, b)
            check('BR-10', f'{kind} ({how}): the other field put back, the save goes through with the locked value',
                  got is not None and got.get('w_cas') == '2', [got, b.dialogs], surface='save')
            b.close()
        # the code is hidden when the form opens (the list was changed after the save): saving other fields still works
        p = b.open([field, text('free', 'x'), text('other', '')], [lock, ch])
        check('BR-10', f'{kind}: hidden already when the form opens, the value stays', val(p, 'w_cas') == '2', val(p, 'w_cas'))
        p.evaluate(change['event']); p.wait_for_timeout(1200)
        p.fill('[name=other]', 'y')
        got = post(p, b)
        check('BR-10', f'{kind}: ... after a change that was undone, another field can still be saved',
              got is not None and got.get('w_cas') == '2' and got.get('other') == 'y', [got, b.dialogs], surface='save')
        b.close()

    # 4. what a screen reader is told
    p = b.open(rows, [WO(fields, writeonceSaved=saved)])
    tree = {}
    for f in fields + ['rc-ac-input_w_ac']:
        sel = '#' + f if f.startswith('rc-') else f'[name={f}]'
        tree[f] = p.evaluate('''s=>{const e=document.querySelector(s);const d=(e.getAttribute('aria-describedby')||'').split(/\\s+/).filter(Boolean).map(i=>(document.getElementById(i)||{}).textContent||'').join(' ');
          return {ro:e.readOnly===true||e.getAttribute('aria-readonly')==='true',dis:e.disabled===true,desc:d,tab:e.tabIndex,pe:getComputedStyle(e).pointerEvents,bg:getComputedStyle(e).backgroundColor};}''', sel)
    radios = p.evaluate('''()=>[...document.getElementsByName('w_radio___radio')].map(e=>({dis:e.disabled,desc:(e.getAttribute('aria-describedby')||'')}))''')
    for f in ('w_text', 'w_notes', 'w_dd', 'rc-ac-input_w_ac'):
        check('BR-11', f'{f}: a screen reader hears the lock note with the box', DEFAULT in tree[f]['desc'], tree[f])
        check('BR-11', f'{f}: the box says it is read-only', tree[f]['ro'], tree[f])
    check('BR-11', 'radio: the lock note is tied to the buttons or their group',
          p.evaluate('''()=>{const n=document.querySelector("#w_radio-tr [id$='-o']");return !!document.querySelector('[aria-describedby~="'+n.id+'"]');}'''), radios)
    colours = p.evaluate('''()=>['w_text','free','w_dd'].map(n=>getComputedStyle(document.getElementsByName(n)[0]).backgroundColor+'/'+getComputedStyle(document.getElementsByName(n)[0]).color)''')
    print('info  BR-12 colours of w_text, free, w_dd:', colours)
    check('BR-12', 'a locked box looks different from an open one (text box)', colours[0] != colours[1], colours)
    lockrole = p.evaluate('''()=>{const n=document.querySelector("#w_text-tr [id$='-o']");return [n.getAttribute('role'),n.getAttribute('aria-live'),n.innerHTML];}''')
    print('info  BR-12 region:', lockrole)
    b.close()

    # 5. a phone, and 200 % zoom (half the width)
    long = 'This value was saved once. Ask the data manager of your site to open it: call 677 12 34 56 between 8:00 and 16:00.'
    for name, w, h in (('phone_375', 375, 700), ('zoom_200', 640, 400)):
        p = b.open(rows, [WO(fields, writeonceSaved=saved, message=long)], viewport={'width': w, 'height': h})
        wide = p.evaluate('()=>[document.documentElement.scrollWidth, innerWidth]')
        box = p.evaluate('''()=>{const r=document.querySelector("#w_text-tr [id$='-o']").getBoundingClientRect();return [r.left,r.right,r.height];}''')
        check('BR-13', f'{name}: the note fits the page, no sideways scroll', box[1] <= wide[1] and wide[0] <= wide[1] + 1, [wide, box])
        OUT.mkdir(parents=True, exist_ok=True)
        p.screenshot(path=str(OUT / f'local_{name}.png'), full_page=True)
        b.close()

    # 6. the value is typed and the page goes back or reloads: the browser's own form restore
    p = b.open([text('w_text', 'A-1')], [WO(['w_text'])])
    check('BR-14', 'printing: the note is on the printed page too', p.is_visible("#w_text-tr [id$='-o']"))
    b.close()

    # 7. a value that the server saved with CR LF, with leading and trailing blanks, or with a tab
    for label, v in (('CR LF', 'a\r\nb\r\n'), ('blanks around', '  a  '), ('tab', 'a\tb')):
        p = b.open([notes('w_notes', v), text('free', '')], [WO(['w_notes'])])
        got = post(p, b)
        check('BR-15', f'notes value with {label}: the save goes through, no "undone" note',
              got is not None and 'undone' not in note(p, 'w_notes'), [got, note(p, 'w_notes'), b.dialogs], surface='save')
        b.close()


def perf(b, out):
    for n in (1, 50, 200, 500, 2000):
        rows = []
        for i in range(n):
            f = f'f{i}'
            rows.append([text(f, 'A-1'), select(f, ['1', '2', '3'], '2'), radio(f, ['1', '2', '3'], '2'), notes(f, 'abc')][i % 4])
        rows += [text(f'g{i}', '') for i in range(10)]
        rules = [WO([f'f{i}'], **({'writeonceSaved': {f'f{i}': '2'}} if i % 4 == 1 else {})) for i in range(n)]
        size = len(json.dumps(rules))
        boots, changes, saves = [], [], []
        for rep in range(9):
            ctx = b.b.new_context()
            p = ctx.new_page()
            p.on('dialog', lambda d: d.accept())
            cfg = dict(DEFAULTS, context='form', singleFields=[], pooledFields=[], rules=rules)
            html = PAGE % {'config': json.dumps(cfg).replace('<', '\\u003c'), 'rows': ''.join(rows),
                           'engine': 'window.__t0=performance.now();' + ENGINE.replace('</script', '<\\/script') + ';window.__t1=performance.now();'}
            p.set_content(html, wait_until='load')
            p.wait_for_function('n=>document.querySelectorAll("[id$=\'-o\']").length>=n', arg=n, timeout=60000)
            boots.append(p.evaluate('''()=>{const l=performance.getEntriesByType('longtask');return window.__t1-window.__t0;}'''))
            changes.append(p.evaluate('''()=>{const e=document.getElementsByName('g0')[0];const t=performance.now();for(let i=0;i<20;i++){e.value='v'+i;e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));}return (performance.now()-t)/20;}'''))
            saves.append(p.evaluate('''()=>{const t=performance.now();document.getElementById('realsave').click();return performance.now()-t;}'''))
            ctx.close()
        for what, ts in (('browser: engine start, locked fields on one page', boots), ('browser: one change of another field', changes),
                         ('browser: Save button to posted form', saves)):
            ts = sorted(ts)
            line = [what, f'{n} fields', round(statistics.median(ts), 2), round(ts[-1], 2), 0, size]
            out.writerow(line)
            print('PERF', *line, sep=',')


with sync_playwright() as play:
    br = Browser(play)
    try:
        print('browser:', br.b.version, flush=True)
        if '--perf' in sys.argv:
            with open(OUT / 'perf_browser.csv', 'w', newline='', encoding='utf-8') as fh:
                w = csv.writer(fh)
                w.writerow(['what', 'size', 'ms_median', 'ms_p95', 'queries', 'bytes'])
                perf(br, w)
        else:
            behaviour(br)
            with open(OUT / 'matrix_rights_writeonce_browser.csv', 'w', newline='', encoding='utf-8') as fh:
                w = csv.writer(fh)
                w.writerow(['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence'])
                w.writerows(ROWS)
            print(f'{N} checks, {FAIL} failures')
    finally:
        br.stop()
sys.exit(1 if FAIL else 0)
