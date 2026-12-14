# @UVRANGE on 2.6.2 (a3209a7): findings

Evidence: scripts in `probe/` beside this file. Short tests: `php tests/rights_range_php.php` and
`node tests/rights_range_js.cjs`; on 2.6.2 they failed for RANGE-1, 3, 4 and 5. Each finding was seen twice, the second
time from a clean start. "examples.md" is `docs/action_tag_validation_examples.md`. Line numbers are those of 2.6.2.

## State on 2026-12-13, branch `fix/range-findings`

| Finding | State |
|---|---|
| RANGE-1 High | Fixed. Seen live on pid 174 with 2.6.2. |
| RANGE-2 Medium | Fixed for all tags by the `@UVALIDATE` session (c6194d1), not yet in this branch |
| RANGE-3 Medium | Fixed in a commit of its own, as the user decided. Seen live on pid 174 with 2.6.2. |
| RANGE-4 Medium | Fixed by the `@UVCHOICES` fixes this branch starts from |
| RANGE-5, 6, 8, 9, 10 | Fixed |
| RANGE-7 Low | Fixed by the `@UVEXISTS` session together with EXISTS-5 (5bda054 on `fix/exists-findings`): one save for all entries |
| RANGE-11 Info | Left: about 0.1 s of server time for a page view with charts |

### RANGE-1 [High] [PROVEN, also live] A survey save does not write the returned values

Affected: P16. Also every reader of the record, who sees empty fields.

Steps:
1. `weight` on the survey form `visit` has `"return":{"z":"[wz]", ...}`. Sex and date of birth are on the form `enrol`.
2. Submit the survey in a browser where a person is signed in to REDCap who has no edit right on `visit`.
   The same happens when REDCap reports the name `[survey respondent]` with no rights row.
3. `wz`, `wlo`, `whi`, `wrng` and `wpct` stay empty. The module log gets "the person who saved may not edit
   the form "visit"".

Expected: "On save: the post-save audit works out the same values from the saved record and writes those that
differ, for a save of a form or a survey" (examples.md:3909-3911). With nobody signed in the values are written.

Actual: nothing is written. When the inputs are on the survey page, the page has filled the fields and the
survey saves them, which hides the defect. With inputs on another form, or on an earlier page of a survey shown
one section per page, only the save can fill them. A field that already held a value keeps the old one.

Cause: `php/LiveLookups.php:884`. `returnsBarred()` asks the form rights of `currentUsername()` and skips this
only when there is no name at all. It does not know that the save is a survey save. `$this->surveySave`
(`php/ReturnedValues.php:203`) already holds that fact.

Failing test: `tests/rights_range_php.php`, the two checks "the survey save writes the returned values (RANGE-1)".

Proposed fix: let `returnsBarred()` return `[]` when the save is a survey save. The respondent may write the
whole form by design.

Live, 2026-12-13 06:39, pid 174, record 1: the survey stored weight 6.6 and the visit date, and nothing else. REDCap's log
names the user `[survey respondent]`, and the module log says "the person who saved may not edit the form "t_other"".
So every survey is affected, whoever is signed in, and the finding is High. The stub gives the rights the way REDCap
17.0.6 does (levels as text from the framework, as a list from `REDCap::getUserRights()`).

### RANGE-2 [Medium] [PROVEN] The first press on Save is lost when the value just typed is flagged

Affected: P1 to P20 with a mouse. The same defect as UNIQUE-1 and EXISTS-10. There the line "checking..." comes for
every value, here the note comes only for a flagged one, so this is rated lower.

Steps:
1. `hb` has `{"soft":[12,17],"hard":[3,25]}`. The Save buttons are below the field.
2. Type 30 (or 11) and, with the cursor still in the field, press Save with the mouse.

Expected: the save is held with the message, or the "Save anyway?" question is asked (examples.md:3115-3118).

Actual: nothing. Pressing the mouse button takes the cursor out of the field, the note appears and pushes the
Save button 39 pixels down. The button is let go over another part of the page, so the browser sends no click.
No save, no message, no question. Also with `"softBlock":"off"`, where the value should be saved at once, and for
"-- Cancel --". Chromium, button held 0 ms and 80 ms: 4 of 4 presses lost. With a value inside the limits, or
without the tag, 4 of 4 arrive. Pressing Save again works.

Cause: the note goes into the page on blur (`js/engine.js:8137`, styles `display:block;margin:4px 0;padding:6px 10px`)
with no room kept for it.

Failing test: `probe/jump.py` (needs a real browser).

Proposed fix: take VALIDATE-4 (commit c6194d1, branch `claude/test-tag-validate-6c9285`). Its note says it keeps the
click for every button, link and radio, whatever tag shows the message. I have not run `jump.py` on it, because no
browser could be started. The fix of the `@UVUNIQUE` session (`QRID_heldWhilePressed()`, read on 2026-12-13) is called
for `@UVUNIQUE` and `@UVEXISTS` only, so it alone does not help `@UVRANGE`.

### RANGE-3 [Medium] [PROVEN, also live] Saving the enrolment form writes returned values into a visit form nobody has opened

Decision of the user, 2026-12-13: the form stays empty until it has data.

Live, 2026-12-13 06:38, pid 174, record 1: one save of `t_main` stored `lo2 = 7.8`, `hi2 = 11.9` and also
`t_other_complete = 0`. The untouched form then shows the red circle of a started form on the record page.

Affected: everyone who may edit both forms (P1, P3 to P9, P11 to P14, P17, P18, P20).

Steps:
1. Classic project. `weight` on `visit` returns `lower` and `upper`. Sex, date of birth and the date of the
   measurement (or the age in days) are on `enrol`.
2. Open a new record, fill in `enrol`, save. Do not open `visit`.

Expected: "A form that has no data yet in that event or instance is filled once it has" (examples.md:3934-3935).

Actual: `wlo` = 7.8, `whi` = 11.9, `wrng` and `wp50` are saved into `visit`. The form now holds data although
nobody opened it, so counts of started forms, exports and "required" checks of that form can change. A form
emptied with "Delete data for this form only" looks the same to the code, so the next save of `enrol` would put the
values back (not run on a live server).

Cause: `php/ReturnedValues.php:474` `returnContext()` takes the event's row as the form's entry. The row exists as
soon as any form of the event has data. The `<form>_complete` value is already read (line 320) and is not used.

Failing test: `tests/rights_range_php.php`, "writes nothing into a visit form never opened (RANGE-3)".

Proposed fix: skip a context whose form has no status and no other value (the rule
`docs/EVENT-INSTANCE-REFERENCES.md` gives under "Scalar references" for an entry).

### RANGE-4 [Medium] [PROVEN] The same tag on two forms: saving the input's form does not check the other form again

Affected: P1 to P20. The same defect as WINDOW-1, DELTA-2, UNIQUE-5, COUNTER-15 and ASSERT-4; this is the proof
for `@UVRANGE`.

Steps:
1. `hb1` on `enrol` and `hb2` on `visit` both have `@UVRANGE={"soft":[13.5,17.5],"when":"[sex]='1'"}`.
   `sex` is on `enrol`.
2. The record holds `hb2` = 12. Change `sex` from 2 to 1 on `enrol` and save.

Expected: "The post-save audit checks it with the saved values" for a `when` on another form (examples.md:4617-4618).
With any other limit in the second tag (17.6), the audit logs `hb2 soft-low`.

Actual: no finding for `hb2`. The same for a growth rule with the same tag on both forms. The Validation scan
finds it.

Cause: equal tags become one rule. `auditPhase()` in `UniversalValidator.php:627-629` leaves out the whole rule as
"already audited" when one of its fields is on the saved form, and the fields on other forms are never added.

Failing test: `tests/rights_range_php.php`, "re-checks the same tag on another form (RANGE-4)"; `probe/merged.py`.

Proposed fix: already written as CHOICES-4 on `fix/choices-findings`. On a copy of that branch (119f6e8) my tests for
RANGE-4 pass, 12 of 12 in `merged.py`. RANGE-1, 3 and 5 still fail there.

### RANGE-5 [Low] [PROVEN] The save message tells the clerk to fix a value that is only unusual

Affected: P1 to P20.

Steps: `hb` = 11 (below the usual range 12 to 17, allowed) and `sbp` = 300 (above the hard limit 250). Save.

Expected: only `sbp` must be corrected; `hb` is asked about (examples.md:3115-3118).

Actual: "Cannot save yet — please fix the flagged field(s): • hb • sbp", and the cursor goes to `hb`, the first in
the list. A clerk is told to change a value that may be right. The question for a soft value alone reads
"Validation FAILED for: • Haemoglobin. Save anyway?". It does not say that the value is only unusual, nor the
value or the limits.

Cause: `js/engine.js:5216-5219`: the alert lists every item in `bad` and focuses `bad[0]`, whatever its
`__qridBlockMode`. The question is at line 5224.

Failing test: `tests/rights_range_js.cjs`.

Proposed fix: in the alert list and focus only the items with `__qridBlockMode === "hard"`. For `@UVRANGE` soft
values ask "Unusual value: Haemoglobin 11 (expected 12 to 17). Save anyway?".

### RANGE-6 [Low] [PROVEN] The returned values can give away the sex and the date of birth, and the documents do not say so

Affected: P5, P6, P11 (edit or read right on the visit form, none on the enrolment form).

The page withholds sex and date of birth from this person, and says so. The saved returned values sit on the form
the person may open. With `"valueAtPercentile:50"` and `"decimals":4` on `who-wfa`, 3,616 of 3,653 pairs of sex and
day of life have a median of their own. With the visit date on the same form that is the date of birth. With two
decimals the median fits 3 pairs (middle value), with one decimal 29.

Expected: examples.md:3743-3749 gives this warning for the log and the scan only. Level 6 (`return`) says nothing.

Cause: documentation. Failing test: none; the numbers come from `probe/leak.py`.

Proposed fix: add the warning to Level 6, with the advice to keep `lower`, `upper` and `range` at one decimal when
the date of birth is an identifier.

### RANGE-7 [Low] [PROVEN] Correcting a date of birth makes one `REDCap::saveData` call per visit

Affected: P1 to P20, records with many visits.

Steps: 200 repeating visits with returned values, sex and date of birth in the enrolment event. Save the enrolment
form: 200 calls of `saveData` in the same request, one per visit. 500 is the top (the audit limit); 600 visits give
500 calls and a notice. The person waits for all of them.

Expected: documented (examples.md:3911, "one save per entry"), so this is a cost and not a difference. The module's
own work is 0.25 s for 200 visits on the stub; the time of 200 real saves was not measured.

Cause: `php/ReturnedValues.php:388-404`. Failing test: `probe/manyvisits.py` shows the count.

Proposed fix: one `saveData` call for all entries, and a second pass one by one only when REDCap reports an error.

### RANGE-8 [Low] [PROVEN] A table with more than 4 columns makes the page wider than a phone

Affected: P16 and staff on a phone.

At 375 pixels the chart and the default table fit. A table of this visit with 7 columns makes the page 531 pixels
wide (462 on a survey with the label above the field), a table of reference values with 6 columns 524 (455). The
whole page then scrolls sideways, also the fields. `show.table.columns` accepts 16 columns.

Cause: `js/engine.js`, `QRID_growthTable()`: the table has no scrolling box round it. Failing test:
`probe/phone.py`.

Proposed fix: put the table in a `div` with `overflow-x:auto` and a tab stop.

### RANGE-9 [Low] [PROVEN] The chart's heading cannot be read on a dark survey theme

Affected: P16 in projects with a dark survey theme.

The title and the legend are `#212121` on whatever the page has behind them. On `#1e1e1e` the contrast is 1.04 to 1
(needed 4.5), the source line 2.69. The drawing itself has a white ground and stays readable.

Cause: `js/engine.js`, `QRID_growthChart()`, the styles of `heading`, `sub` and `legend`. Failing test:
`probe/chart.py` (screenshot `chart_dark.png`).

Proposed fix: give the heading box the same white background as the drawing.

### RANGE-10 [Info] [PROVEN] Two configuration messages read badly

- `a "age" "dob" field in another event or instance needs event and instance references`: two articles and two names.
  Better: `"dob" in "age" names a field in another event …`.
- Two tags with fixed limits and no `when`: "covered by 2 rules with no "when" condition and the same "reference"".
  There is no `reference` in either tag.

Affected: designers (P1, P3, P4). Evidence: `probe/xref.py`, `config_fuzz.py`.

### RANGE-11 [Info] [PROVEN] A page with charts still builds the curves again on every view

This is RNG-6 of the 2026-11-13 review, still there: one page view with 4 charts takes 105 ms on the server, with 50
charts 106 ms, against 22 ms for 50 growth rules without charts. See `perf.csv`.
