# Universal REDCap Validation Toolkit — User & Training Guide

A hands-on guide to validating IDs, codes, and structured text in REDCap with the
**Universal REDCap Validation Toolkit** external module as it stood at v0.8.0, when it was called Universal Field Validator. It catches a mistyped
participant ID, a mis-scanned specimen barcode, or an off-format lab number while
the person who typed it is still looking at the field — before the bad value ever
reaches your dataset.

This guide is written as training content: each Part stands on its own and maps
to one slide group, so it doubles as the script for a presentation.

---

## Who this guide is for

| You are… | Read | Start at |
|---|---|---|
| A **REDCap administrator** installing the module on the server | Parts 1, 2, 7 | [Part 2](#part-2-install-and-enable-the-module) |
| A **project designer / data manager** writing validation rules | Parts 1, 3, 4, 6, 8 | [Part 3](#part-3-configure-validation-rules) |
| **Data-entry staff or a survey respondent** who just wants to know what the messages mean | Parts 1, 5 | [Part 5](#part-5-what-the-person-entering-data-sees) |

## Contents

- [Part 1: Core concepts](#part-1-core-concepts)
- [Part 2: Install and enable the module](#part-2-install-and-enable-the-module)
- [Part 3: Configure validation rules](#part-3-configure-validation-rules)
- [Part 4: Validation scenarios](#part-4-validation-scenarios)
- [Part 5: What the person entering data sees](#part-5-what-the-person-entering-data-sees)
- [Part 6: Format patterns and safety](#part-6-format-patterns-and-safety)
- [Part 7: Server-side audit and privacy](#part-7-server-side-audit-and-privacy)
- [Part 8: Troubleshooting and FAQ](#part-8-troubleshooting-and-faq)
- [Appendix A: Algorithm reference](#appendix-a-algorithm-reference)
- [Appendix B: Algorithm shorthands](#appendix-b-algorithm-shorthands)
- [Appendix C: Rule option reference](#appendix-c-rule-option-reference)
- [Appendix D: Safe vs risky patterns](#appendix-d-safe-vs-risky-patterns)
- [Appendix E: Copy-paste cheat sheet](#appendix-e-copy-paste-cheat-sheet)

---

## Part 1: Core concepts

### The problem it solves

REDCap's stock validation checks *shape* — is this a date, a number, an email?
It cannot tell that `TB-004821` was meant to be `TB-004822`, because both are
valid-looking text. In a multi-site study those single-character slips turn into
hours of reconciliation: specimens that cannot be matched to a participant,
duplicate records, lab results filed against the wrong ID.

This module adds two kinds of checking that stock REDCap does not:

1. **Check-character validation** — many IDs are minted with a trailing
   *check character* computed from the rest of the ID. Recomputing it catches
   almost every single-character typo and digit swap, including the ones a
   format check can never see (a `3` typed as an `8` keeps the same shape).
2. **Format (regex) validation set per rule** — a project designer defines the
   exact shape of a code (`FC` + four digits, a six-digit sequence, a year), and
   typists get progressive "what's still missing" guidance as they type. In
   stock REDCap a custom regex type has to be added server-wide by an admin; here
   it is a per-rule setting.

Both run live in the browser, and both are re-checked on the server after save.

### Vocabulary

- **Check character** — the last one or two characters of an ID, derived by an
  algorithm (ISO 7064, Damm, Verhoeff, Luhn, and the weighted schemes) from
  everything before it. Change any character and the check no longer matches.
- **Payload** — the part of the ID the algorithm runs its math over (see
  **source** below).
- **Normalize / strip** — before checking, the value is upper-cased, Unicode
  dashes are folded to `-`, and configured separators (dash, slash, space,
  underscore, pipe, backslash by default) are removed. So `tbabc 00239` and
  `TBABC-00239` are treated identically.
- **Single vs pooled field** — a *single* field holds one ID. A *pooled* field
  is one box holding several IDs (a tube rack scanned into one Notes field, say),
  which the module splits into members.
- **Enforcement mode** — per rule, what happens on an invalid value:
  *Informational* (message only), *Advisory* (ask before saving), or
  *Compulsory* (block the browser save). See [Part 3](#enforcement-modes).
- **Configuration channel** — the three interchangeable ways to attach a rule to
  fields: the Configure dialog, fast entry, and `@UVALIDATE` annotations.

### How it works

A REDCap administrator installs the module once. Each project enables it and adds
rules on its settings screen (or via field annotations). On every form and
survey, the module reads its rules, builds a configuration object, and injects
the verified engine (`js/engine.js`) that does the live checking. A separate
server hook re-checks each saved value as a best-effort audit.

```mermaid
flowchart TD
    subgraph CONFIG["Configure once (project designer)"]
        A1["Configure dialog<br/>(one rule, many fields)"]
        A2["Fast entry<br/>(comma/space field names)"]
        A3["@UVALIDATE annotations<br/>(Online Designer / data dictionary CSV)"]
    end

    A1 --> B["UniversalValidator.php<br/>reads settings + data dictionary,<br/>validates rules, builds config"]
    A2 --> B
    A3 --> B

    B -->|"on every form &amp; survey"| C["Injects inert JSON config<br/>+ js/engine.js (verified engine)"]
    C --> D["Browser: live as-you-type check<br/>green verified / blue typing / red error"]
    D --> E{"Enforcement<br/>(per rule)"}
    E -->|Informational| E1["Show message only"]
    E -->|Advisory| E2["Warn: 'Save anyway?'"]
    E -->|Compulsory| E3["Block the browser save"]

    B -.->|"after each save"| F["redcap_save_record hook"]
    F --> G["php/CheckCharacter.php<br/>re-checks with the same rules"]
    G --> H["Module log audit<br/>(best-effort; API/import coverage varies)"]

    classDef browser fill:#eef7ef,stroke:#2e7d32,color:#14532d;
    classDef server fill:#eaf2fb,stroke:#0067c0,color:#0b3a66;
    class C,D,E,E1,E2,E3 browser;
    class B,F,G,H server;
```

### Where validation runs — and where it does not

| Path | Live check as you type | Can block the save | Logged by the audit |
|---|:---:|:---:|:---:|
| Data-entry **form** (browser) | ✅ | ✅ *Compulsory* | ✅ |
| **Survey** page (browser) | ✅ | ✅ *Compulsory* | ✅ |
| **API** write | ❌ | ❌ never | ⚠️ version-dependent |
| **Data Import Tool** | ❌ | ❌ never | ⚠️ version-dependent |

Two limits to keep in mind from the start:

- **Check-character and format rules attach to Text and Notes fields only.**
  Pointing a Single-value or Pooled rule at a dropdown, radio, date, or calc
  field produces a configuration error. The newer **Constraint** (`@UVASSERT`)
  and **Required** (`@UVREQUIRED`) rules are wider: they also accept dropdown,
  radio, yes/no, true/false, SQL and slider fields (constraints additionally accept
  calc; a Required rule rejects calc because the person entering data cannot
  fill one). See the README sections on those two tags.
- **The browser is the enforcement point.** *Compulsory* blocks a human form or
  survey save; it cannot stop an API or import write. The server audit is a
  detection log that fires *after* the write, and whether it covers API and Data
  Import Tool writes **depends on your REDCap version** — verify it on your own
  instance before relying on it (see [Part 7](#part-7-server-side-audit-and-privacy)).

---

## Part 2: Install and enable the module

*Audience: REDCap administrators and project administrators.*

### Requirements

- REDCap **13.7.0+**
- PHP **7.4.0+** with the `mbstring` and `ctype` extensions (both ship enabled in
  standard PHP builds; some minimal builds omit them)
- External Module Framework **v14** (declared in `config.json`)

### 1. Install on the server (administrator, once)

**From a downloaded copy**

1. Put the module folder under `redcap/modules/` named with its version, e.g.
   `redcap/modules/universal_validator_v0.8.0/`. The folder must contain
   `config.json` at its top level. (REDCap reads the version from the folder
   name — the module has no separate version field.)
2. Go to **Control Center → External Modules → Manage**. The module appears as
   available. Click **Enable**.

**From the REDCap repository** (once published): Control Center → External
Modules → **View modules available in the repository** → find *Universal REDCap
Validation Toolkit* → **Download** → **Enable**.

### 2. Enable on a project (project administrator)

Project **External Modules** page → **Enable a module** → *Universal REDCap
Validation Toolkit* (called Universal Field Validator up to 2.4.x).

### 3. Set the project-level privacy option

There is one project-level setting, **How to log invalid values caught by the
post-save audit**. It controls how the after-save audit stores the invalid value
and the record ID. Pick the mode your data-governance policy allows *before*
turning the module loose on real IDs — details in
[Part 7](#part-7-server-side-audit-and-privacy). The default (**hashed**) is a
safe starting point.

Then add rules ([Part 3](#part-3-configure-validation-rules)) and confirm it
works ([Part 4](#part-4-validation-scenarios)).

> The module injects its own JavaScript. The JavaScript Injector module is **not**
> required and should not also carry an ID-check script for the same fields.

---

## Part 3: Configure validation rules

*Audience: project designers and data managers. This is the core of the guide.*

**One rule = one kind of validation, applied to any number of fields.** A rule
says "these fields all hold IDs minted with ISO 7064 Mod 37,36" or "these fields
must match `FC[0-9]{4}`". Add one rule per *kind* of field, not one per field.

### The three configuration channels

All three produce the same internal rule and can be mixed freely across a project.

| Channel | Best when | Where |
|---|---|---|
| **Configure dialog** | You have a handful of rules and want a guided form | Project → External Modules → *Universal REDCap Validation Toolkit* → **Configure** |
| **Fast entry** | One rule covers many fields and you know their names | The "Fast entry" box inside a dialog rule |
| **`@UVALIDATE` annotations** | Bulk setup — tagging many fields, or configuring as you design | The Online Designer's Action Tags box, or the `field_annotation` column of the data dictionary CSV |

A field claimed by **two** rules shows a configuration error rather than running
two conflicting validators. Give each field exactly one rule.

### Anatomy of a rule

Every rule is built from the same options, whichever channel you use. The dialog
uses hyphenated labels; the `@UVALIDATE` JSON uses camelCase keys. They map
one-to-one:

| Dialog field | JSON key | Applies to | Default | What it does |
|---|---|---|---|---|
| Field type | `type` | all | `single` | `single` (one ID per field) or `pooled` (several IDs in one box) |
| Field(s) / Fast entry | *(the field name)* | all | — | Which field(s) the rule validates |
| Check-character method | `algorithm` | all | `iso7064_mod37_36` | The check algorithm, or `none` for format-only. See [Appendix A](#appendix-a-algorithm-reference) |
| What the check runs over | `source` | all | `normalized_id` | `normalized_id` (whole ID), `digits_only`, or `sequence_only` (trailing number) |
| Optional format pattern | `pattern` | all | — | A regex the value must match. Required when `algorithm` is `none`. See [Part 6](#part-6-format-patterns-and-safety) |
| Separators to ignore | `strip` | all | dash, slash, space, underscore, pipe, backslash | Characters removed before checking |
| Extra characters to keep | `keepChars` | pooled | — | Rarely needed; keeps extra characters when splitting a pool |
| Exact ID length(s) | `idLengths` | pooled | — | e.g. `[9]` or `"10, 12"`; overrides the min/max range |
| Minimum ID length | `idMinLen` | pooled | `8` | Used only if exact lengths are blank |
| Maximum ID length | `idMaxLen` | pooled | `14` | Must be **less than 2× the minimum** |
| Expected number of IDs | `expectedIds` | pooled | — | Warns if the pool holds a different count |
| On an invalid value | `blockSave` | all | `off` | Enforcement: `off`, `confirm`, or `hard`. See below |
| Only validate when | `when` | all | — | A REDCap-style condition; the rule validates only while it is true. See [Scenario 9](#scenario-9-conditional-validation-with-the-when-key) |
| Rule label | `note` | all | — | Your own name for the rule (admin-facing only; never shown to typists) |

> **`note` is a label, not a message.** It helps you organize rules ("Specimen
> IDs", "Legacy screening codes"). It is not shown to the person entering data,
> and there is no per-rule custom error message — the module writes the wording
> itself so it can pinpoint *which* character is wrong (see
> [Part 5](#part-5-what-the-person-entering-data-sees)).

### Choosing an algorithm

Match the method to **how the IDs were minted**. If you do not know, ask whoever
generates them; the wrong algorithm flags every value as invalid.

| Your IDs are… | Use |
|---|---|
| Minted by the companion QR/ID generator (its default) | `iso7064_mod37_36` (the module default) — letters + digits |
| Digits only, need a strong check | `iso7064_mod11_10`, or `iso7064_mod97_10` for longer numbers |
| Letters only | `iso7064_letters1` / `iso7064_letters2` |
| GS1 / GTIN / EAN / UPC barcodes | `gs1_mod10` |
| US bank routing numbers | `aba_mod10` |
| ICAO passport MRZ (digit fields) | `mrz_mod10` |
| ISBN-10 (≤ 9-digit payloads) | `weighted_mod11` |
| A fixed shape but **no** check character | `none` + a `pattern` |

A note on strength, straight from the module's own docs: the three Mod-10
schemes (`gs1`, `aba`, `mrz`) catch every single-digit error at any length but
miss adjacent swaps of digits differing by 5. `weighted_mod11` (ISBN-10) is fully
strong **only up to 9 digits**; at 10+ digits one position goes blind to
substitutions, so prefer `iso7064_mod11_2` or `iso7064_mod97_10` for longer
numbers. Luhn is the weakest of the digit methods and is offered for compatibility
only. `iso7064_letters1` is for letters only, as the table says: it counts `0` as
`Q`, `1` as `R` and so on, so in IDs that mix letters and digits it misses 1.4 % of
single wrong characters. `aba_mod10` is made for the 9 digits of a routing number;
at some other lengths it also misses a swap of the last two digits.

### The `source` modifier

`source` controls what the algorithm runs over:

- `normalized_id` (default) — the whole normalized ID.
- `digits_only` — only the digits. Use when a mixed ID's check protects just its
  numeric part. **Caveat:** letters are then ignored, so a letter typo will not be
  caught. Example: with `iso7064_mod11_10` + `digits_only`, `TBABC-00239` mints to
  `TBABC-002396` — but `TZABC002396` (a changed letter, dropped dash) also
  validates, because only the digits `00239` and the check `6` are examined.
- `sequence_only` — only the trailing number. Use when a running sequence at the
  end carries the check and the prefix is decorative.

<a id="enforcement-modes"></a>
### Enforcement modes

`blockSave` decides what happens when the value is invalid. **All three are
browser behaviors** — none can block an API or import write.

| Dialog label | `blockSave` | Behavior |
|---|---|---|
| Informational | `off` (default) | Show the message under the field; the save proceeds |
| Advisory | `confirm` | On save, a dialog asks to confirm before writing an invalid value |
| Compulsory | `hard` | Block the browser form/survey save until the value is fixed |

*Compulsory* never traps a **read-only** field — someone who cannot edit the
value is not blocked by it. That includes a `@READONLY` radio, yes/no or
autocomplete dropdown, and a field whose row branching logic or `@HIDDEN` hides. Start new rules at *Informational* to see what they
catch, then tighten to *Advisory* or *Compulsory* once you trust them.

### `@UVALIDATE` annotation syntax

Three forms, from simplest to fullest:

```text
@UVALIDATE                                            default check (ISO 7064 Mod 37,36), message only
@UVALIDATE=verhoeff                                   pick the algorithm by name (or a shorthand)
@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","blockSave":"hard"}   full rule as JSON
```

Rules for the annotation form:

- Use **double quotes** inside the JSON. Single-quoted JSON is rejected.
- Spaces may stand around the `=`, and a long JSON value may start on the next
  line: `@UVALIDATE = {"blockSave":"hard"}` reads the same as
  `@UVALIDATE={"blockSave":"hard"}`. This holds for every tag of the module.
- The module does not read REDCap's `@IF(...)`. A module tag inside it would
  apply whatever the condition says, so it is refused with a configuration
  error. Put the tag outside `@IF` and give the rule a `"when"` with the
  condition instead. (The condition is read for one thing only: whether a
  `@HIDDEN` inside `@IF` hides a `@UVREQUIRED` field from the audit and the scan.)
- A tag name inside the value of another tag is text, not a tag. A
  `"message"` that names `@UVREQUIRED`, or `@DEFAULT='see @UVALIDATE rules'`,
  makes no rule. The same holds for a name that follows a letter or digit,
  such as `email@UVREQUIRED.org`. A tag starts the annotation, follows a space
  or a line break, or follows the closing quote, brace or parenthesis of
  another tag's value.
- `algorithm` accepts case-insensitive **shorthands** (`3736`, `9710`, `mod10`,
  `gs1`, `isbn`, `regex`, …) — see [Appendix B](#appendix-b-algorithm-shorthands).
- **Fields with identical tags are grouped into one rule** automatically. Tag 50
  specimen fields with the same `@UVALIDATE=...` and they become one rule.
- A malformed tag (typo'd key, unknown algorithm, bad JSON, or a tag on a
  non-Text/Notes field) shows a configuration error — never a silent no-op.
- **Bulk setup:** put the tag in the `field_annotation` column of the data
  dictionary CSV, fill it down for every field you want, and upload the
  dictionary once.

> **Save-time safety:** whichever channel you use, an invalid rule (unknown
> algorithm, non-compiling or catastrophic regex, unsafe pooled lengths,
> unsupported field type) is rejected **when you press Save in the Configure
> dialog**, with a message naming the rule. A bad rule never reaches data-entry
> staff silently.

---

## Part 4: Validation scenarios

*Audience: project designers. Every value below is a real pass/fail case from the
module's own test fixtures.* Each scenario shows the rule **both** as dialog
settings and as a `@UVALIDATE` annotation.

### Scenario 1: Participant ID with a check character (the flagship)

**Goal.** Participant IDs are minted with the default ISO 7064 Mod 37,36 check.
Catch mis-keyed IDs at entry.

**Rule.**

- *Dialog:* Field type **Single**, Check-character method **ISO 7064 Mod 37,36
  (default)**, On an invalid value **Advisory**.
- *Annotation:* `@UVALIDATE={"blockSave":"confirm"}` (or bare `@UVALIDATE` for
  message-only).

**Try it.**

| Value | Result | Why |
|---|---|---|
| `0ABC00001W` | ✅ verified | `W` is the correct check character for `0ABC00001` |
| `0ABC00001X` | ❌ invalid | `X` does not match — a typo in the check or the body |

**What the typist sees.** Green *"✓ ID verified — the check character matches."*
for the first; red *"✗ This ID's check character does not match — probably a typo
or mis-scan…"* for the second, plus a conditional hint about what the last
character should be if the rest is right.

### Scenario 2: Specimen code with a strict format and no check character

**Goal.** Specimen labels are `FC` followed by exactly four digits. There is no
check character — enforce the shape and hard-block bad ones.

**Rule.**

- *Dialog:* Field type **Single**, Check-character method **No check character**,
  Format pattern `FC[0-9]{4}`, On an invalid value **Compulsory**.
- *Annotation:* `@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","blockSave":"hard"}`

**Try it.**

| Value | Result | Why |
|---|---|---|
| `FC0001` | ✅ format OK | Matches `FC` + 4 digits |
| `FC001` | ❌ incomplete | Only three digits |
| `FCABCD` | ❌ format error | Letters where digits are required |

**What the typist sees.** While typing `FC00`, blue *"… format OK so far —
remaining: 2 × digit."* On `FCA`, red *"✗ FORMAT error at character 3: expected
digit, got A."* On `FC0001`, green *"✓ ID format OK. (This project's IDs carry no
check character, so typos that keep the format cannot be detected.)"* On a
*Compulsory* rule, an incomplete value blocks the save until fixed.

### Scenario 3: Site-prefixed IDs with separators

**Goal.** IDs look like `TBABC-00239` with a dash, and carry the default check.
You do **not** want the dash to interfere with checking.

**Rule.** Same as Scenario 1 — no extra work. The default `strip` already removes
dashes, slashes, spaces, underscores, pipes, and backslashes before checking.

- *Annotation:* bare `@UVALIDATE`.

**Try it.** `TBABC-00239` mints to `TBABC-002397`; entering `TBABC-002397`
validates ✅ (the dash is stripped, then `TBABC00239` + check `7` is verified).
`tbabc 00239` normalizes the same way. Only change `strip` if your IDs use an
unusual separator that must be ignored.

### Scenario 4: Guard only the numeric part of a mixed ID

**Goal.** A mixed ID whose *digits* carry the check, using `source: digits_only`.

**Rule.**

- *Dialog:* Field type **Single**, Check-character method **ISO 7064 Mod 11,10**,
  What the check runs over **Digits only**.
- *Annotation:* `@UVALIDATE={"algorithm":"mod11_10","source":"digits_only"}`

**Try it.** `TBABC-00239` mints to `TBABC-002396`, which validates ✅.

**Read the caveat.** `TZABC002396` **also** validates ✅ — only the digits `00239`
and the check `6` are examined, so the letter change from `TBABC` to `TZABC` is
invisible to this rule. Use `digits_only` only when the numeric part is what you
actually need to protect; otherwise keep the default whole-ID check.

### Scenario 5: A pooled specimen field (several IDs in one box)

**Goal.** A tube rack is scanned into one Notes field. Each specimen ID is 9
characters with the default check. You expect 3 per pool.

**Rule.**

- *Dialog:* Field type **Pooled**, Check-character method **ISO 7064 Mod 37,36**,
  Exact ID length(s) `9`, Expected number of IDs `3`.
- *Annotation:* `@UVALIDATE={"type":"pooled","idLengths":[9],"expectedIds":3}`

**Try it.**

| Value in the box | Result |
|---|---|
| `0ABC0000H0ABC0001F0DEF00093` | ✅ 3 IDs, all verified |
| `0ABC0000H, 0ABC0001F 0DEF00093` | ✅ same 3 IDs (separators are optional with an exact length) |
| `0ABC0000H0ABC0001FZZ` | ⚠️ 2 IDs + leftover junk `ZZ` |
| `0ABC0000H0ABC0001F0ABC0000H` | ⚠️ 3 IDs, the last a duplicate of the first |
| `0DEF00093` alone | ⚠️ 1 ID read but 3 expected |

**What the typist sees.** One chip per member: green ✓ for verified, red ✗ for a
bad check, amber ⊗ "(again!)" for a duplicate, red ? for junk — with a one-line
summary like *"2 IDs read — leftover text that is not an ID"*.

**Separate the IDs, or give their exact length.** A comma, a semicolon, a tab, a
line break, a space or `|` between two IDs keeps them apart: a mistyped ID is then
shown as wrong, whatever its neighbours are. Where IDs run together with nothing
between them, only the exact length says where one ends. With the default lengths
(8 to 14) and no separator, a wrong ID and the ones beside it can sometimes be cut
into other IDs that pass their check: 3 to 16 boxes in 1,000 that held one wrong
character did so in our test. Set `idLengths` for such a field; none did then.

### Scenario 6: A pooled field of format-only codes

**Goal.** A field holds several `FC` + 4-digit codes with no check character.

**Rule.**

- *Dialog:* Field type **Pooled**, Check-character method **No check character**,
  Format pattern `FC[0-9]{4}`, Exact ID length(s) `6`.
- *Annotation:* `@UVALIDATE={"type":"pooled","algorithm":"none","pattern":"FC[0-9]{4}","idLengths":[6]}`

**Try it.** `FC0001FC0002XY` → two valid members `FC0001`, `FC0002`, plus junk
`XY` flagged.

### Scenario 6b: One field, several ID formats (mixed shipment)

**Goal.** A sample-transportation field receives QR codes from four studies in
one box. GHIT codes are 8 characters and carry no check character; START4KIDS,
DARE-TB and SCREEN-TB are 9 or 10 characters and carry an ISO 7064 Mod 37,36
check character.

One rule cannot be shape-only for some families and check-verified for others,
so give it a list of **alternates** — each with its own pattern and its own
algorithm. A token is valid if any one of them accepts it.

**Rule.**

- *Dialog:* Field type **Pooled**, leave Method / Format pattern / Exact ID
  length(s) blank, and paste the list into **Several ID formats in one field**.
- *Annotation:*

```text
@UVALIDATE={"type":"pooled","strip":"-","blockSave":"hard","alternates":[
  {"label":"GHIT",      "pattern":"FC[1-9]-[0-9]{4}",        "algorithm":"none","lengths":[8]},
  {"label":"START4KIDS","pattern":"SK[1-9]-[0-9]{4}[0-9A-Z]","algorithm":"3736","lengths":[9]},
  {"label":"DARETB",    "pattern":"DT[1-9]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]},
  {"label":"SCREENTB",  "pattern":"ST[1-9]-[0-9]{5}[0-9A-Z]","algorithm":"3736","lengths":[10]}]}
```

**Try it.** Scan one of each, with or without separators. All four read as
members, each chip named with its family, and the summary reports
`4 IDs read — 3 verified ✓, 1 format-only (no check character in that format)`.
The GHIT chip is grey with an open circle rather than a green tick, because
there was no check character to verify.

Now break one character in the START4KIDS code. That member alone turns red:
its shape still matches, so the message names a check-character error rather
than a format error, and the save is blocked. A rule that validated all four
families by shape alone could not catch that.

**Families with and without a check character.** A value whose shape matches a
check-bearing family belongs to that family and must pass its check character.
A format-only family is tried only when no check-bearing pattern matches, so
declaration order does not matter. Two families may share a length when their
patterns cannot match the same value. For example, an HIV viral-load field where
`C`–`Z` codes carry a check character and older `A`/`B` codes do not, both six
characters long:

```text
@UVALIDATE={"type":"pooled","strip":"-","blockSave":"hard","alternates":[
  {"label":"Check character verified code","pattern":"[C-Z][0-9]{4}[0-9A-Z]","algorithm":"3736","lengths":[6]},
  {"label":"Non Check character verified code","pattern":"[AB][0-9]{5}","algorithm":"none","lengths":[6]}]}
```

`C1234` followed by a wrong final character is flagged; `A12345` is accepted on
format. A format-only family has no check character, so a mis-scan that happens
to produce a valid legacy code (a `C` read as an `A`) cannot be caught. That is
the cost of keeping legacy codes, whatever the lengths.

**What it will refuse.** If a format-only pattern accepts a value a
check-bearing pattern also accepts, the rule is rejected when saved, with a
message naming the two entries and an example value. Shape ownership already
makes the check decide inside the check-bearing shape, but a mis-scan that
breaks that shape (an `O` for a `0`, a dropped digit) would land in the
overlapping format-only shape and pass on format. In a pooled field only
entries that share a declared length are compared, because the parser never
tries an entry at another length. That does not stop an inserted or dropped
character from turning a check-bearing ID into a valid-looking ID of a
format-only family of the neighbouring length; keep such families clearly
different in shape as well. The same applies to lengths where one is the sum of
two or more others: a single token could then swallow several real members and
still verify.

The overlap test searches both patterns for a common value and is exact for
ordinary patterns: classes, groups, alternation and quantifiers. A
backreference, or a lookaround whose effect it cannot settle, makes the rule
refused rather than assumed safe, because the alternative is a mis-scan recorded
as clean. Writing the pattern with plain character classes
(`SK[1-9]-[0-9]{4}[0-9A-Z]`) is all it takes.

**Write patterns in portable regex.** They run as JavaScript in the browser and
as PCRE on the server, so anything the two read differently is refused when the
rule is saved: `\pL` and `\p{L}`, `\K \G \h \v \R \N \X \C \Q...\E \g \z`, POSIX
classes like `[[:digit:]]`, inline flags `(?i)` `(?x)`, comments `(?#...)`,
atomic groups `(?>...)` and an empty class `[]`. Explicit classes, `(?:...)`,
lookahead, lookbehind and `(?<name>...)` all work.

### Scenario 7: Bulk-configure many fields from the data dictionary

**Goal.** Twenty fields across the project hold Verhoeff-checked IDs. Configure
them all at once.

**Steps.**

1. Export the data dictionary (CSV).
2. In the `field_annotation` column, put `@UVALIDATE=verhoeff` on each of the 20
   field rows (copy down the column).
3. Import the dictionary once.

All 20 fields with the identical tag become **one rule**. No dialog visits, no
per-field clicking. Change the tag later and re-import to update them together.

### Scenario 8: Plain shape checks with no check character

**Goal.** Enforce simple shapes on free-text fields.

| Field | Pattern | Annotation |
|---|---|---|
| Enrollment year (1900s/2000s) | `(19\|20)[0-9]{2}` | `@UVALIDATE={"algorithm":"none","pattern":"(19\|20)[0-9]{2}"}` |
| Local record code | `TB-[0-9]{6}` | `@UVALIDATE={"algorithm":"regex","pattern":"TB-[0-9]{6}"}` |

`regex` and `format` are shorthands for `none`, so the two annotations above use
the same engine. Typists get the same progressive "remaining: …" guidance as in
Scenario 2.

### Scenario 9: Conditional validation with the `when` key

**Goal.** A specimen aliquot ID should be validated **only when** a specimen was
actually collected (`specimen_type = 2`). When the condition is false, the rule
should stay out of the way.

**Rule.** Add a `when` condition — a REDCap-style expression. The rule validates
only while it is true.

- *Annotation:* `@UVALIDATE={"algorithm":"verhoeff","when":"[specimen_type]='2'"}`
- *Dialog:* fill the **"Only validate when"** box on the rule with
  `[specimen_type]='2'`.

Conditions can combine references: `"when":"[consent(1)]='1' and [site]<>'9'"`.
One condition may mix `and`, `or` and `not` with parentheses:
`"when":"[consent(1)]='1' and ([site]='3' or [site]='4')"`.

**The condition language** is a REDCap-style *subset* — not full REDCap logic:

| Supported | Rejected (a configuration error when you save) |
|---|---|
| `[field]` and `[checkbox(code)]` references | functions (`datediff(...)`, …) |
| `'text'` / `"text"` / number literals | smart variables (`[record-name]`, …) |
| `=` `<>` `!=` `>` `<` `>=` `<=` | `[event][field]` and instance selectors, unless extended references are on for the project |
| `and` / `or` / `not` in any letter case, parentheses | `&&`, `\|\|` and `!` (the error says which word to write) |
| two dates, with a time or without, at the part both hold (a date and a datetime by the day), or by the unit you name: `[a]>=[b] by day`, with `year`, `month`, `day`, `hour`, `minute` or `second` | a unit one side does not hold (`by hour` on a date), and a date compared with a time alone, a number or plain text |
| `+` `-` `*` `/` and `abs()`, when the project turns arithmetic on (see Arithmetic below) | arithmetic while that setting is off, and piping |
| | a character outside printable ASCII, such as `'Yaoundé'` (compare the code a choice stores) |
| | a field compared with itself, such as `[dose]>[dose]` |
| | a form's status, `[myform_complete]`: it is not a field of the data dictionary (the error says so) |
| | in an `@UVASSERT` test, a condition that names no field, such as `1=0` |
| | `<` `>` `<=` `>=` between a number field and text (`[age]>='abc'`), and a date that is not in the calendar (`[dob]>='2024-02-31'`) |

On a survey shown one section per page, REDCap draws only the current page's
fields, so a condition over a field of another page reads the answer saved when
the page was drawn: `[consent]='1'` on page 2 reads the consent given on page 1.
A rule that reads another page's answer never holds the save on the survey,
whatever its `blockSave` says:

- a condition that only reads the other page (`"when":"[consent]='1'"`) is settled
  when the page is drawn, the rule shows its message, and the respondent can still
  go on;
- a comparison between this page's answer and the other page's
  (`@UVASSERT="[email]=[email_confirm]"` with the two addresses on different pages) is
  not checked on the page at all, since the earlier answer is never sent to a survey
  page;
- a comparison between the other page's answer and a field of another form
  (`"when":"[guess]=[code]"`, with `code` on a form the respondent never sees) is not
  checked on the page either: the respondent can change the earlier answer by going
  back, and a rule settled from it would tell them whether it matched `code`.

The audit after each page is saved still checks the value and logs a failure, and
a survey save logs a `uvalidate-unconfigurable` entry, once for each rule, that names the rule
and the other page's field. To check and hold the save on the page, put the fields
in one section. The data entry form shows the whole instrument and is not affected.
If the module cannot tell which page of such a survey is shown, no rule with a
condition is checked on that page.

`not` binds tightest, then `and`, then `or`, as in REDCap:
`[a]='1' or [b]='1' and [c]='1'` means `[a]='1' or ([b]='1' and [c]='1')`. Add
parentheses for the other grouping. Every tag that takes a condition (`when` on all
tags, the `@UVASSERT` test, the `@UVREQUIRED` condition) reads the same language.

**Numbers.** A field validated as an integer or a number (any decimals, comma
decimals included), a calc and a slider are read as the number they hold: a saved
`12,5` is 12.5 and `2.5E1` is 25. Two numbers compare by value, so `=` treats `02`,
`2` and `2.0` as equal. A Text field without number validation is read as typed. For
an ID or a phone number typed twice, set `"exact":true` on the `@UVASSERT` (the
Configure dialog's "compare exactly" box): `=` and `<>` then compare the two entries
character for character, so `00123` does not confirm `123`.

The condition of `@UVASSERT` and `@UVREQUIRED` may be written without quotes:
`@UVREQUIRED=[consent]='1' and [site]<>'9'` is read whole, up to the end of the line
or the next action tag. Text after a complete condition on the same line is ignored as
a note only when it is plain words: it starts with a letter, or `(` and a letter, and
holds no `[`, `]`, `{`, `}`, `=`, `<` or `>` (`not needed at screening`,
`(see the SOP)`). If that text goes on with `and`, `or`, `not (` or `not [`, a
comparison, or one of `&&`, `||`, `&`, `|` and `!`, and does not finish the condition,
the rule is refused with "put the whole condition in quotes"; for `&&`, `||` and `!`
the error also names the word to write. Any other text is refused the same way and the
error quotes it: `@UVASSERT=[dose] <= [max_dose] * 2` is a configuration error, where
earlier releases checked `[dose] <= [max_dose]` and said nothing. In a project with
arithmetic turned on it is read whole, as `[dose] <= [max_dose] * 2`. The same holds for
`+ 7`, `- [c]`, `, [a] >= 0`, `xor [a] >= 0`, `if [c] = 1` and `blockSave=hard` after a
condition. An unquoted condition ends with its line, so a next line that starts with
`and`, `or` or another of those words is refused too: quote a condition that runs over
two lines. Earlier releases stopped an unquoted condition at the first space.

**Arithmetic (opt-in).** With "Enable arithmetic in conditions" turned on in the
module's project settings, a "when" condition, an `@UVASSERT` test, a `@UVCOUNTER`
"when" and an `@UVEXISTS` "where" may add, subtract, multiply and divide, and take
`abs()`:

```text
@UVASSERT={"assert":"[total] = [part_a] + [part_b] + [part_c]","message":"The total is not the sum of the parts"}
@UVASSERT={"assert":"[dose_mg] <= [weight_kg] * 15","blockSave":"hard"}
@UVASSERT="abs([sbp_1] - [sbp_2]) <= 10"
```

- `*` and `/` come before `+` and `-`, and each is worked out left to right; use
  brackets for another order, `([a] + [b]) * 2 > [c]`. There is no other function:
  `mod()`, `round()`, `sum()` and exponents are refused, and a date function is
  refused with a pointer to `@UVWINDOW`.
- Each field must hold numbers: a Text field validated as a number or an integer
  (comma decimals included), a calc, a slider, a yes/no or true/false field, a
  checkbox option (1 when ticked, 0 when not), or a radio or dropdown field whose
  codes are all numbers. In an extended rule, a binding with `elapsedFrom` and `unit`
  is the time between two dates as a number and takes arithmetic too. A Text field
  without number validation, a Notes field or a date field is a configuration error
  when you save the rule.
- The result is exact, with no rounding: `[a] / 3 * 3 = [a]` holds for any `[a]`
  within the digit limit below. A REDCap calc is worked out in floating point, so a
  calc that does not round can hold `0.30000000000000004` for `0.1 + 0.2`. Compare
  such a calc within a tolerance, `abs([calc_total] - ([a] + [b])) < 0.000001`, or
  round it in the calc.
- A blank item, a Missing Data Code, a checkbox marked with a Missing Data Code, a
  value that is not a number or a division by zero gives no answer, whatever the
  operator. A Constraint with no answer passes,
  so `[total] = [a] + [b]` passes while `[b]` is blank. Put `@UVREQUIRED` on each
  item when the check must wait until every item is entered. A "when" with no
  answer keeps its rule off.
- A number or a result longer than 4,096 digits, or a record whose evaluation
  budget is spent, is not worked out. The page then fails the Constraint (a
  Compulsory rule holds the save). A "when" the page cannot work out leaves its rule
  unchecked, holding nothing, and the page says so; a "when" settled on the server
  because every field in it is on another instrument keeps its rule off. The audit
  and the scan report the rule as one they could not check, never as a pass. An
  `@UVEXISTS` entry that holds the value but whose "where" cannot be worked out
  makes the lookup unknown, never "not found".
- A sum check takes at most 19 items (`[total] = [i1] + ... + [i19]`, 20
  references), fewer when the field names are long. For a longer scale, add the
  items up in a calc field and check `[total] = [items_sum]`.
- A field on another instrument is sent to the page one field at a time, never as a
  sum, and only to a person with rights to that instrument; a survey gets no value
  of it. A logged finding shows the rule's text, not a computed value.
- With the setting off, a rule that uses arithmetic is a configuration error that
  says how to turn the setting on. The "from" of `@UVWINDOW`, the "vs" of
  `@UVDELTA`, `elapsedFrom` and REDCap's branching logic take no arithmetic.

**Behavior worth knowing.**

- **A false condition skips the rule — it does not erase the value.** That is the
  deliberate difference from REDCap's own field branching, which erases hidden
  fields on save. Pair `when` with field branching if you also want the value
  cleared.
- **Same-page fields react live** — change the dropdown and the gated field's
  verdict (and any *Compulsory* block) appears or clears at once. Fields on
  **other instruments** use their **saved** values (a brand-new record has none
  yet, so those references read as empty). On a survey shown one section per
  page, a field answered on another page uses its saved answer in the same way,
  and a rule that reads it does not hold the save on that page (see the condition
  language above).
- **A reference that cannot be resolved is refused, not read as blank** (1.6.0):
  a field on a different repeating instrument, a field not collected in this
  event, or a read that failed. The rule stops checking and reports why — see the
  cross-instrument question in [Part 8](#part-8-troubleshooting-and-faq).
- **The server audit honors the same condition**, so the browser and the audit
  agree on when a rule applies.
- Comparisons are numeric when both sides look numeric (`[age]>'9'` with age `10`
  is true), and text when neither does. Text ignores the case of the letters
  A-Z, so `'Yes'` equals `'yes'`, in a "when" condition and in a Constraint
  alike, unless the rule sets `"caseSensitive":true` (the "compare text
  case-sensitively" checkbox in the Configure dialog). The flag covers every
  condition of that one rule. Accented letters are not folded. If the sides are in
  different domains — one numeric, one not, both filled in — `=` and `<>` still
  answer, but `<` `>` `<=` `>=` come back false either way round; ordering across
  domains is not defined. A `not` around such a comparison is false too, so
  `not([age]>120)` and `[age]<=120` both report `12O` typed into a number field
  (earlier releases let the `not` spelling pass). An empty side has no answer at all, and what that means
  depends on the question: in an `@UVASSERT` test a value nobody has entered
  cannot break a rule, so `[end]>=[start]` and `[start]<=[end]` both pass while
  `start` is blank; in a `when` condition it means the rule cannot be shown to
  apply, so it stays inert. `=` and `<>` are unaffected — `[field]<>''` is still
  how you ask whether a field has been filled in. A missing or empty field reads
  as empty; a checkbox reference reads `'1'` or `'0'`.
- References are checked against the data dictionary when you save — an unknown
  field or a wrong checkbox code is a configuration error, not a silent surprise.
  Caps: 500 characters, 20 references, 10 nesting levels, and with arithmetic 32
  operations (a bracket, a minus and `abs()` each count as a nesting level).

> **A field merely shown by branching logic** (no `when` needed) also just works:
> the validator binds by field name and checks the value once there is one. A
> field whose row is hidden, by branching logic or `@HIDDEN`, never holds the
> save. `@UVREQUIRED` goes further: a hidden field is not required at all, on
> the page, in the audit and in the scan (which read the field's branching
> logic in this same condition dialect, and its `@HIDDEN` tags). Two limits
> apply off the page. `@HIDDEN-FORM` and `@HIDDEN-SURVEY` hide a field on one
> kind of page, so the scan still lists a blank field that the other page
> shows. And where REDCap may read the branching logic differently from the
> dialect (a blank compared with `<` or `>`, text that differs only by letter
> case), the audit and the scan leave the field unchecked and log why. Reach
> for `when` when the *validation itself* should depend on another field's
> value.

---

## Part 5: What the person entering data sees

*Audience: data-entry staff and survey respondents. No configuration knowledge
needed.*

As you type in a validated field, a short message appears just below it and the
field border changes color. You never have to press a button — it updates while
you type and settles when you leave the field.

### Single-value fields

| Border | Message (examples) | Meaning |
|---|---|---|
| 🟢 Green | *"✓ ID verified — the check character matches."* / *"✓ Format OK and check character verified."* | The value is good |
| 🔵 Blue | *"… format OK so far — remaining: 2 × digit, then letter."* | You are partway through a valid value; keep typing |
| 🔴 Red | *"✗ FORMAT error at character 3: expected digit, got A."* | The shape is wrong at that position |
| 🔴 Red | *"✗ This ID's check character does not match — probably a typo or mis-scan. Please re-scan or re-type it."* | The shape is fine but a character is mistyped |

Two things worth knowing:

- **Format errors and check errors are reported separately.** If the message
  talks about the *format*, a character is in the wrong place or is the wrong
  kind. If it talks about the *check character*, the shape is right but a
  character is wrong — usually a single mis-key or a bad scan. Re-scan or re-type.
- **The hint never hands you a "corrected" ID.** When the check fails it may say
  *"If everything before the last character is correct, the ID should end in
  `W`."* It deliberately does **not** paste a finished ID, because a re-stamped ID
  could look perfectly valid while pointing at the **wrong** participant. Trust
  the source document, not a guessed ID.

### Pooled fields (several IDs in one box)

Each detected ID becomes a chip:

| Chip | Meaning |
|---|---|
| 🟢 ✓ `0ABC0000H` | Verified |
| 🔴 ✗ `0ABC0001X` | Failed its check character |
| ⚪ ○ `FC1-0589` | Right format; this kind of ID has no check character |
| 🟡 ⊗ `0ABC0000H` (again!) | A duplicate of one already scanned |
| 🔴 ? `ZZ` | Leftover text that is not an ID |

A one-line summary sits above the chips, e.g. *"3 IDs read — all verified ✓"* or
*"2 IDs read — leftover text that is not an ID; 2 IDs read but 3 expected"*.

With more than 24 chips, the list scrolls in a box of its own, and the chips that
need a look stand above it after *"To check:"*. Tab to the box and use the arrow
keys to scroll it without a mouse.

### Scanning a code with the camera

A field checked by `@UVALIDATE` has a Scan button after its box, unless the
project turned it off. It reads a QR code, a Data Matrix code or a barcode with
the camera of the phone, tablet or computer you are using. You can still type,
paste or use a hand-held scanner in the box. The camera works only on an https
page; on plain http the button does not show.

**One ID in the field.**

1. Press Scan, or press Alt+Down Arrow in the box. The first time, the
   browser asks to use the camera: allow it.
2. Hold the label so that its code sits inside the frame on the screen. Only a
   code inside the frame is read, so a label next to it is never written by
   mistake. Where the project set the field's ID pattern, a code that does not
   match it (a box's barcode, a web address) is refused with a low tone, and
   the camera stays on: aim at the ID code.
3. If two or more IDs are inside the frame, the picture holds still and
   numbers them. Tap the one you want on the picture, or choose it in the list
   under it. *Back to the camera* lets the picture run again; the same IDs are
   not offered again while they stay in view, so move closer.
4. The page beeps, a green box shows on the code, and a moment later the
   dialog closes with the code in the box. If the box held a value, the dialog
   said beforehand what the scan would replace.
5. Read the message under the field, as for a typed value. A red check-character
   message means the label is damaged or misprinted: check it by eye.

**Several IDs in the field** (a pooled field, such as a rack of tubes).

1. Press Scan. The dialog title reads *"Scan codes into …"*.
2. Point the camera at the labels. Every code on the screen is added by itself,
   row by row from the top and left to right, as the labels face the camera. A
   code already in the field is not added twice, so you can hold the camera
   still over a rack. A label the camera reads only later (a scratched one)
   goes in after the others, so the field lists IDs in the order they were
   read, not by position in the rack. Keep one rack in view at a time: when
   more new codes are in view than the field still takes, none goes in and
   the dialog asks you to move closer.
3. The dialog lists the codes added, newest first, and counts them, for example
   *"9 of 12 IDs in this field"*. A code whose check character fails is added
   and marked in the list: check that label. A code that holds no ID for this
   field, such as a box's barcode, is not added, and the low tone sounds.
4. When the field holds every ID it expects, the camera turns off. Press
   Done.

**Undo last** takes out the last code added. **Type a code** adds one the
camera cannot read; Enter in that box adds it and never saves the form. On a
computer the dialog opens with the cursor in that box, so a hand-held scanner
works there too. After Done the line under the Scan button says how many codes
went in.

**In the dialog.** Pinch, the slider or the 1×, 2× and 4× buttons zoom in on a
small or far label. **Light** turns on the torch where the camera has one, and
it stays on for later scans on the page. **Switch camera** picks another camera.
**Use a photo instead** takes or chooses a picture and reads the codes in it;
a photo of a single-value field with several IDs in it lists them to choose
from. **Sound** turns the tones off: one high tone for a code that goes in,
two middle tones for a code already in the field, one low tone for a refused
code. A phone vibrates to match whether the sound is on or off. A pooled field
shows its count on the picture, for example *3 / 12*.

If no code comes into view for a few seconds, the dialog says how far to hold
the label. After a minute with nothing read and nothing pressed, the camera
turns off to save the battery; press *Turn the camera on* to go on. Your
device remembers the camera that last read a code, the zoom and the Sound
choice for the next scan. It keeps no value and no picture. Escape, Close or
leaving the page turns the camera off.

**A hand-held scanner on a pooled field.** In a pooled Text field, Enter adds a
separator between IDs instead of saving the form, so a scanner that ends each
code with Enter fills the box one ID after another. A project can keep REDCap's
Enter on a field (`"enter":"save"`). In a Notes box Enter starts a new line, as
always. The separator after the last ID comes off when you leave the box, so
the saved value does not end in one, and Enter adds none once the box is at
its character limit. Set the scanner to end each code with Enter (CR), not Tab: a Tab moves
to the next field after every code. A scanner that sends a line feed as Ctrl+J
opens the downloads page in Chrome.

### When a save is blocked or questioned

Depending on how the rule is set:

- **Advisory** — when you save with an invalid value, a dialog asks you to
  confirm before it writes. You can proceed if you are sure.
- **Compulsory** — the save is blocked and the field is focused until you fix the
  value. A field you cannot edit (read-only) never blocks you.

### Surveys and accessibility

- On **survey pages**, respondents see a plain message (*"This entry is not in the
  expected format."*, *"This ID looks mistyped - please check it."*) without the
  position, the pattern or the check character that staff see on data-entry forms.
- Messages are announced to **screen readers** (they are polite live regions tied
  to the field with `aria-describedby` / `aria-invalid`), and every state pairs a
  color with a text symbol (✓ ✗ ⊗ ?), so the meaning does not depend on color
  alone. The layout holds up under browser zoom.

---

## Part 6: Format patterns and safety

*Audience: project designers writing `pattern` values.*

### How patterns are matched

- Patterns use **JavaScript regular-expression** syntax.
- The pattern is **anchored automatically** — it must match the whole value, as
  if wrapped in `^(?:…)$`. You do not add `^` or `$` yourself.
- The value is **upper-cased and dash-unified** before matching, so write
  patterns in uppercase: `FC[0-9]{4}`, not `fc[0-9]{4}`.
  A pattern with lower-case text that can never match is a configuration error.
- In an `@UVALIDATE` action tag the pattern sits inside JSON, and JSON needs
  **every backslash doubled**: write `"pattern":"FC\\d{4}"` for the pattern
  `FC\d{4}`. A single backslash gives "JSON does not parse". The Configure
  dialog takes the pattern as it is, with single backslashes.
- Patterns must be **printable ASCII**. Python-only constructs (`\A`, `\Z`,
  `(?P<name>…)`) are rejected with a specific message — use `^`/`$` and plain
  groups instead.
- `\d`, `\w`, `\s` and `\b` are **ASCII** in the browser and in the check after
  the save: `\d` is `[0-9]`, `\w` is `[A-Za-z0-9_]`, and `\s` is the white space
  JavaScript lists. A full-width digit (`４`) or an Arabic-Indic digit (`٤`)
  does not match `\d`, and an accented letter does not match `\w`.
- With `algorithm: none`, the pattern is the whole check. With a check algorithm
  **and** a pattern, the format is tested **first**, then the check character —
  so the typist learns which kind of error they made.

### The catastrophic-pattern guard

Some regexes are dangerous: on certain inputs they make the browser's matching
engine backtrack for seconds, freezing the tab. The module rejects these shapes
**when you save the configuration**, so they can never reach a data-entry form.

Rejected shapes include:

- **Nested quantifiers:** `(a+)+`, `([A-Z]+)*`, `(\d+)+`
- **A repeated ambiguous group:** `(a|aa)+`, `(a?)+`, `([0-9]{1,20}){1,20}`
- **Overlapping unbounded quantifiers with nothing required between them:**
  `.*.*`, `[0-9]*[0-9]*`, `[A-Z]+[A-Z0-9]+`, `A*A*A*9`
- **Three or more overlapping unbounded quantifiers joined by characters they
  also match:** `.*-.*-.*`, `[A-Z0-9-]*-[A-Z0-9-]*-[A-Z0-9-]*`, `\w+_\w+_\w+`.
  A `.` or `[A-Z0-9-]` matches the `-` too, so on a run of dashes the browser
  tries every way to split them: one check of `.*-.*-.*-.*-.*X` on 200 dashes
  took 5.6 seconds.

The fix is almost always to put a **required, non-overlapping** piece between
quantifiers, or to use bounded lengths. `[A-Z]+-[A-Z]+-[A-Z]+` is fine
(`[A-Z]` cannot match the `-`, so each `-` fixes a split); `.*x.*` is fine (two
quantifiers try at most n × n splits); `[A-Z]+[0-9]+` is fine (the classes do
not overlap); `FC[0-9]{4}` and `TB-[0-9]{6}` are fine. The guard reads `\d`,
`\w` and `\s` as the classes they stand for, so `\d+-\d+-\d+` and
`[0-9]+\.[0-9]+` pass. See [Appendix D](#appendix-d-safe-vs-risky-patterns) for
the full worked list.

If your pattern is rejected, you do not need to understand the theory — rewrite
it as a fixed shape (literal prefixes, character classes, bounded `{n}` counts)
and it will pass.

---

## Part 7: Server-side audit and privacy

*Audience: administrators and project designers responsible for data governance.*

### What the audit does

After each save, a `redcap_save_record` hook re-checks the saved value **with the
same rules as the browser** (single and pooled, check character, format) and
writes any invalid value to the **module log**. It is a detection/audit trail,
not a second gate: it fires *after* the write, so the browser *Compulsory* block
remains the primary control for human entry.

These log entry types make sure nothing passes silently:

- `invalid-id-saved` — an invalid value was written.
- `uvalidate-justified` — a value that breaks a rule was written with a reason
  in the field its `@UVJUSTIFY` names. The entry names the reason field, not
  the reason.
- `uvalidate-unconfigurable` — a rule the server could not evaluate, or a value
  it could not judge the way the browser does (a character outside printable
  ASCII that the format pattern's regex reads differently in the two engines).
  Check those values by hand. A rule refused when it was read (its `why` starts
  with "configuration error:") is logged on the first save of its form.
- `uvalidate-not-evaluated` — a growth rule could not work out a z-score, or a
  value a rule fills in was not written because its form is locked. The entry
  names the record, the field and the reason.
- `uvalidate-audit-error` — the hook itself failed. With reason
  `record-unseen`, REDCap returned no data for the record the save had just
  written, not even its record ID (a save that REDCap stopped part way can
  leave a record so): no rule was checked and no counter gave a number for that
  save. Open the record and check its data, and run the Validation scan.
- `uvalidate-page-error` — the module could not put its rules on a form or
  survey page (a settings or dictionary read failed). The page opened without
  them, a data-entry form showed a red notice saying so, and the check after
  the save still ran. The entry names the exception's class and place, and no
  record.
- `uvalidate-faults`, written only with the project's debug setting on, lists
  the places where this request caught an exception and carried on (a rights
  read that failed, a log write given up), each with the exception's class and
  a count, never the message. One entry per request.

Each problem is logged once, not on every save. An entry carries a keyed
`fingerprint` of what it reports: the record, field, event, instance, rule kind,
reason and value. A save whose finding the log already holds for that record
writes nothing, so saving a form with a standing invalid value again adds no
rows; a new invalid value at the same field is logged. In the `none` mode the
log keeps no value, so the fingerprint leaves the value out too and a field is
logged once while it stays invalid. A rule problem names no record and is
logged once for each place of its instrument, except a `@UVWRITEONCE` problem
of one record's log (a save the log does not spell out, a record whose start
it cannot find): that one names the record as a finding does (the record, its
keyed hash in the `none` mode, nothing in the `off` mode) and is logged once
for each record. The scan keeps such a problem once per rule and reason, and
lists each record behind it as a finding with reason `not-checked` (see
"Rule problems" in the README). When the module cannot read its
log, it writes every entry, as before.

### The coverage caveat (read before relying on it)

Whether the hook fires for **Data Import Tool** and **API** writes **depends on
your REDCap version and how the import is performed**. On at least one recent
REDCap version, a Data Import Tool import of invalid IDs produced *no* audit
entry. **Do not assume import/API writes are audited until you have verified it on
your own instance** (the check is in [`TESTING.md`](TESTING.md)). Browser form and
survey entry are the paths you can count on.

The Validation scan page catches what the hook may have missed. Run it after
bulk imports and before data locks or exports, and work through its findings.

### The Validation scan page

The page is the "Validation scan" link on the project's left menu. It runs
every rule over every saved record. It works only after an administrator has
turned on `scan-system-enable-durable` and the project has turned on
`scan-enable-durable`; until then it shows a notice and reads nothing. To start
a scan, follow one, read its findings or download them you need design rights,
Full Data Set export rights (on every instrument, where REDCap sets them per
instrument), and access to every instrument the scan reads.

Press "Start a scan" and keep the page open. The page drives the scan in
batches of a few seconds and names each phase as it goes. Closing the page
pauses the scan; open the page again and press "Continue" to carry on from
where it stopped. "Stop" ends it, and it is then reported as cancelled. A
second tab on the same page only watches, until you press Continue there.

When the project has an `@UVWINDOW` rule, every record of a run is judged as of
the date and time the run was planned, so a scan that runs past midnight
judges every record against the same day. The page says "Dates were judged
as of" that date, and the downloaded file gives it on its `# judged_as_of`
line (`not applicable` when no rule of the run reads the clock). A record
edited after the run was planned can hold a date later than that day; when
the project log cannot show the day it was saved, that date is reported as
not checked rather than as a date in the future.

A finished scan says how much it covered. "Every record was checked,
including changes made while it ran." is the whole project. Any other sentence
means part of it. Whenever a finished scan does not certify the project as
clean, the page adds "This result does not certify the project." or says how
many rules could not be evaluated, and that includes a scan that was stopped
or failed. The README's "What a finished run says" section
lists every sentence and what it means.

The findings count shown while a scan works is a running total, and it can
rise at the end. Duplicate values (`@UVUNIQUE`) are counted only once every
record has been read.

### Reading the findings

Under the panel, the page shows your current report: the newest scan that
completed, of the whole project or, if you work in a Data Access Group, of
your group. If a later scan was stopped, failed or expired, the page still
opens the completed one, says a newer scan did not complete, and offers a
button that shows what the newer scan found. A scan of the whole project
replaces every earlier report, group reports included; if that has happened
to your group's last report, the page says so, and a new scan of your group
brings its findings back. The same holds when a record of your group's report
has since moved to another group, or been renamed or deleted: the page and the
file are refused until a new scan of your group. The findings appear when you
have no scan running,
and open by themselves when a scan you are watching finishes. Earlier scans
are not listed.

The findings come 50 to a page. Use "Next page" and "Previous page" to move
through them, and the Instrument, Reason, Check and Data Access Group filters
to narrow them; each filter lists the values the scan found, with how many,
and changing one goes back to page 1. The page has no row cap. Every finding
the scan kept is on some page, and in the file. A scan that reached its
project's limit on stored detail says so, and its count still includes what
it did not store.

The button "Download the whole report as a CSV file" saves the whole report,
written straight from the stored scan. It names how many findings the report
holds, and the file holds all of them whatever filters are chosen on the page.
The button sends the page's security token with the request, so the file
cannot be fetched from a link or a typed address. The file opens in a spreadsheet, and
its first lines say which scan it is, what it covered, whether it certifies
the project, and how many rows to expect. A scan that did not cover the whole
project says so three ways, on the page and in the file. A banner comes
first, a row after the findings says the scan did not cover the whole
project, and the file name ends in a suffix such as `_INCOMPLETE_CANCELLED`,
which the page states beside the button. A file whose last line is not
`# export_complete=1` was cut off and is not the whole report.

If you work inside a Data Access Group, the scan covers your group only, and
its counts appear once it has confirmed which records belong to the group. If
the page says *"Your Data Access Group could not be resolved, so there is no
scope to scan"*, that is deliberate. The page cannot work out which records
are yours, and it refuses rather than scan nothing and report the project
clean. Ask an administrator to check your group assignment.

### Privacy modes for the log

The project-level setting **How to log invalid values caught by the post-save
audit** controls what the log stores. Every mode except *off* records the field,
instrument, event, and instance; they differ in how the **value** and the
**record ID** are stored:

| Mode | Invalid value | Record ID | Use when |
|---|---|---|---|
| **hashed** (default) | Keyed hash (HMAC-SHA-256, project-scoped secret) | Raw, so staff can fix the record | Most projects |
| **none** (strict) | Not stored | Keyed hash | Record IDs are themselves identifying |
| **raw** | Stored readable | Raw | Only if your data-governance policy allows identifiers in module logs |
| **off** | Not logged | — | You want no detection log (audit *errors* are still logged, identifier-free) |

> A keyed hash is **pseudonymization, not anonymity**: it correlates repeats
> within the project without storing the value, but the module log should still be
> treated as identifying data in your access and retention policies. For studies
> handling PHI, choose the mode your IRB/data-governance policy allows *before*
> going live.

The `debug-log` checkbox (off by default) adds exception text to error entries.
Leave it **off** in production — exception messages can quote data values.

---

## Part 8: Troubleshooting and FAQ

**Nothing happens when I type in the field.**
Check, in order: (1) the module is enabled on the project; (2) a rule actually
lists this field; (3) the field's type suits the rule kind — check-character
and format rules need **Text or Notes**; Constraint and Required rules also
accept dropdown/radio/yes-no/true-false/slider; (4) the field name in the rule
is spelled correctly (unknown names show a configuration error); (5) the field
is not claimed by two rules **of the same kind** (that shows a configuration
error instead of validating — different kinds compose and are fine).

**There is no Scan button beside the field.**
Check, in order: (1) the page address starts with https (browsers give the
camera only to secure pages); (2) the field is a Text or Notes field with an
`@UVALIDATE` rule; (3) no rule on the field has `"scan":false`, and the
project setting *Camera scan buttons — hide them* is not ticked (or the rule
asks for the button with `"scan":true`); (4) the field's box can be written (a
read-only or locked box has no button); (5) no rule on the field shows a
configuration error, or an amber warning about `scan`; (6) an administrator has
not turned camera scanning off for the server. A pooled rule whose `keepChars`
keeps every separator the scanner could put between codes also gets no button.

**The camera does not open, or the dialog says scanning is not available.**
The dialog names the cause and the next step. *"Camera access was refused"*:
allow the camera for this site (the dialog says where, for an iPhone or iPad,
an Android phone or a computer) and press *Try again* in the dialog.
*"The camera is in use by another app"*: close the video call or camera app,
then press *Try again*. *"The code reader did not load"* or *"stopped
answering"*: check the connection and press *Reload the code reader*.
*"This server does not let pages use the camera"* or *"Scanning is not
available on this server"*: the web server blocks the camera or the code
reader; the administrator's checklist is in [`INSTALL.md`](INSTALL.md). In
every case you can use a photo, type the code, or use a hand-held scanner.

**A code is read but the field says the ID is wrong.**
The scanner writes exactly what the code holds, and the check runs on it as on
a typed value. A wrong check character after a scan means the label was printed
with a wrong ID or holds something other than the ID (a URL, a lot number).
Check the label against its source; do not re-type a "corrected" ID.

**A notice says the page's validator script does not match the server.**
The browser kept an older or newer copy of the module's script than the one the
server's settings were written for, usually after an upgrade. Nothing on that
page is checked as you type until you reload it without the cache (Ctrl+F5, or
Cmd+Shift+R on a Mac). The server still audits each save.

**A value I know is correct is flagged as invalid.**
The rule's **algorithm** probably does not match how the ID was minted, or the
**source** / **strip** settings are off. Confirm the minting method with whoever
generates the IDs. If the message is about the *format*, the `pattern` is too
strict; if it is about the *check character*, the algorithm or source is wrong.

**I cannot save the form.**
A rule on that field is set to **Compulsory** and the value is invalid. Fix the
value, or ask the project designer to relax the rule to **Advisory**. Read-only
fields never block saving.

**The Configure dialog will not save my rule.**
The save-time gate rejected it and named the problem: an unknown algorithm, a
non-compiling or catastrophic regex (see [Part 6](#part-6-format-patterns-and-safety)),
unsafe pooled lengths (maximum must be **less than 2×** the minimum), a field
type the rule kind does not support, or a Constraint rule without a condition.
Fix the named rule and save again.

**Can I say "field A must equal field B" or otherwise validate across fields?**
Yes — since 1.0.0 that is exactly what a **Constraint** rule (the `@UVASSERT`
tag, or the Constraint kind in the Configure dialog) does: the field is invalid
unless a condition such as `[end_date]>=[start_date]` or `[id]=[id_confirm]`
is true, checked live and enforceable with a real save block. Text comparisons
ignore letter case unless you set `"caseSensitive":true`. For an ID typed twice,
set `"exact":true`: the two entries must then match character for character, so
`ab12` does not confirm `AB12` and `00123` does not confirm `123`. And since 1.1.0
a **Required** rule (`@UVREQUIRED`) demands a value, optionally only while a
condition is true. See the README sections on both tags.

**Can the two fields be on different instruments?**
Yes, since 1.6.0, as long as they are in the **same event** — and it is checked
live as you type, the same as a same-instrument rule. Combine as many as you
like with `and` / `or` / `not`; one rule may span several forms.

Three things to know.

First, live checking needs you to be **entitled to read** the referenced
instrument (staff data entry, with REDCap rights to it). On a survey, or without
those rights, the value is never sent to the page and the rule is **deferred**.

Second, **a deferred rule is not enforced anywhere.** No verdict is shown, the
save is never blocked, and the value is written. The server audit runs *after*
the write, so it can only log the violation to the module log once it has
happened; the **Validation scan** page finds it later on demand. That is
detection, not prevention — someone has to read the log or run the scan.

Third, some references cannot be resolved at all, and since 1.6.0 those are
**refused rather than guessed**: a field on a *different repeating instrument*
(instance 3 of one form has no defined counterpart in another), a field not
collected in *this event* (where the module can read the project's
instrument-event mapping), or a value whose read *failed*. The rule stops
checking and names the field and the fix, instead of comparing against a blank it
never read. A repeating form reading a non-repeating one, the event's base row,
two fields in the same repeating instrument and repeating events all keep
working.

**Does it block API or Data Import Tool writes?**
No. Enforcement is a browser behavior only. Those paths may be *audited* after the
fact, but coverage is version-dependent — see [Part 7](#part-7-server-side-audit-and-privacy).
To catch bad imported values reliably, run the **Validation scan** page after
bulk imports: it re-checks every rule against every saved record on demand.

**Can I translate the messages?**
Your own messages, yes, in a project that uses Multi-Language Management (MLM).
In any tag that takes a `message` (every tag except `@UVALIDATE`), write the
message as a map of MLM language id to text:
`@UVREQUIRED={"message":{"default":"Phone number is needed","fr":"Le numéro de téléphone est requis"}}`.
The form or survey shows the text of the language on screen and changes it when
the person switches language; `default` covers any other language and pages
without MLM. A plain string message keeps working as before, so rules already in
use need no change; to translate one, replace its string with a map that keeps the
old text under `default`. The audit log and the Validation scan use the default
text. The labels of an `@UVRANGE` growth chart or page table take the same maps,
one per label. The module's own wording (the line shown when a rule has no
`message`, the save dialogs, configuration errors, and a chart's words that have
no label of the rule's own) is English only. Details and limits:
[Messages in several languages](action_tag_validation_examples.md#messages-in-several-languages).

**Which fields can I validate?**
Check-character and format rules: Text and Notes fields only. Constraint
rules: Text, Notes, dropdown, radio, yes/no, true/false, calc, SQL and slider;
on a calc field the rule shows its note and never holds the save.
Required and Unique rules: the same minus calc. Choice-filter rules
(`@UVCHOICES`): radio, dropdown and checkbox (not matrix fields). Date-window
rules (`@UVWINDOW`): Text fields with date, datetime or datetime-with-seconds
validation. Lookup rules (`@UVEXISTS`): Text, dropdown, radio and SQL fields.
Plausibility rules (`@UVRANGE`): Text fields with no, integer or number
validation (including comma decimals), calc fields and sliders; for a growth
reference, the sex field may be a radio, dropdown, yes/no, true/false, Text,
calc or SQL field, the dates date or datetime fields, and an age, length or
height a Text field with integer or number validation, or a calc. Change
limits (`@UVDELTA`): Text fields with no, integer or number validation
(including comma decimals), calc fields and sliders, compared with a field of
any of those kinds. Write-once locks (`@UVWRITEONCE`): Text and Notes fields,
dropdown, radio, yes/no, true/false, slider and SQL fields, but not a field
with `@CALCTEXT`, `@CALCDATE`, `@SETVALUE`, `@PREFILL`, `@DOWNLOAD-COUNT`,
`@LANGUAGE-CURRENT-FORM`, `@LANGUAGE-CURRENT-SURVEY` or
`@RICHTEXT`, nor a field with an ontology search of any service (BioPortal,
FHIR or another). A reason (`@UVJUSTIFY`) may stand for the rules of
any field another tag checks, and the reason field itself is a Text, Notes,
dropdown, radio or SQL field on the same form that the person fills in: not
the record ID field, a field with any form of `@READONLY`, a field with
`@HIDDEN`, `@HIDDEN-FORM` or `@HIDDEN-SURVEY` (`@HIDDEN-APP` and `@HIDDEN-PDF`
are allowed), a field that carries `@UVJUSTIFY` itself, a field with
`@UVWRITEONCE`, a field another rule's `"return"` writes into, or a field
REDCap fills in (`@CALCTEXT`, `@CALCDATE`, `@DEFAULT`, `@SETVALUE`,
`@PREFILL`, `@NOW`, `@TODAY` and their `-SERVER` and `-UTC` forms,
`@USERNAME`, `@APPUSERNAME-APP`, `@LATITUDE`, `@LONGITUDE`,
`@DOWNLOAD-COUNT`, `@LANGUAGE-CURRENT-FORM`, `@LANGUAGE-CURRENT-SURVEY`).

**Can the options of a dropdown depend on an earlier answer (country → site)?**
Yes — since 1.5.0 the `@UVCHOICES` tag filters the options of a radio,
dropdown or checkbox field while a condition holds, e.g.
`@UVCHOICES={"when":"[country]='1'","show":["101","102"]}` — one tag per
country replaces a near-duplicate field per country (REDCap's own
`@HIDECHOICE` cannot follow the form). A selection that becomes hidden is
never cleared: it is kept visible, flagged, and can block the save until
fixed. Annotation-only in this version; see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md).

**Can I stop the same participant ID being entered in two records?**
Yes — since 1.3.0 a **Unique** rule (the `@UVUNIQUE` tag, or the Unique kind
in the Configure dialog) checks the value against every other record when it is
entered or changed, with optional composite keys (`with`), project/DAG/event
scopes, and a real save block. When the check cannot be made, staff see "Could
not check" with the reason, and the save goes through; the limit on lookups
(120 values a minute that the session has not asked about before and the
record does not hold) is no exception. The live check is advisory: an answer is as old as the check that
gave it. Save never asks the server; it goes by the answer the page has. Only a
lookup already on its way holds the save, with no dialog, for at most 1.5
seconds, and the save goes on by itself; nobody is asked to wait and save again.
A value another record saved while the form stayed open can therefore pass. The
post-save audit logs such a collision to the module log, and the next page the
person opens says so once. Letter case is
ignored, so `SP-1` and `sp-1` count as the same ID, and in a field validated as
an integer or a number `007` and `7` do too. Add `"caseSensitive":true` when
case tells two IDs apart.

**Why does `@UVUNIQUE` now report `SP-1` and `sp-1` as duplicates?**
Up to 2.1.0-rc.2 the duplicate check compared values exactly. It now ignores
A-Z letter case, as `@UVEXISTS` and every `when` condition do, so a project
that already holds both spellings gets duplicate findings in the post-save
audit and the Validation scan. Correct the records, or add
`"caseSensitive":true` to the rule if the two spellings are different IDs.

**The ID is scanned into one field, or typed into another when the scan fails. Can a typed ID be stopped when it was already scanned?**
Yes. List the other field in `also`, and the value is looked for there too. Put
`@UVUNIQUE={"also":["study_id_scan"]}` on `study_id_typed`: an ID typed there is
refused when another record holds it in `study_id_typed` or in `study_id_scan`,
and staff are told which field and record hold it. `also` takes up to 5 fields.
The check runs one way, so put `@UVUNIQUE={"also":["study_id_typed"]}` on
`study_id_scan` too if a scanned ID must not repeat a typed one. A record is
never compared with itself: to allow typing only when nothing was scanned, add
`@UVASSERT={"assert":"[study_id_scan]=''","message":"An ID was scanned; leave this blank"}`
to `study_id_typed`. The fields must store values the same way (both text, both
dates of the same kind, or both numbers with the same decimal mark), and staff
get an answer only when they may open the forms that hold them. On a survey
(`"surveys":true`) every `also` field must be on the survey's own instrument.
A Unique rule in the Configure dialog has the same option ("other fields to
look for the value in"). The post-save audit and the
Validation scan look in the `also` fields as well; the scan reports the field
whose rule found the value, never the `also` field itself.

**Can a value be used a set number of times, such as 40 places per site?**
Yes, with `max`: `@UVUNIQUE={"with":["site"],"max":40}` lets 40 records share
each arm at each site and refuses a 41st. The rule is broken once `max` other
records hold the value, and `{max}` in the message shows the number. The page
says the places are all taken, or that fewer than `max` other records hold the
value; it never names a record or shows a count, on staff forms or surveys. Once
the module's value index has the field (within minutes of its first check on a
large project), the check reads about `max` keys and `max` records, however
many records the project holds. Until then, or with the index turned off,
it reads the field's values in the data table, which takes longer on a large
project. A `max` above 500 is checked by
the Validation scan only (an administrator can raise that limit in the module's
system settings); a staff form then says it could not count the records
holding the value, and a survey shows nothing. The scan reports every record whose own field holds a value held by
more than `max` records as `over-limit`, because no order says which record was
the extra one (a record that holds the value only in an `also` field counts
toward `max` and is not reported). In the Configure dialog a Unique rule has the same option ("the most
records that may share one value").

**Can a visit date be checked against the protocol window?**
Yes. The `@UVWINDOW` tag checks a date against a window counted from another
date. `@UVWINDOW={"from":"[visit_date_bl]","window":[21,35]}` accepts a visit
21 to 35 days after baseline, both days included, and the message names the
allowed dates. `"notFuture":true` refuses a date after today, where "today" is
the server's date, not the computer's. If the study runs in another time zone
than the server, name it in the project setting **Time zone for @UVWINDOW
"notFuture"** (for example `Africa/Douala`). A blank `from` date leaves the
window unchecked; `notFuture` and `notPast` still apply. A
`from` date on another form only advises, because that form could change while
this one is open. On a survey, or for a user without rights to that form, the
`from` date is not sent to the page; the page then checks only `notFuture` and
`notPast`, and
the window is checked when the record is saved. To check it live on data-entry
forms for users without rights to that form, name the `from` field in the
project setting **Shared reference fields**; a survey page is never sent that date. The same tag checks dates
counted from today (`"from":"today","window":[-7,0]`), calendar periods
(`"period":"month","offset":-1` for last month) and `"notPast":true`; those parts
judge a saved value against the day it was saved, so an old record never turns
red because time has passed. `notFuture` does too after saving; on the form it
still flags a saved date after today, and shows no "OK" for a saved date that
passes. Annotation-only; see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md).

**Can a specimen ID on a result form be checked against the registered specimens?**
Yes. The `@UVEXISTS` tag checks that a value is already saved in the project.
`@UVEXISTS=[specimen_id]` accepts a value only if some record holds it in
`specimen_id`; `@UVEXISTS=record` accepts only the ID of a saved record. Add
`"match":{"site_code":"[site]"}` to look only at specimens of the same site,
`"event"` to look in one event, and `"scope":"dag"` to stay inside the record's
Data Access Group. The page asks the server when the value is entered or
changed, not on every keystroke, and answers found, not found, or could not
check. Save never asks the server: it goes by the answer the page has, and
waits at most 1.5 seconds for an answer still on its way. "Could not check"
never blocks a save. The post-save audit checks the
value again unless a `match` field is still blank. Users are answered only
about a field of the form they have open, and only about forms they may open. A user in a Data Access Group may check only
records of their own group, and learns whether a value is saved in another
group, never which record holds it. A value saved nowhere is "not found" for a user in a group
too: the module reads which records hold the value from the data table, which
REDCap does not confine to a group. Surveys need `"surveys":true`, which is refused when the lookup
touches an Identifier field. Letter case is ignored (`sp-1` finds `SP-1`)
unless the rule sets `"caseSensitive":true`, and a searched field that holds
numbers is compared by value, so `7` finds `007`.
Annotation-only; see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md).

**Can the specimen be checked against a separate lab project?**
Yes, when both projects agree. Write
`@UVEXISTS={"in":"[specimen_id]","project":"lab"}`, and map the alias `lab` to
the lab project under "@UVEXISTS project aliases" in this project's module
settings (or write the project id). An administrator must turn on "@UVEXISTS in
other projects" in the Control Center, and the lab project must enable the
module and list this project, with `specimen_id`, under "Projects that may look
up values here". By default only users with rights to that field in the lab
project get an answer. The lab project can instead answer any signed-in user of
this project with found / not found only, and only then also survey
respondents. The lab project's module log records every lookup, answered or
refused. Until the lab project agrees, the rule shows one setup error that does
not say what is missing.

**Can the lookup copy other fields of the entry it finds, like VLOOKUP?**
Yes. Add `return` and map fields of the entry found to fields of this form:
`@UVEXISTS={"in":"[specimen_id]","return":{"lab_site":"[result_site]","coll_date":"[result_coll_date]"}}`.
`"record":"[source_record]"` copies the record ID of the entry found. The
values come from the entry where the value matched (same record, event and
repeat instance), so each copied field must be on the form of `in` or on a
form that does not repeat. With `"in":"record"` in a longitudinal project,
`event` names the event the values are read from. The rule owns the fields,
so each must be `@READONLY` or `@HIDDEN` (`@READONLY-FORM` is enough, since
a rule with `return` never runs on a survey); a field a person could type into
is refused. A value found fills them, "not found", a blank
value or a `when` that is false empties them, and "could not check" leaves
them. When several saved entries hold the value with different values to
copy, nothing is copied and an amber line says so; add `match` to narrow the
lookup. Fields left as they are keep their values only while those go with
the value in the field: when the value is changed and the lookup copies
nothing, the page empties them, so one entry's values are never saved beside
another entry's key. A user in a Data Access Group gets values only from entries of their
own group. The page fills the fields only for a user who may open every form
the lookup reads (the searched field's, the `match` fields' and the copied
fields'), and the save fills them again, writing only what differs, as the
person who saved. A rule with `return` cannot use `"surveys":true`, and a
survey respondent's save leaves the fields as they are. Each field here must
hold what the field there holds: a choice field needs every code, a date
field the same kind of date (the order shown may differ), a number field the
same decimal mark and, when it fixes its decimal places, the same number of
them; a Text field without validation takes anything. A field flagged Identifier
there only goes into one flagged Identifier here. From another project, the
lab project must also list the fields it lets this project copy, under "Only
users who have rights". A copied value is then data of this project: anyone
here with rights to the form it goes into can read it, whatever their rights in
the lab project. The project setting "@UVEXISTS returned values" keeps
the page fill and turns off the write on save. The values are a copy: a later
change to the entry found reaches this record when it is saved again, and an
import fills nothing. The Validation scan lists both cases as "Returned value
out of date": open the form and save it. The save
writes them only into a form the person who saved may change and that is not
locked; the other forms are still written. A locked
form, or one the user may only read, is not filled on the page. A tag with
`return` belongs on one field: copied onto a second field, both would fill
the same fields, so both show a configuration error.

**Can the lookup accept only entries that meet conditions, such as a consented specimen that is not withdrawn?**
Yes. Add `where`, a condition on the entry found:
`@UVEXISTS={"in":"[specimen_id]","project":"lab","where":"[consent]='1' and ([status]<>'3' or [withdraw_date]>[coll_date])"}`.
It takes the language of `when`. A condition is one comparison, or several joined
with `and`, `or` and `not`, with parentheses, keywords in any letter case. Its fields are
fields of the entry found, compared with fixed values or with each other; to
compare with a field of this record, use `match`. Two dates may be compared by a
unit, `[received_at]=[collected_at] by day`. A checkbox box is tested as
`[field(code)]`. Dates are written Y-M-D (`'2026-03-01'`) and numbers with a
decimal point. A comparison with a blank side of `<`, `>`, `<=` or `>=` is
never true, and `not(...)` around it does not make it true. In a project with
arithmetic turned on, `where` may work a value out, `[ga_weeks] * 7 + [ga_days] >= 259`;
an entry that holds the value but whose `where` cannot be worked out makes the
lookup unknown, so it holds no save.
When the value is saved but no entry holding it meets `where`, staff see the
rule's `whereMessage`, or "This value is saved, but not in an entry that meets
this rule's conditions.", and it is enforced as "not found" is, per
`blockSave`. A survey respondent sees the plain "not found". `where` tests at
most 10 fields, each on the form searched or on a form that does not repeat,
and in every event the entry can be found in. With `"in":"record"`, a
longitudinal project names the event the record's entry is read from with
`event`. The `where` fields count as fields the lookup reads, for user rights,
for Identifier checks on surveys and, in another project, for the list of
fields that project lets this one search or filter on. The audit logs the case
with reason `filtered`.

**Can a lab value get a gentle warning when unusual and a block when impossible?**
Yes. The `@UVRANGE` tag takes two ranges.
`@UVRANGE={"soft":[12,17.5],"hard":[3,25],"unit":"g/dL"}` shows an amber note
and asks "save anyway?" for a haemoglobin outside 12 to 17.5, and a red note
that blocks the save outside 3 to 25 or for text that is not a number. Set
`"softBlock":"off"` for a note only, or `"hardBlock":"confirm"` to ask instead
of blocking. Write one tag per group with `when` for limits by sex or age
group. The note appears when the user leaves the field, not while typing. A
calc field never blocks. The post-save audit logs every value outside either
range, and the Validation scan counts them; its report labels them "Unusual
value", "Implausible value" or "Not a number". Annotation-only; see the README
section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md).

**Can a weight be flagged when it changed too much since the last visit?**
Yes. The `@UVDELTA` tag limits how far a number may move from an earlier value.
`@UVDELTA={"vs":"previous-event","maxPct":10,"unit":"kg"}` flags a weight more
than 10% above or below the same field at the previous event that holds a
value (a missed visit or a blank is stepped over, and the note then names the
visit it compared with; `"previous":"adjacent"` compares only with the visit
right before), and
`@UVDELTA={"vs":"[weight_screening]","max":5,"unit":"kg"}` one more than 5 kg
from the screening weight. `previous-instance`, `first-event` and
`first-instance` work the same way, and `"direction":"up"` or `"down"` limits
one way only (`"max":0,"direction":"down"`: a height may not fall). The
shorthands and a reference to another event or instance need event and
instance references on. The change is exact, with no rounding. A blank value,
a blank earlier value and a missing data code check nothing, and so does the
first visit. A `vs` field on the same page blocks as `blockSave` says; an
earlier value read from another form, event or instance shows a red note but
never blocks, since it was read when the page opened. The post-save audit logs `type: delta` with
reason `up` or `down`, and the scan labels them "Rose more than allowed" or
"Fell more than allowed". Annotation-only; see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md#uvdelta--how-far-a-number-may-change).

**Can a value be locked once it has been entered?**
Yes. `@UVWRITEONCE` leaves a field open until its first save of a value, then
locks it on forms and surveys. `@UVWRITEONCE={"roles":["Data manager"]}` lets
members of that role still change or clear it, and the lock moves to the new
value. `"since":"2026-11-01"` locks the value held at 00:00 that day in the
project's time zone, for a project that already holds data. A blank and a
missing data code lock nothing. The lock is the browser's only, put on when
the page is built: a change made through the Data Import Tool, the API or the
Mobile App, from a page opened before the value was first saved (a second tab
or a second person), by a survey's Start Over, or by deleting a form's data,
an event or a repeating instance is not stopped. It is found afterwards, from
REDCap's log,
by the audit of the next save of the form that holds the field
(`type: writeonce`, reason `changed` or `cleared`, with who saved the locked
value and who saved over it) and by the scan, and the person whose save went
over a locked value is told on the next page. The value is not written back.
The audit of a save notes whether its maker held one of the roles then, and
later audits and scans read that note; a save with no note (an import, or one
made while the module's log is off) is judged by the roles its maker holds
when it is read. Expired
rights and a suspended account hold no role, and an administrator who is not a
user of the project is locked out too. When the roles cannot be read, the page
locks the field for everyone and says so; when the saved value cannot be
read, it locks nothing and tells staff so. Another rule on a locked field holds
the save only once a field it reads, other than the locked one, has changed on
the page since REDCap finished filling the form. A calc counts through the
fields it is worked out from on this event and instance. A field REDCap fills
as the page starts (`@NOW`, `@TODAY`, `@DEFAULT`, `@SETVALUE`), or one with
`@READONLY` or `@HIDDEN`, counts once the person changes it; a field with
`@LATITUDE` or `@LONGITUDE`, which REDCap fills later, never counts.
Letter case in role names does not matter ("İDARE" matches "idare", though
the dotless "ı" stays a letter of its own), and invisible
characters such as a zero-width space are ignored. An erase of all the project's records starts
every history again. A record whose log runs past 5,000 rows for the event,
holds a deletion of this event's data or of an arm (in a project of several
arms, any deletion of the record), or does not show the record being made (a
record renamed while its saves stay under the old name, or one that came with
a copied project, or one whose creating row has its record id after a Text or
Notes value), is reported as not checked rather than passed. Renaming the
record id field after records exist does this to every record. Moving any
field of a form after records exist, locked or not, can leave the Text and
Notes values of the saves made before the move not checked, the save that
made the record included: in a save where a line comes out of the new order
after a Text or Notes value, every value from the save's first Text or Notes
value on is not checked. Renaming a locked field that holds data restarts its history when REDCap's
log keeps its earlier saves under the old name. The page
still locks the saved value, and the audit reports it as not checked until a
save is logged under the new name, but an import or API change made before
then is taken as its first save and is not caught. A Notes value typed to look like a save of the field, before
its first real save, can set the lock; the next real save is then reported as
a change.
Annotation-only; see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md#uvwriteonce--values-entered-once).

**Can a value that breaks a rule be saved when it is right?**
Yes. Add `@UVJUSTIFY={"reason":"[weight_reason]"}` beside the rule, naming a
field on the same form where the reason is written (Text, Notes, dropdown,
radio or SQL). This is not REDCap's "Require a reason when making changes"
setting, which asks on every change of a saved record and keeps the reason
in REDCap's logging; `@UVJUSTIFY` asks only while a rule is broken and
keeps the reason in a field of the form. While the rule holds the save and the reason field is empty, a
note under the field asks for a reason and the save message adds "or give a
reason in" with the reason field's label. Once the reason is written, the
field's `@UVALIDATE`, `@UVASSERT`, `@UVREQUIRED`, `@UVCHOICES`, `@UVWINDOW`,
`@UVRANGE`, `@UVDELTA` and `@UVEXISTS` rules no longer hold the save. A reason
never releases `@UVUNIQUE` or `@UVWRITEONCE`, and never turns a warning into a
block. On a rule that only warns (`blockSave` `"off"`, or any rule that reads
another event or instance, which the page shows only as advice; an `@UVWINDOW`
whose condition reads this page alone keeps its `blockSave`) a reason shows no
note on the page; it only labels the finding in the audit and the scan. A blank reason (blank
as `@UVREQUIRED` reads it, so a no-break space, a zero-width space or a soft
hyphen alone is blank too), a missing data code and a reason field the person cannot see (its
row hidden by branching logic, or the row it is embedded in hidden) count as
no reason, on the page, in the audit and in the scan. One visible character
is a reason; to ask for more, use a dropdown of allowed reasons or give the
reason field a rule of its own. The module refuses a reason field the person does not fill in: the
record ID field, a field REDCap fills in itself (`@CALCTEXT`, `@DEFAULT`,
`@NOW`, MyCap's `@MC-PARTICIPANT-*` and `@MC-TASK-*`, and the like), a field with `@READONLY`, `@HIDDEN`, `@HIDDEN-FORM` or
`@HIDDEN-SURVEY`, a field with `@RICHTEXT` or an ontology search, a field with
its own `@UVJUSTIFY`, a field with `@UVWRITEONCE`, a field another rule's
`"return"` writes into, and, on a survey shown one section per page, a reason
field in another section than the field. The name of one of REDCap's tags
inside another tag's value refuses the field too, since REDCap may still
read it there. A
reason stands for the value it was saved with: a later, different broken
value of the field is held again until the reason field is changed, and the
audit and the scan call a reason older than its value (by REDCap's log) no
reason, also after an import. The audit
logs such a finding as `uvalidate-justified`, naming the reason field but not
the reason, and the Validation scan counts it apart from the open findings, so
a scan whose findings all have a reason counts no open violations.
Annotation-only; see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md#uvjustify--values-saved-with-a-reason).

**Can a value copied from a source be typed twice and compared?**
Yes. Put `@UVCONFIRM=[phone]` on a second Text field, `phone_confirm`, on the
same form as `phone` and with the same validation. This is not REDCap's Double
Data Entry, where two people each enter a whole record: one person types the
fields you choose twice, on one record. Once the person leaves `phone` holding
a value that `phone_confirm` does not match, `phone` is hidden with a Show
button beside it, and a note under `phone_confirm` asks for the value again,
from the source. The two are compared when the person leaves either field and
at save. While they differ the save is held (`blockSave` `"hard"` is the
default for this tag; `"confirm"` asks first and `"off"` only warns). A match
shows `phone` again with a tick. A second entry typed before the first is
hidden the same way until the first is typed. Paste, drag and drop and the
browser's suggested text are refused in the second field while the first holds
a value (`"paste":"allow"` lets them through), and in the first while the
second holds one that was pasted, so one of the two is always typed. Copy, cut
and drag out of either field are refused until the two match. On a form that
is read only or locked nothing is hidden and nobody is asked to type. `"compare":"digits"` compares
only the digits, so `677 12 34 56` and `677-123-456` match; on a field with a
number validation the entries compare as numbers. A missing data code in one
entry is matched only by the same code or a blank in the other. Live piping of
`phone` elsewhere on the form, and fields REDCap works out from it, such as a
calc field or `@CALCTEXT` that reads it, are hidden while `phone` is. A pair
where branching logic hides either field is not compared. The post-save audit
logs a pair that differs, or a first entry with no second, and the scan lists
it as "Entries differ" or "Not confirmed", so an import of two different
values is found. The module refuses a pair it cannot keep apart: two forms, a
field that is not Text, different validations, the record ID field, a field
REDCap fills in, a read-only or hidden field, a label, note or
`@PLACEHOLDER` of the second field that pipes the first, and a `when` that
reads either entry. The module never changes either value. Annotation-only;
see the README section and
[`action_tag_validation_examples.md`](action_tag_validation_examples.md#uvconfirm--values-typed-twice).

**Can a child's weight or height be checked against the WHO growth standards?**
Yes. Give `@UVRANGE` a `reference` and the limits apply to the z-score for the
child's sex and age:
`@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1","female":"2","age":{"dob":"[dob]","at":"[visit_date]"},"soft":[-3,3],"hard":[-6,5]}`.
The hard limits -6 and 5 are the ones WHO's software uses to flag a
weight-for-age z-score as implausible; the guide of examples lists them for
every indicator. A soft range of -2 to 2 asks "save anyway?" for every
moderately malnourished child, so use -3 to 3, or add `"softBlock":"off"`. In
a nutrition programme, `"hardBlock":"confirm"` lets staff save an extreme but
real value after a second look. The WHO 2006 standards (birth to 5 years) and the WHO 2007 reference (5 to 19
years) ship with the module, and the z-score is the one WHO's anthro software
gives. `age` can also be a field holding days or months (`{"days":"[age_days]"}`),
and weight-for-length or weight-for-height takes `"by":"[height_cm]"` instead
of `age`. The date of birth may sit on another form, or in another event when
event and instance references are on. Where the page shows the saved values
of another form, the z-score note does not block, though a value that is not
a number, or is 0 or below, still does. Where it may not (a survey,
or a user without rights to that form), the page only checks that the value
is a number above 0 and holds the save when it is not; the z-score is checked
after saving. A rule with an input in another event never blocks on the page,
on a survey either; the check after saving reports it. A
blank input or an age outside the reference checks nothing, and on a
data entry form a grey note says why. A limit the reference can never pass is
a configuration error. Near 0, or at very large values, some rows give no
z-score beyond a point (a CDC-style BMI row with L -2 and S 0.13 gives none
above 3.85), and the error says which value the limit must clear. To check
against CDC 2000 or a national
reference, your REDCap administrator adds its table in a folder named in the
module's system settings. Level 7 of `@UVRANGE` in the guide of examples
walks through it with three worked tables (by month, by length, and from a
mean and an SD per week of gestation), `data/references/README.md` in the
module describes the formats, and `convert.php --check` prints a z-score from
the new table to compare with the source. For WHO's 0.7 cm correction of a length measured standing, or a
height measured lying, name the field that says how the child was measured:
`"measured":{"field":"[measured]","lying":"1","standing":"2"}`.
Length/height-for-age corrects the measurement, and weight-for-length and
weight-for-height correct the length or height in `by`, as WHO's software
does; a blank position corrects nothing. BMI-for-age scores a BMI, so correct
the height in the calc that works out the BMI, as the guide of examples
shows.

**Can one weight field be checked against weight-for-age and weight-for-height?**
Yes. Several `@UVRANGE` tags that name different references on one field all
apply, each with its own `when` if it has one. The worst result decides the
note and the save, and the note has one line per reference. Tags that name
the same reference branch: the one whose `when` is true applies. Each page
carries at most four whole reference tables by default (an administrator can
change the number); a rule past that is checked when the record is saved.
With the sex saved on an enrolment form, each table counts half.

**What if the date of birth is blank, or the weight is in grams?**
Without every input there is no z-score, and the value is logged as not
evaluated. Add `"plausible":[0.5,30]` to judge it against a range in the
reference's unit in that case, so a 95 kg infant is still caught. For a field
in grams against a reference in kg, add `"measureScale":0.001`. Sex codes
match without regard to letter case (`m` is `M`) unless `caseSensitive` is
true.

**Can the z-score or the expected range be written into a field?**
Yes. Add `return` to a growth rule and name the Text fields that get the
values, all on the same form as the measurement:
`"return":{"z":"[wfa_z]","lower":"[wfa_low]","upper":"[wfa_high]","range":"[wfa_range]"}`.
`z` is the z-score, `lower` and `upper` are the smallest and largest
measurements that pass the low and high `soft` limit (`"returnLimits":"hard"`
uses the hard ones), and `range` is the two as text, such as `7.8 to 11.9 kg`.
`return` also takes the percentile and reference values (next question).
The bounds have the decimals of the measured field unless `decimals` says
otherwise, and each is the last value the check accepts: one unit of the last
decimal beyond it is flagged. With `"measureScale":0.001` (grams typed into a
table in kg) the bounds are in grams; add `"unit":"g"` to name the unit in
`range`. The page fills the fields while the form is used, and the save fills
them again, for an import or the API as well, writing only what differs. The
save writes these values before it checks the other rules, so a rule on
`wfa_z` checks the new value. When there is nothing to report (the sex is
blank, the age is outside the reference) the fields are emptied. Each must be
`@READONLY` or `@HIDDEN` on the form and on the survey page (the `-FORM` and
`-SURVEY` forms count): a field a person could type into is refused, since a
value typed there is replaced. A `range` field takes no
validation. `z`, `lower` and `upper` take none, number validation without a
place count, or exactly the places they are written with (two for `z`), and a
bound written with no decimals may go into an integer field. Two references on one field each fill their own fields, and
cannot share one. The same tag with `return` on two fields is refused on
both, since both would fill the same fields. A rule that returns values cannot read a returned field,
its own or another rule's. When the date of birth or another input sits in
another event, saving that event refills the fields in every visit that reads
it. The project setting "@UVRANGE returned values" keeps the page fill and
turns off the write on save. The save writes only into a form the person who
saved may change and that is not locked, and the page fills nothing on a
locked form or one the user may only read.

**Can a rule write the percentile, or the weight at -2 SD or at the median?**
Yes. `return` also takes `percentile`, `valueAtZ:<z-score>` and
`valueAtPercentile:<percentile>`:
`"return":{"percentile":"[wfa_pct]","valueAtZ:-2":"[wfa_sd_m2]","valueAtPercentile:50":"[wfa_p50]"}`.
For a boy of one year weighing 9.6 kg they read `48.3`, `7.7` and `9.6`. The
percentile comes from the unrounded z-score and has one decimal unless
`percentileDecimals` (0 to 3) says otherwise. It stays one unit of its last
decimal inside 0 and 100, so at one decimal `0.1` stands for every
percentile below 0.15 and `99.9` for every one from 99.85 up. The z-score
after `valueAtZ:` lies from -6 to 6
and the percentile after `valueAtPercentile:` from 0.1 to 99.9, each with at
most two decimals. The values at a z-score or percentile use `decimals` and
are rounded to the nearest unit of their last decimal (7.74 kg is written
`7.7`), so `valueAtZ:-2` (`7.7`) can differ from `lower` with a `soft` limit
of -2 (`7.8`, the lightest weight the check accepts). A target field takes no
validation, number validation without a place count, or exactly the places
the value is written with (`percentileDecimals` for the percentile,
`decimals` for the others); a value written with no decimals may go into an
integer field. A rule that returns only these and `z` needs no `soft` or
`hard`. One rule returns at most 16 values, each key once (`valueAtZ:2` and
`valueAtZ:2.0` are one key written two ways), and `decimals`, `returnLimits` or
`percentileDecimals` on a rule that neither returns nor shows in a page table
anything they shape is a configuration error.

**Can a growth chart be shown on the form?**
Yes. Add `show` to a growth rule:
`"show":{"chart":{"lines":{"percentiles":[3,15,50,85,97]},"bands":true}}`.
Under the field's note a box opens with the reference's percentile curves
(or z-score curves with `{"z":[...]}`, at most 9), the `soft` range shaded,
and a point for this visit at the child's age and the typed measurement. An
arrow at the edge marks a point outside the chart. The chart fits the field's
cell (320 to 640 pixels wide), and counts the age in months, in years past two
years, or in the unit the reference's `index.json` entry sets with
`chartUnit` (weeks for a reference by gestational age). The chart's
description, read by screen readers, states the reference, the value, the
z-score and the percentile. The box is open on a data entry form and closed on
a survey; `"open"` changes that. Only the point moves when the value changes.
The chart is not saved, and the check is the same without it; a rule that only
shows needs no `soft` or `hard`. A page shows at most 4 charts' curves and
tables of reference values (`pageCharts` in the references' `index.json`);
past that, staff see a note saying why. A `span` the reference does not cover,
or a sex saved blank on another form, also leaves the chart off with a note to
staff instead of a configuration error.

**Can a table of the visit, or of the reference, be shown?**
Yes. `"show":{"table":true}` shows this visit's age, weight, z-score and
percentile under the chart; `"columns"` picks any value `return` can write,
plus `age` and `value`. `"rows":"curve"` with `"step":365.25` lists the
reference's own values at each birthday for the child's sex instead, at most
100 rows. Each label of the chart and the table can be a text per
Multi-Language Management language, and the chart's x title can hold `{unit}`
for the word of the unit it counts in. Earlier visits are not shown yet.

**Why does a rule that reads another form say nothing on a survey, or for some people?**
Whether a rule on a field holds says something about that field: a message that
appears only when `[hiv]='1'` tells the reader the HIV result. So a person who
may not open the form the field is on gets no verdict from such a rule. Under
the field they read that it "reads an answer on a form you may not open" and is
checked after the save; a survey respondent sees nothing. This holds for every
tag, for a `when` as for a test, and the save is never held. The check after the
save and the Validation scan judge the value for everybody. A person with
read-only rights to the other form counts as one who may open it.

To let such a rule act for everybody, a project administrator lists the field
under **Shared reference fields** in the project settings. Every data-entry form
may then read it. A survey page is told only whether the condition holds, so a
respondent can tell from the rule what the field holds: list for a survey only
what every respondent may know. A comparison with what the respondent types, and
a `from`, `vs` or growth input on another form, stay with the check after the
save. The module log names each survey rule that stays silent
(`uvalidate-unconfigurable`, with the field to list). Up to 2.7.6 a comparison
with a fixed value, such as `"when":"[hiv]='1'"`, was answered on every page.

**What happens to a field marked with a missing data code?**
A field marked with one of the project's missing data codes (REDCap's "M"
button, or an imported `UNK` or `-99`) holds the code itself. REDCap does not
validate it, and the module treats it as blank: no check-character, format,
`@UVASSERT`, `@UVUNIQUE`, `@UVEXISTS`, `@UVWINDOW`, `@UVRANGE` or `@UVDELTA`
verdict, on the page, in the post-save audit or in the scan. `@UVREQUIRED` counts the code as
an answer, so a field marked "unknown" is not reported as missing. A code in an
`@UVEXISTS` `match` field, a `@UVWINDOW` "from" date or the value a `@UVDELTA`
compares with also counts as blank. `@UVWRITEONCE` locks no code, so a field
marked "unknown" can be filled in later, and reports a code saved over a
locked value as a clearing. A code in a `@UVJUSTIFY` reason field gives no
reason. `@UVCONFIRM` reads a code in either entry as written: it is matched
only by the same code or a blank in the other entry, so a value typed second
against a code is a difference, and so is a code typed second against a value.
In a `when` condition, an `@UVASSERT` expression or an `@UVEXISTS` `where`,
`=` and `<>` read the code as written, the way REDCap's branching logic reads
it: `[visit_date]<>'UNK'` in `when` leaves such records out. On a date field a
code is the one value that need not be written as Y-M-D. `<`, `>`, `<=` and
`>=` get no answer from a code, as from a blank field, so
`[end_date]>=[start_date]` with the start marked `UNK` is no violation and a
`when` of `[start_date]>='2025-01-01'` does not apply. A reference to another
event or instance, such as `[baseline_arm_1][start_date]`, follows the same
rule: no answer to `<`, `>`, `<=` and `>=`, and `=` and `<>` read the code as
written. Up to 2.7.6 such a reference read the code as text in every
comparison, so a date in this event was reported against a start marked `UNK`.

**Why did `@UVUNIQUE` miss a duplicate date while it was being typed?**
In 2.1.0 and earlier, on a D-M-Y or M-D-Y date field the page sent the date as
shown (`31-12-2024`) while REDCap stores `2024-12-31`, so the live check never
matched. The post-save audit and the Validation scan compare stored values and
did catch it. The release after 2.1.0 fixes the live check.

---

## Appendix A: Algorithm reference

All 15 methods, with one verified worked example each (payload → check character,
from the module's test fixture). The check is what the algorithm appends to the
payload to form a complete valid ID.

| Algorithm | Payload type / output | Example (payload → check) | Typical use |
|---|---|---|---|
| `iso7064_mod37_36` **(default)** | letters+digits, 1 char | `0ABCD12345` → `K` | Participant/specimen IDs (generator default) |
| `iso7064_mod11_10` | digits, 1 char | `079` → `2` | Strong digit-only check |
| `iso7064_mod97_10` | digits, 2 chars | `1` → `95` | Longer digit IDs (IBAN scheme) |
| `iso7064_mod11_2` | digits, 1 char (may be `X`) | `079` → `X` | Digit IDs where an `X` check is acceptable |
| `iso7064_mod37_2` | letters+digits, 1 char (may be `*`) | `1` → `*` | Alphanumeric with a pure Mod 37,2 check |
| `iso7064_letters1` | 1 letter | `0ABCD12345` → `N` | Letter-only check, single char |
| `iso7064_letters2` | 2 letters (A–F) | `0ABCD12345` → `DC` | Letter-only check, two chars |
| `damm` | digits, 1 char | `572` → `4` | Digit IDs; catches all single-digit and adjacent-swap errors |
| `verhoeff` | digits, 1 char | `123456` → `8` | Digit IDs; strong single-error + transposition coverage |
| `luhn` | digits, 1 char | `7992739871` → `3` | Compatibility only (weakest) |
| `gs1_mod10` | digits, 1 char | `978030640615` → `7` (GTIN `9780306406157`) | GS1 / GTIN / EAN / UPC barcodes |
| `aba_mod10` | digits, 1 char | `01100001` → `5` (routing `011000015`) | US bank routing numbers |
| `mrz_mod10` | digits only, 1 char | `740812` → `2` | ICAO 9303 passport MRZ digit fields |
| `weighted_mod11` | digits, 1 char (may be `X`) | `080442957` → `X` (ISBN `080442957X`) | ISBN-10 style, ≤ 9-digit payloads |
| `none` | — (format/regex only) | — | Codes with a fixed shape and no check character |

Full-pipeline examples (the module's actual normalize → source → compute → compare
path, using the default `iso7064_mod37_36`): `0ABC00001` → `0ABC00001W`;
`TBABC-00239` → `TBABC-002397` (dash stripped). Both validate true; tampering the
last character to `0ABC00001X` validates false.

## Appendix B: Algorithm shorthands

You can write these instead of the full name (case-insensitive), on the bare tag
(`@UVALIDATE=3736`) or inside the JSON (`{"algorithm":"9710"}`).

| Shorthands | Resolves to |
|---|---|
| `3736`, `37,36`, `37_36`, `mod37_36` | `iso7064_mod37_36` (default) |
| `1110`, `11,10`, `11_10`, `mod11_10` | `iso7064_mod11_10` |
| `9710`, `97,10`, `97_10`, `mod97_10` | `iso7064_mod97_10` |
| `112`, `11,2`, `11_2`, `mod11_2` | `iso7064_mod11_2` |
| `372`, `37,2`, `37_2`, `mod37_2` | `iso7064_mod37_2` |
| `letters1` / `letters2` | `iso7064_letters1` / `iso7064_letters2` |
| `mod10` | `luhn` |
| `gs1`, `gtin`, `ean`, `upc` | `gs1_mod10` |
| `aba`, `routing` | `aba_mod10` |
| `mrz`, `icao` | `mrz_mod10` |
| `isbn`, `mod11w`, `weighted11` | `weighted_mod11` |
| `regex`, `format` | `none` (pair with a `pattern`) |

> The separators `,` `_` `-` are interchangeable, and each numeric shorthand also
> accepts a `mod…` prefix (e.g. `mod3736`, `mod9710`). `damm` and `verhoeff` are
> the only methods with **no** shorthand — type the full name. A bare
> `@UVALIDATE` uses the default `iso7064_mod37_36`.

## Appendix C: Rule option reference

Dialog label ↔ JSON key ↔ default, consolidated. "Pooled" options are ignored for
single-value rules.

| Dialog label | JSON key | Default | Scope |
|---|---|---|---|
| Field type | `type` | `single` | all |
| Check-character method | `algorithm` | `iso7064_mod37_36` | all |
| What the check runs over | `source` | `normalized_id` | all |
| Optional format pattern | `pattern` | *(none)* | all |
| Separators to ignore | `strip` | dash, slash, space, underscore, pipe, backslash | all |
| On an invalid value | `blockSave` | `off` | all |
| Only validate when | `when` | *(none)* | all |
| Rule label | `note` | *(none)* | all |
| Extra characters to keep | `keepChars` | *(none)* | pooled |
| Exact ID length(s) | `idLengths` | *(none)* | pooled |
| Minimum ID length | `idMinLen` | `8` | pooled |
| Maximum ID length | `idMaxLen` | `14` (< 2× min) | pooled |
| Expected number of IDs | `expectedIds` | *(none)* | pooled |
| Single value and Pooled rules only: hide the camera scan button on this rule's fields | `scan` | button on (`true`); the box writes `false` | single, pooled |
| Pooled only: Enter saves the form from this field | `enter` | `separator` (Enter adds the separator); the box writes `save` | pooled |

Camera scanning has two more project settings: `camera-scan-hide-all` (off;
when ticked, only rules with `"scan":true`, `"single"` or `"multiple"` show the
button) and `camera-scan-text` (blank; the words of the button and the dialog
per Multi-Language Management language, keyed as in `php/scanner_text.json`).
The system setting `camera-scan-disabled` removes every button on the server.

Project-level: **log-values** (`hashed` / `none` / `raw` / `off`, default
`hashed`), **debug-log** (off), **quiet-ok** (off; a field that passes shows no
line), **shared-reference-fields** (blank; fields every data-entry form may
read for its checks, whatever the person's form rights) and
**after-save-notice-off** (off; when off, the next page tells the person who
saved what the check after the save found for `@UVUNIQUE`, `@UVEXISTS` and
`@UVDELTA`). A **log-values** that cannot be read, or that
holds a value other than these four, is treated as `none`: the module log and
the scan report name records by their keyed hash.

## Appendix D: Safe vs risky patterns

From the module's shared pattern list. **Risky** patterns are rejected at save
time; **safe** patterns pass. Use the safe column as templates.

| Rejected (risky) | Safe alternative / accepted |
|---|---|
| `(a+)+`, `([A-Z]+)*`, `(\d+)+` | `[A-Z]+[0-9]+`, `[0-9A-Z]{9}` |
| `(a\|aa)+`, `(a?)+`, `((a)\|(aa))+` | `(FC\|TB)[0-9]{4}`, `(?:FC\|TB)-[0-9]{4}` |
| `([0-9]{1,20}){1,20}` | `\d{8,10}`, `([A-Z]{2,3})[0-9]{4,6}` |
| `.*.*`, `.*.*.*.*.*b` | `.*x.*` (two quantifiers only) |
| `.*-.*-.*X`, `[A-Z0-9-]*-[A-Z0-9-]*-[A-Z0-9-]*-[A-Z0-9-]*X` | `[A-Z]+-[A-Z]+-[A-Z]+`, `\d+-\d+-\d+` |
| `[0-9]*[0-9]*…b`, `a*a*` | `FC[0-9]{4}`, `TB-[0-9]{6}` |
| `[A-Z]+[A-Z0-9]+`, `A*A*A*9` | `[A-Z]+[0-9]+`, `[A-Z]+-[A-Z]+` |
| `(abc)+(abc)+` | `(abc)+`, `(19\|20)[0-9]{2}` |

Rule of thumb: keep quantifiers over **non-overlapping** classes, put a required
literal between them, and prefer bounded `{n}` / `{n,m}` counts.

## Appendix E: Copy-paste cheat sheet

```text
# Default check-character ID (ISO 7064 Mod 37,36), message only
@UVALIDATE

# Same, but ask before saving a bad value
@UVALIDATE={"blockSave":"confirm"}

# Same, but block the browser save until fixed
@UVALIDATE={"blockSave":"hard"}

# Pick a different algorithm by shorthand
@UVALIDATE=verhoeff
@UVALIDATE=9710                 # ISO 7064 Mod 97,10
@UVALIDATE=gs1                  # GS1 / GTIN / EAN / UPC

# Format only, no check character (hard-blocked)
@UVALIDATE={"algorithm":"none","pattern":"FC[0-9]{4}","blockSave":"hard"}

# Format only, plain shapes
@UVALIDATE={"algorithm":"regex","pattern":"TB-[0-9]{6}"}
@UVALIDATE={"algorithm":"regex","pattern":"(19|20)[0-9]{2}"}

# Check only the digits of a mixed ID
@UVALIDATE={"algorithm":"mod11_10","source":"digits_only"}

# Conditional: validate only when a specimen was collected
@UVALIDATE={"algorithm":"verhoeff","when":"[specimen_type]='2'"}

# Pooled field: 9-char IDs, expect 3
@UVALIDATE={"type":"pooled","idLengths":[9],"expectedIds":3}

# Pooled format-only codes
@UVALIDATE={"type":"pooled","algorithm":"none","pattern":"FC[0-9]{4}","idLengths":[6]}

# No camera Scan button on this field
@UVALIDATE={"algorithm":"3736","scan":false}

# A rack of 12 tubes, scanned in one look; Enter keeps saving the form
@UVALIDATE={"type":"pooled","idLengths":[9],"expectedIds":12,"enter":"save"}
```

---

*This guide documents Universal Field Validator v0.8.0. For installation notes see
[`INSTALL.md`](INSTALL.md); for the manual REDCap test checklist see
[`TESTING.md`](TESTING.md); for the product overview see the
[README](../README.md).*
