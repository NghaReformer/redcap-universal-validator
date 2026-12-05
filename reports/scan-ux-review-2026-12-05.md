# Camera scanning: user-experience review (2026-12-05)

The question for this review is where the Scan button slows data entry down or lets a wrong value in, for five kinds of user, and what would fix it. It covers the scan button on `@UVALIDATE` fields as built on branch `claude/qr-barcode-scanner-tag-bab86e`.

Line numbers cite commit 3595550. The `scan-p3-wargame` session was changing `js/` while this review ran (findings P3W-1 to P3W-26 in `reports/scan-p3-wargame-2026-12-05.md`, uncommitted). Where that work already covers a point, the issue below says so and is not repeated as new.

No feature code was changed. The probes are in the session scratchpad (`temporal_decode_bench.cjs`, `temporal_slow_server.py`).

## How it was measured

- The stand-in form `tools/temporal_scan_e2e.html` in the built-in browser pane, served from the worktree, with the corpus pictures as a fake camera (`?scene=`, `?seq=`). Worker messages, `drawImage` and `getImageData` were timed by wrapping them in the page.
- The vendored reader (`js/vendor/zxing-wasm/`) under Node 24, on each corpus picture drawn onto a 1280×720 frame as `js/camera.js` hands it over, with and without a noise texture that stands in for a bench surface. Five runs each, median reported.
- A local server that holds every request 300 ms and caps the link at 1 Mbit/s, for the first press on weak Wi-Fi.
- Phone layouts by viewport emulation (375×812, 360×640, 740×360).

Limits of these numbers:

- Every timing comes from one Windows desktop CPU. No phone was measured. Where a phone figure appears it is marked as an estimate (3 to 5 times this desktop for a mid-range phone, more for an old one) and belongs in the phase 0 device runs.
- The fake camera is a canvas stream, so camera start-up time and autofocus are not measured.
- Late in the session other sessions held the machine at 91 % CPU. Runs from that period (the Code 128 timings) are used for counts of decodes, not for their durations.

## Measurements

| What | Result |
|---|---|
| First press, cold, localhost | Reader ready 669 ms after the press, QR value written at 866 ms |
| First press after a reload (files in the HTTP cache) | QR value at 473 ms |
| Later presses on the same page | 496 to 661 ms in three runs, 1,614 ms in a fourth; the camera is asked for again on every press |
| First press, cold, 1 Mbit/s and 300 ms per request | `camera.js` 0.67 s, then `scanner.js` 0.75 s, then `scanner-worker.js` 0.39 s, then the `.wasm` 8.15 s, then `zxing-reader.js` 0.61 s, one after the other: 10.6 s from the press to the last byte |
| Same page reloaded on that link | No request for any scanner file (served from the HTTP cache) |
| Decode, nothing in view, in the page | 89 ms mean (p90 105 ms) per 1280×720 frame; one look every 183 ms, 5.5 a second; the worker is busy about half of one desktop core while the camera shows nothing |
| Frame grab on the page's thread | `drawImage` 3.2 ms plus `getImageData` 3.5 ms a frame, and a new 3.7 MB pixel buffer each frame (about 20 MB/s to collect) |
| Decode in Node, 1280×720, as the worker asks (`tryHarder`, all formats) | blank 87 ms; textured blank 154 ms; QR label 38 ms, textured 217 ms; Code 128 26 ms, textured 225 ms; rack of 12 QR codes 45 ms |
| Same frames with `tryHarder: false` | textured blank 53 ms, textured QR 40 ms, textured Code 128 38 ms; every corpus code still read |
| Same frames, 2D formats only / 1D formats only | textured blank 99 / 65 ms |
| Smaller frames, blank | 960×540 51 ms, 640×360 48 ms |
| Reader start | Compile and start from bytes 19 ms (Node); WebAssembly memory 21.25 MiB at start and unchanged after the whole bench (about 490 decodes). Worker memory in the browser was not measured, because a page cannot read it without cross-origin isolation |
| QR, single mode | Written after the first look once the reader is ready (about 200 ms) |
| Code 128, single mode | Written after the third look every time (looks alternate between the whole frame and the enlarged centre, and two reads must come from the same kind of look) |
| Rack of 12 QR, multiple mode | All 12 in one look (128 ms), in reading order |
| Same tube shown again after 1.0 s away | Nothing happens; the status line keeps the earlier sentence |
| Same tube shown again after 2.2 s away | "Already in this field: FC1-0589C." in red; no sound (the only beep was for the first read) |
| Phone 375×812, multiple mode | Done, Undo last and Use a photo sit at 784 to 828 px, below the screen's 812 px |
| Phone 360×640, multiple mode | Those buttons at 619 to 663 px, below 640; the dialog scrolled so that the top of the camera picture is cut |
| Phone in landscape, 740×360 | The dialog is 568 px (single) or 687 px (multiple) tall in 346 px; only 190 or 110 px of the 340 px camera picture is on screen |

## Taps and seconds, by user

| User and task | Taps | Time to a saved, checked value |
|---|---|---|
| Nurse, phone in one hand, one specimen ID (QR) | Scan, then Save: 2. On an iPhone whose Safari asks for the camera, plus Allow on every new page: 3 | Measured on desktop: 0.5 s from the press to the value with the files cached; camera start-up on the phone comes on top. The first press of the day on weak Wi-Fi waits about 10.6 s for downloads before the reader runs |
| Lab tech, 96 tubes one by one, pooled field with `expectedIds` 96, phone on a stand | Scan, then Save: 2; the camera stops at 96 by itself | Per tube on this desktop: QR or Data Matrix one look (40 to 220 ms by background), Code 128 three looks plus two 80 ms pauses (0.3 to 0.9 s). 96 Code 128 tubes spend 30 to 90 s waiting on the reader here, an estimated 2 to 4 minutes on a mid-range phone, before any handling time |
| Data clerk, desktop, USB hand-held scanner | None per code in a pooled field. In a single-value field the scanner's Enter saves the form after the first ID | Hand-held speed; the clash between Enter and Tab suffixes is issue U-6 |
| Participant, own phone, survey | Scan, browser prompt, Allow, then Submit: 3 | Depends on aim; nothing on screen helps when no code reads (U-13) |
| Old Android phone, weak Wi-Fi, poor light | As the nurse, plus Light: 3 | Cold first press about 10.6 s at 1 Mbit/s; an estimated 0.5 to 1.5 s per look on a textured bench, so a Code 128 tube needs 2 to 5 s to read |

## Already being fixed

The phase 3 wargame session is fixing these in the working tree, so they are left out below:

- A code in which a pooled rule reads no ID (a box's EAN-13, a rack's own label, a URL) is refused instead of added (P3W-8).
- A frame with more new codes than the field still takes adds none of them (P3W-2); single mode reads the aimed tube when a whole rack is in view (P3W-5).
- On a computer the multiple-mode dialog opens with focus in "Type a code", so a hand-held scanner works inside it (P3W-16).
- The zoom slider gets a 24 px target and the read flash respects reduced motion (P3W-17); Undo last keeps focus in the dialog (P3W-15).
- The docs say to set a hand-held scanner's suffix to Enter for pooled fields, and that field order is the order of first reads (P3W-22, P3W-23).

## Issues, ranked by benefit to data entry

The order weighs how many people meet the issue, how often, and whether it costs time or a wrong value. U-1 to U-6 slow or spoil entry for most users on most days; U-16, U-21 and U-22 matter to fewer projects and cost the most. "Cheap win" marks a change of a day or less with no new setting.

### U-1 (cheap win) On a phone, Done and Undo last are off the screen in multiple mode, and landscape hides the camera

- **Who and when.** Anyone scanning a pooled field on a phone; anyone who turns the phone sideways to fit a rack in the picture.
- **What goes wrong.** In portrait the action row sits under the bottom edge on a 375×812 and on a 360×640 screen, so the person has to scroll the dialog to press Done or Undo last, and the picture moves while they do. In landscape the phone layout does not apply (it keys on `max-width: 600px`), the dialog keeps its fixed 340 px picture and grows past the screen, and most of the camera picture is scrolled away.
- **Evidence.** Layout table above. The picture height is fixed at 340 px, or 55vh under 600 px wide (`js/camera.js:81`, `js/camera.js:101-102`); nothing in the CSS handles a short screen.
- **Proposal.** Keep the actions in a bar fixed to the bottom of the dialog (`position: sticky; bottom: 0`) and size the picture to what is left (`height: calc(100dvh - header - controls)`), with the list of codes in a scrolling area of its own. Add a short-screen layout (`max-height: 500px`) that puts the controls beside the picture. Check that Done stays visible with 12 codes listed.
- **Cost.** CSS in `js/camera.js`, a DOM test for the bar, about half a day.
- **Effect.**
  - Speed: no scroll before every Done or Undo.
  - Accuracy: the person sees the picture and the count together.
  - Resources: none.

### U-2 (cheap win) A 1D barcode takes three looks to read, where a QR code takes one

- **Who and when.** The lab tech with Code 128 tube labels, the old phone, every 1D label.
- **What goes wrong.** A 1D code must be read twice on consecutive looks of the same kind (`js/scanner.js:510`). The looks alternate between the whole frame and the enlarged centre (`js/scanner.js:454`), and each kind keeps its own count (`js/scanner.js:489`, `js/scanner.js:512`). A code that reads in both kinds is still accepted only on the third look. The rule applies to Code 128, EAN-13 and UPC as well (`js/scanner.js:45-46`), whose symbols carry a mandatory check character that zxing-cpp verifies before it returns the text. The reader also asks two scan lines in the frame to agree already (`minLineCount: 2` in the vendored build's defaults).
- **Evidence.** Every Code 128 read in the pane came on the third decode; QR on the first. At 26 to 225 ms a decode plus 80 ms between looks, that is 0.3 to 0.9 s a tube here and several seconds on a slow phone.
- **Proposal.** Count a read on any look, whatever its kind, so two consecutive looks confirm. Keep the second read only for formats with no mandatory check character (Code 39, ITF, Codabar); take Code 128, Code 93, EAN and UPC on the first read. The field's own check character still runs on the value afterwards. This changes D8 of the plan (decision 1 below).
- **Cost.** A few lines in `seen()`, the `LINEAR` table split in two, tests in `tests/scanner_dom_js.cjs`. Half a day.
- **Effect.**
  - Speed: Code 128 and EAN from three looks to one; Code 39 and ITF from three to two.
  - Accuracy: unchanged for the formats that keep two reads; for the others the symbol's own check and the rule's check guard the value.
  - Resources: fewer looks per read.

### U-3 Every look runs the reader's slowest search, all the time, even with nothing in view

- **Who and when.** The old Android phone, any long multiple-mode session, anyone who leaves the dialog open while they fetch the next tube.
- **What goes wrong.** Every look asks for `tryHarder` and every format (`js/scanner-worker.js:83`) on a 1280 px frame (`js/camera.js:49`), one every 80 ms after the last answer (`js/scanner.js:54`, `js/scanner.js:440`), whether or not anything was found. On a textured surface a look costs 154 to 225 ms here; a phone at 3 to 5 times slower manages one or two looks a second. The camera, the reader and the torch all stay at full power while the person is looking away.
- **Evidence.** With nothing in view the worker answered 5.5 looks a second at 89 ms each, about half a desktop core. `tryHarder: false` read every corpus code at 38 to 53 ms on the textured frames, 4 to 5 times faster.
- **Proposal.** Three changes, each measurable on its own.
  1. A fast look (`tryHarder: false`) on most frames, and the full search only on every third look or on the enlarged centre.
  2. After 5 s with no code found, slow to about three looks a second; go back to full speed on the first code found.
  3. A project setting `camera-scan-formats` (plan section 3 left `scanFormats` out until slow decoding showed up; it has). 2D-only looks cost about half; 1D-only about 40 %.
- **Cost.** One to two days with the device runs to set the numbers.
- **Effect.**
  - Speed: on a slow phone, more looks a second while a code is in view, so faster reads.
  - Accuracy: none lost if the full search still runs regularly.
  - Resources: an estimated 3 to 5 times less reader work while the camera shows a bench, less heat and battery.

### U-4 Single mode writes whatever code is in the frame, then closes, even when it is not this field's kind of ID

- **Who and when.** The nurse aiming at a kit with a lot-number QR beside the ID label; a participant scanning a box barcode; a specimen bag carrying a requisition barcode.
- **What goes wrong.** The first confirmed read in the frame is written and the dialog closes (`js/scanner.js:525-541`). Single mode has no view of the field's rule, so a code with no ID shape at all goes in and the red message appears under the box. The person opens the dialog again and aims again. With two codes in the frame the scan is refused outright, even when only one of them has the field's shape (`js/scanner.js:498-501`). Pooled fields gained this knowledge in P3W-8 through `ctx.members`; single fields have no counterpart.
- **Evidence.** The engine hands every field a `members()` (`js/engine.js:11906`), but it answers only for a pooled rule: `QRID_scanMembers` reads `UV_pooledVariants` and returns null for a single-value field (`js/engine.js:11686-11704`).
- **Proposal.** Give single mode a `verdict(text)` from the engine: the shape check and the check character of the rule that applies now. Then:
  - a code with no ID shape is not written; the camera stays on and the status says "That code is not an ID for this field";
  - two codes in the frame, exactly one with the field's shape: take that one;
  - a 1D code without its own check (Code 39, ITF, Codabar) whose check character fails waits for a second identical read before it is written, since a misread is the likely cause; a 2D code that fails is written as now, since it is the label that is wrong and the person must see it.
- **Cost.** An engine hook beside `QRID_scanMembers` and the single-mode branch in `seen()`. One to two days with tests.
- **Effect.**
  - Speed: no second open after a wrong code (an estimated 3 to 5 s each).
  - Accuracy: fewer wrong-kind and misread values stored. Typed values are untouched. The stored value of a 2D read is still exactly what the label says.

### U-5 The first press downloads five files one after another, and nothing warms the reader up before it

- **Who and when.** The first scan of a module version on each device; most of all the old phone on weak Wi-Fi.
- **What goes wrong.** `camera.js` loads before `scanner.js` (`js/engine.js:11808`); the worker starts only after both; the worker fetches the `.wasm` and only then fetches `zxing-reader.js` (`js/scanner-worker.js:42-46`). Each step waits for the one before. The `.wasm` goes over the wire at full size unless the server compresses `application/wasm`, which Apache's usual `AddOutputFilterByType DEFLATE` lists leave out (to check on pid 149's server). Nothing starts before the press.
- **Evidence.** On the 1 Mbit/s, 300 ms link the chain took 10.6 s from the press to the last byte, of which 2.4 s is the four small files waiting their turn. The plan gives the `.wasm` as 946 KB, 413 KB gzipped.
- **Proposal.**
  - At the press, start all five downloads together: both scripts with `async = false` keep their order, the worker starts at once, and inside it the `.wasm` and the reader script are fetched in parallel.
  - Start the downloads on `pointerdown` of the Scan button and on focus of a scan field (100 to 300 ms before the click, more on focus). This costs nothing on pages where no one scans.
  - Prefetch into the HTTP cache when the browser is idle after load, on pages with a scan button, only when `navigator.connection.saveData` is off and `effectiveType` is `4g` (decision 2). The files are versioned (`?v=`) and cached across pages, so this is one download per device per module version.
  - Document compression of `application/wasm` in INSTALL, or ship a gzipped `.wasm` that the worker unpacks with `DecompressionStream`, falling back to the plain file.
- **Cost.**
  - Parallel loads and the press-time start: half a day.
  - Idle prefetch: half a day.
  - Gzipped `.wasm`: a day with the vendor pins.
- **Effect.**
  - Speed: on that link, about 8.5 s instead of 10.6 s with parallel loads, about 3.6 s with a gzipped `.wasm`, and close to nothing at the press when prefetched.
  - Resources: one extra download per device per version for pages that never scan, and only on good connections.

### U-6 A hand-held scanner has one suffix, and the form needs two

- **Who and when.** The data clerk with a USB scanner on a form that holds a single-value ID field and a pooled field.
- **What goes wrong.** In a pooled Text field Enter adds the separator (`js/engine.js:11718-11741`), and the docs tell people to set the suffix to Enter (`docs/USER_GUIDE.md:857-863`). In a single-value Text field Enter is still REDCap's save, whose keydown handler calls `dataEntrySubmit` (`js/engine.js:5344-5356`), so the first scanned ID saves the form and leaves the page. A Tab suffix fixes single fields and breaks pooled ones (P3W-22). Scanning into a box that already holds text also appends to it, unless the person selects it first.
- **Proposal.** Enter in a single-value Text field that has a scan rule moves to the next field and selects its content, so the next scan replaces it. `"enter":"save"` keeps REDCap's Enter, as on pooled rules. This extends `enterFields` to single fields (decision 3).
- **Cost.** One to two days: the server map, the key on single rules, the Configure dialog checkbox, tests.
- **Effect.**
  - Speed: a clerk scans a whole form with the hand-held, no mouse.
  - Accuracy: no half-filled saves, no appended IDs.
  - Resources: none.

### U-7 (cheap win) A busy bench cannot hear what happened

- **Who and when.** The lab tech looking at the tubes, not the screen.
- **What goes wrong.** Only an added code makes a sound (`js/scanner.js:625`), an 80 ms tone at 880 Hz and gain 0.08 (`js/scanner.js:320-332`), quiet next to a centrifuge. "Already in this field", a refused code and "Two codes are inside the frame" are silent and only change the status line. Vibration works on Chrome for Android only. The count is 14 px text. A tube shown again within 1.5 s changes nothing at all, so the tech holds it longer, unsure whether it was seen. In single mode the "Read X" line shows for no time at all, because the dialog closes in the same step (`js/scanner.js:537-541`).
- **Evidence.** Hold and beep runs in the measurement table.
- **Proposal.**
  - Three sounds, louder by default (gain about 0.3): a short high tone for added, two short low tones for already in the field, one long low tone for refused.
  - A Sound on/off button remembered on the device, for clinics and participants at home.
  - The count drawn large ("9 / 12") where it can be read at arm's length.
  - In single mode, hold the read picture with a green outline on the code for about 250 ms before the dialog closes, so the person sees which label was taken.
- **Cost.** Half a day, plus catalog keys for the button.
- **Effect.**
  - Speed: fewer double presentations and second looks at the screen.
  - Accuracy: duplicates and refusals noticed when they happen.
  - Resources: none.

### U-8 Several scan fields on one form mean several opens and several camera starts

- **Who and when.** The nurse with participant ID, kit ID and tube ID on one form.
- **What goes wrong.** Each field is a separate press, a fresh `getUserMedia` (`js/engine.js:11856`) and a camera that has to start and focus again, about half a second to one and a half on phones (device runs to confirm). After each read the dialog closes and focus returns to the box (the user's choice).
- **Proposal.** An opt-in project setting, "After a read, go on to the next scan field". After a single-mode read, when the next scan field on the page is empty, the dialog keeps the camera running and its title changes to that field, with a Skip button. Each read is written and announced as now. When the chain ends, focus returns to the last field's box, so the user's rule still holds (decision 5).
- **Cost.** Two days: the chain in `QRID_scanOpen`, the retitle in the dialog, tests.
- **Effect.**
  - Speed: three fields take one press and three aims instead of three presses and three camera starts.
  - Accuracy: the title names each field before its read.
  - Resources: one camera start instead of three.

### U-9 (cheap win) iPhones ask for the camera again on every new page

- **Who and when.** Any iPhone user, once per form: each REDCap save loads a new page.
- **What goes wrong.** The plan records that iOS asks again after a reload (WebKit bug 280394, plan section 4). Safari's default for a site is Ask, so a nurse entering 30 records answers 30 prompts. The setting that ends this (Website Settings, Camera, Allow) is not mentioned in the docs or the dialog.
- **Proposal.** On iOS, after the first grant on a page, show a one-line tip in the dialog once per device: "To skip this question on every form: tap aA, Website Settings, Camera, Allow." Add the same to the user guide and the live run sheet. Verify the repeat prompt on current iOS in phase 0.
- **Cost.** Two hours: a catalog key, a user-agent test, a `localStorage` flag.
- **Effect.**
  - Speed: one tap and one to two seconds less on every form after the setting is made.

### U-10 (cheap win) The same code can go into two fields of one form without a word

- **Who and when.** Two ID types with the same format (participant label and specimen label from the same ID minter); a tired nurse scanning the participant label into the specimen field.
- **What goes wrong.** Both values pass their checks, and nothing compares scan fields with each other.
- **Proposal.** Before writing, compare the code with the other scan fields on the page (single values and pooled members). On a match, do not write; keep the dialog open and say "FC1-0589C is already in Participant ID on this form." Advise in the docs to give each ID type its own prefix in the ID minter and in the rule's pattern, which stops the swap at the check.
- **Cost.** Half a day.
- **Effect.**
  - Accuracy: catches swapped labels on one form.

### U-11 (cheap win) Zoom, camera choice and the light reset on every page

- **Who and when.** The nurse moving from record to record; phones with several back cameras.
- **What goes wrong.** Zoom and light are kept for the page visit only (`js/camera.js:60`, `js/camera.js:63`). The camera is chosen by `facingMode: environment` each time (`js/engine.js:11598`). On phones with ultra-wide, main and telephoto cameras that can be one that cannot focus at label distance, and Switch camera cycles through all of them, the front camera included (`js/camera.js:416-425`). The person repeats the same taps on every form.
- **Proposal.** Remember on the device (`localStorage`, per site) the camera that last read a code and the zoom level, and open with them; fall back to `environment` when that camera is gone. Leave the light per page, so it never comes on by surprise. Remember the sound setting of U-7 the same way.
- **Cost.** Half a day.
- **Effect.**
  - Speed: one to three taps less per form on phones that need a different camera or zoom.

### U-12 (cheap win) Nothing helps when no code reads

- **Who and when.** The participant, a first-time user, poor light.
- **What goes wrong.** The status says "Point the camera at a code inside the frame. It is read by itself." for as long as the dialog is open.
- **Proposal.** After 4 s without a read, change the status to "Nothing read yet. Hold the code 10 to 20 cm away, try 2×, turn on Light, or use a photo." Later, ask the reader for codes it found but could not read (`returnErrors`) and say "A code is in view but did not read: hold still."
- **Cost.** Two hours for the timed hint; a day for the found-but-unread line.
- **Effect.**
  - Speed: shorter stuck time for new users; fewer switches to typing.

### U-13 (cheap win) The camera and the reader run until Done, however long that is

- **Who and when.** A multiple-mode dialog left open while the tech answers a phone call.
- **What goes wrong.** The dialog closes when the page is hidden (`js/camera.js:589-598`), but on a visible page the camera, the torch and the reader run with no limit.
- **Proposal.** After 60 s without a new code, pause the camera (`cam.pause()`, already built) and say "Paused to save battery. Tap the picture to go on." The count and the list stay.
- **Cost.** Two hours.
- **Effect.**
  - Resources: battery, heat and the camera light off when no one is scanning.
  - Speed: one tap to go on.

### U-14 In multiple mode every code on the screen goes in, with no way to scan only the aimed tube

- **Who and when.** The lab tech scanning tubes one by one at a bench with racks around, or a pooled field without `expectedIds`.
- **What goes wrong.** Multiple mode takes every code on the screen. P3W-2 stops a frame with more codes than the field still takes, but only when `expectedIds` is set; without it, neighbours go in.
- **Proposal.** A toggle in the multiple-mode dialog, "Only the code in the frame", that uses the aiming frame as single mode does (the region is already computed, `js/camera.js:506`), remembered on the device.
- **Cost.** Half a day.
- **Effect.**
  - Accuracy: one-by-one scanning without stray neighbours.
  - Speed: no Undo after a stray read.

### U-15 Nothing records whether a value was scanned, typed or edited

- **Who and when.** The data manager deciding which values to source-verify.
- **What goes wrong.** Scans leave no trace (plan section 5, Privacy). Projects already model it by hand with two fields, `study_id_scan` and `study_id_typed` (`README.md:870`, `README.md:888`).
- **Proposal.** An opt-in rule key `"source": "<field>"` naming a Text field the designer adds (usually `@HIDDEN`). The scanner writes `camera`, `photo` or `dialog` there; any later keystroke in the box sets `edited`; a hand-held scanner is recognised by its keystroke timing (six or more characters under 35 ms apart, ending in Enter) and writes `handheld`; plain typing writes `typed`. REDCap stores and audits the field like any other, so there is no new table and no module log entry (decision 6).
- **Cost.** Two to three days with the server checks and tests.
- **Effect.**
  - Accuracy: verification aimed at typed and edited values.
  - Speed: none lost.

### U-16 A pooled field is not checked for IDs used in other records

- **Who and when.** A tube put into one rack in record 12 and into another rack in record 40.
- **What goes wrong.** `@UVUNIQUE` checks a field's value against other records (`README.md:861`); for a pooled field that value is the whole list. No option checks each ID of a pooled field.
- **Proposal.** A pooled mode for `@UVUNIQUE`: each ID against the IDs of the same field in other records, through the lookup value index. The answer shows in the dialog beside the code when it arrives and never holds the scan or the save (the user's rule of 2026-11-11).
- **Cost.** High: index format, server and client, a week.
- **Effect.**
  - Accuracy: reused tubes caught at the bench.

### U-17 A desktop with no camera shows a Scan button on every ID field

- **Who and when.** The data clerk's desktop.
- **What goes wrong.** The button shows whenever the page is secure and the server named the field (`js/engine.js:11981-12001`). On a machine with no camera a press loads about 1 MB to say "No camera was found".
- **Proposal.** At start, call `enumerateDevices()`, which needs no permission and lists no `videoinput` on a machine without a camera. On such a machine with a mouse as main pointer, hide the button; on a touch device keep it for the photo path. Show it again on `devicechange` when a webcam is plugged in. The configuration default stays on (decision 4).
- **Cost.** Half a day.
- **Effect.**
  - Speed: less to look past on dense forms.
  - Resources: no useless download.

### U-18 (cheap win) Errors send the person out of the dialog to try again

- **Who and when.** Weak Wi-Fi (reader did not load), a stalled worker, a refused camera.
- **What goes wrong.** "Close this and press Scan again" (`js/scanner.js:88-93`) costs two taps and a fresh download. A refused camera says "Allow the camera for this site in the browser settings" (`js/camera.js:30`) without saying where those settings are on the person's browser.
- **Proposal.** A Try again button in the dialog for a failed load and a stall, which starts a new worker without closing. Per-browser steps for a refused camera (Safari on iOS: aA, Website Settings, Camera; Chrome on Android: the icon left of the address, Permissions, Camera; Chrome and Edge on a computer: the site icon in the address bar), as catalog keys.
- **Cost.** Half a day.
- **Effect.**
  - Speed: one tap to recover. Fewer switches to typing.

### U-19 (cheap win) A survey participant meets the camera prompt with no explanation

- **Who and when.** The participant pressing Scan on their own phone.
- **What goes wrong.** The browser's prompt appears at the press. The dialog states nothing about what happens to the picture, though the plan has a sentence for that (section 5, Privacy).
- **Proposal.** On surveys, a second line in the dialog: "The camera picture stays on this device. Nothing is recorded or sent." As a catalog key, so it can be translated.
- **Cost.** One hour.
- **Effect.** More participants allow the camera; fewer abandon the field.

### U-20 The page's thread copies every frame

- **Who and when.** Old phones; long multiple-mode sessions.
- **What goes wrong.** Each look draws the frame to a canvas and reads its pixels on the page's thread (`js/camera.js:488-492`), 6.7 ms here and more on a phone, and makes a new 3.7 MB buffer each time.
- **Proposal.** Where the browser has it, `createImageBitmap(video, crop, {resizeWidth, resizeHeight})` and transfer the bitmap to the worker, which reads the pixels on its own `OffscreenCanvas`. Keep the present path as the fallback.
- **Cost.** One to two days.
- **Effect.**
  - Resources: a smoother dialog and less garbage collection.
  - Speed: small.

### U-21 No picture of where the codes were found

- **Who and when.** The lab tech with a rack, checking which tubes did not read.
- **What goes wrong.** The dialog lists codes, newest first. It does not show which tubes in the picture were read, are already in, or were refused. The reader returns each code's position (`js/scanner-worker.js:66-77`).
- **Proposal.** Draw an outline on each code in the picture for a second after each look: green added, grey already in, red refused. The mapping from frame to screen exists in reverse in `frame()` (`js/camera.js:498-507`).
- **Cost.** Two days.
- **Effect.**
  - Speed: the tech sees the missing tube at once.
  - Accuracy: refused codes are found on the rack, not by reading the list.

### U-22 Rack positions are not kept

- **Who and when.** A biobank filling a 96-position rack.
- **What goes wrong.** The order of IDs in the field is the order of first reads (P3W-23). A tube that reads late, or a gap, shifts every position after it, so the field cannot say which ID sits in A5. A rack of 96 cryovial Data Matrix codes is also too fine for one 1280 px frame (`js/camera.js:49`). With the 85 mm side of the rack filling 720 px, a 12-module code 3 mm wide gets about 2 px per module, at the edge of what the reader resolves.
- **Proposal.** An opt-in `"rack": "8x12"` on pooled rules: fit the codes of a look to the grid, draw the grid over the picture with each position read, empty or refused, decode the frame in overlapping tiles at full camera resolution, and write positions (`A1=FC1-0589C`) or the IDs in position order with a marker for gaps. Finish only when every position is read or confirmed empty.
- **Cost.** High, a week or more, with real racks for the device runs.
- **Effect.**
  - Accuracy: position errors caught.
  - Speed: a rack in one pass instead of tube by tube.

### U-23 (cheap win) Some words stay in English

- **Who and when.** A French or Spanish project using `camera-scan-text`.
- **What goes wrong.** Format names ("QR code", "Data Matrix") come from `FORMAT_NAMES` (`js/scanner.js:47-50`), outside the catalog, so "Read X, QR code." mixes languages. The staff warning prefix "Validator configuration warning" is fixed English (`js/engine.js:11779`).
- **Proposal.** Catalog keys for both.
- **Cost.** One hour.
- **Effect.** Clear status lines for staff and participants in other languages.

### U-24 Focus and the on-screen keyboard after a read (device check)

- **Who and when.** The nurse on a phone.
- **What goes wrong.** After every close focus returns to the box (`js/engine.js:11881`), the user's choice. On a phone a focused text box can raise the on-screen keyboard, which covers half the form, and the person must close it before the next tap. Whether it does after a read (not inside a tap) differs between Android Chrome and iOS Safari, and the pane cannot show it.
- **Proposal.** Add a row to `docs/testbed/CAMERA_SCAN_LIVE_ACCEPTANCE.md`: after a read and after Close, does the keyboard appear? If it does, the user decides whether to keep focus on phones (decision 7).
- **Cost.** One device check.

## Decisions for the user

Each has a recommended default.

| # | Question | Recommended default |
|---|---|---|
| 1 | Two reads for 1D codes (plan D8) | Keep two reads for Code 39, ITF and Codabar only; take Code 128, Code 93, EAN and UPC on the first read; count reads across both kinds of look (U-2) |
| 2 | Warm the reader up before the press | Always on `pointerdown` of the button and on focus of a scan field; idle prefetch after load only on a good connection with data saving off (U-5) |
| 3 | Enter in a single-value Text field with a scan rule | Moves to the next field and selects its content; `"enter":"save"` keeps REDCap's save (U-6) |
| 4 | Scan button on a computer with no camera | Hidden when the main pointer is a mouse and no camera is listed; shown again when one is plugged in; the configuration default stays on (U-17) |
| 5 | Going on to the next scan field after a read | Off by default; a project setting turns it on (U-8) |
| 6 | Recording how a value got into the field | Opt-in `"source"` field; nothing recorded without it (U-15) |
| 7 | Focus on phones after a read | Keep the present rule unless the device check shows the keyboard rising; then keep focus on computers only (U-24) |
| 8 | Single mode and codes that are not the field's kind of ID | Refuse a code with no ID shape and keep the camera on; write a 2D code whose check fails, as now (U-4) |
| 9 | Sound | Three distinct sounds at a louder level, with a Sound on/off button remembered on the device (U-7) |
| 10 | Rack positions and per-ID uniqueness | Plan them as their own phase after the live acceptance (U-16, U-22) |

None of these changes the five decisions already made (button on by default, focus back to the box, Enter as separator in pooled Text fields, a wrong `scan` value warns and the rule keeps checking, wording through `camera-scan-text`), or the rule that an unanswered lookup never holds up entry.
