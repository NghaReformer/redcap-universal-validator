# `@UVASSERT`: report of the 2026-12-12 test, with the fixes of 2026-12-13 and 2026-12-14

The test ran on tag a3209a7 (2.6.2) with PHP 8.3, Node 24 and a stub REDCap, and on 2026-12-14 on the live test project.
It found 1 High, 3 Medium, 3 Low and 1 Info (`findings.md`). The fixes are on the local branch `fix/assert-findings`, which
holds 2.7.6 (integrate/2.7.6 at be1950d). The branch is not merged into `main`, pushed or released, and no fix has run on a live
server.

## What changes for projects that exist today

1. **Surveys.** A rule whose condition reads another form, such as `"when":"[hiv]='1'"`, acts on the survey page today. After
   the update it does nothing there until the field is listed under "Shared reference fields": no message, no required
   mark, no filtered choices, no held save. The check after the save and the scan go on. The module log names each such
   rule after a survey save.
2. **Staff without rights to the form that is read.** The same, and the field says that the rule is checked after the save.
3. **Missing Data Codes in another event.** `<`, `>`, `<=` and `>=` no longer report a value against a code. The next scan
   lists fewer findings.

Nothing changes for people who may open the form, for fields of the same form or survey, or for stored data.

| Finding | On 2.6.2 | On the branch |
|---|---|---|
| ASSERT-1 High | ten page views give a person an exact number from a form they may not open | no answer, and the rule is checked after the save |
| ASSERT-2 Medium | the same person, and a respondent, is told whether `[arm]='2'` holds | no answer, unless the field is a shared reference field |
| ASSERT-3 Medium | a check left to the save is off without a word | the field says so (fixed with `@UVCHOICES`) |
| ASSERT-4 Medium | one tag on two forms misses the second form on save | both are checked (fixed with `@UVCHOICES`) |
| ASSERT-5 Low | a correct pair on a repeating form is logged as not checked | no entry |
| ASSERT-6 Low | a Missing Data Code in another event flags correct data | no verdict for `<`, `>`, `<=`, `>=`, as within one event |
| ASSERT-7 Low | six messages do not say what to do | reworded |
| ASSERT-8 Info | a half-typed date is compared as typed | unchanged, documented |

Every fix but that of ASSERT-7 is in code that all tags share and changes the other tags in the same way.

## How ASSERT-2 is built, and the choices in it

Who may read a field is asked in one place (`UniversalValidator::fieldReader()`), and what a survey may be told in one
(`answerableFields()`). `Logic::fold()` settles a condition within one event and `TemporalRules::compile()` one over events;
the live lookups choose their branch with the same two. No tag has code of its own for it.

- **A shared field on a survey gives the answer and never the value.** Projects that use the setting today were promised that
  it never applies on surveys. So a rule against a fixed value acts for respondents, and a comparison with what they type, a
  window, a change or a growth rule counted from the field stays with the check after the save.
- **A respondent sees no line** where a rule is left to the save. Staff do.
- **A whole rule is left to the save when one part of its condition may not be told**, also when another part would decide it.
- **Shared fields now count in another event too** (`[baseline_arm_1][consent_date]`). Without this a project with events had no
  way to allow such a rule. The guide said until now that such a reference always needs rights to the form.
- **No note after a save** names a finding to a person who may not read its condition.
- The text of the condition is left out of the page source as before (CHOICES-10).

**Designers** get one line in the module log for each survey rule that stays silent, with the field to list. For staff forms
this is a proposal, not built: a table on the Validation scan page, "Rules that read another form", with the rule's field,
the fields read, their forms, and whether each is shared. It needs a reader over all rules, the events a reference names
and the setting, about a day with tests. The log line was the small part of it.

## What was tested on 2.6.2

| Part | Amount | Result |
|---|---|---|
| Random conditions: an oracle written from the guide, the page engine, `php/Logic.php` | 240,000 conditions, 1,214,704 verdicts, arithmetic on and off; 20,000 more on `engine.min.js` | 0 differences |
| Page against audit against scan, every field type, same form, other form, other event | 189,360 verdicts | 0 differences |
| People P1 to P20, page, audit, scan, survey, calls by hand | 886 checks | 33 fail: ASSERT-1 and ASSERT-3 |
| Event and instance references for 9 kinds of person | 446 checks | 1 fails: ASSERT-1 |
| Every option, wrong type, hostile text | 558 checks | all pass |
| Branches, shared tags, calculations, circular rules, repeats, log modes, other tags on the field | 88 checks | 2 fail: ASSERT-4 |
| Settings dialog, tag and dialog on one field, message per language, shared reference fields | 92 checks | all pass |
| One block per finding, with controls | 14 checks, and 4 searches for a hidden value | 5 and 4 fail, as they should |

## Live on REDCap 17.0.6, module 2.6.2, project 169 (2026-12-14)

The 26 fields of `dictionary_169.csv` were uploaded, one record was filled in, and the project was opened by the
administrator and as the test account (edit on the main form, read only on the second, no access to the third).

| Check | Result |
|---|---|
| Administrator: integer, two date formats in one comparison, radio, checkbox, a field shown by branching, calculated total | verdicts right while typing |
| Compulsory rule broken, Save pressed | "Cannot save yet", page stays |
| Advisory rule broken, Save pressed, question answered with no | page stays |
| Message with markup | shown as text, nothing runs |
| Rules that read another form | right, marked as read when the page opened, save not held |
| Module log after the save | six `invalid-id-saved` entries for the six rules broken in the save |
| Test account: the form without access | refused by REDCap, and its values are not in the source of the open page |
| **ASSERT-1**, test account | seen: "Guess is below" from a form without access |
| **ASSERT-2**, test account | seen: "Not for this person", and the source holds `"assert":"[arm]='2'","assertAst":["const",false]`, for `when` too |
| **ASSERT-3**, test account | seen: a compulsory rule against the closed form says nothing |

## What holds

- Page, audit and scan give the same verdict for every condition tried.
- The saved value of a form a person may not open was in no page source, message, log entry or scan row. ASSERT-1 and
  ASSERT-2 leak by the answer, not by the value.
- All form levels of both code generations are read right, also mixed, as numbers, unknown and missing. Rights that
  cannot be read give no access.
- The audit finds every bad value of the saved form whoever saves, also from import, API, mobile and cron.
- Compulsory rules on one form hold the save. A rule that reads another form or event never does, and neither does a
  rule placed on a calculated field, as documented.
- Rules that read each other in a circle, 50 fields in a chain, and 10 branches on one field settle without a loop.
- Cost grows with the rules and not with the form. One change reads 34 field values with 200 rules on a form of 500 or
  of 2,000 fields, and 4,004 when all 200 rules read the changed field. A page and a save read one record once, whatever
  the project holds. A scan reads 200 records at a time: 6 reads for 1,000 records, 26 for 5,000.
- Conditions of 10,000 characters, 10,000 brackets and 50,000 quotes are refused with a reason.

## How the fixes were checked

| Check | Result |
|---|---|
| All 135 PHP suites on PHP 8.3 and all 84 JavaScript suites, one at a time, on the tree with be1950d | pass. An earlier run found two suites that held the former answer for a barred form. They hold the new one now |
| The PHP suites on PHP 7.4, before be1950d | 133 of 134 pass. `form_rights_php.php` starts other suites by a command that Windows refuses on 7.4. The 50 suites it starts pass by themselves. After be1950d nine suites ran again on 7.4, with the new `return_in_loop_php.php` and the suites of the changed loops, and pass |
| `hidden_answers_php.php`: every tag with a `when`, staff and respondents, one event and several, page source, lookup answers, notes after the save, audit | 4,380 checks pass. On 2.6.2, 801 of them fail |
| `rights_assert_oracle_php.php`: a search for a hidden value from the answers alone | nothing to read in 22 ways. 2.6.2 gives the value away in 20 |
| `missing_codes_events_php.php` | 77 checks pass. On 2.6.2, 67 fail |
| Random conditions with an oracle written from the guide, both runtimes | 60,000 conditions, 305,820 verdicts, 0 differences |
| `tests/assert_mutations.py` | all 30 killed. Six lived at first, and the suites got a case for each |
| `tests/unique_max_mutations.py` | all 158 killed. Two lived at first, and the suite got a case for each |
| The other 12 mutation runners, since the changed code serves all tags | 1,485 mutations killed, 93 not run (they need a database or the `intl` extension). Four of `arith_mutations.py` lived at first, because their suites tested people who are now told nothing. They have new cases |
| Cost against 2.7.6, two runs, 200 rules on a form that reads another, about 2,500 fields | page 49 to 71 ms, before 55 to 81 ms. Save 19 to 35 ms, before 19 to 32 ms. No difference beyond the noise |

## Not run, and why

- **The fixes live.** The server runs 2.6.2. After a deploy, on project 169: open record 1 as the test account. `probe`,
  `fixed` and `m_low` have to say that they are checked after the save, and the page source must not tell the arm. Then
  list `arm` under "Shared reference fields": `fixed` shows its message. Then switch on a survey for the main form and
  repeat both steps as a respondent.
- **PHP 8.1 and 8.4, and the four databases.** The fixes change no query.
- **Phone width, 200 % zoom, screen reader.** The fixes add no element to the page.
- **Projects of 10,000 records and more:** the tag reads its own record only and has no table, so size was tried to
  5,000 records in memory.

## Needs the user

Nothing is open. The user decided ASSERT-2 and ASSERT-6 on 2026-12-14, passed on by the coordinating session.

## Files

- `tests/rights_assert_*`, `tests/hidden_answers_php.php` and `tests/missing_codes_events_php.php`: the suites, all in the CI
  workflow, with two helpers, and `tests/assert_mutations.py`.
- `matrix.csv` is 2.6.2 and `matrix_fix.csv` the branch, one row per check. `perf.csv` is 2.6.2.
- `changelog.md`: the text for the release.
- `make_dictionary_169.py` and `dictionary_169.csv`: the live test. Record 1 of project 169 is left as it was saved.
