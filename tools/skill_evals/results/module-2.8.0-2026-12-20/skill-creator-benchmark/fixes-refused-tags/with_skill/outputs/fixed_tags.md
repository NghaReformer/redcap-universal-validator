# Fixed @UV tags

Module version: 2.8.0 (matches the skill). Project settings assumed: arithmetic in conditions **off**, event and
instance references **off**. Every tag below was checked with the module's own parser (`uv_lint.php
--module-version 2.8.0`) and run against made-up test values (`uv_expect.php`).

Paste each tag into the field's Action Tags / Field Annotation box. Keep any other text or tags already there.

---

## 1. visit2_date

```text
@UVWINDOW={"from":"[visit1_date]","window":[28,42],"blockSave":"confirm"}
```

- **What was wrong:** `@UVWINDOW` has no `anchor`, `min` or `max` keys. The module said: *unknown @UVWINDOW
  option(s): anchor, min, max — valid: from, window, ...* The anchor date goes in `from`, and the span goes in
  `"window":[earliest, latest]`.
- **What it checks:** visit 2 is 28 to 42 days after visit 1, both ends included.
- **What staff see:** a red message naming the allowed dates (for example 29-01-2026 to 12-02-2026) and a
  "save anyway?" question at Save.
- **Needs:** `visit2_date` is a Text field with date validation, and `visit1_date` is on the same event. If visit 1 is
  blank, the rule does nothing.
- **Strictness:** the old tag set none, so I used `confirm` (ask before saving). Change it to `"off"` for a message
  only, or `"hard"` to hold the save.
- **Checks run:** uv_lint OK; uv_expect 7/7 (day 27 early, day 28 ok, day 42 ok, day 43 late, before visit 1 early,
  blank visit 1 inert).

---

## 2. consent_sig

```text
@UVREQUIRED={"when":"[consent]='1' and [age]>='18'","blockSave":"confirm"}
```

- **What was wrong:** conditions don't take `&&` or `==`. The module said: *the "when" condition uses "&&" — write
  "and" instead.* `==` becomes `=`, and the values are written as quoted literals (`'1'`, `'18'`).
- **What it checks:** `consent_sig` must be filled in when consent is Yes (code `1`) and age is 18 or over.
- **What staff see:** a "required" notice under the field and a "save anyway?" question at Save.
- **Assumption:** "Yes" is saved as `1` in `[consent]` (the usual Yes/No coding). If your consent field uses another
  code, change `'1'` to that code.
- **Important:** `@UVREQUIRED` works on Text, Notes, dropdown, radio, yes/no, true/false, SQL and slider fields. It
  does **not** work on a **signature** or **file upload** field: there it is a configuration error and nothing is
  required. If `consent_sig` is a signature field, use REDCap's own Required flag on it, with branching logic
  `[consent]='1' and [age]>=18` so it is only asked (and only required) for consenting adults. Or put this tag on a
  text field that goes with the signature, such as the signature date.
- **Note:** while age is blank the rule does nothing.
- **Strictness:** the old tag set none, so I used `confirm`. Change to `"off"` or `"hard"` if you prefer.
- **Checks run:** uv_lint OK; uv_expect 6/6 (adult with consent and blank: missing; age 18 exactly: missing; age 17,
  no consent, or blank age: not applicable; filled in: ok).

---

## 3. lab_id

```text
@UVALIDATE={"algorithm":"luhn","blockSave":"hard"}
```

- **What was wrong:** two things. The JSON used single quotes, which REDCap cannot read (*@UVALIDATE JSON does not
  parse ... use double quotes around keys and string values*). And `"block"` is not a `blockSave` value: it takes
  `off`, `confirm` or `hard`. The old tag clearly meant to block, so I used `hard`.
- **What it checks:** the ID's last digit is a correct Luhn (mod 10) check digit, so most typos and swapped digits are
  caught.
- **What staff see:** a red message, and the form will not save in the browser until the ID is fixed.
- **Needs:** `lab_id` is a Text or Notes field.
- **Notes:** a blank ID passes; add `@UVREQUIRED` too if every record must have one. The block applies to the data
  entry form only. API and Data Import Tool writes are not stopped; the module logs them and the Validation scan
  finds them.
- **Checks run:** uv_lint OK; uv_expect 5/5 (two valid Luhn IDs accepted, the same IDs with one digit changed refused
  for a bad check digit, blank passes).

---

## 4. bmi

```text
@UVRANGE={"soft":[16,35],"hard":[10,60],"hardBlock":"confirm","unit":"kg/m2","message":"Check the BMI against the weight and height."}
```

- **What was wrong:** the old tag recalculates BMI with `/` and `*`. That needs *Enable arithmetic in conditions*,
  which is off on this project, so the module refuses it. The module cannot check the formula with that setting off.
- **What this does instead:** the nearest check that works with arithmetic off. It flags a BMI outside plausible
  limits, which is what a wrong height or weight unit usually produces.
  - 16 to 35: no message.
  - Under 16 or over 35: amber "unusual" note, and a "save anyway?" question at Save.
  - Under 10, over 60, or not a number: red "implausible" note, and also a "save anyway?" question (I set
    `hardBlock` to `confirm` because nothing said to block).
- **Better option for the formula:** make `bmi` a REDCap **calculated field** so it can't be typed wrong, for example
  `[weight]/([height]*[height])` with height in metres (use `[weight]/(([height]/100)*([height]/100))` if height is in
  cm). This same `@UVRANGE` tag works on a calculated field too; there it shows the note but never holds the save.
- **Note:** the 16 to 35 "usual" range may flag many participants in TB or nutrition studies. Lower the first number
  if that is normal in your population.
- **Checks run:** uv_lint OK (the old formula version is still refused with arithmetic off, as expected); uv_expect
  8/8 (22.5 and 16 ok; 15.2 and 41 unusual; 9.8 and 225 implausible; text not a number; blank).

---

## Before you switch these on

- **Saved records:** `lab_id` (hard) and the three `confirm` rules can now stop or question a save. If the project
  already has records, run the module's **Validation scan** for these fields first. A saved record that breaks a rule
  will be stopped or questioned the next time someone saves its form.
- **Test first:** try them in a development or test copy of the project before production.
- **Why the red errors appeared:** they were the module refusing each tag (wrong keys, `&&`, single-quoted JSON and an
  invalid `"block"` value, and arithmetic with the setting off). The tags above all pass the module's own parser.
