# `@UVCONFIRM`: findings on version 2.6.2 (commit a3209a7), 2026-12-12

Test files are in the worktree `test-tag-confirm-0ec93b`, folder `tests/`. "Guide" is
`docs/action_tag_validation_examples.md`. "Engine" is `js/engine.js`. Every PROVEN finding was seen
twice, the second time in a fresh browser and a fresh run of the whole suite.

## State on branch `fix/confirm-findings` (2026-12-20, on v2.9.0)

| Finding | State |
|---|---|
| CONFIRM-1 High | Fixed. Paste into the second stays allowed while the first is blank; the first must then be typed. Test: `confirm_dom_js.cjs` section 35, `rights_confirm_dom.cjs`. |
| CONFIRM-2 High | Fixed on the page: what autofill writes into a box that must be typed is taken out again. Proven on the DOM stub only; the full-Chromium run (`rights_confirm_autofill.py`) was not run again, as free memory stayed under 4 GB. |
| CONFIRM-3 Medium | Fixed by the shared fix of `@UVALIDATE` (c6194d1). Live on 2.6.2 the click from the second box reached the button. |
| CONFIRM-4 Medium | Fixed: the server tells a read-only or locked form to the page, and a page with both boxes disabled shows the saved values. Seen live on 2.6.2 for read-only rights and for a locked record. |
| CONFIRM-5 Medium | Fixed: change and blur while the window is not in front are not a leave. |
| CONFIRM-6 Medium | Not changeable without changing the box's type; the guide now says the limit and points to `@PASSWORDMASK`. |
| CONFIRM-7 Medium | Fixed by the `@UVALIDATE` branch. |
| CONFIRM-8 Low | Fixed: a sentence about a character that cannot be seen. |
| CONFIRM-9 Low | Fixed: fields worked out from the second entry (`confirmEchoSecond`) and grey texts that pipe the first (`confirmHint`). |
| CONFIRM-10 Low | Survey wording fixed. Translating the built-in sentences is open: no tag has it; the user decides. |
| CONFIRM-11 Low | Fixed: "Copy is turned off until the two entries match." |
| CONFIRM-12 Low | Fixed, all four points. |
| CONFIRM-13 Low | Fixed by the `@UVALIDATE` branch. |
| CONFIRM-14 Low | Fixed: one search of the page for all hidden entries; the dictionary is read once per project. Server: 1,000 pairs 1.3 s to 0.27 s. |
| CONFIRM-15 Info | No change. |
| CONFIRM-16 Low (new, live) | Fixed: a dropdown choice that pipes the hidden first entry shows dots until the pair matches. |

### CONFIRM-1 [High] [PROVEN] Pasting the same text into both boxes confirms the pair, when the second box is filled first

- Who: everybody who can type in the form (P1 to P9, P14 to P16, P18).
- Steps: copy 677123456 from any window. Leave "Phone number" empty. Paste into "Phone number again".
  Paste into "Phone number". Leave the box. Also works after the first entry was emptied.
- Expected: the guide, line 6011, says the value "can be checked by typing it twice". Line 6071 says
  paste is refused in the second field "while the first entry holds a value". The guide does not warn
  that an empty first entry opens the door.
- Actual: both pastes go in. The page says "✓ The two entries match." and the save goes through. The
  server sees an equal pair and logs nothing, so nobody can find it later.
- Cause: `refuse()` gives up when the first entry is blank (`!holds(readFirst())`, engine 9556 to
  9561), and the first box has no paste listener (engine 9590 to 9594).
- Failing tests: `rights_confirm_browser.py`, case `both_pasted`, 3 checks; `rights_confirm_dom.cjs`.
- Fix: remember that the second entry came in by paste while the first was blank, and do not accept
  the match until keys were pressed in the second box. The smaller change: refuse paste in the second
  box at all times, with the same note.

### CONFIRM-2 [High] [PROVEN in Chromium 145] One pick from the browser's saved profile fills both e-mail boxes and confirms them

- Who: survey respondents on their own phone or computer first of all (P16); also clerks whose
  browser holds a profile (P5 to P9).
- Steps: a form with Name, Email, "Email again" with `@UVCONFIRM=[email]`, street, city, postal code.
  Pick the saved profile once, from any of the boxes.
- Expected: guide, lines 6074 and 6075: "Autocomplete is turned off in both fields, so one pick from
  the browser's list cannot fill both".
- Actual: both boxes get a@example.org, the page says "✓ The two entries match." and the pair does not
  hold the save. `autocomplete="off"` is on both boxes; Chromium does not obey it for addresses. The
  phone pair was safe in the same run: Chromium filled the first phone box only.
- How it was proven: Chromium's own autofill, started through DevTools (`Autofill.trigger`), on a
  data entry form and on a survey page, started from three different boxes: 6 of 6 filled both. A
  pick by hand from the list was not done (it needs a browser profile with a saved address).
- Cause: the only guard is `autocomplete="off"`, engine 9482 and 9483. The fill arrives as `input` and
  `change` with no `beforeinput`, and the engine never looks at how a value came.
- Failing test: `rights_confirm_autofill.py`, 6 checks; `rights_confirm_browser.py`, case
  `browser_autofill_shape`.
- Fix: while the rule refuses paste, take an `input` event that no key press, composition or
  `beforeinput` came before as "not typed": empty the second entry and show the paste note. Correct
  the guide sentence until then.

### CONFIRM-3 [Medium] [PROVEN] A click is lost because the page moves under the mouse when an entry is left

- Who: everybody with a mouse or a finger (P1 to P9, P16).
- Steps: type the first entry, then click "Yes" on a question further down without pressing Tab. Or:
  type a matching second entry, then click Save.
- Expected: the click does what it was aimed at.
- Actual: leaving the first entry adds two lines and a button. The page moves down by 114 px between
  mouse down and mouse up, so "Yes" is not ticked. A match takes the lines away: the page moves up by
  74 px, "Yes" is not ticked and Save does nothing. The person sees no message.
- Cause: the verdict is drawn inside the `blur` that the mouse press causes (engine 9589 and 9593).
  The line and the mask note take room that was not there before.
- Failing test: `rights_confirm_browser.py`, case `layout_jump_click_lost`, 5 checks.
- Fix: draw the lines after the pointer is up (wait for `pointerup` while a pointer is down), or keep
  the room of both lines from the start.

### CONFIRM-4 [Medium] [PROVEN] On a form that cannot be changed, the saved value is hidden and the person is told to type

- Who: people with read-only rights (P11), everybody on a locked form (P14), and P19 in analysis mode.
- Steps: a record holds a first entry with no second one (every record saved before the tag was
  added), or two that differ. Open the form with read-only rights, or locked.
- Expected: the saved value can be read. Nobody is told to type where they cannot.
- Actual: the value is shown as dots. The line under the second box says "Type “Phone number” again
  here, from the source", or "type the second one again". A monitor who compares records with the
  source sees dots on every old record until they press Show, field by field.
- Cause: `judge()` (engine 9475) never asks whether the box can be edited. `formReadOnly` is sent only
  when a rule fills other fields (`UniversalValidator.php:8524` to 8529).
- Failing tests: `rights_confirm_browser.py`, case `read_only_viewer`, 4 checks; `rights_confirm_dom.cjs`.
- Fix: send `formReadOnly` also when a confirm rule is on the form. When it is set, or both boxes are
  disabled or read-only, never mask and say only "The two entries differ" or "Not confirmed".

### CONFIRM-5 [Medium] [PROVEN] A half-typed entry is judged when the person looks at another window

- Who: everybody who reads the source on the same screen (P1 to P9, P16): a PDF, a scan, a message.
- Steps: type half of the second entry, switch to the window with the source, come back. Do it three
  times.
- Expected: guide, line 6127: the entries are "never compared while a field is being typed in".
- Actual: each switch counts as leaving the field: "✗ The two entries differ. Check the source and
  type the second one again." After three looks the line adds "If they keep differing, check the
  source document: the first entry may be the wrong one.", which is false. A half-typed first entry
  turns into dots, so the person cannot see where they were.
- Cause: `blur` and `change` also fire when the window loses focus. The handlers (engine 9588 to 9593)
  do not look at `document.hasFocus()`. Chromium 145 fired both when another tab came to the front.
- Failing tests: `rights_confirm_browser.py`, case `look_at_the_source`, 2 checks; `rights_confirm_dom.cjs`.
- Fix: in these handlers do nothing while `document.hasFocus()` is false; the next real `blur`, or the
  save, judges the pair.

### CONFIRM-6 [Medium] [PROVEN] The hidden first entry is still there in clear for a screen reader

- Who: every person who uses a screen reader (P5, P16).
- Steps: type the first entry, leave it, read the accessibility tree of the page (what Chromium gives
  a screen reader).
- Expected: guide, line 6013: "The first entry is hidden while the second is typed, so the second
  comes from the source and not from the screen."
- Actual: the box is a text box whose value is the full number. The mask hides it from the eye only.
- Cause: the mask is the style `-webkit-text-security` (engine 9324).
- Failing test: `rights_confirm_browser.py`, case `screen_reader_tree`.
- Not run: a real screen reader (NVDA, TalkBack).
- Fix: the guide promises that the type of the field never changes, so the value cannot be taken out
  of the tree without `type="password"`. At least say so in the guide.

### CONFIRM-7 [Medium] [PROVEN] A `when` on another form turns the hold off, and nothing says so

- Who: everybody with a page, administrators too.
- Steps: `@UVCONFIRM={"of":"[sample]","when":"[field_of_another_form]='1'"}`, two entries that differ,
  Save.
- Expected: the general rule of the guide: a `when` on another instrument makes the rule advisory and
  it "names the fields it was read from". The `@UVCONFIRM` section and its table say `blockSave` is
  `"hard"` and name no exception.
- Actual: the save goes through. No line says that the hold is off, or which field was read.
- Cause: `QRID_buildVariants` sets `blockSave = "off"` (engine 5723 and 5724). `QRIDConfirmInit` has no
  snapshot note; the other modes have one (engine 6392, 6631, 7781, 8426).
- Failing tests: `rights_confirm_browser.py`, case `branches_and_cross_form`, 2 checks; `rights_confirm_dom.cjs`.
- Fix: show the same note here. Say it in the `@UVCONFIRM` section and table.

### CONFIRM-8 [Low] [PROVEN] "The two entries differ" when both look the same on the screen

- Who: everybody who mixes keyboards or whose first entry was pasted.
- Steps: `é` as one character and as `e` plus accent; a no-break space inside a number; the marks
  U+202A and U+202C that phones put round a copied number; a zero-width space.
- Expected: accepted, or a line that says what differs.
- Actual: "✗ The two entries differ. Check the source and type the second one again." The Show button
  does not help. Page and server agree with each other (400,000 random pairs, 0 differences).
- Cause: `lookupKey` uses no Unicode normal form (engine 3669, `php/Logic.php` 1857), by design.
- Failing test: `rights_confirm_browser.py`, case `look_alike`, 4 checks.
- Fix: keep the comparison. When the entries differ only in characters that cannot be seen or in the
  normal form, add "One of them holds a character that cannot be seen. Empty both boxes and type them."

### CONFIRM-9 [Low] [PROVEN] Other places still show an entry that is hidden

- Who: everybody (P1 to P9, P16).
- Steps and actual: (a) type the second entry first: it is hidden, but a calc field that reads it
  stays readable. (b) Another field has `@PLACEHOLDER='[phone]'`: the number stands in that box.
- Expected: guide, line 6145: what would show the first entry elsewhere "is hidden with it"; line
  6120: a second entry typed first "is hidden the same way".
- Cause: `maskB` is made without `echo` (engine 9439). `confirmEchoes` looks for `@DEFAULT`,
  `@SETVALUE` and `@PREFILL` but not `@PLACEHOLDER` (`UniversalValidator.php:6886`).
- Failing tests: `rights_confirm_browser.py`, cases `second_entry_echo` and `other_tags_beside`;
  `rights_confirm_dom.cjs`.
- Fix: work out the echoes of both entries; add `PLACEHOLDER` to the list.

### CONFIRM-10 [Low] [PROVEN] Survey respondents always read English, in words written for clerks

- Who: P16 in a survey that is not in English.
- Steps: a survey in French with `message` given in French. Type the first entry.
- Expected: text a respondent can follow.
- Actual: `message` replaces one line only. "Type “…” again here, from the source…", "Hidden, so that
  the next box is typed without looking at this one.", "Show", "Paste and suggested text are turned off
  here: type the value." and "✓ The two entries match." stay English, and no setting changes them. A
  respondent has no "source". The guide says this of the module's own words in general (line 7771).
- Cause: `QRID_CONFIRM_TEXT`, engine 9073, is fixed text.
- Failing test: `rights_confirm_browser.py`, case `survey`, 1 check.
- Fix: a project setting for these sentences, as `camera-scan-text` does for the scan dialog, and a
  wording for surveys without "from the source".

### CONFIRM-11 [Low] [PROVEN] Copying out of a box is refused without a word

- Who: everybody (P1 to P9, P16).
- Steps: type the first entry, select it, press Ctrl+C.
- Expected: a line that says why, as for paste.
- Actual: nothing happens and nothing is said. The old clipboard is then pasted elsewhere.
- Cause: `noCopy` (engine 9575) only stops the event.
- Failing tests: `rights_confirm_browser.py`, case `copy_refused_in_silence`; `rights_confirm_dom.cjs`.
- Fix: show "Copy is off until the two entries match."

### CONFIRM-12 [Low] [PROVEN] Small points on the page

1. A confirmed first entry that is emptied leaves "Type the first entry … too". The line does not say
   that the second can be emptied as well (case `emptied`).
2. Show is lower than 24 px on a phone page; WCAG 2.2, 2.5.8, asks for 24 (case `phone_screen`).
3. In a browser that cannot hide text itself, the row of dots stays 60 px off when a line appears
   above the box (case `old_browser`). `place()` follows only scroll, resize and the box's own events
   (engine 9263 and 9280).
4. `@UVREQUIRED` and `@UVCONFIRM` on one field: the alert lists the field twice (case
   `alert_names_a_field_once`). The list is shared by all modes.

### CONFIRM-13 [Low] [PROVEN] `@UVCONFIRM([phone])` and `@UVCONFIRM:[phone]` do nothing and say nothing

- Who: designers (P1, P3, P4).
- Expected: guide, line 129: "A malformed tag is always visible."
- Actual: no rule on the page and no error, so the designer believes the field is checked. The other
  wrong spellings tried (68 in all) gave a clear message. `@UVREQUIRED`, `@UVASSERT` and `@UVUNIQUE` do
  the same: the parser is shared.
- Fix: report a tag name that is followed by a character other than `=`, a space or the end.

### CONFIRM-14 [Low] [PROVEN by counting] The page work grows with the number of hidden entries

- Who: people who open old records of a form with very many confirmed fields.
- Steps: a form with many pairs where each first entry is saved and no second one is.
- Actual: each change of the page (a line, a label, a piped value) makes one search of the whole page
  per hidden entry: 100 searches for 100 entries, 1,000 for 1,000. One run of REDCap's
  `doBranching()` makes two per hidden entry and judges every pair again. Nothing grows when nothing
  is hidden, and a key press never searches the page. Clock time in a browser was not measured (the
  browser and bench slots were closed), so this says how it grows, not that it is slow.
- Server: 94 ms of processor time for 100 pairs on a 500-field form, 188 ms for 100 pairs on 2,000
  fields, 1.3 s for 1,000 pairs on 2,000 fields: `confirmEchoes` reads the whole dictionary once for
  each pair (`UniversalValidator.php:6886`). One query in every case.
- Cause: `QRID_confirmVeil` calls the `veil` of every hidden entry, and each `cover()` searches the
  page (engine 9148 and 9234).
- Test: `rights_confirm_growth.cjs`.
- Fix: search once for each page change and hand the list to all veils; read the dictionary once for
  all pairs of a form.

### CONFIRM-15 [Info] [PROVEN] What the server can and cannot know

1. A save that matches leaves no trace. The log cannot show that a value was typed twice, only that a
   pair did not differ. A script or a browser tool can send two equal values.
2. If somebody removes the second box from the page in the browser, the save goes through and the
   audit logs "missing".
3. The Data Import Tool and the API are not stopped. The validation scan lists those pairs.

### CONFIRM-16 [Low] [PROVEN live] A dropdown choice that pipes the first entry shows it while it is hidden

- Who: everybody who types in the form, where a dropdown's choice pipes the first entry (`1, [phone] | 2, ...`).
- Steps: pid 178, 2.6.2: type the first entry, leave it. Open "Call on".
- Expected: the guide says the live piping of the first entry is hidden with it.
- Actual: REDCap rewrites the choice by AJAX a moment after the box is left. The choice shows the value in
  clear next to the hidden box. On a saved record it shows at once.
- Cause: only `span.piping_receiver` elements were hidden; REDCap writes dropdown choices as option text.
- Fix: the server sends such dropdowns in `confirmHint`; the page shows dots in place of each choice that
  holds the hidden value until the pair matches. The dropdown can still be used.
