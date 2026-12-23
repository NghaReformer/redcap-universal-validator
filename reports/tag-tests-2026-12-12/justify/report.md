# @UVJUSTIFY: test report, v2.6.2 (a3209a7), 2026-12-12

## Fixes, 2026-12-23, branch `fix/justify-findings` (from v2.14.0)

Fixed: JUSTIFY-1, -2, -3, -4, -5, -7, -9 and -10. Open for the user: JUSTIFY-6 and JUSTIFY-8. `findings.md` has the
proof of each one, `changelog.md` the release text. v2.14.0 had fixed none of the ten.

Live on pid 176 (v2.6.2 is deployed there): the dictionary of ten made-up fields and 52 made-up records (JC1, JC2,
JB01 to JB50) were imported. REDCap 17.0.6 writes a calculated value as its own row "Update record (import) (Auto
calculation)" after the import, as JUSTIFY-2 supposed. v2.6.2 called no
reason of these imports old by mistake, so the fault itself was not seen live: it needs the two rows in different seconds. No rights were changed and nobody was viewed as another user.

Still not run: the fixed code live (v2.6.2 is deployed), rights live with `uvtag_tester`, the databases (Docker is
down), timings, and Chrome on the new note. The rest of this report describes v2.6.2.

## State on 2026-12-12

The local tests are complete. The live tests, the timings and the runs with a real browser on
large forms wait for the restart of the computer.

## Tested

- 762 rows in `matrix.csv`: 716 pass, 16 fail, 30 not run. Every person from P1 to P20 has rows.
- 39 kinds of person (all of P1 to P20, with both generations of form rights), each on the page, in the save
  audit, in the one-request scan and in the stored scan.
- The log: changes by another person, an import and the API; another log table; repeat instances; record
  names with spaces, quotes, accents and 100 characters; deleted and remade records; 10 to 10,000 saves.
- Every setting with right and wrong values, every refused kind of reason field, and the tag beside each of
  the other twelve tags.
- Four databases (MySQL 5.7 and 8.0, MariaDB 10.5 and 10.11), real Chrome with 31 checks, and the 13
  existing test files for this tag and its neighbours (0 failures). The mutation run killed 171 of 171
  changes; 22 more need a database and were skipped.

## Holds

- Rights change nothing: the verdict is the same for every person. It is also right when rights cannot be read,
  for an unknown rights code, on a survey and for a save with no signed-in person.
- The text of a reason is never in the page source, the module log or the scan report. The page learns only
  that a reason is old. Script text in a reason does not run.
- A reason excuses @UVALIDATE, @UVASSERT, @UVREQUIRED, @UVCHOICES, @UVWINDOW, @UVRANGE, @UVDELTA and
  @UVEXISTS. It never excuses @UVUNIQUE, @UVWRITEONCE or @UVCONFIRM.
- Spaces and missing-data codes are no reason. The save is held, nothing typed is lost, the focus goes to
  the broken field, and a screen reader is told. The note fits a 375 px phone and 200 % zoom.
- One change costs 36 to 49 steps on a form of 50 fields and on a form of 500. Project size has no effect.

## Does not hold

10 findings: 2 Medium, 6 Low, 2 Info. 9 proven, 1 suspected (JUSTIFY-2 needs one look at a live log).
The worst three:

1. JUSTIFY-1 (Medium): after 5,000 saves of one record in one event, an old reason excuses any new value.
2. JUSTIFY-2 (Medium): a reason imported with the inputs of a calculated field is called old.
3. JUSTIFY-3 (Low): when one value loses its reason a second time, the module log still ends with "justified".

## Cost

The check for an old reason reads the log of the whole record: 3 queries and 48 KB for 100 saves, 12 queries
and 2.4 MB for 4,900 saves. It runs when a form with a filled reason opens, and on each save with a reason.
The scan asks one more query for each record that has a finding and a reason (1,002 queries for 1,000
records). The fix for JUSTIFY-1 (stop at the newest save of both fields) removes most of this. Times measured
on the loaded computer are not valid and are not in `perf.csv`.

## Settings that do not exist

The task named a role, several roles, a minimum length and a list of rules the reason may excuse. This tag has
two settings only: `reason` and `message`. Anybody who can type in the reason field can justify. Roles
(`php/RoleBook.php`) belong to @UVWRITEONCE. The README says so for the length (README.md:2141), but not for roles.

## Not run

- Live, pid 176: nothing was uploaded and no record was made. From 22:05 Chrome did not answer script calls on
  chpr-redcap.org. The dictionary and the list of checks are ready (`live_dictionary.csv`, last rows of
  `matrix.csv`).
- Live rights checks: `test_account` is null, so there is no approved person who is not an administrator.
- Timings and the form of 2,000 fields in a real browser: the `bench` and `browser` slots are closed.

## Needs the user

1. Restart the computer and sign in to REDCap. After that this session can do the live part (about 1 hour).
2. A test account that is not an administrator, for the live rights checks.
3. A decision: should "who may justify" be a setting (a role, as @UVWRITEONCE has)? Today everybody may.
4. A decision: should a reason have a minimum length? Today one full stop is enough, as documented.

## Files

`tests/rights_justify_php.php`, `rights_justify_page.php`, `rights_justify_steps.cjs`, `rights_justify_mysql.php`,
`rights_justify_perf.php`, and in this folder `browser/rights_justify_browser.cjs`.
