"""Messages and chart labels in a second language, on the page (DOM stub with a stub of Multi-Language Management)."""
from lib import *
from rec import M, flush
import subprocess
FR = "Vérifiez <b>l'hémoglobine</b> & l'unité"
d = base('visit', tag(message={'en': 'Check the weight', 'fr': 'Vérifiez le poids'}, show={'chart': {'labels': {'title': {'en': 'Weight for age', 'fr': "Poids pour l'âge"}}}, 'table': {'labels': {'z': {'en': 'z-score', 'fr': 'score z'}}}}))
d['hb'] = F('visit', '@UVRANGE=' + json.dumps({'soft': [12, 17], 'hard': [3, 25], 'message': {'en': 'Check haemoglobin', 'fr': FR}}, ensure_ascii=False), 'number')
d['plain'] = F('visit', '@UVRANGE={"soft":[12,17],"message":"Only one text"}', 'number')
o = run({'a': dict(dict=d, data={'1': {'351': {'record_id': '1', 'sex': '1', 'dob': '2025-01-10', 'visit_date': '2026-01-10'}}}, user='clerk', rights={'forms': {'visit': '130', 'enrol': '130'}}, do=[{'op': 'page'}, {'op': 'survey'}])}, 'langs')['a']
JS = '''const {open}=require(%r);const out={};const html=%s;
for(const L of [null,'en','fr','FR','fr-CM','fr_CA','de','','toString']){ const p=open({html:html[0],fields:['sex:1','dob:10-01-2025','visit_date:2026-01-10','weight:','hb:','plain:'].map(x=>({name:x.split(':')[0],value:x.split(':')[1]}))});
 if(L!==null) window.REDCap={MultiLanguage:{getCurrentLanguage:()=>L}};
 p.set('hb','11');p.set('plain','11');p.set('weight','6.6');const raw=p.ids.get('uvalidate-msg-hb-n').innerHTML;
 out[String(L)]=[p.note('hb'),p.note('plain'),p.note('weight'),raw.includes('<b>')];}
console.log(JSON.stringify(out))''' % (os.path.join(TESTS, 'support', 'rights_range_page.cjs').replace('\\', '/'), json.dumps([o[0]['html'], o[1]['html']]))
f = os.path.join(TMP, 'langs.cjs'); open(f, 'w', encoding='utf-8').write(JS); p = subprocess.run(['node', f], capture_output=True, text=True, encoding='utf-8'); print(p.stderr[-500:]); r = json.loads(p.stdout.strip().splitlines()[-1])
for L, (hb, pl, w, raw) in r.items():
    fr = L.lower().startswith('fr'); M(f'language on screen: {L or "empty"}', 'P1-P20', 'page', 'French text' if fr else 'default text', [hb[:90], pl[:60], w[:90]], ("Vérifiez" in hb and 'Vérifiez le poids' in w if fr else 'Check haemoglobin' in hb and 'Check the weight' in w) and 'Only one text' in pl and not raw, 'text of the tag is shown as text, never as HTML')
print(json.dumps(r, ensure_ascii=False)[:900])
flush('langs.py')
