# Camera scan, phase 0 spike: run sheet

Plan: `reports/camera-scan-plan-2026-12-04.md`: Part A section 7, phase 0, and Part B section 16, phase B0 (the upload test). Written 2026-12-04.

The spike answers, on the real server and real devices, what the plan cannot settle from a desk: whether the server serves the decoder, whether its headers allow WebAssembly and the camera, what each camera offers (resolution, zoom, torch), and how fast and how often each kind of code reads. It also tries the path document capture will use to put a file into a File Upload field: REDCap's own upload dialog, filled in by a script. Nothing in it changes how the installed module works: it adds files that no form loads. Only the upload test stores anything, a one-page test file in the test record you name, through REDCap's own dialog.

## What was checked before this sheet

- `node tools/vendor.cjs` downloaded zxing-wasm 3.1.8 from npm, matched its sha512 integrity, and checked the `.wasm` against the sha256 the script was built for. `node tools/vendor.cjs --check` passes.
- `node tools/temporal_zxing_smoke.cjs` decoded six generated QR images offline with the vendored files and made no network request. Two far-away codes failed at 1× and read once the centre half of the frame was enlarged 2× (the plan's digital zoom).
- The spike page, run on a local static server in Chromium: decoder ready in 83 ms, `.wasm` hash matched, a QR read from a chosen picture, no request outside the page's own server. The browser pane has no camera, so the live camera is untested until this run.
- Every code on the test label sheet decodes when rendered: QR at 30, 15 and 8 mm, Data Matrix at 10 and 6 mm, Code 128, Code 39, EAN-13 and the rack of eight.
- The release check refuses the two spike files from the package and accepts `js/vendor/zxing-wasm/`.
- The upload test, run against a stand-in for a REDCap form (`tools/temporal_fake_redcap_form.html`, not REDCap): it opens the form in a frame, puts a generated PDF or JPEG into the dialog's file box, starts the upload, sees the field take a document id, shows the stored name, and the reload check works. The test PDF, written by the plan's own small PDF writer, opens without repair in pypdf (strict), MuPDF and poppler. Only REDCap itself can confirm the rest.

## 1. Put the files on the server

Either deploy `universal_validator_v2.5.0+camera-spike.zip` like any release (it is the v2.5.0 release with the spike files added; unzip it into `modules/` and enable v2.5.0 if the server still runs an older version), or copy these into the module's folder on the server that hosts pid 149 (the folder named after the module and its version, under `modules/`), keeping the paths:

```text
js/vendor/zxing-wasm/zxing-reader.js
js/vendor/zxing-wasm/zxing_reader.wasm
js/vendor/zxing-wasm/LICENSE-zxing-wasm.txt
js/vendor/zxing-wasm/LICENSE-zxing-cpp.txt
js/vendor/zxing-wasm/NOTICE.md
js/vendor/zxing-wasm/VENDOR.json
js/temporal_camera_spike.js
pages/temporal_camera_spike.php
```

Print `docs/testbed/camera-scan-test-labels.html` at 100% (no "fit to page"). Real labels help too: an ID-minter QR sheet, a cryovial with a Data Matrix, a tube with a Code 128 label, a medicine box.

## 2. Open the spike page

1. Sign in to REDCap and open project 149.
2. Open the module's Validation scan page from the project menu. It does not matter whether the scan itself is available.
3. In the address bar, replace `page=pages%2Fscan` with `page=pages%2Ftemporal_camera_spike` and press Enter.

The page needs design rights in the project. On a phone, sign in to REDCap in the phone's browser first, then do the same.

## 3. On each device

Run the page on as many of these as you can, one result block per device:

| Device | Browser |
|---|---|
| Android phone | Chrome |
| iPhone | Safari |
| Windows laptop, built-in webcam | Chrome or Edge |
| Windows PC, USB webcam (if any) | Chrome or Edge |
| Mac (if any) | Safari |

On each one:

1. **Section 2, Response headers.** Paste the public survey link of any pid 149 survey into the box, then press Check headers.
2. **Section 3, Decoder.** Press Load decoder. It should end with `"ok": true` and `"wasmShaMatches": true`.
3. **Section 4, Live camera.** Press Start camera and allow the camera. Then:
   - read each code on the label sheet at a normal distance, at 1×;
   - hold the 8 mm QR and the 25 mm Code 128 at about 40 cm and read them at 1×, then at 2× and 4× (slider, buttons, or a two-finger pinch on the picture);
   - press Light if it is offered, and Switch camera if it is offered;
   - press Stop.
4. **Section 5, Photo.** On a phone, press Take a photo and photograph the 6 mm Data Matrix. On any device, press Choose a picture and pick a photo of a label.
5. **Section 8, Results.** Press Copy results and paste the block into the chat, saying which device and browser it came from.

## 4. The upload test (once, on a desktop, then once on a phone)

Project 149 needs a File Upload field. If it has none, add one to a test instrument in the Online Designer (for example `spike_file`).

1. In section 7, pick the field, type an existing test record, pick the event in a longitudinal project, and press Open form. The record's form opens inside the page. The block below it must show `"filePopUp": "function"` and `"uploadLinkShown": true`. If the field already holds a file, remove it with REDCap's own link in the frame first.
2. Press Upload test PDF. Answer REDCap's password prompt if your project has one. The block must end with `"ok": true`, a `docId`, and `shownName` equal to the file name. `dialogText` holds REDCap's own words about the size limit.
3. Press Reload form without saving. `keptWithoutSave` says whether REDCap stored the file at upload (`true`) or keeps it only when the form is saved (`false`).
4. Change the file name to something with accents and spaces (for example `Fiche de consentement é`), remove the file in the frame, and press Upload test JPEG.
5. Repeat steps 1 and 2 with a record name that does not exist yet (a new, unsaved record), and, if the project has a repeating instrument with a File Upload field, with instance 2.
6. Open REDCap's own record page in another tab and check what it shows for the field. Remove the test files afterwards, or leave them in the test records.

Then press Copy results in section 8 and paste them, as for the camera tests.

## 5. What the results decide

| Question | Read from | Settles |
|---|---|---|
| Does the server serve the decoder, with which type? | `decoder.wasmStatus`, `decoder.wasmContentType` | D11 (IIS mapping) |
| Is the `.wasm` the vendored one? | `decoder.wasmShaMatches` | packaging |
| Do the headers allow WebAssembly and the camera, on forms and surveys? | `headers.*.content-security-policy`, `permissions-policy` | the CSP risk in section 8 |
| Did anything load from outside the server? | `outsideRequests` (must be empty) | the CDN risk |
| What does each camera offer? | `camera.settings`, `camera.capabilities.zoom`, `torch`, `focusMode` | D14 (camera zoom or digital zoom, iPhone zoom) |
| How fast and how reliably do codes read? | `reads[*].msSinceStart`, `decodeMs`, `how` | D8, the two-second target, the 1D webcam risk |
| Does the photo path work, and what file type does the phone give? | `photos[*].magic`, `found`, `decodeMs` | the photo fallback, HEIC handling |
| Is the native detector there? | `env.nativeBarcodeDetector`, `env.nativeFormats` | whether an Android fast path is worth adding later |
| What upload limits does the server report? | `env.server`, `uploads[*].dialogText` | E11 and section 13: the size check before upload |
| Does filling REDCap's dialog by script work, on forms, new records and instances? | `uploadForm`, `uploads[*].ok`, `fileSet`, `docId` | E11 (the upload path) |
| Is the chosen file name the stored name? | `uploads[*].fileName`, `shownName`, `shownTitle` | section 11 (name template and cleaning) |
| Does REDCap store the file at upload, or at form save? | `uploads[*].keptWithoutSave` | section 13 (what the dialog tells the person) |

## 6. Afterwards

Delete `js/temporal_camera_spike.js` and `pages/temporal_camera_spike.php` from the server. The `js/vendor/zxing-wasm/` files can stay; the release that ships the scanner brings the same files.
