"""Random @UVALIDATE tags and values: the page (engine.js) and the save audit (PHP)
must give the same answer for the same saved text.
  python tests/rights_validate_fuzz.py [pages] [seed]   default 200 pages of 40 fields
Prints every disagreement, at most 40."""
import json, os, random, subprocess, sys, string
T = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, T)
from rights_validate_algorithms import ALG
PAGES = int(sys.argv[1]) if len(sys.argv) > 1 else 200
SEED = int(sys.argv[2]) if len(sys.argv) > 2 else 1
R = random.Random(SEED); D = "0123456789"; A36 = D + string.ascii_uppercase
ALGOS = ["iso7064_mod37_36", "iso7064_mod11_10", "iso7064_mod97_10", "iso7064_mod11_2", "iso7064_mod37_2", "iso7064_letters1", "iso7064_letters2", "damm", "verhoeff", "luhn", "gs1_mod10", "aba_mod10", "mrz_mod10", "weighted_mod11"]
DIGITS = {a for a in ALGOS if not a.endswith(("37_36", "37_2", "letters1", "letters2"))}
def hyb(v, M):
    P = M
    for j, a in enumerate(v):
        S = P % (M + 1) + a
        if j == len(v) - 1: return S % M == 1
        P = (S % M or M) * 2
def mint36(p):                                     # the one check character of Mod 37,36
    return next(p + c for c in A36 if hyb([A36.index(x) for x in (p + c).replace('-', '')], 36))
def luhn(p):
    return next(p + c for c in D if sum((lambda d: d // 10 + d % 10)(int(x) * (2 if i % 2 else 1)) for i, x in enumerate(reversed(p + c))) % 10 == 0)
ODD = [" ", "​", "﻿", "–", "—", "−", "­", "é", "Ａ", "１", "٤", "ı", "ß", "ﬁ", "😀", "<b>", "&amp;", "'", '"', "\\", "/", "_", "|", "*", ".", ",", ";", "\t", " ", "　", "́", "\x7f", "%", "$", "(", "한"]
def rnd(n, al=A36): return "".join(R.choice(al) for _ in range(n))
def idv(pre=""):
    b = pre + rnd(R.randint(3, 9)); return R.choice([mint36(b), luhn(rnd(R.randint(4, 11), D)), b])
def mutate(v):
    for _ in range(R.choice([0, 0, 1, 1, 2])):
        k = R.randrange(7); i = R.randint(0, len(v)); w = R.choice(ODD)
        v = [v[:i] + w + v[i:], v[:i] + v[i + 1:], v.lower(), v[:i] + R.choice("-/ _") + v[i:], " " + v + R.choice([" ", " ", ""]), v[:i] + R.choice(A36) + v[i + 1:], v + rnd(2)][k]
    return v
def mint(v, algo):                                 # the value with the check character(s) of $algo at its end
    ok, _, chk, n = ALG[algo]; head, core = v[:-n], lambda s: "".join(c for c in s if c not in "-/ _|\\")
    for c in [x + y for x in chk for y in (chk if n == 2 else [""])]:
        if ok(core(head + c)): return head + c
    return v
def atom(d=0):
    k = R.randrange(22 if d < 2 else 14)
    if k < 4: return R.choice(A36)
    if k == 4: return R.choice(["-", "_", "/", "\\.", "\\-", "\\/", " ", ":", "#", "@", "%", "&", "~", "=", "!", "<", ">", ","])
    if k < 8: return R.choice(["[0-9]", "[A-Z]", "[A-Z0-9]", "[^0-9]", "[^A-Z]", "[A-F]", "[-A-Z]", "[A-Z_-]", "[\\d-]", "[^\\wA]", "[\\s\\d_]", "[A-Z\\]]", "[+-/]"])
    if k < 11: return R.choice(["\\d", "\\w", "\\s", ".", "\\D", "\\W", "\\S"])
    if k == 11: return R.choice(["\\x41", "\\u0042", "\\b", "\\B", "\\t", "\\0", "\\cA", "\\$", "\\^", "$", "^"])
    if k < 14: return R.choice(D)
    if k < 18: return R.choice(["(?:", "(", "(?:"]) + "|".join(seq(d + 1) for _ in range(R.randint(1, 3))) + ")"
    if k == 18: return R.choice(["(?=", "(?!"]) + seq(d + 1) + ")"
    if k == 19: return R.choice(["(?<=A)", "(?<!B)", "\\1", "(?<n>A)", "(?i)", "\\k<n>"])
    return R.choice(["FC", "TB-", "ID_"])
def seq(d=0):
    s = ""
    for _ in range(R.randint(1, 4 if d else 6)):
        s += atom(d) + R.choice(["", "", "", "?", "+", "*", "{2}", "{1,3}", "{2,}", "{0,4}", "{3}", "+?", "", ""] + (["{,3}"] if R.random() < .05 else []))
    return s
KNOWN = ["FC[0-9]-[0-9]{4}[A-Z]", "[A-Z0-9]{4,12}", "[A-Z]{2}\\d{4,8}[A-Z0-9]", "\\d{6,12}", "TB-[0-9]{4}-[A-Z0-9]", "[A-Z0-9-]{5,15}", "(FC|TB)[0-9A-Z]{5,9}", ".{5,20}", "\\w{5,12}"]
def pattern(): return R.choice(KNOWN) if R.random() < .45 else seq()
def value(pat=None, algo=None):
    r = R.random()
    if algo in ALG and r < .5:
        s = sample(pat) if pat else rnd(R.randint(5, 13), ALG[algo][1])
        if s and len(s) > 3: s = mint(s, algo); return s if R.random() < .6 else mutate(s)
        r = R.random()
    if pat and r < .55:
        s = sample(pat)
        if s is not None: return mutate(s)
    if r < .85: return mutate(idv(R.choice(["", "FC", "TB-", "FC1-"])))
    return "".join(R.choice([rnd(1), R.choice(ODD), " ", "-"]) for _ in range(R.randint(1, 14)))
def sample(pat):
    import re._parser as P
    try: t = P.parse(pat)
    except Exception: return None
    def go(seq):
        o = ""
        for op, av in seq:
            n = str(op)
            if n == "LITERAL": o += chr(av)
            elif n in ("IN",):
                al = [c for c in A36 + "-_/ " if __import__("re").fullmatch(cls(av), c)]
                o += R.choice(al or ["A"])
            elif n == "ANY": o += rnd(1)
            elif n in ("MAX_REPEAT", "MIN_REPEAT"): lo, hi, sub = av; o += "".join(go(sub) for _ in range(R.randint(lo, min(int(hi), lo + 4))))
            elif n == "SUBPATTERN": o += go(av[3])
            elif n == "BRANCH": o += go(R.choice(av[1]))
        return o
    def cls(av):
        s = ""
        for op, a in av:
            n = str(op)
            if n == "NEGATE": s += "^"
            elif n == "LITERAL": s += "\\" + chr(a) if not chr(a).isalnum() else chr(a)
            elif n == "RANGE": s += "\\x%02x-\\x%02x" % a
            elif n == "CATEGORY": s += {"CATEGORY_DIGIT": "\\d", "CATEGORY_SPACE": "\\s", "CATEGORY_WORD": "\\w", "CATEGORY_NOT_DIGIT": "\\D", "CATEGORY_NOT_SPACE": "\\S", "CATEGORY_NOT_WORD": "\\W"}[str(a)]
        return "[" + s + "]"
    try: return go(t)[:60]
    except Exception: return None
def rule():
    r = {}; pats = []
    if R.random() < .35:
        alts = []
        for _ in range(R.randint(1, 4)):
            a = {}
            if R.random() < .8: a["algorithm"] = R.choice(ALGOS + ["none"] * 5)
            if R.random() < .97 or a.get("algorithm") == "none": a["pattern"] = pattern(); pats.append(a["pattern"])
            if R.random() < .3: a["source"] = R.choice(["normalized_id", "digits_only", "sequence_only"])
            if R.random() < .3: a["label"] = R.choice(["FC", "Old IDs", "<i>x</i>"])
            if R.random() < .03: a["lengths"] = sorted(R.sample(range(4, 16), R.randint(1, 3)))
            if R.random() < .2: a["strip"] = R.choice(["-", "", " -", "/_"])
            alts.append(a)
        r["alternates"] = alts; pool = R.random() < .45
        if pool:
            r["type"] = "pooled"
            for a in alts: a.setdefault("lengths", sorted(R.sample(range(4, 16), R.randint(1, 3))))
    else:
        if R.random() < .8: r["algorithm"] = R.choice(ALGOS + ["none"] * 6)
        if R.random() < .55 or r.get("algorithm") == "none": r["pattern"] = pattern(); pats.append(r["pattern"])
        if R.random() < .2: r["source"] = R.choice(["digits_only", "sequence_only", "normalized_id"])
        if R.random() < .25: r["strip"] = R.choice(["-", "", " ", "-/ _|\\", "AB", "0", "."])
    if r.get("type") or ("alternates" not in r and R.random() < .45):
        r["type"] = "pooled"
        if "alternates" not in r:
            if R.random() < .6: r["idLengths"] = sorted(R.sample(range(3, 16), R.randint(1, 4)))
            elif R.random() < .5: r["idMinLen"] = R.randint(3, 8); r["idMaxLen"] = R.randint(8, 14)
        if R.random() < .25: r["expectedIds"] = R.randint(1, 4)
        if R.random() < .25: r["keepChars"] = R.choice(["-", "*", "/-", " ", ".", "_"])
    return r, pats
jobs = []
for p in range(PAGES):
    dict_, vals = {"record_id": {"ann": ""}}, {"record_id": "1"}
    for i in range(40):
        r, pats = rule(); pat = R.choice(pats) if pats else None; algo = r.get("algorithm", "iso7064_mod37_36")
        if "alternates" in r: a = R.choice(r["alternates"]); pat, algo = a.get("pattern"), a.get("algorithm", algo)
        v = value(pat, algo)
        if r.get("type") == "pooled": v = R.choice([" ", ",", "", ";", " / "]).join([v] + [value(pat, algo) for _ in range(R.randint(0, 3))])
        dict_[f"f{i}"] = {"ann": "@UVALIDATE=" + json.dumps(r)}; vals[f"f{i}"] = v
    jobs.append({"dict": dict_, "data": {"1": {"351": vals}}, "save": True, "nohtml": 1})
def run(cmd, data):
    o = subprocess.run(cmd, input=json.dumps(data), capture_output=True, text=True, encoding="utf-8")
    try: return json.loads(o.stdout)
    except Exception: raise SystemExit(str(cmd) + o.stdout[:500] + o.stderr[:2000])
n = agree_bad = agree_ok = cfgerr = split = unsure = shown = 0; kinds = {}
for at in range(0, PAGES, 25):
    part = jobs[at:at + 25]
    php = run([os.environ.get("UV_PHP_BIN", "php"), os.path.join(T, "rights_validate_page.php")], {"batch": part})
    js = run(["node", os.path.join(T, "rights_validate_engine.cjs")], [{"cfg": o["cfg"], "values": j["data"]["1"]["351"]} for j, o in zip(part, php)])
    for j, o, e in zip(part, php, js):
        if "error" in e: print("ENGINE THROWS", e["error"][:400]); split += 1; continue
        logs = {}
        for l in o["save"]:
            m, rest = l.split(" ", 1); fs, why = rest.split(": ", 1)
            for f in fs.split(", "): logs.setdefault(f, []).append((m, why))
        for f in j["dict"]:
            if f == "record_id": continue
            n += 1; v = j["data"]["1"]["351"][f]; a = j["dict"][f]["ann"]; page = e[f]; log = logs.get(f, [])
            pc = any(w.startswith("configuration error") for _, w in log); jc = "configuration error" in page["text"]
            pb = any(m == "invalid-id-saved" for m, _ in log); pu = any(m == "uvalidate-unconfigurable" for m, _ in log) and not pc
            if pc and jc: cfgerr += 1; kinds[log[0][1].split('": ', 1)[-1][:70]] = kinds.get(log[0][1].split('": ', 1)[-1][:70], 0) + 1; continue
            if pu: unsure += 1; kinds["not checked: " + log[0][1][:60]] = kinds.get("not checked: " + log[0][1][:60], 0) + 1; continue
            if pc == jc and pb == page["bad"]: agree_bad += pb; agree_ok += not pb; continue
            split += 1
            if shown < 40: shown += 1; print("SPLIT", a, "| value", json.dumps(v), "| server", log, "| page", page["bad"], page["text"][:160])
print(f"rights_validate_fuzz seed {SEED}: {n} fields; both accept {agree_ok}, both refuse {agree_bad}, both call the tag a mistake {cfgerr}, server does not say {unsure}, they differ {split}")
if os.environ.get("UV_KINDS"):
    for k, c in sorted(kinds.items(), key=lambda x: -x[1])[:40]: print(c, k)
sys.exit(1 if split else 0)
