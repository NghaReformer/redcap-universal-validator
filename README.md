# Universal REDCap Validation Toolkit — thirteen action tags that check data as it is entered (REDCap external module)

The toolkit adds thirteen action tags to REDCap forms and surveys. They check
IDs and formats, conditions across fields, dates, numbers and growth
references. They look a value up in other records or another project, lock a
value after its first save, accept a value that breaks a rule once a reason is
written, number the records that meet a condition, and compare a value typed
twice. Tags combine on one field, and a rule that finds a problem shows a message, asks before saving, or
holds the save.

**Start here: the [action tag examples guide](docs/action_tag_validation_examples.md).**
It is the main reference for how the module works. Each tag has its own
section that goes from the simplest form to the most complete, with the
meaning of every setting, the message the person entering data sees, the forms
the module refuses and why, recipes, and the limits. Every example in the
guide is parsed by the test suite, so an example that stops matching the
module fails the build.

| Document | What it holds |
|---|---|
| [Action tag examples guide](docs/action_tag_validation_examples.md) | Every tag, setting and message, with worked examples (start here) |
| [Documentation site](https://nghareformer.github.io/redcap-universal-validator/) | One short page per action tag |
| [Install and configure](docs/INSTALL.md) | Installing the module, project and system settings, and "Version numbers" |
| [Event and instance references](docs/EVENT-INSTANCE-REFERENCES.md) | Opt-in event and repeat validation: qualified references, matching, collections, dates, record-local uniqueness, activation and rollback |
| [Agent skill](skills/redcap-validation-architect/SKILL.md) | `redcap-validation-architect`, a skill that teaches coding agents (Claude Code, Codex, Gemini CLI, Antigravity) to write and test these tags ([below](#use-with-ai-coding-agents)) |
| [Changelog](CHANGELOG.md) | Features, migration notes and verification limits of each release |

**Version:** the first version heading of the changelog, below any
"Unreleased" section, is the current build. A release is tagged `vX.Y.Z` and
installs as the folder `universal_validator_vX.Y.Z`. Up to 2.4.x the module was
called Universal Field Validator; the folder name and the `@UV` tags did not
change with the new name.

| Tag | What it does | Examples |
|---|---|---|
| [`@UVALIDATE`](#three-ways-to-configure-pick-per-rule--they-mix-freely) | Checks an ID's check character (ISO 7064, Damm, Verhoeff, Luhn, GS1, ABA, MRZ, ISBN-10) and/or its format pattern, one ID per field or several; a [Scan button](#camera-scanning--qr-codes-and-barcodes-into-uvalidate-fields) reads QR codes and barcodes into the field with the camera | [guide](docs/action_tag_validation_examples.md#uvalidate--check-characters-and-format) |
| [`@UVASSERT`](#cross-field-constraints--the-uvassert-tag) | Checks that a condition across fields holds (end date on or after start date, dose at most the maximum) | [guide](docs/action_tag_validation_examples.md#uvassert--cross-field-constraints) |
| [`@UVREQUIRED`](#conditional-required--the-uvrequired-tag) | Requires the field, optionally only while a condition holds | [guide](docs/action_tag_validation_examples.md#uvrequired--conditional-required) |
| [`@UVUNIQUE`](#no-duplicates-across-records--the-uvunique-tag) | Checks that no other record holds the value | [guide](docs/action_tag_validation_examples.md#uvunique--no-duplicates-across-records) |
| [`@UVCHOICES`](#dynamic-choice-filtering--the-uvchoices-tag) | Decides which options a radio, dropdown or checkbox field offers while a condition holds | [guide](docs/action_tag_validation_examples.md#uvchoices--dynamic-choice-filtering) |
| [`@UVWINDOW`](#dates-within-a-window--the-uvwindow-tag) | Checks that a date falls in a window counted from another date, today or a fixed date, or in a calendar period, or is not in the future or the past | [guide](docs/action_tag_validation_examples.md#uvwindow--dates-within-a-window) |
| [`@UVEXISTS`](#values-that-must-already-exist--the-uvexists-tag) | Checks that the value is already saved: a record ID, a value of another field, or one in another project | [guide](docs/action_tag_validation_examples.md#uvexists--values-that-must-already-exist) |
| [`@UVRANGE`](#numbers-within-plausible-limits--the-uvrange-tag) | Checks that a number lies within usual and plausible limits, or that its z-score against a growth reference does | [guide](docs/action_tag_validation_examples.md#uvrange--numbers-within-plausible-limits) |
| [`@UVDELTA`](#how-far-a-number-may-change--the-uvdelta-tag) | Checks that a number has not moved more than a limit from an earlier value | [guide](docs/action_tag_validation_examples.md#uvdelta--how-far-a-number-may-change) |
| [`@UVWRITEONCE`](#values-entered-once--the-uvwriteonce-tag) | Locks a value after its first save; members of named user roles may still change it | [guide](docs/action_tag_validation_examples.md#uvwriteonce--values-entered-once) |
| [`@UVJUSTIFY`](#values-saved-with-a-reason--the-uvjustify-tag) | Lets a value that breaks a rule be saved once a second field holds the reason; the audit and the scan report it apart | [guide](docs/action_tag_validation_examples.md#uvjustify--values-saved-with-a-reason) |
| [`@UVCOUNTER`](#numbering-the-people-who-qualify--the-uvcounter-tag) | Numbers the records that meet a condition, for consecutive enrolment or systematic sampling | [guide](docs/action_tag_validation_examples.md#uvcounter--numbering-the-people-who-qualify) |
| [`@UVCONFIRM`](#values-typed-twice--the-uvconfirm-tag) | Compares a value typed twice, with the first entry hidden while the second is typed | [guide](docs/action_tag_validation_examples.md#uvconfirm--values-typed-twice) |

Conditions (a `when`, an `@UVASSERT` test, a `@UVCOUNTER` `when` and an
`@UVEXISTS` `where`) may add, subtract, multiply and divide, and use `abs()`,
once the project turns on *Enable arithmetic in conditions*
([below](#arithmetic-in-conditions--opt-in)). The arithmetic is exact, with no
rounding.

Rules are action tags, written in the Online Designer or in the data
dictionary CSV. `@UVALIDATE`, `@UVASSERT`, `@UVREQUIRED` and `@UVUNIQUE` can
also be set up in the module's Configure dialog; the other nine tags are
action tags only. The browser holds a save; it cannot stop a Data Import Tool
import or an API write. After a save an audit on the server checks the saved
form again and writes each value that breaks a rule to the module log, and the
optional Validation scan checks every saved record, including values that came
by import or the API. Nothing is sent outside the REDCap server, and no
JavaScript Injector or pasted code is needed.

## What it does

**ID checks (`@UVALIDATE`).** Participant and specimen IDs minted with ISO
7064, Damm, Verhoeff or Luhn check characters: recomputing the check catches
the typos and mis-scans a pattern cannot see, such as a `3` typed as an `8`.
Any other value with a fixed shape (study codes, lab numbers, device serials,
legacy IDs) takes a pattern. In stock REDCap a custom regex validation type has
to be added server-wide by an administrator; here a project designer sets a
pattern per rule, and typists get "what's still missing" guidance instead of a
bare error. IDs minted by the companion QR/ID generator validate identically
here, in Excel, and in the browser (same verified engine).

- **Single-value fields** — recomputes the check character and/or tests the
  format, with a green "verified" or red "typo?" message under the field. Format
  errors and check-character errors are reported separately, so the person knows
  which kind of mistake they made and where. A "should end in X" hint naming
  the expected check character is available per rule (`suggestFix`) but **OFF
  by default** — a visible expected character can entice staff to force-fit a
  mistyped ID instead of re-scanning it.
- **Several ID formats in one field** — a rule may declare a list of
  `alternates`, each with its own pattern and its own check algorithm (or
  `none`). A value, or a token inside a pooled box, is valid if any one of them
  accepts it — so a shipment holding IDs from four studies, three of which carry
  a check character and one of which does not, validates in a single field
  without giving up the check character on the three that have one.
- **Pooled fields** — splits a box holding several IDs (space/comma-separated, or
  jammed together with no separator) into individual IDs at the boundaries where
  the check character verifies, then shows one chip per member with warnings for
  leftover junk, duplicates, and wrong pool size.
- **Camera scanning**: a Scan button after the box reads a QR code, Data
  Matrix code or barcode with the camera of the phone or computer in use. On a
  single-value field one code replaces the value; on a pooled field every code
  in view is added, a rack of tubes at a time. Typing and hand-held scanners
  work as before, and the pictures never leave the device
  ([Camera scanning](#camera-scanning--qr-codes-and-barcodes-into-uvalidate-fields)).

**The other twelve tags.**

- **Cross-field, required and choice rules** — `@UVASSERT` holds a condition
  across fields, `@UVREQUIRED` makes a field required while a condition holds,
  and `@UVCHOICES` shows or hides options of a choice field from the values of
  other fields ([`@UVASSERT`](#cross-field-constraints--the-uvassert-tag),
  [`@UVREQUIRED`](#conditional-required--the-uvrequired-tag),
  [`@UVCHOICES`](#dynamic-choice-filtering--the-uvchoices-tag)).
- **Lookups across records** — `@UVUNIQUE` checks that no other record holds
  the value and `@UVEXISTS` that one does, in this project or, once that project
  agrees, in another project on the same server
  ([`@UVUNIQUE`](#no-duplicates-across-records--the-uvunique-tag),
  [`@UVEXISTS`](#values-that-must-already-exist--the-uvexists-tag)). The
  module's own value index answers a lookup from a few rows instead of every
  saved value, so a lookup costs about the same at 400,000 records as at 1,000
  ([the value index](#lookups-on-large-projects-the-value-index)).
- **Dates, numbers and growth references** — `@UVWINDOW` checks a date against
  a window or a calendar period, `@UVRANGE` a number against usual and
  plausible limits or a growth reference (the WHO tables ship with the module),
  and `@UVDELTA` how far a number moved from an earlier value
  ([`@UVWINDOW`](#dates-within-a-window--the-uvwindow-tag),
  [`@UVRANGE`](#numbers-within-plausible-limits--the-uvrange-tag),
  [`@UVDELTA`](#how-far-a-number-may-change--the-uvdelta-tag)).
- **Data stewardship** — `@UVWRITEONCE` locks a value after its first save,
  `@UVJUSTIFY` lets a value that breaks a rule be saved with a written reason,
  `@UVCOUNTER` numbers the records that meet a condition, and `@UVCONFIRM`
  holds the save until a value typed twice matches
  ([`@UVWRITEONCE`](#values-entered-once--the-uvwriteonce-tag),
  [`@UVJUSTIFY`](#values-saved-with-a-reason--the-uvjustify-tag),
  [`@UVCOUNTER`](#numbering-the-people-who-qualify--the-uvcounter-tag),
  [`@UVCONFIRM`](#values-typed-twice--the-uvconfirm-tag)).
- **The Validation scan** — a project page that runs every rule over every
  saved record, whatever wrote it, and lists each violation, with a CSV export.
  It is off until an administrator and the project turn it on
  ([The Validation scan](#the-validation-scan--checking-data-that-is-already-saved)).
- **Messages in several languages** — under Multi-Language Management a
  `message` may be a map of language id to text, and the page shows the
  language on screen
  ([Messages in several languages](docs/action_tag_validation_examples.md#messages-in-several-languages)).
- **Two opt-in project settings** — arithmetic in conditions
  ([below](#arithmetic-in-conditions--opt-in)) and event and instance
  references ([Event and instance references](docs/EVENT-INSTANCE-REFERENCES.md))
  are off until the project turns them on.

**Across the tags.**

- **Configurable enforcement per rule** — *informational* (message only),
  *advisory* (warn and confirm before saving), or *compulsory* (block the
  **browser** form/survey save until fixed), set with `blockSave`. `@UVRANGE`
  sets it per level of limits, and `@UVWRITEONCE`, `@UVJUSTIFY` and
  `@UVCOUNTER` take no `blockSave`. *Compulsory* blocks human form
  saves in the browser; it cannot stop an API or data-import write (see the
  safety net below), and it never traps a read-only field the user cannot fix.
- **Server-side safety net** — a `redcap_save_record` hook checks every rule of
  every tag on the saved form again on the server, with the rule semantics the
  page uses, and logs each value that breaks one to the module log. It also
  writes what the module itself owns: the values a `@UVRANGE` or `@UVEXISTS`
  rule returns, and a `@UVCOUNTER` number. It runs *after* REDCap's write, so
  for the checks it is detection and audit, not a hard reject; the client
  *Compulsory* block is the primary control for human form entry.
  **Coverage caveat:** whether this hook fires for **Data Import Tool** and
  **API** writes depends on your REDCap version and how those imports are
  performed — do not assume import/API writes are audited until you have verified
  it on your own instance (the step is in [`docs/TESTING.md`](docs/TESTING.md)).
  A rule the server cannot evaluate leaves a `uvalidate-unconfigurable` entry
  and a hook failure leaves a `uvalidate-audit-error` entry, so neither can pass
  silently. So does a save of a record REDCap returns no data for, not even its
  record ID (reason `record-unseen`): the audit then checks nothing rather than
  read every field as blank. Each problem is logged once. A save of a value the log already
  reports for that record and field writes no new entry (see the user guide,
  Part 7). Raw identifiers are not stored in the log by default — a keyed,
  project-scoped hash is (HMAC-SHA-256 with a module-held secret), configurable
  per project down to logging nothing. When the `log-values` setting cannot be
  read, or holds a value this version does not know, the log uses the strict
  mode (`none`): the record ID as its keyed hash and no value. In the `none`
  and `off` modes the log's own record column follows the mode too: the module
  writes the record's hash there, or `[withheld]` where an entry has no hash,
  so that REDCap does not fill the column with the record being viewed. A page
  hook that fails leaves a `uvalidate-page-error` entry and a notice on the
  data-entry form; the form opens without the module's checks and the audit
  after the save still runs. A keyed hash is
  pseudonymization, not anonymity: treat the module log as identifying data in
  access and retention policies. The audit trims a value the way the browser
  does and checks values with characters outside printable ASCII too. In a
  format pattern `\d`, `\w`, `\s` and `\b` mean on the server what they mean in
  the browser: ASCII digits and word characters, and JavaScript's white space.
  A full-width or Arabic-Indic digit does not match `\d` on either side. Where
  JavaScript and PCRE regex still read a value differently (for example "."
  against a carriage return), the value is reported in a
  `uvalidate-unconfigurable` entry for a manual check, never passed as valid.
- **Save-time settings validation** — an invalid rule (unknown algorithm,
  catastrophic or non-compiling regex, unsafe pooled lengths, unsupported field
  types) is rejected when the Configure dialog is saved, with a message naming
  the rule, instead of surfacing later on a data-entry form. A malformed action
  tag shows its error under the field.
- **Accessible by construction** — validation messages are polite live regions
  tied to their inputs with `aria-describedby`/`aria-invalid`, save-block
  dialogs name fields by their visible label, and every state pairs color with
  a text mark. Screen-reader behavior still needs the manual pass in
  [`docs/TESTING.md`](docs/TESTING.md) before a release is called accessible.

## Three ways to configure (pick per rule — they mix freely)

One rule = one kind of validation, applied to any number of fields. Four tags
can be set up in all three channels: `@UVALIDATE` (the dialog's *Single value*
and *Pooled*), `@UVASSERT` (*Constraint*), `@UVREQUIRED` (*Required*) and
`@UVUNIQUE` (*Unique*); the dialog's "What this rule checks" selector picks the
kind. The other nine tags (`@UVCHOICES`, `@UVWINDOW`, `@UVEXISTS`, `@UVRANGE`,
`@UVDELTA`, `@UVWRITEONCE`, `@UVJUSTIFY`, `@UVCOUNTER`, `@UVCONFIRM`) are action tags only:

1. **The settings dialog** — pick fields with the field picker (click its `+` to
   add more fields to the same rule) and choose the method and enforcement.
2. **Fast entry** — type field names into the rule's fast-entry box, separated by
   commas or spaces. Unknown names show a configuration error instead of failing
   silently.
3. **Action tags** — `@UVALIDATE` and the eleven other tags, written where you
   already design fields: the Action Tags box in the Online Designer, or the
   `field_annotation` column of the data dictionary CSV. Tagging 50 fields is
   one spreadsheet column and one upload. The `@UVALIDATE` forms:

   ```text
   @UVALIDATE                                            default check (ISO 7064 Mod 37,36)
   @UVALIDATE=verhoeff                                   pick the algorithm
   @UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","blockSave":"hard"}
   @UVALIDATE={"type":"pooled","expectedIds":3}          pooled field, warn unless 3 IDs
   ```

   **Several ID formats in one field.** Give the rule a list of `alternates`
   instead of one `pattern`/`algorithm`; a value is valid if any entry accepts
   it. Each entry carries its own `pattern` and `algorithm`, and a pooled rule
   also needs `lengths` on every entry so the parser knows where one member
   ends and the next begins:

   ```text
   @UVALIDATE={"type":"pooled","strip":"-","blockSave":"hard","alternates":[
     {"label":"GHIT",      "pattern":"FC[1-9]-[0-9]{4}",        "algorithm":"none","lengths":[8]},
     {"label":"START4KIDS","pattern":"SK[1-9]-[0-9]{4}[0-9A-Z]","algorithm":"3736","lengths":[9]},
     {"label":"DARETB",    "pattern":"DT[1-9]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]},
     {"label":"SCREENTB",  "pattern":"ST[1-9]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]}]}
   ```

   Entry keys: `pattern` (required), `algorithm`, `source`, `strip`, `lengths`,
   `label`. Anything not given falls back to the rule-level value. The `label`
   names the family in messages and on the chips. Up to 8 entries and 32
   format/length combinations per rule; when `alternates` is used the
   rule-level `pattern`, `idLengths`, `idMinLen` and `idMaxLen` must be left
   unset, because each entry carries its own.

   Check-bearing entries own their shape. A value that matches the pattern of
   any check-bearing entry must pass that entry's check character; a
   format-only entry (`"algorithm":"none"`) is tried only when no check-bearing
   pattern matches, whatever the declaration order. A format-only entry may
   share a length with a check-bearing one as long as their patterns cannot
   match the same value, as with `C`-`Z` codes that carry a check character
   beside legacy `A`/`B` codes that do not, all six long.

   Some combinations are refused when the rule is saved rather than guessed at
   later: lengths where one is the sum of two or more others (one token could
   then swallow several real members and still verify), a format-only pattern
   that accepts a value a check-bearing pattern also accepts, and entries that
   disagree about which characters survive cleaning. The overlap refusal is
   needed even with shape ownership: a mis-scan that breaks the check-bearing
   shape (an `O` for a `0`, a dropped digit) would otherwise land in the
   overlapping format-only shape and pass on format. The overlap test is exact
   for ordinary patterns (classes, groups, alternation, quantifiers); a
   backreference, or lookaround it cannot settle, makes the rule refused rather
   than assumed safe. In a pooled field it compares only entries that share a
   declared length, since the parser never tries an entry at another length.
   Length separation does not stop an inserted or dropped character from
   turning a check-bearing ID into a valid-looking ID of a format-only family of
   the neighbouring length. Each message names the entry and the fix.

   **Patterns must be portable.** They run as JavaScript in the browser and as
   PCRE on the server, so syntax the two engines read differently is refused
   when the rule is saved: `\pL` and `\p{L}`, `\K \G \h \v \R \N \X \C \Q...\E
   \g \z`, POSIX classes such as `[[:digit:]]`, inline flags `(?i)` `(?x)`,
   comments `(?#...)`, atomic groups `(?>...)` and an empty class `[]`.
   Explicit classes, `(?:...)`, lookahead, lookbehind and `(?<name>...)` all
   work.

   JSON keys: `type`, `algorithm`, `source`, `pattern`, `alternates`, `strip`,
   `keepChars`, `idLengths`, `idMinLen`, `idMaxLen`, `expectedIds`, `blockSave`,
   `when`, `suggestFix`, `note`, `caseSensitive`. A malformed tag shows a configuration error under
   that field — never a silent no-op. So does a key written twice in the JSON,
   on every tag, since only the last one would be read. A setting written as `null` is
   refused too, on every tag, with the message of its type; leave it out to mean none.
   (`"scan"` and `"enter"` in `@UVALIDATE` give a warning instead, as any wrong value of
   theirs does.) Fields with identical tags are grouped into
   one rule automatically, and one field may carry SEVERAL tags when each has
   a different `when` condition (branched validation — see below).

   **Algorithm shorthands.** So you need not spell out the full internal name,
   the `algorithm` value accepts case-insensitive shorthands (e.g.
   `@UVALIDATE=3736` = ISO 7064 Mod 37,36). They also work inside the JSON form
   (`{"algorithm":"9710", ...}`).

   | Shorthands | Resolves to |
   |---|---|
   | `3736`, `37,36`, `37_36`, `37-36`, `mod37_36`, `mod3736` | `iso7064_mod37_36` (default) |
   | `1110`, `11,10`, `11_10`, `11-10`, `mod11_10`, `mod1110` | `iso7064_mod11_10` |
   | `9710`, `97,10`, `97_10`, `97-10`, `mod97_10`, `mod9710` | `iso7064_mod97_10` |
   | `112`, `11,2`, `11_2`, `11-2`, `mod11_2`, `mod112` | `iso7064_mod11_2` |
   | `372`, `37,2`, `37_2`, `37-2`, `mod37_2`, `mod372` | `iso7064_mod37_2` |
   | `letters1`, `letter1` / `letters2`, `letter2` | `iso7064_letters1` / `iso7064_letters2` |
   | `mod10` | `luhn` |
   | `gs1`, `gtin`, `ean`, `upc` | `gs1_mod10` (GS1/GTIN/EAN/UPC Mod-10) |
   | `aba`, `routing` | `aba_mod10` (US ABA routing Mod-10) |
   | `mrz`, `icao` | `mrz_mod10` (ICAO 9303 MRZ Mod-10) |
   | `isbn`, `mod11w`, `weighted11` | `weighted_mod11` (ISBN-10 weighted Mod-11) |
   | `regex`, `format` | `none` (format/regex only — pair with a `pattern`) |

   The full names still work everywhere; shorthands are resolved when the module
   builds its config, so the browser and the server-side audit both see the
   canonical name. The single source of truth is `ALGORITHM_SYNONYMS` in
   [`php/AnnotationRules.php`](php/AnnotationRules.php).

## Conditional validation — the optional `when` key

A rule of any tag but `@UVWRITEONCE`, `@UVJUSTIFY` and `@UVCOUNTER`, in any of
the configuration channels its tag has, may carry a condition; the rule
validates only while the condition is true (a `@UVCOUNTER` `when` says who is
counted, in the same language):

```text
@UVALIDATE={"algorithm":"verhoeff","when":"[specimen_type]='2'"}
@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","when":"[consent(1)]='1' and [site]<>'9'"}
```

The Configure dialog offers the same thing as an **"Only validate when"** box
on each rule (fast-entry fields share the rule's box). Fields whose tags differ
only in `when` become separate rules; identical tags still group.

The condition language is a **REDCap-style subset — not byte-for-byte REDCap
logic**:

| Supported | Rejected when the rule is saved |
|---|---|
| `[field]` and `[checkbox(code)]` references | functions (`datediff(...)`, …) |
| `'text'` / `"text"` / number literals | smart variables (`[record-name]`, …) |
| `=` `<>` `!=` `>` `<` `>=` `<=` | `[event][field]` prefixes, unless extended references are on |
| `and` / `or` / `not` in any letter case, parentheses | `&&`, `\|\|` and `!` (write `and`, `or`, `not`), and `==` (write `=`) |
| dates as `'2026-03-01'`, times as `'08:30'`, numbers with a decimal point | a date, time or number written another way (`'01-01-2000'`, `'12,5'`), a date not in the calendar (`'2024-02-31'`), `<` `>` `<=` `>=` between a number field and text (`[n]>='abc'`), and two compared fields of different kinds (a date and a number, a date and a time alone) |
| two dates, with a time or without, at the part both hold (a date and a datetime by the day), or by the unit you name: `[a]>=[b] by day`, with `year`, `month`, `day`, `hour`, `minute` or `second` | a unit one side does not hold (`by hour` on a date), and `by` after text, a number or arithmetic |
| unquoted numbers with digits, an optional leading minus and an optional decimal part (`-5`, `0.5`) | `.5`, `5.`, `+5` and `1e5` unquoted |
| | a field compared with itself (`[a]=[a]`), whose answer never depends on the value |
| `+` `-` `*` `/` and `abs()`, when the project turns arithmetic on ([below](#arithmetic-in-conditions--opt-in)) | arithmetic while that setting is off |
| | piping: a field reference inside quotes, such as `[a]='[b]'`; write `[a]=[b]` to compare with that field |
| | a module tag inside REDCap's `@IF(...)`: the module does not read `@IF`, so put the condition in `when` |

A text value cannot hold its own quote mark; use the other kind (`"it's"`).

One condition may mix `and`, `or` and `not`. `not` binds tightest, then `and`,
then `or`, as in REDCap; parentheses change the grouping. An unquoted
`@UVASSERT` or `@UVREQUIRED` condition is read whole, up to the end of the line or the next action tag.
Text after it on that line is a note only when it is plain words; anything else (`* 2`, `x 2`,
`times 2`, `, [a] >= 0`, `if [c] = 1`) is a configuration error, not a rule cut short. In a project
with arithmetic on, `@UVASSERT=[a] <= [b] * 2` is read whole. The condition ends with its line: a
next line that starts with `and`, `or`, `not` or a comparison is refused, and so, with arithmetic on, is
one that starts with `+`, `*`, `/` or a `-` before a number, `[` or `(`. Quote a condition that runs
over two lines, and begin a note on the next line with a word.

Semantics worth knowing before relying on it:

- **Comparisons are numeric when both sides look numeric** (`[age]>'9'` with
  age `10` is true, not a lexicographic accident), and string comparison when
  neither side does. **Text ignores letter case by default** (2.1.0-rc.1):
  `[status]='active'` is true for `Active` and `ACTIVE`, in a `when`, in a
  branch selector and in an `@UVASSERT` test alike. Add `"caseSensitive":true`
  to any tag's JSON (or tick "compare text case-sensitively" in the Configure
  dialog) when case carries meaning; the flag covers every condition of that
  rule. Only the letters A-Z are folded, so accented letters keep their case
  (`É` still differs from `é`): the browser and the server lowercase other
  letters differently, and both must reach the same verdict. When the two sides are in
  **different domains** — one numeric, one not, both non-empty — `=` and `<>`
  still answer by string identity, but `<` `>` `<=` `>=` are false whichever way
  round you ask: ordering across domains produced cycles (`'2' <= '10'`,
  `'10' <= '1e1'` and `'2' > '1e1'` were all true at once). An **empty** side is
  different again: empty is absence, so an ordered comparison against it has no
  answer, and what that means depends on which question is being asked. In an
  `@UVASSERT` test a value nobody has entered cannot violate a constraint, so
  the comparison passes: `[end]>=[start]` and `[start]<=[end]` both hold while
  `start` is blank, and so does `not([end]<[start])`. In a `when` gate or a
  branch selector it means the module cannot tell whether the rule applies, so
  the rule stays inert: `when:"[age]<=18"` does not fire on a record whose age
  is blank. In a comparison without arithmetic `=` and `<>` are unaffected
  either way — `[field]<>''` is still how you ask whether a field has been
  filled in. With arithmetic on a side, a blank item gives no answer to all six
  operators. A missing or empty field reads as `''`; a checkbox reference reads
  `'1'`/`'0'`. A field marked with a Missing Data Code has no answer to `<`,
  `>`, `<=` and `>=`, as a blank field has none; `=` and `<>` read the code as
  written, so `[visit_date]<>'UNK'` works.
- **Referenced fields on the same instrument react live**: pick the right
  dropdown option and the gated field's verdict appears or clears immediately —
  including a *Compulsory* save block. A calc field updates without DOM events,
  so a calc ref refreshes at the next event on any watched field — the manual
  check for this is in [`docs/TESTING.md`](docs/TESTING.md).
- **Fields on other instruments** are resolved on the server against the record's
  saved values, since such a field cannot change while this page is open. What
  the page then receives depends on who opens it and on the comparison. For a
  person who may open the other form (read only counts):
  - Against a **literal** (`[baseline_eligible]='1'`) there is no live side, so
    the whole comparison is settled here and sent as a `true`/`false`, correct
    as of page load. Nothing on this page can change it.
  - Against a field **on this instrument** (`[end_date]>=[start_date]`) the
    comparison is kept **live** (1.6.0): the off-page value is baked in and the
    browser re-checks as you type.
  - Between two fields of **other forms or events** it is settled here, as against
    a literal.

  For a person who may **not** open the other form, and for a survey respondent,
  the rule is **deferred**: the page gives no verdict and holds no save, staff
  read that the rule is checked after the save, and the check after the save does
  check it. That holds for every tag with a `when` and for every kind of
  comparison, the literal included, because whether `[hiv]='1'` holds says what
  the form answers. Up to 2.7.6 the `true`/`false` of a comparison with a literal
  went to everyone who opened the page.

  A project that wants such a rule to act for everybody lists the field under
  **Shared reference fields** in the project settings. A data-entry form is then
  sent the field's value, whoever opens it. A survey page is told only whether
  the condition holds, never the value, so a comparison with what the respondent
  types stays deferred there. Fields of the survey itself, on its other pages,
  need no listing. The module log names the survey rules that stay silent for
  this reason (`uvalidate-unconfigurable`, one line a rule).

  So the page carries field names, your own literals, booleans, and values the
  person has the right to read or the project shares. A brand-new record
  has no saved values yet, so such refs resolve as `''`.

  REDCap refuses the form of a record in another Data Access Group to a person
  in a group, and the page it shows in its place carries nothing of the module.
  Up to 2.6.2 the source of that page held the values and the outcomes above,
  read from that record.
- **On a survey shown one section per page**, a field answered on another page
  is off-page in the same way: REDCap renders only the current page's fields, so
  a comparison over that field is settled on the server from the saved response
  when the page is drawn. A comparison that mixes it with a field of the current
  page is deferred, as any off-page value on a survey is. Either way the rule
  does not hold the save on the survey page, whatever its `blockSave` says: a
  `"when"` over page 1 shows the message on page 2 without a block, and
  `[email]=[email_confirm]` with the addresses on two pages is not checked until
  the page is saved. A survey save logs, once for each rule, a `uvalidate-unconfigurable`
  entry naming the rule and the other page's field. Put the fields in one section
  to check and block on the page. When the page being shown cannot be told, no
  rule with a condition is checked on it.
- **A reference the module cannot resolve is refused, not guessed** (1.6.0).
  Until then an unreadable reference looked exactly like a genuine blank, and the
  rule was checked against a `''` that had never been read. Three cases are now
  detected positively:
  - **A different repeating instrument.** Instance 3 of form A has no defined
    counterpart in form B, so a reference across two independently repeating
    instruments is treated as a configuration problem: the rule stops checking
    and says why. Everything else still resolves — a repeating form reading a
    non-repeating one, the event's base row, two fields in the same repeating
    instrument, and repeating **events**.
  - **A different event.** Where the module can read the project's
    instrument-event mapping, a reference to a field on a form that is not
    designated for the event being saved is refused the same way. Where that
    mapping cannot be established (a classic project, or a REDCap build that does
    not expose it), the reference still reads as empty — keep both fields in the
    same event.
  - **A read that failed.** A `getData` error or a malformed result defers the
    rule instead of treating the missing value as blank.

  In each case the browser shows no verdict and never blocks, and the reason
  names the field and the fix. For `@UVASSERT` the server reports it too: a
  `uvalidate-unconfigurable` module-log entry after a save, and a *Rule problems*
  line on the Validation scan page.
- **A false condition skips the rule — it never erases the value.** That is
  the deliberate difference from REDCap's own field branching, which erases
  hidden fields on save. Combine `when` with normal field branching if you
  also want erasure. The fields a `@UVRANGE` or `@UVEXISTS` rule fills with
  `return` are the exception: the rule owns them, and a false `when` empties
  them.
- **The server-side audit honors the same condition** against the record's
  saved values, so browser and audit skip (or check) a rule consistently.
- Caps: 500 characters, 20 field references (a field named twice counts
  twice), 10 nesting levels. References are
  checked against the data dictionary at save time — unknown fields, missing
  or wrong checkbox codes, and refs to file/descriptive fields are
  configuration errors, not silent surprises.

The dialect is specified normatively in [`php/Logic.php`](php/Logic.php); the
browser twin lives in `js/engine.js`, and `tests/when_fixture.json` locks the
two together (see Verification below).

### Arithmetic in conditions — opt-in

Turn on "Enable arithmetic in conditions" in the module's project settings
(`enable-condition-arithmetic`) and a `when`, an `@UVASSERT` test, a
`@UVCOUNTER` `when` and an `@UVEXISTS` `where` may work a value out:

```text
@UVASSERT={"assert":"[total] = [part_a] + [part_b] + [part_c]","message":"The total is not the sum of the parts"}
@UVASSERT={"assert":"[dose_mg] <= [weight_kg] * 15","blockSave":"hard"}
@UVASSERT="abs([sbp_1] - [sbp_2]) <= 10"
@UVREQUIRED={"when":"[systolic] - [diastolic] < 20"}
```

- `+` `-` `*` `/` with the usual precedence, left to right; a minus before a
  value or a bracket; brackets inside a side (`([a] + [b]) * 2 > [c]`); and
  `abs()`. No other function: `mod()`, `round()`, `sum()` and exponents are
  refused, and a date function (`datediff(...)`) is refused with a pointer to
  `@UVWINDOW`, which checks one date against another.
- Write numbers inside arithmetic without quotes: `[a] + '5'` is refused. The
  side compared with arithmetic may be a number, quoted or not, or a field;
  text is refused, `''` too, so `[a] + [b] <> ''` cannot ask whether the items
  are filled in. Ask that of each field: `[a] <> '' and [b] <> ''`.
- The fields must hold numbers: a Text field validated as a number or an
  integer (a `*_comma_decimal` field reads `12,5` as 12.5), a calc, a slider, a
  yes/no or true/false field, a checkbox option (`[cb(2)]`, 1 when ticked and
  0 when not), or a radio or dropdown field whose codes are all numbers. A
  checkbox option is never blank: an unticked box is 0, so a sum of options is
  judged as soon as the form opens. In an extended rule, a binding with
  `elapsedFrom` and `unit` is the time between two dates as a number, and a
  binding with an `aggregate` (`sum`, `average`, `count` and the others) is one
  number; both take arithmetic. A set of entries such as
  `[dose][any-instance]` is refused, so put it in a binding with an aggregate.
  Anything else, a date field included, is a configuration error when the
  rule is saved.
- The arithmetic is exact, with no rounding, so `[a] + 0.2 = 0.3` holds for
  `0.1`, and `[a] / 3 * 3 = [a]` for any `[a]` within the digit limit. Numbers
  keep every digit up to 4,096; a value or a result longer than that is not
  worked out (see below). A REDCap calc is worked out in floating point when
  the form is saved, so a calc that does not round its result can hold
  `0.30000000000000004` for `0.1 + 0.2`. Compare such a calc within a
  tolerance, `abs([calc_total] - ([a] + [b])) < 0.000001`, or round it in the
  calc itself.
- A blank item, a Missing Data Code, a checkbox marked with a Missing Data
  Code, a value that is not a number, or a division by zero gives no answer,
  for every operator. An `@UVASSERT` test
  with no answer passes, so a sum check passes while an item is blank:
  `[total] = [a] + [b]` holds while `[b]` is empty, whatever `[total]` says.
  Mark each item `@UVREQUIRED` when the check must wait for every item. A
  `when` with no answer keeps its rule off. A divisor written as zero (`/ 0`,
  `/ (1-1)`, `/ abs(0)`) is refused when the rule is saved; only a field that
  holds 0 gives no answer when the condition is worked out.
- A comparison that cannot be worked out is never a silent pass. A number
  past 4,096 digits stops it everywhere. On the page a test then fails, and
  a rule with `"blockSave":"hard"` holds the save; a `when` the page cannot
  work out leaves its rule unchecked, holding nothing, and the page says so;
  a `when` worked out on the server before the page is drawn, because every
  field in it is on another instrument, keeps its rule off. On the server
  the record's arithmetic budget can stop it too: 100,000 units per record,
  kept apart from the budget for event and instance reads, where an
  operation on two numbers written in 15 characters or fewer each, sign and
  decimal point counted, costs nothing. The page has
  no budget of its own and gives its own verdict. The audit and the scan
  report a comparison they could not work out as a rule problem
  (`uvalidate-unconfigurable`) instead of judging the field.
- A field on another instrument is read on the server, as any condition reads
  it, and sent to the page one field at a time, never as a result worked out
  from several fields, and only to a viewer with rights to that instrument (or
  to any signed-in viewer, for a field listed under **Shared reference
  fields**). A survey respondent, or a user without those rights, gets no
  value, and the rule is deferred. A finding logs the rule's text, never a computed value.
- Arithmetic counts toward the caps: 500 characters, 20 field references, 10
  nesting levels (a bracket, `abs()` and a minus sign each add one, except a
  subtraction and a minus written against a number, `-5`), and at most 32 operations in
  one condition, counting each `+ - * /`, each `abs()` and each minus sign
  before a field or a bracket, over both sides and every `and`/`or` term. A
  minus sign before a number is part of the number. A total checked against its items therefore
  takes at most 19 items (`[total] = [i1] + ... + [i19]`), and fewer when the
  field names are long. For a longer scale (CES-D, PCL-5, DASS-21), add the
  items up in a REDCap calc field and check the total against it:
  `@UVASSERT="[total] = [items_sum]"`.
- The operand keys (`from` of `@UVWINDOW`, `vs` of `@UVDELTA`, and `sex`,
  `age`, `by` and `measured` of `@UVRANGE`), `elapsedFrom` and REDCap's own
  branching logic take no arithmetic.
- With the setting off, a rule that uses arithmetic is a configuration error
  that says how to turn it on. Turning the setting off keeps stored rules,
  which then show that error until it is turned on again.

### Branched validation — several conditional rules on ONE field

Since 0.9.0, a field may be covered by MORE THAN ONE rule, provided the
sharing is gated: every sharing rule carries a `when`, except at most ONE rule
without a condition, which becomes the **else** branch. The rule whose
condition is true validates the field; if none is true, the else branch does;
if there is no else either, the field is simply not validated at that moment.

```text
Field annotation (two tags in one box), or two dialog rules covering the field:
@UVALIDATE={"algorithm":"verhoeff","when":"[specimen_type]='2'"}
@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}"}          <- the "otherwise"
```

Rules worth knowing:

- **All configuration channels mix freely** — a dialog rule and an
  `@UVALIDATE` tag may legally share a field, as long as the sharing is gated.
- **Rejected at save time** (a configuration error, never silent): two
  when-less rules on one field; two rules whose conditions say the same thing,
  however written (keyword case, spacing, quote style, parentheses, the order
  of `and`/`or` members and of a comparison's sides, the letter case of text
  when both rules ignore case, and, with arithmetic, the order and grouping of
  terms added or multiplied, so `[a]+[b]` is `[b]+[a]`); a single-value rule
  and a pooled rule sharing a field; and two tags on one field of a kind that
  takes no `when` (`@UVWRITEONCE`, `@UVJUSTIFY`, `@UVCOUNTER`).
- **Overlapping conditions are a runtime conflict**: if two conditions are
  ever true at once, the field shows a "Validation conflict" notice naming
  both conditions, validates nothing, and NEVER blocks the save; the server
  logs the same conflict to the module log. Mutually exclusive conditions
  (`='2'` vs `<>'2'`) can never conflict.
- **A rule with a configuration error switches off the else branch** of
  its tag on that field. The broken rule validates nothing and shows its
  error; it may be a conditional rule whose condition cannot be read, and
  the else applies only when no condition is true. The other conditional
  rules still apply. Up to 2.3.0-rc.2 the else became the field's only rule:
  with event references switched off, a site cascade's last list applied to
  every site.
- `blockSave` and `suggestFix` are **per branch** — e.g. *Compulsory* for
  blood specimens, informational otherwise.
- The branch semantics are specified normatively in
  [`php/Branching.php`](php/Branching.php); browser and audit implement the
  same table (see Verification).

## Camera scanning — QR codes and barcodes into `@UVALIDATE` fields

REDCap's `@BARCODE-APP` reads a code only in the REDCap Mobile App. Here every
Text or Notes field with an `@UVALIDATE` rule gets a Scan button in the
browser, on forms and surveys, with a phone camera or a computer webcam. It
reads QR codes, Data Matrix codes and the common 1D barcodes (Code 128, Code 39,
EAN-13 and others). The value it writes is checked like a typed one, so a
misread code with a check character is caught at once. (Camera scanning is not
the Validation scan, the project page that checks saved records.)

```text
@UVALIDATE={"algorithm":"3736"}                                      one code replaces the value
@UVALIDATE={"type":"pooled","idLengths":[9],"expectedIds":12}        every code in view is added
@UVALIDATE={"algorithm":"3736","scan":false}                         no button on this field
```

- **Single-value fields.** The button opens the camera. Only a code whose
  centre is inside the aiming frame counts, so the label beside the one aimed
  at is never written. A 2D code, or a 1D barcode with its own check character
  (Code 128, Code 93, EAN, UPC), is taken on its first read; Code 39, Codabar
  and ITF once the same text comes back within three looks. When the rule
  that applies gives the shape of its IDs (`idPattern`, or a `pattern` on its
  `alternates`), a code of another shape (a box's EAN-13, a URL) is refused
  and the camera stays on. With two or more IDs
  inside the frame, the picture holds still with each ID numbered on it: tap
  the one to put in, or choose it in the list under the picture. The code
  replaces the value, with the events, calculations and branching logic of a
  typed value; a green box shows on the code, the dialog closes a quarter of a
  second later, and the cursor goes back to the box.
- **Pooled fields.** The camera stays on and every code on the screen goes in,
  in reading order (rows from the top, left to right as the labels face the
  camera), after a separator the module chooses so that it never joins two IDs.
  The order holds within one picture: a code read only on a later one (a
  scratched label) goes in after the others, so the field lists IDs in the
  order they were read, not by rack position; a rack held at a slant keeps its
  rows. A code already in the field is not added twice. With `expectedIds` the
  dialog counts "3 of 12 IDs in this field" and turns the camera off when the
  field is full, and a picture holding more new codes than the field still
  takes adds none of them and says to move closer, so the next rack in view
  never fills the field. Without `expectedIds` the scanner cannot tell two racks
  apart and takes every code it sees. A code in which the rule reads no ID (a
  box's barcode, a URL), a code holding a character outside printable ASCII,
  and a code the rule reads as two IDs are refused. The dialog lists the codes
  added, with Undo last and a box to type a code the camera cannot read; on a
  computer the dialog opens with the cursor in that box, so a hand-held
  scanner works there too. After Done the line under the button says how many
  codes went in.
- **In the dialog**: zoom from 1× to 4× (the camera's own zoom where it has
  one, otherwise the picture is enlarged), Light where the camera has a torch,
  Switch camera, and Use a photo instead. A code going in sounds one high
  tone, a code already in the field two middle tones, a refused code one low
  tone; a phone vibrates to match, and the Sound button turns the tones off.
  A pooled field shows its count on the picture ("3 / 12"). With no code in
  view for 4 seconds the dialog gives a hint on distance and light, and after
  a minute with nothing read or pressed the camera turns off until "Turn the
  camera on". A refused or busy camera gets a Try again button in the dialog,
  and a code reader that did not load or stopped answering gets Reload the
  code reader. The device keeps the camera that last read a code, the way it
  faces, the zoom and the Sound choice for the next scan (in `localStorage`,
  never a value or a picture). On a phone the buttons stay at
  the bottom of the screen, and a phone held sideways shows the picture on the
  left. Escape, Close, leaving the page or hiding the tab stop the camera.
- **Hand-held scanners.** In a pooled Text field, Enter adds the separator
  instead of saving the form, so a scanner that ends each code with Enter fills
  the field. This holds without the camera too. `"enter":"save"` on the rule
  keeps REDCap's Enter. The separator after the last code comes off when the
  cursor leaves the box, so the saved value does not end in one, and Enter adds
  none past the box's `@CHARLIMIT`. Set the scanner's suffix to Enter (CR): a
  Tab suffix moves to the next field after each code, and a line feed sent as
  Ctrl+J opens the downloads page in Chrome.
- **Loaded on first use.** A form page loads nothing new until a button is
  pressed. The reader (zxing-wasm 3.1.8, MIT, built from zxing-cpp under
  Apache-2.0; a 946 KB `.wasm`) runs in a Web Worker from the module folder,
  and no file comes from a CDN. The pictures stay in the browser.

Who decides whether a field shows the button:

| Where | Setting | Effect |
|---|---|---|
| Rule | `"scan"`: `true`, `false`, `"single"`, `"multiple"` | `false` hides it; one `false` among the rules on a field wins. A wrong value hides it and shows an amber warning; the rule keeps checking |
| Configure dialog rule | *Single value and Pooled rules only: hide the camera scan button on this rule's fields* | Writes `"scan":false` |
| Project | `camera-scan-hide-all` | Only rules that ask for the button with `true`, `"single"` or `"multiple"` keep it |
| System | `camera-scan-disabled` | No button on any page |

The browser gives the camera only to https pages, so a page on plain http shows
no button. The server must serve the `.wasm` file as `application/wasm` and
allow WebAssembly and the camera; [`docs/INSTALL.md`](docs/INSTALL.md) lists
what to check. The words of the button and the dialog can be changed, per
Multi-Language Management language, in the project setting *Camera scan
wording* (`camera-scan-text`); the keys and their English are in
[`php/scanner_text.json`](php/scanner_text.json). Every option is in the
[examples guide](docs/action_tag_validation_examples.md#level-10--the-camera-scan-button-scan-enter).

## Cross-field constraints — the `@UVASSERT` tag

Stock REDCap cannot *block* a bad relationship between fields at entry: branching
only hides, a range check only warns, and Data Quality runs in batch. `@UVASSERT`
closes that gap — the field is invalid unless a condition holds, checked live and
enforced with the same message/confirm/block modes as everything else:

```text
@UVASSERT="[end_date]>=[start_date]"
@UVASSERT={"assert":"[dose]<=[max_dose]","message":"Dose exceeds the protocol maximum","blockSave":"hard"}
@UVASSERT={"assert":"[sex]='2'","when":"[pregnant]='1'","message":"Pregnant participants must be recorded female"}
```

- The condition uses the **same dialect** as `when` (`[field]`/`[checkbox(code)]`
  refs, `= <> != > < >= <=`, `and`/`or`/`not`, parentheses, and with **Enable
  arithmetic in conditions** on `+ - * /` and `abs()`
  ([above](#arithmetic-in-conditions--opt-in))). ISO dates and numbers
  compare correctly; the evaluator is the one parity-locked engine, used here as
  the *test* rather than a gate. A field validated as a number, a calc and a slider
  are read as the number they hold (a saved `12,5` is 12.5), and two numbers compare
  by value, so `02` equals `2`. A condition holds printable ASCII only, so
  `[city]='Yaoundé'` is refused; compare the code a choice field stores instead.
  A field marked with a Missing Data Code gives no answer to `<`, `>`, `<=` and
  `>=`, as a blank field gives none, so `[end_date]>=[start_date]` with the start
  marked `UNK` is no violation. `=` and `<>` read the code as written. The same
  holds for a field of another event or instance. The
  field the tag sits on is not judged while it holds a Missing Data Code.
- **An empty field is inert** — requiring a value is `@UVREQUIRED`'s job, not a
  constraint's. Confirm-a-value ("type it twice") takes `"exact":true`:
  `@UVASSERT={"assert":"[id]=[id_confirm]","exact":true}`. Then `=` and `<>` compare
  the two entries character for character, so `00123` does not confirm `123` and
  `+237677123456` does not confirm `237677123456`. That holds on number fields
  too: `100` does not confirm `1e2`, nor `12,5` `12,50`. `"exact"` needs an `=`
  or `<>` in the `assert`; on a rule with only `<` `>` `<=` `>=` it is a
  configuration error. A comparison with arithmetic on a side always compares
  numbers by value, `"exact"` or not: `[t] = [a] + 0` holds for `0100` and `100`.
- **Text is compared without regard to case** (2.1.0-rc.1), like every condition in
  the module: `@UVASSERT="[answer]='yes'"` accepts `Yes` and `YES`. Add
  `"caseSensitive":true` when case carries meaning, such as codes where `ab12` and
  `AB12` are different answers: `@UVASSERT={"assert":"[code]='AB12'","caseSensitive":true}`.
  The flag covers both the `assert` and the `when` of that tag. `"exact":true`
  counts case too, in the `assert` only.
- `message` is your own wording, shown on failure (a generic line is used if you
  omit it — recommended to set one, since only you can word an arbitrary relationship).
  Under Multi-Language Management it may be a map of language id to text,
  `{"default":"End is before start","fr":"La fin précède le début"}`, on this tag
  and every other tag that takes a `message`; the page shows the language on screen
  ([Messages in several languages](docs/action_tag_validation_examples.md#messages-in-several-languages)).
- Optional `when` enforces the constraint only while a condition is true; several
  `@UVASSERT` tags with different `when` conditions **branch** (plus at most one
  without, as the fallback), exactly like `@UVALIDATE`.
- Works on **Text, Notes, dropdown, radio, yes/no, true/false, calc, SQL and
  slider** fields (check-character/regex validation stays Text/Notes). On a calc
  field the rule shows its note but never holds the save: nobody can change a
  calc on the form. A field may carry
  `@UVASSERT` **alongside** `@UVALIDATE` and other modes — they **compose**, and
  all must pass; each keeps an independent save-block state.
- The server audit honors the constraint against saved values (logged as
  `type: constraint`).
- **Across instruments (1.6.0) — live, but ADVISORY.** The condition may reference a
  field on another instrument in the same event. When you are entitled to read that
  field — staff data entry, with REDCap rights to its instrument — its value is
  resolved on the server and baked into the condition, so the check stays **live**
  as you type. It does **not** block the save, at any `blockSave` setting: that
  value is read once, when the page opens, and nothing can refresh it while you
  type, so a concurrent edit on the other form would otherwise produce a wrong
  block, or a wrong pass, with no way to tell which. A failure names the off-page
  field and says when it was read, so you know to reload; the post-save audit and
  the Validation scan are the enforcement record. Survey respondents see the plain
  message, without field names.
- **Rules whose fields are all on THIS instrument are unaffected** and still block
  exactly as before — both sides are live in the form, so nothing is a snapshot.
- **Deferred means detection, not prevention.** On a **survey**, or for a user
  **without rights** to the referenced instrument, neither the value nor the
  answer of the rule is sent to the page (SEC-005) and the rule is **deferred**:
  the browser shows no verdict and never blocks, so the save is **accepted**. A
  staff form says under the field that the rule reads an answer on a form the
  person may not open and is checked after the save; a survey says nothing. This
  holds for a comparison with a fixed value too, whose answer is the hidden
  value, and for one between two fields of other forms or events, whose answer
  would give it away one saved guess after another. List the field under **Shared
  reference fields** where the rule must act for everybody. `redcap_save_record` fires *after*
  the write, so the audit logs the violation to the module log once it has
  happened, and the Validation scan can find it later. Deferring buys privacy at
  the cost of both live feedback and the block — someone has to read the log or
  run the scan. A survey shown one section per page defers a comparison between
  answers of two pages in the same way.
- **A survey page's source carries no rule detail.** The link is public, so the
  page config of a survey states no condition text, no field a value was read
  from and no reason a rule is not checked: a comparison settled on the server
  (of a shared reference field, or of an answer on another page of the survey)
  arrives as its answer only, next to the placeholder `(condition)`, and a rule
  deferred as a whole arrives with a fixed constant. Of the configuration
  errors, a survey page gets only those of its own fields (of the current page,
  on a survey shown one section per page), each without its text. Up to
  2.3.0-rc.2 the page source stated, for example, `"when":"[hiv]='1'"` next to
  `"whenAst":["const",true]`, and every configuration error of the project.
  Staff forms keep the full config, with two exceptions. A condition that reads a
  form the person may not open arrives without its text, as on a survey. Of the
  configuration errors, a user
  with design rights sees every one, on any form, and any other user sees only
  those of the fields on the form. Up to 2.3.0-rc.2 every data-entry page
  listed the whole project's errors to every user.
- **A reference the module cannot resolve is refused** (1.6.0) — a field on a
  different repeating instrument, a field not collected in this event, or a read
  that failed. The rule stops checking, and the reason names the field instead of
  comparing against a blank that was never read; see the `when` section above for
  the three cases and what still resolves normally.

## Conditional required — the `@UVREQUIRED` tag

REDCap's own required flag is unconditional and only warns. `@UVREQUIRED` adds
the two things it lacks: a **condition** and a **real block**:

```text
@UVREQUIRED                                              always required
@UVREQUIRED="[consent]='1'"                              required only while consented
@UVREQUIRED={"when":"[consent]='1'","message":"Phone needed for consented participants","blockSave":"hard"}
```

- A blank field shows the notice while the requirement is in force. Blank
  means empty or holding only spaces, tabs, line breaks, no-break spaces, other
  Unicode spaces (U+2000 to U+200A, U+3000) or invisible characters (Unicode's
  Default_Ignorable_Code_Point, such as a zero-width space, a byte-order mark,
  a soft hyphen or a Hangul filler): the page, the audit and the scan use
  one test, pinned by `tests/blank_fixture.json`. A field marked with one of
  the project's Missing Data Codes (REDCap's M button) is answered: the
  requirement is met. The requirement turns on and off **live** as referenced fields
  change. Filling the field clears the notice — deliberately no green "OK",
  because required mode never judges the *value*. Pair it with `@UVALIDATE`
  or `@UVASSERT` for that (modes compose, each with its own save-block state:
  on a blank field only `@UVREQUIRED` fires; on a filled-but-wrong value only
  the value checks fire).
- Works on **Text, Notes, dropdown, radio, yes/no, true/false, SQL and slider**
  fields. Not calc — the person entering data cannot fill a calc, so requiring
  one would trap them (the same reasoning as the read-only exemption: a
  read-only field, a `@READONLY` radio or autocomplete dropdown included, shows
  the notice but never blocks the save). Whether a field can be edited is asked
  when Save is pressed, so a field that was read-only when the form opened and
  can be changed later is held like any other.
- **A field with nothing to pick never holds the save.** When the query of an
  SQL field found no row, or every choice of a list or of radio buttons is
  disabled or hidden (`@MAXCHOICE` has used them up), nobody can answer: the
  notice stands and the save goes through. The audit still logs the blank. The
  hold is back as soon as one choice can be picked.
- **Beside `@UVCOUNTER`** there is no notice, since the module writes the number
  at the save.
- **In a Notes field with `@RICHTEXT`** the page reads the editor. Markup that
  shows nothing, such as the `<p>&nbsp;</p>` a typed space leaves, is a blank on
  the page, in the audit and in the scan; a picture or a table is an answer.
- **Not on checkbox, file upload or signature fields**, nor on descriptive
  fields: the tag there is a configuration error shown under the field, and
  nothing is required. Use REDCap's own Required flag for those types.
- `@UVREQUIRED=` and `@UVREQUIRED=""`, with nothing after the `=`, are a
  configuration error. Write the tag alone to ask for an answer always.
- **A read-only field is still reported.** The page never holds the save for
  it, but the audit logs its blank and the scan lists it: both judge the saved
  record, and a `@READONLY` field is normally filled by `@DEFAULT`, `@SETVALUE`
  or another page. Leave `@UVREQUIRED` off a read-only field that is meant to
  stay empty.
- **Do not also tick REDCap's own Required flag** on the field. The module
  does not read that flag, so with `"blockSave":"confirm"` the person is asked
  twice about the same empty field: once by the module, once by REDCap.
- **A field REDCap hides is not required.** While branching logic or `@HIDDEN`
  hides the field's row there is no notice and the save goes through, as with
  REDCap's own required flag; the notice comes back as soon as the row is shown.
  The audit and the scan skip a field with `@HIDDEN` too. `@HIDDEN-FORM` and
  `@HIDDEN-SURVEY` hide the field on one kind of page: the audit skips it when
  the save came from that page, and the scan, which has no page, skips it only
  when no page of its instrument shows it (both tags, or `@HIDDEN-FORM` on an
  instrument that is not a survey). One of these tags inside REDCap's `@IF(...)`
  counts only when its condition picks it. The condition is read as branching
  logic is, with the saved values: one the module cannot read leaves the blank
  unchecked, and the log says so as a rule problem.
  The audit and the scan read the field's branching logic in the condition
  dialect above and skip a blank field while that logic is false. Branching
  logic outside the dialect (functions, arithmetic, smart variables,
  `[event][field]` prefixes) leaves a blank field unchecked there and is logged as a rule
  problem, never as a missing value. So does logic REDCap may read differently
  from the dialect: REDCap compares text with its letter case and answers an
  ordered comparison when one side is blank (`[age] < 18` with no age), where
  the dialect folds case and has no answer. While the two readings differ for
  a record, the field is not checked there and the log says why; write
  `[age] <> '' and [age] < 18` to have it decided either way.
- **A condition that reads another form** is judged when that form is saved
  too, on the form the required field lives on, whether or not anyone has
  opened it: "an adverse event happened" is when the adverse event form is
  due. The scan lists the same field. A standing blank is logged once, not on
  every save, and a survey page turn of an open response logs none.
- **Cancel and Delete are never held.** A blank required field, like any
  broken rule, holds the saves only (the buttons REDCap names
  `submit-btn-save...`). REDCap's Cancel button and its "delete data for this
  form" and "delete this event" actions go through. A save message names at
  most 12 fields, in the order of the form, and counts the rest. A label longer
  than 80 characters is cut and ends in "…".
- Several `@UVREQUIRED` tags with different `when` conditions **branch**; two
  conditions true at once is a visible conflict that never blocks.
- **On a survey shown one section per page**, a condition over a field of
  another page reads the answer saved when the page was drawn, since REDCap
  draws only the current page's fields. `[consent]='1'` on page 2 reads the
  consent given on page 1.
- The server audit logs a blank-while-required save as `type: required`,
  `reason: required-blank` (a blank carries nothing identifying, so this entry
  is safe in every privacy mode).
- **A survey response is judged once it is complete.** REDCap saves each page
  a respondent leaves, so the audit does not log a page not reached yet, or a
  field left for Save & Return Later: on a survey save it judges `@UVREQUIRED`
  only when the instrument's status is Complete. The scan still lists blank
  fields of open responses. On the page, Previous Page and Save & Return Later
  are not held by a blank required field, as with REDCap's own required flag;
  a value check (`@UVALIDATE`, `@UVASSERT`, ...) still holds them, because the
  page's values are saved either way. The button names and the modes that wait
  are listed in `php/modes.json` (`partialSaveButtons`, `"surveySave"`).
- **What this relies on inside REDCap.** None of it is a documented API, so
  each read is guarded and has a stated fallback. In the browser the module
  wraps REDCap's `dataEntrySubmit()` (every save goes through it, the Enter
  key included) and `doBranching()` (it shows and hides rows without an
  event). Without `dataEntrySubmit()` the save buttons and form submits are
  still checked, and a staff form says once that the Enter key is not; without
  `doBranching()` a hidden row is noticed at the next change or at Save. On
  the server, a survey shown one section per page is recognised from
  `$_GET['__page__']`, the form's `survey_id` and the survey's
  `question_by_section`, and the pages are split at section headers as REDCap
  splits them. If any of these is missing the instrument is treated as one
  page, and a condition over a field of another page then reads blank in the
  browser until the audit judges the saved response.

## No duplicates across records — the `@UVUNIQUE` tag

REDCap has no native field-level uniqueness. `@UVUNIQUE` checks the value
against every other record **when it is entered or changed** (a CSRF-protected
module AJAX call, no page reload), with the usual message/confirm/block
enforcement:

```text
@UVUNIQUE                                                unique across the project
@UVUNIQUE=event                                          scope: project | dag | event | record
@UVUNIQUE={"with":["site"],"message":"Specimen already registered","blockSave":"hard"}
@UVUNIQUE={"also":["study_id_scan"]}                     also look in other fields
@UVUNIQUE={"with":["site"],"max":40}                     up to 40 records per site
```

- `with` makes the key **composite** — the value plus those fields together
  must be unique (a specimen ID within its site). Scopes: `project` (default),
  `dag` (unique within each Data Access Group), `event` (within the same
  event of a longitudinal project) and `record` (within one record; needs
  event and instance references on, see below). A `with` value is read from the same entry
  as the tagged field, so the rule is refused when a `with` field is collected
  in no event that also collects the tagged field, or sits on a repeating
  instrument the tagged field is not on. Up to 2.3.0-rc.2, such a `with` field read
  as blank: `SP-9` at site 1 and `SP-9` at site 2 counted as duplicates. A
  `with` naming the record ID field is refused: no two records share an ID,
  so the rule could never find a duplicate. A
  `with` value on another form that the module cannot read for one record
  leaves that check as *could not check*; the save audit logs it as a rule
  problem instead of comparing a blank. A Missing Data Code in a `with` field
  is compared as a value like any other, so `SP-8` at site `UNK` in two records
  is a duplicate; a code in the tagged field itself is never one.
- `also` looks for the value in up to 5 other fields too. With
  `@UVUNIQUE={"also":["study_id_scan"]}` on `study_id_typed`, an ID typed there
  counts as used when another record holds it in `study_id_typed` or in
  `study_id_scan`. Scope and `with` apply to a match in an `also` field the same
  way: the `with` values must match in the same entry as that field. The check
  runs one way: to stop a scanned ID that was already typed in another record,
  put `@UVUNIQUE={"also":["study_id_typed"]}` on `study_id_scan` as well. The
  record being checked is never compared with itself, so a value typed in both
  fields of one record is not a duplicate; use `@UVASSERT` for that
  (`{"assert":"[study_id_scan]=''"}` on the typed field allows typing only when
  nothing was scanned). Each `also` field must exist, hold one value, and store
  values the way the field does: both text, both dates of the same kind, or both
  numbers with the same decimal mark. Every `@UVUNIQUE` tag on one field must list
  the same `also` fields, and `also` cannot be used with `"scope":"record"`.
  A placement that could never match is refused when the rule is read: an
  `also` field and a `with` field on two different repeating instruments, an
  `also` field on an instrument no event collects, or, under `"scope":"event"`,
  an `also` field in no event with the tagged field. Staff are told which field
  the value was found in, unless the record is in another Data Access Group;
  they get an answer only when they may open the forms that hold the `also`
  fields. The list of `also` fields is not sent to the page. Each `also` field
  adds entries to the Validation scan's duplicate groups, one per tagged field
  and per `with`/scope/letter-case/`max` combination of the tag's branches.
- `max` is how many records may share the value (1 to 10000; 1 is the rule
  without it). The rule is broken once `max` other records hold the value, so
  `{"with":["site"],"max":40}` takes 40 records per site and refuses a 41st.
  `with`, `also` and the scope count the way they match, a record counts once
  however many of its fields or instances hold the value, and
  `"scope":"record"` counts the record's other entries. `{max}` in the
  message shows the number (1 in a rule without `max`). The page says all places are taken, or that fewer
  than `max` other records hold the value; it never names a record or shows a
  count, on staff forms or surveys. The live check and the save audit count
  from the value index a page at a time and stop at `max`: once the field's
  index entry is built, about `max` keys and `max` records read, whatever the
  project's size (a composite entry keys the `with` values and the event or
  group, so another stratum is never read). An entry of more than 20,000
  values is built by the cron after its first lookup. Under `caseSensitive`, or
  where a Missing Data Code fills the pages, the index also names records
  the rule turns down. One read of a page's rows in the data table turns them
  down before `getData`, so such a page reads no record; after 10 such pages
  the data table finishes the count. When that read fails, the page goes to
  `getData` as it is, so the index counts without the data table.
  Without an index (turned off, or not built yet) they read the field's rows
  in the data table, up to 50,000 of them (a larger field answers *could not
  check* and the audit logs it as not checked, as for a duplicate), narrow
  them to the stratum there, and confirm the
  records in a few reads that double in size; turning down 5,000 records
  (system setting `unique-max-table-limit`) without reaching `max` is *could
  not check*, and so is a value more than ten times that many records hold
  when a `with` value or scope `dag` would narrow them (telling the stratum
  reads each of those records' rows). Missing Data Codes are dropped when
  the field's rows are read. A `max` above 500 (`unique-max-live-limit`) is counted by the
  Validation scan only: a staff form says it could not count the records
  holding the value (a survey shows nothing and holds no save), and the save
  audit logs the rule once as not counted. The answer
  never carries `max`, and a survey page carries no `max`, and no message
  (`{max}` is written into it), for a rule not opted into surveys; on a survey, branches with different `max` values on fields of
  the survey let the respondent test each of those limits, as changing their
  answers would. The scan reports, as `over-limit`, every record whose own
  field holds a value held by more than `max` records (a record holding it
  only in an `also` field, or outside the rule's `when`, counts toward `max`
  and is not reported); under `"blockSave":"hard"`
  each of them holds its next save until the extra records are fixed, as both
  records of a duplicate do without `max`.
- **A record is never compared with itself.** Two instances of a repeating
  form, or two events, of one record do not collide under any scope: `SP-1` in
  instances 1 and 2 of a specimen form of one participant is not a duplicate.
  To keep a value unique inside one record, use `@UVUNIQUE=record` (event and
  instance references must be on).
- **Under `dag`, records in no group form one group of their own.** They are
  compared against each other, not exempted: "no DAG" is a scope like any other,
  and the alternative reading — that an ungrouped record has nothing to be
  compared with — would let the rule lapse exactly where records are hardest to
  attribute. Use `project` scope if you want them compared against everything.
  The page check, the save audit and the Validation scan apply the same reading.
  A record not saved yet belongs to its user's group, so a new record made by a
  user in no group is compared with the ungrouped records. Up to 2.3.0-rc.2 the page
  and the audit compared an ungrouped record with every group, and the scan
  refused the rule. A Validation scan confined to one Data Access Group reports
  a rule under `project` or `event` scope as not evaluated, and writes no
  finding for it, since a duplicate in another group is out of its sight. In a
  branched rule only such a branch is reported, and the entries the rule's
  `dag` branches apply to are still checked. Up to 2.5.0 the scan checked
  `event` scope inside the group and could report a clean result, and wrote
  the group's own `project` scope duplicates beside the words "not
  evaluated".
- **Privacy posture.** The endpoint answers only for fields carrying a unique
  rule (it cannot be used to probe arbitrary fields for value existence).
  Staff see the colliding record id only when it is inside their own DAG.
  They are answered only about a field of the form they have open, and only
  when they may open the forms of the tagged field and the `with` and
  `also` fields.
- **Branches.** The answer can tell which branch of a rule applies
  (branches differ in what they search, how they count and whom they
  answer), so the server picks the branch as the page does. The page gets a
  condition on fields it does not show settled on the server (SEC-005). A
  comparison of a field on the page with a field of a form the user may open
  stays live there, that field's saved value written in. A condition on a field the
  user may not read (and on a survey, on any field of another form the project
  does not share) is settled as no answer, never worked out from the saved value
  (RT-S1), and the page checks no branch of the rule. A condition on a field whose value
  could not be read (a form that repeats on its own, a failed read) is treated
  the same way, and on a survey shown one section per page a field of another
  page is off-page. That field is the respondent's to change by going back,
  so compared with a field they may not read it is settled as no answer too,
  never from the answer they saved. A rule without branches whose own `when`
  is not settled this way is not answered either. The server folds the conditions the same way, chooses no
  branch where the page chose none, and only then reads the values the page
  sent for its own fields, so a value sent for a field on the page is never
  tried against a saved field the user cannot read. A rule whose
  conditions name another event or instance is answered only to a signed-in
  user who may open every form it reads, and never on a survey.
- **`max` counts the records of other groups too.** A record REDCap does
  not hand a group user is compared from its rows in the data table, as for
  a duplicate (see "Data Access Groups" below): it counts toward `max` when
  it holds the value, and the `with` values in the same entry, in scope, and
  it is never named. A read of those rows that fails is *could not check*,
  unless the records the user can read already fill `max`. Under `dag` such
  a record is outside the group the rule looks in. A record deleted between
  the module's reads holds nothing.
- **A new record is compared with every saved one.** On a new-record page with
  auto-numbering, the record id is REDCap's guess until the save. When another
  user saves a record under that id first, REDCap saves this page under the
  next id, so the page check compares the value with that record too. Up to
  2.3.0-rc.2 the page check skipped it as "this record" and said *not used
  before*.
- **What the check reads.** The page check and the save audit ask the
  module's value index which records hold the value, confirm those records
  against their rows of the tagged field (and the `also` fields) in the data
  table, and build only the records that hold it. A value no other record
  holds needs no further read, so a check costs about the same at 400,000
  records as at 1,000 (see [Lookups on large projects](#lookups-on-large-projects-the-value-index)).
  Holders are read a page at a time, 32 first, and their `with` values and
  groups are compared in the data table before a record is built, so a value
  that thousands of records of other sites hold is answered too.
  Where the index cannot answer, the check reads the field's rows of every
  record from the data table. Up to 2.3.0-rc.2 every *not used before* answer
  and every save exported those fields for every record, about 115 MB at
  100,000 records; where the data table cannot be read, the module still falls
  back to that export. On a survey page the index answers outside the survey's
  read budget. Where it cannot answer, the lookup asks that budget (60 reads a
  minute per project, shared with `@UVEXISTS`) before any other read: the data
  table, and only where the data table cannot be read, a filtered export and
  then the full one. Up to 2.4.0 a filtered export ran first, for every
  request.
- **What counts as the same value.** Stored values, trimmed, with letter case
  ignored (`SP-1` duplicates `sp-1`) unless the rule sets `"caseSensitive":true`.
  In a field that holds numbers (an integer or number Text field, or a slider)
  values compare by value, so `007` duplicates `7`. `@UVEXISTS` compares the same
  way. Up to 2.1.0-rc.2 the comparison was exact: a project that holds both
  spellings of a value gets duplicate findings after the upgrade. Values that
  only look alike are different values: an accented letter typed as one
  character or as a letter and an accent, an en dash for a hyphen, full-width
  digits, or a zero-width space or byte-order mark left by a paste. Pair the
  field with `@UVALIDATE` or a format pattern when such characters must not be
  saved at all. A line break in a Notes field is one line break whichever way it
  was saved; up to 2.7.0 a text of two or more lines was never found.
- **Double data entry.** In a project with REDCap's double data entry on, the
  two entries `100--1` and `100--2` and the merged record `100` are one
  participant: they are never duplicates of each other, on the page, in the
  audit or in the scan, and `max` counts participants. Records of two
  participants are compared as anywhere else. Up to 2.7.0 the second person to
  enter a participant was told that every unique value was already recorded.
- **Not on the record ID field.** REDCap never saves two records under one ID,
  so the rule could find nothing there: the tag, or a settings row naming that
  field, is a configuration error that says so. REDCap's own *Record-ID
  already exists* message covers it.
- **Surveys: opt-in, and never on an identifier.** Survey respondents are not
  logged in, so an "already used" answer tells anyone holding the survey link
  that a specific value is in the study — one value at a time. `{"surveys":true}`
  is therefore off by default, answered as a bare yes/no (never a record id),
  rate-limited, and **refused outright on any field REDCap flags as an
  Identifier** — there it would let a stranger test whether a named person is
  enrolled, so the module makes that a configuration error rather than trusting
  a warning to be read. The same refusal applies when a `with` or `also` field
  is an Identifier, and with `also` every `also` field must sit on the tagged
  field's own instrument, so a respondent is only told about fields of the
  survey they are filling in. The tagged field itself must be on that survey
  too: up to 2.3.0-rc.2, anyone with the link to one survey could ask about an
  opted-in field of another instrument, such as the token of an
  invitation-only survey. Reasonable use: a non-identifying response token, to
  stop the same person submitting twice. Leaving it off costs no data quality —
  survey submissions are still covered by the post-save audit and the scan.
- **Asked on change, not per keystroke.** The page asks when the value is
  entered or changed (the field loses focus, or a picked option), and once as
  the form opens. Typing clears the previous answer. The answer is *No other
  record holds this value* (green, with the event or the Data Access Group the
  rule looks in), *already recorded* (red, enforced per `blockSave`) or *could
  not check* (amber, staff forms only). An answer of 30 seconds or more is asked
  again when the person comes back to the field and leaves it, or types the
  value again: the old answer stands until the new one lands, so a value that
  another user has corrected meanwhile is free without opening the form again.
  Up to 2.7.0 the green line read *Not used before*, also where another entry of
  the same record held the value, and an answer stood until the form was opened
  again.
- **Save never asks the server.** Save goes by the answer the page has: an
  *already recorded* is enforced and a *not used before* lets the save through,
  however long the form has been open. Only a lookup already on its way (a
  value typed just before Save) keeps the save back, with no dialog, for at
  most 1.5 seconds, and the save goes on by itself when the answer lands or the
  time is up. Nobody is asked to wait and save again. The system setting
  **Live lookups: how long a save waits** changes the 1.5 seconds (0 to
  10,000 ms; 0 never waits), and after 300 ms the page shows "Checking a
  value, then saving". From 2.3.0-rc.3 to 2.4.0 Save asked again about an answer 30 seconds
  old or more. On a live server one lookup takes a third of a second to a
  second, which every such save then paid, and 2.4.0 refused the first Save
  with "Cannot save yet".
- **The live check is advisory, and the race is audited.** An answer is as old
  as the check that gave it, so a value another record saved while the page
  stayed open passes at Save. The post-save audit re-checks the saved value
  against every other record and logs a collision (`type: unique`,
  `reason: duplicate-value`), and the next page the person opens says so (see
  *Keeping data entry fast* under *How it works*), when their rights let them
  read the field and every field the rule compared. A failed check fails
  **open** with *could not check* and its reason, so a network error never
  traps a save. A lookup over the limit also answers *could not check*, and
  the save goes through. The limit counts only values
  the session has not asked about in the last ten minutes (120 a minute,
  shared with `@UVEXISTS`; system setting **Live lookups: new values a
  minute**), so opening and saving forms does not use it up. Values the open
  record already holds are never counted, so opening many different records in
  a minute does not use it up either. One value may be up to 65,535 bytes, what
  a REDCap field holds; up to 2.7.0 the limit was 1,024 bytes. A lookup of a
  field of more than 50,000 saved values whose value index cannot answer
  also answers *could not check* at once, in place of reading every value,
  and the post-save audit logs the field as not checked, with the reason.
  Up to 2.4.0 the audit read every value inside the save request: 33 to 39
  seconds at 400,000 records, on every save. The Validation scan still checks
  such a field.
  Surveys never show *could not check*, and a check that could not be made
  never holds a survey save: the save goes through and the audit is the net.
  A lookup still on its way delays a survey save as it does a form save, for
  at most the hold time.
- **Data Access Groups.** Under `project` and `event` scope a value is a
  duplicate whichever group holds it. REDCap may confine a group user's reads
  to their own group, so the module compares the records of other groups from
  the data table: a user in a group is told *already recorded* for a value
  another group holds, with no record named, and the post-save audit logs the
  duplicate. Up to 2.4.0 such a value was *not used before* wherever REDCap
  confined the read, and the audit logged nothing. When the data table cannot
  be read, a value the user's own group does not hold answers *could not
  check* for a user in a group, never *not used before*.
- **`when` decides whether this record's value is checked**; the other records
  are searched whatever their own `when` says. With event and instance
  references on, a `when` may read another event or instance and use
  `references` bindings. Branches chosen by such a `when` are checked live
  only for a signed-in user who may read the forms it reads; on a survey the
  audit and the scan check them.
- Works on Text, Notes, dropdown, radio, yes/no, true/false, SQL and slider fields;
  composes with the other modes on the same field.

## Dynamic choice filtering — the `@UVCHOICES` tag

REDCap's `@HIDECHOICE` hides options **statically**; `@UVCHOICES` shows or
hides individual options of a **radio, dropdown or checkbox** field based on
the live values of other fields — a country → region → site cascade in one
field instead of one near-duplicate field per country:

```text
@UVCHOICES={"when":"[country]='1'","show":["101","102","103"]}
@UVCHOICES={"when":"[country]='2'","show":["201","202"]}

@UVCHOICES={"when":"[legacy_entry]<>'1'","hide":["9"]}

@UVCHOICES={"when":"[pilot(1)]='1'","show":["s01","s02"],
            "message":"Only pilot sites during the pilot phase.","blockSave":"hard"}
```

- **JSON form only.** Exactly one of `show` (whitelist — every other code of
  the field hides) or `hide` (blacklist) per tag, plus optional `when`,
  `message`, `blockSave`, `caseSensitive` and `references`. Codes must exist in the field's own choice list — an
  unknown code is a configuration error naming the real codes, and so is a
  `hide` of every code, which would leave nothing to pick (hide the question
  with branching logic instead), also where REDCap's own `@HIDECHOICE` or
  `@SHOWCHOICE` takes the others away. Write a code with a decimal point in
  quotes: `1.10` without quotes is the number 1.1, and is refused where the
  field has both codes. A `when` may read the field itself, such as
  `[symptoms(0)]='1'` on the `symptoms` checkbox. A list holds up
  to 10,000 codes, so the field's own list is the limit in practice. Up to
  2.3.0-rc.2 the limit was 200, which left a 600-site list whose region holds
  250 sites impossible to write either way.
- **Branches like every other mode.** Repeat the tag with different `when`
  conditions (plus at most one without, as the fallback). A condition that
  compares a dropdown, radio, yes/no or true/false field with a text that is
  none of its codes, such as `[country]='Cameroon'` for the code 1, is never
  true; a user with design rights gets a warning with the codes under the field,
  and the rule stays on. Exactly one true
  condition filters; none (and no fallback) shows everything; more than one
  true is a visible conflict — the filter is **not** applied and the save is
  never blocked on a configuration problem. Conditions may reference fields on
  other instruments; the server reads their saved values. A comparison of such
  a field with a fixed value reaches the page as its answer only, true or
  false. A comparison with a field on the form needs the saved value on the
  page to follow what is typed: a user with REDCap rights to the other
  instrument gets that value. On a survey, or without those rights, the value
  is withheld and the rule is deferred, every branch of the cascade with it:
  the field shows all its choices, and a staff form says that the rule is not
  being checked there and is checked after the save. Where a person may not open
  the form a condition reads, the page source and the messages give words in
  place of the condition, since the condition beside its answer is the saved
  value. Up to 2.4.0 the page got the answer worked out from
  the saved values when it opened, which let a user who chose the live value
  find out the withheld one. On a survey shown one
  section per page, a condition over a field of an earlier page reads its saved
  answer in the same way.
- **A hidden selection is never cleared.** If the stored/selected choice
  becomes hidden (the user changes the country after picking a site), the
  module keeps it visible — dropdowns keep the option in place, greyed and
  marked `data-uv-stale`, but still enabled so the browser submits it —
  flags the field invalid with your `message`, and applies `blockSave`
  (off/confirm/hard). Without a `message` the line names the choice and says
  what to do: pick another, untick the box, or, for a field that cannot be
  changed on this page, tell the study team. Silently erasing an entered value is the one thing this
  mode refuses to do; fix it by picking one of the shown choices.
- **Out-of-list values are out of scope.** A value that is not in the field's
  choice list at all (e.g. a missing-data code like `-99`) is never flagged.
  Nor is a project Missing Data Code that is also one of the field's codes: the
  page and the server both leave such a dropdown or radio field alone, and such
  a box of a checkbox field.
- Works on radio, dropdown and checkbox fields; **not** yes/no, true/false,
  sql, or matrix fields (matrix rows render different markup — the tag is
  refused there rather than half-working). Dropdown filtering physically
  removes and re-inserts `<option>`s because Safari ignores CSS hiding on
  options. Configure via field annotation only in this version.
- **Enhanced survey choices.** On a survey with "Enhanced radio buttons and
  checkboxes", REDCap draws each choice again as a button and hides the
  original list. A filtered choice hides its button as well, and showing it
  again never brings the original list back beside the buttons. Up to
  2.3.0-rc.2 the buttons stayed clickable. On any form the filter gives back
  only the display it took away, so an option row that REDCap or a script hid
  stays hidden.
- **Audited on form saves; imports and API writes through the scan.** A form or
  survey save that lands a hidden choice (under `blockSave` `off`, after "Save
  anyway", or in a race between two users) is logged by the post-save audit as
  `type: choices`, `reason: hidden-choice`. Whether that audit runs for Data
  Import Tool and API writes depends on the REDCap version (see the coverage
  caveat above): on REDCap 17.0.6 a Data Import Tool import left no entry. The
  Validation scan reads the saved values whatever wrote them, so run it after
  an import.

## Dates within a window — the `@UVWINDOW` tag

REDCap's date validation takes a fixed minimum and maximum and only warns.
`@UVWINDOW` checks a date against a window counted from another date of the same
record, from today or from a fixed date, or against a calendar period, and/or
that it is not after today or not before it:

```text
@UVWINDOW={"from":"[visit_date_bl]","window":[21,35]}
@UVWINDOW={"from":"[dob]","window":[0,null],"notFuture":true}
@UVWINDOW={"from":"[dose_given_at]","window":[0,6],"unit":"hours","blockSave":"hard"}
@UVWINDOW={"notFuture":true}
@UVWINDOW={"notPast":true}
@UVWINDOW={"from":"today","window":[-7,0]}
@UVWINDOW={"period":"month","offset":-1}
```

- **JSON form only.** `window` is `[earliest, latest]` in whole units from the
  `from` date, both ends included, up to 36,500 units either way; `null` leaves
  an end open and negative bounds count back. `unit` is `days` (default),
  `weeks`, `months` or `years`, and also `minutes` or `hours` on datetime
  fields; it applies to a `window` only. `from` is a field, `today`, `now` or a
  Y-M-D date. `period` (`week`, `month`, `quarter`, `year`) is the period holding
  today or the `from` date, moved by `offset`: a whole number of periods, or
  `[first, last]` (`[-3,-1]` is the three periods before), up to 1,200 either
  way. Weeks start on Monday unless the
  project setting "First day of the week for @UVWINDOW" or `weekStart` says
  Sunday. Optional `when`, `message` (a text, or a map of language ids to
  texts), `blockSave`, `caseSensitive` and `references` (with event and
  instance references on). With "Enable arithmetic in conditions" on, `when`
  may use `+ - * /` and `abs()`; `from` takes no arithmetic.
- **Judged on the day it was saved.** A part counted from today or now, a period
  without `from`, and `notPast` are judged on the form only for a new or changed
  value, and after saving against the day REDCap's log shows the value was
  saved; a value the log does not show is reported as not checked. `notFuture`
  uses the save day after saving too; on the form it still flags a saved date
  after today, and a saved date that passes shows no "OK". Use them for
  timeliness; count clinical windows from a date in the record.
- **Date fields only:** Text fields with date, datetime or datetime-with-seconds
  validation, in any display format. The `from` field must be the same kind of
  date. The message names the allowed dates in the field's own format.
- **Today is the server's date.** The page gets the server clock and moves it
  forward while it stays open, so a wrong computer clock cannot accept tomorrow's
  date and a form left open past midnight moves to the next day. A computer clock
  set forward or back while the form is open changes nothing; where the page
  cannot tell a clock set forward from a computer that slept, a date the two
  readings judge differently is not checked on the page, staff see why, and the
  post-save audit, which reads the server clock, judges it. The project setting **Time zone for
  @UVWINDOW "notFuture"** sets the time zone, when it differs from the server's.
- **Blank checks nothing.** A blank field is not checked, and a date still
  being typed shows no verdict. A blank `from` date leaves the window part
  unchecked; `notFuture` and `notPast` still apply. A field or a `from` date
  marked with a Missing Data Code counts as blank.
- **Other forms and events.** A `from` date on another form is read when the page
  opens and the window part is advisory (it never blocks); `notFuture` and
  `notPast` keep their `blockSave`. On a survey, or for a user without rights
  to that form, the value never reaches the page: the browser checks only
  `notFuture` and `notPast`, and staff see a grey line saying the window is
  not checked on this page and that a date outside it is logged after the
  save (no line in quiet mode). To check the window live for every signed-in
  user, list the `from` field in the project setting "Shared reference
  fields" (see [Keeping data entry fast](#keeping-data-entry-fast)), also where
  the `from` is written with an event; a survey is never sent it. With event and instance references
  enabled, `from` may name another event: `[baseline_arm_1][visit_date]`. Its
  window part is advisory on the page, and `notFuture` and `notPast` keep their
  `blockSave`. A
  `when`, or a branch selector, that reads a value from another form or event
  makes the whole rule advisory, `notFuture` and `notPast` included. On a multi-page survey, put the `from` field on the same page as the date it
  anchors, or the window is checked only after the save.
- **Audited.** The post-save audit logs `type: window` with reason
  `window-early`, `window-late`, `future` or `past`, and saving the `from` date's form
  re-checks the windows counted from it. The Validation scan reports the same
  findings. A reason given under `@UVJUSTIFY` on the field lets a date that
  breaks this rule be saved; the audit and the scan report it as saved with a
  reason. Configure via field annotation only.

## Values that must already exist — the `@UVEXISTS` tag

REDCap can check that a value has the right shape, not that it refers to
something that is real. `@UVEXISTS` checks, as the value is entered, that it is
already saved in the project: a record ID, or a value of another field such as
the specimen ID on the collection form.

```text
@UVEXISTS=record
@UVEXISTS=[specimen_id]
@UVEXISTS={"in":"[specimen_id]","event":"enrolment_arm_1","scope":"dag",
           "match":{"site_code":"[site]"},"blockSave":"hard"}
```

- `in` is `record` (a record ID of this project) or one field reference (a value
  saved in that field, in any record). `event` looks in one event, by its unique
  name. `scope` is `project` (default), `dag` (records of the same Data Access
  Group; records in no group form one group) or `event` (the event of the entry
  being checked). `match` looks only at saved entries whose target field equals
  a field of this record, `{"target":"[field of this record]"}`, up to 5 pairs;
  the target values must sit in the same entry as the searched value (one event
  row, or one repeat instance with its event row). Optional `when`, `message`,
  `blockSave`, `caseSensitive`, `surveys`, `project`, `return`, `where` and
  `whereMessage` (below). `when` reads fields of this entry only, with no
  event or instance references even where the project turns them on, and the
  tag takes no `references`. With "Enable arithmetic in conditions" on, `when` and `where`
  may use `+ - * /` and `abs()`.
- **Comparison of stored values.** Trimmed, with A-Z letter case ignored
  (`sp-1` finds `SP-1`) unless the rule sets `"caseSensitive":true`. When the
  searched field holds numbers (an integer or number Text field, a calc or a
  slider), values compare by value: `7` finds `007`. A date is compared as
  REDCap stores it (Y-M-D), whatever format the field shows, so the searched
  field and the field itself must be stored the same way: both dates, both
  datetimes to the minute, both datetimes to the second, both times of the same
  precision, or neither a date nor a time. Two number fields must use the same
  decimal mark. Dropdown and radio values are compared by code.
  `@UVEXISTS=record` never finds the record being edited.
- **Reads only the records that hold the value.** The module asks its value
  index which records hold the value searched (in any spelling the rule
  accepts), confirms them against the data table, then reads those records
  through REDCap and judges them. A *not found* reads no record. Where the
  index cannot answer, the module reads the searched field's rows of every
  record from the data table; where that cannot be read either, the searched
  fields of every record through REDCap, as before. A lookup in another
  project (`"project"`) reads that project's index and data table the same
  way, once the project has agreed to answer; a survey lookup with `where`
  skips the index
  (see [Lookups on large projects](#lookups-on-large-projects-the-value-index)).
- **`in` on this form.** When the searched field is on the tagged field's own
  form, the page sends what that field holds now, and the record being edited
  counts with that value, as it will once saved: a household head who types
  the same ID in both fields is *found*. A rule with `match`, `where`,
  `return` or `event` answers *could not check* when only the record being
  edited holds the value, and the post-save audit decides.
- **Asked on change, not per keystroke.** The page asks the server when the value
  is entered or changed, and once when the form opens. Typing clears the
  previous answer, typing in a text field a `when` condition reads included.
  The answer is *found* (green), *not found* (red, enforced per `blockSave`) or
  *could not check* (amber, never blocks): a failed read or a `match` field that
  is blank on another form answers *could not check*. So does a lookup over
  the limit on new values (see `@UVUNIQUE` above), and a field of more than
  50,000 saved values whose value index is not built yet.
- **Save never asks the server.** Save goes by the answer the page has: a
  *not found* is enforced and a *found* lets the save through, however old the
  answer. A value typed and saved at once is asked as Save re-judges the
  field, and only then does the save wait, with no dialog, for at most 1.5
  seconds (system setting **Live lookups: how long a save waits**). It goes on
  by itself when the answer lands. With no answer by then the value counts as
  *could not check* and the save goes through.
- **Branches.** With several `when` branches, the page sends the values its
  conditions read, so the server answers from the branch the page is enforcing,
  also on a record not saved yet. The server folds the conditions as the page
  does first, as for `@UVUNIQUE`: a value sent for a field on the page counts
  only where the page reads it live, never against a saved field the user
  cannot read. A rule whose conditions name another event or instance gets no
  live answer.
- **The page config does not say where the rule looks.** `in`, `event`, `scope`,
  `match` and `where` stay on the server, which reads them from the stored rule.
  One exception: when the searched field is on the tagged field's own form,
  the page is given its name, since it must send that field's value with the
  lookup (see "`in` on this form"). The field is one the person filling in
  the form sees anyway; a field of another form, event or project is never
  named. On a
  survey a misconfigured rule shows only a general notice, and the "no access"
  reason staff see does not name a form or field.
- **Who gets an answer.** Signed-in users are answered only about a field of
  the form they have open, and only when they may open
  every form the lookup reads (the tagged field's own form, the searched
  field, the `match` fields, the `where` fields and the fields `return` copies
  from; a record-ID lookup without `where` needs no extra form), and at most 120 values a minute that the
  session has not asked about before, shared with `@UVUNIQUE`. A user in a Data Access Group may check
  only records of their own group; they learn whether a value is saved in
  another group, never which record holds it. Staff in no group see the record the value
  was found in; staff in a group see it only when it is in their group. A
  record-ID lookup never names a record.
- **Data Access Groups.** REDCap may confine a group user's reads to their own
  group, but not the module's read of the data table. A value saved nowhere is
  therefore *not found* for a user in a group too, and the post-save audit
  logs it as a violation. A value saved only in another group is *found*,
  without naming the record. A rule with `match` or `where` is judged only on
  the entries of the user's own group: when the value is saved in another
  group and no entry of their own passes, the answer is *could not check*,
  never *found* or *saved, but filtered*, which would tell them what the other
  group's entry holds. This holds whether or not REDCap confines the read. A
  rule with `return` copies values from the user's own group only. When the
  data table cannot be read, a *not found* from a rule
  that looks across groups is kept only when the module sees records of other
  groups in the same request; otherwise the answer is *could not check*.
- **Surveys: opt-in, and never on an Identifier.** `"surveys":true` enables the
  check on surveys, answered as found / not found only, under the survey
  throttle. It is refused when any field the lookup touches is an Identifier
  (the field, the `match` fields, the searched field, the `where` fields, or the
  record-ID field for a record-ID lookup), and when the Identifier flags cannot
  be read. The tagged field must be on the survey being filled in: a field of
  another instrument that is sometimes a survey gets no answer from that
  survey's link. Where the value index cannot answer, an `@UVEXISTS` answer costs a
  read of the searched field (from the data table, or through REDCap when
  that cannot be read, narrowed or not), so survey lookups may cause
  at most 60 such reads a minute per project; past that they answer *could not
  check*, which a survey shows as nothing. A survey `@UVUNIQUE` lookup asks
  that budget before any read but the index's (up to 2.4.0 a filtered export
  ran first, for every request). Every survey lookup, `@UVUNIQUE`
  and `@UVEXISTS` together, also counts in the survey throttle: 30 a minute per
  browser session, and per project 600 a minute for callers with no session or
  a session less than a minute old, and 6,000 for older sessions. Up to
  2.3.0-rc.2 a caller who dropped the session cookie on every request was
  counted in the 6,000. Of the 600, one network address may spend 300, so a
  single machine cannot use up the budget all respondents share; behind a
  reverse proxy that hands REDCap its own address for every caller, the 300
  is the cap. An `@UVUNIQUE` or `@UVEXISTS` request from a caller who is not
  signed in is counted before the module reads any rule, whether or not it is
  then answered. A throttle that reaches its limit writes one
  `uv-throttle-limit-reached` row to the module log per minute, with the tier
  and no address. While a count cannot be kept, the project's or the
  address's, a caller who is not signed in gets no answer (the page shows
  nothing and the save goes through), and the module log gets one
  `uv-throttle-storage-unavailable` row a minute.
- **Audited.** The post-save audit logs `type: exists`, reason `not-found`
  (`filtered` for a value saved only in entries that fail `where`).
  Saving the form that holds a `match` field checks the lookup again. The
  Validation scan reads the searched field once per rule per scan request and
  checks every record against it; a rule with no `match` and no `where` is
  read from the data table in one statement, with no export of the records. A lookup that cannot be completed is reported
  as a rule problem, never as a pass. A scan confined to one Data Access Group
  does not evaluate a rule that looks across groups (`scope` other than `dag`)
  and says so. A durable scan with `@UVEXISTS` rules claims coverage through its
  change fence only when no record changed during the run: an answer depends on
  other records, which the catch-up does not re-check.
- **Another project.** `"project":412`, or an alias such as `"project":"lab"`
  that this project's settings map to a project id, looks in another project on
  the same server. `in`, `event` and the `match` targets then name that
  project's fields and events. Three parties must agree. An administrator turns
  on "@UVEXISTS in other projects". The searched project enables the module and
  lists this project under "Projects that may look up values here", with the
  fields it may search or filter on and who gets an answer (only users with rights to those
  fields there, confined to their group there; or any signed-in user of this
  project, found / not found only, with no Identifier searched). Surveys are
  answered only when that project also allows it. Until its agreement
  passes, every problem shows one setup error and nothing of that project is
  read. Its record is never shown, unless a rule copies `record` and the
  agreement lists it. Each lookup, answered or refused, leaves a
  `uv-exists-probe` line in that project's module log, with the value as a
  keyed hash under its key. At most 30 lookups a minute per browser session
  into one project. One project answers at most 1,200 a minute for signed-in
  data entry, another 1,200 for post-save checks and scans, and 120 for survey
  respondents (one Control Center setting gives both 1,200 counts, and another
  the 30 a minute per session; the 120 for surveys is fixed), so one kind of
  caller cannot use up another's. Over any of them the answer is *could not
  check*, and the searched project's log gets one "throttled" line a minute.
- **Copy fields of the entry found (`return`).**
  `"return":{"lab_site":"[result_site]","record":"[source_record]"}` writes
  fields of the entry the lookup found (`record`: its record ID) into fields of
  this form, up to 10, from the same record, event and instance as the match.
  The rule owns them: found fills, *not found*, a blank value or a false
  `when` empties, *could not check* leaves them. Each must be `@READONLY` or
  `@HIDDEN` (or the `-FORM` form) on the data-entry form; a field a person
  could type into is refused. A *found* answer is asked again when the field
  is judged 30 seconds or more after it, since the entry it copies from may
  have changed; Save never asks and goes by the answer it has. Several entries with
  different values copy nothing and an amber line says so; a user in a Data
  Access Group gets values only from their own group. Fields left this way
  keep what they hold only while it goes with the value in the field: once
  the value is changed and the lookup copies nothing, the page empties them,
  and the save empties fields that hold the values of none of several
  disagreeing entries. The page fills the
  fields for a user who may open every form the lookup reads, and the
  post-save audit, checking the same rights, writes the values that differ as
  the person who saved (the project setting "@UVEXISTS returned values" turns
  that write off; a survey respondent's save writes nothing). It writes only
  into a form that person may change ("View & Edit" or "Edit survey
  responses"): saving the form of a `match` field with read-only rights to the
  form the rule fills leaves its fields, and a rule problem says why. On a
  locked form, a locked record, or a form the user may only read, the page
  fills nothing; when the entry found now holds other values, an amber line
  says so. An import fills nothing, since REDCap runs no save hook for a Data
  Import Tool import (REDCap 17.0.6): the Validation scan reports a copied
  field that the next save would change as "Returned value out of date". The setup is
  checked when the rule is saved: copied fields hold one value on the form of
  `in` or a form that does not repeat (in every event the entry can be found
  in), each field here can hold what the field there holds (choice codes, kind
  of date, decimal mark and places, validation), an Identifier goes only into
  an Identifier. Refused with `"surveys":true`, and on every field when the
  same tag is written on several fields, since each would fill the same
  fields. Another project must list
  the fields it lets others copy, under "Only users who have rights"; its
  probe log then names the fields the rule copies and, when values were
  handed over, the record they came from.
- **Only entries that meet conditions (`where`).**
  `"where":"[consent]='1' and ([status]<>'3' or [withdraw_date]>[coll_date])"`
  accepts the value only when the entry that holds it meets the condition. The
  condition takes the language of `when` (`and`, `or`, `not`, parentheses) and
  tests up to 10 fields of the entry found, against fixed values or each other;
  `match` stays the way to compare with this record. A value saved only in
  entries that fail it gets its own answer for staff (`whereMessage`, or "This
  value is saved, but not in an entry that meets this rule's conditions."),
  enforced as *not found*; a survey shows the plain *not found*. The audit
  reason is `filtered`. The `where` fields are fields the lookup reads, for
  rights, survey Identifier checks and another project's agreement, and must be
  on the form searched or a form that does not repeat, in every event the entry
  can be found in. The condition stays on the server, and a survey page does not
  get `whereMessage` either. In a project with arithmetic on, `where` takes it
  too (`"where":"[ga_weeks] * 7 + [ga_days] >= 259"`, see
  [Arithmetic in conditions](#arithmetic-in-conditions--opt-in)); an entry that
  holds the value and whose `where` cannot be worked out makes the lookup
  unknown, never *not found*, so it holds no save.
- Works on Text, dropdown, radio and SQL fields; composes with the other modes on
  the same field (for example `@UVEXISTS` with `@UVUNIQUE`). Configure via field
  annotation only.

## Numbers within plausible limits — the `@UVRANGE` tag

REDCap's number validation takes one minimum and one maximum and only warns.
`@UVRANGE` checks a number against two levels of limits: a usual range, outside
which the value is unusual, and a plausible range, outside which it is a typing
slip:

```text
@UVRANGE={"soft":[12,17.5],"hard":[3,25],"unit":"g/dL"}
@UVRANGE={"soft":[null,140],"softBlock":"off","hard":[40,250],"unit":"mmHg"}
@UVRANGE={"soft":[12,15.5],"hard":[3,25],"unit":"g/dL","when":"[sex]='2'"}
```

- **JSON form only.** `soft` and `hard` are `[low, high]`, both ends included;
  `null` leaves an end open, and the soft limits must lie inside the hard ones.
  Outside `soft`, the note is amber and `softBlock` decides (`off` or `confirm`,
  default `confirm`). Outside `hard`, or not a number, the note is red and
  `hardBlock` decides (`confirm` or `hard`, default `hard`). `blockSave` and
  `references` are refused. Optional `unit`, `when`, `message` (a text, or a
  map of language ids to texts) and `caseSensitive`. With "Enable arithmetic
  in conditions" on, `when` may use `+ - * /` and `abs()`; the input keys
  (`sex`, `age`, `by`, `measured`) take no arithmetic.
- **Number fields:** Text fields with no, integer or number validation
  (including comma decimals), calc fields and sliders. A calc field and a
  read-only field never block a save.
- **Exact.** Limits and values are compared as decimals, digit by digit, so
  `17.50` equals `17.5`, and a limit is kept exactly as written, quoted or not.
  `1.5E1` is 15, as REDCap's number validation reads it. Thousands separators
  and units typed into the box are not numbers. Blank checks nothing, and so
  does a missing data code (`UNK`, `-99`).
- **Branch by group.** Several `@UVRANGE` tags with `when` give different
  limits by sex, age group or anything else on the form. Tags that name
  different growth references on one field all apply, and the worst result
  decides.
- **The note waits.** It appears when the field is left, not while a number is
  being typed.
- **Audited.** The post-save audit logs `type: range` with reason `soft-low`,
  `soft-high`, `hard-low`, `hard-high`, `not-a-number` or, for a growth
  reference, `not-positive`, `plausible-low` or `plausible-high`, whatever
  `softBlock` says; a growth finding carries its reference, and its z-score
  only where values are kept raw (a raw audit log, a scan that stores raw
  values). The Validation scan
  counts the same findings; its report (see below) labels them "Unusual
  value", "Implausible value", "Not a number" or "Not a positive measurement",
  with the limits in the detail line. A reason given under `@UVJUSTIFY` on the
  field lets a value that breaks this rule be saved; the audit and the scan
  report it as saved with a reason. Configure via field annotation only.
- **Growth references.** With `reference`, the limits apply to the value's
  z-score for the child's sex and age (or length or height), computed the way
  WHO's own software computes it:

  ```text
  @UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-3,3],"hard":[-6,5]}
  ```

  The `hard` limits -6 and 5 are the ones WHO's software uses to flag a
  weight-for-age z-score as implausible. In a nutrition programme, where an
  extreme value may be a real child, add `"hardBlock":"confirm"` so staff can
  save it after a second look.

  The WHO 2006 standards (`who-wfa`, `who-lhfa`, `who-bfa` and `who-hcfa`
  from birth to 5 years; `who-acfa`, `who-ssfa` and `who-tsfa` from 3 months
  to 5 years; `who-wfl` 45 to 110 cm and `who-wfh` 65 to 120 cm) and the WHO
  2007 reference (`who2007-wfa` 5 to 10 years, `who2007-hfa` and
  `who2007-bfa` 5 to 19 years) ship in `data/references`
  under WHO's GPL-3 licence. An administrator adds others, such as CDC 2000, in
  a folder named in the module's system settings; `data/references/README.md`
  explains how, and `data/references/convert.php` turns a published LMS table
  into the module's format, and `convert.php --check` prints one z-score from
  it to compare with the source. A measurement at or below 0 is implausible
  (`not-positive`). Blank inputs, an unknown sex code and an age outside the
  reference check nothing; staff see why, and the post-save audit logs it as
  not evaluated. `"plausible":[0.5,30]` judges the value in the reference's
  unit when there is no z-score, and `"measureScale":0.001` reads grams
  against a reference in kg.
  `"measured":{"field":"[measured]","lying":"1","standing":"2"}` makes
  WHO's 0.7 cm correction for a length measured standing or a height
  measured lying, on length/height-for-age, weight-for-length and
  weight-for-height, as WHO's software does. Sex codes match without regard to letter case
  unless `caseSensitive` is true. A limit the reference can never pass
  (some rows give no z-score beyond a point: a CDC-style BMI row with L -2 and
  S 0.13 gives none above 3.85) is a configuration error that says which value
  to use. The inputs may sit on another form,
  or in another event with event and instance references on. A survey, and a
  user without rights to that form, are not sent those values, and staff see
  a note that the z-score is checked when the record is saved. An input
  listed in the project setting "Shared reference fields" is sent to every
  signed-in user's data-entry form (never a survey).
- **Returning the z-score, the percentile, the bounds or a reference value.** A growth rule can write
  what it worked out into Text fields of the same form, so the result is on
  the record and in exports:

  ```text
  @UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"hard":[-5,5],"return":{"z":"[wfa_z]","lower":"[wfa_low]","upper":"[wfa_high]","range":"[wfa_range]"}}
  ```

  For a boy of one year weighing 9.6 kg the fields read `-0.04`, `7.8`,
  `11.9` and `7.8 to 11.9 kg`. `z` is the z-score, `lower` and `upper` the
  smallest and largest measurements, written with `decimals` (default: the
  decimals of the measured field), that pass the low and high limit of `soft`
  (`"returnLimits":"hard"` takes the hard limits), and `range` the two as text
  with the reference's unit. With `"measureScale":0.001` (grams typed into a
  table in kg) the bounds are in grams, and `"unit":"g"` names the unit in
  `range`. `percentile` writes the percentile of the measurement (one
  decimal, `percentileDecimals` 0 to 3 changes it), `valueAtZ:-2` the
  measurement at a z-score of -2 and `valueAtPercentile:97` the one at the
  97th percentile; for the same boy `48.3`, `7.7` and `11.8`. Give up to 16,
  each its own field and each key once. A rule that returns only `z`,
  `percentile` and values at a z-score or percentile needs no limits, and
  `decimals`, `returnLimits` or `percentileDecimals` on a rule that neither
  returns nor shows in a page table anything they shape is refused. The page fills the fields as it opens and after each
  change; a save of the form or the survey fills them again, writes only the
  fields that differ, and judges every other rule after that write. An import
  or an API write does not: REDCap does not run the module's save hook for a
  Data Import Tool import (REDCap 17.0.6), so the fields keep what they held.
  The Validation scan reports a returned field that holds something other than
  the saved inputs give as "Returned value out of date"; open the form and save
  it to write the current values.
  A field with nothing to report (sex blank, age outside the reference) is
  emptied. The rule owns its fields, so each must be `@READONLY` or `@HIDDEN`
  on the form and on the survey page (the `-FORM` and `-SURVEY` forms count);
  a field a person could type into is refused. Two references
  on one field each fill their own fields, the same tag with `return` on two
  fields is refused on both, and a rule that returns values may not read a
  returned field. The project setting "@UVRANGE returned values"
  turns the save-time write off, and the scan's comparison with it. The save
  writes only into a form the person who saved may change, and a locked form
  or one the user may only read is not filled on the page.
- **A growth chart and a table on the form.** `show` draws the reference's
  curves with this visit's point under the field, and a table under them,
  on the page only:

  ```text
  @UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-2,2],"hard":[-5,5],"show":{"chart":{"lines":{"percentiles":[3,15,50,85,97]},"bands":true},"table":true}}
  ```

  The chart draws up to 9 percentile or z-score curves (by default 0 and
  each of the rule's limits), shades the `soft` range with `bands`, and marks
  this visit with a point, or an arrow at the edge when it lies outside. On a
  table read by `round` or `floor` the point sits at the row the check reads,
  so it falls on the side of a curve the verdict gives. The chart fits the
  field's cell, 320 to 640 pixels wide, under a heading with the reference,
  its source, the sex and a legend. The SVG has a title and a description that
  state the reference, the value, the z-score and the percentile. The server
  builds the curves (`php/GrowthCurve.php`), within half a unit of the
  312-unit-tall plot of the exact ones at every row the check can read, at the
  narrowest window, and at most 5,000 points; the browser moves only the point
  when the value changes. `"y":"z"` draws z-scores, `span` fixes the ages
  shown, the age axis counts months, years, or the `chartUnit` of the
  reference's `index.json` entry (weeks for a reference by gestational age),
  and `"table"` shows this visit's age, value, z-score and percentile, or any
  value `return` takes (`columns`), or the reference's own values every `step`
  (`"rows":"curve"`, one copy per page for fields with the same table). A rule
  that only shows needs no limits. The labels, the axis title's `{unit}` word
  and the sex words may be per-language maps; the module's other words are
  English. The box is open on data entry and closed on surveys unless `open`
  says otherwise. A page shows at most 4 sets of curves and tables of
  reference values (`pageCharts` in `index.json`); past it, staff see why and
  the check is unchanged. A `span` the reference does not cover, a table of
  more than 100 rows over a reference with no `span`, or a sex saved blank
  leaves that part off with a note to staff, never a configuration error.
  Nothing shown is saved. The chart is built with DOM calls, never
  `innerHTML`, and styled with SVG presentation attributes and each element's
  `style` object, never a `style` attribute, so a strict `style-src` policy
  does not block it.

## How far a number may change — the `@UVDELTA` tag

`@UVASSERT` can say that a weight is not below the previous one. It cannot say
how far the weight may move. `@UVDELTA` compares a number with an earlier value
and flags a change larger than its limit:

```text
@UVDELTA={"vs":"previous-event","maxPct":10,"unit":"kg"}
@UVDELTA={"vs":"[weight_screening]","max":5,"unit":"kg","blockSave":"confirm"}
@UVDELTA={"vs":"first-event","maxPct":15,"direction":"down"}
@UVDELTA={"vs":"previous-instance","max":0,"direction":"down"}
```

- **JSON form only.** `vs` names the earlier value: `previous-event`,
  `previous-instance`, `first-event` or `first-instance` (this field there), or
  any one field reference such as `[weight_screening]` or
  `[baseline_arm_1][weight]`. The shorthands and a reference to another event
  or instance need event and instance references on. `max` limits the change in
  the field's unit and `maxPct` as a percent of the earlier value; give one or
  both. `direction` (`both`, `up` or `down`) says which changes the limits
  apply to. `previous` (`nearest`, the default, or `adjacent`) says which
  entry a previous event or instance is. Optional `unit`, `when`, `message` (a
  text, or a map of language ids to texts; a message of spaces counts as none,
  so the module's own sentence is shown), `blockSave`, `caseSensitive` and
  `references` (with event and instance references on). With "Enable
  arithmetic in conditions" on, `when` may use `+ - * /` and `abs()`; `vs`
  takes no arithmetic.
- **Number fields:** Text fields with no, integer or number validation
  (including comma decimals), calc fields and sliders. The `vs` field must
  hold numbers too: a Text field with no, integer or number validation, a calc
  or a slider, whichever kind the tagged field is.
- **Exact.** The change is worked out as an exact decimal, and the percent test
  is `|change| × 100` against `maxPct × |earlier value|`, with no division and
  no rounding. A number with an exponent is written out in full, so `1e80`
  against `1e100` is a real change. A value longer than 4,096 digits written
  out is flagged as too long to compare: a red note under the field that holds
  the save as `blockSave` says, and reason `too-long` in the audit and the
  scan. Zeros that pad a number are not digits, so `000…0700` is 700 however
  many zeros come first. An earlier value that long is a rule problem, not a
  fault of the value typed. A limit is at most 64
  characters. Long numbers are charged to the record's evaluation budget in
  the audit and the scan. An earlier value of 0 has no percent, so `maxPct`
  does not apply to it; `"maxPct": 0` is refused for that reason (use
  `"max": 0` for "no change").
- **Nothing to compare with.** A blank value, a blank earlier value and a
  missing data code on either side check nothing. On the first visit or the
  first instance there is no earlier value. A missing data code that is a
  number (`-99`, `999`) is read as the code wherever it stands: a measurement
  equal to it is not judged, as the value or as the earlier value, under
  `hard` too. Choose codes no measurement can take.
- **What it does not compare.** The limit is on the change between two
  entries, however long apart they are: there is no limit per day or per
  week. `vs` names another field or another entry, never the value this same
  field held before the save, so a correction typed over a saved value is not
  compared with what it replaced.
- **Not a number.** On a Text field with number or integer validation REDCap
  itself refuses `700kg`, so this tag says nothing about it. On a Text field
  with no validation nothing else does, so the tag flags a value that is not
  a number (`700kg`, `70,5`, `1 000`, digits of another script) with "This is
  not a number.", holds the save as `blockSave` says, and logs reason
  `not-a-number` in the audit and the scan. It does so on a first visit too.
  Give the field number validation where you can: REDCap then stops the value
  as it is typed.
- **The previous value.** `previous-event` and `previous-instance`, and a
  reference written with `[previous-event-name]` or `[previous-instance]`,
  compare with the nearest earlier event or instance that holds a value. A
  missed visit, a deleted instance, a measurement left blank and a missing
  data code are stepped over, so 70, a missed visit, then 170 is checked
  against the 70. The events are those of the arm that hold the form, and the
  instances are those that exist. When the value comes from further back than
  the entry right before, the note names the event or instance it compared
  with, the log entry carries it as `vs_found`, and the scan's detail line
  says "Compared with event 41, the nearest earlier entry that holds a
  value." (or "instance 1"; the event by its id). A survey page is told
  neither. A value that is there but is not a
  number stops the walk and is reported, never stepped over. With an instance
  as well, as in `[previous-event-name][weight][last-instance]`, the walk goes
  over the events and reads that instance at each. `"previous":"adjacent"`
  compares only with the event or instance right before, and checks nothing
  when that one holds no value; it is refused beside a `vs` that names no
  previous event or instance. `first-event` and `first-instance` name the
  first one, whatever it holds.
- **Checked at every event.** Each entry resolves its shorthand on its own, so
  the tag is checked at every event that holds the form, arm by arm. An event
  shorthand is refused when no arm has two events with the form, or when an
  event it names holds the form more than once (the form repeats there, or the
  whole event repeats); the refusal gives the shorthand's own event with an
  instance, `[previous-event-name][weight][last-instance]` or
  `[first-event-name][weight][first-instance]`, when one works from every
  event, and no example otherwise. An instance shorthand is refused unless the form repeats at
  every event that holds it. A reference that always names this same entry,
  such as `[event-name][weight]`, is refused. So is one that could not be read
  on any save of some entry: an event, named or not, that does not hold the
  `vs` form; an instance of a form that does not repeat where the reference
  lands (`[weight][1]` on a form held once); a relative instance
  (`[previous-instance]` and the like) at an event where the field's own form
  is held once; no instance of a form that repeats where it lands, unless it
  is the field's own row (its own repeating form, or a form of the same
  repeating event); and a relative event that finds no event from anywhere
  the field is entered. The refusal quotes the reference as written. When a
  reference is found that every event where the field is entered can read,
  the refusal ends with it; otherwise it lists the events and instances it
  tried and says none of those works. The search tries the event as
  written, the previous and first events (with another form, also the last),
  events named outright, and this event. It never offers the next event, nor,
  on the field's own form, the last event or a later visit named outright,
  since each compares with a later entry; this holds for the event as written
  too. For the field itself the instance must read an earlier entry where the
  event lands: `[previous-instance]` only at the field's own event,
  `[last-instance]` and an instance numbered after the first only at another,
  `[first-instance]` at either (tried last), and never `[next-instance]`, nor
  `[current-instance]` at another event. It offers nothing with the `vs` and
  direction of another `@UVDELTA` tag on the field when neither tag has a
  condition, or when both have one and the two could be true at once. Written
  back, two such tags without a condition are refused, and so are two whose
  conditions say the same thing, however written (keyword case, spacing,
  quote style, parentheses, the order of `and`/`or` members and of a
  comparison's sides aside, the order and grouping of a chain of `+` or of
  `*` too, and letter case when neither tag is
  `caseSensitive`). Two other conditions that are true at once are a runtime
  conflict, and the field validates nothing while both hold. Two conditions
  count as never true at once only when each tests one field, written
  without an event or instance (each checkbox box counts as its own field),
  for equality with a value, alone or as part of an `and`, and no value
  equals both as conditions compare values. For example, `[arm]='1'` and
  `[arm]='2'` qualify, while `[x]=1` and `[x]='01'` (numbers compare by
  value), `[x]='Yes'` and `[x]='yes'` (unless both tags are
  `caseSensitive`), `[v1_arm_1][x]='1'` and `[v1_arm_1][x]='2'`,
  `[cb(1)]='1'` and `[cb(2)]='0'`, and `[x]>0` and `[x]=1` do not. A tag
  without a condition is the fallback beside tags that have one, so the two
  may share a `vs`. A refused tag earlier on the field counts with the
  reference its own refusal suggests. A
  tag that failed to parse counts with the `vs`, direction and condition its
  JSON names, read with single or curly quotes as double quotes and without
  a trailing comma. Nothing is suggested beside it, and the refusal says to
  fix that tag first, when even that cannot be read, when the JSON names a
  key the tag does not take (letter case counts, so `When` is one), or when
  its `vs`, `direction` or `when` is not text or would be refused. A
  reference to another event or instance counts as read, since turning
  references on fixes it; a `{binding}` its `references` do not define
  does not, since the `when` is still refused with references on. So the
  suggestions for one field can be written back together. When the other
  tags hold every reference that
  would work, the refusal says so. An event is named outright only when every
  event of the field's form is in its arm: an event of another arm holds a
  value only for a record entered in both arms. Written by hand, such an
  event is accepted. A `vs` form designated at no event is said to be so.
- **When it blocks.** A `vs` field on the same page is read as it is typed, and
  the rule blocks as `blockSave` says (default `off`). The note waits while
  the person is still typing in a field the rule reads. An earlier value from
  another form, event or instance is read when the page opens, so that check
  shows a red note but never blocks. A user without rights to that form is
  not sent the value, and the note says the change is checked when the
  record is saved, unless the project setting "Shared reference fields"
  lists the `vs` field. A blank field shows no such note.
  A calc never blocks. A survey gets only a
  `vs` on its own page, which the page reads by name. When an action tag hides
  that field from respondents (`@HIDDEN-SURVEY`, or `@HIDDEN`, under `@IF`
  too), the note says only that the value rose or fell by more than allowed,
  and the limit: never the earlier value or the size of the change. Of a `vs` on another
  form, event or instance, a survey's page source names neither the field nor
  the event, not even in a configuration error.
- **Several comparisons.** Tags with different `vs` or different directions on
  one field all apply (5% from the previous visit and 15% from baseline). Tags
  with the same `vs` and direction need different `when` conditions.
- **Audited.** The post-save audit logs `type: delta` with reason `up` or
  `down` and the `vs` it compared with. Saving an earlier visit re-checks the
  visits that compare with it. Deleting an event or an instance runs no save,
  so the visits that compared with it are re-checked by the Validation scan
  only. After a form save, the next page tells the
  person who saved of a finding once, when they may read the field and the
  `vs` field (see "Notice after a save"). A value that is not a number is a finding on a
  Text field with no validation (reason `not-a-number`) and a rule problem on
  a validated field; an earlier value that is not a number is a rule problem.
  The Validation scan counts the findings as "Rose more than allowed", "Fell
  more than allowed", "Not a number" or "Too long to compare", with the limits
  in the detail line. A reason given under `@UVJUSTIFY` on the field lets a
  value that breaks this rule be saved; the audit and the scan report it as
  saved with a reason.
  Configure via field annotation only.

## Values entered once — the `@UVWRITEONCE` tag

Some answers are entered once and then left alone, such as a consent date, an
enrolment site or a baseline weight. REDCap's `@READONLY` stops everyone,
including the first entry. `@UVWRITEONCE` leaves the field open until its
first save of a value and locks it from then on:

```text
@UVWRITEONCE
@UVWRITEONCE={"roles":["Data manager"]}
@UVWRITEONCE={"roles":["Data manager","PI"],"since":"2026-11-01","message":"Ask the data manager to correct this date."}
```

- **Locked by the first save.** The first save of a value that is not blank and
  not a missing data code locks the field, whoever makes it. A blank or a code
  locks nothing, so a field marked "unknown" can still be filled in later.
  The lock does not wait for the form to be complete: a save REDCap accepts
  with a required field still missing locks what it wrote, a typing mistake
  included. A Notes value of several lines is one value, whatever line breaks
  the browser sent. A field the randomisation module fills is not a tested
  use: if REDCap logs the allocation in a row of its own that is not a data
  save, the audit and the scan do not see the allocation, and a later change
  of the arm is read as its first save, with no finding and no rule problem.
  Do not rely on the audit for a randomised field until it has been tried on
  your server.
- **Roles.** `roles` names the user roles whose members may still change or
  clear the value, by the name the User Rights page shows or by the unique
  role name, up to 20. Letter case does not matter ("STRASSE" matches
  "Straße", "ÉQUIPE" matches "équipe", and "İDARE" matches "idare"), though
  the dotless "ı" stays a letter of its own, so "dırector" is not "director".
  Invisible format characters such as a zero-width space
  are ignored, and a run of spaces counts as one. With PHP's intl extension a
  name typed with combining accents also matches one typed with composed
  letters; without intl the two spellings differ. Each is named in 1 to 150
  characters with no control characters, and not only of spaces no one can
  see; two spellings of one role count once. A name that is not a role of
  the project (misspelt, or the role was renamed or deleted on the User
  Rights page) opens the field for nobody: the field stays locked for
  everyone who holds none of the other roles, staff see a note that a role
  of the lock is gone, and the audit and the scan report it as a rule
  problem that names the role.
  A member's change moves the lock to the new value, and clearing it releases
  the lock. A user whose rights in the project have expired, or whose account
  is suspended, holds no role. An administrator who is not a user of the
  project holds none either, so the lock stops them as it stops everyone else.
  An administrator who views the project as another user ("View project as
  user") sees the page that user sees, and the audit judges that save by
  the user's roles, though REDCap's log names the administrator.
  REDCap's log names who saved but not the role they held. So the audit of a
  save writes down, for each save of a locked field it judges, whether its
  maker held one of the roles then, and every later audit and scan reads that
  note: a correction a data manager made stays theirs after they leave the
  role, and a role granted later excuses nothing. The note is a
  `uvalidate-writeonce-role` entry in the module's log: the field, the event
  and instance, the log time of the save, whether its maker held one of the
  roles (`held` 1 or 0) and a keyed fingerprint of all of it. It names who
  saved (`saved_by`) as the audit names users: the user name under
  `log-values` `raw` and `hashed`, a keyed hash under `none`. It holds no
  value. A save no audit judged (an import, an API call, a save made before this
  version, or any save while the module's log is off) has no note, and is
  judged by the roles its maker holds when the audit or the scan runs. The
  scan reads the notes and writes none. REDCap logs a field only when its value
  changes, so a member who wants to keep a value that someone outside the
  roles saved saves the field twice: another value, then that one.
- **`since`.** A date written YYYY-MM-DD, which starts at 00:00 in the
  project's time zone. Saves before then lock nothing, the value held at that
  moment is locked from then on, and the page locks nothing before that day.
  Use it when the tag is added to a project that already holds data.
- **`message`** replaces the note under a locked field and the scan's What is
  wrong sentence. It may be a map of language ids to texts. Without it the
  note reads "This value was saved once and is locked. It cannot be changed
  here."
- **Field types.** Text and Notes fields (dates included), dropdown, radio,
  yes/no, true/false, slider and SQL fields. Not a calc or a checkbox field,
  nor a field with `@CALCTEXT`, `@CALCDATE`, `@SETVALUE`, `@PREFILL` or
  `@DOWNLOAD-COUNT`, whose value REDCap writes again by itself, nor one with
  `@LANGUAGE-CURRENT-FORM` or `@LANGUAGE-CURRENT-SURVEY`, into which REDCap
  writes the language of the page, nor a field with `@RICHTEXT` or an
  ontology search (BioPortal, FHIR or any other service), whose widget keeps
  its own copy of the text, nor a field another rule returns a value to. One
  of those tag names inside another tag's quoted text, as in
  `@PLACEHOLDER="see @SETVALUE note"`, is text and refuses nothing.
- **On the page.** For everyone outside the roles the field keeps the value it
  opened with, with a short note under it. A text box is read-only, the radio
  buttons are disabled and their "reset" link hidden, the enhanced radio
  buttons take no clicks, the slider is disabled and its "reset" link hidden,
  and the date picker is kept
  from opening, with its button and REDCap's Today and Now buttons hidden.
  Nothing the form posts is disabled, since REDCap would then save the field
  blank: a dropdown or SQL field takes no clicks instead, and one whose saved
  code is no longer one of its choices gets that code back as an option. A
  change made with the keyboard or a script is undone, and the note says so.
  The lock touches only the field's own controls: a field embedded in its row
  keeps its own buttons, and a locked field embedded in another field's row
  has its links and buttons hidden there. A locked field that branching logic
  hides keeps its value: when REDCap asks to erase the hidden field's value
  and the person says OK, the lock puts the value back, the field stays
  hidden, and the save writes it unchanged. On a survey shown one section
  per page, each page locks the fields it shows. A survey respondent holds no role. When the user
  roles cannot be read the field is locked for everyone, and the note says the
  role could not be checked. When the saved value cannot be read the field is
  not locked; staff see a note saying so, and the audit still checks a change.
  Another rule on a locked field still shows its note. It holds the save only
  when it also reads a field of this form that the person can change, and
  only once that field has been changed on the page, a checkbox option by
  option. A calc, or a field with `@CALCTEXT` or `@CALCDATE`, stands for the
  fields it is worked out from on this event and instance, through other
  calcs too. The value each field opened with is read after REDCap's own
  start-up on the page, once its calcs, branching and action tags have filled
  their fields. So a field REDCap fills as the page starts (`@NOW`, `@TODAY`,
  `@DEFAULT`, `@SETVALUE`) counts only once the person changes it, and so does
  a field with `@READONLY` or `@HIDDEN`. A field with `@LATITUDE` or
  `@LONGITUDE` never counts, since REDCap fills it later, once the browser
  gives its position. A tag name inside another tag's quoted text, as in
  `@PLACEHOLDER="near @LATITUDE"`, is not read as the tag; outside quotes it
  is. A violation
  already saved when the page opened, or one between two locked fields, never
  holds it, whether the person clicks Save or presses Enter. A person's own
  first answer is locked as soon as it is saved, so after Save & Stay, or Next
  on a multi-page survey, going back finds it locked. The roles and `since`
  never reach the page.
- **The browser only.** The lock is put on when the page is built, and REDCap
  gives a module no way to refuse a save once it is posted. So these are not
  stopped: the Data Import Tool, the API and the REDCap Mobile App; a page
  opened before the value was first saved (a second tab, or a second person
  on the same record) and saved after it; a page opened before the `since`
  day and saved on it; a browser that did not run the module's script; a
  survey's Start Over; and the deletion of a form's data, of an event or of a
  repeating instance. Each is found afterwards from REDCap's log, by the
  audit of the next save of the form (or instance) that holds the field and
  by the Validation scan; a deleted repeating instance is found by the scan
  only, since no later save is of that instance. The module does not write the locked value back: the lock
  is worked out from the log, and a value put back on a wrong reading of it
  would replace real data. The person whose save went over a locked value
  is told on the next page REDCap shows them.
- **Audited.** The post-save audit logs `type: writeonce` with reason `changed`
  or `cleared`, plus `locked_at` and `changed_at`, and `locked_by` and
  `changed_by`, the users who saved the locked value and the one over it
  (keyed fingerprints of the names when the log keeps no record id; `locked_by`
  is absent when the value was locked by `since`). The scan counts the findings
  as "Changed after it was locked" or "Cleared after it was locked" and names
  when the value was locked. Each record and event is read on its own, back to
  the row REDCap writes when it makes the record, which names the record id
  field. That row is read as REDCap wrote it. An import writes the record id
  line first; REDCap 17 writes it last when a save of a form or survey makes
  the record, after the form's status line. The row counts when its record id
  line comes before every other Text or Notes value in it, or when that line is
  the row's last value, the row's description says it made the record
  ("Create record", "Create survey response"), and the value just before it
  belongs to a field that is not Text or Notes (the form status, say). A Notes
  value could hold a typed copy of the line; it cannot change the description,
  and a copy typed at its end follows the Notes line itself. A deletion of the whole record starts a new history, and so does an
  erase of all the project's records (Erase all data, or deleting every record
  when the project moves to production): every history starts after the
  newest one. A deletion of one form or one event at another event changes
  nothing. A deletion of one form's data at this event, or of this event, is
  read as a clearing of the fields it removed on the instance it names, by the
  person who deleted: a locked field among them is "Cleared after it was
  locked", and the other forms and instances of the event are read as before.
  The Data Access Group line REDCap writes among a save's values is read
  past. The check reports a rule problem, never a pass, for each of the
  following. A log that holds more rows
  of the record and event than are read (5,000 rows of the event, or 20,000
  of the record in all); a deletion of one form at
  this event whose row names the instance but not the fields (for that
  instance only); a deletion of this event whose row names no instance, a
  deletion of this event's data the log describes in no way the check knows,
  a deletion of one arm, a deletion at another event that the log does not
  describe as one form or one event, and in a project of several arms every
  deletion of the record, since the check cannot tell what it removed; a
  record whose log does not show it being made (one renamed while its saves
  stay logged under the old name, or one that came with a copied project;
  renaming the record id field after records exist does this to every record,
  since the rows that made them name the field by its old name); a
  record whose creating row has its record id line after a Text or Notes
  value, other than REDCap 17's last line above; a save the log names no event for (for the fields it names); a save the log
  does not spell out; a value the log never shows saved; and roles that cannot
  be read when a change needs them. The scan lists each record behind a
  problem of the record's own log (all of the above but a log, or roles, that
  cannot be read) as a finding with reason `not-checked`, at the field, event
  and instance it could not check, beside the rule problem that says why. It
  is an ordinary finding: the detail limit below bounds the list, a report
  past it says some findings were not kept, and only a person who may read
  the run sees it. The log lists a save's fields in the data
  dictionary's order. A Notes value typed to look like the log line of another
  field is caught when that field comes earlier in the data dictionary: from
  the first Text or Notes value before the line out of order, the row's values
  read as not spelled out. A row written before a field was moved breaks the
  order in the same way, and so may an import whose columns are in another
  order, so the fields after that point are rule problems for that save.
  Moving any field of a form after records exist, locked or not, can leave
  the Text and Notes values of the saves made before the move "not checked",
  the save that made the record included: in each save where a line comes out
  of the new order after a Text or Notes value, the values from the save's
  first Text or Notes value to its end read as not spelled out. A field of
  another type written before every Text and Notes value of the save is
  still read; the record id field does not count as a Text value here. A
  forged line that keeps the
  order can read as a save of that field. After the lock, a save by a person
  with no role moves nothing, so such a line gives at worst a false finding or
  a rule problem. Before the lock, or before `since`, it can stand for a first
  value that was never saved: the lock holds that value, and the next real
  save of another value is reported as a change. A person with no role could
  reach the same lock by saving that value first, so the line gives no one a
  value they could not have saved; the finding falls on whoever saved next,
  and the forged row stays in the log. Renaming a locked field after it holds
  data restarts its history when REDCap's log keeps the earlier saves under
  the old name. The page lock still holds the saved value, and the audit
  reports the field as a rule problem until a save is logged under the new
  name. An import or API change made after the rename, before any save of the
  field is logged under the new name, is read as the field's first save and
  is not caught. The tag takes no `when`,
  `caseSensitive`, `blockSave` or `references`, and a field takes it once.
  Configure via field annotation only.

## Values saved with a reason — the `@UVJUSTIFY` tag

Some values break a rule and are still right, such as a weight above the range
the protocol expected for a patient who really weighs that much, or a visit
outside its window because the clinic was closed. A rule that holds the save then leaves the person two choices, a wrong value
or an unsaved form. `@UVJUSTIFY` names a second field where the reason is
written. Once that field holds a reason, the field's broken rules no longer
hold the save, and the audit and the scan report those findings apart from
the open ones.

This is not REDCap's own "Require a reason when making changes" setting.
That setting asks for a reason on every change of a saved record and keeps
it in REDCap's logging. `@UVJUSTIFY` asks only while one of the module's
rules is broken, keeps the reason in a field of the form, and writes no
reason text to any log. A project may use both:

```text
@UVRANGE={"hard":[30,250]} @UVJUSTIFY={"reason":"[weight_reason]"}
@UVWINDOW={"from":"[visit_date_bl]","window":[21,35],"blockSave":"hard"} @UVJUSTIFY={"reason":"[visit_late_why]","message":"Say why the visit was outside its window."}
```

- **`reason`** (required) names one field of the same form: a Text or Notes
  field, or a dropdown, radio or SQL field whose choices are the reasons you
  allow. Not the field itself, and no event or instance. The person must
  fill it in, so the module refuses the record ID field, a field REDCap fills
  in itself (`@CALCTEXT`, `@CALCDATE`, `@DEFAULT`, `@SETVALUE`, `@PREFILL`,
  `@NOW`, `@TODAY` and their `-SERVER` and `-UTC` forms, `@USERNAME`,
  `@APPUSERNAME-APP`, `@LATITUDE`, `@LONGITUDE`, `@DOWNLOAD-COUNT`,
  `@LANGUAGE-CURRENT-FORM`, `@LANGUAGE-CURRENT-SURVEY`, and MyCap's
  `@MC-PARTICIPANT-*` and `@MC-TASK-*` tags), a field with any
  form of `@READONLY`, a field with `@HIDDEN`, `@HIDDEN-FORM` or
  `@HIDDEN-SURVEY`, which hide it where the reason is written (`@HIDDEN-APP`
  and `@HIDDEN-PDF` are allowed), a field that carries `@UVJUSTIFY` itself, which would let two fields stand for each
  other, a field with `@UVWRITEONCE`, whose reason could never be cleared,
  a field with `@UVCOUNTER`, which the module writes a number into,
  a field with `@RICHTEXT` or an ontology search (BioPortal, FHIR), whose
  widget writes its own text into the field after the save was judged and
  saves markup for an empty box, and a field another rule's `"return"`
  writes into. On an instrument that is a survey shown one section per
  page, the reason field must be in the section of the field: the survey
  draws one page at a time, so a reason on another page could not be
  written where the value is. REDCap reads an action tag wherever its name
  stands, so the name of one of REDCap's tags inside another tag's value
  (a placeholder that reads "not `@DEFAULT`") refuses the field too, and the
  error says so; reword that value. The module's own tag names inside a
  message refuse nothing.
- **`message`** is the note under the field that asks for the reason (a map of
  language ids to texts is accepted, as for the other tags). Without it the
  note reads "Fix this value, or say why it is right in" the reason field's
  label. When the saved reason was given for an earlier value, the note says
  so instead (see below).
- **Which rules.** A reason stands for every rule of `@UVALIDATE`,
  `@UVASSERT`, `@UVREQUIRED`, `@UVCHOICES`, `@UVWINDOW`, `@UVRANGE`,
  `@UVDELTA` and `@UVEXISTS` on the field, from annotations and from the
  Configure dialog alike (`php/modes.json` `"justify"`). Each keeps its own
  `when` and `blockSave`. Never `@UVUNIQUE`, since a reason does not make a
  duplicate identifier safe, never `@UVWRITEONCE`, since a reason gives
  no role, and never `@UVCONFIRM`, since a reason does not make two different
  entries agree. A `@UVJUSTIFY` on a field none of those rules checks, a bare
  `@UVJUSTIFY` and a second one on the field are configuration errors. The
  tag takes its settings as JSON only, and only `reason` and `message`: no
  `when`, `caseSensitive`, `blockSave` or `references`.
- **What counts as a reason.** Any value that is not blank by the test
  `@UVREQUIRED` uses: spaces, tabs, line breaks, no-break and other Unicode
  spaces, zero-width characters, byte-order marks, soft hyphens and other
  invisible characters alone give none. A
  missing data code gives none either, so a reason field marked "unknown"
  still asks for one. A
  reason field the person cannot see gives no reason: its row hidden by
  branching logic, or, for a reason field embedded in another field's label,
  the row it sits in. The audit and the scan work the branching logic out
  and take no reason from a hidden field either. One visible character is
  a reason; there is no minimum length. To ask for more, make the reason
  field a dropdown or radio of the reasons you allow, or give it a rule of
  its own (`@UVREQUIRED`, `@UVALIDATE`, `@UVASSERT`), which is judged like
  any other rule.
- **A reason stands for the value it was saved with.** When the field later
  gets another value that breaks a rule, the reason already saved releases
  nothing: the note reads "The reason in “…” was given for an earlier value"
  and the save message asks for a new reason. Changing the reason field
  releases the save. The audit and the scan decide the same from REDCap's
  log: a reason last saved before the field's value was last saved is no
  reason, also for a value written by an import or the API. A value and a
  reason saved together, or a reason saved later, stand. A calculated value
  that REDCap writes on its own after an import counts as saved with that
  import. Where the log cannot say (it could not be read, the record was
  renamed or came with a copied project, the field is a checkbox, or both
  were last saved before the newest 5,000 saves of the record) the reason
  stands as given. A
  reason picked from a list is the saved reason until another choice is
  picked, so use a Text or Notes field where one reason may apply to
  several values in a row. Opening a form whose reason field is filled reads
  the record's log once.
- **On the page.** While a covered rule holds the save, or asks "Save
  anyway?", and no reason is given, a note under the field asks for one, and
  the field's line in the save message reads "Weight (or give a reason in
  “Why this weight is right”)". Once the reason is given the field no longer holds
  the save for those rules; their own notes stay. A reason never lets
  anything else through: a rule with `blockSave` `"off"` still only warns, a
  lookup still on its way still makes the save wait its moment, and a field locked by
  `@UVWRITEONCE` stays locked. On a rule that only warns (`blockSave` `"off"`, or any rule
  that reads another event or instance, which the page shows only as advice;
  an `@UVWINDOW` whose condition reads this page alone keeps its `blockSave`)
  a reason never shows a note on the page; it only labels the finding in the
  audit and the scan.
- **Audited.** The post-save audit logs a broken rule whose reason is given,
  in the same record, event and instance, as `uvalidate-justified` with
  `justified_by` naming the reason field; open findings stay
  `invalid-id-saved`. The reason itself is never logged. A finding left
  open because its reason was given for an earlier value carries
  `reason_stale` naming the reason field. Each new broken value gets its own
  entry, also where `log-values` is `none`: the entry's fingerprint is worked
  out from the value, which itself is not stored. A reason field that
  cannot be read, or missing data codes that cannot be read, leave the
  finding open. The Validation scan counts these findings apart: the summary
  adds "and N saved with a reason" while the scan runs and once it ends, the
  findings table has a "Saved with a reason" column, the durable scan stores
  `uv_finding.justified` and counts a run's stored rows with a reason in
  `uv_scan_run.detail_justified` (schema version 7), and a scan whose findings
  all have a reason counts no open violations. Configure via field annotation
  only.

## Numbering the people who qualify — the `@UVCOUNTER` tag

Consecutive enrolment takes every person who meets the criteria, and
systematic sampling takes every 5th or 10th of them. Both need a number that
goes up by one for each eligible person, in the order they were screened,
that two staff members saving at the same moment never both get. REDCap's
calculations cannot give it: a calculation sees one record, not how many came
before. `@UVCOUNTER` writes that number into a Text field when the record is
saved.

```text
@UVCOUNTER
@UVCOUNTER={"when":"[eligible]='1'","scope":"dag"}
@UVCOUNTER={"when":"[eligible]='1'","key":["national_id"],"format":"S{seq:4}"}
@UVCOUNTER={"when":"[eligible]='1'","scope":["dag","user"],"with":["clinic"],"from":1}
```

- **`when`**: who is counted, in the condition language of `when`, read on
  the saved values of the entry being saved. Without it every entry counts.
  It reads plain `[field]` and `[field(code)]` references only, with no event
  or instance, and with "Enable arithmetic in conditions" on it may use
  `+ - * /` and `abs()`. It may not read the counter's own field. A `when`
  that cannot be worked out (a number past the digit limit, or the record's
  arithmetic budget spent) gives no number and is a rule problem, never "not
  counted".
- **`scope`**: a separate count for each `dag`, `event`, `arm` or `user` (the
  REDCap username of the person who saved), one value or a list. `project`
  (the default) is one count and is not combined with the others. Records in
  no Data Access Group form one group of their own, and a record moved to
  another group keeps the number it was given. REDCap makes a group's unique
  name from its name, so renaming a group renames it; the count stays the
  group's, keyed by the unique name it had when a counter of the project
  first counted in it (`uv_counter_group`), and `{dag}` writes the name it
  has now. A new group that takes an old name gets a count of its own. A
  survey
  respondent has no username, so a counter with `user` gives a survey save no
  number. `event` needs `each` `event` or `instance`, since a record has a
  number in each event it is counted in.
- **`with`**: up to 5 fields whose values split the count further, as a list
  of field names (`["clinic","sex"]`).
- **`each`**: what one number stands for: `record` (default), `event` or
  `instance`.
- **`key`**: up to 5 fields that say who a person is (`["national_id"]`). A
  person counted before is not counted again: with `repeat` `same` (default)
  the second entry gets the first number, with `none` it stays blank.
  `distinct` `counter` (default) counts a person once in the whole counter,
  `stratum` once in each count that `scope` and `with` make. With `key`, a
  count per group and `distinct` `counter`, set `distinct` `stratum` or
  `repeat` `none`: a person counted in another group has no number of this
  group to repeat. Values compare as `@UVUNIQUE` compares them: trimmed, the
  letters A to Z without case, and a field that holds numbers by value (`007`
  is `7`); `caseSensitive` `true` makes `key`, `with` and `when` match case.
  A Missing Data Code in a `key` or `with` field counts nobody, and the audit
  says why. An entry whose `key` or `with` value is blank is not counted yet;
  it is numbered on the save that fills it in. Each `key` and `with` field
  must be a field of the project that holds one value (not a file,
  descriptive or checkbox field), not the counter's own field, and not in
  both lists. `distinct` and `repeat` need `key`. A `key` corrected after
  the entry was numbered (an ID typed wrong) keeps the entry's number, and
  the corrected value takes it: the next record of the corrected value
  repeats it, and the next record of the old value is counted as someone
  new. Three cases are reported, never merged. When the corrected value
  names a person who holds another number, both numbers stay and the audit
  reports `key-changed`. A repeat whose corrected value names someone else
  is reported the same way. While another record still repeats the number
  under the old value, the old value keeps it, and the audit reports that
  record as `holder-changed` so staff can check whether it is the same
  person.
- **`from`**: the first number of each count, 0 to 1,000,000,000 (default 1).
  Raising `from` later moves every count up to it; lowering it does not go
  back.
- **`format`**: the text written, with `{seq}` or `{seq:N}` exactly once
  (padded to at least N digits, N from 1 to 12; a longer number is written in
  full) and `{dag}` at most once, which writes the record's unique group
  name, or nothing for a record in no group. The text is trimmed, as REDCap
  trims a saved value, so `"{dag} {seq:3}"` writes `001` for a record in no
  group. No other `{...}`, and at most 100 characters. Its text, with the
  longest number and group name, must fit in 400 bytes, and it may hold no
  control or invisible characters (right-to-left override, zero-width space).

The number is given on the server after the save, from a ledger in the
module's own tables (`uv_counter_def`, `uv_counter`, `uv_counter_entry`,
`uv_counter_unit`, schema version 10, and `uv_counter_group`, version 11). The next number is taken with one
atomic `INSERT ... ON DUPLICATE KEY UPDATE` that reads it back with
`LAST_INSERT_ID()`, and a unique key on (counter, stratum, number) refuses
a second holder, so
parallel saves never share a number. A number once given is never given
again: numbers can have gaps, never repeats. When REDCap's log shows that a
record was deleted, or its id made again for another record, since it was
numbered, the number stays with the deleted record and the record that has
the id now is counted as new (with `key`, a person keeps their number). The
log is read only when the field is found blank; when it cannot say, the
number is not written back and the audit says why. A renamed record keeps its
number: when the record with the new id is saved, its field shows the old
record's text and the number moves to it. The number moves only when the log
shows the old id renamed, not deleted; the text of a deleted record typed or
imported into another record is reported as `differs`, and the number stays
with the deleted record. With `each` `instance`, deleting the instance (its form or its
event) also retires its number. Erasing all records, also when the project
moves to production, does not start the numbers again: the next record gets
the next number after the last one given. To start from 1, number a new
field.

The `scope`, `with` and `key` values are kept only as 16-byte keyed hashes
made with the module's hashing key (system setting `log-hmac-key`, which the
module makes when it is enabled or upgraded, or when it first needs it).
The ledger keeps in clear the record id, the
username of the person who saved, and the text written into the field, which
names the group with `{dag}`. A counter started under one key gives no number
under another and logs why, so back up `log-hmac-key` with the database.
Changing `each`, `scope`, `with`, `key`, `distinct` or `caseSensitive` after
a counter gave numbers pauses it until they are put back; to count another
way, number a new field. While it is paused, each save logs a rule problem
that names those six settings. A new `when`, `format`, `from` or `repeat`
does not pause it: numbers already given stay, and new numbers follow the
new settings. Disabling the module keeps the ledger, also with
`scan-system-drop-tables-on-disable` on.

The counter runs when the saved form holds its field or a field its `when`,
`key` or `with` reads, in an event that holds its form. A save that names no
form runs every counter of the event. When the counter's form repeats on its
own, a save of another form numbers nothing, since that save's instance is
not the field's. A Data Import Tool
import runs no save hook on REDCap 17.0.6, and an API write may not, so an
imported record is numbered on its next save of a form; until then the scan
reports it as `not-numbered`. A survey response is numbered once it is
complete, and the field is hidden on the survey page, since whether a number
is new or repeated would tell a respondent whether a person was counted
before; piping the field into survey text shows the number, so leave it out
of survey text. A save that runs inside a database transaction its caller opened
gives no number, and says so. A counter whose `when`, `key` or `with` reads
another counter's field numbers after it in the same save; counters that
read each other are refused.

The field is read-only on the form, greyed, with "Numbered automatically" in a
blank box (a `@PLACEHOLDER` of its own wins) and a title that says it cannot be
typed in. Every other rule on the
field reads it as a box the person cannot change, so such a rule shows its
note and never holds the save. After a form save the next page says which
number the module wrote: "Saved. The module wrote: Record 12, Screening
number (screen_seq): was given the number 7." The note comes only once the
number is in the field: a number REDCap refused to write (a locked form) is
told as given but not written, and a save that gave no number (another save
was numbering the record, or the counter is paused) says so. There is no such
note after a survey save or an import, and the project setting "Notice after a
save" (`after-save-notice-off`) turns it off.
A number given stays with its entry when `when` stops holding (the
audit reports `no-longer-counted`), and is written back when the field is
found blank (a page opened before the number was written saves it blank). A
field that already holds text is never written over: a number it held before
the counter was made is adopted on a record as old as the counter, and the
counter starts past the largest of them (a Missing Data Code is no number);
any other text, and such a number on a record made since, is reported as
`differs`.

The field must be a Text field with no validation, `integer` or `number`
(none with `format`), with no action tag that writes it: `@CALCTEXT`,
`@CALCDATE`, `@DEFAULT`, `@SETVALUE`, `@PREFILL`, `@NOW`, `@TODAY` and their
`-SERVER` and `-UTC` forms, `@USERNAME`, `@APPUSERNAME-APP`, `@LATITUDE`,
`@LONGITUDE`, `@DOWNLOAD-COUNT`, `@LANGUAGE-CURRENT-FORM`,
`@LANGUAGE-CURRENT-SURVEY`, MyCap's `@MC-PARTICIPANT-*` and `@MC-TASK-*`
tags, and `@RICHTEXT`. Such a tag name counts also inside another tag's
value, where REDCap may still read it. The field may not be the record ID
field, a field that searches an ontology, or a field another rule returns a
value to. Two more cases are refused on the other tag: a `@UVJUSTIFY` whose
reason field carries the counter, and a rule returning values (`@UVRANGE`,
`@UVEXISTS` `return`) that reads the counter's field. On a
repeating form or event it needs `each` `instance`. A `key` field that is an
Identifier is refused when the counter's form is a survey. The tag takes
only the keys above (no `blockSave`, `message` or `references`), a field
takes it once, and it never holds a save. Configure via field annotation
only.

Each number is logged as `uvalidate-counter` (field, outcome `numbered`,
`repeat`, `moved`, `adopted`, `retired`, `rekeyed` when a corrected `key`
moved the person, or `busy` when another save held the entry and no number
was given), with no `key` or `with` value:
the number and text in clear under log mode `raw`, as a keyed hash under
`hashed`, and neither under `none`, where the record is a keyed hash too;
nothing is logged under `off`. The
audit and the Validation scan report a field that does not hold the ledger's
number (`differs`, "Not the number the counter gave", a Missing Data Code in
the field included; or `unwritten`, "Numbered, but the number is not in the
field", when blank), an entry that counts but has no number
(`not-numbered`, "Counted, but given no number"), a numbered entry that
`when` no longer holds for (`no-longer-counted`, "Numbered, but no longer
counted"), an entry whose corrected `key` names a person who holds another
number (`key-changed`, "Key changed: one person, two numbers"), and a repeat
whose number's holder had its own `key` corrected since (`holder-changed`,
"Repeats a number whose holder's key changed"). A paused counter, or a
ledger that cannot be read, is a rule problem, not a finding.

The tag only numbers. To pick every 5th eligible person of each site, test
the number in a calc:

```text
screen_seq    @UVCOUNTER={"when":"[eligible]='1'","scope":"dag"}
enrol_pick    calc: if(mod([screen_seq], 5) = 0, 1, 0)
consent_date  @UVREQUIRED={"when":"[enrol_pick]='1'"}
```

## Values typed twice — the `@UVCONFIRM` tag

A value copied from a source, such as a phone number, a national ID or a lab
result, can be checked by typing it twice. `@UVCONFIRM` sits on the field
where the value is typed the second time and names the field of the first
entry. While the two entries differ, the save is held. The first entry is
hidden while the second is typed, so the second comes from the source and not
from the screen. The module never changes either value.

This is not REDCap's Double Data Entry setting, which has two people enter the
whole record, each into a copy of it, and a third compare and merge the copies.
`@UVCONFIRM` checks the fields you choose, as one person types them, on one
record:

```text
@UVCONFIRM=[phone]
@UVCONFIRM={"of":"[mobile]","compare":"digits"}
@UVCONFIRM={"of":"[national_id]","when":"[has_id]='1'","paste":"allow","blockSave":"confirm","message":"The two ID numbers differ. Read the card again."}
```

- **`of`** (required) names the field of the first entry: a Text field on the
  same form with the same validation, written as one field reference with no
  event or instance. `@UVCONFIRM=[phone]` and `@UVCONFIRM="[phone]"` name it
  alone. Not the field itself and not the record ID field. Both fields must
  be typed by the person, so the module refuses a field REDCap or MyCap fills
  in itself (the same list as for `@UVJUSTIFY`), a field with any form of
  `@READONLY`, a field with `@HIDDEN`, `@HIDDEN-FORM`, `@HIDDEN-SURVEY` or
  `@HIDDEN-APP`, a field that searches an ontology, a field with
  `@UVCOUNTER`, which the module writes a number into, and a field with
  `@UVWRITEONCE`, where a slip in either entry could not be put right. A
  first field marked Identifier needs the second marked Identifier too, or
  an export that leaves identifiers out would still carry the copy. The
  second field's label, field note, section header and `@PLACEHOLDER` may
  not pipe the first entry, nor a field REDCap works out from it. One field
  confirms each first entry, a second entry cannot be the first entry of
  another pair, and on a survey shown one section per page both fields must
  be in one section.
- **`compare`**: `"exact"` (the default) compares the two entries trimmed at
  both ends, with A to Z folded unless `caseSensitive` is true. On a field
  with an integer or number validation they compare as numbers, so `5`,
  `5.0` and `05.00` match. `"digits"` compares only the digits, so
  `677 12 34 56` and `677-123-456` match; a digit of another script is kept
  as typed, so a full-width `１` does not match `1`. It is refused on a
  number field.
- **`paste`**: `"refuse"` (the default) turns off paste, drag and drop,
  and the browser's other insertions of text the person did not type,
  suggested text among them, in the second field while the first entry
  holds a value, and in the first while the second holds one that was pasted
  or filled in by the browser, so one of the two is always typed. What a
  saved profile of the browser puts there all the same is taken out again.
  Autocomplete is off in both fields. `"allow"` lets them through. A barcode reader that types the value as keys works either way.
  Copy, cut and drag out of either entry are refused until the two match,
  either way.
- **`blockSave`**: `"hard"` (the default), `"confirm"` or `"off"`, while the
  entries differ or the second is missing. **`when`** compares the entries
  only while the condition holds; it may not read either entry, and paste
  stays refused while it is false. A `when` that reads another form never
  holds the save, as for every tag, and the note says so. **`message`**
  replaces the note shown while they differ (a map of language ids to texts
  is accepted).
- **On the page.** Once the person leaves the first field holding a value
  the second does not match, it shows as dots with a Show button beside it,
  and a note under the second field asks for the value again, from the
  source. A record that opens with a first entry and no matching second
  shows it hidden from the start. A second entry typed before the first is
  hidden the same way until the first is typed. Show reveals the text until
  the value changes. The field's type is never changed, so REDCap's
  validation, date picker and branching logic go on working. What would
  show the first entry elsewhere on the page is hidden with it: REDCap's
  live piping of it, also when drawn later, and the fields REDCap works out
  from it, such as a calc field or `@CALCTEXT` that reads it. A screen
  reader is told why the field is hidden, and can still read its text. A
  first field with `@PASSWORDMASK` gets no Show button. The entries are
  compared when the person leaves either field and at save, never while a
  field is being typed in; looking at another window is not leaving. On a
  form that is read only or locked nothing is hidden, and the line says only
  what is saved. A match shows the first entry again with "✓ The two entries match."; a
  difference keeps it hidden and holds the save, and when three second entries
  in a row differ the note adds that the first entry may be the wrong one. On
  a survey, Previous Page and Save & Return Later are not held.
- **Blank entries and missing data codes.** A first entry that is blank or
  holds a missing data code is never hidden. A code in one entry is matched
  only by the same code or a blank in the other, so a value typed second
  against a code is a difference, and so is a code typed second against a
  value. A second entry typed with no first entry is a difference. A first
  entry with no second is "not confirmed" and holds the save as a
  difference does.
- **Accessibility.** WCAG 2.2 success criterion 3.3.7 (Redundant Entry) asks
  that a form not make a person type the same information twice, except where
  typing it again is essential. Double entry to catch typing slips is that
  exception, so use the tag where the second typing is the check.
- **Audited.** The post-save audit logs a pair that differs, or a first entry
  with no second, as `invalid-id-saved` on the second field, and the
  Validation scan lists it as "Entries differ" or "Not confirmed". A pair
  where branching logic hides either field is not judged there, as on the
  page. When the project's missing data codes cannot be read, the pair is
  reported as a rule that could not be checked, and not compared. A reason
  given under `@UVJUSTIFY` does not stand for `@UVCONFIRM`. Configure via
  field annotation only.

## The Validation scan — checking data that is already saved

> **Off until an administrator and the project both turn it on.** The scan
> runs only while the system setting `scan-system-enable-durable` and the
> project setting `scan-enable-durable` are both on. Both are off by default.
> Until then the page shows a notice and reads no record. Live form validation,
> the save-time audit, `@UVCOUNTER` numbering and the live uniqueness check
> run either way.

Live validation guards the form. It cannot reach values that arrived through
the Data Import Tool or the API (the save-hook audit did not run for a Data
Import Tool import on REDCap 17.0.6, and may not run for the API), or records
entered before a rule existed. The Validation
scan project page closes that gap. It runs every configured rule, of every tag
and every settings rule kind, over every saved record and lists each
violation, with a CSV export. It gives no `@UVCOUNTER` numbers; it lists the
entries that lack theirs.

Operators: [`docs/INSTALL.md`](docs/INSTALL.md) covers the tables, the upgrade,
the crons and switching the module off.

### Who may use it

The page is the "Validation scan" link on the project's left menu, shown to
users with design rights. Every request from it, from Start to the download,
re-checks three things.

- **Design rights** on the project.
- **Full Data Set export rights.** A run stores record values, so a user with
  a lower export level cannot start a scan, follow one, read its findings on
  screen or download them. The refusal names the export level it read. This
  holds for the screen and the file alike. Where REDCap sets the level per
  instrument (12.2 and later), it must be Full Data Set on every one.
- **Every instrument the scan reads.** A rule that reads an instrument the
  user cannot open refuses the whole report rather than narrowing it, so no
  finding, count or label from that instrument is shown. Stop asks only for
  the instruments the rules sit on, so a user barred from an instrument that
  another field's rule reads can still stop a run. When the rules cannot be
  read just now, for example because the growth reference folder cannot be
  opened, the page shows no counts, and Stop asks for every instrument of the
  project instead.

A user in a Data Access Group scans that group only. A group whose name cannot
be resolved is refused, because a scan of zero records is not a clean project.
A group-scoped run shows no counts until it has confirmed which records belong
to the group, and a group user is never shown a whole-project run.

### How a run proceeds

Start lists the records, then checks them in batches of about three seconds,
one request per batch, sent by the open page. The open page is what drives a
scan. Closing it pauses the run, and Continue on a later visit carries on from
the last batch saved. The page names each phase.

1. *Listing the records to check*. The record list is frozen a few seconds per
   request, so no request has to outlast PHP's time limit, however large the
   project.
2. *Checking records*. Every rule runs over every listed record, through the
   same dispatch the save-time audit uses (`ruleFindings`), so the two agree on
   what a violation is. A record that cannot be read, or cannot be held still
   while it is read, is tried up to `scan-system-record-attempts` times (3 by
   default, at most 254) before the run records it as not checked and
   reports itself incomplete.
3. *Checking what changed while it ran*. Records created, edited or deleted
   during the scan are found in REDCap's log, up to a fixed point, and read
   again. An edited record is judged on its new values, and a deleted record
   leaves the run with its findings.
4. *Looking for duplicate values*. `@UVUNIQUE` needs every record, so
   duplicates are decided once all of them are read, within each rule's scope
   (project, group or event).
5. *Building the summary*. The counts by rule, instrument, issue and group
   that the findings page filters on.

The run then reads *Finished*. Stop asks it to end, and the page reads
*Stopping* until it has, after which the run is reported as cancelled. A
project has one active run at a time. A second tab opened on it watches, and
its Continue button makes that tab the one driving the scan; the run's lease
lets only one tab work it at a time. The server scans at most
`scan-system-max-concurrent-projects` projects at once (2 by default), and a
batch refused because the server is full is retried at growing intervals, up
to 30 seconds.

When the project has an `@UVWINDOW` rule, the run freezes the date and time it
was planned, in the time zone of `window-timezone`, and every record of the
run is judged by that clock, catch-up included. A record read after midnight
is judged as of the same day as the rest. The page, the findings page and the
file say "Dates were judged as of" that day. On a record changed since the run
was planned, a `notFuture` date whose save the project log cannot show may have
been saved after that day. If it is later than that day but not in the future
when the record is read, it is reported as not checked ("the day this value was
saved is not known"), not as a date in the future.

### What a finished run says

Five sentences say how much of the project a finished run covered. Each is a
different claim.

| The page says | It means |
|---|---|
| "Every record was checked, including changes made while it ran." | The run read every record, and every change up to a fixed point in REDCap's log. |
| "Every record on the opening list was checked. This server cannot prove the project did not change during the scan." | The run read its whole list, but could not prove nothing changed after it, or records changed that `@UVEXISTS` answers depend on. |
| "Some records could not be checked. This is not a complete picture of the project." | The run stopped early, or a record could not be read, held still, or examined in full. |
| "This scan has no record left to report on: ..." | Nothing was in scope, or every record was deleted or left the group while it ran. |
| "The scan failed, so it describes nothing." | The run failed. |

A group-scoped run that was stopped, or expired, says so in its own words in
place of the third sentence. Before it confirmed which records belong to the
group it shows no counts and says "This scan was stopped before it confirmed
which records belong to this Data Access Group, so it is not a complete
picture of the group." After that it shows its counts and says "This scan was
stopped after it confirmed which records belong to this Data Access Group, so
its counts are for the group. It ended before every check had run, so it is
not a complete picture of the group."

A run that an upgrade of this module ended, because the new version judges
some values differently, says so in place of the last sentence, on the page
and in the answer to the request that ended it: "This module was upgraded
while this scan was running, and the new version judges some values
differently, so the scan was ended rather than finished half under each
version. Start a new scan."

A run ends as `complete`, `partial`, `cancelled`, `failed` or `expired`. Only a
complete run can certify the project: every record checked through the fixed
point, every finding kept, no open finding (a finding saved with a reason,
`@UVJUSTIFY`, is not open), and every rule evaluated. A run that
reached the limit on stored detail adds "Some findings were not kept, because
the scan reached the limit this project allows." Every finished run that does
not certify the project carries "This result does not certify the project." or
says how many rules could not be evaluated. A run that failed, was cancelled
or expired reached no decision at all, and the page reads that as not
certified. It never reads it as clean, or as a sign that something was found.

An incomplete report says so three ways. The banner "INCOMPLETE SCAN - this
report does NOT certify the project as clean" opens it, on the page and in the
file. A terminal row, saying the scan did not cover the whole project, closes
its rows; in the file it is a data row whose first cell is `INCOMPLETE SCAN`,
so it survives deleting the comment lines or sorting the sheet. The
download's file name carries a suffix, which the page states beside the
download link, so a copy forwarded under its own name still says it.
Renaming the file removes that mark and leaves the other two. An incomplete
run's suffix starts with `_INCOMPLETE` and adds
`_CANCELLED`, `_FAILED`, `_EXPIRED`, `_MANIFEST_ONLY`, `_NO_RECORDS` or
`_TRUNCATED` as they apply. A complete run that may not be called clean gets
`_NOT-CERTIFIED` and no banner.

**The finding count.** For each record, a run counts the findings of the
reading it holds for that record, the stored ones and any the detail limit
left out. A record that catch-up sends back to be read again keeps its
findings until the new reading replaces them, and then counts once, from the
new reading. If the record cannot be read again, its findings are closed and
it counts nothing. A record deleted while the run went on, or moved out of
the run's group, counts nothing, and its findings are closed with it.
Duplicate values are counted as the run publishes each duplicate group near
its end, so the count shown while a run works can rise at the end. The
findings saved with a reason (`@UVJUSTIFY`) are counted the same way, apart
from the open ones: the panel gives them as "and N saved with a reason". The
findings page and the downloaded file list them among their rows, in the
"Saved with a reason" column, and say how many there are: "This report holds
12 findings, 3 of them saved with a reason." on the page, and a
`justified_rows` line beside `expected_rows` at the head of the file.

For a reader outside any group, the panel's count, the findings page's total
and the rows of the downloaded file agree, whether the run finished or was
cancelled, failed or expired. The panel adds the findings the detail limit
left out, which have no row. While a run works, its count is the findings it
holds so far, counted the same way. A run
that existed before the upgrade to schema version 8 is counted the old way
(see docs/INSTALL.md).

**The detail limit.** A run stores at most `scan-max-detail-findings` findings
and `scan-max-detail-bytes` bytes of detail (1,000,000 and 512 MiB by default,
never more than `scan-system-max-detail-findings` and
`scan-system-max-detail-bytes`). Past either limit it keeps counting and stops
storing, labels itself truncated, and cannot certify the project. Duplicate
values are not held to the limit.

**Rule problems.** A rule the scan cannot evaluate is counted as a rule
problem, with its reason, and a run with a rule problem does not certify the
project. A rule problem names no record. One kind is also listed record by
record: a `@UVWRITEONCE` field whose record's own log does not let the scan
check the lock is a finding with reason `not-checked`, held to the detail
limit like any finding.

### The findings page

Under the panel, the page shows the current report of the reader's own
scope: the newest run that completed, that no later whole-project run has
replaced, and that retention is not removing. For a user outside any group
that is a whole-project run; for a group user, a run of their group. A newer
run that was stopped, failed or expired leaves that report current, and the
page names it beside the report with a button that opens its findings. With
no complete run, the page opens the newest finished one. A whole-project run
that completes replaces every earlier report, group runs included, so a
group user whose group's last report was replaced is told so and asked to
start a scan of the group, rather than shown an empty report. The findings
appear when no run of the reader's is going, and open by themselves when a
run the tab is watching finishes. Earlier runs are not listed. The summary
above the table says what the run covered: a run over one group says "This
scan covered Data Access Group north only, not the whole project.", whoever
reads it, as its file does. It also gives the day the run's dates were
judged as of, as the panel does for a run it watched.

A group user's report is shown only while the group still holds what the run
held. The page and the file are refused, until a new scan of the group, when
the change log shows a record moved into or out of the group since the run,
and when a record of the run, on the page or in the file, is now in another
group or no longer in the project under its name: "a record this scan held
for your Data Access Group has since been renamed or deleted, so its results
no longer describe your group. Run a new scan." A rename and a deletion look
the same to the module, so a deleted record refuses the report too.

Findings come 50 to a page, in the order they were stored, with "Next page"
and "Previous page". The table's caption gives the page, and a line above it
gives how many findings the whole report holds. Four filters narrow the table:
Instrument, Reason, Check and Data Access Group. Each lists "All" and then the
values the run's summary counted, with their counts; a filter with nothing to
offer is not shown, and changing one starts again on page 1. A page can come
back empty while later pages still hold matches. The page then reads up to
four more pages, saying it is looking further, and says "No findings match
these filters." only when nothing more matches. Every cell is plain text.

An incomplete report shows its banner above the table and its terminal row
below it, and beside the download it says that the file name ends in the
run's suffix. A group-scoped run that never confirmed its group
shows only the sentence saying why, with no table, filters or download. The
button "Download the whole report as a CSV file" is offered only beside a report
the page has just read, and it names how many findings the report holds. The
file is always the whole report: the filters narrow the table on the page,
never the file.

The columns are Issue, Record, Data Access Group, Event, Instrument, Instance,
Field, Field label, Value, Check, Reason code, Rule, Rule name, What is wrong,
Saved with a reason and Wording from. A column that does not apply to the
project's shape is absent. A classic project has no Event column, a project
without groups has no Data Access Group column, and a project where no rule
can take a reason (`@UVJUSTIFY`) has no Saved with a reason column. Field
label is left out when the field labels cannot be read.
When the event map cannot be read the Event
column stays, with raw event ids, and the report says why. The What is wrong
sentence comes from `php/messages/catalog.json`, which only the server reads.
The form words its own messages in `js/engine.js`, often with live values, so
for most checks the form's sentence and the report's differ.
`tests/messages_fixture.json` holds each pair, and its two suites fail when
either side changes without the fixture. Instruments, fields and events are
named as they were when the run was planned, from a snapshot kept with the
run. A run planned before snapshots were kept shows today's names and says
so.

### The CSV file

The download is `pages/export.php`, which streams the stored run a page at a
time and runs no scan of its own. The button posts a form with the run id and
the page's `redcap_csrf_token`, which the module framework checks. Any other
request method, such as a link, a bookmark or an address typed into the
browser, is refused with HTTP 405 and a plain-text `# EXPORT REFUSED` answer
before the run is read. It asks the same questions as the findings
page. The file is UTF-8 with a byte-order mark. It opens with `# ` lines about
the report (schema, project, run, when it was generated, scope, coverage,
whether it certifies, values, labels, a column legend and how many rows to
expect), then a header row of column keys, then the findings. It ends on
`# export_complete=1` with the row count. A download cut off partway has no
such line, and one whose rows could not all be read ends on a row saying rows
were lost. Cells are quoted and formula-defused, and record ids follow the
privacy mode the audit log uses (`log-values`). A refused export is plain text
that starts `# EXPORT REFUSED`, and is never offered as a file.

### Values

Whether a finding shows the offending value is the project's choice in
`scan-value-storage`. The choices are locations only (the default), values
with the fields REDCap marks as an Identifier withheld, and every value. The
choice in force when a run is planned decides what the run stores. The choice
in force when the report is read decides what is shown, so a tighter setting
hides values at once. Redaction fails closed. A data dictionary that cannot be
read withholds every value, and a field flagged as an Identifier when the run
was planned, or flagged since, is withheld. A stored value keeps at most its
first 120 characters, followed by "… (truncated)" when cut, and at most 255
bytes, for at most `scan-value-retention-days` days
(30 by default, never more than `scan-system-max-value-retention-days`). A
finding with no value to show, such as a blank required field, shows an empty
cell.

### Upkeep and retention

Two crons keep the scan's tables bounded. Each pass works in slices for a
quarter of its run-time limit, carries on where the last pass stopped, and
writes a `scan-cron` entry to the module log when it changed something.

- `uv_scan_reap_abandoned` runs every 15 minutes. It ends a run that has made
  no progress for `scan-system-stale-run-hours` hours (24 by default) as
  expired, removes worker places above the concurrency limit, and closes the
  previous findings of each project whose latest whole-project run finished
  complete. Pressing Start ends an abandoned run of its own project at once.
- `uv_scan_expire_values` runs every hour. It clears stored values that a
  tightened privacy setting revoked, in the runs planned under the looser
  setting (a run planned under the setting now in force keeps its own),
  deletes finished runs older than
  `scan-run-retention-days` days (90 by default, never more than
  `scan-system-max-run-retention-days`), and clears stored values past their
  retention window.

### Switching the module off

Disabling the module on the server stops every scan in progress and frees
every worker place. Each stopped run finishes as cancelled, says the module was
disabled, and keeps what it had examined. Nothing is deleted unless
`scan-system-drop-tables-on-disable` is on; with it on, every `uv_` table but
the four of the `@UVCOUNTER` ledger is dropped, with every stored scan,
finding and audit row and the value index of the live lookups. The ledger is
kept, since a counter made again from nothing would give its numbers again.
Disabling the module
for one project stops that project's run the same way. With
`scan-system-enable-durable` off, a disable stops nothing, since no scan can
run then.

## Check-character methods (`@UVALIDATE`)

ISO/IEC 7064 Mod 37,36 (default), Mod 11,10, Mod 97,10, Mod 11,2, Mod 37,2, two
letters-only variants, plus Damm, Verhoeff, Luhn, four digit-only weighted-modulus
schemes (GS1 Mod-10, ABA Mod-10, ICAO MRZ Mod-10, and ISBN-10 weighted Mod-11),
and "none" (format/regex only). The method must match how the IDs were minted.

The four weighted-modulus schemes run over a digit payload and each add one
check character (`weighted_mod11` may emit `X`). The three Mod-10 schemes catch
every single-digit error at any length but miss adjacent swaps of digits
differing by 5. `weighted_mod11` catches every single-digit error and every
adjacent swap only up to 9 digits (the ISBN-10 domain): at 10+ digits the
position carrying weight 11 goes blind to substitutions, so prefer Mod 11,2 or
Mod 97,10 for longer numbers.

## How it works

A REDCap admin installs the module once; each project enables it and writes
rules as action tags, or for four tags in the Configure dialog. On every form and survey the module reads its settings,
builds a config object, and injects `js/engine.min.js`, the minified build of
`js/engine.js` (the verified engine), or the source itself while the minified
copy was built from another version of it or the project's debug setting is on.
A bundled growth table the page may read whole travels as its own script under
`js/growth/`, which the browser caches. Nothing is hard-coded per project and
no third-party module is required.

```
REDCap settings + action tags -> UniversalValidator.php -> config JSON node -> js/engine.min.js (or js/engine.js)
                                                           js/growth/*.js (growth tables, cached)
page lookups (unique-check, exists-check, lookup-batch) -> UniversalValidator.php (LiveLookups, value index)
redcap_save_record -> audit of every rule (php/*), returned values, @UVCOUNTER numbers -> module log
pages/scan.php + crons (uv_scan_reap_abandoned, uv_scan_expire_values, uv_lookup_index) -> Validation scan, value index
```

The config JSON node is `<script type="application/json" id="inspire-validator-config">`;
`window.INSPIRE_VALIDATOR_CONFIG` is only a fallback for the test suites.

### Keeping data entry fast

The module must not slow the person entering data. These rules hold on every
staff form:

- **Save never asks the server.** A `@UVUNIQUE` or `@UVEXISTS` field is asked
  about when its value changes and once as the form opens. Save goes by the
  answer the page has. A lookup already on its way holds the save for at most
  1.5 seconds with no dialog, and the save then goes on by itself. The system
  setting **Live lookups: how long a save waits** takes 0 to 10,000 ms; after
  300 ms the page shows "Checking a value, then saving".
- **One request as the form opens.** The lookups a page asks in one pass go out
  as a single `lookup-batch` request of at most 40 lookups (45 go out as two),
  which the server answers item by item through the same two endpoints. REDCap sends module requests one after
  another, so six lookup fields used to mean six round trips before the last
  answer showed. A field that is left later asks alone.
- **The limit counts new values only.** A value the session asked about in the
  last ten minutes is answered without being counted. 120 new values a minute
  are answered (system setting **Live lookups: new values a minute**). Over
  that a lookup answers *could not check* and the save goes through.
- **Quiet mode** (project setting). A field that passes shows no line: no green
  "OK.", "ID verified" or "No other record holds this value.". Problems, notices and what an
  `@UVEXISTS` lookup found show as before, and the same values are refused.
- **Shared reference fields** (project setting). A rule that reads a field on
  another form (`@UVWINDOW={"from":"[icf_date]", ...}`) is checked live only
  for a person who may open that form; anyone else gets a grey line saying the
  window is not checked on this page, and the check after the save. The same
  holds for every condition that reads the other form, such as
  `"when":"[hiv]='1'"`. List the field in this setting and every data-entry
  form of the record may read it, in any event or instance, whatever the
  person's form rights. Its value can be worked out from the messages on those
  forms, so list only fields every project user may know. Up to 50 field names.
  **Surveys** use the list too: a survey page is told whether a condition on a
  listed field holds, so the rule acts for respondents, and is never sent the
  value. A window, a change or a growth rule that counts from the listed field,
  and a comparison with what the respondent types, stay with the check after the
  save. A respondent can tell from the rule what the field holds, so list for a
  survey only what every respondent may know.
- **Notice after a save.** A lookup never keeps a save back, so the audit after
  the save can be the first to find a value already recorded elsewhere, or one
  that was not found, or was found only in an entry the field does not accept.
  The next page the person opens says so once, naming the record and the field
  (never the value or the other record). It says the same of a value held by
  more records than a `@UVUNIQUE` rule's `max` allows, without a count. The
  same notice reports a `@UVDELTA` finding of the save (a rise or fall past the
  limit, a value that is not a number or too long to compare), told only to a
  person who may read the `vs` field, a locked
  `@UVWRITEONCE` value that was changed or cleared, and, with the number
  itself, the number a `@UVCOUNTER` wrote. It keeps at most 10 notes, for 10
  minutes, and has none for a survey save, an import or API save, or a finding
  saved with a reason. The project setting **Notice after a save** turns it
  off; the module log and the Validation scan keep the finding either way.

### Lookups on large projects: the value index

REDCap keeps no index on saved values, so a lookup that reads the data table
reads one row per record: 3 to 9 seconds at 100,000 records on a test server
whose database had 128 MB of memory for its tables, and 33 to 39 seconds at
400,000. The module therefore keeps its own index of the fields that
`@UVUNIQUE` and `@UVEXISTS` search, in five tables (`uv_lookup_key`,
`uv_lookup_field`, `uv_lookup_sync`, `uv_lookup_record`, `uv_lookup_def`). They are created when
the module is enabled or upgraded and when its system settings are saved,
whether or not the Validation scan is on. With `uv_rate_bucket`, the counter
of the survey throttle, and the five tables of the `@UVCOUNTER` ledger
(`uv_counter_def`, `uv_counter`, `uv_counter_entry`, `uv_counter_unit`,
`uv_counter_group`), that makes 11 module tables on every installation, or 6
while the value index is turned off: the live lookups and the throttle they serve run without the scan,
and a table made by the first lookup would be made inside a person's request.

- **Built once per field.** A build reads all the field's rows once and
  stores one key per value and record: a keyed hash of the value as lookups
  compare it (trimmed, letter case folded, numbers by value), made with the
  module's own secret and the project id, so a stored key cannot be
  turned back into the value with a dictionary and the same value has a
  different key in another project. Without the secret the index answers
  nothing and the lookups read the data table. A field of up to 20,000
  saved values is built by its first lookup (one field a request). A larger
  one is built by the module's cron *uv_lookup_index*, which runs every 5 minutes.
  Every 15 minutes the cron reads each project's rules and asks for every
  field they look in, so a field is built before anyone types a value there,
  and again after a change that made its keys unreadable (an upgrade to a new
  key version, a new module secret). Until the cron has built a field, one
  of up to 50,000 saved values is read from the data table and a larger one
  answers *could not check*. While the cron reads a field,
  the project's other fields keep answering. A lookup never builds a larger
  field itself, however long it has waited: where the cron has not run for
  15 minutes, the post-save audit's *not checked* row says so.
- **No request reads without a bound.** A field of more than 50,000 saved
  values is never read whole by a live lookup or by the post-save audit: with
  no index answer they report *could not check* and *not checked*. A
  `@UVEXISTS` lookup with `match`, `where` or `return` reads at most 2,000 of
  the records that hold the value. A lookup
  reads at most 500,000 positions of REDCap's log to bring a project's index
  up to date; a project further behind (no lookup for days on a busy server)
  gets no index answer until the cron has caught it up, which it does for up
  to 200 projects a run. The log is read by position
  through its primary key.
- **Kept current from the log.** Every value REDCap saves writes a row to the
  project's log. Before it answers, a lookup reads the records the log names
  since the last lookup and indexes them again. It also counts the log rows of
  the last hour again, range by range, and reads a range again when its count
  grew, so a row that becomes visible late (an import that commits after later
  saves) is still seen.
- **Confirmed before use.** The records the index names are checked against
  their current rows in the data table before any is used, so a stale key
  costs one row read and never a wrong answer.
- **Rebuilt when it cannot be shown current:** after a log pruned into the
  last hour, a move to another log or data
  table, more than 20,000 changed records in one stretch of the log (or 5,000
  to index again), more than 2,000 renamed records in one stretch, a change of
  the field's validation that changes how its numbers are read, a new module
  secret, and every 7 days. After a burst of changes the rebuild
  waits 7.5 minutes. While a field is not built, its lookups read the data
  table when the field has at most 50,000 saved values. The next cron run
  builds it again without waiting for a lookup to ask. The cron rebuilds each
  field a day before its 7 days are up, and the
  field answers throughout: from its old keys and the new ones until the new
  build is complete.
- **A change to the data dictionary rebuilds the field it names**, and any
  indexed field the dictionary no longer holds. Every field of the project is
  rebuilt when the change names no field the dictionary holds now: a field
  deleted or renamed away, an instrument, an upload of the whole dictionary,
  or more than 50 fields at once. Up to 2.4.0 every change rebuilt every
  field, so editing one label stopped the index for the whole project.
- **A renamed record** is indexed under its new ID by the next lookup. REDCap
  logs a rename under one of the two IDs; the module reads the other from the
  same log row.
- **What it does not see on its own:** a value written to the data table with
  no log row (another module's direct SQL, for example), and a log row that
  becomes visible more than an hour after later rows. The 7-day rebuild picks
  both up. The Validation scan reads the data table and is not affected.
- **Not used for a survey lookup with `where`**, which reads the whole searched
  field once under the survey's read budget, so a found, a filtered and an
  absent value take the same reads. A lookup in another project (`@UVEXISTS`
  with `"project"`) uses that project's index and data table once its
  agreement passes.
- **Size.** One row of `uv_lookup_key` per saved value of a searched field,
  about 100 bytes with its indexes. The cron drops the keys of a field no
  rule names and no lookup has asked for in 30 days; a field a rule names is
  kept.
- **When the index cannot work** (its tables cannot be read, or the database
  refuses its lock), the cron's summary line says so and the module log gets
  one `uv-lookup-index-unavailable` row a day.
- **Checked once a day.** The cron compares each built entry with the data
  table. An entry that names clearly fewer records than the table holds (its
  keys were lost: a table emptied, a restore of part of the database) answers
  no more and is built again in the same run; the summary line counts them.
  Up to 2.7.0 such an entry went on answering that a saved value is free
  until its 7 days were up.
- **Keys of several fields.** For `@UVUNIQUE` with `with`, or
  with scope `dag` or `event`, with `max` or without (up to 2.7.0 with `max`
  only). A value can be kept as one key together with
  other fields of the same entry (an arm code at one site, say), and with the
  event or the Data Access Group, so a count reads the records of that stratum
  and no others. The entries keyed are the ones the Validation scan reads: an
  event's row, and each repeating instance with the event's row merged in.
  The definition is kept in `uv_lookup_def`. The cron builds a large one in
  steps: a build it cannot finish in one run keeps its place for the next (in
  `uv_lookup_def.build_cursor`: a byte for how the build goes through the
  records, then the id of the last record it wrote, in clear as record ids are
  elsewhere in REDCap's tables), and the records already done are kept current
  meanwhile. A build lists the records that hold the first field, or walks
  REDCap's record index where that reads less.
- **Off switch.** The system setting *Live lookups — turn OFF the value index*
  makes every lookup read the data table again. A field of more than 50,000
  saved values is then checked by the Validation scan only. With it checked
  the index tables are not created; tables already there are left as they are.

## Verification

Both runtimes are checked against one fixture generated by the Python source of
truth (`qrcode_generation/check_characters.py`) — and not only the raw
check-character primitive, but the full runtime path the module actually uses:

- `tests/parity_js.cjs` / `tests/parity_php.php` — recompute every fixture row
  across all three sections: `compute` (the primitive, 574 rows across 15
  algorithms), `normalize` (Unicode dash folding / case / strip), and
  `scheme_ops` (append + validate = normalize → source → compute → compare,
  including every weighted scheme through `digits_only` and a `weighted_mod11`
  `X` check tail). 918 rows total.
- `tests/pooled_js.cjs` / `tests/pooled_php.php` — recompute the pooled-field
  parser for every case in `tests/pooled_fixture.json` (frozen from the verified
  browser parser), so the server pooled auditor can never drift from the client.
- `tests/risky_js.cjs` / `tests/risky_php.php` — lock the catastrophic-regex
  (ReDoS) gate to one shared pattern list in both runtimes (nested quantifiers
  AND repeated alternation/optional groups such as `(a|aa)+`), and prove the
  server never turns a PCRE engine failure into a false invalid-ID log.
- `tests/when_js.cjs` / `tests/when_php.php` — lock the `when` condition
  dialect (parse errors, evaluation verdicts, referenced-field extraction,
  caps) to `tests/when_fixture.json` in both runtimes, so the browser gate and
  the server audit can never disagree about a condition. `tests/when_dom_js.cjs`
  drives the browser gate itself: live dropdown/radio/checkbox flips, the
  server-folded constants, fail-open on an unparseable condition, and the
  guarantee that a gated-off rule never blocks a save. `tests/hook_php.php`
  additionally asserts that a condition over a field on another form is
  settled on the server and that the field's value is not sent to a page whose
  viewer may not read it (SEC-005), on data-entry forms and survey pages alike.
- `tests/when_fuzz_php.php` — the cases nobody thought of: `gen_when_fuzz.cjs`
  builds 6048 seeded conditions (valid ones from the grammar, plus mutated and
  hostile ones), freezes what the browser twin does with each, and the PHP
  engine must agree on every accept/reject, verdict and referenced-field list.
  This is what catches a numeric-vs-string comparison quietly drifting between
  the runtimes on inputs like `1e3`, `0x10` or `" 2 "`.
- `tests/branching_php.php` and `tests/branch_dom_js.cjs` — implement the SAME
  branched-validation scenario table on both sides (active branch, else
  branch, conflicts, per-branch blockSave/suggestFix, illegal-sharing
  wording), with the resolver semantics specified in `php/Branching.php`;
  `tests/hook_php.php` additionally drives branch selection through the whole
  server audit. `tests/pooled_dom_js.cjs` locks pooled chip severity (invalid
  and junk red, duplicates amber) with their non-color marks.
- `tests/annotation_php.php` — the `@UVALIDATE` parser and the shared rule
  validator (`checkFragment`) used by every configuration channel.
- `tests/code_scanner_php.php` — which fields get a camera Scan button and in
  which mode (`"scan":false` winning across branches and channels, the project
  and system settings), the separator chosen against the pooled parser, the
  `enter` key, the wording setting and its catalog. `tests/scanner_dom_js.cjs`
  drives the button and the dialog on a fake camera and a fake reader: the
  aiming frame, one read for a 2D code or Code 128 and two for Code 39, the
  choice between two IDs in the frame, the write with its events, a rack in
  reading order, Undo last, `expectedIds`, Enter as the separator, the light,
  the sounds, the idle switch-off, Try again and Reload the code reader,
  every failure message, and locked or read-only boxes;
  it also passes on `js/engine.min.js`. `tests/scan_decoder_js.cjs` reads the
  pictures of `tests/scan_corpus/` with the vendored reader, in a worker and in
  the page, and checks that nothing is fetched from outside the module.
- `tests/hook_php.php` — the whole `redcap_save_record` audit path against a
  framework mock that refuses settings reads without an explicit project id:
  privacy modes on success AND exception paths, event/instrument scoping,
  repeat instances, duplicate-field skips, per-rule isolation, keyed hashing,
  and the save-time `validateSettings` gate.
- `tests/window_js.cjs` / `tests/window_php.php` — the `@UVWINDOW` verdict
  (window bounds, units, `notFuture` against a given clock, date formats, leap
  days, year limits) in both runtimes from one fixture,
  `tests/window_fixture.json`. `tests/window_dom_js.cjs` drives the browser rule
  and `tests/window_module_php.php` the server side: annotation checks, the
  page fold of an off-page `from` date, the audit, reverse dependencies, the
  scan, the scan clock and the `window-timezone` setting.
  `tests/clock_zones_php.php` checks the old zone names that setting accepts on
  a server without `tzdata-legacy`.
- `tests/exists_php.php` — `@UVEXISTS` on the server: the grammar and
  dictionary checks, the page config without the lookup target, the
  `exists-check` endpoint (found / not found / could not check, a narrowed read
  that compares as the rule does and a miss confirmed by a full read, rights,
  throttle, surveys, the DAG-masked record),
  the audit, the chunked scan index and group-confined scans, letter case and
  numbers in both `@UVEXISTS` and `@UVUNIQUE`.
  `tests/exists_dom_js.cjs` drives the browser rule: asks on change and blur
  only, never blocks on *could not check*, the cache and stale replies, and
  Save asking nothing: a cached *not found* still blocks, however old.
  `tests/exists_where_php.php` and `tests/exists_where_dom_js.cjs` cover
  `where`: the grammar, the dictionary checks, the test of each entry (AND,
  OR, letter case, blanks, checkboxes, dates, decimal commas), the read that
  confirms a narrowed one, the fourth answer on the server and on the page,
  surveys, rights, `return`, the audit and the scan.
- `tests/lookup_php.php` / `tests/lookup_js.cjs` — how `@UVEXISTS` and
  `@UVUNIQUE` compare values (trim, letter case, numbers by value) in both
  runtimes from one fixture, `tests/lookup_fixture.json`.
  `tests/exists_cross_php.php` covers lookups in another project: the server
  switch, the alias, the searched project's agreement (one refusal for every
  reason, nothing read before it passes), rights there, the probe log, the
  budgets, the audit and the scan.
  `tests/exists_return_php.php` and `tests/exists_return_dom_js.cjs` cover
  `"return"`: the grammar and setup checks, the values the endpoint sends and
  the save writes, entries that disagree or sit in another group, rights, the
  agreement's list of fields another project may copy, and the page fill.
- `tests/range_js.cjs` / `tests/range_php.php` — the `@UVRANGE` verdict
  (edges, exact decimals past 2^53, comma decimals, what is not a number) in
  both runtimes from one fixture, `tests/range_fixture.json`, plus the grammar.
  `tests/range_dom_js.cjs` drives the browser rule (the note waits for the
  field to be left, each level's block, calc and read-only fields never block)
  and `tests/range_module_php.php` the server side: eligible fields, the audit,
  the scan and its per-branch detail line.
- `tests/delta_js.cjs` / `tests/delta_php.php` — the `@UVDELTA` verdict (exact
  changes past 2^53, percents without division, an earlier 0, direction, comma
  decimals, values too long to compare) in both runtimes from one fixture,
  `tests/delta_fixture.json`, plus the grammar. `tests/delta_dom_js.cjs` drives
  the browser rule (a live `vs` blocks, a saved one and a calc never do, two
  comparisons on one field) and `tests/delta_module_php.php` the server side:
  the hooks, the page fold, the audit on a classic project, across events and
  across instances, and the scan. `tests/delta_live_twin_php.php` and
  `tests/delta_live_twin_js.cjs` check every answer of the live run sheet
  (`docs/testbed/DELTA_LIVE_ACCEPTANCE.md`), and `tests/delta_mutations.py`
  fails when a suite lets a broken copy of the code through.
- `tests/growth_js.cjs` / `tests/growth_php.php` — growth references: the
  z-score in both runtimes from one fixture (`tests/growth_fixture.json`),
  2,880 points computed by WHO's own R code (`tests/who_golden.json`, made by
  `tools/who_golden.R` in the source repository; `tools/` is not in the
  release package), and 5,000 random points that must hash the same in
  both. The normal distribution function and its inverse behind the
  percentile are held to R's `pnorm` and `qnorm`
  (`tests/growth_normal_golden.json`, from `tools/normal_golden.R`); the
  percentile and the values at a z-score or percentile are held to 720
  points worked out at 50 digits (`tests/growth_outputs_golden.json`, from
  `tools/growth_outputs_golden.py`) and to a second hash of 3,000 random
  points. `growth_php.php` also covers
  a folder of extra references and every refusal of a broken index or table.
  `tests/growth_outputs_php.php` covers the catalog of values a rule can
  return (`php/growth_outputs.json`). `tests/growth_dom_js.cjs` drives the
  browser rule (live inputs, the notes that say why nothing was checked,
  withheld inputs, never blocking on saved or cross-event inputs) and
  `tests/growth_module_php.php` the server side: the grammar, the dictionary
  checks, the page's copy of the tables and its cap, the audit and the scan.
  `tests/growth_return_dom_js.cjs` and `tests/growth_return_module_php.php`
  cover the values a rule returns to fields: the fill on the page, and the one
  save that writes only what differs, in the order that lets a rule on a
  returned field see it. `tests/growth_curve_php.php` measures how close the
  chart's simplified curves lie to the exact ones on every bundled reference,
  `tests/growth_chart_module_php.php` covers the `show` grammar, the page's
  curves and their cap, and `tests/growth_chart_dom_js.cjs` the chart and
  table the browser draws from them.
- `tests/missing_codes_dom_js.cjs` / `tests/missing_codes_php.php` — a field
  marked with a missing data code is not judged, on the page, in the audit,
  in the scan or by the lookup endpoints; `@UVREQUIRED` counts it as an
  answer. `@UVWRITEONCE`, `@UVCOUNTER` and `@UVCONFIRM` read the code as
  written, and their own suites test that.
- `tests/required_dom_js.cjs` and `tests/required_pages_php.php` —
  `@UVREQUIRED`: the notice on a blank field, the gate and composition on the
  page, branching logic in the audit and the scan, and conditions across the
  pages of a survey.
- `tests/unique_dom_js.cjs`, `tests/unique_scope_php.php` and
  `tests/unique_also_scan_php.php` — `@UVUNIQUE`: the page check (transport,
  fail-open, cache, the `also` message), scopes and `with` placement, the
  survey budget, the data-table read and the bound on whole-field reads (again
  through a fake value index), and the lookups in the durable scan.
- `tests/choices_php.php` and `tests/choices_dom_js.cjs` — `@UVCHOICES`: the
  parser and its branches, and the filter on dropdowns, radios and checkboxes,
  a hidden selection kept and flagged, conflicts that never block.
- `tests/writeonce_php.php`, `tests/writeonce_dom_js.cjs` and
  `tests/writeonce_module_php.php` — `@UVWRITEONCE`: the verdict and the log
  reader, the lock on the page, roles, the audit and the scan.
  `tests/justify_php.php`, `tests/justify_js.cjs`, `tests/justify_dom_js.cjs`
  and `tests/justify_module_php.php` do the same for `@UVJUSTIFY`.
- `tests/counter_php.php`, `tests/counter_module_php.php`,
  `tests/counter_history_php.php` and `tests/counter_dom_js.cjs` —
  `@UVCOUNTER`: the grammar and the ledger against an in-memory store, the
  module's hooks, deleted and re-used record ids read from REDCap's log, and
  the read-only field on the page.
- `tests/confirm_php.php`, `tests/confirm_js.cjs`, `tests/confirm_dom_js.cjs`
  and `tests/confirm_module_php.php` — `@UVCONFIRM`: the verdict in both
  runtimes against one fixture, the grammar, the hooks and the pairing across
  the project, the mask, paste and save guard on the page, the audit and the
  scan.
- `tests/arith_php.php` / `tests/arith_js.cjs` — arithmetic in conditions:
  every case of `tests/arith_fixture.json` in both runtimes, as a test and as a
  gate. `tests/exact_rational_php.php` and `tests/exact_decimal_js.cjs` hold
  the exact numbers behind it to the same results, `tests/arith_dom_js.cjs`
  drives it on the page, `tests/arith_module_php.php` covers the project
  setting and the module, and `tests/walkers_php.php` / `tests/walkers_js.cjs`
  check that every function that reads a condition knows every kind of node.
- `tests/mlm_dom_js.cjs`, `tests/mlm_messages_dom_js.cjs` and
  `tests/message_i18n_php.php` — Multi-Language Management: translated choices
  and dialog labels, and a `message` given as a map of languages.
- `tests/docs_examples_php.php` / `tests/docs_examples_js.cjs` — every tag
  printed in `docs/action_tag_validation_examples.md` is parsed, and every
  `expect` line is judged by the server and replayed in the browser.
  `tests/docs_claims_php.php` checks that the docs name only settings, tables,
  crons, pages and actions that exist.
- The `scan_*` suites cover the Validation scan, and `tests/counter_mutations.py`,
  `tests/arith_mutations.py` and the other `*_mutations.py` runners fail when a
  suite lets a broken copy of the code through.
- `tests/a11y_dom_js.cjs` — the field-facing DOM contract: live-region status
  messages, `aria-describedby`/`aria-invalid`, label-based block dialogs,
  debounce, the read-only exemption, and survey muting of technical detail.

CI (`.github/workflows/parity.yml`) runs the JS suite on Node 20, the PHP suite
on PHP 7.4, 8.1, 8.3 and 8.4 (the declared floor is exercised, not just stated),
`php -l`-lints the PHP, checks the pooled fixture is regenerated, and builds a
release-shaped package to verify its layout. If either engine drifts, CI fails.
`.github/workflows/scan-database.yml` runs the SQL suite `tests/mysql/run.php`
on MySQL 5.7 and 8.0 and MariaDB 10.5 and 10.11, on every change to
`php/Scan/` or `tests/mysql/`. The list above is a selection; see
[`tests/README.md`](tests/README.md) for more of the suites.

The suites are in the repository, not in the release archive. The archive holds
only what a REDCap server needs, because REDCap serves every file of a module
folder by URL; `tools/package_rules.json` lists what it must not hold and CI
checks the built archive against it. Each PHP script under `tests/`, `tools/`
and `data/` also answers a web request with 404, for a server that holds a git
checkout instead of the archive. To run the suites, clone the repository.

## Use with AI coding agents

`skills/redcap-validation-architect` is an agent skill. It follows the open
[Agent Skills](https://agentskills.io) format, so Claude Code, OpenAI Codex,
Gemini CLI and Google Antigravity can load it. With the skill, an agent can:

- choose the right `@UV` tag for a field;
- write the annotation in the module's syntax;
- check the annotation with the module's own parser;
- test it against values that must pass and values that must fail;
- tag a whole data dictionary.

The skill edits only the Field Annotation of fields that already exist. It
proposes a new field only when one is truly needed, and adds it only if you
agree. It also keeps to these guardrails:

- It uses `confirm` when you do not say how strict a rule should be.
- Before a rule that can hold a save goes on a project that already has
  records, it tells you to run the Validation scan.
- It never uploads to a REDCap project unless you expressly authorise that
  upload.
- It works from the data dictionary and never from participant records.
- It shows each changed annotation, before and after, for your approval.
- It warns when your server runs a different module version from the skill.

The skill ships the module's PHP rule engine, so its checks work offline with
no REDCap server. They need PHP 7.4 or later with `mbstring` and `ctype`. The
skill is not in the module zip, so install it from a clone of this
repository:

```bash
git clone --depth 1 https://github.com/NghaReformer/redcap-universal-validator.git
# Claude Code: for all your projects, or use .claude/skills/ inside one project
cp -r redcap-universal-validator/skills/redcap-validation-architect ~/.claude/skills/
# Codex, Gemini CLI and Antigravity: for all your projects, or use .agents/skills/ inside one project
cp -r redcap-universal-validator/skills/redcap-validation-architect ~/.agents/skills/
```

Gemini CLI can also install the skill straight from GitHub:

```bash
gemini skills install https://github.com/NghaReformer/redcap-universal-validator.git --path skills/redcap-validation-architect
```

Then ask your agent something like "add validation to this REDCap data
dictionary" or "write a @UVWINDOW for a visit 21 to 35 days after
enrolment". The skill's version matches the module release it was built
from, and CI checks that the two stay in step.

In a test of 33 annotation tasks graded by the module's own parser and
verdict code, Claude Code passed 4 without the skill and 32 with it. It passed
33 once one unclearly worded task was reworded and run again. The tasks, the grader
and the results are in [`tools/skill_evals`](tools/skill_evals/README.md).

## Install

See [`docs/INSTALL.md`](docs/INSTALL.md), or the
[install page](https://nghareformer.github.io/redcap-universal-validator/install/)
on the documentation site.

## Develop

```bash
node tests/parity_js.cjs      # JS engine vs fixture (compute + normalize + scheme_ops)
php  tests/parity_php.php      # PHP port vs fixture (PHP 7.4+, needs mbstring + ctype)
node tests/pooled_js.cjs      # JS pooled parser vs pooled_fixture.json
php  tests/pooled_php.php      # PHP pooled parser vs pooled_fixture.json
node tests/risky_js.cjs       # JS ReDoS gate vs risky_patterns.json
php  tests/risky_php.php       # PHP ReDoS gate + server-behavior checks
node tests/when_js.cjs        # JS "when" evaluator vs when_fixture.json
php  tests/when_php.php        # PHP "when" evaluator vs the same fixture
node tests/gen_when_fuzz.cjs  # regenerate the seeded when-fuzz fixture
php  tests/when_fuzz_php.php   # PHP "when" engine vs the JS twin (6048 fuzz cases)
node tests/when_dom_js.cjs    # "when" gate DOM contract (live refs, folded consts, fail-open)
php  tests/branching_php.php   # branch resolver (shared fields -> branch rules)
php  tests/registry_php.php    # mode registry (php/modes.json): frozen maps, coverage, bad file
node tests/gen_mode_registry.cjs # rewrite the generated blocks in js/engine.js after editing php/modes.json or php/growth_outputs.json
node tools/build_engine_min.cjs  # rebuild js/engine.min.js after editing js/engine.js (--check: fail if stale; needs npx)
node tests/engine_min_js.cjs     # js/engine.min.js names the current source, and every browser suite passes on it
node tests/branch_dom_js.cjs  # branched validation DOM contract (active/else/conflict)
node tests/constraint_dom_js.cjs # @UVASSERT constraint DOM contract (assert test, compose, branches)
node tests/required_dom_js.cjs   # @UVREQUIRED required DOM contract (blank, when-gate, compose)
node tests/unique_dom_js.cjs     # @UVUNIQUE unique DOM contract (transport, fail-open, cache)
php  tests/unique_also_scan_php.php  # @UVUNIQUE lookups in the durable scan: settled, re-read by form, never findings
node tests/window_js.cjs         # @UVWINDOW verdict vs window_fixture.json
php  tests/window_php.php         # @UVWINDOW verdict, PHP twin, same fixture
node tests/window_dom_js.cjs     # @UVWINDOW DOM contract (messages, clock, snapshot, guard)
php  tests/window_module_php.php  # @UVWINDOW hooks, page fold, audit, scan, clock and time zone
php  tests/value_stamps_php.php   # @UVWINDOW save days read from a mock of REDCap's log
php  tests/clock_zones_php.php    # old time zone names, with and without tzdata-legacy
php  tests/exists_php.php         # @UVEXISTS grammar, hooks, endpoint, audit and scan index
php  tests/exists_cross_php.php   # @UVEXISTS in another project: agreement, rights, probe log, budgets
node tests/exists_dom_js.cjs      # @UVEXISTS DOM contract (asks on change, could-not-check, cache)
php  tests/exists_return_php.php  # @UVEXISTS "return": grammar, setup checks, endpoint values, save write, rights
node tests/exists_return_dom_js.cjs  # @UVEXISTS "return": fields filled, emptied or left on the page
php  tests/exists_where_php.php   # @UVEXISTS "where": grammar, setup checks, entry tests, confirm read, audit, scan
node tests/exists_where_dom_js.cjs   # @UVEXISTS "where": the filtered line, whereMessage and languages, surveys
php  tests/lookup_php.php         # @UVEXISTS/@UVUNIQUE comparison key vs lookup_fixture.json
node tests/lookup_js.cjs          # the same comparison key, JS twin, same fixture
node tests/range_js.cjs          # @UVRANGE verdict vs range_fixture.json
php  tests/range_php.php          # @UVRANGE verdict and grammar, PHP twin, same fixture
node tests/range_dom_js.cjs      # @UVRANGE DOM contract (note on leave, per-level block, calc)
php  tests/range_module_php.php   # @UVRANGE eligible fields, audit, scan and report detail
node tests/delta_js.cjs          # @UVDELTA verdict vs delta_fixture.json
php  tests/delta_php.php          # @UVDELTA verdict and grammar, PHP twin, same fixture
node tests/delta_dom_js.cjs      # @UVDELTA DOM contract (live vs blocks, saved vs and calc never block)
php  tests/delta_module_php.php   # @UVDELTA hooks, page fold, audit across events and instances, scan
php  tests/delta_live_twin_php.php # @UVDELTA live run sheet: every answer, from the module
node tests/delta_live_twin_js.cjs  # @UVDELTA live run sheet: every note, from the engine
python3 tests/delta_mutations.py   # @UVDELTA: every mutation must make a named suite fail
php  tests/writeonce_php.php      # @UVWRITEONCE verdict and the log reader vs writeonce_fixture.json
node tests/writeonce_dom_js.cjs   # @UVWRITEONCE page lock (read-only, nothing posted disabled, a change undone)
php  tests/writeonce_module_php.php # @UVWRITEONCE hooks, roles, page, audit, scan
php  tests/writeonce_live_twin_php.php # @UVWRITEONCE live run sheet: every answer but I4, from the module
node tests/writeonce_live_twin_js.cjs  # @UVWRITEONCE live run sheet: every lock and note, from the engine
python3 tests/writeonce_mutations.py   # @UVWRITEONCE: every mutation must make a named suite fail
php  tests/justify_php.php        # @UVJUSTIFY reason given vs justify_fixture.json, grammar, registry flags
node tests/justify_js.cjs         # @UVJUSTIFY reason given, browser twin, same fixture
node tests/justify_dom_js.cjs     # @UVJUSTIFY page: a reason releases the modes it stands for
php  tests/justify_module_php.php # @UVJUSTIFY hooks, page config, audit, legacy and durable scan
php  tests/justify_live_twin_php.php # @UVJUSTIFY live run sheet: every answer, from the module
node tests/justify_live_twin_js.cjs  # @UVJUSTIFY live run sheet: every note, hold and dialog line, from the engine
python3 tests/justify_mutations.py   # @UVJUSTIFY: every mutation must make a named suite fail
node tests/growth_js.cjs         # growth references: z-scores and outputs vs growth_fixture.json, WHO golden, R pnorm/qnorm, mpmath outputs, two parity hashes
php  tests/growth_php.php         # growth references, PHP twin, same fixture, extra folder
php  tests/growth_outputs_php.php # @UVRANGE "return" catalog: outputs, key grammar, engine copy, bad file
node tests/growth_dom_js.cjs     # growth references DOM contract (inputs, notes, withheld, no block)
php  tests/growth_module_php.php  # growth references: grammar, dictionary, page tables, audit and scan
node tests/growth_return_dom_js.cjs  # @UVRANGE "return": values written into fields on the page
php  tests/growth_return_module_php.php  # @UVRANGE "return": the save writes them once; grammar, hook, branches; the scan reports stale ones
php  tests/growth_curve_php.php   # @UVRANGE "show": chart curves within 0.5 of the exact ones, payload, span, table rows
php  tests/growth_chart_module_php.php  # @UVRANGE "show": grammar, page curves and cap; --write refreshes growth_chart_fixture.json
node tests/growth_chart_dom_js.cjs  # @UVRANGE "show": the chart and the table on the page, parity with the server, MLM
node tests/missing_codes_dom_js.cjs  # Missing Data Codes on the page, every mode
php  tests/missing_codes_php.php     # Missing Data Codes in the audit, scan, endpoints and page config
php  tests/required_pages_php.php    # @UVREQUIRED: branching logic in the audit and scan, multi-page survey conditions
php  tests/unique_scope_php.php      # @UVUNIQUE: "dag" scope with ungrouped records, "with" placement, throttle answer, one read per save
php  tests/survey_shape_php.php      # survey page config: no condition text, snapshot names or reasons; only this page's configuration errors
php  tests/choices_php.php           # @UVCHOICES parser and branches
node tests/choices_dom_js.cjs        # @UVCHOICES filter on the page (dropdown, radio, checkbox, a hidden selection kept)
node tests/rights_required_js.cjs   # @UVREQUIRED: style passes per click and save with 50 to 2,000 fields, nothing to pick, sliders, rich text
php  tests/rights_required_php.php   # @UVREQUIRED for 20 kinds of person: page, save audit, scan, made-up requests
php  tests/rights_required_config_php.php    # @UVREQUIRED: forms of the tag that work, and those refused with words that help
php  tests/rights_required_settings_php.php  # @UVREQUIRED: the settings dialog against the tag, and beside every other tag
php  tests/rights_required_events_php.php    # @UVREQUIRED with events, arms and repeating forms
php  tests/rights_required_shared_php.php    # @UVREQUIRED: one tag on fields of two forms
node tests/rights_choices_steps_js.cjs  # @UVCHOICES: lookups one change costs with 100, 200 and 500 filtered dropdowns
php  tests/rights_choices_php.php    # @UVCHOICES for 20 kinds of person: what is offered, what the page gives away, audit, scan
php  tests/rights_choices_findings_php.php  # @UVCHOICES: one block for each server-side finding of 2026-12-12
php  tests/rights_choices_memory_php.php    # @UVCHOICES: a form under a 512 MB limit, up to 20 fields x 5,000 choices x 200 tags
php  tests/counter_php.php           # @UVCOUNTER grammar and ledger (in-memory)
php  tests/counter_module_php.php    # @UVCOUNTER through the module: field and dictionary hooks, page, save, audit
php  tests/counter_history_php.php   # @UVCOUNTER: deleted and re-used record ids read from REDCap's log
node tests/counter_dom_js.cjs        # @UVCOUNTER field on the page (read-only, never holds the save)
python3 tests/counter_mutations.py   # @UVCOUNTER: every mutation must make a named suite fail
php  tests/confirm_php.php           # @UVCONFIRM verdict vs confirm_fixture.json, grammar, registry, report wording
node tests/confirm_js.cjs            # the same cases, browser twin
node tests/confirm_dom_js.cjs        # @UVCONFIRM on the page (mask, Show, paste refused, save guard)
php  tests/confirm_module_php.php    # @UVCONFIRM through the module: hooks, pairing, audit, scan
python3 tests/confirm_mutations.py   # @UVCONFIRM: every mutation must make a named suite fail
php  tests/arith_php.php             # arithmetic in conditions vs arith_fixture.json
node tests/arith_js.cjs              # the same cases, browser twin
node tests/arith_dom_js.cjs          # arithmetic on the page (constraint and required)
php  tests/arith_module_php.php      # arithmetic: the project setting, the Configure dialog, the module
php  tests/exact_rational_php.php    # the exact numbers behind arithmetic (ExactDecimal)
node tests/exact_decimal_js.cjs      # the same, browser twin, against BigInt
php  tests/walkers_php.php           # every function that reads a condition knows every kind of node
node tests/walkers_js.cjs            # the same, browser twin
python3 tests/arith_mutations.py     # arithmetic: every mutation must make a named suite fail
php  tests/docs_examples_php.php     # every tag in the examples guide parses; expect lines judged
node tests/docs_examples_js.cjs      # the guide's expect lines replayed in the browser engine
node tests/pooled_dom_js.cjs  # pooled chip severity colors + marks
php  tests/annotation_php.php  # @UVALIDATE parser + shared rule validator
php  tests/hook_php.php        # redcap_save_record audit path (mocked framework)
php  tests/docs_claims_php.php # scan docs name only settings, tables, crons, pages and actions that exist
node tests/a11y_dom_js.cjs    # field DOM contract (a11y, debounce, survey, readonly)
node tests/config_notice_js.cjs     # page-level config-error notice; a config of another configShape is not read
node tests/dispatch_notice_js.cjs   # dispatcher config-error routing
node tests/gen_pooled_fixture.cjs   # regenerate pooled_fixture.json after a parser change
node tests/package_contents_js.cjs  # the release archive holds no test, tool or development file
php  tests/cli_guard_php.php        # every PHP script under tests/, tools/ and data/ refuses a web request
php  tests/return_in_loop_php.php   # no loop over a call's array returns an array variable (PHP frees the array too early)
```

The block lists a selection of the suites. Every suite is a file under
`tests/`, and [`tests/README.md`](tests/README.md) describes many of them.

`js/engine.js` is vendored from the `qrcode_generation` repo with a set of
documented deviations (config source, UI-layer security hardening, and the
`INSPIREUniversalValidator` namespace); see [`js/README.md`](js/README.md) for the
authoritative list, how to re-vendor without losing them, and how the cross-repo
fixture contract keeps the two repos in sync. There is also a manual REDCap test
checklist in [`docs/TESTING.md`](docs/TESTING.md).

## Where this fits

The module is complete on its own. It makes no outbound call: every check runs
in the browser or on the REDCap server, and nothing is sent anywhere else. It
does not issue IDs with check characters: it checks the ones your label
printer, registry or spreadsheet issues, as long as they use one of the
module's check-character algorithms or a pattern. The one number it gives is a
`@UVCOUNTER` sequence number, kept in the module's own ledger on the REDCap
server.

[Action tag examples](docs/action_tag_validation_examples.md): every tag from
its simplest form to its most complete, with tested values, a cookbook and a
cheat sheet. For complete, copyable region/site dropdown rules, see
[the region/site annotation](docs/region-site-choices-example.txt).

## License

The module's code is under the MIT licence, see [`LICENSE`](LICENSE).

The WHO growth tables are not. The files in
[`data/references/who/`](data/references/who/) and the copies of them the
browser loads from `js/growth/` are the LMS tables of the WHO `anthro` and
`anthroplus` R packages, copyright World Health Organization, under the GNU
General Public License version 3 (`anthroplus`: version 3 or later). They stay
under that licence, whose text is
[`data/references/who/LICENSE`](data/references/who/LICENSE); the sources and
commits are in [`data/references/who/README.md`](data/references/who/README.md).
The module reads them as data. If you redistribute the module, keep those
files, their README and that licence together.

The code reader of the camera Scan button, in
[`js/vendor/zxing-wasm/`](js/vendor/zxing-wasm/), is zxing-wasm under the MIT
licence, with its `.wasm` built from zxing-cpp under the Apache License 2.0;
both licence texts sit beside the files.

What else the module ships from elsewhere, and the licensing questions still
open, are in [`data/NOTICE.md`](data/NOTICE.md).
