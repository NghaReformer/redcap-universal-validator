"""One check for each defect reported for @UVALIDATE on 2.6.2. A line "OPEN" means the defect is still there.
  python tests/rights_validate_findings.py            exit 1 while any is open
Expected answers come from docs/action_tag_validation_examples.md and docs/USER_GUIDE.md."""
import os, random, re, subprocess, sys
T = os.path.dirname(os.path.abspath(__file__)); sys.path.insert(0, T)
from rights_validate_probe import probe
from rights_validate_algorithms import ALG, A36
G, B = "FC1-0589C", "FC1-0589D"; n = bad = 0
def check(i, what, ok, got=""):
    global n, bad; n += 1; bad += not ok; print(("fixed " if ok else "OPEN  ") + i + "  " + what + ("" if ok else "\n        got: " + str(got)[:260]), flush=True)

def one(tag, v, more=None, **k): return probe([(tag, more or {}, [v])], **k)[0]
R = random.Random(20261212); OK = ALG["iso7064_mod37_36"][0]
def mint(k):
    while True:
        p = "".join(R.choice(A36) for _ in range(k - 1))
        for c in A36:
            if OK(p + c): return p + c

# 1 a typing error in one ID of a pooled box is read as other, valid IDs
t = '@UVALIDATE={"type":"pooled","blockSave":"hard"}'
assert OK("WKFT9ERJ0X") and not OK("M81E4KSTDM"); r = one(t, "WKFT9ERJ0X, M81E4KSTDM")
check("pooled-split", "a pooled box marks the mistyped ID M81E4KSTDM", r["page"] is True and r["server"], (r["text"], r["server"]))
rows = []
for size, count in ((10, 2), (10, 12), (8, 12)):
    vals = []
    for _ in range(1000):
        ids = [mint(size) for _ in range(count)]; i = R.randrange(count); j = R.randrange(size); c = R.choice([x for x in A36 if x != ids[i][j]]); ids[i] = ids[i][:j] + c + ids[i][j + 1:]; vals.append(", ".join(ids))
    miss = sum(1 for x in probe([(t, {"type": "notes"}, vals)]) if not x["page"] and not x["server"]); rows.append((size, count, miss))
check("pooled-split", "1,000 boxes with one wrong character each: none passes (IDs of 10 x2, 10 x12, 8 x12)", not any(m for _, _, m in rows), [f"{m} of 1000 pass with {c} IDs of {s}" for s, c, m in rows])
# 2 a tag next to punctuation
for a in ("@UVALIDATE, @READONLY", "@UVALIDATE;", "(@UVALIDATE)", "<b>@UVALIDATE</b>"):
    r = one(a, B); check("tag-punctuation", f"{a!r} checks the field or shows an error", r["page"] is True or "error" in r["text"], (r["text"], r["server"]))
# 3 and 4 and 11 patterns refused with a wrong reason
for p, v in ((r"[\\d\\s]{3}", "123"), (r"[\\w]{3}", "123"), (r"A[0-9]\\$", "A1$")):
    r = one('@UVALIDATE={"algorithm":"none","pattern":"' + p + '"}', v); check("pattern-refused", f"the valid pattern {p!r} is accepted", "error" not in r["text"], r["text"])
p = "|".join(f"AB{i:03d}" for i in range(90)); r = one('@UVALIDATE={"algorithm":"none","pattern":"' + p + '"}', "AB001")
check("pattern-long", "a pattern over 512 characters is refused for its length, not for slow backtracking", "catastroph" not in r["text"] and "backtrack" not in r["text"], r["text"])
# 5 empty algorithm
r = one('@UVALIDATE={"algorithm":""}', B); check("algorithm-empty", "page and server agree on an empty algorithm", ("error" in r["text"]) == any("unconfigurable" in x for x in r["server"]), (r["text"], r["server"]))
# 6 nulls and doubles in alternates
for a in ('{"pattern":"FC[0-9]-[0-9]{4}[A-Z]","algorithm":null}', '{"pattern":"FC[0-9]-[0-9]{4}[A-Z]","algorithm":"none","algorithm":"iso7064_mod37_36"}'):
    r = one('@UVALIDATE={"alternates":[' + a + ',{"algorithm":"none","pattern":"ZZ[0-9]"}]}', G); check("alternates-null", f"{a[34:]} is refused", "error" in r["text"], r["text"])
# 7 survey wording
r = one('@UVALIDATE={"pattern":"FC[0-9]-[0-9]{4}[A-Z]"}', "FCA", survey=True); check("survey-words", "a respondent sees the plain message", "FORMAT error at character" not in r["text"], r["text"])
# 12 guidance on a pattern of variable length
r = one('@UVALIDATE={"algorithm":"none","pattern":"[A-Z]{2,3}T[0-9]{4}"}', "ABT12X4"); check("guidance-position", "ABT12X4 against [A-Z]{2,3}T[0-9]{4}: the wrong character is number 6", "character 6" in r["text"], r["text"])
# 13 check of a description that is hidden: see rights_validate_serve.py page small (screen reader hears the old verdict of an emptied box)
# 8 condition on another form
o = {"user": "clerk", "rights": {"forms": {"t_main": "130", "t_secret": "130"}, "group_id": None}}
r = probe([('@UVALIDATE={"when":"[kind]=\'1\'","blockSave":"hard"}', {"form": "t_main"}, [B])], opts=o, extra={"kind": {"form": "t_secret", "ann": ""}}, extravals={"kind": "1"})[0]
check("far-when-words", "the message says the condition was read from [kind] when the page opened", "kind" in r["text"], r["text"])
# 9 same tag on two forms
php = r"""require '%s/rights_validate_host.php'; $t = '@UVALIDATE={"when":"[kind]=\'1\'"}';
$m = uvp_mod(['record_id' => uvp_f('t_main', ''), 'kind' => uvp_f('t_main', ''), 'a' => uvp_f('t_main', $t), 'b' => uvp_f('t_secret', $t)], ['1' => ['351' => ['kind' => '1', 'a' => 'FC1-0589C', 'b' => 'FC1-0589D', 't_secret_complete' => '2', 't_main_complete' => '2']]], []);
echo json_encode(uvp_save($m, 't_main', '1'));""" % T.replace("\\", "/")
out = subprocess.run(["php", "-r", php], capture_output=True, text=True).stdout; check("same-tag-two-forms", "saving the form of the condition re-checks [b] on the other form", "invalid-id-saved b" in out, out)
# 10 slow pattern inside a group
p = "(?:[A-Z]+[A-Z]{2,9}[A-Z]+[A-Z]{2,9}[A-Z]+)-"
js = "const r=/^(?:" + p + ")$/,v='A'.repeat(511);let m=1e9;for(let k=0;k<3;k++){const t=process.hrtime.bigint();r.test(v);m=Math.min(m,Number(process.hrtime.bigint()-t)/1e6)}console.log(m)"
ms = float(subprocess.run(["node", "-e", js], capture_output=True, text=True).stdout)
same = one('@UVALIDATE={"algorithm":"none","pattern":"' + p[3:-2] + '-"}', "AB"); r = one('@UVALIDATE={"algorithm":"none","pattern":"' + p + '"}', "AB")
check("slow-group", "the pattern refused as slow without a group is refused inside (?:...) too", "onfiguration error" in same["text"] and "onfiguration error" in r["text"], f"without the group: {'refused' if 'onfiguration error' in same['text'] else 'accepted'}; with it: accepted, {ms:.0f} ms for one check of 511 letters in V8")
# 11 @CHARLIMIT after an apostrophe
lim = subprocess.run(["php", "-r", "require '%s/rights_validate_host.php'; echo json_encode(INSPIRE\\UniversalValidator\\CodeScanner::charLimit(\"Patient's ID @CHARLIMIT=6 isn't long\"));" % T.replace("\\", "/")], capture_output=True, text=True).stdout
check("charlimit-apostrophe", "@CHARLIMIT is read in an annotation with two apostrophes", lim == "6", lim)
print(f"\nrights_validate_findings: {n} checks, {bad} open"); sys.exit(1 if bad else 0)
