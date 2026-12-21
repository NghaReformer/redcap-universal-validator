# @UVCOUNTER on 2.6.2 (a3209a7), 2026-12-12

No module code was changed and nothing was committed.

## Tested

- **People, P1 to P20** (`tests/rights_counter_php.php`, 638 checks, run twice with the same answers): four counters (plain,
  on another form, per group, per person), both generations of form codes, four ways REDCap can answer a person in a
  group, then the save, the note, the module log, the audit, the scan, surveys and imports.
- **Settings:** every key and its limits, 11 broken settings, 10 neighbour tags, 5 refused neighbour tags, arithmetic,
  Missing Data Codes, repeating forms and events, arms, renamed, deleted and moved records, renamed and reused groups.
- **Many people at once on four servers** (`tests/rights_counter_db_php.php`, two runs): 2, 10 and 50 saves at once through the
  whole save hook, one record saved by many, one person screened by many, connections lost at a random statement,
  a row held by another transaction, a caller's open transaction.
- **The page in Chrome** (`tests/rights_counter_js.cjs`, one run): typing, keyboard, screen reader marks, 375 px, survey, forms
  of 50, 500 and 2,000 fields.

## Holds

- No number was given twice within one count, on any server, in any round. No claim was left behind after lost connections.
- Every kind of person gets the right number and the right group prefix, also with no right to the counter's form, with
  unreadable rights, expired, or with codes 128 to 154. Form rights never decide whether a number is given.
- A survey respondent sees neither the number nor the settings. A number is given only when the response is complete.
- The page carries only the field's name. 25 counters add 939 bytes to it.
- Script in labels, record names and the format does not run in the note.

## Does not hold

19 findings in `findings.md`: 1 High, 6 Medium, 12 Low (1 of them suspected).

1. COUNTER-1: one locked form stops the numbers of all other forms, and the note says they were written.
2. COUNTER-3: when no number can be given, the person is told nothing. With many saves of one person at once, up to 48 of 50 ended so.
3. COUNTER-4 and COUNTER-7: a reused group name, or `{dag}{seq}` with no separator, puts the same ID on two records, and no
   check reports it.

## Not run

- **Live server (pid 168):** nothing. Chrome answered no script call in three tries between 23:24 and 23:45; the machine was
  out of memory. The dictionary upload was sent once and its answer never came, so pid 168 may hold my dictionary (forms
  `t_main`, `t_other`, `t_secret`, counters `all_seq`, `site_seq`, `key_seq`, `hid_seq`, `calc_seq`, `lock_seq`, `req_seq`). No
  record was made. 28 rows in `matrix.csv` are `not-run`.
- **Rights live:** no approved account that is not an administrator.
- **Timings:** not valid on this machine today. `perf.csv` holds statement counts and rows read, which load does not change, and marks
  every time as not valid.
- **400,000 records:** see `perf.csv`.

## Needs the user

- Restart the computer, then run the 16 live rows, the page test and `tests/rights_counter_perf.php measure` again.
- COUNTER-1 rests on REDCap's documented answer for locked forms. Confirm it live first: lock `t_other`, save `t_main`.
- COUNTER-12: should double data entry records be numbered at all?
- There is no setting that stops a counter at a highest number (`cap`). The task named one; the tag refuses it.

## Files

Committed on `fix/counter-findings`: `tests/support/rights_counter_harness.php`, `tests/rights_counter_php.php` (in
CI), `tests/rights_counter_db.php` (was `rights_counter_db_php.php`), `tests/rights_counter_perf.php`,
`tests/rights_counter_browser.js` (was `rights_counter_js.cjs`; needs Chrome, so not in CI), and this folder.

## Fixes, 2026-12-21

On `fix/counter-findings` from main a9a3352. The fix state of each finding, with the test that proves it, is the table at
the top of `findings.md`; the release note is `changelog.md`. Fixed: the retire race and COUNTER-1, 3, 5, 6, 8, 9, 11, 13,
14 (MariaDB only), 16, 17, 18. COUNTER-2 and 15 were fixed in main before. Left for the user: COUNTER-4, 7, 10 (one index
on `label`, a schema change), COUNTER-12 (double data entry) and COUNTER-19 (case of user names). The live rows are still
not run: the REDCap login was lost, and no live step is taken until the user signs in again.
