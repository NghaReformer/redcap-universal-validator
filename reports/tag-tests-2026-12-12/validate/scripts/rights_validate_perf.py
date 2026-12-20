"""Server times for perf.csv: page load, save audit and scan. Run it only while holding the bench slot.
  python tests/rights_validate_perf.py [rounds]          prints CSV rows"""
import json, os, statistics, subprocess, sys
T = os.path.dirname(os.path.abspath(__file__)); N = int(sys.argv[1]) if len(sys.argv) > 1 else 9
def run(jobs): return json.loads(subprocess.run(["php", os.path.join(T, "rights_validate_page.php")], input=json.dumps({"batch": jobs}), capture_output=True, text=True, encoding="utf-8").stdout)
def many(n, ann): return {"record_id": {"ann": ""}, **{f"id{i}": {"ann": ann if i % 2 else ann.replace('"hard"', '"off"')} for i in range(n)}}
A = '@UVALIDATE={"pattern":"FC[0-9]-[0-9]{4}[A-Z]","blockSave":"hard"}'
def row(what, size, ms, q, b): print(f"{what},{size},{statistics.median(ms):.1f},{sorted(ms)[min(len(ms) - 1, int(len(ms) * .95))]:.1f},{q},{b}", flush=True)
print("what,size,ms_median,ms_p95,queries,bytes")
for n in (50, 500, 2000):
    d = many(n, A); vals = {f"id{i}": "FC1-0589D" if i % 10 == 0 else "FC1-0589C" for i in range(n)}
    o = run([{"dict": d, "data": {"1": {"351": vals}}, "save": True}] * (N + 1))[1:]        # the first one loads the code
    cfg = len(json.dumps(o[0]["cfg"], separators=(",", ":")))
    row("server: page load", f"{n} ID fields", [x["ms"] for x in o], o[0]["queries"], cfg); row("server: save audit", f"{n} ID fields", [x["saveMs"] for x in o], o[0]["saveQueries"], "")
    distinct = {k: dict(f, ann=f["ann"] and f["ann"][:-1] + f',"note":"{k}"' + "}") for k, f in d.items()}
    o = run([{"dict": distinct, "data": {"1": {"351": vals}}, "save": True}] * (N + 1))[1:]
    row("server: page load, every tag different", f"{n} ID fields", [x["ms"] for x in o], o[0]["queries"], len(json.dumps(o[0]["cfg"], separators=(",", ":")))); row("server: save audit, every tag different", f"{n} ID fields", [x["saveMs"] for x in o], o[0]["saveQueries"], "")
for recs, n in ((100, 20), (1000, 20)):
    data = {str(r): {"351": {f"id{i}": "FC1-0589D" if (r + i) % 50 == 0 else "FC1-0589C" for i in range(n)}} for r in range(1, recs + 1)}
    o = run([{"dict": many(n, A), "data": data, "scan": True, "nohtml": True}] * 4)[1:]
    row("server: scan", f"{recs} records x {n} ID fields", [x["scanMs"] for x in o], "", "")
