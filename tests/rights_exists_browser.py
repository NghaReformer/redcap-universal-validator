# -*- coding: utf-8 -*-
"""rights_exists_browser.py - @UVEXISTS in a real browser, one kind of person at a time.

Starts tests/rights_exists_server.php (PHP's own server, one address per run),
opens its form as each person in headless Chromium, types with real key
presses and reads what the page shows, what it sends and what is saved.

    python tests/rights_exists_browser.py            every part
    python tests/rights_exists_browser.py timing     the parts whose name holds "timing"

With UV_MATRIX=<file> each case is added there as a line of matrix.csv.
UV_MODULE=<folder> runs a copy of the module.
"""
import csv, json, os, re, subprocess, sys, tempfile, time, urllib.request
from playwright.sync_api import sync_playwright

HERE = os.path.dirname(os.path.abspath(__file__))
PORT = int(os.environ.get("UV_PORT", "8137"))
URL = f"http://127.0.0.1:{PORT}"
STATE = os.path.join(tempfile.mkdtemp(prefix="uvexists"), "state.json")
ONLY = sys.argv[1] if len(sys.argv) > 1 else ""
MATRIX = os.environ.get("UV_MATRIX")
passed = failed = 0
sys.stdout.reconfigure(encoding="utf-8", errors="replace")   # a message holds a tick, which a redirected Windows console cannot write


def t(case, person, surface, expected, actual):
    global passed, failed
    ok = expected == actual
    if os.environ.get("UV_SHOW"):
        print(f"  {time.strftime('%H:%M:%S')} {'ok  ' if ok else 'FAIL'} {case}", flush=True)
    passed, failed = passed + ok, failed + (not ok)
    if not ok:
        print(f"FAIL [{person} {surface}] {case}\n     expected {expected!r}\n     got      {actual!r}")
    if MATRIX:
        with open(MATRIX, "a", newline="", encoding="utf-8") as h:
            csv.writer(h).writerow([case, person, surface, json.dumps(expected, ensure_ascii=False), json.dumps(actual, ensure_ascii=False),
                                    "pass" if ok else "fail", "tests/rights_exists_browser.py"])


def fresh():
    if os.path.exists(STATE):
        os.remove(STATE)


def put(rec, **values):
    body = "&".join(f"{k}={urllib.request.quote(v)}" for k, v in values.items()).encode()
    urllib.request.urlopen(f"{URL}/put?who=admin&rec={rec}", body).read()


def stored(rec, field):
    rows = json.load(open(STATE, encoding="utf-8"))["149"].get(str(rec), {})
    rows = rows.values() if isinstance(rows, dict) else rows
    return next((r["2"] if isinstance(r, dict) else r[2] for r in rows if (r["1"] if isinstance(r, dict) else r[1]) == field), "")


def open_form(page, who="clerk", rec="1", module=True, **q):
    """module: whether the page carries the module, which is then waited for."""
    q = {"who": who, "rec": rec, "sess": str(time.time())} | q
    page.goto(f"{URL}/page?" + "&".join(f"{k}={urllib.request.quote(str(v))}" for k, v in q.items()))
    if module:
        page.wait_for_function("window.INSPIREUniversalValidator !== undefined || document.querySelector('[data-qrid-bound-x]') !== null")
    page.wait_for_load_state("networkidle")


def message(page, field):
    """The text under a field, and its colour: green, red, amber, blue or none."""
    return page.evaluate("""(f) => {
      var tr = document.getElementById(f + '-tr'), out = [];
      tr.querySelectorAll('div').forEach(function(d){
        if (d.parentElement.closest('div') && tr.contains(d.parentElement.closest('div'))) return;
        var s = getComputedStyle(d); if (s.display === 'none' || !d.textContent.trim()) return;
        var c = {'rgb(46, 125, 50)': 'green', 'rgb(198, 40, 40)': 'red', 'rgb(122, 92, 0)': 'amber', 'rgb(58, 86, 127)': 'blue'}[s.color] || s.color;
        out.push(c + ': ' + d.textContent.replace(/\\s+/g, ' ').trim());
      });
      return out.join(' | ');
    }""", field)


def click(page, selector, count=1):
    """A real click in the middle of the element. Playwright's own click waits for
    two still frames first, which a loaded machine does not draw in 30 seconds."""
    x, y = page.evaluate("(s) => { var e = document.querySelector(s); e.scrollIntoView({block: 'center'}); var r = e.getBoundingClientRect(); return [r.x + r.width / 2, r.y + r.height / 2]; }", selector)
    page.mouse.click(x, y, click_count=count)


def enter(page, field, text, leave=True):
    click(page, f"#i-{field}")
    page.keyboard.press("Control+a")
    page.keyboard.press("Delete")
    page.keyboard.type(text)
    if leave:
        page.keyboard.press("Tab")
        settle(page)


def settle(page):
    """Waits until every lookup has its answer."""
    page.wait_for_timeout(450)
    try:
        page.wait_for_function("document.body.textContent.indexOf('checking…') < 0", timeout=60000)
    except Exception:
        print("     still checking after 60 s")
    page.wait_for_timeout(60)


def wait_saved(page, seconds):
    """Whether the page after a save appears in time. A question asked while one
    page replaces the other throws; it is asked again, and is no lost save."""
    until = time.time() + seconds
    while time.time() < until:
        try:
            if page.evaluate("document.getElementById('saved').textContent") == "SAVED":
                return True
        except Exception:
            pass
        page.wait_for_timeout(50)
    return False


def saved(page):
    """Presses Save & Exit; whether the form was saved within four seconds."""
    click(page, "#submit-btn-saverecord")
    return wait_saved(page, 4)


PARTS = []
DIALOGS = []   # the texts of the browser's own dialogs


def part(fn):
    PARTS.append(fn)
    return fn


GREEN3, RED9 = "green: ✓ Found (record 3).", "red: ✗ This value is not saved where it should be. Check it, or record it there first."
BAR = "amber: ⚠ Could not check this value just now (you do not have access to every form this lookup reads)."
OTHERS = "amber: ⚠ Could not check this value just now (a value saved in another Data Access Group may not be visible from yours)."


@part
def people(page):
    """What each person sees and saves on one form."""
    full = {"S-3": GREEN3, "S-2": "green: ✓ Found (record 2).", "S-9": RED9}
    dag = {"S-3": GREEN3, "S-2": "green: ✓ Found.", "S-9": RED9}
    bar = {"S-3": BAR, "S-2": BAR, "S-9": BAR}
    # A record of another group: REDCap refuses the form, and since 2.7.4 the module sends its page no rule.
    out = ""
    who = [("P1", "admin", full), ("P3", "designer", full), ("P4", "designer_dag", dag), ("P5", "clerk", full), ("P6", "clerk_dag", dag),
           ("P7", "role", full), ("P8", "role_dag", dag), ("P9", "switched", dict.fromkeys(full, out)), ("P11", "no_enrol", bar), ("P11", "read_enrol", full),
           ("P11", "survey_edit", full), ("P12", "new_full", full), ("P12", "new_read", full), ("P12", "new_none", bar), ("P13", "no_export", full),
           ("P20", "o'neil@example.org", dag)]
    for p, name, want in who:
        fresh()
        open_form(page, name, module=p != "P9")
        got = {}
        for v in want:
            enter(page, "r_plain", v)
            got[v] = message(page, "r_plain")
        t(f"page: {name} types a value found here, one found elsewhere, one found nowhere", p, "page", want, got)
        held = want["S-9"] == RED9
        t(f"page: {name}: blockSave hard holds S-9 only where the answer is \"not found\"", p, "save", not held, saved(page))
    # "return": the copied values on the page
    vals = lambda: [page.input_value("#i-got_dob"), page.input_value("#i-got_sex")]
    for p, name, want in [("P1", "admin", ["02-02-1992", "2"]), ("P5", "clerk", ["02-02-1992", "2"]), ("P6", "clerk_dag", ["", ""]), ("P8", "role_dag", ["", ""]),
                          ("P11", "no_enrol", ["", ""]), ("P12", "new_none", ["", ""]), ("P12", "new_read", ["02-02-1992", "2"])]:
        fresh()
        open_form(page, name)
        enter(page, "r_ret", "S-2")
        t(f"page: {name}: the values of an entry in another group are filled in only for a person in no group (docs 2413)", p, "page", want, vals())
        t(f"page: {name}: ...and are nowhere in the page's HTML otherwise", p, "page", want[0] != "", page.evaluate("document.documentElement.innerHTML.indexOf('1992') >= 0 || document.getElementById('i-got_dob').value !== ''"))
    for name, p, want in [("no_private", "P11", BAR), ("clerk", "P5", "red: ✗ This value is saved, but not in an entry that meets this rule's conditions."), ("clerk_dag", "P6", "red: ✗ This value is saved, but not in an entry that meets this rule's conditions.")]:
        fresh()
        open_form(page, name)
        enter(page, "r_where", "S-3")
        t(f"page: {name}: a value that fails \"where\"", p, "page", want, message(page, "r_where"))
        saved(page)
        if name == "no_private":
            n = page.locator("#uv-after-save-notice")
            t("notice: no_private: the page after the save says no more than the live answer (docs 2800)", p, "page", "", n.inner_text() if n.count() else "")
    for p, name, q in [("P11", "read_result", {}), ("P12", "new_readform", {}), ("P14", "clerk", {"locked": "1"})]:
        fresh()
        put("1", r_ret="S-2", got_dob="1900-01-01")
        open_form(page, name, **q)
        settle(page)
        t(f"page: {name} {'on a locked form' if q else 'may only read this form'}: nothing is filled, and the page says the entry changed (docs 2423)", p, "page",
          ["01-01-1900", True], [page.input_value("#i-got_dob"), "now holds other values than this saved copy" in message(page, "r_ret")])


@part
def not_found_then_recorded(page):
    """The message says "record it there first": the person does, in another tab, and comes back."""
    for how in ("leaves the field again", "types the value again"):
        fresh()
        open_form(page, "clerk")
        enter(page, "r_plain", "S-77")
        t("recorded: not found at first", "P5", "page", RED9, message(page, "r_plain"))
        put("4", spec="S-77")
        # An answer of 30 seconds or more is asked once more: the page's clock goes 31 seconds ahead.
        page.evaluate("() => { var now = Date.now; Date.now = function () { return now.call(Date) + 31000; }; }")
        page.wait_for_timeout(500)
        if how.startswith("types"):
            enter(page, "r_plain", "S-77")
        else:
            click(page, "#i-r_plain")
            (page.focus("#i-r_plain"), page.keyboard.press("Tab"))
            settle(page)
        t(f"recorded: the value is recorded in another tab and the person {how}: found", "P5", "page", "green: ✓ Found (record 4).", message(page, "r_plain"))
        t(f"recorded: ...{how}: the form can be saved", "P5", "save", True, saved(page))


@part
def bypass(page):
    """Every way a save leaves the page, with a value that is not found and "blockSave":"hard"."""
    ways = {
        "Save & Exit": lambda: click(page, "#submit-btn-saverecord"),
        "Save & Stay": lambda: click(page, "#submit-btn-savecontinue"),
        "a double click": lambda: (click(page, "#submit-btn-saverecord"), click(page, "#submit-btn-saverecord", 2)),
        "Enter in the field": lambda: (page.focus("#i-r_plain"), page.keyboard.press("Enter")),
        "Enter in another field": lambda: (page.focus("#i-other"), page.keyboard.press("Enter")),
        "Enter twice, fast": lambda: ((page.focus("#i-r_plain"), page.keyboard.press("Enter")), page.keyboard.press("Enter")),
        "dataEntrySubmit called by name": lambda: page.evaluate("dataEntrySubmit('submit-btn-saverecord')"),
    }
    for how, do in ways.items():
        fresh()
        open_form(page, "clerk")
        enter(page, "r_plain", "S-9")
        do()
        page.wait_for_timeout(700)
        t(f"bypass: {how}: the save is held", "P5", "save", "FORM", page.inner_text("#saved"))
    # Typed and saved at once, before the field is left.
    fresh()
    open_form(page, "clerk")
    enter(page, "r_plain", "S-9", leave=False)
    (page.focus("#i-r_plain"), page.keyboard.press("Enter"))
    page.wait_for_timeout(1200)
    t("bypass: typed and Enter at once: the save waits for the answer and is held", "P5", "save", "FORM", page.inner_text("#saved"))
    fresh()
    open_form(page, "clerk")
    enter(page, "r_plain", "S-2", leave=False)
    (page.focus("#i-r_plain"), page.keyboard.press("Enter"))
    wait_saved(page, 4)
    t("bypass: ...and goes through by itself when the value is found", "P5", "save", "S-2", stored(1, "r_plain"))


@part
def slow_network(page):
    """Answers that come late, not at all, broken, or in the wrong order."""
    def with_route(handler, value="S-9"):
        fresh()
        open_form(page, "clerk")
        page.route("**/ajax*", handler)
        try:
            enter(page, "r_plain", value, leave=False)
            t0 = time.time()
            click(page, "#submit-btn-saverecord")
            return round(time.time() - t0, 1) if wait_saved(page, 6) else None
        finally:
            page.unroute("**/ajax*")
    s = with_route(lambda r: None)
    t("network: no answer: the save goes on by itself after about 1.5 seconds (docs 2779)", "P5", "save", True, s is not None and 1.2 <= s <= 3.0)
    t("network: an error 500: the save goes through", "P5", "save", True, with_route(lambda r: r.fulfill(status=500, body="error")) is not None)
    t("network: an HTML page (a login page, a lost token): the save goes through", "P5", "save", True, with_route(lambda r: r.fulfill(status=200, content_type="text/html", body="<!DOCTYPE html><title>Log in</title>")) is not None)
    t("network: cut off: the save goes through", "P5", "save", True, with_route(lambda r: r.abort()) is not None)
    # What the person reads after each.
    for name, handler, want in [("an error 500", lambda r: r.fulfill(status=500, body="error"), "amber: ⚠ Could not check this value just now."),
                                ("an HTML page", lambda r: r.fulfill(status=200, content_type="text/html", body="<!DOCTYPE html>"), "amber: ⚠ Could not check this value just now."),
                                ("cut off", lambda r: r.abort(), "amber: ⚠ Could not check this value just now.")]:
        fresh()
        open_form(page, "clerk")
        page.route("**/ajax*", handler)
        enter(page, "r_plain", "S-3")
        t(f"network: {name}: the message", "P5", "page", want, message(page, "r_plain"))
        page.unroute("**/ajax*")
        enter(page, "r_plain", "S-2")
        enter(page, "r_plain", "S-3")
        t(f"network: {name}: typed again once the network is back, the value is checked", "P5", "page", GREEN3, message(page, "r_plain"))
    # The first answer arrives after the second.
    fresh()
    open_form(page, "clerk")
    held = []

    def order(route):
        if "S-9" in route.request.post_data and not held:
            held.append(route)
        else:
            route.continue_()
    page.route("**/ajax*", order)
    enter(page, "r_ret", "S-9", leave=False)
    (page.focus("#i-r_ret"), page.keyboard.press("Tab"))
    page.wait_for_timeout(200)
    click(page, "#i-r_ret")
    (page.focus("#i-r_ret"), page.keyboard.press("Control+a"))
    page.keyboard.type("S-2")
    (page.focus("#i-r_ret"), page.keyboard.press("Tab"))
    page.wait_for_timeout(300)
    if held:
        held[0].continue_()
    page.wait_for_timeout(400)
    page.unroute("**/ajax*")
    t("network: an old answer that lands last changes nothing", "P5", "page", ["green: ✓ Found (record 2).", "02-02-1992"], [message(page, "r_ret"), page.input_value("#i-got_dob")])


@part
def copied_values_on_screen(page):
    """The copied fields follow the value."""
    vals = lambda: [page.input_value("#i-got_dob"), page.input_value("#i-got_sex")]
    fresh()
    open_form(page, "clerk")
    enter(page, "r_ret", "S-2")
    a = vals()
    enter(page, "r_ret", "S-3")
    b = vals()
    enter(page, "r_ret", "S-9")
    c = vals()
    enter(page, "r_ret", "S-3")
    enter(page, "r_ret", "")
    t("copy: found, found, not found, blank", "P5", "page", [["02-02-1992", "2"], ["03-03-1993", "1"], ["", ""], ["", ""]], [a, b, c, vals()])
    enter(page, "r_ret", "S-2")
    t("copy: saved as the entry holds it", "P5", "save", [True, "1992-02-02"], [saved(page), stored(1, "got_dob")])
    # The entry changes while the page is open.
    open_form(page, "clerk")
    put("2", dob="1999-09-09")
    page.wait_for_timeout(300)
    enter(page, "other", "x")
    saved(page)
    t("copy: the entry changed while the page was open: the save writes what it holds now (docs 2486)", "P5", "save", "1999-09-09", stored(1, "got_dob"))
    # A person who may not read the entry opens the form and saves it.
    open_form(page, "clerk_dag")
    put("2", dob="2001-01-01")
    enter(page, "other", "y")
    saved(page)
    t("copy: a later save by a person of another group does not bring in the new value", "P6", "save", "1999-09-09", stored(1, "got_dob"))


@part
def looks(page):
    """The message on a phone, zoomed, by keyboard and for a screen reader."""
    fresh()
    page.set_viewport_size({"width": 375, "height": 720})
    open_form(page, "clerk")
    enter(page, "r_plain", "S-9")
    w = page.evaluate("""() => { var m = document.querySelector('#r_plain-tr [role], #r_plain-tr [aria-live]') || document.querySelector('#r_plain-tr td.data div');
        var r = m.getBoundingClientRect(); return [document.documentElement.scrollWidth <= 375, r.right <= 375, m.getAttribute('role') || m.getAttribute('aria-live')]; }""")
    t("looks: 375 pixels wide: the message fits and the page does not scroll sideways", "P5", "page", [True, True], w[:2])
    t("looks: the message is announced", "P5", "page", True, w[2] in ("status", "alert", "polite", "assertive"))
    page.set_viewport_size({"width": 640, "height": 400})   # 1280 by 800 at 200 %
    t("looks: 200 % zoom: no sideways scrolling", "P5", "page", True, page.evaluate("document.documentElement.scrollWidth <= 640"))
    page.set_viewport_size({"width": 1280, "height": 800})
    t("looks: the field is marked invalid and described by the message", "P5", "page", [True, True], page.evaluate(
        """() => { var i = document.getElementById('i-r_plain'), d = (i.getAttribute('aria-describedby') || '').split(/\\s+/).map(function(x){ return document.getElementById(x); }).filter(Boolean);
        return [i.getAttribute('aria-invalid') === 'true', d.some(function(x){ return x.textContent.indexOf('not saved where') >= 0; })]; }"""))
    # The held save speaks through the browser's own dialog, which takes the focus by itself (main() accepts it).
    DIALOGS.clear()
    page.focus("#submit-btn-saverecord")
    page.keyboard.press("Enter")
    page.wait_for_timeout(1500)
    t("looks: the held save says why, once, and names the field by its label", "P5", "page", [1, True, True],
      [len(DIALOGS), any("Cannot save yet" in x for x in DIALOGS), any("Label of r_plain" in x for x in DIALOGS)])
    t("looks: after it the focus is on the field", "P5", "page", "i-r_plain", page.evaluate("document.activeElement.id"))


@part
def limit_of_questions(page):
    """30 lookups on one form, five forms in a minute: values the record holds do not use up the limit of 120."""
    fresh()
    put("1", **{f"m_{i}": f"V-{i}" for i in range(30)})
    counts = []
    for n in range(5):
        # a new record each time holds other values
        put("1", **{f"m_{i}": f"V-{n}-{i}" for i in range(30)})
        open_form(page, "clerk", many="30", sess="one")
        settle(page)
        txt = [message(page, f"m_{i}") for i in range(30)]
        counts.append([sum("not saved where" in x for x in txt), sum("too many checks" in x for x in txt)])
        ok = saved(page)
        t(f"limit: form {n + 1} of 30 lookups is saved", "P5", "save", True, ok)
    t("limit: five forms opened one after another, 150 values their records hold: all are answered (README 1188)", "P5", "page", [[30, 0]] * 5, counts)


def start_browser(p):
    """A browser that opens the form. With little memory free Chromium can start
    and then never ask the server for a page. Such a browser is replaced before
    the first check, and the run says so; no check is asked twice."""
    import psutil
    before = {c.pid for c in psutil.Process().children(recursive=True)}
    for _ in range(4):
        b = p.chromium.launch(args=["--disable-gpu", "--disable-renderer-backgrounding", "--disable-background-timer-throttling"])
        page = b.new_page()
        try:
            page.goto(f"{URL}/page?who=clerk&rec=1", timeout=25000)
            return page
        except Exception:
            print("     the browser did not open a page in 25 seconds: another one is started", flush=True)
            for c in psutil.Process().children(recursive=True):
                if c.pid not in before and "chrom" in c.name().lower():
                    try:
                        c.kill()
                    except psutil.Error:
                        pass
    raise SystemExit("no browser opened the form")


def main():
    env = dict(os.environ, UV_STATE=STATE)
    srv = subprocess.Popen(["php", "-d", "zend_extension=opcache", "-d", "opcache.enable=1", "-d", "opcache.enable_cli=1", "-S", f"127.0.0.1:{PORT}", os.path.join(HERE, "rights_exists_server.php")], env=env, stdout=subprocess.DEVNULL, stderr=open(os.path.join(os.path.dirname(STATE), "server.log"), "w"))
    try:
        for _ in range(50):
            try:
                urllib.request.urlopen(f"{URL}/page?who=clerk").read()
                break
            except Exception:
                time.sleep(0.1)
        with sync_playwright() as p:
            # One page for every part: a browser for each part left processes behind.
            page = start_browser(p)
            page.set_default_timeout(120000)
            page.set_default_navigation_timeout(120000)
            page.on("pageerror", lambda e: print("     page error:", e))
            page.on("dialog", lambda d: (DIALOGS.append(d.message), d.accept()))
            for fn in PARTS:
                if ONLY and ONLY.lower() not in fn.__name__:
                    continue
                print("==", (fn.__doc__ or fn.__name__).strip().splitlines()[0], flush=True)
                page.set_viewport_size({"width": 1280, "height": 720})
                page.unroute_all()
                try:
                    fn(page)
                except Exception as e:
                    global failed
                    failed += 1
                    print("     stopped:", str(e)[:300], flush=True)
            finish(srv)
    finally:
        finish(srv)


def finish(srv):
    """The result, then out: closing the browser can hang on this machine, so the
    processes this run started are stopped by their own ids."""
    import psutil
    try:
        log = open(os.path.join(os.path.dirname(STATE), "server.log"), encoding="utf-8", errors="replace").read()
        bad = [x for x in log.splitlines() if re.search(r"Fatal|Warning|Notice|Deprecated|Uncaught", x)]
        if bad:
            print("server:", bad[:5])
        print(f"\n{passed} passed, {failed} failed", flush=True)
    finally:
        for c in psutil.Process().children(recursive=True):
            try:
                c.kill()
            except psutil.Error:
                pass
        os._exit(1 if failed else 0)


main()
