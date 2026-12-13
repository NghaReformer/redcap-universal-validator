# @UVUNIQUE: findings on 2.6.2 (commit a3209a7)

Line numbers are those of commit a3209a7. "Docs" is `docs/action_tag_validation_examples.md`. The tests
are in the worktree `test-tag-unique-3de7c1`: `tests/rights_unique_db.php <case>` (a real MySQL or MariaDB
database behind a stand-in for REDCap) and `tests/rights_unique_js.cjs` (the page). Each finding was seen
twice, the second time on another database engine in an empty schema.

## Status on branch `fix/unique-findings` (2026-12-13)

Every finding has a fix. Each fix has a check that fails without it; the server ones were run on the
code of c51abdb, where they fail, and on the branch, where they pass.

| Finding | Fixed by | Held by |
|---|---|---|
| UNIQUE-1 | `fix/validate-findings` (c6194d1): a message line does not move the page while a button is down | `lookup_answer_dom_js.cjs`, the part that runs once that commit is in |
| UNIQUE-2 (EXISTS-1, COUNTER-2) | the note after a save asks for the rights on the field and all fields compared | `unique_scope_php.php` |
| UNIQUE-3 (EXISTS-3) | an answer of 30 seconds or more is asked again behind the old line | `lookup_answer_dom_js.cjs` |
| UNIQUE-4 | the entries of a participant are one holder (user's decision of 2026-12-13) | `unique_scope_php.php`, `mysql/cases/uniqueness.php` |
| UNIQUE-5, UNIQUE-17 | `fix/choices-findings` (merged as c51abdb) | `rights_choices_findings_php.php`, `rights_unique_shared_php.php` |
| UNIQUE-6 | one value may be up to 65,535 bytes | `unique_scope_php.php`, `lookup_edge_php.php` |
| UNIQUE-7 | CR LF and CR count as LF; no new key version, old entries answer by both keys | `unique_scope_php.php`, `lookup_js.cjs`, `mysql/cases/lookup_index.php` |
| UNIQUE-8 | combined key for every rule with `with`, `dag` or `event`; holders read in pages and told apart before they are built | `unique_scope_php.php`, `unique_max_php.php` |
| UNIQUE-9 | a page drawn as new sends no record | `unique_scope_php.php` |
| UNIQUE-10 | the holder in the person's own group is named | `unique_scope_php.php` |
| UNIQUE-11 | "No other record holds this value.", "combination", the event or the group named | `lookup_answer_dom_js.cjs`, `unique_dom_js.cjs` |
| UNIQUE-12 | a configuration error, for the tag and for a settings row | `unique_scope_php.php`, `unique_max_php.php` |
| UNIQUE-13 | the record's own saved values are not counted | `unique_scope_php.php` |
| UNIQUE-14 | `overflow-wrap:anywhere` on the line | `lookup_answer_dom_js.cjs` |
| UNIQUE-15 | the cron compares the index with the data once a day | `mysql/cases/lookup_index.php` |
| UNIQUE-16 | the reason says the field holds too many values | `unique_scope_php.php` |

What follows is the report on 2.6.2 as it was written, before the fixes.

### UNIQUE-1 [High] [PROVEN live] The click after a typed value is lost: the next answer is not picked, Save does nothing

- Who: everybody, P1 to P16, with a mouse. People who leave the field with Tab are not affected. A touch screen was not tried.
- Steps: type a value in the tagged field. Without leaving it, click a radio button in the next question, or click Save.
- Expected: the answer is picked; the save runs, after a wait of at most 1.5 seconds (Docs 1600-1605).
- Actual: nothing happens and nothing is said. Pressing the mouse button ends the edit, the field shows "checking whether this value is already recorded" at once, and everything below it moves down by 34 px. The button comes up over another element, so the browser makes no click. Events seen: `mousedown:rad1`, `mouseup:uvalidate-msg-f1-q`, `click:b`; and for Save `mousedown:submit-btn-saverecord`, `mouseup:TD`, `click:form`, no call of `dataEntrySubmit`. The person may believe the answer was picked.
- Why this tag: the line appears at the moment the field is left, which is the moment of the next press. Tags that judge while the person types have moved the page before. `@UVEXISTS` asks the same way.
- Cause: `js/engine.js:10794-10797` shows the "checking" line inside the `change` handler.
- Live on pid 166 (REDCap 17.0.6), with real key presses and mouse clicks: a click on "Female" right after a typed value moved the row by 40 px, gave `mousedown:opt-rad_1`, `mouseup:uvalidate-msg-uq-q`, and left the question empty, while REDCap coloured its row as if it had been answered. "Save & Exit Form" did nothing; the second click saved. On a survey a respondent who changed "Blood" to "Urine" this way kept "Blood" and is told nothing. Sent like that, the survey holds a wrong answer (the test did not send it).
- Test: `form.html?n=3&t=1&radio=1` (kept as `tests/rights_unique_form.html`), type, then click with a real mouse press.
- Fix: do not change the layout while a mouse button is down: show the line on the next `pointerup`, or after about 300 ms. Most answers are there by then, so the blue line would seldom be seen at all.

### UNIQUE-2 [High] [PROVEN] After a save, the next page gives a barred person the answer the live check refused

- Who: every signed-in person with no access to a form the rule reads: P11, and P4, P6, P8, P12, P20 with such rights. Both generations of form levels.
- Steps, part one: a clerk may edit the form with `@UVUNIQUE={"also":["alt"]}` and has no access to the form that holds `[alt]`. They type a number: "Could not check ... (you do not have access to every form this lookup reads)". They save. They try the next number and save again.
- Expected: "Staff get an answer only when they may open the forms that hold the `also` fields" (Docs 1542).
- Actual: the next page says "this value is already recorded in another record" for a number somebody holds, and nothing for a number nobody holds. One save a question. The same for `with`.
- Steps, part two: a clerk may edit the form with `[site]` and has no access to the form with the tagged field `@UVUNIQUE={"with":["site"]}`. They change the site and save. The next page says "Record 1, tokw (tokw): this value is already recorded in another record", so it names a field of a form they may not open and says what its value is like.
- Cause: `UniversalValidator.php:908` keeps the notice for every finding; `noteAfterSave()` (232) does not ask what the person may read. This is the same call as EXISTS-1.
- Failing tests: `notice` (2 checks), `persons` (12 checks, P11b, surface `page`).
- Fix: before `noteAfterSave()`, ask `firstUnreadableField()` for the tagged field, the `with` and the `also` fields, and keep no notice when one is barred. The log entry stays. Tried on a copy: `notice` passes.

### UNIQUE-3 [Medium] [PROVEN, also live] An answer is never asked again, also when the value is typed again

- Who: everybody.
- Steps: type `A1`. The page says "already recorded (record 7)" and the rule holds the save. A colleague corrects record 7. Type another value, then `A1` again. Or empty the field and type `A1` again.
- Expected: "To ask again about a value, change it or reload the form" (Docs 1605-1606).
- Actual: the page shows the first answer and asks nothing. With `"blockSave":"hard"` the form cannot be saved with the right value. The only way out is to load the page again and lose what was typed. The other way round: a value that was free is shown as "Not used before" when it is typed again 30 minutes later, though another record took it. The save audit finds that one.
- Cause: `js/engine.js:10772-10779`. The answers of a page (the last 16, line 10674) have no age.
- Live: record 1 was corrected from X1 to another value in a second tab. X1 typed again in record 2 still said "already recorded (record 1)", no request went out, and the hard block held the save.
- Failing test: `rights_unique_js.cjs`, 5 checks of part 3.
- Fix: let an answer grow old (30 seconds) when a change or leaving the field asks, never at Save. One change for both tags (EXISTS-3). Tried on a copy: the 5 checks pass, and so do `unique_dom_js`, `lookup_save_hold_dom_js` and `lookup_batch_dom_js`.

### UNIQUE-4 [Medium] [PROVEN on the stand-in, not run live] Double data entry: the second entry of every participant is a duplicate of the first

- Who: P18. REDCap saves the two entries of participant 100 as records `100--1` and `100--2`, and the merged one as `100`.
- Steps: person 1 enters participant 100 with ID `P-100`. Person 2 enters the same participant with the same ID.
- Expected: the two entries of one participant are not duplicates. The docs and the README do not speak of double data entry under this tag.
- Actual: the live check says "already recorded (record 100--1)", which also tells person 2 what person 1 entered. The audit logs `duplicate-value` for the second entry and for the merged record. With `"blockSave":"hard"` person 2 can save no participant with the right ID.
- Cause: `UniversalValidator.php:15485` (`findCollision`) and the scan leave out only the record with exactly the same name. Nothing in the module knows the `--1` and `--2` endings.
- Failing test: `dde`, 3 checks.
- Decided by the user on 2026-12-13: the two entries and the merged record count as one record.
- Fix: in a project with double data entry, treat `X`, `X--1` and `X--2` as one record in `collisionIn()`, `countHolders()` and the scan. Until then, say in the docs that the tag does not suit such a project, or refuse it there with a message.

### UNIQUE-5 [Medium] [PROVEN] The other form is not checked again when two fields carry the same tag

- Who: everybody; the audit is silently short.
- Steps: `[alt]` on form enrol and `[tokw]` on form result both carry `@UVUNIQUE={"with":["site"]}`. `[site]` is on enrol. Records 1 and 3 hold the same `[tokw]` at different sites. Change the site of record 1 on enrol to the site of record 3 and save.
- Expected: a `duplicate-value` entry for `[tokw]`. "Saving ... a @UVUNIQUE "with" field moves the lookup that reads it" (comment at `UniversalValidator.php:630`), and that is what happens when the two tags differ by one letter of a message.
- Actual: no entry and no notice. Only the Validation scan finds it.
- Cause: `UniversalValidator.php:627-629`. Equal tags become one rule, and the rule is passed over because one of its fields is on the saved form. Found first by the @UVWINDOW session.
- Failing test: `notice`, 1 check.
- Fix: pass over the fields on the saved form, not the whole rule. Tried on a copy by taking line 629 out: `notice` passes.

### UNIQUE-6 [Medium] [PROVEN, also live] A note longer than 1,024 bytes switches the live check off

- Who: everybody who fills such a note. Accented letters count twice.
- Steps: `@UVUNIQUE={"when":"[memo]<>''","blockSave":"hard"}`, where `[memo]` is a Notes field on the same form. Write half a page of notes (1,040 characters), then type a value another record holds.
- Expected: the value is checked. The docs name no limit of length.
- Actual: "Could not check whether this value is already recorded just now", with no reason, for as long as the note is that long. "hard" does not hold the save. The same when the note is a `with` field, or the tagged field itself. The audit finds the duplicate after the save.
- Cause: `php/LiveLookups.php:142` and `:659`. The whole request is refused when one text in it is longer than 1,024 bytes.
- Live: a note of 1,000 characters is checked, one of 1,040 says "Could not check".
- Failing tests: `long` (2 checks), `values` (1 check).
- Fix: for `when`, let the page send whether the conditions hold, or cut the limit per field and take a longer text as it is up to, say, 64 KB (REDCap's own limit of a value). Give the refusal a `why`.

### UNIQUE-7 [Medium] [PROVEN, also live] The Notes field: a text of two lines is never found by the live check

- Who: everybody, on Notes fields.
- Steps: save a note of two lines in record 2. Type the same two lines in record 1.
- Expected: "already recorded". "Sits on Text, Notes, ..." (Docs 1587).
- Actual: "Not used before". A browser sends line ends as CR LF and REDCap stores them so; the page's script reads them as LF. The two texts differ. After the save both are CR LF, so the audit logs the duplicate that the page called free. The same for a Notes field in `with`.
- Cause: `php/LiveLookups.php:143` takes the text as the page sends it. Nothing turns CR LF into LF in `Logic::lookupKey()`.
- Live: the same two lines in records 1 and 2 said "Not used before" before the save and again when the form was opened later. The notice after a save of record 1 named the field as a duplicate.
- Failing test: `values`, 3 checks.
- Fix: turn CR LF and CR into LF in `Logic::lookupTrim()` (page, live check, index, audit and scan all use it), and raise `LookupIndex::KEY_VERSION`. Tried on a copy: the 3 checks pass; the random trim test of `lookup_php` needs the same change.

### UNIQUE-8 [Medium] [PROVEN by counting] With "with", a check reads every record that shares the tagged value

- Who: everybody in a large project whose rule is "this number within that group", for example a bed number with a site and a date.
- Steps: `@UVUNIQUE={"with":["site","adm"]}` on a field where 1 record in 50 holds the same value. Type a combination nobody has.
- Expected: no growth with the size of the project. With `max` the same question reads about `max` records (Docs 1572).
- Actual, on MariaDB 10.11 with the index built: one live check reads 20, 200, 2,000 and 8,000 whole records from REDCap at 1,000, 10,000, 100,000 and 400,000 records (825, 2,952, 24,552 and 96,552 index and row reads). The same rule with `max` reads at most 57 records at every size. A save of that form reads as many again. The live answer took about 0.9 s and the save 1.5 s at 400,000 records, on a computer too busy for a valid timing. REDCap's own `getData` is slower than the stand-in used here.
- Cause: `UniversalValidator.php:16142` (`collisionCandidates`) asks the index for the tagged value only. The index keeps combined keys (`uv_lookup_def`), but only rules with `max` ask for one (`lookupIndexWants`, 16327).
- Evidence: `perf.csv`, `tests/rights_unique_perf.php`.
- Fix: define the combined key for every rule with `with`, `"scope":"event"` or `"scope":"dag"`, not only for those with `max`.

### UNIQUE-17 [Medium] [PROVEN] The page source tells a person the answer to a "when" on a form they may not open

- Who: P11c, a person with no access to the form that holds the field in `when`. It needs the page source (right click, View source), not a special tool.
- Steps: `@UVUNIQUE={"when":"[hiv]='1'"}` on form visit, `[hiv]` on form lab. A clerk may edit visit and has no access to lab. They open the form visit of a record.
- Expected: for a user without rights to the form the rule reads, the rule is deferred and nothing of the value reaches the page (README 765-767).
- Actual: the page source holds `"when":"[hiv]='1'","whenAst":["const",true]`, and `["const",false]` when `[hiv]` is something else. The value itself is not sent, but the condition's text and its answer stand next to each other.
- Cause: `UniversalValidator.php:9422` (and 9500 for two tags on one field) puts the settled answer next to the text. All tags with `when` share it: this is WINDOW-7, and one change mends both. A survey page is not affected, its text is replaced by `(condition)`.
- Failing test: `tests/rights_unique_shared_php.php`, 1 check. It needs no database.
- Fix: give a staff page the same placeholder as a survey page when the person is barred from a form the condition reads, or defer the rule as the README says.

### UNIQUE-9 [Low] [PROVEN] New record whose number a colleague took meanwhile: "with" is read from the colleague's record

- Who: people in no group and people in the colleague's group (P1, P3, P5, P7). For a person of another group the module already leaves the record out.
- Steps: two people press "Add new record" and both get number 7. The colleague saves first, at site B. The other form asks about `@UVUNIQUE={"with":["site"]}`, with `[site]` on another form.
- Expected: the new record has no site yet, so it is compared as blank.
- Actual: it is compared as site B. A duplicate among records with no site is called free, and a value held at site B is called a duplicate.
- Cause: `php/LiveLookups.php:684` drops the record only when the caller is barred from it; line 262 then reads the `with` values of record 7. The comment at 704-709 says a record saved under that number since is another person's.
- Failing test: `newrecord`, 4 checks.
- Fix: return no record whenever the page was drawn for a new one. Tried on a copy: `newrecord`, `groups` and `forged` give the wanted answers.

### UNIQUE-10 [Low] [PROVEN] A value held in the own group and in another: the own record is not named

- Who: P4, P6, P8, when REDCap hands them the records of every group.
- Steps: records 2 (South) and 3 (North) hold `BOTH`. A person in North types `BOTH` in record 1.
- Expected: "Staff see the colliding record id only when that record is inside their own DAG" (Docs 1590): record 3 is.
- Actual: "This value is already recorded." with no record, because record 2 comes first. The person cannot find the record they may correct. `@UVEXISTS` prefers the own group's record.
- Cause: `UniversalValidator.php:16603` (`collisionIn`) returns the first record in order.
- Failing test: `groups`, 2 checks.
- Fix: go on past a record of another group and prefer one of the caller's own.

### UNIQUE-11 [Low] [PROVEN] With "with", both lines speak of the value, not of the combination

- Who: everybody.
- Steps: `@UVUNIQUE={"with":["ward"]}` on a bed number. Bed 12 is in use in nine wards.
- Actual: in a tenth ward the green line says "Not used before.", which is not so. In a taken ward the red line says "This value is already recorded (record 7)." and does not say that another ward would do. With `max` the red line does say "combination" (`js/engine.js:10723`).
- The same words stand when another instance or another event of the same record holds the value (seen live). That is not compared by design (Docs 1438-1441), but "Not used before" is not true there.
- Failing test: `rights_unique_js.cjs`, 2 checks of part 7.
- Fix: "This combination is already recorded" and "This combination is not used yet".

### UNIQUE-12 [Low] [PROVEN] The tag on the record ID field is accepted and checks nothing

- Who: the designer (P3). No two records share an ID, so the rule can never find one. `with` naming the record ID field is refused for that reason (Docs 1466), the tag on the field itself is not, and the field shows a green "Not used before." for ever.
- Cause: `UniversalValidator.php:11286` (`annotateUniqueField`) does not ask for the record ID field.
- Failing test: `config`, 1 check.
- Fix: a configuration error, as for `with`.

### UNIQUE-13 [Low] [PROVEN] Five saved records opened within a minute use the limit up on a form with 30 unique fields

- Who: every signed-in person who looks through records. The form asks about each saved value as it opens.
- Actual: the first four forms ask 30 new questions each. On the fifth, all 30 fields say "Could not check whether this value is already recorded just now (too many checks in the last minute)", and "hard" holds nothing. This is the documented limit (Docs 1637), but nobody typed anything.
- Failing test: `manyfields`, 1 check.
- Fix: count a whole form's first questions about its own saved values once, or do not count them.

### UNIQUE-14 [Info] [PROVEN] A very long record name makes the page scroll sideways on a phone

- A record name of 91 characters without a space makes the message 796 px wide in a window of 375 px. `overflow-wrap:anywhere` on the message line would do. Ordinary names are fine.

### UNIQUE-15 [Info] [PROVEN] Index rows lost without a trace answer "free" until the weekly rebuild

- `DELETE FROM uv_lookup_key` for one field (a partial restore of a backup) leaves the field marked as ready, and each lookup answers "Not used before". The scan still finds duplicates. Failing test: `index`, 1 check. A count of the keys per field, compared once a day by the cron, would show it.

### UNIQUE-16 [Info] [PROVEN] With the index turned off, the page says the lookup "is still being prepared"

- With the system setting "turn OFF the value index" checked, a field of more than 50,000 values answers "Could not check ... (the lookup for this field is still being prepared)". Nothing is being prepared, so the person waits for something that never comes. The text should say that the field is checked after the save and by the Validation scan.

## Looked at and no defect

- A record opened under other letters (`ab1` as `AB1`): the local test of the module alone calls its own value a duplicate, but REDCap sends the address to `ab1` first, so nobody meets it on a form. It stays a failing row in `matrix.csv` (case `recordnames`).
