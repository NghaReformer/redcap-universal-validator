# Reading printed text into `@UVALIDATE` fields: OCR feasibility

Written 2026-12-05 as a study. **Status: accepted 2026-12-05 with every default in section 12; phase O0 started the same day.** The O0 spike (page, worker, label sheet and overlay zip) is built and was tested locally; its run sheet is `docs/testbed/OCR_SCAN_PHASE0_SPIKE.md`, and the device runs are owed. Nothing of the feature itself is built. It is written against the uncommitted camera scan work on branch `claude/qr-barcode-scanner-tag-bab86e` (plan: `reports/camera-scan-plan-2026-12-04.md`, Part A).

The user asked for the scan button to read printed text as well as QR codes and barcodes, fast and very accurate, in both scan modes.

## 1. Answer

It can be done in the browser, with no outside request, and the rule the field already carries makes it safe. The engine that works is PaddleOCR's PP-OCRv5 mobile pair (a text detector and an English recogniser, Apache-2.0) run by ONNX Runtime Web (MIT) on WebAssembly. Tesseract.js does not reach a usable accuracy on camera frames of labels.

On a seeded corpus of 400 synthetic label frames (section 4):

- PP-OCRv5 read 95.7% of ID characters and 79.3% of whole IDs exactly, against 47.8% and 22.3% for Tesseract.js.
- Decoding constrained to the rule's pattern, with the check character as the judge, brought the right ID to 93.0% of frames.
- No ID was written wrong without the person's tap in 400 single frames, 100 five-frame sequences and 96 rack labels, once one more test is added: refuse to write an ID that has a "twin", another ID one or two look-alike swaps away (O and 0, I and 1, S and 5, B and 8, Z and 2, G and 6) that also passes the check. Without that test one rack label went in wrong (section 5.3).

The costs are size and speed. The text reader is 23 to 27 MB of files (about 15 MB gzipped), loaded only when a person opens the Text side of the dialog. One frame takes 0.4 to 0.9 s on this laptop's CPU (section 3), so text reading runs at one to two frames a second, not at the 12 frames a second of the code reader. Real labels on real phones are not measured yet; phase O0 (section 9) does that before anything is built.

The recommendation, with the reasons in sections 3 to 8:

1. PP-OCRv5 mobile on ONNX Runtime Web, WebAssembly only, vendored and pinned like zxing-wasm, in its own worker and loaded on first use.
2. A new rule key, `"ocr"`, off by default. The `scan` contract stays as it is.
3. Each read ends in one of four outcomes. The module writes it, asks the person to confirm a marked correction, asks the person to choose, or refuses. Only a read with no correction, a passing check and no twin is written without a tap.

## 2. Method

Everything ran on this machine: Intel Core i5-13420H (4 performance and 4 efficient cores, 12 threads), 64 GB RAM, Intel UHD Graphics, Windows 11, Node 24.14, the desktop app's Chromium 156. The scripts and the corpus are in the session scratchpad and are not part of the module (names start with `temporal_`).

- **Engines** were downloaded into their own folders as untrusted data: `tesseract.js` 7.0.0 with `tesseract.js-core` 7.0.0, `@tesseract.js-data/eng` 1.0.0 (`best_int`) and `tessdata_fast` `eng.traineddata` (commit `87416418`); `tesseract-wasm` 0.11.0 (sizes only); `onnxruntime-web` 1.31.1; PP-OCRv5 models from the PaddlePaddle Hugging Face repositories at fixed commits: `PP-OCRv5_mobile_det_onnx` `e6f4fa85`, `en_PP-OCRv5_mobile_rec_onnx` `3fafbc3b`. The ONNX files' SHA-256 matched the hashes the repositories publish.
- **Same code as the browser.** Accuracy and timing were measured in Node with the browser builds: `tesseract.js` with its own WebAssembly core, and `onnxruntime-web`'s WebAssembly backend on one thread. REDCap pages are not cross-origin isolated (no COOP/COEP headers), so a browser gets one thread too. The PP-OCR pipeline is written as it would ship: plain typed arrays, no OpenCV. Detection post-processing (threshold, connected components, a rotated box from each component's principal axes, unclip) and the recogniser's CTC decoding are about 300 lines of JavaScript.
- **The browser pane** ran the same code to check what Node cannot: that ONNX Runtime starts in a classic Web Worker (`importScripts`, then its own dynamic `import()` of the `.mjs` glue), WebGPU, and whether `TextDetector` exists. The pane was in the background during the runs. Windows then moves the page to efficient cores and its times swing from 0.7 to 15 s a frame, so they are used only to compare backends with each other.
- **The check characters** are the module's own: `js/engine.js` was loaded in a `vm` context and its `QRCheck` core called (`iso7064_mod37_36` hybrid, `damm`). The anchors FC1-0589C and FC3-0179J were checked first.

## 3. Engines that run fully in the browser

### 3.1 Candidates

| Engine | Licence (module is MIT) | Fit |
|---|---|---|
| **PP-OCRv5 mobile det + English rec on ONNX Runtime Web** | Models Apache-2.0; ONNX Runtime Web MIT | Measured. Recommended. |
| **Tesseract.js 7** (Tesseract 5 LSTM in WebAssembly) | Apache-2.0; `@tesseract.js-data/eng` wrapper MIT, traineddata Apache-2.0 | Measured. Rejected on accuracy. |
| tesseract-wasm 0.11 | BSD-2-Clause wrapper, Tesseract Apache-2.0 | Same engine as Tesseract.js with the fast model, smaller files. Sizes only; the Tesseract.js fast run stands for its accuracy. |
| ocrs (Rust, RTen runtime) | MIT or Apache-2.0 code; model weights' licence not stated in the crate | Not measured: no npm build, needs a WebAssembly build from Rust, Latin script only, "early preview" in its own README. A candidate if ONNX Runtime's size becomes the blocker. |
| scribe.js-ocr 0.19 | AGPL-3.0 | Excluded: copyleft does not fit an MIT module. |
| ocrad.js, gocr.js | GPL | Excluded: licence, and no maintained release. |
| TrOCR and other transformer readers (Transformers.js) | Mixed | Excluded: tens of MB per model and seconds per line on a CPU. |
| Shape Detection `TextDetector` | Browser API | Not usable: see 3.4. |

Libraries that wrap PaddleOCR on ONNX Runtime Web exist (`@gutenye/ocr-browser` MIT, `esearch-ocr` Apache-2.0, `ppu-paddle-ocr` MIT, `client-side-ocr` MIT). They show the approach works in browsers, but the module needs its own post-processing (the constrained decoding of section 5), so it would vendor ONNX Runtime and the models directly, not a wrapper.

### 3.2 Download size

Raw, gzip -9 and brotli -11, in KB, measured on the files themselves. Model weights are floating point and barely compress. Many REDCap servers send `.wasm` and `.onnx` uncompressed, so the raw column is the realistic first download.

| File | Raw | Gzip | Brotli |
|---|---:|---:|---:|
| `ort.wasm.min.js` | 53 | 17 | 15 |
| `ort-wasm-simd-threaded.mjs` | 24 | 9 | 8 |
| `ort-wasm-simd-threaded.wasm` | 14,501 | 3,738 | 2,392 |
| PP-OCRv5 mobile detector (`.onnx`) | 4,713 | 4,424 | 4,335 |
| English PP-OCRv5 mobile recogniser (`.onnx`) | 7,664 | 7,055 | 6,967 |
| **PP-OCR on WebAssembly, total** | **26,955** | **15,243** | **13,717** |
| WebGPU build instead: `ort.webgpu.min.js` + `jsep.mjs` + `jsep.wasm` | 28,944 | 6,790 | 4,049 |
| Tesseract.js: `tesseract.min.js`, `worker.min.js`, core `simd-lstm` `.js` + `.wasm` | 3,048 | 1,106 | 859 |
| `eng.traineddata`, `best_int` (shipped gzipped) | 2,884 | 2,879 | 2,884 |
| `eng.traineddata`, `fast` | 4,017 | 1,916 | 1,595 |
| **Tesseract.js with `best_int`, total** | **5,932** | **3,985** | **3,743** |
| tesseract-wasm: `lib.js`, `tesseract-worker.js`, `tesseract-core.wasm`, plus `fast` data | 5,999 | 2,683 | 2,192 |
| For comparison, the code reader today (zxing-wasm `.js` + `.wasm`) | 962 | 416 | 327 |

The recogniser can be cut a little. The English model's dictionary has 436 characters, and an ID needs 37. Shrinking its last layer to the rule alphabet is possible but changes the model; it is a phase O0 trial, not a plan. (O0, 2026-12-05: that layer is 120 by 438 weights, 0.21 MB of the 7.8 MB model, so the cut would save under 0.2 MB. Not built.)

**Quantisation.** Dynamic INT8 quantisation (`onnxruntime.quantization.quantize_dynamic`) shrank the detector from 4.7 MB to 1.4 MB and left the recogniser at 7.7 MB, but whole-ID reads fell from 79.3% to 35.0% and frames were not faster: ONNX Runtime's WebAssembly integer convolutions are no quicker than its float ones. Static per-channel quantisation with calibration images is the only quantisation worth another try (phase O0).

O0, 2026-12-05: static quantisation (QDQ, per-channel INT8 weights, `quantize_static` in onnxruntime 1.26.0) calibrated on 64 frames of a second synthetic corpus (seed 31337, so the 400 test frames stayed unseen). The recogniser's weights sit in Constant nodes and its file is opset 7, IR 3; it had to be moved to opset 13 with the constants turned into initialisers before the quantiser saw them. On the 400 frames:

| Models | Download | Right IDs | Written without a tap | Wrong without a tap | Wrong offered for a tap | Median frame |
|---|---|---|---|---|---|---|
| Float detector and recogniser | 4.8 + 7.8 MB | 77.0% | 67.3% | 0 | 1 | 623 ms |
| INT8 detector, MinMax calibration | 1.6 + 7.8 MB | 73.5% | 65.3% | 0 | 2 | 635 ms |
| INT8 detector, percentile calibration | 1.6 + 7.8 MB | 69.3% | 61.0% | 0 | 1 | 665 ms |
| INT8 detector and INT8 recogniser (MinMax) | 1.6 + 2.4 MB | 48.8% | 36.8% | 0 | 8 | 751 ms |
| Float detector, INT8 recogniser convolutions only | 4.8 + 3.0 MB | 68.8% | 58.8% | 0 | 5 | 810 ms |

The MinMax INT8 detector is the only usable one: 3.2 MB less to download for 2 points, lost mostly on the hardest frames (80% to 56% right IDs). None was faster in Node. The O0 spike carries it as a second choice to learn whether a phone runs it faster; the INT8 recogniser is dropped.

### 3.3 Speed and memory

Node 24, one thread, the browser builds, 150 frames (clean, small and hard), aiming crop. Times are per frame from the crop to the decoded lines; the constrained decoding adds under 1 ms.

| Engine and setting | Ready (files local) | Median frame | 90th percentile | Detector | Recogniser |
|---|---:|---:|---:|---:|---:|
| PP-OCRv5, detector at 960 px | 0.7 s | 666 ms | 798 ms | 479 ms | 173 ms (69 ms a line, 2 lines) |
| PP-OCRv5, detector at 640 px | 0.9 s | 449 ms | 546 ms | 287 ms | 162 ms |
| PP-OCRv5, INT8 detector | 0.7 s | 611 ms | 7,131 ms | 360 ms | 225 ms |
| Tesseract.js `best_int` | 1.1 to 8.0 s | 850 ms | 2,888 ms | | |

The INT8 detector's 90th percentile is slow because it finds dozens of false boxes on hard frames, each one sent to the recogniser.

In the browser pane, run in the background on efficient cores, the same PP-OCR code took 1.9 s a frame on WebAssembly in the page and 0.33 s on WebGPU (Intel UHD), after a first WebGPU frame of 7.8 s for shader compilation. Tesseract.js took 0.11 s a frame there (its relaxed-SIMD build, in its own worker). These pane numbers compare backends only. A phone is slower than this laptop, so phase O0 measures a mid-range Android and an iPhone before any frame budget is fixed.

Memory in Node, resident set size, the browser builds: 52 MB at start; 147 MB with both PP-OCR sessions loaded; a peak of 191 MB while reading 5 frames. The text reader therefore needs about 140 MB while it is open. Tesseract.js with `best_int` needed about 60 MB. The worker is ended when the dialog closes, which returns the memory.

### 3.4 Native `TextDetector`

- Chrome Platform Status (feature 5644087665360896, updated 2026-09-30) lists the Text Detection API as "In developer trial (Behind a flag)" for desktop Chrome from milestone 168, with no Android, WebView or iOS entry. Safari and Firefox: "No signal".
- In this machine's Chromium 156, `TextDetector` and `BarcodeDetector` are both undefined.
- WebKit has a Shape Detection implementation on Apple's Vision framework behind a feature flag, but no source found says `TextDetector` is on in any shipping Safari.

So no user's browser has it today without a flag. A later release can add it as a fast path where `TextDetector.create()` succeeds, with the same constrained decoding and check on its output.

## 4. The corpus

`temporal_gen_ocr_corpus.py`, seed 20261205, in the style of `tools/gen_scan_corpus.py`: grayscale 1280 by 720 camera frames, a white label on a cluttered background, eight fonts (Arial, Arial Bold, Arial Narrow, Consolas, Courier New, Courier New Bold, Calibri, OCR-A), the ID line plus one or two other lines ("Serum 0.5 mL", "V2 03NOV26", "Store -80C"), and in 30% of labels an "ID: " prefix. Single-mode reads use the aiming frame of `js/camera.js` (`AIM_X` 0.18, `AIM_Y` 0.22: an 819 by 403 crop).

**Three ID families**, each with the rule a field would carry:

| Family | Example | Rule | Why it is in |
|---|---|---|---|
| A | `FC1-0589C` | `[A-Z]{2}[0-9]-[0-9]{4}[0-9A-Z]`, `iso7064_mod37_36` | The ID minter's shape: the pattern says which places hold digits and which hold letters |
| B | `O8S-1Z0B5` | `[0-9A-Z]{3}-[0-9A-Z]{4}[0-9A-Z]`, `iso7064_mod37_36` | Worst case: any letter or digit anywhere, drawn three times as often from O 0 I 1 S 5 B 8 Z 2 G 6 |
| C | `204819374` | `[0-9]{9}`, `damm` | Digit-only IDs |

**Sets.**

- `single`: 8 conditions by 50 labels (20 A, 20 B, 10 C), in these conditions. Clean (cap height 22 to 30 px); small (10.5 to 13 px); angle (8 to 20 degrees and a perspective tilt); blur (Gaussian sigma 1.6 to 2.4, some motion blur); low contrast (ink 105 to 130 on paper 160 to 178); curved (the label wrapped round a tube, its sides squeezed and shaded); JPEG at quality 25 to 40 with uneven light and a glare spot; hard (small, curved, blurred and low contrast together).
- `votes`: 5 consecutive frames of one label, each with a small shift, turn and blur change, for 5 hard conditions by 20 labels.
- `racks`: 8 frames of 12 labels in a 3 by 4 grid, cap height 13 to 17 px, each label turned up to 4 degrees.

Synthetic labels are cleaner than real ones in some ways (no smudged thermal print, no shiny tube) and harder in others (the clutter, the curved shading). The numbers below rank engines and policies. They do not promise the rate on a real tube; phase O0 measures that.

## 5. Results

### 5.1 Engines on 400 single frames

All rows use the same decision policy (section 6.3) without the twin test, so the engines compare on equal terms. "Auto" is written with no tap; "confirm" needs a tap on a marked correction; the confirm column counts right IDs, the next column wrong ones. Tesseract gives text only, so its corrections come from swapping look-alike characters in that text; PP-OCR's come from the recogniser's runner-up characters (5.4).

| Engine and setting | Characters | Whole ID, raw | Right ID after constraint | Auto, right | Auto, wrong | Confirm, right | Confirm, wrong | Refused | Median ms a frame |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| Tesseract.js `best_int`, page mode 11, Otsu | 45.1% | 23.5% | 27.5% | 23.5% | 0 | 4.0% | 3 | 71.0% | 1,019 |
| Tesseract.js `best_int`, page mode 11, Sauvola | 47.8% | 22.3% | 27.3% | 22.3% | 0 | 5.0% | 5 | 70.3% | 1,041 |
| same, with a whitelist of the rule alphabet | 45.3% | 17.8% | 20.8% | 17.8% | 0 | 3.0% | 4 | 77.0% | 1,097 |
| Tesseract.js `fast`, Sauvola, whitelist | 45.4% | 20.0% | 22.8% | 20.0% | 0 | 2.8% | 4 | 75.3% | 1,111 |
| Tesseract.js, crop enlarged 2 times (69 frames, then stopped) | 62.2% | 31.9% | 33.3% | 31.9% | 0 | 1.4% | 0 | 66.7% | 4,779 |
| **PP-OCRv5, detector at 960 px** | **95.7%** | **79.3%** | **93.0%** | **79.3%** | **0** | **13.8%** | **2** | **5.8%** | 623 |
| PP-OCRv5, detector at 640 px | 94.6% | 77.0% | 90.3% | 77.0% | 0 | 13.3% | 2 | 8.0% | 410 |
| PP-OCRv5, detector and recogniser quantised to INT8 | 69.6% | 35.0% | 43.0% | 23.3% | 0 | 19.8% | 4 | 55.8% | 582 |

Tesseract fails on frames where a white label sits on a grey, cluttered background. Its page layout step finds no text at all on many clean frames (the first clean frame tried, `ID: BT3-2109V` in Arial Bold at 26 px, came back empty). Its LSTM reads a line well once it has one; the trouble is finding the line. Preprocessing could find the label first, but that is the job PP-OCR's detector already does, and Tesseract.js's speed in the browser (110 ms a frame in the background pane) does not make up for a reader that misses three IDs in four.

The Tesseract.js milliseconds were measured with three workers sharing the CPU; its browser runs were faster (3.3). They do not change the verdict.

### 5.2 PP-OCRv5 by condition and family

Detector at 960 px, final policy with the twin test:

| Condition | Characters | Whole ID, raw | Auto, right | Auto, wrong | Confirm, right | Confirm, wrong | Choose | Refused |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| clean | 98.2% | 86.0% | 72.0% | 0 | 4.0% | 0 | 16.0% | 8.0% |
| small | 95.6% | 74.0% | 60.0% | 0 | 12.0% | 0 | 24.0% | 4.0% |
| angle | 95.3% | 86.0% | 66.0% | 0 | 6.0% | 0 | 22.0% | 6.0% |
| blur | 86.7% | 62.0% | 58.0% | 0 | 12.0% | 1 | 10.0% | 18.0% |
| low contrast | 99.1% | 92.0% | 78.0% | 0 | 8.0% | 0 | 14.0% | 0.0% |
| curved | 98.4% | 86.0% | 72.0% | 0 | 6.0% | 0 | 18.0% | 4.0% |
| JPEG and glare | 98.7% | 88.0% | 74.0% | 0 | 8.0% | 0 | 18.0% | 0.0% |
| hard | 93.6% | 60.0% | 58.0% | 0 | 22.0% | 0 | 14.0% | 6.0% |
| **all** | **95.7%** | **79.3%** | **67.3%** | **0** | **9.8%** | **1** | **17.0%** | **5.8%** |

| Family | Auto, right | Auto, wrong | Confirm, right | Confirm, wrong | Choose | Refused |
|---|---:|---:|---:|---:|---:|---:|
| A, `FC1-0589C` shape | 86.9% | 0 | 7.5% | 0 | 0.0% | 5.6% |
| B, any letter or digit anywhere | 33.1% | 0 | 15.6% | 1 | 41.9% | 8.8% |
| C, digits and Damm | 96.3% | 0 | 2.5% | 0 | 1.3% | 0.0% |

Nearly all "choose" outcomes are family B. For families A and C the twin test changed nothing: their patterns leave no look-alike pair that the check cannot separate (5.3).

### 5.3 What the check character proves, and where it stops

The hybrid ISO 7064 MOD 37,36 check catches every single wrong character. A read with two wrong characters passes by chance about once in 36 for random errors. OCR errors are not random, though. They are look-alike swaps.

One rack label, `WOV-3OT0K`, was read `WOV-30TOK` with no correction, and the check passed. The reader swapped O and 0 in both places, which is a jump transposition (`O T 0` read as `0 T O`). The hybrid system misses some jump transpositions, and this was one.

That case can be found without the camera. For each ID, list every ID that is one or two look-alike swaps away, fits the pattern, and passes the check: its twins. Counted over 20,000 random IDs per shape:

| Rule shape | IDs with at least one twin |
|---|---:|
| Any letter or digit anywhere, `[0-9A-Z]{3}-[0-9A-Z]{4}` + MOD 37,36 | 21.9% |
| Family B as generated (look-alike heavy) | 47.5% (76 of 160) |
| `FC1-0589C` shape, `[A-Z]{2}[0-9]-[0-9]{4}` + MOD 37,36 | 0.7% |
| Any letter or digit, but IDs drawn without O 0 D Q I 1 L S 5 B 8 Z 2 G 6 | 0.0% |
| `[0-9]{9}` + Damm | 0.0% |

A pattern that fixes digits and letters to their places removes most look-alike pairs before the check is needed. A free alphanumeric pattern leaves one ID in five open to a two-swap misread the check cannot see. So:

- At read time, an ID with a twin is never written without the person choosing between it and its twins.
- At design time, the server can warn about a rule whose pattern allows both members of a look-alike pair in two or more places (section 8, `CodeScanner::warnings()`).

With the twin test there were 0 wrong writes among the 415 writes without a tap (269 single frames, 74 sequences, 72 rack labels). The rule of three puts the upper 95% bound on this corpus at about 0.7% of such writes (3 in 415). Real labels need their own count (phase O0).

### 5.4 Constraint: what it adds and what it costs

The recogniser gives a probability for each character at each of its time steps. The constrained decoder finds the best reading that fits the rule's pattern, position by position, with CTC Viterbi (under 1 ms for an ID). It then offers the runner-up character at one or two places as alternatives, so the check can choose.

- It lifted the right ID from 79.3% (raw reads) to 93.0% of frames at 960 px.
- Every reading that differs from the raw read in any place is a correction, and a correction is never written silently: it is shown with the changed characters marked, and written on a tap.
- The cost is wrong offers. With no floor on the alternative's probability, 8 of 400 frames offered a wrong ID to confirm, two of them the line "V2 03NOV26" forced into the family B pattern as `V20-NOV26`. A floor of e^-10 on the constrained path's probability (chosen on the 640 px run, then applied unchanged to the 960 px run and the vote set) cut that to 2. Those 2 are wrong IDs a tired person could tap through; the confirm view must make the changed characters hard to miss.
- A floor on the auto read's probability was tried as a defence against the rack misread (its path probability was 0.39). Stopping it took a floor of 0.45, which moved 15 points of right writes to confirm (79.3% to 64.0%); a floor of 0.22 let it through. The twin test is the better defence because it targets the actual failure and costs nothing on families A and C.

### 5.5 Several frames

In the vote set each label has five frames. Final policy, twin test on:

| Policy | Auto, right | Auto, wrong | Confirm, right | Confirm, wrong | Refused or choose | Frames used |
|---|---:|---:|---:|---:|---:|---:|
| First frame only | 70% | 0 | 11% | 1 | 18% | 1.00 |
| Write on the first frame that gives auto; else two frames agreeing on a confirm (A5) | **74%** | **0** | 8% | 2 | 16% | 1.87 |
| Two frames must agree (V2) | 66% | 0 | 16% | 2 | 16% | 2.59 |
| Three frames must agree (V3) | 64% | 0 | 15% | 1 | 20% | 3.46 |

Agreement between frames did not catch errors the single-frame policy missed, because consecutive frames of one label make the same mistake. More frames buy a second chance instead. A frame that refuses is often followed by one that reads. A5 is the default. Requiring agreement makes the person hold the camera longer for nothing.

### 5.6 Multiple mode: racks

8 frames, 96 labels, whole frame, detector at 1280 px.

| Policy | Auto, right | Auto, wrong | Confirm, right | Confirm, wrong | Not read |
|---|---:|---:|---:|---:|---:|
| Without the twin test | 84 | 1 | 9 | 0 | 3 |
| With the twin test | 72 | 0 | 4 | 0 | 20 |

19 of the 20 labels not read with the twin test were family B (twins, so "choose"). Families A and C (60 labels): 56 written without a tap, 3 to confirm, 1 not read.

The IDs written followed the rack's order in all 8 frames once `order()` in `js/scanner.js` was given 3 times the text line's height as the symbol height. With the bare line height (13 to 17 px) rows split, because labels in one row sit up to 30 px apart in height. A rack frame (24 text lines) took 3.6 to 7.1 s in Node at 1280 px, with other work on the machine; multiple mode for text is a "hold still for a few seconds" mode, not a sweep.

## 6. How it would work

### 6.1 Single mode

The Text side reads only inside the aiming frame, as the code reader does since SR-1. For each frame it crops the aiming frame, detects lines, recognises each and decodes each line against the rule. Lines that fit no alternate of the rule are dropped ("Serum 0.5 mL"). If two different IDs fit, nothing is written and the status says "Two IDs are inside the frame", as for codes. One frame is read at a time; the next starts when the last ends, so a slow phone reads less often instead of queueing.

### 6.2 Multiple mode

The Text side reads the visible part of the frame (`img.view`), as the code reader does. IDs written without a tap go in through the existing `take()` in reading order, one write per frame, with de-duplication, Undo last and the `expectedIds` stop unchanged. IDs that need a tap go to a "Check these" list under the codes list, each with the read marked and an "Add" button; tapping adds it through the same `take()`. A rack held in view keeps being read; IDs already in the field count as "already in this field" as for codes.

### 6.3 The four outcomes

For each line, from the candidates that fit the pattern and pass the check:

| Outcome | When | What the person sees | Written |
|---|---|---|---|
| Write | One ID passes, read with no correction, no twin | "Read FC1-0589C." as for a scanned code | At once |
| Confirm | One ID passes, but only after a correction (a character outside the pattern, or a runner-up character) | The ID with each changed character highlighted and named in words: "Read FC1-O589C. The 5th character was read as the letter O; this field takes a digit there. Use FC1-0589C?" Buttons: "Use FC1-0589C", "Read again" | Only on the tap |
| Choose | Two or more IDs pass equally, or the ID has a look-alike twin | "This could be either:" with one button per ID, characters that differ highlighted; "Read again" | Only on the tap |
| Refuse | Nothing passes the check | "Could not read an ID that passes this field's check. Hold the label closer, or type it." The raw read is shown, not written | Never |

The changed characters are shown with `textContent` and an `aria-label` that names each change ("the letter O read as the digit 0"), so a screen reader says what the eye sees. The Confirm and Choose buttons get focus, and Enter does not choose for the person: a tap or a click on a named button does.

### 6.4 Fields with no check character

A rule with `"algorithm":"none"` has only its pattern. Nothing proves a read, and look-alikes the pattern allows cannot be resolved. For such fields:

- no read is written without a tap: every read is at best "Confirm", with the read shown in an editable box;
- the read is offered only after two frames agree on it (A5's second half), to filter a one-frame misread;
- the design-time warning says that text reading on this field has no proof and names the look-alike pairs its pattern allows.

The alternative is to refuse the Text side on rules without a check. Decision OD5 asks.

## 7. Loading, speed budget and the `scan` contract

**What loads when.**

- A form page: nothing new. The page config carries the per-field `ocr` flag only for fields that have it (about 20 bytes a field), and `js/engine.min.js` grows by a few lines.
- The first press of Scan: unchanged. `js/camera.js`, `js/scanner.js` and zxing-wasm, about 0.4 MB gzipped.
- The first switch to Text: `js/ocr.js`, `js/ocr-worker.js`, ONNX Runtime and the two models, 27 MB raw, 15 MB gzipped. The dialog shows "Loading the text reader (15 MB)…" with a progress bar from the `fetch` body. On 10 Mbit/s mobile data that is 12 to 22 s; on 50 Mbit/s, 2 to 4 s; after that the browser cache answers. The code reader keeps working while it loads.
- The code reader's loop stops while the Text side is shown, so the QR path pays nothing on pages where nobody uses text, and the two never fight for the CPU.

**How text reading is asked for.** The current `scan` key takes `true`, `false`, `"single"` and `"multiple"`. Options:

| Option | Contract | For | Against |
|---|---|---|---|
| a. New words for `scan`, such as `"text"`, `"text-multiple"` | `scan` grows | One key | Mixes two questions (which mode, which reader) in one value, needs a word per combination, and breaks the rule that the mode follows the type |
| **b. New key `"ocr"`: `false` (default), `true`, `"first"`** | `scan` unchanged | Per field, so a designer turns it on where labels are printed text; off by default, so no page downloads 15 MB by surprise; independent of the mode | One more key in the parser, the dialog and the docs |
| c. A Text side on every scan dialog, behind a project setting | No rule change | Nothing to configure per field | Every field gets it, including fields with look-alike twins and no check; the warning cannot be per rule |
| d. Dialog-only switch, always on | None | Simplest | Same as c, and no way for a project to keep the 15 MB off phones |

Option b is recommended. `"ocr": true` adds a "Code | Text" switch to the dialog with Code first; `"ocr": "first"` opens on Text, for fields whose labels carry no code at all. The dialog remembers the side last used for the rest of the page visit, as it does the zoom. `"scan": false` with `"ocr": true` gives no button and a configuration warning, the same treatment `scan` mistakes get after SR-32. A system setting, `camera-ocr-disabled`, removes the Text side everywhere and the files are never named to a page.

**Frame budget.** The detector costs most. The frame given to it is the aiming crop in single mode (819 by 403 at a 1280 by 720 frame) and is scaled so its long side is at most 960 px (640 on a phone if phase O0 shows the difference is small: 77.0% against 79.3% raw reads here). The recogniser runs once per detected line, 60 to 70 ms a line in Node.

## 8. Design sketch

Files, against the existing layout:

| Part | File | Change |
|---|---|---|
| Rule key | `php/AnnotationRules.php`, `php/CodeScanner.php`, `php/modes.json` | `ocr` added to `JSON_KEYS` and the check mode's `branchKeys` and `serverKeys`, read strictly like `scan`, a wrong value a warning (not a configuration error), per SR-32. `CodeScanner::fields()` adds `"ocr": true` or `"first"` to the field's `scanFields` entry, with the rule's templates: for each alternate, the character set of each position when the pattern has a fixed length (built from the same pattern parser that `CheckCharacter::patternOverlap` uses), else the alphabet. `CodeScanner::warnings()` gains the look-alike warning (5.3) and the no-check warning (6.4). |
| Settings | `config.json`, `UniversalValidator.php` | Dialog checkbox "Offer reading printed text (OCR) in the scan dialog" (`camera-ocr`) on Single value and Pooled rules; system setting `camera-ocr-disabled`. |
| Files list | `php/code_scanner.json` | An `ocrAssets` block beside `assets`: `ocr`, `ocrWorker`, `ort`, `ortGlue`, `ortWasm`, `det`, `rec`, `dict`. Named to a page only when a field on it has `ocr`. |
| Engine | `js/engine.js` | `QRID_scanOpen` passes `ocr`, the templates and `ocrAssets` in `ctx`; nothing else. |
| Dialog | `js/camera.js` | A "Code / Text" switch (a two-button group with `aria-pressed`) when `opts.sides` is given; a progress bar for a long load. |
| Reader | `js/scanner.js` | Stops its loop while Text is shown; exposes `take()` and `accept()` to `js/ocr.js` so writes keep one path. |
| Text side | `js/ocr.js` (new, loaded on the first switch to Text) | The four outcomes (6.3), the twin test (calls `ctx.members()` on each twin, so the field's own parser and check decide), A5 voting, the Confirm and Choose views, the "Check these" list in multiple mode. |
| Worker | `js/ocr-worker.js` (new) | Loads ONNX Runtime with `importScripts`, sets `ort.env.wasm.wasmPaths` to the module's own URLs (never a CDN; a DOM test fails on any outside URL, as for zxing), creates the two sessions from bytes it fetched, and answers each frame with lines: box, raw read, and the constrained candidates for the templates it was given. The study's `temporal_ocr_worker.js` showed that this starts in a classic worker and reads. |
| Vendored code | `js/vendor/onnxruntime-web/` | `ort.wasm.min.js`, `ort-wasm-simd-threaded.mjs` (copied as `.js`, see below), `ort-wasm-simd-threaded.wasm`, `LICENSE`, `ThirdPartyNotices.txt`, pinned in `tools/vendor_pins.json` like zxing-wasm. |
| Models | `js/vendor/ppocr/` | `det.onnx`, `rec.onnx`, `dict.json` (the recogniser's characters, taken from its `inference.yml`), `LICENSE` (Apache-2.0), `NOTICE.md` with the repository, commit and SHA-256. `tools/vendor.cjs` gains entries with no npm tarball: files pinned by URL at a commit and by SHA-256, which its `extra` mechanism nearly does already. |
| Wording | `php/scanner_text.json` | The Text side's words, through the same catalog and `camera-scan-text` setting. |
| Tests | `tests/ocr_corpus_js.cjs`, `tests/scanner_dom_js.cjs`, `tests/code_scanner_php.php` | A committed corpus of about 40 label PNGs (about 3 MB) decoded through the vendored models under Node, with expected outcomes per policy; the DOM suite with a fake worker for the four outcomes, the switch, the load progress and the outside-URL guard; the key matrix and the warnings in PHP. |

**Why `.mjs` becomes `.js`.** ONNX Runtime loads its glue with `import()`. Browsers refuse a module script whose response is not a JavaScript MIME type, and IIS has no mapping for `.mjs`. Saving the file as `.js` and pointing `ort.env.wasm.wasmPaths.mjs` at it avoids a new server requirement.

**Writing the value.** Every write goes through `QRID_writeReturned` as scanned codes do, so REDCap's events, calculations, branching and the field's own check run the same way.

## 9. Phases

Each phase is a branch off main, merged after its suites pass and its review findings are fixed.

**O0: spike on real labels and devices, no merge.**

- Print 50 labels of each kind: tube labels from the project's label printer, cryovial caps, a form header, medicine boxes. Read each on an iPhone (Safari), a mid-range Android (Chrome) and a Windows laptop webcam.
- Measure per device: cold load over the real network, time a frame, memory (iOS kills tabs that grow too large), and the four outcomes against the truth.
- Try static per-channel quantisation of both models, and a recogniser cut to the ID alphabet. (Done offline 2026-12-05, section 3.2: only the INT8 detector is worth a device test; the cut saves under 0.2 MB.)
- Gate: on family A or C style rules, at least 80% of labels written without a tap within 5 frames; no wrong write without a tap in at least 500 reads; a median frame under 1.5 s on the Android phone.

**O1: contract and vendoring (server).** The `ocr` key, warnings, settings, `ocrAssets`, pins and notices, the package rules for the new files. Tests: the key matrix, the warnings, `tests/registry_php.php`, `vendor.cjs --check`.

**O2: worker and decoder.** `js/ocr-worker.js`, the constrained decoder, the twin test; the Node corpus test on the real models.

**O3: single mode.** The Code / Text switch, the load progress, the four outcomes, photo reading through the same worker. DOM tests.

**O4: multiple mode.** Reading order with the 3 times line height, one write per frame, the "Check these" list, `expectedIds`. DOM tests with a rack.

**O5: docs, review, live acceptance.** README, user guide, examples guide, `docs/INSTALL.md` (section 10), CHANGELOG, the package test, an adversarial review, a run sheet on pid 149.

## 10. Privacy and server needs

Frames stay in the browser, as for codes. Nothing is uploaded, stored or logged, and the model files come from the module folder. The install guide (`docs/INSTALL.md`) would gain these points.

- **Disk and package.** The module folder and its release archive grow by about 27 MB (the ONNX Runtime `.wasm` and the two models; zip compression saves little on model weights).
- **File types.** `.onnx` files are fetched as bytes; any MIME type works, but IIS answers 404.3 for an extension it does not know, so IIS needs a MIME map for `.onnx` (`application/octet-stream`). `.wasm` is already listed. No `.mjs` (section 8).
- **Content-Security-Policy.** Nothing new: `'wasm-unsafe-eval'` in `script-src` and `worker-src 'self'`, as the code reader needs. The worker fetches the models from the same origin (`connect-src 'self'`).
- **Threads.** None: REDCap pages are not cross-origin isolated, so ONNX Runtime runs on one thread. The module does not ask servers to send COOP/COEP headers, which would break other parts of REDCap.
- **Compression.** Optional: a server that gzips `application/wasm` cuts the runtime from 14.5 MB to 3.7 MB on the wire.
- **The off switch.** `camera-ocr-disabled` for a server that cannot take the size or the CPU.

## 11. Risks

| Risk | What reduces it |
|---|---|
| Real labels read worse than synthetic ones (thermal print, gloss, condensation on frozen tubes) | Phase O0 measures 200 real labels before anything is built; the gate there decides go or no-go |
| A wrong ID written without a tap | Writes without a tap need no correction, a passing check and no twin; measured 0 in 596 such writes here; the rule of three gives an upper bound of about 0.5% on this corpus; O0 counts again on real labels |
| A person taps "Use" on a wrong correction | Corrections marked and named in words; the Confirm view never takes Enter as consent; 2 wrong offers in 400 frames here |
| Fields whose pattern allows look-alikes everywhere | Twins become "Choose", never a silent write; a design-time warning names the pairs; the docs recommend patterns that fix digits and letters to their places |
| Slow phones | One frame at a time, detector at 640 to 960 px, aiming crop only; O0 measures a mid-range Android; text is offered, never forced |
| 15 to 27 MB download on mobile data | Loaded only on the first switch to Text, with a progress bar and the size stated; off by default per rule; a system switch |
| Memory on iPhones | About 140 MB while the Text side is open (measured in Node); the worker ends when the dialog closes; O0 measures it on an iPhone, where Safari closes tabs that grow too large |
| ONNX Runtime fetches from a CDN | `wasmPaths` set to module URLs; a DOM test fails on any outside URL; O0 checks the network panel |
| Model provenance | Pinned by Hugging Face commit and SHA-256; Apache-2.0 notice shipped |
| ONNX Runtime changes its loading between versions | Pinned version; the worker test runs the real files in CI |

## 12. Decisions needed

Each has a default. Say which to change.

| # | Question | Default |
|---|---|---|
| OD1 | Build it at all, after the O0 spike | Yes, if O0 passes its gate |
| OD2 | Engine | PP-OCRv5 mobile detector + English recogniser on ONNX Runtime Web 1.31 (WebAssembly). Tesseract.js rejected on accuracy |
| OD3 | How a field asks for text reading | New key `"ocr"`: `false` by default, `true` (Code side first), `"first"` (Text side first); `scan` unchanged; system setting `camera-ocr-disabled` |
| OD4 | When a read is written without a tap | No correction, the check passes, no look-alike twin. Everything else needs a tap |
| OD5 | Rules without a check character | Text side allowed; every read needs a tap and two agreeing frames; a design-time warning |
| OD6 | Rules whose pattern allows look-alike pairs in two or more places | Text side allowed with a design-time warning; reads with twins shown as choices |
| OD7 | Detector size | 960 px; 640 px on phones if O0 shows less than 3 points lost |
| OD8 | Several frames | A5: write on the first frame that qualifies, within 5; corrections need two agreeing frames |
| OD9 | Where the 27 MB of files live | Inside the module package, pinned like zxing-wasm. The alternative is an optional "text reader pack" an administrator adds |
| OD10 | WebGPU | Not in the first release: its build is 29 MB more, and the first frame waited 7.8 s for shader compilation in the pane; revisit after O0 |
| OD11 | Photos ("Use a photo instead") on the Text side | Yes, single-frame policy |
| OD12 | Multiple mode | Writes without a tap go in per frame in reading order; corrections and choices wait in a "Check these" list |
| OD13 | Native `TextDetector` | Not now (behind a flag in desktop Chrome only); add as a fast path when it ships |
