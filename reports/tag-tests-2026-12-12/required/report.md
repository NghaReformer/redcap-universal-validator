# `@UVREQUIRED` on 2.6.2 (a3209a7): report, 2026-12-14

**Result:** 17 findings: 0 Critical, 1 High, 6 Medium, 7 Low, 3 Info. All are proven, 10 of them seen on the live server.
757 rows in `matrix.csv`, all for 2.6.2: 668 pass, 71 fail, 18 not run. Several rows can belong to one finding.

**Fixes:** branch `fix/required-findings`, started from 165f77d, with 7a6bf25 (release 2.7.3) merged in. Every finding is
fixed. REQUIRED-3 and -4 came with the `@UVCHOICES` fixes, REQUIRED-7 and -8 with the `@UVALIDATE` fixes. No SQL, no
stored value and no version number changed. Nothing was pushed, and nothing of it ran on the live server yet.

## What was tested

- Every person P1 to P20, with both codings of the form rights and with the rights in the form REDCap 17 gives them (text):
  the page, the save audit, the scan, a made-up AJAX call. 370 checks.
- Right and wrong ways to write the tag, the settings dialog against the tag, the tag next to the other twelve and next to
  REDCap's own tags: 147 checks.
- Conditions over another event and another instance, for seven kinds of rights and a respondent: 55 checks.
- The page in real Chromium: each Save button, Cancel, Delete, Enter, double click, survey buttons, fields nobody can fill,
  100 open fields, 375 px, script in labels and messages: 54 checks. Without a browser: 48 checks.
- The live server (REDCap 17.0.6, project 171, 2026-12-13): every field type, every save button, a survey with one section
  per page, the module log, and five sets of rights with the test account `uvtag_tester`: 61 rows.

## What holds

- All kinds of people get the right rule on the page, and a blank is logged whoever saves.
- Cancel and Delete are never held. Previous Page and Save & Return Later are not held. A required field of a later survey
  page does not hold the page before it.
- The value of another form is not sent to a person without rights or to a respondent. (REQUIRED-4 is about the answer.)
- Script in a label or a message is shown as text.
- The same blank saved again is not logged twice.
- The server's work depends on the form, not on the project: 2 reads for a page, 3 for a save, at 50 and at 2,000 fields.
- Time on the server with 500 fields, each with its own message: 85 ms for the page, 108 ms for the save, 15 ms for one
  record of a scan. With one tag for all fields: 27 and 43 ms.

## What did not hold

| Finding | Level | In one line | Fixed by |
| --- | --- | --- | --- |
| REQUIRED-1 | High | a hard rule on a list with nothing to pick holds the save for ever | this branch |
| REQUIRED-2 | Medium | `@IF(..., @HIDDEN, ...)` switches the audit and the scan of the field off | this branch |
| REQUIRED-3 | Medium | the same tag on two forms: the second form is not checked | 2.7.1 |
| REQUIRED-4 | Medium | the notice tells a person without rights the other form's value | 2.7.1 |
| REQUIRED-5 | Medium | spaces and empty lines in a rich text box count as an answer | this branch |
| REQUIRED-6 | Medium | long forms: one pass over the styles for every field, on a click and on Save | this branch |
| REQUIRED-15 | Medium | a blank slider never holds the save (every tag) | this branch |
| REQUIRED-7 | Low | the click on Save is lost when the notice goes away | 2.7.2 |
| REQUIRED-8 | Low | a hard rule over another form does not say that it holds nothing | 2.7.2 |
| REQUIRED-9 | Low | radio buttons do not tell a screen reader of the notice | this branch |
| REQUIRED-10 | Low | notices are written again although nothing changed | this branch |
| REQUIRED-11 | Low | the save message does not follow the order of the form (every tag) | this branch |
| REQUIRED-12 | Low | `@UVREQUIRED=""` makes the field always required | this branch |
| REQUIRED-17 | Low | an embedded field shows no notice when the form opens | this branch |
| REQUIRED-13, -14, -16 | Info | cut label, notice beside `@UVCOUNTER`, "* must provide value" in the message | this branch |

## Checks of the fixes

- The CI list on this computer: 134 of 138 steps passed on 41aaa67. Three of the four failures were mine (a file name, and a
  test stub that the form rights suite rewrites) and pass now. The fourth was in two `@UVRANGE` test files, and 7a6bf25 fixed
  it. The mutation runners were not run. All their 1,659 anchors are found; one, in `delta_mutations.py`, follows the new code.
- On 165f77d the new checks fail where they should: 25 of 48 in `rights_required_js.cjs`, 12 in `rights_required_php.php`,
  4 in `rights_required_config_php.php`.
- Real Chromium: not run yet on the final branch.

## Decided without asking, as `MERGE_RULES.md` says

- `@UVREQUIRED=` and `@UVREQUIRED=""` are refused (REQUIRED-12). A project that has one of them today loses that rule until
  the tag is corrected, and the form says so. The other way was to keep it and write it in the guide.

## What was not run, and why

- The fixes on the live server, because they need a deployment. After it, look at radio buttons used up by `@MAXCHOICE`, a
  blank slider, spaces in a rich text box and an embedded field.
- Rights on the server for P4, P7, P8, P13, P14 and P15. The local tests cover them.
- The validation scan (switched off on this server), API import, mobile app, double data entry, a screen reader, 200 % zoom.
  Each has a row in `matrix.csv`.

## Left in project 171

Records 1, 2 and 3 with made-up data, the dictionary `dictionary_171.csv` (555 fields), the survey on `t_other`, and the test
account with the rights of a clerk.

## Corrections made on the way

- REQUIRED-1 first also blamed lists emptied by `@UVCHOICES`. The module refuses such a rule, so the hold was right. The two
  checks were taken out.
- REQUIRED-6 first said that the form is laid out once for every field. Chromium counts one layout and 501 style passes.
- REQUIRED-2 first also blamed a note with `x@HIDDEN`. REDCap hides such a field, so the module is right.
- My first stub gave rights as lists. REDCap gives text. All rights checks were run again with text; no result changed.

## Files

`tests/rights_required_php.php`, `_config_php.php`, `_config_cases.inc`, `_shared_php.php`, `_events_php.php`,
`_settings_php.php`, `_js.cjs` (in CI); `_browser.py`, `_pagecfg.php`, `_perf.php` (run by hand).
