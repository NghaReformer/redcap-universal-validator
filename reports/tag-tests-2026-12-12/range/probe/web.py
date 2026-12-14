"""A REDCap-like data entry page round the module's real output, opened in Chromium. Module files come from this worktree."""
import html as H, os, re, json
from playwright.sync_api import sync_playwright
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
CSS = '''body{font:13px Arial,Helvetica,sans-serif;margin:0}#questiontable{width:100%;max-width:800px;border-collapse:collapse}td{border:1px solid #ddd;padding:6px;vertical-align:middle}td.labelrc{width:50%;background:#f5f5f5}td.data{width:50%}'''
JS = '''window.saved=[];window.calls=[];
function dataEntrySubmit(ob){var n=ob&&(ob.name||(ob[0]&&ob[0].name))||String(ob);window.calls.push(n);document.getElementById('submit-action').value=n;window.saved.push({by:n,values:Object.fromEntries(new FormData(document.getElementById('form')))});return false}
function radioClick(f,v){document.form[f][0]?0:0;document.querySelector('input[type=hidden][name="'+f+'"],input.hiddenradio[name="'+f+'"]').value=v;window.calc&&calc()}
window.onerror=function(m,s,l){(window.errs=window.errs||[]).push(m+' '+s+':'+l)};'''
def field(f, m, v, form):
    if m['form'] != form: return ''
    ro = ' readonly' if '@READONLY' in m.get('ann', '') else ''; hid = ' style="display:none"' if '@HIDDEN' in m.get('ann', '') or m.get('hide') else ''
    t = m.get('type', 'text'); v = '' if v is None else str(v); lab = H.escape(m.get('label') or f)
    if t == 'text': c = f'<input type="text" name="{f}" value="{H.escape(v, True)}" class="x-form-text x-form-field" autocomplete="new-password" tabindex="1" fv="{m.get("validation","")}" aria-labelledby="label-{f}"{ro}>'
    elif t == 'calc': c = f'<input type="text" name="{f}" value="{H.escape(v, True)}" readonly="readonly" class="x-form-text x-form-field" aria-labelledby="label-{f}">'
    elif t == 'radio': c = f'<input type="text" class="hiddenradio" name="{f}" value="{H.escape(v, True)}" style="display:none">' + ''.join(f'<div class="frmrdh"><input type="radio" id="opt-{f}_{a.strip()}" name="{f}___radio" value="{a.strip()}" onclick="radioClick(\'{f}\',this.value)"{" checked" if a.strip() == v else ""}><label for="opt-{f}_{a.strip()}">{H.escape(b.strip())}</label></div>' for a, b in (x.split(',', 1) for x in m['choices'].split('|')))
    elif t == 'dropdown': c = f'<select name="{f}" class="x-form-text x-form-field"><option value=""></option>' + ''.join(f'<option value="{a.strip()}"{" selected" if a.strip() == v else ""}>{H.escape(b.strip())}</option>' for a, b in (x.split(',', 1) for x in m['choices'].split('|'))) + '</select>'
    elif t == 'slider': c = f'<div class="slider" id="slider-{f}"></div><input type="text" name="{f}" value="{H.escape(v, True)}" class="sldrnum" readonly>'
    elif t == 'notes': c = f'<textarea name="{f}" class="x-form-field notesbox"{ro}>{H.escape(v)}</textarea>'
    else: c = ''
    return f'<tr id="{f}-tr" sq_id="{f}"{hid}><td class="labelrc col-7"><label id="label-{f}" class="fl" for="{f}">{lab}</label></td><td class="data col-5">{c}</td></tr>'
def doc(dic, row, module_html, form='visit', extra='', css='', survey=False, lang=''):
    rows = ''.join(field(f, m, row.get(f), form) for f, m in dic.items())
    btn = ''.join(f'<button class="btn" name="{n}" id="{n}" onclick="dataEntrySubmit(this);return false;" tabindex="2">{t}</button>' for n, t in ((('submit-btn-saverecord', 'Save & Exit Form'), ('submit-btn-savecontinue', 'Save & Stay'), ('submit-btn-cancel', '-- Cancel --')) if not survey else (('submit-btn-saverecord', 'Submit'),)))
    return f'<!DOCTYPE html><html{lang}><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>t</title><style>{CSS}{css}</style><script>{JS}</script>{extra}</head><body><div id="center"><form name="form" id="form" action="/save" method="post" onsubmit="return false">{module_html}<input type="hidden" name="submit-action" id="submit-action"><table id="questiontable"><tbody>{rows}<tr id="__SUBMITBUTTONS__-tr"><td colspan="2">{btn}</td></tr></tbody></table></form></div></body></html>'
class Web:
    def __enter__(self):
        
        import psutil
        self.pf = os.path.join(os.environ.get('RTMP') or tempfile.gettempdir(), f'web_pids_{os.getpid()}.json')
        self.p = sync_playwright().start(); self.b = self.p.chromium.launch()
        json.dump([[c.pid, c.create_time()] for c in psutil.Process().children(recursive=True)], open(self.pf, 'w')); return self
    def __exit__(self, et, ev, tb):
        # Browser.close() never returns on this machine: end the processes this script started, by id.
        import psutil, sys, traceback
        if et: traceback.print_exception(et, ev, tb)
        sys.stdout.flush(); sys.stderr.flush(); self.after and self.after()
        for c in reversed(psutil.Process().children(recursive=True)):
            try: c.kill()
            except psutil.Error: pass
        os.path.exists(self.pf) and os.remove(self.pf)
        sys.stdout.flush(); os._exit(1 if et else 0)
    after = None
    def open(self, body, width=1100, height=900, engine=None, **ctx):
        c = self.b.new_context(viewport={'width': width, 'height': height}, **ctx); pg = c.new_page(); pg.console_ = []; pg.reqs = []
        pg.on('console', lambda m: pg.console_.append(m.type + ': ' + m.text)); pg.on('pageerror', lambda e: pg.console_.append('pageerror: ' + str(e)))
        def route(r):
            u = re.sub(r'\?.*', '', r.request.url.split('://', 1)[1].split('/', 1)[1]); pg.reqs.append(u)
            if u == 'form': return r.fulfill(body=body, content_type='text/html; charset=utf-8')
            if u.startswith('mod/'):
                q = os.path.join(ROOT, engine if engine and u.endswith('engine.min.js') else u[4:])
                if os.path.exists(q): return r.fulfill(body=open(q, 'rb').read(), content_type='text/javascript; charset=utf-8')
            return r.fulfill(status=404, body='')
        pg.route('**/*', route); pg.dialogs = []; pg.answer = False
        def dlg(d): pg.dialogs.append(d.message); d.accept() if pg.answer else d.dismiss()
        pg.on('dialog', dlg); pg.goto('http://redcap.test/form'); pg.wait_for_function('!!window.INSPIREUniversalValidator'); pg.wait_for_timeout(150); return pg
def type_(pg, f, v, leave=True):
    e = pg.locator(f'input[name="{f}"]:not([type=hidden]), textarea[name="{f}"]').first; e.click(); e.press('Control+a'); e.press('Delete')
    if v: pg.keyboard.type(v)
    if leave: e.press('Tab'); pg.wait_for_timeout(60)
def notes(pg): return pg.evaluate('''() => Array.from(document.querySelectorAll('[class*=inspire],[class*=uv-],[id*=inspire],[class*=qrid]')).filter(e => e.offsetParent && !e.querySelector('[class*=inspire],[class*=uv-],[class*=qrid]') && e.tagName !== 'SCRIPT').map(e => e.className + ' :: ' + e.textContent.trim().slice(0, 300)).filter(t => !t.endsWith(':: '))''')
