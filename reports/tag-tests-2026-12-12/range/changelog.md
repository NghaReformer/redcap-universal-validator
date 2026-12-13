# Release note for the @UVRANGE fixes

## Fixed

- `@UVRANGE` "return": a survey respondent's save now writes the returned values. REDCap names the user `[survey respondent]`
  on a survey, and the missing form rights of that name kept the values out (RANGE-1). The `saver_may_edit` mark in the
  log of `@UVCOUNTER` uses the same test, so a survey save no longer gets that mark.
- "Cannot save yet - please fix the flagged field(s)" names only the values that must be fixed, and the cursor goes to
  the first of them. It named values that may be kept as well (RANGE-5).
- A wide table of reference values scrolls in its own box. On a phone it moved the whole form sideways (RANGE-8).
- The heading of a growth chart can be read on a dark survey theme (RANGE-9).
- Two configuration messages: a date of birth in another event is named in plain words, and two tags with fixed limits
  are no longer told that they share a "reference" (RANGE-10).

## Changed

- `@UVRANGE` "return": saves stop writing limits into a form nobody has opened. Until now, saving the enrolment form put
  them into the visit form, and REDCap then showed that form as started. A form gets its limits once it has data, as the
  examples guide says. Limits already stored stay, and follow a corrected sex or date of birth. The Validation scan does
  not call an unopened form out of date. Values of `@UVEXISTS` and `@UVCOUNTER` are written as before (RANGE-3).
- The question before saving says what each value is: "Validation FAILED for:", "Unusual, please check:" with the usual
  range beside the field name, and "These fields are still empty:". An unusual `@UVRANGE` value was listed as failed.
- The examples guide warns that returned limits with many decimals give back the sex and the date of birth to people who
  may not open that form (RANGE-6).

## Deploy

- No setting and no table changes.

## Tests

- New: `tests/rights_range_php.php` (29 checks) and `tests/rights_range_js.cjs` (8 checks).
- Extended: `silent_change_dom_js`, `growth_chart_dom_js`, `growth_module_php`, `branching_php`, `registry_php`.
