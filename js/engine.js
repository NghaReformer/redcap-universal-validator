/* engine.js — vendored from the qrcode_generation repo:
   integrations/redcap/redcap_combined_id_check.js

   DEVIATIONS FROM UPSTREAM (full list + rationale in js/README.md, which is the
   authoritative provenance record — keep the two in sync):
     1. Config source: parsed from the inert <script type="application/json"
        id="inspire-validator-config"> node UniversalValidator.php emits (with
        window.INSPIRE_VALIDATOR_CONFIG as a test-only fallback) instead of a
        hardcoded literal. A config of another configShape is not read.
     2. UI-layer security hardening: HTML-escaping of config-derived text,
        catastrophic-regex (ReDoS) rejection at config time, per-field input
        length caps, pooled work caps, input debouncing, and MutationObserver
        cleanup.
     3. Accessibility: status messages are polite live regions wired to their
        inputs with aria-describedby/aria-invalid; save-block dialogs name
        fields by their visible label.
     4. Single public namespace: everything below the engine core lives in one
        IIFE and is exposed ONLY as window.INSPIREUniversalValidator; the
        legacy upstream globals (QRCheck, QRIDSingleInit, QRIDPooledInit,
        QRIDValidators, QRIDMulti, __QRIDGuard) are not published.
   The ENGINE CORE — the QRCheck IIFE with every algorithm and ISO/IEC 7064
   factory — is byte-identical to the verified upstream and is proven against
   tests/check_fixture.json by tests/parity_js.cjs on every push. When
   re-vendoring, port the deviations forward (see js/README.md) or the hardening
   is silently lost. */

/* ============================================================
   QR STUDY-ID REAL-TIME CHECK for REDCap  (COMBINED: single + pooled fields)
   One script for both kinds of ID fields on an instrument:
     - singleFields: fields that hold ONE participant ID
       -> green "verified" / red "typo?" message under the field
     - pooledFields: fields that hold SEVERAL IDs in one box (pooled testing),
       space/comma-separated or jammed together with no separator
       -> the value is split into individual IDs (boundaries chosen where the
          check character verifies) and shown as one green/red chip per member,
          with warnings for junk, duplicates, and wrong pool size.
   Paste this whole file into the "JavaScript Injector" external module.
   Edit only QRID_COMBINED_CONFIG below. Warn-only: it never blocks saving.
   ============================================================ */
/* ---- CONFIG ----
   The module reads its config inside the UI IIFE below (QRID_readConfig):
   first the inert JSON node UniversalValidator.php emits, then the
   window.INSPIRE_VALIDATOR_CONFIG fallback used by the test harnesses. The
   key reference that follows documents that config object. */
/* ---- HOW TO CONFIGURE: the three supported set-ups -------------------------
   1) CHECK-CHARACTER PROJECT (the QR generator's default):
        algorithm: "iso7064_mod37_36"        idPattern: null
      Validation recomputes the check character — catches virtually every typo.
   2) CHECK + FORMAT:
        algorithm: "iso7064_mod37_36"        idPattern: "[0-9][A-Z]{3}[0-9]{5}[0-9A-Z]"
      Flags wrong-shape and wrong-check separately (strictest).
   3) LEGACY / REGEX-ONLY PROJECT (IDs minted WITHOUT a check character):
        algorithm: "none"                    idPattern: "FC[1-9]-[0-9]{4}"
      Validation is format-only. Honest limit: a regex cannot catch a typo that
      stays inside the format (3 -> 8 in a digit still matches) — that is
      exactly what check characters exist for.
   Anything else (algorithm "none" with no idPattern, a misspelled algorithm,
   or an invalid regex) shows a configuration error on the field instead of
   fake results. Patterns may include dashes and the ^ $ anchors are optional.

   ---- ALGORITHM REFERENCE (for the "algorithm" setting above) ---------------
   The value MUST match the method your QR codes were minted with
   (STUDY_ID Studio -> Settings -> check-character format). The generator's
   default is iso7064_mod37_36. All are implemented by the verified engine
   below and mirror qrcode_generation/check_characters.py exactly.

   iso7064_mod37_36   ISO 7064 Mod 37,36 (hybrid) - THE DEFAULT. Runs over the
                      whole ID (letters + digits); one check char 0-9A-Z.
                      Catches every single-character typo and ~99.9% of
                      adjacent swaps (hybrid systems miss a small fraction;
                      measured ~0.13% by brute force). Recommended.
   iso7064_letters1   Letters-only variant 1 - one check char that is ALWAYS a
                      letter A-Z. Folds 36 symbols onto 26 letters, so a few
                      digit<->letter confusions (e.g. 0 vs O) can slip through;
                      slightly weaker than mod37_36.
   iso7064_letters2   Letters-only variant 2 - TWO check letters (A-F each).
                      Full Mod 37,36 strength with a letters-only check, at the
                      cost of one extra character.
   iso7064_mod11_10   ISO 7064 Mod 11,10 (hybrid) - digits only, one check
                      DIGIT. Catches all single-digit typos and ~97.8% of
                      adjacent swaps (measured). Site letters are not
                      protected (use source digits_only).
   iso7064_mod97_10   ISO 7064 Mod 97-10 (pure) - digits only, TWO check digits
                      (IBAN-grade). Strongest numeric option; catches all
                      single errors and ALL adjacent transpositions.
   iso7064_mod11_2    ISO 7064 Mod 11-2 (pure) - digits only, one check char
                      that can be "X" (like ISBN-10). Catches all single typos
                      and adjacent swaps.
   iso7064_mod37_2    ISO 7064 Mod 37-2 (pure) - letters + digits, one check
                      char that can be "*". Catches all single typos and
                      adjacent swaps.
   damm               Damm algorithm - digits only, one check digit computed
                      from an anti-symmetric quasigroup table. Catches all
                      single typos and adjacent swaps; no special characters.
   verhoeff           Verhoeff algorithm - digits only, one check digit based
                      on the dihedral group D5. Catches all single typos and
                      adjacent swaps; no special characters.
   luhn               Luhn / Mod 10 (credit-card style) - digits only, one
                      check digit. WEAKEST of the set: cannot catch the 09<->90
                      adjacent swap. Provided for compatibility only.
   gs1_mod10          GS1 Mod 10 - digits only, one check digit; weights 3,1
                      from the right (GTIN/EAN/UPC, GLN, SSCC, carrier tracking).
                      Catches all single-digit typos; misses adjacent swaps of
                      digits that differ by 5. For IDs that also contain
                      letters, set source to digits_only.
   aba_mod10          US ABA routing Mod 10 - digits only, one check digit;
                      weights 3,7,1 from the left. Catches all single-digit
                      typos; misses differ-by-5 adjacent swaps. Digit-only:
                      use source digits_only for letter-bearing IDs.
   mrz_mod10          ICAO 9303 MRZ Mod 10 - digits only, one check digit;
                      weights 7,3,1 from the left, no complement. Catches all
                      single-digit typos; misses differ-by-5 adjacent swaps.
                      Digit-only: use source digits_only for letter-bearing IDs.
   weighted_mod11     Weighted Mod 11 (ISBN-10 style) - digits only, one check
                      char that can be "X". For IDs up to 9 digits catches all
                      single typos and adjacent swaps; longer IDs develop a blind
                      spot, so prefer iso7064_mod11_2 (length-safe) for new work.
   none               No check character - every value passes (legacy projects
                      minted without a check char). Provides no protection.
--------------------------------------------------------------------------- */
/* ---- verified engine (extracted verbatim from playground/qr_check_playground.html; do not edit) ---- */
(function(){
  "use strict";
  const G = (typeof globalThis !== "undefined") ? globalThis : this;

  const DIGITS = "0123456789";
  const LETTERS26 = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
  const ALNUM36 = DIGITS + LETTERS26;

  class CheckError extends Error {}

  function mod(a, m){ return ((a % m) + m) % m; }           // Python-style non-negative modulo

  function valueOf(ch, alphabet, name){
    const idx = alphabet.indexOf(ch);
    if(idx < 0){
      throw new CheckError("character " + JSON.stringify(ch) +
        " is not valid for algorithm " + JSON.stringify(name) +
        " (allowed: " + JSON.stringify(alphabet) + ")");
    }
    return idx;
  }

  // Build [identity, base, base^2, ...] — mirrors _power_perm_table (check_characters.py:69).
  function powerPermTable(base, count){
    const table = [[0,1,2,3,4,5,6,7,8,9]];
    for(let k=1;k<count;k++){
      const prev = table[table.length-1];
      const next = [];
      for(let x=0;x<10;x++) next.push(base[prev[x]]);
      table.push(next);
    }
    return table;
  }

  function makeAlgo(spec){
    const algo = {
      name: spec.name, inputAlphabet: spec.inputAlphabet,
      checkAlphabet: spec.checkAlphabet, nCheckChars: spec.nCheckChars,
      compute: spec.compute,
    };
    algo.generate = function(payload){ return payload + algo.compute(payload); };
    algo.validate = spec.validate || function(full){
      const n = algo.nCheckChars;
      if(n === 0) return true;
      if(full.length <= n) return false;
      const body = full.slice(0, -n), check = full.slice(-n);
      try { return algo.compute(body) === check; }
      catch(e){ return false; }
    };
    return algo;
  }

  // ---- ISO/IEC 7064 generic engine (pure + hybrid) ----
  function isoPure(name, payloadAlphabet, modulus, radix, checkAlphabet, nCheckChars){
    checkAlphabet = checkAlphabet || payloadAlphabet;
    function compute(payload){
      let p = 0;
      for(const ch of payload){
        const d = valueOf(ch, payloadAlphabet, name);
        p = ((p + d) * radix) % modulus;
      }
      for(let i=0;i<nCheckChars-1;i++) p = (p * radix) % modulus;
      if(nCheckChars === 1){
        const checkValue = mod(1 - p, modulus);      // index into an alphabet of size M
        return checkAlphabet[checkValue];
      }
      // Multi-char pure system (Mod 97-10): check_value = (M+1) - p, NOT reduced mod M.
      let x = (modulus + 1) - p;
      const chars = [];
      for(let i=0;i<nCheckChars;i++){ chars.push(payloadAlphabet[x % radix]); x = Math.floor(x / radix); }
      return chars.reverse().join("");
    }
    return makeAlgo({name, inputAlphabet:payloadAlphabet, checkAlphabet, nCheckChars, compute});
  }

  function hybridValue(values, modulus){
    let check = Math.floor(modulus / 2);
    for(const d of values){
      check = (((check || modulus) * 2) % (modulus + 1) + d) % modulus;
    }
    return mod(1 - ((check || modulus) * 2) % (modulus + 1), modulus);
  }

  function isoHybrid(name, alphabet){
    const modulus = alphabet.length;
    function compute(payload){
      const values = [];
      for(const ch of payload) values.push(valueOf(ch, alphabet, name));
      return alphabet[hybridValue(values, modulus)];
    }
    return makeAlgo({name, inputAlphabet:alphabet, checkAlphabet:alphabet, nCheckChars:1, compute});
  }

  // ---- Letters-only hybrids ----
  function lettersHybrid1(){
    const name = "iso7064_letters1";
    function compute(payload){
      const values = [];
      for(const ch of payload){
        const idx = ALNUM36.indexOf(ch);
        if(idx < 0) throw new CheckError("character " + JSON.stringify(ch) + " not valid for " + name);
        values.push(idx % 26);                       // fold 0-9A-Z onto 26 letters
      }
      return LETTERS26[hybridValue(values, 26)];
    }
    return makeAlgo({name, inputAlphabet:ALNUM36, checkAlphabet:LETTERS26, nCheckChars:1, compute});
  }

  function lettersHybrid2(){
    const name = "iso7064_letters2";
    const CA = "ABCDEF";
    function compute(payload){
      const values = [];
      for(const ch of payload){
        const idx = ALNUM36.indexOf(ch);
        if(idx < 0) throw new CheckError("character " + JSON.stringify(ch) + " not valid for " + name);
        values.push(idx);
      }
      const v = hybridValue(values, 36);             // 0..35
      return CA[Math.floor(v / 6)] + CA[v % 6];      // two base-6 letters A-F
    }
    return makeAlgo({name, inputAlphabet:ALNUM36, checkAlphabet:CA, nCheckChars:2, compute});
  }

  // ---- Damm ----
  const DAMM_TABLE = [
    [0,3,1,7,5,9,8,6,4,2],[7,0,9,2,1,5,4,8,6,3],[4,2,0,6,8,7,1,3,5,9],
    [1,7,5,0,9,8,3,4,2,6],[6,1,2,3,0,4,5,9,7,8],[3,6,7,4,2,0,9,5,8,1],
    [5,8,6,9,7,2,0,1,3,4],[8,9,4,5,3,6,2,0,1,7],[9,4,3,8,6,1,7,2,0,5],
    [2,5,8,1,4,3,6,7,9,0],
  ];
  function damm(){
    function compute(payload){
      let interim = 0;
      for(const ch of payload){ interim = DAMM_TABLE[interim][valueOf(ch, DIGITS, "damm")]; }
      return String(interim);
    }
    return makeAlgo({name:"damm", inputAlphabet:DIGITS, checkAlphabet:DIGITS, nCheckChars:1, compute});
  }

  // ---- Verhoeff ----
  const V_D = [
    [0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],
    [3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],
    [6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],
    [9,8,7,6,5,4,3,2,1,0],
  ];
  const V_P = powerPermTable([1,5,7,6,2,8,3,0,9,4], 8);
  const V_INV = [0,4,3,2,1,5,6,7,8,9];
  function verhoeff(){
    function compute(payload){
      let c = 0;
      const rev = Array.from(payload).reverse();
      for(let i=0;i<rev.length;i++){
        const d = valueOf(rev[i], DIGITS, "verhoeff");
        c = V_D[c][V_P[(i + 1) % 8][d]];
      }
      return String(V_INV[c]);
    }
    function validate(full){
      if(!full) return false;
      try {
        let c = 0;
        const rev = Array.from(full).reverse();
        for(let i=0;i<rev.length;i++){
          const d = valueOf(rev[i], DIGITS, "verhoeff");
          c = V_D[c][V_P[i % 8][d]];
        }
        return c === 0;
      } catch(e){ return false; }
    }
    return makeAlgo({name:"verhoeff", inputAlphabet:DIGITS, checkAlphabet:DIGITS, nCheckChars:1, compute, validate});
  }

  // ---- Luhn ----
  function luhn(){
    function compute(payload){
      let total = 0;
      const rev = Array.from(payload).reverse();
      for(let idx=0; idx<rev.length; idx++){
        let d = valueOf(rev[idx], DIGITS, "luhn");
        if(idx % 2 === 0){ d *= 2; if(d > 9) d -= 9; }
        total += d;
      }
      return String((10 - (total % 10)) % 10);
    }
    return makeAlgo({name:"luhn", inputAlphabet:DIGITS, checkAlphabet:DIGITS, nCheckChars:1, compute});
  }

  // ---- NoCheck ----
  function noCheck(){
    return makeAlgo({name:"none", inputAlphabet:ALNUM36, checkAlphabet:"", nCheckChars:0,
      compute:function(){ return ""; }, validate:function(){ return true; }});
  }

  // ---- Weighted-modulus family (mirrors WeightedModulus, check_characters.py) ----
  // One engine for the positional weighted-sum schemes; each named scheme is a
  // row in WEIGHTED_SCHEMES below, so a new scheme is one table entry, not code.
  function weightedModulus(spec){
    const M = spec.modulus, alpha = spec.inputAlphabet || DIGITS,
          checkAlphabet = spec.checkAlphabet, fromRight = spec.weightFrom === "right",
          mode = spec.weightMode || "cycle", weights = spec.weights || [],
          lStart = spec.linearStart || 0, lStep = spec.linearStep || 0,
          complement = spec.complement !== false;
    function compute(payload){
      if(!payload) throw new Error(spec.name + ": payload must be non-empty");
      const chars = Array.from(payload), n = chars.length; let total = 0;
      for(let i=0;i<n;i++){
        const d = valueOf(chars[i], alpha, spec.name);
        const pos = fromRight ? (n - 1 - i) : i;
        const w = mode === "cycle" ? weights[pos % weights.length] : (lStart + lStep * pos);
        total += d * w;
      }
      const v = complement ? ((M - total % M) % M) : (total % M);
      return checkAlphabet[v];
    }
    return makeAlgo({name:spec.name, inputAlphabet:alpha, checkAlphabet:checkAlphabet, nCheckChars:1, compute});
  }
  const WEIGHTED_SCHEMES = [
    {name:"gs1_mod10",      modulus:10, weightMode:"cycle",  weights:[3,1],   weightFrom:"right", complement:true,  checkAlphabet:DIGITS},
    {name:"aba_mod10",      modulus:10, weightMode:"cycle",  weights:[3,7,1], weightFrom:"left",  complement:true,  checkAlphabet:DIGITS},
    {name:"mrz_mod10",      modulus:10, weightMode:"cycle",  weights:[7,3,1], weightFrom:"left",  complement:false, checkAlphabet:DIGITS},
    {name:"weighted_mod11", modulus:11, weightMode:"linear", linearStart:2, linearStep:1, weightFrom:"right", complement:true, checkAlphabet:DIGITS + "X"},
  ];

  // ---- Registry (mirrors _register_builtins, check_characters.py:469) ----
  const ALGORITHMS = {};
  function register(a){ ALGORITHMS[a.name] = a; }
  register(isoPure("iso7064_mod11_2", DIGITS, 11, 2, DIGITS + "X", 1));
  register(isoPure("iso7064_mod37_2", ALNUM36, 37, 2, ALNUM36 + "*", 1));
  register(isoPure("iso7064_mod97_10", DIGITS, 97, 10, DIGITS, 2));
  register(isoHybrid("iso7064_mod11_10", DIGITS));
  register(isoHybrid("iso7064_mod37_36", ALNUM36));
  register(lettersHybrid1());
  register(lettersHybrid2());
  register(damm());
  register(verhoeff());
  register(luhn());
  register(noCheck());
  WEIGHTED_SCHEMES.forEach(function(s){ register(weightedModulus(s)); });

  // ---- By-hand derivation tracers -------------------------------------------
  // Each returns {title, intro, columns, rows, final, check}. The `check` is
  // recomputed independently here; a self-test group asserts explain(p).check ===
  // compute(p) for every Python-anchored fixture row, so the shown derivation can
  // never disagree with the verified check character.
  function explainPure(name, payload, alphabet, M, r, nCheck, checkAlphabet){
    const rows = [], positions = [], states = []; let p = 0;
    for(let i=0;i<payload.length;i++){
      const ch = payload[i], d = valueOf(ch, alphabet, name);
      const pnew = ((p + d) * r) % M;
      rows.push([String(i+1), ch, String(d), "((" + p + " + " + d + ") × " + r + ") mod " + M + " = " + pnew]);
      positions.push(i); states.push(pnew);
      p = pnew;
    }
    const extra = [];
    for(let k=0;k<nCheck-1;k++){ const pn = (p * r) % M; extra.push("(" + p + " × " + r + ") mod " + M + " = " + pn); p = pn; }
    let check, final;
    if(nCheck === 1){
      const cv = mod(1 - p, M); check = checkAlphabet[cv];
      final = "check = (1 − " + p + ") mod " + M + " = " + cv + "  →  “" + check + "”";
    } else {
      let x = (M + 1) - p; const digs = [];
      for(let k=0;k<nCheck;k++){ digs.unshift(alphabet[x % r]); x = Math.floor(x / r); }
      check = digs.join("");
      final = "check = (" + M + " + 1) − " + p + " = " + ((M + 1) - p) + "  →  “" + check + "”";
    }
    return { title: "ISO/IEC 7064 pure system — modulus " + M + ", radix " + r,
      intro: "Start p = 0. Left to right, for each character: p = ((p + value) × " + r + ") mod " + M + "."
        + (extra.length ? "  Then " + extra.length + " more radix step(s): " + extra.join("; ") + "." : "")
        + (checkAlphabet !== alphabet ? "  Check values 0–" + (M-1) + " map through “" + checkAlphabet + "”." : ""),
      columns: ["#", "Char", "Value", "p after step"], rows: rows, final: final, check: check,
      stateLabel: "p", stateStart: 0, positions: positions, states: states };
  }
  function explainHybrid(name, payload, indexAlphabet, modulus, fold, outAlphabet, twoLetter){
    const rows = [], positions = [], states = []; let check = Math.floor(modulus / 2);
    for(let i=0;i<payload.length;i++){
      const ch = payload[i], idx = indexAlphabet.indexOf(ch);
      if(idx < 0) throw new CheckError("character " + JSON.stringify(ch) + " is not valid for " + name);
      const d = fold ? (idx % modulus) : idx;
      const base = check || modulus, m = (base * 2) % (modulus + 1), nc = (m + d) % modulus;
      rows.push([String(i+1), ch, fold ? (idx + " → " + d) : String(d),
        "(" + base + "×2) mod " + (modulus + 1) + " = " + m + ";  (" + m + " + " + d + ") mod " + modulus + " = " + nc]);
      positions.push(i); states.push(nc);
      check = nc;
    }
    const base = check || modulus, m = (base * 2) % (modulus + 1), v = mod(1 - m, modulus);
    let cstr, final;
    if(twoLetter){
      cstr = "ABCDEF"[Math.floor(v / 6)] + "ABCDEF"[v % 6];
      final = "v = (1 − (" + base + "×2 mod " + (modulus + 1) + ")) mod " + modulus + " = " + v
        + "  →  base-6 (" + Math.floor(v/6) + "," + (v%6) + ") → “" + cstr + "”";
    } else {
      cstr = outAlphabet[v];
      final = "v = (1 − (" + base + "×2 mod " + (modulus + 1) + ")) mod " + modulus + " = " + v + "  →  “" + cstr + "”";
    }
    return { title: "ISO/IEC 7064 hybrid system — moduli (" + (modulus + 1) + ", " + modulus + ")",
      intro: "Start check = ⌊" + modulus + "/2⌋ = " + Math.floor(modulus / 2)
        + ". For each character: check = ((check×2) mod " + (modulus + 1) + " + value) mod " + modulus
        + ".  When check is 0, use " + modulus + " in its place."
        + (fold ? "  Each 0–9A–Z value is folded onto " + modulus + " letters (value mod " + modulus + ")." : ""),
      columns: ["#", "Char", fold ? "idx → value" : "Value", "check after step"], rows: rows, final: final, check: cstr,
      stateLabel: "check", stateStart: Math.floor(modulus / 2), positions: positions, states: states };
  }
  function explainDamm(payload){
    const rows = [], positions = [], states = []; let interim = 0;
    for(let i=0;i<payload.length;i++){
      const ch = payload[i], d = valueOf(ch, DIGITS, "damm"), nx = DAMM_TABLE[interim][d];
      rows.push([String(i+1), ch, "row " + interim + ", col " + d, "D[" + interim + "][" + d + "] = " + nx]);
      positions.push(i); states.push(nx);
      interim = nx;
    }
    return { title: "Damm — anti-symmetric quasigroup (order 10)",
      intro: "Start interim = 0. For each digit: interim = D[interim][digit] via the Damm table. The final interim is the check digit.",
      columns: ["#", "Digit", "Lookup", "interim = D[interim][digit]"], rows: rows,
      final: "check = final interim = " + interim, check: String(interim),
      stateLabel: "interim", stateStart: 0, positions: positions, states: states };
  }
  function explainVerhoeff(payload){
    const rows = [], positions = [], states = []; let c = 0; const rev = Array.from(payload).reverse();
    for(let i=0;i<rev.length;i++){
      const ch = rev[i], d = valueOf(ch, DIGITS, "verhoeff");
      const perm = V_P[(i + 1) % 8][d], nc = V_D[c][perm];
      rows.push([String(i+1), ch, "P[" + ((i+1)%8) + "][" + d + "] = " + perm, "D[" + c + "][" + perm + "] = " + nc]);
      positions.push(payload.length - 1 - i); states.push(nc);
      c = nc;
    }
    return { title: "Verhoeff — dihedral group D₅",
      intro: "Process digits right-to-left with c = 0. Permute each digit then combine: c = D[c][ P[(position) mod 8][digit] ]. The check is the inverse of the final c.",
      columns: ["Pos (from right)", "Digit", "Permute", "c = D[c][permuted]"], rows: rows,
      final: "check = inverse[" + c + "] = " + V_INV[c], check: String(V_INV[c]),
      stateLabel: "c", stateStart: 0, positions: positions, states: states };
  }
  function explainLuhn(payload){
    const rows = [], positions = [], states = []; let total = 0; const rev = Array.from(payload).reverse();
    for(let i=0;i<rev.length;i++){
      const ch = rev[i], v = valueOf(ch, DIGITS, "luhn");
      let contrib = v, note = String(v);
      if(i % 2 === 0){ const dbl = v * 2;
        if(dbl > 9){ contrib = dbl - 9; note = v + "×2 = " + dbl + " − 9 = " + contrib; }
        else { contrib = dbl; note = v + "×2 = " + contrib; } }
      total += contrib;
      rows.push([String(i+1), ch, note, String(total)]);
      positions.push(payload.length - 1 - i); states.push(total);
    }
    const check = (10 - (total % 10)) % 10;
    return { title: "Luhn — Mod 10",
      intro: "From the right, double every second digit (subtract 9 if over 9), sum the contributions, then check = (10 − sum mod 10) mod 10.",
      columns: ["Pos (from right)", "Digit", "Contribution", "Running sum"], rows: rows,
      final: "check = (10 − " + total + " mod 10) mod 10 = " + check, check: String(check),
      stateLabel: "sum", stateStart: 0, positions: positions, states: states };
  }
  function explainWeighted(spec, payload){
    const M = spec.modulus, alpha = spec.inputAlphabet || DIGITS,
          checkAlphabet = spec.checkAlphabet, fromRight = spec.weightFrom === "right",
          mode = spec.weightMode || "cycle", weights = spec.weights || [],
          lStart = spec.linearStart || 0, lStep = spec.linearStep || 0,
          complement = spec.complement !== false;
    const chars = Array.from(payload), n = chars.length;
    const rows = [], positions = [], states = []; let total = 0;
    for(let i=0;i<n;i++){
      const ch = chars[i], v = valueOf(ch, alpha, spec.name);
      const pos = fromRight ? (n - 1 - i) : i;
      const w = mode === "cycle" ? weights[pos % weights.length] : (lStart + lStep * pos);
      total += v * w;
      rows.push([String(i+1), ch, v + "×" + w + " = " + (v*w), String(total)]);
      positions.push(i); states.push(total);
    }
    const rem = total % M, cv = complement ? ((M - rem) % M) : rem, cstr = checkAlphabet[cv];
    const dir = fromRight ? "right" : "left";
    const wdesc = mode === "cycle" ? "cycle [" + weights.join(",") + "] from the " + dir
                                   : "start " + lStart + ", +" + lStep + " per step from the " + dir;
    const formula = complement ? "(" + M + " − " + total + " mod " + M + ") mod " + M : total + " mod " + M;
    return { title: "Weighted-sum modulus " + M + " — " + wdesc,
      intro: "Weight each digit by position (" + wdesc + "), sum, then check = "
        + (complement ? "(" + M + " − sum mod " + M + ") mod " + M : "sum mod " + M)
        + (M === 11 ? "  (a check value of 10 is written “X”)." : "."),
      columns: ["#", "Digit", "digit × weight", "Running sum"], rows: rows,
      final: "check = " + formula + " = " + cv + "  →  “" + cstr + "”", check: cstr,
      stateLabel: "sum", stateStart: 0, positions: positions, states: states };
  }
  ALGORITHMS["iso7064_mod11_2"].explain  = function(p){ return explainPure("iso7064_mod11_2", p, DIGITS, 11, 2, 1, DIGITS + "X"); };
  ALGORITHMS["iso7064_mod37_2"].explain  = function(p){ return explainPure("iso7064_mod37_2", p, ALNUM36, 37, 2, 1, ALNUM36 + "*"); };
  ALGORITHMS["iso7064_mod97_10"].explain = function(p){ return explainPure("iso7064_mod97_10", p, DIGITS, 97, 10, 2, DIGITS); };
  ALGORITHMS["iso7064_mod11_10"].explain = function(p){ return explainHybrid("iso7064_mod11_10", p, DIGITS, 10, false, DIGITS, false); };
  ALGORITHMS["iso7064_mod37_36"].explain = function(p){ return explainHybrid("iso7064_mod37_36", p, ALNUM36, 36, false, ALNUM36, false); };
  ALGORITHMS["iso7064_letters1"].explain = function(p){ return explainHybrid("iso7064_letters1", p, ALNUM36, 26, true, LETTERS26, false); };
  ALGORITHMS["iso7064_letters2"].explain = function(p){ return explainHybrid("iso7064_letters2", p, ALNUM36, 36, false, null, true); };
  ALGORITHMS["damm"].explain     = explainDamm;
  ALGORITHMS["verhoeff"].explain = explainVerhoeff;
  ALGORITHMS["luhn"].explain     = explainLuhn;
  WEIGHTED_SCHEMES.forEach(function(s){ ALGORITHMS[s.name].explain = function(p){ return explainWeighted(s, p); }; });
  ALGORITHMS["none"].explain     = function(){ return { title: "No check character",
    intro: "This method appends no check character — there is nothing to derive.",
    columns: [], rows: [], final: "", check: "",
    stateLabel: "", stateStart: 0, positions: [], states: [] }; };

  // ---- Normalization ----
  const DASHES = "‐‑‒–—―−";  // matches _DASHES (check_characters.py:497)
  function unifyDashes(s){
    let out = "";
    for(const ch of s) out += (DASHES.indexOf(ch) >= 0) ? "-" : ch;
    return out;
  }
  const DEFAULT_RULES = {strip_delimiters:"-/ ", uppercase:true, unify_unicode_dashes:true, keep_only:null};

  /* s in upper case, except that a character outside ASCII whose upper case
     holds an ASCII character is left as it is (VAL-8). toUpperCase turns the
     long s into "S", the dotless i into "I", the sharp s into "SS" and the
     ligature fi into "FI", so "FC1-0589" plus a long s became an ASCII ID and
     was reported as verified while the field stored another string. Left
     alone, the character is outside every ID alphabet and fails the check or
     the format like any other foreign character. Upper-casing must not add
     ASCII characters: ASCII maps to ASCII one for one, so more of them
     afterwards came from outside. Twin of CheckCharacter::upperCase (php). */
  function asciiCount(s){ return s.replace(/[^\x00-\x7F]/g, "").length; }
  function upperCase(s){
    const u = s.toUpperCase();
    if(!/[^\x00-\x7F]/.test(s) || asciiCount(u) === asciiCount(s)) return u;
    let out = "";
    for(const ch of s){
      const up = ch.toUpperCase();
      out += (ch.charCodeAt(0) > 0x7F && /[\x00-\x7F]/.test(up)) ? ch : up;
    }
    return out;
  }

  function normalize(value, rules){
    rules = rules || DEFAULT_RULES;
    if(value === null || value === undefined) return "";
    if(typeof value === "number" && Number.isNaN(value)) return "";
    let s = String(value);
    if(rules.unify_unicode_dashes) s = unifyDashes(s);
    if(rules.uppercase) s = upperCase(s);
    if(rules.strip_delimiters){
      const strip = new Set(Array.from(rules.strip_delimiters));
      s = Array.from(s).filter(function(ch){ return !strip.has(ch); }).join("");
    }
    if(rules.keep_only !== null && rules.keep_only !== undefined){
      const keep = new Set(Array.from(rules.keep_only));
      s = Array.from(s).filter(function(ch){ return keep.has(ch); }).join("");
    }
    return s;
  }

  function applySource(normalized, source){
    if(typeof source === "function") return source(normalized);
    if(source === "normalized_id") return normalized;
    // Unicode-aware to mirror Python re \d/\D (which match every Unicode decimal
    // digit, category Nd), so a non-ASCII digit is KEPT — the downstream ASCII
    // alphabet then rejects it, exactly as Python does. ASCII /\d/ would silently
    // strip it and flip the verdict.
    if(source === "sequence_only"){ const m = normalized.match(/(\p{Nd}+)\P{Nd}*$/u); return m ? m[1] : ""; }
    if(source === "digits_only") return normalized.replace(/[^\p{Nd}]/gu, "");
    throw new CheckError("unknown source spec " + JSON.stringify(source));
  }

  // ---- Schemes ----
  function makeScheme(o){
    const s = Object.assign({
      algorithm:"none", source:"normalized_id", placement:"append", delimiter:"-",
      normalize_rules: DEFAULT_RULES, enabled:true,
    }, o || {});
    s.active = !!s.enabled && s.algorithm !== "none";
    return s;
  }
  const CHECK_SCHEMES = {
    inspire_default: makeScheme({algorithm:"iso7064_mod37_36", source:"normalized_id", placement:"append"}),
    none: makeScheme({algorithm:"none", enabled:false}),
  };
  function getScheme(name){
    if(name === null || name === undefined) return CHECK_SCHEMES.none;
    if(typeof name === "object") return name;
    const s = CHECK_SCHEMES[name];
    if(!s) throw new CheckError("unknown check scheme " + JSON.stringify(name));
    return s;
  }

  function computeCheck(raw, scheme){
    const sch = getScheme(scheme);
    if(!sch.active) return "";
    if(raw === null || raw === undefined) throw new CheckError("cannot compute a check character for a missing ID");
    const algo = ALGORITHMS[sch.algorithm];
    const payload = applySource(normalize(raw, sch.normalize_rules), sch.source);
    if(payload === "") throw new CheckError("ID " + JSON.stringify(raw) + " normalizes to empty; nothing to compute a check over");
    return algo.compute(payload);
  }

  function appendCheck(raw, scheme){
    const sch = getScheme(scheme);
    const chk = computeCheck(raw, sch);
    if(!chk) return String(raw);
    if(sch.placement === "append_after_delimiter") return String(raw) + sch.delimiter + chk;
    return String(raw) + chk;
  }

  function preparePayload(full, scheme){
    const sch = getScheme(scheme);
    const norm = normalize(full, sch.normalize_rules);
    if(!sch.active) return [applySource(norm, sch.source), null];
    const algo = ALGORITHMS[sch.algorithm];
    const n = algo.nCheckChars;
    if(n === 0 || norm.length <= n) return [applySource(norm, sch.source), null];
    const check = norm.slice(-n);
    const remainder = norm.slice(0, -n);
    return [applySource(remainder, sch.source), check];
  }

  function validateIdCheck(full, scheme){
    const sch = getScheme(scheme);
    if(!sch.active) return true;
    if(full === null || full === undefined) return false;
    const algo = ALGORITHMS[sch.algorithm];
    const pair = preparePayload(full, sch);
    const payload = pair[0], check = pair[1];
    if(check === null || payload === "") return false;
    try { return algo.compute(payload) === check; }
    catch(e){ return false; }
  }

  G.QRCheck = {
    DIGITS, LETTERS26, ALNUM36, CheckError, DEFAULT_RULES,
    ALGORITHMS, CHECK_SCHEMES, makeScheme, getScheme,
    normalize, applySource, computeCheck, appendCheck, preparePayload, validateIdCheck,
  };
})();
/* ============================================================================
   UI MODULE (everything below is a module addition — NOT part of the vendored
   core; see js/README.md "intentional deviations"). One IIFE, one public name:
   window.INSPIREUniversalValidator. No other global survives loading.
   ============================================================================ */
(function(){
  "use strict";
  var G = (typeof globalThis !== "undefined") ? globalThis
        : (typeof window !== "undefined") ? window : this;
  /* Capture the verified core before its legacy global alias is retired at the
     bottom of this IIFE. */
  var Q = G.QRCheck;

  /* Config source: the inert JSON node emitted by UniversalValidator.php is
     authoritative; the window fallback exists for the Node test harnesses and
     legacy JavaScript-Injector use. */
  /* The config shape this script reads; twin of UniversalValidator::
     CONFIG_SHAPE, and tests/hook_php.php fails while the two differ. A page
     whose config states another shape was built for a different engine.js
     (a cached copy after an upgrade): the script checks nothing there and a
     notice says to reload, rather than read keys it does not know (QUA-7). A
     config that states no shape (the Node test suites) is read as it is. */
  var QRID_CONFIG_SHAPE = 1;
  var QRID_SHAPE_MISMATCH = null;
  function QRID_emptyConfig(context){
    return { singleFields: [], pooledFields: [], rules: [], algorithm: "iso7064_mod37_36",
      idPattern: null, alternates: null, source: "normalized_id", strip: "-/ _|\\", suggestFix: false,
      keepChars: "", idLengths: null, idMinLen: 8, idMaxLen: 14, expectedIds: null, blockSave: "off",
      context: context === "survey" ? "survey" : "form" };
  }
  function QRID_shapeChecked(cfg){
    if (cfg && typeof cfg === "object" && cfg.configShape !== undefined && cfg.configShape !== QRID_CONFIG_SHAPE){
      QRID_SHAPE_MISMATCH = String(cfg.configShape);
      return QRID_emptyConfig(cfg.context);
    }
    return cfg;
  }
  function QRID_readConfig(){
    try {
      if (typeof document !== "undefined" && document.getElementById) {
        var el = document.getElementById("inspire-validator-config");
        if (el && el.textContent) return QRID_shapeChecked(JSON.parse(el.textContent));
      }
    } catch(e){
      if (typeof console !== "undefined" && console.error)
        console.error("Universal REDCap Validation Toolkit: could not parse config", e);
    }
    if (typeof window !== "undefined" && window.INSPIRE_VALIDATOR_CONFIG)
      return QRID_shapeChecked(window.INSPIRE_VALIDATOR_CONFIG);
    var none = QRID_emptyConfig("form");
    delete none.context;
    return none;
  }
  var QRID_COMBINED_CONFIG = QRID_readConfig();
  /* Survey pages face respondents who cannot act on configuration problems:
     technical config detail is muted there (UX-001) — admins still see every
     detail on data-entry forms, in the Configure dialog, and in the module log. */
  var QRID_IS_SURVEY = (QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.context === "survey");
  /* A config of another shape: the console always, and the page-level notice
     on a staff form (QRID_configErrorNotice is muted on surveys). */
  if (QRID_SHAPE_MISMATCH !== null){
    var QRID_shapeText = "This page's validator script (config shape " + QRID_CONFIG_SHAPE +
      ") does not match the server's settings (config shape " + QRID_SHAPE_MISMATCH +
      "), so nothing on this page is checked as you type. Reload the page without the browser cache " +
      "(Ctrl+F5). The server still audits each save.";
    if (typeof console !== "undefined" && console.warn) console.warn("Universal REDCap Validation Toolkit: " + QRID_shapeText);
    var QRID_shapeNotice = function(){ try { QRID_configErrorNotice(QRID_shapeText); } catch(e){} };
    if (typeof document !== "undefined"){
      if (document.readyState === "loading" && document.addEventListener) document.addEventListener("DOMContentLoaded", QRID_shapeNotice);
      else QRID_shapeNotice();
    }
  }
  /* Growth rows sent as their own file (PRF-7). A bundled table the page may
     read whole is not inlined: config.growth[id] names it by its SHA-256 in
     "rowsFrom" (GrowthReference::pageIndex), and the script the server loads
     before this one (js/growth/<first 16 hex digits>.js, which the browser
     caches) files the rows under that name in window.INSPIRE_UV_GROWTH_ROWS.
     Rows that did not arrive, or are not shaped as GrowthReference::table()
     leaves them, leave the reference out: its checks run when the record is
     saved, and QRID_GROWTH_ROWS_LOST says why. */
  var QRID_GROWTH_ROWS_LOST = (function(){
    var lost = Object.create(null), own = Object.prototype.hasOwnProperty;
    var tables = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.growth;
    if(!tables || typeof tables !== "object") return lost;
    var store = (typeof window !== "undefined" && window.INSPIRE_UV_GROWTH_ROWS && typeof window.INSPIRE_UV_GROWTH_ROWS === "object")
      ? window.INSPIRE_UV_GROWTH_ROWS : null;
    var whole = function(n){ return typeof n === "number" && isFinite(n) && Math.floor(n) === n; };
    var rowsOk = function(list){
      if(!Array.isArray(list) || !list.length) return false;
      for(var i = 0; i < list.length; i++){
        var r = list[i];
        if(!Array.isArray(r) || r.length !== 3) return false;
        for(var j = 0; j < 3; j++) if(typeof r[j] !== "number" || !isFinite(r[j])) return false;
      }
      return true;
    };
    for(var id in tables){
      if(!own.call(tables, id)) continue;
      var t = tables[id];
      if(!t || typeof t !== "object" || typeof t.rowsFrom !== "string") continue;
      var rows = (store && own.call(store, t.rowsFrom)) ? store[t.rowsFrom] : null;
      if(rows && typeof rows === "object" && whole(rows.scale) && rows.scale >= 1 && rows.scale <= 1000 && whole(rows.first)
          && rowsOk(rows.male) && rowsOk(rows.female)){
        t.scale = rows.scale; t.first = rows.first; t.male = rows.male; t.female = rows.female;
      } else {
        lost[id] = true;
        delete tables[id];
        if(typeof console !== "undefined" && console.warn)
          console.warn('Universal REDCap Validation Toolkit: the rows of growth reference "' + id + '" did not load on this page; its checks run when the record is saved.');
      }
    }
    return lost;
  })();
  /* The project's Missing Data Codes. A field marked with REDCap's "M" button
     holds the code itself; REDCap does not validate it, and neither does a
     check that judges the value (php/modes.json "missingCodes":"skip"). Every
     factory except @UVREQUIRED treats it like a blank field. */
  var QRID_MISSING_CODES = (function(){
    var set = Object.create(null);
    var list = (QRID_COMBINED_CONFIG && Array.isArray(QRID_COMBINED_CONFIG.missingCodes)) ? QRID_COMBINED_CONFIG.missingCodes : [];
    for(var i = 0; i < list.length; i++){ if(typeof list[i] === "string" && list[i] !== "") set[list[i]] = true; }
    return set;
  })();
  var QRID_HAS_MISSING_CODES = (function(){ for(var k in QRID_MISSING_CODES) return true; return false; })();
  function QRID_isMissingCode(value){ return QRID_HAS_MISSING_CODES && QRID_codeIn(value, QRID_MISSING_CODES); }
  /* Whether value, trimmed, is a key of set (code => true). Twin of
     Logic::isMissingCode. */
  function QRID_codeIn(value, set){
    if(value === null || value === undefined) return false;
    /* PHP trim()'s set (space, tab, CR, LF, NUL, vertical tab), by index (AST-8) */
    var t = String(value), i = 0, j = t.length, c;
    while(i < j && ((c = t.charCodeAt(i)) === 32 || c === 9 || c === 13 || c === 10 || c === 0 || c === 11)) i++;
    while(j > i && ((c = t.charCodeAt(j - 1)) === 32 || c === 9 || c === 13 || c === 10 || c === 0 || c === 11)) j--;
    t = t.slice(i, j);
    return t !== "" && set[t] === true;
  }
  /* Whether a reason field's value gives a reason (@UVJUSTIFY): not blank by
     the test @UVREQUIRED asks (QRID_isBlank, so a no-break space, a
     zero-width space or a form feed alone gives none), and not a Missing
     Data Code ($codes: code => true, the page's own when left out), compared
     once PHP's trim() set is taken from both ends. Twin of
     Logic::reasonGiven; both read tests/justify_fixture.json. */
  function QRID_reasonGiven(value, codes){
    if(typeof value !== "string" && typeof value !== "number") return false;
    if(QRID_isBlank(value)) return false;
    var set = (codes && typeof codes === "object") ? codes : QRID_MISSING_CODES;
    var s = String(value), i = 0, j = s.length;
    function ws(c){ return c === 32 || c === 9 || c === 13 || c === 10 || c === 0 || c === 11; }
    while(i < j && ws(s.charCodeAt(i))) i++;
    while(j > i && ws(s.charCodeAt(j - 1))) j--;
    var t = s.slice(i, j);
    return !(Object.prototype.hasOwnProperty.call(set, t) && set[t] === true);
  }
  /* The date and datetime fields of this form shown day- or month-first
     (config.dateFormats: field => [type, format]). REDCap stores every date as
     Y-M-D, and the server compares that, so a condition on this page compares
     the same: QRID_logicValue turns what the form shows into the stored form.
     A value that is not a whole date yet is compared as typed. */
  var QRID_DATE_FORMATS = (function(){
    var out = Object.create(null);
    var m = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.dateFormats;
    if(m && typeof m === "object" && !Array.isArray(m)){
      for(var k in m){
        if(!Object.prototype.hasOwnProperty.call(m, k)) continue;
        var fm = m[k];
        if(Array.isArray(fm) && (fm[0] === "date" || fm[0] === "datetime" || fm[0] === "datetime_seconds")
           && (fm[1] === "dmy" || fm[1] === "mdy")) out[k] = [fm[0], fm[1]];
      }
    }
    return out;
  })();
  /* The fields of this form that hold numbers (config.numberMarks: field =>
     "point" | "comma"). A condition reads their value as the number, so 12,5
     on a comma-decimal field compares as 12.5 and 2.5E1 as 25, as the server
     reads it (Logic::numberValue, AST-1). */
  var QRID_NUMBER_MARKS = (function(){
    var out = Object.create(null);
    var m = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.numberMarks;
    if(m && typeof m === "object" && !Array.isArray(m)){
      for(var k in m){
        if(Object.prototype.hasOwnProperty.call(m, k) && (m[k] === "point" || m[k] === "comma")) out[k] = m[k];
      }
    }
    return out;
  })();
  function QRID_logicValue(f, v){
    var fm = QRID_DATE_FORMATS[f];
    if(!fm || typeof v !== "string") return QRID_numberValue(f, v, QRID_NUMBER_MARKS);
    var p = QRID_temporalDate(QRID_whenTrim(v), fm[0], fm[1]);
    if(!p) return v;
    return fm[0] === "datetime" ? p.value.slice(0, 16) : p.value;
  }
  function QRID_pageNumberValue(f, v){ return QRID_numberValue(f, v, QRID_NUMBER_MARKS); }
  /* A field's value for an exact = or <>: a date as REDCap stores it, anything
     else as typed, a number field too (AST-8). */
  function QRID_exactValue(f, v){
    return (QRID_DATE_FORMATS[f] && typeof v === "string") ? QRID_logicValue(f, v) : v;
  }

  /* Shared per-load registries (were window globals; now namespace-only).
     Object.create(null): REDCap field names are attacker-ish input for a plain
     object — a field named "constructor" or "toString" must not inherit
     prototype members and corrupt lookups (COR-005). */
  var UV_validators = Object.create(null);
  /* field => the variants of its pooled rule (QRIDPooledInit), so the camera
     scanner reads a value's IDs with the rule that applies now (QRID_scanPooled) */
  var UV_pooledVariants = Object.create(null);
  /* The public registry (INSPIREUniversalValidator.validators) keeps one
     entry per field. Modes compose on one field (@UVRANGE and @UVDELTA on a
     weight), and each used to overwrite the entry the last one wrote, so
     validators.weight answered for the delta rule while the range rule held
     the save. A second mode turns the entry into a composite: it carries
     every mode's own keys (parse, clean, branches...; the first mode's on a
     clash, type among them), byMode holds each mode's own entry, and types
     lists them. test() judges the field as the page holds it: every mode
     answers (an ID check reads the field itself), and a mode with no test of
     its own cannot answer: a pooled list (judged across its fields), and
     @UVUNIQUE and @UVEXISTS (judged by the server), so a field that carries
     one of them answers null or false, never true.
     test(v) judges the value v: only a mode that takes a value (takesValue:
     an ID check) answers, since the others read the page. Either way the
     answer is false when any mode says false (an ID check answers {ok:
     false}), else null when any cannot answer, else true. The same mode
     again (a branch rebuilt) replaces its own entry. */
  function QRID_registerValidator(f, entry){
    var prev = UV_validators[f];
    if(!prev || (!prev.byMode && prev.type === entry.type)){ UV_validators[f] = entry; return; }
    var byMode = prev.byMode || (function(){ var m = Object.create(null); m[prev.type] = prev; return m; })();
    byMode[entry.type] = entry;
    var out = {}, k, t;
    for(t in byMode){
      for(k in byMode[t]) if(Object.prototype.hasOwnProperty.call(byMode[t], k) && !Object.prototype.hasOwnProperty.call(out, k)) out[k] = byMode[t][k];
    }
    out.byMode = byMode;
    out.types = [];
    for(t in byMode) out.types.push(t);
    out.test = function(){
      var open = false, any = false, args = arguments, given = arguments.length > 0;
      for(var m in byMode){
        var e = byMode[m];
        if(given && e.takesValue !== true) continue;
        any = true;
        if(typeof e.test !== "function"){ open = true; continue; }
        var r;
        try { r = given ? e.test.apply(e, args) : e.test(); } catch(x){ r = null; }   /* a mode that cannot answer leaves it open */
        if(r && typeof r === "object" && typeof r.ok === "boolean") r = r.ok;
        if(r === false) return false;
        if(r !== true) open = true;
      }
      return any ? (open ? null : true) : null;
    };
    UV_validators[f] = out;
  }
  var UV_guard = { items: [], armed: false };
  /* True only where this file was loaded with require() (the test suites). */
  var QRID_UNDER_TEST = (typeof module === "object" && !!module && typeof module.exports === "object" && typeof require === "function");
  /* Fields @UVWRITEONCE holds on this page: field => true, set as each lock
     is bound. The save guard reads it when the save is pressed, so another
     mode's guard item on such a field does not hold the save, whatever order
     the rules were bound in: the person cannot change the value it objects
     to. The exception is a rule that also reads another field, which the
     person can change (UV_LOCK_READS). (No rule returns a value to such a
     field: the server refuses the lock, UniversalValidator::markReturnClashes.) */
  var UV_LOCKED = Object.create(null);
  /* field + "\x1F" + mode => {others, base} for a rule on a locked field
     that reads other fields the person may change here
     (UniversalValidator::markLockReads, the rule's lockReads): its guard item
     holds the save once one of them differs from its value as the page
     opened, taken after REDCap's own start-up (base,
     QRID_lockReadsAfterStart), since that change is what makes it fail.
     others holds [field, code], code null but for a checkbox option. */
  var UV_LOCK_READS = Object.create(null);
  /* Fields @UVJUSTIFY pairs with a reason field on this page: field =>
     {reason, given(), stale(), label(), later()}, set as each pair is bound
     (QRIDJustifyInit). The save guard drops the item of a mode a reason
     stands for on such a field once the reason is given (QRID_justified), and
     names the reason field while it is not. given() is false for a reason
     written for an earlier value of the field, and stale() says so (JUS-1). */
  var UV_JUSTIFY = Object.create(null);
  /* mode => true for the modes a reason stands for (php/modes.json
     "justify"), copied from the generated JUSTIFY_OF_MODE by the dispatcher
     before any factory runs. */
  var QRID_JUSTIFY_OF_MODE = Object.create(null);
  var UV_lastPooled = null;

function QRID_escapeHtml(t){
  return String(t)
    .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
}
/* ---- rule text in the page's language (Multi-Language Management) ---------
   A text key of a rule (php/modes.json "textKeys": the "message") always
   arrives as a plain string, the default. A tag that gave it as a language
   map also sends the other languages under V.i18n[key], keyed by lowercased
   MLM language id (AnnotationRules::takeTexts). The page shows the text of
   the language MLM has on screen, else the default. A rule with no map
   renders exactly as it did before maps existed: QRID_ruleHtml returns the
   same escaped string and nothing listens for language changes. */
var UV_texts = [];                         /* [{def, map}], indexed by data-uv-text */
var UV_lang = { hooked: false, waiting: false };
function QRID_mlm(){
  try { return (window.REDCap && window.REDCap.MultiLanguage) || null; } catch(e){ return null; }
}
function QRID_currentLang(){
  try {
    var M = QRID_mlm();
    var id = M && typeof M.getCurrentLanguage === "function" ? M.getCurrentLanguage() : "";
    return typeof id === "string" ? id.toLowerCase() : "";
  } catch(e){ return ""; }
}
/* The text for the language on screen: that id, else its primary part ("fr"
   for "fr-cm"), else another variant of the same primary part, else def. */
function QRID_pickText(def, map){
  var lang = map ? QRID_currentLang() : "";
  if(!lang) return def;
  function has(k){ return Object.prototype.hasOwnProperty.call(map, k) && typeof map[k] === "string" && map[k] !== ""; }
  if(has(lang)) return map[lang];
  var base = lang.split(/[-_]/)[0];
  if(has(base)) return map[base];
  for(var k in map) if(has(k) && k.split(/[-_]/)[0] === base) return map[k];
  return def;
}
/* Escaped HTML for V[key] ("" when the rule has none). A rule with a language
   map gets a marked span that QRID_relabelTexts swaps in place when the
   language changes, so a switch never re-runs a check: a check may ask the
   server, or write fields (@UVEXISTS and @UVRANGE "return"). */
function QRID_ruleHtml(V, key){
  var def = V ? V[key] : "";
  if(typeof def !== "string" || def === "") return "";
  var map = V.i18n && typeof V.i18n === "object" ? V.i18n[key] : null;
  if(!map || typeof map !== "object") return QRID_escapeHtml(def);
  var id = QRID_textId(V, key, def, map);
  QRID_watchLang();
  return '<span data-uv-text="' + id + '">' + QRID_escapeHtml(QRID_pickText(def, map)) + "</span>";
}
/* The data-uv-text id of V's text key, registered once per variant and key,
   so drawing a text again never grows UV_texts. */
function QRID_textId(V, key, def, map){
  if(!V.__qridTextId) V.__qridTextId = {};
  var id = V.__qridTextId[key];
  if(id === undefined){
    id = V.__qridTextId[key] = UV_texts.length;
    UV_texts.push({ def: def, map: map });
  }
  return id;
}
function QRID_relabelTexts(){
  try {
    if(!document.querySelectorAll) return;
    var els = document.querySelectorAll("[data-uv-text]");
    for(var i = 0; i < els.length; i++){
      var t = UV_texts[+els[i].getAttribute("data-uv-text")];
      if(t) els[i].textContent = QRID_pickText(t.def, t.map);
    }
  } catch(e){}
  for(var h = 0; h < UV_relabelHooks.length; h++){ try { UV_relabelHooks[h](); } catch(e){} }
}
/* Hooked once, by the first rule that shows a translated text. MLM runs its
   callbacks after it rewrites the page, and once at start-up; one already past
   start-up is caught by the relabel right after hooking. Without MLM on the
   page yet, try again once the page has loaded; without it then, the defaults
   stay. */
function QRID_watchLang(){
  if(UV_lang.hooked) return;
  var M = QRID_mlm();
  if(M && typeof M.onLangChanged === "function"){
    UV_lang.hooked = true;
    try { M.onLangChanged(QRID_relabelTexts); } catch(e){}
    QRID_relabelTexts();
    return;
  }
  if(!UV_lang.waiting && window.addEventListener){
    UV_lang.waiting = true;
    window.addEventListener("load", function(){ QRID_watchLang(); });
  }
}
/* Whether a pattern uses a \p{}/\P{}/\u{}/\x{}/\k<> escape that only works with the
   RegExp "u" flag — the browser compiles ID patterns WITHOUT it, so such a pattern
   enforces a different value set than the server's PCRE /u (F2, F2-BYPASS-01).
   Escaped-backslash pairs are stripped first so a literal-backslash pattern like
   "\\u{2}" is not misread (F2-OVERREJECT-02). Twin of usesUFlagEscape (php). */
function QRID_uFlagEscape(p){
  var d = String(p).replace(/\\\\/g, "");                  /* drop escaped-backslash pairs (parity) */
  /* The BRACE-LESS property form is the same split: PCRE reads \pL as a Unicode
     letter, this engine as the literal "pL", so both runtimes admitted the
     pattern and then disagreed about every value (M-1). */
  return /\\[pP][{A-Za-z]/.test(d) || /\\[ux]\{/.test(d) || d.indexOf("\\k<") !== -1;
}
/* PCRE syntax a browser reads as something else. \K \G \h \H \v \V \R \N \X \C
   \Q \E \z \g all compile here as identity escapes (or, for \v, a vertical tab)
   and mean something else to PCRE; [[:digit:]] is a POSIX class on the server
   and the class [[:digt] plus a literal "]" here. Both engines accept them and
   then classify the same value differently — the F2 split, one family wider
   (M-1). Twin of CheckCharacter::usesPcreOnlySyntax (php). */
function QRID_pcreOnly(p){
  var d = String(p).replace(/\\\\/g, "");                  /* drop escaped-backslash pairs (parity) */
  return /\\[KGhHvVRNXCQEzg]/.test(d) || /\[:\^?[a-z]+:\]/.test(d);
}
/* PCRE syntax the other dialect gates do not look for (VAL-5): a backtracking
   verb such as (*ACCEPT), a named back-reference \k'name' or \k{name}, an octal
   \o{...}, a reference \8 or \9, or a character-class range that starts or ends
   at \d, \w or \s ([\d-z]). PCRE runs the first three and refuses the last
   two; this engine refuses the first two and reads the others as other
   characters. Also what both engines run and read differently (review
   2026-11-13, VAL-5): a back-reference \1 to \7, which matches nothing here
   when its group took no part and fails in PCRE ((A)?\1B on "B"), and is an
   octal character to one engine where it is a reference to the other; \x
   without two hex digits (the letter x here, a control character to PCRE); \a
   and \e (those letters here, a bell and an escape character to PCRE); and \c
   without a letter after it. Twin of CheckCharacter::usesPcreVerbOrRef (php). */
function QRID_pcreVerbOrRef(p){
  var src = String(p);
  if(src.replace(/\\[\s\S]/g, "").indexOf("(*") !== -1) return true;   /* escaped characters dropped */
  var d = src.replace(/\\\\/g, "");                                       /* escaped-backslash pairs dropped */
  if(/\\k['{]|\\o\{|\\[1-9]|\\x(?![0-9A-Fa-f]{2})|\\[ae]|\\c(?![A-Za-z])/.test(d)) return true;
  return QRID_shorthandRange(d);
}
/* A quantifier where JavaScript allows none (review 2026-11-13, VAL-4): a
   possessive one (a "+" after a quantifier, as in [0-9]{2}+ or A?+), one on a
   lookbehind ((?<=A)+), on "^", "$", \b or \B, after a lazy quantifier, or
   with nothing before it. PCRE runs most of these and new RegExp throws, so
   the rule saved on the server, the field went unchecked while it was typed, a
   hard block never held, and the check after the save still filed findings.
   Run after the empty-class gate, so a "]" always closes a class here.
   Twin of CheckCharacter::usesJsRefusedQuantifier (php). */
function QRID_jsRefusedQuantifier(src){
  var p = String(src), n = p.length, groups = [], inClass = false, m;
  /* what stands before the current position: "none", "atom", "assert",
     "behind" (a lookbehind just closed), "quant" or "lazy" */
  var before = "none";
  for(var i = 0; i < n; i++){
    var c = p.charAt(i);
    if(inClass){
      if(c === "\\") i++;
      else if(c === "]"){ inClass = false; before = "atom"; }
      continue;
    }
    if(c === "\\"){
      var e = p.charAt(i + 1);
      i++;
      before = (e === "b" || e === "B") ? "assert" : "atom";
      continue;
    }
    if(c === "["){ inClass = true; continue; }
    if(c === "("){
      var look = false;
      m = /^\(\?(<[=!]|[:=!]|<[A-Za-z_][A-Za-z0-9_]*>)/.exec(p.slice(i));
      if(m){ look = (m[1] === "<=" || m[1] === "<!"); i += m[0].length - 1; }
      groups.push(look);
      before = "none";
      continue;
    }
    if(c === ")"){ before = groups.pop() ? "behind" : "atom"; continue; }
    if(c === "|"){ before = "none"; continue; }
    if(c === "^" || c === "$"){ before = "assert"; continue; }
    var q = (c === "*" || c === "+" || c === "?") ? 1 : 0;
    if(!q && c === "{" && (m = /^\{[0-9]+(?:,[0-9]*)?\}/.exec(p.slice(i)))) q = m[0].length;
    if(!q){ before = "atom"; continue; }                 /* a literal, a "." or a "{" that is not a quantifier */
    if(before === "quant" && c === "?"){ before = "lazy"; continue; }
    if(before !== "atom") return true;
    before = "quant";
    i += q - 1;
  }
  return false;
}
/* Whether a character class in d has a range that starts or ends at \d, \w or
   \s (or their capitals). A "-" first or last in the class, or escaped, is a
   literal. Twin of CheckCharacter::shorthandRange (php). */
function QRID_shorthandRange(d){
  var n = d.length;
  for(var i = 0; i < n; i++){
    if(d.charAt(i) === "\\"){ i++; continue; }
    if(d.charAt(i) !== "[") continue;
    var j = i + 1;
    if(j < n && d.charAt(j) === "^") j++;
    var first = j;
    if(j < n && d.charAt(j) === "]") j++;                 /* a "]" first is a literal */
    for(; j < n && d.charAt(j) !== "]"; j++){
      if(d.charAt(j) !== "\\") continue;
      if(j + 1 < n && "dDwWsS".indexOf(d.charAt(j + 1)) !== -1){
        if(j - 1 > first && d.charAt(j - 1) === "-" && d.charAt(j - 2) !== "\\") return true;
        if(j + 3 < n && d.charAt(j + 2) === "-" && d.charAt(j + 3) !== "]") return true;
      }
      j++;
    }
    i = j;
  }
  return false;
}
/* A "(?..." group form this engine cannot compile: inline flags, comments,
   atomic groups, conditionals and the PCRE named forms. PCRE compiles all of
   them, so the server accepted a rule the browser could not run — the field
   silently stopped being checked in front of the fielder while the post-save
   audit kept filing findings (M-2). Allow-list: "(?" must be followed by ":",
   "=", "!" or "<". Twin of CheckCharacter::usesNonJsGroup (php). */
function QRID_nonJsGroup(p){
  var d = String(p).replace(/\\[\s\S]/g, "");              /* drop escaped chars */
  return /\(\?([^:=!<]|$)/.test(d);
}
/* Conservative catastrophic-backtracking detector. Two stages, both at CONFIG
   time. Stage one rejects the EXPONENTIAL shapes: nested quantifiers AND any
   repetition of a group that can match the same text more than one way
   (alternation, optionals, or inner quantifiers) — so (a|aa)+, (a?)+ and
   ((a)|(aa))+ are refused, not only (a+)+ — collapsing inner groups layer by
   layer so nesting cannot hide the shape. Stage two (QRID_polyOverlap) rejects
   the POLYNOMIAL shapes stage one misses: two or more unbounded quantifiers over
   overlapping character classes with no mandatory separator between them
   (.*.*, [0-9]*[0-9]*, [A-Z]+[A-Z0-9]+), and three or more joined by separators
   the quantifier before each can also match (.*-.*-.*). PCRE2 auto-possessifies those and stays
   fast, but this browser engine backtracks and would freeze the tab, so they
   must be refused before they ever run. Genuinely linear shapes — disjoint
   adjacent classes ([A-Z]+[0-9]+) and a mandatory separator (.*x.*) — pass.
   Still a heuristic, not a proof: it over-rejects, and on the server the
   match-time PCRE-error guard remains the backstop for the bounded residue.
   Keep BYTE-IDENTICAL behavior with CheckCharacter::riskyPattern (php);
   tests/risky_*.{cjs,php} assert parity. */
function QRID_riskyPattern(src){
  if(Array.from(String(src)).length > QRID_MAX_PATTERN) return true;   /* QRID_gatePattern names the length itself */
  var s = QRID_riskyEscapes(String(src));                  /* each escape -> an atom of the same reach */
  s = s.replace(/\(\?(<?[=!]|:|<[A-Za-z_][A-Za-z0-9_]*>)/g, function(_m, kind){     /* (?: (?<name> -> plain ( (VAL-11) */
    return /[=!]$/.test(kind) ? "(" + QRID_RISKY_LOOK : "(";                           /* (?= (?! (?<= (?<! -> marked */
  });
  var slowBody = false;
  /* Whitespace is an explicit ASCII class, NOT \s: JS \s matches Unicode
     whitespace but PCRE \s (no /u) does not, so \s would classify differently
     across runtimes. The group check accepts a bounded quantifier ({n,m}/{n,})
     as the "repeating" token too, so nested bounded quantifiers like
     ([0-9]{1,20}){1,20} are caught, not only +/* nesting. Keep BYTE-IDENTICAL to
     CheckCharacter::riskyPattern (php); tests/risky_*.{cjs,php} assert parity. */
  for(;;){
    if(/[+*][ \t\n\r\f]*[*+{]/.test(s)) return true;                                        /* a++  a*+  a*{2} ...      */
    if(/\x01\{0,[0-9]+\}[ \t\n\r\f]*[*+{]/.test(s)) return true;                            /* (a|aa)+  (a?){2,20}      */
    if(/\([^()]*(?:[*+]|\{[0-9]+,[0-9]*\})[^()]*\)[ \t\n\r\f]*[*+{?]/.test(s)) return true; /* (…a+…)+  (…{1,20}…){1,20} */
    if(/\[[^\]]*\][ \t\n\r\f]*[*+][ \t\n\r\f]*[*+{]/.test(s)) return true;                  /* [0-9]+* style            */
    /* Collapse every innermost group to the token G (QRID_RISKY_GROUP), an
       atom that may match any character, since what the group matched is no
       longer known to the stages below. The quantifier written after G says
       how its length varies: none for a fixed body, "*" for a body with an
       unbounded quantifier, and {0,k-1} for a body of k possible lengths
       (alternation, optionals, bounded quantifiers). A repetition of the last
       two is caught by the rules above on the next pass: (a|aa)+ -> G{0,1}+.
       The tokens used to be the letters A and X*, which the stages below read
       as those letters: (\d) between two \d* looked like a separator no digit
       can match, and \d*(\d)\d*(\d)\d*(\d)\d*(\d)\d*Z took 6.8 s on 200 digits
       (VAL-2).
       A group with no quantifier and no "|" is its body: it is written out
       and read with the atoms around it. As one token it hid what it held, so
       (?:[A-Z]+[A-Z]{2,9}[A-Z]+[A-Z]{2,9}[A-Z]+)- passed while the same pattern
       without the group was refused (3.2 s on 511 letters, VALIDATE-11). The
       body of any other group, a lookaround's too, is judged by itself before
       it becomes a token. */
    var t = s.replace(/\(([^()]*)\)(?=([ \t\n\r\f]*[*+{?])?)/g, function(_m, body, quantified){
      var look = body.charAt(0) === QRID_RISKY_LOOK;
      if(look) body = body.slice(1);
      if(!look && quantified === undefined && body.indexOf("|") < 0) return body;
      if(QRID_polyOverlap(body)) slowBody = true;
      if(/[*+]|\{[0-9]+,\}/.test(body)) return QRID_RISKY_GROUP + "*";
      if(/[|?]|\{[0-9]+,[0-9]+\}/.test(body)) return QRID_RISKY_GROUP + "{0," + (QRID_groupChoices(body) - 1) + "}";
      return QRID_RISKY_GROUP;
    });
    if(slowBody) return true;
    if(t === s) break;
    s = t;
  }
  /* Stage two: the polynomial-overlap class the exponential rules miss. */
  if(QRID_polyOverlap(s)) return true;                                                       /* .*.*  [0-9]*[0-9]*  [A-Z]+[A-Z0-9]+ */
  return false;
}
/* Rewrite each escape as an atom that matches at least what it matches, so the
   stages below see its class (VAL-4). Deleting escapes, as before, dropped \w
   from a class body ([\w.]+_ read as [.]+_ and passed) and let a quantifier
   after \d or \. attach to the atom before it ([0-9]+\.[0-9]+ read as
   [0-9]+[0-9]+ and was refused). Outside a class: \d \w \s become their ASCII
   classes, \D \W \S and an escaped metacharacter become "." (any character),
   any other escaped symbol is that symbol, and \b \B and the other letter
   escapes are dropped. An escape that names one character is read as that
   character (VAL-2): \x42 and B are "B" (they were dropped and their
   digits read as the literals 4 and 2, so \x42*B*\x42*B*\x42*9 passed and took
   7.3 s on 200 letters), \t \n \r \f \v are a class of that one character,
   and \cX, \0, an octal character or a reference \1 to \9 is any character.
   Inside a class the members are added at the end of the body ("-" last, so it
   forms no range), a decoded letter or digit stays in place (so [\x41-\x5A] is
   still a range), and \D \W \S, an escaped "]" or an "any character" escape
   make the class match everything. Twin of CheckCharacter::riskyEscapes (php). */
var QRID_RISKY_ESCAPE_CLASS = { d: "0-9", w: "0-9A-Z_a-z", s: " \t\n\r\f" };
var QRID_RISKY_ESCAPE_CHAR = { t: "\t", n: "\n", r: "\r", f: "\f", v: "\x0B" };
var QRID_RISKY_GROUP = "\x01";              /* a collapsed group, in the stages of QRID_riskyPattern */
var QRID_RISKY_LOOK = "\x02";               /* the first character of a lookaround's body there */
var QRID_MAX_PATTERN = 512;                  /* characters of a pattern; twin of CheckCharacter::MAX_PATTERN (php) */
/* The pattern without the anchors it may carry: the closing "$" only when it
   is one. An escaped "\$" is a dollar sign of the ID, and cutting it left a
   lone backslash, "does not compile" (VALIDATE-6). Twin of
   CheckCharacter::patternBody (php). */
function QRID_patternBody(src){
  src = String(src).replace(/^\^/, "");
  var m = /(\\*)\$$/.exec(src);
  return m && m[1].length % 2 === 0 ? src.slice(0, -1) : src;
}
/* What the escape whose backslash is at src[i] matches: {len, kind, text}.
   kind "class" (text = class members), "char" (text = the one character),
   "any" (any character) or "none" (nothing: dropped).
   Twin of CheckCharacter::riskyEscapeAt (php). */
function QRID_riskyEscapeAt(src, i){
  var e = src.charAt(i + 1), len = 2;
  if(QRID_RISKY_ESCAPE_CLASS.hasOwnProperty(e)) return { len: 2, kind: "class", text: QRID_RISKY_ESCAPE_CLASS[e] };
  if(e === "D" || e === "W" || e === "S") return { len: 2, kind: "any", text: "" };
  if(QRID_RISKY_ESCAPE_CHAR.hasOwnProperty(e)) return { len: 2, kind: "char", text: QRID_RISKY_ESCAPE_CHAR[e] };
  if(e === "x" || e === "u"){
    var want = (e === "x") ? 2 : 4, hex = src.substr(i + 2, want);
    if(hex.length !== want || !/^[0-9A-Fa-f]+$/.test(hex)) return { len: 2, kind: "any", text: "" };
    var code = parseInt(hex, 16);
    if(code < 0x21 || code > 0x7E) return { len: 2 + want, kind: "any", text: "" };
    return { len: 2 + want, kind: "char", text: String.fromCharCode(code) };
  }
  if(e === "c") return { len: (i + 2 < src.length) ? 3 : 2, kind: "any", text: "" };
  if(e >= "0" && e <= "9"){
    while(i + len < src.length && src.charAt(i + len) >= "0" && src.charAt(i + len) <= "9") len++;
    return { len: len, kind: "any", text: "" };
  }
  if((e >= "A" && e <= "Z") || (e >= "a" && e <= "z")) return { len: 2, kind: "none", text: "" };
  return { len: 2, kind: "char", text: e };
}
function QRID_riskyEscapes(src){
  var out = "", n = src.length, i = 0, inCls = false, body = "", extra = "", dash = false, wide = false;
  while(i < n){
    var c = src.charAt(i);
    if(c === "\\" && i + 1 < n){
      var E = QRID_riskyEscapeAt(src, i), ch = E.text;
      i += E.len;
      if(inCls){
        if(E.kind === "class") extra += ch;
        else if(E.kind === "any") wide = true;
        else if(E.kind === "char"){
          if(/^[0-9A-Za-z]$/.test(ch)) body += ch;
          else if(ch === "]") wide = true;
          else if(ch === "-") dash = true;
          else extra += ch;
        }
      } else {
        if(E.kind === "class") out += "[" + ch + "]";
        else if(E.kind === "any") out += ".";
        else if(E.kind === "char"){
          if("^$.*+?()[]{}|\\".indexOf(ch) !== -1) out += ".";
          else if(ch < " ") out += "[" + ch + "]";
          else out += ch;
        }
      }
      continue;
    }
    i++;
    if(c === QRID_RISKY_GROUP){               /* the group token itself, written raw: any character */
      if(inCls) wide = true; else out += ".";
      continue;
    }
    if(inCls){
      if(c === "]"){ out += "[" + (wide ? "^" : "") + body + extra + (dash ? "-" : "") + "]"; inCls = false; }
      else body += c;
    }
    else if(c === "["){ inCls = true; body = ""; extra = ""; dash = false; wide = false; }
    else out += c;
  }
  if(inCls) out += "[" + body + extra + (dash ? "-" : "");   /* unterminated class: left as written */
  return out;
}
/* Reject two or more unbounded quantifiers (*, +, {n,}) whose atoms overlap with
   no mandatory atom pinning a split between them. Runs on `s` AFTER escape-strip,
   lookaround-unwrap, and the group-collapse loop (groups are already A / X*
   tokens, so two repeats of one collapsed group read as overlapping too). Assumes
   an ASCII pattern source. Twin of CheckCharacter::polynomialOverlap (php). */
function QRID_polyOverlap(s){
  var toks = QRID_tokenizePattern(s);
  for(var i=0;i<toks.length;i++){
    if(!toks[i].unbounded) continue;
    for(var j=i+1;j<toks.length;j++){
      if(toks[j].unbounded && QRID_classesOverlap(toks[i].cls, toks[j].cls)) return true;
      if(toks[j].mandatory) break;                     /* a must-match atom anchors the split point */
    }
  }
  /* Stage two-c (VAL-4): a must-match atom pins the split only when the
     unbounded quantifier before it cannot match it too. In .*-.*-.*-.*-.*X each
     "-" is also matched by ".", so on a run of dashes every placement is tried:
     one verdict on 200 dashes took 5.6 s in the browser. Follow a chain of
     unbounded quantifiers whose classes overlap, joined by atoms that may match
     nothing or that the quantifier before them also matches; three or more in
     one chain are refused. Two (.*x.*, at most n*n steps on the 512-character
     input cap) still pass. Twin of CheckCharacter::polynomialOverlap (php). */
  for(var u=0;u<toks.length;u++){
    if(!toks[u].unbounded) continue;
    var chain = 1, last = toks[u].cls;
    for(var v=u+1;v<toks.length;v++){
      if(toks[v].unbounded && QRID_classesOverlap(last, toks[v].cls)){
        if(++chain >= 3) return true;
        last = toks[v].cls;
        continue;
      }
      if(!toks[v].mandatory) continue;                                 /* may match nothing: does not pin */
      if(QRID_classesOverlap(last, toks[v].cls)) continue;             /* the quantifier before also matches it */
      break;                                                           /* a disjoint must-match atom pins the split */
    }
  }
  /* Stage two-b: the BOUNDED-quantifier chain (F1). A contiguous run of
     overlapping bounded repeats (A{1,20}A{1,20}…) backtracks with the factor
     count as the exponent — a browser tab freeze past ~5 factors, and this engine
     has no match-time guard the server's PCRE path has. Bound the product of
     per-factor match-length choices; a fixed atom (choices 1), an unbounded
     quantifier, or a disjoint class ends the run and anchors a split. A single
     quantifier (or the deliberate 3-factor residue) stays under the budget.
     Twin of CheckCharacter::polynomialOverlap stage two-b (php). */
  /* F1-1 fix: what ENDS a run is a genuine split point — an UNBOUNDED quantifier
     (stage two-a's territory) or a class DISJOINT from the run so far. A fixed/bare
     atom whose class OVERLAPS does NOT end the run (its char is fungible with the
     surrounding class, so it cannot pin a split — e.g. '…{1,20}[0-9]{1,20}…' with a
     lone [0-9] between must NOT reset the product); it bridges on with choices 1.
     Track the class FORWARD so a bridging chain (A, [AB], B) is measured whole. */
  /* An UNBOUNDED quantifier is a factor of the run too (VAL-2). It used to end
     the run, so [A-Z]*[A-Z]{1,30}[A-Z]{1,30}[A-Z]{1,30}[A-Z]{1,30}9 was a product
     of 810,000, under the budget, with the "*" in front of it not counted:
     19 s on 200 letters. Its factor is QRID_MAX_SINGLE_LEN, the most lengths it
     can take in a value this engine judges. Two of them with nothing bounded
     between (.*x.*, 262,144) still pass. */
  for(var a=0;a<toks.length;a++){
    var fa = toks[a].unbounded ? QRID_MAX_SINGLE_LEN : toks[a].choices;
    if(fa < 2) continue;                                               /* a run starts at a repeat */
    var prod = fa, prevCls = toks[a].cls;
    for(var b=a+1;b<toks.length;b++){
      if(!QRID_classesOverlap(prevCls, toks[b].cls)){
        if(toks[b].mandatory) break;                                   /* a DISJOINT must-match atom pins a split, ending the run */
        continue;                                                      /* one that may match nothing pins nothing */
      }
      var fb = toks[b].unbounded ? QRID_MAX_SINGLE_LEN : toks[b].choices;
      if(fb >= 2){ prod *= fb; if(prod > QRID_MAX_BACKTRACK_PRODUCT) return true; }
      prevCls = toks[b].cls;                                           /* overlapping fixed atom bridges on (does not pin) */
    }
  }
  return false;
}
/* How many lengths a collapsed group's body can take, at most: the product
   of its atoms' choices times its number of branches, capped just over the
   budget. An over-count only refuses more. Twin of CheckCharacter::groupChoices (php). */
function QRID_groupChoices(body){
  var toks = QRID_tokenizePattern(body), k = 1;
  for(var i = 0; i < toks.length && k <= QRID_MAX_BACKTRACK_PRODUCT; i++) k *= toks[i].choices;
  if(k <= QRID_MAX_BACKTRACK_PRODUCT) k *= body.replace(/\[[^\]]*\]/g, "").split("|").length;
  if(k > QRID_MAX_BACKTRACK_PRODUCT) k = QRID_MAX_BACKTRACK_PRODUCT + 1;
  return k < 2 ? 2 : k;
}
var QRID_MAX_BACKTRACK_PRODUCT = 1000000;   /* bounded-chain budget; twin of CheckCharacter::MAX_BACKTRACK_PRODUCT (php) */
/* Split a normalized pattern into atoms with their character set + quantifier
   facts. cls === null is "universal" (a '.', or a collapsed group token, treated
   as overlapping everything). unbounded = no upper limit (*, +, {n,}); mandatory
   = must consume >= 1 char (bare atom, +, {n>=1}). Twin of tokenizePattern (php). */
function QRID_tokenizePattern(s){
  var toks = [], n = s.length, i = 0;
  while(i < n){
    var c = s.charAt(i), cls = null;
    if(c === "."){ cls = null; i++; }
    else if(c === "["){
      var close = s.indexOf("]", i + 1);
      if(close === -1){ i++; continue; }               /* unterminated class: skip the '[' */
      cls = QRID_expandClass(s.slice(i + 1, close));
      i = close + 1;
    }
    else if(c === QRID_RISKY_GROUP){ cls = null; i++; }         /* a collapsed group: contents unknown */
    else if("^$*+?{}|()".indexOf(c) !== -1){ i++; continue; }   /* anchors / stray metachars: not atoms */
    else { cls = c; i++; }                                       /* a literal char */
    /* choices = the number of distinct match-lengths this atom can take (its
       backtracking slack): 1 for a bare atom or a fixed {n}, 2 for ?, (hi-lo+1)
       for {lo,hi}; an unbounded quantifier is handled by stage two-a. */
    var unbounded = false, mandatory = true, choices = 1;   /* a bare atom must match once */
    if(i < n){
      var q = s.charAt(i);
      if(q === "*"){ unbounded = true; mandatory = false; i++; }
      else if(q === "+"){ unbounded = true; mandatory = true; i++; }
      else if(q === "?"){ unbounded = false; mandatory = false; choices = 2; i++; }
      else if(q === "{"){
        var qc = s.indexOf("}", i + 1), mm;
        if(qc !== -1 && (mm = /^([0-9]*)(,?)([0-9]*)$/.exec(s.slice(i + 1, qc)))){
          var lo = mm[1] === "" ? 0 : parseInt(mm[1], 10);
          unbounded = (mm[2] === ",") && (mm[3] === "");   /* {n,} unbounded; {n} / {n,m} bounded */
          mandatory = lo >= 1;
          if(!unbounded){
            var hi = mm[3] === "" ? lo : parseInt(mm[3], 10);   /* {n} -> hi=lo (choices 1) */
            choices = hi - lo + 1;
            if(choices < 1) choices = 1;                        /* malformed {5,2}: JS rejects it anyway */
          }
          i = qc + 1;
        }
      }
    }
    toks.push({ cls: cls, unbounded: unbounded, mandatory: mandatory, choices: choices });
  }
  return toks;
}
/* Expand a bracket-class body to its literal ASCII members; null = universal. */
function QRID_expandClass(inner){
  if(inner === "") return "";                          /* matches nothing */
  if(inner.charAt(0) === "^") return null;             /* negated class: large -> universal */
  var out = "", len = inner.length, k = 0;
  while(k < len){
    if(k + 2 < len && inner.charAt(k + 1) === "-"){
      var lo = inner.charCodeAt(k), hi = inner.charCodeAt(k + 2);
      if(lo <= hi && hi - lo <= 255){
        for(var x = lo; x <= hi; x++) out += String.fromCharCode(x);
        k += 3; continue;
      }
    }
    out += inner.charAt(k); k++;
  }
  return out;
}
/* Do two character sets share a member? null = universal (overlaps all). */
function QRID_classesOverlap(a, b){
  if(a === null || b === null) return true;
  if(a === "" || b === "") return false;
  for(var k = 0; k < a.length; k++){
    if(b.indexOf(a.charAt(k)) !== -1) return true;
  }
  return false;
}
/* THE one place an ID pattern is admitted and compiled. Four gates, then
   compile: Python-only anchors, printable ASCII (the only subset the browser
   and PCRE provably agree on), u-flag-only escapes (F2), and catastrophic
   backtracking (F1). Returns {re, error}; exactly one of them is meaningful.

   Extracted because the identical chain lived in the single-field factory, the
   pooled factory and AnnotationRules::checkFragment — three copies that had to
   be edited together, and a rule with SEVERAL patterns would have made it five.
   Twin of CheckCharacter::gatePattern (php); the wording is asserted on by
   tests/config_notice_js.cjs and tests/dispatch_notice_js.cjs, so it must stay
   byte-identical across both runtimes. `label` names which alternate failed
   (empty for a single-pattern rule, so legacy messages are unchanged). */
function QRID_gatePattern(raw, label){
  /* Label placement matches the php twin, which reports "<name>: <message>"
     from checkFragment. The base sentences differ by audience (this one
     names the config KEY for an injector/browser reader, the server names
     "the format pattern" for a dialog reader) — that split predates
     alternates; what must not drift is which alternate is blamed. */
  var src = String(raw), pre = label ? label + ": " : "";
  if(/\\[AZ]/.test(src)){
    /* JS would silently treat \A / \Z as literal letters — a Python-only trap */
    return { re: null, error: pre + "idPattern" + " uses Python-only \\A or \\Z anchors; patterns are JavaScript " +
      "regex — use ^ and $ instead (anchors are optional anyway)." };
  }
  if(/[^\x20-\x7E]/.test(src)){
    /* the browser (UTF-16) and server (PCRE /u) only provably agree on ASCII */
    return { re: null, error: pre + "idPattern" + " must contain printable ASCII only — the browser and server " +
      "regex engines are only guaranteed to agree on that subset." };
  }
  if(QRID_nonJsGroup(src)){
    /* left to the compile step below this refused with a JavaScript syntax
       message the SERVER never produced — PCRE compiles (?i) and (?>...) — so a
       rule could pass the server gate and die here, stopping live checking
       while the post-save audit kept enforcing it (M-2) */
    return { re: null, error: pre + "idPattern" + " uses a group form JavaScript cannot compile — inline " +
      "flags ((?i) (?x) (?m) (?s)), comments ((?#...)), atomic groups ((?>...)), conditionals ((?(1)...)) " +
      "or the PCRE named forms ((?P...) (?'n'...)). Patterns are JavaScript regex: use (?:...) for a " +
      "plain group, (?=...) or (?!...) for lookahead, (?<=...) or (?<!...) for lookbehind, and " +
      "(?<name>...) for a named group." };
  }
  if(QRID_uFlagEscape(src)){
    /* \p{}, \P{}, \u{}, \x{}, \k<> only work with JS's "u" flag; the browser
       compiles ID patterns WITHOUT it (so \p reads as literal "p" and \x{41} as
       x{41}) while the server matches with /u — they disagree (F2, F2-BYPASS-01). */
    return { re: null, error: pre + "idPattern" + " uses a Unicode-property, code-point or named escape (\\p{...}, " +
      "\\P{...}, \\u{...}, \\x{...} or \\k<...>) that only works with JavaScript's \"u\" flag — the " +
      "browser compiles ID patterns without it, so the value would validate differently in the " +
      "browser and on the server. Use explicit character classes such as [A-Z] or [0-9] instead." };
  }
  if(QRID_pcreOnly(src)){
    /* same split as \p{...}, one family wider: both engines compile these and
       then read them differently, so the value would validate in one runtime
       and not the other (M-1) */
    return { re: null, error: pre + "idPattern" + " uses PCRE-only syntax (\\K, \\G, \\h, \\v, \\R, \\N, " +
      "\\X, \\C, \\Q...\\E, \\g, \\z or a POSIX class such as [[:digit:]]) that a browser reads as an " +
      "ordinary character, so the value would validate differently in the browser and on the server. " +
      "Use explicit character classes such as [A-Z] or [0-9] instead." };
  }
  if(QRID_pcreVerbOrRef(src)){
    return { re: null, error: pre + "idPattern" + " uses PCRE syntax that a browser cannot run or reads as " +
      "other characters: a verb such as (*ACCEPT), a named back-reference \\k'name' or \\k{name}, an octal " +
      "\\o{...}, a back-reference \\1 to \\9, \\x without two hex digits, \\a, \\e, \\c without a letter, or a " +
      "class range that starts or ends at \\d, \\w or \\s, such as " +
      "[\\d-z]. Use explicit character classes such as [A-Z] or [0-9] instead." };
  }
  if(/\[\^?\]/.test(src.replace(/\\[\s\S]/g, "a"))){          /* an escape is a member: [\d\s] is not empty (VALIDATE-6) */
    /* "[]" is a compile error to PCRE and an empty class — one that can never
       match — here, so the server refused the rule for a reason this side would
       never have reached (M-2) */
    return { re: null, error: pre + "idPattern" + " contains an empty character class (\"[]\" or \"[^]\"). " +
      "PCRE refuses it and JavaScript compiles it to a class that can never match, so the pattern would " +
      "behave differently in the browser and on the server — write out the characters the class should " +
      "contain." };
  }
  if(QRID_newPcreQuantifier(src)){
    /* "{,n}" and quantifiers with spaces ("{2, 3}") are literal text here and
       to PCRE2 before 10.43, and quantifiers from 10.43 on (bundled with PHP
       8.4): a server upgrade would silently split the two runtimes. Twin of
       gatePattern (php). */
    return { re: null, error: pre + "idPattern" + " uses \"{,n}\" or a quantifier with spaces such as " +
      "\"{2, 3}\". JavaScript reads these as literal text, PCRE before 10.43 does too, and PCRE 10.43 and " +
      "later (PHP 8.4) read them as quantifiers, so the pattern would behave differently in the browser and " +
      "on some servers. Write {0,n} or {2,3} without spaces, or escape the brace (\\{) for the literal text." };
  }
  if(Array.from(src).length > QRID_MAX_PATTERN){
    return { re: null, error: pre + "idPattern" + " is " + Array.from(src).length + " characters long; a pattern can have at most " +
      QRID_MAX_PATTERN + ". Shorten it: a class such as [A-F] for single letters, or one entry of \"alternates\" for each ID format." };
  }
  if(QRID_riskyPattern(src)){
    return { re: null, error: pre + "idPattern" + " looks catastrophically backtracking (nested quantifiers, a " +
      "repeated ambiguous group, overlapping unbounded quantifiers, or a long run of overlapping " +
      "bounded quantifiers — e.g. (a+)+, (a|aa)+, .*.* / [0-9]*[0-9]*, .*-.*-.*, or " +
      "A{1,20}A{1,20}A{1,20}A{1,20}A{1,20}). Rewrite it so no ambiguous group repeats, no two " +
      "unbounded quantifiers overlap, and no long run of bounded quantifiers shares a character class." };
  }
  if(QRID_jsRefusedQuantifier(src)){
    /* after the catastrophic gate, which already refuses a++ and a*+ */
    return { re: null, error: pre + "idPattern" + " has a quantifier where JavaScript allows none: a possessive " +
      "quantifier (a \"+\" after another quantifier, as in [0-9]{2}+ or A?+), a quantifier on a lookbehind " +
      "such as (?<=A)+, on ^, $, \\b or \\B, after a lazy quantifier, or with nothing before it. PCRE runs " +
      "these and a browser refuses the whole pattern, so the field would not be checked while it is typed. " +
      "Remove the extra quantifier." };
  }
  try {
    return { re: new RegExp("^(?:" + QRID_patternBody(src) + ")$"), error: "" };
  } catch(e){
    return { re: null, error: pre + "idPattern" + " is not a valid JavaScript regex: " + e.message +
      " (Python-only syntax like (?P<name>...) or inline flags is not supported)." };
  }
}
/* Every rule is a LIST of accepted ID formats, each with its own pattern and its
   own check algorithm (or "none"). A rule written the old way — one scalar
   algorithm, one scalar idPattern — normalizes to a ONE-ELEMENT list, so every
   consumer below runs exactly one loop and there is no second code path to keep
   in step. Pure normalization: no gates, no compilation, total. The gates live
   in the factories (QRID_gatePattern per alternate) and, authoritatively, in
   AnnotationRules::checkFragment.

   `lengths` is null when the alternate does not declare its own; the pooled
   factory then hands it the rule-level idLengths/idMinLen..idMaxLen set, which
   is what makes a legacy rule byte-identical to today.

   Twin of CheckCharacter::alternatesOf (php). */
function QRID_altName(alt, i){ return alt.label ? alt.label : "alternate " + (i + 1); }
/* The non-alphanumeric characters a pattern matches LITERALLY - its
   separators, such as the "-" in FC[1-9]-[0-9]{4} - which pooled cleaning must
   therefore keep. Regex syntax is not a literal: the comma of a {n,m}
   quantifier and the ":", "=", "!", "<", ">" and group name of a "(?..."
   prefix used to be read as separators. An escaped separator is literal too:
   "\:" and "\x3A" both match ":". Twin of CheckCharacter::patternLiterals
   (php). */
/* A brace group of digits, commas and spaces is a quantifier only to PCRE2
   10.43+ when it has an empty minimum ("{,n}") or white space. Twin of
   CheckCharacter::usesNewPcreQuantifier (php). */
function QRID_newPcreQuantifier(src){
  var groups = String(src).replace(/\\[\s\S]/g, "").match(/\{[0-9 ,]*\}/g) || [];
  for(var i = 0; i < groups.length; i++){
    if(/^\{ *,/.test(groups[i])) return true;
    if(groups[i].indexOf(" ") >= 0 && /[0-9]/.test(groups[i])) return true;
  }
  return false;
}

function QRID_patternLiterals(pattern){
  var pat = String(pattern), meta = "\\^$.|?*+()[]{}", out = "", m;
  for(var i = 0; i < pat.length; i++){
    var pc = pat.charAt(i);
    if(pc === "\\"){
      i++;
      if(i >= pat.length) continue;
      var ec = pat.charAt(i), hx = null;
      if(ec === "x") hx = /^[0-9A-Fa-f]{2}/.exec(pat.slice(i + 1));
      else if(ec === "u") hx = /^[0-9A-Fa-f]{4}/.exec(pat.slice(i + 1));
      if(hx){
        i += hx[0].length;
        ec = String.fromCharCode(Math.min(parseInt(hx[0], 16), 0x7F));  /* only printable ASCII is kept below */
      } else if(/[A-Za-z0-9]/.test(ec)){
        continue;                               /* \d, \w, \b ... are not text */
      }
      if(ec >= " " && ec <= "~" && !/[A-Za-z0-9]/.test(ec) && out.indexOf(ec) < 0) out += ec;
      continue;
    }
    if(pc === "{" && (m = /^\{\d+(,\d*)?\}/.exec(pat.slice(i)))){
      i += m[0].length - 1;                     /* a quantifier, not text */
      continue;
    }
    if(pc === "(" && pat.charAt(i + 1) === "?" &&
       (m = /^\(\?(?:<[A-Za-z_][A-Za-z0-9_]*>|<=|<!|[:=!])/.exec(pat.slice(i)))){
      i += m[0].length - 1;                     /* a group prefix, not text */
      continue;
    }
    if(meta.indexOf(pc) < 0 && !/[A-Za-z0-9]/.test(pc) && out.indexOf(pc) < 0) out += pc;
  }
  return out;
}

function QRID_alternatesOf(cfg){
  var raw = cfg.alternates;
  function bad(msg){ return { list: [], error: msg }; }
  /* The rule-level scalars are read as regex sources and algorithm names by
     every consumer below. The php twin returns null (an unconfigurable rule)
     when one of them is not text rather than throwing on it (L-1); refuse the
     same shapes here so the two channels still agree about what is a rule. */
  var ALT_SCALARS = ["algorithm", "source", "strip"];        /* also valid per entry */
  var SCALARS = ALT_SCALARS.concat(["idPattern"]);
  for(var ri = 0; ri < SCALARS.length; ri++){
    var rk = SCALARS[ri];
    if(cfg[rk] !== undefined && cfg[rk] !== null && typeof cfg[rk] !== "string"){
      return bad("\"" + rk + "\" must be text.");
    }
  }
  if(raw === undefined || raw === null || raw === ""){
    return { list: [{ label: "", pattern: (cfg.idPattern || null), algorithm: cfg.algorithm,
                      source: cfg.source, strip: cfg.strip, lengths: null }], error: "" };
  }
  if(!(raw instanceof Array) || !raw.length){
    return bad("alternates must be a non-empty LIST of formats, e.g. " +
      "[{\"pattern\":\"FC[1-9]-[0-9]{4}\",\"algorithm\":\"none\",\"lengths\":[8]}]. " +
      "A JSON object is not accepted: the browser and the server order its keys differently.");
  }
  if(raw.length > QRID_MAX_ALTERNATES){
    return bad("alternates lists " + raw.length + " formats — at most " + QRID_MAX_ALTERNATES +
      " are supported. More ID families than that in one field is usually a sign they belong in separate fields.");
  }
  var list = [];
  for(var i = 0; i < raw.length; i++){
    var a = raw[i], nm = "alternates entry " + (i + 1);
    if(!a || typeof a !== "object" || a instanceof Array) return bad(nm + " must be an object with a \"pattern\".");
    if(typeof a.pattern !== "string" || a.pattern === ""){
      /* a pattern-less alternate matches everything, so in declaration order it
         would swallow every token and silently kill the alternates after it */
      return bad(nm + " needs a non-empty \"pattern\" — an alternate without one would accept " +
        "every value and the alternates after it would never be reached.");
    }
    if(a.label !== undefined && a.label !== null && a.label !== ""){
      if(typeof a.label !== "string" || a.label.length > QRID_MAX_ALT_LABEL ||
         /[^\x20-\x7E]/.test(a.label)){
        return bad(nm + " has a \"label\" that is not printable ASCII of at most " +
          QRID_MAX_ALT_LABEL + " characters.");
      }
    }
    for(var si = 0; si < ALT_SCALARS.length; si++){
      var sk = ALT_SCALARS[si];
      if(a[sk] !== undefined && a[sk] !== null && typeof a[sk] !== "string"){
        return bad(nm + " has a \"" + sk + "\" that is not text.");
      }
    }
    var lens = null;
    if(a.lengths !== undefined && a.lengths !== null){
      if(!(a.lengths instanceof Array) || !a.lengths.length ||
         !a.lengths.every(function(x){ return typeof x === "number" && isFinite(x) && x > 0 && x % 1 === 0; })){
        return bad(nm + " has \"lengths\" that is not a list of positive whole numbers, e.g. [8].");
      }
      var seen = {};
      lens = [];
      a.lengths.forEach(function(x){ var n = x | 0; if(!seen[n]){ seen[n] = 1; lens.push(n); } });
      lens.sort(function(x, y){ return x - y; });
    }
    list.push({ label: (a.label || ""), pattern: a.pattern,
                algorithm: (a.algorithm === undefined || a.algorithm === null || a.algorithm === "")
                  ? cfg.algorithm : a.algorithm,
                source: (a.source === undefined || a.source === null || a.source === "")
                  ? cfg.source : a.source,
                strip: (a.strip === undefined || a.strip === null) ? cfg.strip : a.strip,
                lengths: lens });
  }
  return { list: list, error: "" };
}
/* Can any declared member length be built by adding TWO OR MORE of the declared
   lengths together? If so one token can span several real members and still
   verify, so a mis-scan is reported as a clean ID — the failure the pooled
   parser's structural guarantee exists to make impossible.

   Returns null when the set is safe, else {target, parts} naming one witness
   decomposition so the designer is told which lengths collide.

   Supersedes the pairwise test this replaces, which only ever compared TWO
   lengths and therefore accepted [4,12] even though 12 = 4+4+4 — a valid 4-char
   member plus eight characters of scan debris read back as one verified
   12-character ID with zero junk. Unbounded-coin reachability, O(maxLen x |U|).
   Twin of CheckCharacter::swallowSum (php); keep the witness identical, because
   both runtimes print it. */
function QRID_swallowSum(LENS){
  var i, L, s, maxL = 0;
  for(i = 0; i < LENS.length; i++) if(LENS[i] > maxL) maxL = LENS[i];
  /* rep1[s] = s is the sum of ONE OR MORE declared lengths; via[s] = a length
     used in that sum, so a witness can be reconstructed. */
  var rep1 = new Array(maxL + 1), via = new Array(maxL + 1);
  for(s = 0; s <= maxL; s++){ rep1[s] = false; via[s] = 0; }
  for(s = 1; s <= maxL; s++){
    for(i = 0; i < LENS.length; i++){
      L = LENS[i];
      if(L > s) break;                          /* ascending — twin of the php break */
      if(L === s || rep1[s - L]){ rep1[s] = true; via[s] = L; break; }
    }
  }
  /* L is a sum of >= 2 lengths iff some SHORTER declared length leaves a
     remainder that is itself a sum of one or more. */
  for(i = 0; i < LENS.length; i++){
    L = LENS[i];
    for(var j = 0; j < LENS.length; j++){
      var first = LENS[j];
      if(first >= L) break;
      if(!rep1[L - first]) continue;
      var parts = [first], rest = L - first;
      while(rest > 0){ parts.push(via[rest]); rest -= via[rest]; }
      return { target: L, parts: parts };
    }
  }
  return null;
}
var QRID_MAX_SINGLE_LEN = 512;    /* one ID field: refuse to validate absurd input */
var QRID_MAX_POOLED_LEN = 4096;   /* pooled field: cap total scanned length        */
/* Length in CODE POINTS — the unit parse() and CheckCharacter::pooledParse
   (mb_strlen) both compare against the scan cap. The field handler compared
   String.length, which counts UTF-16 units, so an astral value near the cap made
   the browser announce "too long to scan" for a field the parser and the server
   both still read — findings on a field the fielder was told was not checked
   (L-5). The UTF-16 count is an upper bound on this one, so the exact walk is
   only paid when it could change the answer. */
function QRID_codePointLen(v){
  var s = String(v);
  if(!/[\uD800-\uDBFF]/.test(s)) return s.length;         /* no surrogate pair possible */
  return s.length - (s.match(/[\uD800-\uDBFF][\uDC00-\uDFFF]/g) || []).length;
}
/* Rule-config work caps — mirror php/CheckCharacter.php MAX_* constants (the
   server rejects the same limits at settings-save time and treats them as
   unconfigurable at audit time); keep the values in sync. */
var QRID_MAX_ID_LEN      = 64;    /* longest single ID/member the parser considers */
var QRID_MAX_LEN_CHOICES = 32;    /* most candidate lengths a pooled rule may declare */
var QRID_MAX_ALTERNATES  = 8;     /* most ID formats one rule may accept          */
var QRID_MAX_ALT_LABEL   = 40;    /* an alternate's display name (reaches innerHTML) */
var QRID_MAX_EXPECTED    = 9999;
var QRID_MAX_KEEP        = 64;
/* One pooled parse costs about (scanned length) x |PAIRS| x (member length)
   "character operations"; this budget bounds that product for EVERY legal
   config, so an expensive rule shrinks its scan cap instead of freezing the
   tab. Default rules keep the full QRID_MAX_POOLED_LEN.

   The unit is nominal, not literal: one step is a substr, a regex test and -
   whenever the pattern does not reject first - a full normalize + source +
   check-character computation, which measures around an order of magnitude
   above a character comparison. What that buys, measured at each config's own
   cap (php 8.3, one pooled field, one save):

     legacy 8..15, no pattern      cap 4096   ~195 ms   <- worst admitted
     legacy 8..14 (the default)    cap 4096   ~160 ms
     legacy 8..14 + a pattern      cap 4096   ~130 ms
     legacy exact [9]              cap 4096    ~30 ms
     alternates x8 over 15..22     cap 2840    ~31 ms
     the four-family example       cap 4096    ~25 ms

   Read the first two rows before trusting the constant: QRID_MAX_POOLED_LEN,
   not this budget, is what binds a pattern-less legacy rule, and it bound it at
   2,000,000 as well - so lowering the budget did NOT move the worst case, and
   the earlier "~300 ms before, ~75 ms after" reading of these numbers was wrong
   (M-3). What the lower budget does bound is the wide tail, where the cap
   really does fall: alternates x8 above, and 32 candidate pairs over 64-char
   members dropping from 976 to the 256 floor. The multi-format rule this
   feature exists for is an order of magnitude cheaper than the legacy default
   it sits beside, because each alternate's pattern rejects before any check
   character is computed - which is also the fix for an expensive legacy rule:
   give it a format pattern. Keep in sync with php/CheckCharacter.php
   POOLED_WORK_BUDGET. */
var QRID_POOLED_WORK_BUDGET = 500000;
/* How long after the last keystroke before validating (change/blur validate
   immediately). Bounds per-keystroke work on slow machines (PER-002). */
var QRID_DEBOUNCE_MS = 150;
function QRID_debounced(fn){
  if (typeof setTimeout !== "function") return fn;
  var timer = null;
  var wrapped = function(){
    if (timer !== null) clearTimeout(timer);
    timer = setTimeout(function(){ timer = null; fn(); }, QRID_DEBOUNCE_MS);
  };
  wrapped.cancel = function(){ if (timer !== null){ clearTimeout(timer); timer = null; } };
  return wrapped;
}
/* Best-effort visible label for a field; falls back to the internal field
   name. Used so save-block dialogs and announcements speak the language of the
   FORM, not the data dictionary (A11Y-001).
   REDCap renders the label as <label id="label-<field>"> on data entry forms
   and surveys alike, and points the input's aria-labelledby at it; both are
   asked before the row's cells. The row is the last resort, and its FIRST
   .labelrc cell is not the label on a survey with question numbers: that cell
   is the empty number column, so the dialog named "block_hard" to the
   respondent. Empty cells are skipped. */
var QRID_LABEL_MAX = 80;
/* A label on one line, at most QRID_LABEL_MAX characters, with "…" where it
   was cut (REQUIRED-13). */
function QRID_shortLabel(t){
  t = String(t).replace(/\s+/g, " ").trim();
  return t.length > QRID_LABEL_MAX ? t.slice(0, QRID_LABEL_MAX - 1).replace(/[\s\uD800-\uDBFF]+$/, "") + "…" : t;
}
function QRID_fieldLabel(input, fieldName){
  function text(el){
    var t = el && el.textContent ? el.textContent : "";
    /* REDCap puts the field's icons in a cell of the label (.rc-field-icons):
       the Missing Data Code "M" button and, once it has been opened, its menu
       ("Mark field as:", "[Clear value]", each code). Their text is not the
       label; the save dialog named "Reason for change Mark field as:[Clear
       value]Unknown (UNK)" (live run 2026-10-30, LIVE-D3). */
    if(t && el.querySelectorAll){
      var icons = el.querySelectorAll(".rc-field-icons, .requiredlabel");   /* and REDCap's "* must provide value" (REQUIRED-16) */
      for(var k = 0; k < icons.length; k++){
        var it = icons[k].textContent || "";
        var at = it ? t.indexOf(it) : -1;
        if(at >= 0) t = t.slice(0, at) + " " + t.slice(at + it.length);
      }
    }
    return QRID_shortLabel(t);
  }
  try {
    var t = input.getAttribute && input.getAttribute("aria-label");
    if (t && t.replace(/\s+/g, "").length) return QRID_shortLabel(t);
    if (document.getElementById) {
      t = text(document.getElementById("label-" + fieldName));
      if (t) return t;
      var ids = (input.getAttribute && input.getAttribute("aria-labelledby")) || "";
      ids = ids.split(/\s+/);
      for (var i = 0; i < ids.length; i++) {
        t = ids[i] ? text(document.getElementById(ids[i])) : "";
        if (t) return t;
      }
    }
    if (input.labels && input.labels.length) {
      t = text(input.labels[0]);
      if (t) return t;
    }
    var row = input.closest ? input.closest("tr") : null;
    if (row && row.querySelectorAll) {
      var cells = row.querySelectorAll("td.labelrc, .labelrc");
      for (var c = 0; c < cells.length; c++) {
        t = text(cells[c]);
        if (t) return t;
      }
    } else if (row && row.querySelector) {
      t = text(row.querySelector("td.labelrc, .labelrc"));
      if (t) return t;
    }
  } catch(e){}
  return fieldName;
}
/* The label a save dialog names a field by, read when the dialog opens. Read
   once when the field was bound, it stayed in the page's first language after
   Multi-Language Management switched it, and in the base language whenever
   the engine bound before MLM's first pass (it always does: the engine runs at
   the top of the page). A plain guard object carries the element to read it
   from; the label read at bind time is kept for when no element answers. */
function QRID_guardLabel(el){
  var name = el.__qridFieldName;
  var src = el.__qridLabelEl || (el.getAttribute ? el : null);
  if(src){
    var t = QRID_fieldLabel(src, name);
    if(t && t !== name) return t;
  }
  return el.__qridFieldLabel || name;
}
/* Stable, selector-safe id for a field's status region (aria-describedby). */
function QRID_msgId(fieldName){
  return "uvalidate-msg-" + String(fieldName).replace(/[^A-Za-z0-9_-]/g, "_");
}
/* Safe field lookup (no CSS-selector string building — field names with
   special characters cannot break it). Shared by both factories. */
function QRID_findField(name){
  var els = document.getElementsByName ? document.getElementsByName(name) : [];
  for(var i = 0; i < els.length; i++){
    var tag = (els[i].tagName || "").toLowerCase();
    if(tag === "input" || tag === "textarea") return els[i];
  }
  return null;
}
/* Anchor element for a field of ANY input type — where the constraint/required
   modes hang their status region and save block. Unlike QRID_findField (ID
   fields are always <input>/<textarea>), this also returns a <select> (dropdown)
   or the hidden mirror <input> REDCap keeps for radio/yes-no/true-false, and
   falls back to a radio/checkbox input as a last resort. The field's own VALUE
   is read separately via QRID_WHEN.readRef, which knows the same conventions. */
/* The elements of one name. Each getElementsByName walks the whole page, so
   while the rules bind, which asks for about five names a field, and while the
   save guard judges its items, which asks for two, the names of the page are
   read once (QRID_namesPass): a form with 2,000 required fields took over a
   second to open, and a save as long again (REQUIRED-6). The engine adds
   nothing that has a name, so the list stays right to the end of a pass. */
var QRID_named = null, QRID_namesDepth = 0;
function QRID_namesOpen(){ if(QRID_namesDepth++ === 0) QRID_named = null; }
function QRID_namesClose(){ if(QRID_namesDepth > 0 && --QRID_namesDepth === 0) QRID_named = null; }
function QRID_namesPass(fn){
  QRID_namesOpen();
  try { return fn(); } finally { QRID_namesClose(); }
}
function QRID_byName(name){
  if(!document.getElementsByName) return [];
  if(QRID_namesDepth < 1 || typeof document.querySelectorAll !== "function") return document.getElementsByName(name);
  if(!QRID_named){
    var els = document.querySelectorAll("[name]"), list = Object.create(null);
    for(var i = 0; i < els.length; i++){
      var n = els[i].getAttribute ? els[i].getAttribute("name") : els[i].name;
      if(n) (list[n] = list[n] || []).push(els[i]);
    }
    QRID_named = els.length ? list : null;
    if(!QRID_named) return document.getElementsByName(name);
  }
  return QRID_named[name] || [];
}
function QRID_findAnchor(name){
  var els = QRID_byName(name);
  var fallback = null;
  /* A REDCap field may have a hidden mirror before its visible select. */
  for(var si = 0; si < els.length; si++){
    if((els[si].tagName || "").toLowerCase() === "select") return els[si];
  }
  for(var i = 0; i < els.length; i++){
    var tag = (els[i].tagName || "").toLowerCase();
    if(tag === "select" || tag === "textarea") return els[i];
    if(tag === "input"){
      var ty = (els[i].type || "").toLowerCase();
      if(ty !== "radio" && ty !== "checkbox") return els[i]; /* text / hidden radio mirror */
      if(!fallback) fallback = els[i];
    }
  }
  return fallback;
}
/* The anchor of a field of any type REDCap renders, as {el, checkbox}, or
   null while the page has none. Every type but a checkbox has an element of
   the field's own name (QRID_findAnchor). A checkbox has none: its anchor is
   the input of its first option, __chk__<field>_RC_<code>, for the codes
   given (in their order) and then the codes of the boxes REDCap draws (name
   __chkn__<field>, id id-__chk__<field>_RC_<code>), else the first box
   itself. Its name is the option's, so the anchor keeps its field in
   __qridAnchorOf (QRID_setModeState reads it). */
function QRID_fieldAnchor(name, codes){
  var el = QRID_findAnchor(name);
  if(el) return { el: el, checkbox: false };
  if(!document.getElementsByName) return null;
  var list = codes ? codes.slice() : [];
  var boxes = document.getElementsByName("__chkn__" + name);
  var pre = "id-__chk__" + name + "_RC_";
  for(var b = 0; b < boxes.length; b++){
    var id = String(boxes[b].id || "");
    if(id.indexOf(pre) === 0) list.push(id.slice(pre.length));
  }
  for(var i = 0; i < list.length && !el; i++){
    var els = document.getElementsByName("__chk__" + name + "_RC_" + list[i]);
    if(els.length) el = els[0];
  }
  if(!el && boxes.length) el = boxes[0];
  if(!el) return null;
  el.__qridAnchorOf = name;
  return { el: el, checkbox: true };
}
/* Where "Cannot save yet" puts the focus for a field's guard item. The anchor
   of a radio or checkbox field is a hidden mirror that cannot take it, so the
   focus stayed on the page body (CHO-9): the field's checked option, else its
   first option on show. A dropdown with REDCap's autocomplete takes it in the
   text box. Any other field takes it on the anchor itself. */
function QRID_focusTarget(input, fieldName){
  if(typeof document === "undefined") return input;
  if((input && input.tagName || "").toLowerCase() === "select"){
    var ac = document.getElementById ? document.getElementById("rc-ac-input_" + fieldName) : null;
    return ac || input;
  }
  if(!document.getElementsByName) return input;
  var opts = [], els, i;
  els = document.getElementsByName(fieldName + "___radio");
  for(i = 0; i < els.length; i++) opts.push(els[i]);
  els = document.getElementsByName("__chkn__" + fieldName);
  for(i = 0; i < els.length; i++) opts.push(els[i]);
  for(i = 0; i < opts.length; i++) if(opts[i].checked) return opts[i];
  for(i = 0; i < opts.length; i++){
    var row = opts[i].parentNode;
    if(!(row && (row.__qridHidden || (row.style && row.style.display === "none")))) return opts[i];
  }
  return input;
}
/* Whether the person cannot change the field on this page (REQ-2). @READONLY
   leaves the anchor of a radio, yes/no, true/false or checkbox field enabled,
   because that anchor is the hidden mirror REDCap keeps, and disables the
   options the person clicks instead. On an autocomplete dropdown it locks the
   text box that stands in for the select. Every factory asks this one test
   when it binds, and the save guard asks it again at save, because REDCap may
   apply @READONLY after the engine bound the field. codes: the checkbox codes
   whose visible boxes (id-__chk__<field>_RC_<code>) count, when known. Each
   control is asked QRID_cannotEdit, so what the write-once lock itself made
   read-only or disabled does not count. */
function QRID_fieldLocked(anchor, fieldName, codes){
  if(!anchor) return false;
  if(QRID_cannotEdit(anchor)) return true;
  if(!document.getElementsByName) return false;
  var seen = 0, locked = 0, els, i;
  function count(el){ seen++; if(QRID_cannotEdit(el)) locked++; }
  els = QRID_byName(fieldName + "___radio");
  for(i = 0; i < els.length; i++) count(els[i]);
  els = QRID_byName("__chkn__" + fieldName);
  for(i = 0; i < els.length; i++) count(els[i]);
  for(i = 0; codes && document.getElementById && i < codes.length; i++){
    var box = document.getElementById("id-__chk__" + fieldName + "_RC_" + codes[i]);
    if(box) count(box);
  }
  if(seen > 0 && locked === seen) return true;
  var ac = document.getElementById ? document.getElementById("rc-ac-input_" + fieldName) : null;
  return !!(ac && QRID_cannotEdit(ac));
}
/* Whether a field's anchor is a box the person types in: a textarea, or an
   input that is not a box to tick and not the input that carries a radio's
   answer. That input is told by the buttons named <field>___radio beside it,
   never by its type: REDCap 17 draws it as <input type="text"> hidden by a
   style, older versions as type="hidden" (CHO-2). The lookups ask this
   before they count typing in a "with" or "when" field. */
function QRID_typedAnchor(el, fieldName){
  if(!el) return false;
  var tag = (el.tagName || "").toLowerCase();
  if(tag === "textarea") return true;
  if(tag !== "input") return false;
  var ty = (el.type || "").toLowerCase();
  if(ty === "hidden" || ty === "radio" || ty === "checkbox") return false;
  return !(document.getElementsByName && document.getElementsByName(fieldName + "___radio").length);
}
/* Whether REDCap hides the field from the person (REQ-1): branching logic
   that is false, or @HIDDEN, sets display:none on the field's row
   (#<field>-tr). The walk starts above the anchor, which is itself hidden for
   a radio's mirror input, and stops at the field's row, so an embedded field
   ({field} in another field's label) is judged by the row it sits in now,
   and a page container REDCap hides while it loads is never read. With no
   row found the field counts as shown. A checkbox's anchor sits in its own
   option's row (QRID_fieldAnchor), which @UVCHOICES hides while that option
   is hidden and unticked, so the walk starts above the option's row. */
function QRID_fieldHidden(anchor){
  var el = anchor ? anchor.parentNode : null;
  if(el && anchor.__qridAnchorOf && !((el.tagName || "").toLowerCase() === "tr" && /-tr$/.test(el.id || ""))) el = el.parentNode;
  var gcs = (typeof window !== "undefined" && typeof window.getComputedStyle === "function") ? window.getComputedStyle : null;
  var path = [];
  while(el && el.nodeType === 1){
    path.push(el);
    if((el.tagName || "").toLowerCase() === "tr" && /-tr$/.test(el.id || "")) break;
    el = el.parentNode;
  }
  if(!el || el.nodeType !== 1) return false;
  for(var i = 0; i < path.length; i++){
    var p = path[i];
    if(p.style && p.style.display === "none") return true;
    if(gcs){ try { if(gcs(p).display === "none") return true; } catch(e){} }
  }
  return false;
}
/* REDCap shows and hides rows in doBranching(), which fires no DOM event. A
   factory whose notice depends on whether its row is shown subscribes here and
   runs again after each call, and once more when a fade has had time to end.
   $probe, when given, reads what $fn needs from the page (whether a row is
   shown). Every probe runs before any $fn: a pass that read one row's
   computed style, wrote its notice and went on to the next row made the
   browser work the styles out again for each field, on every doBranching()
   call (REQ-7). */
var QRID_BRANCHING = { fns: [], probes: [], armed: false, timer: null };
/* Run the __qridProbe of each entry that has one: it reads what the entry's
   check needs from the page, before any check of the pass writes (REQUIRED-6). */
function QRID_probeAll(list){
  for(var i = 0; i < list.length; i++){
    if(list[i] && typeof list[i].__qridProbe === "function"){ try { list[i].__qridProbe(); } catch(e){} }
  }
}
var QRID_BRANCHING_SETTLE_MS = 450;
function QRID_onBranching(fn, probe){
  QRID_BRANCHING.fns.push(fn);
  if(typeof probe === "function") QRID_BRANCHING.probes.push(probe);
  if(QRID_BRANCHING.armed) return;
  QRID_BRANCHING.armed = true;
  function run(){
    QRID_WHEN.inPass(function(){
      var i;
      for(i = 0; i < QRID_BRANCHING.probes.length; i++){ try { QRID_BRANCHING.probes[i](); } catch(e){} }
      for(i = 0; i < QRID_BRANCHING.fns.length; i++){ try { QRID_BRANCHING.fns[i](); } catch(e2){} }
    });
  }
  function wrap(){
    var orig = window.doBranching;
    if(typeof orig !== "function") return false;
    if(orig.__qridBranching) return true;
    var wrapped = function(){
      var r = orig.apply(this, arguments);
      run();
      if(QRID_BRANCHING.timer) clearTimeout(QRID_BRANCHING.timer);
      QRID_BRANCHING.timer = setTimeout(function(){ QRID_BRANCHING.timer = null; run(); }, QRID_BRANCHING_SETTLE_MS);
      return r;
    };
    wrapped.__qridBranching = true;
    window.doBranching = wrapped;
    return true;
  }
  var wrapped = wrap();
  if(document.readyState === "complete") return;
  if(!wrapped && document.readyState === "loading" && typeof document.addEventListener === "function"){
    document.addEventListener("DOMContentLoaded", wrap);
  }
  /* REDCap moves an embedded field ({field} in a label) out of its own hidden
     row after the rules bound, and no event says so: the page is judged once
     more when it has loaded (REQUIRED-17). */
  if(typeof window.addEventListener === "function") window.addEventListener("load", function(){
    if(!wrapped) wrap();
    setTimeout(run, QRID_BRANCHING_SETTLE_MS);
  });
}
/* ---- "when" conditions: parser/evaluator twins (module feature) ------------
   A rule may carry {when: "[specimen_type]='2'"} — the rule then validates
   only while the condition is true. php/Logic.php is the NORMATIVE dialect
   spec (grammar, resolution, comparison semantics, caps, error wording); keep
   this block behavior-identical to it. tests/when_js.cjs and
   tests/when_php.php drive both runtimes against the shared
   tests/when_fixture.json, so any drift fails CI.
   AST: ["or",[...]] | ["and",[...]] | ["not",x] | ["cmp",op,lhs,rhs]
        (a comparison that names its unit holds it last: ["cmp",op,lhs,rhs,"day"])
        | ["const",bool];
   operands: ["ref",field,codeOrNull] | ["lit",string].
   A "const" node is never produced by the parser here — the server folds
   comparisons it will not send values for (Logic::fold in php/Logic.php) and
   ships the result as a prebuilt AST, so no record value reaches the page. */
var QRID_WHEN_MAX_LEN = 500, QRID_WHEN_MAX_REFS = 20, QRID_WHEN_MAX_DEPTH = 10;
/* Arithmetic (the parse option arith): at most this many + - * /, unary
   minus and abs() in one condition, and the date functions whose refusal
   points to @UVWINDOW. Twins of Logic::MAX_ARITH_OPS and Logic::DATE_FUNCTIONS. */
var QRID_WHEN_MAX_ARITH_OPS = 32;
var QRID_WHEN_DATE_FUNCTIONS = ["datediff", "year", "month", "day", "today", "now", "adddays", "addhours", "addminutes"];
var QRID_WHEN_NUM_RE = /^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)$/;
/* A date, a date with a time to the minute or to the second, and such a time
   alone, as REDCap stores them: two of one family compare at the part both
   hold (QRID_whenSharedLength). Twin of Logic::WHEN_RE. */
var QRID_WHEN_DATE_RE = /^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}(?: [0-9]{2}:[0-9]{2}(?::[0-9]{2})?)?|[0-9]{2}:[0-9]{2}(?::[0-9]{2})?)$/;
/* The length of each such form and its family. Twin of Logic::WHEN_LENGTHS. */
var QRID_WHEN_DATE_LENGTHS = { 5: "time", 8: "time", 10: "date", 16: "date", 19: "date" };
/* The units a comparison can name after "by", and how many characters of a
   value of each family they keep. Twin of Logic::WHEN_UNITS. */
var QRID_WHEN_UNITS = Object.create(null);   /* no inherited keys: "constructor" is not a unit */
QRID_WHEN_UNITS.year = { date: 4 }; QRID_WHEN_UNITS.month = { date: 7 }; QRID_WHEN_UNITS.day = { date: 10 };
QRID_WHEN_UNITS.hour = { date: 13, time: 2 }; QRID_WHEN_UNITS.minute = { date: 16, time: 5 }; QRID_WHEN_UNITS.second = { date: 19, time: 8 };
/* s without its trailing zeros. An index scan: /0+$/ is retried from every
   zero of a long run inside a typed number, which is quadratic. */
function QRID_trimZerosRight(s){
  var j = s.length;
  while(j > 0 && s.charCodeAt(j - 1) === 48) j--;
  return j === s.length ? s : s.slice(0, j);
}
/* The verdict an ORDERED comparison (< > <= >=) yields when it has NO ANSWER,
   i.e. an operand is blank so there is nothing to order. Twins of
   Logic::BLANK_PASSES / Logic::BLANK_INERT — see that docblock for why the two
   roles settle it in opposite directions. An @UVASSERT test reads no answer as
   "not a violation"; a "when" gate reads it as "cannot say the rule applies". */
var QRID_BLANK_PASSES = true;
var QRID_BLANK_INERT  = false;
/* The text mode of a test with "exact": true, passed where the rule's
   caseSensitive flag goes: = and <> compare character for character. Twin of
   Logic::EXACT. */
var QRID_WHEN_EXACT = "exact";
/* The ordered operators. A field marked with a Missing Data Code has no answer
   to them, as a blank has none (AST-10). Twin of Logic::ORDERED_OPS. */
var QRID_WHEN_ORDERED = { "<": true, ">": true, "<=": true, ">=": true };

function QRID_whenErr(msg){ return { ok: false, error: msg }; }

/* Parse one condition -> {ok:true, ast} | {ok:false, error}. Error strings are
   subject-less predicates so callers can prefix 'the "when" condition '. */
/* Extended operands are emitted only by the permission-aware server compiler. */
function QRID_temporalMultiply(a,b){
  if(!QRID_WHEN_NUM_RE.test(a)||!QRID_WHEN_NUM_RE.test(b)) return null;
  var negative=(a.charAt(0)==='-')!==(b.charAt(0)==='-'),scale=0;
  var parts=[a,b].map(function(v){v=v.replace(/^[+-]/,'');var p=v.split('.');scale+=(p[1]||'').length;return v.replace('.','').replace(/^0+/,'');});
  a=parts[0];b=parts[1];if(a.length+b.length>4096)return null;if(!a||!b)return '0';
  var v=QRID_temporalProduct(a,b);if(scale){if(v.length<scale+1)v='0'.repeat(scale+1-v.length)+v;v=v.slice(0,-scale)+'.'+v.slice(-scale);v=QRID_trimZerosRight(v).replace(/\.$/,'');}
  return (negative?'-':'')+v;
}
/* Base 10^w limbs of a digit string, least significant first. Twin of ExactDecimal::toLimbs.
   Character codes, not Number(slice): the slices cost twice as much. */
function QRID_toLimbs(d,w){
  var out=[];for(var e=d.length;e>0;e-=w){var v=0;for(var i=Math.max(0,e-w);i<e;i++)v=v*10+d.charCodeAt(i)-48;out.push(v);}
  return out;
}
/* Canonical digits of least-significant-first limbs: no leading zeros, '0' for zero. */
function QRID_fromLimbs(l,w){var pad=Math.pow(10,w),i=l.length-1;while(i>0&&l[i]===0)i--;var s=String(l[i]);for(i--;i>=0;i--)s+=String(pad+l[i]).slice(1);return s;}
/* |a| * |b| over non-empty digit strings without leading zeros, in 7-digit limbs.
   The digit-at-a-time loop cost 85-130 ms per keystroke for an average of long
   values (wargame P6). Each row is carried as it goes, so every step stays below
   10^14 + 2*10^7 and a double holds it exactly. Twin of ExactDecimal::product. */
function QRID_temporalProduct(a,b){
  if(a.length<b.length){var t=a;a=b;b=t;}
  var x=QRID_toLimbs(a,7),y=QRID_toLimbs(b,7),out=new Array(x.length+y.length).fill(0);
  for(var j=0;j<y.length;j++){
    var yj=y[j],carry=0,v;if(!yj)continue;
    for(var i=0;i<x.length;i++){v=out[i+j]+x[i]*yj+carry;carry=Math.floor(v/1e7);out[i+j]=v-carry*1e7;}
    for(var k=j+x.length;carry;k++){v=out[k]+carry;carry=Math.floor(v/1e7);out[k]=v-carry*1e7;}
  }
  return QRID_fromLimbs(out,7);
}
/* x/1 against y/n needs one multiplication, not two. Twin of TemporalLogic::scaled. */
function QRID_temporalScaled(numerator,denominator){
  if(denominator!=='1')return QRID_temporalMultiply(numerator,denominator);
  return typeof numerator==='string'&&QRID_WHEN_NUM_RE.test(numerator)&&numerator.length<=4096?numerator:null;
}
/* True when every value is a decimal of at most 4096 characters after the comparison
   trim, which is all minimum and maximum need. Twin of ExactDecimal::check. */
function QRID_temporalNumbers(values){
  for(var i=0;i<values.length;i++){
    if(typeof values[i]==='object')return false;var v=QRID_whenTrim(values[i]);if(!QRID_WHEN_NUM_RE.test(v)||v.length>4096)return false;
  }
  return true;
}
/* Exact sum, the same value and the same 4,096-character limit as ExactDecimal::sum.
   The running total stays in 7-digit limbs with a sign, so each value is read once:
   adding digit strings rebuilt the total per value, 0.5-8 ms per 4,000-digit member
   on every keystroke (wargame P6). The limit is checked after each value on the
   canonical total at the scale reached so far, as the PHP twin checks its string. */
function QRID_temporalSum(values){
  function trim(l){while(l.length>1&&l[l.length-1]===0)l.pop();return l;}
  function cmp(a,b){if(a.length!==b.length)return a.length<b.length?-1:1;for(var k=a.length-1;k>=0;k--)if(a[k]!==b[k])return a[k]<b[k]?-1:1;return 0;}
  function add(a,b){if(a.length<b.length){var t=a;a=b;b=t;}var out=[],carry=0,v;for(var k=0;k<a.length;k++){v=a[k]+(b[k]||0)+carry;carry=v>=1e7?1:0;out.push(v-carry*1e7);}if(carry)out.push(1);return out;}
  function sub(a,b){var out=[],borrow=0,v;for(var k=0;k<a.length;k++){v=a[k]-(b[k]||0)-borrow;borrow=v<0?1:0;out.push(v+borrow*1e7);}return trim(out);}   /* |a| >= |b| */
  function shift(a,k){   /* a * 10^k */
    if(a.length===1&&!a[0])return a;var m=Math.pow(10,k%7),out=[],carry=0,v;
    for(var i=0;i<Math.floor(k/7);i++)out.push(0);
    for(i=0;i<a.length;i++){v=a[i]*m+carry;carry=Math.floor(v/1e7);out.push(v-carry*1e7);}
    if(carry)out.push(carry);return out;
  }
  function limbs(v,start,pad){   /* the digits of v from start, point skipped, then pad zeros */
    var out=[],limb=0,mul=Math.pow(10,pad%7),i,c;
    for(i=0;i<Math.floor(pad/7);i++)out.push(0);
    /* Read v in place: a concatenated copy made every charCodeAt a slow lookup. */
    for(i=v.length-1;i>=start;i--){c=v.charCodeAt(i);if(c===46)continue;limb+=(c-48)*mul;mul*=10;if(mul===1e7){out.push(limb);limb=0;mul=1;}}
    if(mul!==1)out.push(limb);   /* v holds a digit, so out is never empty */
    return trim(out);
  }
  var total=[0],negative=false,scale=0;
  for(var i=0;i<values.length;i++){
    /* QRID_whenCompare's trim set (twin of ExactDecimal::sum): the wider PHP default
       summed "9\v" as 9 and then lost every min/max comparison as text. */
    if(typeof values[i]==='object')return null;var v=QRID_whenTrim(values[i]);if(!QRID_WHEN_NUM_RE.test(v)||v.length>4096)return null;
    var neg=v[0]==='-',start=neg||v[0]==='+'?1:0,point=v.indexOf('.'),fraction=point<0?0:v.length-point-1,target=Math.max(scale,fraction);
    if(target>scale)total=shift(total,target-scale);
    var x=limbs(v,start,target-fraction);scale=target;
    if(x.length>1||x[0]){
      if(neg===negative)total=add(total,x);
      else{var c=cmp(total,x);if(!c){total=[0];negative=false;}else if(c>0)total=sub(total,x);else{total=sub(x,total);negative=neg;}}
    }
    var top=total[total.length-1];   /* a zero value still widens the scale, so it is checked too */if((total.length-1)*7+String(top).length+(negative?1:0)>4096)return null;
  }
  var sum=QRID_fromLimbs(total,7);if(scale){while(sum.length<scale+1)sum='0'+sum;sum=sum.slice(0,-scale)+'.'+sum.slice(-scale);sum=QRID_trimZerosRight(sum).replace(/\.$/,'');}
  sum=sum.replace(/^0+/,'');if(!sum||sum[0]==='.')sum='0'+sum;return (negative&&sum!=='0'?'-':'')+sum;
}
/* Exact rationals for arithmetic in a condition (the parse option arith). Twins of
   ExactDecimal::rational, arith, ratCompare and compare. A rational is
   {state:"ok", numerator, denominator}: canonical decimals, the denominator above
   zero, so a comparison cross-multiplies without a sign check. A result past 4,096
   digits is {state:"limit"}; a division by zero is {state:"none"}. No float is
   involved and nothing is reduced. */
function QRID_ratOf(v){
  if(typeof v==='object'||!QRID_WHEN_NUM_RE.test(QRID_whenTrim(v)))return {state:'invalid'};
  var s=QRID_temporalSum([v]);return s===null?{state:'limit'}:{state:'ok',numerator:s,denominator:'1'};
}
/* -v for a canonical decimal; zero has no sign. */
function QRID_decimalNegate(v){ return v==='0'?'0':(v.charAt(0)==='-'?v.slice(1):'-'+v); }
/* op over rationals: + - * / take x and y, "neg" and "abs" take x. */
function QRID_ratArith(op,x,y){
  function ratio(n,d){return n===null||d===null?{state:'limit'}:{state:'ok',numerator:n,denominator:d};}
  function scale(v,d){return d==='1'?v:QRID_temporalMultiply(v,d);}   /* a whole number's denominator needs no product */
  function over(values,d){var s=QRID_temporalSum(values);return s===null?{state:'limit'}:{state:'ok',numerator:s,denominator:d};}
  if(op==='neg')return ratio(QRID_decimalNegate(x.numerator),x.denominator);
  if(op==='abs')return ratio(x.numerator.replace(/^-/,''),x.denominator);
  if(!y)return {state:'invalid'};
  if(op==='-'){y={numerator:QRID_decimalNegate(y.numerator),denominator:y.denominator};op='+';}
  if(op==='+'){
    if(x.denominator===y.denominator)return over([x.numerator,y.numerator],x.denominator);
    var a=scale(x.numerator,y.denominator),b=scale(y.numerator,x.denominator),d=scale(x.denominator,y.denominator);
    return a===null||b===null||d===null?{state:'limit'}:over([a,b],d);
  }
  if(op==='*')return ratio(QRID_temporalMultiply(x.numerator,y.numerator),scale(x.denominator,y.denominator));
  if(op==='/'){
    if(y.numerator==='0')return {state:'none'};
    /* x/y = (xn*yd)/(xd*|yn|): the sign of yn moves to the numerator */
    var n=scale(x.numerator,y.denominator),dd=scale(x.denominator,y.numerator.replace(/^-/,''));
    if(n!==null&&y.numerator.charAt(0)==='-')n=QRID_decimalNegate(n);
    return ratio(n,dd);
  }
  return {state:'invalid'};
}
/* -1, 0 or 1 as rational x is below, equal to or above y; null past 4,096 digits. */
function QRID_ratCompare(x,y){
  var a=y.denominator==='1'?x.numerator:QRID_temporalMultiply(x.numerator,y.denominator);
  var b=x.denominator==='1'?y.numerator:QRID_temporalMultiply(y.numerator,x.denominator);
  return a===null||b===null?null:QRID_decimalCompare(a,b);
}
/* -1, 0 or 1 as decimal a is below, equal to or above decimal b. "-0" and "0.00" are 0. */
function QRID_decimalCompare(a,b){
  var s=[a,b].map(function(v){
    var neg=v.charAt(0)==='-',p=v.replace(/^[+-]/,'').split('.'),i=0,whole=p[0],frac=p.length>1?p[1]:'';
    while(i<whole.length&&whole.charCodeAt(i)===48)i++;whole=whole.slice(i);frac=QRID_trimZerosRight(frac);
    return [whole===''&&frac===''?false:neg,whole,frac];
  });
  if(s[0][0]!==s[1][0])return s[0][0]?-1:1;
  var c=s[0][1].length===s[1][1].length?(s[0][1]<s[1][1]?-1:(s[0][1]>s[1][1]?1:0)):(s[0][1].length<s[1][1].length?-1:1);
  if(c===0){var w=Math.max(s[0][2].length,s[1][2].length),fa=s[0][2]+'0'.repeat(w-s[0][2].length),fb=s[1][2]+'0'.repeat(w-s[1][2].length);c=fa<fb?-1:(fa>fb?1:0);}
  return s[0][0]?-c:c;
}
function QRID_temporalDate(value,type,format){
  if(typeof value!=='string'||!['date','datetime','datetime_seconds'].includes(type)||!['ymd','dmy','mdy'].includes(format))return null;
  var pattern=format==='ymd'?'(\\d{4})[-/](\\d{2})[-/](\\d{2})':'(\\d{2})[-/](\\d{2})[-/](\\d{4})';
  if(type!=='date')pattern+=' (\\d{2}):(\\d{2})'+(type==='datetime_seconds'?':(\\d{2})':'');
  var m=new RegExp('^'+pattern+'$').exec(value);if(!m||m[0].length!==value.length)return null;
  var y=Number(format==='ymd'?m[1]:m[3]),mo=Number(format==='dmy'?m[2]:(format==='mdy'?m[1]:m[2])),d=Number(format==='ymd'?m[3]:(format==='dmy'?m[1]:m[2]));
  var h=type==='date'?0:Number(m[4]),mi=type==='date'?0:Number(m[5]),se=type==='datetime_seconds'?Number(m[6]):0;
  if(y<1||mo<1||mo>12||d<1||h>23||mi>59||se>59)return null;
  var date=new Date(0);date.setUTCFullYear(y,mo-1,d);date.setUTCHours(h,mi,se,0);if(date.getUTCMonth()!==mo-1||date.getUTCDate()!==d)return null;
  var canonical=date.toISOString().slice(0,19).replace('T',' ');
  return {date:type==='date'?'date':'datetime',value:type==='date'?canonical.slice(0,10):canonical,seconds:date.getTime()/1000};
}
/* Blank exactly as QRID_whenCompare sees it: empty after trimming space, tab, CR, LF. */
function QRID_temporalBlank(v){ return v!==null&&typeof v!=='object'&&QRID_whenTrim(v)===''; }
/* raw: read a field as the form shows it. Only a "date" node asks for that (it
   parses the value with the field's own format); anywhere else a comparison sees
   a date as REDCap stores it (read.logicValue), as QRID_whenOperandVal does.
   ordered: the value is compared with < > <= or >=, where a live field that
   holds a Missing Data Code has no answer and is read as a blank
   (QRID_whenCodeCompared; a saved one is baked in as a blank by
   TemporalRules::compile, ASSERT-6). */
function QRID_temporalValue(op,read,raw,ordered){
  if(op[0]==='lit')return op[1];if(op[0]==='unknown')return null;
  if(op[0]==='ref'){var rv=read(op[1],op[2]);if(ordered===true&&op[2]==null&&typeof read.isMissing==='function'&&read.isMissing(rv))return '';return (!raw&&op[2]==null&&typeof read.logicValue==='function')?read.logicValue(op[1],rv):rv;}
  if(op[0]==='guard'){
    /* the match key as REDCap stores it, as the server saved it into the guard */
    for(var g=0;g<op[1].length;g++){var gv=read(op[1][g][0],null);if(typeof read.logicValue==='function')gv=read.logicValue(op[1][g][0],gv);if(String(gv)!==op[1][g][1])return null;}
    return QRID_temporalValue(op[2],read,raw,ordered);
  }
  if(op[0]==='date'){
    var dv=QRID_temporalValue(op[3],read,true,ordered);if(dv===null||typeof dv==='object')return null;
    /* A saved blank is a RESOLVED answer ("not entered yet"), not an unknown: it
       takes the caller's blank polarity, as a legacy comparison does. Twin of
       TemporalLogic::value. */
    if(QRID_temporalBlank(dv))return '';
    /* a value to the minute is compared as one: the 00 seconds were never in it */
    var dt=QRID_temporalDate(dv,op[1],op[2]);if(dt!==null&&op[1]==='datetime')dt.value=dt.value.slice(0,16);return dt;
  }
  if(op[0]==='elapsed'){
    var a=QRID_temporalValue(op[2],read,raw,ordered),b=QRID_temporalValue(op[3],read,raw,ordered),units=Object.create(null);
    units.days=86400;units.hours=3600;units.minutes=60;units.seconds=1;   /* no inherited keys: "constructor" is not a unit */
    if(a===null||b===null)return null;
    if(a===''||b==='')return '';   /* elapsed from/to a date not entered yet is itself blank */
    if(!a||!b||!a.date||a.date!==b.date||!units[op[1]]||(a.date==='date'&&op[1]!=='days'))return null;
    return {numerator:String(b.seconds-a.seconds),denominator:String(units[op[1]])};
  }
  if(op[0]==='set'||op[0]==='aggregate'){
    /* a live member: a Missing Data Code was not entered, and a decimal comma is read
       with it (9,5 as 9.5), as the server's resolver reads saved members (RT-E1, RT-E7) */
    var values=op[2].map(function(x){
      var v=QRID_temporalValue(x,read,raw,ordered);
      if(op[0]==='aggregate'&&x[0]==='ref'&&x[2]==null&&typeof v==='string'){
        if(typeof read.isMissing==='function'&&read.isMissing(v))return '';
        if(typeof read.arithComma==='function'&&read.arithComma(x[1])){var n=QRID_deltaNumber(v,true);if(typeof n==='string'&&n!=='')return n;}
      }
      return v;
    });if(values.includes(null))return null;
    if(op[0]==='set')return {set:op[1],values:values};var k=op[1];if(k==='count')return String(values.length);if(k==='exists')return values.length?'1':'0';
    /* a value of spaces is blank to every comparison, so it is no value here either (wargame C6) */
    values=values.filter(function(v){return !QRID_temporalBlank(v);});if(k==='populated-count')return String(values.length);if(k==='distinct-count')return String(new Set(values.map(String)).size);
    if(!values.length)return null;
    /* minimum/maximum check each value; the sum of long ones may not fit (wargame P7) */
    var sum=k==='minimum'||k==='maximum'?(QRID_temporalNumbers(values)?'':null):QRID_temporalSum(values);if(sum===null)return null;if(k==='sum')return sum;if(k==='average')return {numerator:sum,denominator:String(values.length)};
    var best=values[0];values.forEach(function(v){if(QRID_whenCompare(k==='minimum'?'<':'>',v,best,true,false))best=v;});return best;
  }
  return null;
}
/* A lookup equality "same:FOLD:MARK" as [fold, mark], or null. Twin of TemporalLogic::sameFlags. */
function QRID_sameFlags(op){
  if(op==='identical')return [false,null];
  var p=String(op).split(':');
  if(p.length!==3||p[0]!=='same'||(p[1]!=='fold'&&p[1]!=='exact')||['text','point','comma'].indexOf(p[2])<0)return null;
  return [p[1]==='fold',p[2]==='text'?null:p[2]];
}
/* unit: the part the comparison names ("by day"), or nothing. Two typed dates compare at the
   part both types hold, as two saved values do. Twin of TemporalLogic::compare. */
function QRID_temporalCompare(op,a,b,blank,cs,mixed,unit){
  if(a===null||b===null)return null;
  if(op==='identical'||String(op).slice(0,5)==='same:'){var f=QRID_sameFlags(op);return f!==null&&typeof a!=='object'&&typeof b!=='object'?QRID_lookupKey(a,f[0],f[1])===QRID_lookupKey(b,f[0],f[1]):null;}
  if((a&&a.set)||(b&&b.set)){
    if(a.set&&b.set)return null;var left=!!a.set,set=left?a:b;if(!set.values.length)return null;var and=set.set==='all',unknown=false;
    for(var i=0;i<set.values.length;i++){var r=QRID_temporalCompare(op,left?set.values[i]:a,left?b:set.values[i],blank,cs,mixed,unit);if(r===null)unknown=true;else if(r!==and)return !and;}return unknown?null:and;
  }
  if((a&&a.date)||(b&&b.date)){
    if(QRID_temporalBlank(a)||QRID_temporalBlank(b))return QRID_whenCompare(op,typeof a==='object'?a.value:'',typeof b==='object'?b.value:'',blank,cs,mixed);
    if(!a.date||!b.date)return null;return QRID_whenCompare(op,a.value,b.value,blank,cs,mixed,unit);
  }
  if(typeof a==='object'||typeof b==='object'){
    if(typeof a!=='object')a=QRID_whenTrim(a);if(typeof b!=='object')b=QRID_whenTrim(b);
    /* Blank against an average or elapsed time: absence, not an unknown. */
    if(a===''||b==='')return QRID_whenCompare(op,typeof a==='object'&&a.numerator!==undefined?a.numerator:'',typeof b==='object'&&b.numerator!==undefined?b.numerator:'',blank,cs,mixed);
    a=typeof a==='object'?a:{numerator:String(a),denominator:'1'};b=typeof b==='object'?b:{numerator:String(b),denominator:'1'};
    if(a.numerator===undefined||b.numerator===undefined)return null;
    var x=QRID_temporalScaled(a.numerator,b.denominator),y=QRID_temporalScaled(b.numerator,a.denominator);if(x===null||y===null)return null;a=x;b=y;
  }
  return QRID_whenCompare(op,String(a),String(b),blank,cs,mixed,unit);
}
/* mixed: what an ordered comparison of a number with a text yields, false at the
   top and flipped at each "not" (AST-7). Twin of TemporalLogic::evaluate. */
function QRID_temporalEvaluate(ast,read,blank,cs,mixed){
  mixed=mixed===true;
  if(ast[0]==='temporal')return QRID_temporalEvaluate(ast[1],read,blank,cs,mixed);
  if(ast[0]==='const')return !!ast[1];if(ast[0]==='unknown')return null;
  if(ast[0]==='not'){var n=QRID_temporalEvaluate(ast[1],read,!blank,cs,!mixed);return n===null?null:!n;}
  if(ast[0]==='and'||ast[0]==='or'){
    var and=ast[0]==='and',unknown=false;for(var i=0;i<ast[1].length;i++){var r=QRID_temporalEvaluate(ast[1][i],read,blank,cs,mixed);if(r===null)unknown=true;else if(r!==and)return !and;}return unknown?null:and;
  }
  if(ast[0]==='cmp'){
    if(ast[2][0]==='arith'||ast[3][0]==='arith')return QRID_temporalArithCompare(ast,read,blank,mixed);
    var ordered=QRID_WHEN_ORDERED[ast[1]]===true;
    return QRID_temporalCompare(ast[1],QRID_temporalValue(ast[2],read,false,ordered),QRID_temporalValue(ast[3],read,false,ordered),blank,cs,mixed,ast[4]);
  }
  return null;
}
/* A comparison with arithmetic on a side over a compiled tree: blank when an
   operand has no answer, null when one is unknown, mixed past the digit limit
   for a test and null for a gate (the page reads it as QRID_whenArithCompare
   does). Twin of
   TemporalLogic::arithCompare, which reports the limit as a rule problem. */
function QRID_temporalArithCompare(ast,read,blank,mixed){
  var x=QRID_temporalNumber(ast[2],read),y=QRID_temporalNumber(ast[3],read),bad=QRID_ratJoin([x,y]);
  /* past the digit limit: a test fails it (mixed), a gate does not know (RT-S4) */
  var limit=read.limitUnknown===true?null:mixed;
  if(bad!==null)return bad.state==='none'?blank:(bad.state==='limit'?limit:null);
  var c=QRID_ratCompare(x,y);if(c===null)return limit;
  return QRID_ratOrder(ast[1],c);
}
/* An operand of an arithmetic comparison as a rational, {state:"none"|"limit"},
   or null when it is unknown. A live [field] is read as QRID_whenArithLeaf reads
   it; a saved value as QRID_arithNumber; an average its fraction; a set or a
   date is unknown. Twin of TemporalLogic::rationalOf. */
function QRID_temporalNumber(op,read){
  if(op[0]==='arith'){
    var kids=[];for(var i=0;i<op[2].length;i++)kids.push(QRID_temporalNumber(op[2][i],read));
    var bad=QRID_ratJoin(kids);if(bad!==null)return bad.state==='unknown'?null:bad;
    return QRID_ratStep(op[1],kids);
  }
  if(op[0]==='ref'){
    var rv=read(op[1],op[2]);
    if(op[2]!=null)return QRID_checkboxCoded(op[1],read)?{state:'none'}:QRID_arithNumber(rv==='1'?'1':'0',false);
    if(typeof rv!=='string')return {state:'none'};
    if(typeof read.isMissing==='function'&&read.isMissing(rv))return {state:'none'};
    return QRID_arithNumber(rv,typeof read.arithComma==='function'&&read.arithComma(op[1]));
  }
  if(op[0]==='guard'){
    for(var g=0;g<op[1].length;g++){var gv=read(op[1][g][0],null);if(typeof read.logicValue==='function')gv=read.logicValue(op[1][g][0],gv);if(String(gv)!==op[1][g][1])return null;}
    return QRID_temporalNumber(op[2],read);
  }
  var v=QRID_temporalValue(op,read);
  if(v===null)return null;
  if(typeof v==='object'){
    if(v.set||v.date||v.numerator===undefined||v.denominator===undefined)return null;
    var n=QRID_arithNumber(v.numerator,false),d=QRID_arithNumber(v.denominator,false),b2=QRID_ratJoin([n,d]);
    return b2!==null?b2:QRID_ratStep('/',[n,d]);
  }
  return QRID_arithNumber(String(v),false);
}

/* ---- @UVWINDOW date helpers. Twins of TemporalValue::family / canonical /
   format and TemporalLogic::windowVerdict; tests/window_fixture.json drives both
   runtimes (tests/window_php.php, tests/window_js.cjs). */
var QRID_WINDOW_UNITS=Object.create(null);   /* no inherited keys: "constructor" is not a unit */
QRID_WINDOW_UNITS.minutes=60;QRID_WINDOW_UNITS.hours=3600;QRID_WINDOW_UNITS.days=86400;QRID_WINDOW_UNITS.weeks=604800;
function QRID_temporalFamily(type){ return type==='date'?'date':'datetime'; }
/* Seconds of UTC wall-clock time back to the canonical form QRID_temporalDate
   produces; null outside the years 1-9999, which no date field can hold. */
function QRID_temporalCanonical(seconds,type){
  var d=new Date(seconds*1000),y=d.getUTCFullYear();
  if(!isFinite(y)||y<1||y>9999)return null;
  var iso=d.toISOString();
  return type==='date'?iso.slice(0,10):iso.slice(0,19).replace('T',' ');
}
/* Calendar arithmetic for @UVWINDOW months, years and periods: Y-M-D dates in
   and out, null for an invalid input or a result outside the years 1-9999.
   Twins of TemporalValue::shiftMonths and the rest; tests/window_fixture.json
   "calendar" drives both. A month shift clamps the day to the end of the
   target month (Jan 31 + 1 month = Feb 28); Date.setUTCMonth would overflow. */
function QRID_daysInMonth(y,m){
  if(m===2)return (y%4===0&&(y%100!==0||y%400===0))?29:28;
  return (m===4||m===6||m===9||m===11)?30:31;
}
function QRID_ymd(date){
  var p=QRID_temporalDate(typeof date==='string'?date:'','date','ymd');if(!p)return null;
  return [Number(p.value.slice(0,4)),Number(p.value.slice(5,7)),Number(p.value.slice(8,10))];
}
function QRID_shiftMonths(date,n){
  var p=QRID_ymd(date);if(!p||typeof n!=='number'||Math.floor(n)!==n)return null;
  var total=p[0]*12+(p[1]-1)+n;if(total<12||total>9999*12+11)return null;
  var y=Math.floor(total/12),mo=total-y*12+1,d=Math.min(p[2],QRID_daysInMonth(y,mo));
  return ('000'+y).slice(-4)+'-'+('0'+mo).slice(-2)+'-'+('0'+d).slice(-2);
}
function QRID_shiftDays(date,n){
  var p=QRID_temporalDate(typeof date==='string'?date:'','date','ymd');
  if(!p||typeof n!=='number'||Math.floor(n)!==n)return null;
  return QRID_temporalCanonical(p.seconds+n*86400,'date');
}
function QRID_isoWeekday(date){
  var p=QRID_temporalDate(typeof date==='string'?date:'','date','ymd');if(!p)return null;
  var days=Math.floor(p.seconds/86400);   /* 1970-01-01 was a Thursday */
  return (((days+3)%7)+7)%7+1;
}
function QRID_periodStart(date,period,weekStart){
  if(weekStart===undefined)weekStart='monday';
  var p=QRID_ymd(date);if(!p)return null;
  var pad=function(v,w){return ('000'+v).slice(-w);};
  if(period==='week'){
    if(weekStart!=='monday'&&weekStart!=='sunday')return null;
    var back=(QRID_isoWeekday(date)-(weekStart==='sunday'?7:1)+7)%7;
    return QRID_shiftDays(date,-back);
  }
  if(period==='month')return pad(p[0],4)+'-'+pad(p[1],2)+'-01';
  if(period==='quarter')return pad(p[0],4)+'-'+pad(Math.floor((p[1]-1)/3)*3+1,2)+'-01';
  if(period==='year')return pad(p[0],4)+'-01-01';
  return null;
}
function QRID_periodShift(start,period,n){
  if(typeof n!=='number'||Math.floor(n)!==n)return null;
  if(period==='week')return QRID_shiftDays(start,7*n);
  if(period==='month')return QRID_shiftMonths(start,n);
  if(period==='quarter')return QRID_shiftMonths(start,3*n);
  if(period==='year')return QRID_shiftMonths(start,12*n);
  return null;
}
function QRID_periodEnd(start,period){
  var next=QRID_periodShift(start,period,1);
  return next===null?null:QRID_shiftDays(next,-1);
}
/* A canonical value written the way a field of this type and format shows it. */
function QRID_temporalFormat(canonical,type,format){
  var m=typeof canonical==='string'?/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(canonical):null;
  if(!m)return '';
  var date=format==='dmy'?m[3]+'-'+m[2]+'-'+m[1]:(format==='mdy'?m[2]+'-'+m[3]+'-'+m[1]:m[1]+'-'+m[2]+'-'+m[3]);
  if(type==='date')return date;
  var time=(m[4]!==undefined?m[4]:'00')+':'+(m[5]!==undefined?m[5]:'00');
  if(type==='datetime_seconds')time+=':'+(m[6]!==undefined&&m[6]!==''?m[6]:'00');
  return date+' '+time;
}
/* The @UVWINDOW verdict: inert (blank, or nothing applied) | unknown | future | past | window-early | window-late | ok,
   with the window's earliest / latest bound (canonical, null when open). Pure:
   the caller passes the clock. See TemporalLogic::windowVerdict. */
var QRID_CALENDAR_UNITS=Object.create(null);QRID_CALENDAR_UNITS.months=1;QRID_CALENDAR_UNITS.years=12;
function QRID_unitFits(unit,type){
  if(typeof unit!=='string'||(QRID_WINDOW_UNITS[unit]===undefined&&QRID_CALENDAR_UNITS[unit]===undefined))return false;
  return QRID_temporalFamily(type)!=='date'||(unit!=='minutes'&&unit!=='hours');
}
function QRID_windowVerdict(spec,value,valueFormat,anchor,anchorFormat,clock){
  var out={verdict:'ok',earliest:null,latest:null};
  if(typeof value!=='string'||QRID_whenTrim(value)===''){out.verdict='inert';return out;}
  var type=spec.type==null?null:spec.type;
  var v=QRID_temporalDate(QRID_whenTrim(value),type,valueFormat);
  if(!v){out.verdict='unknown';return out;}
  var lo=spec.lo==null?null:spec.lo,hi=spec.hi==null?null:spec.hi,period=spec.period==null?null:spec.period;
  var unit=spec.unit==null?'days':spec.unit,hasWindow=lo!==null||hi!==null||period!==null,windowReason=null,checked=false;
  /* The window part cannot be judged (anchor false: unresolved or not sent;
     unreadable; of another kind). That never stops "notFuture" or "notPast". */
  var windowUnknown=false,a=null,anchored=typeof anchor==='string'&&QRID_whenTrim(anchor)!=='';
  if(hasWindow&&anchor===false)windowUnknown=true;
  else if(hasWindow&&anchored){
    var fromType=spec.fromType==null?null:spec.fromType;
    a=QRID_temporalDate(QRID_whenTrim(anchor),fromType,anchorFormat);
    /* A period reads only the anchor's day, so it may count from either kind of date. */
    if(!a||(period===null&&(QRID_temporalFamily(type)!==QRID_temporalFamily(fromType)||!QRID_unitFits(unit,type))))windowUnknown=true;
  }
  if(!windowUnknown&&hasWindow&&anchored){
    if(type==='datetime')a.seconds-=((a.seconds%60)+60)%60;   /* read to the minute, as the field is */
    if(period!==null||QRID_CALENDAR_UNITS[unit]!==undefined){
      var b=QRID_calendarBounds(spec,a,v.date);
      if(b===null)windowUnknown=true;
      else{
        checked=true;out.earliest=b[0];out.latest=b[1];
        if(b[0]!==null&&v.value<b[0])windowReason='window-early';
        else if(b[1]!==null&&v.value>b[1])windowReason='window-late';
      }
    }else{
      checked=true;
      var u=QRID_WINDOW_UNITS[unit];
      var diff=v.seconds-a.seconds;
      if(lo!==null)out.earliest=QRID_temporalCanonical(a.seconds+(lo|0)*u,v.date);
      if(hi!==null)out.latest=QRID_temporalCanonical(a.seconds+(hi|0)*u,v.date);
      if(lo!==null&&diff<(lo|0)*u)windowReason='window-early';
      else if(hi!==null&&diff>(hi|0)*u)windowReason='window-late';
    }
  }
  if(spec.notFuture||spec.notPast){
    var today=clock&&typeof clock==='object'&&clock.today!=null?clock.today:null;
    var now=clock&&typeof clock==='object'&&clock.now!=null?QRID_temporalDate(String(clock.now),'datetime_seconds','ymd'):null;
    /* No clock: a window the value broke is still a finding. */
    if(typeof today!=='string'||!/^\d{4}-\d{2}-\d{2}$/.test(today)||!now){out.verdict=windowReason!==null?windowReason:'unknown';return out;}
    checked=true;
    if(spec.notFuture&&(v.date==='date'?v.value>today:v.seconds>QRID_clockMoment(clock,'futureNow',now))){out.verdict='future';return out;}
    if(spec.notPast&&(v.date==='date'?v.value<today:v.seconds<QRID_clockMoment(clock,'pastNow',now))){out.verdict='past';return out;}
  }
  if(windowUnknown)out.verdict='unknown';
  else if(windowReason!==null)out.verdict=windowReason;
  else if(!checked)out.verdict='inert';   /* a blank anchor and no notFuture or notPast: nothing was checked */
  return out;
}
/* The clock's key moment in seconds, or now's when it has none that reads. */
function QRID_clockMoment(clock,key,now){
  if(clock[key]!=null){var m=QRID_temporalDate(String(clock[key]),'datetime_seconds','ymd');if(m)return m.seconds;}
  return now.seconds;
}
/* [earliest, latest] of a months/years window or a period, or null when a
   bound falls outside the years 1-9999. Twin of TemporalLogic::calendarBounds. */
function QRID_calendarBounds(spec,a,valueType){
  var anchor=QRID_temporalCanonical(a.seconds,'datetime');if(anchor===null)return null;
  var day=anchor.slice(0,10);
  if(spec.period!=null){
    var period=spec.period,start=QRID_periodStart(day,period,spec.weekStart==null?'monday':spec.weekStart);
    var offLo=spec.offLo==null?0:spec.offLo,offHi=spec.offHi==null?0:spec.offHi;
    var first=start===null?null:QRID_periodShift(start,period,offLo);
    var lastStart=start===null?null:QRID_periodShift(start,period,offHi);
    var last=lastStart===null?null:QRID_periodEnd(lastStart,period);
    if(first===null||last===null)return null;
    return valueType==='date'?[first,last]:[first+' 00:00:00',last+' 23:59:59'];
  }
  var k=QRID_CALENDAR_UNITS[spec.unit],time=valueType==='date'?'':anchor.slice(10),out=[null,null],keys=['lo','hi'];
  for(var i=0;i<2;i++){
    if(spec[keys[i]]==null)continue;
    var d=QRID_shiftMonths(day,(spec[keys[i]]|0)*k);if(d===null)return null;
    out[i]=d+time;
  }
  return out;
}
/* The server's wall-clock time now: config.clock, stamped when the page was
   built, advanced by how long the page has been open. A page left open across
   midnight therefore moves to the next day. The elapsed time never goes
   backwards, so setting the computer's clock back cannot undo a day. null
   without a usable server clock.

   HOW LONG THE PAGE HAS BEEN OPEN (WIN-2). Two clocks say. The browser's
   steady clock (performance.now) is moved by no change of the computer's
   date or time, but may stand still while the computer sleeps. The
   computer's own clock (Date.now) runs through sleep, but moves with every
   change of its date: taken alone, and never let back, one jump forward (a
   wrong date typed, a bad time sync) moved "today" for as long as the page
   stayed open, also after the clock was put right, so a hard notPast refused
   the real today and notFuture let a future date through.
   - The two agree to within QRID_CLOCK_DRIFT_MS, or the computer's clock is
     behind (it was set back): the steady clock counts.
   - The computer's clock is ahead: it slept, or its clock was moved forward.
     The page cannot tell which, so the clock it returns is the steady one and
     carries the other reading as .alt. The caller judges against both, and
     where they give different verdicts the parts judged against the clock
     are not checked on this page (QRIDWindowInit says so to staff); the
     post-save audit reads the server's clock and judges them. Once the
     computer's clock is put right the two agree again, and so does the page.
   The margin is half of QRID_CLOCK_SLACK_S: a sleep shorter than it leaves
   the steady clock that much behind, inside what a date and time is allowed.
   A browser with no steady clock keeps the largest elapsed time its own
   clock has shown, as before. */
var QRID_CLOCK_T0=Date.now(),QRID_CLOCK_ELAPSED=0,QRID_CLOCK_DRIFT_MS=60000;
/* The browser's steady clock in milliseconds, or null when it has none. */
function QRID_steadyNow(){
  try{
    var p=window.performance;
    if(p&&typeof p.now==='function'){var v=p.now();if(typeof v==='number'&&isFinite(v))return v;}
  }catch(e){}
  return null;
}
var QRID_CLOCK_STEADY0=QRID_steadyNow();
/* {ms: the time the page has been open, alt: the computer's clock's reading
   of it when that is ahead of ms by more than the margin, else null}. */
function QRID_clockElapsed(){
  var wall=Date.now()-QRID_CLOCK_T0,s=QRID_CLOCK_STEADY0===null?null:QRID_steadyNow();
  if(s===null){
    if(wall>QRID_CLOCK_ELAPSED)QRID_CLOCK_ELAPSED=wall;
    return {ms:QRID_CLOCK_ELAPSED,alt:null};
  }
  if(s-QRID_CLOCK_STEADY0>QRID_CLOCK_ELAPSED)QRID_CLOCK_ELAPSED=s-QRID_CLOCK_STEADY0;
  return {ms:QRID_CLOCK_ELAPSED,alt:wall-QRID_CLOCK_ELAPSED>QRID_CLOCK_DRIFT_MS?wall:null};
}
function QRID_clockNow(base){
  var e=QRID_clockElapsed(),clock=QRID_clockAt(base,e.ms);
  if(clock&&e.alt!==null){var alt=QRID_clockAt(base,e.alt);if(alt)clock.alt=alt;}
  return clock;
}
/* config.clock advanced by elapsedMs. The clock also carries its moment in
   UTC milliseconds (utc), the zone's offset in seconds (offset), and the
   zone's next offset change (next, in UTC milliseconds, with offsetAfter):
   a page left open across a daylight-saving change moves its local time by
   the change, as the server's clock does. Only that one change is known: a
   page open across a second one (Casablanca's pair around Ramadan) is off by
   it until reloaded. */
function QRID_clockAt(base,elapsedMs){
  if(!base||typeof base!=='object'||typeof base.now!=='string')return null;
  var b=QRID_temporalDate(base.now,'datetime_seconds','ymd');if(!b)return null;
  var secs=b.seconds+Math.floor(elapsedMs/1000);
  if(QRID_finiteNumber(base.utc)&&QRID_finiteNumber(base.offset)&&QRID_finiteNumber(base.next)
     &&QRID_finiteNumber(base.offsetAfter)&&base.utc+elapsedMs>=base.next)secs+=base.offsetAfter-base.offset;
  var now=QRID_temporalCanonical(secs,'datetime');
  if(now===null)return null;
  var out={today:now.slice(0,10),now:now},fold=QRID_clockFoldAt(base,elapsedMs);
  if(fold.future>0)out.foldFuture=fold.future;
  if(fold.past>0)out.foldPast=fold.past;
  return out;
}
function QRID_finiteNumber(v){ return typeof v==='number'&&isFinite(v); }
/* The hour the zone's clocks show twice, when daylight saving ends (WIN-4):
   from 01:00 to 02:00 in New York on the first Sunday of November. Times are
   compared as the clock shows them, and there one time on the clock is two
   moments: in the second showing a time up to the change later than "now" may
   be from the first, so it is not in the future (future, the seconds the
   clocks went back by); in the first showing a time earlier than "now" may be
   from the second, so it is not in the past (past). Both are 0 at any other
   moment. The fold of the next change comes from next and offsetAfter; a page
   opened inside the second showing gets it from the server (foldFuture until
   foldUntil, UniversalValidator::clockStamp, which uses ClockZones::fold).
   clockStamp for the moment base.utc+elapsedMs carries the same seconds. */
function QRID_clockFoldAt(base,elapsedMs){
  var out={future:0,past:0};
  if(!base||typeof base!=='object'||!QRID_finiteNumber(base.utc))return out;
  var t=base.utc+elapsedMs;
  if(QRID_clockFoldOf(base,'foldFuture')>0&&QRID_finiteNumber(base.foldUntil)&&t<base.foldUntil)out.future=base.foldFuture;
  if(QRID_finiteNumber(base.offset)&&QRID_finiteNumber(base.next)&&QRID_finiteNumber(base.offsetAfter)&&base.offsetAfter<base.offset){
    var by=base.offset-base.offsetAfter;
    if(t>=base.next&&t<base.next+by*1000)out.future=by;
    else if(t<base.next&&t>=base.next-by*1000)out.past=by;
  }
  return out;
}
/* The clock's fold in seconds under key (foldFuture or foldPast), or 0 when
   it carries none or one that is not a whole number of seconds from 1 to a
   day. Twin of TemporalLogic::clockFold. */
function QRID_clockFoldOf(clock,key){
  var v=clock&&typeof clock==='object'?clock[key]:0;
  return (QRID_finiteNumber(v)&&Math.floor(v)===v&&v>0&&v<=86400)?v:0;
}
/* "Now" for a date and time typed on this page is a span around the server's
   clock. futureNow (for notFuture, and the late end of a window counted from
   "now") is the clock plus 120 seconds (TemporalLogic::CLOCK_SLACK_S, which
   the post-save audit allows too), plus how far this computer's clock runs
   ahead of the server's, up to 10 minutes. pastNow (for notPast, and the
   early end of a window counted from "now") is as far before it, plus how far
   this computer's clock runs behind. REDCap's Now button and @NOW fill in the
   computer's time, so on a computer a little off they still pass. The error
   is measured in UTC (QRID_deviceClockError), so the computer's time zone
   plays no part: a computer set to another zone than the rule's is still
   refused, which points to the project's time zone setting. "today" and
   "now" are unchanged, and dates have no margin. In an hour the zone's
   clocks show twice the margin grows by the change (the clock's foldFuture
   and foldPast, QRID_clockFoldAt), as TemporalLogic::clockSlack's does. */
var QRID_CLOCK_SLACK_S=120,QRID_DEVICE_ERROR_MAX_S=600;
function QRID_clockLenient(clock,errorSeconds){
  var b=clock?QRID_temporalDate(clock.now,'datetime_seconds','ymd'):null;if(!b)return clock;
  var err=QRID_finiteNumber(errorSeconds)?errorSeconds:0;
  var lead=err>0?Math.min(Math.floor(err),QRID_DEVICE_ERROR_MAX_S):0;
  var lag=err<0?Math.min(Math.floor(-err),QRID_DEVICE_ERROR_MAX_S):0;
  var out={today:clock.today,now:clock.now};
  var later=QRID_temporalCanonical(b.seconds+QRID_CLOCK_SLACK_S+lead+QRID_clockFoldOf(clock,'foldFuture'),'datetime');
  var earlier=QRID_temporalCanonical(b.seconds-QRID_CLOCK_SLACK_S-lag-QRID_clockFoldOf(clock,'foldPast'),'datetime');
  if(later!==null)out.futureNow=later;
  if(earlier!==null)out.pastNow=earlier;
  return out;
}
/* How many seconds this computer's clock ran ahead of the server's when the
   page loaded (behind is negative), from the clock's UTC stamp; null without
   one. The time the page took to arrive counts as a little lead. */
function QRID_deviceClockError(base){
  return (base&&typeof base==='object'&&QRID_finiteNumber(base.utc))?(QRID_CLOCK_T0-base.utc)/1000:null;
}
/* A period by name: "last month", "the 3 months before this one", "the month
   of [visit_date]". rel: counted from today or now; otherwise name is the
   "from". Twin of TemporalLogic::periodLabel, which names it in the scan
   report; the "labels" cases of tests/window_fixture.json lock both. */
function QRID_windowPeriodLabel(p, a, b, name, rel){
  function plural(n){ return n + " " + p + (n === 1 ? "" : "s"); }
  function one(o){
    if(rel) return o === 0 ? "this " + p : o === -1 ? "last " + p : o === 1 ? "next " + p
                 : "the " + p + " " + plural(Math.abs(o)) + (o < 0 ? " ago" : " from now");
    var of = "the " + p + " of " + name;
    return o === 0 ? of : plural(Math.abs(o)) + (o < 0 ? " before " : " after ") + of;
  }
  if(a === b) return one(a);
  if(rel && b === -1) return "the " + plural(-a) + " before this one";
  if(rel && a === 1) return "the " + plural(b) + " after this one";
  if(rel && b === 0) return "this " + p + " and the " + plural(-a) + " before it";
  if(rel && a === 0) return "this " + p + " and the " + plural(b) + " after it";
  if(!rel && b < 0) return (-b) + " to " + plural(-a) + " before the " + p + " of " + name;
  if(!rel && a > 0) return a + " to " + plural(b) + " after the " + p + " of " + name;
  return one(a) + " to " + one(b);
}
/* A window's bounds by name: "21 to 35 days after [visit_date_bl]", "7 to 30
   days before today", "3 days before [x] to 5 days after [x]"; one bound
   alone is "no earlier than ..." or "no later than ...". A negative bound
   reads as "before": the note printed the count with its sign, as "-7 to -7
   minutes from now" (WIN-7). Twin of TemporalLogic::spanLabel; the "spans"
   cases of tests/window_fixture.json lock both. */
function QRID_windowSpanLabel(lo, hi, unit, name){
  var u = String(unit);
  function count(n){ var one = /s$/.test(u) ? u.slice(0, -1) : u; return n + " " + one + (n === 1 ? "" : "s"); }
  function bound(n){
    if(n > 0) return count(n) + " after " + name;
    if(n < 0) return count(-n) + " before " + name;
    if(name === "today" || name === "now") return name;
    return (QRID_WINDOW_UNITS[u] !== undefined && QRID_WINDOW_UNITS[u] < 86400 ? "at the time of " : "on the day of ") + name;
  }
  if(lo == null && hi == null) return "";
  if(hi == null) return "no earlier than " + (lo === 0 ? name : bound(lo));
  if(lo == null) return "no later than " + (hi === 0 ? name : bound(hi));
  if(lo === hi) return bound(lo);
  if(lo >= 0) return lo + " to " + count(hi) + " after " + name;
  if(hi <= 0) return (-hi) + " to " + count(-lo) + " before " + name;
  return bound(lo) + " to " + bound(hi);
}
/* The verdict for a window counted from a moment known only to within a
   margin (a "from" of "now", which a computer a little off fills in): a value
   passes when some anchor between anchorLo and anchorHi accepts it. The
   earliest bound comes from anchorLo, the latest from anchorHi. Twin of
   TemporalLogic::windowVerdictSpread. */
function QRID_windowVerdictSpread(spec,value,valueFormat,anchorLo,anchorHi,anchorFormat,clock){
  var lo=QRID_windowVerdict(spec,value,valueFormat,anchorLo,anchorFormat,clock);
  if(anchorHi===anchorLo)return lo;
  var hi=QRID_windowVerdict(spec,value,valueFormat,anchorHi,anchorFormat,clock);
  var windowish=['ok','window-early','window-late'];
  if(windowish.indexOf(lo.verdict)<0)return lo;
  if(windowish.indexOf(hi.verdict)<0)return hi;
  var verdict=lo.verdict==='window-early'?'window-early':(hi.verdict==='window-late'?'window-late':'ok');
  return {verdict:verdict,earliest:lo.earliest,latest:hi.latest};
}
/* The temporal type of a date written in a rule ("from": "2026-01-01"): date,
   datetime (to the minute) or datetime_seconds; null when it is not a date.
   Twin of TemporalLogic::anchorType. */
function QRID_anchorType(text){
  if(typeof text!=='string')return null;
  var type=text.length===10?'date':(text.length===16?'datetime':'datetime_seconds');
  return QRID_temporalDate(text,type,'ymd')?type:null;
}
/* The type of a "from" keyword's or written date's anchor: today a date, now a
   date and time to the second. Twin of TemporalLogic::keywordAnchorType. */
function QRID_keywordAnchorType(anchor){
  if(anchor==='today')return 'date';
  if(anchor==='now')return 'datetime_seconds';
  return QRID_anchorType(anchor);
}

/* Every kind of node a parsed condition holds, and where its children are:
   "list" (and, or: conditions at [1]), "one" (not: a condition at [1]), "pair"
   (cmp: operands at [2] and [3]), "const" and "operand" (ref, lit, qref,
   binding: no child). QRID_whenChildren refuses any other kind, so a walk
   through it fails on a node it was not taught instead of skipping it (review
   A1). tests/walkers_js.cjs lists every function that looks at node kinds.
   Twin of Logic::NODE_KINDS. */
var QRID_WHEN_NODES = Object.create(null);
QRID_WHEN_NODES.or = "list"; QRID_WHEN_NODES.and = "list"; QRID_WHEN_NODES.not = "one"; QRID_WHEN_NODES.cmp = "pair";
QRID_WHEN_NODES["const"] = "const";
QRID_WHEN_NODES.ref = "operand"; QRID_WHEN_NODES.lit = "operand"; QRID_WHEN_NODES.qref = "operand"; QRID_WHEN_NODES.binding = "operand";
QRID_WHEN_NODES.arith = "arith";   /* ["arith", op, [operands]], the parse option arith */
/* The children of one condition node. Twin of Logic::children. */
function QRID_whenChildren(n){
  var kind = (Array.isArray(n) && typeof n[0] === "string" && QRID_WHEN_NODES[n[0]] !== undefined) ? QRID_WHEN_NODES[n[0]] : null;
  if(kind === "list") return n[1];
  if(kind === "one") return [n[1]];
  if(kind === "pair") return [n[2], n[3]];
  if(kind === "arith") return n[2];
  if(kind === "const" || kind === "operand") return [];
  throw new Error("A condition holds a node of a kind this page does not know: " + (Array.isArray(n) ? String(n[0]).slice(0, 20) : "none") + ".");
}
function QRID_whenIsLeaf(n){ return Array.isArray(n) && typeof n[0] === "string" && QRID_WHEN_NODES[n[0]] === "operand"; }
/* Every operand with no child (ref, lit, qref, binding), in the order written. Twin of Logic::leaves. */
function QRID_whenLeaves(ast){
  var out = [], stack = [ast];
  while(stack.length){
    var n = stack.pop();
    if(QRID_whenIsLeaf(n)){ out.push(n); continue; }
    var kids = QRID_whenChildren(n);
    for(var i = kids.length - 1; i >= 0; i--) stack.push(kids[i]);
  }
  return out;
}
/* Opt-in qualified grammar. The legacy lexer and AST remain unchanged. */
function QRID_whenRefKey(ref){
  if(ref[0] === "binding") return "{" + ref[1] + "}";
  if(ref[0] !== "qref") throw new Error("Expected an extended reference.");
  return (ref[3] === null ? "" : "[" + ref[3] + "]") + "[" + ref[1] +
    (ref[2] === null ? "" : "(" + ref[2] + ")") + "]" + (ref[4] === null ? "" : "[" + ref[4] + "]");
}
function QRID_whenQualifiedToken(text){
  var error = {error: "has an invalid event, instance, field, or binding reference."};
  var m, g = [], pattern, part;
  if(text.charAt(0) === "{"){
    m = /^\{([A-Za-z][A-Za-z0-9_]*)\}/.exec(text);
    return m ? {node: ["binding", m[1].toLowerCase()], length: m[0].length} : error;
  }
  m = /^(?:\[[^\[\]]*\])+/.exec(text);
  if(!m) return error;
  pattern = /\[([^\[\]]*)\]/g;
  while((part = pattern.exec(m[0])) !== null) g.push(part[1]);
  if(g.length > 3) return error;
  function isInstance(v){
    return /^[1-9][0-9]*$/.test(v) || ["current-instance","previous-instance","next-instance","first-instance","last-instance","any-instance","all-instances"].indexOf(v.toLowerCase()) !== -1;
  }
  var event = null, instance = null, field = g[0];
  if(g.length === 2){
    if(isInstance(g[1])) instance = g[1].toLowerCase();
    else {event = g[0].toLowerCase(); field = g[1];}
  } else if(g.length === 3){
    event = g[0].toLowerCase(); field = g[1]; instance = g[2].toLowerCase();
    if(!isInstance(instance)) return error;
  }
  if(event !== null && !/^[a-z0-9_]+$/.test(event) && ["event-name","previous-event-name","next-event-name","first-event-name","last-event-name"].indexOf(event) === -1) return error;
  var f = /^([A-Za-z][A-Za-z0-9_]*)(?:\(([A-Za-z0-9._-]+)\))?$/.exec(field);
  if(!f) return error;
  var node = ["ref", f[1].toLowerCase(), f[2] === undefined ? null : f[2]];
  if(g.length > 1) node = ["qref", node[1], node[2], event, instance];
  return {node: node, length: m[0].length};
}
function QRID_whenQualifiedRefs(ast){
  var out = [], seen = Object.create(null), leaves = QRID_whenLeaves(ast);
  for(var i = 0; i < leaves.length; i++){
    var n = leaves[i];
    if(n[0] !== "qref" && n[0] !== "binding") continue;
    var key = QRID_whenRefKey(n); if(!seen[key]){ seen[key] = true; out.push(n); }
  }
  return out;
}

/* Why a condition with a character outside printable ASCII is refused. Twin of Logic::asciiProblem. */
function QRID_whenAsciiProblem(s){
  var out = "must contain printable ASCII only";
  var c = (/[\uD800-\uDBFF][\uDC00-\uDFFF]|[^\x20-\x7E]/.exec(s) || [""])[0];
  if(c){
    var cp = c.length === 2 ? (c.charCodeAt(0) - 0xD800) * 0x400 + c.charCodeAt(1) - 0xDC00 + 0x10000 : c.charCodeAt(0);
    var shown = (cp > 0xA0 && cp < 0x2000 && cp !== 0xAD) || (cp >= 0x2010 && cp < 0x2028) || (cp > 0x206F && cp < 0xD800);
    var hex = cp.toString(16).toUpperCase();
    while(hex.length < 4) hex = "0" + hex;
    out += ": " + (shown ? '"' + c + '" (' : "the character ") + "U+" + hex + (shown ? ")" : "") + " is not";
  }
  return out + ". Compare the code a choice stores, not its label, and type quotes again if they were pasted from a document.";
}
function QRID_whenParse(expr, opts){
  if(typeof expr !== "string") return QRID_whenErr("must be a non-empty condition string.");
  /* trimmed by index, not /^ +| +$/: that regex retries " +$" from every
     space of a run inside the condition, which is quadratic in its length */
  var s = expr.replace(/[\t\r\n]/g, " "), a = 0, b = s.length;
  while(a < b && s.charCodeAt(a) === 32) a++;
  while(b > a && s.charCodeAt(b - 1) === 32) b--;
  s = s.slice(a, b);
  if(s === "") return QRID_whenErr("must be a non-empty condition string.");
  if(/[^\x20-\x7E]/.test(s)) return QRID_whenErr(QRID_whenAsciiProblem(s));
  if(s.length > QRID_WHEN_MAX_LEN) return QRID_whenErr("is limited to " + QRID_WHEN_MAX_LEN + " characters.");
  var lex = QRID_whenLex(s, opts || {});
  if(lex.error) return QRID_whenErr(lex.error);
  var st = (opts && opts.arith) ? { t: lex.tokens, p: 0, arith: true, m: QRID_whenBrackets(lex.tokens), ops: 0 } : { t: lex.tokens, p: 0 };
  var r = QRID_whenOr(st, 0);
  if(r.error) return QRID_whenErr(r.error);
  if(st.p < st.t.length){
    return QRID_whenErr('has unexpected content after a complete condition — combine comparisons with "and"/"or".');
  }
  return { ok: true, ast: r.node };
}
function QRID_whenLex(s, opts){
  var tokens = [];
  var n = s.length;
  var refs = 0;
  var i = 0;
  var arith = !!(opts && opts.arith);
  while(i < n){
    var ch = s.charAt(i);
    if(ch === " "){ i++; continue; }
    if(opts && opts.qualified && (ch === "[" || ch === "{")){
      var q = QRID_whenQualifiedToken(s.slice(i));
      if(q.error) return q;
      tokens.push(q.node); i += q.length;
      if(++refs > QRID_WHEN_MAX_REFS) return {error: "uses more than " + QRID_WHEN_MAX_REFS + " field references."};
      continue;
    }
    if(ch === "["){
      var m = /^\[([A-Za-z][A-Za-z0-9_]*)(\(([A-Za-z0-9._-]+)\))?\]/.exec(s.slice(i));
      if(!m){
        return { error: "may only use plain [field] or [field(code)] references — no [event][field] prefixes, smart variables, or empty brackets." };
      }
      i += m[0].length;
      if(i < n && s.charAt(i) === "["){
        return { error: 'may only use plain [field] or [field(code)] references — no [event][field] prefixes, smart variables, or empty brackets. To read another event or instance in "assert" or "when", enable event and instance references in the project settings.' };
      }
      refs++;
      if(refs > QRID_WHEN_MAX_REFS){
        return { error: "uses more than " + QRID_WHEN_MAX_REFS + " field references." };
      }
      tokens.push(["ref", m[1].toLowerCase(), (m[3] !== undefined && m[3] !== "") ? m[3] : null]);
      continue;
    }
    if(ch === "'" || ch === '"'){
      var end = s.indexOf(ch, i + 1);
      if(end === -1) return { error: "has an unterminated quoted string." };
      /* REDCap piping ('[b]') is not supported: a quoted field reference would be
         compared as the text "[b]", so it is refused (twin of Logic::lex) */
      var piped = /\[[A-Za-z][A-Za-z0-9_]*(?:\([A-Za-z0-9._-]*\))?\]/.exec(s.slice(i + 1, end));
      if(piped) return { error: "puts the field reference " + piped[0] + " inside quotes: piping is not supported, so write " + piped[0] + " without quotes to compare with that field." };
      /* with arithmetic, a quoted literal is marked: it is text, which arithmetic refuses */
      tokens.push(arith ? ["lit", s.slice(i + 1, end), "quoted"] : ["lit", s.slice(i + 1, end)]);
      i = end + 1;
      continue;
    }
    if(ch === "-" || (ch >= "0" && ch <= "9")){
      /* a "-" right after an operand subtracts; [a]=-5 still reads -5 (twin of Logic::lex) */
      if(arith && ch === "-" && QRID_whenEndsOperand(tokens)){ tokens.push(["ar", "-"]); i++; continue; }
      var nm = /^-?[0-9]+(\.[0-9]+)?/.exec(s.slice(i));
      if(nm){
        tokens.push(["lit", nm[0]]); /* numbers are literals; numeric-ness is decided at compare time */
        i += nm[0].length;
        continue;
      }
      if(arith && ch === "-"){ tokens.push(["neg"]); i++; continue; }
      return { error: 'contains an unexpected character "' + ch + '".' };
    }
    if(arith && (ch === "+" || ch === "*" || ch === "/")){ tokens.push(["ar", ch]); i++; continue; }
    var two = s.slice(i, i + 2);
    if(two === "<>" || two === "<=" || two === ">="){ tokens.push(["op", two]); i += 2; continue; }
    if(two === "!="){ tokens.push(["op", "<>"]); i += 2; continue; } /* canonicalized */
    if(ch === "="){ tokens.push(["op", "="]); i++; continue; }
    if(ch === "<" || ch === ">"){ tokens.push(["op", ch]); i++; continue; }
    if(ch === "("){ tokens.push(["("]); i++; continue; }
    if(ch === ")"){ tokens.push([")"]); i++; continue; }
    var wm = /^[A-Za-z_][A-Za-z0-9_]*/.exec(s.slice(i));
    if(wm){
      var w = wm[0].toLowerCase();
      i += wm[0].length;
      if(w === "and" || w === "or" || w === "not"){ tokens.push(["kw", w]); continue; }
      /* "by day" is one token (twin of Logic::lex) */
      var um = w === "by" ? /^ +([A-Za-z]+)(?![A-Za-z0-9_])/.exec(s.slice(i)) : null;
      if(um && QRID_WHEN_UNITS[um[1].toLowerCase()]){ tokens.push(["by", um[1].toLowerCase()]); i += um[0].length; continue; }
      var j = i;
      while(j < n && s.charAt(j) === " ") j++;
      if(j < n && s.charAt(j) === "("){
        if(arith && w === "abs"){ tokens.push(["fn", "abs"]); continue; }
        if(arith && QRID_WHEN_DATE_FUNCTIONS.indexOf(w) >= 0){
          return { error: 'uses the function "' + wm[0] + '(...)": arithmetic in a condition does not work with dates. Check a date against another date with @UVWINDOW.' };
        }
        if(arith) return { error: 'uses the function "' + wm[0] + '(...)", which is not supported — arithmetic in a condition takes + - * /, parentheses and abs() only.' };
        return { error: 'uses the function "' + wm[0] + '(...)", which is not supported — only [field] or [field(code)] comparisons combined with and/or/not and parentheses.' };
      }
      if(w === "by") return { error: 'has "by" without a unit it knows — after a comparison of two dates or times, write by year, by month, by day, by hour, by minute or by second.' };
      return { error: 'contains the bare word "' + wm[0] + '" — field references are written in [brackets], text values in quotes.' };
    }
    /* REDCap logic spells these and/or/not; name the word to write instead */
    if(ch === "&" || ch === "|"){
      var sym = s.charAt(i + 1) === ch ? ch + ch : ch;
      return { error: 'uses "' + sym + '" — write "' + (ch === "&" ? "and" : "or") + '" instead.' };
    }
    if(ch === "!") return { error: 'uses "!" — write "not" instead, or "<>" for "not equal".' };
    return { error: 'contains an unexpected character "' + ch + '".' };
  }
  return { tokens: tokens };
}
/* or := and ( OR and )* — returns {node} | {error}. */
function QRID_whenOr(st, depth){
  var r = QRID_whenAnd(st, depth);
  if(r.error) return r;
  var children = [r.node];
  while(QRID_whenPeekKw(st, "or")){
    st.p++;
    r = QRID_whenAnd(st, depth);
    if(r.error) return r;
    children.push(r.node);
  }
  return { node: children.length === 1 ? children[0] : ["or", children] };
}
/* and := not ( AND not )* */
function QRID_whenAnd(st, depth){
  var r = QRID_whenNot(st, depth);
  if(r.error) return r;
  var children = [r.node];
  while(QRID_whenPeekKw(st, "and")){
    st.p++;
    r = QRID_whenNot(st, depth);
    if(r.error) return r;
    children.push(r.node);
  }
  return { node: children.length === 1 ? children[0] : ["and", children] };
}
/* not := NOT not | primary — "not" adds a nesting level. */
function QRID_whenNot(st, depth){
  if(QRID_whenPeekKw(st, "not")){
    if(depth + 1 > QRID_WHEN_MAX_DEPTH){
      return { error: "is nested more than " + QRID_WHEN_MAX_DEPTH + " levels deep." };
    }
    st.p++;
    var r = QRID_whenNot(st, depth + 1);
    if(r.error) return r;
    return { node: ["not", r.node] };
  }
  return QRID_whenPrimary(st, depth);
}
/* Whether the last token ends an operand, so a "-" after it subtracts. Twin of Logic::endsOperand. */
function QRID_whenEndsOperand(tokens){
  if(!tokens.length) return false;
  var k = tokens[tokens.length - 1][0];
  return k === "ref" || k === "qref" || k === "binding" || k === "lit" || k === ")";
}
/* Where each "(" closes: {index of "(": index of its ")"}, one stack pass; an
   unclosed "(" has no entry. Twin of Logic::bracketMatches. */
function QRID_whenBrackets(tokens){
  var open = [], out = Object.create(null);
  for(var i = 0; i < tokens.length; i++){
    if(tokens[i][0] === "(") open.push(i);
    else if(tokens[i][0] === ")" && open.length) out[open.pop()] = i;
  }
  return out;
}
/* primary := '(' or ')' | comparison — parentheses add a nesting level. */
function QRID_whenPrimary(st, depth){
  var t = QRID_whenPeek(st);
  if(t !== null && t[0] === "("){
    /* with arithmetic, a bracket followed by an arithmetic or a comparison
       operator holds an operand: ([a]+[b])*2>[c] (twin of Logic::parsePrimary) */
    if(st.arith && st.m[st.p] !== undefined){
      var after = st.m[st.p] + 1 < st.t.length ? st.t[st.m[st.p] + 1] : null;
      if(after !== null && (after[0] === "op" || after[0] === "ar")) return QRID_whenCmp(st, depth);
    }
    if(depth + 1 > QRID_WHEN_MAX_DEPTH){
      return { error: "is nested more than " + QRID_WHEN_MAX_DEPTH + " levels deep." };
    }
    st.p++;
    var r = QRID_whenOr(st, depth + 1);
    if(r.error) return r;
    t = QRID_whenPeek(st);
    if(t === null || t[0] !== ")") return { error: "has an unbalanced parenthesis." };
    st.p++;
    return r;
  }
  return QRID_whenCmp(st, depth);
}
/* comparison := operand op operand ["by" unit]; with arithmetic each operand is a sum (QRID_whenSum). */
function QRID_whenCmp(st, depth){
  depth = depth || 0;
  var arith = !!st.arith;
  var lhs = arith ? QRID_whenSum(st, depth) : QRID_whenOperandTok(st);
  if(lhs.error) return lhs;
  var t = QRID_whenPeek(st);
  if(t === null || t[0] !== "op"){
    return { error: "must compare each [field] or value to something, e.g. [specimen_type]='2'." };
  }
  var op = t[1];
  st.p++;
  var rhs = arith ? QRID_whenSum(st, depth) : QRID_whenOperandTok(st);
  if(rhs.error) return rhs;
  if(arith){
    var why = QRID_whenArithComparisonProblem(lhs.node, rhs.node);
    if(why !== null) return { error: why };
  }
  var sets = [lhs.node, rhs.node].filter(function(n){
    return n[0] === "qref" && (n[4] === "any-instance" || n[4] === "all-instances");
  }).length;
  if(sets > 1) return {error: "allows at most one collection operand per comparison."};
  /* [h]>[h] is always false and [h]=[h] always true: a rule built on it never
     reads the value (AST-11). Twin of Logic::parseCmp. */
  if(lhs.node[0] !== "lit" && JSON.stringify(lhs.node) === JSON.stringify(rhs.node)){
    var nd = lhs.node;
    var name = nd[0] === "ref" ? '"[' + nd[1] + (nd[2] !== null ? "(" + nd[2] + ")" : "") + ']"' : (QRID_whenLiteralOnly(nd) ? "a value" : "a reference");
    return { error: "compares " + name + " with itself, so the answer never depends on the value. " +
      "Compare it with another field or a value." };
  }
  t = QRID_whenPeek(st);
  if(t === null || t[0] !== "by") return { node: ["cmp", op, lhs.node, rhs.node] };
  if(lhs.node[0] === "arith" || rhs.node[0] === "arith"){
    return { error: 'has "by ' + t[1] + '" after arithmetic — "by" names the part of two dates or times to compare, and arithmetic does not work with dates.' };
  }
  st.p++;
  return { node: ["cmp", op, lhs.node, rhs.node, t[1]] };
}
/* Two operators in a row that mean one => the one to write. Twin of Logic::OP_SLIPS. */
var QRID_WHEN_OP_SLIPS = { "==": "=", "=<": "<=", "=>": ">=" };
/* operand := ref | string | number */
function QRID_whenOperandTok(st){
  var t = QRID_whenPeek(st);
  if(t === null){
    return { error: "ends where a [field] or quoted value was expected." };
  }
  if(t[0] === "qref" || t[0] === "binding"){ st.p++; return {node: t}; }
  if(t[0] === "ref"){ st.p++; return { node: ["ref", t[1], t[2]] }; }
  if(t[0] === "lit"){ st.p++; return { node: ["lit", t[1]] }; }
  if(t[0] === "op" && st.p > 0 && st.t[st.p - 1][0] === "op"){
    var two = st.t[st.p - 1][1] + t[1];
    if(QRID_WHEN_OP_SLIPS[two]) return { error: 'uses "' + two + '" — write "' + QRID_WHEN_OP_SLIPS[two] + '" instead.' };
  }
  var label = (t[0] === "op" || t[0] === "kw" || t[0] === "ar" || t[0] === "fn") ? t[1] : (t[0] === "neg" ? "-" : t[0]);
  return { error: 'has "' + label + '" where a [field] or quoted value was expected.' };
}
/* Arithmetic (the parse option arith), twin of Logic::parseSum and the rest:
   + - * / with the usual precedence, left to right; a unary minus; brackets
   inside an operand; abs(). Each returns {node, quoted} (quoted for a literal
   written in quotes, which is text) or {error}. An operation is
   ["arith", op, [operands]], op one of + - * / neg abs. */
/* sum := term ( (+|-) term )* */
function QRID_whenSum(st, depth){
  var l = QRID_whenTerm(st, depth), t;
  if(l.error) return l;
  while((t = QRID_whenPeek(st)) !== null && t[0] === "ar" && (t[1] === "+" || t[1] === "-")){
    st.p++;
    var r = QRID_whenTerm(st, depth);
    if(r.error) return r;
    l = QRID_whenArithNode(st, t[1], [l, r]);
    if(l.error) return l;
  }
  return l;
}
/* term := unary ( (*|/) unary )* */
function QRID_whenTerm(st, depth){
  var l = QRID_whenUnary(st, depth), t;
  if(l.error) return l;
  while((t = QRID_whenPeek(st)) !== null && t[0] === "ar" && (t[1] === "*" || t[1] === "/")){
    st.p++;
    var r = QRID_whenUnary(st, depth);
    if(r.error) return r;
    /* quoted text is refused as text (QRID_whenArithNode), not as a zero (RT-P4) */
    if(t[1] === "/" && !r.quoted && QRID_whenLiteralZero(r.node)){
      return { error: 'divides by zero: no value can be worked out from "/ 0".' };
    }
    l = QRID_whenArithNode(st, t[1], [l, r]);
    if(l.error) return l;
  }
  return l;
}
/* unary := - unary | primary — a unary minus adds a nesting level. */
function QRID_whenUnary(st, depth){
  var t = QRID_whenPeek(st);
  if(t !== null && t[0] === "neg"){
    if(depth + 1 > QRID_WHEN_MAX_DEPTH) return { error: "is nested more than " + QRID_WHEN_MAX_DEPTH + " levels deep." };
    st.p++;
    var x = QRID_whenUnary(st, depth + 1);
    if(x.error) return x;
    /* a minus over a number is that number: "- 5" reads as "-5" (RT-P7) */
    if(x.node[0] === "lit" && !x.quoted && /^-?[0-9]+(\.[0-9]+)?$/.test(x.node[1])){
      var v = x.node[1];
      return { node: ["lit", v.charAt(0) === "-" ? v.slice(1) : "-" + v], quoted: false };
    }
    return QRID_whenArithNode(st, "neg", [x]);
  }
  return QRID_whenArithPrimary(st, depth);
}
/* primary := ( sum ) | abs( sum ) | operand — a bracket and abs add a nesting level. */
function QRID_whenArithPrimary(st, depth){
  var t = QRID_whenPeek(st);
  var fn = t !== null && t[0] === "fn";
  if(fn || (t !== null && t[0] === "(")){
    if(depth + 1 > QRID_WHEN_MAX_DEPTH) return { error: "is nested more than " + QRID_WHEN_MAX_DEPTH + " levels deep." };
    st.p++;
    if(fn){
      var o = QRID_whenPeek(st);
      if(o === null || o[0] !== "(") return { error: 'has "' + t[1] + '" without its "(".' };
      st.p++;
    }
    var x = QRID_whenSum(st, depth + 1);
    if(x.error) return x;
    var c = QRID_whenPeek(st);
    if(c === null || c[0] !== ")") return { error: "has an unbalanced parenthesis." };
    st.p++;
    return fn ? QRID_whenArithNode(st, "abs", [x]) : { node: x.node, quoted: x.quoted };
  }
  var op = QRID_whenOperandTok(st);
  if(op.error) return op;
  return { node: op.node, quoted: t[0] === "lit" && t.length > 2 };
}
/* One operation over the parsed operands kids, each checked
   (QRID_whenArithOperandProblem) and counted against QRID_WHEN_MAX_ARITH_OPS. */
function QRID_whenArithNode(st, op, kids){
  var nodes = [];
  for(var i = 0; i < kids.length; i++){
    var why = QRID_whenArithOperandProblem(kids[i].node, kids[i].quoted);
    if(why !== null) return { error: why };
    nodes.push(kids[i].node);
  }
  if(++st.ops > QRID_WHEN_MAX_ARITH_OPS) return { error: "uses more than " + QRID_WHEN_MAX_ARITH_OPS + " arithmetic operations." };
  return { node: ["arith", op, nodes], quoted: false };
}
/* Whether n holds no field: every leaf is a literal. Twin of Logic::literalOnly. */
function QRID_whenLiteralOnly(n){
  var leaves = QRID_whenLeaves(n);
  for(var i = 0; i < leaves.length; i++) if(leaves[i][0] !== "lit") return false;
  return true;
}
/* Whether n is zero by its literals alone, what "/" may never divide by:
   "0", "-0", "(1-1)", "abs(0)", "(0*5)" (RT-P5). Twin of Logic::literalZero. */
function QRID_whenLiteralZero(n){
  if(!QRID_whenLiteralOnly(n)) return false;
  var v = QRID_whenArithValue(n, function(){ return ""; });
  return v.state === "ok" && QRID_whenDecCmp(v.numerator, "0") === 0;
}
function QRID_whenTrimWs(v){ return v.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, ""); }
/* Why n cannot be an operand of arithmetic: text in quotes, or a set of entries. Null when it can. */
function QRID_whenArithOperandProblem(n, quoted){
  if(n[0] === "lit" && quoted){
    var v = QRID_whenTrimWs(n[1]);
    return "puts the text '" + n[1] + "' in arithmetic — arithmetic takes numbers and fields, so write " +
      (QRID_WHEN_NUM_RE.test(v) ? "the number without quotes: " + v + "." : "a number or a [field].");
  }
  if(n[0] === "qref" && (n[4] === "any-instance" || n[4] === "all-instances")){
    return "puts the set of entries " + QRID_whenRefKey(n) + " in arithmetic, which needs one value. " +
      'Use a binding with an "aggregate" (sum, average, count) for a value worked out from them.';
  }
  return null;
}
/* Why a comparison with arithmetic on one side cannot answer: the other side
   is text, or a set of entries. Null when it can, or when neither side is
   arithmetic. Twin of Logic::arithComparisonProblem. */
function QRID_whenArithComparisonProblem(a, b){
  if(a[0] !== "arith" && b[0] !== "arith") return null;
  var sides = [a, b];
  for(var i = 0; i < 2; i++){
    var side = sides[i];
    if(side[0] === "lit" && !QRID_WHEN_NUM_RE.test(QRID_whenTrimWs(side[1]))){
      return "compares arithmetic with the text '" + side[1] + "' — arithmetic gives a number, so compare it with " +
        "a number or a [field].";
    }
    if(side[0] === "qref" && (side[4] === "any-instance" || side[4] === "all-instances")){
      return "compares arithmetic with the set of entries " + QRID_whenRefKey(side) + ", which needs one value. " +
        'Use a binding with an "aggregate" (sum, average, count) for a value worked out from them.';
    }
  }
  return null;
}
function QRID_whenPeek(st){
  return st.p < st.t.length ? st.t[st.p] : null;
}
function QRID_whenPeekKw(st, kw){
  var t = QRID_whenPeek(st);
  return t !== null && t[0] === "kw" && t[1] === kw;
}
/* Evaluate against a resolver callback (field, codeOrNull) -> string. The
   runtime gate resolves from the live DOM/snapshot; the map form below is the
   fixture-locked entry point. */
function QRID_whenEvaluateWith(ast, resolve, blank, caseSensitive, mixed){
  if(blank === undefined) blank = QRID_BLANK_PASSES;
  if(caseSensitive === undefined) caseSensitive = false;
  /* What an ordered comparison of a number with a text yields (AST-7): false
     at the top, flipped at each "not" as blank is. Twin of Logic::evaluate. */
  mixed = mixed === true;
  switch(ast[0]){
    case "temporal": return QRID_temporalEvaluate(ast, resolve, blank, caseSensitive, mixed);
    case "const":
      return !!ast[1];
    case "or":
    case "and":
      /* A term with no verdict (null: a gate's comparison past the digit limit)
         leaves the whole undecided unless another term decides it, whichever
         comes first: true an "or", false an "and" (RT-E6, the twin of
         Logic::evaluate). */
      var decides = ast[0] === "or", undecided = false;
      for(var i = 0; i < ast[1].length; i++){
        var tv = QRID_whenEvaluateWith(ast[1][i], resolve, blank, caseSensitive, mixed);
        if(tv === null){ undecided = true; continue; }
        if(!!tv === decides) return decides;
      }
      return undecided ? null : !decides;
    case "not":
      /* THE FLIP — twin of Logic::evaluate. "No answer" must mean the same
         thing about the WHOLE condition however deeply it is negated, so
         descending through a "not" inverts the constant substituted for it.
         Without it, not([dose]>[max]) and [dose]<=[max] disagree on a blank
         [max], which is the original defect in a different spelling. Case
         sensitivity does not flip: it is how strings match, not what "no
         answer" means. mixed flips for the same reason blank does (AST-7). */
      var nv = QRID_whenEvaluateWith(ast[1], resolve, !blank, caseSensitive, !mixed);
      return nv === null ? null : !nv;
    case "cmp":
      if(ast[2][0] === "arith" || ast[3][0] === "arith") return QRID_whenArithCompare(ast, resolve, blank, mixed);
      if(typeof resolve.isMissing === "function" && QRID_whenCodeCompared(ast, resolve)) return blank;
      var exact = QRID_whenExactEquality(ast[1], caseSensitive);
      return QRID_whenCompare(ast[1],
        QRID_whenOperandVal(ast[2], resolve, exact),
        QRID_whenOperandVal(ast[3], resolve, exact),
        blank, caseSensitive, mixed, ast[4]);
  }
  /* A node of a kind this evaluator was not taught: false would switch a
     "when" gate's rule off, so it throws (QRID_whenChildren). */
  QRID_whenChildren(ast);
  throw new Error('A condition node of kind "' + ast[0] + '" cannot be evaluated here.');
}
/* A comparison with arithmetic on a side, in exact rationals (QRID_ratArith,
   QRID_ratCompare). Twin of Logic::arithCompare: a blank operand, a Missing
   Data Code, a value that is not a number, or a division by zero has no
   answer (blank) for all six operators. The page has no budget: a number past
   the digit limit reads as mixed does (AST-7), so a test fails and holds the
   save as the rule's blockSave says, and a gate stays off, as @UVDELTA reads a
   number too long to compare (DLT-4). The server reports the same comparison
   as one it could not check. */
function QRID_whenArithCompare(ast, resolve, blank, mixed){
  var x = QRID_whenArithValue(ast[2], resolve), y = QRID_whenArithValue(ast[3], resolve);
  var bad = QRID_ratJoin([x, y]);
  /* past the digit limit: a test fails it (mixed, DLT-4), a gate does not know (RT-S4) */
  var limit = resolve.limitUnknown === true ? null : mixed;
  if(bad !== null) return bad.state === "limit" ? limit : blank;
  var c = QRID_ratCompare(x, y);
  if(c === null) return limit;
  return QRID_ratOrder(ast[1], c);
}
/* Of operands worked out for one operation or comparison, the one that settles
   it, or null when every one is a number: no answer first, then an unknown
   (null), then the limit. Twin of Logic::ratJoin. */
function QRID_ratJoin(kids){
  var out = null;
  for(var i = 0; i < kids.length; i++){
    var k = kids[i];
    if(k !== null && k.state === "ok") continue;
    if(k !== null && k.state !== "limit") return { state: "none" };
    if(k === null) out = { state: "unknown" };
    else if(out === null) out = k;
  }
  return out;
}
/* What op says of an order c (-1, 0, 1); null for an operator that is not one of the six. */
function QRID_ratOrder(op, c){
  switch(op){
    case "=": return c === 0;
    case "<>": return c !== 0;
    case ">": return c > 0;
    case "<": return c < 0;
    case ">=": return c >= 0;
    case "<=": return c <= 0;
  }
  return null;
}
/* An arithmetic operand as a rational, {state:"none"} or {state:"limit"}. Twin of Logic::arithValue. */
function QRID_whenArithValue(op, resolve){
  if(op[0] !== "arith") return QRID_whenArithLeaf(op, resolve);
  var kids = [];
  for(var i = 0; i < op[2].length; i++) kids.push(QRID_whenArithValue(op[2][i], resolve));
  var bad = QRID_ratJoin(kids);
  return bad !== null ? bad : QRID_ratStep(op[1], kids);
}
/* One operation over worked-out operands. Twin of Logic::ratStep (the page pays no budget). */
function QRID_ratStep(op, kids){
  var r = QRID_ratArith(op, kids[0], kids.length > 1 ? kids[1] : null);
  return r.state === "ok" || r.state === "limit" ? r : { state: "none" };
}
/* One operand with no child, read as a number: a literal as written, a [field]
   by QRID_deltaNumber (resolve.arithNumber gives the field's decimal comma), a
   checkbox option as 1 or 0, and no answer for a checkbox marked with a
   Missing Data Code (QRID_checkboxCoded). Twin of Logic::arithLeaf. */
function QRID_whenArithLeaf(op, resolve){
  if(!QRID_whenIsLeaf(op)){ QRID_whenChildren(op); throw new Error('An operand of kind "' + op[0] + '" has no number.'); }
  if(op[0] === "lit") return QRID_arithNumber(op[1], false);
  var v, f = op[1];
  if(op[0] === "qref" || op[0] === "binding"){
    if(!resolve.extendedValues) throw new Error("Resolve extended references before browser evaluation.");
    v = resolve(QRID_whenRefKey(op), null, true);
    if(typeof resolve.isMissing === "function" && resolve.isMissing(v)) return { state: "none" };
    return QRID_arithNumber(v, op[0] === "qref" && typeof resolve.arithComma === "function" && resolve.arithComma(f));
  }
  v = resolve(f, op[2]);
  if(op[2] !== null){
    if(QRID_checkboxCoded(f, resolve)) return { state: "none" };
    return QRID_arithNumber(v === "1" ? "1" : "0", false);
  }
  if(typeof v !== "string") return { state: "none" };
  if(typeof resolve.isMissing === "function" && resolve.isMissing(v)) return { state: "none" };
  return QRID_arithNumber(v, typeof resolve.arithComma === "function" && resolve.arithComma(f));
}
/* Whether checkbox f is marked with one of the project's Missing Data Codes
   (resolve.codes): REDCap keeps the code as one more option ticked, read as
   any option is (resolve(f, code)). Twin of Logic::checkboxCoded (E8). */
function QRID_checkboxCoded(f, resolve){
  var cs = resolve.codes;
  if(!cs) return false;
  for(var i = 0; i < cs.length; i++) if(resolve(f, cs[i]) === "1") return true;
  return false;
}
/* A value as a rational for arithmetic: blank or not a number is none, past the
   digit limit the limit. Twin of Logic::arithNumber. */
function QRID_arithNumber(value, decimalComma){
  var n = QRID_deltaNumber(value, !!decimalComma);
  if(n === false) return { state: "limit" };
  if(n === null || n === "") return { state: "none" };
  var r = QRID_ratOf(n);
  return r.state === "ok" || r.state === "limit" ? r : { state: "none" };
}
/* Whether op under the text mode compares two values character for character:
   = or <> of a rule with "exact": true. The two values are then read as typed,
   a number field too, so 100 does not confirm 1e2 (AST-8). Twin of
   Logic::exactEquality. */
function QRID_whenExactEquality(op, caseSensitive){
  return caseSensitive === QRID_WHEN_EXACT && (op === "=" || op === "<>");
}
/* Whether the comparison is ordered (< > <= >=) and a plain [field] operand
   holds a Missing Data Code (resolve.isMissing), so it has no answer: [end] >=
   [start] with start UNK passes as a test and leaves a "when" inert, while =
   and <> read the code as itself (AST-10). Twin of Logic::codeCompared. */
function QRID_whenCodeCompared(ast, resolve){
  if(QRID_WHEN_ORDERED[ast[1]] !== true) return false;
  for(var s = 2; s <= 3; s++){
    var op = ast[s];
    if(op[0] === "ref" && op[2] === null && resolve.isMissing(resolve(op[1], null))) return true;
  }
  return false;
}
/* The value of field f as a condition reads it: a field that holds numbers
   (marks: field => "point" | "comma") as its number, written as NUM_RE
   (QRID_rangeNumber); anything else, or a value that is not a number,
   unchanged. Twin of Logic::numberValue. */
function QRID_numberValue(f, v, marks){
  if(!marks || typeof v !== "string" || !Object.prototype.hasOwnProperty.call(marks, f)) return v;
  var n = QRID_rangeNumber(v, marks[f] === "comma");
  return (n === null || n === "") ? v : n;
}
function QRID_whenOperandVal(op, resolve, exact){
  /* read as a [field] below, any other kind would be a field named after op[1] */
  if(!QRID_whenIsLeaf(op)){ QRID_whenChildren(op); throw new Error('An operand of kind "' + op[0] + '" has no single value.'); }
  if(op[0] === "qref" || op[0] === "binding"){
    if(!resolve.extendedValues) throw new Error("Resolve extended references before browser evaluation.");
    var xv = resolve(QRID_whenRefKey(op), null, true);
    return (!exact && op[0] === "qref" && op[2] === null && typeof resolve.numberValue === "function") ? resolve.numberValue(op[1], xv) : xv;
  }
  if(op[0] === "lit") return op[1];
  /* A page resolver may say how a field's value is compared (resolve.logicValue:
     a D-M-Y date as its stored Y-M-D, a number field as its number). A temporal
     "date" node reads the value raw, with the field's own format. An exact = or
     <> (exact) reads the value as stored but not as a number
     (resolve.exactValue, AST-8). */
  var v = resolve(op[1], op[2]);
  if(op[2] !== null) return v;
  if(exact && typeof resolve.exactValue === "function") return resolve.exactValue(op[1], v);
  return typeof resolve.logicValue === "function" ? resolve.logicValue(op[1], v) : v;
}
/* Evaluate against a value map (field => string, or field => {code:'0'|'1'}
   for checkboxes). Missing fields resolve to '' (checkbox refs to '0').
   numbers (field => "point" | "comma") names the fields that hold numbers,
   as the $numbers map of Logic::evaluate does; codes lists the project's
   Missing Data Codes, as its $codes does. */
function QRID_whenEvaluate(ast, values, blank, caseSensitive, numbers, codes){
  if(blank === undefined) blank = QRID_BLANK_PASSES;
  var resolve = function(f, code, extended){
    if(extended && (!values || !Object.prototype.hasOwnProperty.call(values, f) || values[f] === null || typeof values[f] === "object")) throw new Error("Unresolved extended reference.");
    var v = (values && Object.prototype.hasOwnProperty.call(values, f)) ? values[f] : null;
    if(code !== null){
      if(v !== null && typeof v === "object"){
        return (v[code] !== undefined && String(v[code]) === "1") ? "1" : "0";
      }
      return "0";
    }
    if(v === null || v === undefined || typeof v === "object") return "";
    return String(v);
  };
  resolve.extendedValues = true;
  if(numbers){
    resolve.arithComma = function(f){ return Object.prototype.hasOwnProperty.call(numbers, f) && numbers[f] === "comma"; };
    resolve.logicValue = resolve.numberValue = function(f, v){ return QRID_numberValue(f, v, numbers); };
    resolve.exactValue = function(f, v){ return v; };
  }
  if(Array.isArray(codes) && codes.length){
    var set = Object.create(null);
    for(var i = 0; i < codes.length; i++) set[String(codes[i])] = true;
    resolve.isMissing = function(v){ return QRID_codeIn(v, set); };
    resolve.codes = Object.keys(set);
  }
  return QRID_whenEvaluateWith(ast, resolve, blank, caseSensitive, false);
}
/* Space, tab, CR and LF off both ends, as PHP's trim($v, " \t\r\n") in Logic::compare.
   An index scan from each end (AST-8): the regex it replaces retried its end
   alternative from every character of a long inner run of spaces, so one
   check of a Notes value with 80,000 inner spaces took 3.8 s. */
function QRID_whenSpace(c){ return c === 32 || c === 9 || c === 13 || c === 10; }
/* Whether a value holds nothing a person could read: only NUL and the
   characters Unicode calls White_Space or Default_Ignorable_Code_Point, which
   a renderer draws as nothing (REQ-8, J3A-3; Logic::isBlank lists them).
   @UVREQUIRED asks it, and @UVJUSTIFY asks it of a reason, so a no-break
   space or a soft hyphen pasted into a field is no answer. An astral
   character is read from its two halves; a lone half holds something, as a
   value that is not valid UTF-8 does on the server. Twin of Logic::isBlank;
   tests/blank_fixture.json pins both. */
function QRID_blankUnit(c){
  return c === 0 || (c >= 9 && c <= 13) || c === 32 || c === 0x85 || c === 0xA0 || c === 0xAD || c === 0x34F || c === 0x61C
    || c === 0x115F || c === 0x1160 || c === 0x1680 || c === 0x17B4 || c === 0x17B5 || (c >= 0x180B && c <= 0x180F)
    || (c >= 0x2000 && c <= 0x200F) || (c >= 0x2028 && c <= 0x202F) || (c >= 0x205F && c <= 0x206F) || c === 0x3000
    || c === 0x3164 || (c >= 0xFE00 && c <= 0xFE0F) || c === 0xFEFF || c === 0xFFA0 || (c >= 0xFFF0 && c <= 0xFFF8);
}
function QRID_isBlank(v){
  var s = (v === null || v === undefined) ? "" : String(v);
  for(var i = 0; i < s.length; i++){
    var c = s.charCodeAt(i);
    if(c >= 0xD800 && c <= 0xDBFF && i + 1 < s.length){
      var d = s.charCodeAt(i + 1);
      if(d >= 0xDC00 && d <= 0xDFFF){
        var cp = (c - 0xD800) * 0x400 + (d - 0xDC00) + 0x10000;
        if((cp >= 0x1BCA0 && cp <= 0x1BCA3) || (cp >= 0x1D173 && cp <= 0x1D17A) || (cp >= 0xE0000 && cp <= 0xE0FFF)){ i++; continue; }
      }
      return false;
    }
    if(QRID_blankUnit(c)) continue;
    return false;
  }
  return true;
}
function QRID_whenTrim(v){
  var s = String(v), i = 0, j = s.length;
  while(i < j && QRID_whenSpace(s.charCodeAt(i))) i++;
  while(j > i && QRID_whenSpace(s.charCodeAt(j - 1))) j--;
  return (i === 0 && j === s.length) ? s : s.slice(i, j);
}
/* Numeric compare (exact decimal) iff BOTH trimmed sides match QRID_WHEN_NUM_RE,
   else string compare (ASCII-identical to PHP strcmp): A-Z folded to a-z first
   by default, exact when caseSensitive is true (see Logic::compare). */
/* ASCII-only case fold, twin of the strtr map in Logic::compare. Not
   toLowerCase() on the whole string: its Unicode mappings differ from PHP's
   (U+0130 lowercases to two code units here), and the two runtimes must agree. */
function QRID_whenFoldCase(v){
  return v.replace(/[A-Z]+/g, function(m){ return m.toLowerCase(); });
}
/* Code-point string comparison, matching PHP strcmp's byte order (UTF-8 byte order
   preserves code-point order for valid text). JS "<"/">" compare UTF-16 code UNITS,
   which rank an astral (>U+FFFF) character before U+E000..U+FFFF where its code
   point ranks after — so an ordered comparison of a non-ASCII field value would
   otherwise disagree between the browser and the server (F7). ASCII/BMP results are
   identical to plain "<"/">", so only astral-plane values change behavior. */
function QRID_cmpStr(a, b){
  a = String(a); b = String(b);
  var i = 0, j = 0, na = a.length, nb = b.length;
  while(i < na && j < nb){
    var ca = a.codePointAt(i), cb = b.codePointAt(j);
    if(ca !== cb) return ca < cb ? -1 : 1;
    i += ca > 0xFFFF ? 2 : 1;
    j += cb > 0xFFFF ? 2 : 1;
  }
  var ra = na - i, rb = nb - j;   /* one side is exhausted: the shorter string sorts first */
  return ra < rb ? -1 : (ra > rb ? 1 : 0);
}
/* Exact decimal comparison of two NUM_RE-shaped strings: -1, 0 or 1. Pure
   string work — no Number, no BigInt — because parseFloat silently merged
   distinct values above 2^53 (9007199254740992 === 9007199254740993), so the
   documented [id]=[id_confirm] recipe accepted two different identifiers
   (H-03). Twin of Logic::decCmp in php/Logic.php; tests/when_fixture.json and
   tests/when_fuzz_php.php pin the pair. Equivalences that MUST survive:
   "02"="2", "2.50"="2.5", ".5"="0.5", "-0"="0". */
function QRID_whenDecCmp(a, b){
  var sa = 1, sb = 1;
  if(a.length && (a.charAt(0) === "-" || a.charAt(0) === "+")){ sa = a.charAt(0) === "-" ? -1 : 1; a = a.slice(1); }
  if(b.length && (b.charAt(0) === "-" || b.charAt(0) === "+")){ sb = b.charAt(0) === "-" ? -1 : 1; b = b.slice(1); }
  var da = a.split("."), db = b.split(".");
  var ia = da[0].replace(/^0+/, ""), ib = db[0].replace(/^0+/, "");
  var fa = QRID_trimZerosRight(da.length > 1 ? da[1] : "");
  var fb = QRID_trimZerosRight(db.length > 1 ? db[1] : "");
  var za = (ia === "" && fa === ""), zb = (ib === "" && fb === "");
  if(za && zb) return 0;                     /* zero is unsigned: -0 === 0 */
  if(za) return sb > 0 ? -1 : 1;
  if(zb) return sa > 0 ? 1 : -1;
  if(sa !== sb) return sa > 0 ? 1 : -1;
  var mag = 0;
  if(ia.length !== ib.length){
    mag = ia.length > ib.length ? 1 : -1;
  } else if(ia !== ib){
    mag = ia > ib ? 1 : -1;                  /* equal length => lexicographic is numeric */
  } else {
    var n = Math.max(fa.length, fb.length);
    while(fa.length < n) fa += "0";
    while(fb.length < n) fb += "0";
    if(fa !== fb) mag = fa > fb ? 1 : -1;
  }
  return sa > 0 ? mag : -mag;
}
/* @UVRANGE: a typed or saved number as a NUM_RE string, "" for blank, or null
   when it is not a number. One comma is the decimal mark on a *_comma_decimal
   field. A number with an exponent (2.5E1, which REDCap's number validation
   accepts) is written out. Twin of Logic::normalizeNumber. */
function QRID_rangeNumber(value, decimalComma){
  var v = QRID_whenTrim(value == null ? "" : String(value));
  if(v === "") return "";
  if(decimalComma && v.split(",").length === 2 && v.indexOf(".") < 0) v = v.replace(",", ".");
  if(QRID_WHEN_NUM_RE.test(v)) return v;
  var p = QRID_exponentParts(v);
  if(p === null) return null;
  /* Past 70 places a number is past every limit (at most 64 characters), so
     it is judged as 10^70 or 10^-71 with its sign. */
  if(p.digits !== "" && p.point > 71) p = { sign: p.sign, digits: "1", point: 71 };
  else if(p.digits !== "" && p.point < -70) p = { sign: p.sign, digits: "1", point: -70 };
  return QRID_partsText(p);
}
var QRID_MAX_PLAIN = 4096;
/* @UVDELTA: a typed or saved number written out in full, "" for blank, null
   when it is not a number, false when written out it is longer than
   QRID_MAX_PLAIN characters. Never judged as 10^70 the way QRID_rangeNumber
   does: a change is the difference of two values. A number padded past
   QRID_MAX_PLAIN with zeros is written without them, as one with an exponent
   is: it is as long as its digits (DLT-4). Twin of Logic::deltaNumber. */
function QRID_deltaNumber(value, decimalComma){
  var v = QRID_whenTrim(value == null ? "" : String(value));
  if(v === "") return "";
  if(decimalComma && v.split(",").length === 2 && v.indexOf(".") < 0) v = v.replace(",", ".");
  if(QRID_WHEN_NUM_RE.test(v)){
    if(v.length <= QRID_MAX_PLAIN) return v;
    var unpadded = QRID_plainDecimal(v + "e0");
    return unpadded === null ? false : unpadded;
  }
  if(QRID_exponentParts(v) === null) return null;
  var plain = QRID_plainDecimal(v);
  return plain === null ? false : plain;
}
/* A number with an exponent written out digit for digit ("2.5E1" is "25",
   "5E0001" is "50"); null when not that shape or longer than QRID_MAX_PLAIN
   characters written out. Zero carries no sign. Twin of Logic::plainDecimal. */
function QRID_plainDecimal(s){
  var p = QRID_exponentParts(s);
  if(p === null || QRID_partsLength(p) > QRID_MAX_PLAIN) return null;
  return QRID_partsText(p);
}
/* A number with an exponent as 0.DIGITS x 10^POINT, or null. Twin of
   Logic::exponentParts. */
function QRID_exponentParts(s){
  var m = /^([+-]?)([0-9]*)(?:\.([0-9]*))?[eE]([+-]?)([0-9]+)$/.exec(String(s));
  if(!m) return null;
  var all = m[2] + (m[3] === undefined ? "" : m[3]);
  if(all === "") return null;
  var digits = all.replace(/^0+/, "");
  if(digits === "") return { sign: "", digits: "", point: 0 };
  var lead = all.length - digits.length;
  var e = m[5].replace(/^0+/, "");
  e = e.length > 9 ? 1000000000 : (e === "" ? 0 : parseInt(e, 10));
  return { sign: m[1] === "-" ? "-" : "", digits: QRID_trimZerosRight(digits),
           point: m[2].length - lead + (m[4] === "-" ? -e : e) };
}
function QRID_partsLength(p){
  var d = p.digits.length, pt = p.point;
  if(d === 0) return 1;
  return p.sign.length + (pt <= 0 ? 2 - pt + d : (pt >= d ? pt : d + 1));
}
function QRID_partsText(p){
  var d = p.digits, pt = p.point, t;
  if(d === "") return "0";
  if(pt <= 0) t = "0." + new Array(-pt + 1).join("0") + d;
  else if(pt >= d.length) t = d + new Array(pt - d.length + 1).join("0");
  else t = d.slice(0, pt) + "." + d.slice(pt);
  return p.sign + t;
}
/* A looked-up value (@UVEXISTS, @UVUNIQUE) without the space around it: space,
   tab, CR, LF, NUL, vertical tab and the no-break space. Twin of Logic::lookupTrim.
   A line break inside is one LF: a page reads a Notes field with LF, and
   REDCap saves what the browser posts, with CR LF (UNIQUE-7).
   An index scan from each end: a regex anchored at the end is retried from
   every position of a long run of spaces inside the value, which is quadratic. */
function QRID_lookupSpace(c){ return c === 32 || c === 9 || c === 13 || c === 10 || c === 0 || c === 11 || c === 160; }
function QRID_lookupTrim(v){
  var s = String(v), i = 0, j;
  if(s.indexOf("\r") >= 0) s = s.replace(/\r\n?/g, "\n");
  j = s.length;
  while(i < j && QRID_lookupSpace(s.charCodeAt(i))) i++;
  while(j > i && QRID_lookupSpace(s.charCodeAt(j - 1))) j--;
  return (i === 0 && j === s.length) ? s : s.slice(i, j);
}
/* A number in one written form ("007", "7.0" and "7" are all "7"), or null.
   mark "comma" reads one comma as the decimal mark. Twin of Logic::numberKey. */
function QRID_numberKey(s, mark){
  var v = QRID_lookupTrim(s);
  if(mark === "comma" && v.split(",").length === 2 && v.indexOf(".") < 0) v = v.replace(",", ".");
  if(!QRID_WHEN_NUM_RE.test(v)){ v = QRID_plainDecimal(v); if(v === null) return null; }
  var m = /^([+-]?)([0-9]*)(?:\.([0-9]*))?$/.exec(v);
  if(!m || (m[2] === "" && !m[3])) return null;
  var whole = m[2].replace(/^0+/, "") || "0", frac = QRID_trimZerosRight(m[3] || "");
  if(whole === "0" && frac === "") return "0";
  return (m[1] === "-" ? "-" : "") + whole + (frac === "" ? "" : "." + frac);
}
/* The form two looked-up values are compared in: a number in one written form
   when the field holds numbers, else the text, A-Z folded when fold. No Unicode
   normalisation, as on the server. Twin of Logic::lookupKey. */
function QRID_lookupKey(s, fold, mark){
  var v = QRID_lookupTrim(s);
  if(mark === "point" || mark === "comma"){ var n = QRID_numberKey(v, mark); if(n !== null) return "#" + n; }
  return "=" + (fold ? QRID_whenFoldCase(v) : v);
}
/* The @UVCONFIRM verdict for a pair of entries: first is the value of the
   field "of" names, second the value typed again. "none" when there is
   nothing to confirm: the first is blank and the second blank or a Missing
   Data Code, or the first holds a code and the second is blank or the same
   code. "missing" when the first holds a value and the second is blank.
   "differs" when they are not equal (a second with no first, a code against
   a value, a value against a code), "match" when they are. Blank is
   QRID_isBlank; codes: code => true, the page's own when left out. Twin of
   Logic::confirmVerdict; both read tests/confirm_fixture.json. */
function QRID_confirmVerdict(spec, first, second, codes){
  var set = (codes && typeof codes === "object") ? codes : QRID_MISSING_CODES;
  function scalar(v){ return (typeof v === "string" || typeof v === "number") ? String(v) : ""; }
  var a = scalar(first), b = scalar(second);
  if(QRID_isBlank(a)) return (QRID_isBlank(b) || QRID_codeIn(b, set)) ? "none" : "differs";
  if(QRID_codeIn(a, set)) return (QRID_isBlank(b) || QRID_phpTrim(b) === QRID_phpTrim(a)) ? "none" : "differs";
  if(QRID_isBlank(b)) return "missing";
  return QRID_confirmKey(spec, a) === QRID_confirmKey(spec, b) ? "match" : "differs";
}
/* s with PHP trim()'s set (space, tab, CR, LF, NUL, vertical tab) taken
   from both ends, as QRID_codeIn reads a code. */
function QRID_phpTrim(s){
  var t = String(s), i = 0, j = t.length, c;
  while(i < j && ((c = t.charCodeAt(i)) === 32 || c === 9 || c === 13 || c === 10 || c === 0 || c === 11)) i++;
  while(j > i && ((c = t.charCodeAt(j - 1)) === 32 || c === 9 || c === 13 || c === 10 || c === 0 || c === 11)) j--;
  return t.slice(i, j);
}
/* The form one @UVCONFIRM entry is compared in: with spec.digits the
   decimal digits of every script alone, kept as typed (Unicode Nd: "12٣"
   differs from "12"; "%..."; an entry with none is compared as text), else
   QRID_lookupKey with spec.mark ("point" or "comma" on a number field) and
   A-Z folded unless spec.caseSensitive. Twin of Logic::confirmKey. */
function QRID_confirmKey(spec, value){
  var v = String(value);
  spec = spec || {};
  if(spec.digits === true){
    var d = v.replace(/\P{Nd}+/gu, "");
    if(d !== "") return "%" + d;
  }
  var mark = (spec.mark === "point" || spec.mark === "comma") ? spec.mark : null;
  return QRID_lookupKey(v, spec.caseSensitive !== true, mark);
}
/* The @UVRANGE verdict: { tier: ok|soft|hard|inert, reason }. Bounds inclusive,
   exact decimal comparison. Twin of Logic::rangeVerdict; tests/range_fixture.json
   pins both. */
function QRID_rangeVerdict(spec, value){
  var n = QRID_rangeNumber(value, !!spec.decimalComma);
  if(n === "") return { tier: "inert", reason: null };
  if(n === null) return { tier: "hard", reason: "not-a-number" };
  function b(k){ return (spec[k] != null && spec[k] !== "") ? String(spec[k]) : null; }
  if(b("hardLo") !== null && QRID_whenDecCmp(n, b("hardLo")) < 0) return { tier: "hard", reason: "hard-low" };
  if(b("hardHi") !== null && QRID_whenDecCmp(n, b("hardHi")) > 0) return { tier: "hard", reason: "hard-high" };
  if(b("softLo") !== null && QRID_whenDecCmp(n, b("softLo")) < 0) return { tier: "soft", reason: "soft-low" };
  if(b("softHi") !== null && QRID_whenDecCmp(n, b("softHi")) > 0) return { tier: "soft", reason: "soft-high" };
  return { tier: "ok", reason: null };
}
/* The @UVDELTA verdict for a value against the earlier one: { verdict:
   ok|inert|up|down|invalid|unknown, reason: null|max|maxPct|not-a-number|
   earlier-not-a-number|too-long, change }. Exact decimals: the change by
   QRID_temporalSum, the percent limit by QRID_temporalMultiply
   (|change| * 100 against maxPct * |earlier|), never a division. An earlier
   value of 0 has no percent, so "maxPct" is not applied there. Twin of
   Logic::deltaVerdict; tests/delta_fixture.json pins both. */
function QRID_deltaVerdict(spec, value, earlier){
  var v = QRID_deltaNumber(value, !!spec.decimalComma), e = QRID_deltaNumber(earlier, !!spec.earlierComma);
  if(v === "") return { verdict: "inert", reason: null, change: null };
  /* The value itself can never be compared: too long (DLT-4), or, on a Text
     field with no validation (spec.strict), not a number (DLT-2). */
  if(v === false) return { verdict: "invalid", reason: "too-long", change: null };
  if(v === null && spec.strict === true) return { verdict: "invalid", reason: "not-a-number", change: null };
  if(e === "") return { verdict: "inert", reason: null, change: null };
  if(v === null) return { verdict: "unknown", reason: "not-a-number", change: null };
  if(e === null) return { verdict: "unknown", reason: "earlier-not-a-number", change: null };
  if(e === false) return { verdict: "unknown", reason: "too-long", change: null };
  var minus = e.charAt(0) === "-" ? e.slice(1) : "-" + e.replace(/^\+/, "");
  var change = QRID_temporalSum([v, minus]);
  if(change === null) return { verdict: "unknown", reason: "too-long", change: null };
  function lim(k){ return (typeof spec[k] === "string" && spec[k] !== "") ? spec[k] : null; }
  var max = lim("max"), pct = lim("maxPct"), base = e.replace(/^[+-]/, "");
  /* a percent of nothing: only "max" can judge */
  if(pct !== null && QRID_whenDecCmp(base, "0") === 0){
    pct = null;
    if(max === null) return { verdict: "inert", reason: null, change: change };
  }
  var sign = QRID_whenDecCmp(change, "0"), dir = spec.direction || "both";
  if(sign === 0 || (sign > 0 && dir === "down") || (sign < 0 && dir === "up")) return { verdict: "ok", reason: null, change: change };
  var way = sign > 0 ? "up" : "down", size = change.replace(/^-/, "");
  if(max !== null && QRID_whenDecCmp(size, max) > 0) return { verdict: way, reason: "max", change: change };
  if(pct !== null){
    var lhs = QRID_temporalMultiply(size, "100"), rhs = QRID_temporalMultiply(pct, base);
    if(lhs === null || rhs === null) return { verdict: "unknown", reason: "too-long", change: change };
    if(QRID_whenDecCmp(lhs, rhs) > 0) return { verdict: way, reason: "maxPct", change: change };
  }
  return { verdict: "ok", reason: null, change: change };
}
/* @UVRANGE growth references: the z-score of a measurement against an LMS
   table. Twin of php/GrowthReference.php; tests/growth_fixture.json and
   tests/who_golden.json pin both. A reference here is the page's copy
   (config.growth[id], GrowthReference::pageCopy): the index fields and the
   rows ("scale", "first", "male", "female"). */
var QRID_GROWTH_DAYS_PER_MONTH = 30.4375, QRID_GROWTH_MAX_Z_TEXT = 999.99;
/* The inputs a growth rule reads, as the suffix of its "range<Input>Op" keys. */
var QRID_GROWTH_INPUTS = ["Sex", "AgeDob", "AgeAt", "AgeDays", "AgeMonths", "By", "Measured"];
/* What a growth rule can return to fields ("return"): php/growth_outputs.json,
   read on the server by GrowthOutputs. */
/* @generated growth-outputs BEGIN — written from php/growth_outputs.json by tests/gen_mode_registry.cjs.
   Edit php/growth_outputs.json and re-run that script; never edit this block. */
var QRID_GROWTH_OUTPUTS = {
  "z": {"written":"number","needs":"measurement","places":"z","integer":false,"shapes":["value","column"],"label":"z-score"},
  "lower": {"written":"number","needs":"limit-low","places":"decimals","integer":true,"shapes":["value","column"],"unit":"measure","label":"lowest usual value"},
  "upper": {"written":"number","needs":"limit-high","places":"decimals","integer":true,"shapes":["value","column"],"unit":"measure","label":"highest usual value"},
  "range": {"written":"text","needs":"limit-any","places":"decimals","shapes":["value","column"],"label":"usual range"},
  "percentile": {"written":"number","needs":"measurement","places":"percentileDecimals","integer":true,"shapes":["value","column"],"label":"percentile"},
  "valueAtZ": {"written":"number","needs":"none","places":"decimals","integer":true,"param":{"min":"-6","max":"6","decimals":2},"shapes":["value","column","line"],"line":"z","unit":"measure","label":"value at z-score {param}"},
  "valueAtPercentile": {"written":"number","needs":"none","places":"decimals","integer":true,"param":{"min":"0.1","max":"99.9","decimals":2},"shapes":["value","column","line"],"line":"percentiles","unit":"measure","label":"value at percentile {param}"},
  "age": {"written":"number","needs":"none","places":"axis","integer":false,"shapes":["column"],"unit":"axis","label":"{axis}"},
  "value": {"written":"number","needs":"measurement","places":"typed","integer":false,"shapes":["column"],"unit":"measure","label":"{measure}"}
};
/* @generated growth-outputs END */
/* What WHO's correction for how the child was measured adds: to the
   measurement (corrects "measurement") or to the length or height (corrects
   "axis"), as the reference's "position" says. 0 when it corrects the other
   one, has nothing for this position (or position is null), or a "from" or
   "below" age excludes axis position x (null: not known). x is the position
   the table reads (QRID_growthReadX), not the age as typed (RNG-2). Server
   twin: GrowthReference::positionAdd. */
function QRID_growthPositionAdd(ref, position, x, corrects){
  var p = ref && ref.position;
  if(!p || position === null || !Object.prototype.hasOwnProperty.call(p, position) || p.corrects !== corrects) return 0;
  var s = p[position];
  if(s.from !== undefined && !(x !== null && x >= parseFloat(s.from))) return 0;
  if(s.below !== undefined && !(x !== null && x < parseFloat(s.below))) return 0;
  return parseFloat(s.add);
}
/* Where on the reference's axis a measurement sits. `input` holds what the
   rule supplied: days or months (a number as text), dobDays and atDays (whole
   days since 1970-01-01, null for a blank date), or by (cm, as text); comma
   reads a decimal comma in days, months or by. byAdd is added to by first
   (QRID_growthPositionAdd), so the "valid" range judges the corrected length.
   Returns { state: "ok", x } or { state: "blank"|"outside"|"invalid", why }. */
function QRID_growthAxis(ref, input){
  var comma = !!input.comma;
  function inRange(x, what){
    var v = ref.valid, ok = x >= parseFloat(v.min) &&
      (v.max !== undefined ? x <= parseFloat(v.max) : x < parseFloat(v.below));
    if(ok) return { state: "ok", x: x };
    var range = v.min + " to " + (v.max !== undefined ? v.max : "under " + v.below) + " " + ref.axisUnit;
    return { state: "outside", why: "the " + what + " is outside the reference (" + range + ")" };
  }
  var n;
  if(ref.axis !== "age"){
    var by = QRID_whenTrim(input.by == null ? "" : String(input.by));
    if(by === "") return { state: "blank", why: "the " + ref.axis + " is blank" };
    n = QRID_rangeNumber(by, comma);
    if(n === null || n === "") return { state: "invalid", why: "the " + ref.axis + " is not a number" };
    return inRange(input.byAdd ? parseFloat(n) + input.byAdd : parseFloat(n), ref.axis);
  }
  var x;
  if(input.hasOwnProperty("dobDays") || input.hasOwnProperty("atDays")){
    if(input.dobDays == null || input.atDays == null) return { state: "blank", why: "the date of birth or the date of the measurement is blank" };
    var days = input.atDays - input.dobDays;
    if(days < 0) return { state: "outside", why: "the measurement is dated before the birth" };
    x = ref.axisUnit === "days" ? days : days / QRID_GROWTH_DAYS_PER_MONTH;
  } else {
    var unit = input.days != null ? "days" : (input.months != null ? "months" : null);
    var raw = unit === null ? "" : QRID_whenTrim(String(input[unit]));
    if(raw === "") return { state: "blank", why: "the age is blank" };
    n = QRID_rangeNumber(raw, comma);
    if(n === null || n === "") return { state: "invalid", why: "the age is not a number" };
    var v = parseFloat(n);
    if(v < 0) return { state: "outside", why: "the age is below 0" };
    x = unit === ref.axisUnit ? v : (unit === "months" ? v * QRID_GROWTH_DAYS_PER_MONTH : v / QRID_GROWTH_DAYS_PER_MONTH);
  }
  return inRange(x, "age");
}
/* L, M and S at x for "male" or "female", or null when the table has no row. */
function QRID_growthLms(ref, sex, x){
  var rows = ref[sex], s = ref.scale;
  function row(key){ var i = key - ref.first; return (i >= 0 && i < rows.length) ? rows[i] : null; }
  if(ref.lookup === "round"){
    var k = x * s, f = Math.floor(k);
    return row(k - f >= 0.5 ? f + 1 : f);
  }
  if(ref.lookup === "floor") return row(Math.floor(x * s));
  /* linear, as WHO's own code does it */
  var lowKey = Math.floor(x * s), lo = row(lowKey);
  if(lo === null) return null;
  var diff = (x - lowKey / s) / (1 / s);
  if(!(diff > 0)) return lo;
  var hi = row(lowKey + 1);
  if(hi === null) return null;
  return [lo[0] + diff * (hi[0] - lo[0]), lo[1] + diff * (hi[1] - lo[1]), lo[2] + diff * (hi[2] - lo[2])];
}
/* The unrounded z-score, or null. An L nearer 0 than QRID_GROWTH_MIN_L (a
   row read between two of opposite sign) takes the L = 0 formula, where
   Math.pow(y / m, l) would be 1 for every y. Twin of GrowthReference::zRaw. */
var QRID_GROWTH_MIN_L = 0.000001;
function QRID_growthZRaw(y, lms, restricted){
  var l = lms[0], m = lms[1], s = lms[2], z, sd;
  if(Math.abs(l) < QRID_GROWTH_MIN_L){
    z = Math.log(y / m) / s;
    sd = function(k){ return m * Math.exp(s * k); };
  } else {
    z = (Math.pow(y / m, l) - 1) / (s * l);
    sd = function(k){ return m * Math.pow(1 + l * s * k, 1 / l); };
  }
  if(restricted && isFinite(z)){
    var sd3;
    if(z > 3){ sd3 = sd(3); z = 3 + (y - sd3) / (sd3 - sd(2)); }
    else if(z < -3){ sd3 = sd(-3); z = -3 + (y - sd3) / (sd(-2) - sd3); }
  }
  return isFinite(z) ? z : null;
}
/* z rounded to two decimals, half away from zero, as text; beyond
   +-QRID_GROWTH_MAX_Z_TEXT it is written as that bound. */
function QRID_growthZText(z){
  z = Math.max(-QRID_GROWTH_MAX_Z_TEXT, Math.min(QRID_GROWTH_MAX_Z_TEXT, z));
  var n = Math.floor(Math.abs(z) * 100 + 0.5);
  var frac = String(n % 100);
  return (z < 0 && n !== 0 ? "-" : "") + Math.floor(n / 100) + "." + (frac.length < 2 ? "0" + frac : frac);
}
/* A typed measurement: { state: "ok", y, exact } | { state: "blank"|"not-a-number"|"not-positive" }.
   exact is the measurement in the reference's unit as decimal text and y the
   double nearest to it. A rule's "measureScale" multiplies the typed text as
   decimals (QRID_temporalMultiply): 5600 * 0.001 as doubles is
   5.6000000000000005, beyond a limit of 5.6 (RNG-1). exact is null only when
   the product has too many digits; the doubles then serve. Twin:
   GrowthReference::measure. */
function QRID_growthMeasure(text, decimalComma, scale){
  var n = QRID_rangeNumber(text, !!decimalComma);
  if(n === "") return { state: "blank" };
  if(n === null) return { state: "not-a-number" };
  var y = parseFloat(n), exact = n;
  if(!(y > 0)) return { state: "not-positive" };
  if(scale != null){
    exact = QRID_temporalMultiply(n, String(scale));
    y = exact === null ? y * parseFloat(scale) : parseFloat(exact);
  }
  return { state: "ok", y: y, exact: exact };
}
/* "plausible-low" | "plausible-high" | null: y (in the reference's unit)
   against a rule's "plausible" limits, texts or null. exact is the
   measurement as decimal text (QRID_growthMeasure), compared digit for digit;
   without it the doubles are compared. Twin: GrowthReference::plausible. */
function QRID_growthPlausible(y, lo, hi, exact){
  if(typeof exact === "string" && QRID_WHEN_NUM_RE.test(exact)){
    if(lo != null && QRID_whenDecCmp(exact, String(lo)) < 0) return "plausible-low";
    if(hi != null && QRID_whenDecCmp(exact, String(hi)) > 0) return "plausible-high";
    return null;
  }
  if(lo != null && y < parseFloat(lo)) return "plausible-low";
  if(hi != null && y > parseFloat(hi)) return "plausible-high";
  return null;
}
/* { state: "ok", z } | { state: "outside" } (the table has no row there) */
function QRID_growthZScore(ref, sex, x, y){
  var lms = QRID_growthLms(ref, sex, x);
  if(lms === null) return { state: "outside" };
  var z = QRID_growthZRaw(y, lms, ref.adjust === "who-restricted");
  /* no finite z (a measurement past what the formula holds): beyond every
     limit on its side of the median. Twin: GrowthReference::zScore. */
  if(z === null) z = y > lms[1] ? QRID_GROWTH_MAX_Z_TEXT : -QRID_GROWTH_MAX_Z_TEXT;
  return { state: "ok", z: QRID_growthZText(z) };
}
/* The measurement that scores z against L, M and S, or null when none above 0
   does: the inverse of QRID_growthZRaw, with the same restriction beyond +-3 SD.
   Twin of GrowthReference::valueAt. */
function QRID_growthValueAt(z, lms, restricted){
  var l = lms[0], m = lms[1], s = lms[2], y, sd, a;
  if(Math.abs(l) < QRID_GROWTH_MIN_L){
    sd = function(k){ return m * Math.exp(s * k); };
  } else {
    sd = function(k){ var b = 1 + l * s * k; return b > 0 ? m * Math.pow(b, 1 / l) : NaN; };
  }
  if(restricted && z > 3){ a = sd(3); y = a + (z - 3) * (a - sd(2)); }
  else if(restricted && z < -3){ a = sd(-3); y = a + (z + 3) * (sd(-2) - a); }
  else y = sd(z);
  return (isFinite(y) && y > 0) ? y : null;
}
/* The bound of one limit as a count of units of 10^-decimals of the measured
   field's unit: the smallest measurement the verdict passes for a low limit,
   the largest for a high one, or null. A measurement passes when its text,
   read as a typed value is (QRID_growthMeasure, times scale), scores a
   two-decimal z-score inside the limit, so a value at the bound passes and
   one unit beyond it does not. Found by halving between two measurements
   that bracket the edge. Twin of GrowthReference::bound. */
var QRID_GROWTH_MAX_BOUND_UNITS = 1e15, QRID_GROWTH_BOUND_BRACKETS = [0.02, 0.01, 0.006];
function QRID_growthBound(ref, sex, x, lim, decimals, low, scale){
  var lms = QRID_growthLms(ref, sex, x);
  if(lms === null) return null;
  var restricted = ref.adjust === "who-restricted";
  var f = (scale === null || scale === undefined) ? 1 : parseFloat(scale);
  lim = String(lim);
  function passes(k){
    if(k < 1) return false;     /* a measurement at or below 0 is none */
    var m = QRID_growthMeasure(QRID_growthUnitsText(k, decimals), false, scale);
    if(m.state !== "ok") return false;
    var z = QRID_growthZRaw(m.y, lms, restricted);
    if(z === null) z = m.y > lms[1] ? QRID_GROWTH_MAX_Z_TEXT : -QRID_GROWTH_MAX_Z_TEXT;
    var c = QRID_whenDecCmp(QRID_growthZText(z), lim);
    return low ? c >= 0 : c <= 0;
  }
  function units(z){
    var v = QRID_growthValueAt(z, lms, restricted);
    if(v === null) return null;
    var n = v / f * Math.pow(10, decimals);
    return (isFinite(n) && n <= QRID_GROWTH_MAX_BOUND_UNITS) ? n : null;
  }
  var inside = null, outside = null, b;
  for(b = 0; b < QRID_GROWTH_BOUND_BRACKETS.length; b++){
    var dz = QRID_GROWTH_BOUND_BRACKETS[b];
    if(inside === null) inside = units(parseFloat(lim) + (low ? dz : -dz));
    if(outside === null) outside = units(parseFloat(lim) + (low ? -dz : dz));
  }
  var pin, pout;
  if(low){
    if(inside === null) return null;
    pin = Math.ceil(inside) + 1;
    pout = outside === null ? 0 : Math.max(0, Math.floor(outside) - 1);
  } else {
    if(outside === null) return null;
    pout = Math.ceil(outside) + 1;
    pin = inside === null ? 1 : Math.max(1, Math.floor(inside) - 1);
  }
  if(Math.max(pin, pout) > QRID_GROWTH_MAX_BOUND_UNITS || !passes(pin) || passes(pout)) return null;
  while(Math.abs(pin - pout) > 1){
    var mid = Math.floor((pin + pout) / 2);
    if(passes(mid)) pin = mid;
    else pout = mid;
  }
  return pin;
}
/* units of 10^-decimals as text with all its decimals: (77, 1) is "7.7". */
function QRID_growthUnitsText(units, decimals){
  var a = Math.abs(units), sign = units < 0 ? "-" : "";
  if(decimals === 0) return sign + a;
  var p = Math.pow(10, decimals), f = String(a % p);
  return sign + Math.floor(a / p) + "." + new Array(decimals - f.length + 1).join("0") + f;
}
/* A number as text with the decimal mark of the field it is written to. */
function QRID_growthMarkText(text, comma){ return comma ? String(text).replace(/\./g, ",") : String(text); }
/* The outputs this engine computes: QRID_growthOutputs makes the first four,
   QRID_growthOutput the rest. Twin of GrowthReference::COMPUTED;
   tests/gen_mode_registry.cjs fails when the catalog names another. The
   decimals a rule may ask for are the server's too (GrowthReference
   MAX_DECIMALS, MAX_PERCENTILE_DECIMALS, DEFAULT_PERCENTILE_DECIMALS;
   tests/growth_outputs_php.php compares them). */
var QRID_GROWTH_COMPUTED = ["z", "lower", "upper", "range", "percentile", "valueAtZ", "valueAtPercentile", "age", "value"];
var QRID_GROWTH_MAX_DECIMALS = 6, QRID_GROWTH_MAX_PERCENTILE_DECIMALS = 3, QRID_GROWTH_DEFAULT_PERCENTILE_DECIMALS = 1;
/* A key read against the catalog (QRID_GROWTH_OUTPUTS): { of, param, spec },
   or null when it names no output, one this engine does not compute, one
   without the shape asked for ("value", a "return" key, by default;
   "column", a column of the page table), or its parameter is out of range.
   Twin of GrowthOutputs::parse, which says why a key is refused. */
function QRID_growthOutputOf(key, shape){
  if(typeof key !== "string") return null;
  var colon = key.indexOf(":");
  var id = colon < 0 ? key : key.slice(0, colon), param = colon < 0 ? null : key.slice(colon + 1);
  if(!Object.prototype.hasOwnProperty.call(QRID_GROWTH_OUTPUTS, id) || QRID_GROWTH_COMPUTED.indexOf(id) < 0) return null;
  var spec = QRID_GROWTH_OUTPUTS[id];
  if(!spec.shapes || spec.shapes.indexOf(shape || "value") < 0) return null;
  if(!spec.param) return param === null ? { of: id, param: null, spec: spec } : null;
  var d = spec.param.decimals;
  var re = new RegExp("^-?(?:0|[1-9][0-9]*)" + (d > 0 ? "(?:\\.[0-9]{1," + d + "})?" : "") + "$");
  if(param === null || !re.test(param) || QRID_whenDecCmp(param, spec.param.min) < 0
      || QRID_whenDecCmp(param, spec.param.max) > 0) return null;
  return { of: id, param: param, spec: spec };
}
/* One value other than the four QRID_growthOutputs makes: percentile (null
   without a measurement), valueAtZ or valueAtPercentile, age (the axis
   value, QRID_growthAxisText) or value (the measurement as typed, trimmed;
   null without one), as text with a decimal point, or null. places is the
   decimals it is written with. Twin of GrowthReference::output. */
function QRID_growthOutput(ref, sex, x, y, of, param, places, scale, typed){
  if(scale === undefined) scale = null;
  if(of === "age") return QRID_growthAxisText(x);
  if(of === "value"){
    var t = (typed === null || typeof typed === "undefined") ? "" : QRID_whenTrim(String(typed));
    return t === "" ? null : t;
  }
  if(of === "percentile") return (y === null || y === undefined) ? null : QRID_growthPercentile(ref, sex, x, y, places);
  var z = QRID_growthLineZ(of, param);
  return z === null ? null : QRID_growthValueAtText(ref, sex, x, z, places, scale);
}
/* The z-score output of stands for at parameter param (valueAtZ: the z-score;
   valueAtPercentile: the quantile of the percentile), or null. A chart curve
   is the measurement at this z-score. Twin of GrowthReference::lineZ. */
function QRID_growthLineZ(of, param){
  if(of === "valueAtZ") return parseFloat(param);
  if(of !== "valueAtPercentile") return null;
  var z = QRID_growthNormalQuantile(parseFloat(param) / 100);
  return isFinite(z) ? z : null;
}
/* An axis value as text, half away from zero to two decimals, no trailing
   zeros ("365", "12.5", "13.14"); null when not finite. Twin of
   GrowthReference::axisText. */
function QRID_growthAxisText(x){
  if(typeof x !== "number" || !isFinite(x)) return null;
  var n = QRID_growthRoundedUnits(Math.abs(x), 2);
  if(n === null) return null;
  var t = QRID_growthUnitsText(n, 2).replace(/0+$/, "").replace(/\.$/, "");
  return (x < 0 && n !== 0 ? "-" : "") + t;
}
/* The percentile of y: 100 times the normal distribution function of its
   unrounded z-score. Twin of GrowthReference::percentile. */
function QRID_growthPercentile(ref, sex, x, y, places){
  var lms = QRID_growthLms(ref, sex, x);
  if(lms === null) return null;
  var z = QRID_growthZRaw(y, lms, ref.adjust === "who-restricted");
  return QRID_growthPercentileText(z === null ? (y > lms[1] ? 1 : 0) : QRID_growthNormalCdf(z), places);
}
/* A probability as a percentile with places decimals, half away from zero,
   kept one unit inside 0 and 100 (0.1 to 99.9 at one decimal). Twin of
   GrowthReference::percentileText. */
function QRID_growthPercentileText(cum, places){
  if(typeof cum !== "number" || !isFinite(cum)) return null;
  var top = Math.pow(10, places + 2);
  var n = QRID_growthRoundedUnits(Math.max(0, Math.min(1, cum)) * 100, places);
  return QRID_growthUnitsText(Math.max(1, Math.min(top - 1, n)), places);
}
/* v (finite, 0 or more) as a count of units of 10^-d, or null: rounded to 15
   significant digits (a decimal tie such as a median of 9.165 stays a tie),
   then half away from zero to d decimals, both done here on the first 40
   digits of toExponential(39), which PHP's sprintf("%.39e") gives the same.
   The same text for the same double: Math.pow, exp and log can differ from
   PHP's by one unit in the last place (RNG-10, see the server twin).
   Twin of GrowthReference::roundedUnits. */
function QRID_growthRoundedUnits(v, d){
  if(typeof v !== "number" || !isFinite(v) || v < 0) return null;
  if(v === 0) return 0;
  var s = v.toExponential(39), exp = parseInt(s.substring(s.indexOf("e") + 1), 10);
  var n15 = parseInt(s.charAt(0) + s.substring(2, 16), 10) + (s.charCodeAt(16) - 48 >= 5 ? 1 : 0);
  if(n15 >= 1e15){ n15 = 1e14; exp++; }
  var digits = String(n15), shift = exp - 14 + d;
  if(shift >= 0) return shift > 3 ? null : n15 * Math.pow(10, shift);
  var keep = 15 + shift;
  if(keep < 0) return 0;
  var n = keep === 0 ? 0 : parseInt(digits.substring(0, keep), 10);
  return digits.charCodeAt(keep) - 48 >= 5 ? n + 1 : n;
}
/* The measurement that scores z at x, in the measured field's unit, to places
   decimals, or null (also when it rounds to 0, or past
   QRID_GROWTH_MAX_BOUND_UNITS units, as a bound would). Twin of
   GrowthReference::valueAtText. */
function QRID_growthValueAtText(ref, sex, x, z, places, scale){
  var lms = QRID_growthLms(ref, sex, x);
  if(lms === null) return null;
  var v = QRID_growthValueAt(z, lms, ref.adjust === "who-restricted");
  if(v === null) return null;
  var f = (scale === null || scale === undefined) ? 1 : parseFloat(scale);
  var n = QRID_growthRoundedUnits(v / f, places);
  if(n === null || n < 1 || n > QRID_GROWTH_MAX_BOUND_UNITS) return null;
  return QRID_growthUnitsText(n, places);
}
/* The standard normal distribution function, lower tail: Cody's algorithm 715
   (Cody 1969, Mathematics of Computation 23, 631-637; ACM TOMS 19, 1993) as
   R's pnorm() computes it, with the same constants and cut-offs (R is under
   the GPL: data/NOTICE.md); agrees
   with R 4.6.1 to 1e-15 relative, and gives 0 below x = -37.5193. Twin of
   GrowthReference::normalCdf; tests/growth_normal_golden.json pins both. */
var QRID_NORM_A = [2.2352520354606839287, 161.02823106855587881, 1067.6894854603709582, 18154.981253343561249,
                   0.065682337918207449113];
var QRID_NORM_B = [47.20258190468824187, 976.09855173777669322, 10260.932208618978205, 45507.789335026729956];
var QRID_NORM_C = [0.39894151208813466764, 8.8831497943883759412, 93.506656132177855979, 597.27027639480026226,
                   2494.5375852903726711, 6848.1904505362823326, 11602.651437647350124, 9842.7148383839780218,
                   1.0765576773720192317e-8];
var QRID_NORM_D = [22.266688044328115691, 235.38790178262499861, 1519.377599407554805, 6485.558298266760755,
                   18615.571640885098091, 34900.952721145977266, 38912.003286093271411, 19685.429676859990727];
var QRID_NORM_P = [0.21589853405795699, 0.1274011611602473639, 0.022235277870649807, 0.001421619193227893466,
                   2.9112874951168792e-5, 0.02307344176494017303];
var QRID_NORM_Q = [1.28426009614491121, 0.468238212480865118, 0.0659881378689285515, 0.00378239633202758244,
                   7.29751555083966205e-5];
function QRID_growthNormalCdf(x){
  if(x !== x) return NaN;
  var y = Math.abs(x), xnum, xden, xsq, del, temp, cum, i;
  if(y <= 0.67448975){
    xnum = 0; xden = 0;
    if(y > 1.1102230246251565e-16){
      xsq = x * x; xnum = QRID_NORM_A[4] * xsq; xden = xsq;
      for(i = 0; i < 3; i++){ xnum = (xnum + QRID_NORM_A[i]) * xsq; xden = (xden + QRID_NORM_B[i]) * xsq; }
    }
    return 0.5 + x * (xnum + QRID_NORM_A[3]) / (xden + QRID_NORM_B[3]);
  }
  if(y <= 5.656854249492380195206754896838){
    xnum = QRID_NORM_C[8] * y; xden = y;
    for(i = 0; i < 7; i++){ xnum = (xnum + QRID_NORM_C[i]) * y; xden = (xden + QRID_NORM_D[i]) * y; }
    temp = (xnum + QRID_NORM_C[7]) / (xden + QRID_NORM_D[7]);
    xsq = Math.floor(y * 16) / 16;
    del = (y - xsq) * (y + xsq);
    cum = Math.exp(-xsq * xsq * 0.5) * Math.exp(-del * 0.5) * temp;
    return x > 0 ? 1 - cum : cum;
  }
  if(-37.5193 < x && x < 8.2924){
    xsq = 1 / (x * x); xnum = QRID_NORM_P[5] * xsq; xden = xsq;
    for(i = 0; i < 4; i++){ xnum = (xnum + QRID_NORM_P[i]) * xsq; xden = (xden + QRID_NORM_Q[i]) * xsq; }
    temp = xsq * (xnum + QRID_NORM_P[4]) / (xden + QRID_NORM_Q[4]);
    temp = (0.398942280401432677939946059934 - temp) / y;
    xsq = (x < 0 ? -Math.floor(-x * 16) : Math.floor(x * 16)) / 16;
    del = (x - xsq) * (x + xsq);
    cum = Math.exp(-xsq * xsq * 0.5) * Math.exp(-del * 0.5) * temp;
    return x > 0 ? 1 - cum : cum;
  }
  return x > 0 ? 1 : 0;
}
/* The quantile of the standard normal distribution: Wichura's AS241 (PPND16:
   Wichura 1988, Applied Statistics 37, 477-484) as R's qnorm() computes it,
   with the same constants and branches (R is under the GPL: data/NOTICE.md),
   agreeing with R 4.6.1 to 1e-15 relative; -Infinity at 0, Infinity at 1,
   NaN outside.
   Twin of GrowthReference::normalQuantile. */
function QRID_growthNormalQuantile(p){
  if(p !== p || p < 0 || p > 1) return NaN;
  if(p === 0) return -Infinity;
  if(p === 1) return Infinity;
  var q = p - 0.5, r, val;
  if(Math.abs(q) <= 0.425){
    r = 0.180625 - q * q;
    return q * (((((((r * 2509.0809287301226727 + 33430.575583588128105) * r + 67265.770927008700853) * r
              + 45921.953931549871457) * r + 13731.693765509461125) * r + 1971.5909503065514427) * r
              + 133.14166789178437745) * r + 3.387132872796366608)
      / (((((((r * 5226.495278852545925 + 28729.085735721942674) * r + 39307.89580009271061) * r
              + 21213.794301586595867) * r + 5394.1960214247511077) * r + 687.1870074920579083) * r
              + 42.313330701600911252) * r + 1);
  }
  r = Math.sqrt(-Math.log(q < 0 ? p : 1 - p));
  if(r <= 5){
    r -= 1.6;
    val = (((((((r * 7.7454501427834140764e-4 + 0.0227238449892691845833) * r + 0.24178072517745061177) * r
              + 1.27045825245236838258) * r + 3.64784832476320460504) * r + 5.7694972214606914055) * r
              + 4.6303378461565452959) * r + 1.42343711074968357734)
      / (((((((r * 1.05075007164441684324e-9 + 5.475938084995344946e-4) * r + 0.0151986665636164571966) * r
              + 0.14810397642748007459) * r + 0.68976733498510000455) * r + 1.6763848301838038494) * r
              + 2.05319162663775882187) * r + 1);
  } else {
    r -= 5;
    val = (((((((r * 2.01033439929228813265e-7 + 2.71155556874348757815e-5) * r + 0.0012426609473880784386) * r
              + 0.026532189526576123093) * r + 0.29656057182850489123) * r + 1.7848265399172913358) * r
              + 5.4637849111641143699) * r + 6.6579046435011037772)
      / (((((((r * 2.04426310338993978564e-15 + 1.4215117583164458887e-7) * r + 1.8463183175100546818e-5) * r
              + 7.868691311456132591e-4) * r + 0.0148753612908506148525) * r + 0.13692988092273580531) * r
              + 0.59983220655588793769) * r + 1);
  }
  return q < 0 ? -val : val;
}
/* What a rule that returns values writes for one child: { z, lower, upper,
   range }, each text or null (nothing to write). y is in the reference's
   unit; the bounds are in the measured field's (divided by scale). limits is
   { lo, hi }, each a z limit as text or null. The range names unit when
   given, else the reference's unit when there is no scale, else none. Twin
   of GrowthReference::outputs. */
function QRID_growthOutputs(ref, sex, x, y, limits, decimals, comma, scale, unit){
  var out = { z: null, lower: null, upper: null, range: null };
  if(scale === undefined) scale = null;
  if(y !== null && y !== undefined){
    var z = QRID_growthZScore(ref, sex, x, y);
    if(z.state === "ok") out.z = z.z;
  }
  var want = { lo: false, hi: false };
  var sides = [["lo", "lower", true], ["hi", "upper", false]];
  for(var i = 0; i < sides.length; i++){
    var lim = limits ? limits[sides[i][0]] : null;
    if(lim === null || lim === undefined || lim === "") continue;
    want[sides[i][0]] = true;
    var k = QRID_growthBound(ref, sex, x, lim, decimals, sides[i][2], scale);
    if(k !== null) out[sides[i][1]] = QRID_growthUnitsText(k, decimals);
  }
  if((want.lo || want.hi) && (!want.lo || out.lower !== null) && (!want.hi || out.upper !== null)){
    unit = (typeof unit === "string" && unit !== "") ? " " + unit : (scale === null ? " " + ref.unit : "");
    if(want.lo && want.hi){
      if(QRID_whenDecCmp(out.lower, out.upper) <= 0){
        out.range = QRID_growthMarkText(out.lower, comma) + " to " + QRID_growthMarkText(out.upper, comma) + unit;
      }
    } else if(want.lo){
      out.range = "at least " + QRID_growthMarkText(out.lower, comma) + unit;
    } else {
      out.range = "at most " + QRID_growthMarkText(out.upper, comma) + unit;
    }
  }
  return out;
}
/* A rule that returns values (@UVRANGE "return") writes them into other fields
   of the form. QRID_returnDepth bounds how far one write may set off another
   rule's write (a field one rule returns can be the measurement of another),
   so a cycle of rules ends instead of looping. */
var QRID_returnDepth = 0, QRID_RETURN_DEPTH_MAX = 4;
/* Whether two texts are the same number: "7.70" and "7.7", "7,7" and "7.7". */
function QRID_sameNumber(a, b){
  a = QRID_whenTrim(a).replace(",", "."); b = QRID_whenTrim(b).replace(",", ".");
  return QRID_WHEN_NUM_RE.test(a) && QRID_WHEN_NUM_RE.test(b) && QRID_whenDecCmp(a, b) === 0;
}
/* The element a returned value is written to: a dropdown's <select> (REDCap
   may put a hidden mirror input of the same name before it), else the input
   or textarea named after the field (for a radio, yes/no or true/false field
   that is the hidden mirror holding the code). */
function QRID_returnElement(name){
  var els = document.getElementsByName ? document.getElementsByName(name) : [];
  var input = null;
  for(var i = 0; i < els.length; i++){
    var tag = (els[i].tagName || "").toLowerCase();
    if(tag === "select") return els[i];
    if(!input && (tag === "input" || tag === "textarea")) input = els[i];
  }
  return input;
}
/* The option of a <select> that carries code, or null. */
function QRID_selectOption(sel, code){
  var opts = sel.options || [];
  for(var i = 0; i < opts.length; i++) if(opts[i] && opts[i].value === code) return opts[i];
  return null;
}
/* Put a returned value into its field; true when the field changed. Nothing
   is written when the page does not carry the field (another page of a
   survey) or it already holds the value, or the same number spelled another
   way (unless exact: a Text field that holds text, where "007" is not "7").
   A dropdown or a radio, yes/no or true/false field takes only a code it
   offers: when @HIDECHOICE or another rule (@UVCHOICES) took the option off
   the page, the field is emptied instead of keeping the previous entry's
   code, and its name goes into lost (when given) so the caller can say why.
   A dropdown's autocomplete companion shows the option's label. A radio gets
   the code in its hidden mirror and the matching button checked, every
   button unchecked for "". announce is false for the fill made when the page
   opens: it must not mark the form as changed, and the save writes the value
   either way. Otherwise REDCap hears an input and a change event, as from
   typing, and the calculations and branching logic that read the field run.
   Server twin: UniversalValidator::applyReturns. */
function QRID_writeReturned(name, text, announce, exact, lost, still){
  /* A form the person may only read, or a locked one, shows the record as
     saved (config.formReadOnly, EXS-2): nothing is written into it. */
  if(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.formReadOnly === true) return false;
  var el = QRID_returnElement(name);
  if(!el || typeof el.value !== "string") return false;
  var cur = el.value;
  if(cur === text) return false;
  if(!exact && text !== "" && cur !== "" && QRID_sameNumber(cur, text)) return false;
  var isSelect = (el.tagName || "").toLowerCase() === "select";
  var radios = (!isSelect && document.getElementsByName) ? document.getElementsByName(name + "___radio") : [];
  var opt = null;   /* the option or button that carries the code */
  if(text !== ""){
    if(isSelect) opt = QRID_selectOption(el, text);
    /* A radio whose row an @UVCHOICES filter hid is not offered either: a
       dropdown's hidden option is parked off the list, a radio's row only
       hidden, and the save leaves both empty (CHO-2). */
    else for(var oi = 0; oi < radios.length && !opt; oi++){
      if(radios[oi].value === text && !(radios[oi].parentNode && radios[oi].parentNode.__qridHidden)) opt = radios[oi];
    }
    if(!opt && (isSelect || radios.length)){
      if(lost) lost.push(name);
      text = "";
      if(cur === "") return false;
    }
  }
  var shown = [];   /* the elements a person sees change */
  el.value = text;
  if(isSelect){
    var comp = typeof document.getElementById === "function" ? document.getElementById("rc-ac-input_" + name) : null;
    if(comp && typeof comp.value === "string") comp.value = opt ? String(opt.text != null ? opt.text : opt.value) : "";
  } else {
    for(var ri = 0; ri < radios.length; ri++){
      var on = text !== "" && radios[ri].value === text;
      if(radios[ri].checked !== on){ radios[ri].checked = on; shown.push(radios[ri]); }
    }
  }
  if(announce && typeof el.dispatchEvent === "function" && typeof Event === "function"){
    try {
      el.dispatchEvent(new Event("input", { bubbles: true }));
      el.dispatchEvent(new Event("change", { bubbles: true }));
      for(var si = 0; si < shown.length; si++){
        if(shown[si].checked && typeof shown[si].dispatchEvent === "function") shown[si].dispatchEvent(new Event("change", { bubbles: true }));
      }
    } catch(e){}
  }
  /* still: REDCap is not asked to work its calculations and branching out
     again (the write-once lock putting back a value REDCap's own branching
     erased, WON-4) */
  var w = typeof window !== "undefined" ? window : null;
  if(w && still !== true){
    try { if(typeof w.calculate === "function") w.calculate(name); } catch(e){}
    try { if(typeof w.doBranching === "function") w.doBranching(name); } catch(e){}
  }
  return true;
}
/* A value as QRID_whenCompare reads it before it compares: trimmed
   (QRID_whenTrim), and every line break inside as LF. A line break is one
   character however it was saved: a Notes value typed here holds LF, the same
   text read back from the server CR LF, and the two compared as different
   across forms (AST-5). Twin of Logic::comparable. */
function QRID_whenComparable(v){
  v = QRID_whenTrim(v);
  return v.indexOf("\r") < 0 ? v : v.replace(/\r\n?/g, "\n");
}
/* "date" for a date as REDCap stores it, with or without a time, "time" for a
   time alone, null for anything else. Twin of Logic::whenFamily. */
function QRID_whenFamily(v){
  var family = QRID_WHEN_DATE_LENGTHS[v.length];
  return family !== undefined && QRID_WHEN_DATE_RE.test(v) ? family : null;
}
/* How many leading characters of two compared values a comparison reads when
   both are dates, with or without a time, or both a time alone; null for any
   other pair, which is compared whole. Without a unit it is the part both
   hold: a date and a datetime meet at the day, 14:21 and 14:21:18 at the
   minute. The unit the comparison names after "by" makes it coarser, never
   finer. Twin of Logic::sharedWhenLength. */
function QRID_whenSharedLength(a, b, unit){
  if(!unit && a.length === b.length) return null;   /* nothing to cut */
  var family = QRID_whenFamily(a);
  if(family === null || family !== QRID_whenFamily(b)) return null;
  var named = unit && QRID_WHEN_UNITS[unit] ? QRID_WHEN_UNITS[unit][family] : undefined;
  return Math.min(a.length, b.length, named === undefined ? a.length : named);
}
/* unit: what the comparison names after "by" (QRID_WHEN_UNITS), or nothing. */
function QRID_whenCompare(op, a, b, blank, caseSensitive, mixed, unit){
  if(blank === undefined) blank = QRID_BLANK_PASSES;
  if(caseSensitive === undefined) caseSensitive = false;
  a = QRID_whenComparable(a); b = QRID_whenComparable(b);
  var shared = QRID_whenSharedLength(a, b, unit);
  if(shared !== null){ a = a.slice(0, shared); b = b.slice(0, shared); }
  /* "exact": identity of the two strings, before any reading as numbers or
     folding of case (AST-2). Twin of Logic::compare. */
  if(caseSensitive === QRID_WHEN_EXACT && (op === "=" || op === "<>")) return (a === b) === (op === "=");
  if(QRID_WHEN_NUM_RE.test(a) && QRID_WHEN_NUM_RE.test(b)){
    var c = QRID_whenDecCmp(a, b);
    switch(op){
      case "=":  return c === 0;
      case "<>": return c !== 0;
      case ">":  return c > 0;
      case "<":  return c < 0;
      case ">=": return c >= 0;
      case "<=": return c <= 0;
    }
    return false;
  }
  /* MIXED DOMAINS in an ORDERED comparison are not comparable (M-02). Twin of
     Logic::compare — the comparator used to be chosen per PAIR, so "2"<="10",
     "10"<="1e1" and "2">"1e1" were all true at once. Ordering is defined only
     within a domain; one-of-each yields `mixed` either way round, so no cycle
     forms. mixed is false at the top of a condition and flips at each "not",
     so the condition as a whole reads false: not([age]>120) used to pass "12O"
     in a number field that [age]<=120 reported (AST-7). Equality is untouched. */
  /* EMPTY is absence, so an ORDERED comparison against it has NO ANSWER and
     `blank` — the caller's polarity, already flipped for every enclosing "not"
     — stands in. It used to fall through to code-point order, where "" sorts
     lowest, so [end]>=[start] passed on a blank start by luck while
     [start]<=[end] invented a violation (CRIT-01). = and <> are untouched:
     they answer by identity, and [field]<>'' is the "is this filled in" idiom.
     See Logic::compare, the normative twin. */
  if(!caseSensitive){ a = QRID_whenFoldCase(a); b = QRID_whenFoldCase(b); }
  var blankSide = (a === "" || b === "");
  var apart = !blankSide &&
              (QRID_WHEN_NUM_RE.test(a) !== QRID_WHEN_NUM_RE.test(b));
  mixed = mixed === true;
  switch(op){
    case "=":  return a === b;
    case "<>": return a !== b;
    case ">":  return blankSide ? blank : (apart ? mixed : QRID_cmpStr(a, b) > 0);
    case "<":  return blankSide ? blank : (apart ? mixed : QRID_cmpStr(a, b) < 0);
    case ">=": return blankSide ? blank : (apart ? mixed : QRID_cmpStr(a, b) >= 0);
    case "<=": return blankSide ? blank : (apart ? mixed : QRID_cmpStr(a, b) <= 0);
  }
  return false;
}
/* Unique [field]/[field(code)] refs as [[field, codeOrNull], ...], first-
   appearance order, deduped per (field, code) pair. */
function QRID_whenRefs(ast){
  var out = [];
  var seen = Object.create(null);
  QRID_whenCollectRefs(ast, out, seen);
  return out;
}
function QRID_whenCollectRefs(ast, out, seen){
  if(ast[0] === "temporal"){
    function walk(n){
      if(!Array.isArray(n)) return;
      if(n[0] === "ref") {var k=n[1]+"|"+(n[2]===null?"":"("+n[2]+")");if(!seen[k]){seen[k]=true;out.push([n[1],n[2]]);}return;}
      if(n[0] === "guard") n[1].forEach(function(g){walk(["ref",g[0],null]);});
      n.forEach(function(c){if(Array.isArray(c))walk(c);});
    }
    walk(ast[1]); return;
  }
  /* a compiled condition the server could not settle reads no field here */
  if(ast[0] === "unknown") return;
  /* every node kind through QRID_whenLeaves; a folded const has no field to watch */
  var ops = QRID_whenLeaves(ast);
  for(var j = 0; j < ops.length; j++){
    if(ops[j][0] === "ref"){
      var key = ops[j][1] + "|" + (ops[j][2] === null ? "" : "(" + ops[j][2] + ")");
      if(!seen[key]){ seen[key] = true; out.push([ops[j][1], ops[j][2]]); }
    }
  }
}
/* Robust read of ONE checkbox option's checked state as "1"/"0", across REDCap
   renderings (LIVE-FOUND on REDCap 17.0.6, pid 149). A checkbox option is NOT a
   single element: REDCap keeps a HIDDEN companion input named
   __chk__<field>_RC_<code> whose VALUE is the code when checked and "" when not
   (type=hidden, so its .checked is meaningless/always false), plus the VISIBLE
   clickable <input type=checkbox> carrying id "id-__chk__<field>_RC_<code>"
   (shared name __chkn__<field>). Older REDCap rendered __chk__<field>_RC_<code>
   itself as the real checkbox. Reading .checked on the name blindly returned "0"
   for a CHECKED box on 17.x, so every [field(code)] reference silently evaluated
   false. Resolution order handles all shapes:
     1. a named __chk__…_RC_code that IS a checkbox  -> its .checked  (classic)
     2. a named __chk__…_RC_code that is not          -> value filled   (17.x mirror)
     3. the visible id-__chk__…_RC_code checkbox      -> its .checked  (fallback)
   The mirror is known by its name and by not being a box to tick, never by
   type "hidden": REDCap draws the mirror of a radio as a text input hidden by
   a style, and one drawn that way for a checkbox must read the same (R1113 CHO-2). */
function QRID_readCheckbox(f, code){
  return QRID_checkboxState(QRID_checkboxEls(f, code));
}
/* The elements of one checkbox option, {named, vis}: every element named
   __chk__<field>_RC_<code>, and the visible box with id id-__chk__… (null
   when the page has none). Two document lookups; a caller that redraws many
   options keeps the result (QRIDChoiceFilterInit, R1113 CHO-5). */
function QRID_checkboxEls(f, code){
  var nm = "__chk__" + f + "_RC_" + code;
  var els = document.getElementsByName ? document.getElementsByName(nm) : [];
  var named = [];
  for(var i = 0; i < els.length; i++) named.push(els[i]);
  return { named: named, vis: document.getElementById ? document.getElementById("id-" + nm) : null };
}
/* "1" when the option whose elements these are is ticked, else "0". */
function QRID_checkboxState(o){
  for(var i = 0; i < o.named.length; i++){
    var e = o.named[i];
    if((e.tagName || "").toLowerCase() !== "input") continue;
    var t = (e.type || "").toLowerCase();
    if(t === "checkbox") return e.checked ? "1" : "0";
    if(t !== "radio" && t !== "button" && t !== "submit"){
      return (e.value != null && String(e.value) !== "") ? "1" : "0";
    }
  }
  var vis = o.vis;
  if(vis && (vis.type || "").toLowerCase() === "checkbox") return vis.checked ? "1" : "0";
  return "0";
}
/* ---- "when" runtime gate: live DOM + snapshot resolution -------------------
   One shared registry: rules referencing the same field share its change
   listeners; each factory instance gets a small gate object from gateFor().
   Ref values are read by REDCap's NAME conventions via getElementsByName only
   (querySelector is off-limits — the DOM test stub has none): the value
   element is the input/textarea/select named <field> (REDCap keeps a hidden
   input named <field> updated for radio/yesno/truefalse; calc is a readonly
   input); the clickable radio group is named <field>___radio; a checkbox
   option is the input named __chk__<field>_RC_<code>. A ref element that
   never appears on this page falls back to the server-baked saved-value
   snapshot (config.whenValues), then '' — the same value REDCap branching
   would see. Calc fields update without DOM events, so a calc ref refreshes
   on the next event of any listened field or of the validated field itself
   (check()/render() re-consult the gate every time); the server audit is the
   backstop either way. */
var QRID_WHEN = (function(){
  var hooks = Object.create(null);    /* ref field -> [recheck callbacks] */
  var queued = Object.create(null);   /* listener target names already requested */
  var targets = [];                   /* targets still to bind: {name, field, events, tries} */
  var timer = null, mo = null;
  /* The element whose .value carries a field's current answer (select for
     dropdowns, hidden input for radio-family fields, plain input/textarea for
     text). Radio/checkbox inputs themselves are skipped — their group state is
     read through the hidden input / __chk__ elements instead. */
  /* One change calls every rule that reads the field, and each of them looked
     the field up again. A @UVCHOICES rule moves options in between, after
     which the browser walks the whole page for the next lookup by name: 500
     filtered dropdowns on one field took over a second (CHOICES-2). What a
     pass found is kept until the pass ends, while it is still on the page. */
  var pass = null;                    /* name -> value element, during fire() */
  function findValueEl(name){
    if(!pass) return lookValueEl(name);
    var el = pass[name];
    if(!el || el.isConnected === false) el = pass[name] = lookValueEl(name);
    return el;
  }
  function lookValueEl(name){
    var els = document.getElementsByName ? document.getElementsByName(name) : [];
    for(var si = 0; si < els.length; si++){
      if((els[si].tagName || "").toLowerCase() === "select") return els[si];
    }
    for(var i = 0; i < els.length; i++){
      var tag = (els[i].tagName || "").toLowerCase();
      if(tag === "select" || tag === "textarea") return els[i];
      if(tag === "input"){
        var ty = (els[i].type || "").toLowerCase();
        if(ty !== "radio" && ty !== "checkbox") return els[i];
      }
    }
    return null;
  }
  /* (field, codeOrNull) -> current string value, read from the FORM. A field
     the page does not carry reads '' ('0' for a checkbox ref) — the server
     folds every comparison over such a field into a constant before the
     condition is injected (php/Logic.php fold()), so a ref that reaches here
     is one the browser is expected to be able to read. */
  function readRef(f, code){
    if(code !== null){
      if(!pass) return QRID_readCheckbox(f, code);
      var key = f + "(" + code + ")", o = pass[key], first = o && (o.vis || o.named[0]);
      if(!first || first.isConnected === false) o = pass[key] = QRID_checkboxEls(f, code);
      return QRID_checkboxState(o);
    }
    var el = findValueEl(f);
    if(el) return el.value == null ? "" : String(el.value);
    return "";
  }
  /* readRef for a condition: a comparison sees a date as REDCap stores it,
     and a number as the number it is (12,5 as 12.5). */
  function readLogic(f, code){ return readRef(f, code); }
  readLogic.logicValue = QRID_logicValue;
  readLogic.numberValue = QRID_pageNumberValue;
  readLogic.exactValue = QRID_exactValue;
  readLogic.isMissing = QRID_isMissingCode;
  readLogic.codes = Object.keys(QRID_MISSING_CODES);
  readLogic.arithComma = function(f){ return QRID_NUMBER_MARKS[f] === "comma"; };
  /* readLogic for a gate. A comparison past the digit limit has no verdict, so
     a gate it decides is unknown (unresolved): the page then defers, as the
     server refuses to choose a branch, where reading it as false chose the
     fallback branch and enforced it (RT-S4). A test keeps readLogic, and fails
     what it cannot work out (DLT-4). */
  var readGate = function(f, code){ return readLogic(f, code); };
  for(var rk in readLogic) if(Object.prototype.hasOwnProperty.call(readLogic, rk)) readGate[rk] = readLogic[rk];
  readGate.limitUnknown = true;
  /* Whether the page carries (field, codeOrNull) at all - a live lookup sends
     only values the page really has (QRID_condValues). */
  function has(f, code){
    if(code !== null && code !== undefined){
      var nm = "__chk__" + f + "_RC_" + code;
      if(document.getElementsByName && document.getElementsByName(nm).length) return true;
      return !!(document.getElementById && document.getElementById("id-" + nm));
    }
    return !!findValueEl(f);
  }
  function fire(f){
    var cbs = hooks[f];
    if(!cbs) return;
    /* a callback that changes another field fires that one inside this pass */
    var outer = pass;
    if(!outer) pass = Object.create(null);
    /* Whether its row is shown is read for every callback first: one that read
       it after the one before had written its notice made the browser work out
       the styles again for every field, 501 times for a condition 500 required
       fields share (REQUIRED-6). QRID_onBranching does the same. */
    QRID_probeAll(cbs);
    /* the field that changed goes along (QRID_afterTyping reads it) */
    for(var i = 0; i < cbs.length; i++){
      try { cbs[i](f); } catch(e){}
    }
    pass = outer;
  }
  /* Run fn as one pass: what it looks up by name is found once (findValueEl). */
  function inPass(fn){
    var outer = pass;
    if(!outer) pass = Object.create(null);
    try { return fn(); } finally { pass = outer; }
  }
  /* A value REDCap writes from script raises no event at all on 17.x: a calc
     result, the number of a slider, @CALCTEXT/@SETVALUE output. The input
     never fires input/change/blur, so a rule reading it (its own verdict, or
     a "when" gate) went on judging the old value until something else was
     typed. Each bound value element is compared with the value its last event
     (or its last poll) saw; a difference nobody announced fires its field.
     Typing is heard by the element's own input events, which record the value
     as known, so the poll never judges a number half typed. REDCap's Today and
     Now buttons set the value of a field that keeps the focus, and raise no
     change either. */
  /* The poll stops after SILENT_IDLE_TICKS ticks (10 s) in which no value
     changed, and starts again on the next input, change, click, key or focus
     anywhere on the page (PRF-6). It ran every 400 ms for the life of the
     page, about 10 ms a tick at 1,000 tags. A script writes a value after
     something the user did (a calc after a typed input, the Today button
     after a click) or while the page loads, when the poll is running. */
  var silent = [], silentTimer = null, silentIdle = 0, silentWake = false;
  var SILENT_IDLE_TICKS = 25;
  function startSilent(){
    silentIdle = 0;
    if(silentTimer !== null || !silent.length || typeof setInterval !== "function") return;
    silentTimer = setInterval(pollSilent, 400);
    if(silentTimer && typeof silentTimer.unref === "function") silentTimer.unref();
  }
  function stopSilent(){
    if(silentTimer !== null && typeof clearInterval === "function") clearInterval(silentTimer);
    silentTimer = null;
  }
  function watchSilent(el, field){
    var ty = (el.type || "").toLowerCase();
    if(ty === "radio" || ty === "checkbox" || ty === "file" || ty === "submit" || ty === "button") return;
    if(typeof el.value !== "string" || el.__qridSilent) return;
    el.__qridSilent = true;
    el.__qridLast = el.value;
    silent.push({ el: el, field: field });
    if(!silentWake && typeof document !== "undefined" && document.addEventListener){
      silentWake = true;
      var wake = ["input", "change", "click", "keydown", "focusin"];
      for(var w = 0; w < wake.length; w++) document.addEventListener(wake[w], startSilent, true);
    }
    startSilent();
  }
  function pollSilent(){
    var live = [], changed = false;
    var doc = typeof document !== "undefined" ? document : null;
    for(var i = 0; i < silent.length; i++){
      var s = silent[i], el = s.el;
      /* a node REDCap rebuilt leaves a stale element behind: drop it, the
         sweep binds the new one */
      if(doc && doc.body && typeof doc.body.contains === "function" && !doc.body.contains(el)){ continue; }
      live.push(s);
      var v = el.value;
      if(v === el.__qridLast) continue;
      el.__qridLast = v;
      changed = true;
      fire(s.field);
    }
    silent = live;
    if(changed) silentIdle = 0;
    else if(++silentIdle >= SILENT_IDLE_TICKS || !silent.length) stopSilent();
  }
  /* Bind the recheck trigger to every element carrying this target name.
     Returns true once at least one element is hooked (or was already). */
  function tryBind(t){
    var els = t.id ? [document.getElementById(t.id)] : QRID_byName(t.name);
    var bound = false;
    for(var i = 0; i < els.length; i++){
      var el = els[i];
      if(!el) continue;
      if(el.__qridWhenBound){ bound = true; continue; }
      if(!el.addEventListener) continue;
      el.__qridWhenBound = true;
      bound = true;
      var handler = function(){
        /* an event heard the new value: the silent-change poll must not
           announce it a second time */
        if(this && typeof this.value === "string") this.__qridLast = this.value;
        if(t.id) setTimeout(function(){ fire(t.field); }, 0);
        else fire(t.field);
      };
      watchSilent(el, t.field);
      /* REDCap's autocomplete can trigger jQuery change without a native
         event. jQuery handles both, so use one listener path, never both. */
      var jq = typeof window !== "undefined" && window.jQuery;
      if(jq && jq.fn && jq.fn.on) jq(el).on(t.events.join(".uvWhen ") + ".uvWhen", handler);
      else for(var k = 0; k < t.events.length; k++) el.addEventListener(t.events[k], handler);
    }
    return bound;
  }
  function stopSweep(){
    if(timer !== null && typeof clearInterval === "function"){ clearInterval(timer); }
    timer = null;
    if(mo){ mo.disconnect(); mo = null; }
  }
  /* Same late-render tolerance as the factories' boot(): retry each target on
     a 500ms interval (max 20 tries) plus a MutationObserver. A target that
     never appears is an off-page ref — the snapshot covers it, so giving up
     quietly is correct. */
  /* Only a TIMER tick counts as a try. requestField() used to sweep once per
     requested ref, so a rule watching 84 codes spent every pending target's
     20 tries in one synchronous burst, and a late-rendered autocomplete input
     then never bound at all. */
  function sweep(tick){
    var remaining = [];
    for(var i = 0; i < targets.length; i++){
      var t = targets[i];
      if(t.dead || bindTarget(t)) continue;
      if(tick) t.tries = (t.tries || 0) + 1;
      if((t.tries || 0) < 20) remaining.push(t);
    }
    targets = remaining;
    if(!targets.length) stopSweep();
    return !targets.length;
  }
  /* A field's own element tells which of its other targets can ever appear:
     radio buttons sit beside the hidden input that carries a radio's answer,
     and REDCap builds the autocomplete box over a dropdown's select. A text
     input or a textarea has neither, so once it binds those targets are
     dropped, and no later sweep looks for them again (PRF-4).
     The input that carries a radio's answer is told by what stands beside it,
     the buttons named <field>___radio, never by its type: REDCap 17 draws it
     as <input type="text"> hidden by a style, older versions as type="hidden".
     Asking for type "hidden" dropped the buttons of every radio, yes/no and
     true/false field on 17, so a click was only heard by the 400 ms poll
     (R1113 CHO-2). REDCap prints the buttons in the same cell as that input, so
     when it is on the page and they are not, the field has none. */
  function bindTarget(t){
    if(!tryBind(t)) return false;
    if(t.siblings){
      var els = QRID_byName(t.name), select = false;
      for(var i = 0; i < els.length; i++){
        if((els[i].tagName || "").toLowerCase() === "select") select = true;
      }
      if(select || !QRID_byName(t.siblings.radio.name).length) t.siblings.radio.dead = true;
      if(!select) t.siblings.ac.dead = true;
    }
    return true;
  }
  /* The new target, or null when that name was already asked for. */
  function queueTarget(name, field, events, byId){
    var key = (byId ? "id:" : "name:") + name;
    if(queued[key]) return null;
    queued[key] = true;
    return { name: name, id: byId ? name : null, field: field, events: events, tries: 0 };
  }
  /* Only the targets this call adds are looked up now. Sweeping every pending
     target on each call repeated every earlier failed lookup once per field,
     so a page of n referenced fields made about n squared lookups at boot
     (PRF-4). A target that is not on the page yet waits for the timer and the
     MutationObserver. */
  function requestField(f, code){
    var fresh;
    if(code !== null){
      // classic REDCap: __chk__…_RC_code is the real checkbox and fires events.
      // REDCap 17.x: that element is a hidden mirror (no events); the VISIBLE
      // checkbox shares the name __chkn__<field> — bind there so a live toggle
      // still re-evaluates the gate (LIVE-FOUND, see QRID_readCheckbox).
      fresh = [queueTarget("__chk__" + f + "_RC_" + code, f, ["change", "click"]),
               queueTarget("__chkn__" + f, f, ["change", "click"])];
    } else {
      var own = queueTarget(f, f, ["input", "change"]);
      var radio = queueTarget(f + "___radio", f, ["change", "click"]);
      var ac = queueTarget("rc-ac-input_" + f, f, ["autocompleteselect", "autocompletechange", "change"], true);
      if(own && radio && ac) own.siblings = { radio: radio, ac: ac };
      fresh = [own, radio, ac];
    }
    var lookups = typeof document !== "undefined" && !!document.getElementsByName;
    var waiting = false;
    for(var i = 0; i < fresh.length; i++){
      var t = fresh[i];
      if(!t) continue;
      if(lookups && (t.dead || bindTarget(t))) continue;
      targets.push(t);
      waiting = true;
    }
    if(!lookups || !waiting) return;
    if(timer === null && typeof setInterval === "function"){
      timer = setInterval(function(){ sweep(true); }, 500);
    }
    if(!mo && typeof MutationObserver !== "undefined" && document.body){
      mo = new MutationObserver(function(){ sweep(); });
      mo.observe(document.body, { childList: true, subtree: true });
    }
  }
  /* Factory-facing API. Returns null when the rule has no condition (zero
     behavior change), else {active, onChange}.
     astRaw is the server's PRE-FOLDED condition (php/Logic.php fold()) and is
     authoritative when present; exprRaw (the condition text) is parsed here
     only when no AST was supplied — the window-config fallback and the test
     harnesses take that path. A condition that does not parse —
     near-impossible for stored rules, every configuration channel validates
     it — fails OPEN: the rule goes inert (never traps a save), the reason
     lands on the console, and the server audit (which skips the rule as a
     config error) keeps it from passing silently. */
  /* `blank` is the verdict an ordered comparison yields when an operand is
     blank (CRIT-01). It defaults to QRID_BLANK_INERT because this is the GATE
     factory: an unanswerable threshold cannot say the rule applies, so it does
     not fire. The one caller that is NOT a gate — the @UVASSERT test — passes
     QRID_BLANK_PASSES explicitly, so no gate site can acquire assert polarity
     by forgetting an argument. `caseSensitive` is the rule's own flag: every
     rule site passes cfg.caseSensitive === true, and a missing argument gets
     the module default (A-Z compare without regard to case). */
  function gateFor(exprRaw, astRaw, blank, caseSensitive){
    if(blank === undefined) blank = QRID_BLANK_INERT;
    if(caseSensitive === undefined) caseSensitive = false;
    var ast;
    if(astRaw && typeof astRaw === "object" && astRaw.length){
      ast = astRaw;
    } else {
      if(exprRaw === undefined || exprRaw === null || exprRaw === "") return null;
      var r = QRID_whenParse(typeof exprRaw === "string" ? exprRaw : String(exprRaw));
      if(!r.ok){
        try {
          if(typeof console !== "undefined" && console.error){
            console.error('Universal REDCap Validation Toolkit: the "when" condition ' + r.error + ' — rule disabled: ' + exprRaw);
          }
        } catch(e){}
        /* unresolved: a test that cannot be read holds no save, and a gate
           shows its deferral, never a verdict (RT-S5) */
        return { active: function(){ return false; }, unresolved: function(){ return true; }, onChange: function(){} };
      }
      ast = r.ast;
    }
    var refs = QRID_whenRefs(ast);
    var unknown = false;
    return {
      refs: function(){ return refs; },
      unresolved: function(){ return unknown; },
      active: function(){
        try { var verdict = QRID_whenEvaluateWith(ast, blank === QRID_BLANK_INERT ? readGate : readLogic, blank, caseSensitive); unknown = verdict === null; return verdict === true; }
        catch(e){ unknown = true; return false; } /* fail open: never trap a save on a gate bug */
      },
      onChange: function(cb){
        for(var i = 0; i < refs.length; i++){
          var f = refs[i][0];
          if(!hooks[f]) hooks[f] = [];
          /* One callback is registered once per field however many gates hand
             it over. A factory watching N codes of one field used to be called
             N times for every single change of that field. */
          if(hooks[f].indexOf(cb) < 0) hooks[f].push(cb);
          requestField(f, refs[i][1]);
        }
      }
    };
  }
  return { gateFor: gateFor, readRef: readRef, has: has, inPass: inPass };
})();
/* The values this page reads for the fields its branch conditions test, sent
   with a live lookup (unique-check, exists-check) so the server answers from
   the branch the page is enforcing (activeRuleFor), not from the one the SAVED
   record would select. Only fields present on the page are sent; the server
   keeps the saved value for any other. Checkbox options go as code -> "1"/"0". */
function QRID_condValues(variants){
  var out = {};
  for(var i = 0; i < variants.length; i++){
    var g = variants[i].gate;
    if(!g || typeof g.refs !== "function") continue;
    var refs = g.refs();
    for(var j = 0; j < refs.length; j++){
      var f = refs[j][0], code = refs[j][1];
      if(typeof f !== "string" || !QRID_WHEN.has(f, code)) continue;
      if(code === null || code === undefined){ out[f] = QRID_logicValue(f, QRID_WHEN.readRef(f, null)); continue; }
      if(typeof out[f] !== "object" || out[f] === null) out[f] = {};
      out[f][code] = QRID_readCheckbox(f, code);
    }
  }
  return out;
}
/* A small answer cache for the live lookups: the payload (value, match or
   "with" values, branch values) -> the server's answer. Several entries, so
   flipping a selector back and forth or retyping a value asks once. */
function QRID_answerCache(max){
  var map = Object.create(null), order = [];
  return {
    get: function(k){ return Object.prototype.hasOwnProperty.call(map, k) ? map[k] : null; },
    put: function(k, v){
      if(!Object.prototype.hasOwnProperty.call(map, k)){ order.push(k); if(order.length > max) delete map[order.shift()]; }
      map[k] = v;
    }
  };
}
/* How long a lookup's "checking" notice waits for its answer before the
   field says it could not be checked. A save waits less (QRID_SAVE_HOLD_MS). */
var QRID_PENDING_MS = 10000;
/* How long a save waits, with no dialog, for a lookup still on its way. The
   save goes on by itself when the answer lands, or after this long without
   one: a lookup that cannot answer never keeps a person from saving, and the
   server checks the saved value again (the save audit, the Validation scan).
   0 never waits. The server sends another length as "lookupHoldMs" (system
   setting lookup-save-hold-ms). */
var QRID_SAVE_HOLD_MAX_MS = 10000;
/* QUIET MODE (project setting quiet-ok, sent as "quietOk"): a field that
   passes shows no line. The green lines that only say a value passed
   ("OK.", "ID verified", "Not used before.") are left out for the ID check,
   the constraint, the date window and the no-duplicates lookup; everything
   that reports a problem, a notice or a lookup still on its way shows as
   before, and so do the lines that carry information of their own (what an
   @UVEXISTS lookup found, the count under a pooled scan). The line is still
   written, only not displayed, so nothing else on the page changes: the
   field's state, the save guard and the audit are the same.
   tests/quiet_ok_dom_js.cjs locks this. */
var QRID_QUIET_OK = !!(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.quietOk === true);
/* The display a message line gets: passed says the line only confirms. */
function QRID_okShown(passed){ return (passed && QRID_QUIET_OK) ? "display:none" : "display:block"; }
var QRID_SAVE_HOLD_MS = (function(){
  var v = QRID_COMBINED_CONFIG ? QRID_COMBINED_CONFIG.lookupHoldMs : null;
  return (typeof v === "number" && isFinite(v) && v >= 0 && v <= QRID_SAVE_HOLD_MAX_MS) ? Math.floor(v) : 1500;
})();
/* How often a held save looks whether its lookups have answered, and how
   long it has waited before the page says so (a wait of a few tens of
   milliseconds shows nothing). */
var QRID_SAVE_HOLD_TICK_MS = 25;
var QRID_SAVE_HOLD_NOTE_MS = 300;
/* How many fields a held save names before it counts the rest. */
var QRID_SAVE_LIST_MAX = 12;
var QRID_SAVE_BUTTON_PREFIX = "submit-btn-save";
/* REDCap names every action of a form "submit-btn-...": the saves, and Cancel
   and the Delete actions (submit-btn-cancel, submit-btn-deleteform,
   submit-btn-deleteevent), which write no value of the form. */
var QRID_ACTION_PREFIX = "submit-btn-";
/* The action a save was asked with, as REDCap's dataEntrySubmit reads it: the
   string itself, or the name (else the id) of the element, a jQuery object
   standing for its first element. "" when there is none. */
function QRID_actionName(by){
  if(typeof by === "string") return by;
  if(by && by.jquery) by = by[0];
  if(!by) return "";
  var nm = by.getAttribute ? (by.getAttribute("name") || by.id || "") : (by.name || by.id || "");
  return typeof nm === "string" ? nm : "";
}
/* Whether that action is one of REDCap's that saves no data (REQ-1). Only a
   name REDCap gives an action and that is not a save counts: with no name, or
   one the module does not know, the call is judged as a save. */
function QRID_notASave(by){
  var nm = QRID_actionName(by);
  return nm.indexOf(QRID_ACTION_PREFIX) === 0 && nm.indexOf(QRID_SAVE_BUTTON_PREFIX) !== 0;
}
/* The save button an event's target is, or sits in; null for any other. */
function QRID_saveButtonOf(t){
  while(t && t.getAttribute){
    if(QRID_actionName(t).indexOf(QRID_SAVE_BUTTON_PREFIX) === 0) return t;
    t = t.parentNode;
  }
  return null;
}
/* The line a held save shows once it has waited QRID_SAVE_HOLD_NOTE_MS. */
function QRID_saveHoldNote(on){
  try {
    var id = "uv-save-hold-note", el = document.getElementById ? document.getElementById(id) : null;
    if(!on){ if(el) el.style.display = "none"; return; }
    if(!el){
      if(!document.body || typeof document.createElement !== "function") return;
      el = document.createElement("div");
      el.id = id;
      el.setAttribute("role", "status");
      el.setAttribute("aria-live", "polite");
      el.style.cssText = "position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:100000;" +
        "padding:8px 14px;border-radius:4px;border:1px solid #c9dbf5;background:#eef3fb;color:#3a567f;" +
        "font-size:14px;font-family:inherit;box-shadow:0 2px 6px rgba(0,0,0,.2)";
      el.innerHTML = "&#8230; Checking a value, then saving&hellip;";
      document.body.appendChild(el);
    }
    el.style.display = "block";
  } catch(e){}
}
/* SAVE NEVER ASKS THE SERVER. A lookup's round trip is a third of a second
   to a second on a live server whatever the project's size (measured on
   2026-11-12: the cost is the request, not the search), so a question asked
   at Save is time every save pays. Save goes by the answer the page has,
   however old: "already recorded" and "not found" still block, "not used
   before" and "found" let it through. A value another record took while the
   form stayed open is saved, and the save audit says so on the next page.
   Only a lookup already on its way when Save is pressed (a value typed just
   before) is waited for, and no longer than QRID_SAVE_HOLD_MS.

   How old an answer may be before judging the field again (a change, leaving
   the field) asks once more: another person may have corrected the record
   that held the value, or taken the value (UNIQUE-3). The answer the page has
   stays on the line, and in force, until the new one lands, so nothing waits
   for it and a server that does not answer changes nothing. The "found"
   answer of a rule that fills fields is the one that is asked anew before it
   counts again: the entry it copies from may have changed. Save does not
   ask. */
var QRID_RECHECK_MS = 30000;
/* A copy of a lookup answer, stamped with the time it was given. */
function QRID_stampAnswer(resp){
  var o = {};
  for(var k in resp){ if(Object.prototype.hasOwnProperty.call(resp, k)) o[k] = resp[k]; }
  o.__at = Date.now();
  return o;
}
/* Whether a cached answer was given QRID_RECHECK_MS ago or earlier. */
function QRID_answerStale(entry){
  return !entry || typeof entry.__at !== "number" || Date.now() - entry.__at >= QRID_RECHECK_MS;
}
/* ---- optional save blocking (shared by both factories) ---------------------
   blockSave: "off" (warn-only) | "confirm" (Save anyway? dialog) | "hard"
   (refuse the BROWSER save until fixed — it cannot stop API/import writes;
   the server audit is the net for those). Guards real form submits, REDCap's
   save buttons (which submit programmatically and never fire a submit event)
   and every save REDCap's dataEntrySubmit is called for, which the Enter key
   in a text field makes (QRID_guardDataEntrySubmit). Cancel and the Delete
   actions go through that function too and are let through (QRID_notASave).
   Native alert/confirm are used
   deliberately: they are modal and announced by assistive tech without
   custom focus management. */
/* A control the person cannot edit: @READONLY, or a disabled input. What the
   write-once lock itself made read-only (__qridLockSetRO) or disabled
   (__qridLockSetDisabled) does not count: a rule on a locked field that reads
   another field must still get its guard item, whichever binds first, and the
   guard decides (UV_LOCK_READS). Each state is told apart on its own, so a box
   the lock made read-only that REDCap then disables (form locking) counts.
   QRID_fieldLocked asks it of every control it reads. */
function QRID_cannotEdit(input){
  if(input.disabled && input.__qridLockSetDisabled !== true) return true;
  if(!input.readOnly || input.__qridLockSetRO === true) return false;
  var slider = QRID_sliderOf(input);
  return slider ? QRID_sliderDisabled(slider) && slider.__qridLockSetDisabled !== true && !QRID_sliderWaits(input, slider) : true;
}
/* A slider nobody has touched yet: REDCap 17 draws the widget disabled and
   switches it on at the first press (enableSldr, on the cell around it). Read
   as locked, a blank slider never held the save of a @UVREQUIRED rule (live
   run 2026-12-13, REQUIRED-15). One that is @READONLY says so on its row. */
function QRID_sliderWaits(input, slider){
  if(String(input.value == null ? "" : input.value) !== "") return false;
  var cell = slider.parentNode, row = document.getElementById(input.name + "-tr");
  if(!cell || !cell.getAttribute || !/enableSldr/.test(cell.getAttribute("onmousedown") || "")) return false;
  var cls = " " + (row && row.className || "") + " ";
  return cls.indexOf(" @READONLY ") < 0 && cls.indexOf(QRID_IS_SURVEY ? " @READONLY-SURVEY " : " @READONLY-FORM ") < 0;
}
/* REDCap draws a slider's number box readonly (class "sldrnum") on every
   form, and the person moves the slider widget (#slider-<field>) beside it,
   which writes the box (live run 2026-10-30, LIVE-D1). Read as a read-only
   field, every slider rule kept its note and never held the save. The box
   counts as read-only only while the widget is disabled: @READONLY disables
   it, and so does the write-once lock, which marks what it did. */
function QRID_sliderOf(input){
  var name = input.name || (input.getAttribute ? input.getAttribute("name") : "");
  if(!name || !document.getElementById) return null;
  return document.getElementById("slider-" + name);
}
function QRID_sliderDisabled(slider){
  var cls = " " + (slider.className || "") + " ";
  if(/ ui-slider-disabled | ui-state-disabled /.test(cls)) return true;
  return !!(slider.getAttribute && slider.getAttribute("aria-disabled") === "true");
}
/* Whether a guard item speaks for its field when Save is pressed. A field a
   lock holds (UV_LOCKED) keeps its other modes' notes, but only the lock's own
   item (__qridLock) speaks for it, and the item of a rule that also reads
   another field the person may change here (UV_LOCK_READS) once one of those
   fields has changed since the page opened: a violation saved before then
   must not trap the form. */
function QRID_guardSpeaks(el){
  if(el.__qridLock === true || UV_LOCKED[el.__qridFieldName] !== true) return true;
  var lr = UV_LOCK_READS[el.__qridFieldName + "\x1F" + el.__qridMode];
  if(!lr) return false;
  for(var i = 0; i < lr.others.length; i++){
    var now = QRID_lockReadValue(lr.others[i]);
    /* a field with no input when the form opened, or none now, is not compared */
    if(lr.base[i] !== undefined && now !== undefined && now !== lr.base[i]) return true;
  }
  return false;
}
/* A lockReads entry as [field, code]: "field(code)" is one checkbox option. */
function QRID_lockReadRef(x){
  var m = /^([a-z][a-z0-9_]*)\(([^()]*)\)$/.exec(x);
  return m ? [m[1], m[2]] : [x, null];
}
/* What a lockReads entry holds on the page now, or undefined when the page
   has no input for it (a field on another page of a survey). */
function QRID_lockReadValue(ref){
  if(!QRID_WHEN.has(ref[0], ref[1])) return undefined;
  var v = QRID_WHEN.readRef(ref[0], ref[1]);
  return String(v === null || v === undefined ? "" : v);
}
/* Each lockReads entry's value as the form opened, once REDCap's own
   start-up has run (QRID_lockReadsAfterStart). An entry with no input then
   keeps none and is never compared. */
function QRID_lockReadsBase(){
  for(var k in UV_LOCK_READS){
    var lr = UV_LOCK_READS[k];
    for(var i = 0; i < lr.others.length; i++){
      if(lr.base[i] === undefined) lr.base[i] = QRID_lockReadValue(lr.others[i]);
    }
  }
}
/* Whether a reason (@UVJUSTIFY) can stand for a guard item: its field is
   paired with a reason field on this page and its mode is one a reason
   stands for. */
function QRID_justifiable(el){
  return !!UV_JUSTIFY[el.__qridFieldName] && QRID_JUSTIFY_OF_MODE[el.__qridMode] === true;
}
/* Whether the reason that can stand for a guard item is given now. */
function QRID_justified(el){
  return QRID_justifiable(el) && UV_JUSTIFY[el.__qridFieldName].given();
}
/* Whether a guard item holds the save now, reason aside: it is broken, its
   mode can block, and the person can change and see its field. REDCap may
   apply @READONLY after the engine bound the field (REQ-2), and branching
   logic or @HIDDEN may hide its row (REQ-1); either keeps the notice and
   never holds. The save guard and the note asking for a reason
   (QRIDJustifyInit) ask this one test, so the note shows only while a
   reason would release a hold. */
function QRID_itemHolds(el){
  if(!el.__qridInvalid || el.__qridBlockMode === "off") return false;
  return QRID_itemOpen(el);
}
/* Whether the person can change and see a guard item's field now. An item
   marked __qridHoldCoded (@UVCONFIRM's second entry) still holds while its
   box holds a Missing Data Code, read-only or not: REDCap's code menu makes
   the box read-only, and the code must still match the first entry (WG-4).
   A disabled box is not sent with the form, and still holds nothing. */
function QRID_itemOpen(el){
  var anchor = el.__qridLabelEl || (el.getAttribute ? el : null);
  if(el.__qridHoldCoded === true && anchor && !anchor.disabled && QRID_codeIn(anchor.value, QRID_MISSING_CODES)) return !QRID_fieldHidden(anchor);
  return !(anchor && (QRID_fieldLocked(anchor, el.__qridFieldName) || QRID_fieldHidden(anchor)));
}
/* Whether a save waits for the lookup a guard item has on its way. A lookup
   whose answer could only block waits while its field can hold the save
   (QRID_itemOpen): on a field the person cannot change or see the answer
   holds nothing, so the save does not wait for it (REQ-5). A lookup that
   fills fields from its answer (__qridPendingFill, @UVEXISTS "return") waits
   wherever its field is, as the values come with the answer. */
function QRID_itemWaits(el){
  return !!el.__qridPending && (el.__qridPendingFill === true || QRID_itemOpen(el));
}
/* Take the bases after REDCap's start-up. REDCap prints the engine above
   the form, and works out its calcs, branching and action tags (@NOW,
   @DEFAULT and the rest) in jQuery ready callbacks, which jQuery 3 runs in a
   timer after every DOMContentLoaded listener. So once the form exists
   (DOMContentLoaded, or at once on a page that has loaded) this adds a ready
   callback of its own, which runs after REDCap's, and takes the bases in a
   timer from there, after any timer theirs started. Without jQuery the bases
   are taken in a timer. Until a base is taken its entry is not compared
   (QRID_guardSpeaks). */
function QRID_lockReadsAfterStart(){
  var take = function(){ setTimeout(QRID_lockReadsBase, 0); };
  var jq = (typeof window !== "undefined" && window) ? window.jQuery : null;
  if(typeof jq === "function"){
    try { jq(take); return; } catch(e){}
  }
  take();
}
/* Guard items in the order their fields stand on the page. They are added
   rule by rule, so on a form with two messages the save message named
   questions 1, 3, 5 ... and left out 2 (REQUIRED-11). One walk over the
   page's boxes gives each its place; an item whose box is not on the page
   keeps its place at the end. */
function QRID_inPageOrder(items){
  if(items.length < 2 || typeof document === "undefined" || typeof document.querySelectorAll !== "function") return items;
  var boxes = document.querySelectorAll("input,select,textarea"), i;
  for(i = 0; i < boxes.length; i++) boxes[i].__qridAt = i;
  return items.map(function(el, at){
    var box = el.__qridLabelEl || (el.getAttribute ? el : null);
    var on = box && boxes[box.__qridAt] === box;
    return { el: el, box: on ? box.__qridAt : boxes.length, at: at };
  }).sort(function(a, b){ return a.box - b.box || a.at - b.at; }).map(function(x){ return x.el; });
}
function QRID_registerBlocker(input, fieldName, blockMode, mode){
  /* A field the user cannot edit must never trap the save: readonly/disabled
     inputs (e.g. @READONLY) keep their message but are exempt from blocking
     (UX-003) — the server audit still sees the value. That is asked when the
     save is pressed (QRID_itemHolds), with the shared test, which also reads
     a radio's or checkbox's options (REQ-2), and not here: a field that was
     read-only or disabled when its rule bound and that the person can change
     later (REDCap enables it, a Missing Data Code is cleared) had no guard
     item, and its hard block never held (REQ-5). The lookups (@UVUNIQUE,
     @UVEXISTS) register the same way, and whether a save waits for one on
     its way is asked at save too (QRID_itemWaits). */
  input.__qridBlockMode = blockMode;
  input.__qridFieldName = fieldName;
  /* the mode the item speaks for (php/modes.json "mode"): the lock reads it */
  input.__qridMode = mode;
  /* a guard item is a plain object that arrives with the label its factory
     read from the field's row: asking the object (it has no DOM) would
     overwrite that label with the field name, and the save dialog would
     list "uw_live" instead of the question the person sees */
  if(!input.__qridFieldLabel || input.__qridFieldLabel === fieldName){
    input.__qridFieldLabel = QRID_fieldLabel(input, fieldName);
  }
  UV_guard.items.push(input);
  if(UV_guard.armed) return;
  UV_guard.armed = true;
  /* true when the save may go on, false when the guard held it. $by is the
     button or element that asked for the save, when known: on a survey,
     Previous Page and Save & Return Later save without finishing the
     response, and the rules that wait for a complete response (REQ-7,
     php/modes.json "surveySave") do not hold them. */
  function guard(e, by){
    /* Cancel and the Delete actions reach REDCap through dataEntrySubmit too,
       and save nothing the person entered: a broken rule does not hold them,
       and "Save anyway?" is not asked of them (REQ-1). A save kept back for a
       lookup is dropped, so it cannot go on after the person left the form. */
    if(QRID_notASave(by)){ dropHold(); return true; }
    var partial = QRID_partialSave(by);
    /* the click guard runs before the programmatic submit it triggers; a
       user who already chose "Save anyway" must not be asked twice. The pass
       answers the question only: a value that holds the save without asking
       (a hard limit) still holds it, so one typed after "Save anyway" does
       not ride through on the pass (RNG-8). */
    var passing = !!(UV_guard.passUntil && new Date().getTime() < UV_guard.passUntil);
    /* Branch rules overwrite __qridBlockMode per check with the ACTIVE
       branch's mode, which may be "off" — such a field never holds the save.
       (Pre-0.9.0 configs never register "off" items, so this filter is a
       no-op for them.) */
    /* A verdict is only as fresh as the last DOM event. A controlling field
       changed without one (a calc, REDCap's radio "reset" link, a script) left a
       stale flag behind: a save blocked on a field that was already fine, or let
       through on one that no longer was. Items that can re-judge themselves do
       so before the guard reads them. */
    QRID_WHEN.inPass(function(){
    QRID_probeAll(UV_guard.items);
    for(var ri = 0; ri < UV_guard.items.length; ri++){
      var item = UV_guard.items[ri];
      if(item && typeof item.__qridRecheck === "function"){ try { item.__qridRecheck(); } catch(_r){} }
    }
    });
    /* Asked again here, not only at bind: a field the person cannot change
       (REDCap may apply @READONLY after the engine bound it, REQ-2) or cannot
       see (its row hidden by branching logic or @HIDDEN, REQ-1) never holds
       the save. The notice stays; the server audit still sees the value. */
    var live = UV_guard.items.filter(QRID_guardSpeaks);
    /* A field whose reason is given (@UVJUSTIFY) no longer holds the save for
       the modes a reason stands for. A lookup still in flight still waits
       (pend, below), and a reason never adds a hold. A survey save that does
       not finish the response skips the modes that wait for a complete one
       (REQ-7). */
    var bad = QRID_namesPass(function(){
      return live.filter(function(el){
        if(partial && QRID_PARTIAL_SAVE.types.indexOf(el.__qridType) >= 0) return false;
        return QRID_itemHolds(el) && !QRID_justified(el);
      });
    });
    if(passing){
      bad = bad.filter(function(el){ return el.__qridBlockMode === "hard"; });
      if(!bad.length) return true;
    }
    /* A lookup still on its way makes the save wait, with no dialog: clicking
       Save blurs the field, and the blur is when a lookup asks, so letting
       the save through at once would decide it before the answer that may
       block it arrives. The save goes on by itself when the answers are in,
       or after QRID_SAVE_HOLD_MS without one (holdSave), and is judged again
       then. Only items whose active rule can block, or fills fields from the
       answer (@UVEXISTS "return"), set __qridPending. A save that already
       waited does not wait again: a lookup still out is given up. */
    var pend = live.filter(function(el){
      return QRID_itemWaits(el) && bad.indexOf(el) < 0 && !(partial && QRID_PARTIAL_SAVE.types.indexOf(el.__qridType) >= 0);
    });
    /* inside the pass the save was already decided once: it does not wait again */
    if(passing) pend = [];
    if(pend.length){
      if(!UV_guard.resuming && QRID_SAVE_HOLD_MS > 0){
        e.preventDefault();
        if(e.stopImmediatePropagation) e.stopImmediatePropagation();
        holdSave(e, by);
        return false;
      }
      pend.forEach(giveUp);
    }
    /* This save is decided now, let through or refused: a save kept back
       earlier must not come after it as a second one. */
    dropHold();
    if(!bad.length) return true;
    bad = QRID_inPageOrder(bad);
    var label = QRID_guardLabel;
    /* one label a line (QRID_fieldLabel folds a label's own line breaks):
       a label may hold a comma, so a list joined by ", " reads as more
       fields than it names */
    /* a field a reason can still release names the reason field; a reason
       written for an earlier value is asked for anew (JUS-1) */
    function badLabel(el){
      var name = label(el) + (el.__qridUnusual && el.__qridExpected ? ": expected " + el.__qridExpected : "");
      return QRID_justifiable(el)
        ? name + " (or give a " + (UV_JUSTIFY[el.__qridFieldName].stale() ? "new " : "") + "reason in \u201C"
            + UV_JUSTIFY[el.__qridFieldName].label() + "\u201D)" : name;
    }
    /* at most QRID_SAVE_LIST_MAX fields are named and the rest counted: a
       form with hundreds of blank required fields made an alert of hundreds
       of lines, taller than the screen (REQ-7) */
    function names(items, heads){
      /* a field two rules hold for the same reason is one line (CONFIRM-12) */
      var told = Object.create(null);
      items = items.filter(function(el){
        var k = (heads ? heads(el) : "") + "\x1f" + (el.__qridFieldName || "") + "\x1f" + badLabel(el);
        if(told[k]) return false;
        return (told[k] = true);
      });
      var listed = items.length > QRID_SAVE_LIST_MAX ? items.slice(0, QRID_SAVE_LIST_MAX) : items, out = "", last = null;
      for(var ni = 0; ni < listed.length; ni++){
        var h = heads ? heads(listed[ni]) : "";
        if(h !== "" && h !== last) out += (last === null ? "" : "\n\n") + h;
        last = h;
        out += "\n• " + badLabel(listed[ni]);
      }
      return out + (items.length > listed.length ? "\n… and " + (items.length - listed.length) + " more" : "");
    }
    /* "Please fix" names only what must be fixed, and the cursor goes there. A
       value the person may keep is asked about at the next save (RANGE-5). */
    var must = bad.filter(function(el){ return el.__qridBlockMode === "hard"; });
    if(must.length){
      e.preventDefault();
      if(e.stopImmediatePropagation) e.stopImmediatePropagation();
      window.alert("Cannot save yet — please fix the flagged field(s):" + names(must));
      try { must[0].focus(); } catch(_f){}
      return false;
    }
    /* What each one is, worst first: a check that failed, a value that is only
       unusual (RANGE-5), or a required field left empty, which failed no
       validation (REQ-13). One heading a kind. */
    var KINDS = ["Validation FAILED for:", "Unusual, please check:", "These fields are still empty:"];
    function kindOf(el){ return el.__qridUnusual ? 1 : (el.__qridType === "required" ? 2 : 0); }
    var sorted = [];
    for(var kd = 0; kd < KINDS.length; kd++) sorted = sorted.concat(bad.filter(function(el){ return kindOf(el) === kd; }));
    if(window.confirm(names(sorted, function(el){ return KINDS[kindOf(el)]; }) + "\n\nSave anyway?")){
      UV_guard.passUntil = new Date().getTime() + 2000;
      return true;
    }
    e.preventDefault();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    return false;
  }
  /* A lookup the save stops waiting for: its field says it could not be
     checked, and it no longer holds anything. */
  function giveUp(el){
    try { if(typeof el.__qridGiveUp === "function") el.__qridGiveUp(); } catch(_g){}
    el.__qridPending = false;
  }
  /* How to ask for the held save again, the way it was asked: REDCap's
     dataEntrySubmit with its own arguments (e.again, set by the wrapper), a
     form submit through requestSubmit so the submit event fires again, or the
     button's click. Each comes back through the guard, which judges the
     answers that have landed. */
  function saveAgain(e, by){
    if(e && typeof e.again === "function") return e.again;
    if(e && e.type === "submit"){
      var form = e.target;
      return function(){
        if(form && typeof form.requestSubmit === "function"){
          try { form.requestSubmit(by || undefined); return; } catch(_s){}
          try { form.requestSubmit(); return; } catch(_s2){}
        }
        if(by && typeof by.click === "function") by.click();
      };
    }
    return function(){
      if(by && typeof by.click === "function") by.click();
      else if(typeof window.dataEntrySubmit === "function") window.dataEntrySubmit(by);
    };
  }
  /* Keep a save back while a lookup is on its way, then ask for it again
     (saveAgain) without the person doing anything: as soon as no lookup is
     out, or after QRID_SAVE_HOLD_MS. A second click meanwhile changes only
     which button the save goes on with. */
  function dropHold(){
    if(!UV_guard.hold) return;
    UV_guard.hold.dropped = true;
    UV_guard.hold = null;
    QRID_saveHoldNote(false);
  }
  function holdSave(e, by){
    var again = saveAgain(e, by);
    if(UV_guard.hold){ UV_guard.hold.again = again; return; }
    var h = UV_guard.hold = { again: again, from: Date.now(), dropped: false };
    function out(){
      return UV_guard.items.some(function(el){ return QRID_itemWaits(el) && QRID_guardSpeaks(el); });
    }
    function tick(){
      if(h.dropped) return;
      var waited = Date.now() - h.from;
      if(out() && waited >= 0 && waited < QRID_SAVE_HOLD_MS){
        if(waited >= QRID_SAVE_HOLD_NOTE_MS) QRID_saveHoldNote(true);
        setTimeout(tick, QRID_SAVE_HOLD_TICK_MS);
        return;
      }
      UV_guard.hold = null;
      QRID_saveHoldNote(false);
      UV_guard.resuming = true;
      try { h.again(); } catch(_a){} finally { UV_guard.resuming = false; }
    }
    setTimeout(tick, 0);
  }
  document.addEventListener("submit", function(e){ return guard(e, e && e.submitter); }, true);
  document.addEventListener("click", function(e){
    var t = QRID_saveButtonOf(e.target);
    if(!t) return;
    /* A click the guard let through goes on, in this same task, to the
       button's own onclick, dataEntrySubmit(this). The verdict cannot
       change in between, so the wrapper does not judge again; a re-run
       would repeat every recheck. */
    if(guard(e, t)){
      UV_guard.clickPass = true;
      setTimeout(function(){ UV_guard.clickPass = false; }, 0);
    }
  }, true);
  QRID_guardDataEntrySubmit(guard);
}
/* ---- a press whose button moves away under the pointer ----
   A person types in a box and presses Save. The press takes the focus out of
   the box, the rule's message appears or grows there and then, and everything
   under it moves down: the button is released somewhere else, so the browser
   makes no click, and the form was neither saved nor held, with no word
   (VALIDATE-4; every mode's message can do it, and REDCap's branching too).
   The person pressed the button, so the click is given to it: the pointer has
   not moved since the press, the button has, and the release is not on it. A
   person who changes their mind drags the pointer off the button, which is no
   click here either. tests/validate_messages_dom_js.cjs (F) locks this.

   The browser gives a press and a release on two elements to the nearest one
   that holds both. Where that one is a button, a link or a label, or stands in
   one, its click does the work: a checkbox pressed in its label and released
   on the label's words is ticked by the label, and a second click would take
   the tick away again. */
var QRID_PRESS_SLOP = 8;                       /* pixels a hand may move between press and release */
var QRID_PRESSABLE = { button: 1, a: 1, label: 1, summary: 1 };
var QRID_PRESSABLE_INPUT = { button: 1, submit: 1, image: 1, reset: 1, radio: 1, checkbox: 1 };
/* A picture that is a button: the calendar of a date box, which jQuery UI
   draws as a bare image, and one with an onclick of its own. */
function QRID_pressablePicture(t){
  return typeof t.onclick === "function" || /(^|\s)ui-datepicker-trigger(\s|$)/.test(t.getAttribute("class") || "");
}
function QRID_pressable(t){
  for(; t && t.getAttribute; t = t.parentNode){
    var tag = (t.tagName || "").toLowerCase();
    if(QRID_PRESSABLE[tag] === 1 || (tag === "input" && QRID_PRESSABLE_INPUT[String(t.type || "").toLowerCase()] === 1)
       || t.getAttribute("role") === "button" || (tag === "img" && QRID_pressablePicture(t))) return t;
  }
  return null;
}
(function(){
  if(typeof window === "undefined" || typeof window.addEventListener !== "function") return;
  var press = null;
  function top(el){ var r = el.getBoundingClientRect(); return { x: r.left, y: r.top }; }
  window.addEventListener("mousedown", function(e){
    press = null;
    if(!e || e.button !== 0 || e.isTrusted === false) return;
    var el = QRID_pressable(e.target);
    if(el && typeof el.getBoundingClientRect === "function") press = { el: el, at: top(el), x: e.clientX, y: e.clientY };
  }, true);
  window.addEventListener("mouseup", function(e){
    var p = press;
    press = null;
    if(!p || !e || e.button !== 0) return;
    if(Math.abs(e.clientX - p.x) > QRID_PRESS_SLOP || Math.abs(e.clientY - p.y) > QRID_PRESS_SLOP) return;
    /* the element the browser clicks: p.el itself, or the nearest one that holds both */
    var both = e.target;
    while(both && !(both.contains && both.contains(p.el))) both = both.parentNode;
    if(QRID_pressable(both)) return;
    var now = top(p.el);
    if(Math.abs(now.x - p.at.x) < 1 && Math.abs(now.y - p.at.y) < 1) return;
    if(!document.documentElement.contains(p.el) || p.el.disabled || !(p.el.offsetWidth || p.el.offsetHeight)) return;
    setTimeout(function(){ try { p.el.click(); } catch(x){} }, 0);    /* after the click the browser gives to what is there now */
  }, true);
})();
/* The survey buttons that save a response without finishing it, and the rule
   types that do not hold them (REQ-7). The server sends both on a survey page
   from php/modes.json (common.partialSaveButtons, "surveySave"). */
var QRID_PARTIAL_SAVE = (function(){
  var p = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.partialSave;
  return {
    buttons: (p && Array.isArray(p.buttons)) ? p.buttons : [],
    types: (p && Array.isArray(p.types)) ? p.types : []
  };
})();
/* Whether the element that asked for a save is one of those buttons. */
function QRID_partialSave(by){
  if(!QRID_PARTIAL_SAVE.buttons.length || !by) return false;
  return QRID_PARTIAL_SAVE.buttons.indexOf(QRID_actionName(by)) >= 0;
}
/* REDCap's own way into a data-entry save (LIVE-1). Pressing Enter in a text
   field runs a keydown handler that blurs the field and then calls
   dataEntrySubmit($('form#form :input[name="submit-btn-saverecord"]'))
   directly (REDCap 13 to 17). dataEntrySubmit ends in document.form.submit(),
   so there is no click on a save button and no submit event: neither listener
   above saw it, and a hard block saved anyway. Barcode scanners send Enter
   after each scan. Scripts and jQuery .trigger("click") reach the same
   function, because jQuery runs the button's inline onclick before the native
   click.
   The handler looks dataEntrySubmit up as a global when it runs, so replacing
   window.dataEntrySubmit puts the guard in front of every caller. A held save
   returns false and the original never runs. REDCap defines the function in a
   script loaded before this one, on data-entry forms and surveys alike. On a
   page still loading, DOMContentLoaded and load try again for a function
   defined later, and so does each Enter key, before REDCap's handler reads
   the function (QRID_watchEnter). A loaded page without the function gets no
   listener; a staff form is told, once, that the Enter key is not guarded
   there (QRID_guardMissing, FRM-12). */
function QRID_guardDataEntrySubmit(guard){
  function wrap(){
    var orig = window.dataEntrySubmit;
    if(typeof orig !== "function") return false;
    if(orig.__qridGuarded) return true;
    var guarded = function(ob){
      if(!UV_guard.clickPass){
        var self = this, args = arguments;
        /* again: a save the guard keeps back for a lookup is asked for
           again with the same arguments, through this wrapper */
        var ev = { type: "dataEntrySubmit", preventDefault: function(){}, stopImmediatePropagation: function(){},
                   again: function(){ return window.dataEntrySubmit.apply(self, args); } };
        if(!guard(ev, ob)){
          QRID_cancelEnter();
          return false;
        }
      }
      return orig.apply(this, arguments);
    };
    guarded.__qridGuarded = true;
    window.dataEntrySubmit = guarded;
    return true;
  }
  function settle(){ if(!wrap()) QRID_guardMissing(); }
  UV_guard.wrapSubmit = wrap;
  QRID_watchEnter();
  if(wrap()) return;
  if(document.readyState === "complete"){ QRID_guardMissing(); return; }
  if(document.readyState === "loading" && typeof document.addEventListener === "function"){
    document.addEventListener("DOMContentLoaded", wrap);
  }
  if(typeof window.addEventListener === "function") window.addEventListener("load", settle);
}
/* A rule that can block is live and REDCap's dataEntrySubmit was not there to
   wrap once the page had loaded: REDCap renamed it, or the page defines it
   later. Save-button clicks and form submits are still judged, but a save
   REDCap starts itself (the Enter key) is not. Said once: a line on a staff
   form (QRID_configErrorNotice is muted on surveys) and one in the console.
   Only where REDCap's own form (form#form) is on the page: without it there
   is no REDCap save to guard. */
var QRID_GUARD_MISSING_TEXT = "REDCap's save function (dataEntrySubmit) was not found when this page loaded, so a save " +
  "started with the Enter key is not held by a blocking rule here. Save buttons are still checked. " +
  "Tell the module's maintainer which REDCap version this is.";
function QRID_guardMissing(){
  if(UV_guard.missingSaid) return;
  if(typeof document === "undefined" || !document.getElementById || !document.getElementById("form")) return;
  UV_guard.missingSaid = true;
  try { if(typeof console !== "undefined" && console.warn) console.warn("Universal REDCap Validation Toolkit: " + QRID_GUARD_MISSING_TEXT); } catch(e){}
  try { QRID_configErrorNotice(QRID_GUARD_MISSING_TEXT); } catch(e2){}
}
/* The Enter key that led to a held save (LIVE-D4, live run 2026-10-30).
   REDCap's keydown handler calls dataEntrySubmit and does not cancel the key,
   so once the guard has held the save the browser goes on to its implicit
   submission: it presses the form's first submit-type button. A button with
   no type attribute is one, and REDCap draws the "Today" and "Now" buttons
   beside date fields that way, with an onclick that returns false. On a held
   save the date was set to today with no message and focus moved to it. When
   REDCap's own save runs, form.submit() reads the form first, so the same
   press changed nothing that was saved. The keydown and keypress of Enter in
   this task are noted in the capture phase, before any page handler, and a
   held save cancels them; the default action has not run yet while the
   handlers of the same event run. A textarea's Enter starts a new line and is
   left alone. */
function QRID_watchEnter(){
  if(UV_guard.enterWatched || typeof document.addEventListener !== "function") return;
  UV_guard.enterWatched = true;
  UV_guard.enterEvents = [];
  function note(e){
    if(!e || !(e.key === "Enter" || e.keyCode === 13 || e.which === 13)) return;
    /* a dataEntrySubmit defined since the page loaded is wrapped before
       REDCap's own keydown handler looks it up (FRM-12) */
    try { if(typeof UV_guard.wrapSubmit === "function") UV_guard.wrapSubmit(); } catch(_w){}
    var t = e.target;
    if(t && (t.tagName || "").toLowerCase() === "textarea") return;
    if(!UV_guard.enterEvents.length) setTimeout(function(){ UV_guard.enterEvents = []; }, 0);
    UV_guard.enterEvents.push(e);
  }
  document.addEventListener("keydown", note, true);
  document.addEventListener("keypress", note, true);
}
function QRID_cancelEnter(){
  var evs = UV_guard.enterEvents || [];
  for(var i = 0; i < evs.length; i++){
    try { if(typeof evs[i].preventDefault === "function") evs[i].preventDefault(); } catch(e){}
  }
}
/* Wire one message region under one input: polite live region + programmatic
   error relationship, so dynamic verdicts are exposed to assistive technology
   (WCAG 2.2 SC 4.1.3 / F103 — A11Y-001). */
/* $mode namespaces the region, because MODES COMPOSE on one field: a check rule
   and a constraint rule may both govern [study_id], and each attaches its own
   region. They all used to be given the same id, so a field under two rules got
   two elements with one DOM id and an aria-describedby naming it twice — invalid
   HTML, and an ambiguous programmatic relationship for a screen reader. The
   suffix follows the precedent QRID_attachErrorRegion already set with "-cfg".
   The check mode keeps the bare id: it is the original region, it is what
   tests/a11y_dom_js.cjs pins byte-for-byte, and single/pooled are mutually
   exclusive on a field so they can share it. */
function QRID_attachMsgRegion(input, fieldName, mode){
  var id = QRID_msgId(fieldName) + (mode ? "-" + mode : "");
  var msg = document.createElement("div");
  msg.style.display = "none";
  msg.id = id;
  if(msg.setAttribute){
    msg.setAttribute("role", "status");
    msg.setAttribute("aria-live", "polite");
    msg.setAttribute("aria-atomic", "true");
  }
  input.parentNode.insertBefore(msg, input.nextSibling);
  if(input.setAttribute && input.getAttribute){
    var desc = input.getAttribute("aria-describedby") || "";
    /* Never list the same region twice — a re-attach, or two modes racing, must
       not grow the attribute. */
    var seen = desc ? desc.split(/\s+/) : [];
    var dup = false;
    for(var i = 0; i < seen.length; i++) if(seen[i] === id) dup = true;
    if(!dup) input.setAttribute("aria-describedby", desc ? desc + " " + id : id);
  }
  return msg;
}
/* The buttons of a radio, yes/no or true/false field name the region too. The
   anchor is the hidden box that carries the answer, so a person who reached
   the buttons after "Cannot save yet" heard the option and nothing else
   (REQUIRED-9). Only for a mode that empties its region when it clears it: a
   hidden region is read out with the text it still holds. */
function QRID_describeOptions(input, fieldName, msg){
  var els = QRID_rowButtons(input, fieldName);
  for(var i = 0; i < els.length; i++){
    if(!els[i].setAttribute || !els[i].getAttribute) continue;
    var desc = els[i].getAttribute("aria-describedby") || "";
    if((" " + desc + " ").indexOf(" " + msg.id + " ") < 0) els[i].setAttribute("aria-describedby", desc ? desc + " " + msg.id : msg.id);
  }
}
/* QRID_attachMsgRegion for a field found by QRID_fieldAnchor, after $at when
   given (an autocomplete's text box), else after the anchor. A checkbox
   anchor is the FIRST option's input, so its region landed inside that
   option's row and vanished with it whenever @UVCHOICES hid the row: the
   save was blocked with no message on screen. It belongs to the option
   container, after the last row. */
function QRID_attachFieldRegion(found, fieldName, mode, at){
  var input = found.el;
  var msg = QRID_attachMsgRegion(at || input, fieldName, mode);
  if(found.checkbox && msg.parentNode && msg.parentNode === input.parentNode && input.parentNode.parentNode){
    var optionRow = input.parentNode, optionBox = optionRow.parentNode;
    optionRow.removeChild(msg);
    optionBox.appendChild(msg);
  }
  return msg;
}
/* ---- composite per-field presentation state -------------------------------
   The outline and aria-invalid live on the INPUT, which is shared by every mode
   attached to it, so the last mode to run used to decide what the field looked
   like. A field failing its format check could be painted green and announced
   as valid because a constraint rule on the same field happened to be satisfied
   — while the check rule's blocker still, correctly, refused the save.
   State is therefore kept PER MODE and reduced:
     outline      bad (red) > info (blue) > ok (green) > nothing
     aria-invalid any mode bad -> "true"; else any mode with an opinion ->
                  "false"; else the attribute is removed.
   "info" is deliberately not an opinion about validity (it is the uniqueness
   check saying "asking the server"), which keeps today's behaviour of clearing
   aria-invalid while a check is in flight. "warn" is the same: a lookup that
   could not be completed says nothing about the value.
   Save-blocking is NOT routed through here: each mode keeps its own guard item,
   which is what makes composition correct in the first place. */
var QRID_OUTLINE = { bad: "2px solid #c62828", warn: "2px solid #b7791f", info: "2px solid #0067c0", ok: "2px solid #2e9e44" };
function QRID_setModeState(input, mode, kind){   /* "bad" | "ok" | "warn" | "info" | null */
  if(!input) return;
  var st = input.__qridModeState;
  if(!st){ st = {}; input.__qridModeState = st; }
  if(kind === null || kind === undefined) delete st[mode]; else st[mode] = kind;
  var bad = false, warn = false, info = false, ok = false;
  for(var k in st){
    if(!Object.prototype.hasOwnProperty.call(st, k)) continue;
    if(st[k] === "bad") bad = true;
    else if(st[k] === "warn") warn = true;
    else if(st[k] === "info") info = true;
    else if(st[k] === "ok") ok = true;
  }
  input.style.outline = bad ? QRID_OUTLINE.bad
                     : warn ? QRID_OUTLINE.warn
                     : info ? QRID_OUTLINE.info
                     : ok   ? QRID_OUTLINE.ok : "";
  QRID_setInvalidState(input, bad ? true : (ok ? false : null));
  /* An autocomplete dropdown's <select> is hidden; what the user sees is its
     companion text input (QRID_followWidget). */
  var comp = input.__qridCompanion;
  if(comp && comp.style){
    comp.style.outline = input.style.outline;
    QRID_setInvalidState(comp, bad ? true : (ok ? false : null));
  }
  /* a field paired with a reason (@UVJUSTIFY) shows or hides its note once the
     mode's guard item has caught up, a tick later; a checkbox's anchor is
     named after its option (QRID_fieldAnchor) */
  var jf = input.__qridFieldName || input.__qridAnchorOf || input.name;
  if(typeof jf === "string" && UV_JUSTIFY[jf]) UV_JUSTIFY[jf].later();
}
/* Autocomplete dropdowns: REDCap pairs the hidden <select> with a companion
   text input (id rc-ac-input_<field>) that its widget finds right NEXT TO the
   select, so a message region left after the select sits between the two
   (reports/choices-dropdown-review-2026-09-17.md; @UVCHOICES does the same).
   Move the region after the companion's wrapper, describe the companion, and
   have QRID_setModeState paint the companion. The companion can render after
   the field binds, so callers run this on every check; it does nothing once
   done or when the field has no companion. */
function QRID_followWidget(input, msg, fieldName){
  if(!document.getElementById) return;
  var ac = document.getElementById("rc-ac-input_" + fieldName);
  if(!ac || msg.__qridBeside === ac) return;
  msg.__qridBeside = ac;
  input.__qridCompanion = ac;
  var host = ac.parentNode;
  if(host && host.parentNode) host.parentNode.insertBefore(msg, host.nextSibling);
  if(ac.setAttribute && ac.getAttribute){
    var desc = ac.getAttribute("aria-describedby") || "";
    if((" " + desc + " ").indexOf(" " + msg.id + " ") < 0)
      ac.setAttribute("aria-describedby", desc ? desc + " " + msg.id : msg.id);
  }
  if(ac.style) ac.style.outline = input.style.outline;
}
function QRID_setInvalidState(input, state){  /* true | false | null (empty field) */
  if(!input.setAttribute) return;
  if(state === null){ if(input.removeAttribute) input.removeAttribute("aria-invalid"); return; }
  input.setAttribute("aria-invalid", state ? "true" : "false");
}
/* Configuration-error message directly under an affected field (UX-001: the
   error belongs where the designer will look). Survey respondents get a
   generic line instead of technical detail; staff see the full message. A
   separate bound-marker and region id keep this from ever claiming the field
   against a live validator. Returns false when the field is not on this page
   (caller falls back to the page-level notice). A dropdown has no text input,
   so its error went only to the page-level notice (CHO-10): the select is the
   anchor then, and the region goes at the end of its cell, which keeps the
   select next to the companion input REDCap's autocomplete builds after it.
   Every mode shares the region, so its label names none of them. */
function QRID_attachErrorRegion(fieldName, configError){
  var input = QRID_findField(fieldName) || QRID_findAnchor(fieldName);
  if(!input || !input.parentNode) return false;
  if(input.getAttribute && input.getAttribute("data-qrid-err-bound")) return true;
  if(input.setAttribute) input.setAttribute("data-qrid-err-bound", "1");
  var msg = document.createElement("div");
  msg.id = QRID_msgId(fieldName) + "-cfg";
  if(msg.setAttribute){
    msg.setAttribute("role", "status");
    msg.setAttribute("aria-live", "polite");
    msg.setAttribute("aria-atomic", "true");
  }
  msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
    "font-size:13px;font-family:inherit;border:1px solid #e0b4b0;background:#fbeceb;color:#c62828";
  if((input.tagName || "").toLowerCase() === "select") input.parentNode.appendChild(msg);
  else input.parentNode.insertBefore(msg, input.nextSibling);
  if(input.setAttribute && input.getAttribute){
    var desc = input.getAttribute("aria-describedby") || "";
    input.setAttribute("aria-describedby", desc ? desc + " " + msg.id : msg.id);
  }
  msg.innerHTML = QRID_IS_SURVEY
    ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
    : "&#9888; Validator configuration error: " + QRID_escapeHtml(configError);
  return true;
}
/* Show a configuration error that has no field widget to sit under — a rule whose
   fields were all mis-typed / not on the form, or an @UVALIDATE tag on a non-text
   field (dropdown, radio, calc) where there is no <input>/<textarea> — in a single
   page-level notice, so it is never silently lost. Deduplicated by message.
   Muted on surveys: respondents cannot act on configuration detail, and field
   names/technical text do not belong on a public page (UX-001) — the same
   errors stay fully visible to staff on data-entry forms and in the module log. */
function QRID_configErrorNotice(message){
  if(QRID_IS_SURVEY) return;
  if(typeof document === "undefined" || !document.body) return;
  var box = document.getElementById("uvalidate-config-errors");
  if(!box){
    box = document.createElement("div");
    box.id = "uvalidate-config-errors";
    box.style.cssText = "margin:8px 0;padding:8px 12px;border-radius:4px;font-family:inherit;" +
      "font-size:13px;border:1px solid #e0b4b0;background:#fbeceb;color:#c62828;";
    box.innerHTML = "<b>&#9888; Universal REDCap Validation Toolkit — configuration error(s):</b>";
    var host = document.getElementById("form") || document.querySelector("form");
    if(host && host.parentNode) host.parentNode.insertBefore(box, host);
    else document.body.insertBefore(box, document.body.firstChild);
  }
  var seen = box.getAttribute("data-msgs") || "";
  if(seen.indexOf("" + message + "") >= 0) return;       /* already shown */
  box.setAttribute("data-msgs", seen + "" + message + "");
  var line = document.createElement("div");
  line.style.marginTop = "4px";
  line.innerHTML = "&bull; " + QRID_escapeHtml(message);
  box.appendChild(line);
}
/* One retry timer and one MutationObserver for every factory's late-render
   sweep (PRF-6). Each factory's boot() armed its own pair: on a page that
   lacks a rule's field (a multi-page survey, a form a rule does not belong
   to) 1,000 tags kept 232 observers and 233 intervals alive for 10 s, and
   each DOM change ran 232 callbacks. QRID_lateAttach(sweep) runs sweep at
   once; while it answers false it runs again on each 500 ms tick, at most 20
   ticks, and on each DOM change. The timer and the observer stop when no
   sweep is waiting. sweep(tick) is told whether a timer tick called it. A
   sweep that throws counts as a try, and the others still run. */
var QRID_late = { list: [], timer: null, mo: null };
function QRID_lateRun(tick){
  var list = QRID_late.list, keep = [];
  QRID_late.list = [];                    /* a sweep added while this runs waits for the next */
  QRID_lookupsOpen();                     /* the lookups of the fields found now: one request */
  for(var i = 0; i < list.length; i++){
    var e = list[i], done = false;
    try { done = e.sweep(tick === true) === true; } catch(err){ done = false; }
    if(done) continue;
    if(tick === true) e.tries++;
    if(e.tries < 20) keep.push(e);
  }
  QRID_lookupsClose();
  QRID_late.list = keep.concat(QRID_late.list);
  if(!QRID_late.list.length) QRID_lateStop();
}
function QRID_lateStop(){
  if(QRID_late.timer !== null && typeof clearInterval === "function") clearInterval(QRID_late.timer);
  QRID_late.timer = null;
  if(QRID_late.mo){ QRID_late.mo.disconnect(); QRID_late.mo = null; }
}
function QRID_lateAttach(sweep){
  var done = false;
  try { done = sweep(false) === true; } catch(err){ done = false; }
  if(done) return true;
  QRID_late.list.push({ sweep: sweep, tries: 0 });
  if(QRID_late.timer === null && typeof setInterval === "function"){
    QRID_late.timer = setInterval(function(){ QRID_lateRun(true); }, 500);
  }
  if(!QRID_late.mo && typeof MutationObserver !== "undefined" && typeof document !== "undefined" && document.body){
    QRID_late.mo = new MutationObserver(function(){ QRID_lateRun(false); });
    QRID_late.mo.observe(document.body, { childList: true, subtree: true });
  }
  return false;
}
/* ---- single-field validator (factory: one instance per config/rule) ---- */
/* ---- branched validation: shared variant plumbing (module feature) ---------
   A rule may arrive as a per-field BRANCH rule ({fields:[f], branches:[...]})
   built by php/Branching.php — several conditional rules sharing one field.
   Each branch is built into a VARIANT by the factory's makeVariant() (the
   whole mode-resolution + verdict closure, verbatim); a plain rule is exactly
   one variant, so the legacy path is byte-identical. Runtime semantics are
   specified normatively in php/Branching.php: one active variant validates;
   none -> the else variant if present, otherwise inert; more than one -> a
   conflict (a configuration problem — shown, never blocking, never guessed).
   tests/branch_dom_js.cjs locks the client side of the same scenario table
   tests/branching_php.php and tests/hook_php.php lock server-side. */
/* The callback a factory hands to a "when" gate or a watched field, which
   fire on every keystroke in the field they read. While the person is typing
   that field into a text box the check waits, and it runs once they leave
   the box: a
   number half typed ("7" on the way to "70") is not judged, and the live
   region does not announce an error per key. The save guard re-judges every
   field before it reads them (__qridRecheck), so a save never waits for a
   blur. */
function QRID_afterTyping(check){
  var waiting = null;
  return function(field){
    var a = typeof document !== "undefined" ? document.activeElement : null;
    var tag = a ? (a.tagName || "").toLowerCase() : "";
    var ty = a ? (a.type || "").toLowerCase() : "";
    var text = tag === "textarea" || (tag === "input" && ty !== "radio" && ty !== "checkbox"
      && ty !== "button" && ty !== "submit" && ty !== "hidden");
    /* only the box the changed field is typed into: a value a script wrote,
       or a field picked from a list, is judged at once wherever focus is */
    if(!text || typeof a.addEventListener !== "function" || typeof field !== "string" || a.name !== field){ check(); return; }
    if(waiting === a) return;
    waiting = a;
    a.addEventListener("blur", function left(){
      if(typeof a.removeEventListener === "function") a.removeEventListener("blur", left);
      if(waiting === a) waiting = null;
      setTimeout(check, 0);
    });
  };
}
/* The sentence a failing line gets when the rule rests on fields of other
   forms, read when the page was opened: the rule is advisory then, whatever
   its blockSave says, and the person can reload if the other form has changed
   since (VALIDATE-8, REQUIRED-8, CONFIRM-7). how: what the fields did, as in
   "compared against". fields: their names, "" for one on a form this person
   may not open (foldRuleConditions, $named). Nothing for a respondent.
   @UVASSERT, @UVWINDOW, @UVRANGE and @UVDELTA say how they used the fields;
   the other modes take the variant's snapshotNote (QRID_buildVariants). */
function QRID_snapshotNote(how, fields){
  if(QRID_IS_SURVEY) return "";
  var names = fields.filter(function(f){ return typeof f === "string" && f !== ""; });
  var what = QRID_escapeHtml(names.join(", "));
  if(names.length < fields.length) what += (what ? " and " : "") + "a value on another form";
  return ' <span style="opacity:.8">(' + how + " " + what + ", read when this page was opened — reload if it has changed since." +
    " This check does not block saving; it is re-checked after the save.)</span>";
}
function QRID_buildVariants(cfg, makeVariant){
  var variants = [], elseVariant = null;
  /* A rule deferred only because the page could not carry its data
     (deferredOnSave: checked when the record is saved) still has active
     variants, so a mode can check what needs no such data. */
  var unresolved = !!cfg.deferred && cfg.deferredOnSave !== true;
  /* Branch groups (php/Branching.php): a mode whose branches split by the
     value of one key (@UVRANGE: its reference) resolves them once per group,
     with an else per group. The dispatcher names the key (cfgFor). */
  var groupKey = (typeof cfg.branchGroup === "string" && cfg.branchGroup !== "") ? cfg.branchGroup : null;
  var groups = [], elseByGroup = Object.create(null), seenGroup = Object.create(null);
  /* A group whose branch selector the server could not resolve
     (selectorBlocked, UniversalValidator::foldRuleConditions): every branch of
     it is deferred, and its first variant stands for the group, so the page
     names the deferral even when none of its conditions holds. */
  var blockedGroups = Object.create(null);
  function build(input){
    var v = makeVariant(input);
    v.unavailable = !!input.deferred && v.deferred === undefined;
    /* deferredChecked: only this page could not be given the rule (a value on
       a form this viewer may not read); the post-save audit reads the saved
       values and does check it (TemporalRules::compile). */
    v.checkedOnSave = v.checkedOnSave === true || input.deferredChecked === true || cfg.deferredChecked === true;
    var snap = (input.snapshotFields && input.snapshotFields.length) ? input.snapshotFields
      : (cfg.snapshotFields && cfg.snapshotFields.length) ? cfg.snapshotFields : null;
    if(input.deferred || snap) v.blockSave = "off";
    /* what a failing line of a mode with no sentence of its own adds */
    v.snapshotNote = snap ? QRID_snapshotNote(v.snapshotHow || "checked because of", snap) : "";
    var g = groupKey && input[groupKey] != null ? String(input[groupKey]) : "";
    v.group = g;
    if(!seenGroup[g]){ seenGroup[g] = true; groups.push(g); }
    if(input.selectorBlocked === true && !blockedGroups[g]) blockedGroups[g] = v;
    return v;
  }
  var elses = [];
  if(cfg.branches && cfg.branches.length){
    for(var i = 0; i < cfg.branches.length; i++){
      var v = build(cfg.branches[i]);
      if(v.when === null){
        if(!elseVariant) elseVariant = v;
        if(!elseByGroup[v.group]) elseByGroup[v.group] = v;
        elses.push(v);
      }
      else variants.push(v);
    }
  } else {
    variants = [build(cfg)];
  }
  var all = elses.length ? variants.concat(elses) : variants;
  var configError = "";
  for(var c = 0; c < all.length; c++){
    if(all[c].configError){ configError = all[c].configError; break; }
  }
  var firstBlock = "off";
  for(var b = 0; b < all.length; b++){
    if(all[b].blockSave !== "off"){ firstBlock = all[b].blockSave; break; }
  }
  return { variants: variants, elseVariant: elseVariant, all: all,
           grouped: groups.length > 1, groups: groups, elseByGroup: elseByGroup, blockedGroups: blockedGroups,
           configError: configError, firstBlock: firstBlock, unresolved: unresolved, config: cfg };
}
/* Stands in for a branch group whose selector this page cannot resolve right
   now (a gate that answers "unknown"): the group's own deferral line, while the
   other groups judge. The post-save audit reads the saved values. */
function QRID_dynamicDeferralVariant(group){
  return { group: group, deferred: true, onSave: false, checkedOnSave: true, deferredWhy: [QRID_DYNAMIC_DEFERRAL],
           gate: null, watch: [], blockSave: "off", measureBlock: "off", when: null };
}
/* The variants whose gate is true right now; the else variant only when no
   conditional one is active. A gate-less variant (legacy rule without "when")
   is always active. With branch groups this holds per group: the result has
   one variant per group that applies, and two active variants of ONE group
   come back alone, marked "conflict". A selector that cannot be resolved
   (the server's selectorBlocked, or a gate that answers "unknown" here)
   belongs to its own group: that group contributes a deferred variant, and the
   other groups still judge. */
function QRID_activeVariants(vs){
  vs.config.dynamicDeferred = false;
  if(vs.unresolved && !vs.configError) return [];
  var act = [], unknown = Object.create(null);
  for(var i = 0; i < vs.variants.length; i++){
    var g = vs.variants[i].gate;
    if(!g || g.active()) act.push(vs.variants[i]);
    if(g && g.unresolved && g.unresolved()){
      if(!vs.grouped){ vs.config.dynamicDeferred = true; return []; }
      unknown[vs.variants[i].group] = true;
    }
  }
  if(vs.grouped){
    var byGroup = Object.create(null), gi, k, gk;
    var blocked = vs.blockedGroups || Object.create(null);
    for(k = 0; k < act.length; k++) (byGroup[act[k].group] = byGroup[act[k].group] || []).push(act[k]);
    for(gi = 0; gi < vs.groups.length; gi++){
      gk = vs.groups[gi];
      var list = byGroup[gk];
      /* A group the server set aside (blocked) defers as a whole: its
         conditions choose nothing, so two of them true is not a conflict, and
         the server skips it too (ruleFindings). A group with a gate that
         answers "unknown" here is different: when two of its other gates are
         true, the server, which reads the unknown one, sees a conflict too. */
      if(list && list.length > 1 && !blocked[gk]){ var clash = list.slice(0, 2); clash.conflict = true; return clash; }
    }
    act = [];
    for(gi = 0; gi < vs.groups.length; gi++){
      gk = vs.groups[gi];
      var one = blocked[gk] ? blocked[gk]
              : unknown[gk] ? QRID_dynamicDeferralVariant(gk)
              : byGroup[gk] ? byGroup[gk][0] : vs.elseByGroup[gk];
      if(one) act.push(one);
    }
  } else if(!act.length && vs.elseVariant) act = [vs.elseVariant];
  for(var a = 0; a < act.length; a++) if(act[a].unavailable) return [];
  return act;
}
/* More than one branch condition is true at once: a configuration problem,
   not a data problem — show it (generic on surveys), validate nothing, and
   NEVER hold the save (the server audit logs the same conflict). */
function QRID_renderConflict(msg, input, act, mode){
  msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
    "font-size:13px;font-family:inherit;border:1px solid #e0b4b0;background:#fbeceb;color:#c62828";
  msg.innerHTML = QRID_IS_SURVEY
    ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
    : '&#9888; Validation conflict: more than one "when" condition is true for this field right now — "' +
      QRID_escapeHtml(act[0].when) + '" and "' + QRID_escapeHtml(act[1].when) +
      '". The value was <b>NOT</b> validated; make the conditions mutually exclusive.';
  /* The input IS the guard item of the check mode only. Every other mode keeps
     its own guard item and releases it itself; clearing the input here lifted
     an @UVALIDATE block that had nothing to do with this rule. */
  if((mode || "check") === "check") input.__qridInvalid = false;
  QRID_setModeState(input, mode || "check", null);
}
/* NO variant is active AND the server deferred the whole rule. That is not the
   ordinary "no branch applies here" — it means every branch SELECTOR rested on
   a value the server could not resolve, so no branch can be chosen and the
   field stopped being checked. Falling straight through to inert() left the
   person typing with no indication whatsoever that validation had gone away
   (M-01), which is the silent failure the reasons exist to prevent.
   Survey respondents still get nothing: the reasons name other instruments and
   fields they must not learn about, and they could not act on a design problem
   anyway. Returns true when it rendered the notice; false leaves the caller's
   own inert path untouched, so an ordinary inapplicable rule is unchanged. */
function QRID_renderRuleDeferral(msg, input, cfg, mode){
  var n = QRID_ruleDeferralNotice(cfg);
  if(!n) return false;
  msg.style.cssText = n.css;
  msg.innerHTML = n.html;
  QRID_setModeState(input, mode || "check", null);
  return true;
}
/* The notice QRID_renderRuleDeferral writes, as { css, html }, or null when
   it writes none: for a factory that writes its region only on a change. */
function QRID_ruleDeferralNotice(cfg){
  if(QRID_IS_SURVEY || !cfg || (!cfg.deferred && !cfg.dynamicDeferred)) return null;
  if(cfg.dynamicDeferred) return QRID_deferralNotice([QRID_DYNAMIC_DEFERRAL], true);
  var why = cfg.deferredWhy;
  if(!why || !why.length) return null;
  return QRID_deferralNotice(why, cfg.deferredChecked === true);
}
/* A match key typed on this page names other saved data than the page was given. */
var QRID_DYNAMIC_DEFERRAL = "Current values cannot resolve this comparison. Save and reload to refresh matched data.";
/* The one wording for "this rule is not being checked", shared by the rule-level
   notice above and every validator's per-variant deferral. It was wrong once
   already — it promised the value would still be checked after saving, which the
   audit does not do for an unresolved reference — so there is exactly one copy.
   checkedOnSave: only this page could not resolve it (a match key typed here);
   the post-save audit reads the saved values and does check it. */
function QRID_renderDeferralNotice(msg, input, why, mode, checkedOnSave, subject){
  var n = QRID_deferralNotice(why, checkedOnSave, subject);
  msg.style.cssText = n.css;
  msg.innerHTML = n.html;
  QRID_setModeState(input, mode || "check", null);
}
/* The notice QRID_renderDeferralNotice writes, as { css, html }. */
function QRID_deferralNotice(why, checkedOnSave, subject){
  return { css: "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;overflow-wrap:anywhere;" +
    "font-size:13px;font-family:inherit;border:1px solid #d9c48a;background:#fdf8e6;color:#7a5c00",
    html: "&#9888; " + QRID_deferralText(why, checkedOnSave, subject) };
}
/* The notice's text, escaped, without its icon: also one line of a note with
   several (@UVRANGE with several references). subject, escaped HTML, names
   what is not checked when it is one part of a field ('Reference "x" is'). */
function QRID_deferralText(why, checkedOnSave, subject){
  return (subject ? subject + " not being checked — " : "This rule is not being checked — ") + QRID_escapeHtml(why.join(" ")) +
    (checkedOnSave ? " It is checked after the record is saved."
                   : " It is not checked after saving either; the study team needs to correct the rule.");
}
/* Clear a message region of @UVALIDATE. The text goes too: aria-describedby
   still names the region, and a hidden element named that way is read, so an
   emptied box went on saying "ID verified" to a screen reader (VALIDATE-14). */
function QRID_clearCheckMsg(msg, input){
  msg.style.display = "none";
  msg.innerHTML = "";
  QRID_setModeState(input, "check", null);
}

function QRIDSingleInit(QRID_CONFIG){

  function styleMsg(el, kind){   /* kind: true=ok, false=bad, "info"=typing, "err"=config error */
    var c = (kind === true) ? "#bcd9bd;background:#eef7ef;color:#2e7d32"
          : (kind === "info") ? "#c9dbf5;background:#eef3fb;color:#3a567f"
          : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = QRID_okShown(kind === true) + ";margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " + c;
  }

  /* ---- one validation VARIANT: the whole mode-resolution + verdict closure,
     built once per rule (legacy) or once per branch (branch rules). ---- */
  function makeVariant(cfg){

  /* ---- resolve the accepted ID formats from the config ----
     One rule = one or more ALTERNATES, each with its own pattern and its own
     check algorithm. A legacy scalar rule normalizes to exactly one alternate,
     so the verdict below is a single loop rather than two code paths. */
  var configError = cfg.configErrorOverride || "";
  var A0 = QRID_alternatesOf(cfg);
  configError = configError || A0.error;
  var ALTS = A0.list, HAS_ALTS = !!(cfg.alternates != null && cfg.alternates !== "");
  if(!configError && HAS_ALTS && cfg.idPattern){
    configError = "a rule with \"alternates\" must not also set a rule-level \"pattern\" — " +
      "give each alternate its own.";
  }
  for(var ai = 0; ai < ALTS.length && !configError; ai++){
    var A = ALTS[ai], an = QRID_altName(A, ai);
    if(A.algorithm !== "none" && !Q.ALGORITHMS[A.algorithm]){
      configError = "Unknown algorithm \"" + A.algorithm + "\"" +
        (HAS_ALTS ? " on " + an : "") + ". Valid: " + Object.keys(Q.ALGORITHMS).join(", ") + ".";
      break;
    }
    A.check = (A.algorithm !== "none");
    if(A.pattern){
      var gA = QRID_gatePattern(A.pattern, HAS_ALTS ? an : "");
      if(gA.error){ configError = gA.error; break; }
      A.re = gA.re;
    } else { A.re = null; }
    A.regexOnly = (!A.check && !!A.re);
    if(!A.check && !A.regexOnly){
      configError = (HAS_ALTS ? an + ": algorithm" : "algorithm") + " is \"none\" and no " +
        (HAS_ALTS ? "pattern" : "idPattern") + " is set — nothing to validate. " +
        "Set the check algorithm your IDs were minted with, or (for a legacy project " +
        "without check characters) set " + (HAS_ALTS ? "pattern" : "idPattern") + " to your ID regex.";
      break;
    }
    A.source = A.source || "normalized_id";
    if(A.check && A.source !== "normalized_id" && A.source !== "digits_only" && A.source !== "sequence_only"){
      configError = 'Unknown source "' + A.source + '"' + (HAS_ALTS ? " on " + an : "") +
        " — use normalized_id, digits_only or sequence_only.";
      break;
    }
    A.scheme = A.check ? Q.makeScheme({
      /* explicit fallbacks: an absent key must not override makeScheme's
         defaults with undefined (Object.assign copies undefined values) */
      algorithm: A.algorithm, source: A.source,
      placement: "append", delimiter: "-",
      normalize_rules: { strip_delimiters: A.strip || "", uppercase: true,
                         unify_unicode_dashes: true, keep_only: null },
      enabled: true
    }) : null;
    A.nCheck = A.check ? Q.ALGORITHMS[A.algorithm].nCheckChars : 0;
  }
  var CHECK_MODE = false, REGEX_ONLY = false, MIXED = false;
  if(!configError){
    var nChk = 0;
    for(var si = 0; si < ALTS.length; si++) if(ALTS[si].check) nChk++;
    CHECK_MODE = nChk > 0;
    REGEX_ONLY = nChk === 0;
    MIXED      = nChk > 0 && nChk < ALTS.length;
  }
  /* regex target: trimmed + uppercased + unicode dashes unified, but separators
     KEPT — user patterns are written against the printed form (FC1-1001). */
  var REGEX_RULES = { strip_delimiters: "", uppercase: true,
                      unify_unicode_dashes: true, keep_only: null };

  /* ---- progressive format guidance ------------------------------------------
     Tokenize a SIMPLE pattern (literals, [classes], \d, {n} {n,} {n,m} ? + )
     into atoms so that, while the fielder types, we can say exactly what is
     still remaining ("2 more digits, then 1 letter"). Patterns using groups,
     alternation or other advanced syntax return null -> guidance is skipped and
     validation stays binary (full regex remains the authority either way). */
  function tokenizePattern(pat){
    pat = QRID_patternBody(pat);
    var atoms = [], i = 0, n = pat.length;
    function quant(){
      var c = pat.charAt(i);
      if(c === "{"){
        var m = /^\{(\d+)(,(\d*)?)?\}/.exec(pat.slice(i));
        if(!m) return null;
        i += m[0].length;
        var lo = parseInt(m[1], 10);
        if(m[2] !== undefined && !m[3]) return [lo, Math.max(lo, 64), true];
        return [lo, (m[2] === undefined) ? lo : parseInt(m[3], 10), false];
      }
      if(c === "?"){ i++; return [0, 1, false]; }
      if(c === "+"){ i++; return [1, 64, true]; }       /* 64 is what the hint says; open: there is no limit */
      if(c === "*"){ i++; return [0, 64, true]; }
      return [1, 1, false];
    }
    while(i < n){
      var ch = pat.charAt(i), src, desc;
      if(ch === "(" || ch === ")" || ch === "|") return null;      /* unsupported */
      if(ch === "["){
        var j = i + 1, body = "";
        if(pat.charAt(j) === "^"){ body += "^"; j++; }
        for(; j < n; j++){
          if(pat.charAt(j) === "\\"){ body += pat.substr(j, 2); j++; continue; }
          if(pat.charAt(j) === "]") break;
          body += pat.charAt(j);
        }
        if(j >= n) return null;
        i = j + 1;
        src = "[" + body + "]";
        desc = (body === "0-9") ? "digit" : (body === "A-Z") ? "letter"
             : (body === "0-9A-Z" || body === "A-Z0-9") ? "letter/digit"
             : "one of [" + body + "]";
      } else if(ch === "\\"){
        var e = pat.charAt(i + 1); i += 2;
        if(e === "d"){ src = "[0-9]"; desc = "digit"; }
        else if(e === "w" || e === "s" || e === "D" || e === "W" || e === "S") return null;
        else { src = "\\" + e; desc = '"' + e + '"'; }
      } else if(ch === "."){
        i++; src = "[\\s\\S]"; desc = "any character";
      } else {
        i++; src = ch.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"); desc = '"' + ch + '"';
      }
      var q = quant();
      if(!q) return null;
      var re; try { re = new RegExp("^(?:" + src + ")$"); } catch(_e){ return null; }
      atoms.push({ re: re, min: q[0], max: q[1], open: q[2], desc: desc });
    }
    return atoms.length ? atoms : null;
  }
  /* Per-alternate atom chains. A hand-written alternation pattern kills guidance
     outright (tokenizePattern bails on "|"), but each alternate carries its OWN
     clean pattern, so a multi-format rule gets guidance back — narrowed to the
     one alternate still in play. */
  if(!configError){
    for(var ti = 0; ti < ALTS.length; ti++)
      ALTS[ti].atoms = ALTS[ti].re ? tokenizePattern(ALTS[ti].pattern) : null;
  }
  var ANY_ATOMS = false;
  for(var ti2 = 0; ti2 < ALTS.length; ti2++) if(ALTS[ti2].atoms) ANY_ATOMS = true;
  function atomPhrase(count, a){
    return (count > 1 ? count + " x " : "") + a.desc;
  }
  function remainingText(atoms, atomIdx, stillNeeded){
    var parts = [], k;
    if(stillNeeded > 0) parts.push(atomPhrase(stillNeeded, atoms[atomIdx]));
    for(k = atomIdx + 1; k < atoms.length && parts.length < 5; k++){
      if(atoms[k].min > 0) parts.push(atomPhrase(atoms[k].min, atoms[k]));
      else parts.push("optionally " + atomPhrase(atoms[k].max, atoms[k]));
    }
    if(k < atoms.length) parts.push("...");
    return parts.join(", then ");
  }
  /* Walk the typed value along the atoms: 'match' | {partial} | {mismatch}.
     Every way to read the value so far is kept, the greedy one first, since a
     part of variable length can take a character of the part after it: read
     greedily only, [A-Z]{2,3}T[0-9]{4} refused "ABT12" at character 4 while a
     person typed the valid ABT1234 (VALIDATE-5). The wrong character is the
     first one no reading takes. The full regex stays the final authority on
     completeness. A reading is [atom, how many characters it took]. */
  function walkPattern(s, atoms){
    var reads = [[0, 0]], i, r;
    /* what reading r can do next: take(atom, count) for each atom that may take
       a character now, and take(atoms.length, 0) when the ID can end here */
    function next(r, take){
      var ai = r[0], n = r[1];
      for(; ai < atoms.length; ai++, n = 0){
        if(atoms[ai].open || n < atoms[ai].max) take(ai, n);
        if(n < atoms[ai].min) return;
      }
      take(ai, 0);
    }
    for(i = 0; i < s.length; i++){
      var ch = s.charAt(i), on = [], seen = {}, fits = {}, wanted = [];
      for(r = 0; r < reads.length; r++) next(reads[r], function(ai, n){
        var a = atoms[ai], want = a ? a.desc : "end of ID";
        if(wanted.indexOf(want) < 0) wanted.push(want);
        if(!a) return;
        if(!Object.prototype.hasOwnProperty.call(fits, ai)) fits[ai] = a.re.test(ch);
        if(!fits[ai]) return;
        n = a.open && n >= a.min ? n : n + 1;
        if(!seen[ai + "," + n]){ seen[ai + "," + n] = true; on.push([ai, n]); }
      });
      if(!on.length)
        return { state: "mismatch", pos: i, got: ch,
                 expected: wanted.length > 3 ? wanted.slice(0, 3).join(" or ") + " or others" : wanted.join(" or ") };
      reads = on;
    }
    var done = false;
    for(r = 0; r < reads.length; r++) next(reads[r], function(ai){ if(ai === atoms.length) done = true; });
    if(done) return { state: "match" };
    var at = reads[0][0], took = reads[0][1];
    while(took >= atoms[at].min){ at++; took = 0; }
    return { state: "partial", atomIdx: at, needed: atoms[at].min - took };
  }

  /* Deliberately NOT a copy-paste "did you mean" ID: if the typo is in the BODY,
     a re-stamped suggestion would be a perfectly-valid-looking WRONG participant.
     Instead, state conditionally what the final character(s) would be. */
  function suggestion(raw, A){
    /* Offered only for ONE candidate format: with two shapes matched, naming
       either one's check character is a coin flip presented as advice. */
    if(!cfg.suggestFix || !A || !A.check || A.source !== "normalized_id" || A.nCheck < 1) return "";
    try {
      var norm = Q.normalize(raw, A.scheme.normalize_rules);
      if(norm.length <= A.nCheck) return "";
      var expected = Q.ALGORITHMS[A.algorithm].compute(norm.slice(0, -A.nCheck));
      return ' If everything before the last ' + (A.nCheck > 1 ? A.nCheck + ' characters' : 'character') +
        ' is correct, the ID should end in <b style="font-family:monospace">' + QRID_escapeHtml(expected) + "</b>." +
        " Otherwise the typo is earlier in the ID.";
    } catch(e){ return ""; }
  }
  function nameOf(A, i){ return QRID_escapeHtml(A.label ? A.label : "format " + (i + 1)); }
  function verdict(v, isFinal){
    /* returns {ok: true|false|"info", html} for a non-empty value; a value
       that fails also says why in kind: "check" (a format's shape matched,
       or the rule has no shape, and the check character failed), "shape"
       (no format's shape matched) or "chars" (a character no ID holds). The
       camera scanner refuses a code that fails by its shape or its
       characters, since it is not an ID for the field at all.
       Three passes, in the order that tells the fielder WHICH kind of mistake
       they made: 1) does any format accept it, 2) did a format's SHAPE match
       but its check character fail, 3) no shape matched — guide the typing.
       For a single-format rule each pass collapses to today's branch, so the
       wording is unchanged. */
    var normR = Q.normalize(v, REGEX_RULES).trim();
    var i, A, shapeFailed = [];

    /* ---- pass 1: acceptance, by shape ownership ----
       A value whose shape matches ANY check-bearing alternate belongs to that
       family and must pass its check character. Format-only alternates are
       consulted only when no check-bearing shape matched, so they can never
       accept a mis-scanned check-bearing ID, whatever the patterns overlap and
       whatever the declaration order. Twin of validateSingleField (php). */
    for(i = 0; i < ALTS.length; i++){
      A = ALTS[i];
      if(A.regexOnly) continue;
      if(A.re && !A.re.test(normR)) continue;
      if(Q.validateIdCheck(v, A.scheme)){
        if(!A.re) return { ok: true, html: "&#10003; ID verified &mdash; the check character matches." };
        return { ok: true, html: "&#10003; " + (MIXED ? nameOf(A, i) + ": format" : "Format") +
          " OK <b>and</b> check character verified." };
      }
      shapeFailed.push(A);           /* shape matched (or no shape to match), check did not */
    }
    for(i = 0; i < ALTS.length && !shapeFailed.length; i++){
      A = ALTS[i];
      if(!A.regexOnly || !A.re.test(normR)) continue;
      return { ok: true, html: "&#10003; " + (MIXED ? nameOf(A, i) + " format OK" : "ID format OK") +
        ". (" + (MIXED ? "IDs in this format carry" : "This project's IDs carry") + " no check " +
        "character, so typos that keep the format cannot be detected.)" };
    }

    /* A full-width digit or an invisible character left by a copy and paste
       reads as a check-character typo below; name it instead (LIVE-5). No
       format accepted the value, and every ID alphabet is printable ASCII. */
    if(/[^\x20-\x7E]/.test(String(v).trim())){
      return { ok: false, kind: "chars", html: "&#10007; This value contains a character that is not allowed in an ID, such " +
        "as a full-width or accented letter or digit, or an invisible character that a copy and paste can " +
        "leave. Please re-type it." };
    }

    /* ---- pass 2: a shape matched but its check character failed ---- */
    if(shapeFailed.length){
      var only = shapeFailed.length === 1 ? shapeFailed[0] : null;
      if(only && !only.re){
        return { ok: false, kind: "check", html: "&#10007; This ID's check character does <b>not</b> match &mdash; " +
          "probably a typo or mis-scan. Please re-scan or re-type it." + suggestion(v, only) };
      }
      return { ok: false, kind: "check", html: "&#10007; The format is correct, but the CHECK character does " +
        "<b>not</b> match &mdash; one of the characters is mistyped. Please re-scan or re-type it." +
        suggestion(v, only) };
    }

    /* ---- pass 3: nothing matched — narrow the guidance to ONE format ---- */
    if(ANY_ATOMS){
      var live = [], mism = null;
      for(i = 0; i < ALTS.length; i++){
        if(!ALTS[i].atoms) continue;
        var w = walkPattern(normR, ALTS[i].atoms);
        if(w.state === "partial") live.push({ a: ALTS[i], i: i, w: w });
        else if(w.state === "mismatch" && !mism) mism = w;
      }
      if(live.length === 1){
        /* rem is built from the configured pattern (atom .desc, which may
           echo a raw [class] body) — escape before it reaches innerHTML. */
        var rem = QRID_escapeHtml(remainingText(live[0].a.atoms, live[0].w.atomIdx, live[0].w.needed));
        var who = MIXED || ALTS.length > 1 ? nameOf(live[0].a, live[0].i) + " &mdash; remaining: "
                                           : "remaining: ";
        if(!isFinal) return { ok: "info", kind: "shape", html: "&#8230; format OK so far &mdash; " + who + "<b>" + rem + "</b>." };
        return { ok: false, kind: "shape", html: "&#10007; FORMAT error &mdash; the ID is incomplete. Still " +
          (MIXED || ALTS.length > 1 ? "matching " + nameOf(live[0].a, live[0].i) + ", remaining: "
                                    : "remaining: ") + "<b>" + rem + "</b>." };
      }
      if(live.length > 1){
        /* Several formats are still possible, so no single remaining-characters
           hint is true yet. Name the candidates instead of guessing one. */
        var names = live.map(function(x){ return nameOf(x.a, x.i); }).join(", ");
        if(!isFinal) return { ok: "info", kind: "shape",
          html: "&#8230; format OK so far &mdash; still matching: <b>" + names + "</b>." };
        return { ok: false, kind: "shape", html: "&#10007; FORMAT error &mdash; the ID is incomplete. Still " +
          "matching: <b>" + names + "</b>." };
      }
      if(mism && ALTS.length === 1){
        return { ok: false, kind: "shape", html: "&#10007; FORMAT error at character " + (mism.pos + 1) +
          ": expected " + QRID_escapeHtml(mism.expected) + ", got <b style=\"font-family:monospace\">" +
          QRID_escapeHtml(mism.got) + "</b>." +
          (CHECK_MODE ? " (The check character is only tested once the format is right.)" : "") };
      }
    }
    if(ALTS.length > 1){
      var all = ALTS.map(function(x, k){ return nameOf(x, k); }).join(", ");
      return { ok: false, kind: "shape", html: "&#10007; FORMAT error &mdash; this matches none of this field's " +
        "accepted ID formats (<b>" + all + "</b>). Please re-scan or re-type it." };
    }
    return { ok: false, kind: "shape", html: "&#10007; FORMAT error &mdash; this does <b>not</b> match this " +
      "project's ID format. Please re-scan or re-type it." };
  }

  /* A respondent gets the verdict in plain words: no position, no pattern, no
     check character (USER_GUIDE "Surveys and accessibility", VALIDATE-7), the
     sentences of php/messages/catalog.json for a survey. What the value holds
     that no ID can ("chars") is said as on a form. */
  function plain(r){
    if(r.ok === true) r.html = "&#10003; This ID is OK.";
    else if(r.ok === "info") r.html = "&#8230; This is not complete yet.";
    else if(r.kind === "check") r.html = "&#10007; This ID looks mistyped - please check it.";
    else if(r.kind === "shape") r.html = "&#10007; This entry is not in the expected format.";
    return r;
  }
  var BLOCK = cfg.blockSave || "off";
  if(BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
    configError = configError || 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
  }
  /* optional "when" condition: null when absent (no behavior change) */
  var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
  return { configError: configError, gate: GATE, blockSave: BLOCK,
           verdict: QRID_IS_SURVEY ? function(v, isFinal){ return plain(verdict(v, isFinal)); } : verdict,
           when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
           mode: { check: CHECK_MODE, regexOnly: REGEX_ONLY, guidance: ANY_ATOMS,
                   mixed: MIXED, alternates: ALTS.length } };
  }
  /* ---- end makeVariant ---- */

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var IS_BRANCH = !!(QRID_CONFIG.branches && QRID_CONFIG.branches.length);
  var ANY_BLOCK = VS.firstBlock !== "off";

  function attach(fieldName){
    var input = QRID_findField(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound")) return true;  /* idempotent */
    if(input.setAttribute) input.setAttribute("data-qrid-bound", "1");
    var msg = QRID_attachMsgRegion(input, fieldName);
    function check(isFinal){
      /* which variant applies right now? (a legacy rule = one variant whose
         gate, if any, is its "when"; a branch rule = one per branch) */
      var act = QRID_activeVariants(VS);
      if(!act.length){
        /* no condition is true -> the field is inert: clear any verdict and
           never hold the save (the submit guard reads only __qridInvalid).
           Unless no branch could be CHOSEN at all, which is a rule problem and
           has to be said out loud (M-01). */
        input.__qridInvalid = false;
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "check")){ QRID_setModeState(input, "check", null); return; }
        QRID_clearCheckMsg(msg, input);
        return;
      }
      if(act.length > 1){
        QRID_renderConflict(msg, input, act, "check");
        return;
      }
      var V = act[0];
      input.__qridBlockMode = V.blockSave;   /* the ACTIVE variant governs blocking */
      var v = (input.value || "").trim();
      if(!v || QRID_isMissingCode(v)){
        QRID_clearCheckMsg(msg, input);
        input.__qridInvalid = false;
        return;
      }
      if(v.length > QRID_MAX_SINGLE_LEN){
        styleMsg(msg, false);
        msg.innerHTML = QRID_IS_SURVEY ? "&#10007; This entry is too long."
          : "&#10007; This value is too long for an ID: it has more than " + QRID_MAX_SINGLE_LEN + " characters." + V.snapshotNote;
        QRID_setModeState(input, "check", "bad"); input.__qridInvalid = true;
        QRID_setModeState(input, "check", "bad");
        return;
      }
      var r = V.verdict(v, !!isFinal);
      styleMsg(msg, r.ok);
      QRID_setModeState(input, "check", (r.ok === true) ? "ok"
                          : (r.ok === "info") ? "info" : "bad");
      input.__qridInvalid = (r.ok !== true);          /* "info" (still typing) also blocks a save */
      QRID_setModeState(input, "check", (r.ok === true) ? "ok" : ((r.ok === "info") ? "info" : "bad"));    /* "info" is not announced as an error yet */
      msg.innerHTML = r.html + (r.ok === false ? V.snapshotNote : "");
    }
    var debounced = QRID_debounced(function(){ check(false); });
    input.addEventListener("input", debounced);
    input.addEventListener("change", function(){ if(debounced.cancel) debounced.cancel(); check(true); });
    input.addEventListener("blur", function(){ if(debounced.cancel) debounced.cancel(); check(true); });
    /* a condition flip (true<->false) re-runs the full check for this field */
    for(var gi = 0; gi < VS.variants.length; gi++){
      if(VS.variants[gi].gate) VS.variants[gi].gate.onChange(function(){ check(true); });
    }
    /* register BEFORE the initial check: check() stamps the ACTIVE variant's
       blockSave on the input, and registration must never clobber it */
    if(ANY_BLOCK && !configError){
      /* re-judged at save: a value or a "when" controller changed without an
         event (a calc, a script) must not leave a stale verdict (VAL-6) */
      input.__qridRecheck = function(){ if(debounced.cancel) debounced.cancel(); check(true); };
      QRID_registerBlocker(input, fieldName, VS.firstBlock, "check");
    }
    check(true);
    return true;
  }
  /* per-field registry (namespace .validators — testing / power users).
     test(v) judges v, test() the value the field holds, as check() does: a
     blank value or a Missing Data Code is nothing to judge (null), a value
     past QRID_MAX_SINGLE_LEN fails, and a branched rule answers by its one
     active branch (null when none is, or more than one). */
  function judge(V, v, isFinal){
    v = String(v == null ? "" : v).trim();
    if(!v || QRID_isMissingCode(v)) return null;
    if(v.length > QRID_MAX_SINGLE_LEN) return { ok: false, kind: "long" };
    return V.verdict(v, isFinal !== false);
  }
  (QRID_CONFIG.fields || []).forEach(function(f){
    function given(args){ return args.length > 0 ? args[0] : QRID_WHEN.readRef(f, null); }
    if(IS_BRANCH){
      QRID_registerValidator(f, { type: "single", branch: true, takesValue: true,
        branches: VS.all.map(function(V){ return { when: V.when, mode: V.mode,
          test: function(v, isFinal){ return configError ? null : judge(V, v, isFinal); } }; }),
        active: function(){ return QRID_activeVariants(VS); },
        test: function(v, isFinal){
          var act = QRID_activeVariants(VS);
          return (configError || act.length !== 1) ? null : judge(act[0], given(arguments), isFinal);
        } });
      return;
    }
    var V0 = VS.all[0];
    QRID_registerValidator(f, { type: "single", takesValue: true,
      mode: { check: V0.mode.check, regexOnly: V0.mode.regexOnly, configError: configError,
              guidance: V0.mode.guidance, blockSave: V0.blockSave },
      /* whether the rule applies now: its "when" gate (the camera scanner asks, QRID_scanVerdict) */
      active: function(){ return QRID_activeVariants(VS); },
      test: function(v, isFinal){ return configError ? null : judge(V0, given(arguments), isFinal); } });
  });
  function boot(){
    if(configError){
      /* Put the error on the affected field(s) when they are on this page —
         that is where the designer will look (UX-001); fields not present
         fall back to ONE page-level notice (muted on surveys). Nothing to
         validate either way, so no retry/observer is armed. */
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* REDCap builds the form progressively: fields that are not there yet
       are retried on the page's one late-render timer and observer, which
       give up after 10 s (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){
      pending = pending.filter(function(f){ return !attach(f); });
      return pending.length === 0;
    });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- constraint validator (@UVASSERT) ------------------------------------
   The field is invalid unless its "assert" condition holds — the shared
   when-engine used as a TEST here, not just an applicability gate. Reuses the
   branch plumbing (QRID_buildVariants/activeVariants), the a11y status region
   and the save guard. An EMPTY field is inert (emptiness is @UVREQUIRED's job,
   not a constraint's). The verdict wording is the designer's own "message"
   (only they can word an arbitrary relationship), with a generic fallback.
   tests/constraint_dom_js.cjs locks this DOM contract; php/AnnotationRules.php
   (parser) and UniversalValidator::auditRule (server audit) are the twins. */
function QRIDConstraintInit(QRID_CONFIG){
  function styleMsg(el, ok){
    var c = ok ? "#bcd9bd;background:#eef7ef;color:#2e7d32"
               : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = QRID_okShown(!!ok) + ";margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " + c;
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    /* the assert is the TEST: active()===true means the value is VALID. A rule
       that reaches the client has been syntax-validated by every config
       channel, so gateFor returns a real gate; null only when there is no
       condition at all, which is a configuration error for a constraint. */
    /* The ONE non-gate use of gateFor: this is the constraint's TEST, where
       true means VALID. An operand that has not been entered cannot violate a
       constraint, so an unanswerable ordered comparison passes rather than
       inventing a violation (CRIT-01) — the opposite of a "when" gate four
       lines below, which stays on the inert default. */
    /* Text matches case-insensitively ('Yes' = 'yes') unless the rule sets
       "caseSensitive": true — strictly true, as the server stores it. The same
       flag governs this rule's "when" gate below. "exact": true makes = and <>
       of the test compare character for character (AST-2); the gate keeps the
       caseSensitive flag. */
    var assertGate = configError ? null : QRID_WHEN.gateFor(cfg.assert, cfg.assertAst, QRID_BLANK_PASSES,
                                                            cfg.exact === true ? QRID_WHEN_EXACT : cfg.caseSensitive === true);
    if(!configError && !assertGate){
      configError = "@UVASSERT has no condition to check — set an \"assert\" such as [end_date]>=[start_date].";
    }
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    /* DEFERRED (server set it): this assert compares against an off-page field
       the viewer may not read, so the condition had to be frozen at page-load
       truth. A frozen verdict is wrong in BOTH directions once the user types —
       it would flag a correct value and pass a wrong one — so the browser states
       no verdict at all and never blocks. Where the reference itself could not be
       RESOLVED nothing re-checks it later either — the audit reports the rule as
       unconfigurable and returns — which is why the notice says so plainly rather
       than promising a post-save check. See php/Logic.php fold(). */
    var DEFERRED = !configError && !!cfg.deferred;
    if(DEFERRED) BLOCK = "off";
    /* ADVISORY-ONLY CROSS-FORM (policy decision, 1.6.0).
       An off-page operand is resolved ONCE, when the page is built. Nothing can
       refresh it while the page is open, so a concurrent edit on the other form
       makes this verdict stale — and a stale verdict that PASSES is silent, while
       a stale one that FAILS was a dead end. redcap_save_record runs after the
       write and cannot recover either case.
       A snapshot therefore never drives a save block. Cross-form rules give live
       feedback as you type; the post-save audit and the Validation scan RECORD
       violations after the fact, which is a detection record and not enforcement.
       The module does not claim a guarantee a page-load snapshot cannot support.
       This covers the applicability GATE as well as the assert: a stale "when"
       switches a rule on or off, which is as wrong as a stale verdict.
       Same-instrument rules are unaffected — both sides are live in the DOM, so
       nothing there is a snapshot. */
    var SNAPSHOT_ADVISORY = !configError && cfg.snapshotFields && cfg.snapshotFields.length;
    if(SNAPSHOT_ADVISORY) BLOCK = "off";
    /* Off-page operands are resolved once, when the page is built. Naming them
       on a failure lets the user tell a real violation from a stale snapshot
       (someone edited the other form in another tab) and reload — without it a
       wrong hard block is a dead end with no explanation (M-02). */
    var SNAPSHOT = (!configError && cfg.snapshotFields && cfg.snapshotFields.length)
                   ? cfg.snapshotFields : null;
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);   /* applicability */
    return { configError: configError, assertGate: assertGate, gate: GATE, blockSave: BLOCK,
             deferred: DEFERRED, snapshot: SNAPSHOT,
             deferredWhy: (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             mode: { constraint: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = VS.firstBlock !== "off";

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-c")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-c", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "c");
    /* Own guard item — a WRAPPER, not the input element. A check rule (or a
       later required/unique rule) may sit on the SAME input; each mode keeps an
       INDEPENDENT invalid/block state so they compose instead of stomping one
       shared flag. Readonly/disabled fields keep their message but never trap
       the save (the anchor's state is copied onto the wrapper). */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} },
                /* re-judged at save: a referenced value changed without an
                   event (a calc, a radio reset) must not leave a stale
                   verdict (AST-7) */
                __qridRecheck: function(){ check(); } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "constraint");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    function inert(){ msg.style.display = "none"; QRID_setModeState(input, "c", null); setGuard(false); }
    function check(){
      var act = QRID_activeVariants(VS);
      if(!act.length){
        /* no applicability gate true -> inert, unless no branch could be CHOSEN
           at all, which is a rule problem and has to be said out loud (M-01). */
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "c")){ setGuard(false); QRID_setModeState(input, "c", null); return; }
        inert(); return;
      }
      if(act.length > 1){                               /* branch conflict: show, validate nothing, never block */
        styleMsg(msg, false);
        msg.innerHTML = QRID_IS_SURVEY
          ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
          : '&#9888; Validation conflict: more than one "when" condition is true for this field right now — "' +
            QRID_escapeHtml(act[0].when) + '" and "' + QRID_escapeHtml(act[1].when) +
            '". The value was <b>NOT</b> validated; make the conditions mutually exclusive.';
        QRID_setModeState(input, "c", null); setGuard(false); return;
      }
      var V = act[0];
      /* Frozen assert: state no VERDICT rather than a stale one (see
         makeVariant). But say WHY, on staff forms: the server builds a
         human-readable reason ("… is on a different repeating instrument",
         "… is not collected in this event") and silently discarding it is the
         same M-05 silent failure the reason exists to prevent — the rule stops
         checking and the only trace is a module-log entry the person typing the
         value never sees. Survey respondents still get nothing: the reasons name
         other instruments and fields they must not learn about, and they could
         not act on a design problem anyway. Never blocks either way. */
      if(V.deferred){
        if(V.deferredWhy && !QRID_IS_SURVEY){
          /* Wording matters and was wrong once already. A rule deferred for an
             UNRESOLVED reference is NOT re-checked after the save: the audit
             emits an "unconfigurable" note and returns, and an unreadable read
             aborts the audit outright. Promising a later check would be the same
             overstatement as calling the deferred path "enforcement". Say what is
             true: this rule is not checking anything, anywhere, until the study
             team fixes the configuration. */
          QRID_renderDeferralNotice(msg, input, V.deferredWhy, "c", V.checkedOnSave === true);
          setGuard(false); QRID_setModeState(input, "c", null);
          return;
        }
        inert(); return;
      }
      var val = QRID_WHEN.readRef(fieldName, null);
      /* Empty field is inert. Blankness MUST use the same charlist the two
         evaluators trim with before comparing (QRID_whenTrim / Logic::compare),
         not JS String.trim: String.trim also strips Unicode spaces such as
         U+00A0, so a host value of " " went inert in the browser while the
         server compared it untrimmed and logged a violation (M-04). */
      if(val === null || QRID_whenTrim(val) === "" || QRID_isMissingCode(val)){ inert(); return; }
      var ok = true;
      try { ok = V.assertGate.active(); } catch(e){ ok = true; }
      if(V.assertGate.unresolved && V.assertGate.unresolved()){
        inert();
        if(!QRID_IS_SURVEY) QRID_renderDeferralNotice(msg, input, [QRID_DYNAMIC_DEFERRAL], "c", true);
        return;
      }          /* fail open: a gate bug never traps a save */
      styleMsg(msg, ok);
      QRID_setModeState(input, "c", ok ? "ok" : "bad");
      setGuard(!ok, V.blockSave);
      QRID_setModeState(input, "c", ok ? "ok" : "bad");
      var base = V.message ? QRID_ruleHtml(V, "message")
            : (QRID_IS_SURVEY ? "This entry is not valid together with the other answers."
                              : "This value fails its validation rule for this field.");
      /* Text in a number field fails a comparison such as [dose]<=100, and the
         rule's own message ("above the maximum") then names the wrong cause
         (LIVE-5). */
      if(!ok && Object.prototype.hasOwnProperty.call(QRID_NUMBER_MARKS, fieldName)
         && QRID_rangeNumber(val, QRID_NUMBER_MARKS[fieldName] === "comma") === null){
        base = "This value is not a number.";
      }
      /* Survey respondents get no field names or technical detail, as elsewhere. */
      if(!ok && V.snapshot && !QRID_IS_SURVEY){
        base += QRID_snapshotNote("compared against", V.snapshot);
      }
      msg.innerHTML = ok ? "&#10003; OK." : "&#10007; " + base;
    }
    var debounced = QRID_debounced(function(){ check(); });
    if(input.addEventListener){
      input.addEventListener("input", debounced);
      input.addEventListener("change", function(){ if(debounced.cancel) debounced.cancel(); check(); });
      input.addEventListener("blur", function(){ if(debounced.cancel) debounced.cancel(); check(); });
    }
    /* re-check when ANY referenced field (of an applicability gate or an assert)
       changes — this covers the validated field itself and every other ref */
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(function(){ check(); });
      if(VS.all[gi].assertGate) VS.all[gi].assertGate.onChange(function(){ check(); });
    }
    check();
    return true;
  }
  /* per-field registry (namespace .validators — testing / power users) */
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "constraint", mode: { constraint: true, configError: configError },
      test: function(){ var a = QRID_activeVariants(VS); if(a.length !== 1 || QRID_isMissingCode(QRID_WHEN.readRef(f, null))) return null; return a[0].assertGate.active(); } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- window validator (@UVWINDOW) -----------------------------------------
   A date must fall inside a window around another date ("from": a field,
   "today", "now" or a written date) or inside a calendar period ("period"),
   and/or not after today ("notFuture") or before it ("notPast"). The verdict
   is QRID_windowVerdict, the twin of
   TemporalLogic::windowVerdict (tests/window_fixture.json drives both), and
   UniversalValidator::findingsWindow is the server side of this factory.
   The "from" date arrives FOLDED (UniversalValidator::foldRuleConditions):
   ["ref", field, null] when it is on this page and read as typed, or
   ["lit", Y-M-D] when it is another form's saved value this user may read —
   a snapshot, so the rule never blocks. Anything else arrives deferred.
   "Today" is the SERVER's (config.clock, advanced by QRID_clockNow), so a
   computer whose clock is a day ahead cannot accept tomorrow's date. A date
   and time may run up to QRID_clockLenient's margin past the server's "now",
   so the Now button on a computer whose clock is a little fast still passes.
   A value that is not yet a whole date (being typed, or 31-02) shows no
   verdict: REDCap's own date check speaks to that.
   The parts judged against today (a "from" of today or now, notPast) judge a
   new or changed value only (config.windowSaved holds the saved values): a
   saved value is judged against the day it was saved, after saving
   (UniversalValidator::findingsWindow), so opening an old record never flags
   it. notFuture still flags an unchanged value after today, as it was after
   every earlier day too, but a pass of an unchanged value shows no green OK:
   the value may have been in the future on the day it was saved, which the
   audit judges (WIN-2). tests/window_dom_js.cjs locks this factory. */
function QRIDWindowInit(QRID_CONFIG){
  function styleMsg(el, ok){
    var c = ok ? "#bcd9bd;background:#eef7ef;color:#2e7d32"
               : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = QRID_okShown(!!ok) + ";margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " + c;
  }
  function bound(v){ return (typeof v === "number" && isFinite(v) && Math.floor(v) === v) ? v : null; }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    var lo = bound(cfg.windowLo), hi = bound(cfg.windowHi);
    /* A calendar period (week, month, quarter, year) holding the "from" date,
       moved by offLo..offHi periods. */
    var period = null;
    if(cfg.windowPeriod != null){
      if(["week", "month", "quarter", "year"].indexOf(cfg.windowPeriod) >= 0) period = cfg.windowPeriod;
      else if(!configError) configError = '"period" must be week, month, quarter or year.';
    }
    var offLo = cfg.windowOffLo == null ? 0 : bound(cfg.windowOffLo);
    var offHi = cfg.windowOffHi == null ? 0 : bound(cfg.windowOffHi);
    if(!configError && (offLo === null || offHi === null || offLo > offHi)){
      configError = '"offset" must be a whole number of periods, or [first, last].';
    }
    var hasWindow = lo !== null || hi !== null || period !== null;
    var notFuture = cfg.windowNotFuture === true, notPast = cfg.windowNotPast === true;
    /* "from" as "today", "now" or a written date (windowAnchor), not a field. */
    var anchorKw = (typeof cfg.windowAnchor === "string" && cfg.windowAnchor !== "") ? cfg.windowAnchor : null;
    var anchorType = anchorKw === null ? null : QRID_keywordAnchorType(anchorKw);
    if(!configError && anchorKw !== null && anchorType === null) configError = '@UVWINDOW cannot read its "from" date.';
    var clockAnchor = anchorKw === "today" || anchorKw === "now";
    /* A deferred stub (the page could not be given this rule) carries no bounds
       or date type: it reports its deferral, not a configuration error. */
    if(!configError && !cfg.deferred && !hasWindow && !notFuture && !notPast){
      configError = '@UVWINDOW has nothing to check — set a "from" date with a "window" or a "period", "notFuture": true or "notPast": true.';
    }
    if(!configError && !cfg.deferred && (cfg.dateType !== "date" && cfg.dateType !== "datetime" && cfg.dateType !== "datetime_seconds")){
      configError = "@UVWINDOW needs a date field — this field's date type is unknown.";
    }
    /* The anchor. A rule the server built always carries windowFromOp unless it
       is deferred or counts from today, now or a written date (["anchor", it]);
       the plain-text fallback serves hand-written configs and the test
       harnesses, and reads only a plain [field] of this page. */
    var fromOp = null;
    if(!configError && hasWindow){
      var op = cfg.windowFromOp;
      if(anchorKw !== null) fromOp = ["anchor", anchorKw];
      /* "withheld": the server sent nothing of a "from" date this viewer may not read. */
      else if(op && op.length && (op[0] === "ref" || op[0] === "lit" || op[0] === "withheld")) fromOp = op;
      else if(typeof cfg.windowFrom === "string" && cfg.windowFrom !== ""){
        var p = QRID_whenParse(cfg.windowFrom + "=''");
        if(p.ok && p.ast[0] === "cmp" && p.ast[2][0] === "ref" && p.ast[2][2] === null) fromOp = ["ref", p.ast[2][1], null];
      }
      if(!fromOp && !cfg.deferred) configError = '@UVWINDOW cannot read its "from" date.';
    }
    var DEFERRED = !configError && !!cfg.deferred;
    /* A "from" date read when the page was built can go stale. QRID_buildVariants
       turns blockSave off for it, and for a deferred rule, so neither blocks. */
    var SNAPSHOT = (!configError && cfg.snapshotFields && cfg.snapshotFields.length) ? cfg.snapshotFields : null;
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);   /* applicability */
    /* A "from" field on this page re-checks the window when it changes. */
    var FROM_WATCH = (fromOp && fromOp[0] === "ref") ? QRID_WHEN.gateFor(null, ["cmp", "=", fromOp, ["lit", ""]]) : null;
    return { configError: configError, gate: GATE, fromWatch: FROM_WATCH, blockSave: BLOCK,
             /* "future" and "past" never depend on the "from" date, so a snapshot
                or withheld anchor (which turns blockSave off) does not soften
                them. A condition read when the page was built (snapshotGate)
                does: whether the rule applies may have changed since. */
             futureBlock: cfg.snapshotGate === true ? "off" : BLOCK,
             snapshotGate: cfg.snapshotGate === true,
             notFutureOff: (cfg.windowNotFutureOff && cfg.windowNotFutureOff.length) ? cfg.windowNotFutureOff : null,
             windowWithheld: !!(fromOp && fromOp[0] === "withheld"),
             /* why a withheld "from" date was withheld when it was not for rights:
                it could not be resolved (the server's windowFromOpWhy) */
             withheldWhy: (cfg.windowFromOpWhy && cfg.windowFromOpWhy.length) ? cfg.windowFromOpWhy : null,
             deferred: DEFERRED, snapshot: SNAPSHOT,
             deferredWhy: (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             spec: { lo: lo, hi: hi, unit: (typeof cfg.windowUnit === "string" && cfg.windowUnit !== "") ? cfg.windowUnit : "days",
                     period: period, offLo: offLo, offHi: offHi, weekStart: cfg.windowWeekStart === "sunday" ? "sunday" : "monday",
                     notFuture: notFuture, notPast: notPast, type: cfg.dateType,
                     fromType: anchorKw !== null ? anchorType : (cfg.fromType == null ? null : cfg.fromType) },
             fromOp: fromOp,
             anchorKw: anchorKw, clockAnchor: clockAnchor,
             /* the parts judged against today: a "from" of today or now, notPast, notFuture */
             todayRelative: clockAnchor || notPast || notFuture,
             fromFormat: (fromOp && fromOp[0] === "ref") ? (cfg.fromFormat || "ymd") : "ymd",
             fromName: anchorKw === null ? ((typeof cfg.windowFrom === "string") ? cfg.windowFrom : "")
                     : clockAnchor ? anchorKw : QRID_temporalFormat(anchorKw, anchorType, cfg.dateFormat || "ymd"),
             dateFormat: cfg.dateFormat || "ymd",
             mode: { window: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  /* The block for a date judged against the clock alone (notFuture, notPast). */
  var FUTURE_BLOCK = "off";
  for(var fbi = 0; fbi < VS.all.length; fbi++){
    var fv = VS.all[fbi];
    if(!fv.configError && !fv.deferred && (fv.spec.notFuture || fv.spec.notPast) && fv.futureBlock !== "off"){ FUTURE_BLOCK = fv.futureBlock; break; }
  }
  var ANY_BLOCK = VS.firstBlock !== "off" || FUTURE_BLOCK !== "off";

  /* Whether the field's value is new or changed since the page was built.
     config.windowSaved holds the saved value of each field a today-relative
     part judges; only a new or changed value is judged in full against today,
     as a saved one was judged against the day it was saved, after saving.
     Without windowSaved (a record not saved yet, a hand-written config) every
     value is new. null: the server could not read the field's saved value, so
     the page cannot tell (WIN-5). Such a field counted as unchanged, and then
     nothing typed into it was judged against today, a hard block included,
     with no word to anyone. verdictOf judges it as new and marks the answer
     (savedUnknown); check() then shows a finding without blocking the save,
     and says why. */
  function isNewValue(V, fieldName, val){
    var saved = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.windowSaved;
    if(!saved || typeof saved !== "object" || !Object.prototype.hasOwnProperty.call(saved, fieldName)) return true;
    var s = saved[fieldName];
    if(typeof s !== "string") return null;
    var cur = typeof val === "string" ? QRID_whenTrim(val) : "";
    var a = QRID_temporalDate(cur, V.spec.type, V.dateFormat), b = QRID_temporalDate(QRID_whenTrim(s), V.spec.type, "ymd");
    if(a && b) return a.value !== b.value;
    return cur !== QRID_whenTrim(s);
  }
  /* One variant's verdict for the field's current value. A "from" that names the
     field itself (the extended path folds [baseline_arm_1][visit_date] to a live
     ref on the baseline visit) is not an anchor: no window applies there. A
     "from" of "now" is the span QRID_clockLenient gives, so the window's early
     end counts from pastNow and its late end from futureNow. A period counted
     from "now" takes the plain now: a period is whole calendar days, and a
     margin would let it reach into the period before or after. r.skipped marks
     a value whose today-relative parts were left out (an unchanged value):
     notPast and a window counted from today or now are dropped, notFuture is
     kept (a value after today was after its save day too), and a pass shows
     no green OK. r.savedUnknown marks a value the page cannot tell is new
     (isNewValue, WIN-5): it is judged in full. r.clockUnsure marks one the
     page's two clocks give different verdicts for (QRID_clockNow, WIN-2): the
     verdict is then the one with no part judged against the clock. */
  function withoutClockParts(V, spec, notFuture){
    var out = {};
    for(var k in spec) if(Object.prototype.hasOwnProperty.call(spec, k)) out[k] = spec[k];
    out.notPast = false;
    if(!notFuture) out.notFuture = false;
    if(V.clockAnchor){ out.lo = null; out.hi = null; out.period = null; }
    return out;
  }
  /* The verdict of spec for val against one clock (null: none is needed). */
  function verdictBy(V, fieldName, val, spec, clock){
    var op = V.fromOp, anchor = null, anchorHi;
    var windowed = spec.lo !== null || spec.hi !== null || spec.period !== null;
    var judge = (clock && V.spec.type !== "date")
      ? QRID_clockLenient(clock, QRID_deviceClockError(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.clock)) : clock;
    if(op && op[0] === "ref") anchor = op[1] === fieldName ? "" : QRID_WHEN.readRef(op[1], null);
    else if(op && op[0] === "lit") anchor = String(op[1]);
    /* A "from" date marked with a Missing Data Code was not entered. */
    if(typeof anchor === "string" && QRID_isMissingCode(anchor)) anchor = "";
    anchorHi = anchor;
    if(op && op[0] === "anchor" && windowed){
      if(op[1] === "today"){ anchor = judge ? judge.today : false; anchorHi = anchor; }
      else if(op[1] === "now" && spec.period !== null){ anchor = judge ? judge.now : false; anchorHi = anchor; }
      else if(op[1] === "now"){
        anchor = judge ? (judge.pastNow != null ? judge.pastNow : judge.now) : false;
        anchorHi = judge ? (judge.futureNow != null ? judge.futureNow : judge.now) : false;
      }
      else { anchor = op[1]; anchorHi = anchor; }
    }
    var r = QRID_windowVerdictSpread(spec, val, V.dateFormat, anchor, anchorHi, V.fromFormat, judge);
    r.clock = clock;
    r.anchor = anchor;
    return r;
  }
  function verdictOf(V, fieldName){
    var val = QRID_WHEN.readRef(fieldName, null);
    var spec = V.spec, isNew = V.todayRelative ? isNewValue(V, fieldName, val) : true;
    if(isNew === false) spec = withoutClockParts(V, V.spec, true);
    var needsClock = spec.notFuture || spec.notPast
      || (V.clockAnchor && (spec.lo !== null || spec.hi !== null || spec.period !== null));
    var clock = needsClock ? QRID_clockNow(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.clock) : null;
    var r = verdictBy(V, fieldName, val, spec, clock), unsure = false;
    if(clock && clock.alt && verdictBy(V, fieldName, val, spec, clock.alt).verdict !== r.verdict){
      r = verdictBy(V, fieldName, val, withoutClockParts(V, spec, false), null);
      unsure = true;
    }
    r.skipped = isNew === false;
    r.savedUnknown = isNew === null;
    r.clockUnsure = unsure;
    return r;
  }
  /* A period by name: "last month", "the month of [visit_date]". */
  function periodLabel(V){
    return QRID_windowPeriodLabel(V.spec.period, V.spec.offLo, V.spec.offHi, V.fromName, V.clockAnchor);
  }
  /* The default wording names the allowed dates the way the field shows them.
     Survey respondents are not told which field the window counts from; a
     window counted from today, now or a written date names it. */
  function describe(V, r){
    var t = V.spec.type, f = V.dateFormat;
    if(r.verdict === "future"){
      if(t !== "date") return "This date and time is in the future.";
      return "This date is after today" + (r.clock ? " (" + QRID_escapeHtml(QRID_temporalFormat(r.clock.today, "date", f)) + ")" : "") + ".";
    }
    if(r.verdict === "past"){
      if(t !== "date") return "This date and time is in the past.";
      return "This date is before today" + (r.clock ? " (" + QRID_escapeHtml(QRID_temporalFormat(r.clock.today, "date", f)) + ")" : "") + ".";
    }
    var named = V.anchorKw !== null || !QRID_IS_SURVEY;
    if(V.spec.period !== null && r.earliest !== null && r.latest !== null){
      /* a period is whole days: its dates are shown without a time */
      var pe = QRID_escapeHtml(QRID_temporalFormat(r.earliest.slice(0, 10), "date", f));
      var pl = QRID_escapeHtml(QRID_temporalFormat(r.latest.slice(0, 10), "date", f));
      return named ? "This date must be in " + QRID_escapeHtml(periodLabel(V)) + ": " + pe + " to " + pl + "."
                   : "This date must be between " + pe + " and " + pl + ".";
    }
    var e = r.earliest !== null ? QRID_escapeHtml(QRID_temporalFormat(r.earliest, t, f)) : null;
    var l = r.latest !== null ? QRID_escapeHtml(QRID_temporalFormat(r.latest, t, f)) : null;
    var text = (e && l) ? "This date must be between " + e + " and " + l + "."
             : e ? "This date must be on or after " + e + "."
             : l ? "This date must be on or before " + l + "."
             : "This date is outside its allowed window.";
    if(named && V.fromName && V.spec.period === null){
      text += ' <span style="opacity:.8">(' + QRID_escapeHtml(QRID_windowSpanLabel(V.spec.lo, V.spec.hi, V.spec.unit, V.fromName)) + ")</span>";
    }
    return text;
  }

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-w")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-w", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "w");
    /* Own guard item (see QRIDConstraintInit). __qridRecheck re-judges at save
       time, so a page left open past midnight is checked against the day it
       is saved on, not the day the value was typed. */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} },
                __qridRecheck: function(){ check(); } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock !== "off" ? VS.firstBlock : FUTURE_BLOCK, "window");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    function inert(){ msg.style.display = "none"; setGuard(false); QRID_setModeState(input, "w", null); }
    /* The window part was not sent to this page. Staff are told it is checked
       on save; a survey respondent is told nothing. */
    function withheld(V, r){
      if(QRID_IS_SURVEY){ inert(); return; }
      if(V.withheldWhy){
        /* The "from" date cannot be resolved: the window part is checked
           nowhere, but a date after today is still judged, and a date before
           today too when the value is new (an unchanged one skips notPast). */
        var np = V.spec.notPast && !r.skipped;
        msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
          "font-size:13px;font-family:inherit;border:1px solid #d9c48a;background:#fdf8e6;color:#7a5c00";
        msg.innerHTML = "&#9888; The window counted from " + QRID_escapeHtml(V.fromName || "another date") +
          " is not checked on this page — " + QRID_escapeHtml(V.withheldWhy.join(" ")) +
          (V.spec.notFuture && np ? " A date other than today is still flagged."
           : V.spec.notFuture ? " A date after today is still flagged."
           : np ? " A date before today is still flagged." : "");
        setGuard(false); QRID_setModeState(input, "w", null);
        return;
      }
      /* Nothing the person at the field can act on: the date is one their
         rights do not let this page read. A plain grey line, no warning box,
         and no line at all in quiet mode (QRID_QUIET_OK). The project can let
         the page read the date (setting shared-reference-fields). */
      if(QRID_QUIET_OK){ inert(); return; }
      msg.style.cssText = "display:block;margin:2px 0;padding:0;font-size:12px;font-family:inherit;" +
        "border:0;background:none;color:#6b7280";
      msg.innerHTML = "The window counted from " + QRID_escapeHtml(V.fromName || "another date") +
        " is not checked on this page (that date is on a form you cannot open)." +
        " A date outside the window is logged after the save.";
      setGuard(false); QRID_setModeState(input, "w", null);
    }
    function check(){
      var act = QRID_activeVariants(VS);
      if(!act.length){
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "w")){ setGuard(false); QRID_setModeState(input, "w", null); return; }
        inert(); return;
      }
      if(act.length > 1){ QRID_renderConflict(msg, input, act, "w"); setGuard(false); return; }
      var V = act[0];
      if(V.deferred){
        if(V.deferredWhy && !QRID_IS_SURVEY){
          QRID_renderDeferralNotice(msg, input, V.deferredWhy, "w", V.checkedOnSave === true);
          setGuard(false); QRID_setModeState(input, "w", null);
          return;
        }
        inert(); return;
      }
      if(QRID_isMissingCode(QRID_WHEN.readRef(fieldName, null))){ inert(); return; }
      var r;
      try { r = verdictOf(V, fieldName); } catch(e){ inert(); return; }   /* fail open: a bug never traps a save */
      /* judged against the clock alone: never depends on the "from" date */
      var clockHit = r.verdict === "future" || r.verdict === "past";
      var windowHit = r.verdict === "window-early" || r.verdict === "window-late";
      if(r.clockUnsure && !windowHit){
        /* This computer's two clocks disagree about how long the page has
           been open, and the verdict depends on which is right (WIN-2).
           Nothing judged against today is shown or blocks; a window counted
           from a field that the value breaks is still shown, below. */
        if(QRID_IS_SURVEY){ inert(); return; }
        msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
          "font-size:13px;font-family:inherit;border:1px solid #d9c48a;background:#fdf8e6;color:#7a5c00";
        msg.innerHTML = "&#9888; This date is not checked against today on this page: this computer's clock" +
          " changed, or the computer slept, while the page was open. It is checked after the save." +
          " Reload the page to check it here.";
        setGuard(false); QRID_setModeState(input, "w", null);
        return;
      }
      /* The saved value could not be read (WIN-5), and this finding holds
         for a new value only: notPast, or a window counted from today or
         now. It is shown, and does not block. A date after today is one
         whether the value is new or not. */
      var unsureNew = r.savedUnknown && (r.verdict === "past" || (windowHit && V.clockAnchor));
      if(r.verdict === "unknown" && !QRID_IS_SURVEY && V.fromOp && V.fromOp[0] === "lit"
         && typeof r.anchor === "string" && QRID_whenTrim(r.anchor) !== ""
         && QRID_temporalDate(QRID_whenTrim(String(QRID_WHEN.readRef(fieldName, null))), V.spec.type, V.dateFormat)){
        /* The value reads, but the saved "from" date does not (it came in some
           way that skipped REDCap's own check): staff are told. */
        msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
          "font-size:13px;font-family:inherit;border:1px solid #d9c48a;background:#fdf8e6;color:#7a5c00";
        msg.innerHTML = "&#9888; The window counted from " + QRID_escapeHtml(V.fromName || "another date") +
          " is not checked: its saved value is not a date this rule can read.";
        setGuard(false); QRID_setModeState(input, "w", null);
        return;
      }
      if(r.verdict === "unknown" || (r.verdict === "inert" && !V.windowWithheld)){ inert(); return; }
      if(!clockHit && V.windowWithheld){
        /* inert here can only mean "nothing else to check": the value is typed */
        if(QRID_whenTrim(String(QRID_WHEN.readRef(fieldName, null))) === ""){ inert(); return; }
        withheld(V, r); return;
      }
      if(r.verdict !== "ok" && !clockHit && r.verdict !== "window-early" && r.verdict !== "window-late"){ inert(); return; }
      var ok = r.verdict === "ok";
      /* An unchanged value had its today-relative parts left out: a green OK
         would claim a check that did not run, so a pass shows nothing. The
         same for a value that may be the saved one (savedUnknown), and for
         one whose clock parts were left out (clockUnsure). */
      if(ok && (r.skipped || r.savedUnknown || r.clockUnsure)){ inert(); return; }
      styleMsg(msg, ok);
      QRID_setModeState(input, "w", ok ? "ok" : "bad");
      setGuard(!ok && !unsureNew, clockHit ? V.futureBlock : V.blockSave);
      var base = V.message ? QRID_ruleHtml(V, "message") : describe(V, r);
      if(unsureNew && !QRID_IS_SURVEY){
        base += ' <span style="opacity:.8">(The saved value of this field could not be read, so the page cannot tell' +
          " whether this date is new. This check does not block saving; it is re-checked after the save.)</span>";
      }
      /* Why a verdict that rests on a value read when the page was opened does
         not block: named by what read it, the "from" date or the condition
         that decides whether the rule applies (snapshotGate). */
      if(!ok && V.snapshot && !QRID_IS_SURVEY && (!clockHit || V.snapshotGate)){
        base += QRID_snapshotNote(V.snapshotGate ? "based on" : "counted from", V.snapshot);
      }
      var note = (V.notFutureOff && !QRID_IS_SURVEY)
        ? ' <span style="opacity:.8">(' + QRID_escapeHtml(V.notFutureOff.join(" ")) + " Only the window is checked.)</span>" : "";
      msg.innerHTML = (ok ? "&#10003; OK." : "&#10007; " + base) + note;
    }
    var debounced = QRID_debounced(function(){ check(); });
    if(input.addEventListener){
      input.addEventListener("input", debounced);
      input.addEventListener("change", function(){ if(debounced.cancel) debounced.cancel(); check(); });
      input.addEventListener("blur", function(){ if(debounced.cancel) debounced.cancel(); check(); });
    }
    /* A jQuery-only change (REDCap's date picker, its Today and Now buttons, a
       script) reaches the when-registry, not these native listeners. */
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(function(){ check(); });
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(function(){ check(); });
      if(VS.all[gi].fromWatch) VS.all[gi].fromWatch.onChange(function(){ check(); });
    }
    check();
    return true;
  }
  (QRID_CONFIG.fields || []).forEach(function(f){
    /* The active variant's verdict on the value now, or null when no single
       variant applies, it is deferred, or the value is a missing data code. */
    function judged(){
      var a = QRID_activeVariants(VS);
      if(a.length !== 1 || a[0].deferred) return null;
      if(QRID_isMissingCode(QRID_WHEN.readRef(f, null))) return null;
      var r = verdictOf(a[0], f);
      var v = r.verdict, windowHit = v === "window-early" || v === "window-late";
      return { verdict: v, skipped: !!r.skipped, withheld: !!a[0].windowWithheld,
               /* a part was left out, or the finding holds for a new value only (WIN-2, WIN-5) */
               unsure: (!!r.clockUnsure && !windowHit) || (!!r.savedUnknown && (v === "ok" || v === "past" || (windowHit && a[0].clockAnchor))) };
    }
    QRID_registerValidator(f, { type: "window", mode: { window: true, configError: configError },
      /* What the page decided, for tests/window_glue_dom_js.cjs, which holds
         it against the server's verdict on the same value (WIN-9). */
      verdict: function(){ return judged(); },
      test: function(){
        var r = judged();
        if(!r) return null;
        var v = r.verdict;
        if(v === "ok" && (r.withheld || r.skipped)) return null;   /* a part was never checked */
        if(r.unsure) return null;   /* judged in part, or a finding that holds for a new value only */
        return v === "ok" ? true : (v === "future" || v === "past" || v === "window-early" || v === "window-late") ? false : null;
      } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- @UVRANGE "show": the growth chart and the page table -----------------
   Page only: nothing here is saved, and nothing here changes a verdict. The
   server sends the reference curves (UniversalValidator::attachGrowthCurves,
   built by GrowthCurve::build) and the rows of a table of reference values;
   the browser computes only this visit's point, with the functions the
   verdict uses, and moves only the marker when the value changes. Every
   element is made with createElement(NS) and filled with textContent, never
   innerHTML, and styled with SVG presentation attributes or the style object,
   never a style attribute, so a strict style-src policy keeps it working.
   tests/growth_chart_dom_js.cjs locks it. */
var QRID_SVG_NS = "http://www.w3.org/2000/svg";
/* The chart's geometry, in the SVG's own units. plotWidth, plotHeight,
   maxZoom and yFloor are the twins of GrowthCurve PLOT_WIDTH, PLOT_HEIGHT,
   MAX_ZOOM and Y_FLOOR, which bound the error of the curves the server
   simplifies (tests/growth_curve_php.php compares them). width and
   plotWidth are the widest: a chart fits the field's cell, from minWidth to
   width units wide, drawn one unit to a pixel so its text keeps its size;
   the error bound is vertical and does not depend on the width. */
var QRID_CHART = { width: 640, minWidth: 320, height: 380, left: 56, right: 72, top: 20, plotWidth: 512, plotHeight: 312,
                   maxZoom: 8, yFloor: 0.1 };
/* Run after QRID_relabelTexts swaps the marked texts: a text made of several
   labels and numbers (a chart's description) is written again. */
var UV_relabelHooks = [];
/* A tick step for range spread over about count steps: 1, 2 or 5 times a
   power of ten. The ratio is compared with a margin, so a range that is a
   whole number of steps (0.3 over 6) is not pushed to the next step by the
   error of a division. */
function QRID_chartStep(range, count){
  if(!(range > 0) || !isFinite(range)) return 1;
  var raw = range / count, mag = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10 + 1e-9)), f = raw / mag;
  return (f <= 1 + 1e-9 ? 1 : f <= 2 + 1e-9 ? 2 : f <= 5 + 1e-9 ? 5 : 10) * mag;
}
/* The ticks from lo to hi at step: whole multiples of step, as { v, text },
   with the decimals the step has and decimal mark comma. */
function QRID_chartTicks(lo, hi, step, comma){
  var places = Math.max(0, -Math.floor(Math.log(step) / Math.LN10 + 1e-9));
  var out = [], i0 = Math.ceil(lo / step - 1e-9), i1 = Math.floor(hi / step + 1e-9);
  for(var i = i0; i <= i1 && out.length < 60; i++){
    var t = (i * step).toFixed(places);
    if(/^-[0.]+$/.test(t)) t = t.slice(1);
    out.push({ v: i * step, text: QRID_growthMarkText(t, comma) });
  }
  return out;
}
/* Days in each unit an age axis may count in. */
var QRID_CHART_DAYS = { days: 1, weeks: 7, months: QRID_GROWTH_DAYS_PER_MONTH, years: QRID_GROWTH_DAYS_PER_MONTH * 12 };
/* How the x axis counts: a tick at t stands for axis value t * div, in the
   unit name ("months"; null for a length or height, counted in its own
   unit, word). An age counts in the reference's "chartUnit" when it names
   one, else in months while the window is under two years wide and in years
   above. Twin of GrowthReference::CHART_UNITS. */
function QRID_chartXUnit(ref, lo, hi){
  if(ref.axis !== "age") return { div: 1, word: ref.axisUnit, name: null };
  var perDay = ref.axisUnit === "days" ? 1 : 1 / QRID_GROWTH_DAYS_PER_MONTH;
  var name = (typeof ref.chartUnit === "string" && Object.prototype.hasOwnProperty.call(QRID_CHART_DAYS, ref.chartUnit))
    ? ref.chartUnit : ((hi - lo) / perDay / QRID_GROWTH_DAYS_PER_MONTH < 24 ? "months" : "years");
  return { div: QRID_CHART_DAYS[name] * perDay, word: name, name: name };
}
/* The axis value the reference reads for x: the row at or nearest x for a
   "floor" or "round" lookup (where its curves are exact), x itself for
   "linear". This visit's point is drawn there, on the step the check reads,
   and a correction for how the child was measured is the one of that age.
   Twin of QRID_growthLms's choice of row, and of GrowthReference::readAt. */
function QRID_growthReadX(ref, x){
  var s = ref.scale, k = x * s, f = Math.floor(k);
  if(ref.lookup === "round") return (k - f >= 0.5 ? f + 1 : f) / s;
  if(ref.lookup === "floor") return f / s;
  return x;
}
/* A reference's whole span, [lo, hi]: its "valid" range, a "below" counting
   as the end. Twin of GrowthCurve::span for "auto". */
function QRID_growthSpan(ref){
  var v = ref.valid;
  return [parseFloat(v.min), parseFloat(v.max !== undefined ? v.max : v.below)];
}
/* The window an "auto" chart shows for a point at x: from the start of the
   span to a quarter past the point, never narrower than 1/maxZoom of the
   span nor past its end; the whole span without a point. */
function QRID_chartWindow(span, x){
  var lo = span[0], hi = span[1];
  if(x === null || x === undefined || !isFinite(x)) return [lo, hi];
  return [lo, Math.min(hi, lo + Math.max((hi - lo) / QRID_CHART.maxZoom, (x - lo) * 1.25))];
}
/* One curve (GrowthCurve::build segments: [key, units, key, units, ...]) as
   polylines of [x, y] inside [lo, hi], cut at the window's edges. */
function QRID_chartClip(segs, xScale, d, lo, hi){
  var out = [], p = Math.pow(10, d);
  for(var s = 0; s < (segs ? segs.length : 0); s++){
    var a = segs[s], pts = [], x0 = null, y0 = null;
    for(var i = 0; i + 1 < a.length; i += 2){
      var x1 = a[i] / xScale, y1 = a[i + 1] / p;
      if(a.length === 2){ if(x1 >= lo && x1 <= hi) pts.push([x1, y1]); break; }
      /* a segment with some length inside the window; one that only touches
         an edge adds nothing the next or the last one does not */
      if(x0 !== null && x1 > lo && x0 < hi){
        if(!pts.length) pts.push(x0 < lo ? [lo, y0 + (y1 - y0) * (lo - x0) / (x1 - x0)] : [x0, y0]);
        pts.push(x1 > hi ? [hi, y0 + (y1 - y0) * (hi - x0) / (x1 - x0)] : [x1, y1]);
      }
      x0 = x1; y0 = y1;
    }
    if(pts.length) out.push(pts);
  }
  return out;
}
/* The y axis for polylines: their lowest and highest value, at least yFloor
   of the highest apart (GrowthCurve::minRange counts on this), widened to
   whole ticks. { lo, hi, step }, or null without a point. */
function QRID_chartYRange(polys){
  var lo = Infinity, hi = -Infinity;
  for(var a = 0; a < polys.length; a++) for(var b = 0; b < polys[a].length; b++){
    for(var c = 0; c < polys[a][b].length; c++){
      var y = polys[a][b][c][1];
      if(y < lo) lo = y;
      if(y > hi) hi = y;
    }
  }
  if(!(hi >= lo)) return null;
  var floor = QRID_CHART.yFloor * Math.abs(hi);
  if(hi - lo < floor){ var mid = (hi + lo) / 2; lo = mid - floor / 2; hi = mid + floor / 2; }
  if(!(hi > lo)){ lo -= 0.5; hi += 0.5; }
  var step = QRID_chartStep(hi - lo, 6);
  return { lo: Math.floor(lo / step + 1e-9) * step, hi: Math.ceil(hi / step - 1e-9) * step, step: step };
}
/* A rule's "show" as the server parsed it (AnnotationRules::parseShow), or
   null when it is missing or not that shape: { chart: { lines: { kind,
   values }, bands, y, span, open, labels } | null, table: { rows, step, span,
   columns, open, labels } | null }. */
function QRID_showOf(s){
  if(!s || typeof s !== "object" || s.length !== undefined) return null;
  function texts(a){ if(!a || a.length === undefined) return false; for(var i = 0; i < a.length; i++) if(typeof a[i] !== "string") return false; return true; }
  function labels(l){ return !l || typeof l !== "object" || l.length !== undefined ? {} : l; }
  function span(v){ return (v && v.length === 2 && texts(v)) ? v : null; }
  var out = { chart: null, table: null };
  var c = s.chart;
  if(c && typeof c === "object" && c.lines && typeof c.lines === "object" && QRID_growthLineOf(c.lines.kind) !== null
      && texts(c.lines.values) && c.lines.values.length > 0 && (c.y === "value" || c.y === "z")){
    out.chart = { lines: { kind: c.lines.kind, values: c.lines.values.slice() }, bands: c.bands === true, y: c.y,
                  span: span(c.span), open: typeof c.open === "boolean" ? c.open : null, labels: labels(c.labels) };
  }
  var t = s.table;
  if(t && typeof t === "object" && (t.rows === "history" || t.rows === "curve") && texts(t.columns) && t.columns.length > 0){
    out.table = { rows: t.rows, step: typeof t.step === "string" ? t.step : null, span: span(t.span), columns: t.columns.slice(),
                  open: typeof t.open === "boolean" ? t.open : null, labels: labels(t.labels) };
  }
  return (out.chart || out.table) ? out : null;
}
/* A drawing coordinate as text, to a tenth of a unit. */
function QRID_chartNum(v){ var t = (Math.round(v * 10) / 10).toFixed(1); return t === "-0.0" ? "0.0" : t; }
function QRID_svgEl(tag, attrs, parent){
  var e = document.createElementNS(QRID_SVG_NS, tag);
  for(var k in attrs) if(Object.prototype.hasOwnProperty.call(attrs, k)) e.setAttribute(k, String(attrs[k]));
  if(parent) parent.appendChild(e);
  return e;
}
function QRID_emptyEl(el){ while(el.firstChild) el.removeChild(el.firstChild); }
/* An HTML element under parent, styled through the style object (never a
   style attribute). */
function QRID_htmlEl(tag, css, parent){
  var e = document.createElement(tag);
  if(e.style) for(var k in css) if(Object.prototype.hasOwnProperty.call(css, k)) e.style[k] = css[k];
  if(parent) parent.appendChild(e);
  return e;
}
/* The colour of a curve by its z-score: the median green, +-2 SD red, +-3 SD
   and beyond black, the rest grey (the WHO charts' convention). */
function QRID_chartStroke(z){
  var a = Math.abs(z);
  return a < 0.005 ? "#2e7d32" : (a >= 2.995 ? "#212121" : (a >= 1.995 ? "#c62828" : "#607d8b"));
}
/* The catalog output whose "line" name is kind ("z" -> "valueAtZ"). */
function QRID_growthLineOf(kind){
  for(var id in QRID_GROWTH_OUTPUTS){
    if(Object.prototype.hasOwnProperty.call(QRID_GROWTH_OUTPUTS, id) && QRID_GROWTH_OUTPUTS[id].line === kind) return id;
  }
  return null;
}
function QRID_capital(t){ t = String(t || ""); return t.charAt(0).toUpperCase() + t.slice(1); }
/* A label of a chart or a table: the rule's own (show.<part>.labels.<name>,
   a textKeys path, so possibly with other languages under V.i18n) in the
   page's language, else def. With el, the element gets the text, and a text
   with other languages is marked for QRID_relabelTexts. */
function QRID_showLabel(V, part, name, def, el){
  var labels = (V.show[part] && V.show[part].labels) || {};
  var own = typeof labels[name] === "string" && labels[name] !== "";
  var text = own ? labels[name] : def, key = "show." + part + ".labels." + name;
  var map = (own && V.i18n && typeof V.i18n[key] === "object") ? V.i18n[key] : null;
  var shown = map ? QRID_pickText(text, map) : text;
  if(el){
    if(map){ el.setAttribute("data-uv-text", String(QRID_textId(V, key, text, map))); QRID_watchLang(); }
    el.textContent = shown;
  }
  return shown;
}
/* Whether the rule gives one of part's labels in other languages. */
function QRID_showTranslated(V, part){
  if(!V.i18n) return false;
  for(var k in V.i18n){
    if(Object.prototype.hasOwnProperty.call(V.i18n, k) && k.indexOf("show." + part + ".labels.") === 0) return true;
  }
  return false;
}
/* The unit the measured field holds: "unit" (beside "measureScale"), else
   the reference's own when there is no scale, else none. */
function QRID_growthFieldUnit(V){
  return V.returnUnit !== null ? V.returnUnit : (V.scale === null ? (V.growth.ref.unit || "") : "");
}
/* The header of a page table column: the catalog's label, its slots filled
   from the reference ({param}, {measure}, {axis}), a value in the field's
   unit followed by it. */
function QRID_growthColumnLabel(V, of){
  var ref = V.growth.ref, unit = QRID_growthFieldUnit(V), spec = of.spec, t = spec.label;
  var measure = QRID_capital(ref.measure) + (unit ? " (" + unit + ")" : "");
  var hasMeasure = t.indexOf("{measure}") >= 0;
  t = t.replace("{param}", of.param === null ? "" : QRID_growthMarkText(of.param, V.spec.decimalComma))
       .replace("{measure}", measure).replace("{axis}", QRID_capital(ref.axis) + " (" + ref.axisUnit + ")");
  if(spec.unit === "measure" && !hasMeasure && unit) t += " (" + unit + ")";
  return QRID_capital(t);
}
/* This visit as a chart and a table see it, for variant V, the inputs'
   point (growthPoint) and the typed value: { state, why, sex, x, yRef (in
   the reference's unit, for the z-score), y (in the field's unit, for the
   chart), z, pct, typed, measure (QRID_growthMeasure's state) }, each null
   when there is none; null when an input is not on this page. yRef and y
   carry the point's correction for how the child was measured, so the
   point sits at its z-score among the curves; typed stays as typed. */
function QRID_growthChartPoint(V, point, typed){
  if(!point || point.state === "withheld") return null;
  var ref = V.growth.ref, out = { state: point.state, why: point.why || null, sex: point.sex || null,
    x: point.state === "ok" ? point.x : null, yRef: null, y: null, z: null, pct: null, typed: typed, measure: null };
  var m = QRID_growthMeasure(typed, V.spec.decimalComma, V.scale);
  out.measure = m.state;
  if(m.state === "ok"){
    var add = (point.state === "ok" && point.yAdd) ? point.yAdd : 0;
    out.yRef = m.y + add;
    out.y = parseFloat(QRID_rangeNumber(typed, V.spec.decimalComma)) + (add && V.scale !== null ? add / parseFloat(V.scale) : add);
  }
  if(out.sex && out.x !== null && out.yRef !== null){
    var z = QRID_growthZScore(ref, out.sex, out.x, out.yRef);
    if(z.state === "ok") out.z = z.z;
    out.pct = QRID_growthPercentile(ref, out.sex, out.x, out.yRef, V.percentileDecimals);
  }
  return out;
}
/* Why a chart or a table has nothing to draw for the sex of point pt (no
   sex, or a code that is neither), in a sentence; null when it has a sex. */
function QRID_growthNoSex(pt, what){
  if(pt && pt.sex) return null;
  if(!pt || !pt.why || pt.why === "the sex is blank") return "The " + what + " show once the sex is entered.";
  return "No " + what + " to show: " + pt.why + ".";
}
/* A growth chart for variant V (its "show" "chart"): a <details> holding a
   heading (the title, the source and the sex, the legend) and an SVG with
   role="img", a <title> and a <desc> that says what it shows and where this
   visit lies. width() gives the room the field's cell has (0 when unknown):
   the chart is that wide, within QRID_CHART's minWidth and width. Returns
   { el, update(point) }: update draws the curves again only when the sex or
   the window changes, else moves the marker. */
function QRID_growthChart(V, uid, width){
  var C = QRID_CHART, ref = V.growth.ref, show = V.show.chart, comma = V.spec.decimalComma;
  var all = (QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.growthCurves) || null;
  var set = (all && typeof V.curveKey === "string" && Object.prototype.hasOwnProperty.call(all, V.curveKey)) ? all[V.curveKey] : null;
  var isZ = show.y === "z", lineOf = QRID_growthLineOf(show.lines.kind);
  var zs = [];
  for(var li = 0; li < show.lines.values.length; li++) zs.push(QRID_growthLineZ(lineOf, show.lines.values[li]));
  var span = (set && set.span) ? [set.span[0], set.span[1]]
    : (show.span ? [parseFloat(show.span[0]), parseFloat(show.span[1])] : QRID_growthSpan(ref));
  var band = show.bands ? [V.spec.softLo !== undefined ? parseFloat(V.spec.softLo) : null,
                           V.spec.softHi !== undefined ? parseFloat(V.spec.softHi) : null] : null;
  var unit = QRID_growthFieldUnit(V);

  var details = document.createElement("details");
  details.open = show.open !== null && show.open !== undefined ? show.open === true : !QRID_IS_SURVEY;
  var summary = document.createElement("summary");
  QRID_showLabel(V, "chart", "summary", "Growth chart", summary);
  details.appendChild(summary);
  /* the heading is HTML, so a long title wraps instead of running into the
     legend; the SVG's own <title> and <desc> carry it for a screen reader */
  /* on the drawing's own white: the colours below cannot be read on a dark survey theme (RANGE-9) */
  var head = QRID_htmlEl("div", { margin: "4px 0 0 0", padding: "2px 4px", background: "#ffffff", fontFamily: "sans-serif", lineHeight: "1.3" }, details);
  head.setAttribute("aria-hidden", "true");
  var heading = QRID_htmlEl("div", { fontSize: "14px", fontWeight: "bold", color: "#212121" }, head);
  QRID_showLabel(V, "chart", "title", ref.title, heading);
  var sub = QRID_htmlEl("div", { fontSize: "12px", color: "#616161" }, head);
  var legend = QRID_htmlEl("div", { fontSize: "12px", color: "#212121" }, head);
  var legPoint = QRID_htmlEl("span", { marginRight: "12px", whiteSpace: "nowrap" }, legend);
  QRID_htmlEl("span", { color: "#1565c0", marginRight: "4px" }, legPoint).textContent = "●";
  QRID_showLabel(V, "chart", "point", "This visit", QRID_htmlEl("span", {}, legPoint));
  var legBand = QRID_htmlEl("span", { whiteSpace: "nowrap" }, legend);
  legBand.hidden = true;
  QRID_htmlEl("span", { color: "#81c784", marginRight: "4px" }, legBand).textContent = "■";
  QRID_showLabel(V, "chart", "band", "Usual range", QRID_htmlEl("span", {}, legBand));
  var svg = QRID_svgEl("svg", { role: "img", width: "100%", "aria-labelledby": uid + "-title", "aria-describedby": uid + "-desc",
    "font-family": "sans-serif", "font-size": "11" }, details);
  var tEl = QRID_svgEl("title", { id: uid + "-title" }, svg), dEl = QRID_svgEl("desc", { id: uid + "-desc" }, svg);
  var bg = QRID_svgEl("rect", { x: 0, y: 0, height: C.height, fill: "#ffffff" }, svg);
  var clip = QRID_svgEl("clipPath", { id: uid + "-clip" }, QRID_svgEl("defs", {}, svg));
  var clipRect = QRID_svgEl("rect", { x: C.left, y: C.top, height: C.plotHeight }, clip);
  var gGrid = QRID_svgEl("g", { stroke: "#e0e0e0", "stroke-width": "1" }, svg);
  var gTicks = QRID_svgEl("g", { fill: "#424242" }, svg);
  var gPlot = QRID_svgEl("g", { "clip-path": "url(#" + uid + "-clip)" }, svg);
  var gBand = QRID_svgEl("g", {}, gPlot), gCurves = QRID_svgEl("g", { fill: "none" }, gPlot);
  var frame = QRID_svgEl("rect", { x: C.left, y: C.top, height: C.plotHeight, fill: "none", stroke: "#9e9e9e" }, svg);
  var gLines = QRID_svgEl("g", { fill: "#424242", "font-size": "10" }, svg);
  var xTitle = QRID_svgEl("text", { y: C.height - 8, "text-anchor": "middle", fill: "#424242" }, svg);
  var yTitle = QRID_svgEl("text", { x: 14, y: C.top + C.plotHeight / 2, "text-anchor": "middle", fill: "#424242",
    transform: "rotate(-90 14 " + (C.top + C.plotHeight / 2) + ")" }, svg);
  QRID_showLabel(V, "chart", "y", isZ ? "z-score" : QRID_capital(ref.measure) + (unit ? " (" + unit + ")" : ""), yTitle);
  var linesHead = QRID_svgEl("text", { y: C.top - 6, "font-size": "10", fill: "#616161" }, svg);
  QRID_showLabel(V, "chart", "lines", show.lines.kind === "percentiles" ? "Percentiles" : "z-scores", linesHead);
  var empty = QRID_svgEl("text", { y: C.top + C.plotHeight / 2, "text-anchor": "middle", fill: "#757575", visibility: "hidden" }, svg);
  var marker = QRID_svgEl("circle", { r: 4, fill: "#1565c0", stroke: "#ffffff", "stroke-width": "1.5", visibility: "hidden" }, svg);
  var mTitle = QRID_svgEl("title", {}, marker);
  var arrow = QRID_svgEl("polygon", { fill: "#1565c0", visibility: "hidden" }, svg);
  var aTitle = QRID_svgEl("title", {}, arrow);

  /* G: the geometry this chart is drawn with, its width fitted to the cell */
  var G = null;
  /* the width the cell gives the chart now, from minWidth to width; the
     last one when the cell cannot tell */
  function fitWidth(){
    var w = 0;
    try { w = Math.floor(width ? width() : 0) || 0; } catch(e){ w = 0; }
    return w > 0 ? Math.max(C.minWidth, Math.min(C.width, w)) : (G ? G.width : C.width);
  }
  function layout(){
    var W = fitWidth();
    if(G && G.width === W) return;
    G = { width: W, plotWidth: W - C.left - C.right };
    svg.setAttribute("viewBox", "0 0 " + W + " " + C.height);
    if(svg.style) svg.style.maxWidth = W + "px";
    bg.setAttribute("width", String(W));
    clipRect.setAttribute("width", String(G.plotWidth));
    frame.setAttribute("width", String(G.plotWidth));
    xTitle.setAttribute("x", QRID_chartNum(C.left + G.plotWidth / 2));
    linesHead.setAttribute("x", QRID_chartNum(C.left + G.plotWidth + 4));
    empty.setAttribute("x", QRID_chartNum(C.left + G.plotWidth / 2));
  }
  var drawn = { sex: undefined, win: null, y: null, xu: null, width: null };
  var fitted = false, last = null;
  function px(x){ return C.left + (x - drawn.win[0]) / (drawn.win[1] - drawn.win[0]) * G.plotWidth; }
  function py(y){ return C.top + C.plotHeight - (y - drawn.y.lo) / (drawn.y.hi - drawn.y.lo) * C.plotHeight; }
  /* the words of the x axis's unit and of a sex, in the page's language
     where the rule gives them */
  function unitWord(xu){ return xu.name ? QRID_showLabel(V, "chart", xu.name, xu.word) : xu.word; }
  function sexWord(sex){ return QRID_showLabel(V, "chart", sex, sex); }
  /* the curves of one sex in the window: { lines: [{ z, text, polys }],
     band: [lo polys, hi polys], extent: [polys, ...] }. extent is the
     reference at z -2 and 2 (GrowthCurve::EXTENT_Z), sent when the lines do
     not reach it: read for the y axis, never drawn. */
  function curvesFor(sex, win){
    var out = { lines: [], band: [null, null], extent: [] };
    if(isZ){
      for(var i = 0; i < zs.length; i++){
        if(zs[i] !== null) out.lines.push({ z: zs[i], text: show.lines.values[i], polys: [[[win[0], zs[i]], [win[1], zs[i]]]] });
      }
      if(band) for(var b = 0; b < 2; b++) if(band[b] !== null) out.band[b] = [[[win[0], band[b]], [win[1], band[b]]]];
      return out;
    }
    var s = (set && sex) ? set[sex] : null;
    if(!s) return null;
    for(var j = 0; j < zs.length; j++){
      out.lines.push({ z: zs[j], text: show.lines.values[j], polys: QRID_chartClip(s.lines[j], set.xScale, s.d, win[0], win[1]) });
    }
    if(set.band) for(var k = 0; k < 2; k++){
      if(set.band[k] !== null && set.band[k] !== undefined) out.band[k] = QRID_chartClip(s.lines[set.band[k]], set.xScale, s.d, win[0], win[1]);
    }
    if(s.extent) for(var e = 0; e < s.extent.length; e++){
      if(s.extent[e]) out.extent.push(QRID_chartClip(s.extent[e], set.xScale, s.d, win[0], win[1]));
    }
    return out;
  }
  function draw(sex, win, pt){
    layout();
    QRID_emptyEl(gGrid); QRID_emptyEl(gTicks); QRID_emptyEl(gBand); QRID_emptyEl(gCurves); QRID_emptyEl(gLines);
    legBand.hidden = true;
    drawn.sex = sex; drawn.win = win; drawn.width = G.width;
    drawn.xu = QRID_chartXUnit(ref, win[0], win[1]);
    xText();
    var cv = (isZ || sex) ? curvesFor(sex, win) : null;
    var polys = [];
    if(cv){
      for(var i = 0; i < cv.lines.length; i++) polys.push(cv.lines[i].polys);
      for(var b = 0; b < 2; b++) if(cv.band[b]) polys.push(cv.band[b]);
      /* a z-score axis shows at least -3 to 3, so most points fall inside;
         an axis of measurements at least the reference at z -2 to 2 */
      if(isZ) polys.push([[[win[0], -3], [win[1], 3]]]);
      for(var ex = 0; ex < cv.extent.length; ex++) polys.push(cv.extent[ex]);
    }
    drawn.y = QRID_chartYRange(polys);
    if(drawn.y && isZ){ drawn.y = { lo: drawn.y.lo - drawn.y.step, hi: drawn.y.hi + drawn.y.step, step: drawn.y.step }; }
    if(!drawn.y){
      empty.textContent = (isZ || sex) ? "No reference curves to show here." : QRID_growthNoSex(pt, "curves");
      empty.setAttribute("visibility", "visible");
      drawn.y = null;
      return;
    }
    empty.setAttribute("visibility", "hidden");
    var xt = QRID_chartTicks(win[0] / drawn.xu.div, win[1] / drawn.xu.div,
      QRID_chartStep((win[1] - win[0]) / drawn.xu.div, Math.max(4, Math.round(8 * G.plotWidth / C.plotWidth))), comma);
    for(var t = 0; t < xt.length; t++){
      var X = QRID_chartNum(px(xt[t].v * drawn.xu.div));
      QRID_svgEl("line", { x1: X, x2: X, y1: C.top, y2: C.top + C.plotHeight }, gGrid);
      QRID_svgEl("text", { x: X, y: C.top + C.plotHeight + 14, "text-anchor": "middle" }, gTicks).textContent = xt[t].text;
    }
    var yt = QRID_chartTicks(drawn.y.lo, drawn.y.hi, drawn.y.step, comma);
    for(var u = 0; u < yt.length; u++){
      var Y = QRID_chartNum(py(yt[u].v));
      QRID_svgEl("line", { x1: C.left, x2: C.left + G.plotWidth, y1: Y, y2: Y }, gGrid);
      QRID_svgEl("text", { x: C.left - 4, y: QRID_chartNum(py(yt[u].v) + 3.5), "text-anchor": "end" }, gTicks).textContent = yt[u].text;
    }
    if((cv.band[0] || cv.band[1]) && bandPath(cv.band)) legBand.hidden = false;
    /* a curve that reaches the window's end is named at the right edge; a
       table may end one row before its "below", so the last row counts */
    var reach = drawn.win[1] - (isZ || !set ? 0 : 1 / set.xScale) - 1e-9;
    var ends = [];
    for(var c = 0; c < cv.lines.length; c++){
      var L = cv.lines[c], d = pathOf(L.polys);
      if(d) QRID_svgEl("path", { d: d, stroke: QRID_chartStroke(L.z), "stroke-width": Math.abs(L.z) < 0.005 ? "1.6" : "1" }, gCurves);
      var lp = L.polys.length ? L.polys[L.polys.length - 1] : null;
      var end = lp ? lp[lp.length - 1] : null;
      if(end && end[0] >= reach) ends.push({ y: py(end[1]), text: QRID_growthMarkText(L.text, comma) });
    }
    /* the names kept 11 units apart inside the plot's height: pushed down
       from the top, then back up from the bottom */
    var gap = 11, top = C.top + 4, bottom = C.top + C.plotHeight - 4;
    ends.sort(function(a, b){ return a.y - b.y; });
    for(var e = 0; e < ends.length; e++){
      ends[e].y = Math.max(ends[e].y, e ? ends[e - 1].y + gap : top);
    }
    for(var e2 = ends.length - 1; e2 >= 0; e2--){
      ends[e2].y = Math.min(ends[e2].y, e2 < ends.length - 1 ? ends[e2 + 1].y - gap : bottom);
    }
    for(var f = 0; f < ends.length; f++){
      QRID_svgEl("text", { x: QRID_chartNum(C.left + G.plotWidth + 4), y: QRID_chartNum(ends[f].y + 3.5) }, gLines).textContent = ends[f].text;
    }
  }
  function pathOf(polys){
    var d = "";
    for(var p = 0; p < polys.length; p++){
      for(var q = 0; q < polys[p].length; q++) d += (q ? "L" : "M") + QRID_chartNum(px(polys[p][q][0])) + " " + QRID_chartNum(py(polys[p][q][1]));
    }
    return d;
  }
  /* the soft range shaded: between the two band curves, or from one to the
     plot's edge when the rule has a limit on one side only. False when
     nothing is shaded (a band curve with a gap, or none in the window). */
  function bandPath(bp){
    var lo = bp[0] && bp[0].length === 1 ? bp[0][0] : null, hi = bp[1] && bp[1].length === 1 ? bp[1][0] : null;
    if((bp[0] && !lo) || (bp[1] && !hi) || (!lo && !hi)) return false;   /* a curve with a gap: no band */
    var w = drawn.win;
    if(!lo) lo = [[w[0], drawn.y.lo], [w[1], drawn.y.lo]];
    if(!hi) hi = [[w[0], drawn.y.hi], [w[1], drawn.y.hi]];
    var d = "";
    for(var i = 0; i < lo.length; i++) d += (i ? "L" : "M") + QRID_chartNum(px(lo[i][0])) + " " + QRID_chartNum(py(lo[i][1]));
    for(var j = hi.length - 1; j >= 0; j--) d += "L" + QRID_chartNum(px(hi[j][0])) + " " + QRID_chartNum(py(hi[j][1]));
    QRID_svgEl("path", { d: d + "Z", fill: "#c8e6c9", "fill-opacity": "0.7", stroke: "none" }, gBand);
    return true;
  }
  /* the x axis's title: the rule's "x" with "{unit}" filled in, or the axis
     and its unit */
  function xText(){
    if(!drawn.xu) return;
    xTitle.textContent = QRID_showLabel(V, "chart", "x", QRID_capital(ref.axis) + " ({unit})").split("{unit}").join(unitWord(drawn.xu));
  }
  function subText(sex){
    sub.textContent = (V.chartSource ? V.chartSource : "") + (sex ? (V.chartSource ? " · " : "") + sexWord(sex) : "");
  }
  /* the words for this visit, in the page's language where the rule gives them */
  function pointText(pt){
    var name = QRID_showLabel(V, "chart", "point", "This visit");
    if(!pt || pt.x === null || pt.y === null) return null;
    var xu = drawn.xu || QRID_chartXUnit(ref, span[0], span[1]);
    var xs = QRID_growthMarkText(QRID_growthAxisText(pt.x / xu.div) || "", comma);
    return name + ": " + QRID_whenTrim(String(pt.typed)) + (unit ? " " + unit : "") + " at " + xs + " " + unitWord(xu)
      + (pt.z !== null ? ", z-score " + QRID_growthMarkText(pt.z, comma) : "")
      + (pt.pct !== null ? ", percentile " + QRID_growthMarkText(pt.pct, comma) : "");
  }
  /* why this visit has no point, in a sentence */
  function noPoint(pt){
    if(!pt) return "No measurement to show yet.";
    if(pt.x === null){
      if(pt.state === "typing") return "This visit is placed once its dates are complete.";
      return pt.why ? "This visit is not placed: " + pt.why + "." : "This visit is not placed yet.";
    }
    if(pt.measure === "not-a-number") return "The measurement is not a number.";
    if(pt.measure === "not-positive") return "The measurement is not above 0.";
    return "No measurement to show yet.";
  }
  function describe(pt, outside){
    var head = QRID_showLabel(V, "chart", "title", ref.title);
    tEl.textContent = head;
    var vals = [];
    for(var i = 0; i < show.lines.values.length; i++) vals.push(QRID_growthMarkText(show.lines.values[i], comma));
    var p = pointText(pt);
    dEl.textContent = head + "." + (sub.textContent ? " " + sub.textContent + "." : "") + " "
      + QRID_showLabel(V, "chart", "lines", show.lines.kind === "percentiles" ? "Percentiles" : "z-scores") + ": " + vals.join(", ") + "."
      + " " + (p ? p + "." : noPoint(pt))
      + (outside ? " This visit lies outside the chart; an arrow at its edge points to it." : "");
    mTitle.textContent = p || "";
    aTitle.textContent = p ? p + " (outside the chart)" : "";
  }
  function place(pt){
    marker.setAttribute("visibility", "hidden");
    arrow.setAttribute("visibility", "hidden");
    if(!pt || pt.x === null || !drawn.y) return false;
    var v = isZ ? (pt.z === null ? null : parseFloat(pt.z)) : pt.y;
    if(v === null || !isFinite(v)) return false;
    /* on a chart of measurements the point sits on the row the check reads */
    var X = px(isZ ? pt.x : QRID_growthReadX(ref, pt.x)), Y = py(v);
    var L = C.left, R = C.left + G.plotWidth, T = C.top, B = C.top + C.plotHeight;
    if(X >= L && X <= R && Y >= T && Y <= B){
      marker.setAttribute("cx", QRID_chartNum(X));
      marker.setAttribute("cy", QRID_chartNum(Y));
      marker.setAttribute("visibility", "visible");
      return false;
    }
    /* outside: an arrow at the nearest edge, pointing out */
    var cx = Math.max(L + 7, Math.min(R - 7, X)), cy = Math.max(T + 7, Math.min(B - 7, Y)), pts;
    if(X < L) pts = [[L, cy], [L + 9, cy - 5], [L + 9, cy + 5]];
    else if(X > R) pts = [[R, cy], [R - 9, cy - 5], [R - 9, cy + 5]];
    else if(Y < T) pts = [[cx, T], [cx - 5, T + 9], [cx + 5, T + 9]];
    else pts = [[cx, B], [cx - 5, B - 9], [cx + 5, B - 9]];
    var s = "";
    for(var i = 0; i < pts.length; i++) s += (i ? " " : "") + QRID_chartNum(pts[i][0]) + "," + QRID_chartNum(pts[i][1]);
    arrow.setAttribute("points", s);
    arrow.setAttribute("visibility", "visible");
    return true;
  }
  function update(pt){
    last = pt;
    var sex = pt ? pt.sex : null, win = drawn.win;
    if(show.span) win = span;
    else if(pt && pt.x !== null){
      /* refit when the point leaves the window, or would fit one less than
         half as wide (a corrected age): not at every small change */
      var fit = QRID_chartWindow(span, pt.x);
      if(!fitted || win === null || pt.x < win[0] || pt.x > win[1] || (fit[1] - fit[0]) * 2 < win[1] - win[0]){ win = fit; fitted = true; }
    }
    else if(win === null) win = QRID_chartWindow(span, null);
    subText(sex);
    /* drawn again for another sex or window, or when the cell's width
       changed since (a resized window), so the chart fits it again */
    if(sex !== drawn.sex || drawn.win === null || win[0] !== drawn.win[0] || win[1] !== drawn.win[1]
        || fitWidth() !== drawn.width) draw(sex, win, pt);
    else if(!drawn.y && !isZ && !sex) empty.textContent = QRID_growthNoSex(pt, "curves");
    describe(pt, place(pt));
  }
  if(QRID_showTranslated(V, "chart")){
    UV_relabelHooks.push(function(){
      if(!drawn.win) return;
      xText(); subText(drawn.sex);
      describe(last, arrow.getAttribute("visibility") === "visible");
    });
  }
  return { el: details, update: update };
}
/* A page table for variant V (its "show" "table"): this visit's row
   ("rows":"history"), or the reference values the server sent for the
   child's sex ("rows":"curve", config.growthCurveTables). Returns
   { el, update(point) }. */
function QRID_growthTable(V){
  var show = V.show.table, ref = V.growth.ref, comma = V.spec.decimalComma, curve = show.rows === "curve";
  var allRows = (QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.growthCurveTables) || null;
  var sent = (allRows && typeof V.tableKey === "string" && Object.prototype.hasOwnProperty.call(allRows, V.tableKey)) ? allRows[V.tableKey] : null;
  /* each column keeps its place in the rows the server sent, so a column
     this page cannot read leaves the others under their own headers */
  var cols = [];
  for(var c = 0; c < show.columns.length; c++){
    var of = QRID_growthOutputOf(show.columns[c], "column");
    if(of) cols.push({ key: show.columns[c], of: of, at: c });
  }
  var details = document.createElement("details");
  details.open = show.open !== null && show.open !== undefined ? show.open === true : !QRID_IS_SURVEY;
  QRID_showLabel(V, "table", "summary", curve ? "Reference values" : "This visit", details.appendChild(document.createElement("summary")));
  /* A wide table scrolls in its own box, so a phone does not scroll the whole
     form sideways (RANGE-8). Width 0 with a minimum of 100 % keeps the table
     from widening the cell the box is in. */
  var table = QRID_htmlEl("table", { borderCollapse: "collapse", fontSize: "13px", margin: "4px 0" },
    QRID_htmlEl("div", { width: "0", minWidth: "100%", overflowX: "auto" }, details));
  /* over the rows: Bootstrap (REDCap 17) puts every caption under its table */
  QRID_showLabel(V, "table", "caption", ref.title, QRID_htmlEl("caption", { captionSide: "top" }, table));
  var hr = table.appendChild(document.createElement("thead")).appendChild(document.createElement("tr"));
  for(var h = 0; h < cols.length; h++){
    var th = QRID_htmlEl("th", { padding: "2px 8px", borderBottom: "1px solid #9e9e9e", textAlign: "right" }, hr);
    th.setAttribute("scope", "col");
    QRID_showLabel(V, "table", cols[h].key, QRID_growthColumnLabel(V, cols[h].of), th);
  }
  var body = table.appendChild(document.createElement("tbody"));
  var shownSex;
  function row(cells){
    var tr = body.appendChild(document.createElement("tr"));
    for(var i = 0; i < cells.length; i++){
      var td = QRID_htmlEl("td", { padding: "2px 8px", textAlign: "right" }, tr);
      /* a note in place of the rows spans them all */
      if(cells.length === 1 && cols.length > 1) td.setAttribute("colspan", String(cols.length));
      td.textContent = cells[i];
    }
  }
  /* a number in the field's decimal mark; "range" was written in it already */
  function mark(col, t){ return (t === null || t === undefined) ? "" : (col.of.spec.written === "number" && col.of.of !== "value" ? QRID_growthMarkText(t, comma) : t); }
  function visit(pt){
    var out = [], o = null, sex = pt ? pt.sex : null, x = pt ? pt.x : null;
    if(sex && x !== null){
      var lim = V.returnLimits === "hard" ? { lo: V.spec.hardLo, hi: V.spec.hardHi } : { lo: V.spec.softLo, hi: V.spec.softHi };
      o = QRID_growthOutputs(ref, sex, x, pt.yRef, { lo: lim.lo === undefined ? null : lim.lo, hi: lim.hi === undefined ? null : lim.hi },
        V.decimals, comma, V.scale, V.returnUnit);
    }
    for(var i = 0; i < cols.length; i++){
      var of = cols[i].of, t = null;
      if(o !== null && Object.prototype.hasOwnProperty.call(o, of.of)) t = o[of.of];
      else if(o !== null){
        var places = of.spec.places === "z" ? 2 : (of.spec.places === "percentileDecimals" ? V.percentileDecimals : V.decimals);
        t = QRID_growthOutput(ref, sex, x, pt.yRef, of.of, of.param, places, V.scale, pt.yRef === null ? null : pt.typed);
      }
      out.push(mark(cols[i], t));
    }
    return out;
  }
  function update(pt){
    var sex = pt ? pt.sex : null;
    if(curve){
      var note = QRID_growthNoSex(pt, "values");
      var key = sex || note;
      if(key === shownSex) return;
      shownSex = key;
      QRID_emptyEl(body);
      var rows = (sent && sex && sent[sex]) || null;
      if(!rows){ row([sex ? "No reference values to show here." : note]); return; }
      for(var r = 0; r < rows.length; r++){
        var cells = [];
        for(var k = 0; k < cols.length; k++) cells.push(mark(cols[k], rows[r][cols[k].at]));
        row(cells);
      }
      return;
    }
    QRID_emptyEl(body);
    row(visit(pt));
  }
  return { el: details, update: update };
}
/* ---- range validator (@UVRANGE) --------------------------------------------
   Two tiers of plausibility limits for a number. Outside "soft" the value is
   unusual: an amber note, and with softBlock "confirm" the save asks first.
   Outside "hard", or not a number, it is implausible: a red note, and the save
   is held (hardBlock "hard") or asks (hardBlock "confirm"). A value inside the
   soft range says nothing: a green OK on every number would be noise. A calc
   (rangeComputed) and a read-only input never hold the save, nobody typed them.
   The verdict is QRID_rangeVerdict, the twin of Logic::rangeVerdict
   (tests/range_fixture.json); UniversalValidator::findingsRange is the server
   twin. The note appears when the field is left, not while a number is being
   typed: "1" on the way to "12" is not a finding. */
function QRIDRangeInit(QRID_CONFIG){
  var NUM = /^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/;
  function styleMsg(el, kind){   /* "warn" | "bad" */
    var c = (kind === "warn") ? "#d9c48a;background:#fdf8e6;color:#7a5c00"
                              : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " + c;
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var SOFT = cfg.rangeSoftBlock || "confirm", HARD = cfg.rangeHardBlock || "hard";
    if(!configError && SOFT !== "off" && SOFT !== "confirm"){
      configError = 'softBlock must be "off" or "confirm" — got "' + SOFT + '".';
    }
    if(!configError && HARD !== "confirm" && HARD !== "hard"){
      configError = 'hardBlock must be "confirm" or "hard" — got "' + HARD + '".';
    }
    var spec = { decimalComma: cfg.decimalComma === true };
    var keys = { softLo: "rangeSoftLo", softHi: "rangeSoftHi", hardLo: "rangeHardLo", hardHi: "rangeHardHi" };
    var any = false;
    for(var k in keys){
      if(!Object.prototype.hasOwnProperty.call(keys, k)) continue;
      var b = cfg[keys[k]];
      if(b === undefined || b === null || b === "") continue;
      if(typeof b !== "string" || !NUM.test(b)){
        if(!configError) configError = "@UVRANGE limit " + k + " is not a number.";
        continue;
      }
      spec[k] = b; any = true;
    }
    /* Values the rule writes to other fields of the form ("return"): value name
       -> field name, which the server checked against the data dictionary
       (UniversalValidator::returnTargetsProblem). A shape that is not
       understood is a configuration error here, never a guess. A key names an
       output of the catalog (QRID_growthOutputOf); a rule whose values are
       none of them made from a limit judges none, so it needs none. */
    var returns = null, retOf = {}, retLimits = "soft", retDecimals = 1,
        retPctDecimals = QRID_GROWTH_DEFAULT_PERCENTILE_DECIMALS, retComma = {};
    if(cfg.rangeReturn !== undefined && cfg.rangeReturn !== null){
      var rr = cfg.rangeReturn, rkeys = (typeof rr === "object" && !rr.length) ? Object.keys(rr) : [];
      returns = {};
      for(var ri = 0; ri < rkeys.length; ri++){
        var rv = rkeys[ri], rt = rr[rv], rof = QRID_growthOutputOf(rv);
        if(rof === null || typeof rt !== "string" || rt === ""){
          if(!configError) configError = '@UVRANGE "return" is not understood.';
          continue;
        }
        returns[rv] = rt;
        retOf[rv] = rof;
      }
      if(!rkeys.length && !configError) configError = '@UVRANGE "return" names no field.';
      if(typeof cfg.rangeReference !== "string" || cfg.rangeReference === ""){
        if(!configError) configError = '@UVRANGE "return" needs a growth "reference".';
      }
      if(cfg.rangeReturnComma && typeof cfg.rangeReturnComma === "object"){
        for(var rc in cfg.rangeReturnComma){
          if(Object.prototype.hasOwnProperty.call(cfg.rangeReturnComma, rc)) retComma[rc] = cfg.rangeReturnComma[rc] === true;
        }
      }
    }
    /* How the values a rule returns or its page table shows are made: the
       limits they come from, and their decimals. */
    if(cfg.rangePercentileDecimals !== undefined){
      if(typeof cfg.rangePercentileDecimals !== "number" || cfg.rangePercentileDecimals % 1 !== 0
          || cfg.rangePercentileDecimals < 0 || cfg.rangePercentileDecimals > QRID_GROWTH_MAX_PERCENTILE_DECIMALS){
        if(!configError) configError = '@UVRANGE "percentileDecimals" must be a whole number from 0 to '
          + QRID_GROWTH_MAX_PERCENTILE_DECIMALS + '.';
      } else retPctDecimals = cfg.rangePercentileDecimals;
    }
    if(cfg.rangeReturnLimits !== undefined && cfg.rangeReturnLimits !== "soft" && cfg.rangeReturnLimits !== "hard"){
      if(!configError) configError = '@UVRANGE "returnLimits" must be "soft" or "hard".';
    } else if(cfg.rangeReturnLimits === "hard") retLimits = "hard";
    if(cfg.rangeDecimals !== undefined){
      if(typeof cfg.rangeDecimals !== "number" || cfg.rangeDecimals % 1 !== 0 || cfg.rangeDecimals < 0
          || cfg.rangeDecimals > QRID_GROWTH_MAX_DECIMALS){
        if(!configError) configError = '@UVRANGE "decimals" must be a whole number from 0 to ' + QRID_GROWTH_MAX_DECIMALS + '.';
      } else retDecimals = cfg.rangeDecimals;
    }
    var onlyZ = returns !== null && Object.keys(retOf).length > 0;
    for(var rok in retOf){
      if(Object.prototype.hasOwnProperty.call(retOf, rok) && retOf[rok].spec.needs.indexOf("limit-") === 0) onlyZ = false;
    }
    /* A growth rule that only shows (a chart, a page table) and returns
       nothing made from a limit judges nothing either, as the server takes it
       (AnnotationRules: $limitFree). A column made from a limit the server
       refuses on its own. */
    var showOnly = typeof cfg.rangeReference === "string" && cfg.rangeReference !== ""
      && cfg.rangeShow !== null && typeof cfg.rangeShow === "object" && Object.keys(cfg.rangeShow).length > 0
      && (returns === null || onlyZ);
    /* A deferred stub (the page could not be given this rule) carries no limits:
       it reports its deferral, not a configuration error. */
    if(!configError && !cfg.deferred && !any && !onlyZ && !showOnly) configError = "@UVRANGE has no limits to check.";
    /* growth only: "plausible" in the reference's unit, and "measureScale" */
    var opt = function(key){
      var v = cfg[key];
      if(v === undefined || v === null || v === "") return null;
      if(typeof v !== "string" || !NUM.test(v)){ if(!configError) configError = "@UVRANGE " + key + " is not a number."; return null; }
      return v;
    };
    var plausibleLo = opt("rangePlausibleLo"), plausibleHi = opt("rangePlausibleHi"), scale = opt("rangeMeasureScale");
    /* A growth reference: the limits are z-scores, read with the page's copy of
       the table (config.growth) and the inputs the server folded into ops. */
    var growth = null, ROWS_LOST = null;
    if(typeof cfg.rangeReference === "string" && cfg.rangeReference !== ""){
      var tables = (QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.growth) || null;
      var gref = (tables && Object.prototype.hasOwnProperty.call(tables, cfg.rangeReference)) ? tables[cfg.rangeReference] : null;
      /* its rows were sent as a file that did not load (QRID_GROWTH_ROWS_LOST):
         checked when the record is saved, like a table the page could not carry */
      if(!gref && QRID_GROWTH_ROWS_LOST[cfg.rangeReference] === true && !configError && !cfg.deferred){
        ROWS_LOST = 'the rows of the growth reference "' + cfg.rangeReference
          + '" did not load on this page, so this check runs when the record is saved.';
      }
      var ops = {}, withheld = false, okOp = function(op){ return op && op.length && (op[0] === "ref" || op[0] === "lit" || op[0] === "withheld"); };
      for(var gi = 0; gi < QRID_GROWTH_INPUTS.length; gi++){
        var op = cfg["range" + QRID_GROWTH_INPUTS[gi] + "Op"];
        if(okOp(op)) ops[QRID_GROWTH_INPUTS[gi]] = op;
        if(okOp(op) && op[0] === "withheld") withheld = true;
      }
      if(!configError && !cfg.deferred && ROWS_LOST === null){
        /* A withheld input means no z-score on this page, so the server sends
           no table for it (UniversalValidator::attachGrowthTables); nor for a
           rule or branch whose condition it settled false (growthIdle), which
           can never apply here. */
        if(!gref && !withheld && cfg.growthIdle !== true) configError = '@UVRANGE growth reference "' + cfg.rangeReference + '" was not sent to this page.';
        else if(!ops.Sex || !(ops.AgeDob && ops.AgeAt || ops.AgeDays || ops.AgeMonths || ops.By)){
          configError = "@UVRANGE cannot read the inputs of its growth reference.";
        }
      }
      /* sex codes: letter case ignored unless caseSensitive (twin: GrowthReference::sexOf) */
      growth = { ref: gref, ops: ops, male: String(cfg.rangeMale), female: String(cfg.rangeFemale),
                 lying: cfg.rangeLying === undefined ? null : String(cfg.rangeLying),
                 standing: cfg.rangeStanding === undefined ? null : String(cfg.rangeStanding),
                 fold: cfg.caseSensitive !== true,
                 dobType: cfg.rangeDobType || "date", dobFormat: cfg.rangeDobFormat || "ymd",
                 atType: cfg.rangeAtType || "date", atFormat: cfg.rangeAtFormat || "ymd",
                 comma: cfg.rangeAxisComma === true };
    }
    var DEFERRED = !configError && (!!cfg.deferred || ROWS_LOST !== null);
    /* deferred only because the page could not carry the table (or the rule's
       rule-level mark says so): the save checks it, and the measurement itself
       is still checked here */
    var ON_SAVE = DEFERRED && (cfg.deferredOnSave === true || ROWS_LOST !== null || QRID_CONFIG.deferredOnSave === true);
    var SNAPSHOT = (!configError && cfg.snapshotFields && cfg.snapshotFields.length) ? cfg.snapshotFields : null;
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
    /* An input on this page re-checks the value when it changes. */
    var WATCH = [];
    if(growth && !configError){
      for(var wk in growth.ops){
        if(Object.prototype.hasOwnProperty.call(growth.ops, wk) && growth.ops[wk][0] === "ref"){
          var w = QRID_WHEN.gateFor(null, ["cmp", "=", growth.ops[wk], ["lit", ""]]);
          if(w) WATCH.push(w);
        }
      }
    }
    /* blockSave is what QRID_buildVariants reads and turns "off" for a deferred
       rule or one whose branch was chosen from values read when the page opened;
       the tier's own setting applies only while it is not "off". A rule with
       event or instance references arrives marked extendedAdvisory
       (TemporalRules::compile): it never blocks here, and the save re-checks it.
       cfg.blockSave itself is never read: @UVRANGE refuses the key, so the
       value here is the page-wide default ("off"), which cfgFor fills in. */
    /* "Not a number" and "0 or below" need no input, table or limit: they keep
       the rule's hard setting when its inputs are saved values from another
       form or its table could not be sent. Not when what decides whether the
       rule applies at all was read when the page opened (snapshotGate), nor
       for a calc or an event/instance rule, which never block. */
    var MEASURE_BLOCK = (cfg.rangeComputed === true || cfg.extendedAdvisory === true || cfg.snapshotGate === true
      || (DEFERRED && !ON_SAVE)) ? "off" : HARD;
    return { configError: configError, gate: GATE, watch: WATCH, growth: growth,
             returns: configError ? null : returns, returnOf: retOf, returnLimits: retLimits, decimals: retDecimals,
             percentileDecimals: retPctDecimals, returnComma: retComma,
             /* the unit "range" is written in: "unit" (allowed with a reference
                only beside "measureScale"), else the reference's own when the
                field holds that unit, else none (GrowthReference::outputs) */
             returnUnit: (typeof cfg.rangeUnit === "string" && cfg.rangeUnit !== "") ? cfg.rangeUnit : null,
             blockSave: (cfg.rangeComputed === true || DEFERRED || cfg.extendedAdvisory === true) ? "off" : HARD,
             measureBlock: MEASURE_BLOCK,
             softBlock: SOFT, hardBlock: HARD,
             deferred: DEFERRED, onSave: ON_SAVE, snapshot: SNAPSHOT, snapshotGate: cfg.snapshotGate === true,
             deferredWhy: ROWS_LOST !== null ? [ROWS_LOST]
                        : (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy
                        : (ON_SAVE && QRID_CONFIG.deferredWhy && QRID_CONFIG.deferredWhy.length) ? QRID_CONFIG.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             spec: spec,
             plausibleLo: plausibleLo, plausibleHi: plausibleHi, scale: scale,
             plausibleText: (typeof cfg.rangePlausibleText === "string") ? cfg.rangePlausibleText : "",
             softText: (typeof cfg.rangeSoftText === "string") ? cfg.rangeSoftText : "",
             hardText: (typeof cfg.rangeHardText === "string") ? cfg.rangeHardText : "",
             /* "show": what the page draws, never part of the verdict, so a
                shape not understood shows nothing instead of an error */
             show: (growth && !configError) ? QRID_showOf(cfg.rangeShow) : null,
             curveKey: typeof cfg.growthCurveKey === "string" ? cfg.growthCurveKey : null,
             tableKey: typeof cfg.growthTableKey === "string" ? cfg.growthTableKey : null,
             chartWhy: (cfg.growthChartWhy && typeof cfg.growthChartWhy === "object") ? cfg.growthChartWhy : null,
             chartSource: typeof cfg.growthChartSource === "string" ? cfg.growthChartSource : "",
             mode: { range: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = false;
  for(var abi = 0; abi < VS.all.length; abi++){
    if(VS.all[abi].blockSave !== "off" || VS.all[abi].measureBlock !== "off"){ ANY_BLOCK = true; break; }
  }
  /* The fields this rule returns values to ("return"), per branch group (one
     group per reference: QRID_buildVariants). A group owns the fields of
     every one of its branches: the ones its active branch does not fill are
     emptied. The server refuses two groups that share a field
     (UniversalValidator::markReturnClashes), since both apply at once. */
  var OWNED = Object.create(null), OWNED_ANY = false;
  for(var obi = 0; obi < VS.all.length; obi++){
    var ret = VS.all[obi].returns, og = VS.all[obi].group || "";
    if(!ret) continue;
    var olist = OWNED[og] || (OWNED[og] = []);
    for(var ork in ret){
      if(Object.prototype.hasOwnProperty.call(ret, ork) && olist.indexOf(ret[ork]) < 0){ olist.push(ret[ork]); OWNED_ANY = true; }
    }
  }
  function measureReason(r){ return r.reason === "not-a-number" || r.reason === "not-positive"; }
  function blockFor(V, tier, reason){
    if(reason === "not-a-number" || reason === "not-positive") return V.measureBlock;
    if(V.blockSave === "off") return "off";
    return tier === "soft" ? V.softBlock : V.hardBlock;
  }
  /* The measurement alone, for a variant that cannot be judged further on
     this page: { tier: "hard", reason } when it is not a number or 0 or
     below, else null. A plain rule's number check is QRID_rangeVerdict's. */
  function measureOnly(V, typed){
    if(V.growth){
      var m = QRID_growthMeasure(typed, V.spec.decimalComma, V.scale);
      return (m.state === "not-a-number" || m.state === "not-positive") ? { tier: "hard", reason: m.state } : null;
    }
    var r = QRID_rangeVerdict({ decimalComma: V.spec.decimalComma }, typed);
    return (r.tier === "hard" && r.reason === "not-a-number") ? r : null;
  }
  function describe(V, r){
    if(V.message) return QRID_ruleHtml(V, "message");
    if(r.reason === "not-a-number") return "This is not a number.";
    if(r.reason === "not-positive") return "A measurement must be above 0.";
    if(r.reason === "plausible-low" || r.reason === "plausible-high"){
      /* no z-score, so the rule's "plausible" range judged it; why there is
         none is for staff only, as the grey notes are */
      var pn = [];
      if(V.plausibleText) pn.push("allowed " + V.plausibleText);
      if(!QRID_IS_SURVEY) pn.push("no z-score on " + V.growth.ref.title + (r.why ? ": " + r.why : ""));
      return (r.reason === "plausible-low" ? "This value is below the plausible range" : "This value is above the plausible range") +
        (pn.length ? " (" + QRID_escapeHtml(pn.join("; ")) + ")" : "") + ".";
    }
    var t = r.tier === "soft" ? V.softText : V.hardText;
    var low = r.reason === "soft-low" || r.reason === "hard-low";
    var text = r.tier === "soft"
      ? (low ? "This value is lower than usual" : "This value is higher than usual")
      : (low ? "This value is below the plausible range" : "This value is above the plausible range");
    var notes = [];
    /* the reference's unit, so a value typed in another unit shows why its z-score is extreme */
    if(r.z !== undefined) notes.push("z-score " + r.z + " on " + V.growth.ref.title +
      (V.growth.ref.unit ? ", in " + V.growth.ref.unit + (V.scale !== null ? " after × " + V.scale : "") : ""));
    if(t) notes.push((r.tier === "soft" ? "expected " : "allowed ") + t);
    return text + (notes.length ? " (" + QRID_escapeHtml(notes.join("; ")) + ")" : "") + ".";
  }
  /* One input of a growth rule as text, "" when blank or marked with a Missing
     Data Code; null when the server withheld it from this page. */
  function growthInput(op){
    if(!op) return "";
    if(op[0] === "withheld") return null;
    var v = op[0] === "ref" ? QRID_WHEN.readRef(op[1], null) : op[1];
    v = (v == null || typeof v === "object") ? "" : QRID_whenTrim(String(v));
    return QRID_isMissingCode(v) ? "" : v;
  }
  /* A date input as whole days since 1970-01-01: null when blank, undefined
     when it is not (yet) a whole date. A live field reads in its own format,
     a saved value as Y-M-D. */
  function growthDays(op, type, format){
    var v = growthInput(op);
    if(v === null) return undefined;
    if(v === "") return null;
    var p = QRID_temporalDate(v, type, op[0] === "ref" ? format : "ymd");
    return p ? Math.floor(p.seconds / 86400) : undefined;
  }
  /* Where a growth rule's inputs place the child: { state: "ok", sex, x,
     yAdd } (yAdd: what the measurement gets added before it is scored, WHO's
     correction for how the child was measured; one of the length is in x),
     { state: "withheld" } when an input was not sent to this page,
     { state: "typing" } while a date on this page is not yet a whole date,
     or { state: "inert", why } (a blank or unreadable input, a sex code that
     is neither, outside the reference). Once the sex is known, "typing" and
     "inert" carry it too, so a chart can draw that sex's curves. Server
     twin: GrowthReference::inputsFor. */
  function growthPoint(V){
    var g = V.growth;
    var withheld = false, ins = {}, k;
    for(var gi = 0; gi < QRID_GROWTH_INPUTS.length; gi++){
      k = QRID_GROWTH_INPUTS[gi];
      if(!g.ops[k]) continue;
      ins[k] = growthInput(g.ops[k]);
      if(ins[k] === null) withheld = true;
    }
    if(withheld) return { state: "withheld" };
    var sexKey = function(v){ return g.fold ? QRID_whenFoldCase(v) : v; };
    var sex = sexKey(ins.Sex) === sexKey(g.male) ? "male" : (sexKey(ins.Sex) === sexKey(g.female) ? "female" : null);
    if(sex === null){
      return { state: "inert", why: ins.Sex === "" ? "the sex is blank"
        : "the sex code is neither " + g.male + " (male) nor " + g.female + " (female)" };
    }
    /* "measured": a blank value or a code that is neither corrects nothing
       (twin: GrowthReference::positionOf) */
    var position = null;
    if(g.ops.Measured && ins.Measured !== ""){
      if(g.lying !== null && sexKey(ins.Measured) === sexKey(g.lying)) position = "lying";
      else if(g.standing !== null && sexKey(ins.Measured) === sexKey(g.standing)) position = "standing";
    }
    var input = { comma: g.comma, byAdd: QRID_growthPositionAdd(g.ref, position, null, "axis") };
    if(g.ops.AgeDob){
      input.dobDays = growthDays(g.ops.AgeDob, g.dobType, g.dobFormat);
      input.atDays = growthDays(g.ops.AgeAt, g.atType, g.atFormat);
      if(input.dobDays === undefined || input.atDays === undefined){
        var dobBad = input.dobDays === undefined;
        /* A date on this page is re-read at every keystroke: one still being
           typed says nothing. A saved one the rule cannot read gets the
           server's words (GrowthReference::inputsFor). */
        if((dobBad ? g.ops.AgeDob : g.ops.AgeAt)[0] !== "lit") return { state: "typing", sex: sex };
        return { state: "inert", sex: sex, why: dobBad ? "the date of birth is not a date this rule can read"
                                                       : "the date of the measurement is not a date this rule can read" };
      }
    } else {
      if(g.ops.AgeDays) input.days = ins.AgeDays;
      if(g.ops.AgeMonths) input.months = ins.AgeMonths;
      if(g.ops.By) input.by = ins.By;
    }
    var a = QRID_growthAxis(g.ref, input);
    if(a.state !== "ok") return { state: "inert", why: a.why, sex: sex };
    /* the correction of the age the table reads: at 730.5 days who-lhfa
       reads the row of day 731 (RNG-2) */
    return { state: "ok", sex: sex, x: a.x,
             yAdd: QRID_growthPositionAdd(g.ref, position, QRID_growthReadX(g.ref, a.x), "measurement") };
  }
  /* The verdict of a growth rule: the measurement first (not a number, at or
     below 0), then the z-score's tier against the limits. { tier: "withheld" }
     when an input was not sent to this page. With no z-score (an input blank
     or unreadable, a sex code that is neither, outside the reference) the
     "plausible" range judges ({ tier: "hard", reason: "plausible-low" |
     "plausible-high", why }), else { tier: "inert", why }. Server twin:
     UniversalValidator::findingsRange and growthInputs. */
  function growthVerdict(V, typed){
    var g = V.growth;
    var m = QRID_growthMeasure(typed, V.spec.decimalComma, V.scale);
    var noZ = function(why){
      var p = QRID_growthPlausible(m.y, V.plausibleLo, V.plausibleHi, m.exact);
      return p ? { tier: "hard", reason: p, why: why } : { tier: "inert", why: why };
    };
    if(m.state === "blank") return { tier: "inert", why: null };
    if(m.state !== "ok") return { tier: "hard", reason: m.state };
    var p = growthPoint(V);
    if(p.state === "withheld") return { tier: "withheld" };
    if(p.state === "typing") return { tier: "inert", why: null };
    if(p.state !== "ok") return noZ(p.why);
    var z = QRID_growthZScore(g.ref, p.sex, p.x, m.y + p.yAdd);
    /* only "outside" (no row there): a server-sent table covers its "valid"
       range (GrowthReference::table), so this is a damaged reference */
    if(z.state !== "ok") return { tier: "inert", why: "the reference has no row at this " + (g.ref.axis === "age" ? "age" : g.ref.axis) };
    var r = QRID_rangeVerdict({ softLo: V.spec.softLo, softHi: V.spec.softHi, hardLo: V.spec.hardLo, hardHi: V.spec.hardHi }, z.z);
    r.z = z.z;
    return r;
  }
  /* What a growth rule returns (@UVRANGE "return") as field name -> text, where
     "" means nothing to report: an input is blank or outside the reference, or
     the value cannot be made (no measurement for the z-score, no limit).
     null when an input is on a form this page does not carry: the fields keep
     what they hold, and the save fills them. The bounds need no measurement.
     Server twin: UniversalValidator::returnsRange. */
  function returnValues(V, typed){
    if(!V.growth || !V.growth.ref) return null;
    var p = growthPoint(V);
    if(p.state === "withheld") return null;
    var o = null, y = null;
    if(p.state === "ok"){
      var m = QRID_growthMeasure(typed, V.spec.decimalComma, V.scale);
      var lim = V.returnLimits === "hard" ? { lo: V.spec.hardLo, hi: V.spec.hardHi } : { lo: V.spec.softLo, hi: V.spec.softHi };
      /* the z-score and percentile score the corrected measurement; the
         bounds are the reference's (twin: returnsRange) */
      y = m.state === "ok" ? m.y + p.yAdd : null;
      o = QRID_growthOutputs(V.growth.ref, p.sex, p.x, y,
        { lo: lim.lo === undefined ? null : lim.lo, hi: lim.hi === undefined ? null : lim.hi },
        V.decimals, V.returnComma.range === true, V.scale, V.returnUnit);
    }
    var out = {};
    for(var k in V.returns){
      if(!Object.prototype.hasOwnProperty.call(V.returns, k)) continue;
      var of = V.returnOf[k], t = null;
      if(o !== null && Object.prototype.hasOwnProperty.call(o, of.of)) t = o[of.of];
      else if(o !== null){
        var places = of.spec.places === "z" ? 2 : (of.spec.places === "percentileDecimals" ? V.percentileDecimals : V.decimals);
        t = QRID_growthOutput(V.growth.ref, p.sex, p.x, y, of.of, of.param, places, V.scale);
      }
      if(t === null || t === undefined) t = "";
      /* a text (range) was made in its field's decimal mark; a number is marked here */
      out[V.returns[k]] = (of.spec.written !== "number" || t === "") ? t : QRID_growthMarkText(t, V.returnComma[k] === true);
    }
    return out;
  }
  function verdictOf(V, typed){
    return V.growth ? growthVerdict(V, typed) : QRID_rangeVerdict(V.spec, typed);
  }

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-n")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-n", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "n");
    /* The growth charts and page tables ("show"), after the note: one panel
       per variant that shows something, in the rule's order, filled the
       first time its variant applies and hidden while it does not. */
    var panels = [], chartBox = null;
    for(var pvi = 0; pvi < VS.all.length; pvi++){
      if(!VS.all[pvi].show || configError) continue;
      if(!chartBox){
        chartBox = document.createElement("div");
        chartBox.id = "uvalidate-chart-" + String(fieldName).replace(/[^A-Za-z0-9_-]/g, "_");
        msg.parentNode.insertBefore(chartBox, msg.nextSibling);
      }
      var holder = chartBox.appendChild(document.createElement("div"));
      holder.hidden = true;
      panels.push({ V: VS.all[pvi], holder: holder, parts: null, uid: chartBox.id + "-" + panels.length });
    }
    /* the room the field's cell gives a chart, 0 when it cannot be told */
    function chartWidth(){ return (chartBox && chartBox.clientWidth > 0) ? chartBox.clientWidth : 0; }
    function buildPanel(P){
      var V = P.V, why = V.chartWhy || {};
      P.parts = [];
      /* a chart or table left off (the page's cap, curves that cannot be
         sent, a "show" that does not fit the reference): staff are told why */
      function note(part){
        if(QRID_IS_SURVEY || typeof why[part] !== "string") return;
        var n = QRID_htmlEl("div", { margin: "4px 0", fontSize: "12px", color: "#555" }, P.holder);
        n.textContent = "\u2139 " + (part === "chart" ? "Growth chart" : "Table") + " not shown: " + why[part];
      }
      /* each part is built on its own: one that fails leaves the other */
      function add(make){
        try { var part = make(); P.parts.push(part); P.holder.appendChild(part.el); } catch(e){}
      }
      if(V.show.chart){
        if(typeof why.chart === "string") note("chart");
        else add(function(){ return QRID_growthChart(V, P.uid, chartWidth); });
      }
      if(V.show.table){
        if(typeof why.table === "string") note("table");
        else add(function(){ return QRID_growthTable(V); });
      }
    }
    /* Draw what the variants that apply show; only this visit's point is
       worked out here, and a chart moves its marker unless the sex or the
       window changed. A variant with an input this page was not sent shows
       nothing, as its check says. A part that fails is hidden on its own,
       and nothing here reaches the check. */
    function showPanels(act){
      if(!panels.length) return;
      var on = [];
      if(!act.conflict && !(act.length > 1 && !VS.grouped)) on = act;
      var typed = null;
      for(var pi = 0; pi < panels.length; pi++){
        var P = panels[pi];
        if(on.indexOf(P.V) < 0 || P.V.deferred || !P.V.growth || !P.V.growth.ref){ P.holder.hidden = true; continue; }
        var gp;
        try { gp = growthPoint(P.V); } catch(e){ gp = null; }
        if(!gp || gp.state === "withheld"){ P.holder.hidden = true; continue; }
        if(!P.parts) buildPanel(P);
        if(typed === null){
          try {
            typed = QRID_WHEN.readRef(fieldName, null);
            typed = (typed == null || typeof typed === "object" || QRID_isMissingCode(typed)) ? "" : String(typed);
          } catch(e){ typed = ""; }
        }
        var pt = null;
        try { pt = QRID_growthChartPoint(P.V, gp, typed); } catch(e){ pt = null; }
        for(var k = 0; k < P.parts.length; k++){
          try { P.parts[k].update(pt); P.parts[k].el.hidden = false; } catch(e){ P.parts[k].el.hidden = true; }
        }
        P.holder.hidden = false;
      }
    }
    /* Own guard item (see QRIDConstraintInit). __qridRecheck re-judges at save
       time: the note waits for the field to be left, the guard does not. */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} },
                __qridRecheck: function(){ check(); } };
      QRID_registerBlocker(GITEM, fieldName, "off", "range");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    /* For the save question: the value is unusual and not wrong, and what is usual (RANGE-5) */
    function setUnusual(kind, expected){ if(GITEM){ GITEM.__qridUnusual = kind === "warn"; GITEM.__qridExpected = expected || ""; } }
    function inert(){ msg.style.display = "none"; msg.innerHTML = ""; setGuard(false); QRID_setModeState(input, "n", null); }
    /* A grey note for staff; never a block. */
    function infoNote(html){
      msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
        "font-size:13px;font-family:inherit;border:1px solid #cfcfcf;background:#f5f5f5;color:#555";
      msg.innerHTML = "&#8505; " + html;
      setGuard(false); QRID_setModeState(input, "n", null);
    }
    /* The values the rule returns (@UVRANGE "return"), written after every
       judgement of the field, whatever the verdict: a weight outside the limits
       still has its z-score. Each reference (branch group) fills its own
       fields. A group that cannot be told here (a deferral, a selector this
       page cannot read, an input on a form this page does not carry) leaves
       its fields as they are, and the save fills them. A branch conflict
       leaves every group's fields as they are, and the save keeps them too:
       the server returns nothing on a conflict. The first fill, made as the page opens, does not
       mark the form as changed. */
    var opening = true;
    function publish(act){
      if(!OWNED_ANY || QRID_returnDepth >= QRID_RETURN_DEPTH_MAX) return;
      if(act.conflict || (act.length > 1 && !VS.grouped)) return;
      /* nothing applies because the whole rule is deferred, or its selector
         cannot be read on this page */
      if(!act.length && (VS.unresolved || QRID_CONFIG.dynamicDeferred)) return;
      var byGroup = Object.create(null);
      for(var ai = 0; ai < act.length; ai++) byGroup[act[ai].group || ""] = act[ai];
      var writes = [], typed = null;
      for(var gk in OWNED){
        if(!Object.prototype.hasOwnProperty.call(OWNED, gk)) continue;
        var V = byGroup[gk], vals;
        if(!V || !V.returns) vals = {};      /* no branch of it applies, or the one that does returns nothing */
        else if(V.deferred) continue;
        else {
          if(typed === null){
            typed = QRID_WHEN.readRef(fieldName, null);
            if(QRID_isMissingCode(typed)) typed = "";
          }
          try { vals = returnValues(V, typed); } catch(e){ vals = null; }   /* fail open */
          if(vals === null) continue;
        }
        for(var oi = 0; oi < OWNED[gk].length; oi++){
          var of = OWNED[gk][oi];
          writes.push([of, Object.prototype.hasOwnProperty.call(vals, of) ? vals[of] : ""]);
        }
      }
      if(!writes.length) return;
      QRID_returnDepth++;
      try {
        for(var wi = 0; wi < writes.length; wi++) QRID_writeReturned(writes[wi][0], writes[wi][1], !opening);
      } finally { QRID_returnDepth--; }
    }
    /* What one active variant says about the typed value: { kind: "none" }
       (nothing to show), "deferral" (why), "info" (html, a grey note for
       staff), or "warn" / "bad" (html, block). */
    function judge(V, typed){
      if(V.onSave){
        /* not judged here, but the measurement is (L1). A Missing Data Code
           is not checked on save either, so it gets no note. */
        if(QRID_isMissingCode(typed)) return { kind: "none" };
        var mo = measureOnly(V, typed);
        if(mo) return { kind: "bad", html: describe(V, mo), block: blockFor(V, mo.tier, mo.reason) };
        return (V.deferredWhy && !QRID_IS_SURVEY)
          ? { kind: "info", html: (VS.grouped ? refSubject(V) + " not checked on this page: " : "Not checked on this page: ")
              + QRID_escapeHtml(V.deferredWhy.join(" ")) } : { kind: "none" };
      }
      if(V.deferred){
        return (V.deferredWhy && !QRID_IS_SURVEY)
          ? { kind: "deferral", why: V.deferredWhy, checkedOnSave: V.checkedOnSave === true } : { kind: "none" };
      }
      var r;
      try { r = verdictOf(V, typed); } catch(e){ return { kind: "none" }; }   /* fail open */
      if(r.tier === "withheld" || (r.tier === "inert" && r.why)){
        /* Staff are told why a growth check did not run; a survey respondent
           is told nothing. */
        if(QRID_IS_SURVEY) return { kind: "none" };
        return { kind: "info", html: r.tier === "withheld"
          ? "Not checked against " + QRID_escapeHtml(V.growth.ref ? V.growth.ref.title : "its growth reference") +
            " on this page: an input is on a form you cannot view here. It is checked when the record is saved."
          : "Not checked against " + QRID_escapeHtml(V.growth.ref.title) + ": " + QRID_escapeHtml(r.why) + "." };
      }
      if(r.tier !== "soft" && r.tier !== "hard") return { kind: "none" };
      var base = describe(V, r);
      /* "not a number" and "0 or below" use none of the saved values */
      if(V.snapshot && !QRID_IS_SURVEY && !measureReason(r)){
        /* A growth rule's saved values are its inputs (sex, dates, age, length),
           not a choice of limits; when a saved value also chose the branch
           (snapshotGate), the note says "based on", as @UVWINDOW does. */
        base += QRID_snapshotNote(V.growth ? (V.snapshotGate ? "based on" : "worked out with") : "limits chosen from", V.snapshot);
      }
      return { kind: r.tier === "soft" ? "warn" : "bad", html: base, block: blockFor(V, r.tier, r.reason) };
    }
    var ICON = { warn: "&#9888; ", bad: "&#10007; ", info: "&#8505; ", deferral: "&#9888; " };
    /* With several references, a line that is not a verdict says which
       reference it is about (a verdict names its table already). */
    function refSubject(V){
      return QRID_escapeHtml(V.group === "" ? "The limits without a reference are" : 'Reference "' + V.group + '" is');
    }
    var BLOCK_RANK = { off: 0, confirm: 1, hard: 2 };
    function check(){
      var act = QRID_activeVariants(VS);
      publish(act);
      showPanels(act);
      if(!act.length){
        /* No branch applies. A rule left off for the table cap is checked on
           save only where it applies, so it has nothing to say here; any other
           deferral, and a selector this page cannot resolve, keeps its notice. */
        var capOnly = QRID_CONFIG.deferred && QRID_CONFIG.deferredOnSave === true && !QRID_CONFIG.dynamicDeferred;
        if(!capOnly && QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "n")){ setGuard(false); QRID_setModeState(input, "n", null); return; }
        inert(); return;
      }
      if(act.conflict || (act.length > 1 && !VS.grouped)){ QRID_renderConflict(msg, input, act, "n"); setGuard(false); return; }
      var typed = QRID_WHEN.readRef(fieldName, null);
      if(act.length === 1){
        var j = (act[0].deferred || !QRID_isMissingCode(typed)) ? judge(act[0], typed) : { kind: "none" };
        if(j.kind === "deferral"){
          QRID_renderDeferralNotice(msg, input, j.why, "n", j.checkedOnSave, VS.grouped ? refSubject(act[0]) : "");
          setGuard(false); QRID_setModeState(input, "n", null);
          return;
        }
        if(j.kind === "info"){ infoNote(j.html); return; }
        if(j.kind === "none"){ inert(); return; }
        styleMsg(msg, j.kind);
        QRID_setModeState(input, "n", j.kind);
        setGuard(true, j.block);
        setUnusual(j.kind, act[0].softText);
        msg.innerHTML = ICON[j.kind] + j.html;
        return;
      }
      /* Several references on one field (branch groups): every one judges the
         value, the note has a line for each that has something to say, and
         the worst decides the colour and the guard. A Missing Data Code is
         judged by none, but a reference that is not checked still says so,
         as with one reference. */
      var missing = QRID_isMissingCode(typed);
      var lines = [], seen = Object.create(null), worst = null, block = "off", deferral = false;
      for(var ai = 0; ai < act.length; ai++){
        var one = (act[ai].deferred || !missing) ? judge(act[ai], typed) : { kind: "none" };
        if(one.kind === "none") continue;
        var line = ICON[one.kind]
          + (one.kind === "deferral" ? QRID_deferralText(one.why, one.checkedOnSave, refSubject(act[ai])) : one.html);
        if(!seen[line]){ seen[line] = true; lines.push(line); }
        if(one.kind === "deferral") deferral = true;
        if(one.kind === "bad") worst = "bad";
        else if(one.kind === "warn" && worst !== "bad") worst = "warn";
        if(one.block && BLOCK_RANK[one.block] > BLOCK_RANK[block]) block = one.block;
      }
      if(!lines.length){ inert(); return; }
      if(worst === null){
        /* each line keeps its own icon; amber when a reference is not checked */
        msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;font-size:13px;font-family:inherit;" +
          "border:1px solid " + (deferral ? "#d9c48a;background:#fdf8e6;color:#7a5c00" : "#cfcfcf;background:#f5f5f5;color:#555");
        msg.innerHTML = lines.join("<br>");
        setGuard(false); QRID_setModeState(input, "n", null);
        return;
      }
      styleMsg(msg, worst);
      QRID_setModeState(input, "n", worst);
      setGuard(true, block);
      setUnusual(worst, "");
      msg.innerHTML = lines.join("<br>");
    }
    /* Typing clears the note; leaving the field (or a change from a script,
       a calc or the slider) judges the value. The self-watch below also hears
       every keystroke, so it stays quiet while the person is in the field. */
    function typing(){ return typeof document !== "undefined" && document.activeElement === input; }
    if(input.addEventListener){
      input.addEventListener("input", function(){ if(msg.style.display !== "none") inert(); });
      input.addEventListener("change", function(){ check(); });
      input.addEventListener("blur", function(){ check(); });
    }
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(function(){ if(!typing()) check(); });
    /* A gate or a watched field heard a keystroke: judge once the person
       leaves the box they are typing in (QRID_afterTyping). */
    var later = QRID_afterTyping(check);
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(later);
      for(var wi = 0; wi < VS.all[gi].watch.length; wi++) VS.all[gi].watch[wi].onChange(later);
    }
    check();
    opening = false;
    return true;
  }
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "range", mode: { range: true, configError: configError },
      test: function(){
        if(configError) return null;   /* any variant's error (QRID_buildVariants): nothing is checked */
        var a = QRID_activeVariants(VS);
        if(!a.length || a.conflict || (a.length > 1 && !VS.grouped)) return null;
        if(QRID_isMissingCode(QRID_WHEN.readRef(f, null))) return null;
        /* every reference must pass; one that cannot judge leaves the answer open */
        var open = false;
        for(var ti = 0; ti < a.length; ti++){
          if(a[ti].deferred){
            if(a[ti].onSave && measureOnly(a[ti], QRID_WHEN.readRef(f, null))) return false;
            open = true; continue;
          }
          var t;
          try { t = verdictOf(a[ti], QRID_WHEN.readRef(f, null)).tier; } catch(e){ open = true; continue; }   /* fail open, as check() */
          if(t === "soft" || t === "hard") return false;
          if(t !== "ok") open = true;
        }
        return open ? null : true;
      } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- delta validator (@UVDELTA) --------------------------------------------
   How far a number may move from an earlier value: the same field at the
   previous or first event or instance, or any one field reference ("vs").
   The verdict is QRID_deltaVerdict, the twin of Logic::deltaVerdict
   (tests/delta_fixture.json drives both), and
   UniversalValidator::findingsDelta is the server side of this factory.
   The earlier value arrives FOLDED (deltaVsOp): ["ref", field, null] when it
   is on this page, read as typed; ["lit", value] when it is a saved value
   this user may read on another form, event or instance, a snapshot, so the
   rule never blocks; ["withheld"] when this viewer may not read it. A rule
   with event or instance references arrives extendedAdvisory
   (TemporalRules::compile): it warns, and the save re-checks it. A calc
   never blocks: the person cannot change its value.
   Branch groups (deltaGroup: what a rule compares with, and which way) let
   several tags on one field all judge; the worst decides the colour and the
   guard. Typing clears the note and leaving the field judges it, as
   @UVRANGE does. A pass shows nothing. tests/delta_dom_js.cjs locks it. */
function QRIDDeltaInit(QRID_CONFIG){
  function styleMsg(el, kind){   /* "warn" | "bad" */
    var c = (kind === "warn") ? "#d9c48a;background:#fdf8e6;color:#7a5c00"
                              : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " + c;
  }
  /* Where the earlier value came from when that is further back than the event
     or instance right before: a missed visit, a deleted instance or a blank
     measurement is stepped over (AddressResolver::resolveNearest, DLT-1), and
     the note says which entry the value was compared with. The server sends
     it to staff only (deltaVsFound: { event: name } or { instance: n }). */
  function foundText(at){
    if(!at || typeof at !== "object") return "";
    if(typeof at.event === "string" && at.event !== "") return "the nearest earlier value, at " + at.event;
    if(typeof at.instance === "number" && at.instance >= 1) return "the nearest earlier value, in instance " + at.instance;
    return "";
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    function limit(key, label){
      var v = cfg[key];
      if(v === undefined || v === null || v === "") return null;
      if(typeof v !== "string" || !QRID_WHEN_NUM_RE.test(v) || QRID_whenDecCmp(v, "0") < 0){
        if(!configError) configError = '@UVDELTA "' + label + '" is not a number of 0 or more.';
        return null;
      }
      return v;
    }
    var max = limit("deltaMax", "max"), pct = limit("deltaMaxPct", "maxPct");
    if(!configError && pct !== null && QRID_whenDecCmp(pct, "0") === 0){
      configError = '"maxPct": 0 does not stop a change from an earlier 0, which has no percent — use "max": 0 for "no change".';
    }
    var dir = cfg.deltaDirection == null ? "both" : cfg.deltaDirection;
    if(!configError && dir !== "both" && dir !== "up" && dir !== "down") configError = '@UVDELTA "direction" must be both, up or down.';
    /* A deferred stub (the page could not be given this rule) carries no limits:
       it reports its deferral, not a configuration error. */
    if(!configError && !cfg.deferred && max === null && pct === null) configError = "@UVDELTA has no limit to check.";
    /* The earlier value. A rule the server built always carries deltaVsOp
       unless it is deferred; the plain-text fallback serves hand-written
       configs and the test harnesses, and reads only a plain [field] of this page. */
    var vsOp = null;
    if(!configError){
      var op = cfg.deltaVsOp;
      if(op && op.length && (op[0] === "ref" || op[0] === "lit" || op[0] === "withheld")) vsOp = op;
      else if(typeof cfg.deltaVs === "string" && cfg.deltaVs !== ""){
        var p = QRID_whenParse(cfg.deltaVs + "=''");
        if(p.ok && p.ast[0] === "cmp" && p.ast[2][0] === "ref" && p.ast[2][2] === null) vsOp = ["ref", p.ast[2][1], null];
      }
      if(!vsOp && !cfg.deferred) configError = '@UVDELTA cannot read its "vs" value.';
    }
    var DEFERRED = !configError && !!cfg.deferred;
    var SNAPSHOT = (!configError && cfg.snapshotFields && cfg.snapshotFields.length) ? cfg.snapshotFields : null;
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
    /* A "vs" field on this page re-checks the change when it changes. */
    var WATCH = (vsOp && vsOp[0] === "ref") ? QRID_WHEN.gateFor(null, ["cmp", "=", vsOp, ["lit", ""]]) : null;
    /* QRID_buildVariants turns blockSave off for a deferred rule and for one
       that reads a value saved when the page opened. An event/instance rule
       and a calc never block either. cfg.blockSave is this rule's own setting
       or the project's default, which cfgFor fills in: "blockSave" is one of
       this mode's keys (php/modes.json). */
    var advisory = cfg.extendedAdvisory === true || cfg.deltaComputed === true || DEFERRED;
    return { configError: configError, gate: GATE, watch: WATCH ? [WATCH] : [],
             blockSave: advisory ? "off" : BLOCK,
             deferred: DEFERRED, snapshot: SNAPSHOT, snapshotGate: cfg.snapshotGate === true,
             extended: cfg.extendedAdvisory === true,
             deferredWhy: (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             spec: { max: max, maxPct: pct, direction: dir,
                     decimalComma: cfg.decimalComma === true, earlierComma: cfg.deltaVsComma === true,
                     strict: cfg.deltaUnvalidated === true },
             vsOp: vsOp,
             label: (typeof cfg.deltaVsLabel === "string" && cfg.deltaVsLabel !== "") ? cfg.deltaVsLabel
                  : (typeof cfg.deltaVs === "string" ? cfg.deltaVs : ""),
             found: foundText(cfg.deltaVsFound),
             text: (typeof cfg.deltaText === "string") ? cfg.deltaText : "",
             unit: (typeof cfg.deltaUnit === "string") ? cfg.deltaUnit : "",
             /* the "vs" field is hidden from respondents on this survey page (DELTA-6) */
             vsHidden: cfg.deltaVsHidden === true,
             mode: { delta: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = VS.firstBlock !== "off";

  /* The earlier value as text, "" when blank, marked with a Missing Data Code
     or the field itself (a reference the extended path folded to this very
     entry: nothing to compare with); null when this viewer was not sent it. */
  function earlierOf(V, fieldName){
    var op = V.vsOp;
    if(!op) return "";
    if(op[0] === "withheld") return null;
    var e = op[0] === "ref" ? (op[1] === fieldName ? "" : QRID_WHEN.readRef(op[1], null)) : op[1];
    e = (e == null || typeof e === "object") ? "" : String(e);
    return QRID_isMissingCode(e) ? "" : e;
  }
  function verdictOf(V, fieldName, typed){
    var e = earlierOf(V, fieldName);
    var t = (typed == null || typeof typed === "object") ? "" : String(typed);
    if(e === null){
      /* the value itself is judged without the value this viewer is not sent */
      var own = QRID_deltaVerdict(V.spec, t, "");
      if(own.verdict === "invalid") return own;
      /* a blank field has no change to check: no note, as for everyone else (DELTA-5) */
      return QRID_deltaNumber(t, !!V.spec.decimalComma) === "" ? own : { verdict: "withheld" };
    }
    var r = QRID_deltaVerdict(V.spec, t, e);
    r.earlier = e;
    r.typed = t;
    return r;
  }
  /* A number as the field shows it: its own decimal mark. */
  function shown(n, comma){ return comma ? String(n).replace(".", ",") : String(n); }
  /* The earlier value as the note says it: the decimals it was saved with
     ("70.0" stays 70.0), without a plus sign, leading zeros or a point with
     nothing after it ("+70", "070" and "70." are 70, ".5" is 0.5, "-0" is 0). */
  function tidy(n){
    var m = /^([+-]?)([0-9]*)(?:\.([0-9]*))?$/.exec(String(n));
    if(!m) return String(n);
    var whole = m[2].replace(/^0+/, "") || "0", frac = m[3] || "";
    var neg = m[1] === "-" && /[1-9]/.test(whole + frac);
    return (neg ? "-" : "") + whole + (frac !== "" ? "." + frac : "");
  }
  /* The change as a percent of the earlier value, for the message only (the
     verdict never divides): one decimal, in brackets. A percent that rounds
     to the limit it broke reads "more than" the limit, one that rounds to 0
     "under 0.1%", and one of a million or more is left out. */
  function percentText(V, r, earlier, comma){
    var c = Math.abs(Number(r.change)), e = Math.abs(Number(earlier));
    if(!(e > 0) || !isFinite(c) || !isFinite(e)) return "";
    var p = c / e * 100;
    if(!isFinite(p) || p >= 1e6) return "";
    /* 0.3 of 1.6 is 18.75%, which floating point holds as 18.7499...: rounded at 12 digits first, it reads 18.8% (DELTA-10) */
    var one = Math.round(Number((p * 10).toPrecision(12))) / 10;
    /* the percent limit broken, whichever limit the verdict names first */
    var broke = r.reason === "maxPct";
    if(!broke && V.spec.maxPct !== null){
      try {
        var pv = QRID_deltaVerdict({ max: null, maxPct: V.spec.maxPct, direction: V.spec.direction,
          decimalComma: V.spec.decimalComma, earlierComma: V.spec.earlierComma }, r.typed, r.earlier);
        broke = pv.verdict === "up" || pv.verdict === "down";
      } catch(e){}
    }
    if(broke && V.spec.maxPct !== null && QRID_whenDecCmp(String(one), V.spec.maxPct) <= 0){
      return " (more than " + shown(QRID_numberKey(V.spec.maxPct, "point"), comma) + "%)";
    }
    if(one === 0) return " (under " + shown("0.1", comma) + "%)";
    return " (" + shown(String(one), comma) + "%)";
  }
  function describe(V, r){
    if(V.message) return QRID_ruleHtml(V, "message");
    var comma = V.spec.decimalComma, unit = V.unit ? " " + V.unit : "";
    var size = String(r.change).replace(/^-/, "");
    var earlier = tidy(QRID_deltaNumber(r.earlier, V.spec.earlierComma));
    /* Survey respondents are not told which field or entry the value is
       compared with. */
    /* a hidden earlier value is not told, nor the size of the change, which gives it away (DELTA-6) */
    if(QRID_IS_SURVEY && V.vsHidden){
      return QRID_escapeHtml(r.verdict === "up" ? "This value rose by more than allowed." : "This value fell by more than allowed.") +
        (V.text ? " " + QRID_escapeHtml("Allowed: " + V.text + ".") : "");
    }
    var where = V.found || V.label;
    var from = shown(earlier, V.spec.earlierComma) + unit + (QRID_IS_SURVEY || !where ? "" : " (" + where + ")");
    var text = (r.verdict === "up" ? "This value rose by " : "This value fell by ") + shown(size, comma) + unit +
      percentText(V, r, earlier, comma) + " from " + from + ".";
    return QRID_escapeHtml(text) + (V.text ? " " + QRID_escapeHtml("Allowed: " + V.text + ".") : "");
  }

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-d")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-d", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "d");
    /* Own guard item (see QRIDConstraintInit). __qridRecheck re-judges at save
       time: the note waits for the field to be left, the guard does not. */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} },
                __qridRecheck: function(){ check(); } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "delta");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    function inert(){ msg.style.display = "none"; msg.innerHTML = ""; setGuard(false); QRID_setModeState(input, "d", null); }
    function subject(V){
      return QRID_escapeHtml("The change from " + (V.label || "the earlier value"));
    }
    /* What one active variant says about the typed value: { kind: "none" },
       "deferral" (why), "warn" (an amber note for staff, never a block) or
       "bad" (html, block). */
    function judge(V, typed){
      if(V.deferred){
        return (V.deferredWhy && !QRID_IS_SURVEY)
          ? { kind: "deferral", why: V.deferredWhy, checkedOnSave: V.checkedOnSave === true } : { kind: "none" };
      }
      var r;
      try { r = verdictOf(V, fieldName, typed); } catch(e){ return { kind: "none" }; }   /* fail open */
      if(r.verdict === "withheld"){
        if(QRID_IS_SURVEY) return { kind: "none" };
        return { kind: "warn", html: subject(V) + " is not checked on this page: that value is on a form you cannot view here." +
          " It is checked when the record is saved." };
      }
      if(r.verdict === "invalid"){
        /* The value can never be compared, whatever the earlier one is: red,
           and it holds the save as blockSave says. A survey reads the same line:
           it names no other field. */
        return { kind: "bad", block: V.blockSave,
                 html: r.reason === "too-long" ? "This number is too long to compare." : "This is not a number." };
      }
      if(r.verdict === "unknown"){
        /* On a validated field a value that is not (yet) a number is REDCap's own check's to name. */
        if(QRID_IS_SURVEY || r.reason === "not-a-number") return { kind: "none" };
        return { kind: "warn", html: subject(V) + " is not checked: " + (r.reason === "earlier-not-a-number"
          ? "the value it is compared with is not a number this rule can read." : "the numbers are too long to compare.") };
      }
      if(r.verdict !== "up" && r.verdict !== "down") return { kind: "none" };
      var base = describe(V, r);
      if(V.snapshot && !QRID_IS_SURVEY){
        base += QRID_snapshotNote(V.snapshotGate ? "based on" : "compared with", V.snapshot);
      } else if(V.extended && !QRID_IS_SURVEY){
        base += ' <span style="opacity:.8">(This check does not block saving; it is re-checked after the save.)</span>';
      }
      return { kind: "bad", html: base, block: V.blockSave };
    }
    var ICON = { warn: "&#9888; ", bad: "&#10007; ", deferral: "&#9888; " };
    var BLOCK_RANK = { off: 0, confirm: 1, hard: 2 };
    function check(){
      var act = QRID_activeVariants(VS);
      if(!act.length){
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "d")){ setGuard(false); QRID_setModeState(input, "d", null); return; }
        inert(); return;
      }
      if(act.conflict || (act.length > 1 && !VS.grouped)){ QRID_renderConflict(msg, input, act, "d"); setGuard(false); return; }
      var typed = QRID_WHEN.readRef(fieldName, null);
      /* A Missing Data Code is judged by no variant; one that is not checked
         still says so. */
      var missing = QRID_isMissingCode(typed);
      var lines = [], seen = Object.create(null), worst = null, block = "off";
      for(var ai = 0; ai < act.length; ai++){
        var one = (act[ai].deferred || !missing) ? judge(act[ai], typed) : { kind: "none" };
        if(one.kind === "none") continue;
        var line = ICON[one.kind] + (one.kind === "deferral"
          ? QRID_deferralText(one.why, one.checkedOnSave, VS.grouped ? subject(act[ai]) + " is" : "") : one.html);
        if(!seen[line]){ seen[line] = true; lines.push(line); }
        if(one.kind === "bad") worst = "bad";
        if(one.block && BLOCK_RANK[one.block] > BLOCK_RANK[block]) block = one.block;
      }
      if(!lines.length){ inert(); return; }
      if(worst === null){
        /* only notes: amber, never a block, and no opinion about the value */
        styleMsg(msg, "warn");
        msg.innerHTML = lines.join("<br>");
        setGuard(false); QRID_setModeState(input, "d", null);
        return;
      }
      styleMsg(msg, "bad");
      QRID_setModeState(input, "d", "bad");
      setGuard(true, block);
      msg.innerHTML = lines.join("<br>");
    }
    /* Typing clears the note; leaving the field (or a change from a script,
       a calc or the slider) judges the value. The self-watch below also hears
       every keystroke, so it stays quiet while the person is in the field. */
    function typing(){ return typeof document !== "undefined" && document.activeElement === input; }
    if(input.addEventListener){
      input.addEventListener("input", function(){ if(msg.style.display !== "none") inert(); });
      input.addEventListener("change", function(){ check(); });
      input.addEventListener("blur", function(){ check(); });
    }
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(function(){ if(!typing()) check(); });
    /* A gate or a watched field heard a keystroke: judge once the person
       leaves the box they are typing in (QRID_afterTyping). */
    var later = QRID_afterTyping(check);
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(later);
      for(var wi = 0; wi < VS.all[gi].watch.length; wi++) VS.all[gi].watch[wi].onChange(later);
    }
    check();
    return true;
  }
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "delta", mode: { delta: true, configError: configError },
      test: function(){
        if(configError) return null;
        var a = QRID_activeVariants(VS);
        if(!a.length || a.conflict || (a.length > 1 && !VS.grouped)) return null;
        var typed = QRID_WHEN.readRef(f, null);
        if(QRID_isMissingCode(typed)) return null;
        /* every comparison must pass; one that cannot judge leaves the answer open */
        var open = false;
        for(var ti = 0; ti < a.length; ti++){
          if(a[ti].deferred){ open = true; continue; }
          var v;
          try { v = verdictOf(a[ti], f, typed).verdict; } catch(e){ open = true; continue; }   /* fail open, as check() */
          if(v === "up" || v === "down" || v === "invalid") return false;
          if(v !== "ok") open = true;
        }
        return open ? null : true;
      } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- write-once lock (@UVWRITEONCE) ----------------------------------------
   The server sends a write-once rule only with the fields whose saved value
   is a value (not blank, not a Missing Data Code), and only to a viewer who
   holds none of its roles (UniversalValidator::pageWriteonce), so every field
   here is locked. The page keeps the value it opened with. A text box (a
   date, a slider's number) is made read-only and the visible radio buttons
   are disabled: REDCap posts the read-only box and the radio's hidden mirror,
   so the saved value is sent back. Nothing that REDCap posts is disabled,
   because a disabled control is left out of the form and REDCap would save
   the field blank: a dropdown takes no clicks, and the date picker is kept
   from opening rather than disabled (jQuery UI's "disable" disables the
   input). REDCap's Today and Now buttons, the radio "reset" link and the
   slider's "reset" link are hidden, and so are the enhanced radio buttons'
   clicks, in the field's own row and, for a field embedded in another's
   row, in that row (WON-9). A dropdown whose
   saved code is no longer one of its choices gets that code back as an
   option, so the value is kept. A change made any other way (the keyboard,
   a script) is undone, and the note says so. A value emptied with no event
   is REDCap's branching logic erasing a field it hides, after the person
   said OK to its prompt: the lock keeps the value, and puts it back without
   asking REDCap to work its branching out again, which would find the value
   in the hidden field and ask once more at every turn of the poll (WON-4).
   The field stays hidden and is saved as it was. At save the value is compared
   once more; one that cannot be put back holds the save. Roles that could
   not be read lock the field for everyone, and the note says so
   (writeonceRolesUnread).
   The lock is the browser's only: an API write or an import is caught
   afterwards by the audit and the scan, from REDCap's log
   (UniversalValidator::findingsWriteonce). tests/writeonce_dom_js.cjs locks
   this contract. */
function QRIDWriteOnceInit(QRID_CONFIG){
  var configError = QRID_CONFIG.configErrorOverride || "";
  var V = { message: (typeof QRID_CONFIG.message === "string") ? QRID_CONFIG.message : "",
            i18n: (QRID_CONFIG.i18n && typeof QRID_CONFIG.i18n === "object") ? QRID_CONFIG.i18n : null };
  var NOTE = "This value was saved once and is locked. It cannot be changed here.";
  var UNREAD = "Your user role could not be checked, so the field is locked for now.";
  /* a role the lock names is no role of the project any more (WRITEONCE-2): staff only */
  var GONE = "A user role this lock names is not a role of the project any more. Tell the study team.";
  var VALUES_UNREAD = "The saved value could not be read, so this field is not locked here. A change is still checked after the save.";
  var SAVED = Object.create(null);   /* field => the value the page opened with */
  /* REDCap's buttons and links that write this field: the field's name is
     their first argument (an embedded field in the same row has its own) */
  function writesField(onclick, fieldName){
    return new RegExp("(?:radioResetVal|resetSlider|setToday|setNow\\w*)\\(\\s*['\"]" + fieldName + "['\"]").test(onclick);
  }
  /* The rows that hold the field's controls: its own, and the row its input
     sits in when the field is embedded in another's (REDCap moves an embedded
     field's controls into the host row). */
  function rowsOf(fieldName, el){
    var own = document.getElementById ? document.getElementById(fieldName + "-tr") : null;
    var out = own ? [own] : [];
    for(var n = el ? el.parentNode : null, hops = 0; n && hops < 40; n = n.parentNode, hops++){
      if(typeof n.id === "string" && /-tr$/.test(n.id)){ if(n !== own) out.push(n); break; }
    }
    return out;
  }
  /* Whether an enhanced choice belongs to this field's radios: its label (or
     a label inside it) is for one of them, or its comps name the field. */
  function enhancedOf(node, ids, fieldName){
    var labels = [node].concat(node.getElementsByTagName ? [].slice.call(node.getElementsByTagName("label")) : []);
    for(var i = 0; i < labels.length; i++){
      var f = labels[i].getAttribute ? labels[i].getAttribute("for") : null;
      if(f && ids[f] === true) return true;
      var c = labels[i].getAttribute ? (labels[i].getAttribute("comps") || "") : "";
      if(c.split(",")[0] === fieldName) return true;
    }
    return false;
  }
  function lockControls(fieldName, el){
    var radios = document.getElementsByName ? document.getElementsByName(fieldName + "___radio") : [];
    var tag = (el.tagName || "").toLowerCase();
    var rows = rowsOf(fieldName, el);
    try {
      var kinds = ["a", "button"];
      for(var wi = 0; wi < rows.length; wi++) for(var ki = 0; ki < kinds.length; ki++){
        var links = rows[wi].getElementsByTagName ? rows[wi].getElementsByTagName(kinds[ki]) : [];
        for(var li = 0; li < links.length; li++){
          var oc = links[li].getAttribute ? (links[li].getAttribute("onclick") || "") : "";
          if(writesField(oc, fieldName)) links[li].style.display = "none";
        }
      }
    } catch(e){}
    /* what the lock itself makes read-only or disabled is marked, so that
       QRID_cannotEdit, and QRID_fieldLocked through it, tell it from @READONLY */
    if(radios.length){
      var ids = Object.create(null);
      for(var i = 0; i < radios.length; i++){
        if(radios[i].id) ids[radios[i].id] = true;
        if(!radios[i].disabled){ radios[i].disabled = true; radios[i].__qridLockSetDisabled = true; }
      }
      /* REDCap's enhanced radio buttons are labels that click the radio */
      try {
        for(var ri = 0; ri < rows.length; ri++){
          var enh = rows[ri].querySelectorAll ? rows[ri].querySelectorAll(".enhancedchoice, .enhancedchoice_wrapper") : [];
          for(var ei = 0; ei < enh.length; ei++) if(enhancedOf(enh[ei], ids, fieldName)) enh[ei].style.pointerEvents = "none";
        }
      } catch(e){}
    } else if(tag === "select"){
      if(el.setAttribute) el.setAttribute("aria-readonly", "true");
      if(el.style) el.style.pointerEvents = "none";
      /* the autocomplete box may be built after the lock: lockControls runs again at each undo and at save */
      var comp = document.getElementById ? document.getElementById("rc-ac-input_" + fieldName) : null;
      if(comp && !comp.readOnly){ comp.readOnly = true; comp.__qridLockSetRO = true; }
    } else if(!el.readOnly){
      el.readOnly = true;
      el.__qridLockSetRO = true;
    }
    /* REDCap's slider and date picker are jQuery UI widgets, set once per
       field: the picker's "option" call rewrites the box, so it must not run
       again at each undo. The picker is kept from opening, not disabled:
       "disable" sets disabled on the input, which the form then leaves out,
       and REDCap would save the field blank. */
    var jq = typeof window !== "undefined" && window.jQuery;
    lockSlider(fieldName, 0);
    if(jq && el.__qridWidgetsLocked !== true){
      try {
        var dp = jq(el);
        if(dp.hasClass && dp.hasClass("hasDatepicker") && dp.datepicker){
          dp.datepicker("option", "beforeShow", function(){ return false; });
          el.__qridWidgetsLocked = true;
        }
      } catch(e){}
    }
    if(jq){
      try { var tr = jq(el); if(tr.hasClass && tr.hasClass("hasDatepicker") && tr.nextAll) tr.nextAll(".ui-datepicker-trigger").hide(); } catch(e){}
    }
  }
  /* REDCap builds a slider after the page script may have run, and jQuery
     UI refuses "disable" on a slider not built yet: the handle then moved
     under the mouse and the arrow keys while the number box kept the saved
     value. So the lock waits for the slider: it disables it when jQuery UI
     says it was built ("slidecreate") and tries again for ten seconds. */
  function lockSlider(fieldName, tries){
    var jq = typeof window !== "undefined" && window.jQuery;
    if(!jq) return;
    try {
      var sl = jq("#slider-" + fieldName);
      if(!sl.length || !sl.slider) return;
      var widget = document.getElementById ? document.getElementById("slider-" + fieldName) : null;
      if(!widget) return;
      if(!sl.hasClass || !sl.hasClass("ui-slider")){
        if(tries === 0 && widget.__qridSliderWait !== true && sl.on){
          widget.__qridSliderWait = true;
          sl.on("slidecreate", function(){ lockSlider(fieldName, 1); });
        }
        if(tries < 40) setTimeout(function(){ lockSlider(fieldName, tries + 1); }, 250);
        return;
      }
      /* QRID_cannotEdit leaves out what the lock disabled */
      if(widget.__qridLockSetDisabled !== true && !QRID_sliderDisabled(widget)) widget.__qridLockSetDisabled = true;
      if(widget.__qridLockSetDisabled === true) sl.slider("disable");
    } catch(e){}
  }
  /* A slider's number box sits in a narrow cell beside the slider: the note
     goes under the slider's table instead, where it has the row's width. */
  function placeNote(fieldName, msg){
    var sd = document.getElementById ? document.getElementById("slider-" + fieldName) : null;
    for(var n = sd ? sd.parentNode : null, hops = 0; n && hops < 8; n = n.parentNode, hops++){
      if((n.tagName || "").toLowerCase() === "table"){
        if(n.parentNode) n.parentNode.insertBefore(msg, n.nextSibling);
        return;
      }
    }
  }
  /* A dropdown with search shows the chosen option's text in a box of its
     own (rc-ac-input_<field>): it is put back with the value, and once more
     a tick later, because jQuery UI's autocomplete writes the picked text
     into the box after the select's change was handled (WRITEONCE-15). */
  function syncCompanionLater(fieldName, el){
    syncCompanion(fieldName, el);
    if((el.tagName || "").toLowerCase() === "select") setTimeout(function(){ syncCompanion(fieldName, el); }, 0);
  }
  function syncCompanion(fieldName, el){
    if((el.tagName || "").toLowerCase() !== "select" || !document.getElementById) return;
    var ac = document.getElementById("rc-ac-input_" + fieldName);
    if(!ac) return;
    for(var i = 0; i < (el.options || []).length; i++){
      if(el.options[i].value === el.value){
        var t = el.options[i].text;
        if(typeof t === "string" && ac.value !== t) ac.value = t;
        return;
      }
    }
  }
  /* A dropdown whose saved code is no longer a choice shows blank and would
     post blank: give the code back as an option so the value is kept. */
  function keepOption(el, saved){
    if((el.tagName || "").toLowerCase() !== "select" || saved === "" || el.value === saved || !document.createElement) return;
    for(var i = 0; i < (el.options || []).length; i++) if(el.options[i].value === saved) return;
    var o = document.createElement("option");
    o.value = saved;
    o.text = saved;
    if(el.appendChild) el.appendChild(o);
    el.value = saved;
  }
  function attach(fieldName){
    var anchor = QRID_findAnchor(fieldName);
    var el = QRID_returnElement(fieldName);
    if(!anchor || !el || typeof el.value !== "string") return false;
    if(anchor.getAttribute && anchor.getAttribute("data-qrid-bound-o")) return true;   /* per-mode bind marker */
    if(anchor.setAttribute) anchor.setAttribute("data-qrid-bound-o", "1");
    if(QRID_CONFIG.writeonceValuesUnread === true){
      /* nothing known to lock: staff are told, a survey respondent sees nothing */
      if(!QRID_IS_SURVEY){
        var um = QRID_attachMsgRegion(anchor, fieldName, "o");
        um.style.cssText = "display:block;margin:4px 0;padding:4px 8px;border-radius:4px;" +
          "font-size:12px;font-family:inherit;border:1px solid #d6d6d6;background:#f4f4f4;color:#555";
        um.innerHTML = QRID_escapeHtml(VALUES_UNREAD);
      }
      return true;
    }
    UV_LOCKED[fieldName] = true;
    /* the value the server read, sent with the rule: a dropdown whose code is
       no longer a choice shows (and reports) blank */
    var saved = (QRID_CONFIG.writeonceSaved && typeof QRID_CONFIG.writeonceSaved[fieldName] === "string")
      ? QRID_CONFIG.writeonceSaved[fieldName] : el.value;
    keepOption(el, saved);
    SAVED[fieldName] = saved;
    var msg = QRID_attachMsgRegion(anchor, fieldName, "o");
    placeNote(fieldName, msg);
    /* a dropdown with search: the note goes after its search box, which it describes (WRITEONCE-9) */
    QRID_followWidget(el, msg, fieldName);
    var undone = false;
    function show(){
      msg.style.cssText = "display:block;margin:4px 0;padding:4px 8px;border-radius:4px;" +
        "font-size:12px;font-family:inherit;border:1px solid #d6d6d6;background:#f4f4f4;color:#555";
      msg.innerHTML = "&#128274; " + (QRID_ruleHtml(V, "message") || QRID_escapeHtml(NOTE)) +
        (QRID_CONFIG.writeonceRolesUnread === true ? " " + QRID_escapeHtml(UNREAD) : "") +
        (QRID_CONFIG.writeonceRoleGone === true && !QRID_IS_SURVEY ? " " + QRID_escapeHtml(GONE) : "") +
        (undone ? ' <span style="opacity:.8">' + QRID_escapeHtml("A change was undone.") + "</span>" : "");
    }
    /* Put the saved value back; false when the page cannot (its option is
       gone). announced: an event told of the change. A value emptied with no
       event is put back still (WON-4). One REDCap's branching empties again
       while an announced change is put back is emptied with no event, so the
       watch on the field (the poll) puts it back still at its next turn. */
    function restore(announced){
      lockControls(fieldName, el);
      QRID_followWidget(el, msg, fieldName);
      if(el.value === saved){ syncCompanionLater(fieldName, el); return true; }
      var still = announced !== true && el.value === "";
      try { QRID_writeReturned(fieldName, saved, !still, true, null, still); } catch(e){}
      if(el.value !== saved) return false;
      syncCompanionLater(fieldName, el);
      undone = true;
      show();
      return true;
    }
    var GITEM = { __qridInvalid: false, __qridBlockMode: "off", __qridLock: true,
                  __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(anchor, fieldName), __qridLabelEl: anchor,
                  readOnly: false, disabled: false,
                  focus: function(){ try { QRID_focusTarget(anchor, fieldName).focus(); } catch(e){} },
                  __qridRecheck: function(){
                    var ok = restore();
                    GITEM.__qridInvalid = !ok;
                    GITEM.__qridBlockMode = ok ? "off" : "hard";
                  } };
    QRID_registerBlocker(GITEM, fieldName, "off", "writeonce");
    lockControls(fieldName, el);
    if(el.addEventListener){
      el.addEventListener("input", function(){ restore(true); });
      el.addEventListener("change", function(){ restore(true); });
    }

    /* a change no event announces (jQuery, a script, the Today button) */
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(function(){ restore(); });
    show();
    return true;
  }
  (QRID_CONFIG.writeonceValuesUnread === true ? [] : (QRID_CONFIG.fields || [])).forEach(function(f){
    QRID_registerValidator(f, { type: "writeonce", mode: { writeonce: true, configError: configError },
      test: function(){
        if(configError || SAVED[f] === undefined) return null;
        var el = QRID_returnElement(f);
        return el ? el.value === SAVED[f] : null;
      } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- a reason for a broken rule (@UVJUSTIFY) -------------------------------
   The field's rules of a mode a reason stands for (php/modes.json "justify",
   QRID_JUSTIFY_OF_MODE) stop holding the save once the reason field holds a
   reason: text that is not blank and not a Missing Data Code
   (QRID_reasonGiven, twin of Logic::reasonGiven). Until then the save
   message names the reason field ("or give a reason in"), and a note under
   the field asks for one while such a rule holds or asks, by the save
   guard's own test (QRID_itemHolds), so a field the person cannot change or
   see gets no note. The note follows the reason field, every change of the
   field's other modes (QRID_setModeState) and REDCap's branching. A reason
   never adds a hold: a rule with blockSave "off" still only warns, a lookup
   still on its way still makes the save wait a short while, and a locked write-once field stays
   locked. A reason field on another survey page never reaches here: the
   server refuses that pair (justifyAcrossPages, JUS-5). A reason field
   the person cannot see gives no reason: its row hidden by branching logic,
   or, for a field embedded in another's label, the row it sits in now
   (QRID_fieldHidden, the guard's own test). Fields of every type are found
   as the other factories find them (QRID_fieldAnchor), a checkbox by its
   options. The audit and the scan mark the findings the same way
   (UniversalValidator::markJustified).
   A reason stands for the value it was saved with (JUS-1). The page keeps
   the reason and each field's value as it opened. While the reason is the
   saved one, it releases nothing for a field whose value was changed on
   this page, nor for a field the server names in justifyStale (its saved
   reason is older than its saved value, UniversalValidator::pageJustify):
   the note and the save message then ask for a new reason. A reason changed
   on this page stands for every field it is paired with. This is what
   REDCap's log will show after the save, which the audit and the scan read
   (reasonOlderThanValue): REDCap logs a field only when a save changes it,
   so values compare as REDCap stores them, PHP's trim() set taken off both
   ends. A checkbox field reads as one unchanged value here, as the log
   reader shows no save of it.
   tests/justify_dom_js.cjs locks this contract. */
function QRIDJustifyInit(QRID_CONFIG){
  var configError = QRID_CONFIG.configErrorOverride || "";
  var reason = typeof QRID_CONFIG.justifyReason === "string" ? QRID_CONFIG.justifyReason : "";
  var V = { message: (typeof QRID_CONFIG.message === "string") ? QRID_CONFIG.message : "",
            i18n: (QRID_CONFIG.i18n && typeof QRID_CONFIG.i18n === "object") ? QRID_CONFIG.i18n : null };
  var NOTE = "Fix this value, or say why it is right in \u201C{reason}\u201D.";
  var NOTE_STALE = "The reason in \u201C{reason}\u201D was given for an earlier value. Fix this value, or change the reason to say why this value is right.";
  /* a field that was blank as the page opened had no earlier value: a reason
     it shares with another field was written before this value (JUSTIFY-7) */
  var NOTE_FIRST = "The reason in \u201C{reason}\u201D was saved before this value was entered. Fix this value, or change the reason so that it also says why this value is right.";
  if(!configError && !/^[a-z][a-z0-9_]*$/.test(reason)) configError = "@UVJUSTIFY needs the field that holds the reason.";
  /* the fields whose saved reason is older than their saved value (JUS-1) */
  var staleSaved = Object.create(null);
  (Array.isArray(QRID_CONFIG.justifyStale) ? QRID_CONFIG.justifyStale : []).forEach(function(f){
    if(typeof f === "string") staleSaved[f] = true;
  });
  /* the reason and each field's value as the page opened, taken as each is bound */
  var opened = { reason: null, values: Object.create(null) };
  function stored(v){ return String(v == null ? "" : v).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, ""); }
  function given(){
    var anc = QRID_fieldAnchor(reason);
    if(anc && QRID_fieldHidden(anc.el)) return false;
    return QRID_reasonGiven(QRID_WHEN.readRef(reason, null));
  }
  /* Whether the reason now in the box was written for an earlier value of
     fieldName: it is the reason the page opened with, and the field's value
     was changed here or was already newer than it when the page opened. */
  function staleFor(fieldName){
    if(opened.reason === null || !QRID_reasonGiven(opened.reason)) return false;
    if(stored(QRID_WHEN.readRef(reason, null)) !== stored(opened.reason)) return false;
    if(staleSaved[fieldName] === true) return true;
    return fieldName in opened.values && stored(QRID_WHEN.readRef(fieldName, null)) !== opened.values[fieldName];
  }
  function label(){
    var a = QRID_fieldAnchor(reason);
    return a ? QRID_fieldLabel(a.el, reason) : reason;
  }
  function attach(fieldName){
    var found = QRID_fieldAnchor(fieldName);
    var source = QRID_fieldAnchor(reason);
    if(!found || !source) return false;
    var anchor = found.el;
    if(anchor.getAttribute && anchor.getAttribute("data-qrid-bound-j")) return true;   /* per-mode bind marker */
    if(anchor.setAttribute) anchor.setAttribute("data-qrid-bound-j", "1");
    var msg = QRID_attachFieldRegion(found, fieldName, "j");
    if(opened.reason === null) opened.reason = QRID_WHEN.readRef(reason, null);
    opened.values[fieldName] = stored(QRID_WHEN.readRef(fieldName, null));
    function stale(){ return given() && staleFor(fieldName); }
    function stands(){ return given() && !staleFor(fieldName); }
    function refresh(){
      /* an autocomplete dropdown's text box may render after the bind */
      QRID_followWidget(anchor, msg, fieldName);
      var holds = false;
      for(var i = 0; i < UV_guard.items.length; i++){
        var el = UV_guard.items[i];
        /* the save guard's own test (QRID_itemHolds): no note under a field
           the person cannot change or see, as it never holds the save */
        if(el.__qridFieldName === fieldName && QRID_JUSTIFY_OF_MODE[el.__qridMode] === true
           && QRID_guardSpeaks(el) && QRID_itemHolds(el)){ holds = true; break; }
      }
      if(!holds || stands()){ msg.style.display = "none"; msg.innerHTML = ""; return; }
      msg.style.cssText = "display:block;margin:4px 0;padding:4px 8px;border-radius:4px;" +
        "font-size:12px;font-family:inherit;border:1px solid #d9c7a3;background:#fdf6e7;color:#6b4e16";
      /* a function, so a label holding "$&" or "$$" is not read as a pattern.
         A reason written for an earlier value gets its own words: the rule's
         message asks for a reason the person sees already written. */
      var first = staleSaved[fieldName] !== true && opened.values[fieldName] === "";
      msg.innerHTML = stale() ? QRID_escapeHtml((first ? NOTE_FIRST : NOTE_STALE).replace("{reason}", function(){ return label(); }))
        : (QRID_ruleHtml(V, "message") || QRID_escapeHtml(NOTE.replace("{reason}", function(){ return label(); })));
    }
    var queued = false;
    function later(){
      if(queued) return;
      queued = true;
      setTimeout(function(){ queued = false; refresh(); }, 0);
    }
    UV_JUSTIFY[fieldName] = { reason: reason, given: stands, stale: stale, label: label, later: later };
    if(source.el.addEventListener){
      source.el.addEventListener("input", later);
      source.el.addEventListener("change", later);
    }
    /* a change no event announces (a radio's hidden mirror, a script) */
    var watch = QRID_WHEN.gateFor("[" + reason + "]<>''", null);
    if(watch) watch.onChange(later);
    /* REDCap's doBranching() shows and hides rows with no event: a hidden
       reason row gives no reason, and a hidden field holds nothing */
    QRID_onBranching(later);
    later();
    return true;
  }
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- confirm (@UVCONFIRM) -------------------------------------------------
   Double entry of one value. The tag sits on the field where the value is
   typed a second time and names the field of the first entry ("of"). Once
   the first holds a value the second does not match, the first is hidden
   (QRID_confirmMask: its type is never changed, so REDCap's validation, date
   picker and branching keep working) with a Show button beside it, so the
   second is typed from the source and not read off the first. A second typed
   before the first is hidden the same way while the first is blank. A first
   that holds a Missing Data Code is never hidden. Paste, drop and the
   browser's suggested text in the second are refused while the first holds a
   value, unless "paste" is "allow". Copy, cut and drag out of either entry
   are refused while the pair is not confirmed, whatever "paste" says. The
   verdict is given when the second is left (change, blur) or at save, never
   while it is typed. A match shows the first again and a tick; a difference
   keeps it hidden and holds the save per blockSave, hard unless the tag says
   otherwise (the parser writes it). Changing the first after a match hides
   it again. The module never changes either value. The pair is compared by
   QRID_confirmVerdict, the twin of Logic::confirmVerdict;
   UniversalValidator::findingsConfirm is the server twin, and
   tests/confirm_dom_js.cjs locks this contract. */
var QRID_CONFIRM_TEXT = {
  hint: "Type “{label}” again here, from the source. The first entry is hidden until the two match.",
  noFirst: "Type the first entry in “{label}” too, from the source, or empty this box. This entry is hidden until the two match.",
  differ: "The two entries differ. Check the source and type the second one again.",
  again: "If they keep differing, check the source document: the first entry may be the wrong one.",
  match: "The two entries match.",
  unseen: "They look the same, but one holds a character that cannot be seen, or a letter put together in another way. Empty both boxes and type them.",
  noPaste: "Paste and suggested text are turned off here: type the value.",
  noPasteFirst: "This entry was pasted or filled in by the browser, so paste and suggested text are turned off in “{label}”: type it.",
  noCopy: "Copy is turned off until the two entries match.",
  viewMissing: "This value was not typed a second time.",
  viewNoFirst: "This entry has no first entry in “{label}”.",
  viewDiffer: "The two entries differ.",
  hidden: "Hidden, so that the next box is typed without looking at this one.",
  hiddenSecond: "Hidden, so that the first entry is typed without looking at this one.",
  show: "Show", hide: "Hide"
};
/* A respondent types what they know: there is no source document to check. */
if(QRID_IS_SURVEY){
  QRID_CONFIRM_TEXT.hint = "Type “{label}” again here. The first entry is hidden until the two match.";
  QRID_CONFIRM_TEXT.noFirst = "Type “{label}” above too, or empty this box. This entry is hidden until the two match.";
  QRID_CONFIRM_TEXT.differ = "The two entries differ. Type the second one again.";
  QRID_CONFIRM_TEXT.again = "If they keep differing, the first entry may be the wrong one: type that one again too.";
}
/* Whether the browser's autofill wrote the box's text. Assistive software
   that sets a box's value also sends an input event with no inputType, and
   leaves this mark off. */
function QRID_autofilled(el){
  if(!el || typeof el.matches !== "function") return false;
  var marks = [":autofill", ":-webkit-autofill"];
  for(var i = 0; i < marks.length; i++){ try { if(el.matches(marks[i])) return true; } catch(x){} }
  return false;
}
/* Whether two entries that differ look alike on the screen: equal once the
   characters nobody sees are out, every space is the plain one and each
   letter is built in one way (NFC). It words the line; the verdict stays
   QRID_confirmVerdict's, as on the server. */
function QRID_confirmLooksSame(spec, a, b){
  function plain(v){
    v = String(v).replace(/[\u00AD\u200B-\u200F\u202A-\u202E\u2060-\u2064\u2066-\u2069\uFEFF]/g, "")
      .replace(/[\u00A0\u1680\u2000-\u200A\u202F\u205F\u3000]/g, " ");
    return typeof v.normalize === "function" ? v.normalize("NFC") : v;
  }
  return QRID_confirmKey(spec, plain(a)) === QRID_confirmKey(spec, plain(b));
}
/* After this many differing verdicts in a row the message adds "again". */
var QRID_CONFIRM_AGAIN_AFTER = 3;
/* Whether the browser hides an input's text with -webkit-text-security. */
function QRID_textSecurityNative(){
  try {
    return typeof CSS !== "undefined" && !!CSS && typeof CSS.supports === "function" && CSS.supports("-webkit-text-security", "disc") === true;
  } catch(e){ return false; }
}
/* The element's inline style value and priority for property p, to put back. */
function QRID_styleGet(el, p){
  var s = el.style;
  if(!s) return null;
  if(typeof s.getPropertyValue === "function") return { v: s.getPropertyValue(p), pr: typeof s.getPropertyPriority === "function" ? s.getPropertyPriority(p) : "" };
  var k = QRID_styleKey(p);
  return { v: s[k] === undefined ? "" : s[k], pr: "" };
}
/* The style object's key for property p, where it has no setProperty:
   "-webkit-text-security" is webkitTextSecurity, "caret-color" caretColor. */
function QRID_styleKey(p){
  return p.replace(/^-/, "").replace(/-([a-z])/g, function(_m, c){ return c.toUpperCase(); });
}
function QRID_styleSet(el, p, v, pr){
  var s = el.style;
  if(!s) return;
  if(typeof s.setProperty === "function"){
    if(v === "" && typeof s.removeProperty === "function") s.removeProperty(p);
    else s.setProperty(p, v, pr || "");
    return;
  }
  s[QRID_styleKey(p)] = v;
}
/* Writes a region's text and style only when one of them changed since this
   function last wrote it: a live region written again with the same text is
   read out again. */
function QRID_confirmPut(el, html, css){
  if(el.__qridPutCss !== css){ el.style.cssText = css; el.__qridPutCss = css; }
  if(el.__qridPutHtml !== html){ el.innerHTML = html; el.__qridPutHtml = html; }
}
/* Sets attribute k of el to v while any holder ("who") asks for it, and puts
   the element's own value, or its absence, back once none does. The paste
   refusal and a mask can both ask for autocomplete="off" on one box. */
function QRID_attrHold(el, k, v, who, on){
  if(!el || typeof el.getAttribute !== "function" || typeof el.setAttribute !== "function") return;
  var all = el.__qridAttrHold || (el.__qridAttrHold = {}), h = all[k];
  if(!h){
    if(!on) return;
    h = all[k] = { own: el.getAttribute(k), by: {} };
  }
  if(on) h.by[who] = true;
  else delete h.by[who];
  var held = false;
  for(var x in h.by){ if(Object.prototype.hasOwnProperty.call(h.by, x)) held = true; }
  if(held){
    if(el.getAttribute(k) !== v) el.setAttribute(k, v);
    return;
  }
  delete all[k];
  if(h.own !== null && h.own !== undefined) el.setAttribute(k, h.own);
  else if(typeof el.removeAttribute === "function") el.removeAttribute(k);
}
/* The masks that hide now, each with the function that hides what REDCap
   draws later (a label drawn again, a row it shows): one MutationObserver
   for them all, observing only while one of them hides. */
var QRID_CONFIRM_VEILS = { list: [], mo: null, piped: null };   /* piped: the page's piped values, during one look */
/* Every place where REDCap shows a piped value now. */
function QRID_confirmPiped(){
  return document.querySelectorAll ? document.querySelectorAll(".piping_receiver") : [];
}
function QRID_confirmVeil(fn, on){
  var S = QRID_CONFIRM_VEILS, i = S.list.indexOf(fn);
  if(on && i < 0) S.list.push(fn);
  if(!on && i >= 0) S.list.splice(i, 1);
  if(S.list.length && !S.mo && typeof MutationObserver !== "undefined" && document.body){
    S.mo = new MutationObserver(function(){
      var fns = S.list.slice();
      /* one search of the page serves every mask (CONFIRM-14) */
      S.piped = QRID_confirmPiped();
      for(var k = 0; k < fns.length; k++){ try { fns[k](); } catch(e){} }
      S.piped = null;
    });
    S.mo.observe(document.body, { childList: true, subtree: true });
  } else if(!S.list.length && S.mo){
    S.mo.disconnect();
    S.mo = null;
  }
}
/* A fallback mask makes the text transparent, and the browser paints selected
   text in its own colours: one style sheet for every mask makes the selection
   transparent too, on a box marked data-uv-confirm-masked. Two rules, as a
   browser drops a whole rule whose selector it does not know. */
var QRID_CONFIRM_SELECTION = false;
function QRID_confirmSelectionStyle(){
  if(QRID_CONFIRM_SELECTION || !document.createElement) return;
  var host = document.head || document.body;
  if(!host || typeof host.appendChild !== "function") return;
  var s = document.createElement("style");
  if(s.setAttribute) s.setAttribute("data-uv-confirm-selection", "1");
  s.textContent = "[data-uv-confirm-masked]::selection{color:transparent;background:transparent}\n" +
    "[data-uv-confirm-masked]::-moz-selection{color:transparent;background:transparent}";
  host.appendChild(s);
  QRID_CONFIRM_SELECTION = true;
}
/* The mask of one entry: hides its text without changing its type, with
   -webkit-text-security where the browser has it, else by making the text
   transparent and laying a row of dots over the box (an element in the
   page's body, placed over the box, not wrapped around it, so REDCap's
   layout and scripts see the same field). A Show button after the input
   shows the text while pressed; a new value presses it off. A note after the
   button tells a screen reader why the field is hidden (aria-describedby; it
   is not a live region). While the text is hidden the box asks for no
   suggested text and no autocomplete, and what shows the value elsewhere is
   hidden too: REDCap's live piping of the field (span.piping_receiver with
   class piperec-<event>-<field>, a suffix such as -label allowed), and the
   boxes and piping of opts.echo, the fields REDCap works out from this one.
   What REDCap draws later is hidden as it comes (QRID_confirmVeil).
   opts.note is the note's text. opts.textless: a @PASSWORDMASK box, whose
   text REDCap hides already; only the piping and the echo are hidden, with
   no Show button (it would undo what the designer asked for) and no note.
   One per input: asked twice it returns the same mask. */
function QRID_confirmMask(el, fieldName, opts){
  if(el.__qridConfirmMask) return el.__qridConfirmMask;
  opts = opts || {};
  var T = QRID_CONFIRM_TEXT;
  var textless = opts.textless === true, native = QRID_textSecurityNative();
  var on = false, peek = false, peekAt = "", hiding = false;
  var overlay = null, saved = null, covered = [];
  function names_(given){
    var out = [];
    for(var gi = 0; gi < (Array.isArray(given) ? given.length : 0); gi++){
      var g = given[gi];
      if(typeof g === "string" && /^[a-z][a-z0-9_]*$/.test(g) && g !== fieldName && out.indexOf(g) < 0) out.push(g);
    }
    return out;
  }
  /* hints: the fields whose @PLACEHOLDER, or a dropdown whose choices, pipe
     this one. The person types or chooses in them, so only the grey text or
     the text of the choice that shows the value is taken away, not the box
     (CONFIRM-9, CONFIRM-16). */
  var echo = names_(opts.echo), hints = names_(opts.hints);
  /* compiled once, not at each look */
  var names = [fieldName].concat(echo).map(function(f){ return String(f).replace(/[.*+?^${}()|[\]\\]/g, "\\$&"); });
  var PIPED = new RegExp("(?:^|\\s)piperec-[^\\s]*-(?:" + names.join("|") + ")(?:-[a-z]+)?(?:\\s|$)");
  var btn = null, note = null;
  if(!textless){
    btn = document.createElement("button");
    btn.setAttribute("type", "button");
    btn.setAttribute("data-uv-confirm-show", fieldName);
    btn.setAttribute("aria-pressed", "false");
    if(el.id) btn.setAttribute("aria-controls", el.id);
    /* 24 px at least, for a finger (WCAG 2.2, 2.5.8) */
    btn.style.cssText = "display:none;margin-left:6px;padding:1px 8px;min-width:24px;min-height:24px;font-size:12px;font-family:inherit;cursor:pointer";
    btn.innerHTML = QRID_escapeHtml(T.show);
    btn.__qridWord = T.show;
    if(el.parentNode) el.parentNode.insertBefore(btn, el.nextSibling);
    /* the note sits after the button: an input, then Show, then the note */
    note = document.createElement("div");
    note.id = QRID_msgId(fieldName) + "-vh";
    note.style.display = "none";
    if(btn.parentNode) btn.parentNode.insertBefore(note, btn.nextSibling);
    if(el.setAttribute && el.getAttribute){
      var desc = el.getAttribute("aria-describedby") || "";
      if((desc ? desc.split(/\s+/) : []).indexOf(note.id) < 0) el.setAttribute("aria-describedby", desc ? desc + " " + note.id : note.id);
    }
  }
  function value(){ return String(el.value == null ? "" : el.value); }
  /* what shows the value elsewhere on the page now */
  function cover(){
    var out = [], i;
    var all = QRID_CONFIRM_VEILS.piped || QRID_confirmPiped();
    for(i = 0; i < all.length; i++) if(PIPED.test(" " + (all[i].className || "") + " ")) out.push(all[i]);
    for(i = 0; i < echo.length; i++){
      var box = QRID_findAnchor(echo[i]);
      if(box && QRID_typedAnchor(box, echo[i])) out.push(box);
    }
    return out;
  }
  /* hides it while the text is hidden, and puts back what it hid after */
  function veil(){
    var now = hiding ? cover() : [], i;
    for(i = 0; i < covered.length; i++){
      if(now.indexOf(covered[i]) < 0) covered[i].style.visibility = covered[i].__qridVis || "";
    }
    for(i = 0; i < now.length; i++){
      if(covered.indexOf(now[i]) < 0) now[i].__qridVis = now[i].style.visibility || "";
      if(now[i].style.visibility !== "hidden") now[i].style.visibility = "hidden";
    }
    covered = now;
    for(i = 0; i < hints.length; i++){
      var h = QRID_findAnchor(hints[i]);
      if(h && String(h.tagName || "").toLowerCase() === "select") choices(h);
      else QRID_attrHold(h, "placeholder", "", "mask " + fieldName, hiding);
    }
    /* a line that came or went above the box moved it: the dots go along */
    if(overlay && hiding) place();
  }
  /* REDCap writes a piped value into a dropdown's choices a moment after the
     box is left: each choice that holds the hidden value, or a value worked
     out from it, shows dots instead while it hides. A choice REDCap wrote
     again in the meantime is left as REDCap wrote it. */
  var CHOICE_DOTS = "\u2022\u2022\u2022\u2022\u2022\u2022";
  function choices(sel){
    var vals = [], i, k, o, t;
    if(hiding){
      vals.push(value().trim());
      for(i = 0; i < echo.length; i++){ var b = QRID_findAnchor(echo[i]); if(b && typeof b.value === "string") vals.push(b.value.trim()); }
    }
    var opts = sel.options || [];
    for(i = 0; i < opts.length; i++){
      o = opts[i];
      if(o.__qridDots && !hiding){
        if(o.text === CHOICE_DOTS) o.text = o.__qridDots;
        o.__qridDots = null;
        continue;
      }
      if(!hiding || o.value === "" || (o.__qridDots && o.text === CHOICE_DOTS)) continue;
      t = String(o.text || "");
      for(k = 0; k < vals.length; k++){
        if(vals[k] !== "" && t.indexOf(vals[k]) >= 0){ o.__qridDots = t; o.text = CHOICE_DOTS; break; }
      }
    }
  }
  function dots(){
    var v = value(), n = 0;
    for(var i = 0; i < v.length; i++){ var c = v.charCodeAt(i); if(c < 0xDC00 || c > 0xDFFF) n++; }
    return new Array(n + 1).join("•");
  }
  function place(){
    if(!overlay || !hiding) return;
    var r = el.getBoundingClientRect ? el.getBoundingClientRect() : null;
    if(!r || (!r.width && !r.height)){ overlay.style.display = "none"; return; }
    var w = typeof window !== "undefined" ? window : {};
    var cs = (w.getComputedStyle ? w.getComputedStyle(el) : null) || {};
    var px = function(v){ var n = parseFloat(v); return isFinite(n) ? n : 0; };
    overlay.style.display = "block";
    overlay.style.left = (r.left + (w.pageXOffset || 0) + px(cs.borderLeftWidth) + px(cs.paddingLeft)) + "px";
    overlay.style.top = (r.top + (w.pageYOffset || 0)) + "px";
    overlay.style.width = Math.max(0, r.width - px(cs.borderLeftWidth) - px(cs.paddingLeft) - px(cs.borderRightWidth) - px(cs.paddingRight)) + "px";
    overlay.style.height = r.height + "px";
    overlay.style.lineHeight = r.height + "px";
    if(cs.fontSize) overlay.style.fontSize = cs.fontSize;
    overlay.textContent = dots();
  }
  /* the dots follow the box only while they show */
  function follow(add){
    var m = add ? "addEventListener" : "removeEventListener";
    if(typeof el[m] === "function"){ el[m]("input", place); el[m]("focus", place); el[m]("blur", place); }
    var w = typeof window !== "undefined" ? window : null;
    if(w && typeof w[m] === "function"){ w[m]("resize", place); w[m]("scroll", place, true); }
  }
  /* the fallback: transparent text under a row of dots */
  function fallback(hide){
    if(hide){
      saved = { color: QRID_styleGet(el, "color"), caret: QRID_styleGet(el, "caret-color") };
      var w = typeof window !== "undefined" ? window : {};
      var cs = (w.getComputedStyle ? w.getComputedStyle(el) : null) || {};
      QRID_styleSet(el, "caret-color", cs.color || "#000", "important");
      QRID_styleSet(el, "color", "transparent", "important");
      if(el.setAttribute) el.setAttribute("data-uv-confirm-masked", "1");
      QRID_confirmSelectionStyle();
      if(!overlay){
        overlay = document.createElement("span");
        overlay.setAttribute("aria-hidden", "true");
        overlay.setAttribute("data-uv-confirm-dots", fieldName);
        overlay.style.cssText = "position:absolute;pointer-events:none;overflow:hidden;white-space:pre;z-index:3;color:#333;letter-spacing:1px";
        (document.body || el.parentNode).appendChild(overlay);
      }
      follow(true);
      place();
      return;
    }
    follow(false);
    if(saved){
      QRID_styleSet(el, "color", saved.color ? saved.color.v : "", saved.color ? saved.color.pr : "");
      QRID_styleSet(el, "caret-color", saved.caret ? saved.caret.v : "", saved.caret ? saved.caret.pr : "");
      saved = null;
    }
    if(el.removeAttribute) el.removeAttribute("data-uv-confirm-masked");
    if(overlay){ overlay.style.display = "none"; overlay.textContent = ""; }
  }
  function attr(e, k, v){ if(e.getAttribute(k) !== v) e.setAttribute(k, v); }
  function apply(){
    /* Show stays pressed only for the value it showed */
    if(peek && value() !== peekAt) peek = false;
    var hide = on && !peek, was = hiding;
    hiding = hide;
    if(!textless){
      if(hide !== was){
        if(native) QRID_styleSet(el, "-webkit-text-security", hide ? "disc" : "", "");
        else fallback(hide);
        QRID_attrHold(el, "spellcheck", "false", "mask", hide);
        QRID_attrHold(el, "autocomplete", "off", "mask", hide);
      } else if(hide) place();
      btn.style.display = on ? "inline-block" : "none";
      attr(btn, "aria-pressed", peek ? "true" : "false");
      var word = peek ? T.hide : T.show;
      if(btn.__qridWord !== word){ btn.innerHTML = QRID_escapeHtml(word); btn.__qridWord = word; }
      if(on) attr(btn, "aria-label", word + " " + QRID_fieldLabel(el, fieldName));
      /* an aria-describedby target is read even while it is hidden: empty it */
      QRID_confirmPut(note, on ? QRID_escapeHtml(opts.note || T.hidden) : "",
        on ? "display:block;margin:2px 0;font-size:12px;font-family:inherit;color:#555" : "display:none");
    }
    /* what REDCap draws while it hides, the observer tells (QRID_confirmVeil) */
    if(hide !== was){ QRID_confirmVeil(veil, hide); veil(); }
    else if(hide && typeof MutationObserver === "undefined") veil();
  }
  if(btn) btn.addEventListener("click", function(e){
    if(e && e.preventDefault) e.preventDefault();
    if(!on) return;
    peek = !peek;
    peekAt = value();
    apply();
  });
  if(el.addEventListener) el.addEventListener("input", function(){ if(peek && value() !== peekAt) apply(); });
  var mask = {
    set: function(hide){
      hide = !!hide;
      if(hide !== on){ on = hide; if(!on) peek = false; }
      apply();
    },
    on: function(){ return on; },
    peeking: function(){ return peek; },
    hiding: function(){ return hiding; },
    native: native,
    button: btn, note: note
  };
  el.__qridConfirmMask = mask;
  return mask;
}
function QRIDConfirmInit(QRID_CONFIG){
  var T = QRID_CONFIRM_TEXT;
  var LINE = { ok: "#b9dfc0;background:#eef8f0;color:#1e6b31", info: "#c9dbf5;background:#eef3fb;color:#3a567f",
               bad: "#e0b4b0;background:#fbeceb;color:#c62828" };
  /* a line of the region, kind "ok" | "info" | "bad" */
  function line(kind, html){
    return { css: "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " + LINE[kind], html: html };
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "hard";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    var of = (Array.isArray(cfg.confirmOf) && typeof cfg.confirmOf[0] === "string") ? cfg.confirmOf[0] : "";
    if(!configError && !/^[a-z][a-z0-9_]*$/.test(of)) configError = "@UVCONFIRM needs the field whose value this field types again.";
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
    var DEFERRED = !configError && !!cfg.deferred;
    if(DEFERRED) BLOCK = "off";
    /* the fields REDCap works out from the first entry (the dictionary hook
       writes them): hidden with it */
    function list(k){ return (Array.isArray(cfg[k]) ? cfg[k] : []).filter(function(f){ return typeof f === "string" && /^[a-z][a-z0-9_]*$/.test(f); }); }
    return { configError: configError, gate: GATE, blockSave: BLOCK, of: of,
             spec: { mark: (cfg.confirmMark === "point" || cfg.confirmMark === "comma") ? cfg.confirmMark : null,
                     caseSensitive: cfg.caseSensitive === true, digits: cfg.confirmCompare === "digits" },
             paste: cfg.confirmPaste === "allow" ? "allow" : "refuse",
             /* of the first entry, of the second, and the placeholders that pipe the first */
             echo: list("confirmEcho"), echoSecond: list("confirmEchoSecond"), hints: list("confirmHint"),
             deferred: DEFERRED,
             deferredWhy: (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             mode: { confirm: true } };
  }
  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var OF = VS.all.length ? VS.all[0].of : "";
  var ANY_BLOCK = VS.firstBlock !== "off";
  var ANY_REFUSE = false, ECHO = [], ECHO_SECOND = [], HINTS = [];
  for(var vi = 0; vi < VS.all.length; vi++){
    if(VS.all[vi].paste === "refuse") ANY_REFUSE = true;
    ECHO = ECHO.concat(VS.all[vi].echo);
    ECHO_SECOND = ECHO_SECOND.concat(VS.all[vi].echoSecond);
    HINTS = HINTS.concat(VS.all[vi].hints);
  }
  /* a form this person may only read, or a locked one (the server says so) */
  var READ_ONLY = !!(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.formReadOnly === true);
  /* an entry as QRID_confirmVerdict reads it: a checkbox map or a boolean is blank */
  function asEntry(v){ return (typeof v === "string" || typeof v === "number") ? String(v) : ""; }
  /* Whether the rule refuses paste now. The one variant that applies, if it
     is not deferred, decides. With none, a branch conflict or a deferral, any
     variant that refuses does: a "when" the person answers must not lift the
     refusal (WG-3). Never on a configuration error. */
  function pastePolicy(act){
    if(configError) return false;
    if(act.length === 1 && !act[0].deferred) return act[0].paste === "refuse";
    return ANY_REFUSE;
  }

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    var first = QRID_findAnchor(OF);
    if(!input || !first) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-v")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-v", "1");
    /* two Text fields (the server refuses any other pair): nothing to bind */
    if((input.tagName || "").toLowerCase() !== "input" || (first.tagName || "").toLowerCase() !== "input") return true;
    var msg = QRID_attachMsgRegion(input, fieldName, "v");
    /* REDCap's @PASSWORDMASK draws a box as a password box: its text is
       hidden already, so its mask hides only its piping and echo */
    function textless(el){ return String(el.type || "").toLowerCase() === "password"; }
    var maskA = QRID_confirmMask(first, OF, { echo: ECHO, hints: HINTS, note: T.hidden, textless: textless(first) });
    var maskB = QRID_confirmMask(input, fieldName, { echo: ECHO_SECOND, note: T.hiddenSecond, textless: textless(input) });
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off", __qridType: QRID_CONFIG.type,
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                /* REDCap's Missing Data Code menu makes the box read-only: a
                   code there must still match the first (QRID_itemOpen) */
                __qridHoldCoded: true,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} },
                /* re-judged at save: the second may have been typed and never left */
                __qridRecheck: function(){ check("save"); } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "confirm");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    function masks(a, b){ maskA.set(a); maskB.set(b); }
    function readFirst(){ return QRID_WHEN.readRef(OF, null); }
    function readSecond(){ return QRID_WHEN.readRef(fieldName, null); }
    /* the first holds a value to confirm: not blank and no Missing Data Code */
    function holds(a){ var s = asEntry(a); return !QRID_isBlank(s) && !QRID_codeIn(s, QRID_MISSING_CODES); }
    var misses = 0;                     /* differing verdicts in a row, as the second was left */
    var judged = asEntry(readSecond());  /* the second as loaded or as last left: leaving it unchanged is no miss */
    var ticked = false;                 /* the tick is showing */
    var refused = "";                   /* the note of what was refused since the last verdict: a paste, a drop, a copy */
    var undone = null;                  /* the pair as an autofill taken out again left it: its note stays while the pair does */
    var said = null;                    /* the region's line, that note aside: { css, html }, or null */
    /* The second entry came by paste, drop or the browser while the first was
       blank. Nothing was copied then, so it was let in; the first must be
       typed now, or one clipboard or one profile would fill both
       (CONFIRM-1, CONFIRM-2). Emptying the second ends it. */
    var untyped = false;
    var wasFirst = asEntry(readFirst()), wasSecond = asEntry(readSecond());   /* each box before its next input event */
    function both(a, b){ return asEntry(a) + "\x1f" + asEntry(b); }
    /* nobody can type here: the saved values are shown, and said of, as they are (CONFIRM-4) */
    function viewing(){ return READ_ONLY || (first.disabled === true && input.disabled === true); }
    function show(){
      var note = QRID_escapeHtml(refused);
      if(said) QRID_confirmPut(msg, said.html + (refused ? " " + note : ""), said.css);
      else if(refused) QRID_confirmPut(msg, note, line("info", "").css);
      else QRID_confirmPut(msg, "", "display:none");
    }
    function quiet(){ said = null; QRID_setModeState(input, "v", null); setGuard(false); ticked = false; }
    function label(){ return QRID_fieldLabel(first, OF); }
    /* why: "load", "first" (the first was left), "second" (the second was
       left: the only verdict that counts toward "again"), "save", "watch" */
    function check(why){ judge(why); show(); }
    function judge(why){
      var act = QRID_activeVariants(VS);
      var a = readFirst(), b = readSecond();
      /* a refused paste's note lasts until the next verdict. The browser
         leaves a box it filled at once, so that note waits for a new value. */
      if(undone === null || undone !== both(a, b) || act.length !== 1 || act[0].deferred){ refused = ""; undone = null; }
      wasFirst = asEntry(a);
      wasSecond = asEntry(b);
      if(QRID_isBlank(wasSecond)) untyped = false;
      /* the browser's offers of text follow the paste rule (PAGE-9), in
         both boxes: a profile filled into both would match untyped */
      QRID_attrHold(input, "autocomplete", "off", "paste", pastePolicy(act));
      QRID_attrHold(first, "autocomplete", "off", "paste", pastePolicy(act));
      QRID_attrHold(input, "spellcheck", "false", "paste", holds(a) && pastePolicy(act));
      if(QRID_fieldHidden(input) || QRID_fieldHidden(first)){ masks(false, false); quiet(); return; }
      if(!act.length){
        masks(false, false);
        quiet();
        said = QRID_ruleDeferralNotice(QRID_CONFIG);
        return;
      }
      if(act.length > 1){                               /* branch conflict: show, never block */
        masks(false, false);
        quiet();
        said = line("bad", QRID_IS_SURVEY
          ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
          : '&#9888; Validation conflict: more than one "when" condition is true for this field right now — "' +
            QRID_escapeHtml(act[0].when) + '" and "' + QRID_escapeHtml(act[1].when) +
            '". The two entries were <b>NOT</b> compared; make the conditions mutually exclusive.');
        return;
      }
      var V = act[0];
      if(V.deferred){
        masks(false, false);
        quiet();
        said = (V.deferredWhy && !QRID_IS_SURVEY) ? QRID_deferralNotice(V.deferredWhy, V.checkedOnSave === true) : null;
        return;
      }
      var verdict = QRID_confirmVerdict(V.spec, a, b);
      if(verdict === "none" || verdict === "match"){
        misses = 0; judged = asEntry(b);
        masks(false, false);
        /* the tick answers an entry the person just left, and stays until
           the pair changes: none for a pair saved equal, nor at save */
        var tick = verdict === "match" && (ticked || why === "first" || why === "second");
        quiet();
        if(tick){
          said = line("ok", "&#10003; " + QRID_escapeHtml(T.match));
          QRID_setModeState(input, "v", "ok");
          ticked = true;
        }
        return;
      }
      ticked = false;
      var firstHolds = holds(a), firstBlank = QRID_isBlank(asEntry(a));
      if(viewing()){
        masks(false, false);
        quiet();
        if(verdict === "differs" && !firstBlank) QRID_setModeState(input, "v", "bad");
        said = verdict === "missing" ? line("info", QRID_escapeHtml(T.viewMissing))
          : firstBlank ? line("info", QRID_escapeHtml(T.viewNoFirst.replace("{label}", function(){ return label(); })))
          : line("bad", "&#10007; " + QRID_escapeHtml(T.viewDiffer));
        return;
      }
      /* the first is hidden while it holds a value, never a code; a second
         typed before the first is hidden while the first is blank (WG-1) */
      masks(firstHolds, firstBlank && !QRID_isBlank(asEntry(b)));
      setGuard(true, V.blockSave);
      /* a miss: the second left with a new value against a first that holds one */
      if(why === "second" && asEntry(b) !== judged){
        judged = asEntry(b);
        if(firstHolds && verdict === "differs") misses++;
      }
      if(verdict === "missing"){
        QRID_setModeState(input, "v", null);
        said = line("info", QRID_escapeHtml(T.hint.replace("{label}", function(){ return label(); })) + V.snapshotNote);
        return;
      }
      if(firstBlank){
        QRID_setModeState(input, "v", null);
        said = line("info", QRID_escapeHtml(T.noFirst.replace("{label}", function(){ return label(); })) + V.snapshotNote);
        return;
      }
      QRID_setModeState(input, "v", "bad");
      said = line("bad", "&#10007; " + (V.message ? QRID_ruleHtml(V, "message") : QRID_escapeHtml(T.differ))
        + (QRID_confirmLooksSame(V.spec, asEntry(a), asEntry(b)) ? " " + QRID_escapeHtml(T.unseen)
          : misses >= QRID_CONFIRM_AGAIN_AFTER ? " " + QRID_escapeHtml(T.again) : "") + V.snapshotNote);
    }
    /* What was refused is said beside the line shown, with no verdict: the
       entry is still being typed (PAGE-5). */
    function refuse(e, note){
      if(e){ e.preventDefault(); undone = null; }
      refused = note;
      show();
    }
    /* Paste, drop and the browser's other insertions of text the person did
       not type are refused while the rule refuses paste (pastePolicy): in the
       second while the first holds a value, and in the first while the second
       holds one that was not typed. Null where they go in: a second entered
       before the first copies nothing. Typing and dictation (insertText) are
       never refused. */
    function refusalIn(el){
      if(!pastePolicy(QRID_activeVariants(VS))) return null;
      if(el === input) return holds(readFirst()) ? T.noPaste : null;
      return untyped && !QRID_isBlank(asEntry(readSecond())) ? T.noPasteFirst.replace("{label}", function(){ return label(); }) : null;
    }
    function guardEntry(el){
      function stop(e){ var why = refusalIn(el); if(why !== null) refuse(e, why); }
      /* Autofill asks nobody first (no paste, no beforeinput that can be
         stopped): what it wrote is taken out again, as a refused paste
         would never have gone in (CONFIRM-2). */
      function entered(e){
        var now = asEntry(el.value), was = el === input ? wasSecond : wasFirst;
        var kind = e && typeof e.inputType === "string" ? e.inputType : "";
        var mine = e && e.isTrusted === false;             /* a script's own event: REDCap, the camera's Scan button */
        var filled = !mine && (NOT_TYPED[kind] === 1 || (kind === "" && QRID_autofilled(el)));
        if(filled && now !== was){
          var why = refusalIn(el);
          if(why !== null){
            el.value = was;
            undone = both(readFirst(), readSecond());
            refuse(null, why);
            return;
          }
          if(el === input) untyped = true;
        } else if(el === input && (QRID_isBlank(was) || QRID_isBlank(now))) untyped = false;
        if(el === input) wasSecond = now; else wasFirst = now;
      }
      el.addEventListener("paste", stop);
      el.addEventListener("drop", stop);
      el.addEventListener("beforeinput", function(e){
        if(e && typeof e.inputType === "string" && NOT_TYPED[e.inputType] === 1) stop(e);
      });
      el.addEventListener("input", entered);
    }
    /* Copy, cut and drag out of either entry are refused while the pair is
       not confirmed: while no variant, whatever its gate, reads the two
       values as they are now as a match or as nothing to confirm. Neither
       the masks nor "paste" change that: an entry typed first and copied
       into the other would confirm nothing (WG-1, WG-2, WG-3). */
    function unconfirmed(){
      if(viewing()) return false;
      var a = readFirst(), b = readSecond();
      for(var i = 0; i < VS.all.length; i++){
        var v = QRID_confirmVerdict(VS.all[i].spec, a, b);
        if(v === "match" || v === "none") return false;
      }
      return true;
    }
    function noCopy(e){ if(e && e.preventDefault && unconfirmed()) refuse(e, T.noCopy); }
    var OUT = ["copy", "cut", "dragstart"];
    for(var oi = 0; oi < OUT.length; oi++){
      if(first.addEventListener) first.addEventListener(OUT[oi], noCopy);
      if(input.addEventListener) input.addEventListener(OUT[oi], noCopy);
    }
    var NOT_TYPED = { insertFromPaste: 1, insertFromPasteAsQuotation: 1, insertFromDrop: 1, insertFromYank: 1, insertReplacementText: 1 };
    /* The browser sends change and blur to the box the person types in also
       when they look at another window, such as the source itself: they have
       not left the box, and the next blur judges it (CONFIRM-5). */
    function away(el){
      return typeof document.hasFocus === "function" && document.hasFocus() === false && document.activeElement === el;
    }
    function leaves(el, why){
      function left(){ if(!away(el)) check(why); }
      el.addEventListener("change", left);
      el.addEventListener("blur", left);
    }
    if(input.addEventListener){ guardEntry(input); leaves(input, "second"); }
    if(first.addEventListener){ guardEntry(first); leaves(first, "first"); }
    /* a change no event announces (a script, REDCap's Missing Data Code
       menu): judged once the person is not typing in the box it changed */
    function watch(){ if(!away(input) && !away(first)) check("watch"); }
    var later = QRID_afterTyping(watch);
    [OF, fieldName].forEach(function(f){
      var w = QRID_WHEN.gateFor("[" + f + "]<>''", null);
      if(w) w.onChange(later);
    });
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(later);
    }
    /* the rows are shown or hidden by REDCap's doBranching, with no event */
    QRID_onBranching(watch);
    check("load");
    return true;
  }
  /* per-field registry (namespace .validators — testing / power users) */
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "confirm", mode: { confirm: true, configError: configError },
      test: function(){ var a = QRID_activeVariants(VS);
        if(a.length !== 1 || a[0].deferred) return null;
        var v = QRID_confirmVerdict(a[0].spec, QRID_WHEN.readRef(OF, null), QRID_WHEN.readRef(f, null));
        return v === "none" || v === "match"; } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- counter (@UVCOUNTER) -------------------------------------------------
   The number is given on the server, after the save (UniversalValidator::
   assignCounters), so the page only keeps the field from being typed in.
   The box is made read-only with no lock marker: to every other mode on the
   field it reads as a field this person cannot change (QRID_cannotEdit), as
   @READONLY does. A blank box says the number is given by itself, not that
   it comes with this save: a person not counted gets none (COUNTER-13). The
   box looks read-only, and its title says why it cannot be typed in. */
function QRIDCounterInit(QRID_CONFIG){
  var configError = QRID_CONFIG.configErrorOverride || "";
  var PENDING = "Numbered automatically";
  var TITLE = "The module gives this number when the record is saved. It cannot be typed in.";
  function attach(fieldName){
    var found = QRID_fieldAnchor(fieldName);
    if(!found || found.checkbox) return false;
    var el = found.el;
    if(el.getAttribute && el.getAttribute("data-qrid-bound-k")) return true;   /* per-mode bind marker */
    if(el.setAttribute) el.setAttribute("data-qrid-bound-k", "1");
    if((el.tagName || "").toLowerCase() !== "input") return true;
    el.readOnly = true;
    el.__qridCounter = true;                    /* @UVREQUIRED asks nobody for its number (REQUIRED-14) */
    if(el.setAttribute) el.setAttribute("aria-readonly", "true");
    if(el.getAttribute && el.setAttribute && !el.getAttribute("title")) el.setAttribute("title", TITLE);
    if(el.style){
      if(!el.style.backgroundColor) el.style.backgroundColor = "#eeeeee";
      if(!el.style.cursor) el.style.cursor = "default";
    }
    if(String(el.value == null ? "" : el.value) === "" && el.getAttribute && !el.getAttribute("placeholder")){
      el.setAttribute("placeholder", PENDING);
    }
    return true;
  }
  /* A respondent sees nothing of a counter (plan 5.6): its rows are hidden on
     a survey page by a style rule, which REDCap's branching logic, setting
     the row's own style, cannot undo. Whether a number is new or repeated
     would tell a respondent whether a person was counted before. */
  function hideOnSurvey(fields){
    if(typeof QRID_IS_SURVEY === "undefined" || !QRID_IS_SURVEY || !document.head) return;
    var rows = fields.filter(function(f){ return /^[a-z][a-z0-9_]*$/.test(String(f)); })
      .map(function(f){ return "#" + f + "-tr"; });
    if(!rows.length) return;
    var st = document.createElement("style");
    st.setAttribute("data-qrid-counter-hide", "1");
    st.textContent = rows.join(",") + "{display:none !important}";
    document.head.appendChild(st);
  }
  function boot(){
    hideOnSurvey(QRID_CONFIG.fields || []);
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- required validator (@UVREQUIRED) -------------------------------------
   The INVERSE emptiness rule: a BLANK field is the violation (every other mode
   is inert on blank). Optional "when" makes the requirement conditional —
   REDCap's own required flag can do neither conditionality nor a real block.
   Required mode never judges the VALUE; pair it with @UVALIDATE / @UVASSERT
   (the modes compose, each with its own guard item). A satisfied requirement
   CLEARS the notice rather than showing a green OK — green would falsely
   suggest the value itself was validated. tests/required_dom_js.cjs locks this
   contract; UniversalValidator::auditRule (type "required") is the server twin. */
/* The radio buttons of a field, looked for in its own row: asking the whole
   page by name costs a walk over the page for every field (PRF-4). An
   embedded field is drawn outside its row, so there the page is asked. */
function QRID_rowButtons(input, fieldName){
  var name = fieldName + "___radio", out = [];
  if((input.tagName || "").toLowerCase() !== "input") return out;
  var row = (document.getElementById && document.getElementById(fieldName + "-tr")) || input.parentNode;
  var inRow = row && !(typeof row.contains === "function" && !row.contains(input));
  var els = !inRow ? (document.getElementsByName ? document.getElementsByName(name) : [])
    : typeof row.querySelectorAll === "function" ? row.querySelectorAll("input") : (row.children || []);
  for(var i = 0; i < els.length; i++) if(els[i].name === name) out.push(els[i]);
  return out;
}
/* Whether a choice field offers nothing to pick now: an SQL field whose query
   found no row, or a list or buttons whose every choice is disabled (as when
   @MAXCHOICE has used them up) or taken away. Nobody can answer it, so it
   never holds the save (REQUIRED-1). REDCap 17 draws a used-up radio button
   disabled and with no name, and one @HIDECHOICE hides not at all; the box
   that carries the answer ("hiddenradio") then stands alone (live run
   2026-12-13). False for a field that is not a choice. */
function QRID_nothingToPick(input, fieldName){
  function gone(el){ return el.disabled || el.__qridHidden === true || (el.style && el.style.display === "none"); }
  if((input.tagName || "").toLowerCase() === "select"){
    for(var i = 0; input.options && i < input.options.length; i++){
      var o = input.options[i];
      if(String(o.value) !== "" && !gone(o) && !(o.parentNode && (o.parentNode.tagName || "").toLowerCase() === "optgroup" && o.parentNode.disabled)) return false;
    }
    return !!input.options;
  }
  var radios = QRID_rowButtons(input, fieldName);
  for(var r = 0; r < radios.length; r++){
    if(!gone(radios[r]) && !(radios[r].parentNode && gone(radios[r].parentNode))) return false;
  }
  return radios.length > 0 || /(^|\s)hiddenradio(\s|$)/.test(input.className || "");
}
/* The rich text editor (@RICHTEXT, TinyMCE) over a Notes field, or null. The
   editor keeps its own copy of the text and writes it into the field when
   REDCap saves, after the save guard has read the field (REQUIRED-5). */
function QRID_richEditor(input){
  var T = typeof window !== "undefined" ? (window.tinymce || window.tinyMCE) : null;
  if(!T || (input.tagName || "").toLowerCase() !== "textarea") return null;
  try {
    var all = T.editors || (typeof T.get === "function" ? T.get() : null) || [];
    if(!all.length && typeof T.get === "function") all = T.get() || [];
    for(var i = 0; i < all.length; i++){
      var ed = all[i], el = ed && (ed.targetElm || (typeof ed.getElement === "function" ? ed.getElement() : null));
      if(el === input) return ed;
    }
  } catch(e){}
  return null;
}
/* Whether markup shows nothing: no text, no picture, film, sound, frame, table
   or rule. An emptied editor leaves "<p></p>", "<p>&nbsp;</p>" or
   "<p><br></p>". Twin of UniversalValidator::isBlankMarkup. */
function QRID_isBlankMarkup(v){
  var s = String(v === null || v === undefined ? "" : v);
  if(/<(img|video|audio|iframe|object|embed|svg|table|hr|input)\b/i.test(s)) return false;
  s = s.replace(/<!--[\s\S]*?-->/g, "").replace(/<\/?[a-z][^>]*>/gi, "");
  return QRID_isBlank(s.replace(/&(nbsp|ensp|emsp|thinsp|zwnj|zwj|shy|#160|#xa0|#8203|#x200b|#65279|#xfeff);/gi, " "));
}
function QRIDRequiredInit(QRID_CONFIG){
  function styleMsg(el){
    el.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid #e0b4b0;background:#fbeceb;color:#c62828";
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);   /* requirement gate */
    /* A rule the server could not resolve must not enforce here either. Branch
       machinery is shared by every mode, so an unresolved SELECTOR would
       otherwise hand control to the fallback branch and make its requiredness
       stick (H-01) — this factory previously had no notion of deferral at all. */
    var DEFERRED = !configError && !!cfg.deferred;
    if(DEFERRED) BLOCK = "off";
    return { configError: configError, gate: GATE, blockSave: BLOCK,
             deferred: DEFERRED,
             deferredWhy: (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             mode: { required: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = VS.firstBlock !== "off";

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-r")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-r", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "r");
    /* Own guard item (see QRIDConstraintInit): independent invalid/block state
       so required composes with any other mode on the same input. */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off", __qridType: QRID_CONFIG.type,
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} },
                /* re-judged at save: a "when" over a calc flipped without an
                   event must not let a blank field through (REQ-3) */
                __qridProbe: probe, __qridRecheck: function(){ check(); } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "required");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    /* What the region says now, and the autocomplete box it was said for: the
       same notice is not written again, since a screen reader reads out a live
       region each time it is written (REQUIRED-10). */
    var said = null, saidFor = null;
    /* The text goes too: the box still names the region (aria-describedby), and
       a hidden element named that way is read out. */
    function clear(){
      setGuard(false);
      if(said === "" && saidFor === input.__qridCompanion) return;
      msg.style.display = "none"; msg.innerHTML = "";
      QRID_setModeState(input, "r", null);
      said = ""; saidFor = input.__qridCompanion;
    }
    /* Whether the row is hidden, read ahead of one check by the pass that
       runs it (QRID_probeAll, QRID_onBranching); null when the check reads it
       itself. */
    var rowHidden = null;
    function probe(){ rowHidden = QRID_fieldHidden(input); }
    /* The field is blank: what its box holds, or what the rich text editor
       over it holds (REQUIRED-5). */
    var editor = null;
    /* Asked of the box itself while it is on the page: a lookup by name walks
       the page, once for each field and pass (REQUIRED-6). */
    function ownValue(){
      var ty = (input.type || "").toLowerCase();
      if(input.isConnected === false || input.name !== fieldName || ty === "radio" || ty === "checkbox") return QRID_WHEN.readRef(fieldName, null);
      return input.value == null ? "" : String(input.value);
    }
    function isBlank(){
      var ed = QRID_richEditor(input);
      if(!ed) return QRID_isBlank(ownValue());
      if(ed !== editor && typeof ed.on === "function"){
        editor = ed;
        try { ed.on("input change undo redo", debounced); ed.on("blur", function(){ if(debounced.cancel) debounced.cancel(); check(); }); } catch(e){}
      }
      try { return QRID_isBlankMarkup(ed.getContent()); } catch(e2){ return QRID_isBlankMarkup(input.value); }
    }
    function check(){
      /* an autocomplete dropdown's text box may render after the bind: the
         notice goes beside it, and it carries the outline and the aria
         state the hidden select would (REQ-6) */
      QRID_followWidget(input, msg, fieldName);
      /* REDCap hides the row of a field whose branching logic is false (or
         that carries @HIDDEN), leaves it out of its own required check, and
         erases the value on save. Nobody can answer a field they cannot see,
         so it is not required while hidden (REQ-1). */
      var hidden = rowHidden === null ? QRID_fieldHidden(input) : rowHidden;
      rowHidden = null;
      /* a counter (@UVCOUNTER) writes its number at the save: the box says so,
         and nobody can type it (REQUIRED-14) */
      if(hidden || input.__qridCounter === true){ clear(); return; }
      var act = QRID_activeVariants(VS);
      if(act.length !== 1 || act[0].deferred) said = null;    /* these write the region themselves */
      if(!act.length){
        /* no requirement in force — unless no branch could be CHOSEN at all,
           which is a rule problem and has to be said out loud (M-01). */
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "r")){ setGuard(false); QRID_setModeState(input, "r", null); return; }
        clear(); return;
      }
      if(act.length > 1){                               /* branch conflict: show, never block */
        styleMsg(msg);
        msg.innerHTML = QRID_IS_SURVEY
          ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
          : '&#9888; Validation conflict: more than one "when" condition is true for this field right now — "' +
            QRID_escapeHtml(act[0].when) + '" and "' + QRID_escapeHtml(act[1].when) +
            '". The requirement was <b>NOT</b> enforced; make the conditions mutually exclusive.';
        QRID_setModeState(input, "r", null); setGuard(false); return;
      }
      var V = act[0];
      /* deferred: the server could not resolve this rule's references (or its
         branch selector), so it enforces nothing here. Say why on staff forms;
         never block. Mirrors QRIDConstraintInit. */
      if(V.deferred){
        if(V.deferredWhy && !QRID_IS_SURVEY){
          QRID_renderDeferralNotice(msg, input, V.deferredWhy, "r", V.checkedOnSave === true);
        } else {
          msg.style.display = "none"; msg.innerHTML = "";
        }
        QRID_setModeState(input, "r", null); setGuard(false); return;
      }
      if(!isBlank()){ clear(); return; }                /* satisfied — no green OK on purpose */
      /* with nothing to pick the notice stands and the save goes on (REQUIRED-1) */
      setGuard(true, QRID_nothingToPick(input, fieldName) ? "off" : V.blockSave);
      var say = "&#10007; " + (V.message ? QRID_ruleHtml(V, "message")
        : "This field must not be left blank" + (V.when && !QRID_IS_SURVEY ? " while: " + QRID_escapeHtml(V.when) : "") + ".") + V.snapshotNote;
      if(say === said && saidFor === input.__qridCompanion) return;
      styleMsg(msg);
      QRID_setModeState(input, "r", "bad");
      msg.innerHTML = say;
      said = say; saidFor = input.__qridCompanion;
    }
    var debounced = QRID_debounced(function(){ check(); });
    if(input.addEventListener){
      input.addEventListener("input", debounced);
      input.addEventListener("change", function(){ if(debounced.cancel) debounced.cancel(); check(); });
      input.addEventListener("blur", function(){ if(debounced.cancel) debounced.cancel(); check(); });
    }
    /* Watch the field ITSELF through the shared when-registry: a synthetic
       "[field]<>''" gate is never evaluated for the verdict (readRef+trim is),
       it exists purely so requestField wires the ___radio / select / hidden-
       mirror listeners this factory would otherwise have to duplicate. */
    function watched(){ check(); }
    watched.__qridProbe = probe;
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(watched);
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(watched);
    }
    /* the row is shown or hidden by REDCap's doBranching, with no event */
    QRID_onBranching(function(){ check(); }, probe);
    QRID_describeOptions(input, fieldName, msg);
    QRID_firstCheck(watched);
    return true;
  }
  /* per-field registry (namespace .validators — testing / power users) */
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "required", mode: { required: true, configError: configError },
      test: function(){ var a = QRID_activeVariants(VS);
        if(a.length !== 1 || QRID_fieldHidden(QRID_findAnchor(f))) return null;
        return !QRID_isBlank(QRID_WHEN.readRef(f, null)); } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* Where a dropdown's hidden options wait: one unnamed, disabled select per
   field, inside one hidden box on the page. Kept out of the page entirely,
   they missed REDCap's Multi-Language Management, which rewrites every
   [data-mlm-field][data-mlm-type=enum] element it finds (inside #center on a
   data entry form, anywhere on a survey). An option hidden before a language
   switch came back in the old language, and one hidden before MLM's first pass
   was never translated at all, because the engine binds first. A select with
   no name is never submitted, never matched by a select[name=...] lookup, and
   the box sits outside every field's row. null when the page offers no place
   to put it; the caller then takes options out of the page as before. */
function QRID_choiceParking(fieldName){
  try {
    if(!document.createElement || !document.getElementById) return null;
    var box = document.getElementById("uvalidate-choice-parking");
    if(!box){
      var host = document.getElementById("center") || document.body;
      if(!host || !host.appendChild) return null;
      box = document.createElement("div");
      box.setAttribute("id", "uvalidate-choice-parking");
      box.setAttribute("aria-hidden", "true");
      box.hidden = true;
      if(box.style) box.style.display = "none";
      host.appendChild(box);
    }
    var sel = document.createElement("select");
    sel.disabled = true;
    sel.tabIndex = -1;
    sel.setAttribute("data-uv-parking", fieldName);
    box.appendChild(sel);
    return sel;
  } catch(e){ return null; }
}
/* After the Back button (and a reload, in Firefox) the browser puts the
   answers typed before back into the form, between the moment the page is
   parsed and its pageshow event. A dropdown whose choice is parked by then
   gets no answer at all, and the next save cleared the saved one (CHOICES-6).
   True while that may still happen: cb is then called once it is over, at
   pageshow, or after QRID_RESTORE_MS on a page that never finishes loading. */
var QRID_RESTORE_MS = 3000;
var QRID_restoreWaits = null;   /* null: not asked yet; a list: waiting; false: over */
function QRID_afterRestore(cb){
  if(QRID_restoreWaits === null){
    var how = "", perf = typeof performance === "object" && performance ? performance : null;
    try {
      var nav = perf && typeof perf.getEntriesByType === "function" ? perf.getEntriesByType("navigation")[0] : null;
      how = nav ? nav.type : (perf && perf.navigation ? ["navigate", "reload", "back_forward"][perf.navigation.type] : "");
    } catch(e){}
    QRID_restoreWaits = false;
    if((how === "back_forward" || how === "reload") && document.readyState !== "complete"
        && typeof window !== "undefined" && typeof window.addEventListener === "function"){
      QRID_restoreWaits = [];
      var over = function(){
        var waits = QRID_restoreWaits;
        QRID_restoreWaits = false;
        for(var i = 0; waits && i < waits.length; i++){ try { waits[i](); } catch(e){} }
      };
      window.addEventListener("pageshow", function(){ setTimeout(over, 0); });
      setTimeout(over, QRID_RESTORE_MS);
    }
  }
  if(!QRID_restoreWaits) return false;
  QRID_restoreWaits.push(cb);
  return true;
}
/* The label of one option, at most 80 characters, or "" when the page gives
   none: the text of an <option>, or of the row a radio or checkbox sits in. */
function QRID_optionLabel(el){
  if(!el) return "";
  var from = (el.tagName || "").toLowerCase() === "option" ? el : ((el.labels && el.labels[0]) || el.parentNode);
  var t = from ? String(from.text || from.textContent || "") : "";
  return t.replace(/\s+/g, " ").trim().slice(0, 80);
}
/* ---- choice filter (@UVCHOICES) --------------------------------------------
   Dynamic choice filtering: show/hide individual options of a radio, dropdown
   or checkbox field while a condition holds (REDCap's @HIDECHOICE is static).
   Each branch carries a "show" whitelist or "hide" blacklist; the hidden set
   is show ? complement over choicesAll (the field's full code list, attached
   server-side from the data dictionary) : the hide list. Rendering:
     dropdown  — hidden <option>s are physically REMOVED from the select and
                 re-inserted in their original order when unhidden (Safari
                 ignores hidden/display:none on <option>, removal is the one
                 portable way); they wait in a hidden parking select
                 (QRID_choiceParking) so a language switch still reaches them;
     radio     — the input named <field>___radio with value=code hides its
                 parent wrapper; the hidden mirror input is never touched;
     checkbox  — the input named __chk__<field>_RC_<code> hides its parent.
   A currently-SELECTED choice is NEVER hidden or cleared: it stays visible
   (dropdown: kept and marked stale, never disabled, so the browser still
   submits it), the field is flagged invalid with the message,
   and blockSave (off/confirm/hard) decides whether the save is challenged —
   silently destroying an entered value is the one thing this mode must never
   do. A value outside choicesAll is out of scope, and so is a project Missing
   Data Code, even one that is also a choice code (CHO-3): the server skips
   such a field (php/modes.json "missingCodes":"skip").
   tests/choices_dom_js.cjs locks this contract (tests/choices_fixture.json is
   the hidden-set contract); UniversalValidator::ruleFindings (type "choices")
   is the server twin. */
function QRIDChoiceFilterInit(QRID_CONFIG){
  function styleMsg(el){
    /* a long field name or label breaks rather than widening a phone's page (CHOICES-13) */
    el.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;overflow-wrap:anywhere;" +
      "font-size:13px;font-family:inherit;border:1px solid #e0b4b0;background:#fbeceb;color:#c62828";
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    var all = (cfg.choicesAll && cfg.choicesAll.length) ? cfg.choicesAll.map(String) : null;
    var hiddenSet = Object.create(null);
    var hiddenList = [];
    if(!configError){
      if(cfg.choicesShow && cfg.choicesShow.length){
        if(!all){
          /* the complement of a whitelist is undefined without the full list —
             fail visible, never guess (the server attaches choicesAll to every
             valid rule; only a hand-built config can get here) */
          configError = 'a "show" list needs the field\'s full choice list (choicesAll) — ' +
            "the module attaches it from the data dictionary; re-save the field/rule.";
        } else {
          var showSet = Object.create(null);
          for(var s = 0; s < cfg.choicesShow.length; s++) showSet[String(cfg.choicesShow[s])] = true;
          for(var a = 0; a < all.length; a++){
            if(!showSet[all[a]]){ hiddenSet[all[a]] = true; hiddenList.push(all[a]); }
          }
        }
      } else if(cfg.choicesHide && cfg.choicesHide.length){
        for(var h = 0; h < cfg.choicesHide.length; h++){
          var hc = String(cfg.choicesHide[h]);
          if(!hiddenSet[hc]){ hiddenSet[hc] = true; hiddenList.push(hc); }
        }
      } else {
        configError = 'the choices rule carries neither a "show" nor a "hide" list.';
      }
    }
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
    return { configError: configError, gate: GATE, blockSave: BLOCK,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             ast: cfg.whenAst || null,
             all: all, hiddenSet: hiddenSet, hiddenList: hiddenList,
             mode: { choices: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = VS.firstBlock !== "off";

  /* Every code any variant may hide, plus the full list when known — the set
     of choice elements this factory manages (hides AND restores). */
  var MANAGED = (function(){
    var seen = Object.create(null), out = [];
    for(var i = 0; i < VS.all.length; i++){
      var v = VS.all[i];
      var src = v.all || v.hiddenList;
      for(var j = 0; j < src.length; j++){
        if(!seen[src[j]]){ seen[src[j]] = true; out.push(src[j]); }
      }
    }
    return out;
  })();

  function attach(fieldName){
    /* Checkbox fields carry NO element named <field>: the anchor is an option's
       input (QRID_fieldAnchor), so the message region and guard have a home. */
    var found = QRID_fieldAnchor(fieldName, MANAGED);
    if(!found) return false;
    var input = found.el;
    var isCheckbox = found.checkbox;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-cf")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-cf", "1");
    var acAnchor = document.getElementById ? document.getElementById("rc-ac-input_" + fieldName) : null;
    var msg = QRID_attachFieldRegion(found, fieldName, "ch", acAnchor);
    /* The anchor of a radio or checkbox field is a hidden mirror input, which
       @READONLY leaves enabled while it disables the options the person would
       have to click. Such a field can never be corrected here, so it must never
       hold the save (UX-003 applied to the inputs that actually matter). The
       test is the one every factory shares (QRID_fieldLocked). */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                __qridRecheck: function(){ check(); },
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "choices");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }

    /* ---- the three renderers (kind detected per call — late DOM tolerant) */
    var select = (input.tagName || "").toLowerCase() === "select" ? input : null;
    var selectOrig = [];   /* options retain their original parent and order */
    var parking = null;    /* where hidden options wait (QRID_choiceParking) */
    var activeHidden = Object.create(null), autocompleteInput = null;
    var labelIndex = null;   /* this field's codes and labels (buildLabelIndex) */
    function inSelect(o){
      var at = o.parentNode;
      return !!at && (at === select || at.parentNode === select);
    }
    function snapshotOptions(){
      /* An option this module did not park that has left the select means its
         options were replaced (a piping refresh, another module, a script).
         The old nodes were put back by the next render, so every choice showed
         twice (CHO-5). The select's options are then the list: every entry not
         in it is dropped, and the old nodes waiting in the parking select go.
         selectOrig keeps its identity, which the expando below compares. */
      var rebuilt = false, d;
      for(d = 0; d < selectOrig.length && !rebuilt; d++){
        if(!selectOrig[d].parked && !inSelect(selectOrig[d].node)) rebuilt = true;
      }
      if(rebuilt){
        var kept = 0;
        for(d = 0; d < selectOrig.length; d++){
          var e = selectOrig[d];
          if(inSelect(e.node)){ selectOrig[kept++] = e; continue; }
          e.node.__qridSnap = null;
          if(e.parked && e.node.parentNode && e.node.parentNode.removeChild) e.node.parentNode.removeChild(e.node);
        }
        selectOrig.length = kept;
      }
      function visit(parent){
        for(var i = 0; i < parent.children.length; i++){
          var o = parent.children[i], tag = (o.tagName || "").toLowerCase();
          if(tag === "optgroup"){ visit(o); continue; }
          if(tag !== "option") continue;
          /* An expando, not a scan of selectOrig: the scan made every check()
             quadratic in the option count (a 3,000-option dropdown blocked the
             main thread for seconds per selection). */
          if(o.__qridSnap === selectOrig) continue;
          o.__qridSnap = selectOrig;
          selectOrig.push({ node: o, parent: parent, parked: false });
        }
      }
      visit(select); // also discover options populated after page initialization
    }
    function autocompleteCode(item){
      if(item && item.option && item.option.value != null) return String(item.option.value);
      /* REDCap's dropdown autocomplete carries the choice code on the item.
         Matching by label alone refused a permitted option whenever another
         choice of the same field shared its label. */
      if(item && item.code != null && String(item.code) !== "") return String(item.code);
      /* REDCap versions/widgets differ: some return codes, others option
         labels. Resolve labels against this field only, never another menu. */
      var value = item && item.value != null ? String(item.value) : String(item);
      var label = item && item.label != null ? String(item.label) : value;
      /* Looked up in an index of this field's codes and labels, built once
         per redraw. Walking every option for every suggestion made one
         keystroke over 1,000 label-only suggestions cost over a second
         (R1113 CHO-4). */
      var ix = labelIndex || (labelIndex = buildLabelIndex());
      /* An item whose value is its own label is a label first: read as a
         code it named the wrong choice whenever one choice's label was
         another choice's code (R1113 CHO-4). */
      var asLabel = label in ix.byText ? ix.byText[label] : (value in ix.byText ? ix.byText[value] : undefined);
      if(label === value && asLabel !== undefined) return asLabel;
      if(ix.byCode[value]) return value;
      return asLabel === undefined ? null : asLabel;
    }
    /* {byCode: code => true, byText: label => code, or null when two choices
       share that label (an ambiguous label cannot authorize an option)}. */
    function buildLabelIndex(){
      var ix = { byCode: Object.create(null), byText: Object.create(null) };
      function put(text, code){
        if(text === "") return;
        if(text in ix.byText){ if(ix.byText[text] !== code) ix.byText[text] = null; }
        else ix.byText[text] = code;
      }
      for(var i = 0; i < selectOrig.length; i++){
        var o = selectOrig[i].node, code = String(o.value);
        ix.byCode[code] = true;
        put(optionText(o), code);
        if(typeof o.innerHTML === "string") put(o.innerHTML, code);
      }
      return ix;
    }
    function optionText(o){ return String(o.text || o.textContent || ""); }
    /* REDCap builds the autocomplete box of a dropdown once, from the options
       the select holds at that moment: a list of {value: label, code: code}
       that is the widget's source and that its own blur handler reads to
       turn typed text into a code. The engine may hide options before or
       after that, so the list went stale: a choice the rule released later
       was never offered and the cascade looked dead until a reload (R1113 CHO-1),
       and a hidden choice typed in full was accepted, which emptied the
       select while the box kept the text (R1113 CHO-3). After each redraw that
       changes the options, and whenever the widget has a new list, the list
       is filled again the way REDCap fills it, from the options in the
       select, in their order. It is changed in place, because REDCap's
       handlers hold the same array. Items REDCap made are kept and reused,
       so a label keeps the form REDCap gave it. A source that is not such a
       list (a function, a URL, items without a code) is left alone, and the
       response filter above still hides what the rule hides. */
    var acSource = null, acItems = Object.create(null), acKeys = null;
    function syncSource(ac, jq, changed){
      if(!jq || !jq.fn || !jq.fn.autocomplete) return;
      var src;
      try { src = jq(ac).autocomplete("option", "source"); } catch(e){ return; }   /* widget not built yet */
      if(!src || Object.prototype.toString.call(src) !== "[object Array]") return;
      if(!changed && src === acSource) return;
      var i, it, blank = false;
      for(i = 0; i < src.length; i++){
        it = src[i];
        if(!it || typeof it !== "object" || it.code == null) return;   /* not REDCap's list */
      }
      for(i = 0; i < src.length; i++){
        it = src[i];
        acItems[String(it.code)] = it;
        if(String(it.code) === "") blank = true;
        if(!acKeys) acKeys = { label: it.label != null, html: null, sample: it };
      }
      var list = [];
      for(i = 0; i < selectOrig.length; i++){
        var e = selectOrig[i], o = e.node, code = o.value == null ? "" : String(o.value);
        if(e.parked || !inSelect(o)) continue;
        if(code === "" && !blank) continue;   /* the blank option only where REDCap listed it */
        it = acItems[code];
        /* an item kept from an earlier list is good while its label is still
           the option's (a language switch rewrites the labels) */
        if(it && String(it.value) !== optionText(o) && String(it.value) !== o.innerHTML) it = null;
        if(!it){
          /* a choice the list never held (REDCap built it while the choice
             was hidden): its label takes the form the list's own items use,
             the option's text or its markup */
          if(acKeys && acKeys.html === null){
            var so = null;
            for(var k = 0; k < selectOrig.length && !so; k++){
              if(String(selectOrig[k].node.value) === String(acKeys.sample.code)) so = selectOrig[k].node;
            }
            acKeys.html = !!(so && typeof so.innerHTML === "string" && String(acKeys.sample.value) === so.innerHTML
              && so.innerHTML !== optionText(so));
          }
          var text = (acKeys && acKeys.html) ? o.innerHTML : optionText(o);
          it = { value: text, code: code };
          if(acKeys && acKeys.label) it.label = text;
          acItems[code] = it;
        }
        list.push(it);
      }
      src.length = 0;
      for(i = 0; i < list.length; i++) src.push(list[i]);
      acSource = src;
      try { jq(ac).autocomplete("option", "source", src); } catch(e2){}
    }
    /* The box shows the label of a choice the rule hides while the select
       holds no answer: REDCap's blur handler accepted the typed label from a
       list this module could not refill, and set the select to a code it no
       longer has. The text is taken out, as REDCap does for any text that
       matches no choice, so the box never shows an answer the save will not
       carry (R1113 CHO-3). Never while the person is still typing in the box. */
    function settleTypedHidden(ac){
      if(typeof ac.value !== "string" || ac.value === "") return;
      if(select.value != null && String(select.value) !== "") return;
      if(typeof document !== "undefined" && document.activeElement === ac) return;
      for(var i = 0; i < selectOrig.length; i++){
        var e = selectOrig[i];
        if(!e.parked) continue;
        if(ac.value === optionText(e.node) || (typeof e.node.innerHTML === "string" && e.node.innerHTML !== "" && ac.value === e.node.innerHTML)){
          ac.value = "";
          /* no option selected at all: back to the blank one, which posts "" */
          if(select.selectedIndex === -1) select.value = "";
          return;
        }
      }
    }
    /* After Back the browser puts the answer back in the select, not in
       REDCap's box in front of it: the box kept the label of the saved answer,
       or stayed blank, while the select held the one typed before (seen on
       REDCap 17.0.6, also without this module). */
    function showRestored(){
      var ac = document.getElementById ? document.getElementById("rc-ac-input_" + fieldName) : null;
      if(!ac || typeof ac.value !== "string" || document.activeElement === ac) return;
      var o = select.selectedIndex >= 0 ? select.options[select.selectedIndex] : null;
      var text = o && String(o.value) !== "" ? optionText(o) : "";
      if(ac.value !== text) ac.value = text;
    }
    function syncAutocomplete(changed){
      if(!select || !document.getElementById) return;
      var ac = document.getElementById("rc-ac-input_" + fieldName);
      if(!ac) return;
      var jq = typeof window !== "undefined" && window.jQuery;
      if(ac !== autocompleteInput){
        autocompleteInput = ac;
        /* Keep REDCap's select + companion adjacency intact; its widget
           initialization uses the companion next to the underlying select. */
        if(ac.parentNode && ac.parentNode.parentNode){
          ac.parentNode.parentNode.insertBefore(msg, ac.parentNode.nextSibling);
        }
        var desc = ac.getAttribute("aria-describedby") || "";
        if((" " + desc + " ").indexOf(" " + msg.id + " ") < 0)
          ac.setAttribute("aria-describedby", desc ? desc + " " + msg.id : msg.id);
        if(jq && jq.fn && jq.fn.on){
          jq(ac).on("autocompleteresponse.uvChoices", function(event, ui){
            if(!ui || !ui.content) return;
            var filtering = false;
            for(var hiddenCode in activeHidden){ filtering = true; break; }
            if(!filtering) return;
            for(var i = ui.content.length - 1; i >= 0; i--){
              var code = autocompleteCode(ui.content[i]);
              if(code === null || activeHidden[code]) ui.content.splice(i, 1);
            }
          });
          /* Some widgets update the select after their selection callback. */
          jq(ac).on("autocompleteselect.uvChoices autocompletechange.uvChoices", function(){
            setTimeout(check, 0);
          });
        }
      }
      QRID_setModeState(ac, "ch", input.__qridModeState && input.__qridModeState.ch || null);
      syncSource(ac, jq, changed);
      settleTypedHidden(ac);
      if(changed && jq && jq.fn && jq.fn.autocomplete){
        try { jq(ac).autocomplete("close"); } catch(e){} // late widget initialization is legitimate
      }
    }
    function renderSelect(hiddenSet, V){
      snapshotOptions();
      labelIndex = null;   /* labels may have been rewritten since (a language switch) */
      var changed = false;
      for(var k in activeHidden) if(!hiddenSet[k]) changed = true;
      for(var k2 in hiddenSet) if(!activeHidden[k2]) changed = true;
      activeHidden = hiddenSet;
      var cur = select.value == null ? "" : String(select.value);
      /* Walked BACKWARDS so each parent carries its own insertion reference:
         the nearest following option that is in place. Searching forward for it
         per restored option was quadratic when a whole list came back. */
      for(var p = 0; p < selectOrig.length; p++) selectOrig[p].parent.__qridNext = null;
      for(var i = selectOrig.length - 1; i >= 0; i--){
        var entry = selectOrig[i], o = entry.node, parent = entry.parent;
        var val = o.value == null ? "" : String(o.value);
        var isCur = (val !== "" && val === cur);
        var show = (val === "") || isCur || !hiddenSet[val];
        if(show && o.parentNode !== parent){
          if(o.parentNode && o.parentNode.removeChild) o.parentNode.removeChild(o);   /* out of the parking select */
          parent.insertBefore(o, parent.__qridNext || null);
          entry.parked = false;
          changed = true;
        } else if(!show && o.parentNode === parent){
          parent.removeChild(o);
          if(!parking || parking.parentNode == null) parking = QRID_choiceParking(fieldName);
          if(parking) parking.appendChild(o);
          entry.parked = true;   /* held here, in the parking select or out of the page */
          changed = true;
        }
        /* The kept stale answer is MARKED, never disabled. A browser leaves a
           disabled selected <option> out of the form submission, so under
           blockSave "off" or "Save anyway" the answer on screen was not the
           answer REDCap received: an edit was silently discarded and the audit
           never saw it. Disabling bought nothing anyway — the stale option is
           already a dead end, removed the moment another choice is picked.
           `disabled` is never written here at all. It used to be put back to
           what the option had when the page opened, which undid an option
           REDCap, another module or a project script disabled or enabled
           later (R1113 CHO-6). */
        if(o.parentNode === parent) parent.__qridNext = o;
        /* Greyed only when the answer is one the rule judges: a Missing Data
           Code, or a value outside the field's list, is never reported stale
           (staleCodes), so it is not drawn stale either (R1113 CHO-11). */
        var stale = !!(isCur && V && judged(V, val));
        if(!!o.__qridStale !== stale){
          o.__qridStale = stale;
          if(o.setAttribute && o.removeAttribute){
            if(stale) o.setAttribute("data-uv-stale", "1"); else o.removeAttribute("data-uv-stale");
          }
          if(o.style){
            if(stale){ entry.color = o.style.color || ""; o.style.color = "#6b6b6b"; }
            else o.style.color = entry.color || "";
          }
          changed = true;
        }
      }
      /* Option insertion/removal can change native selection. Restore the
         exact answer without dispatching change or altering saved data. */
      if(String(select.value) !== cur) select.value = cur;
      syncAutocomplete(changed);
    }
    /* One checkbox option's elements (QRID_checkboxEls), kept between
       redraws. Each redraw looked every option up again, four document
       lookups an option, two of them by name: 400 options cost most of a
       second per change of the controlling field (R1113 CHO-5). What was found
       stays good while every element of it is still in the page; an option
       REDCap drew again, or one not on the page yet, is looked up afresh. */
    var chkEls = Object.create(null);
    function attached(el){
      return !!el && el.parentNode != null && el.isConnected !== false;
    }
    function checkboxEls(code){
      var o = chkEls[code], ok = !!o && (o.named.length > 0 || !!o.vis);
      for(var i = 0; ok && i < o.named.length; i++) ok = attached(o.named[i]);
      if(ok && o.vis) ok = attached(o.vis);
      if(!ok) o = chkEls[code] = QRID_checkboxEls(fieldName, code);
      return o;
    }
    function optionWrappers(code){   /* checkbox: a radio's come from renderOptions */
      /* checkbox: the hidden mirror AND (REDCap 17.x) the visible checkbox both
         sit inside the same choicevert row, so hiding either one's parent hides
         the whole option — include both so the row hides on every rendering. */
      var o = checkboxEls(code), out = o.named.slice();
      if(o.vis) out.push(o.vis);
      return out;
    }
    function renderOptions(hiddenSet){   /* radio + checkbox: hide the wrapper row */
      var buttons = QRID_enhancedChoiceButtons(fieldName);
      /* A radio field's options in one pass, and its value read once, per
         render (CHO-1). Looking each code up by walking every radio made a
         400-option radio cost 160,803 element visits per change. */
      var radioRows = null, cur = null;
      if(!isCheckbox){
        radioRows = Object.create(null);
        var radios = document.getElementsByName ? document.getElementsByName(fieldName + "___radio") : [];
        for(var r = 0; r < radios.length; r++){
          var rc = String(radios[r].value);
          (radioRows[rc] || (radioRows[rc] = [])).push(radios[r]);
        }
        cur = QRID_whenTrim(QRID_WHEN.readRef(fieldName, null));
      }
      var at = document.activeElement || null, lost = -1;
      for(var i = 0; i < MANAGED.length; i++){
        var code = MANAGED[i];
        /* a checked/selected option is NEVER hidden from under the user. The
           checked state is read robustly (QRID_readCheckbox) because a checkbox
           option's .checked cannot be read off the hidden mirror on REDCap 17. */
        var selected = isCheckbox ? (QRID_checkboxState(checkboxEls(code)) === "1") : (cur === code);
        var hide = !!hiddenSet[code] && !selected;
        var els = isCheckbox ? optionWrappers(code) : (radioRows[code] || []);
        for(var j = 0; j < els.length; j++){
          if(hide && at && els[j] === at) lost = i;
          QRID_choiceDisplay(els[j].parentNode, hide);
        }
        var btns = buttons[code] || [];
        for(var b = 0; b < btns.length; b++) QRID_choiceDisplay(btns[b], hide);
      }
      /* The box just unticked with the keyboard goes away with its row: the
         focus moves to the next choice shown, else the one before, where it
         used to fall back to the top of the page (CHOICES-12). */
      for(var step = 1; lost >= 0 && step < MANAGED.length; step++){
        var n = lost + step < MANAGED.length ? lost + step : MANAGED.length - 1 - step;
        var near = isCheckbox ? optionWrappers(MANAGED[n]) : (radioRows[MANAGED[n]] || []);
        for(var k = near.length - 1; k >= 0; k--){
          var ty = (near[k].type || "").toLowerCase();
          if((ty !== "checkbox" && ty !== "radio") || near[k].disabled || (near[k].parentNode && near[k].parentNode.__qridHidden)) continue;
          try { near[k].focus(); } catch(e){}
          return;
        }
      }
    }
    function render(hiddenSet, V){
      if(select) renderSelect(hiddenSet, V || null);
      else renderOptions(hiddenSet);
    }
    /* Whether a dropdown's or radio's answer v is one branch V hides and
       judges: in the field's list and not a Missing Data Code. */
    function judged(V, v){
      return v !== "" && !!V.hiddenSet[v] && (!V.all || QRID_inList(V.all, v)) && !QRID_isMissingCode(v);
    }
    /* codes currently SELECTED that the active filter hides (the stale set) */
    function staleCodes(V){
      var out = [];
      if(!isCheckbox){                                     /* dropdown / radio: one scalar value */
        /* a dropdown's answer is on the select itself: a lookup by name right
           after its options moved walks the whole page (CHOICES-2) */
        var v = QRID_whenTrim(select ? (select.value == null ? "" : String(select.value)) : QRID_WHEN.readRef(fieldName, null));
        if(judged(V, v)) out.push(v);
        return out;
      }
      for(var i = 0; i < V.hiddenList.length; i++){        /* checkbox: any checked hidden code */
        var code = V.hiddenList[i];
        if(QRID_isMissingCode(code)) continue;             /* marks the field, is no answer (CHOICES-8) */
        if(QRID_checkboxState(checkboxEls(code)) === "1") out.push(code);
      }
      return out;
    }
    var NONE = Object.create(null);
    /* A radio or checkbox anchor is a type=hidden mirror, which assistive
       technology never reaches: the verdict is reflected onto the inputs a
       person can actually focus, and the message region is tied to them. */
    function reachable(){
      var out = [], els, i, k;
      if(select || !document.getElementsByName) return out;
      els = document.getElementsByName(fieldName + "___radio");
      for(i = 0; i < els.length; i++) out.push(els[i]);
      var shared = "__chkn__" + fieldName;
      els = document.getElementsByName(shared);
      for(i = 0; i < els.length; i++) out.push(els[i]);
      /* a visible box that does not carry the shared name was not in that
         list; the others are in it already */
      for(k = 0; isCheckbox && k < MANAGED.length; k++){
        var vis = checkboxEls(MANAGED[k]).vis;
        if(vis && vis.name !== shared) out.push(vis);
      }
      return out;
    }
    function setState(kind){
      QRID_setModeState(input, "ch", kind);
      var els = reachable();
      for(var i = 0; i < els.length; i++){
        var el = els[i];
        if(!el.setAttribute || !el.getAttribute) continue;
        if(kind === "bad") el.setAttribute("aria-invalid", "true");
        else if(el.removeAttribute) el.removeAttribute("aria-invalid");
        var desc = el.getAttribute("aria-describedby") || "";
        if((" " + desc + " ").indexOf(" " + msg.id + " ") < 0) el.setAttribute("aria-describedby", desc ? desc + " " + msg.id : msg.id);
      }
    }
    function clear(){ msg.style.display = "none"; setGuard(false); setState(null); }
    /* The options of one code on the page, for its label. */
    function optionOf(code){
      if(select){
        for(var i = 0; i < selectOrig.length; i++) if(String(selectOrig[i].node.value) === code) return selectOrig[i].node;
        return null;
      }
      if(isCheckbox){ var o = checkboxEls(code); return o.vis || o.named[0] || null; }
      var radios = document.getElementsByName ? document.getElementsByName(fieldName + "___radio") : [];
      for(var r = 0; r < radios.length; r++) if(String(radios[r].value) === code) return radios[r];
      return null;
    }
    /* What the condition says, as the page shows it: "Country" is "Cameroon"
       for [country]='1' over a dropdown or radio field of this page. Any other
       condition is given as the rule writes it. */
    function whileText(V){
      var a = V.ast, f = null, said = "", i;
      if(a && a[0] === "cmp" && a[1] === "=" && a[2] && a[3]){
        if(a[2][0] === "ref" && a[2][2] === null && a[3][0] === "lit") f = a[2][1];
        else if(a[3][0] === "ref" && a[3][2] === null && a[2][0] === "lit") f = a[3][1];
      }
      if(f && document.getElementsByName){
        var els = document.getElementsByName(f), el = null;
        for(i = 0; i < els.length && !el; i++) if((els[i].tagName || "").toLowerCase() === "select") el = els[i];
        if(el && el.options && el.selectedIndex >= 0) said = QRID_optionLabel(el.options[el.selectedIndex]);
        if(!el){
          var radios = document.getElementsByName(f + "___radio");
          for(i = 0; i < radios.length && !said; i++) if(radios[i].checked) said = QRID_optionLabel(radios[i]);
          el = els[0] || null;
        }
        if(el && said) return ' while "' + QRID_escapeHtml(QRID_fieldLabel(el, f)) + '" is "' + QRID_escapeHtml(said) + '"';
      }
      return " while: " + QRID_escapeHtml(V.when);
    }
    /* Whether the person can change nothing here: a lock of this module, or
       @READONLY. The boxes of a checkbox are the ones already looked up. */
    function lockedHere(){
      if(UV_LOCKED[fieldName] === true || QRID_fieldLocked(input, fieldName)) return true;
      var seen = false;
      for(var i = 0; isCheckbox && i < MANAGED.length; i++){
        var box = checkboxEls(MANAGED[i]).vis;
        if(box && !QRID_cannotEdit(box)) return false;
        if(box) seen = true;
      }
      return seen;
    }
    /* Names the choice, says what to do about it, and says so where the
       person can do nothing here (CHOICES-11). */
    function staleText(V, stale){
      var names = stale.slice(0, 5).map(function(code){ return '"' + QRID_escapeHtml(QRID_optionLabel(optionOf(code)) || code) + '"'; });
      if(stale.length > 5) names.push((stale.length - 5) + " more");
      var many = names.length > 1;
      var last = names.pop();
      return (many ? names.join(", ") + " and " + last + " are" : last + " is") + " no longer available" +
        (V.when && !QRID_IS_SURVEY ? whileText(V) : "") + " — " +
        (lockedHere()
          ? "this field cannot be changed here, so tell the study team."
          : isCheckbox ? "untick " + (many ? "them" : "it") + " (the current answer is kept until you do)."
          : "pick one of the choices shown (the current answer is kept until you do).");
    }
    function check(){
      try { checkValue(); } finally { syncAutocomplete(false); }
    }
    /* every choice stays in a dropdown until the browser has put back what it puts back */
    var restoring = !!select && QRID_afterRestore(function(){ restoring = false; check(); showRestored(); });
    function checkValue(){
      if(restoring){ render(NONE); clear(); return; }
      var act = QRID_activeVariants(VS);
      if(!act.length){
        /* no filter in force — everything shown. Unless no branch could be
           CHOSEN at all, which is a rule problem, not an empty filter (M-01). */
        render(NONE);
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "ch")){ setGuard(false); setState(null); return; }
        clear(); return;
      }
      if(act.length > 1){                                  /* branch conflict: show, never filter, never block */
        render(NONE);
        styleMsg(msg);
        msg.innerHTML = QRID_IS_SURVEY
          ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
          : '&#9888; Validation conflict: more than one "when" condition is true for this field right now — "' +
            QRID_escapeHtml(act[0].when) + '" and "' + QRID_escapeHtml(act[1].when) +
            '". The choice filter was <b>NOT</b> applied; make the conditions mutually exclusive.';
        setGuard(false); setState(null); return;
      }
      var V = act[0];
      render(V.hiddenSet, V);
      var stale = staleCodes(V);
      if(!stale.length){ clear(); return; }
      styleMsg(msg);
      setGuard(true, V.blockSave);
      setState("bad");
      msg.innerHTML = "&#10007; " + (V.message ? QRID_ruleHtml(V, "message") : staleText(V, stale)) + V.snapshotNote;
    }
    var debounced = QRID_debounced(function(){ check(); });
    if(input.addEventListener){
      input.addEventListener("input", debounced);
      input.addEventListener("change", function(){ if(debounced.cancel) debounced.cancel(); check(); });
      input.addEventListener("blur", function(){ if(debounced.cancel) debounced.cancel(); check(); });
    }
    /* Watch the field ITSELF through the shared when-registry (see
       QRIDRequiredInit): synthetic gates are never evaluated for the verdict,
       they exist so requestField wires the select / ___radio / __chk__
       listeners this factory would otherwise duplicate. */
    /* ONE callback object for every watcher below, so the registry keeps a
       single entry per watched field: a change runs check() once, not once per
       managed code plus once per branch. */
    var recheck = function(){ check(); };
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(recheck);
    /* Per-code elements exist only for checkbox fields; a dropdown or radio is
       fully covered by the field watcher above. */
    for(var mc = 0; isCheckbox && mc < MANAGED.length; mc++){
      var codeWatch = QRID_WHEN.gateFor("[" + fieldName + "(" + MANAGED[mc] + ")]='1'", null);
      if(codeWatch) codeWatch.onChange(recheck);
    }
    for(var gi = 0; gi < VS.all.length; gi++){
      if(VS.all[gi].gate) VS.all[gi].gate.onChange(recheck);
    }
    check();
    /* REDCap builds a survey's enhanced choice buttons when the page is
       ready, which may be after this bind: draw the filter again once the
       page has loaded. */
    if(!select && typeof window !== "undefined" && window.addEventListener && document.readyState !== "complete"){
      window.addEventListener("load", function(){ check(); });
    }
    if(select && typeof MutationObserver !== "undefined"){
      var optionObserver = new MutationObserver(function(){ check(); });
      optionObserver.observe(select, { childList: true, subtree: true });
      /* The widget may be installed after this module's DOMContentLoaded. */
      if(select.parentNode && (autocompleteInput || /(^|\s)rc-autocomplete(\s|$)/.test(select.className || ""))){
        var widgetObserver = new MutationObserver(function(){
          syncAutocomplete(false);
          if(autocompleteInput) widgetObserver.disconnect();
        });
        widgetObserver.observe(select.parentNode, { childList: true, subtree: true });
      }
    }
    return true;
  }
  /* per-field registry (namespace .validators — testing / power users):
     test() = "no stale selection under the single active filter" */
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "choices", mode: { choices: true, configError: configError },
      test: function(){ var a = QRID_activeVariants(VS);
        if(a.length !== 1) return null;
        var v = QRID_whenTrim(QRID_WHEN.readRef(f, null));
        if(v !== "" && QRID_isMissingCode(v)) return null;   /* not judged (CHO-3) */
        if(v !== "") return !a[0].hiddenSet[v];
        for(var i = 0; i < a[0].hiddenList.length; i++){
          if(!QRID_isMissingCode(a[0].hiddenList[i]) && QRID_WHEN.readRef(f, a[0].hiddenList[i]) === "1") return false;
        }
        return true; } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* Hide or show an element the choices filter manages. Showing gives back the
   display the element had before the filter hid it, so an option row or a
   button that REDCap or a script hid stays hidden (CHO-4). With enhanced
   choices REDCap hides the original list, which must not come back beside
   the buttons. */
function QRID_choiceDisplay(el, hide){
  if(!el || !el.style) return;
  if(hide){
    if(!el.__qridHidden){ el.__qridDisplay = el.style.display || ""; el.__qridHidden = true; }
    if(el.style.display !== "none") el.style.display = "none";   /* written only when it changes (CHO-1) */
  } else if(el.__qridHidden){
    el.style.display = el.__qridDisplay;
    el.__qridHidden = false;
  }
}
/* REDCap's survey option "Enhanced radio buttons and checkboxes" draws each
   choice again as a button, <div class="enhancedchoice"><label comps=
   "field,code,1" for="opt-field_1">, and hides the original list. A
   respondent clicks the button, so a filtered choice hides its button too
   (CHO-ENH). comps names the field first and the code last (REDCap codes
   hold no comma); a label without comps is matched by its "for", which names
   the radio (opt-<field>_<code>) or the checkbox (id-__chk__<field>_RC_<code>).
   Read on every render: the buttons may be built after the engine bound the
   field. Returns code => [div.enhancedchoice, ...]. */
function QRID_enhancedChoiceButtons(fieldName){
  var out = Object.create(null);
  if(typeof document === "undefined" || !document.querySelectorAll) return out;
  var labels;
  try { labels = document.querySelectorAll(".enhancedchoice label"); } catch(e){ return out; }
  var radioFor = "opt-" + fieldName + "_", chkFor = "id-__chk__" + fieldName + "_RC_";
  for(var i = 0; labels && i < labels.length; i++){
    var lab = labels[i], code = null;
    var parts = String((lab.getAttribute && lab.getAttribute("comps")) || "").split(",");
    if(parts.length >= 3){
      if(parts[0] === fieldName) code = parts[parts.length - 1];
    } else {
      var target = String((lab.getAttribute && lab.getAttribute("for")) || "");
      if(target.indexOf(chkFor) === 0) code = target.slice(chkFor.length);
      else if(target.indexOf(radioFor) === 0) code = target.slice(radioFor.length);
    }
    var box = lab.parentNode;
    if(code === null || code === "" || !box) continue;
    (out[code] = out[code] || []).push(box);
  }
  return out;
}
/* ES5-safe Array#indexOf membership (shared helper for the choices mode). */
function QRID_inList(list, v){

  for(var i = 0; i < list.length; i++){ if(list[i] === v) return true; }
  return false;
}
/* ---- unique validator (@UVUNIQUE) -----------------------------------------
   No-duplicates across records — the one check the browser cannot do alone.
   The server answers through the framework's JavaScript Module Object
   (module.ajax, CSRF-protected, survey-aware); the module injects the JSMO
   and its path as config.jsmoName only when a unique rule is live. The
   endpoint re-derives scope/composite from stored rules and only answers for
   fields carrying a unique rule (no existence oracle); surveys are answered
   only when the rule opted in ("surveys": true), boolean-only. Every failure
   here FAILS OPEN — a network error or missing transport never traps a save;
   the server audit is the race/backstop net. tests/unique_dom_js.cjs locks
   this contract; UniversalValidator::redcap_module_ajax is the server twin. */
function QRID_ajaxTransport(){
  var name = (typeof QRID_COMBINED_CONFIG === "object" && QRID_COMBINED_CONFIG) ? QRID_COMBINED_CONFIG.jsmoName : null;
  if(typeof name !== "string" || !name) return null;
  try {
    var obj = name.split(".").reduce(function(o, k){ return (o && o[k] !== undefined) ? o[k] : null; }, window);
    if(obj && typeof obj.ajax === "function") return obj;
  } catch(e){}
  return null;
}
/* The transport's first name, from when @UVUNIQUE was its only user. */
var QRID_uniqueTransport = QRID_ajaxTransport;
/* ---- ONE REQUEST FOR THE LOOKUPS OF ONE PASS --------------------------------
   A form with several lookup fields (@UVUNIQUE, @UVEXISTS) asks about each
   as it opens, and the framework sends module requests one after another:
   measured on a live server, six fields took six round trips of a third of a
   second to a second each before the last one showed its answer. The lookups
   asked during one pass over the page (the start of the page, or a sweep for
   fields REDCap rendered late) go out as ONE "lookup-batch" request, which
   the server answers item by item through the same two endpoints
   (LiveLookups::lookupBatch), so every guard and limit there is the one a
   single request meets.

   A pass is bracketed by QRID_lookupsOpen() / QRID_lookupsClose(). Outside a
   pass a lookup goes out at once, on its own, as before: leaving a field asks
   about that field only. One lookup in a pass is sent as a plain request. A
   batch the server does not answer item for item (an older module on the
   server, a refused action) is asked again one by one, and an item with no
   answer fails open like any lookup with none.
   tests/lookup_batch_dom_js.cjs locks this. */
var QRID_LOOKUP_BATCH_ACTION = "lookup-batch";
var QRID_LOOKUP_BATCH_MAX = 40;   /* twin of UniversalValidator::LOOKUP_BATCH_MAX */
var QRID_lookups = { depth: 0, queue: [], first: [] };
function QRID_lookupSend(t, action, payload, ok, err){
  try {
    var p = t.ajax(action, payload);
    if(p && typeof p.then === "function") p.then(ok, function(e){ err(e || "rejected"); });
    else err("no promise from transport");
  } catch(e){ err(e); }
}
function QRID_lookupsFlush(){
  var queue = QRID_lookups.queue;
  QRID_lookups.queue = [];
  function alone(it){ QRID_lookupSend(it.t, it.action, it.payload, it.ok, it.err); }
  function send(part){
    if(part.length === 1){ alone(part[0]); return; }
    var items = part.map(function(it){ return { action: it.action, payload: it.payload }; });
    QRID_lookupSend(part[0].t, QRID_LOOKUP_BATCH_ACTION, { items: items }, function(r){
      var answers = (r && Array.isArray(r.answers) && r.answers.length === part.length) ? r.answers : null;
      if(!answers){ part.forEach(alone); return; }
      part.forEach(function(it, i){
        if(answers[i] && typeof answers[i] === "object") it.ok(answers[i]);
        else it.err("no answer");
      });
    }, function(){ part.forEach(alone); });
  }
  while(queue.length) send(queue.splice(0, QRID_LOOKUP_BATCH_MAX));
}
function QRID_lookupsOpen(){ QRID_lookups.depth++; QRID_namesOpen(); }
/* The first check of a field, put off to the end of the pass that binds the
   page's fields, so every row is read before the first notice is written
   (REQUIRED-6). Outside a pass it runs at once. $check may carry a
   __qridProbe. */
function QRID_firstCheck(check){
  if(QRID_lookups.depth > 0) QRID_lookups.first.push(check);
  else { QRID_probeAll([check]); check(); }
}
function QRID_lookupsClose(){
  if(QRID_lookups.depth === 1 && QRID_lookups.first.length){
    var first = QRID_lookups.first;
    QRID_lookups.first = [];
    QRID_WHEN.inPass(function(){
      QRID_probeAll(first);
      for(var i = 0; i < first.length; i++){ try { first[i](); } catch(e){} }
    });
  }
  if(QRID_lookups.depth > 0) QRID_lookups.depth--;
  QRID_namesClose();
  if(QRID_lookups.depth === 0 && QRID_lookups.queue.length) QRID_lookupsFlush();
}
/* Ask the server one lookup; ok(response) or err(why) is called once. */
function QRID_lookup(t, action, payload, ok, err){
  if(QRID_lookups.depth > 0){
    QRID_lookups.queue.push({ t: t, action: action, payload: payload, ok: ok, err: err });
    return;
  }
  QRID_lookupSend(t, action, payload, ok, err);
}
function QRIDUniqueInit(QRID_CONFIG){
  function styleMsg(el, kind){   /* true=free, false=used, "info"=checking, "warn"=could not check */
    var c = (kind === true) ? "#bcd9bd;background:#eef7ef;color:#2e7d32"
          : (kind === "info") ? "#c9dbf5;background:#eef3fb;color:#3a567f"
          : (kind === "warn") ? "#d9c48a;background:#fdf8e6;color:#7a5c00"
          : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = QRID_okShown(kind === true) + ";margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;overflow-wrap:anywhere;border:1px solid " + c;
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
    return { configError: configError, gate: GATE, blockSave: BLOCK,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             localAsts: cfg.uniqueRecordAsts || {},
             /* "scope":"record" reads the record's other entries, not a condition */
             snapshotHow: cfg.uniqueRecordAsts ? "compared against" : null,
             uniqueWith: (cfg.uniqueWith && cfg.uniqueWith.length) ? cfg.uniqueWith.slice() : [],
             /* "max": how many records may share the value (1: none may) */
             max: (typeof cfg.uniqueMax === "number" && cfg.uniqueMax > 1) ? Math.floor(cfg.uniqueMax) : 1,
             scope: typeof cfg.uniqueScope === "string" ? cfg.uniqueScope : "project",
             surveys: !!cfg.uniqueSurveys,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             mode: { unique: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = VS.firstBlock !== "off";

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-q")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-q", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "q");
    QRID_followWidget(input, msg, fieldName);
    /* Asked of the map's own keys: a field named "constructor" would
       otherwise find Object's constructor there, and every rule on it would
       count as record-local, never asking the server (S2). */
    var localGates = VS.all.map(function(v){
      var ast = Object.prototype.hasOwnProperty.call(v.localAsts, fieldName) ? v.localAsts[fieldName] : null;
      return ast ? QRID_WHEN.gateFor("1=1",ast,QRID_BLANK_PASSES,true) : null;
    });
    /* Whether the field can be edited is asked at save, for the hold
       (QRID_itemHolds) and for the wait on a lookup (QRID_itemWaits), not
       here: a field read-only when the rule bound and editable later had no
       guard item, and a value already recorded saved through "hard" (REQ-5). */
    var GITEM = null;
    if(ANY_BLOCK && !configError){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "unique");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    /* pending: a lookup is on its way, and a save waits for it a short
       while (QRID_SAVE_HOLD_MS) */
    function setPending(on){ if(GITEM){ GITEM.__qridPending = !!on; } }
    function inert(){ shownKey = null; msg.style.display = "none"; QRID_setModeState(input, "q", null); setGuard(false); setPending(false); QRID_setModeState(input, "q", null); }
    var seq = 0;            /* stale-response guard: only the LATEST request may render */
    var pendingKey = null;  /* candidate key already asked, awaiting an answer */
    var shownKey = null;    /* the key whose answer the line shows now */
    var againKey = null;    /* the key asked anew behind its old answer (askAgain) */
    /* Answer cache. The direct input listeners and the when-registry self-watch
       BOTH recheck on a change; the cache turns the second pass (and a gate
       re-flip over the same values) into a synchronous render instead of a
       duplicate server request. */
    var answers = QRID_answerCache(16);
    /* The last payload that got no usable answer, and why: Save does not ask
       it again (a server that cannot answer would hold every click). */
    var failedKey = null, failedWhy = null;
    var dirty = {};         /* field name => typed since its last change/blur */
    function typing(){ for(var k in dirty){ if(Object.prototype.hasOwnProperty.call(dirty, k) && dirty[k]) return true; } return false; }
    /* No answer: say so on staff forms, as @UVEXISTS does, and never block
       or hold the save. A throttled server, a failed read and no answer in
       time all land here (UNQ-3). A "max" rule (V.max > 1) says it could
       not count the records holding the value. */
    function unknown(why, V){
      shownKey = null;
      if(QRID_IS_SURVEY){ inert(); return; }
      styleMsg(msg, "warn");
      QRID_setModeState(input, "q", "warn");
      setGuard(false);
      setPending(false);
      msg.innerHTML = "&#9888; " + (V && V.max > 1 ? "Could not count the other records holding this " + what(V)
                                                    : "Could not check whether this " + (V ? what(V) : "value") + " is already recorded just now") +
        (why ? " (" + QRID_escapeHtml(String(why)) + ")" : "") + ".";
    }
    /* What gives up the lookup now on its way, when a save has waited
       QRID_SAVE_HOLD_MS for it (null when none is out). */
    var lapseNow = null;
    /* What the rule compares: the value, or the value with its "with" fields. */
    function what(V){ return V.uniqueWith && V.uniqueWith.length ? "combination" : "value"; }
    /* A free answer says what was looked in. The rule compares other records
       only, so "not used before" was wrong where another entry of this record
       holds the value, and where "scope" or "with" leaves records out
       (UNIQUE-11). A respondent is told no more than that it was not used. */
    function freeText(V){
      if(V.max > 1) return "Fewer than " + V.max + " other records hold this " + what(V) + ".";
      if(QRID_IS_SURVEY) return V.uniqueWith.length ? "This combination was not used before." : "Not used before.";
      return "No other record" + (V.scope === "dag" ? " of the same Data Access Group" : "") + " holds this " + what(V) +
        (V.scope === "event" ? " in this event" : "") + ".";
    }
    function renderResp(resp, V){
      if(resp.used){
        styleMsg(msg, false);
        QRID_setModeState(input, "q", "bad");
        setGuard(true, V.blockSave);
        QRID_setModeState(input, "q", "bad");
        /* resp.field: the "also" field the value was found in (staff only). */
        msg.innerHTML = "&#10007; " + (V.message ? QRID_ruleHtml(V, "message")
            : V.max > 1 ? "All " + V.max + " places for this " + what(V) + " are taken."
            : "This " + what(V) + " is already recorded" +
              (resp.field ? " in field <b>" + QRID_escapeHtml(String(resp.field)) + "</b>" : "") +
              (resp.record ? " (record <b>" + QRID_escapeHtml(String(resp.record)) + "</b>)" : "") + ".") + V.snapshotNote;
      } else {
        styleMsg(msg, true);
        QRID_setModeState(input, "q", "ok");
        setGuard(false);
        QRID_setModeState(input, "q", "ok");
        msg.innerHTML = "&#10003; " + freeText(V);
      }
    }
    /* Ask about the value again behind the answer the line shows, which is
       QRID_RECHECK_MS old or older (UNIQUE-3). That answer stands until the
       new one lands: the line does not change meanwhile and a save does not
       wait. With no usable answer it stands for another QRID_RECHECK_MS. */
    function askAgain(key, payload, V){
      var t = QRID_ajaxTransport();
      if(!t || againKey === key) return;
      againKey = key;
      function settled(resp){
        if(againKey === key) againKey = null;
        var usable = !!resp && !resp.error && resp.unknown !== true && typeof resp.used !== "undefined";
        var old = answers.get(key);
        if(usable || old) answers.put(key, QRID_stampAnswer(usable ? resp : old));
        if(usable && shownKey === key && activeVariant === V) renderResp(resp, V);
      }
      QRID_lookup(t, "unique-check", payload, settled, function(){ settled(null); });
    }
    var activeVariant = null;
    function check(saving){
      QRID_followWidget(input, msg, fieldName);
      shownKey = null;
      var act = QRID_activeVariants(VS);
      var nextVariant = act.length === 1 ? act[0] : null;
      if(activeVariant !== nextVariant){ ++seq; pendingKey = null; setPending(false); activeVariant = nextVariant; }
      if(!act.length){
        /* inert — unless no branch could be CHOSEN at all (M-01). */
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "q")){ setGuard(false); QRID_setModeState(input, "q", null); return; }
        inert(); return;
      }
      if(act.length > 1){
        styleMsg(msg, false);
        msg.innerHTML = QRID_IS_SURVEY
          ? "&#9888; Automatic checking of this field is unavailable (a configuration issue has been logged for the study team)."
          : '&#9888; Validation conflict: more than one "when" condition is true for this field right now — "' +
            QRID_escapeHtml(act[0].when) + '" and "' + QRID_escapeHtml(act[1].when) +
            '". The value was <b>NOT</b> checked; make the conditions mutually exclusive.';
        QRID_setModeState(input, "q", null); setGuard(false); return;
      }
      var V = act[0];
      /* Surveys are opt-in per rule: a used/free answer is record-derived
         information a respondent would not otherwise see (SEC-005 posture). */
      if(QRID_IS_SURVEY && !V.surveys){ inert(); return; }
      var val = QRID_lookupTrim(QRID_WHEN.readRef(fieldName, null));
      /* A reply still on its way is for a value this field no longer holds. */
      if(val === "" || QRID_isMissingCode(val)){ ++seq; pendingKey = null; inert(); return; }
      var localGate = localGates[VS.all.indexOf(V)];
      if(localGate){
        var valid = localGate.active();
        if(localGate.unresolved()){
          inert();
          if(!QRID_IS_SURVEY) QRID_renderDeferralNotice(msg,input,["Current values cannot resolve record uniqueness. Save and reload to refresh other entries."],"q");
        } else {
          renderResp({used:!valid},V);
          if(valid) msg.innerHTML = V.max > 1 ? "&#10003; Fewer than " + V.max + " other saved entries in this record hold this value."
                                              : "&#10003; No duplicate among the other saved entries in this record.";
        }
        return;
      }
      var payload = { field: fieldName, values: {}, cond: QRID_condValues(VS.all) };
      payload.values[fieldName] = val;
      /* A record not saved when the page was drawn: its id is REDCap's guess
         (auto-numbering), and a record another user saved under that id since
         is not "this record" (UNQ-6). */
      if(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.newRecord === true) payload.newRecord = true;
      for(var wi = 0; wi < V.uniqueWith.length; wi++){
        var w = V.uniqueWith[wi];
        /* A "with" field this page does not carry is left out: the server
           reads its saved value (another form, or another survey page). */
        if(!QRID_WHEN.has(w, null)) continue;
        payload.values[w] = QRID_lookupTrim(QRID_WHEN.readRef(w, null));
      }
      var key = JSON.stringify([payload.values, payload.cond]);
      var cached = answers.get(key);
      /* The answer the page has stands, at Save too, however old (see
         QRID_RECHECK_MS: Save never asks the server). */
      if(cached){
        /* A cached answer is the latest word: an older request still in
           flight must not paint over it when it lands. */
        ++seq; pendingKey = null; setPending(false);
        shownKey = key;
        renderResp(cached, V);
        if(saving !== true && QRID_answerStale(cached)) askAgain(key, payload, V);
        return;
      }
      if(pendingKey === key) return;                    /* already asked; the answer will render */
      if(saving === true && failedKey === key){ ++seq; pendingKey = null; unknown(failedWhy, V); return; }
      var t = QRID_ajaxTransport();
      if(!t){
        try { if(typeof console !== "undefined" && console.error) console.error("Universal REDCap Validation Toolkit: no AJAX transport for the uniqueness check — rule inert."); } catch(e){}
        inert(); return;
      }
      var my = ++seq;
      pendingKey = key;
      /* pending: informative, and a save waits for the answer a short while
         (QRID_SAVE_HOLD_MS). No answer by then, or within QRID_PENDING_MS
         with no save, fails open: an earlier answer is kept, else the field
         says it could not be checked. */
      styleMsg(msg, "info");
      msg.innerHTML = V.max > 1 ? "&#8230; counting the other records holding this " + what(V) + "&hellip;"
                                : "&#8230; checking whether this " + what(V) + " is already recorded&hellip;";
      QRID_setModeState(input, "q", "info");
      setGuard(false);
      setPending(V.blockSave !== "off");
      QRID_setModeState(input, "q", null);
      var lapse = function(){
        if(my === seq && pendingKey === key){
          ++seq; pendingKey = null; setPending(false);
          failedKey = key; failedWhy = "no answer in time"; unknown(failedWhy, V);
        }
      };
      lapseNow = lapse;
      setTimeout(lapse, QRID_PENDING_MS);
      function render(err, resp){
        if(my !== seq) return;   /* a newer keystroke superseded this answer */
        pendingKey = null;
        setPending(false);
        /* "unknown": the server could not settle it (its read budget, a
           failed read). Not an error, and not "free" either. */
        var unsettled = !err && resp && !resp.error && resp.unknown === true;
        if(err || !resp || resp.error || unsettled || typeof resp.used === "undefined"){
          if(!unsettled){
            try { if(typeof console !== "undefined" && console.error) console.error("Universal REDCap Validation Toolkit: uniqueness check failed — " + (err || (resp && resp.error) || "bad response")); } catch(e){}
          }
          /* a throttled server included: Save does not ask it again, and
             nothing waits for the limit to clear */
          failedKey = key;
          failedWhy = (resp && typeof resp.why === "string" && resp.why !== "") ? resp.why : null;
          unknown(failedWhy, V); return;   /* fail open; the server audit is the net */
        }
        answers.put(key, QRID_stampAnswer(resp));
        shownKey = key;
        renderResp(resp, V);
      }
      QRID_lookup(t, "unique-check", payload, function(r){ render(null, r); }, function(e){ render(e, null); });
    }
    /* Typing clears the verdict; change and blur ask, as @UVEXISTS does
       (UNQ-3). Asking after every pause sent one request per character, and
       a clerk entering a few records a minute ran into the server's limit of
       checks a minute. */
    function watchTyping(name, el){
      if(!el || !el.addEventListener) return;
      el.addEventListener("input", function(){
        dirty[name] = true;
        shownKey = null;        /* an answer asked anew is for a value no longer here */
        if(name === fieldName || msg.style.display !== "none"){ ++seq; pendingKey = null; inert(); }
      });
      var settleNow = function(){ dirty[name] = false; check(); };
      el.addEventListener("change", settleNow);
      el.addEventListener("blur", settleNow);
    }
    dirty[fieldName] = false;
    watchTyping(fieldName, input);
    /* Save re-judges the field first, typing or not: the click ends the
       typing, and a change no event reported (REDCap's radio "reset" link)
       must not leave a stale verdict deciding the save. */
    if(GITEM){
      GITEM.__qridRecheck = function(){ for(var dk in dirty) dirty[dk] = false; check(true); };
      /* a lookup: asked as a save button is about to be pressed, and given
         up by a save that has waited long enough */
      GITEM.__qridLookup = true;
      GITEM.__qridGiveUp = function(){ if(lapseNow) lapseNow(); };
    }
    /* watch the field itself and every composite member through the shared
       when-registry (same trick as QRIDRequiredInit — wiring only). Asked
       at once, unless someone is typing: a picked option or a flipped
       condition is a settled value, and a typed one asks on change or blur. */
    var settle = function(){ if(!typing()) check(); };
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(settle);
    for(var vi = 0; vi < VS.all.length; vi++){
      if(VS.all[vi].gate) VS.all[vi].gate.onChange(settle);
      if(localGates[vi]) localGates[vi].onChange(settle);
      for(var wj = 0; wj < VS.all[vi].uniqueWith.length; wj++){
        var wname = VS.all[vi].uniqueWith[wj];
        var ww = QRID_WHEN.gateFor("[" + wname + "]<>''", null);
        if(ww) ww.onChange(settle);
        /* typing in a text "with" field is typing too */
        if(!Object.prototype.hasOwnProperty.call(dirty, wname)){
          var wel = QRID_findAnchor(wname);
          if(QRID_typedAnchor(wel, wname)){ dirty[wname] = false; watchTyping(wname, wel); }
        }
      }
    }

    check();
    return true;
  }
  /* per-field registry (namespace .validators — testing / power users) */
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "unique", mode: { unique: true, configError: configError } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- exists validator (@UVEXISTS) ------------------------------------------
   The value must already be saved somewhere in the project: a record ID, or a
   value of the field named in "in". Where to look is NOT on this page - the
   server strips it (ModeRegistry::clientShape) and the exists-check endpoint
   re-reads it from the stored rule. The page sends the field's value and the
   values of its "match" fields; a match field not on this page is sent blank
   and read from the saved record by the server.
   Requests go out on change/blur and once on load, never per keystroke:
   typing clears the verdict, so a half-typed value never reads "not found".
   Answers: found (green), not-found (red; blocks per blockSave), unknown
   (amber "could not check"; never blocks). Every failure is unknown.
   A rule with "return" fills fields of this form from the entry found: a
   found answer carries the values (or why none were copied: several entries
   that disagree, or one outside the user's Data Access Group, and the fields
   keep what they hold); not-found, a blank value and a rule that does not
   apply empty them; unknown leaves them. The save writes the same values
   (UniversalValidator::returnsExists).
   tests/exists_dom_js.cjs and tests/exists_return_dom_js.cjs lock this
   contract; existsCheck() in UniversalValidator.php is the server twin. */
function QRIDExistsInit(QRID_CONFIG){
  function styleMsg(el, kind){   /* "ok" | "bad" | "warn" | "info" */
    var c = (kind === "ok") ? "#bcd9bd;background:#eef7ef;color:#2e7d32"
          : (kind === "warn") ? "#d9c48a;background:#fdf8e6;color:#7a5c00"
          : (kind === "info") ? "#c9dbf5;background:#eef3fb;color:#3a567f"
          : "#e0b4b0;background:#fbeceb;color:#c62828";
    el.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;overflow-wrap:anywhere;border:1px solid " + c;
  }
  function makeVariant(cfg){
    var configError = cfg.configErrorOverride || "";
    var BLOCK = cfg.blockSave || "off";
    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
      configError = 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
    }
    var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
    return { configError: configError, gate: GATE, blockSave: BLOCK,
             deferred: !configError && !!cfg.deferred,
             deferredWhy: (cfg.deferredWhy && cfg.deferredWhy.length) ? cfg.deferredWhy : null,
             message: (typeof cfg.message === "string" && cfg.message !== "") ? cfg.message : "",
             whereMessage: (typeof cfg.whereMessage === "string" && cfg.whereMessage !== "") ? cfg.whereMessage : "",
             i18n: (cfg.i18n && typeof cfg.i18n === "object") ? cfg.i18n : null,
             locals: (cfg.existsLocal && cfg.existsLocal.length) ? cfg.existsLocal.slice() : [],
             /* the searched field, when it is on this form (EXS-6): its value
                here is what this record holds, so it goes with the lookup */
             selfIn: (typeof cfg.existsSelfIn === "string" && cfg.existsSelfIn !== "") ? cfg.existsSelfIn : null,
             returns: (cfg.existsReturnFields && cfg.existsReturnFields.length) ? cfg.existsReturnFields.slice() : [],
             numbers: (cfg.existsReturnNumbers && cfg.existsReturnNumbers.length) ? cfg.existsReturnNumbers.slice() : [],
             surveys: cfg.existsSurveys === true,
             when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
             mode: { exists: true } };
  }

  var VS = QRID_buildVariants(QRID_CONFIG, makeVariant);
  var configError = VS.configError;
  var ANY_BLOCK = VS.firstBlock !== "off";
  function trim(v){ return QRID_lookupTrim(v); }
  /* The fields the rule fills from the entry it finds ("return"): every
     branch's, since the rule owns them all, and a branch that is not picked
     (or none) empties them, as the save does (UniversalValidator::ruleFindings,
     ownedReturns). NUMBERS: those that hold numbers, where "7.80" is "7.8";
     any other is written exactly ("007" is not "7"). */
  var OWNED = [], NUMBERS = Object.create(null);
  for(var ovi = 0; ovi < VS.all.length; ovi++){
    for(var ori = 0; ori < VS.all[ovi].returns.length; ori++){
      if(OWNED.indexOf(VS.all[ovi].returns[ori]) < 0) OWNED.push(VS.all[ovi].returns[ori]);
    }
    for(var oni = 0; oni < VS.all[ovi].numbers.length; oni++) NUMBERS[VS.all[ovi].numbers[oni]] = true;
  }
  var OWNED_ANY = OWNED.length > 0;

  function attach(fieldName){
    var input = QRID_findAnchor(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound-x")) return true;   /* per-mode bind marker */
    if(input.setAttribute) input.setAttribute("data-qrid-bound-x", "1");
    var msg = QRID_attachMsgRegion(input, fieldName, "x");
    QRID_followWidget(input, msg, fieldName);
    var GITEM = null;
    /* A rule that fills fields holds the save while its answer is on the way,
       even with "blockSave":"off": the values come with the answer. A field
       the user cannot edit (@READONLY) never blocks the save (UX-003), and
       that is asked when the save is pressed, not here (QRID_itemHolds,
       REQ-5); a save does not wait for a lookup on such a field either,
       unless the lookup fills fields (QRID_itemWaits), and then no longer
       than QRID_SAVE_HOLD_MS. */
    if(!configError && (ANY_BLOCK || OWNED_ANY)){
      GITEM = { __qridInvalid: false, __qridBlockMode: "off",
                __qridFieldName: fieldName, __qridFieldLabel: QRID_fieldLabel(input, fieldName), __qridLabelEl: input,
                readOnly: false, disabled: false,
                focus: function(){ try { QRID_focusTarget(input, fieldName).focus(); } catch(e){} } };
      QRID_registerBlocker(GITEM, fieldName, VS.firstBlock, "exists");
    }
    function setGuard(invalid, mode){ if(GITEM){ GITEM.__qridInvalid = invalid; GITEM.__qridBlockMode = invalid ? (mode || "off") : "off"; } }
    /* pending: a lookup is on its way, and a save waits for it a short
       while (QRID_SAVE_HOLD_MS). fill: its answer fills fields, so the save
       waits for it on a field the person cannot edit too (QRID_itemWaits). */
    function setPending(on, fill){ if(GITEM){ GITEM.__qridPending = !!on; GITEM.__qridPendingFill = !!on && fill === true; } }
    function inert(){ shownKey = null; msg.style.display = "none"; msg.innerHTML = ""; setGuard(false); setPending(false); QRID_setModeState(input, "x", null); }
    /* On a form the person may only read, or a locked one, nothing is filled
       (QRID_writeReturned), and the person is told when what the lookup
       would copy differs from what the fields show (EXS-2). */
    var READ_ONLY = !!(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.formReadOnly === true);
    var seq = 0;            /* stale-response guard: only the LATEST request may render */
    var pendingKey = null;  /* payload already asked, awaiting an answer */
    var shownKey = null;    /* the payload whose answer the line shows now */
    var againKey = null;    /* the payload asked anew behind its old answer (askAgain) */
    var answers = QRID_answerCache(16);   /* found / not-found answers only */
    /* The last payload that got no usable answer (unknown, an error, or none
       in time), and why. Save does not ask it again: a server that cannot
       answer would otherwise make every save wait QRID_SAVE_HOLD_MS. */
    var unanswered = { key: null, why: null };
    var dirty = {};         /* field name => typed since its last change/blur */
    function typing(){ for(var k in dirty){ if(Object.prototype.hasOwnProperty.call(dirty, k) && dirty[k]) return true; } return false; }
    /* No promise about later: when the reason is a blank "match" field the
       save has nothing to check either. */
    function unknown(V, why, throttled){
      shownKey = null;
      if(QRID_IS_SURVEY){ inert(); return; }
      styleMsg(msg, "warn");
      QRID_setModeState(input, "x", "warn");
      setGuard(false);
      setPending(false);
      msg.innerHTML = "&#9888; Could not check this value just now" +
        (why ? " (" + QRID_escapeHtml(String(why)) + ")" : "") + "." +
        (throttled ? " You can save the form. To have the value checked, open this field again in a minute." : "");
      if(dropStale(false)) msg.innerHTML += amberLine(STALE_NOTE);
    }
    /* What gives up the lookup now on its way, as for @UVUNIQUE. */
    var lapseNow = null;
    /* Write the fields the rule fills: vals is field -> text, and a field it
       does not name keeps what it holds. quiet for the fill made as the page
       opens: it does not mark the form as changed (QRID_writeReturned). A
       survey page never fills: a rule that fills fields is not open to
       surveys, and a survey save writes nothing. Returns the dropdown and
       radio fields that were emptied because the page does not offer the
       code to copy. */
    function fill(vals, quiet){
      var lost = [];
      if(!OWNED_ANY || QRID_IS_SURVEY || QRID_returnDepth >= QRID_RETURN_DEPTH_MAX) return lost;
      filledFor = current();
      QRID_returnDepth++;
      try {
        for(var fi = 0; fi < OWNED.length; fi++){
          var ff = OWNED[fi];
          if(Object.prototype.hasOwnProperty.call(vals, ff)) QRID_writeReturned(ff, vals[ff], !quiet, NUMBERS[ff] !== true, lost);
        }
      } finally { QRID_returnDepth--; }
      return lost;
    }
    function emptyOwned(quiet){ fill(allEmpty(), quiet); }
    function allEmpty(){
      var none = {};
      for(var ei = 0; ei < OWNED.length; ei++) none[OWNED[ei]] = "";
      return none;
    }
    /* The value of this field that the fields the rule fills go with: the
       one the page opened with, then the one of the last answer that
       filled, emptied or kept them (EXI-4). An answer that copies nothing
       for another value (could not check, several entries that disagree,
       an entry outside the user's group) would leave them holding what the
       entry looked up before holds, and the save would keep that: a
       specimen saved beside another specimen's site. They are emptied
       then. A form that cannot be changed here is left as saved. */
    function current(){ return trim(QRID_WHEN.readRef(fieldName, null)); }
    var filledFor = current();
    var STALE_NOTE = "The fields this lookup fills were emptied: they held the values of the entry looked up before.";
    /* Empties the fields when they go with another value than the field
       holds now; says whether anything was emptied. */
    function dropStale(quiet){
      if(!OWNED_ANY || READ_ONLY || QRID_IS_SURVEY) return false;
      if(current() === filledFor) return false;
      var had = differsFromShown(allEmpty());
      emptyOwned(quiet);
      return had;
    }
    function returnsOf(V){ return (V && V.returns) ? V.returns : []; }
    /* What a found answer copies: the picked branch's fields get the values
       the server sent (as the page shows them: a date in the field's order),
       the other fields the rule owns are emptied. A field the answer does not
       name keeps what it holds. */
    function foundValues(V, values){
      var out = {}, mine = returnsOf(V);
      for(var vi2 = 0; vi2 < OWNED.length; vi2++){
        var of2 = OWNED[vi2];
        if(mine.indexOf(of2) < 0) out[of2] = "";
        else if(Object.prototype.hasOwnProperty.call(values, of2) && typeof values[of2] === "string") out[of2] = values[of2];
      }
      return out;
    }
    /* Why a found answer copied nothing: the fields keep what they hold, and
       the save leaves them too (UniversalValidator::returnsExists). */
    function keptNote(resp, emptied){
      if(resp.fill === "conflict"){
        var n = typeof resp.count === "number" && resp.count > 1 ? String(Math.floor(resp.count)) : "Several";
        if(emptied) return n + " saved entries hold this value with different values to copy, and the fields this lookup fills held the values of none of them, so they were emptied.";
        return n + " saved entries hold this value with different values to copy, so the fields this lookup fills are left as they are.";
      }
      if(resp.fill === "withheld" && emptied){
        return "It is saved outside your Data Access Group, so nothing is copied. " + STALE_NOTE;
      }
      if(resp.fill === "withheld"){
        return "It is saved outside your Data Access Group, so the fields this lookup fills are left as they are.";
      }
      return "";
    }
    /* A field as its form names it: the label in quotes, or the variable name
       in brackets when the page shows none. */
    function shownName(f){
      var a = QRID_fieldAnchor(f), t = a ? QRID_fieldLabel(a.el, f) : f;
      return t === f ? "[" + f + "]" : '"' + t + '"';
    }
    function amberLine(text){ return '<div style="margin-top:4px;color:#7a5c00">&#9888; ' + QRID_escapeHtml(text) + "</div>"; }
    /* Whether the fields show the values of one of the entries a conflict
       answer lists (each: field here -> text, as the page shows it). */
    function shownIsOption(V, options){
      for(var oi = 0; oi < options.length; oi++){
        if(options[oi] && typeof options[oi] === "object" && !differsFromShown(foundValues(V, options[oi]))) return true;
      }
      return false;
    }
    /* Whether what the lookup would copy differs from what the fields show. */
    function differsFromShown(vals){
      for(var k in vals){
        if(!Object.prototype.hasOwnProperty.call(vals, k)) continue;
        var rel = QRID_returnElement(k);
        if(!rel || typeof rel.value !== "string") continue;
        var cur = rel.value, text = String(vals[k]);
        if(cur === text) continue;
        if(NUMBERS[k] === true && cur !== "" && text !== "" && QRID_sameNumber(cur, text)) continue;
        return true;
      }
      return false;
    }
    function renderResp(resp, V, quiet){
      if(resp.state === "found"){
        styleMsg(msg, "ok");
        QRID_setModeState(input, "x", "ok");
        setGuard(false);
        var kept = returnsOf(V).length ? keptNote(resp) : "";
        /* Nothing to copy: the fields keep what they show only while it
           goes with this value. With the values the entries hold in hand
           ("options"), that is while they show one of them, as the save
           judges it (UniversalValidator::returnsExists); otherwise while
           the value is the one they were filled for. */
        var drop = false;
        if(kept && !READ_ONLY && !QRID_IS_SURVEY){
          var opts = (resp.fill === "conflict" && Object.prototype.toString.call(resp.options) === "[object Array]") ? resp.options : null;
          drop = opts ? !shownIsOption(V, opts) : current() !== filledFor;
          if(drop && !differsFromShown(allEmpty())) drop = false;
          if(drop) kept = keptNote(resp, true);
          else filledFor = current();
        }
        var html = "&#10003; Found" +
          (resp.record ? " (record <b>" + QRID_escapeHtml(String(resp.record)) + "</b>)" : "") + "." +
          (kept ? amberLine(kept) : "");
        msg.innerHTML = html;
        if(drop){
          emptyOwned(quiet);
        } else if(!kept && returnsOf(V).length && resp.values && typeof resp.values === "object" && READ_ONLY){
          if(differsFromShown(foundValues(V, resp.values))){
            msg.innerHTML = html + amberLine("The entry found now holds other values than this saved copy. This form cannot be changed here, so they are left as saved.");
          }
        } else if(!kept && returnsOf(V).length && resp.values && typeof resp.values === "object"){
          var at = seq, lost = fill(foundValues(V, resp.values), quiet);
          /* A write that set off a new judgement of this field (a "when"
             field it fills) left its own message: seq moved. */
          if(lost.length && seq === at){
            for(var lk = 0; lk < lost.length; lk++){
              html += amberLine("The value to copy into " + shownName(lost[lk]) + " is not offered on this page, so the field is left empty.");
            }
            msg.innerHTML = html;
          }
        } else if(!kept && returnsOf(V).length){
          /* found, with no values and no reason: the same test */
          if(dropStale(quiet)) msg.innerHTML = html + amberLine(STALE_NOTE);
        }
      } else if(resp.state === "not-found"){
        styleMsg(msg, "bad");
        QRID_setModeState(input, "x", "bad");
        setGuard(true, V.blockSave);
        /* filtered: saved, but in no entry that meets the rule's "where".
           The server says so to staff only; a survey gets the plain answer. */
        if(resp.filtered === true && !QRID_IS_SURVEY){
          msg.innerHTML = "&#10007; " + (V.whereMessage ? QRID_ruleHtml(V, "whereMessage")
            : "This value is saved, but not in an entry that meets this rule's conditions.") + V.snapshotNote;
        } else {
          msg.innerHTML = "&#10007; " + (V.message ? QRID_ruleHtml(V, "message")
            : "This value is not saved where it should be. Check it, or record it there first.") + V.snapshotNote;
        }
        if(READ_ONLY && returnsOf(V).length){
          var none = {};
          for(var ni = 0; ni < OWNED.length; ni++) none[OWNED[ni]] = "";
          if(differsFromShown(none)) msg.innerHTML += amberLine("This form cannot be changed here, so the fields this lookup fills are left as saved.");
        }
        emptyOwned(quiet);
      } else {
        unknown(V, resp.why, resp.throttled === true);
      }
    }
    /* The values a lookup for V sends, as the page holds them now: the value
       searched, then each match field. A match field this page does not
       carry (another form, another survey page) is left out: the server
       reads its saved value. The searched field, when this page carries it,
       goes too: the record being edited holds what the page shows there, not
       what was saved (EXS-6). */
    function lookupValues(V){
      var out = {};
      out[fieldName] = trim(QRID_WHEN.readRef(fieldName, null));
      for(var li = 0; li < V.locals.length; li++){
        var lf = V.locals[li];
        if(QRID_WHEN.has(lf, null)) out[lf] = trim(QRID_WHEN.readRef(lf, null));
      }
      if(V.selfIn && QRID_WHEN.has(V.selfIn, null)) out[V.selfIn] = trim(QRID_WHEN.readRef(V.selfIn, null));
      return out;
    }
    /* One lookup: its values and the branch values sent with them. */
    function lookupKey(values, cond){ return JSON.stringify([values, cond]); }
    var activeVariant = null;
    /* As for @UVUNIQUE (UNIQUE-3): ask again behind an answer of
       QRID_RECHECK_MS or older, which stands until the new one lands. The
       "found" answer of a rule that fills fields never comes here: check()
       asks anew before that one counts again. */
    function askAgain(key, payload, V){
      var t = QRID_ajaxTransport();
      if(!t || againKey === key) return;
      againKey = key;
      function settled(resp){
        if(againKey === key) againKey = null;
        var usable = !!resp && !resp.error && (resp.state === "found" || resp.state === "not-found");
        var old = answers.get(key);
        if(usable || old) answers.put(key, QRID_stampAnswer(usable ? resp : old));
        if(usable && shownKey === key && activeVariant === V && lookupKey(lookupValues(V), QRID_condValues(VS.all)) === key) renderResp(resp, V, false);
      }
      QRID_lookup(t, "exists-check", payload, settled, function(){ settled(null); });
    }
    var opening = true;
    function check(saving){
      /* Only the first judgement, made as the page opens, fills quietly. */
      var quiet = opening;
      opening = false;
      QRID_followWidget(input, msg, fieldName);
      shownKey = null;
      var act = QRID_activeVariants(VS);
      var nextVariant = act.length === 1 ? act[0] : null;
      if(activeVariant !== nextVariant){ ++seq; pendingKey = null; setPending(false); activeVariant = nextVariant; }
      if(!act.length){
        /* No branch applies, or "when" is false: the fields are emptied. A
           rule this page cannot judge at all (deferred, or a selector it
           cannot read) leaves them for the save. */
        if(!VS.unresolved && !QRID_CONFIG.dynamicDeferred) emptyOwned(quiet);
        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "x")){ setGuard(false); setPending(false); QRID_setModeState(input, "x", null); return; }
        inert(); return;
      }
      if(act.length > 1){ QRID_renderConflict(msg, input, act, "x"); setGuard(false); setPending(false); return; }
      var V = act[0];
      if(V.deferred){
        if(V.deferredWhy && !QRID_IS_SURVEY){
          QRID_renderDeferralNotice(msg, input, V.deferredWhy, "x", V.checkedOnSave === true);
          setGuard(false); setPending(false); QRID_setModeState(input, "x", null);
          return;
        }
        inert(); return;
      }
      /* Surveys are opt-in per rule, as for @UVUNIQUE. */
      if(QRID_IS_SURVEY && !V.surveys){ inert(); return; }
      /* A branch without "return": the fields the other branches fill are
         emptied, whatever the answer. */
      if(!returnsOf(V).length) emptyOwned(quiet);
      var vals = lookupValues(V), val = vals[fieldName];
      if(val === "" || QRID_isMissingCode(val)){ ++seq; pendingKey = null; inert(); emptyOwned(quiet); return; }
      for(var li = 0; li < V.locals.length; li++){
        if(!Object.prototype.hasOwnProperty.call(vals, V.locals[li])) continue;
        var lv = vals[V.locals[li]];
        /* A match field on this page that is blank: nothing to narrow by
           yet, and the fields keep what they hold (as the save does),
           unless they go with another value than this one (dropStale). */
        if(lv === "" || QRID_isMissingCode(lv)){ ++seq; pendingKey = null; inert(); dropStale(quiet); return; }
      }
      var payload = { field: fieldName, values: vals, cond: QRID_condValues(VS.all) };
      /* A record not saved yet: its id is REDCap's guess, so the server must
         not leave out a record another user saved under it since (EXI-12,
         as the @UVUNIQUE lookup says it). */
      if(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.newRecord === true) payload.newRecord = true;
      var key = lookupKey(vals, payload.cond);
      var cached = answers.get(key);
      /* A found answer of a rule that fills fields ages too: the entry it
         copies from may have changed since. Judging the field again after
         QRID_RECHECK_MS asks again; Save does not, it goes by what it has. */
      if(cached && cached.state === "found" && saving !== true && returnsOf(V).length && QRID_answerStale(cached)) cached = null;
      /* Any other answer the page has stands, at Save too, however old (see
         QRID_RECHECK_MS: Save never asks the server). The save waits only
         for a lookup already on its way. */
      if(cached){
        /* A cached answer is the latest word: an older request still in
           flight must not paint over it when it lands. */
        ++seq; pendingKey = null; setPending(false);
        shownKey = key;
        renderResp(cached, V, quiet);
        if(saving !== true && QRID_answerStale(cached)) askAgain(key, payload, V);
        return;
      }
      if(pendingKey === key) return;
      if(saving === true && unanswered.key === key){ ++seq; pendingKey = null; unknown(V, unanswered.why); return; }
      var t = QRID_ajaxTransport();
      if(!t){
        try { if(typeof console !== "undefined" && console.error) console.error("Universal REDCap Validation Toolkit: no AJAX transport for the lookup — rule inert."); } catch(e){}
        inert(); return;
      }
      var my = ++seq;
      pendingKey = key;
      /* pending: informative, and a save waits for the answer a short while
         (QRID_SAVE_HOLD_MS); no answer by then, or within QRID_PENDING_MS
         with no save, counts as "could not check" */
      styleMsg(msg, "info");
      msg.innerHTML = "&#8230; checking&hellip;";
      QRID_setModeState(input, "x", "info");
      setGuard(false);
      setPending(V.blockSave !== "off" || returnsOf(V).length > 0, returnsOf(V).length > 0);
      var lapse = function(){
        if(my === seq && pendingKey === key){
          ++seq; pendingKey = null; setPending(false);
          unanswered = { key: key, why: "no answer from the server" };
          unknown(V, unanswered.why);
        }
      };
      lapseNow = lapse;
      setTimeout(lapse, QRID_PENDING_MS);
      function render(err, resp){
        if(my !== seq) return;
        /* An answer for values the page no longer holds is stale too: a
           change no event reported (a date picker, an autocomplete pick,
           @SETVALUE) reaches check() only after the silent-change poll and
           the pause, and the answer may land before. check() asks again. */
        if(lookupKey(lookupValues(V), QRID_condValues(VS.all)) !== key) return;
        pendingKey = null;
        setPending(false);
        if(err || !resp || resp.error || (resp.state !== "found" && resp.state !== "not-found" && resp.state !== "unknown")){
          try { if(typeof console !== "undefined" && console.error) console.error("Universal REDCap Validation Toolkit: lookup failed — " + (err || (resp && resp.error) || "bad response")); } catch(e){}
          unanswered = { key: key, why: null };
          unknown(V, null); return;
        }
        /* "unknown", a throttled server included: Save does not ask it
           again, and nothing waits for the limit to clear */
        if(resp.state !== "unknown"){ answers.put(key, QRID_stampAnswer(resp)); shownKey = key; }
        else unanswered = { key: key, why: resp.why || null };
        renderResp(resp, V, quiet);
      }
      QRID_lookup(t, "exists-check", payload, function(r){ render(null, r); }, function(e){ render(e, null); });
    }
    /* Typing clears the verdict; change and blur ask. */
    function watchTyping(name, el){
      if(!el || !el.addEventListener) return;
      el.addEventListener("input", function(){
        dirty[name] = true;
        shownKey = null;        /* an answer asked anew is for a value no longer here */
        if(name === fieldName || msg.style.display !== "none"){ ++seq; pendingKey = null; inert(); }
      });
      var settleNow = function(){ dirty[name] = false; check(); };
      el.addEventListener("change", settleNow);
      el.addEventListener("blur", settleNow);
    }
    watchTyping(fieldName, input);
    /* Save re-judges the field first, typing or not: the click ends the
       typing, and a change no event reported (REDCap's radio "reset" link)
       must not leave a stale verdict deciding the save. A value with no
       answer yet is asked now, and the save waits for it a short while. */
    if(GITEM){
      GITEM.__qridRecheck = function(){ for(var dk in dirty) dirty[dk] = false; check(true); };
      GITEM.__qridLookup = true;
      GITEM.__qridGiveUp = function(){ if(lapseNow) lapseNow(); };
    }
    /* Anything else that changes (REDCap's date picker or autocomplete without
       a native event, a "match" field, a "when" field) reaches the shared
       when-registry. Asked after a pause, and only when nobody is typing. */
    var settle = QRID_debounced(function(){ if(!typing()) check(); });
    var selfWatch = QRID_WHEN.gateFor("[" + fieldName + "]<>''", null);
    if(selfWatch) selfWatch.onChange(settle);
    for(var vi = 0; vi < VS.all.length; vi++){
      if(VS.all[vi].gate){
        VS.all[vi].gate.onChange(settle);
        /* Typing in a text field a "when" condition reads is typing too. */
        var grefs = VS.all[vi].gate.refs ? VS.all[vi].gate.refs() : [];
        for(var gr = 0; gr < grefs.length; gr++){
          var gname = grefs[gr][0];
          if(grefs[gr][1] !== null || typeof gname !== "string" || Object.prototype.hasOwnProperty.call(dirty, gname)) continue;
          var gel = QRID_findAnchor(gname);
          if(QRID_typedAnchor(gel, gname)){ dirty[gname] = false; watchTyping(gname, gel); }
        }
      }
      var watched = VS.all[vi].locals.slice();
      if(VS.all[vi].selfIn) watched.push(VS.all[vi].selfIn);
      for(var lj = 0; lj < watched.length; lj++){
        var lname = watched[lj];
        if(!Object.prototype.hasOwnProperty.call(dirty, lname)){ dirty[lname] = false; watchTyping(lname, QRID_findAnchor(lname)); }
        var lw = QRID_WHEN.gateFor("[" + lname + "]<>''", null);
        if(lw) lw.onChange(settle);
      }
    }
    check();
    return true;
  }
  (QRID_CONFIG.fields || []).forEach(function(f){
    QRID_registerValidator(f, { type: "exists", mode: { exists: true, configError: configError } });
  });
  function boot(){
    if(configError){
      var missing = (QRID_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_CONFIG.fields || []).slice();
    /* the page's one late-render timer and observer (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- pooled-field validator (factory: one instance per config/rule) ---- */
/* Chips a pooled field shows in full, the height of the box that holds more,
   and how many of the wrong ones stand above that box. */
var QRID_POOLED_CHIPS_FREE = 24, QRID_POOLED_CHIPS_PX = 170, QRID_POOLED_WRONG_MAX = 12;
function QRIDPooledInit(QRID_MULTI_CONFIG){
  var ALPHA = "ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";

  /* ---- one validation VARIANT: the whole mode-resolution + parser closure,
     built once per rule (legacy) or once per branch (branch rules). ---- */
  function makeVariant(cfg){

  /* ---- resolve the accepted ID formats from the config ----
     One rule = one or more ALTERNATES, each with its own pattern and its own
     check algorithm. A legacy scalar rule normalizes to exactly one alternate,
     so everything below is a single loop over ALTS rather than two code paths.
     CHECK_MODE/REGEX_ONLY become rule-level summaries: a MIXED rule is both. */
  var configError = cfg.configErrorOverride || "";
  var A0 = QRID_alternatesOf(cfg);
  configError = configError || A0.error;
  var ALTS = A0.list, HAS_ALTS = !!(cfg.alternates != null && cfg.alternates !== "");
  for(var ai = 0; ai < ALTS.length && !configError; ai++){
    var A = ALTS[ai], an = QRID_altName(A, ai);
    if(A.algorithm !== "none" && !Q.ALGORITHMS[A.algorithm]){
      configError = "Unknown algorithm \"" + A.algorithm + "\"" +
        (HAS_ALTS ? " on " + an : "") + ". Valid: " + Object.keys(Q.ALGORITHMS).join(", ") + ".";
      break;
    }
    A.check = (A.algorithm !== "none");
    if(A.pattern){
      var gA = QRID_gatePattern(A.pattern, HAS_ALTS ? an : "");
      if(gA.error){ configError = gA.error; break; }
      A.re = gA.re;
    } else { A.re = null; }
    A.regexOnly = (!A.check && !!A.re);
    if(!A.check && !A.regexOnly){
      configError = (HAS_ALTS ? an + ": algorithm" : "algorithm") + " is \"none\" and no " +
        (HAS_ALTS ? "pattern" : "idPattern") + " is set — nothing to validate. " +
        "Set the check algorithm your IDs were minted with, or (for a legacy project " +
        "without check characters) set " + (HAS_ALTS ? "pattern" : "idPattern") + " to your ID regex.";
      break;
    }
    A.source = A.source || "normalized_id";
    if(A.check && A.source !== "normalized_id" && A.source !== "digits_only" && A.source !== "sequence_only"){
      configError = 'Unknown source "' + A.source + '"' + (HAS_ALTS ? " on " + an : "") +
        " — use normalized_id, digits_only or sequence_only.";
      break;
    }
    A.scheme = A.check ? Q.makeScheme({
      algorithm: A.algorithm, source: A.source,
      placement: "append", delimiter: "-",
      normalize_rules: { strip_delimiters: A.strip || "", uppercase: true,
                         unify_unicode_dashes: true, keep_only: null },
      enabled: true
    }) : null;
    A.nCheck = A.check ? Q.ALGORITHMS[A.algorithm].nCheckChars : 0;
  }
  /* rule-level summaries, kept for the render layer and the public mode object */
  var CHECK_MODE = false, REGEX_ONLY = false, MIXED = false;
  if(!configError){
    var nChk = 0;
    for(var si = 0; si < ALTS.length; si++) if(ALTS[si].check) nChk++;
    CHECK_MODE = nChk > 0;
    REGEX_ONLY = nChk === 0;
    MIXED      = nChk > 0 && nChk < ALTS.length;
  }
  /* ---- validate the length configuration ---- */
  function isPosInt(x){ return typeof x === "number" && isFinite(x) && x > 0 && x % 1 === 0; }
  /* Two sources of truth for one fact is the bug this repo keeps re-litigating:
     with alternates, lengths are declared per alternate and the rule-level keys
     must be absent. That also makes the idMaxLen < 2 x idMinLen branch below
     unreachable on the alternates path — only the union test survives. */
  if(!configError && HAS_ALTS){
    if(cfg.idPattern) configError = "a rule with \"alternates\" must not also set a rule-level " +
      "\"pattern\" — give each alternate its own.";
    else if(cfg.idLengths != null || cfg.idMinLen !== undefined || cfg.idMaxLen !== undefined)
      configError = "a rule with \"alternates\" must not also set rule-level \"idLengths\", " +
        "\"idMinLen\" or \"idMaxLen\" — give each alternate its own \"lengths\".";
    else for(var qi = 0; qi < ALTS.length; qi++)
      if(!ALTS[qi].lengths){
        configError = QRID_altName(ALTS[qi], qi) + " needs \"lengths\" — a pooled rule splits a run " +
          "at member boundaries, so every format must say how long its IDs are.";
        break;
      }
  }
  var minLen = cfg.idMinLen === undefined ? 8 : cfg.idMinLen;
  var maxLen = cfg.idMaxLen === undefined ? 14 : cfg.idMaxLen;
  var LENS = [];
  if(!configError && HAS_ALTS){
    /* The safety proofs below are properties of the WHOLE length universe, not
       of one alternate: two alternates that are individually safe ([9] and
       [5,4]) are jointly unsafe, because 9 = 5 + 4 lets one 9-char window
       swallow a real 5 and a real 4. So the union is what gets tested. */
    var _uSeen = {};
    for(var ui = 0; ui < ALTS.length; ui++)
      for(var uj = 0; uj < ALTS[ui].lengths.length; uj++){
        var uL = ALTS[ui].lengths[uj];
        if(!_uSeen[uL]){ _uSeen[uL] = 1; LENS.push(uL); }
      }
    LENS.sort(function(a, b){ return a - b; });
    minLen = LENS[0]; maxLen = LENS[LENS.length - 1];
    if(maxLen > QRID_MAX_ID_LEN){
      configError = "ID lengths above " + QRID_MAX_ID_LEN + " characters are not supported.";
    } else {
      var swA = QRID_swallowSum(LENS);
      if(swA) configError = "the alternates produce ID lengths " + LENS.join(", ") + ", and " +
        swA.target + " = " + swA.parts.join(" + ") + " — one \"member\" could swallow " +
        swA.parts.length + " real ones and still verify, so a mis-scan would be reported as a " +
        "clean ID. Give the alternates lengths where no length is the sum of two or more others, " +
        "or split them into separate fields.";
    }
  } else if(!configError && cfg.idLengths != null){
    var lensCfg = cfg.idLengths;
    if(!(lensCfg instanceof Array) || !lensCfg.length || !lensCfg.every(isPosInt)){
      configError = "idLengths must be a list of positive whole numbers, e.g. [10] — got " +
        JSON.stringify(lensCfg) + ".";
    } else {
      /* Deduplicate (and integer-normalize) to mirror the server's pooledState
         (array_unique + intval), so the length count, the sum-swallow check, and
         the per-rule scan cap are all computed from the same |LENS| on both
         runtimes (F6 — a duplicate length otherwise shrank only the browser's
         scan cap, so a mid-length pooled value got no client verdict but was
         still audited server-side). */
      var _seenL = {};
      LENS = [];
      lensCfg.forEach(function(x){ var n = x | 0; if(!_seenL[n]){ _seenL[n] = 1; LENS.push(n); } });
      LENS.sort(function(a, b){ return a - b; });
      minLen = LENS[0]; maxLen = LENS[LENS.length - 1];
      if(LENS.length > QRID_MAX_LEN_CHOICES){
        configError = "idLengths lists " + LENS.length + " lengths — at most " +
          QRID_MAX_LEN_CHOICES + " are supported.";
      } else if(maxLen > QRID_MAX_ID_LEN){
        configError = "ID lengths above " + QRID_MAX_ID_LEN + " characters are not supported.";
      }
      /* a member length reachable by adding two OR MORE of the others would let
         one token swallow that many real members */
      if(!configError){
        var sw = QRID_swallowSum(LENS);
        if(sw) configError = "idLengths " + JSON.stringify(LENS) + " is unsafe: " +
          sw.target + " = " + sw.parts.join(" + ") + ", so one \"member\" could swallow " +
          sw.parts.length + " real ones. Split such projects into separate fields/rules.";
      }
    }
  } else if(!configError){
    if(!isPosInt(minLen) || !isPosInt(maxLen)){
      configError = "idMinLen/idMaxLen must be positive whole numbers.";
    } else if(maxLen < minLen){
      configError = "idMaxLen (" + maxLen + ") is smaller than idMinLen (" + minLen + ").";
    } else if(maxLen >= 2 * minLen){
      configError = "idMaxLen (" + maxLen + ") must be LESS than 2 x idMinLen (" + (2 * minLen) +
        ") so one \"member\" can never swallow two real ones. Narrow the range, or set idLengths " +
        "to your exact ID length(s).";
    } else if(maxLen > QRID_MAX_ID_LEN){
      /* cap BEFORE the range loop below — a huge range must not even allocate */
      configError = "idMaxLen (" + maxLen + ") is above the supported maximum of " + QRID_MAX_ID_LEN + ".";
    }
    if(!configError){
      minLen = Math.max(minLen, ALTS[0].nCheck + 1);
      for(var _L = minLen; _L <= maxLen; _L++) LENS.push(_L);
    }
  }
  /* Every alternate that did not declare its own lengths inherits the rule-level
     set — which is exactly the legacy single-alternate case, so PAIRS below is
     byte-for-byte today's LENS and the DP is unchanged. */
  var PAIRS = [], RESCAN = [];
  if(!configError){
    for(var pi2 = 0; pi2 < ALTS.length; pi2++)
      if(!ALTS[pi2].lengths) ALTS[pi2].lengths = LENS;
    /* Bucketed, NOT sorted: length ascending on the outside keeps the DP's
       early `break` valid and preserves "shortest member wins ties"; declaration
       order on the inside gives precedence. A comparator would order ties
       differently on PHP 7.4, where usort is not stable, and the two runtimes
       would silently disagree.
       The winning alternate's identity never reaches a segment, so two
       alternates accepting one token produce identical output and betterThan
       needs no extra criterion. Feed alternate identity into the DP score and
       that guarantee is gone. */
    for(var li3 = 0; li3 < LENS.length; li3++){
      /* Shape ownership: the check-bearing alternates that also produce IDs of
         this length. A token any of them shapes as its own must pass that
         check, so a format-only pair here may not accept it (verifiesAs). A
         null entry is a check-bearing alternate without a pattern, which owns
         every token of its lengths. Twin of pooledState's owners (php). */
      var owners = [];
      for(var oj = 0; oj < ALTS.length; oj++)
        if(ALTS[oj].check && ALTS[oj].lengths.indexOf(LENS[li3]) >= 0) owners.push(ALTS[oj].re);
      for(var aj = 0; aj < ALTS.length; aj++)
        if(ALTS[aj].lengths.indexOf(LENS[li3]) >= 0)
          PAIRS.push({ len: LENS[li3], alt: aj, a: ALTS[aj], owners: ALTS[aj].regexOnly ? owners : [] });
    }
    for(var ri = 0; ri < PAIRS.length; ri++)
      if(PAIRS[ri].a.check && PAIRS[ri].a.re) RESCAN.push(PAIRS[ri]);
    if(!PAIRS.length){
      configError = "no candidate ID length survived — check the declared lengths.";
    } else if(PAIRS.length > QRID_MAX_LEN_CHOICES){
      /* the same bound the single-format rule has always had: this IS the
         candidate list the parser walks at every position (PER-002) */
      configError = "the rule declares " + PAIRS.length + " format/length combinations — at most " +
        QRID_MAX_LEN_CHOICES + " are supported.";
    }
  }
  if(!configError && cfg.expectedIds != null
     && (!isPosInt(cfg.expectedIds) || cfg.expectedIds > QRID_MAX_EXPECTED)){
    configError = "expectedIds must be a positive whole number up to " + QRID_MAX_EXPECTED + ".";
  }
  if(!configError && cfg.keepChars){
    var keepCfg = String(cfg.keepChars);
    if(keepCfg.length > QRID_MAX_KEEP){
      configError = "keepChars is limited to " + QRID_MAX_KEEP + " characters.";
    } else if(/[^\x20-\x7E]/.test(keepCfg)){
      configError = "keepChars must contain printable ASCII characters only " +
        "(Unicode dashes in VALUES are unified automatically before checking).";
    }
  }

  /* Mirror study_id_patterns.validate_concatenated_ids cleaning: unify unicode
     dashes, uppercase, then keep ONLY A-Z 0-9 (+ configured keepChars) — so
     spaces, commas, newlines and stray separators all disappear before splitting.
     Also automatically kept: the check algorithm's special characters (e.g. the
     "*" that iso7064_mod37_2 can emit) and any literal separator the ID regex
     itself uses (-, /, _, ...), so the printed form still matches. */
  function keepFor(A){
    var K = ALPHA + (cfg.keepChars || "");
    if(A.check){
      var CA = Q.ALGORITHMS[A.algorithm].checkAlphabet || "";
      for(var _c = 0; _c < CA.length; _c++)
        if(K.indexOf(CA.charAt(_c)) < 0) K += CA.charAt(_c);
    }
    if(A.re){
      var _lit = QRID_patternLiterals(A.pattern);
      for(var _li = 0; _li < _lit.length; _li++)
        if(K.indexOf(_lit.charAt(_li)) < 0) K += _lit.charAt(_li);
    }
    return K;
  }
  /* clean() runs ONCE over the whole pooled string, before anything is split,
     so there is one KEEP set for the field: the union over the alternates.
     That union is also a hazard — an algorithm that can emit "*" would make "*"
     survive for a sibling alternate that cannot contain it, changing the string
     recorded for that sibling. checkFragment refuses a rule whose alternates
     disagree about KEEP unless the designer declares the union in keepChars. */
  var KEEP = ALPHA + (cfg.keepChars || "");
  if(!configError){
    for(var ki = 0; ki < ALTS.length; ki++){
      var Ki = keepFor(ALTS[ki]);
      for(var kc = 0; kc < Ki.length; kc++)
        if(KEEP.indexOf(Ki.charAt(kc)) < 0) KEEP += Ki.charAt(kc);
    }
  }
  function clean(v){
    return Q.normalize(v, { strip_delimiters: "", uppercase: true, unify_unicode_dashes: true,
      keep_only: KEEP });
  }
  /* The separators the person typed. clean() drops them, so the end of one ID
     could join the next: in "WKFT9ERJ0X, M81E4KSTDM" a wrong second ID read as
     WKFT9ERJ and 0XM81E4KSTDM, "all verified" (VALIDATE-1). No ID runs past a
     comma, a semicolon, a tab or a line break. A space or "|" may stand inside
     a printed ID ("FC1 0589C"), so an ID runs past one only when it is made of
     whole words. Jammed IDs have no separator and are cut by the check
     character alone, as before. A separator that can be part of an ID (KEEP)
     is none. Twin of pooledMarks (php).
     Returns {s: the cleaned text, at: what stands before each character of s:
     0 nothing, 1 a space or "|", 2 a comma, semicolon, tab or line break}. */
  function marks(v){
    var parts = String(v).split(/([,;|\s]+)/), s = "", at = [], level = 0;
    for(var p = 0; p < parts.length; p++){
      var word = parts[p];
      if(p % 2){
        var kept = "";
        for(var q = 0; q < word.length; q++){
          var sep = word.charAt(q);
          if(KEEP.indexOf(sep) >= 0) kept += sep;
          else level = Math.max(level, /[,;\t-\r\u2028\u2029]/.test(sep) ? 2 : 1);
        }
        word = kept;
      }
      word = clean(word);
      for(var k = 0; k < word.length; k++){ at.push(k === 0 && s !== "" ? level : 0); if(k === 0) level = 0; }
      s += word;
    }
    return { s: s, at: at };
  }
  /* Per-rule scan cap: the full QRID_MAX_POOLED_LEN unless this rule's length
     configuration makes parsing expensive, in which case the cap shrinks so
     one parse stays inside QRID_POOLED_WORK_BUDGET char-ops (PER-002). Mirrors
     CheckCharacter::pooledScanCap (php) — keep the formula identical. */
  /* PAIRS, not LENS: the candidate list the parser walks at every position is
     now (alternate, length) pairs. For a single-format rule PAIRS.length IS
     LENS.length, so every existing rule keeps exactly the cap it has today. */
  var SCAN_CAP = configError ? QRID_MAX_POOLED_LEN : Math.min(QRID_MAX_POOLED_LEN,
    Math.max(256, Math.floor(QRID_POOLED_WORK_BUDGET / ((PAIRS.length || 1) * (maxLen || 1)))));
  /* Does THIS alternate accept the token? Check mode: the check character
     verifies (and the shape matches, when a pattern is also given) — the check
     char alone marks where one ID ends and the next begins. Regex-only
     (legacy projects, no check character): the shape IS the whole test. */
  function verifiesAs(P, t){
    if(P.a.re && !P.a.re.test(t)) return false;
    if(P.a.regexOnly){
      /* a check-bearing family shapes this token as its own: its check
         decides, never a format-only sibling of the same length */
      for(var oi = 0; oi < P.owners.length; oi++)
        if(!P.owners[oi] || P.owners[oi].test(t)) return false;
      return true;
    }
    return Q.validateIdCheck(t, P.a.scheme);
  }
  function parse(raw){
    /* over-budget input: no verdict at all (null), never a slow parse — the
       server bails identically, so the two runtimes cannot disagree here */
    if(QRID_codePointLen(raw) > SCAN_CAP) return null;
    var marked = marks(raw), s = marked.s, at = marked.at;
    var N = s.length;
    /* Optimal segmentation into verified members + junk, scored lexicographically:
         1. MAXIMIZE the number of verified members,
         2. then MINIMIZE the number of junk runs,
         3. then MINIMIZE the longest member length,
         4. then PREFER SHORTER members overall (= more junk characters).
       (1) defeats chance check-collisions that would swallow several members
       into one verifying blob. (2) keeps clean pools clean (zero junk runs) and
       stops 1-in-36 prefix collisions from shaving a member and leaving crumbs.
       (3) breaks equal-junk ties toward ordinary-length members (phantoms are
       freak-length). (4) final determinism.
       STRUCTURAL GUARANTEE: with idMaxLen < 2 x idMinLen (the defaults: 14 < 16)
       no single token can span two real members, so merged-member phantoms are
       impossible by construction — a false "all verified" then requires the
       corrupted member ITSELF to carry a valid check (the irreducible ~1-in-36
       residual that any single-check-character system has, same as the
       single-ID field). That holds for jammed IDs when the rule takes ONE length;
       with a range of lengths the end of one ID can join the next, so the
       separators the person typed are kept as marks and bound every member
       (marks()).
       1b, between 1 and 2: FEWEST members that run past a space or "|", so
       "FC1-0589C ZZ" is one ID and leftover text, not FC10589CZZ.
       sc[i] = best score for suffix s[i:]; move = member length, 0 = junk char. */
    var sc = new Array(N + 1);
    sc[N] = { tok: 0, over: 0, maxL: 0, runs: 0, chars: 0, startsJunk: false, move: -1 };
    /* the first mark after i: wall[i] one no member runs past, word[i] any */
    var wall = new Array(N + 1), word = new Array(N + 1);
    wall[N] = word[N] = N;
    for(var wi = N - 1; wi >= 0; wi--){
      wall[wi] = (wi + 1 < N && at[wi + 1] === 2) ? wi + 1 : wall[wi + 1];
      word[wi] = (wi + 1 < N && at[wi + 1] > 0) ? wi + 1 : word[wi + 1];
    }
    function wholeWords(from, to){ return (from === 0 || at[from] > 0) && (to === N || at[to] > 0); }
    function betterThan(a, b){
      if(a.tok !== b.tok) return a.tok > b.tok;     /* most members            */
      if(a.over !== b.over) return a.over < b.over; /* fewest across a space   */
      if(a.runs !== b.runs) return a.runs < b.runs; /* fewest junk gaps        */
      if(a.maxL !== b.maxL) return a.maxL < b.maxL; /* no freak-length members */
      return a.chars > b.chars;                     /* shorter members overall */
    }
    for(var i = N - 1; i >= 0; i--){
      var c = sc[i + 1];
      var best = { tok: c.tok, over: c.over, maxL: c.maxL, runs: c.runs + (c.startsJunk ? 0 : 1),
                   chars: c.chars + 1, startsJunk: true, move: 0 };
      for(var li = 0; li < PAIRS.length; li++){    /* length-ascending: shortest member wins ties */
        var L = PAIRS[li].len;
        if(L > wall[i] - i) break;
        var over = L > word[i] - i;
        if(over && !wholeWords(i, i + L)) continue;
        if(!verifiesAs(PAIRS[li], s.substr(i, L))) continue;
        var ch = sc[i + L];
        var cand = { tok: ch.tok + 1, over: ch.over + (over ? 1 : 0), maxL: (L > ch.maxL ? L : ch.maxL),
                     runs: ch.runs, chars: ch.chars, startsJunk: false,
                     move: L, alt: PAIRS[li].alt };
        if(betterThan(cand, best)) best = cand;
      }
      sc[i] = best;
    }
    /* runs of leftover text as [from, to): cut where no member may run past */
    var segs = [], pos = 0, from = -1;
    function flushJunk(){ if(from >= 0){ segs.push({type:"junk", from: from, to: pos}); from = -1; } }
    while(pos < N){
      var m = sc[pos].move;
      if(m > 0 || at[pos] === 2) flushJunk();
      if(m > 0){
        /* WHICH alternate won is already known here — carry it rather than
           re-deriving it later. A second pass that re-matched by pattern could
           credit a different, more permissive alternate than the one the parser
           actually verified through, and then report a check-verified member as
           shape-only. This records the winning pair; it is still not an input to
           betterThan, so segmentation stays deterministic. */
        segs.push({type:"id", id: s.substr(pos, m), valid: true, alt: sc[pos].alt});
        pos += m;
      } else {
        if(from < 0) from = pos;
        pos++;
      }
    }
    flushJunk();
    /* Re-scan junk runs for well-formed-but-wrong-check members so they surface
       as their own X chips instead of anonymous leftover text.
       Only CHECK-BEARING alternates that carry a pattern take part: for a
       regex-only alternate the shape IS the test, so a leftover matching its
       shape would already be a member, and stamping valid:false on it would
       report a check-character error against an ID that has no check character. */
    var out = [];
    /* What is left of a run. A word of its own whose length is an ID length of
       a check-bearing format without a pattern is an ID whose check character
       fails: nothing else tells that format's IDs from other text. */
    function leftover(a, b){
      while(a < b){
        var e = Math.min(word[a], b), bare = -1;
        for(var bi = 0; bi < PAIRS.length && bare < 0 && wholeWords(a, e); bi++)
          if(PAIRS[bi].len === e - a && PAIRS[bi].a.check && !PAIRS[bi].a.re) bare = PAIRS[bi].alt;
        out.push(bare < 0 ? {type:"junk", text: s.slice(a, e)} : {type:"id", id: s.slice(a, e), valid: false, alt: bare});
        a = e;
      }
    }
    for(var g = 0; g < segs.length; g++){
      if(segs[g].type !== "junk"){ out.push(segs[g]); continue; }
      var p0 = segs[g].from, end = segs[g].to, left = p0;
      while(p0 < end && RESCAN.length){
        var hit = 0;
        /* Only lengths the rule actually DECLARES, and only for the alternate
           that declares them. This walked the contiguous range minLen..maxLen,
           so idLengths [10,12] tested length 11 and could stamp an "invalid
           ID" chip the segmentation pass can never produce — an error message
           naming a length the rule forbids. Length ascending outer, alternate
           order inner, so the shortest hit still wins. */
        var hitAlt = -1;
        for(var li2 = 0; li2 < RESCAN.length && !hit; li2++){
          var L2 = RESCAN[li2].len;
          if(L2 > end - p0) break;                /* RESCAN is length-ascending */
          if(L2 > word[p0] - p0 && !wholeWords(p0, p0 + L2)) continue;
          if(RESCAN[li2].a.re.test(s.substr(p0, L2))){ hit = L2; hitAlt = RESCAN[li2].alt; }
        }
        if(hit){
          leftover(left, p0);
          out.push({type:"id", id: s.substr(p0, hit), valid: false, alt: hitAlt});
          p0 += hit;
          left = p0;
        } else p0++;
      }
      leftover(left, end);
    }
    return out;
  }
  var BLOCK = cfg.blockSave || "off";
  if(BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){
    configError = configError || 'blockSave must be "off", "confirm" or "hard" — got "' + BLOCK + '".';
  }
  /* optional "when" condition: null when absent (no behavior change) */
  var GATE = configError ? null : QRID_WHEN.gateFor(cfg.when, cfg.whenAst, QRID_BLANK_INERT, cfg.caseSensitive === true);
  return { configError: configError, clean: clean, parse: parse, scanCap: SCAN_CAP,
           alts: ALTS,
           expectedIds: (cfg.expectedIds == null ? null : cfg.expectedIds),
           blockSave: BLOCK, gate: GATE,
           when: (typeof cfg.when === "string" && cfg.when !== "") ? cfg.when : null,
           mode: { check: CHECK_MODE, regexOnly: REGEX_ONLY, mixed: MIXED,
                   alternates: ALTS.length } };
  }
  /* ---- end makeVariant ---- */

  var VS = QRID_buildVariants(QRID_MULTI_CONFIG, makeVariant);
  var configError = VS.configError;
  var IS_BRANCH = !!(QRID_MULTI_CONFIG.branches && QRID_MULTI_CONFIG.branches.length);
  var ANY_BLOCK = VS.firstBlock !== "off";
  var V0 = VS.all[0];
  var api = { clean: V0.clean, parse: V0.parse,        /* exposed for testing / power users */
              alts: V0.alts,
              mode: { check: V0.mode.check, regexOnly: V0.mode.regexOnly,
                      mixed: V0.mode.mixed, alternates: V0.mode.alternates,
                      configError: configError } };
  UV_lastPooled = api;                                 /* namespace .lastPooled */
  (QRID_MULTI_CONFIG.fields || []).forEach(function(f){
    UV_pooledVariants[f] = VS;
    if(IS_BRANCH){
      QRID_registerValidator(f, { type: "pooled", branch: true,
        branches: VS.all.map(function(V){ return { when: V.when, mode: V.mode, parse: V.parse, clean: V.clean }; }),
        active: function(){ return QRID_activeVariants(VS); } });
      return;
    }
    QRID_registerValidator(f, { type: "pooled", mode: api.mode, parse: V0.parse, clean: V0.clean });
  });

  function esc(t){ return String(t).replace(/&/g, "&amp;").replace(/</g, "&lt;"); }
  function chip(text, kind, label){
    /* Color families: hard problems (bad check character AND junk that is not
       an ID) are red; a DUPLICATE of a valid ID is a warning, not an error —
       amber. Amber #8a5500 on #fbf6e8 measures 5.7:1 and red #c62828 on
       #fbeceb 4.9:1 — WCAG 2.2 AA for normal text needs 4.5:1, and chips are
       12px (A11Y-002). Every state also has a non-color mark
       (check / circled-x / cross / question mark).
       "fmt" is a member accepted by a FORMAT-ONLY alternate in a mixed rule:
       it is not an error, but it did not have a check character to verify, and
       a green tick beside genuinely verified members would over-claim. Grey +
       a circle mark, and the same 4.5:1 floor (#4a4a4a on #f2f2f2 = 8.9:1). */
    var c = (kind === "ok") ? "#bcd9bd;background:#eef7ef;color:#2e7d32"
          : (kind === "fmt") ? "#cfcfcf;background:#f2f2f2;color:#4a4a4a"
          : (kind === "dup") ? "#e6d4a8;background:#fbf6e8;color:#8a5500"
          : "#e0b4b0;background:#fbeceb;color:#c62828";   /* bad + junk share red */
    var mark = (kind === "ok") ? "&#10003;&nbsp;"
             : (kind === "fmt") ? "&#9675;&nbsp;"          /* open circle = shape only */
             : (kind === "dup") ? "&#8855;&nbsp;"          /* circled x = scanned again */
             : (kind === "bad") ? "&#10007;&nbsp;" : "?&nbsp;";
    var suffix = (kind === "dup") ? "&nbsp;(again!)" : "";
    /* the alternate's name is project configuration, so it is escaped like any
       other setting that reaches innerHTML (UV-001) */
    if(label) suffix += '&nbsp;<span style="opacity:.7">' + QRID_escapeHtml(label) + "</span>";
    return '<span style="display:inline-block;margin:2px 4px 2px 0;padding:2px 8px;border-radius:10px;' +
      'font-family:monospace;font-size:12px;border:1px solid ' + c + '">' + mark + text + suffix + '</span>';
  }
  function render(msg, input){
    /* which variant applies right now? (see the single factory) */
    var act = QRID_activeVariants(VS);
    if(!act.length){
      input.__qridInvalid = false;
      /* inert — unless no branch could be CHOSEN at all (M-01). */
      if(QRID_renderRuleDeferral(msg, input, QRID_MULTI_CONFIG, "check")){ QRID_setModeState(input, "check", null); return; }
      QRID_clearCheckMsg(msg, input);
      return;
    }
    if(act.length > 1){
      QRID_renderConflict(msg, input, act, "check");
      return;
    }
    var V = act[0];
    input.__qridBlockMode = V.blockSave;   /* the ACTIVE variant governs blocking */
    var v = (input.value || "").trim();
    if(!v || QRID_isMissingCode(v)){
      QRID_clearCheckMsg(msg, input);
      input.__qridInvalid = false;
      return;
    }
    if(QRID_codePointLen(v) > V.scanCap){
      msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
        "font-size:13px;font-family:inherit;border:1px solid #e0b4b0;background:#fbeceb;color:#c62828";
      msg.innerHTML = "&#10007; The IDs were not read: this box has more than " + V.scanCap +
        " characters. Put fewer IDs in one box." + V.snapshotNote;
      QRID_setModeState(input, "check", "bad"); input.__qridInvalid = true;
      QRID_setModeState(input, "check", "bad");
      return;
    }
    var segs = V.parse(v);
    var ids = segs.filter(function(x){ return x.type === "id"; });
    var junkSegs = segs.filter(function(x){ return x.type === "junk"; });
    var bad = ids.filter(function(x){ return !x.valid; });
    var seen = Object.create(null), dups = 0;
    ids.forEach(function(x){ if(seen[x.id]) dups++; seen[x.id] = true; });
    var expected = V.expectedIds;
    var problems = [];
    if(!ids.length) problems.push("no ID could be read");
    if(bad.length) problems.push(QRID_IS_SURVEY
      ? bad.length + (bad.length > 1 ? " IDs look mistyped, please check them" : " ID looks mistyped, please check it")
      : bad.length + " check-character mismatch" + (bad.length > 1 ? "es" : ""));
    if(junkSegs.length) problems.push("leftover text that is not an ID");
    if(dups) problems.push(dups + " duplicate" + (dups > 1 ? "s" : ""));
    if(expected && ids.length !== expected) problems.push(ids.length + (ids.length === 1 ? " ID" : " IDs") + " read but " + expected + " expected");
    var ok = (problems.length === 0);
    msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;" +
      "font-size:13px;font-family:inherit;border:1px solid " +
      (ok ? "#bcd9bd;background:#eef7ef;color:#2e7d32" : "#e0b4b0;background:#fbeceb;color:#c62828");
    /* Which alternate claimed each member? Declaration order, computed after
       segmentation — reporting only, never an input to the DP score. */
    /* COR-005: member text is attacker-ish input for a plain object — a token
       reading "constructor" must not inherit prototype members and corrupt
       the lookups. Same prototype-free map the other registries use. */
    var nFmtOnly = 0;
    if(V.alts){
      ids.forEach(function(x){
        if(!x.valid) return;
        /* the alternate the PARSER verified through, carried on the segment.
           Re-matching by pattern here credited whichever alternate accepted the
           shape FIRST, so a permissive format-only sibling could take credit
           for a member that had in fact been check-verified — and the summary
           then told the reader the field carries no check character. */
        var k = (typeof x.alt === "number") ? x.alt : -1;
        if(k >= 0 && V.alts[k] && V.alts[k].regexOnly) nFmtOnly++;
      });
    }
    /* A MIXED rule can say neither "all verified" nor "no check character in
       this project" — both are false when some families carry a check character
       and others do not. Say what actually happened instead. */
    var okWord;
    if(QRID_IS_SURVEY){
      okWord = "all OK &#10003;";                          /* no word on check characters (VALIDATE-7) */
    } else if(V.mode.mixed && nFmtOnly > 0 && nFmtOnly < ids.length){
      okWord = (ids.length - nFmtOnly) + " verified &#10003;, " + nFmtOnly +
        " format-only (no check character in " + (nFmtOnly === 1 ? "that format" : "those formats") + ")";
    } else if(V.mode.regexOnly || (V.mode.mixed && nFmtOnly === ids.length && ids.length)){
      okWord = "all match the ID format &#10003; (no check character in " +
        (V.mode.mixed ? "that format" : "this project") + ")";
    } else {
      okWord = "all verified &#10003;";
    }
    var html = "<b>" + ids.length + " ID" + (ids.length === 1 ? "" : "s") + " read" +
      (ok ? " &mdash; " + okWord : " &mdash; " + esc(problems.join("; "))) + "</b>" + (ok ? "" : V.snapshotNote) + "<br>";
    var occ = Object.create(null), chips = "", wrong = [];
    segs.forEach(function(x){
      if(x.type === "id"){
        occ[x.id] = (occ[x.id] || 0) + 1;
        var k = (typeof x.alt === "number") ? x.alt : -1;
        var label = (V.mode.mixed && k >= 0 && V.alts[k] && V.alts[k].label) ? V.alts[k].label : "";
        var kind = x.valid ? (occ[x.id] > 1 ? "dup" : (k >= 0 && V.alts[k] && V.alts[k].regexOnly ? "fmt" : "ok")) : "bad";   /* repeat scans stand out */
        var c = chip(esc(x.id), kind, label);
        chips += c;
        if(kind === "dup" || kind === "bad") wrong.push(c);
      } else {
        var j = chip(esc(x.text), "junk");
        chips += j;
        wrong.push(j);
      }
    });
    /* A rack of IDs scrolls in a box of its own: 100 chips were 915 px high and
       pushed the rest of the form away (VALIDATE-15). What needs a look stands
       above the box, so it is seen without scrolling; tabindex lets the
       keyboard scroll the box. */
    if(segs.length > QRID_POOLED_CHIPS_FREE){
      if(wrong.length) html += "To check: " + wrong.slice(0, QRID_POOLED_WRONG_MAX).join("") +
        (wrong.length > QRID_POOLED_WRONG_MAX ? " and " + (wrong.length - QRID_POOLED_WRONG_MAX) + " more" : "") + "<br>";
      html += '<div tabindex="0" role="group" aria-label="IDs read" style="max-height:' + QRID_POOLED_CHIPS_PX + 'px;overflow:auto">' + chips + "</div>";
    } else html += chips;
    msg.innerHTML = html;
    QRID_setModeState(input, "check", ok ? "ok" : "bad");
    input.__qridInvalid = !ok;
    QRID_setModeState(input, "check", ok ? "ok" : "bad");
  }
  /* ---- optional save blocking (shared QRID_registerBlocker semantics) ---- */
  function attach(fieldName){
    var input = QRID_findField(fieldName);
    if(!input) return false;
    if(input.getAttribute && input.getAttribute("data-qrid-bound")) return true;  /* idempotent */
    if(input.setAttribute) input.setAttribute("data-qrid-bound", "1");
    var msg = QRID_attachMsgRegion(input, fieldName);
    var debounced = QRID_debounced(function(){ render(msg, input); });
    input.addEventListener("input", debounced);
    input.addEventListener("change", function(){ if(debounced.cancel) debounced.cancel(); render(msg, input); });
    input.addEventListener("blur", function(){ if(debounced.cancel) debounced.cancel(); render(msg, input); });
    /* a condition flip (true<->false) re-renders this field's pooled verdict */
    for(var gi = 0; gi < VS.variants.length; gi++){
      if(VS.variants[gi].gate) VS.variants[gi].gate.onChange(function(){ render(msg, input); });
    }
    /* register BEFORE the initial render: render() stamps the ACTIVE variant's
       blockSave on the input, and registration must never clobber it */
    if(ANY_BLOCK && !configError){
      /* re-judged at save, as the single field is (VAL-6) */
      input.__qridRecheck = function(){ if(debounced.cancel) debounced.cancel(); render(msg, input); };
      QRID_registerBlocker(input, fieldName, VS.firstBlock, "check");
    }
    render(msg, input);
    return true;
  }
  function boot(){
    if(configError){
      /* Put the error on the affected field(s) when they are on this page —
         that is where the designer will look (UX-001); fields not present
         fall back to ONE page-level notice (muted on surveys). Nothing to
         validate either way, so no retry/observer is armed. */
      var missing = (QRID_MULTI_CONFIG.fields || []).filter(function(f){ return !QRID_attachErrorRegion(f, configError); });
      if(missing.length) QRID_configErrorNotice(configError);
      return;
    }
    var pending = (QRID_MULTI_CONFIG.fields || []).slice();
    /* REDCap builds the form progressively: fields that are not there yet
       are retried on the page's one late-render timer and observer, which
       give up after 10 s (QRID_lateAttach, PRF-6) */
    QRID_lateAttach(function(){
      pending = pending.filter(function(f){ return !attach(f); });
      return pending.length === 0;
    });
  }
  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
}
/* ---- dispatcher: one validator instance per rule ---- */
(function(){
  var C = QRID_COMBINED_CONFIG;
  /* DEFAULT_KEYS: every key a rule carries to its factory (the union of the
     modes' clientKeys). "deferred" marks a rule the server had to freeze (an
     off-page ref this viewer may not read): the verdict is stale the moment
     the user types, so the client shows it as advisory and never blocks.
     MODE_OF_TYPE / FACTORY_OF_TYPE: which mode a rule type belongs to and
     which factory starts it. */
  /* @generated mode-registry BEGIN — written from php/modes.json by tests/gen_mode_registry.cjs.
     Edit php/modes.json and re-run that script; never edit this block. */
  var DEFAULT_KEYS = ["algorithm", "idPattern", "alternates", "source", "strip", "suggestFix",
                      "keepChars", "idLengths", "idMinLen", "idMaxLen", "expectedIds",
                      "blockSave", "when", "whenAst", "assert", "assertAst", "caseSensitive",
                      "exact", "message", "deferred", "deferredWhy", "deferredChecked",
                      "snapshotFields", "i18n", "uniqueWith", "uniqueScope", "uniqueSurveys",
                      "uniqueRecordAsts", "uniqueMax", "choicesShow", "choicesHide",
                      "choicesAll", "windowFrom", "windowFromOp", "windowFromOpWhy", "windowLo",
                      "windowHi", "windowUnit", "windowNotFuture", "dateType", "dateFormat",
                      "fromType", "fromFormat", "windowAnchor", "windowPeriod", "windowOffLo",
                      "windowOffHi", "windowWeekStart", "windowNotPast", "snapshotGate",
                      "windowNotFutureOff", "existsLocal", "existsSelfIn", "existsSurveys",
                      "existsReturnFields", "existsReturnNumbers", "whereMessage",
                      "rangeSoftLo", "rangeSoftHi", "rangeHardLo", "rangeHardHi",
                      "rangeSoftBlock", "rangeHardBlock", "rangeUnit", "rangeSoftText",
                      "rangeHardText", "decimalComma", "rangeComputed", "rangeReference",
                      "rangeSexOp", "rangeMale", "rangeFemale", "rangeAgeDobOp", "rangeAgeAtOp",
                      "rangeAgeDaysOp", "rangeAgeMonthsOp", "rangeByOp", "rangeMeasuredOp",
                      "rangeLying", "rangeStanding", "rangeDobType", "rangeDobFormat",
                      "rangeAtType", "rangeAtFormat", "rangeAxisComma", "rangePlausibleLo",
                      "rangePlausibleHi", "rangePlausibleText", "rangeMeasureScale",
                      "rangeReturn", "rangeReturnLimits", "rangeDecimals",
                      "rangePercentileDecimals", "rangeReturnComma", "deferredOnSave",
                      "extendedAdvisory", "growthIdle", "selectorBlocked", "rangeShow",
                      "growthCurveKey", "growthTableKey", "growthChartWhy", "growthChartSource",
                      "deltaVs", "deltaVsOp", "deltaVsLabel", "deltaVsFound", "deltaVsComma",
                      "deltaMax", "deltaMaxPct", "deltaDirection", "deltaUnit", "deltaText",
                      "deltaGroup", "deltaComputed", "deltaUnvalidated", "deltaVsHidden",
                      "writeonceRolesUnread", "writeonceRoleGone", "writeonceSaved",
                      "writeonceValuesUnread", "justifyReason", "justifyStale", "confirmOf",
                      "confirmCompare", "confirmPaste", "confirmMark", "confirmEcho",
                      "confirmEchoSecond", "confirmHint"];
  var MODE_OF_TYPE = {
    "single": "check",
    "pooled": "check",
    "constraint": "constraint",
    "required": "required",
    "unique": "unique",
    "choices": "choices",
    "window": "window",
    "exists": "exists",
    "range": "range",
    "delta": "delta",
    "writeonce": "writeonce",
    "justify": "justify",
    "counter": "counter",
    "confirm": "confirm"
  };
  var FACTORY_OF_TYPE = {
    "single": "QRIDSingleInit",
    "pooled": "QRIDPooledInit",
    "constraint": "QRIDConstraintInit",
    "required": "QRIDRequiredInit",
    "unique": "QRIDUniqueInit",
    "choices": "QRIDChoiceFilterInit",
    "window": "QRIDWindowInit",
    "exists": "QRIDExistsInit",
    "range": "QRIDRangeInit",
    "delta": "QRIDDeltaInit",
    "writeonce": "QRIDWriteOnceInit",
    "justify": "QRIDJustifyInit",
    "counter": "QRIDCounterInit",
    "confirm": "QRIDConfirmInit"
  };
  var BRANCH_GROUP_OF_TYPE = {
    "range": "rangeReference",
    "delta": "deltaGroup"
  };
  var JUSTIFY_OF_MODE = {
    "check": true,
    "constraint": true,
    "required": true,
    "unique": false,
    "choices": true,
    "window": true,
    "exists": true,
    "range": true,
    "delta": true,
    "writeonce": false,
    "justify": false,
    "counter": false,
    "confirm": false
  };
  var KNOWN_TYPES_TEXT = "\"single\", \"pooled\", \"constraint\", \"required\", \"unique\", \"choices\", \"window\", \"exists\", \"range\", \"delta\", \"writeonce\", \"justify\", \"counter\" or \"confirm\"";
  /* @generated mode-registry END */
  /* The factories the registry may name. Hand-written, because a name in a
     data file must never reach an arbitrary function; tests/gen_mode_registry.cjs
     fails when the registry names a factory that is missing here. */
  var QRID_FACTORY_BY_NAME = {
    QRIDSingleInit: QRIDSingleInit,
    QRIDPooledInit: QRIDPooledInit,
    QRIDConstraintInit: QRIDConstraintInit,
    QRIDRequiredInit: QRIDRequiredInit,
    QRIDUniqueInit: QRIDUniqueInit,
    QRIDChoiceFilterInit: QRIDChoiceFilterInit,
    QRIDWindowInit: QRIDWindowInit,
    QRIDExistsInit: QRIDExistsInit,
    QRIDRangeInit: QRIDRangeInit,
    QRIDDeltaInit: QRIDDeltaInit,
    QRIDWriteOnceInit: QRIDWriteOnceInit,
    QRIDCounterInit: QRIDCounterInit,
    QRIDJustifyInit: QRIDJustifyInit,
    QRIDConfirmInit: QRIDConfirmInit
  };
  function own(o, k){ return Object.prototype.hasOwnProperty.call(o, k); }
  /* The validation MODE a rule's type belongs to — twin of
     ModeRegistry::modeOfType in php/ModeRegistry.php. Different modes on one
     field COMPOSE (each attaches its own validator); same-mode sharing is
     branched server-side. Duplicate detection therefore keys on (field, mode).
     Unknown types belong to the check mode. */
  function modeOfType(t){
    return (typeof t === "string" && own(MODE_OF_TYPE, t)) ? MODE_OF_TYPE[t] : "check";
  }
  /* Keys a multi-format rule carries PER ALTERNATE. They must not be inherited
     from the top-level config, because the server merges defaults() there
     (idMinLen 8, idMaxLen 14) and inheriting them made the "don't set these
     alongside alternates" guard fire on EVERY pooled alternates rule — the
     documented feature was dead in the browser while the server, which reads
     the raw rule where the keys are genuinely absent, validated normally.
     Taking the RULE's own value (or nothing) makes the client see exactly what
     the server sees, so a rule that genuinely sets them is still refused. */
  var OWN_KEYS = { idPattern: 1, idLengths: 1, idMinLen: 1, idMaxLen: 1 };
  function cfgFor(rule){
    var cfg = {}, i, k;
    /* Branch rule (php/Branching.php): defaults are filled PER BRANCH, so a
       branch and a plain rule default identically. A branch's explicit
       when:null (the else branch) must not inherit anything — only an
       UNDEFINED key falls back to the top-level config. */
    if(rule.branches && rule.branches.length){
      cfg.branches = [];
      cfg.deferred = !!rule.deferred;
      cfg.deferredWhy = rule.deferredWhy;
      cfg.deferredOnSave = rule.deferredOnSave === true;
      cfg.deferredChecked = rule.deferredChecked === true;
      cfg.snapshotFields = rule.snapshotFields;
      for(i = 0; i < rule.branches.length; i++){
        var b = rule.branches[i], bc = {};
        for(var j = 0; j < DEFAULT_KEYS.length; j++){
          k = DEFAULT_KEYS[j];
          /* per-alternate key on a multi-format branch: take the branch's own
             value or nothing — never the top-level default */
          bc[k] = (b[k] !== undefined) ? b[k]
                : (OWN_KEYS[k] && b.alternates != null && b.alternates !== "") ? undefined
                : C[k];
        }
        /* The field's full code list is the same on every branch, so the
           server sends it once on the rule. */
        if(bc.choicesAll === undefined && rule.choicesAll !== undefined) bc.choicesAll = rule.choicesAll;
        cfg.branches.push(bc);
      }
      cfg.fields = rule.fields || [];
      cfg.type = rule.type;                 /* the guard asks a rule's type (QRID_PARTIAL_SAVE) */
      /* branches split by this key resolve per group (QRID_buildVariants) */
      cfg.branchGroup = (typeof rule.type === "string" && own(BRANCH_GROUP_OF_TYPE, rule.type)) ? BRANCH_GROUP_OF_TYPE[rule.type] : null;
      if(rule.configError) cfg.configErrorOverride = rule.configError;
      return cfg;
    }
    for(i = 0; i < DEFAULT_KEYS.length; i++){
      k = DEFAULT_KEYS[i];
      cfg[k] = (rule[k] !== undefined) ? rule[k]
             : (OWN_KEYS[k] && rule.alternates != null && rule.alternates !== "") ? undefined
             : C[k];
    }
    cfg.fields = rule.fields || [];
    cfg.type = rule.type;                   /* the guard asks a rule's type (QRID_PARTIAL_SAVE) */
    /* a rule the server flagged as mis-configured (e.g. a non-integer expected
       count or bad id-lengths) surfaces as a field-level config error, never as
       silent wrong validation. */
    if(rule.configError) cfg.configErrorOverride = rule.configError;
    return cfg;
  }
  var rules = (C.rules || []).slice();
  if(C.singleFields && C.singleFields.length) rules.push({ type: "single", fields: C.singleFields });
  if(C.pooledFields && C.pooledFields.length) rules.push({ type: "pooled", fields: C.pooledFields });
  /* a field may be owned by exactly ONE rule/list — duplicates would attach
     two contradictory validators to the same input. Detect them FIRST and bind
     the error box before any real validator can claim the field. Prototype-free
     map: a field literally named "constructor" must not corrupt the counts
     (COR-005). */
  /* Count per (field, MODE): a check rule and a constraint rule may share a
     field (they compose — each attaches its own validator); only two rules of
     the SAME mode on one field are a genuine duplicate. Key with a separator
     that cannot occur in a field name or mode. */
  var counts = Object.create(null);
  function dupKey(field, type){ return field + "\x1F" + modeOfType(type); }
  rules.forEach(function(rule){
    if(rule.configError) return;  /* config-error rules validate nothing and often
      carry placeholder / shared field names — keep them out of duplicate detection
      so two mis-configured rules can't collapse into one bogus "duplicate" error. */
    (rule.fields || []).forEach(function(f){ var k = dupKey(f, rule.type); counts[k] = (counts[k] || 0) + 1; });
  });
  var dupByField = Object.create(null);
  for(var dk in counts) if(counts[dk] > 1){ var fld = dk.slice(0, dk.lastIndexOf("\x1F")); dupByField[fld] = true; }
  var dupFields = [];
  for(var df in dupByField) dupFields.push(df);
  if(dupFields.length){
    QRIDSingleInit({ fields: dupFields, algorithm: "none",
      configErrorOverride: 'field(s) "' + dupFields.join('", "') +
        '" are listed in more than one rule/list of the same kind — remove the duplicates so each field has exactly one validator per kind.' });
  }
  /* the modes a reason (@UVJUSTIFY) stands for, for the save guard */
  for(var jm in JUSTIFY_OF_MODE) if(own(JUSTIFY_OF_MODE, jm) && JUSTIFY_OF_MODE[jm] === true) QRID_JUSTIFY_OF_MODE[jm] = true;
  /* lockReads: locked field => the other fields the rule reads that the
     person may change here, kept with their values as the form opened
     (QRID_lockReadsAfterStart, QRID_guardSpeaks) */
  var anyLockReads = false;
  rules.forEach(function(rule){
    if(rule.configError || !rule.lockReads || typeof rule.lockReads !== "object" || Array.isArray(rule.lockReads)) return;
    for(var lf in rule.lockReads){
      if(!own(rule.lockReads, lf) || !Array.isArray(rule.lockReads[lf])) continue;
      var others = rule.lockReads[lf].filter(function(x){ return typeof x === "string"; });
      if(!others.length) continue;
      UV_LOCK_READS[lf + "\x1F" + modeOfType(rule.type)] = { others: others.map(QRID_lockReadRef), base: others.map(function(){ return undefined; }) };
      anyLockReads = true;
    }
  });
  if(anyLockReads){
    if(document.readyState === "loading" && typeof document.addEventListener === "function") document.addEventListener("DOMContentLoaded", QRID_lockReadsAfterStart);
    else QRID_lockReadsAfterStart();
  }
  /* The lookups the factories ask as they attach go out as one request
     (QRID_lookup). A factory attaches now, or on DOMContentLoaded through a
     listener it adds below; the two listeners here are added before and
     after those, so they bracket them. */
  var startsLater = document.readyState === "loading" && typeof document.addEventListener === "function";
  if(startsLater) document.addEventListener("DOMContentLoaded", QRID_lookupsOpen);
  QRID_lookupsOpen();
  rules.forEach(function(rule){
    var cfg = cfgFor(rule);
    /* config-error rules keep their fields as-is (their message is shown once in
       the page notice by the factory's boot); live rules drop same-mode duplicates. */
    cfg.fields = rule.configError ? (rule.fields || [])
               : (rule.fields || []).filter(function(f){ return counts[dupKey(f, rule.type)] === 1; });
    if(!cfg.fields.length) return;
    var factory = (typeof rule.type === "string" && own(FACTORY_OF_TYPE, rule.type))
      ? QRID_FACTORY_BY_NAME[FACTORY_OF_TYPE[rule.type]] : null;
    if(factory){
      factory(cfg);
    } else if(rule.type === undefined || rule.type === "" || rule.configError){
      QRIDSingleInit(cfg);
    } else {
      cfg.configErrorOverride = 'rule for fields [' + cfg.fields.join(", ") +
        '] has unknown type "' + rule.type + '" — use ' + KNOWN_TYPES_TEXT + '.';
      QRIDSingleInit(cfg);
    }
  });
  QRID_lookupsClose();
  if(startsLater) document.addEventListener("DOMContentLoaded", QRID_lookupsClose);
})();

/* ---- the camera scan button (php/CodeScanner.php; plan
   reports/camera-scan-plan-2026-12-04.md, Part A) -----------------------------
   The server names the fields that get a button (config.scanFields: field =>
   {mode, separator}) and the files the scanner loads (config.scanner: name =>
   URL). The engine puts a "Scan" button beside each such box and loads
   js/camera.js and js/scanner.js on the first press; the decoder loads from
   there. The box itself is never touched: typing, pasting and hand-held
   scanners work as before, and a box that cannot be edited gets no button.
   The camera is asked for inside the click (iOS wants it there), before the
   scripts load, and the scanner takes over the request. A single-value field
   ("single") takes one code in place of its value; a pooled field
   ("multiple") takes codes one after another, each added after the
   separator.
   Apart from the buttons, the server names the pooled fields whose text box
   puts the separator on Enter instead of saving the form (config.enterFields:
   field => separator), so a hand-held scanner that ends each code with Enter
   fills a rack without saving after the first tube. That holds with or
   without a camera button, on http too; "enter":"save" on a rule leaves the
   field's Enter to REDCap. config.scanWarnings names fields whose "scan" or
   "enter" is wrong: the page shows them under the field, on staff pages only. */
var QRID_SCAN_MODES = { single: true, multiple: true };
/* What the first press asks of the camera; js/camera.js asks the same when
   the person switches cameras. ideal, never exact: a laptop has no back camera. */
var QRID_SCAN_VIDEO = { facingMode: { ideal: "environment" }, width: { ideal: 1920 }, height: { ideal: 1080 } };
/* The files a press needs, by the names php/code_scanner.json gives them. */
var QRID_SCAN_ASSETS = ["camera", "scanner", "worker", "decoder", "wasm"];
var QRID_scanMade = Object.create(null);    /* field => {input, button} */
var QRID_enterMade = Object.create(null);   /* field => {input, separator}: Enter adds the separator */
var QRID_scanScriptsLoading = null;         /* the promise of camera.js + scanner.js */
var QRID_scanNoted = false;
/* A scan dialog is open, or its scripts are loading: one camera at a time
   on the page, whichever field's button is pressed. */
var QRID_scanBusy = false;
/* The words of the button and the dialog in the page's language. The English
   is given where each is used; the project setting camera-scan-text sends
   other wording as config.scannerText, language id (lower case, as Multi-
   Language Management names it, or "default" for every language) => key =>
   text, checked by php/CodeScanner.php against php/scanner_text.json. {name}
   takes vars.name. js/camera.js and js/scanner.js ask through scanText. */
function QRID_scanText(key, def, vars){
  var t = def;
  var all = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.scannerText;
  if(all && typeof all === "object" && !Array.isArray(all)){
    var map = {}, have = false;
    for(var lang in all){
      if(!Object.prototype.hasOwnProperty.call(all, lang)) continue;
      var tbl = all[lang];
      if(tbl && typeof tbl === "object" && Object.prototype.hasOwnProperty.call(tbl, key) && typeof tbl[key] === "string" && tbl[key] !== ""){
        map[lang] = tbl[key];
        have = true;
      }
    }
    if(have) t = QRID_pickText(Object.prototype.hasOwnProperty.call(map, "default") ? map["default"] : def, map);
  }
  return String(t).replace(/\{([A-Za-z0-9_]+)\}/g, function(m, k){
    return vars && Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : m;
  });
}
/* config.scanFields and config.scanner as the page can use them, or null. */
function QRID_scanConfig(cfg){
  if(!cfg || !cfg.scanFields || typeof cfg.scanFields !== "object" || Array.isArray(cfg.scanFields)) return null;
  if(!cfg.scanner || typeof cfg.scanner !== "object") return null;
  for(var i = 0; i < QRID_SCAN_ASSETS.length; i++){
    if(typeof cfg.scanner[QRID_SCAN_ASSETS[i]] !== "string" || !cfg.scanner[QRID_SCAN_ASSETS[i]]) return null;
  }
  return { fields: cfg.scanFields, assets: cfg.scanner };
}
/* The text box of a field: the first input that is not hidden, or a textarea. */
function QRID_scanInput(name){
  var els = document.getElementsByName ? document.getElementsByName(name) : [];
  for(var i = 0; i < els.length; i++){
    var tag = (els[i].tagName || "").toLowerCase();
    if(tag === "textarea") return els[i];
    if(tag === "input" && String(els[i].type || "text").toLowerCase() !== "hidden") return els[i];
  }
  return null;
}
/* Whether the person may write the box now. Unlike QRID_cannotEdit, the
   write-once lock's own read-only state counts: a locked field gets no button. */
function QRID_scanEditable(input, name){
  if(QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.formReadOnly === true) return false;
  if(input.disabled || input.readOnly || UV_LOCKED[name] === true) return false;
  return !(input.getAttribute && input.getAttribute("aria-readonly") === "true");
}
/* Show each button only beside a box the person can write. Asked at start,
   once the page has loaded (REDCap applies @READONLY in its own start-up),
   and on every press. The box names the shortcut (aria-keyshortcuts, and a
   sentence in its description) only while the button shows. */
function QRID_scanSync(){
  for(var name in QRID_scanMade){
    var m = QRID_scanMade[name];
    var on = QRID_scanEditable(m.input, name);
    m.button.hidden = !on;
    m.button.style.display = on ? "" : "none";
    QRID_scanShortcut(m, on);
  }
}
/* The box's own description gains or loses the shortcut sentence's id; the
   other ids there (the check's own line) are left as they are. */
function QRID_scanShortcut(m, on){
  var input = m.input;
  if(!input.setAttribute || !m.hint) return;
  var ids = String(input.getAttribute("aria-describedby") || "").split(/\s+/).filter(function(x){ return x && x !== m.hint.id; });
  if(on) ids.push(m.hint.id);
  if(ids.length) input.setAttribute("aria-describedby", ids.join(" ")); else input.removeAttribute("aria-describedby");
  if(on) input.setAttribute("aria-keyshortcuts", "Alt+ArrowDown"); else input.removeAttribute("aria-keyshortcuts");
}
/* The variant of a pooled field's rule that applies now, or null: no pooled
   rule, none or two of its branches apply, a deferred branch, or a
   configuration error. The scanner reads values with it, so "already in
   this field" and "4 of 4" are what the check under the box says. */
function QRID_scanPooled(name){
  var vs = UV_pooledVariants[name];
  if(!vs || vs.configError) return null;
  var act;
  try { act = QRID_activeVariants(vs); } catch(e){ return null; }
  if(!act || act.length !== 1) return null;
  var V = act[0];
  return (V && !V.deferred && !V.configError && typeof V.parse === "function") ? V : null;
}
/* What the single-value rule of a field that applies now makes of text:
   its verdict ({ok, kind, html}: kind says why a value fails), or null when
   the field has no single-value rule, none or two of its branches apply, or
   the rule cannot judge (a configuration error). Single mode reads it to
   refuse a code that is not an ID for the field at all (review U-4). */
function QRID_scanVerdict(name, text){
  var e = UV_validators[name];
  if(!e) return null;
  var s = e.byMode ? e.byMode.single : (e.type === "single" ? e : null);
  if(!s || typeof s.test !== "function") return null;
  /* a rule whose "when" is false now does not judge the field, so it refuses no code (review H1) */
  if(typeof s.active === "function"){
    var act = null;
    try { act = s.active(); } catch(x0){ return null; }
    if(!act || act.length !== 1 || act[0].deferred) return null;
  }
  var r;
  try { r = s.test(String(text == null ? "" : text), true); } catch(x){ return null; }
  return (r && typeof r === "object" && Object.prototype.hasOwnProperty.call(r, "ok")) ? r : null;
}
/* A choice of the person's kept on this device for the scan dialog: the
   camera that last read a code ("camera") and the way it faces ("facing"),
   the zoom ("zoom") and the sound ("sound"), in localStorage under
   "uv.scan.<key>". No picture and no value
   of a field is ever kept. Read with value undefined (a string, or null),
   remove with null. Storage that is off or full changes nothing. */
function QRID_scanPref(key, value){
  if(!/^[a-z]+$/.test(String(key))) return null;
  var ls = null;
  try { ls = (typeof window !== "undefined") ? window.localStorage : null; } catch(e){ return null; }
  if(!ls || typeof ls.getItem !== "function") return null;
  try {
    if(value === undefined){ var v = ls.getItem("uv.scan." + key); return v === null || v === undefined ? null : String(v); }
    if(value === null) ls.removeItem("uv.scan." + key);
    else ls.setItem("uv.scan." + key, String(value));
  } catch(e2){}
  return null;
}
/* What the first press asks of the camera: QRID_SCAN_VIDEO, with the camera
   that last read a code on this device as an ideal, never exact, with the
   way that camera faces as the ideal direction: the two agree, so the
   browser takes that camera, and when it is gone (or its id changed, as
   Firefox does between visits) the direction still picks the right side
   (review U-11, M4). A camera that gave no direction (a USB webcam) is
   asked for by its id alone: the back-camera ideal would tie with it. */
function QRID_scanVideo(){
  var v = {}, k;
  for(k in QRID_SCAN_VIDEO) if(Object.prototype.hasOwnProperty.call(QRID_SCAN_VIDEO, k)) v[k] = QRID_SCAN_VIDEO[k];
  var id = QRID_scanPref("camera"), facing = QRID_scanPref("facing");
  if(id && id.length <= 512){
    v.deviceId = { ideal: id };
    if(facing === "user" || facing === "environment") v.facingMode = { ideal: facing };
    else delete v.facingMode;
  }
  return v;
}
/* The IDs the rule that applies now reads in text: [{id, valid}], or null. */
function QRID_scanMembers(name, text){
  var V = QRID_scanPooled(name);
  if(!V) return null;
  var segs = V.parse(String(text == null ? "" : text));
  if(!segs) return null;                      /* over the rule's length budget */
  var out = [];
  for(var i = 0; i < segs.length; i++) if(segs[i].type === "id") out.push({ id: segs[i].id, valid: segs[i].valid === true });
  return out;
}
/* Whether text ends where a separator would go already: empty, or its last
   character is one of the separator's (none can belong to an ID). */
function QRID_scanAtBreak(text, sep){
  return text === "" || sep.indexOf(text.charAt(text.length - 1)) >= 0;
}
/* The most characters the box of field `name` takes, 0 for no limit: the
   smaller of its maxlength and the field's @CHARLIMIT from the server
   (config.charLimits). REDCap 17 enforces @CHARLIMIT with a counter and puts
   no maxlength on the box, so the server's number is the one that counts
   there (live test 2026-12-08, check 13). */
function QRID_boxLimit(t, name){
  var max = t && typeof t.maxLength === "number" && t.maxLength > 0 ? t.maxLength : 0;
  var cl = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.charLimits;
  var v = cl && typeof cl === "object" && Object.prototype.hasOwnProperty.call(cl, name) ? cl[name] : null;
  if(typeof v === "number" && v > 0 && Math.floor(v) === v && (!max || v < max)) max = v;
  return max;
}
/* Enter in the text box of a pooled field (config.enterFields): the
   separator at the caret, not REDCap's save (plan, section 5). Listened for
   on window in the capture phase, so it runs before REDCap's own keydown
   handler and before the save guard notes the key (QRID_watchEnter). Only a
   bare Enter in a box the person may write; a textarea's Enter is already a
   line break. A separator added fires "input" and "change", as a scan
   does, so calculations, branching and REDCap's unsaved-changes prompt see
   it (review P3-5). No separator goes past the box's maxlength (REDCap's
   @CHARLIMIT, review P3W-10); Enter still does not save there.
   A hand-held scanner ends every code with Enter, so the last code of a
   rack leaves a separator at the end. When the box loses focus, or an Enter
   with a modifier goes on to REDCap, that separator comes off again if
   nothing followed it (QRID_enterTrim); a key typed at the end of the
   unchanged box later puts it back first (QRID_enterResume), so a code
   scanned after a pause does not run into the last one (review P3W-6). */
function QRID_scanEnter(e){
  if(!e || e.defaultPrevented) return;
  var t = e.target, name = t ? t.__qridEnterField : null;
  if(typeof name !== "string" || !QRID_enterMade[name] || QRID_enterMade[name].input !== t) return;
  var m = QRID_enterMade[name];
  if(!(e.key === "Enter" || e.keyCode === 13)){ QRID_enterResume(name, e); return; }
  if(e.isComposing || e.keyCode === 229) return;
  if(e.altKey || e.ctrlKey || e.metaKey || e.shiftKey){ QRID_enterTrim(name); return; }
  if(!QRID_scanEditable(t, name)) return;
  if(typeof e.preventDefault === "function") e.preventDefault();
  if(typeof e.stopPropagation === "function") e.stopPropagation();
  /* at the end of any selection: Enter never deletes what was typed */
  var sep = m.separator, v = String(t.value || "");
  var at = typeof t.selectionEnd === "number" ? t.selectionEnd : v.length;
  var before = v.slice(0, at), after = v.slice(at);
  var add = QRID_scanAtBreak(before, sep) ? "" : sep;      /* nothing to separate, or a separator is there */
  var max = QRID_boxLimit(t, name);
  if(add && max && v.length + add.length > max) add = "";
  if(add) t.value = before + add + after;
  at += add.length;
  try { if(typeof t.setSelectionRange === "function") t.setSelectionRange(at, at); } catch(x){}
  if(add){
    m.tail = after === "" ? t.value : null;
    m.trimmed = null;
    QRID_scanAnnounce(t);
  }
}
/* input and change on a box the module wrote, as typing would fire them */
function QRID_scanAnnounce(t){
  if(typeof t.dispatchEvent !== "function" || typeof Event !== "function") return;
  try { t.dispatchEvent(new Event("input", { bubbles: true })); } catch(x2){}
  try { t.dispatchEvent(new Event("change", { bubbles: true })); } catch(x3){}
}
/* The separator the last Enter put at the end of the box, off again when
   nothing followed it (the box is as that Enter left it). */
function QRID_enterTrim(name){
  var m = QRID_enterMade[name];
  if(!m || !m.tail) return;
  var t = m.input, v = String(t.value || ""), sep = m.separator;
  var mine = v === m.tail;
  m.tail = null;
  if(!mine || !QRID_scanEditable(t, name) || v.slice(v.length - sep.length) !== sep) return;
  t.value = v.slice(0, v.length - sep.length);
  m.trimmed = t.value;
  QRID_scanAnnounce(t);
}
/* A key that types one character at the end of a box QRID_enterTrim took
   the separator from, unchanged since: the separator goes back first, and
   the character then lands after it. A separator character typed by hand,
   a key with Ctrl or Cmd (a paste), a key mid-composition or a caret
   elsewhere leaves the box alone. */
function QRID_enterResume(name, e){
  var m = QRID_enterMade[name], t = m.input;
  if(m.trimmed == null) return;
  var v = String(t.value || "");
  if(v !== m.trimmed){ m.trimmed = null; return; }
  var k = e.key;
  if(typeof k !== "string" || !(k.length === 1 || /^[\uD800-\uDBFF][\uDC00-\uDFFF]$/.test(k))) return;
  if((e.ctrlKey && !e.altKey) || e.metaKey || e.isComposing || e.keyCode === 229) return;
  var a = typeof t.selectionStart === "number" ? t.selectionStart : v.length;
  var b = typeof t.selectionEnd === "number" ? t.selectionEnd : v.length;
  if(a !== v.length || b !== v.length) return;
  var sep = m.separator;
  m.trimmed = null;
  if(sep.indexOf(k) >= 0 || !QRID_scanEditable(t, name)) return;
  var max = QRID_boxLimit(t, name);
  if(max && v.length + sep.length + k.length > max) return;
  t.value = v + sep;
  try { if(typeof t.setSelectionRange === "function") t.setSelectionRange(t.value.length, t.value.length); } catch(x){}
}
var QRID_scanEnterOn = false;
/* Bind Enter in every text box config.enterFields names, once per field.
   Needs no camera, no https and no scan button. */
function QRID_enterBoot(){
  var ef = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.enterFields;
  if(!ef || typeof ef !== "object" || Array.isArray(ef)) return;
  for(var name in ef){
    if(!Object.prototype.hasOwnProperty.call(ef, name) || QRID_enterMade[name]) continue;
    if(typeof ef[name] !== "string" || ef[name] === "") continue;
    var input = QRID_scanInput(name);
    if(!input || (input.tagName || "").toLowerCase() !== "input") continue;
    QRID_enterBind(name, input, ef[name]);
    if(!QRID_scanEnterOn){
      QRID_scanEnterOn = true;
      var host = (typeof window !== "undefined" && typeof window.addEventListener === "function") ? window : document;
      host.addEventListener("keydown", QRID_scanEnter, true);
    }
  }
}
/* One pooled box: its separator, and the trim when it loses focus. */
function QRID_enterBind(name, input, separator){
  QRID_enterMade[name] = { input: input, separator: separator, tail: null, trimmed: null };
  input.__qridEnterField = name;
  if(typeof input.addEventListener === "function") input.addEventListener("blur", function(){ QRID_enterTrim(name); });
}
/* A line under each field whose "scan" or "enter" is wrong
   (config.scanWarnings: field => [sentence, ...]), and one under each field
   whose rule compares a field with a code that field does not have
   (config.setupWarnings, sent to designers only: CHOICES-5). Amber, not the
   red of a configuration error: the field's checks run as usual. Staff pages
   only; the server sends none to a survey. */
function QRID_scanWarnBoot(){
  QRID_warnLines("scanWarnings", "-scanwarn");
  QRID_warnLines("setupWarnings", "-setupwarn");
}
function QRID_warnLines(key, suffix){
  var sw = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG[key];
  if(QRID_IS_SURVEY || !sw || typeof sw !== "object" || Array.isArray(sw)) return;
  for(var name in sw){
    if(!Object.prototype.hasOwnProperty.call(sw, name) || !Array.isArray(sw[name]) || !sw[name].length) continue;
    var input = QRID_findField(name) || QRID_findAnchor(name);
    if(!input || !input.parentNode) continue;
    var id = QRID_msgId(name) + suffix;
    if(document.getElementById(id)) continue;
    var msg = document.createElement("div");
    msg.id = id;
    msg.className = "uv-scan-warning";
    msg.style.cssText = "display:block;margin:4px 0;padding:6px 10px;border-radius:4px;overflow-wrap:anywhere;" +
      "font-size:13px;font-family:inherit;border:1px solid #e6c88a;background:#fff8e6;color:#7a4f00";
    msg.textContent = "\u26A0 " + QRID_scanText("engine.configWarning", "Validator configuration warning:") + " " + sw[name].join(" ");
    var made = QRID_scanMade[name], after = (made && made.hint && made.hint.parentNode === input.parentNode) ? made.hint : input;
    input.parentNode.insertBefore(msg, after.nextSibling);
    if(input.setAttribute && input.getAttribute){
      var desc = input.getAttribute("aria-describedby") || "";
      input.setAttribute("aria-describedby", desc ? desc + " " + id : id);
    }
  }
}
function QRID_scanNote(text){
  if(!QRID_scanNoted && typeof console !== "undefined" && console.info) console.info("Universal REDCap Validation Toolkit: " + text);
  QRID_scanNoted = true;
}
/* Load camera.js, then scanner.js, once per page; a failed load is asked
   again on the next press. */
function QRID_scanScripts(assets){
  var ns = window.INSPIREUniversalValidator;
  if(ns && ns.scanner && typeof ns.scanner.open === "function") return Promise.resolve(ns.scanner);
  if(QRID_scanScriptsLoading) return QRID_scanScriptsLoading;
  function load(src){
    return new Promise(function(ok, no){
      var s = document.createElement("script");
      s.src = src;
      s.async = false;
      s.onload = function(){ ok(); };
      s.onerror = function(){ no(new Error("did not load: " + src)); };
      (document.head || document.body).appendChild(s);
    });
  }
  QRID_scanScriptsLoading = load(assets.camera).then(function(){ return load(assets.scanner); }).then(function(){
    var api = window.INSPIREUniversalValidator && window.INSPIREUniversalValidator.scanner;
    if(!api || typeof api.open !== "function") throw new Error("the scanner did not start");
    return api;
  });
  QRID_scanScriptsLoading.then(null, function(){ QRID_scanScriptsLoading = null; });
  return QRID_scanScriptsLoading;
}
/* A short line under the button: why the scanner cannot start at all, or,
   after a read, what went into the box (a status region, so a screen reader
   says it once the dialog has gone). */
function QRID_scanSay(m, text, ok){
  if(!m.note){
    m.note = document.createElement("span");
    m.note.className = "uv-scan-note";
    m.note.setAttribute("role", "status");
    if(m.button.parentNode) m.button.parentNode.insertBefore(m.note, m.button.nextSibling);
  }
  m.note.style.cssText = "display:block;font-size:12px;margin-top:2px;color:" + (ok ? "#3c763d" : "#a94442");
  m.note.textContent = text;
  /* said of this value: the next edit of the box clears it (review P3W-18) */
  m.noteFor = typeof m.input.value === "string" ? m.input.value : "";
}
/* Whether the page may use the camera at all: false where its permissions
   policy forbids it (a Permissions-Policy header, or an iframe without
   allow="camera"). A browser that cannot tell says yes. */
function QRID_scanCameraAllowed(){
  try {
    var pp = document.permissionsPolicy || document.featurePolicy;
    if(pp && typeof pp.allowsFeature === "function") return pp.allowsFeature("camera") !== false;
  } catch(e){}
  return true;
}
/* Open the scanner for one field. The camera is asked for here, inside the
   person's click or key press; the scanner shows why when it was refused. */
function QRID_scanOpen(name){
  var sc = QRID_scanConfig(QRID_COMBINED_CONFIG), m = QRID_scanMade[name];
  if(!sc || !m || m.busy || QRID_scanBusy) return false;
  QRID_scanSync();
  if(!QRID_scanEditable(m.input, name)) return false;
  var md = (typeof navigator !== "undefined" && navigator) ? navigator.mediaDevices : null;
  var stream = null, video = QRID_scanVideo();
  if(md && typeof md.getUserMedia === "function"){
    if(!QRID_scanCameraAllowed()){
      /* asking would only fail as "refused", and the settings cannot change that */
      var pe = new Error("the page's permissions policy does not allow the camera");
      pe.name = "PolicyError";
      try { pe.inFrame = window.top !== window; } catch(x){ pe.inFrame = true; }
      stream = Promise.reject(pe);
    } else {
      try { stream = md.getUserMedia({ audio: false, video: video }); } catch(e){ stream = Promise.reject(e); }
    }
    /* the scanner reads the refusal; this only stops an unhandled-rejection report meanwhile */
    if(stream && typeof stream.then === "function") stream.then(null, function(){});
  }
  /* A sound after a read needs an audio context made in the click. */
  var audio = null;
  try {
    var AC = window.AudioContext || window.webkitAudioContext;
    if(typeof AC === "function") audio = new AC();
  } catch(e){ audio = null; }
  m.busy = true;
  QRID_scanBusy = true;
  m.button.setAttribute("aria-busy", "true");
  if(m.note) m.note.textContent = "";
  var spec = sc.fields[name];
  var ended = false;
  /* read: the code single mode wrote; many: how many codes multiple mode
     left in the field (review CF-1) */
  var finish = function(reason, read, many){
    if(ended) return;
    ended = true;
    m.busy = false;
    QRID_scanBusy = false;
    m.button.removeAttribute("aria-busy");
    QRID_scanSync();
    /* back into the box, on every device (plan, section 2) */
    try { m.input.focus(); } catch(e){}
    if(typeof read === "string" && read !== "") QRID_scanSay(m, QRID_scanText("engine.read", "Read {code}.", { code: read }), true);
    else if(typeof many === "number" && many > 0){
      QRID_scanSay(m, many === 1 ? QRID_scanText("engine.addedOne", "Added 1 code.")
        : QRID_scanText("engine.added", "Added {n} codes.", { n: many }), true);
    }
  };
  var fail = function(err){
    if(stream && typeof stream.then === "function"){
      stream.then(function(s){ try { s.getTracks().forEach(function(t){ t.stop(); }); } catch(e){} }, function(){});
    }
    if(audio && typeof audio.close === "function") try { audio.close(); } catch(e){}
    QRID_scanSay(m, QRID_scanText("engine.noStart", "The scanner could not start on this page. Type the code instead."));
    if(typeof console !== "undefined" && console.warn) console.warn("Universal REDCap Validation Toolkit: the scanner could not start: " + (err && err.message || err));
    finish("failed");
  };
  QRID_scanScripts(sc.assets).then(function(api){
    try {
      api.open({
        field: name, input: m.input, label: QRID_fieldLabel(m.input, name),
        mode: spec.mode, separator: typeof spec.separator === "string" ? spec.separator : null,
        current: typeof m.input.value === "string" ? m.input.value : "",
        textarea: (m.input.tagName || "").toLowerCase() === "textarea",
        /* REDCap's @CHARLIMIT, as maxlength or from the server (QRID_boxLimit) */
        maxLength: QRID_boxLimit(m.input, name) || null,
        survey: QRID_IS_SURVEY, assets: sc.assets, video: video,
        stream: stream, audio: audio,
        write: function(text){ return QRID_writeReturned(name, text, true, true); },
        value: function(){ return typeof m.input.value === "string" ? m.input.value : ""; },
        members: function(text){ return QRID_scanMembers(name, text); },
        expected: function(){
          var V = QRID_scanPooled(name);
          return V && typeof V.expectedIds === "number" && V.expectedIds > 0 ? V.expectedIds : null;
        },
        editable: function(){ return QRID_scanEditable(m.input, name); },
        /* single mode: the field's rule on a code before it goes in (review U-4) */
        verdict: function(text){ return QRID_scanVerdict(name, text); },
        done: finish
      });
    } catch(err){
      /* a dialog that threw half-way (showModal refused, say): the camera
         asked for in the press stops, and the button is free again */
      fail(err);
    }
  }, fail);
  return true;
}
/* The button's size: 24 px at least, 44 px where a finger is the pointer
   (REDCap's btn-xs alone is about 18 px tall). One style element a page. */
function QRID_scanStyle(){
  if(!document.getElementById || document.getElementById("uv-scan-style")) return;
  var s = document.createElement("style");
  s.id = "uv-scan-style";
  s.textContent = ".uv-scan-btn{min-height:24px;min-width:24px}"
    + "@media (pointer:coarse){.uv-scan-btn{min-height:44px;min-width:44px}}"
    + ".uv-scan-hint{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}";
  (document.head || document.body).appendChild(s);
}
/* The words on one button, asked again when Multi-Language Management changes the language. */
function QRID_scanLabel(m){
  var several = m.mode === "multiple", label = QRID_fieldLabel(m.input, m.name);
  m.button.setAttribute("aria-label", several ? QRID_scanText("engine.buttonNameMany", "Scan codes into {field}", { field: label })
    : QRID_scanText("engine.buttonNameOne", "Scan a code into {field}", { field: label }));
  m.button.setAttribute("title", several ? QRID_scanText("engine.buttonTitleMany", "Scan QR codes or barcodes with the camera (Alt+Down Arrow)")
    : QRID_scanText("engine.buttonTitleOne", "Scan a QR code or barcode with the camera (Alt+Down Arrow)"));
  /* a viewfinder drawn in strokes; the word carries the meaning */
  m.button.innerHTML = '<svg aria-hidden="true" focusable="false" width="14" height="14" viewBox="0 0 16 16" style="vertical-align:-2px;margin-right:3px">'
    + '<path d="M1 5V1h4M11 1h4v4M15 11v4h-4M5 15H1v-4M4 8h8" fill="none" stroke="currentColor" stroke-width="1.6"/></svg>'
    + QRID_escapeHtml(QRID_scanText("engine.button", "Scan"));
  if(m.hint) m.hint.textContent = QRID_scanText("engine.shortcut", "Alt+Down Arrow opens the camera scanner.");
}
function QRID_scanRelabel(){
  for(var name in QRID_scanMade) QRID_scanLabel(QRID_scanMade[name]);
}
/* The button beside one box. Out of the Tab order: a typist who tabs from
   field to field never stops on it; Alt+Down Arrow in the box opens it, and
   the box's description says so (QRID_scanShortcut). */
function QRID_scanButton(name, input, mode){
  QRID_scanStyle();
  var b = document.createElement("button");
  b.type = "button";
  b.className = "btn btn-defaultrc btn-xs uv-scan-btn";
  b.setAttribute("tabindex", "-1");
  b.style.cssText = "margin:2px 0 2px 4px;vertical-align:middle;white-space:nowrap;line-height:1.2";
  var hint = document.createElement("span");
  hint.className = "uv-scan-hint";
  hint.id = "uv-scan-hint-" + String(name).replace(/[^A-Za-z0-9_-]/g, "_");
  if(input.parentNode) input.parentNode.insertBefore(b, input.nextSibling);
  if(input.parentNode) input.parentNode.insertBefore(hint, b.nextSibling);
  b.addEventListener("click", function(e){
    if(e && typeof e.preventDefault === "function") e.preventDefault();
    QRID_scanOpen(name);
  });
  /* In the capture phase and stopped there once the scanner opens: Alt+Down
     Arrow is also the key of Chrome's autofill list and of jQuery UI's
     autocomplete menu, which would move under the dialog. */
  input.addEventListener("keydown", function(e){
    if(!e || !e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    if(e.key !== "ArrowDown" && e.key !== "Down" && e.keyCode !== 40) return;
    if(!QRID_scanOpen(name)) return;
    if(typeof e.preventDefault === "function") e.preventDefault();
    if(typeof e.stopImmediatePropagation === "function") e.stopImmediatePropagation();
    if(typeof e.stopPropagation === "function") e.stopPropagation();
  }, true);
  /* the line under the button speaks of the value it was written for */
  input.addEventListener("input", function(){
    var m = QRID_scanMade[name];
    if(m && m.note && m.note.textContent && input.value !== m.noteFor) m.note.textContent = "";
  });
  return { button: b, hint: hint };
}
function QRID_scanBoot(){
  var sc = QRID_scanConfig(QRID_COMBINED_CONFIG);
  if(!sc) return;
  if(typeof window !== "undefined" && window.isSecureContext === false){
    QRID_scanNote("camera scanning needs a secure (https) page; the fields work as typed fields.");
    return;
  }
  for(var name in sc.fields){
    if(!Object.prototype.hasOwnProperty.call(sc.fields, name) || QRID_scanMade[name]) continue;
    var spec = sc.fields[name];
    if(!spec || typeof spec !== "object" || QRID_SCAN_MODES[spec.mode] !== true) continue;
    /* several codes need the separator the server chose for the field */
    if(spec.mode === "multiple" && (typeof spec.separator !== "string" || spec.separator === "")) continue;
    var input = QRID_scanInput(name);
    if(!input) continue;
    var made = QRID_scanButton(name, input, spec.mode);
    QRID_scanMade[name] = { name: name, mode: spec.mode, input: input, button: made.button, hint: made.hint, busy: false, note: null,
                            separator: spec.mode === "multiple" ? spec.separator : null };
    QRID_scanLabel(QRID_scanMade[name]);
  }
  QRID_scanSync();
  /* Follow Multi-Language Management: the button's name holds the field's
     label, which MLM translates, so with or without the project's own
     wording (review P3W-14). */
  for(var made in QRID_scanMade){
    UV_relabelHooks.push(QRID_scanRelabel);
    QRID_watchLang();
    break;
  }
  var probs = QRID_COMBINED_CONFIG && QRID_COMBINED_CONFIG.scannerTextProblems;
  if(Array.isArray(probs) && probs.length && typeof console !== "undefined" && console.warn){
    console.warn("Universal REDCap Validation Toolkit: camera-scan-text: " + probs.join(" "));
  }
}
(function(){
  if(typeof document === "undefined") return;
  var c = QRID_COMBINED_CONFIG || {}, buttons = !!QRID_scanConfig(c);
  if(!buttons && !c.enterFields && !c.scanWarnings && !c.setupWarnings) return;
  /* the buttons first: a warning line goes after a field's button */
  var boot = function(){
    if(buttons) QRID_scanBoot();
    QRID_enterBoot();
    QRID_scanWarnBoot();
  };
  if(document.readyState === "loading" && typeof document.addEventListener === "function") document.addEventListener("DOMContentLoaded", boot);
  else boot();
  if(buttons && typeof window !== "undefined" && typeof window.addEventListener === "function") window.addEventListener("load", QRID_scanSync);
})();

/* ---- single public namespace (module deviation; REDCap JS guidance strongly
   discourages global scope). EVERYTHING this module exposes is reachable
   through this one global; the legacy upstream/JavaScript-Injector globals
   (QRCheck, QRIDSingleInit, QRIDPooledInit, QRIDValidators, QRIDMulti,
   QRID_COMBINED_CONFIG, __QRIDGuard) are NOT published — this module never
   shipped with them, so there is no consumer to break. The lazy members use
   getters because validators/guard/lastPooled are populated asynchronously as
   fields attach. */
window.INSPIREUniversalValidator = {
  config: QRID_COMBINED_CONFIG,
  configShape: QRID_CONFIG_SHAPE,           /* twin of UniversalValidator::CONFIG_SHAPE (QUA-7) */
  engine: Q,
  riskyPattern: QRID_riskyPattern,          /* cross-runtime gate, locked by tests/risky_js.cjs */
  gatePattern: QRID_gatePattern,            /* the one pattern admission point, locked by tests/risky_js.cjs */
  swallowSum: QRID_swallowSum,              /* hand-mirrored php twins, locked by tests/alternates_dom_js.cjs */
  alternatesOf: QRID_alternatesOf,
  configErrorNotice: QRID_configErrorNotice, /* exercised by tests/config_notice_js.cjs */
  scanText: QRID_scanText,                  /* the camera dialog's words in the page's language (js/camera.js, js/scanner.js) */
  scanPref: QRID_scanPref,                  /* the scan dialog's choices kept on this device: camera, zoom, sound (js/camera.js, js/scanner.js) */
  whenLogic: {                               /* "when" twins, locked by tests/when_js.cjs */
    parse: QRID_whenParse,
    refKey: QRID_whenRefKey, qualifiedRefs: QRID_whenQualifiedRefs,
    evaluate: QRID_whenEvaluate,
    referencedFields: QRID_whenRefs,
    /* The blank-operand polarity (CRIT-01), so the fixture can drive BOTH
       roles through the same evaluator the runtime uses. Twins of
       Logic::BLANK_PASSES / Logic::BLANK_INERT. */
    BLANK_PASSES: QRID_BLANK_PASSES,
    BLANK_INERT: QRID_BLANK_INERT,
    EXACT: QRID_WHEN_EXACT,                  /* the "exact" text mode (AST-2), twin of Logic::EXACT */
    caps: { maxLen: QRID_WHEN_MAX_LEN, maxRefs: QRID_WHEN_MAX_REFS, maxDepth: QRID_WHEN_MAX_DEPTH, maxArithOps: QRID_WHEN_MAX_ARITH_OPS },
    /* the node kinds and the walks over them, probed by tests/walkers_js.cjs (review A1) */
    nodes: QRID_WHEN_NODES, children: QRID_whenChildren, leaves: QRID_whenLeaves,
    evaluateWith: QRID_whenEvaluateWith, codeCompared: QRID_whenCodeCompared, operandValue: QRID_whenOperandVal,
    temporalEvaluate: QRID_temporalEvaluate
  },
  windowLogic: {                             /* @UVWINDOW twins, locked by tests/window_js.cjs */
    verdict: QRID_windowVerdict, verdictSpread: QRID_windowVerdictSpread, anchorType: QRID_anchorType,
    keywordAnchorType: QRID_keywordAnchorType, canonical: QRID_temporalCanonical, format: QRID_temporalFormat,
    family: QRID_temporalFamily, clockNow: QRID_clockNow, clockAt: QRID_clockAt,
    clockLenient: QRID_clockLenient, clockError: QRID_deviceClockError, units: QRID_WINDOW_UNITS, calendarUnits: QRID_CALENDAR_UNITS,
    periodLabel: QRID_windowPeriodLabel, spanLabel: QRID_windowSpanLabel,
    calendar: { shiftMonths: QRID_shiftMonths, shiftDays: QRID_shiftDays, isoWeekday: QRID_isoWeekday,
                periodStart: QRID_periodStart, periodShift: QRID_periodShift, periodEnd: QRID_periodEnd }
  },
  exactDecimal: {                            /* ExactDecimal twins, locked by tests/exact_decimal_js.cjs */
    sum: QRID_temporalSum, multiply: QRID_temporalMultiply,
    rational: QRID_ratOf, arith: QRID_ratArith, ratCompare: QRID_ratCompare, compare: QRID_decimalCompare
  },
  rangeLogic: {                              /* @UVRANGE twins, locked by tests/range_js.cjs */
    verdict: QRID_rangeVerdict, number: QRID_rangeNumber, plainDecimal: QRID_plainDecimal
  },
  deltaLogic: {                              /* @UVDELTA twins, locked by tests/delta_js.cjs */
    verdict: QRID_deltaVerdict,
    number: QRID_deltaNumber
  },
  justifyLogic: {                            /* @UVJUSTIFY twin, locked by tests/justify_js.cjs */
    reasonGiven: QRID_reasonGiven
  },
  confirmLogic: {                            /* @UVCONFIRM twins, locked by tests/confirm_js.cjs */
    verdict: QRID_confirmVerdict, key: QRID_confirmKey, textSecurity: QRID_textSecurityNative
  },
  returnWriter: {                            /* the one writer of returned values, locked by tests/growth_return_dom_js.cjs */
    write: QRID_writeReturned
  },
  lookupLogic: {                             /* @UVEXISTS/@UVUNIQUE comparison twins, locked by tests/lookup_js.cjs */
    key: QRID_lookupKey, number: QRID_numberKey, trim: QRID_lookupTrim, sameFlags: QRID_sameFlags
  },
  growthLogic: {                             /* @UVRANGE growth references, locked by tests/growth_js.cjs */
    axis: QRID_growthAxis, lms: QRID_growthLms, zRaw: QRID_growthZRaw, zText: QRID_growthZText,
    measure: QRID_growthMeasure, zScore: QRID_growthZScore, plausible: QRID_growthPlausible,
    valueAt: QRID_growthValueAt, bound: QRID_growthBound, unitsText: QRID_growthUnitsText,
    markText: QRID_growthMarkText, outputs: QRID_growthOutputs,
    output: QRID_growthOutput, outputOf: QRID_growthOutputOf, catalog: QRID_GROWTH_OUTPUTS,
    percentile: QRID_growthPercentile, percentileText: QRID_growthPercentileText, valueAtText: QRID_growthValueAtText,
    normalCdf: QRID_growthNormalCdf, normalQuantile: QRID_growthNormalQuantile,
    roundedUnits: QRID_growthRoundedUnits, computed: QRID_GROWTH_COMPUTED,
    axisText: QRID_growthAxisText, lineZ: QRID_growthLineZ, positionAdd: QRID_growthPositionAdd, readX: QRID_growthReadX
  },
  chartLogic: {                              /* @UVRANGE "show", locked by tests/growth_chart_dom_js.cjs */
    geometry: QRID_CHART, step: QRID_chartStep, ticks: QRID_chartTicks, xUnit: QRID_chartXUnit, span: QRID_growthSpan,
    window: QRID_chartWindow, clip: QRID_chartClip, yRange: QRID_chartYRange, showOf: QRID_showOf, readX: QRID_growthReadX
  },
  singleInit: QRIDSingleInit,
  pooledInit: QRIDPooledInit,
  constraintInit: QRIDConstraintInit,   /* @UVASSERT — locked by tests/constraint_dom_js.cjs */
  requiredInit: QRIDRequiredInit,       /* @UVREQUIRED — locked by tests/required_dom_js.cjs */
  uniqueInit: QRIDUniqueInit,           /* @UVUNIQUE — locked by tests/unique_dom_js.cjs */
  choiceFilterInit: QRIDChoiceFilterInit, /* @UVCHOICES — locked by tests/choices_dom_js.cjs */
  windowInit: QRIDWindowInit,           /* @UVWINDOW — locked by tests/window_dom_js.cjs */
  existsInit: QRIDExistsInit,           /* @UVEXISTS — locked by tests/exists_dom_js.cjs */
  rangeInit: QRIDRangeInit,             /* @UVRANGE — locked by tests/range_dom_js.cjs */
  deltaInit: QRIDDeltaInit,             /* @UVDELTA — locked by tests/delta_dom_js.cjs */
  writeOnceInit: QRIDWriteOnceInit,     /* @UVWRITEONCE — locked by tests/writeonce_dom_js.cjs */
  justifyInit: QRIDJustifyInit,         /* @UVJUSTIFY — locked by tests/justify_dom_js.cjs */
  counterInit: QRIDCounterInit,         /* @UVCOUNTER — locked by tests/counter_dom_js.cjs */
  confirmInit: QRIDConfirmInit,         /* @UVCONFIRM — locked by tests/confirm_dom_js.cjs */
  scan: { open: QRID_scanOpen, sync: QRID_scanSync },  /* the camera scan button, locked by tests/scanner_dom_js.cjs */
  get validators(){ return UV_validators; },
  /* The save guard's state is not published on a page: a script there could
     set its pass flags or empty its items (FRM-12). The Node test suites
     load this file as a CommonJS module and read it here. */
  get guard(){ return QRID_UNDER_TEST ? UV_guard : undefined; },
  get lastPooled(){ return UV_lastPooled; }
};
/* The verified core published itself as a global for the legacy Injector
   contract; it is captured as .engine above — retire the alias so this module
   leaves exactly ONE global behind. */
try { delete G.QRCheck; } catch(e){ G.QRCheck = undefined; }
})();
