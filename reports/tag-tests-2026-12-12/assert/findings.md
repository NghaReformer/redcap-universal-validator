# @UVASSERT: findings on version 2.6.2 (a3209a7)

Every finding below was run twice, the second time in a new process. ASSERT-1, -2 and -3 were also
seen on the live test project on 2026-12-14, as the test account without access to the third form. Test files are in `tests/`. Line numbers are
those of a3209a7. The text of each finding describes 2.6.2, and the line "State" says what the branch
`fix/assert-findings` does.

| Finding | State on 2026-12-14 |
|---|---|
| ASSERT-1 High | fixed on `fix/assert-findings` |
| ASSERT-2 Medium | fixed on `fix/assert-findings`, as the user decided on 2026-12-14 |
| ASSERT-3 Medium | fixed on `fix/choices-findings` (CHOICES-3) |
| ASSERT-4 Medium | fixed on `fix/choices-findings` (CHOICES-4) |
| ASSERT-5 Low | fixed on `fix/assert-findings` |
| ASSERT-6 Low | fixed on `fix/assert-findings`, as the user decided on 2026-12-14 |
| ASSERT-7 Low | fixed, the first point with CHOICES-7, the dialog with RANGE-5, the others on `fix/assert-findings` |
| ASSERT-8 Info | left as documented |

### ASSERT-1 [High] [PROVEN] A person who may not open a form can read an exact value of it from yes/no answers

**State:** fixed, and since 2026-12-14 part of the wider rule of ASSERT-2: `Logic::fold()` gives no answer, and defers
the rule, when it reads any field the person may not read. `TemporalRules::compile()` does the same for another event
or instance, also through a named reference, its `match` and its `elapsedFrom`. The live lookup of `@UVUNIQUE` had the
same gap in its branches and is fixed with it. Where an answer may be told on a survey (ASSERT-2), a comparison of two
entries, or of one with a typed value, still gives none.
`rights_assert_oracle_php.php` asks in 22 ways; 2.6.2 gives the value away in 20.

**Who:** P11, and every person whose rights bar one form (P3 and P6 in the tests); P16 on a survey.

**What it needs:** a rule that compares a field of the barred form with a field the person can edit on
another form, where the rule itself sits on a third form. The same holds for two fields of another event.

**Steps**

1. Forms: `mine` (field `guess`, the clerk may edit), `barred` (field `secret`, the clerk has no access),
   `visit` (field `h`, the clerk may edit).
2. On `h`: `@UVASSERT={"assert":"[guess]>=[secret]","message":"M"}`. Save `secret` = 437.
3. As the clerk, save `guess` = 511 on `mine`, open `visit`, and read whether `h` shows "OK" or the message.
4. Halve the range and repeat.

**Expected:** no answer. `docs/action_tag_validation_examples.md:6425-6427` says that without rights to the form
the value is withheld and the rule is deferred, with no verdict. README.md:772 says the same.

**Actual:** the page answers. Ten page views give 437 exactly out of 0 to 1,023. It works in `assert`, in
`when`, over events (`[enrol_arm_1][guess]>=[enrol_arm_1][secret]`) and on a survey whose respondent
fills another survey of the record.

**Cause:** `php/Logic.php`, `fold()`. The block that settles such a comparison as "no answer" (RT-S1)
runs only for fields in `$controlled`, and `UniversalValidator.php:9242-9256` fills `$controlled` only with the
other pages of the same survey. On a data-entry form it stays empty, so the comparison is worked out from the
saved values and sent as `["const", true]`. Over events, `php/TemporalRules.php` `compile()` does the same in
the branch `if($browser&&$denied)` when `$live` is false. The CHANGELOG rates the same leak High (RT-S1).

**Failing tests:** `rights_assert_oracle_php.php` (4 of 4), the "RT-S1 again" block of `rights_assert_php.php`
(4 rows), one row of `rights_assert_events_php.php`.

**Proposed fix:** count a field as the person's own when they may edit its form (staff), or when its form is a
survey of the project (respondent). A comparison of such a field with one they may not read settles as no
answer and defers the rule, in `fold()` and in `compile()`.

### ASSERT-2 [Medium] [PROVEN] The page tells a person without access the answer of a comparison with a fixed value

**State:** fixed. The user decided on 2026-12-14 to hide the answer unless the field is a Shared reference field, on
surveys too. It is built where conditions are settled for the page: `Logic::fold()` within one event,
`TemporalRules::compile()` over events, and the lookups choose their branch with the same functions. Who may read a
field is asked in one place, `UniversalValidator::fieldReader()`, and what a survey may be told in `answerableFields()`:
its own fields on other pages and the shared ones, as an answer and never as a value. A note after a save is left out
when the person may not read the condition (`noteAfterSave`). The log names the survey rules that stay silent
(`surveyUnansweredRules`). `hidden_answers_php.php` holds it for every tag.

**Who:** P11 and every person whose rights bar the form; P16.

**Steps:** `arm` is a radio field on a form the clerk may not open. On `h`:
`@UVASSERT={"assert":"[arm]='2'","message":"Not for this person"}`. Open the form of `h` as the clerk.

**Expected:** README.md:772-775: for a user without rights to the form the browser shows no verdict.

**Actual:** the field shows "OK" for arm 2 and the message for arm 1. The page source of staff holds
`"assert":"[arm]='2'","assertAst":["const",true]`, so the condition stands next to its answer. The message also
names the field: "compared against arm, read when this page was opened".

In a blinded trial this unblinds a clerk. The documents disagree: `docs/EVENT-INSTANCE-REFERENCES.md:89` and
`docs/action_tag_validation_examples.md:6412` allow a true or false worked out on the server, README.md does not.
The @UVWINDOW session found the same for `when`, so every tag is affected.

**Cause:** `php/Logic.php` `fold()`, last `return ['const', self::evaluate(...)]`, which does not ask whether the
person may read the field.

**Failing test:** `rights_assert_findings_php.php`, ASSERT-2.

**Proposed fix:** defer a comparison with a field the person may not read, also against a fixed value, unless
the field is in **Shared reference fields**. If the present behaviour is wanted, correct README.md, warn designers
in the guide, and leave the condition text and the field name out of that person's page. See "Needs the user" in
`report.md`.

### ASSERT-3 [Medium] [PROVEN] A check left to the save is off without a word, also with `blockSave:"hard"`

**State:** fixed by CHOICES-3: the field says that the value is checked after it is saved.

**Who:** every person without access to the form the rule reads: P2, P3, P4, P5, P6, P7, P8, P10, P12, P15, P20.

**Steps:** `low` = 437 on a form the clerk may not open. On `h`:
`@UVASSERT={"assert":"[h]>=[low]","message":"Too low","blockSave":"hard"}`. As the clerk, type 400 and save.

**Expected:** the person learns that the value is not checked here. `@UVDELTA` says so (README.md:1849), and the
same rule with an event reference says "It is checked after the record is saved".

**Actual:** nothing under the field, the save goes through, and nothing on the next page. The module log has the
entry, and only a person with design rights can read it. An administrator who tests the rule sees it work.
`docs/action_tag_validation_examples.md:7105` documents "no verdict", so this is a design choice. It is also how a
rule is off for most people and nobody notices.

**Cause:** `js/engine.js` (constraint mode, `if(V.deferred)`): without `deferredWhy` the field goes `inert()`. The
server sets no reason for this case. `AFTER_SAVE_TEXT` in `UniversalValidator.php` (about line 195) has no text for a
constraint.

**Failing tests:** `rights_assert_findings_php.php` ASSERT-3; 29 rows "the page says the check is left to the save"
in `rights_assert_php.php`.

**Proposed fix:** send the state `deferredChecked` for staff and show one quiet line, such as "This value is checked
after you save." Add a constraint text to the notice of the next page. No field name is needed.

### ASSERT-4 [Medium] [PROVEN] The same tag on two forms: saving one form does not re-check the other

**State:** fixed by CHOICES-4.

**Who:** everybody who saves (P1 to P20). Shared with other tags; first found by the @UVWINDOW session.

**Steps:** the tag `@UVASSERT={"assert":"[v]>=[e]","message":"M"}` on `e` (form enrol) and on `v` (form visit).
Save enrol with `e` = 2026-06-09 while `v` = 2026-06-01.

**Expected:** entries for both fields. With another message on one of them (the control) both are logged.

**Actual:** only `e` is logged. The scan finds both. Writing one tag on both dates of a pair is the natural way to
use @UVASSERT, so this tag meets the gap more than others.

**Cause:** `UniversalValidator.php:627-629`. Identical tags become one rule with two fields, and the rule is skipped
as a whole when one of its fields is on the saved form.

**Failing tests:** `rights_assert_findings_php.php` ASSERT-4; two rows of `rights_assert_rules_php.php`.

**Proposed fix:** skip only the fields that are on the saved form, and re-check the rule for the rest.

### ASSERT-5 [Low] [PROVEN] A correct pair on a repeating form is logged as "not checked" when another form is saved

**State:** fixed. The loop over the rules in `auditPhase` passes over a rule with no field on the saved form. A rule that
only reads the saved form is still checked for its own fields elsewhere.

**Who:** everybody who saves; the person misled is the one who reads the log (P1, P3). Shared; first found by the
@UVWINDOW session.

**Steps:** form `lab` repeats and holds `lo` with `[lo]>=[v]` and `hi` with `[hi]>=[lo]`. `v` is on form `visit`. Save
`visit` with values that are all correct.

**Expected:** no entry. Saving `lab` itself gives none, and the scan gives none.

**Actual:** an entry `uvalidate-unconfigurable` for `hi`: the condition references "[hi]", "which is on a different
repeating instrument", and the advice is to put both fields on the same instrument. They are.

**Cause:** `findingsConstraint` in `UniversalValidator.php` (about line 4434) answers for `$rule['fields']` before it
asks whether the field belongs to the form being audited.

**Failing test:** `rights_assert_findings_php.php` ASSERT-5 (the control without the first rule passes).

**Proposed fix:** ask first which fields of the rule belong to this context, and return nothing when there are none.

### ASSERT-6 [Low] [PROVEN] A Missing Data Code in another event flags correct data

**State:** fixed, as the user decided on 2026-12-14. An ordered comparison reads a saved code as a blank
(`TemporalRules::compile()`), and the page does the same with a live one (`QRID_temporalValue`). `=` and `<>` read the
code. The user guide is corrected. `missing_codes_events_php.php` compares each case with the same one within one event.

**Who:** everybody who saves.

**Steps:** `[h]<=[enrol_arm_1][maxd]` with `maxd` marked UNK at enrolment, `h` = 5.

**Expected:** no violation, as for `[h]<=[maxd]` in the same event (the control).

**Actual:** the value is flagged. `docs/USER_GUIDE.md:1812-1819` documents that a reference to another event reads the
code as written in every comparison, so the module does what the guide says. The result is still a false alarm: "5"
is compared with the text "UNK".

**Cause:** the event compiler bakes the code as plain text (`php/TemporalRules.php` `compile()`).

**Failing test:** `rights_assert_findings_php.php` ASSERT-6.

**Proposed fix:** give `<`, `>`, `<=` and `>=` no answer against a code, as the plain reference does.

### ASSERT-7 [Low] [PROVEN] Wording that does not tell a person what to do

**State:** fixed. The dialog of a held save lists only the fields that have to be fixed (RANGE-5). It still gives labels
without the message of each rule, which stands under the field.

Printed by `php tests/rights_assert_config_php.php -v` and `rights_assert_events_php.php`.

- A clerk reads "Extended validation unavailable: unauthorized." for an event reference into a form they may not
  open (`php/TemporalIntegration.php:108`). "unauthorized" is a code word. Say "This check needs a form you cannot
  open."
- `[a]==[b]` is refused with: has "=" where a [field] or quoted value was expected. README.md:341 says: write `=`.
  `&&`, `||` and `!` already get such a hint.
- `[enrol_arm_1][a]` with the setting off: "no [event][field] prefixes". The message does not say that a project
  setting turns them on. The one for arithmetic does.
- `[t]='Yaoundé'` is refused with "must contain printable ASCII only". It names neither the character nor the way out
  (compare the choice code). Curly quotes pasted from a word processor give the same message.
- `[field]` in a message is shown as typed, and the guide does not say that a message takes no piping.
- The dialog of a held save lists advisory fields with the compulsory ones, and gives labels without the message of
  the rule.

### ASSERT-8 [Info] [PROVEN] A half-typed date is compared as typed

**State:** left as it is, documented.

With `d1` filled, `[d2]>=[d1]` shows "OK" while "31-12" stands in the box and an error while "3" does. The guide
documents it. `@UVWINDOW` shows no verdict for a half-typed date, which is calmer to type under.

## Known before, seen again, not counted

- A datetime against a date, against text without a date check, or to the minute against to the second is refused, and
  the rule is off for everybody. Only people with design rights see the banner with the errors of every form. Others
  see the error under the field, on the form that holds it.
- Since 2.7.0 two dates are compared at the part both hold, and `by day` or another unit names the part.
