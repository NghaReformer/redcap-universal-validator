# Worked examples

Three small projects, each tagged end to end. Every file is in `examples/`: the dictionary before
(`*_before.csv`), the same dictionary with tags (`*_after.csv`, only Field Annotation changed) and the cases that
prove the behaviour (`*_cases.txt`). Reproduce each with:

```
php scripts/uv_lint_dictionary.php examples/<name>_after.csv --compare examples/<name>_before.csv
php scripts/uv_expect.php -f examples/<name>_cases.txt
```

## 1. TB participant and pooled specimen IDs (`tb_specimen_ids`)

IDs look like `ST1-003590`: `ST`, a site digit, a dash, five digits, and an ISO 7064 Mod 37,36 check character.

| Field | Tag | Why |
| --- | --- | --- |
| `participant_id` | `@UVREQUIRED={"when":"[consent]='1'","blockSave":"hard"} @UVALIDATE={"algorithm":"3736","pattern":"ST[1-9]-[0-9]{5}[0-9A-Z]","blockSave":"hard"} @UVUNIQUE={"blockSave":"hard","message":"This participant ID is already registered."}` | Required once consented; the check character catches typos and mis-scans a pattern cannot; no two records share an ID |
| `collection_date` | `@UVWINDOW={"notFuture":true,"blockSave":"hard"}` | A collection cannot be in the future |
| `specimen_id` | `@UVALIDATE={...same...} @UVEXISTS={"in":"[participant_id]","blockSave":"hard","message":"No participant is registered with this ID."}` | Must be a valid ID that is already registered |
| `pool_members` (Notes) | `@UVALIDATE={"type":"pooled","algorithm":"3736","pattern":"ST[1-9]-[0-9]{5}[0-9A-Z]","idLengths":[10],"expectedIds":4,"blockSave":"hard"}` | Four scanned IDs in one box; each must verify, no junk, exactly four |
| `result_participant_id` | `@UVALIDATE={...same...} @UVEXISTS={"in":"[participant_id]","blockSave":"hard"}` | The lab sheet refers to a real participant |

What the module showed while building it (proved with `uv_expect.php`):

- The pattern runs on the upper-cased value, so `st1-003590` is valid; the pattern itself must be written in capitals.
- The single-ID rule with a dash in the pattern refuses `ST1003590` (no dash) as a format error. If labels are printed
  without the dash, drop it from the pattern.
- In the pooled rule, the dash is part of each member, so `idLengths` counts it: `[10]`, not `[9]`. With the dash
  left out of the pattern, `ST1-003590 ST2-10442S ...` was refused, while the same IDs typed without dashes passed.
  Always test a pooled rule with the exact text a scanner produces.
- Test IDs come from `php scripts/uv_make_id.php 3736 ST1-00359 ST2-10442 ...`, which also prints a typo of each.

## 2. Visit windows (`visit_windows`)

| Field | Tag | Why |
| --- | --- | --- |
| `enrol_date` | `@UVWINDOW={"notFuture":true,"blockSave":"hard"}` | Not in the future |
| `consent_date` | `@UVWINDOW={"from":"[enrol_date]","window":[-28,0],"blockSave":"hard","message":"..."}` | Signed on the enrolment day or up to 28 days before |
| `dob` | `@UVWINDOW={"notFuture":true,"blockSave":"hard"} @UVASSERT={"assert":"[dob]<[enrol_date]","message":"Date of birth must be before enrolment.","blockSave":"hard"}` | Plain date order is an `@UVASSERT`; spans are `@UVWINDOW` |
| `m2_visit_date` | `@UVWINDOW={"from":"[enrol_date]","window":[53,67],"blockSave":"hard"} @UVJUSTIFY={"reason":"[m2_late_reason]","message":"..."}` | 8 weeks plus or minus 7 days; a late visit saves once a reason is written in the existing `m2_late_reason` field |
| `treatment_end` | `@UVWINDOW={"from":"[enrol_date]","window":[0,null],"notFuture":true}` | On or after enrolment, open-ended, not in the future |

Points to remember:

- Window bounds are inclusive and counted in calendar days: from 2026-03-01, day 53 is 2026-04-23 and day 67 is
  2026-05-07. A window of `[-28,0]` from 2026-03-01 starts on 2026-02-01 (February 2026 has 28 days).
- A blank anchor switches the window off (`inert`); `notFuture` still runs without it.
- `@UVJUSTIFY` needed a reason field on the same form. It already existed here; if it had not, the skill would have
  proposed it and waited for a yes before adding it.
- "Today" is the REDCap server's date in the project's time zone; the offline tests give it with `today=`.

## 3. Growth z-scores (`growth_zscores`)

| Field | Tag | Why |
| --- | --- | --- |
| `sex` | `@UVREQUIRED={"blockSave":"hard"}` | The z-score needs it |
| `dob` | `@UVWINDOW={"notFuture":true,"blockSave":"hard"}` | |
| `visit_date` | `@UVWINDOW={"from":"[dob]","window":[0,5],"unit":"years","notFuture":true}` | WHO weight-for-age covers birth to 5 years |
| `weight_kg` (number_1dp) | `@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"hard":[-5,5],"return":{"z":"[wfa_z]"}} @UVJUSTIFY={"reason":"[weight_reason]"}` | Soft note beyond plus or minus 2 SD, hard stop beyond 5 SD (a typo such as 96 for 9.6), the z-score written into `wfa_z` |
| `wfa_z` | already `@READONLY` | The rule owns this field; staff do not type in it |

What the module computed (WHO 2006 tables bundled with the module), for a child born 2025-01-15 and weighed on
2026-01-15: 9.6 kg is z -0.04 for a boy and z 0.57 for a girl; 7.0 kg is z -2.90 (soft-low); 4.0 kg is z -6.59
(hard-low); 96 kg is z 63.86 (hard-high). With sex blank, nothing is evaluated.

- `male` and `female` must match the sex field's own codes (`1, Male | 2, Female` here).
- The `return` target must exist and be on the same form; `@READONLY` stops staff typing over it.
- The growth references, other outputs (`percentile`, bounds), charts and your own reference tables are in
  `tags/uvrange-growth.md`.
