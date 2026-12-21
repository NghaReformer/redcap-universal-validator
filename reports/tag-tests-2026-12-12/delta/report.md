# @UVDELTA: test report, version 2.6.2 (commit a3209a7), 2026-12-12

## Result

The arithmetic is right and nobody sees an earlier value they may not see, with one exception on a survey. The weak
part is the check after the save: on long records, on a tag shared by two forms and on text at the first visit it
says nothing. 9 defects (3 Medium, 6 Low) and one block of small points: `findings.md`.

## What was tested

| Area | How much | Outcome |
|---|---|---|
| Arithmetic against a separate model with exact fractions | 100,000 random cases, in PHP, `engine.js` and `engine.min.js` | 0 differ |
| Random projects: arms, gaps, missing codes, repeats, instances out of order | 3,000 projects, 23,029 pages, 16,903 saves, 3,000 scans | only DELTA-3 and a rounding of a percent (DELTA-10) |
| Rights, P1 to P20, 30 form levels in old and new codes, at page, endpoint, save, scan and survey | 292 checks | 290 pass, 2 fail (DELTA-4) |
| What each person reads, and what a save does | 143 checks | 138 pass, 5 fail (DELTA-4, DELTA-5) |
| Enter, Save buttons, Cancel, value set with no event, confirm, in a real browser | 9 ways | all right |
| The module's own suites, PHP 7.4, 8.3, 8.4 | 1,339 checks | all pass |
| Changed lines of module code (`tests/delta_mutations.py`) | 305 | all noticed by a test |
| Stored scan on MySQL 5.7 and MariaDB 10.11 | 100 checks each | all pass |

## What holds

- Every form level from 0 to 3 and 128 to 154, as text or number, unknown or missing, is read the right way. A person
  barred from the form of the earlier value gets neither the value, nor its event, in the note, the page source, the
  endpoint or the log. A survey gets no name and no value of another form.
- The check after the save is the same for every person, also for an import with no signed-in person.
- Only a designer who may read every form the rules read, and has full export on each, may start a scan.
- Limits are exact at the edge: zero, negative and tiny start values, decimal comma, percent of 0.
- An earlier visit that is corrected or emptied re-checks the visits that compare with it.
- `hard` holds the save for a field on the same page, by Enter and by every button. It never holds a read-only field, a
  calculated field or a comparison with another visit, as documented.
- The page reads only the record on screen: one read, 7 to 8 ms with 1,000 or 10,000 other records. 1,000 earlier
  instances do not slow the page down.

## What does not hold

1. DELTA-1: 20 tagged fields and 1,000 mostly blank instances: the save takes 3.8 s and finds nothing.
2. DELTA-2: the same tag on two forms: correcting the earlier value does not re-check the other form.
3. DELTA-3: text typed at the first visit is never reported after the save or by the scan.

## Speed

Times by the clock are from a machine at 100% load from the other sessions, so `perf.csv` also gives processor time.
200 tagged fields with 100 earlier instances: page 63 ms, 70 KB of configuration. A change on a form with 500 tagged
fields: 0.1 ms, or 40 ms for the one field that all 500 compare with (target 50 ms). The tag sends no request of its
own, so a save never waits for one.

## Live

Not run. The tag test of 2026-12-12 ended before the live step, after a machine crash, and on 2026-12-21 the login to
chpr-redcap.org was lost after an internet outage. The fixes of `fix/delta-findings` have been seen in the test
stand-in and the random history model only.

## Fixes (2026-12-21)

Branch `fix/delta-findings` from main 2c3f5e7 (2.12.0). Every finding is fixed or settled; the state of each is at the
top of `findings.md`, and the release note is `changelog.md`. On the branch the random history run of 3,000 projects
(23,029 pages, 16,903 saves, 3,000 scans) finds no difference from the model, and the 4 DELTA-1 saves that found
nothing take 0.2 to 0.4 s and find every rise.

## Needs the user

- A real account without administrator rights on chpr-redcap.org, with a role, a group and one form set to No Access.
  Until then no rights result of this report has been seen on the live server.

## Files

Committed on `fix/delta-findings`: `tests/rights_delta_*` (16 files and `rights_delta_pages_html/`) and this folder.
Start with `rights_delta_defects_php.php`, `rights_delta_defects_js.cjs` and `rights_delta_php.php`.
`live_dictionary.py` and `delta_live.csv` are in the main checkout's copy of this folder, not committed.
