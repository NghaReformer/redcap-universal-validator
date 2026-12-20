"""Runs a list of tags and values through the page engine and the save audit.
  probe([(tag text, {"type": ..}, [values])]) -> [(tag, value, server, page, text)]"""
import json, os, subprocess, sys
T = os.path.dirname(os.path.abspath(__file__))
def run(cmd, data):
    o = subprocess.run(cmd, input=json.dumps(data), capture_output=True, text=True, encoding="utf-8")
    try: return json.loads(o.stdout)
    except Exception: raise SystemExit(str(cmd) + o.stdout[:800] + o.stderr[:2000])
def probe(rows, opts=None, extra=None, extravals=None, survey=False):
    jobs, flat = [], []
    for ann, more, vals in rows:
        for v in vals:
            jobs.append({"dict": {"record_id": {"ann": ""}, "x": {"ann": ann, **more}, **(extra or {})}, "data": {"1": {"351": {"record_id": "1", "x": v, **(extravals or {})}}}, "save": True, "scan": True, "nohtml": 1, "survey": survey, "opts": opts or {}})
            flat.append((ann, v))
    out = []
    for at in range(0, len(jobs), 200):
        part = jobs[at:at + 200]
        php = run(["php", os.path.join(T, "rights_validate_page.php")], {"batch": part})
        js = run(["node", os.path.join(T, "rights_validate_engine.cjs")], [{"cfg": o["cfg"] or {"rules": []}, "values": j["data"]["1"]["351"]} for j, o in zip(part, php)])
        for (ann, v), o, e in zip(flat[at:at + 200], php, js):
            log = [l for l in o["save"] if " x: " in l or l.startswith("uvalidate")]
            out.append({"ann": ann, "v": v, "server": log, "scan": o["scan"], "page": e["x"]["bad"] if "x" in e else e, "text": e["x"]["text"] if "x" in e else "", "cfg": o["cfg"]})
    return out
def show(rows, **k):
    for r in probe(rows, **k): print(r["ann"][:150], "|", json.dumps(r["v"], ensure_ascii=False)[:60], "| server", "; ".join(r["server"])[:230] or "-", "| page", r["page"], r["text"][:230])
