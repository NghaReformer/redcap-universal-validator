<?php
/**
 * Logic — the "when" condition dialect (a REDCap-STYLE logic subset).
 *
 * A validation rule may carry an optional `when` condition; the rule validates
 * only while the condition is true. This class is the NORMATIVE SPEC of the
 * dialect: the JavaScript twin in js/engine.js (QRID_when* block) must stay
 * behavior-identical, and tests/when_js.cjs + tests/when_php.php prove it by
 * driving both against the shared hand-curated tests/when_fixture.json.
 *
 * The dialect is deliberately a SUBSET of REDCap's logic language — documented
 * as "REDCap-style, not byte-for-byte REDCap":
 *
 *   grammar     or  := and ( OR and )*
 *               and := not ( AND not )*
 *               not := NOT not | primary
 *               primary := '(' or ')' | comparison
 *               comparison := operand op operand ['by' unit]   (a bare [field] is an error)
 *               unit := year | month | day | hour | minute | second
 *               operand := [field] | [field(code)] | 'string' | "string" | number
 *   operators   =  <>  !=  >  <  >=  <=      (!= is canonicalized to <>)
 *   keywords    and / or / not / by and the units, case-insensitive, word-bounded
 *   refs        [a-z][a-z0-9_]* (lowercased); optional (code) of [A-Za-z0-9._-]
 *   strings     no escape sequences — a quote of the same kind ends the string
 *   numbers     -?[0-9]+(\.[0-9]+)?
 *   whitespace  tab/CR/LF are treated as spaces; expression must be printable
 *               ASCII (0x20-0x7E) after that normalization
 *
 * NOT supported (each a parse error, so a rule saves with a clear message
 * instead of misbehaving): functions (datediff, ...), smart variables, and
 * piping (a field reference inside quotes, '[b]'). [event][field] prefixes
 * parse only with the "qualified" option (event and instance references),
 * and + - * / and abs() only with the "arith" option (the project setting
 * enable-condition-arithmetic).
 *
 * Evaluation semantics:
 * Where conditions are EVALUATED (privacy-relevant, see fold()): a condition
 * may reference fields that are not on the page being rendered. Their values
 * are never sent to the browser — the server folds every comparison that
 * needs one into a constant before the condition is injected, so the page
 * carries field names, the designer's own literals, and booleans, but no
 * record data.
 *
 * Evaluation semantics:
 *   - a missing or empty field value resolves to '' HERE. That is safe only
 *     because the CALLER no longer conflates the two: readValues() reports a
 *     three-state resolution, and a reference it could not actually resolve
 *     (off-event, cross-repeating-instrument, failed read) never reaches
 *     evaluate() at all — the rule is deferred and the reason surfaced instead
 *     of being judged against a '' that was never read;
 *   - a checkbox ref [f(code)] resolves to '1' when that code is checked,
 *     otherwise '0' (field absent from the value map counts as unchecked);
 *   - comparison is numeric (EXACT decimal, never floats — see decCmp; a float
 *     cast merged distinct integers above 2^53) iff BOTH resolved sides match
 *     ^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)$ after ASCII trimming — deliberately
 *     no exponents or hex, where PHP and JavaScript number parsing diverge;
 *   - both sides non-numeric: string comparison (strcmp ordering; identical
 *     to JavaScript's relational operators on ASCII). CASE-INSENSITIVE by
 *     default: ASCII A-Z are folded to a-z on both sides first, so
 *     'Yes' = 'yes'. A caller passing $caseSensitive = true gets the exact
 *     comparison; every rule condition (a "when" gate, a branch selector, an
 *     @UVASSERT test) passes its rule's "caseSensitive" flag. The fold is
 *     ASCII-only on purpose: PHP and JavaScript Unicode lowercasing disagree
 *     on edge cases (U+0130 and friends), and this dialect's contract is that
 *     both runtimes return the same verdict;
 *   - MIXED (one numeric, one not, both non-empty): = and <> still answer, by
 *     string identity. The ORDERED operators < > <= >= have NO ORDER to
 *     report, whichever way round they are asked, because a per-pair
 *     comparator produced ordering CYCLES (a<=b, b<=c and a>c all true for
 *     "2", "10", "1e1") that no error message could explain. The comparison
 *     is false, and it makes a "not" around it false too: evaluate() hands
 *     down $mixed, flipped at each "not" as $blank is, so not([age]>120)
 *     and [age]<=120 give one verdict on "12O" (AST-7). A test then reports
 *     text where a number belongs under either spelling, and a "when" gate
 *     stays inert under either;
 *   - EMPTY is not a rival domain either: it is ABSENCE, and an ordered
 *     comparison against an absent operand has NO ANSWER. It does not fall
 *     through to byte order. It used to, and because '' sorts lowest that made
 *     the verdict depend on which way round the operator was written:
 *     [end]>=[start] with start blank passed, while [start]<=[end] — the same
 *     question — reported a violation, and so did every <= recipe in the docs
 *     (CRIT-01). The CALLER now says which way "no answer" collapses, by
 *     passing BLANK_PASSES or BLANK_INERT to evaluate(): an @UVASSERT test
 *     reads no answer as "not a violation" (so [end]>=[start] with start not
 *     yet entered still passes, and so does [start]<=[end]), while a "when"
 *     gate or a branch selector reads it as "cannot say this rule applies" and
 *     stays inert. The polarity FLIPS under "not", which is what makes
 *     not([dose]>[max]) behave exactly like [dose]<=[max] — without the flip
 *     the fix would just relocate the bug into every negated spelling. That
 *     flip makes this identical to three-valued (Kleene) logic collapsed to
 *     the caller's default, with no tri-state on the wire;
 *   - = and <> never consult the polarity: '' is a perfectly good string to
 *     test identity against, and [field]<>'' is the documented "is this filled
 *     in" idiom. It answers the same in both roles;
 *   - a field that holds NUMBERS (the caller's $numbers map, from
 *     numberMark: a calc, a slider, a Text field validated as an integer or
 *     a number) is read as its number before it is compared: 12,5 on a
 *     comma-decimal field is 12.5, and 2.5E1 is 25. A Text field without
 *     number validation is read as typed (AST-1, AST-3);
 *   - a rule with "exact": true passes EXACT as its text mode: = and <>
 *     compare the trimmed values byte for byte, so 00123 is not 123 and
 *     AB12 is not ab12; the ordered operators read it as case-sensitive
 *     (AST-2). Under "exact", = and <> also read a number field as typed,
 *     so 100 is not 1e2 and 12,5 is not 12,50 (AST-8);
 *   - a line break counts as one character however it was saved: CR LF and
 *     a lone CR compare as LF. A Notes value read back from the server holds
 *     CR LF where the same text typed on the page holds LF (AST-5);
 *   - two dates, with or without a time, compare at the part both hold: a
 *     date and a datetime by the day, a datetime to the minute and one to
 *     the second by the minute; two times alone likewise. "by" and a unit
 *     after the comparison names a coarser part: [end]>=[start] by day
 *     (sharedWhenLength).
 *
 * Caps (parse errors beyond): MAX_EXPR_LEN chars, MAX_REFS field references,
 * MAX_DEPTH nesting levels (parentheses + not).
 *
 * Pure static class with no REDCap dependency, unit-tested by
 * tests/when_php.php; UniversalValidator and AnnotationRules are the glue.
 */

namespace INSPIRE\UniversalValidator;

require_once __DIR__ . '/ExactDecimal.php';

class Logic
{
    const MAX_EXPR_LEN = 500; // characters, after whitespace normalization + trim
    const MAX_REFS     = 20;  // [field] references, counted before de-duplication
    const MAX_DEPTH    = 10;  // nesting levels: parentheses and "not"

    // Numeric-ness of a RESOLVED value (not a lexer rule): both sides must
    // match for a comparison to be numeric. No exponents, no hex, no leading
    // "0x" — PHP and JavaScript disagree about those, printable digits do not.
    const NUM_RE = '/^[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)$/D';

    // A date, a date with a time to the minute or to the second, and such a
    // time alone, as REDCap stores them. Two of one family compare at the part
    // both hold (sharedWhenLength). Twin: QRID_WHEN_DATE_RE.
    const WHEN_RE = '/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}(?: [0-9]{2}:[0-9]{2}(?::[0-9]{2})?)?|[0-9]{2}:[0-9]{2}(?::[0-9]{2})?)$/D';

    // The length of each form WHEN_RE takes => its family. Twin: QRID_WHEN_DATE_LENGTHS.
    const WHEN_LENGTHS = [5 => 'time', 8 => 'time', 10 => 'date', 16 => 'date', 19 => 'date'];

    // The units a comparison can name after "by" => how many characters of a
    // value of each family they keep, coarsest first. A time alone has no
    // year, month or day. Twin: QRID_WHEN_UNITS.
    const WHEN_UNITS = [
        'year' => ['date' => 4], 'month' => ['date' => 7], 'day' => ['date' => 10],
        'hour' => ['date' => 13, 'time' => 2], 'minute' => ['date' => 16, 'time' => 5], 'second' => ['date' => 19, 'time' => 8],
    ];

    // Case folding for a case-insensitive comparison. An explicit strtr map,
    // not strtolower(): on the PHP 7.4 floor strtolower follows setlocale(),
    // and the JavaScript twin folds exactly these 26 letters.
    const ASCII_UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    const ASCII_LOWER = 'abcdefghijklmnopqrstuvwxyz';

    // The verdict an ORDERED comparison (< > <= >=) yields when it has NO
    // ANSWER, i.e. an operand is blank so there is nothing to order. The two
    // ROLES this one dialect serves settle "no answer" in OPPOSITE directions,
    // which is exactly why a single context-free constant cannot work:
    //
    //   BLANK_PASSES — an @UVASSERT TEST, where true means VALID. An absent
    //     value cannot violate a constraint, so no answer is not a violation.
    //     This is the shipped promise (README, USER_GUIDE, the examples).
    //
    //   BLANK_INERT — a "when" gate or a branch selector, where true means THE
    //     RULE APPLIES. If a threshold cannot be answered, the module cannot
    //     say the rule applies, so it does not fire. That matches the fail-safe
    //     posture everywhere else: a gate that errors is caught and read false.
    //
    // The caller passes its own; evaluate() flips it under "not" on the way
    // down, so a condition and its negation agree.
    const BLANK_PASSES = true;
    const BLANK_INERT  = false;

    // The ordered operators. A field marked with a Missing Data Code has no
    // answer to them, as a blank has none (AST-10). Twin: QRID_WHEN_ORDERED.
    const ORDERED_OPS = ['<' => true, '>' => true, '<=' => true, '>=' => true];

    // The text mode of a rule with "exact": true, passed where a caller passes
    // its "caseSensitive" flag: = and <> then compare the two values character
    // for character, never as numbers and never with case folded, so a
    // double-entry check tells 00123 from 123 (AST-2). Ordered comparisons
    // read it as case-sensitive. Twin: QRID_WHEN_EXACT.
    const EXACT = 'exact';

    /**
     * Every kind of node a parsed condition holds, and where its children are:
     * 'list' a list of conditions at [1] (and, or), 'one' one condition at
     * [1] (not), 'pair' two operands at [2] and [3] (cmp), 'const' no child
     * (what fold() settles a comparison to), 'operand' an operand with no
     * child (ref, lit, qref, binding), 'arith' an operand worked out from
     * the operands at [2] (['arith', op, [operands]], op one of + - * / neg
     * abs; the parse option 'arith').
     *
     * children() reads this map and refuses any other kind, so a function
     * that walks a condition through it fails on a node it was not taught
     * instead of skipping it: a skipped node dropped fields from a scan's
     * read set and kept off-page values out of fold() (review A1).
     * tests/walkers_php.php lists every function that looks at node kinds
     * and probes each one with every kind here and with one that is not.
     * Twin: QRID_WHEN_NODES.
     */
    const NODE_KINDS = [
        'or' => 'list', 'and' => 'list', 'not' => 'one', 'cmp' => 'pair', 'const' => 'const',
        'ref' => 'operand', 'lit' => 'operand', 'qref' => 'operand', 'binding' => 'operand',
        'arith' => 'arith',
    ];

    /**
     * The children of one condition node, by NODE_KINDS: the conditions of an
     * and/or, the condition of a not, the two operands of a comparison, the
     * operands of an arithmetic operation, none for a const or an operand. A node of a kind NODE_KINDS does not name
     * throws a DomainException. Twin: QRID_whenChildren.
     */
    public static function children(array $n)
    {
        $kind = (isset($n[0]) && is_string($n[0]) && isset(self::NODE_KINDS[$n[0]])) ? self::NODE_KINDS[$n[0]] : null;
        if ($kind === 'list') return $n[1];
        if ($kind === 'one') return [$n[1]];
        if ($kind === 'pair') return [$n[2], $n[3]];
        if ($kind === 'arith') return $n[2];
        if ($kind === 'const' || $kind === 'operand') return [];
        throw new \DomainException('A condition holds a node of a kind this module does not know: '
            . (isset($n[0]) && is_scalar($n[0]) ? '"' . substr((string) $n[0], 0, 20) . '"' : 'none') . '.');
    }

    /** Whether $n is an operand with no child: ref, lit, qref or binding. */
    public static function isLeafOperand(array $n)
    {
        return isset($n[0]) && is_string($n[0]) && (self::NODE_KINDS[$n[0]] ?? null) === 'operand';
    }

    /**
     * Every operand with no child (ref, lit, qref, binding) of a condition or
     * of one operand, in the order they are written, through children(). Twin:
     * QRID_whenLeaves.
     */
    public static function leaves(array $ast)
    {
        $out = [];
        $stack = [$ast];
        while ($stack) {
            $n = array_pop($stack);
            $kind = isset($n[0]) && is_string($n[0]) && isset(self::NODE_KINDS[$n[0]]) ? self::NODE_KINDS[$n[0]] : null;
            if ($kind === 'operand') { $out[] = $n; continue; }
            // An operation's and a comparison's operands are read in place (every
            // arithmetic comparison walks its leaves once per evaluation); any
            // other kind goes through children(), which throws for one it does
            // not know.
            $kids = $kind === 'arith' ? $n[2] : ($kind === 'pair' ? [$n[2], $n[3]] : self::children($n));
            for ($i = count($kids) - 1; $i >= 0; $i--) $stack[] = $kids[$i];
        }
        return $out;
    }

    /**
     * $ast rebuilt with $fn applied to every operand with no child (ref, lit,
     * qref, binding); every other node keeps its kind and its place. A node of
     * a kind NODE_KINDS does not name throws, as children() does.
     */
    public static function mapOperands(array $ast, callable $fn)
    {
        if (self::isLeafOperand($ast)) return $fn($ast);
        $kind = self::NODE_KINDS[$ast[0]] ?? null;
        if ($kind === 'list') {
            $out = [];
            foreach ($ast[1] as $c) $out[] = self::mapOperands($c, $fn);
            return [$ast[0], $out];
        }
        if ($kind === 'one') return [$ast[0], self::mapOperands($ast[1], $fn)];
        if ($kind === 'pair') {
            $ast[2] = self::mapOperands($ast[2], $fn);
            $ast[3] = self::mapOperands($ast[3], $fn);
            return $ast;   // the unit it names ("by day") stays with it
        }
        if ($kind === 'arith') {
            $out = [];
            foreach ($ast[2] as $c) $out[] = self::mapOperands($c, $fn);
            return [$ast[0], $ast[1], $out];
        }
        self::children($ast);   // a const has no operand; any other kind throws
        return $ast;
    }

    /**
     * Parse one condition. Returns ['ok'=>true, 'ast'=>array] or
     * ['ok'=>false, 'error'=>string]. Error strings are subject-less predicates
     * ("is limited to...", "uses the function...") so callers can prefix
     * 'the "when" condition ' and read naturally.
     *
     * AST shape (internal — the fixture locks behavior, never this shape):
     *   ['or', [child, ...]] | ['and', [child, ...]] | ['not', child]
     *   | ['cmp', op, operand, operand] | ['const', bool]
     *   a comparison that names its unit holds it last: ['cmp', op, operand, operand, 'day']
     *   operand: ['ref', field, codeOrNull] | ['lit', string]
     * parse() never produces a 'const' node — fold() does (see there).
     */
    public static function parse($expr, array $opts = [])
    {
        if (!is_string($expr)) return self::err('must be a non-empty condition string.');
        // parse() is pure, and one request asks for the same few rule texts over
        // and over: a scan parsed every condition several times per host context
        // per record. Bounded, and never keyed on oversized garbage.
        if (strlen($expr) > 2 * self::MAX_EXPR_LEN) return self::parseText($expr, $opts);
        // every option that changes the grammar is part of the key
        $key = (empty($opts['qualified']) ? 'p' : 'q') . (empty($opts['arith']) ? 'n' : 'a') . $expr;
        if (!isset(self::$parsed[$key])) {
            if (count(self::$parsed) >= self::PARSE_MEMO) self::$parsed = [];
            self::$parsed[$key] = self::parseText($expr, $opts);
        }
        return self::$parsed[$key];
    }

    private static $parsed = [];
    const PARSE_MEMO = 512;   // distinct condition texts remembered per request

    /**
     * A key that is the same for two conditions that say the same thing:
     * keyword case, spacing, quote style, parentheses, the order of the
     * members of one "and"/"or", and which side of a comparison a field is
     * written on do not change it. Literals keep their letter case unless
     * $fold is true, for a rule that compares text ignoring case. A text that
     * does not parse keys as its trimmed self. Used where two conditions are
     * compared, e.g. two branches of one field that give the same "when"
     * (Branching), and in lookup keys.
     */
    public static function canonicalKey($text, $fold = false)
    {
        // both options only add syntax, so a condition without them keys as before
        $r = is_string($text) ? self::parse($text, ['qualified' => true, 'arith' => true]) : ['ok' => false];
        if (!$r['ok']) return 'text:' . trim((string) $text);
        return 'ast:' . json_encode(self::canonicalNode($r['ast'], $fold));
    }

    private static function canonicalNode(array $n, $fold)
    {
        self::children($n);   // a kind this function was not taught throws
        if ($n[0] === 'lit') return $fold ? ['lit', self::lower($n[1])] : $n;
        if ($n[0] === 'and' || $n[0] === 'or') {
            $kids = [];
            foreach ($n[1] as $c) {
                $c = self::canonicalNode($c, $fold);
                if ($c[0] === $n[0]) { foreach ($c[1] as $g) $kids[] = $g; }
                else $kids[] = $c;
            }
            $keyed = [];
            foreach ($kids as $c) $keyed[json_encode($c)] = $c;   // a repeated member says nothing new
            ksort($keyed, SORT_STRING);
            return count($keyed) === 1 ? reset($keyed) : [$n[0], array_values($keyed)];
        }
        if ($n[0] === 'not') return ['not', self::canonicalNode($n[1], $fold)];
        // "-" and "/" keep their operands in order ([a]-[b] is not [b]-[a]);
        // "+" and "*" take in the operands of the same operation inside them
        // and sort them all, so [a]+[b]+[c], [c]+([b]+[a]) and [b]+[a]+[c] are
        // one condition (RT-P10). Exact rationals make both operations
        // associative and commutative. The key is compared, never evaluated,
        // so an operation may hold more than two operands here.
        if ($n[0] === 'arith') {
            $kids = [];
            foreach ($n[2] as $c) {
                $c = self::canonicalNode($c, $fold);
                if (($n[1] === '+' || $n[1] === '*') && $c[0] === 'arith' && $c[1] === $n[1]) { foreach ($c[2] as $g) $kids[] = $g; }
                else $kids[] = $c;
            }
            if ($n[1] === '+' || $n[1] === '*') usort($kids, function ($x, $y) { return strcmp(json_encode($x), json_encode($y)); });
            return ['arith', $n[1], $kids];
        }
        if ($n[0] === 'cmp') {
            // the unit it names ("by day") is part of what it says
            $n[2] = self::canonicalNode($n[2], $fold);
            $n[3] = self::canonicalNode($n[3], $fold);
            if (strcmp(json_encode($n[2]), json_encode($n[3])) > 0) {
                $mirror = ['<' => '>', '>' => '<', '<=' => '>=', '>=' => '<=', '=' => '=', '<>' => '<>'];
                return ['cmp', $mirror[$n[1]], $n[3], $n[2]] + $n;
            }
        }
        return $n;
    }

    /**
     * The values a parsed condition ($ast) needs plain fields to equal before
     * it can be true, as [field key => [value, ...]]: from the condition
     * itself when it is a [field] = value or [field(code)] = value
     * comparison (either way round), else from each such member of its top
     * "and", nested ones included. A field with an event or an instance, a
     * <> or an ordered comparison, one that names its unit ("by day"), and
     * anything under "or" or "not" add nothing. Two conditions that need one
     * field to equal values no value can equal both can never be true at once
     * (Branching::whenExclusive).
     */
    public static function requiredValues(array $ast)
    {
        $out = [];
        if ($ast[0] === 'and') {
            foreach ($ast[1] as $c) foreach (self::requiredValues($c) as $k => $vs) foreach ($vs as $v) $out[$k][] = $v;
            return $out;
        }
        if ($ast[0] !== 'cmp' || $ast[1] !== '=' || isset($ast[4])) return $out;
        foreach ([[$ast[2], $ast[3]], [$ast[3], $ast[2]]] as $p) {
            if ($p[0][0] === 'ref' && $p[1][0] === 'lit') $out[$p[0][1] . '(' . (string) $p[0][2] . ')'][] = $p[1][1];
        }
        return $out;
    }

    /**
     * Whether no value can equal both $a and $b as compare() reads "=" with
     * case folded ($fold) or not: once trimmed, two numbers (NUM_RE) that
     * differ in value, a number and a text, or two texts that differ, with
     * A-Z folded when $fold. So 1, 01, 1.0 and ' 1' are one value. Two dates,
     * with a time or without, can both equal the plain date when they share
     * the day, and two times the time to the minute they share. The
     * browser compares as compare() does (QRID_whenCompare).
     */
    public static function neverBothEqual($a, $b, $fold)
    {
        $a = trim((string) $a, " \t\r\n");
        $b = trim((string) $b, " \t\r\n");
        $number = (bool) preg_match(self::NUM_RE, $a);
        if ($number !== (bool) preg_match(self::NUM_RE, $b)) return true;
        if ($number) return self::decCmp($a, $b) !== 0;
        $k = self::sharedWhenLength($a, $b, self::whenFamily($a) === 'time' ? 'minute' : 'day');
        if ($k !== null) return strncmp($a, $b, $k) !== 0;
        return $fold ? self::foldAscii($a) !== self::foldAscii($b) : $a !== $b;
    }

    /**
     * The longest leading condition of an unquoted annotation value, for the
     * tags whose bare value IS a condition (@UVREQUIRED=[a]='1' and [b]='2').
     * A value used to end at the first space, so everything after "and" was
     * silently dropped. Reading stops at the end of the line, or at a word that
     * starts with "@" (the next action tag), outside quotes; a note in plain
     * words written after the condition is still ignored. A condition that ends
     * its line and whose next line starts as a condition goes on is treated
     * as going on (continues below).
     *
     * Returns ['length' => n, 'continues' => bool, 'hint' => string|null,
     * 'extra' => string|null]. n is the byte length of the longest prefix,
     * ending at a word boundary, that parses as a complete condition (0 when
     * none does). continues is true when the text after it goes on as a
     * condition would: "and", "or", "not" before a [field] or "(", a
     * comparison operator, or "&", "|" or "!". The reader then cannot tell
     * where the designer meant the condition to end, and the caller refuses
     * the rule instead of guessing. hint is the lexer's advice when it goes on
     * with "&&", "||" or "!" ('uses "&&" — write "and" instead.'), so the
     * refusal names the word to write.
     *
     * Text on the condition's own line that does not go on that way is a note
     * only when it reads as plain words (plainNote): "not needed at
     * screening", "(see the SOP)". Anything else is handed back as extra, its
     * first characters, and the caller refuses the rule: "[a] <= [b] * 2" was
     * read as "[a] <= [b]" and that shorter rule enforced, and so were
     * "[a] >= [b] + 7", "[a] <= [b] , [a] >= 0" and "[a] <= [b] if [c] = 1"
     * (AST-1).
     *
     * The line is lexed once and its tokens parsed once: a complete condition
     * ends after any top-level term of the and/or chain, so the last such end
     * at a word boundary is the answer. Each prefix used to be parsed again
     * from its start, which made a long condition cost the square of its
     * length (AST-3). Tokens are read with the qualified option only to find
     * the boundary; the rule's own options apply when the value is checked.
     * Nothing past MAX_EXPR_LEN characters is lexed, since no condition is
     * longer. Annotations are parsed on the server only, so this has no
     * JavaScript twin.
     */
    public static function parsePrefix($text, array $opts = [])
    {
        $text = (string) $text;
        $arith = !empty($opts['arith']);
        $n = strlen($text);
        $lead = strspn($text, " \t");
        $limit = min($n, $lead + self::MAX_EXPR_LEN);
        $quote = null;
        $inWord = false;
        $i = 0;
        for (; $i < $limit; $i++) {
            $ch = $text[$i];
            if ($quote !== null) {
                if ($ch === $quote) $quote = null;
                continue;
            }
            if ($ch === "\n" || $ch === "\r") break;
            if ($ch === ' ' || $ch === "\t") {
                $inWord = false;
                continue;
            }
            if (!$inWord && $ch === '@' && $i > 0) break;
            $inWord = true;
            if ($ch === '"' || $ch === "'") $quote = $ch;
        }
        // As parseText reads it: tab, CR and LF (inside a quoted value) are
        // spaces, and a character outside printable ASCII ends what can parse.
        $s = strtr(substr($text, 0, $i), "\t\r\n", '   ');
        if (preg_match('/[^\x20-\x7E]/', $s, $m, PREG_OFFSET_CAPTURE)) $s = substr($s, 0, $m[0][1]);
        // With arithmetic (the project allows it), "[a] <= [b] * 2" reads whole.
        // The line is read without it too, and the longer reading wins: a
        // condition followed by "- see the SOP" is "[a]='1'" and then text,
        // which is refused below, not a subtraction that fails to parse.
        $best = self::prefixEnd($s, $text, ['qualified' => true]);
        if ($arith) $best = max($best, self::prefixEnd($s, $text, ['qualified' => true, 'arith' => true]));
        $after = $best > 0 ? ltrim(substr($text, $best), " \t") : '';
        // A condition that ends its line may go on at the start of the next
        // one ("[a]='1'" then "and [b]='2'"): that is read as going on too.
        $sameLine = $after !== '' && $after[0] !== "\n" && $after[0] !== "\r";
        if (!$sameLine) $after = ltrim($after, " \t\r\n");
        $continues = $best > 0 && preg_match($arith ? '/^(?:(?:and|or)\b|not\s*[\[(]|[=<>!&|+*\/]|-\s*[\[(0-9])/i'
            : '/^(?:(?:and|or)\b|not\s*[\[(]|[=<>!&|])/i', $after) === 1;
        // The next line of the annotation may be a note that starts with
        // "*", "+", "/" or "- (": it goes on with the condition only when the
        // condition joined to it reads further, as "[a] <= [b]" then "* 2"
        // does. Otherwise turning arithmetic on would refuse a rule that
        // reads the same with it off (RT-P1). A line that does read as more
        // of it ("- 2 nurses sign") is refused, never guessed at, and the
        // refusal says which line.
        $hint = null;
        if ($continues && $arith && !$sameLine && preg_match('/^(?:[+*\/]|-\s*[\[(0-9])/', $after) === 1) {
            $next = substr($after, 0, strcspn($after, "\r\n"));
            $joined = strtr(substr($s, 0, $best) . ' ' . $next, "\t", ' ');
            if (preg_match('/[^\x20-\x7E]/', $joined, $m, PREG_OFFSET_CAPTURE)) $joined = substr($joined, 0, $m[0][1]);
            $continues = self::prefixEnd($joined, $joined, ['qualified' => true, 'arith' => true]) > $best;
            if ($continues) {
                $hint = 'goes on as arithmetic at the start of the next line ("'
                    . preg_replace('/[^\x20-\x7E]/', '?', substr(rtrim($next), 0, 24)) . '"); if that line is a note, begin it with a word.';
            }
        }
        if ($continues && preg_match('/^(?:&&?|\|\|?|!(?!=))/', $after, $m)) {
            $lex = self::lex($m[0]);
            $hint = isset($lex['error']) ? $lex['error'] : null;
        }
        $extra = null;
        if ($sameLine && !$continues) {
            // the note runs to the end of the line or to the next action tag
            $line = substr($after, 0, strcspn($after, "\r\n"));
            if (preg_match('/(?:^|[ \t])@/', $line, $m, PREG_OFFSET_CAPTURE)) $line = substr($line, 0, $m[0][1]);
            $line = rtrim($line, " \t");
            if ($line !== '' && !self::plainNote($line)) {
                $extra = preg_match('/^.{1,24}/su', $line, $m) ? $m[0] : preg_replace('/[^\x20-\x7E]/', '?', substr($line, 0, 24));
            }
        }
        return ['length' => $best, 'continues' => $continues, 'hint' => $hint, 'extra' => $extra];
    }

    /**
     * parsePrefix's boundary: the end in $text of the longest leading run of
     * and/or terms of $s that parses with $opts and ends at a word boundary,
     * 0 when none does. $s is lexed once and its tokens parsed once.
     */
    private static function prefixEnd($s, $text, array $opts)
    {
        $n = strlen($text);
        $tokens = [];
        $ends = [];
        self::lex($s, $opts, $tokens, $ends);
        // a token the lexer refused after reading it has no end
        $st = self::parserState(array_slice($tokens, 0, count($ends)), !empty($opts['arith']));
        $best = 0;
        while (true) {
            $r = self::parseNot($st, 0);
            if (isset($r['error'])) break;
            $e = $ends[$st['p'] - 1];
            if ($e >= $n || strpos(" \t\r\n", $text[$e]) !== false) $best = $e;
            if (!self::peekKw($st, 'and') && !self::peekKw($st, 'or')) break;
            $st['p']++;
        }
        return $best;
    }

    /**
     * Whether the text after an unquoted condition reads as a note: it starts
     * with a letter, or "(" and a letter, and holds no "[", "]", "{", "}",
     * "=", "<" or ">". Text that starts with a digit, a sign, a comma or a
     * quote, or that names a [field] or compares something, may be the rest
     * of a condition the dialect does not read (arithmetic, a function, a
     * word such as "xor" or "if"), so it is never dropped as a note (AST-1).
     * Nor is arithmetic in words, an operator word and then a number
     * ("x 2", "x2", "times 2", "plus 7", "divided by 2"): dropped, it left
     * the shorter rule "[dose] <= [max]" enforced (RT-P3).
     */
    private static function plainNote($line)
    {
        return preg_match('/^\(?[A-Za-z\x80-\xFF]/', $line) === 1 && strpbrk($line, '[]{}=<>') === false
            && preg_match('/^\(?\s*(?:x|times|plus|minus|mod|modulo|div|divided\s+by|multiplied\s+by|over)\s*\(?\s*[0-9.]/i', $line) !== 1;
    }

    /**
     * Why a condition with a character outside printable ASCII is refused:
     * the first such character, its code (an invisible one shows nothing
     * else), and what to write. Twin: QRID_whenAsciiProblem.
     */
    private static function asciiProblem($s)
    {
        $out = 'must contain printable ASCII only';
        if (preg_match('/[^\x20-\x7E]/u', $s, $m)) {   // false for bytes that are not UTF-8
            $b = array_values(unpack('C*', $m[0]));
            $cp = count($b) === 1 ? $b[0] : ($b[0] & (0x7F >> count($b)));
            foreach (array_slice($b, 1) as $x) $cp = ($cp << 6) | ($x & 0x3F);
            $shown = ($cp > 0xA0 && $cp < 0x2000 && $cp !== 0xAD) || ($cp >= 0x2010 && $cp < 0x2028) || ($cp > 0x206F && $cp < 0xD800);
            $out .= ': ' . ($shown ? '"' . $m[0] . '" (' : 'the character ') . sprintf('U+%04X', $cp) . ($shown ? ')' : '') . ' is not';
        }
        return $out . '. Compare the code a choice stores, not its label, and type quotes again if they were pasted from a document.';
    }

    private static function parseText($expr, array $opts)
    {
        $s = strtr($expr, "\t\r\n", '   ');
        $s = trim($s, ' ');
        if ($s === '') return self::err('must be a non-empty condition string.');
        if (preg_match('/[^\x20-\x7E]/', $s)) {
            return self::err(self::asciiProblem($s));
        }
        if (strlen($s) > self::MAX_EXPR_LEN) {
            return self::err('is limited to ' . self::MAX_EXPR_LEN . ' characters.');
        }
        $lex = self::lex($s, $opts);
        if (isset($lex['error'])) return self::err($lex['error']);
        $st = self::parserState($lex['tokens'], !empty($opts['arith']));
        $r = self::parseOr($st, 0);
        if (isset($r['error'])) return self::err($r['error']);
        if ($st['p'] < count($st['t'])) {
            return self::err('has unexpected content after a complete condition — combine comparisons with "and"/"or".');
        }
        return ['ok' => true, 'ast' => $r['node']];
    }

    /**
     * Evaluate a parsed condition against a value map (field => string, or
     * field => [code => '0'|'1'] for checkboxes). Missing fields resolve to ''
     * (checkbox refs to '0'), so the caller may pass a sparse map.
     *
     * $caseSensitive is the rule's text mode: false (fold A-Z), true, or
     * self::EXACT. $numbers maps a field that holds numbers to its decimal
     * mark, 'point' or 'comma' (numberMark): its value is read as a number
     * first, so a saved 12,5 compares as 12.5 and 2.5E1 as 25 (AST-1, AST-3).
     *
     * $codes is the project's Missing Data Codes (code => true). A [field]
     * that holds one has no answer to < > <= >=, as a blank has none, so
     * [end]>=[start] with start UNK passes as a test and leaves a "when"
     * inert; = and <> read the code as itself, so [start]<>'UNK' still works
     * (AST-10). An event or instance reference reads it as itself.
     *
     * $mixed is what an ordered comparison of a number with a text yields
     * (AST-7). A caller leaves it false; it flips at each "not", so such a
     * comparison makes the condition false however it is negated.
     *
     * A comparison with arithmetic on a side (the parse option 'arith') is
     * worked out in exact rationals (arithCompare): see there for what has no
     * answer. $charge, when given, is the record's evaluation budget, paid
     * before long numbers are worked on, as deltaVerdict pays it. A refused
     * payment, or a number past ExactDecimal::MAX_DIGITS, gives that
     * comparison no answer and sets $limited: the caller reports the rule as
     * one it could not check, never as a pass. The browser has no budget; it
     * reads a number past the limit as $mixed reads it, so a test fails and
     * holds the save as blockSave says (QRID_whenArithCompare).
     */
    public static function evaluate(array $ast, array $values, $blank = self::BLANK_PASSES, $caseSensitive = false, array $numbers = [], array $codes = [], $mixed = false, ?callable $charge = null, &$limited = false)
    {
        switch ($ast[0]) {
            case 'const':
                return !empty($ast[1]);
            case 'or':
            case 'and':
                // A term that passed the digit limit or the budget has no
                // verdict, but another term may still decide: true decides an
                // "or", false an "and", whichever term comes first. Only an
                // undecided whole is limited, as TemporalLogic::evaluate reads
                // it; the order the terms are written in no longer chooses
                // between a verdict and a rule problem (RT-E6).
                $decides = $ast[0] === 'or';
                $undecided = false;
                foreach ($ast[1] as $c) {
                    $termLimited = false;
                    $v = self::evaluate($c, $values, $blank, $caseSensitive, $numbers, $codes, $mixed, $charge, $termLimited);
                    if ($termLimited) { $undecided = true; continue; }
                    if ($v === $decides) return $decides;
                }
                if ($undecided) { $limited = true; return (bool) $blank; }
                return !$decides;
            case 'not':
                // THE FLIP. "No answer" has to mean the same thing about the
                // WHOLE condition however deeply it is negated, so descending
                // through a "not" inverts the constant that will be substituted
                // for it. Without this, not([dose]>[max]) and [dose]<=[max] —
                // the same question — give opposite verdicts on a blank [max],
                // which is the original defect wearing a different spelling.
                // Case sensitivity does NOT flip: it describes how two strings
                // are matched, not what "no answer" means. $mixed flips for
                // the same reason $blank does (AST-7).
                return !self::evaluate($ast[1], $values, !$blank, $caseSensitive, $numbers, $codes, !$mixed, $charge, $limited);
            case 'cmp':
                if ($ast[2][0] === 'arith' || $ast[3][0] === 'arith') {
                    $r = self::arithCompare($ast, $values, $numbers, $codes, $charge);
                    if ($r === 'limit') { $limited = true; return $blank; }
                    return $r === null ? $blank : $r;
                }
                if ($codes && self::codeCompared($ast, $values, $codes)) return $blank;
                if (self::exactEquality($ast[1], $caseSensitive)) $numbers = [];
                return self::compare(
                    $ast[1],
                    self::operandValue($ast[2], $values, $numbers),
                    self::operandValue($ast[3], $values, $numbers),
                    $blank,
                    $caseSensitive,
                    $mixed,
                    $ast[4] ?? null
                );
        }
        // A node of a kind this evaluator was not taught: false would pass a
        // "when" gate's rule by switching it off, so it throws (children()).
        self::children($ast);
        throw new \DomainException('A condition node of kind "' . $ast[0] . '" cannot be evaluated here.');
    }

    /**
     * Whether $op under the text mode $caseSensitive compares two values
     * character for character: = or <> of a rule with "exact": true. The two
     * values are then read as typed, a number field too, so 100 does not
     * confirm 1e2 (AST-8). Twin: QRID_whenExactEquality.
     */
    private static function exactEquality($op, $caseSensitive)
    {
        return $caseSensitive === self::EXACT && ($op === '=' || $op === '<>');
    }

    /**
     * The unique [field]/[field(code)] references of a parsed condition, as
     * [[field, codeOrNull], ...] in first-appearance order. De-duplication is
     * per (field, code) pair — [cb(2)] and [cb(3)] are two entries.
     */
    public static function referencedFields(array $ast)
    {
        $out = [];
        $seen = [];
        self::collectRefs($ast, $out, $seen);
        return $out;
    }

    /**
     * Partially evaluate a condition for ONE rendered page, so no record value
     * ever has to be sent to the browser (SEC-005).
     *
     * $liveFields is the set (field => true) of fields the browser can read on
     * this page — the fields of the instrument being rendered. A comparison
     * whose references are ALL live is left alone: the browser reads those
     * fields from the form and re-evaluates as the user edits them. Every
     * OTHER comparison — one that needs a field the browser cannot see, and
     * therefore cannot change while the page is open — is evaluated here
     * against $values and replaced by ['const', bool].
     *
     * The result carries field names, the designer's own literals, booleans,
     * and values of fields the viewer may read. A folded constant says whether
     * the comparison held, so it is given only for those fields and for the
     * ones in $answerable (below).
     *
     * CROSS-FORM (v1.6.0). A comparison that MIXES a live and an off-page
     * reference — `[end_date]>=[start_date]` with start_date on another
     * instrument — used to be folded WHOLE, which froze the verdict at the
     * SAVED value of the field the user is about to type into. That is wrong
     * in both directions: a blank field folded to false hard-blocked a
     * perfectly correct entry, and a value that was valid at load stayed "OK"
     * however badly it was then edited.
     *
     * Such a comparison is now kept LIVE whenever the off-page field is one
     * this viewer is already entitled to read ($disclosable — see
     * UniversalValidator::disclosableFields: authenticated data entry only,
     * never a survey, and only instruments the user has rights to). The
     * off-page ref is replaced by ['lit', <resolved value>] — an operand node
     * the parser already produces for the designer's own literals, so both
     * evaluators and the ref-collector handle it unchanged, and the browser
     * watches only the field it can actually see.
     *
     * When the off-page field is NOT disclosable (survey respondent, or a user
     * without rights to that instrument) the comparison is settled as NO
     * ANSWER, ['const', $blank], whatever the saved values are and whatever it
     * compares the field with, and $frozen is set: the caller defers the rule
     * to the check after the save. Whether a rule on a field holds tells
     * something of the value, and a comparison with a fixed value tells it
     * outright ("[status]='1'" true, ASSERT-2); with a field the viewer may
     * change it was an oracle, one bit per save and reload, that a binary
     * search turned into the protected value (RT-S1, ASSERT-1).
     *
     * $answerable names the off-page fields that are the exception, each with
     * its form: the page may tell whether a comparison of them holds, never
     * their value (UniversalValidator::answerableFields; on a survey, its own
     * other pages and the fields the project shares). Only a comparison whose
     * every field is of ONE form is answered: the viewer may have saved the
     * field of another form, or of this page, to test the answer with.
     *
     * ARITHMETIC. Every [field] inside an arithmetic operand counts, as a
     * whole operand does: [a]+[off]>10 with [off] on another form mixes a
     * live and an off-page field. An off-page field is baked one at a time,
     * as the number it holds (deltaNumber), never as a partial result:
     * [off1]+[off2] worked out here would show the page a value no field
     * holds. A comparison settled here that passes the digit limit settles
     * to $mixed, as the page reads it (QRID_whenArithCompare).
     *
     * An arithmetic comparison settled here pays out of $charge, as the audit
     * does, and a payment refused settles it as the digit limit does. Its
     * outcome depends on the values alone, not on the role, the text mode or
     * $mixed, so it is kept in $arithMemo: the caller folds one condition
     * once per role and text mode (five times) and works its arithmetic out
     * once (red team 2026-11-25, S6).
     */
    public static function fold(array $ast, array $values, array $liveFields, array $disclosable = [], &$frozen = false, array $unresolved = [], array &$blocked = [], array &$snapshot = [], $blank = self::BLANK_PASSES, $caseSensitive = false, array $numbers = [], array $codes = [], $mixed = false, ?callable $charge = null, array &$arithMemo = [], array $answerable = [])
    {
        if (self::qualifiedRefs($ast)) throw new \LogicException('Resolve extended references before folding.');
        switch ($ast[0]) {
            case 'or':
            case 'and':
                $out = [];
                foreach ($ast[1] as $c) $out[] = self::fold($c, $values, $liveFields, $disclosable, $frozen, $unresolved, $blocked, $snapshot, $blank, $caseSensitive, $numbers, $codes, $mixed, $charge, $arithMemo, $answerable);
                return [$ast[0], $out];
            case 'not':
                // Flipped exactly as evaluate() flips it, so a comparison
                // settled into a ['const', b] here sits under the same number
                // of "not"s as the live one it replaced and agrees with it.
                // $mixed flips with it (AST-7).
                return ['not', self::fold($ast[1], $values, $liveFields, $disclosable, $frozen, $unresolved, $blocked, $snapshot, !$blank, $caseSensitive, $numbers, $codes, !$mixed, $charge, $arithMemo, $answerable)];
            case 'cmp':
                $arith = $ast[2][0] === 'arith' || $ast[3][0] === 'arith';
                $refs = 0;
                $live = 0;
                $offPage = [];                       // operand slots (2|3) needing the server
                $offFields = [];                     // the off-page fields, inside arithmetic too
                $thisBlocked = false;                // per-COMPARISON, never tree-wide
                foreach ([2, 3] as $slot) {
                    // every [field] of the operand: one inside arithmetic too
                    foreach (self::leaves($ast[$slot]) as $op) {
                        if ($op[0] !== 'ref') continue;
                        $refs++;
                        // UNRESOLVED (1.6.0): the caller could not actually read this
                        // field — off-event, on another repeating instrument, or the
                        // read failed. Evaluating it would compare against a '' we
                        // never saw, so this comparison is settled to a constant AND
                        // the rule is frozen, whichever side the field is on.
                        if (isset($unresolved[$op[1]])) {
                            $blocked[$op[1]] = $unresolved[$op[1]];
                            $frozen = true;
                            $thisBlocked = true;
                        }
                        if (isset($liveFields[$op[1]])) $live++;
                        else { $offPage[$slot] = $slot; $offFields[] = $op[1]; }
                    }
                }
                // An unresolvable operand poisons only ITS OWN comparison; sibling
                // terms of the same and/or still fold on their own merits. The
                // constant is false so the rule cannot silently "pass" on data we
                // never read — the rule is deferred anyway, so the client ignores
                // this value and only the audit's own guard consumes it.
                if ($thisBlocked) return ['const', false];
                // all references readable in the browser -> keep it live
                if ($refs > 0 && $refs === $live) return $ast;
                // MIXED, and every off-page field is one this viewer may read ->
                // bake those in as literals and keep the comparison live.
                if ($live > 0 && $offPage) {
                    $ok = true;
                    foreach ($offFields as $f) {
                        if (!isset($disclosable[$f])) { $ok = false; break; }
                    }
                    if ($ok) {
                        // An off-page Missing Data Code gives the comparison no
                        // answer whatever the live side holds (AST-10); a baked
                        // literal would lose that it was a code. In arithmetic
                        // a code in any field has no answer, whatever the operator.
                        // Only the off-page fields: a live field saved as a code is
                        // read again on the page as the person types (RT-P6).
                        $offSet = array_fill_keys($offFields, true);
                        if ($codes && ($arith ? self::arithCodeCompared($ast, $values, $codes, $offSet) : self::codeCompared($ast, $values, $codes, $offSet))) {
                            foreach ($offFields as $f) $snapshot[$f] = true;
                            return ['const', $blank];
                        }
                        if ($arith) {
                            // one field at a time, never a partial result
                            foreach ($offFields as $f) $snapshot[$f] = true;
                            $bake = function ($op) use ($liveFields, $values, $numbers) {
                                return $op[0] === 'ref' && !isset($liveFields[$op[1]]) ? ['lit', self::arithBaked($op, $values, $numbers)] : $op;
                            };
                            foreach ([2, 3] as $slot) $ast[$slot] = self::mapOperands($ast[$slot], $bake);
                            return $ast;
                        }
                        foreach ($offPage as $slot) {
                            $snapshot[$ast[$slot][1]] = true;   // read once, at render
                            // baked as the number it holds (12,5 as 12.5): the
                            // browser compares a literal as written. An exact
                            // = or <> reads it as typed (AST-8).
                            $ast[$slot] = ['lit', self::operandValue($ast[$slot], $values, self::exactEquality($ast[1], $caseSensitive) ? [] : $numbers)];
                        }
                        return $ast;
                    }
                    $frozen = true;   // a live side existed but had to be given up
                    return ['const', $blank];   // no saved value chooses it (RT-S1)
                }
                // No field of it is on this page. The answer itself is kept
                // from a viewer who may not read every field of it, also for
                // a comparison with a fixed value (ASSERT-2). Fields whose
                // answer may be told ($answerable) are one form's, or there
                // is none: a field of another form is a side the viewer may
                // choose, as a live one is (ASSERT-1).
                $told = null;   // '' for fields the viewer may read, else the one form
                foreach ($offFields as $f) {
                    $of = isset($disclosable[$f]) ? '' : (isset($answerable[$f]) ? (string) $answerable[$f] : null);
                    if ($of === null || ($told !== null && $of !== $told)) {
                        $frozen = true;
                        return ['const', $blank];
                    }
                    $told = $of;
                }
                // Otherwise the browser could never resolve it: settle it here.
                //
                // The constant that comes back is a SNAPSHOT — every operand was
                // read on the SERVER when the page was built. Shipping it bare
                // said "this is simply true/false", so a rule with a fully
                // off-page condition (`[b_open]='1'`, every ref on another form)
                // kept its configured HARD block and enforced a verdict that went
                // stale the instant anyone edited the other form in another tab:
                // a stale false hard-blocked a valid save, a stale true silently
                // accepted an invalid one, and a stale gate switched an unrelated
                // rule on or off (H-01). Name the fields instead, so the caller
                // can downgrade the rule to advisory and tell the user to reload.
                //
                // Only when a reference is actually involved: a literal-only
                // comparison ('1'='1') has no record value behind it and can
                // never go stale.
                if ($refs > 0 && $live === 0) {
                    foreach ([2, 3] as $slot) {
                        foreach (self::leaves($ast[$slot]) as $op) if ($op[0] === 'ref') $snapshot[$op[1]] = true;
                    }
                }
                // Arithmetic as evaluate() works it out, once for every fold of
                // the comparison. A number past the digit limit, or a payment
                // refused, reads on the page as $mixed (QRID_whenArithCompare);
                // the audit reports it as a rule problem. A comparison without
                // arithmetic has no limit.
                if ($arith) {
                    $key = serialize($ast);
                    if (!array_key_exists($key, $arithMemo)) $arithMemo[$key] = self::arithCompare($ast, $values, $numbers, $codes, $charge);
                    $r = $arithMemo[$key];
                    return ['const', $r === 'limit' ? $mixed : ($r === null ? $blank : $r)];
                }
                return ['const', self::evaluate($ast, $values, $blank, $caseSensitive, $numbers, $codes, $mixed)];
            case 'const':
                return $ast;   // already folded
        }
        // A node of a kind fold() was not taught could carry an off-page
        // field to the browser unfolded: it throws instead (children()).
        self::children($ast);
        throw new \DomainException('A condition node of kind "' . $ast[0] . '" cannot be folded.');
    }

    /**
     * The comparison operators a parsed condition uses, as op => true
     * ("!=" is "<>"). A rule option that changes only some of them can then
     * be refused where it changes nothing ("exact", AST-8).
     */
    public static function comparisonOps(array $ast)
    {
        if ($ast[0] === 'cmp') return [$ast[1] => true];
        $out = [];
        foreach (self::children($ast) as $c) $out += self::comparisonOps($c);
        return $out;
    }

    /**
     * Whether the comparison $cmp is ordered (< > <= >=) and a plain [field]
     * operand holds one of $codes, so it has no answer (AST-10). A live
     * comparison on the page asks the same (QRID_whenCodeCompared). $only
     * (field => true), when given, limits the question to those fields.
     */
    private static function codeCompared(array $cmp, array $values, array $codes, $only = null)
    {
        if (!isset(self::ORDERED_OPS[$cmp[1]])) return false;
        foreach ([2, 3] as $slot) {
            $op = $cmp[$slot];
            if ($op[0] === 'ref' && $op[2] === null && ($only === null || isset($only[$op[1]])) && isset($values[$op[1]]) && self::isMissingCode($values[$op[1]], $codes)) return true;
        }
        return false;
    }

    /** Whether $value, trimmed as trim() trims, is one of $codes (code => true). Twin: QRID_codeIn. */
    public static function isMissingCode($value, array $codes)
    {
        return $codes && is_scalar($value) && isset($codes[trim((string) $value)]);
    }

    /**
     * Dictionary-dependent reference checks, shared by every configuration
     * channel that has the data dictionary at hand. $types is field => REDCap
     * field type; $choicesByField is checkboxField => [codes] (absent field =
     * codes unknown, membership not checked). Returns full-sentence error
     * strings, [] when sound. $key names the rule key the condition came
     * from ("when", "assert", ...), so the message names it.
     */
    public static function checkRefs(array $ast, array $types, array $choicesByField, $key = 'when')
    {
        $label = 'the "' . $key . '" condition';
        $errors = [];
        $refs = self::referencedFields($ast);
        foreach (self::qualifiedRefs($ast) as $q) if ($q[0] === 'qref') $refs[] = [$q[1], $q[2]];
        foreach ($refs as $ref) {
            $f = $ref[0];
            $code = $ref[1];
            if (!array_key_exists($f, $types)) {
                // [form_complete] is the status REDCap keeps for each form. It
                // is in no data dictionary, so the plain refusal sent the
                // designer looking for a typing mistake (AST-4).
                $errors[] = $label . ' references "[' . $f . ']", which is not a field in this project.'
                    . (substr($f, -9) === '_complete' && strlen($f) > 9
                        ? ' If it is the status of the form "' . substr($f, 0, -9) . '" (its "Complete?" box), a condition cannot read a form status: '
                            . 'compare a field of that form instead.'
                        : '');
                continue;
            }
            $type = (string) $types[$f];
            if ($type === 'file' || $type === 'descriptive') {
                $errors[] = $label . ' cannot reference "[' . $f . ']" — file and descriptive fields have no comparable value.';
                continue;
            }
            if ($type === 'checkbox') {
                $codes = (isset($choicesByField[$f]) && is_array($choicesByField[$f])) ? $choicesByField[$f] : [];
                if ($code === null) {
                    $errors[] = 'in ' . $label . ', "[' . $f . ']" is a checkbox — reference one option as ['
                        . $f . '(code)]' . ($codes ? '; its codes are: ' . implode(', ', $codes) . '.' : '.');
                } elseif ($codes && !in_array((string) $code, array_map('strval', $codes), true)) {
                    $errors[] = 'in ' . $label . ', checkbox "' . $f . '" has no choice code "' . $code
                        . '" — its codes are: ' . implode(', ', $codes) . '.';
                }
                continue;
            }
            if ($code !== null) {
                $errors[] = 'in ' . $label . ', "[' . $f . '(' . $code . ')]": only checkbox fields take a (code).';
            }
        }
        return $errors;
    }

    /**
     * Choice codes of a REDCap select_choices_or_calculations string
     * ("1, Yes | 2, No" => ['1', '2']). A part without a comma is taken whole;
     * empty parts are skipped. Callers should only feed this checkbox rows —
     * for calc fields the column holds an equation, not choices.
     */
    public static function parseChoiceCodes($raw)
    {
        if (!is_string($raw) || trim($raw) === '') return [];
        $codes = [];
        foreach (explode('|', $raw) as $part) {
            $comma = strpos($part, ',');
            $code = trim($comma === false ? $part : substr($part, 0, $comma));
            if ($code !== '') $codes[] = $code;
        }
        return $codes;
    }

    /** Stable, collision-free key. Qualified checkbox values are scalar at this seam. */
    public static function refKey(array $ref)
    {
        if ($ref[0] === 'binding') return '{' . $ref[1] . '}';
        if ($ref[0] !== 'qref') throw new \InvalidArgumentException('Expected an extended reference.');
        return ($ref[3] === null ? '' : '[' . $ref[3] . ']') . '[' . $ref[1]
            . ($ref[2] === null ? '' : '(' . $ref[2] . ')') . ']'
            . ($ref[4] === null ? '' : '[' . $ref[4] . ']');
    }

    /** Extended operands only; plain reference collection remains unchanged. */
    public static function qualifiedRefs(array $ast)
    {
        $out = [];
        foreach (self::leaves($ast) as $ref) {
            if ($ref[0] === 'qref' || $ref[0] === 'binding') $out[self::refKey($ref)] = $ref;
        }
        return array_values($out);
    }

    /** Parse a complete reference token, not a substring substitution in quoted text. */
    private static function qualifiedToken($text)
    {
        $error = ['error' => 'has an invalid event, instance, field, or binding reference.'];
        if ($text[0] === '{') {
            if (!preg_match('/^\{([A-Za-z][A-Za-z0-9_]*)\}/', $text, $m)) return $error;
            return ['node' => ['binding', self::lower($m[1])], 'length' => strlen($m[0])];
        }
        if (!preg_match('/^(?:\[[^\[\]]*\])+/', $text, $m)) return $error;
        preg_match_all('/\[([^\[\]]*)\]/', $m[0], $groups);
        $g = $groups[1]; $n = count($g);
        if ($n > 3) return $error;
        $isInstance = function ($v) {
            return preg_match('/^[1-9][0-9]*$/D', $v) || in_array(self::lower($v),
                ['current-instance','previous-instance','next-instance','first-instance','last-instance','any-instance','all-instances'], true);
        };
        $event = null; $instance = null; $field = $g[0];
        if ($n === 2) {
            if ($isInstance($g[1])) $instance = self::lower($g[1]);
            else { $event = self::lower($g[0]); $field = $g[1]; }
        } elseif ($n === 3) {
            $event = self::lower($g[0]); $field = $g[1]; $instance = self::lower($g[2]);
            if (!$isInstance($instance)) return $error;
        }
        if ($event !== null && !preg_match('/^[a-z0-9_]+$/D', $event)
            && !in_array($event, ['event-name','previous-event-name','next-event-name','first-event-name','last-event-name'], true)) return $error;
        if (!preg_match('/^([A-Za-z][A-Za-z0-9_]*)(?:\(([A-Za-z0-9._-]+)\))?$/D', $field, $f)) return $error;
        $node = ['ref', self::lower($f[1]), isset($f[2]) ? $f[2] : null];
        if ($n > 1) $node = ['qref', $node[1], $node[2], $event, $instance];
        return ['node' => $node, 'length' => strlen($m[0])];
    }

    // -- internals ------------------------------------------------------------

    /**
     * ASCII lowercasing for names and keywords. strtolower() follows
     * setlocale() before PHP 8.2: under a Turkish LC_CTYPE it turns "I" into a
     * dotless i, so [ID] named a field that does not exist. The browser twin
     * only ever sees ASCII here (the expression is printable ASCII by rule).
     */
    private static function lower($text)
    {
        return strtr($text, self::ASCII_UPPER, self::ASCII_LOWER);
    }

    private static function err($msg)
    {
        return ['ok' => false, 'error' => $msg];
    }

    /**
     * Tokenize a normalized expression. Returns ['tokens'=>[...]] or
     * ['error'=>string]. Tokens: ['ref', field, codeOrNull] | ['lit', string]
     * | ['op', op] | ['kw', and|or|not] | ['by', unit] | ['('] | [')'].
     *
     * $tokens and $ends, when asked for, also hold what was read before an
     * error: the tokens, and for each the offset just past it in $s. A token
     * refused after it was read (the reference past MAX_REFS) has no end.
     */
    private static function lex($s, array $opts = [], &$tokens = null, &$ends = null)
    {
        $tokens = [];
        $ends = [];
        $n = strlen($s);
        $refs = 0;
        $i = 0;
        $arith = !empty($opts['arith']);
        while ($i < $n) {
            // every branch below moves $i past the token it pushes before it loops
            if (count($ends) < count($tokens)) $ends[] = $i;
            $ch = $s[$i];
            if ($ch === ' ') { $i++; continue; }
            if (!empty($opts['qualified']) && ($ch === '[' || $ch === '{')) {
                $q = self::qualifiedToken(substr($s, $i));
                if (isset($q['error'])) return $q;
                $tokens[] = $q['node'];
                $i += $q['length'];
                if (++$refs > self::MAX_REFS) return ['error' => 'uses more than ' . self::MAX_REFS . ' field references.'];
                continue;
            }
            if ($ch === '[') {
                if (!preg_match('/^\[([A-Za-z][A-Za-z0-9_]*)(\(([A-Za-z0-9._-]+)\))?\]/', substr($s, $i), $m)) {
                    return ['error' => 'may only use plain [field] or [field(code)] references — '
                        . 'no [event][field] prefixes, smart variables, or empty brackets.'];
                }
                $i += strlen($m[0]);
                if ($i < $n && $s[$i] === '[') {
                    return ['error' => 'may only use plain [field] or [field(code)] references — '
                        . 'no [event][field] prefixes, smart variables, or empty brackets. '
                        . 'To read another event or instance in "assert" or "when", enable event and instance references in the project settings.'];
                }
                $refs++;
                if ($refs > self::MAX_REFS) {
                    return ['error' => 'uses more than ' . self::MAX_REFS . ' field references.'];
                }
                $tokens[] = ['ref', self::lower($m[1]), (isset($m[3]) && $m[3] !== '') ? $m[3] : null];
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $end = strpos($s, $ch, $i + 1);
                if ($end === false) return ['error' => 'has an unterminated quoted string.'];
                // REDCap piping ('[b]') is not supported: a quoted field reference
                // would be compared as the text "[b]", so it is refused instead.
                if (preg_match('/\[[A-Za-z][A-Za-z0-9_]*(?:\([A-Za-z0-9._-]*\))?\]/', substr($s, $i + 1, $end - $i - 1), $pm)) {
                    return ['error' => 'puts the field reference ' . $pm[0] . ' inside quotes: piping is not supported, so write '
                        . $pm[0] . ' without quotes to compare with that field.'];
                }
                // with arithmetic, a quoted literal is marked: it is text, which arithmetic refuses
                $tokens[] = $arith ? ['lit', substr($s, $i + 1, $end - $i - 1), 'quoted'] : ['lit', substr($s, $i + 1, $end - $i - 1)];
                $i = $end + 1;
                continue;
            }
            if ($ch === '-' || ctype_digit($ch)) {
                // A "-" right after an operand subtracts. Every new token was a
                // parse error before, so no condition that parsed changes meaning:
                // [a]=-5 still reads -5.
                if ($arith && $ch === '-' && self::endsOperand($tokens)) { $tokens[] = ['ar', '-']; $i++; continue; }
                if (preg_match('/^-?[0-9]+(\.[0-9]+)?/', substr($s, $i), $m)) {
                    $tokens[] = ['lit', $m[0]]; // numbers are literals; numeric-ness is decided at compare time
                    $i += strlen($m[0]);
                    continue;
                }
                if ($arith && $ch === '-') { $tokens[] = ['neg']; $i++; continue; }
                return ['error' => 'contains an unexpected character "' . $ch . '".'];
            }
            if ($arith && ($ch === '+' || $ch === '*' || $ch === '/')) { $tokens[] = ['ar', $ch]; $i++; continue; }
            $two = substr($s, $i, 2);
            if ($two === '<>' || $two === '<=' || $two === '>=') { $tokens[] = ['op', $two]; $i += 2; continue; }
            if ($two === '!=') { $tokens[] = ['op', '<>']; $i += 2; continue; } // canonicalized
            if ($ch === '=') { $tokens[] = ['op', '=']; $i++; continue; }
            if ($ch === '<' || $ch === '>') { $tokens[] = ['op', $ch]; $i++; continue; }
            if ($ch === '(') { $tokens[] = ['(']; $i++; continue; }
            if ($ch === ')') { $tokens[] = [')']; $i++; continue; }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($s, $i), $m)) {
                $w = self::lower($m[0]);
                $i += strlen($m[0]);
                if ($w === 'and' || $w === 'or' || $w === 'not') { $tokens[] = ['kw', $w]; continue; }
                // "by day" is one token; "by" and any other word is none, so a
                // bare annotation value still ends before a note such as "by hand".
                if ($w === 'by' && preg_match('/^ +([A-Za-z]+)(?![A-Za-z0-9_])/', substr($s, $i), $m)
                    && isset(self::WHEN_UNITS[self::lower($m[1])])) {
                    $tokens[] = ['by', self::lower($m[1])];
                    $i += strlen($m[0]);
                    continue;
                }
                $j = $i;
                while ($j < $n && $s[$j] === ' ') $j++;
                if ($j < $n && $s[$j] === '(') {
                    if ($arith && $w === 'abs') { $tokens[] = ['fn', 'abs']; continue; }
                    if ($arith && in_array($w, self::DATE_FUNCTIONS, true)) {
                        return ['error' => 'uses the function "' . $m[0] . '(...)": arithmetic in a condition does not work with dates. '
                            . 'Check a date against another date with @UVWINDOW.'];
                    }
                    if ($arith) {
                        return ['error' => 'uses the function "' . $m[0] . '(...)", which is not supported — arithmetic in a condition '
                            . 'takes + - * /, parentheses and abs() only.'];
                    }
                    return ['error' => 'uses the function "' . $m[0] . '(...)", which is not supported — only '
                        . '[field] or [field(code)] comparisons combined with and/or/not and parentheses.'];
                }
                if ($w === 'by') {
                    return ['error' => 'has "by" without a unit it knows — after a comparison of two dates or times, write by year, '
                        . 'by month, by day, by hour, by minute or by second.'];
                }
                return ['error' => 'contains the bare word "' . $m[0] . '" — field references are written '
                    . 'in [brackets], text values in quotes.'];
            }
            // REDCap logic spells these and/or/not; name the word to write instead
            if ($ch === '&' || $ch === '|') {
                $sym = ($i + 1 < $n && $s[$i + 1] === $ch) ? $ch . $ch : $ch;
                return ['error' => 'uses "' . $sym . '" — write "' . ($ch === '&' ? 'and' : 'or') . '" instead.'];
            }
            if ($ch === '!') return ['error' => 'uses "!" — write "not" instead, or "<>" for "not equal".'];
            return ['error' => 'contains an unexpected character "' . $ch . '".'];
        }
        if (count($ends) < count($tokens)) $ends[] = $i;
        return ['tokens' => $tokens];
    }

    /** REDCap's date functions: with arithmetic on, their refusal points to @UVWINDOW. */
    const DATE_FUNCTIONS = ['datediff', 'year', 'month', 'day', 'today', 'now', 'adddays', 'addhours', 'addminutes'];

    /** The most arithmetic operations (+ - * /, a unary minus, abs) one condition may hold. Twin: QRID_WHEN_MAX_ARITH_OPS. */
    const MAX_ARITH_OPS = 32;

    /** Whether the last token ends an operand, so a "-" after it subtracts. Twin: QRID_whenEndsOperand. */
    private static function endsOperand(array $tokens)
    {
        if (!$tokens) return false;
        $k = $tokens[count($tokens) - 1][0];
        return $k === 'ref' || $k === 'qref' || $k === 'binding' || $k === 'lit' || $k === ')';
    }

    /**
     * Where each "(" of $tokens closes: [index of "(" => index of its ")"],
     * one stack pass. A "(" that is not closed has no entry. The parser asks it
     * whether a bracket holds an operand ("([a]+[b])*2") or a condition
     * ("([a]=1 or [b]=1)"): the token after its ")" says, so each bracket is
     * read once. Twin: QRID_whenBrackets.
     */
    private static function bracketMatches(array $tokens)
    {
        $open = [];
        $out = [];
        foreach ($tokens as $i => $t) {
            if ($t[0] === '(') $open[] = $i;
            elseif ($t[0] === ')' && $open) $out[array_pop($open)] = $i;
        }
        return $out;
    }

    /** The state the parser walks: the tokens, where it is, and with arithmetic the bracket matches and the operations counted. */
    private static function parserState(array $tokens, $arith)
    {
        return $arith ? ['t' => $tokens, 'p' => 0, 'arith' => true, 'm' => self::bracketMatches($tokens), 'ops' => 0]
                      : ['t' => $tokens, 'p' => 0];
    }

    /** or := and ( OR and )*  — returns ['node'=>...] or ['error'=>...]. */
    private static function parseOr(array &$st, $depth)
    {
        $r = self::parseAnd($st, $depth);
        if (isset($r['error'])) return $r;
        $children = [$r['node']];
        while (self::peekKw($st, 'or')) {
            $st['p']++;
            $r = self::parseAnd($st, $depth);
            if (isset($r['error'])) return $r;
            $children[] = $r['node'];
        }
        return ['node' => count($children) === 1 ? $children[0] : ['or', $children]];
    }

    /** and := not ( AND not )* */
    private static function parseAnd(array &$st, $depth)
    {
        $r = self::parseNot($st, $depth);
        if (isset($r['error'])) return $r;
        $children = [$r['node']];
        while (self::peekKw($st, 'and')) {
            $st['p']++;
            $r = self::parseNot($st, $depth);
            if (isset($r['error'])) return $r;
            $children[] = $r['node'];
        }
        return ['node' => count($children) === 1 ? $children[0] : ['and', $children]];
    }

    /** not := NOT not | primary — "not" adds a nesting level. */
    private static function parseNot(array &$st, $depth)
    {
        if (self::peekKw($st, 'not')) {
            if ($depth + 1 > self::MAX_DEPTH) {
                return ['error' => 'is nested more than ' . self::MAX_DEPTH . ' levels deep.'];
            }
            $st['p']++;
            $r = self::parseNot($st, $depth + 1);
            if (isset($r['error'])) return $r;
            return ['node' => ['not', $r['node']]];
        }
        return self::parsePrimary($st, $depth);
    }

    /** primary := '(' or ')' | comparison — parentheses add a nesting level. */
    private static function parsePrimary(array &$st, $depth)
    {
        $t = self::peek($st);
        if ($t !== null && $t[0] === '(') {
            // With arithmetic, a bracket followed by an arithmetic or a comparison
            // operator holds an operand: ([a]+[b])*2>[c].
            if (!empty($st['arith']) && isset($st['m'][$st['p']])) {
                $after = isset($st['t'][$st['m'][$st['p']] + 1]) ? $st['t'][$st['m'][$st['p']] + 1] : null;
                if ($after !== null && ($after[0] === 'op' || $after[0] === 'ar')) return self::parseCmp($st, $depth);
            }
            if ($depth + 1 > self::MAX_DEPTH) {
                return ['error' => 'is nested more than ' . self::MAX_DEPTH . ' levels deep.'];
            }
            $st['p']++;
            $r = self::parseOr($st, $depth + 1);
            if (isset($r['error'])) return $r;
            $t = self::peek($st);
            if ($t === null || $t[0] !== ')') return ['error' => 'has an unbalanced parenthesis.'];
            $st['p']++;
            return $r;
        }
        return self::parseCmp($st, $depth);
    }

    /** comparison := operand op operand ['by' unit]; with arithmetic each operand is a sum (parseSum). */
    private static function parseCmp(array &$st, $depth = 0)
    {
        $arith = !empty($st['arith']);
        $lhs = $arith ? self::parseSum($st, $depth) : self::parseOperand($st);
        if (isset($lhs['error'])) return $lhs;
        $t = self::peek($st);
        if ($t === null || $t[0] !== 'op') {
            return ['error' => "must compare each [field] or value to something, e.g. [specimen_type]='2'."];
        }
        $op = $t[1];
        $st['p']++;
        $rhs = $arith ? self::parseSum($st, $depth) : self::parseOperand($st);
        if (isset($rhs['error'])) return $rhs;
        if ($arith) {
            $why = self::arithComparisonProblem($lhs['node'], $rhs['node']);
            if ($why !== null) return ['error' => $why];
        }
        $sets = 0;
        foreach ([$lhs['node'], $rhs['node']] as $operand) {
            if ($operand[0] === 'qref' && in_array($operand[4], ['any-instance','all-instances'], true)) $sets++;
        }
        if ($sets > 1) return ['error' => 'allows at most one collection operand per comparison.'];
        // [h]>[h] is always false and [h]=[h] always true: a rule built on it
        // never reads the value (AST-11). Twin: QRID_whenCmp.
        if ($lhs['node'][0] !== 'lit' && $lhs['node'] === $rhs['node']) {
            $n = $lhs['node'];
            $name = $n[0] === 'ref' ? '"[' . $n[1] . ($n[2] !== null ? '(' . $n[2] . ')' : '') . ']"' : (self::literalOnly($n) ? 'a value' : 'a reference');
            return ['error' => 'compares ' . $name . ' with itself, so the answer never depends on the value. '
                . 'Compare it with another field or a value.'];
        }
        $t = self::peek($st);
        if ($t === null || $t[0] !== 'by') return ['node' => ['cmp', $op, $lhs['node'], $rhs['node']]];
        if ($lhs['node'][0] === 'arith' || $rhs['node'][0] === 'arith') {
            return ['error' => 'has "by ' . $t[1] . '" after arithmetic — "by" names the part of two dates or times to compare, '
                . 'and arithmetic does not work with dates.'];
        }
        $st['p']++;
        return ['node' => ['cmp', $op, $lhs['node'], $rhs['node'], $t[1]]];
    }

    /** Two operators in a row that mean one, as other languages write it => the one to write. Twin: QRID_WHEN_OP_SLIPS. */
    const OP_SLIPS = ['==' => '=', '=<' => '<=', '=>' => '>='];

    /** operand := ref | string | number */
    private static function parseOperand(array &$st)
    {
        $t = self::peek($st);
        if ($t === null) {
            return ['error' => 'ends where a [field] or quoted value was expected.'];
        }
        if ($t[0] === 'qref' || $t[0] === 'binding') { $st['p']++; return ['node' => $t]; }
        if ($t[0] === 'ref') { $st['p']++; return ['node' => ['ref', $t[1], $t[2]]]; }
        if ($t[0] === 'lit') { $st['p']++; return ['node' => ['lit', $t[1]]]; }
        if ($t[0] === 'op' && $st['p'] > 0 && $st['t'][$st['p'] - 1][0] === 'op') {
            $two = $st['t'][$st['p'] - 1][1] . $t[1];
            if (isset(self::OP_SLIPS[$two])) return ['error' => 'uses "' . $two . '" — write "' . self::OP_SLIPS[$two] . '" instead.'];
        }
        $label = ($t[0] === 'op' || $t[0] === 'kw' || $t[0] === 'ar' || $t[0] === 'fn') ? $t[1] : ($t[0] === 'neg' ? '-' : $t[0]);
        return ['error' => 'has "' . $label . '" where a [field] or quoted value was expected.'];
    }

    // -- arithmetic (the parse option 'arith'): + - * / with the usual
    // precedence, left to right; a unary minus; brackets inside an operand;
    // abs(). Each returns ['node' => ..., 'quoted' => bool], quoted for a
    // literal written in quotes, which is text, or ['error' => ...]. An
    // operation is ['arith', op, [operands]], op one of + - * / neg abs.

    /** sum := term ( (+|-) term )* */
    private static function parseSum(array &$st, $depth)
    {
        $l = self::parseTerm($st, $depth);
        if (isset($l['error'])) return $l;
        while (($t = self::peek($st)) !== null && $t[0] === 'ar' && ($t[1] === '+' || $t[1] === '-')) {
            $st['p']++;
            $r = self::parseTerm($st, $depth);
            if (isset($r['error'])) return $r;
            $l = self::arithNode($st, $t[1], [$l, $r]);
            if (isset($l['error'])) return $l;
        }
        return $l;
    }

    /** term := unary ( (*|/) unary )* */
    private static function parseTerm(array &$st, $depth)
    {
        $l = self::parseUnary($st, $depth);
        if (isset($l['error'])) return $l;
        while (($t = self::peek($st)) !== null && $t[0] === 'ar' && ($t[1] === '*' || $t[1] === '/')) {
            $st['p']++;
            $r = self::parseUnary($st, $depth);
            if (isset($r['error'])) return $r;
            // quoted text is refused as text (arithNode), not as a zero (RT-P4)
            if ($t[1] === '/' && !$r['quoted'] && self::literalZero($r['node'])) {
                return ['error' => 'divides by zero: no value can be worked out from "/ 0".'];
            }
            $l = self::arithNode($st, $t[1], [$l, $r]);
            if (isset($l['error'])) return $l;
        }
        return $l;
    }

    /** unary := - unary | primary — a unary minus adds a nesting level. */
    private static function parseUnary(array &$st, $depth)
    {
        $t = self::peek($st);
        if ($t !== null && $t[0] === 'neg') {
            if ($depth + 1 > self::MAX_DEPTH) return ['error' => 'is nested more than ' . self::MAX_DEPTH . ' levels deep.'];
            $st['p']++;
            $x = self::parseUnary($st, $depth + 1);
            if (isset($x['error'])) return $x;
            // A minus over a number is that number: "- 5" reads as "-5", so
            // one number written two ways gives one verdict (RT-P7).
            if ($x['node'][0] === 'lit' && !$x['quoted'] && preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $x['node'][1])) {
                $v = $x['node'][1];
                return ['node' => ['lit', $v[0] === '-' ? substr($v, 1) : '-' . $v], 'quoted' => false];
            }
            return self::arithNode($st, 'neg', [$x]);
        }
        return self::parseArithPrimary($st, $depth);
    }

    /** primary := ( sum ) | abs( sum ) | operand — a bracket and abs add a nesting level. */
    private static function parseArithPrimary(array &$st, $depth)
    {
        $t = self::peek($st);
        $fn = $t !== null && $t[0] === 'fn';
        if ($fn || ($t !== null && $t[0] === '(')) {
            if ($depth + 1 > self::MAX_DEPTH) return ['error' => 'is nested more than ' . self::MAX_DEPTH . ' levels deep.'];
            $st['p']++;
            if ($fn) {
                $o = self::peek($st);
                if ($o === null || $o[0] !== '(') return ['error' => 'has "' . $t[1] . '" without its "(".'];
                $st['p']++;
            }
            $x = self::parseSum($st, $depth + 1);
            if (isset($x['error'])) return $x;
            $c = self::peek($st);
            if ($c === null || $c[0] !== ')') return ['error' => 'has an unbalanced parenthesis.'];
            $st['p']++;
            return $fn ? self::arithNode($st, 'abs', [$x]) : ['node' => $x['node'], 'quoted' => $x['quoted']];
        }
        $o = self::parseOperand($st);
        if (isset($o['error'])) return $o;
        return ['node' => $o['node'], 'quoted' => $t[0] === 'lit' && isset($t[2])];
    }

    /** One operation over the parsed operands $kids, each checked (arithOperandProblem) and counted against MAX_ARITH_OPS. */
    private static function arithNode(array &$st, $op, array $kids)
    {
        $nodes = [];
        foreach ($kids as $k) {
            $why = self::arithOperandProblem($k['node'], $k['quoted']);
            if ($why !== null) return ['error' => $why];
            $nodes[] = $k['node'];
        }
        if (++$st['ops'] > self::MAX_ARITH_OPS) return ['error' => 'uses more than ' . self::MAX_ARITH_OPS . ' arithmetic operations.'];
        return ['node' => ['arith', $op, $nodes], 'quoted' => false];
    }

    /** Whether $n holds no field: every leaf is a literal. */
    private static function literalOnly(array $n)
    {
        foreach (self::leaves($n) as $leaf) {
            if ($leaf[0] !== 'lit') return false;
        }
        return true;
    }

    /**
     * Whether $n is zero by its literals alone, what "/" may never divide by:
     * "0", "-0", "(1-1)", "abs(0)", "(0*5)" (RT-P5). A divisor with a field in
     * it is worked out when the condition is.
     */
    private static function literalZero(array $n)
    {
        if (!self::literalOnly($n)) return false;
        $v = self::arithValue($n, [], [], [], null);
        return $v['state'] === 'ok' && self::decCmp($v['numerator'], '0') === 0;
    }

    /** Why $n cannot be an operand of arithmetic: text in quotes, or a set of entries. Null when it can. */
    private static function arithOperandProblem(array $n, $quoted)
    {
        if ($n[0] === 'lit' && $quoted) {
            $v = trim($n[1], " \t\r\n");
            return 'puts the text \'' . $n[1] . '\' in arithmetic — arithmetic takes numbers and fields, so write '
                . (preg_match(self::NUM_RE, $v) ? 'the number without quotes: ' . $v . '.' : 'a number or a [field].');
        }
        if ($n[0] === 'qref' && in_array($n[4], ['any-instance', 'all-instances'], true)) {
            return 'puts the set of entries ' . self::refKey($n) . ' in arithmetic, which needs one value. '
                . 'Use a binding with an "aggregate" (sum, average, count) for a value worked out from them.';
        }
        return null;
    }

    /**
     * Why a comparison with arithmetic on one side cannot answer: the other
     * side is text, or a set of entries. Null when it can, or when neither
     * side is arithmetic.
     */
    private static function arithComparisonProblem(array $a, array $b)
    {
        if ($a[0] !== 'arith' && $b[0] !== 'arith') return null;
        foreach ([$a, $b] as $side) {
            if ($side[0] === 'lit' && !preg_match(self::NUM_RE, trim($side[1], " \t\r\n"))) {
                return 'compares arithmetic with the text \'' . $side[1] . '\' — arithmetic gives a number, so compare it with '
                    . 'a number or a [field].';
            }
            if ($side[0] === 'qref' && in_array($side[4], ['any-instance', 'all-instances'], true)) {
                return 'compares arithmetic with the set of entries ' . self::refKey($side) . ', which needs one value. '
                    . 'Use a binding with an "aggregate" (sum, average, count) for a value worked out from them.';
            }
        }
        return null;
    }

    private static function peek(array $st)
    {
        return isset($st['t'][$st['p']]) ? $st['t'][$st['p']] : null;
    }

    private static function peekKw(array $st, $kw)
    {
        $t = self::peek($st);
        return $t !== null && $t[0] === 'kw' && $t[1] === $kw;
    }

    /** Resolve one operand against the value map (see evaluate()). */
    private static function operandValue(array $op, array $values, array $numbers = [])
    {
        // Read as a [field] below, any other kind would be the value of a
        // field named after its second element.
        if (!self::isLeafOperand($op)) {
            self::children($op);
            throw new \DomainException('An operand of kind "' . $op[0] . '" has no single value.');
        }
        if ($op[0] === 'lit') return $op[1];
        if ($op[0] === 'qref' || $op[0] === 'binding') {
            $key = self::refKey($op);
            if (!array_key_exists($key, $values) || !is_scalar($values[$key])) {
                throw new \UnexpectedValueException('Unresolved extended reference.');
            }
            $v = (string) $values[$key];
            return ($op[0] === 'qref' && $op[2] === null) ? self::numberValue($v, $op[1], $numbers) : $v;
        }
        $f = $op[1];
        $code = $op[2];
        $v = isset($values[$f]) ? $values[$f] : null;
        if ($code !== null) {
            if (is_array($v)) return (isset($v[$code]) && (string) $v[$code] === '1') ? '1' : '0';
            return '0';
        }
        if ($v === null || is_array($v)) return ''; // checkbox without (code) never reaches here via config gates
        return self::numberValue((string) $v, $f, $numbers);
    }

    /**
     * The value of $field as a condition reads it: a field that holds numbers
     * ($numbers names its decimal mark) as the number, written as NUM_RE
     * (normalizeNumber), and anything else, or a value that is not a number,
     * unchanged. Twin: QRID_numberValue.
     */
    public static function numberValue($value, $field, array $numbers)
    {
        if (!isset($numbers[$field])) return $value;
        $n = self::normalizeNumber($value, $numbers[$field] === 'comma');
        return ($n === null || $n === '') ? $value : $n;
    }

    /**
     * The decimal mark of a field that holds numbers, from its REDCap field
     * type and validation: 'point' for a calc, a slider, or a Text field
     * validated as an integer or a number; 'comma' for the *_comma_decimal
     * validations; null for anything else (text). One source for conditions,
     * lookups and the scan. Twin of the server's page map (numberMarks).
     */
    public static function numberMark($type, $validation)
    {
        $type = (string) $type;
        if ($type === 'calc' || $type === 'slider') return 'point';
        if ($type !== 'text') return null;
        $v = strtolower(trim((string) $validation));
        if (preg_match('/^(?:int|integer|float|number(?:_[1-9]dp)?)$/', $v)) return 'point';
        if (preg_match('/^number(?:_[1-9]dp)?_comma_decimal$/', $v)) return 'comma';
        return null;
    }

    /**
     * Exact decimal comparison of two NUM_RE-shaped strings: -1, 0 or 1.
     *
     * Pure string work — no float, no bcmath, no BigInt — because casting to
     * IEEE-754 silently merged distinct values above 2^53: `9007199254740992`
     * and `9007199254740993` compared EQUAL in both runtimes, so the documented
     * `@UVASSERT="[id]=[id_confirm]"` recipe accepted two different identifiers
     * (H-03). Long decimal fractions lost precision the same way. The twin is
     * QRID_whenDecCmp in js/engine.js; tests/when_fixture.json pins both.
     *
     * Documented equivalences that MUST survive: '02' = '2', '2.50' = '2.5',
     * '.5' = '0.5', '-0' = '0'.
     */
    private static function decCmp($a, $b)
    {
        $sa = 1; $sb = 1;
        if ($a !== '' && ($a[0] === '-' || $a[0] === '+')) { $sa = ($a[0] === '-') ? -1 : 1; $a = substr($a, 1); }
        if ($b !== '' && ($b[0] === '-' || $b[0] === '+')) { $sb = ($b[0] === '-') ? -1 : 1; $b = substr($b, 1); }

        $pa = explode('.', $a, 2); $pb = explode('.', $b, 2);
        $ia = ltrim($pa[0], '0'); $ib = ltrim($pb[0], '0');
        $fa = isset($pa[1]) ? rtrim($pa[1], '0') : '';
        $fb = isset($pb[1]) ? rtrim($pb[1], '0') : '';

        // Zero is unsigned, so -0 == 0 and -0.0 == 0.
        $za = ($ia === '' && $fa === '');
        $zb = ($ib === '' && $fb === '');
        if ($za && $zb) return 0;
        if ($za) return $sb > 0 ? -1 : 1;
        if ($zb) return $sa > 0 ? 1 : -1;
        if ($sa !== $sb) return $sa > 0 ? 1 : -1;

        // Same sign: compare magnitudes, then apply the sign once.
        $mag = 0;
        if (strlen($ia) !== strlen($ib)) {
            $mag = (strlen($ia) > strlen($ib)) ? 1 : -1;
        } elseif ($ia !== $ib) {
            $mag = ($ia > $ib) ? 1 : -1;         // equal length => lexicographic is numeric
        } else {
            $n = max(strlen($fa), strlen($fb));
            $fa = str_pad($fa, $n, '0');
            $fb = str_pad($fb, $n, '0');
            if ($fa !== $fb) $mag = ($fa > $fb) ? 1 : -1;
        }
        return $sa > 0 ? $mag : -$mag;
    }

    /** Exact decimal comparison of two NUM_RE-shaped strings (-1, 0, 1). The public face of decCmp. */
    public static function numCompare($a, $b)
    {
        return self::decCmp((string) $a, (string) $b);
    }

    /**
     * A typed or saved number as a NUM_RE string, or null when it is not one.
     * Whitespace is trimmed. With $decimalComma (REDCap's *_comma_decimal
     * validations) one comma is the decimal mark, so "17,5" reads as 17.5; a
     * value saved with a point still reads. A number with an exponent
     * ("2.5E1", which REDCap's number validation accepts) is written out
     * digit for digit. Thousands separators and a lone sign or point are not
     * numbers. Blank is ''. The twin is QRID_rangeNumber in js/engine.js.
     */
    public static function normalizeNumber($value, $decimalComma = false)
    {
        $v = trim((string) $value, " \t\r\n");
        if ($v === '') return '';
        if ($decimalComma && substr_count($v, ',') === 1 && strpos($v, '.') === false) $v = str_replace(',', '.', $v);
        if (preg_match(self::NUM_RE, $v)) return $v;
        $p = self::exponentParts($v);
        if ($p === null) return null;
        // More than 70 places from the decimal point, a number is past every
        // limit (a limit is at most 64 characters written out), so it is
        // judged as 10^70 or 10^-71 with its sign: the same verdict, without
        // writing out a thousand digits for "1e1000".
        if ($p['digits'] !== '' && $p['point'] > 71) $p = ['sign' => $p['sign'], 'digits' => '1', 'point' => 71];
        elseif ($p['digits'] !== '' && $p['point'] < -70) $p = ['sign' => $p['sign'], 'digits' => '1', 'point' => -70];
        return self::partsText($p);
    }

    /**
     * A typed or saved number for @UVDELTA, written out in full: '' for blank,
     * null when it is not a number, false when written out it would be longer
     * than MAX_PLAIN characters. normalizeNumber judges a number past 70
     * places as 10^70, which is right against one limit of at most 64
     * characters; a change is the difference of two values, so 1e80 and 1e100
     * must keep every digit. A number is as long as its digits: one padded
     * past MAX_PLAIN with zeros before it or after its last decimal is
     * written without them, as a number with an exponent is, so 4,097
     * characters of "000...0700" are 700 and are judged (review DLT-4). Twin
     * of QRID_deltaNumber.
     */
    public static function deltaNumber($value, $decimalComma = false)
    {
        $v = trim((string) $value, " \t\r\n");
        if ($v === '') return '';
        if ($decimalComma && substr_count($v, ',') === 1 && strpos($v, '.') === false) $v = str_replace(',', '.', $v);
        if (preg_match(self::NUM_RE, $v)) {
            if (strlen($v) <= self::MAX_PLAIN) return $v;
            $plain = self::plainDecimal($v . 'e0');
            return $plain === null ? false : $plain;
        }
        if (self::exponentParts($v) === null) return null;
        $plain = self::plainDecimal($v);
        return $plain === null ? false : $plain;
    }

    /** The longest number plainDecimal writes out. */
    const MAX_PLAIN = 4096;

    /**
     * A number written with an exponent, written out as a plain decimal digit
     * for digit: "2.5E1" is "25", "-1.5e-7" is "-0.00000015", "5E0001" is
     * "50". Null when $s is not that shape, or when written out it would be
     * longer than MAX_PLAIN characters. Zero carries no sign. Twin of
     * QRID_plainDecimal.
     */
    public static function plainDecimal($s)
    {
        $p = self::exponentParts($s);
        if ($p === null || self::partsLength($p) > self::MAX_PLAIN) return null;
        return self::partsText($p);
    }

    /**
     * A number written with an exponent as 0.DIGITS x 10^POINT: ['sign' =>
     * '-' or '', 'digits' => its digits without leading or trailing zeros
     * ('' for zero), 'point' => int], or null when $s is not that shape. The
     * exponent may have any number of digits; past nine digits it counts as
     * a billion. Twin of QRID_exponentParts.
     */
    public static function exponentParts($s)
    {
        if (!preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?[eE]([+-]?)([0-9]+)$/D', (string) $s, $m)) return null;
        $int = $m[2];
        $all = $int . (isset($m[3]) ? $m[3] : '');
        if ($all === '') return null;
        $digits = ltrim($all, '0');
        if ($digits === '') return ['sign' => '', 'digits' => '', 'point' => 0];
        $lead = strlen($all) - strlen($digits);
        $e = ltrim($m[5], '0');
        $e = strlen($e) > 9 ? 1000000000 : (int) $e;
        return ['sign' => $m[1] === '-' ? '-' : '', 'digits' => rtrim($digits, '0'),
                'point' => strlen($int) - $lead + ($m[4] === '-' ? -$e : $e)];
    }

    /** How long exponentParts' number is written out. */
    public static function partsLength(array $p)
    {
        $d = strlen($p['digits']);
        if ($d === 0) return 1;
        $pt = $p['point'];
        return strlen($p['sign']) + ($pt <= 0 ? 2 - $pt + $d : ($pt >= $d ? $pt : $d + 1));
    }

    /** exponentParts' number written out. Callers check partsLength first. */
    public static function partsText(array $p)
    {
        $d = $p['digits'];
        if ($d === '') return '0';
        $pt = $p['point'];
        if ($pt <= 0) $t = '0.' . str_repeat('0', -$pt) . $d;
        elseif ($pt >= strlen($d)) $t = $d . str_repeat('0', $pt - strlen($d));
        else $t = substr($d, 0, $pt) . '.' . substr($d, $pt);
        return $p['sign'] . $t;
    }

    /**
     * A NUM_RE string as a limit is shown: no "+", no leading zeros, a bare
     * "." dropped and ".5" as "0.5"; a zero carries no sign. The digits after
     * the point stay as typed, so 36.0 is still 36.0. Null for anything else.
     */
    public static function canonicalDecimal($s)
    {
        if (!preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?$/D', (string) $s, $m) || ($m[2] === '' && (!isset($m[3]) || $m[3] === ''))) {
            return null;
        }
        $int = ltrim($m[2], '0');
        if ($int === '') $int = '0';
        $frac = isset($m[3]) ? $m[3] : '';
        $zero = ($int === '0' && trim($frac, '0') === '');
        return ($m[1] === '-' && !$zero ? '-' : '') . $int . ($frac === '' ? '' : '.' . $frac);
    }

    /** A-Z to a-z, nothing else: the fold "caseSensitive" turns off. Twin: QRID_whenFoldCase. */
    public static function foldAscii($s)
    {
        return strtr((string) $s, self::ASCII_UPPER, self::ASCII_LOWER);
    }

    /**
     * A looked-up value (@UVEXISTS, @UVUNIQUE) without the space around it:
     * space, tab, CR, LF, NUL, vertical tab and the no-break space U+00A0 (as
     * UTF-8 bytes: C2 is never a continuation byte, so no other character
     * loses a byte). A line break inside is one LF: a page reads a Notes field
     * with LF, and REDCap saves what the browser posts, with CR LF (UNIQUE-7).
     * Twin: QRID_lookupTrim.
     *
     * A scan from each end rather than a regex: a run of some thousands of
     * spaces made the regex exhaust PCRE's stack, and preg_replace then
     * returned null, which read as a blank value.
     */
    /**
     * Whether a value holds nothing a person could read: only NUL and the
     * characters Unicode calls White_Space (spaces, tabs, line breaks, U+0085,
     * no-break spaces, U+1680, U+2000 to U+200A, the line and paragraph
     * separators, U+202F, U+205F, U+3000) or Default_Ignorable_Code_Point,
     * which a renderer draws as nothing (the soft hyphen U+00AD, U+034F,
     * U+061C, the Hangul fillers U+115F, U+1160, U+3164 and U+FFA0, U+17B4,
     * U+17B5, U+180B to U+180F, the zero-width characters and direction marks
     * U+200B to U+200F and U+202A to U+202E, U+2060 to U+206F, the variation
     * selectors U+FE00 to U+FE0F, U+FEFF, U+FFF0 to U+FFF8, U+1BCA0 to
     * U+1BCA3, U+1D173 to U+1D17A and U+E0000 to U+E0FFF) (REQ-8, J3A-3).
     * @UVREQUIRED asks it on the page, in the audit and in the scan, and
     * @UVJUSTIFY asks it of a reason; a no-break space pasted into a field
     * is no answer. A value that is not valid UTF-8 holds something. Twin:
     * QRID_isBlank; tests/blank_fixture.json pins both.
     */
    public static function isBlank($value)
    {
        $v = (string) $value;
        if ($v === '') return true;
        return preg_match('/^[\x00\x09-\x0D\x20\x{85}\x{A0}\x{AD}\x{34F}\x{61C}\x{115F}\x{1160}\x{1680}\x{17B4}\x{17B5}\x{180B}-\x{180F}'
            . '\x{2000}-\x{200F}\x{2028}-\x{202F}\x{205F}-\x{206F}\x{3000}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFF8}'
            . '\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]*$/uD', $v) === 1;
    }

    public static function lookupTrim($s)
    {
        $s = (string) $s;
        if (strpos($s, "\r") !== false) $s = str_replace(["\r\n", "\r"], "\n", $s);
        $n = strlen($s);
        // strspn takes each run of one-byte spaces in one call, so a long run
        // costs one pass in C, not a PHP step per byte; the right end is
        // walked the same way on the string reversed (U+00A0 reads A0 C2)
        $i = 0;
        while ($i < $n) {
            $i += strspn($s, self::LOOKUP_SPACE, $i);
            if ($i + 1 < $n && $s[$i] === "\xC2" && $s[$i + 1] === "\xA0") $i += 2;
            else break;
        }
        if ($i >= $n) return '';
        $r = strrev($s);
        $lim = $n - $i;
        $k = 0;
        while ($k < $lim) {
            $k += strspn($r, self::LOOKUP_SPACE, $k, $lim - $k);
            if ($k + 1 < $lim && $r[$k] === "\xA0" && $r[$k + 1] === "\xC2") $k += 2;
            else break;
        }
        $j = $n - $k;
        return ($i === 0 && $j === $n) ? $s : (string) substr($s, $i, $j - $i);
    }

    /** The one-byte characters lookupTrim takes off each end (with U+00A0). */
    const LOOKUP_SPACE = " \t\r\n\0\x0B";

    /**
     * A number in one written form, or null when $s is not a number: no "+",
     * no leading zeros, no trailing zeros after the point, an exponent written
     * out ("1e3" is "1000"), and a zero without a sign. "007", "7.0" and "7"
     * are all "7". $mark 'comma' reads one comma as the decimal mark (a
     * *_comma_decimal field). Twin: QRID_numberKey.
     */
    public static function numberKey($s, $mark = 'point')
    {
        $v = self::lookupTrim($s);
        if ($mark === 'comma' && substr_count($v, ',') === 1 && strpos($v, '.') === false) $v = str_replace(',', '.', $v);
        if (!preg_match(self::NUM_RE, $v)) {
            $v = self::plainDecimal($v);
            if ($v === null) return null;
        }
        $c = self::canonicalDecimal($v);
        if ($c === null) return null;
        if (strpos($c, '.') !== false) $c = rtrim(rtrim($c, '0'), '.');
        return $c;   // canonicalDecimal already writes every zero without a sign
    }

    /**
     * The form two looked-up values are compared in: trimmed (lookupTrim), a
     * number in numberKey form when $mark is 'point' or 'comma' (the field
     * holds numbers), else the text, A-Z folded when $fold. No Unicode
     * normalisation: the intl extension it needs is not on every server, and
     * the browser twin must give the same answer. The leading "#" or "=" keeps
     * a number from ever equalling a text. Twin: QRID_lookupKey.
     */
    public static function lookupKey($s, $fold, $mark = null)
    {
        $v = self::lookupTrim($s);
        if ($mark === 'point' || $mark === 'comma') {
            $n = self::numberKey($v, $mark);
            if ($n !== null) return '#' . $n;
        }
        return '=' . ($fold ? self::foldAscii($v) : $v);
    }

    /**
     * The @UVCONFIRM verdict for a pair of entries: $first is the value of
     * the field "of" names, $second the value typed again. 'none' when there
     * is nothing to confirm: the first is blank and the second blank or one
     * of the project's Missing Data Codes ($codes: code => true), or the
     * first holds a code and the second is blank or the same code. 'missing'
     * when the first holds a value and the second is blank. 'differs' when
     * the two are not equal: a second entry with no first, a code typed
     * against a value, a value typed against a code. 'match' when they are.
     * A code is a key of $codes mapped to true, as on the page.
     * Blank is isBlank, as @UVREQUIRED reads it; a code is compared once
     * PHP's trim() set is taken from both ends, as reasonGiven compares it.
     * $spec: 'mark' ('point' or 'comma' on a number field, else absent),
     * 'caseSensitive' and 'digits' (confirmKey). A checkbox map, a null or a
     * boolean reads as blank. The browser's twin is QRID_confirmVerdict;
     * both read tests/confirm_fixture.json.
     */
    public static function confirmVerdict(array $spec, $first, $second, array $codes = [])
    {
        $a = (is_string($first) || is_int($first) || is_float($first)) ? (string) $first : '';
        $b = (is_string($second) || is_int($second) || is_float($second)) ? (string) $second : '';
        $code = function ($v) use ($codes) { $k = trim($v); return isset($codes[$k]) && $codes[$k] === true; };
        if (self::isBlank($a)) return (self::isBlank($b) || $code($b)) ? 'none' : 'differs';
        if ($code($a)) return (self::isBlank($b) || trim($b) === trim($a)) ? 'none' : 'differs';
        if (self::isBlank($b)) return 'missing';
        return self::confirmKey($spec, $a) === self::confirmKey($spec, $b) ? 'match' : 'differs';
    }

    /**
     * The form one @UVCONFIRM entry is compared in. With 'digits' the
     * decimal digits alone, for a phone or mobile-money number typed with or
     * without spaces, dashes or brackets. Every script's digits are kept as
     * typed (Unicode Nd), so a digit typed in another script is not dropped
     * and "12٣" differs from "12"; no script's digits are read as another's.
     * An entry with no digit at all, or one that is not UTF-8, is compared
     * as text. Otherwise lookupKey: trimmed, a number in one written form on
     * a number field ('mark'), else the text, A-Z folded unless
     * 'caseSensitive'. The leading "%", "#" and "=" keep the three forms
     * apart. Twin: QRID_confirmKey.
     */
    public static function confirmKey(array $spec, $value)
    {
        $v = (string) $value;
        if (!empty($spec['digits'])) {
            $d = preg_replace('/\P{Nd}+/u', '', $v);
            if (is_string($d) && $d !== '') return '%' . $d;
        }
        $mark = isset($spec['mark']) && ($spec['mark'] === 'point' || $spec['mark'] === 'comma') ? $spec['mark'] : null;
        return self::lookupKey($v, empty($spec['caseSensitive']), $mark);
    }

    /**
     * The @UVRANGE verdict for one value: ['tier' => ok|soft|hard|inert,
     * 'reason' => null|soft-low|soft-high|hard-low|hard-high|not-a-number].
     * $spec holds 'softLo', 'softHi', 'hardLo', 'hardHi' (NUM_RE strings, null
     * = open) and 'decimalComma'. Bounds are inclusive. Blank is inert; a value
     * that is not a number is hard; outside the hard limits is hard; outside
     * the soft ones is soft. Exact decimal comparison, so 2.50 equals 2.5 and
     * numbers past 2^53 keep every digit. The twin is QRID_rangeVerdict;
     * tests/range_fixture.json pins both.
     */
    public static function rangeVerdict(array $spec, $value)
    {
        $n = self::normalizeNumber($value, !empty($spec['decimalComma']));
        if ($n === '') return ['tier' => 'inert', 'reason' => null];
        if ($n === null) return ['tier' => 'hard', 'reason' => 'not-a-number'];
        $b = function ($k) use ($spec) { return (isset($spec[$k]) && $spec[$k] !== null && $spec[$k] !== '') ? (string) $spec[$k] : null; };
        if ($b('hardLo') !== null && self::decCmp($n, $b('hardLo')) < 0) return ['tier' => 'hard', 'reason' => 'hard-low'];
        if ($b('hardHi') !== null && self::decCmp($n, $b('hardHi')) > 0) return ['tier' => 'hard', 'reason' => 'hard-high'];
        if ($b('softLo') !== null && self::decCmp($n, $b('softLo')) < 0) return ['tier' => 'soft', 'reason' => 'soft-low'];
        if ($b('softHi') !== null && self::decCmp($n, $b('softHi')) > 0) return ['tier' => 'soft', 'reason' => 'soft-high'];
        return ['tier' => 'ok', 'reason' => null];
    }

    /**
     * The @UVDELTA verdict for one value against the earlier one it is
     * compared with: ['verdict' => ok|inert|up|down|invalid|unknown,
     * 'reason' => null|max|maxPct|not-a-number|earlier-not-a-number|too-long,
     * 'change' => value - earlier as an exact decimal string, or null].
     *
     * $spec holds 'max' and 'maxPct' (NUM_RE strings at least 0; null or
     * absent = no such limit), 'direction' (both, up or down: the changes the
     * limits apply to), 'decimalComma' (the value's field reads one comma as
     * the decimal mark), 'earlierComma' (the same for the earlier value's
     * field) and 'strict' (the value's field is a Text field with no
     * validation, so nothing else says its value must be a number).
     *
     * A blank value or a blank earlier value is inert: nothing to compare.
     * The value itself is invalid, whatever it is compared with, when no
     * change could ever be worked out from it: a number longer than
     * MAX_PLAIN digits written out (reason too-long, review DLT-4), and on a
     * 'strict' field a value that is not a number (reason not-a-number,
     * review DLT-2: "700kg", "70,5" or "1 000" typed into an unvalidated
     * field passed a hard rule with no note). On a validated field a value
     * that is not a number stays unknown: REDCap's own validation names it.
     * An earlier value that is not a number is unknown, as is one, or a
     * change, too long to work out (deltaNumber, ExactDecimal::MAX_DIGITS). A
     * change against "direction" is ok.
     * "max" holds when |change| <= max; "maxPct" when |change| * 100 <=
     * maxPct * |earlier|, so no division and no rounding. An earlier value of
     * 0 has no percent: "maxPct" is not applied, and a rule with no other
     * limit is inert there. "up" and "down" name the way a value moved past a
     * limit, reason the limit it broke ("max" first). Each limit is at most
     * AnnotationRules::MAX_RANGE_BOUND characters, so the work is linear in
     * the value's length. The twin is QRID_deltaVerdict; tests/delta_fixture.json
     * pins both.
     *
     * $charge, when given, is the record's evaluation budget: the sum and the
     * products are paid for before they are worked out (ExactDecimal::sumCost,
     * multiplyCost; values under 64 characters are free), and a refused
     * payment is unknown with reason "limit". The extended audit judges one
     * field in every entry of a record, and long numbers re-judged per entry
     * must spend what they cost (wargame P1). The browser judges one value
     * and has no budget.
     */
    public static function deltaVerdict(array $spec, $value, $earlier, ?callable $charge = null)
    {
        $v = self::deltaNumber($value, !empty($spec['decimalComma']));
        $e = self::deltaNumber($earlier, !empty($spec['earlierComma']));
        if ($v === '') return ['verdict' => 'inert', 'reason' => null, 'change' => null];
        if ($v === false) return ['verdict' => 'invalid', 'reason' => 'too-long', 'change' => null];
        if ($v === null && !empty($spec['strict'])) return ['verdict' => 'invalid', 'reason' => 'not-a-number', 'change' => null];
        if ($e === '') return ['verdict' => 'inert', 'reason' => null, 'change' => null];
        if ($v === null) return ['verdict' => 'unknown', 'reason' => 'not-a-number', 'change' => null];
        if ($e === null) return ['verdict' => 'unknown', 'reason' => 'earlier-not-a-number', 'change' => null];
        if ($e === false) return ['verdict' => 'unknown', 'reason' => 'too-long', 'change' => null];
        $minus = $e[0] === '-' ? substr($e, 1) : '-' . ltrim($e, '+');
        if (!self::spendOn($charge, ExactDecimal::sumCost([$v, $minus]))) return ['verdict' => 'unknown', 'reason' => 'limit', 'change' => null];
        $d = ExactDecimal::sum([$v, $minus]);
        if ($d['state'] !== 'ok') return ['verdict' => 'unknown', 'reason' => 'too-long', 'change' => null];
        $change = $d['value'];
        $limit = function ($k) use ($spec) {
            return (isset($spec[$k]) && is_string($spec[$k]) && $spec[$k] !== '') ? $spec[$k] : null;
        };
        $max = $limit('max');
        $pct = $limit('maxPct');
        $base = ltrim($e, '+-');
        // a percent of nothing: only "max" can judge
        if ($pct !== null && self::decCmp($base, '0') === 0) {
            $pct = null;
            if ($max === null) return ['verdict' => 'inert', 'reason' => null, 'change' => $change];
        }
        $sign = self::decCmp($change, '0');
        $dir = isset($spec['direction']) ? $spec['direction'] : 'both';
        if ($sign === 0 || ($sign > 0 && $dir === 'down') || ($sign < 0 && $dir === 'up')) {
            return ['verdict' => 'ok', 'reason' => null, 'change' => $change];
        }
        $way = $sign > 0 ? 'up' : 'down';
        $size = ltrim($change, '-');
        if ($max !== null && self::decCmp($size, $max) > 0) return ['verdict' => $way, 'reason' => 'max', 'change' => $change];
        if ($pct !== null) {
            if (!self::spendOn($charge, ExactDecimal::multiplyCost($size, '100') + ExactDecimal::multiplyCost($pct, $base))) {
                return ['verdict' => 'unknown', 'reason' => 'limit', 'change' => $change];
            }
            $lhs = ExactDecimal::multiply($size, '100');
            $rhs = ExactDecimal::multiply($pct, $base);
            if ($lhs === null || $rhs === null) return ['verdict' => 'unknown', 'reason' => 'too-long', 'change' => $change];
            if (self::decCmp($lhs, $rhs) > 0) return ['verdict' => $way, 'reason' => 'maxPct', 'change' => $change];
        }
        return ['verdict' => 'ok', 'reason' => null, 'change' => $change];
    }

    /** Pay $units to $charge: true when free (under one unit or no budget) or paid. */
    private static function spendOn(?callable $charge, $units)
    {
        return $units < 1 || $charge === null || $charge($units);
    }

    /**
     * Whether a reason field's value gives a reason (@UVJUSTIFY): it is not
     * blank by the test @UVREQUIRED asks (isBlank, so a no-break space, a
     * zero-width space or a form feed alone gives none), and it is not one of
     * the project's Missing Data Codes ($codes: code => true, as
     * UniversalValidator::missingDataCodes gives them), compared once PHP's
     * trim() set is taken from both ends, as isMissingCode compares. A
     * checkbox map, a null or a boolean gives none. The browser's twin is
     * QRID_reasonGiven in js/engine.js; both read tests/justify_fixture.json.
     */
    public static function reasonGiven($value, array $codes = [])
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) return false;
        if (self::isBlank($value)) return false;
        return !isset($codes[trim((string) $value)]);
    }

    /**
     * A user role name as @UVWRITEONCE compares it: its format characters (a
     * zero-width space, a byte-order mark) removed, the capital I with a dot
     * above ("İ", or "I" and a combining dot above) read as "i", then put in
     * Unicode's composed form (NFC, when PHP's intl extension is loaded),
     * every run of spaces (a no-break space or an ideographic space too)
     * folded to one, then trimmed, and case-folded in full ("Équipe  Médicale"
     * and "équipe médicale" are one role, and so are "STRASSE" and "Straße",
     * "İDARE" and "idare", and "Data manager" with a no-break space or a
     * zero-width space pasted after it). The dotless "ı" stays a letter of
     * its own. Without intl, an accent typed as a letter of its own ("E" and
     * a combining acute) does not match the accented letter. Without
     * mbstring, only A to Z are lowercased. Text that is not UTF-8 has its
     * ASCII spaces folded and is lowercased byte by byte.
     */
    /**
     * A REDCap user name as the role check compares it: trimmed and in lower
     * case, also for letters outside A to Z ("Élodie" is "élodie"), as REDCap
     * matches a user name at sign-in (WRITEONCE-10). Bytes that are not UTF-8
     * fold A to Z only.
     */
    public static function userKey($name)
    {
        $s = trim((string) $name);
        if (function_exists('mb_strtolower') && preg_match('//u', $s) === 1) return mb_strtolower($s, 'UTF-8');
        return strtolower($s);
    }

    public static function roleKey($name)
    {
        $s = (string) $name;
        if (preg_match('//u', $s) !== 1) return strtolower(trim(preg_replace('/\s+/', ' ', $s)));
        $s = str_replace(["\u{130}", "I\u{307}"], 'i', preg_replace('/\p{Cf}+/u', '', $s));
        if (class_exists('Normalizer', false)) {
            $nfc = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if (is_string($nfc)) $s = $nfc;
        }
        $folded = trim(preg_replace('/\s+/u', ' ', $s));
        return function_exists('mb_convert_case') ? mb_convert_case($folded, MB_CASE_FOLD, 'UTF-8') : strtolower($folded);
    }

    /**
     * @UVWRITEONCE: whether $current is the value the field is locked to.
     *
     * $saves is every save of the field on one record, event and instance,
     * oldest first (ValueHistory::saves): ['at' => time or null, 'ts' => log
     * time, 'user' => who saved, 'value' => what was saved, null when the log
     * does not say plainly]. A blank value or a Missing Data Code
     * ($isMissing) holds no lock. The first save of any other value locks it,
     * whoever made it. A later save of another value by a user who holds a
     * named role ($holdsRole answers true) moves the lock to that value, and a
     * blank or a code saved by such a user releases it; a save by anyone else
     * leaves the lock where it was. $holdsRole is given the user and the save
     * itself, so the caller can answer from what it decided when the save was
     * made (UniversalValidator::findingsWriteonce).
     *
     * $sinceTs (a log time, or null): saves before it only say which value
     * the field held then, and a value held then is locked from $sinceLabel.
     *
     * @return array verdict "ok"; "changed" or "cleared" (the current value is
     *   another value, or blank / a code) with lockedAt (when the lock was set),
     *   changedAt (when the current value was saved), lockedBy (who saved the
     *   locked value; null for a value held at $sinceTs) and changedBy (who
     *   saved the current one); or "unknown" with
     *   why: "ambiguous" (a save the log does not say plainly), "gap" (the log's
     *   last save is not the current value, or it shows no save of a value the
     *   field holds), "roles" ($holdsRole could not answer, null, for a save
     *   that departs from the lock).
     */
    public static function writeOnceVerdict(array $saves, $current, callable $holdsRole, callable $isMissing, $sinceTs = null, $sinceLabel = null)
    {
        // A Notes value is stored with the browser's line breaks (CR LF) and
        // the log reader joins its lines with LF, so both read with LF (WON-2).
        $norm = function ($v) { return trim(str_replace(["\r\n", "\r"], "\n", (string) $v), " \t\r\n"); };
        // a value of only spaces a person cannot see (a no-break space, a zero-width space) is blank, as for @UVREQUIRED (WRITEONCE-6)
        $empty = function ($v) use ($norm, $isMissing) { $v = $norm($v); return self::isBlank($v) || $isMissing($v); };
        // A logged value is the saved one when it reads the same, or the same
        // once a quote or a backslash the log may have escaped is unescaped.
        $same = function ($logged, $value) use ($norm) {
            $l = $norm($logged);
            $v = $norm($value);
            return $l === $v || strtr($l, ["\\'" => "'", '\\\\' => '\\']) === $v;
        };
        $lock = null;
        $lockedAt = null;
        $lockedBy = null;
        $last = null;
        $lastAt = null;
        $lastBy = null;
        $i = 0;
        $n = count($saves);
        if ($sinceTs !== null) {
            for (; $i < $n && strcmp((string) $saves[$i]['ts'], (string) $sinceTs) < 0; $i++) {
                $last = $saves[$i]['value'];
                $lastAt = $saves[$i]['at'];
            }
            if ($i > 0) {
                if ($last === null) return ['verdict' => 'unknown', 'why' => 'ambiguous'];
                if (!$empty($last)) {
                    $lock = $last;
                    $lockedAt = $sinceLabel;
                }
            }
        }
        for (; $i < $n; $i++) {
            $v = $saves[$i]['value'];
            if ($v === null) return ['verdict' => 'unknown', 'why' => 'ambiguous'];
            $last = $v;
            $lastAt = $saves[$i]['at'];
            $lastBy = (string) $saves[$i]['user'];
            if ($lock === null) {
                if (!$empty($v)) {
                    $lock = $v;
                    $lockedAt = $saves[$i]['at'];
                    $lockedBy = (string) $saves[$i]['user'];
                }
                continue;
            }
            if ($norm($v) === $norm($lock)) continue;   // both as the log writes them
            $role = $holdsRole((string) $saves[$i]['user'], $saves[$i]);
            if ($role === null) return ['verdict' => 'unknown', 'why' => 'roles'];
            if ($role) {
                $lock = $empty($v) ? null : $v;
                $lockedAt = $lock === null ? null : $saves[$i]['at'];
                $lockedBy = $lock === null ? null : (string) $saves[$i]['user'];
            }
        }
        if ($n === 0) return $empty($current) ? ['verdict' => 'ok'] : ['verdict' => 'unknown', 'why' => 'gap'];
        if (!$same($last, $current)) return ['verdict' => 'unknown', 'why' => 'gap'];
        // The lock and the last save are both as the log writes them, so they
        // are compared as written: unescaping here would read a backslash
        // removed from "It\'s" as no change.
        if ($lock === null || $norm($lock) === $norm($last)) return ['verdict' => 'ok'];
        return ['verdict' => $empty($current) ? 'cleared' : 'changed', 'lockedAt' => $lockedAt, 'changedAt' => $lastAt,
                'lockedBy' => $lockedBy, 'changedBy' => $lastBy];

    }

    /**
     * A value as compare() reads it before it compares: space, tab, CR and LF
     * off both ends, and every line break inside as LF. A line break is one
     * character however it was saved: a Notes value typed on the page holds
     * LF, the same text read back from the server CR LF, and the two compared
     * as different across forms (AST-5). Twin: QRID_whenComparable.
     */
    public static function comparable($value)
    {
        $v = trim((string) $value, " \t\r\n");
        return strpos($v, "\r") === false ? $v : str_replace(["\r\n", "\r"], "\n", $v);
    }

    /**
     * 'date' when $v (comparable()) is a date as REDCap stores it, with or
     * without a time, 'time' when it is a time alone, null for anything else.
     * Twin: QRID_whenFamily.
     */
    public static function whenFamily($v)
    {
        $family = self::WHEN_LENGTHS[strlen($v)] ?? null;
        return $family !== null && preg_match(self::WHEN_RE, $v) === 1 ? $family : null;
    }

    /**
     * How many leading characters of $a and $b (comparable()) a comparison
     * reads when both are dates, with or without a time, or both a time
     * alone; null for any other pair, which is compared whole.
     *
     * Without a unit it is the part both hold, the shorter of the two: a date
     * and a datetime meet at the day, a time to the minute and one to the
     * second at the minute, so 14:21 and 14:21:18 are the same time and
     * 14:20:59 is before both. $unit, what the comparison names after "by",
     * makes it coarser, never finer: no value has a part it does not hold.
     * The configuration check refuses a unit that changes nothing for that
     * reason (UniversalValidator::conditionUnitProblem).
     * Twin: QRID_whenSharedLength.
     */
    public static function sharedWhenLength($a, $b, $unit = null)
    {
        $la = strlen($a);
        $lb = strlen($b);
        if ($unit === null && $la === $lb) return null;   // nothing to cut
        $family = self::whenFamily($a);
        if ($family === null || $family !== self::whenFamily($b)) return null;
        $named = $unit === null ? $la : (self::WHEN_UNITS[$unit][$family] ?? $la);
        return min($la, $lb, $named);
    }

    /**
     * ASCII-whitespace trim + the numeric-or-string comparison from the spec.
     * $unit is what the comparison names after "by" (WHEN_UNITS), or null.
     * CollectionIndex::count() answers the same for a whole collection.
     */
    private static function compare($op, $a, $b, $blank = self::BLANK_PASSES, $caseSensitive = false, $mixed = false, $unit = null)
    {
        $a = self::comparable($a);
        $b = self::comparable($b);
        $k = self::sharedWhenLength($a, $b, $unit);
        if ($k !== null) {
            $a = substr($a, 0, $k);
            $b = substr($b, 0, $k);
        }
        // "exact": identity of the two strings, before any reading as numbers
        // or folding of case (AST-2).
        if ($caseSensitive === self::EXACT && ($op === '=' || $op === '<>')) {
            return ($a === $b) === ($op === '=');
        }
        if (preg_match(self::NUM_RE, $a) && preg_match(self::NUM_RE, $b)) {
            $c = self::decCmp($a, $b);
            switch ($op) {
                case '=':  return $c === 0;
                case '<>': return $c !== 0;
                case '>':  return $c > 0;
                case '<':  return $c < 0;
                case '>=': return $c >= 0;
                case '<=': return $c <= 0;
            }
            return false;
        }
        // MIXED DOMAINS in an ORDERED comparison are not comparable (M-02).
        // The comparator used to be chosen per PAIR, so ordering depended on
        // which two values met: with a="2", b="10", c="1e1" both runtimes
        // agreed that a<=b, b<=c AND a>c — "10" vs "1e1" fell to bytes because
        // "1e1" fails NUM_RE, while "2" vs "10" compared numerically. That is a
        // cycle, and a rule built on it is unsatisfiable in a way no message
        // could explain.
        // Ordering is therefore defined only WITHIN a domain: both numeric, or
        // neither. One-of-each yields $mixed for < > <= >=, whichever way round
        // it is asked, so no cycle can form. $mixed is false at the top of a
        // condition and flips at each "not" (evaluate), so the condition as a
        // whole reads false: not([age]>120) used to pass "12O" in a number
        // field that [age]<=120 reported (AST-7). Equality is unaffected — "2"
        // and "1e1" are simply different strings, which is exactly right.
        // EMPTY is absence, so an ORDERED comparison against it has NO ANSWER
        // and $blank — the caller's polarity, already flipped by evaluate() for
        // every "not" above this node — is substituted instead. It used to fall
        // through to strcmp, where '' sorts lowest, so [end]>=[start] passed on
        // a blank start by luck while [start]<=[end] invented a violation
        // (CRIT-01). = and <> are untouched: they answer by identity, and
        // [field]<>'' is the documented "is this filled in" idiom.
        // Numbers have no case, so folding only ever reaches text; A-Z are not
        // in NUM_RE, so the fold cannot move a value between domains either.
        if (!$caseSensitive) {
            $a = strtr($a, self::ASCII_UPPER, self::ASCII_LOWER);
            $b = strtr($b, self::ASCII_UPPER, self::ASCII_LOWER);
        }
        $blankSide = ($a === '' || $b === '');
        $apart = !$blankSide
               && ((bool) preg_match(self::NUM_RE, $a) !== (bool) preg_match(self::NUM_RE, $b));
        switch ($op) {
            case '=':  return $a === $b;
            case '<>': return $a !== $b;
            case '>':  return $blankSide ? $blank : ($apart ? $mixed : strcmp($a, $b) > 0);
            case '<':  return $blankSide ? $blank : ($apart ? $mixed : strcmp($a, $b) < 0);
            case '>=': return $blankSide ? $blank : ($apart ? $mixed : strcmp($a, $b) >= 0);
            case '<=': return $blankSide ? $blank : ($apart ? $mixed : strcmp($a, $b) <= 0);
        }
        return false;
    }

    /**
     * A comparison with arithmetic on a side, in exact rationals
     * (ExactDecimal::arith, ratCompare): true or false, null for no answer, or
     * 'limit'. No answer, for all six operators: an operand that is blank, a
     * Missing Data Code (any field: arithmetic needs a number from each), or
     * not a number, or a division by zero. So [p1]+[p2]=100 passes as a test
     * while [p2] is blank, as a REDCap calc that sums them is blank; = and <>
     * here do not answer a blank by identity. 'limit': the budget refused a
     * payment ($charge), or a number passed ExactDecimal::MAX_DIGITS. An
     * operand with no answer settles the comparison whatever the others hold,
     * a limit among them included (ratJoin). Twin: QRID_whenArithCompare.
     */
    private static function arithCompare(array $cmp, array $values, array $numbers, array $codes, ?callable $charge)
    {
        // Machine integers first (red team 2026-11-25, finding 3): one walk
        // reads each item and works each step out as a tiny rational, with
        // nothing to pay for and the verdict the rationals below give.
        $x = self::arithTiny($cmp[2], $values, $numbers, $codes);
        $y = $x === 'none' || $x === false ? $x : self::arithTiny($cmp[3], $values, $numbers, $codes);
        if ($x === 'none' || $y === 'none') return null;
        if ($x !== false && $y !== false) {
            $c = ExactDecimal::tinyCompare($x, $y);
            if ($c !== null) return self::cmpVerdict($cmp[1], $c);
        }
        // A blank item settles the comparison: found first, it spares the
        // products beside it, which were paid for and then thrown away (RT-S3).
        // A step that divides by zero lands here too, so that every item is
        // read before the rationals answer, as on the page.
        foreach (self::leaves($cmp) as $op) {
            if (self::arithLeaf($op, $values, $numbers, $codes)['state'] === 'none') return null;
        }
        $x = self::arithValue($cmp[2], $values, $numbers, $codes, $charge);
        $y = $x['state'] === 'none' ? $x : self::arithValue($cmp[3], $values, $numbers, $codes, $charge);
        $bad = self::ratJoin([$x, $y]);
        if ($bad !== null) return $bad['state'] === 'limit' ? 'limit' : null;
        return self::ratVerdict($cmp[1], $x, $y, $charge);
    }

    /**
     * Of operands worked out for one operation or comparison, the one that
     * settles it, or null when every one is a number: no answer first (a
     * blank item leaves a sum unanswered whatever the others hold), then an
     * unknown (null, a saved value TemporalLogic could not resolve), then a
     * limit. Twin: QRID_ratJoin.
     */
    public static function ratJoin(array $kids)
    {
        $out = null;
        foreach ($kids as $k) {
            if ($k !== null && $k['state'] === 'ok') continue;
            if ($k !== null && $k['state'] !== 'limit') return ['state' => 'none'];
            if ($k === null) $out = ['state' => 'unknown'];
            elseif ($out === null) $out = $k;
        }
        return $out;
    }

    /**
     * $op between the rationals $x and $y, paid for first: true, false,
     * 'limit', or null for an operator that is not one of the six. Twin: the
     * tail of QRID_whenArithCompare.
     */
    public static function ratVerdict($op, array $x, array $y, ?callable $charge)
    {
        if (!self::spendOn($charge, ExactDecimal::ratCompareCost($x, $y))) return 'limit';
        $c = ExactDecimal::ratCompare($x, $y);
        if ($c === null) return 'limit';
        return self::cmpVerdict($op, $c);
    }

    /**
     * An arithmetic operand as a tiny rational (ExactDecimal::tiny), its items
     * read in the order leaves() gives them: 'none' at the first item with no
     * answer, or false when an item or a step is not tiny, or a step divides
     * by zero, so that arithCompare() works it out with the rationals. A
     * [field] is read as arithLeaf() reads it.
     */
    private static function arithTiny(array $op, array $values, array $numbers, array $codes)
    {
        if ($op[0] !== 'arith') {
            if ($op[0] === 'ref' && $op[2] === null) {
                $v = isset($values[$op[1]]) ? $values[$op[1]] : null;
                if ($v === null || is_array($v) || ($codes && self::isMissingCode($v, $codes))) return 'none';
                $comma = isset($numbers[$op[1]]) && $numbers[$op[1]] === 'comma';
                $key = ($comma ? ',' : '.') . $v;
                return isset(self::$tinyMemo[$key]) ? self::$tinyMemo[$key] : self::tinyNumber((string) $v, $comma);
            }
            if ($op[0] === 'lit') {
                return isset(self::$tinyMemo['.' . $op[1]]) ? self::$tinyMemo['.' . $op[1]] : self::tinyNumber($op[1], false);
            }
            $r = self::arithLeaf($op, $values, $numbers, $codes);
            if ($r['state'] === 'none') return 'none';
            $t = $r['state'] === 'ok' ? ExactDecimal::tiny($r) : null;
            return $t === null ? false : $t;
        }
        $x = self::arithTiny($op[2][0], $values, $numbers, $codes);
        if ($x === 'none' || $x === false) return $x;
        $y = null;
        if (isset($op[2][1])) {
            $y = self::arithTiny($op[2][1], $values, $numbers, $codes);
            if ($y === 'none' || $y === false) return $y;
        }
        $r = ExactDecimal::tinyStep($op[1], $x, $y);
        return $r === null || $r === 'none' ? false : $r;
    }

    /**
     * Value text $s as arithNumber() reads it, as a tiny rational: 'none' for
     * no answer, false when it is not tiny or past the limit. Kept for the
     * request (at most NUMBER_MEMO_SIZE texts of up to NUMBER_MEMO_TEXT
     * characters), since the items of a scale repeat a few values.
     */
    private static function tinyNumber($s, $decimalComma)
    {
        $key = ($decimalComma ? ',' : '.') . $s;
        if (isset(self::$tinyMemo[$key])) return self::$tinyMemo[$key];
        $r = self::arithNumber($s, $decimalComma);
        $t = $r['state'] === 'none' ? 'none' : ($r['state'] === 'ok' ? ExactDecimal::tiny($r) : null);
        if ($t === null) $t = false;
        if (strlen($s) <= self::NUMBER_MEMO_TEXT) {
            if (count(self::$tinyMemo) >= self::NUMBER_MEMO_SIZE) self::$tinyMemo = [];
            self::$tinyMemo[$key] = $t;
        }
        return $t;
    }

    /** Operator $op of a comparison whose sides compare as $c (-1, 0, 1): true, false, or null for an operator that is not one of the six. */
    private static function cmpVerdict($op, $c)
    {
        switch ($op) {
            case '=':  return $c === 0;
            case '<>': return $c !== 0;
            case '>':  return $c > 0;
            case '<':  return $c < 0;
            case '>=': return $c >= 0;
            case '<=': return $c <= 0;
        }
        return null;
    }

    /**
     * An arithmetic operand as a rational: ['state' => 'ok', 'numerator',
     * 'denominator'], ['state' => 'none'] (no answer) or ['state' => 'limit'].
     * Each operation is paid for before it is worked out (ratStep).
     */
    private static function arithValue(array $op, array $values, array $numbers, array $codes, ?callable $charge)
    {
        if ($op[0] !== 'arith') return self::arithLeaf($op, $values, $numbers, $codes);
        $kids = [];
        foreach ($op[2] as $c) {
            $k = self::arithValue($c, $values, $numbers, $codes, $charge);
            if ($k['state'] === 'none') return $k;   // settles the operation (ratJoin): the rest is not paid for
            $kids[] = $k;
        }
        $bad = self::ratJoin($kids);
        return $bad !== null ? $bad : self::ratStep($op[1], $kids, $charge);
    }

    /**
     * One operation ($op of an 'arith' node) over worked-out operands, paid
     * for first: a rational, ['state' => 'none'] for a division by zero, or
     * ['state' => 'limit']. TemporalLogic works its operands out the same way.
     */
    public static function ratStep($op, array $kids, ?callable $charge)
    {
        $y = isset($kids[1]) ? $kids[1] : null;
        if (!self::spendOn($charge, ExactDecimal::arithCost($op, $kids[0], $y))) return ['state' => 'limit'];
        $r = ExactDecimal::arith($op, $kids[0], $y);
        return $r['state'] === 'ok' || $r['state'] === 'limit' ? $r : ['state' => 'none'];
    }

    /**
     * One operand with no child, read as a number for arithmetic: a literal as
     * written, a [field] as deltaNumber reads it (every digit, and the comma
     * of a *_comma_decimal field), a checkbox option as 1 or 0. An event or
     * instance reference reads the value the caller resolved. A Missing Data
     * Code has no answer, a checkbox marked with one too (checkboxCoded).
     */
    private static function arithLeaf(array $op, array $values, array $numbers, array $codes)
    {
        if (!self::isLeafOperand($op)) {
            self::children($op);
            throw new \DomainException('An operand of kind "' . $op[0] . '" has no number.');
        }
        if ($op[0] === 'lit') return self::arithNumber($op[1], false);
        if ($op[0] === 'qref' || $op[0] === 'binding') {
            $key = self::refKey($op);
            if (!array_key_exists($key, $values) || !is_scalar($values[$key])) {
                throw new \UnexpectedValueException('Unresolved extended reference.');
            }
            $v = (string) $values[$key];
            if (self::isMissingCode($v, $codes)) return ['state' => 'none'];
            return self::arithNumber($v, $op[0] === 'qref' && isset($numbers[$op[1]]) && $numbers[$op[1]] === 'comma');
        }
        $v = isset($values[$op[1]]) ? $values[$op[1]] : null;
        if ($op[2] !== null) {
            if (self::checkboxCoded($v, $codes)) return ['state' => 'none'];
            return self::arithNumber(is_array($v) && isset($v[$op[2]]) && (string) $v[$op[2]] === '1' ? '1' : '0', false);
        }
        if ($v === null || is_array($v)) return ['state' => 'none'];
        if (self::isMissingCode($v, $codes)) return ['state' => 'none'];
        return self::arithNumber((string) $v, isset($numbers[$op[1]]) && $numbers[$op[1]] === 'comma');
    }

    /**
     * Whether checkbox $v (option code => '1' or '0') is marked with one of
     * $codes. REDCap keeps a Missing Data Code set on a checkbox as one more
     * option ticked (the export's cb___unk), so every real option reads 0;
     * arithmetic needs a number from each option, and a code gives none
     * (red team 2026-11-25, E8). Twin: QRID_checkboxCoded.
     */
    private static function checkboxCoded($v, array $codes)
    {
        if (!is_array($v) || !$codes) return false;
        foreach ($codes as $code => $_) {
            if (isset($v[$code]) && (string) $v[$code] === '1') return true;
        }
        return false;
    }

    /**
     * A value as a rational for arithmetic, read by deltaNumber: blank or not
     * a number is ['state' => 'none'], longer than MAX_PLAIN written out
     * ['state' => 'limit']. Twin: QRID_arithNumber.
     */
    public static function arithNumber($value, $decimalComma)
    {
        $n = self::deltaNumber($value, $decimalComma);
        if ($n === false) return ['state' => 'limit'];
        if ($n === null || $n === '') return ['state' => 'none'];
        $r = ExactDecimal::rational($n);
        return $r['state'] === 'ok' || $r['state'] === 'limit' ? $r : ['state' => 'none'];
    }

    /** Longest value text tinyNumber() keeps, and how many texts it keeps before it starts again. */
    const NUMBER_MEMO_TEXT = 40;
    const NUMBER_MEMO_SIZE = 4096;
    /** @var array<string, array|string|false> value text (comma flag first) => tinyNumber() answer */
    private static $tinyMemo = [];

    /**
     * The literal fold() bakes in for the off-page [field] $op of an
     * arithmetic comparison: the number deltaNumber reads (12,5 as 12.5, every
     * digit), '' for blank, a checkbox option as 1 or 0, and a value that is
     * not a number, or is too long, as saved, so the page finds no answer, or
     * the limit, where the server does.
     */
    private static function arithBaked(array $op, array $values, array $numbers)
    {
        $v = isset($values[$op[1]]) ? $values[$op[1]] : null;
        if ($op[2] !== null) return is_array($v) && isset($v[$op[2]]) && (string) $v[$op[2]] === '1' ? '1' : '0';
        if ($v === null || is_array($v)) return '';
        $n = self::deltaNumber((string) $v, isset($numbers[$op[1]]) && $numbers[$op[1]] === 'comma');
        return is_string($n) ? $n : (string) $v;
    }

    /**
     * Whether a [field] anywhere in the comparison $cmp holds one of $codes,
     * or a checkbox option's field is marked with one (checkboxCoded), so an
     * arithmetic comparison has no answer. $only (field => true) limits the
     * question to those fields.
     */
    private static function arithCodeCompared(array $cmp, array $values, array $codes, array $only)
    {
        foreach (self::leaves($cmp) as $op) {
            if ($op[0] !== 'ref' || !isset($only[$op[1]]) || !isset($values[$op[1]])) continue;
            if ($op[2] === null ? self::isMissingCode($values[$op[1]], $codes) : self::checkboxCoded($values[$op[1]], $codes)) return true;
        }
        return false;
    }

    /** The plain [field] operands of $ast, every node kind walked through leaves(). */
    private static function collectRefs(array $ast, array &$out, array &$seen)
    {
        foreach (self::leaves($ast) as $opnd) {
            if ($opnd[0] !== 'ref') continue;
            $key = $opnd[1] . '|' . ($opnd[2] === null ? '' : '(' . $opnd[2] . ')');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = [$opnd[1], $opnd[2]];
            }
        }
    }
}
