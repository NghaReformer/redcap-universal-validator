/*
 * js/temporal_ocr_pipeline.js - OCR phase O0 spike (reports/ocr-scan-feasibility-2026-12-05.md,
 * section 11). TEMPORARY: never ships (tools/package_rules.json refuses every temporal_ file),
 * delete from the server after the spike.
 *
 * The feasibility study's reader, as one classic script for a Worker or a page:
 *   PP-OCRv5 mobile detection (DB post-processing without OpenCV) and English recognition on
 *   onnxruntime-web, the rule-constrained CTC reading of each text line, and the four-outcome
 *   policy: auto (no look-alike swap, check passes, no twin), confirm (a marked swap, written on a
 *   tap), choose (ties or a check-passing twin), refuse.
 * The check algorithms are the module's own (QRCheck from js/engine.js), passed to create().
 * Defines self.TemporalOCR = { create, parseDict, template, order }.
 */
(function (root) {
  'use strict';

  function parseDict(ymlText) {
    var out = [], on = false;
    var lines = String(ymlText).split(/\r?\n/);
    for (var i = 0; i < lines.length; i++) {
      var ln = lines[i];
      if (/^\s*character_dict:\s*$/.test(ln)) { on = true; continue; }
      if (!on) continue;
      var m = /^\s*-\s(.*)$/.exec(ln);
      if (!m) { if (out.length) break; continue; }
      var v = m[1];
      if (v.length >= 2 && v[0] === "'" && v[v.length - 1] === "'") v = v.slice(1, -1).replace(/''/g, "'");
      else if (v.length >= 2 && v[0] === '"' && v[v.length - 1] === '"') v = JSON.parse(v);
      out.push(v);
    }
    return out;
  }

  /* An anchored fixed-length pattern ("[A-Z]{2}[0-9]-[0-9]{4}[0-9A-Z]") as one character set per
     position. Enough for the spike's rules; the feature derives this from the module's parser. */
  function template(pattern) {
    var sets = [], re = /\[([^\]]+)\](\{(\d+)\})?|(.)(\{(\d+)\})?/g, m;
    while ((m = re.exec(String(pattern).replace(/^\^|\$$/g, '')))) {
      var set, n;
      if (m[1] !== undefined) {
        set = '';
        var body = m[1];
        for (var i = 0; i < body.length; i++) {
          if (body[i + 1] === '-' && i + 2 < body.length) {
            for (var c = body.charCodeAt(i); c <= body.charCodeAt(i + 2); c++) set += String.fromCharCode(c);
            i += 2;
          } else set += body[i];
        }
        n = m[3] ? +m[3] : 1;
      } else { set = m[4] === '\\' ? '' : m[4]; n = m[6] ? +m[6] : 1; }
      if (!set) continue;
      for (var k = 0; k < n; k++) sets.push(set);
    }
    return sets;
  }

  /* js/scanner.js order(): rows by centre y (same row while within half the taller height),
     then x within a row. */
  function order(list) {
    var placed = list.slice().sort(function (a, b) { return a.y - b.y; });
    var rows = [], row = null;
    placed.forEach(function (p) {
      var tol = Math.max(p.h || 0, row ? row.h : 0) / 2;
      if (row && p.y - row.y <= tol) { row.items.push(p); row.h = Math.max(row.h, p.h || 0); } else { row = { y: p.y, h: p.h || 0, items: [p] }; rows.push(row); }
    });
    var out = [];
    rows.forEach(function (rw) { rw.items.sort(function (a, b) { return a.x - b.x; }); out = out.concat(rw.items); });
    return out;
  }

  function editDistance(a, b) {
    var m = a.length, n = b.length, prev = new Array(n + 1), cur = new Array(n + 1), j, i, t;
    for (j = 0; j <= n; j++) prev[j] = j;
    for (i = 1; i <= m; i++) {
      cur[0] = i;
      for (j = 1; j <= n; j++) cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
      t = prev; prev = cur; cur = t;
    }
    return prev[n];
  }

  var SAME = 'COSUVWXZKP';
  function fold(s) { return s.split('').map(function (ch) { return SAME.indexOf(ch.toUpperCase()) >= 0 ? ch.toUpperCase() : ch; }).join(''); }
  var TWIN = { O: '0D', '0': 'OD', D: '0O', I: '1L', '1': 'IL', L: '1I', S: '5', '5': 'S', B: '8', '8': 'B', Z: '2', '2': 'Z', G: '6', '6': 'G' };
  var MEAN = [0.485, 0.456, 0.406], STD = [0.229, 0.224, 0.225];

  function create(ort, o) {
    o = o || {};
    var Q = o.check;                                   /* QRCheck from js/engine.js */
    var dict = parseDict(o.ymlText);
    var labels = [''].concat(dict, [' ']);             /* 0 = CTC blank, last = space */
    var index = new Map();
    labels.forEach(function (l, i) { if (l !== '') index.set(l, i); });
    var det = null, rec = null;

    function load() {
      var so = { executionProviders: ['wasm'], graphOptimizationLevel: 'all' };
      var t0 = performance.now(), out = {};
      return ort.InferenceSession.create(o.detBytes, so).then(function (s) {
        det = s; out.detSessionMs = Math.round(performance.now() - t0); t0 = performance.now();
        return ort.InferenceSession.create(o.recBytes, so);
      }).then(function (s) { rec = s; out.recSessionMs = Math.round(performance.now() - t0); return out; });
    }

    function checkOk(id, algorithm) {
      if (!algorithm || algorithm === 'none') return null;
      var a = Q && Q.ALGORITHMS && Q.ALGORITHMS[algorithm];
      if (!a) throw new Error('no check algorithm named ' + algorithm + ' in this engine.js');
      var s = String(id).replace(/[-\s]/g, ''), n = a.nCheckChars || 1;
      if (s.length <= n) return false;
      try { return a.compute(s.slice(0, -n)) === s.slice(-n); } catch (e) { return false; }
    }

    /* ---- detection ---- */
    function resizeBilinear(src, sw, sh, dw, dh) {
      var out = new Float32Array(dw * dh), fx = sw / dw, fy = sh / dh;
      for (var y = 0; y < dh; y++) {
        var sy = (y + 0.5) * fy - 0.5; if (sy < 0) sy = 0; if (sy > sh - 1) sy = sh - 1;
        var y0 = Math.floor(sy), y1 = Math.min(sh - 1, y0 + 1), wy = sy - y0;
        for (var x = 0; x < dw; x++) {
          var sx = (x + 0.5) * fx - 0.5; if (sx < 0) sx = 0; if (sx > sw - 1) sx = sw - 1;
          var x0 = Math.floor(sx), x1 = Math.min(sw - 1, x0 + 1), wx = sx - x0;
          out[y * dw + x] = (src[y0 * sw + x0] * (1 - wx) + src[y0 * sw + x1] * wx) * (1 - wy) + (src[y1 * sw + x0] * (1 - wx) + src[y1 * sw + x1] * wx) * wy;
        }
      }
      return out;
    }
    function detect(img, limit) {
      var s = Math.min(1, (limit || 960) / Math.max(img.width, img.height));
      var dw = Math.max(32, Math.round(img.width * s / 32) * 32), dh = Math.max(32, Math.round(img.height * s / 32) * 32);
      var g = resizeBilinear(img.data, img.width, img.height, dw, dh);
      var t = new Float32Array(3 * dw * dh);
      for (var c = 0; c < 3; c++) {
        var off = c * dw * dh, m = MEAN[c], sd = STD[c];
        for (var i = 0; i < dw * dh; i++) t[off + i] = (g[i] / 255 - m) / sd;
      }
      var feeds = {}; feeds[det.inputNames[0]] = new ort.Tensor('float32', t, [1, 3, dh, dw]);
      return det.run(feeds).then(function (res) {
        return { boxes: dbPost(res[det.outputNames[0]].data, dw, dh, img.width / dw, img.height / dh), dw: dw, dh: dh };
      });
    }
    /* threshold, 4-connected components, principal axes for a rotated box, mean probability as
       score, box grown by unclip distance = area * ratio / perimeter */
    function dbPost(prob, w, h, sx, sy) {
      var thr = 0.3, boxThr = 0.6, ratio = 1.5;
      var lab = new Int32Array(w * h), stack = new Int32Array(w * h), out = [], id = 0;
      for (var p = 0; p < w * h; p++) {
        if (prob[p] <= thr || lab[p]) continue;
        id++;
        var sp = 0, n = 0, sumP = 0, mx = 0, my = 0, mxx = 0, myy = 0, mxy = 0, pts = [];
        stack[sp++] = p; lab[p] = id;
        while (sp) {
          var q = stack[--sp], x = q % w, y = (q - x) / w;
          n++; sumP += prob[q]; mx += x; my += y; mxx += x * x; myy += y * y; mxy += x * y;
          pts.push(x, y);
          if (x > 0 && !lab[q - 1] && prob[q - 1] > thr) { lab[q - 1] = id; stack[sp++] = q - 1; }
          if (x < w - 1 && !lab[q + 1] && prob[q + 1] > thr) { lab[q + 1] = id; stack[sp++] = q + 1; }
          if (y > 0 && !lab[q - w] && prob[q - w] > thr) { lab[q - w] = id; stack[sp++] = q - w; }
          if (y < h - 1 && !lab[q + w] && prob[q + w] > thr) { lab[q + w] = id; stack[sp++] = q + w; }
        }
        if (n < 6) continue;
        var score = sumP / n;
        if (score < boxThr) continue;
        mx /= n; my /= n;
        var cxx = mxx / n - mx * mx, cyy = myy / n - my * my, cxy = mxy / n - mx * my;
        var ang = 0.5 * Math.atan2(2 * cxy, cxx - cyy), ca = Math.cos(ang), sa = Math.sin(ang);
        var u0 = Infinity, u1 = -Infinity, v0 = Infinity, v1 = -Infinity;
        for (var i = 0; i < pts.length; i += 2) {
          var dx = pts[i] - mx, dy = pts[i + 1] - my, u = dx * ca + dy * sa, v = -dx * sa + dy * ca;
          if (u < u0) u0 = u; if (u > u1) u1 = u; if (v < v0) v0 = v; if (v > v1) v1 = v;
        }
        var bw = u1 - u0 + 1, bh = v1 - v0 + 1;
        if (Math.min(bw, bh) < 3) continue;
        var dist = bw * bh * ratio / (2 * (bw + bh));
        bw += 2 * dist; bh += 2 * dist;
        var cu = (u0 + u1) / 2, cv = (v0 + v1) / 2, cx = mx + cu * ca - cv * sa, cy = my + cu * sa + cv * ca;
        out.push({ cx: (cx + 0.5) * sx - 0.5, cy: (cy + 0.5) * sy - 0.5, w: bw * sx, h: bh * sy, angle: ang, score: score });
      }
      return out;
    }

    /* ---- recognition ---- */
    function strip(img, b, H) {
      var ang = b.angle, bw = b.w, bh = b.h, t;
      if (bh > bw) { ang += Math.PI / 2; t = bw; bw = bh; bh = t; }
      if (ang > Math.PI / 2) ang -= Math.PI; if (ang < -Math.PI / 2) ang += Math.PI;
      var W = Math.max(H, Math.min(1600, Math.ceil(H * bw / bh)));
      var out = new Float32Array(W * H), ca = Math.cos(ang), sa = Math.sin(ang), kx = bw / W, ky = bh / H;
      var d = img.data, iw = img.width, ih = img.height;
      for (var y = 0; y < H; y++) {
        var v = (y + 0.5) * ky - bh / 2;
        for (var x = 0; x < W; x++) {
          var u = (x + 0.5) * kx - bw / 2;
          var px = b.cx + u * ca - v * sa, py = b.cy + u * sa + v * ca;
          if (px < 0) px = 0; if (py < 0) py = 0; if (px > iw - 1) px = iw - 1; if (py > ih - 1) py = ih - 1;
          var x0 = Math.floor(px), y0 = Math.floor(py), x1 = Math.min(iw - 1, x0 + 1), y1 = Math.min(ih - 1, y0 + 1);
          var fx = px - x0, fy = py - y0;
          out[y * W + x] = (d[y0 * iw + x0] * (1 - fx) + d[y0 * iw + x1] * fx) * (1 - fy) + (d[y1 * iw + x0] * (1 - fx) + d[y1 * iw + x1] * fx) * fy;
        }
      }
      return { data: out, width: W, height: H };
    }
    function recognise(img, box) {
      var H = 48, s = strip(img, box, H), W = s.width, t = new Float32Array(3 * W * H);
      for (var i = 0; i < W * H; i++) { var v = (s.data[i] / 255 - 0.5) / 0.5; t[i] = v; t[W * H + i] = v; t[2 * W * H + i] = v; }
      var feeds = {}; feeds[rec.inputNames[0]] = new ort.Tensor('float32', t, [1, 3, H, W]);
      return rec.run(feeds).then(function (res) {
        var out = res[rec.outputNames[0]], T = out.dims[1], C = out.dims[2], probs = out.data;
        var greedy = '', last = 0, steps = [];
        for (var k = 0; k < T; k++) {
          var bi = 0, bv = -1, off = k * C;
          for (var c = 0; c < C; c++) if (probs[off + c] > bv) { bv = probs[off + c]; bi = c; }
          if (bi !== 0 && bi !== last) { greedy += labels[bi]; steps.push({ ch: labels[bi], t0: k, t1: k }); }
          else if (bi !== 0 && bi === last && steps.length) steps[steps.length - 1].t1 = k;
          last = bi;
        }
        return { probs: probs, T: T, C: C, greedy: greedy, steps: steps };
      });
    }

    /* CTC Viterbi of steps [a, b] as the template's characters (see temporal_ppocr.cjs) */
    function constrained(r, sets, a, b) {
      var probs = r.probs, C = r.C, L = sets.length;
      var ids = sets.map(function (S) { return S.split('').map(function (ch) { return index.get(ch); }).filter(function (i) { return i !== undefined; }); });
      if (ids.some(function (x) { return !x.length; })) return null;
      var T = b - a + 1;
      if (T < L) return null;
      var lp = function (t, c) { return Math.log(Math.max(probs[(a + t) * C + c], 1e-12)); };
      var bestC = new Int32Array(T * L), bestV = new Float64Array(T * L), t, j, s;
      for (t = 0; t < T; t++) for (j = 0; j < L; j++) {
        var bi = -1, bv = -Infinity;
        for (var q = 0; q < ids[j].length; q++) { var vv = lp(t, ids[j][q]); if (vv > bv) { bv = vv; bi = ids[j][q]; } }
        bestC[t * L + j] = bi; bestV[t * L + j] = bv;
      }
      var S = 2 * L + 1, NEG = -1e30, dp = new Float64Array(S).fill(NEG), back = new Int16Array(T * S).fill(-1);
      dp[0] = lp(0, 0); dp[1] = bestV[0]; back[0] = 0; back[1] = 1;
      for (t = 1; t < T; t++) {
        var nd = new Float64Array(S).fill(NEG);
        for (s = 0; s < S; s++) {
          var isChar = s & 1, jj = (s - 1) >> 1, e = isChar ? bestV[t * L + jj] : lp(t, 0), bvv = dp[s], bs = s;
          if (s >= 1 && dp[s - 1] > bvv) { bvv = dp[s - 1]; bs = s - 1; }
          if (isChar && s >= 2 && dp[s - 2] > bvv && bestC[t * L + jj] !== bestC[(t - 1) * L + jj - 1]) { bvv = dp[s - 2]; bs = s - 2; }
          if (bvv > NEG / 2) { nd[s] = bvv + e; back[t * S + s] = bs; }
        }
        dp = nd;
      }
      var end = dp[S - 1] >= dp[S - 2] ? S - 1 : S - 2, total = dp[end];
      if (total < NEG / 2) return null;
      var span = []; for (j = 0; j < L; j++) span.push([]);
      s = end;
      for (t = T - 1; t >= 0; t--) {
        if (s & 1) span[(s - 1) >> 1].push(t);
        var pb = back[t * S + s];
        s = t === 0 ? s : pb;
      }
      var text = '', alts = [];
      for (j = 0; j < L; j++) {
        var sum = new Map();
        span[j].forEach(function (tt) { ids[j].forEach(function (c) { sum.set(c, (sum.get(c) || 0) + lp(tt, c)); }); });
        var ranked = Array.from(sum.entries()).sort(function (x, y) { return y[1] - x[1]; });
        text += labels[ranked[0][0]];
        alts.push(ranked.slice(0, 3).map(function (rv) { return { ch: labels[rv[0]], cost: ranked[0][1] - rv[1] }; }));
      }
      return { text: text, logp: total, alts: alts };
    }

    /* candidate IDs of one recognised line: each token and each pair of neighbouring tokens,
       read under the template; the best reading plus one or two runner-up swaps */
    function lineCandidates(r, sets, maxSwaps) {
      var Lt = sets.length, toks = [], cur = null;
      r.steps.forEach(function (st) {
        if (st.ch === ' ' || st.ch === ':' || st.ch === ';' || st.ch === ',') { if (cur) toks.push(cur); cur = null; return; }
        if (!cur) cur = { text: '', t0: st.t0, t1: st.t1 };
        cur.text += st.ch; cur.t1 = st.t1;
      });
      if (cur) toks.push(cur);
      var spans = [];
      for (var i = 0; i < toks.length; i++) {
        spans.push(toks[i]);
        if (i + 1 < toks.length) spans.push({ text: toks[i].text + toks[i + 1].text, t0: toks[i].t0, t1: toks[i + 1].t1 });
      }
      var seen = new Map();
      spans.forEach(function (sp) {
        var plain = sp.text.replace(/[‐-―−]/g, '-');
        if (Math.abs(plain.length - Lt) > 2) return;
        var c = constrained(r, sets, Math.max(0, sp.t0 - 2), Math.min(r.T - 1, sp.t1 + 2));
        if (!c) return;
        var variants = [{ text: c.text, cost: 0 }], opts = [];
        c.alts.forEach(function (al, j) { al.slice(1).forEach(function (x) { if (x.cost < 6) opts.push({ j: j, ch: x.ch, cost: x.cost }); }); });
        opts.sort(function (x, y) { return x.cost - y.cost; });
        var put = function (t, j, ch) { return t.slice(0, j) + ch + t.slice(j + 1); };
        for (var a = 0; a < opts.length && maxSwaps >= 1; a++) {
          variants.push({ text: put(c.text, opts[a].j, opts[a].ch), cost: opts[a].cost });
          for (var k = a + 1; k < opts.length && maxSwaps >= 2; k++) {
            if (opts[k].j === opts[a].j) continue;
            variants.push({ text: put(put(c.text, opts[a].j, opts[a].ch), opts[k].j, opts[k].ch), cost: opts[a].cost + opts[k].cost });
          }
        }
        variants.forEach(function (v) {
          var changed;
          if (plain.length === Lt) {
            changed = [];
            var f = fold(plain);
            for (var j = 0; j < Lt; j++) if (f[j] !== v.text[j]) changed.push({ at: j, from: plain[j], to: v.text[j] });
          } else changed = new Array(editDistance(fold(plain), v.text)).fill({ at: -1 });
          var cand = { text: v.text, changed: changed, score: +(c.logp - v.cost).toFixed(3), read: plain };
          var prev = seen.get(v.text);
          if (!prev || cand.changed.length < prev.changed.length || (cand.changed.length === prev.changed.length && cand.score > prev.score)) seen.set(v.text, cand);
        });
      });
      return Array.from(seen.values());
    }

    function twins(text, rule, sets) {
      var pos = [], out = new Set(), i, x, y;
      for (i = 0; i < text.length; i++) (TWIN[text[i]] || '').split('').forEach(function (a) { if (sets[i] && sets[i].indexOf(a) >= 0) pos.push([i, a]); });
      var swap = function (t, k, a) { return t.slice(0, k) + a + t.slice(k + 1); };
      for (x = 0; x < pos.length; x++) {
        var t1 = swap(text, pos[x][0], pos[x][1]);
        if (checkOk(t1, rule.algorithm)) out.add(t1);
        for (y = x + 1; y < pos.length; y++) {
          if (pos[y][0] === pos[x][0]) continue;
          var t2 = swap(t1, pos[y][0], pos[y][1]);
          if (checkOk(t2, rule.algorithm)) out.add(t2);
        }
      }
      out.delete(text);
      return Array.from(out);
    }

    /* The policy (report section 6): only IDs that pass the check count; the fewest swaps win. */
    function decide(cands, rule, sets) {
      var alg = rule.algorithm, pass = new Map();
      cands.forEach(function (c) {
        if (c.changed.length > 2 || c.score < -10) return;
        var ok = alg && alg !== 'none' ? checkOk(c.text, alg) : true;
        if (!ok) return;
        var prev = pass.get(c.text);
        if (!prev || c.changed.length < prev.changed.length) pass.set(c.text, c);
      });
      var list = Array.from(pass.values());
      if (!list.length) return { verdict: 'refuse', text: null, choices: [] };
      var least = Math.min.apply(null, list.map(function (x) { return x.changed.length; }));
      var top = list.filter(function (x) { return x.changed.length === least; });
      if (top.length > 1) return { verdict: 'choose', text: null, choices: top.map(function (x) { return x.text; }) };
      var one = top[0];
      if (!alg || alg === 'none') return { verdict: 'confirm', text: one.text, choices: [one.text], swaps: one.changed, read: one.read };
      var tw = twins(one.text, rule, sets);
      if (tw.length) return { verdict: 'choose', text: null, choices: [one.text].concat(tw), twin: true };
      return { verdict: least ? 'confirm' : 'auto', text: one.text, choices: [one.text], swaps: one.changed, read: one.read };
    }

    /* One frame. img: {width, height, data: Uint8Array gray}. mode 'single': every line's
       candidates pooled, one verdict. mode 'multiple': a verdict per line, auto IDs in reading
       order (order() with 3x the line height, report section 7). */
    function frame(img, rule, mode, detLimit) {
      var sets = template(rule.pattern), t0 = performance.now(), td, lines = [];
      return detect(img, detLimit).then(function (d) {
        td = performance.now();
        var boxes = d.boxes.filter(function (b) { return !(b.h < 4 && b.w < 4); });
        var chain = Promise.resolve();
        boxes.forEach(function (b) {
          chain = chain.then(function () { return recognise(img, b).then(function (r) { lines.push({ b: b, r: r }); }); });
        });
        return chain.then(function () { return d; });
      }).then(function (d) {
        var tr = performance.now();
        var out = { detMs: Math.round(td - t0), recMs: Math.round(tr - td), detSize: [d.dw, d.dh], nBoxes: lines.length };
        if (mode === 'multiple') {
          var placed = [];
          out.lines = lines.map(function (l) {
            var v = decide(lineCandidates(l.r, sets, 2), rule, sets);
            var h = Math.min(l.b.w, l.b.h);
            if (v.verdict === 'auto') placed.push({ text: v.text, x: l.b.cx, y: l.b.cy, h: h * 3 });
            return { greedy: l.r.greedy, cx: Math.round(l.b.cx), cy: Math.round(l.b.cy), h: Math.round(h), verdict: v.verdict, text: v.text, choices: v.choices, swaps: v.swaps };
          }).filter(function (l) { return l.verdict !== 'refuse' || l.greedy.length >= 4; });
          out.written = order(placed).map(function (p) { return p.text; });
        } else {
          var all = [];
          lines.forEach(function (l) { all = all.concat(lineCandidates(l.r, sets, 2)); });
          var v = decide(all, rule, sets);
          out.verdict = v.verdict; out.text = v.text; out.choices = v.choices; out.swaps = v.swaps; out.read = v.read; out.twin = !!v.twin;
          out.greedy = lines.map(function (l) { return l.r.greedy; });
        }
        out.postMs = Math.round(performance.now() - tr);
        out.totalMs = Math.round(performance.now() - t0);
        return out;
      });
    }

    return { load: load, frame: frame, checkOk: checkOk, labels: labels };
  }

  root.TemporalOCR = { create: create, parseDict: parseDict, template: template, order: order };
})(typeof self !== 'undefined' ? self : this);
