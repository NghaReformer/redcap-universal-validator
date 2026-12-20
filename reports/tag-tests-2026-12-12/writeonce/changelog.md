# @UVWRITEONCE: release note for branch fix/writeonce-findings

From the tag test of 2026-12-12 and the live runs on pid 177 (2026-12-13, 2026-12-20). Built on main 0c806f0.

## Added

- A role a `@UVWRITEONCE` tag names that is not a role of the project no longer refuses the rule. Staff see the note
  "A user role this lock names is not a role of the project any more. Tell the study team." (page key
  `writeonceRoleGone`; server key `writeonceRolesMissing`). A survey respondent is not told.
- The audit and the scan report such a rule as a rule problem that names the missing role.
- The Validation scan judges each deleted instance of a repeating form that REDCap's log shows with a save of a
  locked field (`ValueHistory::instancesSaved`).
- `Logic::userKey`: a REDCap user name trimmed and folded to lower case, also outside A to Z.

## Fixed

- WRITEONCE-1: a Notes or Text value with `',` typed at the end of a line no longer hides every later change of the
  record's locked fields. The line after it is read as more of the typed value. A rule problem of one record now names
  the record (`record`, or `record_hmac` in log mode none) and is written once per record, not once per form.
- WRITEONCE-14: a record made by a public survey was never checked. REDCap 17.0.6 writes the survey's first row with
  the record id line before the form's status line; that row is now read as the record's start. "Create Response"
  counts as a creating row too.
- WRITEONCE-2: renaming or deleting a role on the User Rights page opened the locked field for everybody. The field
  now stays locked for everyone who holds none of the roles that are left.
- WRITEONCE-3: the scan missed a locked value wiped by "Delete all data for this form" or by deleting a repeating
  instance, and called the scan complete.
- WRITEONCE-4: the notice after a save named a locked field at every later save of the form, by anyone. It now goes
  only to the save that made the change. When the tag names no roles the notice asks the person to tell the study team.
- WRITEONCE-6: a value of only spaces no one can see (no-break space, zero-width space, form feed, byte-order mark)
  locked the field. It now counts as blank, on the page and in the audit, as for `@UVREQUIRED`. A role name of such
  spaces is refused.
- WRITEONCE-7: when REDCap did not give a saved value back, the field was open with no note. Staff now see the note.
- WRITEONCE-9: in a dropdown with search the lock note now follows the search box and describes it for a screen reader.
- WRITEONCE-10: a user name with a capital letter outside A to Z ("Élodie") was not found in its role.
- WRITEONCE-12: a save an administrator makes while viewing the project as another user is judged by that user's
  roles. REDCap logs the administrator's name for it.
- WRITEONCE-15: picking another choice in a locked dropdown with search left the new text in the search box.
- WRITEONCE-16: a locked slider moved under the mouse and the arrow keys when REDCap built it after the lock ran.
- WRITEONCE-17: a locked slider's note sat in the 24 px number cell and covered the next questions.

## Changed

- README and guide: a role that is not a role of the project keeps the field locked; a deleted repeating instance is
  found by the scan only; a change over a randomised value logged outside a data save goes unseen (WRITEONCE-11);
  view-as saves.
- `docs/testbed/WRITEONCE_LIVE_ACCEPTANCE.md`: steps A1, F and H2/H3 match the code.

## Deploy

- No schema change, no new setting. `js/engine.min.js` rebuilt.
- After the update, a tag whose role was misspelt stops showing a configuration error and locks the field for
  everyone who holds none of its other roles. Check the module log for the new rule problems naming roles.
- Records made by a public survey before the update are checked from now on: the first scan after the update may list
  changes made on them in the past.
- Forms wiped by "Delete all data for this form" and deleted repeating instances are judged by the scan: past wipes of
  locked values show up as `cleared`.

## Tests

- New: `tests/rights_writeonce_php.php`, `_bypass_php.php`, `_config_php.php`, `_cost_php.php` (in parity.yml),
  `_db_php.php` and `rights_writeonce_browser.py` (by hand), on the simulated REDCap `tests/rights_writeonce_sim.php`.
- Changed: `writeonce_php.php` (V6 decided again: a later `[instance = N]` line is typed text), `writeonce_module_php.php`,
  `writeonce_live_twin_php.php` and `_js.cjs`, `writeonce_live_pages.json` regenerated, `writeonce_dom_js.cjs`
  (a stub slider throws before it is built, as jQuery UI does), `registry_php.php` key lists.
- `writeonce_mutations.py`: 11 anchors updated, 21 mutations added for the fixes.
