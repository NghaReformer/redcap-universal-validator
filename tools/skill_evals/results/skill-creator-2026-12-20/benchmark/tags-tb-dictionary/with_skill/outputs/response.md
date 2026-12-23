I've added the Universal Validator rules to your TB cohort dictionary and saved the edited copy as `study_dictionary_tagged.csv`, next to the original. I changed only the Field Annotation cell of 5 existing fields. I added no fields and changed no other cell, and the original file is untouched. Every tag was checked with the module's own 2.6.2 parser, with arithmetic and event/instance references both off. Nothing has been uploaded to REDCap.

```
Dictionary progress:
- [x] 1. Module version 2.6.2 (matches the skill), arithmetic off, references off; strictness not given, so "confirm" (see below)
- [x] 2. Original kept; edited only the copy's Field Annotation cells
- [x] 3. Lint and test every new tag: uv_lint OK on all 6 rules; uv_expect 35/35
- [x] 4. No new fields needed
- [x] 5. uv_lint_dictionary --compare --module-version 2.6.2: 0 problems, only Field Annotation changed
- [ ] 6. Your approval of the changes below
- [ ] 7. You load the CSV (into a development project first)
```

## What I added

**study_id** (screening)
```
@UVALIDATE={"algorithm":"3736","pattern":"TB[0-9]{5}[0-9A-Z]","blockSave":"confirm","note":"Study ID"} @UVUNIQUE={"blockSave":"confirm","message":"This Study ID is already used by another record."}
```
The ID must be `TB` plus 5 digits plus a valid ISO 7064 Mod 37,36 check character, and no other record may already use it. If either check fails, staff see a note and are asked to confirm before the form saves. Tests: `TB001232` and `TB45678K` (made-up test IDs) are valid, and lower case `tb45678k` is accepted. A one-digit typo (`TB001242`) is refused on its check character. `TB00123` (no check character), `XB001232`, `TB0012321` and `TB-001232` (with a dash) are refused as the wrong format.

**enrol_date** (enrolment)
```
@UVWINDOW={"from":"[screen_date]","window":[0,14],"blockSave":"confirm"}
```
Enrolment must be on the screening day or up to 14 days after it, both ends included. Tests: screened 2026-03-01, then 2026-03-01 and 2026-03-15 pass, 2026-03-16 is late, and 2026-02-28 is early. With no screening date there's nothing to check against.

**weight_kg** (enrolment)
```
@UVRANGE={"soft":[40,120],"hard":[25,250],"unit":"kg","softBlock":"confirm","hardBlock":"confirm"}
```
40 to 120 kg passes silently. 25 to under 40, or over 120 up to 250, gets an "outside the usual range" note. Below 25 or above 250 gets an "implausible" note. Both notes ask for confirmation before saving. Tests: 40, 65 and 120 pass, 39.9 and 120.1 are outside the usual range, 25 and 250 are still plausible, and 24.9 and 250.1 are implausible.

**fu_date** (followup)
```
@UVWINDOW={"from":"[enrol_date]","window":[49,63],"blockSave":"confirm"}
```
The week 8 visit must fall 49 to 63 days after enrolment, both ends included. Tests: enrolled 2026-03-01, then 2026-04-19 (day 49) and 2026-05-03 (day 63) pass, 2026-04-18 is early, and 2026-05-04 is late.

**fu_weight_kg** (followup)
```
@UVDELTA={"vs":"[weight_kg]","maxPct":15,"unit":"kg","blockSave":"confirm"}
```
The follow-up weight may differ from the baseline `weight_kg` by at most 15% either way. The note shows the change in kg and %. Tests: from 60 kg, 51 and 69 pass, while 50.9 is flagged as a drop and 69.1 as a rise. A blank on either side checks nothing.

## Choices I made for you (please confirm or tell me to change them)

1. **Strictness.** You didn't say whether a rule should only warn, ask, or block, so every rule asks for confirmation before saving ("confirm"). For study_id I'd recommend a hard block (`"blockSave":"hard"` on both tags), because "confirm" still lets a mistyped or duplicate ID be saved. Say the word and I'll switch it. On weight_kg, you could also set the usual-range tier to a note only (`"softBlock":"off"`) if asking each time is too much.
2. **Which characters the check covers.** I assumed the check character is calculated over the whole ID including `TB`, which is the module's default. If your ID generator calculates it over the 5 digits only, the rule needs `"source":"digits_only"`. Please check against one real ID on your side. I didn't use any real IDs here.
3. **No dash.** IDs are written without a separator (`TB001232`). If your labels print `TB-00123-2` or similar, I need to change the pattern.
4. **Enrolment window direction.** I read "within 14 days of screening" as 0 to 14 days after screening. Enrolment before screening is refused.
5. **Not added, because you didn't ask:** `@UVREQUIRED` on study_id (a blank ID currently passes both checks), the 25 to 250 kg range on fu_weight_kg, and "not in the future" checks on the dates. I can add any of these.

## What these rules can't do

- **Several of these rules only warn.** enrol_date is compared with screen_date, fu_date with enrol_date, and fu_weight_kg with weight_kg, and in each case the other field is on a different form. The module reads that value when the page opens. It shows the note but never holds the save, and it checks the rule again after saving. Only study_id and weight_kg can actually ask before saving.
- **Longitudinal projects.** If your project is longitudinal and the followup form is in a different event from enrolment, the plain `[enrol_date]` and `[weight_kg]` references won't resolve. The module refuses them on load, and the fix needs event and instance references, which you have off. If all forms are in one event, or the project isn't longitudinal, the rules work as written. Tell me which applies and I'll adjust.
- **The browser is the only enforcement point.** Confirm and block only apply in the data entry form. API writes and the Data Import Tool are not stopped. The module's post-save audit logs those violations, and the Validation scan finds them later.
- **Surveys.** The uniqueness check doesn't run on surveys unless it's turned on (`"surveys":true`). It only matters if study_id is collected by survey.
- **Not testable offline.** I couldn't check the duplicate search against existing records. Please test it in a development project by saving two records with the same ID.

## What's left for you

1. Approve the 5 changes above, or tell me what to change.
2. If the project already has records, run the module's Validation scan for these rules first, so existing records that break them are found before anyone re-saves a form.
3. Load `study_dictionary_tagged.csv` into a development or test copy of the project yourself, check the notes appear as described, and then move it to production. I won't upload it to any REDCap project unless you expressly tell me to, and name the project.
