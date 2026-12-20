"""rights_exists_page_perf.py - what @UVEXISTS costs the page, on forms of 50, 500 and 2,000 fields.

Prints a line "PERF,<what>,<size>,<median ms>,<p95 ms>,<requests>,<bytes>" per measurement.
Uses the server of rights_exists_server.php. Run it alone on the machine.
"""
import os, statistics, subprocess, sys, tempfile, time, urllib.request
from playwright.sync_api import sync_playwright

HERE = os.path.dirname(os.path.abspath(__file__))
PORT = int(os.environ.get("UV_PORT", "8151"))
URL = f"http://127.0.0.1:{PORT}"
STATE = os.path.join(tempfile.mkdtemp(prefix="uvexists"), "state.json")
CHANGE = """(f) => { var el = document.getElementById('i-' + f), out = [];
  for (var i = 0; i < 25; i++) { el.value = 'Q-' + i; var t = performance.now();
    el.dispatchEvent(new Event('input', {bubbles: true})); el.dispatchEvent(new Event('change', {bubbles: true})); out.push(performance.now() - t); }
  return out; }"""


def row(what, size, ms, requests="", size_bytes=""):
    ms = sorted(ms)
    print(f"PERF,{what},{size},{statistics.median(ms):.1f},{ms[min(len(ms) - 1, int(len(ms) * 0.95))]:.1f},{requests},{size_bytes}", flush=True)


srv = subprocess.Popen(["php", "-d", "zend_extension=opcache", "-d", "opcache.enable_cli=1", "-S", f"127.0.0.1:{PORT}", os.path.join(HERE, "rights_exists_server.php")],
                       env=dict(os.environ, UV_STATE=STATE), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(100):
        try:
            urllib.request.urlopen(f"{URL}/page?who=clerk").read()
            break
        except Exception:
            time.sleep(0.2)
    with sync_playwright() as p:
        b = p.chromium.launch(args=["--disable-gpu"])
        for size in (50, 500, 2000):
            for label, many, plain in (("5 lookups", 5, size - 5), ("a lookup on every tenth field", size // 10, size - size // 10), ("a lookup on every field", size, 0)):
                first, boot, asked, conf = [], [], [], 0
                page = b.new_page()
                page.set_default_timeout(120000)
                page.set_default_navigation_timeout(120000)
                for i in range(5):
                    page.goto(f"{URL}/page?who=clerk&sess={time.time()}&many={many}&plain={plain}")
                    page.wait_for_load_state("load")
                    e, d, conf = page.evaluate("""() => { var m = performance.getEntriesByName('uv1')[0].startTime - performance.getEntriesByName('uv0')[0].startTime, n = performance.getEntriesByType('navigation')[0];
                        return [m, n.domContentLoadedEventEnd - n.domContentLoadedEventStart, document.getElementById('inspire-validator-config').textContent.length]; }""")
                    first.append(e)
                    boot.append(d)
                row(f"page: from the module's first line to the engine's end, the form drawn in between, {label}", size, first, "", conf)
                row(f"page: first run of the engine, {label}", size, boot, "", conf)
                row(f"page: one change event on a lookup, {label}", size, page.evaluate(CHANGE, "m_0"))
                row(f"page: one change event on a field with no rule, {label}", size, page.evaluate(CHANGE, "other"))
                page.close()
        # Closing the browser can hang on Windows: the processes this run started are stopped by their own ids.
        import psutil
        for c in psutil.Process().children(recursive=True):
            try:
                c.kill()
            except psutil.Error:
                pass
        os._exit(0)
finally:
    srv.terminate()
