# Choosing a tag

Start from what must be true of the data, then pick the tag. Every example tag below parses with the module (checked in
the module's CI by `tests/skill_php.php`). Field types each tag accepts: `guide/field-types.md`.

## Need to tag

| What must hold | Tag | Example |
| --- | --- | --- |
| An ID has a valid check character (typos, mis-scans) | `@UVALIDATE` | `@UVALIDATE=3736` |
| A code has a fixed shape, no check character | `@UVALIDATE` with `"algorithm":"none"` and a `pattern` | `@UVALIDATE={"algorithm":"none","pattern":"TB-[0-9]{6}","blockSave":"hard"}` |
| One box holds several IDs (a pool, a rack) | `@UVALIDATE` with `"type":"pooled"` | `@UVALIDATE={"type":"pooled","idLengths":[9],"expectedIds":3}` |
| One field accepts IDs of several studies or formats | `@UVALIDATE` with `alternates` | see `tags/uvalidate-alternates.md` |
| Two fields agree, a date order, a dose limit, any cross-field condition | `@UVASSERT` | `@UVASSERT="[end_date]>=[start_date]"` |
| A total adds up, a dose per kg (arithmetic) | `@UVASSERT` with the arithmetic setting on | `@UVASSERT={"assert":"[dose_mg] <= [weight_kg] * 15"}` |
| A field must be filled, always or under a condition, with a real block | `@UVREQUIRED` | `@UVREQUIRED={"when":"[consent]='1'","blockSave":"hard"}` |
| No two records share a value (or a value + site) | `@UVUNIQUE` | `@UVUNIQUE={"with":["site"],"blockSave":"hard"}` |
| A value may be shared by at most N records (a batch of 40) | `@UVUNIQUE` with `max` | `@UVUNIQUE={"max":40}` |
| Offer only the choices that fit other answers (cascades) | `@UVCHOICES`, one tag per branch | `@UVCHOICES={"when":"[country]='1'","show":["101","102"]}` |
| A date is within N days of another date, of today, or in a period; not in the future | `@UVWINDOW` | `@UVWINDOW={"from":"[enrol_date]","window":[21,35]}` |
| A value must already exist: a record ID, a screening log entry, an ID in another project | `@UVEXISTS` | `@UVEXISTS={"in":"[screen_id]","where":"[eligible]='1'"}` |
| Copy fields from the record found (site, date of birth) | `@UVEXISTS` with `return` | see `tags/uvexists-return-where.md` |
| A number is usual (soft) and plausible (hard) | `@UVRANGE` | `@UVRANGE={"soft":[12,17.5],"hard":[3,25],"unit":"g/dL"}` |
| A child's measurement against WHO growth z-scores; write the z-score | `@UVRANGE` with `reference` | see `tags/uvrange-growth.md` |
| A number has not jumped since the last visit or a baseline field | `@UVDELTA` | `@UVDELTA={"vs":"[weight_screening]","max":5}`; `"vs":"previous-event"` needs event and instance references |
| A value may not be changed after its first save (except named roles) | `@UVWRITEONCE` | `@UVWRITEONCE={"roles":["Data manager"]}` |
| An out-of-rule value may be saved when a reason is written | `@UVJUSTIFY` next to the rule | `@UVRANGE={"hard":[30,250]} @UVJUSTIFY={"reason":"[weight_reason]"}` |
| Number the people who qualify (enrolment number, every 5th person) | `@UVCOUNTER` | `@UVCOUNTER={"when":"[eligible]='1'","format":"S-{seq:4}"}` |
| A value typed twice must match (double entry of a phone, an ID, a dose) | `@UVCONFIRM` on the second field | `@UVCONFIRM={"of":"[mobile]","compare":"digits"}` |

## Close calls

- **Dates: `@UVWINDOW`, not `@UVASSERT`.** Conditions cannot do date arithmetic (`datediff` is refused). Use
  `@UVWINDOW` for "within N days/weeks/months", "not in the future", "in last month". Use `@UVASSERT` only for plain
  order (`[end_date]>=[start_date]`), adding `by day` when one side is a datetime and the time of day should not
  count (`[discharge_time]>=[admission_time] by day`).
- **Typed twice: `@UVCONFIRM` or `@UVASSERT` with `"exact":true`.** `@UVCONFIRM` hides the first entry while the second
  is typed, holds the save by default and can compare digits only. `@UVASSERT={"assert":"[a]=[b]","exact":true}` is a
  plain comparison.
- **`@UVUNIQUE` versus `@UVEXISTS`.** Unique says no other record holds the value; exists says some record (or another
  project) already holds it. A specimen ID on a result form is usually `@UVEXISTS` against the collection form plus
  `@UVUNIQUE` on the collection form itself.
- **Numbers: `@UVRANGE` versus REDCap min/max.** `@UVRANGE` gives two tiers (soft note, hard block), limits by group
  through `when` branches, and growth z-scores. REDCap's own min/max is one soft tier.
- **Required: `@UVREQUIRED` versus REDCap's Required flag.** `@UVREQUIRED` can be conditional and can hold the save.
  Do not also tick REDCap's Required flag on the same field.
- **Choices: `@UVCHOICES` versus `@HIDECHOICE`.** `@UVCHOICES` reacts to other answers live and can check the saved
  choice; a cascade is one `@UVCHOICES` per branch, each with its own `when`. A hidden selection is not cleared.
- **Reasons: `@UVJUSTIFY` releases `@UVALIDATE`, `@UVASSERT`, `@UVREQUIRED`, `@UVCHOICES`, `@UVWINDOW`, `@UVRANGE`,
  `@UVDELTA` and `@UVEXISTS` on its field, never `@UVUNIQUE`, `@UVWRITEONCE` or `@UVCONFIRM`. The reason field must be
  on the same form (Text, Notes, dropdown, radio or SQL).
- **Something the module cannot express.** If the rule needs a function, a smart variable, or arithmetic on dates,
  say the module cannot express it as written and offer the nearest supported rule (often `@UVWINDOW`, a calc field
  checked with `@UVASSERT` or `@UVRANGE`, or a REDCap Data Quality rule).

## Combining on one field

Different tags compose: an ID field is commonly

```text
@UVREQUIRED="[consent]='1'" @UVALIDATE={"algorithm":"3736","blockSave":"hard"} @UVUNIQUE={"blockSave":"hard","message":"That participant ID already exists"}
```

Several tags of the same kind need different `when` conditions (branching), and one tag without `when` acts as the
"otherwise". See `guide/combining.md`.

## Settings a rule may need

| Needs | Setting | Lint with |
| --- | --- | --- |
| `+ - * /`, `abs()` in a condition | Enable arithmetic in conditions | `--arith` |
| `[event][field]`, `[previous-event-name]`, `[field][previous-instance]`, `[any-instance]`, `references` bindings, `@UVUNIQUE=record`, `@UVDELTA` `vs` of `previous-event`/`first-event`/`previous-instance` | Event and instance references | `--refs` |
| `@UVEXISTS` in another project | The other project must agree (its own setting) | live test only |
| The Validation scan | Turned on by an administrator and the project | live test only |
