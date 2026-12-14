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
| EXISTS-1, 3, 4, 9, 10 | fixed by the sessions of @UVUNIQUE, @UVCHOICES and @UVALIDATE, merged here |
| EXISTS-7, expired rights | open, on `fix/view-as-no-account` |

The branch holds `fix/unique-findings` (55e1497) and `integrate/2.7.3` (165f77d). The checks run on it:

- `tests/rights_exists_php.php`: 1,135 checks pass on PHP 8.3 and on 7.4.33. 24 more wait for `fix/view-as-no-account`: 23 about another project, 1 about expired rights. On 2.6.2 the suite had 814 passes and 244 failures.
- `tests/rights_exists_mutations.py`: 18 of 18 fixes broken again are noticed.
- The CI list on a37c2e7: 143 of 154 steps pass. One fails, `cli_guard_php.php`, for five files of @UVUNIQUE and @UVRANGE that lack the guard. Ten steps with mutation runners of other tags were stopped, because the computer had 4 GB of memory left; each of their 1,608 anchors still occurs once in the code.
- PHP 7.4 found a defect in the fix of EXISTS-8 that PHP 8.3 did not show, a constant in a trait. It is corrected (bc0ba6e), and `tests/faults_php.php` now looks for it on every version.
- The four database servers: not yet. `tests/rights_exists_fixes_db.php` is written and waits for a `db` slot. It checks the new lock query against tables like REDCap's, the stop at 2,000 records, and the scan of copied fields.
- Chromium: not yet. `tests/rights_exists_browser.py` waits for the `browser` slot; its four cases of the lost click should now pass.

Nothing of this has run on the live server: it has 2.6.2. After a deploy, repeat on pid 167 records 10 and 17 (EXISTS-2), record 12 (EXISTS-5), an import over record 13 followed by a scan (EXISTS-8), and the click on Save (EXISTS-10). The rows for P3 to P15 with the test account are owed as well.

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

- Live survey answers for a respondent with no login in the same browser. Without cookies REDCap refuses the question itself. The page source was read that way.
- Live rights of people who are not administrators: there is no test account.
- Valid times. All times in `perf.csv` were taken without the `bench` slot, most of them while memory was low. The counts of statements, exports and bytes are exact. When the slot opened again, 6 GB of memory were free, and the limit for a new run is 8 GB.
- A second Chromium run, for the same reason. `tests/rights_exists_page_perf.py` was not run; the page times come from the built-in browser.
- Two open tabs, the mobile app, the API, e-signatures, Multi-Language Management beyond the choice of the message.

## Needs the user

These were the questions of 2026-12-13. Each was settled by its recommendation; the user can still change it.

1. The test account exists (`uvtag_tester`). Its live checks of this tag are owed.
2. EXISTS-9: the page source no longer says what the condition was.
3. EXISTS-11: one question reads at most 2,000 records.
4. EXISTS-6: the guide says that `@UVEXISTS=record` does not serve Double Data Entry before the merge.

## Files

`tests/rights_exists_world.php`, `_php.php`, `_cases.php`, `_js.cjs`, `_index.php`, `_scale.php`, `_server.php`, `_browser.py`, `_page_perf.py`. They are committed with the fixes, together with `_mutations.py` and `_fixes_db.php`.

Left on the server in pid 167: the test dictionary, 14 made-up records, a repeating form, a second event, the survey on `intake`, and a lock on form `result` of record 12.
