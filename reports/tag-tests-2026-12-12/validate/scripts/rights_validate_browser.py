"""@UVALIDATE in a real browser (Playwright Chromium), on a stand-in of a REDCap 17 form.

The page head is what the module's own page hook prints (rights_validate_page.php),
the scripts are the module's own files, and the form copies REDCap's names:
form#form, [sq_id] rows, submit-btn-* buttons, dataEntrySubmit, the Enter handler.

  python tests/rights_validate_browser.py [case ...]     every check, or the named cases
"""
import html, json, os, re, subprocess, sys, time, traceback, uuid
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
from playwright.sync_api import sync_playwright

def scenario(dict_, record="1", data=None, survey=False, form="t_main", **opts):
    s = {"dict": dict_, "data": data if data is not None else {}, "opts": opts, "form": form, "record": record, "survey": survey}
    r = subprocess.run(["php", os.path.join(ROOT, "tests", "rights_validate_page.php")], input=json.dumps(s), capture_output=True, text=True, encoding="utf-8")
    if not r.stdout.strip().startswith("{"): raise RuntimeError(r.stdout[:800] + r.stderr[:800])
    return s, json.loads(r.stdout)

JS = r"""
window.__saves = []; window.__alerts = []; window.__confirms = []; window.__confirmAnswer = true;
window.alert = m => { window.__alerts.push(String(m)); }; window.confirm = m => { window.__confirms.push(String(m)); return window.__confirmAnswer; };
function dataEntrySubmit(ob) { const f = document.getElementById('form'); const o = {}; for (const [k, v] of new FormData(f)) o[k] = v;
  window.__saves.push({by: typeof ob === 'string' ? ob : (ob && (ob.name || ob.id)) || '', values: o}); }
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('#form input[type=text]').forEach(i => i.addEventListener('keydown', e => { if (e.which == 13) { i.blur(); if (document.getElementById('field_validation_error_state').value == '0') dataEntrySubmit(document.querySelector('[name="submit-btn-saverecord"]')); } }));
  document.getElementById('form').addEventListener('submit', e => { e.preventDefault(); window.__saves.push({by: 'submit event', values: {}}); });
});"""

def field_html(name, f, value, readonly_form=False):
    t, ann, esc = f.get("type", "text"), f.get("ann", ""), html.escape
    ro = " disabled" if readonly_form else (" readonly" if "@READONLY" in ann else "")
    lab = f'aria-labelledby="label-{name}"'
    if t == "notes": w = f'<textarea class="x-form-field notesbox" name="{name}" id="{name}" {lab}{ro}>{esc(value)}</textarea>'
    elif t in ("dropdown", "sql"):
        opts = "".join(f'<option value="{esc(c)}"{" selected" if c == value else ""}>{esc(l)}</option>' for c, l in [p.split(", ", 1) for p in f["choices"].split(" | ")])
        w = f'<select class="x-form-text x-form-field" name="{name}" {lab}{ro}><option value=""></option>{opts}</select>'
    elif t in ("radio", "yesno", "truefalse"):
        ch = [p.split(", ", 1) for p in f.get("choices", "1, Yes | 0, No").split(" | ")]
        w = f'<input class="hiddenradio" type="text" name="{name}" value="{esc(value)}" {lab}>' + "".join(f'<input type="radio" name="{name}___radio" id="opt-{name}_{c}" value="{c}"{" checked" if c == value else ""}{ro} onclick="document.forms.form.{name}.value=this.value">{esc(l)}' for c, l in ch)
    else:
        w = f'<input autocomplete="new-password" class="x-form-text x-form-field" type="text" name="{name}" {lab} value="{esc(value)}"{ro}' + (f' maxlength="{f["maxlength"]}"' if f.get("maxlength") else "") + '>'
    hide = ' style="display:none"' if f.get("hidden") or "@HIDDEN" in ann else ""
    return f'<tr id="{name}-tr" sq_id="{name}"{hide}><td class="labelrc"><label id="label-{name}" for="{name}">{esc(f.get("label", name))}</label></td><td class="data"><span data-kind="field-value">{w}</span><div class="note">note</div></td></tr>'

def page_html(s, out, readonly_form=False, extra_head="", lang="en"):
    saved = {}
    for node in (s["data"].get(s["record"]) or {}).values(): saved.update(node)
    rows = "\n".join(field_html(k, f, str(saved.get(k, "")), readonly_form) for k, f in s["dict"].items() if f.get("form", "t_main") == s["form"])
    surv = s["survey"]
    btns = ('<button type="button" name="submit-btn-saveprevpage" onclick="dataEntrySubmit(this);return false;">&lt;&lt; Previous Page</button>'
            '<button type="button" name="submit-btn-saverecord" onclick="dataEntrySubmit(this);return false;">Submit</button>'
            '<button type="button" name="submit-btn-savereturnlater" onclick="dataEntrySubmit(this);return false;">Save &amp; Return Later</button>') if surv else (
            '<button type="button" id="submit-btn-saverecord" name="submit-btn-saverecord" onclick="dataEntrySubmit(this);return false;">Save &amp; Exit Form</button>'
            '<button type="button" id="submit-btn-savecontinue" name="submit-btn-savecontinue" onclick="dataEntrySubmit(this);return false;">Save &amp; Stay</button>'
            '<a href="javascript:;" id="submit-btn-savenextform" name="submit-btn-savenextform" onclick="dataEntrySubmit(this);return false;">Save &amp; Go To Next Form</a>'
            '<button type="button" id="submit-btn-cancel" name="submit-btn-cancel" onclick="dataEntrySubmit(this);return false;">Cancel</button>')
    if readonly_form: btns = ""
    head = out["html"] if out else ""
    return f"""<!DOCTYPE html><html lang="{lang}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>REDCap</title>
<style>body{{font:13px Arial}}#questiontable{{width:100%;max-width:800px;border-collapse:collapse}}td.data{{width:50%;padding:6px}}td.labelrc{{font-weight:bold;padding:6px}}.hiddenradio{{display:none}}</style>{extra_head}
<script>{JS}</script></head><body class="{'survey' if surv else ''}"><div id="{'pagecontainer' if surv else 'center'}">{head}
<form id="form" name="form" method="post" action="/save"><input type="hidden" name="submit-action" value=""><input type="hidden" id="field_validation_error_state" value="0">
<table id="questiontable"><tbody>{rows}<tr id="__SUBMITBUTTONS__-tr"><td colspan="2"><div id="__SUBMITBUTTONS__-div">{btns}</div></td></tr></tbody></table></form></div></body></html>"""

_open = {}
def Site(browser, fresh=False, **ctx):
    """One page for every case with the same options: a tab per case ran the test machine out of memory."""
    k = json.dumps(ctx, sort_keys=True, default=str)
    if fresh or k not in _open: _open[k] = Page(browser, **ctx)
    return _open[k]
class Page:
    """Serves one page at https://redcap.test/ and the module's files at /x/."""
    def __init__(self, browser, **ctx):
        self.ctx = browser.new_context(ignore_https_errors=True, **ctx); self.page = self.ctx.new_page(); self.doc = ""; self.csp = None; self.asked = []; self.errors = []; self.missing = set()
        self.page.route("**/*", self.answer); self.page.on("pageerror", lambda e: self.errors.append(str(e))); self.console = []
        self.page.on("console", lambda m: self.console.append(m.type + ": " + m.text))
    def answer(self, route):
        url = route.request.url; path = re.sub(r"[?#].*", "", re.sub(r"^https?://[^/]+", "", url)); self.asked.append(path)
        if path.startswith("/x/"):
            if path in self.missing: return route.fulfill(status=404, body="")
            p = os.path.join(ROOT, path[3:].replace("/", os.sep))
            if not os.path.isfile(p): return route.fulfill(status=404, body="")
            t = "application/wasm" if p.endswith(".wasm") else "text/javascript"
            return route.fulfill(status=200, body=open(p, "rb").read(), headers={"content-type": t, "access-control-allow-origin": "*"})
        if path == "/": return route.fulfill(status=200, body=self.doc, headers={"content-type": "text/html; charset=utf-8", **({"content-security-policy": self.csp} if self.csp else {})})
        return route.fulfill(status=404, body="")
    def open(self, dict_, readonly_form=False, csp=None, extra_head="", lang="en", transform=None, scheme="https", **kw):
        s, out = scenario(dict_, **kw); self.s, self.out, self.csp, self.asked, self.errors, self.console = s, out, csp, [], [], []
        self.doc = page_html(s, out, readonly_form, extra_head, lang)
        if transform: self.doc = transform(self.doc)
        self.page.goto(scheme + "://redcap.test/"); self.page.wait_for_load_state("load"); return self
    def type(self, name, text, clear=True):
        i = self.page.locator(f'[name="{name}"]'); i.click()
        if clear: i.fill("")
        i.press_sequentially(text); return self
    def blur(self): self.page.evaluate("document.activeElement && document.activeElement.blur()"); self.page.wait_for_timeout(350); return self
    def note(self, name):
        return self.page.evaluate("""n => { const i = document.querySelector('[name="'+n+'"]'); const ids = (i.getAttribute('aria-describedby') || '').split(/\\s+/).filter(Boolean);
          return ids.map(x => document.getElementById(x)).filter(Boolean).filter(e => !e.classList.contains('note')).map(e => e.innerText).join(' | ').trim(); }""", name)
    def row(self, name): return re.sub(r"\s+", " ", self.page.locator(f"#{name}-tr td.data").inner_text()).strip()
    def invalid(self, name): return self.page.locator(f'[name="{name}"]').get_attribute("aria-invalid")
    def save(self, btn="submit-btn-saverecord"):      # leave the field first: the click itself can be lost (VALIDATE-4, case lost_click)
        self.blur(); self.page.locator(f'[name="{btn}"]').click(); self.page.wait_for_timeout(120); return self
    @property
    def saves(self): return self.page.evaluate("window.__saves")
    @property
    def alerts(self): return self.page.evaluate("window.__alerts.concat(window.__confirms)")

CASES = {}
def case(f): CASES[f.__name__] = f; return f
RES = []
def check(name, ok, got=""):
    RES.append((name, bool(ok), got)); print(("ok   " if ok else "FAIL ") + name + ("" if ok else "  got " + str(got)[:600]), flush=True)

def PERSON(name):
    return "P16 survey respondent" if "survey" in name else "P11a this form read only" if "read-only form rights" in name else "P14 locked form" if "locked form" in name else "P11c when-form: none" if "may not open" in name else "P5 no design rights, no group"

if __name__ == "__main__":
    import importlib.util
    spec = importlib.util.spec_from_file_location("cases", os.path.join(ROOT, "tests", "rights_validate_browser_cases.py"))
    sys.modules["uvb"] = sys.modules["__main__"]; mod = importlib.util.module_from_spec(spec); spec.loader.exec_module(mod)
    want = sys.argv[1:] or list(CASES)
    tag = "--uv-run=" + uuid.uuid4().hex        # names this run's own processes, so only they are stopped
    p = sync_playwright().start()
    b = p.chromium.launch(args=["--use-fake-ui-for-media-stream", "--use-fake-device-for-media-stream", tag])
    try:
        for c in want: print("== " + c, flush=True); CASES[c](b)
    except Exception: traceback.print_exc(); RES.append((c, False, "the case stopped"))
    bad = [r for r in RES if not r[1]]
    if os.environ.get("UV_MATRIX"):
        with open(os.environ["UV_MATRIX"], "a", encoding="utf-8") as f:
            for name, ok, got in RES: f.write("\t".join([name, PERSON(name), "survey" if "survey" in name else "page", "as named", "as named" if ok else str(got).replace("\n", " ").replace("\t", " ")[:200], "pass" if ok else "fail", "tests/rights_validate_browser.py"]) + "\n")
    print(f"rights_validate_browser: {len(RES)} checks, {len(bad)} failure(s)", flush=True)
    import psutil                               # browser.close() can hang on Windows: stop this run's processes by id
    mine = [q for q in psutil.process_iter(["pid", "cmdline"]) if tag in (q.info["cmdline"] or [])]
    for q in mine + [c for q in mine for c in q.children(recursive=True)] + psutil.Process().children(recursive=True):
        try: q.kill()
        except psutil.Error: pass
    os._exit(1 if bad else 0)
