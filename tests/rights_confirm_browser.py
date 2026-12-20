"""rights_confirm_browser.py - @UVCONFIRM in a real Chromium with real key presses,
pastes, drags and clicks. Each check says what the guide promises; a failing
check is a defect of the tag (or of this test), never of the machine's speed.

  python tests/rights_confirm_browser.py [--csv FILE] [--only text]
"""
import csv
import os
import sys

from playwright.sync_api import sync_playwright

from rights_confirm_rig import Rig, box, clip, line, masked, paste, save, typein, val

ROWS, FAILS = [], []
ONLY = sys.argv[sys.argv.index('--only') + 1] if '--only' in sys.argv else ''
CASES = []


def case(fn):
    CASES.append(fn)
    return fn


def check(name, person, surface, expected, actual):
    ok = expected == actual
    ROWS.append([name, person, surface, str(expected), str(actual), 'pass' if ok else 'fail', 'tests/rights_confirm_browser.py'])
    if not ok:
        FAILS.append(name)
        print(f'FAIL [{person}] {name}\n     expected {expected!r}\n     actual   {actual!r}')


CLERK = {'user': 'clerk', 'rights': {'forms': {'t_main': '130', 't_secret': '128'}, 'group_id': None, 'expiration': ''}}
CL = 'P5 clerk'
HINT = 'Type “Phone number” again here, from the source. The first entry is hidden until the two match.'
NOFIRST = 'Type the first entry in “Phone number” too, from the source. This entry is hidden until the two match.'
DIFFER = '✗ The two entries differ. Check the source and type the second one again.'
MATCH = '✓ The two entries match.'
NOPASTE = 'Paste and suggested text are turned off here: type the value.'
HELD = 'held: Cannot save yet — please fix the flagged field(s):\n• Phone number again'


def pair(tag='@UVCONFIRM=[phone]', **more):
    dd = {'before': {'label': 'Name'},
          'phone': {'label': 'Phone number', **more.pop('first', {})},
          'phone2': {'label': 'Phone number again', 'ann': tag, **more.pop('second', {})},
          'sex': {'label': 'Consent given', 'type': 'yesno'},
          'after': {'label': 'Town'}}
    dd.update(more.pop('dd', {}))
    return {'form': 't_main', 'dd': dd, 'person': CLERK, **more}


@case
def happy_path(R):
    p = R.open(pair())
    check('nothing typed: nothing hidden, nothing said, saves', CL, 'page', (False, '', 'saved'), (masked(p, 'phone'), line(p, 'phone2'), save(p)))
    typein(p, 'phone', '677123456')
    check('first left: hidden, asked again, held', CL, 'page', (True, HINT, HELD), (masked(p, 'phone'), line(p, 'phone2'), save(p)))
    check('a held save keeps what was typed', CL, 'save', '677123456', val(p, 'phone'))
    typein(p, 'phone2', '677123465')
    check('a difference: said, hidden, held', CL, 'page', (DIFFER, True, HELD), (line(p, 'phone2'), masked(p, 'phone'), save(p)))
    check('... both entries are kept after the hold', CL, 'save', ('677123456', '677123465'), (val(p, 'phone'), val(p, 'phone2')))
    check('... the focus goes to the second entry', CL, 'save', 'phone2', p.evaluate('document.activeElement.name'))
    typein(p, 'phone2', '677123456')
    check('a match: tick, shown, saves', CL, 'page', (MATCH, False, 'saved'), (line(p, 'phone2'), masked(p, 'phone'), save(p)))
    check('no script error on the page', CL, 'page', [], p.errors)


@case
def paste_rules(R):
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    paste(p, 'phone2', '677123456')
    check('paste into the second entry is refused', CL, 'page', '', val(p, 'phone2'))
    box(p, 'phone2').click()
    p.keyboard.press('Control+Shift+V')
    check('paste as plain text (Ctrl+Shift+V) is refused', CL, 'page', '', val(p, 'phone2'))
    p.keyboard.press('Shift+Insert')
    check('paste with Shift+Insert is refused', CL, 'page', '', val(p, 'phone2'))
    check('... and the line says so', CL, 'page', True, NOPASTE in line(p, 'phone2'))
    # copy out of the first
    clip(p, 'before')
    box(p, 'phone').click()
    p.keyboard.press('Control+A')
    p.keyboard.press('Control+C')
    check('copy out of the hidden first entry is refused', CL, 'page', 'before', p.evaluate('navigator.clipboard.readText()'))
    p.keyboard.press('Control+X')
    check('cut out of the hidden first entry is refused', CL, 'page', ('before', '677123456'), (p.evaluate('navigator.clipboard.readText()'), val(p, 'phone')))


@case
def both_pasted(R):
    """The tag's one purpose is that the value is typed twice. Pasting the second entry first, then the first, types nothing."""
    p = R.open(pair())
    paste(p, 'phone2', '677123456')
    paste(p, 'phone', '677123456')
    check('both entries pasted, the second one first: the pair must not be confirmed', CL, 'page', False, line(p, 'phone2') == MATCH)
    check('... and the save must be held', CL, 'save', HELD, save(p))
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    # the first cleared: the paste is let in; then the first typed back by undo
    box(p, 'phone').click()
    p.keyboard.press('Control+A')
    p.keyboard.press('Delete')
    p.keyboard.press('Tab')
    paste(p, 'phone2', '677123456')
    paste(p, 'phone', '677123456')
    check('the first entry emptied, the value pasted into both: not confirmed', CL, 'save', HELD, save(p))


@case
def undo_is_no_paste(R):
    p = R.open(pair())
    paste(p, 'phone2', '677123456', leave=False)
    p.keyboard.press('Control+A')
    p.keyboard.press('Delete')
    typein(p, 'phone', '677123456')
    box(p, 'phone2').click()
    p.keyboard.press('Control+Z')
    p.wait_for_timeout(30)
    got = val(p, 'phone2')
    check('undo does not bring a pasted value back into the second entry', CL, 'page', '', got)


@case
def drag_and_drop(R):
    sp = pair(dd={'src': {'label': 'Text on the page: 677123456', 'type': 'descriptive'}})
    p = R.open(sp)
    typein(p, 'phone', '677123456')
    box(p, 'phone').select_text()
    p.drag_and_drop('input[name="phone"]', 'input[name="phone2"]')
    check('drag out of the hidden first entry into the second is refused', CL, 'page', '', val(p, 'phone2'))


@case
def script_sets_value(R):
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    p.evaluate("()=>{const b=document.getElementsByName('phone2')[0]; b.value='677123456'; b.dispatchEvent(new Event('change',{bubbles:true}));}")
    p.wait_for_timeout(50)
    check('a value a script writes into the second entry is confirmed like a typed one (the page cannot tell)', CL, 'page', 'saved', save(p))


@case
def layout_jump_click_lost(R):
    """A click on the control below, straight from an entry: the lines that appear or go must not move the page under the mouse."""
    for which, first in (('from the first entry', True), ('from the second entry, a match', False)):
        p = R.open(pair())
        if first:
            typein(p, 'phone', '677123456', leave=False)
        else:
            typein(p, 'phone', '677123456')
            typein(p, 'phone2', '677123456', leave=False)
        b = p.locator('#opt-sex_1').bounding_box()
        x, y = b['x'] + b['width'] / 2, b['y'] + b['height'] / 2
        p.mouse.move(x, y)
        p.mouse.down()
        p.wait_for_timeout(60)
        p.mouse.up()
        p.wait_for_timeout(60)
        b2 = p.locator('#opt-sex_1').bounding_box()
        check(f'a click on "Yes" below, {which}, ticks "Yes"', CL, 'page', '1', val(p, 'sex'))
        check(f'... the page does not move under the mouse ({which})', CL, 'page', 0, round(b2['y'] - b['y']))
    for which, first in (('a match', False),):
        p = R.open(pair())
        typein(p, 'phone', '677123456')
        typein(p, 'phone2', '677123456', leave=False)
        b = p.locator('[name="submit-btn-saverecord"]').bounding_box()
        p.mouse.move(b['x'] + b['width'] / 2, b['y'] + b['height'] / 2)
        p.mouse.down()
        p.wait_for_timeout(60)
        p.mouse.up()
        p.wait_for_timeout(60)
        check(f'a click on Save straight from the second entry, {which}, saves', CL, 'save', 1, p.evaluate('__saves.length'))


@case
def screen_reader_tree(R):
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    box(p, 'phone').click()
    cdp = p.context.new_cdp_session(p)
    tree = cdp.send('Accessibility.getFullAXTree')['nodes']
    found = [n for n in tree if n.get('value', {}).get('value') == '677123456' or n.get('name', {}).get('value') == '677123456']
    roles = sorted({n['role']['value'] for n in found})
    check('the hidden first entry is not given to a screen reader in clear', 'P5 clerk with a screen reader', 'page', [], roles)
    node = [n for n in tree if n.get('role', {}).get('value') == 'textbox' and 'Phone number' == n.get('name', {}).get('value')][0]
    check('... it is described as hidden', 'P5 clerk with a screen reader', 'page', True, 'Hidden, so that' in node.get('description', {}).get('value', ''))


@case
def read_only_viewer(R):
    """A form the person may only read, or a locked one: REDCap disables every box and draws no Save button."""
    who = 'P11 read only / P14 locked form'
    person = {'user': 'clerk', 'rights': {'forms': {'t_main': '129', 't_secret': '128'}, 'group_id': None, 'expiration': ''}}
    for what, v in (('a first entry saved before the tag', {'phone': '677123456'}), ('a saved pair that differs', {'phone': '677123456', 'phone2': '677123465'})):
        p = R.open(pair(values=v, readonly=True) | {'person': person})
        check(f'{what}: the saved value can be read', who, 'page', False, masked(p, 'phone'))
        check(f'{what}: nobody is told to type in a box they cannot type in', who, 'page', False, 'ype' in line(p, 'phone2'))


@case
def equal_or_not(R):
    """What the person types twice, and whether the two are one value by the guide."""
    T = [  # first, second, validation, tag keys, match?
        ('abc', 'ABC', '', '', True), ('abc ', ' abc', '', '', True), ('12 3', '123', '', '', False), ('é', 'É', '', '', False),
        ('0677', '677', '', '', False), ('1.0', '1', '', '', False), ('1.0', '1', 'number', '', True), ('007', '7', 'integer', '', True),
        ('5,5', '5.5', 'number_comma_decimal', '', True), ('677 12 34', '677-123-4', '', '"compare":"digits"', True),
        ('abc', 'ABC', '', '"caseSensitive":true', False), ('-0', '0', 'number', '', True), ('+5', '5', 'number', '', True),
        ('مرحبا 12', 'مرحبا 12', '', '', True), ('<b>1</b>', '<b>1</b>', '', '', True), ('x' * 3000, 'x' * 3000, '', '', True),
        ('x' * 3000, 'x' * 2999 + 'y', '', '', False), ('2026-12-01', '2026-12-01', 'date_ymd', '', True), ('😀1', '😀1', '', '', True),
    ]
    for a, b, v, k, want in T:
        tag = '@UVCONFIRM={"of":"[phone]"' + (',' + k if k else '') + '}'
        p = R.open(pair(tag, first={'val': v}, second={'val': v}))
        box(p, 'phone').fill(a)
        p.keyboard.press('Tab')
        box(p, 'phone2').click()
        p.keyboard.insert_text(b)
        p.keyboard.press('Tab')
        p.wait_for_timeout(20)
        check(f'{a[:20]!r} against {b[:20]!r} {v} {k}: {"one value" if want else "two values"}', CL, 'page', want, line(p, 'phone2') == MATCH)


@case
def look_alike(R):
    """Two entries a person sees as the same text. Whatever the verdict, the person must learn what to do."""
    for what, a, b in (('é in one code point and in two', 'André', 'André'),
                       ('a no-break space inside', '677 123', '677 123'),
                       ('marks a phone\'s contact list puts round a number', '‪677123456‬', '677123456'),
                       ('a zero-width space', '677123​456', '677123456')):
        p = R.open(pair())
        paste(p, 'phone', a)
        box(p, 'phone2').click()
        p.keyboard.insert_text(b)
        p.keyboard.press('Tab')
        p.wait_for_timeout(20)
        ln = line(p, 'phone2')
        check(f'{what}: accepted, or the line says a character that cannot be seen differs', CL, 'page', True,
              ln == MATCH or 'space' in ln or 'cannot be seen' in ln or 'invisible' in ln)


@case
def other_tags_beside(R):
    """While the first entry is hidden, no line on the page shows it."""
    V = '677123456'
    firsts = {
        '@UVALIDATE, a pattern': ({'ann': '@UVALIDATE={"algorithm":"none","pattern":"^6[0-9]{8}$"}'}, V),
        '@UVALIDATE, Luhn': ({'ann': '@UVALIDATE=luhn'}, '79927398713'),
        '@UVALIDATE, Luhn, wrong check digit': ({'ann': '@UVALIDATE=luhn'}, '79927398710'),
        '@UVALIDATE default, lower case': ({'ann': '@UVALIDATE'}, 'fc1-0589c'),
        '@UVASSERT': ({'ann': '@UVASSERT={"assert":"[phone]<>[after]","message":"The phone and the town differ."}'}, V),
        '@UVRANGE outside its limits': ({'val': 'number', 'ann': '@UVRANGE={"soft":[10,20],"hard":[5,30]}'}, '27.35'),
        '@UVREQUIRED': ({'ann': '@UVREQUIRED'}, V),
        '@UVDELTA': ({'val': 'number', 'ann': '@UVDELTA={"vs":"[after]","max":2}'}, '61.75'),
        '@UVWINDOW': ({'val': 'date_ymd', 'ann': '@UVWINDOW={"notFuture":true}'}, '2031-07-19'),
        '@CHARLIMIT': ({'ann': "@CHARLIMIT='20'"}, V),
    }
    for what, (first, v) in firsts.items():
        sp = pair(first=first, second={'val': first.get('val', '')}, values={'after': '50'} if 'DELTA' in what else {})
        p = R.open(sp)
        typein(p, 'phone', v)
        p.wait_for_timeout(60)
        text = p.evaluate("()=>document.body.innerText+' '+[...document.querySelectorAll('[title],[aria-label]')].map(e=>(e.title||'')+' '+(e.getAttribute('aria-label')||'')).join(' ')")
        check(f'{what} on the first entry: no line shows the hidden value', CL, 'page', (True, False), (masked(p, 'phone'), v.lower() in text.lower()))
        errs = [r.get('configError') for r in p.cfg['rules'] if r.get('configError')]
        if errs:
            print('  note', what, errs)


@case
def second_entry_echo(R):
    """The second entry typed before the first is hidden "the same way": with its piping and the fields worked out from it."""
    sp = pair(dd={'c2': {'label': 'Calc of the second', 'type': 'calc', 'calc': '[phone2]*1'},
                  'p2': {'label': 'You typed [phone2]', 'type': 'descriptive'}})
    p = R.open(sp)
    typein(p, 'phone2', '677123456')
    check('second typed first: hidden, its piping hidden', CL, 'page', (True, 'hidden'),
          (masked(p, 'phone2'), p.evaluate("getComputedStyle(document.querySelector('.piperec-351-phone2')).visibility")))
    check('... and a calc that reads it is hidden too', CL, 'page', ('677123456', 'hidden'),
          (val(p, 'c2'), p.evaluate("getComputedStyle(document.getElementsByName('c2')[0]).visibility")))


@case
def branches_and_cross_form(R):
    sp = pair('@UVCONFIRM={"of":"[phone]","when":"[secret_yn]=\'1\'"}', dd={'secret_yn': {'form': 't_secret', 'type': 'yesno'}},
              values={'secret_yn': '1'})
    for who, lv in (('P5 clerk who may read the other form', '130'), ('P11 clerk who may not', '128')):
        person = {'user': 'clerk', 'rights': {'forms': {'t_main': '130', 't_secret': lv}, 'group_id': None, 'expiration': ''}}
        p = R.open(sp | {'person': person})
        typein(p, 'phone', '677123456')
        typein(p, 'phone2', '677123465')
        check('"when" on another form: the difference is said', who, 'page', True, DIFFER in line(p, 'phone2'))
        check('... the save goes through (the guide: such a rule is advisory)', who, 'save', 'saved', save(p))
        check('... and the page tells the person so, and which field was read', who, 'page', True, line(p, 'phone2') != DIFFER)


@case
def confirm_and_off(R):
    p = R.open(pair('@UVCONFIRM={"of":"[phone]","blockSave":"confirm"}'))
    typein(p, 'phone', '1')
    typein(p, 'phone2', '2')
    check('blockSave confirm: asks, No keeps the form', CL, 'save', 'asked: Validation FAILED for:\n• Phone number again\n\nSave anyway? / nothing', save(p))
    p.evaluate('window.__answer=true')
    check('blockSave confirm: Yes saves once', CL, 'save', 'asked: Validation FAILED for:\n• Phone number again\n\nSave anyway? / saved', save(p))
    check('... one save', CL, 'save', 1, p.evaluate('__saves.length'))
    p = R.open(pair('@UVCONFIRM={"of":"[phone]","blockSave":"off"}'))
    typein(p, 'phone', '1')
    typein(p, 'phone2', '2')
    check('blockSave off: said, saved', CL, 'save', (DIFFER, 'saved'), (line(p, 'phone2'), save(p)))


@case
def enter_and_fast_save(R):
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    typein(p, 'phone2', '677123465', leave=False)
    p.keyboard.press('Enter')
    p.wait_for_timeout(30)
    check('Enter in a differing second entry does not save', CL, 'save', (0, 1), (p.evaluate('__saves.length'), p.evaluate('__alerts.length')))
    check('"-- Cancel --" is never held', CL, 'save', 'saved', save(p, 'submit-btn-cancel'))
    p.evaluate("()=>{dataEntrySubmit('submit-btn-savecontinue')}")
    check('a save REDCap starts by name (Save changes and leave) is held', CL, 'save', 1, p.evaluate('__saves.length'))
    b = p.locator('[name="submit-btn-saverecord"]')
    b.dblclick()
    check('a double click on Save is held twice', CL, 'save', 1, p.evaluate('__saves.length'))


@case
def survey(R):
    who = 'P16 respondent'
    p = R.open(pair(context='survey'))
    typein(p, 'phone', '677123456')
    check('survey: hidden, asked again, Submit held', who, 'survey', (True, HINT, HELD), (masked(p, 'phone'), line(p, 'phone2'), save(p)))
    check('survey: Previous Page is not held', who, 'survey', 'saved', save(p, 'submit-btn-saveprevpage'))
    sp = pair('@UVCONFIRM={"of":"[phone]","message":{"en":"The two differ.","fr":"Les deux diffèrent."}}', context='survey')
    p = R.open(sp)
    p.evaluate("""()=>{window.REDCap={MultiLanguage:{getCurrentLanguage:()=>'fr',isInitialized:()=>true,onLangChanged(){}}}}""")
    typein(p, 'phone', '677123456')
    check('survey in French: the sentence that asks for the second entry is not English', who, 'survey', False, 'again here, from the source' in line(p, 'phone2'))


@case
def conflict_and_errors(R):
    p = R.open(pair('@UVCONFIRM={"of":"[phone]","when":"[sex]=\'1\'"} @UVCONFIRM={"of":"[phone]","when":"[after]<>\'\'"}'))
    typein(p, 'phone', '1')
    typein(p, 'phone2', '2')
    check('two tags, no condition true: nothing compared', CL, 'page', ('', 'saved'), (line(p, 'phone2'), save(p)))
    p.locator('#opt-sex_1').click()
    p.wait_for_timeout(40)
    check('two tags, one condition true: held', CL, 'page', (DIFFER, HELD), (line(p, 'phone2'), save(p)))
    typein(p, 'after', 'x')
    p.wait_for_timeout(40)
    check('both conditions true: the conflict is said and the save is not held', CL, 'page', (True, 'saved'), ('Validation conflict' in line(p, 'phone2'), save(p)))


@case
def branching(R):
    sp = pair(second={'branching': "[sex] = '1'"})
    p = R.open(sp)
    typein(p, 'phone', '677123456')
    check('second entry hidden by branching: first not hidden, saves', CL, 'page', (False, 'saved'), (masked(p, 'phone'), save(p)))
    p.locator('#opt-sex_1').click()
    p.wait_for_timeout(600)
    check('... shown: first hidden, held', CL, 'page', (True, HELD), (masked(p, 'phone'), save(p)))


@case
def password(R):
    p = R.open(pair(first={'ann': '@PASSWORDMASK'}, dd={'pp': {'label': 'PIN: [phone]', 'type': 'descriptive'}}))
    typein(p, 'phone', '4821')
    check('@PASSWORDMASK: no Show button, piping hidden, held', CL, 'page', (0, 'hidden', HELD),
          (p.locator('[data-uv-confirm-show="phone"]').count(), p.evaluate("getComputedStyle(document.querySelector('.piperec-351-phone')).visibility"), save(p)))


@case
def show_button(R):
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    b = p.locator('[data-uv-confirm-show="phone"]')
    check('Show is reached by Shift+Tab from the second entry', 'P5 keyboard only', 'page', 'Show Phone number', (p.keyboard.press('Shift+Tab'), p.evaluate('document.activeElement.getAttribute("aria-label")'))[1])
    p.keyboard.press('Space')
    check('... Space shows the entry', 'P5 keyboard only', 'page', (False, 'Hide Phone number', 'true'), (masked(p, 'phone'), b.get_attribute('aria-label'), b.get_attribute('aria-pressed')))
    r = b.bounding_box()
    check('Show is at least 24 by 24 px (WCAG 2.2, 2.5.8)', 'P5 phone', 'page', (True, True), (r['width'] >= 24, r['height'] >= 24))


@case
def phone_screen(R):
    who = 'P5 phone, 375 px'
    p = R.open(pair(), viewport={'width': 375, 'height': 667}, has_touch=True, is_mobile=True, device_scale_factor=2)
    typein(p, 'phone', '677123456')
    w = p.evaluate('[document.documentElement.scrollWidth, innerWidth]')
    check('no sideways scroll while the first entry is hidden', who, 'page', True, w[0] <= w[1])
    typein(p, 'phone2', '1')
    inside = p.evaluate("()=>{const m=document.getElementById('uvalidate-msg-phone2-v').getBoundingClientRect(), b=document.getElementsByName('phone2')[0].getBoundingClientRect(); return [m.right<=innerWidth, Math.round(m.top-b.bottom)<40]}")
    check('the line is on the screen and right under the box', who, 'page', [True, True], inside)


@case
def restore_after_back(R):
    """Back and forward, or a reload: the browser puts typed text back into a form. Nothing typed may be lost."""
    for what, dd in (('a form with the tag', pair()), ('the same form without it', pair('@UVREQUIRED'))):
        p = R.open(dd)
        typein(p, 'before', 'Ada')
        typein(p, 'phone', '677123456')
        typein(p, 'phone2', '677123456')
        p.goto('http://localhost/redcap/other')
        p.go_back()
        p.wait_for_timeout(200)
        got = (val(p, 'before'), val(p, 'phone'), val(p, 'phone2'))
        check(f'{what}: after leaving the page and going back, what was typed is there', CL, 'page', ('Ada', '677123456', '677123456'), got)


@case
def live_region(R):
    p = R.open(pair())
    p.evaluate("""()=>{window.__said=[];new MutationObserver(ms=>{for(const m of ms){const r=m.target.closest?m.target.closest('[aria-live]'):null; if(r) window.__said.push(r.textContent.trim())}}).observe(document.body,{childList:true,subtree:true,characterData:true})}""")
    typein(p, 'phone', '677123456')
    typein(p, 'phone2', '677123456')
    said = p.evaluate('__said.filter(Boolean)')
    check('a screen reader hears the request and then the tick, each once', 'P5 clerk with a screen reader', 'page', [HINT, MATCH], said)
    p.evaluate('window.__said=[]')
    typein(p, 'after', 'x')
    check('... and nothing again when another field changes', 'P5 clerk with a screen reader', 'page', [], p.evaluate('__said.filter(Boolean)'))


@case
def look_at_the_source(R):
    """The person looks at the source in another window in the middle of an entry: the browser blurs the box, the person has not left it."""
    for how in ('second', 'first'):
        p = R.open(pair())
        if how == 'second':
            typein(p, 'phone', '677123456')
            for part in ('677', '677123', '67712345'):
                typein(p, 'phone2', part, leave=False)
                p.evaluate("document.activeElement.dispatchEvent(new FocusEvent('blur'))")   # window blur: activeElement stays
                p.wait_for_timeout(10)
            check('half a second entry, the window left to look at the source: no verdict yet', CL, 'page', HINT, line(p, 'phone2'))
        else:
            typein(p, 'phone', '6771', leave=False)
            p.evaluate("document.activeElement.dispatchEvent(new FocusEvent('blur'))")
            p.wait_for_timeout(10)
            check('half a first entry, the window left to look at the source: the box still shows what was typed', CL, 'page', False, masked(p, 'phone'))


@case
def alert_names_a_field_once(R):
    p = R.open(pair('@UVCONFIRM=[phone] @UVREQUIRED={"blockSave":"hard"}'))
    typein(p, 'phone', '677123456')
    check('@UVREQUIRED beside the tag: the alert names the field once', CL, 'save', HELD, save(p))


@case
def emptied(R):
    p = R.open(pair(values={'phone': '677123456', 'phone2': '677123456'}))
    typein(p, 'phone', '')
    ln = line(p, 'phone2')
    check('a confirmed first entry emptied: the line also says the second can be emptied', CL, 'page', True, 'empty' in ln or 'clear' in ln)
    typein(p, 'phone2', '')
    check('... both emptied: nothing said, saves', CL, 'page', ('', 'saved'), (line(p, 'phone2'), save(p)))


@case
def plain_text_copies(R):
    """Where REDCap pipes the first entry as plain text (no span): the placeholder of another box, the choice of a dropdown."""
    sp = pair(values={'phone': '677123456'}, dd={'note3': {'label': 'Remarks', 'ann': "@PLACEHOLDER='[phone]'"}})
    p = R.open(sp)
    rules = [r for r in p.cfg['rules'] if r['type'] == 'confirm']
    check('another field whose @PLACEHOLDER pipes the first entry is known to the page, to be hidden with it', CL, 'page', True, 'note3' in rules[0].get('confirmEcho', []))


@case
def old_browser(R):
    """A browser without -webkit-text-security: transparent text under a row of dots laid over the page."""
    import rights_confirm_rig as rig
    sp = pair(dd={'zz': {'label': 'Last'}})
    cfg = rig.config(sp)['cfg']
    body = rig.page_html(sp, cfg).replace('<script src="/engine.js">', '<script>CSS.supports=function(){return false}</script><script src="/engine.js">')
    p = R.open(sp, cfg=cfg, html_text=body)
    typein(p, 'phone', '677123456')
    off = "()=>{const a=document.getElementsByName('phone')[0].getBoundingClientRect(), d=document.querySelector('[data-uv-confirm-dots]').getBoundingClientRect(); return Math.round(Math.abs(a.top-d.top))}"
    check('no text security: the dots lie on the box', 'P5 old browser', 'page', 0, p.evaluate(off))
    p.evaluate("()=>{const d=document.createElement('div'); d.style.height='60px'; d.textContent='A line another rule shows'; document.getElementsByName('before')[0].parentNode.appendChild(d)}")
    p.wait_for_timeout(50)
    check('... and stay on it when a line appears above', 'P5 old browser', 'page', 0, p.evaluate(off))


@case
def embedded(R):
    import rights_confirm_rig as rig
    sp = pair()
    cfg = rig.config(sp)['cfg']
    body = rig.page_html(sp, cfg)
    js = """<script>(function(){var t=document.createElement('tr');t.id='emb-tr';t.innerHTML='<td colspan=2><span class="rc-field-embed" id=e1></span><span class="rc-field-embed" id=e2></span></td>';
      var tb=document.querySelector('#questiontable tbody'); tb.insertBefore(t,tb.firstChild);
      ['phone','phone2'].forEach(function(f,i){var b=document.getElementsByName(f)[0];document.getElementById('e'+(i+1)).appendChild(b);document.getElementById(f+'-tr').style.display='none';});})()</script>"""
    p = R.open(sp, cfg=cfg, html_text=body.replace('<script>doBranching();</script>', js + '<script>doBranching();</script>'))
    typein(p, 'phone', '677123456')
    check('both boxes embedded in another field: hidden, asked again, held', CL, 'page', (True, HINT, HELD), (masked(p, 'phone'), line(p, 'phone2'), save(p)))


@case
def script_text(R):
    sp = pair('@UVCONFIRM={"of":"[phone]","message":"<img src=x onerror=window.__xss=1>"}', first={'label': 'Phone <img src=x onerror=window.__xss=2> number'})
    p = R.open(sp)
    typein(p, 'phone', '<img src=x onerror=window.__xss=3>')
    typein(p, 'phone2', '<svg onload=window.__xss=4>')
    p.wait_for_timeout(100)
    check('script in the label, the message and the values does not run', CL, 'page', None, p.evaluate('window.__xss||null'))


@case
def browser_autofill_shape(R):
    """What Chrome's autofill does to a box: it writes the value and fires input and change; no beforeinput can be refused."""
    p = R.open(pair())
    for f in ('phone', 'phone2'):
        p.evaluate("f=>{const b=document.getElementsByName(f)[0]; b.value='677123456'; b.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertReplacementText'})); b.dispatchEvent(new Event('change',{bubbles:true}));}", f)
    p.wait_for_timeout(50)
    check('both boxes filled by the browser from one pick: not confirmed', CL, 'save', HELD, save(p))


@case
def copy_refused_in_silence(R):
    p = R.open(pair())
    typein(p, 'phone', '677123456')
    clip(p, 'old clipboard')
    box(p, 'phone').click(click_count=3)
    p.keyboard.press('Control+C')
    p.wait_for_timeout(60)
    check('copy out of an unconfirmed entry is refused', CL, 'page', 'old clipboard', p.evaluate('navigator.clipboard.readText()'))
    check('... and the page says that copy is off', CL, 'page', True, 'cop' in (line(p, 'phone2') + line(p, 'phone')).lower())


@case
def three_tags_one_first(R):
    """One first entry asked for again by two fields: refused as a configuration error, and said on both."""
    sp = pair(dd={'phone3': {'label': 'Phone number, third time', 'ann': '@UVCONFIRM=[phone]'}})
    p = R.open(sp)
    text = p.evaluate("document.body.innerText")
    check('two fields confirm one first entry: the page names the error on each', CL, 'page', 2, text.count('keep one @UVCONFIRM for each first entry'))


@case
def ime_and_voice(R):
    """Text put in by a phone keyboard, an input method or dictation counts as typed (insertText, insertCompositionText)."""
    p = R.open(pair())
    typein(p, 'phone', 'Ngo Bell')
    box(p, 'phone2').click()
    p.keyboard.insert_text('Ngo Bell')
    p.keyboard.press('Tab')
    p.wait_for_timeout(40)
    check('text a phone keyboard or dictation puts in is let through', CL, 'page', ('Ngo Bell', MATCH), (val(p, 'phone2'), line(p, 'phone2')))


@case
def two_tabs(R):
    sp = pair()
    p, q = R.open(sp), R.open(sp)
    typein(p, 'phone', '677123456')
    typein(q, 'phone', '699000111')
    typein(q, 'phone2', '699000111')
    check('a second tab of the same record: its own pair only', CL, 'page', (HELD, 'saved'), (save(p), save(q)))


def main():
    with sync_playwright() as pw:
        R = Rig(pw)
        for fn in CASES:
            if ONLY and ONLY not in fn.__name__:
                continue
            try:
                fn(R)
            except Exception as e:  # a broken test is said, not hidden
                FAILS.append(fn.__name__)
                print(f'ERROR in {fn.__name__}: {type(e).__name__}: {str(e)[:600]}')
        finish()


def finish():
    if '--csv' in sys.argv:
        with open(sys.argv[sys.argv.index('--csv') + 1], 'w', newline='', encoding='utf-8') as h:
            csv.writer(h).writerows(ROWS)
    print(f'rights_confirm_browser: {len(ROWS)} checks, {len(FAILS)} failure(s)')
    sys.stdout.flush()
    os._exit(1 if FAILS else 0)   # closing the browser hangs on this Playwright with Python 3.14


if __name__ == '__main__':
    sys.stdout.reconfigure(encoding='utf-8')
    main()
