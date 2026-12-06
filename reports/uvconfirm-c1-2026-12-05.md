# @UVCONFIRM phase C1: build, review and fixes (2026-12-05)

Branch `claude/uvconfirm-c1-eda59d`, head 141d057, not tagged. It starts from
`main` at da2272c. On the user's word the camera scan session merged 141d057
into `main` as d8aa5b5 while the final CI ran; the CI then passed on 141d057,
so nothing was added after it. The UX review session pushed `main` at d8aa5b5
on 2026-12-05. This report was added to `main` afterwards on its own, so the
branch head stays 141d057. @UVCONFIRM is not part of v2.5.1; it is planned
for 2.6.0 with @UVROLLUP (plan `reports/rollup-confirm-plan-2026-11-26.md`).

## Commits

On top of `main` at da2272c, oldest first:

| Commit | What |
| --- | --- |
| 945ed1e | `Logic::lookupTrim` takes each run of spaces with `strspn` |
| 9e916cc | @UVCONFIRM, phase C1, as first built |
| 2bbd4b1 | Its README, guide, test notes and changelog |
| 15dc665 | `lookupTrim` compared with the old byte walk on 30,000 random strings (TD-14) |
| 8d9767f | Timing checks as ratios of a long input to many short ones (TD-6, PAGE-10, AST-3) |
| c7c6268 | The fixes for the four reviews, with their tests and mutants |
| 3ca818c | The docs for those fixes, the tag counts, and the `docs_claims` count check |
| e4d1472 | Fixes found after the reviews: CI and the live-sheet author (below) |
| 4649375 | The live run sheet for pid 149, its dictionary, and its two twins |
| 141d057 | Docs for e4d1472 |

## What C1 holds

@UVCONFIRM sits on the field where a value is typed a second time and names
the field of the first entry: `@UVCONFIRM=[phone]`, or JSON with `of`,
`compare` (`exact`, `digits`), `paste` (`refuse`, `allow`), `blockSave`
(`hard` by default), `when`, `message` and `caseSensitive`.

- The page hides the first entry once it is left with a value the second does
  not match, without changing its input type, and gives it a Show button. A
  second entry typed first is hidden while the first is blank. Live piping of
  the first entry, and fields REDCap works out from it (`confirmEcho`), are
  hidden with it.
- Paste, drop and suggested text are refused in the second entry while the
  first holds a value. Copy, cut and drag out of either entry are refused until
  the two match.
- The verdict comes on leaving either field and at save, never while typing.
  `blockSave` is `hard` unless the tag says otherwise.
- The server refuses pairs it cannot keep apart (field hook, dictionary hook,
  project pass), and the post-save audit and the scan report `differs` and
  `missing` on the second field.

## Review

Four reviewers read commit f4a92dd without seeing each other's notes or mine:
the server, the page, the tests and docs, and a wargame of a clerk working
round the tag. Their notes are in the shared session folder, outside the repository
(`c1-review-server.md`, `c1-review-page.md`, `c1-review-testsdocs.md`,
`c1-review-wargame.md`). They found 37 defects, 3 of them High. Every one is
fixed on this branch, the Lows and the docs findings included.

| ID | Severity | Finding | Fix |
| --- | --- | --- | --- |
| WG-1 | High | Typing the second entry first let the clerk copy it into the first | Copy, cut and drag out of either entry refused until the two match; a second entry typed first is hidden while the first is blank |
| TD-1 | High | The mask's path through the browser's style methods had no test | The stub style has `setProperty`, `removeProperty`, `getPropertyValue`; mutants on both lines |
| TD-2 | High | Judging an entry never left at save, and the Enter key, were untested | DOM cases for a match and a difference saved without a blur, and Enter under `hard` |
| SRV-1 | Medium | The audit and the scan ignored branching logic | `branchingShows` on both fields; `requiredBranchingRefs` reads the fields both rows' logic reads |
| SRV-2 | Medium | A calc, `@CALCTEXT` or `@CALCDATE` on the form showed the first entry live | `confirmEchoes` names them (`confirmEcho`); the page hides them; piping of them refused |
| PAGE-1 | Medium | The fallback dots were redrawn whether or not the mask was on | Dots placed only while hiding; their listeners added and removed with the mask |
| PAGE-2 | Medium | Show stayed on when the first entry changed | A new value presses Show off |
| WG-2 | Medium | The first entry could be copied until the clerk left it | As WG-1 |
| WG-3 | Medium | A `when` gate the clerk can answer switched the paste and copy refusals off | Refusals ignore the gate; `when` reading either entry refused (WG-7b) |
| WG-4 | Medium | A Missing Data Code from the M menu on the second released a hard block | `__qridHoldCoded`: a coded second holds the save, read-only or not; live check owed |
| TD-3 | Medium | Docs said a hidden pair is not compared; the audit compared it | Fixed by SRV-1; docs say page, audit and scan |
| TD-4 | Medium | Branch conflict and deferred branch untested | DOM cases |
| TD-5 | Medium | Refusal variants and number validations untested | Dictionary rows for `integer`, record ID second, `@HIDDEN`, `@HIDDEN-FORM`, `@READONLY-*`, lower case; fixture row with spaces round a code |
| TD-6 | Medium | Wall-clock checks failed on a busy machine | Long input timed against many short ones, best of three |
| TD-7 | Medium | Tag counts left at the old numbers | Corrected; `docs_claims_php` checks them against `php/modes.json` |
| TD-8 | Medium | Guide lists the new tag contradicts (forms table, `blockSave`, codes) | Each list and table includes `@UVCONFIRM` |
| TD-9 | Medium | Plan section 5 deliverables missing | USER_GUIDE FAQ and codes sentence, dose example with an en/fr message, live run sheet and dictionary for pid 149 |
| PAGE-3 | Low-Medium | Piping receivers drawn later were not hidden | One shared `MutationObserver`, on only while a mask hides |
| SRV-3 | Low | `@HIDDEN-APP` accepted | Refused |
| SRV-4 | Low | A value typed against a code first was never reported | `differs` |
| SRV-5 | Low | Unreadable codes turned a code first into a false `missing` | Rule problem, not compared |
| PAGE-4 | Low | Selecting fallback-masked text showed the value | Selection made transparent; spell check and autocomplete off while hidden |
| PAGE-5 | Low | A refused paste gave a verdict while typing | The note only |
| PAGE-6 | Low | Messages and counts about a first entry that is not there | Misses counted only against a first value; own text for a blank first; paste refused only while the first holds a value; judged starts at the loaded value |
| PAGE-7 | Low | Status regions rewritten and read again on unrelated changes | Written only when their text changes; note is not a live region; Show named for its field |
| PAGE-8 | Low | `@PASSWORDMASK` first: piping not hidden | Text-less mask hides piping and echoes, no Show |
| PAGE-9 | Low | Autocomplete off for an `allow` variant; suggestions answered as paste; Chrome autofill | Attributes follow the paste rule; the note names suggested text; autofill is a live check |
| PAGE-10 | Low | Two wall-clock assertions | As TD-6 |
| WG-5 | Low | Piping drawn after the mask showed the first entry | As PAGE-3 |
| WG-6 | Low | `"digits"` dropped digits of other scripts | `\p{Nd}` kept in both twins |
| WG-7 | Low | Echo fields accepted; a `when` reading the pair accepted | Echoes hidden and their piping refused; such a `when` refused |
| TD-10 | Low | Watchers for silent changes and branching untested | DOM cases |
| TD-11 | Low | Twin suites pinned opposite codes-map contracts | A code is one only when the map gives it `true`, in both twins |
| TD-12 | Low | No longitudinal, repeating or durable-scan test | Added |
| TD-13 | Low | No mutant writes into either field | Three mutants; the field hook's own self-reference refusal kept on purpose |
| TD-14 | Low | CHANGELOG errors | Corrected; the 30,000-string comparison is in `tests/lookup_php.php` |
| TD-15 | Low | Docs said the first entry turns to dots as soon as it holds a value | Reworded: once left, and only while the second does not match |

Found after the reviews and fixed in e4d1472:

- CI (`walkers_php`): the field hook parsed `when` without the arithmetic
  option, so on a project with arithmetic on, a `when` such as
  `[phone]+1>5` read no fields and was not refused. It is now parsed with
  `ModeRegistry::condOptions` and listed in `PARSE_SITES`; a test and a
  mutant cover it.
- Live-sheet author: a refused paste's note outlasted a `when` that turned
  true. The note now lasts until the next verdict.
- Live-sheet author: with paste refused, only the second box asked for no
  autocomplete, so one autofill pick could fill both. Both boxes ask for none
  now.

One behaviour is left as it is. A tag the field or dictionary hook refuses reaches the page
config as a rule of type `single` carrying the `configError`, for every tag
(`@UVWRITEONCE`, `@UVDELTA` and `@UVJUSTIFY` do the same). The page shows the
error either way. It is module-wide and older than C1, so it is left for a
change of its own.

## Tests

Every step of `.github/workflows/parity.yml` was run locally on 141d057
through Git Bash, one job after the other:

| Job | Result |
| --- | --- |
| JS (Node 24) | 55 steps passed, 0 failed |
| PHP 8.3 | 77 steps passed, 0 failed (1 skipped: the `apt-get` time zone step, Linux only) |
| PHP 7.4 | 77 steps passed, 0 failed (the same step skipped) |

The @UVCONFIRM suites on the final tree:

| Suite | Checks |
| --- | --- |
| `tests/confirm_php.php` | 146 |
| `tests/confirm_js.cjs` | 68 |
| `tests/confirm_dom_js.cjs` | 252 (and again on `js/engine.min.js` through `engine_min_js`) |
| `tests/confirm_module_php.php` | 121 |
| `tests/confirm_live_twin_php.php` | 120 |
| `tests/confirm_live_twin_js.cjs` | 184 |
| `tests/confirm_mutations.py` | 174 mutations, every one killed |

The other mutation runners on PHP 8.3, all with every mutant killed:
`delta` 305, `writeonce` 306 (12 need a database or intl), `justify` 171
(22 need a database), `arith` 158, `counter` 67 (2 need a database),
`exists_where` 41, `lookup_index` 6 (36 need a database). No MySQL server was
available, so the database-only mutants and the SQL matrix were not run; C1
adds no SQL.

Timing checks that failed on a loaded machine (TD-6, PAGE-10, and AST-3,
which predates C1) now compare a long input with many short ones, best of
three. Other sessions ran their CI on the same machine throughout, and no
step failed on time.

## Left for the live check on pid 149

The run sheet is `docs/testbed/CONFIRM_LIVE_ACCEPTANCE.md`, with the
dictionary `docs/testbed/uvconfirm_test_fields.csv`. Its twins check every
expected answer that a stub can check. These need a real browser or device:

Section L of the sheet, each a device check:

- **L1, browser mask (plan C0).** What `CSS.supports('-webkit-text-security','disc')`
  answers in each browser used, whether the native dots or the dot overlay
  show, and whether selected masked text can be read in Firefox.
- **L2, live piping class (plan C0).** That REDCap 17 draws
  `span.piping_receiver.piperec-<event>-uc_phone`; if not, the tag and class it
  uses.
- **L3, Chrome profile autofill (PAGE-9b).** Whether Chrome fills both boxes
  from one pick despite `autocomplete="off"`, and whether the pair then
  reaches the tick.
- **L4, Android keyboard clipboard (WG-2).** Whether Gboard's clipboard chip
  sends `insertText` (accepted, as typing) or `insertFromPaste` (refused).
- **L5, Missing Data Code read-only state (WG-4).** Whether REDCap 17 makes a
  text box read-only after a code is picked from the "M" menu; the engine
  holds the save either way.
- **L6, `@PASSWORDMASK`.** The type of the box, and whether REDCap pipes the
  PIN in clear after the match.

The graph rebuild and `/graphify` for the changed docs are owed in the
checkout that holds the merge.

## Decisions taken

- The field hook keeps its own refusal of an `of` that names the field itself,
  although `confirmPairs` also refuses it as "itself a second entry" (TD-13):
  the field hook's message says what to do.
- Paste refusal stays on `insertReplacementText` as plan 3.9 says, so a
  spelling suggestion in the second entry is refused; the note now says
  "Paste and suggested text are turned off here", and spell check is off in
  the second entry while the first holds a value.
- The mutant "a coded second in a hidden row holds the save" was dropped as
  equivalent: a pair in a hidden row is never left invalid, since the check
  quiets it and the save checks it again first.
