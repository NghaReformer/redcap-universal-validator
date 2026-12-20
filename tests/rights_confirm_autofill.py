"""rights_confirm_autofill.py - does one pick from Chrome's saved profile fill both
entries of an @UVCONFIRM pair? Full Chromium, its own autofill (DevTools Autofill.trigger).

  python -u tests/rights_confirm_autofill.py [--csv FILE]
"""
import csv
import os
import sys

from playwright.sync_api import sync_playwright

from rights_confirm_rig import Rig, line, save, val

PROFILE = {'NAME_FULL': 'Ada Love', 'ADDRESS_HOME_STREET_ADDRESS': '1 Main St', 'ADDRESS_HOME_CITY': 'Boston', 'ADDRESS_HOME_ZIP': '02101',
           'ADDRESS_HOME_STATE': 'MA', 'ADDRESS_HOME_COUNTRY': 'US', 'EMAIL_ADDRESS': 'a@example.org', 'PHONE_HOME_WHOLE_NUMBER': '+12025550143'}
DD = {'nm': {'label': 'Name'}, 'email': {'label': 'Email'}, 'email2': {'label': 'Email again', 'ann': '@UVCONFIRM=[email]'},
      'phone': {'label': 'Phone number'}, 'phone2': {'label': 'Phone number again', 'ann': '@UVCONFIRM=[phone]'},
      'street': {'label': 'Street address'}, 'city': {'label': 'City'}, 'zip': {'label': 'Postal code'}}
ROWS = []


def main():
    with sync_playwright() as pw:
        R = Rig(pw, channel='chromium')
        print('Chromium', R.browser.version)
        for context, person in (('form', 'P5 clerk'), ('survey', 'P16 respondent')):
            for start in ('nm', 'email', 'email2'):
                p = R.open({'form': 't_main', 'dd': DD, 'values': {}, 'context': context})
                cdp = p.context.new_cdp_session(p)
                cdp.send('DOM.enable')
                cdp.send('Autofill.enable')
                root = cdp.send('DOM.getDocument', {'depth': -1})['root']['nodeId']
                node = cdp.send('DOM.querySelector', {'nodeId': root, 'selector': f'input[name={start}]'})['nodeId']
                back = cdp.send('DOM.describeNode', {'nodeId': node})['node']['backendNodeId']
                p.evaluate('f=>document.getElementsByName(f)[0].focus()', start)
                p.wait_for_timeout(400)
                cdp.send('Autofill.trigger', {'fieldId': back, 'address': {'fields': [{'name': k, 'value': v} for k, v in PROFILE.items()]}})
                p.wait_for_timeout(1200)
                off = p.evaluate("['email','email2'].map(f=>document.getElementsByName(f)[0].getAttribute('autocomplete')).join()")
                both = val(p, 'email') != '' and val(p, 'email') == val(p, 'email2')
                actual = (both, line(p, 'email2'), save(p).split('\n')[0], 'phone pair: ' + val(p, 'phone') + ' / ' + val(p, 'phone2'), 'autocomplete ' + off)
                ROWS.append([f'one pick from the saved profile, started on "{start}": the e-mail pair is not confirmed untyped', person, 'survey' if context == 'survey' else 'page',
                             'not both filled', str(actual), 'fail' if both else 'pass', 'tests/rights_confirm_autofill.py'])
                print('FAIL' if both else 'ok  ', context, start, actual, flush=True)
        if '--csv' in sys.argv:
            with open(sys.argv[sys.argv.index('--csv') + 1], 'w', newline='', encoding='utf-8') as h:
                csv.writer(h).writerows(ROWS)
        sys.stdout.flush()
        os._exit(1 if any(r[5] == 'fail' for r in ROWS) else 0)


if __name__ == '__main__':
    sys.stdout.reconfigure(encoding='utf-8')
    main()
