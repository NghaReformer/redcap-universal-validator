# @UVWRITEONCE on 2.6.2 (a3209a7): findings

Line numbers are those of commit a3209a7. "Guide" is `docs/action_tag_validation_examples.md`.
The checks are in `tests/rights_writeonce_*` on branch `fix/writeonce-findings`.

## Fix state on branch fix/writeonce-findings (from main 0c806f0, 2026-12-20)

Each fix has a check that fails on 0c806f0 and passes on the branch. "Not fixed" says why.

| Finding | State | Check that proves it |
|---|---|---|
| WRITEONCE-1 (a) typed `',` hides changes | Fixed. A line of no known shape after a value is more of that value, when the field is one a person types into (Text or Notes, never the record id). After a field no one types, the row is still not plain. Unit check V6 decided again: a later `[instance = 2],` line is typed text. | bypass section 2 (5 checks); `writeonce_php.php`, 4 new parse checks |
| WRITEONCE-1 (b) the rule problem names no record | Fixed for the save audit: a write-once problem of one record names it (`record`, or `record_hmac` in log mode none, nothing in mode off) and is kept once per record. | bypass section 2, "log raw/hashed/none/off" (4 checks) |
| WRITEONCE-1 (c) the scan does not list the records | Fixed 2026-12-22 on fix/writeonce-1c (user decision 2026-12-21, "Yes, list them"). Each field the record's own log does not let the scan check is a finding with reason `not-checked` at its record, event and instance; the rule problem stays, once per rule and reason. A log or roles that cannot be read list no record. The list is held to the scan's detail limit (1,000,000 findings and 512 MiB by default) and read under the run's gate. No schema change. | config section 6 (5 checks: 3 of 50 listed, one rule problem, stored row with no value, group designer sees own group only, log read failing); `writeonce_module_php.php` (2 checks: a row not spelled out listed, roles unreadable list nothing); bypass section 2 (1 check); live twin I0 and an invariant at every scan (26 checks); 4 mutations, all killed |
| WRITEONCE-2 role renamed or deleted | Fixed. The rule stays; a role the project lacks opens the field for nobody. Staff see "A user role this lock names is not a role of the project any more." The audit and the scan report a rule problem that names the role. A role name of only spaces no one can see is refused. | bypass section 6 (7 checks); config "Nobody"; `writeonce_dom_js.cjs` 1 check; module and live-twin suites |
| WRITEONCE-3 the scan misses wiped forms and deleted instances | Fixed. The scan judges a write-once rule also in a form that is no longer started, and judges each deleted instance of a repeating form that the log shows with a save of the field. The audit of another instance does not judge a deleted one; README and guide now say the scan finds it. | config "a form whose data was deleted", "a repeating instance ... was deleted"; bypass "the scan says cleared" |
| WRITEONCE-4 the notice blames the wrong people | Fixed. Only the save that made the change is told. When the tag names no roles the notice asks the person to tell the study team. | bypass section 1 (3 checks); `writeonce_module_php.php` 2 checks |
| WRITEONCE-5 save time and other projects' records | Not fixed. Not felt on chpr-redcap.org (median 338 ms, live 2026-12-13). The fix needs a stored row floor per record, a schema change. | `rights_writeonce_db_php.php` counts |
| WRITEONCE-6 a value no one can see locks the field | Fixed. Page and audit use the blank test of `@UVREQUIRED` (`Logic::isBlank`). | bypass section 5 (5 checks) |
| WRITEONCE-7 unread value, no note | Fixed. A field REDCap does not give back is not locked and staff see the note. | bypass section 4 "getData answers null" |
| WRITEONCE-8 record id in another letter case | Refuted live: REDCap 17.0.6 answers `id=xe-3` with the page of `XE-3`, locked. Should a page still ask in another case, WRITEONCE-7's note shows. | bypass section 3 (2 checks) |
| WRITEONCE-9 screen reader and the search box | Fixed. The note follows the search box and describes it. | `writeonce_dom_js.cjs` section 16 |
| WRITEONCE-10 user name with a capital outside A to Z | Fixed. User names fold with `mb_strtolower` (`Logic::userKey`). | `rights_writeonce_php.php` P20 "élodie" |
| WRITEONCE-11 randomised value | Not fixed: how REDCap 17 logs an allocation is not known. README and guide now say a change over an allocation logged outside a data save goes unseen. | bypass section 14 pins the present answer |
| WRITEONCE-12 administrator viewing as a data manager | Proven live, then fixed. REDCap 17.0.6 logs the administrator's name for a save made while viewing as `uvtag_tester` (pid 177, record 1, 2026-12-20 21:00: `w_free` saved, log user `ngha.ndze`). The save of this request is now judged by the roles of the user viewed, and the kept role note makes later audits and the scan agree. | `rights_writeonce_php.php` P2 (3 checks) |
| WRITEONCE-13 small things | Role name equal to another role's unique name: left as it is (only a person with User Rights can make it). Testbed sheet steps A1, F and H2/H3 corrected. The other points are for the guide writer. | bypass section 6 |
| WRITEONCE-14 survey-made record never checked | Fixed. A record id line followed only by the form's status line is REDCap's own creating row; `Create Response` is a creating description too. | bypass section 15; P16 in `rights_writeonce_php.php` |
| WRITEONCE-15 search dropdown box shows the new text | Fixed. The box text is put back with the value, once more a tick later. | `writeonce_dom_js.cjs` section 16 |
| WRITEONCE-16 slider not locked on a fresh page | Fixed. The lock waits for jQuery UI to build the slider ("slidecreate", and retries for 10 s). | `writeonce_dom_js.cjs` section 16 (2 checks) |
| WRITEONCE-17 slider note in a 24 px column | Fixed. The note goes under the slider's table. | `writeonce_dom_js.cjs` section 16 |

### WRITEONCE-1 [High] [PROVEN] Two typed characters and Enter in a Notes field hide every change of the locked fields of that record

**Who:** everyone who enters data (P1, P3 to P15), and the people who read the audit (P17).

**Steps**
1. A form has `consent` (date, `@UVWRITEONCE`), `arm` (radio, `@UVWRITEONCE`) and `free` (Notes, no tag).
2. Save record 1 with `consent = 2026-01-01`, `arm = 1` and this text in `free`:
   `He said 'stop',` then Enter, then `then left`. Any text with `',` at the end of a line does it: `a',` Enter `b` is enough.
3. Change `consent` and `arm` in a way the page lock does not stop (an import, an API call, a second tab opened before step 2).

**Expected:** a finding `changed` for both fields (Guide 5328 to 5332), and the person who saved is told.

**Actual:** no finding at step 3 or at any later change of these fields. The person is told nothing. The module
log gets one "rule problem" entry. It names no record, and it is written once for the form and event of the
whole project, so the same on a second record writes nothing at all. The Validation scan lists one problem and
does not say which records it could not check (3 of 50 in the test). It works the same when the text is
in the save that changes the date. The order of the fields on the form does not matter.

The guide says a save the log does not spell out is a rule problem (Guide 5413), and the user guide says a rule
problem names no record (`docs/USER_GUIDE.md` 1019). Nobody reading the two can find the record, so the change stays hidden.

**Cause:** `php/ValueHistory.php:834`. After a line that ends with `',` the next line must look like `field = '`.
When it does not, the whole row is marked `stray`, and line 794 then reads every field of the row as unknown.
REDCap never writes such a line, so it can only be the rest of the typed text.
The entry without a record: `UniversalValidator.php:8179` (`logUnconfigurable`) and `php/ScanRuns.php:1855`.

**Failing tests:** `rights_writeonce_bypass_php.php`, section 2 (8 checks); `rights_writeonce_config_php.php`, "3 of 50 records".

**Proposed fix:** (a) In `blocks()`, a line of no known shape after a value continues that value. On a copy in
the scratchpad this one change brought every hidden change back. It also breaks 3 unit checks of
`writeonce_php.php` that fix the present reading (for example V6, a typed `[instance = 2],` line), so those
cases need a decision. (b) For this tag, put the record in the problem entry and in its fingerprint, as a finding
does, and list the records in the scan.

### WRITEONCE-2 [High] [PROVEN] Renaming or deleting one role opens the locked field for everybody

**Who:** P5, P6, P11 to P13, P16 (let in), P17 (nothing in the scan). The cause can be any person with User Rights, without design rights.

**Steps**
1. `arm` has `@UVWRITEONCE={"roles":["Data manager"]}` and holds a saved value.
2. On the User Rights page rename the role to "Data managers" (or delete it).
3. Open the record as a nurse, or open the survey.

**Expected:** the field stays locked and the message says the role is not found. That is what the tag does when the
roles cannot be read: it locks for everyone and adds a note (Guide 5301).

**Actual:** the field is open on the form and on the survey. A red message names the missing role (on a survey a general text).
A change saved then is not logged and the person is not told. The scan shows no violation. With two roles in the
tag, the loss of one opens the field for everyone too.
When the name is right again, the next save and the scan do report the change made meanwhile.

The guide says only that a wrong role name is a configuration error (Guide 5278). It does not say that the lock is then off.

**Cause:** `UniversalValidator.php:5372` to `5385`. An unknown role turns the whole rule into a configuration error,
so the page, the audit and the scan drop it.

**Failing tests:** `rights_writeonce_bypass_php.php`, section 6 (6 checks).

**Proposed fix:** keep the rule and drop only the unknown role. Lock for everyone who holds none of the roles that are
left, show the message to staff, and audit as before.

### WRITEONCE-3 [High] [PROVEN] The scan misses a locked value that was wiped by deleting the form's data or a repeating instance, and calls the scan complete

**Who:** P17 and P1 (who rely on the scan), P14 (the person with the delete right leaves no trace in the module).

**Steps**
1. Form `enrol` holds locked values. Another form of the record holds data too.
2. Use "Delete all data for this form". For a repeating form, delete instance 2.
3. Run the Validation scan. For the repeating form also save instance 1 again.

**Expected:** the scan reports `cleared`. The guide names both cases: deleting a form's data, an event or a repeating
instance is "found afterwards", by the audit of the next save of the form and by the Validation scan (Guide 5327 to 5330).

**Actual:** the scan says complete, with no finding and no problem. For the repeating instance the audit of
instance 1 finds nothing either. The form case is found only when somebody saves that form again.

**Cause:** `php/ScanRuns.php:2032`. The scan judges a rule only in a form that was started (`formStartedIn`, 1671),
and a wiped form no longer counts as started. A deleted instance is not in the record any more, so nothing asks for it.

**Failing tests:** `rights_writeonce_config_php.php`, the two "was deleted" checks and the one after them;
`rights_writeonce_bypass_php.php`, "the scan says cleared".

**Proposed fix:** do not apply that gate to this tag when the field's history holds a save. Take the list of instances
to judge from the history too, not only from the record. If that is too much, correct the guide.

### WRITEONCE-4 [Medium] [PROVEN] The notice after a save blames the wrong people, again and again

**Who:** every person who later saves the same form (P3 to P9).

**Steps:** a nurse saves over a locked value from an old tab. Later Ann opens the record, changes another field and saves. She saves five more times.

**Expected:** "The person whose save went over a locked value is told on the next page" (Guide 5331).

**Actual:** Ann is told at each of her saves that "this field is locked, and the value now saved is not the one it was
locked with. Ask someone who may change it to put the locked value back." She did not touch it. When the tag names
no roles, nobody may change it, so the advice cannot be followed.

**Cause:** `UniversalValidator.php:908` keeps the notice for every open finding of the form, also when the log
already holds it. The text is at line 194.

**Failing tests:** `rights_writeonce_bypass_php.php`, section 1 (3 checks).

**Proposed fix:** keep the notice only when the finding's `changed_at` is this save. When the tag names no roles, use a text that asks the person to tell the study team.

### WRITEONCE-5 [Medium] [PROVEN on a model of REDCap's tables] Save time depends on other projects that use the same record names

**Who:** everyone, on a server where many projects keep their log in the same table and number their records 1, 2, 3.

**Steps:** record "1" of the project has 20 log rows. Other projects of the same log table also have a record "1" with 100 rows each. Save record "1".

**Expected:** a few milliseconds, as for a record name no other project uses (3 to 15 ms).

**Actual:** the server reads the rows of every project's record "1". Counted on MySQL 8.0: 10,063 rows read with
100 other projects and 191,175 with 1,000, for a record with 20 rows of its own. A record name no other project uses
reads 303 rows for 100 rows of its own. The size of the project itself changes nothing (10,000 and 50,000 records: 303 rows both times).
Times, taken while the computer was busy and so only a guide: about 0.4 s with 1,000 other projects on MySQL 8.0,
MySQL 5.7 and MariaDB 10.11, and 7 to 16 s with 5,000.

**Cause:** `php/ValueHistory.php:385` (`page`). The query names project and record, but REDCap's log table has no index
on both, so the server picks the index on the object type and reads far more rows than it needs. The indexes in the test are
the ones the module's own test uses (`tests/mysql/cases/history.php`). They were not compared with a real server.

**Proposed fix:** add a lower limit on the row number, taken from the record's own first row and kept in the
module's lookup tables, so that a save reads only newer rows.

### WRITEONCE-6 [Low] [PROVEN] A value that cannot be seen locks the field

**Who:** P5 to P13, P16.

**Steps:** save a Notes or Text field that holds only a no-break space (Alt+0160), a zero-width space, an ideographic space, a form feed or a byte-order mark. Such characters come with text pasted from Word or a web page. Open the record again.

**Expected:** "A blank" locks nothing (Guide 5252). `@UVREQUIRED` reads each of these as blank.

**Actual:** the box looks empty, is locked, and cannot be filled in.

**Cause:** `UniversalValidator.php:5298` trims space, tab and line breaks only.

**Failing tests:** `rights_writeonce_bypass_php.php`, section 5 (5 checks).

**Proposed fix:** use the blank test of `@UVREQUIRED`, in the audit too.

### WRITEONCE-7 [Low] [PROVEN] When the saved value cannot be read, the field is open and no note says so

**Who:** P1, P3 to P15.

**Steps:** REDCap's `getData` answers nothing or leaves the record out (it does not stop with an error).

**Expected:** "When the saved value cannot be read, the field is not locked. Staff see a note saying so" (Guide 5348).

**Actual:** not locked, no note.

**Cause:** `UniversalValidator.php:5296` skips a field whose state is not "ok". Only an exception (5281) leads to the note.

**Failing test:** `rights_writeonce_bypass_php.php`, section 4, "getData answers null".

**Proposed fix:** when the state of a field is "unreadable", send the rule with `writeonceValuesUnread`, as for an exception.

### WRITEONCE-8 [Medium] [SUSPECTED] A record opened with another letter case in the address is not locked

**Who:** P5 to P15.

**Steps:** record `XE-3` holds locked values. Open the form with `id=xe-3` in the address.

**Expected:** locked, or the note of WRITEONCE-7.

**Actual (simulated):** the page locks nothing and shows no note. The module asks for `xe-3`, gets `XE-3` back, and reads that as "not in the answer" (`UniversalValidator.php:16781`, then 5296).

**Not proven:** whether REDCap 17 corrects the letter case of the address before the module runs. One look at a live form settles it.

**Failing test:** `rights_writeonce_bypass_php.php`, section 3.

### WRITEONCE-9 [Low] [PROVEN] A screen reader says nothing about the lock in a dropdown with search

**Who:** P5 to P13 and P16 who use a screen reader or only the keyboard.

**Steps:** a dropdown with "enable auto-complete", locked. Move to its search box with Tab.

**Expected:** the lock note is read with the box, as for a text box, a notes box and a plain dropdown.

**Actual:** the box is read-only and has no description. The note is tied to the hidden list. The note also
stands between the list and its search box. The module's other tags move it away from there, because REDCap's own script looks
for the box right next to the list (`js/engine.js` 5524 to 5531).

**Cause:** `js/engine.js:8854` (`attach`) never calls `QRID_followWidget` (5532). Seen in headless Chromium 151 in two separate runs.

**Failing tests:** `rights_writeonce_browser.py`, BR-6 and BR-11.

**Proposed fix:** call `QRID_followWidget` in `attach` and at each undo.

### WRITEONCE-10 [Low] [PROVEN] A user name with a capital letter outside A to Z is locked out of its own role

**Who:** P20 in the role.

**Steps:** the rights table holds `élodie`, the person signs in as `Élodie`. The person is in the named role.

**Expected:** the field is open, as it is for `JANE.DOE` and `jane.doe`.

**Actual:** locked, and a change by this person is logged as a violation.

**Cause:** `php/RoleBook.php:48` and `UniversalValidator.php:7106` use `strtolower`, which changes only A to Z.

**Failing test:** `rights_writeonce_php.php`, "in the role as élodie".

**Proposed fix:** `mb_strtolower` in both places, or the folding of `Logic::roleKey`.

### WRITEONCE-11 [Medium] [SUSPECTED] A change over a randomised value may go unseen

**Who:** P4 to P15 in a randomised study.

**Steps:** REDCap's randomisation fills `arm` and logs it in a row that is not a data save. The page locks it. The arm is then changed by an import or an API call, and the form is saved.

**Expected:** "the check finds no first save and reports a rule problem" (Guide 5259).

**Actual (simulated):** no finding and no problem. The change is read as the first save, so the wrong arm becomes the locked value. When REDCap logs the allocation as a data save, the change is found.

**Not proven:** how REDCap 17 logs an allocation. Randomisation was not set up on the test project.

**Failing test:** `rights_writeonce_bypass_php.php`, section 14.

**Proposed fix:** look for the allocation row too. Until then correct the guide and advise against relying on the audit for a randomised field.

### WRITEONCE-12 [Low] [PROVEN live 2026-12-20] An administrator who views the project as a data manager may be reported for a change the page allowed

**Who:** P2.

**Steps:** an administrator picks a data manager under "View project as user". The page opens the field for the role. The administrator saves a change.

**Actual (simulated):** if REDCap logs the administrator's own name, the audit finds no role and logs a violation.

**Not proven:** which name REDCap 17 writes to its log then. It needs a real non-administrator account.

**Failing test:** `rights_writeonce_php.php`, "administrator viewing as a data manager changes the arm".

### WRITEONCE-13 [Info] [PROVEN] Small things to decide or to write down

- A role whose shown name equals the unique name of another role opens the field for its members (`"roles":["U-DM1"]` and a role named "U-DM1"). Test: section 6. Only a person with User Rights can make such a role, and that person can join the real role anyway.
- A person who may edit User Rights can join the role, change the value and leave the role. The module keeps "held a role" for that save, so the audit stays silent by design. The guide does not warn about it.
- A value put in by `@DEFAULT` is locked by the first save, also when nobody looked at it. The guide does not say so.
- A locked text box, notes box and dropdown have the same colours as an open one. Only the note tells them apart.
- The default note does not say who can change the value. A `message` solves it.
- The page lock can be taken off by a person who uses the developer tools (a new box of the same name posts its value). The guide says the lock is the browser's only. The audit reports such a save at once.
- `docs/testbed/WRITEONCE_LIVE_ACCEPTANCE.md`, steps H2 and H3, expect a rule problem after a form's data is deleted. The code and the guide now read it as a clearing.

### WRITEONCE-14 [High] [PROVEN live] A record made by a public survey is never checked

**Who:** everyone in a study whose records start as a survey (P16 makes them, P3 to P15 change them, P17 reads the scan).

**Steps (live, pid 177, REDCap 17.0.6, 2026-12-13):** records 2, 3 and 4 were made by the public survey of `t_main`
(one-page and multi-page). Each was later opened on the data entry form and `w_dd` changed from 1 to 3.

**Expected:** a `changed` finding at each save, the notice, and the scan listing the three.

**Actual:** no finding, no notice, and the scan did not list them. Record 1, made on the data entry form, was found.

**Cause:** the Logging page shows the survey's first row as `..., record_id = '2', t_main_complete = '0'`: the record id
line comes before the form's status line, where a data entry form writes it last. `ValueHistory::madeLast` and
`startOf` did not accept that row as the record's start, so the history was "startrow" unknown. The rule problem
was already logged for the instrument, so nothing at all was written.

**Fixed:** a record id line followed only by one status line (`<form>_complete = '0'`, `'1'` or `'2'`) is REDCap's own.

### WRITEONCE-15 [Low] [PROVEN live] A locked dropdown with search shows the new choice in its box

**Steps (live):** `w_cas` is a locked dropdown with auto-complete holding "Yaounde". Pick "Bamenda" from the open list.

**Actual:** the value stays code 1 and "A change was undone" shows, but the search box reads "Bamenda".

**Cause:** jQuery UI's autocomplete writes the picked text into the box after the select's change was handled.

**Fixed:** the box text is put back with the value, and once more a tick later.

### WRITEONCE-16 [Low] [PROVEN live] A locked slider still moves on a fresh page

**Steps (live):** open a record whose slider `w_slider` holds 40. Drag the handle, or press the arrow keys on it.

**Actual:** the handle moves to 91 (mouse) or 60 and 100 (keys). The number box keeps 40, so the saved value holds, but
the handle shows another value. `slider('option','disabled')` is false. It turns true only after a later lock call.

**Cause:** the page script ran before REDCap built the slider, and jQuery UI refuses "disable" on a slider not built
yet; the error was caught and the lock never tried again.

**Fixed:** the lock waits for the slider: on jQuery UI's "slidecreate" and by a retry every 250 ms for 10 s, and at each undo.

### WRITEONCE-17 [Low] [PROVEN live] The slider's lock note covers the next questions

**Steps (live):** a locked slider, desktop and 375 px wide. See `live_slider_note.jpg`.

**Actual:** the note sits in the number box's cell, 24 px wide and 248 px high, and lies over the next three questions.

**Fixed:** the note goes under the slider's table.
