# @UVALIDATE on 2.6.2: report

Tested 2026-12-12 and 2026-12-13 on commit `a3209a7` (worktree `test-tag-validate-6c9285`). No module code was changed for the test; the fixes came after it, see "Fixes" below.
16 findings: 1 High, 3 Medium, 11 Low, 1 Info. None depends on who the person is. Details: `findings.md`.

## What was tested

- The module's own suites that touch this tag: all passed at the start.
- All 14 algorithms: 100,000 random IDs each, with one wrong character and with one swap, 4.2 million values. PHP, `engine.js`,
  `engine.min.js` and my own version of the maths gave the same answer each time.
- 84,000 random tags and values (patterns, sources, `strip`, `keepChars`, lengths, `alternates`, `when`, wrong settings): the page and the save audit never disagreed.
- Persons P1 to P20: 1,282 checks of page, save audit, scan, survey and import, with the form levels of REDCap before 15.6 and from 15.6 on, as numbers and as text.
- Error messages for 570 wrong values on random patterns; 8,000 random patterns for speed; rules made in the dialog.
- A real Chromium on a stand-in of a REDCap form: typing, Enter, every Save button, the camera scanner with a pretended camera, HTML in labels and codes, 375 px, 500 fields.
- The live server (pid 170, module 2.6.2, REDCap 17.0.6) as administrator and as survey respondent: typing, the real Save and Submit buttons, Enter, the hard block,
  a locked form, a refused camera, the module log. 10 of the 16 findings were seen there again.

## What holds

- The check itself: a one-ID field with the default method refuses every single wrong character.
- Rights: nobody gets a wrong answer or a value of a form they may not open. Read-only and locked forms show the state, hold no save and offer no scan button.
- Saves with no user (API, import, cron) and double data entry: the audit and the scan give the right answer. This was run on the stand-in only.
- Surveys: the hard block holds Submit, Previous and Save & Return. One section per page works as documented.
- The scanner: each camera problem has its own sentence, a code over `@CHARLIMIT` or of another shape is refused, and nothing is loaded before the first scan.
- Speed (upper bounds, see below): one change on a 500-field form takes 10 ms, the page configuration 18 KB, 500 fields on the server 61 ms. Target 50 ms per change: met.

## What does not hold

1. VALIDATE-1 (High). A pooled box with the default lengths can read a mistyped ID as other valid IDs and say "all verified". About 1 in 300 such boxes of two IDs, 1 in 90 of twelve.
2. VALIDATE-2 (Medium). The same tag on two forms. Saving the form of the condition does not re-check the ID on the other form.
3. VALIDATE-3 (Medium). `@UVALIDATE, @READONLY` or `@UVALIDATE;` does nothing and says nothing. All tags share this.
4. VALIDATE-4 (Medium). Type an ID and click Save at once, and the first click is lost, because the message moves the button. Staff and respondents, also with a good ID.
5. The rest is wording, refused patterns with a wrong reason, and small gaps between the documents and the page.

## Not run, and why

- Rights on the live server (P2, P5 to P8, P11): `test_account` is null.
- Timings with the `bench` slot: the computer was restarted on 2026-12-13 at 03:49, but the slot was still marked closed at 04:20. The numbers in `perf.csv` were taken on a busy
  computer, so they are upper bounds. When the slot opens: `python tests/rights_validate_perf.py 30`, and `uvSpeed(...)` from `rights_validate_speed.js` on the pages n50, n500, n2000 and pool.
- `tests/rights_validate_browser.py` (Playwright) after its last change: the `browser` slot is closed too. The same checks were done by hand in the app's own browser before that.
- The Validation scan on the live server: it is switched off there ("the durable validation scan is not enabled here"), so wrong IDs that come in by import are not looked for on that server.
- A real phone and a real camera, a screen reader, 200 % zoom, the Mobile App, the survey queue, e-signatures.

## Fixes, 2026-12-13

The user asked for all 16 fixes and took the recommended answer to the three open questions: separators keep IDs apart (VALIDATE-1),
`@UVALIDATE,` is the tag (VALIDATE-3), respondents get plain words (VALIDATE-7). Commits `c6194d1` and `f92b4a3`, cut from 2.6.2, on the local branch
`fix/validate-findings` (first named `claude/test-tag-validate-6c9285`). Not pushed, not deployed. `changelog.md` here is the release
note and names the behaviour changes. What was run on these two commits:

- Every PHP and Node suite of `tests/`, the Node ones also on `engine.min.js`: 0 failures. The suites of this tag also on PHP 7.4.
- The person table: 1,286 checks, 0 failures, with the form levels of REDCap before and since 15.6.
- 14,400 random rules and values: the page and the save audit agree on all of them. 55,297 random patterns: the slow-pattern guard gives one answer in both languages.
- The 19 checks of `rights_validate_findings.py`: 19 open on 2.6.2, 0 open now.
- Real clicks in the app's browser on the stand-in form: one press on Save after typing gives one save, or the hard block.

The live server still runs 2.6.2, so no fix was seen on REDCap itself. The mutation runners were not run; their 1,470 anchors are unchanged.
The documents changed, so the knowledge graph needs /graphify. The note that is missing when a condition compares two fields on
different forms and the person may not open one of them is CHOICES-3 on `fix/choices-findings`, not in this branch.

## Two defects for all tags, and 2.7.0

The coordinating session gave two shared defects to this branch. `main` at 2.7.0 (`a8055df`) was merged in first.

- VALIDATE-8, REQUIRED-8, CONFIRM-7: a rule whose condition was read from another form never holds the save. `@UVASSERT`, `@UVWINDOW`,
  `@UVRANGE` and `@UVDELTA` said so; now every tag does, with one sentence made in one place (`QRID_snapshotNote` in `js/engine.js`).
  A person who may not open that form reads "a value on another form", and the page no longer lists the field for them.
  `"scope":"record"` of `@UVUNIQUE` reads other entries of the record in the same way and says "compared against other entries in this record".
- VALIDATE-3, CONFIRM-13: the fix was already in the code that all 13 tags share. It is now tested for each of them. The error no longer
  shows an example that `@UVCONFIRM` itself would refuse.

The lost click (VALIDATE-4; also UNIQUE-1, EXISTS-10, RANGE-2, REQUIRED-7, CONFIRM-3) is fixed here for all tags with one listener on the
page. The coordinating session chose it as the one shared fix and asked for two more cases:

- A checkbox or radio button pressed inside its label and released on the label's words is clicked by the browser, through the label.
  The module now leaves that press alone; its own click would have taken the tick away again.
- The calendar picture of a date box counts as a button, and so does a picture with an `onclick` of its own.
  REDCap 17.0.6 draws it as a bare `<img class="ui-datepicker-trigger">` on date, date-time and time fields (looked up on pid 170), and a click
  given by a script opens the calendar there.

Seen with real mouse clicks in the app's browser on a stand-in page: one click each for the checkbox, the radio button, the picture and Save.

What was run on `152e479`: all 76 Node suites and 113 PHP suites of `tests/`, the Node ones also on `engine.min.js`, with 0 failures in the code.
`exact_decimal_js.cjs` failed once on its time limit while the computer was busy and passed alone. On PHP 7.4 the 8 suites this change touches: 0 failures.
The text anchors of the mutation runners still match (two of `confirm_mutations.py` were moved along); the runners themselves were not run, nor the database suites.

A trial merge with `fix/choices-findings` (`119f6e8`) on 2026-12-13 has conflicts in `CHANGELOG.md`, in one line of
`js/engine.js` (the message of `@UVCHOICES`: keep `staleText(V, stale)` and put `+ V.snapshotNote` after the closing bracket), in one list of names in `tests/walkers_php.php` (keep
both lines; it comes from 2.7.0), and in two generated files, `js/engine.min.js` (`node tools/build_engine_min.cjs`) and
`tests/docs_expect_fixture.json` (`php tests/docs_examples_php.php --write`).

## Files and data left

Committed in `tests/`: `rights_validate_php.php` (persons), `rights_validate_algorithms*`, `rights_validate_fuzz.py` with its helpers, and
`validate_messages_dom_js.cjs`. The scripts that only measure or need a browser are in `scripts/` here.
Copy them to `tests/` to run them. `snapshot_note_dom_js.cjs` and `snapshot_note_php.php` hold the sentence for all tags.

Project 170 still holds the test dictionary (19 fields, `dictionary_170.csv`), one survey on form T Main, and records 1 (T Main locked) and 2. Made-up data only.
