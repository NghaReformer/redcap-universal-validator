# `@UVREQUIRED`: findings (2026-12-12, module 2.6.2, commit a3209a7)

17 findings. Each was run twice, the second time in a new process. "Scratch copy" means a copy of the module outside the
repository, changed to prove a cause. Line numbers are those of a3209a7.

- Real Chromium runs: 2026-12-12 22:42 and 23:27, 2026-12-13 05:56 and 07:08, 2026-12-14 05:53 to 06:15.
- Live server (REDCap 17.0.6, module 2.6.2, project 171): 2026-12-13, 06:50 to 07:15, as administrator, as a survey
  respondent, and with the test account `uvtag_tester` in five sets of rights.

**State:** 14 are fixed on the branch `fix/required-findings`. REQUIRED-3 and REQUIRED-4 were fixed by the `@UVCHOICES`
session, REQUIRED-7 and the sentence of REQUIRED-8 by the `@UVALIDATE` session. Each fix has a check that fails without it.

### REQUIRED-1 [High] [PROVEN] A hard rule holds the save for ever when the list has nothing to pick

- **Who:** everybody who fills in the form: P1 to P9, P12, P16 to P20. No right helps.
- **Steps:** give a field `@UVREQUIRED={"blockSave":"hard"}` and one of these: (a) an SQL field whose query returns
  no row; (b) a drop-down whose choices are all disabled, as when `@MAXCHOICE` has used up each choice. Open the form
  and press Save.
- **Expected:** the save goes through. `docs/action_tag_validation_examples.md:1388` gives the reason for a calculated
  field: "requiring one would trap them". The same holds for a read-only field.
- **Actual:** "Cannot save yet — please fix the flagged field(s)". There is nothing to pick, so every other answer
  on the form is lost too.
- **Live:** held for an SQL list with no entries, for radio buttons used up by `@MAXCHOICE`, and for radio buttons all
  hidden by `@HIDECHOICE`. Not held for a used-up drop-down: REDCap disables the whole box. REDCap draws a used-up radio
  button disabled and without a name, and a hidden one not at all, so only the box that carries the answer is left.
- **Cause:** `js/engine.js:1971` (`QRID_fieldLocked`) asks whether the field is read-only or disabled. It does not ask
  whether a choice can be picked.
- **Tests that fail:** `tests/rights_required_browser.py`, two checks "a field nobody can fill never holds the save";
  `tests/rights_required_js.cjs`, two checks "a blank list holds the save only when something can be picked". All four pass
  on a scratch copy where `QRID_fieldLocked` also counts the choices that can be picked.
- **What holds:** a `@UVCHOICES` rule that would hide every choice is refused, also together with `@HIDECHOICE`.
- **Fix:** count the choices a person can pick: not blank, not disabled, not hidden. With none, treat the field as
  locked: show the notice, do not hold the save. The audit still logs the blank.
- **Fixed:** `QRID_nothingToPick` and `QRID_rowButtons` in `js/engine.js`. Tests with both drawings of the buttons.

### REQUIRED-2 [Medium] [PROVEN] `@IF(..., @HIDDEN, ...)` on a field switches its audit and scan off for good

- **Who:** everybody, with every kind of rights. Nobody is told.
- **Steps:** annotate a field `@IF([role]='2', @HIDDEN, '') @UVREQUIRED`. Save the form with role 1, where REDCap shows
  the field, and leave the field blank. Run a validation scan.
- **Expected:** one `required-blank` entry in the log and one finding in the scan. `README.md:835-841` says that only
  a hidden field is skipped.
- **Actual:** no log entry and no finding, for any role. `@HIDDEN-FORM` inside `@IF` silences the audit of form saves.
  The page itself is right: it looks at the row.
- **Live:** field `c_if` was shown and blank, and no entry was logged. A note such as `mail to x@HIDDEN` also switches the
  audit off, and that is right: REDCap hides such a field too.
- **Cause:** `UniversalValidator.php:4160` (`hiddenByTag`) looks for `@HIDDEN` anywhere in the annotation, also inside
  `@IF(...)`.
- **Tests that fail:** `tests/rights_required_php.php`, three checks. All three pass on a scratch copy that leaves the
  `@IF(...)` text out.
- **Fix:** read the condition of `@IF` as branching logic is read already (`branchingShows`): true, false, or a reason why
  the module cannot tell, which is logged.
- **Fixed:** `AnnotationRules::ifParts` and `hideTagsOf` in `UniversalValidator.php`, also for an `@IF` inside an `@IF`.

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
- **Live:** `o_need` (same tag as `r_notes`) was not logged, `o_need2` (another message) was.
- **Fixed:** as CHOICES-4, in 2.7.1. `tests/rights_required_shared_php.php` passes.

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
- **Live:** the test account, with no access to `t_secret`, read "while: [s_hiv]='1'" on the form `t_main`, with and without
  design rights. The text of the barred form itself was not in the page.
- **Fixed:** as CHOICES-10, in 2.7.1. The three checks pass.

### REQUIRED-5 [Medium] [PROVEN] With `@RICHTEXT` a few spaces or empty lines count as an answer

- **Who:** everybody, on forms and surveys.
- **Steps:** a Notes field with `@RICHTEXT @UVREQUIRED`. Type three spaces, or press Enter twice.
- **Expected:** blank: the notice stays, one log entry, one finding.
- **Actual (live, TinyMCE 8.4.0):** the notice goes. The field holds `<p>` elements with no-break spaces, and the audit and
  the scan take the markup as an answer. One space, or an editor emptied again, gives an empty field, which is right.
- **Second half:** typed text reaches the field only when the person leaves the editor. A mouse click on Save does that, so
  it works. A save started without leaving the editor is held, although the text is there.
- **Cause:** `findingsRequired` and `check` ask `isBlank` of the markup, and the page reads the field, not the editor.
- **Tests that fail:** `tests/rights_required_php.php`, six checks; `tests/rights_required_js.cjs`, three.
- **Fixed:** the page asks the editor for its text (`QRID_richEditor`). Markup with no text, picture, film, sound, frame,
  table or rule is a blank on the page, in the audit and in the scan (`isBlankMarkup`, twins in PHP and JS).

### REQUIRED-6 [Medium] [PROVEN] The browser works out the styles once for every required field, on a click and on Save

- **Who:** everybody on a long form.
- **Steps:** 500 fields with `"when":"[a]='1'"`. Click the choice that turns the condition on. Then press Save.
- **Expected:** one or two passes, as in one `doBranching()`, and at most 50 ms for the click (target of the brief).
- **Actual, counted by Chromium:** one click with 500 fields makes 501 style passes and one layout; one Save with every field
  blank 251; the start of the form 252. (An earlier version of this file called them layouts. That was wrong.)
- **Actual, timed (median, real Chromium, `bench` slot, 2026-12-13 05:54 to 05:58):** the click took 7 ms with 50 fields, 97
  with 500 and 980 with 2,000. Save with every field blank took 5, 84 and 1,136 ms, binding the rules when the form opens
  4, 117 and 2,228 ms. One `doBranching()`, which reads first and writes after, took 3, 22 and 76 ms.
- **Cause 1:** each field's `check()` writes its notice, and the next field's `check()` reads `getComputedStyle`
  (`QRID_fieldHidden`, `js/engine.js:2013`). `QRID_onBranching` (`js/engine.js:2041`) was changed to read all rows first.
  The condition's own event and the save (`__qridRecheck`) were not.
- **Cause 2:** each `getElementsByName` walks the whole page: about five times a field when the rules bind, once a field for
  each check, and twice a field when the save guard asks whether the field is locked (`QRID_fieldLocked`). This is what grows
  with the square of the number of fields. A save with 2,000 blank fields took about one second, and once
  20 seconds. Why it was 20 that time was not looked into: the same run after the fix took 21 and 32 ms.
- **Tests that fail:** `tests/rights_required_js.cjs`, the checks on 50, 500 and 2,000 fields.
- **Fixed:** the condition's event, the save and the start of the form read every row first and write after
  (`QRID_probeAll`, `QRID_firstCheck`). The names of the page are read once while the rules bind (`QRID_byName`), a pass
  looks a condition's field up once (`QRID_WHEN.inPass`), and a required field is asked for its value directly. The save
  guard reads the names once too (`QRID_namesPass`). One click with 500 fields makes one style pass. Times after the fix are
  in `perf_after.csv`.

### REQUIRED-7 [Low] [PROVEN] The click on Save is lost when a script has just filled the last open field

- **Who:** everybody who saves with the mouse at the foot of the form or on a survey page.
- **Steps:** a script writes the value of the last open field without an event (a scanner, a Today button), and the person
  presses Save within 0.4 seconds. The press leaves the field, the notice goes, the button moves up, and the release lands
  below it.
- **Expected:** the form saves.
- **Actual on 2.6.2:** nothing happens and nothing is said. A second click saves.
- **Corrected 2026-12-14:** this file first said the same of a typed answer. That was wrong. The notice of a typed answer goes
  6 ms after the first key, so the button stands still when the person presses it. My two checks pressed the old place.
- **Cause:** `QRIDRequiredInit` checks again on `blur` and hides the notice while the mouse is down.
- **Test that fails on 2.6.2:** `tests/rights_required_browser.py`, "written by a script ... just before the press".
- **Fixed:** by the `@UVALIDATE` session for every tag, in 2.7.2: the engine gives the click to the button that moved away.
  Seen to work for `@UVREQUIRED` in real Chromium.

### REQUIRED-8 [Low] [PROVEN] A hard rule over another form does not say that it will not hold the save

- **Who:** everybody; mostly the designer who tests the rule.
- **Steps:** `@UVREQUIRED={"when":"[s]='1'","blockSave":"hard"}` with `s` on another form. Open the form, leave the
  field blank, save.
- **Expected:** `docs/action_tag_validation_examples.md:6415-6418`: the rule is advisory "and names the fields it was
  read from, so you can reload if they have changed since".
- **Actual:** the red notice is the same as that of a rule that holds. The save goes through. No field is named.
- **Cause:** `QRIDRequiredInit` (`js/engine.js:9690`) never reads `snapshotFields`. The other tags show "(based on ...)".
- **Test that fails:** `tests/rights_required_browser.py`, "the note names the field it was read from", and its twin in `tests/rights_required_js.cjs`.
- **Live:** seen for `x_sec`, `x_msg` and `x_mix`.
- **Fixed:** in 2.7.2, with the sentence `@UVALIDATE` uses: "(checked because of s, read when this page was opened … This
  check does not block saving …)". A field the person may not see is "a value on another form".

### REQUIRED-9 [Low] [PROVEN] On a radio field, a screen reader and the eye get no sign on the buttons

- **Who:** everybody who uses a screen reader; P16 most of all.
- **Steps:** a blank radio field with `@UVREQUIRED`. Read the attributes of its buttons.
- **Expected:** the buttons, or their group, carry `aria-invalid` and point to the notice, as a text box does.
- **Actual:** `aria-invalid`, `aria-describedby` and the red outline are on REDCap's hidden text input. A person who
  reaches the buttons after "Cannot save yet" hears the option only.
- **Cause:** `js/engine.js:5438` (`QRID_attachMsgRegion`) and `:5493` (`QRID_setModeState`) work on the anchor, which
  is the hidden input. Yes/no, true/false and matrix rows use the same hidden input.
- **Test that fails:** `tests/rights_required_browser.py`, "radio: a screen reader on the buttons is told", and its twin in `tests/rights_required_js.cjs`.
- **Live:** seen on `r_radio`.
- **Fixed:** each button names the notice in `aria-describedby` (`QRID_describeOptions`). `aria-invalid` is not set on them:
  it is not a property of a radio button.

### REQUIRED-10 [Low] [PROVEN] Every standing notice is written again each time REDCap works out its branching

- **Who:** screen reader users on a form with several open required fields.
- **Steps:** ten open required fields. Type in an unrelated box and leave it.
- **Expected:** nothing is announced, because nothing changed.
- **Actual:** 30 writes to 10 live regions (`role="status"`). A screen reader may read all ten again. The writes are
  proven; the speech was not tested with a screen reader.
- **Cause:** `check()` sets `innerHTML` without asking whether the text changed (`js/engine.js:9790`).
- **Test that fails:** `tests/rights_required_browser.py`, "does not write the 10 standing notices again". It passes on
  a scratch copy that writes only a changed notice.
- **Fixed:** the notice is written only when its text changes, and a cleared notice leaves no text behind.

### REQUIRED-11 [Low] [PROVEN] The save message lists the fields by rule, not in the order of the form

- **Who:** everybody on a form with several messages.
- **Steps:** 100 open fields, every second one with another message. Press Save.
- **Expected:** questions 1, 2, 3 and so on.
- **Actual:** questions 1, 3, 5 up to 23, then "… and 88 more". With one message for each field the order is right.
- **Cause:** one rule holds all fields with the same tag, and the guard lists its items as they were added
  (`js/engine.js:5097`, `UV_guard.items`).
- **Test that fails:** `tests/rights_required_browser.py`, "lists them in the order of the form", and its twin in `tests/rights_required_js.cjs`.
- **Fixed:** for every tag (`QRID_inPageOrder`). The cursor goes to the first of them. The headings of RANGE-5 stay: within
  one heading the order is that of the form.

### REQUIRED-12 [Low] [PROVEN] `@UVREQUIRED=` and `@UVREQUIRED=""` make the field always required, without a word

- **Who:** the designer.
- **Steps:** write `@UVREQUIRED=""`, for example after the condition was deleted.
- **Expected:** an error, as `{"when":""}` gives.
- **Actual:** the field is required on every record.
- **Cause:** `php/AnnotationRules.php` (`parseRequiredValue`, from line 869) reads an empty value as no value.
- **Tests that fail:** `tests/rights_required_config_php.php`, four checks.
- **Fixed:** an equals sign with nothing after it is a configuration error that says what to write.

### REQUIRED-13 [Info] [PROVEN] A long question is cut at 80 characters in the save message, with no sign that it was cut

- The cut can fall in the middle of a word. `js/engine.js:1823` and `:1827`. Add "…".
  Test: `tests/rights_required_browser.py`, "a label of 110 characters". **Fixed** for every tag.

### REQUIRED-14 [Info] [PROVEN] Next to `@UVCOUNTER` the notice asks for a number the person cannot type

- The box is read-only, the module writes the number at save, and the save is not held. Until then the form says "This
  field must not be left blank." Refuse the pair, or leave the notice out on a counter field.
- **Fixed:** no notice on a counter field.

### REQUIRED-15 [Medium] [PROVEN] A blank slider never holds the save

- **Who:** everybody. Every tag that can hold the save on a slider is affected, not only this one.
- **Steps (live):** a slider that shows its number, with `@UVREQUIRED={"blockSave":"hard"}`. Open the form, do not touch
  the slider, press Save & Exit.
- **Expected:** held. `README.md:822` names the slider among the field types of the tag.
- **Actual:** the notice stands and the record is saved. The audit logs the blank.
- **Cause:** `QRID_cannotEdit` takes the number box, which REDCap always makes read-only, for locked when the slider next to
  it is disabled. REDCap 17 draws every blank slider disabled and switches it on at the first press
  (`<td class="sldrtd" onmousedown="enableSldr('r_slider',event.type);...">`). The fix LIVE-D1 of 2.4.0
  asks the slider whether it is disabled, so it did not help a blank one.
- **Tests that fail:** `tests/rights_required_js.cjs`, two checks "a blank slider that shows its number".
- **Fixed:** a blank slider that waits for its first press counts as one a person can fill, unless `@READONLY` (or its
  `-FORM` or `-SURVEY` form on that page) stands on its row (`QRID_sliderWaits`).

### REQUIRED-16 [Info] [PROVEN] REDCap's "* must provide value" is read as part of the label

- **Live:** the save message names a field that also has REDCap's Required mark "Required by REDCap too* must provide value".
  Every tag. **Fixed:** `QRID_fieldLabel` leaves that line out. Test in `tests/rights_required_js.cjs`.

### REQUIRED-17 [Low] [PROVEN] An embedded field shows no notice when the form opens

- **Who:** everybody, on a form where a label holds `{field}`.
- **Steps (live):** field `r_embed` is embedded in the label of another field, and its condition holds already when the form
  opens.
- **Expected:** the notice, as on every other field.
- **Actual:** no notice until the first change on the form, or until Save. A hard rule does hold the save.
- **Cause:** the rule binds while the field still stands in its own row, which REDCap hides. REDCap then moves the field into
  the label, and no event says so.
- **Test that fails:** `tests/rights_required_js.cjs`, "an embedded field".
- **Fixed:** the page is judged once more 450 ms after it has loaded.

## Seen live and known before

- After a held "Save changes and leave", the hidden box `save-and-redirect` stays in the form, and the next normal save goes
  to the old target. Every tag. Open item of 2026-11-11 (`reports/leave-page-save-bypass-2026-11-11.md`).
- The address of a record of another group gives the module's page configuration. Known, item 2 of `LIVE_HOWTO.md`.
