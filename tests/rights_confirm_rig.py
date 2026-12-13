"""rights_confirm_rig.py - a REDCap-like page in a real Chromium, with the module's
real page configuration (built by tests/rights_confirm_php.php --page) and the
engine a page loads (js/engine.min.js). Used by the rights_confirm_*.py suites.

Needs: python package playwright with its Chromium, and php on PATH.
"""
import html
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
ENGINE = os.environ.get('UV_ENGINE', 'js/engine.min.js')
BASE = 'http://localhost/redcap/DataEntry/index.php'


def config(spec):
    """The page configuration the module prints for this spec, and how long it took."""
    fd, name = tempfile.mkstemp(suffix='.json')
    os.close(fd)
    Path(name).write_text(json.dumps(spec), encoding='utf-8')
    try:
        out = subprocess.run(['php', str(ROOT / 'tests/rights_confirm_php.php'), '--page', name],
                             capture_output=True, text=True, encoding='utf-8')
        if out.returncode:
            raise SystemExit(out.stdout + out.stderr)
        return json.loads(out.stdout)
    finally:
        os.unlink(name)


def pipe(text, values):
    """Live piping as REDCap 17 draws it: a span the page rewrites as the field changes."""
    def one(m):
        f, opt = m.group(1), m.group(2) or ''
        v = html.escape(str(values.get(f, '') or '______'))
        return f'<span class="piping_receiver piperec-351-{f}{"-" + opt[1:] if opt else ""}">{v}</span>'
    return re.sub(r'\[([a-z][a-z0-9_]*)(:[a-z]+)?\]', one, html.escape(text, quote=False))


def field_row(name, x, values, readonly):
    v = html.escape(str(values.get(name, '') or ''), quote=True)
    ann, t = x.get('ann', ''), x.get('type', 'text')
    lab = pipe(x.get('label', name), values)
    dis = ' disabled' if readonly else ''
    note = f'<div class="note" id="note-{name}">{pipe(x["note"], values)}</div>' if x.get('note') else ''
    hide = ' style="display:none"' if re.search(r'@HIDDEN(?![\w-])', ann) else ''
    if t == 'descriptive':
        return f'<tr id="{name}-tr" sq_id="{name}"{hide}><td class="labelrc col-12" colspan="2">{lab}</td></tr>'
    if t == 'yesno':
        box = f'<input type="text" name="{name}" value="{v}" style="display:none" class="hiddenradio">'
        for code, word in (('1', 'Yes'), ('0', 'No')):
            c = ' checked' if v == code else ''
            box += (f'<div class="frmrd"><label><input type="radio" name="{name}___radio" id="opt-{name}_{code}" value="{code}"{c}{dis} '
                    f'onclick="document.forms.form[\'{name}\'].value=this.value;jQ(document.forms.form[\'{name}\']);doBranching(\'{name}\')"> {word}</label></div>')
    elif t == 'notes':
        box = f'<textarea name="{name}" aria-labelledby="label-{name}" class="x-form-field notesbox"{dis}>{v}</textarea>'
    else:
        ty = 'password' if '@PASSWORDMASK' in ann else 'text'
        ro = ' readonly' if t == 'calc' or '@CALCTEXT' in ann or '@READONLY' in ann else ''
        box = (f'<input aria-labelledby="label-{name}" class="x-form-text x-form-field" type="{ty}" name="{name}" id="{x.get("id", "")}" '
               f'value="{v}" tabindex="0"{ro}{dis}>').replace(' id=""', '')
    return (f'<tr id="{name}-tr" sq_id="{name}"{hide}><td class="labelrc col-7"><label class="fl" id="label-{name}">{lab}</label></td>'
            f'<td class="data col-5">{box}{note}</td></tr>')


SCRIPT = """
window.__saves=[]; window.__alerts=[]; window.__confirms=[]; window.__answer=false;
window.alert=function(m){window.__alerts.push(m)}; window.confirm=function(m){window.__confirms.push(m);return window.__answer};
function jQ(el){ el.dispatchEvent(new Event('change',{bubbles:true})); }
function dataEntrySubmit(ob){ var o={}; new FormData(document.getElementById('form')).forEach(function(v,k){o[k]=v}); window.__saves.push({by:typeof ob==='string'?ob:(ob&&ob.name),v:o}); return false; }
var BR=__BRANCHING__;
function doBranching(){ for(var f in BR){ var m=/^\\[([a-z0-9_]+)\\]\\s*=\\s*'([^']*)'$/.exec(BR[f]); if(!m) continue;
  var e=document.getElementsByName(m[1])[0], tr=document.getElementById(f+'-tr'); if(tr) tr.style.display=(e&&e.value===m[2])?'':'none'; } }
/* REDCap's live piping, calc and @CALCTEXT, worked out as a value changes */
var CALC=__CALC__;
function redraw(name){ var e=document.getElementsByName(name)[0]; if(!e) return;
  document.querySelectorAll('.piping_receiver').forEach(function(s){ if(new RegExp('(^| )piperec-351-'+name+'(-[a-z]+)?( |$)').test(s.className)) s.textContent=e.value||'______'; });
  for(var c in CALC){ if(CALC[c].indexOf('['+name+']')>=0){ var b=document.getElementsByName(c)[0]; if(b&&b.value!==e.value){ b.value=e.value; } redraw(c);} } }
document.addEventListener('change',function(e){ if(e.target&&e.target.name) redraw(e.target.name); });
document.addEventListener('keydown',function(e){ if(e.key==='Enter'&&e.target.tagName==='INPUT'&&e.target.type==='text'){ e.preventDefault(); e.target.blur(); dataEntrySubmit(document.getElementsByName('submit-btn-saverecord')[0]); } });
"""


def page_html(spec, cfg):
    dd, values = spec['dd'], spec.get('values', {})
    here = {k: x for k, x in dd.items() if x.get('form', 't_main') == spec.get('form', 't_main')}
    rows = ''.join((f'<tr class="header"><td class="header" colspan="2">{html.escape(x["section"])}</td></tr>' if x.get('section') else '')
                   + field_row(k, x, values, spec.get('readonly')) for k, x in here.items())
    br = {k: x['branching'] for k, x in here.items() if x.get('branching')}
    calc = {k: x.get('calc') or x.get('ann', '') for k, x in here.items() if x.get('type') == 'calc' or '@CALCTEXT' in x.get('ann', '')}
    js = SCRIPT.replace('__BRANCHING__', json.dumps(br)).replace('__CALC__', json.dumps(calc))
    survey = spec.get('context') == 'survey'
    saves = '' if spec.get('readonly') else (
        '<button type="button" name="submit-btn-saverecord" onclick="dataEntrySubmit(this);return false;">'
        + ('Submit' if survey else 'Save &amp; Exit Form') + '</button> '
        + ('<button type="button" name="submit-btn-saveprevpage" onclick="dataEntrySubmit(this);return false;">Previous Page</button>' if survey else
           '<button type="button" name="submit-btn-savecontinue" onclick="dataEntrySubmit(this);return false;">Save &amp; Stay</button> '
           '<button type="button" name="submit-btn-cancel" onclick="dataEntrySubmit(this);return false;">-- Cancel --</button>'))
    return f"""<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>t</title><style>body{{font-family:"Open Sans",Helvetica,Arial,sans-serif;font-size:13px;margin:8px}}
#questiontable{{width:100%;max-width:800px;border-collapse:collapse}}#questiontable td{{border:1px solid #ddd;padding:5px 8px;vertical-align:top}}
.labelrc{{font-weight:bold;width:58%}}.x-form-text{{height:22px;width:170px;max-width:90%}}.note{{color:#666;font-size:11px}}.frmrd{{padding:2px 0}}</style></head>
<body><script type="application/json" id="inspire-validator-config">{json.dumps(cfg).replace('</', '<\\/')}</script>
<script src="/engine.js"></script><script>{js}</script>
<div id="center"><form action="{BASE}" id="form" name="form" method="post"><table id="questiontable"><tbody>{rows}
<tr><td></td><td>{saves}</td></tr></tbody></table></form></div><script>doBranching();</script></body></html>"""


class Rig:
    """One browser; open() gives a page for a spec."""

    def __init__(self, pw, **launch):
        self.browser = pw.chromium.launch(**launch)

    def open(self, spec, cfg=None, html_text=None, **context):
        cfg = cfg if cfg is not None else config(spec)['cfg']
        ctx = self.browser.new_context(**context)
        ctx.grant_permissions(['clipboard-read', 'clipboard-write'])
        p = ctx.new_page()
        p.set_default_timeout(10000)
        p.errors = []
        p.on('pageerror', lambda e: p.errors.append(str(e)))
        body = html_text or page_html(spec, cfg)
        ctx.route('**/engine.js', lambda r: r.fulfill(content_type='application/javascript', body=(ROOT / ENGINE).read_text(encoding='utf-8')))
        ctx.route('**/redcap/**', lambda r: r.fulfill(content_type='text/html', body=body))
        p.goto(BASE)
        p.wait_for_function('!!window.INSPIREUniversalValidator')
        p.cfg = cfg
        return p


def line(p, f, suffix='v'):
    """What a region under a field shows, '' when hidden."""
    return p.evaluate("""([f,s])=>{const m=document.getElementById('uvalidate-msg-'+f+'-'+s); return m&&getComputedStyle(m).display!=='none'?m.textContent.trim():''}""", [f, suffix])


def masked(p, f):
    return p.evaluate("f=>getComputedStyle(document.getElementsByName(f)[0]).webkitTextSecurity==='disc'", f)


def val(p, f):
    return p.evaluate('f=>document.getElementsByName(f)[0].value', f)


def box(p, f):
    return p.locator(f'input[name="{f}"]')


def typein(p, f, text, leave=True):
    box(p, f).click()
    p.keyboard.press('Control+A')
    p.keyboard.press('Delete')
    if text:
        p.keyboard.type(text)
    if leave:
        p.keyboard.press('Tab')
        p.wait_for_timeout(30)


def clip(p, text):
    p.evaluate('t=>navigator.clipboard.writeText(t)', text)


def paste(p, f, text=None, leave=True):
    if text is not None:
        clip(p, text)
    box(p, f).click()
    p.keyboard.press('Control+A')
    p.keyboard.press('Control+V')
    if leave:
        p.keyboard.press('Tab')
        p.wait_for_timeout(30)


def save(p, by='submit-btn-saverecord'):
    """'saved', 'held: ...' or 'asked: ...' for a click on a save button."""
    n = p.evaluate('[__saves.length,__alerts.length,__confirms.length]')
    p.evaluate('b=>document.getElementsByName(b)[0].click()', by)
    p.wait_for_timeout(30)
    m = p.evaluate('[__saves.length,__alerts.length,__confirms.length]')
    if m[1] > n[1]:
        return 'held: ' + p.evaluate('__alerts[__alerts.length-1]')
    asked = 'asked: ' + p.evaluate('__confirms[__confirms.length-1]') + ' / ' if m[2] > n[2] else ''
    return asked + ('saved' if m[0] > n[0] else 'nothing')
