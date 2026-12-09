#!/usr/bin/env python3
"""Mutations of arithmetic in conditions, applied only to a disposable copy.

Each mutation breaks one guarantee the suites claim to hold. The named suite must then fail;
a mutation it survives is a hole in the tests. The anchors are exact text and must occur once.

The list covers the plan's (a memo key that ignores the option; walks that do not go into
arithmetic; fold pre-summing or baking for a viewer not entitled; normalizeNumber for
deltaNumber; = answering blanks by identity; not polarity; the divisor's sign; the budget;
the minus and bracket rules) and the review's (conditionKindProblem, operandRef,
requiredValues, canonicalKey and the window and delta readers of the page; operandRef is
checked by tests/arith_php.php, and why it has no mutation is said below).

Usage: PHP_BIN=php python tests/arith_mutations.py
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
DECIMAL = 'php/ExactDecimal.php'
TLOGIC = 'php/TemporalLogic.php'
TRULES = 'php/TemporalRules.php'
TINTEG = 'php/TemporalIntegration.php'
SCANRUNS = 'php/ScanRuns.php'
RULES = 'php/AnnotationRules.php'
MODEREG = 'php/ModeRegistry.php'
MODES = 'php/modes.json'
ENGINE = 'js/engine.js'
ARITH = 'tests/arith_php.php'
TWIN = 'tests/arith_js.cjs'
MODULE = 'tests/arith_module_php.php'
DOM = 'tests/arith_dom_js.cjs'
TEMPORAL = 'tests/temporal_integration_php.php'
SCOPE = 'tests/rule_scope_php.php'

# fold's baking of an operand with arithmetic, one field at a time
FOLD_BAKE = '                            foreach ([2, 3] as $slot) $ast[$slot] = self::mapOperands($ast[$slot], $bake);'
# fold worked out an operand of off-page fields only, and sent the page its sum
FOLD_PRESUM = ('                            foreach ([2, 3] as $slot) {\n'
               '                                $own = array_filter(self::leaves($ast[$slot]), function ($o) use ($liveFields) { return $o[0] === \'ref\' && isset($liveFields[$o[1]]); });\n'
               '                                $v = $ast[$slot][0] === \'arith\' && !$own ? self::arithValue($ast[$slot], $values, $numbers, $codes, null) : null;\n'
               '                                $ast[$slot] = $v !== null && $v[\'state\'] === \'ok\' ? [\'arith\', \'/\', [[\'lit\', $v[\'numerator\']], [\'lit\', $v[\'denominator\']]]]\n'
               '                                    : self::mapOperands($ast[$slot], $bake);\n'
               '                            }')
# Logic::arithCompare's verdict where an operand has no answer
NO_ANSWER = '                    return $r === null ? $blank : $r;'
# the page's verdict where an operand has no answer or passed the limit
PAGE_NO_ANSWER = '  if(bad !== null) return bad.state === "limit" ? limit : blank;'
# ExactDecimal's division: the sign of the divisor moves to the numerator
DIVIDE = ("            $n=self::scale($x['numerator'],$y['denominator']);$d=self::scale($x['denominator'],ltrim($y['numerator'],'-'));\n"
          "            if($n!==null&&$y['numerator'][0]==='-')$n=self::negate($n);")
PAGE_DIVIDE = ("    var n=scale(x.numerator,y.denominator),dd=scale(x.denominator,y.numerator.replace(/^-/,''));\n"
               "    if(n!==null&&y.numerator.charAt(0)==='-')n=QRID_decimalNegate(n);")
# An operand is one field. operandRef has no mutation here: it drops the option, and
# "[a]+1=''" would not parse even with it (a text literal compared with arithmetic is
# refused), so no one change lets an operand read arithmetic; tests/arith_php.php checks
# the answer, and the page's readers of an operand from the server are mutated below.
# findingsConstraint's test, worked out once per rule with the record's budget
ASSERT_CHARGE = ("                    false, $this->evaluationCharge($project_id), $limited);\n"
                 "                if ($limited) {\n"
                 "                    // never a silent pass: the rule could not be checked\n"
                 "                    $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => self::arithLimitWhy('assert')")
WHEN_LIMIT = ("            if ($limited) {\n"
              "                // never a silent pass: the rule could not be checked\n"
              "                $out['unconfigurable'][] = ['fields' => $rule['fields'], 'why' => self::arithLimitWhy('when')")
CANON_SORT = "            if ($n[1] === '+' || $n[1] === '*') usort($kids, function ($x, $y) { return strcmp(json_encode($x), json_encode($y)); });\n"
CANON = CANON_SORT + "            return ['arith', $n[1], $kids];"
REDTEAM = 'tests/arith_redteam_php.php'
AGG = 'tests/arith_aggregate_php.php'
RESOLVER = 'php/AddressResolver.php'
COUNTER_MOD = 'tests/counter_module_php.php'
RATIONAL = 'tests/exact_rational_php.php'

# (name, file, original, replacement, suite)
MUTATIONS = [
    # ---- the parse option ----
    ('the parse memo ignores the arithmetic option', LOGIC,
     "        $key = (empty($opts['qualified']) ? 'p' : 'q') . (empty($opts['arith']) ? 'n' : 'a') . $expr;",
     "        $key = (empty($opts['qualified']) ? 'p' : 'q') . $expr;", ARITH),
    ('condOptions gives arithmetic to a key that is no condition key', MODEREG,
     "        $arith = false;\n        if (!empty($opts['arith'])) {",
     "        $arith = !empty($opts['arith']);\n        if (!empty($opts['arith'])) {", ARITH),
    ('the @UVCOUNTER "when" takes no arithmetic', MODES,
     '{"key": "counterWhen", "kind": "cond", "role": "count", "label": "when", "arith": true}',
     '{"key": "counterWhen", "kind": "cond", "role": "count", "label": "when"}', ARITH),
    # ---- the parser ----
    ('a minus after an operand is not a subtraction', LOGIC,
     "                if ($arith && $ch === '-' && self::endsOperand($tokens)) { $tokens[] = ['ar', '-']; $i++; continue; }",
     '', ARITH),
    ('a bracket before an arithmetic operator is not an operand', LOGIC,
     "                if ($after !== null && ($after[0] === 'op' || $after[0] === 'ar')) return self::parseCmp($st, $depth);",
     "                if ($after !== null && $after[0] === 'op') return self::parseCmp($st, $depth);", ARITH),
    ('- reads right to left', LOGIC,
     '            $r = self::parseTerm($st, $depth);',
     '            $r = self::parseSum($st, $depth);', ARITH),
    ('the right of * or / reads a whole sum', LOGIC,
     '            $r = self::parseUnary($st, $depth);',
     '            $r = self::parseSum($st, $depth);', ARITH),
    ('a unary minus dropped', LOGIC,
     "            return self::arithNode($st, 'neg', [$x]);",
     '            return $x;', ARITH),
    ('the page: a minus after an operand is not a subtraction', ENGINE,
     '      if(arith && ch === "-" && QRID_whenEndsOperand(tokens)){ tokens.push(["ar", "-"]); i++; continue; }',
     '', TWIN),
    ('the page: a bracket before an arithmetic operator is not an operand', ENGINE,
     '      if(after !== null && (after[0] === "op" || after[0] === "ar")) return QRID_whenCmp(st, depth);',
     '      if(after !== null && after[0] === "op") return QRID_whenCmp(st, depth);', TWIN),
    ('the page: - reads right to left', ENGINE,
     '    var r = QRID_whenTerm(st, depth);',
     '    var r = QRID_whenSum(st, depth);', TWIN),
    # ---- the walks ----
    ('the walks do not go into arithmetic (collectRefs, leaves)', LOGIC,
     "            $kids = $kind === 'arith' ? $n[2] : ",
     "            $kids = $kind === 'arith' ? [] : ", ARITH),
    ('children() does not go into arithmetic (the visitor)', LOGIC,
     "        if ($kind === 'arith') return $n[2];",
     "        if ($kind === 'arith') return [];", 'tests/walkers_php.php'),
    ('refFields reads a condition without arithmetic', MODEREG,
     "                $p = Logic::parse($kt[1], self::condOptions($kt[0], ['arith' => true]));",
     "                $p = Logic::parse($kt[1], self::condOptions($kt[0], []));", ARITH),
    ('the page: the walks do not go into arithmetic (QRID_whenCollectRefs)', ENGINE,
     '  if(kind === "arith") return n[2];',
     '  if(kind === "arith") return [];', TWIN),
    ('requiredValues takes arithmetic for a value', LOGIC,
     "            if ($p[0][0] === 'ref' && $p[1][0] === 'lit') $out[$p[0][1] . '(' . (string) $p[0][2] . ')'][] = $p[1][1];",
     "            if ($p[0][0] === 'ref' && $p[1][0] !== 'ref') $out[$p[0][1] . '(' . (string) $p[0][2] . ')'][] = $p[1][1];", ARITH),
    ('canonicalKey drops the operation', LOGIC,
     "            return ['arith', $n[1], $kids];",
     "            return ['arith', '+', $kids];", ARITH),
    ('canonicalKey drops the order of the operands', LOGIC, CANON,
     CANON.replace("            return ['arith'", "            sort($kids);\n            return ['arith'"), ARITH),
    ('the page reads a "from" operand with arithmetic', ENGINE,
     '      else if(op && op.length && (op[0] === "ref" || op[0] === "lit" || op[0] === "withheld")) fromOp = op;',
     '      else if(op && op.length) fromOp = op;', DOM),
    ('the page reads a "vs" operand with arithmetic', ENGINE,
     '      if(op && op.length && (op[0] === "ref" || op[0] === "lit" || op[0] === "withheld")) vsOp = op;',
     '      if(op && op.length) vsOp = op;', DOM),
    # ---- the verdict ----
    ('= answers blanks by identity', LOGIC, NO_ANSWER,
     "                    return $r === null ? ($ast[1] === '=' ? true : $blank) : $r;", ARITH),
    ('no answer ignores the polarity of not', LOGIC, NO_ANSWER,
     '                    return $r === null ? self::BLANK_PASSES : $r;', ARITH),
    ('the limit is not said', LOGIC,
     "                    if ($r === 'limit') { $limited = true; return $blank; }",
     "                    if ($r === 'limit') return $blank;", ARITH),
    ('the limit is lost under not', LOGIC,
     '                return !self::evaluate($ast[1], $values, !$blank, $caseSensitive, $numbers, $codes, !$mixed, $charge, $limited);',
     '                return !self::evaluate($ast[1], $values, !$blank, $caseSensitive, $numbers, $codes, !$mixed, $charge);', ARITH),
    ('an unknown settles before no answer', LOGIC,
     "            if ($k !== null && $k['state'] !== 'limit') return ['state' => 'none'];\n            if ($k === null) $out = ['state' => 'unknown'];",
     "            if ($k === null) return ['state' => 'unknown'];\n            if ($k !== null && $k['state'] !== 'limit') return ['state' => 'none'];", ARITH),
    ('normalizeNumber reads the operands', LOGIC,
     '        $n = self::deltaNumber($value, $decimalComma);',
     '        $n = self::normalizeNumber($value, $decimalComma);', ARITH),
    ('a Missing Data Code read as a number', LOGIC,
     "        if (self::isMissingCode($v, $codes)) return ['state' => 'none'];\n        return self::arithNumber((string) $v,",
     "        return self::arithNumber((string) $v,", ARITH),
    ('a checkbox option read as blank', LOGIC,
     "            return self::arithNumber(is_array($v) && isset($v[$op[2]]) && (string) $v[$op[2]] === '1' ? '1' : '0', false);",
     "            return ['state' => 'none'];", ARITH),
    ('a decimal comma not read', LOGIC,
     "        return self::arithNumber((string) $v, isset($numbers[$op[1]]) && $numbers[$op[1]] === 'comma');",
     "        return self::arithNumber((string) $v, false);", ARITH),
    # the digits' division: short values take the machine-integer paths, so the chains of
    # tests/exact_rational_php.php over long values are what reach it
    ('the divisor keeps its sign in the denominator', DECIMAL, DIVIDE,
     "            $n=self::scale($x['numerator'],$y['denominator']);$d=self::scale($x['denominator'],$y['numerator']);", RATIONAL),
    ('division by zero answered', DECIMAL,
     "            if($y['numerator']==='0')return ['state'=>'none'];", '', RATIONAL),
    ("a small division keeps the divisor's sign in the denominator", DECIMAL,
     "        $n=self::smallMul($xn,$yd);$d=self::smallMul($xd,[$yn[0]<0?-$yn[0]:$yn[0],$yn[1]]);",
     "        $n=self::smallMul($xn,$yd);$d=self::smallMul($xd,$yn);", RATIONAL),
    ('a small division by zero answered', DECIMAL,
     "        if($y['numerator']==='0')return ['state'=>'none'];\n        $abs=",
     "        $abs=", RATIONAL),
    ('a small sum over one denominator written over the other', DECIMAL,
     "                    'denominator'=>$y['denominator']==='1'?$x['denominator']:self::smallText($d[0],$d[1])];\n        }\n        if($op==='*'){",
     "                    'denominator'=>$y['denominator']];\n        }\n        if($op==='*'){", RATIONAL),
    ('abs keeps the sign', DECIMAL,
     "        if($op==='abs')return self::ratio(ltrim($x['numerator'],'-'),$x['denominator']);",
     "        if($op==='abs')return self::ratio($x['numerator'],$x['denominator']);", ARITH),
    ('a comparison past the digit limit answered', LOGIC,
     "        if ($c === null) return 'limit';",
     '        if ($c === null) return false;', ARITH),
    ('the page: = answers blanks by identity', ENGINE, PAGE_NO_ANSWER,
     '  if(bad !== null) return bad.state === "limit" ? limit : (ast[1] === "=" ? true : blank);', TWIN),
    ('the page: no answer ignores the polarity of not', ENGINE, PAGE_NO_ANSWER,
     '  if(bad !== null) return bad.state === "limit" ? limit : QRID_BLANK_PASSES;', TWIN),
    ('the page: the limit ignores the polarity of not', ENGINE, PAGE_NO_ANSWER,
     '  if(bad !== null) return bad.state === "limit" ? false : blank;', TWIN),
    ('the page: the limit passes a test (DLT-4)', ENGINE, PAGE_NO_ANSWER,
     '  if(bad !== null) return blank;', DOM),
    ('the page: a decimal comma not read', ENGINE,
     '  var n = QRID_deltaNumber(value, !!decimalComma);',
     '  var n = QRID_deltaNumber(value, false);', TWIN),
    ('the page: a number past the limit read as no answer', ENGINE,
     '  if(n === false) return { state: "limit" };\n  if(n === null || n === "") return { state: "none" };\n  var r = QRID_ratOf(n);',
     '  if(n === false) return { state: "none" };\n  if(n === null || n === "") return { state: "none" };\n  var r = QRID_ratOf(n);', TWIN),
    ('the page: a Missing Data Code read as a number', ENGINE,
     '  if(typeof resolve.isMissing === "function" && resolve.isMissing(v)) return { state: "none" };\n  return QRID_arithNumber(v, typeof',
     '  return QRID_arithNumber(v, typeof', TWIN),
    ('the page: the divisor keeps its sign in the denominator', ENGINE, PAGE_DIVIDE,
     '    var n=scale(x.numerator,y.denominator),dd=scale(x.denominator,y.numerator);', TWIN),
    ('the page: a compiled tree past the limit is unknown', ENGINE,
     "  if(bad!==null)return bad.state==='none'?blank:(bad.state==='limit'?limit:null);",
     "  if(bad!==null)return bad.state==='none'?blank:null;", TWIN),
    ('the page: an average read as its sum', ENGINE,
     "    return b2!==null?b2:QRID_ratStep('/',[n,d]);", '    return n;', TWIN),
    ('an average read as its sum', TLOGIC,
     "            return $bad!==null?$bad:Logic::ratStep('/',[$n,$d],$charge);", '            return $n;', ARITH),
    ('a compiled unknown read as no answer', TLOGIC,
     "        if($bad!==null){if($bad['state']==='limit')$limited=true;return $bad['state']==='none'?$blank:null;}",
     '        if($bad!==null)return $blank;', ARITH),
    # ---- the budget ----
    ('an operation not charged', LOGIC,
     "        if (!self::spendOn($charge, ExactDecimal::arithCost($op, $kids[0], $y))) return ['state' => 'limit'];", '', ARITH),
    ('a comparison not charged', LOGIC,
     "        if (!self::spendOn($charge, ExactDecimal::ratCompareCost($x, $y))) return 'limit';", '', ARITH),
    ('the save evaluates a test without the record budget', UV, ASSERT_CHARGE,
     ASSERT_CHARGE.replace('$this->evaluationCharge($project_id)', 'null'), MODULE),
    ('a test not worked out passes silently', UV, ASSERT_CHARGE,
     ASSERT_CHARGE.replace('                if ($limited) {', '                if (false) {'), MODULE),
    ('a gate not worked out is read as off', UV, WHEN_LIMIT,
     WHEN_LIMIT.replace('            if ($limited) {', '            if (false) {'), MODULE),
    ('the scan reads a unique rule whose gate was not worked out as off', SCANRUNS,
     "            if ($limited) {\n                $refuse(self::arithLimitWhy('when', 'the unique rule\\'s \"when\" condition')",
     "            if (false) {\n                $refuse(self::arithLimitWhy('when', 'the unique rule\\'s \"when\" condition')", MODULE),
    # ---- fold ----
    ('fold bakes a field for a viewer not entitled to it', LOGIC,
     '                        if (!isset($disclosable[$f])) { $ok = false; break; }', '', ARITH),
    ('fold asks about the first off-page field only', LOGIC,
     '                        else { $offPage[$slot] = $slot; $offFields[] = $op[1]; }',
     '                        else { $offPage[$slot] = $slot; if (!$offFields) $offFields[] = $op[1]; }', ARITH),
    ('fold sends the page the sum of off-page fields', LOGIC, FOLD_BAKE, FOLD_PRESUM, ARITH),
    ('fold bakes a Missing Data Code', LOGIC,
     '($arith ? self::arithCodeCompared($ast, $values, $codes, $offSet) : self::codeCompared($ast, $values, $codes, $offSet))',
     '($arith ? false : self::codeCompared($ast, $values, $codes, $offSet))', ARITH),
    ('fold settles a comparison past the limit as its blank verdict', LOGIC,
     "                    return ['const', $r === 'limit' ? $mixed : ($r === null ? $blank : $r)];",
     "                    return ['const', $r === 'limit' || $r === null ? $blank : $r];", ARITH),
    # ---- the kinds of field (conditionKindProblem) ----
    ('arithmetic not checked for the kind of its fields', UV,
     "        if ($n[2][0] === 'arith' || $n[3][0] === 'arith') return self::arithKindProblem($n, $dd, $label, $references);", '', MODULE),
    ('arithmetic reads a field of any kind', UV,
     "            if (self::numberMarkOf($meta) !== null || $type === 'yesno' || $type === 'truefalse') continue;",
     '            continue;', MODULE),
    ('arithmetic reads a choice field with a code that is no number', UV,
     '                if ($codes && !$text) continue;', '                continue;', MODULE),
    ('a date field in arithmetic not pointed to @UVWINDOW', UV,
     "            if ($type === 'text' && $kind !== 'no date or time') {", '            if (false) {', MODULE),
    ('an extended rule takes a set of entries in arithmetic', TRULES,
     "if($collection($leaf))$errors[]='The set of entries '",
     "if(false)$errors[]='The set of entries '", TEMPORAL),
    ('an extended rule takes a date in arithmetic', TRULES,
     "elseif($leaf[0]==='binding'&&isset($refs[$leaf[1]]['type'])&&!isset($refs[$leaf[1]]['elapsedFrom']))$errors[]='Arithmetic in a condition",
     "elseif(false)$errors[]='Arithmetic in a condition", TEMPORAL),
    # ---- the setting ----
    ('the setting read as on', TINTEG,
     "            'arith'=>in_array($this->getProjectSetting('enable-condition-arithmetic',$pid),[true,1,'1','true'],true)];",
     "            'arith'=>true];", MODULE),
    ('the rule list memo ignores the setting', UV,
     " . '|arith=' . (empty($topts['arith']) ? '0' : '1');", ';', SCOPE),
    ('the Configure dialog takes arithmetic with the setting off', UV,
     "            $parseArith = $arithWas || in_array($settings['enable-condition-arithmetic'] ?? $arithWas, [true,1,'1','true'], true);",
     '            $parseArith = true;', MODULE),
    ('the refusal does not say how to allow arithmetic', RULES,
     "            return 'uses arithmetic (+ - * / or abs), which is off for this project. ' . self::ARITH_OFF;",
     '            return $error;', ARITH),
    ('a bare condition read without arithmetic where the project allows it', RULES,
     "            $p = Logic::parsePrefix($rest, ['arith' => !empty($opts['arith'])]);",
     '            $p = Logic::parsePrefix($rest);', ARITH),

    # ---- the red teams of 2026-11-25 (reports/arith-redteam-2026-11-25/) ----
    ('a note on the next line that reads no further still refuses the condition (RT-P1)', LOGIC,
     "            $continues = self::prefixEnd($joined, $joined, ['qualified' => true, 'arith' => true]) > $best;",
     "            $continues = true;", REDTEAM),
    ('bare arithmetic with the setting off does not name the setting (RT-P2)', RULES,
     "                if ($pa['length'] > 0 && !$pa['continues'] && $pa['extra'] === null) return $plain(substr($rest, 0, $pa['length']));",
     "                if (false) return $plain(substr($rest, 0, $pa['length']));", REDTEAM),
    ('arithmetic in words dropped as a note (RT-P3)', LOGIC,
     "/i', $line) !== 1;\n    }",
     "/i', $line) !== 2;\n    }", REDTEAM),
    ('a quoted zero divisor refused as a zero (RT-P4)', LOGIC,
     "            if ($t[1] === '/' && !$r['quoted'] && self::literalZero($r['node'])) {",
     "            if ($t[1] === '/' && self::literalZero($r['node'])) {", REDTEAM),
    ('a divisor zero by its literals accepted (RT-P5)', LOGIC,
     "        return $v['state'] === 'ok' && self::decCmp($v['numerator'], '0') === 0;",
     "        return $v['state'] === 'ok' && $n[0] === 'lit' && self::decCmp($v['numerator'], '0') === 0;", REDTEAM),
    ('the page accepts a divisor zero by its literals (RT-P5)', ENGINE,
     '  return v.state === "ok" && QRID_whenDecCmp(v.numerator, "0") === 0;',
     '  return v.state === "ok" && n[0] === "lit" && QRID_whenDecCmp(v.numerator, "0") === 0;', TWIN),
    ('a live field saved as a code freezes the fold (RT-P6)', LOGIC,
     "                        $offSet = array_fill_keys($offFields, true);",
     "                        $offSet = $values;", REDTEAM),
    ('"- 5" kept as arithmetic (RT-P7)', LOGIC,
     "                return ['node' => ['lit', $v[0] === '-' ? substr($v, 1) : '-' . $v], 'quoted' => false];",
     "                return self::arithNode($st, 'neg', [$x]);", REDTEAM),
    ('the page keeps "- 5" as arithmetic (RT-P7)', ENGINE,
     '      return { node: ["lit", v.charAt(0) === "-" ? v.slice(1) : "-" + v], quoted: false };',
     '      return QRID_whenArithNode(st, "neg", [x]);', TWIN),
    ('canonicalKey keeps the operands of + in order (RT-P10)', LOGIC, CANON_SORT, "", REDTEAM),
    ('canonicalKey keeps a chain of + or * apart (RT-P10)', LOGIC,
     "                if (($n[1] === '+' || $n[1] === '*') && $c[0] === 'arith' && $c[1] === $n[1]) { foreach ($c[2] as $g) $kids[] = $g; }\n                else $kids[] = $c;",
     "                $kids[] = $c;", REDTEAM),
    ('canonicalKey takes a chain of - into one operation (RT-P10)', LOGIC,
     "                if (($n[1] === '+' || $n[1] === '*') && $c[0] === 'arith' && $c[1] === $n[1]) { foreach",
     "                if ($c[0] === 'arith' && $c[1] === $n[1]) { foreach", REDTEAM),
    ('a frozen comparison worked out from the saved live value (RT-S1)', LOGIC,
     "                    return ['const', $blank];   // no saved value chooses it (RT-S1)\n",
     "", REDTEAM),
    ('a frozen selector leaves the fallback branch enforced (RT-S2)', UV,
     "                    if (isset($selectorFrozen[$g])) $rules[$i]['branches'][$bi]['deferred'] = true;",
     "", MODULE),
    ('a product that cannot fit is paid for (RT-S3)', DECIMAL,
     "        if(self::significantDigits($a)+self::significantDigits($b)>self::MAX_DIGITS)return 0;\n",
     "", REDTEAM),
    ('a blank item found after the products beside it are paid for (RT-S3)', LOGIC,
     "            if (self::arithLeaf($op, $values, $numbers, $codes)['state'] === 'none') return null;",
     "            if (self::arithLeaf($op, $values, $numbers, $codes)['state'] === 'none' && false) return null;", REDTEAM),
    ('an operation works out every operand after one with no answer (RT-S3)', LOGIC,
     "            if ($k['state'] === 'none') return $k;   // settles the operation (ratJoin): the rest is not paid for\n",
     "", REDTEAM),
    ('arithmetic pays from the event and instance budget (RT-S3)', TINTEG,
     "        $budget=$this->arithBudget;",
     "        $budget=$this->temporalBudget;", MODULE),
    ('an aggregated Missing Data Code summed (RT-E1)', RESOLVER,
     "        foreach ($members as $member) if ($this->holdsValue($member)) $values[]=$this->memberNumber($member);",
     "        foreach ($members as $member) if (trim($member['value'], ' ') !== '') $values[]=$this->memberNumber($member);", AGG),
    ('a pooled Missing Data Code summed (RT-E1)', RESOLVER,
     "            if (!$this->holdsValue($member)) continue;   // blank, or a Missing Data Code (RT-E1)",
     "            if (trim($member['value'], ' ') === '') continue;", AGG),
    ('the page bakes an aggregated code as its value (RT-E1)', TRULES,
     "if($mn[0]==='lit'&&$resolver->isMissingCode($m['value']??null))$mn=['lit',''];",
     "", AGG),
    ('the page sums a live member saved as a code (RT-E1)', ENGINE,
     "        if(typeof read.isMissing==='function'&&read.isMissing(v))return '';\n",
     "", DOM),
    ('a binding in arithmetic not held to the field kinds (RT-E2)', UV,
     "            if ($op[0] === 'binding') {",
     "            if ($op[0] === 'binding' && false) {", AGG),
    ('a decimal comma in an aggregated entry not read (RT-E7)', RESOLVER,
     "            $n = Logic::deltaNumber($v, true);\n            if (is_string($n) && $n !== '') return $n;",
     "            $n = null;", AGG),
    ('a gate past the digit limit read as false (RT-S4)', ENGINE,
     "  readGate.limitUnknown = true;",
     "", DOM),
    ('a gate reads with the test reader (RT-S4)', ENGINE,
     "blank === QRID_BLANK_INERT ? readGate : readLogic, blank, caseSensitive)",
     "readLogic, blank, caseSensitive)", DOM),
    ('an undecided term of "and" read as false (RT-S4)', ENGINE,
     "        if(tv === null){ undecided = true; continue; }",
     "        if(tv === null){ tv = false; }", DOM),
    ('"not" of an unknown read as true (RT-S4)', ENGINE,
     "      return nv === null ? null : !nv;",
     "      return !nv;", DOM),
    ('a test that does not parse reads as a failure (RT-S5)', ENGINE,
     "        return { active: function(){ return false; }, unresolved: function(){ return true; }, onChange: function(){} };",
     "        return { active: function(){ return false; }, onChange: function(){} };", DOM),
    ('the temporal digit limit named as an unresolved reference (RT-S8)', TRULES,
     "        return $limited?'a number in its arithmetic is longer than '.ExactDecimal::MAX_DIGITS.' digits':'unresolved';",
     "        return 'unresolved';", AGG),
    ('an operand past the digit limit not marked as the limit (RT-S8)', TLOGIC,
     "        if($bad!==null){if($bad['state']==='limit')$limited=true;return $bad['state']==='none'?$blank:null;}",
     "        if($bad!==null){return $bad['state']==='none'?$blank:null;}", AGG),
    ('a counter "when" not worked out settled as not counted on save (integration 1)', UV,
     "                    if ($in['state'] === 'unresolved') {\n"
     "                        $this->logUnconfigurable($i, [$field], $in['why'], $instrument, $event_id, $instance);",
     "                    if (false) {\n"
     "                        $this->logUnconfigurable($i, [$field], $in['why'], $instrument, $event_id, $instance);", COUNTER_MOD),
    ('a counter "when" not worked out dropped by the audit (integration 1)', UV,
     "            } elseif ($in['state'] === 'unresolved') {\n"
     "                // a \"when\" that could not be worked out",
     "            } elseif (false) {\n"
     "                // a \"when\" that could not be worked out", COUNTER_MOD),
    ('a numbered entry whose counter "when" is not worked out passed in silence (integration 1)', UV,
     "                    elseif ($assigned && $in['state'] === 'unresolved') $out['unconfigurable'][] = ['fields' => [$field], 'why' => $in['why']];\n",
     "", COUNTER_MOD),
    ('a branch "when" past the limit logged in the words of a syntax error (integration 6)', UV,
     "                if ($limited) { $broken[$g] = ['limit', null]; continue; }",
     "                if ($limited) { $broken[$g] = ['cannot be evaluated', null]; continue; }", MODULE),
    ('a live unique lookup past the limit answered "not a checkable field" (integration 7)', 'php/LiveLookups.php',
     "            // Staff are told the check was not done; a survey gets the one wording (UNQ-9).\n"
     "            if ($rule === null) return ['error' => $limitedBranch && $isAuthenticated && !$isSurvey ? self::LIVE_BRANCH_LIMIT : $refused];",
     "            if ($rule === null) return ['error' => $refused];", MODULE),
    ('a live existence lookup past the limit answered "not a checkable field" (integration 7)', 'php/LiveLookups.php',
     "                $event_id, $instrument, $repeat_instance, false, $live, $limitedBranch, ($isAuthenticated && !$isSurvey) ? 'form' : 'survey');\n"
     "            if ($rule === null) return ['error' => $limitedBranch && $isAuthenticated && !$isSurvey ? self::LIVE_BRANCH_LIMIT : $refused];",
     "                $event_id, $instrument, $repeat_instance, false, $live, $limitedBranch, ($isAuthenticated && !$isSurvey) ? 'form' : 'survey');\n"
     "            if ($rule === null) return ['error' => $refused];", MODULE),
    ('the scan names a unique branch past the limit as "the condition" (integration 6)', 'php/ScanRuns.php',
     "self::arithLimitWhy('when', 'a unique-rule branch \"when\" condition')",
     "'a unique-rule branch ' . self::arithLimitWhy('when')", MODULE),
    # ---- red team 2026-11-25, integration 4: the places that call the parser and the evaluator
    ('a live branch "when" not worked out read as off, so the else branch judges (integration 4)', 'php/LiveLookups.php',
     "                if ($limited) return null;\n",
     "", MODULE),
    ('a counter "when" not worked out read as not counted (integration 4)', UV,
     "            if ($limited) return ['state' => 'unresolved', 'why' => self::arithLimitWhy('when') . ' — no number given'] + $out;\n",
     "", COUNTER_MOD),
    ('a branch "when" not worked out read as off, so the else branch judges (integration 4)', UV,
     "                if ($limited) { $broken[$g] = ['limit', null]; continue; }\n",
     "", MODULE),
    ('the scan reads a unique-rule branch "when" not worked out as off (integration 4)', 'php/ScanRuns.php',
     "                if ($limited) {\n                    $refuse(self::arithLimitWhy('when', 'a unique-rule branch",
     "                if (false) {\n                    $refuse(self::arithLimitWhy('when', 'a unique-rule branch", MODULE),
    ('an extended rule bakes a decimal comma inside arithmetic as text (integration 4)', TRULES,
     "$n=Logic::deltaNumber($r['value'],$mark==='comma');",
     "$n=Logic::deltaNumber($r['value'],false);", AGG),
    ('an extended rule bakes a Missing Data Code inside arithmetic as its value (integration 4)', TRULES,
     "$node=['lit',$resolver->isMissingCode($r['value'])?'':(is_string($n)?$n:$r['value'])];",
     "$node=['lit',is_string($n)?$n:$r['value']];", AGG),
    ('an extended rule reads a value inside arithmetic cut past 70 places (integration 4)', TRULES,
     "if($inArith&&!$typed&&($loc['code']??null)===null&&is_string($r['value'])){",
     "if(false){", AGG),
    ('fold bakes an off-page checkbox option as blank (integration 4)', LOGIC,
     "        if ($op[2] !== null) return is_array($v) && isset($v[$op[2]]) && (string) $v[$op[2]] === '1' ? '1' : '0';\n        if ($v === null || is_array($v)) return '';",
     "        if ($op[2] !== null) return '';\n        if ($v === null || is_array($v)) return '';", MODULE),
    ('an event or instance value that is a Missing Data Code read as a number (integration 4)', LOGIC,
     "            if (self::isMissingCode($v, $codes)) return ['state' => 'none'];\n            return self::arithNumber($v, $op[0] === 'qref'",
     "            return self::arithNumber($v, $op[0] === 'qref'", REDTEAM),
    ('a literal divisor of 0 accepted (integration 4)', LOGIC,
     "        return $v['state'] === 'ok' && self::decCmp($v['numerator'], '0') === 0;\n    }\n\n    /** Why $n cannot be an operand",
     "        return false;\n    }\n\n    /** Why $n cannot be an operand", REDTEAM),
    ('the 32-operation cap is 33 (integration 4)', LOGIC,
     "        if (++$st['ops'] > self::MAX_ARITH_OPS) return",
     "        if (++$st['ops'] > self::MAX_ARITH_OPS + 1) return", REDTEAM),
    ('the save hook reads a branch "when" without arithmetic (integration 4)', UV,
     "                    $p = Logic::parse($b['when'], ModeRegistry::condOptions('when', ['arith' => true]));\n                    if (empty($p['ok'])) { $asts[$bi] = false; continue; }",
     "                    $p = Logic::parse($b['when'], ModeRegistry::condOptions('when', []));\n                    if (empty($p['ok'])) { $asts[$bi] = false; continue; }", MODULE),
    ('the counter\'s own field inside arithmetic in its "when" not refused (integration 4)', UV,
     "            $p = Logic::parse($frag['counterWhen'], ModeRegistry::condOptions('counterWhen', ['arith' => true]));",
     "            $p = Logic::parse($frag['counterWhen'], ModeRegistry::condOptions('counterWhen', []));", COUNTER_MOD),
    ('the fields of a choice filter "when" are not read for a returned value (integration 4)', 'php/ReturnedValues.php',
     "            foreach (ModeRegistry::refFields($rule) as $rf) $need[(string) $rf] = true;",
     "            foreach (ModeRegistry::refFields($rule, ['operand', 'fieldList', 'reason']) as $rf) $need[(string) $rf] = true;", 'tests/exists_return_php.php'),
    ('a survey condition with arithmetic that reads another page not reported (integration 4)', UV,
     "                $p = Logic::parse($w, ModeRegistry::condOptions($k, ['arith' => true]));\n                if (empty($p['ok'])) continue;\n                foreach (Logic::referencedFields($p['ast']) as $ref) $read[$ref[0]] = true;",
     "                $p = Logic::parse($w, ModeRegistry::condOptions($k, []));\n                if (empty($p['ok'])) continue;\n                foreach (Logic::referencedFields($p['ast']) as $ref) $read[$ref[0]] = true;", 'tests/required_pages_php.php'),
    ('an elapsed time refused in arithmetic as a date (integration 10)', TRULES,
     "&&isset($refs[$leaf[1]]['type'])&&!isset($refs[$leaf[1]]['elapsedFrom'])",
     "&&isset($refs[$leaf[1]]['type'])", AGG),
    ('a live lookup cannot parse a branch "when" with arithmetic (integration 4)', 'php/LiveLookups.php',
     "                $p = Logic::parse($b['when'], ModeRegistry::condOptions('when', ['arith' => true]));\n                if (empty($p['ok'])) return null;",
     "                $p = Logic::parse($b['when'], ModeRegistry::condOptions('when', []));\n                if (empty($p['ok'])) return null;", MODULE),
    ('the page reads a decimal-comma field in arithmetic without its comma (integration 4)', ENGINE,
     '  readLogic.arithComma = function(f){ return QRID_NUMBER_MARKS[f] === "comma"; };',
     '  readLogic.arithComma = function(f){ return false; };', DOM),
    ('the page accepts a literal divisor of 0 (integration 4)', ENGINE,
     '  return v.state === "ok" && QRID_whenDecCmp(v.numerator, "0") === 0;\n}\nfunction QRID_whenTrimWs',
     '  return false;\n}\nfunction QRID_whenTrimWs', TWIN),
    # ---- the machine-integer paths (red team 2026-11-25, finding 3) ----
    ('a small value of 19 or 20 digits read as a saturated integer', DECIMAL,
     "        if($int+$frac===0||$int+$frac>18)return false;",
     "        if($int+$frac===0)return false;", RATIONAL),
    ('text after the decimals of a small value ignored', DECIMAL,
     "            if($j+1+$frac!==$n)return false;\n",
     "", RATIONAL),
    ('a letter after the digits of a small value ignored', DECIMAL,
     "            if($v[$j]!=='.')return false;\n",
     "", RATIONAL),
    ('a product past 18 nines written from a float', DECIMAL,
     "            if($p<=self::SMALL_MAX&&$p>=-self::SMALL_MAX)return self::smallText($p,$x[1]+$y[1]);",
     "            return self::smallText($p,$x[1]+$y[1]);", RATIONAL),
    ('a sum past 18 nines written from a float', DECIMAL,
     "            if($m>self::SMALL_MAX||$m<-self::SMALL_MAX)return null;\n",
     "", RATIONAL),
    ('a sum made a float by a zero scaled past 10^18 kept', DECIMAL,
     "        return !is_int($m)||$m>self::SMALL_MAX",
     "        return $m>self::SMALL_MAX", RATIONAL),
    ('four 16-character parts of a "+" counted as free', DECIMAL,
     "        foreach($parts as $p)if(strlen((string)$p)>15)return false;",
     "        foreach($parts as $p)if(strlen((string)$p)>16)return false;", RATIONAL),
    ('any text taken as a canonical whole number', DECIMAL,
     "if(PHP_INT_SIZE>=8&&is_string($value)&&$value===(string)(int)$value)return",
     "if(PHP_INT_SIZE>=8&&is_string($value))return", RATIONAL),
    # tinyOf's TINY_MAX has no mutation: with SMALL_MAX on every product and sum and TINY_SCALE on
    # every scale, no condition reaches a float or an unpaid step without it. It keeps each part
    # within 15 characters directly, which is what makes the steps free.
    ('a short decimal with a zero after its last digit taken as canonical', DECIMAL,
     "preg_match('/^-?(?:0|[1-9][0-9]*)\\.[0-9]*[1-9]$/D',$value))",
     "preg_match('/^-?(?:0|[1-9][0-9]*)\\.[0-9]*[0-9]$/D',$value))", RATIONAL),
    ('a short decimal with a zero before its units taken as canonical', DECIMAL,
     "preg_match('/^-?(?:0|[1-9][0-9]*)\\.[0-9]*[1-9]$/D',$value))",
     "preg_match('/^-?(?:[0-9]+)\\.[0-9]*[1-9]$/D',$value))", RATIONAL),
    ('a short decimal with a "+" or none before the point taken as canonical', DECIMAL,
     "preg_match('/^-?(?:0|[1-9][0-9]*)\\.[0-9]*[1-9]$/D',$value))",
     "preg_match('/^[+-]?(?:0|[1-9][0-9]*)?\\.[0-9]*[1-9]$/D',$value))", RATIONAL),
    ('a canonical decimal of any length taken as it is', DECIMAL,
     "if(is_string($value)&&strlen($value)<=20&&preg_match(",
     "if(is_string($value)&&preg_match(", RATIONAL),
    ('a tiny step past TINY_SCALE kept, so its payment is skipped', DECIMAL,
     "        return $ns>self::TINY_SCALE||$ds>self::TINY_SCALE?null:[$n,$ns,$d,$ds];",
     "        return [$n,$ns,$d,$ds];", REDTEAM),
    ("a tiny division keeps the divisor's sign in the denominator", DECIMAL,
     "            return self::tinyOf($y[0]<0?-$n:$n,$x[1]+$y[3],$x[2]*($y[0]<0?-$y[0]:$y[0]),$x[3]+$y[1]);",
     "            return self::tinyOf($n,$x[1]+$y[3],$x[2]*$y[0],$x[3]+$y[1]);", REDTEAM),
    ('a tiny division by zero answered', DECIMAL,
     "            if($y[0]===0)return 'none';",
     "            if(false)return 'none';", ARITH),
    ('a tiny cross product past SMALL_MAX compared as a float', DECIMAL,
     "        if($a>self::SMALL_MAX||$a<-self::SMALL_MAX||$b>self::SMALL_MAX||$b<-self::SMALL_MAX)return null;\n        $as=",
     "        $as=", REDTEAM),
    # A tiny sum's cross products need no SMALL_MAX check: an int sum is exact and tinyOf() keeps it
    # only within TINY_MAX, so dropping is_int() is the one way to let a float through.
    ('a tiny sum of cross products past the integer range kept as a float', DECIMAL,
     "            return is_int($m)?self::tinyOf($m,$as,$d,$ds):null;",
     "            return self::tinyOf($m,$as,$d,$ds);", REDTEAM),
    ('the tiny pass reads a blank item as a number', LOGIC,
     "        if ($x === 'none' || $y === 'none') return null;\n",
     "", ARITH),
    ('the tiny pass answers a division by zero before every item is read', LOGIC,
     "        return $r === null || $r === 'none' ? false : $r;",
     "        return $r === null ? false : $r;", REDTEAM),
    ('the tiny pass reads a Missing Data Code as a number', LOGIC,
     "                if ($v === null || is_array($v) || ($codes && self::isMissingCode($v, $codes))) return 'none';",
     "                if ($v === null || is_array($v)) return 'none';", REDTEAM),
    ('the value memo keeps a text without its comma flag', LOGIC,
     "        $key = ($decimalComma ? ',' : '.') . $s;",
     "        $key = $s;", REDTEAM),
    ('the value memo keeps a long text', LOGIC,
     "        if (strlen($s) <= self::NUMBER_MEMO_TEXT) {",
     "        if (true) {", REDTEAM),
    ('the value memo grows without a bound', LOGIC,
     "            if (count(self::$tinyMemo) >= self::NUMBER_MEMO_SIZE) self::$tinyMemo = [];\n",
     "", REDTEAM),
    # ---- fold (red team 2026-11-25, S6) ----
    ("fold works a comparison's arithmetic out once per fold", LOGIC,
     "                    if (!array_key_exists($key, $arithMemo)) $arithMemo[$key] =",
     "                    if (true) $arithMemo[$key] =", REDTEAM),
    ('fold does not pay for the arithmetic it settles', LOGIC,
     "$arithMemo[$key] = self::arithCompare($ast, $values, $numbers, $codes, $charge);",
     "$arithMemo[$key] = self::arithCompare($ast, $values, $numbers, $codes, null);", REDTEAM),
    ('the page build folds with no budget', UV,
     "        $charge = $pid !== null ? $this->evaluationCharge($pid) : null;",
     "        $charge = null;", MODULE),
    # ---- a checkbox marked with a Missing Data Code (red team 2026-11-25, E8) ----
    ('a checkbox marked with a code read option by option', LOGIC,
     "            if (self::checkboxCoded($v, $codes)) return ['state' => 'none'];\n",
     "", ARITH),
    ('a checkbox option named like a code read as a code without the project\'s codes', LOGIC,
     "        if (!is_array($v) || !$codes) return false;\n        foreach ($codes as $code => $_) {\n            if (isset($v[$code]) && (string) $v[$code] === '1') return true;",
     "        if (!is_array($v)) return false;\n        foreach ($v as $code => $_) {\n            if (!is_numeric($code) && (string) $v[$code] === '1') return true;", ARITH),
    ('fold bakes an off-page checkbox marked with a code as its boxes', LOGIC,
     "            if ($op[2] === null ? self::isMissingCode($values[$op[1]], $codes) : self::checkboxCoded($values[$op[1]], $codes)) return true;",
     "            if ($op[2] === null && self::isMissingCode($values[$op[1]], $codes)) return true;", REDTEAM),
    ('the page reads a checkbox marked with a code option by option', ENGINE,
     '    if(QRID_checkboxCoded(f, resolve)) return { state: "none" };\n',
     '', TWIN),
    ('the page form gives its reader no codes for a checkbox', ENGINE,
     '  readLogic.codes = Object.keys(QRID_MISSING_CODES);\n',
     '', DOM),
]


def run(suite, cwd):
    cmd = [NODE, suite] if suite.endswith('.cjs') else [PHP, suite]
    return subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace')


def main():
    survived = []
    with tempfile.TemporaryDirectory(prefix='uv-arith-mutations-') as directory:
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
        sys.exit(f'arith_mutations: {len(survived)} of {len(MUTATIONS)} mutations survived')
    print(f'arith_mutations: {len(MUTATIONS)} mutations, every one killed')


if __name__ == '__main__':
    main()
