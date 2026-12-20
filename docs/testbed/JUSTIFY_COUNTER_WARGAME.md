# Wargame run sheet: @UVJUSTIFY, @UVCOUNTER, and the save and lookup regressions

Live test of release 2.5.0 on chpr-redcap.org (REDCap 17.0.6). It goes past
`JUSTIFY_LIVE_ACCEPTANCE.md` and the offline suites (`tests/justify_*`,
`tests/counter_*`, `tests/lookup_*`, `tests/exists_*`, `tests/unique_*`), which
run the module against stubs. Here every row runs on a real server, and the
rows pick the cases the suites cannot reach: invisible characters typed into a
real browser, two saves racing for one number, record rename, delete and
re-creation, DAG moves, imports, surveys, Multi-Language Management, a project
of 55,000 records, and a lookup the server answers late or not at all.

Each row names the action, the result the docs or the code promise, and where
that promise is written. Cites are short: `ex:5367` is line 5367 of
`docs/action_tag_validation_examples.md`, `RM:2511` is line 2511 of
`README.md`, `eng:8907` is `js/engine.js`, `UV:5435` is
`UniversalValidator.php`, `JLA` is `docs/testbed/JUSTIFY_LIVE_ACCEPTANCE.md`.
Results go in `reports/deploy/LIVE_TEST_v2.5.0_justify_counter_wargame.md`, one
line per row: PASS, FAIL (a defect, with steps, expected, seen and the code
location) or BLOCKED (with why).

## Test projects

Three new projects, made by uploading a REDCap project XML file (New Project,
"Upload a REDCap project XML file"), so events, arms, repeating forms, surveys
and the Missing Data Codes come in one step. The XML files and the large seed
file come from `docs/testbed/wargame/gen_wargame.py`. pids 149 and 151 are not
touched.

| Project | Shape | Records |
|---|---|---|
| WJ `UV WARGAME JUSTIFY 2.5.0` | Longitudinal, arm 1, events `visit_a_arm_1` and `visit_b_arm_1`; `wj_rep` repeats in `visit_a_arm_1`; surveys `wj_svy_paged` (one section per page) and `wj_svy_flat` (all on one page); Missing Data Codes `UNK`, `NA`; arithmetic in conditions on | about 8, made on the forms |
| WC `UV WARGAME COUNTER 2.5.0` | Longitudinal, arm 1 (`screen`, `visit_1`, `visit_2`, `unsched` repeating event) and arm 2 (`screen`, `visit_1`); `wc_kit` repeats in `visit_1_arm_1`; survey `wc_svy` (two pages, Save & Return on); DAGs `north` and `south` added on the DAG page; arithmetic on | about 60, made on the forms, by import and by parallel saves |
| WL `UV WARGAME LOOKUP 2.5.0` | Classic, form `wl_main` | 55,000, imported in 6 files with the Data Import Tool |

The module is enabled for all projects on this server, so each new project
has it at once. Project settings set per row below: *Enable arithmetic in
conditions* (WJ, WC), the durable Validation scan where the system allows it.

System settings this run may change, each put back at the end of its row:
*Live lookups: how long a save waits* (`lookup-save-hold-ms`), *Live lookups:
new values a minute* (`lookup-new-values-per-minute`) and *Live lookups — turn
OFF the value index* (`lookup-index-system-off`). They act on every project
of the server for the minutes the row runs.

To remove it all afterwards, delete the three projects (Other Functionality,
"Delete the project"; an administrator can then purge them at once in Control
Center). Disabling the module in a project deletes that project's value index
rows. The `@UVCOUNTER` ledger rows of WC stay in `uv_counter_*` (the module
keeps them on purpose, ex:5675); they hold only WC's pid, record ids,
usernames and keyed hashes, and a DBA can delete them by `project_id`.

## Tools the rows use

- Page config: `JSON.parse(document.getElementById('inspire-validator-config').textContent)`.
- Save hold timer: wrap the module's ajax object (`QRID_COMBINED_CONFIG.jsmoName`)
  so a lookup answer comes back late, then time from the Save click to the
  form's `submit`/`beforeunload` with `performance.now()`.
- Network watch: list requests after the Save click; a module ajax request
  there means Save asked the server.
- Parallel saves: post the data entry form for several records with `fetch`
  at once, from one page, with the page's `redcap_csrf_token`.
- Module log: External Modules, View Logs, filtered by record.

---

## Section WJ: @UVJUSTIFY (project WJ)

Form `wj_main` on `visit_a_arm_1` unless the row says otherwise. "Held" means
the save is refused with `Cannot save yet — please fix the flagged field(s):`
and a line per field; "(or give a reason in “X”)" ends a line that a reason
can still release.

### WJ-A What counts as a reason

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-1 | `jm_wt` = 300 (hard 30 to 250 kg), leave | Range note, reason note "Fix this value, or say why it is right in “Why this weight”." Held, line ends "(or give a reason in “Why this weight”)" | ex:5338, eng:8888 |
| WJ-2 | Reason = one space; then a tab; then a line break (notes field `jm_dose_why` for `jm_dose`) | Each: still held, reason note stays | ex:5367 |
| WJ-3 | Reason = U+00A0, U+2007, U+202F, U+3000, U+200B, U+200C, U+200D, U+2060, U+FEFF, U+00AD, U+180E, U+115F, U+3164, typed one at a time by script | Each alone: still held. U+180E, U+115F and U+3164 are the edge of the blank set (White_Space plus Default_Ignorable); record each | ex:5367, J3A-3 |
| WJ-4 | Reason = "." (one visible character) | Released, saves | ex:5376 |
| WJ-5 | Reason = an emoji, then right-to-left text "سبب", then combining mark alone U+0301 | Emoji and Arabic release. Record what a combining mark alone does (it is not in the blank set, so expect released) | ex:5367 |
| WJ-6 | Reason = `<script>alert(1)</script>` and `"><img src=x onerror=alert(1)>`, save; reopen | No alert at any time. Module log entry has no reason text | ex:5404 |
| WJ-7 | Reason = 10,000 characters in the notes field `jm_dose_why` | Saves; no slowdown over 1 s on typing; log has no reason text | ex:5404 |
| WJ-8 | Reason = `UNK` with the "M" button | Held: a Missing Data Code is no reason | ex:5371 |
| WJ-9 | Reason = `unk` typed by hand (lower case) | Record what the page and audit do; REDCap codes are case sensitive, so expect it counts as a reason | ex:5371 |
| WJ-10 | Reason field `jm_bw_why` is a dropdown; pick a choice, then the blank choice | Choice releases; blank choice holds again | ex:5340 |
| WJ-11 | Radio reason `jm_total_why`: pick, then "reset" link | Reset holds again within a second, with no other click | JLA J3 |

### WJ-B Which rules a reason releases

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-12 | `jm_bw` = 5.0 (soft 2.5 to 4.5, hard 0.5 to 6, confirm) | Save asks "Save anyway?" with line "(or give a reason in …)". With a reason given, no dialog | ex:5394 |
| WJ-13 | `jm_dose` = 600, `jm_max` = 500 (`@UVASSERT` hard) | Held; reason in notes releases | ex:5357 |
| WJ-14 | `jm_score_a` = 15, `jm_score_b` = 9 (`@UVASSERT` arithmetic `[jm_score_a] + [jm_score_b] <= 20`, hard) | Held; radio reason releases; log `uvalidate-justified`, type `constraint` | ex:5357, ex:Level 7 |
| WJ-15 | `jm_wt0` = 60, `jm_wt1` = 70 (`@UVDELTA` max 5, confirm) | "Save anyway?"; reason releases with no dialog | ex:5357 |
| WJ-16 | `jm_wt_prev` on `visit_b_arm_1` = 90 after 60 on `visit_a_arm_1` (`@UVDELTA` vs previous-event) | Warns only, no reason note; save goes through; reason only labels the finding in the log | ex:5397, ex:7196 |
| WJ-17 | `jm_mother` = WJ-99 (no such record, `@UVEXISTS` with `"blockSave":"hard"`; the default only warns) | Held "not saved where it should be"; reason releases | ex:5357 |
| WJ-18 | `jm_uid` = `WG-12` (format fails) then `WG-001` while WJ-2 already holds `WG-001` (`@UVUNIQUE` hard) | A format break is released by the reason. A duplicate stays held, with no reason offered in the line or the note, even with the reason given | ex:5364 |
| WJ-19 | `jm_wo` (`@UVWRITEONCE` + `@UVRANGE`): save 300 with reason; reopen | Locked, range note, no reason note; clearing the reason still saves (locked field never holds) | ex:5365, JLA F5 |
| WJ-20 | `jm_off` = 999 (`@UVRANGE` blockSave off) | Warning only, no reason note, saves; log `invalid-id-saved`; with reason, `uvalidate-justified` | ex:5397 |
| WJ-21 | `jm_temp` reason field has its own `@UVALIDATE` pattern `.{10,}`; `jm_temp` = 45; reason "x" | `jm_temp` released, but `jm_temp_why` holds on its own pattern; a 10-character reason saves | ex:5376 |

### WJ-C A reason stands for the value it was saved with

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-22 | Save `jm_wt` = 300 with reason R1. Reopen. `jm_wt` = 310, leave | Note "The reason in “Why this weight” was given for an earlier value. …" Held, line ends "(or give a new reason in “Why this weight”)" | ex:5379, eng:8889 |
| WJ-23 | Same, then retype R1 exactly | Still held (same reason text) | eng:8909 |
| WJ-24 | Change `jm_wt` back to 300 on the page (the value R1 was saved with) | Released on the page: value equals the opened value | eng:8911 |
| WJ-25 | Save 300 with R1; then save `jm_wt` = 100 (valid); then 300 again with R1 unchanged | Page: R1 is older than the saved value, so `justifyStale` names `jm_wt` and the stale note shows. Log entry carries `reason_stale` | ex:5383, UV:6249 |
| WJ-26 | Shared reason: `jm_sys` = 250 and `jm_dia` = 150, both name `jm_bp_why`; save with one reason. Reopen, change only `jm_sys` to 260 | `jm_sys` stale and held; `jm_dia` still released. Changing the reason releases both | eng:8875 |
| WJ-27 | Data Import Tool: `jm_wt` = 320 for WJ-1 (reason not in file). Reopen | Stale note on open; config shows `"justifyStale":["jm_wt"]`; log on save carries `reason_stale` | ex:5383, JLA K2 |
| WJ-28 | Import `jm_wt_why` = new text only, then save the form with 320 | Released: reason now newer than value | ex:5383 |

### WJ-D Visibility, layout and keys

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-29 | `jm_hr` = 250 with reason row hidden by branching (`jm_hr_show` = 0) and text already saved in it | No reason counted, held, note asks | ex:5371 |
| WJ-30 | Show the row, reason present | Released | ex:5371 |
| WJ-31 | Press Enter in `jm_wt` with a broken value and no reason; then Enter in the reason field with a reason | First held, nothing saved; second saves | JLA E1 |
| WJ-32 | "Save & Go To Next Form" and "Save & Exit Form" with a broken value and no reason | Both held | eng:4859 |
| WJ-33 | Reason field label holds `Why $& $$ <i>x</i> "q"` | The note shows the label text literally; `$&` not replaced; no HTML runs | eng:8943 |
| WJ-34 | Repeating `wj_rep`: instance 1 broken with reason, instance 2 broken without | Instance 2 held; instance 1 saves; log entries carry their instance | ex:5402 |
| WJ-35 | Same form on `visit_b_arm_1`: a reason saved on `visit_a` does not carry | `visit_b` held until its own reason | ex:5402 |

### WJ-E Surveys and languages

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-36 | Open `wj_svy_paged` for WJ-3. Page 1: `js_wt` = 300 and reason on the same page | Held until reason, then Next goes on | ex:5390 |
| WJ-37 | Page 2: `js_far` = 300; its reason sits on page 3 | Config error under `js_far` (refused), the range rule holds alone, line offers no reason | ex:5390, JLA A1 |
| WJ-38 | Submit; check log | `uvalidate-justified` for `js_wt`; no reason text | ex:5402 |
| WJ-39 | `wj_svy_flat`: same pair split over two sections on one page | Allowed (no config error); reason releases | ex:5390 |
| WJ-40 | MLM: add language `fr` in the project; `jm_mlm` message map `{"en":…,"fr":…}`; switch to fr on the form | Note shows the French text; English after switching back | ex:5354 |

### WJ-F Refused configurations (form `wj_bad`)

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-41 | Open `wj_bad` | Each field shows "⚠ Validator configuration error: …" for: reason with `@DEFAULT`, `@READONLY`, `@HIDDEN-SURVEY`, `@CALCTEXT`, `@RICHTEXT`, `@UVWRITEONCE`, `@UVCOUNTER` (in WC), record id, a calc field, a checkbox, a yes/no, a field on another form, the field itself, tag twice, no rule, `@PLACEHOLDER='not @DEFAULT'` on the reason field, `@UVJUSTIFY=[x]`, `"when"`, `"blockSave"`, an event-prefixed reason. `@HIDDEN-PDF` on a reason field is not refused | ex:5414-5462 |
| WJ-42 | Put a value on each refused field that breaks its own rule | Each own rule still runs and holds; no line offers a reason | JLA A3 |

### WJ-G Audit and scan

| # | Action | Expect | Cite |
|---|---|---|---|
| WJ-43 | After WJ-1..WJ-35, read the module log for WJ-1 | One entry per finding change; `uvalidate-justified` with `justified_by`; no entry holds any reason text; `fingerprint` and `finding` keys | ex:5402, JLA notes |
| WJ-44 | [durable scan allowed] Run the Validation scan | Summary "… and N saved with a reason"; column "Saved with a reason"; CSV `justified` column and `# justified_rows` | ex:5407 |

---

## Section WC: @UVCOUNTER (project WC)

Form `wc_screen` on `screen_arm_1` unless the row says otherwise. Each saved
number is read back from the field and from the notice on the next page.

### WC-A Numbering basics

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-1 | Open a new record | Every counter box is read-only, placeholder "Assigned when the record is saved" | ex:5487, eng:8990 |
| WC-2 | Save record 1 with nothing filled | `c_all` = 1; counters with `when` stay blank. Next page: "Saved. The module wrote: Record 1, … was given the number 1." | ex:5478, ex:5492 |
| WC-3 | Records 2 to 5: eligible and consent Yes | `c_elig` 1..4, `c_from` `S-0501`..`S-0504`; `c_wide` (no `when`, from 998, `X{seq:3}`) reads `X998` on record 1, then `X999`, `X1000`, `X1001`, `X1002` | ex:5611, ex:5618 |
| WC-4 | Record 6: eligible blank; save. Then set eligible Yes; save | Not counted on first save; numbered on the second | ex:5509 |
| WC-5 | Record 2: set eligible No; save | Number stays; audit says "Numbered, but no longer counted" (`no-longer-counted`) | ex:5509 |
| WC-6 | `c_arith`: scores 4+4+3 then 4+4+4; save each | 11: not counted. 12: numbered in its DAG count | ex:5524 |
| WC-7 | `c_arith`: score_c blank | Not counted yet; numbered once filled | ex:5524 |

### WC-B Scope, with, key

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-8 | Records in `north`, `south` and no DAG, all eligible | `c_dag` counts apart: `north-0001`, `south-0001`, and `-0001` (empty DAG name) for no DAG | ex:5541, ex:5622 |
| WC-9 | Move a `north` record to `south`; save its form | Keeps `north-0001`; no new number. Record what the audit says about the field text now that `{dag}` differs | ex:5541 |
| WC-10 | `c_with` on sex × age group: 2 male adults, 1 female adult, 1 male child | Counts 1,2 / 1 / 1 | ex:5546 |
| WC-11 | `c_with` with sex blank | Not counted; numbered once sex is filled | ex:5552 |
| WC-12 | `c_with` with sex marked `UNK` | Not counted; audit says why | ex:5552 |
| WC-13 | `c_key` (repeat same): records 20 and 21 with `national_id` "A-007" and " a-007 " | 21 gets 20's number | ex:5582, ex:5594 |
| WC-14 | `c_key` with ids `007` and `7` in a number-validated key field | Same person | ex:5594 |
| WC-15 | `c_key_none`: second entry of a person | Field stays blank | ex:5582 |
| WC-16 | `c_key_strat` (scope dag, distinct stratum): same person in `north` and `south` | Numbered in each DAG | ex:5588 |
| WC-17 | `c_case` (caseSensitive true): "A-007" vs "a-007" | Two people | ex:5594 |
| WC-18 | `c_user`: saves by the tester | One count for this user; survey saves give none (WC-31) | ex:5544 |
| WC-19 | `c_arm`: a record in arm 1 and arm 2, eligible on both screens | One number in each arm | ex:5543 |

### WC-C Events and instances

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-20 | `wc_visit`: `v_each` (each event) on visit 1 and visit 2, attended | One count across events: 1, 2 | ex:5563 |
| WC-21 | `v_each_scope` (each event, scope event) | Visit 1: 1; visit 2: 1 | ex:5565 |
| WC-22 | `wc_kit` repeating: instances 1..3 | `K00001`..`K00003`; a new instance after deleting instance 2 gets `K00004` | ex:5567, ex:5668 |
| WC-23 | `k_bad` (default each on a repeating form) and `u_bad` (each event on the repeating event) | Config errors | ex:5569 |
| WC-24 | `wc_unsched` repeating event, instances 1..2 | Instance numbers 1, 2 | ex:5567 |

### WC-D Races, blanks and tampering

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-25 | 20 new records saved in parallel (`fetch`, one page) | `c_all` holds 20 distinct numbers; no repeats; gaps allowed; log has 20 `numbered`. From one login REDCap kills some parallel posts as duplicates ("MySQL server has gone away"): save each cut record again and record whether it is numbered | ex:5471 |
| WC-26 | Two tabs on one record; tab A saves (number written); tab B, opened before, saves | Number written back after tab B blanks it | ex:5665 |
| WC-27 | Remove `readonly` with the console; type a number another record holds; save | Field text kept (never written over); audit `differs` "Not the number the counter gave". Record whether the duplicate number shows | ex:5665, ex:5728 |
| WC-28 | Clear the field with the console; save | Number written back | ex:5665 |
| WC-29 | Import `c_all` = 999 for a new record (counter field set by import) | No number by import; on next form save the field holds text: `differs` | ex:5657, ex:5728 |
| WC-30 | Import a new eligible record without counter values; open and save | Numbered on that save; before it, scan lists `not-numbered` | ex:5657 |

### WC-E Surveys

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-31 | `wc_svy` page 1 eligible Yes, Next | No number yet | ex:5650 |
| WC-32 | Save & Return Later | No number | ex:5650 |
| WC-33 | Return, submit | Numbered; `sv_user` gets none (no username); no notice page | ex:5544, ex:5650 |
| WC-34 | Counter row on the survey page | Hidden whatever branching says | ex:5650 |
| WC-35 | `sv_key` with an Identifier key on the survey | Config error | ex:5597 |
| WC-36 | Staff saves the survey form afterwards | `sv_user` numbered then | ex:5544 |

### WC-F Record life

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-37 | Rename record 3 to 3R; save its form | Keeps every number; no new log `numbered` | ex:5680 |
| WC-38 | Delete record 4; create a new record with id 4; save | Old entry retired; new record 4 gets the next number; log `retired` then `numbered` | ex:5668 |
| WC-39 | Delete record 20 (has `c_key` person "A-007"); create record 22 with "A-007" | `c_key`: keeps the person's number | ex:5668 |
| WC-40 | Delete the record's `wc_kit` instance 1; save instance 3 | Instance 1's number retired; others keep theirs | ex:5668 |
| WC-41 | (Last) Other Functionality, Erase all data; create record 1 again | `c_all` continues after the last number given, not 1 | ex:5675 |

### WC-G Settings changes and chains

| # | Action | Expect | Cite |
|---|---|---|---|
| WC-42 | Change `c_dag` scope to project after numbers given; save a record | Paused: no number, rule problem in log with the "changed after it gave numbers" text | ex:5686 |
| WC-43 | Put the scope back; save | Resumes | ex:5686 |
| WC-44 | Raise `c_from` `from` to 900 | Next number 900; lowering to 10 later does not go back | ex:5611 |
| WC-45 | Change `c_elig` `when` | Not paused; new rule applies to new numbers | ex:5686 |
| WC-46 | Field `c_pre` already holds `7` and `abc` on two records before its tag is added; add `@UVCOUNTER`; save another record | New numbers start at 8; record with 7 adopts it on its next save; `abc` reported `differs` | ex:5681 |
| WC-47 | `c_loop_a` and `c_loop_b` read each other in `when` | Both refused | ex:5662 |
| WC-48 | `c_chain` `when` reads `c_samp`; one save | `c_chain` numbered after `c_samp` in the same save | ex:5662 |
| WC-49 | Systematic sampling: 10 eligible in `north`; open `wc_consent` for each (`samp_consent` carries `"blockSave":"hard"`) | `samp_pick` = 1 on the 5th and 10th; `samp_consent` required only there | ex:5630 |
| WC-50 | `c_rng` (`@UVCOUNTER` + `@UVRANGE` hard 1..3) at number 4 | Range note shows; save never held | ex:5701 |
| WC-51 | `wc_bad` | Config errors for each invalid option set of ex:5731-5800 that the dictionary can hold, plus `format` with date validation, a checkbox `with`, `when` reading the counter's own field, `@UVJUSTIFY` naming a counter field | ex:5731 |
| WC-52 | Log mode `hashed`, then `none`, then `off` (project setting); save a record each | `uvalidate-counter` with hash; without number; nothing | ex:5705 |

---

## Section WX: tags together

| # | Action | Expect | Cite |
|---|---|---|---|
| WX-1 | WJ: `jm_mother` (`@UVEXISTS` + reason) with a lookup held 5 s by the ajax wrapper; reason already given; Save | Save waits up to the hold time, then goes on by itself; reason does not skip the wait | ex:5395, RM:2511 |
| WX-2 | WJ: `jm_uid` duplicate while lookup is slow: answer arrives after the hold | Save goes through (no verdict yet); next page notice names the record and field; log `invalid-id-saved` | RM:2537 |
| WX-3 | WC: `c_elig` `when` reads a calc field fed by a counter | Counter numbers after the one it reads; calc value on next open | ex:5662 |
| WX-4 | WC: a rule that returns values (`@UVRANGE` `"return"`) naming a counter field. No fixture in gen_wargame.py yet: add one before running | Refused | ex:5703 |

---

## Section WL: save and lookup regressions (project WL)

`wl_main`: `wl_code` (`@UVUNIQUE` hard) holds `C000001`..`C055000` on 55,000
records; `wl_half` (`@UVUNIQUE`) holds values on 30,000 records; `wl_ref`
(`@UVEXISTS={"in":"[wl_code]"}`). Times are wall clock in the browser, five
runs each, median and maximum.

| # | Action | Expect | Cite |
|---|---|---|---|
| WL-1 | Read the three system settings; write them down | Defaults blank (1500 ms, 120 a minute, index on) or what the server has | config.json:117 |
| WL-2 | Open a new record; watch network | One `lookup-batch` request for the lookups of the page open (or none for blank fields) | RM:2515 |
| WL-3 | Type a value, leave, wait for the answer, Save; watch network after the click | No module request after the click | RM:2509 |
| WL-4 | Wrap ajax to answer after 5 s; type a value in `wl_code`, Save at once. Only a lookup whose answer can block holds the save, so a field on the page default (`blockSave` off) never waits | Save goes on by itself at 1.5 s (±0.2); "Checking a value, then saving" shows after 300 ms; no dialog | RM:2511, eng:4830 |
| WL-5 | Same with the answer after 0.5 s | Save goes as soon as the answer lands (~0.5 s) | eng:4891 |
| WL-6 | Answer never comes (ajax wrapper drops it) | Save at 1.5 s; post-save audit checks the value | RM:2511 |
| WL-7 | [system setting change] hold = 0, then 3000, then 10000, then 10001 | 0: no wait; 3000: 3 s; 10000: 10 s; 10001 refused (page keeps 1500) | UV:3088 |
| WL-8 | 130 new values in under a minute (script dispatches change events). The module framework sends one request at a time, so one page may not reach 120 a minute: record the rate reached | First 120 answered; the rest "could not check" ("too many checks in the last minute"); save goes through | RM:2520, LiveLookups.php:420 |
| WL-9 | Repeat 10 values asked in the last ten minutes after the throttle | Answered from the not-counted path | RM:2520 |
| WL-10 | Before the cron has built `wl_code` (55,000 values): look up an existing and a new value. The cron builds the index of a field only after a page has asked about it | "could not check" at once, never a wait; save goes through | RM:2573 |
| WL-11 | Same for `wl_half` (30,000 values) | Read from the data table: record the time | RM:2573 |
| WL-12 | After the cron run (`uv_lookup_index`, up to 5 min): look up existing, new, and `c000001` (case) and ` C000001 ` (spaces) | Existing: "already recorded (record …)"; new: "No other record holds this value."; case and spaces fold to the same key. Each answer takes the request time only (well under 1 s) | RM:2564 |
| WL-13 | `wl_ref` (`@UVEXISTS`) with `C054999` and `C099999` | Found / not found, same speed as WL-12 | RM:2548 |
| WL-14 | Import 10 new records with new codes; look one up at once | Found: index catches up from the log | RM:2587 |
| WL-15 | Rename a record; look up its code | Answer names the new id | RM:2613 |
| WL-16 | Change `wl_half`'s field label in the Online Designer; look up `wl_code` | `wl_code` keeps answering from the index (only the changed field rebuilds) | RM:2607 |
| WL-17 | [system setting change] index OFF; look up `wl_code` and `wl_half` | `wl_code` (> 50,000): "could not check"; `wl_half`: data-table read, record the time; save never waits past the hold | RM:2644 |
| WL-18 | Index back ON | Answers as in WL-12 | RM:2644 |
| WL-19 | Open a form, another tab saves the same `wl_code` on another record, first tab saves | Saves (old answer); next page notice names record and field, not the value | RM:2537 |
| WL-20 | Six lookup fields on one form open | One batch request, not six | RM:2515 |

---

## Recording the run

For each row: PASS, FAIL or BLOCKED, what was seen, and for timing rows the
five times. A FAIL also gets its steps, the expected result (with the cite), what was seen, and the code
location. The module is not changed during this run; fixes go to a separate
session.
