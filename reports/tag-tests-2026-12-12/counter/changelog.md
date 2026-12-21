# @UVCOUNTER: release note for the fixes of the tag test of 2026-12-12

Branch `fix/counter-findings`, from main a9a3352 (2.11.0).

## Fixed

- **A save that retired a number just given (race, 2026-12-14).** Two saves of a record made again could both judge the
  old entry; the second one then retired the entry the first had just numbered, so a live number was marked as belonging
  to a deleted record (MariaDB 10.5 and 10.11, about half the database runs of 2.9.0 and 2.10.0). Retiring, moving and
  re-keying an entry now act only on the entry that was read, by its claim token.
- **One locked form kept every counter number out of its field (COUNTER-1, High).** The numbers of a save are now
  written one form at a time past a locked form. A number REDCap refuses to write is logged with why, and the note
  after the save says it was given but not written, instead of "was given the number".
- **A save that gave no number told nobody (COUNTER-3).** A save that finds the entry held by another save tries twice
  more (about 0.1 s), then logs outcome `busy` and tells the person to save again. A paused counter, a log that cannot
  answer, and a field or group that cannot be read now leave a note after the save too.
- **A numeric Missing Data Code read as a number (COUNTER-5).** "999" in the field when the counter was made started
  every count at 1000. A Missing Data Code is no number now, when the counter is made and when a number is adopted.
- **Any typed number below the adoption line was adopted (COUNTER-6).** Only a record as old as the counter adopts the
  number its field shows; a record made since then had it typed or copied, and it is reported as `differs`. The scan
  says nothing about an old number that the record's next save adopts.
- **A number in an entry the counter does not count was never reported (COUNTER-8).**
- **A form on two events reported "no longer counted" (COUNTER-9)** with `each` record, when the form was saved at the
  event where `when` was blank. `when` is read at every event that holds the form.
- **A renamed record lost its number when its old id was used first (COUNTER-11).**
- **The box said "Assigned when the record is saved" (COUNTER-13)**, also for a person never counted, and the text was
  cut off. It now says "Numbered automatically", is greyed, and has a title that says it cannot be typed in.
- **START TRANSACTION was not seen (COUNTER-14).** On MariaDB the module now asks `@@in_transaction`; a save inside a
  caller's transaction takes no number and logs why, as with autocommit off. Not on MySQL (see Deploy).
- **A delete in the repeated hour after the clock went back was missed (COUNTER-16).** A log row that cannot be placed
  before or after the number answers "unknown": no number is written and the log says why.
- **A deadlock lost the number of a save (COUNTER-17).** The save settles the entry once more after a deadlock. A lock
  wait timeout is not tried again: it has already waited `innodb_lock_wait_timeout`.
- **Each counter read the record for itself (COUNTER-18).** What all counters of a form read is read once.

Fixed before this branch, in main: COUNTER-2 (the note told a number of a form the person may not open; 2.7.4 and
2.9.0) and COUNTER-15 (the same tag on two forms; 2.7.1).

## Changed

- `CounterStore::retire()`, `moveEntry()` and `setEntryUnit()` take the claim token of the entry that was read.
  `findByLabel()` returns it. New: `findRetiredByLabel()`, `reviveEntry()`, `adoptInfo()`; `def()` returns `createdAt`.
- `ValueHistory::endedSince()` reads from the start of a repeated hour; new `deletedSince()`.
- `Scan\DbError::isDeadlock()` (errno 1213).
- The log entry `uvalidate-counter` has a new outcome `busy`. The after-save notice has three new texts.

## Deploy

- No schema change, no data step. The ledger tables stay as they are.
- On MySQL a save inside START TRANSACTION (autocommit left at 1) is still not seen: MySQL has no `@@in_transaction`, and
  `INNODB_TRX` needs the PROCESS privilege. MariaDB and autocommit off are seen.
- A counter that waits on a busy entry adds at most about 0.1 s to that one save.

## Not fixed, for the user to decide

- COUNTER-4, COUNTER-7, COUNTER-10: the same printed number in two groups (a new group under an old name, `{dag}{seq}`
  with no separator), and a record moved to another group then renamed. Each needs the ledger to find a text across
  groups, which takes an index on `uv_counter_entry (project_id, counter_id, label)`: a schema change. For COUNTER-7 a
  smaller choice is to refuse a `format` where `{dag}` touches `{seq}`, which changes what the guide allows.
- COUNTER-12: double data entry gives "1--1" and "1--2" a number each. Whether the two entries and the merged record
  should share one number, or only the merged record should get one, changes what is stored.
- COUNTER-19 (suspected): `scope` `user` counts "jdoe" and "JDoe" apart. Folding the case changes the strata of
  counters that already gave numbers.

## Tests

- `tests/rights_counter_php.php` (new, in CI): every kind of person, P1 to P20; 646 checks, 638 pass, 8 known defects
  (the open findings above), 0 unexpected.
- `tests/counter_php.php`: the race (a save pauses inside `ended` while another retires and numbers), a move of a
  retired entry, adoption by age, the revive; 176 checks.
- `tests/mysql/cases/counter.php`: two connections and the race, retire and move under a wrong token, the revive.
- `tests/counter_mutations.py`: 113 mutations (25 new); all killed, the six of the SQL on MariaDB 10.11.
- `tests/rights_counter_db.php`, `tests/rights_counter_perf.php` (real servers) and `tests/rights_counter_browser.js`
  (headless Chrome) are run by hand.
