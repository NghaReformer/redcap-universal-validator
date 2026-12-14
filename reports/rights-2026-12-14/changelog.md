# Release note of `fix/view-as-no-account`

For the release after 2.7.3. Put the text below into CHANGELOG.md when the branch is merged.

Two defects that only people who are not administrators meet. Nothing in the database changes. Deploy `UniversalValidator.php` and the `php` folder together.

**The source of a page REDCap refuses held saved values of the record.** A person in a Data Access Group who opens a record of another group, or of no group, by its address gets "belongs to another Data Access Group" and no form. REDCap calls the module's page hook all the same, so the page's source held what the form's rules read of that record: the value of another instrument that a comparison needs (`[start]>=[consent_date]`), the date of a `@UVWINDOW`, and the outcome of each condition. Seen live on REDCap 17.0.6 with module 2.6.2. It needs a project with two or more groups, a rule on the form that reads another instrument, a person who may open both instruments, and a record ID of another group. Versions since 1.6.0 do this; with REDCap 15.6 or later, 2.3.0-rc.3 to 2.6.1 sent the outcomes and not the values, because they took every person for one without rights to the other instrument.

**No designer but an administrator could run a Validation scan, and a lookup in another project refused everybody but an administrator.** A designer with Full Data Set on every instrument was told "your export level for this project reads as No Access" (REDCap 17.0.6, module 2.6.2). `@UVEXISTS` in another project with the agreement "rights" answered "you do not have rights in the project this lookup searches" to every person. The module read the levels per instrument as lists. REDCap's documented `REDCap::getUserRights` gives lists; the framework's `User::getRights()`, which these two ask, gives the columns of `redcap_user_rights`, where the levels are text (`[visit,130][lab,128]`). The 2.6.2 fix of the export level was for the lists only. The lookups and conditions of the project itself were right, because they go on to `REDCap::getUserRights` where the framework gives no list.

### Fixed

- The levels per instrument are read from both shapes, in one place (`ScanPageView::rightsRow`, `withFormLevels`). An empty column grants nothing. A scan and its report, and a lookup in another project, now follow the person's own levels.
- A scan counts the instruments the project has. A level left in a person's rights for an instrument that is gone stops no scan; a new instrument with no level yet counts as no access, and the refusal names it.
- A username with a capital in it finds its rights in the framework's answer too, design rights included: the framework looks the row up as typed and REDCap files it in lower case.
- An administrator who is not listed in the project may start a scan. It said "Your Data Access Group could not be established".
- Rights that do not say which group a person is in are not taken for those of a person in none: no scan, no lookup in another project, no answer from a lookup, unless the request names the group. Every REDCap seen so far says it.
- Rights that have expired open no form for a lookup in the project itself and run no scan, as they already did for a lookup in another project. REDCap turns such a person away before it draws a page, so this counts for a request sent by hand.
- The page of a record in another Data Access Group, or in none, carries nothing of the module for a person in a group (`UniversalValidator::recordIsTheirs`), however the ID in the address is typed (" 2" is record 2 to REDCap). Where the record's group cannot be read, the page says that its checks did not load, and the module log has a `uvalidate-page-error` entry. The same goes for a saved record when the person's own rights cannot be read, in a project with groups: a shared field, a condition's outcome and a date saved earlier were in that page.
- "View project as user" of a person who is listed under User Rights and has no REDCap account yet: the page and every lookup were answered by the rights of the administrator who looked, not of the person. The framework has no user object for such a name, and the module fell back to REDCap's `USERID`. It asks REDCap now who is viewed as (`ScanPageView::viewedAs`). Where REDCap says that somebody is viewed as and not who, a lookup is refused; it was answered by the rights of the name sent with the request, which can be the administrator's. Nobody but the administrator looking was shown anything.

### Documentation

- README: the outcome of a condition on another instrument goes to everyone who opens the form, also to a person without rights to that instrument.

### Tests

- `tests/exists_table_php.php`: what the page of each kind of person holds, with three more kinds (a record in no group for a person in a group and for one in none, a group with no record), and each kind again as a name with no account that an administrator views as. The table had taken the values on a refused page for right. Four more kinds: rights that ended yesterday, end today, end in a week, and ended for a person in a group. Each kind runs again where only the framework's row tells the rights, and where that row leaves the group out.
- Every stub of the framework's user answers in the shape the framework has (`tests/support/raw_rights.php`). All 42 gave lists, and so every suite passed over the scan no designer could start; with the true shape 15 suites fail on 2.6.2. The stubs of `REDCap::getGroupNames` say that a project has no groups the way REDCap does.
- `tests/scan_security_php.php`: the gates of a scan on the framework's own row. `tests/rights_mutations.py`: 105 mutations, every one killed.
