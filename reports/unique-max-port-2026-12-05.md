# @UVUNIQUE "max" port onto main, 2026-12-05

Branch `claude/unique-max-port-1a4f80`, cut from local main `da2272c`,
17 commits with this report, not merged, pushed or tagged by this session. Local main
merged `af46e14` as `7d4c97c`; the commits after it reach main only through
another merge. Phase 1 of
`reports/count-near-arith-plan-2026-10-30.md`, ported from `feat/unique-max`
(`ef48ae6`, worktree `D:/SCRIPTS_PATH/uv-unique-max`, left untouched) onto
2.5.0's value index API. Schema version 11, scan engine revision `engine-10`.

| Commit | What |
|---|---|
| `7e98841` | Read `"max"` from the tag and the settings rows; the page says whether the places are taken |
| `1d34f7a` | Schema version 11 (`uv_unique_candidate.cap`); the scan settles groups within their cap; a confined scan leaves scope event unevaluated |
| `94845e3` | `countHolders()` on the form and in the save audit, from the value index or the data table |
| `af46e14` | Docs, schema version 11, live acceptance sheet |
| `4bf5209` | Review round 1: live branch from unread fields, page filter through the data table, audit and page wording |
| `7a699d4` | Review round 1: confined scan skips the rules it calls not evaluated; lost tables made again at any version |
| `6b1dfdd` | Review round 1: mutation runner (105 mutants, JSON and JS mutants must parse) |
| `7af512b` | Review round 1: docs and the live acceptance sheet |
| `e4b10f8` | Three checks from the camera scan UX review for the records beyond `getData`'s reach; the collation mutant restored |
| `6166874` | Review round 2: a confined scan judges a branched rule per branch |
| `52606f0` | Review round 2: a schema rebuild runs the data steps only above the version on record |
| `c6310ab` | Review round 2: docs |
| `51c88ca` | Review round 2: a survey's other-page answer against a hidden field; the index count without the table; wording |
| `5e5d184` | Review round 2: docs |
| `fde7bb2` | Schema versions 7 and 8 are frozen (stale comments) |
| `a9be531` | Round 1 B6: the scan detail of a scope record rule speaks of entries of one record |
| (next) | This report |

## The 9 uncommitted files on `feat/unique-max`

`CHANGELOG.md`, `README.md`, `UniversalValidator.php`, `docs/USER_GUIDE.md`,
`php/LiveLookups.php`, `tests/README.md`, `tests/exists_php.php`,
`tests/unique_max_mutations.py`, `tests/unique_max_php.php` (257 lines added,
57 removed). They were finished work, so they are in the port: the live
checks fold each `when` condition as the page does before they read the
values the page sends (`activeRuleFor()` with `Logic::fold`, RT-S1), and staff
are answered only about a field of the form they have open
(`onCallerInstrument()`), with tests, mutants and docs. Both are in
`94845e3` and the CHANGELOG's Fixed list.

## Port onto main's API

`feat/unique-max` was cut before main moved the value index to `keySecret`,
`specOf`/`keyOf` and `compositeKeyHex`. The candidate pages
(`LookupIndex::fieldCandidates`, `compositeCandidates`) were rewritten on
that keying; the schema change took the next free version, 11.

## Review round 1

Three agents reviewed `af46e14` without my notes (live count, scan and
schema, client and docs). Every finding was fixed, Lows and Info included:

- A1 (Low): the live branch was chosen with unread fields read as blank.
  Fixed in `activeRuleFor()`; a multi-page survey now reads its own page.
- A2 (Low): each index page went to `getData` unfiltered. Now one read of the
  page's rows in the data table first (`tableRecordsAmong`, `candidateAccept`).
- A3 (Info): the save audit said "while you type". Own wording, logged once
  for each place of the instrument.
- B1 (Medium): the MySQL schema case expected version 10. Renumbered to 11.
- B2 (Low): a confined scan ran rules it reported as not evaluated. Skipped.
- B3 (Low): version 10 without `uv_unique_candidate` could not migrate.
  `Schema::tablesMadeAfter`.
- B4, B5, B7 (Low/Info): INSTALL's health claim, "every record" in the scan
  docs, no downgrade note. Docs fixed.
- B6 (Info): the scan detail of a scope record rule said "records". Fixed
  late, in `a9be531`.
- C1 (Medium): no after-save notice for `over-limit`. Added.
- C2-C5 (Medium/Low): acceptance sheet steps E4-E9 and A1. Rewritten.
- C6, C7 (Low): a mutant killed for the wrong reason; 13 places in the code
  without a mutant. Fixed, and mutants added.
- C8, C9, C11 (Low/Info): `{max}` without `max`, survey pages carrying `max`
  of rules not opted in, the "just now" wording. Fixed.
- C10 (Info): DOM tests for a max rule on a survey page and the server's
  record-scope message. Added.
- CI1-CI5 (local CI): a test that relied on a main defect, two CLI guards,
  a stale anchor in `tests/arith_mutations.py`, 3 mutation survivors. Fixed.

For CI4 I first removed "rows of other records taken from the collation" as
equivalent. That was wrong: `findCollision` reads those rows with no record
to skip, so the mutant makes the record checked its own duplicate. The
camera scan UX review session showed it; its check is in `e4b10f8` and the
mutant is back.

The mutation run after the fixes left 3 survivors. Two were the hidden-record
mutants of `beyondReachNodes`, which the new page filter keeps away from the
old stale-index test; four `split entries` checks now reach them in the
table run, and the fake `getData` hands back only the events asked for. The
third (`$blocked || $frozen` to `$frozen`) is equivalent: `Logic::fold` sets
`$frozen` whenever it adds to `$blocked`. It was removed with a note.

## Review round 2

Two agents reviewed the round-1 fix commits at `7af512b` (and `6166874` for
the live count, whose first run died on a network error).

Scan, schema and docs:

- Medium: the skip of `7a699d4` dropped a whole branched rule from a
  confined scan when one branch looked across groups, so its scope dag
  branches lost their findings, and a test locked that in. Fixed in
  `6166874`: per branch (`uniqueScanRefused`), as `@UVEXISTS` does.
- Low: a rebuild from version 0 ran version 2's data step again, which ends
  every scan run in progress on the installation (pre-existing at the current
  version). Fixed in `52606f0`. The data steps now run only above the version
  on record, and the log names that version and says `rebuilt`.
- Low: the CHANGELOG and README dated the confined-scan "not evaluated"
  report to 2.5.0 and to both scopes; it dates from 1.8.3, scope project only.
- Low: the downgrade note missed that 2.5.0 refuses `"max"` as an unknown
  option.
- Low: "the form says it could not count" holds for staff only; a survey
  shows nothing.
- Info: the acceptance sheet did not say that saves of XE-1 to XE-4 ask to
  confirm after C4, nor "leave without saving" in E6.

All fixed in `c6310ab`.

Live count (`4bf5209`):

- Low-Medium: the new page filter made an index count depend on the data
  table, so a failed table read ended every count as "could not count", and
  a hard-blocked save over the limit went through. A failed read now sends
  the page to `getData` as it is (`51c88ca`).
- Low: on a survey shown one section per page, `[guess]=[code]` with `guess`
  on another page and `code` on a form the respondent cannot read was settled
  from the saved values. The respondent changes `guess` by going back, so the
  page's constant, and the live branch after `4bf5209`, told them whether it
  matched `code`. The page side dates from REQ-4. `Logic::fold` now takes the
  other pages' fields as the respondent's (`$controlled`); such a comparison
  is settled as no answer and the rule deferred, on the page and live.
- Low: a survey page still carried the message `{max}` was written into for
  a rule not opted into surveys. `message` and `i18n` are dropped too.
- Info: one more query a page (accepted, commented); "not a checkable field"
  for an unsettled condition (staff now get `LIVE_BRANCH_LIMIT`); "At most
  {uniqueMax} may hold" (now "records"); "value" for a `with` rule on the
  page and in the after-save notice; a misplaced docblock in `ModeRegistry`;
  a rule without branches answered live where the page deferred its `when`.
  All fixed in `51c88ca` and `5e5d184`.

## Tests

On the tip, before this report's commit. PHP 8.3.x (WinGet) and PHP 7.4.33
(windows.php.net build, mbstring and mysqli), Node for the browser suites.

| Suite | Checks |
|---|---|
| `tests/unique_max_php.php` | 199 with the data table, 192 without it, 213 through the fake value index |
| `tests/unique_max_scan_php.php` | 46 |
| `tests/unique_dom_js.cjs` | 122 |
| `tests/unique_scope_php.php` | 106, 74, 88 |
| `tests/exists_php.php` | 271 |
| `tests/scan_schema_php.php` | 166 |
| `tests/hosting_php.php` | 247 |
| `tests/docs_claims_php.php` | 541 |
| `tests/docs_examples_php.php` | 1058 (181 expect lines) |

- Local CI, every step of `.github/workflows/parity.yml` except the mutation
  runners (`temporal_ci.py --skip-mutations`): 241 commands on PHP 8.3 (on
  `a9be531`) and 241 on PHP 7.4 (on `fde7bb2`). The only failures are the two
  `apt-get` steps, which need Linux. On PHP 7.4, the 17 suites that read the
  message catalogue or the scan detail also passed on `a9be531`. `collection_index_php.php`'s timing check failed on 8.3 while the
  mutation runner loaded the machine, and passed when run alone (11 checks).
- `tests/unique_max_mutations.py` on PHP 8.3, on `a9be531`: 121 mutations,
  every one killed.
- Every runner's anchors occur exactly once in the tip: arith 158, counter
  69, delta 305, exists_where 41, justify 193, lookup_index 42, temporal 4,
  unique_max 121, writeonce 318.
- `tests/arith_mutations.py` on PHP 8.3, on `a9be531`: 158 mutations, every
  one killed.

## What the live run still has to show

`docs/testbed/UNIQUE_MAX_LIVE_ACCEPTANCE.md` (pid 149, a build with this
branch). None of it has run.

- A: the configuration error under each broken `um_bad_*` field.
- B-D: the page's "Fewer than N" and "All N places" lines, the save hold of
  `blockSave` hard and confirm, letter case and spaces, `also`.
- E: Data Access Groups, the records REDCap does not hand a group user (E7),
  the after-save notice and the `over-limit` log entry (E8), the confined
  scan writing no finding (E9), and whether REDCap's "Assign record to Data
  Access Group" writes a log row the value index reads (E4-E6, the open
  phase 0 question).
- F: the "Could not count" line and the one audit entry for `um_big`, the
  live limit setting.
- G: the scan's "Value held too often" findings, and their closing.

## Not done, and follow-ups

- The four-engine MySQL/MariaDB matrix did not run. Docker Desktop is
  stopped, and the host had about 3.4 GB of memory free while another
  session's job held about 20 GB in WSL. `tests/mysql/cases/schema.php` and
  `uniqueness.php` were updated for version 11 without a server to run them,
  and the EXPLAIN assertions of `perf.php` and `lookup_index.php` are not
  checked against this branch.
- Local main has `af46e14` (merged as `7d4c97c`) but none of the commits
  after it. The camera scan UX review session merges this branch into main.
- A full run of every other mutation runner was not repeated on this
  branch. `writeonce_mutations.py` ran past 600 s under load in the first
  CI run and was stopped after two hours; `delta_mutations.py` has a
  pre-existing mutant ("the slow trim back in @UVREQUIRED") that runs for
  minutes under load. Every anchor of both runners occurs once in the tip.
- `tests/unique_max_php.php --index --no-table` is not a combination CI
  runs, and 68 of its checks assume a data table; the case the reviewer
  raised is covered in the `--index` run by a failed table read.
- Record scope still uses the catalogue's "on another record" staff wording
  for a duplicate inside one record (pre-existing; its own reason code would
  change what the audit logs).
- Each value-index page takes the project lock with a 2 s wait (A4 of round
  1); not measured.
- Whether a caller with no session can choose `$record` to read a branch bit
  of another response was raised in round 1 and not confirmed either way.
- The graph rebuild is left to the merge: this worktree has no
  `graphify-out/`.
