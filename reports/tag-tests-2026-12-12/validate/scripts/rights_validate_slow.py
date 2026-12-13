"""Looks for an ID pattern the module accepts that takes long on some value of at most 512 characters.
  python tests/rights_validate_slow.py [patterns] [seed]
PHP says which random patterns pass the module's own gate; Node then times each on hostile values."""
import json, os, random, subprocess, sys, tempfile
T = os.path.dirname(os.path.abspath(__file__)); N = int(sys.argv[1]) if len(sys.argv) > 1 else 20000; R = random.Random(int(sys.argv[2]) if len(sys.argv) > 2 else 1)
C = ["A", "B", "1", "-", "[A-Z]", "[0-9]", "[A-Z0-9]", "[A-Z0-9-]", "[^X]", ".", "\\d", "\\w", "\\S", "[A-F0-9]", "[AB]", "\\W", "\\D"]
Q = ["", "", "?", "*", "+", "{0,3}", "{1,4}", "{2,8}", "{1,20}", "{0,40}", "{3,}", "{5}", "??", "*?", "+?", "{1,64}", "{0,100}"]
def seq(d):
    o = ""
    for _ in range(R.randint(1, 5)):
        k = R.random()
        if k < .62 or d > 2: o += R.choice(C) + R.choice(Q)
        elif k < .9: o += "(?:" + "|".join(seq(d + 1) for _ in range(R.choice([1, 1, 2, 3]))) + ")" + R.choice(["", "", "?", "{1,3}", "{2,5}", "{0,12}", "*", "+", "{2}", "{10}"])
        else: o += R.choice(["(?=", "(?!", "(?<=", "(?<!"]) + seq(d + 1) + ")"
    return o
pats = list({seq(0) for _ in range(N)})
php = r"""require '%s/rights_validate_host.php'; $o = []; foreach (json_decode(stream_get_contents(STDIN), true) as $p) { $w = null; if (INSPIRE\UniversalValidator\CheckCharacter::gatePattern($p, $w) !== null) $o[] = $p; } echo json_encode($o);""" % T.replace("\\", "/")
ok = json.loads(subprocess.run(["php", "-r", php], input=json.dumps(pats), capture_output=True, text=True).stdout)
js = r"""const ps = JSON.parse(require('fs').readFileSync(0, 'utf8')); const out = [];
const bases = ['A', 'B', '1', '-', 'A1', 'AB', 'A-', '1-', 'AB1', 'X', 'A1-', '11A'];
const vm = require('vm'); let worst = []; const ctx = vm.createContext({}), run = new vm.Script('re.test(v)'), t0 = Date.now(); let done = 0;
for (const p of ps) { if (Date.now() - t0 > 400000) break; done++; let re; try { re = new RegExp('^(?:' + p.replace(/^\^/, '').replace(/\$$/, '') + ')$'); } catch (e) { out.push(['refused by the browser', p, String(e)]); continue; }
  let top = 0, at = '';
  for (const b of bases) for (const len of [24, 60, 130, 511]) { if (top > 1500) break; const v = b.repeat(Math.ceil(len / b.length)).slice(0, len) + '!';
    ctx.re = re; ctx.v = v; const t = process.hrtime.bigint(); let ms; try { re.test(v.slice(0, 12)); run.runInContext(ctx, { timeout: 3000 }); ms = Number(process.hrtime.bigint() - t) / 1e6; } catch (e) { ms = 3000; }
    if (ms > top) { top = ms; at = b + ' x ' + len; } if (ms > 400) break; }
  worst.push([top, p, at]); }
worst.sort((a, b) => b[0] - a[0]); console.log(JSON.stringify({ n: ps.length, done, out: out.slice(0, 10), worst: worst.slice(0, 25) }));"""
f = tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8"); f.write(js); f.close()
r = subprocess.run(["node", f.name], input=json.dumps(ok), capture_output=True, text=True, encoding="utf-8"); os.unlink(f.name)
d = json.loads(r.stdout) if r.stdout else print(r.stderr[:2000])
print(f"{len(pats)} patterns, the module accepts {d['n']}, {d['done']} timed")
for x in d["out"]: print("BROWSER REFUSES", x)
for ms, p, at in d["worst"]: print(f"{ms:9.1f} ms  {p}   on {at}")
