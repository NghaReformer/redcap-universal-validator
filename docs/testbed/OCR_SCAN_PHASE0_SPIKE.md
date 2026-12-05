# OCR scan, phase O0 spike: run sheet

Plan: `reports/ocr-scan-feasibility-2026-12-05.md`, section 11, phase O0. Decisions OD1 to OD13 accepted with their defaults on 2026-12-05. Written 2026-12-05.

The spike answers what the synthetic corpus cannot: how the reader does on printed labels held in front of real phone and laptop cameras, how long the reader takes to load from the REDCap server, and how long a frame takes on a mid-range Android phone. Nothing in it changes how the installed module works. It adds files that no form loads, and its page reads no record and saves nothing.

## The gate

Phase O0 passes, and the build (phases O1 to O5) starts, when all three hold:

| Gate | Read from the results |
|---|---|
| Families A and C: at least 80% of labels written without a tap within 5 frames | `summary.byRule.A.autoRate`, `summary.byRule.C.autoRate` |
| No ID written wrong without a tap, over at least 500 reads on all devices together | `summary.byRule.*.autoWRONG` (must be 0), `summary.rackWrittenWrong` (must be 0) |
| Median frame under 1.5 s on the Android phone | `summary.medianFrameMs` of the Android block |

Family B (look-alike characters) has no rate in the gate. It shows how often the reader asks instead of guessing; any wrong write there still fails the second line.

## What was checked before this sheet

- The third-party files were fetched by `tools/vendor.cjs`, unchanged, from the pins in `tools/temporal_ocr_vendor_pins.json`: onnxruntime-web 1.31.1 from npm (sha512 integrity), the PP-OCRv5 mobile detector and English recogniser from the PaddlePaddle Hugging Face repositories at fixed commits (sha256 each), and the PaddleOCR licence. `node tools/vendor.cjs --check` passes on them. They were written to a scratch root (`--root=`), never into this checkout's `js/vendor/`.
- The spike's reader (`js/temporal_ocr_pipeline.js`) was run in Node over the study's corpus. On the 400 single frames it wrote 67.3% without a tap and none wrong, as the study's runner did; one blur frame of 400 came out as a confirm where the study's scorer counted no outcome. On the 8 racks it wrote 72 of 96 labels without a tap, none wrong, all 8 in rack order, as in the study.
- The page itself (`pages/temporal_ocr_spike.php`) was rendered by PHP 8.3 with a stand-in for the module and served from a local static server. In Chromium 156 the reader loaded in a Worker in 1.4 s: every file's sha256 matched the pin, the check algorithms came from the module's own `js/engine.js`, and nothing was requested from another server. Through a fake camera (a canvas stream) it wrote 5 of 5 corpus labels on the first frame, about 0.6 s a frame. The photo path read a label, and read 12 of 12 rack labels from a rack photo. The INT8 detector loads and reads.
- The browser pane has no camera, so the live camera, phone speed and phone memory are untested until this run.
- `tools/package_rules.json` refuses every spike file except the two records the vendor tool writes in the OCR vendor folder (VENDOR.json and NOTICE.md). Those two are never in git: the build writes them straight into the test zip.

Static INT8 quantisation, tried offline before this sheet (study corpus, 400 frames, float recogniser unless named):

| Models | Download | Right IDs | Written without a tap | Wrong without a tap | Median frame (Node) |
|---|---|---|---|---|---|
| Float detector and recogniser (pinned) | 4.8 + 7.8 MB | 77.0% | 67.3% | 0 | 623 ms |
| INT8 detector, MinMax calibration | 1.6 + 7.8 MB | 73.5% | 65.3% | 0 | 635 ms |
| INT8 detector, percentile calibration | 1.6 + 7.8 MB | 69.3% | 61.0% | 0 | 665 ms |
| INT8 detector and INT8 recogniser | 1.6 + 2.4 MB | 48.8% | 36.8% | 0 | 751 ms |
| INT8 recogniser, convolutions only | 4.8 + 3.0 MB | 68.8% | 58.8% | 0 | 810 ms |

The INT8 detector saves 3.2 MB and loses 2 points overall, most of it on the hardest frames (80% to 56% right IDs). No INT8 model was faster in Node. The spike carries the MinMax INT8 detector as a second choice, to learn whether a phone runs it faster. The INT8 recogniser is not carried. Cutting the recogniser's output to the ID alphabet was not built: that layer holds 0.21 MB of the 7.8 MB.

## 1. Put the files on the server

One zip holds everything: `reports/deploy/universal_validator_v2.5.1+test.zip`, built by `tools/temporal_test_build.cjs`. It is a test build of this branch, not a release:

- the module as the release package would ship it, from the branch with every scan session's work in it (the camera scan on `@UVALIDATE` fields included), checked the way the CI package job checks a release;
- the camera scan spike page (`docs/testbed/CAMERA_SCAN_PHASE0_SPIKE.md`), so the same deployment serves that run sheet too;
- the OCR spike page and its files.

Deploy it like any release: unzip it into REDCap's `modules/` folder. It creates `modules/universal_validator_v2.5.1/` with every file in place. Then, in the Control Center's External Modules page, enable version 2.5.1 (REDCap offers it as an upgrade of 2.5.0 or older). The folder number 2.5.1 is not a release number: it must not be reused for a release afterwards (add it to `tools/release_reserved_versions.json`, as 2.4.1 was).

Inside the folder, the OCR spike adds these files and replaces none:

```text
pages/temporal_ocr_spike.php
js/temporal_ocr_spike.js
js/temporal_ocr_worker.js
js/temporal_ocr_pipeline.js
js/temporal_ocr_labels.json
js/vendor/temporal_ocr/   (ONNX Runtime script, glue and .wasm, the two models, the character list, licences, VENDOR.json, NOTICE.md)
js/temporal_ocr_q/        (the INT8 detector and its record)
```

The OCR page uses the module's own `js/engine.js` for the check algorithms. Every file has a `.js`, `.json`, `.txt`, `.md` or `.bin` name: no server needs a new type mapping for `.onnx`, `.mjs` or `.wasm`. Section 2 of the page shows each file's HTTP status and content type, so a server that refuses one shows it there.

Print `docs/testbed/temporal_ocr_test_labels.html` at 100% (no "fit to page"), in black. It holds 192 labels and 3 racks of 12; the page knows every ID on it. The section 11 plan also asks for real labels: 50 tube labels from the label printer, cryovial caps, a form header, medicine boxes. Use them in step 3.8.

## 2. Open the spike page

1. Sign in to REDCap and open project 149.
2. Open the module's Validation scan page from the project menu.
3. In the address bar, replace `page=pages%2Fscan` with `page=pages%2Ftemporal_ocr_spike` and press Enter.

The page needs design rights in the project. On a phone, sign in to REDCap in the phone's browser first, then do the same.

## 3. On each device

Run the page on these, one result block per device:

| Device | Browser | Steps |
|---|---|---|
| Android phone, mid-range | Chrome | all, including 3.6 and 3.7 |
| iPhone | Safari | all except 3.6 and 3.7 |
| Windows laptop, built-in webcam | Chrome or Edge | all except 3.6 and 3.7 |
| Mac (if any) | Safari | 3.1 to 3.4 |

On each one:

1. **Section 2, Reader.** Leave Detector on "float (pinned)" and press Load reader. The first load downloads about 27 MB. The block ends with `readyMs`; every file must show `"sha256Matches": true`, and `outsideRequests` must be empty.
2. **Section 4, Live camera.** Press Start camera and allow the camera.
3. **Page A of the sheet.** In section 3 pick "Family A". For each of the 48 labels: hold the camera so the label sits inside the white frame (about 15 to 20 cm away on a phone), then press Read label, or tap the picture, or press Space on a laptop. The frame turns green when an ID is written and orange when the reader asks. Wait for the line under the picture, then move to the next label. Hold the label straight for the first two fonts and tilted (about 30 degrees) for the last two.
4. **Pages C and B.** The same with "Family C" for page C and "Family B" for page B.
5. **Page S (small text).** The same, with the rule set to the family named above each block (A, then B, then C).
6. **Android only: the INT8 detector.** In section 2 pick "int8 detector", press Load reader again, and read page A again.
7. **Android only: the smaller detector size.** Back on "float (pinned)" (Load reader again), set Detector size to 640 px and read page A again.
8. **Racks and real labels.** On page R, for each rack: pick its family, hold the camera so the whole rack fills the picture, and press Read rack three times. For your own labels: paste their IDs into section 7, pick "Custom", fill in the pattern and check (for example `[A-Z]{2}[0-9]-[0-9]{4}[0-9A-Z]` and `iso7064_mod37_36`), and read them as in step 3.
9. **Section 5, Photo.** On a phone, press Take a photo and photograph one label of page S; tick "read the photo as a rack" and photograph rack R1.
10. **Section 8, Results.** Press Copy results and paste the block into the chat, saying which device and browser it came from. A long run can be copied in parts: the block holds everything since the page was opened.

"Keep reading" reads label after label without a press, with a 1.5 s pause between attempts; an attempt that gives the same ID as the one before is kept but left out of the counts. It is there for a quick second pass, not for the counted run.

## 4. What the results decide

| Question | Read from | Settles |
|---|---|---|
| Does the gate pass? | `summary` (the three lines above) | OD1: build or stop |
| How long does the first load take over the real network? | `loads[*].files.*.fetchMs`, `allFetchedMs`, `sessionsMs`, `readyMs`, `clickToReadyMs` | the loading message and lazy-load design (report section 8) |
| Does the server serve every file, with which type? | `loads[*].files.*.status`, `contentType`, `contentEncoding` | OD9 (file names and server mapping); whether the server compresses `.bin` |
| How long is the first frame, and a frame after that? | `loads[*].firstFrameMs`, `attempts[*].frames[*].roundTripMs`, `detMs`, `recMs` | OD7 (960 or 640 px on phones), the 1.5 s gate |
| How many frames does an attempt use? | `attempts[*].framesUsed` | OD8 (A5, up to 5 frames) |
| Does the INT8 detector run faster on a phone, and what does it lose? | Android block, attempts with `variant: "int8 detector"` against `"float"` | whether the feature ships the 1.6 MB detector |
| Does 640 px lose fewer than 3 points against 960 px? | Android block, attempts by `detLimit` | OD7 |
| Do racks come in rack order, with nothing wrong? | `racks[*].inOrder`, `writtenWrong`, `toConfirm` | OD12, multiple mode |
| Does the photo path read, and what file type does the phone give? | `photos[*].verdict`, `magic`, `size`, `ms` | OD11 |
| What does the device offer? | `env.hardwareConcurrency`, `deviceMemoryGB`, `webgpu`, `loads[*].simd`, `camera.settings`, `camera.capabilities` | OD10 (WebGPU later or not) |

The page cannot read the Worker's memory. If a phone reloads the tab or closes it while reading, say so with the results: that is the memory answer.

## 5. Afterwards

Delete the spike files from `modules/universal_validator_v2.5.1/` on the server: `pages/temporal_ocr_spike.php`, `js/temporal_ocr_spike.js`, `js/temporal_ocr_worker.js`, `js/temporal_ocr_pipeline.js`, `js/temporal_ocr_labels.json`, the folders `js/vendor/temporal_ocr/` and `js/temporal_ocr_q/`, and the camera spike's `pages/temporal_camera_spike.php` and `js/temporal_camera_spike.js`. The rest of the folder is the test build of the module; it stays until a release replaces it.

## Rebuilding the zip

```text
node tools/temporal_ocr_labels.cjs [js/engine.js]
node tools/temporal_test_build.cjs --version=2.5.1 --out=reports/deploy/universal_validator_v2.5.1+test.zip [--q=<INT8 detector .onnx>]
```

The first writes the label sheet and `js/temporal_ocr_labels.json` from a fixed seed, with check characters from the module's own algorithms. The second builds the whole test deployment:

- it takes the module from the working tree as `git archive` would (`export-ignore` paths out, untracked files the package rules refuse out), so uncommitted work is in it;
- it runs the CI package job's own checks on it, read from `.github/workflows/parity.yml` (required files, growth tables, `js/engine.min.js`, scanner assets, vendored files), then `tools/package_contents.cjs`, and writes no zip if one fails;
- it refuses a version that is not above the first version in `CHANGELOG.md`, that is a tag, or that `tools/release_reserved_versions.json` lists;
- it adds the camera spike files and the OCR spike files (`tools/temporal_ocr_spike_build.cjs`, which fetches and checks the pinned files through `tools/vendor.cjs --root=<scratch folder>`).

The INT8 detector is not a pinned download: it was made by `onnxruntime.quantization.quantize_static` from the pinned detector, and the record the build writes beside it in the zip (temporal_q.json, in the folder js/temporal_ocr_q) holds its sha256 and how it was made.
