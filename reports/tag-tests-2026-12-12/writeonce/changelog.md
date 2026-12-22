# @UVWRITEONCE: release note for branch fix/writeonce-1c

WRITEONCE-1 (c), decided by the user on 2026-12-21 ("Yes, list them"). Built on main 2874aeb (2.13.0). The 2.11.0
note of the earlier fixes is in CHANGELOG.md.

## Added

- **The scan lists the records whose write-once rule it could not check (WRITEONCE-1c).** A `@UVWRITEONCE` field
  whose record's own log does not let the scan read its saves is a finding with reason `not-checked` ("Not checked:
  the project log does not show its saves plainly") at its record, event and instance. This covers a save the log
  does not spell out, a value the log never shows saved, a deletion the check cannot place, a save that names no
  event, a record whose start the log does not show or does not show plainly, and more saves than are read. The
  rule problem that says why stays, once per rule and reason, and names no record. Roles or a log that cannot be
  read list no record: they are not facts about a record.

## Changed

- `php/modes.json`: the write-once scan label `not-checked`. `php/messages/catalog.json`: the line
  `writeonce/not-checked`.
- A run that lists such records has findings it did not have before. It certified nothing before either: the rule
  problem already kept it from certifying the project.

## Deploy

Nothing in the database changes. Deploy `UniversalValidator.php` and the `php` folder together. The next scan of a
project whose log hides some saves of a locked field lists those records as `not-checked` findings. The list is
held to the existing detail limit (`scan-max-detail-findings`, 1,000,000, and `scan-max-detail-bytes`, 512 MiB, by
default); past it the report says some findings were not kept. Only a person who may read the run sees it: rights to
every form the run reads, and the run's group.

## Tests

- `tests/rights_writeonce_config_php.php`: the "3 of 50 records" case now expects records 7, 23 and 41 listed, one
  rule problem, a stored row with no value, a group designer told of the group's records only, and no record listed
  when the log read fails (117 checks, 5 new; the old case had stopped producing the problem after the 2.11.0 fix,
  so it was rebuilt on a log row that is still not plain).
- `tests/writeonce_module_php.php`: a save not spelled out is listed with every field it leaves unchecked, and roles
  that cannot be read list no record (172 checks, 2 new).
- `tests/rights_writeonce_bypass_php.php`: section 2 expects the record listed (178 checks).
- `tests/writeonce_live_twin_php.php`: every scan holds the list to the rule problems, and I0 names both fields
  (129 checks).
- `tests/messages_fixture.json`: a case for the new catalogue line.
- `tests/writeonce_mutations.py`: 343 mutations, 4 new; 331 killed, 12 skipped (SQL, no database server).
- Not run: live on pid 177 (the REDCap login is lost), the MySQL matrix.
