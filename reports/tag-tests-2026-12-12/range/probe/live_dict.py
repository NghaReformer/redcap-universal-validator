"""The dictionary for the live project (pid 174), made-up fields only. Writes live_range.csv."""
import csv, json, os
H = ['Variable / Field Name','Form Name','Section Header','Field Type','Field Label','Choices, Calculations, OR Slider Labels','Field Note','Text Validation Type OR Show Slider Number','Text Validation Min','Text Validation Max','Identifier?','Branching Logic (Show field only if...)','Required Field?','Custom Alignment','Question Number (surveys only)','Matrix Group Name','Matrix Ranking?','Field Annotation']
G = {"reference": "who-wfa", "sex": "[sex]", "male": "1", "female": "2", "age": {"dob": "[dob]", "at": "[visit_date]"}, "soft": [-2, 2], "hard": [-5, 5], "return": {"z": "[wz]", "lower": "[wlo]", "upper": "[whi]", "range": "[wrng]", "percentile": "[wpct]"}, "show": {"chart": {"bands": True}, "table": True}}
S = json.loads(json.dumps(G).replace('[sex]', '[s_sex]').replace('[dob]', '[s_dob]').replace('[visit_date]', '[s_date]').replace('[wz]', '[s_z]').replace('[wlo]', '[s_lo]').replace('[whi]', '[s_hi]').replace('[wrng]', '[s_rng]').replace('[wpct]', '[s_pct]'))
r = lambda d: '@UVRANGE=' + json.dumps(d, separators=(',', ':'))
F = [('record_id', 't_main', 'text', 'Record ID', '', '', ''), ('dob', 't_main', 'text', 'Date of birth (made up)', '', 'date_ymd', ''), ('sex', 't_main', 'radio', 'Sex', '1, Male | 2, Female', '', ''),
 ('hb1', 't_main', 'text', 'Haemoglobin at enrolment', '', 'number', '@UVRANGE={"soft":[13.5,17.5],"when":"[sex]=\'1\'"}'),
 ('edate', 't_main', 'text', 'Date of the planned visit', '', 'date_ymd', ''),
 ('visit_date', 't_other', 'text', 'Visit date', '', 'date_ymd', ''), ('weight', 't_other', 'text', 'Weight (kg)', '', 'number_1dp', r(G))] + [(f, 't_other', 'text', l, '', '', '@READONLY') for f, l in (('wz', 'Weight-for-age z-score'), ('wlo', 'Usual weight, from'), ('whi', 'Usual weight, to'), ('wrng', 'Usual weight'), ('wpct', 'Percentile'))] + [
 ('hb2', 't_other', 'text', 'Haemoglobin at the visit', '', 'number', '@UVRANGE={"soft":[13.5,17.5],"when":"[sex]=\'1\'"}'),
 ('w2', 't_other', 'text', 'Weight at the planned visit', '', 'number_1dp', r({**{k: v for k, v in G.items() if k not in ('show', 'return')}, 'age': {'dob': '[dob]', 'at': '[edate]'}, 'return': {'lower': '[lo2]', 'upper': '[hi2]'}})), ('lo2', 't_other', 'text', 'Planned visit, from', '', '', '@READONLY'), ('hi2', 't_other', 'text', 'Planned visit, to', '', '', '@READONLY'),
 ('sbp', 't_other', 'text', 'Systolic pressure', '', 'integer', r({"soft": [90, 140], "hard": [40, 250], "unit": "mmHg"})),
 ('s_dob', 't_secret', 'text', 'Date of birth (made up)', '', 'date_dmy', ''), ('s_sex', 't_secret', 'radio', 'Sex', '1, Male | 2, Female', '', ''), ('s_date', 't_secret', 'text', 'Visit date', '', 'date_dmy', ''), ('s_weight', 't_secret', 'text', 'Weight (kg)', '', 'number_1dp', r(S))] + [(f, 't_secret', 'text', l, '', '', '@READONLY') for f, l in (('s_z', 'Z-score'), ('s_lo', 'From'), ('s_hi', 'To'), ('s_rng', 'Usual weight'), ('s_pct', 'Percentile'))] + [
 ('s_temp', 't_secret', 'text', 'Temperature', '', 'number_1dp_comma_decimal', r({"soft": [36, 37.5], "softBlock": "off", "hard": [30, 43], "hardBlock": "confirm", "unit": "°C"})),
 ('s_sbp', 't_secret', 'text', 'Systolic pressure', '', 'integer', r({"soft": [90, 140], "hard": [40, 250], "unit": "mmHg"})), ('s_len', 't_secret', 'slider', 'Pain', 'none | some | worst', 'number', r({"soft": [0, 70]})), ('s_calc', 't_secret', 'calc', 'Twice the pressure', '[s_sbp]*2', '', r({"hard": [80, 500]})), ('s_note', 't_secret', 'notes', 'Remarks', '', '', '')]
out = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'live_range.csv')
with open(out, 'w', encoding='utf-8', newline='') as f:
    w = csv.writer(f); w.writerow(H)
    for n, form, ty, lab, ch, val, ann in F: w.writerow([n, form, '', ty, lab, ch, '', val, '', '', '', '', '', '', '', '', '', ann])
print(out, len(F))
