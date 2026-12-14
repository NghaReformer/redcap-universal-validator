# `@UVASSERT`: report of the 2026-12-12 test, with the fixes of 2026-12-13

The test ran on tag a3209a7 (2.6.2) with PHP 8.3, Node 24 and a stub REDCap. It found 1 High, 3 Medium, 3 Low and
1 Info (`findings.md`). The fixes are on the local branch `fix/assert-findings`, which holds 2.7.1
and the fixes of `@UVALIDATE` and `@UVRANGE` (165f77d). The branch is not merged into `main`, pushed or released, and no
fix has run on a live server.

| Finding | On 2.6.2 | On the branch |
|---|---|---|
| ASSERT-1 High | ten page views give a person an exact number from a form they may not open | no answer, and the rule is checked after the save |
| ASSERT-2 Medium | the same person is told whether `[arm]='2'` holds | unchanged: needs the user |
| ASSERT-3 Medium | a check left to the save is off without a word | the field says so (fixed with `@UVCHOICES`) |
| ASSERT-4 Medium | one tag on two forms misses the second form on save | both are checked (fixed with `@UVCHOICES`) |
| ASSERT-5 Low | a correct pair on a repeating form is logged as not checked | no entry |
| ASSERT-6 Low | a Missing Data Code in another event flags correct data | unchanged: needs the user |
| ASSERT-7 Low | six messages do not say what to do | reworded |
| ASSERT-8 Info | a half-typed date is compared as typed | unchanged, documented |

ASSERT-1, 3, 4, 5 and 7 are in code that all tags share. Their fixes change the other tags in the same way.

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

- **ASSERT-1:** `tests/rights_assert_oracle_php.php` searches for a hidden saved value from the yes or no alone, in 18
  ways: `assert`, `when`, `not`, arithmetic, a branch, a survey, another event, a named reference with its `match`,
  `aggregate` and `elapsedFrom`, a person who may only read the other form, and rights that are missing or cannot be read.
  On the code before the fix each way gives 437 in ten page views or tells a right guess from a wrong one. On the branch
  none does. Nine controls hold the answers that must go on coming. The branches of the live lookup had the same gap;
  `tests/unique_max_php.php` holds it.
- **19 mutations** of the fixes (`tests/assert_mutations.py`), each caught by a test. The last full run on the merged
  branch was stopped after 12; the other 7 were caught in the runs before the merges.
- **All 20 kinds of person:** 886 checks, 0 failures, and 446 for event and instance references. `matrix_fix.csv` has
  2,109 rows, all passed.
- **Random rules:** 80,000 conditions with 404,640 verdicts, PHP, JavaScript and the oracle from the guide, 0 differences,
  and 20,000 conditions on `engine.min.js`. Page, audit and scan on every field type: 43,200 verdicts, 0 differences.
- **All suites on PHP 8.3 and Node 24:** 126 PHP and 80 JavaScript files pass. The clock check of `lookup_edge_php` failed
  once under load and passed three times alone.
- **PHP 7.4:** the suites of this tag and 13 others that the fixes touch pass.
- **Cost:** a page with 200 rules over two other forms, in a project with 5,000 fields, takes about 90 ms with and without
  the fixes. The first version of the ASSERT-1 fix added 3.3 s there and was replaced.

## Not run, and why

- **Live on pid 169: nothing was checked.** Chrome answered no script call on 2026-12-12. After the restart of the
  computer the built-in browser showed the REDCap login page, where the brief says to stop. The dictionary is ready
  (`dictionary_169.csv`) and was not uploaded. The project is untouched.
- **Rights checks live, and the fixes live.** After a deploy, repeat ASSERT-1 first: a rule on one form that compares
  fields of two other forms, opened by a person without rights to one of the two.
- **Timings:** `perf.csv` holds reads, bytes and steps of 2.6.2. `perf/` holds the programs that measure time once the
  machine is quiet.
- **PHP 8.1 and 8.4, and the four databases.** The fixes change no query.
- **Phone width, 200 % zoom, screen reader:** need the live page.
- **Projects of 10,000 records and more:** the tag reads its own record only and has no table, so size was tried to
  5,000 records in memory.

## Needs the user

The user decided ASSERT-2 on 2026-12-14: hide the answer, on surveys too. It is not built yet, see `PAUSE.md`. ASSERT-6 is
open.

1. **ASSERT-2:** may a person who cannot open a form see whether `[arm]='2'` holds? In a blinded trial this tells them
   the arm. The guide, `EVENT-INSTANCE-REFERENCES.md` and the README's part on conditions say that such an answer is
   sent. The README's part on `@UVASSERT` says that a person without rights to the form sees no verdict. Recommended:
   no, unless the field is listed in Shared reference fields.
2. **ASSERT-6:** should `<`, `>`, `<=` and `>=` give no answer when the field of another event holds a Missing Data
   Code, as they do in the same event? The user guide says that the code is read as written. Recommended: yes.

## Files

- `tests/rights_assert_*`: the PHP and JavaScript suites, all in the CI workflow, with two helpers, and
  `tests/assert_mutations.py`.
- `matrix.csv` is 2.6.2 and `matrix_fix.csv` the branch, one row per check. `perf.csv` is 2.6.2.
- `changelog.md`: the text for the release.
- `make_dictionary_169.py` and `dictionary_169.csv`: the live test, not run yet.
