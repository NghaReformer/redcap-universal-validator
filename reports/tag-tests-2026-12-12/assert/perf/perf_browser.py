"""perf_browser.py - what @UVASSERT costs in a real Chromium as the form grows.

Reads pages.json of perf_server.php and measures, per page: the
engine's start (parse and first run of every rule), one change of the field most
rules read, one key press in it, and the work the 400 ms poll does on an idle page.
Writes rows: what,size,ms_median,ms_p95,queries,bytes.

  python perf_browser.py DIR [--engine engine.min.js] [--rounds 15]

Run it alone on the machine: timings under load are noise.
"""
import argparse, csv, html, json, os, statistics, sys
from playwright.sync_api import sync_playwright

ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..', '..'))
ap = argparse.ArgumentParser()
ap.add_argument('dir'); ap.add_argument('--engine', default='engine.min.js'); ap.add_argument('--rounds', type=int, default=15)
A = ap.parse_args()
sys.stdout.reconfigure(encoding='utf-8')
PAGES = json.load(open(os.path.join(A.dir, 'pages.json'), encoding='utf-8'))
ENGINE = open(os.path.join(ROOT, 'js', A.engine), encoding='utf-8').read()
OUT = []


def row(what, size, ms, size_bytes=''):
    ms = sorted(ms)
    med, p95 = statistics.median(ms), ms[int(round(0.95 * (len(ms) - 1)))]
    OUT.append([what, size, round(med, 2), round(p95, 2), '', size_bytes])
    print(f'{what:44} {size:62} median {med:9.2f} ms  p95 {p95:9.2f} ms', flush=True)


# a timer's callback is the module's only work outside an event: its time is added up
TIMERS = """window.__busy=0; window.__calls=0; for(const k of ['setTimeout','setInterval','requestAnimationFrame']){const o=window[k].bind(window);
 window[k]=(f,...a)=>o((...x)=>{const t=performance.now(); try{return f(...x)}finally{window.__busy+=performance.now()-t; window.__calls++;}},...a);}"""
ACT = """async ([name,value,kind])=>{const el=document.getElementsByName(name)[0];
 window.__busy=0; el.focus(); const t=performance.now(); el.value=value;
 el.dispatchEvent(new Event('input',{bubbles:true})); if(kind==='change') el.dispatchEvent(new Event('change',{bubbles:true}));
 const sync=performance.now()-t; await new Promise(r=>setTimeout(r,700)); return [sync, window.__busy];}"""


def page_html(p):
    rows = []
    for name, value, tag in p['elements']:
        v = html.escape(value, quote=True)
        box = f'<textarea name="{name}">{v}</textarea>' if tag == 'textarea' else f'<input type="text" name="{name}" value="{v}">'
        rows.append(f'<tr id="{name}-tr" sq_id="{name}"><td class="labelrc">Label {name}</td><td class="data">{box}</td></tr>')
    return ('<!DOCTYPE html><html lang="en"><head><title>t</title></head><body><form id="form" name="form" onsubmit="return false"><table>'
            + ''.join(rows) + '</table><button name="submit-btn-saverecord">Save</button></form>'
            + f'<script type="application/json" id="inspire-validator-config">{p["config"]}</script></body></html>')


with sync_playwright() as pw:
    b = pw.chromium.launch()
    page = b.new_page()
    page.add_init_script(TIMERS)
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    for p in PAGES:
        path = os.path.abspath(os.path.join(A.dir, 'page.html'))
        with open(path, 'w', encoding='utf-8') as f:
            f.write(page_html(p))
        url = 'file:///' + path.replace(os.sep, '/').replace(' ', '%20')
        boot = []
        for _ in range(max(3, A.rounds // 3)):
            page.goto(url)     # a new window: no timer of the page before
            boot.append(page.evaluate('(src)=>{const s=document.createElement("script"); s.textContent=src;'
                                      ' const t=performance.now(); document.body.appendChild(s); return performance.now()-t}', ENGINE))
        page.wait_for_timeout(600)
        size = f'{p["name"]} ({p["rules"]} rules)'
        row('page start: engine, parse and first run', size, boot, len(p['config']))
        for kind in ('change', 'input'):
            sync, later = [], []
            for i in range(A.rounds):
                s, t = page.evaluate(ACT, [p['probe'], str(5000 + i) if i % 2 else '1', kind])
                sync.append(s); later.append(s + t)
            row(f'one {"change" if kind == "change" else "key press"}, in the event', size, sync)
            row(f'one {"change" if kind == "change" else "key press"}, with the timers of 0.7 s', size, later)
        page.evaluate('()=>{window.__busy=0}')
        page.wait_for_timeout(4000)
        row('idle page, work per second', size, [page.evaluate('()=>window.__busy/4')])
        if p['name'].startswith('notes'):
            big = 'x' * 1_000_000
            t = [page.evaluate(ACT, [p['probe'], big + str(i), 'change']) for i in range(3)]
            row('one change to 1,000,000 characters', size, [a + c for a, c in t])
        n = page.evaluate('()=>document.querySelectorAll("[id^=uvalidate-msg-]").length')
        if n == 0:
            print('no message box: the engine did not start', p['name'], errors); os._exit(1)
    if errors:
        print('page errors:', errors[:5])
    with open(os.path.join(A.dir, 'perf_browser.csv'), 'w', newline='', encoding='utf-8') as f:
        csv.writer(f).writerows(OUT)
    sys.stdout.flush()
    os._exit(0)     # browser.close() can hang on this machine
