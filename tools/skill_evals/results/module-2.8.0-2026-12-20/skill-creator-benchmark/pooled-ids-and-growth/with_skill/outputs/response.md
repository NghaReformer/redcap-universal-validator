The annotations for both fields are in **annotations.md**. I checked both with the module's own parser (no errors) and ran test values through them: all 21 expected results came out right.

## `pool_ids`

```text
@UVALIDATE={"type":"pooled","algorithm":"3736","pattern":"ST[0-9]-[0-9]{5}[0-9A-Z]","idLengths":[10],"expectedIds":4,"blockSave":"hard","note":"Pool specimen IDs"} @UVREQUIRED={"blockSave":"hard"}
```

The save is blocked if any ID has the wrong Mod 37,36 check character, doesn't match `ST` + digit + `-` + 5 digits + check character, or appears twice, or if there aren't exactly 4 IDs. IDs can be separated by spaces, commas or new lines, and lower case is fine. All four of your example IDs pass.

I added `@UVREQUIRED` because a pooled rule treats a blank box as valid, and a blank box doesn't have 4 IDs. If the form is sometimes saved before the pool is scanned, tell me when the field applies and I'll add a `when`.

## `weight_kg`

```text
@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"softBlock":"off","hard":[-5,5],"hardBlock":"hard","return":{"z":"[wfa_z]"}} @UVJUSTIFY={"reason":"[weight_reason]"}
```

This works out the WHO 2006 weight-for-age z-score from sex, the age between `dob` and `visit_date`, and the weight, then writes it to `wfa_z`. If z is outside ±2, staff get a note only. If z is outside ±5 (for example 96 typed for 9.6), the save is blocked until the weight is fixed or a reason is written in `weight_reason`. A test boy aged 12 months gave z -0.04 at 9.6 kg, -2.90 at 7.0 kg (note) and -6.59 at 4.0 kg (blocked).

**Choices I made:**
- I took "warn" to mean a note with no "Save anyway?" question (`softBlock` off). In a clinic with many malnourished children, a question at -2 would come up on almost every visit.
- I kept your -5 lower limit. WHO's own cut-off for an implausible weight-for-age is -6, so very wasted children between -6 and -5 will need a reason before the save goes through.

**Check these fields before you load it**, because the module will refuse the rule otherwise:
- `wfa_z` must be a Text field on the same form, keep its `@READONLY`, and have no validation, number validation or `number_2dp`.
- `weight_reason` must be on the same form, be filled in by staff, and not be read-only, hidden or defaulted.
- `sex` must store 1 for male and 2 for female.

**What isn't checked:** if sex or dob is blank, or the child is 5 or older, there's no z-score, so nothing is checked. annotations.md has two optional fixes, both tested:
- a `plausible` 0.5–30 kg range that catches a slip when dob is blank
- required and age-window rules for `sex`, `dob` and `visit_date`

## Before you go live

- **The blocks only work in the browser.** API writes and Data Import Tool imports are not stopped. The module's post-save audit logs any violations, and the Validation scan finds them. Imports also don't fill in `wfa_z`.
- **Existing records:** if the project already has records, run the module's Validation scan for these two fields first. Any saved record that breaks a rule will be blocked the next time someone saves that form.
- **Module version:** I wrote these for version 2.8.0. Please confirm your server's module folder is `universal_validator_v2.8.0`. They work with both project settings (arithmetic, event/instance references) turned off.
- **Test first:** paste the tags into a development copy of the project before production. I haven't uploaded or changed anything in REDCap.
