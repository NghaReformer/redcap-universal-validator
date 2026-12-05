# Camera scan on `@UVALIDATE`: adversarial review of phases 1 and 2

Date: 2026-12-04. The review target is the frozen snapshot `.claude/scan-review-snapshot/` of branch `claude/qr-barcode-scanner-tag-bab86e` (phases 1 and 2, uncommitted). Every `path:line` below is in that snapshot unless it says "live worktree". Plan: `reports/camera-scan-plan-2026-12-04.md`, Part A. Nothing in the module was changed; the probes, mutants and scenes live in a scratch copy of the snapshot and are not in the repository.

## How it was checked

- The snapshot suites pass as shipped: `scanner_dom_js` 140 checks, `scan_decoder_js` 33, `code_scanner_php` 90, `hook_php` 678, `registry_php` 364, `annotation_php` 579 (PHP 8.3).
- Probe scripts on the suite's own fake DOM (the `boot()` function of `tests/scanner_dom_js.cjs`), for lifecycle races, payload cleaning and the field's verdict on scanned values.
- The vendored decoder under Node (the sandbox of `tests/scan_decoder_js.cjs`) on composed scenes with two codes in one frame, and on empty frames for timing.
- Chromium (the built-in browser) on `tools/temporal_scan_e2e.html` served from the scratch copy, with an added two-code scene, a `<meta>` CSP page and a small server that sends a CSP header on the worker script.
- 67 hand-written mutants against the scanner suites and the PHP suites: 18 killed, 49 survived (table at the end; a few are equivalent).
- Code reading of the server path (`CodeScanner`, `Branching::branchOf`, `buildClientConfig`, `settingRowToRule`), the engine section, `camera.js`, `scanner.js`, `scanner-worker.js`, `tools/vendor.cjs`, `.gitattributes` and `tools/package_rules.json`.

Status words: CONFIRMED means a failing probe, a browser run or a surviving mutant shows it. PLAUSIBLE means a code trace shows it but it was not reproduced on a device.

## Fix status

Updated 2026-12-05 in the live worktree (uncommitted). Every finding below is fixed, apart from the two the user's choices settle (SR-18, SR-29) and the equivalent mutants named at the end of this section. The user's choices: Enter gets its own switch (P3-5), focus goes back into the box on every device (SR-18), the scanner's words become translatable (SR-9), and a wrong `scan` value warns and the rule keeps checking (SR-32). Multiple mode keeps reading every code in view, but only codes visible on the screen count (P3-2).

Fixed by the review session before it took over the scanner files (20:40): SR-22, SR-23, SR-27 and SR-19 (server side, `docs/INSTALL.md`), P9, P9b, P15, P15b, P23, P25, P27.

Fixed after it took them over:

- **SR-1.** Single mode asks the reader for up to 8 codes with their places and keeps only those whose centre is inside the aiming frame. `camera.js` `frame()` gives the frame's `aim` and `view` rectangles in frame pixels, from the stage size, `object-fit: cover`, the mirror and digital zoom. Two different codes inside the frame are refused with "Two codes are inside the frame". A photo with two different codes is refused the same way. **P3-2:** multiple mode keeps only codes inside `view`, the part of the frame on screen.
- **SR-2.** `clean()` turns Unicode dashes into `-`, drops soft hyphens, zero-width characters, bidi controls, the BOM and C1 controls, turns other spaces into a space and the line and paragraph separators into a line break.
- **SR-3.** While the file picker or camera app is open (`picking`, with a 30 s guard), a hidden page pauses the camera instead of closing the dialog; it resumes when the page shows, and the photo is read. A cancelled pick resumes too.
- **SR-4.** Each camera request has a number; an answer that is no longer the latest is stopped, and Switch camera is disabled while a request is open. `attach()` stops the stream it replaces.
- **SR-5.** `QRID_scanBusy`: one scanner on the page at a time.
- **SR-6.** `FRAME_MAX` is 1,280 pixels.
- **SR-7.** `isBlocked()` reads `CompileError` in the name or the message, so `RuntimeError: Aborted(CompileError…)` counts; a blocked reader is remembered for the page visit (`decoderBlocked`) and the page does not load it again.
- **SR-8.** The worker posts `alive` when init arrives. Only `alive` is timed at start (10 s); the `.wasm` download gets 2 minutes (`TimeoutError`), and a worker that times out there is not replaced by a second download in the page.
- **SR-9.** Every word of the button and dialog goes through one function (`QRID_scanText`, `T()` in `camera.js` and `scanner.js`) with its English beside it; `php/scanner_text.json` lists the 78 keys. The project setting `camera-scan-text` gives other wording per Multi-Language Management language or `"default"`; `CodeScanner::texts()` checks it (known key, language id, at most 1,000 characters, the same `{placeholders}`), `validateSettings` refuses a bad one, and the page follows a language switch (`QRID_watchLang`, `UV_relabelHooks`). `tests/scanner_dom_js.cjs` fails when a key the code asks for, or its English, differs from the catalog.
- **SR-10.** The status line is written only when its text changes; a box locked while the dialog is open pauses the camera and stops decoding.
- **SR-11.** A page that is hidden when the scripts finish loading closes the dialog at once and stops the camera.
- **SR-12.** After a single-mode read the box's own line says "Read …" (`engine.read`), which outlives the dialog.
- **SR-13.** A decode unanswered after 8 s ends the worker (`StalledError`); the dialog says the reader stopped, and the next press starts a new worker.
- **SR-14.** `api.open` runs inside `try`; a throw stops the camera asked for in the press, frees the button and writes one console line.
- **SR-15.** The box's description holds the shortcut sentence (a hidden span) while the button shows, and `aria-keyshortcuts` goes with it.
- **SR-16.** The × is at least 32 px; the dialog's buttons, the × and the Scan button are at least 44 px on a coarse pointer.
- **SR-17.** The stand-in dialog closes on Escape anywhere on the page, keeps Tab among its own controls, and marks the page behind it `aria-hidden` and `inert`, restored on close.
- **SR-18.** Focus goes back into the box after every close, on every device (the user's choice; no change).
- **SR-19.** A camera blocked by `Permissions-Policy` (`QRID_scanCameraAllowed`) gets its own message, and one in a frame says the page is inside another site.
- **SR-20.** A photo's size is read from its header first; a large one is decoded scaled (`createImageBitmap` `resizeWidth`).
- **SR-21.** A photo picked while the reader loads is read once it is ready.
- **SR-24.** The suite boots with `tests/page_defaults.json`, and the check asks for "ID verified" and no "configuration error" in the lines under the box.
- **SR-25.** A code longer than the box's `maxlength` is refused in single mode; in multiple mode a code that would take the field past it is left out with a reason.
- **SR-26.** The plan records each difference: (a) the button shows without `getUserMedia`, with the photo path; (b) the tool is `tools/vendor.cjs`; (c) continuous focus is now applied; (d) the reader returns GS1 in its printed form, kept; (e) `engine.min.js` grew by 11.5 KB (3.6 KB gzipped); (f) the description now names the shortcut.
- **SR-28.** A code holding `<` or `>` is refused.
- **SR-29.** No code change; `docs/testbed/CAMERA_SCAN_LIVE_ACCEPTANCE.md` row 1 checks read-only rights, a locked form and a completed survey response.
- **SR-30.** The Alt+Down Arrow listener stops the event in the capture phase (`stopImmediatePropagation`), so jQuery UI's menu does not move.
- **SR-31.** The checkbox reads "Single value and Pooled rules only: …". No `branchingLogic`: the module removed it from repeatable sub-settings because the framework documentation warns against that combination.
- **SR-32.** A wrong `scan` value, or a word that does not fit the type, is no longer a configuration error. `CodeScanner::warnings()` counts it as `false` and the page shows an amber "configuration warning" line under the field on staff pages (`scanWarnings`, none on surveys). The rule keeps checking.
- **P3-5.** Enter is its own switch. Every pooled Text field puts the separator on Enter, button or not (`enterFields` in the page config, sent even with the camera off by `"scan":false`, the project or system setting, or on http). The rule key `"enter"` takes `"separator"` (default) or `"save"`; the dialog checkbox `enter-saves` writes `"save"`; a wrong value keeps REDCap's Enter with a warning. The added separator fires `input` and `change`.
- **P3-6.** A worker that answers `[]` for a frame keeps "Point the camera" (new check).

Tests now: `scanner_dom_js` 362 checks, `scan_decoder_js` 62, `code_scanner_php` 189, `hook_php` 715, `registry_php` 365, `vendor_check_js` 10; every CI command of `.github/workflows/parity.yml` passes locally on PHP 8.3 (`tests/justify_live_pages.json` regenerated: it lacked the scanner keys since phase 1, and its `?v=` stamps are now fixed so it does not change between checkouts), and the changed PHP suites pass on PHP 7.4.

Mutants, on copies of the worktree: Mutants, on copies of the worktree: the review's list moved to the fixed code (C25 dropped: the light's state is now reset where each new camera is described) plus new ones for each fix, 120 in all. 113 were killed on the first run. Four more were killed by new checks: S2 (a 1D code only the centre look reads), S-SR8 and S-SR13 (the default limits, now `scanner.limits`; the start timer is cleared, its redundant `alive` guard removed), and E-SR32b (the warning line before REDCap's field note). S18's reset of the read counts after a refused code was removed: with the status line written only on a change it changed nothing. Two are equivalent: C6 (the clamp `Math.min(8, z)`: the zoom stops at 4×, and the 2× centre look runs only below 4×, so `z` never passes 8) and S22 (a step with the camera off: `loop()` schedules no step while the camera is off, and `frame()` returns nothing without a stream). The phase 3 session's runner (`temporal_mut_phase3.cjs`, 31 mutants): 27 killed as written, and the 4 whose lines the fixes moved killed after re-anchoring.

## Findings

| ID | Severity | Status | Where | Finding |
|---|---|---|---|---|
| SR-1 | High | CONFIRMED | `js/scanner-worker.js:61`, `js/scanner.js:225-231`, `js/camera.js:51-52,318-332` | With two codes in view, the reader returns whichever it finds first in the whole frame, not the one in the aiming frame, and a 2D code is written on that first read |
| SR-2 | High | CONFIRMED | `js/scanner.js:124-133` | Unicode dashes, a BOM, a no-break space or a line separator in a payload pass the check ("ID verified") but are stored as they are, so `@UVUNIQUE` keys and exports no longer match the plain ID |
| SR-3 | High | CONFIRMED in the fake DOM, PLAUSIBLE on a device | `js/camera.js:359-364,374` | "Use a photo instead" on Android: the camera app hides the page, `visibilitychange` closes the dialog and removes the file input's listener, and the photo is dropped without a word |
| SR-4 | Medium | CONFIRMED | `js/camera.js:248-264,281-293` | Two presses on Switch camera leave one camera track running after Close (camera light stays on) |
| SR-5 | Medium | CONFIRMED (fake DOM and Chromium) | `js/engine.js:11669-11673` | Pressing two fields' buttons before the scripts load opens two modal dialogs with two camera requests |
| SR-6 | Medium | CONFIRMED (desktop timing), PLAUSIBLE for phones | `js/camera.js:33,318-331`, `js/scanner.js:215` | Frames go to the decoder at up to 1920 px, and the centre crop is enlarged back to full size: an empty textured 1080p frame costs 240-500 ms on a desktop |
| SR-7 | Medium | CONFIRMED (Chromium, header CSP) | `js/scanner.js:107-116` | A CSP that blocks WebAssembly reaches the scanner as `RuntimeError` ("Aborted(CompileError: ...)"), so the page fallback downloads the 946 KB `.wasm` again, and every later press repeats both downloads; the suite fakes the name `CompileError` |
| SR-8 | Medium | PLAUSIBLE | `js/scanner.js:36,60`, `js/scanner-worker.js:37-53` | The 20 s worker start limit includes the `.wasm` download; on a link slower than about 400 kbit/s the worker is killed mid-download and the page downloads the file again on the main thread, with no limit |
| SR-9 | Medium | CONFIRMED (code) | `js/camera.js:19-25`, `js/scanner.js:37,127-130,203-265`, `js/engine.js:11730-11734` | Every word of the button and dialog is English; a survey in another language (the module's own messages follow the survey language) shows English instructions and errors |
| SR-10 | Low | CONFIRMED | `js/scanner.js:235-243` | A box locked while the dialog is open, or a refused code held in view, rewrites the live status line 10 to 11 times a second and keeps decoding; the CHANGELOG's "a box locked while the dialog is open" test does not exist |
| SR-11 | Low | CONFIRMED (fake DOM) | `js/camera.js:114,374-379` | A page hidden while the scripts load still gets its dialog and camera once they load: the hide happened before the listener existed |
| SR-12 | Low | CONFIRMED (code) | `js/scanner.js:247-249` | In single mode the "Read X" status is set and the dialog removed in the same tick, so a screen reader never says what was read |
| SR-13 | Low | CONFIRMED (fake worker) | `js/scanner.js:66-74,218-223` | A worker that stops answering after it started stalls the loop for good, with "Point the camera at a code" still showing |
| SR-14 | Low | CONFIRMED (injected throw), PLAUSIBLE trigger | `js/engine.js:11697-11719` | An exception inside `api.open` is not caught: the button stays `aria-busy`, the camera stream asked for in the click keeps running, and the rejection is unhandled |
| SR-15 | Low | CONFIRMED | `js/engine.js:11735` | The shortcut is in `aria-keyshortcuts` only, not in the box's description as the plan says, and a read-only box (no button) still announces it |
| SR-16 | Low | CONFIRMED | `js/engine.js:11730`, `js/camera.js:49` | Small targets: the × is 22×24 px; the Scan button with REDCap's `btn-xs` and the inline `line-height:1.2` is about 18 px tall |
| SR-17 | Low | CONFIRMED (code) | `js/camera.js:125-131,368-372` | The stand-in dialog (no `showModal`, iOS before 15.4) keeps no focus inside: Tab leaves it, the page behind is not inert, Escape works only while focus is inside |
| SR-18 | Low | PLAUSIBLE | `js/engine.js:11695` | Focus goes back into the box after every close, which raises the phone keyboard over the verdict line and the form, also after a close caused by hiding the page |
| SR-19 | Low | PLAUSIBLE | `js/camera.js:20,27` | A survey embedded in another site without `allow="camera"`, or a server sending `Permissions-Policy: camera=()`, gets "Allow the camera for this site in the browser settings", which cannot help |
| SR-20 | Low | PLAUSIBLE | `js/scanner.js:156-180` | A photo is decoded at full size before it is scaled to 2,560 px; a 50 to 200 MP gallery photo needs hundreds of MB on a low-end phone |
| SR-21 | Low | CONFIRMED (code) | `js/scanner.js:251-256` | A photo picked while the reader is still loading is dropped ("Try again in a moment"); the person has to take or pick it again |
| SR-22 | Low | CONFIRMED (code) | `tools/vendor.cjs:135-158` | `vendor.cjs --check` checks the files against `VENDOR.json`, which the same tool writes; a hand-edited `zxing-reader.js` with a regenerated `VENDOR.json` passes, and the pin file holds no per-file hash |
| SR-23 | Low | CONFIRMED | `.gitattributes:39` | `/*temporal*` matches only the module root: `pages/temporal_camera_spike.php` and `js/temporal_camera_spike.js` would be in `git archive` once committed (the package check would then fail the build), though the spike page's header says `.gitattributes` keeps it out |
| SR-24 | Low | CONFIRMED | `tests/scanner_dom_js.cjs:367-373` | "The field's check runs on the scanned value" passes on a configuration error: the page has no defaults, the rule fails with "Unknown algorithm", and `/verified\|ID/i` matches "Val**id**ator" |
| SR-25 | Low | PLAUSIBLE | `js/engine.js:4254-4280` | The scanner writes `el.value` directly, so a code longer than the box's `maxlength` (REDCap's `@CHARLIMIT`) goes in |
| SR-26 | Info | CONFIRMED | plan sections 2, 4, 5 | Plan and build differ in places (list below) |
| SR-27 | Info | CONFIRMED (Chromium) | `js/scanner-worker.js` | A page `<meta>` CSP does not reach the worker, whose policy comes from the worker script's own response headers |
| SR-28 | Info | CONFIRMED | engine messages | HTML in a payload is not echoed raw by any engine message (checked); REDCap's own live piping of the value elsewhere on the page was not checked |
| SR-29 | Info | CONFIRMED (code) | `UniversalValidator.php` `buildClientConfig` | `formReadOnly` is computed only when a rule on the page returns values, so on read-only and locked forms the button depends on REDCap disabling the inputs |
| SR-30 | Info | CONFIRMED (code) | `js/engine.js:11740-11744` | Alt+Down Arrow is also Chrome's key for the autofill list, jQuery UI autocomplete's "next" key (it does not check Alt), and macOS's "end of paragraph" in a textarea |
| SR-31 | Info | CONFIRMED (code) | `config.json` sub-setting `camera-scan-hide` | The dialog checkbox shows on every rule type and is ignored on all but Single value and Pooled |
| SR-32 | Info | CONFIRMED (code) | `php/AnnotationRules.php` (`validateConfig`) | A typo in `"scan"` turns the whole rule into a configuration error, so every check on the field stops for an input aid; the plan rejects that trade-off for separators but accepts it here, as for `suggestFix` |

## Evidence and fixes

### SR-1 (High): the neighbouring tube's code goes into the field

Scenario: a phlebotomist aims at one cryovial in a rack. The aiming frame (`js/camera.js:52`) covers the centre, but the decoder gets the whole frame (`frame()` at `js/camera.js:318`), asks for one symbol (`maxNumberOfSymbols: 1`, `js/scanner-worker.js:61`) and takes a 2D code on its first read (`js/scanner.js:229`). On a phone held upright, `object-fit: cover` (`js/camera.js:51`) also hides about a third of the 16:9 frame from the screen, and the decoder still reads that part.

Evidence:

- Node, vendored decoder, 1920×1080 frame, Data Matrix `FC3-0179J` in the centre and QR `FC1-0589C` at the top left: the result is `FC1-0589C` (QR). The QR detector runs before the Data Matrix one, so position does not matter.
- Chromium, stand-in form, a 1280×720 scene with the same Data Matrix in the aiming frame and a smaller QR in the top-left corner: the field received `FC1-0589C` and the dialog closed. The check then says "ID verified", because the neighbour's ID is a valid ID.

Fix: ask for up to 8 symbols with their positions (the phase 3 worker draft already returns `x`, `y`, `w`, `h`), map the aiming frame to frame pixels (allowing for `object-fit: cover`, the mirror and digital zoom), keep only codes whose centre lies inside it, and refuse with "Two codes are inside the frame. Move closer so only one is inside." when two distinct ones remain. Draw the aiming frame from the same numbers so the screen and the decoder agree. Cost: about 50 lines and a two-code corpus scene.

### SR-2 (High): lookalike and invisible characters pass the check

`clean()` removes C0 controls and trims spaces and line feeds only. The check folds Unicode dashes (`‐‑‒–—―−`) to `-` and trims JavaScript white space before it judges, so the verdict passes, while REDCap stores the raw string.

Evidence (fake DOM, `iso7064_mod37_36` rule with the page defaults, scanned as a QR code):

| Payload | Stored value | Verdict |
|---|---|---|
| `FC1‐0589C` (U+2010) | U+2010 kept | ID verified |
| U+FEFF then `FC1-0589C` | BOM kept | ID verified |
| `FC1-0589C` then U+00A0 | NBSP kept | ID verified |
| `FC1-0589C` then U+2028 | line separator kept | ID verified |
| U+200B, U+202E, U+0085 | kept | refused as "a character that is not allowed" |

`Logic::lookupKey` (`php/Logic.php:1827`) gives `=fc1-0589c` for the plain ID but `=fc1‐0589c`, `=﻿fc1-0589c` and `=fc1-0589c ` for the variants, so `@UVUNIQUE` finds no earlier record with the plain ID, and an export joined on the ID misses the row. A label whose text came from Word or Excel, which turn `-` into an en dash, is enough; no attacker is needed. Typed and pasted values have the same gap, but the camera makes it routine.

Fix: in `clean()`, fold the same dash set the checks fold to `-`, drop format characters (U+200B to U+200F, U+202A to U+202E, U+2060 to U+2069, U+FEFF), turn U+00A0, U+0085, U+2028 and U+2029 into a space or a line feed before the trim; or refuse any character outside printable ASCII unless the rule's pattern names one. Cost: 10 lines and a table of cases. Consider the same folding for typed values in the engine, as a separate change.

### SR-3 (High): the photo path loses the photo on Android

`photoBtn` clicks the hidden file input (`js/camera.js:359`). On Android with `capture="environment"`, Chrome hands over to the camera app and the page becomes hidden; `visibilitychange` closes the dialog (`js/camera.js:374`), and `close()` removes every listener, the file input's `change` included. When the photo comes back, nothing reads it.

Evidence: a fake-DOM probe (press with the camera refused, Use a photo instead, page hidden, page visible, file `change`) ends with the dialog gone and the field empty. On a device this is PLAUSIBLE, not tested: Chrome on Android normally fires `visibilitychange` when another app takes the screen, while iOS shows its camera picker inside Safari. This is the route the plan offers whenever the live camera is refused, and the participant on an old Android phone is the person most likely to need it.

Fix: while the file chooser is open (set on the photo click, cleared on `change`, on `focus` back to the window, or after a time limit), a hidden page stops the stream but keeps the dialog and its listeners; the phase 3 draft's `pause()`/`resume()` in `camera.js` fit this. Cost: about 15 lines and a test.

### SR-4 (Medium): a camera left running after Close

`switchCamera()` stops the current stream and calls `start()`. A second press while the first request is pending stops nothing (the stream is already `null`), so two requests are in flight; `attach()` keeps whichever resolves last and never stops the one it replaces. Probe: two clicks on Switch camera, then Close: tracks stopped `[true, false, true]`. The camera light stays on until the page closes, against the plan's privacy promise.

Fix: in `attach()`, stop any stream already held; give each request a number and stop a stream whose number is not the latest; disable Switch camera while a request is pending. Cost: 6 lines and a test.

### SR-5 (Medium): two dialogs at once

`m.busy` is per field (`js/engine.js:11671`). Before the scripts load there is no modal, so a second button can be pressed. The probe and Chromium agree. Each shows two `getUserMedia` calls, two dialogs open (`[true, true]`), each titled for its field. On phones the second request for the same camera often fails with `NotReadableError`; on desktops both run.

Fix: a page-level busy flag in `QRID_scanOpen`, or `camera.open` refusing while another dialog is open. Cost: 3 lines.

### SR-6 (Medium): decode cost per frame

`FRAME_MAX` is 1920 (`js/camera.js:33`), the request asks for 1920×1080, and the second look draws the centre half back at full frame size (`js/camera.js:325`), so both views decode about 2 megapixels. Node timings with the vendored decoder (`tryHarder`, one symbol), frames with no code:

| Frame | Flat grey | Textured (noise) |
|---|---|---|
| 1920×1080 | 46-50 ms | 242-504 ms |
| 1280×720 | 21-24 ms | 121-216 ms |
| 960×540 | | 78-125 ms |
| 640×360 | | 38-56 ms |

Camera frames are textured. The plan's own estimate puts phones at 3 to 5 times a desktop, so a phone may manage one decode every 1 to 2.5 seconds while the worker runs flat out between 80 ms pauses. Each frame also costs a 1920×1080 `drawImage` and `getImageData` (8 MB) on the main thread.

Fix: cap the whole-frame view at 1280 px (or 960) and decode the centre crop at its own size or 1280 px, whichever is smaller; measure both in phase 0. Later: hand frames over as `ImageBitmap` (`createImageBitmap(video)`) and read pixels in the worker. Cost: 5 lines plus phase 0 measurements.

### SR-7 (Medium): the CSP case downloads the decoder twice, on every press

In Chromium with `Content-Security-Policy: script-src 'self' 'unsafe-inline'` sent on the worker script, the worker answers `{type: "failed", error: {name: "RuntimeError", message: "Aborted(CompileError: WebAssembly.instantiate(): ... 'unsafe-eval' is not an allowed source ...)"}}`. The emscripten loader wraps the `CompileError`. `decoder()` compares `err.name === 'CompileError'` (`js/scanner.js:112`), so it falls back to the page, loads `scanner-worker.js` and the reader as page scripts and fetches the `.wasm` again (the page's resource list shows the second fetch). `decoderLoading` is reset on failure (`js/scanner.js:115`), so the next press repeats both. The suite's fake worker posts the name `CompileError` (`tests/scanner_dom_js.cjs:700-713`), so its check "no second try in the page" holds only for the fake.

Fix: test `/CompileError/` against name and message, and remember a blocked decoder for the page visit. Cost: 3 lines; make the fake post the real `RuntimeError`.

### SR-8 (Medium, PLAUSIBLE): a slow link downloads the decoder twice

The worker posts `ready` only after fetching and compiling the 946 KB `.wasm` (`js/scanner-worker.js:37-53`), and the page kills it at 20 s (`js/scanner.js:60`). At 400 kbit/s the download alone takes about 20 s. The page decoder then starts the same download from the beginning, on the main thread, with no time limit. A survey participant on a weak mobile signal is the likely case.

Fix: have the worker post `alive` as soon as its script runs and limit only that; or fetch the `.wasm` once in the page and transfer the `ArrayBuffer` to the worker. Cost: 10 lines.

### SR-9 (Medium): English only

The button text, its accessible name and title, the dialog strings, the camera messages and the cleaning refusals are literal English in `engine.js`, `camera.js` and `scanner.js`. The module's rule messages follow REDCap's Multi-Language Management on surveys (`message` maps), and the plan offers the button on surveys by default (D3). Fix: send the strings in the page config from the message catalog, with the English text as the default. Cost: medium (a catalog block, the page config key, a test).

### SR-10 to SR-25 (Low)

- **SR-10.** Probe: with the box disabled while the dialog is open and a QR in view, 10 status writes and 10 decodes in one second; with a code holding a line break in view, 11 writes. Each write replaces the text node of a `role="status"` region, which some screen readers announce again. Mutant S4 (remove the `editable()` check before the write) survives, so the CHANGELOG's line "a box locked while the dialog is open" has no test behind it. Fix: write the status only when its text changes; stop the loop, or close, when the box stops being editable. Cost: 5 lines and a test.
- **SR-11.** Probe: press, hide the page before the scripts load; the dialog then opens and its track runs on the hidden page. Fix: `camera.open` checks `document.visibilityState` and does not start, or closes at once. Cost: 2 lines.
- **SR-12.** Fix: after a read, put "Read FC1-0589C" in the engine's note under the button (already a `role="status"` region) once the dialog has closed. Cost: 3 lines.
- **SR-13.** Probe: a worker that answers `ready` and then never answers a decode; one decode is sent and the status stays "Point the camera at a code" for good. Fix: a limit per decode (say 5 s) that restarts the worker or says the reader stopped. Cost: 10 lines.
- **SR-14.** Probe: `camera.open` replaced by a function that throws; `aria-busy` stays `true`, the last track is not stopped, one unhandled rejection. A real trigger would be a `showModal()` that throws. Fix: wrap `api.open` in `try`, and on a throw run the same branch as a failed load. Cost: 4 lines.
- **SR-15.** Fix: a visually hidden "Alt+Down Arrow opens the camera scanner" span added to the box's `aria-describedby` list, and both removed in `QRID_scanSync` while the button is hidden. Cost: 8 lines.
- **SR-16.** Measured in Chromium: × 22×24 px, Close and zoom buttons 36 px tall. The Scan button measured 22 px on the stand-in page, which has no Bootstrap; REDCap's `btn-xs` (12 px font, 1 px padding) with `line-height:1.2` gives about 18 px. Both pass WCAG 2.5.8 only through its spacing exception, and are small for gloved fingers. Fix: `min-height:24px` on the button (44 px under `(pointer: coarse)`), padding on the ×. Cost: 2 lines of CSS.
- **SR-17.** Fix: mark the page's other top-level children `inert` while the stand-in is open, or loop Tab between the first and last control, and listen for Escape on `document`. Cost: 15 lines.
- **SR-18.** Fix: on a coarse pointer, return focus to the button (or the box with `preventScroll` and no keyboard, which is not portable); skip the focus after a close for `hidden`. The plan asks for focus in the box, so this needs a decision. Cost: 3 lines.
- **SR-19.** Fix: before the request, read `document.permissionsPolicy` or `document.featurePolicy` (`allowsFeature('camera')`) and `window.top !== window`, and say "This page is inside another site that does not let it use the camera. Use a photo, or open the survey in its own tab." Cost: 10 lines.
- **SR-20.** Fix: read the size first (`new Image()` and `decode()`), then call `createImageBitmap(file, {resizeWidth, resizeHeight, imageOrientation: 'from-image'})`. Cost: 10 lines.
- **SR-21.** Fix: keep the last photo and read it when the reader is ready. Cost: 4 lines.
- **SR-22.** The plan (section 4) says CI fails "when the vendored files differ from what the tool would write"; CI checks only that they match `VENDOR.json`. Fix: put each file's sha256 in `tools/vendor_pins.json`, the reviewed pin, and have `--check` compare against it; or run the download mode in a weekly CI job. Cost: 10 lines.
- **SR-23.** `git check-attr export-ignore` gives `unspecified` for `pages/temporal_camera_spike.php` and `js/temporal_camera_spike.js`, `set` for a root `temporal_x.php`. Fix: `**/temporal_* export-ignore`. Cost: 1 line.
- **SR-24.** With the page defaults added (as `tests/page_defaults.json` gives other DOM suites), the same scan shows "ID verified"; without them it shows "Validator configuration error: Unknown algorithm" and the check still passes. Fix: boot with the defaults and match "ID verified". Cost: 2 lines.
- **SR-25.** Fix: refuse a code longer than `input.maxLength` when that is positive, with a sentence that names the limit. Cost: 3 lines.

### SR-26 to SR-32 (Info)

- **SR-26, plan and build.** (a) The plan leaves the button off when `getUserMedia` is missing; the build shows it, with the photo path, and the CHANGELOG says so. (b) The plan names `tools/vendor_zxing.cjs`; the tool is `tools/vendor.cjs`. (c) "Continuous focus ... offered when `getCapabilities()` lists it" is not built; no `focusMode` is applied. (d) The plan removes the GS character from GS1 payloads; the reader's default `textMode` is `HRI`, so a GS1 symbol comes back as `(01)...(17)...` with no GS, and `clean()` keeps the parentheses. (e) `engine.min.js` grew by 5,441 bytes (1,884 gzipped), against "about 3 KB". (f) The plan says the shortcut is named in the box's description (SR-15).
- **SR-27.** In Chromium a page `<meta>` CSP without `'wasm-unsafe-eval'` still lets the worker compile the decoder; a CSP header on the worker script blocks it. INSTALL should say that the header on static files is what matters.
- **SR-28.** Payloads `<img src=x onerror=alert(1)>`, `FC1-0589<b>C</b>` and `"><svg onload=alert(1)>`, scanned into single fields with three rule shapes (default, `suggestFix`, a pattern that admits `<` and `>`): no element's `innerHTML` held the payload. The engine's own messages are safe. REDCap's live piping of the field into labels elsewhere on the same page was not checked; refusing `<` and `>` in `clean()` would close that question for ID fields at no cost.
- **SR-29.** No change asked; record it in the live run sheet (read-only rights, a locked form, a completed survey response).
- **SR-30.** `preventDefault` stops the autofill list and the caret move; jQuery UI also moves its menu, since the scanner's listener does not stop the event. Ontology (BioPortal) fields use a hidden input of the field's name, so they get no button.
- **SR-31.** Consistent with `suggest-fix`, which has no branching logic either.
- **SR-32.** Recorded for the docs: "a value of `scan` other than the four switches the rule off".

## Surviving mutants

67 mutants (18 killed, 49 survived), run with `scanner_dom_js` and `scan_decoder_js` (browser files) or `code_scanner_php`, `hook_php`, `registry_php` and `annotation_php` (server files). Killed: E1, E5, E15, E20 to E23, C7b, C23, C26, S19, S20, P3, P6, P7, P22, P24, P26. Survived:

| Mutant | Change | What it shows |
|---|---|---|
| E2 | `QRID_scanEditable` ignores `UV_LOCKED` | the write-once lock is tested only through `readOnly` |
| E3 | ignores `aria-readonly="true"` | untested |
| E8 | Ctrl+Alt+Down and Meta+Alt+Down open the scanner | modifier guard untested |
| E9 | only `key === "ArrowDown"` | legacy `Down` and keyCode 40 untested |
| E14 | no `QRID_scanSync()` at press | the re-check at press time untested |
| E18 | `exact` false in the write | "007" over "7" untested |
| C2 | listeners not removed on close | `document` and `window` listeners leak per dialog, holding the 8 MB canvas |
| C6 | no cap of 8 on the crop zoom | equivalent today (4 × 2 = 8) |
| C7 | `FRAME_MAX` 99999 | the 1920 cap is untested (the fake video is 1280×720) |
| C9 | `visibilitychange` closes on `visible` too | only `hidden` is tested |
| C13 | Switch camera shown after close | untested |
| C17 | `Esc` (old Edge) not handled | untested |
| C18, C18b | no `playsinline` attribute or property | iOS full-screen video, a plan requirement, untested |
| C19, C19b | no `muted` attribute or property | iOS autoplay requirement untested |
| C20 | no `aria-describedby` on the dialog | untested |
| C22 | no `touch-action:none` | pinch would zoom the page; untested |
| C24 | `video.srcObject` not cleared on close | untested |
| C25 | torch state not reset on a new track | untested |
| C27 | a refused torch keeps the Light button | untested |
| C28 | a non-promise `stream` passed to `start()` | untested |
| S2 | one read history for both views | the per-view history is untested |
| S3 | an empty frame does not reset the 1D count | "two reads in a row" is not enforced by any test |
| S4 | no `editable()` check before the write | see SR-10 |
| S9 | worker start limit 5 ms | the limit is untested (the fake answers in 1 ms) |
| S15 | centre look also at 4× zoom | untested |
| S17 | no shortening of "Replaces ..." | untested |
| S18 | refused code leaves the read counts | untested |
| S21 | photo bitmap not closed | memory release untested |
| S22 | `step()` runs after the camera stopped | untested |
| S23 | no `audio.resume()` | the iOS suspended-context path is untested |
| S24 | a failed decoder load is cached | retry on the next press untested |
| S25 | "not available" not shown when the reader failed before the camera opened | untested |
| W1 | `locateFile` returns the default path | nearly equivalent while `wasmBinary` is given; the CDN guard rests on `wasmBinary` alone |
| W3 | invalid symbols accepted | untested |
| W4 | `maxNumberOfSymbols: 255` | untested (see SR-1) |
| W5 | `tryHarder: false` | the corpus reads without it; the cost of `tryHarder` is not measured against a gain |
| W6 | `credentials: 'omit'` | untested |
| W7 | a failed worker init is cached | untested |
| P5 | mixed rule types allowed up to two | equivalent: `Branching` turns mixed types into a configuration error first |
| P9 | `..` allowed in an asset path | the regex admits `js/../x`; untested |
| P9b | non-ASCII separators allowed in `code_scanner.json` | untested |
| P13 | fields of other instruments counted | equivalent for buttons (the page has no such box); untested |
| P15, P15b | project flag read as `true` or `'1'` only; system flag as `true` only | the `1` and `'true'` forms are untested |
| P23 | a non-array rule reaches `fields()` | defensive code, untested |
| P25 | no `null` check of `CodeScanner::assets()` in `scanButtons` | wiring untested (PHP 8 warns, the page then drops the incomplete block) |
| P27 | no `$pid === null` guard | untested |

## Phase 3 draft (live worktree, read only)

Read between 19:56 and 20:01 while another session was editing it; the files changed during the read, so treat these as notes for that session, not verdicts.

- **P3-1.** Single mode still decodes one symbol (`dec.decode(img, 1)`), so SR-1 stands for single fields. The draft worker now returns each code's centre and size, which makes the aiming-frame filter cheap.
- **P3-2.** Multiple mode takes every confirmed code in a frame, in reading order, including codes outside the aiming frame ("the camera may see the next rack's tubes too"). The `expectedIds` stop caps it, but a pooled rule without `expectedIds` takes whatever is in view, for example the next participant's row of tubes. Suggest the aiming-frame filter in multiple mode too, with a setting or a "whole picture" button for reading a rack at once.
- **P3-3.** SR-4 remains: `attach()` now stops a stream that arrives while paused or closed, but not one that replaces another.
- **P3-4.** SR-3 remains: `visibilitychange` still closes. The new `pause()` and `resume()` are what the photo path needs.
- **P3-5.** Enter becomes the separator only in a pooled box that has a scan button. A project that hides camera buttons (`"scan":false`, the project setting, the system setting) keeps "Enter saves the form" for its hand-held scanners. That ties a keyboard behaviour to a camera setting; suggest its own rule key or setting. `QRID_scanEnter` fires `input` but not `change`.
- **P3-6.** At 19:56 `step()` still read the decoder's new array result as one result, so an empty frame (`[]`, which is truthy) became "That code holds no text" on every frame. The 20:00 version rewrote `step()`, `seen()` and the photo path for arrays; the suites should cover an empty array from the worker.

## Cheap enhancements

1. Only codes inside the aiming frame count, with a "two codes in the frame" message (SR-1).
2. After a single-mode replace, a line under the box for a few seconds: "Replaced FC1-0589X with FC3-0179J. Undo." The plan's D4 replaces without a confirm, and nothing else brings back the old value.
3. A `formats` list in the worker: QR, Micro QR, Data Matrix, Aztec, PDF417, Code 128, Code 39, Code 93, EAN/UPC, ITF. Leaving out MaxiCode, DX film edge, Codabar and the DataBar family cuts false reads and decode time; Codabar can come back if a lab uses it.
4. After 10 empty frames, decode every 300 ms instead of every 80 ms, to save battery.
5. `focusMode: 'continuous'` where `getCapabilities()` offers it, and tap to focus (`pointsOfInterest`) where supported.
6. Keep the chosen camera's `deviceId` for the page visit, as the zoom is kept.
7. Write the status line only when its text changes (SR-10).
8. Refuse `<` and `>` in codes (SR-28).
9. Decide before the press whether the camera is allowed at all (SR-19) and offer only the photo when it is not.
10. A `scan` row in the live run sheet for an iframe survey, a server with `Permissions-Policy: camera=()`, a CSP header on `.js` files, and an Android photo from the camera app (SR-3, SR-7, SR-19, SR-27).

## Scratch artefacts

Not in the repository, and lost when the scratchpad is cleared: the probe scripts (`tests/temporal_review_probes.cjs`, `temporal_review_p6.cjs`, `temporal_review_xss.cjs`, `temporal_review_decoder.cjs`), the PHP Unicode probe, the mutant runner (`mutants.cjs`, 67 mutants) and the two-code scene, all under the session scratchpad's `snap/` copy.
