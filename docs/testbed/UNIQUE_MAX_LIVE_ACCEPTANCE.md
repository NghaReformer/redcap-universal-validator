# @UVUNIQUE "max" live acceptance protocol

Live test of `@UVUNIQUE` with `"max"` on a real REDCap. The automated suites
(`tests/unique_max_php.php`, `tests/unique_max_scan_php.php`,
`tests/unique_dom_js.cjs`, and `tests/mysql/cases/lookup_index.php`,
`perf.php` and `uniqueness.php`) prove the counting against stubs and four
database servers. This run checks the real form, the module's value index on
the real data table and log, a Data Access Group move, the module log and the
Validation scan.

Target: chpr-redcap.org pid 149 (longitudinal, seed records XE-1 to XE-4).
Install a build with `"max"` first. From 2.4.x the upgrade applies schema
versions 9, 10 and 11; from 2.5.0 it applies version 11 alone. The
fixture is [`uvunique_max_test_fields.csv`](uvunique_max_test_fields.csv), 12
fields on one new instrument `uv_unique_max_test`, designated on the first
event:

- `um_kit`: `"max":2`, its own message with `{max}`, `blockSave` hard.
- `um_site` and `um_arm`: `um_arm` takes 3 records per arm at each site
  (`"with":["um_site"]`), `blockSave` confirm.
- `um_voucher`: `"scope":"dag","max":2`.
- `um_typed` with `"also":["um_scanned"],"max":2`; `um_scanned` has no tag.
- `um_big`: `"max":600`, above the live counting limit of 500.
- `um_one`: `"max":1`, a plain unique rule.
- The 4 `um_bad_*` fields carry a broken tag.

Every "Expect" is the module's own answer. Record what the page says word for
word when it differs.

---

## A. Configuration errors

| Step | Do | Expect |
|---|---|---|
| A1 | Open `uv_unique_max_test` on XE-1. | Under each of `um_bad_zero`, `um_bad_text`, `um_bad_frac` and `um_bad_high`, naming that field: `⚠ Validator configuration error: @UVUNIQUE on "um_bad_zero": "max" must be a whole number from 1 to 10000, unquoted, e.g. "max":40.` No other field shows an error. |
| A2 | Open the Online Designer's field list. | Nothing: the module checks forms and surveys only. |

## B. A kit shared by at most 2 records (`um_kit`)

| Step | Do | Expect |
|---|---|---|
| B1 | XE-1: type `K-1` in `um_kit`, leave the field. | "✓ Fewer than 2 other records hold this value." Save. |
| B2 | XE-2: type `k-1 ` (lower case, a trailing space). | Same as B1 (letter case and spaces are ignored). Save. |
| B3 | XE-3: type `K-1`. | "✗ This kit is already issued to 2 participants" in red; Save is refused with the field named. No record id anywhere on the page. |
| B4 | XE-1 again: open the form; `um_kit` shows `K-1`. | "✓ Fewer than 2 other records hold this value." (XE-1 is not counted against itself.) |
| B5 | XE-3: type `K-2`, save. Then type `K-1` again and click Save at once. | Save waits for the answer, then refuses. |

## C. 3 places per arm at each site (`um_arm`)

| Step | Do | Expect |
|---|---|---|
| C1 | XE-1, XE-2, XE-3: site A, arm 1, save each. | Each shows the "Fewer than 3" line. |
| C2 | XE-4: site A, arm 1. | "✗ All 3 places for this combination are taken." Save asks to confirm. |
| C3 | XE-4: change the site to B. | The line turns to "✓ Fewer than 3 other records hold this value." |
| C4 | XE-4: site A again, confirm the save. | Saved. The module log has an entry of type `unique`, reason `over-limit`, `max` 3, field `um_arm`. |

From C4 on, four records hold site A, arm 1 against a `max` of 3, so every
save of this form on XE-1 to XE-4 asks to confirm `um_arm`. Confirm it
wherever a later step saves one of them.

## D. Look in another field too (`um_typed`, `um_scanned`)

| Step | Do | Expect |
|---|---|---|
| D1 | XE-1: `um_typed` `T-9` and `um_scanned` `T-9`, save. XE-2: `um_scanned` `T-9`, save. | XE-1 is one record however many of its fields hold `T-9`. |
| D2 | XE-3: `um_typed` `T-9`. | "✗ All 2 places for this value are taken." The rule does not block (no `blockSave`): leave the form without saving. |

## E. Data Access Groups (`um_voucher`) and a group move

Needs two groups, `site_a` and `site_b`, and a user in each. These steps also
answer the phase 0 question the plan left open: does assigning a record to a
group write a log row the index sees?

| Step | Do | Expect |
|---|---|---|
| E1 | As the `site_a` user, give two `site_a` records voucher `V-5`. | Both save. |
| E2 | As the `site_b` user, give a `site_b` record `V-5`. | "✓ Fewer than 2 other records hold this value." Save. |
| E3 | As the `site_a` user, a third `site_a` record: `V-5`. | "✗ All 2 places for this value are taken." Leave without saving. |
| E4 | As a user in no group, move one of the E1 records to `site_b` (record home page, Assign to Data Access Group). Open Logging and record the action of the row it wrote, and whether it names the record. | REDCap logs "Assign record to Data Access Group" with the record. |
| E5 | Repeat E3 within a minute of E4. | "✓ Fewer than 2 other records hold this value.": the moved record no longer counts in `site_a`. |
| E6 | As the `site_b` user, a second `site_b` record: `V-5`. | "✗ All 2 places for this value are taken." (E2's record and the moved one.) Leave without saving. |
| E7 | As a user in no group, give two `site_b` records `T-7` in `um_typed` (`"max":2`, scope project, no `blockSave`). Then, as the `site_a` user, type `T-7` in `um_typed` on a `site_a` record. | "✗ All 2 places for this value are taken." No record is named. |
| E8 | As the `site_a` user, save that record with `T-7` (the rule does not hold the save), then open the module log. | Saved. The next page shows "Saved. The check after the save found a value to look at again:" with the record, the field's label and `um_typed`: "this value, or the combination it is part of, is held more often than this field allows." The module log has an entry of type `unique`, reason `over-limit`, `max` 2, field `um_typed`, on the record. |
| E9 | As the `site_a` user, open the Validation scan page and scan `site_a` only. | `um_kit`, `um_arm`, `um_typed`, `um_big` and `um_one` (scope project) are reported as not evaluated ("unique across the WHOLE project"), and the run writes no finding for them. `um_voucher` is evaluated. |

E5 passes whether or not the index saw the move, because the count reads
each candidate's group again before it counts it. E6 shows whether it did. If E6 says "✓
Fewer than 2 other records hold this value", the move wrote no log row the
index reads: record what Logging showed in E4, and note it. The scan
(section G) is not affected either way, since it reads the records
themselves.

E7 and E8 check the records REDCap does not hand a group user. If the
`site_a` user's E7 answer is "✓ Fewer than 2 other records hold this value",
the module missed the two `site_b` records: record it. Remove `T-7` from all
three records afterwards, before section G.

## F. Limits the page does not count

| Step | Do | Expect |
|---|---|---|
| F1 | `um_big`: type `B-1`. | Staff: "⚠ Could not count the other records holding this value (this limit is higher than the module counts while you type; the Validation scan checks it)." The save is not held. Save it, then open the module log. One `uvalidate-unconfigurable` entry for `um_big` says "the records sharing the value were not counted: this limit is higher than the module counts when a record is saved; the Validation scan checks it". |
| F2 | As an administrator, set the system setting `unique-max-live-limit` to 1000, reload. | `um_big` now shows "✓ Fewer than 600 other records hold this value." Put the setting back. |
| F3 | `um_one`: type a value another record holds. | "✗ This value is already recorded (record XE-n)." as any plain `@UVUNIQUE` (record named for a user who may see it). |

## G. The Validation scan

| Step | Do | Expect |
|---|---|---|
| G1 | Data Import Tool: set `um_kit` = `K-1` on XE-3 and XE-4 (the import is not refused; the live check is a form check). | Imported. |
| G2 | Run a Validation scan of the project. | `um_kit` findings on XE-1, XE-2, XE-3 and XE-4, each "Value held too often", reason `over-limit`, with "At most 2 records may hold this value." in the detail. `um_arm`: XE-1 to XE-4 at site A, arm 1, the same issue. No finding for `um_typed` (2 records) or `um_voucher` in `site_a` once E4 moved a record. |
| G3 | Remove `K-1` from XE-3 and XE-4, scan again. | The `um_kit` findings close. |

## H. What to record

Write pass for each step, or the exact words the page or the log showed. For E4
write down the Logging row. Leave the instrument in pid 149 for the next run.
