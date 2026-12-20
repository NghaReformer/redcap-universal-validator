# `@UVCONFIRM` fixes (branch `fix/confirm-findings`)

## Added

- A dropdown whose choices pipe the first entry, and a field whose `@PLACEHOLDER` pipes it, are sent to the page (`confirmHint`); the page shows dots in such a choice and takes the grey text away while the entry is hidden (CONFIRM-9, CONFIRM-16).
- Fields worked out from the second entry are sent too (`confirmEchoSecond`) and hidden while a second entry typed before the first is hidden (CONFIRM-9).
- New lines: "Copy is turned off until the two entries match." (CONFIRM-11); a sentence when two entries differ only by a character that cannot be seen or a letter built another way (CONFIRM-8); a note in the first entry when its paste is refused.

## Fixed

- The same text pasted into the second box, then the first, no longer confirms the pair. Paste into the second still goes in while the first is blank; the first must then be typed (CONFIRM-1).
- Text that the browser's autofill writes into a box that must be typed is taken out again while the rule refuses paste. Voice control, scripts and the camera's Scan button are not touched (CONFIRM-2).
- A form the person may only read, and a locked form or record, show the saved values and say only what is saved (CONFIRM-4).
- Looking at another window while typing is not leaving the box (CONFIRM-5).
- Respondents read the hint and the difference line without "from the source" (CONFIRM-10).
- The line under a second entry with no first says it may be emptied; Show is at least 24 by 24 pixels; the fallback dots follow the box when the page moves; the save alert names a field once (CONFIRM-12).
- One search of the page serves every hidden entry, and the data dictionary is read once per project: 1,000 pairs on 2,000 fields take 0.27 s of server time, was 1.3 s (CONFIRM-14).

## Changed

- A page with a `@UVCONFIRM` pair now reads whether the form is locked (three small queries), as pages with returned values already did.
- README, guide, user guide and the live sheet say the new behaviour, and that a screen reader can still read a hidden entry (CONFIRM-6).

## Deploy

- Page and server must go together: the page reads `formReadOnly`, `confirmEchoSecond` and `confirmHint` from the server. No database change, no new setting.

## Tests

- `confirm_dom_js.cjs` section 35 (one block per finding), `confirm_module_php.php`, `confirm_php.php`, `registry_php.php`, `confirm_live_twin_js.cjs`, `messages_fixture.json`.
- New in CI: `rights_confirm_php.php`, `rights_confirm_dom.cjs`, `rights_confirm_fuzz.cjs`, `rights_confirm_growth.cjs`.
- By hand: `rights_confirm_browser.py`, `rights_confirm_autofill.py`, `rights_confirm_perf.py`.
- `confirm_mutations.py`: 205 mutations.
