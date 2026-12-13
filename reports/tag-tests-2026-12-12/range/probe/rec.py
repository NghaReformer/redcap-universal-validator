"""One row per check; a run replaces the rows it wrote before (key: the script's name).
matrix.csv holds the results on 2.6.2, matrix_after_fix.csv (the default) those with the fixes of fix/range-findings."""
import csv, os, json
OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', os.environ.get('MATRIX') or 'matrix_after_fix.csv')
COLS = ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence']
rows = []
def M(case, person, surface, expected, actual, ok, evidence):
    rows.append([case, person, surface, str(expected)[:300], str(actual)[:400], ok if isinstance(ok, str) else ('pass' if ok else 'fail'), evidence])
    return ok
def flush(script):
    old = []
    if os.path.exists(OUT):
        with open(OUT, encoding='utf-8', newline='') as f: old = [r for r in csv.reader(f)][1:]
    old = [r for r in old if not r[6].startswith(script)]
    with open(OUT, 'w', encoding='utf-8', newline='') as f:
        w = csv.writer(f); w.writerow(COLS); w.writerows(old); w.writerows([r[:6] + [script + ': ' + r[6] if not r[6].startswith(script) else r[6]] for r in rows])
    bad = [r for r in rows if r[5] == 'fail']
    print(script, len(rows), 'rows', len(bad), 'fail')
    for r in bad: print('  FAIL', r[0], '|', r[1], '|', r[2], '| exp', r[3], '| got', r[4])
