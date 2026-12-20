# `@UVCONFIRM` test, 2026-12-12 to 2026-12-20

Tested on 2.6.2 (a3209a7). Fixed on branch `fix/confirm-findings`, built on v2.9.0 (c8f329e). Not pushed.

## What was tested

- The verdict, page against server: 200,000 random hostile pairs, no difference (`rights_confirm_fuzz.cjs`).
- 20 kinds of person (P1 to P20): page configuration, endpoint, save audit, scan, 1,245 checks (`rights_confirm_php.php`).
- The page on a DOM stub: 312 checks (`confirm_dom_js.cjs`), the findings (`rights_confirm_dom.cjs`), page work as pairs grow (`rights_confirm_growth.cjs`).
- A real browser on 2.6.2 (Playwright, Chromium): paste, drop, focus, zoom, accessibility tree, keyboard; full Chromium with its own autofill.
- Live on chpr-redcap.org, pid 178, module 2.6.2: administrator, clerk (`uvtag_tester`, level 130), read-only rights (129), group member (North), locked record, Data Import Tool, Back button. 16 rows in `live_rows.csv`.
- 205 mutations of the code; each must make a named suite fail.

## What holds

The verdict is the same on page and server. The first entry is hidden once left, its live piping and the fields worked out from it are hidden with it, copy and paste are refused as documented, the save is held while the pair differs, and typing both entries saves. A person in another group gets no value of the record in the page. The audit and the scan find pairs that were imported unconfirmed.

## What did not hold on 2.6.2 (16 findings)

Two High: the same text pasted into both boxes (second box first) confirmed the pair (CONFIRM-1); one pick from a saved browser profile filled and confirmed both e-mail boxes (CONFIRM-2). Five Medium, eight Low, one Info. New at the live run: a dropdown choice that pipes the first entry showed it in clear (CONFIRM-16). Details and the state of each fix: `findings.md`.

## State of the fixes

All fixed on the branch except: CONFIRM-6, which cannot be fixed without changing the box's type (the guide says the limit), and the translation half of CONFIRM-10 (no tag translates its built-in sentences). CONFIRM-3, -7 and -13 came fixed from shared code.

## Not run, and why

- `rights_confirm_autofill.py` and `rights_confirm_browser.py` on the fixed engine, and `rights_confirm_perf.py`: free memory stayed at 3.9 GB, under the 4 GB the coordinating session set for Chromium. So CONFIRM-2's fix is proven on the DOM stub only.
- Whether REDCap's own `autocomplete="new-password"` keeps a saved address out better than the module's `off` (seen live: REDCap 17.0.6 serves every text box with `new-password`, the module replaces it). Needs full Chromium.
- Live: survey page (surveys not enabled on pid 178), 375 pixel width (the pane is hidden, so layout cannot be read), Missing Data Codes, roles, P2 to P4, P7 to P10, P12, P13, P15 to P20, mobile app, API, double data entry, production. Devices: Firefox, Android, iPhone, screen reader, voice typing, camera.
- The live server still runs 2.6.2, so no fix was seen live.

## Needs the user

1. Translation of the module's built-in sentences (CONFIRM-10), for all tags.
2. Deploy, then the live rows for the fixes (CONFIRM-1, -2, -4, -9, -16) and the full-Chromium autofill run.

## Files

`findings.md`, `matrix.csv` (1,411 rows: 1,337 pass, 51 fail, 23 not run; fails are on 2.6.2), `perf.csv`, `live_rows.csv`, `live_dictionary.csv`, `changelog.md`. Tests: `tests/rights_confirm_*`. Left on pid 178: my dictionary, made-up records C-1, I-1 to I-4 and N-1, record I-2 locked, `uvtag_tester` with t_main 130 in group North; "View project as user" is off.
