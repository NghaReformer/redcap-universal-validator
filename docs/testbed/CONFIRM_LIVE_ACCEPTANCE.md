# @UVCONFIRM live acceptance protocol

Live test of double entry on a real REDCap. The automated suites
(`tests/confirm_php.php`, `tests/confirm_js.cjs`, `tests/confirm_dom_js.cjs`,
`tests/confirm_module_php.php`) prove the logic against stubs. This run
checks the real text boxes, a calc, `@CALCTEXT` and `@DEFAULT` field worked
out from the first entry, REDCap's live piping, a `@PASSWORDMASK` box, the
"M" button of a Missing Data Code, branching logic that hides either entry,
the save alert and the "Save anyway?" dialog, the Enter key, paste, drop,
copy and drag in a real browser, Multi-Language Management, the Data Import
Tool, the module log and the Validation scan. Section L holds the device
checks: what a browser, a keyboard or REDCap itself does that no stub can
answer.

Target: chpr-redcap.org pid 149 (longitudinal, seed records XE-1 to XE-4).
The fixture is [`uvconfirm_test_fields.csv`](uvconfirm_test_fields.csv), 49
fields on one new instrument `uv_confirm_test`, every name starting `uc_`, in
seven sections headed A to G:

- Form section A holds the phone pair: `uc_phone` and `uc_phone2`
  (`@UVCONFIRM=[uc_phone]`), three fields REDCap works out from the phone
  (`uc_echo_calc`, a calc; `uc_echo_text`, `@CALCTEXT`; `uc_echo_def`,
  `@DEFAULT`) and `uc_pipe`, a line that pipes the phone.
- Form section B holds a dose with a comma as its decimal mark (`uc_dose`,
  `uc_dose2`, validation `number_comma_decimal`, its own message in English
  and French) and a mobile money number compared by its digits
  (`uc_momo`, `uc_momo2`), compared only while `uc_momo_yn` is Yes.
- Form section C holds a pair that allows paste (`uc_ref`), one whose
  difference asks "Save anyway?" (`uc_lab`) and one that never blocks
  (`uc_alt`).
- Form section D holds a PIN masked by REDCap (`uc_pin`, `@PASSWORDMASK`) and
  a line that pipes it.
- Form section E holds two pairs behind the yes/no field `uc_show`: on No,
  branching logic hides the second clinic phone (`uc_clin2`) and the first
  next-of-kin phone (`uc_kin`).
- Form section F holds 16 refused tags and the fields they name. Nine of
  them name `uc_src`.
- Form section G holds `uc_split2` alone, the second entry of `uc_split`,
  which is the last field of section F. With the survey of Setup 5 that pair
  is on two pages and is refused.

Every "Expect" in sections A to K is the module's own answer.
`tests/confirm_live_twin_php.php` runs the real module over the fixture on a
copy of pid 149's events and forms, with REDCap's data kept as each save and
import of this sheet leaves it, in the default log mode. It checks each
configuration error word for word, the rules each page carries, every log
entry of each save, that no entry holds a typed value, and both scans.
`tests/confirm_live_twin_js.cjs` replays the clicks, typing, pastes and
copies through `js/engine.js` with the page configs the module built
(`tests/confirm_live_pages.json`) on a page shaped as REDCap renders these
field types. It checks each line under each field, each hold and each line of
the alert and the dialog. The steps of section L are device checks: each says
what to record. Both twins run in CI; run them after any change to the
module, the engine or this sheet:

```bash
php tests/confirm_live_twin_php.php && node tests/confirm_live_twin_js.cjs
```

---

## How double entry works, in brief

- `@UVCONFIRM=[uc_phone]` on `uc_phone2` makes `uc_phone2` the second entry of
  `uc_phone`. The JSON form `@UVCONFIRM={"of":"[uc_phone]", ...}` takes
  `"compare":"digits"`, `"paste":"allow"`, `"blockSave"` (`"hard"`, the
  default, `"confirm"` or `"off"`), `"when"`, `"caseSensitive"` and
  `"message"`.
- Once the first entry holds a value and is left with no matching second,
  the page hides it: dots in place of its text, its type unchanged, a Show
  button after it and a note under it. The fields REDCap works out from it,
  and its live piping, are hidden with it. A match shows it again with a
  tick. The second is typed from the source, not read off the first.
- The verdict comes when the second entry is left, or at Save. A difference
  holds the save. After three differences in a row the line adds that the
  first entry may be the wrong one.
- Paste, drop and text the browser puts in itself are refused in the second
  entry while the first holds a value, and in the first while the second holds
  one that was not typed, unless `"paste":"allow"`. Copy, cut
  and drag out of either entry are refused while the pair is not confirmed,
  whatever `"paste"` says.
- A first entry holding a Missing Data Code is never hidden and needs no
  second. A second entry holding a code matches only the same code.
- The module never changes either value. Each save audits the form and logs
  each pair that differs (`invalid-id-saved`, type `confirm`, reason
  `differs`) or whose second entry is blank (reason `missing`), once. In the
  default log mode the entry holds a keyed hash of the second entry
  (`value_hmac`), never the value. A pair that branching logic hides, either
  field, is not judged by the page, the audit or the scan.

---

## Setup

1. Deploy the release that contains `@UVCONFIRM` and confirm the version in
   Control Center.
2. Control Center, Field Validation Types: "Number (comma as decimal)"
   (`number_comma_decimal`) must be enabled, or the upload refuses
   `uc_dose`.
3. Append, never replace. Download the current dictionary, paste the 49 rows
   of `uvconfirm_test_fields.csv` after its last row and upload. The diff
   must report one new instrument with 49 new fields and nothing else.
4. Designate `uv_confirm_test` on `visit_1_arm_1` (380).
5. In the Online Designer, enable `uv_confirm_test` as a survey, and in its
   survey settings set "Question display format" to one section per page. The
   fixture's seven section headers make seven pages. This is what refuses
   `uc_split2` (A1).
6. Section G needs the Missing Data Code `UNK, Unknown` (Project Setup,
   Additional customizations). Add it for this run if the project
   has none, and remove it afterwards.
7. D2 and B2b need the Multi-Language Management languages `en` and `fr`. If its language ids differ, change the two keys of
   `uc_dose2`'s message map to the project's ids before the upload.
8. The module's project setting "How to log invalid values caught by the
   post-save audit" stays at its default, the keyed hash. The tester's
   account needs edit rights to `uv_confirm_test`, the Data Import Tool,
   Project Design and Setup with read access to every form (the Validation
   scan asks for both), and the module log.
9. [only if the durable scan is enabled] Run the Validation scan now, before
   any save on the new form. Write down the finding count of its panel (F0)
   and the number in its line "N rules could not be evaluated" (R0). R0
   already counts the 17 refused tags of A1.
10. Form URL, record XE-1:
    `DataEntry/index.php?pid=149&id=XE-1&event_id=380&page=uv_confirm_test`

Read the injected config at any point with:

```js
JSON.parse(document.getElementById('inspire-validator-config').textContent)
```

Save with "Save & Stay", so the form opens again with what was saved. "Held"
means REDCap does not save and an alert opens with
`Cannot save yet — please fix the flagged field(s):` and one line per field.
"Tab" means leave the box with the Tab key. Type each value; paste only where
the step says so. Copy the values the steps paste from this sheet.

The lines this sheet names most:

| Name | Text |
|---|---|
| hint | `Type “<label of the first entry>” again here, from the source. The first entry is hidden until the two match.` |
| differ | `✗ The two entries differ. Check the source and type the second one again.` |
| again | the differ line followed by ` If they keep differing, check the source document: the first entry may be the wrong one.` |
| tick | `✓ The two entries match.` |
| paste note | `Paste and suggested text are turned off here: type the value.` |
| paste note, first entry | `This entry was pasted or filled in by the browser, so paste and suggested text are turned off in “<label of the first entry>”: type it.` |
| copy note | `Copy is turned off until the two entries match.` |
| first note | `Hidden, so that the next box is typed without looking at this one.` |

The module log holds each finding once. A save writes an entry for each
finding whose newest entry in the log does not already say the same, so each
Expect cell names the entries a save adds. The entries below assume the log
holds none from an earlier run of this sheet.

---

## Section A: install and configuration errors

The module checks its tags when a data entry form or survey page is built, so
its configuration errors show under the fields on the form. The Online
Designer shows none of them.

| # | Action | Expect |
|---|---|---|
| A1 | Open the form for XE-1 | The 17 fields of the table below show their error under the field after "⚠ Validator configuration error: ", word for word. No other field shows an error. The nine pairs are blank, so nothing is hidden, no line shows under a second entry and no Show button shows. "Hidden source" is not on the form (`@HIDDEN`). "A read-only second entry" is read-only |
| A2 | Run the config snippet above | Nine rules have `"type":"confirm"` and no `configError`, one on each second entry, with `confirmOf` naming its first: `uc_phone2`, `uc_dose2`, `uc_momo2`, `uc_ref2`, `uc_lab2`, `uc_alt2`, `uc_pin2`, `uc_clin2` and `uc_kin2`. `uc_phone2` carries `"confirmEcho":["uc_echo_calc","uc_echo_text","uc_echo_def"]`. `uc_dose2` carries `"confirmMark":"comma"`, `"message"` with the English text and both texts under `i18n.message` (`en`, `fr`). `uc_momo2` carries `"confirmCompare":"digits"` and `"when":"[uc_momo_yn]='1'"`, `uc_ref2` `"confirmPaste":"allow"`, `uc_lab2` `"blockSave":"confirm"`, `uc_alt2` `"blockSave":"off"`, and the other five `"blockSave":"hard"`. `missingCodes` is `["UNK"]`, and `numberMarks` gives `uc_dose` and `uc_dose2` `"comma"` |

The 17 errors:

| Field | Error |
|---|---|
| `uc_bad_self` | `@UVCONFIRM on "uc_bad_self": "of" names this field itself — put @UVCONFIRM on a second field where the value is typed again, e.g. @UVCONFIRM=[uc_bad_self] on "uc_bad_self_confirm".` |
| `uc_bad_form` | `@UVCONFIRM on "uc_bad_form": "of" names "[record_id]", which is on the form "xe_enrol", not on "uv_confirm_test" with this field — the two entries are typed on one form.` |
| `uc_bad_type` | `@UVCONFIRM on "uc_bad_type": "of" names "[uc_src_radio]", a "radio" field — @UVCONFIRM compares two Text fields.` |
| `uc_bad_notes` | `@UVCONFIRM on "uc_bad_notes": @UVCONFIRM does not support "notes" fields — it compares a value typed twice into two Text fields.` |
| `uc_bad_valid` | `@UVCONFIRM on "uc_bad_valid": "of" names "[uc_src_int]", which has the validation "integer", and this field has none — give both the same validation, so the two entries are typed and compared alike.` |
| `uc_bad_hid` | `@UVCONFIRM on "uc_bad_hid": "of" field "[uc_src_hid]" has @HIDDEN — the person cannot type an entry into a hidden field.` |
| `uc_bad_app` | `@UVCONFIRM on "uc_bad_app": this field has @HIDDEN-APP — the person cannot type an entry into a hidden field.` |
| `uc_bad_ro` | `@UVCONFIRM on "uc_bad_ro": this field has @READONLY — the person cannot type there.` |
| `uc_bad_lbl` | `@UVCONFIRM on "uc_bad_lbl": this field's label pipes "[uc_src]" — it would show the first entry beside the box where it is typed again; take the piping out.` |
| `uc_bad_note` | `@UVCONFIRM on "uc_bad_note": this field's field note pipes "[uc_src]" — it would show the first entry beside the box where it is typed again; take the piping out.` |
| `uc_bad_ph` | `@UVCONFIRM on "uc_bad_ph": this field's @PLACEHOLDER pipes "[uc_src]" — it would show the first entry in the box where it is typed again; take the piping out.` |
| `uc_bad_echo` | `@UVCONFIRM on "uc_bad_echo": this field's label pipes "[uc_src_calc]" (worked out from "[uc_src]") — it would show the first entry beside the box where it is typed again; take the piping out.` |
| `uc_bad_when1` | `@UVCONFIRM on "uc_bad_when1": "when" reads [uc_src], the first entry — a condition on either entry turns the comparison on or off by the values being compared; base it on another field.` |
| `uc_bad_when2` | `@UVCONFIRM on "uc_bad_when2": "when" reads [uc_bad_when2], the second entry — a condition on either entry turns the comparison on or off by the values being compared; base it on another field.` |
| `uc_two_a` | `@UVCONFIRM on "uc_two_a": "of" names "[uc_shared]", which the field "uc_two_b" confirms too — keep one @UVCONFIRM for each first entry.` |
| `uc_two_b` | `@UVCONFIRM on "uc_two_b": "of" names "[uc_shared]", which the field "uc_two_a" confirms too — keep one @UVCONFIRM for each first entry.` |
| `uc_split2` | `@UVCONFIRM on "uc_split2": "of" names "[uc_split]", which is on page 6 of the survey "uv_confirm_test", not on page 7 with this field — the survey shows one section per page, and both entries are typed on one page; put both fields in one section.` |

Nine refused tags name `uc_src`, and none of them gets the error of
`uc_two_a`: a tag refused for its own reason confirms nothing. `uc_split2`'s
error is there because Setup 5 made the instrument a survey shown one section
per page; without that survey setting the pair is kept. The record ID field
cannot be the first entry of a field on a new instrument, since it sits on
`xe_enrol`; section K checks that refusal on a scratch project.

## Section B: the phone pair (XE-1)

| # | Action | Expect |
|---|---|---|
| B1 | Save with nothing typed | The record saves. The module log gains 17 `uvalidate-unconfigurable` entries, one for each field of A1's table, each with `fields` naming it, `why` reading "configuration error: " and its error of A1, `instrument` `uv_confirm_test`, `event_id` 380, `instance` 1, a `rule` number and no `record`. No `invalid-id-saved` entry. No later save in this sheet, on any record, writes a `uvalidate-unconfigurable` entry |
| B2 | "Phone number" = 677123456. Tab | The box shows dots in place of the digits (L1). A button "Show" sits right after it; its name for a screen reader is "Show Phone number" (`aria-label`). The first note shows under the box, and the hint, naming “Phone number”, under "Phone number again". The boxes of "Phone as a number (calc)", "Phone with the country code (@CALCTEXT)" and "Phone for reminders (@DEFAULT)" are hidden, their space kept, and so is the number after "The phone number as typed:" (L2). `document.getElementsByName('uc_phone')[0].type` is still `text`, and the box has `autocomplete="off"` and `spellcheck="false"` |
| B2b | Switch Multi-Language Management to fr, then back to en | The number after "The phone number as typed:" stays hidden in both languages: REDCap draws the label again, and the new piping is hidden as it comes |
| B3 | Save | Held, one line: "• Phone number again" |
| B4 | Click Show. Click it again (it now reads Hide). Click Show, type 7 at the end of the number, press Backspace, then Tab | Show: the digits show, the button reads "Hide", its name is "Hide Phone number", and the three boxes of B2 show. Save is still held, the line of B3. Hide: dots again. With Show pressed, the 7 hides the number at once and the button reads "Show". After Backspace and Tab the box is hidden, with the lines of B2 |
| B5 | Copy 677123456 from this sheet. Click into "Phone number again" and press Ctrl+V. Drag 677123456 from this sheet onto the same box. Run `document.getElementsByName('uc_phone2')[0].getAttribute('autocomplete')` | Neither goes in. The line under the box becomes the hint followed by " " and the paste note, once only, and the box gets no verdict (no `aria-invalid`), since a refused paste is not judged. The console answers `"off"` |
| B6 | Click into "Phone number again", type 6771 and stay in the box. Type 23465 so it reads 677123465, then Tab | While typing, the line of B5 stays: no verdict. After Tab the differ line shows, and the paste note goes. "Phone number" stays hidden, its Show button beside it. Save is held, the line of B3 |
| B7 | "Phone number again" = 677123466, Tab. Then 677123467, Tab | After 677123466, the differ line. 677123467 is the third difference in a row, and the again line shows. Neither number shows in the line |
| B8 | Click into "Phone number again" and press Enter | Held, the alert of B3. Nothing is saved |
| B9 | Click Show. Select the digits of "Phone number", press Ctrl+C, then Ctrl+X. Select the digits of "Phone number again", press Ctrl+C, Ctrl+X, then drag them onto "Phone number". After each, paste into Notepad to see what the clipboard holds. Click Hide | Nothing is copied or cut out of either box, and the drag moves nothing: the clipboard holds what it held before, and both boxes keep their values. The line under the second box ends with the copy note |
| B10 | "Phone number again" = 677123456. Tab. Save | The tick. "Phone number" shows its digits, and its Show button and note go. The three boxes of B2 and the piped number show again. Copy works from both boxes again. "Phone number" has its own `spellcheck` back (none) and keeps `autocomplete="off"`, as the rule refuses paste. The record saves. The module log gains no entry |
| B11 | Reopen XE-1's form. "Phone number" = 677123457, Tab. Save. Then "Phone number" = 677123456, Tab. Save | Reopened, nothing is hidden, no tick and no line. With 677123457 the first is hidden again, "Phone number again" keeps 677123456 and shows the differ line, and Save is held with the line of B3. With 677123456 back, the tick shows and so do the digits. The record saves with no new entry |

## Section C: the second entry typed first (XE-3)

| # | Action | Expect |
|---|---|---|
| C1 | Open XE-3's form (nothing is saved on it yet). Paste 677123456 into "Phone number again". Tab. Save. Paste 677123456 into "Phone number" | The paste into the second goes in, as "Phone number" is blank. "Phone number again" is hidden, with a Show button of its own named "Show Phone number again", and under it "Hidden, so that the first entry is typed without looking at this one." Its line: "Type the first entry in “Phone number” too, from the source, or empty this box. This entry is hidden until the two match." "Phone number" is not hidden and has no Show button. Save is held, the line of B3. The paste into the first is refused, and the line ends with the paste note of the first entry |
| C2 | Click the Show beside "Phone number again", select its digits, press Ctrl+C and Ctrl+X, drag them onto "Phone number". Click Hide | Nothing leaves the box (WG-1): Notepad gets the old clipboard |
| C3 | Click into "Phone number", type 677 and stay in the box. Select it, press Ctrl+C and Ctrl+X, drag it | "Phone number again" stays hidden. Nothing leaves "Phone number" before it is left (WG-2) |
| C4 | Type on so "Phone number" reads 677123465. Tab | "Phone number" is hidden now, with its own Show button, and "Phone number again" shows its digits; its Show button and note go. The differ line |
| C5 | Select all in "Phone number", type 677123456, Tab. Save | Both boxes show, the tick, and copy works from both. The record saves. The module log gains no entry, `uvalidate-unconfigurable` included |

## Section D: a dose, digits, and a message in two languages (XE-1)

| # | Action | Expect |
|---|---|---|
| D1 | "Dose (mg)" = 12,5, Tab. "Dose again (mg)" = 125, Tab. Save | Under "Dose again (mg)": "✗ The two doses differ. Check the prescription and type the second dose again." Held: "• Dose again (mg)" |
| D2 | Switch Multi-Language Management to fr. Then back to en | In fr the line reads "✗ Les deux doses diffèrent. Vérifiez l'ordonnance et saisissez à nouveau la deuxième dose.", in place, with no new verdict. In en the English line again |
| D3 | "Dose again (mg)" = 12,50, Tab. Save | The tick: 12,5 and 12,50 are one number. The record saves with no new entry |
| D4 | "Has a mobile money account?" = No. "Mobile money number" = 677 12 34 56, Tab. Paste 677 12 34 56 into "Mobile money number again". Select the digits of "Mobile money number" and press Ctrl+C. Save | "Mobile money number" is not hidden and no line shows under the second: the pair is compared only while the answer is Yes. The paste is still refused (WG-3), and the paste note shows alone under "Mobile money number again". The copy is refused too (WG-3), the pair not being confirmed. The record saves with no new entry |
| D5 | "Has a mobile money account?" = Yes. Save | "Mobile money number" is hidden, and the line under the second is the hint naming “Mobile money number”. Held: "• Mobile money number again" |
| D6 | "Mobile money number again" = 677-123-456. Tab | The tick, as only the digits are compared |
| D7 | Copy `６７７ 12 34 56` from this sheet (the first three are fullwidth digits). Select all in "Mobile money number", paste, Tab | The paste goes in, as the second entry was typed. The differ line, and the first is hidden. The fullwidth ６ is a digit of another script and is kept as typed |
| D8 | Copy `٦٧٧١٢٣٤٥٦` (Arabic-Indic digits). Click into the hidden "Mobile money number", press Ctrl+A, paste, Tab | The paste goes in. The differ line again |
| D9 | Select all in "Mobile money number", type 677 12 34 56, Tab. Save | The tick. The record saves with no new entry |

## Section E: paste allowed, "Save anyway?", and a pair that never blocks (XE-1)

| # | Action | Expect |
|---|---|---|
| E1 | Run `document.getElementsByName('uc_ref2')[0].getAttribute('autocomplete')`. "Referral code" = RF-2291, Tab. Click Show, select the code, Ctrl+C, click Hide. Paste RF-2291 from this sheet into "Referral code again". Tab | The console answers `null`, so this second entry keeps the browser's own autofill. RF-2291 is hidden and the hint names “Referral code”. The copy is refused: `"paste":"allow"` lets text in, never out of an entry that is not confirmed, and the line ends with the copy note. The paste goes in, with no paste note. After Tab, the tick |
| E2 | Save | The record saves with no new entry |
| E3 | "Lab sample number" = LS-0451, Tab. "Lab sample number again" = LS-0415, Tab. Save. Click Cancel | The differ line. Save opens a dialog that reads "Validation FAILED for:", then "• Lab sample number again", then "Save anyway?". After Cancel the form stays open and nothing is saved |
| E4 | Save. Click OK | The record saves. New entry `invalid-id-saved` for `uc_lab2`, with `type` confirm, `algorithm` confirm, `reason` differs, `instrument` uv_confirm_test, `event_id` 380, `instance` 1, `record` XE-1, a `value_hmac` of 64 hex digits, a `fingerprint` and a `finding` key of 64 hex digits each, the three all different. It has no `value`, and neither LS-0451 nor LS-0415 is in the log |
| E4b | Reopen XE-1's form. "Lab sample number again" = LS-0451, Tab. Save | Reopened, "Lab sample number" is hidden and the differ line shows at once: the saved pair differs. With LS-0451, the tick, and Save asks nothing. The record saves with no new entry |
| E5 | "Second phone" = 699000111, Tab. Save | "Second phone" is hidden and the hint names “Second phone”. The record saves with no alert and no dialog. New entry `invalid-id-saved` for `uc_alt2` with `reason` missing, `record` XE-1, `event_id` 380, and neither `value` nor `value_hmac`: the second entry is blank |
| E6 | Reopen. "Second phone again" = 699000112, Tab. Save | Reopened, "Second phone" is hidden and the line of E5 shows. With 699000112, the differ line. The record saves with no alert and no dialog. New entry `invalid-id-saved` for `uc_alt2` with `reason` differs, a `value_hmac` and no `value`. Leave the pair as it is, since sections H and J count it |

## Section F: a masked first entry (XE-1)

| # | Action | Expect |
|---|---|---|
| F1 | "Clinic PIN" = 4821, Tab. Save | REDCap shows the PIN as dots in its own password box (L6). The module adds no Show button beside it and no note under it, so nothing undoes REDCap's mask. The PIN after "The PIN as piped:" is hidden. The hint naming “Clinic PIN” shows under "Clinic PIN again". Held: "• Clinic PIN again". "Second phone" of E6 is hidden as the form opens, with its differ line, and is not among the held fields |
| F2 | "Clinic PIN again" = 4821, Tab. Save | The tick, and the piped PIN shows. The record saves with no new entry |

## Section G: Missing Data Codes (XE-2)

| # | Action | Expect |
|---|---|---|
| G1 | Open XE-2's form. Click the "M" button beside "Phone number" and choose UNK. Save | The box holds UNK (L5 records whether it is now read-only). It is not hidden, has no Show button, and no line shows under "Phone number again". The record saves with no entry |
| G2 | Reopen. Paste 677123456 into "Phone number again". Tab. Save. Then type 677123457, Tab; 677123458, Tab; 677123459, Tab | The paste goes in, as the first holds no value to copy from. The differ line, and neither box is hidden. Held, the line of B3. The three more values leave the differ line as it is, with no "If they keep differing": a difference against a code is not counted |
| G3 | Click "M" beside "Phone number again" and choose UNK. Save | No line shows under it, as the same code twice is nothing to confirm. The record saves with no entry |
| G4 | Reopen. Click "M" beside "Phone number", choose [Clear value], type 677123456, Tab. Save. Click into "Phone number" and press Enter | "Phone number" is hidden, and "Phone number again", holding UNK, shows the differ line. Save is held, the line of B3, whether or not REDCap made the box of the code read-only (WG-4). Enter is held too |
| G5 | Click "M" beside "Phone number again", choose [Clear value], type 677123456, Tab. Save | The tick. The record saves with no entry |

## Section H: branching logic (XE-4)

| # | Action | Expect |
|---|---|---|
| H1 | Data Import Tool, CSV `record_id,redcap_event_name,uc_show,uc_clin,uc_clin2,uc_kin,uc_kin2` with the row `XE-4,visit_1_arm_1,0,690000001,690000002,670000001,670000002`. Import | The import saves the row. The module log gains no entry, as an import runs no module hook. If it gains one, record it |
| H2 | Open XE-4's form. Save | "Clinic phone again" and "Next-of-kin phone" are not on show (branching logic). "Clinic phone" (690000001) is not hidden by the module and no line shows under its second; "Next-of-kin phone again" (670000002) has no line under it. The record saves with no new entry, because the audit leaves out a pair whose first or second entry branching logic hides |
| H3 | [only if the durable scan is enabled] Run the Validation scan | "<F0 + 1> findings so far" (with F0 = 0, "1 finding so far"). Below the panel, the run's findings hold XE-1's `uc_alt2` and no row for XE-4 |
| H4 | Import the row of H1 again with `uc_show` = 1. Reopen XE-4's form. Save. [only if the durable scan is enabled] Run the scan | Both pairs show. "Clinic phone" and "Next-of-kin phone" are hidden, and each second entry shows the differ line. Held, two lines: "• Clinic phone again" and "• Next-of-kin phone again". The scan: "<F0 + 3> findings so far", with XE-4's `uc_clin2` and `uc_kin2` among the findings, each "Entries differ" |
| H5 | "Record the clinic and next-of-kin phones?" = No. If REDCap asks whether to erase the values of the fields it hides, click OK and write down that it asked. Save | Both rows hide again; nothing is hidden by the module and no line shows. The record saves with no new entry, whether or not the values were erased. A scan run now gives the count of H3 |

## Section J: the Data Import Tool (XE-3)

| # | Action | Expect |
|---|---|---|
| J1 | Data Import Tool, CSV `record_id,redcap_event_name,uc_phone,uc_phone2,uc_momo_yn,uc_momo` with the row `XE-3,visit_1_arm_1,677000111,677000112,1,677 000 111`. Import | The import saves the row. The module log gains no entry |
| J2 | [only if the durable scan is enabled] Run the scan and open its findings below the panel | "<F0 + 3> findings so far" and "<R0> rules could not be evaluated, so this result does not certify the project." (The twin, with this fixture alone, reads "3 findings so far" and "17 rules could not be evaluated, so this result does not certify the project.") XE-3's `uc_phone2`: Issue "Entries differ", Check "confirm", Reason code "differs", What is wrong "The value typed again differs from the first entry.". XE-3's `uc_momo2`: "Not confirmed", "confirm", "missing", "The first entry has not been typed again.". XE-1's `uc_alt2` reads as XE-3's `uc_phone2` |
| J3 | Open XE-3's form. Save | "Phone number" is hidden and the differ line shows as the form opens. "Mobile money number" is hidden and the hint names “Mobile money number”. Held, two lines: "• Phone number again" and "• Mobile money number again". Leave the record as it is |

Across sections B to J the module log gains three `invalid-id-saved`
entries (E4, E5, E6) and the 17 entries of B1, and no entry holds a typed
value in clear.

## Section K: the record ID field (scratch project)

| # | Action | Expect |
|---|---|---|
| K1 | Create a scratch project (classic). Upload a dictionary of the fixture's header row, the row `record_id,uv_confirm_test,,text,Record ID,,,,,,,,,,,,,` and the `uc_bad_form` row of the fixture. Enable the module. Add record 1 and open `uv_confirm_test` | Under "Confirms the record ID": "⚠ Validator configuration error: @UVCONFIRM on "uc_bad_form": "of" names "[record_id]", the record ID field — the record ID is given before the form opens and cannot be typed again there." Then delete the scratch project |

## Section L: device checks

Each step is a device check, reading what a browser, a keyboard or REDCap
does that no stub can answer. Write down what you saw in the run report.
The JS twin checks what the module does in each case the step names.

| # | Action | Expect, and what to record |
|---|---|---|
| L1 | Device check: the mask. In Chrome or Edge, at B2, run `CSS.supports('-webkit-text-security','disc')`. Repeat B2 in Firefox on another record's form (leave without saving) and run the same. Where it answers `false`, drag the mouse over the hidden box to select its text | Chrome and Edge answer `true` and show their own dots. Where the answer is `false`, the digits turn transparent and a row of nine dots lies over the box; the selected text shows nothing readable; after a match the dots go and the digits show in their own colour. Record each browser, its version, the answer, which dots showed, and whether selected text could be read |
| L2 | Device check: live piping. At B2, run `document.querySelectorAll('span.piping_receiver.piperec-380-uc_phone').length` | 1 or more, and the number after "The phone number as typed:" is hidden. If 0, inspect the element that shows that number and record its tag and class |
| L3 | Device check: Chrome autofill. In a Chrome profile with a saved address whose phone is 677123456, open XE-4's form after H5. Run `document.getElementsByName('uc_phone')[0].getAttribute('autocomplete')` and the same for `uc_phone2`. Click into "Phone number" and pick the saved entry from Chrome's list. Leave without saving | The console answers `"off"` twice: while the rule refuses paste, neither box asks for autofill, so one pick should not fill both. Once the first holds a value and is hidden it still asks for none, and a text the browser puts into the second itself (`insertReplacementText`) is refused. Chrome may ignore `autocomplete="off"`; what it puts into the second box is then taken out again (2.7.x; 2.6.2 let an e-mail pair through). Record whether "Phone number again" is blank, the line under it, and that the pair did not reach the tick |
| L4 | Device check: an Android keyboard. On an Android phone with Chrome and Gboard, open XE-4's form, type 677123456 in "Phone number" and leave it. Copy 677123456 in another app. Long-press "Phone number again" and choose Paste. Then tap the clipboard suggestion in the keyboard's strip. Leave without saving | Paste from the long-press menu is refused, with the paste note. A suggestion the keyboard marks as a paste (`insertFromPaste`) is refused too. One it inserts as typing (`insertText`) cannot be told from typing and goes in. Record whether the suggestion went in, and the keyboard and its version |
| L5 | Device check: a Missing Data Code. At G1 and at G3, run `document.getElementsByName('uc_phone')[0].readOnly` (G1) and `document.getElementsByName('uc_phone2')[0].readOnly` (G3) | Record `true` or `false`. G4 holds the save either way |
| L6 | Device check: `@PASSWORDMASK`. At F1, run `document.getElementsByName('uc_pin')[0].type`, and look at "The PIN as piped:" after F2 | `password`. If it is `text`, the module hides the PIN with its own dots and adds a Show button; record it. Record whether REDCap pipes the PIN in clear after F2 |

---

## Recording the run

Copy these tables into `reports/deploy/LIVE_TEST_<version>_confirm.md` with
a column for what was seen, and note the REDCap version, the browsers, F0 and
R0, and every difference from "Expect". Then, with the project owner's
agreement, delete the instrument `uv_confirm_test` (with it, its survey
settings and the data XE-1 to XE-4 hold on it), the Missing Data Code if
Setup 6 added it, and the scratch project of K1 if it is still there.
