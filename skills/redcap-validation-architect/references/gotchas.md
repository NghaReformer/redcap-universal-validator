# Gotchas: mistakes to avoid, with the fix

Each line is a mistake an agent fluent in plain REDCap makes with this module. The quoted text is what the module
says; `uv_lint.php` shows it for your tag.

## Contents

- Writing tags
- Conditions
- Meaning (parses, but does not do what was meant)
- Data dictionary CSV

## Writing tags

| Mistake | What the module does | Fix |
| --- | --- | --- |
| Inventing keys (`"after"`, `"min"`, `"max"` on `@UVWINDOW`; `"field"` on `@UVCONFIRM`) | "unknown @UVWINDOW option(s): after, min, max — valid: from, window, unit, ..." | Read the tag's parameter table; lint. `@UVWINDOW` uses `"from"` and `"window":[lo,hi]` |
| Single quotes around JSON keys, trailing comma | configuration error under the field | Double quotes outside; REDCap literals inside use single quotes: `{"when":"[consent]='1'"}` |
| A key written twice, or a key set to `null` | "names \"when\" twice" / "\"when\" must be a string." | Keep one; leave a setting out to mean none |
| `"blockSave":"block"` or `"yes"` | refused | `off`, `confirm` or `hard` (`@UVRANGE`: `softBlock`, `hardBlock`) |
| `"suggestFix":"true"` | refused: true/false must not be quoted | `"suggestFix":true` |
| Bare `@UVASSERT`, `@UVEXISTS`, `@UVCONFIRM`, or bare `@UVWINDOW`/`@UVRANGE`/`@UVDELTA`/`@UVCHOICES`/`@UVJUSTIFY` | refused, with the form it needs | Give the condition, field or JSON |
| `@UVALIDATE=none` | refused: format-only needs a pattern | `@UVALIDATE={"algorithm":"none","pattern":"..."}` |
| `@UVUNIQUE=site` | refused: scope is project, dag or event (record with references on) | `@UVUNIQUE={"with":["site"]}` for a composite key |
| `"also":"field"` as a string on `@UVUNIQUE` | refused | a list: `"also":["field"]` |
| `@UVCHOICES` with both `show` and `hide`, or neither | refused | one of them; a cascade is one tag per branch |
| `@UVRANGE` with soft limits outside the hard ones | refused | keep both soft limits inside the hard range |
| `@UVDELTA` without `max` or `maxPct` | refused | give a limit |
| A typo in a tag name (`@UVVALIDATE`, `@UV_ASSERT`) | ignored by REDCap, no rule | `uv_lint.php` reports unknown `@UV` words; tags are the 13 listed in SKILL.md |
| Tag text inside REDCap's `@IF(...)` | the module does not read `@IF` | put the condition in `when` |
| `@UVREQUIRED=` or `@UVREQUIRED=""` | refused since 2.7.6 (it was read as the bare tag before), and the field is not checked until fixed | `@UVREQUIRED` alone for always, or give the condition |
| A slow regex inside a group, such as `(AB\|ABC)+X` | refused since 2.7.2 as catastrophically backtracking | make the alternatives not overlap, or bound the repeat |

## Conditions

| Mistake | What the module does | Fix |
| --- | --- | --- |
| `datediff()`, `sum()`, `if()`, `round()` | refused: functions are not supported | `@UVWINDOW` for date spans; a calc field checked by `@UVASSERT`/`@UVRANGE`; arithmetic setting for `+ - * /` |
| `&&`, `\|\|`, `!`, `==`, `=<`, `=>` | refused, naming the operator to use | `and`, `or`, `not`, `=`, `<=`, `>=` |
| A date span with `datediff` | refused | `[d2]>=[d1] by day` for an order check, `@UVWINDOW` for a span in days |
| A curly quote or other non-ASCII character pasted from an email | refused, naming the character's code | retype the quotes |
| `weight > 0` (no brackets) | refused: field references are written `[weight]` | `[weight]>0` |
| `[a]='[b]'` (piping) | refused | `[a]=[b]` |
| `[record-name]`, `[event-name]`, other smart variables | refused | not supported; use a field |
| `[visit_arm_1][weight]` with references off | refused | turn on event and instance references (`--refs`) or keep fields in one event |
| `@UVDELTA` `"vs":"previous-event"` (or `first-event`, `previous-instance`) with references off | refused: reads another event or instance | needs event and instance references; otherwise compare with a field (`"vs":"[weight_screening]"`) |
| A checkbox without a code (`[symptoms]='1'`) | refused (dictionary check) | `[symptoms(2)]='1'` |
| Arithmetic with the setting off | "uses arithmetic ... Enable arithmetic in conditions in project settings first." | ask whether the setting is on; lint with `--arith` only if it is |
| Dates written `'01-03-2026'` | the module reads dates only as Y-M-D; another form is refused where the module can see the field is a date (at save time), and otherwise compares as text | always `'2026-03-01'`, whatever the field's display format |
| `.5`, `+5`, `1e5` unquoted | refused | `0.5`, `5` |
| A field compared with itself (`[a]=[a]`) | refused | compare with the other field |
| A condition over two lines, unquoted | refused or cut | quote the whole condition |

## Meaning (parses, but does not do what was meant)

- **A blank passes `@UVASSERT` only in `< > <= >=`.** `[end]>=[start]` holds while either is blank. `=` and `<>`
  read a blank as `''`, so `"assert":"[rpt]='1'"` is violated while `rpt` is still empty: the person sees the
  message before they have answered. When a blank should pass, write `[rpt]<>'0'`, or add `[rpt]=''` with `or`.
  `uv_expect` shows which: test the blank case every time. Add `@UVREQUIRED` to the fields that must exist.
- **A blank makes a `when` inert.** `"when":"[age]<=18"` does nothing while age is blank.
- **Text ignores letter case** in conditions, lookups and uniqueness. Add `"caseSensitive":true` where case matters;
  `"exact":true` on `@UVASSERT` also keeps `007` different from `7`.
- **Numbers compare as numbers** when both sides look numeric, so `'10' > '9'`. Ordering a number against text is
  false both ways.
- **A false `when` never erases the value.** It only skips the rule (unlike REDCap branching). Fields a `return` fills
  are the exception: the rule owns them.
- **Blocking is browser-only.** `"blockSave":"hard"` does not stop the API or the Data Import Tool. See
  `enforcement-and-coverage.md`.
- **Read-only fields never block** (the person cannot fix them); they still show the note.
- **Multi-page surveys.** A rule comparing fields on two survey pages does not block on the page; put them in one
  section.
- **Fields on another form** are read when the page opens, and such a rule never holds the save. On a survey, or for
  a person without rights to that form, the page gives no answer at all (no message, no required mark, no filtered
  choices) unless the project lists the field under "Shared reference fields"; since 2.8.0 this also covers a
  comparison with a fixed value such as `"when":"[hiv]='1'"`. The post-save audit and the scan still check it.
- **A date literal against a datetime field** stands for the whole day (since 2.7.0): `[result_time]<='2026-03-01'`
  accepts 08:30 that day. For midnight write `'2026-03-01 00:00'`.
- **A Missing Data Code in another event or instance** (`UNK`) gives no answer to `< > <= >=` (since 2.8.0); `=` and
  `<>` still read it, so `[baseline_arm_1][max_dose]<>'UNK'` works.
- **`@UVEXISTS` on a common value** (since 2.9.0): with `match`, `where` or `return`, a value that more than 2,000
  records hold (a clinic code, a site) gets "could not check", which never holds the save. Look up something
  close to unique, such as a specimen or screening ID. A Data Import Tool import runs no save hook, so fields a
  `return` fills can go out of date; the Validation scan reports them.
- **Punctuation beside a tag counts** (since 2.7.2): `@UVALIDATE, @READONLY` is a working rule. An old annotation that
  was silently ignored may start checking after an upgrade, so lint existing annotations too.
- **`@UVUNIQUE` on surveys** is off unless `"surveys":true`; it tells a respondent a value is used.
- **`suggestFix` is off by default on purpose**: showing the expected check character tempts staff to force-fit a
  typo. Turn it on only when asked.
- **Patterns are matched against the upper-cased value**, so write them in capitals: `"fc[0-9]{4}"` can never match.
- **Backslashes are doubled inside JSON**: `{"pattern":"FC\\d{4}"}`. A single backslash makes the JSON unreadable (the
  Configure dialog's pattern box takes `FC\d{4}` as typed). Explicit classes like `[0-9]` avoid the problem.
- **Pooled fields: separators that are part of the printed ID go in the pattern and count in `idLengths`**
  (`ST[1-9]-[0-9]{5}[0-9A-Z]` is `[10]` long). Test with the exact text the scanner produces; see
  `worked-examples.md`.
- **Pooled lengths** where one is the sum of others (`[4,5,9]`) are refused: one token could swallow two members.
- **`alternates`** carry their own `pattern`; the rule-level `pattern`, `idLengths`, `idMinLen` and `idMaxLen` must be
  unset. A format-only entry may not accept a value a check-bearing entry accepts.
- **Patterns** must work in JavaScript and PHP: no `\p{L}`, POSIX classes, inline flags, atomic groups,
  possessive quantifiers; nested quantifiers like `(A+)+` are refused as catastrophic. Use explicit classes.
- **REDCap's Required flag only warns**, after the save. A field marked Required = `y` in the dictionary is one the
  team already wants filled, so give it `@UVREQUIRED={"blockSave":"hard"}` (see `dictionary-editing.md`). A hard
  block stops the save before REDCap's own warning can appear, so keeping the flag is harmless. Do not pair the flag
  with `"blockSave":"confirm"` or `off`: the person is then told twice. A field hidden by branching logic is not
  required, so no `when` is needed to repeat the branching.
- **`@UVALIDATE` takes `note`, not `message`.** Every other tag that shows text takes `message`; on `@UVALIDATE` it
  is refused (`unknown @UVALIDATE option(s): message`).
- **The default `strip` removes `-`, `/`, space, `_`, `|` and `\`** before the check character is computed, so a
  separator never changes the check. A `pattern` that spells out a hyphen (`ST[0-9]-[0-9]{5}[0-9A-Z]`) still
  matches the typed value. Prove it with `uv_expect`.
- **`@UVALIDATE` always computes a check character unless told not to.** With no `algorithm` it uses ISO 7064
  Mod 37,36, so `@UVALIDATE={"pattern":"[0-9]+"}` refuses most plain numbers. For a format with no check character
  write `"algorithm":"none"`.
- **The REDCap Mobile App, imports and the API are not checked as values are entered.** Only a save in the browser
  (data entry form or survey) can be held. Values that arrive by Mobile App sync, Data Import Tool or API are not
  held, and the post-save audit may not log them either (it did not run for a Data Import Tool import on REDCap
  17.0.6; see `references/module/scan-and-audit.md`). A Validation scan finds them. When the team uses these
  routes, say so in the hand-over and recommend a scan after each sync or import.
- **`@UVUNIQUE` never compares a record with itself.** Two fields of one record holding the same number pass it,
  even with `also`. Within one record use `@UVASSERT` (`[id_2]<>[id_1]` with `"when":"[id_2]<>''"`).
- **A time compared without its date fails across midnight.** "Result time after test time" with no result date
  refuses a run started at 23:30 and read at 00:36. Compare times only under `"when":"[res_date]=[test_date]"`, or,
  with no second date, make it `confirm`.
- **Anchor a date on the event just before it**, not on the first date of the study. Sample 2 is counted from sample 1,
  receipt from collection, result from receipt. A window counted from consent refuses a late second sample that the
  protocol allows.
- **IDs are upper-cased before they are matched**, so a pattern cannot refuse lower-case letters.
- **Same-kind tags on one field must have conditions that can never both be true.** Two `@UVASSERT`s with
  `"when":"[a]='1'"` and `"when":"[b]='1'"` are a conflict when both hold: the field shows a validation conflict,
  checks nothing and never blocks. Lint passes. Write one tag with a combined condition, or `when`s on the same
  field with different values.
- **`@UVWRITEONCE`, `@UVJUSTIFY`, `@UVCOUNTER` once per field**, even two identical copies are refused.
- **Only four tags exist in the Configure dialog** (`@UVALIDATE`, `@UVASSERT`, `@UVREQUIRED`, `@UVUNIQUE`). The other
  nine are action tags only.
- **`@UVCOUNTER` changes pause it.** Changing `each`, `scope`, `with`, `key`, `distinct` or `caseSensitive` after it
  has given numbers pauses it (no new numbers) until they are put back; to count another way, number a new field.
  Plan these before go-live.

## Data dictionary CSV

- In a CSV cell, every `"` inside the annotation is doubled and the cell is wrapped in quotes:
  `"@UVALIDATE={""algorithm"":""3736""}"`. Use a CSV library, never hand-built strings.
- Keep other action tags in the cell (`@HIDDEN`, `@READONLY`, `@DEFAULT`). Separate tags with a space or a new line.
- Change only the Field Annotation column of existing rows. See `dictionary-editing.md`.
