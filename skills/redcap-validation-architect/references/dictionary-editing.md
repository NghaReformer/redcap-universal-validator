# Editing a REDCap data dictionary

## Contents

- The rule
- How to edit safely
- Choosing tags for a whole dictionary
- Report back

The skill may write validation tags into a data dictionary CSV. It works on the fields that already exist and changes
nothing else.

## The rule

1. **Only the Field Annotation column, only of existing fields.** Never add, remove, rename or reorder fields, rows or
   columns. Never change a label, type, choice list, validation, branching logic or any other cell, even to "fix" it.
   If another cell looks wrong, say so in your report and leave it.
2. **New fields only with consent.** When a rule truly needs a field that does not exist (a reason field for
   `@UVJUSTIFY`, the first-entry field for `@UVCONFIRM`, a field for `@UVEXISTS` `return` or a `@UVRANGE` z-score), do
   not create it. Propose it and wait:

   > To let staff save an out-of-range weight with a reason, `@UVJUSTIFY` needs a reason field on the same form.
   > I suggest adding `weight_reason` (form `vitals`, Notes, label "Reason the weight is outside the usual range"),
   > placed right after `weight`. Should I add it?

   Add it only after the person says yes, and only the fields they agreed to.
3. **Prove it.** Keep the original file untouched and run:

   ```
   php scripts/uv_lint_dictionary.php [--arith] [--refs] edited.csv --compare original.csv [--allow-new-fields weight_reason]
   ```

   It fails if any cell other than Field Annotation changed, a field was added that is not in `--allow-new-fields`,
   a field was removed or moved, a column changed, or a REDCap action tag already in an annotation (`@HIDDEN`,
   `@READONLY`) went missing. It also lints every tag against the dictionary: field names, field types, checkbox
   codes, choice codes. Add `--module-version X.Y.Z` with the version on the person's server.
4. **Show the changes and wait.** The `--compare` run ends with CHANGES, every changed annotation before and after.
   Show that list to the person and wait for their approval before you write the final file or hand it over.
5. **Saved records.** If the project already has records, tell the person to run the Validation scan for the new
   rules before turning them on. `--compare` lists them in three groups: NOW HOLDS A SAVE (`hard`: a saved record that
   breaks the rule cannot be saved again until it is fixed), NOW ASKS ON SAVE (`confirm`: the person is asked on every
   save of such a record) and NOW LOCKS SAVED VALUES (`@UVWRITEONCE`).
6. **Rules that read another form** are listed under ADVISORY. They never hold the save, and people without rights to
   that form get no answer unless the fields are under the project setting "Shared reference fields". Tell the person
   which fields to add there.
7. **No upload without express authorisation.** Hand back the CSV. The person loads it, ideally into a development
   project first. Upload it to a REDCap project yourself (API, token, browser) only when they have expressly
   authorised that upload to that project. A token lying in a file or the environment is not authorisation.
8. **No real data.** Work from the dictionary only. Never read or export records; make up every test value.

## How to edit safely

- Use a CSV library (Python `csv`, PHP `fgetcsv`/`fputcsv`), never string concatenation. REDCap exports UTF-8,
  sometimes with a byte-order mark; keep it as it was. Inside a quoted cell every `"` is doubled.
- Find the columns by header: `Variable / Field Name`, `Form Name`, `Field Type`,
  `Choices, Calculations, OR Slider Labels`, `Text Validation Type OR Show Slider Number`, `Field Annotation` (REDCap's
  API metadata export uses `field_name`, `form_name`, `field_type`, `select_choices_or_calculations`,
  `text_validation_type_or_show_slider_number`, `field_annotation`).
- Append to the existing annotation; keep other action tags (`@HIDDEN`, `@READONLY`, `@DEFAULT=...`, `@CALCTEXT`) and
  notes. Separate with a space or a new line. If a field already has a `@UV` tag of the same kind, change it only if
  asked; otherwise add a branch with a different `when`, or report the overlap.
- Write the file with the same columns, order, quoting style and line endings. Compare before you hand over.

## Choosing tags for a whole dictionary

Go field by field and ask what must be true of its value, using the field's type, validation, label and choices:

| Field looks like | Usually |
| --- | --- |
| A participant, specimen or lab ID | `@UVALIDATE` (check character or pattern) + `@UVUNIQUE` where it is created, `@UVEXISTS` where it refers back |
| An end, discharge, result or follow-up date | `@UVWINDOW` from the start or enrolment date, or `"notFuture":true` |
| A date of birth, consent date, collection date | `@UVWINDOW={"notFuture":true}`; consent before enrolment with `@UVASSERT` or `@UVWINDOW` |
| A measurement (weight, height, Hb, BP, temperature) | `@UVRANGE` with soft and hard limits; `@UVDELTA` against the previous visit |
| A child's weight or length with sex and date of birth on the form | `@UVRANGE` with a WHO `reference` |
| A field marked Required (`required_field` = `y`) | `@UVREQUIRED={"blockSave":"hard"}`: REDCap's flag only warns. Branching already hides it when it does not apply. |
| A field only relevant when another answer is given, not marked Required | `@UVREQUIRED` with `when` |
| A number with "not known" codes (999, 777) | `@UVRANGE` with a `when` that skips the codes (`choosing-a-tag.md`) |
| A time in its own field beside a date | `@UVASSERT` on the time, `when` the dates are equal (`choosing-a-tag.md`) |
| Choices that depend on an earlier answer (region, site) | `@UVCHOICES` per branch |
| A value that must never change after entry (randomisation arm, consent version) | `@UVWRITEONCE` |
| A phone or ID typed twice | `@UVCONFIRM` on the second field |
| An enrolment or sampling number | `@UVCOUNTER` |

### Reading the dictionary for rules

A dictionary holds more rules than its text validation shows. Read every field for these patterns, whatever the
field of study:

- **List every yes/no that another field can contradict.** Before writing rules, go through each yes/no and
  eligibility answer and name the measured or recorded value that decides it (an x-ray read, a score, a count, a
  date). Each pair is a consistency check: `@UVASSERT` on the yes/no with the value in `assert`. Keep the list in
  your notes so no pair is dropped.
- **A label that states a threshold is a rule.** "Score of 0.3 or more", "temperature above 37.5", "aged 18 or
  older", "household income below the poverty line": when the form also records the measured value, tie the answer
  to it with `@UVASSERT` (`"assert":"[score]>=0.3","when":"[eligible_score]='1'"`, and the reverse for No when the
  label defines both).
- **Branching logic lists dependencies.** A field shown only when another answer is given tells you the two are
  related. Ask whether the values must also agree (a test marked done needs a sample collected; a positive answer
  needs its detail), and write that check, even when the other field is on another form.
- **A field hidden by branching must be blank.** When branching hides a field but a saved value can remain, check it:
  `@UVASSERT={"assert":"[detail]=''","when":"[gate]<>'1'","blockSave":"confirm"}`.
- **"Invalid", "error" or "not done" codes usually mean a repeat or a reason.** When the form has a "repeated?" or
  "reason" field beside a result, tie them together.
- **Numbered siblings come in order.** Sample 1 and sample 2, visit 1 and visit 2, attempt 1 and attempt 2: the later
  date is on or after the earlier one, and their IDs differ.
- **Anchor each date to the nearest earlier event**, not the first one: result after test, test after receipt,
  receipt after collection, collection after consent. A chain of near anchors catches more than "every date after
  consent".
- **Two questions are not opposites** unless their labels say the same thing. An exclusion may cover more cases than
  the inclusion it seems to mirror. Compare the labels word for word before writing `[excl_3]<>[incl_4]`.
- **Checkbox options are not exclusive** unless the label says so ("None of the above", "Select one only").
- **Check facts, not assumptions about people or places.** What is normal differs between countries, age groups and
  settings. A rule such as "a child does no paid work" or "no electricity means no appliances" is a judgement for the
  team. Leave it out, or ask.
- **When a rule cannot be placed where it belongs**, place it on the other side. A check that would have to read
  another repeating instance (with references off) can often sit on the field that instance compares against.
- **Limits you made up are never `hard`.** Without the protocol's numbers, write `confirm` soft limits, list them as
  questions, and check that they accept every value the field legitimately holds, such as 0 on a negative or absent
  result.
- **Lock IDs with a way to correct them.** A bare `@UVWRITEONCE` on a participant ID locks a typo for everyone. Use
  `@UVWRITEONCE={"roles":["Data manager"]}` and ask which role corrects IDs.
- **A placeholder is not a format.** `@CHARLIMIT` or `@PLACEHOLDER='xxxxxxxxxx'` gives a length, not the ID's
  structure or check character. A made-up pattern refuses every real ID. Ask for the format.
- **Classify every rule by data quality dimension** and report the coverage per form
  (`data-quality-dimensions.md`).

Do not tag a field just because a tag exists: say which fields you left alone and why. Limits and windows must come
from the protocol or the person; when you do not know them, ask, or write the tag with the numbers marked as
placeholders in your report.

## Report back

List each field you tagged with the tag and one line on what it checks, the lint result for the whole file (including
`--compare`), any new field you propose (not added), and any field you skipped because the rule needs information you
do not have.
