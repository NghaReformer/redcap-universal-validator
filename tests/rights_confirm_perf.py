"""rights_confirm_perf.py - how the cost of @UVCONFIRM grows: the page (start, one
key press, one change, one DOM change) in a real Chromium, and the server (page
build, save audit) in PHP. Writes perf.csv rows: what,size,ms_median,ms_p95,queries,bytes.

  python tests/rights_confirm_perf.py [--csv FILE] [--engine js/engine.min.js]

Run it alone on the machine: timings under load are noise.
"""
import csv
import json
import os
import statistics
import subprocess
import sys

from playwright.sync_api import sync_playwright

import rights_confirm_rig as rig

OUT = []
CLERK = {'user': 'clerk', 'rights': {'forms': {'t_main': '130'}, 'group_id': None, 'expiration': ''}}


def row(what, size, ms, queries='', size_bytes=''):
    ms = sorted(ms)
    med, p95 = statistics.median(ms), ms[min(len(ms) - 1, int(round(0.95 * (len(ms) - 1))))]
    OUT.append([what, size, round(med, 3), round(p95, 3), queries, size_bytes])
    print(f'{what:62} {size:>26} median {med:9.2f} ms  p95 {p95:9.2f} ms  {size_bytes}', flush=True)


def spec(fields, pairs, state='blank', pipes=0):
    """A form of `fields` fields, `pairs` of them confirmed; state: blank, first (each first saved, no second), equal."""
    dd, values = {}, {}
    for i in range(pairs):
        dd[f'a{i}'] = {'label': f'Entry {i}'}
        dd[f'b{i}'] = {'label': f'Entry {i} again', 'ann': f'@UVCONFIRM=[a{i}]'}
        if state != 'blank':
            values[f'a{i}'] = f'6771{i:05d}'
        if state == 'equal':
            values[f'b{i}'] = f'6771{i:05d}'
    for i in range(pipes):
        dd[f'p{i}'] = {'label': f'You typed [a{i % max(1, pairs)}]', 'type': 'descriptive'}
    for i in range(fields - len(dd)):
        dd[f'x{i}'] = {'label': f'Field {i}'}
    return {'form': 't_main', 'dd': dd, 'values': values, 'person': CLERK}


MEASURE = """async ([name, value, n, kind]) => {
  const el=document.getElementsByName(name)[0], out=[];
  const settle=()=>new Promise(r=>{const c=new MessageChannel(); c.port1.onmessage=()=>r(); c.port2.postMessage(0)});
  for(let i=0;i<n;i++){
    await new Promise(r=>setTimeout(r,5));
    const t=performance.now();
    if(kind==='key'){ el.focus(); el.value=value+String(i); el.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertText'})); }
    else if(kind==='change'){ el.value=value+String(i%2); el.dispatchEvent(new Event('input',{bubbles:true})); el.dispatchEvent(new Event('change',{bubbles:true})); el.dispatchEvent(new Event('blur')); }
    else if(kind==='dom'){ const d=document.createElement('span'); d.textContent='x'; document.body.appendChild(d); }
    else if(kind==='branch'){ window.doBranching(); }
    await settle(); document.body.offsetHeight; await settle();
    out.push(performance.now()-t);
    if(kind==='dom') document.body.lastChild.remove();
  }
  return out; }"""


def page_costs(R, label, sp, n=15):
    c = rig.config(sp)
    cfg = c['cfg']
    size = f'{len(sp["dd"])} fields, {len(cfg["rules"])} pairs'
    body = rig.page_html(sp, cfg).replace('<script src="/engine.js">', '<script>window.__t0=performance.now()</script><script src="/engine.js">')
    body = body.replace('</body>', "<script>document.addEventListener('DOMContentLoaded',()=>{document.body.offsetHeight;window.__t1=performance.now()})</script></body>")
    bare = body.replace(json.dumps(cfg).replace('</', '<\\/'), json.dumps({**cfg, 'rules': []}))
    starts = {'with': [], 'without': []}
    p = None
    for i in range(5):
        for k, h in (('without', bare), ('with', body)):
            q = R.open(sp, cfg=cfg, html_text=h)
            starts[k].append(q.evaluate('__t1-__t0'))
            if p is not None and k == 'with':
                pass
            p = q
    row(f'page start, {label}', size, starts['with'], '', len(json.dumps(cfg)))
    row(f'page start with no rule, {label}', size, starts['without'])
    first = 'a0'
    row(f'one key in a second entry, {label}', size, p.evaluate(MEASURE, ['b0', '677', n, 'key']))
    row(f'one key in an unrelated field, {label}', size, p.evaluate(MEASURE, ['before' if 'before' in sp['dd'] else 'x0', 'q', n, 'key']) if 'x0' in sp['dd'] else [0])
    row(f'leave a second entry (change, blur), {label}', size, p.evaluate(MEASURE, ['b0', '677', n, 'change']))
    row(f'leave a first entry (change, blur), {label}', size, p.evaluate(MEASURE, [first, '677', n, 'change']))
    if 'x0' in sp['dd']:
        row(f'leave an unrelated field, {label}', size, p.evaluate(MEASURE, ['x0', 'q', n, 'change']))
    row(f'any element added to the page, {label}', size, p.evaluate(MEASURE, ['a0', '', n, 'dom']))
    row(f'one doBranching() of REDCap, {label}', size, p.evaluate(MEASURE, ['a0', '', n, 'branch']))


def server(fields, pairs):
    sp = spec(fields, pairs, 'first')
    ms, b = [], 0
    for _ in range(5):
        c = rig.config(sp)
        ms.append(c['ms'])
        b = c['bytes']
    row('server: page configuration built (PHP, first request)', f'{fields} fields, {pairs} pairs', ms, '', b)


def main():
    if '--engine' in sys.argv:
        rig.ENGINE = sys.argv[sys.argv.index('--engine') + 1]
    for f, k in ((50, 25), (500, 250), (2000, 1000), (2000, 10)):
        server(f, k)
    with sync_playwright() as pw:
        R = rig.Rig(pw)
        page_costs(R, 'blank form', spec(50, 25))
        page_costs(R, 'blank form', spec(500, 250))
        page_costs(R, 'blank form', spec(2000, 1000), n=8)
        page_costs(R, '100 confirmed fields, blank', spec(500, 100))
        page_costs(R, '100 confirmed fields, each first hidden', spec(500, 100, 'first'))
        page_costs(R, '100 confirmed fields, each first hidden, 100 piped copies', spec(500, 100, 'first', 100))
        page_costs(R, 'each first hidden', spec(50, 25, 'first'))
        page_costs(R, 'each first hidden', spec(500, 250, 'first'))
        page_costs(R, 'each first hidden', spec(2000, 1000, 'first'), n=5)
        if '--csv' in sys.argv:
            with open(sys.argv[sys.argv.index('--csv') + 1], 'w', newline='', encoding='utf-8') as h:
                w = csv.writer(h)
                w.writerow(['what', 'size', 'ms_median', 'ms_p95', 'queries', 'bytes'])
                w.writerows(OUT)
        sys.stdout.flush()
        os._exit(0)


if __name__ == '__main__':
    sys.stdout.reconfigure(encoding='utf-8')
    main()
