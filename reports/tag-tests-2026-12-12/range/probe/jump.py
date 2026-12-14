"""Type a value, then press Save without leaving the field first: does the press arrive?"""
from lib import *
from web import *
from rec import M, flush
ann = {'range': '@UVRANGE={"soft":[12,17],"hard":[3,25]}', 'ok range': '@UVRANGE={"soft":[12,17],"hard":[3,25]}', 'redcap only': ''}
import sys
row = {'record_id': '1', 'hb': ''}
with Web() as w:
    for nm, v in (('range', '30'), ('range', '11'), ('ok range', '14'), ('redcap only', '30')):
        d = {'record_id': F('enrol'), 'hb': F('visit', ann[nm], 'number', label='Haemoglobin')}
        o = run({'a': dict(dict=d, data={'1': {'351': row}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'page'}])}, 'jump')
        h = o['a'][0]['html']
        for ms in (0, 80):
            if nm == 'redcap only': b = doc(d, row, h + '<script>window.INSPIREUniversalValidator={}</script>')
            else: b = doc(d, row, h)
            pg = w.open(b); pg.answer = True
            e = pg.locator('input[name=hb]'); e.click(); pg.keyboard.type(v)
            q = pg.locator('#submit-btn-saverecord').bounding_box(); x, y = q['x'] + q['width'] / 2, q['y'] + q['height'] / 2
            pg.mouse.move(x, y); pg.mouse.down(); pg.wait_for_timeout(ms); pg.mouse.up(); pg.wait_for_timeout(300)
            q2 = pg.locator('#submit-btn-saverecord').bounding_box()
            n = pg.evaluate('saved.length') + len(pg.dialogs)
            M(f'press Save right after typing {v} ({nm}, button held {ms} ms)', 'P1-P20', 'page', 'saved or asked', f'{n} saves or questions, button moved {round(q2["y"] - q["y"], 1)} px', n > 0, 'hb')
            print(nm, v, ms, 'ms | button moved', round(q2['y'] - q['y'], 1), 'px | saves', pg.evaluate('saved.length'), '| dialogs', pg.dialogs)
    flush('jump.py')
