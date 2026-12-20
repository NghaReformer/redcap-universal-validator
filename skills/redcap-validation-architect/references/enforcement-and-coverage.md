# What the module enforces, and where

Tell people the truth about this before they rely on a rule. Detail: `module/how-it-works.md`,
`module/scan-and-audit.md`, `module/testing.md`.

## Three layers

| Layer | When it runs | What it does | What it cannot do |
| --- | --- | --- | --- |
| The page (browser) | As data is typed on a data entry form or survey | Shows the message; with `blockSave` `confirm` asks, with `hard` holds the save until fixed | Nothing for the API, the Data Import Tool, or any write that is not a form or survey save |
| The post-save audit | On the server after each save (`redcap_save_record`) | Re-checks every rule of every tag on the saved form with the same semantics and writes each violation to the module log; writes what the module owns (`return` values, `@UVCOUNTER` numbers) | Reject the save: it runs after REDCap has written it. Whether it fires for imports and API writes depends on the REDCap version; verify on your instance (`module/testing.md`) |
| The Validation scan | On demand, on a project page, once an administrator and the project turn it on | Runs every rule over every saved record, whatever wrote it, lists violations, exports CSV | Run in real time |

So `"blockSave":"hard"` is strong for human data entry and is not a data contract. For data that arrives by API or
import, the scan is the reliable net.

## Rules that read another form

A rule whose condition or input reads a field on another form never holds the save. On a survey, and for a person
without rights to that form, the page gives no answer at all unless the field is listed under the project setting
"Shared reference fields" (since 2.8.0, also for a comparison with a fixed value). The post-save audit and the scan
still check it. List only fields that everyone who sees the page may know.

## Choosing blockSave

If the person did not say how strict a rule should be, use `confirm` and tell them you chose it. Use `hard` only when
they asked to block. Before a rule that can hold a save goes on a project that already has records, have them run the
Validation scan for it: a saved record that breaks the rule is held the next time its form is saved.

- `off` (default): a message only. Right for soft, advisory rules and when staff must be able to save and come back.
- `confirm`: asks "save anyway?". Right when exceptions are legitimate but should be deliberate.
- `hard`: holds the save. Right for identifiers, eligibility gates and anything a later fix cannot repair. Pair a hard
  rule with `@UVJUSTIFY` when real exceptions exist (a heavy patient, a late visit) so staff are not forced to enter a
  false value.
- `@UVRANGE` sets each tier: `softBlock` (`off` or `confirm`, default `confirm`) and `hardBlock` (`confirm` or `hard`, default `hard`); `blockSave` is refused on it.
- Read-only fields never block. A rule the module cannot evaluate (a deferred cross-form reference on a survey) shows no
  verdict and never blocks.

## Privacy

The module log stores a keyed hash of the record and value by default, not the raw identifier; projects can choose
stricter or looser logging. A keyed hash is pseudonymous, not anonymous. `@UVUNIQUE` and `@UVEXISTS` answer only
used/free or found/not found to the page, and only for fields that carry the rule; on surveys they are off unless the
rule opts in with `"surveys":true`.

## What to say when handing over a rule

"This holds the save on the form. It does not stop API, import or Mobile App writes, and the audit may not log
them; the Validation scan finds them. Turn the scan on if data arrives by import."
