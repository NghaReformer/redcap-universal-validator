# Live wargame: @UVJUSTIFY, @UVCOUNTER, save hold and lookups on v2.5.0

Run on 2026-12-03 against chpr-redcap.org (REDCap 17.0.6, module v2.5.0 per the Control
Center), from the Claude desktop app's built-in pane signed in as ngha.ndze (administrator),
with one login and one tab. The run sheet is [`docs/testbed/JUSTIFY_COUNTER_WARGAME.md`](../../docs/testbed/JUSTIFY_COUNTER_WARGAME.md).
The fixtures come from [`docs/testbed/wargame/gen_wargame.py`](../../docs/testbed/wargame/gen_wargame.py)
and the three XML files it writes.

The module was not changed. Every defect below goes to a fix session.

## Test projects

| pid | Title | Made from | State after the run |
|---|---|---|---|
| 158 | UV WARGAME JUSTIFY 2.5.0 (WJ) | `uvwg_justify.xml` | Records WJ-1, WJ-2, WJ-3; `jm_off` changed to `@UVASSERT` by a dictionary edit during the run |
| 160 | UV WARGAME COUNTER 2.5.0 (WC) | `uvwg_counter.xml` | About 75 records; DAGs North (8727) and South (8728); dictionary edited by WC-42 to WC-46 (`c_from` now `"from":10`, `c_elig` reads `[eligible]` only, `c_pre` carries `@UVCOUNTER`) |
| 161 | UV WARGAME LOOKUP 2.5.0 (WL) | `uvwg_lookup.xml` | 55,000 seeded records plus 90001 to 90050 |

pid 159 is an empty project left by a failed upload of the WC XML (the event label made a
unique event name REDCap refused). pids 149 and 151 were not touched.

The three server-wide settings changed for WL-7 (`lookup-save-hold-ms`) were put back and
read back afterwards: hold blank, new values per minute blank, index switch off.

### Cleanup

1. Delete pids 158, 159, 160 and 161 (Project Setup, Other Functionality, Delete the project).
2. The `@UVCOUNTER` ledger keeps the rows of pid 160 in `uv_counter_def`, `uv_counter`,
   `uv_counter_entry` and `uv_counter_unit` after the project is deleted. Remove them with
   `DELETE ... WHERE project_id = 160` on each table if they should go. Keep them until
   D3 is understood: record 106's rows are its evidence.
3. The lookup index of pid 161 (`uv_lookup_*` tables) holds about 55,000 keys of
   `wl_code` and 30,000 of `wl_half`.

## Summary

| Section | Pass | Fail | Blocked | Not run | Fixture fix |
|---|---|---|---|---|---|
| WJ (44 rows) | 38 | 2 (WJ-25, WJ-27 on form-made records: D2) | 2 (WJ-16: D1; WJ-44: scan off) | 1 (WJ-40) | 1 (WJ-17) |
| WC (52 rows) | 47 | 1 (WC-25 partial: D3) | 0 | 3 (WC-40, WC-41, WC-52) | 1 (WC-49) |
| WX (4 rows) | 0 | 0 | 0 | 4 (WL-19 covers WX-2's duplicate on save) | 1 (WX-4 has no fixture) |
| WL (20 rows) | 14 (WL-7 at 3000 and 10001 only) | 0 | 1 (WL-8) | 5 (WL-9, WL-15 to WL-18) | 0 |

Defects found:

| # | Severity | Short |
|---|---|---|
| D1 | Low | Two identical `@UVJUSTIFY` tags pass on the form but block saving the project settings |
| D2 | High | REDCap 17.0.6 writes the record id line last when a form save makes a record, so the log reader never finds the record's start: stale reasons are never caught on the server and `@UVWRITEONCE` audits report "not checked" |
| D3 | Medium | A record whose first save REDCap killed half way is never audited again: no counter numbers, no rule findings, no log entry |

## Defects

### D1 (Low): identical duplicate @UVJUSTIFY: the form allows it, the settings preflight refuses it

Steps on pid 158:

1. `wb_twice` on form `wj_bad` carries `@UVJUSTIFY={"reason":"[wb_twice_why]"}` twice, byte for byte.
2. Open `wj_bad` for any record: `wb_twice` shows no configuration error; the reason works.
3. Open the project's module settings, switch on "event and instance references" and save.

Expected (ex:5429-5431): a field given the tag twice is refused, in both places.

Seen: step 2 accepts the field. Step 3 refuses the whole settings save with "The
configuration was NOT saved" and the line "field "wb_twice" is given @UVJUSTIFY 2 times".
No event or instance reference can be
turned on in the project until the field is edited, and the form never said it was wrong.

Code: `php/AnnotationRules.php:4578` (`groupMulti` merges byte-identical copies) against
`php/TemporalIntegration.php:40` (`temporalActivationProblems`), which runs
`Branching::fieldConflicts` (`php/Branching.php:375-388`) over the raw `parseAllTags` rules.
Fix: make both paths judge the same rule list. Either `groupMulti` refuses a second
`@UVJUSTIFY` of any text (what the docs say), or the preflight reads the grouped rules.

### D2 (High): the log reader cannot find the start of a record made by a form save

REDCap 17.0.6 writes the "Create record" row of a data-entry save with the record id line
last. Two rows from pid 158's Logging page:

- WJ-1, made by saving `wj_main` (not the record id form): `jm_wt = '300', jm_wt_why = '…', … , wj_main_complete = '0', record_id = 'WJ-1'`
- WJ-2, made by saving `wj_enrol` (the record id form): `we_name = '…', wj_enrol_complete = '0', record_id = 'WJ-2'`

An import writes it first. WJ-3, made by the Data Import Tool:
`record_id = 'WJ-3', jm_wt = '300', jm_wt_why = 'Scale checked twice'`.

`ValueHistory::startOf` (`php/ValueHistory.php:597-621`) trusts a creating row only when
its record id line comes before every Text or Notes line, so a typed Notes value cannot
forge it. Every record made by a form save therefore reads as `unknown` with reason
`startrow`. On this server that is every record a person adds from a form.

Effects seen:

1. Stale reasons (JUS-1) are never caught on the server. WJ-2: save `jm_wt` = 300 with
   reason R1, then save `jm_wt` = 100 alone, reopen. The page config has no
   `justifyStale`. The same steps on WJ-3 (made by import) give
   `"justifyStale":["jm_wt"]`, the stale note on open, and a held save with
   "(or give a new reason in “Why this weight”)". `reasonOlderThanValue`
   (`UniversalValidator.php:1181`) answers "no" when the log cannot say, so the audit and
   the scan treat the old reason as standing too.
2. `@UVWRITEONCE` is never checked by the audit. WJ-1's first save logged
   `uvalidate-unconfigurable` for `jm_wo`: "the row of the project log that made the
   record could not be read plainly (its record id line comes after a Text or Notes
   value)". The page lock still works (WJ-19).

Expected: the docs (README.md:1806-1835, ex:5240-5260) describe the record id line as
coming first, and `WRITEONCE_LIVE_ACCEPTANCE.md` step I0 expects that order; that step was
never run live (the 2026-10-30 run stopped at A2).

The fix session should make the reader accept REDCap 17's order. The creating row is the
`INSERT` of `redcap_data` for this `pk`; a forged line needs a Notes value that ends the
row with exactly `<id field> = '<this record>'`. One option is to also accept a last line equal
to `<id field> = '<this pk>'` on that row, and treat the Text and Notes lines before it as
plain only when they follow the data dictionary's order (the rule the reader already uses
for later rows). Check the other REDCap versions the module supports for the order they
write.

### D3 (Medium): a record whose first save was cut off is never audited again

Steps on pid 160 (WC-25):

1. From one page, post 20 new records of `wc_screen` at once (`fetch`, `Promise.all`),
   records 101 to 120, `eligible` = 1, `consent` = 1.
2. REDCap answered 7 of the 20 with its own error page ("A 'MySQL server has gone away'
   error was detected … more likely that REDCap detected this request as a duplicate and
   killed it", or "An unknown error has caused the REDCap page to halt").
3. Six of the seven records exist anyway with the posted values.
4. Save each of them again.

Expected (ex:5471, ex:5665): the next save numbers a record the counter missed, or the
audit logs why it gave no number (`unsure` logs "REDCap's log could not say whether this
record was deleted since it was numbered").

Seen: 101, 102, 111, 112 and 118 (and 131, 135, 136, 142 from a second burst) were
numbered on the next save; 111 got back the `c_all` number 23 its cut request had taken.
Record 106 was not. It was saved five more times over 20 minutes, past
`CounterAssigner::STALE_CLAIM_SECONDS` (300). Every counter stays blank, the next page
shows no notice, and the module log has no entry for 106 at all. Setting `c_rng` = 9 (its
`@UVRANGE` allows 1 to 3) by a direct post saved the value and logged nothing either,
while other records log `invalid-id-saved` `hard-high` for `c_rng`. REDCap's Logging page
for 106 shows no "Create record" row: the cut request wrote the data and died before its
log row.

So for this record the whole save audit stops, not only the counters. Code to read first:
`UniversalValidator::auditSave` (`UniversalValidator.php:382-466`), `assignCounters`
(5425-5490), `CounterAssigner::settle` (`php/Scan/CounterAssigner.php:121-143`). The
missing creating row is the same input as D2's `start` state; whatever reads it seems to
end the audit without a log entry. Pid 160 record 106 and its ledger rows are kept for
this.

No duplicate numbers came out of the races: 51 numbered records across two 20-way bursts
held distinct `c_all`, `c_elig`, `c_from` and `c_wide` values. Gaps: `c_all` skipped 23
and 28 until the re-saves; 23 went back to record 111.

## Fixture problems (not module defects)

- WJ-17: `jm_mother` had `@UVEXISTS=record`, which warns only, so the save went through
  with and without a reason. The generator now writes `"blockSave":"hard"`.
- WC-49: `samp_consent`'s `@UVREQUIRED` inherited the page default `blockSave` "off". The
  note "This field must not be left blank while: [samp_pick]='1'" showed on the picked
  record (`c_samp` 45, `samp_pick` 1) and the save went through. The generator now writes
  `"blockSave":"hard"`.
- `jm_off`: `@UVRANGE` refuses `"blockSave"`; the live dictionary was changed to
  `@UVASSERT={"assert":"[jm_off]>=90","blockSave":"off",…}` and the generator now matches.
- WX-4 has no fixture.

## Section WJ: @UVJUSTIFY (pid 158)

| # | Result | Seen |
|---|---|---|
| WJ-1 | pass | Range note plus "Fix this value, or say why it is right in “Why this weight”." Held, line ends "(or give a reason in “Why this weight”)" |
| WJ-2 | pass | Space, tab, line break: each held |
| WJ-3 | pass | All 13 blank characters held alone |
| WJ-4 | pass | "." releases |
| WJ-5 | pass | Emoji and "سبب" release. U+0301 alone also releases (it is not in the blank set) |
| WJ-6 | pass | No alert while typing, on save or on reopen; `img[src=x]` never in the page; log entries carry no reason text (value as `value_hmac` only) |
| WJ-7 | pass | 10,000-character reason set in 8 ms; held without it, released with it; saved; log has no reason text |
| WJ-8 | pass | `UNK` from the "M" button, typed `UNK`, and the dropdown's `UNK` and `NA` choices: all held |
| WJ-9 | pass | Typed `unk` releases (codes are case sensitive) |
| WJ-10 | pass | Dropdown choice releases; blank choice holds again |
| WJ-11 | pass | "reset" on the radio holds again; note back within 150 ms |
| WJ-12 | pass | "Save anyway?" line "(or give a reason in “Why this birth weight”)"; reason: no dialog |
| WJ-13 | pass | Held; a line break alone still held; "Checked\nby pharmacist" releases |
| WJ-14 | pass | Held; radio reason releases; log `uvalidate-justified`, type `constraint`, `justified_by` `jm_total_why` |
| WJ-15 | pass | "This value rose by 10 kg (16.7%) from 60 kg"; reason releases |
| WJ-16 | blocked | Event references cannot be switched on while D1 stands |
| WJ-17 | fixture | Note "This value is not saved where it should be." Saved with and without reason (rule warns only) |
| WJ-18 | pass | Format break: reason releases. Duplicate (`WG-001`, held by WJ-1): "already recorded (record WJ-1)", held, line offers no reason, reason given changes nothing. Lookup 4.3 s while the WL import ran |
| WJ-19 | pass | Reopened: 🔒 locked, range note, no reason note; clearing the reason still saves |
| WJ-20 | pass | Warning only; saved; log `invalid-id-saved` type `constraint` |
| WJ-21 | pass | `jm_temp` released, `jm_temp_why` "x" held on its own pattern, 21-character reason saves |
| WJ-22 | pass | Typed 310 and Tab: "The reason in “Why this weight” was given for an earlier value. …"; held "(or give a new reason …)" |
| WJ-23 | pass | Same reason retyped: still held |
| WJ-24 | pass | Back to 300: released |
| WJ-25 | fail (D2) | Page part passes (held after the value changed). The server never sends `justifyStale` for WJ-1 or WJ-2 |
| WJ-26 | pass | `jm_sys` 260 stale and held, `jm_dia` released; a new shared reason releases both |
| WJ-27 | pass on WJ-3, fail on WJ-2 (D2) | WJ-3 (import-made): `"justifyStale":["jm_wt"]`, note on open, save held |
| WJ-28 | pass | Import of a new reason only: no `justifyStale`, released |
| WJ-29 | pass | Reason row hidden by branching with text in it: held |
| WJ-30 | pass | Row shown: released |
| WJ-31 | pass | Enter in `jm_wt` (no reason): held, nothing posted. Enter in the reason field with a reason: saved |
| WJ-32 | pass | Save & Go To Next Form, Save & Exit Form, Save & Mark Response Complete: all held |
| WJ-33 | pass | Note shows “Why $& $$ x "q"”: `$&` kept; the `<i>` tags are dropped, not run |
| WJ-34 | pass | Instance 1 saved with reason (log entry instance 1); instance 2 held without one |
| WJ-35 | pass | `visit_b_arm_1` held until its own reason |
| WJ-36 | pass | Survey page 1 held, then Next went on |
| WJ-37 | pass | `js_far` = 300 held, line offers no reason; respondent sees "Automatic checking of this field is unavailable (a configuration issue has been logged …)"; log names the page-3 reason |
| WJ-38 | pass | Log `uvalidate-justified` for `js_wt`, instrument `wj_svy_paged`, no reason text |
| WJ-39 | pass | No configuration error; held, then released by the reason |
| WJ-40 | not run | Multi-language setup was left out for time |
| WJ-41 | pass except D1 | Every listed refusal shows on `wj_bad` and in the project banner |
| WJ-42 | pass | Each refused field's own rule still holds; no line offers a reason |
| WJ-43 | pass | One entry per finding; `justified_by`, `finding`, `fingerprint`, `value_hmac`; no reason text in any entry |
| WJ-44 | blocked | "the durable validation scan is not enabled here" (system setting, not in the agreed changes) |

Observations:

- A reason field's own `@UVALIDATE` (`"pattern":".{10,}"`) speaks of an ID: "FORMAT error —
  the ID is incomplete. Still remaining: 9 x any character." Wording only.
- A test script that calls `focus()`, sets the value and calls `blur()` can leave the stale
  note hidden (the note is refreshed on input, before blur). Real typing and Tab shows it.
  Note checks in the run sheet's scripts should type with key events.

## Section WC: @UVCOUNTER (pid 160)

Saves were posted with `fetch` from a form page (the page's own `FormData`), one by one
unless the row says otherwise. Round trip 1.1 to 2.1 s per save.

| # | Result | Seen |
|---|---|---|
| WC-1 | pass | All 17 counter boxes read-only, placeholder "Assigned when the record is saved" |
| WC-2 | pass | `c_all` 1, `c_rng` 1, `c_wide` X998; counters with `when` blank. Notice "Saved. The module wrote: Record 1, Screening number (every record) (c_all): was given the number 1. …" |
| WC-3 | pass | `c_elig` 1 to 4, `c_from` S-0501 to S-0504, `c_wide` X999, X1000, X1001, X1002 |
| WC-4 | pass | Not counted with eligible blank; `c_elig` 5 once eligible |
| WC-5 | pass | Number kept. `no-longer-counted` seen in the log (record 40 after its consent was blanked) |
| WC-6 | pass | 4+4+3: blank; 4+4+4: `c_arith` 1 (North) |
| WC-7 | pass | `score_c` blank: not counted; filled: 2 |
| WC-8 | pass | `north-0001`, `south-0001`, `-0001` (no DAG), then `north-0002` |
| WC-9 | pass | Record 5 moved North to South and saved: keeps `north-0002`, nothing renumbered (audit wording not read) |
| WC-10 | pass | Male adults 1, 2; female adult 1; male child 1 |
| WC-11 | pass | Sex blank: blank; sex filled: 2 |
| WC-12 | pass | Age group `UNK`: `c_with` blank (audit wording not read) |
| WC-13 | pass | "A-007" and " a-007 ": both `c_key` 1 |
| WC-14 | pass | `007` and `7`: both `c_key_num` 1 |
| WC-15 | pass | Second entry of the person: `c_key_none` blank |
| WC-16 | pass | North 1 and South 1; a new North person 2 |
| WC-17 | pass | "A-007" 1, " a-007 " 2 |
| WC-18 | pass (staff half) | One count for this user; survey half in WC-33 |
| WC-19 | pass | Arm 2 starts at `c_arm` 1 |
| WC-20 | pass | `v_each` 1 on visit 1, 2 on visit 2 |
| WC-21 | pass | `v_each_scope` 1 and 1; a second record's visit 2 gets 2 |
| WC-22 | pass | K00001 to K00003; instance 2 deleted, new instance 4 gets K00004 |
| WC-23 | pass | `k_bad` and `u_bad` refused with the "every instance would hold that one number" text |
| WC-24 | pass | `u_inst` 1, 2 |
| WC-25 | partial (D3) | No repeats in 51 numbered records; REDCap killed 7 of 20 and 4 of 20 posts; record 106 never numbered |
| WC-26 | pass | Tab B's stale post blanked every counter; the module wrote every number back in the same save |
| WC-27 | pass | `c_all` "5" on record 3 kept; log `invalid-id-saved` reason `differs` |
| WC-28 | pass | Cleared `c_all` written back as 4 |
| WC-29 | pass | Import `c_all` = 999 on record 70: no number by import; the next save numbered the other counters and left 999 |
| WC-30 | pass | Imported record 71 numbered on its first form save (scan half blocked: scan off) |
| WC-31 | pass | After page 1: no number |
| WC-32 | pass | After Save & Return Later: no number |
| WC-33 | pass | Submit: `sv_no` 1, `sv_user` blank, no notice page |
| WC-34 | pass | `sv_no` and `sv_user` rows hidden on the survey |
| WC-35 | pass | `sv_key` refused ("is an Identifier, and the form "wc_svy" is a survey"). On the survey it shows as a plain text box with the generic notice |
| WC-36 | pass | Staff save: `sv_user` 1 |
| WC-37 | pass | 3 renamed to 3R: every value kept, the save wrote nothing new |
| WC-38 | pass | Record 4 deleted and made again: new numbers (`c_all` 58, `c_elig` 46), not the old ones (log `retired` not read) |
| WC-39 | pass | Record 20 deleted; record 22 with "A-007": `c_key` 1, `c_case` 1, `c_key_none` blank |
| WC-40 | not run | Instance deletion covered by WC-22 |
| WC-41 | not run | Left out on purpose: Erase all data would remove record 106 (D3) |
| WC-42 | pass | `c_dag` scope changed to project: record 80 got no `c_dag` (log text not read) |
| WC-43 | pass | Scope back: record 81 `north-0006`, record 80 `north-0007` on its next save |
| WC-44 | pass | `from` 900: S-0900; then `from` 10: S-0901 |
| WC-45 | pass | `c_elig`'s `when` changed: not paused, new rule used (record 80 numbered without consent) |
| WC-46 | pass | `c_pre` tagged after "7" and "abc" were saved: new record 92 got 8, then 9, 10; 7 and "abc" kept (log `adopted` and `differs` not read) |
| WC-47 | pass | `kb_loop_a` and `kb_loop_b` both refused |
| WC-48 | pass | `c_chain` numbered in the same save as `c_samp` |
| WC-49 | fixture | Pick right (`c_samp` 45, `samp_pick` 1); required note shown; not held (blockSave off) |
| WC-50 | pass | `c_rng` 53: range note shown, field read-only, save not held; log `invalid-id-saved` `hard-high` |
| WC-51 | pass | All 22 `kb_*` refusals and `kb_radio`, `kb_jus` listed; `kb_cnt` accepted |
| WC-52 | not run | Log modes left out for time |

## Section WL: save hold and lookups (pid 161)

The seed import (55,000 rows, background) took 21 minutes, 14:29 to 14:49. It held the
server: saves on pid 158 took 15 to 28 s while it ran, against 1 to 2 s after.

| # | Result | Seen |
|---|---|---|
| WL-1 | pass | `lookup-save-hold-ms` blank, `lookup-new-values-per-minute` blank, `lookup-index-system-off` off. The page sends no `lookupHoldMs`, so the engine uses 1500 |
| WL-2 | pass | New record with blank fields: no module request |
| WL-3 | pass | Value answered, then Save: no module request after the click |
| WL-4 | pass | Answer held 5 s: save went on at 1553 ms; "Checking a value, then saving" at 342 ms; no dialog. A field on the page default (`wl_b1`) saves at once (by design: its answer cannot block) |
| WL-5 | pass | Answer landed at 1337 ms (server 815 ms plus 500 ms wrapper); save at 1379 ms |
| WL-6 | pass | Answer dropped: save at 1544 ms |
| WL-7 | pass for 3000 and 10001 | 3000: save at 3021 ms. 10001: stored by the framework, the page gets no hold, so 1500 stands. 0 and 10000 not run. Setting put back to blank and read back |
| WL-8 | blocked | 130 changes sent 162 requests; the module framework sends them one at a time: 133 answered in 118 s (about 68 a minute), none throttled. One page cannot reach 120 a minute on this server |
| WL-9 | not run | |
| WL-10 | pass | Before the index: `wl_code` answered "Could not check whether this value is already recorded just now (the lookup for this field is still being prepared)" in 334 to 914 ms, never a wait. The index existed about 15 minutes after the first lookup asked for it, not after the import ended (14:49) |
| WL-11 | pass | `wl_half` (30,000 values) from the data table: 387 to 935 ms |
| WL-12 | pass | With the index: request 328 to 986 ms (median about 400 ms); "already recorded (record 123)", "Not used before."; `c000001` and ` C000001 ` both find record 1 |
| WL-13 | pass | `wl_ref`: C054999 "Found (record 54999)" in 478 to 1245 ms; C099999 not found in 435 ms; `c054999` found |
| WL-14 | pass (form save) | A code saved by a form post was found 428 ms after the save (import variant not run) |
| WL-15 to WL-18 | not run | |
| WL-19 | pass | Duplicate `C000777` posted straight to the server on record 90020: saved; log `invalid-id-saved` `unique` reason `duplicate-value`, no value text |
| WL-20 | pass | Record with six filled lookup fields opened: one module request (369 ms) |

Save round trip on the 55,000-record project, form post with three lookup fields, six runs:
1201, 1001, 994, 1217, 972 and 943 ms (median 998 ms).

## Regressions asked about

- Save never waits on the server: confirmed (WL-3, WL-4 to WL-7). The hold applies only to a
  lookup already on its way that can block, and ends at the set time.
- Lookups on a large project: answers under 1 s with the index, under 1 s from the data
  table at 30,000 values, one batch on page open, and an instant "could not check" while
  an index is missing. The first lookup of a big field after a bulk import waits up to a
  cron cycle or more for its index.
