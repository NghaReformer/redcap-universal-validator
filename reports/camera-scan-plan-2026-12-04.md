# Camera features: code scanning on `@UVALIDATE` and document capture on File Upload fields

Status: accepted 2026-12-04 with every default. Written against main 5be51a3 (v2.5.0). Phase 0 (the spike) is built and waits for device results; Part A phases 1 (the server side), 2 (one code: button, dialog, camera, reader, photo) and 3 (several codes into a pooled field) are built on branch `claude/qr-barcode-scanner-tag-bab86e`, not committed. Where a phase departed from this text, the text below says so.

Part A (sections 0 to 8) plans the QR and barcode scanner on `@UVALIDATE` fields. Part B (sections 9 to 16) plans document and photo capture into File Upload fields. Both share one camera component (section 9.4).

# Part A: scanning codes into `@UVALIDATE` fields

The request is a button beside a text field that opens the phone or computer camera, reads a QR code or a barcode, and puts the value into the field. A setting picks one code per field or several. It could be a new tag or a new `scan` parameter on `@UVALIDATE`, and the parameter on `@UVALIDATE` is wanted either way.

## 0. A stronger `@BARCODE-APP`

REDCap's own `@BARCODE-APP` tag lets the REDCap Mobile App read a barcode or QR code into a field with the device camera. It works in the Mobile App only. On a data entry form or a survey in a browser the tag does nothing, and a laptop or desktop webcam is never used. This feature does the same job in the browser, on any device with a camera, and adds what the app tag lacks:

| | `@BARCODE-APP` | `@UVALIDATE` with `scan` |
|---|---|---|
| Where it runs | REDCap Mobile App only | Data entry forms and surveys in the browser: phones, tablets, laptops and desktops |
| Cameras | Phone or tablet camera | Phone or tablet camera, laptop webcam, USB webcam; a photo from the device when the live camera cannot open |
| Codes per field | One | One, or several into a pooled field, with de-duplication, a running count, Undo last and a stop at `expectedIds` |
| Checks on the scanned value | None | The rule's check character and pattern, the moment the code lands; `blockSave` holds the save on a bad code |
| Hand-held USB or Bluetooth scanners | Not its concern | Enter from the scanner adds the next code to a pooled field instead of saving the form (phase 3) |
| Server audit | None | The save audit and the Validation scan check the saved value, as for a typed one |

The two tags can sit on one field. The Mobile App reads `@BARCODE-APP` and ignores the module; the browser shows the module's button. A project that collects data both offline in the app and online in the browser tags the field with both.

Two older external modules add a camera button to web forms. Neither covers what this plan needs:

- [unisante-user/Barcode-Scanner](https://github.com/unisante-user/Barcode-Scanner) (MIT, last change 2024-12) reads 1D codes only, with a 2.7 MB QuaggaJS bundle and one reader type per field. Its README lists Chrome on iOS as not working and false positives on poorly printed codes.
- [jrdevgit/REDCap-QRScanner](https://github.com/jrdevgit/REDCap-QRScanner) (MIT, last change 2020-08) reads QR codes only, with zxing-js, and needs a descriptive field to hold its camera list.

Neither reads several codes into one field, reads Data Matrix (the usual code on cryovials), or checks the scanned value against a check character.

## 1. Decision

Put the scanner on `@UVALIDATE` as a parameter, and add no new tag yet.

Build it as a `"scan"` key on `@UVALIDATE`, with no separate tag in this release. Build the scanner itself as its own page component (`js/scanner.js` plus a vendored decoder), so that a separate tag can reuse it later without rework.

Why the parameter wins:

1. **A scanned value needs a check.** A camera misreads 1D barcodes: a dropped bar, a partial read, a `0` read as `O`. The check character and the format pattern of an `@UVALIDATE` rule are what catch these. With the key on the rule, every scanned code goes through the rule's check the moment it lands in the field. A tag that only scans would put unchecked values into the record.
2. **`@UVALIDATE` already knows single or multiple.** Its `type` is `single` (one ID) or `pooled` (several IDs in one field, split by the pooled parser). The scan mode follows the type. A single rule scans one code and replaces the value, and a pooled rule scans many and appends. A separate tag would carry its own single/multiple setting, which could disagree with the rule's type: a "multiple" scan into a single-value rule fails every check, and a "single" scan into a pooled field wipes the pool. Tying the two removes that whole class of mistake.
3. **Every tag in the registry is a check.** `php/modes.json` gives each tag an evaluator, an audit path, Validation scan issue labels, Missing Data Code handling and `@UVJUSTIFY` behaviour. A tag that checks nothing has no answer for any of these. It would need a new kind of tag across the parser, the registry, the coverage tests (`tests/registry_php.php` makes every mode appear in config.json, the site, the message catalog and the engine's factory table), the docs and the site.
4. **Most study barcodes have a known shape.** Specimen tube labels, kit numbers, IDs printed by the companion ID minter (QR with an ISO 7064 check character) and GTINs on medicine boxes (`gs1` algorithm) all fit an `@UVALIDATE` rule.

A separate tag would earn its place for a field whose values have no fixed shape (free text in a QR code, a manufacturer lot number that varies by supplier), or for a team that wants a scan button on a `@UVUNIQUE` or `@UVEXISTS` field without any format check. If that need turns up after the live test, phase 6 (section 7) covers it, and the first choice there is to give `@BARCODE-APP` itself a scan button in the browser, behind a project setting, rather than to invent a tag. Projects built for the Mobile App already carry `@BARCODE-APP` on their barcode fields, so their data dictionaries would gain browser scanning with no change. A tag of the module's own (`@UVBARCODE`) is the fallback, needed only for several codes in a field without a check. It must not be called `@UVSCAN`, because "scan" already names the Validation scan (`pages/scan.php`, `js/scan.js`, `php/Scan/`) and the docs would then use one word for two things.

A field that needs a scan button today and has no known format can still use `@UVALIDATE={"algorithm":"none","pattern":"[A-Z0-9-]{4,40}"}`, which gets the button by default. The pattern sets the widest shape the field may hold.

## 2. What the person entering data sees

**The button.** A "Scan" button sits right of the text box (right of the textarea for a Notes field), like REDCap's own "Today" button beside a date. Its accessible name says what it does: "Scan a code into Specimen ID". The button is left off when:

- the field cannot be edited: `@READONLY`, a disabled input, a locked form, a form the user may only read (`config.formReadOnly`), or a `@UVWRITEONCE` lock;
- the page is not a secure context (plain http). On such a page the module writes one console note and the field keeps working as a typed field.

*As built (review 2026-12-04, SR-26 a):* a secure page whose browser has no `navigator.mediaDevices.getUserMedia` still shows the button. Its dialog says the browser cannot use the camera here and offers "Use a photo instead", which needs no camera interface.

**Typing stays free.** The button is an extra way in, never the only one, and it changes nothing about the text box:

- The box stays editable at all times. The module never sets it read-only, never masks or reformats what is typed or pasted, and never moves the caret or takes focus while the person types.
- The button sits outside the box and does not narrow it below its REDCap width. On a narrow phone screen it wraps under the box instead of squeezing it.
- The button is left out of the Tab order (`tabindex="-1"`), so a typist who tabs from field to field never stops on it, on forms that may now have a button on every `@UVALIDATE` field. A keyboard opens the scanner with Alt+Down Arrow while the text box has focus, the key that opens a picker on a combo box; the box names the shortcut in `aria-keyshortcuts` and in its description. Screen reader users also reach the button with their reading keys.
- A value typed or pasted is checked exactly as today. A scanned value goes through the same check, no stricter and no looser.
- Hand-held USB or Bluetooth scanners, which type the code like a keyboard, keep working. The one change is Enter in a pooled box (section 5).
- If the decoder fails to load, or the camera is refused, the box is untouched and the person types as before.

**Zoom.** The camera view has zoom on every device. A slider under the picture, buttons for 1×, 2× and 4×, and a two-finger pinch on the picture all set it (`touch-action: none` on the picture, so the pinch zooms the camera and not the page).

- Where the camera offers zoom (`track.getCapabilities().zoom`, present in Chrome on Android on most phones and Chrome on desktop since version 87), the module uses it with `applyConstraints({advanced: [{zoom}]})`. On a phone with a telephoto lens this is real optical detail.
- Where it does not, the module zooms digitally. The picture is scaled up around its centre, and only the matching centre crop of each frame goes to the decoder, enlarged so the bars of a small code are wide enough to read. Digital zoom adds no detail, but it lets the person aim at one code among many and cuts the decode time. Whether iPhone Safari offers camera zoom is not documented: a WebKit request for it ([bug 253646](https://bugs.webkit.org/show_bug.cgi?id=253646), 2023) shows no resolution, so the module tests for it on the device and phase 0 records what current iPhones do.
- The zoom level is kept for the rest of the page visit, so the second and later scans open at the same zoom.

**Pressing the button** opens a dialog with the live camera picture, an aiming frame, one status line and these controls: Close (or Done), Switch camera (when the device has more than one), Light (when the camera offers a torch), and "Use a photo instead". The camera is asked for inside the button's click handler, which iOS requires.

**Which camera.** The request asks for `facingMode: {ideal: "environment"}` at an ideal 1920×1080, never `exact`, which fails on a device without a back camera. A phone or tablet therefore opens its back camera, and a laptop or desktop opens its webcam. A webcam faces the person, so its picture is shown mirrored, as in a video call, to make aiming natural; frames go to the decoder unmirrored. Continuous focus and the torch are offered only when `track.getCapabilities()` lists them; zoom is always offered (below). *As built (SR-26 c):* `focusMode: "continuous"` goes to the camera in the same request as the zoom and the light, since each request replaces the one before. Switch camera stops the running track before it opens the next one. On a desktop, "Use a photo instead" opens a file picker for a saved picture.

**Webcams and 1D barcodes.** Most laptop webcams are fixed-focus 720p. They read QR and Data Matrix codes well, but a small 1D label, such as Code 128 on a tube, often fails at that resolution. The docs say so and recommend QR or Data Matrix labels for desktop scanning, and a hand-held scanner for racks of tubes.

**One code (`type` single).** The first confirmed read stops the camera, closes the dialog and puts the code into the field in place of what it held. The dialog title names the current value ("Replaces FC1-0589C") so the person knows before scanning. The field's own check message then shows as it would after typing: green "verified" or red "typo?". Focus returns to the text box.

**Several codes (`type` pooled).** The camera stays on. Each new code is appended to the field at once, so nothing is lost if the dialog is closed by accident. The dialog lists the codes read in this session, newest first, with a count ("3 scanned", or "3 of 4" when the rule sets `expectedIds`). A code already in the field is not added twice; the status line says "Already in this field". "Undo last" takes the last appended code back out. A "Type a code" box in the dialog adds a code by hand for a label the camera cannot read, so the person need not close the dialog. When the count reaches `expectedIds` the camera stops and the dialog says so. Done closes it, and the field's pooled chips show the verdict for each member.

**Feedback per read.** The main signal is visual: the aiming frame flashes and the status line, a `role="status"` live region, reads the code out ("Read TB-0042, Code 128, 3 scanned"). A short beep follows (Web Audio, its context started inside the button's click so autoplay rules allow it). `navigator.vibrate` adds a buzz on Chrome for Android, the only browser that still has it. Sound and vibration are never the only signal.

**When the camera cannot open**, the dialog says why in plain words and keeps "Use a photo instead" on offer:

| What happened | What the dialog says |
|---|---|
| Permission refused (`NotAllowedError`) | Camera access was refused. Allow the camera for this site in the browser settings, or use a photo. |
| No camera (`NotFoundError`) | No camera was found on this device. Use a photo, or type the code. |
| Camera busy (`NotReadableError`) | The camera is in use by another app. Close it and try again. |
| Decoder blocked (`WebAssembly.CompileError`, a CSP without `'wasm-unsafe-eval'`) | Scanning is not available on this server. Type the code, or use a hand-held scanner. |
| No camera interface inside another app's built-in browser | This app's browser cannot use the camera. Open the page in Safari or Chrome, or use a photo. |

## 3. Configuration contract

### The `scan` key

**The button is on by default.** Every Text or Notes field with an `@UVALIDATE` rule gets a scan button without any key, in every channel (bare `@UVALIDATE`, `@UVALIDATE=verhoeff`, the JSON form, the Configure dialog). The key is there to turn it off, or to name the mode.

| Value | Meaning |
|---|---|
| absent | the project's default, which is on: one code on a `single` rule, several on a `pooled` rule |
| `true` | on, whatever the project's default |
| `false` | off for this field |
| `"single"` | on, one code. Allowed only on a `single` rule |
| `"multiple"` | on, several codes. Allowed only on a `pooled` rule |

```text
@UVALIDATE                                              button, one code
@UVALIDATE={"type":"pooled","expectedIds":4}            button, several codes
@UVALIDATE={"algorithm":"3736","scan":false}            no button
```

**Settings that change the default.**

- Project setting `camera-scan-hide-all`, "Camera scan buttons: hide them" (a checkbox, off by default, so buttons show). When ticked, only rules that say `"scan":true`, `"single"` or `"multiple"` get a button. A checkbox that turns the feature off is used because an unticked External Module checkbox reads as "not set".
- System setting `camera-scan-disabled`, "Camera scanning: turn it off on this server", for an administrator whose institution does not allow camera use in REDCap. It removes every button and the decoder files are never named to a page.
- The Configure dialog gets a checkbox on Single value and Pooled rules, "Hide the camera scan button on this rule's fields" (setting key `camera-scan-hide`), which writes `scan: false`. The keys start with `camera-` because `scan-` already names the Validation scan's settings.

**Upgrade note.** After the upgrade every existing `@UVALIDATE` field shows a button, and Enter in a pooled field adds a separator instead of saving the form (section 5). The CHANGELOG lists both under "Changed", with the project setting that hides the buttons and `"enter":"save"`, which keeps REDCap's Enter on a field.

**The key's other rules.**

- `"single"` and `"multiple"` exist so the tag reads as the request asked. They must agree with `type`. A disagreement is refused when the rule is saved, in `AnnotationRules::checkFragment`, which the dialog shares: `"scan":"multiple" needs a pooled field ("type":"pooled"): a single-value rule checks the whole value as one ID, so several codes in it would all fail. Use "scan":true or "scan":"single", or set "type":"pooled".`
- A strict JSON value, as with `suggestFix`: the string `"true"`, the number `1` or any other word is refused with a message that lists the four allowed values.

### Branches and channels

A field may carry several `@UVALIDATE` rules with different `when` conditions, and a dialog rule may share a field with a tag. The button belongs to the field, not to a branch, and "off" wins:

1. Any `@UVALIDATE` rule on the field, in any channel, with `"scan":false`: no button.
2. Otherwise, any rule with `true`, `"single"` or `"multiple"`: a button.
3. Otherwise, the project's default.

So one `"scan":false` on any branch hides the button, which is what a designer who writes it once expects. The scan mode still follows the field's type, which `Branching::conflictOf` already forces to be the same for every rule on the field ("mixed-type").

`scan` is deliberately not a `uniformBranchKeys` entry. A uniform key that differs between branches turns the whole field into a configuration error that checks nothing. A `"scan":false` on one branch would then switch off every check on the field, a large penalty for an input aid.

*As built (review 2026-12-04, SR-32):* for the same reason a wrong value of `scan` (other than `true`, `false`, `"single"` and `"multiple"`), or a word that does not fit the rule's type, is no longer a configuration error. It counts as `false`, and `CodeScanner::warnings()` gives the field an amber "configuration warning" line under the box on staff pages (`scanWarnings` in the page config; none on a survey). The rule's checks keep running.

### What phase 1 leaves out on purpose

- **No separator key.** The code is appended after a line break in a Notes field and after `", "` in a Text field. The pooled parser drops spaces, commas and line breaks before it splits (`QRIDPooledInit` `clean()`), so either works. *As built in phase 1:* the server picks the separator per field, the first of the field type's list in `php/code_scanner.json` (Text: `", "`, `" "`, `","`, `";"`, `"|"`; Notes: a line break, then the same) with no character in the keep set of any rule on the field (`keepChars`, the check characters, the literal separators of the patterns). No rule is refused for it: a refusal would switch the field's checks off for an input aid, and with the button on by default it would break rules that worked before the upgrade. A field whose rules keep every candidate gets no button, and `CodeScanner::fields` says why under `skipped`.
- **No formats key.** The decoder looks for every format it reads. Add `scanFormats` only if the live test shows false reads or slow decoding.
- **No extraction.** A QR code whose payload is a URL or a GS1 element string goes into the field as it is; the rule's pattern then refuses it. Pulling an ID out of a larger payload (a regex with a capture group, GS1 Application Identifiers) is a later option.

## 4. Decoder and browser research

Checked 2026-12-04. Browser support and iOS behaviour change often, so phase 0 measures them again on real devices.

### Native `BarcodeDetector` is not enough

The browser's own detector exists in Chrome on Android (since version 83, with Google Play Services) and in Chrome on macOS and ChromeOS. It is missing in Chrome and Edge on Windows and Linux and in Firefox. Safari 17 and later have it behind a flag that is off by default, and every iOS browser runs on WebKit, so no iPhone has it ([MDN compatibility data](https://github.com/mdn/browser-compat-data/blob/main/api/BarcodeDetector.json)). The users here are on iPhones and Windows desktops, where it would never run. It stays out of the first release; a later release may add it as a fast path on Android, gated on `getSupportedFormats()` and a field test.

### Decoders that can ship inside the module

| Library | Licence | Latest release | Formats | Size, raw (gzip) | Status |
|---|---|---|---|---|---|
| **zxing-wasm** (Sec-ant) | MIT; zxing-cpp inside is Apache-2.0 | 3.1.8, 2026-11-24 | QR, Micro QR, Data Matrix, Aztec, PDF417, Code 39/93/128, Codabar, ITF, EAN/UPC, DataBar | reader `.wasm` 946 KB (413 KB) + script 39 KB (13 KB) | Active |
| barcode-detector (Sec-ant) | MIT | 3.2.5, 2026-11-24 | Same engine behind the W3C `BarcodeDetector` interface | script 45 KB (15 KB) + the same `.wasm` | Active |
| @zxing/library + @zxing/browser | Apache-2.0, MIT | 0.23.0, 0.2.1 (2026) | QR, Data Matrix, Aztec, PDF417, 1D | `@zxing/browser` bundle 441 KB (112 KB) | Maintenance mode |
| html5-qrcode | Apache-2.0 | 2.3.8, 2023-04 | through zxing-js | 375 KB (108 KB) | Author takes no fixes |
| quagga2 | MIT | 1.14.1, 2026-11 | 1D only | 159 KB (44 KB) | Readers clash, false positives |
| jsQR, qr-scanner | Apache-2.0, MIT | 2021, 2022 | QR only | | Unmaintained |
| @undecaf/zbar-wasm | LGPL-2.1+ | 0.11.0, 2024-05 | No Data Matrix, PDF417 or Aztec | `.wasm` 239 KB (175 KB) + script 16 KB | Quiet since 2024; LGPL duties |

Commercial SDKs (Dynamsoft, Scandit, Scanbot) need licence keys and do not fit an MIT module.

**Choice: zxing-wasm 3.1.8, reader build, served from the module folder.** One engine gives the same reads on iPhone, Android, Windows and macOS. It reads Data Matrix and every 1D format a study label uses. Its licences fit the MIT module, with the Apache-2.0 text shipped in a `NOTICE`. It costs about 426 KB gzipped on the first press, then the browser caches it. The only recent speed figures come from a competitor's benchmark ([Dynamsoft, 2026-11-19](https://www.dynamsoft.com/codepool/benchmark-barcode-reading-javascript-zxing-wasm-dynamsoft-barcode-reader.html)): a median of 20 ms per image, and reads on 96% of QR and 98% of Data Matrix images but 61% of Code 128, on synthetic images. Phase 0 measures real labels instead.

### Loading it without a CDN

By default the 3.1.8 build fetches its `.wasm` from `fastly.jsdelivr.net`. The module must stop that before the first decode, or a form would contact an outside server:

```js
ZXingWASM.prepareZXingModule({
  overrides: { locateFile: (p, prefix) => p.endsWith(".wasm") ? WASM_URL : prefix + p },
  fireImmediately: true
});
```

`overrides` replaces the whole set at once. `wasmBinary` (an `ArrayBuffer` the module fetched itself) is the alternative. A DOM test fails if the scanner can reach any URL outside the module folder.

- **MIME type.** When the server does not send `application/wasm`, the loader logs a warning and falls back to `ArrayBuffer` instantiation, so the scan still works. Apache 2.4 maps `.wasm` already. IIS answers 404.3 for an extension it has no mapping for; on IIS the administrator adds the mapping (the install guide gives the `web.config` line).
- **CSP.** WebAssembly needs `'wasm-unsafe-eval'` or `'unsafe-eval'` in `script-src`. Of 20 public REDCap login pages checked, 8 send the same CSP, which allows `'unsafe-eval'`, `worker-src 'self' blob:` and `Permissions-Policy: camera=*`; 8 send no CSP; 3 set frame rules only. None blocks the decoder. The scanner still catches `WebAssembly.CompileError` and says so.
- **Worker.** Decoding runs in a same-origin Web Worker (`js/scanner-worker.js`), so the page and the camera picture stay smooth while a frame is decoded. `worker-src 'self'` allows it.
- **Pinning.** `tools/vendor_zxing.cjs` fetches the pinned npm release, checks the `.wasm` against the build's exported `ZXING_WASM_SHA256`, and copies the files and their licences into `js/vendor/zxing-wasm/`. CI fails when the vendored files differ from what the tool would write, as it does for `engine.min.js`. *As built (SR-26 b, SR-22):* the tool is `tools/vendor.cjs`, with its pins in `tools/vendor_pins.json`: the npm integrity hash and a SHA-256 for every file it copies. `node tools/vendor.cjs --check` compares the committed files with those pins offline, and `tests/vendor_check_js.cjs` shows it refuses a changed file.

### Decoder settings

`formats` limits the search; `tryHarder` stays on; `minLineCount` 2 asks for two matching scan lines inside one frame. On top of that, the scanner accepts a 1D code only when the same text and format come from two consecutive frames (D8). `readBarcodes` takes a `File`, so the photo path hands the picture straight to the decoder.

### Camera facts that shape the design

- HTTPS is required; outside it `navigator.mediaDevices` is undefined. A survey embedded in another site's iframe needs `allow="camera"` on that iframe.
- iOS needs `<video playsinline muted autoplay>` (without `playsinline` the video goes full screen) and `getUserMedia` called inside the click.
- iOS asks for camera permission again after a reload ([WebKit bug 280394](https://bugs.webkit.org/show_bug.cgi?id=280394), open). Stopping the stream when the dialog closes keeps the prompts to one per page.
- Apps that open links in their own browser (WKWebView) may or may not pass the camera through; the dialog then suggests Safari or Chrome.
- The photo input `<input type="file" accept="image/*" capture="environment">` opens the camera app on Android and iOS; desktops ignore `capture` and show a file picker. Photos are sharp and autofocused, often better than a live webcam frame.

## 5. Architecture

### Where each part goes

| Part | File | Change |
|---|---|---|
| Registry | `php/modes.json` | `scan` added to the `check` mode's `branchKeys` and, as built, `serverKeys` instead of `clientKeys`: the page gets the per-field answer (`scanFields`), never the rules' votes. `tests/gen_mode_registry.cjs` writes the engine copy; CI checks it. |
| Parser | `php/AnnotationRules.php`, `php/CodeScanner.php` | `scan` added to `JSON_KEYS`; strict read in `validateConfig`; type agreement in `checkFragment`, the validator the dialog shares. `CodeScanner` holds the value checks, the precedence and the separator choice; `php/code_scanner.json` its field types, separators and asset list. |
| Settings | `config.json`, `UniversalValidator.php` | `scan-hide` checkbox on check rules, mapped to `scan: false` beside `suggest-fix` (around line 9900); the project setting that hides the buttons and the system setting that turns scanning off; the `@UVALIDATE` action-tag description lists the key and says the button is on by default. |
| Page config | `UniversalValidator.php` | When a field on the page gets a button (section 3), the config gets a `scanner` block: the URLs of `js/scanner.js` and the decoder files, each with a `?v=` stamp as `engineUrl()` builds it. Pages with no button, and every page while the system setting turns scanning off, carry nothing new. |
| Button | `js/engine.js` | `QRID_scanButtons(config)` at boot: one button per field that the precedence in section 3 gives one, read from a per-field map the server writes (`scanFields`: field name to `single` or `multiple`), so the browser does not work the precedence out again; mode from the field's type; hidden when `QRID_cannotEdit` says so, the lock-made read-only state included (the lock's own exemption in `QRID_cannotEdit` must not show a button on a locked field). On press it loads `js/scanner.js` once. |
| Camera | `js/camera.js` (new) | Shared with Part B (section 9.4): the dialog shell (native `<dialog>` with `showModal()`, which keeps focus inside and closes on Escape), opening and stopping the camera, switching, torch, zoom, the camera error messages, and stopping on page hide. |
| Scanner | `js/scanner.js` (new) | The code scanner on top of `js/camera.js`: the frame loop, the confirmation of reads, the feedback and the write. Loaded on the first press only, with `js/camera.js`, so `js/engine.min.js` grows only by the button code (about 3 KB; as built 11.5 KB, 3.6 KB gzipped, with the Enter key, the warnings and the wording: SR-26 e). |
| Decode worker | `js/scanner-worker.js` (new) | Receives frames as `ImageData`, calls zxing-wasm, returns text and format. |
| Decoder | `js/vendor/zxing-wasm/` (new) | The pinned reader build, its `.wasm`, its licence files and a `NOTICE`, written by `tools/vendor.cjs`. Loaded on the first press only. |
| Packaging | `tools/package_rules.json`, `tests/package_contents_js.cjs` | The archive must hold the `.wasm`; a test fails when it does not. |
| Docs | README, `docs/USER_GUIDE.md`, `docs/action_tag_validation_examples.md`, site page, CHANGELOG | A "Scanning codes with the camera" section under `@UVALIDATE`. |

### Writing the value

The scanner writes through the engine's existing `QRID_writeReturned(name, text, true, true)`: `announce` true fires `input` and `change` as typing would, so REDCap marks the form changed and its own field validation runs; `exact` true keeps `007` as `007`; REDCap's `calculate()` and `doBranching()` run for the field. This is the path the values returned by `@UVRANGE` and `@UVEXISTS` already take, with its handling of read-only forms (`formReadOnly`), so the scanner does not write `el.value` itself. The engine's check for the field then runs from those events, as after typing.

### Handling the decoded text

A decoded code is untrusted input from a printed label anyone could make.

- It is written as a field value only, and shown in the dialog with `textContent`, never `innerHTML`.
- C0 control characters are removed. The GS character (0x1D) that separates GS1 fields is removed too; GS1 element strings are not parsed in phase 1 (section 3). *As built (SR-26 d):* the reader's default text mode (`HRI`) returns a GS1 symbol in its printed form, `(01)09506000134352(17)201225`, with no GS character, and the parentheses stay. A rule's pattern refuses such a payload in an ID field.
- *As built (review 2026-12-04, SR-2 and SR-28):* Unicode dashes become `-`; soft hyphens, zero-width characters, bidi controls, the BOM and C1 controls are dropped; other spaces become a plain space; the line and paragraph separators become a line break. A code holding `<` or `>` is refused. In single mode a code longer than the box's `maxlength` (`@CHARLIMIT`) is refused, and in multiple mode a code that would take the field past it (SR-25).
- A line break inside a code is refused in a Text field (a text box cannot hold one) and in multiple mode (it would split one code into two members). The status line says why.
- A code that contains the separator is refused in multiple mode for the same reason.
- A code longer than 1,000 characters is refused. An ID label is a few dozen characters; a long payload is a sign of the wrong code.
- A URL in a QR code is never opened or followed.

### Privacy

Camera frames stay in the browser. Nothing is uploaded, stored or logged; the module log gains no entry for a scan. The camera stops, and its light goes off, when the dialog closes, when the page is hidden (`visibilitychange`, `pagehide`) and when the code is read in single mode. The docs say so in a sentence an ethics committee can quote.

### Server side

No new endpoint, no new table, no server decoding. The save audit and the Validation scan see the saved value only, as for a typed value. The `scan` key travels in the rule from `getRules()` like `suggestFix` and `note`. If the rules the Validation scan fingerprints (`ScanService::fingerprintInputs`, `ScanPlanner::fingerprint`) still carry it, changing it restarts a scan in progress. Phase 1 traces this. The default is to accept it, as for `suggestFix`, since `fingerprint()` treats an unrecognised input as one that counts.

### Hand-held scanners and the Enter key (phase 3)

A USB or Bluetooth scanner types the code and then sends Enter. REDCap reads Enter in a text box as "save the form" (`dataEntrySubmit`, described at `QRID_guardDataEntrySubmit` in `js/engine.js`). In a pooled field this saves the form after the first tube of a rack. With `scan` set on a pooled rule, the engine turns Enter in that text box into the separator instead of a save. It does this from a capture-phase `keydown` listener on the field, before REDCap's handler. Enter in every other field, and the save buttons, keep REDCap's behaviour. A Notes field needs nothing: Enter already inserts a line break there.

*As built (review 2026-12-04, P3-5):* Enter no longer depends on the camera button. Every pooled Text field puts the separator on Enter, with or without a button (`"scan":false`, the project or system setting, a plain http page), because a project that hides the camera may still scan with hand-held scanners. The server sends the fields as `enterFields` (field name to separator, the one the button would use). A new rule key, `"enter"`, pooled rules only, takes `"separator"` (the default) or `"save"`, which leaves Enter to REDCap; the Configure dialog has the checkbox "Pooled only: Enter saves the form from this field" (`enter-saves`). A wrong value keeps REDCap's Enter, with a warning as for `scan`. The added separator fires `input` and `change`, as a scan does.

## 6. Decisions with defaults

Each has a recommended default. Say which to change.

| # | Question | Default |
|---|---|---|
| D1 | Tag, parameter or both | Parameter on `@UVALIDATE` now. For fields without a known shape, later: a browser button on `@BARCODE-APP` fields behind a project setting, then `@UVBARCODE` only if that is not enough. |
| D2 | Button per field or per branch | Per field, and `"scan":false` on any rule wins. Not a uniform key. |
| D3 | Surveys | Button shown on surveys too (participants scanning a home kit). The same key; no separate setting. |
| D4 | Single mode over an existing value | Replace without a confirm; the dialog title shows the value it replaces. |
| D5 | Multiple mode write timing | Append each code as it is read, with "Undo last", not on Done. |
| D6 | Enter key in a pooled field with `scan` | Becomes the separator (phase 3). After the review it does so in every pooled Text field, button or not, and `"enter":"save"` keeps REDCap's Enter. |
| D7 | Decoder | zxing-wasm 3.1.8 reader, vendored and pinned, decoding in a Worker. No native `BarcodeDetector` in the first release. |
| D8 | Reads before a code is accepted | Two identical reads on consecutive frames for 1D codes; one read for QR, Data Matrix, Aztec and PDF417, which carry their own error correction. |
| D9 | Validation scan fingerprint | If the fingerprint reads `scan`, accept that changing it restarts a running Validation scan, as for `suggestFix`. |
| D10 | Release | The next minor release after the `@UVCONFIRM` work, or with it as 2.6.0 if both are ready. |
| D11 | IIS servers that do not serve `.wasm` | Document the MIME mapping in INSTALL; no PHP route that serves the file, unless a real IIS site cannot add the mapping. |
| D12 | Default | On for every `@UVALIDATE` field (your instruction, 2026-12-04); `"scan":false`, the dialog checkbox or the project setting turns it off. |
| D13 | Keyboard access to the button | Out of the Tab order; Alt+Down Arrow in the text box opens the scanner. |
| D14 | Zoom | Camera zoom where the device offers it, digital zoom everywhere else; slider, 1×/2×/4× buttons and pinch. |

## 7. Phases and acceptance gates

Each phase is a branch off main, merged after its suites pass and its review findings are fixed, Lows and pre-existing ones included.

**Phase 0: spike (live server, no merge).** Put the vendored decoder and a bare test page into the module on the pid 149 server. Confirm that:

- REDCap serves `.wasm` from the module folder through `getUrl()`, and with which MIME type (the decoder must fall back to `ArrayBuffer` instantiation when it is not `application/wasm`);
- the server sends no Content Security Policy or `Permissions-Policy: camera=()` that blocks the decoder or the camera, on forms and on surveys;
- no request leaves for jsDelivr or any other outside host (the browser's network panel);
- the camera opens and reads on Android Chrome, iPhone Safari, Windows Chrome and Edge with a laptop webcam and with a USB webcam, and macOS Safari, on a form and on a survey;
- whether `getCapabilities()` offers `zoom` and `torch` on each device, and how digital zoom reads a small Code 128 label at 2× and 4×;
- QR labels printed by the companion ID minter, a Data Matrix cryovial label, a Code 128 tube label and an EAN-13 medicine box read within two seconds on each device, with the read rate written down per device and format.

Gate: a go or no-go on the decoder choice, with measured file sizes and first-load times.

**Phase 1: the contract (server).** `modes.json`, `AnnotationRules`, the dialog checkbox, `config.json`, the page `scanner` block. Tests: the accept and refuse matrix for the key (absent, `true`, `false`, `"single"`, `"multiple"`, wrong types, type disagreement, separator refusal), the precedence of section 3 across branches, channels, the project setting and the system setting, in the annotation suite; dialog and tag parity; `tests/registry_php.php`; `gen_mode_registry.cjs --check`; `docs_claims_php.php`.

**Phase 2: one code.** Button, lazy load, dialog, camera, decode loop, single mode, photo fallback, failure messages. A new `tests/scanner_dom_js.cjs` on the repo's fake DOM, with a fake `getUserMedia` and a fake decoder, covering: button placement for Text and Notes fields and embedded fields; no button on `@READONLY`, a disabled input, a locked form, a read-only form and a write-once lock; the write fires `input` and `change` and runs `calculate` and `doBranching`; a replaced value; refused codes (control characters, line break, too long); the camera tracks stop on close, on page hide and after a read; focus returns to the field; Escape closes; typing is untouched (keystrokes, paste and the caret leave the value exactly as typed, the button is out of the Tab order, Alt+Down Arrow opens the dialog, a failed decoder load leaves the box editable); zoom uses the track's `zoom` when a fake track offers it and the centre crop when it does not. A decoder corpus test decodes committed images (QR from the ID minter, Data Matrix, Code 128, EAN-13, a blurred photo) through the vendored decoder under Node.

*As built in phase 2:* a pooled field gets no button until phase 3 (`QRID_SCAN_MODES` in `js/engine.js` lists the modes the page builds). A single-mode Notes field takes a code with a line break, kept as one line feed. The webcam mirror and the photo box's `capture` follow the main pointer (`(pointer: coarse)`), so a laptop with a touch screen counts as a computer. The corpus has eight scenes, Code 39, a far QR code and a blank picture added. Embedded fields are not in the DOM suite: REDCap moves an embedded field's controls into the host row, and the live test checks that the button moves with the box.

**Phase 3: several codes.** Append, de-duplication, Undo last, the `expectedIds` stop, the separator choice and its refusal, Enter as separator. The DOM suite grows to cover them, with a rack of 12 codes read in random order.

*As built in phase 3:* the reader takes every code in view, up to 255 a frame (asked for during the phase), not one at a time. The codes of a frame go in in reading order, row by row and left to right as the labels face the camera, with one write per frame. A webcam's mirrored picture does not reverse the order: a rack's positions are the ones on its label side. The count is the field's IDs as its own pooled parser reads them, "3 of 4 IDs in this field", or "3 codes added" without `expectedIds`, in place of "3 scanned"; the status reads "Read TB-0042, Code 128. 3 of 4 IDs in this field." Past `expectedIds` the rest of a frame is left out and counted, a field already full when the dialog opens has its camera off from the start, and a code typed in the dialog is not capped. A code the rule reads as two IDs, or one holding the separator when no rule reads it, is refused; an ID that fails its check goes in and is marked in the list. The Enter listener is a capture-phase `keydown` on `window`, so it runs before REDCap's handlers on the form and the document, and it applies to a pooled Text box that shows the button: with the button on by default that is every pooled field without `"scan": false`, on an https page. The light (asked for during the phase) shows in both modes and stays on across zoom, camera switch, the pause at `expectedIds` and later scans on the page; the zoom and the torch go to the camera in one request, since each request replaces the one before. The stand-in page `tools/temporal_scan_e2e.html` uses the real camera unless `?scene=` or `?seq=` names corpus pictures. The corpus gains a ninth scene, a rack of 12.

*As built after the review of 2026-12-04 (`reports/scan-review-2026-12-04.md`):* single mode asks the reader for up to 8 codes with their places and takes only codes whose centre lies inside the aiming frame, mapped from the screen to frame pixels through `object-fit: cover`, the mirror and digital zoom; two different codes there are refused ("Two codes are inside the frame") (SR-1). Multiple mode still reads every code in view, but only codes the person can see on the screen count: the part of the frame that `object-fit: cover` crops off a phone held upright is left out (P3-2). Frames go to the reader at up to 1280 pixels (SR-6). The worker says `alive` as soon as it starts, and only that is timed at start; the `.wasm` download has its own, longer limit, and a decode that does not answer in 8 s ends the worker (SR-8, SR-13). A Content-Security-Policy that blocks WebAssembly is recognised however the reader wraps the error, and the page does not try again (SR-7). "Use a photo instead" pauses the camera while the camera app or file picker covers the page, and the photo is read when the page comes back (SR-3). Every word of the button and the dialog comes from one catalog, `php/scanner_text.json`; the project setting `camera-scan-text` gives other wording per Multi-Language Management language, and the page follows a language switch (SR-9). Focus goes back into the box after every close, on every device (SR-18, the user's choice).

**Phase 4: docs and packaging.** README, user guide, examples guide, site page, CHANGELOG, the package test for the `.wasm`, `/graphify` for the changed docs and the graph rebuild.

**Phase 5: review and live acceptance.** An adversarial review of phases 1 to 4. Then a run sheet in `docs/testbed/` for pid 149, on the four browsers of phase 0: single and pooled fields, a branched field, a survey, a locked form, a write-once field, permission refused, the photo fallback, a hand-held scanner into a pooled field.

**Phase 6 (only if needed): scanning fields that have no check.** First step: a project setting, off by default, "Give `@BARCODE-APP` fields a scan button in the browser". Every Text or Notes field tagged `@BARCODE-APP` then gets the button in single mode, reusing `js/scanner.js`, and projects built for the Mobile App gain browser scanning with no change to their data dictionary. A field that also has an `@UVALIDATE` rule with `scan` keeps that rule's button and mode. If several codes per unchecked field are needed too, add `@UVBARCODE` with `single` or `multiple` as its value. It would be a new kind of tag outside the mode registry, since it checks nothing, and a field that also carries an `@UVALIDATE` rule with `scan` would be refused, so one field has one place that sets its scan mode.

## 8. Risks

| Risk | What reduces it |
|---|---|
| Fixed-focus 720p webcams fail on small 1D barcodes | QR and Data Matrix read well at webcam quality; the docs recommend them for desktop use, the photo path for a stubborn label, and a hand-held scanner for racks of tubes. Phase 0 records the read rate per device and format. |
| zxing-wasm reads 1D codes less often than commercial SDKs (61% of synthetic Code 128 images in a competitor's benchmark) | The benchmark used synthetic images, and a competitor ran it; phase 0 measures real printed labels. If the rate is poor, the native detector becomes an Android fast path, and the docs steer 1D labels to hand-held scanners. |
| A server's CSP blocks WebAssembly | None of 20 sampled REDCap sites does; the spike checks pid 149; the dialog says so plainly; typing and hand-held scanners still work. |
| A build of zxing-wasm reaches the CDN | `locateFile` is overridden before the first decode; a DOM test fails on any outside URL; phase 0 checks the network panel. |
| The decoder adds weight to the module | About 426 KB gzipped, fetched on the first press only and then cached; pages without a scan rule load nothing new; `engine.min.js` grows by about 3 KB (as built: 11.5 KB, 3.6 KB gzipped). The release archive grows by about 1 MB. |
| iOS asks for camera permission again after a reload | A WebKit defect (bug 280394), not the module's; the stream stops when the dialog closes; the docs say how to allow the camera for the REDCap site. |
| A misread that still passes the check | Two-frame confirmation for 1D codes; check characters on the IDs; a format-only rule is only as strong as its pattern, which the docs state. |
| The REDCap Mobile App runs no external module code | Out of scope. REDCap's own `@BARCODE-APP` tag covers the app; a field may carry both. |

# Part B: document and photo capture into File Upload fields

Added 2026-12-04 at the user's request: a scanner inside data entry that photographs paper documents, or takes a plain photo, and uploads the result into a File Upload field, with a file name the person can change. It must work well on phones.

The user's answers (2026-12-04):

- Only fields that carry the tag get the button. File Upload fields without it are left alone.
- The tag covers both document pages saved as a PDF and direct photos.
- The person chooses PDF or JPEG on each upload.
- A name template fills in the file name, and the person may edit it before upload.

## 9. Shape of the feature

### 9.1 A new tag: `@UVCAPTURE`

A File Upload field cannot carry `@UVALIDATE` (its eligibility is Text and Notes), so this feature needs its own tag. The name `@UVCAPTURE` covers both documents and photos; `@UVDOCUMENT` would undersell the photo mode, and any name with "scan" in it would clash with the Validation scan.

```text
@UVCAPTURE
@UVCAPTURE={"name":"[record-name]_consent_{date}","default":"pdf","maxPages":6}
```

### 9.2 A new kind of tag: entry aids

`@UVCAPTURE` checks nothing, so it does not belong in the mode registry (section 1, point 3). It is the first of a new kind, an **entry aid**: a tag that adds a way to enter a value and has no verdict, no audit finding and no Validation scan label. A small registry, `php/aids.json`, read by `php/AidRegistry.php`, lists each aid: its tag, the field types it accepts, its parser, the keys the page receives, the script it loads, and whether it shows on surveys. `AnnotationRules::parseAidTags` walks that registry the way `parseAllTags` walks the modes, with the same tag reader (`extractTagsDetailed`) and the same refusal of a key written twice. A malformed `@UVCAPTURE` shows its error under the field, as every other tag does.

Later aids join the same file without a change to the parser loop: the browser button for `@BARCODE-APP` fields and `@UVBARCODE` (phase 6 of Part A). A `tests/aids_php.php` coverage test, like `tests/registry_php.php`, makes each aid appear in config.json's action-tag list, the docs, the site and the engine's loader table.

### 9.3 Eligibility

- File Upload fields only. A field of another type gets the error "`@UVCAPTURE` works on File Upload fields only (this field is \"{type}\")."
- Not a signature field (File Upload with the signature validation): REDCap draws its own signature pad there.
- Not where the person cannot upload: a read-only form, a locked form, `@READONLY`, or a form REDCap shows without its upload link. The button follows REDCap's own "Upload file" link: where REDCap shows that link, the button shows beside it; where it does not, neither does the button.
- REDCap's own "Upload file" link stays as it is. The button is a second way in.

### 9.4 One camera component for both parts

The code scanner (Part A) and the capture dialog share `js/camera.js`: the dialog shell (native `<dialog>`, full screen on a phone), opening and stopping the camera, camera switching, the torch, zoom (Part A, section 2), the plain-language camera errors, and stopping everything on page hide. `js/scanner.js` (codes) and `js/capture.js` (documents and photos) build on it. Each loads on its feature's first press only.

## 10. What the person sees

The flow is built for a phone held in one hand. On a narrow screen the dialog fills the screen; every control is at least 44 px tall, with the main action at the bottom within reach of the thumb.

1. **The button.** "Capture" beside REDCap's "Upload file" link. When the field already holds a file, REDCap shows the file and its "Remove file" link instead of "Upload file"; the Capture button then hides too, so a new capture never overwrites a stored file without REDCap's own removal step.
2. **What to capture.** Two large choices: "Document pages (PDF)" and "Photo (JPEG)". The tag's `default` is selected; both are always offered unless the tag's `offer` narrows them.
3. **Taking the picture.** Three ways, the first one the default on phones:
   - "Camera": the phone's own camera app (`<input type="file" accept="image/*" capture="environment">`). It gives the full sensor (24 MP on current iPhones), the phone's own focus, flash, HDR and zoom, and asks for no camera permission.
   - "Live camera": the in-page camera of `js/camera.js`, with the zoom slider, pinch and torch. This is the way on a laptop or desktop webcam, where the camera app does not exist (phase B4).
   - "Choose a file": a picture already on the device, from the gallery or a folder.
4. **Each page (document).** The page appears with its four corners found automatically and marked. The person drags a corner, or taps it and moves it with the arrow buttons (a way that needs no dragging, WCAG 2.5.7), with a magnifier under the finger. Rotate turns the page by 90°. A filter row offers **Document** (default: shadows removed, contrast raised), **Black and white**, and **Colour**. "Add page" goes back to step 3; "Done" goes to the list.
5. **The pages (document).** Thumbnails in order, with a page count and the size the file will have. Each page has Move up, Move down, Retake and Delete buttons; dragging works too but is never the only way. The list stops at `maxPages`.
6. **The photo (photo mode).** One picture, with Rotate and an optional rectangular crop. No document filter.
7. **Name and upload.** A file name box filled from the template, with the extension (`.pdf` or `.jpg`) shown after the box and not editable. When the document has one page, a "Save as JPEG instead" choice appears, so a one-page document can still go up as a picture (the user's "choose each time"). Upload shows a progress bar. On success the dialog closes and the field shows the file the way REDCap shows any upload. On failure the pages stay, and the message says what to do.

Every step announces itself in a `role="status"` region ("Page 3 of 5 added", "Corners found", "Uploading, 40%"). Closing the dialog with pages not yet uploaded asks "Discard 3 pages?" first.

## 11. Configuration contract

| Key | Values | Default | Meaning |
|---|---|---|---|
| `name` | template text | `[record-name]_{field}_{date}` | the file name the dialog suggests |
| `offer` | `["pdf","photo"]`, `["pdf"]`, `["photo"]` | both | which choices step 2 shows |
| `default` | `"pdf"`, `"photo"` | `"pdf"` | which choice is selected |
| `maxPages` | 1 to 50 | 20 | most pages in one PDF |
| `filter` | `"document"`, `"bw"`, `"colour"` | `"document"` | the filter a new page starts with |
| `quality` | `"standard"`, `"high"` | `"standard"` | 150 or 200 dpi for document pages |

Keys are checked strictly, as for every tag: an unknown key, a wrong type, `default` not in `offer`, or `maxPages` out of range is refused with a message under the field.

**The name template.** Square brackets take values, curly braces take the module's own tokens:

- `[field_name]`: the value of a field on the same form, as it stands when Upload is pressed (a choice field gives its code). A field on another form is refused when the tag is read, so the page never needs a value it does not already hold.
- `[record-name]`, `[event-name]`, `[current-instance]`: REDCap's smart variables, filled in by the server into the page config.
- `{field}`: the File Upload field's own name. `{date}`: today as `YYYY-MM-DD` on the device. `{time}`: `HHMM`.

The result is made safe before it shows: accents are folded to plain letters (`é` becomes `e`, so French names stay readable), a typed `.pdf`, `.jpg` or `.jpeg` is dropped because the extension is added after, white space becomes `_`, anything outside letters, digits, `-`, `_` and `.` is dropped, runs of `_` or `.` shrink to one, leading and trailing `.`, `_` and `-` go, and the name is cut to 100 characters. The phase 0 spike checks this cleaning (`Consent form – récord 7 / page?.pdf` becomes `Consent_form_record_7_page`). The person may then edit it; the same cleaning runs again on what they type. An empty name falls back to `{field}_{date}`. The file names often carry the record name; that is the project's choice, and the docs say so.

**Defaults that need no tag key.** The size limit is REDCap's own maximum upload size, which the server puts in the page config; the page count and the size shown in step 5 warn before the limit is reached. Surveys show the button like forms do; a project setting turns `@UVCAPTURE` off on surveys.

## 12. The image pipeline

All of it runs in the browser, with no library: the research found OpenCV.js at 3.4 MB gzipped, too heavy, and the PDF libraries at 130 to 210 KB gzipped, more code to audit than a writer of about 150 lines.

| Step | How | Cost on a desktop (phone about 3 to 5 times slower, estimated) |
|---|---|---|
| Decode | `createImageBitmap(file, {imageOrientation: "from-image", resizeWidth})`: EXIF rotation applied, and a 24 MP photo is never decoded at full size (iOS caps one canvas at 16.7 MP) | |
| Find the page | Own detector at 512 to 800 px: grayscale, blur, edges, dilate, contours, Douglas-Peucker, largest convex four-sided shape. About 300 to 500 lines, after the recipe of scanic and jscanify (both MIT). Manual corners stay the fallback | under 100 ms |
| Straighten | Own homography (an 8×8 solve) and bilinear sampling, straight from the source to A4 at 150 dpi (1240×1754) or 200 dpi (1654×2339) | 0.26 to 0.29 s for 3.9 MP |
| Document filter | Paper background estimated at 1/8 scale (max filter, then median), the page divided by it, then a percentile contrast stretch | 33 to 57 ms for the stretch |
| Black and white | Sauvola threshold on integral images, kept in `Uint32Array` (a `Float64Array` costs 31 MB at 3.9 MP) | about 0.2 s |
| Encode | Colour and Document pages: JPEG at quality 0.75. Black and white: 1-bit image compressed with `CompressionStream("deflate")` | |
| PDF | Own writer: Catalog, Pages, and per page a content stream and an image XObject (`/DCTDecode`, or `/FlateDecode` for 1-bit). Built from `Uint8Array` parts with byte-exact `/Length`, 20-byte xref entries and a correct `startxref`; the colour space read from the JPEG's own frame header (`/DeviceRGB` for 3 components, `/DeviceGray` for 1), since a canvas writes 3 components but a JPEG from elsewhere may not. The spike's prototype of this writer gives files that pypdf (strict), MuPDF and poppler all read without repair | |
| Photo mode | Long side capped at 2560 px, JPEG at quality 0.85 | |

Heavy steps run in a Web Worker on `OffscreenCanvas` (full support from iOS 17), with the same code on the main thread for iOS 16. One page is processed at a time; each `ImageBitmap` is closed when done and each finished canvas is shrunk to 1×1, so only compressed page files stay in memory.

Expected sizes, measured on a dense synthetic A4 page of 11-point text (real forms with white space come out smaller):

| Page format | 150 dpi | 200 dpi |
|---|---|---|
| JPEG, quality 0.70 | 300 to 345 KB | 490 to 520 KB |
| JPEG, quality 0.80 | 385 to 410 KB | 580 to 655 KB |
| Black and white, 1-bit | 32 KB | 55 KB |

Ten pages are then about 3 to 6 MB with the Document filter, under 1 MB in black and white, small enough for slow mobile data and for small upload limits.

**What the pipeline removes.** Re-encoding drops every EXIF tag, the phone's GPS position included, so a photo uploaded this way does not carry where it was taken. The docs say so. A HEIC file (an iPhone photo chosen from Files) is read only where the browser can decode it (Safari 17 and later); elsewhere the message asks for a JPEG or PNG. The file type is read from the file's first bytes, not from its name. `image/heic` is not listed in the input's `accept`, which has caused unwanted conversions on iOS ([WebKit bug 303803](https://bugs.webkit.org/show_bug.cgi?id=303803)).

## 13. Putting the file into the field

The capture dialog hands the finished file to **REDCap's own upload dialog**, the one its "Upload file" link opens, and lets REDCap do the upload. REDCap's server then applies everything it applies to any upload: user rights, form locking, the vault password prompt where a project uses one, the upload size limit, the blocked file types and (from 15.8.0) the check of the real file type, edoc storage and logging. The module adds no server endpoint and writes no file itself.

**How REDCap's upload works in the browser** (read from REDCap 10.4.1, 15.0.29, 16.1.5 and 17.1.4 pages; REDCap's PHP is not public):

- The link is `<a class="fileuploadlink" onclick="filePopUp('field',0,0)">`. `filePopUp` builds `form#form_file_upload` in a jQuery UI dialog: a file input `myfile`, hidden inputs, `target="upload_target"` (a hidden iframe) and `onsubmit="return startUpload();"`. On a survey the form posts through `surveys/index.php?...&__passthru=DataEntry%2Ffile_upload.php&id=...&event_id=...&instance=...&s=...`.
- `uploadFilePreProcess()` runs first (it shows the vault password prompt when the project uses one), then the form posts, then REDCap's `stopUpload(...)` puts the new `doc_id` into the field's hidden input and redraws the field's links. From 16.x it also fires `change` on that input and runs `calculate()` and `doBranching()`.
- On a new record and on a repeating instance the upload already carries the record, event and instance, and the `doc_id` reaches the record when the form is saved, exactly as for a file chosen by hand.

**What the module does.**

1. Check that REDCap's functions are there: `filePopUp`, `uploadFilePreProcess`, and the `myfile` input once the dialog opens. If any is missing (a REDCap version that changed them), the Capture button offers "Download the file" instead, so the person can upload it with REDCap's own link, and the page console names what was missing.
2. Close the capture dialog, keeping the pages, so the two dialogs never stack.
3. Call `filePopUp(field, 0, 0)`, put the file into `myfile` with `DataTransfer` (`input.files = dt.files`, supported in every current browser since 2021), and call `uploadFilePreProcess()`. The file is `new File([blob], name + ".pdf", {type: "application/pdf"})` or the JPEG equivalent, so its name, extension and type agree with REDCap's type check. REDCap stores the name the file carries (`redcap_edocs_metadata.doc_name`, up to 255 characters; the page shows the first 34).
4. Watch for the end: the field's hidden input taking a new value, or its `change` event. The module never wraps `stopUpload`, whose arguments changed between REDCap 10 and 16 and which other modules have broken on by reading them by position.
5. On success, delete the saved pages (section 14). On failure, or when the person cancels REDCap's dialog, reopen the capture dialog with the pages still there.

**Before the upload starts**, the dialog checks what it can know in advance, so the person does not wait for a refusal:

- The size: the server writes REDCap's effective upload limit into the page config. It is the smallest of the project's or the system's `edoc_upload_max` and PHP's `upload_max_filesize` and `post_max_size`. REDCap puts this number only into its dialog's text, not into a script variable, so the server reads it; phase B0 settles which reading holds across REDCap 13.7 to 17.
- The type: REDCap passes its blocked file types to the page as `restricted_upload_file_types`. If `pdf` or `jpg` is blocked there, that choice is not offered.
- The field's state: from 16.x `filePopUp` returns at once while REDCap's field validation error state is set; the capture dialog then says to correct the highlighted field first.

**Paths not taken.**

- Posting straight to `file_upload.php` relies on the same undocumented REDCap contract, plus a CSRF route and a response format that are not documented, and it would skip the vault password prompt.
- A module endpoint with `REDCap::storeFile` and `addFileToField` would have to redo every REDCap check (rights, locking, size, type) in PHP, needs a no-auth endpoint for surveys, cannot attach a file to a new record that is not saved yet (`addFileToField` needs the record), and cannot set the file name on REDCap 13.7 to 13.11.2 (`storeFile`'s name argument came in 13.11.3). It stays a fallback, built only if phase B0 finds a supported REDCap version where the dialog path fails.
- The ModernSurveyThemes module drives REDCap's dialog the same way in production, which shows the path works; its code is GPL-3.0, so the module takes the idea and none of the code.

## 14. Privacy, memory and recovery

- Pages stay on the device until Upload, and the upload goes only to REDCap.
- **Android may close the tab while its camera app is open** and reload the page afterwards, losing what was in memory ([Chromium tab discarding](https://chromium.org/chromium-os/chromiumos-design-docs/tab-discarding-and-reloading)). On a low-memory phone this can lose every page captured so far. Each finished page is therefore saved at once to IndexedDB, encrypted with AES-GCM under a key kept only in the tab's `sessionStorage`. A reloaded tab keeps its `sessionStorage`, finds its pages and offers "Resume the 3 pages you captured". A closed tab loses the key, so its pages cannot be read by the next person on a shared phone.
- Saved pages are deleted after a successful upload, on "Discard", and at the next page load for any set whose key is gone or that is older than 24 hours.
- Nothing is written to `localStorage`, and nothing is logged.
- The docs give an ethics committee a sentence on all of this, and on the EXIF removal.

## 15. Decisions with defaults (Part B)

| # | Question | Default |
|---|---|---|
| E1 | Tag name | `@UVCAPTURE` |
| E2 | Where the button shows | Fields that carry the tag only (the user's answer) |
| E3 | Capture method on phones | The phone's camera app first; the live camera and file choice as options |
| E4 | Page detection | Own pure-JS detector plus manual corners; no OpenCV.js, no vendored WASM |
| E5 | PDF | Own writer, no library |
| E6 | Document resolution | 150 dpi by default, `"quality":"high"` for 200 dpi |
| E7 | Crash recovery | Encrypted IndexedDB with a per-tab key, deleted after upload, on Discard, and after 24 hours |
| E8 | A field that already holds a file | No Capture button until REDCap's own "Remove file" is used |
| E11 | Upload path | REDCap's own upload dialog, filled by the module; no module endpoint. When REDCap's functions are missing, offer "Download the file" for a manual upload |
| E9 | Surveys | Shown by default; a project setting turns it off on surveys |
| E10 | Registry | New `php/aids.json` for entry aids, separate from `php/modes.json` |

## 16. Phases (Part B)

Part B starts after Part A's phase 2, which builds `js/camera.js`.

**B0: spike.** Upload a generated PDF into a File Upload field on pid 149 by the path section 13 chooses: on an existing record, a new unsaved record, a repeating instance, a survey, and a locked form (which must refuse). Measure memory and time for 10 pages on a mid-range Android phone and an iPhone, and force a tab discard during capture to test recovery.

**B1: the tag.** `php/aids.json`, `AidRegistry`, `AnnotationRules::parseAidTags`, the key checks, the name template check, eligibility, the page config (aids, upload limit, smart variable values), the survey setting. Tests: an accept and refuse matrix in `tests/capture_php.php`, and `tests/aids_php.php`.

**B2: photo mode and upload.** The dialog on `js/camera.js`, the camera app and file paths, rotate and crop, the name box, the upload, encrypted recovery. A `tests/capture_dom_js.cjs` suite on the fake DOM with a fake upload endpoint: button only beside REDCap's upload link, hidden on a stored file, name cleaning, EXIF dropped, discard prompt, recovery after a simulated reload, a key-less leftover purged.

**B3: document mode.** Detector, corner editor with its non-drag controls, warp, the three filters, the page list, the PDF writer. Tests: the detector against a corpus of committed page photos (straight, skewed, dark table, white table) with the corners it must find within a tolerance; the warp against known homographies; every PDF the writer makes opened by an independent reader in the test (for example `pdftotext` or `qpdf --check` where installed, else a byte-level xref check).

**B4: live camera for documents.** Laptop and desktop webcams, with zoom, through `js/camera.js`.

**B5: docs, review and live acceptance.** README, user guide, examples guide, site page, CHANGELOG; an adversarial review; a run sheet on pid 149 with Android, iPhone, a laptop webcam and a survey.

### Risks (Part B)

| Risk | What reduces it |
|---|---|
| The phone kills the tab while its camera app is open | Encrypted IndexedDB recovery (section 14), tested in B0 |
| A page photo is too large for the phone's memory | Decoded at reduced size, one page at a time, bitmaps closed, only compressed pages kept |
| The detector misses the page on a busy background | Manual corners always available, with a default inset frame |
| REDCap changes its upload dialog in a later version | The module checks for `filePopUp`, `uploadFilePreProcess` and `myfile` before it relies on them, never reads `stopUpload`'s arguments, and falls back to a download; B0 and every release test the path on each REDCap version the project servers run, and on 13.7 where a test server exists |
| The upload limit read on the server differs from REDCap's | B0 compares the module's number with the limit REDCap's dialog states, on forms and surveys |
| Slow mobile data | 150 dpi by default; the size shows before upload; black and white keeps 10 pages under 1 MB |
