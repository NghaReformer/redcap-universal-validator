# Release note: the `@UVREQUIRED` findings of 2026-12-12

For `CHANGELOG.md`. Written by the `@UVREQUIRED` session; the coordinating session puts it under a version.

### Fixed

- **`@UVREQUIRED`: a field with nothing to pick no longer holds the save (REQUIRED-1).** An SQL field whose query found
  no row, or a list or radio buttons whose every choice is used up (`@MAXCHOICE`) or hidden (`@HIDECHOICE`), held a
  `"blockSave":"hard"` form for ever. The notice stands and the save goes through. The audit still logs the blank.
- **`@UVREQUIRED`: `@HIDDEN` inside REDCap's `@IF(...)` counts only when its condition picks it (REQUIRED-2).**
  `@IF([role]='2', @HIDDEN, '')` took the field out of the save audit and the scan on every record. The condition is now
  read as branching logic is. One the module cannot read is logged as a rule problem.
- **`@UVREQUIRED`: the rich text editor (REQUIRED-5).** With `@RICHTEXT` the page reads the editor, which fills its field
  only at the save. Markup that shows nothing (`<p>&nbsp;</p>`) is a blank on the page, in the audit and in the scan.
- **A blank slider holds the save (REQUIRED-15)**, for every tag. REDCap 17 switches a slider on at the first press, and
  the module took one nobody had touched for a read-only field.
- **`@UVREQUIRED`: large forms (REQUIRED-6).** A click on a condition many required fields share, a save and the start of
  the form read every row first and write after. Before, the browser worked out the styles of the form again for every
  field: 501 times for one click with 500 fields, now once. The names of the page are read once when the form opens and once
  at a save, for every tag. In Chromium one click went from 97 to 44 ms with 500 fields; with 2,000, a save with every field
  blank went from 1.1 seconds to 33 ms and the start of the form from 2.2 seconds to 89 ms.
- **`@UVREQUIRED`: an embedded field (`{field}` in a label) shows its notice when the form opens (REQUIRED-17).** It came
  with the first change on the form.
- **`@UVREQUIRED`: screen readers.** The buttons of a radio, yes/no or true/false field name the notice (REQUIRED-9). A
  notice that did not change is not written again, so it is not read out again (REQUIRED-10). A cleared notice leaves no
  text behind.
- **The save message names the fields in the order of the form (REQUIRED-11)**, for every tag. It followed the order of
  the rules.
- **The name of a field in the save message (REQUIRED-13, REQUIRED-16)**, for every tag. A label longer than 80 characters
  ends in "…" where it is cut, and REDCap's own "* must provide value" is left out.
- **`@UVREQUIRED` beside `@UVCOUNTER` shows no notice (REQUIRED-14).** The module writes that number at the save.

### Changed

- **`@UVREQUIRED=` and `@UVREQUIRED=""` are a configuration error (REQUIRED-12).** They were read as the tag alone, so a
  condition that was deleted left a field required on every record.

### Deploy

- `UniversalValidator.php`, `php/AnnotationRules.php`, `js/engine.js` and `js/engine.min.js` go together.
- A field that has `@UVREQUIRED=` or `@UVREQUIRED=""` today is always required. After this version it shows a
  configuration error and is not checked until the tag is corrected. To keep the rule, write `@UVREQUIRED` alone.
- A blank field with `@HIDDEN` inside `@IF(...)`, and a blank rich text field that holds only markup, can appear in the
  audit log and in the next scan for the first time.

### Tests

- New in CI: `tests/rights_required_js.cjs`, `rights_required_php.php` (also with `UV_RIGHTS=lists`),
  `rights_required_config_php.php`, `rights_required_settings_php.php`, `rights_required_events_php.php` and
  `rights_required_shared_php.php`.
- Run by hand: `tests/rights_required_browser.py` (a real Chromium) and `tests/rights_required_perf.php`.
