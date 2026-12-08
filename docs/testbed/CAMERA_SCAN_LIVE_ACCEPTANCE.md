# Camera scan: live acceptance

Run sheet for the camera scan button on `@UVALIDATE` fields
(`reports/camera-scan-plan-2026-12-04.md`, Part A, phase 5). This first part holds
the checks the review of 2026-12-04 (`reports/scan-review-2026-12-04.md`) could
only settle on a real server and real devices. The automated suites cover the
same paths with a fake camera and a fake page; these rows check the browser,
the device and REDCap around them.

Devices: an Android phone with Chrome, an iPhone with Safari, a Windows laptop
with its webcam in Chrome or Edge. Print `docs/testbed/camera-scan-test-labels.html`
at 100 % for the labels.

## Fields to add to the test project

Add these to one instrument of the test project (pid 149) and enable it as a survey too.

| Field | Type | Annotation |
|---|---|---|
| `cs_sid` | Text | `@UVALIDATE` |
| `cs_rack` | Text | `@UVALIDATE={"type":"pooled","idLengths":[6,8],"expectedIds":8}` |
| `cs_rack_off` | Text | `@UVALIDATE={"type":"pooled","idLengths":[6,8],"scan":false}` |
| `cs_rack_save` | Text | `@UVALIDATE={"type":"pooled","idLengths":[6,8],"enter":"save"}` |
| `cs_typo` | Text | `@UVALIDATE={"scan":"yes"}` |
| `cs_short` | Text | `@UVALIDATE @CHARLIMIT=6` |

`idLengths` counts the ID after the rule strips its delimiters, so the hyphen does
not count: the sheet's `RACK-01` is 6 characters and `FC1-0589C` is 8. The first
version of this sheet said `[9]`, which refused every rack code (live test
2026-12-08). The dialog marks a rack label whose check character does not match.

## Checks

Write the result (pass, fail, or not possible on this device) and what you saw.

| # | Finding | Device | Steps | Expected |
|---|---|---|---|---|
| 1 | SR-29 | laptop | Open the form as a user with read-only rights to it; then lock the form; then open a completed survey response from the record. | No Scan button in any of the three. The boxes behave as REDCap shows them. |
| 2 | SR-3 | Android | `cs_sid`: Scan, then "Use a photo instead", take a photo of the QR label in the camera app, accept it. | The dialog is still open when the page comes back, the code is read into the box. Pick "Cancel" in the camera app on a second try: the camera picture comes back. |
| 3 | SR-1 | Android, iPhone | Put two QR labels about 3 cm apart. Aim the frame at one. Then hold both inside the frame. | Only the label inside the frame is written. With both inside: "2 IDs are inside the frame. Tap the one to put in the field, or choose it in the list", and nothing is written until you choose one. |
| 4 | SR-6, P3-2 | Android, upright | `cs_rack`: hold the phone upright over the rack sheet so its left and right columns are off the screen. | Only the tubes you can see on the screen go in. Reads feel no slower than on the laptop. |
| 5 | SR-7 | laptop | Have the server send `Content-Security-Policy: script-src 'self' 'unsafe-inline'` on `.js` files (no `'wasm-unsafe-eval'`). Press Scan twice. | "Scanning is not available on this server…" both times. DevTools Network shows `zxing_reader.wasm` fetched once in the page visit, not on the second press. |
| 6 | SR-8 | laptop | DevTools, Network, throttle to "Slow 3G", empty cache, press Scan. | The reader loads in the worker (no second `.wasm` request from the page), and the dialog waits for it. |
| 7 | SR-19 | laptop | Put the survey link in an `<iframe>` on another site without `allow="camera"`, press Scan. Then have the server send `Permissions-Policy: camera=()` and open the form directly. | The iframe case says the page is inside another site that does not let it use the camera. The header case names the server's policy, not the browser settings. |
| 8 | SR-9 | laptop | Set the project setting "Camera scan wording" to `{"fr":{"engine.button":"Scanner","camera.close":"Fermer"}}`, add a French language in Multi-Language Management, switch to it on the form. | The button reads "Scanner" and the dialog's Close reads "Fermer" after the switch, without a reload; English again after switching back. |
| 9 | SR-16 | Android, iPhone | Tap the Scan button and the dialog's × with a thumb. | Each is easy to hit (at least 44 px on a touch screen). |
| 10 | SR-17 | iPhone below iOS 15.4 (if one is available) | Open the dialog, press Tab repeatedly on a keyboard, press Escape. | Focus stays inside the dialog; Escape closes it. |
| 11 | P3-5 | laptop, hand-held scanner | Scan three tube labels into `cs_rack_off` with a USB or Bluetooth scanner that ends each code with Enter. Then one into `cs_rack_save`. | `cs_rack_off` has no camera button and fills with three IDs, no save. In `cs_rack_save` the Enter saves the form. |
| 12 | SR-32 | laptop, then survey | Open the form, then the survey. | On the form `cs_typo` has an amber "configuration warning" line naming the four values, no Scan button, and its check still runs (type `X1`: the ID line shows). The survey shows no warning. |
| 13 | SR-25 | laptop | `cs_short`: scan the QR label (longer than 6 characters). | Refused with the box's 6-character limit named; the box stays empty. REDCap 17 puts no `maxlength` on a `@CHARLIMIT` box; 2.5.1 wrote the whole code there (live test 2026-12-08), and the release after it reads the limit from the server. |
| 14 | SR-2 | laptop | Print a QR code whose text has an en dash (`FC1–0589C`), scan it into `cs_sid`, save, export the record. | The stored and exported value is `FC1-0589C` with a plain hyphen. |
