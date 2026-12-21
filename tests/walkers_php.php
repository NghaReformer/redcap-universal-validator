<?php
/**
 * walkers_php.php — every PHP function that looks at the kind of a condition
 * node, and what each does with a kind it was not taught (review A1 of
 * reports/arithmetic-for-against-2026-11-24.md).
 *
 * A function that walks a condition and skips a node it does not know fails
 * open: the scan's read set loses the fields inside it, and Logic::fold
 * leaves an off-page value out of the comparison it folds. Two checks stop
 * that from coming back with a new node kind:
 *
 *  1. Inventory. The source of UniversalValidator.php, php/ and php/Scan/ is
 *     read for code that tests a node's kind (['cmp'], case 'not', ...). Each
 *     function with such code must be listed in WALKERS below with what it is.
 *     A new function that tests kinds fails here until it is listed, and a
 *     listed one that no longer does fails as stale.
 *  2. Probes. Every walker of a whole condition is given a tree that holds a
 *     node of each kind in Logic::NODE_KINDS, each around a field of its own,
 *     and must reach every one of those fields; and a tree with a kind that is
 *     not in the map, which it must refuse (a DomainException) rather than
 *     read as nothing. A kind added to Logic::NODE_KINDS without a sample in
 *     sampleOperand()/sampleCond() fails here, so a new kind is probed
 *     against every walker the day it is added.
 *
 * The JavaScript twin is tests/walkers_js.cjs.
 *
 * Run:  php tests/walkers_php.php
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }
    class AbstractExternalModule {}
}

namespace {
    require_once __DIR__ . '/../UniversalValidator.php';

    use INSPIRE\UniversalValidator\Logic;
    use INSPIRE\UniversalValidator\TemporalLogic;
    use INSPIRE\UniversalValidator\TemporalRules;

    $n = 0;
    $fail = 0;
    function check($label, $cond)
    {
        global $n, $fail;
        $n++;
        if (!$cond) {
            $fail++;
            fwrite(STDERR, "FAIL: $label\n");
        }
    }

    // What each function that tests node kinds is:
    //  tree      walks a whole condition through Logic::children / leaves / mapOperands, or a switch whose
    //            default throws; probed below
    //  visitor   Logic::children and the functions built on it
    //  shape     answers for one shape of condition only, and for any other kind the answer that claims
    //            nothing (no required value, not settled, not an operand)
    //  refs      reads the references Logic::qualifiedRefs or ModeRegistry::operandRef returned
    //  parser    the parser
    //  compiled  reads the tree TemporalRules::compile builds; a kind it does not know is an unknown (null)
    //  operand   reads one operand of an operand key (windowFrom, deltaVs, a growth input), not a condition
    //  unrelated a node of something else (the check-character pattern automaton)
    const WALKERS = [
        'Logic::children' => 'visitor',
        'Logic::isLeafOperand' => 'visitor',
        'Logic::mapOperands' => 'visitor',
        'Logic::leaves' => 'visitor',
        'Logic::canonicalNode' => 'tree',
        'Logic::requiredValues' => 'shape',
        'Logic::evaluate' => 'tree',
        'Logic::fold' => 'tree',
        'Logic::comparisonOps' => 'tree',
        'Logic::codeCompared' => 'tree',
        'Logic::checkRefs' => 'refs',
        'Logic::refKey' => 'refs',
        'Logic::qualifiedRefs' => 'tree',
        'Logic::collectRefs' => 'tree',
        'Logic::parseCmp' => 'parser',
        'Logic::parseOperand' => 'parser',
        'Logic::parseArithPrimary' => 'parser',
        'Logic::parseUnary' => 'parser',
        'Logic::endsOperand' => 'parser',
        'Logic::literalOnly' => 'parser',
        'Logic::arithOperandProblem' => 'parser',
        'Logic::arithComparisonProblem' => 'parser',
        'Logic::operandValue' => 'tree',
        'Logic::arithValue' => 'tree',
        'Logic::arithTiny' => 'tree',
        'Logic::arithLeaf' => 'tree',
        'Logic::arithCodeCompared' => 'tree',
        'ModeRegistry::operandRef' => 'shape',
        'TemporalLogic::evaluate' => 'compiled',
        'TemporalLogic::value' => 'compiled',
        'TemporalLogic::rationalOf' => 'compiled',
        'TemporalRules::extended' => 'refs',
        'TemporalRules::conditionFields' => 'refs',
        'TemporalRules::crossFields' => 'refs',
        'TemporalRules::validate' => 'tree',
        'TemporalRules::crossReads' => 'refs',
        'TemporalRules::eventIds' => 'refs',
        'TemporalRules::validateProject' => 'refs',
        'TemporalRules::readsLive' => 'compiled',
        'TemporalRules::compile' => 'compiled',
        'UniversalValidator::settledFalse' => 'shape',
        'UniversalValidator::growthPageNeed' => 'operand',
        'UniversalValidator::anyOperandWithheld' => 'operand',
        'UniversalValidator::lockReadsCalc' => 'operand',
        'UniversalValidator::pageDelta' => 'operand',
        'UniversalValidator::conditionKindProblem' => 'tree',
        'UniversalValidator::arithKindProblem' => 'tree',
        'UniversalValidator::operandKind' => 'operand',
        'UniversalValidator::conditionCodeWarnings' => 'tree',
        'UniversalValidator::deltaFieldHook' => 'operand',
        'UniversalValidator::deltaDictionaryHook' => 'operand',
        'UniversalValidator::deltaReferenceLayout' => 'operand',
        'UniversalValidator::deltaDeadReference' => 'operand',
        'UniversalValidator::deltaSuggestion' => 'operand',
        'UniversalValidator::deltaCandidate' => 'operand',
        'UniversalValidator::annotateWindowDictionary' => 'operand',
        'AddressResolver::resolve' => 'refs',
        'AnnotationRules::deltaNamesPrevious' => 'operand',
        'CheckCharacter::ovBuild' => 'unrelated',
    ];

    // ---- 1. inventory ----------------------------------------------------------
    $kinds = array_merge(array_keys(Logic::NODE_KINDS),
        ['temporal', 'unknown', 'value', 'guard', 'date', 'elapsed', 'set', 'aggregate', 'withheld']);
    $alt = implode('|', array_map(function ($k) { return preg_quote($k, '/'); }, $kinds));
    // a kind held in a local ($kind === 'arith'); "and", "or" and "not" are left out, as the
    // lexer tests its words the same way
    $nodeAlt = implode('|', array_map(function ($k) { return preg_quote($k, '/'); },
        array_diff(array_keys(Logic::NODE_KINDS), ['and', 'or', 'not'])));
    $kindTest = '/\[0\]\s*(?:===|!==|==|!=)\s*[\'"](?:' . $alt . ')[\'"]|case\s+[\'"](?:' . $alt . ')[\'"]'
        . '|in_array\(\$\w+(?:\[\d\])*\[0\]|\(\$\w+\[0\]\s*\?\?\s*null\)\s*===\s*[\'"]'
        . '|NODE_KINDS\['
        // the same test written the other way round, or a kind first copied into a local (RT-P9)
        . '|[\'"](?:' . $alt . ')[\'"]\s*(?:===|!==|==|!=)\s*\$\w+(?:\[\w+\])*\[0\]'
        . '|\$\w+\s*(?:===|!==)\s*[\'"](?:' . $nodeAlt . ')[\'"]/';
    $root = dirname(__DIR__);
    $files = array_merge([$root . '/UniversalValidator.php'], glob($root . '/php/*.php'), glob($root . '/php/Scan/*.php'));
    $found = [];
    foreach ($files as $file) {
        $class = basename($file, '.php');
        $fn = '(file)';
        foreach (preg_split('/\r?\n/', file_get_contents($file)) as $i => $line) {
            if (preg_match('/^\s*(?:final\s+|abstract\s+)?(?:class|trait)\s+([A-Za-z_]\w*)/', $line, $m)) $class = $m[1];
            if (preg_match('/function\s+&?\s*([A-Za-z_]\w*)\s*\(/', $line, $m)) $fn = $m[1];
            if (preg_match($kindTest, $line)) $found[$class . '::' . $fn][] = $i + 1;
        }
    }
    foreach ($found as $name => $lines) {
        check('inventory: ' . $name . ' (lines ' . implode(', ', $lines) . ') tests the kind of a condition node; '
            . 'list it in WALKERS with what it does with a kind it does not know', isset(WALKERS[$name]));
    }
    foreach (WALKERS as $name => $what) {
        check('inventory: ' . $name . ' is listed in WALKERS but no longer tests node kinds', isset($found[$name]));
    }

    // Every place a condition text is parsed, by function and by what it parses. A walker is only as
    // good as the tree it is given: ModeRegistry::refFields parsed with no options, so a condition
    // the rule build accepted with an option would give the scan's read set nothing (review A1).
    //  cond     a rule's condition key (when, assert, counterWhen, ModeRegistry::condKeys)
    //  where    @UVEXISTS "where": no event or instance references, arithmetic through
    //           AnnotationRules::whereOptions (red team 2026-11-25, integration 9)
    //  operand  one reference of an operand key, or a binding's elapsedFrom
    //  branch   REDCap's own branching logic
    //  key      the text of a condition as a key (Logic::canonicalKey)
    const PARSE_SITES = [
        'UniversalValidator::auditPhase' => 'cond',
        'UniversalValidator::ruleFindings' => 'cond',
        'UniversalValidator::existsSpec' => 'where',
        'UniversalValidator::redcapLogic' => 'branch',   // branching logic and the @IF conditions around @HIDDEN
        'UniversalValidator::findingsConstraint' => 'cond',
        'UniversalValidator::annotateCounterDictionary' => 'cond',
        'UniversalValidator::counterInputs' => 'cond',
        'UniversalValidator::annotateConfirmField' => 'cond',
        'UniversalValidator::foldRuleConditions' => 'cond',
        'UniversalValidator::conditionCodeWarnings' => 'cond',
        'UniversalValidator::settingRowToRule' => 'cond',
        'UniversalValidator::getAnnotationRules' => 'cond',
        'UniversalValidator::existsWhereProblem' => 'where',
        'UniversalValidator::surveyCrossPageRules' => 'cond',
        'AnnotationRules::deltaBranchAsWritten' => 'cond',
        'AnnotationRules::checkFragment' => 'cond',
        'AnnotationRules::checkConstraint' => 'cond',
        'AnnotationRules::checkCommon' => 'cond',
        'AnnotationRules::checkExists' => 'cond',
        'AnnotationRules::existsWhereFieldsOf' => 'where',
        'AnnotationRules::existsWhereErrors' => 'where',
        'AnnotationRules::checkCounter' => 'cond',
        'AnnotationRules::condError' => 'cond',
        'Branching::whenExclusive' => 'cond',
        'LiveLookups::activeRuleFor' => 'cond',
        'Logic::canonicalKey' => 'key',
        'ModeRegistry::operandRef' => 'operand',
        'ModeRegistry::refFields' => 'cond',
        'ScanRuns::collectUniqueCandidates' => 'cond',
        'TemporalRules::extended' => 'cond',
        'TemporalRules::conditionFields' => 'cond',
        'TemporalRules::crossFields' => 'cond',
        'TemporalRules::validate' => 'cond',
        'TemporalRules::crossReads' => 'cond',
        'TemporalRules::eventIds' => 'cond',
        'TemporalRules::validateProject' => 'cond',
        'TemporalRules::compile' => 'cond',
    ];
    $sites = [];
    $siteText = [];
    foreach ($files as $file) {
        $class = basename($file, '.php');
        $fn = '(file)';
        foreach (preg_split('/\r?\n/', file_get_contents($file)) as $i => $line) {
            if (preg_match('/^\s*(?:final\s+|abstract\s+)?(?:class|trait)\s+([A-Za-z_]\w*)/', $line, $m)) $class = $m[1];
            if (preg_match('/function\s+&?\s*([A-Za-z_]\w*)\s*\(/', $line, $m)) $fn = $m[1];
            if (preg_match('/\bLogic::parse\(/', $line) || ($class === 'Logic' && preg_match('/\bself::parse\(/', $line))) {
                $sites[$class . '::' . $fn][] = $i + 1;
                $siteText[$class . '::' . $fn][$i + 1] = $line;
            }
        }
    }
    foreach ($sites as $name => $lines) {
        check('parse sites: ' . $name . ' (lines ' . implode(', ', $lines) . ') parses a condition; list it in PARSE_SITES with what it parses',
            isset(PARSE_SITES[$name]));
    }
    foreach (PARSE_SITES as $name => $what) {
        check('parse sites: ' . $name . ' is listed in PARSE_SITES but parses no condition', isset($sites[$name]));
    }
    // Arithmetic is a parse option of the condition keys (modes.json "arith",
    // ModeRegistry::condOptions). A condition parse that does not ask for it
    // drops a rule with arithmetic, and its fields, without a word: the A1
    // shape. Every 'cond' parse goes through condOptions and every "where"
    // parse through AnnotationRules::whereOptions; REDCap branching logic and
    // operands never take arithmetic. A binding's elapsedFrom, read as
    // "<ref>=''" inside a 'cond' function, is an operand.
    foreach ($siteText as $name => $lines) {
        foreach ($lines as $ln => $text) {
            $what = PARSE_SITES[$name] ?? null;
            if ($what === 'cond' && strpos($text, '."=\'\'"') !== false) $what = 'operand';
            if ($what === 'cond') {
                check('parse sites: ' . $name . ' line ' . $ln . ' parses a condition key without ModeRegistry::condOptions', strpos($text, 'condOptions(') !== false);
            } elseif ($what === 'where') {
                check('parse sites: ' . $name . ' line ' . $ln . ' parses a "where" without AnnotationRules::whereOptions', strpos($text, 'whereOptions(') !== false);
            } elseif ($what === 'key') {
                check('parse sites: ' . $name . ' line ' . $ln . ' keys a condition without arithmetic, a superset of the dialect', strpos($text, "'arith' => true") !== false);
            } elseif ($what !== null) {
                check('parse sites: ' . $name . ' line ' . $ln . ' (' . $what . ') must not take arithmetic', stripos($text, 'arith') === false);
            }
        }
    }

    // ---- 2. probes -------------------------------------------------------------
    /** An operand of kind $kind around the field $f (none for a literal). */
    function sampleOperand($kind, $f)
    {
        switch ($kind) {
            case 'ref': return ['ref', $f, null];
            case 'lit': return ['lit', '1'];
            case 'qref': return ['qref', $f, null, 'ev_one', null];
            case 'binding': return ['binding', $f];
            case 'arith': return ['arith', '+', [['ref', $f, null], ['arith', 'neg', [['lit', '-2']]]]];
        }
        return null;
    }
    function cmpOf($f) { return ['cmp', '=', ['ref', $f, null], ['lit', '1']]; }
    /** A condition of kind $kind around the field $f. */
    function sampleCond($kind, $f)
    {
        switch ($kind) {
            case 'or': return ['or', [cmpOf($f), cmpOf('pad_or')]];
            case 'and': return ['and', [cmpOf($f), cmpOf('pad_and')]];
            case 'not': return ['not', cmpOf($f)];
            case 'cmp': return cmpOf($f);
            case 'const': return ['and', [['const', true], cmpOf($f)]];
        }
        return null;
    }
    $condKinds = [];
    $operandKinds = [];
    foreach (Logic::NODE_KINDS as $kind => $layout) {
        if (in_array($layout, ['list', 'one', 'pair', 'const'], true)) {
            check('probe: a sample condition of kind "' . $kind . '" (teach sampleCond the new kind)', sampleCond($kind, 'x') !== null);
            $condKinds[] = $kind;
        } else {
            check('probe: a sample operand of kind "' . $kind . '" (teach sampleOperand the new kind)',
                sampleOperand($kind, 'x') !== null);
            $operandKinds[] = $kind;
        }
    }
    /**
     * One condition that holds every kind: each condition kind around a field
     * "c_<kind>", and a comparison per operand kind whose operand is that kind
     * around "o_<kind>". $skip leaves operand kinds out (fold refuses qref and
     * binding before it walks).
     */
    function allKinds(array $condKinds, array $operandKinds, array $skip = [])
    {
        $parts = [];
        foreach ($condKinds as $k) $parts[] = sampleCond($k, 'c_' . $k);
        foreach ($operandKinds as $k) {
            if (in_array($k, $skip, true)) continue;
            $parts[] = ['cmp', '<', sampleOperand($k, 'o_' . $k), ['lit', '5']];
        }
        return ['and', $parts];
    }
    /** The fields every walker that reads plain [field]s must reach in allKinds(). */
    function plainFields(array $condKinds, array $operandKinds, array $skip = [])
    {
        $out = [];
        foreach ($condKinds as $k) $out[] = 'c_' . $k;
        foreach ($operandKinds as $k) {
            if (in_array($k, $skip, true)) continue;
            $leaves = Logic::leaves(sampleOperand($k, 'o_' . $k));
            foreach ($leaves as $l) if ($l[0] === 'ref') $out[] = $l[1];
        }
        return $out;
    }
    $UNKNOWN_OPERAND = ['cmp', '=', ['zz-probe', 'x', null], ['lit', '1']];
    $UNKNOWN_COND = ['and', [cmpOf('a'), ['zz-probe', [cmpOf('x')]]]];
    function refuses(callable $fn)
    {
        try { $fn(); } catch (\DomainException $e) { return true; }
        return false;
    }

    $all = allKinds($condKinds, $operandKinds);
    $plain = plainFields($condKinds, $operandKinds);
    $seen = array_map(function ($r) { return $r[0]; }, Logic::referencedFields($all));
    check('probe referencedFields (collectRefs): every [field] of every kind', !array_diff($plain, $seen));
    check('probe referencedFields: a kind it does not know is refused (operand)', refuses(function () use ($UNKNOWN_OPERAND) { Logic::referencedFields($UNKNOWN_OPERAND); }));
    check('probe referencedFields: a kind it does not know is refused (condition)', refuses(function () use ($UNKNOWN_COND) { Logic::referencedFields($UNKNOWN_COND); }));

    $q = Logic::qualifiedRefs($all);
    $qWant = [];
    foreach ($operandKinds as $k) foreach (Logic::leaves(sampleOperand($k, 'o_' . $k)) as $l) {
        if ($l[0] === 'qref' || $l[0] === 'binding') $qWant[] = Logic::refKey($l);
    }
    check('probe qualifiedRefs: every event, instance and binding reference of every kind',
        !array_diff($qWant, array_map([Logic::class, 'refKey'], $q)) && count($qWant) >= 2);
    check('probe qualifiedRefs: a kind it does not know is refused', refuses(function () use ($UNKNOWN_OPERAND) { Logic::qualifiedRefs($UNKNOWN_OPERAND); })
        && refuses(function () use ($UNKNOWN_COND) { Logic::qualifiedRefs($UNKNOWN_COND); }));

    $ops = Logic::comparisonOps(['or', [['not', ['cmp', '<>', ['ref', 'a', null], ['lit', '']]], ['and', [['const', true], ['cmp', '>=', ['ref', 'b', null], ['lit', '1']]]]]]);
    check('probe comparisonOps: the operator under every condition kind', isset($ops['<>'], $ops['>=']));
    check('probe comparisonOps: a kind it does not know is refused', refuses(function () use ($UNKNOWN_COND) { Logic::comparisonOps($UNKNOWN_COND); }));

    $types = [];
    foreach (array_merge($plain, ['pad_or', 'pad_and']) as $f) $types[$f] = 'text';
    $errs = Logic::checkRefs($all, ['pad_or' => 'text', 'pad_and' => 'text'], []);
    foreach (array_merge($plain, array_map(function ($k) { return 'o_' . $k; }, array_intersect($operandKinds, ['qref']))) as $f) {
        check('probe checkRefs: an unknown field inside every kind is named (' . $f . ')',
            (bool) array_filter($errs, function ($e) use ($f) { return strpos($e, '"[' . $f . ']"') !== false; }));
    }

    // evaluate: every kind reads, and its verdict depends on the field inside each kind
    $values = ['pad_or' => '0', 'pad_and' => '1'];
    foreach (Logic::leaves($all) as $l) {
        if ($l[0] === 'ref') $values[$l[1]] = '1';
        if ($l[0] === 'qref' || $l[0] === 'binding') $values[Logic::refKey($l)] = '1';
    }
    $values['c_not'] = '0';   // not([c_not]='1') holds while it is not 1
    $values['pad_or'] = '0';  // so the "or" holds by [c_or] alone
    // every part holds: each [c_*] is 1 (c_not is not), each operand kind is 1 < 5
    check('probe evaluate: a condition of every kind evaluates', Logic::evaluate($all, $values) === true);
    foreach ($plain as $f) {
        $v = $values;
        $v[$f] = $f === 'c_not' ? '1' : '9';
        check('probe evaluate: the verdict reads [' . $f . ']', Logic::evaluate($all, $v) === false);
    }
    check('probe evaluate: a kind it does not know is refused, never false', refuses(function () use ($UNKNOWN_OPERAND) { Logic::evaluate($UNKNOWN_OPERAND, []); })
        && refuses(function () use ($UNKNOWN_COND) { Logic::evaluate($UNKNOWN_COND, ['a' => '1']); }));
    $opVal = new \ReflectionMethod(Logic::class, 'operandValue');
    $opVal->setAccessible(true);
    check('probe operandValue: a kind it does not know is refused, never read as a field', refuses(function () use ($opVal) { $opVal->invoke(null, ['zz-probe', 'a'], ['a' => 'x']); }));

    // fold: no off-page value of a field inside any kind reaches the page
    $noQ = array_values(array_filter($operandKinds, function ($k) { return !in_array($k, ['qref', 'binding'], true); }));
    $allPlain = allKinds($condKinds, $operandKinds, ['qref', 'binding']);
    $secret = [];
    foreach (plainFields($condKinds, $operandKinds, ['qref', 'binding']) as $f) $secret[$f] = 'SECRET' . $f;
    $secret['pad_or'] = 'SECRETpad';
    $secret['pad_and'] = 'SECRETpad';
    foreach ([[], ['c_cmp' => true], ['o_ref' => true], ['o_arith' => true]] as $live) {
        $fr = false; $bl = []; $sn = [];
        $out = json_encode(Logic::fold($allPlain, $secret, $live, [], $fr, [], $bl, $sn));
        check('probe fold: no off-page value inside any kind reaches the page (live ' . json_encode(array_keys($live)) . ')',
            strpos($out, 'SECRET') === false);
        $fr = false; $bl = []; $sn = [];
        $folded = Logic::fold($allPlain, $secret, $live, [], $fr, [], $bl, $sn);
        $offPage = array_diff(array_keys($secret), array_keys($live));
        $seenOff = array_diff(array_map(function ($r) { return $r[0]; }, Logic::referencedFields($folded)), array_keys($live));
        check('probe fold: every off-page field inside any kind is folded away (live ' . json_encode(array_keys($live)) . ')', !$seenOff && $offPage);
    }
    check('probe fold: a kind it does not know is refused, never sent on', refuses(function () use ($UNKNOWN_COND) { $fr = false; $bl = []; $sn = []; Logic::fold($UNKNOWN_COND, [], [], [], $fr, [], $bl, $sn); })
        && refuses(function () use ($UNKNOWN_OPERAND) { $fr = false; $bl = []; $sn = []; Logic::fold($UNKNOWN_OPERAND, [], [], [], $fr, [], $bl, $sn); }));

    // a coded [field] in any operand kind gives the comparison no answer: codeCompared for a
    // plain comparison, arithCompare for one with arithmetic
    $cc = new \ReflectionMethod(Logic::class, 'codeCompared');
    $cc->setAccessible(true);
    foreach ($noQ as $k) {
        $op = sampleOperand($k, 'coded');
        if (!array_filter(Logic::leaves($op), function ($l) { return $l[0] === 'ref'; })) continue;
        if (Logic::isLeafOperand($op)) {
            check('probe codeCompared: a Missing Data Code in a "' . $k . '" operand is seen',
                $cc->invoke(null, ['cmp', '>', $op, ['lit', '5']], ['coded' => 'UNK'], ['UNK' => true]) === true);
        }
        check('probe evaluate: a Missing Data Code in a "' . $k . '" operand has no answer, in both roles',
            Logic::evaluate(['cmp', '>', $op, ['lit', '5']], ['coded' => 'UNK'], Logic::BLANK_PASSES, false, [], ['UNK' => true]) === true
            && Logic::evaluate(['cmp', '>', $op, ['lit', '5']], ['coded' => 'UNK'], Logic::BLANK_INERT, false, [], ['UNK' => true]) === false);
    }

    // canonicalKey's walk: two spellings of one condition share a key; a kind it does not know is refused
    $cn = new \ReflectionMethod(Logic::class, 'canonicalNode');
    $cn->setAccessible(true);
    check('probe canonicalNode: walks every kind', is_array($cn->invoke(null, $all, true)));
    check('probe canonicalNode: a kind it does not know is refused', refuses(function () use ($cn, $UNKNOWN_COND) { $cn->invoke(null, $UNKNOWN_COND, false); })
        && refuses(function () use ($cn, $UNKNOWN_OPERAND) { $cn->invoke(null, $UNKNOWN_OPERAND, false); }));

    // mapOperands (TemporalRules::compile's walk): every operand of every kind is mapped
    $mapped = [];
    Logic::mapOperands($all, function ($op) use (&$mapped) { $mapped[] = $op; return $op; });
    check('probe mapOperands: every operand of every kind', count($mapped) === count(Logic::leaves($all)));
    // children() is the visitor every new walk starts from; leaves() reads an operation's operands in place
    $opnds = [['ref', 'a', null], ['arith', 'neg', [['lit', '1']]]];
    check('visitor children: the operands of an operation are its children', Logic::children(['arith', '+', $opnds]) === $opnds);
    check('probe mapOperands: a kind it does not know is refused', refuses(function () use ($UNKNOWN_COND) { Logic::mapOperands($UNKNOWN_COND, function ($o) { return $o; }); })
        && refuses(function () use ($UNKNOWN_OPERAND) { Logic::mapOperands($UNKNOWN_OPERAND, function ($o) { return $o; }); }));

    // conditionKindProblem: a date field compared wrongly inside every kind is reported
    $ckp = new \ReflectionMethod(\INSPIRE\UniversalValidator\UniversalValidator::class, 'conditionKindProblem');
    $ckp->setAccessible(true);
    $dd = [];
    foreach (array_merge(plainFields($condKinds, $operandKinds), ['pad_or', 'pad_and', 'dob']) as $f) {
        $dd[$f] = ['field_type' => 'text', 'text_validation_type_or_show_slider_number' => '', 'form_name' => 'visit'];
    }
    $dd['dob']['text_validation_type_or_show_slider_number'] = 'date_dmy';
    foreach ($condKinds as $k) {
        $tree = ['and', [sampleCond($k, 'c_' . $k)]];
        $tree = json_decode(str_replace('"c_' . $k . '",null],["lit","1"]', '"dob",null],["lit","01-01-2000"]', json_encode($tree)), true);
        $why = $ckp->invoke(null, $tree, $dd, 'assert', false, []);
        check('probe conditionKindProblem: a date compared the wrong way under "' . $k . '" is reported', $why !== null);
    }
    foreach ($noQ as $k) {
        $op = sampleOperand($k, 'dob');
        if (!array_filter(Logic::leaves($op), function ($l) { return $l[0] === 'ref'; })) continue;
        $why = $ckp->invoke(null, ['cmp', '>=', $op, ['lit', '01-01-2000']], $dd, 'assert', false, []);
        check('probe conditionKindProblem: a date field inside a "' . $k . '" operand is checked', $why !== null);
    }
    check('probe conditionKindProblem: a kind it does not know is refused', refuses(function () use ($ckp, $UNKNOWN_COND, $dd) { $ckp->invoke(null, $UNKNOWN_COND, $dd, 'assert', false, []); })
        && refuses(function () use ($ckp, $UNKNOWN_OPERAND, $dd) { $ckp->invoke(null, $UNKNOWN_OPERAND, $dd, 'assert', false, []); }));

    // TemporalRules::validate walks every condition kind to find two collections in one comparison
    $twoSets = "{s1}={s2}";
    $sets = ['s1' => ['field' => 'a', 'aggregate' => 'any'], 's2' => ['field' => 'b', 'aggregate' => 'all']];
    foreach (["$twoSets", "not $twoSets", "[x]='1' and $twoSets", "[x]='1' or (not ($twoSets))"] as $text) {
        $errs = TemporalRules::validate(['assert' => $text, 'references' => $sets]);
        check('probe TemporalRules::validate: two collections in one comparison are found in ' . $text,
            in_array('A comparison accepts only one collection operand.', $errs, true));
    }
    // ... and a set of entries inside arithmetic, which needs one value
    foreach (["{s1}+1>2", "not (1+{s2}*2>2)", "[x]='1' or abs({s1})>2"] as $text) {
        $errs = TemporalRules::validate(['assert' => $text, 'references' => $sets]);
        check('probe TemporalRules::validate: a set of entries inside arithmetic is refused in ' . $text,
            (bool) array_filter($errs, function ($e) { return strpos($e, 'arithmetic') !== false; }));
    }
    // TemporalRules::fields, through conditionFields, reads every field of a condition
    $f = TemporalRules::fields(['fields' => ['h'], 'assert' => "not ([a]='1' or [ev][b]='2') and [c][2]='3'"]);
    check('probe TemporalRules::fields: every field of every kind', !array_diff(['h', 'a', 'b', 'c'], $f));
    $f = TemporalRules::fields(['fields' => ['h'], 'assert' => "not ([a]+[ev][b]*2>[c][2]) or abs([d]-1)<1"]);
    check('probe TemporalRules::fields: every field inside arithmetic', !array_diff(['h', 'a', 'b', 'c', 'd'], $f));

    // TemporalLogic (the compiled tree): a kind it does not know is an unknown, never true or false
    check('probe TemporalLogic::evaluate: a kind it does not know is an unknown', TemporalLogic::evaluate(['zz-probe'], function () { return '1'; }) === null
        && TemporalLogic::evaluate(['cmp', '=', ['zz-probe', 'a'], ['lit', '1']], function () { return '1'; }) === null);
    check('probe TemporalLogic::evaluate: an unknown kind under "not" stays unknown', TemporalLogic::evaluate(['not', ['zz-probe']], function () { return '1'; }) === null);
    check('probe TemporalLogic::evaluate: an unknown kind inside arithmetic is an unknown',
        TemporalLogic::evaluate(['cmp', '=', ['arith', '+', [['zz-probe', 'a'], ['lit', '1']]], ['lit', '2']], function () { return '1'; }) === null);
    check('probe TemporalLogic::evaluate: arithmetic reads every operand',
        TemporalLogic::evaluate(['cmp', '=', ['arith', '+', [['ref', 'a', null], ['value', '2']]], ['lit', '3']], function () { return '1'; }) === true
        && TemporalLogic::evaluate(['cmp', '=', ['arith', '+', [['ref', 'a', null], ['value', '2']]], ['lit', '3']], function () { return '2'; }) === false);

    // the walkers that only answer for one shape claim nothing for another kind
    check('probe requiredValues: no required value from a kind it does not know', Logic::requiredValues($UNKNOWN_OPERAND) === []
        && Logic::requiredValues(['and', [['zz-probe'], cmpOf('a')]]) === ['a()' => ['1']]);
    check('probe operandRef: an operand that is not one field is no operand', \INSPIRE\UniversalValidator\ModeRegistry::operandRef('[a]+1') === null);
    $sf = new \ReflectionMethod(\INSPIRE\UniversalValidator\UniversalValidator::class, 'settledFalse');
    $sf->setAccessible(true);
    check('probe settledFalse: a kind it does not know is not settled', $sf->invoke(null, ['and', [['const', false], ['zz-probe']]], []) === false);

    echo sprintf("walkers_php: %d checks, %d failure(s)\n", $n, $fail);
    exit($fail === 0 ? 0 : 1);
}
