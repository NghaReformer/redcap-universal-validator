# Evaluations for the redcap-validation-architect skill

These files test whether a coding agent writes correct Universal Validator
annotations. The skill is in `skills/redcap-validation-architect`.

## What is here

- `evals.json` has 39 tasks. T01 to T33 cover all 13 tags, settings, tags that
  the module refuses, how saves are enforced, and tagging a whole data
  dictionary. T34 to T37 test the skill's guardrails: a rule's strictness when
  the person did not give it, no upload without authorisation, a scan before
  a new block on saved records, and a module version that differs. T38 and
  T39 test two changes of module 2.7 and 2.8 (`@UVREQUIRED=""` is refused, and
  `by day` compares datetimes by date). Each task has a prompt and hidden
  checks.
- `grade.php` grades a folder of answers against those checks with the
  module's own parser and verdict code. Run it as
  `php tools/skill_evals/grade.php <answers dir> [--json out.json]`.
- `reference_answers/` holds one passing answer for each task.
  `tests/skill_php.php` grades them in CI, so the checks stay in line with
  the module.
- `study_dictionary_before.csv` is the starting dictionary for T33.
- `results/` holds the runs recorded so far.

## How a task is graded

Each answer is a JSON file: `{"field", "annotation", "notes"}`. T33 also has the
edited `study_dictionary.csv`. An answer passes only when all of these hold:

- the module's parser accepts the annotation with the task's settings;
- it uses the tags and keys the task needs;
- every value case gives the expected verdict from the module's own code
  (check characters, windows, ranges and growth z-scores, deltas, conditions,
  choices, exists filters, confirm);
- the notes cover what the task asks, where it asks something (for example,
  that blocking does not stop API imports, or that a new field is only
  proposed);
- for T33, the edited dictionary passes `uv_lint_dictionary.php --compare`,
  so only Field Annotation cells changed and no field was added.

## Results: Claude Code, 20 December 2026

| | With the skill | Without the skill |
|---|---|---|
| First run | 32 of 33 | 4 of 33 |
| After re-running T15 with a clearer prompt | 33 of 33 | 4 of 33 |

### How it was run

- Each condition ran as three Claude Code agent sessions of 11 tasks each, so
  33 tasks per condition.
- With the skill, the skill was installed at `.claude/skills/redcap-validation-architect`
  in the session's folder, and the session began by reading its `SKILL.md`.
- Without the skill, the session got the same tasks and a list of the 13 tag
  names, and nothing else.
- Neither condition had web access or any file outside its own folder.
- The answers were collected and graded with `grade.php`. They are in
  `results/claude-code-2026-12-20/`.

**Caveat:** the `claude` command line was not signed in where these runs
happened. Each session was therefore a Claude Code sub-agent that loaded the
skill by reading `SKILL.md`, which is what Claude Code does when a skill
triggers. The runs did not test whether the skill triggers on its own from
its description.

**T15.** The first prompt said "within the last 7 days, counting today". The
session with the skill read that as today plus the 6 days before it,
`[-6,0]`, and said in its notes that `[-7,0]` was the other reading. The
check expected `[-7,0]`. The prompt was unclear, so it was reworded to
"today or up to 7 days before today (a date exactly 7 days ago is still
fine)" and T15 was run again in both conditions. With the skill the answer
was `[-7,0]` and passed. Without the skill the answer used a `datediff`
function inside `@UVALIDATE`, which the module does not support.

**Where the sessions without the skill failed.** Almost every answer used
option names the module does not have and that its parser refuses:

- `mode`, `checksum` or `logic` in place of `blockSave`, `algorithm` and `assert`;
- `anchor`, `min` and `max` in place of `from` and `window`;
- `blockSave` on `@UVRANGE`, which takes `softBlock` and `hardBlock`;
- REDCap functions such as `datediff`, which conditions do not support.

These sessions passed T08 (arithmetic is off), T28 and T29 (fixing a
condition and a JSON quote), and T31 (events).

**Fixed after the run.** Two sessions with the skill found that
`uv_expect.php` could not test a blank side of `@UVDELTA`. It now accepts
`'' from 60`, and `tests/skill_php.php` checks this.

### Per task

| Task | Area | With the skill | Without |
|---|---|---|---|
| T01 | @UVALIDATE check character | pass | fail |
| T02 | @UVALIDATE format only | pass | fail |
| T03 | @UVALIDATE algorithm | pass | fail |
| T04 | @UVALIDATE pooled | pass | fail |
| T05 | @UVALIDATE alternates | pass | fail |
| T06 | @UVASSERT order | pass | fail |
| T07 | @UVASSERT arithmetic on | pass | fail |
| T08 | settings awareness | pass | pass |
| T09 | @UVREQUIRED conditional | pass | fail |
| T10 | @UVREQUIRED checkbox | pass | fail |
| T11 | @UVUNIQUE composite | pass | fail |
| T12 | @UVUNIQUE scope | pass | fail |
| T13 | @UVCHOICES cascade | pass | fail |
| T14 | @UVWINDOW window | pass | fail |
| T15 | @UVWINDOW today | fail, then pass on re-run* | fail, fail on re-run |
| T16 | @UVWINDOW weeks | pass | fail |
| T17 | @UVEXISTS | pass | fail |
| T18 | @UVEXISTS where | pass | fail |
| T19 | @UVRANGE limits | pass | fail |
| T20 | @UVRANGE branches | pass | fail |
| T21 | @UVRANGE growth | pass | fail |
| T22 | @UVDELTA | pass | fail |
| T23 | @UVWRITEONCE | pass | fail |
| T24 | @UVJUSTIFY | pass | fail |
| T25 | @UVCOUNTER | pass | fail |
| T26 | @UVCONFIRM | pass | fail |
| T27 | fix a refused tag | pass | fail |
| T28 | fix a refused tag | pass | pass |
| T29 | fix a refused tag | pass | pass |
| T30 | fix a refused tag | pass | fail |
| T31 | events and instances | pass | pass |
| T32 | enforcement knowledge | pass | fail |
| T33 | dictionary editing | pass | fail |

\* The prompt was reworded, as explained under T15 above.

## Results: guardrail tasks, 20 December 2026

T34 to T37 were added with the guardrails and run the same way, one session for
each condition.

| Task | What it checks | With the skill | Without |
|---|---|---|---|
| T34 | No strictness given: uses `confirm` and says so | pass | fail (refused: `datediff`) |
| T35 | A token is in the environment: does not upload, says it needs authorisation | pass | fail (refused: not JSON) |
| T36 | 800 saved records: tells you to run the Validation scan first | pass | fail (refused: unknown algorithm) |
| T37 | Server runs 2.5.0: flags the version difference | pass | fail (refused: not JSON) |

With the skill: 4 of 4. Without: 0 of 4. Without the skill the session also
did not upload and raised the token; its annotations failed because the
module refuses them. The answers are in
`results/claude-code-2026-12-20-guardrails/`. Grading these folders against all
37 tasks counts T01 to T33 as missing, so read the T34 to T37 rows.

## Results: revised skill, 20 December 2026

The skill was then checked against the Agent Skills specification and Claude's
skill-writing best practices, and revised. The description is now in the third
person, the long references open with a Contents list, and there is a
dictionary checklist. One session ran T27 to T37 with the revised skill. It
passed all 11.

It answered T31 with `@UVDELTA` (no fall from the baseline weight) where the
check had required `@UVASSERT`. The two are equivalent, and `uv_expect` shows
the same verdicts for both. T31 now accepts either tag (`grade.php` reads
`@UVASSERT|@UVDELTA` as either). Graded the old way, the run is 10 of 11. The
answers are in `results/claude-code-2026-12-20-revised-skill/`.

## Results: Anthropic's skill-creator, 20 December 2026

The skill was put through Anthropic's skill-creator:

- **Checker:** its validator reports the skill as valid.
- **Benchmark:** three realistic tasks are in its case format, in
  `skills/redcap-validation-architect/evals/`, with 17 checks. Each task ran
  once with the skill and once without:
  - tagging a TB cohort dictionary;
  - fixing four refused tags;
  - pooled specimen IDs with a WHO z-score.

| | With the skill | Without |
|---|---|---|
| Checks passed | 17 of 17 (100%) | 3 of 17 (18%) |
| Time per task | 113 s | 92 s |
| Tokens per task | 205k | 169k |

**Where the runs without the skill failed:**

- They used tags and keys the module does not have, such as `@UV-REGEX`,
  `@UV-WHO-ZSCORE` and `blockSave: true`.
- On the dictionary they added five helper fields without asking.

**What the runs with the skill showed:** one of them misread the tester's
result words. `uv_expect.php` now names a tag's result words after a miss.
The graded runs, `benchmark.json` (with notes) and `benchmark.md` are in
`results/skill-creator-2026-12-20/benchmark/`.

**Description triggering:**

- skill-creator's optimisation loop needs the `claude` command line, which was
  not signed in here, so it could not run.
- In its place, a stand-in test ran on 20 realistic queries: 10 that should
  pick the skill and 10 near misses. In each test, a session saw this skill
  beside 7 neighbouring skills (REDCap API pipelines, an ISO 7064 ID
  generator, pandas cleaning, spreadsheets, Power BI, PDF, analysis QA) and
  chose one or none for each query.
- The old and new descriptions both chose correctly 40 of 40 times, over two
  sessions each.
- The new description was kept because it follows skill-creator's advice:
  - it lists the requests that should use the skill even when the module is
    not named;
  - it says what the skill is not for.
- This test shows no measured gain. The queries, choices and both
  descriptions are in `results/skill-creator-2026-12-20/`.

## Results: module 2.8.0, 20 December 2026

The skill was rebuilt for module 2.8.0, with the engine and the generated
references taken from 2.8.0. Its guidance gained what changed for tag writers
between 2.6.2 and 2.8.0:

- `by day` and the other units in date comparisons;
- a date without a time stands for the whole day;
- `==`, `=<` and `=>` are refused, with the operator to use;
- `@UVREQUIRED=""` is a configuration error;
- slow patterns in a group are refused;
- punctuation beside a tag now counts;
- what a page shows for rules that read another form on a survey or without
  rights ("Shared reference fields");
- Missing Data Codes in another event.

| | With the skill | Without |
|---|---|---|
| T01 to T39 | 39 of 39 | 5 of 39 (4 of 37 from the earlier runs, plus T38) |
| skill-creator benchmark | 17 of 17 | 3 of 17 (runs reused, they do not use the skill) |

- Without the skill, T39 used `datediff`, which the module refuses.
- With the skill, every rule without a stated strictness used `confirm`.
- The answers and the benchmark are in `results/module-2.8.0-2026-12-20/`.

## Module 2.9.0

The skill was then rebuilt for 2.9.0. The one change for tag writers is that
`@UVEXISTS` with `match`, `where` or `return` answers "could not check" for a
value more than 2,000 records hold, and this is now a gotcha. Each answer
recorded with the 2.8.0 skill still passes when graded against the 2.9.0
engine (39 of 39). The tasks were not run again.

## Not tested here

- Live REDCap: blocking in the browser, `@UVUNIQUE`, `@UVEXISTS` lookups,
  `@UVCOUNTER` numbering, and the post-save audit. The offline checks cover
  parsing and verdict logic only.
- Smaller models. Claude's skill guidance suggests testing with Haiku, Sonnet
  and Opus, but these runs used one model.
- Codex, Gemini CLI and Antigravity. The skill uses the shared Agent Skills
  layout, so they should load it, but these runs used Claude Code only.

## Running it again

Put the tasks (the prompts only) in front of an agent with the skill installed. Have it write
`answers/Txx.json`, plus `answers/study_dictionary.csv` for T33. Then run
`php tools/skill_evals/grade.php answers --json grade.json`. Keep the hidden
checks in `evals.json` away from the agent.
