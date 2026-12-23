# Field annotations: pooled specimen IDs and weight-for-age

Universal REDCap Validation Toolkit 2.8.0. Both annotations work with the two project settings off (*Enable arithmetic in conditions* and *event and instance references*).

Paste each block into the field's **Action Tags / Field Annotation** box, or into the `field_annotation` cell of the data dictionary. If the field already has text there (for example `@READONLY` or a note), keep it and add these tags after it, separated by a space.

---

## `pool_ids` (Notes box)

```text
@UVALIDATE={"type":"pooled","algorithm":"3736","pattern":"ST[0-9]-[0-9]{5}[0-9A-Z]","idLengths":[10],"expectedIds":4,"blockSave":"hard","note":"Pool specimen IDs"} @UVREQUIRED={"blockSave":"hard"}
```

**What it checks.** It reads the IDs in the box and checks each one against `ST` + one digit + `-` + five digits + an ISO 7064 Mod 37,36 check character. The save is held if any ID fails its check character, if any text does not match the format, if an ID appears twice, or if there are not exactly 4 IDs. A blank box is held too.

**What the lab tech sees.** A message under the field naming the problem (wrong check character, unreadable text, duplicate, or wrong count). The form will not save until it is fixed.

**Details**
- Lower case is accepted (`st1-003590` reads as `ST1-003590`).
- The IDs can be separated by spaces, commas, semicolons, tabs or new lines, so it does not matter whether the scanner adds Enter or Tab after each code.
- The dash is part of each ID, so `idLengths` is 10. An ID scanned without its dash (`ST1003590`) is rejected.
- `@UVREQUIRED` blocks a blank box. Without it, an empty field would pass, because zero IDs gives the pooled rule nothing to check.

**Tests run** (IDs made with `uv_make_id.php 3736`, no real specimens)

| Value | Result |
| --- | --- |
| `ST1-003590 ST2-10442S ST3-20001J ST1-00412P` | valid, 4 IDs |
| the same, separated by commas | valid |
| the same, in lower case | valid |
| `ST0-55555P ST9-00001W ST3-20001J ST1-00412P` (site digits 0 and 9) | valid |
| `... ST2-10443S ...` (one digit wrong) | refused: check character |
| only 3 IDs | refused: count |
| 5 IDs | refused: count |
| `ST1-003590` twice | refused: duplicate |
| `ST1-0412P` (a digit missing) | refused: junk, count |
| `SX1-003590 ...` (wrong prefix) | refused: junk, count |
| `ST1003590 ...` (no dash) | refused: junk, count |
| blank | `@UVREQUIRED`: missing (held) |

`uv_lint`: OK. `uv_expect`: 12/12 expectations met.

---

## `weight_kg`

```text
@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"softBlock":"off","hard":[-5,5],"hardBlock":"hard","return":{"z":"[wfa_z]"}} @UVJUSTIFY={"reason":"[weight_reason]"}
```

**What it checks.** It works out the weight-for-age z-score (WHO 2006, birth to 5 years) from `sex`, the age in days between `dob` and `visit_date`, and the weight, and writes it into `wfa_z`.
- If z is outside -2 to 2: an amber note only. The save goes ahead and there is no question.
- If z is outside -5 to 5, or the weight is not a number or is 0 or below: the save is held until the weight is corrected or a reason is written in `weight_reason`.

**What staff see.** The z-score fills in under the form as they type. Beyond 5 SD they see a red message and a note under the weight asking them to fix the value or give a reason in the field labelled for `weight_reason`. Once a reason is written, the save goes through. If the weight is later changed to a different out-of-range value, the old reason no longer counts and a new one is needed.

**Tests run** (a made-up child born 2025-01-15, weighed 2026-01-15)

| Weight, sex | Result |
| --- | --- |
| 9.6 kg, boy | ok, z -0.04 |
| 9.6 kg, girl | ok, z 0.57 |
| 7.0 kg, boy | soft-low, z -2.90 (note only) |
| 4.0 kg, boy | hard-low, z -6.59 (held until a reason is given) |
| 96 kg, boy (a slip for 9.6) | hard-high, z 63.86 (held) |
| `abc` | not a number (held) |
| sex blank | not checked |
| dob blank | not checked |
| child aged 7 years | not checked (outside the WHO 0 to 5 year table) |

`uv_lint`: OK. `uv_expect`: 9/9 expectations met.

**What the other fields need** (the module checks these when it reads the dictionary; I could not check them without it)
- `sex`: a radio or dropdown with `1, Male | 2, Female`.
- `dob` and `visit_date`: date fields on the same form.
- `wfa_z`: a **Text** field on the same form, with no validation, number validation, or `number_2dp`. It must keep `@READONLY` (or `@HIDDEN`), or the rule is refused. No `@CALCTEXT`, `@SETVALUE` or `@DEFAULT` on it. Leave its annotation as it is.
- `weight_reason`: a Text, Notes, dropdown or radio field on the **same form** as `weight_kg`, that staff fill in themselves. It must not be `@READONLY`, `@HIDDEN`, or have `@DEFAULT`/`@CALCTEXT`, or the module refuses it.
- `weight_kg` itself: a number field (for example `number_1dp`).

---

## Optional additions (not applied, only if you want them)

1. **Catch a slip when the date of birth is blank.** Without a dob there is no z-score, so 96 kg would pass. Adding `"plausible":[0.5,30]` to the `@UVRANGE` holds any weight outside 0.5 to 30 kg whenever no z-score can be worked out (tested: 96 kg with dob blank gives plausible-high; it has no effect once there is a z-score):

   ```text
   @UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"softBlock":"off","hard":[-5,5],"hardBlock":"hard","plausible":[0.5,30],"return":{"z":"[wfa_z]"}} @UVJUSTIFY={"reason":"[weight_reason]"}
   ```

2. **Make sure the z-score can be worked out.** Put `@UVREQUIRED={"blockSave":"hard"}` on `sex`, `dob` and `visit_date`, and `@UVWINDOW={"from":"[dob]","window":[0,5],"unit":"years","notFuture":true}` on `visit_date`, so a child outside 0 to 5 years is flagged rather than silently not checked.
