# Fixed Universal Validation Toolkit tags

Project constraint: arithmetic in conditions is off, so no condition below uses `+ - * /`.
Before pasting, retype every quote mark in REDCap: text copied from email often carries curly
quotes (“ ” ‘ ’), and the module's JSON parser rejects them even when they look right.

---

## 1. visit2_date

```
@UVWINDOW={"anchor":"[visit1_date]","min":28,"max":42}
```

**What was wrong:** nothing in the structure. It is valid JSON and uses no arithmetic in a condition. The likely cause of the red error is curly quotes from the email, so retype the quotes.

**If it is still red after retyping:** the date gap is worked out by the module, not written as arithmetic, so the arithmetic setting should not block it. If it is still red, check that `visit1_date` exists under exactly that name and is a date-validated text field. If one of the two fields is on a different event, the anchor needs the event prefix, such as `[visit_1_arm_1][visit1_date]`.

---

## 2. consent_sig

```
@UVREQUIRED={"when":"[consent]='1' and [age]>=18"}
```

**What was wrong:** `&&` is JavaScript, not REDCap logic. REDCap logic uses `and` and `or`.
I also quoted the choice code (`'1'`), which is the standard REDCap way to compare a radio or yes/no field.
`[age]>=18` is a comparison, not arithmetic, so it is allowed.

---

## 3. lab_id

```
@UVALIDATE={"algorithm":"luhn","blockSave":true}
```

**What was wrong:**
- Single quotes. JSON needs double quotes around every key and string value, so `{'algorithm':...}` does not parse.
- `"blockSave":"block"`. A key named `blockSave` expects a yes/no value, so I set it to the boolean `true`, with no quotes.

**Choice I made:** if you meant a soft warning that lets the form save, use `"blockSave":false` instead. `true` is the stricter option, which is safer for an ID that must pass a Luhn check.

---

## 4. bmi

```
@UVASSERT={"assert":"[bmi]>=10 and [bmi]<=80"}
```

**What was wrong:** `[bmi] = [weight]/([height]*[height])` uses division and multiplication inside a condition. Arithmetic in conditions is off on this project, so the module rejects it, and the tag can't be kept in that form.

**Choice I made:** I replaced it with a range check that uses only comparisons. It catches impossible values, such as a missing decimal point or height entered in the wrong unit. 10 and 80 are wide adult limits, so adjust them to your protocol.

**To make BMI right in the first place,** don't assert the formula. Compute it with a REDCap **Calculated field**, whose equations are not subject to the module's condition setting:
- height in metres: `round([weight]/([height]^2),1)`
- height in centimetres: `round([weight]/(([height]/100)^2),1)`

With BMI calculated, the range assert above stays as a plausibility guard.
