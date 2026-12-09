# @UVUNIQUE and @UVEXISTS: hostile, edge and random tests (2026-12-09)

Worktree branch `claude/nice-lamarr-187b49`, from local `main` at 2bf0e66.
Committed there as d7bfa2d (the value index, LKE-1 to LKE-3), 59db6e3 (the
parsers, LKE-4 to LKE-6, and the edge suites) and 5cd9310 (docs, CI and this
report). Not merged, pushed or deployed. The tests cover the parts of the two
tags that were made fast:

- the value index (`php/Scan/LookupIndex.php`): its keys, its sync from the
  log, the cron's builds, and the composite entries;
- `@UVUNIQUE` `"max"`;
- `@UVEXISTS` `"where"` and `"return"`;
- the `strspn` rewrite of `Logic::lookupTrim`;
- the live lookup endpoints (`php/LiveLookups.php`) and the survey throttle
  table `uv_rate_bucket`.

The tests found five defects, and LKE-4 led to a sixth in ten other tags'
parsers. All six are fixed here, each with a regression check and a mutant
that the check kills. The fixed build is not on the live
server.

## Findings

| ID | Severity | Finding | Fix | Regression check | Mutants |
| --- | --- | --- | --- | --- | --- |
| LKE-1 | Medium | The value index never stayed built on a project whose log holds only recent rows | Reset only when there is a real gap in the log | `lookup_walk` (MySQL) | 1 in `lookup_index_mutations.py` |
| LKE-2 | Medium | A late log row for a record indexed since was skipped | Rows read again re-index every record they name | `lookup_walk` (MySQL) | 1 |
| LKE-3 | Low | A save during the cron's build of a field left a stale key | `settleBuild` re-reads the records logged since the build began | `lookup_walk` (MySQL) | 2 (plain field, composite) |
| LKE-4 | Low | A `@UVUNIQUE` or `@UVEXISTS` setting written as `null` was read as left out | `array_key_exists`, refused with the message of its type | `lookup_edge_php` section 1 | 5 in `lookup_edge_mutations.py` |
| LKE-6 | Low | Ten more tags read a `null` setting as left out | `array_key_exists`, as in LKE-4 | `annotation_php`, `choices_php`, `delta_module_php` | 17 in `lookup_edge_mutations.py` |
| LKE-5 | Low | A `@UVUNIQUE` `"with"` naming the record ID field was accepted | Refused under the field and in the Configure dialog | `lookup_edge_php` section 5, `hook_php` | 1 |

### LKE-1: the index never stayed built on a log of recent rows only (Medium)

**Cause.** `LookupIndex::sync` reads the log from the position after the last
row it synced, and resets every field when the oldest row it can read sits
above that position, since rows may have been lost in between. The test
compared the oldest readable row with the last synced position itself. On a
log that holds only rows newer than the sync window (a new project, or a
pruned log), the oldest row always sat above that position, so every lookup
reset every field. Each lookup then read the data table, and the index was
never used. Answers stayed right, since the data table is the truth, but the
speed-up was lost on exactly the projects it was built for.

**Fix.** The reset now needs a gap: the oldest readable row must sit above the
position just after the last one synced (`decCmp($min, self::decNext($from)) > 0`).

**Check.** `tests/mysql/cases/lookup_walk.php` builds two fields on a log
whose every row is newer than an hour, asks a lookup, and checks that it
answers from the keys with no reset and no key written.

### LKE-2: a late log row for a record indexed since was skipped (Medium)

**Cause.** MySQL can make a log row visible after rows with higher positions
(a transaction that commits late). The sync reads a window of recent positions
again to catch such rows. A late row inside that window, for a record the
index had re-read at a higher position since, was passed over as already seen
(`staleOf`). The record's earlier value could then stay out of the index while
the data table still held it, and a lookup through the index missed that
duplicate.

**Fix.** Rows read again because a sample's count changed, and the open range,
now re-index every record they name (`$read(..., $again)`).

**Check.** `lookup_walk` saves T-2 for P2, makes a row for P2 with LATE-2
visible below the position P2 was indexed at, and checks that LATE-2 is found.

### LKE-3: a save during a cron build left a stale key (Low)

**Cause.** The cron builds a field with the project's lock let go, so data
entry is never held up. A save made during the build was synced by a lookup,
and the build then wrote its older read over it. The index kept naming a
record that no longer held the value. Every candidate the index names is
confirmed against the data table, so answers stayed right, but reads were
wasted on records that did not match.

**Fix.** Before the build marks a field (or a composite entry) built, it
re-reads the records the log names since the build began (`settleBuild`).

**Check.** `lookup_walk` runs the cron's build of `[tok]` while a second
connection saves a new value and asks a lookup, then checks that the build
finished and the key of the old value is gone. It does the same for a
composite entry (`[tok]` with `[site]`, scope `dag`). The first run of the
mutation runner showed the composite mutant surviving, since only the plain
field was pinned; the composite check was added and kills it.

### LKE-4: a setting written as `null` was read as left out (Low)

**Cause.** `AnnotationRules::parseUniqueValue` and `parseExistsValue` tested
each setting with `isset`, which is false for `null`. `"when":null` made a rule
that always applies and `"scope":null` one over the whole project, with no word
to the designer. `"references":null` passed on every tag.

**Fix.** The two parsers test each setting with `array_key_exists`, so a
`null` meets the type check and is refused with its message (`"scope" must be
a string.`). `AnnotationRules::checkFragment` refuses `"references":null` on
every tag.

**Check.** Section 1 of `tests/lookup_edge_php.php` writes `null` for every
setting of both tags (14 for `@UVEXISTS`, 10 for `@UVUNIQUE`) and checks that
each is refused.

### LKE-5: a `"with"` naming the record ID field was accepted (Low)

**Cause.** `checkUniqueWith` refused a `"with"` naming the tagged field but
not one naming the record ID field. No two records share an ID, so such a rule
could never find a duplicate. It was accepted at setup and then never fired.

**Fix.** `checkUniqueWith` takes the data dictionary and refuses its first
field, both from the tag (`annotateUniqueDictionary`) and from the Configure
dialog (`settingRowToRule`): `"with" must not name the record ID field`.

**Check.** Section 5 of `lookup_edge_php` reads a field tagged
`@UVUNIQUE={"with":["record_id"]}` and expects the configuration error;
`tests/hook_php.php` checks the Configure dialog refuses it at save.

### LKE-6: ten more tags read a `null` setting as left out (Low)

Done after the first version of this report, at the user's word, in two
steps: first @UVCHOICES, @UVREQUIRED, @UVASSERT and @UVWINDOW, then the six
other tags a probe found.

**Cause.** As LKE-4: the parsers tested settings with `isset`, false for
`null`. A probe set every setting each tag takes to `null`, one at a time,
on a sound tag. These were accepted:

- @UVALIDATE: `type`, `algorithm`, `source`, `pattern`, `alternates`,
  `strip`, `keepChars`, `idLengths`, `idMinLen`, `idMaxLen`, `expectedIds`,
  `blockSave`, `when`, `suggestFix`, `note`;
- @UVCHOICES: `when`, `hide` beside a `show` list, `show` beside a `hide`
  list, `message`, `blockSave`;
- @UVREQUIRED, @UVASSERT, @UVWINDOW: `when`, `message`, `blockSave`;
- @UVRANGE: `softBlock`, `hardBlock`, `unit`, `when`, `message`;
- @UVDELTA: `unit`, `when`, `message`, `blockSave`;
- @UVCONFIRM: `compare`, `paste`, `blockSave`, `when`, `message`;
- @UVWRITEONCE, @UVJUSTIFY: `message`.

`"when":null` made the rule apply always; the other settings fell back to
their defaults. @UVCOUNTER refused every `null` already.

**Fix.** Each of those tests is `array_key_exists`, so a `null` meets the
type check: `"when" must be a string.`, `"hide" must be a list of choice
codes`, `"idLengths" must be a list of positive whole numbers`. Every tag
now refuses a `null` setting. `"scan"` and `"enter"` in @UVALIDATE are
the exception by design: any wrong value of theirs, `null` too, is a
warning under the field and the rule's checks run (review SR-32).

@UVDELTA's lenient read (`deltaBranchAsWritten`), which says which group a
tag that failed to parse holds, read `"when":null` as no condition, and
`tests/delta_module_php.php` pinned that (N4). It now reads `"when":null`
as the parser does, as unreadable, and N4 moved to the cases where nothing
is offered. Two anchors in `tests/delta_mutations.py` followed the line.

**Check.** `tests/annotation_php.php` takes a sound value of each of nine
tags (@UVREQUIRED, @UVASSERT, @UVWINDOW, @UVALIDATE, @UVRANGE, @UVDELTA,
@UVWRITEONCE, @UVJUSTIFY, @UVCONFIRM), checks that it parses, then sets each
setting the tag takes to `null` in turn and expects a refusal under the tag:
91 cases. `tests/choices_php.php` does it for @UVCHOICES. Both check that
string settings still parse. 17 mutants in `tests/lookup_edge_mutations.py`,
one per changed test, must fail them.

## Not defects

These were looked at and are behaviour by design. The report keeps them so a
later review does not chase them again.

- **Invisible and wide characters are kept in the key.** A zero-width space, a
  byte order mark, an em space or a full-width digit makes a different value.
  The key trims space, tab, CR, LF, NUL, vertical tab and the no-break space,
  and folds A to Z only, with no Unicode normalisation. The live server agrees
  (below).
- **`@UVEXISTS` reads at most 200 candidates.** Among 3,000 holders the
  confirming read takes one chunk of 200 (EXI-9). The check asserts it.
- **"NA" followed by a no-break space is looked up as the value "NA".**
  `Logic::isMissingCode` uses PHP's `trim`, which does not take the no-break
  space, so the typed value is not a code and is compared as a value.
- **The throttle's bucket numbers meet the address slots around the year 2650.**
  Rate tiers use minute × 6 + tier; address slots run up to 2^31.
- **On live 2.5.1, staff are answered about a field on another form.** On
  pid 149, `uj_code` asked from the `uv_modes_test` page answered "used XE-1".
  The refusal came in commit 94845e3 (2026-12-05), which is in this branch but
  in no tag, so it waits for a deploy.

## Follow-up

This worktree has no `graphify-out`. After the branch is merged, rebuild the
graph in that checkout and run /graphify, since README.md, the guide and
tests/README.md changed.

## New and changed tests

| File | What |
| --- | --- |
| `tests/lookup_edge_php.php` (new) | Grammar corners, 40,000 hostile values, timing ratios, a seeded random walk against an oracle in six ways of answering, the endpoints' limits, LKE-4 and LKE-5 |
| `tests/lookup_edge_js.cjs` (new) | The page's `lookupLogic.trim` and `key` against the fixture, and a timing ratio |
| `tests/lookup_edge_fixture.json` (new) | 620 hostile values with the server's trim and four keys of each |
| `tests/lookup_edge_mutations.py` (new) | 32 mutants the edge suite, `annotation_php.php` and `choices_php.php` must kill |
| `tests/mysql/cases/lookup_walk.php` (new) | The real index against a scan of the data table after every step of seeded random walks; LKE-1 to LKE-3 pinned |
| `tests/mysql/cases/lookup_live.php` (new) | The survey throttle from two connections and from four processes at once, the full-read budget, the address slots, pruning, a dropped throttle table, and the plan of the key read of two fields |
| `tests/mysql/support/module_stub.php`, `throttle_child.php` (new) | A module on a real connection, and a child process for the throttle race |
| `tests/lookup_index_mutations.py` | 4 LKE mutants; the database cases are now `lookup_index` and `lookup_walk` |
| `tests/hook_php.php` | LKE-5 at the Configure dialog's save |
| `tests/annotation_php.php`, `tests/choices_php.php` | LKE-6 |
| `tests/delta_module_php.php`, `tests/delta_mutations.py` | N4 follows LKE-6 |
| `tests/mysql/run.php` | Runs the two new cases |
| `.github/workflows/parity.yml` | The edge suites and the edge mutation runner |

The random walk in `lookup_edge_php.php` asks unique-check and exists-check
after every step, through:

- the data table;
- the value index;
- an index that also names stale and padded records;
- one that answers nothing;
- one that pages strangers;
- no data table at all.

Every answer must match an oracle that reads the records one by one. Each
walk saves, deletes, renames and moves records between Data Access Groups,
with case twins, padded values, numbers and Missing Data Codes. Rules cover
`max`, `with`, `also`, `"scope":"dag"`, a number field, `caseSensitive`, and
`[field]` and `RECORD` lookups for a user confined to one group. The default
run is 6 seeds of 100 steps. A run of 12 seeds of 120 steps also passed.

## Results

| Run | Result |
| --- | --- |
| `php tests/lookup_edge_php.php` | 135 checks, 0 failures |
| `node tests/lookup_edge_js.cjs` | 7 checks, 0 failures |
| `php tests/hook_php.php` | 720 checks, 0 failures |
| `php tests/annotation_php.php`, `choices_php.php`, `delta_module_php.php`, `unique_scope_php.php`, `unique_max_php.php` | 704, 57, 503, 88, 213 checks, 0 failures |
| `php tests/docs_claims_php.php`, `docs_examples_php.php`, `node tests/docs_examples_js.cjs` | 0 failures (`docs_expect_fixture.json` written again: line numbers only) |
| `tests/lookup_edge_mutations.py` | 32 of 32 killed |
| `tests/lookup_index_mutations.py`, two shards on MariaDB 10.11 and 10.5 | 46 of 46 killed (the LKE-3 composite mutant after its check was added; shard 1 run again in full) |
| Every `run:` step of `parity.yml` (142), locally, after LKE-6 | All pass. In an earlier run, before LKE-6, two failed on a stale `docs_expect_fixture.json` and passed alone after it was written again |
| Full MySQL suite: MySQL 5.7 and 8.0, MariaDB 10.5 and 10.11; server default isolation and READ COMMITTED | 8 of 8 runs, 0 failures (1,902 to 1,907 checks each). The MySQL runs began before the LKE-3 composite check was added; `lookup_walk` was then run alone on MySQL 5.7 and 8.0 in both isolations, 0 failures |

## Live tests on pid 149

chpr-redcap.org, REDCap 17.0.6, module 2.5.1 (the fixed build is not
deployed). Every result matched the code in this branch.

- **The trim and the key, 23 of 23.** Through the live `unique-check` on
  `umt_pid`:
  - spaces around a value and a case change are trimmed and folded;
  - NUL is trimmed;
  - a zero-width space, a byte order mark, an em space and full-width text
    are kept;
  - the 1,024-byte limit counts bytes for 2- and 4-byte characters;
  - 8 values are answered and 9 refused;
  - numbers and arrays sent as values are no value.
- **The deployed page's key twin.** The engine on the page
  (`INSPIREUniversalValidator.lookupLogic`) gave the same trim and four keys
  as the server for all 620 fixture values. The SHA-256 of the results,
  f6011d15…, is the local one.
- **`"with"`.** On `umt_spec` with site, site `1` and ` 1 ` are used; `01`,
  blank and `2` are free.
- **The record being checked.** On record 1 its own value is free; asked as
  a new record, it counts itself.
- **`@UVEXISTS`.** `uj_mother` (a `RECORD` lookup, event 380, record 3):
  13 of 13.
- **The signed-in throttle.** The 120th new question in a minute was the last
  one answered. A question already asked is still answered. One budget covers
  `unique-check` and `exists-check`.

Saved on pid 149 for these checks:

- record 1, `umt_pid` = `CB-2-1794475120835`;
- record RV-1, `umt_pid` = `RVUNIQ-1`, `umt_spec` = `SPEC-RV1`,
  `umt_specsite` = `1`.

The project was given no new fields. Checking `max`, a `[field]` exists
lookup, a number field and LKE-4 to LKE-6 live needs a test instrument on
pid 149 and the fixed build deployed. Both wait for the user's word.

## Deploy

No database change. Deploy:

- `php/Scan/LookupIndex.php` (LKE-1, LKE-2, LKE-3);
- `php/AnnotationRules.php` (LKE-4, LKE-6);
- `UniversalValidator.php` (LKE-5).

Then the owed live checks above.
