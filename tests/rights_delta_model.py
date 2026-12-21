"""rights_delta_model.py: which earlier value @UVDELTA compares with, and what it says.

An independent model written from docs/action_tag_validation_examples.md, not from the code.
It makes random projects (arms, events out of id order, repeating forms and events, gaps,
deleted instances, missing data codes, instances added out of order), then compares what the
module does on three surfaces: the page (its configuration run by js/engine.js), the save
audit, and the scan.

  python tests/rights_delta_model.py make  <n> <seed> <folder>
  php    tests/rights_delta_driver.php <folder>/scenarios.json <folder>/answers.json
  node   tests/rights_delta_driver.cjs <folder>/scenarios.json <folder>/answers.json <folder>/page.json
  python tests/rights_delta_model.py judge <folder>
"""
import json, os, random, re, sys
from collections import Counter, defaultdict
from fractions import Fraction

NUM = re.compile(r'^[+-]?(\d+(\.\d*)?|\.\d+)$', re.A)
CODES = {'-99', 'NAVU'}


def read(s, comma):
    v = s.strip(' \t\r\n')
    if v == '': return ''
    if comma and v.count(',') == 1 and '.' not in v: v = v.replace(',', '.')
    return Fraction(v) if NUM.match(v) else None


def is_comma(val): return val.endswith('comma_decimal')


class Project:
    def __init__(self, s):
        self.s = s
        self.order = [e['id'] for e in s['events']]
        self.ev = {e['id']: e for e in s['events']}
        self.val = defaultdict(dict)
        for r in s['rows']:
            self.val[(r['event'], r['form'], r['instance'])].update(r['values'])
        self.codes = CODES if s['codes'] else set()

    def bucket(self, event, form):
        rep = self.ev[event]['repeats']
        if rep == 'WHOLE': return ''
        return form if rep and form in rep else None

    def get(self, event, form, field, instance):
        b = self.bucket(event, form)
        return self.val.get((event, b, 1 if b is None else instance), {}).get(field, '')

    def held(self, v): return v.strip() != '' and v.strip() not in self.codes

    def insts(self, event, form):
        b = self.bucket(event, form)
        # an instance of a repeating event where this form was never entered is not one of this form
        return sorted(i for (e, f, i), row in self.val.items() if e == event and f == b and (b != '' or form + '_complete' in row))

    def earlier_events(self, event, form):
        arm = self.ev[event]['arm']
        out = []
        for e in self.order:
            if e == event: break
            if self.ev[e]['arm'] == arm and form in self.ev[e]['forms']: out.append(e)
        return out[::-1]

    def compared_with(self, h):
        """(value, where) the document says this entry is compared with; '' when nothing."""
        vs, e, i = self.s['vs'], h['event'], h['instance']
        field = 'w'
        if vs == '[b0]': return h.get('b0', self.get(e, 'vf', 'b0', i)), None
        if vs == '[e0]': return self.get(e, 'en', 'e0', 1), None
        if vs == 'previous-event':
            slots = self.earlier_events(e, 'vf')
            if self.s['previous'] == 'adjacent': slots = slots[:1]
            for k, o in enumerate(slots):
                v = self.get(o, 'vf', field, 1)
                if self.held(v): return v, (self.ev[o]['name'] if k else None)
            return '', None
        if vs == 'first-event':
            evs = [o for o in self.order if self.ev[o]['arm'] == self.ev[e]['arm'] and 'vf' in self.ev[o]['forms']]
            return ('' if evs[0] == e else self.get(evs[0], 'vf', field, 1)), None
        if vs == 'previous-instance':
            if self.s['previous'] == 'adjacent': return (self.get(e, 'vf', field, i - 1) if i > 1 else ''), None
            for o in [x for x in self.insts(e, 'vf') if x < i][::-1]:
                v = self.get(e, 'vf', field, o)
                if self.held(v): return v, (None if o == i - 1 else 'instance %d' % o)
            return '', None
        if vs == 'first-instance':
            have = self.insts(e, 'vf')
            if not have or have[0] >= i: return '', None
            return self.get(e, 'vf', field, have[0]), None
        m = re.match(r'^\[(\w+)\]\[w\]$', vs)
        if m:
            o = [x for x in self.order if self.ev[x]['name'] == m.group(1)][0]
            return ('' if o == e else self.get(o, 'vf', field, 1)), None
        if vs == '[previous-event-name][w][last-instance]':
            for k, o in enumerate(self.earlier_events(e, 'vf')):
                ins = self.insts(o, 'vf')
                v = self.get(o, 'vf', field, ins[-1]) if ins else ''
                if self.held(v): return v, (self.ev[o]['name'] if k else None)
            return '', None
        raise SystemExit('no model for ' + vs)

    def judge(self, h, typed):
        s = self.s
        comma = is_comma(s['wval'])
        vsval = {'[b0]': s['bval'], '[e0]': s['e0val']}.get(s['vs'], s['wval'])
        early, where = self.compared_with(h)
        r = {'early': early, 'where': where, 'verdict': 'ok'}
        if not self.held(typed): r['verdict'] = 'none'; return r
        v = read(typed, comma)
        if v is None:
            r['verdict'] = 'not-a-number' if s['wval'] == '' and s['wtype'] == 'text' else 'none'
            return r
        if not self.held(early): r['verdict'] = 'none'; return r
        e = read(early, is_comma(vsval))
        if e is None: r['verdict'] = 'unreadable'; return r
        ch = v - e
        way = 'up' if ch > 0 else 'down'
        mx = Fraction(s['max']) if s['max'] is not None else None
        pc = Fraction(s['maxPct']) if s['maxPct'] is not None else None
        broken = (mx is not None and abs(ch) > mx) or (pc is not None and e != 0 and abs(ch) * 100 > pc * abs(e))
        if ch != 0 and broken and s['direction'] in ('both', way):
            r.update(verdict=way, size=ch, pct=(None if e == 0 else abs(ch) * 100 / abs(e)), from_=e)
        return r


def value(rng, val, wild=.03):
    if rng.random() < .16: return ''
    if rng.random() < .06: return rng.choice(['-99', 'NAVU'])
    if val == '' and rng.random() < wild: return rng.choice(['abc', '70kg'])
    if val == 'integer': return str(rng.randint(60, 80))
    t = '%.1f' % rng.uniform(60, 80)
    if rng.random() < .05: t = rng.choice(['0', '0.0', '-3.5', '+70', '070'])
    return t.replace('.', ',') if is_comma(val) else t


def make(n, seed, folder):
    rng = random.Random(seed); out = []
    while len(out) < n:
        narms, nev = rng.choice([1, 1, 2, 3]), rng.randint(1, 7)
        ids = rng.sample(range(10, 99), nev)     # order of REDCap's list is not the order of the ids
        events = []
        for k, i in enumerate(ids):
            arm = 1 + k * narms // nev
            forms = ['en', 'vf'] if rng.random() < .8 else ['en']
            events.append({'id': i, 'name': 'v%d_arm_%d' % (k + 1, arm), 'arm': arm, 'forms': forms, 'repeats': None})
        holders = [e for e in events if 'vf' in e['forms']]
        if not holders: continue
        mode = rng.choice(['flat', 'flat', 'form', 'whole'])
        if mode == 'form':
            for e in holders: e['repeats'] = ['vf']
        if mode == 'whole':
            for e in holders: e['repeats'] = 'WHOLE'
        perarm = Counter(e['arm'] for e in holders)
        choices = ['[b0]']
        if mode != 'whole': choices += ['[e0]']
        if mode == 'flat' and max(perarm.values()) > 1: choices += ['previous-event'] * 4 + ['first-event'] * 2 + ['[%s][w]' % holders[0]['name']]
        if mode != 'flat': choices += ['previous-instance'] * 4 + ['first-instance'] * 2
        if mode != 'flat' and max(perarm.values()) > 1: choices += ['[previous-event-name][w][last-instance]'] * 2
        vs = rng.choice(choices)
        wtype = rng.choice(['text'] * 5 + ['slider', 'calc'])
        wval = {'slider': 'number', 'calc': ''}.get(wtype) if wtype != 'text' else rng.choice(['number', 'number_1dp', 'number_1dp_comma_decimal', 'integer', ''])
        s = {'events': events, 'vs': vs, 'wtype': wtype, 'wval': wval, 'bval': rng.choice(['number', 'number_1dp_comma_decimal', '']),
             'e0val': rng.choice(['number', 'number_1dp_comma_decimal']), 'codes': rng.choice(['', '-99, Missing\nNAVU, Not available']),
             'max': None, 'maxPct': None, 'direction': rng.choice(['both', 'both', 'up', 'down']), 'previous': 'nearest', 'rows': [], 'hosts': []}
        if rng.random() < .6: s['max'] = rng.choice(['0', '1', '2.5', '5'])
        if s['max'] is None or rng.random() < .4: s['maxPct'] = rng.choice(['1', '5', '7.5', '10'])
        if vs in ('previous-event', 'previous-instance') and rng.random() < .25: s['previous'] = 'adjacent'
        rule = {'vs': vs, 'blockSave': 'hard'}
        for k in ('max', 'maxPct'):
            if s[k] is not None: rule[k] = float(s[k]) if '.' in s[k] else int(s[k])
        if s['direction'] != 'both': rule['direction'] = s['direction']
        if s['previous'] != 'nearest': rule['previous'] = s['previous']
        s['tag'] = '@UVDELTA=' + json.dumps(rule)
        for e in events:
            if rng.random() < .85:
                s['rows'].append({'event': e['id'], 'form': '' if e['repeats'] == 'WHOLE' else None, 'instance': 1,
                                  'values': {'record_id': '7', 'e0': value(rng, s['e0val'], 0)}})
            if 'vf' not in e['forms']: continue
            if e['repeats']:
                made = rng.sample(range(1, 9), rng.randint(0, 5))     # out of order, with holes
                for i in made:
                    s['rows'].append({'event': e['id'], 'form': '' if e['repeats'] == 'WHOLE' else 'vf', 'instance': i,
                                      'values': {'record_id': '7', 'w': value(rng, wval), 'b0': value(rng, s['bval'], 0), 'vf_complete': '2'}})
            elif rng.random() < .8:
                s['rows'].append({'event': e['id'], 'form': None, 'instance': 1,
                                  'values': {'record_id': '7', 'w': value(rng, wval), 'b0': value(rng, s['bval'], 0), 'vf_complete': '2'}})
        if not s['rows']: continue
        P = Project(s)
        for e in holders:
            if e['repeats']:
                ins = [i for i in P.insts(e['id'], 'vf') if 'w' in P.val[(e['id'], P.bucket(e['id'], 'vf'), i)]]
                new = (max(P.insts(e['id'], 'vf') or [0])) + 1
                cand = [(i, True) for i in ins] + [(new, False)]
            else:
                cand = [(1, 'w' in P.val.get((e['id'], None, 1), {}))]
            for i, saved in cand: s['hosts'].append({'event': e['id'], 'instance': i, 'saved': saved})
        for h in s['hosts']:
            b = P.bucket(h['event'], 'vf')
            row = P.val.get((h['event'], b, h['instance']), {})
            h['typed'] = row.get('w', '') if h['saved'] and rng.random() < .6 else value(rng, wval)
            h['b0'] = row.get('b0', '')
        out.append(s)
    os.makedirs(folder, exist_ok=True)
    json.dump(out, open(os.path.join(folder, 'scenarios.json'), 'w'))
    print(len(out), 'scenarios,', sum(len(s['hosts']) for s in out), 'entries;', Counter(s['vs'].replace(s['vs'], s['vs'] if 'arm' not in s['vs'] else '[event][w]') for s in out))


def judge(folder):
    S = json.load(open(os.path.join(folder, 'scenarios.json')))
    A = json.load(open(os.path.join(folder, 'answers.json'), encoding='utf-8'))
    G = json.load(open(os.path.join(folder, 'page.json'), encoding='utf-8'))
    bad = defaultdict(list); n = Counter()
    for k, (s, a, g) in enumerate(zip(S, A, G)):
        P = Project(s)
        want = {}
        for h in s['hosts']:
            if not h['saved']: continue
            r = P.judge({'event': h['event'], 'instance': h['instance']}, P.get(h['event'], 'vf', 'w', h['instance']))
            if r['verdict'] in ('up', 'down', 'not-a-number'): want['%s|%s|w' % (h['event'], h['instance'])] = r
        for j, h in enumerate(s['hosts']):
            r = P.judge(h, h['typed']); p = g[j]; n['page'] += 1
            tell = lambda why: bad['page: ' + why].append((k, j, s['tag'], h, r, p))
            if p.get('config'): tell('configuration error ' + p['config'][:90]); continue
            red = p['note'].startswith('&#10007;')
            if red != (r['verdict'] in ('up', 'down', 'not-a-number')): tell('note shown %s, expected %s' % (red, r['verdict'])); continue
            if r['verdict'] == 'unreadable' and 'not a number this rule can read' not in p['note']: tell('no word about an unreadable earlier value')
            onpage = s['vs'] == '[b0]'
            if red and s['wtype'] != 'calc' and onpage != (p['save'] == 'held'): tell('save %s though the vs is %s' % (p['save'], s['vs']))
            if (not red or s['wtype'] == 'calc') and p['save'] != 'saved': tell('save ' + p['save'])
            if r['verdict'] in ('up', 'down'):
                cm = is_comma(s['wval']); t = p['note']
                m = re.search(r'This value (rose|fell) by (\S+)(?: \((more than |under )?([\d.,]+)%\))? from (\S+)', t)
                if not m: tell('message unreadable'); continue
                size = read(m.group(2), cm)
                if (m.group(1) == 'rose') != (r['verdict'] == 'up') or size != abs(r['size']): tell('message names another change')
                if read(m.group(5).rstrip('.'), True) != r['from_']: tell('message names another earlier value')
                if r['pct'] is None:
                    if m.group(4): tell('a percent of 0')
                elif not m.group(4): tell('percent missing')
                else:
                    one = Fraction(int(r['pct'] * 10 + Fraction(1, 2)), 10); said = read(m.group(4), True)
                    if m.group(3) is None and said != one: tell('percent %s, worked out %s' % (said, float(r['pct'])))
                if (r['where'] or '') and r['where'].replace('instance', 'in instance') not in t: tell('entry not named')
                if not r['where'] and 'nearest earlier' in t: tell('an entry named without need')
        for h, sv in zip(s['hosts'], a['saves']):
            if sv is None: continue
            n['save'] += 1; key = '%s|%s|w' % (h['event'], h['instance'])
            found = sv['found'] if isinstance(sv['found'], dict) else {}
            if (key in found) != (key in want): bad['save: own entry found %s, expected %s' % (key in found, key in want)].append((k, s['tag'], h, want.get(key), sv))
            for o, f in found.items():
                if o not in want: bad['save: a finding that is none'].append((k, s['tag'], o, f))
                elif f[0]['reason'] != want[o]['verdict'] or len(f) > 1 or (f[0].get('vs_found') or None) != want[o]['where'] and want[o]['verdict'] != 'not-a-number':
                    bad['save: finding differs'].append((k, s['tag'], o, f, want[o]))
            # every later entry that compares with the one saved is judged again
            for o, r in want.items():
                oe, oi, _ = o.split('|')
                if r['verdict'] == 'not-a-number' or o in found: continue
                s2 = P.get(h['event'], 'vf', 'w', h['instance'])
                b = P.bucket(h['event'], 'vf'); slot = P.val[(h['event'], b, 1 if b is None else h['instance'])]
                was = slot.get('w', ''); slot['w'] = '123.4' if not is_comma(s['wval']) else '123,4'
                then = P.compared_with({'event': int(oe), 'instance': int(oi)})[0]; slot['w'] = was
                if then != r['early'] and (oe, oi) != (str(h['event']), str(h['instance'])):
                    bad['save: an entry that reads the saved one is not judged again'].append((k, s['tag'], h, o, r))
        got = defaultdict(list); n['scan'] += 1
        for v in a['scan']: got['%s|%s|%s' % (v['event_id'], v['instance'], v['field'])].append(v['reason'])
        exp = {o: [r['verdict']] for o, r in want.items()}
        if dict(got) != exp: bad['scan: findings differ'].append((k, s['tag'], dict(got), exp))
    print('compared:', dict(n))
    for why, l in sorted(bad.items(), key=lambda x: -len(x[1])):
        print('\n%d x %s' % (len(l), why))
        for x in l[:2]: print('   ', json.dumps(x, default=str)[:900])
    print('\nno difference' if not bad else '\n%d kinds of difference' % len(bad))
    return 1 if bad else 0


if __name__ == '__main__':
    if sys.argv[1] == 'make': make(int(sys.argv[2]), int(sys.argv[3]), sys.argv[4])
    else: sys.exit(judge(sys.argv[2]))
