# @UVRANGE: test report, 2026-12-12 and 13

Version 2.6.2, commit a3209a7. The fixes are on `fix/range-findings`; `findings.md` gives the state of each. Rights and saves ran on the real module
with a stub of REDCap that gives rights the way REDCap 17.0.6 does. The page ran in Chromium until 23:20 on the first
day and on a DOM stub after that.

## Result

11 findings: 1 High, 3 Medium, 5 Low, 2 Info (`findings.md`). No wrong limit and no wrong z-score was found.

## Tested, and it holds

- **z-scores, percentiles, limits in kg and cm.** 170,114 points of all 12 references: every table row, between rows,
  both ends, outside, each sex. My own calculation at 40 digits from the tables in `data/`. 543,686 values compared in
  PHP 8.3, `engine.js` and `engine.min.js`: 0 wrong. PHP 7.4 gives the same file.
- **Fixed limits.** 40,000 cases against exact decimals (at the limit, negative, `1e3`, decimal comma): 0 differences.
- **Ages from dates.** 11 pairs of date formats, 9 pairs of days, 6 time zones, leap days and clock changes: 0 wrong.
- **Rights.** 5,190 combinations of form rights, old and new codes: the date of birth and the sex are in the page only
  for people who may open their form. P1 to P15 and P20 get the same limits, save findings and scan results.
- **Surveys.** No saved input of another form or of another survey page is in the page source.
- **Two visits, two groups.** Inputs in another event or instance follow the same rights. Without the right, the page
  source is the same for a boy, a girl and a blank.
- **Configuration.** 356 wrong or odd tags: each is refused with a message, or works as the documents say.
- **Other tags and field types** beside it, missing data codes, import with out-of-date returned values, double data
  entry, project status, odd usernames and record names, a second language: as documented.
- **Chart.** Phone, 200 % zoom, print, Windows high contrast, text for a screen reader. Curves carry their number, so
  colour is not the only sign.

## Does not hold

| | Finding | Who |
|---|---|---|
| RANGE-1 High | Survey save writes no returned values | P16 |
| RANGE-2 Medium | First press on Save after a flagged value does nothing (same as UNIQUE-1, EXISTS-10, VALIDATE-4) | everybody with a mouse |
| RANGE-3 Medium | Saving the enrolment form puts values into a visit form nobody opened | everybody who may edit |
| RANGE-4 Medium | Same tag on two forms: the other form is not checked again (same as WINDOW-1; fixed on `fix/choices-findings`, checked with my test) | everybody |
| RANGE-5 Low | The save message says "please fix" for a value that is only unusual | everybody |
| RANGE-6 Low | Returned values can give away sex and date of birth; the documents do not warn | P5, P6, P11 |
| RANGE-7 Low | Correcting a date of birth makes one save per visit, up to 500 in one request | records with many visits |
| RANGE-8, 9 Low | Wide tables on a phone; chart heading on a dark theme | P16, phone |
| RANGE-10, 11 Info | Two configuration messages; charts are built again on each view | designers |

## Speed

`perf.csv`, measured on 2026-12-13 from 06:16 to 06:19 with the `bench` slot. 20 GB of memory was free at the start and
14 GB at the end, and other sessions were working, so the times are high rather than low. Without the slot at 05:50,
with 25 GB free, they were between the same and half as long (300 growth rules: 81 ms).

- One value changed on a form with 500 rules: 0.07 ms of script (target 50 ms). Sex changed with 500 growth rules: 47 ms.
- Server part of the page: 40 ms for 300 fixed rules, 152 ms for 300 growth rules, 0.5 to 0.75 s for 2,000 rules.
- 300 growth rules send 59 KB. A reference table goes to the page once.
- First chart: 50 ms on the server. 50 charts: 123 ms on the server and 169 ms of script.
- Scan of 5,000 records with 10 growth rules: 6.4 s, 6 queries and 26 reads of records.
- `@UVRANGE` has no AJAX call of its own.

## Live on pid 174

2026-12-13, 06:36 to 06:55, module 2.6.2, REDCap 17.0.6. Non-administrators were the account `uvtag_tester`, seen with
"View project as user". I checked in the coordinating session that the user had allowed it for projects 166 to 178.

- **Right:** z-scores, limits, percentile, chart and comma decimals. No date of birth in the page for a person without its
  form, in and out of group North, nor for a survey respondent. That person's save stores the right values. A form that
  may only be read keeps its values. A record of another group does not open.
- **Wrong:** RANGE-1 (the survey stored no returned values), RANGE-3 (an untouched form got limits and a status) and
  RANGE-5 (an unusual value asked about as "Validation FAILED").
- Left in the project: records 1 to 3, my dictionary, `t_other` switched on as a survey, and `uvtag_tester` in group North.

## Not run, and why

- **Live rows of P3, P4, P7, P8, P9, P13, P14, P15 and P20**, and three kinds of survey link. 13 sessions share one live
  slot. The module asks only for the form level and the group, which the live rows cover. All ran on the stub.
- Live scan: the Validation scan is switched off on that server.
- Screen reader speech, Firefox and Safari. The fixes of RANGE-8 and 9 were checked in Chromium on 2026-12-13 at 06:20:
  18 of 18 and 26 of 26 checks pass.
- API and mobile app against a real server, double data entry and project status live. They ran on the stub.
- "Limits read from fields" and "earlier points on the chart" do not exist in this version: a limit must be a number,
  and the chart shows this visit only.

## Needs the user

Nothing now. Decided on 2026-12-13: a visit form that nobody opened stays empty (RANGE-3). For RANGE-6 I chose a
warning in the documents, because a check in the module would refuse tags that work today.

## Files

- `matrix.csv`: results on 2.6.2, 1,403 rows: 1,357 pass, 27 fail, 19 not run. `matrix_after_fix.csv`: the same scripts on
  `fix/range-findings`, 1,104 rows, all pass.
- `probe/`: the scripts behind both. `screens/`: the chart on 2.6.2.
- `tests/rights_range_php.php` and `tests/rights_range_js.cjs`: the short tests, run by CI.
