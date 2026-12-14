"""The live checks on pid 174 (2026-12-13, 06:36 to 06:55, module 2.6.2, REDCap 17.0.6, built-in browser) and the checks that were
not run, one row each, with the reason. Non-administrators were the account uvtag_tester, seen with "View project as user"."""
from rec import M, flush
L = 'live, pid 174: '
E = 'live run 2026-12-13, record '
M(L + 'administrator, all inputs on the form', 'P1', 'page', 'note, z -3.40, limits 7.8 and 11.9, percentile 0.1, chart', 'as expected; chart and table drawn, 37,9 read as a decimal comma', True, E + '1, t_secret')
M(L + 'administrator, save', 'P1', 'save', 'returned values stored', 'z -3.40, 7.8, 11.9 (boy); z -2.56, 7.1, 11.5 (girl)', True, E + '2 and 3, t_other')
M(L + 'only the enrolment form saved', 'P1', 'save', 'nothing written into t_other, which nobody opened', 'lo2 = 7.8, hi2 = 11.9 and t_other_complete = 0 stored; the form shows red on the record page', False, E + '1, Logging page (RANGE-3)')
M(L + 'an unusual value at Save', 'P1', 'page', 'asked as unusual', 'Validation FAILED for: Haemoglobin at enrolment. Save anyway?', False, E + '1, t_main (RANGE-5)')
M(L + 'administrator viewing the project as a user', 'P2', 'page', "the person's rights, not the administrator's", 'as expected', True, E + '2, t_other')
M(L + 'no right to the form of the inputs, no group', 'P5', 'page', 'no date of birth in the page; a note that the save checks it', 'as expected; opening t_main is refused', True, E + '2, t_other, levels 128/130')
M(L + 'no right to the form of the inputs, no group', 'P5', 'save', 'returned values stored from the real inputs', 'weight 13.0: z 2.76, percentile 99.7', True, E + '2, t_other, levels 128/130')
M(L + 'no right to the form of the inputs, group North', 'P6', 'save', 'no date of birth in the page; values stored', 'weight 9.0: z 0.05, percentile 51.9', True, E + '3, t_other, levels 128/130')
M(L + 'record in another group', 'P10', 'page', 'no form', 'no form', True, E + '2, seen by a person in North')
M(L + 'may only read the form with the returned fields', 'P11', 'save', 'values stay after a change of the date of birth on t_main', 'values stay', True, E + '2, levels 130/129')
M(L + 'may only read the form of the inputs', 'P11', 'page', 'checked at once', 'weight 9.0: z 0.05, no note, chart drawn', True, E + '3, levels 129/130')
M(L + 'level codes 128, 129 and 130 of this server', 'P12', 'page', 'none, read only, edit', 'as expected in the rows of P5, P6, P10 and P11', True, E + '2 and 3')
M(L + 'survey of t_other, inputs on t_main, administrator signed in to the same browser', 'P16', 'survey', 'no date of birth in the page', 'none in the page source', True, E + '1')
M(L + 'the same survey, submitted', 'P16', 'save', 'returned values stored', 'weight 6.6 stored, returned fields blank; log: the person who saved may not edit the form "t_other"', False, E + '1, Logging page and module log (RANGE-1)')
M(L + 'which username REDCap reports on a survey', 'P16', 'save', 'a name or none', '[survey respondent]', True, E + '1, Logging page')
N = lambda case, who, sf, exp, why: M(case, who, sf, exp, '', 'not-run', why)
T = 'not run live: the live slot is shared by 13 sessions; the module asks only for the form level and the group, which the rows of P5 to P12 cover. Run on the stub'
for p, w in (('P3', 'design rights, no group'), ('P4', 'design rights, group'), ('P7', 'role, no group'), ('P8', 'role, group'), ('P9', 'several groups'), ('P13', 'export rights'), ('P15', 'expired or removed'), ('P20', 'odd usernames')): N(L + w, p, 'page', 'as on the stub', T)
S = 'not run live: the live slot is shared by 13 sessions. Run on the stub'
N(L + 'locked form and locked record', 'P14', 'page', 'nothing filled', S)
for c in ('public survey', 'Save & Return Later', 'survey queue'): N(L + c, 'P16', 'survey', 'no saved input in the page, returned values written', S)
N(L + 'Data Import Tool, then the scan', 'P17', 'import', 'the scan names the fields that are out of date', 'not run live: the Validation scan is switched off on this server. Run on the stub')
N('API import and mobile app against a real server', 'P17', 'import', 'as on the stub', 'not run: the brief allows no API token of the shared login')
N(L + 'double data entry project', 'P18', 'save', 'as on the stub', 'not run: the test project is not a double data entry project'); N('live: project in production, analysis, completed', 'P19', 'page', 'as on the stub', 'not run: the test project stays in development')
for c in ('screen reader speech (only roles and names were read)', 'print preview on paper size', 'Firefox and Safari'): N(c, 'P1-P20', 'page', 'usable', 'not run: needs a person, or a browser that is not installed for the tests')
M('Windows forced colours, read by eye', 'P1-P20', 'page', 'readable, curves named without colour', 'readable; each curve carries its z-score, the marker and band have a shape in the legend', True, 'screens/chart_forced.png')
flush('notrun.py')
