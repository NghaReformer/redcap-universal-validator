# @UVEXISTS: report on 2.6.2 (commit a3209a7), and the fixes

## The fixes (branch `fix/exists-findings`, 2026-12-13 and 14)

| Finding | State |
|---|---|
| EXISTS-2, the save judged as the group of the record | fixed |
| EXISTS-5, one locked form stopped the values of all others | fixed, for the counter too (`saveOwnValues`) |
| EXISTS-8, wrong copies after an import | the scan reports them, the guide is corrected |
| EXISTS-11, no end to the records one question reads | stops at 2,000 |
| EXISTS-6, Double Data Entry | documented, the module is unchanged |
| EXISTS-12, messages | fixed |
| EXISTS-1, 3, 4, 7, 9, 10 | fixed by other sessions (2.7.1 to 2.8.0), merged here, and the checks of this suite pass |

The branch holds `integrate/2.8.0` (dabf92e). Only the two generated files conflicted (`js/engine.min.js`, `tests/docs_expect_fixture.json`); both were made again.

### Know before the update

1. **The first scan can show new findings**, "Returned value out of date". They were there before; no version looked for them. Open the form and save it, or import the copied fields too.
2. **People in no Data Access Group now get the full check at the save** when the record is in a group. A wrong value that was never logged is logged, and a copied field that kept an old date gets the right one with the next save.
3. **A value that more than 2,000 records hold can answer "could not check"** in a rule with `match`, `where` or `return`. That never holds a save. Put the field that tells records apart in `in`.
4. **`@UVEXISTS=record` does not serve Double Data Entry** before the two entries are merged. The module is unchanged there; the guide now says so.
5. From 2.8.0, for all tags: a person who may not open the form a `when` reads gets no answer from the live check, only from the log after the save.

### Checks on the branch

- `tests/rights_exists_php.php`: 1,183 checks pass on PHP 8.3 and 7.4.33, and none waits any more. On 2.6.2 the suite had 814 passes and 244 failures.
- `tests/rights_exists_mutations.py`: 22 of 22. `exists_where`, `lookup_edge` and `lookup_index` mutations: MUTATION_RESULT. The 1,787 anchors of all mutation lists occur exactly once.
- Every `tests/*_php.php` ran once after the merge. One failed. `exists_php.php` gave the person who saves no group, and yet confined their reads to one, which REDCap does not do. The test is corrected.
- The four database servers (MySQL 5.7 and 8.0, MariaDB 10.5 and 10.11): `rights_exists_fixes_db.php` 124 of 124 on each, `rights_exists_index.php` 1,398 of 1,398 on each, the case `lookup_index` of the database suite 245 of 245 on each.
- Chromium: BROWSER_RESULT
- Live on 2.6.2 (pid 167): a survey respondent with no login gets *found* and *not found* with no record named, no answer for a rule without `surveys` or for a field of another form, and 30 new values a minute.

The databases showed a defect in my own fix of EXISTS-8, corrected in 827f808. The scan asked the value index once for each value, five statements a record. A scan of 5,000 records with copied fields took 19 to 23 seconds and 25,013 statements. It asks once a batch now: 138 statements, 1.3 to 1.8 seconds.

The timing showed a rest of EXISTS-11, corrected in 497045a. With 400,000 records, a question about a value that 40,000 of them hold read 2,000 records, but confirmed all 40,000 first: 92 statements, 3.8 to 5.1 seconds. Now: TENTH_STATEMENTS.

### Not run

- Live rows for people who are not administrators (P2 to P15, P18, P20 in `matrix.csv`, marked *not-run*): they need the test account. The coordinating session asked to leave them open.
- The fixes on the live server, which has 2.6.2. Repeat on pid 167 after a deployment:
  - records 10 and 17 for EXISTS-2, and record 12 for EXISTS-5
  - an import over record 13 followed by a scan for EXISTS-8
  - a number registered while the form is open for EXISTS-3
  - a click on Save right after typing for EXISTS-10
- E-signatures, a project in production with draft changes, the mobile app and the API.

### Files of the results

`matrix.csv` and `perf.csv` hold the test of 2.6.2. `matrix_fix.csv` and `perf_fix.csv` hold the same on this branch.

What follows is the report of the test of 2.6.2, as it was written on 2026-12-13.

## Tested

- The whole module against a stand-in of REDCap that has rights, groups, form levels, locks, repeating data and records in other projects: 1,058 checks, run twice with the same result. Every person P1 to P20 has rows. Each person asks about five rules with values of their own group, of another group, of no group and of nobody. The page, the AJAX answer, the save, the log and the notice are compared with what the guide says.
- The page in Chromium (93 checks, once), in the built-in browser (the click on Save, the back button, pages of 50 to 2,000 fields) and on the DOM stub (11 checks).
- The value index on MySQL 5.7 and 8.0, MariaDB 10.5 and 10.11 in nine states: turned off, not built, built, behind the data, each of its four tables missing, rebuilt after losing its rows. 1,398 checks an engine.
- 1,000, 10,000, 100,000 and 400,000 source records on the four engines: 36 checks an engine, all right.
- Live on pid 167 as administrator and on its survey: 28 checks. Two groups, a repeating form, two events, a locked form, imports.
- The module's own @UVEXISTS suites before the start: all pass. `exists_where_mutations.py`: 41 of 41 found.

## Holds

- No value of another group, or of a form a person may not open, reached the page or the AJAX answer, and a later save by such a person did not write one. What does get out is the yes or no of a lookup: EXISTS-1 and EXISTS-9. Returned dates, choices and checkboxes are right in each date format.
- Both generations of form levels, odd user names, export rights and roles give the answers the guide promises.
- An index that is off, behind, not built or missing a table never turned *found* into *not found*. One exception, documented at README 2941: rows deleted from the index tables by hand read *not found* until the rebuild within 7 days (the same as UNIQUE-15).
- With the index built, a lookup costs the same at 1,000 and at 400,000 records: 10 to 12 statements, at most one `getData` call. 30 lookups in one request: 142 statements. A form of 500 fields with 500 lookups starts in 0.1 seconds.
- Enter, double Enter, double click, both Save buttons and `dataEntrySubmit` called by name respect `"blockSave":"hard"`. No failed or refused lookup ever holds a save.
- The limit of 120 questions: four forms with 30 lookups a minute are answered. The fifth reads "too many checks in the last minute", and its save goes through.
- Surveys, refusals and the log are as documented. A lookup in another project gives nobody an answer they should not get.

## Does not hold

3 High, 6 Medium, 2 Low, 1 Info in `findings.md`. EXISTS-2, 3, 5, 8 and 10 were also seen on the live server. Of the 245 failed checks of the PHP suite, 213 come from EXISTS-1 and EXISTS-2, and 23 from a defect that was already known: a lookup in another project refuses every person who is not an administrator. By the note of the @UVUNIQUE session, the branch `fix/unique-findings` holds fixes for EXISTS-1, 3 and 10, and `fix/choices-findings` those for EXISTS-4 and 9 (there UNIQUE-5 and UNIQUE-17). I did not check them. Nobody has started on EXISTS-2, as far as I know.

## Not run

- Live rights of people who are not administrators.
- Valid times. All times in `perf.csv` were taken without the `bench` slot, most of them while memory was low. The counts of statements, exports and bytes are exact. `perf_fix.csv` holds the times taken with the slot.
- Two open tabs, the mobile app, the API, e-signatures, Multi-Language Management beyond the choice of the message.

## Needs the user

These were the questions of 2026-12-13. Each was settled by its recommendation; the user can still change it.

1. The test account exists (`uvtag_tester`). Its live checks of this tag are owed.
2. EXISTS-9: the page source no longer says what the condition was.
3. EXISTS-11: one question reads at most 2,000 records.
4. EXISTS-6: the guide says that `@UVEXISTS=record` does not serve Double Data Entry before the merge.

## Files

`tests/rights_exists_world.php`, `_php.php`, `_cases.php`, `_js.cjs`, `_index.php`, `_scale.php`, `_server.php`, `_browser.py`, `_page_perf.py`. They are committed with the fixes, together with `_mutations.py` and `_fixes_db.php`.

The server still holds in pid 167 the test dictionary, 14 made-up records, a repeating form, a second event, the survey on `intake`, and a lock on form `result` of record 12.
