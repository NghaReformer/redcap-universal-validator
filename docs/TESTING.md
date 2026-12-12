# Manual REDCap test checklist

The repository's automated tests (see [`../tests/README.md`](../tests/README.md))
prove engine correctness and JS/PHP parity, and one of them — the database suite
described below — runs against a real MySQL. None of them runs against a live
REDCap. This checklist is the integration pass to run on a real REDCap instance
(≥ 13.7.0) after installing or upgrading the module. Check every box before
tagging a release.

## The database suite — the invariants only a real server can prove

One suite in this repository does not run against stubs. `tests/mysql/` opens two
independent connections to a real MySQL or MariaDB and asserts what the **second**
connection observes: the one-active-run slot, the installation-wide worker
semaphore, lease-epoch fencing, a cancel beating an in-flight worker, and one
active version per finding identity. None of that is decidable against a mock,
and this module has already shipped a control that passed every mocked test and
did nothing in production.

Run it with the connection in the environment:

```bash
UV_DB_HOST=127.0.0.1 UV_DB_USER=root UV_DB_PASS=root UV_DB_NAME=uv_test \
  php tests/mysql/run.php
```

`php tests/mysql/run.php` is the single entry point and CI calls exactly that,
once with the server default isolation and once with `UV_DB_ISOLATION='READ
COMMITTED'`.

### Working on a server someone else is using

The suite drops the module's tables to prove the migration installs them, so two
people running it against one database destroy each other's results — which is
exactly what happened twice while the durable scan was being audited, and neither
run could tell a real failure from the other's teardown. The schema is therefore
a parameter:

| Variable | Effect |
| --- | --- |
| `UV_DB_NAME` | the database to connect to. Default `uv_test`. Used as-is when neither variable below is set, which is what CI does. |
| `UV_DB_SCHEMA` | work in this database instead, creating it if it does not exist. Dropped at the end only if the suite created it. |
| `UV_DB_SCHEMA_PREFIX` | mint a private database per run — prefix, process id, random suffix — and drop it at the end. Use this one whenever anybody else might be on the server. |

```bash
UV_DB_SCHEMA_PREFIX=uv_mine php tests/mysql/run.php   # touches nothing of anyone else's
```

`UV_CASES=store,fence` runs a subset while working on one area. CI never sets it.

### Where the assertions live

`run.php` decides the order, the schema and what happens when a case falls over.
Everything it asserts lives in one file per area:

| File | What it proves |
| --- | --- |
| `cases/schema.php` | the migration, and the four UNIQUE keys the design rests on |
| `cases/store.php` | `SqlScanStore` end to end, plus the cross-store contract the fast suite runs against `ArrayScanStore` (`tests/support/`) |
| `cases/slots.php` | the installation-wide worker semaphore, and what a worker says when nobody provisioned one |
| `cases/retention.php` | three clocks, and nothing silently losing a finding |
| `cases/fault.php` | what the store does when the server refuses a write |
| `cases/walk.php` | `RecordManifestSource` over REDCap-shaped tables, including the collation that decides whether a record can be skipped, a record in two arms, and the index the data-table walk reads |
| `cases/dag.php` | one group axis, and the two halves of a run agreeing about a record's group |
| `cases/fence.php` | `SourceFence`: the opening fence, per-record versions, a pruned log, catch-up paging |
| `cases/stamps.php` | `ValueStamps`: the day a value was saved, read from REDCap's log, and a finding's `as_of` |
| `cases/counter.php` | the `@UVCOUNTER` ledger on a real server: `LAST_INSERT_ID(expr)`, a refused claim read as a lost race, the claim fence, then 250 saves from 10 processes at once numbered 1 to 250 with no repeat or gap, the same 20 people screened by 10 processes, and two strata at once |
| `cases/history.php` | `ValueHistory` and `RoleBook`: the saves `@UVWRITEONCE` reads from REDCap's log, and who holds which role |
| `cases/planning.php` | `ScanPlanner`: a project to a frozen manifest |
| `cases/worker.php` | `ScanWorker` against the real store and a real fence |
| `cases/uniqueness.php` | `UniqueFinalizer`: duplicates decided without holding the project |
| `cases/rollup.php` | `RollupBuilder`: the summary, and the two ways a summary lies |
| `cases/promotion.php` | `ScanPromotion`: which terminal state a run has earned |
| `cases/justified.php` | `uv_finding.justified` (`@UVJUSTIFY`): the version-7 migration, the store, the summary and the verdict |
| `cases/counting.php` | one finding count: the panel, the findings page, the file and the summary agree in every run state, with the real finalizer and summary |
| `cases/perf.php` | `ScanService`: how many statements one request sends |
| `cases/cron.php` | the two crons and the reaper Start runs, beside a second connection holding locks |
| `cases/report.php` | the findings read: its query plans, and no project or group reading another's |

Shared machinery is in `support/bootstrap.php` (the check counter, the two
connections, the `ScanDb` and framework stand-ins) and `support/fixture.php` (the
two-project fixture). Neither asserts anything: a helper that can fail a check is
a helper that decides what a case means.

### Two rules a new case has to follow

**Every fixture names its project, and there are two of them.** A case declares
`$PID` and calls `uv_plant_neighbour()`, which builds a second project with a run
and findings of its own through the same store the module uses. This is not
decoration. Two hundred and eighty-six checks against a real server were blind to
the durable scan's project-scoping bug because every one of them ran in a schema
holding exactly one project, where a statement that scopes by project and one
that does not give the same answer. If an assertion counts rows, it has to say
which project it means.

**A case starts on a schema no earlier case touched.** `run.php` drops and
re-migrates everything between cases, so a case may not depend on what another
left behind and a case that exits early cannot shift the next one's expected
values. The old suite truncated a hand-kept list of tables between sections and
the list was never complete. If a case needs to run after another one, that is
shared state in the case rather than a scheduling requirement.

A case that throws fails one check and the rest still run; the throw is reported
with its class, message and line. Add a new case by writing
`tests/mysql/cases/<name>.php` and adding `<name>` to the `$cases` list in
`run.php` — a name in that list with no file is itself a failure, so the list
cannot quietly drift away from the directory.

## Release gate — REDCap Repo submission blockers

None of the items below can be produced by this repository's CI; each one must
be done by a person with the release candidate, and the submission is blocked
until all are done and recorded (date, versions, who ran it):

- [ ] **Public repository + SemVer release.** The GitHub repository is public,
      the release commit carries an annotated `vX.Y.Z` tag matching
      `CHANGELOG.md`, and the release archive downloads anonymously. The CI
      `package` job proves the archive shape; a person must prove the public
      URL.
- [ ] **One number for every build an administrator installs.** Every build
      that goes to a server, a test server included, is a release: its
      first `CHANGELOG.md` heading is a plain `X.Y.Z`, and the tag is `vX.Y.Z`
      with no `-rc.N` or other suffix. The number is above every earlier
      `CHANGELOG.md` version and is not one of the folder numbers that
      `tools/release_reserved_versions.json` lists. A build being tested says
      so in its `CHANGELOG.md` entry, not in its number. CI's `package` job runs
      `node tools/release_version.cjs --tag <tag>` on a tag and fails on any of
      these. Build the archive from the tag, so the folder carries the same
      number and git writes the commit id as the zip comment:
      `git archive --prefix=universal_validator_vX.Y.Z/ -o universal_validator_vX.Y.Z.zip vX.Y.Z`.
      Give the administrator that zip unchanged, and point them to "Version
      numbers" in [`INSTALL.md`](INSTALL.md).
- [ ] **REDCap security scan.** Install the release candidate on the latest
      REDCap, run *Control Center → External Modules → Manage → Module Security
      Scanning*, resolve every real finding, and record the scan output,
      REDCap version, and date. The Repo does not approve modules without a
      current pass.
- [ ] **This checklist executed end-to-end** on a current standard REDCap and
      on the oldest supported LTS, in Chrome, Firefox, and Edge or Safari —
      including the accessibility section with at least one real screen reader.
- [ ] **Performance spot-check** on a large project (1,000+ records, 10+
      configured fields): form save latency and module log growth stay
      acceptable.

Disclose this limitation at submission. The module's own wording is English
only. REDCap gives modules no way to register strings with Multi-Language
Management, and the framework's `tt()` ignores the language on screen, so the
generic messages, notes, save dialogs and configuration errors stay in English. A
rule's own `message` can be translated: written as a map of MLM language id to
text, it follows the language on screen
(`tests/mlm_messages_dom_js.cjs`, `tests/message_i18n_php.php`).

- [ ] **MLM language switch, live.** On a project with MLM and two languages, a
      rule whose `message` is a map shows the text of the language on screen,
      changes when the language is switched on a form and on a survey, and falls
      back to `default` for a language the map does not name. A rule with a plain
      string message shows the same text in every language. Switching sends no
      module request (browser network panel) and changes no field value.

## Install / framework

- [ ] Module enables from Control Center without errors on the target REDCap
      version (the module declares `framework-version: 14`; REDCap ≥ 13.7.0).
- [ ] Project-level enable works and the Configure dialog opens.
- [ ] Configure dialog: add one **Single** rule and one **Pooled** rule. All
      sub-settings render and save correctly in both (the pooled-only settings are
      labeled "Pooled only:", the characters to keep "Pooled, or several ID
      formats:", and all are shown for every rule — confirm the labels are
      clear enough, since `branchingLogic` is deliberately not used inside the
      repeatable sub-settings).

## Configuration channels

- [ ] One rule, many fields: add 3+ fields to a single rule with the picker's
      **+** button — all get the same live validation.
- [ ] Fast entry: type two more field names (comma-separated) into the rule's
      fast-entry box — they validate too; a misspelled name shows a configuration
      error naming it under the rule's fields.
- [ ] Fast entry, ALL names wrong (no picker field): a rule whose fast-entry box
      contains only mis-typed names must NOT vanish silently — a page-level
      "configuration error(s)" notice appears at the top of the form naming the
      unknown fields. Test this as a user with design rights. A user without
      them sees only the errors of fields on the form, and these names are on
      none.
- [ ] `@UVALIDATE` bare tag in a field's Action Tags box → default check runs on
      that field with no module-dialog rule.
- [ ] `@UVALIDATE=verhoeff` → that algorithm runs.
- [ ] `@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","blockSave":"hard"}`
      → regex-only validation with hard block.
- [ ] Bulk: download the data dictionary, put a tag in `field_annotation` for
      several rows, upload → all tagged fields validate after one upload.
- [ ] A malformed tag (`@UVALIDATE={"algoritm":"damm"}`) → configuration error in
      the top-of-form notice naming the bad key (all configuration errors collect
      in that one notice, whatever field type they came from).
- [ ] A field both tagged AND in a dialog rule → duplicate-rule configuration
      error (not two validators).
- [ ] Tag on a radio/dropdown/calc field → the "only works on Text or Notes
      fields" error appears in the top-of-form configuration-error notice (there
      is no text input under a non-text field to attach it to).
- [ ] `@UVALIDATE` appears in the Online Designer's **Action Tags** popup with its
      description (declared in `config.json` `action-tags`).

## Conditional validation (`when`)

- [ ] Dialog rule with **Only validate when** `[specimen_type]='2'` on a form
      where `specimen_type` is a dropdown/radio: with the wrong option chosen,
      an invalid ID shows NO message and a `hard` rule does NOT block the save;
      picking the right option makes the verdict (and the block) appear
      immediately, without leaving the field.
- [ ] Same via the tag: `@UVALIDATE={"algorithm":"verhoeff","when":"[stype]='2'"}`.
- [ ] Checkbox condition `[consent(1)]='1'`: ticking/unticking that one option
      toggles validation live.
- [ ] Condition referencing a field on ANOTHER instrument: the rule follows
      that field's SAVED value (edit it on its own form, save, re-open this
      form). On a brand-new record it reads as empty.
- [ ] SEC-005 — that field's VALUE must not be in the page: View Source on the
      form AND on a survey page, find the `inspire-validator-config` block, and
      confirm it contains no `whenValues` key and none of the referenced
      record's values — only field names, the condition text you wrote, and
      `["const",true|false]`.
- [ ] While the condition is false, an invalid value SAVES and is NOT erased —
      and the module log shows no `invalid-id-saved` entry for it; after making
      the condition true and re-saving, the entry appears.
- [ ] Calc-field ref caveat: a condition on a calc field does not re-evaluate
      the instant the calc silently changes — it refreshes at the next event on
      a watched field or on the validated field itself. Confirm the behavior is
      acceptable for your design (or gate on the calc's inputs instead).
- [ ] Bad conditions are rejected at save time with a clear message: a typo'd
      field name, `datediff(...)`, `[event][field]`, a checkbox ref without its
      `(code)`, an unknown checkbox code.
- [ ] Survey page: the same condition gates the same way for respondents.

## Branched validation (several rules on one field)

- [ ] Two dialog rules on ONE field with mutually exclusive conditions
      (`[stype]='1'` / `[stype]='2'`): flipping the dropdown switches which
      validation applies, live, message and all.
- [ ] Same via two `@UVALIDATE` tags in one Action Tags box.
- [ ] A when-less rule alongside a conditional one acts as the "otherwise"
      branch: it validates exactly when the condition is false.
- [ ] Per-branch enforcement: a *Compulsory* branch blocks the save only while
      ITS condition is true; with the informational branch active the same
      invalid value saves (and is logged by the audit under that branch's
      method).
- [ ] Overlapping conditions engineered to be true at once: the field shows the
      "Validation conflict" notice naming both conditions, the save is NOT
      blocked, and a `uvalidate-unconfigurable` entry (branch conflict) appears
      in the module log.
- [ ] Illegal sharing is rejected at save time in the Configure dialog: two
      when-less rules on one field / identical conditions / single+pooled mix.
- [ ] A dialog rule and an @UVALIDATE tag sharing one field (different
      conditions) work as branches together.
- [ ] The "should end in X" hint is ABSENT by default on a check-character
      error, and appears only for a rule with the suggest checkbox / 
      `"suggestFix":true` enabled.
- [ ] Pooled chips: an invalid member and leftover junk are RED (✗ / ?), a
      repeat-scanned valid ID is AMBER with "(again!)".

## Data-entry form (classic project)

- [ ] Type a correct minted ID → green "verified" message.
- [ ] Change one character → red message naming the CHECK character as the problem.
- [ ] With a format pattern set, type a wrong-shape value → red message naming the
      FORMAT as the problem, with progressive "remaining" guidance while typing.
- [ ] Pooled field: paste several IDs (with and without separators) → one chip per
      member; junk, duplicates, and wrong pool size are each flagged.
- [ ] `blockSave = hard`: saving with an invalid ID is blocked, focus moves to the
      field. `confirm`: a Save-anyway dialog appears. `off`: message only.
- [ ] A field listed in two rules shows the duplicate-rule configuration error
      (in the top-of-form notice) instead of two validators.
- [ ] A catastrophic regex (e.g. `(a+)+`) in the pattern box shows a configuration
      error in the top-of-form notice; the form stays responsive.

## Survey

- [ ] Same verdicts render on a public survey page.
- [ ] `hard` block on a survey: confirm this is acceptable for your study flow (a
      respondent who cannot fix the ID cannot submit — consider `confirm` instead).

## Longitudinal / repeating

- [ ] Longitudinal project: an invalid ID saved on event A is logged with event
      A's id, and a valid ID on event B produces no log.
- [ ] Repeating instrument: save an invalid ID in instance 2 while instance 1 is
      valid → exactly one log entry, `instance = 2`.
- [ ] Repeating event: same check with a repeating event instead of instrument.
- [ ] `@UVDELTA={"vs":"previous-event","maxPct":10}` on a weight (event and
      instance references on): a 15% rise at visit 2 shows a red note
      that says the check does not block saving, the save goes through, and the module
      log has `type: delta`, `reason: up` for visit 2's event. Saving visit 1
      again logs the same finding for visit 2.
- [ ] The same tag after a missed visit: with a weight at visit 1, nothing
      saved at visit 2 and a 15% rise at visit 3, the note at visit 3 ends
      "(the nearest earlier value, at <visit 1's event name>)" and the log
      entry has `vs_found` with that event name. With
      `"previous":"adjacent"` added to the tag, visit 3 shows no note.

## Server-side safety net (API / import / JS-off)

> **Verify this on your instance — do not assume it.** During live testing on
> REDCap 17.0.6, a Data Import Tool import of invalid IDs produced **no** module
> log entry, meaning the `redcap_save_record` hook did not audit that import path
> on that build. Whether it fires for imports/API depends on your REDCap version.
> Run the checks below and confirm the expected log entries actually appear at
> **Control Center → External Modules → View Logs** (module `universal_validator`)
> or by querying `redcap_external_modules_log`. If nothing appears:
> - a `uvalidate-audit-error` entry means the hook fired but the audit hit an
>   error (the message says where) — report it;
> - *no* entry at all means the hook did not fire for that path on your version —
>   treat import/API coverage as unavailable and rely on the client block plus a
>   periodic Data-Quality/export check instead.

Use a new invalid value, or a new record, for each step below. The log holds
one entry for each invalid value at a field of a record, so saving the same
value again writes nothing.

- [ ] Save a data-entry **form** with an invalid ID (rule set to *Informational*
      so the save completes) → a `invalid-id-saved` log entry appears with reason
      `check-character` / `format` / pooled reasons. (This is the baseline: if
      even a form save does not log, the hook is not registering.)
- [ ] Import an invalid ID via **Data Import Tool** → check for the same entry.
- [ ] Write an invalid ID via the **API** → check for the same entry.
- [ ] Save a form with **JavaScript disabled** → check for the same entry.
- [ ] Confirm an `@UVALIDATE`-tagged field is audited on the server too (not only
      dialog-rule fields) by importing an invalid value into a tagged field.
- [ ] `log-values` modes behave as documented: `hashed` (default) stores
      `value_hmac` + raw `record` (no `value_hmac` for a blank, such as a
      required field left empty); `none` stores `record_hmac` and no value;
      `raw` stores both raw; `off` stores no detections. The two hash fields are
      keyed HMACs — the same value gives the same hash within one project and a
      different hash in another project.
- [ ] Audit scope: save an **unrelated instrument** on a record whose validated
      field (on another form) still holds an old invalid value → NO new log
      entry (the audit is scoped to the saved instrument).
- [ ] Force an audit error (e.g. break a rule mid-test) in `none` mode → the
      `uvalidate-audit-error` entry carries `record_hmac`, never a raw record
      id; in `off` mode it carries no record identifier at all.
- [ ] A valid ID via any path produces NO log entry.

## Accessibility (screen reader + zoom)

Run with NVDA or JAWS on Windows (VoiceOver on macOS/Safari if available). The
DOM contract is covered by `tests/a11y_dom_js.cjs`; this section verifies what
assistive technology actually announces.

- [ ] Type an invalid ID, pause → the verdict is announced without moving focus
      (the message region is `role=status`/`aria-live=polite`).
- [ ] The announcement follows the field: focus the input → the screen reader
      reads the current validation message via `aria-describedby`.
- [ ] An invalid field reports "invalid" state (`aria-invalid=true`); fixing the
      value clears it.
- [ ] *Compulsory* block: the dialog is announced, names the field by its
      visible LABEL (not the variable name), and focus lands on the field after
      dismissing.
- [ ] Keyboard only: complete an entry + blocked save + fix + save round trip
      without a mouse.
- [ ] 200% and 400% zoom: messages and chips wrap without loss; nothing needs
      horizontal scrolling on a data-entry form.
- [ ] Pooled chips: junk/duplicate/invalid chips are distinguishable by their
      text marks alone (not color alone).

## Security spot-checks

- [ ] Put `</script><script>alert(1)</script>` in a rule's pattern/strip boxes →
      the settings save is rejected or the string appears fully escaped in the
      page source; no alert anywhere.
- [ ] Put `[<img src=x onerror=alert(1)>]+` as a pattern → the validation message
      under the field shows the text escaped, no alert.
- [ ] Put `(a|aa)+` as a pattern → rejected at settings-save time with a
      catastrophic-pattern message; the form stays responsive.
- [ ] Put `.*.*.*.*.*b` as a pattern → rejected at settings-save time with the
      same message; the form stays responsive. (This polynomial-overlap shape
      passed the pre-`0.5.1` gate and froze the browser tab — SEC-001R.)
- [ ] Configure a pooled rule with lengths `100`–`199` → rejected at save time
      (the work caps allow at most 64-character IDs).
- [ ] Run REDCap's built-in External Module security scan (Control Center) and
      review its findings.

## Durable validation scan — the pilot before it is enabled anywhere

The full live procedure, with numbered steps and the expected result of each,
is [`testbed/scan_live_run_sheet.md`](testbed/scan_live_run_sheet.md). The
boxes below are the release gate it feeds.

The scan ships disabled. Two settings must both be on before anything runs,
the system setting `scan-system-enable-durable` and the project setting
`scan-enable-durable`. Until then the page explains that it is unavailable and
no records are read.

That is deliberate, and this section is the reason. The concurrency and
stability machinery this scan rests on cannot be proved by any mock: the suite
stands up a fake `REDCap` class, so it proves the module's logic and nothing
about whether the real one behaves the way the module assumes. v1.4.0 shipped a
production-inert `@UVUNIQUE` with every mocked test green, because the framework
serves some methods through `__call()` and `method_exists()` answers false for
those. This is the same class of gap, over more surface.

Do the pilot on a copy of a real project, or on a project whose data you can
afford to have read repeatedly.

### Before turning it on

- [ ] The module's database user can `CREATE TABLE`. Without it, migration fails
      closed and the page says so. Confirm that it says so rather than erroring.
- [ ] After enabling, thirteen tables named `uv_*` exist (`docs/INSTALL.md`
      lists them), the module log has a `scan-schema-migrate` entry with ok 1,
      and the page shows the Start button.
- [ ] Turn the SYSTEM switch on and leave the project switch off. The page still
      says unavailable. Then the reverse. Both are required.
- [ ] Record the server's real indexes, which the test fixture only models:
      `SHOW INDEX FROM redcap_record_list` and `SHOW INDEX FROM redcap_data`.
      The record walk needs an index that starts with `project_id, record` on
      each. Without one on `redcap_record_list`, every page of the walk sorts
      the project's record list, and without one on `redcap_data` the
      data-table walk does the same. Send the output with the pilot results.

### One run, watched

- [ ] Start a scan. The phase text moves through *Listing the records to
      check*, *Checking records*, *Checking what changed while it ran*,
      *Looking for duplicate values*, *Building the summary*, *Finished*. A
      phase that never appears is a phase that was skipped, and skipping is
      supposed to be impossible.
- [ ] Close the tab mid-scan. Reopen the page. It says the scan is paused
      and offers Continue, and continuing resumes rather than restarting: the
      record count does not go back to zero.
- [ ] Open the page in two tabs and press Continue in both. The run
      finishes once, and its finding count equals that of a run driven from one
      tab.
- [ ] Press Stop. The run reaches a terminal state within one batch, reports
      *cancelled*, and the project can start a new scan immediately afterwards.
- [ ] Time one batch. A browser batch should take about three seconds. If it
      takes thirty, the adaptive sizing is not reading this server correctly and
      that is worth knowing before a 100,000-record project meets it.

### What it may claim

- [ ] Edit a record while the scan is running. The run still finishes, and
      the record is judged on its new values rather than reported from a
      half-read state.
- [ ] Create a record while the scan is running. The run reads it during
      catch-up, and the total grows by one.
- [ ] Delete a record while the scan is running. The run finishes, says how
      many records were deleted during the scan, and shows no finding on the
      deleted record.
- [ ] On a project with a duplicate value, the finding appears for every
      record in the group, not just one of them.
- [ ] As a user confined to a Data Access Group, start a scan. Only that group's
      records are counted. Confirm no other group's record id appears anywhere,
      on the page or in the file.
- [ ] As a designer who is not an administrator, with Full Data Set on every
      instrument, the scan starts.
- [ ] As a user without Full Data Set export rights, the scan refuses to
      start and says which export level it read. The same user cannot read an
      earlier run's findings or download them.
- [ ] Revoke a user's rights while their run is going. Their next request is
      refused; the run id does not restore access.

### Record what you measured

Elapsed time, peak memory, storage bytes, query counts, retries, and the final
fence. Those numbers are the input to enabling this by default, and an
unmeasured pilot is an opinion.

---

## Validation scan and its report

The report and download checks below (*The report*, the `_INCOMPLETE` file, the
export header) were first written for the synchronous scan of 1.8.8, and since
2.4.0 they apply to the durable scan: a finished run's findings open on the scan
page, and `pages/export.php` downloads them as a CSV.

No mock can prove this section. The suite stands up a fake `REDCap` class, so it
proves the module's logic and nothing about whether the real one behaves the way
the module assumes. Everything below has to be done on a server, on a project
with several instruments, at least one rule of each kind, and at least one
Data Access Group. The run sheet has the steps.

### The page

- [ ] The Validation scan link appears for a design-rights user and is absent
      for one without. Open it directly by URL as a non-design user. It refuses.
- [ ] On a project with no rules, Start is refused with "this project has
      no validation rules, so there is nothing to scan for", and no run is
      reported clean.

### What a scan may claim

- [ ] A run that did not cover the project (stop it partway) does not say
      "Every record was checked", and says "This result does not certify the
      project."
- [ ] The same run's findings on the page show the banner above the table, the
      row saying the scan did not cover the whole project below it, and the
      file name's suffix beside the download link.
- [ ] The same run's download carries `_INCOMPLETE` in the filename, the banner
      on its first line, and an `INCOMPLETE SCAN` data row after the findings.
- [ ] As a user confined to a Data Access Group, the export header's scope line
      names that group.

### The findings page

- [ ] After a run finishes, its findings open under the panel without a
      reload, 50 to a page. "Next page" and "Previous page" move through every
      row once, and the caption names the page.
- [ ] Each filter (Instrument, Reason, Check, Data Access Group) lists "All"
      and then values with counts that add up to the report's total; picking
      one shows only its rows and starts on page 1.
- [ ] Two filters that match nothing say "No findings match these filters."
      and no row is shown.
- [ ] With every value shown, a value holding `<b>` or `=1+1` shows as typed,
      as text.
- [ ] Every control is reachable with Tab and works with Enter or Space.

### The report

- [ ] The download produces a file that opens in Excel as columns, not as one
      cell of HTML. Check the first bytes are the BOM and a `# ` line, not
      `<!DOCTYPE`, and that the last line is `# export_complete=1`.
- [ ] The Instrument column is populated on a classic project and on a
      project with a repeating event. This is where a wrong implementation
      shows blanks, because the context's own instrument is null in both.
- [ ] Event column is absent on a classic project and present on a longitudinal
      one. Data Access Group column is absent when the project has no groups.
- [ ] The What is wrong column reads as a sentence for every row. Any row
      whose *Wording from* column says `fallback` is a rule with no authored
      message and no catalog entry; note the reason code so one can be added.
- [ ] Set a rule's Rule label in the dialog; it appears in the Rule name
      column.

### Values and redaction

- [ ] With `scan-value-storage` left at its default (locations only), no value
      appears anywhere, and the Value column is still present so the omission is
      visible rather than silent.
- [ ] Set it to redact Identifiers, mark a field as an Identifier in the Online
      Designer, run again: that field's value is withheld while other fields
      still show values. A required-blank shows no value, because there is none.
- [ ] Set it to show every value and run again: values appear.
- [ ] Put a value longer than 255 bytes in a field and confirm the report cuts
      it and says so.
- [ ] Set log-values to the strict record-id mode and confirm the report's
      record ids are hashed there too. The report must not contradict the audit.

### Capability degradation

The module probes what the installation supports rather than assuming it. These
confirm the probes match reality on this build.

- [ ] Compare `php/ScanCapabilities.php`'s verdicts against the server: are event
      names, DAG names and repeat metadata actually resolvable here?
- [ ] If any probe reports unavailable, confirm the report shows the raw key
      (event id rather than a name) and says a column is degraded — never a blank
      that looks like an absent value.
