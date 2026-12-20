# Choosing a tag

## Contents

- Need to tag
- Close calls
- Combining on one field
- Recipes for common case report form patterns
- Settings a rule may need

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
- **Required: `@UVREQUIRED` versus REDCap's Required flag.** REDCap's flag is unconditional and only warns.
  `@UVREQUIRED` can be conditional and can hold the save. A field already flagged Required gets
  `@UVREQUIRED={"blockSave":"hard"}`; the flag may stay. Do not pair the flag with a `confirm` or `off` rule, which
  tells the person twice.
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

Several tags of the same kind need `when` conditions that can never be true together (branching), and one tag
without `when` acts as the "otherwise". Conditions that can both hold are a runtime conflict: the field then checks
nothing and never blocks, and lint does not catch it. See `guide/combining.md`.

## Recipes for common case report form patterns

Each of these was checked with `uv_expect`; test your own copy the same way.

- **A number with "not known" codes (999, 777, 00).** `@UVRANGE` has no list of allowed codes, so skip the codes with
  a `when` that reads the field itself:
  `@UVRANGE={"soft":[0,30],"hard":[0,365],"hardBlock":"confirm","when":"[miss_days]<>'999' and [miss_days]<>'777'"}`.
  Test it with `uv_expect --field miss_days`, so the value is also the field the `when` reads.
- **Date and time in two fields** ("received after collected"). Put `@UVWINDOW={"from":"[coll_date]","window":[0,null],"blockSave":"confirm"}` (same day or later) on the
  date,
  and compare the times only on the same day:
  `@UVASSERT={"assert":"[recv_time]>=[coll_time]","when":"[recv_date]=[coll_date]","blockSave":"confirm"}`.
- **IDs that must differ within one record** (the slots of a batch, sample 1 and sample 2), with event and instance
  references off: on each later slot,
  `@UVASSERT={"assert":"[id_2]<>[id_1]","when":"[id_2]<>''","blockSave":"confirm"}`, chaining `and [id_3]<>[id_2]`
  on the next. Without the `when`, two blank slots are reported as equal. Against other records use `@UVUNIQUE` with
  `also`.
- **"Completed on or after every date on the form".** One condition holds at most 500 characters and 20 fields, and a
  second `@UVASSERT` on the same field would conflict. Put the check on each source date instead:
  `@UVASSERT={"assert":"[sample_date]<=[form_cmplt_date]","blockSave":"confirm"}` on `sample_date`, and so on.
- **"None of the above" on a checkbox.** `@UVCHOICES` on the checkbox itself:
  `@UVCHOICES={"when":"[scheme(6)]='1'","hide":["1","2","3","4","5"],"blockSave":"confirm"}`. A saved mix of "None" and
  another box is then reported.
- **"Not in the future" blocks, "entered late" only asks, on one date.** These are two `@UVWINDOW` rules, and two
  on one field without exclusive `when`s are refused. Keep the definite error on the date
  (`@UVWINDOW={"notFuture":true,"blockSave":"hard"}`, or with `from` for the order) and put the lateness check on a
  field filled at the end of the form, such as the form completion date:
  `@UVWINDOW={"from":"[activity_date]","window":[0,2],"blockSave":"confirm"}`. Without such a field, choose one
  strictness and say which check was left out.
- **No value entered twice across many slots of one record** (sites 1 to 26). Each comparison needs a pair of
  fields, and one condition reads at most 20 fields. Write each pair once and spread the pairs over the slots: put
  the pair (i, j) on slot j while it reads fewer than 20 fields, else on slot i. Guard each rule with its own slot:
  `"when":"[site_7]<>''"`.
- **A field that sits inside a descriptive field's table** (embedded with `{field}`) has no branching of its own; it
  shows only when its row or table does. Repeat the container's branching as the rule's `when`, for example
  `@UVREQUIRED={"when":"[platform(2)]='1'","blockSave":"hard"}`, so the rule does not fire on a row nobody sees.
- **Read-only fields** (`@READONLY`, `@CALCTEXT`, `@CALCDATE`, calc fields): nobody can correct them on the form, so
  give them no `@UVREQUIRED` and no rule that blocks. Check the source field instead.
- **An ID whose format you were not told.** Do not invent a check character or a pattern. A fixed length or an
  `@CHARLIMIT`/`@PLACEHOLDER` in the dictionary is a hint, not a format. Ask for the format; until it is known, add
  `@UVUNIQUE` where the ID is created and list the format as a question.

## Settings a rule may need

| Needs | Setting | Lint with |
| --- | --- | --- |
| `+ - * /`, `abs()` in a condition | Enable arithmetic in conditions | `--arith` |
| `[event][field]`, `[previous-event-name]`, `[field][previous-instance]`, `[any-instance]`, `references` bindings, `@UVUNIQUE=record`, `@UVDELTA` `vs` of `previous-event`/`first-event`/`previous-instance` | Event and instance references | `--refs` |
| `@UVEXISTS` in another project | The other project must agree (its own setting) | live test only |
| The Validation scan | Turned on by an administrator and the project | live test only |
