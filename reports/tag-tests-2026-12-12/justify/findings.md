# @UVJUSTIFY: findings on v2.6.2 (a3209a7)

Each finding failed on two runs, the second from a clean start. Line numbers are those of a3209a7.
"PHP test" is `tests/rights_justify_php.php`, "page test" is `browser/rights_justify_browser.cjs` in this folder (real Chrome,
headless) and "database test" is `tests/rights_justify_mysql.php`, all three in the worktree
`test-tag-justify-c0b1c2`. "Examples" is `docs/action_tag_validation_examples.md`.

Rights do not change what this tag does. The 10 failures of the PHP test are the same for every person,
so "who" names the paths where the fault shows.

## State on 2026-12-23, branch `fix/justify-findings`

The findings below are as they were on v2.6.2. All ten still failed on v2.14.0 (b4aa77b). "PHP" is
`tests/rights_justify_php.php`, "DOM" is `tests/justify_dom_js.cjs`.

| Finding | State | Proof |
|---|---|---|
| JUSTIFY-1 | Fixed | PHP: "10,000 other saves of the record ..." and the checks beside it |
| JUSTIFY-2 | Fixed, log row seen live | PHP: "a calculated field ..." (four checks) |
| JUSTIFY-3 | Fixed | PHP: "one value stale twice ..." |
| JUSTIFY-4 | Fixed | PHP: "value saved alone in the same second ...", "clocks set back ...", log ids 9/10 and 99/100 |
| JUSTIFY-5 | Fixed | PHP: "a comment typed as ..." (two checks) |
| JUSTIFY-6 | Open, for the user | needs a new key or the translation of the built-in sentences |
| JUSTIFY-7 | Fixed | DOM: the checks of a reason field shared by two values |
| JUSTIFY-8 | Open, for the user | needs a stored column or index; PHP counts it as a known defect |
| JUSTIFY-9 | Fixed | PHP: "two saves in one request ..." |
| JUSTIFY-10 | Fixed | PHP: `"message":5` and `"message":null`; docs/INSTALL.md |

JUSTIFY-1 is fixed by judging the rows already read, not by stopping earlier, so the cost in `report.md`
is unchanged.

### JUSTIFY-1 [Medium] [PROVEN] After 5,000 saves of one record, an old reason excuses any new value, without a word

- Who: everybody (P1 to P20), on the page, in the audit and in the scan.
- Steps: a record whose log holds more than 5,000 rows for one event. Weight 30 is saved with the reason
  "child, not adult". Later the weight alone becomes 20.
- Expected: the old reason releases nothing. README.md:2145: "A reason stands for the value it was saved
  with". The README names the cases where the log cannot say (not read, renamed or copied record,
  checkbox). A long log is not one of them.
- Actual: page, audit and scan all take the old reason. Nothing tells the designer or the reviewer.
  With 4,900 rows the answer is right, with 10,000 it is wrong, on MySQL 5.7, MySQL 8.0, MariaDB 10.5 and
  MariaDB 10.11.
- When it happens: all instances of all forms of an event count together. A record used as a site log or
  a stock list, with thousands of repeat instances, gets there. A normal participant does not.
- Cause: `php/ValueHistory.php:125` (`MAX_ROWS_PER_RECORD`) and `:718-726` give "capped".
  `reasonOlderThanValue` (`UniversalValidator.php:1250-1273`) then answers "not older".
- Failing tests: PHP test "10,000 other saves of the record before the value was changed"; database test
  "the reason of N10000 was given for an earlier value".
- Fix: this tag needs only the newest save of two fields, not the whole history. Read the log newest first
  and stop when both fields were seen. Rows are already read newest first in pages of 500, so most records
  need one page. `@UVWRITEONCE` needs the first save and keeps the cap.

### JUSTIFY-2 [Medium] [SUSPECTED] A reason imported together with the numbers of a calculated field is called old

- Who: P17 (Data Import Tool, API) and everybody who opens the form after it.
- Steps: the tag is on a calculated field (allowed, and the module accepts it). One import holds the
  inputs and the reason. REDCap writes the calculated value in a log row of its own, some seconds later.
- Expected: "A value and a reason saved together, or a reason saved later, stand" (README.md:2151).
- Actual: the calculated value has the later time, so the reason is "given for an earlier value". The next
  person who opens the form cannot save until the reason is typed again. The scan counts an open finding.
- Cause: `UniversalValidator.php:1250-1273` compares the last save of the calculated field with the last
  save of the reason. Nothing looks at the fields the calculation reads.
- Failing test: PHP test "a calculated field imported with its reason, calculated 3 seconds later".
- Fix: for a calculated field, take the time of the last save of its input fields, or ignore rows with the
  description "Auto calculation" when no input changed after the reason.

### JUSTIFY-3 [Low] [PROVEN] When one value loses its reason a second time, the log still ends with "justified"

- Who: the person who reads the module log (P1, P3, P4).
- Steps: 1) weight 20 is saved under an old reason R1: the log says open, `reason_stale`. 2) a new reason
  R2: the log says `uvalidate-justified`. 3) weight 25: open, `reason_stale`. 4) weight back to 20, still
  R2: no entry.
- Expected: an entry for step 4. A finding that loses its reason is logged again; the comment at
  `UniversalValidator.php:8085` describes one key for both kinds of entry.
- Actual: the last entry for weight 20 is "justified", although the value is open now.
- Cause: `UniversalValidator.php:8090` leaves `justified_by` out of the finding key, but not `reason_stale`.
  The open entry and the justified entry of one value therefore have different keys.
- Failing test: PHP test "one value stale twice: after the reason was given, then out of date again, the
  loss is logged again".
- Fix: leave `reason_stale` out of the key too.

### JUSTIFY-4 [Low] [PROVEN] Old and new are decided by the clock second, not by the order of the log

- Who: P17 (API scripts that send two requests in one second); everybody during the hour when clocks go
  back, on a server whose clock follows daylight saving time.
- Steps and results:
  1. Value and reason are saved. In the same second a second request saves another value alone. The old
     reason stands.
  2. Clocks go back at 02:00. The reason is saved at 01:50, the value changes 20 minutes later at 01:10.
     The old reason stands.
  3. The value changes at 01:50, the new reason is saved 20 minutes later at 01:10. The new reason is
     refused, and the person is asked for a reason they have just given, until 02:00.
- Expected: README.md:2150, "a reason last saved before the field's value was last saved is no reason".
- Cause: `UniversalValidator.php:1259` and `:1264` compare the 14 digits of `ts`. `ValueHistory::saves()`
  does not hand out the log id (`php/ValueHistory.php:247-250`), which always grows.
- Failing tests: PHP test "value saved alone in the same second ...", "clocks set back ..." (two checks).
- Fix: hand out `log_event_id` and compare that. Value and reason saved together share one id.

### JUSTIFY-5 [Low] [PROVEN] Text typed into a comment field can renew an old reason, or void a good one

- Who: everybody who may type into a Notes or Text field of the record. No special rights are needed.
- Steps: the reason is old. Type this comment and save it, with the line break:
  `x',` and on the next line `weight_reason = 'anything`.
- Expected: only a save of the reason field renews the reason.
- Actual: the log row now holds a line that looks like a save of `weight_reason`. The old reason stands
  again. With `weight = '...` the same trick voids a good reason.
- Why only Low: the person could type a new reason just as well. The gain is that the old text stays.
- Cause: `ValueHistory` sees that the line is doubtful and hands the save out with `value` null.
  `reasonOlderThanValue` (`UniversalValidator.php:1256-1262`) takes the time of that row anyway.
- Failing tests: PHP test, the two checks "a comment typed as ...".
- Fix: skip saves whose `value` is null when an older plain save exists, or answer "cannot tell".

### JUSTIFY-6 [Low] [PROVEN] The note for an old reason is always English, also when `message` has a French text

- Who: data clerks and survey respondents (P5 to P8, P16) of a project in another language.
- Steps: `@UVJUSTIFY={"reason":"[why]","message":{"en":"...","fr":"..."}}`. Open a record in French whose
  reason was given for an earlier value.
- Expected: a text the designer can translate. Examples, line 5507, says that an old reason "gets its own
  note instead", so the swap itself is documented. That it cannot be translated is not.
- Actual: "The reason in “…” was given for an earlier value. Fix this value, or change the reason to say why
  this value is right." In every language.
- Cause: `js/engine.js:8960` (`NOTE_STALE`) and `:9017`.
- Failing test: page test "a message set in the project's language also stands for an old reason".
- Fix: a second key, for example `"messageStale"`, or show the designer's message after the fixed sentence.

### JUSTIFY-7 [Low] [PROVEN] Two values that share one reason field: the note speaks of an earlier value that never was

- Who: data clerks and respondents.
- Steps: systolic and diastolic name the same reason field. Save systolic 300 with a reason. Later type
  diastolic 20 for the first time.
- Expected: "Fix this value, or say why it is right in “Why this pressure”."
- Actual: "The reason in “Why this pressure” was given for an earlier value." Diastolic had no earlier
  value. The person must also change the reason of the systolic value, and the saved reason then stands for
  both.
- Cause: `js/engine.js:9017` has one text for "the value changed" and "the field was empty before".
- Failing test: page test "shared reason: a first value in another field is not called a change ...".
- Fix: where the saved value was empty, say: "The reason in “…” was given before this value. Change it so
  that it covers this value too." Advise one reason field per value in the examples.

### JUSTIFY-8 [Low] [PROVEN] The scan report does not say that a reason is old, and cannot list the justified values

- Who: the reviewer who works with the Validation scan (P1, P3, P4).
- Steps: scan a record whose reason is old. Open the findings table. Open the record.
- Expected: the finding says why a filled reason field did not count. The module log does say so
  (`reason_stale`).
- Actual: the row looks like a value with no reason at all. On the form the reviewer sees a filled reason.
  The table also has no filter for "Saved with a reason" (`js/scan.js:997` lists form, reason, type and
  group), so a reviewer of a project with many findings must page through all of them or export the CSV.
- Cause: `php/ScanRuns.php:1850-1853` hands on `justified` and `justifiedBy`, not `reasonStale`.
- Failing test: PHP test "scan report: an open finding whose reason field holds an old reason says so".
- Fix: store `reasonStale` with the finding and show "reason given for an earlier value" in the column.
  Add the column as a filter.

### JUSTIFY-9 [Info] [PROVEN] Two saves of one record in one request: the second is judged with the first one's log

- Who: code that saves twice in one request (another module). No such path was found in REDCap itself.
- Actual: the second save's changed value is logged as justified by the old reason. The scan is right.
- Cause: `valueHistoryMemo` (`UniversalValidator.php:7138`) is kept through the request and not cleared at
  the start of `auditSaveBody` (`:448`).
- Failing test: PHP test "two saves in one request ...".
- Fix: clear the memo at the start of the audit.

### JUSTIFY-10 [Info] [PROVEN] Two small gaps in the texts

- `docs/INSTALL.md:271` lists who reads REDCap's log table: the scan, `@UVWRITEONCE`, `@UVWINDOW`.
  `@UVJUSTIFY` reads it too, on each page load with a filled reason, in the audit and in the scan.
- `"message":5` is answered with "must be a string". A map of languages is also allowed. Say "a text or a
  map of language ids to texts".
