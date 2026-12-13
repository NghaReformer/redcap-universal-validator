# @UVALIDATE on 2.6.2: findings

Commit `a3209a7`. All 16 were fixed on 2026-12-13 at the user's request, on the local branch `fix/validate-findings`
(not pushed, not merged, not deployed). The text below describes 2.6.2. The test scripts named below are in `scripts/` here;
they run from a `tests/` folder of the repository. `rights_validate_findings.py` printed 19 of 19 OPEN on 2.6.2 and prints 0 open on the branch.
Seen again on the live server on 2026-12-13 (chpr-redcap.org, pid 170, module 2.6.2, REDCap 17.0.6): VALIDATE-1 to 8, 12 and 14,
and the page side of 9. Rows "live: ..." in `matrix.csv`. 10, 11, 13, 15 and 16 were proven only on the stand-in form.
"Person" numbers are those of the brief. No finding depends on rights. Every person got what the documents say.

### VALIDATE-1 [High] [PROVEN] A pooled box with the default lengths reads a mistyped ID as other, valid IDs and says "all verified"

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: typed separators keep IDs apart, in both languages. 0 of 6,000 boxes with separators pass with a wrong ID. Jammed IDs with the default lengths still pass in 0.3 to 1.6 % of boxes; the guide now says to separate them or set `idLengths`. A whole typed word with a wrong check character is a red cross and `check-character` in the log (it was `junk`).

- Who: everybody (P1 to P20), page, save audit and scan alike. Nothing finds the wrong ID later.
- Steps: field with `@UVALIDATE={"type":"pooled","blockSave":"hard"}`. Type `WKFT9ERJ0X, M81E4KSTDM`.
  The second ID has a wrong check character (a one-ID field refuses it).
- Expected: the second ID is marked, the save is held. `action_tag_validation_examples.md` "The 2x rule" (after
  Level 8) says that lengths under 2x the minimum keep members apart. The comment at `js/engine.js:11669`
  says a false "all verified" needs a corrupted ID that itself carries a valid check character.
- Actual: "2 IDs read, all verified": `WKFT9ERJ` and `0XM81E4KSTDM`. The save goes through, the audit logs nothing.
  Live, as administrator and as respondent (record 2: the audit logged two other fields and not this one).
  Leftover text can also join an ID: `FC1-0589C ZZ` reads as "1 ID read, all verified", `FC10589CZZ`.
- How often, one wrong character in one ID of the box, default lengths 8 to 14:

  | Box | Wrong box passes | Of these, same number of IDs, so `expectedIds` does not help |
  | --- | --- | --- |
  | 2 IDs of 10 characters | 93 of 30,000 (0.31 %) | 93 |
  | 12 IDs of 10 | 31 of 4,000 (0.78 %) | 26 |
  | 12 IDs of 8 | 45 of 4,000 (1.13 %) | 0 |
  | 2 IDs of 12 | 94 of 30,000 (0.31 %) | 94 |

  A one-ID field misses 0 of 100,000. With `"idLengths":[8,10]` the rate was 0.
  The reverse also happens: 2 of 400 correct boxes of 12 IDs of 12 characters were miscounted.
- Cause: commas, spaces and line breaks are removed before the box is cut into IDs (`js/engine.js:11660` `clean`,
  `php/CheckCharacter.php:2545` `validatePooledField`), so the end of one ID can join the next one.
- Test: `rights_validate_findings.py`, `pooled-split`.
- Fix: where the person typed a separator, let no ID run across it (the module itself puts `, ` there for Enter and for
  the scanner). Until then, tell designers in Level 8 to always set `idLengths`, and show a warning on a pooled rule without it.

### VALIDATE-2 [Medium] [PROVEN] The same tag on two forms: saving the form that holds the condition does not re-check the ID on the other form

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: `auditPhase()` re-checks the fields of a rule that are on other forms. Same lines as CHOICES-4 on `fix/choices-findings`, so the two branches merge clean there.

- Who: everybody who saves that form. Same cause as the @UVWINDOW session's finding; here it hides a wrong ID.
- Steps: `kind` and `a` on form 1, `b` on form 2; `a` and `b` both carry `@UVALIDATE={"when":"[kind]='1'"}`.
  Save form 2 with a bad ID in `b` while `kind` is 2. Then set `kind` to 1 and save form 1.
- Expected: the audit logs `b`. A rule on another form that reads a saved field is re-checked
  (EVENT-INSTANCE-REFERENCES.md:91 "Relevant saves re-evaluate dependent host contexts"; `UniversalValidator.php:609-622`).
- Actual: no log line. Add `"note":"x"` to one of the tags, and the same save logs `b: check-character`.
  The Validation scan finds it in both cases.
- Cause: identical tags become one rule; `UniversalValidator.php:627-629` skips the whole rule when one of its fields is on the saved form.
- Live: record 1, `m_kind` set to 1 on form T Main; the module log has lines for `ro` and `cls`, none for `b_id`, which the page marks as wrong.
- Test: `same-tag-two-forms`.
- Fix: in that loop, treat each field of the rule by itself: audit the fields that are not on the saved form as dependants.

### VALIDATE-3 [Medium] [PROVEN] A tag followed by a comma, semicolon, bracket or HTML tag is ignored without a word

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: punctuation beside a tag ends its name, for every tag; a value without `=` is a configuration error. A tag name in quotes is still text.

- Who: designers (P1, P3, P4); all people then enter unchecked IDs.
- Steps: annotation `@UVALIDATE, @READONLY`, `@UVALIDATE;`, `(@UVALIDATE)`, `<b>@UVALIDATE</b>` or `'@UVALIDATE'`. Type a bad ID. Save. Run the scan.
- Expected: a rule, or a visible configuration error. `action_tag_validation_examples.md:128-130`: "A malformed tag is always
  visible... The module never fails silently."
- Actual: no check, no message, no log line, no line in the scan's rule problems.
- Cause: `php/AnnotationRules.php:319-321`: the tag counts only when "=", white space or the end follows. All 13 tags share this code.
- Test: `tag-punctuation` (4 checks).
- Fix: when the tag name is followed by a character that cannot be part of a tag name, read it as the bare tag, or show an error that names the character.

### VALIDATE-4 [Medium] [PROVEN] The first click on Save does nothing when the check message appears or grows at that moment

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: the press counts when the button moved away and the pointer did not (`js/engine.js`, every tag and every button, link, label, radio and checkbox). Seen with real clicks in the app's browser, where one press gave one save and a bad ID was held.

- Who: everybody who types in an ID field and then clicks a Save button under it: staff on the bottom buttons, respondents on Next or Submit. Good IDs too.
- Steps: type `FC1-0589C` in the box, then at once click "Save & Exit Form". Or type `FC1-05` in a field with a pattern, wait 2 seconds, click Save.
- Expected: the click saves, or the dialog says why not. The brief asks for no layout jump; USER_GUIDE "Advisory / Compulsory" says a held save shows a dialog.
- Actual (Chromium, real mouse events, every try): 0 saves, 0 dialogs. The box loses focus on mouse-down, the message appears
  and pushes the button down (17 px for the `FC1-05` case, where the text goes from one to two lines), so mouse-up falls beside it and the browser makes no click.
- Live, with a good ID: "Save & Exit Form" moved from 560 to 618 px, the survey's "Submit" from 616 to 656 px. Both clicks landed beside the button, and neither a save nor a dialog followed.
- Cause: `js/engine.js` `QRIDSingleInit` `attach`, the `blur` listener runs `check(true)` at once (same in `QRIDPooledInit`).
- Test: by hand with `tests/rights_validate_serve.py`, page `small`, or any REDCap form with the tag on its last field (needs a real browser).
- Fix: when focus leaves because of a press on a button, show the new message after the mouse is up, or keep one line of room under the box.

### VALIDATE-5 [Low] [PROVEN] "FORMAT error at character N" names a correct character when the pattern has a part of variable length

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: every reading of a pattern with parts of variable length is followed.

- Who: everybody, on patterns such as `[A-Z]{2,3}T[0-9]{4}`.
- Steps: type `ABT12X4`. Or type the valid ID `ABT1234` and pause after `ABT12`.
- Expected: character 6 is wrong in the first; "format OK so far" in the second (USER_GUIDE.md:787).
- Actual: "FORMAT error at character 4: expected "T", got 1" in both. The person sees a red error while typing a correct ID; it turns green at the last digit.
  Random patterns: 3 of 208 position messages pointed at a correct character.
- Cause: `js/engine.js:6043` `walkPattern` takes as many characters as it can for each part and never goes back.
- Test: `guidance-position`; more with `python tests/rights_validate_guidance.py`.
- Fix: keep a set of possible positions per part, or give no position when a part of variable length is followed by a character that the part also accepts.

### VALIDATE-6 [Low] [PROVEN] Valid patterns with only escapes in a class, or ending in `\$`, are refused with a wrong reason

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: both patterns are accepted.

- Who: designers. The field is then not checked.
- Steps: `"pattern":"[\\d\\s]{3}"`, `"[\\w]{3}"`, `"[^\\w]"`, `"[\\.\\-]"`, or `"A[0-9]\\$"`.
- Expected: accepted; the list of refused patterns in the documents does not hold them.
- Actual: 'contains an empty character class ("[]" or "[^]")', and "does not compile as a regex" for the last.
- Cause: the check removes every escape before it looks for `[]` (`php/CheckCharacter.php:1853-1863`, `js/engine.js:1505-1511`);
  the closing `$` is cut off even when it is escaped (`php/CheckCharacter.php:1909-1916` and its twin in `js/engine.js`).
- Test: `pattern-refused` (3 checks).
- Fix: replace each escape by a letter instead of nothing; cut `$` only when an even number of backslashes stands before it.

### VALIDATE-7 [Low] [PROVEN] Survey respondents see the staff wording

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: respondents get the sentences of `php/messages/catalog.json` for a survey.

- Who: P16.
- Steps: survey with `"pattern":"FC[0-9]-[0-9]{4}[A-Z]"`; type `FCA`, `FC1-05`, `FC1-0589D`.
- Expected: USER_GUIDE.md:906-907: a plain message ("this does not match the expected format") without the technical detail.
- Actual: "FORMAT error at character 3: expected digit, got A. (The check character is only tested once the format is right.)", and the staff
  text in the other cases and in the pooled box. The words of the guide are not in `js/engine.js` at all.
- Test: `survey-words`.
- Fix: give `QRIDSingleInit` and `QRIDPooledInit` a survey text, or correct the guide.

### VALIDATE-8 [Low] [PROVEN] A condition on another form turns the hard block off, and the page does not say so

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: the message names the field, says when it was read and that the save is not held. Not shown to respondents.

- Who: everybody on such a form.
- Steps: `@UVALIDATE={"when":"[kind]='1'","blockSave":"hard"}`, `kind` on another form with value 1. Type a bad ID and save.
- Expected: advisory, as documented, and the rule "names the fields it was read from, so you can reload" (`action_tag_validation_examples.md:6415-6421`).
- Actual: the normal check message, no field name, then the save goes through with no dialog. When another field holds the save, the dialog lists that field only. @UVASSERT shows the sentence, @UVALIDATE does not.
- Cause: `QRIDSingleInit` and `QRIDPooledInit` never read `snapshotFields` (other modes do: `js/engine.js:6386, 6631, 7781, 8426`).
- Test: `far-when-words`.
- Fix: add the same sentence in the two modes.

### VALIDATE-9 [Low] [PROVEN] `"algorithm":""` is an error on the page and a Mod 37,36 check on the server

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: refused, in the tag and in an `alternates` entry.

- Who: designers; then everybody on that field.
- Expected: the page and the server agree; a malformed value is a configuration error.
- Actual: the page shows `Unknown algorithm ""` and never checks or holds; the save audit judges with Mod 37,36, and the scan lists no rule problem.
- Cause: `UniversalValidator.php:1096` (and the same line in `CheckCharacter::ruleConfig`) reads "" as "not given".
- Test: `algorithm-empty`. Fix: refuse "" in `AnnotationRules` as for other keys.

### VALIDATE-10 [Low] [PROVEN] `null` and doubled keys inside an `alternates` entry are accepted

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: both are refused, in the tag and in the Configure dialog. A setting written twice in any object inside a tag's JSON is refused for every tag.

- Who: designers.
- Steps: an entry with `"algorithm":null`, `"label":null`, `"source":null` or `"strip":null`; an entry with `"algorithm":"none","algorithm":"iso7064_mod37_36"`.
- Expected: refused "on every tag" (`action_tag_validation_examples.md:120-125`).
- Actual: accepted; null means the default, and the last double wins.
- Cause: `php/AnnotationRules.php:3245` `normalizeAlternates` checks neither. Test: `alternates-null`. Fix: run the two checks on each entry.

### VALIDATE-11 [Low] [PROVEN] The guard against slow patterns is passed by putting the pattern in a plain group

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: a group is judged as part of the level around it, and every other group and lookaround by itself.

- Who: everybody on that field, after a designer wrote such a pattern.
- Steps: `[A-Z]+[A-Z]{2,9}[A-Z]+[A-Z]{2,9}[A-Z]+-` is refused as slow. `(?:[A-Z]+[A-Z]{2,9}[A-Z]+[A-Z]{2,9}[A-Z]+)-` means the same and is accepted.
- Actual: one check of 511 letters takes 3.2 s in Node and 0.9 s in the test browser (the page does it on each pause in typing); 128 letters take 65 ms. IDs up to 64 characters take 4 ms.
- Cause: the overlap count in `QRID_riskyPattern` (`js/engine.js:1165` on) and its PHP twin (`php/CheckCharacter.php:339` on) looks at the parts of one level only.
- Test: `slow-group`. Fix: treat a group without a quantifier as part of the level around it.

### VALIDATE-12 [Low] [PROVEN] `@CHARLIMIT` is not read when the annotation holds two apostrophes

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: a mark after a letter or a digit opens no quote.

- Who: everybody who scans into that field.
- Steps: annotation `Patient's ID @CHARLIMIT=6 isn't long @UVALIDATE`.
- Expected: limit 6, as without the note; the scanner refuses a longer code (`action_tag_validation_examples.md`, `scan`).
- Actual: no limit in the page configuration. REDCap itself does read it and shows "6 characters remaining" under the box.
- Cause: `php/CodeScanner.php:438-452` takes the text between two apostrophes as a quoted value.
- Test: `charlimit-apostrophe`. Fix: an apostrophe opens a value only after "=", a bracket or a comma.

### VALIDATE-13 [Low] [PROVEN] A pattern over 512 characters is refused for "catastrophic backtracking"

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: own message with the length.

- Who: designers. Steps: 90 fixed codes joined with `|` (539 characters).
- Expected: the message names the length. Actual: "looks catastrophically backtracking (nested quantifiers...)". The table of limits in the documents does not list this one.
- Cause: `php/CheckCharacter.php:339`, `js/engine.js:1165`. Test: `pattern-long`. Fix: a message of its own, and the limit in the table of limits.

### VALIDATE-14 [Low] [SUSPECTED] A screen reader can read the old message for an emptied box

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: the text is removed with the box.

- Who: people who use a screen reader.
- Steps: type `FC1-0589C` ("ID verified") or `FC1-0589D` ("check character does not match"), wait, delete it.
- Actual: the message is hidden (`display:none`) but keeps its text, and `aria-describedby` still names it. By the W3C name rules a hidden element named this way is still read.
- Cause: `js/engine.js` `check`, the empty branch sets `display` only; other modes also empty the text. The page state is proven; it was not tried with a screen reader.
- Fix: `msg.innerHTML = ""` in the same branch, here and in the pooled mode.

### VALIDATE-15 [Low] [PROVEN] Pooled chips differ from the guide, and a large rack pushes the form away

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: more than 24 chips scroll in a box 170 px high, the ones to check stand above it. 101 IDs: the box is 170 px, its content 885 px. The guide names the colours as shown.

- Who: everybody. USER_GUIDE.md:807-812 shows a red cross for a failed check character, red for a duplicate and amber for leftover text.
- Actual: a bad ID shows a cross only when the rule has a pattern, else "? leftover text that is not an ID". A duplicate is amber, leftover text is red.
  100 IDs make a message 915 px high, 370 IDs 3,255 px, and everything under it moves.
- Fix: correct the table (add the grey chip for IDs without a check character), and give the chip list a maximum height with a scroll bar.

### VALIDATE-16 [Info] [PROVEN] Small wording points

**Fixed 2026-12-13** on branch `claude/test-tag-validate-6c9285`: wording and documents corrected. The missing note for a condition over two forms is CHOICES-3 on `fix/choices-findings`; it is not in this branch.

- "1 ID read, 1 IDs read but 2 expected". `"idLengths":[8.0]` is refused as "got 8".
- A value over 512 characters says "validation skipped", but the field is marked wrong and a hard block holds the save. The pooled "too long to scan" text has the same gap.
- A person without rights to the form in a mixed condition (`[kind]=[flag]`) gets no check and no note. This is documented; 2.6.2 lookups do say why.
- The documents call Luhn the weakest method, but `iso7064_letters1` misses 1.39 % of single wrong characters when digits and letters mix (0 equals Q, 1 equals R).
  `aba_mod10` also misses the swap of the last two digits at some lengths.
