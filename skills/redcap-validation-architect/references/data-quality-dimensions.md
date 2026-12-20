# Data quality dimensions and the tags that cover them

## Contents

- The six dimensions
- Which tags cover each dimension
- Which dimensions each tag serves
- Completeness
- Uniqueness
- Validity
- Accuracy
- Consistency
- Timeliness
- Reviewing a dictionary by dimension
- What the module cannot cover

## The six dimensions

The six dimensions most data management plans use (DAMA UK, 2013). Name them in every plan and report, so the
study team can see which ones each form covers.

| Dimension | The question it asks |
| --- | --- |
| **Completeness** | Is every value that should be there, there? |
| **Uniqueness** | Is each thing recorded once, and only once? |
| **Validity** | Does the value have the right format, type, range and code? |
| **Accuracy** | Is the value the true one? |
| **Consistency** | Do related values agree, on the form, across forms and across visits? |
| **Timeliness** | Did it happen, and was it recorded, when it should have been? |

## Which tags cover each dimension

| Dimension | Main tags | Combinations that do more | REDCap's own feature, weaker |
| --- | --- | --- | --- |
| Completeness | `@UVREQUIRED` (with `when`) | `@UVREQUIRED` + `@UVJUSTIFY` (a reason for a value left out or unusual); `@UVREQUIRED` + a value check, because required never judges the value | Required flag (only warns) |
| Uniqueness | `@UVUNIQUE` (`with`, `also`, `scope`) | `@UVCOUNTER` to issue the number + `@UVUNIQUE` on it; `@UVUNIQUE` `with` name and date of birth to catch one person under two IDs | none |
| Validity | `@UVALIDATE` (format, check character), `@UVRANGE` hard limits, `@UVCHOICES` | `@UVALIDATE` + `@UVUNIQUE` on an ID; `@UVRANGE` hard limits + text validation type | text validation, min/max, `@CHARLIMIT` |
| Accuracy | check characters in `@UVALIDATE`, `@UVCONFIRM`, `@UVRANGE` soft limits and growth z-scores, `@UVDELTA` | `@UVRANGE` soft limits + `@UVJUSTIFY` (an unusual value needs a reason); `@UVEXISTS` + `return` (copy a value instead of typing it again); `@UVWRITEONCE` (keeps a verified value from being changed) | none |
| Consistency | `@UVASSERT`, `@UVCHOICES` | `@UVEXISTS` with `match`/`where` across forms or projects; `@UVDELTA` across visits; event and instance references; `@UVREQUIRED` with `when` (answer A requires answer B) | branching logic (hides, does not check) |
| Timeliness | `@UVWINDOW` | `@UVWINDOW` from an anchor date (visit window) + `notFuture`; `@UVWINDOW` counted from `today` (recorded soon after the event); `@UVASSERT` on split date and time fields | `@NOW`/`@TODAY` defaults |

## Which dimensions each tag serves

| Tag | Dimensions |
| --- | --- |
| `@UVREQUIRED` | Completeness; consistency, when its `when` ties one answer to another |
| `@UVUNIQUE` | Uniqueness |
| `@UVCOUNTER` | Uniqueness (it issues the numbers) |
| `@UVALIDATE` | Validity; accuracy, since a check character catches typos |
| `@UVRANGE` | Validity (hard limits); accuracy (soft limits, growth z-scores) |
| `@UVCHOICES` | Validity (codes allowed in this context); consistency (options that depend on other answers) |
| `@UVASSERT` | Consistency; accuracy, when it compares two records of the same fact |
| `@UVWINDOW` | Timeliness; validity (`notFuture`, `notPast`) |
| `@UVDELTA` | Accuracy (an implausible change); consistency across visits |
| `@UVEXISTS` | Consistency (the value refers to something that exists); accuracy (`return` copies instead of retyping) |
| `@UVCONFIRM` | Accuracy (double entry) |
| `@UVWRITEONCE` | Accuracy and integrity (a saved value is not overwritten) |
| `@UVJUSTIFY` | Completeness and accuracy (the reason for an exception is recorded) |

One field often serves several dimensions. A participant ID usually needs validity (`@UVALIDATE`), uniqueness
(`@UVUNIQUE`), accuracy (the check character) and completeness (`@UVREQUIRED`).

## Completeness

- Every field marked Required gets `@UVREQUIRED={"blockSave":"hard"}`. REDCap's flag only warns. A field hidden by
  branching logic is not required, so the branching need not be repeated.
- A field shown on screen but not marked Required (symptoms, a "specify" box after "Other") is a gap. Use
  `@UVREQUIRED` with a `when` that matches when the answer matters: `@UVREQUIRED="[symptom_other]='1'"`.
- Required never judges the value. "N/A" or "test" fills a required text field, so pair free text with a pattern,
  or a check that refuses such placeholders, where it matters.
- `@UVREQUIRED` takes text, notes, dropdown, radio, yes/no, true/false, SQL and slider fields, not file or checkbox
  fields. For a result photo (a file field) keep REDCap's Required flag and find the blanks with the Validation scan.
  For "tick at least one box", use an `@UVASSERT` on a related field, or REDCap's Required flag on the checkbox.
- The module cannot tell that a whole form was never opened. A rule on a form runs only when that form is opened or
  saved. Find missing forms with the Validation scan or a Data Quality rule.

## Uniqueness

- Where an ID is created: `@UVUNIQUE` (`scope` per project, Data Access Group or event).
- A composite key: `@UVUNIQUE={"with":["visit"]}`, where one participant may have one row per visit.
- The same value in several fields (several ID slots on one form): `@UVUNIQUE` with `also`. Within one record, with
  references off, compare the slots with `@UVASSERT` (recipe in `choosing-a-tag.md`).
- One person under two IDs: `@UVUNIQUE` `with` name and date of birth on the field that should not repeat, as
  `confirm`, because twins and namesakes exist.
- Numbers the study issues: `@UVCOUNTER` gives them out without repeats. It can leave gaps.
- `uv_expect` cannot test uniqueness. Give the live check from `module/testing.md`.

## Validity

- Format and check character: `@UVALIDATE` (`pattern`, `algorithm`, `type`).
- Numeric limits outside which a value is impossible: `@UVRANGE` `hard` limits, with `hardBlock`.
- Codes allowed in this context: `@UVCHOICES`. "None of the above" with another box ticked is a validity error.
- Dates that cannot be in the future: `@UVWINDOW={"notFuture":true}`.
- REDCap's text validation already refuses a date in a number field. Do not add a tag that repeats it.

## Accuracy

Nothing in a database proves a value true. These tags catch the errors that make a value false:

- Typos in IDs: a check character (`@UVALIDATE` `algorithm`) catches a mistyped character and most swapped
  neighbours. `uv_make_id.php` shows a typo it catches.
- Values typed twice: `@UVCONFIRM` on the second field.
- Plausible but unusual values: `@UVRANGE` soft limits (a note) inside hard limits (a block). For children, WHO
  growth z-scores. Add `@UVJUSTIFY` so an unusual value is saved with its reason.
- Implausible change since the last visit: `@UVDELTA`.
- Values copied rather than retyped: `@UVEXISTS` with `return`.
- Placeholders that look like data (999, 00, "not known" codes): skip them in the range with a `when`. They are
  allowed codes, not measurements.
- A value that must not change after verification: `@UVWRITEONCE`.

## Consistency

- Within a form: `@UVASSERT` ("if smear positive, then culture done"; "end after start").
- An answer that limits another's options: `@UVCHOICES` per branch.
- An answer that makes another required: `@UVREQUIRED` with `when`.
- Across forms of one record: `@UVASSERT` reading the other form. Such a rule never holds the save on the page.
  The linter lists these rules under ADVISORY; add their fields to "Shared reference fields".
- Across records or projects (a specimen on the result form must exist on the collection form): `@UVEXISTS`, with
  `match` or `where` to check that it matches.
- Across visits: `@UVDELTA`, or event and instance references (`--refs`).

## Timeliness

Two questions: did the event happen in its window, and was it recorded soon enough?

- Visit and procedure windows: `@UVWINDOW={"from":"[enrol_date]","window":[49,63]}`. Use `unit` hours for
  specimens ("tested within 6 hours of collection") on datetime fields.
- Order of events: `@UVWINDOW` with `"window":[0,null]` from the earlier date (same day or later).
- Split date and time fields: `@UVASSERT` on the time, `when` the dates are equal.
- Recorded soon after the event: a window counted from `today` on the event date. A saved value is judged against
  the day it was saved, so `@UVWINDOW={"from":"today","window":[-3,0],"blockSave":"confirm"}` asks whenever an event
  is entered more than 3 days late.
- Not in the future: `"notFuture":true` on every date of something that has already happened.

## Reviewing a dictionary by dimension

1. For each form, list its fields under the six dimensions they need: required fields, IDs, codes, measurements,
   related answers, dates.
2. Write the tags. Classify each rule by its main dimension.
3. In the hand-over, give a coverage table per form: one row per dimension, with the number of rules, and the gaps
   left, saying why each is left (needs the protocol, needs a field that does not exist, outside the module).
4. A form with dates but no timeliness rule, or IDs but no uniqueness rule, needs a reason in the report.

## What the module cannot cover

| Gap | Where it belongs |
| --- | --- |
| A form never started; a whole visit missing | Validation scan, a REDCap Data Quality rule, or a report |
| Values written by the API, the Data Import Tool or a Mobile App sync | The Validation scan; the post-save audit may not run for them (rules check only browser saves as they happen) |
| Time between entry and event when the dates are on another form | A report on the form's save time |
| The same person enrolled under two different names | Record linkage outside REDCap |
| Whether a value is true | Source data verification |
