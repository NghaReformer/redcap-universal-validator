# @UVDELTA: release note for the fixes of the tag test of 2026-12-12

Branch `fix/delta-findings`, from main 2c3f5e7 (2.12.0).

## Added

- **A note after the save for `@UVDELTA` (DELTA-5).** A comparison with another form, event or instance never holds
  the save, so a person barred from that form never heard the result. After a form save the next page now names the
  field once: "this value rose by more than allowed since the earlier value it is compared with", "fell", "is not a
  number" or "is too long to be compared". It is told only to a person who may read the field and the `vs` field, as
  for `@UVUNIQUE` (UNIQUE-2). There is no note after a survey save or an import, and the project setting "Notice after
  a save" turns it off.

## Fixed

- **On a long record the check after the save found nothing (DELTA-1, Medium).** With 20 tagged fields and 1,000
  instances, most of them blank, the audit spent the record's whole evaluation budget choosing which other entries to
  re-check, before it judged the entry just saved, and logged "Extended audit incomplete". The entry just saved is now
  judged first. The search for later entries that read it looks forward once per field instead of walking back from
  each later entry, and a later entry whose tagged fields are all blank is not re-checked (a blank finds nothing). The
  same save now takes 0.3 s instead of 3.7 s and finds all 20 rises.
- **Text on the entry a rule compares with was never reported (DELTA-3, Medium).** "about 70" typed in a field with no
  validation at the first visit was flagged on the page, but the audit and the scan skipped that entry because it is
  the one the rule compares with. The audit and the scan now report it as `not-a-number` (or `too-long`), as the page
  does.
- **A blank field had a note for a person barred from the earlier value's form (DELTA-5).** The page said the change
  would be checked after the save under an empty field. A blank field now has no note, as for everyone else.
- **A survey told the value of a field `@HIDDEN-SURVEY` hides (DELTA-6).** When the `vs` field is on the survey page
  and an action tag hides it from respondents (`@HIDDEN-SURVEY`, `@HIDDEN`, also under `@IF` when unsure), the note
  now says only "This value rose by more than allowed." (or fell) and the limit, never the earlier value or the size
  of the change.
- **Numbers past 10^70 on the event and instance path (DELTA-7).** The earlier value was read through the number
  reader that judges such numbers as 10^70, so `1e80` after `1e80` was reported as a rise. The earlier value of a
  `vs` is now read with every digit.
- **A `message` of spaces showed a red cross with no words (DELTA-8).** It now counts as no message: the module's
  own sentence is shown.
- **Small points (DELTA-10).** A percent of exactly .x5 is rounded up (0.3 from 1.6 now reads 18.8%, as 3 from 16
  does). A tag with curly quotes is refused with advice that names them. "Unknown event reference" quotes the
  reference with its field, `[v9_arm_1][weight]`.

Fixed before this branch, in main:

- DELTA-2 (Medium, the same tag on two forms was not re-checked): 2.7.0, CHOICES-4.
- DELTA-4 (rights that cannot be read): 2.7.4. Such a page now carries no rule of the module, so there is no false
  sentence.
- DELTA-9 (a classic project told a barred person whether the "when" on another form holds): 2.8.0, ASSERT-2.
- A form with 2,000 tagged fields took about 2 s to start (DELTA-10): the names of the page are read once while the
  rules bind (REQUIRED-6). With the browser's `querySelectorAll` the engine starts 2,000 fields in 89 ms on the test
  stand-in, and asks `getElementsByName` 0 times.

## Changed

- `php/modes.json`: the delta mode has `"blankInert": true` and a page hook `pageDelta`. Its `deltaVs` operand has
  `"exact": true`. A new client key `deltaVsHidden` goes to a survey page.
- New `ModeRegistry::blankInert($type)`. A refKeys entry may carry `"exact": true` (an operand only).
- `AddressResolver::walkReads` asks a new `walkReadsAhead` first, with shared reference values only.
- `TemporalIntegration::auditTemporalRules` judges the saved entries, then the rest.
- A `@UVDELTA` finding carries `reads` (the `vs` fields) for the note after the save. The after-save notice has four
  new texts under `delta`.
- The refusal of a tag whose JSON does not parse names curly quotes when the tag has them (all tags).

## Deploy

- No schema change and no data step.
- People will now see a note after a form save for a `@UVDELTA` finding of the save. Projects that do not want it can
  tick "Notice after a save — do not show it".
- A project that kept text in a no-validation field at the first visit (or at a named compared event) will see
  `not-a-number` findings for those entries in the next scan.

## Not fixed, written down

- `"blockSave":"hard"` with `previous-event` or `previous-instance` never holds a save. The README and the guide say
  so; the module has no channel for a warning on a rule it accepts, and adding one is a feature of its own. The
  person still sees the red note, which says the value is re-checked after the save.
- Deleting an event or an instance runs no save hook in REDCap, so the visits that compared with it are re-checked by
  the scan only. The README now says so.

## Tests

- New: `tests/rights_delta_php.php` (292 checks, P1 to P20), `tests/rights_delta_defects_php.php` (32 checks, one or
  more per defect; each fails without its fix), `tests/rights_delta_js.cjs` (127 checks) with
  `tests/rights_delta_pages.php`, `tests/rights_delta_defects_js.cjs` (5 checks) with `tests/rights_delta_tags.php`,
  the exact oracle `tests/rights_delta_oracle.py` with `tests/rights_delta_fuzz.php` and `.cjs`, and the random
  history model `tests/rights_delta_model.py` with `tests/rights_delta_driver.php` and `.cjs`. All in
  `.github/workflows/parity.yml` and `tests/README.md`.
- By hand: `tests/rights_delta_bench.php` (server time) and `tests/rights_delta_in_docker.php` (a suite run from a copy
  of the tree inside a container, PHP 7.4 and 8.4).
- `tests/delta_mutations.py`: 17 new mutations, one or more per fix (322 in all).
- `tests/registry_php.php`: the client key `deltaVsHidden`.
- `tests/delta_module_php.php`: `walkReads` on four instances, by the walk back and by the look ahead, with the same
  answers (509 checks).
