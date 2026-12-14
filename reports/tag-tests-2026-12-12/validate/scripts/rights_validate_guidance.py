"""Does the format message point at the right character? Random patterns and wrong values; the judge is the small matcher below, which also tells
whether a text can still become an ID.
  python tests/rights_validate_guidance.py [patterns] [seed]"""
import os, random, re, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__))); from rights_validate_probe import probe
N = int(sys.argv[1]) if len(sys.argv) > 1 else 300; R = random.Random(int(sys.argv[2]) if len(sys.argv) > 2 else 1)
ATOMS = ["[A-Z]", "[0-9]", "FC", "TB", "-", "A", "[AB]", "[1-4]", "\\d", "[A-Z0-9]"]; Q = ["", "", "", "{2}", "{3}", "?", "{1,3}", "+", "{2,4}"]
CH = "ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-"
def chars(a): return CH if a == "\\w" else re.sub("[^%s]" % re.escape("0123456789"), "", CH) if a == "\\d" else "".join(c for c in CH if re.fullmatch(a, c))
class Pat:
    """Text of a pattern and a matcher for it: ends(s, i) -> (end positions, True when the text ran out while more could follow)."""
    def __init__(self, d=0):
        self.items = []
        for _ in range(R.randint(2, 4)):
            if d or R.random() < .75:
                a = R.choice(ATOMS); q = R.choice(Q) if a not in ("FC", "TB") else ""; self.items.append((a, q, [chars(c) for c in a] if a in ("FC", "TB") else [chars(a)]))
            else: self.items.append(([Pat(1) for _ in range(R.choice([1, 2, 3]))], R.choice(["", "", "?"]), None))
        self.text = "".join((i[0] if i[2] else "(?:" + "|".join(x.text for x in i[0]) + ")") + i[1] for i in self.items)
    def one(self, it, s, i):
        if it[2] is None:
            e, alive = set(), False
            for x in it[0]: a, b = x.ends(s, i); e |= a; alive |= b
            return e, alive
        for cs in it[2]:
            if i >= len(s): return set(), True
            if s[i] not in cs: return set(), False
            i += 1
        return {i}, False
    def ends(self, s, i):
        at, alive = {i}, False
        for it in self.items:
            lo, hi = {"": (1, 1), "?": (0, 1), "+": (1, 99)}.get(it[1]) or ([int(x) for x in it[1][1:-1].split(",")] * 2)[:2]
            done = set(at) if lo == 0 else set(); now = set(at)
            for k in range(1, hi + 1):
                nxt = set()
                for j in now: e, b = self.one(it, s, j); nxt |= e; alive |= b
                now = nxt
                if k >= lo: done |= now
                if not now: break
            at = done
        return at, alive
    def full(self, s): return len(s) in self.ends(s, 0)[0]
    def viable(self, s): e, alive = self.ends(s, 0); return alive or len(s) in e
rows, meta = [], []
for _ in range(N):
    p = Pat(); rx = re.compile(p.text, re.ASCII); vals = set()
    for _ in range(6):
        v = ""
        for _ in range(R.randint(1, 9)):      # grow along the pattern, then go wrong
            c = [x for x in "ABCFTZ0149-" if p.viable(v + x)]
            if not c or R.random() < .12: v += R.choice("ABCFTZ0149-"); break
            v += R.choice(c)
        assert p.full(v) == bool(rx.fullmatch(v)), (p.text, v)
        if v and not p.full(v): vals.add(v)
    if vals: rows.append(('@UVALIDATE={"algorithm":"none","pattern":"' + p.text.replace("\\", "\\\\") + '"}', {}, sorted(vals))); meta += [(p, v) for v in sorted(vals)]
out = probe(rows); wrong = {}; seen = {}
for (p, v), r in zip(meta, out):
    t = r["text"]; m = re.search(r"error at character (\d+)", t)
    good = len(v)
    while good and not p.viable(v[:good]): good -= 1        # the longest part that can still become an ID
    if m: kind = "position"; ok = int(m.group(1)) == good + 1
    elif "incomplete" in t or "remaining" in t: kind = "incomplete"; ok = good == len(v)
    elif "onfiguration" in t: kind = "refused"; ok = True
    else: kind = "other"; ok = True
    seen[kind] = seen.get(kind, 0) + 1
    if not ok: wrong.setdefault(kind, []).append((p.text, v, good + 1 if good < len(v) else "more characters", t[:170]))
if os.environ.get("UV_SHOW"): print("\n".join(sorted({re.sub(r"[^ ]*\d[^ ]*", "#", x["text"])[:150] for x in out if "error at" not in x["text"]})[:25]))
print("messages", seen, "| wrong", {k: len(x) for k, x in wrong.items()})
for k, x in wrong.items():
    for w in sorted(x, key=lambda w: len(w[0]))[:7]: print(k, "| pattern", w[0], "| typed", w[1], "| truth:", w[2], "| said:", w[3])
