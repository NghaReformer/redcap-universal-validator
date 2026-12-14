# `@UVREQUIRED` on 2.6.2 (a3209a7): report, 2026-12-13

**Result:** 14 findings: 0 Critical, 1 High, 5 Medium, 6 Low, 2 Info. 13 are proven, 1 is suspected.
678 rows in `matrix.csv`: 589 pass, 32 fail, 57 not run. Nothing was run on the live server.

## What was tested

- Every person P1 to P20, with both codings of the form rights and with the rights in the form REDCap 17 gives them (text):
  the page, the save audit, the scan, a made-up AJAX call. 348 checks.
- 38 right and 45 wrong ways to write the tag, the settings dialog against the tag, the tag next to the other twelve and
  next to REDCap's own tags: 142 checks.
- Conditions over another event and another instance, for seven kinds of rights and a respondent: 55 checks.
- The page in real Chromium: each Save button, Cancel, Delete, Enter, double click, survey buttons, fields nobody can fill,
  100 open fields, 375 px, script in labels and messages: 54 checks. Without a browser: 18 checks.
- The existing suites of the tag, before the work: all pass. There is no mutation runner for this tag.

## What holds

- All 38 kinds of people get the right rule on the page, and a blank is logged whoever saves.
- Cancel and Delete are never held. Previous Page and Save & Return Later are not held. A required field of a later survey
  page does not hold the page before it.
- A field that is read-only, disabled, calculated or hidden on the page never holds the save.
- The value of another form is not sent to a person without rights or to a respondent. (REQUIRED-4 is about the answer.)
- Script in a label or a message is shown as text.
- The server's work depends on the form, not on the project: 2 reads for a page, 3 for a save, at 50 and at 2,000 fields.
- Time on the server with 500 fields, each with its own message: 85 ms for the page, 108 ms for the save, 15 ms for one
  record of a scan. With one tag for all fields: 27 and 43 ms.
- A change of a box no rule reads: 1.5 ms with 500 fields.

## What does not hold

| Finding | Level | In one line |
| --- | --- | --- |
| REQUIRED-1 | High | a hard rule on a list with nothing to pick holds the save for ever |
| REQUIRED-2 | Medium | `@IF(..., @HIDDEN, ...)` switches the audit and the scan of the field off |
| REQUIRED-3 | Medium | the same tag on two forms: the second form is not checked (fixed on `fix/choices-findings`) |
| REQUIRED-4 | Medium | the notice tells a person without rights the other form's value (fixed on `fix/choices-findings`) |
| REQUIRED-5 | Medium | an emptied rich text box counts as an answer (suspected) |
| REQUIRED-6 | Medium | with 500 required fields one click takes 97 ms (target 50), with 2,000 it takes 980 ms: the form is laid out once for every field |
| REQUIRED-7 to 12 | Low | lost click on Save, no word that a rule does not hold, radio buttons silent for screen readers, notices written again, order in the save message, empty `@UVREQUIRED=""` |

## What was not run, and why

- **Every live check (project 171).** On 2026-12-12 Chrome did not answer scripts. On 2026-12-13 at 05:44 the built-in
  browser showed the login page after a restart of the computer. Project 171 was not changed. The dictionary for it is
  ready: `dictionary_171.csv`, 555 fields.
- **Rights with real people on the server.** There is no approved test account.
- API import, mobile app, double data entry on the server, a screen reader, 200 % zoom. Each has a row in `matrix.csv`.

## Needs the user

1. Sign in to REDCap in the built-in browser. Then this session can do the live part.
2. Name a real account that is not an administrator, for the rights checks on the server.
3. Decide REQUIRED-12: refuse `@UVREQUIRED=""`, or keep it as "always required" and write that in the guide.

## Corrections made on the way

- A first version of REQUIRED-1 also blamed lists emptied by `@UVCHOICES`. That was my mistake: the module refuses such a
  rule, so the choices were still there and the hold was right. The two checks and their rows were taken out.
- My first stub gave rights as lists. REDCap gives text. All rights checks were run again with text; no result changed.

## Files

In this worktree, not committed: `tests/rights_required_php.php`, `_config_php.php`, `_config_cases.inc`, `_shared_php.php`,
`_events_php.php`, `_settings_php.php`, `_perf_php.php`, `_pagecfg.php`, `_js.cjs`, `_browser.py`. No module file was changed.
The report folder in the main checkout holds older copies of `matrix.csv` and `perf.csv`; use the ones next to this file.
