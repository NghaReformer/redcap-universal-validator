# @UVWRITEONCE: what to run after the restart

The dictionary is already on project 177 (server version 2.6.2). The project has no records.
Read `LIVE_HOWTO.md` first. Take the `live` slot. Replace `alert` and `confirm` in each page before any save.

## Live, as administrator (P1)

1. Open `t_main` for a new record `XE-3`. Fill every field. `free` takes the text `He said 'stop',` Enter `then left`. Save and stay.
2. Look at each locked field: text, date, date and time, notes, radio, dropdown, dropdown with search, yes/no, slider, value from `@DEFAULT`. Screenshot at full width and at 375 px.
3. Keys on the dropdown, the search box and its arrow button, the date picker, the slider. The note must say "A change was undone."
4. `w_cas`: set `w_free` so that the saved choice is hidden, then save another field.
5. Open the same form with `id=xe-3`. Locked or not? This settles WRITEONCE-8.
6. Open the form with `&w_text=NEW` in the address. Does REDCap fill the box over the saved value, and does the lock then keep the wrong value?
7. Two tabs, both opened before the first save. Save A in one and B in the other. Read the notice and the module log.
8. Read REDCap's own log rows for the saves. Note the order of the fields and where the record id stands.
9. Send a save by hand with another value for `w_text`. Read the module log.
10. "Delete all data for this form", then the scan. This repeats WRITEONCE-3 on the server.
11. Rename the record, change a locked value, save. Finding or rule problem?
12. Import one record with another value for a locked field. Scan, then save the form.
13. Save time of record `1` against the record `XE-3`, 20 saves each. This is the live side of WRITEONCE-5.

## Live, as survey respondent (P16)

Switch on the survey for `t_main`, one section per page. Public link: answer, Next, Back (is the first page locked?),
save and return later, Start Over. Open the link in the browser where the administrator is signed in: the field must be locked.

## Local

- `python tests/rights_writeonce_browser.py --perf` with `UV_REPORT` set: 1 to 2,000 locked fields on one page. Needs the `browser` and `bench` slots.
- `dbtest.sh <my80|my57|ma1011|ma105> writeonce <worktree> tests/rights_writeonce_db_php.php` with the `db` and `bench` slots, for times that count.

## Waits for a real account that is not an administrator

Locked look and role access for P2 to P15 and P20 on the server. `test_account` in `live-projects.json` is still empty.
The role "Data manager" does not exist on project 177, so `w_role` shows the error of WRITEONCE-2 there until somebody makes the role.
