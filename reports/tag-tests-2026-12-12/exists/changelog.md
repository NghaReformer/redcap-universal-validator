# Release note: `@UVEXISTS` (branch `fix/exists-findings`)

Fixes the findings of the 2026-12-12 test. Entries marked "all tags" are in code that other tags share. EXISTS-1 and 3 are in the note of 2.7.5 (`@UVUNIQUE`), EXISTS-10 in that of 2.7.2 (`@UVALIDATE`), EXISTS-4 in that of 2.7.1 (`@UVCHOICES`), EXISTS-7 in that of 2.7.4, EXISTS-9 in those of 2.7.1 and 2.8.0.

### Added

- **The Validation scan reports a copied field that is out of date (EXISTS-8).** REDCap runs no save hook for a Data Import Tool import (seen on 17.0.6), so a specimen ID imported over another one kept the date copied from the other one, and nothing said so. The scan now compares the fields a rule fills (`return`) with the entries found and reports one that the next save would change as "Returned value out of date", as it does for `@UVRANGE`. It also reports a copy whose source entry was corrected later. It does not compare fields copied from another project, or a value that more than 2,000 records hold, and it compares nothing while the project setting "@UVEXISTS returned values" keeps the save from writing. Where the entry is in another Data Access Group than the record, blank fields pass. It asks the value index once for each batch of records: a scan of 5,000 records that copy values took 138 statements on the four test databases.

### Fixed

- **The save judges a lookup as the person who saves (EXISTS-2, High).** It used the Data Access Group of the record. When a person in no group saved a record of a group, a value held by another group was never logged as a violation, and the copied fields kept the values of the entry found before: one specimen's number beside another specimen's date. People in a group were not affected. A survey answer, and a save with nobody signed in, still use the group of the record.
- **One locked form no longer stops the values of every other form (EXISTS-5, COUNTER-1, RANGE-7; all tags that return values).** REDCap refuses a whole write for one field on a locked form. The module now reads the locks of the record first, leaves the locked forms out, and writes the others in one save. For each rule and locked form the module log gets one `uvalidate-not-evaluated` entry that names the form; the next save after the form is unlocked fills it. When REDCap refuses a value for another reason, the other forms are still written.
- "Could not check this value just now (too many checks in the last minute)." now adds "You can save the form. To have the value checked, open this field again in a minute." (EXISTS-12).
- The line about a field the page cannot fill names the field by its label, and by its variable only where the page has no label (EXISTS-12).

### Changed

- **A lookup stops after 2,000 records that hold the value and settle nothing (EXISTS-11).** With `match`, `where` or `return`, a value that many records hold, such as a clinic code, was read record by record to the end: 40,000 records for one question in a project of 400,000. The answer is now *could not check* ("too many records hold this value to read them all for one answer"), which never holds a save. An answer found among the first 2,000 is given as before. No more of them are confirmed against the data table than that, so a value that 20,000 records hold is answered in 0.2 to 0.7 seconds on the test databases. Name the field that tells records apart in `in`, and the clinic in `match`.
- **The first scan after the update can show findings that were not there before**: see the entry under Added. Open the form and save it, or import the copied fields too.
- All values a save returns to other forms and visits go out in one REDCap save. Before, each visit had a save of its own.
- The guide no longer says that an import empties the copied fields. It says that `@UVEXISTS=record` does not find a record of a Double Data Entry project until its two entries are merged (EXISTS-6; the module is unchanged).

### Deploy

Nothing in the database changes. Deploy `UniversalValidator.php`, the `php` folder and the `js` folder together.

### Tests

- `tests/rights_exists_php.php` asks `@UVEXISTS` as every kind of person who meets it, on the page, in the live check, at the save, in the scan, after an import and in another project: 1,185 checks on PHP 8.3 and 7.4.
- `tests/rights_exists_js.cjs` boots the page with each answer. `tests/rights_exists_mutations.py` breaks 22 of the fixes again, one at a time; the suites notice each one.
- `tests/cli_guard_php.php` accepts, for two named files that serve the browser test, a guard that lets PHP's own development server in. Every other server still gets 404 from them.
- Not in CI, since they need a database server or a browser: `rights_exists_index.php`, `rights_exists_scale.php`, `rights_exists_fixes_db.php`, `rights_exists_browser.py`, `rights_exists_page_perf.py`.
