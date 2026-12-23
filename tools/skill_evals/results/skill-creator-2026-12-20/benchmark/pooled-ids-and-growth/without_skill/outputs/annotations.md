# Field annotations: pooled TB testing study

Fields covered: `pool_ids`, `weight_kg`, `wfa_z`, `weight_reason` (with `sex`, `dob`, `visit_date` as inputs).

> **Check the tag syntax first.** I wrote these without the Universal REDCap Validation Toolkit documentation to hand, so the `@UV-...` tag names and parameter spellings below are my best guess at the module's conventions. The **rules** are exact: each tag block has a plain-language spec underneath it, and `pool_ids` has a reference implementation and test vectors. If a tag name differs in your module version, keep the rule and change the spelling. Test on a development copy of the project before you move anything to production.

---

## 1. `pool_ids` (Notes box)

### Annotation

```
@UV-NORMALIZE="trim"
@UV-SPLIT="[\s,;]+"
@UV-COUNT-EXACT=4
@UV-ITEM-REGEX="^ST[0-9]-[0-9]{5}[0-9A-Z]$"
@UV-ITEM-CHECKDIGIT="ISO7064_MOD37_36" @UV-CHECKDIGIT-IGNORE="-"
@UV-ITEM-UNIQUE
@UV-SEVERITY="hard"
@UV-MESSAGE="Pool must contain exactly 4 different specimen IDs like ST1-003590. Rescan any ID flagged as wrong."
```

### Rules (these are what must hold, whatever the syntax)

| # | Rule | Severity |
|---|------|----------|
| P0 | If the box is empty, skip these checks. Make the field **Required** in the Online Designer so an empty box is still flagged. | n/a |
| P1 | Split the text on any run of spaces, tabs, line breaks, commas or semicolons. Ignore leading and trailing blanks, so a scanner that adds Enter after each ID still works. | n/a |
| P2 | There must be **exactly 4** IDs. | Block save |
| P3 | Each ID must match `^ST[0-9]-[0-9]{5}[0-9A-Z]$`: `ST`, one digit, a dash, five digits, one check character. Capitals only. A lowercase `st` is rejected rather than silently fixed, so the stored value is always what was validated. | Block save |
| P4 | The check character must equal the ISO 7064 **Mod 37,36** (hybrid) check over the 8 characters **before** it, **with the dash removed**. For `ST1-003590` that is `ST100359`, which gives `0`. | Block save |
| P5 | No ID may appear twice in the same pool. A duplicate means fewer than 4 distinct specimens. | Block save |
| P6 | The error message names each bad ID, so the tech knows which tube to rescan. | n/a |

**Which characters are checked.** I tested the possible conventions against your four example IDs. Only "ST + site digit + 5 digits, dash removed" makes all four valid. Checking the digits alone, or leaving out `ST`, makes all four invalid. So P4 uses that convention. If your label printer uses a different input string, P4 must change to match it.

### Reference implementation (for checking the module's output)

```js
const A = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ";
function mod3736Check(body) {            // e.g. "ST100359" (no dash, no check char)
  let p = 36;
  for (const ch of body) {
    let s = (p + A.indexOf(ch)) % 36;
    if (s === 0) s = 36;
    p = (s * 2) % 37;
  }
  return A[(37 - p) % 36];
}
function validatePoolIds(raw) {
  const ids = (raw || "").trim().split(/[\s,;]+/).filter(Boolean);
  const errors = [];
  if (ids.length !== 4) errors.push(`Found ${ids.length} specimen ID(s); a pool must have exactly 4.`);
  const seen = new Set();
  for (const id of ids) {
    if (!/^ST[0-9]-[0-9]{5}[0-9A-Z]$/.test(id)) { errors.push(`${id}: wrong format (expected e.g. ST1-003590).`); continue; }
    const body = id.slice(0, 3) + id.slice(4, 9);
    if (mod3736Check(body) !== id[9]) errors.push(`${id}: check character is wrong - rescan or retype.`);
    if (seen.has(id)) errors.push(`${id}: appears more than once in this pool.`);
    seen.add(id);
  }
  return errors;   // empty array = OK to save
}
```

### Test vectors (results from running the code above)

| Input | Expected |
|-------|----------|
| `ST1-003590 ST2-10442S ST3-20001J ST1-00412P` (your example) | Saves |
| Same four IDs, one per line, with a trailing line break | Saves |
| `ST1-003591 ST2-10442S ST3-20001J ST1-00412P` (wrong check character) | Blocked: ST1-003591 check character |
| `ST1-005390 ...` (two digits swapped) | Blocked: check character |
| Only the first 3 IDs | Blocked: found 3 |
| The 4 IDs plus `ST4-555550` | Blocked: found 5 |
| `ST1-003590 ST1-003590 ST3-20001J ST1-00412P` | Blocked: duplicate |
| `st1-003590 ...` (lowercase) | Blocked: format |
| `ST1003590 ...` (dash missing) | Blocked: format |
| `ST1-003590ST2-10442S ST3-20001J ST1-00412P` (two scans run together) | Blocked: found 3, plus a format error |

More valid IDs you can use for testing: `ST4-555550`, `ST9-00001W`, `ST0-12345B`.

**Optional, not built in.** A specimen should usually belong to only one pool across the whole project. That needs a check across records, through a Data Quality rule or the module's cross-record feature if it has one. I didn't add it, so tell me if you want it.

---

## 2. `wfa_z` (weight-for-age z-score, read-only)

### Annotation

```
@READONLY
@UV-WHO-ZSCORE(indicator="wfa", measure=[weight_kg], sex=[sex], male="1", female="2", dob=[dob], date=[visit_date], age_unit="days", method="restricted", decimals=2)
```

Field type: Text box, validation **Number**. Leave it empty in the design: the module fills it.

### Rules

| # | Rule |
|---|------|
| Z1 | Age in days = `datediff([dob], [visit_date], "d")`, in whole completed days. |
| Z2 | Compute the score only when `weight_kg`, `sex` (1 or 2), `dob` and `visit_date` are all present, and age is **0 to 1856 days**, the range of the WHO weight-for-age table, which is under 5 years. Otherwise leave `wfa_z` **empty**. Never set it to 0. |
| Z3 | Use the WHO Child Growth Standards 2006 weight-for-age **expanded (daily) LMS tables**, boys for `sex=1` and girls for `sex=2`, looked up by age in days. |
| Z4 | z = ((weight / M)^L − 1) / (L × S). |
| Z5 | WHO "restricted" adjustment beyond ±3 (as in WHO Anthro / igrowup). Let SD3pos, SD2pos, SD3neg and SD2neg be the weights at z = +3, +2, −3 and −2, where SDk = M × (1 + L·S·k)^(1/L). If z > 3: z = 3 + (weight − SD3pos) / (SD3pos − SD2pos). If z < −3: z = −3 + (weight − SD3neg) / (SD2neg − SD3neg). This matters here because the ±5 block lies in this region. |
| Z6 | Round to 2 decimals for storage. Compare against the limits using the rounded value, so what staff see is what was checked. |
| Z7 | Recompute when any of the four inputs changes, including a correction to `dob` or `visit_date`. |

**LMS coefficients.** I did **not** type them from memory, because one wrong coefficient gives wrong z-scores for a whole age band without any error. Load them from the official WHO file (weight-for-age, boys and girls, expanded tables by day). If the module ships those tables, confirm its version and spot-check it against WHO Anthro for a few children.

**If the module has no WHO z-score function:** plain REDCap `@CALCTEXT` can't do a 1,857-row lookup in practice. The fallback would be to compute `wfa_z` outside REDCap (for example in the export pipeline) and use only Data Quality rules for it. In that case the save-time blocking below can't be enforced, so tell me and I'll redesign it.

---

## 3. `weight_kg`

### Annotation

```
@UV-RANGE-HARD(min=0.5, max=40, when="[wfa_z] = ''", message="Weight must be between 0.5 and 40 kg. Check the value and units (kg, not g or lb).")
@UV-WARN(if="[wfa_z] <> '' and ([wfa_z] < -2 or [wfa_z] > 2)", message="Weight-for-age z-score is [wfa_z] (outside -2 to 2). Please re-weigh or confirm the value.")
@UV-BLOCK(if="[wfa_z] <> '' and ([wfa_z] < -5 or [wfa_z] > 5) and length(trim([weight_reason])) < 5", message="Weight-for-age z-score is [wfa_z] (outside -5 to 5). This is very unlikely. Re-check weight, date of birth, visit date and sex. If the weight is correct, explain why in 'Reason for extreme weight' before saving.")
@UV-WARN(if="[weight_kg] <> '' and [wfa_z] = '' and ([sex] = '' or [dob] = '' or [visit_date] = '')", message="Weight-for-age z-score can't be computed because sex, date of birth or visit date is missing. Fill them in so the weight can be checked.")
@UV-WARN(if="[weight_kg] <> '' and [dob] <> '' and [visit_date] <> '' and datediff([dob],[visit_date],'d') > 1856", message="This child is 5 years or older on the visit date, so the weight-for-age check does not apply. Check date of birth and visit date.")
@UV-BLOCK(if="[dob] <> '' and [visit_date] <> '' and datediff([dob],[visit_date],'d',true) < 0", message="Visit date is before date of birth. Correct one of them.")
```

Field type: Text box, validation **Number (1 decimal place)**, units shown as "kg" in the field note.

### Rules

| # | Rule | Severity |
|---|------|----------|
| W1 | z below −2 or above 2 | **Warning**: the save goes ahead after confirming |
| W2 | z below −5 or above 5 **and** `weight_reason` is blank (fewer than 5 non-space characters) | **Block save** |
| W3 | z below −5 or above 5 **with** a reason given | Saves. The W1 warning still shows. |
| W4 | z can't be computed (missing sex, dob or visit date, or age over 1856 days): absolute range 0.5 to 40 kg | **Block** outside the range, **warning** explaining why there is no z-score |
| W5 | `visit_date` earlier than `dob` | **Block save** |

Exactly ±2 and ±5 count as inside the range. Only values strictly beyond them trigger W1 and W2.

Why W4 exists: without it, a weight entered before `dob` or `sex` would skip every check. The 0.5 to 40 kg range is only a check for impossible values or wrong units. Adjust it if your population needs that.

---

## 4. `weight_reason` (new Notes field, place directly after `weight_kg`)

```
Label: Reason for extreme weight (required if z-score is below -5 or above 5)
Branching logic: [wfa_z] <> '' and ([wfa_z] < -5 or [wfa_z] > 5)
@UV-MINLENGTH(5)
```

- With branching, the box appears only when it is needed. REDCap will offer to clear the reason if a corrected weight brings z back inside ±5. That is the intended behaviour: the reason no longer applies.
- "5 non-space characters" stops a "." or "ok" from unlocking the save. Make the minimum longer if you want fuller explanations.
- Train staff to write what they checked, for example "re-weighed twice, 3.1 kg; DOB confirmed from health card; severe wasting, referred."

---

## 5. Test plan for the growth fields (run on a dev copy)

1. Enter a typical weight for a 12-month-old of each sex. Expect `wfa_z` between −2 and 2, and no message.
2. Lower the weight until `wfa_z` is just under −2. Expect the warning, and the save goes ahead.
3. Lower it until `wfa_z` is under −5. Expect the save to be blocked and the reason box to appear. Type "ok" and it is still blocked. Type a real reason and it saves.
4. Correct the weight back to normal. Expect the reason box to hide and REDCap to offer to clear it.
5. Clear `dob`. Expect `wfa_z` to be empty and the "can't be computed" warning. A weight of 60 is blocked by the absolute range.
6. Set `visit_date` before `dob`. Expect the save to be blocked.
7. Set the age to 1,857 days or more. Expect `wfa_z` to be empty and the "5 years or older" warning.
8. Compare 5 to 10 real records against WHO Anthro. The z-scores should agree to ±0.01.
