# `@UVCHOICES`: report of the 2026-12-12 test, with the fixes of 2026-12-13

**The 15 findings on 2.6.2 (commit a3209a7) are fixed on the branch `fix/choices-findings`.** The branch is not pushed, merged or released, and no fix has run on a live server. Four of the findings were seen on the live server with 2.6.2.

## What the test found

The filter itself was sound on 2.6.2. For every kind of person (P1 to P20) the same saved record gave the right choices, a hidden saved answer stayed on the screen and was sent as it was, and the save audit and the scan listed the same hidden choices. No person without rights got the saved value of a form they may not open, and no endpoint answers about this tag.

Found were 1 High, 5 Medium, 8 Low and 1 Info. Each is described in `findings.md` with its cause, its test and what the branch does.

| Finding | On 2.6.2 | On the branch |
| --- | --- | --- |
| CHOICES-1 High | 20 dropdowns with 5,000 choices and 200 tags each need more than 512 MB, and no form of the project opens | 30 MB |
| CHOICES-2 Medium | one change with 500 filtered dropdowns took 881 to 1,000 ms | 95 to 185 ms, of which the browser needs about 85 ms to move the options |
| CHOICES-3 Medium | no notice for a person without rights to the parent's form | a notice that says the rule is checked after the save |
| CHOICES-4 Medium | the same tag on another form is not re-checked when the parent is saved | it is |
| CHOICES-5 Medium | a condition with a code the parent does not have is accepted without a word | a warning for people with design rights |
| CHOICES-6 Medium | after Back the dropdown is blank and the next save clears the answer | the answer comes back and is sent |
| CHOICES-7 to -14 Low, -15 Info | see `findings.md` | fixed |

CHOICES-3, 4, 5, 7 and 10 were in code that all tags share. Their fixes change the other tags in the same way.

## How the fixes were checked

- New tests fail on 2.6.2 and pass on the branch: 23 of 52 checks in `tests/rights_choices_findings_php.php` and 17 of 222 in `tests/choices_dom_js.cjs` fail on 2.6.2. `tests/rights_choices_steps_js.cjs` and `tests/rights_choices_memory_php.php` fail there too.
- `tests/rights_choices_php.php`: 525 checks for all 20 kinds of person, 0 failures.
- All PHP and JavaScript suites: 113 PHP files (PHP 8.3) and 75 JavaScript files, 0 failures. After the last change of the engine the 67 page suites ran again, on the minified engine.
- PHP 7.4 and 8.4: `rights_choices_php`, `rights_choices_findings_php`, `choices_php` and `hook_php`, 0 failures.
- Scan cases (store, worker, counting, justified, report) on MySQL 5.7, MySQL 8.0, MariaDB 10.5 and MariaDB 10.11: 797 checks on each, 0 failures.
- Mutation runners: every one of the 1,555 texts they look for still stands in the code. The runners themselves were not run, and there is none for this tag.
- By hand in the browser pane of the desktop app, on a local page drawn like REDCap 17, with 2.6.2 and the branch next to each other: Back button (also with a box like that of REDCap's autocomplete), keyboard focus, 375 px, 500 dropdowns.

## Two things to know about the fixes

- **CHOICES-4:** an `@UVREQUIRED` field on a form nobody has opened yet is logged as blank when the form in its condition is saved. 2.6.2 does the same when the two tags differ; now it also happens when they are identical.
- **CHOICES-5** is a warning and the rule stays on. An error that switches the rule off would also hit projects where an old code is still in saved records.

## Seen live on 2.6.2

REDCap 17.0.6, pid 172, one administrator, one record, 2026-12-13. The dictionary has 31 fields and stays in the project.

- Right: vertical and horizontal radio, checkbox, plain and autocomplete dropdown, embedded fields, `@RANDOMORDER`, `@HIDECHOICE`, `@MAXCHOICE`, `@NONEOFTHEABOVE`, `@READONLY`, `@DEFAULT` with a hidden choice, the refusal on a matrix field.
- Right: typing "La" in the autocomplete box suggests Lagos only, and arrow key and Enter choose it. A hidden answer stays, the save is held and the message names the field. A hidden label typed in full gets REDCap's own "Invalid value!", as any other unlisted text does.
- Wrong, as reported: CHOICES-5 (no message on `typo`), CHOICES-6 (Back leaves region and site blank), CHOICES-11 (`while: [country]='2'`), CHOICES-14 (`rd_show` offers nothing).

## Not run, and why

- **The fixes live:** the server runs 2.6.2. After a deploy, repeat on pid 172: Back, the warning on the field `typo`, the new messages, the error on `rd_show`.
- **Not seen live at all:** the public survey, import, the scan page (switched off on that server), repeating forms, choices cleared by `@MAXCHOICE` when full.
- **Rights live:** there is no approved test account.
- **`browser/*.cjs` on the branch:** they start a test browser, which is closed for all tag sessions until the coordinator opens it again.
- **Timings on a quiet computer.** The times in `perf.csv` are from 2.6.2 and a busy computer. Counts, bytes and memory are valid.
- E-signed forms, draft changes in production, mobile app sync, survey queue.

## Files

- `tests/rights_choices_php.php`, `rights_choices_findings_php.php`, `rights_choices_memory_php.php`, `rights_choices_steps_js.cjs`, with the helper `rights_choices_mock.php`: in the CI workflow.
- `browser/`: the checks in Chromium through Playwright (340 on 2.6.2), the findings there, timings, and the page they share. Not in CI, since the repository has no Playwright.
- `matrix.csv` (the rows marked `[fix/choices-findings]` are the branch, all others 2.6.2), `perf.csv`, and `raw/` with the results both are built from.
