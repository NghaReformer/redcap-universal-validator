# `@UVCONFIRM`: paused 2026-12-14, on the request of the coordinating session

Branch `fix/confirm-findings`, worktree `test-tag-confirm-0ec93b`. `165f77d` (integrate/2.7.3) is merged
in. Nothing pushed. The branch is not complete, so do not merge it yet.

## Done

- Fixed, each with a test and a mutation: CONFIRM-1, -2, -4, -5, -8, -9, -11, -12, -14, and the survey
  wording of CONFIRM-10. CONFIRM-6 is now stated as a limit in the guide.
- Fixed by other branches and passing here: CONFIRM-3, -7, -13.
- Choice made for CONFIRM-1: paste into the second entry stays allowed while the first is blank, as the
  earlier reviews decided. The first must then be typed. So one of the two is always typed.
- Choice made for CONFIRM-2: text that the browser's autofill puts in is taken out again when the rule
  refuses paste. Voice control, scripts and the camera's Scan button are not touched.
- README, guide, user guide, live sheet, CI steps and `tests/README.md` are updated; `engine.min.js` is rebuilt.

## Passed on this branch

`confirm_php` 148, `confirm_module_php` 127, `confirm_js` 68, `confirm_dom_js` 307,
`confirm_live_twin_php` 120, `confirm_live_twin_js` 184, `rights_confirm_dom` 13, `rights_confirm_growth`,
`rights_confirm_fuzz` (200,000 pairs), `registry_php`, `docs_examples_php`, `docs_examples_js`,
`docs_claims_php`, `scan_cron_php`, `scan_wiring_php`, `messages_fixture_php`, `messages_fixture_js`,
`ci_workflow_js`: no failure.

## Open

1. One mutation of 202 survives: "paste into the first refused once the second was typed (CONFIRM-1)".
   `judge()` clears the mark as well when the second is blank, so the line in `entered()` may be
   redundant. Find out which, then drop the line or write the test.
2. CONFIRM-16, new, seen live: a dropdown choice that pipes the first entry (`1, [phone]`) shows it in
   clear while the entry is hidden. REDCap rewrites the choice a moment after the box is left. Not in
   `findings.md` yet, not fixed. Plan: send such dropdowns in `confirmHint`, and have the page replace the
   text of the choices that hold the value until the pair matches.
3. Autocomplete, new, seen live: REDCap 17.0.6 serves every text box with `autocomplete="new-password"`.
   The module replaces it with `off`. Test in full Chromium which of the two keeps a saved address out,
   and leave REDCap's own value if it is the better one.
4. The translation half of CONFIRM-10: the built-in sentences are English only, as for every tag. The user
   must say whether there should be a project setting for them.
5. `findings.md` needs the state of each fix. `report.md` and `changelog.md` are not written. `matrix.csv`
   does not hold the rows of `live_rows.csv` yet.

## Test runs still to do

- Browser slot: `rights_confirm_browser.py` and `rights_confirm_autofill.py` on the fixed engine. CONFIRM-2
  is proven only on the DOM stub until then.
- Bench slot: `rights_confirm_perf.py`, and the server time with many pairs, then `perf.csv`.
- `rights_confirm_php.php` after the last server change; it passed before it (1,228 checks).
- `form_rights_php`: my run was cut off by my own limit of 100 seconds while `scan_service_php` ran. Run it
  again in the background.
- `required_dom_js`: "200,000 line breaks in under 100 ms" took 182 ms while other work ran. Run it alone.
- `engine_min_js`, then `confirm_mutations.py` again after open point 1.
- Live, project 178: a person in a group, a locked form, a survey page, going back to a page with typed text,
  375 pixels wide, Missing Data Codes. The server has 2.6.2, so the fixes themselves can be seen live only
  after a deploy.

## State left behind

- Project 178: my dictionary of 23 fields, made-up records C-1 and I-1 to I-4. `uvtag_tester` is a user of it
  with `t_main:130, t_other:129, t_secret:128` and no group. "View project as user" is off
  (`super_user_not_impersonator` was 1). The REDCap tab is closed.
- No slot held, no browser open, no test running.
