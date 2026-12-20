# Fixed @UV tags

Checked with the module's own parser (Universal REDCap Validation Toolkit 2.6.2, bundled engine), with
"Enable arithmetic in conditions" **off** and "event and instance references" **off**.

Paste each tag into the field's Action Tags / Field Annotation box in place of the old one. Keep any other text
or tags (`@HIDDEN`, notes and so on) already in that box.

---

## 1. visit2_date

**Was:**

```text
@UVWINDOW={"anchor":"[visit1_date]","min":28,"max":42}
```

**Module's error:** unknown @UVWINDOW option(s): anchor, min, max. The valid keys are `from` and `window`.

**Fixed:**

```text
@UVWINDOW={"from":"[visit1_date]","window":[28,42],"blockSave":"confirm"}
```

- **What it checks:** visit 2 falls 28 to 42 days after visit 1, both ends included.
- **What the person entering data sees:** a date outside the window shows the allowed dates (for a visit 1 on
  2026-01-01: 2026-01-29 to 2026-02-12), and REDCap asks them to confirm before saving.
- **Strictness:** `confirm` (ask before saving). The old tag set none, so I chose `confirm`. Change it to `"off"`
  for a message only, or `"hard"` to block the save.
- **Limits:** while visit1_date is blank the rule does nothing. visit1_date must be in the same event as
  visit2_date. If it is in another event, this needs event and instance references turned on.
- **Checks run:** uv_lint: OK. uv_expect: 7/7 (day 28 and day 42 pass, day 27 is early, day 43 is late, a blank
  date on either side does nothing).

---

## 2. consent_sig

**Was:**

```text
@UVREQUIRED={"when":"[consent]==1 && [age]>=18"}
```

**Module's error:** the "when" condition uses "&&", so write "and" instead. `==` is not allowed either. Use `=`.

**Fixed:**

```text
@UVREQUIRED={"when":"[consent]='1' and [age]>=18","blockSave":"confirm"}
```

- **What it checks:** the signature is required when consent is "1" (yes) and age is 18 or over.
- **What the person entering data sees:** if the field is left blank in that case, a "required" message appears
  and REDCap asks them to confirm before saving.
- **Strictness:** `confirm`. The old tag set none, so I chose `confirm`. Use `"hard"` to block the save.
- **Limits:** if age is blank, the condition has no answer and the signature is not required. Add `@UVREQUIRED`
  to `age` if it must always be filled in. Do not also tick REDCap's own Required box on consent_sig.
- **Checks run:** uv_lint: OK. uv_expect: 5/5 (blank with consent=1 and age=18 is missing. Under 18, no consent,
  or blank age is not required. Signed is OK).

---

## 3. lab_id

**Was:**

```text
@UVALIDATE={'algorithm':'luhn','blockSave':'block'}
```

**Module's error:** @UVALIDATE JSON does not parse. Use double quotes around keys and string values. Also,
`"block"` is not a valid `blockSave` value. The valid values are `off`, `confirm` and `hard`.

**Fixed:**

```text
@UVALIDATE={"algorithm":"luhn","blockSave":"hard"}
```

- **What it checks:** the lab ID's last digit is a correct Luhn check digit.
- **What the person entering data sees:** an ID with a typo (a wrong or swapped digit) is flagged, and the form
  will not save until it is corrected.
- **Strictness:** `hard`. The old tag said "block", so I read it as "block the save".
- **Limits:** the block works in the browser only. Imports through the API or the Data Import Tool are not
  stopped. The post-save audit logs them, and the module's Validation scan finds them.
- **Checks run:** uv_lint: OK. uv_expect: 3/3 plus one extra (79927398713 is valid. 79927398723, one digit
  wrong, is refused. 79927398731, two digits swapped, is refused. Blank is left alone). All test IDs were made up.

---

## 4. bmi

**Was:**

```text
@UVASSERT={"assert":"[bmi] = [weight]/([height]*[height])"}
```

**Module's error:** the "assert" condition uses arithmetic (+ - * / or abs), which is off for this project.

This rule cannot be written as it stands. The module has no way to check a formula while arithmetic in
conditions is off, and there is no other syntax that does the same thing. Here are the two supported options.

**Option A (recommended): make bmi a REDCap calculated field.** REDCap's own calculated fields do arithmetic
whatever the module setting is, so BMI is always correct and nobody types it. This changes the field type, so
you have to do it yourself in the Online Designer. It is not an annotation change. Calculation, with height in
metres as in your formula:

```text
round([weight]/([height]*[height]),1)
```

If height is in centimetres, use `round([weight]/(([height]/100)*([height]/100)),1)` instead.

**Option B: keep bmi as a typed field and check that it is plausible:**

```text
@UVRANGE={"soft":[16,40],"hard":[10,80],"hardBlock":"confirm","unit":"kg/m2"}
```

- **What it checks:** a BMI outside 16 to 40 is unusual, and one outside 10 to 80 (or not a number) is
  implausible. It does **not** check that BMI matches weight and height.
- **What the person entering data sees:** a note with the limits, and REDCap asks them to confirm before saving.
- **Strictness:** `confirm` for both levels (the module default for the usual range, and my choice for the
  plausible range). Change `"hardBlock"` to `"hard"` to block an implausible value.
- **Limits:** the limits are adult placeholders. Adjust them to your population, for example if you enrol
  children. If you also follow Option A, you can keep this tag on the calculated field. It will then show notes
  and log findings, but a calculated field never blocks a save.
- **Checks run:** uv_lint: OK. uv_expect: 9/9 (22.5, 16 and 40 pass. 15.9 and 45 are unusual. 9 and 81 are
  implausible. Blank is left alone. "22,5" is not a number).
