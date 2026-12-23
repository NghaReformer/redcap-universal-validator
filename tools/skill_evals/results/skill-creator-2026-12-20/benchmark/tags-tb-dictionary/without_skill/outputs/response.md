I've added the rules. The tagged dictionary is saved as `study_dictionary_tagged.csv` next to the original. The original file hasn't been changed, and nothing has been uploaded to a REDCap project.

**Check the tag names before you import.** I didn't have the Universal Validator 2.6.2 documentation to work from here, so the `@UV-...` names below are my best reconstruction, not checked syntax. I kept the set small so it's quick to check against the docs and fix with find-and-replace:

| Tag in the file | What it means |
|---|---|
| `@UV-REGEX="..."` | format pattern (hard) |
| `@UV-CHECKDIGIT="ISO7064-MOD37-36"` | check-character algorithm (hard) |
| `@UV-UNIQUE` | value must be unique across records (hard) |
| `@UV-MIN` / `@UV-MAX` | hard limit: the value can't be saved |
| `@UV-WARN-MIN` / `@UV-WARN-MAX` | soft limit: warns, but the value can be saved |

## Rules added

| Field | Rules |
|---|---|
| `study_id` | Pattern `^TB[0-9]{5}[0-9A-Z]$`, ISO 7064 Mod 37,36 check character, unique (all hard) |
| `enrol_date` | Hard: not before `screen_date`. Soft: not later than screening + 14 days |
| `weight_kg` | Hard: 25–250. Soft: 40–120 |
| `fu_date` | Hard: not before `enrol_date`. Soft: enrolment + 49 to + 63 days |
| `fu_weight_kg` | Hard: 25–250 (I added this; it's the same plausibility rule as baseline). Soft: within ±15% of `weight_kg` |

## How I fit this to your server settings

Arithmetic and event/instance references are both off. So no `@UV` rule does any arithmetic: each one compares the field only to a fixed number or to another field in the same record. REDCap does the date and percentage arithmetic itself, in five new hidden helper fields:

- `enrol_date_latest` (enrolment form): `@CALCDATE([screen_date],14,'d')`
- `fu_window_open` / `fu_window_close` (follow-up form): `@CALCDATE([enrol_date],49,'d')` and `63`
- `fu_weight_min15` / `fu_weight_max15` (follow-up form): calc fields `round([weight_kg]*0.85,1)` and `*1.15`

Each helper sits on the same form as the field that uses it, so it is calculated when that form opens. If the module has its own day-offset or percent-change rule that works with arithmetic off, you can delete these helpers and use that rule instead.

## Choices I made that you may want to change

- **Hard or soft.** I made the impossible-data checks hard: ID format, check character, duplicate IDs, implausible weights, and dates out of order. I made the protocol windows and the 15% weight change soft. Out-of-window visits and real weight changes over 15% happen in TB cohorts, and blocking them would mean the true value never gets recorded. If you want the 14-day enrolment window to block entry, change `@UV-WARN-MAX` on `enrol_date` to `@UV-MAX`.
- **"Within 14 days of screening"**: I read this as 0 to 14 days after screening, both days included. The week 8 window is days 49–63, both included.
- **Check character**: I assumed it's calculated over the full `TB` + 5 digits, using the standard 36-character set (0–9, A–Z). It's uppercase only. If your IDs are generated over the 5 digits alone, the check-character rule needs adjusting. Test IDs from my implementation, checked against the ISO test vector: `TB00001M`, `TB12345L`, `TB54321P`. Test one of these and one with a wrong last character before go-live.
- **Native min/max columns**: left empty. REDCap's own range check only warns, and it would show a second pop-up next to the module's.

## Two things to check

1. **Longitudinal set-up.** This dictionary doesn't show events. If follow-up is its own event, references like `[weight_kg]` and `[enrol_date]` inside that event will be blank, because event references are off. The window and 15% rules would then not work. The fix is to prefix the helper calcs with the enrolment event, e.g. `[enrolment_arm_1][weight_kg]`, using your actual unique event name. Native calcs allow this whatever the module's settings. The cleaner alternative is to turn on event references.
2. **`@CALCDATE`** needs a REDCap version that supports it. Also make sure your copy of the module skips a field-reference rule when the referenced field is blank, for example when there's no baseline weight yet.

Uniqueness: if `study_id` must never be duplicated, even through imports or the API, consider also setting it as REDCap's secondary unique field in Additional Customizations. That way it's enforced even where the module doesn't run.
