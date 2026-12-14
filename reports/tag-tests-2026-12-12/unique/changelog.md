# Release note of branch fix/unique-findings (for the next version's CHANGELOG)

Based on 2.7.1 with the `@UVALIDATE` and `@UVRANGE` fixes merged (165f77d). UNIQUE-1 is fixed by
`fix/validate-findings` (c6194d1) and UNIQUE-5 and UNIQUE-17 by `fix/choices-findings`; their notes
are in those branches.

### Added

- Double data entry. In a project with REDCap's double data entry on, the entries `100--1` and
  `100--2` and the merged record `100` are one participant for `@UVUNIQUE`: no duplicates of each
  other on the page, in the audit and in both scans, and one holder for `"max"` (UNIQUE-4).
- The cron compares each entry of the value index with the data table once a day. An entry that
  lost its keys (a table emptied, part of a database restored) stops answering and is built again in
  the same run; until now it answered "free" for up to 7 days (UNIQUE-15).

### Fixed

- After a save, the note on the next page told a person with no access to a form of the rule
  whether the value was already recorded, counted or looked up there. The note now asks for the
  rights to read the field and every field the rule compared, for `@UVUNIQUE`, `@UVEXISTS` and
  `@UVCOUNTER`. The module log and the scan keep the finding as before (UNIQUE-2, EXISTS-1,
  COUNTER-2).
- An answer 30 seconds old or older is asked again when the person leaves the field again or types
  the value again, for `@UVUNIQUE` and `@UVEXISTS`. The old line stands until the new answer lands,
  so a save waits for nothing more than before. Until now a value a colleague had corrected stayed
  "already recorded" until the page was loaded again (UNIQUE-3).
- A rule with `with`, or with scope `dag` or `event`, read every record that shares the tagged value
  alone: 8,000 records for one question at 400,000 records. The check goes through the holders a page
  at a time, and compares their `with` values and groups in the data table before any record is built.
  It asks the index for the combined key, as rules with `max` did already (UNIQUE-8).
- A text of two or more lines was never found, since REDCap saves it with CR LF and the page reads
  it with LF. The value index need not be built again: entries of older versions answer by both
  keys (UNIQUE-7).
- A text of more than 1,024 bytes in the tagged field, in a `with` field or in a field the `when`
  reads switched the check off. The limit is now 65,535 bytes, what a REDCap field holds. The reason
  names the length when a longer one is refused (UNIQUE-6).
- A page drawn for a new record left out the saved record that had taken its number meanwhile, so
  its value was free (UNIQUE-9).
- A value held both in the person's own Data Access Group and in another one named no record. The
  record of the own group is named (UNIQUE-10).
- The tag on the record ID field, and a settings row that names it, are configuration errors. REDCap
  never saves two records under one ID, so the rule could find nothing (UNIQUE-12).
- Values the open record already holds no longer use up the limit of 120 new values a minute, for
  `@UVUNIQUE` and `@UVEXISTS` (UNIQUE-13).
- A long record name in a message made the page scroll sideways on a phone (UNIQUE-14).
- With the value index turned off, a field of more than 50,000 values was said to be "still being
  prepared". The reason now says that the field holds too many values to search while typing and that
  the scan checks it (UNIQUE-16).

### Changed

- The green line reads "No other record holds this value.", with "in this event" or "of the same
  Data Access Group" where the scope says so, and "combination" in place of "value" for a rule with
  `with`. It read "Not used before.", also where another entry of the same record held the value.
  Respondents still read "Not used before." The red and the amber line say "combination" too
  (UNIQUE-11).

### Deploy

- No schema change and no new setting. The module need not be turned off and on.
- A project that carries `@UVUNIQUE` on its record ID field shows a configuration error after the
  update; remove the tag there.
- Rules with `with`, or with scope `dag` or `event`, get one more index entry each, built by the cron
  in its first runs. Until then they are answered by the field's own entry.

### Tests

- `tests/unique_scope_php.php` grew from 597 to 692 checks over its three runs,
  `tests/lookup_answer_dom_js.cjs` (53) and `tests/rights_unique_shared_php.php` (6) are new, and
  `tests/rights_unique_js.cjs` (46) plays the kinds of person on the page.
- `tests/mysql/cases/lookup_index.php` and `uniqueness.php` hold the SQL: texts of several lines in
  entries of 2.6 and later, the daily look, and the scan of a double data entry project.
- 26 new mutations in `tests/unique_max_mutations.py` and 8 in `tests/lookup_index_mutations.py`.
- `tests/rights_unique_db.php` runs each rule as 20 kinds of person against a database. It needs a
  server, so CI does not run it.
