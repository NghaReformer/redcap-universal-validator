<?php
/**
 * return_in_loop_php.php - no loop over a call's array returns an array variable.
 *
 *     foreach (self::contexts($node) as $ctx) {
 *         if (...) return $hit;          // $hit holds an array
 *     }
 *
 * PHP frees the array of contexts() before this return has ended. The return
 * also registers $hit for PHP's cleanup of cycles and starts that cleanup when
 * its list is full. The cleanup then still takes the freed array for a living
 * one and writes into its memory. PHP 8.3.32 crashed on it ("Segmentation
 * fault") in tests/lookup_edge_php.php, in about half of the runs; which
 * request meets it depends on how much the page has read before. An array kept
 * in a variable first is safe, and so is a literal after "return".
 *
 * The check reads the source: it lists each foreach over something that is not
 * a plain variable, whose body returns a variable. Those that are safe stand in
 * $SAFE with the reason; any other fails.
 *
 * Run:  php tests/return_in_loop_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

$n = 0;
$fail = 0;
function check($label, $cond)
{
    global $n, $fail;
    $n++;
    if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
}

/** The index after the statement or block that starts at $i. */
function endOfStatement(array $t, $i)
{
    $c = count($t);
    while ($i < $c && is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $i++;
    if ($i >= $c) return $c;
    if ($t[$i] !== '{' && is_array($t[$i]) && in_array($t[$i][0], [T_FOREACH, T_FOR, T_WHILE, T_IF, T_ELSEIF, T_SWITCH], true)) {
        while ($t[$i] !== '(') $i++;
        $i = endOfStatement($t, closing($t, $i) + 1);
        for ($k = $i; $k < $c && is_array($t[$k]) && in_array($t[$k][0], [T_WHITESPACE, T_COMMENT], true); $k++);
        if ($k < $c && is_array($t[$k]) && $t[$k][0] === T_ELSEIF) return endOfStatement($t, $k);
        if ($k < $c && is_array($t[$k]) && $t[$k][0] === T_ELSE) return endOfStatement($t, $k + 1);
        return $i;
    }
    $d = 0;
    for (; $i < $c; $i++) {
        $x = $t[$i];
        if ($x === '{' || $x === '(' || $x === '[' || (is_array($x) && in_array($x[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $d++;
        if ($x === '}' || $x === ')' || $x === ']') { $d--; if ($d === 0 && $x === '}') return $i + 1; }
        if ($x === ';' && $d === 0) return $i + 1;
    }
    return $c;
}

/** The index of the parenthesis that closes the one at $i. */
function closing(array $t, $i)
{
    $d = 0;
    for ($c = count($t); $i < $c; $i++) {
        if ($t[$i] === '(') $d++;
        if ($t[$i] === ')' && --$d === 0) return $i;
    }
    return $c - 1;
}

/** The loops of one source text that fit: a list of [line, what it loops over, the variable returned]. */
function loopsOf($source)
{
    $t = token_get_all($source);
    $out = [];
    for ($i = 0, $c = count($t); $i < $c; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_FOREACH) continue;
        for ($j = $i; $t[$j] !== '('; $j++);
        $end = closing($t, $j);
        $over = '';
        for ($k = $j + 1; $k < $end && !(is_array($t[$k]) && $t[$k][0] === T_AS); $k++) $over .= is_array($t[$k]) ? $t[$k][1] : $t[$k];
        $over = trim(preg_replace('/\s+/', ' ', $over));
        // A constant, a variable, a property or an element of one is not freed by the loop.
        if (preg_match('/^(self|static)::[A-Z][A-Z0-9_]*$/', $over)) continue;
        if (preg_match('/^(\(array\) ?)?(\$|self::\$|static::\$)\w+(->\w+|(\[([^\[\]]|(?3))*\]))*$/', $over)) continue;
        $stop = endOfStatement($t, $end + 1);
        for ($k = $end + 1; $k < $stop; $k++) {
            if (!is_array($t[$k])) continue;
            if ($t[$k][0] === T_FUNCTION) {           // a closure's own return leaves the closure
                while ($t[$k] !== '{') $k++;
                $k = endOfStatement($t, $k) - 1;
                continue;
            }
            if ($t[$k][0] !== T_RETURN) continue;
            $value = '';
            for ($m = $k + 1; $t[$m] !== ';'; $m++) $value .= is_array($t[$m]) ? $t[$m][1] : $t[$m];
            if (preg_match('/^\$\w+$/', trim($value))) { $out[] = [$t[$i][2], $over, trim($value)]; break; }
        }
    }
    return $out;
}

// --- the reader itself -------------------------------------------------------
$says = function ($body) { return count(loopsOf("<?php\nfunction f(\$a) {\n" . $body . "\n}\n")); };
check('a loop over a call that returns a variable is found', $says('foreach (g($a) as $x) { if ($x) return $x; }') === 1);
check('also without braces', $says('foreach (g($a) as $x) if ($x) return $x;') === 1);
check('and in an inner loop', $says('foreach ($a as $y) { foreach (g($y) as $x) { if ($x) { return $x; } } }') === 1);
check('and when a closure stands before the return', $says('foreach (g($a) as $x) { $h = function () { return 1; }; return $x; }') === 1);
check('a return after the loop is not', $says('foreach (g($a) as $x) if ($x) h($x); return $a;') === 0);
check('nor one after a loop whose body is a block', $says('foreach (g($a) as $x) { h($x); } return $a;') === 0);
check('nor a loop over a variable, a property, an element or a constant', $says('foreach ($a as $x) { return $x; } foreach ($this->p as $x) { return $x; } foreach ($a["k"][$b[1]] as $x) { return $x; } foreach (self::LIST as $x) { return $x; }') === 0);
check('nor a literal after return', $says('foreach (g($a) as $x) { return ["r" => $x]; }') === 0);
check('nor the return of a closure inside the loop', $says('foreach (g($a) as $x) { $h = function () use ($x) { return $x; }; }') === 0);

// --- the module --------------------------------------------------------------
// Safe: what the loop runs over is written out in the source (PHP keeps such an
// array for good) or still held by a variable, or the value returned is text,
// which the cleanup of cycles never looks at.
$SAFE = [
    'UniversalValidator.php' => [
        ['self::existsParts($rule)', '$why', 'text'],
        ['is_array($names) ? $names : []', '$id', 'held by $names'],
        ['array_unique(array_merge(self::crossFields($rule), self::returnSources($rule)))', '$f', 'text'],
        ["(isset(\$node['repeat_instances']) && is_array(\$node['repeat_instances'])) ? \$node['repeat_instances'] : []", '$node', 'held by $node'],
        ['is_array($byInstr) ? $byInstr : []', '$node', 'held by $node'],
        ['is_array($byInst) ? $byInst : []', '$node', 'held by $node'],
        ["\$with || \$scope !== 'project' ? [true, false] : [false]", '$t', 'written out'],
    ],
    'php/Scan/CounterStore.php' => [["[\$name, '#' . \$groupId]", '$token', 'text']],
];
/** Whether $over is an array of literals only, which PHP never frees. */
$writtenOut = function ($over) {
    if ($over === '' || $over[0] !== '[') return false;
    foreach (token_get_all('<?php ' . $over . ';') as $x) {
        if (is_array($x) && !in_array($x[0], [T_OPEN_TAG, T_WHITESPACE, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_DOUBLE_ARROW], true)
            && !($x[0] === T_STRING && in_array(strtolower($x[1]), ['true', 'false', 'null'], true))) return false;
        if (!is_array($x) && !in_array($x, ['[', ']', ',', ';', '-'], true)) return false;
    }
    return true;
};
$root = dirname(__DIR__);
$files = array_merge([$root . '/UniversalValidator.php'], glob($root . '/php/*.php'), glob($root . '/php/*/*.php'), glob($root . '/pages/*.php'));
$used = [];
$loops = 0;
foreach ($files as $file) {
    $name = str_replace('\\', '/', substr($file, strlen($root) + 1));
    $source = file_get_contents($file);
    $loops += substr_count($source, 'foreach');
    foreach (loopsOf($source) as $loop) {
        if ($writtenOut($loop[1])) continue;
        $ok = false;
        foreach (isset($SAFE[$name]) ? $SAFE[$name] : [] as $k => $safe) {
            if ($safe[0] === $loop[1] && $safe[1] === $loop[2]) { $ok = true; $used[$name . $k] = true; }
        }
        check($name . ':' . $loop[0] . ' loops over ' . $loop[1] . ' and returns ' . $loop[2]
            . ' inside: keep what it loops over in a variable first, or add it to $SAFE with the reason', $ok);
    }
}
check('the module was read (' . count($files) . ' files, ' . $loops . ' loops)', count($files) > 40 && $loops > 500);
foreach ($SAFE as $name => $list) {
    foreach ($list as $k => $safe) check($name . ' still has the safe loop over ' . $safe[0], isset($used[$name . $k]));
}

echo "return_in_loop_php: $n checks, $fail failure(s)\n";
exit($fail ? 1 : 0);
