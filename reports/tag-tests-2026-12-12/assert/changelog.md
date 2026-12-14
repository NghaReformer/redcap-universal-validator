**`@UVASSERT`: the findings of the 2026-12-12 test.** The first fix closes a way to read a value from a form a person may not open, and is in code that every tag with a condition uses. Nothing in the database changes.

### Fixed

- **A yes or no under a field no longer gives away a value of a form the person may not open (ASSERT-1, all tags with a condition).** A rule that compares a field of a barred form with a field of another form, such as `[guess]>=[result]`, was worked out on the server and its answer sent to the page. A person could save a guess on the form they may edit, open the form with the rule, and halve the range each time: ten page views gave a number between 0 and 1,023. The same worked in `when`, in arithmetic, over events and instances, through a named reference, its `match`, its `aggregate` or its `elapsedFrom`, and on a survey for the answers of any other form. Such a rule now gives no verdict on that person's page, says that it is checked after the save, and is checked then. The live lookups of `@UVUNIQUE` and `@UVEXISTS` choose no branch from such a comparison either.
- A save no longer logs "could not be checked" for a correct pair on a repeating form when another form is saved (ASSERT-5, all tags). A rule is now passed over when none of its fields is on the saved form and it reads none of that form's fields for a field elsewhere.
- The dialog that holds a save names only the fields that have to be fixed. A field with a rule that may be saved as it is was listed with them (ASSERT-7, all tags).
- `==`, `=<` and `=>` in a condition are refused with the operator to write instead. A character that is not plain ASCII is named with its code, and the message says to compare the choice code or to type the quotes again. `[event][field]` with event references switched off names the setting that allows it (ASSERT-7, all tags).

### Changed

- **A rule that compares fields of two other forms shows no verdict to a person who may not open one of them, and to a survey respondent.** It showed OK or the message up to 2.7.0. For a person who may open both forms nothing changes. Two fields of one other form still give a respondent the verdict. A comparison with a fixed value, such as `[arm]='2'`, still gives everybody its answer, as documented.

### Deploy

- `UniversalValidator.php`, the `php` folder and the `js` folder together.

### Tests

- `tests/rights_assert_oracle_php.php` searches for a hidden saved value from the answers alone, in 18 ways. The code before this fix gives it away in every one. Nine controls hold the answers that must go on coming.
- `tests/rights_assert_php.php` and five more suites run `@UVASSERT` for 20 kinds of person, with events and instances, branches, the settings dialog, every option with every wrong type, and page against audit against scan on random rules. `tests/rights_assert_fuzz_js.cjs` and `tests/rights_assert_fuzz_php.php` compare both runtimes with an oracle written from the guide, dates with and without a unit included.
- `tests/assert_mutations.py`: 19 mutations.
