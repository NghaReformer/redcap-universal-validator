# `@UVCHOICES`: findings on 2.6.2 (commit a3209a7), and their fixes

**All 15 are fixed on the branch `fix/choices-findings` (2026-12-13). Nothing is pushed, merged or released, and the live server still runs 2.6.2.** Each finding below describes 2.6.2; the line "Fixed" at its end says what the branch does. CHOICES-3, 4, 5, 7 and 10 were in code that all tags share, so other tags change with them.

The checks, with the block letter named in each finding:

- `tests/rights_choices_findings_php.php` (blocks A to F, I, M, N), no browser: 23 of 52 fail on 2.6.2, none on the branch;
- the block "findings of 2026-12-12" in `tests/choices_dom_js.cjs`, no browser: 17 fail on 2.6.2, none on the branch;
- `tests/rights_choices_steps_js.cjs` and `tests/rights_choices_memory_php.php`, counts instead of times;
- `browser/rights_choices_findings_js.cjs` (blocks G to L), Chromium 151 through Playwright: run on 2.6.2 only. On the branch blocks G, J and K and the 500 dropdowns were repeated by hand in the browser pane of the desktop app.

"Real Chromium" means a form drawn like REDCap 17 on this computer, not the live server. Seen live on 2.6.2 (chpr-redcap.org, REDCap 17.0.6, pid 172, 2026-12-13, as an administrator) are CHOICES-5, 6, 11 and 14. No fix has run on a live server.
Times were taken on a busy computer and only show the order of size. Counts, bytes and memory do not depend on that.

### CHOICES-1 [High] [PROVEN] Large filtered lists cost memory and time on every form and every save of the project, up to a page that dies

- **Who:** everybody (P1 to P20), also on forms that have no filtered field.
- **Steps:** a project with 20 dropdowns on `t_main`, each with 5,000 choices and 200 `@UVCHOICES` branches. Open `t_other`, which has none of them. PHP limit 512 MB.
- **Expected:** README.md:1175-1178: "A list holds up to 10,000 codes, so the field's own list is the limit in practice". A form without a filtered field should cost next to nothing.
- **Actual:** `Allowed memory size of 536870912 bytes exhausted`: the page dies on both forms. Memory grows by about 27 MB a field: 1 field 43 MB, 5 fields 150 MB, 10 fields 283 MB. 100 fields needed 2,682 MB. One such field makes the page and each save of any form about a third of a second slower (364 ms and 328 ms, busy computer). With small lists it stays mild: 500 fields with 20 choices and 2 branches, about 0.4 s a page.
- **Cause:** the full code list of the field is copied into every branch and compared there, so the work is fields x branches x choices. `UniversalValidator.php:12206-12250` (`annotateChoicesDictionary`, with `array_diff` per branch and `choicesAll` put on each), `php/AnnotationRules.php:4842` (`groupMulti` turns each copy into JSON), `UniversalValidator.php:8388` (`hoistChoicesAll` takes the copies out again). All tags of the project are read for each page and each save.
- **Test:** `tests/rights_choices_memory_php.php` (2 of 12 fail).
- **Fix:** keep one list per field, not per branch: check the codes against a set built once (`array_flip`), put `choicesAll` on the rule after grouping, and leave it out of the grouping key. Read the tags of other forms only when a rule there reads the saved form.
- **Fixed on `fix/choices-findings`:** The tags of a field share one code list, and codes are looked up in a set. The project above opens with 30 MB (limit 512 MB); one such field takes 11 MB. All tags of the project are still read for each page and save.

### CHOICES-2 [Medium] [PROVEN] One parent change takes over a second when 500 filtered dropdowns share the parent

- **Who:** everybody on the page.
- **Steps:** 500 dropdowns with 20 choices and 2 branches, all reading one parent. Change the parent.
- **Expected:** 50 ms for one change on a 500-field form (brief, section 5).
- **Actual:** 1,240 ms (busy computer; 1,046 to 1,760 ms in four separate runs). 50 fields 16 ms, 100 fields 44 ms, 200 fields 160 ms, 500 fields 1,240 ms: ten times the fields cost about 80 times the time. 500 radio fields take 41 ms, and 500 dropdowns with a parent each take 3 ms. The step count shows why: 500 fields make 500 lookups of the parent by name, each right after options were moved, so each one walks the whole page again.
- **Cause:** `js/engine.js:4509` (`findValueEl`, 5.4 of about 6 seconds in the profile of four changes) is called for each field through `QRID_activeVariants` (5772), and `renderSelect` (10195) moves options between two calls. The browser forgets its name index after each move.
- **Test:** `tests/rights_choices_steps_js.cjs` (fails: 500 repeated lookups), and block H (125 fields 61 ms, 500 fields 1,184 ms).
- **Fix:** read the parent once per change and hand the value to all fields, or work out all verdicts first and move the options afterwards.
- **Fixed on `fix/choices-findings`:** During one change each field is looked up by name once and kept. 500 dropdowns make 1 lookup of the parent. In the browser pane, same page and computer: 881 to 1,000 ms on 2.6.2, 95 to 185 ms on the branch. Moving the 10,000 options in and out takes about 85 ms of that in the browser itself, so the 50 ms of the brief are not met with 500 dropdowns that all change at once.

### CHOICES-3 [Medium] [PROVEN] The filter is off without a word for a person without rights to the parent's form

- **Who:** P2, P8 (role that bars the form), P11 (no access, 128), P12 (0, 136, unknown level 4, no entry, empty list), P13 (identifiers removed, form barred), P15 (removed, rights or person not readable), P18 (person 2 without the form), P20 (e-mail name without the form).
- **Steps:** `bed` on `t_main` has `{"when":"[s_code]=[code_here]","show":["1"],"blockSave":"hard"}`, `s_code` is on `t_secret`. Open `t_main` as a person with level 128 on `t_secret`.
- **Expected:** README.md:1189-1191: "the field shows all its choices, and a staff form says the rule is not being checked".
- **Actual:** all choices show and nothing is said. The person picks a hidden choice, the hard rule lets it through, and only the log knows (`hidden-choice`). The page gets `"deferred":true` and no `deferredWhy`.
- **Cause:** `UniversalValidator.php:9425-9428` and 9550-9556: a condition that lost its live side (`$frozen`, `$selectorFrozen`) sets `deferred` but writes no reason; only a blocked one calls `$noteFor`. `js/engine.js:5848` then returns no notice because the reason is empty.
- **Test:** block A. Also seen in Chromium.
- **Fix:** write a reason for a frozen selector too, with `deferredChecked`, in words for a clerk: "Some choices may not fit. This is checked after you save."
- **Fixed on `fix/choices-findings`:** The field says that the rule is not being checked there because it reads an answer on a form the person may not open, and that it is checked after the save. Same for every tag with a condition.

### CHOICES-4 [Medium] [PROVEN] Saving the parent does not re-check the same tag on another form

- **Who:** everybody who saves a form. A write that names no form is audited in full.
- **Steps:** put exactly the same tag, `{"when":"[country]='1'","show":["1"]}`, on `a_main` (form `t_main`) and `a_other` (form `t_other`). The record holds `a_other=2`. Change `country` to 1 and save `t_main`.
- **Expected:** the log lists `a_other=2` as `hidden-choice`, as it does when the two tags differ in any key.
- **Actual:** nothing is logged. With another `message` on the second tag the finding is logged. A validation scan does find it.
- **Cause:** `UniversalValidator.php:625-629`: identical tags are one rule, and a rule with one field on the saved form is skipped as "already audited by the normal scope", although its other fields were not.
- **Test:** block D. Shared code; first reported by the `@UVWINDOW` session, proven here for `@UVCHOICES` on its own.
- **Fix:** skip the fields that are on the saved form, not the whole rule.
- **Fixed on `fix/choices-findings`:** The fields on the saved form are audited with the save, the fields on other forms as dependants of it. Same for every tag. An `@UVREQUIRED` field on a form nobody has opened yet is then logged as blank, as it already was when the two tags differ.

### CHOICES-5 [Medium] [PROVEN] A condition with a code the parent does not have is accepted, and the filter never works

- **Who:** everybody; the designer is told nothing.
- **Steps:** `{"when":"[country]='Cameroon'","show":["101"],"blockSave":"hard"}` where `country` has the codes 1 and 2. The same with `[country]='9'`.
- **Expected:** a set-up message. The same slip in `show` or `hide` gets one (action_tag_validation_examples.md:1680-1681: "an unknown code is a configuration error naming the real codes"), and so does a checkbox code in a condition, `[pilot(7)]`.
- **Actual:** no message, no log entry. All choices show to everybody and nothing is held.
- **Cause:** `php/Logic.php:945` (`checkRefs`) checks codes for checkbox references only.
- **Test:** block C.
- **Fix:** where a condition compares a radio, dropdown, yes/no or true/false field by `=` with a fixed text that is no code of it and no Missing Data Code, show the designer a warning that names the codes. It should not be an error, because an old code can still be in saved records.
- **Fixed on `fix/choices-findings`:** A person with design rights sees a warning under the field, with the codes. The rule stays on, since an old code can still be in saved records. At most 5 warnings a field, the rest are counted. Nobody else sees it.

### CHOICES-6 [Medium] [PROVEN, also live] After the Back button a filtered dropdown is blank, and the next save clears the saved answer

- **Who:** everybody who edits a record.
- **Steps:** saved `country=1`, `site=101`. Choose country 2 and site 201, leave the page without saving, press Back, press Save.
- **Expected:** README.md:1201: "Silently erasing an entered value is the one thing this mode refuses to do". Without the rule, and for a radio field, the browser brings 2 and 201 back.
- **Actual:** the page shows country 2 and no site. Save sends an empty `site`, without a message, also with `blockSave` `hard`. The saved 101 is gone.
- **Limits:** it happens only when the parent and the field were both changed in that visit. Seven other cases (nothing changed, another field typed, a site of the same country, a new record, a stale site) come back right. With `autocomplete="off"` on the form the saved 1 and 101 come back. REDCap 17.0.6 does not write it. Live, with saved country 1, region 101, site s01 and then 2, 201, s04: after Back the form holds country 2, a blank region and a blank site, and a save would send the blanks. The record home page adds a history entry, so it takes Back twice.
- **Cause:** `js/engine.js:10195` (`renderSelect`): the options of the other country are out of the select when the browser puts the old answer back.
- **Test:** block G. Run in three separate browsers.
- **Fix:** keep the chosen code in memory of the page (for example `history.state`), or on `pageshow` after a Back compare the restored value and put it back or say that it was lost.
- **Fixed on `fix/choices-findings`:** After Back, and on a reload, every choice stays in the dropdown until the browser has put the answers back, then the filter runs. In the browser pane: 2.6.2 comes back with country 2 and no site and sends a blank; the branch comes back with 2 and 201 and sends 201. The box of an autocomplete dropdown is brought in line with the restored answer; REDCap leaves it blank or on the saved label, also without the module.

### CHOICES-7 [Low] [PROVEN] The page says "not checked after saving either", but it is

- **Who:** a person without rights to the form a cascade reads in another event (P11, P12).
- **Steps:** event references on; `{"when":"[baseline_arm_1][s_code]=[code_here]","show":["1"]}` and a second branch on `country`. Open the visit with level 128 on `t_secret`.
- **Expected:** "It is checked after the record is saved", as the same rule without a second branch says.
- **Actual:** "Extended validation unavailable: unresolved branch selector. It is not checked after saving either; the study team needs to correct the rule." The save does log `ward=3`. The study team is sent to correct a rule that is right.
- **Cause:** `php/TemporalIntegration.php:124` returns only the problem `unresolved branch selector`, so `php/TemporalRules.php:521` does not set `deferredChecked`.
- **Test:** block B.
- **Fix:** pass the reason of the branches up; when all of them are `unauthorized`, set `deferredChecked`. Also replace "unauthorized" and "branch selector" by plain words.
- **Fixed on `fix/choices-findings`:** When all that keeps the choices from being worked out is a form the person may not open, the page says the rule is checked after the save. "unauthorized" is now "it reads an answer on a form you may not open."

### CHOICES-8 [Low] [PROVEN] A ticked box that is a Missing Data Code is flagged and holds the save

- **Who:** everybody.
- **Steps:** project Missing Data Code 9; a checkbox field has the code 9; `{"when":"[country]='1'","show":["1"],"blockSave":"hard"}`; box 9 is ticked.
- **Expected:** README.md:1205-1206 and action_tag_validation_examples.md:1718: "Nor is a project Missing Data Code that is also one of the field's codes: the page and the server both leave such a field alone".
- **Actual:** the message shows, the save is held, and the audit logs `9` as `hidden-choice`. A dropdown and a radio field with the same code are left alone.
- **Cause:** `js/engine.js:10319` (`staleCodes`) uses `judged()` for one value only, not for boxes; `UniversalValidator.php:1163-1166` tests a checkbox's list of boxes as one value.
- **Test:** block I (page), `matrix.csv` (audit).
- **Fix:** leave such a box out in both places, or say in the documents that checkboxes are not covered.
- **Fixed on `fix/choices-findings`:** A ticked box with a Missing Data Code is left alone on the page, in the audit and in the scan. The other boxes of the field are judged as before.

### CHOICES-9 [Low] [PROVEN] An unquoted code `1.10` becomes the code `1.1`

- **Who:** the designer, then everybody.
- **Steps:** a field with the codes 1.1, 1.10 and 2, and `"show":[1.10]`.
- **Expected:** 1.10 is offered, or a set-up message.
- **Actual:** 1.1 is offered and 1.10 is hidden, without a message.
- **Cause:** `php/AnnotationRules.php:837-841`: the JSON number 1.10 is already 1.1 there.
- **Test:** block E.
- **Fix:** refuse a number with a decimal point in `show` and `hide`: "write the code in quotes".
- **Fixed on `fix/choices-findings`:** A number without quotes means the field's code of that size. With both 1.1 and 1.10 on the field it is refused: "write the code in quotes".

### CHOICES-10 [Low] [PROVEN] The page source pairs the answer with the question about a form the person may not open

- **Who:** P2, P8, P11, P12, P13, P15, P18, P20 without rights to `t_secret`.
- **Steps:** `{"when":"[s_status]='1'","show":["1"]}`; open the form and read the page source, or pick a hidden choice and read the message.
- **Expected:** README.md:1185: "reaches the page as its answer only, true or false".
- **Actual:** the source holds `"when":"[s_status]='1'"` beside `"whenAst":["const",true]`, and the message says "no longer available while: [s_status]='1'". The person reads that the status is 1. The offered choices give the same away to somebody who knows the rule, so this adds little to what the filter shows anyway.
- **Cause:** `foldRuleConditions` (`UniversalValidator.php:9189`) leaves the text of a settled condition on staff forms; a survey page gets `(condition)`.
- **Test:** block F. The `@UVWINDOW` session saw the same for its tag.
- **Also:** a rule that is deferred still sends the fixed half of its condition. With `[s_code]='A' or [s_code]=[code_here]` the page holds `["const",true]` when the saved code is A, although the rule does nothing there. A survey page is the same for every saved value, and so is a staff page when the condition has only live comparisons (6 shapes tried).
- **Fix:** send `(condition)` to staff without rights too, and one constant for a deferred condition, as a survey gets.
- **Fixed on `fix/choices-findings`:** The page of a person who may not open the form gets "(an answer on a form you may not open)" in place of the condition, and a rule that is off for that person sends the same page whatever the saved answer is. The offered choices still follow from the saved answer, so what the filter itself shows stays readable.

### CHOICES-11 [Low] [PROVEN] The message tells people to do what they cannot do, and does not name the choice

- **Who:** clerks.
- **Steps and actual:** one text serves all cases: "The selected choice is no longer available while: [country]='1' — pick one of the choices shown (the current answer is kept until you do)."
  - **Checkbox:** several boxes ticked, one not offered. The text does not say which, and "pick one" is wrong: the person must untick it.
  - **Read-only or locked field:** it says "pick", but nothing can be picked. Beside `@UVWRITEONCE` the field shows "It cannot be changed here" and "pick one of the choices shown" under each other.
  - **Condition in the message:** `[country]='1'` is for the designer. A clerk knows "Country" and "Cameroon".
- **Cause:** `js/engine.js:10393-10397`.
- **Test:** block L.
- **Fix:** name the choice by its label; "Untick it" for boxes; for a field that cannot be changed say "Ask the study team"; use the label of the parent.
- **Fixed on `fix/choices-findings`:** The message names the choice by its label, gives the parent's label and answer for a condition such as `[country]='1'`, says "untick" for boxes, and "tell the study team" where the field is locked or read-only. A longer condition is still given as written.

### CHOICES-12 [Low] [PROVEN] Keyboard: the focus is lost when a hidden box is unticked

- **Who:** keyboard and screen-reader users.
- **Steps:** go to the ticked box that is no longer offered and press Space.
- **Actual:** its row goes away and the focus falls on the page (`BODY`). The next Tab goes on to the next field.
- **Cause:** `js/engine.js:10281` (`renderOptions`) hides the row that has the focus.
- **Test:** block J.
- **Fix:** move the focus to the next shown box of the field, or hide the row when the focus leaves it.
- **Fixed on `fix/choices-findings`:** The focus moves to the next choice shown of the field. It went from box 2 to box 4 in the browser pane.

### CHOICES-13 [Low] [PROVEN] On a phone a long condition makes the page wider than the screen

- **Steps:** 375 px wide, a message that holds a condition over a field with a name of 50 letters.
- **Actual:** the page is 409 px wide, 726 px with a word of 100 letters. Short conditions fit (375 px).
- **Cause:** `js/engine.js:9891` (`styleMsg`) sets no `overflow-wrap`.
- **Test:** block K.
- **Fix:** add `overflow-wrap:anywhere`.
- **Fixed on `fix/choices-findings`:** Long words break. In the browser pane, 375 px wide, the page fits on the branch and was wider than the screen on 2.6.2.

### CHOICES-14 [Low] [PROVEN, also live] The check "nothing left to pick" does not know `@SHOWCHOICE`

- A rule that shows only codes `@SHOWCHOICE` takes away is accepted; the same with `@HIDECHOICE` is refused (action_tag_validation_examples.md:1682-1684).
- **Cause:** `UniversalValidator.php:12271` (`hideChoiceCodes`) reads `@HIDECHOICE` only.
- Live: REDCap 17.0.6 has `@SHOWCHOICE`. A radio field with `@SHOWCHOICE='1,2'` and a rule that shows 3 and 4 offers nothing at all once the condition is true, without a message.
- **Fixed on `fix/choices-findings`:** `@SHOWCHOICE` is read as `@HIDECHOICE` is.

### CHOICES-15 [Info] Small things

- A trailing comma or a missing brace gives "JSON does not parse ... use double quotes", although the quotes are right.
- The error about `@IF` is printed twice.
- The grey of a kept hidden dropdown choice (`#8a8a8a` on white) has a contrast of about 3.45 to 1; 4.5 to 1 is the usual minimum.
- "Validation FAILED for: Label of site. Save anyway?" does not say what is wrong. The text is shared by all tags.
- **Fixed on `fix/choices-findings`:** The hint names commas and braces, the same error is given once a field, and the grey is `#6b6b6b` (5.3 to 1). "Save anyway?" is unchanged: the message stands under the field, and the text is shared by all tags.
