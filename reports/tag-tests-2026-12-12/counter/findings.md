# @UVCOUNTER on 2.6.2 (a3209a7): defects

Worst first. "Test" names the check in `tests/rights_counter_php.php` unless it says otherwise. Guide lines are those of
`docs/action_tag_validation_examples.md`. Every PROVEN finding was seen twice, the second time from a
clean start, except where it says so. All were seen on local doubles or local databases. None is confirmed on the live server.

## Fix state, 2026-12-21 (branch `fix/counter-findings`, from main a9a3352)

| Finding | State | Test that proves it |
|---|---|---|
| Race in `CounterStore::retire()` (FROM_COORDINATOR_2026-12-14.md) | fixed, 4893c49 | `counter_php.php` "race: ..." (4 checks), `tests/mysql/cases/counter.php` "two connections: ..."; 12 runs of the counter case in a row on MariaDB 10.11 after this fix and 10 more on the final code, none failed |
| COUNTER-1 | fixed, d95caa5 | `rights_counter_php.php` section 1f (P14), 4 checks |
| COUNTER-2 | fixed in main before this branch (2.7.4, 2.9.0) | `rights_counter_php.php` P11 and P15 note checks |
| COUNTER-3 | fixed, d95caa5 | `rights_counter_php.php` P9 (2) and P5 (2) |
| COUNTER-4 | open: needs an index on `label` (a schema change), for the user | known defect in `rights_counter_php.php` P10 |
| COUNTER-5 | fixed, d95caa5 | `rights_counter_php.php` P5 "Missing Data Code 999" (2) |
| COUNTER-6 | fixed, d95caa5 | `rights_counter_php.php` P5 and P17 (4), `counter_php.php` "a record made since the counter adopts nothing" |
| COUNTER-7 | open: needs the same index, or a `format` refused, for the user | known defect in `rights_counter_php.php` P10, P3 |
| COUNTER-8 | fixed, d95caa5 | `rights_counter_php.php` P5, P17 (2) |
| COUNTER-9 | fixed, d95caa5 | `rights_counter_php.php` P5, P17 (2) |
| COUNTER-10 | open: needs the same index, for the user | known defect in `rights_counter_php.php` P10 |
| COUNTER-11 | fixed, d6f0b3b | `rights_counter_php.php` P14, `counter_php.php` "one renamed away ... comes back", database case "comes back under the record it was renamed to" |
| COUNTER-12 | open: how double data entry shares a number changes what is stored, for the user | known defect in `rights_counter_php.php` P18 (2) |
| COUNTER-13 | fixed, 74cae20 | `counter_dom_js.cjs` (3 checks) |
| COUNTER-14 | fixed on MariaDB, 74cae20; MySQL cannot be asked without the PROCESS privilege | `rights_counter_php.php` "a save inside START TRANSACTION" (3) |
| COUNTER-15 | fixed in main before this branch (2.7.1) | `rights_counter_php.php` "the same tag on both forms" |
| COUNTER-16 | fixed, 74cae20: a row that cannot be placed answers "unknown", never "no" | `rights_counter_php.php` P17 (3) |
| COUNTER-17 | fixed, 74cae20 | `rights_counter_php.php` "a deadlock as the number is written" (2) |
| COUNTER-18 | fixed, 74cae20 | `rights_counter_php.php` "three counters on a form read the record as often as one counter" |
| COUNTER-19 | open (suspected): folding the case changes existing strata, for the user | known defect in `rights_counter_php.php` P20 |

Each fix has a mutation in `tests/counter_mutations.py` that the named suite kills.

### COUNTER-1 [High] [PROVEN] One locked form stops the numbers of every other form, and the note says they were written

- **Who:** everybody who saves a record in which another form with a counter is locked (P14, so also P1 to P8).
- **Steps:** form A holds `c_here`, form B holds `c_lock`, both `@UVCOUNTER={"when":"[e]='1'"}`. Lock form B of record 1
  while its counter is blank. Save form A with `e` = 1. Save it twice more.
- **Expected:** `c_here` on the open form A holds 1. The guide says the module writes each number into its blank field
  (line 5797), and "a number once given stays with its entry" (line 5662).
- **Actual:** both fields stay blank after every save until somebody unlocks form B. The ledger has given both numbers.
  The note on the next page reads "The module wrote: Record 1, c_here: was given the number 1." Nothing was written. The
  module log has one `uvalidate-audit-error` with REDCap's refusal; the person at the screen sees only the note.
- **Limit of the proof:** run on a local REDCap double that refuses the whole `REDCap::saveData` call when a field is on a
  locked form, as REDCap documents for `removeLockedFields` = false. Not yet seen on the live server.
- **Cause:** `UniversalValidator.php:6205` (`flushCounterWrites`) puts the numbers of all forms into one
  `REDCap::saveData`, and REDCap refuses the whole call when one field is on a locked form. `counterOutcome`
  (`:6190`) keeps the note before that write is tried.
- **Test:** section 1f, "one counter on a locked form, one on the open form", "the note does not say a number was written".
- **Fix:** write one call per form, or on an error write the fields one by one. Keep the notes until the write has
  succeeded, and tell the person which number could not be written and why ("the form is locked").

### COUNTER-2 [Medium] [PROVEN] The note after a save shows the number of a form the person has no access to

- **Who:** P11 with "No access" (0 or 128) to the counter's form, P15 when the rights cannot be read.
- **Steps:** `c_dag` (`{dag}-{seq:4}`) is on form B and counts when a question on form A is 1. A clerk with edit right on
  A and no access to B saves A.
- **Expected:** the number is written (the guide says so, line 5798), and the clerk does not see values of form B.
- **Actual:** the next page tells the clerk "Record 1, c_dag (c_dag): was given the number north-0001." With `key` it also
  says "this person was counted before, so the field holds their number", which tells the clerk that the person is
  already in the study. The module already knows the clerk may not see it: the log entry carries `saver_may_edit` 0.
- **Cause:** `noteAfterSave` (`UniversalValidator.php:232`) and `afterSaveNoticeHtml` (`:287`) read no form rights.
- **Test:** section 1b, both code generations; section 1g.
- **Fix:** in `noteAfterSave`, leave out a field on a form where the person has no access, and leave it out when the
  rights cannot be read.

### COUNTER-3 [Medium] [PROVEN] When no number can be given, nobody at the screen is told, and some cases are not even logged

- **Who:** everybody (P1 to P20). Worst for two people who screen the same person at the same moment.
- **Steps and actual:**
  1. Counter with `key`. N people each save a new record of the same person at once. One save gives the number; a save
     that meets it half done gives none and says nothing: no note, no log entry. The audit leaves a claim younger than
     300 seconds out of its findings, too. Left blank on real servers, of 50 saves: MySQL 8.0 1 and 1, MySQL 5.7
     6 and 8, MariaDB 10.5 6 and 48, MariaDB 10.11 4 and 14 (two rounds each).
  2. A request dies after it claimed the entry (PHP stopped, connection lost). For 300 seconds every save of that record
     gives no number, no note and no log entry.
  3. The counter is paused, the group cannot be read, the ledger is missing, the form is locked: logged, but the person
     sees nothing.
  In each case the box goes on saying "Assigned when the record is saved" on a record that has been saved.
- **Expected:** "The module never fails silently" (line 131).
- **Cause:** `CounterAssigner.php:138, 148, 182, 225, 262` answer `busy`; `counterOutcome`
  (`UniversalValidator.php:6172`) returns without a word for `busy`, and at `:6169` logs the others and keeps no note.
- **Test:** section 3, "a request that died" and "settings changed"; section 1d; `tests/rights_counter_db_php.php`, part 3.
- **Fix:** on `busy`, look again two or three times within about 300 ms (the other save needs a few statements). If there
  is still no number, log it and keep a note: "no number was given yet. Open the record and save it again."

### COUNTER-4 [Medium] [PROVEN] A new group that takes an old group's name prints the same IDs again, and nothing reports it

- **Who:** projects with `{dag}` in `format` (P4, P6, P8, P10).
- **Steps:** `@UVCOUNTER={"scope":"dag","format":"{dag}-{seq:4}"}`. Group `north` numbers record 1 as `north-0001`. Rename
  the group to `nord`. Make a new group named `north`. Save a new record in it.
- **Expected:** two records never show the same ID, or a finding names them. The guide says numbers have "never repeats"
  (line 5627).
- **Actual:** records 1 and 3 both hold `north-0001`. The audit and the scan find nothing. The guide only says the new group
  "gets a count of its own" (line 5848), not that its IDs are the old ones.
- **Cause:** `uv_counter_entry` is unique on counter, stratum and number (`php/Scan/Schema.php:1137`), not on the text.
  `CounterStore::groupToken` gives the new group a fresh count.
- **Test:** section 2f.
- **Fix:** before a text is written, look for it under another stratum of the counter (index `ix_label` without the
  stratum) and take the next number while it is taken. Or report two entries with one text in the scan. State it in the
  guide at least.

### COUNTER-5 [Medium] [PROVEN] A Missing Data Code in the field is read as a number when the counter is made

- **Who:** projects that put the tag on a field that already holds data and use numeric codes such as 999 or 9999.
- **Steps:** Missing Data Code `999, Unknown`. The field holds 4 in one record and 999 in another. Add `@UVCOUNTER`, save a
  new record.
- **Expected:** the next number is 5, and the record with the code is reported as `differs` (line 5895 names a Missing
  Data Code).
- **Actual:** the next number is 1000. The record with the code gets 999 as its own number on its next save, with no
  finding. The start cannot be put back: `from` does not go down (line 5765).
- **Cause:** `counterAdoptBelow` (`UniversalValidator.php:5920`) and `takeOver` (`CounterAssigner.php:376`) do not know the
  project's codes.
- **Test:** section 3, "a numeric Missing Data Code in the field".
- **Fix:** skip the project's codes in both places. Show the designer, once, the number the counter will start from and
  which record holds it: one old typing error such as 677123456 moves every count for good.

### COUNTER-6 [Medium] [PROVEN] A number typed by hand is accepted as given when it is below the old maximum

- **Who:** P1 to P8 and imports (P17), in a project whose field held numbers before the tag was added.
- **Steps:** the field holds 1, 2, 3 and 500. Add `@UVCOUNTER`. Record 12 is saved with 77 in the field (import, or a page
  where the script did not run). Record 11 is saved with 3 before record 3 is saved again.
- **Expected:** "Each of those numbers becomes its entry's number on that record's next save. Any other text in the field
  is kept and reported" (line 5862).
- **Actual:** 77, which no record held, is accepted with no finding. Record 11 takes 3. Record 3, the true holder, is then
  reported as "Not the number the counter gave" for good. Until each old record is saved again, the scan lists all of
  them as `differs` too (4 of 4 in the test), so the real cases are lost in the list.
- **Cause:** `takeOver` (`CounterAssigner.php:376`) checks only that the number is below `adopt_below`, not that this record
  held it when the counter was made.
- **Test:** section 3, "numbers typed by hand under the adoption line".
- **Fix:** adopt only when REDCap's log, or the data table, shows that no other record holds the number. In the scan, give
  an old number that waits for adoption a reason of its own.

### COUNTER-7 [Medium] [PROVEN] `{dag}{seq}` without a separator gives two records the same ID

- **Who:** any project with group names that end in digits, such as `site1` and `site11`.
- **Steps:** `@UVCOUNTER={"scope":"dag","format":"{dag}{seq}"}`, groups `site1` and `site11`. Save 11 records in `site1` and 1
  in `site11`.
- **Expected:** the tag is refused, or the IDs differ.
- **Actual:** both records hold `site111`. No configuration message, no finding in the audit or the scan.
- **Cause:** `AnnotationRules::counterText` (`php/AnnotationRules.php:4459`); `counterFormatProblem` accepts the template.
- **Test:** section 3, "{dag}{seq}".
- **Fix:** refuse a `format` in which `{dag}` touches `{seq}` with no character that is not a digit between them, when the
  count is kept per group.

### COUNTER-8 [Low] [PROVEN] Typed text is not reported when the person is not counted

- **Who:** data clerks and imports (P5, P17).
- **Steps:** `when` is `[e]='1'`. Record 1 is counted and holds 1. Record 2 has `e` = 0 and gets 1 by an import.
- **Expected:** `differs`, "text in an entry the counter never numbered" (line 5895).
- **Actual:** no finding in the audit or the scan. Two records show number 1.
- **Cause:** `findingsCounter` (`UniversalValidator.php:6515`) reports only when the entry is counted.
- **Test:** section 3, "text in an entry that is not counted".
- **Fix:** report `differs` for any text in an entry with no number, whatever `when` says.

### COUNTER-9 [Low] [PROVEN] A form on two events: a false "Numbered, but no longer counted"

- **Who:** longitudinal projects whose counter form is on several events, with `each` `record` (the default).
- **Steps:** `when` `[e]='1'` on a form at events 1 and 2. Save event 1 with `e` = 1: number 1. Save event 2 with `e` blank.
- **Expected:** no finding; the record is counted by event 1.
- **Actual:** the number is written at event 2 as well, and the audit and the scan report `no-longer-counted` there. The
  finding returns with each save of event 2 and cannot be cleared.
- **Cause:** `findingsCounter` reads `when` in the event at hand, and the entry is of the whole record.
- **Test:** section 3, "each record, the counter's form on two events".
- **Fix:** for `each` `record`, report it only when `when` holds in no event of the record.

### COUNTER-10 [Low] [PROVEN] A record moved to another group loses its number when it is renamed later

- **Who:** P10, P14.
- **Steps:** `scope` `dag`. Record 1 is numbered in `north`, moved to `south`, then renamed to 5. Save record 5.
- **Expected:** "A renamed record keeps its number" (line 5839).
- **Actual:** the entry does not move. Record 5 is reported as `differs` on each save and has no entry of its own.
- **Cause:** `takeOver` looks for the text in the group the record is in now (`CounterAssigner.php`, `findByLabel`).
- **Test:** section 3, "moved to another group and renamed later". The same happens after a corrected `with` value.
- **Fix:** look for the text in the whole counter; `gone` and `deleted` already keep other records safe.

### COUNTER-11 [Low] [PROVEN] A renamed record loses its number when the old id is used first

- **Who:** P14, anybody who may rename.
- **Steps:** record 1001 has number 1. Rename it to 1010. Make a new record 1001 and save it. Then save 1010.
- **Expected:** 1010 keeps number 1 (line 5839).
- **Actual:** the save of the new 1001 retires the entry. 1010 still shows 1 but is reported as `differs` for good.
- **Cause:** `CounterAssigner.php:133-141` retires the entry without looking for the renamed record.
- **Test:** section 3, "renamed 1001 to 1010".
- **Fix:** let `takeOver` also move a retired entry whose record the log shows as renamed.

### COUNTER-12 [Low] [PROVEN] Double data entry: one participant takes two numbers

- **Who:** P18.
- **Steps:** person 1 saves record `1--1`, person 2 saves `1--2`, a reviewer merges them into record 1.
- **Expected:** the guide says nothing about double data entry. A designer expects one number for one participant.
- **Actual:** `1--1` gets 1 and `1--2` gets 2. The merged record shows the number the reviewer picked and is reported as
  `differs` on each save. With a `key` all three share one number, which works.
- **Cause:** the record name REDCap hands the hook is used as it is (`settleCounter`). The test assumes that the hook gets
  `1--1` and `1--2`; that was not seen on the live server.
- **Test:** section 1j.
- **Fix:** give no number to a `--1` or `--2` record when the project uses double data entry, and number the merged record.
  Or say in the guide to use `key`.

### COUNTER-13 [Low] [PROVEN] The box promises a number that does not come, and does not look read-only

- **Who:** data clerks (P5 to P8).
- **Actual:** a blank box always reads "Assigned when the record is saved", also on a saved record of a person who does not
  meet `when`, whose `key` is blank, or whose counter is paused. The text is 207 px wide in a box of 158 px, so the end
  is cut off. A box with a number has the same colours, border and cursor as a box to fill in, with no title and no
  description, so a person who clicks in and types gets no answer. The text cannot be translated with Multi-Language
  Management.
- **Cause:** `js/engine.js:9639` and `attach` in `QRIDCounterInit`.
- **Test:** `tests/rights_counter_js.cjs`, four checks in headless Chrome, run once (the second run was cut off when the
  machine ran out of memory). `tests/counter_dom_js.cjs` shows the text and the missing marks again on a page double.
- **Fix:** "Numbered automatically" as the text. Give the box REDCap's read-only look and a `title` that says why it cannot
  be changed.

### COUNTER-14 [Low] [PROVEN] A transaction opened with START TRANSACTION is not seen

- **Who:** saves made by another module or script that opens a transaction without switching autocommit off (P17).
- **Expected:** "A save that runs inside a database transaction its caller opened gives no number, and the module log says
  so" (line 5815).
- **Actual:** on all four engines the save takes its numbers inside the transaction. Every other save of that counter then
  waits for the row until the caller commits. With a lock wait limit of 2 seconds, a save with four counters waited 6 to
  11 seconds and got no number; the default limit is 50 seconds for each counter.
- **Cause:** `inOpenTransaction` (`UniversalValidator.php:5770`) reads only `@@autocommit`, which stays 1.
- **Test:** `tests/rights_counter_db_php.php`, part 6 (four engines, MariaDB 10.11 twice).
- **Fix:** lower `innodb_lock_wait_timeout` for the ledger's statements to about 3 seconds, stop after the first counter
  that times out, and correct the guide. MySQL 5.7 and MariaDB have no simple question that shows an open transaction.

### COUNTER-15 [Low] [PROVEN] The save audit skips a counter on another form when both forms carry the same tag

- **Who:** everybody who saves (P1 to P20). Shared with every tag; the @UVWINDOW session reported it first.
- **Actual:** two fields on two forms with the identical `@UVCOUNTER` make one rule. A save of form A then does not report
  `differs` or `unwritten` on form B. Written differently (`"from":1` added) it does. The numbering itself is not
  touched, and the scan reports both.
- **Cause:** `UniversalValidator.php:627-629`. **Test:** section 3, "the same tag on both forms".
- **Fix:** test each field of the rule, not the rule as a whole.

### COUNTER-16 [Low] [PROVEN] The hour that comes twice in autumn hides a delete

- **Who:** servers in a zone with summer time.
- **Steps:** a record is numbered at 01:30, the clock goes back, the record is deleted at 01:10 (40 minutes later) and its
  id is made again.
- **Expected:** the new record "gets the next number" (line 5831).
- **Actual:** the log reader answers "not deleted", so the old number is written into the new person's record.
- **Cause:** `ValueHistory::endedSince` (`php/ValueHistory.php:292`) compares local time texts.
- **Test:** section 3, "the clock goes back". **Fix:** compare from one hour earlier, and by `log_event_id` inside that hour.

### COUNTER-17 [Low] [PROVEN] On MariaDB 10.11 a deadlock costs a save its number, and the module does not try again

- **Who:** people who save at the same moment, seen when a counter is new and its table nearly empty (P1 to P8).
- **Steps:** 10 people each save a first new record at once, on MariaDB 10.11.18.
- **Expected:** 10 numbers.
- **Actual:** 9. The server refused one `UPDATE uv_counter_entry SET seq = 3, status = 'assigned'` with 1213 "Deadlock found ...
  try restarting transaction". That record has no number until its next save, the number 3 stays a gap, and the person is
  told nothing. Seen in 2 of 14 rounds with 10 people, not in 2 rounds with 50. Not seen on MySQL 5.7, MySQL 8.0 and
  MariaDB 10.5. No number was ever given twice.
- **Cause:** `CounterStore::assign` (`php/Scan/CounterStore.php:423`) and `CounterAssigner::settle` give the claim back on any
  error; nothing tries again.
- **Test:** `tests/rights_counter_db_php.php 10 12 first` on `ma1011`.
- **Fix:** send `assign` and `assignWithUnit` again, up to 3 times, when the error is 1213. The statement is fenced by the claim
  token, so a second try is safe.

### COUNTER-18 [Low] [PROVEN] Each counter reads the record from REDCap again, on every save

- **Who:** everybody who saves a form with several counters.
- **Expected:** one read of the record for each save, as the audit does.
- **Actual:** a save of a record that already has its numbers sends 2 `REDCap::getData` calls and 4 statements with 1 counter, 6
  and 12 with 5, and 26 and 52 with 25. With `scope` `dag` a save that gives numbers reads twice per counter: 12 calls with 5
  counters, 52 with 25. Nothing grows with the size of the project.
- **Cause:** `counterInputs` (`UniversalValidator.php:6076`) calls `readValues` for each field, and `settleCounter` keeps the
  record's group only for one counter.
- **Test:** `evidence/query_counts.txt`.
- **Fix:** read the fields of all counters of the save in one call and keep the group for the request.

### COUNTER-19 [Low] [SUSPECTED] `scope` `user` counts two spellings of one username apart

- **Who:** P20.
- **Actual:** `jdoe` and `JDoe` each start at 1 (section 1l). REDCap treats them as one person. Not proven that REDCap 17
  ever hands the module two spellings of one login.
- **Cause:** `currentUsername` (`UniversalValidator.php:9742`) is used as it is in `counterInputs`. **Fix:** lower-case it
  there.
