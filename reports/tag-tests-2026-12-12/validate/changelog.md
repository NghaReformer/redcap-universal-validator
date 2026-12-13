# Release note: `@UVALIDATE` (branch `fix/validate-findings`)

Fixes the findings of the 2026-12-12 test. Entries marked "all tags" are in code that other tags share. VALIDATE-2 is in the note of `fix/choices-findings`, which holds the same fix.

### Added

- No new setting. The page has a new sentence about a condition read from another form (VALIDATE-8 below) and a scroll box for a long rack of IDs (VALIDATE-15 below).

### Fixed


- **A mistyped ID in a pooled box could pass as other, valid IDs (VALIDATE-1).** With the default lengths (8 to 14) the reader joined a wrong ID with its neighbours, across the commas, and cut the text into other IDs that passed their check: about 3 in 1,000 boxes of two IDs and 11 in 1,000 boxes of twelve, with one wrong character each, read "all verified", on the page and in the save audit. Commas, semicolons, tabs, line breaks, spaces and `|` now keep IDs apart, and none of 6,000 such boxes passes. An ID written in groups (`FC1 0589 C`) is still read as one. IDs that run together with nothing between them still need their exact length (`idLengths`).
- **`@UVALIDATE,`, `@UVALIDATE;`, `(@UVALIDATE)` and `<b>@UVALIDATE</b>` hold the tag (VALIDATE-3, all tags).** They made no rule and no error. A no-break space beside a tag counts as a space, and a value written without `=`, such as `@UVCONFIRM([phone])` or `@UVCONFIRM:[phone]` (CONFIRM-13), is a configuration error.
- **The first click on Save is no longer lost when a message appears at that moment (VALIDATE-4, all tags).** Leaving the box made the message appear, the button moved down between the press and the release, and the browser made no click: the form was neither saved nor held. The press now counts, also on a link, a checkbox, a radio button or the calendar picture of a date box. Dragging the pointer off the button still cancels it.
- "FORMAT error at character N" names the first character that no reading of the pattern takes. With a part of variable length, such as `[A-Z]{2,3}T[0-9]{4}`, it named a correct one (VALIDATE-5).
- Patterns such as `[\d\s]{3}` and `A[0-9]\$` were refused as an empty class and as a missing end (VALIDATE-6).
- A survey respondent sees plain words: no position, no pattern, no check character (VALIDATE-7). The guide said so already.
- **A rule whose condition reads another form says that it does not hold the save (VALIDATE-8, REQUIRED-8, CONFIRM-7, all tags).** Such a rule never holds a save, whatever its `blockSave` says, but only `@UVASSERT`, `@UVWINDOW`, `@UVRANGE` and `@UVDELTA` said so. The message of a failing `@UVALIDATE`, `@UVREQUIRED`, `@UVUNIQUE`, `@UVCHOICES`, `@UVEXISTS` or `@UVCONFIRM` rule now names the field, says when it was read, and says that the save goes through. A person who may not open the other form reads "a value on another form"; the field name is no longer sent to them in the list of fields read. A survey respondent gets no such sentence.
- `"algorithm":""` was an error on the page and a Mod 37,36 check on the server (VALIDATE-9).
- `null` and doubled settings inside an `alternates` entry were accepted without a word, in the tag and in the Configure dialog (VALIDATE-10).
- The guard against slow patterns could be passed by putting the pattern in a group: `(?:…)-` hid a pattern that took 3.2 seconds for one check of 511 letters (VALIDATE-11).
- `@CHARLIMIT` was not read in an annotation with two apostrophes, as in "Patient's ID @CHARLIMIT=6 isn't long" (VALIDATE-12).
- A pattern over 512 characters is refused for its length, not for "catastrophic backtracking" (VALIDATE-13).
- The message of an emptied box is emptied too. A screen reader could still read the old verdict (VALIDATE-14).
- More than 24 chips scroll in a box of their own, with the ones to check above it: 100 IDs made a message 915 pixels high (VALIDATE-15).
- Wording: "1 ID read but 2 expected"; a value that is too long no longer says "validation skipped" while it holds the save; a length written `8.0` is quoted as `8.0`. The guide names the limits of `iso7064_letters1` and `aba_mod10` (VALIDATE-16).

### Changed


- **A separator typed in a pooled box keeps two IDs apart.** See the first entry under Fixed. A wrong ID that stands by itself is now a red ✗ "check-character mismatch"; it was red leftover text. The saved finding says `check-character` where it said `junk`.
- **A tag with punctuation beside it starts to work.** A field whose annotation is `@UVALIDATE, @READONLY` was never checked and is checked from now on (all tags).
- **A few slow patterns are refused now**: a pattern whose slow part stands in a group. The field shows a configuration error, and each save of its form logs `uvalidate-unconfigurable`.
- `"algorithm":""`, and in an `alternates` entry a setting written as `null` or written twice, are refused. A setting written twice in an object inside a tag's JSON is refused for all tags.

### Deploy

Nothing in the database changes. Deploy `UniversalValidator.php`, the `php` folder and the `js` folder together.

### Tests


- `tests/rights_validate_php.php`: `@UVALIDATE` for every kind of person (administrator, roles, Data Access Groups, every form level in both ways REDCap writes it, no rights, survey, import): what the page is told, what a save logs, what the scan finds.
- `tests/rights_validate_algorithms.py` checks the 14 methods in both languages against formulas written from the standards. `tests/rights_validate_fuzz.py` compares the page with the save audit on random rules and values.
- `tests/validate_messages_dom_js.cjs` holds the messages, the chip list and the lost click. New cases in `pooled_fixture.json`, `risky_patterns.json`, `annotation_php.php` and `code_scanner_php.php` hold the rest.
- `tests/snapshot_note_dom_js.cjs` and `tests/snapshot_note_php.php` hold the sentence about a condition on another form: every tag, every kind of person.
