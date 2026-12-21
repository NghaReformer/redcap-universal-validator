# builds matrix.csv from the parts; run again whenever a part changes
import csv,os,sys
S=os.path.dirname(os.path.abspath(__file__)); OUT='D:/SCRIPTS_PATH/redcap-universal-validator/.claude/worktrees/test-tag-counter-0b2706/reports/tag-tests-2026-12-12/counter/matrix.csv'
head=['case','person','surface','expected','actual','result','evidence']
MAP={}
try:
    for l in open(S+'/names.txt',encoding='utf-8'):
        a,b=l.split(); MAP[a]=b
except FileNotFoundError: pass
rows=[]
for f in ['matrix_live.csv','matrix_php_1.csv','matrix_js.csv','matrix_db.csv','matrix_notrun.csv']:
    p=os.path.join(S,f)
    if not os.path.exists(p): continue
    with open(p,encoding='utf-8',newline='') as h:
        r=list(csv.reader(h))
        for x in r[1:]:
            if len(x)!=7: sys.exit(f'{f}: {x}')
            for a,b in MAP.items(): x[6]=x[6].replace('('+a+')','('+b+')')
            x=[c if len(c)<600 else c[:597]+'...' for c in x]
            rows.append(x)
with open(OUT,'w',encoding='utf-8',newline='') as h:
    w=csv.writer(h); w.writerow(head); w.writerows(rows)
from collections import Counter
print(len(rows),Counter(r[5] for r in rows)); have={r[1] for r in rows}
print('no row for',[f'P{i}' for i in range(1,21) if f'P{i}' not in have])
