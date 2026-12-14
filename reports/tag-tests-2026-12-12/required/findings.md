# `@UVREQUIRED`: findings (2026-12-12, module 2.6.2, commit a3209a7)

All tests are in the worktree `test-tag-required-93ae30`. Each finding was run twice, the second time in a new
process. "Scratch copy" means a copy of the module outside the repository, changed to prove a cause. Nothing was seen on
the live server: after the restart of 2026-12-13 05:38 it shows the login page. Real Chromium runs: 2026-12-12 22:42 and
23:27, 2026-12-13 05:56. `tests/rights_required_js.cjs` repeats the page findings that need no real layout, without a browser.

State of the fixes, checked by running these tests on the local branch `fix/choices-findings` (119f6e8): REQUIRED-3 and
REQUIRED-4 are fixed there. The other findings are still open there.

### REQUIRED-1 [High] [PROVEN] A hard rule holds the save for ever when the list has nothing to pick

- **Who:** everybody who fills in the form: P1 to P9, P12, P16 to P20. No right helps.
- **Steps:** give a field `@UVREQUIRED={"blockSave":"hard"}` and one of these: (a) an SQL field whose query returns
  no row; (b) a drop-down whose choices are all disabled, as when `@MAXCHOICE` has used up each choice. Open the form
  and press Save.
- **Expected:** the save goes through. `docs/action_tag_validation_examples.md:1388` gives the reason for a calculated
  field: "requiring one would trap them". The same holds for a read-only field.
- **Actual:** "Cannot save yet — please fix the flagged field(s)". There is nothing to pick, so every other answer
  on the form is lost too. A radio field whose buttons are all disabled is let through, so the two field types differ.
- **Limit of the proof:** both lists were drawn by the test page. How REDCap 17 draws a used-up `@MAXCHOICE` drop-down was
  not seen live. (a) does not depend on that: the list holds only the blank line.
- **Cause:** `js/engine.js:1971` (`QRID_fieldLocked`) asks whether the field is read-only or disabled. It does not ask
  whether a choice can be picked.
- **Tests that fail:** `tests/rights_required_browser.py`, two checks "a field nobody can fill never holds the save";
  `tests/rights_required_js.cjs`, two checks "a blank list holds the save only when something can be picked". All four pass
  on a scratch copy where `QRID_fieldLocked` also counts the choices that can be picked.
- **What holds:** a `@UVCHOICES` rule that would hide every choice is refused, also together with `@HIDECHOICE`.
- **Fix:** count the choices a person can pick: not blank, not disabled, not hidden. With none, treat the field as
  locked: show the notice, do not hold the save. The audit still logs the blank.

### REQUIRED-2 [Medium] [PROVEN] `@IF(..., @HIDDEN, ...)` on a field switches its audit and scan off for good

- **Who:** everybody, with every kind of rights. Nobody is told.
- **Steps:** annotate a field `@IF([role]='2', @HIDDEN, '') @UVREQUIRED`. Save the form with role 1, where REDCap shows
  the field, and leave the field blank. Run a validation scan.
- **Expected:** one `required-blank` entry in the log and one finding in the scan. `README.md:835-841` says that only
  a hidden field is skipped.
- **Actual:** no log entry and no finding, for any role. `@HIDDEN-FORM` inside `@IF` silences the audit of form saves.
  The page itself is right: it looks at the row.
- **Not claimed any more:** a note such as `mail to x@HIDDEN` also switches both off. REDCap may hide such a field too
  (`UniversalValidator.php:6572` says that it finds a tag name wherever it stands), so this may be right. Field `c_note` of
  the live dictionary will show it.
- **Cause:** `UniversalValidator.php:4160` (`hiddenByTag`) looks for `@HIDDEN` anywhere in the annotation, also inside
  `@IF(...)`.
- **Tests that fail:** `tests/rights_required_php.php`, three checks. All three pass on a scratch copy that leaves the
  `@IF(...)` text out.
- **Fix:** read the condition of `@IF` as branching logic is read already (`branchingShows`): true, false, or a reason why
  the module cannot tell, which is logged.

### REQUIRED-3 [Medium] [PROVEN] The same tag on fields of two forms: saving the form in `when` does not check the other form

- **Who:** everybody. The scan still finds the blank.
- **Steps:** put the same `@UVREQUIRED={"when":"[had_ae]='1'","message":"..."}` on a field of the form with `had_ae`
  and on a field of a second form. Save the first form with `had_ae` = 1 while the field of the second form is blank.
- **Expected:** two log entries. `README.md:853`: "A condition that reads another form is judged when that form is
  saved too".
- **Actual:** one entry, for the field on the saved form. Change one letter in one message and both are logged.
- **Cause:** identical tags become one rule. `UniversalValidator.php:627-629` (`auditPhase`) leaves the whole rule out
  of the other forms as soon as one of its fields is on the saved form.
- **Test that fails:** `tests/rights_required_shared_php.php`. It passes on a scratch copy that only leaves a rule out
  when all its fields are on the saved form. The `@UVWINDOW` session found the same cause first.
- **Fix:** compare field by field. The code is shared by every tag. Fixed as CHOICES-4 on `fix/choices-findings`.

### REQUIRED-4 [Medium] [PROVEN] The notice tells a person without rights what the other form holds

- **Who:** P2 (viewing as a clerk), P8, P11b and P12 with no access to the form that `when` reads.
- **Steps:** `@UVREQUIRED="[sec_hiv]='1'"` on the form `visit`. The person has no access to the form `secret`. Open
  `visit` for a record with `sec_hiv` = 1.
- **Expected:** the person does not learn the value. On a survey the module already leaves the condition out.
- **Actual:** the form reads "This field must not be left blank while: [sec_hiv]='1'". The notice shows only when the
  value is 1, so it states the value. With a `message` the notice is clean, but the page source still holds the
  condition and the answer `true`. The same holds for a condition on another event.
- **What the documents allow:** `docs/EVENT-INSTANCE-REFERENCES.md:89` says that the answer yes or no may be sent.
  It does not say that the condition is printed next to it.
- **Cause:** `js/engine.js:9791` (`check` in `QRIDRequiredInit`) prints `when`; `UniversalValidator.php:9421`
  (`foldRuleConditions`) settles the condition and leaves its text in the page.
- **Tests that fail:** `tests/rights_required_php.php` (one check), `tests/rights_required_events_php.php` (two).
- **Fix:** for a reader without rights to every field in the condition, send the text used on surveys ("(condition)")
  and the plain notice. Fixed as CHOICES-10 on `fix/choices-findings`.

### REQUIRED-5 [Medium] [SUSPECTED] With `@RICHTEXT` an emptied editor counts as an answer

- **Who:** everybody, on forms and surveys.
- **Steps:** a Notes field with `@RICHTEXT @UVREQUIRED`. The saved value is `<p></p>` or `<p>&nbsp;</p>`.
- **Expected:** blank, so one log entry and one finding.
- **Actual:** neither. The audit and the scan take the markup as an answer.
- **Evidence inside the module:** `UniversalValidator.php:6572` and `:5324` say that the editor "writes its copy into
  the field after the save guard has read it, and saves markup such as `<p>&nbsp;</p>` for an empty box". For that
  reason `@UVJUSTIFY`, `@UVWRITEONCE` and `@UVCOUNTER` refuse `@RICHTEXT`. `@UVREQUIRED` accepts it without a word.
- **Not proven:** what REDCap 17 saves for an emptied editor, and whether a hard rule holds the save after the person
  has typed in the editor. Both need the live server.
- **Tests that fail:** `tests/rights_required_php.php`, four checks.
- **Fix:** read the editor's own text when the save is judged, and treat markup with no text and no picture as blank.

### REQUIRED-6 [Medium] [PROVEN] The browser lays the whole form out once for every required field, on a click and on Save

- **Who:** everybody on a long form.
- **Steps:** 500 fields with `"when":"[a]='1'"`. Click the choice that turns the condition on. Then press Save.
- **Expected:** one or two layouts, as in one `doBranching()`, and at most 50 ms for the click (target of the brief).
- **Actual, counted:** the click forces 49 layouts with 50 fields, 499 with 500 and 1,999 with 2,000. One Save with every
  field blank forces 50, 500 and 2,000. Each layout covers more rows on a longer form, so the cost grows faster than the
  number of fields.
- **Actual, timed (median, real Chromium, `bench` slot, 2026-12-13 05:54 to 05:58; 21 GB of memory free at the start, 8 GB
  at the end):** the click took 7 ms with 50 fields, 97 with 500 and 980 with 2,000. Save with every field blank took 5, 84
  and 1,136 ms, binding the rules when the form opens 4, 117 and 2,228 ms. In the same run one `doBranching()`, which reads
  first and writes after, took 3, 22 and 76 ms.
- **Cause:** each field's `check()` writes its notice, and the next field's `check()` reads `getComputedStyle`
  (`QRID_fieldHidden`, `js/engine.js:2013`). `QRID_onBranching` (`js/engine.js:2041`) was changed to read all rows first.
  The condition's own event and the save (`__qridRecheck`) were not.
- **Tests that fail:** `tests/rights_required_js.cjs`, the six checks "lays the page out at most twice".
- **Fix:** use the same two passes for the condition's event, the save and the first run.

### REQUIRED-7 [Low] [PROVEN] The click on Save is lost when the notice goes away under the mouse

- **Who:** everybody who saves with the mouse at the foot of the form or on a survey page.
- **Steps:** fill the last open field and press Save within 150 ms of the last key, or let a script write the value
  without an event. The mouse press leaves the field, the notice goes, the button moves up, and the release lands
  below it.
- **Expected:** the form saves.
- **Actual:** nothing happens and nothing is said. A second click saves.
- **Cause:** `QRIDRequiredInit` (`js/engine.js:9690`) checks again on `blur` and hides the notice at once;
  `QRID_DEBOUNCE_MS` (`:1786`) is 150 ms.
- **Tests that fail:** `tests/rights_required_browser.py`, two checks "the last open field is filled, then one click".
- **Fix:** when the mouse is down on a save button, wait for the release before a notice is hidden. The same defect is
  UNIQUE-1 and EXISTS-10. The fix on `fix/unique-findings` (`QRID_heldWhilePressed`) serves those two tags only, by the
  note of that session; `@UVREQUIRED` needs the same call.

### REQUIRED-8 [Low] [PROVEN] A hard rule over another form does not say that it will not hold the save

- **Who:** everybody; mostly the designer who tests the rule.
- **Steps:** `@UVREQUIRED={"when":"[s]='1'","blockSave":"hard"}` with `s` on another form. Open the form, leave the
  field blank, save.
- **Expected:** `docs/action_tag_validation_examples.md:6415-6418`: the rule is advisory "and names the fields it was
  read from, so you can reload if they have changed since".
- **Actual:** the red notice is the same as that of a rule that holds. The save goes through. No field is named.
- **Cause:** `QRIDRequiredInit` (`js/engine.js:9690`) never reads `snapshotFields`. The other tags show "(based on ...)".
- **Test that fails:** `tests/rights_required_browser.py`, "the note names the field it was read from", and its twin in `tests/rights_required_js.cjs`.
- **Fix:** add the same note. Leave it out for a reader without rights to the field (REQUIRED-4).

### REQUIRED-9 [Low] [PROVEN] On a radio field, a screen reader and the eye get no sign on the buttons

- **Who:** everybody who uses a screen reader; P16 most of all.
- **Steps:** a blank radio field with `@UVREQUIRED`. Read the attributes of its buttons.
- **Expected:** the buttons, or their group, carry `aria-invalid` and point to the notice, as a text box does.
- **Actual:** `aria-invalid`, `aria-describedby` and the red outline are on REDCap's hidden text input. A person who
  reaches the buttons after "Cannot save yet" hears the option only.
- **Cause:** `js/engine.js:5438` (`QRID_attachMsgRegion`) and `:5493` (`QRID_setModeState`) work on the anchor, which
  is the hidden input. Yes/no, true/false and matrix rows use the same hidden input.
- **Test that fails:** `tests/rights_required_browser.py`, "radio: a screen reader on the buttons is told", and its twin in `tests/rights_required_js.cjs`.
- **Fix:** set both attributes on each button of the field too.

### REQUIRED-10 [Low] [PROVEN] Every standing notice is written again each time REDCap works out its branching

- **Who:** screen reader users on a form with several open required fields.
- **Steps:** ten open required fields. Type in an unrelated box and leave it.
- **Expected:** nothing is announced, because nothing changed.
- **Actual:** 30 writes to 10 live regions (`role="status"`). A screen reader may read all ten again. The writes are
  proven; the speech was not tested with a screen reader.
- **Cause:** `check()` sets `innerHTML` without asking whether the text changed (`js/engine.js:9790`).
- **Test that fails:** `tests/rights_required_browser.py`, "does not write the 10 standing notices again". It passes on
  a scratch copy that writes only a changed notice.
- **Fix:** keep the last text and write only a new one. This should also make REQUIRED-6 smaller.

### REQUIRED-11 [Low] [PROVEN] The save message lists the fields by rule, not in the order of the form

- **Who:** everybody on a form with several messages.
- **Steps:** 100 open fields, every second one with another message. Press Save.
- **Expected:** questions 1, 2, 3 and so on.
- **Actual:** questions 1, 3, 5 up to 23, then "… and 88 more". With one message for each field the order is right.
- **Cause:** one rule holds all fields with the same tag, and the guard lists its items as they were added
  (`js/engine.js:5097`, `UV_guard.items`).
- **Test that fails:** `tests/rights_required_browser.py`, "lists them in the order of the form", and its twin in `tests/rights_required_js.cjs`.
- **Fix:** sort the open items by their place on the page before they are listed and the first one gets the focus.

### REQUIRED-12 [Low] [PROVEN] `@UVREQUIRED=` and `@UVREQUIRED=""` make the field always required, without a word

- **Who:** the designer.
- **Steps:** write `@UVREQUIRED=""`, for example after the condition was deleted.
- **Expected:** an error, as `{"when":""}` gives.
- **Actual:** the field is required on every record.
- **Cause:** `php/AnnotationRules.php` (`parseRequiredValue`, from line 869) reads an empty value as no value.
- **Test:** `tests/rights_required_config_php.php --show` prints both.
- **Fix:** refuse an equals sign with nothing after it.

### REQUIRED-13 [Info] [PROVEN] A long question is cut at 80 characters in the save message, with no sign that it was cut

- The cut can fall in the middle of a word. `js/engine.js:1823` and `:1827`. Add "…".
  Test: `tests/rights_required_browser.py`, "a label of 110 characters".

### REQUIRED-14 [Info] [PROVEN] Next to `@UVCOUNTER` the notice asks for a number the person cannot type

- The box is read-only, the module writes the number at save, and the save is not held. Until then the form says "This
  field must not be left blank." Refuse the pair, or leave the notice out on a counter field.
