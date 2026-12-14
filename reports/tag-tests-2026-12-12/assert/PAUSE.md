# `@UVASSERT`: where the work stands at the pause of 2026-12-14

Branch `fix/assert-findings`, worktree `test-tag-assert-dd8792`. It holds 2.7.3 (7a6bf25). Not merged into `main`, not
pushed.

## Done

- ASSERT-1, ASSERT-5 and ASSERT-7 are fixed. ASSERT-3 and ASSERT-4 came fixed with CHOICES-3 and CHOICES-4. ASSERT-8
  stays as documented. `findings.md` gives the state of each.
- README, the examples guide, `EVENT-INSTANCE-REFERENCES.md`, `changelog.md`, `report.md` and `matrix_fix.csv` describe
  the branch as it is now, so before the ASSERT-2 change below.
- New suites are in `parity.yml` and `tests/README.md`.

## Test runs

| Run | Code | Result |
|---|---|---|
| All PHP suites (126), PHP 8.3 | 65723d4 | pass, except the guard check on two `rights_range` files, fixed in 7a6bf25, and a clock check of `lookup_edge_php` inside `form_rights_php`, which passes alone |
| All JavaScript suites (80) | 65723d4 | pass |
| `cli_guard`, `docs_claims`, `docs_examples`, `rights_range_php`, `ci_workflow` | f444dcf | pass |
| PHP 7.4, the suites of this tag and 13 others | f444dcf | pass |
| Random conditions, 80,000 in PHP and JavaScript, and 43,200 verdicts of page, audit and scan | f444dcf | 0 differences |
| `tests/assert_mutations.py`, 19 mutations | f444dcf | stopped at the pause: 12 of 19 caught. The last 7 were caught in earlier runs, before the merges |

## Open

### 1. ASSERT-2, decided: hide the answer. Nothing is built yet

The decision, as the coordinating session passed it on from the user on 2026-12-14:

- A person who may not open the form of a field does not see on the page whether a rule on that field holds. They read
  "checked after the save", and the rule is checked then.
- The same for a `when` on such a field, for every tag. "Required when `[hiv]='1'`" no longer warns or holds a save for
  people without rights to the HIV form.
- An administrator can allow single fields in the project setting "Shared reference fields".
- Surveys: the same applies to respondents, and "Shared reference fields" works on surveys too from now on.

To build at the one place where conditions are settled for the page, for all tags, with tests for these points:

1. No trace of the answer: not in the page configuration, the lookup answers, the note after a save, or in which rules
   are sent. Read the change of the note after a save on `fix/unique-findings` (UNIQUE-2) first.
2. Fields on the same form, and forms the person may open (read only counts), behave as today.
3. Audit, scan and the check after the save stay complete.
4. Designers need to find out: the configuration check or the settings page says which fields rules read across forms.
   If that is more than a small addition, write it down as a proposal.

README, `EVENT-INSTANCE-REFERENCES.md`, the examples guide and the help text of the setting have to say the same. In
`changelog.md` it goes under "Changed", the survey part first: existing survey rules that read another form stop
answering on the page until the field is listed.

Notes for the build:

- The places: the last `return ['const', ...]` of `Logic::fold()`, the branch of `TemporalRules::compile()` that works
  out a Boolean when `$denied` and nothing is live, the branch selector in `LiveLookups.php`, and
  `UniversalValidator::disclosableFields` for the setting on surveys.
- The rule is wider than that of ASSERT-1: any comparison that reads a field the person may not read gives no answer.
  `$controlled`, `knownFields()`, `formsNotNamed()`, `$mixed` and `anyone` can then probably go.
- Tests that hold today's behaviour and have to change: the ASSERT-2 block of `rights_assert_findings_php.php`; in
  `rights_assert_oracle_php.php` the controls "a fixed value against another event", "two fields of one other form" and
  "two entries that are each compared with a fixed value"; the expectations for `x_gate` in `rights_assert_php.php`; the
  mutations about two fields of one form, a fixed value and "counts for the next"; and `crossform`, `temporal` and
  `unique_max` suites that expect a constant for a barred form.
- To settle while building: on a survey shown one section per page, the respondent's own answers on an earlier page are
  on the same form. Point 2 keeps them as today.

### 2. ASSERT-6, not decided

A Missing Data Code in a field of another event is compared as written. Leave it as documented until the user has
answered. Recommended: `<`, `>`, `<=` and `>=` give no answer, as within one event.

### 3. Still to run

- After the ASSERT-2 change: every suite, `tests/assert_mutations.py` in full, and `tests/unique_max_mutations.py`, two of
  whose mutations name lines of this branch.
- Live on pid 169, with an administrator and the test account. The dictionary is `dictionary_169.csv`, not uploaded yet.

### 4. For the merge

On 2026-12-14 a trial merge with `fix/unique-findings`, `fix/confirm-findings`, `fix/exists-findings` and
`fix/required-findings` conflicted only in `js/engine.min.js` and `tests/docs_expect_fixture.json`, which are generated,
and in `tests/README.md`.
