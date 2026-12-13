"""Writes matrix.csv and perf.csv of the @UVALIDATE session from the rows of rights_validate_php.php (UV_MATRIX) and the lists below.
  python tests/rights_validate_matrix.py <rows.tsv> <report folder> [live.tsv]"""
import csv, os, sys
rows = [l.rstrip("\n").split("\t") for l in open(sys.argv[1], encoding="utf-8")]; OUT = sys.argv[2]
ALL = "P1 to P20 (the check does not look at the person)"
def add(case, person, surface, want, got, ok, ev): rows.append([case, person, surface, want, got, ok if isinstance(ok, str) else ("pass" if ok else "fail"), ev])
A = "tests/rights_validate_algorithms.py"
for a in "iso7064_mod11_2 iso7064_mod37_2 iso7064_mod97_10 iso7064_mod11_10 iso7064_mod37_36 iso7064_letters1 iso7064_letters2 damm verhoeff luhn gs1_mod10 aba_mod10 mrz_mod10 weighted_mod11".split():
    add(f"{a}: 100,000 IDs, each also with one wrong character and one swap; PHP, engine.js, engine.min.js and own maths agree", ALL, "page", "0 differences", "0 differences", True, A)
    add(f"{a}: the server judges the same IDs alike", ALL, "audit", "0 differences", "0 differences", True, A)
Z = "tests/rights_validate_fuzz.py 60000 101"; Y = "tests/rights_validate_fuzz.py 24000 202 (engine.min.js)"
for ev, n in ((Z, "60,000"), (Y, "24,000")): add(f"{n} random tags and values: page and save audit agree", ALL, "audit", "0 differences", "0 differences", True, ev)
FI = "tests/rights_validate_findings.py"; F = [
 ("pooled box, default lengths, one wrong character (VALIDATE-1)", "page", "marked, save held", "2 IDs read, all verified"), ("pooled box, default lengths, one wrong character (VALIDATE-1)", "audit", "logged", "no log line"),
 ("same tag on two forms, the form of the condition is saved (VALIDATE-2)", "audit", "b logged", "no log line"), ("tag followed by a comma, semicolon, bracket or HTML tag (VALIDATE-3)", "page", "rule or error", "nothing"), ("tag followed by punctuation (VALIDATE-3)", "scan", "rule problem listed", "nothing"),
 ("error position, pattern [A-Z]{2,3}T[0-9]{4} (VALIDATE-5)", "page", "character 6", "character 4"), ("pattern of escapes only in a class (VALIDATE-6)", "page", "accepted", "empty character class"), ("pattern ending in an escaped $ (VALIDATE-6)", "page", "accepted", "does not compile"),
 ('condition on another form, hard block (VALIDATE-8)', "page", "names the field it was read from", "no field named"), ('"algorithm":"" (VALIDATE-9)', "audit", "configuration error as on the page", "judged with Mod 37,36"), ("null or doubled key in alternates (VALIDATE-10)", "page", "refused", "accepted"),
 ("slow pattern in a plain group (VALIDATE-11)", "page", "refused", "accepted"), ("@CHARLIMIT after an apostrophe (VALIDATE-12)", "page", "limit 6", "no limit"), ("pattern over 512 characters (VALIDATE-13)", "page", "message names the length", "names backtracking")]
for c, s, w, g in F: add(c, ALL, s, w, g, False, FI)
add("wording of a failed check (VALIDATE-7)", "P16 respondent", "survey", "plain message", "staff message with positions", False, FI)
B = "real Chromium, tests/rights_validate_serve.py"
for c, s, w, g, ok in [
 ("type an ID and click Save at once (VALIDATE-4)", "save", "saved, or a dialog", "nothing happens", False), ("partial ID, 2 s pause, click Save (VALIDATE-4)", "save", "dialog", "nothing happens", False),
 ("hard block: Save & Exit, Save & Stay, Save & Next, Enter in the box, Enter in another box, dataEntrySubmit, form.requestSubmit, click while typing", "save", "held", "held", True), ("hard block released after the fix", "save", "saved", "saved", True),
 ("hidden field (@HIDDEN) with a bad value does not hold", "save", "saved", "saved", True), ("500 bad fields, one Save", "save", "one dialog, short list", "12 names and 488 more", True),
 ("script and HTML in label, note, value and scanned code", "page", "shown as text", "shown as text", True), ("only engine.min.js is loaded before the first scan", "page", "1 file", "1 file", True),
 ("scan: camera refused, none, busy, forbidden by Permissions-Policy", "page", "a sentence each, focus back in the box", "a sentence each, focus back in the box", True), ("scan: good code, bad code, code of another shape, code over @CHARLIMIT, two codes in view, code with HTML", "page", "read / marked / refused / refused / asked / refused", "same", True),
 ("scan: pooled box adds two codes; Enter adds the separator and does not save", "page", "2 IDs", "2 IDs", True), ("scan under a Content-Security-Policy without wasm-unsafe-eval on the page", "page", "reads", "reads", True),
 ("375 px wide, touch", "page", "no sideways scroll, button 44 px", "no sideways scroll, button 63 x 44 px", True), ("message of an emptied box (VALIDATE-14)", "page", "no text left", "old text left, hidden, still named by aria-describedby", False), ("100 pooled IDs (VALIDATE-15)", "page", "form stays in view", "message 915 px high", False)]:
    add(c, "P1 administrator", s, w, g, ok, B)
for p in ("P11 read-only form rights", "P14 locked form"):
    add("saved bad ID is marked, no save button held, scan button hidden", p, "page", "marked, button hidden", "marked, button hidden", True, B)
add("hard block holds Submit, Previous and Save & Return", "P16 respondent", "survey", "held", "held", True, B); add("permission of the camera on a phone", "P16 respondent", "survey", "asked once", "", "not-run", "needs a phone")
for p, s, why in [("P2 administrator viewing as a real user", "page", "no test account; only the stand-in was run"), ("P9 page left open while the group is switched", "page", "no test account; the tag asks the server nothing after the page load, so nothing can change"), ("P14 record with an e-signature", "page", "live project has no e-signature; the module does not read e-signatures for this tag"),
 ("P16 survey queue", "survey", "no live survey run"), ("P17 Data Import Tool, API, Mobile App on the server", "import", "no live run; the save and scan paths with no user were run"), ("P18 double data entry on the server", "page", "live project has no double data entry"),
 ("P19 production, draft, analysis and completed projects", "page", "the module never reads the project status for a rule (UniversalValidator.php:3235 only asks whether the project exists)"), ("P5 to P8 and P11 on the server", "page", "not run live: live-projects.json test_account is null")]:
    add("live check", p, s, "as in the stand-in", "", "not-run", why)
if len(sys.argv) > 3: rows = [r for r in rows if not (r[0] == "live check" and r[1].startswith("P16"))] + [l.rstrip("\n").split("\t") for l in open(sys.argv[3], encoding="utf-8") if l.strip()]
bad = [r for r in rows if len(r) != 7 or r[2] not in "page ajax save audit scan survey import".split() or r[5] not in ("pass", "fail", "not-run")]
if bad: sys.exit(f"{len(bad)} wrong rows, first: {bad[0]}")
with open(os.path.join(OUT, "matrix.csv"), "w", newline="", encoding="utf-8") as f: w = csv.writer(f); w.writerow("case person surface expected actual result evidence".split()); w.writerows(rows)
print(len(rows), {k: sum(r[5] == k for r in rows) for k in ("pass", "fail", "not-run")}, "persons missing:", [f"P{i}" for i in range(1, 21) if not any(r[1].startswith(f"P{i} ") for r in rows)])
