// Evaluates oracle points with the page engine. argv: points.json out.json [engine file]
const fs = require("fs"), path = require("path");
const root = path.join(__dirname, "..", "..", "..", "..");
global.window = {};
global.document = { addEventListener() {}, getElementsByName() { return []; }, readyState: "complete", body: { addEventListener() {} } };
require(path.join(root, "js", process.argv[4] || "engine.js"));
const G = window.INSPIREUniversalValidator.growthLogic;
const idx = JSON.parse(fs.readFileSync(path.join(root, "data/references/index.json"), "utf8")).references;
const refs = {};
for (const id in idx) { const t = JSON.parse(fs.readFileSync(path.join(root, "data/references", idx[id].file), "utf8")); refs[id] = Object.assign({}, idx[id], { scale: t.scale, first: t.first, male: t.male, female: t.female }); }
const pts = JSON.parse(fs.readFileSync(process.argv[2], "utf8"));
const out = pts.map(([ref, sex, kind, ax, y, lo, hi, dec, extra]) => {
  const e = refs[ref], a = G.axis(e, { [kind]: ax });
  if (a.state !== "ok") return [a.state, a.why];
  const m = G.measure(y, false, null);
  if (m.state !== "ok") return [m.state];
  const r = ["ok", G.zScore(e, sex, a.x, m.y).z, G.percentile(e, sex, a.x, m.y, 1), G.percentile(e, sex, a.x, m.y, 3)];
  if (extra) {
    const o = G.outputs(e, sex, a.x, m.y, { lo: lo, hi: hi }, dec, false, null, null);
    r.push(o.lower, o.upper, o.range);
    [["valueAtZ", "-2"], ["valueAtZ", "3.5"], ["valueAtPercentile", "97"], ["valueAtPercentile", "0.1"]].forEach(q => r.push(G.output(e, sex, a.x, m.y, q[0], q[1], 2, null)));
  }
  return r;
});
fs.writeFileSync(process.argv[3], JSON.stringify(out));
console.log(out.length);
