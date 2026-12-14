# @UVEXISTS: findings on 2.6.2 (commit a3209a7)

The fixes are on the branch `fix/exists-findings`, which holds `integrate/2.8.0` (dabf92e) and so the fixes of every tag tested before. What each finding says below was true of 2.6.2. None of the fixes is on the live server yet.

Every finding marked PROVEN was repeated in a fresh process with a fresh world. Run one part with
`php tests/rights_exists_php.php "<part>"` in the worktree `test-tag-exists-8ce404`.

### EXISTS-1 [High] [PROVEN] After a save, the next page tells a barred person the lookup's answer

- **State 2026-12-14:** fixed on `fix/unique-findings` (5537d8c), merged here. The cases of this suite pass.
- Who: every signed-in person who may edit the form with the tag but may not open a form the lookup reads: P4, P6, P8, P11, P12, P20. Seen with both kinds of form levels (0 and 128).
- Steps: give a clerk View and Edit on the form with `@UVEXISTS={"in":"[spec]","where":"[hiv] = '1'"}` and No Access on the form that holds `[hiv]`. Open a record, type a specimen number, leave the field: "Could not check this value just now (you do not have access to every form this lookup reads)". Save. Read the yellow box on the next page. Change the number and save again.
- Expected: no answer, on any page. "A signed-in user is answered only when they may open the forms that hold this field, the searched field, the `match` fields and the `where` fields" (docs/action_tag_validation_examples.md 2800).
- Actual: the box says "this value was found, but not in an entry this field accepts." for a person who fails `where`, "this value was not found where this field looks it up." for a number nobody has, and nothing for a person who passes. One save a question, so the clerk learns the hidden status of anybody whose number they know. The same happens for `match`, and for a plain lookup in a form they may not open.
- Cause: `UniversalValidator.php:908` calls `noteAfterSave()` for every finding. Neither it (232) nor `findingsExists()` (1352) asks what the person may read. `returnsExists()` (1416) does ask, with `firstUnreadableField()`.
- Failing tests: part "the notice after a save" (6 cases), part "every person, every rule, every surface" (27 cases on the surface `page`), and `tests/rights_exists_browser.py people` (the box in a real browser).
- Fix: before `noteAfterSave()`, ask `firstUnreadableField($pid, $user, existsReadFields($rule, $field))` for the rule (each branch of it) and keep no note when a form is barred. The log entry stays. Tried on a copy of the module: all cases pass.
- The same call serves `@UVUNIQUE` ("this value is already recorded in another record"), so its owner should check fields read by `with` and `also`.

### EXISTS-2 [High] [PROVEN, also live] The save judges as the record's group, not the person's

- **State 2026-12-14:** fixed, 5bda054. New `saverGroup()` in `php/LiveLookups.php`. The session "Uniqueness check warnings in fields" confirmed that its live rights test did not cover this: in each of its saves the person's group and the record's group were the same.
- Who: every person in no group who saves a record that is in a Data Access Group: P1, P3, P5, P7, P9 (switched to no group), P11, P12, P13, P14. People in a group are not affected, because REDCap shows them only records of their own group.
- Steps: record 1 is in North, record 2 in South. A coordinator in no group sets the `match` field of record 1, on another form, so that the specimen number of record 1 matches record 2. Or they save record 1 with a number that is saved in South in an entry that fails `where`.
- Expected: "the post-save audit asks again as the person who saved and writes the values that differ" (docs 2486), and a violation is logged with reason `not-found` or `filtered` (docs 2855).
- Actual: the copied fields keep the old values, so the record holds one specimen's number beside another specimen's date. The log gets a rule problem, "a value saved in another Data Access Group may not be visible from yours", for a person who is in no group. A wrong value in another group is red on the page but is never logged as a violation.
- Cause: `auditPhase()` passes the hook's `$group_id` as `callerGroup` (`UniversalValidator.php:803` and `812`). REDCap documents that argument as the group the RECORD is assigned to. The comment at 1726 says it "is the group id of the user whose request this is". The live check was corrected for this in 2.6.2 (`php/LiveLookups.php:697`, `callerGroup()`); the save was not. The module's own suites miss it because their save hook is given the person's group.
- Failing tests: part "the group of the record is not the group of the person" (4 cases), part "every person" (surfaces `save`, `audit`, `page`). With `UV_HOOK_GROUP=person` they pass, which shows the cause.
- Live (pid 167, administrator in no group): records 10 and 17 are in North. After a change of the sex on form `lab` their copied dates stayed those of the male person. Records 11 and 18 hold the same data in no group, and their dates changed. A clinic that fails `where` in South was red on the page of record 10, and the log got `uvalidate-unconfigurable` in place of a violation.
- Fix: in `auditPhase()`, for a save by a signed-in person that is no survey save, pass `callerGroup($pid, $this->currentUsername(), $group_id)`, and `$group_id` when that cannot be read. Tried on a copy of the module: all 645 cases then pass.

### EXISTS-10 [High] [PROVEN, also live] The click on Save right after typing does nothing

- **State 2026-12-14:** fixed for every tag by the @UVALIDATE session (VALIDATE-4), merged here. The cases of this finding pass in Chromium. With no answer, an error 500, a page of HTML or a cut connection, one click saves the form.
- Who: everybody who works with a mouse (P1 to P14). Enter and Tab are not affected.
- Steps: type a value in the tagged field and, without leaving it, click "Save & Exit Form".
- Expected: the save waits for the answer, at most 1.5 seconds, and goes on by itself (docs 2776-2781).
- Actual: the form is not saved and nothing is said. This also happens with a correct value and an answer that lands at once: the field turns green, "Found (record 3).", and the person can take that for a saved form. Events in the built-in browser: `mousedown:submit-btn-saverecord`, `mouseup:label-other`, `click:form`. The button had moved down by 40 pixels. A second click saves.
- Cause: pressing the mouse button ends the edit, `js/engine.js:11282` shows "checking..." at once, and everything below moves down. The button comes up over another element, so the browser makes no click. The same defect as UNIQUE-1. The click on an answer of the next question is lost in the same way.
- Live (pid 167): a clinic typed in the last field of the form, then a click on "Save & Exit Form" below it: `mousedown` on the button, `mouseup` and `click` on a table cell. The record was not saved. The buttons at the top right do not move and were not tried.
- Failing test: `tests/rights_exists_browser.py slow_network`, its first 4 cases (Chromium, 2026-12-12), and by hand in the built-in browser with no answer and with an instant answer (2026-12-13).
- Fix: as in UNIQUE-1. Show the line on the next `pointerup` or after 300 ms, or keep its height free.

### EXISTS-3 [Medium] [PROVEN, also live] "Not found" stays on the page: "record it there first" cannot be followed

- **State 2026-12-14:** fixed on `fix/unique-findings` (UNIQUE-3), merged here. `node tests/rights_exists_js.cjs`: 11 of 11.
- Who: everybody (P1 to P9, and survey respondents, where the message asks to check the value).
- Steps: type a number that is not registered yet. The message says "This value is not saved where it should be. Check it, or record it there first." Register it in another tab. Come back, leave the field again, or delete the number and type it again.
- Expected: the field asks again and turns green. The message asks for exactly this. A *found* answer is asked again after 30 seconds (docs 2483).
- Actual: the red message stays, however long the person waits and however often they type the number. With `"blockSave":"hard"` the form cannot be saved at all. The only way out is to reload the page and lose what was typed. No text says so.
- Cause: `js/engine.js:11259` lets only a *found* answer of a rule with `return` grow old. Every other answer is taken from the cache (11263). Until 2.4.0 a "not found" older than 30 seconds was asked again at Save (CHANGELOG 931); when Save stopped asking the server, nothing took its place.
- `tests/exists_dom_js.cjs:321-323` holds the present behaviour on leaving the field.
- Live (pid 167): `ZZ-1` was registered by import while the form was open. 42 seconds later the field was left again, emptied and typed again: still red. After a reload: "Found (record 15)."
- Failing tests: `node tests/rights_exists_js.cjs` (4 cases) and `tests/rights_exists_browser.py not_found`.
- Fix: let a *not found* answer grow old too when the field is judged by a change or on leaving it (not at Save): drop the condition `cached.state === "found"` and `returnsOf(V).length` for `not-found`, perhaps with a shorter age. One change serves UNIQUE-3 as well.

### EXISTS-4 [Medium] [PROVEN] A field on another form is not checked again when its tag is the same text as a tag on the saved form

- **State 2026-12-14:** fixed on `fix/choices-findings`, merged here. The cases of this suite pass.
- Who: everybody whose save changes a `match` field or a field named in `when` (P1 to P14).
- Steps: put the same tag, `@UVEXISTS={"in":"[spec]","match":{"sex":"[r_sex]"}}`, on `lab_spec` (form Lab) and on `res_spec` (form Result). `[r_sex]` is on Lab. Save a record in which `res_spec` matches. Open Lab, change `r_sex`, save.
- Expected: the save checks every lookup that reads a saved field and logs a violation as `type: exists` with reason `not-found` (docs 2855). With any difference between the two tags, such as another `message`, it does.
- Actual: nothing is logged for `res_spec`. The same happens when the save turns a shared `when` on. The validation scan still finds the value.
- Cause: two tags with one text become one rule with two fields. `UniversalValidator.php:627-629` skips the whole rule as "already audited by the normal scope" because one of its fields is on the saved form. The field on the other form is never added.
- Failing test: part "the same tag on two forms" (2 cases fail, the control with another `message` passes).
- Fix: in that loop, do not skip the rule; add those of its fields that are not on the saved form when the rule reads a field of the form. The same defect as ASSERT-4, WINDOW-1, DELTA-2, UNIQUE-5 and COUNTER-15.

### EXISTS-5 [Medium] [PROVEN, also live] One locked form stops the copied values of every other form

- **State 2026-12-14:** fixed, 5bda054. `saveOwnValues()` in `php/ReturnedValues.php` leaves locked forms out and returns what was not written, so that `flushCounterWrites()` can use it (COUNTER-1): call it with `'normal'` as last argument and keep the note of a part that is returned.
- Who: P14 (a record with one locked form), any person.
- Steps: two forms each hold an `@UVEXISTS` with `match` on `[r_sex]` and a `return`. Lock the first form. Save the form that holds `r_sex`, so both lookups find another entry.
- Expected: the locked form stays as it is and the other form gets its new values. "The post-save audit writes only into a form the person who saved may change" (docs 2419).
- Actual: neither form is written. The module log gets `uvalidate-audit-error`; only with debug logging on does it say that the form is locked.
- Cause: `php/ReturnedValues.php:393` sends the values of all forms of one event in one `REDCap::saveData` call, and REDCap refuses the whole call when one field is on a locked form. `applyReturns()` asks for the person's rights and not for the lock.
- Failing test: part "locks", case "one form locked". The stand-in for `saveData` refuses a whole call, as REDCap does.
- Live (pid 167, record 12): form `result` locked, the sex on form `lab` changed. The copied date on the open form `second` stayed the old one. Log: `uvalidate-audit-error`, stage `return values`, `ReturnedValues.php:412`. The control, record 11 without a lock, got both new dates.
- Fix: leave out the fields of a locked form before the call and note them as a rule problem, or save form by form.

### EXISTS-8 [Medium] [PROVEN, also live] After an import a copied value can be wrong and nothing says so

- **State 2026-12-14:** fixed, 214575e and 1acacad. The scan compares the copied fields, and the guide, the README and the user guide say what an import does.
- Who: P17 (Data Import Tool, and every write that runs no save hook).
- Steps: import a row that sets a field with `@UVEXISTS={"in":"[spec]","return":{"dob":"[got_dob]"}}` to another specimen. Open the validation scan.
- Expected: the guide says "An import or API write has no page: there the save empties them for disagreeing entries, and leaves them, with a rule problem in the module log, when the lookup could not be made" (docs 2410-2412), and counts the reads of "an import of many records by one user" (docs 2501). For `@UVRANGE` it says that an import leaves the fields as they were and that the scan reports them as "Returned value out of date" (docs 3908-3911).
- Actual: the Data Import Tool runs no save hook on REDCap 17.0.6 (README 2311, 2486), so the copied date stays that of the earlier specimen. The scan of such a record is clean. The record holds one specimen's number and another one's date until somebody saves its form.
- Cause: the sentences in the guide describe a hook that does not run, and the scan of an `exists` rule never compares the copied fields (`UniversalValidator::scanProject` reports only `not-found` and `filtered`).
- Live (pid 167, record 13): after an import of `L-3` over `L-4` the record held `L-3`, a female person, with the date and the sex of `L-4`, a male person. The module log had no entry. Opening the form shows the right values, and only a save stores them.
- Failing test: part "an import brings a value and no copied values".
- Fix: correct the guide, and let the scan report a copied field that differs from what the save would write, with the wording `@UVRANGE` has.

### EXISTS-9 [Medium] [PROVEN, documented] The page source tells a barred person the answer of a `when` over a form they may not open

- **State 2026-12-14:** fixed for all tags, merged here. First the text of the condition went (CHOICES-3), then the answer too: the user decided on 2026-12-14 (ASSERT-2) that a person who may not open the form of `[hiv]` is not told whether the condition holds. The page, the live check and the notice after the save are now the same whether it holds or not, with one rule on the field and with two branches. The log entry for the study team stays. Part "the answer of "when" on a form the person may not open" (22 cases).
- Who: P4, P6, P8, P11, P12 without rights to the form named in `when`.
- Steps: `@UVEXISTS={"in":"[spec]","when":"[hiv] = '1'"}`, a clerk with No Access to the form of `[hiv]`, open the record and view the page source.
- Actual: `"when":"[hiv] = '1'","whenAst":["const",true]` for a positive person and `["const",false]` for a negative one. The clerk reads the status of the record.
- Documented: README 399-401 says such a comparison is settled and sent as true or false. A survey page has had the text taken out since 2.3.0 for this very reason (README 775-782). README 766 says that for a user without rights "the value is never sent to the page"; for a field with few codes the two sentences do not agree. The same as ASSERT-2 and UNIQUE-17.
- Decision for the user: send staff without rights the survey's form of the rule, or keep it and say so in the rights section of the guide.

### EXISTS-11 [Medium] [PROVEN] A value many records hold is read record by record, on each question and on each save

- **State 2026-12-14:** fixed, 35f45a8. A lookup reads at most 2,000 records for one answer, then says *could not check*. The number is the constant `EXISTS_CANDIDATES_MAX`. The timing of 2026-12-14 showed that a part was left. All 40,000 records that hold a value were still confirmed against the data table first, 92 statements and 4 to 5 seconds. Since 497045a the confirmation stops too.
- Who: everybody, in a project where `in` names a field with few different values (a site, a clinic, a household) and the rule has `match` or `where`.
- Steps: `@UVEXISTS={"in":"[clinic]","where":"..."}` with ten clinics. Type a clinic none of whose records passes `where`.
- Expected: 300 ms for an answer, and "No request reads without a bound" (README 2903).
- Actual: the module exports every record of the clinic through `REDCap::getData`, 200 at a time, for one question. 1,000 records: 1 export. 10,000: 5 exports, 0.1 seconds. 100,000: 50 exports, 0.6 to 1.7 seconds. 400,000: 200 exports, 3 to 30 seconds on the four engines (taken without the bench slot; the stand-in export costs less than REDCap's). There is no limit and no "could not check".
- The save asks the same again: 4,000 holders are 4,001 records read in the save hook. The page gives up after 1.5 seconds, but the person then waits for the save itself. A value that is found on an early record is quick; one that breaks the rule is always the slowest.
- Cause: `UniversalValidator.php:16210-16222`. Documented as the cost of `where` (docs 2718), without a number.
- Tests: part "a value many records hold" (2 cases fail), and `tests/rights_exists_scale.php`, rows "a value a tenth of the records hold".
- Fix: stop after a set number of candidates and answer *could not check*, as a field of more than 50,000 values does. Or tell the designer to put the field that tells records apart in `in`, and the site in `match`.

### EXISTS-6 [Low] [PROVEN locally] With double data entry, `@UVEXISTS=record` finds no record until its two entries are merged

- **State 2026-12-14:** documented, 35f45a8. The module is unchanged: the `--1` and `--2` names were never seen on a live Double Data Entry project, and a lookup that takes the endings off could name the other person's unmerged entry.
- Who: P18.
- Steps: in a project with Double Data Entry, person 1 and person 2 both enter record 5. REDCap keeps them as `5--1` and `5--2`. On another record either of them types `5` in a field with `@UVEXISTS=record`.
- Expected: found, or a sentence in the documents that the tag does not serve such projects. Both persons see the record as "5".
- Actual: "not saved where it should be" until a merge. With `"blockSave":"hard"` the form cannot be saved.
- Cause: the record ID is compared as REDCap stores it; nothing takes the `--1` and `--2` endings off (`php/LiveLookups.php`, `findExisting`).
- Failing test: part "double data entry" (2 cases).
- Fix: refuse `@UVEXISTS=record` in a project with Double Data Entry, with a message for the designer, or look for `<value>--1` and `<value>--2` as well and document it.

### EXISTS-7 [Low] [SUSPECTED] Rights that have expired still open the lookup in the project itself

- **State 2026-12-14:** fixed in 2.7.4 (11e4e58, session "Uniqueness check warnings in fields"), merged here. A person whose rights have ended reads "you do not have access to every form this lookup reads".
- Who: P15.
- Steps: set the person's expiration date to yesterday and call `exists-check` by hand.
- Expected: no answer. The rights in another project are refused once they have expired.
- Actual: the lookup answers as before.
- Cause: `userFormRights()` and `groupOfPerson()` read no expiration date; `userRightsIn()`, which serves lookups in another project, does.
- Failing test: part "project states and what cannot be read", case "expired". REDCap itself turns an expired person away before the module runs, so this matters only if an AJAX call gets past that. Not tried live: there is no test account.
- Fix: refuse in `userFormRights()` as `userRightsIn()` does.

### EXISTS-12 [Info] [PROVEN] Messages that leave the next step open

- **State 2026-12-14:** fixed, 35f45a8 (first and second point), 5bda054 (third), `fix/unique-findings` (fourth, UNIQUE-16).
- "Could not check this value just now (too many checks in the last minute)." does not say that the form can be saved, or that typing the value again in a minute asks again.
- "The value to copy into [got_dob] is not offered on this page, so the field is left empty." names the variable. A clerk sees labels, not variable names.
- "a value saved in another Data Access Group may not be visible from yours" is true for a person in a group and wrong for one in no group (EXISTS-2 writes it to the log for them).
- With the system setting "turn OFF the value index", a field of more than 50,000 values answers "the lookup for this field is still being prepared". Nothing is being prepared (the same as UNIQUE-16).

## Already known, seen again here (no number of this tag)

- [High] A lookup in another project refuses every person who is not an administrator with "you do not have rights in the project this lookup searches", and copies nothing. `UniversalValidator.php:3444-3446` reads `forms` from `User::getRights()`, and REDCap gives the levels there as text. 23 cases fail in the parts on other projects (P5, P6, P11, P12). 2.7.4 fixes it, and the 23 cases pass since the merge. This was defect 3 in `LIVE_HOWTO.md`. No person gets an answer they should not get.
- The index holds no row for a value after somebody deletes rows from its tables by hand: UNIQUE-15.
