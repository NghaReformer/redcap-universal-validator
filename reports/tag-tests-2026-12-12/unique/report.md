# @UVUNIQUE on 2.6.2 (commit a3209a7): what was tested, 2026-12-12

No module file was changed and nothing was committed. Details are in `findings.md`, one row a check in
`matrix.csv`, work counts in `perf.csv`.

## Result

17 findings: 2 High, 7 Medium, 5 Low, 3 Info. The duplicate check itself gives the right answer for every
kind of person. What is wrong lies around it: the page moves under the mouse, the notice after a save tells
too much, and an answer once given is never asked again.

## What was run

| What | Checks | Failing |
|---|---|---|
| Every kind of person (P1, P3 to P8, P11, P13, P14, P20), 22 persons, 6 settings each, 6 rules, on MariaDB 10.5 | 1,322 | 12 (one cause, UNIQUE-2) |
| Groups, values, record names, events, repeats, index, limit, surveys, configuration, form levels, double entry, on each of MySQL 5.7, MySQL 8.0, MariaDB 10.5 and 10.11 | 444 an engine | 24 an engine, the same ones |
| Random data against an independent answer worked out from the rows: live check, save audit and one-request scan; in 192 of the rounds the stored scan's candidates too | 492 rounds over 12 rules | 0 |
| Live on pid 166, REDCap 17.0.6: entry form, repeating form, two events, surveys, as administrator and as respondent | 37 | 8 (UNIQUE-1, 3, 6, 7) |
| The page, on the DOM stand-in | 46 | 7 |
| The module's own suites for this tag (PHP 8.3, node) | 11 suites | 0 |
| The module's own database cases `uniqueness`, `lookup_index`, `lookup_live`, `lookup_walk`, MariaDB 10.11 | 362 | 0 |
| Two gaps in code that all tags share, without a database | 6 | 1 |
| Mutation runners `unique_max` (132) and `lookup_edge` (32) | every mutant killed | 0 |

## What holds

- **Rights.** Administrator, designer, clerk, role, group, no group: each gets the answer the docs promise, with form levels 0 to 3, 128 to 130, 138, 146 and 154, as numbers and as text. Unknown levels grant nothing and say why.
- **Groups.** A value another group holds is found, and neither the record nor the group is named, whether or not REDCap hands the module the other groups' records. A record moved to another group, or a person switched to another group, while the form is open: refused with a reason. Records in no group are one group under `dag`.
- **Forged requests.** Another field, another form, another record, no form, SQL text, `%` and `_`, nine values, an array: nothing learned.
- **Surveys.** A respondent gets yes or no, never a record. A field without opt-in, an Identifier, another survey's link: the same refusal. 30 questions a minute. No notice and no record in the page source.
- **Values.** Case, spaces, accents, Unicode, quotes, markup, missing data codes, numbers by value, dates in each format: page, audit and scan agree.
- **Index.** Built ahead by the cron, built by the first question, stale, a table missing, a save not yet committed on another connection: right answers. With it turned off too.
- **Limits.** Question 121 in a minute says it could not check. A save is never held by an unanswered question, and the audit still finds the duplicate.
- **Work done.** The same at 1,000 and at 400,000 records for every rule but one kind (UNIQUE-8): 9 queries for a free value, 11 for a taken one, 157 for 30 fields in one request, 1 query and 1 record for a page. The same on all four engines.
- **Page work.** 9 element look-ups a rule as the form opens, 6 for a changed value whatever the size of the form (50, 500, 2,000 fields).

## What does not

See `findings.md`. Nothing is fixed in `main`. UNIQUE-5 and UNIQUE-17 are fixed in uncommitted work on `fix/choices-findings` (probes pass there, 2026-12-13 04:15). UNIQUE-1, 3, 6 and 7 were seen on the live server too. First UNIQUE-1 (a lost click; on a survey the old answer stays), UNIQUE-2 (the notice), UNIQUE-3 (stale answers).

## Not run, and why

- **Times.** The bench slot is still marked closed, also after the restart of 2026-12-13 03:49. Queries, records and rows were counted. `tests/rights_unique_perf.php` measures the times once the machine is quiet.
- **400,000 records on MySQL 5.7, MySQL 8.0 and MariaDB 10.5.** The computer was out of memory. 100,000 were counted there, and 400,000 on MariaDB 10.11.
- **Live:** data import, the scan and the limit of 120 were run locally only. The survey queue was not run at all. The live checks used the app's built-in browser, as the user decided, because Chrome was not connected.
- **Live rights of people who are no administrator.** No approved test account.
- **Double data entry, the mobile app, a real screen reader, 200 % zoom, a touch screen.**

## Needs the user

1. UNIQUE-4: answered on 2026-12-13. One participant's two entries (`100--1`, `100--2`) and the merged record count as one record.
2. UNIQUE-13, still open: should the questions a form asks about its own saved values count against the 120 a minute?

## Files left

- In the worktree `test-tag-unique-3de7c1`, not committed: `tests/rights_unique_world.php` (stand-in for REDCap over a real database), `rights_unique_db.php`, `rights_unique_js.cjs`, `rights_unique_steps.cjs`, `rights_unique_perf.php`, `rights_unique_run.php`, `rights_unique_form.html`, `rights_unique_mock.php` and `rights_unique_shared_php.php` (the mock is a copy from the @UVWINDOW session), `tests/out_unique/` (raw results).
- This folder is in the worktree too: the file tool refuses the main checkout. Project 166 keeps its test data: records 1, 2 and ab1, two events, surveys on `t_main` and `t_other`, no invitation sent. Only `live_dictionary.csv` was also written to the main checkout's folder, before that was known.
