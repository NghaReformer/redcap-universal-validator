# Live reruns of earlier failures on v2.6.0

Run on 2026-12-09 against chpr-redcap.org (REDCap 17.0.6), module v2.6.0 per the
project's External Modules page. Driven from Chrome, signed in as an administrator.
Every check below failed (or was blocked) on an earlier build and has a fix in 2.6.0 or
before. Checks that were only "not run" earlier are not part of this run.

## Results

| Earlier report | Check | Then | Now on 2.6.0 |
|---|---|---|---|
| `LIVE_TEST_v2.5.1_scan.md` | 13, `@CHARLIMIT` on REDCap 17 (pid 149, `cs_short`, CS-1) | Fail: a 9-character QR code was written whole into a box limited to 6 | **Pass.** Fake camera (canvas stream, QR `FC1-0589C`). The dialog said "That code has 9 characters; this box takes at most 6. Scan the ID code, or type it." The box stayed empty |
| `LIVE_TEST_v2.5.0_justify_counter_wargame.md` | WJ-25 (pid 158, WJ-1, a form-made record) | Fail (D2): the server never sent `justifyStale` | **Pass.** On open the page config holds `"justifyStale":["jm_wt"]`. Typing 300 shows "The reason in “Why this weight” was given for an earlier value. …" and Save is held: "Weight (kg) (or give a new reason in “Why this weight”)" |
| same | WJ-27 (pid 158, WJ-2, form-made, weight 320 from the Data Import Tool) | Fail (D2) on WJ-2 | **Pass.** `"justifyStale":["jm_wt"]` and the stale note on open |
| same | D1 (duplicate `@UVJUSTIFY` on `wb_twice`) | The form accepted it, the settings save refused it | **Pass.** Both refuse it with one wording: "field "wb_twice" is given @UVJUSTIFY 2 times — this tag takes no "when" condition, so keep one." |
| same | WJ-16 (event references) | Blocked by D1 | **Still blocked**, now by design: the settings save refuses while the fixture's `wb_twice` carries the tag twice. Running WJ-16 needs that field edited in pid 158 |
| same | WC-25 / D3 (pid 160, record 106, whose first save REDCap cut off) | Partial: never numbered, never audited, nothing logged | **Pass.** A save now writes `uvalidate-audit-error` with `reason` `record-unseen`, `stage` `audit`. The record is still not numbered, because REDCap does not return it to `getData`; the module log now says so |
| `uvcounter-edge-tests-2026-12-08` (live pid 160) | F1, renaming a group restarted its count | `edge_rename-0001`, then `edge_site_moved-0001` after the rename | **Pass.** `edge-d5` got `edge_site_moved-0002`. After group 8729 was renamed to "Edge Site Again", `edge-d6` got `edge_site_again-0003` |
| same | F2, a corrected `key` | The person row kept the old value | **Pass.** `edge-d5` with key `F2RERUN-A` got person number 6; its key corrected to `F2RERUN-B` kept 6. A new record with B (`edge-d7`) repeats 6 ("this person was counted before, so the field holds their number, 6"); a new record with A (`edge-d8`) gets 7 |
| `LIVE_TEST_v2.4.0_delta.md` | A10 / D1, a slider rule (pid 149, XE-1, `ud_pain`) | Save neither asked nor blocked | **Pass.** `ud_pain0` 2, `ud_pain` 7: "✗ This value rose by 5 (250%) from 2 ([ud_pain0]). Allowed: a change of at most 3." Save asked "Validation FAILED for: … Pain now … Save anyway?". Cancelled, nothing saved |
| same | D2, "Data Access Groups could not be read" on a project with no groups | Shown on every scan of pid 149 | **Pass.** A new scan of pid 149 (12 of 12 records) has no such line |
| `LIVE_TEST_v2.4.0_justify.md` | E1 / D4, Enter while the save is held (pid 149, XE-1, `uv_justify_test`) | The Enter press also set `uj_anchor` to today with no message | **Pass.** With `uj_wt` 300.0 and no reason, Enter gave "Cannot save yet — please fix the flagged field(s): • Weight (or give a reason in “Reason for change”)". `uj_anchor` kept its value. Nothing saved |
| same | D3, the reason label took in the Missing Data Code menu | "“Reason for change Mark field as:[Clear value]Unknown (UNK)”" | **Pass.** After opening the "M" menu of `uj_wt_why`, the note and the alert both say “Reason for change” |
| `LIVE_TEST_v2.4.0_scan.md` | A1, A2 / S-3, the phases (pid 157, 5,001 records) | Only "Checking records" and "Finished" were seen | **Pass.** Sampled every 150 ms: Listing the records to check (0.9 s), Checking records (4.7 s), Checking what changed while it ran (15.0 s), Looking for duplicate values (15.3 s), Building the summary (16.1 s), Finished (16.5 s) |
| same | A3 | The step from 89 to 96 came in one update | **Pass.** 25, 49, 81, then 94 at 100 %; 96 only after "Looking for duplicate values" |
| same | B1 / S-2, Stop | Stuck at "Stopping" until Continue | **Pass.** Stop at 1,775 of 5,001: "Stopping" 4.5 s later, then "Finished" and "The scan was stopped." with no Continue. B2 wording as the sheet: "Some records could not be checked. This is not a complete picture of the project." and "INCOMPLETE SCAN" |
| same | S-1, full coverage claimed on a partial read | The first scan read 1,347 of 5,000 and said every record was checked | **Pass as far as it can be seen:** 5,001 of 5,001 read, "Every record was checked …". The condition of the defect (REDCap's record list cache still filling after a fresh import) was not recreated |

The first Enter tries of E1 in this run used `uj_wt` = 300. REDCap's `number_1dp`
check refuses "300", so REDCap's own Enter handler stops before `dataEntrySubmit` and only
blurs the field: no alert, no save, and `uj_anchor` unchanged. With "300.0", as the sheet
writes it, the module's hold message appears as above.

## Changes left in the projects

- pid 149: one Validation scan. No form was saved (the DELTA and JUSTIFY steps were
  cancelled or held).
- pid 157: three Validation scans; the last one is complete (5,001 of 5,001, 96 findings).
- pid 158: none. The settings save with event references on was refused, so the setting is
  still off.
- pid 160: record 106 saved once with `c_rng` 2 (it held 9). New records `edge-d5`
  (group 8729, key `F2RERUN-B`), `edge-d6` (group 8729), `edge-d7` (key `F2RERUN-B`) and
  `edge-d8` (key `F2RERUN-A`), each numbered by every counter its `when` allows. Group
  8729 is now named "Edge Site Again" (unique name `edge_site_again`).

## Also failed earlier, outside this run

- The `scan database` workflow on GitHub failed for v2.6.0 on MySQL 5.7 only:
  `lookup_walk` wrote 2- and 4-byte text into a latin1 table, because CI's `uv_test`
  database takes MySQL 5.7's latin1 default. Fixed in the test (commit a978f3c on local
  `main`): the case makes the REDCap tables utf8mb4. Run the way CI runs it on a latin1
  `uv_test` with MySQL 5.7: 1918 checks, 0 failures. The workflow itself runs again only
  after a push.
