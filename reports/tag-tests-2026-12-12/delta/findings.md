# @UVDELTA: findings, version 2.6.2 (commit a3209a7), 2026-12-12

Worst first. "ex:" is `docs/action_tag_validation_examples.md`. Every PROVEN finding was seen twice: once in a
probe, and once from a clean start in `tests/rights_delta_defects_php.php` or `tests/rights_delta_defects_js.cjs`
of the worktree `test-tag-delta-7322ef`. Those two files print one FAIL line for each defect that is still open.

## State on branch `fix/delta-findings` (2026-12-21, from 2.12.0)

| Finding | State | Proved by |
|---|---|---|
| DELTA-1 | fixed on this branch | `rights_delta_defects_php.php` DELTA-1 rows (8), mutations "DELTA-1" (3) |
| DELTA-2 | fixed in main 2.7.0 (CHOICES-4) | `rights_delta_defects_php.php` DELTA-2 rows (2) |
| DELTA-3 | fixed on this branch | DELTA-3 rows (5), mutation "DELTA-3" |
| DELTA-4 | settled in main 2.7.4: such a page carries no rule, so no false sentence | DELTA-4 rows (3), `rights_delta_php.php` P15 rows |
| DELTA-5 | fixed on this branch: no note under a blank field, and a note after the save | DELTA-5 rows (3), `rights_delta_js.cjs` P3 and P5, mutations (3) |
| DELTA-6 | fixed on this branch | `rights_delta_defects_js.cjs` DELTA-6, mutations (2) |
| DELTA-7 | fixed on this branch | DELTA-7 rows (6), mutation |
| DELTA-8 | fixed on this branch | DELTA-8 rows (PHP and JS), mutation |
| DELTA-9 | fixed in main 2.8.0 (ASSERT-2) | DELTA-9 rows (2) |
| DELTA-10 | percent, curly quotes and the event refusal fixed on this branch; the 2,000-field start fixed in main (REQUIRED-6); `hard` beside `previous-event` and deletions left as documented | DELTA-10 rows (PHP 2, JS 3), mutations (3) |

The text below is the finding as seen on 2.6.2.

### DELTA-1 [Medium] [PROVEN] On a long record the check after the save finds nothing, not even in the entry just saved

- **Who:** everybody who saves (P1 to P18). A comparison with another event or instance never holds the save
  (ex:5155), so the check after the save is the only one that leaves a trace.
- **Steps:** a repeating form with 20 fields, each with its own `@UVDELTA={"vs":"previous-instance","max":...}`.
  1,000 instances. The fields hold values in instance 1 and are blank up to instance 999. Save instance 1,000 with
  20 rises past the limit.
- **Expected:** 20 findings. The comment at `php/TemporalIntegration.php:433` says "The entry being saved is judged
  first, for every rule".
- **Actual:** 0 findings and 20 log entries "Extended audit incomplete: context limit or evaluation budget reached;
  run the validation scan." With 200 tagged fields and 300 filled instances: 0 of 200 found. With 100 tagged fields
  and 150 sparse instances the save still works. The page showed every note in each case.
- **Cost:** that save takes 3.8 s of processor time (9 s by the clock on a busy machine). With all 1,000 instances filled
  it takes 0.2 s. From 100 to 300 to 1,000 sparse instances the time goes 78 ms, 438 ms, 3,797 ms (`perf.csv`): it grows
  with the square of the number of instances until the budget is gone.
- **Cause:** `php/TemporalIntegration.php:442-452`. Before it judges anything, the audit asks for every other entry
  whether it reads the saved one (`entryReadsSaved`, then `AddressResolver::walkReads`, `php/AddressResolver.php:262`).
  Each question walks back over the earlier entries and pays from the same budget of 100,000 units for the record. On a
  long record the budget is spent there, and the loop that judges starts with none. The scan the message points to has
  the same budget for a record: with 200 fields and 300 instances it left 35 fields unjudged.
- **Test that fails:** `rights_delta_defects_php.php`, two of the DELTA-1 lines (run it without `fast`).
- **Proposed fix:** judge the saved entry first, then build the list of other entries. Work out once per field, form
  and event which entries hold a value, so that "which entry reads this one" is a lookup and not a walk.

### DELTA-2 [Medium] [PROVEN] The same tag on two forms: correcting the earlier value does not re-check the other form

- **Who:** everybody who saves the form that holds the `vs` field.
- **Steps:** classic project. `e0` and `a` on form 1, `b` on form 2. `a` and `b` both carry
  `@UVDELTA={"vs":"[e0]","max":5}`. `b` is 70. Change `e0` to 50 on form 1 and save.
- **Expected:** a finding on `b` (70 is 20 above 50), as happens when the tag on `b` says `"max":5.5`.
- **Actual:** no finding and no log entry. The scan finds it.
- **Cause:** `UniversalValidator.php:624-629`. Identical tags are one rule with two fields. One of the fields is on
  the saved form, so the whole rule counts as already judged and the other field is skipped. The code is shared: the
  `@UVWINDOW` and `@UVREQUIRED` sessions found the same. A `vs` with an event or an instance takes another path and
  is re-checked.
- **Test that fails:** `rights_delta_defects_php.php`, "the same tag on the second form".
- **Proposed fix:** decide field by field. Keep the fields of the rule that are not on the saved form as a second,
  dependent part.

### DELTA-3 [Medium] [PROVEN] Text in a field with no validation is never reported on the entry the rule compares with

- **Who:** everybody. The audit and the scan are silent.
- **Steps:** `weight` is a Text field with no validation and `@UVDELTA={"vs":"first-event","max":5}`. At the first visit
  type `about 70` and save.
- **Expected:** "This is not a number." on the page, and reason `not-a-number` in the audit and the scan, "on a first
  visit too" (ex:4965-4969, ex:5164-5166).
- **Actual:** the page shows the note. The audit and the scan say nothing. The same for `"vs":"[v1_arm_1][weight]"` at
  visit 1 and for `first-instance` at instance 1. `previous-event` and `previous-instance` are right.
- **Why it matters:** every later visit then compares with `about 70`. Those visits get a rule problem and no check, and
  no list names the one value that has to be corrected.
- **Cause:** `UniversalValidator.php:4944`, `if ($self === $field) continue;`. It runs before the value itself is looked
  at (`Logic::deltaVerdict`, reason `not-a-number`).
- **Test that fails:** `rights_delta_defects_php.php`, three of the DELTA-3 lines.
- **Proposed fix:** when the rule reads the field's own entry, call `deltaVerdict` with a blank earlier value in place of
  skipping. A number then passes, and text and a number that is too long are still reported.

### DELTA-4 [Low] [PROVEN] When a person's rights cannot be read, the earlier value of the form on screen is withheld, with a false sentence

- **Who:** P15, a person whose rights row is gone or cannot be read for that request.
- **Steps:** open visit 2 with `@UVDELTA={"vs":"previous-event","max":5}` while `getRights()` fails.
- **Expected:** the value of visit 1 is on the same form the person has open, so it is compared. At least the note should
  say that the rights could not be read.
- **Actual:** no comparison. The note says "that value is on a form you cannot view here", under a field of that very form.
  Nothing leaks, and the check after the save still runs.
- **Cause:** `php/TemporalRules.php:490` and `:501`, with the answer of `userFormRights()` (`UniversalValidator.php:9665`).
  The open form is not excepted.
- **Tests that fail:** two lines in `rights_delta_php.php`, two in `rights_delta_js.cjs`, two in `rights_delta_defects_php.php`.
- **Proposed fix:** treat the form REDCap has just opened for the person as readable, and give an unreadable rights row its
  own sentence.

### DELTA-5 [Low] [PROVEN] A person barred from the earlier value's form gets a note under an empty field, and never hears the result

- **Who:** P3, P6 and P8 with no access to the form of the `vs` field, and P2 when an administrator views as them.
- **Steps:** open the form. The field is blank.
- **Expected:** no note under a blank field, as for everybody else.
- **Actual:** "The change from [enrol_arm_1][w_sec] is not checked on this page: that value is on a form you cannot view
  here. It is checked when the record is saved." under every such field as the page opens. After a save past the limit the
  person is told nothing: the notice other tags show on the next page has no text for this one
  (`UniversalValidator.php:180`, `AFTER_SAVE_TEXT` holds unique, exists and writeonce).
- **Cause:** `js/engine.js:8567` tests "withheld" before it tests for a blank value.
- **Test that fails:** `rights_delta_js.cjs`, "the same field left blank: no note" for the three barred persons.
- **Proposed fix:** test for a blank value first. Add `delta` up and down to `AFTER_SAVE_TEXT`, with a sentence that names no
  earlier value.

### DELTA-6 [Low] [PROVEN] A survey tells the respondent the value of a field that `@HIDDEN-SURVEY` hides

- **Who:** P16.
- **Steps:** survey page with `w0` (`@HIDDEN-SURVEY`, filled by staff with 61.237) and `w` with
  `@UVDELTA={"vs":"[w0]","max":5,"unit":"kg"}`. Type 70 in `w`.
- **Expected:** a note that does not repeat what the designer hid.
- **Actual:** "This value rose by 8.763 kg (14.3%) from 61.237 kg. Allowed: a change of at most 5 kg."
- **Limit of the harm:** REDCap itself puts the hidden value in the page source. The note puts it on the screen.
- **Cause:** `js/engine.js:8521`, `describe()` writes the earlier value on every page. Neither the server nor the page
  looks at `@HIDDEN-SURVEY` or `@HIDDEN` of the `vs` field.
- **Test that fails:** `rights_delta_defects_js.cjs`, DELTA-6.
- **Proposed fix:** on a survey, when the `vs` field is hidden, leave the earlier value out of the note, or refuse the pair
  in the dictionary check.

### DELTA-7 [Low] [PROVEN] Numbers past 10^70 or below 10^-70 in a validated field: no change is reported as a change

- **Who:** everybody, in the audit, the scan and the page.
- **Steps:** number field, `@UVDELTA={"vs":"previous-event","max":0}`, `1e80` at visit 1 and `1e80` at visit 2.
- **Expected:** no finding. ex:4958-4964 promises exact comparison up to 4,096 digits.
- **Actual:** reason `up`. `1e-80` after `1e-80` gives `down`. `1e50` is right, and so is a field with no validation.
- **Cause:** `php/TemporalRules.php:382` reads the earlier value through `Logic::numberValue`, which cuts a number at 70
  digits (`php/Logic.php:1550`, `:1637`). The value itself is read in full.
- **Test that fails:** `rights_delta_defects_php.php`, two of the DELTA-7 lines.
- **Proposed fix:** read the `vs` operand of a delta rule with `Logic::deltaNumber`, as arithmetic operands already are.

### DELTA-8 [Low] [PROVEN] A `message` of spaces is accepted and shows a red cross with no words

- **Who:** everybody who opens the form.
- **Steps:** `@UVDELTA={"vs":"[w0]","max":5,"message":"   "}`, then a change past the limit.
- **Expected:** the tag is refused with a reason, or the module's own sentence is used.
- **Actual:** the field turns red with "✗" alone. A screen reader has no sentence to read.
- **Cause:** `php/AnnotationRules.php:3388`: `message` is only checked for being a string.
- **Tests that fail:** DELTA-8 in both defect files.
- **Proposed fix:** treat a blank `message` as left out.

### DELTA-9 [Low] [PROVEN] Classic projects: a person barred from a form learns whether the condition on it holds

- **Who:** P3, P6, P8 with no access to the form named in `when`. Not surveys: there the text is replaced by `(condition)`.
- **Steps:** `@UVDELTA={"vs":"[w0]","max":5,"when":"[arm]='TREAT'"}`, with `arm` on a form the person may not open. Look at
  the page source.
- **Expected:** README.md:765-768: for a user without rights to the form the rule is deferred.
- **Actual:** the page holds `"when":"[arm]='TREAT'"` next to `"whenAst":["const",true]`. The value is not sent, but the two
  together tell it. With an event in the reference (`[v1_arm_1][arm]`) the rule is deferred as promised.
- **Cause:** `UniversalValidator.php:9189`, `foldRuleConditions()`. Shared by all tags. The `@UVWINDOW` session reported it first.
- **Test that fails:** `rights_delta_defects_php.php`, "the classic path".
- **Proposed fix:** send such a condition as it is sent to a survey, as its answer with the placeholder text, and correct
  README.md, or defer the rule.

### DELTA-10 [Info] [PROVEN] Small points

- A percent is rounded with floating point. A change of 0.3 from 1.6 and one of 3 from 16 are both exactly 18.75%. The first
  reads "18.7%", the second "18.8%". The verdict is exact and not touched. `js/engine.js:8500`, `percentText()`.
- "Unknown event reference: v9_arm_1." names neither the tag nor the field, so a designer with 100 tags has to search.
- A tag pasted from Word with curly quotes is refused with the advice to "use double quotes", which the designer did.
- `"blockSave":"hard"` with `previous-event` or `previous-instance` never holds a save. The document says so (ex:5155), but
  nothing tells the designer who writes that pair.
- Deleting an event or an instance runs no save hook, so the visits that compared with it are re-checked by the scan only.
- A form with 2,000 tagged fields needs 1.9 to 2.7 s to start in the browser and one with 500 needs 0.16 s: 4 times the
  fields, 11 to 16 times the time. A change on it stays quick (0.1 ms, and 173 ms for the one field all others compare with).
