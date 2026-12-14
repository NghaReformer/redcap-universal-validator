# `@UVREQUIRED`: paused on 2026-12-14

Branch `fix/required-findings`, started from 165f77d, with 7a6bf25 (release 2.7.3) merged in. Nothing is pushed.

## Done

- 17 findings. All are fixed in code on this branch. REQUIRED-3, -4, -7 and -8 came with the `@UVCHOICES` and `@UVALIDATE`
  fixes.
- Live run on project 171 with 2.6.2 (2026-12-13), with five sets of rights of the test account.
- `findings.md`, `matrix.csv`, `changelog.md` and `report.md`. The report lacks the result of the open browser run.
- CI list on 41aaa67: 134 of 138 steps passed. Three failures were mine and one was in two `@UVRANGE` test files. The suites
  behind all four pass now (`ci_workflow_js`, `form_rights_php`, `cli_guard_php`, `scan_wiring_php`).
- `js/engine.min.js` was built from the present `js/engine.js`.

## Open: test runs

1. `python tests/rights_required_browser.py` on this branch (browser slot, 8 GB free, at most 120 Chrome processes). An
   earlier copy of the fixes passed 51 of 54 checks on 2026-12-13. The other three were the lost click (2) and REQUIRED-8
   (1), whose fixes came in later. The code for embedded fields, sliders and the faster look-up by name is newer than
   that run, so it has not been in a real browser.
2. `python tests/rights_required_browser.py --perf --csv=<file>` (bench slot). Put the times after the fix into
   `report.md`, next to those of 2.6.2 in `perf.csv`. The target is 50 ms for a click with 500 fields.
3. The whole CI list again on the last commit, by the coordinating session after the merge. The mutation runners were not
   run. Their 1,659 anchors are all found.

## Open: other

- `report.md`, section "Checks of the fixes": replace the line "Real Chromium: not run yet on the final branch".
- `changelog.md` says "501 times for one click with 500 fields, now once". The "once" was counted on the earlier copy. Count
  it again with run 2.
- The code graph was not rebuilt for this branch, and the changed documents wait for `/graphify`. `QUEUE.md` plans both once,
  after the last merge.
- After a deployment, look at the fixes on the live server: radio buttons used up by `@MAXCHOICE`, a blank slider, spaces in
  a rich text box, an embedded field.

## State of shared things

No slot is held, no process of this session runs, and no REDCap tab is open. Project 171 keeps records 1 to 3 with made-up
data. "View project as user" is switched off.
