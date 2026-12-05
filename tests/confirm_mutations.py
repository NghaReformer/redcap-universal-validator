#!/usr/bin/env python3
"""Mutations of @UVCONFIRM, applied only to a disposable copy.

Each mutation breaks one guarantee the suites claim to hold. The named suite must then fail;
a mutation it survives is a hole in the tests. The anchors are exact text and must occur once.

Usage: PHP_BIN=php python tests/confirm_mutations.py
"""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parent.parent
PHP = os.environ.get('PHP_BIN', 'php')
NODE = os.environ.get('NODE_BIN', 'node')
UV = 'UniversalValidator.php'
LOGIC = 'php/Logic.php'
RULES = 'php/AnnotationRules.php'
MODES = 'php/modes.json'
ENGINE = 'js/engine.js'
VERDICT = 'tests/confirm_php.php'
TWIN = 'tests/confirm_js.cjs'
DOM = 'tests/confirm_dom_js.cjs'
MODULE = 'tests/confirm_module_php.php'

# (name, file, original, replacement, suite)
MUTATIONS = [
    # ---- the verdict (Logic::confirmVerdict, Logic::confirmKey) ----
    ('a first entry that is a Missing Data Code compared', LOGIC,
     "        if (!self::isBlank($a) && isset($codes[trim($a)])) return 'none';\n",
     '', VERDICT),
    ('a code first entry read without trimming it', LOGIC,
     "        if (!self::isBlank($a) && isset($codes[trim($a)])) return 'none';",
     "        if (!self::isBlank($a) && isset($codes[$a])) return 'none';", VERDICT),
    ('a second entry with no first passed', LOGIC,
     "        if (self::isBlank($a)) return (self::isBlank($b) || isset($codes[trim($b)])) ? 'none' : 'differs';",
     "        if (self::isBlank($a)) return 'none';", VERDICT),
    ('a code typed second with no first called a difference', LOGIC,
     "        if (self::isBlank($a)) return (self::isBlank($b) || isset($codes[trim($b)])) ? 'none' : 'differs';",
     "        if (self::isBlank($a)) return self::isBlank($b) ? 'none' : 'differs';", VERDICT),
    ('a first entry with no second called a difference', LOGIC,
     "        if (self::isBlank($b)) return 'missing';",
     "        if (self::isBlank($b)) return 'differs';", VERDICT),
    ('a checkbox map or a boolean read as a value', LOGIC,
     "        $a = (is_string($first) || is_int($first) || is_float($first)) ? (string) $first : '';",
     "        $a = is_array($first) ? '' : (string) $first;", VERDICT),
    ('letter case ignored where the rule asks for it', LOGIC,
     "        return self::lookupKey($v, empty($spec['caseSensitive']), $mark);",
     "        return self::lookupKey($v, true, $mark);", VERDICT),
    ('letter case kept where the rule does not ask for it', LOGIC,
     "        return self::lookupKey($v, empty($spec['caseSensitive']), $mark);",
     "        return self::lookupKey($v, false, $mark);", VERDICT),
    ('a number field compared as text', LOGIC,
     "        $mark = isset($spec['mark']) && ($spec['mark'] === 'point' || $spec['mark'] === 'comma') ? $spec['mark'] : null;\n        return self::lookupKey($v, empty($spec['caseSensitive']), $mark);",
     "        $mark = null;\n        return self::lookupKey($v, empty($spec['caseSensitive']), $mark);", VERDICT),
    ('"compare":"digits" ignored', LOGIC,
     "        if (!empty($spec['digits'])) {\n            $d = preg_replace('/[^0-9]+/', '', $v);",
     "        if (false) {\n            $d = preg_replace('/[^0-9]+/', '', $v);", VERDICT),
    ('two entries with no digit equal under "digits"', LOGIC,
     "            if (is_string($d) && $d !== '') return '%' . $d;",
     "            if (is_string($d)) return '%' . $d;", VERDICT),
    # ---- the browser's twin (QRID_confirmVerdict, QRID_confirmKey) ----
    ('the page compares a code first entry', ENGINE,
     '  if(!QRID_isBlank(a) && QRID_codeIn(a, set)) return "none";\n',
     '', TWIN),
    ('the page passes a second entry with no first', ENGINE,
     '  if(QRID_isBlank(a)) return (QRID_isBlank(b) || QRID_codeIn(b, set)) ? "none" : "differs";',
     '  if(QRID_isBlank(a)) return "none";', TWIN),
    ('the page calls a missing second a difference', ENGINE,
     '  if(QRID_isBlank(b)) return "missing";',
     '  if(QRID_isBlank(b)) return "differs";', TWIN),
    ('the page reads a boolean as a value', ENGINE,
     '  function scalar(v){ return (typeof v === "string" || typeof v === "number") ? String(v) : ""; }',
     '  function scalar(v){ return v == null ? "" : String(v); }', TWIN),
    ('the page ignores letter case where the rule asks for it', ENGINE,
     '  return QRID_lookupKey(v, spec.caseSensitive !== true, mark);',
     '  return QRID_lookupKey(v, true, mark);', TWIN),
    ('the page compares a number field as text', ENGINE,
     '  var mark = (spec.mark === "point" || spec.mark === "comma") ? spec.mark : null;\n  return QRID_lookupKey(',
     '  var mark = null;\n  return QRID_lookupKey(', TWIN),
    ('the page ignores "compare":"digits"', ENGINE,
     '  if(spec.digits === true){\n    var d = v.replace(',
     '  if(false){\n    var d = v.replace(', TWIN),
    ('the page calls two entries with no digit equal under "digits"', ENGINE,
     '    if(d !== "") return "%" + d;',
     '    return "%" + d;', TWIN),
    # ---- the page: mask, paste, copy, verdict, guard ----
    ('a paste into the second entry let through', ENGINE,
     '      input.addEventListener("paste", refuse);\n',
     '', DOM),
    ('a drop into the second entry let through', ENGINE,
     '      input.addEventListener("drop", refuse);\n',
     '', DOM),
    ("the browser's other insertions let through", ENGINE,
     '        if(e && typeof e.inputType === "string" && NOT_TYPED[e.inputType] === 1) refuse(e);',
     '        if(false) refuse(e);', DOM),
    ('typing refused as if it were a paste', ENGINE,
     '        if(e && typeof e.inputType === "string" && NOT_TYPED[e.inputType] === 1) refuse(e);',
     '        if(e && typeof e.inputType === "string") refuse(e);', DOM),
    ('"paste":"allow" not honoured', ENGINE,
     '      return act.length === 1 && !act[0].deferred && act[0].paste === "refuse";',
     '      return act.length === 1 && !act[0].deferred;', DOM),
    ('copy out of the hidden first entry let through', ENGINE,
     '  function out(e){ if(on && e && e.preventDefault) e.preventDefault(); }',
     '  function out(e){}', DOM),
    ('copy out of a shown first entry refused', ENGINE,
     '  function out(e){ if(on && e && e.preventDefault) e.preventDefault(); }',
     '  function out(e){ if(e && e.preventDefault) e.preventDefault(); }', DOM),
    ('cut out of the hidden first entry let through', ENGINE,
     '  el.addEventListener("cut", out);\n',
     '', DOM),
    ('a drag out of the hidden first entry let through', ENGINE,
     '  el.addEventListener("dragstart", out);\n',
     '', DOM),
    ('the first entry never hidden', ENGINE,
     '      hide(!QRID_isBlank(a));',
     '      hide(false);', DOM),
    ('a blank first entry hidden', ENGINE,
     '      hide(!QRID_isBlank(a));',
     '      hide(true);', DOM),
    ('the first entry shown again before the two match', ENGINE,
     '        misses = 0; judged = null;\n        hide(false);',
     '        misses = 0; judged = null;', DOM),
    ('Show does not show the first entry', ENGINE,
     '    peek = !peek;',
     '    peek = false;', DOM),
    ('Show works with no mask on', ENGINE,
     '    if(!on) return;\n    peek = !peek;',
     '    peek = !peek;', DOM),
    ('a @PASSWORDMASK first entry given a Show button', ENGINE,
     '    var mask = String(first.type || "").toLowerCase() === "password" ? null : QRID_confirmMask(first, OF);',
     '    var mask = QRID_confirmMask(first, OF);', DOM),
    ('the native mask not put on', ENGINE,
     '      QRID_styleSet(el, "-webkit-text-security", hide ? "disc" : "", "");',
     '      QRID_styleSet(el, "-webkit-text-security", "", "");', DOM),
    ('the fallback mask leaves the text showing', ENGINE,
     '        QRID_styleSet(el, "color", "transparent", "important");\n',
     '', DOM),
    ("the fallback mask's colour not put back", ENGINE,
     '      QRID_styleSet(el, "color", saved.color ? saved.color.v : "", saved.color ? saved.color.pr : "");\n',
     '', DOM),
    ('live piping of the first entry left showing', ENGINE,
     '      now[j].style.visibility = "hidden";\n',
     '', DOM),
    ('the screen-reader note kept once the mask is off', ENGINE,
     '    note.innerHTML = on ? QRID_escapeHtml(T.hidden) : "";',
     '    note.innerHTML = QRID_escapeHtml(T.hidden);', DOM),
    ('the save let through while the entries differ', ENGINE,
     '      hide(!QRID_isBlank(a));\n      setGuard(true, V.blockSave);',
     '      hide(!QRID_isBlank(a));\n      setGuard(false);', DOM),
    ('a second entry typed and never left not judged at save', ENGINE,
     '                __qridRecheck: function(){ check("save"); } };',
     '                __qridRecheck: function(){} };', DOM),
    ('the page default turned to off', ENGINE,
     '    var BLOCK = cfg.blockSave || "hard";\n    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){\n'
     '      configError = \'blockSave must be "off", "confirm" or "hard" — got "\' + BLOCK + \'".\';\n    }\n    var of = ',
     '    var BLOCK = cfg.blockSave || "off";\n    if(!configError && BLOCK !== "off" && BLOCK !== "confirm" && BLOCK !== "hard"){\n'
     '      configError = \'blockSave must be "off", "confirm" or "hard" — got "\' + BLOCK + \'".\';\n    }\n    var of = ', DOM),
    ('the same second entry left again counted as a new miss', ENGINE,
     '      if(why === "second" && String(b) !== judged){ misses++; judged = String(b); }',
     '      if(why === "second"){ misses++; judged = String(b); }', DOM),
    ('leaving the first entry counted as a miss', ENGINE,
     '      if(why === "second" && String(b) !== judged){ misses++; judged = String(b); }',
     '      if(String(b) !== judged){ misses++; judged = String(b); }', DOM),
    ('"check the source" said one miss late', ENGINE,
     '        + (misses >= QRID_CONFIRM_AGAIN_AFTER ? " " + QRID_escapeHtml(T.again) : "") + noPaste();',
     '        + (misses > QRID_CONFIRM_AGAIN_AFTER ? " " + QRID_escapeHtml(T.again) : "") + noPaste();', DOM),
    ('a tick shown for a pair saved equal', ENGINE,
     '        var tick = verdict === "match" && (ticked || why === "first" || why === "second");',
     '        var tick = verdict === "match";', DOM),
    ('no tick when the second entry is left matching', ENGINE,
     '        var tick = verdict === "match" && (ticked || why === "first" || why === "second");',
     '        var tick = verdict === "match" && ticked;', DOM),
    ('a verdict given while the second entry is typed', ENGINE,
     '      input.addEventListener("blur", function(){ check("second"); });\n',
     '      input.addEventListener("blur", function(){ check("second"); });\n'
     '      input.addEventListener("input", function(){ check("second"); });\n', DOM),
    ('no verdict when the second entry is left', ENGINE,
     '      input.addEventListener("change", function(){ refused = false; check("second"); });\n'
     '      input.addEventListener("blur", function(){ check("second"); });\n',
     '', DOM),
    ('no verdict when the first entry is changed after a match', ENGINE,
     '      first.addEventListener("change", function(){ check("first"); });\n'
     '      first.addEventListener("blur", function(){ check("first"); });\n',
     '', DOM),
    ("the rule's message put on the page unescaped", ENGINE,
     '(V.message ? QRID_ruleHtml(V, "message") : QRID_escapeHtml(T.differ))',
     '(V.message ? V.message : QRID_escapeHtml(T.differ))', DOM),
    ("the first entry's label put on the page unescaped", ENGINE,
     '        msg.innerHTML = QRID_escapeHtml(T.hint.replace("{label}", function(){ return label(); })) + noPaste();',
     '        msg.innerHTML = T.hint.replace("{label}", function(){ return label(); }) + noPaste();', DOM),
    ('a pair in a hidden row still judged', ENGINE,
     '      if(QRID_fieldHidden(input) || QRID_fieldHidden(first)){ hide(false); clear(); return; }',
     '      if(false){ hide(false); clear(); return; }', DOM),
    ('a pair with no active branch still judged', ENGINE,
     '        if(QRID_renderRuleDeferral(msg, input, QRID_CONFIG, "v")){ setGuard(false); QRID_setModeState(input, "v", null); return; }\n'
     '        clear(); return;\n      }\n      if(act.length > 1){                               /* branch conflict: show, never block */\n        hide(false);',
     '      }\n      if(act.length > 1){                               /* branch conflict: show, never block */\n        hide(false);', DOM),
    ('the browser offered to fill in the second entry', ENGINE,
     '    if(ANY_REFUSE && input.setAttribute) input.setAttribute("autocomplete", "off");\n',
     '', DOM),
    ("the field's test calls a difference valid", ENGINE,
     '        return v === "none" || v === "match"; } });',
     '        return true; } });', DOM),
    ('no rule with a bad "of" refused on the page', ENGINE,
     '    if(!configError && !/^[a-z][a-z0-9_]*$/.test(of)) configError = "@UVCONFIRM needs the field whose value this field types again.";\n',
     '', DOM),
    ('a pair whose first entry is drawn after load never attached', ENGINE,
     '    QRID_lateAttach(function(){ pending = pending.filter(function(f){ return !attach(f); }); return !pending.length; });\n'
     '  }\n  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);\n  else boot();\n}\n'
     '/* ---- counter (@UVCOUNTER)',
     '    pending.filter(function(f){ return !attach(f); });\n'
     '  }\n  if(document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);\n  else boot();\n}\n'
     '/* ---- counter (@UVCOUNTER)', DOM),
    # ---- the grammar (parseConfirmValue, checkConfirm) ----
    ('the save not held when the tag says nothing', RULES,
     "        if (!isset($out['blockSave'])) $out['blockSave'] = 'hard';\n",
     '', VERDICT),
    ('"compare":"exact" kept as if it were another value', RULES,
     "            if (isset($cfg['compare']) && $cfg['compare'] !== 'exact') $out['confirmCompare'] = $cfg['compare'];",
     "            if (isset($cfg['compare'])) $out['confirmCompare'] = $cfg['compare'];", VERDICT),
    ('"paste":"refuse" kept as if it were another value', RULES,
     "            if (isset($cfg['paste']) && $cfg['paste'] !== 'refuse') $out['confirmPaste'] = $cfg['paste'];",
     "            if (isset($cfg['paste'])) $out['confirmPaste'] = $cfg['paste'];", VERDICT),
    ('"references" not refused by name', RULES,
     "            if (array_key_exists('references', $cfg)) {\n                return ['error' => self::TAG_CONFIRM . ' takes no",
     "            if (false) {\n                return ['error' => self::TAG_CONFIRM . ' takes no", VERDICT),
    ('an "of" with an event or instance refused as a bad shape', RULES,
     "        if (preg_match('/^\\[[^\\[\\]]+\\](\\[[^\\[\\]]+\\])+$/D', $ref)) {",
     "        if (false) {", VERDICT),
    ('a JSON form with no "of" let through', RULES,
     "            if (!array_key_exists('of', $cfg)) {",
     "            if (false) {", VERDICT),
    ('another "compare" let through', RULES,
     "        if (array_key_exists('confirmCompare', $frag) && $frag['confirmCompare'] !== 'digits') {",
     "        if (false) {", VERDICT),
    ('another "paste" let through', RULES,
     "        if (array_key_exists('confirmPaste', $frag) && $frag['confirmPaste'] !== 'allow') {",
     "        if (false) {", VERDICT),
    ('a fragment with two fields in "of" let through', RULES,
     "        if (!is_array($of) || count($of) !== 1 || !isset($of[0])",
     "        if (!is_array($of) || !isset($of[0])", VERDICT),
    # ---- the dictionary hook (annotateConfirmDictionary, confirmFieldProblem) ----
    ('an "of" that names the field itself let through', UV,
     '        if (self::confirmOfOf($frag) === $name) {',
     '        if (false) {', MODULE),
    ('an "of" that is no field of the project let through', UV,
     "        if (!isset($dd[$of])) return $err($ofRef . ', which is not a field of this project.');\n",
     "        if (!isset($dd[$of])) return $frag;\n", MODULE),
    ('an "of" that is no Text field let through', UV,
     "        if ($type !== 'text') return $err(",
     "        if (false) return $err(", MODULE),
    ('an "of" on another form let through', UV,
     "        if ($form !== $there) {\n            return $err($ofRef . ', which is on the form",
     "        if (false) {\n            return $err($ofRef . ', which is on the form", MODULE),
    ('the record ID field let through', UV,
     '            if ($f === $pk) return $err($what',
     '            if (false) return $err($what', MODULE),
    ('two fields with different validations let through', UV,
     '        if ($va !== $vb) {',
     '        if (false) {', MODULE),
    ('a comma-decimal number field compared with the point', UV,
     "            $frag['confirmMark'] = substr($va, -strlen('_comma_decimal')) === '_comma_decimal' ? 'comma' : 'point';",
     "            $frag['confirmMark'] = 'point';", MODULE),
    ('a number field compared as text on the server', UV,
     "            $frag['confirmMark'] = substr($va, -strlen('_comma_decimal')) === '_comma_decimal' ? 'comma' : 'point';\n",
     '', MODULE),
    ('"digits" on a number field let through', UV,
     "            if ((isset($frag['confirmCompare']) ? $frag['confirmCompare'] : null) === 'digits') {",
     "            if (false) {", MODULE),
    ('an Identifier first entry with an unmarked second let through', UV,
     '        if ($marked($of) && !$marked($name)) {',
     '        if (false) {', MODULE),
    ('the "of" field not checked for a fill tag or a lock', UV,
     "        foreach ([$name => 'this field', $of => '\"of\" field \"[' . $of . ']\"'] as $f => $who) {",
     "        foreach ([$name => 'this field'] as $f => $who) {", MODULE),
    ('a field REDCap fills in let through', UV,
     "        if ($t !== null) return $who . ' has @' . strtoupper($t) . $inValue($t)",
     "        if (false) return $who . ' has @' . strtoupper($t) . $inValue($t)", MODULE),
    ("a tag inside another tag's value not told apart", UV,
     "            return preg_match('/@' . preg_quote($t, '/') . '(?![\\w-])/i', $ann) ? ''",
     "            return true ? ''", MODULE),
    ('a read-only field let through', UV,
     "        if (preg_match('/@(READONLY(?:-[A-Z]+)?)(?![\\w-])/i', $raw, $m)) {\n            return $who . ' has @'",
     "        if (false) {\n            return $who . ' has @'", MODULE),
    ('a hidden field let through', UV,
     "        if (preg_match('/@HIDDEN(-FORM|-SURVEY)?(?![\\w-])/i', $raw, $m)) {\n            $t = 'HIDDEN'",
     "        if (false) {\n            $t = 'HIDDEN'", MODULE),
    ('a field that searches an ontology let through', UV,
     "        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*:/', $enum)) {\n            return $who . ' searches",
     "        if (false) {\n            return $who . ' searches", MODULE),
    ('a field the module numbers or locks let through', UV,
     "            if (preg_match('/' . preg_quote($mt, '/') . '(?![\\w-])/i', $ann)) return $who . ' carries '",
     "            if (false) return $who . ' carries '", MODULE),
    ('a label, note or header that pipes the first entry let through', UV,
     "            if (isset($dd[$name][$col]) && preg_match($pipe, (string) $dd[$name][$col])) {",
     "            if (false) {", MODULE),
    ('a @PLACEHOLDER that pipes the first entry let through', UV,
     "                if (preg_match($pipe, $text)) {",
     "                if (false) {", MODULE),
    ('piping with a ":label" or "(code)" suffix let through', UV,
     "        $pipe = '/\\[' . preg_quote($of, '/') . '(?=[\\]:(])/';",
     "        $pipe = '/\\[' . preg_quote($of, '/') . '(?=\\])/';", MODULE),
    # ---- the project pass (confirmPairs) ----
    ('the project pass left out', UV,
     "        $resolved = $this->confirmPairs($this->justifyAcrossPages(self::applyJustify(self::markCounterChains(self::markReturnClashes(Branching::resolve($out)),\n            $this->dataDictionary($pid) ?: [])), $pid), $pid);",
     "        $resolved = $this->justifyAcrossPages(self::applyJustify(self::markCounterChains(self::markReturnClashes(Branching::resolve($out)),\n            $this->dataDictionary($pid) ?: [])), $pid);", MODULE),
    ('a field confirmed by two fields let through', UV,
     '                if ($others) {',
     '                if (false) {', MODULE),
    ('an "of" that is itself a second entry let through', UV,
     '                } elseif (isset($confirming[$of])) {',
     '                } elseif (false) {', MODULE),
    ('a pair on two survey pages let through', UV,
     '                    if (isset($p[$f], $p[$of]) && $p[$f] !== $p[$of]) {',
     '                    if (false) {', MODULE),
    ('a refused rule left live, its refusal only on a copy', UV,
     "            $rules[$i] = array_shift($mine);\n            foreach ($mine as $x) $split[] = $x;\n        }\n"
     "        foreach ($split as $x) $rules[] = $x;\n        return $rules;\n    }\n\n    /**\n     * Confirm mode",
     "            $split[] = array_shift($mine);\n            foreach ($mine as $x) $split[] = $x;\n        }\n"
     "        foreach ($split as $x) $rules[] = $x;\n        return $rules;\n    }\n\n    /**\n     * Confirm mode", MODULE),
    # ---- the audit and the scan (findingsConfirm) ----
    ('an "of" this context could not read judged as blank', UV,
     "            if ($state !== 'ok') {\n                $out['unconfigurable'][] = ['fields' => [$field], 'why' => '\"of\" '",
     "            if (false) {\n                $out['unconfigurable'][] = ['fields' => [$field], 'why' => '\"of\" '", MODULE),
    ('a first entry with no second not reported', UV,
     "            if ($verdict !== 'missing' && $verdict !== 'differs') continue;",
     "            if ($verdict !== 'differs') continue;", MODULE),
    ("the project's Missing Data Codes not read", UV,
     '            if ($codes === null) $codes = $this->missingDataCodes($project_id);\n'
     '            $second = isset($values[$field]) ? $values[$field] : null;',
     '            if ($codes === null) $codes = [];\n'
     '            $second = isset($values[$field]) ? $values[$field] : null;', MODULE),
    ("the rule's letter case not used on the server", UV,
     "                'caseSensitive' => !empty($r['caseSensitive']),\n                'digits' => (isset($r['confirmCompare'])",
     "                'caseSensitive' => false,\n                'digits' => (isset($r['confirmCompare'])", MODULE),
    ('"digits" not used on the server', UV,
     "                'digits' => (isset($r['confirmCompare']) ? $r['confirmCompare'] : null) === 'digits'];",
     "                'digits' => false];", MODULE),
    # ---- the registry ----
    ('partial survey saves held', MODES,
     '      "surveySave": "complete",\n      "refKeys": [\n        {"key": "confirmOf", "kind": "fieldList", "role": "test"}',
     '      "refKeys": [\n        {"key": "confirmOf", "kind": "fieldList", "role": "test"}', VERDICT),
    ('two branches of one field let name two first entries', MODES,
     '      "uniformBranchKeys": {"confirmOf": "of"},\n',
     '', MODULE),
    # The role of "confirmOf" is not mutated: "of" is always on the field's own
    # form, so the dependent-form reads that skip a "lookup" role never apply.
]


def run(suite, cwd):
    cmd = [NODE, suite] if suite.endswith('.cjs') else [PHP, suite]
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace')


def main():
    survived = []
    with tempfile.TemporaryDirectory(prefix='uv-confirm-mutations-') as directory:
        copy = Path(directory)
        for folder in ['php', 'js', 'tests', 'data', 'docs', 'site', 'pages']:
            shutil.copytree(ROOT / folder, copy / folder)
        for filename in [UV, 'config.json']:
            shutil.copy2(ROOT / filename, copy / filename)
        # in the copy, so a suite the copy alone breaks stops the run
        for suite in sorted({m[-1] for m in MUTATIONS}):
            res = run(suite, copy)
            if res.returncode != 0:
                sys.exit(f'{suite} fails in the copy before any mutation:\n{res.stdout[-2000:]}{res.stderr[-2000:]}')
        for name, filename, original, replacement, suite in MUTATIONS:
            path = copy / filename
            source = path.read_text(encoding='utf-8')
            if source.count(original) != 1:
                sys.exit(f'{name}: the anchor must occur once in {filename}, found {source.count(original)}')
            path.write_text(source.replace(original, replacement), encoding='utf-8', newline='')
            if filename.endswith('.php'):
                subprocess.run([PHP, '-l', str(path)], check=True, stdout=subprocess.DEVNULL)
            result = run(suite, copy)
            path.write_text(source, encoding='utf-8', newline='')
            if result.returncode == 0:
                survived.append(name)
                print(f'SURVIVED: {name} ({suite})')
            else:
                print(f'killed: {name}')
    if survived:
        sys.exit(f'confirm_mutations: {len(survived)} of {len(MUTATIONS)} mutations survived')
    print(f'confirm_mutations: {len(MUTATIONS)} mutations, every one killed')


if __name__ == '__main__':
    main()
