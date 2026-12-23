# Historical changelog and development notes

This archive preserves the detailed changelog as it stood before release-history reconciliation on 2026-09-18. The former `1.11.0`, `2.0.0`, and `Unreleased` headings were development milestones, not separately published Git tags. Their changes are consolidated into `2.1.0-rc.1`. Version headings in this archive are not evidence of a published release.

The notes of 2.1.0-rc.1 to 2.3.4 moved here unchanged from CHANGELOG.md on 2026-12-23, to keep the module package small.

See [CHANGELOG.md](CHANGELOG.md) for the current release notes, upgrade requirements, and verification status. Historical claims below describe the state at the time they were written.

---

## 2.3.4 — 2026-10-28

**Old time zone names work on servers without `tzdata-legacy`.** A project that saved a name such as `Asia/Calcutta` as its `@UVWINDOW` time zone keeps it on a Debian 13 or Ubuntu 26.04 server that lacks that package. Install it as the folder `universal_validator_v2.3.4`. Nothing in the database changes from 2.3.3.

### Fixed

- **An old time zone name stopped applying on servers without the `tzdata-legacy` package (WIN-4 again, Low).** The "Time zone for @UVWINDOW" setting accepts the backward-compatible IANA names, such as `Asia/Calcutta`, `US/Eastern` and `Europe/Kiev`, so a name saved before it was renamed keeps working (WIN-4, 2.3.0-rc.3). PHP knows those names when it carries its own time zone database. The Debian and Ubuntu packages of PHP read the system's database instead, and Debian 13 and Ubuntu 26.04 put the old names in a separate package, `tzdata-legacy`. On such a server without that package, a project that had saved an old name got the server's "today" and "now" for `@UVWINDOW`, with no message, and the next save of its module settings refused the name. Found when GitHub's `ubuntu-latest` runner moved to Ubuntu 26.04 and the WIN-4 checks of 2.3.3 failed in CI on every PHP version.
  - `php/timezone_links.json` maps the 151 links of tzdata 2026e to the zone each one names now, and `php/ClockZones.php` uses it. A name PHP knows is used as it is. For any other name the module opens the zone that name stands for now, then any other name of that zone, so `Europe/Kyiv` also works where PHP knows only `Europe/Kiev`. The map is read only when PHP does not know a saved name.
  - The map was written from Ubuntu's copy of tzdata 2026e, which keeps 11 old names as zones of their own: `CET`, `CST6CDT`, `EET`, `EST`, `EST5EDT`, `HST`, `MET`, `MST`, `MST7MDT`, `PST8PDT` and `WET`. Debian's `tzdata-legacy` holds these too, and a server without it refuses them as before. A city name such as `Europe/Brussels` or `America/New_York` works everywhere.
  - `tools/build_timezone_links.php` writes the map from a `tzdata.zi` or from the IANA source files. It does not ship.
  - Tests: `tests/clock_zones_php.php` (30 checks: the map, a server without the old names, the lookup order, an unreadable map) and 6 new checks in `tests/window_module_php.php`, 2 of which fail on 2.3.3.

### Changed

- **CI installs `tzdata-legacy`.** The `php-parity` job runs `tests/clock_zones_php.php` once before it installs the package, so on Ubuntu 26.04 the old names go through the map, as on a server without it. Every suite after that runs with the package, as on a server that has the old names.

## 2.3.3 — 2026-10-27

**2.3.0-rc.3, accepted live, released under a plain version number.** This build holds everything in 2.3.0-rc.3 and two changes on top: release tags are plain `vX.Y.Z`, and the save alert says when a lookup is held by the server's limit. Its number is 2.3.3 because the test server already runs rc.1 to rc.3 in folders named v2.3.0 to v2.3.2. Install it as the folder `universal_validator_v2.3.3`. Upgrading from 2.3.0-rc.2 or earlier applies schema version 6 and adds the cron `uv_lookup_index`, as rc.3 does; from rc.3 nothing in the database changes.

Live acceptance of rc.3 on chpr-redcap.org (REDCap 17.0.6), 2026-10-26 and 2026-10-27, all passed (`reports/deploy/LIVE_TEST_v2.3.0-rc.3_results.md`):

- pid 149: Enter and every save button held by a hard block (LIVE-1, REQ-6); check characters with characters outside printable ASCII caught by the save audit (VAL-1, VAL-15), each finding logged once (PRF-9); the save confirm with one label a line (L1); configuration errors kept off the public survey (LIVE-2) and other forms' errors shown only to designers (LIVE-4, designer side); invisible and full-width characters and number checks (LIVE-5); the lookup limit holding a blocking save (UNQ-3); `@UVUNIQUE` lookups; and the rc.2 chart findings, the median-only chart's axis (F1) and the table caption above the rows (L2).
- pid 151: Enter on a hard `@UVRANGE` limit, and `@UVEXISTS` found and not found.
- pid 81, 328,501 to 328,600 records: `@UVUNIQUE` lookups answered in 356 to 1,013 ms once the field's index was built. The first lookups, before the cron had built it, took about two to three minutes in all, as designed for a field over 20,000 rows.

Not checked live: the cron's own record of its runs, which no web page shows, and LIVE-4 for a user without design rights.

### Fixed

- **The save alert said a lookup held by the server's limit was "still being checked" (Low).** When the server refuses a `@UVUNIQUE` or `@UVEXISTS` lookup because the session asked more than 60 times in a minute (UNQ-3), a rule that blocks holds the save and the field says it could not be checked. The alert at Save added " (still being checked)" to that field, as it does for a lookup on its way. It now adds " (not checked yet: too many checks in the last minute)" (`QRID_THROTTLED_NOTE`). The note stays while Save's own question about that value is out, and a real answer or a new value clears it. Found in the live UNQ-3 test of rc.3. Tests: `tests/unique_dom_js.cjs` (2 new checks), `tests/exists_dom_js.cjs` (1) and `tests/save_guard_enter_dom_js.cjs` (1); all four fail on rc.3.

### Changed

- **Release tags are plain `vX.Y.Z` from this build on.** External Modules reads a module's version from its folder name. The `-rc.N` tags of the 2.3.0 candidates gave folders that the test server's administrator renamed by hand: rc.1 to rc.3 run there as v2.3.0, v2.3.1 and v2.3.2, numbers no tag carries, and the first upload of v2.3.2 held rc.2's files. `tools/release_version.cjs` reads the version from this file. On a tag it refuses a suffix, a tag that differs from the first version heading, a number not above every earlier version, and the folder numbers listed in `tools/release_reserved_versions.json` (2.3.0 to 2.3.2). CI's `package` job runs it and now requires `CHANGELOG.md` in the package. `docs/INSTALL.md` tells administrators to keep the folder name, shows how to see which build a folder holds, and lists the test server's renamed folders. The README no longer names a release candidate; it still said 2.1.0-rc.1. Tests: 30 checks in `tests/release_version_js.cjs`, which CI runs.

## 2.3.0-rc.3 — 2026-10-25

**The fixes of the 2026-10-21 adversarial review, and lookups that stay fast on large projects.** Pressing Enter in a text field no longer saves a form past a hard block (LIVE-1, Critical), and the review's other findings are fixed, from High to Low, except the durable scan's half of EXS-5 (it still builds its `@UVEXISTS` index in each work request), which waits with the rest of the scan work. `@UVUNIQUE` and `@UVEXISTS` answer from a value index the module keeps: 29 to 45 ms at 400,000 records on the test server, where a read of the field took 33 to 39 s. Upgrading applies schema version 6 (four new tables) when the module is enabled or upgraded or its system settings are saved, and adds the cron `uv_lookup_index`. Live acceptance on a development project is pending.

Three findings of the 2026-10-21 live chart test of 2.3.0-rc.2 on chpr-redcap.org pid 149 (one Medium, two Low), and findings of the 2026-10-21 adversarial review (`reports/adversarial-review-2026-10-21.md`), starting with the Critical LIVE-1. One new rule option, `@UVASSERT` `"exact"` (with its Configure dialog box), and a value index for the live `@UVUNIQUE` and `@UVEXISTS` lookups: schema version 6 adds four tables, and one new system setting turns the index off.

### Fixed

- **Pressing Enter in a text field saved the form past a hard block (LIVE-1, Critical).** On a REDCap 13 to 17 data-entry form, Enter in a text field runs a keydown handler that blurs the field and calls `dataEntrySubmit(...)` itself. That function ends in `document.form.submit()`, which fires no submit event, and no save button is clicked, so the guard never ran. On REDCap 17.0.6, pid 149, a `@UVALIDATE` field with `"blockSave":"hard"` and a wrong check character was saved this way; the three save buttons were held. Barcode scanners send Enter after each scan. Scripts and jQuery `.trigger("click")` on a save button reached the same function, because jQuery runs the inline onclick before the native click (REQ-6 of the review).
  - The engine now replaces `window.dataEntrySubmit` with a wrapper that runs the same guard first (`QRID_guardDataEntrySubmit`). A held save returns `false` and REDCap's function never runs. REDCap's handler looks the function up as a global when Enter is pressed, so the wrapper is in front of every caller. On a page still loading, a function defined after the engine is wrapped on `DOMContentLoaded` or `load`; a loaded page without it is left alone.
  - A "confirm" rule asks once. A save-button click the guard let through goes on to the button's onclick, `dataEntrySubmit(this)`, in the same task, and the wrapper does not judge it again. The guard's internal function now returns whether the save may go on.
  - Surveys were not affected: REDCap ignores Enter there.
  - Tests: `tests/save_guard_enter_dom_js.cjs` (39 checks; 21 fail on rc.2) drives the REDCap keydown shape (blur, then `dataEntrySubmit`) for hard and confirm rules, a value typed a moment before Enter, a lookup still in flight, a click followed by its onclick, and a function defined while the page loads.
- **The save-time audit and the scan passed any `@UVALIDATE` value with a character outside printable ASCII (VAL-1, High).** `CheckCharacter::validateSingleField` returned "valid" before any pattern or check ran, even on a rule with no pattern. `FC1-0589` followed by a Cyrillic `С`, a bad ID behind a byte-order mark, or a value with a zero-width space was saved with no `invalid-id-saved` entry and no scan finding, while the browser blocked it. The check math now always runs. Each alternate's format test answers yes, no, or "cannot tell": the server cannot tell only when the value has a character outside printable ASCII and the pattern uses a construct that JavaScript and PCRE read differently for it (`.` against CR, U+2028 or U+2029; `\s` or `\S` against a no-break space, U+2000 to U+200A, U+3000 or U+FEFF; a literal or escape outside printable ASCII). The server then tries both answers. When they give the same verdict it stands; when they do not, the value goes in a `uvalidate-unconfigurable` entry that asks for a manual check, never a pass. An astral character counts as two units, as it does in the browser.
  - The audit trimmed with PHP's `trim()` and the browser with `String.prototype.trim()` (VAL-3, Medium). A good ID followed by a no-break space or U+3000 was a false finding, and a value of only such spaces was audited. `CheckCharacter::browserTrim` removes the browser's set, in the single and pooled verdicts and in the blank test of `findingsCheck`.
  - A PCRE engine error on a single field read as "valid" and on a pooled field as "unconfigurable" (VAL-10, Low). A single field now reports it as not checked, in the same `uvalidate-unconfigurable` entry.
  - The browser refuses a single value over 512 UTF-16 units; the server had no cap (VAL-12, Low). It now files a finding with the reason `too-long`, worded in `php/messages/catalog.json`. A catastrophic or uncompilable pattern is still "unconfigurable" first, as the browser refuses the rule before it reads a value.
  - Tests (VAL-1): new `tests/value_parity_fixture.json` (147 rows: edge whitespace, characters outside printable ASCII, `.`, `\s`, `\S`, negated classes, astral characters, the length cap), run by `tests/value_parity_dom_js.cjs` through the engine and by `tests/value_parity_php.php` through the server twin, which also locks `browserTrim`, `jsLength` and `dialectSplits`. `tests/hook_php.php` checks the save hook end to end; two of its checks pinned the old pass and now expect the browser's verdict. Before the fix 66 of 105 whitespace probe pairs split; after it none do, and five seeded fuzz runs (31,868 cases) agree.
- **Conditions read a comma decimal, or a number with an exponent, as text (AST-1, High; AST-3, Medium).** `[hb]>=5` held the save on a correct `12,5` in a `number_1dp_comma_decimal` field, and the audit and the scan logged it; `9,5` against `15,0` ordered by bytes; `2.5E1` failed `[x]<=100`. `@UVRANGE` and the lookups already read these fields as numbers. Every condition now does too (`@UVASSERT`, every `when`, branch selectors, the `@UVREQUIRED` condition, extended references): a field validated as an integer or a number, a calc and a slider are read as the number they hold before they are compared (`Logic::numberValue`, `Logic::numberMark`). A Text field without number validation is read as typed, as before.
  - The server passes the project's map of number fields (`conditionNumbers`) to `Logic::evaluate` and `Logic::fold`; an off-page value baked into a live comparison is baked as the number (`15,0` as `15.0`). The page gets the same map for its own fields as `numberMarks`, read by `QRID_logicValue`. `TemporalRules` reads a saved value of another event or instance the same way.
  - Upgrade note: a rule on a comma-decimal field that compared a decimal value now gives the right verdict, so findings it logged before may stop, and a `when` that never applied may now apply.
- **The documented double-entry recipe accepted different IDs (AST-2, High).** `=` compares two numbers by value, which is right for measurements and wrong for identifiers: `@UVASSERT="[id]=[id_confirm]"` passed `00123` confirmed as `123`, `1002` as `1002.0` and `+237677123456` as `237677123456`, on the page, in the audit and in the scan, and `"caseSensitive":true` did not help. New `@UVASSERT` option `"exact": true` (in the Configure dialog, "compare exactly" on a Constraint rule): `=` and `<>` in the `assert` compare the trimmed values character for character, never as numbers and never with case folded; the ordered operators read it as case-sensitive. The rule's `when` keeps its `caseSensitive` flag. `Logic::EXACT` and `QRID_WHEN_EXACT` are the text mode; a test is folded for the page in this third mode too. `"exact"` on another tag is refused. The README, the user guide, the examples guide, `config.json` and the site's `@UVASSERT` page now write every double-entry recipe with `"exact":true` and say that `=` compares numbers by value.
  - Tests: `tests/when_fixture.json` gains 18 rows (`numbers` maps and `expectExact` verdicts), run by `tests/when_php.php` and `tests/when_js.cjs` in a fifth role; the old engine fails 37 JS checks. `tests/constraint_dom_js.cjs`, `tests/hook_php.php` (audit, dialog box, page config), `tests/crossform_php.php` (the baked off-page number) and `tests/annotation_php.php` (the option's grammar) cover the rest. `tests/registry_php.php` pins `exact` in the branch and client keys.
- **A save straight after a silent change judged the old verdict (REQ-3, High; AST-7, Medium; VAL-6, Low).** Before it reads the flags the save guard asks each item to re-judge itself, because a calc, REDCap's radio "reset" link or a script changes a value without an event. The `@UVREQUIRED`, `@UVASSERT`, single and pooled `@UVALIDATE` items had no `__qridRecheck`, so their verdict was as old as the last event. A person who typed a weight and clicked Save at once saved a blank note that `@UVREQUIRED={"when":"[bmi]>30","blockSave":"hard"}` required: the change made REDCap's `calculate()` rewrite the BMI, and the click reached the guard before the 400 ms poll. A field filled from script was held once although it held a value. The four items now re-judge at save, as the window, range, choices, unique and exists items already did.
  - Tests: `tests/silent_change_dom_js.cjs` saves at once after a calc or a script changed a value, for each of the four (4 of its checks fail on the previous engine).
- **A required field hidden by branching logic held the save (REQ-1, High).** `@UVREQUIRED` asked only whether the value was blank. REDCap hides a field whose branching logic is false, leaves it out of its own required check and erases its value on save. With `"blockSave":"hard"` the alert named a field nobody could see, so a record where the branch was closed could never be saved from the form; with `confirm` every save asked. The audit and the scan logged a missing value for every such record. The user guide said such a field "stays silent".
  - The page: a field whose row (`#<field>-tr`) is hidden, by branching logic or `@HIDDEN`, is not required (`QRID_fieldHidden`). There is no notice and the save goes through. The engine wraps REDCap's `doBranching` (`QRID_onBranching`), so the notice comes back as soon as the row is shown, and the save guard asks again at save. The test stops at the field's row, so an embedded field is judged by the row it sits in. The save guard applies it to every mode: a field the person cannot see never holds the save, its notice stays, and the audit still sees the value.
  - The audit and the scan read the field's branching logic in the condition dialect (`branchingOf`, `branchingShows`) and skip a blank field while the logic is false; the fields the logic reads join the read set (`requiredBranchingRefs`). Logic outside the dialect (functions, smart variables, `[event][field]` prefixes), or logic over a value the context could not resolve, leaves the field unchecked and is logged as `uvalidate-unconfigurable`, never as a finding. A field hidden by `@HIDDEN` alone is still audited.
  - Upgrade note: records where branching logic hid a required field stop logging `required-blank`. A blank field whose branching logic the dialect cannot read now logs a rule problem instead of a finding.
- **A blank `@READONLY` radio held the save (REQ-2, High).** The exemption for read-only fields asked whether the field's anchor was read-only. For a radio, yes/no or true/false field the anchor is the hidden mirror input, which `@READONLY` leaves enabled while it disables the options. Only `@UVCHOICES` read the options. One test now serves every factory and the save guard (`QRID_fieldLocked`): the anchor, the `___radio` and `__chkn__` options, a checkbox's visible boxes and an autocomplete dropdown's text box. The guard asks it again at save, because REDCap may apply `@READONLY` after the engine bound the field.
- **A `when` over a field answered on an earlier survey page read that field as blank (REQ-4, High).** On a survey shown one section per page REDCap renders only the current page's fields, but the module treated every field of the instrument as on the page. Page 2 got `[consent]='1'` as a live reference to a field it did not have: a respondent who consented could skip a required phone number, and with `[consent]<>'0'` one who declined was held. On a survey the page config now treats the fields of other pages as off-page (`surveyPageFields`), as it already treats the fields of another instrument, and settles comparisons over them from the saved response. The page is `$_GET['__page__']`, which REDCap sets before it draws the page, and the pages follow the dictionary as REDCap splits them at section headers. Without a page number, or on a one-page survey, nothing changes. This covers every mode's `when` and every `@UVASSERT` test; the examples guide's advice to keep a `@UVCHOICES` controlling field on the same page is withdrawn.
  - Tests: new `tests/required_pages_php.php` (21 checks; 7 fail without the fix) covers the audit and the scan with branching logic over a radio, a checkbox and a number, logic the dialect cannot read, and the survey page config on pages 1 and 2, without a page number, with a page that does not exist and on a one-page survey. `tests/required_dom_js.cjs` adds 26 checks: hidden rows for hard and confirm rules, `doBranching` showing and hiding the row, `@HIDDEN`, an embedded field, a constraint on a hidden row, a `@READONLY` radio, a radio locked after the engine bound it, a constraint on a locked radio and an autocomplete dropdown.
- **`"scope":"dag"` gave a record in no group three different answers (UNQ-1, High).** The page check and the save audit compared a record in no Data Access Group with the records of every group, the Validation scan refused the rule, and the README said records in no group form one group of their own. All three now follow the README, and records in no group are compared only with each other. A record not saved yet belongs to its user's group, as `@UVEXISTS` already reads it, so a new record made by a user in no group is compared with the ungrouped records. `findCollision` settles the group before it reads and `collisionIn` compares it as a value, with no group as `''`; the scan keys ungrouped records as `''` in its duplicate groups and its lookups.
- **A `with` field collected in another event read as blank (UNQ-2, High).** With `site` on a form of another event, `SP-9` at site 1 and `SP-9` at site 2 were duplicates on the page and in the audit, while the scan refused the rule the configuration had accepted. A `with` value is read from the same entry as the tagged field, so the rule is now refused when it is read (`withPlacementProblem`, in the Configure dialog and in the annotations): a `with` field collected in no event that also collects the tagged field, and a `with` field on a repeating instrument the tagged field is not on. A `with` value on another form that the module cannot read for one record (missing, ambiguous or not readable) makes the page answer "could not check" and the audit log a rule problem, instead of comparing a blank.
- **The lookup limit turned a hard block off (UNQ-3, High).** The page asked the server after every pause in typing, so a 9-character ID cost 9 requests, and the limit of 60 lookups a minute per session, shared with `@UVEXISTS`, ran out within a few records. Past the limit every answer was an error, the page showed nothing and a known duplicate was saved (live, pid 149).
  - The page now asks on change and blur, and Save asks first, as `@UVEXISTS` does. Typing clears the old answer.
  - An answer the server cannot give shows the amber "Could not check whether this value is already recorded just now", with its reason, on staff forms, and never blocks. Before, the notice went away. A failed read on the server now answers "not known" with a reason for staff, not "free".
  - A throttled answer is the exception. `unique-check` and `exists-check` flag it (`"throttled": true`), and a rule that can block holds the save until the server answers again ("The save waits until it can be checked"), which is at most a minute later because a refused lookup does not count toward the limit. Save asks again. Surveys are never held and show nothing, as before.
- **Each save read the whole project once per `@UVUNIQUE` field (PRF-1, High).** The save audit now reads the tagged fields of all the save's unique rules once per scope and event (`beginUniqueAudit`, `sharedCollisionRead`), and each rule finds its candidates in that one result before it compares them (`collisionInShared`). On a mocked project of 20,000 records, a form with 1, 5 or 20 unique fields went from 1, 5 or 20 whole-project reads to 1, and the module time per save from 125, 589 and 3,227 ms to 78, 309 and 1,269 ms. A miss on the page still reads the project; the indexed lookup is planned with PRF-2 and UNQ-7.
  - Tests: new `tests/unique_scope_php.php` (27 checks; 14 fail on the previous server) covers the `dag` scope in the page check, the audit and the scan, the `with` placement refusals, the throttle answer and the shared read. `tests/unique_dom_js.cjs` adds 19 checks (16 of its 90 fail on the previous engine): no request while typing, the notice for an error, a failed read, a throttle and no answer in time, the hold on a throttle and its end, and surveys. `tests/exists_dom_js.cjs` adds 7 checks for the throttle hold (5 fail on the previous engine). `tests/hook_php.php` and `tests/exists_php.php` change the checks that pinned the old `dag` reading and the old throttle answer.
- **On a survey with enhanced choices, `@UVCHOICES` hid nothing a respondent could see (CHO-ENH, High).** With the survey option "Enhanced radio buttons and checkboxes", REDCap draws each radio or checkbox choice again as a button (`<div class="enhancedchoice"><label comps="field,code,1">`) and hides the original list. The filter hid only the original option rows, so every button stayed on the page and a hidden choice could be clicked and saved. The filter now hides and shows each choice's button with its row (`QRID_enhancedChoiceButtons`). A button is matched by its `comps` attribute, field first and code last, or by its `for` attribute, which names the radio or the checkbox. The buttons are read at every draw, and a radio or checkbox field draws once more when the page has loaded, because REDCap builds them when the page is ready.
  - Showing a choice set `display` to `""` on its row (CHO-4, Low). That would have brought REDCap's hidden original list back beside the buttons, and it re-showed any row another script had hidden. `QRID_choiceDisplay` keeps the display a row or button had before the filter hid it and gives back only that.
  - This rests on the markup the reviewer read from REDCap 17.0.6's survey code; it has not been run on a live survey with the option on (the REDCap session had expired).
  - Tests: `tests/choices_dom_js.cjs` adds 10 checks (7 fail on the previous engine): radio buttons matched by `comps`, a button of another field with the same code, the original rows staying hidden, a selected hidden choice, checkbox buttons matched by `for`, a button built after the bind, and a row hidden by something else on a plain form.
- **The docs promised that an import or an API write refills `@UVRANGE` returned values (RNG-1, High).** The README, the examples guide and `config.json` said the save writes the z-score and the other returned fields "also for an API or import save". The module writes them from `redcap_save_record`, which REDCap did not run for a Data Import Tool import on 17.0.6 (live, pid 149), so an imported or corrected weight kept the z-score of the old one and nothing reported it. The texts now say the fields are filled on a form or survey save only, and the README's scan section no longer calls the save-hook audit of imports "version-dependent".
  - The Validation scan now finds such fields. For a mode whose values come from the record itself (`php/modes.json` `"returns"` `"scanCompare": true`, set for `@UVRANGE`), it works out what the next save would write and reports each returned field that holds something else, as `type: range`, `reason: returned-stale`, "Returned value out of date". It writes nothing. Opening the form and saving it writes the current values. The test is the one the save makes before it writes (`returnedDiffers`), so `7.70` is not out of date when the save would give `7.7`. With the project setting "@UVRANGE returned values" checked, the fields are the project's to fill and the scan does not compare them. `@UVEXISTS` values come from other records and are not compared.
  - Tests: `tests/growth_return_module_php.php` adds 10 checks (5 fail on the previous server): an imported weight, matching values, the same number spelled another way, a record imported without its returned values, an emptied weight, an emptied sex, the project setting, and the label. `tests/registry_php.php` pins `scanCompare`.
- **A survey page's source stated saved values of staff-only forms, and every configuration error of the project (AST-5, Medium; LIVE-2, Medium; CHO-6 and WIN-3, Low).** The server settles a condition over another form to its answer, but the survey page config kept the condition text beside it: `"when":"[hiv]='1'"` with `"whenAst":["const",true]` gives the saved HIV result to anyone who opens the page source of a public survey link. `snapshotFields` named the field read, and a rule deferred as a whole still shipped its settled answer, which the page never reads. The public survey of pid 149 carried 90 configuration errors of other forms, with field names, choice codes and conditions; only those of modes with server keys had their text replaced. `deferredWhy`, `windowFromOpWhy` and `windowNotFutureOff` named other fields, the repeating layout and time zones.
  - On a survey page, `ModeRegistry::clientShape` now applies `php/modes.json` `common.surveyShape`: `deferredWhy` is dropped; `snapshotFields` and `growthChartWhy` keep only that they are there (the page tests nothing else); a condition whose AST is sent gets the text `(condition)`; and a rule deferred as a whole gets `(condition)` with `["const", true]`, a constant no saved value chose, since a constraint without a test would be a set-up error. The window mode declares `windowFromOpWhy` and `windowNotFutureOff` staff-only.
  - A survey page keeps only the configuration errors of its own fields, of the current page on a survey shown one section per page (`rulesOnInstrument`), each cut to type, fields and the generic text of `surveyShape.configErrorText`. The page showed none of the others.
  - Staff forms keep the full config. The page judges the same way: it evaluates the ASTs, and showed none of this text on a survey.
  - Tests: new `tests/survey_shape_php.php` (24 checks; the previous server fails 7 and then stops at the missing `surveyShape`) covers the settled gate, the deferred test, saved values that differ, the staff form, the errors of page 1, page 2 and a survey without a page number, the window diagnostics and the branches. `tests/constraint_dom_js.cjs` adds 6 checks that the engine judges the survey-shaped config as before. `tests/hook_php.php`, `tests/range_module_php.php` and `tests/registry_php.php` pin the new shape; `tests/growth_chart_fixture.json` is regenerated (the survey page's three condition texts).
- **A space or a line break around "=" dropped every setting of a tag (VAL-2, Medium).** The annotation reader took a tag's value only when "=" came straight after the tag, and only when the value came straight after "=". `@UVALIDATE = {"blockSave":"hard","pattern":"FC[1-9]-[0-9]{4}[0-9A-Z]"}`, `@UVALIDATE= luhn` and a JSON value put on the line after `@UVALIDATE=` all read as the bare tag: the default Mod 37,36 check, no pattern, no save block, and no configuration error. On a project whose IDs are Mod 37,36 nobody would notice that the hard block and the pattern were gone. `AnnotationRules::extractTagsDetailed` now skips spaces and tabs before "=" and any whitespace after it, for every tag of the module. "=" followed by nothing, or by the next tag, is still an empty value, which each tag judges as before (`@UVEXISTS=` still asks where to look). The compatibility parser `parseFieldAll` reads through the same function now, so it reports the same reading errors.
  - Tests: `tests/annotation_php.php` adds checks for a space before and after "=", a tab, a line break before a JSON value, the same on `@UVUNIQUE` and `@UVASSERT`, an empty value, a bare tag followed by another tag, a word after a bare tag, and the two parsers agreeing (7 fail on the previous parser).
- **The pattern guard admitted patterns that froze the browser (VAL-4, Medium; SEC-4, Low).** Both twins of the catastrophic-pattern guard took any required character between two unbounded quantifiers as fixing the split between them. In `.*-.*-.*-.*-.*X` each "-" is also matched by ".", so on a run of dashes the browser tries every placement: one check on 200 dashes took 5.65 s. `[A-Z0-9-]*-[A-Z0-9-]*-…`, `[^X]+-[^X]+-…` and `[\w.]+_[\w.]+_…` behaved the same. The server was safe behind PCRE's backtrack limit; the browser has no such limit.
  - A third stage (`QRID_polyOverlap`, `CheckCharacter::polynomialOverlap`) follows a chain of unbounded quantifiers whose classes overlap, joined by atoms that may match nothing or that the quantifier before them also matches, and refuses three or more in one chain. Two, as in `.*x.*`, still pass, since they take at most n × n steps on the 512-character cap. A required character the quantifier before it cannot match still fixes the split, so `[A-Z]+-[A-Z]+-[A-Z]+` passes.
  - The guard used to delete every escape before it read the pattern. That dropped `\w` from a class body, so `[\w.]+_` read as `[.]+_` and passed, and it let the quantifier after `\d` or `\.` attach to the atom before it, so `\d+-\d+-\d+` and `[0-9]+\.[0-9]+` were refused. `QRID_riskyEscapes` and `CheckCharacter::riskyEscapes` now read `\d`, `\w` and `\s` as their ASCII classes, `\D`, `\W`, `\S` and an escaped metacharacter as any character, and any other escaped symbol as itself. Upgrade note: a field whose pattern has three or more such quantifiers in a chain now shows the configuration error, and its values are no longer tested against the pattern until it is rewritten.
  - The refusal message gives `.*-.*-.*` as an example, and the user guide's guard section and Appendix D describe the new shape.
  - Tests: `tests/risky_patterns.json` adds 12 risky and 7 safe patterns, run by `tests/risky_js.cjs` (207 checks) and `tests/risky_php.php` (222 checks); the previous guard fails 22 in each. `tests/risky_js.cjs` now also times every safe pattern against 512 dashes and 512 underscores.
- **A date in a condition written the way the form shows it was compared as text (AST-4, Medium).** Conditions compare values as REDCap stores them, so `[dob]>='01-01-2000'` on a D-M-Y field compared `1990-06-15` with `01-01-2000` as text and passed every date before 2000, on the page, in the audit and in the scan. The `@UVEXISTS` `where` condition already refused such a rule when it was saved; `assert` and every `when` had no check. `conditionKindProblem` (the `where` check, now told which condition it reads) runs over every condition key in the annotations, in the stored project settings and in the Configure dialog's save gate. It refuses a date, datetime, time or minutes-and-seconds literal not written the stored way, a literal with a decimal comma compared with a number field, and two compared fields of different kinds (a date and a datetime, a date and plain text). Two number fields with different decimal marks stay allowed in `assert` and `when`, which read each number by its own mark; `where` still refuses them. Upgrade note: a rule with such a comparison now shows a configuration error and checks nothing until it is rewritten.
  - Tests: new `tests/condition_kinds_php.php` (28 checks; 15 fail on the previous server) covers the three channels, a nested condition, a `@UVREQUIRED` `when`, the comparisons that stay allowed and the `where` decimal-mark refusal.
- **A module tag inside REDCap's `@IF(...)` applied whatever the condition said (AST-6, Medium).** The annotation reader found every tag in the text and did not read `@IF`, so `@IF([site]='1', @UVASSERT={...,"blockSave":"hard"}, '')` held the save at every site. The module still does not read `@IF`, and a module tag inside `@IF(...)` is now refused with a configuration error that points to `"when"`. A bare tag there may end at "," or ")", as REDCap writes it; outside `@IF` a tag still ends only at "=", whitespace or the end. Parentheses in quoted text are skipped, and an `@IF` that is never closed covers the rest of the annotation. The README and the user guide say so.
  - Tests: `tests/annotation_php.php` adds 9 checks: a JSON `@UVASSERT` with parentheses and an apostrophe in its message, both branches of an `@IF`, bare tags ended by "," and ")", lower-case `@if`, a tag after the closing parenthesis, an unclosed `@IF`, the word "@IF" in a message, and the compatibility parser.
- **Trimming a long value took seconds in the browser (AST-8, Medium).** `QRID_whenTrim` trims both sides of every comparison and the blank tests of `@UVASSERT`, `@UVREQUIRED` and `@UVCHOICES`. It used `/^[ \t\r\n]+|[ \t\r\n]+$/g`, whose second branch is tried again from every space of a long inner run: one check of a Notes value with 80,000 inner spaces took 3.8 s, and a saved value of another form baked into the page reached every user who opened it. `QRID_whenTrim` and `QRID_isMissingCode` now scan from each end, as `QRID_lookupTrim` already did, and the `@UVREQUIRED` and `@UVCHOICES` factories call `QRID_whenTrim` instead of their own copies of the regex. The set of characters trimmed is unchanged (PHP's `trim($v, " \t\r\n")`, and `trim()`'s default set for missing data codes).
  - Tests: `tests/when_js.cjs` times a comparison over 80,000 inner spaces and checks the trimmed set; `tests/missing_codes_dom_js.cjs` checks a code inside NUL and vertical tab and times the ID check on the same value. The previous engine fails both timings.
- **Each page of a multi-page survey logged the required fields of the pages after it (REQ-5, Medium).** REDCap runs the save hook on every page a respondent leaves, and the audit judged the whole instrument, so Next on page 1 logged `required-blank` for every blank `@UVREQUIRED` field on page 2 and later, and so did Save & Return Later. The log never withdrew them, so a reviewer could not tell a real miss from a page turn. On a survey save the audit now judges the rules of a mode marked `"surveySave": "complete"` in `php/modes.json` (`@UVREQUIRED`) only when the instrument's status (`<form>_complete`, read with the rule's fields) is Complete, which REDCap sets when the respondent finishes. A status it cannot read leaves them judged, as before. A data entry save is judged as before, and the scan still lists blank fields of open responses.
- **Previous Page and Save & Return Later were held by a blank required field (REQ-7, Medium).** The save guard treated every `submit-btn-save*` button as a save of the finished page, so a respondent could not go back a page or leave with Save & Return Later while a hard `@UVREQUIRED` field was blank; REDCap's own required flag allows both. On a survey page the server now sends `partialSave`, which holds the button names of `php/modes.json` `common.partialSaveButtons` (`submit-btn-saveprevpage`, `submit-btn-savereturnlater`) and the rule types that wait for a complete response. The guard reads which button asked for the save (the clicked button, a form submit's `submitter`, or the button passed to `dataEntrySubmit`, a jQuery object included) and does not let those types hold a save that does not finish the response. Every other `submit-btn-save*` button still holds, and so does any value check, because the page's values are saved either way. Rules now carry their type to their factory (`cfgFor`). The button names were read from REDCap's survey markup by the reviewer and need confirming live; `docs/testbed/LIVE_TEST_PLAN.md` has the steps.
- **The page, the audit and the lookups had three definitions of blank (REQ-8, Medium).** The page trimmed space, tab, CR and LF; the audit used PHP's `trim()`, which also strips NUL and vertical tab; `@UVUNIQUE` and `@UVEXISTS` also strip the no-break space. A no-break space pasted into a field (Alt+0160), an ideographic space or a zero-width space satisfied a hard requirement and was saved as the answer, while an imported NUL or vertical tab was a finding in the audit and not on the page. `Logic::isBlank` and its twin `QRID_isBlank` are the one test of `@UVREQUIRED` on the page, at save, in the audit and in the scan: a value is blank when it holds only spaces, tabs, line breaks, NUL, vertical tab, form feed, no-break spaces, the Unicode spaces U+1680, U+2000 to U+200A, U+202F, U+205F and U+3000, the line and paragraph separators, or the invisible U+200B to U+200F, U+2060 and U+FEFF. A value that is not valid UTF-8 holds something. The lookup keys are unchanged. Upgrade note: a required field holding only such characters now shows the notice and, in the audit, a `required-blank` finding.
  - Tests: new `tests/blank_fixture.json` (30 rows), run by `tests/required_dom_js.cjs` through the page factory, by `tests/required_pages_php.php` through the save audit and by `tests/lookup_php.php` through `Logic::isBlank`. `tests/required_pages_php.php` adds the open and completed survey response, a status it cannot read, a data entry save and the survey page's `partialSave`; `tests/save_guard_enter_dom_js.cjs` adds 12 checks for the two survey buttons by click, submit and `dataEntrySubmit`, Next and Submit still held, a wrong ID still holding Previous Page and a data entry form without `partialSave`. `tests/registry_php.php` pins the waiting modes. The previous code fails 18, 17 and 10 of these checks.
- **A "Not used before" answer was never asked again at Save (UNQ-4, Medium).** Save asked again only about an "already recorded" answer 30 seconds old or more, so a value typed when the page opened and saved in another record twenty minutes later passed the live check. Save now asks again about any answer 30 seconds old or more, and the guard holds the save until the answer comes. A re-ask that gets no answer keeps the earlier one, so an old *not used before* still lets the save through. The README and the user guide now call the live check advisory.
- **A survey respondent could ask about an opted-in field of another instrument (UNQ-5, Medium).** The unauthenticated branch checked the opt-in, the Identifier flags, the `also` fields and the throttle, and not that the tagged field is on the survey being taken. The link to a public screening survey could test the tokens of an invitation-only one. The endpoint now answers "not enabled on surveys" unless the field is on the request's instrument (`onSurveyInstrument`), and a request with no instrument gets no answer.
- **A new record's tentative id was left out as "this record" (UNQ-6, Medium).** On an auto-numbered new-record page the record id is REDCap's guess. When another user saved a record under that id with the same value, the page check skipped it and said *not used before*, and REDCap then saved this page under the next id. A page drawn for a record that does not exist yet now carries `newRecord`, the engine sends it, and the endpoint compares with every saved record. A request without the flag (a page an older engine drew) leaves the record out as before. A forged flag only widens the comparison.
- **A survey caller who dropped the session cookie got ten times the documented rate (UNQ-8, Medium; SEC-3 and EXS-7, Low).** `surveyRateLimited` charged every caller with a session to the sessioned bucket (6,000 a minute per project), and a fresh session per request never met the per-session limit of 30. A session now counts as sessioned only once its first check is a minute old (`SESSION_HISTORY`; the time is kept in the session, on the server). Until then its checks count in the 600 bucket. A caller who rotates the cookie gets 600 a minute, about 28 hours for a six-digit space. One who keeps two hundred sessions open past their first minute can still reach 6,000 (about 2.8 hours), and the code comment that called the 6,000 cap "a day and a half" now gives both figures. The survey budget of 60 whole-field reads a minute still covers misses only: a value another record holds is settled by a filtered read.
- **Every staff miss and every save exported the tagged fields of every record (UNQ-7, PRF-2, Medium).** A *not used before* answer was confirmed by a `getData` of the tagged, `with` and `also` fields for all records: at 100,000 records a 115 MB array and 0.4 s of comparison, per answer and per save. The page check of a signed-in user and the save audit now read the (record, field, value) rows of the tagged and `also` fields from the project's data table, one field at a time, and keep the records whose value has the lookup key (`Scan\FieldValues`, `collisionCandidates`). A miss needs no further read. A hit builds only those records through `getData` and compares them as before, so the answer does not change. A survey keeps its order (the filtered read settles a hit without spending the read budget) and confirms a miss from the table within its budget. Where the table cannot be read, or the framework answers the read with false, the export answers as before.
  - The table is the one `redcap_projects.data_table` names, allowlisted as `redcap_data[0-9]*`, resolved as the scan's walk resolves it. With `field_name IN (?, ?)` MySQL 5.7 and 8.0 read every row of the project through `(project_id, record, field_name)`. One statement per field reads through `(project_id, field_name)` on all four engines.
  - Tests: new matrix case `tests/mysql/cases/field_values.php` (10 checks on MySQL 5.7 and 8.0 and MariaDB 10.5 and 10.11) runs the reader over a table with REDCap's own indexes, asserts each statement's plan, and checks the neighbour project, an event, a failed read and a table it cannot name. `tests/unique_scope_php.php` (47 checks) answers the data-table read and runs every check twice, with the table and, in a second process, without it; the previous server fails 9 checks with the table and 3 without. It adds a miss that builds no record, a hit that builds one, a number field, an `also` field, the record itself, the event scope and the save audit, and the UNQ-6 checks (a flag sent as `true` or `"1"`, no flag, the page config for a new and a saved record). `tests/hook_php.php` adds UNQ-5 (another instrument, the respondent's own, no instrument) and rewrites F7 for the session history (a fresh session, one a minute old, one less, a start time in the future, the rotation, both caps). `tests/unique_dom_js.cjs` adds an older *not used before* asked again and blocked, one asked again with no answer in time, and the `newRecord` payload; 7 of its checks fail on the previous engine.
- **A radio field with many options cost quadratic work per change (CHO-1, Medium).** The choices filter looked up each code's option by walking every radio of the field, and read the field's value once per code. A 400-option radio cost 160,803 element visits per controller change, and a click runs the check three times. The filter now reads the field's radios once per check and its value once, and writes an option row's display only when it changes. The same change costs 804 visits. Tests: `tests/choices_dom_js.cjs` counts the visits at 50 and 400 options and the writes to a row already hidden (2 of its 3 new checks fail on the previous engine).
- **A lookup's returned value could be a code the field's own `@UVCHOICES` filter hides (CHO-2, Medium).** With `@UVEXISTS` `return` into a dropdown that `@UVCHOICES` filters, the page left the field empty and said so, and the save then wrote the hidden code, which the choices audit logged at once as `hidden-choice`. A valid answer the field held was replaced by a value nobody saw. The save now judges the target field's choices rules in the context the value goes to, as the audit judges them (`returnedChoiceText`), and leaves the field empty when they hide the code. The page treats a radio whose row the filter hid like a dropdown's parked option, so it no longer ticks the hidden code either. A code that only `@HIDECHOICE` hides is still written by the save.
- **A `from` date that could not be resolved dropped `notPast` with the window (WIN-1, Medium).** A `@UVWINDOW` rule with `notPast` and no `notFuture`, counted from a date on a repeating form that the rule does not name an instance of (or an extended reference that cannot be resolved), was deferred whole. The page neither judged nor held a date before today, and told staff it was not checked after saving either. Only `notFuture` kept the rule live, because the mode registry's `withholdIf` named one rule key. `withholdIf` may now be a list, and `@UVWINDOW` lists `windowNotFuture` and `windowNotPast` (`php/modes.json`, `ModeRegistry::withholds`). With either one, only the `from` date is withheld. The page judges and blocks `notPast` as set, the window part never blocks, and the audit logs a past date as `past`. A window with neither is still deferred whole. Tests: `tests/window_module_php.php` (3 of its new checks fail on the previous server) and `tests/window_dom_js.cjs`.
- **A saved `notFuture` date that was in the future on its save day showed a green "OK" (WIN-2, Medium).** A date of 2026-10-10 saved on 2026-10-09 and opened again on 2026-10-11 showed "OK" on the form, while the audit of the next save logged `future` (as of the save day) and the scan reported it. The page judged the unchanged value against today, and the audit against the day it was saved. `notFuture` fields are now listed in `windowSaved`, and an unchanged value is treated like the other parts judged against a day: a date after today is still flagged and still holds the save, since it was after its save day too, and a date that passes shows nothing. A new or changed value is judged in full against today, as before. Tests: `tests/window_dom_js.cjs` (3 of its new checks fail on the previous engine) and `tests/window_module_php.php`.
- **A user in a Data Access Group never got "not found" from `@UVEXISTS` (EXS-1, Medium).** A miss was kept only when the request had seen a record of another group. When every record was in the caller's group, or REDCap confined the caller's reads to it, every miss answered "could not check", which never blocks, and the audit logged a rule problem in place of a violation. A lookup now asks the project's data table which records hold the value (`existsCandidates`, `Scan\FieldValues`). REDCap does not confine that read, so a value saved nowhere is "not found" for everyone. A value saved only in a record the caller cannot read is found when the rule tests only the value, without naming the record; with `match`, `where` or `return` it answers "could not check". The same holds for a record-ID lookup. When the data table cannot be read, the old rule applies.
- **A rule with `return` exported every record on every lookup and save (EXS-4, Medium).** `findExisting` skipped the narrowed read for such a rule and read every entry; a plain rule's "not found" read the searched field of every record. At 20,000 records each lookup returned 20,000 records. A lookup now reads the records the data table names and judges them as before (`existsFromTable`, `existsRecordFromTable`). A plain "not found" reads no record, and the save of a record with a `return` rule reads a handful. The full read stays as the fallback. A survey keeps its narrowed read and its budget, and reads the table in place of the full read; a survey rule with `where` keeps the full read, so the number of reads does not tell a filtered value from an absent one.
- **The durable scan rebuilt each `@UVEXISTS` index in every work request (EXS-5, PRF-5, Medium).** The index lives in the module object, and each work request is a new one; it exported the searched fields of every record in chunks of 2,000. A rule with no `match` and no `where` (one searched field, or a record ID) is now indexed from the data table, one statement per field and one for the group rows, with no export (`existsIndexFromTable`, `Scan\FieldValues::eachRow`). Each work request still reads the field once; a rule with `match` or `where` still exports. Keeping the index for the life of the run needs a scan-store table and is not done here.
- **The page rewrote returned fields on a locked or read-only form (EXS-2, Medium).** The lookup made as the page opens filled the fields a rule returns to, without asking whether the person may change the form. A locked record showed values its database did not hold. The page config now carries `formReadOnly` when the user's rights to the form are read only, or the form (this event and instance) or the record is locked (`redcap_locking_data`, `redcap_locking_records`). `QRID_writeReturned` then writes nothing, for `@UVEXISTS` and `@UVRANGE`, and an amber line says when the entry found holds other values than the ones shown.
- **A save wrote returned values into a form the person who saved could only read (EXS-3, Medium).** Saving the form of a `match` field re-judges the rule, and its values were written as that person into the rule's own form, with only read rights checked. `auditRule` now keeps out every returned value whose form the saver may not change (rights 1 or 3, `returnsBarred`), for every mode that returns values. Where such a value would have changed the record, `applyReturns` logs one rule problem that names the form.
- **An `in` field on the tagged field's own form was never seen unsaved (EXS-6, Medium).** A household head typing their own ID in `[hh_id]` and `[hh_ref]` was told "not found" (blocked under `"blockSave":"hard"`), while the audit after the save found the value in the record itself. The rule now carries `existsSelfIn`, the page sends what that field holds, the search leaves the record being edited out, and the page's value counts for it (`existsSelfAnswer`). A rule with `match`, `where`, `return` or `event` answers "could not check" when only that record holds the value.
  - Tests: `tests/exists_table_php.php` (58 checks; 26 fail on the previous server) asks each lookup with the data table and without it and compares the answers; `tests/exists_return_dom_js.cjs` (6 of its new checks fail on the previous engine); `tests/mysql/cases/field_values.php` checks `eachRow` and its plan on the four database engines.
  - Tests: `tests/exists_return_php.php` adds a hidden code, an answer the field held, a `when` that is false and then true, and a filter that hides another code (4 fail on the previous server). `tests/exists_return_dom_js.cjs` adds a radio target whose row the filter hid (2 fail on the previous engine).
- **Length/height-for-age scored a length measured standing as a length (RNG-3, Medium).** WHO's software adds 0.7 cm to a length measured standing under 731 days, and takes 0.7 cm from a height measured lying from 731 days, before it scores length/height-for-age. The module scored the value as typed, while the guide said its z-score was WHO's. On pid 151 a girl of 600 days measured standing at 73.0 cm scored -3.14, past WHO's cut-off of -3 for severe stunting; WHO Anthro gives -2.91.
  - A growth rule takes `"measured":{"field":"[measured]","lying":"1","standing":"2"}`, the field that says how the child was measured and its code for each way. `who-lhfa` then corrects the measurement. `who-wfl` and `who-wfh` correct the length or height in `by`: 0.7 cm more on weight-for-length for a child measured standing, 0.7 cm less on weight-for-height for one measured lying. The two calcs the guide used for them are no longer needed. A blank position, or a code that is neither, corrects nothing, as in WHO's software.
  - The correction is data. An index entry's `position` (`data/references/index.json`, checked by `GrowthReference::positionProblem`) says what it corrects, by how much, and from or below which age. A reference of your own can carry one, and every other reference refuses `measured` with a configuration error. BMI-for-age scores a BMI, which the module cannot correct, so the guide shows the calc that corrects the height first.
  - The z-score, the percentile and the chart's point use the corrected value. Returned bounds and values at a z-score or percentile stay the reference's. The page reads the position as it reads the other inputs (live, saved or withheld), and a saved position with a saved length sends only the rows at the corrected length.
  - Upgrade note: a rule without `measured` scores as before.
  - Tests: `tests/growth_fixture.json` gains `position` cases, run by `tests/growth_php.php` and `tests/growth_js.cjs`, which also pin the review's two children (-2.91 and -3.20) and the guide's boy on weight-for-length (-3.16). `tests/growth_module_php.php` covers the grammar, the dictionary, the page and the audit. `tests/growth_dom_js.cjs`, `tests/growth_return_module_php.php`, `tests/growth_return_dom_js.cjs` and `tests/growth_chart_dom_js.cjs` cover the page note, the returned values and the chart. The guide's new examples run through `tests/docs_examples_php.php` and `tests/docs_examples_js.cjs`.
- **A `when` over a comma-decimal field is now pinned (RNG-2, Medium).** The review found `[age_years]<5` comparing "4,5" as text, so a child got the adult limits. The fix for AST-1 already gives `when` the project's number map on the server and on the page. `tests/range_module_php.php` and `tests/range_dom_js.cjs` now check a branched rule with "4,5" and "12,0".
- **A growth chart that drew only narrow lines cut off normal values.** `ugc_head` in the live fixture draws the median alone. For a girl of 12 months its y axis ran from 32 to 46 cm, so 46.0 cm (z-score 0.81) sat on the top frame and 47.0 cm (z-score 1.55) drew as the "outside the chart" arrow, while the tooltip called the child usual. The axis was sized from the drawn lines and the band only (`QRID_chartYRange`). A chart of measurements now spans at least the reference at z-scores -2 to 2 over the ages it shows, as a chart of z-scores already spans -3 to 3.
  - `GrowthCurve::build` computes that reference per sex (`GrowthCurve::EXTENT_Z`, 2) and returns it as `extent`, simplified to the tolerance of the lines. A side is left out when the drawn curves reach past it at every row, so a chart of percentiles 1 to 99, of z-scores -2 to 2 or wider, or with a band at -2 and 2 sends nothing more. `attachGrowthCurves` adds `extent` to a sex's curves only when a side is sent. The engine adds it to the polylines the y axis is sized from and draws none of it.
  - It is built on the server because the page's copy of the reference table holds only the rows a saved age needs, so the browser cannot always work it out across the window.
  - The floor sits at 2 because 2 is the line of the WHO charts' usual range, and a chart of percentiles 3 to 97 (z-scores ±1.88) keeps nearly the axis it had; 3 would squeeze its curves into about 60% of the plot. A point beyond 2 may still draw as the arrow, and is unusual by then.
  - The simplification counts the extent in each window's y range, as the browser does, so the error bound still holds and a narrow chart needs fewer points for its lines. Per sex on `who-wfa`, the median alone took 59 points and now takes 30, plus 61 for the extent; percentiles 3 to 97 took 152 and now take 150, plus 61.
  - For the girl of 12 months the head chart now runs from 30 to 50 cm. The boy's was already 30 to 50 and does not change. `docs/action_tag_validation_examples.md` and the site's `@UVRANGE` page describe the new floor.
  - Tests: `tests/growth_curve_php.php` measures the error bound with the extent on every bundled reference and both sexes, the median alone included, and checks which sides are sent. `tests/growth_chart_module_php.php` checks the payload and the live fixture's head chart, and adds a `median` page to `tests/growth_chart_fixture.json`. `tests/growth_chart_dom_js.cjs` draws that page with points at z-scores 1.5 and -1.5 at 10 and 365 days, all inside the plot on an axis that spans the reference at -2 to 2; without `extent` the point at 1.5 and 365 days is the arrow, as on rc.2. Run sheet K6 and K12 in `docs/testbed/RANGE_LIVE_ACCEPTANCE.md` check the axis and the points live.
- **The save dialog could read one field label as two fields.** The "Validation FAILED for:" confirm and the "Cannot save yet" alert joined the labels with ", ", so "Arm circumference (cm), Weight (kg), a span past the reference" named two fields and read as three. Each label now has its own line after a bullet. A label's own line breaks are already folded into spaces when it is read. `tests/silent_change_dom_js.cjs` checks both texts.
- **The chart's table caption sat under the rows on REDCap 17.** Its Bootstrap sets `caption { caption-side: bottom }`. The engine now sets the caption's `captionSide` to `top` through the element's `style` object, as it styles the rest of the table, so a strict `style-src` still allows it. `tests/growth_chart_dom_js.cjs` checks it.
- **A tag name inside another tag's value made a rule (VAL-7, AST-9, REQ-11, Low).** The parser took a module tag's name wherever it stood, when a space, `=` or the end of the annotation followed it. A `"message"` that named `@UVREQUIRED`, `@DEFAULT='see @UVALIDATE rules'` and an e-mail address such as `x@UVREQUIRED now` each made a rule nobody wrote: a default Mod 37,36 check on a plain text field, or a second required rule. A tag now starts the annotation or follows whitespace, or the closing quote, brace or parenthesis of another tag's value; inside `@IF(...)` it may also follow `(` or `,`. A name inside the quoted, `{JSON}` or `(...)` value of any action tag, REDCap's own included, is text of that value (`AnnotationRules::valueSpans`). A value that never closes hides nothing after it. The user guide says so beside its `@IF` note.
  - Tests: `tests/annotation_php.php` (7 checks; 3 fail on the previous parser).
- **`@UVALIDATE={"type":"required"}` made a rule of another tag (VAL-9, Low).** The tag passed its `type` through, so `"required"`, `"unique"` or `"constraint"` gave an `@UVREQUIRED`, `@UVUNIQUE` or `@UVASSERT` rule under `@UVALIDATE`. A `type` other than `single` or `pooled` is now a configuration error. Tests: 4 checks in `tests/annotation_php.php`; 3 fail on the previous parser.
- **A pooled rule could leave no ID length to try (VAL-8, Low).** `"idMinLen":1,"idMaxLen":1` with a check algorithm was accepted, but the pooled parser tries no length shorter than the check character plus one, so the rule could never read an ID. A pooled range whose maximum is below that length is now refused, and the message names the least length. A regex-only rule has no check character and keeps a length of 1. Tests: 4 checks in `tests/annotation_php.php`; 2 fail on the previous parser.
- **The server and browser pattern gates disagreed (VAL-5, Low).** A backtracking verb such as `(*ACCEPT)`, a named back-reference `\k'name'` or `\k{name}`, an octal `\o{...}`, a reference `\8` or `\9`, and a class range that starts or ends at a shorthand escape (`[\d-z]`) passed one gate, and failed or read as other characters in the other runtime. `CheckCharacter::usesPcreVerbOrRef` and its twin `QRID_pcreVerbOrRef` now refuse them in both, with a message that names them. An escaped `\(*`, an escaped `\\8` and a `-` at either end of a class (`[\d-]`) are still accepted. Tests: `tests/risky_patterns.json` gains 8 refused and 5 accepted patterns, run by `tests/risky_php.php` and `tests/risky_js.cjs`.
- **Named groups were refused as "catastrophically backtracking" (VAL-11, Low).** The backtracking check rewrote `(?:`, `(?=`, `(?!`, `(?<=` and `(?<!` to a plain group but not `(?<name>`, so its `?` read as a quantifier. `(?<site>[A-Z]{2})(?<num>[0-9]{4})` is now accepted in both runtimes, as the README already said. Tests: 2 patterns in the `safe` and `dialect_accept` lists of `tests/risky_patterns.json`, and 1 check in `tests/annotation_php.php`.
- **A refused rule on a survey said "logged" and logged nothing (VAL-15, Low).** The survey notice for a rule with a configuration error says "a configuration issue has been logged for the study team", but the save audit skipped such rules without an entry. On each save of a form the audit now writes one `uvalidate-unconfigurable` entry for each refused rule with fields on that form, its `why` starting "configuration error:". The user guide says so. Tests: `tests/hook_php.php` section 0 (2 checks); `tests/growth_module_php.php` and `tests/exists_return_php.php` leave these entries out of their own counts.
- **Two browser messages named the wrong cause (LIVE-5, Low).** A value with a full-width digit, an accented letter or an invisible character left by a copy and paste failed a check rule as a check-character typo. The single verdict now says the value holds a character that is not allowed in an ID and asks for it to be re-typed, before it looks for a near miss. Text such as `abc` in a number field failed a constraint such as `[dose]<=100` with the rule's own message ("above the maximum"); the notice now says "This value is not a number." Tests: `tests/constraint_dom_js.cjs` (3 of its checks fail on the previous engine).
- **A Missing Data Code in a referenced field held correct records (AST-10, Low).** `[end_date]>=[start_date]` with the start marked `UNK` compared `2024-02-01` with `unk` as text and hard-blocked the save, and the audit and the scan logged it. The user guide's way out, `[start_date]<>'UNK'` in `when`, was refused on a date field as a date not written as Y-M-D. A `[field]` that holds one of the project's Missing Data Codes now gives no answer to `<`, `>`, `<=` and `>=`, as a blank field gives none, so the caller's polarity decides: an `@UVASSERT` test passes, a `when` or a branch does not apply, and an `@UVEXISTS` `where` entry does not count. `=` and `<>` read the code as written, and on a date, time or number field a literal that is one of the project's codes is accepted beside them. `Logic::evaluate`, `Logic::fold` and `AnnotationRules::existsWhereHolds` take the codes; the page reads them from `missingCodes` (`QRID_whenCodeCompared`). An off-page coded field this user may read settles a live comparison to its "no answer" constant. An event or instance reference still reads the code as written, on the page and on the server alike. REDCap's own branching logic, which the module reads to tell whether a field is shown, is left as REDCap reads it.
  - Tests: `tests/when_fixture.json` gains 13 `codes` rows, run by `tests/when_php.php` and `tests/when_js.cjs` (13 fail on each previous twin). `tests/missing_codes_php.php` checks the audit, the scan, the configuration gate and the page's folded test (4 fail on the previous server), `tests/missing_codes_dom_js.cjs` the live page (3 fail on the previous engine), and `tests/exists_where_php.php` the `where` test.
- **A field compared with itself, and a value cut by its own quote mark, were not named (AST-11, Low).** `[h]>[h]` is never true and `[h]=[h]` always is, yet both were accepted, so a rule built on one blocked every save or checked nothing. Both parsers now refuse a comparison of a reference with itself and say so. `@UVASSERT="[h]='a' or [h]="b""` ended at the second `"` and was refused with "the condition ends where a [field] or quoted value was expected"; a quoted value of any module tag that is followed at once by more text (not a space or the next tag) is now refused with a message on the quoting that points to the other quote mark or the tag's JSON form.
  - Tests: three new `errors` rows in `tests/when_fixture.json`, five checks in `tests/annotation_php.php`. `tests/when_fuzz.json` is regenerated: its 342 self-comparisons are now refused by both runtimes.
- **A save with no instrument logged every unopened form's required fields (REQ-10, Low).** With no saved instrument the audit put every rule in scope, so a required field on a form nobody had opened was logged as `required-blank`, while the scan asks a required rule only where its form was started. The audit now leaves required rules to the scan on such a save, the event and instance rules included. Which REDCap paths call the hook without an instrument is not known. Tests: 2 checks in `tests/required_pages_php.php` (1 fails on the previous server).
- **The required-field test was quadratic in a run of spaces (REQ-9, Low).** The review measured 2.9 s per test at 60,000 inner spaces. The single blank test of REQ-8 (`QRID_isBlank`) reads the value once from each end, which already fixed it; `tests/required_dom_js.cjs` now times five checks of a 200,002-character value and one of 200,000 line breaks.
- **The confirm dialog called an empty field a failed validation (REQ-13, Low).** When every field it lists is an empty required field, it now opens with "These fields are still empty:"; a list with any failed check still opens with "Validation FAILED for:". Tests: 2 checks in `tests/required_dom_js.cjs` (1 fails on the previous engine).
- **The read filter's charset test let a trailing line break through (UNQ-10, Low).** `collisionFilterLogic` checked a value with `/^[A-Za-z0-9 ._:\/-]+$/`, whose `$` also matches before a final line break, so `abc` followed by one passed and was inlined into the filter logic. `findCollision` trims every value first, so nothing reached it; the pattern now carries the `D` modifier. Tests: 1 check in `tests/hook_php.php` (fails on the previous server).
- **The page blocked a save the server would not flag when a hidden choice was also a Missing Data Code (CHO-3, Low).** The audit leaves a field that holds one of the project's Missing Data Codes alone (`php/modes.json` `"missingCodes":"skip"`), but the choices filter on the page judged it like any other code. Where a code such as `NA` is both a choice and a Missing Data Code and the filter hides it, a `hard` rule blocked the save. The page now leaves such a field alone too, and its field test answers null. Tests: 5 checks in `tests/missing_codes_dom_js.cjs` (3 fail on the previous engine).
- **A dropdown whose options were replaced showed every choice twice (CHO-5, Low).** The filter kept the option nodes it first saw. When a script or another module replaced them with new nodes, the next filter change put the old nodes back beside the new ones, half of them with old labels. The filter now treats an option that left the select without being parked as a sign the list was replaced: it forgets the old nodes, takes the old hidden ones out of its parking select, and works on the new list. Tests: 7 checks in `tests/choices_dom_js.cjs` (5 fail on the previous engine).
- **"Cannot save yet" left the focus on the page body for radio and checkbox fields (CHO-9, Low).** Every mode's guard focused the field's anchor, which on a radio or checkbox field is a hidden mirror that cannot take the focus. The guards of `@UVASSERT`, `@UVREQUIRED`, `@UVWINDOW`, `@UVRANGE`, `@UVCHOICES`, `@UVUNIQUE` and `@UVEXISTS` now share one target (`QRID_focusTarget`): the checked option, else the first option on show, and on a dropdown with REDCap's autocomplete its text box. Tests: 6 checks in `tests/choices_dom_js.cjs` (3 fail on the previous engine).
- **Set-up errors were labelled "ID-check configuration error", and a dropdown's went only to the top of the form (CHO-10, Low).** The region under a field serves every mode, so it now reads "Validator configuration error". It found its field with a lookup that skips `<select>`, so a dropdown's error was listed only in the page-level notice. A dropdown now takes the region at the end of its cell, which keeps the select next to the element REDCap's autocomplete puts after it. Tests: 5 checks in `tests/choices_dom_js.cjs` (all fail on the previous engine).
- **A backward-compatible time zone name stopped applying without a word (WIN-4, Low).** The "Time zone for @UVWINDOW" setting accepted only the names in `DateTimeZone::ALL`. A name saved while it was current, such as Europe/Kiev before tzdata 2022b made it an alias of Europe/Kyiv, was then dropped on every read, and today became the server's date. The setting now accepts every name PHP builds, the backward-compatible ones included (`ALL_WITH_BC`): US/Eastern, Asia/Calcutta and Europe/Kiev set the clock and save. Tests: 3 checks in `tests/window_module_php.php` (all fail on the previous server).
- **Negative and zero window bounds read badly (WIN-7, Low).** The staff note under a date printed each bound with its sign, as "(-7 to -7 minutes from now)" and "(0 to 0 hours from now)", and the scan report said "The window opens -30 days from today.". Both now name each bound: "(7 minutes before now)", "(now)", "The window opens 30 days before today.", "21 to 35 days after [visit_date_bl]", "no earlier than [dob]". The page and the report share one wording (`QRID_windowSpanLabel`, `TemporalLogic::spanLabel` and `windowDetail`), locked by the new "spans" cases of `tests/window_fixture.json`. A report of a run made before this release keeps its old sentence. Tests: 14 fixture cases in `tests/window_js.cjs` and `tests/window_php.php`, 4 checks in `tests/window_php.php` and `tests/window_module_php.php`; 6 wording checks in `tests/window_dom_js.cjs` follow the new text.
- **A period counted from a datetime field was refused on a date field (WIN-8, Low).** `@UVWINDOW={"from":"[dose_at]","period":"month"}` on a date field was refused with "a window counts a date from a date", although a period reads only the day of its `from` date, and the same period from a written datetime was accepted. A period may now count from either kind of date field; a window in days or other units still needs the same kind. Tests: 3 checks in `tests/window_module_php.php` (2 fail on the previous server).
- **A zoomable growth chart could draw curves simplified for no zoom (RNG-5, Low).** Charts that draw the same curves share one set under one key, which has no zoom term. A chart with a fixed span, which never zooms, built the set first at zoom 1, and a zoomable chart of the same curves then drew them up to 1.43 plot units off at its deepest zoom, where 0.5 is the stated tolerance. The set is now built for the deepest zoom any chart that shares it needs, and is built again when a later chart needs more. Tests: 3 checks in `tests/growth_chart_module_php.php` (1 fails on the previous server).
- **The growth table cap did not count copies of a few saved ages (RNG-6, Low).** A copy limited to the ages a page reads weighed nothing against "pageTables", on the idea that only a few rows travel. Two rules reading one reference at saved ages far apart carry every row between them: 1,731 of 1,827 rows per sex for ages of 92 and 1,820 days, and seven such copies put 575 KB on a page capped at four tables. Such a copy now weighs the share of each sex's rows it carries. Tests: 4 checks in `tests/growth_php.php` (2 fail on the previous server).
- **A cached engine could read a config written for another version (QUA-7, Low).** Neither the page config nor `js/engine.js` stated a version, and the script URL stayed the same when a release candidate was redeployed under the same module folder, so a browser could run an old engine against a new config. The config now states `configShape` (`UniversalValidator::CONFIG_SHAPE`), the engine declares the same number (`QRID_CONFIG_SHAPE`), and on a page whose config states another the engine checks nothing and shows a notice to reload without the cache; on a survey only the console says so. The script URL carries `?v=` with the shape and the file's time and size. Tests: 3 checks in `tests/hook_php.php` pin the two numbers equal and the URL, and 7 in `tests/config_notice_js.cjs` drive the engine with each shape.
- **Without mbstring the save audit died part way (COMPAT-1, Info).** The module calls `mb_*` and `ctype_*` functions without a guard. On a PHP build without mbstring every save logged `uvalidate-audit-error`, and the scan died inside a batch. `ScanCapabilities::missingExtensions()` now names the missing ones. Enabling or upgrading the module and the first save of each request write one `uvalidate-missing-extension` entry, the save audit stops before it reads the record, and the Validation scan page refuses with the extension's name. Tests: 4 checks in `tests/hook_php.php`, 3 in `tests/scan_service_php.php` and 3 in `tests/scan_capabilities_php.php`.
- **The save audit logged a standing violation again on every save (PRF-9, Low).** It wrote one module log row per finding and never checked what the log already held, so the log grew by violations times saves and stopped being a list of problems: one save of a 500-tag form wrote 249 rows, and the next save of the same values 249 more. Each `invalid-id-saved`, `uvalidate-not-evaluated` and `uvalidate-unconfigurable` entry now carries a keyed `fingerprint` of what it reports, and an entry whose fingerprint the log holds is not written again. The log is read once per request for each record (by `record`, or by `record_hmac` in the none mode) and for each instrument for rule problems. In the none mode the fingerprint leaves the value out, as the entry does. A log that cannot be read is treated as empty, so nothing is lost. Tests: 7 checks in `tests/hook_php.php` (6 fail on the previous server).
- **Each rule armed its own late-render observer and timer, and the silent-change poll never stopped (PRF-6, Low).** Every factory's `boot()` installed a MutationObserver on the page body and a 500 ms retry timer. On a page that lacks a rule's field, a multi-page survey for one, 1,000 tags kept 232 observers and 233 timers alive for 10 s, and each DOM change ran 232 callbacks. The poll for values written without an event ran every 400 ms for the life of the page, about 10 ms a tick at 1,000 tags. All rules now share one timer and one observer (`QRID_lateAttach`), with the same 20 tries of 500 ms each. The poll stops after 25 ticks (10 s) in which no value changed and starts again on the next input, change, click, key or focus on the page. Tests: 12 checks in `tests/silent_change_dom_js.cjs` (4 fail on the previous engine).
- **The record walk listed a record in two arms twice, and its data-table fallback sorted the whole project for every page (PRF-8, Low).** REDCap's record index holds one row per arm, so a record in arms 1 and 2 came back twice in one page and went on the manifest twice; a page of one record hid this, because the boundary skip caught the copy. Each page now keeps an id once, by its exact bytes. The fallback walk over the data table asked for `project_id = ? AND field_name = ? ORDER BY record`; under REDCap's keys the server read it through `(project_id, field_name)` and sorted every record of the project for each page of 1,000. `RecordManifestSource` now reads the table's indexes from `information_schema.statistics` and, when one starts with `(project_id, record)`, names it with `FORCE INDEX` on the page, boundary and probe reads, so they read in order and sort nothing. It never assumes an index name. Each request that walks records sends one statement more for that read, so the bounds in `tests/mysql/cases/perf.php` go from 44, 76 and 77 to 45, 77 and 78, and two checks there hold it to one read a request. The test fixture now carries REDCap's index shapes instead of a `(project_id, field_name, record)` key that made the fallback look index-only, so `tests/mysql/cases/field_values.php` no longer swaps the keys itself. Tests: 5 checks in `tests/mysql/cases/walk.php` (2 fail on the previous code) and 2 in `perf.php`, on MySQL 5.7 and 8.0 and MariaDB 10.5 and 10.11, each at the server's default isolation and at READ COMMITTED; a pilot step in `docs/TESTING.md` records the live server's indexes.
- **One `return` tag written on two fields is refused on both (@UVEXISTS, @UVRANGE).** `AnnotationRules::groupMulti()` makes one rule of a tag written the same way on several fields, so `markReturnClashes()` saw that rule as the only owner of the fields it returns to, while the value of each field filled them: the page and the save wrote whichever field ran last. A returning rule on more than one field now carries the configuration error "it is on 2 fields ("weight", "weight2"), and each would write ...", shown on each field. The same tag without `return` is still one rule. Tests in `tests/exists_return_php.php` and `tests/growth_return_module_php.php`.
- **A field a "return" fills must be read-only (EXS-13).** A value typed into such a field was replaced or emptied by the next answer, without a confirm; the docs only advised `@READONLY`. The setup now refuses an @UVEXISTS or @UVRANGE "return" field that is neither `@READONLY` nor `@HIDDEN` on the data-entry form, and for @UVRANGE on the survey page too, since a growth rule also fills its fields there (`@READONLY-FORM`, `@READONLY-SURVEY`, `@HIDDEN-FORM` and `@HIDDEN-SURVEY` count for their own page). The check runs after the others, so a field that cannot take the value at all still says why. `docs/testbed/uvrange_return_test_fields.csv` gives `ugr_clash_z` and `ugr_chain_z` `@READONLY`, so section J1 still shows the clash and the chain; re-import it on the test project. The suites mark targets through `tests/support/return_targets.php`.
- **Info items of the 2026-10-21 review.** A `hide` that lists every code of the field is a configuration error: the field could never be answered, and with @UVREQUIRED never saved (CHO-14). A `when` that reads the filtered field stays allowed, such as `[symptoms(0)]='1'` on the `symptoms` checkbox. In hashed mode a blank value (a required field left empty) no longer stores `value_hmac`, which was one hash per project and told nothing (REQ-15). The setting "Fields of this project whose values it may copy" now says that a copied value becomes data of the other project, readable there by anyone with rights to its form (EXS-14). Checks added for two items already fixed by earlier batches: a stale choice on a row branching hides no longer holds the save (CHO-16, fixed with REQ-1; `tests/choices_dom_js.cjs` elements now carry `nodeType` so the row test runs), and a @UVCHOICES `when` over an earlier page of a one-section-per-page survey ships settled (CHO-15, fixed with REQ-4; `tests/required_pages_php.php`). The README now says a Missing Data Code in a `with` field is compared as a value (UNQ-13), that a record is never compared with itself and `@UVUNIQUE=record` covers that (UNQ-14), and the examples guide that the page clock knows only the next daylight-saving change (WIN-11).
- **@UVUNIQUE on a field named `constructor` asks the server again (S2 of the 2026-09-23 wargame).** The page looked the field up in a plain map of record-local conditions, found `Object.prototype.constructor` there, and treated every rule on the field as record-local: it never called the unique check and never held the save. It now asks the map's own keys. `tests/prototype_names_dom_js.cjs` boots each mode twice, once with ordinary names and once with the tagged field, or the field its condition reads or its lookup fills, named `constructor`, and requires the same messages, values, save verdict and server calls. Only @UVUNIQUE differed.
- **A rule with a configuration error no longer promotes the fallback (C4 of the 2026-09-23 wargame).** `Branching::resolve()` left configuration-error rules out of the field's claims, so the one rule without `when` became the field's only rule. With event references switched off (the documented rollback), the pid 149 cascade on `xv_clinic` offered only `E1` to every site, and a `@UVALIDATE` or `@UVASSERT` fallback with `blockSave:"hard"` could hold correct saves. A broken rule may be a conditional rule whose condition cannot be read, and a fallback applies only when no condition is true, so it now switches off the fallback of its mode on each of its fields; the field's other conditional rules still branch. For @UVRANGE only the broken rule's reference loses its fallback, or every reference when the tag did not parse. `AnnotationRules::groupMulti()` marks a broken tag's mode as `_mode`, which `resolve()` reads and drops. A field with a working Configure-dialog rule and a broken tag of the same mode now validates nothing until the tag is fixed, as two rules without `when` would.
- **`count`, `exists` and event/instance references read a form's own entries (C2 of the 2026-09-23 wargame).** REDCap keeps one row per event and per instance of a repeating event, and the resolver took that row as an entry of every form designated there. `exists` said 1 and `count` said 2 for a form never entered, a repeating event counted each form once per instance, and `[fu_arm_1][lab_date]` was blank or unresolved depending on whether another form had data at `fu_arm_1`. A row now holds an entry of a form only where the form's status, or one of its fields, holds a value; the record id does not count, and the entry being typed always does. The extended read and the scan read ask REDCap for `returnBlankForGrayFormStatus`, so a form nobody opened reads blank instead of `0`. A reference into another event where the form was not entered is a missing row, as for an event with no data. Where a rule is checked is unchanged. Review R3G-1 keeps every designated context that holds data, so the test bed's `xv_ae_note` finding at `followup_arm_1` is now listed as expected. Tests: 23 checks in `tests/binding_php.php`; `tests/temporal_golden.json` records the read flag.
- **An `and`/`or` condition decided around an unresolved reference is judged (C5 of the 2026-09-23 wargame).** Every unresolved member of a condition deferred the whole rule, although the evaluators already answer `true or unknown` as true and `false and unknown` as false. `@UVREQUIRED` with `"when":"[flag]='1' or [result][previous-instance]='1'"` never fired on instance 1, where there is no previous instance. The reason now waits until the condition is evaluated: the audit and the scans defer only when it stays undecided, and name the reason then. The page receives the condition with its unknown part, decides it from the live values where it can, and shows the deferral notice where it cannot; the rule is advisory there because the unknown part can change once its entry is saved. A condition with no live value to read that stays undecided is deferred on the page as before, and one decided from saved values alone reaches the page as its answer. An invalid reference still defers the rule. Tests: 11 checks in `tests/temporal_integration_php.php`.
- **A value of spaces is blank to the aggregates too (C6 of the 2026-09-23 wargame).** A saved value of spaces only, which an import can leave, is blank to every comparison, but `populated-count` and `distinct-count` counted it and `sum`, `average`, `minimum` and `maximum` came back unresolved. The resolver, the server evaluator and the page now leave it out as they leave out a blank; `count` still counts the entry. Tests: 8 cases in the shared `tests/temporal_fixture.json`, run by both evaluators, and 4 checks in `tests/binding_php.php`.
- **The save audit judges the saved entry first, and re-checks other entries only where the save can change them (P4 of the 2026-09-23 wargame).** An extended rule was re-checked in every host context of the record, in record order, on every relevant save. Saving entry 600 of 600 logged 500 violations of other entries, stopped at the 500-context limit before entry 600, and named entry 501 as not checked; two saves of entry 3 wrote 1,000 `invalid-id-saved` rows where a rule without event references writes 2. Every rule's saved entry now comes first. Another entry is re-checked when the rule reads the saved instrument through an event or instance reference, a binding, or record-scope uniqueness, or when it shares the saved row; a rule that reads the saved instrument only in its own entry is judged there alone. Saving the source that every entry reads still re-checks them all, up to the limit, and the notice names where it stopped. Tests: 7 checks in `tests/temporal_integration_php.php`, and `tests/growth_return_module_php.php` section 15 now refills both visits by saving the enrolment they read, and checks that a rule reading the other visit writes the saved one first.
- **`minimum` and `maximum` no longer sum the collection first (P7 of the 2026-09-23 wargame).** Both evaluators computed the exact sum before comparing, so three values of 4,096 digits came back unresolved because their total did not fit. They now check that each value is a number of at most 4,096 characters and compare; `sum` and `average` keep the limit on the total. Tests: 3 cases in the shared `tests/temporal_fixture.json` and 4 checks in `tests/binding_php.php`.
- **Sets and per-entry bindings over saved data are answered once per record (P3 of the 2026-09-23 wargame).** Every host context of a record rebuilt the same collection and compared its value with every member, so `any-instance`, `all-instances`, `excludeCurrent` and self-key `match` were quadratic in the number of entries: 10 s for a scan of 1,000 entries under `any-instance`, and a self-key count ran out of budget near entry 943 and left the record unresolved. The resolver now pools each saved collection once per record. A set is sorted into a new `CollectionIndex`, and each host context counts how many members satisfy its comparison with binary searches, keeping blank, number and text members apart exactly as comparisons do. A matched or `excludeCurrent` binding groups the entries once by key and takes the asker's group less its own entry, with counts, sum, minimum and maximum derived from one summary. At 1,000 entries these scans now take 0.14 to 0.25 s, and an audit of `all-instances` over 3,000 entries takes 0.18 s instead of 15.3 s. The page, which judges one entry, is unchanged. Tests: `tests/collection_index_php.php` checks the index against the member-by-member loop on 115,200 random comparisons; the shared/unshared differential in `tests/temporal_adversarial_php.php` now checks that every pool holds its members, adds self-key and own-event-row bindings and tie-breaking values, and a P3 section judges 3,000 host contexts under four rules and checks that edited own values and keys are read live.
- **A reference no entry of the rule can resolve is a configuration error (C3 of the 2026-09-23 wargame).** `[xe_code][previous-instance]` on a form that never repeats, and `[baseline_arm_1][xs_id]` without an instance where `xs_id` repeats, passed configuration, then deferred on every page and logged `uvalidate-unconfigurable` on every save. Configuration now looks at every event that collects the rule's field and refuses such a reference with the fix: a relative instance needs a repeating source and target, and a repeating instrument needs an instance selector unless it is the rule's own entry. A reference that resolves from one of those events is accepted. A `@UVWINDOW` `from` with `notFuture` or `notPast`, and a reference of one `@UVRANGE` branch, keep their run-time behaviour, since the rest of the rule works without them. Tests: 9 checks in `tests/temporal_integration_php.php`, whose `@UVRANGE` group fixtures now use a saved value that cannot be read.
- **An `elapsedFrom` field of the wrong date type is a configuration error (C7 of the 2026-09-23 wargame).** Configuration checked the binding field's validation against its `type`, but not the `elapsedFrom` field's. A date `elapsedFrom` for a `datetime` binding passed, was read as a datetime, and the rule was deferred on every save. It is now refused with the type it needs. Tests: 3 checks in `tests/temporal_integration_php.php`.
- **The save audit no longer logs designed gaps as configuration problems (C8 of the 2026-09-23 wargame).** A rule that reads the previous visit or the previous instance cannot be judged at the first visit or at instance 1, and each such place wrote a `uvalidate-unconfigurable` notice; replaying the testbed seed once wrote 40. When every reason is a missing entry, the audit now writes nothing, since the record and not the rule is the cause. The scan still lists those places as not checked. Tests: 2 checks in `tests/temporal_integration_php.php`.
- **The test scan names each record it could not finish (P5 of the 2026-09-23 wargame).** The one-request scan, which only the test suites run since QUA-3, keyed an extended context's note by rule and by its place in the record, so three records that each spent the evaluation budget gave two notes and an empty `incomplete` list. Those notes now carry the record and are kept per record, and each record that spent its budget adds an `incomplete` line, as the durable scan already did. Tests: 1 check in `tests/temporal_integration_php.php`.
- **The page budget counts what the page sends, and long decimals no longer slow typing (P6 of the 2026-09-23 wargame).** The evaluation budget charged a value by its raw length, but the page config escapes each `<`, `>`, `&`, `'` and `"` to six bytes, so 4 x 9,000 members of `<` made a 13.18 MB page where the same members in plain text made 2.54 MB. A page payload now charges each value by its length under the flags the page is encoded with, `AddressResolver::PAGE_JSON_FLAGS`, which the config encode now uses too; the same payload is 3.30 MB and the references past the budget reach the page as unknown. Audits and scans still charge raw bytes. On the page, sums and products of long decimals worked one digit at a time, 85-130 ms per evaluation for an average over 350-700 long values. The engine now sums in 7-digit limbs, reading each value once and keeping the total in limbs, and multiplies in 7-digit limbs: 22-36 ms for the same pages, and 25 ms instead of 5 s for 700 values of 4,090 digits. Results, including the 4,096-character limit, are unchanged. Tests: `tests/exact_decimal_js.cjs` (29 checks against BigInt), 7 P6 cases in the shared `tests/temporal_fixture.json`, 5 checks in `tests/temporal_adversarial_php.php` and 2 in `tests/temporal_integration_php.php`.
- **Turning on event/instance references writes no PHP warning per field (found while fixing P6).** The preflight that reads every tag of the project looped over the tag list of each field, which is null for a field with no module tag, so PHP 8 logged one warning per untagged field on that settings save. It now skips such fields. Tests: the QUA-4 preflight check in `tests/temporal_integration_php.php` fails on any warning.
- **CI runs the growth chart-gaps and converter suites again (found while re-extracting the docs).** The PRF-7 step that checks the growth rows scripts was inserted in front of the last two lines of the growth step, and its one-line `run:` took them in: YAML folds the more-indented lines into one command, so CI ran `php tools/build_growth_rows.php --check php tests/growth_chart_gaps_module_php.php php tests/convert_php.php`, and the script reads only its first argument. Both suites now run in the growth step; they pass (29 and 58 checks). Tests: `tests/ci_workflow_js.cjs` fails on a plain `run:` with lines under it, and on a suite in `tests/` that no workflow names.

### Security

- **A page no longer tells whether an instrument the viewer may not read has entries, or how many match (S1 of the 2026-09-23 wargame, Medium).** The rights check ran once per entry found, so a comparison of a live value with a count over a protected instrument reached the page when the instrument was empty and was refused when it was not, and a match keyed by the viewer's own value was deferred as `absent` with no match, `unauthorized` with one and `ambiguous` with two or more. One save and reload per guess told whether a key existed there. The check now looks at the instrument a reference, binding or `elapsedFrom` date reads before what it holds: a collection, an aggregate, a match or a failed read of a protected instrument refuses the rule, a failed one reads as `unresolved`, and with a live operand the only reason given is `unauthorized`. A protected operand that cannot be read is withheld, as one that can be read is. On a survey this also covers the other entries of the survey's own instrument, so the saved match key no longer travels as a guard literal when the collection is empty. Tests: 10 checks in `tests/temporal_integration_php.php`.
- **Form and export rights were read as "anything but 0" (SEC-1, Medium).** `mayReadForm`, the off-form value disclosure, `ScanAuthorization::barredForms` and `ScanPageView::mayExportFor` granted access on any rights value that was not exactly `"0"`, while their comments named REDCap's levels 1, 2 and 3. A blank, `"4"`, `" 1"` or `"01"` read as access, so a rights shape the module was not written for would have baked another form's saved values into the page and let a scan or a download through.
  - `ScanPageView` now holds the allow-lists (`FORM_READ_LEVELS` 1, 2 and 3; `FORM_EDIT_LEVELS` 1 and 3; `EXPORT_LEVELS` 1, 2 and 3) and the two tests every caller uses, `formLevelReads` and `formLevelEdits`. A value REDCap does not define grants nothing; a level written as a whole number still counts.
  - Tests: `tests/scan_security_php.php` checks each level and seven undefined ones against the start gate and the download gate, and `tests/crossform_php.php` checks that four undefined levels disclose nothing and defer the rule (4 of its checks fail on the previous server).
- **A survey respondent could list the project's unique and lookup rules (UNQ-9, Low).** For a caller REDCap had not signed in, `unique-check` answered "not a checkable field" for a field with no rule and "not enabled on surveys" for one with a rule, so the link to any survey told which fields carry `@UVUNIQUE`. `unique-check` and `exists-check` now give a signed-out caller "not enabled on surveys" for every refusal: no rule, no such field, a field name that is not one, no opt-in, an Identifier, another instrument. Signed-in users keep the wording they had. Tests: 1 check each in `tests/hook_php.php` and `tests/exists_php.php` (both fail on the previous server).
- **A survey was answered about `@UVEXISTS` rules on other instruments (EXS-8, Low).** `exists-check` picked the rule by field name and never checked that the field is on the survey's instrument, so `"surveys":true` on a staff form that is sometimes a survey opened the lookup to the link of every other survey in the project. An unauthenticated caller is now answered only about a field of its own instrument, as `unique-check` is since UNQ-5; a field the dictionary cannot place is refused. Tests: 2 checks in `tests/exists_php.php` (1 fails on the previous server).
- **A request could choose the saved value a `match` field was compared with (EXS-9, Low).** `exists-check` took any non-blank value the request sent for a `match` field, also for a field of another form, which the page never sends. A survey caller could probe value and `match` combinations for fields set on staff forms, and a staff page's verdict could be steered; the save audit was not affected. A sent value is now taken only for a field of the rendered instrument, and every other one is read from the saved record (all of them where the instrument's fields cannot be listed). Tests: 2 checks in `tests/exists_php.php` and 1 in `tests/exists_cross_php.php`, which pinned the old behaviour (all fail on the previous server).
- **The "answer" agreement gave a third answer (EXS-10, Low).** Under "Any signed-in user of the asking project", a value saved in the other project only in entries that fail the rule's `where` came back as not found with `filtered: true`, although that project agreed to found or not found and nothing more. The flag is now dropped under that agreement, on the page, in the audit and in the scan; the lookup line in the other project's own log still records it. Tests: 2 checks in `tests/exists_cross_php.php` (1 fails on the previous server).
- **Every data-entry page listed the whole project's configuration errors to every user (LIVE-4, Low).** Found live on pid 149: the page config of a form carried each configuration error of the project, with the field names and code lists of forms the user may not open. A user with design rights still sees every error, on any form, since they can fix them; any other user now sees only the errors of the fields on the form. The page and the sidebar link read design rights through one helper, `currentUserDesigns()`. Tests: 3 checks in `tests/hook_php.php` (2 fail on the previous server).
- **A Data Access Group id of "0" read as no group (SEC-2, Low).** `ScanPageView::scanScope` tested the group id with `empty()`, which is true for `"0"`, `0` and `false` as well as for a blank, so a rights row with such an id got the whole project as its scan scope. `ScanAuthorization::readable` already took only an absent, blank or null id as no group. `scanScope` now reads it the same way, and any other id goes to the group lookup, which refuses a group it cannot name. Tests: 5 checks in `tests/scan_page_php.php` (3 fail on the previous server).

### Changed

- **@UVUNIQUE and @UVEXISTS answer from a value index, so a lookup takes about as long at 400,000 records as at 10,000.** REDCap keeps no index on saved values. Up to 2.3.0-rc.2 a *not used before* answer and every save exported the searched fields of every record, and on large projects a live lookup took more than a minute. Reading the field's rows from the data table instead still read one row per record: on a test server with a 128 MB buffer pool (MySQL 8.0 in Docker, a cold-cache case), 4.1 to 8.8 s at 100,000 records and 33 to 39 s at 400,000. The module now keeps its own index (`Scan\LookupIndex`, four tables in the new schema version 6): a hash of each saved value as the lookups compare it (trimmed, letter case folded, numbers by value), per field and record. A lookup reads one key and confirms the records it names against their rows in the data table (`FieldValues::recordsAmong`) before it uses one: 30 to 45 ms at 100,000 records and 29 to 45 ms at 400,000, in nine statements, most of that the test server's round trips. The save audit's reads go through the same index.
  - Kept current from the project's log. Each lookup reads the records the log names since the last one and indexes them again. One statement counts the project's log rows of the last hour again, range by range, and a range whose count grew is read again, so a row that becomes visible late (an import that commits after later saves) is still seen. After 50 logged edits the next lookup took 99 ms, after 2,000 edits 693 ms, once.
  - Built once per field. A field of up to 20,000 saved values is built by its first lookup. A larger one is marked by its first lookup (152 ms at 400,000 records, counting rows only up to the limit) and built by the new cron `uv_lookup_index`, which runs every 5 minutes and lets the project's lock go while it reads, so the project's other fields keep answering. The build took 12 s for 100,000 values and 61 s for 400,000. Until a field is built, and whenever the index cannot be shown current (a data dictionary change, a log pruned into the last hour, a move to another log or data table, more than 20,000 changed records in one stretch), its lookups read the data table as before. Where the cron has not run for 15 minutes, a lookup builds a field that has waited as long itself.
  - Each build writes its keys under a new generation number. The cron rebuilds every field a day before its weekly rebuild falls due, and the field answers from its old and new keys until the new build is complete. A data dictionary change while the cron reads keeps that build from counting. The cron drops the keys of a field no lookup asked for in 30 days.
  - What the index does not see on its own: a value written to the data table with no log row (another module's direct SQL), and a log row that becomes visible more than an hour after later rows. The weekly rebuild picks both up. A lookup in another project (`@UVEXISTS` with `"project"`) and a survey lookup with `where` keep their old reads.
  - New system setting *Live lookups — turn OFF the value index*. The tables are created when the module is enabled or upgraded and when its system settings are saved, whether or not the Validation scan is on (`Schema::ensureLookupIndex`). `README.md` has a new section, "Lookups on large projects: the value index".
  - Tests: the new `tests/mysql/cases/lookup_index.php` (70 checks on MySQL 5.7 and 8.0 and MariaDB 10.5 and 10.11, in both isolation levels) builds, edits, deletes and logs the ways REDCap does, pins the statement count, and drives the cron from a second connection. It fails on each of four deliberate faults (a sync that skips a field being built, a build that does not check its generation at the end, a cron build that keeps the lock, a rebuild that leaves the older keys). `tests/unique_scope_php.php` and `tests/exists_table_php.php` run once more with a fake index that adds a record holding nothing (`--index`); `tests/scan_schema_php.php` covers version 6 and `tests/scan_cron_php.php` the cron.
- **A request reads the event/instance setting once per rule build, and a live lookup builds only its field's rules (PRF-3, Medium).** Every page view, save and live lookup parsed every tag in the project, and the parse read the setting `enable-event-instance-refs` once per tag: 1,751 reads for one page view of a 1,000-tag project. `temporalOptions()` now keeps its answer for the request; `getRules()` and `validateSettings()` read the stored value afresh, so each rule build starts from it. `unique-check` and `exists-check` call `getRules($pid, [$field])`, which reads the settings rules, the field's own tags and each tag that may return a value, since a return elsewhere can refuse the field's rule. Branching resolves sharing field by field, so the field's rules are the ones the full build gives. A page and a save still build every rule, because staff see the configuration errors of every form. A lookup in a project with 500 other tags took 172 ms and made 877 setting reads; it now takes 28 ms and makes one (the review's endpoint probe, run on this machine). `AnnotationRules::parseAllTags` skips the scan for a tag the annotation does not contain.
  - Tests: `tests/rule_scope_php.php` (new) builds the rules for each field alone and checks that every field's rules match the full build, over a fixture with merged tags, branch rules, a settings rule sharing a field, three rules returning to one field, a `"return"` key written with a JSON escape and a returning rule that reads a returned field, and over a 72-tag project. It checks that the page builds every rule, that each lookup builds its field's, and that a 72-tag build reads the setting once. Four of its checks fail on the previous server, and the match check fails when the scope leaves out the escaped or the plain `"return"` tags.
- **The browser binds each condition reference once at load, not once per later reference (PRF-4, Medium).** For each field a `when` condition reads, `requestField()` queues three targets (the field, `<field>___radio` and `rc-ac-input_<field>`) and then swept every pending target. A text field's other two never appear, so each new field repeated every earlier field's failed lookups: about n squared lookups at load. `requestField()` now looks up only the targets it adds, and leaves the rest to the timer and the MutationObserver. Once a field's own element binds, the targets it cannot have are dropped: a radio's buttons are kept beside its hidden input, and a dropdown's autocomplete box, which REDCap builds after load, is kept for a select. Boot with 80 referenced text fields makes 480 name lookups, where it made 13,200.
  - Tests: `tests/when_dom_js.cjs` counts the lookups at 20 and 80 fields (4 times as many, not 15), checks that a text field's `___radio` target is looked up once at most and that a timer tick then finds nothing to bind, and that a late autocomplete box still binds and switches its rule on. Four of the new checks fail on the previous engine.
- **The scan and the live lookups moved out of `UniversalValidator.php` (QUA-2, Medium).** The file held 13,168 lines. The Validation scan (`scanProject`, `durableScanContext`, `durableEvaluateRecord`, `buildScanPlan` and the scan's AJAX actions) is now the trait `php/ScanRuns.php` (2,624 lines), and `redcap_module_ajax` with `unique-check`, `exists-check`, their throttles and `activeRuleFor` is the trait `php/LiveLookups.php` (921 lines), as `php/ReturnedValues.php` and `php/TemporalIntegration.php` already were. The code moved unchanged; the constants stay in the class, since a PHP 7.4 trait cannot hold one. `UniversalValidator.php` is 9,629 lines. `buildScanPlan()` is still one function of 637 lines.
- **The server gates and compiles each pattern once per request (VAL-13, Low).** `riskyPattern` ran for every value: 52 of 89 µs per value on a rule with four alternates, and about 5 s of a 9 s scan of 100,000 values (the review's probe). `CheckCharacter::riskyPattern` and `compilePattern` now keep their answer per pattern string, for up to 512 patterns. The review's second suggestion, a cache of the parsed rules per data dictionary, is not done; PRF-3 already skips the tags an annotation does not hold.
- **Small clean-ups in `@UVREQUIRED` and its neighbours (REQ-13, Low).** The required, constraint and unique items set their field's state twice in a row on every clear; once is enough, as the state is a plain assignment. Every mode's evaluator now declares the `$meta` argument the dispatcher always passed, where six of them dropped it unread.
- **The duplicate finalizer stops asking for new groups once it has them (UNQ-11, Low).** Each step of the finalize phase sent the two discovery statements first, even after discovery had found everything: 4,001 steps sent 8,002 statements in the review's run of 100,000 records on MySQL 8.0. `UniqueFinalizer` now remembers, for the rest of the request, a generation whose discovery found nothing new, and asks once more before it calls the phase done. The review's other half, a covering index that holds `lookup` (`MIN(lookup)` made the discovery read non-covering in schema v4), needs a schema change and is not in this release. Tests: 2 checks in `tests/scan_worker_php.php` (both fail on the previous finalizer).
- **A `show` or `hide` list holds up to 10,000 codes (CHO-7, Low).** The limit was 200, so a 600-site list whose region holds 250 sites could not be written as a `show` list (250 codes) or as the `hide` list of the other 350. The stated reason, that filtering walks the list on every change, was wrong: the page walks the field's choices, whose work CHO-1 bounded. Every code must still be one of the field's, so the field's own list is the limit in practice. Tests: 2 checks in `tests/choices_php.php` (both fail on the previous server).
- **The scan builds a choices rule's code sets once per request (CHO-8, Low).** `findingsChoices` built the full and hidden code sets again for every record context, and looked each value up with a linear search: 218 us per context on a 2,000-code field, 22 s for one field at 100,000 records in the review's run. The sets are now kept per rule or branch for the request (`choicesSets`) and looked up by key. Tests: 5 checks in `tests/hook_php.php`.
- **The time zone setting is read once per request (WIN-5, Low).** `serverClock()` read the "window-timezone" setting and checked it against the list of about 600 zone names for every value it judged: 4,000 reads in a scan of 4,000 values. The zone is now kept per project for the request, and the list of names is built once. Tests: 1 check in `tests/window_module_php.php` (fails on the previous server).
- **The release archive leaves out the files a REDCap server does not need (QUA-6, Low).** `git archive` shipped the project website (`site/`), `CLAUDE.md`, `.graphifyignore`, `PLAN-event-instance-references.md`, the 411 KB flier PDF and `fixh4_temporal.js`, a development script that patched a tool. `.gitattributes` now marks them `export-ignore`, with any plan, PDF or temporal file at the root, and the CI "package" job fails if one ships. `fixh4_temporal.js` is deleted. `tests/` still ships on purpose: the README tells an administrator how to run the suites.
- **A caught exception now leaves a trace (QUA-5, Low).** 47 catch blocks held no statement, so a fault on a fail-open path, such as the filterLogic read that falls back to a full read, left nothing behind. Each now hands its exception to `Faults::swallow()` (new `php/Faults.php`), which counts the place and the exception's class, never the message, for at most 50 places a request. The form, survey, save and AJAX hooks write the counts to the module log as one `uvalidate-faults` entry as they return, only when the project's debug setting is on. `redcap_save_record` and `redcap_module_ajax` keep their bodies in `auditSave()` and `answerAjax()` for that. Tests: the new `tests/faults_php.php` (11 checks) counts and lints that no catch block in the shipped PHP is empty and that each file that calls `Faults` loads it; 6 checks in `tests/hook_php.php` cover the entry.
- **Hook-level tests for the code no suite reached (QUA-4).** `tests/hook_php.php` now calls `redcap_module_link_check_display()` for a user with and without design rights, without a user and with rights that throw, and sends each of the four scan verbs through `redcap_module_ajax()` to `scanAction()`: signed-out and project-less callers, run ids that are missing, zero, text or a list, and a start that reaches the service (25 checks). `tests/temporal_integration_php.php` turns event and instance references on to run `temporalActivationProblems()`: sound tags pass, a tag reading a field the project lacks names it, a save that keeps them on does not run it again, and events it cannot read stop it (4 checks).
- **A growth form no longer carries a whole reference table on every view, and the engine ships minified (PRF-7, Low).** A form whose growth rule may read any row of a table (the age or the sex typed on the page) carried the table inline: 46 KB for one sex, 92 KB for both, on every view, for each reference. A bundled table now travels as its own script, `js/growth/<first 16 hex digits of its SHA-256>.js`, which the page loads before the engine and the browser caches; the page names it by the hash (`rowsFrom`, `GrowthReference::pageIndex`). `tools/build_growth_rows.php` writes the 12 scripts, and CI checks each against its table. Rows that do not arrive, or are not three finite numbers each, leave that reference to the save, with the reason on the form, as a table past the page's cap is. A copy limited to a few saved ages, and the tables of a folder named in the module settings, stay inline. A chart's curves are worked out with the LMS formula written out (`GrowthCurve::column`), which gives the same floats as `valueAt()` in half the time. On the review's synthetic form of 4 growth rules, the page went from 84 ms and 100.7 KB to 55 ms and 10.8 KB. `js/engine.min.js` (`tools/build_engine_min.cjs`, terser 5.36.0) is 195 KB in place of 504 KB, 65 KB gzipped in place of 150, and a form loads it while its first line names the CRC-32 of the `js/engine.js` beside it; otherwise, or with the project's debug setting on, the form loads the source. @UVCHOICES still sends each field's code list (13 KB for 2,000 options): it is a small part of the options REDCap itself writes into the page for that field. Tests: 11 checks in `tests/growth_dom_js.cjs` for rows by hash, missing and malformed; 3 in `tests/growth_chart_dom_js.cjs`, which with `growth_chart_gaps_dom_js.cjs` now loads the real scripts; 3 new and 5 rewritten in `tests/growth_module_php.php`, and K27 and K29 rewritten in `growth_chart_gaps_module_php.php`; 3 in `tests/growth_curve_php.php` (the curve column equals `valueAt()` at every row of every bundled table, over 100,000 values); 5 in `tests/hook_php.php`; and the new `tests/engine_min_js.cjs` runs the 41 browser suites that load the engine again on the minified copy. The chart fixtures shrank from 132 KB to 40 KB and 36 KB.
- **Code only the tests ran left the module's own files (QUA-3, Low).** `scanProject()`, the legacy one-request scan (354 lines in `php/ScanRuns.php`), had no caller in the module since `pages/scan.php` runs the durable scan, while 16 suites called it 201 times. It moved to `tests/support/scan_facade.php` as `scan_project()`, with `scanHalt()`, its time and memory guard, and `ArrayFindingSink` and `CountingFindingSink`; each suite's framework stub forwards `scanProject()` there, and the body runs in the module's scope, so each record still goes through the module's `scanRecord()` and `ruleFindings()`. `FindingSink::count()` went with it: only that scan asked a sink for a count. `ArrayScanStore` (1,260 lines, built only by tests) moved from `php/Scan/` to `tests/support/`, and its seven lines left the wiring list in `tests/scan_wiring_php.php`. `AnnotationRules::extractTag()` and `ValueStamps::recordsHeld()` are deleted; their tests read `extractTags()` and the private list. `ScanPhase::cancelTarget()` is deleted too: nothing called it, and it refused a second stop that the store's `cancel()` allows, which is how a run nobody holds gets finished (R2O-5). `tests/scan_worker_php.php` now asks `cancel()` itself for each phase, a second stop and a finished run. The other methods the review listed (`ScanPolicy::budgetSpent`, `ScanAuthorization::preFenceStatus` and `projectionStillValid`, the `ScanReport` writers, `scanDimensions()`) stay: each is a safeguard or a part of the findings report and export that waves 10 and 11 wire, and `tests/scan_wiring_php.php` names the wave for each. The durable scan's batching and memory are tested in `scan_service_php.php`, `scan_worker_php.php` and the MySQL matrix; the 16 suites that run the legacy scan test verdicts.
- **@UVWINDOW: the glue around the verdict is locked on both sides (WIN-9).** `tests/window_fixture.json` locked the pure verdict, but each side chooses what it feeds that verdict on its own (`verdictOf()` in the engine, `findingsWindow()` on the server): the anchor for `today`, `now` and a period, the clock margins, and the parts an unchanged value leaves out. WIN-1 and WIN-2 were in that glue. `tests/window_glue_php.php` draws 900 random rules with a fixed seed and records the server's verdicts in `tests/window_glue_fixture.json`; `tests/window_glue_dom_js.cjs` boots the page on each case and holds its verdict against the server's, allowing only the clock margin a 10-minute computer clock error explains. The page agrees on all 900. Six deliberate faults in the engine's glue (no unchanged-value skip, no clock slack, a period counted from now less the margin, a clock window kept on an unchanged value, a 5-minute device cap, notPast kept on an unchanged value) each fail the suite. The window validator gains `verdict()`, which the suite reads.

### Documentation

- **The README and the module description no longer promise a CSV export of the scan, or say the scan is withdrawn (QUA-1, Medium).** `config.json` said the scan "exports the findings as CSV", and the README described the synchronous scan of 1.8.8 and said the scan was withdrawn, while `pages/scan.php` runs the durable scan. The README section "The Validation scan" now describes the durable scan: the two switches that turn it on, who may start a run, how it runs in short batches that Continue resumes and Stop ends, what the page shows, what it keeps and for how long, and that it has no findings list or download yet (`pages/export.php` answers 503). The user guide says the same, and `docs/TESTING.md` marks its report and download checks as waiting for the exporter.
- **The `@UVALIDATE` help named the old module and left out keys (VAL-14, Low).** `config.json` called the module "Universal Regex & Check-Character Validator" in the tag help and in the project settings, and its key list left out `alternates`, `caseSensitive` and `suggestFix`. Both now say "Universal Field Validator", and the list gives every key, with `type` as single or pooled. The README and user guide lines the review flagged ("same rules as the browser", "nothing passes silently") hold now that VAL-1 and VAL-15 are fixed.
- **The `@UVASSERT` documentation caught up with the code (AST-12, Low).** `config.json` lists the `references` key and the language map of `message`, says a condition holds printable ASCII only and that a coded field has no order, and names SQL fields, which `php/modes.json` always allowed; the Configure dialog's refusal names them too. A calc host shows its note and never holds the save, because its input is read-only: the README, `config.json` and the user guide now say so. The user guide's condition table lists the characters outside printable ASCII (`[city]='Yaoundé'`) and a field compared with itself among the refused forms. The audit-log setting no longer says API and import writes "are only logged": REDCap may not run the save audit for them, and on REDCap 17.0.6 a Data Import Tool save left no entry.
- **The `@UVREQUIRED` documentation names SQL fields and multi-page surveys (REQ-12, Low).** SQL fields were always eligible for `@UVREQUIRED` and `@UVUNIQUE` (`php/modes.json`), but `config.json`, the README, the user guide, the examples guide and the Configure dialog's refusal listed only Text, Notes, dropdown, radio, yes/no, true/false and slider. The README, `config.json` and the user guide's condition language now say that on a survey shown one section per page a condition over another page's field reads the saved answer (the REQ-4 fix). The review's other REQ-12 items, read-only fields, hidden fields and whitespace, were made true by the REQ-1, REQ-2 and REQ-8 fixes.
- **Look-alike values are different values for `@UVUNIQUE` (UNQ-12, Low).** The README and the examples guide now say that an accented letter written two ways, an en dash for a hyphen, full-width digits, and a zero-width space or byte-order mark from a paste make a value that is not a duplicate of the one it looks like. The module compares stored values without Unicode folding, as `tests/README.md` already recorded.
- **The `@UVCHOICES` documentation matches what the module does (CHO-11, CHO-12, CHO-13, Low).** The README said the post-save audit logs a hidden choice that an API write or an import lands; on REDCap 17.0.6 a Data Import Tool import left no entry, so the README and `config.json` now say the audit covers form and survey saves and the Validation scan covers imports and API writes. `docs/testbed/CHOICES_LIVE_ACCEPTANCE.md` E1 and H1 test the audit with a form save, and the new H2b expects an import to reach the scan only. The README said off-page values never reach the page, which has not been true for staff since 1.6.0; it now gives the 1.6.0 rule. The acceptance protocol (A6, B3), `docs/testbed/LIVE_TEST_PLAN.md`, the engine's comment and the `tests/choices_dom_js.cjs` header described the stale dropdown option as disabled; it stays enabled so the browser submits it. The protocol's check counts are now 47 + 148.
- **The `@UVWINDOW` documentation says what a blank or withheld `from` date leaves checked (WIN-6, Low).** The README, the user guide and the examples guide said a blank `from` date checks nothing, and that with the `from` date withheld the page checks only `notFuture`. `notFuture` and `notPast` both apply in either case, and both keep their `blockSave`. The module description in `config.json` now names `notPast`, periods and windows counted from today or now. `docs/testbed/WINDOW_LIVE_ACCEPTANCE.md` A2 and I1 expect the WIN-7 wording.
- **The `@UVEXISTS` documentation says what a Data Access Group user learns, and what an import does (EXS-11, EXS-12, Low).** The README, the user guide, the examples guide and `config.json` said a user in a Data Access Group is answered only on records of their own group. They may check only records of their own group, and they learn whether a value is saved in another group, never which record holds it; the `@UVUNIQUE` description in `config.json` said the same and is corrected too. `docs/testbed/EXISTS_LIVE_ACCEPTANCE.md` I14 and K12 expected a Data Import Tool import to write returned values and log a finding; on REDCap 17.0.6 the save hook does not run for imports, so both steps now expect nothing and say what to record if an entry does appear.
- **The `@UVRANGE` documentation gives the range the module writes, and says which fields a false `when` empties (RNG-4, RNG-7, RNG-8, Low).** The `config.json` description gave "7.7 to 12.0 kg" as the example `range`, the outward rounding, where the module writes "7.8 to 11.9 kg", rounded inward as the same sentence says; it also said only a rule returning `z` needs no limits, where `percentile` and the values at a z-score or percentile need none either. The code comments and the refusal for a `range` target with validation used the same example. The README and the examples guide say a false `when` never erases a value; the fields a `return` fills are now named as the exception. A comment in the engine said the save fills returned fields after a branch conflict; the server returns nothing on a conflict, so the save keeps them.
- **The README, `docs/INSTALL.md` and `docs/TESTING.md` say who sees which configuration errors (LIVE-4).** The README's survey section said staff forms keep the full config; it now says a user without design rights sees only the errors of the fields on the form. The TESTING checklist item for a rule of unknown field names is run as a user with design rights.
- **Comments, the README and two setting labels said finished scan runs are purged (QUA-8, Low).** No cron calls `ScanRetention::purgeRuns()`, so finished runs stay in the scan's tables; the README, the labels of `scan-run-retention-days` and `scan-system-max-run-retention-days`, and the cron comment now say so. The cron comment also said the value sweep is one unpaged UPDATE, where it runs in id windows (`expireValuesPage()`), and `pages/scan.php` said its rights check is shared with `pages/export.php`, which answers 503 before it reads any rights. `docs/INSTALL.md` said `config.json` declares the mbstring and ctype requirement; the framework has no key for it, so the module's description names them now. The user guide says what to do about the notice of QUA-7.

### Tests

- Live steps K18 to K36 in `docs/testbed/RANGE_LIVE_ACCEPTANCE.md` cover the chart paths section K left out: labels as language maps under Multi-Language Management, a sex saved on another form, branches that switch reference by age, comma decimals, a z-score chart with percentile lines, `"span":"auto"` and `"open":false`, and a charted field on another event and on a repeating instrument. Fixture `docs/testbed/uvrange_chart_gaps_fields.csv`; offline checks `tests/growth_chart_gaps_module_php.php` and `tests/growth_chart_gaps_dom_js.cjs`. On pid 149 with the 2.3.0-rc.2 engine, 17 of the 19 steps passed, K25 recorded that REDCap refuses a point on a comma field, and K35 could not run: the project's negative fixtures keep "Enable event and instance references" from being switched on.

## 2.3.0-rc.2 — 2026-10-18

**`@UVEXISTS` `"return"` and `"where"` work on REDCap 17.** On REDCap 17.0.6 every `@UVEXISTS` rule with `"return"` or `"where"` refused to set up, because the module read the map of repeating forms from a method that version does not offer. Live acceptance of 2.3.0-rc.1 on a REDCap 17.0.6 project found it. This candidate reads the map from the project object first. The `@UVRANGE` live run sheet is corrected too. Nothing else changed since 2.3.0-rc.1: no new setting, no schema change, and no SQL. The PHP suites pass on PHP 7.4 and 8.3 and the JavaScript suites on Node 20; the database matrix was not run again, since no SQL changed.

### Fixed

- **`@UVEXISTS` rules with `"return"` or `"where"` never set up on REDCap 17.0.6.** Every such rule showed "which forms repeat in this project could not be read, so "return" cannot be checked." (or "where"), so neither feature worked on that server. The module read which forms and events repeat only from a static `\REDCap::getRepeatingFormsEvents`, which 17.0.6 does not offer; it has the map as `\Project::getRepeatingFormsEvents()`. The map is now read from the project's object first and from the static method second (`UniversalValidator::REPEAT_MAP_SOURCES`, one reader per source). A source that throws, is missing, or answers something that is not a map hands over to the next; an answer of `false` or `null` ends the search, and the `return` and `where` checks read it as nothing repeating; when no source can be read, the rules still refuse. `repeatingLayout`, `repeatingFormsFromMap` and `eventLayout` (the `@UVUNIQUE` `also` placement check) share the reader, and the scan's `repeatMetadata` capability probes the project's object first. Live-found on chpr-redcap.org pid 149 while testing 2.3.0-rc.1. The scan fingerprint keeps its own read, so stored fingerprints do not change. New suite `tests/repeat_metadata_php.php` (182 checks): one child process per REDCap shape, on a longitudinal and a classic project; it fails 43 checks on the 2.3.0-rc.1 code.
- **The `@UVRANGE` live run sheet typed whole numbers into fields that take one decimal.** REDCap refuses `46` in a "Number (1 decimal place)" field before the module sees it. `docs/testbed/RANGE_LIVE_ACCEPTANCE.md` now types `46.0`, `0.0` and so on in sections I to K, and says why at the top. K2 no longer expects the "once the sex is entered" sentence on the z-score chart, whose lines do not depend on the sex. K17 now checks the console for Content Security Policy errors only: the chart writes its styles through each element's `style` object, which a strict `style-src` allows and a browser shows as `style` attributes. `tests/growth_chart_dom_js.cjs` says that its stub does not reflect those writes.

## 2.3.0-rc.1 — 2026-10-17

**Growth charts, filtered lookups and a sturdier scan.** `@UVRANGE` draws a growth chart and a table on the form and returns the percentile and the measurement at a z-score or percentile. `@UVEXISTS` accepts only entries that meet a `where` condition. Rule messages follow Multi-Language Management. The durable validation scan carries remediation waves 6 to 9 and part of wave 10. Some rules that saved under 2.1.0-rc.2 now get a configuration error or new duplicate findings; see the upgrade note below.

### Added

- **`@UVEXISTS` accepts only entries that meet conditions (`where`).** `@UVEXISTS={"in":"[specimen_id]","project":"lab","where":"[consent]='1' and ([status]<>'3' or [withdraw_date]>[coll_date])"}` accepts a specimen ID only when the entry that holds it in the lab project meets the condition. The condition takes the language of `when` (`and`, `or`, `not`, parentheses, keywords in any case) and tests up to 10 fields of the entry found, against fixed values or each other, with `[field(code)]` for a checkbox box. `match` stays the way to compare with a field of this record.
  - The entry is the one where `in` and every `match` matched: an event row, or a repeat instance with its event row. One entry that passes is enough. Text compares with the rule's letter case, two numbers compare by value, a comparison with a blank side of `<`, `>`, `<=` or `>=` is never true (`not(...)` around it included), Missing Data Codes are plain values, and a decimal-comma field is read by value. A checkbox on a form that does not repeat, read from a repeat instance, reads the event row's boxes. One function makes the test, `AnnotationRules::existsWhereHolds`, used by the lookup and by `tests/docs_examples_php.php`.
  - A value saved only in entries that fail gets a fourth answer for staff: the rule's new `whereMessage` (a string or a language map, as `message`), or "This value is saved, but not in an entry that meets this rule's conditions." It is enforced as "not found", empties the fields a `return` fills, and is sent as `filtered: true` beside `state: not-found`. A survey respondent gets the plain "not found". The post-save audit reason is `filtered`, the Validation scan's Issue is "Saved, but not where its conditions hold", and the probe log in another project adds `filtered: true`.
  - The scan report explains a `filtered` finding with `whereMessage`, or else the catalog's `exists/filtered` sentence, never with the rule's `message`. A mode names such reasons in `php/modes.json` (`scan.reasonMessages`, reason => one of its text keys); `ScanDimensions` copies those texts into the rule snapshot as `messages` and `MessageCatalog` reads them, and `ModeRegistry` refuses an entry that is not one of the mode's text keys.
  - Checked when the rule is saved: a condition that parses, no event or instance references, at least one field, no `[record]`, at most 10 fields, and a stored field list that matches the condition. The dictionary checks then require that each field exists there (a checkbox only as `[field(code)]` with one of its codes); a date, datetime or time field is compared with a literal written as REDCap stores it; a number field with no comma in its literal; two fields compared hold the same kind of value; each field is on the form searched or on a form that does not repeat, in every event the entry can be found in. With `"in":"record"`, every field must be on a form that does not repeat, and a longitudinal project names the event with `event`, which the rule now accepts beside `where`. In another project, a refusal that would describe that project gives one message (`CROSS_FILTER_UNAVAILABLE`) that names none of its fields, codes, forms or events.
  - The `where` fields are fields the lookup reads: they join `existsTargets` or `existsRemoteTargets`, so rights to their forms, the survey Identifier refusal, the scan's read set and entitlement, and another project's agreement cover them. The condition stays on the server (`serverKeys`); a form page gets only `whereMessage`, and a survey page not even that. A mode lists such keys in `php/modes.json` as `staffOnlyKeys` (each one of its `clientKeys`); `ModeRegistry::clientShape` drops them, and their languages in `i18n`, from a survey's rules and branches, and refuses a list that names any other key.
  - A narrowed lookup with `where` only names candidate records, since a filtered read can leave out the event row beside a matching repeat instance: a second read of those records, with no filter logic, decides. A miss gets the full read any miss gets. A survey lookup with `where` skips the narrowed read and makes one read of the whole field under the survey read budget, so a found, a filtered and an absent value take the same reads and a respondent cannot tell them apart by the reads they cost. A record-ID lookup reads the `where` fields in the same read as the record ID; when that misses and the value could name a record another way (letter case, `007`), one read of every record's ID and `where` fields decides (`recordRowsOf`). The lookup memo and the scan index are keyed by the parsed condition (`Logic::canonicalKey`), so two rules that differ only in `where` never share an answer. The scan reads fewer records per chunk for each `where` field.
  - Tests: `tests/exists_where_php.php` (101 checks) and `tests/exists_where_dom_js.cjs` (16), a new section of `tests/exists_cross_php.php` (a classic project's `"in":"record"` included), `tests/registry_php.php` key lists and `reasonMessages` refusals, and PHP-only `@UVEXISTS` expect blocks in `tests/docs_examples_php.php`. Live: section L of `docs/testbed/EXISTS_LIVE_ACCEPTANCE.md`, with `docs/testbed/uvexists_where_fields.csv`.

- **`@UVRANGE` draws a growth chart and a table on the form (`show`).** `"show":{"chart":{"lines":{"percentiles":[3,15,50,85,97]},"bands":true},"table":true}` puts the reference's curves, the `soft` range shaded and this visit's point under the field, and a row for this visit under them. Both are on the page only. Nothing is saved, and the verdict does not change. Earlier visits are not shown yet.
  - `chart`: `lines` (`{"percentiles":[…]}` from 0.1 to 99.9 or `{"z":[…]}` from -6 to 6, at most 9, sorted; by default 0 and each of the rule's limits, whatever their value), `bands` (needs a `soft` limit), `y` (`value`, or `z` for flat z-score lines on an axis of at least -3 to 3), `span` (`auto`, the whole reference, or `[low, high]`), `open` and `labels` (`summary`, `title`, `x`, `y`, `point`, `lines`, `band`, the unit words `days`, `weeks`, `months`, `years` and the sex words `male`, `female`; `x` may hold `{unit}`). `table`: `rows` (`history`, this visit, or `curve`, the reference's values every `step` over a `span`, at most 100 rows), `columns` (any value `return` takes, plus the new `age` and `value`, at most 16), `open` and `labels` (`summary`, `caption` and one per column, matched to the column however either is written). `returnLimits`, `decimals` and `percentileDecimals` shape the table's columns as they shape returned values; the dictionary hook resolves `decimals` and `percentileDecimals` only when a returned value or a column needs them.
  - A rule that only shows (no `return`, or one that needs no limit) needs no `soft` or `hard`; its chart draws the median.
  - The curves are built on the server (`php/GrowthCurve.php`): each line's measurement at every table row of the span with `GrowthReference::valueAt`, WHO's restricted method beyond ±3 SD included, `measureScale` divided back out, then simplified with Ramer-Douglas-Peucker on the vertical distance. The tolerance keeps a drawn curve within 0.5 of the exact one on the 312-unit-tall plot at every row, and at a quarter, half and three quarters of the way between rows for a table read by `linear`, at the narrowest window the chart shows (an eighth of an `auto` span, the whole of a fixed one). On a table read by `round` or `floor` the browser draws this visit's point at the row the check reads (`QRID_growthReadX`), where the bound holds, so the point falls on the side of a curve the verdict gives. `tests/growth_curve_php.php` measures this on every bundled reference, both sexes and three line sets, and finds 0.41 at worst; `tests/growth_chart_dom_js.cjs` measures it again on the paths the browser draws. The payload is whole numbers, at most 5,000 points a set; 7 lines of `who-wfa` for both sexes take about 4 KB. Curves too large to send as whole numbers, or too ragged to simplify under 5,000 points, are left off with the reason for staff.
  - Build time per set of 7 lines for both sexes (`tools/temporal_perf_growth_chart.php`, best of several runs): the WHO 0 to 5 year references 9 to 11 ms on PHP 7.4 and 10 to 13 ms on PHP 8.3, the length and height references 3 to 4 ms, the WHO 2007 references 1 ms or less. In the browser (`tests/growth_chart_dom_js.cjs` on Node, a DOM stub) a page of 4 charts is built in about 12 ms, and a marker move takes under 1 ms. The curves are built for each page; they are not cached between requests.
  - `UniversalValidator::attachGrowthCurves` sends `config.growthCurves`, keyed by reference, scale, span, lines and band (so charts drawing the same curves share one set), with both sexes when the sex is typed on the page and one when it is saved, and `config.growthCurveTables`, each table of reference values once however many fields show it (rule key `growthTableKey`). Only a rule or branch the page judges with its table draws. `index.json` takes `"pageCharts"` (0 to 50, default 4), separate from `"pageTables"`: each set of curves and each table of reference values counts once, whichever branch of a field draws it, a chart of z-scores and a table of this visit cost nothing, and one past the cap is left off with a note for staff (`growthChartWhy`) while its check runs as before. A `pageCharts` or `pageTables` outside 0 to 50 is a problem of the folder: the default applies and the folder's references stay in use (before, a `pageTables` out of range left the folder unusable).
  - A `span` the reference does not cover, a table of reference values with more than 100 rows over a reference with no `span`, and a sex saved blank or neither code on another form leave that part off with a note for staff (`growthChartWhy`), and the check runs as before. These depend on the reference, which an administrator may replace under a rule, so they are never a configuration error.
  - `index.json` entries take `"chartUnit"` (`days`, `weeks`, `months`, `years` or `auto`), the unit a chart counts an age axis in; `example-bwga` counts weeks of gestation.
  - The engine (`QRID_growthChart`, `QRID_growthTable`) builds with `createElement(NS)` and `textContent`, never `innerHTML`, and styles with SVG presentation attributes or the style object (`QRID_htmlEl`), never a `style` attribute. The container `uvalidate-chart-<field>` follows the field's note; each part sits in a `<details>`, open on data entry and closed on surveys unless `open` says otherwise. An HTML heading over the chart gives the reference's title, its source, the sex and a legend (the band's entry only when the band is drawn). The chart fits the field's cell, 320 to 640 pixels wide, drawn one unit to a pixel, so its text keeps its size; the cell is measured when the chart is drawn, and a value entered after the window was resized draws it to the cell again. The SVG has `role="img"`, a `<title>` and a `<desc>` stating the reference, the lines and this visit (value, age, z-score, percentile), or why there is no point. Ticks follow the 1-2-5 rule; the x axis counts months under two years of window, years above, cm, or the reference's `chartUnit`. Line names are spaced in both directions inside the plot. A point outside the chart is an arrow at the edge, and the description says so. Only the marker moves on change and blur; the curves are drawn again for another sex, or when the age leaves the window (an "auto" chart shows from the start of the reference to a quarter past the age). A rule whose inputs the page cannot read draws nothing, and a part that fails to draw is hidden without hiding the others.
  - Labels are `textKeys` (`show.chart.labels.*`, `show.table.labels.*`, a new dotted-path form in `php/modes.json`), so each may be a per-language map; a language switch relabels the chart, its axis title and heading, and the table in place, and runs no check. The module's other words on the chart are English. The table's numbers use the measured field's decimal mark.
  - The catalog (`php/growth_outputs.json`) gains the `column` and `line` shapes, `unit` and label slots (`{param}`, `{measure}`, `{axis}`) for the table's headers, and the columns `age` and `value`; a refusal now names where the key was written ("unknown "show" "table" "columns" entry …").
  - Refused when the rule is saved: `show` without a `reference`, a list where `chart`, `table` or `labels` takes an object, more than 9 lines, a line outside its range or written twice, `bands` without `soft` limits, a span upside down, `step` or `span` on a table of this visit, a table of reference values without `step`, with over 100 rows over the span it or its chart names, or with a column that needs a measurement, an unknown column or one listed twice, a column made from a limit the rule lacks (the advice names the other tier only when it has that limit), a label that is not one line of 1 to 200 characters (line and paragraph separators, C1 controls and bidirectional overrides included), and a label given twice in two spellings. `show` on a server whose `php/growth_outputs.json` cannot be read is refused with that reason.
  - Tests: `tests/growth_curve_php.php`, `tests/growth_chart_module_php.php` (grammar, refusals, dictionary hook, page curves and tables, branches, saved sex, cap; `--write` refreshes `tests/growth_chart_fixture.json`), `tests/growth_chart_dom_js.cjs` (DOM stub with `createElementNS`, attributes, `textContent` and the cell's width; this visit's table cells equal to the server's for five visits; heading, legend, empty states, arrows, one-sided bands, language switches, timings), new checks in `tests/growth_outputs_php.php`, `tests/growth_php.php`, `tests/growth_js.cjs` (the parity hash adds the age, the typed value and a line's z-score) and `tests/registry_php.php`, and 12 `text invalid` pins in the `@UVRANGE` refusal block of the guide of examples, with a `text expect` block for Level 8. `tools/temporal_perf_growth_chart.php` times the build per reference.

- **`@UVRANGE` returns the percentile and the measurement at a z-score or percentile.** A growth rule's `return` takes three new values beside `z`, `lower`, `upper` and `range`: `percentile`, `valueAtZ:<z-score>` and `valueAtPercentile:<percentile>`. `"return":{"percentile":"[wfa_pct]","valueAtZ:-2":"[wfa_sd_m2]","valueAtPercentile:97":"[wfa_p97]"}` writes `48.3`, `7.7` and `11.8` for a boy of one year weighing 9.6 kg.
  - The percentile is 100 times the normal distribution function of the unrounded z-score, read with WHO's restricted method beyond ±3 SD on the references that use it (weight, BMI, arm circumference, skinfolds). It is rounded half away from zero to `percentileDecimals` decimals (new key, 0 to 3, default 1) and kept one unit of its last decimal inside 0 and 100: 0.1 to 99.9 at one decimal, 1 to 99 at none. At one decimal `0.1` therefore stands for every percentile below 0.15, those under 0.1 included.
  - `valueAtZ:` takes a z-score from -6 to 6 and `valueAtPercentile:` a percentile from 0.1 to 99.9, each with at most two decimals. The values are in the measured field's unit (`measureScale` applied), written with `decimals` and rounded to the nearest unit of their last decimal: 7.74 kg is written `7.7`.
  - Rounding first reads the value to 15 significant digits, the most a double holds for any decimal, then rounds half away from zero to the decimals asked for (`GrowthReference::roundedUnits`, `QRID_growthRoundedUnits`). A decimal tie therefore rounds up although its binary double sits just below it: a median of 9.165 kg is written `9.17` at two decimals. Both steps are done by the module on the value's first 40 digits, not by a library's tie rule, so PHP and JavaScript write the same text for the same double. (Where the two runtimes' `exp`, `log` or `pow` give doubles one bit apart, a value lying on a rounding edge can still be written one unit apart.) A value that rounds to 0, or that would take more than 10^15 units of its last decimal, the limit a bound has, is not written.
  - The normal distribution function and its inverse are ported from R's `pnorm` (Cody, ACM TOMS 715) and `qnorm` (Wichura, AS241) into `php/GrowthReference.php` and `js/engine.js`, with the same constants, cut-offs and branches. Both match R 4.6.1 to 1e-15 relative on 8,858 points (`tests/growth_normal_golden.json`, `tools/normal_golden.R`); below x = -37.5193, where R 4.6 returns subnormal numbers, the ports return 0, so the tests compare results under 1e-300 by absolute difference. The written values match a 50-digit mpmath computation on 720 WHO table points (`tests/growth_outputs_golden.json`, `tools/growth_outputs_golden.py`), and the two runtimes hash the same on 3,000 random points.
  - A rule that returns only `z`, `percentile` and values at a z-score or percentile needs no `soft` or `hard`. A target field takes no validation, number validation without a place count, or exactly the places the value is written with (`percentileDecimals` for the percentile, `decimals` for the others), and an integer field when that is 0; the refusal names the key to change.
  - One rule returns at most 16 values, each key once: `valueAtZ:2` beside `valueAtZ:2.0`, or `valueAtZ:0` beside `valueAtZ:-0`, is refused as one key written two ways. A refused key names the valid ones, such as `valueAtZ:<z-score>`, and the range of its number, and suggests a field name with the parameter in it (`[wfa_p97]` for `valueAtPercentile:97`).
  - The values a rule can return are listed in a catalog, `php/growth_outputs.json`, read by `php/GrowthOutputs.php`; `tests/gen_mode_registry.cjs` writes its browser copy into `js/engine.js` (`QRID_GROWTH_OUTPUTS`, checked by `--check` in CI). What each value is made from, its places and whether it needs a limit come from the catalog: the parser, the limit checks and their messages, the target-field checks, the `percentileDecimals` default and the refusal of a key that shapes nothing all read it. Computing a value is code, so an entry must also be listed in `GrowthReference::COMPUTED` and `QRID_GROWTH_COMPUTED`; the catalog refuses one that is not, and `gen_mode_registry.cjs --check` fails.
  - A catalog file that cannot be read, or holds a malformed entry, refuses only the rules that return values, with the reason as their configuration error. Every other rule on the page and in the post-save audit still runs, and a rule parsed while the file could be read keeps its fields.
  - A rule without the new values parses and renders exactly as before, and its page config carries no new key.
  - Tests: `tests/growth_outputs_php.php` (catalog, key grammar, engine copy and constants, malformed files), new sections in `tests/growth_php.php`, `tests/growth_js.cjs`, `tests/growth_return_dom_js.cjs` and `tests/growth_return_module_php.php`. `growth_php.php` also checks that the two ports of the normal distribution carry the same numbers, literal for literal, and that every output in `COMPUTED` gives a value in both runtimes.

- **Rule messages in several languages.** Under Multi-Language Management, the `message` of `@UVASSERT`, `@UVREQUIRED`, `@UVUNIQUE`, `@UVCHOICES`, `@UVWINDOW`, `@UVEXISTS` and `@UVRANGE` may be a map of MLM language id to text: `"message":{"default":"Phone number is needed","fr":"Le numéro de téléphone est requis"}`. The form or survey shows the text of the language on screen (`REDCap.MultiLanguage.getCurrentLanguage()`), matched without regard to case, then by the main language (`fr-CM` uses `fr`), then `default`; without a `default` key the first language listed is the default.
  - A plain string message parses to exactly the rule it did before, and its page renders the same markup and registers no language listener. Every existing suite passes unchanged.
  - The parser (`AnnotationRules::takeTexts`) keeps `message` the default string, which the post-save audit, the Validation scan and pages without MLM use, and sends the other languages under the new rule key `i18n`. `php/modes.json` names the keys that take a map (`textKeys`), and `ModeRegistry` refuses a mode that lists one without carrying `i18n` to its branches and the page.
  - A language switch swaps the text in place (`QRID_relabelTexts`, hooked to `onLangChanged` once, by the first rule with a map). It does not run the check again, so it sends no `@UVUNIQUE` or `@UVEXISTS` request and writes no `return` field. MLM that loads after the module is picked up on the page's `load` event.
  - Refused with a configuration error: a list or empty object, a text that is empty or not a string, a language id that is not letters, digits, `-` or `_` starting with a letter, the same id twice ignoring case, and more than 50 languages.
  - Not translated: the module's own wording, the `@UVRANGE` `unit` label, and messages typed in the Configure dialog.
  - Tests: `tests/message_i18n_php.php` (grammar, refusals, string messages unchanged, grouping, branching, page shape) and `tests/mlm_messages_dom_js.cjs` (all seven modes, switching, no request on a switch, late MLM, escaping, malformed maps).

- **`@UVWINDOW`: date windows.** A date must fall inside a window around another date, and/or must not be after today. `@UVWINDOW={"from":"[visit_date_bl]","window":[21,35]}` accepts a visit 21 to 35 days after baseline, both ends included; `"window":[0,null]` leaves the latest end open; `"unit"` is `days` (default) or `weeks`, and also `minutes` or `hours` on datetime fields; `{"notFuture":true}` refuses a date after today. Works on Text fields with date, datetime or datetime-with-seconds validation in any display format, and the `from` field must be the same kind of date. The message shows the allowed dates the way the field shows them.
  - "Today" is the server's date. The page gets the server clock and advances it by how long the page has been open, so a computer whose clock is wrong cannot accept tomorrow's date and a page left open past midnight moves to the next day. The save-time recheck uses the current clock. A computer clock moved forward while the page is open moves it too; the post-save audit reads the server clock and still logs the date.
  - New project setting **Time zone for @UVWINDOW "notFuture"** (`window-timezone`): an IANA time zone name such as `Africa/Douala` that decides "today" when the study's time zone differs from the server's. Blank uses the server's. A name PHP does not know is refused when the settings are saved.
  - A blank value, or a blank `from` date, checks nothing; a date still being typed shows no verdict.
  - A date and time may run up to 120 seconds past the server's "now" on the page; after saving, the post-save audit and the scan allow 12 minutes either side of the save, the most the page could have allowed. On the page the margin also covers how far the computer's clock runs ahead of the server's, measured in UTC when the page loads and counted up to 10 minutes, so REDCap's Now button and `@NOW` pass on a computer whose clock is a little fast. The computer's time zone adds no margin, so a computer set to a zone ahead of the rule's is refused, which points to the time zone setting below. A date has no margin. The page clock also carries the time zone's next daylight-saving change, so a page left open across it keeps the zone's local time.
  - Hour and minute windows count wall-clock time: across a daylight-saving change, a 6-hour window may span 5 or 7 hours of elapsed time.
  - `notFuture` does not depend on the `from` date. A `from` date that cannot be read (not a date, of another kind) or cannot be resolved (an ambiguous instance of another event) stops only the window part: `notFuture` is still judged on the page, in the post-save audit and in the scan, and the window part is logged as not checked. Staff see why when the server could not resolve the `from` date, or when its saved value is not a date the rule can read.
  - Refused when the rule is saved: a plain `from` field on a form that no event of the field collects (it would always be blank there; the error suggests `[event_name][field]`), and `notFuture` on a field filled by `@NOW-UTC`, `@TODAY-UTC`, `@NOW-SERVER` or `@TODAY-SERVER` when that zone runs ahead of the rule's time zone at any time in the next year. A rule with a window keeps the window and drops only `notFuture`, and staff see why on the form. Use one time zone for the whole project.
  - A `from` date on another form is read when the page opens: its saved value is used if the user may read that form, so the window part is advisory and never blocks. On a survey, or without rights to that form, the value is never sent: the browser checks only `notFuture`, staff see a note that the window is checked when the record is saved, and the post-save audit checks it. `notFuture` keeps the rule's `blockSave` in both cases, since "after today" does not depend on the `from` date. A `when` condition that reads a value from another form or event is different: whether the rule applies may have changed since the page opened, so nothing in the rule blocks, `notFuture` included.
  - A `from` that names the field itself is refused, including `[event-name][field]` and `[field][current-instance]`. A `from` in another event that happens to be the entry being saved (`[baseline_arm_1][visit_date]` on the baseline visit) gives that entry no window verdict. A `from` entry that does not exist yet counts as a blank `from` date.
  - On a multi-page survey the browser reads a `from` date only on the page being shown; with the `from` field on an earlier page the window is checked after the save.
  - With event and instance references enabled, `from` may name another event: `[baseline_arm_1][visit_date]`. Such a rule is no longer advisory as a whole on the page. A `from` in another entry is read when the page opens and makes the window part advisory; a `from` that resolves to a field on this page blocks as the rule says; `notFuture` keeps the rule's `blockSave`. A condition or a branch selector that reads a saved value from another entry makes the whole rule advisory, every branch included, and so does a count or set of entries, in this event or another, even an empty one or one holding only this entry. There the page says the verdict does not block and names the value it is based on.
  - The post-save audit logs `type: window` with reason `window-early`, `window-late` or `future`. Saving only the form that holds the `from` date re-checks the windows counted from it. The Validation scan reports the same findings, with "Date outside allowed window" or "Date in the future" in the Issue column and the missed bound in the detail line. Each scan request, and each part of a durable scan, reads the clock when it runs.
  - A datetime field without seconds reads a `from` date that has seconds to the minute, so the bounds it is judged by are the bounds its message shows.
  - The rule re-checks when REDCap's date picker or its Today and Now buttons change the field without a native change event.
  - `tests/window_fixture.json` drives the server verdict (`TemporalLogic::windowVerdict`) and the browser one (`QRID_windowVerdict`), so the two cannot disagree about a date.
- **`@UVWINDOW`: today, now, fixed dates, calendar periods and `notPast`.** `"from"` also takes `"today"` (date fields), `"now"` (datetime fields) or a Y-M-D date such as `"2026-01-01"`. `"period"` checks a calendar `week`, `month`, `quarter` or `year`: the one holding today, or the one holding the `from` date, moved by `"offset"` (`-1` for last month, `[-3,-1]` for the three months before this one). `"notPast":true` refuses a date before today. `unit` also takes `months` and `years`, counted on the calendar: one month after January 31 is the last day of February.
  - Weeks start on Monday (ISO 8601). The new project setting "First day of the week for @UVWINDOW" (`window-week-start`) or a rule's `"weekStart":"sunday"` changes it.
  - A part judged against today (a `from` of `today` or `now`, a period without `from`, `notPast`) is judged against the day the value was saved. The page judges only a value that is new or changed since the form opened (`config.windowSaved` carries the saved values), so opening an old record never flags it. The post-save audit and the Validation scan read REDCap's own log for the day each value was saved (`php/ValueStamps.php`, through the same table allowlist as the durable scan); a value whose save day the log does not show is reported as not checked. The audit log entry carries `as_of`, and the scan report adds "Judged against <day>, when this value was saved."
  - `notFuture` moves to the save day where the log shows it, so a scan finds a date that was in the future when it was saved. Where the day is not known it is judged against today, as before.
  - REDCap logs a save before the module's audit runs, so the audit reads the save it checks from the log as well. A value the log does not show (a gap in its history, such as a renamed field) is reported as not checked and is never judged against today. A verdict no save day can change needs no log read: `notFuture` and a date after today, `notPast` alone and a date from today on. A value that spans lines in the log, such as a notes field, is read as one entry. A durable scan stores the day with each finding (`as_of`), in schema version 3, which the module applies when a new version is installed (`redcap_module_system_change_version`), when it is enabled, or when its system settings are saved. Until then the durable scan stays disabled, as for any schema change.
  - A window counted from `now` allows the margin at both ends: 120 seconds and the computer's clock error on the page, 12 minutes after saving. A period counted from `now` is the period holding the server's date, with no margin. `notPast`, and a window that starts at `now`, are judged again when the form is saved on a rule that blocks, so a time filled in with the Now button minutes before saving is refused.
  - On the form, a saved value whose today-relative parts were left out shows nothing when it passes, rather than a green OK for a check that did not run. A saved value that is not valid UTF-8 no longer stops the page from getting its rules.
  - `notPast`, like `notFuture`, is still judged when the `from` date cannot be resolved.
  - The message names a period and its dates in the field's format: "This date must be in last month: 01-09-2026 to 30-09-2026." The scan's detail line names it the same way: "The date must be in last month." The audit and scan reason for a date before today is `past`, labelled "Date in the past".
  - Refused when the rule is saved: `period` with `window`, `offset` or `weekStart` without a period that takes it, an offset beyond 1,200 periods, `"from":"now"` on a date field, `"from":"today"` with a window on a datetime field, and a fixed date of the other kind. `notPast` and a `from` of today or now on a field filled by `@NOW-UTC`, `@TODAY-UTC`, `@NOW-SERVER` or `@TODAY-SERVER` are refused where that zone differs from the rule's, as `notFuture` already was.
- **`@UVEXISTS`: values that must already exist.** `@UVEXISTS=record` accepts only the ID of a saved record; `@UVEXISTS=[specimen_id]` accepts only a value saved in `specimen_id` in some record. The JSON form adds `event` (look in one event), `scope` (`project`, `dag` or `event`), `match` (look only at entries whose target field equals a field of this record, up to 5 pairs), `surveys`, `when`, `message` and `blockSave`. Works on Text, dropdown, radio and SQL fields.
  - The page asks the server through a new module action, `exists-check`, when the value is entered or changed and once when the form opens, never on each keystroke; typing clears the last answer. Answers are found (green), not found (red, enforced per `blockSave`) and could not check (amber, never blocks). Where the rule looks (`in`, `event`, `scope`, `match`) is not sent to the page; the server reads it from the stored rule. A new `serverKeys` list in `php/modes.json` names such keys, and `ModeRegistry::clientShape` removes them from the page config.
  - Values compare on what is stored, trimmed (space, tab, CR, LF, NUL, vertical tab and the no-break space), with A-Z letter case ignored unless the rule sets `"caseSensitive":true`, and dates as Y-M-D whatever the field's display format. When the searched field holds numbers (an integer or number Text field, a calc or a slider), values compare by value: `7` finds `007` and `7.0`. One key function does this in both runtimes (`Logic::lookupKey`, `QRID_lookupKey`), pinned by `tests/lookup_fixture.json` and its suites `tests/lookup_php.php` and `tests/lookup_js.cjs`. The searched field and the field must hold the same kind of date, and numbers with the same decimal mark, which is checked when the rule is saved. The server first asks REDCap for candidate entries only (`filterLogic`), comparing as the rule does: `lower([field])` for a value with letters under a rule that ignores case, an unquoted number in a field that holds numbers. A miss there is confirmed by a full read of the searched fields, and a read that fails answers "could not check", never "not found". A saved Missing Data Code matches nothing: `unk` typed here does not find `UNK` saved there.
  - `@UVEXISTS=record` never finds the record being edited. A record ID typed in another letter case, or a number written another way when the record-ID field is validated as a number (`007` for record `7`), is found after one read of every record ID of the project, made only when the exact read misses and, on a survey, within the survey read budget.
  - When several entries match, the one returned is in the caller's Data Access Group first, so staff can be shown it, then the one spelled exactly as typed.
  - Save asks again about a "not found" the page has held for 30 seconds or more: the value may have been saved elsewhere since. The click waits for the answer, and the next click is decided by it, so a hard block shows its message and `"blockSave":"confirm"` offers "Save anyway?". A re-ask the server cannot answer keeps the earlier answer.
  - Signed-in users are answered only when they may open the forms that hold the searched field and the `match` fields. Staff see the record a value was found in unless they are in a Data Access Group and the record is not; a record-ID lookup never names a record. `match` fields not on the page are read from the saved record.
  - Surveys are opt-in (`"surveys":true`), answered found / not found only, under the survey rate limit, and refused when any field the lookup touches is an Identifier or the Identifier flags cannot be read.
  - The post-save audit logs `type: exists`, reason `not-found`; a lookup that cannot finish is logged as a rule problem. The Validation scan reads the searched field once per rule and request into an index and checks every record against it, with "Not found in its source" in the Issue column. A scan confined to one Data Access Group reports a rule that looks across groups as not evaluated.
  - The browser state for "could not check" is a new amber outline (`warn` in `QRID_setModeState`), which sets no `aria-invalid`. The AJAX transport helper is now `QRID_ajaxTransport`; `QRID_uniqueTransport` stays as an alias.
  - `ruleFindings` takes the record's DAG from the scan, so a `"scope":"dag"` rule reads no extra data per record.
  - Clicking Save re-checks the field and holds the save while an answer is on its way, so a value typed and saved at once is checked before the save is decided. After 10 seconds without an answer the value counts as could not check. Save does not ask again for a value that got no answer. Save does ask again about a "not found" held for 30 seconds or more, and that "not found" stands when the second question gets no answer.
  - A branched rule is answered from the branch the page is enforcing: the page sends the values its `when` conditions read (`cond`), and the server picks the branch from them for fields of the form, from saved values for the others. A new record is answered too.
  - A user in a Data Access Group is answered only on records of their own group. A "not found" from a rule that looks across groups is kept only when the module sees other groups' records in the same request; otherwise it is could not check, and the audit reports a rule problem rather than a violation.
  - The searched field and the field must be stored the same way: a datetime to the minute and one to the second, or two times of different precision, are refused when the rule is saved.
  - Survey lookups may cause at most 60 reads of a whole searched field a minute per project (a new rate-bucket tier); past that, and when the counter cannot be kept, a miss answers could not check.
  - On a survey page, a misconfigured `@UVEXISTS` rule carries a general error text, and the "no access" reason staff see names no form or field.
  - Match fields the page does not carry (another form, another page of a multi-page survey) are left out of the request and read from the saved record. Saving the form that holds a match field re-checks the lookup.
  - The scan index keeps one hit per (group, event) under each value, so a searched field with few distinct values no longer slows the index down. Scan mode is passed per call (`$meta['existsIndex']`) and the index key names the project and the case setting, so a folding and an exact rule on one field keep separate indexes. Index keys are hex-joined lookup keys. The index reads the record IDs, then the searched fields in chunks of 2,000 records; after each chunk it projects its memory use over the records still to read and stops with a rule problem once the projection passes 60% of PHP's memory limit. A group-confined scan no longer reports findings for a rule it lists as not evaluated.
  - A durable scan with `@UVEXISTS` rules claims coverage through its change fence only when the change log lists no record inside the window (new `window-changes` count in the catch-up); otherwise it finishes as manifest-complete and says why.
  - Typing in a text field that a `when` condition reads asks nothing until the field is left. The answer cache keeps 16 answers keyed by value, match values and branch values. An autocomplete dropdown keeps its message after the visible widget, and the widget gets the outline.
- **`@UVEXISTS` in another project.** `"project"` names another project on the same server, by project id or by an alias that the new project setting "@UVEXISTS project aliases" (`exists-project-aliases`) maps to one, so a data dictionary moves between servers unchanged. `in`, `event` and the `match` targets then name that project's fields and events; `"scope":"dag"` and `"scope":"event"` are refused with it.
  - New system setting "@UVEXISTS in other projects" (`exists-system-cross-project`), off by default. While it is off, such a rule is a setup error and nothing of the other project is touched.
  - The searched project must enable the module and list the asking project under the new project setting "Projects that may look up values here" (`exists-consumers`): the fields it may search (`record` for its record ID), who gets an answer, and whether survey respondents do. "Only users who have rights to those fields in this project" (the default) needs a current rights row there and form rights for each searched field, and confines a user in a Data Access Group there to their group. "Any signed-in user of the asking project" answers found / not found only and refuses Identifier fields. Survey answers need that second choice, the box ticked there, and `"surveys":true` on the rule. The Configure dialog refuses incomplete, duplicate and contradictory rows, fields that do not exist, and Identifier fields under the second choice.
  - Until the agreement passes, every problem gives one setup error (`UniversalValidator::CROSS_UNAVAILABLE`), and neither the other project's dictionary nor its data is read. A deleted project, and an `event` that is not one of its unique event names, give the same error. Field checks there (missing field, kind of date, survey permission) come after.
  - The record found there is never returned. A read there that shows no records (or, for a confined user, none of their group) answers could not check, never not found. A record-ID miss there is confirmed by reading that project's record IDs, within the caller's read budget.
  - Each lookup, answered or refused, writes `uv-exists-probe` to the searched project's module log: the asking project, channel, user (`survey` for a respondent, `(no user)` for a save nobody was signed in for), field, result, and the value as an HMAC under the searched project's key, left out when that project's log mode is "none" or "off". The value is never logged raw. A rule that ignores letter case hashes the value in lower case and adds `case: ignored`. A lookup that also read the record IDs there carries `extra_read: record ids`. A refused run over a budget writes one `throttled` line a minute, not one per lookup.
  - Budgets, failing closed: 30 lookups a minute per browser session into one project (`exists-system-cross-user-per-minute`), and three counts per searched project so no kind of caller uses up another's: signed-in data entry, 1,200 a minute (`exists-system-cross-project-per-minute`, rate-bucket tier 3); survey respondents, 120 a minute (tier 4); post-save checks and scans, the same setting as data entry (tier 5). Blank or invalid settings keep the defaults.
  - The post-save audit asks as the saving user; a save with no user is checked only when survey respondents are answered. A saving user in a Data Access Group of the searched project gets could not check, since a check confined to their group would log a value saved in another group as missing.
  - The Validation scan reads the other project's record IDs, then its searched fields in reads of 2,000 records, once per searched field and request. That counts once against the other project's budget and logs one `uv-exists-index-read` line there. Each branch of a rule is judged on its own. A branch the scanning user would not be answered for, or that needs a project where that user is in a Data Access Group, is reported as not evaluated, and the other branches are still checked. A scan confined to one group of this project still evaluates these rules. A stored durable scan that looked up values in a project the reader would not be answered by is not shown to that reader. Every scan with such a rule says that changes saved in the other project do not re-open it.
  - A field named `record` cannot be the searched field, a `match` target or a `match` field: `record` stands for the record ID.
  - `tests/exists_cross_php.php` covers this with per-project mocks of settings, dictionaries, data, rights and `\Project`.
- **`@UVRANGE`: numbers within plausible limits.** `@UVRANGE={"soft":[12,17.5],"hard":[3,25],"unit":"g/dL"}` gives a number two ranges. Outside `soft` the value is unusual. It gets an amber note, and `softBlock` (`off` or `confirm`, default `confirm`) decides whether the save asks first. Outside `hard`, or not a number, it is implausible. It gets a red note, and `hardBlock` (`confirm` or `hard`, default `hard`) decides. `null` leaves an end open; a rule may have one range or both, and the soft range must lie inside the hard one. `blockSave` is refused. Optional `unit` (shown after the limits, up to 20 characters), `when` and `message`. Works on Text fields with no, integer or number validation (comma decimals included), calc fields and sliders.
  - Limits are kept exactly as written, quoted or not: the tag's JSON is read with every number as its typed text, so `0.12345678901234567890` keeps all twenty digits and no limit becomes the nearest double. An exponent is written out (`1e3` is `1000`); a `+`, a bare trailing point and a leading `.` are dropped from the shown form (`+5` is `5`, `.5` is `0.5`). A limit may be up to 64 characters long once written out. Values are compared digit by digit in both runtimes (`Logic::rangeVerdict`, `QRID_rangeVerdict`, driven by `tests/range_fixture.json`), so `17.50` equals `17.5` and numbers past 2^53 keep every digit. A value in the exponent form REDCap's number validation accepts is that number, with any number of exponent digits (`1.5E1` and `1.5E0001` are 15; `Logic::exponentParts` and its twin `QRID_exponentParts`). A value more than 70 places from the decimal point (`1e1000`) is past every limit and is judged as such without being written out. Thousands separators and units typed into the box are not numbers. Blank checks nothing.
  - On a comma-decimal field `17,5` reads as 17.5, and the notes write the limits with a comma.
  - The note appears when the field is left, not while a number is typed; Save re-checks a value that was never left. A calc field and a read-only field never block.
  - Several `@UVRANGE` tags with `when` on one field branch, for limits by sex or age group. A `when` that reads another form uses the values read when the page opened, and the rule does not block on the page. With event and instance references enabled, `when` may read another event or instance; such a rule takes the extended path and never blocks on the page (`QRIDRangeInit` reads the `extendedAdvisory` mark that path sets). The `references` key is refused.
  - The post-save audit logs `type: range` with reason `soft-low`, `soft-high`, `hard-low`, `hard-high` or `not-a-number` (and, for a growth reference, `not-positive`, `plausible-low` or `plausible-high`), whatever `softBlock` says. The Validation scan counts the same findings; its report labels them "Unusual value", "Implausible value" or "Not a number", with the limits in the detail line.
  - Documented `expect` blocks in `docs/action_tag_validation_examples.md` now cover `@UVRANGE`; `tests/docs_examples_js.cjs` replays them through the browser verdict.
- **`@UVRANGE` growth references.** With `reference`, the limits apply to the value's z-score for the child's sex and age, or length or height: `@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-3,3],"hard":[-6,5]}`, where -6 and 5 are the limits WHO's software uses to flag a weight-for-age z-score as implausible (the examples guide lists them for every indicator, and suggests `"hardBlock":"confirm"` for nutrition programmes). `age` is two date fields (`dob`, `at`), or one field holding `days` or `months`; a reference read by length or height takes `by` instead. The limits are z-scores from -20 to 20; `unit` is refused, since the reference sets it.
  - Twelve references ship in `data/references`: the WHO Child Growth Standards 2006 (birth to 5 years: `who-wfa`, `who-lhfa`, `who-bfa`, `who-hcfa`, `who-acfa`, `who-ssfa`, `who-tsfa`, `who-wfl`, `who-wfh`) and the WHO Growth Reference 2007 (5 to 19 years: `who2007-wfa`, `who2007-hfa`, `who2007-bfa`). The tables come from WHO's own `anthro` and `anthroplus` R packages at pinned commits, under WHO's GPL-3 licence, which ships beside them (`data/references/who/LICENSE`, `who/README.md`). Each table's SHA-256 is pinned in `index.json` and checked before use, and a table must hold finite numbers and rows for every position its `valid` range admits. The first and last rows are found with the lookup's own floating-point arithmetic (the double just under `below` included), and each index entry is checked on its own, even when two share a file.
  - The z-score is the one WHO's software computes: the LMS formula, WHO's restricted method beyond ±3 SD for the weight, BMI, arm-circumference and skinfold indicators, the nearest day on the 2006 tables, interpolation between rows on the 2007, weight-for-length and weight-for-height tables, and rounding to two decimals. `tests/who_golden.json` holds 2,880 points computed by WHO's R code (`tools/who_golden.R`); both runtimes reproduce every one. 5,000 random points must give the same SHA-256 in both runtimes (`tests/growth_fixture.json`). Not applied: WHO's 0.7 cm length/height correction (a calc can apply it; the examples guide shows how), and oedema (skip the rule with `when`).
  - New system setting "@UVRANGE growth references — folder of extra growth references" (`reference-data-dir`). Its `index.json` adds references and replaces shipped ones by id. `data/references/README.md` explains the format; `data/references/convert.php` turns a published LMS table (CSV or tab-separated) into one, for example CDC 2000, and prints an index entry covering the rows both sexes have (`floor` with an exclusive `below` for a table converted with `--x-offset`). A broken index entry or table is named in the configuration error of every rule that uses it. The folder fails closed. A broken entry for a shipped id takes the shipped table out of use too, and a folder whose `index.json` cannot be read leaves no reference in use, so no rule is judged against a table its administrator meant to replace. The setting's help text and the README say so.
  - Inputs are operands like a `@UVWINDOW` `from` date (`php/modes.json` refKeys), so they share its plumbing: a live field on the page, a saved value from another form (the z-score is advisory and never blocks, while a value that is not a number or is 0 or below keeps `hardBlock`), withheld on a survey or without rights to that form, and another event or instance with event and instance references on. Saving the form that holds an input re-checks the measurements that read it. A rule with inputs in another event arrives in the browser marked `extendedAdvisory` and never blocks there; `@UVRANGE` reads that mark, not `blockSave`, whose page-wide default is "off" for every rule.
  - The page carries the rows its rules can read of each table (`config.growth`, `GrowthReference::pageCopy`, `growthPageNeed`). A sex saved on another form sends that sex's rows only, a saved age or length sends the rows around it, and a branch whose `when` the saved values settle false sends nothing. The cap is `pageTables` in `index.json` (default 4, 0 to 50), counted by `GrowthReference::pageWeight`: a whole table is 1, one sex 0.5, a few rows 0. A rule past the cap is checked when the record is saved, and its grey note says so (`deferredOnSave`, so it does not get the "not checked at all" notice of an unresolved rule); the page still holds a value that is not a number or is 0 or below. A rule with an input withheld from the page gets no table and does not count.
  - A measurement at or below 0 is implausible, with the new reason `not-positive` ("Not a positive measurement" in the scan). One too large for a floating-point number (hundreds of digits) is beyond every limit (z-score 999.99). A value that is not a number is reported whatever the inputs say. A blank input, a Missing Data Code in an input, a sex code that is neither `male` nor `female`, an age or length outside the reference, a measurement dated before the birth and a saved date the rule cannot read check nothing; on a data entry form a grey note tells staff why, and the post-save audit logs each one as `uvalidate-not-evaluated` (rule, field, reason, reference, and the record or its keyed hash as the audit log setting says). The Validation scan does not count them yet; that waits for the durable scan's per-record store. An input the server cannot resolve and a reference it cannot read are rule problems.
  - The dictionary hook (`annotateRangeDictionary`) refuses an unknown reference (listing the ones the server has), `age` on a reference read by length or height and `by` on one read by age, an input field that does not exist, is the measured field or is the wrong kind (an age, length or height must be a Text field with integer or number validation, or a calc), `male` or `female` codes the sex field does not list, and a `soft` or `hard` limit the reference can never pass. Some rows cap the z-score. Without `adjust`, L below 0 gives a ceiling of 1/(|L| × S) (a CDC BMI row with L -2 and S 0.13 scores 3.85 for a BMI of a million) and L above 0 a floor of -1/(L × S); WHO's restricted method has a floor below -3 (`who-tsfa` never scores below -6.97 for a girl of 5 years). A limit must leave a two-decimal z-score room to fall beyond it at every row in `valid` (`GrowthReference::limitProblem`), and the error names the row and the value the limit must clear ("a low limit must be above -6.97"). A table row with an S below 0.0001, or an L that is not 0 but smaller than 0.000001 in size, is refused, as is a `valid` bound beyond 1,000,000; `convert.php` refuses the same rows and checks the entry it prints against the module's own row lookup, moving a bound in by a millionth where the plain one would need a row the table lacks.
  - Several references on one field. `@UVRANGE` tags that name different references all apply; the rules branch per reference (`branchGroup` in `php/modes.json`, with fixed-limit rules as one group), so two tags without `when` are refused only when they name the same reference. The worst result decides the note and the save, the note has one line per reference, and each finding names its reference as its locus. Two true `when`s on one reference are a branch conflict, as before, and leave the whole field unchecked, every reference included. Otherwise each reference chooses its branch on its own: a `when` that reads a value saved on another form makes only its own reference's notes advisory, and a `when` naming a value the server cannot read (another event, or another repeating form) leaves only its own reference unchecked, which the page, the post-save audit and the scan each say, while the other references are judged. A reference whose inputs or `when` name another event or instance never blocks on the page, as before, and the other references on the field block as they say. On the page, a line that is not a verdict names its reference ("Reference "who-wfh" is not being checked — ..."). When every reference of a field is set aside, the audit and the scan say that the field is not checked, and a branch conflict is reported alone. A branched rule whose selector was read when the page was built now carries that note on each branch, so the page says why it does not block. A branch whose `when` the server settled false needs no table on the page.
  - `"plausible": [lo, hi]`, in the reference's unit, judges the value when no z-score can be worked out (a blank or unknown sex, a blank or unreadable date, an age or length blank or outside the reference), so a 95 kg infant with a blank date of birth is still implausible (reasons `plausible-low` and `plausible-high`, "Implausible value" in the scan, detail "Allowed 0.5 to 30 kg."). It does not apply on a page that was not sent an input, nor to a rule past the page cap; the post-save audit judges those.
  - `"measureScale"` (0.000001 to 1,000,000) multiplies the typed value before the z-score, as 0.001 for grams typed into a reference in kg. The note says so ("in kg after × 0.001"), and `plausible` is read after the scale.
  - The note names the reference's unit, and every growth finding carries its reference and, where values are kept raw, its z-score. The z-score, with the sex and the age, gives the measurement back, and with the measurement and the sex it gives back the age, so a date of birth. The audit log entry has `reference` always and `z` only when the audit log setting keeps raw values. The Validation scan's detail line adds "Its z-score is -3.40 on the growth reference who-wfa." only when the scan stores values raw, not under the identifier-redacted mode. The durable scan keeps the reference in the new column `uv_finding.growth_reference` and the z-score in `uv_finding.z_score` only beside a raw value preview, and reads the z-score back only beside its preview; expiring or revoking the preview clears the z-score too (schema version 5, applied as version 4 is). The scan engine version is now `engine-3`, so a durable scan started before the upgrade does not finish under the new rules.
  - Sex codes match without regard to letter case, with the same ASCII fold `@UVASSERT` uses, unless the rule sets `"caseSensitive":true`. The dictionary hook refuses `male` and `female` codes that differ only in letter case, and a code that matches two choices of the sex field once case is ignored, unless `caseSensitive` is set.
  - A whole-number `months` field (integer validation) on a reference read by day is refused: it judges a child of 1 month and 29 days as 1 month old. Give `dob` and `at`, days, or a number field or calc that keeps the part month.
  - `index.json` and the tables may start with a byte-order mark, as Windows Notepad saves UTF-8. The SHA-256 still covers the file as saved.
  - `convert.php --check ID --sex male --x N --y N [--folder DIR]` prints the row's L, M and S and one z-score from a reference, read by the module's own code, to compare with the source before a rule uses it. `data/references/README.md` adds tables with one set of rows for both sexes, tables given as a mean and SD (L 1) or log-normal (L 0), references by gestational age, CDC notes (half months, the infant tables' Agemos 0 row, no modified z-scores, BMI ceilings) and the limits.
  - The examples guide's Level 5 gains WHO's limits per indicator, soft-limit advice, BMI from a calc, the age from calcs and why whole months mislead, weight-for-length and weight-for-height with the 0.7 cm correction beside weight-for-age, the WHO 2006 and 2007 references on one field, the page cap, surveys (including multi-page surveys, where an input on an earlier page is read only after submission), a date of birth in an enrolment event, a reference of your own end to end, `plausible`, `measureScale`, corrected age for preterm infants and a Text sex field. Its growth `expect` blocks are replayed in both runtimes (`tests/docs_examples_php.php`, `tests/docs_examples_js.cjs`).
  - New suites: `tests/growth_php.php`, `tests/growth_js.cjs`, `tests/growth_dom_js.cjs`, `tests/growth_module_php.php`, `tests/convert_php.php`; the `@UVRANGE` browser tests now start with the server's page-wide defaults (`tests/page_defaults.json`, checked against `UniversalValidator::defaults()`); `tests/temporal_integration_php.php` covers inputs in another event and a range rule with a qualified `when`.
- **`@UVRANGE` returned values.** A growth rule writes what it worked out into Text fields of the same form: `"return":{"z":"[wfa_z]","lower":"[wfa_low]","upper":"[wfa_high]","range":"[wfa_range]"}`. `z` is the two-decimal z-score. `lower` and `upper` are the smallest and largest measurements, written with `decimals`, whose two-decimal z-score the rule accepts at the low and high limit of `soft` (`"returnLimits":"hard"` takes the hard ones): a measurement inside the range passes, and one unit of the last decimal beyond it does not. `range` is the two as text with the reference's unit: `7.8 to 11.9 kg`, `at least 7.8 kg` with a low limit only, `at most 11.9 kg` with a high one. A rule that returns only `z` needs no limits. For a boy of one year weighing 9.6 kg: `-0.04`, `7.8`, `11.9`, `7.8 to 11.9 kg`.
  - `decimals` is 0 to 6. Without it, a bound is written with the decimals of the measured field (`number_1dp` 1, `integer` 0, `number_2dp` 2, otherwise 1), resolved by the dictionary hook so both runtimes get a number. When the two bounds cross after rounding (a band narrower than the last decimal), `range` stays empty. A limit that no measurement above 0 reaches leaves its bound and the range empty.
  - The LMS formula solved for the measurement, with WHO's restricted branches beyond +-3 SD (`GrowthReference::valueAt`, `QRID_growthValueAt`), brackets the bound; a binary search over whole units of the last decimal then finds the edge the verdict draws, reading each candidate as the field's text and comparing its two-decimal z-score with the limit as the verdict does (`GrowthReference::bound`, `QRID_growthBound`). A limit with three decimals (`-1.881`) therefore gets the bound its own verdict uses. `tests/growth_fixture.json` pins `valueAt`, `bound`, `unitsText` and `outputs` for both runtimes, its `bound` cases checked against an independent search; `tests/growth_php.php` and `tests/growth_js.cjs` check the edge on random rows (seed 90210), and 40,000 random cases agreed between the runtimes.
  - The fields must be Text fields on the form of the measured field (so in its event and instance), and not the measured field, an input of the rule or the record ID. `range` takes no validation; `z`, `lower` and `upper` take none, number validation without a place count, or a place count equal to the decimals they are written with (two for `z`, `decimals` for a bound), since REDCap's `number_Ndp` takes exactly N places; a bound written with `"decimals":0` may also go into an integer field. A field with comma-decimal validation gets a comma. A field filled by REDCap's `@CALCTEXT`, `@CALCDATE` or `@SETVALUE` is refused, since REDCap would overwrite the value, and so is one that shows a widget keeping its own text (`@RICHTEXT`, a BioPortal ontology search). Two rules that return to one field are both refused, naming each other (`markReturnClashes`).
  - With `measureScale` (grams typed into a table in kg), the bounds are in the unit the field holds: `7737 to 11989` for `"measureScale":0.001`. `"unit"` names that unit for `range` (`7737 to 11989 g`) and is taken beside a `reference` only with `measureScale`; without it the range names no unit, since the table's would be wrong.
  - Two references on one field (one branch group each) are judged at the same time, so each owns the fields of its own branches and fills them on its own: a reference whose branches do not apply empties its fields, one the page or the save cannot judge keeps them, and the other reference still fills its own. Two references of one rule may not return to the same field.
  - A rule that returns values may not read a field such a rule returns to, its own included (in `when`, an input, or as its measurement): the save works every returned value out from the values saved before any is written, so a chain would lag one save. The rule that reads is refused, naming the rule that writes.
  - **On the page**, the fields are filled as the page opens, without a change event so the form is not marked as changed, and again after each judgement of the measurement or an input, whatever the verdict. A change sends an `input` and a `change` event, and REDCap's `calculate` and `doBranching` run for the field. A blank input empties the fields, because the rule owns them. A branched rule owns the fields of every branch, so a branch that does not apply, and a `when` that is false, empty theirs. A rule the page cannot judge (an input on a form the page may not show, the table cap, a branch conflict) leaves its fields as they are. A field that already holds the same number spelled another way (`7.80` for `7.8`) is left alone.
  - **On save**, the post-save audit works out the same values for each context it judges and writes those that differ with `REDCap::saveData` in "overwrite" mode, one call per record context with the saved one first, for a form, a survey, an import and the API. A context REDCap refuses (a locked form) is logged on its own and the others are still written. The audit runs in two phases. The rules that return values are judged first, on both paths (rules with event or instance references too), their values are written, and only then is every other rule judged, so a rule on a returned field (an `@UVREQUIRED` on the z-score) judges the value this save wrote. Each phase reads the record for itself and fails alone. A rule with event or instance references is judged in every context of the record, so saving one visit can refill the returned fields of the other visits when an input they read changed (a date of birth on the enrolment form). The write is not audited again (`UniversalValidator::$returnWriting`), and a second save of the same record writes nothing. A saved date the rule cannot read empties the fields, as on the page. A value for a form that has no data yet in that event or instance waits until it has. The project setting "@UVRANGE returned values" (`range-return-no-save`) keeps the page fill and turns the write on save off. The Validation scan never writes (`ruleFindings` works the values out only when `$meta['returns']` asks, and only `auditRule` sets it).
  - A rule past the page's table cap is deferred to the save as before, and its note adds that the fields it returns are filled then.
  - New: `php/ReturnedValues.php` (the trait with `returnsRange`, `ownedReturns`, the queue and `applyReturns`), `returns` in `php/modes.json` (`ModeRegistry::returns`, `returnFields`), `QRID_writeReturned` and `returnValues` in `QRIDRangeInit`. Suites `tests/growth_return_dom_js.cjs` and `tests/growth_return_module_php.php`; the growth fixture gains four sections. `docs/testbed/uvrange_return_test_fields.csv` and section J of `docs/testbed/RANGE_LIVE_ACCEPTANCE.md` are the live fixture and protocol. Mark the fields `@READONLY`; whether REDCap posts a script-written value of a read-only field from the data entry form is recorded in J9, and the save writes it either way.
- **`@UVEXISTS` `"return"`: copy fields of the entry found.** `@UVEXISTS={"in":"[specimen_id]","return":{"lab_site":"[result_site]","record":"[source_record]"}}` looks the value up and writes fields of the entry it found (`record`: its record ID) into fields of this form, up to 10 (`AnnotationRules::MAX_EXISTS_RETURN`). Works in this project and in another one.
  - The values come from the entry where `in` and every `match` matched: the same record, event and repeat instance. A copied field must be on the form of `in` or on a form that does not repeat, and in a longitudinal project on a form of every event the entry can be found in (with `"scope":"event"`, every such event that also holds this field's form; the record ID, copied under either name, is in every event). `"in":"record"` copies fields on forms that do not repeat; in a longitudinal project it needs `event`, now allowed with `"in":"record"` when the rule copies values, and that event must not repeat.
  - The rule owns its fields, as an `@UVRANGE` rule with `return` does: a found value fills them; *not found*, a blank value, a Missing Data Code, a false `when` and a value no branch applies to empty them; *could not check* leaves them. The branch that applies empties the other branches' fields when it fills or empties its own, and leaves them when it leaves its own. When several entries hold the value, the values are copied only if every entry holds the same ones; otherwise nothing is copied, the page adds an amber line under the green "Found" that counts the entries, and the audit logs a rule problem. A user in a Data Access Group gets values only from entries of their own group; a value found only in another group copies nothing, and the amber line says so.
  - Rights: the page fills the fields only for a user who may open every form the lookup reads, the searched field's, the `match` fields' and the copied fields' (`existsReadFields`; the endpoint answers *could not check* otherwise), and the save checks the person who saved against the same forms, logging a rule problem and keeping the fields when they may not. A rule that searches another project checks this field's and the `match` fields' forms here, and the searched and copied fields' forms there, on the page and at the save. `"surveys":true` is refused with `return`. A survey respondent's save neither fills nor empties the fields (`returns.noSurveySave` in `php/modes.json`), and a save with no signed-in user copies no value and asks for none (`withoutReturn`), so no copied field is read and the probe log there names none. A field flagged Identifier there may go only into a field flagged Identifier here.
  - Setup checks when the rule is saved: each field here must be on this form, not this field, not a field the lookup reads, not the record ID, not filled by `@CALCTEXT`, `@CALCDATE` or `@SETVALUE`, not showing `@RICHTEXT` or a BioPortal ontology search, and able to hold every value of the field there (a choice field with each of its codes, the same kind of date or time, a number field with the same decimal mark and, when it fixes its decimal places, the same number of them, any other validation only from the same one; a Text field without validation or a Notes field takes anything). Two rules writing one field, and a returning rule that reads a field such a rule writes, are refused as for `@UVRANGE`; the second refusal now names the reading rule's own tag. In another project, a refusal that would describe how that project is built (its forms, events or choice codes) gives one message, `CROSS_RETURN_UNAVAILABLE`.
  - A rule with `return` always reads every saved value of the searched and copied fields, since the narrowed `filterLogic` read can miss an entry spelled another way. The read is kept for the request and the signed-in user (`existsFullRead`), and each record saved in it is read back in, in place (`refreshExistsReads`), so an import by one user reads the searched project once. A save that copies nothing (a survey, no signed-in user, a saver without the rights, `exists-return-no-save`) asks without "return" (`existsAskedOnSave`), as a rule without it does. One lookup serves both the verdict and the values in a save (`existsLookup` memo, cleared per save, keyed with `serialize` so values that are not valid UTF-8 keep their own answers; never used by the scan).
  - The endpoint (`exists-check`) adds `values` (field here => the value as the page shows it, a date in the field's order, `UniversalValidator::displayFormOf`), or `fill` (`conflict` with `count`, or `withheld`). The page config gets the fields filled (`existsReturnFields`) and those that hold numbers (`existsReturnNumbers`), never where the values come from (`existsReturn` is a server key).
  - On the page (`QRIDExistsInit`), the first answer after the page opens fills without events, so the form is not marked changed; later fills raise input and change. A lookup on its way holds the save even with `"blockSave":"off"` and on a `@READONLY` field. An answer for a value the page no longer holds (changed by a date picker or an autocomplete pick, without an event) writes nothing. A found answer is asked again when the field is judged 30 seconds or more later; a rule with `"blockSave":"off"` does not ask again at Save. A number field holding the same number is not rewritten; any other field is written exactly (`007` replaces `7`). The shared writer `QRID_writeReturned` now writes dropdowns (with the autocomplete companion showing the option's label), radio, yes/no and true/false fields (the hidden value and the matching button), and Notes fields; a dropdown or radio code the page does not offer (`@HIDECHOICE`, `@UVCHOICES`) empties the field, and the page names it in an amber line.
  - On save, `returnsExists` repeats the lookup as the person who saved and queues the stored values for the same `applyReturns` write as `@UVRANGE`. New project setting "@UVEXISTS returned values" (`exists-return-no-save`) keeps the page fill only, and the lookups made at a save that writes nothing ask for no values; each mode now names its own switch in `php/modes.json` (`returns.noSave`), and `returns.sameNumber` says which mode compares every returned field as a number. The Validation scan never writes.
  - Another project: the searched project lists the fields others may copy in the new agreement column "Fields of this project whose values it may copy" (`exists-consumer-returns`, `record` for its record ID), only under "Only users who have rights"; a rule copying a field not listed gets the one setup error. The Configure dialog refuses the list under the other answer mode and names that are not fields. The probe log there adds `returned` (the fields the rule copies) to each lookup that asks for values, and `copied_from` (the record the values came from, a keyed hash when "How to log invalid values" is "none", left out when "off") when values were handed over. A lookup from a survey page, or at a save that writes nothing, asks for none.
  - Suites `tests/exists_return_php.php` and `tests/exists_return_dom_js.cjs`.
- **`@UVUNIQUE` `"also"`: look for the value in other fields too.** `@UVUNIQUE={"also":["typed_id"]}` on a scanned `scan_id` refuses a value that another record holds in `scan_id` or in `typed_id`. Up to 5 fields; Configure dialog row "Other fields to look for the value in" (`unique-also`). The search runs one way, so a second tag on `typed_id` with `"also":["scan_id"]` is needed to stop a typed ID that was scanned earlier. The record being saved is never compared with itself; to keep two fields of one record apart, use `@UVASSERT`.
  - Each `also` field must exist, be a Text, Notes, dropdown, radio, yes/no, true/false, SQL, slider or calc field, and store the same kind of value as the tagged field: both text, or both numbers with the same decimal mark. `with` fields still form the key, so `{"with":["site"],"also":["typed_id"]}` matches only another record with the same `site`. A field cannot be in both `with` and `also`, `also` cannot be used with `"scope":"record"`, and every rule on one field must give `also` the same value (Branching conflict `differing-key`). The dictionary hook and the Configure dialog refuse each of these.
  - A placement that could never match is refused when the rule is read (`alsoPlacementProblem`, both channels): an `also` field and a `with` field on two different repeating instruments, an `also` field on an instrument no event collects, and under `"scope":"event"` an `also` field in no event with the tagged field. An `also` field on a form that does not repeat is found beside `with` values on a repeating one, at the endpoint and in the scan alike. Where the instrument-event mapping or the repeating setup cannot be read, nothing is claimed.
  - The list stays on the server (`serverKeys` in `php/modes.json`). The live check, the post-save audit and the scan read `also` fields with the same form rights as the tagged field. The survey opt-in is refused when an `also` field is an Identifier or sits on another instrument than the tagged field, so a respondent is only told about fields of the survey they are filling in; the endpoint checks both again at each request. A blank value or a Missing Data Code in an `also` field matches nothing.
  - Staff see which field holds the value ("This value is already recorded in field typed_id (record 9)"), unless the record is in another Data Access Group, where neither the record nor the field is named; surveys see the usual message. Because `@UVUNIQUE` now has a server-only key, a survey page shows every `@UVUNIQUE` configuration error as the generic "this check is not set up correctly" text, as it already did for `@UVEXISTS`.
  - The validation scan and the durable scan report the record whose tagged field repeats a value held elsewhere. Values the rule only looks in are collected as lookups and never reported (`collectUniqueLookups`). The durable scan stores them in a new column, `uv_unique_candidate.lookup` (schema version 4, one `ALTER TABLE ... ADD COLUMN lookup TINYINT UNSIGNED NOT NULL DEFAULT 0`, applied with version 3 when the module is upgraded, enabled, or its system settings are saved): a group of lookups only is settled at discovery, and emit writes checked values only. Each `also` field adds lookups per tagged field and per `with`/scope/letter-case combination of the rule's branches.
  - Saving the form of an `also` field does not re-check a rule with event and instance references (`TemporalRules::fields($rule, false)` leaves out refKeys of role `lookup`).
  - New suite `tests/unique_also_scan_php.php`; `tests/hook_php.php`, `tests/hosting_php.php`, `tests/temporal_integration_php.php`, `tests/annotation_php.php`, `tests/branching_php.php`, `tests/registry_php.php`, `tests/missing_codes_php.php`, `tests/scan_schema_php.php`, `tests/unique_dom_js.cjs` and `tests/mysql/cases/uniqueness.php` cover the rest.

### Fixed

- **A growth table read between two rows whose L have opposite signs could score every measurement 0.** On a table read with `"lookup":"linear"` (a reference of your own), the L between a row with L below 0 and one above can come out as rounding noise such as 5.6e-17. The L-not-0 formula then raises y/M to that power, gets exactly 1, and gives a z-score of 0 whatever was measured, so the check passed every value. An L nearer 0 than 0.000001 now takes the L = 0 formula, in the z-score, the bounds, the percentile and the values at a z-score, in both runtimes; the formulas differ there by about L(Sz)²/2. The bundled WHO tables never read between such rows.
- The CI workflow now lints `php/ValueStamps.php` and checks that the release package carries it.
- `tests/growth_php.php` counted its checks wrong: one block reused the counter, so the total printed was the number of random rows plus the checks that followed. It now counts every check.
- **A dropdown option hidden by `@UVCHOICES` came back in the wrong language under Multi-Language Management.** MLM translates the choice labels it finds on the page, and the engine kept hidden options off the page, so an option hidden before a language switch returned in the old language, and an option hidden when the form opened was never translated (the engine binds before MLM's first pass). Live-found on REDCap 17.0.6, pid 149: a French page showed "Yaounde North" untranslated. Hidden options now wait in an unnamed, disabled `<select>` inside one hidden box (`#uvalidate-choice-parking`, inside `#center` on a data entry form), where MLM still reaches them. The box sits outside every field's row and is never submitted. Saved codes were never affected. `tests/mlm_dom_js.cjs`.
- **The save dialog listed field labels in the language the page opened in.** Labels were read once, when each field was bound, so after an MLM language switch, and on any page MLM translated after load, the dialog listed base-language labels. The dialog now reads each label when it opens (`QRID_guardLabel`), and falls back to the label read at bind time.
- **On a survey with question numbers, the save dialog named fields by their variable name.** The label lookup took the row's first `labelrc` cell, which on such a survey is the empty question-number column, so a respondent read "Cannot save yet — please fix the flagged field(s): block_hard". The lookup now asks REDCap's `<label id="label-<field>">` and the input's `aria-labelledby` first, and skips empty cells. Survey pages without MLM had the same fault.
- **A calc result, a slider, a radio's reset link and REDCap's Today and Now buttons were not judged until another event.** REDCap 17 writes these values from script and raises no input, change or blur event, so a `@UVRANGE` note on a calc or a slider, a `@UVWINDOW` verdict after Today, a `@UVEXISTS` "Found" that stayed green after the reset link cleared the radio, and a `when` condition reading such a field kept the old answer (live-found on 17.0.6, pid 151). The shared change registry now compares each bound value with the value its last event saw and announces a difference nobody announced, every 400 ms. Typing is still heard by its own events, so a number half typed is never judged. `tests/silent_change_dom_js.cjs`.
- **The save dialog named a blocked field by its code, not its label.** Window, range, exists, unique, constraint, required and choices rules register their own guard object, and the shared registration overwrote the label the rule had read from the field's row with the field name: "Cannot save yet: uw_live" instead of the question the person sees.
- **The validation scan reported `@UVUNIQUE` duplicates the live check did not see, and missed one it did.** Two branches of one rule that differ in `with`, scope or letter case built group keys the same way, so an exact "abc" under a `"caseSensitive":true` branch was grouped with "ABC" under a case-ignoring one and both records were reported. Group keys now name the way they were built. A rule with a `when` skipped other records whose own `when` was false, while the live check and the post-save audit search every other record: a value repeated on such a record is now reported on the record that was checked. Both scans follow the live check.
- **The durable scan blocked `@UVUNIQUE` groups on a repeating instrument.** Its re-read looked for instance 1 in the event's base row, where a repeating instrument's field is blank, so the group was blocked as "two different values share a hash" and the run's uniqueness coverage was reported blocking. The re-read now reads each value where its form stores it: `repeat_instances` for a repeating instrument, every instance included, and the `""` bucket for a repeating event.
- **`uv_unique_candidate.scope_key` was always `project`.** It now holds the rule's scope.

- **`@UVUNIQUE` on a branched rule asked the server about another branch.** The server chose the branch from the saved record while the page used the values on the form, so a selector changed and not saved yet, or a new record, got an answer for the wrong branch or none. The page now sends its branch values, as for `@UVEXISTS`.
- **A late `@UVUNIQUE` answer could paint over the current one.** A cached answer now supersedes any request still in flight.
- **A `@UVUNIQUE` or `@UVEXISTS` value typed and saved at once was decided before its answer arrived.** Save now re-checks and waits for it.
- **A condition on a D-M-Y or M-D-Y date compared the text as shown on the page.** `[visit_date]>'2026-03-01'` in a `when` or an `@UVASSERT` ordered `15-03-2026` by its day on the page, while the post-save audit compared the stored `2026-03-15`. The page now gets the form's day- and month-first date fields (`dateFormats`) and compares their values as REDCap stores them, so the page, the audit and the scan agree. Values sent with a live lookup for a branch condition travel in the stored form too, and a condition with event and instance references compares a field of the page the same way, a binding's match key included. A match key changed on the page, which names other saved data than the page was given, says the rule is checked after the save. A date still being typed is compared as typed.
- **A branch conflict in `@UVWINDOW` or `@UVEXISTS` lifted an `@UVALIDATE` block on the same field.** The conflict notice now clears only the guard of its own mode.
- **`@UVUNIQUE` on an autocomplete dropdown put its message between the dropdown and REDCap's widget.** It now sits after the widget, which gets the outline.
- **`@UVUNIQUE` `with` fields on another page of a multi-page survey were compared as blank.** The page leaves them out and the server reads the saved values.
- **A branched rule's scan findings now carry that branch's wording.** In the scan's own result (`scanProject`), a finding names the branch that judged it, and the report's rule snapshot keeps each branch's message and detail values, so a finding shows its own branch's message and limits. Before, a branched rule showed the catalog wording with no detail line. The stored durable scan does not keep the branch yet; its report exporter has not shipped.
- **Missing data codes were judged as values.** A field marked with one of the project's missing data codes (REDCap's "M" button, or an imported `UNK` or `-99`) holds the code, which REDCap does not validate. The module judged it anyway. A check character or format failed, `@UVASSERT` and `@UVWINDOW` reported it, `@UVRANGE` held the save on "not a number" or "below the plausible range", `@UVEXISTS` looked it up, and `@UVUNIQUE` reported every record marked `UNK` as a duplicate of the others. Each mode now declares in `php/modes.json` what a code means to it (`missingCodes`): `skip` treats the field as blank, on the page, in the post-save audit and in the scan; `@UVREQUIRED` (`answer`) counts the code as an answer. The page receives the codes (never their labels) as `missingCodes`, `unique-check` answers a code as not used, and `exists-check` as nothing to look up. A `match` field or a `@UVWINDOW` "from" date holding a code is treated like a blank one. A code in a field a rule only refers to, in `when` or in an `@UVASSERT` expression, is read as the code itself, as REDCap's own logic reads it. An `@UVUNIQUE` answer still on its way when the field is cleared or marked with a code no longer shows on it ("already recorded" under `UNK`), and the field tests of the ID check (`validators.<field>.test`) answer a code with null, as the other modes' do.
- **The module log was not written for a save with no signed-in user.** With framework 11 and later, `log()` throws when nobody is signed in unless `config.json` sets `enable-no-auth-logging`, so post-save audit findings from survey saves and from saves made without a user were lost. The flag is now set.
- **No deprecation notices on PHP 8.4.** `ScanStoreUnavailable::__construct()` and `ScanWorker::batch()` took a typed parameter with a null default, which PHP 8.4 reports as an implicitly nullable type. Both are now declared nullable.

### Security

- **Rights in one project are never read as rights in another.** `userFormRights()` fell back to `\REDCap::getUserRights()`, which answers for the project of the request whatever project is meant. The fallback now runs only for that project. Rights in another project come from the framework's project-scoped `getRights()` alone (`userRightsIn()`), with expiry enforced.
- **`unique-check` and `exists-check` refuse a record outside the caller's Data Access Group.** Both read saved values of the record the request names; a group user naming another group's record could learn about its values. Such requests are refused, and so is a record whose group cannot be read.
- **`unique-check` now checks the signed-in caller's form rights and rate.** A signed-in user who could not open the form holding a `@UVUNIQUE` field (or one of its `with` fields) could still ask whether a value was used there. The endpoint now answers only about forms the user may open, and refuses when the rights cannot be read. Signed-in lookups are limited to 60 a minute per session, one budget shared with `exists-check`; the survey limits are unchanged.

### Changed

- **An unquoted `@UVASSERT` or `@UVREQUIRED` condition is read whole.** `@UVREQUIRED=[consent]='1' and [site]<>'9'` was cut at the first space, so the rule checked only `[consent]='1'` and took the rest as a note. The parser now reads the longest complete condition, up to the end of the line or the next action tag (`Logic::parsePrefix`, `AnnotationRules::extractTagsDetailed`). Text after a complete condition is still a note. Text that goes on with `and`, `or`, `not (` or `not [`, a comparison, or one of `&&`, `||`, `&`, `|` and `!`, and does not finish the condition is refused with "put the whole condition in quotes", since the end of the condition cannot be told; for `&&`, `||` and `!` the error then also names the word to write. So is a condition whose next line starts that way, since an unquoted condition ends with its line. The reader tries no candidate end past 500 characters, the most a condition holds, so an 80 KB annotation line is read in milliseconds. `"bareValue":"condition"` in `php/modes.json` names the modes whose bare value is a condition (`constraint`, `required`); the others still read one word, and `ModeRegistry` refuses any other value.
- **Two branches whose `when` conditions mean the same are refused, however they are written.** The check compared trimmed text, so `[a]='1' and [b]='2'` beside `([b]='2') AND [a]="1"` passed as two conditions, and both branches could apply to one record. Conditions are now compared by their parsed form (`Logic::canonicalKey`): keyword case, parentheses that do not change the grouping, quote style, `!=` against `<>`, the order of `and`/`or` members, the side of a comparison and spacing do not count. Letter case inside text literals does not count either, unless the rule sets `"caseSensitive":true`. A condition that does not parse is compared as text, as before.
- **`&&`, `||` and `!` in a condition are refused with the word to write.** The error named only the unexpected character. It now reads `uses "&&" — write "and" instead`, `uses "||" — write "or" instead`, or for `!` `write "not" instead, or "<>" for "not equal"`, on the page and on the server alike.
- **The browser reads a condition padded with spaces at once.** `QRID_whenParse` trimmed the condition with a regex that took seconds on a long run of spaces; it now walks in from each end. A condition of 200,000 spaces is refused as empty in milliseconds (`tests/when_js.cjs`).
- **A reference error in an `@UVASSERT` test names the "assert" condition.** `Logic::checkRefs` worded every error as one in the "when" condition; callers now pass the key.
- Tests: compound `when` with `and`, `or`, `not` and parentheses on every mode (`tests/annotation_php.php`, `tests/when_dom_js.cjs` for `@UVALIDATE`, `@UVASSERT` and `@UVREQUIRED`, `tests/choices_dom_js.cjs`, `tests/range_module_php.php`, `tests/window_module_php.php`), keyword case and precedence rows plus the four refusals in `tests/when_fixture.json`, mixed keyword case in `tests/gen_when_fuzz.cjs` (`tests/when_fuzz.json`, 6,048 cases, both runtimes agree), and new sections in `tests/branching_php.php`, `tests/registry_php.php`, `tests/when_php.php` and `tests/hook_php.php`.
- **`@UVRANGE` refuses `decimals`, `returnLimits` and `percentileDecimals` on a rule whose `return` has no value they shape.** `"return":{"z":"[wfa_z]"},"decimals":3` was taken and did nothing; it is now a configuration error naming the values `decimals` applies to (`lower`, `upper`, `range`, `valueAtZ`, `valueAtPercentile`). `returnLimits` applies to `lower`, `upper` and `range`, `percentileDecimals` to `percentile`. The limit messages name the key written (`"return" "upper" is made from the high "soft" limit, ...`).
- **`@UVUNIQUE` ignores letter case by default, and compares numbers by value.** `SP-1` and `sp-1` are now duplicates, as are `007` and `7` in a field that holds numbers (an integer or number Text field, or a slider). `"caseSensitive":true` restores the exact comparison; it now governs the duplicate check as well as the `when`. The live check, the post-save audit, the Validation scan and record scope (`"scope":"record"`, whose page check carries its flags in a `same:FOLD:MARK` operator) all use the `@UVEXISTS` key function, so the two tags agree when one field carries both. The live check's filtered read compares as the rule does (`lower([field])` for letters under a rule that ignores case, an unquoted number in a field that holds numbers). A value it finds settles the check; a miss is confirmed by a read of the whole field, since the filter cannot see a saved value with spaces around it. On a survey every read of the whole field (a value with a character the filter cannot carry, a Data Access Group rule, that confirming read) is made only within the survey read budget, which `@UVEXISTS` shares (60 a minute per project); a spent budget answers "could not check", never "not used before". Save asks again about an "already used" the page has held for 30 seconds or more, and keeps it when the server cannot answer. A saved Missing Data Code is never a duplicate, letter case ignored or not, in record scope too. The browser's trim of a looked-up value no longer uses a regex, which took seconds on a value with a long run of spaces inside it, and neither does its removal of trailing zeros from a number (`QRID_trimZerosRight`, also used by `@UVRANGE` and `@UVASSERT` comparisons), which took seconds on a typed number with a long run of zeros inside it. The durable scan compares a duplicate group's re-read values in the same form, so a group joined by letter case or by number no longer stops as undecided.
- The durable scan's engine version is now `engine-2` (`ScanService::ENGINE_VERSION`), so a scan started under the exact comparison stops instead of finishing under the new one.
- `@UVREQUIRED`, `@UVUNIQUE` and `@UVCHOICES` share one check of the `when`, `blockSave` and `message` keys (`AnnotationRules::checkCommon`), with the same messages as before.
- The validation modes (one per action tag) are now listed in one file, `php/modes.json`: the tag, its rule types, the field types it accepts, its parser, validator and findings method, the keys its rules carry, and its scan labels. The server reads it through `php/ModeRegistry.php`. `tests/gen_mode_registry.cjs` writes the browser's copy into `js/engine.js`, and CI fails when that copy is stale. Before, each of these lists was kept by hand in about a dozen places. Behaviour is unchanged: `tests/registry_php.php` holds copies of the replaced lists and fails if the registry stops reproducing them.

### Fixed

- A stored Configure-dialog rule whose type is `choices` (a mode the dialog has no boxes for) now shows a configuration notice naming the `@UVCHOICES` action tag. It used to be assembled from the check-character boxes and refused with an unrelated message.
- **Long numbers no longer stall a save or a scan.** A data-entry user could type a number of up to 4,096 digits into a field read by an average, sum or minimum/maximum. Each member was then scaled and re-summed for every entry of the record, one digit at a time, and none of that work counted against the evaluation budget. With 160 repeat entries of 4,000 digits one audit took 166 seconds and one scan 260 seconds. Multiplication and addition now work in machine-integer blocks, and decimal arithmetic on values of 64 or more characters is charged to the record's budget each time it runs. The same record now finishes in about 0.2 seconds; entries past the budget are reported as unchecked ("context limit or evaluation budget reached") instead of being decided. Values shorter than 64 characters cost nothing extra, so ordinary data is checked exactly as before. (Wargame 2026-09-23, P1.)
- **A long `events` list no longer stalls a save.** A binding's `events` list accepted repeated entries, an entry for an event with no saved row cost no budget, and every relative entry re-scanned all of the project's events for every entry of the record. A 64 KB annotation repeating `previous-event-name` 2,900 times made one save take 70 seconds at 50 entries. An event listed twice is now refused when the rule is configured ("lists event … more than once"), event names are resolved once per request, and an event with no saved row costs one unit like any other read. The largest list still accepted, every event once plus the relative selectors, takes about 30 ms for that record. (Wargame 2026-09-23, P2.)

- A `when` condition on `@UVCHOICES` that names a field the project does not have is now reported as an `@UVCHOICES` configuration error. It was reported under `@UVALIDATE`, the wrong tag.
- **`@UVUNIQUE` on a D-M-Y or M-D-Y date field now finds duplicates while the user types.** The page sends a date the way the field shows it (`31-12-2024`) and REDCap stores `2024-12-31`, so the live check compared the two and always answered "Not used before". The server now rewrites a complete date or datetime into the stored form before it compares, for the field and for each `with` field; a date still being typed is compared as typed. A record-scope rule (`@UVUNIQUE=record`) had the same mismatch on the page; it now compares the typed date in the stored form with the other entries' saved dates. The post-save audit and the Validation scan read stored values on both sides and were not affected.

### Upgrade note

- **An unquoted `@UVASSERT` or `@UVREQUIRED` condition with spaces in it is now enforced whole.** A record that passed on the first comparison alone can now show the notice or the assert message, and may be blocked when the rule blocks saves. The rule's parsed form changes, so the Validation scan counts it as a changed rule and checks its fields again. A rule whose unquoted condition is followed by `and`, `or`, `not (`, `not [`, a comparison or one of `&&`, `||`, `&`, `|` and `!` that does not finish it, on its line or at the start of the next, shows a configuration error, and is not checked until the condition is put in quotes. To keep the old meaning, quote only the first comparison: `@UVREQUIRED="[consent]='1'"`.
- Two branches whose `when` conditions differ only in how they are written get a configuration error until one condition is changed or the branches are merged.
- A `@UVRANGE` rule that writes `decimals` or `returnLimits` beside a `return` of only `z` gets a configuration error after the upgrade, and the field's check stops until the key is removed. Removing it changes nothing the rule writes.
- **`@UVUNIQUE` now treats values that differ only in letter case as duplicates.** A project that already holds `SP-1` and `sp-1` (or `007` and `7` in an integer field) in a unique field gets duplicate findings after the upgrade, and the live check blocks the second spelling. Add `"caseSensitive":true` to a rule whose values differ by case on purpose.
- A binding whose `events` list names the same event twice now shows a configuration notice and is not evaluated until the repeat is removed. Removing it does not change the rule's result, because members were already counted once.
- The agreement setting of a searched project is now labelled "Fields of this project it may search or filter on" (the setting key is unchanged), and its setup error says the agreement must list "every field this lookup searches or filters on". A rule with `where` into another project needs its `where` fields on that list.

### Documentation

- The `alternates` section of `docs/action_tag_validation_examples.md` is rewritten as a set of tested recipes: several studies in one field, the same length with and without a check character, legacy and checked IDs of one study, formats with different separators, more formats than the 8-entry limit, per-entry `source` and `strip`, `expectedIds`, and choosing the format list with `when`. It also lists every rule refused when saved, with its message, and the rules that save but may not do what the designer meant.
- Each recipe carries a block of tested values (`input => result`). CI runs every line through the server verdict (`tests/docs_examples_php.php`) and the browser engine (`tests/docs_examples_js.cjs`), and each refused example must be refused for the reason printed beside it.
- Phase 2 example patterns use site digits `[1-9]` (`SK[1-9]`, `DT[1-9]`, `ST[1-9]`), matching the studies' current ID registry.
- `@UVRANGE` gains Level 7 in `docs/action_tag_validation_examples.md`: a step-by-step walkthrough of a growth reference of your own, from the CSV to a rule, with three worked tables (height-for-age by month read with `linear`, weight-for-length every 0.5 cm with `--scale 2`, and birth weight for gestational age built from a mean and an SD per week and written per day). It shows each `convert.php` command with its output, the index entry and why each key is set, the folder and the system setting, `--check` with the z-score worked by hand, the rule with tested values, how to choose `lookup`, `valid` and `adjust`, tables of other shapes (CDC half months, a table by year, one set of rows for both sexes, log-normal, a newer WHO table), changing a table later, and each configuration error with what to do. The made-up tables are in `data/references/examples/`. `tests/convert_php.php` runs every command the guide prints and checks that it rebuilds the committed table byte for byte and prints what the guide shows, and the docs tests read the folder as a folder of extra references, so the walkthrough's values are tested in both runtimes.
- The save check compares the characters kept by each entry of a one-ID `alternates` rule as well as a pooled one, so a one-ID rule mixing `-` and `/` separators needs `keepChars`. This is now documented.
- `@UVWINDOW` is documented in the README, the user guide FAQ, `docs/action_tag_validation_examples.md` (five levels, recipes, key and limit tables, cheat sheet, and twelve refused examples that CI checks), and `tests/README.md`. The examples page no longer says "five tags".
- `docs/testbed/WINDOW_LIVE_ACCEPTANCE.md` is the live run sheet for pid 149, with its fixture `docs/testbed/uvwindow_test_fields.csv` (31 fields on one new instrument). It also covers the `@UVUNIQUE` D-M-Y fix, the clock margin, conditions on D-M-Y dates and the `@NOW-UTC` refusal.
- `@UVRANGE` is documented in the README, the user guide FAQ, `docs/action_tag_validation_examples.md` (four levels with a tested `expect` block, recipes, key and limit tables, cheat sheet, and twelve refused examples that CI checks), the site and `tests/README.md`. `docs/testbed/RANGE_LIVE_ACCEPTANCE.md` is its live run sheet for pid 149, with the fixture `docs/testbed/uvrange_test_fields.csv` (19 fields on one new instrument) and a pilot step that records how REDCap stores a comma-decimal value.

### Changed

- **Validation scan, storage cost (remediation wave 6).** Findings are written in batches of up to 500 per statement instead of one statement each, which shortens the time a scan holds its run lock during a commit. Writes whose row count is never read no longer make a second database round trip to fetch it. The "is every record finished" check stops at the first unfinished record instead of counting all of them, and is pinned to the index that answers it.
- The scan's memory budget now sizes each batch from the memory the previous batch needed at its peak, measured on real usage. Remaining headroom is still measured on PHP's allocated arena, which is what `memory_limit` applies to.

- The scan page tells someone watching a scan, as opposed to the tab that is driving it, when no progress has been recorded for two minutes.
- The `collectionGaps` policy value reads `unimplemented`, because no collection-gap detector exists. Stored scan fingerprints are unaffected.
- **Validation scan, report groundwork (remediation wave 7).** A stored finding can now be turned into a report row and a CSV line (`Scan\FindingRowMapper`, `Scan\ScanReport`). The value cell distinguishes an empty field, a value the scan did not keep, one that has expired, one withheld from this reader, an Identifier, and a value cut short. Record ids leave hashed by the same formula as the module log when the project's logging mode requires it. Nothing calls these classes yet: the findings page and the export stay off until a later release.
- The survey uniqueness throttle makes one fewer database round trip per check.
- Internal scan interfaces changed for the review fixes: `DuplicateFinalizer::step()` takes a read limit as a third argument and reports `read`; `ScanStore::claimPending()` takes an optional attempt limit and exhausted state; `commitBatch()` reports how many records it held through an optional fifth argument. Any out-of-tree implementation of these interfaces must add the parameters.

### Fixed

- **Validation scan, what a finished scan reports (remediation wave 7).**
  - A project whose only problem was duplicated values could finish as clean. The clean decision now counts active findings from the scan summary, which includes duplicates, instead of a counter that only per-record checks advance.
  - A record that the data export left out on every attempt was recorded as deleted, and a deleted record does not reduce coverage. It is now recorded as deleted only when the project confirms it no longer holds the record. Otherwise it is reported as unreadable, and the scan cannot report full coverage.
  - Rule problems met while records are examined, and not only those known when the scan is planned, now prevent a clean result. Each is recorded once per scan, however many records or workers meet it.
  - A scan that had neither finished its record list nor proved the project stood still was stored as "every record on the opening list was checked". It is stored as partial.
  - The progress line counted records that could not be read or stored as checked, so a scan that stored nothing could read "12 of 12 records (100%)". It now counts examined records and states the rest: "8 of 10 records checked; 2 could not be checked". The progress bar still reaches 100% when the scan finishes. The line is unchanged when nothing was excluded.
- The scan run now stores its clean decision, the reason it ended, and its counts of collection gaps, rule problems and records not examined. Failed, cancelled and expired scans store no clean decision. Scans finished before this release have none either, which means "not certified".
- `ScanPageView::verdict()`, an unused second implementation of the clean decision that disagreed with the one in use, is removed.
- In the scan report, a pooled ID field with several problems now says which: the general line "One or more IDs in this field are not valid." is followed by one sentence per problem, such as "The same ID appears more than once in this field." A problem the wording file has no sentence for is named.
- A rule problem that names an event or an instance in its sentence was recorded once per record during a durable scan. It is recorded once per rule and kind.
- **Validation scan, adversarial review of waves 6 and 7.**
  - A scan in which every record in scope was deleted before it could be examined, or whose record list emptied after planning, was certified clean. A scan that examined no record is now reported as covering no records and is never clean.
  - The scan panel showed a finished scan with rule problems exactly as it showed a clean one. It now says when a finished scan does not certify the project, and how many rules could not be evaluated.
  - A rule-problem explanation cut inside a multi-byte character made a strict MySQL or MariaDB server refuse the whole batch it was written with, so those records were never stored and the problem was never recorded.
  - A batch of records with many findings each could exhaust `memory_limit` while its findings were written, and the next worker died on the same batch. Findings are written 500 at a time, and a batch stops early when the next record would not fit in memory.
  - A record whose evaluation ends the PHP request (memory or time limit) was retried for ever and the scan never finished. Each such retry now counts as an attempt; after the configured number the record is reported as not examined.
  - The memory budget let cheap duplicate-grouping steps raise the batch size used by the next step that reads whole records, which could exhaust memory. A request that started with more than 60% of `memory_limit` already in use did no work at all, on every attempt. Below PHP 8.2 a batch could grow past what memory had proved. A `memory_limit` written in hexadecimal, octal or binary turned the memory guard off.
  - A record missing from REDCap's record-list cache while the cache was being rebuilt could be recorded as deleted, and the scan could still claim full coverage. A deletion is now confirmed against the project's data, and the cache is used for the record list only when REDCap reports it complete.
  - A record whose every field read by the scan was blank was never examined, so a blank `@UVREQUIRED` field on it was never reported: the direct scan listed it as "requested but not returned" and the durable scan as unreadable on every run. Both scans now read the record-id field as well.
  - Under `log-values = none` a finding on the record-id field showed the raw record id in the report's Value column, beside the hashed Record column. The value is withheld.
  - A scan whose browser tab had been closed was reported as stalled after two minutes, with advice to stop it and start again, and so was a scan being stopped and a long planning step. These now read "paused" (press Continue) or "stopping". "Stalled" means a worker holds the scan and nothing is finishing.
  - A tab watching a scan it was not running asked for its status once and never again. It now keeps checking, backing off to every 30 seconds, until the scan ends.
  - A record-attempts setting above 254 meant a record could never be given up on, and the scan page re-sent requests without pause. The setting is held to 1–254.
  - A cancelled or failed scan could report "nothing found" over duplicate-value findings already stored.
  - Two tabs running one scan could count the same summary page twice.
  - A database read that the framework answered with `false` was taken as an empty result, so a failed read of the scan summary could store a clean decision. It is now a storage failure.
  - Catch-up treated an empty answer from the record-existence check as a deletion, and an existence check that failed stopped catch-up. Only an explicit "not there" is a deletion; a failure means "still there".
  - A batch whose records had all been taken over by another worker made the worker skip its rule-problem notes for the rest of the request.
  - Under a lenient `sql_mode`, a finding missing a required value was stored with a database default. The store now refuses it.
- In the scan report groundwork (not yet visible): a duplicate-value finding showed an empty field, the record-id posture defaulted to the most disclosing option, the cache of hashed record ids grew with every record, a report accepted another project's scan row, only the Value cell was checked for valid UTF-8, an Identifier list given in the wrong shape was read as "no identifiers", unknown pooled-ID problem bits were dropped, the fallback sentence could name a different rule number than the Rule column, and a value cut on a byte no character starts with was labelled truncated instead of not-text. All are fixed.

### Verification

- The database matrix (MySQL 5.7 and 8.0, MariaDB 10.5 and 10.11, default isolation and `READ COMMITTED`) asserts the statement count of a findings batch, that a duplicate finding in a later chunk still refuses the whole batch, and the query plan of the completeness check. Without the index hint, three of the four engines chose a plan that walks the whole manifest.
- For wave 7 the matrix asserts the stored clean decision as `clean IS NULL` on the server, a duplicates-only project finishing complete and not clean, a rule problem marked from two connections landing as one row, and the production record-existence query telling a hidden record from a deleted one. It also found a defect the in-memory store could not: a variable name shared with the supersede statement dropped every rule-problem mark in a batch that closed earlier findings.
- The report layer has its own suite, `tests/scan_report_php.php` (111 checks). It renders one record through the legacy scan and through the durable evaluator and compares every cell, and each group carries a control that shows its assertion can fail. 14 mutations of the new code were each caught.
- Waves 6 and 7 were reviewed adversarially before merging: six reviewers, each on its own copy of the tree, with executed reproductions on PHP 7.4 and 8.3 and on MySQL and MariaDB. They found 7 high, 10 medium and 17 low findings. All were fixed, including those older than these waves, and each fix has a test that fails when the fix is reverted. A second round reviewed the fixes. The findings and what changed are recorded in `reports/scan-remediation-plan-2026-08-25.md`.
- For this release candidate the database matrix (MySQL 5.7 and 8.0, MariaDB 10.5 and 10.11, each on the default isolation and `READ COMMITTED`) passes with 837 and 839 checks and no tables left behind, and the PHP suites pass on PHP 7.4, 8.1, 8.3 and 8.4. Live REDCap acceptance of the growth chart, `@UVEXISTS` `where` and the scan changes is still pending.

## 2.1.0-rc.2 — 2026-10-07

**Same-length families with and without a check character.** A pooled rule with `alternates` can now mix a format-only family and a check-bearing family of the same length when their patterns cannot match the same value. Real projects need this. The HIV viral-load field takes `C`–`Z` codes that carry a check character and legacy `A`/`B` codes that do not, all six characters long. Until now that rule was refused when saved.

### Changed

- **Check-bearing alternates own their shape.** A value whose shape matches any check-bearing alternate must pass that alternate's check character; format-only alternates are tried only when no check-bearing pattern matches. This applies to single-value and pooled fields, in the browser and on the server, and does not depend on declaration order. In a pooled field ownership is per declared length. Previously the first accepting alternate won.
- **Exact overlap test.** The save-time check for a format-only pattern that accepts a value a check-bearing pattern also accepts now searches both patterns for a common value instead of sampling two members of the check-bearing one. The sampler missed overlaps such as `SK[0-9]+[0-9A-Z]` beside `[A-Z0-9]{9}` (both samples were four characters long) and `[A-Z][0-9]{4}[0-9A-Z]` beside `[B-Y0-9][0-9]{5}`. A backreference, or lookaround whose effect cannot be settled, still makes the rule refused.
- The pooled refusal of a format-only alternate sharing any length with a check-bearing one is replaced by that test, run at each length the two share. Pooled alternates that share no length are not compared.
- The overlap refusal stays even with shape ownership. Ownership only covers mis-scans that keep the check-bearing shape; one that breaks it (an `O` for a `0`, a dropped digit) would land in an overlapping format-only shape and pass on format.
- Overlap messages now describe that failure instead of "whichever alternate accepts first wins", which is no longer how alternates are chosen.
- Patterns using `{,n}` or a quantifier with spaces (`{2, 3}`, `{ 2}`) are refused when saved, in the browser and on the server. JavaScript and PCRE before 10.43 read them as literal text; PCRE 10.43 and later (bundled with PHP 8.4) read them as quantifiers, so a server upgrade would have split the two runtimes. Write `{0,n}` or `{2,3}`, or escape the brace (`\{`) for literal text.

### Fixed

- Pooled cleaning no longer treats regex syntax as separator characters. The comma of a `{n,m}` quantifier and the `:`, `=`, `!`, `<`, `>` and group name of a `(?...` prefix were kept, so a pooled `[A-Z][0-9]{6,7}` field reported the commas typed between IDs as junk, and an alternate using `(?:...)` or a lookahead beside one that did not was refused with "disagree about which characters survive cleaning". Both runtimes now share one reader, `CheckCharacter::patternLiterals` and its JavaScript twin.
- An escaped separator (`\:`, `\/`, `\x3A`) is now kept by pooled cleaning like an unescaped one. It used to be dropped, so every member of a pooled `A\:B[0-9]{3}` field read as junk.
- Rules whose alternates agreed about kept characters only because the old reader counted regex syntax (the `:` of `(?:` beside a literal `:`) stay accepted when the field's cleaning is unchanged by the new reader.

### Upgrade note

- Some rules that saved under 2.1.0-rc.1 overlap in a way the old sampler missed and are now refused, with a message naming both entries and an example value. An existing field with such a rule shows a configuration notice and is not validated until the overlapping format-only pattern is narrowed. Each of these rules let a shape-breaking mis-scan of the check-bearing family pass on format. In a 6,000-rule random comparison, 161 rules moved from accepted to refused, every one with a confirmed common value.
- A rule whose pattern uses `{,n}` or a spaced quantifier is now refused the same way; rewrite it as `{0,n}` or without the spaces.
- A rule where one alternate writes a separator escaped (`LG\/[0-9]{5}`) and no other alternate keeps that character is now refused with "disagree about which characters survive cleaning". Before this release the escaped character was dropped by cleaning, so that alternate's IDs could not be read, while a sibling's IDs separated by that character read clean. Keeping it now would turn those separators into junk for the sibling, so the designer has to choose: add the character to `keepChars`, or stop using it as a separator. In 3,000 random pooled rules built around escaped separators, 36 moved from accepted to refused for this reason.
- No other rule moves from accepted to refused, and no input that parsed clean under 2.1.0-rc.1 parses unclean under a rule that still saves (checked over 4,500 random pooled rules built around separators, escapes and group syntax).

### Removed

- `CheckCharacter::patternWitness()` and `patternWitnesses()`, replaced by `CheckCharacter::patternOverlap()`.

## 2.1.0-rc.1 — 2026-09-18

**Release candidate: expanded validation and scan reliability.** This release combines case-insensitive conditions, validation across events and repeating instruments, dropdown/autocomplete choice filtering, and the merged scan-remediation work.

### Release history

The last previously published Git tag is `v1.10.0`. Earlier changelog entries labelled `1.11.0` and `2.0.0` described parallel development milestones; neither had a published Git tag. Those changes are included here. The `2.1.0` release line preserves the repository's established `2.x` development numbering and distinguishes this combined release from the scan-remediation milestone. No retrospective stable releases have been created.

This release includes behavior changes from `v1.10.0`; it is not a patch-only update. Detailed historical notes remain available in the [changelog archive](CHANGELOG-ARCHIVE.md).

### Added

- **Cross-event and repeating-data validation**, enabled through a project setting that is off by default. References support named and relative events, explicit and relative instances, and checkbox values within qualified references.
- **Shared-key matching between independent repeating instruments**, including composite keys. Matching preserves case and leading zeros; missing or ambiguous matches are reported as unresolved.
- **Collection predicates and aggregates**: any/all, existence, row/populated/distinct counts, sum, minimum, maximum, and average. Decimal comparisons remain exact, and average comparisons avoid rounding.
- **Typed date and elapsed-time bindings**, with calendar validation, configured display formats for live inputs, and signed elapsed-time comparisons.
- **Within-record uniqueness** across the target instrument's designated events and repeating instances. Existing project, DAG, and event scopes retain their cross-record behavior.
- Shared reference resolution across all five action-tag rule kinds, conditions, branch selectors, browser feedback, post-save audits, and direct/durable scans.
- Configuration diagnostics, bounded evaluation, incomplete-audit notices, and scan invalidation when relevant rules or project metadata change.

### Changed

- **Text conditions are case-insensitive by default for ASCII A–Z**. This applies to `@UVASSERT`, `when` conditions, and branch selectors. Set `"caseSensitive":true` to retain exact comparisons for an individual rule. Numeric comparisons, non-ASCII case distinctions, and uniqueness matching are unchanged.
- Ordered legacy comparisons with blank operands no longer create a violation solely from string ordering. Assertions treat them as nonviolations; conditions and branch selectors remain inactive. Equality checks against `''` retain their existing meaning.
- Extended browser validation is advisory. Exact current-page operands remain live; authorized off-page values are snapshots. Missing rows, unavailable metadata, inaccessible data, and resource limits produce unresolved results rather than fabricated blank values.
- Dependent post-save audits re-evaluate affected host contexts across events and instances. The default synchronous limit is 500 host contexts; incomplete work is reported and can be reconciled by a scan.

### Fixed

- **`@UVCHOICES` dropdown and autocomplete filtering**: select elements take precedence over hidden mirrors; grouped options are filtered and restored in order; existing disabled states and selected values are preserved.
- Autocomplete suggestions follow the active choice branch, including cached responses. jQuery-triggered changes are observed, stale menus close after branch changes, and invalid state is exposed on the visible input.
- A selected choice that becomes unavailable remains visible and is flagged rather than cleared. Selecting an allowed value releases the choice-filter save block.
- Unresolved branch selectors no longer activate a fallback. Stale uniqueness responses are discarded when the active branch changes.
- Multiple validation modes on the same field retain separate messages and combine their accessibility and presentation state correctly.
- Scan findings, uniqueness data, and generations are scoped consistently to their projects. Rule attribution and persistent identities remain stable when rules are reordered.
- Scan DAG arguments use numeric group identities consistently. Authorization covers every instrument read by a scan, including referenced fields and composite keys.
- Scan migration, lease fencing, worker recovery, retry handling, maintenance scheduling, and database diagnostics have been strengthened. No-progress browser polling uses backoff, and duplicate-group writes are batched.
- Scan regression fixtures now reflect the current schema version, DAG interface, and maintenance wiring.

### Fixed after the 2026-09-20 adversarial review

Found by red-team review with reproducers; each has a regression test.

- **`@UVCHOICES` dropdowns no longer drop the on-screen answer from the save.** The kept stale option was set `disabled`, and a browser leaves a disabled selected option out of the form submission. Under `blockSave` "off", or after "Save anyway", REDCap did not receive the value shown. The option is now greyed and marked `data-uv-stale`, and stays enabled.
- **One saved value that is not valid UTF-8 no longer removes every rule from the page.** `json_encode` failed on the snapshot and the page was emitted with no validator at all. Only the rule that reads the value is shown as not checked.
- **Within-record uniqueness and aggregates scale with the record, not its square.** Each host context re-read every other entry, so one record stopped being checkable at about 220 repeat entries (budget exhausted) and a 400-entry record took 8 seconds to scan. Saved collections are now read once per record: 1,500 entries are checked completely in well under a second.
- **`@UVCHOICES` no longer re-evaluates once per choice code.** One selection in a 2,000-option dropdown ran the filter 2,002 times (2.5 s of blocked main thread; 10.8 s at 3,000 options in Chromium). It now runs once. Restoring a 20,000-option list under 50 branches fell from 42 s to about 1 s. The field's code list is sent once per rule, not once per branch (767 KB saved for 2,000 options under 50 tags).
- **Record-scope `@UVUNIQUE` no longer forces `caseSensitive` onto its `when` gate in the browser.** The server folded case and enforced the rule while the page compared exactly and never ran it.
- **A date not entered yet is a saved blank, not "unresolved".** Typed date and elapsed-time bindings, and a blank field compared with an average, reported an unresolved finding for every record still in progress. They now follow the same blank rules as every other comparison. Impossible dates stay unresolved.
- The checkbox message region no longer sits inside an option row the filter can hide; the save guard asks each choice filter for a fresh verdict at submit time; `@READONLY` radio and checkbox options never hold a save; visible radio and checkbox inputs receive `aria-invalid` and `aria-describedby`.
- A collection over `["event-name","baseline_arm_1"]` no longer counts each member twice when the hook delivers the event id as a string.
- A truncated post-save audit names every rule it did not reach. `events:"arm"` with an arm that collects nothing, and `elapsedFrom` with a collection selector, are configuration errors.
- A 4,000-digit value can no longer make one comparison cost seconds: exact addition is linear in the digit count, and a rational is no longer multiplied by one per set member.
- Condition text is parsed once per request, and project metadata is loaded once per request; a durable scan rebuilt both for every record. The parser lowercases names with an ASCII map, so a Turkish `LC_CTYPE` on PHP 7.4 cannot turn `[ID]` into another field.
- Late-rendered fields keep their documented 10-second binding window: only timer ticks count as retries.

Known limitation: on a multi-page survey, a `@UVCHOICES` (or any `when`) condition whose controlling field was answered on an earlier page cannot be read in the browser on the later page. Keep both fields on one page; the post-save audit and scans still check the saved answer.

### Documentation

- Expanded [action-tag examples](docs/action_tag_validation_examples.md) for single and pooled `alternates`, events, repeat selectors, key matching, aggregates, dates, and record-local uniqueness.
- Added a [complete six-region site annotation](docs/region-site-choices-example.txt) for dropdown and autocomplete filtering.
- The action-tag examples now show every configurable key, value, selector, aggregate, date type and unit, the Configure dialog setting by setting, and the tags the module refuses. `tests/docs_examples_php.php` parses all 346 documented tags in CI.
- Added the [event and instance reference guide](docs/EVENT-INSTANCE-REFERENCES.md), including activation, permissions, unresolved results, limits, and rollback.

### Upgrade guidance

1. **Review conditions that depend on letter case before upgrading.** For identifiers where `ab12` and `AB12` differ, add `"caseSensitive":true` to the relevant rule. Branches distinguished only by case can otherwise become conflicting branches.
2. **Review blank-dependent conditions.** Ordered comparisons involving empty answers no longer activate a rule merely because an empty string sorts before a populated value. Use explicit blank checks where required.
3. **Review durable scan storage migration before enabling it.** The included schema-version-2 migration changes finding identities and project/generation attribution. It removes incompatible version-1 findings and retires affected runs; generate replacement findings with a new scan. It does not change REDCap record data. See [installation guidance](docs/INSTALL.md).
4. **Enable extended references deliberately.** Keep the project feature setting off until its rules, event mappings, repeat configuration, and access behavior have been checked in a development project. Disabling it preserves authored rules but marks extended rules unconfigured; it does not reverse the broader scan-storage migration.
5. **Save and reload after changing matching keys or off-page data.** Browser snapshots are not refreshed by a new endpoint. Run scans after deletions and imports or API writes that do not invoke the relevant save hook.

### Verification and known limitations

- Local testing covers PHP 7.4, 8.1, 8.3, and 8.4; all 22 JavaScript suites; and MySQL 5.7/8.0 plus MariaDB 10.5/10.11 integration tests. The cross-event database matrix completed 3,456 checks.
- Dropdown regressions include 96 checks and the six-region alphanumeric site configuration. Chromium verification exercised native dropdowns and real jQuery UI autocomplete, including stale selections, branch changes, and delayed initialization.
- **Live REDCap acceptance remains pending.** Local fixtures do not certify the behavior of a particular installation, its permissions, API/import hooks, or deletion hooks. REDCap 13.7 remains the compatibility target, not a newly verified deployment claim.
- Survey and restricted-user payloads withhold protected source data. Rules requiring unavailable live comparisons defer rather than disclose that data.
- Browser enforcement cannot prevent API/import writes or concurrent edits. Audits detect saved violations; scans provide reconciliation.
- PHP 8.4 reports an existing implicit-nullability deprecation in scan exception code. The tested suites pass, but the notice remains to be resolved.

## Unreleased — event and repeating-instance validation

- Fix `@UVCHOICES` dropdown handling: prefer the actual select over a hidden mirror, filter options inside groups, preserve existing disabled states and the current answer, and receive jQuery-triggered changes. Synchronize REDCap autocomplete suggestions, visible invalid state and late widget initialization.
- Expand the action-tag examples with single/pooled `alternates`, cross-event/repeating-instrument rules, and a clean six-region site dropdown annotation.

- Add a default-off project dialect for explicit/relative events and instances, shared-key bindings, collections, exact aggregates, typed dates/elapsed time, and within-record uniqueness.
- Integrate all rule modes and branches with advisory browser feedback, dependent post-save auditing, direct scans, and durable scans. Preserve live current members, protected source withholding, and unresolved branch deferral.
- Fingerprint event/repeat metadata and dialect changes before continuing a durable scan; report audit limits and unavailable sources explicitly.
- Fix browser deferral across validator factories and discard uniqueness responses when their active branch changes.
- Add shared PHP/JavaScript fixtures, permission and integration regressions, and an [activation/rollback guide](docs/EVENT-INSTANCE-REFERENCES.md). Real-REDCap deployment acceptance remains required.

## 2.0.0 - the tests that said it could

2.0.0 is the scan-remediation line merged with 1.10.0 and 1.11.0, which were
developed in parallel and are listed below it. Two fixes appear in both
sections because both lines made them independently: the `installScanSchema()`
catch, and the scan scope travelling as the numeric group id. Each is one
change in the merged code.

The durable scan failed five live pilots and the suite was green through every
one of them. This release is the remediation of an adversarial review that read
the whole feature and then ran it: twelve blocking findings, seventeen high,
nineteen medium, and eleven measured performance defects. The full plan is in
`reports/scan-remediation-plan-2026-08-25.md`; what follows is what changed.

The through-line is not that the code was careless. The phase machine, the
lease fencing, the HMAC separation and the outcome derivation are careful work.
It is that a large fraction of the safety logic was written, unit-tested, and
never called - and that the suite contained tests whose names asserted more
than their expressions, which is worse than no test at all, because a test that
cannot fail is the reason nobody looks.

**The diagnostic never worked, in either direction.** 1.9.9 promised to name
the failing column and 1.9.10 promised the message would survive being cut.
Neither did. `safeDbMessage()` was built on the premise that MySQL backticks
its identifiers - it does not, it single-quotes them, in the same quotes it puts
round the offending value - so the blanket redaction erased the diagnosis from
every error shape the server produces, not merely from the duplicate-key one.
Measured against MySQL 8.0.46, `Data too long for column 'reason_code'` reached
the operator as `Data too long for column '...'`.

It could also disclose. `uq_active_identity` is keyed on a 32-byte HMAC, so the
value MySQL echoes in a duplicate-entry error is raw binary, and roughly one
identity in eight contains an apostrophe byte by chance. That byte closed the
redaction's quoted run early and opened the next one in the wrong place, so the
bytes between them were emitted verbatim while the key name was still destroyed.
It lost the diagnosis and leaked at the same time.

The replacement REBUILDS the message from structural captures instead of
filtering the server's string, which is what lets the failing statement and its
bound parameters - appended by the External Modules wrapper, and the largest
disclosure risk in the whole text - be dropped rather than trimmed. It searches
the tail as well as the head, because a wrapper that puts the statement first
pushes the diagnosis past any head-only cut. It carries the errno, which names
the fix on its own. And it lives in `php/Scan/DbError.php` rather than in one
class's private section, because the lease predicates and `startRun()` need the
same answer and had each invented a different one.

The test that was supposed to guard all this asserted
`contains('reason_code') || contains('too long')`. The column name had never
been there; it was passing on the other half. It is now two checks, and it
fails without the fix.

**A catch that never caught.** `installScanSchema()` ends in
`catch (Throwable $e)` with no leading backslash, inside
`namespace INSPIRE\UniversalValidator` - so it names a class that does not
exist. PHP does not warn about that; the clause simply never matches. Anything
thrown after the migration returned - the log write, the policy read, the worker
slot provisioning - escaped it and failed the administrator's settings save,
which is the exact outcome its own docblock promises cannot happen.

The test named for that guarantee was green over it for four releases. It throws
from `query()`, so `Schema::migrate()` - which catches internally and reports
`ok=false` - returned before execution ever reached the guarded block. The new
test throws only on the worker-slot write, so the migration succeeds and the
guard is the only thing in the way. A catch that finally starts catching must
not trade a loud failure for an invisible one either, so the swallowed error is
now logged.

**A capability probe that could kill the request.** `fetchRow()` takes its
argument by value, so for the array shape its `array_shift()` drained a copy and
answered element 0 forever. `schemaPrivilege()` drove it in a `while` loop:
unbounded memory, ending in an exhaustion fatal, which is not a `Throwable` and
cannot be rescued by any of the three try/catch blocks around it. That is the
empty-200-over-a-fatal that 1.9.10 exists to prevent, reached by another road.
Rows are now materialised once, under a cap.

**One open tab, tens of thousands of requests.** The scan panel re-issued
`scan-work` at zero milliseconds on every non-terminal `ok:true` answer. Four
server answers reach that line having done no work, and two of them carry no
stop reason at all. A "waiting" answer persists until a dead worker's claim goes
stale, which is fifteen minutes, and a no-work round trip is tens of
milliseconds - so one person with the page open put a shared REDCap through tens
of thousands of PHP requests and database round trips while nothing on screen
changed.

Scheduling is now keyed on PROGRESS rather than on which sentence the server
used, because two of the hot paths say nothing at all. Any counter moving is
progress and is re-issued at once; everything else climbs from 1.5 s to 30 s.
1.5 because a browser batch aims at three seconds, so an answer saying another
worker holds the claim cannot have become false sooner; 30 because the states
that legitimately persist are bounded by the 900-second claim staleness, and a
longer silence reads as a dead page. The server's own explanation of why nothing
is moving used to be written and then blanked on the next successful response;
it now survives. A synchronous throw from the transport can no longer escape the
promise chain and leave the client insisting the run is alive. A second click
cannot start a second pump. The panel has the ARIA wiring the module's own
accessibility test has always demanded of its live validation, an unrecognised
coverage value is named rather than rendered as an empty certificate, and the
scripting-off text describes what the page actually does.

**The gate probed a table the project does not use.** The availability check
named `redcap_data` as a literal while the walk it gates resolves the project's
real table from `redcap_projects.data_table`. REDCap keeps `redcap_data` present
as the default even where per-project tables are in use, and the probe
deliberately tolerates an empty result, so the usual outcome was not a wrong
refusal but a vacuous pass: on a project whose data lives in `redcap_data7`, the
hard gate proved a walk of a table that project will never touch, and said the
scan was available. The resolution is delegated now rather than copied, because
two copies of one table-name rule are what produced the disagreement.

**Storage failures are their own answer.** Four of the store's fenced reads -
claiming a range, sweeping stragglers, handing claimed records back, and
advancing a phase - caught every error and returned the value that means
"another worker took over". A deadlock and a lost connection arrived at the
worker in the same words as a cancelled run, and nothing recorded that the
database had failed at all. The swallowed error inside the phase advance was the
worst of the four: it read as "there is no next phase", so a run was reported
FINISHED over a transaction that never ran. Those four now raise a storage
failure the worker stops on. The scan says it could not reach its storage, it
never claims to be done, and what the server said goes to the module log. No
table, column, value or error number reaches the page.

**Starting a scan no longer reports every write failure as contention.** "A
validation scan is already running for this project" tells an operator to wait,
which is right when the slot is genuinely held and is a wait that never ends when
the real problem is a missing table. The start now asks one question on the
failure path - is the slot actually held? - and answers busy only when it is, in
the same words as before.

**And the adapter the module actually runs on had never been tested.** Every
compare-and-set in the scan depends on how many rows a write changed, which the
production adapter reads with a second statement, `SELECT ROW_COUNT()`. Measured
against MySQL 8.0.46, that agrees with the driver's own count on every write
shape the store uses - but it returns -1 after any intervening statement, and the
adapter passed that straight through. A framework build that ran one extra query
inside its own `query()` would have inverted every compare-and-set at once: the
slot semaphore would report failure for a slot it had just taken and never
release it, which is the 1.9.5 pilot's "the server is busy" over a free pool. It
now refuses to guess.

**The suite could not tell a second project from no project at all.** Every one
of the 286 real-database checks ran in a schema holding exactly one project,
which is the single shape in which a statement that scopes by project and one
that does not give the same answer. The suite went further and hand-partitioned
the very axis the scan gets wrong: it handed the planner a group id directly
rather than letting the code derive one, and each finalizer scenario picked a
private generation number so no scenario's rows could meet another's. Production
has none of that isolation.

Every fixture now names its project and plants a neighbour beside it, built
through the same store the module uses. The first thing that neighbour did was
reproduce the root cause against a real server: purging one project's finished
run deleted the other project's findings. Where the neighbour cannot yet share a
generation without turning the suite red, the file says so and names the
assertion the scoping fix gets to write.

**And a wiring test, which is the countermeasure this whole release argues for.**
Forty-three public methods under `php/Scan/` have no caller outside the tests -
retention, revocation, the value-expiry policy, the two predicates that decide
whether the word "clean" may be printed, the entire read path for a finding. Each
now has a line in an allow-list saying which wave wires it and what it costs
until then, and the test fails both ways: a method that goes inert without a line,
and a line that outlives its method. It caught its first drift within the hour,
when the storage work deleted six methods it named.

**The schema said it had never been installed anywhere, and that stopped being
true five releases ago.** `Schema::VERSION` was 1, with a comment explaining that
version 1 could keep changing in place because the durable scan had never been
enabled on any installation. It was enabled and piloted on a live server at
1.9.0. From that moment every DDL change written into version 1 was invisible to
the one installation that mattered, because the migration is a no-op once the
version row is present and the tables exist. Version 1 is now frozen, byte for
byte, and is the definition of what a field installation contains.

Version 2 is the change on top of it, and it is ALTERs. Re-issuing a changed
`CREATE TABLE IF NOT EXISTS` against a populated table succeeds, warns, and
changes nothing — so a schema change written that way reaches only installations
that never had the table, which is the trap version 1 fell into.

Four tables — findings, uniqueness candidates, uniqueness groups and the label
dimension — had no project column at all, and every query over them filtered by
generation alone. They gain one, and every key is rebuilt with it leading. Three
separate specifications asked for the record index to be dropped on the grounds
that nothing queries it. That was true of the code as it shipped and stops being
true the moment a re-examined record has to close its own earlier findings, which
is exactly the query that index serves: measured on 125,000 findings, 1.7 ms with
it against 333 ms without, because the optimiser falls back to the identity key
and examines sixty thousand rows. It is widened, not dropped.

Three new tables. A per-project generation counter, which is the root cause of
five failed pilots: the generation was the literal 1 for every run of every
project, so the second scan of anything re-inserted identities that were already
there. A resumable planning cursor. And a rate-limit counter the database owns,
because the survey endpoint's read-modify-write over a setting loses increments
under exactly the flood it exists to stop.

**A migration that can be interrupted has to be resumable.** `ADD COLUMN` fails
if the column is there, and this migration fails closed on the first error — so
one interrupted between two statements could never be retried, which would have
broken the class's own promise to complete a half-created schema. Every version-2
statement now carries a predicate checked against `information_schema`, and the
migration verifies the result before recording the version rather than inferring
success from the absence of an error.

**And it deletes the version-1 findings.** Their rule attribution, their identity
tuple and their generation numbering all changed in this release, so they cannot
be matched against a new run's rows and can never be closed; on a multi-project
server they are also attributed to the wrong project. They are removed in pages,
the runs still holding their projects' scan slots are retired, and the sequence
is seeded past the generations those runs used. `docs/INSTALL.md` says all of
this before an administrator reaches the switch. The findings are re-derivable by
running a scan; the corruption was not detectable by a reader.

**The generation was the literal 1, for every run of every project.** Three
places defaulted it and no caller ever supplied one, so the second scan of
anything re-inserted finding identities that were already active, the unique key
refused them, the whole batch rolled back, and the worker handed the records
back and tried again. Forty times, identically, in the last pilot - with no exit,
because the attempt counter that was supposed to give up was only incremented
inside the transaction that had just rolled back.

There is no default now. The store allocates a per-project sequence in one
statement, atomic under the row lock on that project's counter, and the context
builder throws if a caller does not say which generation it means. `null` is a
legitimate value and means planning: starting a run needs the rule list before a
run exists to have a generation, so it asks for a context with no evaluator
rather than inventing a number.

**And the four tables the scan writes to had no project column at all.** Every
query over them filtered by generation alone, and the generation was the same
for everyone. Reproduced against a real server, three ways: one project's
retention purge deleted every project's findings on the installation; one
project's summary was built from another project's findings and carried its
instrument and Data Access Group names; and the duplicate finalizer's keyset
cursor was installation-wide, so once any project had discovered a group whose
hash sorted high, a different project's first run discovered *none of its own*
and then reported itself finished, having published the neighbour's group under
its own name. A missed duplicate presented as a clean result.

They carry one now, and all thirty-one predicates over them use it. Because the
column has to keep `DEFAULT 0` permanently - that is what let it be added to a
populated table - the store refuses a row that arrives without one rather than
writing something that belongs to nothing.

**Two hidden options ticked on one checkbox were the same finding twice.** A
`@UVCHOICES` rule on a checkbox emits one finding per ticked hidden code, all at
the same record, event, instance, form and field, under the same rule and the
same reason - so the identity, which hashed exactly those seven facts, could not
tell them apart. The unique key refused the second and the batch carrying both
was rolled back entire. On a FIRST scan of a fresh project, with no prior run
involved.

The identity now carries the ticked choice code as a within-location
discriminator. Deliberately not an ordinal: a counter renumbers every later
finding when an earlier one is fixed, so a re-scan would close and reopen rows
that nothing had changed, which is the one property the identity exists to
provide.

**And nothing ever closed a record's earlier findings.** A record edited during a
run is requeued, re-examined, and produces the same violation again - so the
commit inserted identities its own first pass had already written, and the same
refusal followed. Committing a record's evidence now replaces that record's
active evidence, in the same transaction, after the fences and before any
insert: after, so a worker that has been taken over cannot close a live worker's
findings; inside, so a batch that rolls back does not leave the previous
evidence closed and silently empty the report; before, so the unique key sees
only the new rows as active. By record rather than by identity, because a
violation FIXED between the two readings produces no finding the second time,
and closing only what came back would leave corrected data showing as broken.

**The in-memory store now models both constraints.** It was one line -
`$this->findings[] = $f;` - with no unique key, no column widths and no NOT
NULL, so every mocked test passed on rows a real MySQL rejects. That is how a
scan which could not commit a second batch shipped with 22 mocked suites and 285
real-database checks all green.

The database suite could not see it either: every one of those 285 checks ran in
a schema holding exactly one project, which is the single shape in which a
statement that scopes by project and one that does not give the same answer. It
now plants a neighbouring project in the same generation - as two projects on a
real server have - and asserts what that makes visible, including the one that
was red before this release: purging one project leaves the other's findings
exactly where they were.

**A run that could not store what it found retried until somebody closed the
tab.** `attempts` was incremented by exactly one statement in the whole
codebase - the record update inside `commitBatch` - so it moved only when the
commit had already succeeded. The retry cap was therefore unreachable by the one
path that needed it: a batch the database refused rolled the increment back with
everything else, `recordAttempts` could never trip, the run never became
terminal, and it held the project's one active scan slot. Any persistent write
error did this, not only the duplicate key that started it. Forty identical
batches is what the pilot logged.

An attempt is now counted for work that was ATTEMPTED, by a transaction the
failure cannot roll back, and a record that runs out of attempts becomes a fifth
terminal state: `unstored`. Not a tombstone - the record is still in the
project, and a run that recorded it as deleted would be lying about the source.
Not unreadable - it was read and examined perfectly well. What failed is this
module's own write, which is a different fact about a different system. It is
always blocking, so the run ends and releases the slot while never being able to
claim it checked the project.

**One transient export failure held a project's scan slot indefinitely.** When
`getData` failed for a whole batch the worker returned early: no commit, no
release, no attempt. The rows stayed claimed, the straggler sweep could not see
them for fifteen minutes, and the phase machine correctly refused to advance
over records nobody had examined. Both failure paths - a whole-batch read
failure and a refused commit - now hand the records straight back and count the
attempt, and a read that keeps failing ends as a reported exclusion instead of a
permanent wait.

**Takeover had no fence at all.** `lease_epoch + 1` occurs in exactly one
statement in this codebase, inside `cancel()`, so a second worker could reclaim
a stale worker's rows while both held the same epoch and the first worker's
later commit sailed through - inserting findings for records the second had
already committed, which the identity key then refused, killing the whole batch.
The obvious fix is to bump the epoch on takeover and it is wrong: that
invalidates the fence for the entire run, so every other worker's in-flight
batch is discarded to invalidate one record's. The claim now lives on the row.
`claim()` and `claimPending()` stamp a token drawn from the project's own
sequence, every write about a record carries it back, and a batch commits the
records it still holds while silently dropping the findings of the ones it lost.

**A finished run kept accepting work.** Measured on 8.0.46: a run retired to
`expired` accepted a late commit from the worker that had been abandoned, wrote
its findings and advanced `manifest_done` - so a run that had ended kept
growing, and its stored coverage verdict stopped describing its own counters.
The batch fence reads the terminal column now and says so in those words rather
than blaming the epoch.

**`updated_at` measured activity, and the stale-run sweep needed progress.** It
is written by `claim()`, `advancePhase()`, `setProgressState()` and every batch
fence alike, so a run stuck in a retry loop refreshed it several times a second
and could not be reaped at any `staleHours` setting - while the sweep's own
`terminal_reason` said "no progress within the configured stale-run window".
`progress_at` is written in exactly two places, both of them real progress: a
batch that finished at least one record, and the manifest freezing.

**`commitBatch`'s `$expectCursor` is gone rather than implemented.** It was in
the contract, documented as invariant I2, and read by neither store and no test.
Implementing it would have meant a cursor compare-and-set judged by affected
rows, which is the bug this file's own docblock documents: MySQL reports rows
CHANGED, not rows MATCHED, so writing a value that already held reports zero and
rolls back a good batch. I2 now describes the locking read that actually holds
the invariant.

**A slot lease nobody renewed.** `WorkerSlots::renew()` had no caller, so a
batch outliving the 300-second TTL kept working while the semaphore considered
its slot free and a second worker could lease the same one. Not reachable
through the browser, where a pass is budgeted at three seconds; reachable the
moment a cron pass or a budgeted planning phase runs longer, both of which are
scheduled. The worker renews once per turn of its loop and stops when the
renewal is refused, because a worker that lost its slot is the excess the
semaphore exists to prevent.

**The in-memory store reported a refused batch as a finished record.** It has no
transaction, so it wrote the record states and then returned the refusal, and
nothing undid them - while the real store rolls back and leaves the record
claimable. The two stores disagreed about the state a project is left in by a
write that failed, which is precisely the case the retry cap exists for. It
decides everything before it writes anything now, and the shared contract has
the assertion that was missing: a batch carrying one identity twice leaves no
record marked examined, no progress counted, and not one detail row for the
perfectly good finding it also carried.

**The survey throttle could not count the flood it was written for.** The
sessionless tier held its budget as an array of timestamps in a system setting
and did a read, an edit and a write - so concurrent requests all read the same
array, each appended one entry, and the last write won. It is now a fixed-window
counter incremented by one statement against `uv_rate_bucket`, with no read
before it. The window is fixed rather than sliding because a sliding one needs
the timestamps, and keeping the timestamps is what made the count loseable; a
burst straddling a boundary can spend up to twice the cap inside one minute,
which for a throttle meant to bound a flood rather than meter it is the right
way round.

**Discovering duplicate groups was one INSERT per group.** Measured on 8.0.46:
811 seconds per 100,000 groups direct, and worse again through the External
Modules adapter, which runs a second statement per write to read `ROW_COUNT()`.
The rebuild plan's own non-negotiable - "query counts scale as O(chunks), not
O(findings)" - was not met. It is one multi-row insert per 500 groups now: five
placeholders a row against MySQL's 65,535 limit, so 1,200 groups cost three
statements rather than 1,200. The pending-group walk, which degraded from 2.88
ms to 283.82 ms as groups settled, is asserted against the index that fixes it -
by EXPLAINing the statement the finalizer actually issued, captured as it ran,
rather than a copy of it pasted into a test.

**Two suites had been red since the previous wave and nothing said so.** Both
`tests/scan_page_php.php` and `tests/scan_sqlstore_fault_php.php` build a run
row as a positional array against `SqlScanStore::run()`'s projection, and
`run_seq` was added to that projection without being added to them.
`array_combine()` refuses a row of the wrong length, so `run()` answered false
and, in the fault suite, `startRun` reported `ok` with a `run` of false. Both
now carry the column, the fault suite asks for the run row rather than only for
`ok`, and both say in a comment that the row is positional and has drifted once.

**Findings filed against the wrong rule.** scanPlan() builds its live rule list
with the keys preserved from the full list, because a finding cites its rule by
ordinal - it skips config-broken rules, and the per-instrument-rights gate
removes more, so the array is sparse and its keys ARE the ordinals. The naming
pass then walked it with array_values() and re-indexed densely, and the
evaluator looked the name up by ordinal minus one. One misconfigured rule
therefore shifted every later rule's name by one and pushed the last rule off
the end into a placeholder.

That is not a labelling defect. rule_source_id is hashed into the finding's
identity, so a shifted name gives a finding the IDENTITY of a rule that did not
produce it - and identity is the key an incremental run matches on to close the
previous run's row. The trigger is the most ordinary one the module supports:
scanPlan goes out of its way to REPORT a config-broken rule rather than drop it
silently, which is exactly why the gap it leaves is routine.

The list is now derived once, by the planner, keyed identically to the rules it
names, and handed to the evaluator rather than rebuilt from a copy. A second
derivation of the same thing is a second thing that can drift.

**And every settings rule was named as an annotation rule.** Origin was inferred
from a positional count that no caller ever supplied. It could not have been
made correct either: rule resolution drops rules that lost every field to a
branch rule and appends synthesized ones, so no integer boundary survives it.
The two naming branches share one namespace that the `set:` and `ann:` prefixes
exist to keep apart, and the annotation branch names a rule by its field list -
so a settings rule and an annotation rule of the same family on the same field
produced the same name stem and were told apart only by a counter assigned in
list order. Deleting one renamed the other. Origin now travels on the rule.

**Settings rules have a persistent id.** The naming code has always preferred
one, and its comment has always said why: an id survives editing the rule, which
is the one thing a content hash cannot do. Nothing ever minted one. The fallback
was worse than fragile - the content hash deliberately excludes the field list,
so two rules of the same kind and options on different fields hashed identically
and were separated only by their position. Dragging one row above another in the
settings dialog swapped their identities. Rows are now given an id on save, once,
and never reissued: an id that changes orphans stored findings, which is strictly
worse than never having had one.

**Reordering rules no longer looks like reconfiguring them.** The run
fingerprint folded a positional ordinal in, so moving a field in the Online
Designer - which reorders annotation rules, because their order follows
dictionary order - made a resumed run report that the configuration had changed
underneath it and fail. The identity layer's own docblock says moving a field
must not rename the rule written on it; the run-level guard was contradicting
it. The fingerprint now covers the rule SET.

None of the above was visible to the suite. The full fix was applied to a scratch
copy of the tree before it was written here, and all 22 suites plus 286
real-database checks stayed green over it - because nothing in tests/ had ever
called the seam where the rule engine's output becomes database rows. That seam
now has its own suite, and every check in it fails on the old tree.

**A cancellation control that decided nothing.** `mayCancel()` compared the
run's creator against the acting user and then returned the same expression
whichever way the comparison went. Two inert parameters that every call site
filled in earnest are a better disguise than no parameters at all. The rule that
actually ships - a run is cancellable by anyone equally entitled in the same
scope, because the person who started it is precisely the person who may have
gone home - is now stated in the docblock and asserted directly.

**The entitlement gate was asked about the wrong set of instruments.** A scan
reads more than its rules' own fields: every field a `when` or `assert` operand
references, and every unique-composite partner. `getData` was asked for all of
them. `ScanAuthorization::mayStart()` was asked about the instruments the RULES
live on. A project designer with explicit No Access to an instrument could
therefore start a scan that read it, and whose findings differed by its values.
It reproduced on every rule kind, on branch conditions, and on rules configured
through the dialog as well as through annotations. `mayStart()`'s own docblock
already said the entitlement is every form the run will read; the caller was the
half that was wrong.

The map is now derived from the read set itself, in `scanPlan()`, and taken from
the plan the way the rule ids already are. It is deliberately not a second
derivation through `ruleRefFields()`: that helper computes the same three
sources and would agree today, which is exactly the shape that drifts. A field
whose instrument cannot be determined maps to NULL and refuses the run, and
that refusal now names the field - it was unreachable before, because the old
map only ever held instruments that HAD been determined.

**Stopping a run is a different question from reading one, and this release
keeps them apart.** Widening the entitlement would otherwise have made a run
that was legitimately started before the upgrade simultaneously unworkable,
unreadable and uncancellable - while it still holds the project's one active
slot, so the whole project answers busy. The three paths that release a slot are
a worker pass (gated by the same widened check), the cancelled-run reaper (which
needs a successful cancel), and abandoned-run expiry, which has no caller. The
exit would have been a database administrator. Cancel therefore keeps the
narrower, host-only entitlement; it still requires design rights, full export
rights and an exact scope match, and cancelling reads no record value at all.

**Two refusals now say what they refused.** The barred-instrument message names
the instruments, and does not truncate the list: a designer already sees every
instrument in the Online Designer, and a sorted list cut at twelve hides
`form3` behind `form19`. Where the rights row itself could not be read, the
message says so instead of enumerating every instrument the run touches - that
failure is not about any instrument, and now that the entitlement is the read
set the list would have been long and misleading.

## 1.11.0 - blank operands, composed field state, and the scan's group identity

Five defects confirmed by a code audit of 1.10.0, each reproduced before it was
fixed and each pinned by a test that fails on the previous tree, plus one
behavior change to how conditions compare text.

- **Conditions compare text without regard to letter case by default.**
  `[status]='active'` used to be false for `Active`, and there was no way to
  turn that off. Every rule condition now folds A-Z to a-z on both sides
  before comparing text, in `=`, `<>` and ordering alike: the `when` of all
  five tags, the selector of a branched rule, and the `@UVASSERT` test.
  `"caseSensitive":true` in any tag's JSON, or the new "compare text
  case-sensitively" checkbox on a rule in the Configure dialog, restores the
  exact comparison for every condition of that rule. The value must be an
  unquoted boolean. What `@UVUNIQUE` counts as a duplicate is unchanged.

  **This changes existing rules.** A condition that relied on case now
  matches more values. An assert such as `[id]=[id_confirm]` for IDs where
  `ab12` and `AB12` differ now accepts the mismatch, and a gate such as
  `when:"[grade]='A'"` now also fires on `a`. Two branches that differ only in
  case now both apply and are reported as a branch conflict. Add
  `"caseSensitive":true` to those rules before upgrading.

  Only A-Z fold. PHP and JavaScript lowercase non-ASCII letters differently
  (U+0130 becomes two code units in JavaScript), so folding them would let the
  browser and the server disagree; `É` and `é` stay different. Numbers are
  untouched. A condition settled on the server for an off-page field is
  folded once per case mode, so two rules sharing a condition string but not
  the flag each receive their own verdict. Both runtimes agree on 2,000 new
  case-focused fuzz cases alongside the existing 4,048, in both the gate and
  the assert role.

- **An ordered comparison against a blank operand no longer invents a
  violation.** `<` `>` `<=` `>=` fell through to byte order when either side was
  empty, and since `''` sorts lowest the verdict depended on which way round the
  operator was written. `[end]>=[start]` passed with `start` blank; the
  documented `@UVASSERT={"assert":"[dose]<=[max_dose]","blockSave":"hard"}`
  recipe reported a violation and refused the save over a field nobody had
  filled in. Blank is now ABSENCE: the comparison has no answer, and the role
  settles it. An `@UVASSERT` test reads no answer as "not a violation" and
  passes; a `when` gate or branch selector reads it as "cannot say this rule
  applies" and stays inert.

  The polarity flips under `not`, which makes `not([dose]>[max_dose])` behave
  exactly like `[dose]<=[max_dose]`. Without that flip the fix would only move
  the defect into every negated spelling — `not([end]<[start])` would have
  turned from passing to violating. `=` and `<>` are untouched, so `[field]<>''`
  still means "is this field filled in".

  This changes `when` gates that use an ordered operator on a blank field:
  `when:"[age]<=18"` used to fire on records where age was blank and enforce a
  paediatric rule on all of them. It no longer does. Both runtimes agree on all
  4048 differential fuzz cases in both roles.

- **Modes on one field compose instead of clobbering each other.** A field under
  two rules got two DOM elements with the same id and an `aria-describedby`
  naming it twice, and the outline and `aria-invalid` were shared, so whichever
  validator ran last decided how the field looked. A field holding an invalid ID
  could show green and be announced valid because a constraint on the same field
  happened to hold. Each mode now owns a namespaced region, and the field's
  appearance is reduced across modes: any mode invalid wins. Save-blocking is
  unchanged — it was always per mode and always correct.

- **A group-scoped validation scan actually scans its group.** The scan's scope
  travelled as the DAG's unique name while everything that compared it spoke the
  numeric group id — `redcap_record_list.dag_id`, the data table's `__GROUPID__`
  rows, and `$rights['group_id']`. Nothing ever matched: a group-scoped run froze
  a manifest of zero records and reported the project clean, and its own creator
  was then refused every follow-up call on the run they had just started. The
  scope is now the numeric id, with the name carried separately for display.
  `dagsOf()` also gained the `__GROUPID__` fallback that the record walk already
  had, so a project without a record index no longer reports every record as
  ungrouped.

- **Scheduled maintenance is wired.** `ScanRetention` held working cleanup
  routines that nothing ever called, so a run whose browser closed kept its
  project's only scan slot and every later scan was told the server was busy —
  permanently. Two crons now run it. Purging whole runs is deliberately NOT
  wired: it deletes findings by `generation_id`, `uv_finding` has no
  `project_id`, and every run in every project is written with `generation_id`
  1, so it would delete every project's findings on the installation.

- **A dead `catch` is live again.** `installScanSchema()` guarded its migration
  with `catch (Throwable $e)` inside a namespace, which resolves to a class that
  does not exist, so a failing `CREATE TABLE` or slot insert escaped the one
  handler documented to swallow it and failed the administrator's settings save.
  `php -l` cannot see this, so `tests/namespace_lint_php.php` now does.

## 1.10.0 - one field, several ID formats

A sample-transportation project scans QR codes from four studies into the same
box. GHIT IDs are 8 characters with no check character; START4KIDS, DARE-TB and
SCREEN-TB are 9 or 10 characters and carry ISO 7064 Mod 37,36. A rule could only
be shape-only for everything or shape-and-check for everything, so the choice was
between marking every GHIT code a check-character error and dropping the check
character from the three families that have one.

- **A rule may now declare `alternates`** - a list of accepted ID formats, each
  with its own `pattern` and its own `algorithm` (or `none`). A value, or a token
  inside a pooled box, is valid if any one of them accepts it. Entry keys:
  `pattern` (required), `algorithm`, `source`, `strip`, `lengths`, `label`;
  anything omitted falls back to the rule-level value. Available in the action
  tag, the data dictionary and the Configure dialog, all validated by the same
  `checkFragment`. Up to 8 entries and 32 format/length combinations per rule.

  ```text
  @UVALIDATE={"type":"pooled","strip":"-","blockSave":"hard","alternates":[
    {"label":"GHIT",      "pattern":"FC[1-9]-[0-9]{4}",        "algorithm":"none","lengths":[8]},
    {"label":"START4KIDS","pattern":"SK[1-5]-[0-9]{4}[0-9A-Z]","algorithm":"3736","lengths":[9]},
    {"label":"DARETB",    "pattern":"DT[1-2]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]},
    {"label":"SCREENTB",  "pattern":"ST[1-5]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]}]}
  ```

- **A legacy rule normalizes to a one-element list**, so there is one code path
  rather than two to keep in step. `tests/pooled_fixture.json` regenerating
  unchanged across the rewrite is the proof that nothing existing moved.

- **Ambiguity is refused when the rule is saved, not guessed at afterwards** -
  the precedent M-03 set. The sum-swallow proof runs over the UNION of the
  alternates' lengths, because two individually safe sets can be jointly unsafe
  (`[9]` and `[5,4]`: 9 = 5 + 4). A format-only alternate may not share a length
  with a check-bearing one, or it accepts first and that check character is never
  tested. Alternates must agree on which characters survive cleaning, since
  cleaning runs once for the whole field - an `iso7064_mod37_2` alternate's `*`
  would otherwise change the value recorded for its siblings; `keepChars` is the
  opt-in. `expectedIds` stays enforceable while at most ONE format-only length
  exists, which is what lets the mixed case above keep its count.

- **Typing guidance comes back for multi-format single fields.** A hand-written
  alternation pattern silently kills it, because the tokenizer bails on `|`. Each
  alternate carries its own clean pattern, so the hint narrows to one format as
  soon as the prefix decides and names the candidates while several are still
  possible. `suggestFix` is offered only when exactly one shape matched.

- **The pooled summary no longer over-claims on a mixed rule.** It picked between
  "all verified" and "no check character in this project" from one boolean, and
  in a mixed rule both are false. It now reports `3 verified, 1 format-only`, and
  a member accepted by a format-only alternate gets a grey open-circle chip
  instead of a green tick.

### Two pooled-parser bugs fixed on the way (behaviour changes)

- **A member length reachable by adding THREE or more of the others was
  accepted.** The guard only ever compared two lengths, so `idLengths:[4,12]`
  passed even though 12 = 4+4+4, and a valid 4-character member followed by eight
  characters of scan debris read back as one verified 12-character ID with zero
  junk and a green outline. The swallow hid exactly the mis-scans the module
  exists to catch, and the parser's "merged-member phantoms are impossible by
  construction" comment was false for any set admitting a k-term sum with k >= 3.
  Replaced with unbounded-coin reachability over the declared lengths, which
  subsumes the pairwise test and names the whole decomposition. Only
  `[4,12]`-shaped sets change verdict, and they are unsafe.

- **The junk re-scan walked a contiguous range the rule does not declare.** With
  `idLengths:[10,12]` it tested length 11 and could stamp an "invalid ID" chip at
  a length the segmentation pass can never produce. It now walks the declared
  lengths only, and in a multi-format rule only the check-bearing alternates take
  part: for a format-only alternate the shape IS the test, so stamping a
  check-character error against an ID that has no check character was wrong.

### Upgrading

Two changes tighten configurations that are accepted today. Both are visible
rather than silent - the browser shows a configuration error and the server logs
`uvalidate-unconfigurable` - but neither validates data while it is in effect, so
**check the module log for `uvalidate-unconfigurable` after upgrading.**

- A pooled rule whose exact ID lengths let one length be built from two or more
  of the others (`idLengths: [4,12]`, because 12 = 4+4+4) is now refused. Such a
  rule could report a mis-scan as a clean ID, so it was never safe, but a project
  running one loses enforcement on that field until the lengths are corrected.
- The pooled work budget was recalibrated (below). A rule declaring many
  candidate lengths over long members now scans fewer characters per field; a
  value longer than the new cap gets no verdict and says so.
- **A format pattern using syntax the two regex engines read differently is now
  refused.** The browser compiles ID patterns as JavaScript regex without the
  `u` flag; the server matches with PCRE. `\pL` (the brace-less form of
  `\p{L}`), `\K \G \h \H \v \V \R \N \X \C \Q...\E \g \z` and POSIX classes like
  `[[:digit:]]` compile in both and then classify the same value differently.
  Inline flags `(?i)` `(?x)` `(?m)` `(?s)`, comments `(?#...)`, atomic groups
  `(?>...)`, conditionals and the PCRE named forms compile on the server only,
  so the rule passed its save-time gate and then died in the browser - live
  checking stopped in front of the fielder while the post-save audit went on
  filing findings. An empty character class `[]` is refused by both for the same
  stated reason rather than by PCRE's compile error alone. Portable syntax is
  unaffected: `(?:...)`, `(?=...)`, `(?!...)`, `(?<=...)`, `(?<!...)`,
  `(?<name>...)` and explicit classes all still compile.

### Performance

- **The pooled work budget was recalibrated, and here is what that did and did
  not buy.** `POOLED_WORK_BUDGET` bounds `(scanned length) x |PAIRS| x (member
  length)`, but its unit is nominal: one step is a substring, a regex test and -
  unless the pattern rejects first - a full normalize, source-extract and
  check-character computation, around an order of magnitude above a character
  comparison. Lowering it from 2,000,000 to 500,000 shrinks the scan cap only
  where the formula, rather than the 4096-character ceiling, is the binding
  constraint. Measured at each configuration's own cap (PHP 8.3, one pooled
  field, one save):

  | configuration | cap | ms/parse |
  |---|---|---|
  | legacy 8..15, no format pattern | 4096 | ~195 |
  | legacy 8..14 (the shipped default) | 4096 | ~160 |
  | legacy 8..14 with a format pattern | 4096 | ~130 |
  | legacy exact `[9]` | 4096 | ~30 |
  | 8 alternates over lengths 15..22 | 2840 | ~31 |
  | the four-family example above | 4096 | ~25 |

  The first two rows are the correction. Their caps were 4096 at 2,000,000 as
  well - `MAX_POOLED_LEN` binds first for a pattern-less legacy rule - so the
  recalibration did **not** move the worst case, and an earlier draft of this
  entry claiming it fell to about a quarter was reading the nominal unit as if
  it were time. What the lower budget does bound is the wide tail, where the cap
  really does fall: the 8-alternate row above, and 32 candidate pairs over
  64-character members dropping from 976 characters to the 256 floor.
  `tests/pooled_php.php` locks which configurations move and which do not.

  **The multi-format feature is not the expensive part.** The four-family rule
  this release is written around costs an order of magnitude less than the
  legacy default it sits beside, because each alternate's pattern rejects before
  any check character is computed. The worst admitted configuration is a legacy
  contiguous range with no pattern at all - that cost predates this work, and
  the fix for it is a format pattern, which removes almost all of it.

  Bounding the pattern-less case in the divisor was considered and rejected: it
  would cut the default rule's scan cap from 4096 to about 1275, so values
  between those lengths would stop being validated in projects that configured
  nothing unusual. **Budget roughly 200 ms per pooled field per save for a
  pattern-less rule at the full cap.** The durable scan pays it per record but
  sizes each batch from the cost it measures rather than an assumed one
  (`Scan\WorkBudget::next`), so an expensive field makes batches smaller instead
  of making a request overrun.

### Internals

- `gatePattern` (both runtimes) is now the single place an ID pattern is admitted
  and compiled, replacing three copies of the same four-gate chain. `SCAN_CAP`
  divides by the count of (alternate, length) pairs, which for a single-format
  rule is the same number as before, so no existing rule's cap moves.
- Segmentation walks those pairs bucketed length-ascending then declaration
  order, with no comparator - `usort` is not stable on the declared PHP 7.4
  floor. The scoring function needs no new criterion: a segment carries only
  type/id/valid, so two alternates accepting one token produce identical output.
- COR-004's non-ASCII fail-open moved up into `validateSingleField`, where a
  fail-open "true" can no longer be read as "the first alternate's pattern
  matched" and run that alternate's check anyway.
- **An adversarial review of this branch found six defects, all fixed here.**
  The worst, `C-01`, stopped the headline feature working at all: the server
  merges `defaults()` into the top level of the injected config, the client
  inherits every rule key from there, so `idMinLen` was never absent and the
  "do not set these alongside `alternates`" guard fired on **every** pooled
  multi-format rule. The browser showed a configuration banner and validated
  nothing while the server-side audit ran normally. The client now takes a
  multi-format rule's own value or nothing, never the inherited default.

  Every test harness had built the injected config *without* those defaults, so
  a green suite sat on top of a broken feature; the harness now boots the way
  the module actually injects. The other five: a permissive format-only
  alternate could silently disable a check-bearing sibling (`H-01`, now refused
  at config time when a concrete value both patterns accept can be produced);
  duplicate `label`s collapsed the cleaning-agreement gate (`H-02`); a non-ASCII
  `label` or alternate `strip` saved clean and then killed the rule at runtime
  (`M-01`, `M-04`); and an unknown per-alternate algorithm was reported as a
  failed check character rather than a configuration problem (`M-02`).

- **Two further passes over the same branch, and what they found.** Round two:
  the overlap guard's witness builder made no claim on `(SK|DT)...`, a negated
  class or a top-level alternation, so `H-01`'s refusal never fired on three
  ordinary ways to write an ID family; and the pooled reporter re-derived which
  alternate had claimed a member instead of reading the one the parser chose, so
  a permissive sibling could take the credit. Round three found that **"no
  witness" was still being read as "no overlap"** - a check-bearing pattern
  using `\D`, lookaround, a backreference or a named group silenced the guard
  completely, and a single-value field has nothing else, so every mis-scanned ID
  of that family recorded as clean. The builder now covers the negated
  shorthands, and what it still cannot analyse is **refused** rather than
  assumed safe. A pooled rule is exempt, because there the shared-length guard
  proves the same thing outright. A second probe, biased the other way, catches
  a format-only alternate that overlaps somewhere the first one does not reach
  (`SK5-...` beside `SK[1-5]-...`); every probe is still verified against the
  pattern's own compiled regex before use, so a probe can only ever find a real
  overlap, never invent one.

  Round three also closed the two dialect gaps above, made `checkFragment` and
  `alternatesOf` report on a hostile shape rather than throw - `validateSettings`
  ends in `catch (\Throwable) { return null; }`, which turns a validator crash
  into an *allowed* save of a rule nothing validated - stopped an empty string
  being offered to a designer as `for example ""`, dropped a `claimedBy` twin
  that was dead in both runtimes, and fixed the pooled field handler comparing
  UTF-16 code units against a cap the parser and the server both compare code
  points against: an astral value between the two counts was announced as
  unscannable on a field both of them still read.

- **Tests.** New `tests/alternates_dom_js.cjs` (63 checks) and
  `tests/alternates_fixture.json`, a shared corpus locking the two hand-mirrored
  twins - `swallowSum` and `alternatesOf` - which had no direct cross-runtime
  test; both are now exported from the browser namespace and read by the PHP and
  JS suites from the same file. `risky_patterns.json` gained a `dialect_reject` /
  `dialect_accept` corpus asserting that no pattern is admitted by one runtime
  and refused by the other. `annotation_php` 151 -> 263, `hook_php` 286 -> 296,
  `branching_php` 28 -> 32, `risky_php` 102 -> 174, `risky_js` 116 -> 159,
  `pooled_php` 8 -> 21 cases, `pooled_fixture.json` 8 -> 15 cases.
  `branching_php` now asserts structurally that `BRANCH_KEYS` covers every
  option `checkFragment` reads: a key missing there validates fine and then
  vanishes, after which the audit runs the rule under default settings nobody
  configured.

## 1.9.10 - the diagnostic that killed the request it was diagnosing

1.9.9 was supposed to name the column. Instead `scan-work` returned HTTP 200
with an empty body - no JSON, no error, nothing to read.

The message-sanitiser did it. The framework puts the failing STATEMENT into the
exception message, and a findings batch is one insert per finding across a
transaction holding thousands of them, so the text arriving at the sanitiser can
be megabytes. It ran a backtracking pattern over all of it, PCRE gave up,
`preg_replace` returned null, and the null travelled into the next string call -
inside a catch block that was already handling a failure.

**Cut first, then redact.** The answer is 200 characters; it never needed a
megabyte of input, and the useful part of a database error is always at the
front. Every `preg_replace` result is now checked for null before it is used,
because a pattern that can fail is a pattern whose failure is a value.

**And a fatal must never become an empty 200.** The existing catch handles
anything that is a `Throwable`, which is most things - but not memory
exhaustion, and not the request running out of time. Those end the process with
no output, and HTTP 200 over an empty body is a success status over nothing:
indistinguishable from a broken client, and no thread for anyone to pull. A
shutdown handler now emits JSON naming the KIND of failure - out of memory, or
stopped unexpectedly - because those need different answers. Not the message,
which names paths and can quote the statement.

That guard cannot rescue the request. It makes the failure say something, which
is the difference between a bug report and a shrug - and it is the second time
this pilot that a missing diagnosis cost more than the defect behind it.

## 1.9.9 - say what the server said

The 1.9.8 diagnostic answered the question that had cost three rounds. Every
batch, forty times, identically:

> the database refused to store these findings (Exception)

Not a cancellation. Not a takeover. A write error - which the previous message,
"this scan was cancelled or taken over", had been quietly asserting was
something else entirely since the first pilot run.

And `(Exception)` is the External Modules wrapper class. It describes nothing.
"Data too long for column reason_code" and "Column host_form cannot be null"
need completely different fixes, and only the server knows which one it is, so
the server's own words now travel with the refusal.

**With the values taken out.** MySQL puts the offending value in single quotes -
"Duplicate entry '...' for key" - and this text reaches a page. The structural
half is the diagnosis; the value is what must not travel with it, because an
error string nobody audited is not a disclosure channel and the reader's export
rights are not the question. Quoted literals are redacted, backticked column
names survive because a column name is not participant data, and the whole thing
is bounded. The database matrix asserts both halves: the column is named, and a
200-byte offending value does not appear.

Two things worth recording about the run that produced this. The scan stayed in
`scanning` and retried for forty batches rather than advancing, and it never
once claimed to be done - the 1.9.6 and 1.9.8 guards held under a fault that was
hitting every single batch. And the release-claims fix meant each retry got the
records back immediately instead of waiting fifteen minutes for a stale claim.

## 1.9.8 - the deadlock my own guard created, and the variable that ate a record

1.9.7 cleared the stuck cancel and a fresh run started - then sat at 0 of 39
answering `waiting`, forever. The 1.9.6 guard was right to refuse to advance
over unexamined records, and on its own it converted a lost batch into a
deadlock.

**Claiming and committing are separate transactions**, and they have to be:
the evaluation between them takes seconds. So a rolled-back batch leaves its
rows CLAIMED, and a claimed row is invisible to the straggler sweep until it
goes stale fifteen minutes later. Two individually safe behaviours, combining
into a stall. A worker that is not going to commit now hands its rows back,
fenced on the epoch it held so a worker whose rows were taken over cannot pull
them out of the new holder's hands. The cursor moves back with them, because
scanning only hands out rows above it.

**And `$c` was reused.** Inside the loop over claimed records, the candidate
loop was also `foreach (... as $c)`, which overwrote the record being processed.
The record row appended two lines later then carried a candidate's fields and no
ordinal at all - so every record that produced a uniqueness candidate was
committed against the wrong ordinal. On a project with a `@UVUNIQUE` rule, that
is most of them. Four characters, and no test could see it because the fixtures
that exercise candidates and the fixtures that check ordinals were different
fixtures.

**A refused commit now says which fence refused it.** One message covered a
stopped run, a taken-over run and a database that would not write, and the pilot
hit one of them with no way to tell which. Cancellation is reported ahead of the
epoch because a cancel bumps the epoch too - reporting the takeover would be
true and useless. Both stores name the same three causes, so the shared contract
holds them together.

282 checks across four servers, 377 in the worker suite.

## 1.9.7 - the cancel that never finished

Pressing Stop left the run in `cancelling`, and there it stayed.

The phase is a deliberate two-step: bump the lease epoch, THEN write the
terminal state, so a worker already evaluating fails its compare-and-set instead
of committing into a finished run. That is the whole reason `cancelling` exists.
But nothing owned the second step - the worker refuses to work in a phase that
takes no work, and returned early without finishing it - so the run stayed
active, holding the project's one scan slot, until the abandoned-run sweep
caught it hours later. Stop then Start reported the project busy with the user's
own cancelled run.

Whoever arrives next now finishes it. `finish()` refuses to reopen anything, so
two workers landing on the same cancelled run is not a race. And `start()` reaps
it before asking for the slot, because the person starting a new scan does not
have a run id to hand the worker - reaping only in the worker would have fixed
the case nobody hits and left the one everybody hits.

Found the same way as the last four: by watching a real run instead of a test.

## 1.9.6 - a run that walked past the records it never examined

The scan ran. On real data, on a real server, it examined records and wrote
1,815 findings. Then it reached its last phase with **3 of 39 records done** and
answered `scan-work` with `done: true, worked: 0`.

Two faults compounded, and the second is the one that matters.

**An empty claim meant two different things.** `claim()` and `claimPending()`
both returned `[]` for "this run has nothing more to hand out" AND for "you may
not claim right now" - a cancelled run, a moved epoch, a phase that changed
underneath, a read that failed. The first is a reason to move on; the second is
a reason to stop. They are now `[]` and `false`, and the contract test asserts
the two are distinguishable by `===` rather than merely both falsy, because
both-falsy is exactly how they got conflated.

**And the worker advanced on an empty claim without asking whether the manifest
was finished.** It now refuses to leave any phase but `scanning` while a record
remains non-terminal, and says which: records still held by another worker, or
left behind by one that stopped. Scanning keeps its exception - its cursor can
legitimately reach the end while rows sit claimed - which is precisely why
catch-up, which sweeps those stragglers by state, may not advance past them.

`done` is now a predicate over record states rather than the fact that the loop
ran out of work. It was the loop's own exhaustion, which is a statement about
the worker and not about the project.

Coverage would still have read `partial`, so the run could never have claimed to
be complete - the safety net held, and that is the only reason this was a bug
about wasted work rather than a false clean bill of health. It still abandoned
36 records it could have examined and told the client it was finished.

Verified by mutation: conflating the two answers again fails three checks. The
first attempt at that mutation silently did not apply and reported a clean pass,
which is its own reminder that an unverified mutation test proves nothing.

**Also: a version row is not evidence that the tables exist.** Cleaning up after
an interrupted test run left `uv_schema_version` standing over dropped tables,
and `migrate()` read "already at version 1" and did nothing - forever - while
`health()` correctly called the schema broken. The same accident is a database
restore. It now asks the facts rather than the flag, and re-applies; every
statement is CREATE TABLE IF NOT EXISTS, so being right costs one no-op per
table. A probe that cannot answer still changes nothing.

## 1.9.5 - the pool nothing filled

Past the rights gates, the scan planned. It authorized, resolved the entitlement
forms, computed a fingerprint, captured an opening fence and froze a 39-record
manifest from the real record list - all of it correct on the first attempt.

Then it did nothing at all, and said: "This server is busy with other scans;
this one will continue shortly." There were no other scans.

`WorkerSlots::provision()` had no caller anywhere outside its own tests - the
same shape as the migration in 1.9.1. Leasing a slot is an UPDATE against
precreated rows, deliberately, so two racing workers are serialised by InnoDB
and exactly one sees a row changed. The consequence is that **the count of rows
is the limit**, and a table with no rows is a limit of zero. Creating the table
does not create the rows, and nothing created the rows.

Provisioning now happens where the schema is installed, which is the same
administrator action: ticking the switch and pressing Save. It is additive, so
raising the limit adds rows on the next save and lowering it never deletes one -
a row being deleted may be leased right now.

**And the message was false, which is the worse half.** Two different faults are
indistinguishable at the `acquire()` call, and only one of them is contention.
Telling an administrator the server is busy when the pool is empty sends them
looking for scans that do not exist. One extra query, on the failure path only,
now tells an empty pool from a full one, and the empty case says how to fix it.

Both are checked against real servers rather than a mock: a real store, real
slots and an empty pool, asserting the worker stops with `unprovisioned`, does
no work, marks nothing examined - and that provisioning one slot lets the same
run proceed, so the refusal really was about the pool. 275 checks across MySQL
5.7/8.0 and MariaDB 10.5/10.11.

## 1.9.4 - the administrator has no rights row, and never needed one

The diagnostic added in 1.9.3 answered its question on the first click, and my
guess in 1.9.3 was wrong. The refusal came back:

> no export level was present in your rights for this project (this build
> supplied neither data_export_tool nor data_export)

Neither key. Not an API-shape mismatch at all - the account is a REDCap
super-user, and a super-user bypasses project rights entirely, so there is no
`redcap_user_rights` row to read. The framework hands back design rights and
nothing else, and every gate here read that absence as "no rights" and refused
the one category of user who can already export the whole project from REDCap's
own exporter.

It was two gates, not one, and they presented as one defect: the export level
was missing, and so was the per-instrument map, so even past the export check
every instrument would have been barred.

**Asked, never inferred from absence.** This is the line that keeps the fix from
being a hole. An account with no export level is still refused exactly as
before; what changed is that the module now ASKS the framework whether this is
an administrator, through `is_callable` - never `method_exists`, which answers
false for anything served via `__call()` and is how v1.4.0 shipped a dead
feature. Only an affirmative answer counts.

**Resolution, not invention.** An administrator with an explicit rights row
keeps whatever it says: a deliberate restriction somebody typed outranks an
inference we made. An explicitly de-identified administrator still may not start
a run. An unreadable rights shape stays unreadable, administrator or not.

The inverse assertions are the ones that matter, and they are checked by
mutation: making absence grant rights fails three of them. 163 checks in the
security suite.

## 1.9.3 - one reader for the export level, and a refusal that diagnoses itself

Third pilot finding. With the transport fixed, Start reached the server, the
framework authenticated it, and authorization refused: "this scan stores record
values, so it needs Full Data Set export rights; your account does not have
them" - to an account REDCap's own User Rights page shows as Full Data Set.

That message gave nobody a way to tell a wrong RIGHT from a wrong READING of
one, so the first change is that it now says what it actually read: the level by
name, or that no level was present and under which keys it looked. A user is
being told about their own export rights, which they can already see on their
own User Rights page, so this discloses nothing - and it is the difference
between "ask your administrator" and a fix.

The second change is the likely cause and a real robustness gap either way. The
level was read only as `data_export_tool`, the column in `redcap_user_rights`.
REDCap's own API payloads carry the same value as `data_export`, and a build
handing back that shape read as no export rights at all - a denial
indistinguishable from a correctly refused user. Both names are now read, the
stored column wins when both are present, and an absent level is still a denial
because guessing a level from an absent one fails open.

**One reader, three callers, converted together.** The export level decides the
value ceiling, whether the file may be downloaded, and whether a run may start;
three separate copies of the same array lookup is three chances for one to be
reading the wrong key - and it would show up as a user refused a run and granted
a raw-value export in the same request. `ScanPageView::exportLevel()` is now the
only place that knows where the level lives. The recorded lesson from the v1.6.0
rounds is that a shared helper has to arrive with every caller already
converted, so it does.

151 checks in the security suite, green on PHP 7.4 and 8.4.

## 1.9.2 - a panel nothing could drive

Second defect from the same pilot, one click after the first. With the schema
installed the panel rendered, and pressing Start threw `Cannot read properties
of undefined (reading 'UniversalValidator')` before any request left the
browser.

The page printed the framework's JavaScript module object NAME without ever
emitting the bootstrap that creates it. `ExternalModules` existed and held
exactly one key; the module's own namespace was never built, because
`initializeJavascriptModuleObject()` had not been called. The data-entry path
has always done this properly - guarding with `is_callable`, supporting both the
echo and return conventions, and logging a diagnosis when the transport is
missing - and the scan page did none of it.

**Why no test caught it.** Both switches default off, so every page scenario
ever written rendered the UNAVAILABLE branch. The branch people will actually
use had zero coverage, and the mocked client test supplied `UVScan.ajax`
directly, so the real bootstrap was never exercised from either side. Fifteen
new scenarios now render the panel, and two of them assert the bootstrap appears
BEFORE the name it defines - verified by deleting it and watching them fail.

**And a page that cannot drive a scan no longer offers one.** A build with no
transport, or one that throws while starting it, now shows the unavailable
notice naming the missing piece, rather than a Start button that cannot work.
That is the same rule the rest of the module follows: a control that refuses is
an invitation to file a bug.

Both pilot defects are the same shape and neither was findable in CI: the first
was a migration nothing called, the second a transport nothing started. Both
were caught in the first ten minutes of running it on a real server, which is
what the pilot gate is for.

## 1.9.1 - the tables nothing created

The first live pilot of 1.9.0 found a defect the whole test suite was green
over: **`Schema::migrate()` had no caller.** The migration was written, the
health check was written, and nothing anywhere invoked the one to satisfy the
other. With both switches on, the scan page correctly reported "10 table(s) are
missing; the durable scan stays disabled" — and would have reported it forever.

Every scan test built its tables directly, which is why 836 checks passed over a
feature that could not install itself. That is the v1.4.0 shape exactly: a
production-inert feature behind a green suite, found only by running it on a
real server. It is also the argument for the pilot gate, made a second time.

**The trigger is the administrator's explicit action, not a page view.** Ticking
the installation-wide switch and pressing Save is the choice, so
`redcap_module_save_configuration()` installs the schema, and
`redcap_module_system_enable()` covers the reinstall and upgrade paths that
never pass through a settings save. A project saving its own settings installs
nothing: the schema is an installation-level object, and a project administrator
is not the person who decides the database gains ten tables.

Nothing is installed while the switch is off, so an administrator who never
asked for the feature never gets its tables.

**A migration that fails must not fail the save.** It runs inside the settings
hook, so a throw would tell an administrator their settings could not be stored
— wrong, and unactionable. The failure is swallowed there and reported where it
is legible: the scan page names the missing tables, and the attempt is written
to the module log either way.

Seven new checks in `tests/hosting_php.php`, verified by removing the trigger
and watching two of them fail.

## 1.9.0 - the scan runs again, behind a switch

Task 6 of the rebuild plan is complete. The durable scan has entrypoints, a
client, and two switches that are both off.

**Four AJAX verbs, in `auth-ajax-actions` only.** `scan-start`, `scan-work`,
`scan-status`, `scan-cancel`. A scan reads and stores record values, so there is
no version of it an unauthenticated caller may reach. Each verb re-checks the
signed-in user itself rather than trusting the framework's action list, because
`redcap_module_ajax()` guards the action NAME and hands the caller's identity
straight through without checking it.

**`ScanService` is where the fourteen classes are assembled.** Each of them
knows one thing and none of them know how to find the others; if that wiring
lived in the AJAX handler then the AJAX handler would be the design. The handler
is now nine lines that read a run id and call one of four methods.

**One seam into the module.** `durableScanContext()` hands the durable side
closures and nothing else, so `php/Scan/` never learns what a data dictionary
is. `scanPlan()` and `scanRecord()` stay private, which also means the legacy
synchronous path and the durable one cannot drift into two ideas of what a rule
means — they run the same two methods.

**`ReasonCode` makes the reason a column.** `assert:` embeds the whole
assertion, up to 507 characters, in every finding that rule produces; that is a
property of the rule, and per-finding it is up to a gigabyte of one repeated
sentence that also destroys the index and the `GROUP BY` the summary needs. The
code is now the kind, and `pooled:` becomes a five-bit mask over a closed set.
An unknown reason passes through truncated and marked, never dropped: a future
rule type must degrade to generic wording, not to a silent hole.

**`js/scan.js` drives a loop and decides nothing.** It sends a run id and
nothing else; the server re-derives the project, the user, the group and the
entitlement on every request. A refused batch ends the loop and says why, a busy
server is a wait rather than a failure, a dropped connection retries because the
run on the server is untouched — and completion comes from the server saying
terminal, never from the counts looking finished. Catch-up, the duplicate
finalizer and the summary all run after the last record, so a client that
stopped at `done === total` would call a scan finished while it was still
deciding whether two records share a hospital number.

**Two switches, both off.** A system administrator enables the durable scan for
the installation and a project enables it for itself; either off and the page
shows the notice it has shown since Task 1. `docs/TESTING.md` gains the pilot
checklist that has to pass before either is turned on anywhere — closing the tab
mid-scan, two tabs racing, editing and deleting records while it runs, and the
numbers to record. A flag that defaults on is not a flag, and the reason this
one exists is v1.4.0: a production-inert `@UVUNIQUE` shipped with every mocked
test green, because the framework serves some methods through `__call()`.

The page renders the run's state before any script runs, so somebody with
scripting disabled sees whether their scan is going rather than an empty panel.

836 checks across the seven scan suites on PHP 7.4 and 8.4, 33 more in the
browser client, and 269 in the database matrix on MySQL 5.7/8.0 and MariaDB
10.5/10.11 under both isolation levels. The whole repository suite is green on
both PHP versions and on Node.

## 1.8.24 - a finished manifest is not a finished scan

Catch-up, the summary, and the one place a run is allowed to say it finished.

**The reconciler.** Planning freezes a list of record ids so ordinals mean
something and progress is a cursor. The moment it is frozen it starts going out
of date, and a run that finished the frozen list and called that complete would
certify a project it provably had not seen - which is C3 in the review, and the
review's point was that FULL runs acquire that defect the instant the list is
frozen, not only incremental ones.

So between a finished manifest and a finished scan sits a fixed window,
(opening fence, target fence], walked to its end. The window is captured once,
and that is what makes the phase terminate: a window that moved every round
would be a phase chasing a project people are still using.

A changed record is one of four things and they are not the same. Created
during the run: added, and the total moves with it, because completeness
measured against a number known to be wrong is not a measurement. Created but
out of scope: not added, because a DAG-scoped run that widened itself here would
put another group's records in front of a reader who may not see them. Deleted:
tombstoned, never requeued - a deleted record can never be read, so requeueing
it holds the run open forever, which is C3's mirror case. Edited after we read
it: requeued. Edited before we read it: nothing, and that branch is what makes
the confirming round cheap.

When the change log no longer reaches back to the opening fence there is no
window and no honest way to enumerate what moved. That is not a failure - the
records were examined - but it is not a fence either, so the run keeps
`manifest-complete` and says it cannot prove the project stood still.

**The summary** is built once at the end from bounded keyset pages, not by
`GROUP BY` at read time: the summary is the first thing rendered, so a report
that recomputed it per page would put its slowest query in front of every
reader. The counters ADD, which is why each page writes its counts and its
cursor in one transaction - a crash between them inflates the summary against
the findings it describes, and nothing downstream could detect that. Superseded
finding versions are excluded, or the same problem is counted twice.

**Promotion** is now one file, and it is the file this whole rebuild is for. The
legacy scan assigned `complete` at the bottom of a loop a `continue` could skip,
so a run that examined nothing produced the same string as one that examined
everything. `ScanPromotion::facts()` is a pure function from run state to the
inputs of `ScanOutcome::derive()`, which is what makes the hard decisions -
whether a tombstone blocks, whether a pending finalizer means "not yet" or
"nothing to do" - testable as a table rather than buried in a transaction.
Nothing promotes over an unfinished manifest, an unread or unstable record, an
undecidable duplicate group, an unfinished finalizer, a changed fingerprint or
policy. A cancellation or an unrecoverable failure ends the run whatever is
outstanding, because waiting for a finalizer on a run nobody wants is how a
cancelled scan keeps its project slot.

**Three defects the tests found, all of them disagreements between the two
stores.** The in-memory store dropped the source version a record was scanned
at, which would have requeued every record the change log mentions on every
run. `SqlScanStore::run()` never selected `fence_target`, so promotion could not
see a fence it had just written and would have downgraded every fenced run to
manifest-complete. And the two stores returned different SHAPES from
`aggregates()` - named keys from one, numeric from the other - with every caller
written against whichever it was developed on. All three are now in the shared
contract, which is the point of running one assertion set twice.

**And the NULL-in-a-unique-index trap, for the second time in two releases.**
`uv_scan_aggregate` keyed on `(run_id, kind, axis1, axis2)` with nullable axes.
MySQL counts every NULL in a unique index as distinct, so `ON DUPLICATE KEY
UPDATE` never fired, every page got a row of its own, and the summary would have
reported one page as the whole. The axes are NOT NULL with an empty default now,
which is also the honest representation: "no Data Access Group" is an answer.
The in-memory store keyed by string concatenation and merged them happily; four
real servers did not.

365 fast checks and 269 in the database matrix, on both engines under both
isolation levels. Still nothing user-visible: the scan page renders its
unavailable notice, and no entrypoint reaches any of this.

## 1.8.23 - deciding duplicates without holding the project

Uniqueness is the only check this module makes that is a property of the whole
project rather than of one record - no record is a duplicate on its own
evidence - so it is the only one that cannot be finished while scanning. It now
has its own phase, and `UniqueFinalizer` runs it.

**The group is a keyed hash, never the value.** A `@UVUNIQUE` rule can sit on a
Notes field, and a Notes field is up to 64 KB; a value per candidate would be a
second copy of the project sitting in a table more people can read than can read
the project. Candidates carry a project-scoped HMAC and a location, and the
values are re-read from the source only for the groups that turn out to hold
more than one record.

**And the hash is verified rather than trusted.** Two different values sharing a
SHA-256 HMAC is not something data entry can produce, and it is checked anyway,
because the alternative to checking is asserting - and the assertion is "these
two participants have the same hospital number", about people. When a group's
values disagree, the group is marked undecidable and NO verdict is emitted for
it. Partitioning the group by value is the tempting response and would turn a
hash failure into a confident wrong report. Values that could not be re-read at
all block the group the same way, for the same reason.

**Bounded, including the pathological case.** A rule on a field where every
record holds the same value puts every record in one group. Verification and
emission both page by keyset and persist their cursor, so nothing accumulates a
group. The database matrix finalizes a 20,000-candidate group and compares its
peak memory against a group 400 times smaller: they are within a few megabytes
of each other, which is the property - the page size sets the footprint, not the
group.

**Staged, then published.** Duplicate findings are written with no active slot,
so no report can see them, and the group's published epoch is what makes them
visible. Half a duplicate group is a report naming one of two matching records
and not the other, which is worse than naming neither. A record edited during
finalization moves the group's candidate epoch, abandons its staged rows and
starts the group again; the abandoned rows are swept in bounded pages.

**A unique key the active-identity one could not supply.** Staged rows are keyed
by (generation, identity, staging epoch). The active-identity key cannot do this
job: a staged row has no active slot, MySQL counts every NULL in a unique index
as distinct, and a retried emission page would therefore insert a second copy of
every row it had already written. The test that re-emits a published group
exists to hold that.

**The worker will not walk past a finalizer nobody configured.** Advancing would
turn a wiring mistake into a report containing no duplicate findings at all,
which reads exactly like a project that has none. It stops and says so.

Two changes to the finding table, and one note about why they are still version
1: nothing in the module calls `migrate()` yet, so no installation has this
schema, and adding a version 2 would ship an upgrade path nobody could take
while hiding the real shape behind it. The moment a release enables the scan,
every change becomes a new version.

Emission writes one statement per page rather than one per finding, which took
the 20,000-candidate group from minutes to seconds. 314 fast checks and 241 in
the database matrix, on both engines under both isolation levels.

## 1.8.22 - the worker: prove it held still, look, and commit or commit nothing

`ScanWorker` is the durable scan's engine, and `WorkBudget` is what stops it
exceeding a request.

**The stable read is four steps rather than one.** Read each record's source
version, read the records, read the versions again, keep only what did not
move. A scan of 100,000 records reads a project people are still using; without
this, a record edited during the read is examined half in its old state and half
in its new one, and the finding describes a state the project was never in.
Requeueing costs one re-read. Certifying costs the report its meaning. A record
that will not hold still after the configured attempts becomes a reported
blocking exclusion rather than being retried forever or quietly left out, and a
record deleted mid-run reaches a tombstone so the manifest can still complete -
otherwise the run waits forever while holding the project's scan slot.

**Every failure has a state, and none of them is silent.** A read that fails
commits nothing and leaves the rows claimable, because a failed read judged as
an empty one is the mistake this module exists to prevent. An evaluator that
throws costs one record, not the batch, and that record is reported unexamined
rather than clean. A cancel arriving mid-evaluation is discovered at the final
compare-and-set, and everything buffered is discarded - proved here against a
real server with the cancel issued from a second connection.

**Two things end a run rather than pausing it.** If the validation rules changed
underneath it, there is no partial claim that would be true, so it finishes
terminally and releases the slot for the run that must replace it. If the
project's privacy settings were tightened, it stops before writing anything
further - tightening takes effect at once by design, and the run stores the
policy it began under.

**`WorkBudget` is predictive, not reactive.** Noticing that memory is nearly
exhausted is too late: the allocation that finishes the job is the one that
kills it, and an OOM is the single failure mode a module built on "nothing
fails silently" cannot narrate, because the process that would narrate it is
gone. So each batch is sized from what the last one actually cost, growth is
capped at double so one unrepresentative batch cannot produce a fatal next one,
and a batch is refused unless its predicted peak leaves 40% of the limit free.
A record too large to examine beside others is examined alone - never zero,
because excluding it without trying records a guess as a fact.

Both ini values have a setting that means "no limit" and reads as a very small
number if taken literally: `memory_limit = -1` and `max_execution_time = 0`. A
memory limit of minus one byte refuses every batch and a time budget of zero
seconds stops the scan before it starts, and neither failure announces itself -
the scan simply never progresses. Both are tested.

**The store needed two more things.** `advancePhase()` walks a run along the
chain with the transition table deciding rather than the caller, fenced on the
lease epoch. And progress now counts only records that became TERMINAL: a
requeued record is written back as pending, which changes its attempt count and
its timestamp, so counting affected rows walked the figure past the manifest
total.

308 checks in the fast worker suite and 220 in the database matrix. Two
mutations were run to confirm the tests bite: removing the stable-read guard
fails three checks, and removing the commit fence fails ten. The scan still does
not run - the entrypoints and the feature flag are next.

## 1.8.21 - planning: from a project to a frozen manifest

`ScanPlanner::plan()` is the step that turns a project into a run: it names
every rule, fingerprints the configuration, captures the opening fence, streams
the record list into the manifest a page at a time, and freezes it.

**Everything that can refuse does so before a run exists.** A refused start
costs a message; an abandoned run costs the project its scan slot until
something expires it. So an installation that cannot list records, a project
with no rules, and a group-scoped request on an installation that cannot tell
which group a record is in are all turned away before `startRun()`. Once a run
does exist, every remaining failure FINISHES it terminally rather than leaving
it - a planner that dies quietly is indistinguishable from one still working.
That is asserted directly: after a planning run exhausts its time budget, the
project has no active run and the next attempt is not told it is busy.

**The opening fence is captured before the manifest, not after.** Captured
after, a change during the walk falls outside the window the run believes it
covers - which is the single gap a fence exists to close.

**A group-scoped run gets a group-scoped manifest.** Building the whole project
and filtering at display time is the leak the persisted store creates: the
stored report outlives the request that produced it and is readable by whoever
can open the page. The manifest is the right place for the scope, and the run
records how many records it deliberately left out.

Nothing accumulates during the walk: a page is read, hashed, written and
dropped. That is the whole difference from the legacy path, which built the
entire record set in PHP before examining any of it.

Planning is tested against the real record source and the real store on all four
database services rather than against a fake - a planner judged by a fake source
proves only that the fake agrees with it. 205 checks in the database matrix, 247
in the fast worker suite. The scan still does not run.

## 1.8.20 - naming a rule, walking a project, and fencing a read

Three pieces of planning, and the store changes they forced.

**`ScanPlanner` names rules so a stored finding still points at one.** The
legacy scan cited a rule by its position in `getRules()`, which concatenates the
settings rules and then the annotation rules in dictionary field order - so
adding one settings row, or moving one field in the Online Designer, renumbered
every annotation rule after it. Harmless while findings lived for one request;
the moment they persist, a stored "rule 7" starts pointing at a different rule
and nothing in the data can detect it. A settings rule now uses a stored id when
it has one and a content-derived name otherwise; an annotation rule is named by
where it is written. Revision is kept separate from identity, so editing a rule
changes what the report says about it rather than making it a different rule.

**The fingerprint refuses to be built from the wrong things.** Missing an input
throws, because a fingerprint that omits an input fails to notice the change it
exists to notice and fails quietly. Message wording is refused outright: if a
typo invalidated the fingerprint, fixing one would force every project to
re-scan 100,000 records, so typos would not get fixed. And the canonical
encoder is not `json_encode` - the L-01 finding recorded that values carry
invalid UTF-8 from Latin-1 imports, `json_encode` returns false on those, and
its substitute flag collapses distinct invalid bytes to one replacement
character. That is a data-constructible collision, which is what L-01 was.

**`RecordManifestSource` walks records without exporting them.** REDCap's record
index first, the project's data table second, both probed rather than inferred
from a version number, and every column read out of `information_schema` rather
than guessed. If neither can enumerate records in bounded memory it refuses
before a run exists - the alternative is the whole-project export that killed a
128 MB installation around 2,500 records.

The page boundary is the interesting part. Record columns are usually collated
case- and accent-insensitively, so `WHERE record > 'abc'` can step over a record
called 'ABC', and a skipped record is a record certified without being read.
Ordering on the binary form fixes that and throws away the index, turning the
walk quadratic. So the walk pages with `>=` and carries the ids already emitted
at the boundary - and asks the SOURCE TABLE which ids the server considers
equal, rather than comparing two bound parameters. That distinction is not
theoretical: this schema's columns are `utf8mb4_unicode_ci`, which pads, while
MySQL 8.0's default connection collation does not, so the parameter form answers
differently from the column on the same server. It would have passed on MariaDB.

**`SourceFence` proves a record did not move.** `log_event_id`, never a
timestamp - a second is long enough for several saves and a clock can step
backwards. The event taxonomy is deliberately ignored: any log row carrying a
record counts as a change to it, because being over-inclusive costs a re-read
and being under-inclusive presents a changed record as covered. Fences are
compared as decimal numbers rather than as ints, floats or strings, all three of
which get a big enough log id wrong. A pruned log refuses to certify its
interval instead of reporting that nothing changed in a window it cannot see.

**What the store needed.** A million-record manifest cannot arrive as one PHP
array, so planning now appends pages and freezes at the end, and the total is
COUNTED from the rows rather than accumulated while writing them. Appending is
idempotent because the record walk deliberately re-offers its page boundary -
which the in-memory store handled in PHP while four real servers rejected it on
the first run of the matrix. It is `ON DUPLICATE KEY UPDATE`, not `INSERT
IGNORE`: both make a re-offer harmless and only one leaves a real write error an
error.

Two follow-on defects, both found by running rather than by reading. Appending
in pages leaves gaps in the ordinals, and `claim()` advanced its cursor by a
COUNT - so it stepped over live rows and stranded them below the cursor forever;
it now takes the next N pending rows and moves the cursor to the last one taken.
And a record requeued after a failed stable read sits below the cursor where
`claim()` can never offer it again, so `claimPending()` claims by state instead,
reclaiming rows a dead worker left behind. Progress now counts what actually
became terminal rather than what was offered, so a re-offered record cannot push
the figure past the manifest total.

244 checks in `tests/scan_worker_php.php`, 58 in the shared store contract, and
186 in the database matrix across MySQL 8.0 and MariaDB 10.11 under both
isolation levels. Still nothing runs a scan.

## 1.8.19 - Task 6 begins: the phase a run is in, and the phases it may reach

`ScanPhase` is the durable scan's state machine. Seven phases, and a transition
table that decides which writes are allowed rather than leaving it to whichever
of five callers - the planner, the browser worker, the cron worker, both
finalizers and the canceller - happens to be writing.

**The chain is strictly forward, one step at a time:** planning, scanning,
catch-up, unique-finalize, rollup-finalize. No skipping, and that is the design
rather than a restriction. A run with no unique rules still passes through
`unique-finalize` and records that it had nothing to do, because promotion
requires both finalizers to have completed and "completed" must not be
satisfiable by never having started. Allowing the skip would make "nothing to
do" and "never ran" the same stored fact, and only one of those may certify a
project. There is no backward step either: catch-up requeues manifest rows and
processes them itself, so a stuck run is always stuck somewhere identifiable.

**Two escapes.** Any active phase may go to `cancelling`, and any phase may go
to `terminal` - a store failure has to be recordable from wherever it happened.
`cancelling` exists so the epoch bump and the terminal write are separate
events, which is what lets a worker mid-evaluation discover it has lost the run
before anything it buffered can reach the tables. A cancelling run only
finishes; it never returns to work. A finished run is never reopened, because a
retried finaliser would otherwise overwrite a terminal state a report has
already been exported against.

**The nullable terminal is a correctness rule, not tidiness.** `terminal IS
NULL` is how every read path asks whether a run is still going, so a row
carrying a terminal state while still working would read as finished to a query
that never looked at the phase. `consistent()` refuses both halves of that
mistake, on write and on read - the read direction because a row written by a
different build must not be interpreted by whichever column the reading code
consulted first.

**How it is checked.** `tests/scan_worker_php.php` asserts all 49 (from, to)
pairs against a matrix written out by hand, so a change to `ScanPhase` that its
author believed was equivalent has to be made twice before it passes - the same
differential technique that holds the PHP and JavaScript engines together. Every
refusal must also explain itself; a refusal nobody can debug is a refusal that
gets removed. The file also transcribes the rebuild plan's terminal-derivation
table row for row, checking all five columns at once, so a change that satisfies
one prose assertion elsewhere while breaking a row of the specification still
fails. 186 checks, green on PHP 7.4, 8.3 and 8.4.

Nothing here runs a scan. The page still renders its unavailable notice; the
feature turns on in 1.9.0, behind a flag, after the worker exists.

## 1.8.18 - Task 5 complete: slots, retention, and a fault that is real

`WorkerSlots` and `ScanRetention` are now their own classes rather than methods
on the store, and both gained the parts that were missing rather than just
moving.

**`WorkerSlots`** is the installation-wide semaphore. Provisioning is additive
only: raising the limit adds rows, lowering it deletes none, because a row being
deleted may be leased right now and its worker would carry on holding nothing.
`idleAbove()` reports which slots could safely go, and leaves the decision to an
operator. A browser worker and a cron worker compete for the same pool - that is
the point of rationing the server rather than the project - and an abandoned
lease returns to the pool on its own, which is the difference between a semaphore
and a leak.

**The CHANGED-versus-matched trap, a third time.** `renew()` wrote an expiry and
asked `affected()`. A worker renewing twice in the same second with the same TTL
writes the value it already had, changes nothing, and would be told it had lost
its lease - so it would stop working while still holding a slot, leaking capacity
and stalling the scan. Zero is genuinely ambiguous here, so `renew()` now asks
rather than assumes: if the row is still ours at the same epoch, the no-op
succeeded. A takeover in the gap answers false, which is the safe direction - a
worker that stops unnecessarily costs one batch, and one that continues after
losing its slot costs the limit the slot exists to enforce.

**`ScanRetention`** keeps three clocks apart on purpose. Value previews expire
soonest, because the value is the only participant data here; runs expire later,
because a finished run is evidence of what was concluded; and abandoned runs
expire much sooner still, because they hold a project's scan slot - that is a
deadlock break wearing retention's clothes. An abandoned run becomes terminally
`expired` with `partial` coverage, never `complete`. Purge cascades children
before parents, because there are no foreign keys and that ORDER is the cascade.
`revokePreviews()` bumps the policy revision first so previews stop being
readable in the same request that tightened the policy, rather than whenever a
cron next runs.

**Fault injection, not simulated failure.** A finding whose `reason_code` exceeds
its column makes the server refuse the write, and the batch rolls back entirely -
no partial findings, the record still `PENDING` so the work is re-claimable, and
`manifest_done` unmoved. A half-written batch would mark records done whose
findings were never stored, which is the one outcome that produces a confidently
clean report over unexamined data. A write refused under `LOCK TABLES` returns
rather than escaping as a fatal, because a worker needs to stop and a fatal would
leave the run with no terminal state at all.

One test bug worth recording: a local `$n` in the retention block silently
replaced `check()`'s global counter with a result set, and the suite died
incrementing an array several checks later, nowhere near the cause.

`tests/mysql/run.php` 95 -> 127 checks, green on MySQL 8.0 and MariaDB 10.11
locally under both isolation levels. Suite green on PHP 7.4, 8.3 and 8.4.

## 1.8.17 - one contract, two implementations

`tests/scan_store_contract.php` holds 35 assertions about what a `ScanStore`
must do. `ArrayScanStore` runs them in the fast suite in milliseconds;
`SqlScanStore` runs the *same* 35 against MySQL 5.7/8.0 and MariaDB 10.5/10.11,
under default isolation and READ COMMITTED. Both pass.

`ArrayScanStore` is not a mock of the SQL store - it is an independent
implementation of the same contract. That distinction is the whole value. A mock
returns what the test told it to and proves only that the test agrees with
itself; two implementations judged by one assertion set disagree wherever the
contract is ambiguous, and ambiguity is where the bugs are. It is the technique
this repository already uses to keep the PHP and JavaScript rule engines from
drifting, applied to storage.

The contract pins the behaviour that is easy to get subtly wrong: busy names no
owner and carries no digit; a run id does not resolve under another project; a
claim at a stale epoch returns nothing rather than a range it could not commit;
an overtaken worker commits nothing *and* leaves its records re-claimable; a
retried finaliser cannot reopen a finished run; a stale holder and an impostor
both release no slot.

**What the fast suite explicitly does NOT prove**, stated in both files so it
cannot be misread: the concurrency invariants. Single-process PHP has no second
connection, so "the engine refuses a second active run" is `ArrayScanStore`
checking an array - a description of the intended behaviour, not evidence of it.
The evidence is in the database matrix, and passing here is not a substitute.

`tests/mysql/run.php` 60 -> 95 checks. New fast suite `tests/scan_store_php.php`
at 35. Suite green on PHP 7.4, 8.3 and 8.4.

## 1.8.16 - SqlScanStore, and the fence that only a real server disproved

Docker was available, and both portable PHP builds ship `php_mysqli.dll`, so the
database matrix now runs locally in seconds against MySQL 8.0 and MariaDB 10.11
containers before anything is pushed. That changed the economics immediately:
the previous three defects each cost a CI round trip to find, and the one below
was found and fixed twice over in the time one round trip takes.

**`SqlScanStore`** implements the storage contract over `ScanDb`, a four-method
adapter (`select`, `exec`, `affected`, transactions). The indirection is not
taste: the framework's `query()` exposes no affected-row count, and every fenced
update in this design is decided by exactly that number. It also means the
database matrix exercises the *same* `SqlScanStore` REDCap will run, over a plain
mysqli connection, rather than a second implementation that agrees with it.

**The fence bug.** `commitBatch()` fenced itself with an UPDATE that set
`updated_at` and required `affected() === 1`. MySQL reports rows **CHANGED**, not
rows matched - so when the commit landed in the same second as the manifest
write, the timestamp did not change, the statement reported zero, and a perfectly
good batch rolled itself back. Intermittent by construction: it depended on
whether the clock had ticked.

MariaDB on default isolation passed while MySQL failed, so a single-engine test
would have shipped a scan that silently discarded work under load. The fence is
now `SELECT ... FOR UPDATE` with the epoch compared in PHP, which is what the old
comment claimed and the old code did not do - the transaction really does hold
the run row now, so a concurrent cancel serialises behind it instead of racing
it. The counter update afterwards is deliberately *not* gated on `affected()`
either: a batch that finished zero records changes no column and would have
rolled itself back for having nothing to say.

The class docblock now states the rule that generalises: **if success does not
change a value, `affected()` cannot tell you whether it happened.** Single
-statement mutations that necessarily change a column - claim, cancel, finish,
lease, release - are still decided by the count; multi-statement transactions
fence with a locking read.

**What the store is now proved to do**, on MySQL 8.0 and MariaDB 10.11, under
default isolation and READ COMMITTED: a second start returns busy without naming
the run, its owner or its scope; a run id does not resolve across projects; the
manifest publishes its total with its rows; a claim at a stale epoch returns
nothing; an overtaken worker commits nothing and leaves its records re-claimable;
a retried finaliser cannot reopen a finished run; slots hand out exactly the
configured number and a stale holder releases nothing; and an expired value is
cleared while its finding remains, because a report that shrinks as it ages reads
as the project having improved.

`tests/mysql/run.php` 27 -> 60 checks. Full suite green on PHP 7.4, 8.3 and 8.4.

## 1.8.15 - MySQL and MariaDB do not agree on what the variable is called

**Both MySQL legs are green.** 5.7.44 and 8.0.46, under the server default and
under READ COMMITTED, 25 and 27 checks with no failures. That is the first
evidence any of this actually works: the schema installs on the oldest InnoDB
default without truncating a binary key, `UNIQUE(project_id, active_slot)` really
does permit unlimited NULLs so one active run per project is enforced by the
engine, worker-slot limits of 1, 2 and 5 hand out exactly that many leases, an
expired lease can be taken over and a live one cannot, a worker whose epoch moved
changes nothing, a cancellation beats an in-flight worker to its compare-and-set,
and closing a finding version lets the next generation insert while history is
retained. All of it holds under READ COMMITTED as well as the default.

**MariaDB failed on the verification query, not on the invariants.** The
`SET SESSION TRANSACTION ISOLATION LEVEL` succeeded - the run printed
`isolation: READ COMMITTED` - and then died reading `@@transaction_isolation`,
which MariaDB 10.5 and 10.11 do not have. The variable has two names and neither
server in this matrix has both: MySQL 8.0 removed `@@tx_isolation`, and MariaDB
has not yet added `@@transaction_isolation`. It now tries each and treats
"neither answered" as a failure rather than as a pass, because the alternative
lands straight back on a check that reports success without checking anything.

That is the third defect in a row found by running against real servers, and the
third that a mock would have certified. The first two claimed a schema was broken
when it was not and claimed an isolation level that was never selected; this one
was a portability assumption baked into the instrument.

## 1.8.14 - a test that named a condition it never created

Round two of the database matrix. The `information_schema` fix from 1.8.13 held -
health passed on every server - and two further defects surfaced, both in the
harness rather than in the schema.

**The type string was hand-counted, twice, wrongly.** `mysqli::bind_param` wants
one type character per variable, and getting it wrong is a fatal rather than a
failed check: it does not fail one assertion, it silently un-runs every assertion
after it. I wrote nine characters for ten variables, then corrected to eleven,
and each attempt cost a full CI round trip to discover because the fatal killed
the process before anything downstream could report. There is now one `bindAll()`
helper that derives the type string from the value list, and zero hand-written
type strings remain in the file.

**The READ COMMITTED step never selected READ COMMITTED.** The workflow ran the
suite twice and set `UV_DB_ISOLATION` on the second pass; nothing in `run.php`
read it. So the step re-ran the server default and reported a pass for a level it
had never selected - a green tick claiming coverage that did not exist, which is
worse than an absent test. The level is now applied from an allowlist (it cannot
be a bound parameter, so it must be one of a known set) and then **verified**
against `@@transaction_isolation` on both connections, because a `SET` that
silently did nothing would put the job straight back to claiming a level it never
chose.

Nothing in `php/` changed in this release. Both defects were in the instrument,
and both were the kind that reports success.

## 1.8.13 - what the database matrix found on its first run

`.github/workflows/scan-database.yml` ran for the first time and failed on MySQL
5.7 and 8.0 alike. Both failures were mine, and one of them would have disabled
the durable scan on every installation.

**`SHOW TABLES LIKE ?` is not preparable.** `Schema::health()` asked whether each
of its tables existed using a bound parameter on a `SHOW` statement. `SHOW` is not
supported in the client prepared-statement protocol, so the statement failed
instead of matching; health() caught its own exception and reported a complete,
correctly migrated schema as broken. The direction was safe - it refuses rather
than certifies - but the answer was wrong, and a health check that always says
"broken" is a feature that never turns on.

It now asks `information_schema.tables` with a bound `table_name`. That form is
preparable everywhere, scopes to the current database explicitly rather than
implicitly, and treats the underscores in the module's own table names as literal
characters rather than as single-character LIKE wildcards.

`ScanCapabilities::tableExists()` had the same latent bug at a different call
site and is fixed with it.

**The mock could not have caught this.** `tests/scan_schema_php.php` modelled
`SHOW TABLES LIKE ?` faithfully - and a mock that answers a query no server
accepts is a mock that certifies a query no server accepts. That is the same
defect class as the chunk mocks in 1.6.3 and the string-versus-array label mocks
in 1.8.5, and it is precisely why the plan puts these invariants behind a real
database rather than behind more mocking. The fake now models the query the code
actually issues.

**A harness bug hid the rest.** `bind_param` in `tests/mysql/run.php` carried nine
type characters for ten variables, so the run died with an `ArgumentCountError`
before the finding-version checks executed. The job's only real signal was the
health failure above it; everything after was unreported rather than passing. A
health failure now also prints which tables it thought were missing, because a
bare pass/fail on a schema check is unactionable.

Suite green on PHP 7.4, 8.3 and 8.4.

## 1.8.12 - Task 5: the settings the policy resolver reads

Seven system settings and four project settings, matching the plan's table. The
split is the point: a project may always ask for LESS than the server allows and
never more, so every retention and budget limit exists twice - a system maximum
an administrator sets once, and a project request that can only tighten it.
Concurrency and retry limits are system-only, because they ration the server
rather than the project.

The four project settings are declared BEFORE the repeatable rule list rather
than after it. External Modules renders settings in declaration order, and
burying a retention control under a list that grows to three hundred entries is
how a privacy control goes unread.

`config.json` is edited textually rather than re-serialised: a round trip through
a JSON encoder reformats all 199 lines and buries a 58-line addition in a diff
nobody can review.

**A drift check, because this failure is silent.** `ScanPolicy` reading a key
that `config.json` does not declare returns the default forever - the setting
appears in no interface, changes nothing, and nothing fails. Twelve checks now
assert that every key the resolver reads is declared, and that each system
maximum is declared as a SYSTEM setting: declared per project, a project could
raise its own ceiling, which is the one thing they exist to prevent.

`tests/scan_security_php.php` 121 -> 140 checks. Suite green on PHP 7.4, 8.3 and
8.4, and on Node.

## 1.8.11 - Task 5: the permission matrix, the outcome table, and the keys

Four classes that are load-bearing for everything in Tasks 6 and 7, and all four
are PURE - they take rights arrays, run facts, bytes and settings and return
answers. That is design, not luck: a security decision that needs a database to
test is a security decision that will be tested against a mock of a database,
which is how this module previously shipped a control that passed every test and
did nothing in production.

**`ScanAuthorization`** implements the plan's permission matrix. Starting a run
needs design rights, readable access to EVERY instrument in the run's entitlement
set, and **full identified-data export rights** - not merely some export rights,
because the run STORES values and what is stored outlives the level the reader
had when they asked. One inaccessible instrument refuses the whole report rather
than narrowing it: filtering rows still leaks through the count, the rollup, the
filter options, the cursor, the timing and the filename. A form with no entry in
the rights row is barred, because a row that says nothing about an instrument is
not a row that grants it.

Every denial is non-disclosing. A DAG user asking about another group's run gets
the same words as one asking about a run that does not exist - a distinct message
would be an existence oracle. A busy project returns no run id, no owner, no
scope and no digit at all. Before a DAG run reaches its target fence, status
returns phase, heartbeat and the control flags and nothing that describes data,
with an explicit `detail_withheld` flag so absence is not read as zero.

**`ScanOutcome::derive()`** is the terminal-state table as one function, with
four dimensions kept deliberately separate: terminal, coverage, detail and clean.
A run can be complete and not clean; it can have zero violations and not be
clean; it can be fenced and truncated. Collapsing any pair produces a sentence
that is true of the run and false of the project. Failure outranks cancellation,
which outranks expiry, and a blocked record caps coverage before the fence is
even consulted - a proved fence over a manifest with a hole in it still has a
hole in it. Export suffixes compose, because a reader who learns only one of
`_MANIFEST_ONLY` and `_TRUNCATED` draws the wrong conclusion from the other.
Label degradation stays non-blocking, or the tick is unreachable on any install
with a metadata gap. Collection gaps never block clean and never go unmentioned:
the obligation travels with the outcome as `mustShowGaps`.

**`Hmac`** separates four hash spaces - record identity, finding identity, value
fingerprint, uniqueness group - by purpose and by project. With one key and no
purpose label those spaces coincide, and a value fingerprint equal to a record
hash tells an observer that a field contains a record id. A missing key throws
rather than falling back to an unkeyed hash, because an unkeyed hash of a record
id is a lookup table for anyone holding the report. Finding identity is
location plus rule plus reason and deliberately NOT the value, so a wrong value
that changed to another wrong value stays the same finding instead of looking
like churn on every re-scan.

**`ScanPolicy`** resolves effective limits as min(system maximum, project
request) - a project may always ask for less and never more - and every parse
failure lands on the documented default rather than on "unlimited". Collection
gaps are fixed at `separate` with no off switch, because a project that turned
them back into violations would re-create the 95%-noise report the rebuild exists
to remove. `tightened()` marks any reduction in disclosure or retention, which is
what makes a privacy downgrade take effect immediately instead of at the next run.

`ScanStore` is the storage contract with its six invariants written down where
they belong - on the contract, not inside one implementation that a future store
could quietly drop.

`tests/scan_security_php.php`: 121 checks. Full suite green on PHP 7.4, 8.3 and
8.4. The scan remains withdrawn; none of this is reachable by a user yet.

## 1.8.10 - Task 5, first slice: the schema, and where its invariants are proved

The durable foundation, installed INERT. Tables exist and a health check answers;
no worker runs and nothing reads them. That ordering is the plan's, and it is
deliberate: a persistence bug and a batching bug are indistinguishable if they
arrive in the same release.

**`php/Scan/Schema.php`** owns versioned, idempotent DDL and the administrator
diagnostic. Every statement is `CREATE TABLE IF NOT EXISTS`, so a retry after a
partial install resumes rather than conflicts, and there is no `DROP`, `DELETE`,
`TRUNCATE` or `ALTER` anywhere in a migration - a migration that can delete is
one that can delete the wrong thing during a retry.

Three properties are enforced in code rather than in prose:

- **A strict allowlist.** `table()` is the only function that produces a
  qualified identifier and refuses anything not declared, so a typo fails at the
  call site instead of interpolating a wrong - or attacker-influenced - name into
  DDL. The prefix is a constant, not a setting: one that varies at runtime is one
  that can be pointed at REDCap's own tables.
- **"Not installed" and "could not ask" are different answers.** A missing
  version table is a fresh install; any other read failure returns null and
  attempts nothing. Installing over a schema whose state is unknown is how a
  half-migration gets migrated again from the beginning.
- **A failed statement fails the migration.** It stops where it stands, does not
  continue to the next table, and never records a version for work it did not
  finish. The diagnostic points at `Schema::plan()` so an administrator whose
  database user holds no `CREATE` grant can install the DDL by hand.

Two structural invariants are the storage engine's job, not PHP's: at most one
active run per project, and one active version per finding identity. Both use a
nullable `active_slot` in a UNIQUE key, because MySQL permits unlimited NULLs
there - so history is retained while "at most one active" is unviolatable. A
read-then-write check in PHP is a race; a UNIQUE key is not.

### Where those invariants are actually proved

Not here. `tests/scan_schema_php.php` (44 checks) proves what is decidable
without a database: the allowlist, idempotency, the fresh-install-versus-failed
-read distinction, that a failed statement records nothing, and that `health()`
never calls a half-installed schema usable.

It cannot prove the concurrency invariants, and asserting them against a mock
would be the exact failure this module has shipped before - v1.4.0 disabled
`@UVUNIQUE` in production while every mocked test passed. So `tests/mysql/run.php`
opens **two independent connections** and asserts what the second one observes:
a second active run refused by the engine, a terminal transition freeing the slot
while the finished run stays on record, worker-slot limits of 1, 2 and 5 handing
out exactly that many leases, an expired lease taken over and a live one not, a
worker whose epoch moved changing nothing, and a cancellation beating an
in-flight worker to its final compare-and-set.

`.github/workflows/scan-database.yml` runs it against MySQL 5.7 and 8.0 and
MariaDB 10.5 and 10.11, under the server default isolation and again under READ
COMMITTED, and fails the job if any module table is left behind. The guarantees
differ across those servers; a green tick on one is not a green tick on the fleet.

### Not yet

This is the first slice of Task 5. Still to come in it: `ScanStore`/`SqlScanStore`
with the transaction boundaries, `ScanAuthorization` against the plan's permission
matrix, worker slots, retention and value expiry, HMAC purpose separation, and
the fault-injection tests. Tasks 6 and 7 follow. Nothing in this release changes
what any user sees - the scan remains withdrawn.

## 1.8.9 - the project-wide scan is withdrawn

**The scan page no longer runs a scan, and the CSV route no longer produces a
file.** Both now say so. Live as-you-type validation, the save-time audit and the
uniqueness check are untouched and continue to run; nothing about day-to-day data
entry changes.

### Why

An independent release review rejected 1.8.7 and blocked the release. Its central
finding is correct and is not a bug that can be patched: the work since 1.6.2
hardened the LEGACY synchronous scan and rebuilt its report, but never built the
architecture `reports/scan-rebuild-plan-2026-08-17.md` describes. Tasks 5 to 9 -
the durable run store, the resumable worker, leases, source fences, quotas,
retention, cancellation, keyset paging and stored-result exports - do not exist.
What shipped was a better-behaved version of a design whose cost grows with the
project rather than with the work.

That is measurable rather than theoretical. A live pid-135 run produced 1,902
findings from 39 records - roughly 49 per record. At that density a 100,000-record
project produces about 4.9 million findings, and the screen's finding array alone
would want something on the order of two gigabytes before anything is rendered.
Both entry points also started that work from a GET, with no lock: a refresh, a
second tab or a retried download each launched another independent full pass.
That is an availability problem before it is a performance one.

Task 1 of the plan requires exactly this disable, with an explicit notice, until
the worker exists. It was previously recorded as an accepted deviation and kept
live. That decision is reversed.

### What this release does

- `pages/scan.php` renders the notice and nothing else. The Run and Download
  controls are removed rather than left inert: an offered control that refuses is
  an invitation to file a bug. Rights are still checked first, and still refuse,
  because who may see the page is not contingent on what it currently offers.
- Both `run=1` and `csv=1` are read from `$_GET` **and** `$_POST`. The controls
  were GET-only, so a GET-only check would have let a POST fall through to a page
  that looks like it simply found nothing. A request that asked for a scan is told
  its request did nothing; one that merely opened the page is not.
- `pages/export.php` refuses before rights are considered - there is no file for
  anyone to be entitled to - and answers **503**, not 403: this is "not available
  yet", not "not permitted", and a monitor retrying on 503 is behaving correctly.
  Its previous body is deleted rather than left unreachable. Task 7 specifies a
  different exporter, streaming from the stored run with expected-count metadata
  and a mandatory `export_complete=1` trailer; keeping the old writer would invite
  it to be re-enabled instead of replaced. It is in the history at 1.8.8.
- `scanProject()` itself is untouched and still fully exercised. Withdrawing the
  ENTRY POINT is the change; keeping the engine intact is what lets the durable
  worker reuse its verdicts rather than reimplement them.

### The clean predicate moved

It lived as three local variables inside the page, so the only way to test it was
to render HTML and grep it - and it would have lost its coverage along with the
page. `ScanPageView::verdict()` now answers on three axes that are routinely
confused: STATUS is whether the sweep finished, COVERAGE is what finishing is
worth on this installation, and CLEAN is the only one that is a claim about the
project. A run that finished, found nothing, and could not prove the project
stayed still is complete and not clean.

The same move applies to the report layer. `ScanColumns`, `ScanDimensions` and
`MessageCatalog` are live code the durable report will consume, so their tests
now assert on those classes directly instead of on page markup. That is stricter
than what it replaced: a column's presence is checked against the descriptor list
rather than inferred from a `<th>` appearing in a string.

### Deliberately NOT done

Three things asked for during this cycle are not here, because adding them would
decorate an architecture that is being replaced:

- **Collection gaps.** Never-started instruments produced 929 of those 1,902
  findings. The plan makes untouched-form policy part of the run fingerprint
  (§6 step 6), so it belongs in the planner, not in the report layer.
- **REDCap username, mobile-app username and last-change columns.** These need
  batched per-page enrichment against the project's log shard, bounded to the
  keys on one page. Against a whole-project synchronous scan that is a query per
  finding.
- **Filtering.** The plan specifies server-validated filters with signed keyset
  cursors over stored findings. A filter over a truncated in-memory array would
  narrow a view that is already silently incomplete, which is worse than no
  filter.

### On version numbers

The plan assigns 1.9.0 to Task 6, 1.10.0 to Task 7 and 1.11.0 to Task 8. This
line stays in 1.8.x until the durable path lands, so those numbers keep meaning
what the plan says they mean.

### Verification

`tests/scan_page_php.php` 121 -> 128 checks; fifteen of the new ones fail against
the previous pages. Full suite green on PHP 7.4, 8.3 and 8.4, and on Node.

## 1.8.8 - an empty event map is an answer, not a failure

Found on the first live run of 1.8.7, on pid 135 (DARE-TB), a real classic
project.

1.8.6 made the Event column survive an unreadable event map, on the grounds that
dropping it is the claim "every finding here is in the same event" and an
unreadable map cannot support that claim. The reasoning holds; the
implementation read an EMPTY answer as an unreadable one. REDCap returns no
event names for a classic project because there are none to return, so every
classic project grew an Event column carrying one repeated internal event id on
every row, under a yellow warning that labels could not be read. Nothing had
failed. That is noise on the majority of projects, and it was shipped by a
change whose whole purpose was to stop a report saying something untrue.

`getEventNames()` and `getInstrumentEventMappings()` return nothing in BOTH
cases, so neither can tell them apart. REDCap's own project object carries the
flag, and it is now asked first - guarded on the global existing, being an
object, and being about THIS project, because a `$Proj` left over from another
pid would answer confidently about the wrong one.

Only an explicit "not longitudinal" clears the column and the warning. A null
answer - no project object, an older build - leaves 1.8.6's behaviour standing,
because "cannot tell" must not drop a column that may be the only thing
separating two rows. Older builds that expose `numEvents` but not the flag are
read through the count.

`tests/scan_page_php.php` 111 -> 121 checks, with the mock gaining a stand-in for
the project object; three of the new checks fail on the pre-fix tree. Full suite
green on PHP 7.4 and 8.3 and on Node.

### What the same live run confirmed

Reported here because a fix nobody watched work is a fix nobody has evidence
for. On pid 135, 39 records against 322 rules: all fifteen report columns
present; the table capped at 1,000 rows with the count line still speaking for
all 1,902; 929 required-blank rows carrying an EMPTY value cell and none
claiming `[withheld by policy]`, against 71 real values that correctly carry it
(1.8.6); authored rule messages reaching the "What is wrong" column with
"Wording from" naming the tier. No rule was barred by the 1.8.7 instrument-rights
gate for a full-rights user, and no instrument was wrongly reported as
designated to no event - the two changes most likely to be inert or over-eager
against a real REDCap rights row and a real event mapping.

## 1.8.7 — instrument rights, and a cache that could not recover

A fifth pass (`reports/scan-wargame-round4-2026-08-18.md`) attacked surfaces the
earlier rounds never touched, and deliberately re-tested none of their findings.
Eight of its thirteen probes confirmed something. Four are authorization, one is
a cache whose failure mode is a scan that cannot recover inside a request, and
three are gaps between what the code does and what the docs say it does.

The report also records a first pass of its own that reported the authorization
finding clean, because the value came back `NULL` from the project default rather
than from any rights check. A probe that stops at the first `NULL` certifies a
control that is not there.

**Design rights are not instrument rights.** The scan reads through
`REDCap::getData()` with a project id and no user, so REDCap's own per-instrument
access control never runs on it. A designer with **No Access** to an instrument
received that instrument's findings, and on a project that had opted into raw
values, its values. The export-rights ceiling added in 1.8.x caps how much of a
value is shown and says nothing about which instruments a reader may see at all —
the docblock that introduced it names this exact case.

Rules that read an instrument the reader cannot open are now dropped **before**
evaluation and reported as rule problems naming the instrument. Before, not
after: filtering rows afterwards still moves the finding count and still puts the
instrument's label in a summary, so a rule that never runs is the only version
with nothing left to leak. Two questions with different answers:

- A rule's **condition** is rule-wide. One `when` or `assert` operand on a barred
  instrument decides every host's verdict, so the rule is skipped everywhere.
- A rule's **hosts** are independent. Annotation rules pool by configuration, so
  one rule routinely spans several instruments; barring it outright would discard
  the hosts the reader is entitled to. The barred host goes, the rest are checked.

Rights that cannot be read clear nothing, the same posture `mustRedact()` takes.
An instrument with no entry in the rights row is barred rather than assumed open:
a row that says nothing about a form is not a row that grants it. The scoping is
something a caller asks for, because `scanProject()` is also reachable with no
user to scope to; both pages ask for it, which `tests/scan_page_php.php` asserts.

`userFormRights()` also learned to read **through** a pid-keyed rights array, as
`scanScope()` already did for `group_id`. Without it the gate barred every rule on
any build whose rights come back nested — found by the mock that exists for that
shape.

**The export needs export rights.** `data_export_tool = 0` is REDCap for "No
Access to the data export tool", and the file was still served with only its
values downgraded — so a user barred from REDCap's own exporter could pull a
project-wide findings file from one URL. The download is refused and the button is
replaced by the reason. The screen is unaffected: reading a report inside REDCap
is not the same act as walking out with the file, which is the distinction the
export right exists to draw.

**One failed dictionary read no longer disables the request.** The cache was a
single slot, tested before `$pid` was read, and it stored the failure as eagerly
as the answer. One transient failure dropped every annotation rule, every
field-name check and every host resolution for the rest of the request, and no
later call could recover it because no later call asked again. The docblock
promises that an explicitly passed `$pid` is preferred — precisely because
`getProjectId()` is unreliable in import, API and cron contexts — yet after the
first call the argument was never read again, so one call without a project
context poisoned every later call that passed the right pid. Now keyed by pid,
holding successes only.

Fixing it was not enough, and the probe written for it said so: `getRules()`
memoised the empty rule list that an unreadable dictionary produces, so the
second scan still saw no rules. Annotation rules are read out of the dictionary
and setting rules are validated against it, so a list built without one is not
"no rules" — it is "we could not tell". It is memoised only when the dictionary
was readable.

**A chunk read is bounded by cells, not by records.** Every rule field, every
`when`/`assert` operand and every composite unique partner goes into one
`getData()` call, so a project with 1,500 ruled fields built a 1,500-column
export of 200 records at once — and the 1.6.4 halt guard measures memory
*between* chunks, so it notices after the allocation that caused the problem.
Wide projects now read fewer records per pass and say so in the limits; 200
records of 200 fields, which is what an ordinary project already cost, is
unchanged. The run's own limits are merged with the installation's rather than
overwritten by them, which had been discarding the only kind a reader can act on.

**The value ceiling defaults to `locations`.** `scanPlan()` fell back to `raw` —
the most disclosing option — as the default of the one expression whose job is to
cap disclosure, twenty lines from a `valueRank()` docblock stating that anything
unrecognised ranks lowest. Both pages pass a ceiling, so it was latent. This is
the third site in that class; the other two were fixed in 1.8.6.

**Documented:** under `dag` scope, records in no group form one group of their
own and are compared against each other. That is the only consistent reading, and
neither `README.md` nor `config.json` said so.

### Confirmed clean

Recorded so the next reviewer does not re-spend the time. Record ids that PHP
coerces as array keys (`'007'`, `'0'`, `'1e3'`, `' 8'`) survive the manifest, the
chunk read and the report intact. Six malformed record-node shapes all produce a
reported result rather than an exception. Markup in a field label, a rule note and
a rule message renders escaped. A config-error rule between two live rules does
not shift either one's labels. The `MessageCatalog` memo added in 1.8.6 could not
be made to serve one finding's sentence to another.

### Verification

`hosting_php` 162 → 178 checks, `scan_page_php` 107 → 111. Fourteen of the new
checks fail on the pre-fix tree. Full suite green on PHP 7.4 and 8.3 and on Node:
17 PHP files and 17 JS files, 0 failures.

## 1.8.6 — the round-three findings

A fourth adversarial pass (`reports/scan-wargame-round3-2026-08-18.md`) re-ran
the 1.8.1–1.8.5 fixes and asserted the property each was supposed to establish
rather than the absence of the symptom it had shown. That method mattered: the
report records five of its own earlier probes returning the wrong verdict, one
of them certifying a fix that had never happened. Every check below was run
against the pre-fix tree before it was kept — six fail in `hosting_php`, seven in
`scan_page_php`.

**A record whose group cannot be read no longer joins a group-scoped scan.** The
DAG filter tested `$dagFilter !== null && is_array($node) && dagOf($node) !==
$dagFilter` as one conjunction, so a record REDCap did not return as an array
failed the test and was *admitted*. The record then reached a report whose header
states it covers one group only, and its id was printed there through the
unread-record note. A group that cannot be established is not this group: the
record is excluded, the count of exclusions is stated, and no id is named. The
scan says `incomplete`, because records it could not classify are records it did
not cover. `tests/hosting_php.php` gained a `badnode` read shape for this — the
existing `nonarray` shape fails the whole read, so the branch had no test that
could reach it.

**A required-blank no longer claims a value was withheld.** In locations mode the
report shows a marker where a value exists and was withheld. The test for that
was whether the finding carried a `value` key — and the required path sets
`'value' => ''` unconditionally, so the key always exists and every
required-blank rendered `[withheld by policy]`. That is an affirmative false
statement, made on the one finding type whose entire content is that the field is
empty, and it is worse than the empty cell it replaced. The test is now whether
there is a value.

**`reportValue()` no longer defaults to showing everything.** A missing
`valueMode` fell back to `raw`, twenty lines below a docblock promising that
anything unrecognised is treated as the least disclosing option. `scanPlan()`
always sets the key, so nothing reached it — a default that is safe only because
nobody takes it is not a safe default. It falls back to `locations`.

**A rule on an instrument that is on no event now says so.** `hostContextsFor()`
drops every context for an instrument designated to no event, so the rule
produced no violation and, because nothing reached the evaluator, no rule problem
either: the scan certified a project containing a rule that had enforced nothing
since the day it was written. It is reported per host instrument, so a rule
spanning two forms is still checked on the mapped one. The check fails open — an
unavailable or empty instrument-event mapping is what a classic project returns,
and reading that as "no instrument is collected" would declare every rule dead.

**`?csv=1` no longer scans the project twice.** 1.8.5 replaced the second
exporter with a redirect, and landed it below the `$run || $csv` condition that
runs the scan. The deprecated route therefore scanned the whole project,
discarded the result unread, and redirected to a page that scanned it again.
No assertion about output could see it, because the output was identical; the
page mock now counts reads, and the route performs none.

**The screen and the file scrub the same bytes.** 1.8.5 removed NUL, SUB and ESC
in `csv()` only, so one stored value was sanitised on its way into the download
and passed through raw into the HTML table. Both now call one `scrub()`. Two
things surfaced while doing it: `ScanPageView` held a raw SUB byte inside the
comment explaining why SUB is removed, and writing the pattern with real control
bytes rather than `\x` escapes is the PHP 7.4 "Null byte in regex" fatal that the
7.4 matrix leg caught during 1.8.5.

**The Event column survives an unreadable event map.** Dropping the column is the
claim "every finding here is in the same event", and an unreadable map cannot
support it. All three routes to the longitudinal flag failed together, the column
was dropped anyway, and two findings in different events rendered as identical
rows. The column is now shown whenever the project cannot be proved
single-event; `event()` already fell back to the raw id.

**One explanation resolution per row.** The "What is wrong" and "Wording from"
columns are two views of one resolution and each walked the catalog chain
separately. The memo is on the template, never on the finished sentence: the
catalog is a data file, and a cache over the sentence would hand this row the
previous row's value the day an entry uses `{value}`. An authored message is
still returned verbatim, braces included.

### Still open, and why

The wargame's standing register lists four items this release does not close.
Three need a decision about scope rather than a patch, and are recorded here so
they are not mistaken for oversights.

- **Never-started instruments emit one violation per record.** Aggregating them
  into a collection-gap dimension changes `scanProject()`'s result contract and
  both exporters. It belongs with the untouched-form gate in the rebuild plan.
- **Design rights alone read forms the user cannot access.** `scanScope()` reads
  `hasDesignRights` and `group_id`; `getData()` carries no `userid`. Adding one
  changes what every scan sees, which is a deliberate change, not a patch.
- **The record list is still materialised before any budget check**, which is the
  rebuild plan's own subject.
- **`@UVALIDATE` rejects `message`.** Annotation-configured check-character rules
  are now the only rules with no wording channel.

### Verification

`hosting_php` 146 → 162 checks, `scan_page_php` 96 → 107. Full suite green on PHP
7.4 and 8.3 and on Node: 17 PHP files and 17 JS files, 0 failures.

## 1.8.5 — the rest of the battle-test list

**Control bytes no longer reach a cell.** Formula defusing already looked past
leading whitespace and a BOM, but nothing removed NUL, SUB or ESC from a value:
a NUL truncates the cell in several readers, `SUB` is end-of-file to some
importers, and ESC begins a terminal escape sequence for anyone who `cat`s the
file — so one value read differently depending on what opened it. TAB, CR and LF
are kept, because they are legitimate inside a quoted field.

**A sink that throws no longer escapes the scan.** The sink is a caller-supplied
consumer — a spool, a socket, a table. When it threw, the exception took the
whole result with it: no status, no incomplete list, nothing recording that the
project had not been examined, which is the one failure the contract exists to
prevent. The record is now named as unreportable and the sweep continues.

**One exporter, reached two ways.** The legacy `?csv=1` route emitted a
different schema from `pages/export.php` — unquoted columns, no value, no
explanation, no BOM, no `_INCOMPLETE` suffix — so two live formats answered the
same question differently and a consumer had to know which URL made its file. It
now redirects. The buffer teardown stays, because a `Location:` header is a
header like any other and would otherwise be ignored exactly as the CSV headers
were.

**Findings and labels come from one rule read.** A report resolved "Rule 12"
through a second, independent `getRules()` call and joined the two by array
position, so a rule added or reordered between them moved every label onto the
wrong finding, silently. The scan now carries the rule list its ordinals refer
to, and both pages resolve against that.

**A hidden choice is no longer filed as a wrong value.** The code was a legal
option when it was saved and the rule list changed under it — a design change
with existing data behind it, not a data-entry error, and it goes to a different
person.

**Unreadable label sources are stated on the page.** `degraded[]` recorded from
the start why a column had fallen back to raw ids, and nothing ever displayed
it, so an event id shown in place of a name was indistinguishable from data.

**The record list is sliced, not `array_chunk`ed** — that built a second copy of
every id up front and held it for the whole scan.

### The test-quality defect underneath several of these

`getEventNames()` and `getGroupNames()` answer two ways: called with an id they
return one name as a string, called without they return the whole map as an
array. The page mocks only ever returned the string, so `ScanDimensions` — which
needs the array — always saw nothing. `events` was therefore always empty and
`hasDags` always false, and the two assertions that a classic project shows no
Event column and a group-less project no DAG column passed **because the labels
were unreadable, not because of project shape**. Neither column had ever been
rendered by a test. That is the same defect class 1.6.3 fixed in the chunk
mocks, in a new place.

The mocks answer both shapes now, and the SHAPE section renders both columns for
the first time: a longitudinal project showing a named event, a classic one
omitting the column by shape, a project with groups showing the group, one
without omitting it, and an instrument label preferred over its machine name.

> One of my own fixes was PHP-8-only. The control-byte pattern was written into
> the file as REAL control bytes rather than escape sequences; PCRE2 tolerated
> it and 7.4 refused a NUL in a pattern, taking 18 checks with it. Caught by the
> 7.4 leg of the matrix, which is the entire reason it runs.

## 1.8.4 — a scan may only claim what the server can prove

The plan's central safety property, unmet since it was written: *"`complete`
means every in-scope record was stably validated at or beyond a recorded
source-change fence… If a reliable source fence cannot be proven, the strongest
terminal coverage state is `manifest-complete`; it must never render as complete
or clean."* `ScanCapabilities::policy()` computed exactly that cap, and **nothing
called it** — a correct, tested implementation of the module's own contract that
production never consulted, which is worse than not having written it, because
the suite reported the property as covered.

**The fence is now proved, not inferred.** `sourceFence()` returned available
the moment a table NAME matched a pattern — it never asked whether the table had
the columns a fence needs, whether this project had any rows, or whether the
ordering column was usable. `policy()` turns that answer into
`complete-through-fence` and `incremental = true`, so a name that merely looked
right licensed both. One bounded query answers it properly; a project with no
log history, a non-numeric ordering column, an unqueryable log or a throwing
probe are each reported as what they are.

**COVERAGE is now a separate axis from STATUS.** Status says whether the sweep
finished. Coverage says what finishing is worth on this installation. A run that
read every record on its opening list, on a server that cannot prove the project
did not move underneath it, is `manifest-complete` — and the green tick, the
green count and the unsuffixed filename are all withheld from it, with the
reason stated rather than the verdict simply missing.

Two ordering mistakes of my own, both found by probing rather than by reading:
the coverage verdict consulted `$result['status']` one line before status was
assigned, so every run came back `partial` and the tick was withheld from scans
that had earned it; and the early `nothingToScan` return carried no coverage at
all.

The page mock gains a `query()` that can answer the fence probe, so the tick is
reachable in a test and its absence means something. Without that, "no tick"
would pass for the wrong reason — the same trap the battle-test found in the
event and DAG column checks, where the mocks returned strings where arrays were
required and neither column had ever been rendered.

`tests/scan_capabilities_php.php` gains C-08: a proved fence, an empty log, a
non-monotonic ordering column, a silent module and a throwing probe, plus the
consequence each has for `maxCompletion` and incremental mode. The old fixture
reported a fence on a module whose every query returned nothing.

## 1.8.3 — the battle-test findings

An adversarial battle-test (`reports/scan-wargame-2026-08-17.md`) ran probes
rather than arguments and found six criticals the first review missed, plus
reproductions of what it had argued. A seventh is mine, found while fixing them.

**A clean project's export crashed.** The dimensions were built lazily inside
the sink callback, which never fires when there are no findings, so `$dims`
stayed null and the metadata block fatalled on `keyLegend(null)`. Downloading a
clean report returned a 500. This was introduced in 1.8.2 and no test caught it
because every export test uses data with a violation. Built eagerly now.

**A halted scan reported the manifest as the headline.** `stats['records']` was
set before the chunk loop and never revised, so a scan that stopped at the first
boundary printed "Scanned 400 record(s)" in bold and `| records 400` in the
export, with the truth in a bullet inside a warning box. The count is now what
was examined; the manifest size keeps its own name. The whole point of 1.6.4 is
that a stopped scan says so, and it was saying the opposite in larger type.

**Hashed-record-id mode leaked the raw ids.** `log-values = none` exists for
sites where the record id is itself identifying. Findings were hashed; the
`incomplete` notes naming the same records were not — and those are rendered on
the page and written into the CSV twice, for exactly the records a site is
chasing.

**A project-scope `@UVUNIQUE` was silently wrong under a DAG scope.** The scan
reads one group, so a duplicate in another group is invisible and the rule
reports nothing — with status `complete` and no note anywhere. The live
unique-check endpoint queries the whole project and would flag it, so the two
disagreed and the scan was both wrong and the one issuing certificates. It is
now reported as a rule that could not be evaluated.

**The dialog's Rule label and Message were discarded for check-character and
pooled rules** — the two kinds the module is named after. Both were read inside
the `constraint | required | unique` branch only. So the Rule name column added
in 1.8.0 was permanently blank for them, `MessageCatalog`'s first tier (the
author's own wording) was unreachable for them, and `docs/TESTING.md` told a
tester to verify a label that could never appear on the most common rule kind.

**Losing the HMAC key emptied the Record column.** `reportRecordId()` guarded
with a `catch`, but `hashedIdentifier()` returns null rather than throwing, so
the documented `[record id withheld]` fallback could never fire. Every finding
rendered with a blank Record cell — on screen, a table of violations with no way
to reach any of them.

**The export certified projects that enforce nothing.** `pages/scan.php` builds
its clean predicate from status, findings and rule problems; the export used
status alone. A project where every rule is a configuration error exported as
"No violations found." with no marker in the filename. One predicate now, and a
`_NOT-CLEAN` suffix for the case where the scan completed but the rules did not.

## 1.8.2 — the fifteen medium findings

The rest of the implementation review, grouped by what was actually wrong.

**Things the report silently dropped.** The reason code and the rule's kind were
folded away entirely: `issue` maps five rule types onto three words, and the
reason reached the reader only through the message catalog, whose first tier is
the author's own message and therefore wins for every finding of that rule. A
single-value rule carrying both a pattern and a check-character algorithm
produced identical rows for a format failure and a mistyped check digit. `check`
and `reason` are columns again.

**Withheld no longer looks like blank.** `reportValue()` returned null for
"policy says never", for "this finding has no value", and for an empty string
alike, so a locations-only report rendered an empty Value cell — exactly what a
genuinely blank required field renders. The column now shows
`[withheld by policy]`.

**Degradation nobody could see.** `ScanDimensions::degraded[]` was written in
four places and read in none, which made its own docblock untrue; the export
prints it. Two of those writers were also wrong. Column visibility came from
whether the label READ succeeded rather than from the project's shape, so an
unavailable `getEventNames` deleted the Event column from a longitudinal project
and two findings on the same field in different events rendered identically. And
a non-array `getGroupNames` return recorded nothing, so a failed DAG read was
indistinguishable from a project with no groups.

**CSV integrity.** Formula defusing inspected byte zero only, so a leading
space, tab, carriage return or BOM carried a payload straight to the spreadsheet
parser. The header row emitted labels rather than stable keys, so any wording
improvement would have broken every downstream consumer; it now emits keys, with
a `# columns:` line mapping them for a human. A clean scan produced a file with
no header row at all, and the trailer rows were shorter than the finding rows —
the header is unconditional now and the trailers are padded, so the file is
rectangular.

**A fatal path in the export.** The sink callback built the label snapshot
lazily on the first finding, which put `getRules()` and `Branching::resolve()`
on a path called from inside `scanRecord()`, where a throw escapes
`scanProject()` past both `try/catch` blocks and fatals with nothing recorded
about the project not being examined. It is built up front, the callback catches
its own failures and reports them in the file, and the page ends in `exit` so
nothing the router emits afterwards lands inside the CSV.

**Two independent reads of the rule list.** A finding cites a rule by ordinal,
and the report resolved that ordinal against a second `getRules()` call that was
not memoized. Anything changing the rule list between the two shifted every
ordinal, attaching every label and message to the wrong rule undetectably.
`getRules()` is now memoized per request — on success only, because a memoized
throw would be the H-05 mistake. Stable rule identity remains Tasks 5–6.

**Probes that proved nothing.** `schemaPrivilege` substring-matched `CREATE`, so
`CREATE TEMPORARY TABLES`, `CREATE VIEW` and `CREATE ROUTINE` all passed, as did
any database or user name containing the word; it parses the privilege list now
and accepts only a plain `CREATE`. `recordEnumeration` returned available when
two prerequisites existed without ever issuing a query — a gate that passes on
prerequisites is not a gate — and probes both sources for real. `sourceFence`
claimed a fence as soon as a log table name resolved, checking neither retention
nor the event taxonomy, which would have handed `complete-through-fence` to
nearly every installation the moment `policy()` is wired up; it refuses and says
what has to be verified first.

**Unique candidates.** Each held the raw value alongside a key that already
contained its hex form — roughly three times the bytes, project-wide, held to
the end, and even in locations mode where it can never be shown. The reportable
form is decided at collection time instead.

**The README overclaimed.** It said the download holds one row at a time. The
row buffer does; the scan behind it still accumulates the record list, the
unique candidates and one note per unreadable record, and the export spools the
whole report to disk before sending a byte. That is now stated as unfinished
work rather than implied to be solved.

## 1.8.1 — values are a decision, not a default

An implementation review against the rebuild plan (`reports/scan-implementation-review-2026-08-17.md`)
found seven blocking items in the 1.8.0 work. Five are fixed here; two are
recorded deviations.

**The value default is inverted.** 1.8.0 defaulted `scan-value-storage` to `raw`.
An External Modules dropdown stores nothing until its settings dialog is saved,
so `getProjectSetting` returns null on every project nobody has reconfigured —
which is all of them, on upgrade. That default would have switched every
existing installation from locations-only to full raw disclosure with nobody
deciding anything. The default is now `locations`, an unreadable or
unrecognised setting resolves to `locations`, and the modes carry the plan's
names: `locations` / `identifier-redacted` / `raw`.

**A reader's export rights now cap what the project chose.** Design rights are
independent of form-level access and of export rights in REDCap, and the scan
reads through `\REDCap::getData()` with a project id and no user, which bypasses
per-user rights entirely. A design-rights user with **No Access** on an
instrument and **De-Identified** export rights could therefore download raw
values for every field of every record. `data_export_tool` now sets a ceiling —
full data set for `raw`, de-identified or remove-identifiers capped at
redaction, anything else at locations-only — and the ceiling can only lower the
project's setting, never raise it.

**Zero records in scope is no longer certified clean.** `if (!$ids)` reported
`complete`, so a DAG filter that resolved but matched nothing rendered the green
tick over "Scanned 0 record(s)". That is S-03, the defect 1.6.2 exists to fix,
by a different route: 1.6.2 refused when the DAG *name* could not be resolved,
not when it resolved and matched nothing. The three causes — an empty group, an
export that did not carry groups, a name that disagrees with the exported label
— are indistinguishable from inside the scan, so the run reports incomplete and
says so.

**The export ran a different scan from the screen.** `pages/export.php` called
`set_time_limit(0)`, which sets `max_execution_time` to 0, which makes
`scanProject`'s deadline null and silently disables the halt guard added in
1.6.4. The screen could stop for time and report `incomplete` while the export
of "the same" scan ran on and reported `complete`. The call is gone.

**Three places still promised the report never shows a value** — the scan page's
docblock, the paragraph the operator actually reads above the table, and
`scanProject`'s own docblock. The README was corrected in 1.8.0; these were not.

### Recorded deviations from the plan

> **Task 1's disabling of the legacy scan is deliberately not done.** The plan
> says to refuse `run=1` and `csv=1` and show a notice until the durable path
> exists. The durable path is blocked on measurements that need a live server,
> and disabling the only working feature in the meantime leaves operators with
> nothing. The GET-triggered scan and both export routes stay live, reviewed and
> chosen rather than overlooked. `pages/export.php` is a third entry point added
> in 1.8.0 and is in the same position.
>
> **`ScanCapabilities::policy()` is still not consulted in production.** The
> module contains a correct, tested implementation of the completion cap and
> does not call it, so `complete` is still claimed with no source fence. That is
> the plan's central safety property and it remains unmet; it is listed here so
> the test suite's green does not read as coverage of it.

## 1.7.0 — findings can leave the scan as they are found

`scanProject()` appended every violation to one array and returned it whole.
That array is the scan's dominant cost — ~440 bytes a row, and the live project
measured in 1.6.4 produces ~49 rows per record — so it grows with the project
and nothing ever flushes it. Past a certain size the scan dies of memory
exhaustion, which is an uncatchable fatal: the process stops before the return,
the page renders nothing, and nothing records that the project was not examined.
1.6.4 put a guard in front of that wall. This release moves the wall.

The scan is now three pieces:

- **`scanPlan()`** — which rules are live, where each lives, what has to be
  read. The half that does not depend on the data, so a caller working through a
  project in slices computes it once rather than per slice. Its failures are
  fatal by nature, so they come back as one reason rather than mixed in with
  per-record notes.
- **`scanRecord()`** — every live rule against one record, unchanged. The
  whole-project state it needs, the unique candidates and the deduped rule
  problems, is threaded by reference; both are bounded by the RULE list rather
  than by the data.
- **`FindingSink`** — where violations go as they are found. `ArrayFindingSink`
  collects them exactly as before and is the default. `CallbackFindingSink`
  hands each row straight on and keeps none. `CountingFindingSink` keeps only
  the count, which is the cheapest honest answer to "how many would this project
  produce".

**`scanProject()` keeps its signature and its return shape.** Every existing
caller and all 26 call sites are untouched; the sink is a fourth, optional
argument. `stats` gains a `violations` count for everyone, so a streaming caller
can still say how many findings there were — "no violations" must never be
inferred from an array that was simply never filled (M-02).

Only violations stream. Rule problems are bounded by the rule list and
`incomplete` notes by the number of unreadable records, so both stay on the
returned result where every caller and test already reads them.

`tests/hosting_php.php` gains the SINK section: **107 checks total**, and the
existing 70 pass unchanged — which is exactly the trap, because passing proves
the ARRAY path is unchanged and says nothing about the streaming one a large
project will actually use. So four scenarios — ordinary findings, the
whole-project duplicate tail, a record that cannot be examined, and a project
with nothing live — each run through both sinks and every field of the result is
compared. That is the same differential shape already used to stop the PHP and
JS condition engines drifting apart.

> `uniqueGroupKey()` was listed for this release and is **not** extracted. Its
> purpose is to let an in-memory and a durable path share one key construction,
> and there is no durable path yet; pulling it out now would be a second caller
> that does not exist. It goes in when persistence does.

## 1.6.4 — the scan stops on its own terms

Measured on a live REDCap 17.0.6 project rather than estimated: 39 records, 329
rules, 1,914 violations, **~20 seconds warm** — and the scan reported itself
incomplete on both runs, because one record with a hyphenated id was requested
and not returned. Twenty seconds for thirty-nine records is roughly 0.5s per
record. A project of four thousand does not finish inside a default execution
limit, and the module had no idea: a repo-wide grep for `set_time_limit`,
`max_execution_time`, `memory_get_usage` or `memory_limit` returned nothing.

Both limits kill PHP with an **uncatchable fatal**. The process stops before
`scanProject()` can return, the page renders nothing, and nothing anywhere
records that the project was not examined — no status, no `incomplete` entry,
just a blank screen indistinguishable from a dropped connection. That is the one
failure the whole status contract cannot express (M-03), and it is now the
*expected* exit on a real project rather than a pathological one.

The chunk loop takes a budget: 75% of `max_execution_time`, 70% of
`memory_limit`. Crossing either stops the sweep, records how many records were
not checked, and leaves the status `incomplete`. It is checked **between chunks
and nowhere else** — stopping part-way through a record would leave it
half-examined with nothing written down, which is the silent skip the guard
exists to prevent (H-05). A limit that cannot be read imposes no cap at all,
because a guard that fires on a misparse would stop healthy scans and report
them as incomplete.

A short run also under-reports **duplicates** specifically, since uniqueness is
the one check that needs the whole project. That is a wrong negative rather than
a missing row, so it gets its own sentence in the report instead of hiding under
the general warning.

- The record-list pre-read no longer falls back to exporting **every rule field
  for every record in one unchunked call** when `getRecordIdField()` is
  unavailable. That put the whole project in memory before a single record had
  been examined and defeated the chunk loop entirely. REDCap's first
  data-dictionary field *is* the record identifier, so it is derived from there;
  only if that also fails does the scan refuse, and say why.
- `$idData` is released once the id list is built, and each chunk's rows before
  the next read allocates. Previously both were held to the return.

> The Tier 1 hoists planned for this release — memoizing `Logic::parse` and the
> check-character pattern analysis — were **dropped on the measurement**. They
> were costed in single-digit seconds at four thousand records against a budget
> we now know is exceeded roughly sixtyfold. 39 records x 329 rules x ~1 context
> is ~12,800 rule evaluations in 20 seconds, or 1.5ms each; nothing in a regex
> or a date comparison costs that, so the time is structural and the hoists
> cannot reach it. Where it actually goes is being measured before any more of
> it is optimised.

`tests/hosting_php.php` gains the H-08 and H-09 sections: 70 checks total, 17 of
which fail on 1.6.3. The halt decision and the byte-size parser are driven
directly rather than through the ini, because making PHP enforce a real
execution limit inside a test kills the test process, and `ini_set` refuses any
`memory_limit` below current usage — a test that went through the ini would
quietly assert against whatever the limit already was.

## 1.6.3 — the chunking tests could not fail

No behaviour change. This closes a hole in the test suite that would have hidden the next release's
work, which is why it lands before that work and not after it.

`scanProject()` reads records in chunks: `array_chunk($ids, $chunkSize)` and then one
`REDCap::getData(['records' => $chunk, ...])` per chunk. Both test mocks ignored
`$params['records']` and returned the whole project on every call — `tests/hook_php.php` returned
`self::$data` outright, and `tests/hosting_php.php` filtered on `fields` only. So the one existing
chunking test, `scanProject(149, null, 1)`, proved that the loop ITERATED and nothing whatsoever
about which records each iteration asked for. A scan that requested the wrong slice every time, or
the same slice three times, still saw every record and produced identical findings.

Both mocks now honour `records`. The record list is read without that key, so the pre-read is
unaffected; only chunk reads narrow.

Nothing in the module was wrong — the suite stayed green. That is worth stating precisely, because
"we changed the mock and nothing broke" is not evidence that the mock now matters. A mutation
answers it: with the chunk read rewritten to request `array_slice($ids, 0, 1)` instead of `$chunk`,

- against the OLD mocks, **1** check failed, and it was one of the new ones added here;
- against the fixed mocks, **7** failed, six of them assertions that already existed — H-03's
  cross-instrument duplicate, H-04's once-per-record rule, and both L-01 sanity controls.

Those six were written to defend correctness properties that a wrong-slice batch read violates, and
until now none of them could see it.

`tests/hook_php.php` gains five checks that read what the chunk reads actually asked for — one
chunk read per record, one record per chunk, every record covered exactly once, one unfiltered
pre-read — plus the differential property that chunk sizes 1 and 500 produce identical findings and
status. That last one is the invariant a batched scan will have to keep, so it is pinned now while
it is still cheap to check. 283 checks total.

## 1.6.2 — the scan page gets a test, and stops certifying scans it never ran

Found by reviewing the validation scan for a project expecting 100,000 records. `pages/scan.php`
turned out to be the only PHP in the module that CI never linted, the package never asserted, and no
test ever executed — and it could not *be* tested: it declared `uv_h()` and `uv_csv()` as
namespace-level functions, so a second include in one process was a fatal redeclare.

Four defects, three of which the page could hide because nothing was watching it:

- **An unresolvable Data Access Group certified a scan of zero records.** A DAG-bound user whose
  group name could not be resolved got an `'__unresolvable__'` sentinel. It matched no record, so
  the scan read nothing, reported `'complete'`, and rendered the green **✓ No violations found** —
  a clean bill of health for a project it never examined. The downloaded CSV was worse: with the
  status `'complete'` it carried no `# INCOMPLETE SCAN` banner at all. The conservative intent was
  right; the outcome inverted it. There is no scope, so there is nothing to certify: the page now
  refuses. This is M-02 in a place M-02 had not been looked for.
- **The rights probes failed open.** DAG confinement was gated on
  `method_exists($user, 'getRights')`. The framework serves methods through `__call()`, for which
  `method_exists()` answers false — the same probe that silently disabled `@UVUNIQUE` in production
  in v1.4.0 while every mocked test passed. A false answer here skipped the DAG block entirely, left
  the filter null, and let a DAG-bound user scan and display every other group's records.

  Whether that fires on a given REDCap build depends on whether `ExternalModules\User` declares
  those methods or proxies them, which cannot be determined from this repository — the framework
  source is not vendored, and every `TestUser` stub in `tests/` declares them for real, so no test
  here can tell the two apart. That is exactly the blind spot the v1.4.0 postmortem describes.
  Treated as a live fail-open on that basis rather than argued down.

  Every `method_exists` probe on a user object is now `is_callable`, not just the two on the scan
  page: `redcap_module_link_check_display` (fails closed, hides the menu link) and the two
  entitlement probes behind cross-form `@UVASSERT` (fail closed into the
  `\REDCap::getUserRights()` fallback) carried the same defect at lower severity. Separately,
  `getRights()` returns a
  **project-keyed** array on some builds, where `$rights['group_id']` is simply unset and reads as
  "not confined" — the same leak by a different route. The page now reads through that shape, and
  refuses outright when scope cannot be established rather than assuming there is none.
- **The CSV was not a CSV.** `config.json` sets `"show-header-and-footer": true`, so REDCap emits
  its entire page before this file runs and the `header()` calls were ignored. A downloaded report
  was ~3,000 lines of HTML with the data starting at line 1,089 — unusable in Excel, and the reason
  this release exists. The buffered chrome is now discarded before the headers, and the rows are
  written straight to `php://output` instead of being accumulated as an array of lines and then
  imploded into one string: the report used to exist three times over in memory before a byte was
  sent.
- **The repeat-metadata cache answered a question it was never asked** (H-07, and H-02 for the sixth
  time). `repeatingFormsForEvent()` has two sources: a whole-event map, and a per-form probe used
  when the build does not expose the map. The per-form answer describes only the forms it was
  handed, but it was cached under a form-independent key — and in the scan, `hostContextsFor()` asks
  about a single host form *before* `contextResolution()` asks about the whole read set. The
  one-form answer was therefore served to the all-forms caller, and every form it had not asked
  about read as non-repeating. An instrument that repeats but has no instances yet then resolved as
  a plain blank, and the scan reported a **hard-blocking violation against a value it had never
  read**. The two sources now have two caches. The deliberate null fall-through is kept: a source
  that could not answer must not harden into a permanent verdict (H-06).

The rendered violation table is also capped at 1,000 rows — it was one `<tr>` per violation, which
is ~25 MB of markup on a 4,000-record project. The count beside it is **not** capped, so a truncated
view can never read as a smaller problem than the scan found, and the CSV still carries every row.

`uv_h()`/`uv_csv()` are now `ScanPageView::h()`/`ScanPageView::csv()` in `php/ScanPageView.php`.
`pages/scan.php` and `php/ScanPageView.php` join the CI lint list and the package assertion.

Two smaller things the CSV rewrite needed. If an output buffer cannot be deleted — one opened with
a callback, or without the erasable flag — the rows would simply be appended to the chrome still
sitting in it, reproducing the same hybrid silently; that case now refuses alongside the
already-flushed one. And the per-form probe cache key joins form names with `\x1F` rather than a
comma, for the same reason the unique group key avoids printable delimiters (L-01).

`tests/scan_page_php.php` is new — the page's first coverage: 54 checks, 13 of which fail on 1.6.1
with the helper refactor applied but the rights and DAG fixes reverted, including both cases that
print another group's record ids. It asserts the CSV headers fire with *nothing* already buffered,
which is the actual defect rather than its symptom, and it drives the CSV in a subprocess because
that path ends in `exit`. `tests/hosting_php.php` gains the H-07 section: 50 checks total, 3 of
which fail on 1.6.1 — one naming the mechanism and two the harm.

## 1.6.1 — a blank field is not a failed read

Found on a live REDCap 17.0.6 project while testing the 1.6.0 deployment, not by a test.

A same-form rule — both operands on the page being rendered, `blockSave:"hard"` — shipped as
`["const", false]` with `deferred: true` and the reason *"reading its saved value failed"*.
Nothing had failed. Both fields were simply **blank**. Entering `5` against a minimum of `10`
produced no verdict, no outline, and saved cleanly. Saving once so the fields held values made the
same page validate and block correctly, which is what identified the trigger.

REDCap omits a blank field from `getData` output, so a record whose every REQUESTED field is blank
comes back with **no node at all** — and `readValues()` read that absence as a failed read. This is
the same principle the per-field default already rests on ("absence is not, by itself, unresolvable"),
applied one level up: it was right for fields and wrong for the record node.

Two changes, because the fix must not reopen H-04 — a read that genuinely fails still must not be
judged as blank:

- The **record id field is requested alongside** the caller's fields. It is stored for every existing
  record and is never blank, so a returned node becomes a positive fact rather than an inference. It
  also keeps the `repeat_instances` buckets in the result, which is what `resolveOne()` needs to tell
  a genuine blank from a value on another repeating instrument — without them, a blank cross-repeat
  reference resolved as a plain blank.
- A record still absent is then read by the shape of the result: an **empty** result means REDCap
  holds nothing for this record, so every field is blank and every state stays `ok`; a result
  carrying **other** records but not the one asked for is anomalous and stays `unreadable`, as does a
  non-array result.

Scope of the defect: an existing record where *every* field referenced by that page's rules was
blank — typically the first pass at a form on a record created elsewhere. New records were never
affected (REDCap passes no record, so no read happens), nor were pages whose rules reference a mix of
blank and filled fields. The post-save audit was unaffected throughout, because it runs after the
write when the values exist; it logged the violation the browser had failed to block.

`tests/hosting_php.php` gains the H-06 section: 10 checks, 6 of which fail on 1.6.0, including both
contrast cases that must keep deferring.

## 1.6.0 — cross-form `@UVASSERT`

> The first cut of this release (local tag, never pushed) was reviewed and rejected: cross-form
> `@UVASSERT` was correct only inside a narrow same-event, non-repeating envelope, and outside it
> produced false passes, false failures and false audit entries. Nine findings were filed; all
> nine were independently reproduced with executable probes before anything was changed. The
> sections below fold those fixes into 1.6.0 rather than shipping a broken tag and superseding it.
>
> Two further adversarial reviews of the repaired tree followed, each rejecting it again. The
> second found the paths that had not been moved onto the shared resolver; the third found that
> having a shared resolver was not enough, because nothing said which CONTEXTS a rule belongs to —
> see *Rules are evaluated where they live* below. Every finding of all three rounds is folded in
> here, and `tests/hosting_php.php` locks the third round's scenarios (21 of its 32 checks fail on
> the tree that was reviewed).

### Rules are evaluated where they live

The module knew how to resolve a reference *for a given context*; nothing decided which contexts a
rule belongs to. Each caller therefore chose its own, and each chose wrongly in a different way:
the scan ran every rule in every context of every record, and the save audit's reverse-dependency
pass ran a dependant in every same-event context of the record it had just read. The symptoms
looked unrelated but were one defect:

- a populated field on a repeating form reported **blank**, because the rule was also evaluated in
  the record's base row;
- a field collected only in event 1 reported **blank in event 2**;
- one rule reporting **both** "unconfigurable" and a hard violation, for one record;
- a base-form violation logged **four times** — once per unrelated repeat row of an unrelated
  instrument — and attributed to instruments the rule has nothing to do with;
- two records whose composite unique key lives on an independently repeating form reported as
  **duplicates of each other**, because unresolvable parts of the key were substituted with `''`.

`ruleHostForms()` locates a rule from the data dictionary and `hostContextsFor()` returns the
contexts that form actually occupies in a record — answered from the same signals `resolveOne()`
uses, so the two cannot drift. A base form is evaluated once per event it is mapped to; a
repeating form once per instance; a repeating event once per event instance; a form not designated
for an event is not evaluated there at all. The scan, the save audit's dependency pass and the
unique aggregator all go through it. A rule whose field cannot be located on any instrument is
**reported**, not evaluated somewhere hopeful.

The unique aggregator also runs its `when`, branch selectors and composite `uniqueWith` fields
through the resolver: an undefined pairing is refused with a stated reason instead of keyed as `''`.

### A settled condition is a snapshot, not a fact

A condition whose operands are *all* off-page was folded to a bare `["const", …]` and shipped with
its configured **hard** block intact. That constant is page-load truth: a stale `false` blocked a
valid save with no way out, and a stale `true` silently accepted an invalid one. The fold now names
the fields the constant was read from, which is what makes the rule advisory.

The same treatment now covers the applicability **gate** and branch **selectors**, not just the
assert. A stale `when` switches a rule on or off, and a stale selector decides which branch runs —
both are exactly as wrong as a stale verdict, and both previously kept the block.

### A scan may certify only what it actually read

Three more ways a scan could claim completeness it had not earned:

- the dictionary read failing while one settings rule survived — every annotation rule silently
  vanished from the list and the survivor was scanned and reported `complete`. Dictionary success
  is now established independently of whether any rule was found, and the scan cannot proceed
  without it (a rule cannot be located on an instrument otherwise);
- a record returned by REDCap with no event rows at all — zero contexts is not zero violations;
- rule **discovery** throwing, which escaped `scanProject()` entirely and produced a PHP error
  page rather than a scan result.

The scan page no longer colours an incomplete result green, offers its evidence CSV for every
executed scan rather than only when violations were found, and exports rule problems and
not-scanned reasons alongside the violations.

### A rule that stops checking says so, even with no branch to show

When every branch of a rule was deferred and there was no fallback, no variant was active and the
client fell straight through to its inert path — clearing the field silently, with the reason the
server had built for exactly this case discarded. The rule-level notice is now rendered whenever
zero variants are active *because* the rule was deferred, across all five validator kinds. An
ordinary "no branch applies here" is unchanged.

### Cross-instrument checks are ADVISORY

An off-page value is read once, when the page is built, and nothing can refresh it while the page
is open. A concurrent edit on the other form therefore makes the verdict stale — and a stale
verdict that PASSES is silent, while a stale one that FAILS was a dead end. `redcap_save_record`
runs after the write and can recover neither.

A snapshot no longer drives a save block, at any `blockSave` setting. Cross-instrument rules give
live feedback as you type, name the field they were compared against and when it was read, and the
post-save audit and Validation scan are the enforcement record. Same-instrument rules are
unchanged: both sides are live in the DOM, so nothing there is a snapshot.

### One resolver, shared by the browser, the audit and the scan

The form hooks, the save audit and the scan each worked out where a referenced value lived, and
disagreed: the scan reported a hard violation for data the save path called unconfigurable, and
neither noticed a value on a different repeating instrument when that value happened to be blank.
`resolveOne()` is now the only place that decides, and all three call it.

Ownership comes from **metadata**, never from whether a value happens to be present. REDCap omits
blank fields from `getData` output, so "the field's key is in this repeat row" answers *does it
have a value*, not *does it live here* — reading ownership off that made a blank field on another
repeating instrument look like a resolved blank. Ownership now comes from the dictionary plus
whether that form repeats (`getRepeatingFormsEvents`, then `isRepeatingForm`), with repeat-bucket
presence as a third signal; any one of them saying "repeats" is enough to refuse the pairing.

### An unresolvable branch selector no longer elects the fallback

A false `when` merely leaves a plain rule inert, but for a branched rule it **activates** the
fallback, which then enforced — flagging the field, blocking the save, and logging a violation of a
rule the designer never meant to apply. Worse, client and server picked differently: the browser
could show "OK, save allowed" while the same save logged a violation of a *different* branch.
Branch selection now consults the resolution first and refuses the whole decision if any selector
is unresolved. This is shared machinery, so it covered `@UVREQUIRED` too — that factory had no
notion of deferral at all and now honours it.

### A scan that did not finish cannot look clean

`scanProject` returns `complete` / `incomplete` / `failed`. A chunk that fails or throws, a record
that was requested but not returned, a record-list read that fails, and a dictionary failure are all
recorded instead of skipped in silence. The page shows a banner and refuses the green tick, and the
CSV carries an `# INCOMPLETE SCAN` header — a downloaded "0 violations" from a partial pass would
otherwise circulate as a clean result.

### Ordering is defined only within a domain

Choosing the comparator per PAIR made ordering non-transitive: `"2" <= "10"`, `"10" <= "1e1"` and
`"2" > "1e1"` were all true at once, because `1e1` fails `NUM_RE` and fell to byte order. Ordered
comparisons now require both operands in the same domain — both numeric or neither — and are false
otherwise, whichever way round they are asked, so no cycle can form. Equality is untouched. Blank is
exempt: it is absence, not a rival domain, so `[end_date]>=[start_date]` with `start_date` not yet
entered still passes rather than inventing a violation.

Verified independently: 4374 verdicts across 27 operand shapes, **0 PHP/JS disagreements**, and
**0 ordering cycles** across 19,683 triples.

### Resolution is now three-state, not "value or blank"

Four findings (H-01, H-04, M-01, M-03) had one root cause: `readValues()` could not distinguish
**"resolved to blank"** from **"could not be resolved"**. Both arrived as "absent from the value
map", which `Logic::operandValue()` renders as `''` — so the module confidently validated against
a value it had never read. It now reports one of four states per field:

| state | meaning |
|---|---|
| `ok` | located; the value may legitimately be empty |
| `missing` | the field's form is not designated for this event (`M-01`) |
| `ambiguous` | the field lives in a **different repeating instrument** (`H-01`) |
| `unreadable` | `getData` threw, returned a non-array, or the record was absent (`H-04`) |

Anything other than `ok` means *no answer*: `fold()` refuses to bake it, marks the rule
`deferred`, and records **why**. The browser states no verdict and never blocks; the save audit
and the Validation scan skip the rule and emit an `unconfigurable` note naming the field and the
reason, instead of logging a violation for correct data on every save and every scan. The guard
covers the `when` gate as well as the `assert` — a gate evaluated against a value that was never
read turns a rule silently off, which is no better than turning it silently on.

`unreadable` is stronger still: an empty value map is indistinguishable from "every field is
blank" for **every** rule kind, not just constraints — `@UVREQUIRED` would report a populated
field as blank and a check rule would pass an invalid ID — so a failed read aborts the whole
audit for that save with a logged error rather than auditing data the module does not have.

A **genuinely saved-blank** reference still resolves `ok` and still bakes as `['lit','']` — that
distinction is the whole point, and it is pinned by tests.

**Cross-repeating-instrument references are refused, not guessed.** Instance 3 of one repeating
form has no defined counterpart in another; REDCap itself requires explicit
`[instrument][instance]` smart variables to cross that boundary. Guessing by instance number
would be silently wrong whenever the two forms are not created in lockstep, and indistinguishable
from a real violation. Still fully supported: repeating → non-repeating, the base event row, two
fields on the **same** repeating instrument, and repeating **events**.

`missing` is derived from the project's instrument-event mapping — a positive fact — never from
mere absence of data, which is just a blank. Where the mapping cannot be established the module
does **not** claim `missing`, which fails open to previous behaviour rather than deferring rules
wrongly.

### Editing the referenced form is no longer unguarded (H-02)

A cross-form constraint lives on the instrument carrying the tag, so breaking the relationship by
editing **only the referenced side** was completely silent: that form installs no client
validator, and the audit's instrument scope excluded the dependent rule. `redcap_save_record` now
also audits **reverse dependencies** — rules whose own field is not on the saved instrument but
whose `assert`/`when` references a field that is. Scope is widened per-rule only, so **PER-001
still holds**: an unrelated instrument with no dependants reads no data and audits nothing, which
its test asserts explicitly.

### Numeric comparison is exact decimal, never float (H-03)

`9007199254740992 = 9007199254740993` returned **true** in both runtimes, so the documented
`@UVASSERT="[id]=[id_confirm]"` recipe accepted two different identifiers. Every numeric-looking
operand was cast to IEEE-754, losing precision above 2^53 and on long fractions. `Logic::decCmp`
and its twin `QRID_whenDecCmp` now compare decimal strings exactly — no float, no `bcmath`, no
`BigInt`. Documented equivalences are unchanged (`02` = `2`, `2.50` = `2.5`, `.5` = `0.5`,
`-0` = `0`), and values `NUM_RE` rejects (`1e3`, `0x1F`) still take the string path as before.

### Blank means the same thing on both sides (M-04)

The browser went inert on any JS-trimmable host value while the server only short-circuited on
exact `null`/`''`, so a whitespace-only entry showed no verdict yet logged a violation. Both now
use the charlist the two evaluators already trim with before comparing (`" \t\r\n"`).

### A stale snapshot is now explicable (M-02)

Off-page operands are resolved once, when the page is built. If someone edits that form in
another tab the verdict here goes stale, and a wrong **hard** block was a dead end with no
explanation. A failure now names the field it was compared against and says the value was read
when the page was opened, so the user can reload. Survey respondents still get generic wording.

### A deferred rule now says why

The reason a rule stopped checking was built on the server and thrown away: nothing in the engine
ever read `deferredWhy`, because a deferred rule short-circuits before any message is composed. A
rule that goes quiet with no explanation is the same silent failure the reason exists to prevent,
so staff data-entry forms now show it as a neutral notice — never a pass/fail verdict, never a
block. Survey respondents still see nothing: the reasons name other instruments and fields, and a
respondent cannot act on a design problem anyway.

Reasons are attributed **per rule**. The first cut collected them page-wide and attached the whole
list to whichever rule deferred first, so that rule was blamed for fields its condition never
mentioned while the rule whose problem it actually was got nothing.

### Deferred rules are DETECTION, not enforcement (H-05)

`redcap_save_record` fires **after** the write — its own docblock has always said so — and cannot
prevent persistence by any channel. The previous release notes and documentation called the
deferred path "enforcement" and claimed "deferring costs live feedback, never enforcement". That
was materially false: for a survey respondent, or a user without rights to the referenced
instrument, a `blockSave:"hard"` rule is demoted to `off`, the invalid value **is written**, and
the audit logs it afterwards. Every such claim across README, the user guide and the action-tag
examples has been rewritten to say plainly: the save is accepted, the audit records it, the scan
can find it later.

---

### The original 1.6.0 change, for context

A constraint whose `assert` referenced a field on **another instrument** was folded whole to a
boolean at page load, freezing the verdict against the **saved** value of the field the user was
about to type into. `Logic::fold()` did this deliberately — shipping the other form's value would
reopen SEC-005 — but the consequence was never measured, and it is wrong in **both** directions:

- The asserted field **blank** at load folded `"" >= "…"` to `false`, so typing a **correct** value
  produced an error that **hard-blocked the save** and that no amount of retyping could clear.
  Cross-form data entry was impossible.
- A value that was **valid** at load froze to `true`, so it could then be replaced with anything at
  all and the browser still showed "OK" and let the save through.

Both reproduced on live REDCap 17.0.6 (pid 149, `umt_offref` → `uht_code`): the deployed module
shipped `assertAst: ["const", true]` and a deliberately wrong value showed "✓ OK.".

**The fix.** A comparison mixing a live and an off-page reference is now kept **live** by replacing
the off-page ref with a `['lit', <value>]` operand — a node the parser already produces for the
designer's own literals, so both evaluators and the ref-collector handle it unchanged and the
browser watches only the field it can actually see.

That value is baked in **only when the viewer is already entitled to read it**
(`disclosableFields()`): data entry only — never a survey page — an authenticated username, and
REDCap form-level rights to the referenced instrument. Every gate fails **closed**; a field the
viewer may not read discloses nothing, exactly as before. This is the same information REDCap's own
branching logic already ships to the page.

When the value is **not** disclosable the old fold stands and the rule is marked `deferred`: the
client states **no verdict and never blocks** (a stale verdict is wrong both ways, and a frozen
`false` blocking a correct entry is the bug above), while `redcap_save_record` still enforces the
constraint and logs any violation as `type: constraint`. Deferring costs live feedback, never
enforcement.

- `php/Logic.php` — `fold()` takes `$disclosable` and reports `$frozen`.
- `UniversalValidator.php` — `disclosableFields()` / `userFormRights()` / `currentUsername()`;
  `foldRuleConditions()` threads the page context and marks deferred rules (branches included).
- `js/engine.js` — `deferred` joins `DEFAULT_KEYS`; the constraint factory forces `blockSave` off
  and states no verdict for a deferred rule.

**Rights are read through the framework-native `User::getRights($pid)` first.**
`\REDCap::getUserRights()`'s FIRST parameter is the user list, not the project id, so
`getUserRights($pid)` would silently return rights for a user named after the pid — the feature
would go quietly inert on a real REDCap while every mock passed, exactly how `@UVUNIQUE` shipped
dead in 1.4.0. The static is only a fallback, and is called with **no arguments** so the parameter
order cannot be got wrong, then filtered by username here.

Tests: `tests/crossform_php.php` (new, 41 checks) covers the entitled path, both un-entitled paths,
three fail-closed paths, read-only rights, script-breakout of a hostile baked literal, that a
deferred rule is still audited, **both rights sources reaching the same verdict**, and that a
pid-keyed rights table grants nothing. `tests/crossform_adversarial_php.php` (new, 44 checks)
red-teams the edges: checkbox refs, `$frozen` escaping and/or/not nesting, a condition mixing a
disclosable and a non-disclosable ref, per-branch deferral, a frozen `when` with a live assert,
condition-text de-duplication, empty values, repeating instances, unknown refs, and the other four
rule modes. `tests/constraint_dom_js.cjs` gains 22 checks (live cross-form contract, the deferred
contract, per-branch deferral, and mode composition). `tests/when_fixture.json` gains six
cross-runtime cases pinning the `['lit', …]`-substituted operand.

Every gate was mutation-tested — survey gate, rights level, fail-closed catch, `$frozen`,
the disclosable check, the literal substitution, `deferred` in `DEFAULT_KEYS`, and the client
`deferred` short-circuit — and each mutant is caught by at least one check.

**Deploy both `UniversalValidator.php` and `js/engine.js`.** The deployed engine ignores `deferred`
(verified live), so a PHP-only deploy fixes the entitled path but leaves the un-entitled path
hard-blocking as before.

Docs updated for the new capability and the two limits: the `@UVASSERT` and `when` sections of
`README.md`, the `@UVASSERT` summary / `when` semantics / "Referencing a field on another
instrument" recipe in `docs/action_tag_validation_examples.md` (which now separates the two
comparison shapes — off-page-vs-literal still settles at page load, off-page-vs-on-form is live),
and a new cross-instrument entry in the `docs/USER_GUIDE.md` FAQ. Every `@UVASSERT` condition
printed in the docs was re-parsed with the module's own dialect parser (88 conditions, 0 errors).

Still **not** supported, and now stated plainly rather than failing silently: a reference to a field
on **another event**. `readValues()` scopes `getData` to the hook's `event_id`, so an off-event ref
reads `''` and the assert passes — in the browser *and* in the audit. Keep both fields in one event.

## 1.5.8 — hardening from an adversarial red-team of the 1.5.3–1.5.7 fixes

A red-team / wargaming pass over every 1.5.3–1.5.7 change (each candidate independently
refutation-tested) found six real defects in those fixes; all are fixed here.

- **F1-1 (the F1 ReDoS gate).** The bounded-quantifier stage two-b run was ended by ANY `choices<2`
  token, so a bare atom of the SAME class as the surrounding repeats reset the product mid-chain:
  `[0-9]{1,20}` ×4, a lone `[0-9]`, then `[0-9]{1,20}` ×4 passed the gate (two 4-factor runs, each
  under the budget) yet froze the browser (~9 s at 44 chars). A run now ends only at a genuine split
  — an UNBOUNDED quantifier or a class DISJOINT from the run — and an overlapping fixed atom bridges
  on (choices 1); the run's class is tracked forward so a bridging chain is measured whole.
  Twinned JS + PHP.
- **F2-BYPASS-01 (the F2 dialect guard).** The guard missed `\x{...}`, the brace-form sibling of
  `\u{...}` (PCRE `/u` reads `\x{41}` as 'A'; the browser without the `u` flag reads it as `x{41}` =
  41 x's). `\x{` is now rejected alongside `\p{ \P{ \u{ \k<`, in all three sites.
- **F2-OVERREJECT-02.** The same guard used naive substring scans and wrongly rejected a legitimate
  literal-backslash pattern like `\\u{2}`. It now strips escaped-backslash pairs first, so only a real
  `\`-escape is caught. (Shared `usesUFlagEscape` / `QRID_uFlagEscape` helper.)
- **F4-DAG-01 (the F4 filterLogic narrowing).** For a dag-scoped rule, the narrowed live query dropped
  the current record from the result, so a no-DAG acting user's DAG could not be resolved and the
  check silently degraded to project scope, falsely flagging a cross-DAG "already used". Narrowing is
  now skipped for dag scope (the full scan resolves the DAG correctly); it still applies to
  project/event scope.
- **L01-UTF8-COLLAPSE (the L-01 scan key).** `json_encode` with `JSON_INVALID_UTF8_SUBSTITUTE`
  collapsed distinct invalid-UTF8 values to U+FFFD, so two different stored values could read as a
  false duplicate in the scan (while the byte-exact audit did not). The scan key is now a lossless
  `bin2hex` join.
- **UV-1553-01 (the M-05 scan transparency).** The config-error notices were attached only on the
  normal path, so a scan of a project with zero scannable records (empty/new project, a DAG with no
  records, a transient read failure) dropped them and implied a clean project. They are now attached
  before those early returns.
- **Tests.** `tests/risky_patterns.json` gains the F1-1 reset-trick (risky) + disjoint-separated
  controls (safe); `annotation_php` 144→146 (`\x{}` rejected, literal-backslash accepted); `hook_php`
  273→278 (F4-DAG-01 dag-vs-project narrowing, invalid-UTF8 non-collapse, zero-record config-error
  surfacing). Full JS + PHP 7.4 / 8.3 suites green. The F5 concerns from the same review were verified
  to be defense-in-depth / deployment-dependent and left as documented.

## 1.5.7 — sessionless rate-limit tier and a pooled-ambiguity guard (F5, M-03)

- **F5 — the unauthenticated throttle now bounds a sessionless flood.** v1.4.1's throttle counted
  only in `$_SESSION`, so a cookieless (or cookie-rotating) caller — the actual sessionless vector —
  was never counted. `surveyRateLimited` now has two tiers: a per-session window for a caller that
  carries a session (a normal survey respondent, unchanged), and, when there is NO session, a
  per-PROJECT sliding window (600 / minute) in a single hard-capped, self-pruning system setting.
  Legitimate respondents carry a session and never reach the project tier, so it adds no write load
  or false throttling to normal traffic; both tiers fail open. This bounds call VOLUME; F4 (1.5.6)
  bounds per-call cost, and the survey opt-in stays off by default and refused on Identifier fields.
- **M-03 — reject an ambiguous regex-only pooled count.** A regex-only pooled field (algorithm
  "none", so no check character to disambiguate a split) with a VARIABLE ID length and an
  `expectedIds` count is inherently ambiguous — a run can divide into different numbers of members,
  so the parser would pick one division and could misreport the count. That combination is now a
  config error naming the fix (a single exact length, drop `expectedIds`, or a check algorithm, which
  disambiguates by verification). Check-mode and single-exact-length configs are unaffected.
- **Tests.** `tests/annotation_php.php` 141→144 (M-03 error + two controls); `tests/hook_php.php`
  270→273 (F5 per-project budget throttles a sessionless caller at the cap; a fresh caller is
  answered and recorded). Full JS and PHP 7.4 / 8.3 suites green.

## 1.5.6 — bound the live uniqueness query (F4)

- **F4 — the live endpoint no longer exports the whole project on every call.** `findCollision` on
  the unauthenticated (survey) uniqueness path — reachable repeatedly by anyone once a field is
  opted into survey checks — read every record's value for the checked field(s) on each request, so
  a scripted walk of an ID space amplified a tiny request into a full-project data export. The live
  endpoint now narrows the read with a REDCap `filterLogic` built from the candidate value(s), so the
  database returns only the few records that could collide. Best-effort and fail-safe: a value that
  cannot be safely inlined (a quote, a bracket, an operator) or a build that does not honor
  `filterLogic` falls back to the full read, and the exact PHP comparison plus the post-save audit
  (which never narrows) stay authoritative — the narrowing can only save work, never turn a real
  duplicate into a missed save.
- **Tests.** `tests/hook_php.php` 265→270: the endpoint sets a `filterLogic` on a safe candidate
  value and still finds the collision; an unsafe value (with a quote) falls back to the full scan and
  still finds it; the post-save audit never narrows. Verified to fail without the fix. Full JS and
  PHP 7.4 / 8.3 suites green.

**Note:** this bounds the *cost per call*; an effective sessionless *rate limit* on the no-auth path
(F5) is still open and would bound call *volume*. The survey opt-in stays off by default and is
refused on Identifier fields, so the endpoint answers at all only for a designer-nominated,
non-identifying field.

## 1.5.5 — per-form rule injection, and two client/server parity fixes (F9, F6, F7)

Three fixes from the pre-submission review — the performance one is server-side, the two parity ones
adjust the client to match the server.

- **F9 — inject only the rendered instrument's rules (performance).** The module injected EVERY
  project rule on EVERY data-entry form and survey page, and each injected rule installs its own
  `document.body` MutationObserver — so a rule-heavy project (the 1.5.1 note measured ~69 rules)
  stacked dozens of observers on every form, and a single DOM mutation (e.g. a checkbox click)
  fanned out to all of them and froze the tab for seconds. `buildClientConfig` now filters the
  injected rules (and each rule's field list) to fields on the instrument being rendered, so a form
  carries a validator/observer only for its own fields. Coverage is unchanged — the post-save audit
  and the Validation scan still run every rule over every record — and config-error rules are kept
  so their notice still surfaces.
- **F6 — pooled `idLengths` deduplicated on the client (parity).** The browser kept duplicate
  `idLengths` while the server `array_unique`'d them, so the per-rule scan cap was computed from a
  different `|LENS|` on each runtime: a mid-length pooled value got no client verdict yet was still
  audited server-side. The client now dedups (and integer-normalizes) to mirror `pooledState`.
- **F7 — client `when`/`assert` ordering compares by code point (parity).** JS `<`/`>` compare
  UTF-16 code units, which order astral (> U+FFFF) characters differently than the server's `strcmp`
  (byte order = code-point order); an ordered comparison of a non-ASCII field value could hold on
  one runtime and not the other. The client now compares by code point for `< > <= >=` (equality was
  already exact). ASCII / BMP results are unchanged.
- **Tests.** `tests/hook_php.php` 261→265 (F9 per-instrument rule + field filtering, including a
  cross-form rule); `tests/when_fixture.json` gains four astral-ordering cases locked across both
  runtimes (`when_js` 114→122, `when_php` 142→150, verified to fail without the F7 fix); F6 parity
  confirmed by a cross-runtime probe (a mid-length duplicate-length value now parses on both). Full
  JS and PHP 7.4 / 8.3 suites green.

**Not done (disclosed):** consolidating the seven per-factory MutationObservers into one shared
observer — the other half of the 1.5.1 perf note. The DOM test harness does not implement
`MutationObserver`, so that client rewrite cannot be verified here; it is deferred to a live/browser
pass. F9's per-form filtering already removes the documented freeze by cutting the observer count on
any form to that form's own rules.

## 1.5.4 — Validation scan transparency and a collision-free scan key (M-05, L-01)

Two lower-severity fixes from the second independent review. Scan-page reporting only — no rule's
accepted-value behavior changes.

- **M-05 — the Validation scan now discloses rules it could not enforce.** A rule with a
  configuration error was silently dropped from the scan, so a broken rule read as "no violations
  found." The scan now lists every config-error rule (and any unique-rule branch conflict or
  unparseable branch condition hit during the sweep) in its "rule problems" section — the module's
  rule is that nothing fails silently, and a scan operator must know when a rule is inert. Config-
  error rules still produce no phantom violations; live rules are unaffected.
- **L-01 — the scan's composite-duplicate key is now collision-free.** The aggregate uniqueness pass
  joined key components with a raw `0x1F` byte, so two distinct tuples whose values happened to
  contain that byte could share a key and be reported as a false duplicate. The key is now a
  `json_encode` of the component array (which escapes every byte), so distinct tuples never collide;
  genuine duplicates are still detected.
- **Tests.** `tests/hook_php.php` 256→261: a mixed live / config-error scan (the config error is
  surfaced, produces no phantom violation, and the live rule still runs), and the `0x1F`
  key-collision case (distinct tuples are not a false duplicate, a genuine duplicate is still
  caught). Both verified to fail without the fix. Full JS and PHP 7.4 / 8.3 suites green.

## 1.5.3 — pre-submission review fixes: client ReDoS residue, regex-dialect parity, identifier oracle gaps, cross-instrument uniqueness

Addresses the three Medium findings from
`reports/presubmission-adversarial-review-2026-07-18.md` (a source-level adversarial pass, each
reproduced by execution), plus H-01 and H-03 from a second independent review. No rule's
accepted-value behavior changes; the fixes tighten config-time rejection, close the unauthenticated
survey-oracle gaps, and make live/audit/scan uniqueness agree on composite keys.

- **F1 — client tab-freeze from a bounded-quantifier chain (security / availability).** The
  `riskyPattern` gate reasoned only about UNBOUNDED quantifiers, so a flat chain of overlapping
  BOUNDED quantifiers — `A{1,20}A{1,20}A{1,20}A{1,20}A{1,20}A{1,20}!` — passed both stages and then
  ran in the browser's backtracking engine on every keystroke, the factor count acting as the
  exponent (measured: ~5 factors of `{1,20}` = 130 ms, ≥6 froze the tab). The server has a
  match-time PCRE-error backstop; the client had none. New stage **two-b** bounds the PRODUCT of
  per-factor match-length choices across a contiguous run of overlapping bounded repeats at
  `MAX_BACKTRACK_PRODUCT` (1,000,000) — chosen by measurement so the deliberate 3-factor residue
  `A{1,40}A{1,40}A{1,40}9` (64,000, ~3 ms, which still exercises the server's match-time guard)
  passes and the freezing chains do not; the worst admitted case is ~40 ms. A fixed atom, an
  unbounded quantifier, or a disjoint class ends the run and anchors a split, so disjoint ID formats
  (`[A-Z]{2}[0-9]{4}`) are untouched. The `QRID_polyOverlap` / `CheckCharacter::polynomialOverlap`
  twins stay behavior-identical, locked by `tests/risky_patterns.json`.
- **F2 — regex-dialect parity break on `\p{}` / `\u{}` / `\k<>` (correctness).** The client compiles
  an `idPattern` WITHOUT the JavaScript `u` flag while the server compiles PCRE with `/u`, so a
  Unicode-property escape validated oppositely: `\p{Nd}{3}` matched `"123"` on the server but not in
  the browser, blocking a valid ID live while the audit and scan passed it. These escapes are
  all-ASCII, so the printable-ASCII guard let them through. They are now rejected at config time in
  both channels — the same way `\A` / `\Z` and `(?P<...)` already are — keeping the proven-parity
  subset to explicit character classes.
- **F3 — identifier existence-oracle fail-open (security, defense in depth).** The unauthenticated
  survey uniqueness check refuses Identifier fields via `projectIdentifierFields()`, which returns
  null when the data dictionary momentarily cannot be read; `isIdentifier(null, …)` is false, so a
  transient dictionary failure silently reopened the existence oracle (a settings-channel unique
  rule with the survey opt-in survives a null dictionary, and `findCollision()` needs no dictionary
  to answer). The endpoint now FAILS CLOSED when identifier status is unverifiable — an
  unauthenticated caller loses only the live convenience, and the post-save audit and the Validation
  scan still cover the field.
- **H-01 — Identifier refusal now covers composite `with` fields (security, sibling of F3).** The
  survey opt-in was refused only when the PRIMARY unique field was an Identifier; a composite key
  such as `@UVUNIQUE={"surveys":true,"with":["date_of_birth"]}` on a non-identifier primary let the
  identifying `date_of_birth` value be compared on the unauthenticated route. All three gates (both
  config channels and the endpoint) now refuse the opt-in when the primary field OR any `with` field
  is an Identifier, via a shared `firstIdentifier()` helper; the endpoint re-check is defense in
  depth behind the config gates.
- **H-03 — cross-instrument / repeating composite uniqueness now agrees across live, audit, and
  scan (correctness).** A composite `@UVUNIQUE` whose `with` field lives on a different instrument
  (or repeating context) than the primary field had three different verdicts: the live check sent
  `""` for the off-page `with` field and read "available"; the post-save audit's `findCollision`
  compared each other record within a single raw row and MISSED a composite split across an event
  node and a repeat row; only the scan (which merges rows) caught it. Two fixes, both server-side
  and privacy-preserving: (1) `findCollision` now compares each other record's MERGED contexts
  (`recordContexts` — base event row + each repeat instance), the exact view the scan uses, so the
  audit and scan can no longer disagree; (2) the live endpoint resolves an off-instrument `with`
  field's saved value on the server (a field on the rendered instrument keeps the browser's live
  value), so the composite is complete without ever sending an off-page value back to the page.
  Same-instrument composites are unaffected.
- **Tests.** `tests/risky_patterns.json` gains the bounded-chain class in `risky` and the residue
  plus a disjoint-alternation in `safe` (locked across both runtimes by `risky_js` / `risky_php`,
  50→56 patterns); `tests/annotation_php.php` adds the F1 chain rejection, the residue-still-passes
  control, and the F2 `\p{}` / `\u{}` dialect errors (136→141); `tests/hook_php.php` adds the F3
  anonymous-caller fail-closed case, the H-01 composite-Identifier refusal across all three gates
  with a non-identifier control, and the H-03 cross-instrument composite agreeing across audit /
  live endpoint / scan (246→256, verified to fail without each fix). Full JS and PHP 7.4 / 8.3
  suites green.

## 1.5.2 — renamed to "Universal Field Validator"; tightened the module description

Presentation only — no functional change, no rule behaves differently.

- **Renamed** from "Universal Regex & Check-Character Validator — IDs, codes &
  patterns" to **"Universal Field Validator — check-character & regex IDs,
  cross-field rules, uniqueness & dynamic choices"**. The old name framed the
  module as ID validation; four of its five modes (constraints, required,
  uniqueness, dynamic choices) are not about IDs. The `INSPIRE\UniversalValidator`
  namespace and the module directory are unchanged, so this is a display-name
  change with no deployment impact. The browser-facing strings (the
  configuration-error box title and console messages in `js/engine.js`), the
  README and user-guide titles, and the class docblock were updated to match;
  historical CHANGELOG entries keep the name they shipped under.
- **Description rewritten** shorter (~330 → ~190 words) and made scannable: each
  of the five tags gets a one-line "what it does", and the **Validation scan** is
  now called out as its own capability (it was previously a clause buried in the
  first sentence) — a post-save audit plus an on-demand project scan that
  re-checks every saved record, covering values entered by API, Data Import, or
  before a rule existed, with CSV export.
- The five action-tag helper entries (shown in the Online Designer) were already
  complete; no change there.

## 1.5.1 — checkbox state was unreadable on REDCap 17 (live-found, pid 149)

**Bug fix. Anyone using a checkbox in a `when`/`assert` condition, or filtering a
checkbox with `@UVCHOICES`, should take this release.** Found on the first live
run of 1.5.0 on REDCap 17.0.6.

- **The defect.** For each checkbox option, REDCap 17 renders TWO elements: a
  **hidden** input named `__chk__<field>_RC_<code>` (its VALUE is the code when
  checked, `""` when not — `type=hidden`, so its `.checked` is always false) and
  the **visible** clickable `<input type=checkbox>` carrying id
  `id-__chk__<field>_RC_<code>` (shared name `__chkn__<field>`). The engine read
  `.checked` off the element it found **by name** — the hidden mirror — so a
  checked box read as **unchecked**. Consequence: every `[field(code)]` checkbox
  reference evaluated false regardless of the real state. A cascade gated on a
  checkbox (e.g. `@UVCHOICES={"when":"[pilot(1)]='1'",…}`) never activated; a
  checkbox `@UVASSERT`/`@UVREQUIRED`/`@UVUNIQUE` `when` never fired; a
  checked-but-hidden `@UVCHOICES` code was never detected as stale.
- **The fix.** A single `QRID_readCheckbox(field, code)` now resolves the state
  across renderings: a `__chk__…_RC_code` that IS a checkbox → its `.checked`
  (classic REDCap); one that is `hidden` → `value === code` (17.x mirror); else
  the visible `id-__chk__…_RC_code` checkbox → its `.checked`. `readRef` routes
  every checkbox reference through it, `requestField` also binds change/click on
  the visible `__chkn__<field>` (the hidden mirror fires no events), and the
  `@UVCHOICES` renderer computes "is this option checked" the same robust way so
  a checked option is never hidden from under the user.
- **Why the tests missed it.** The DOM stub modeled `__chk__…_RC_code` as a real
  checkbox with a working `.checked` — more forgiving than REDCap 17. The stub
  now models the 17.x two-element structure (hidden mirror + visible box in one
  choicevert row); `tests/choices_dom_js.cjs` gained a checkbox-ref-gated
  cascade and a checked-hidden-stale case (58→67 checks) that FAIL on the old
  code and pass on the fix (verified by reverting). Backward compatibility with
  the classic single-checkbox rendering is retained and still covered.
- Radio, dropdown, the two-level cascade, stale-kept selections, and the
  save-block (off/confirm/hard) were all verified working live on the same run.

### Known issues (not fixed here)

- **Performance on rule-heavy projects.** A project injecting ~69 rules made a
  checkbox click freeze the page for tens of seconds live (each rule installs its
  own `document.body` MutationObserver; a click that mutates the DOM fans out to
  all of them). Pre-existing and module-wide, not specific to choices mode —
  tracked separately. Candidate fix: inject only rules whose fields are on the
  rendered instrument, and share one observer.
- **Checkbox message placement.** A `@UVCHOICES` message on a checkbox field is
  anchored inside the first option row; a show/hide list that hides that first
  code could hide the message with it. Narrow (typical cascades keep the first
  code shown); to be re-anchored above the option rows in a later release.

## 1.5.0 — dynamic choice filtering: the @UVCHOICES tag (choices mode)

A fifth rule mode. REDCap's `@HIDECHOICE` hides options statically;
`@UVCHOICES` shows/hides individual options of a **radio, dropdown or
checkbox** field while a REDCap-style condition holds — cascading
country → region → site lists in one field instead of a near-duplicate field
per country.

- **Grammar.** JSON form only, exactly one of `show` (whitelist — the
  complement of the field's own choice list hides) or `hide` (blacklist) per
  tag, plus optional `when`, `message`, `blockSave`. Repeated tags with
  different `when` conditions branch through the existing `Branching`
  machinery (one tag per country, at most one unconditional fallback); no
  active branch means no filter. Codes are validated against the field's
  `select_choices_or_calculations` at rule-build time; unknown codes,
  non-choice field types, and matrix membership are per-field config errors.
- **A hidden selection is never cleared.** A currently-selected choice that
  becomes hidden stays visible (dropdowns keep it in place, disabled), the
  field is flagged invalid with the message, and `blockSave` (off/confirm/
  hard) runs through the shared save guard. Values outside the field's choice
  list (missing-data codes) are out of scope on both runtimes.
- **Plumbing.** Rules carry `choicesAll` (the full code list, attached from
  the data dictionary) so the client computes a `show` whitelist's complement
  without DOM enumeration — checkbox options are only findable by exact
  `__chk__<field>_RC_<code>` name. `choicesAll` participates in the
  `groupMulti` canonical key, so identically-tagged fields with different
  choice lists never merge into one rule. `projectFieldChoices()` now
  enumerates radio and dropdown rows too (previously checkbox-only;
  `Logic::checkRefs` is unaffected — it only consults checkbox entries).
- **Client.** New `QRIDChoiceFilterInit` factory (same variant/gate/boot
  skeleton as required mode, own guard item, composes with the other modes).
  Dropdown filtering physically removes and re-inserts `<option>`s in
  original order — Safari ignores `hidden`/`display:none` on options; radio
  and checkbox options hide their wrapper element. Live re-evaluation rides
  the shared when-registry.
- **Audit + scan.** `ruleFindings` gains a `choices` block: a saved value
  (or checked checkbox code — the one mode that judges checkbox arrays) that
  the active filter hides logs `type: choices`, `reason: hidden-choice`; the
  Validation scan reports the same verdicts unchanged.
- **Tests.** `tests/choices_php.php` (37 checks: grammar, errors, grouping,
  branching), `tests/choices_dom_js.cjs` (44 checks: remove/restore order,
  stale-kept semantics, conflict, survey muting, blocking), and
  `tests/choices_fixture.json` — the hidden-set contract consumed by BOTH
  runtimes (`hook_php.php` drives every fixture case through the real audit;
  the DOM test through the real factory). `tests/hook_php.php` 210→246.
  Full existing suite green (no regressions).

## 1.4.3 — the v1.4.1 survey guards were bypassable by omitting a parameter

**Security fix. Anyone running 1.4.1 or 1.4.2 with an `@UVUNIQUE` rule should
take this release.** Found by adversarial review of 1.4.1 itself: the hardening
it added did not defend the path that actually mattered.

- **The defect.** `unique-check` is declared in `no-auth-ajax-actions`, so the
  endpoint is reachable with **no session at all**. v1.4.1 decided "is this
  caller untrusted?" from `$survey_hash` — a value the *caller* supplies. An
  unauthenticated request that simply **omitted the hash** got
  `$isSurvey === false` and skipped every guard added in 1.4.1: the
  `surveys` opt-in requirement, the Identifier refusal, and the rate limit. The
  endpoint then answered `used: true/false` for **any** field carrying a live
  unique rule — including a field flagged `Identifier?`, and including rules
  whose designer never opted surveys in. An unauthenticated, unthrottled
  existence oracle ("is this national ID enrolled?") — precisely what 1.4.1 was
  written to prevent, defeated by leaving a parameter out.
- **The fix.** The guards now key on **authentication** (`$user_id`), the only
  value here that means REDCap authenticated the caller; a survey hash proves
  nothing. Any unauthenticated caller — survey page or bare HTTP — must pass the
  opt-in, the Identifier refusal and the throttle. The colliding record id still
  requires an authenticated, non-survey request (and the DAG check).
- **Why the tests missed it.** They covered `(survey_hash, no user)` and
  `(no hash, staff user)` but never `(no hash, no user)` — the unauthenticated
  caller. `tests/hook_php.php` now exercises that exact shape: an anonymous
  request is refused on an Identifier field and on any rule without the opt-in,
  answers boolean-only on an opted-in non-identifying field, and the same field
  still answers a staff session in full. Verified by reverting the fix and
  watching the new checks fail.
- `tests/hook_php.php` 205→210.

## 1.4.2 — @UVUNIQUE was inert on a real REDCap (live-found)

Found on the first live run of v1.4.0 (pid 149, REDCap 17.0.6): every rule kind
parsed and attached correctly, but the injected config carried **no
`jsmoName`** on a form with three unique rules — so the browser had no AJAX
transport and the live duplicate check did nothing at all. Silently. The
post-save audit and the Validation scan still caught duplicates, so no data was
wrong; the headline as-you-type check simply never ran.

- **Root cause.** The transport was guarded with
  `method_exists($this, 'initializeJavascriptModuleObject')`. The External
  Modules framework exposes those methods through
  `AbstractExternalModule::__call()`, and **`method_exists()` returns FALSE for
  a magic-proxied method** — so the entire block was skipped, with no exception
  to notice. Now guarded with `is_callable()`, which honours `__call()` and is
  true for a directly-declared method too. Both framework shapes work.
- **Why no test caught it.** The test stub *declares* the methods, so
  `method_exists()` was true in the mock and false in production — the mock was
  more permissive than reality. `tests/hook_php.php` now carries a
  `ProxyJsmoModule` that serves both methods **only** through `__call()`,
  exactly as the real framework does, so this class of mistake cannot return.
- **The empty catch was the other bug.** A missing transport was swallowed,
  which is precisely what hid the diagnosis and violates the module's own rule
  that nothing fails silently. A missing/failing JSMO now logs
  `uvalidate-no-unique-transport` with the reason and the consequence ("the live
  duplicate check is inert on this page; the post-save audit and the Validation
  scan still apply"). The client still fails open and never traps a save.
- `tests/hook_php.php` 197→205.

## 1.4.1 — the survey uniqueness check is refused on Identifier fields

Closes the one advisory from the 15 Jul 2026 security scan (v1.4.0: **0 errors**,
one warning). The scanner flagged the module's `no-auth-ajax-actions` and asked
us to confirm two things. The first was already true — the `unique-check`
payload is allow-listed (field name validated, answered only for fields
carrying a live unique rule, scope/composite/opt-in re-derived from stored
rules, payload capped). The second — *"a survey-side uniqueness reply does not
expose sensitive record existence"* — **could not honestly be confirmed**: an
"already used" answer to an unauthenticated respondent IS record-existence
disclosure. That is inherent to the feature, and opt-in + boolean-only limits
the blast radius but does nothing about a TARGETED probe ("is this national ID
enrolled?"). So the guard is no longer left to the designer's reading:

- **Refused on Identifier fields.** REDCap already knows which fields identify
  a person, so `surveys:true` on a field flagged `Identifier?` is now a
  configuration ERROR in both channels, not a warning — enforced again at the
  endpoint (defence in depth), and staff-side uniqueness on those fields is
  unaffected.
- **The unauthenticated path is rate-limited** (30 checks/minute/session,
  fail-open when there is no session). Honest about scope: this blunts a script
  walking an ID space; it is not a defence against a targeted probe or an
  attacker who clears cookies — the Identifier refusal is.
- **The opt-in label now says what is true**: "anyone holding your survey link
  can test whether a specific value is already in this study", with the
  reasonable use (a non-identifying response token) named, instead of the old
  euphemism "record-derived information".
- **Fixed a fail-open the guard itself introduced** (caught by PHP warnings, not
  by a passing test): the dialog channel resolved the identifier map inside
  `settingRowToRule`, which has no project id and would fall back to
  `getProjectId()` — null on import/API contexts (SEC-002), so the dictionary
  read would come back empty and the guard would silently pass. The map is now
  passed in from the caller's explicit pid, like `$types`/`$choices`, with a
  regression test that models a null `getProjectId()`.
- Also: the Control Center **description** still described only `@UVALIDATE` and
  "Text/Notes fields" — factually wrong since 1.0.0. It now covers the four
  composable rule kinds and the Validation scan.
- `tests/hook_php.php` 187→197.

## 1.4.0 — the Validation scan (retrospective project sweep)

The last piece of the 1.x expansion: a project page that runs EVERY configured
rule over EVERY saved record. Live validation guards the form; the scan
reaches what it cannot — Data Import Tool and API writes (save-hook coverage
is version-dependent), and records entered before a rule existed.

- **"Validation scan" project link** (`pages/scan.php`), visible to users
  with design rights via `redcap_module_link_check_display` and re-checked on
  the page. Read-only; results as an on-page table and a CSV download
  (quoted, spreadsheet-formula-defused).
- **One dispatch, two consumers.** `auditRule` was refactored into a thin
  logging wrapper over the new `ruleFindings()` — pure evaluation returning
  findings — and the scan consumes the same method, so the save-hook audit
  and the scan can never disagree about what a violation is. All 175
  pre-refactor hook checks pass unchanged.
- **Scan semantics.** Records are read in chunks (memory-safe on large
  projects); every record/event/instance context is evaluated, with repeat
  rows merged over their event row exactly as the audit's value reader does.
  Unique rules run as ONE aggregate pass over the scanned data (project /
  DAG / event scopes honored; a group is a violation only across two or more
  distinct records) instead of a whole-project read per record.
- **Privacy by construction.** The report names record / event / instance /
  field / rule / reason — never the stored value (staff open the record under
  REDCap's own access control). A DAG-bound user scans only their own group's
  records; an unresolvable DAG scans nothing rather than everything.
- **Verification.** `tests/hook_php.php` 175→187: all four modes found where
  seeded, DAG record-set confinement, dag-scoped unique across DAGs, repeat
  instance numbers, chunked reads, config-error exclusion, and a guard that
  no stored value appears in the report.

## 1.3.0 — no duplicates across records (`@UVUNIQUE`)

Fourth validation mode, and the module's first server round-trip: field-level
uniqueness, which REDCap has no native equivalent for. As the value is typed,
the browser asks the server whether it is already recorded in another record
(framework AJAX — CSRF-protected, survey-aware) and shows used/free live with
the usual message/confirm/block enforcement.

- **`@UVUNIQUE` tag / `unique` mode.** Bare (project-wide), `=project|dag|event`
  scope shorthand, or JSON `{with, scope, when, message, blockSave, surveys}`.
  `with` makes the key composite (value + those fields together unique, e.g.
  specimen ID within site); available in all three configuration channels
  (new dialog boxes: composite fields, scope, survey opt-in).
- **Privacy posture.** The endpoint re-derives scope/composite from stored
  rules — nothing security-relevant is trusted from the page — and answers
  ONLY for fields carrying a live unique rule, so it cannot be used as an
  existence oracle for arbitrary fields. Staff see the colliding record id
  only inside their own DAG; surveys are an explicit per-rule opt-in
  (`surveys:true`) answered boolean-only, never a record id.
- **Fail-open transport.** No JSMO, a network error, an error response, or an
  answer that never arrives — each leaves the field unflagged and never traps
  a save; the console explains why. A one-deep answer cache plus a pending-key
  guard means one request per candidate value (the direct listeners and the
  when-registry self-watch cannot double-fire a request), and stale responses
  are discarded by sequence.
- **The race is audited, not denied.** Two near-simultaneous saves can both
  pass the live check; the post-save audit re-checks the saved value against
  every other record (same scope/composite semantics via one shared
  `findCollision`) and logs `type: unique, reason: duplicate-value`.
- **Field types.** Text, Notes, dropdown, radio, yes/no, true/false, slider
  (no calc); composes with the other modes on one field.
- **Verification.** New `tests/unique_dom_js.cjs` (32 checks: transport stub,
  payload shape, composite re-check, fail-open paths, pending/stale/cache,
  survey opt-in, when-gate, composition); `tests/hook_php.php` 151→175 (the
  AJAX endpoint end-to-end: collision/self-exclusion/trim, anti-oracle,
  composite, survey opt-in + boolean-only, DAG masking both directions,
  payload hygiene, event-scope read, audit backstop, JSMO injection on/off,
  dialog save-gate); `tests/annotation_php.php` 121→136. Full JS + PHP
  7.4/8.3 suites green.

## 1.2.0 — Constraint and Required rules in the Configure dialog

The two 1.x modes reach the dialog and fast-entry channels, so every rule kind
is now available in all three configuration channels (dialog, fast entry,
action tags) — no annotations needed for cross-field or required rules.

- **"What this rule checks" selector.** The dialog's rule-type radio grows two
  kinds: *Constraint* (cross-field: invalid unless a condition is true) and
  *Required* (must not be blank, optionally gated by "Only validate when").
  New per-rule boxes: the constraint **condition** (`assert`) and the shared
  optional **message**.
- **Per-mode key isolation.** Constraint/Required rows read ONLY their own
  boxes — algorithm/pattern/pooled boxes visible in the shared dialog are
  ignored for those kinds (their labels say so), proven by a test that puts a
  catastrophic regex in an ignored box and shows the rule still runs clean.
- **Per-mode field types in the dialog** (mirrors the annotation channel):
  constraints accept Text/Notes/dropdown/radio/yes-no/true-false/calc/slider;
  required the same minus calc; check rules stay Text/Notes.
- **Save-time gate covers the new kinds.** A constraint without a condition, a
  function in the dialect, required-on-calc, and an assert referencing an
  unknown field are all rejected in the dialog with the row named; a check
  rule and a constraint sharing a field pass (they compose, not conflict).
- **Docs.** README channel intro reflects the four kinds; USER_GUIDE's
  outdated "no cross-field validation" and "Text/Notes only" answers updated.
- **Verification.** `tests/hook_php.php` 139→151 (dialog-channel audits for
  both modes, key isolation, save-gate cases). Full JS + PHP suites green.

## 1.1.0 — conditional required (`@UVREQUIRED`)

Third validation mode: a field must not be left blank — with the two things
REDCap's own required flag lacks, a **condition** and a **real block**. Native
required is unconditional and only warns; `@UVREQUIRED="[consent]='1'"` turns
the requirement on and off live as the referenced fields change, and
`blockSave:"hard"` actually stops the browser save.

- **`@UVREQUIRED` tag / `required` mode.** Bare (always required), a bare
  condition value as the `when` shorthand, or JSON `{when, message, blockSave}`.
- **The inverse emptiness rule.** Every other mode is inert on blank; required
  fires ON blank (whitespace-only counts). Filling the field clears the notice
  — deliberately no green "OK", because required never judges the value. Pair
  with `@UVALIDATE`/`@UVASSERT` (modes compose): on a blank field only required
  fires; on a filled-but-wrong value only the value checks fire.
- **Field types.** Text, Notes, dropdown, radio, yes/no, true/false, slider —
  not calc (the person entering data cannot fill a calc, so requiring one would
  trap them). Read-only fields show the notice but never block (UX-003).
- **Self-watch via the shared when-registry.** The factory watches its own
  field through a synthetic `[field]<>''` gate, reusing the existing
  `___radio`/select/hidden-mirror listener wiring instead of duplicating it.
- **Server audit.** A blank-while-required save logs as `type: required`,
  `reason: required-blank`; a blank carries nothing identifying, so the entry
  is safe in every privacy mode. The `when` gate is honored server-side.
- **Verification.** New `tests/required_dom_js.cjs` (33 checks: blank/fill,
  whitespace, live when-flip, dropdown + radio anchors, composition, readonly
  exemption, branch conflict); `annotation_php` 109→121, `hook_php` 128→139.
  CI wired.

## 1.0.0 — cross-field constraints (`@UVASSERT`)

The 1.0 milestone: the module grows beyond ID/check-character validation into a
universal data-integrity validator. This release adds a second validation mode,
`@UVASSERT`, that turns the existing condition engine from an applicability
*gate* into a validation *test*: the field is invalid unless a cross-field
condition holds. This closes a gap stock REDCap leaves open — branching only
hides, a range check only warns, and Data Quality runs in batch — none can
*block* a bad relationship at entry.

- **`@UVASSERT` tag / `constraint` mode.** `@UVASSERT="[end_date]>=[start_date]"`,
  or JSON `{assert, message, blockSave, when}`. The condition uses the same
  REDCap-style dialect as `when` (parity-locked in `php/Logic.php` + the JS
  twin); ISO dates and numbers compare correctly. Confirm-a-value is just
  `@UVASSERT="[id]=[id_confirm]"`.
- **An empty field is inert** (requiring a value will be `@UVREQUIRED`'s job).
  `message` is the designer's own wording, with a generic fallback.
- **Field types.** Constraints attach to Text, Notes, dropdown, radio, yes/no,
  true/false, calc and slider fields (check-character/regex validation stays
  Text/Notes). The validated field's value is read through the same
  name-convention reader the `when` gate uses.
- **Modes compose.** A field may carry `@UVASSERT` alongside `@UVALIDATE`; the
  two attach independent validators and both must pass. Duplicate detection and
  `Branching::resolve()` now key on **(field, mode)** — same-mode sharing still
  branches; different modes coexist. Each validator owns an independent
  save-block item, so a passing constraint never clears a failing check's block.
- **Server audit + privacy.** `redcap_save_record` evaluates the assert against
  saved values and logs a failure as `type: constraint`. Off-instrument refs are
  server-`fold()`ed to constants, so no record value reaches the page (SEC-005).
- **Verification.** New `tests/constraint_dom_js.cjs` (assert test, dropdown,
  when-gate, composition, branches, config error); `tests/annotation_php.php`
  and `tests/hook_php.php` extended for the parser and the server audit. Full
  JS + PHP (7.4/8.1/8.3) suites pass.

## 0.9.1 — conditions are resolved on the server; no record value reaches the page

Security fix (SEC-005) for a data-exposure regression introduced with the
`when` feature in 0.8.0, found while reviewing the 15 Jul 2026 external-module
security scan. **Sites running 0.8.0 or 0.9.0 should take this release**;
0.7.1 and earlier are unaffected (they never sent record data to the page).

- **What was wrong.** To let the browser evaluate a condition that references a
  field on another instrument, 0.8.0 baked that field's saved value into the
  page as a `whenValues` block. Anything in the page is readable by whoever
  loads it — so on a **survey page** a respondent could read a staff-only field
  out of the page source (`View Source` → `inspire-validator-config`), and on a
  data-entry form a user without rights to that instrument could do the same.
  Only fields named in a `when` condition were exposed, and only for the record
  being viewed; no XSS was involved (see below).
- **The fix.** A field the browser cannot see also cannot change while the page
  is open, so there is no reason to send its value. The server now resolves
  those comparisons itself and sends only the outcome: `Logic::fold()` walks
  each condition and replaces every comparison it will not ship a value for
  with a `["const",true|false]` node. The page now carries field names, the
  designer's own literals, and booleans — never a record value. Comparisons
  over fields of the rendered instrument are untouched and still react live as
  the user edits them; a comparison mixing an on- and off-instrument field is
  folded whole (correct at page load, no live reaction — documented).
  `whenValues` is gone from the injected config.
- **The two scanner findings (`TaintedHtml`, `TaintedTextWithQuotes`) were a
  correct false positive** for XSS — verified by pushing `</script><script>`,
  `"><img src=x onerror=>` and three more breakout payloads through the old
  path: `json_encode`'s `JSON_HEX_TAG|AMP|APOS|QUOT` flags escaped every markup
  character, exactly as the scan summary argued. That analysis stands. What the
  findings were pointing at, though, was the taint flow itself — saved record
  values reaching the page — and this release removes it at the source. The
  `REDCap::getData()` → `echo` string flow that appeared in 0.8.0 and made the
  two builds differ from the clean v0.7.1 scans no longer exists, so the
  whitelist request to the framework maintainers should no longer be needed —
  worth a scanner re-run to confirm.
- **Tests.** `tests/hook_php.php` now asserts the absence of record values in
  the emitted page on both form and survey contexts, and the folded shape of
  every rule/branch condition; `tests/when_php.php` unit-tests `fold()`
  (live refs kept, off-page folded, mixed comparisons folded whole, checkbox
  refs, values absent from the output); the shared `tests/when_fixture.json`
  gains `astEval`/`astRefs` sections that lock the `["const",bool]` wire format
  across both runtimes; `tests/when_dom_js.cjs` covers pre-folded ASTs, the
  AST-beats-text precedence, and the parse-the-text fallback.

## 0.9.0 — branched validation, rename, opt-in hints, chip colors

Four changes from live use. The headline: one field may now be covered by
SEVERAL rules, each gated by a `when` condition — "validate as Verhoeff when
[specimen_type]='2', otherwise as a plain format code".

- **Branched validation.** Sharing a field is legal when every sharing rule
  carries a `when`, plus at most ONE rule without (the else branch, firing
  only when no condition is true). The new pure `php/Branching.php` resolves
  sharing at config-build time into explicit per-field branch rules that the
  client engine, the server audit, and the saved-value snapshot all consume —
  its docblock is the normative semantics spec. Runtime: the branch whose
  condition is true validates; none + no else = the field is inert; MORE than
  one true = a "Validation conflict" notice naming both conditions, nothing
  validated, the save never blocked, and an `uvalidate-unconfigurable` entry
  (never silent). Illegal sharing (two unconditional rules, byte-identical
  conditions, single+pooled mix) is a configuration error — in the Configure
  dialog it is rejected at save time naming the rows. Both engine factories
  now build their whole mode-resolution closure per VARIANT (an internal
  `makeVariant` seam; a plain rule is exactly one variant, so single-rule
  configs take byte-identical code paths). `blockSave` and `suggestFix` are
  per branch; the submit guard now skips items whose ACTIVE mode is "off".
  One field annotation may carry several `@UVALIDATE` tags
  (`extractTags`/`parseFieldAll`/`groupMulti`; the single-tag forms delegate,
  so nothing existing changed), and dialog + annotation rules may legally
  share a field cross-channel. New `tests/branching_php.php` and
  `tests/branch_dom_js.cjs` implement the same scenario table on both sides;
  `tests/hook_php.php` drives branch selection through the full audit.
- **Renamed** to **"Universal Regex & Check-Character Validator — IDs, codes &
  patterns"** (module list, Configure dialog, action-tag help, page notices,
  docs). The PHP namespace, the `INSPIREUniversalValidator` JS global, and the
  `inspire-validator-config` node are deliberately unchanged — nothing
  installed breaks.
- **Check-character hints are now OFF by default and configurable.** The
  "should end in X" tail on a check mismatch (`suggestFix`) revealed the
  expected check character, which can entice staff to force-fit a mistyped ID
  instead of re-scanning it. It previously had NO off switch; now it is a
  per-rule opt-in in all three channels (dialog checkbox, `"suggestFix":true`
  JSON key — strict boolean), default off. The progressive "what's still
  missing" format guidance is unchanged (it reveals the shape, never the
  answer).
- **Pooled chip severity colors corrected.** What read as "errors are yellow"
  was leftover-junk chips (amber) — actual invalid members were always red,
  and DUPLICATES shared that same red. Now hard problems are red (invalid ✗
  AND junk ?) and a repeat-scan of a VALID ID is amber ⊗ "(again!)" — a
  warning, not an error. Both color pairs were already WCAG 2.2 AA
  (amber 5.7:1, red 4.9:1) and every state keeps its non-color mark. New
  `tests/pooled_dom_js.cjs` locks the severity mapping.

## 0.8.0 — conditional validation: the `when` rule key

## 0.8.0 — conditional validation: the `when` rule key

A rule can now carry an optional REDCap-style condition and validates only
while it is true — `@UVALIDATE={"algorithm":"verhoeff","when":"[specimen_type]='2'"}`,
or the new "Only validate when" box on each Configure-dialog rule. A false
condition makes the rule inert in the browser (message cleared, a *Compulsory*
block never traps the save) and skips it in the server audit; it does NOT erase
the value (unlike REDCap field branching).

- **New `php/Logic.php` — the normative dialect spec.** A deliberate subset of
  REDCap logic: `[field]` and `[checkbox(code)]` references, quoted/number
  literals, `= <> != > < >= <=`, `and/or/not`, parentheses. Functions
  (datediff…), smart variables, `[event][field]` prefixes, arithmetic and
  piping are rejected when the rule is saved — with an error naming the
  construct — instead of misbehaving later. Caps: 500 chars, 20 refs, 10
  nesting levels. Comparisons are numeric iff both resolved sides are numeric
  (own regex — no `is_numeric`/`Number()` leniency where PHP and JS disagree),
  else exact case-sensitive string comparison; missing/empty refs read `''`,
  checkbox refs read `'1'`/`'0'`.
- **Cross-runtime parity, same discipline as everything else.** A JS twin
  (`QRID_when*`, exposed as `whenLogic` on the namespace) lives in the
  module-authored layer of `js/engine.js`; the hand-curated
  `tests/when_fixture.json` locks parse errors, verdicts, referenced-field
  extraction and the caps across both runtimes via `tests/when_js.cjs` +
  `tests/when_php.php` (both in CI, which also lints and ships the new PHP
  file).
- **Live browser gate.** Referenced fields on the page react as they are
  edited (dropdowns, radio groups via REDCap's hidden input, checkbox options
  by `__chk__` name), shared listeners re-check every gated field on a flip,
  and refs to fields on other instruments resolve from a saved-value snapshot
  (`whenValues`) baked into the page config — checkbox maps are cast to JSON
  objects so sequential codes (0,1,2…) cannot degrade into arrays. A condition
  that cannot be evaluated fails OPEN (validation skipped, reason on the
  console) so a save is never trapped by a gate bug; `tests/when_dom_js.cjs`
  drives all of it through the DOM stub.
- **Server audit honors the condition.** The one-getData read now includes
  condition refs (never instrument-filtered), checkbox arrays survive
  `readValues` (`$keepArrays`), and `auditRule` skips a false-condition rule
  entirely — with the unconfigurable-log fallback if the stored condition can
  ever not be parsed. Page hooks thread record/event/instance context into the
  config build for the snapshot.
- **All three channels, one validator.** `when` joins `@UVALIDATE`'s JSON keys,
  the dialog (`rowsFromFlatSettings`/`settingRowToRule`), and fast entry;
  `checkFragment` validates the syntax for every channel, and the
  dictionary-dependent checks (field exists; checkbox needs a real `(code)`;
  no file/descriptive refs) run wherever the data dictionary is available —
  including the save-time `validateSettings` gate. Identical tags still group;
  tags differing only in `when` split into separate rules.
- **Docs.** README "Conditional validation" section (dialect table, live vs
  snapshot, the no-erasure difference from field branching, calc-ref liveness
  caveat), INSTALL.md, a manual `when` checklist in TESTING.md, and the
  js/README.md deviation list.

## 0.7.1 — post-review corrections for the weighted-modulus family

## 0.7.1 — post-review corrections for the weighted-modulus family

Closes every finding from the 2026-07-13 multi-agent adversarial review of
0.7.0 (7 dimensions, each finding independently refutation-tested by executing
all four runtimes). No engine math changed; the review confirmed 0 blockers.

- **Docs — `weighted_mod11` detection claim scoped honestly.** The linear
  ISBN-10 weighting puts weight 11 ≡ 0 (mod 11) on the 10th-from-right digit,
  so a substitution there is invisible for payloads of 10+ digits. The blanket
  "catches every single-digit error" claims in the README, the engine module
  docstring, and the 0.7.0 entry's "detection-equivalent to `iso7064_mod11_2`"
  wording are all corrected to state the ≤9-digit boundary; the
  `WeightedModulus` docstring now documents the blind positions explicitly.
- **Dropdown help states the domain.** The `weighted_mod11` choice now says
  "full strength only up to 9 digits — prefer Mod 11,2 for longer IDs" and the
  `mrz_mod10` choice says "digits ONLY … not for letter-bearing MRZ fields",
  closing the two label-clarity findings.
- **Fixture now locks the weighted validate/append path.** The cross-runtime
  contract gains all four weighted schemes through their real `digits_only`
  config plus a dedicated `weighted_mod11` `X`-check-tail group (valid mint,
  revalidate, and a hand-tampered `TBX-00007X` that must fail), so the
  peel-check-then-extract-source order can no longer drift in any single
  runtime unnoticed. 918 rows total (332 scheme_ops, up from 219); the same
  rows now also run under Excel/VBA (879 assertions) and the playground
  self-test (1592 checks), whose embedded fixture copy was refreshed.
- **New `tests/explain_js.cjs` (wired into CI).** Asserts
  `explain(payload).check === compute(payload)` for every fixture row, porting
  the playground's explain-vs-compute guard so the vendored derivation tracer
  cannot silently drift from the verified engine.
- **`js/engine.js` header catalog completed.** The four weighted schemes are
  documented in the in-file algorithm reference (they were present in the
  engine and the upstream snippet catalog but missing from this file's
  header), each with the "digit-only — use source digits_only for
  letter-bearing IDs" note.
- Studio (sibling repo): the four new preset example strings are recomputed
  over the same `00239` base every other preset uses, matching what the
  generator actually mints.

## 0.7.0 — four widely-used weighted-modulus check schemes

Adds four digit-only check-character methods so the validator can mint and verify
IDs that use the check schemes already embedded in common external identifiers:

- **`gs1_mod10`** — GS1 Mod-10 (weights 3,1 from the right): GTIN/EAN/UPC, GLN, SSCC.
- **`aba_mod10`** — US ABA routing-number Mod-10 (weights 3,7,1 from the left).
- **`mrz_mod10`** — ICAO 9303 machine-readable-zone Mod-10 (weights 7,3,1, no complement).
- **`weighted_mod11`** — ISBN-10 weighted Mod-11 (may emit `X`).

The three Mod-10 schemes catch every single-digit error at any length but miss
adjacent swaps of digits differing by 5. `weighted_mod11` matches
`iso7064_mod11_2`'s detection only up to 9 digits, the ISBN-10 domain — at 10+
digits the position carrying weight 11 goes blind to substitutions (prefer Mod
11,2 or Mod 97,10 for longer numbers, which stay strong at any length). It is
provided for compatibility with externally-minted ISBN-style IDs, not for extra
strength. *(Wording corrected in 0.7.1: this entry originally called it
"detection-equivalent", which holds only for payloads up to 9 digits.)*

- One data-driven engine: a single `WeightedModulus` primitive parameterised by a
  `WEIGHTED_SCHEMES` table (weights, modulus, direction, complement, alphabet) in
  each runtime, so a future scheme is one table row, not new code. Kept in step
  with the Python source of truth (`qrcode_generation/check_characters.py`) and the
  JS/VBA ports through the shared `check_fixture.json` (now 574 compute rows across
  15 algorithms; 805 rows total).
- Selectable from the settings dropdown and via `@UVALIDATE` shorthands (`gs1`,
  `gtin`, `ean`, `upc`, `aba`, `routing`, `mrz`, `icao`, `isbn`, `mod11w`).
- New completeness guard: `tests/algorithm_coverage_js.cjs` and
  `tests/algorithm_coverage_php.php` assert the algorithm set is identical across
  the fixture, the JS registry, the PHP engine, `AnnotationRules::ALGORITHMS`, and
  the `config.json` dropdown, so a half-wired algorithm (added to some surfaces but
  not others) fails CI. Both are wired into `.github/workflows/parity.yml`.

## 0.6.0 — algorithm-name shorthands (ease of use)

Configuring a rule no longer requires typing the full internal algorithm name.
The `algorithm` value now accepts case-insensitive shorthands in both
configuration channels — `@UVALIDATE=3736` (or `37,36`, `mod37_36`) resolves to
`iso7064_mod37_36`, `9710` to `iso7064_mod97_10`, `112` to `iso7064_mod11_2`,
`mod10` to `luhn`, `regex`/`format` to `none`, and so on for each method.

- Single source of truth: `AnnotationRules::ALGORITHM_SYNONYMS` (canonical name →
  list of shorthands) plus `AnnotationRules::canonicalAlgorithm()`. Shorthands are
  resolved server-side wherever a raw algorithm string enters a rule (the
  `@UVALIDATE` bare and JSON forms, and the settings dialog), so the check-character
  engine, the server-side audit, and the browser all receive the canonical name —
  no second synonym table in the JavaScript engine to keep in sync.
- Unknown values are still rejected with the existing "unknown check algorithm"
  error, and full names keep working everywhere. Documented in the `config.json`
  action-tag help, the README (with a shorthand table), and `docs/INSTALL.md`.
- Tests: `tests/annotation_php.php` gains shorthand-resolution, case-insensitivity,
  and a maintenance guard that fails if a shorthand ever collides with a canonical
  name or another shorthand; `tests/hook_php.php` proves a shorthand annotation is
  audited server-side under its canonical name.

## 0.5.1 — polynomial-ReDoS gate closure

Addresses `reports/predeployment-adversarial-review-2026-07-12b.md`, the second
independent pass, which re-verified 21 of 22 code findings from `0.5.0` as
genuinely fixed and re-opened one: **SEC-001R**.

Security
- **SEC-001R:** the regex safety gate now rejects the *polynomial* backtracking
  class it previously let through — two or more unbounded quantifiers (`*`, `+`,
  `{n,}`) over overlapping character classes with no mandatory separator between
  them (`.*.*`, `[0-9]*[0-9]*`, `[A-Z]+[A-Z0-9]+`, `A*A*A*9`, and repeated
  ungrouped/collapsed atoms such as `(abc)+(abc)+`). The `0.5.0` gate caught only
  the exponential shapes; the polynomial ones passed every configuration channel
  (settings dialog and `@UVALIDATE`) and, because a browser's backtracking engine
  has no runtime backstop, froze the tab on ordinary form and survey input —
  measured at ~20 s for `.*.*.*.*.*b` at a 200-character value, and unbounded at
  the 512-character field cap. PCRE2 auto-possessifies the same patterns and was
  never affected, which is why the client-only exposure was missed. The new
  second stage (`QRID_polyOverlap` / `CheckCharacter::polynomialOverlap`)
  tokenizes the already-group-collapsed pattern and refuses the
  overlapping-unbounded shape while still admitting genuinely-linear patterns —
  disjoint adjacent classes (`[A-Z]+[0-9]+`) and a mandatory separator (`.*x.*`).
  A flagged pattern is never compiled on the client, so it can never run. The JS
  and PHP twins stay behavior-identical, locked by an expanded
  `tests/risky_patterns.json` that now covers the polynomial class in both
  runtimes. Chosen over a bundled linear-time client engine (RE2/`re2js`) to keep
  the module a build-free, dependency-free vendored script.

Tests and docs
- `tests/risky_patterns.json` gains the polynomial-overlap cases in `risky` and
  two linear precision-guarantee cases (`[A-Z]+-[A-Z]+`, `.*x.*`) in `safe`.
- The residual class the gate deliberately still passes is now a *bounded*
  backtracker (`A{1,40}A{1,40}A{1,40}9`, work capped by the pattern rather than
  the input length); `risky_php.php` and `hook_php.php` use it — instead of the
  now-gated `A*A*A*9` — to keep exercising the server's match-time PCRE-error
  guard.
- Config-error messages (dialog + `@UVALIDATE`), `config.json`, `docs/INSTALL.md`,
  `docs/TESTING.md`, `js/README.md`, and `tests/README.md` now describe both gate
  stages and no longer imply the input caps bound regex match time (LOW-02).
- **LOW-03:** the JS fallback config `strip` default (`-/ _|`) now matches the
  PHP default and the `config.json` help text (`-/ _|\`). Production always
  receives the PHP-built config, so this only affected the test-harness fallback.

The three standing release-gate blockers (public SemVer tag, REDCap security
scan, live REDCap/browser/screen-reader matrix) remain people-work, tracked at
the top of `docs/TESTING.md`. LOW-04 (cross-save log deduplication) remains
disclosed future work.
## 0.5.0 — predeployment-review hardening

Addresses `reports/predeployment-adversarial-review-2026-07-12.md` (4 blockers,
7 high, 11 medium, 4 low). Every code-addressable finding is fixed here; the remaining
release-gate items (public SemVer release, REDCap security scan, live
REDCap/browser/screen-reader matrix) are people-work, tracked as explicit
blockers at the top of `docs/TESTING.md`.

Security and privacy
- **SEC-001:** the ReDoS gate now catches repeated alternation/optional groups
  (`(a|aa)+`, `(a?)+`, `((a)|(aa))+`, non-capturing/lookahead variants) by
  collapsing inner groups layer by layer, extends the adjacent-quantifier rule
  to `*{`/`+{`, and caps the pattern source at 512 code points. Both runtimes
  stay byte-identical (14,399-pattern differential: zero divergence). The
  pre-fix gate passed `(a|aa)+`, which froze a browser tab on 43 characters.
- **SEC-002:** every settings read on the audit path now carries the hook's
  explicit `$project_id` (`getSubSettings('rules', $pid)`,
  `getProjectSetting('log-values', $pid)`); the hook-test mocks now REFUSE to
  return settings without a resolvable pid, so a regression fails the suite.
- **SEC-003:** the audit-error path honors the project's log-privacy mode:
  keyed record hash in `none`, no record identifier at all in `off`, and the
  exception MESSAGE (which can quote data) only with the new `debug-log`
  project setting on. Previously a raw record id leaked in every mode.
- **SEC-004:** logged identifiers are keyed, project-scoped HMAC-SHA-256
  (module-held secret in a system setting) instead of plain SHA-256 — no
  offline enumeration, no cross-project linking; settings copy now says
  pseudonymization, not anonymity. Log keys renamed `value_hmac`/`record_hmac`.
- **SEC-005 (partial):** instrument scoping (below) removes the main duplicate
  source — unrelated-instrument saves re-logging an old invalid value. Full
  cross-save deduplication remains future work.

Correctness
- **COR-001:** with an event id supplied, the audit reads ONLY that event's
  node — the whole-record fallback that could validate (and log) another
  event's value now runs only when the hook supplies no event id at all.
- **COR-002:** `validateSettings()` rejects invalid rules at save time with a
  message naming the rule; one shared validator (`AnnotationRules::checkFragment`)
  serves the dialog, annotations, and the save gate; each rule is audited in
  isolation (one failure cannot abort the rest); rules the server cannot
  evaluate log `uvalidate-unconfigurable` instead of passing silently.
- **COR-003:** non-Text/Notes fields are rejected by the dialog channel too
  (config error naming the field and its type), matching the annotation channel.
- **COR-004:** the client/server regex parity subset is now explicit: patterns,
  strip, and keepChars must be printable ASCII (enforced at save time), and the
  server format audit fails open on non-ASCII values instead of risking a
  verdict the browser never showed. Python-only `(?P<...)` is rejected with
  `\A`/`\Z`; patterns must compile in PCRE at save time.
- **COR-005:** field-keyed registries use prototype-free objects, so a field
  named `constructor` can no longer corrupt duplicate detection.
- The single-field factory no longer lets an absent `source`/`strip` override
  scheme defaults with `undefined` (crashed on minimal configs).

Performance
- **PER-001:** the audit is scoped to the saved instrument (conservatively
  auditing everything when the instrument or dictionary is unknown, e.g. some
  import/API contexts); fields claimed by two rules are skipped exactly like
  the client; an unrelated-instrument save now reads no data at all.
- **PER-002:** hard rule caps (ID length ≤ 64, ≤ 32 candidate lengths,
  keepChars ≤ 64, expectedIds ≤ 9999) plus a per-rule pooled work budget that
  shrinks the scan cap for expensive configs (identical formula in both
  runtimes; over-cap input gets "too long to scan", never a slow parse), and
  keystroke validation is debounced (150 ms; change/blur immediate). The
  review's 100–199-length config (9.25 s per parse) is now a save-time
  rejection; the worst still-legal config parses in ~100 ms at its cap.
  Huge min/max values no longer allocate a giant candidate array (browser or
  server); the pooled input cap dropped 8192 → 4096.

Accessibility and UX
- **A11Y-001:** messages are polite live regions (`role=status`,
  `aria-live=polite`, stable ids) wired via `aria-describedby`; inputs carry
  `aria-invalid`; block dialogs name fields by their visible label and focus
  the field. New `tests/a11y_dom_js.cjs` locks the DOM contract; live
  screen-reader verification added to `docs/TESTING.md`.
- **A11Y-002:** pooled junk-chip text darkened `#b26a00` → `#8a5500` on
  `#fbf6e8` (3.93:1 → 5.75:1, WCAG 2.2 AA for normal text).
- **UX-001:** configuration errors attach to their field when it is on the
  page, fall back to one page-level notice otherwise, and surveys show a
  generic "checking unavailable" line instead of technical detail (staff still
  see everything on data-entry forms, in the dialog gate, and in the log).
- **UX-002:** presence checks replace `empty()` (a pattern of `"0"` counts),
  the pattern box states the uppercase normalization and the ASCII subset, and
  save-time validation means designers see errors in the dialog, not typists.
- **UX-003:** enforcement copy now says BROWSER form/survey save everywhere;
  read-only/disabled fields never arm the save blocker (no more traps on
  `@READONLY` fields); the advisory dialog no longer double-prompts when a
  save-button click is followed by its own submit.
- **CMP-001 (partial):** everything below the vendored core now lives in one
  IIFE publishing exactly one global (`window.INSPIREUniversalValidator`); the
  legacy `QRCheck`/`QRID*`/`__QRIDGuard` globals are gone, and the config
  travels only through the inert JSON node (no config global, no inline config
  script). JSMO/`tt()` translation integration remains future work and is
  disclosed as a known limitation (English-only messages).

Claims, docs, assurance
- **PRE-004/DOC-001:** the Repo-facing description, class header, README,
  INSTALL, and settings copy no longer claim API/import audit coverage — they
  describe a best-effort post-save audit wherever REDCap fires the hook, with
  the live-instance verification step linked; "the server always logs" removed
  (off mode exists); stale test counts replaced by the actual suite list.
- **PRE-001/002/003:** recorded as explicit release-gate blockers in
  `docs/TESTING.md` (public SemVer release + anonymous download, current REDCap
  security scan, executed live matrix incl. browsers and a screen reader).
- **TST-001:** hook suite grown 14 → 56 checks (strict-pid mocks, privacy modes
  on success and exception paths, event/instrument scoping, repeats,
  duplicates, isolation, HMAC, `validateSettings`); annotation suite 30 → 52
  (shared-validator coverage); risky list 22 → 34 patterns + length-cap and
  measured-time checks; new 19-check DOM/a11y suite; PHP matrix 7.4/8.1/8.3 in
  CI so the declared floor is tested.
- **CI-001/PKG-001:** workflow token limited to `contents: read`; actions
  pinned to commit SHAs; new `package` job builds `universal_validator_vX.Y.Z.zip`
  from `git archive` and verifies required files, excluded dev trees
  (`.github`, `reports` via `export-ignore`), JSON validity, and namespace
  match.

## 0.4.0 — bulk configuration + repositioning

Driven by first live-REDCap field testing: configuring many fields one picker
click at a time doesn't scale, and the module under-sold what it validates.

- **`@UVALIDATE` field annotations** — a second configuration channel. Tag fields
  in the Online Designer's Action Tags box or the `field_annotation` column of
  the data dictionary CSV (bulk setup = one spreadsheet column + one upload).
  Forms: bare tag (default check), `@UVALIDATE=<algorithm>`, or full-rule JSON
  (`type`, `algorithm`, `source`, `pattern`, `strip`, `keepChars`, `idLengths`,
  `idMinLen`, `idMaxLen`, `expectedIds`, `blockSave`, `note`). Malformed tags,
  unknown keys, catastrophic patterns, and tags on non-text fields all surface as
  per-field configuration errors, never silent no-ops. Identically-tagged fields
  are grouped into one rule. Parsing lives in the new `php/AnnotationRules.php`
  (pure, no REDCap dependency) with 30 unit checks in `tests/annotation_php.php`,
  wired into CI.
- **Fast entry** — each dialog rule gets a text box for comma/space-separated
  field names, merged with the field pickers. Names are checked against the data
  dictionary; misspellings show a configuration error naming the bad field.
- **Rule labels** — an optional per-rule note so a project with many rules stays
  readable ("Specimen IDs", "Legacy screening codes").
- **Repositioning** — renamed to *Universal Field Validator — IDs, codes &
  patterns*: check-character IDs remain the flagship, and the regex side (any
  structured value, no administrator-added validation types needed) is now
  first-class in the name, description, README, and dialog labels.
- Configure-dialog copy rewritten around "one rule, many fields" (the field
  picker's + button, fast entry, annotations).

## 0.3.0 — REDCap-standards conformance

Addresses `reports/final-adversarial-review-2026-07-07.md` (no runtime bugs; five
conformance/maintainability findings, all closed).

- **Framework:** `framework-version` 9 → 14 (the version REDCap 13.7.0, our
  declared floor, supports) and the pre-framework-12 hook `permissions` block is
  removed, per the official docs.
- **Settings UI:** `branchingLogic` removed from the repeatable `sub_settings`
  (the official docs warn of known issues with that combination); the pooled-only
  settings are labeled "Pooled only:" instead.
- **Privacy:** the `none` log mode is now a true minimal-identifier mode — it
  hashes the record ID as well as omitting the value (record IDs can themselves be
  identifying at some sites). `hashed`/`raw` keep the raw record ID so staff can
  fix the record; setting text and docs now state exactly what each mode stores.
- **JavaScript:** one public namespace, `window.INSPIREUniversalValidator`
  (config, engine, factories, validators, guard), per REDCap JS guidance; the
  individual upstream globals remain as deprecated aliases for the
  JavaScript-Injector contract.
- **Docs:** the stale `engine.js` provenance header now points to `js/README.md`'s
  authoritative deviation list (a future re-vendor must not silently drop the
  hardening); README/tests README count the current six-test CI matrix; new
  `docs/TESTING.md` manual REDCap integration checklist (classic, longitudinal,
  repeating, survey, API/import, log modes, security spot-checks).

## 0.2.0 — adversarial-review hardening

Addresses the findings in `reports/adversarial-review-2026-07-07.md`.

Security
- **UV-001:** the client config is embedded as inert JSON in a
  `<script type="application/json">` block and parsed with `JSON.parse`, hex-escaped
  (`JSON_HEX_TAG|HEX_AMP|HEX_APOS|HEX_QUOT`, no `JSON_UNESCAPED_SLASHES`). A project
  setting can no longer break out of the inline script (stored XSS).
- **UV-002:** all config-derived text (regex class bodies, config-error messages)
  is HTML-escaped before it reaches `innerHTML` in the client (DOM XSS).
- **UV-006:** `idPattern` is rejected at config time if it has nested/adjacent
  unbounded quantifiers, and per-field input-length caps bound the work (ReDoS).

Server-side coverage
- **UV-003:** `redcap_save_record` now mirrors the full client rule set — single
  and pooled fields, check character, format pattern, and regex-only.
- **UV-004:** server reads the exact saved event and repeat instance instead of the
  first matching value (fixes longitudinal / repeating-instrument audits).
- **UV-005:** invalid-ID logging no longer stores raw identifiers by default; the
  new **log-values** setting chooses hash (default) / none / raw / off.
- **UV-007:** server reads all fields in one `getData` call; the client
  `MutationObserver` is disconnected when a field never appears.

Configuration & tests
- **UV-008:** exposes exact ID length(s), min/max, and keep-chars for pooled rules;
  `expected-count` and lengths are strictly validated (a bad value is a visible
  config error, not silent coercion). Adds a `compatibility` block.
- **UV-009:** PHP normalization is multibyte-safe (`mb_strtoupper`, code-point
  splitting, `\p{Nd}` source extraction) so client and server agree on Unicode.
- **UV-010:** parity tests now cover `normalize` and `scheme_ops` (643 rows), a new
  `pooled_fixture.json` freezes the pooled parser across both runtimes, and CI adds
  `php -l` and a fixture-staleness check.

Follow-up (fix-validation review, `reports/fix-validation-review-2026-07-07.md`)
- **P2:** the server now mirrors the browser's catastrophic-pattern gate.
  `CheckCharacter::riskyPattern()` (the byte-identical PHP twin of
  `QRID_riskyPattern`) is checked in `getRules()`, so a risky pattern is a config
  error on both sides; `matchesPattern()` and the pooled `patTest()` treat a PCRE
  engine failure (backtrack/recursion limit) as "not a real (non-)match" — the
  pooled path bails to *unconfigurable* rather than logging a false invalid-ID;
  and `pooledState()` rejects risky patterns. An adversarial review of that fix
  then found two gaps, also closed here: the heuristic now catches **bounded**
  nested quantifiers (`([0-9]{1,20}){1,20}`), not only `+`/`*`, and both runtimes
  use an explicit ASCII whitespace class instead of `\s` (JS `\s` matches Unicode
  whitespace, PCRE `\s` does not — a silent parity gap). New `risky_js.cjs` /
  `risky_php.php` lock the two heuristics to one shared list; a differential over
  thousands of generated patterns (including Unicode whitespace and bounded
  quantifiers) shows zero divergence.
- **P3:** added `.gitattributes` (`* text=auto eol=lf`) so checkouts stop showing
  phantom CRLF churn.

## 0.1.0 — scaffold

Initial standalone REDCap external module extracted from the JavaScript-Injector
script.

- Config-driven client validation on data-entry forms and surveys (no code
  pasting, no JavaScript Injector dependency).
- Repeatable per-rule settings: field type (single/pooled), fields, method,
  payload source, format pattern, separators, expected pool size, and per-rule
  enforcement (informational / advisory / compulsory).
- `js/engine.js` vendored from the `qrcode_generation` combined validator, config
  now injected by the module.
- `php/CheckCharacter.php`: PHP port of all 11 check-character algorithms for the
  server-side `redcap_save_record` guard.
- Parity harness: `tests/parity_js.cjs` (JS, 420/420 green) and
  `tests/parity_php.php` (PHP) against the shared Python-generated fixture; CI in
  `.github/workflows/parity.yml`.
