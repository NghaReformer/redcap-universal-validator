# Clarifying questions

## Contents

- When and how to ask
- Read the dictionary first
- The core questions
- The ID interview
- Questions by type of project
- If nobody can answer
- A first message, as an example

## When and how to ask

Good validation depends on facts the dictionary does not hold: the protocol's limits, the ID format, how strict each
rule should be, how data reaches REDCap. Ask for them before you write tags, not after.

- **Ask once, early, in one numbered batch.** About ten questions; sub-questions are fine where one topic needs
  them (the ID interview), and a few more where the project truly needs them. Put the ones that change the most tags first.
- **Give your default with each question**, so a short "yes" settles it: "Required fields block the save (my
  default), or only warn?"
- **Ask only what changes the tags.** Do not ask what the dictionary already shows. Say what you inferred instead:
  "The project is longitudinal (it has `redcap_event_name` references), so I will…"
- **Ask again later only when a new question blocks a rule.** Collect the rest for the hand-over.
- **Never guess a protocol number or an ID format.** Ask, or write the rule as a `confirm` question with the number
  marked as a placeholder in your report.

## Read the dictionary first

Before you ask, find out from the file:

| Look at | It tells you |
| --- | --- |
| Form names and the number of forms | The kind of project, and which forms collect what |
| `required_field` | What the team already wants filled (completeness) |
| Text validation, min and max | Units, date formats, ranges already set |
| `@CHARLIMIT`, `@PLACEHOLDER`, field notes | Lengths and hints for IDs (a hint, not a format) |
| Branching logic | Dependencies between answers (consistency) |
| `@CALCTEXT`, calc fields | Derived values and the codes they return |
| `@HIDDEN`, `@READONLY` | Fields staff cannot fix, which never block |
| Survey-like labels ("you", "your") | Forms filled by participants, where some tags behave differently |
| `[event][field]`, `[field][previous-instance]` | Event or instance references are on |
| Several `record_id` rows or a `project` column | A file that joins several projects; split it, one dictionary per project |

## The core questions

Ask each unless the person or the file has already answered it.

1. **Module version** on the server (the folder is `universal_validator_vX.Y.Z`).
2. **Project settings**: arithmetic in conditions, and event and instance references. Default: both off.
3. **Strictness**: for a rule the person did not grade, warn, ask (`confirm`) or block (`hard`)? Default: `confirm`,
   and `hard` for fields already marked Required.
4. **Saved records**: is the project in production with data? Default: yes, so new blocks wait for a Validation scan.
5. **Who enters data, and how**: staff on forms, participants on surveys, the REDCap Mobile App, imports, the API?
   Only form and survey saves are checked as they happen; the rest only by the Validation scan (the audit may not run for them).
6. **IDs**: run the ID interview below for every kind of ID. It needs sample IDs, so ask for them in the first batch.
7. **Limits and windows** from the protocol: plausible and usual ranges with units, visit and procedure windows,
   how late data may be entered.
8. **Sites and groups**: do Data Access Groups or sites differ in rules, codes or languages?
9. **Languages** of the messages (Multi-Language Management).
10. **What already exists**: Data Quality rules, reports or a validation plan the tags should match.

## The ID interview

An ID rule that is wrong refuses every real ID, or lets every typo through. Get IDs right before anything else. For
each kind of ID in the project (participant, household, specimen, aliquot, kit, site, staff, form), ask:

1. **Which fields hold it**, and where it is created (one field) versus where it is referred to (others).
2. **Its structure.** Prefix or study and site code, separators, fixed or variable length, letters allowed, upper or
   lower case, any part that changes by site or year.
3. **Whether it has a check character**, and if so: the algorithm's name, how many characters it adds, and which
   part of the ID it is calculated over (the whole ID with the prefix, the digits only, or the last run of digits).
   These answers set `algorithm`, `source` and `strip`. Names are not enough: two tools both called "Mod 37,36" can
   compute different characters.
4. **Samples to prove it.** Ask for 5 to 10 valid IDs from the ID generator, the label printer's file or unused
   labels, and one or two known to be wrong if they have them. Never ask for IDs of enrolled participants. Run
   `scripts/uv_id_detect.php` on the samples: it finds the algorithm, `source`, `strip` and pattern that accept all
   of them. When several fit, ask for more samples; when none fits, ask again about the algorithm.
5. **Who issues it**: software, pre-printed labels, `@UVCOUNTER`, or typed by staff.
6. **How it is entered**: typed, or scanned from a barcode or QR code. For a scanner, ask for the exact text it
   produces (prefixes, separators, trailing characters).
7. **Several formats**: old and new formats, or one per site. These become `alternates`.
8. **Several IDs in one field** (a pool, a rack, a batch): the separator between them and the maximum number.
9. **Uniqueness and references**: unique in the project, per site or per visit; may it appear in other fields
   (`also`); must it already exist on another form or project (`@UVEXISTS`)?
10. **Corrections**: who may correct an ID after it is saved (`@UVWRITEONCE` roles).
11. **Strictness**: should a failed check character block the save? A failed check character is almost always a
    typo. Default: `hard` for a check character confirmed by samples, `confirm` for a pattern alone.

Without samples, write no check-character rule. Write a pattern only from a format the person states, and say so
in the hand-over.

## Questions by type of project

Add the questions that fit. The rules each type usually needs are listed so you can tell the person what you plan.

| Type | Usual rules | Questions to add |
| --- | --- | --- |
| Clinical trial or cohort | Eligibility against measured values, consent before any procedure, visit windows, dose and lab ranges, adverse event dates, randomisation locked | Visit schedule and windows; eligibility thresholds; which values lock after randomisation; units of each lab test |
| Survey, social or behavioural research | Skip patterns that must agree, "None of the above", ages and household numbers in range, interview date not in the future | Which answers are self-reported and must be accepted as given; country or setting norms; how "don't know" and "refused" are coded |
| Laboratory, specimens, biobank | Specimen and aliquot IDs with check characters, chain of dates and times (collection, receipt, test, result), invalid results repeated, storage positions unique | ID and barcode formats; turnaround times; result codes that need a repeat; how batches or pools are recorded |
| Registry or surveillance | Case unique per person (name and date of birth), dates in order (onset, diagnosis, report), reporting delay, codes from a list | How one person is identified across reports; reporting deadline; which case definitions the form encodes |
| Programme monitoring, evaluation | Counts that add up, a period's dates inside the period, no negative numbers, targets | Reporting period; which totals must match; allowed corrections after submission |
| Costing, facility or service assessment | Costs and counts never negative, whole currency units, parts no more than totals, one assessment per facility and period, rows complete when started | Currency and units; costing period; which facility list; upper limits that should only ask |
| Education, workforce, administration | IDs unique, dates of service in order, grades or scores in range, one record per person per period | Scales and pass marks; academic or fiscal periods |
| Animal, agricultural, environmental | Sample or site IDs, measurement ranges by species, crop or season, units, GPS within the study area | Species and unit ranges; sampling schedule; site list |

## If nobody can answer

When you must go on without answers (an automated run, or the person asks you to proceed):

- Use the defaults above and list every question with the default you chose, in your notes and in the hand-over.
- Write rules that need a number you were not given as `confirm` soft limits, never `hard`, and mark them.
- Leave out rules that rest on an assumption about people or places; list them as questions.
- Write no check-character rule and no ID pattern you were not given; keep `@UVUNIQUE` for the ID.

## A first message, as an example

> I've read `study_dictionary.csv`: 14 forms, 620 fields, longitudinal (3 events), 410 fields marked Required,
> two ID fields with a 10-character placeholder. Before I add rules, eight questions. My default is in brackets.
>
> 1. Which module version is on the server? [2.9.0]
> 2. Are arithmetic in conditions and event/instance references on? [both off]
> 3. Should fields already marked Required block the save, or only warn? [block]
> 4. For other rules you have not graded: warn, ask, or block? [ask]
> 5. Is the project live with records? [yes, so I'll list the rules to scan first]
> 6. For `participant_id` and `specimen_id`: the format, whether there is a check character and which algorithm
>    makes it, and 5 to 10 valid IDs from your ID generator or unused labels (not IDs of enrolled participants), so
>    I can prove the rule. Are they scanned or typed? [until then I'll only check they are unique]
> 7. What are the visit windows and the plausible ranges for weight, height and temperature? [I'll mark mine as
>    placeholders and use `confirm`]
> 8. Does data also arrive by import or the Mobile App? [no]
