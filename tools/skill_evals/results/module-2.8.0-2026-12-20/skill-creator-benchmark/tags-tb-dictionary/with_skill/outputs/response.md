I've added the Universal Validator rules to your dictionary. The tagged copy is saved as `study_dictionary_tagged.csv` next to the original, and the original is unchanged. Please treat the copy as a draft until you've approved the changes listed below. I haven't uploaded anything to REDCap.

```
Dictionary progress:
- [x] 1. Module version 2.8.0 (matches the skill), arithmetic off, references off; strictness not stated, so "confirm" everywhere (see below)
- [x] 2. Copied the original CSV; edited only the copy's Field Annotation cells
- [x] 3. Linted and tested every new tag (uv_lint 6/6 OK; uv_expect 36/36)
- [x] 4. No new fields needed
- [x] 5. uv_lint_dictionary --compare --module-version 2.8.0: 0 problems
- [ ] 6. Your approval of the changes below
- [ ] 7. You load the CSV, into a development project first
```

## One choice I made for you: how strict each rule is

You didn't say whether each rule should only warn, ask before saving, or block the save, so I set every rule to **confirm**. With confirm, REDCap shows the problem and asks "save anyway?". This includes the study ID rules, even though you wrote "must be unique".

For `study_id` I'd recommend **hard** instead, which holds the save until the ID is fixed. A wrong check character or a duplicate ID should never be saved. To switch, change `"blockSave":"confirm"` to `"blockSave":"hard"` in both study_id tags. Tell me and I'll do it. The same goes for the weight hard limits (`"hardBlock":"hard"`).

## The changes to approve

Only these five Field Annotation cells changed. All five were empty before.

**study_id** (screening): TB + 5 digits + ISO 7064 Mod 37,36 check character, unique across the project
```
@UVALIDATE={"algorithm":"3736","pattern":"TB[0-9]{5}[0-9A-Z]","blockSave":"confirm"} @UVUNIQUE={"blockSave":"confirm","message":"This study ID is already registered to another participant."}
```
- Format is checked first: `TB`, five digits, one check character from 0-9/A-Z. Then the check character itself.
- Staff see whether it's a format error or a wrong check character. Lower-case input is accepted (`tb12345l` passes).
- The duplicate check looks at every other record in the project and names the message above.
- Tested with made-up IDs: TB12345L and TB00001M pass. TB12346L (one digit wrong) and TB12345K (wrong check character) fail. TB1234L, XB12345L and TB12345 fail as format errors.

**enrol_date** (enrolment): on the screening day or up to 14 days after
```
@UVWINDOW={"from":"[screen_date]","window":[0,14],"blockSave":"confirm","message":"Enrolment must be on the screening day or up to 14 days after it."}
```
- I read "within 14 days of screening" as day 0 to day 14 inclusive, with enrolment never before screening.
- Tested from a screening date of 2026-03-01: 03-01 and 03-15 pass. 03-16 is late and 02-28 is early. A blank screening date checks nothing.

**weight_kg** (enrolment): usual 40-120 kg, plausible 25-250 kg
```
@UVRANGE={"soft":[40,120],"hard":[25,250],"softBlock":"confirm","hardBlock":"confirm","unit":"kg"}
```
- 40 to 120 passes silently.
- From 25 to 39.9, or 120.1 to 250, the rule flags an unusual weight. Below 25 or above 250 it flags an implausible one, such as 650 typed for 65.0.
- Both limits are inclusive.

**fu_date** (followup): week 8 visit, day 49 to 63 after enrolment
```
@UVWINDOW={"from":"[enrol_date]","window":[49,63],"blockSave":"confirm","message":"The week 8 follow-up visit is due 49 to 63 days after enrolment."}
```
- Tested from an enrolment date of 2026-03-01: 04-19 (day 49) and 05-03 (day 63) pass. 04-18 is early and 05-04 is late.

**fu_weight_kg** (followup): no more than 15% either way from the baseline `weight_kg`
```
@UVDELTA={"vs":"[weight_kg]","maxPct":15,"unit":"kg","blockSave":"confirm"}
```
- From a baseline of 60 kg, 51 to 69 kg passes. 69.1 is flagged as a rise and 50.9 as a fall.
- The note tells staff the change in kg and %.
- Because references are off, this compares against the `weight_kg` field directly. That works because your project has no events.

## What these rules can and can't stop

- **Rules that compare against another form only warn.**
  - `enrol_date` reads `screen_date` from the screening form, `fu_date` reads `enrol_date`, and `fu_weight_kg` reads `weight_kg`. Each of these anchors is on a different form.
  - So these three rules show their message when staff enter the date or weight, but never hold or confirm the save, whatever `blockSave` says. Only the study_id and weight_kg rules can actually stop a save.
  - Someone without view rights to the anchor's form won't see the check live. Adding `screen_date`, `enrol_date` and `weight_kg` under the project setting **Shared reference fields** fixes that. The post-save audit and the Validation scan check these rules either way.
- **Blanks pass.** A blank screening date, enrolment date or baseline weight switches the dependent check off. None of these rules makes a field required. If those dates and weights must always be filled, I can add `@UVREQUIRED` to them.
- **Browser only.** Even with `hard`, the module checks entry on REDCap forms only. Data loaded through the API or the Data Import Tool isn't stopped. The post-save audit logs any violation, and the module's Validation scan finds it later.
- **Existing records.** If the project already holds data, run the Validation scan for these rules before switching them on. A saved record that breaks a rule will raise the prompt the next time someone saves that form.

## Not added (tell me if you want them)

- The same 25-250 / 40-120 range on `fu_weight_kg`. You only gave the range for baseline weight.
- `@UVREQUIRED` on study_id once `eligible` = Yes, and on the dates and baseline weight.
- `"notFuture":true` on the three dates.

## Checks run

- `uv_lint` with 2.8.0, arithmetic off, references off: 6 of 6 tags OK.
- `uv_expect`: 36 of 36 cases as expected. All test IDs were made up with the skill's ID generator, and no participant data was used.
- `uv_lint_dictionary --compare --module-version 2.8.0`: 0 problems. Only these five annotation cells differ from the original, with the same columns, rows, order and quoting.

**Next steps for you:**
1. Approve the changes, or tell me what to adjust (for example study_id to hard).
2. Run the Validation scan if the project already has records.
3. Load the CSV into a development project yourself. I'll only upload it if you expressly authorise that upload to a specific project.
