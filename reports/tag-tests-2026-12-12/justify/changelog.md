**`@UVJUSTIFY`: the findings of the 2026-12-12 test.** The save audit, the form and the scan now tell an old reason from a current one by the order of REDCap's log, also on records with very long logs. Nothing in the database changes and no setting is new.

### Added

- **A note of its own for a first value (JUSTIFY-7).** Two fields may share one reason field. When the second field gets its first value under a reason saved earlier, the form now says "The reason in “…” was saved before this value was entered. Fix this value, or change the reason so that it also says why this value is right." It used to speak of an earlier value that never was.

### Fixed

- **After 5,000 saves of one record in one event, an old reason released any new value (JUSTIFY-1, Medium).** The log reader stops at 5,000 rows for a record and then said "cannot tell", which let every reason stand. The age of a reason is now read from the newest 5,000 rows. A value saved in them under a reason that was not is held again. Where neither was saved in them, the reason stands as before.
- **A reason imported together with the inputs of a calculated field was called old (JUSTIFY-2, Medium).** REDCap writes the calculated value in a log row of its own, "Update record (import) (Auto calculation)", after the import. That value now counts as saved with the import or form save that caused it. A later change of an input alone still makes the reason old.
- **Old and new were decided by the clock second (JUSTIFY-4).** Two requests in one second, or the hour when clocks go back, could let an old reason stand or refuse a new one. The order of the log now decides.
- **A comment typed to look like a log line could renew an old reason or void a good one (JUSTIFY-5).** A row the reader cannot read plainly no longer counts when a plain save of the field is in the log.
- **A value that lost its reason a second time was not logged again (JUSTIFY-3).** The newest module log entry of a value now always says whether its reason stands. The entry still carries `reason_stale`.
- Two saves of one record in one request: the second was judged by the log read for the first (JUSTIFY-9).
- A `message` that is no text is refused with words that say a map of languages is allowed: `"message" must be a string, or an object of language id to text`. `docs/INSTALL.md` lists `@UVJUSTIFY` among the readers of REDCap's log table (JUSTIFY-10).

### Changed

- `ValueHistory` has `newestSave()`, `logIdBefore()` and `forget()`, and each save it hands out has its log id. `@UVWRITEONCE`, `@UVWINDOW` and `@UVCOUNTER` read what they read before.
- The README says how a calculated value and a very long log are judged.

### Deploy

Nothing in the database changes. Deploy `UniversalValidator.php`, the `php` folder and the `js` folder together. On a record with more than 5,000 log rows in one event, a broken value that an old reason released is held again when its form is opened, and the next scan counts it as open. A calculated field that was held because its reason came with the same import is released. The module log may get one more `invalid-id-saved` entry for a value that lost its reason again.

### Not fixed

- The scan report does not say that a finding's reason is old, and has no "Saved with a reason" filter (JUSTIFY-8). Both need a stored column or index.
- The two notes for an old reason are in English in every language (JUSTIFY-6). They wait for the translation of the built-in sentences.

### Tests

- `tests/rights_justify_php.php` (new, in CI): 654 checks for 39 kinds of person on the page, in the audit and in both scans, the log's order, its cap, calculated values with the rows a real REDCap 17.0.6 import wrote, typed log lines and record names. JUSTIFY-8 is counted as a known defect.
- `tests/rights_justify_steps.cjs` (new, in CI) counts the page work of one change: the same on forms of 50 and 100 fields.
- `tests/justify_dom_js.cjs` checks the note for a first value.
- `tests/justify_mutations.py` has 205 mutations, 12 new.
- By hand: `tests/rights_justify_mysql.php` (four databases), `tests/rights_justify_perf.php` (times) and `reports/tag-tests-2026-12-12/justify/browser/rights_justify_browser.cjs` (Chrome).
