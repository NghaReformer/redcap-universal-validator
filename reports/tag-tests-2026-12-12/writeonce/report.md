# @UVWRITEONCE on 2.6.2 (a3209a7): report, 2026-12-13

**The live run is still open.** It could not be done before the restart (Chrome hung) or after it (the Claude extension is not connected).
Everything below comes from local tests: 505 checks in PHP on a small simulated REDCap, 79 checks in headless Chromium, and the log
reader on three real database servers. `matrix.csv` has 624 rows: 552 pass, 37 fail, 35 not run. Every person P1 to P20 has rows.

| Severity | Proven | Suspected |
|---|---|---|
| High | 3 | 0 |
| Medium | 2 | 2 |
| Low | 4 | 1 |
| Info | 1 block with 7 notes | 0 |

## Does not hold

1. Ordinary text in a Notes field (`',` at the end of a line) hides every change of the record's locked fields from the audit and the scan (WRITEONCE-1).
2. Renaming or deleting one role in User Rights opens the field for everybody, on the survey too (WRITEONCE-2).
3. The scan misses locked values wiped by deleting a form's data or a repeating instance, and says it is complete (WRITEONCE-3).
4. The notice after a save blames every later saver (WRITEONCE-4).
5. A save reads the log rows of every project that uses the same record name: 191,175 rows instead of about 60 with 1,000 other projects (WRITEONCE-5).

The other findings are in `findings.md`.

## Holds

- The lock is the same for every kind of form right (0 to 3, 128 to 154, unknown, missing), group, design right and administrator. Only the named role opens the field.
- Expired, suspended and removed people hold no role. Roles that cannot be read lock the field for everybody, with a note.
- A role changed while the page is open is judged at the save. A survey respondent never holds a role.
- Two tabs, a save sent by hand, an import and an API call over a locked value are found by the next save or the scan, with who and when. The same wrong value saved again later gets an entry of its own.
- Instances of a repeating form or event are locked one by one. Set, cleared and set again works.
- All 45 wrong settings give a message. Calc, checkbox, file and descriptive fields are refused with a reason.
- Mouse and keyboard cannot change a locked text box, notes box, dropdown, search dropdown or radio. `@UVCHOICES` on the same field does not trap the form.
- No value and no role name is in the page, apart from the saved code of a dropdown or SQL field, which the form shows anyway.
- 200 locked fields cost no more database reads than one: 1 query for a page view (3 with roles), 4 for a save (6 with roles). The page settings grow from 365 to 1,652 bytes.
- The tag's own suites pass. Its mutation script killed all 306 mutations (12 skipped: no database or no intl).

## Fix run, 2026-12-20 (branch fix/writeonce-findings, from main 0c806f0)

Every finding has a fix state and the check that proves it in `findings.md` ("Fix state"). In short: fixed
WRITEONCE-1 (a, b), 2, 3, 4, 6, 7, 9, 10, 12, 14, 15, 16, 17; 1 (c) on 2026-12-22 (below). Refuted live: 8. Not
fixed: 5 (needs a stored row floor), 11 (how REDCap logs an allocation is unknown; the
guide now says so), 13 (left as written, testbed sheet corrected).

Live on pid 177 (built-in browser, live slot, 2026-12-13 05:12 to 05:35 and 2026-12-20 20:57 to 21:05): the server
runs 2.6.2, so the fixes were not tried there. Confirmed live on 2.6.2: WRITEONCE-1, 2, 4, 12, 14, 15, 16, 17;
refuted: 8. On 2026-12-20 `uvtag_tester` (forms `t_main:130`) was added by the rights CSV import, viewed as, and saw
every saved field locked with its note; the save made while viewing as was logged under the administrator's name
(WRITEONCE-12). "[Stop viewing as user]" was chosen and `super_user_not_impersonator` read 1. Then the REDCap session
had ended (sign-in page), so the rows for `t_main:129` and `128` were not run. The REDCap tab is closed and the
live slot released. `uvtag_tester` keeps `t_main:130, t_other:129, t_secret:128` on pid 177.

Suites on the branch: `rights_writeonce_php` 210 checks, `_bypass_php` 177, `_config_php` 113, `_cost_php` 6, all
passing; `writeonce_php` 261, `writeonce_module_php` 170, `writeonce_live_twin_php` 103, `writeonce_dom_js` 154,
`writeonce_live_twin_js` 61, `registry_php` 379, `annotation_php` 876, `hosting_php` 247, `return_in_loop_php` 26,
`scan_page_php` 479, `scan_worker_php` 748, `scan_report_php` 196, `scan_client_js` 206 and the others listed in
the coordinator message, all passing. The matrix files `matrix_rights_writeonce_*.csv` were written again on the
branch (no NUL bytes).

Mutations (`tests/writeonce_mutations.py`): 339, of which 327 killed and 12 skipped (the SQL ones need `UV_DB_HOST`). The first full run left 5 alive; each got a check (a dropdown's configuration error, a line of no known shape after a radio in a creating row, the notice texts with and without roles), and a rerun of those 5 killed all of them.

## Not run, and why

- **Live, as administrator and as survey respondent:** see above. The dictionary is ready on project 177. The steps are in `after_restart.md`.
- **Live, rights of P3, P4 and P6 to P15, P19 and P20:** the REDCap session ended on 2026-12-20 before they ran; P5 and P2 ran.
- **Times that count:** the bench slot is closed. The times in `perf.csv` were taken on a busy computer. Queries, bytes and rows read are exact.
- **Page cost in a browser with 50 to 2,000 locked fields:** written (`--perf`), not run, because no new browsers were allowed.
- **API with a token, the mobile app, randomisation on the server, double data entry with two people:** they need a token, a device, a set-up or accounts.

## Needs the user

1. WRITEONCE-1 (b), built: a `@UVWRITEONCE` rule problem of one record names it in the module log, as a finding
   does, and the user guide says so. It changes what the log stores; confirm or ask for it to be taken out.
2. WRITEONCE-1 (c): the user decided on 2026-12-21 that the scan lists the records. Built on 2026-12-22, see below.
3. WRITEONCE-2 and WRITEONCE-3 were built as proposed (locked when a role is gone; the scan fixed, not the guide).

## WRITEONCE-1 (c), 2026-12-22 (branch fix/writeonce-1c, from main 2874aeb)

What the scan stores. A `@UVWRITEONCE` field whose history the record's own log does not let the scan read (a save
the log does not spell out, a value the log never shows saved, a deletion it cannot place, a save that names no
event, a record whose start it cannot find or read, more saves than are read) becomes one finding row: record,
event, instance, field, check `writeonce`, reason `not-checked`, no value. The rule problem that says why is kept as
before, once per rule and reason, naming no record. Roles that cannot be read, a log that cannot be read, and a field
the reader was not told of are faults of the project or of the moment, and list no record.

The bound. These rows are findings, so the existing detail limit holds them: `scan-max-detail-findings` (1,000,000)
and `scan-max-detail-bytes` (512 MiB), never above the system limits. Past either limit the run keeps counting,
stores no more rows, is marked truncated, and the report says "Some findings were not kept, because the scan
reached the limit this project allows." The findings page reads them a page at a time, as it reads every finding.

Who sees them. The report gate is unchanged: a reader needs rights to every form the run reads and must be in the
run's group scope (a group designer's run holds only the group's records). A row is on the rule's own form, which
the run reads. No new store, no schema change.

Not run: the live steps (the REDCap login is lost, and only the user may sign in), the MySQL matrix and the DB-backed
mutations (12 skipped, no `UV_DB_HOST`).

## Files (2026-12-13; now committed on fix/writeonce-findings)

`tests/rights_writeonce_sim.php` (the simulated REDCap), `rights_writeonce_php.php`, `rights_writeonce_bypass_php.php`,
`rights_writeonce_config_php.php`, `rights_writeonce_cost_php.php`, `rights_writeonce_db_php.php`, `rights_writeonce_browser.py`,
and this folder. No module code was changed. The server project holds the new dictionary and no records.
My file tool may not write in the main checkout, so the report is here in the worktree. Older test CSV files of mine in the main folder are out of date.
