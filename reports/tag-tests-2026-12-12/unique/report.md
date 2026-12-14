# @UVUNIQUE on 2.6.2 (commit a3209a7): what was tested, 2026-12-12

The test of 2026-12-12 changed no module file; the fixes came after it, see the next section. Details are in `findings.md`, one row a check in
`matrix.csv`, work counts in `perf.csv`.

## After the fixes (2026-12-14, branch `fix/unique-findings`)

Every one of the 17 findings has a fix; the table at the start of `findings.md` says which and what holds
it.

| What | Checks | Failing |
|---|---|---|
| `tests/rights_unique_db.php`: 20 kinds of person, rules, groups, index, surveys, random data | 1,766 an engine, all four | 2 rows of the case `index`; they pass since 1d6e501 and 82dec69 (rerun on all four engines) |
| The module's database cases `lookup_index` and `uniqueness`, on MySQL 5.7, MySQL 8.0, MariaDB 10.5 and 10.11 | 346 an engine | 0 |
| Live rights on pid 166 with `uvtag_tester`: person with and without a group, designer, role, read-only form, barred form; on the released 2.6.2 | 21 | 2 (UNIQUE-2 and UNIQUE-10, both fixed here) |
| Mutations: `unique_max` 158, `lookup_edge` 32, `rights` 63, `counter` 87 (3 more need a database), `confirm` 174, `exists_where` 41 | 555 | 0 survived |
| Mutations of the value index (`lookup_index`, 62): the 6 without a database, and 16 of the 56 with one: the 9 new ones and the 7 of the keys, on MariaDB 10.11 and MySQL 5.7. The other 40 were not run | 22 | 0 survived |
| The database cases `lookup_walk`, `lookup_live` and `field_values`, 6 random walks of 120 steps, on all four engines | 56 an engine | 0 |
| Every PHP suite (117) and node suite (80) of `tests/` on PHP 8.3, before 1d6e501 | 197 suites | 1, `cli_guard_php`: two files of the @UVRANGE test; fixed by 7a6bf25 on `integrate/2.7.3` |
| 27 PHP suites of the lookups on PHP 7.4 | 27 suites | 0 |

The server still runs 2.6.2, so the fixes themselves were not seen live.

The last of these runs found one gap in the fix of UNIQUE-15: the daily look forgave 20 missing records, so a
field of 20 records or fewer that had lost every key was not seen. It is closed (1d6e501) and has its own
check and mutation.

Open: none of the findings. Seen on the way and left: when the browser holds a page still for more than 10
seconds while it opens (a window that is hidden), the line says "no answer in time" although the answer is
there; leaving the field asks again.

## Result on 2.6.2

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

## What did not

See `findings.md`. UNIQUE-1, 2, 3, 6, 7 and 10 were seen on the live server too.

## Not run, and why

- **Times.** The bench slot is still marked closed, also after the restart of 2026-12-13 03:49. Queries, records and rows were counted. `tests/rights_unique_perf.php` measures the times once the machine is quiet.
- **400,000 records on MySQL 5.7, MySQL 8.0 and MariaDB 10.5.** The computer was out of memory. 100,000 were counted there, and 400,000 on MariaDB 10.11.
- **Live:** data import, the scan and the limit of 120 were run locally only. The survey queue was not run at all. The live checks used the app's built-in browser, as the user decided, because Chrome was not connected.
- **Live rights of people who are no administrator.** Run on 2026-12-13 with the account the user approved, 21 rows; see above.
- **Double data entry on the live server** (run on the stand-in and on four databases), **the mobile app, a real screen reader, 200 % zoom, a touch screen.**

## Needs the user

1. UNIQUE-4: answered on 2026-12-13. One participant's two entries (`100--1`, `100--2`) and the merged record count as one record.
2. UNIQUE-13: answered on 2026-12-13 ("Fix them"). What a record already holds is not counted.

## Files left

- Committed: `tests/rights_unique_world.php` (stand-in for REDCap over a real database), `rights_unique_db.php`, `rights_unique_js.cjs`, `rights_unique_steps.cjs`, `rights_unique_perf.php`, `rights_unique_run.php`, `rights_unique_form.html`, `rights_unique_mock.php`, `rights_unique_shared_php.php`. They write their rows to `tests/out_unique/`, which git ignores.
- This folder is in the worktree too: the file tool refuses the main checkout. Project 166 keeps its test data: records 1, 2, ab1 and 8742-1, the role "UV clerk", the user `uvtag_tester` in that role and in North, two events, surveys on `t_main` and `t_other`, no invitation sent. Only `live_dictionary.csv` was also written to the main checkout's folder, before that was known.
