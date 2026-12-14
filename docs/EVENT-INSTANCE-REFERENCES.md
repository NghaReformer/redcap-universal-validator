# Event and repeating-instance references

Enable **Enable event and instance references** in the project's module settings. It is off by default. Existing rules without extended references retain their existing behavior. Extended references work in the `when` and branch conditions of `@UVALIDATE`, `@UVASSERT`, `@UVREQUIRED`, `@UVUNIQUE`, `@UVCHOICES`, `@UVWINDOW`, `@UVRANGE`, `@UVDELTA` and `@UVCONFIRM`; in the `assert` of `@UVASSERT`, the `from` of `@UVWINDOW`, the `vs` of `@UVDELTA` and the field keys of `@UVRANGE` (`sex`, `age`, `by`, `measured`); and in `@UVUNIQUE` with `"scope":"record"`. `@UVEXISTS` and `@UVCOUNTER` refuse them: their `when`, and the `where` of `@UVEXISTS`, read fields of the entry being checked or of the entry found. `@UVWRITEONCE` and `@UVJUSTIFY` read no other entry, and the `of` of `@UVCONFIRM` names a field of the same form, with no event or instance. Extended rules are checked in conditions and branches, post-save audits, and direct and durable scans.

Extended browser checks are advisory, except the parts of `@UVWINDOW` that read only values on the current page: a `from` date on this page, `notFuture` and `notPast` keep the rule's `blockSave`. Exact current-page operands remain live; other entries are snapshots taken when the page opens. Save and reload after changing a matching key or another entry. A reference only reads the entry it names and never writes to it.

For worked action tags, see the [event/repeat examples](action_tag_validation_examples.md#validation-across-events-and-repeating-instruments). The same examples guide includes [mixed ID formats](action_tag_validation_examples.md#several-formats-on-one-field-alternates) and [dropdown/autocomplete choice filters](action_tag_validation_examples.md#uvchoices--dropdowns-autocomplete-radio-and-checkbox-choices).

## Scalar references

```text
[baseline_arm_1][consent_date]
[weight][2]
[weight][previous-instance]
[followup_arm_1][weight][last-instance]
[previous-event-name][weight]
[baseline_arm_1][consent(1)]
```

Use unique event names, not display labels. Supported event selectors are `event-name`, `previous-event-name`, `next-event-name`, `first-event-name`, and `last-event-name`. Relative events stay in the current arm and consider only events designated for the referenced instrument. Named events can address another arm in the same record.

Instance selectors are positive integers, `current-instance`, `previous-instance`, `next-instance`, `first-instance`, and `last-instance`. Previous/next mean the current number minus/plus one: instance 3's previous instance is 2 even if 2 was deleted. First/last select existing minimum/maximum numbers. Relative instance selectors need a repeating source context. Instance selectors on non-repeating targets are invalid. The `vs` of `@UVDELTA` reads `previous-event-name` and `previous-instance` differently: it takes the nearest earlier event or instance that holds a value, unless the tag says `"previous":"adjacent"`.

Without an instance selector, a reference into an independent repeat bucket is ambiguous. Use an explicit selector or shared-key match. A missing row is unresolved, not a blank answer. Where a missing entry is the only reason (no visit before the first, no instance before instance 1, an entry not saved yet), the save audit writes no `uvalidate-unconfigurable` notice, because the record and not the rule's configuration is the cause; the scan still lists those places as not checked. Existing all-blank repeat rows are retained using instrument completion markers.

A reference that no entry of the rule can resolve is a configuration error, not a deferral on every save: a relative instance selector where the rule's instrument repeats in no event, one whose target never repeats, and a reference without an instance selector into a repeating instrument that is never the rule's own entry. The check looks at every event that collects the rule's field; a reference that resolves from one of them is accepted, and the others defer at run time. Two cases keep their run-time behaviour, because the rest of the rule still works without the reference: a `@UVWINDOW` `from` with `notFuture` or `notPast`, which stops only the window part, and a reference read by one `@UVRANGE` branch, which sets aside only that branch.

An event, or an instance of a repeating event, holds an entry of an instrument only where that instrument was entered there: its form status, or one of its fields, holds a value. REDCap keeps one row per event and per repeating-event instance, so another instrument's data in the same event does not make an entry of this one. `count` and `exists` leave such an event out, and a reference into it is a missing row, the same as for an event with no data at all. A reference into the asking entry's own event or instance reads a field of another instrument there as blank, as REDCap's own logic does.

## Named bindings and matching

The JSON of `@UVASSERT`, `@UVREQUIRED`, `@UVUNIQUE`, `@UVCHOICES`, `@UVWINDOW` and `@UVDELTA` accepts a `references` object; the other tags refuse the key. The settings dialog accepts the same object in **Extended reference bindings**. Expressions refer to its aliases with `{alias}`. Bindings are declarative; arbitrary code, SQL, functions, and unsupported REDCap smart variables are rejected.

```text
@UVASSERT={"assert":"[result]>={matched}","references":{"matched":{"field":"threshold","event":"collection_arm_1","match":{"specimen_id":"[result_specimen_id]"}}}}
```

The target instrument comes from the dictionary. Keys use exact string equality, preserving case and leading zeros. Multiple keys use conjunction. Blank keys, zero matches, and multiple matches are unresolved for scalar lookups. A match cannot also specify an instance. Match source operands are plain scalar field references. Changing a live source key invalidates the lookup until save/reload; there is no refresh endpoint.

## Collections and exact numbers

Direct predicates can use `[field][any-instance]` or `[field][all-instances]`. Only one collection operand is allowed per comparison.

```text
@UVASSERT={"assert":"[weight]<={mean_weight}","references":{"mean_weight":{"field":"weight","aggregate":"average"}}}
```

Bindings accept `aggregate`: `count`, `exists`, `populated-count`, `distinct-count`, `sum`, `minimum`, `maximum`, `average`, `any`, or `all`. `count` counts rows, including saved blank rows; `exists` returns `1` or `0`. Distinct count compares exact strings. A value of spaces only is blank, as it is to every comparison: `populated-count` and `distinct-count` leave it out. Numeric operations ignore saved empty strings and values of spaces, reject populated nonnumeric values, and use exact decimal arithmetic. Average comparisons use a rational numerator/denominator, without rounding.

Current-page members remain live and appear once. Set `excludeCurrent: true` to omit the exact current entry. Select several events with `events: ["baseline_arm_1", "followup_arm_1"]`, or use `events: "arm", arm: 1` for all designated events in that arm. A binding accepts `event` or `events`, not both, and an event listed twice in `events` is a configuration error.

Empty counts return zero; empty `exists` returns zero. Other empty operations are unresolved. `events: "arm"` must name an arm in which some event collects the instrument; an arm that selects nothing is a configuration error, not a count of zero. Each collection is bounded at 10,000 members; decimal arithmetic is bounded at 4,096 digits. `sum` and `average` need the total to fit; `minimum` and `maximum` need only each value to fit. A shared 100,000-unit evaluation budget also bounds work across host contexts in one record/page/audit. It charges row lookups, value size, each listed event that has no saved row, and decimal arithmetic on values of 64 or more characters, every time that arithmetic runs. Shorter values cost nothing extra. On a data-entry form or survey, a value's size is its size in the page: the page escapes each `<`, `>`, `&`, `'` and `"` to six bytes, so a column of such text reaches the budget sooner there than in an audit or scan, and the page cannot grow past what the budget allows. Exceeding a limit produces an unresolved result, never a partial aggregate.

Audits and scans read each saved collection once per record and reuse it for every host context, so the cost of a record grows with its number of entries, not with the square of it. An `any-instance` or `all-instances` set, and an `any` or `all` binding, is sorted once; each host context counts its answer with binary searches. A binding with `match` or `excludeCurrent` groups the saved entries once by their key values; each host context takes its group and leaves out its own entry. A record with 3,000 repeat entries under `all-instances`, an `excludeCurrent` average, a count of other entries with the same key, an aggregate or a within-record uniqueness rule is checked completely inside the default budget. Two cases are still worked out per host context and reach the budget sooner: an aggregate over values of 64 or more characters, and a set compared with an average or a time difference. Reduce exceptionally large rule/collection workloads before rescanning a budget-exhausted record.

## Typed dates and elapsed time

Legacy expressions keep their existing comparison semantics. Use typed bindings for calendar validation:

```text
@UVASSERT={"assert":"{end}>={start}","references":{"end":{"field":"result_date","type":"date"},"start":{"field":"specimen_date","event":"collection_arm_1","instance":"first-instance","type":"date"}}}
```

Supported types: `date`, `datetime`, `datetime_seconds`. Saved values use canonical year-month-day formats; live values use the dictionary's configured display order. Invalid calendar values and mixed date/datetime comparisons are unresolved.

A date that has not been entered yet is a saved blank, not an unknown. It behaves as a blank does in every other comparison: an ordered test (`>=`, `<`) against it is not a violation in an `@UVASSERT` and does not activate a `when`, `=` against it is false, and `<>` is true. The same holds for an elapsed time built from a blank date, and for a blank field compared with an average. A missing row, by contrast, stays unresolved.

An unresolved part of a condition joined by `and` or `or` leaves the condition unresolved only when the other parts do not decide it. `"[flag]='1' or [result][previous-instance]='1'"` is true wherever `flag` is 1, instance 1 included, and `"[flag]='0' and [result][previous-instance]='1'"` is false wherever `flag` is not 0. On the page such a condition is advisory, since the unresolved part can change once its entry is saved; where the page's own values do not decide it, the rule shows the deferral notice. An invalid reference (an instance number too large to address) leaves the rule unresolved even when the rest decides it.

```text
@UVASSERT={"assert":"{elapsed}<=48","references":{"elapsed":{"field":"result_time","type":"datetime","elapsedFrom":"[collection_arm_1][collection_time][first-instance]","unit":"hours"}}}
```

Elapsed values are signed (`target - elapsedFrom`). `elapsedFrom` is one scalar reference; `any-instance` and `all-instances` are rejected there. Its field must have the binding's date type. A date `elapsedFrom` for a `datetime` binding is read as a datetime and never resolves, so it is a configuration error. Units are days, hours, minutes, or seconds. Date-only bindings allow calendar days. Datetimes use timezone-less wall-clock arithmetic, with no browser-local timezone or daylight-saving conversion. This is not a general REDCap `datediff()` evaluator. In a project with arithmetic in conditions turned on, an elapsed binding is a number like any other, so `{days_on_drug} / 7 >= 2` or `{gap} - 14 <= 3` take it; `elapsedFrom` itself takes no arithmetic.

## Within-record uniqueness

```text
@UVUNIQUE=record
@UVUNIQUE={"scope":"record","with":["specimen_type"]}
```

This compares entries on the target instrument across its designated events and instances in one record. It excludes only the exact current event/instrument/instance. Values, composite components included, compare as ordinary uniqueness compares them: trimmed, A-Z letter case ignored unless the rule sets `"caseSensitive":true`, and numbers by value in a field that holds them, so `007` and `7` are the same entry there. Multiple target fields are evaluated independently. Findings retain the uniqueness mode and are not sent through the distinct-record duplicate finalizer.

Project/DAG/event uniqueness keeps its existing cross-record behavior. Record-local browser checking uses authorized snapshots and live current operands, without a new AJAX endpoint. Branches can select different uniqueness scopes. Cross-record branches with extended selectors require authenticated source-read access for their AJAX check; unavailable/survey lookups defer to saved-data auditing and scans.

## Permissions, unresolved results, and operations

Raw off-page values are included only when the current user may read their source instruments, or when the project lists the field under **Shared reference fields**. A rule that reads a field the user may read neither way is deferred, whatever it compares the field with, a fixed value included: the page carries no value, no answer and no text of the condition, the user reads that the rule is checked after the save, and the audit and the scan check it. The page is the same when the protected instrument is empty, when one entry matches and when several do, so it tells neither whether entries exist nor how many. Up to 2.7.6 the answer of a comparison with a fixed value was sent to everyone.

On a survey every saved entry counts as protected. The page may be told one thing about it: whether a comparison holds, of a field the project shares or of a field of the survey's own instrument. It is never sent the value. A comparison with what the respondent types, and one between two saved entries, are deferred. Deferred selectors never activate an `else` branch. Advisory feedback cannot prevent API/import writes or race conditions.

A Missing Data Code saved in another event or instance is read as one in the same entry is: `<`, `>`, `<=` and `>=` get no answer from it, as from a blank, and `=` and `<>` compare the code as it is written. In an `any-instance` or `all-instances` set a member that holds a code counts as a blank member does. Up to 2.7.6 the four ordered comparisons compared the code's text, so `[dose]<=[baseline_arm_1][max_dose]` reported a violation where the maximum was marked `UNK`.

Relevant saves re-evaluate dependent host contexts, including another event on the same instrument. A rule is checked in each event, or repeating instance, where its instrument is designated and the record has data, even where that instrument was never opened. A `@UVREQUIRED` whose `when` reads another event fires where its form is still empty. Unrelated instrument saves do not cause extended data reads. The entry being saved is checked first, for every rule. Another host context is re-checked only where the save can change its verdict, which is when the rule reads the saved instrument through an event or instance reference, a binding, or record-scope uniqueness. A rule that reads the saved instrument only in its own entry is checked in that entry alone, so each save logs its violation once, as a rule without event references does. The default synchronous audit limit is 500 host contexts; configure **Maximum extended audit contexts per save** to change it. Read failures or truncation emit an incomplete-audit notice directing the user to a scan, one notice for every rule the audit did not reach.

A saved value that is not valid UTF-8 text (legacy imports) cannot be placed in a page. The rule that reads it is shown as not checked in the browser, every other rule on the page keeps working, and the audit and scans still judge the saved bytes.

Run scans after deletions and write paths that do not invoke the save hook. Hook coverage, repeating-event metadata representations, and rights behavior must be verified in the site's REDCap development project. No universal deletion-hook guarantee is made. Scans report unresolved rules separately and retain existing DAG/export restrictions.

Durable scans fingerprint the dialect, metadata, designation/repeat structure, dependencies and rule revisions. A changed configuration refuses further work on an old run; stop it and start a new scan. Disabling the feature preserves authored configuration and reports extended rules as unconfigured. It is the operational rollback; no stored record data is changed.

## Deployment acceptance

The local suite covers PHP 7.4/8.1/8.3/8.4, JavaScript parity/DOM behavior, and MySQL 5.7/8.0 plus MariaDB 10.5/10.11. This does not replace a live REDCap pilot. Before enabling in production, verify classic/longitudinal/multi-arm metadata, repeating events and forms, form/survey permissions, actual API/import hook behavior, deletion reconciliation, and rollback in an authorized development project. REDCap 13.7 remains a compatibility target, not a newly verified live-version claim.
