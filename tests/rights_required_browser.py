"""rights_required_browser.py - @UVREQUIRED in a real Chromium (tag test 2026-12-12).

The module's own page configuration (tests/rights_required_pagecfg.php) and
js/engine.min.js on a form drawn the way REDCap 17 draws one. Two parts:
behaviour (checks, rows for matrix.csv) and --perf (timings, rows for perf.csv).

Run:  python tests/rights_required_browser.py [--perf] [--matrix=f] [--csv=f]
Needs the Python playwright package and its Chromium.
"""
import csv, html, json, os, psutil, statistics, subprocess, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
ENGINE = open(os.path.join(ROOT, "js", os.environ.get("UV_ENGINE", "engine.min.js")), encoding="utf-8").read()
ROWS, N, FAIL = [], 0, 0
SIZES = [int(x) for x in os.environ.get('UV_SIZES', '50,500,2000').split(',')]


def check(case, person, surface, want, got, evidence="tests/rights_required_browser.py"):
    global N, FAIL
    N += 1
    ok = want == got
    if not ok:
        FAIL += 1
        print(f"FAIL: {case} [{person}/{surface}]\n   want {want!r}\n   got  {got!r}"[:900], file=sys.stderr)
    ROWS.append([case, person, surface, json.dumps(want, ensure_ascii=False)[:300], json.dumps(got, ensure_ascii=False)[:300], "pass" if ok else "fail", evidence])
    return ok


def req(when=None, msg=None, block="hard", **more):
    d = dict(more)
    if when: d["when"] = when
    if msg: d["message"] = msg
    if block != "off": d["blockSave"] = block
    return "@UVREQUIRED=" + json.dumps(d, ensure_ascii=False) if d else "@UVREQUIRED"


def config(fields, **kw):
    """fields: name -> dict(type, ann, choices, val, form, header)"""
    d = {n: [f.get("form", "visit"), f.get("ann", ""), f.get("br", ""), f.get("type", "text"), f.get("choices", ""), f.get("val", ""), f.get("header", "")]
         for n, f in fields.items()}
    p = subprocess.run(["php", os.path.join(ROOT, "tests", "rights_required_pagecfg.php")], input=json.dumps({"dict": d, "person": "admin", **kw}),
                       capture_output=True, text=True, encoding="utf-8")
    if not p.stdout.strip():
        raise RuntimeError(p.stderr[:2000])
    return json.loads(p.stdout)


def row(name, f):
    lab = html.escape(f.get("label", name))
    t = f.get("type", "text")
    v = html.escape(str(f.get("value", "")), quote=True)
    dis = " disabled" if f.get("disabled") else ""
    ro = " readonly" if f.get("readonly") else ""
    if t in ("text", "calc"):
        c = f'<input type="text" name="{name}" value="{v}" aria-labelledby="label-{name}" class="x-form-text" {ro or (" readonly" if t == "calc" else "")}{dis} tabindex="0" onblur="doBranching()">'
    elif t == "notes":
        c = f'<textarea name="{name}" aria-labelledby="label-{name}" {ro}{dis}>{v}</textarea>'
    elif t in ("radio", "yesno"):
        ch = f.get("choices") or "1, Yes | 0, No"
        c = f'<input type="text" class="hiddenradio" style="display:none" name="{name}" value="{v}">'
        for o in ch.split("|"):
            code, l = [x.strip() for x in o.split(",", 1)]
            c += (f'<div class="choicevert"><input type="radio" id="opt-{name}_{code}" name="{name}___radio" value="{code}"{dis} aria-labelledby="label-{name} label-{name}-{code}"'
                  f' onclick="document.forms[\'form\'].{name}.value=this.value;doBranching()"><label id="label-{name}-{code}">{l}</label></div>')
        c += f'<a href="javascript:;" class="smalllink" onclick="radioReset(\'{name}\');return false;">reset</a>'
    elif t == "checkbox":
        c = ""
        for o in f["choices"].split("|"):
            code, l = [x.strip() for x in o.split(",", 1)]
            c += (f'<div class="choicevert"><input type="checkbox" id="id-__chk__{name}_RC_{code}" name="__chkn__{name}" code="{code}"'
                  f' onclick="document.forms[\'form\'].elements[\'__chk__{name}_RC_{code}\'].value=this.checked?\'{code}\':\'\';doBranching()">'
                  f'<input type="hidden" name="__chk__{name}_RC_{code}" value="">{l}</div>')
    elif t in ("dropdown", "sql"):
        c = f'<select name="{name}" aria-labelledby="label-{name}" onchange="doBranching()"{dis}><option value=""></option>'
        for o in [x for x in f.get("choices", "").split("|") if x.strip()] if t == "dropdown" else []:
            code, l = [x.strip() for x in o.split(",", 1)]
            c += f'<option value="{code}"{" disabled" if f.get("maxed") else ""}>{l}</option>'
        c += "</select>"
    else:
        raise ValueError(t)
    hide = ' style="display:none"' if f.get("hidden") else ""
    return (f'<tr id="{name}-tr" sq_id="{name}" class=""{hide}><td class="labelrc col-7"><label class="fl" id="label-{name}">{lab}</label></td>'
            f'<td class="data col-5">{c}</td></tr>')


PAGE = """<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>
body{font:13px Arial} #questiontable{width:100%%;max-width:800px;border-collapse:collapse} td{padding:8px;border:1px solid #ddd;vertical-align:top} .labelrc{width:58%%}
</style><script>
window.__d=[]; window.__saved=[]; window.__answer=false;
window.alert=m=>{__d.push(['alert',m])}; window.confirm=m=>{__d.push(['confirm',m]);return __answer};
window.__branches=%(branches)s;
function doBranching(){ for(const [f,g,v] of __branches){ const on=document.forms.form[g].value==v; document.getElementById(f+'-tr').style.display=on?'':'none'; if(!on){const e=document.forms.form[f]; if(e) e.value='';} } }
function radioReset(n){ document.forms.form[n].value=''; document.querySelectorAll('[name="'+n+'___radio"]').forEach(x=>x.checked=false); doBranching(); }
function dataEntrySubmit(ob){ const n=typeof ob==='string'?ob:(ob&&ob.jquery?ob[0].name:(ob?ob.name:'')); __saved.push(n); return false; }
</script>
<script type="application/json" id="inspire-validator-config">%(config)s</script>
<script>performance.mark('e0')</script><script>%(engine)s</script><script>performance.mark('e1')</script></head><body>
<form id="form" name="form" method="post" onsubmit="__saved.push('submit');return false"><table id="questiontable"><tbody>
%(rows)s
</tbody></table>
<div id="__SUBMITBUTTONS__-div">%(buttons)s</div></form>
<script>document.addEventListener('DOMContentLoaded',()=>performance.mark('dcl')); </script></body></html>"""
STAFF = ["submit-btn-saverecord", "submit-btn-savecontinue", "submit-btn-savenextform", "submit-btn-saveexitrecord", "submit-btn-savenextrecord",
         "submit-btn-savenextinstance", "submit-btn-savecompresp", "submit-btn-cancel", "submit-btn-deleteform", "submit-btn-deleteevent"]
SURVEY = ["submit-btn-saveprevpage", "submit-btn-saverecord", "submit-btn-savereturnlater"]


def build(fields, cfg, buttons=STAFF, branches=()):
    rows = "\n".join(row(n, f) for n, f in fields.items() if f.get("form", "visit") == "visit" and f.get("drawn", True))
    b = "".join(f'<button type="button" name="{x}" id="{x}" onclick="dataEntrySubmit(this);return false;">{x}</button>' for x in buttons)
    c = json.dumps(cfg, ensure_ascii=True).replace("<", "\\u003C")
    return PAGE % {"branches": json.dumps(list(branches)), "config": c, "engine": ENGINE, "rows": rows, "buttons": b}


def opened(pg, fields, buttons=STAFF, branches=(), **kw):
    c = config(fields, **kw)
    # a blank document each time: no listener of the last one is left
    pg.goto("about:blank")
    pg.set_content(build(fields, c["config"], buttons, branches), wait_until="load")
    return c


def notice(pg, f):
    return pg.evaluate("""f=>{const e=document.getElementById('uvalidate-msg-'+f+'-r');return e&&getComputedStyle(e).display!=='none'?e.innerText.trim():''}""", f)


def press(pg, name):
    """What pressing a button does: [dialogs shown, saves made]."""
    pg.evaluate("()=>{__d.length=0;__saved.length=0}")
    pg.click(f"#{name}")
    return pg.evaluate("()=>[__d.map(x=>x[0]),__saved.slice()]")


def behaviour(pg):
    P5, P16 = "P5 no design rights", "P16 public respondent"
    A = {"a": {"type": "yesno", "label": "Consent"}}
    # ---- every way to leave ---------------------------------------------------------------------
    f = {**A, "q": {"ann": req("[a]='1'", "Phone is needed"), "label": "Phone number"}, "z": {"label": "Other"}}
    opened(pg, f)
    check("condition false: no notice, every button works", P5, "page", ["", [[], ["submit-btn-saverecord"]]], [notice(pg, "q"), press(pg, "submit-btn-saverecord")])
    pg.click("#opt-a_1")
    check("condition true: the notice shows at once", P5, "page", "✗ Phone is needed", notice(pg, "q"))
    for b in STAFF:
        held = b.startswith("submit-btn-save")
        check(f"blank hard required field, button {b}: " + ("held" if held else "never held"), P5, "save", [["alert"], []] if held else [[], [b]], press(pg, b))
    for what, js in {"REDCap calls dataEntrySubmit(button) itself (Enter key, Save and leave dialog)": "dataEntrySubmit(document.getElementById('submit-btn-savecontinue'))",
                     "dataEntrySubmit by name": "dataEntrySubmit('submit-btn-saverecord')"}.items():
        pg.evaluate("()=>{__d.length=0;__saved.length=0}")
        pg.evaluate(js)
        check(what + ": held", P5, "save", [["alert"], []], pg.evaluate("()=>[__d.map(x=>x[0]),__saved.slice()]"))
    pg.evaluate("()=>{__d.length=0;__saved.length=0}")
    pg.focus("[name=z]")
    pg.keyboard.press("Enter")
    check("Enter in another text box: held", P5, "save", [], pg.evaluate("()=>__saved.slice()"))
    pg.dblclick("#submit-btn-saverecord")
    check("double click on Save: held twice, nothing saved", P5, "save", [], pg.evaluate("()=>__saved.slice()"))
    text = pg.evaluate("()=>__d[__d.length-1][1]")
    check("the alert names the question, not the variable", P5, "save", "Cannot save yet — please fix the flagged field(s):\n• Phone number", text)
    check("after the alert the focus is on the blank field", P5, "page", "q", pg.evaluate("()=>document.activeElement.name"))
    pg.evaluate("()=>{document.forms.form.q.value='x'}")
    clicked = "()=>{__d.length=0;__saved.length=0;document.getElementById('submit-btn-saverecord').click();return [__d.map(x=>x[0]),__saved.slice()]}"
    check("a value a script wrote a moment ago counts at Save", P5, "save", [[], ["submit-btn-saverecord"]], pg.evaluate(clicked))
    pg.evaluate("()=>{document.forms.form.q.value=''}")
    check("a value a script removed a moment ago counts at Save", P5, "save", [["alert"], []], pg.evaluate(clicked))
    # The mouse as a person uses it. The notice of a typed answer goes with the first key, so the button stands still when
    # it is pressed. A value a script wrote raises no event: the press takes the focus, the notice goes there and then, and
    # the button moves away under the pointer. The engine gives the click to it.
    for what, how in (("typed, Save pressed 60 ms after the last key", "type"), ("written by a script (a Today button, a scanner) just before the press", "script")):
        opened(pg, f)
        pg.click("#opt-a_1")
        pg.focus("[name=q]")
        if how == "type":
            pg.keyboard.type("x"); pg.wait_for_timeout(60)
        box = pg.locator("#submit-btn-saverecord").bounding_box()
        pg.mouse.move(box["x"] + box["width"] / 2, box["y"] + box["height"] / 2)
        if how == "script":
            # right after a tick of the 400 ms poll that would find the value by itself
            pg.evaluate("""()=>new Promise(r=>{const q=document.forms.form.q,o=document.getElementById('uvalidate-msg-q-r');q.value='y';
              (function w(){if(getComputedStyle(o).display==='none'){q.value='';q.dispatchEvent(new Event('input',{bubbles:true}));q.value='x';r()}else setTimeout(w,1)})()})""")
            check("the notice stands when the button is pressed", P5, "page", True, notice(pg, "q") != "")
        pg.mouse.down(); pg.wait_for_timeout(80); pg.mouse.up()
        pg.wait_for_timeout(100)   # the engine gives the click to the button that moved away a moment later
        check(f"the last open field is filled, then one click on Save saves: {what}", P5, "save", ["submit-btn-saverecord"], pg.evaluate("()=>__saved.slice()"))
        opened(pg, f)
        pg.click("#opt-a_1")
    pg.evaluate("()=>radioReset('a')")
    check("radio reset by REDCap's link: the condition is off at once", P5, "page", ["", [[], ["submit-btn-saverecord"]]], [notice(pg, "q"), press(pg, "submit-btn-saverecord")])
    # ---- survey buttons ---------------------------------------------------------------------------
    opened(pg, f, SURVEY, survey=True, person=None, page="1")
    pg.click("#opt-a_1")
    check("survey: Previous Page and Save & Return Later are not held, Next is", P16, "survey",
          [[[], ["submit-btn-saveprevpage"]], [["alert"], []], [[], ["submit-btn-savereturnlater"]]], [press(pg, b) for b in SURVEY])
    check("survey: the generic message leaves the condition out", P16, "survey", False, "while" in notice(pg, "q"))
    # a required field of page 3 does not hold page 1: REDCap draws page 1 only
    f3 = {"p1": {"label": "Page 1"}, "p3": {"ann": req(), "header": "Page 3", "drawn": False}}
    opened(pg, f3, SURVEY, survey=True, person=None, page="1")
    check("survey page 1: a required field of page 2 does not hold Next", P16, "survey", [[], ["submit-btn-saverecord"]], press(pg, "submit-btn-saverecord"))
    # ---- strengths ----------------------------------------------------------------------------------
    opened(pg, {"q": {"ann": req(None, None, "confirm"), "label": "Site"}})
    r = press(pg, "submit-btn-saverecord")
    t = pg.evaluate("()=>__d[0][1]")
    check("confirm: asked, and No keeps the form open", P5, "save", [[["confirm"], []], "These fields are still empty:\n• Site\n\nSave anyway?"], [r, t])
    pg.evaluate("()=>{__answer=true}")
    check("confirm: Yes saves", P5, "save", [["confirm"], ["submit-btn-saverecord"]], press(pg, "submit-btn-saverecord"))
    opened(pg, {"q": {"ann": "@UVREQUIRED", "label": "Site"}})
    check("off: the notice shows and the save goes through", P5, "save", ["✗ This field must not be left blank.", [[], ["submit-btn-saverecord"]]], [notice(pg, "q"), press(pg, "submit-btn-saverecord")])
    # ---- fields nobody can fill --------------------------------------------------------------------------
    ch = "1, One | 2, Two"
    never = {"read-only text": {"readonly": True}, "disabled text": {"disabled": True}, "disabled radio": {"type": "radio", "choices": ch, "disabled": True},
             "disabled drop-down": {"type": "dropdown", "choices": ch, "disabled": True}, "hidden row": {"hidden": True},
             "SQL list with no entries": {"type": "sql"}, "drop-down whose every choice is disabled (@MAXCHOICE reached)": {"type": "dropdown", "choices": ch, "maxed": True},
             "radio whose every choice is disabled (@MAXCHOICE reached)": {"type": "radio", "choices": ch, "disabled": True}}
    for what, x in never.items():
        opened(pg, {"q": {"ann": req(), **x}})
        check(f"a field nobody can fill never holds the save: {what}", P5, "save", [[], ["submit-btn-saverecord"]], press(pg, "submit-btn-saverecord"))
    # ---- beside the module's own tags ---------------------------------------------------------------------
    c = opened(pg, {"q": {"label": "Number", "ann": req() + " @UVCOUNTER"}})
    check("a field nobody can fill never holds the save: the number @UVCOUNTER writes at save", P5, "save", [[], ["submit-btn-saverecord"]], press(pg, "submit-btn-saverecord"), json.dumps(c["config"].get("rules"))[:300])
    print("counter page notice:", notice(pg, "q"), "| read-only:", pg.evaluate("()=>document.forms.form.q.readOnly"))
    opened(pg, {"q": {"label": "Phone", "ann": req() + ' @UVJUSTIFY={"reason":"[why]"}'}, "why": {"label": "Why not"}})
    r = [press(pg, "submit-btn-saverecord"), pg.evaluate("()=>(__d[0]||[])[1]")]
    pg.fill("[name=why]", "The person has no phone")
    pg.wait_for_timeout(300)
    check("beside @UVJUSTIFY: held without a reason, let through with one", P5, "save", [["alert"], []], r[0], str(r[1]))
    check("beside @UVJUSTIFY: the reason lets the blank through", P5, "save", [[], ["submit-btn-saverecord"]], press(pg, "submit-btn-saverecord"))
    opened(pg, {"q": {"label": "Phone", "ann": req() + " @UVCONFIRM @UVWRITEONCE"}})
    check("beside @UVCONFIRM and @UVWRITEONCE: a blank field is held and can be typed in", P5, "save", [["alert"], [], False], press(pg, "submit-btn-saverecord") + [pg.evaluate("()=>document.forms.form.q.readOnly")])
    # ---- other form in the condition: the note must say why a hard rule does not hold -----------------------
    g = {"s": {"form": "secret", "type": "yesno"}, "q": {"ann": req("[s]='1'", "Needed for this participant")}}
    opened(pg, g, data={"s": "1"})
    check("hard rule over another form: shown, and the save goes through (documented)", P5, "save", ["✗ Needed for this participant", [[], ["submit-btn-saverecord"]]],
          [notice(pg, "q")[:30].strip(), press(pg, "submit-btn-saverecord")])
    check("hard rule over another form: the note names the field it was read from, as the guide says", P5, "page", True, "[s]" in notice(pg, "q") or " s " in notice(pg, "q") or "reload" in notice(pg, "q").lower())
    # ---- the list in the save message ---------------------------------------------------------------------------
    many = {f"q{i:03d}": {"ann": req(None, "Please answer" if i % 2 else "Please fill in"), "label": f"Question {i}"} for i in range(1, 101)}
    opened(pg, many)
    press(pg, "submit-btn-saverecord")
    lines = pg.evaluate("()=>__d[0][1]").split("\n")
    check("100 open fields: the message names 12 and counts the rest", P5, "save", [14, "… and 88 more"], [len(lines), lines[-1]])
    check("100 open fields with two messages: the message lists them in the order of the form", P5, "save", [f"• Question {i}" for i in range(1, 13)], lines[1:13])
    check("...and the focus goes to the first open field of the form", P5, "page", "q001", pg.evaluate("()=>document.activeElement.name"))
    long = "What is the total amount of money that your household spent on health care in the last twelve months, in francs?"
    opened(pg, {"q": {"ann": req(), "label": long}})
    press(pg, "submit-btn-saverecord")
    got = pg.evaluate("()=>__d[0][1]").split("\n")[1]
    check("a label of 110 characters that is cut shows that it was cut", P5, "save", True, got == "• " + long or got.endswith("…") or got.endswith("..."), got)
    # ---- screen readers: what is announced -------------------------------------------------------------------------
    f = {**A, **{f"q{i}": {"ann": req("[a]='1'")} for i in range(1, 11)}, "z": {"label": "Other"}}
    opened(pg, f)
    pg.click("#opt-a_1")
    pg.evaluate("""()=>{window.__m=0;new MutationObserver(l=>{__m+=l.filter(x=>x.type==='childList'||x.type==='characterData').length})
      .observe(document.getElementById('questiontable'),{childList:true,subtree:true,characterData:true})}""")
    pg.fill("[name=z]", "hello")
    pg.focus("[name=q1]")
    pg.wait_for_timeout(700)
    check("typing in an unrelated box does not write the 10 standing notices again (a live region written again is read out again)", P5, "page", 0, pg.evaluate("()=>__m"))
    a = pg.evaluate("""()=>{const i=document.forms.form.q1,m=document.getElementById('uvalidate-msg-q1-r');return [i.getAttribute('aria-invalid'),m.getAttribute('role'),m.getAttribute('aria-live'),(i.getAttribute('aria-describedby')||'').split(' ').includes(m.id)]}""")
    check("the notice is tied to the box for a screen reader", P5, "page", ["true", "status", "polite", True], a)
    # the radio: which element carries the state
    opened(pg, {"q": {"type": "radio", "choices": ch, "ann": req(), "label": "Pick one"}})
    r = pg.evaluate("""()=>[...document.querySelectorAll('[name=q___radio]')].some(x=>(x.getAttribute('aria-describedby')||'').includes('uvalidate-msg-q')||x.getAttribute('aria-invalid')==='true'||(x.closest('[role=radiogroup]')||document.createElement('i')).getAttribute('aria-invalid')==='true')""")
    check("radio: a screen reader on the buttons is told of the notice", P5, "page", True, r)
    r = pg.evaluate("""()=>{const i=document.forms.form.q;return getComputedStyle(i).display==='none'&&[...document.querySelectorAll('[name=q___radio]')].every(x=>!getComputedStyle(x.parentNode).outlineStyle.match(/solid/))}""")
    press(pg, "submit-btn-saverecord")
    check("radio: the focus goes to the first option after a held save", P5, "page", "opt-q_1", pg.evaluate("()=>document.activeElement.id"))
    # ---- phone, 375 px -----------------------------------------------------------------------------------------------
    pg.set_viewport_size({"width": 375, "height": 700})
    opened(pg, {**A, "q": {"ann": req("[a]='1'", "Phone needed for consented participants of every study site in the district"), "label": "Phone number"}})
    before = pg.evaluate("()=>document.documentElement.scrollWidth")
    pg.click("#opt-a_1")
    check("375 px: the notice makes the page no wider", P5, "page", before, pg.evaluate("()=>document.documentElement.scrollWidth"))
    pg.set_viewport_size({"width": 1280, "height": 800})
    # ---- security -------------------------------------------------------------------------------------------------------
    x = '<img src=x onerror="window.__xss=1">'
    opened(pg, {"q": {"ann": req(None, x), "label": x}, "r": {"ann": req({"a": 1} and None, None), "label": "ok"}})
    press(pg, "submit-btn-saverecord")
    pg.wait_for_timeout(100)
    check("markup in a message or a label is text", P5, "page", [None, True], [pg.evaluate("()=>window.__xss||null"), "<img" in notice(pg, "q")])
    # ---- two tags ---------------------------------------------------------------------------------------------------------
    two = {**A, "b": {"type": "yesno"}, "q": {"ann": req("[a]='1'", "A") + " " + req("[b]='1'", "B"), "label": "Q"}}
    opened(pg, two)
    pg.click("#opt-a_1")
    one = notice(pg, "q")
    pg.click("#opt-b_1")
    both = notice(pg, "q")
    check("two tags: one condition true shows its message; both true is a conflict that holds nothing", P5, "page", ["✗ A", True, [[], ["submit-btn-saverecord"]]], [one, "conflict" in both.lower(), press(pg, "submit-btn-saverecord")])


def perf(pg):
    out = []

    def med(v):
        v = sorted(v)
        return round(statistics.median(v), 1), round(v[max(0, int(len(v) * 0.95) - (0 if len(v) > 20 else 1))], 1)

    for size in SIZES:
        for shape in ("each its own message, one shared condition", "one tag shared by all"):
            own = shape.startswith("each")
            f = {"a": {"type": "yesno", "label": "Consent"}, "z": {"label": "Other"}}
            for i in range(size):
                f[f"q{i:04d}"] = {"ann": req("[a]='1'", f"Question {i} is needed" if own else None), "label": f"Question {i}"}
            c = config(f, runs=5)
            out.append([f"server: page configuration, {shape}", size, round(c["ms"], 1), round(c["p95"], 1), c["getData"] + c["queries"], c["bytes"]])
            page = build(f, c["config"])
            boot, on, off, other, branch, save = [], [], [], [], [], []
            for _ in range(7):
                pg.goto("about:blank")
                pg.set_content(page, wait_until="load")
                boot.append(pg.evaluate("""()=>{const m=n=>performance.getEntriesByName(n).pop().startTime;return (m('e1')-m('e0'))+(performance.timing?0:0)}""")
                            + pg.evaluate("()=>window.__boot||0"))
                t = """async()=>{const out={};const frame=()=>new Promise(r=>requestAnimationFrame(()=>setTimeout(r,0)));
                  const one=async fn=>{await frame();const s=performance.now();fn();document.body.offsetHeight;return performance.now()-s};
                  out.on=await one(()=>document.getElementById('opt-a_1').click());
                  out.other=await one(()=>{const z=document.forms.form.z;z.value='x'+Math.random();z.dispatchEvent(new Event('input',{bubbles:true}));z.dispatchEvent(new Event('change',{bubbles:true}))});
                  out.branch=await one(()=>doBranching());
                  out.save=await one(()=>document.getElementById('submit-btn-saverecord').click());
                  out.off=await one(()=>document.getElementById('opt-a_0').click());
                  return out}"""
                r = pg.evaluate(t)
                on.append(r["on"]); other.append(r["other"]); branch.append(r["branch"]); save.append(r["save"]); off.append(r["off"])
            for what, v in (("page: engine parse and run in the head", boot), ("page: click that turns the condition on", on), ("page: click that turns it off", off),
                            ("page: change of an unrelated box", other), ("page: one doBranching()", branch), ("page: Save with every field blank", save)):
                m, p = med(v)
                out.append([f"{what}, {shape}", size, m, p, "", ""])
            # DOMContentLoaded work, where the rules bind
            b = []
            for _ in range(5):
                pg.goto("about:blank")
                pg.set_content(page.replace("<script>performance.mark('e0')</script>", "<script>window.__dl=[];const _a=document.addEventListener.bind(document);document.addEventListener=(t,fn,o)=>t==='DOMContentLoaded'?_a(t,e=>{const s=performance.now();fn(e);__dl.push(performance.now()-s)},o):_a(t,fn,o);performance.mark('e0')</script>"), wait_until="load")
                b.append(pg.evaluate("()=>__dl.reduce((x,y)=>x+y,0)"))
            m, p = med(b)
            out.append([f"page: rules bind when the form is there, {shape}", size, m, p, "", ""])
    return out


def main():
    sys.stdout.reconfigure(encoding="utf-8"); sys.stderr.reconfigure(encoding="utf-8")
    arg = {a.split("=")[0]: a.split("=", 1)[1] if "=" in a else True for a in sys.argv[1:]}
    code = 0
    with sync_playwright() as p:
        b = p.chromium.launch(args=["--disable-gpu", "--disable-renderer-backgrounding", "--disable-backgrounding-occluded-windows", "--disable-background-timer-throttling"])
        pg = b.new_page(viewport={"width": 1280, "height": 800})
        if "--perf" in arg:
            res = perf(pg)
            for r in res: print(r)
            if "--csv" in arg:
                with open(arg["--csv"], "w", newline="", encoding="utf-8") as h: csv.writer(h, lineterminator="\n").writerows(res)
        else:
            behaviour(pg)
            if "--matrix" in arg:
                with open(arg["--matrix"], "w", newline="", encoding="utf-8") as h: csv.writer(h, lineterminator="\n").writerows(ROWS)
            print(f"rights_required_browser: {N} checks, {FAIL} failure(s)")
            code = 1 if FAIL else 0
        sys.stdout.flush()
        # closing this browser hangs on this machine: stop this run's own processes, by id, and leave
        for c in psutil.Process().children(recursive=True):
            try: c.kill()
            except psutil.Error: pass
        os._exit(code)


if __name__ == "__main__":
    main()
