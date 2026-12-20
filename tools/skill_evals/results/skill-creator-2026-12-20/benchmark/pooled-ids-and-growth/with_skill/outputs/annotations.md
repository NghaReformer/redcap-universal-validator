# Field annotations: pooled specimen IDs and weight-for-age

Built and checked with the Universal REDCap Validation Toolkit's own rule engine, version 2.6.2.
Neither project setting is needed: both annotations work with *Enable arithmetic in conditions* and
*event and instance references* switched off.

Paste each annotation into the field's **Action Tags / Field Annotation** box (Online Designer) or its
`field_annotation` cell (data dictionary). If the box already holds text (for example `@READONLY` or a note),
add these tags after it. Don't replace what's there.

---

## 1. `pool_ids` (Notes field)

```text
@UVREQUIRED={"blockSave":"hard"} @UVALIDATE={"type":"pooled","algorithm":"3736","pattern":"ST[0-9]-[0-9]{5}[0-9A-Z]","idLengths":[10],"expectedIds":4,"blockSave":"hard"}
```

**What it checks:** the field must hold exactly 4 specimen IDs. Each ID must be `ST`, one digit, a dash, 5 digits
and an ISO 7064 Mod 37,36 check character that matches, and no ID may appear twice. If any of these fails, the
save is held.

**What lab techs see:** a message under the field that names the problem: a check character that doesn't match
(a mis-scan or typo), the wrong number of IDs, an ID scanned twice, or text that isn't an ID. The form won't save
until they fix it. A blank field also holds the save.

**How it reads the box:**
- IDs can be separated by spaces, commas or line breaks. Lower-case letters are accepted (`st1-003590` reads as
  `ST1-003590`).
- The dash is part of each ID, so `idLengths` is `[10]`. An ID scanned **without** its dash (`ST1003590`) is
  refused as text that isn't an ID. If any of your labels print without the dash, tell me and I'll change the rule.
- The site digit can be 0 to 9, as you described it. If site 0 doesn't exist, change `ST[0-9]` to `ST[1-9]` and
  `ST0-…` IDs will be refused too.

**Tests run** (made-up IDs from `uv_make_id.php`; all passed):

| Input | Result |
| --- | --- |
| `ST1-003590 ST2-10442S ST3-20001J ST1-00412P` | valid, 4 IDs read |
| same IDs separated by commas or line breaks, or typed in lower case | valid |
| `ST0-12345B ST2-10442S ST3-20001J ST1-00412P` | valid (site 0) |
| `ST1-003590 ST2-10443S ST3-20001J ST1-00412P` (one typo) | refused: check character |
| 3 IDs | refused: count |
| 5 IDs | refused: count |
| `ST1-003590` scanned twice among the 4 | refused: duplicate |
| one ID without its dash, or one starting `XX` | refused: not an ID, count |
| blank | refused: missing |

---

## 2. `weight_kg`

```text
@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"softBlock":"off","hard":[-5,5],"hardBlock":"hard","return":{"z":"[wfa_z]"}} @UVJUSTIFY={"reason":"[weight_reason]"}
```

**What it checks:** it works out the WHO 2006 weight-for-age z-score from `sex` (1 = male, 2 = female), the age
in days between `dob` and `visit_date`, and the weight. Then:
- **z from -2 to 2:** nothing shows.
- **z outside -2 to 2 but within -5 to 5:** an amber warning under the field. The save goes through without a
  question (`"softBlock":"off"`).
- **z outside -5 to 5:** the save is held. Once staff write a reason in `weight_reason`, it saves.
- The z-score is written into `wfa_z` every time.

Both limits include their end points: a z of exactly -5.00 is a warning, not a block.

**What staff see:** for an extreme weight, a message under the weight asking them to fix the value or say why it's
right in `weight_reason`. The save message names `weight_reason` as the way through. The reason covers only the
weight they saved it with. If they later change the weight to another extreme value, the save is held again until
they change the reason.

**Tests run** (made-up child born 2025-01-15, weighed 2026-01-15, so 12 months old; all passed):

| Weight (kg) | Sex | z-score | Result |
| --- | --- | --- | --- |
| 9.6 | male | -0.04 | ok |
| 9.6 | female | 0.57 | ok |
| 7.7 | male | -2.05 | warning |
| 12.0 | male | 2.01 | warning |
| 5.3 | male | -5.00 | warning (on the limit) |
| 5.2 | male | -5.12 | held until a reason is written |
| 16 | male | 4.96 | warning |
| 16.5 | male | 5.33 | held until a reason is written |
| 96 (typo for 9.6) | male | 63.86 | held until a reason is written |
| 0 | male | none | held (not a positive weight) |
| 9.6 | blank or not 1/2 | none | not checked |
| 15 | male, 6 years old | none | not checked (WHO table covers birth to 5 years) |

### What `weight_kg` needs from the other fields

- `wfa_z`: on the same form as `weight_kg`, left read-only (`@READONLY`), so staff can't type over the score.
  Don't put `@CALCTEXT` or another value-setting tag on it.
- `weight_reason`: I assumed this field already exists. It must be a **Text or Notes** field (or a dropdown/radio
  of allowed reasons) on the **same form** as `weight_kg`. It must not be read-only or hidden (`@READONLY`,
  `@HIDDEN`, `@HIDDEN-FORM`, `@HIDDEN-SURVEY`), must not carry `@DEFAULT` or another tag that fills it in, and must
  not be hidden by branching logic when the weight is extreme. The module refuses the tag if any of these is broken,
  and shows the error under the field. If `weight_reason` doesn't exist yet, it needs adding: a Notes field
  labelled "Reason the weight is outside the usual range", on the weight form.
- `weight_kg` itself should keep REDCap's **number** validation. A reason in `weight_reason` lets *any* value through
  the hard limit, including 0 or text, so REDCap's own number check is what stops those.
- If `weight_kg` is on a different form from `sex`, `dob` and `visit_date`, those values are read when the page
  opens. On a survey, or for a user without rights to that form, the check is put off. In that case nothing is
  checked on the page, and the post-save audit and Validation scan report problems later.

---

## Optional extras (not added; suggested)

The z-score is only worked out when `sex`, `dob` and `visit_date` are all filled in and the child is under 5. With
any of them blank, the weight isn't checked at all. These three tags close that gap. You didn't ask for them, so
they only ask "Save anyway?" and never hold the save (`confirm`). All three pass lint and their tests.

| Field | Annotation | What it does |
| --- | --- | --- |
| `sex` | `@UVREQUIRED={"blockSave":"confirm"}` | Asks before saving with sex blank |
| `dob` | `@UVWINDOW={"notFuture":true,"blockSave":"confirm"}` | Asks before saving a birth date in the future |
| `visit_date` | `@UVWINDOW={"from":"[dob]","window":[0,5],"unit":"years","notFuture":true,"blockSave":"confirm"}` | Asks if the visit is before birth, after the 5th birthday, or in the future |

If you use REDCap's own Required flag on any of these, don't add `@UVREQUIRED` as well.

---

## What these rules can't stop

- **Blocking works in the browser only.** API writes and the Data Import Tool are not stopped. The module's post-save
  audit logs any breach, and the **Validation scan** finds it later. If imports or an API feed write `pool_ids` or
  `weight_kg`, run the scan after each load.
- **Saved records.** If the project already has records, run the Validation scan for `pool_ids` and `weight_kg`
  **before** adding these tags. Any saved record that breaks a rule (a pool with 3 IDs, an extreme weight with no
  reason) will be held the next time someone saves its form.
- The check character catches typos and most mis-scans. It doesn't prove the specimen exists or belongs to this
  pool.

## Reproduce the checks

From the skill folder:

```text
php scripts/uv_lint.php --module-version 2.6.2 '<annotation>'
php scripts/uv_expect.php -f <outputs>/cases.txt      # 32 expectations, 0 misses
```
