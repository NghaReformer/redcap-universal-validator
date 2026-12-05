# Camera scan, phase 3: wargame and adversarial review (2026-12-05)

Scope: multiple mode on pooled `@UVALIDATE` fields, as committed in `3595550` on `claude/qr-barcode-scanner-tag-bab86e`, with the fixes the first review (`reports/scan-review-2026-12-04.md`) made on top. Code read: the `QRID_scan*` section of `js/engine.js`, `js/camera.js`, `js/scanner.js`, `js/scanner-worker.js`, `php/CodeScanner.php`, `php/code_scanner.json`, `php/scanner_text.json`, the camera parts of `UniversalValidator.php`, `config.json` and `php/modes.json`, the three scanner suites, and Part A of `reports/camera-scan-plan-2026-12-04.md`.

Method: each scenario of the brief was run on the DOM suite's fake page (a scratch copy of its `boot()` setup, `temporal_probe1.cjs` and `temporal_probe2.cjs` in the session scratchpad) against the live `js/` files. Every finding below marked "probe" was reproduced that way before it was written down; the others come from reading the code.

The findings were written before the first review was opened. None of them repeats a fix that review made; see "Overlap with the first review" at the end.

## Findings

| ID | Severity | Area | Summary |
|---|---|---|---|
| P3W-1 | High | Performance | A frame of 96 new codes parses the whole field twice per code: 4.1 s of main thread |
| P3W-2 | High | Data | More new codes in view than the field still takes: the first ones in reading order go in, another rack's tubes among them |
| P3W-3 | Medium | Data | A rack tilted a few degrees counter-clockwise goes in out of order |
| P3W-4 | Medium | Data | Undo last at the `expectedIds` stop: the undone code comes straight back in |
| P3W-5 | Medium | Usability | Single mode in a rack: the aimed tube never reads when more than 8 codes are in view |
| P3W-6 | Low | Data | Enter leaves a separator at the end of the saved value |
| P3W-7 | Low | Data | Without a rule to read the value, a code holding one separator character goes in, and again on the next read |
| P3W-8 | Low | Usability | A code the rule reads as no ID at all (a box's EAN-13, a URL) goes into the field |
| P3W-9 | Low | Data | A code with a character outside printable ASCII goes into a pooled field; the check never sees the character |
| P3W-10 | Low | Data | Enter adds the separator past `@CHARLIMIT` |
| P3W-11 | Low | Performance, accessibility | On a slow phone a code at the edge of the picture counts as new every other frame |
| P3W-12 | Low | Camera | Zoom, light and focus in one advanced constraint set: one unmet member drops all three, without an error |
| P3W-13 | Low | Performance | The zoom slider and the pinch send one camera request per input event |
| P3W-14 | Low | Accessibility, MLM | The button's name keeps the first language's field label after a language switch |
| P3W-15 | Low | Accessibility | Undo last turns disabled while it has focus, and focus drops out of the dialog |
| P3W-16 | Low | Usability | A hand-held scanner used while the dialog is open presses Done |
| P3W-17 | Low | Accessibility | Zoom slider below the 24 px target size; the read flash ignores reduced motion |
| P3W-18 | Low | Accessibility | "Read X." stays under the button after the person types another value |
| P3W-19 | Low | Usability | A typed entry with two IDs is told to "Scan one ID at a time" |
| P3W-20 | Low | Privacy | The project's wording errors (`scannerTextProblems`) reach a survey respondent's console |
| P3W-21 | Info | Hygiene | `LINEAR[format]` reads inherited keys |
| P3W-22 | Info | Docs | Hand-held scanner suffix: only Enter works; Tab and LF do other things |
| P3W-23 | Info | Docs | Reading order holds within one frame; without `expectedIds` nothing tells two racks apart |
| P3W-24 | Info | Verified | 50 opens and closes leak nothing |
| P3W-25 | Info | Verified | No XSS path; prototype keys; worker channel; MLM mid-dialog |
| P3W-26 | Info | CSP | A strict `style-src` leaves the dialog unstyled |

### P3W-1 (High) A frame of 96 new codes stalls the page for seconds (probe)

`take()` calls `judge(code, cur)` for each new code, and `judge` parses the whole field value (`members(cur)`) to look for a duplicate; then `full(cur)` parses it again. For a frame with 96 new codes that is 192 parses of a value growing to about 1,150 characters, each running the pooled parser's dynamic programme over every position and candidate length.

Failure scenario: a rack of 96 tubes, `expectedIds: 96`, all codes read on the first frame. On the fake page under Node 22 the frame took 4,124 ms of main thread from decode to write. A mid-range phone is three to five times slower: the camera picture, the dialog and the page freeze for 12 to 20 seconds, and the person presses Done or Close in between.

Fix: parse the field once when the first new code of a frame needs it, keep the IDs and the count of the frame's own additions, and parse once more at the end for the count and the stop. Held codes still cost no parse.

### P3W-2 (High) More codes in view than the field still takes: the first ones go in (probe)

Past `expectedIds` the rest of a frame is left out and counted (plan section 7, as built). The codes that go in are the first in reading order, row by row across the whole picture.

Failure scenario: two racks of 12 side by side, `expectedIds: 12`. Reading order runs across both racks a row at a time, so the field takes rack A's first row, rack B's first row, and so on until 12, then says "12 of 12 IDs in this field" and turns the camera off. The list looks complete and every ID passes its check, so nothing on screen says that half the tubes belong to another rack. The same happens with a few tubes of a neighbouring rack at the edge of the picture.

Fix: a frame or a photo with more new codes than the field still takes adds none of them, and the status says how many are in view and how many the field takes, and to move closer. A code typed in the dialog is still not capped. The codes refused this way are not held, so they go in on the next frame once only this rack is in view. This changes the as-built behaviour; it is listed under "Behaviour changes".

### P3W-3 (Medium) A tilted rack goes in out of order (probe)

`order()` sorts the codes by height, then starts a new row whenever a code's centre is lower than the first code of the row by more than half a code's height.

Failure scenario: two rows of 12 tubes, 100 px apart, the rack turned 3 degrees counter-clockwise (right end higher), as a hand-held phone often is. Row 1 splits into three bands; each band is sorted left to right, so the field holds A9 to A12, then A5 to A8, then A1 to A4. A clockwise tilt happens to give the right order, which is why the suite's level rows never showed it.

Fix: the worker reports each code's angle (its top edge); `order()` turns the centres back by the median angle, folded into a quarter turn, before it groups rows. A code printed sideways on its tube does not disturb the median.

### P3W-4 (Medium) Undo last at the `expectedIds` stop brings the code straight back (probe)

A code counts again once it has been out of view for 1.5 s (`HOLD_MS`). When the field reaches `expectedIds` the camera pauses; Undo last restarts it. The time the camera was off counts as "out of view".

Failure scenario: `expectedIds: 2`; the second code read is a neighbour's tube, so the person presses Undo last. The camera restarts, the neighbour's tube is still in view, and within a second it is back in the field and the camera is off again. Undo last cannot remove a code while it is in view.

Fix: the time the camera is paused does not count: `heldAt` moves forward by the length of the pause when the camera starts again. An undone code then comes back only after it has been out of view, as it does when the camera never paused.

### P3W-5 (Medium) Single mode cannot read one tube in a rack (probe)

Single mode asks the reader for at most 8 codes a frame (`MAX_SINGLE`) and keeps the ones inside the aiming frame. The reader returns the first 8 it finds, which need not include the one in the middle.

Failure scenario: a person picks one tube out of a full rack and aims at it, with 19 other tubes in the picture. The reader's 8 codes all lie outside the aiming frame; the status keeps saying "Point the camera at a code inside the frame" and nothing is read until the person zooms in far enough to leave 8 codes or fewer in the picture.

Fix: single mode asks for up to 255 codes, the reader's own limit, and the aiming frame decides as before.

### P3W-6 (Low) Enter leaves a separator at the end of the saved value (probe)

A hand-held scanner ends every code with Enter, and Enter puts the separator after the code. After the last tube the value ends in the separator.

Failure scenario: a rack scanned with a USB scanner saves as `TB0000019, TB0000027, … , TB0000960, ` (with the trailing comma and space). The pooled parser drops separators, so the check is unaffected, but exports and reports carry the trailing separator, and a downstream split on ", " yields an empty last item.

Fix: when the box loses focus, a separator that the last Enter added and that nothing followed is taken off again (with `input` and `change`). If the person comes back and types or scans at the end of that unchanged value, the separator is put back first, so a later code does not run into the last one.

### P3W-7 (Low) Without a rule, a code holding one separator character goes in twice (probe)

When no one rule reads the field now (a `when` branch not chosen yet, or two apply), `judge()` refuses a code that holds the whole separator string (`", "`), but `pieces()`, which finds duplicates, cuts the value at each separator character.

Failure scenario: separator `", "`, code `AB12,CD34`, no rule applies. The code goes in. On the next read `pieces()` sees `AB12` and `CD34`, not `AB12,CD34`, so the duplicate test misses and the code goes in a second time.

Fix: refuse a code holding any one character of the separator, as `pieces()` would cut it.

### P3W-8 (Low) A code with no ID in it goes into the field (probe)

`judge()` lets a code through when the rule reads no ID in it (`members` returns `[]`), and it goes in marked "not a valid ID". The camera sees every code in view: a rack's own barcode, the EAN-13 on the tube box, a URL on a poster.

Failure scenario: a tube and the EAN-13 of its box in view: the field becomes `TB0000019, 4006381333931`, and the person must delete the second code by hand after Done.

Fix: when a rule reads the value, a code in which it reads no ID is refused ("That code holds no ID this field takes"). An ID with a wrong check character still goes in, marked, as the plan says.

### P3W-9 (Low) A character outside printable ASCII goes into a pooled field unseen (code)

The pooled parser keeps only A-Z, 0-9 and the rule's own characters, all printable ASCII. A decoded code with a Cyrillic letter that looks Latin (`ЅTB0000019`, the first letter U+0405) is read by the rule as `TB0000019`, verified and shown green, while the stored text holds the extra letter. Single mode does not have this gap: its check keeps every character and fails.

Failure scenario: a reprinted label whose payload carries a non-Latin letter or a symbol (°, µ) beside the ID. The record stores text that differs from the ID the chip shows as verified; exports and joins on the ID miss it.

Fix: multiple mode refuses a code with a character outside printable ASCII, with a message that names it.

### P3W-10 (Low) Enter adds the separator past `@CHARLIMIT` (probe)

`QRID_scanEnter` writes `t.value` directly, which `maxlength` does not limit. The scanner refuses a code that would pass the limit (SR-25), Enter does not.

Failure scenario: a 20-character box holding 20 characters; Enter makes it 22.

Fix: Enter adds no separator that would take the value past the box's `maxlength`; it still does not save the form.

### P3W-11 (Low) On a slow phone an edge code counts as new every other frame (code)

The scanner looks at the whole frame and at its enlarged centre in turn. A code near the edge is only in the whole-frame looks. When a decode takes 700 ms or more (a full rack on a slow phone), two whole-frame looks are more than 1.5 s apart and the code counts as new each time.

Failure scenario: the status line switches to "Already in this field: …" every other frame for the whole session, a screen reader reads it each time, and a code refused for a reason (two IDs, too long) is refused again and again.

Fix: a code is held for 1.5 s or 2.5 times the time between two looks at the same view, whichever is longer.

### P3W-12 (Low) One advanced constraint set for zoom, light and focus (code, probe)

`settingsNow()` puts `zoom`, `torch` and `focusMode` in one set: `{advanced: [{zoom, torch, focusMode}]}`. Under the Media Capture and Streams rules an advanced set is applied whole or skipped whole, and a skipped set is not an error. When a combined request does reject, `setZoom` treats it as "the camera refused its own zoom" and drops the camera's zoom for the rest of the session, even when the light caused it.

Failure scenario: on any device where one of the three cannot be met with the others, the whole set is skipped: the light button shows pressed, nothing lights, the zoom slider does nothing, and no fallback runs, since nothing rejected.

Fix: one request with three sets, `{advanced: [{zoom}, {torch}, {focusMode}]}`, so each is met or skipped on its own and the request still replaces the one before.

### P3W-13 (Low) The zoom slider floods the camera with requests (code)

Each `input` event of the slider and each `pointermove` of a pinch calls `applyConstraints`. Dragging the slider sends 30 to 60 requests a second; a slow phone's camera queues them and the picture lags behind the finger.

Fix: one request at a time; while one is in flight only the latest level is kept, and it goes when the first answers.

### P3W-14 (Low) The button's name stays in the first language (probe)

`QRID_scanRelabel` is registered with Multi-Language Management only when the project sets `camera-scan-text`. The button's accessible name includes the field label ("Scan a code into Specimen ID"), which MLM translates.

Failure scenario: a French survey on a project without `camera-scan-text`: MLM switches the page to French after the engine built the button, and a screen reader still announces the English field label.

Fix: register the relabel whenever the page has a button, so the field label follows the language even without project wording.

### P3W-15 (Low) Undo last drops focus out of the dialog (code)

After the last code is undone the Undo last button turns disabled while it has focus. A disabled button loses focus to the page body, outside the dialog; a keyboard user's next Tab starts from the top of the document in the stand-in dialog, and a screen reader loses its place.

Fix: when Undo last turns disabled with focus on it, focus moves to Done.

### P3W-16 (Low) A hand-held scanner presses Done (code)

The dialog opens with focus on Done (Close in single mode). A hand-held scanner types its characters into the button and then sends Enter, which presses it.

Failure scenario: a person who opened the camera for the hard labels scans an easy one with the USB scanner: the dialog closes and the code is lost.

Fix: in multiple mode, on a device whose main pointer is a mouse, the dialog opens with focus in "Type a code", so a hand-held scanner's code and its Enter add the code there. On a phone focus stays on Done, so the on-screen keyboard does not cover the camera.

### P3W-17 (Low) Zoom slider target size; reduced motion (code)

The zoom slider keeps the browser's default height of about 16 px, under the 24 px of WCAG 2.2 success criterion 2.5.8, and the 44 px the other controls get on a touch screen. The aiming frame's border animates on every read whatever `prefers-reduced-motion` says.

Fix: the slider gets at least 24 px, 44 px on a coarse pointer; the transition is off under `prefers-reduced-motion: reduce`.

### P3W-18 (Low) A stale "Read X." under the button (code)

After a single-mode read the engine writes "Read FC1-0589C." into a status line under the button. The line stays when the person later types another value, so a screen reader user who reads the row hears a value the box no longer holds.

Fix: the line clears on the next edit of the box.

### P3W-19 (Low) A typed entry with two IDs is told to scan (code)

"That code holds 2 IDs, so it was not added. Scan one ID at a time." is the answer to a code typed into the dialog's own box too.

Fix: a typed entry gets "Type one ID at a time." (new catalog key `scanner.manyIdsTyped`).

### P3W-20 (Low) Wording errors reach a respondent's console (code)

`scanButtons()` sends `scannerTextProblems` on every page with a button, surveys included, and the engine logs it with `console.warn`. It names the project's configuration mistakes to survey respondents.

Fix: staff pages only, as `scanWarnings` already are.

### P3W-21 (Info) `LINEAR[format]` reads inherited keys (code)

`seen()` asks `LINEAR[r.format]` of a plain object, so a format named `constructor` or `toString` would count as 1D. The reader's format names are fixed, so no live path reaches it; `isLinear()` already uses an own-property test. Fixed for the same test in both places.

### P3W-22 (Info) Hand-held scanner suffixes (docs)

Only Enter (CR) as the scanner's suffix adds the separator. A scanner set to send Tab moves focus to the next field after each code; one that sends LF as Ctrl+J opens Chrome's downloads page. The docs should say to set the suffix to Enter (CR) for pooled fields. Handed to the phase 4 docs session.

### P3W-23 (Info) What reading order promises (docs)

Codes read on the same frame go in row by row. A code that only reads on a later frame (a scratched label, a tube read in the centre look) goes in after the others, so the field's order is the order of first reads, not of rack positions. Without `expectedIds` the scanner cannot tell two racks apart and takes both. Handed to the docs session.

### P3W-24 (Info) 50 opens leak nothing (probe)

Fifty open and close cycles on one page: window and document listeners back to their start count, 50 of 50 camera tracks stopped, 50 of 50 audio contexts closed, the two scripts loaded once, the dialog removed each time. The worker is one per page visit and ends on a stall.

### P3W-25 (Info) Security review (code)

- Decoded text, `scannerText` and `scanWarnings` reach the page only through `textContent`, attributes, and `QRID_escapeHtml` for the button's label. The template filler replaces `{name}` in the template only, so a code that holds `{format}` is not expanded again.
- REDCap field names start with a letter, so `__proto__` cannot be a field; `constructor` can, and every map that a field name or a language id indexes is `Object.create(null)` or read with `hasOwnProperty`. The server's language-id pattern refuses `__proto__`.
- A dedicated worker answers only the page that made it; the page loads only URLs the server named.
- Multi-Language Management cannot switch the language while the dialog is open: the native dialog is modal and the stand-in makes the rest of the page inert. The next open uses the new language.

### P3W-26 (Info) CSP (code)

The dialog's CSS is an injected `<style>` element and the button's icon carries an inline `style` attribute; a Content-Security-Policy with a `style-src` that lacks `'unsafe-inline'` blocks both and leaves the dialog unstyled. REDCap's own pages need `'unsafe-inline'` styles, so no REDCap server can run such a policy today. No change.

## Cheap features

| ID | Feature | Why it is cheap |
|---|---|---|
| CF-1 | After Done in multiple mode, the line under the button says how many codes went in ("Added 12 codes."), as single mode already says "Read X." | One catalog key and the existing status line; a screen reader hears what the dialog did once it has gone. |
| CF-2 | A hand-held scanner works inside the multiple-mode dialog (P3W-16) | The dialog already has the box and its Enter; only the first focus moves. |

## Behaviour changes

Listed for the README, the user guide and the examples guide (phase 4 docs session).

1. Multiple mode: a frame or photo with more new codes than the field still takes adds none of them; the status says how many are in view and how many the field takes, and to move closer. Before, the first ones in reading order went in (P3W-2).
2. Multiple mode: a code in which the rule reads no ID is refused (P3W-8); a code holding a character outside printable ASCII is refused (P3W-9); without a rule to read the value, a code holding any separator character is refused (P3W-7).
3. Multiple mode: the rows of a tilted rack keep their order (P3W-3); Undo last at the `expectedIds` stop keeps the code out while it is still in view (P3W-4).
4. Single mode reads the aimed code with any number of codes in the picture (P3W-5).
5. Enter in a pooled box: the separator after the last code is taken off when the box loses focus and put back if the person types at the end again (P3W-6); no separator past `@CHARLIMIT` (P3W-10).
6. On a computer the multiple-mode dialog opens with focus in "Type a code", so a hand-held scanner works inside it (P3W-16, CF-2). Focus still returns to the field's box after every close.
7. After Done in multiple mode the line under the button says how many codes went in (CF-1); the single-mode "Read X." line clears when the box is edited (P3W-18).
8. New catalog keys in `php/scanner_text.json`, which `camera-scan-text` can translate: listed under "Fix status".

## Overlap with the first review

Checked against `reports/scan-review-2026-12-04.md` after the findings above were written. None repeats a finding that review fixed, so none was dropped. Three touch its fixes:

- P3W-5 is a gap in the SR-1 fix: SR-1 made single mode ask for 8 codes and keep the one in the aiming frame; with more than 8 in the picture the aimed one can be missing from the 8.
- P3W-2 is not P3-2. P3-2 asked that codes off the screen not count, which is fixed; P3W-2 is about which on-screen codes go in when there are more than the field still takes.
- P3W-10 is the Enter path that SR-25 (`@CHARLIMIT` for scanned codes) did not cover, and P3W-18 is the staleness of the line SR-12 added.

## Fix status

Every finding with a code change is fixed in the working tree of `claude/qr-barcode-scanner-tag-bab86e` (not committed). Each has a check that fails on the code as committed in `3595550` and passes now. To show this, the suites were run on a scratch copy of the worktree with the six changed files taken from `HEAD` (`js/engine.js`, `js/camera.js`, `js/scanner.js`, `js/scanner-worker.js`, `php/scanner_text.json`, `UniversalValidator.php`). The last column names the checks that failed there; the checks after them in the same block guard the details of each fix, and some of those (focus on Done on a phone, for one) passed before too. Section 17 of `tests/scanner_dom_js.cjs` holds the DOM checks; the decoder and PHP checks are named below.

| ID | Status | What changed | Checks that fail before the fix |
|---|---|---|---|
| P3W-1 | Fixed | `take()` reads the field once (`fieldIds`) when a frame's first new code needs it, records each code it adds in that set, and reads the value once more at the end (`tally`) for the count and the stop | "P3W-1: a rack of 96 read on one frame …" (157 whole-field reads before, 3 at most now); "two codes for one ID in one frame put it in once", with and without a rule |
| P3W-2 | Fixed | A frame or photo with more new IDs than the field still takes adds none (`scanner.crowd`, `scanner.crowdPhoto`); the codes are not held; typed codes are not capped. The room counts the IDs already in the field | "P3W-2: a photo of three tubes …", "P3W-2: two IDs in, four new in view …"; the section 13 check "five codes in view, three expected" now expects none added, then the three once only they are in view |
| P3W-3 | Fixed | The worker adds `a`, the angle of each code's top edge; `order()` turns the centres level by the median angle folded into a quarter turn, then groups rows | "a rack held 3 degrees askew …", "order() puts a rack turned −8 / 8 degrees back …", "…with every label upside down", "…two crooked labels do not turn the rack"; `tests/scan_decoder_js.cjs`: "P3W-3: …the angle of its top edge, 0 for an upright code", "a code a quarter turn round reads at pi/2 …", and the corpus check "each code comes with its place in the picture and its angle" |
| P3W-4 | Fixed | When the camera starts again, every held code's time moves on by the time it was off (`started()`) | "P3W-4: the undone code, still in view when the camera comes back, stays out", "…once it has been out of view it goes back in" |
| P3W-5 | Fixed | Single mode asks the reader for up to 255 codes (`MAX_CODES`; `MAX_SINGLE` removed) | "P3W-5: single mode reads the tube in the aiming frame with 19 others …"; the section 16 check on the symbol limit now expects 255 |
| P3W-6 | Fixed | `QRID_enterTrim` takes off the separator the last Enter put at the end, on blur and on an Enter with a modifier, when the box is as that Enter left it; `QRID_enterResume` puts it back before a printable key typed at the end of the unchanged box, within `maxlength`, unless the key is a separator character or Ctrl/Cmd is held | "P3W-6: the separator the last Enter left …" and the eleven checks after it |
| P3W-7 | Fixed | With no rule, a code holding any one character of the separator is refused (`scanner.holdsSeparator`, which already existed) | "P3W-7: with no rule, a code holding "," …" |
| P3W-8 | Fixed | With a rule, a code in which it reads no ID is refused (`scanner.noId`). With a loose `idPattern` (any 9 characters) a 13-digit EAN does hold an ID-shaped run; that one still goes in marked not valid, as an ID with a wrong check character does | "P3W-8: a code the rule reads no ID in stays out; the tube goes in" |
| P3W-9 | Fixed | `clean()` in multiple mode refuses a code with a character outside U+0020–U+007E and names it (`scanner.notAscii`); single mode is unchanged | "P3W-9: multiple mode refuses …", "…a degree sign too", "…single mode leaves it to its check", "…from the camera it does not go in" |
| P3W-10 | Fixed | Enter adds no separator that would pass `maxlength`; the resumed separator obeys it too | "P3W-10: Enter in a box at its @CHARLIMIT …", "P3W-10: …nor where the separator and the key would pass @CHARLIMIT" |
| P3W-11 | Fixed | `holdMs()`: 2.5 times the lower median of the last three gaps between looks at the same view, at least `HOLD_MS` (1.5 s), at most `HOLD_MAX_MS` (10 s); fewer than three gaps count as none, so one slow look does not stretch it | "P3W-11: on a slow phone an edge code is judged at most 3 times …", "…but the hold stops at 10 s" |
| P3W-12 | Fixed | `settingsNow()` sends zoom, torch and focus as three advanced sets in one request. A refused request is asked again without the focus, then without the light (Light hides on that camera, `keptLight` off), then without the camera's zoom. The next camera starts with its light allowed again | "P3W-12: one request, a set each …", "…asked again without the focus, then without the light …", "…Light stays hidden on that camera …", "…the next camera … shows its own Light" |
| P3W-13 | Fixed | One `applyConstraints` at a time per track; a wish made meanwhile waits, and only the latest is sent when the camera answers | "P3W-13: six slider moves while the camera is busy send one request", "…one more with the last level only", "…and no more" |
| P3W-14 | Fixed | `QRID_scanBoot` registers `QRID_scanRelabel` with the MLM hooks whenever a button exists | "P3W-14: the button's name follows the field label into the new language …" |
| P3W-15 | Fixed | `show()` moves focus to Done (`cam.focusClose()`) when Undo last turns disabled with focus on it | "P3W-15: Undo last turned off under focus hands focus to Done" |
| P3W-16 | Fixed | The camera dialog takes `opts.focus`; multiple mode passes "Type a code" when the main pointer is not coarse (`NS.camera.touch()`) | "P3W-16: with a mouse, the dialog opens with focus in "Type a code"", "…so a hand-held scanner's code and Enter go in there", "…on a phone focus stays on Done" |
| P3W-17 | Fixed | CSS: range `min-height:24px`, 44 px under `pointer:coarse`; `prefers-reduced-motion:reduce` turns off the aiming frame's transition | "P3W-17: the zoom slider is 24 px tall at least …" |
| P3W-18 | Fixed | The engine remembers the box value a note was written for (`noteFor`) and clears the note on an `input` that changes it | "P3W-18: "Read FC1-0589C." under the button …", "…stays while the box holds that value", "…clears once the person types another value"; the same for "Added 2 codes." |
| P3W-19 | Fixed | `judge()` gives a typed entry `scanner.manyIdsTyped` | "P3W-19: a typed entry with two IDs is told to type one at a time" |
| P3W-20 | Fixed | `scanButtons()` leaves `scannerTextProblems` off survey pages | `tests/hook_php.php`: "camera: a survey page gets the wording but not its problems … (review P3W-20)" |
| P3W-21 | Fixed | `isLinear()` (own keys only) is used in `seen()` too, and exported for the test | "P3W-21: a format named "constructor" is not taken for a 1D code" |
| P3W-22 | Handed over | Docs: set a hand-held scanner's suffix to Enter (CR) for pooled fields | phase 4 docs session |
| P3W-23 | Handed over | Docs: reading order holds within a frame; without `expectedIds` two racks are not told apart (with it, P3W-2 now refuses the frame) | phase 4 docs session |
| P3W-24 | Verified | No change | |
| P3W-25 | Verified | No change | |
| P3W-26 | No change | REDCap itself needs inline styles | |
| CF-1 | Added | `finish()` passes the number of codes added; the engine writes "Added 1 code." or "Added {n} codes." under the button (`engine.addedOne`, `engine.added`) | "CF-1: after Done the line under the button says how many codes went in", "CF-1: one code in", "…and when nothing goes in, no line" |
| CF-2 | Added | Comes with P3W-16 | as P3W-16 |

New keys in `php/scanner_text.json` (78 before, 85 now), each translatable through `camera-scan-text`:

| Key | English |
|---|---|
| `engine.added` | Added {n} codes. |
| `engine.addedOne` | Added 1 code. |
| `scanner.crowd` | {n} new codes are in view, but this field takes {room} more, so none was added. Move closer, so that only the codes for this field are in view. |
| `scanner.crowdPhoto` | The photo holds {n} new codes, but this field takes {room} more, so none was added. Take the photo again with only the codes for this field in it. |
| `scanner.manyIdsTyped` | That entry holds {n} IDs, so it was not added. Type one ID at a time. |
| `scanner.noId` | That code holds no ID this field takes, so it was not added. Scan the ID code, or type it. |
| `scanner.notAscii` | That code holds "{char}", a character this field's check does not read, so it was not added. Type the ID instead. |

Suites after the fixes: `tests/scanner_dom_js.cjs` 427 checks, `tests/scan_decoder_js.cjs` 64, `tests/code_scanner_php.php` 189, `tests/hook_php.php` 716, all passing. `js/engine.min.js` is rebuilt with the pinned terser (`node tools/build_engine_min.cjs`, `--check` clean); `tests/engine_min_js.cjs` runs all 62 browser suites on it without a failure, and `tests/scanner_dom_js.cjs` passes on it with all 427 checks.

### Mutation pass

Run by `temporal_mutrun_p3w.cjs` (session scratchpad) on four copies of the worktree, never on the live files. Each mutant is one exact replacement in one copy; the suite that covers the file runs (`scanner_dom_js` for `js/scanner.js`, `js/camera.js` and `js/engine.js`, `scan_decoder_js` for the worker, `hook_php` for `UniversalValidator.php`), and the file is put back. Each copy ran the three suites clean before its first mutant.

Round 1: 74 mutants over the fixes (31 in `js/scanner.js`, 19 in `js/camera.js`, 2 in the worker, 21 in `js/engine.js`, 1 in PHP). 69 were killed by the check written for them. E4 was not a valid mutant (it left a syntax error), and four lived:

| Mutant | Change | Why it lived | Check added |
|---|---|---|---|
| S12 | `started()` keeps the look times of before the stop | One long gap among three is not the median, so one stop did not show | "…after a second stop and Undo, a code out of view for 2 s goes back in": two stops close together put two long gaps in the window and stretched the hold to 5 s |
| C7 | `torchOn` never set after a request succeeds | Nothing asked whether a light already on is asked for again | "…a light the camera turned on is not asked for again when its picture is reported again" |
| C18 | `lightCheck()` without `!torchOn` | as C7 | as C7 |
| E21 | `QRID_enterResume` keeps its state after a separator character or a box it cannot write | The first key at the end decides; no check pressed a second key | "…and that first key spends it: the key after it does not put it back either" |

Reading the kills also showed one hollow check. "Two codes for one ID in one frame" used a copy of the ID with a dash, which the rule reads as no ID at all, so it never reached the duplicate test. It now uses the ID in lower case, which the rule reads as the same ID, and a second check confirms the dialog says "1 was in the field already".

Round 2, on the tests as they stand now: S2, S2b, a new S2c (only the ID set not recorded), S12, C7, C18, E21, S17 and a valid E4 (the blur listener removed). All 9 killed, each by its own check. In round 1, S17 under four suites at once had ended the suite with a `TypeError` in two section 13 checks that read `env.dialog().className` without a guard; in round 2 it failed at its own check ("a degree sign too"). Both checks now test `env.dialog() !== null` first, so a dialog closed under load fails a check instead of ending the suite.

No mutant survives. None was set aside as equivalent.
