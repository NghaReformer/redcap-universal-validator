# Editing a REDCap data dictionary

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
5. **Saved records.** Fields listed under NOW HOLDS A SAVE get a rule that can hold a save. If the project already has
   records, tell the person to run the Validation scan for those rules before turning them on.
6. **No upload without express authorisation.** Hand back the CSV. The person loads it, ideally into a development
   project first. Upload it to a REDCap project yourself (API, token, browser) only when they have expressly
   authorised that upload to that project. A token lying in a file or the environment is not authorisation.
7. **No real data.** Work from the dictionary only. Never read or export records; make up every test value.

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
| A field only relevant when another answer is given | `@UVREQUIRED` with `when` |
| Choices that depend on an earlier answer (region, site) | `@UVCHOICES` per branch |
| A value that must never change after entry (randomisation arm, consent version) | `@UVWRITEONCE` |
| A phone or ID typed twice | `@UVCONFIRM` on the second field |
| An enrolment or sampling number | `@UVCOUNTER` |

Do not tag a field just because a tag exists: say which fields you left alone and why. Limits and windows must come
from the protocol or the person; when you do not know them, ask, or write the tag with the numbers marked as
placeholders in your report.

## Report back

List each field you tagged with the tag and one line on what it checks, the lint result for the whole file (including
`--compare`), any new field you propose (not added), and any field you skipped because the rule needs information you
do not have.
