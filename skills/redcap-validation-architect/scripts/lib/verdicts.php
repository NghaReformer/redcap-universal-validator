<?php
/**
 * The offline verdicts uv_expect.php prints, as functions, so other tools
 * (the skill's evaluation grader) give the same answers. Each calls the
 * module's own verdict code; see uv_expect.php for the case formats.
 */
namespace INSPIRE\UniversalValidator;

final class UvVerdicts
{
    /** [gate, verdict] closures for the given flags (arith, refs, today). */
    public static function make(array $opts)
    {
        $copts = ['qualified' => $opts['refs'], 'arith' => $opts['arith']];
        $examplesDir = UvSkill::$engine . '/data/references/examples';
        $norm = function ($s) { return preg_replace('/\s+/', ' ', trim((string) $s)); };
        
        /** "when" of a fragment: true (applies), false (does not), null (no answer: the rule stays inert). */
        $gate = function (array $frag, array $vals) use ($copts) {
            $w = null;
            foreach (['when', 'counterWhen'] as $k) if (isset($frag[$k]) && is_string($frag[$k]) && $frag[$k] !== '') { $w = $frag[$k]; break; }
            if ($w === null) return true;
            $p = Logic::parse($w, $copts);
            if (empty($p['ok'])) throw new \RuntimeException('the "when" does not parse: ' . ($p['error'] ?? '?'));
            return Logic::evaluate($p['ast'], $vals, Logic::BLANK_INERT, !empty($frag['caseSensitive']));
        };
        
        /*
         * $field (optional): the tagged field. The case input is then also that
         * field's value in every condition the rule reads ("when", "assert",
         * "where"); for @UVDELTA the value before "from". $warn collects notes
         * for the person (a "with" that contradicts the input, text that is ignored).
         */
        $verdict = function (array $frag, $input, $field = null, &$warn = null) use ($copts, $gate, $examplesDir, $opts) {
            $warn = [];
            $type = isset($frag['type']) ? $frag['type'] : 'single';
            // split "<input> with a=1, b=2"
            $with = [];
            $w = stripos(' ' . $input, ' with ');
            if ($w !== false) {
                $with = UvSkill::values(substr($input, $w + 5));
                $input = trim(substr($input, 0, $w));
            }
            $input = trim($input);
            $given = $input !== '';
            if ($input === "''" || $input === '""') $input = '';
            $input = str_replace('\n', "\n", $input);
            if ($field !== null && $field !== '') {
                // the field's own value; a with-only case of a tag that reads "with" leaves it to "with"
                $own = $type === 'delta' ? self::deltaSides($input)[0] : $input;
                if ($given || !in_array($type, ['constraint', 'exists', 'choices'], true)) {
                    if (isset($with[$field]) && (string) json_encode($with[$field]) !== (string) json_encode($own)) {
                        $warn[] = '"with" gives ' . $field . '=' . (is_array($with[$field]) ? json_encode($with[$field]) : "'" . $with[$field] . "'")
                            . ", but the case input makes it '" . $own . "'; the input is used.";
                    }
                    $with[$field] = $own;
                }
            } elseif ($type === 'constraint' && $given) {
                $warn[] = "the text before \"with\" is ignored: @UVASSERT reads only the fields' values. Name the tagged field in \"with\", or give --field <name>.";
            }
            if ($type !== 'counter' && $gate($frag, $with) === false) return 'not-applicable';
        
            if ($type === 'single' || $type === 'pooled') {
                $cfg = [
                    'algorithm'   => isset($frag['algorithm']) && $frag['algorithm'] !== '' ? $frag['algorithm'] : 'iso7064_mod37_36',
                    'source'      => isset($frag['source']) && $frag['source'] !== '' ? $frag['source'] : 'normalized_id',
                    'strip'       => isset($frag['strip']) ? $frag['strip'] : "-/ _|\\",
                    'idPattern'   => isset($frag['idPattern']) ? $frag['idPattern'] : null,
                    'alternates'  => isset($frag['alternates']) ? $frag['alternates'] : null,
                    'keepChars'   => isset($frag['keepChars']) ? $frag['keepChars'] : '',
                    'idLengths'   => isset($frag['idLengths']) ? $frag['idLengths'] : null,
                    'idMinLen'    => isset($frag['idMinLen']) ? $frag['idMinLen'] : null,
                    'idMaxLen'    => isset($frag['idMaxLen']) ? $frag['idMaxLen'] : null,
                    'expectedIds' => isset($frag['expectedIds']) ? $frag['expectedIds'] : null,
                    'caseSensitive' => !empty($frag['caseSensitive']),
                ];
                if ($type === 'pooled') {
                    $res = CheckCharacter::validatePooledField($cfg, $input);
                    $ids = [];
                    foreach ((array) CheckCharacter::pooledParse($cfg, $input) as $s) if ($s['type'] === 'id') $ids[] = $s['id'];
                    return !empty($res['ok']) ? 'valid: ' . implode(', ', $ids) : 'refused: ' . implode(', ', explode(';', (string) $res['reason']));
                }
                $res = CheckCharacter::validateSingleField($cfg, $input);
                return !empty($res['ok']) ? 'valid' : 'refused: ' . $res['reason'];
            }
            if ($type === 'range') {
                $spec = ['decimalComma' => false];
                foreach (['softLo' => 'rangeSoftLo', 'softHi' => 'rangeSoftHi', 'hardLo' => 'rangeHardLo', 'hardHi' => 'rangeHardHi'] as $k => $rk) {
                    if (isset($frag[$rk])) $spec[$k] = $frag[$rk];
                }
                if (isset($frag['rangeReference'])) {
                    $entry = GrowthReference::entry($frag['rangeReference'], $examplesDir);
                    if ($entry === null) return 'unknown reference ' . $frag['rangeReference'];
                    $table = GrowthReference::table($entry);
                    $m = GrowthReference::measure($input, false, isset($frag['rangeMeasureScale']) ? $frag['rangeMeasureScale'] : null);
                    if ($m['state'] !== 'ok') return $m['state'];
                    $read = [];
                    foreach (['rangeSex', 'rangeAgeDob', 'rangeAgeAt', 'rangeAgeDays', 'rangeAgeMonths', 'rangeBy', 'rangeMeasured'] as $k) {
                        if (!isset($frag[$k])) continue;
                        $f = preg_match('/\[([a-z0-9_]+)\]$/', $frag[$k], $mm) ? $mm[1] : '';
                        $read[$k] = isset($with[$f]) && is_string($with[$f]) ? trim($with[$f]) : '';
                    }
                    $in = GrowthReference::inputsFor($frag, $read, $entry, $table);
                    if ($in['state'] !== 'ok') {
                        $p = GrowthReference::plausible($m['y'], $frag['rangePlausibleLo'] ?? null, $frag['rangePlausibleHi'] ?? null, $m['exact']);
                        return $p !== null ? $p : 'not evaluated';
                    }
                    $z = GrowthReference::zScore($entry, $table, $in['sex'], $in['x'], $m['y'] + $in['yAdd']);
                    if ($z['state'] !== 'ok') return 'no row';
                    $r = Logic::rangeVerdict($spec, $z['z']);
                    return ($r['tier'] === 'ok' ? 'ok' : $r['reason']) . ', z ' . $z['z'];
                }
                $r = Logic::rangeVerdict($spec, $input);
                return $r['tier'] === 'ok' ? 'ok' : ($r['tier'] === 'inert' ? 'blank' : $r['reason']);
            }
            if ($type === 'delta') {
                list($value, $earlier) = self::deltaSides($input);
                $spec = ['max' => $frag['deltaMax'] ?? null, 'maxPct' => $frag['deltaMaxPct'] ?? null,
                         'direction' => $frag['deltaDirection'] ?? 'both', 'decimalComma' => false, 'earlierComma' => false];
                $r = Logic::deltaVerdict($spec, $value, $earlier);
                return $r['verdict'] === 'inert' ? 'blank' : ($r['verdict'] === 'unknown' ? $r['reason'] : $r['verdict']);
            }
            if ($type === 'constraint') {
                $p = Logic::parse($frag['assert'], $copts);
                $cs = !empty($frag['exact']) ? Logic::EXACT : !empty($frag['caseSensitive']);
                return Logic::evaluate($p['ast'], $with, Logic::BLANK_PASSES, $cs) ? 'holds' : 'violated';
            }
            if ($type === 'required') {
                return Logic::isBlank($input) ? 'missing' : 'ok';
            }
            if ($type === 'confirm') {
                $of = $frag['confirmOf'][0] ?? '';
                $first = isset($with[$of]) && is_string($with[$of]) ? $with[$of] : '';
                $spec = ['digits' => ($frag['confirmCompare'] ?? '') === 'digits', 'caseSensitive' => !empty($frag['caseSensitive'])];
                return Logic::confirmVerdict($spec, $first, $input);
            }
            if ($type === 'exists') {
                if (!isset($frag['existsWhere'])) throw new \InvalidArgumentException('only a @UVEXISTS rule with "where" can be tested offline');
                $p = Logic::parse((string) $frag['existsWhere'], $copts);
                return AnnotationRules::existsWhereHolds($p['ast'], $with, !empty($frag['caseSensitive'])) ? 'found' : 'filtered';
            }
            if ($type === 'choices') {
                if (isset($frag['choicesHide'])) return 'hide: ' . implode(', ', $frag['choicesHide']);
                if (isset($frag['choicesShow'])) return 'show: ' . implode(', ', $frag['choicesShow']);
                return 'all shown';
            }
            if ($type === 'window') {
                $today = $with['today'] ?? $opts['today'] ?? null;
                $kw = isset($frag['windowAnchor']) && is_string($frag['windowAnchor']) ? $frag['windowAnchor'] : null;
                $vtype = preg_match('/\d \d\d:\d\d:\d\d$/', $input) ? 'datetime_seconds' : (preg_match('/\d \d\d:\d\d$/', $input) ? 'datetime' : 'date');
                $anchor = null; $ftype = null;
                if ($kw === 'today' || $kw === 'now') {
                    if ($today === null) throw new \InvalidArgumentException('this rule counts from today: give --today YYYY-MM-DD');
                    $anchor = $kw === 'today' ? $today : $today . ' 12:00';
                    $ftype = $kw === 'today' ? 'date' : 'datetime';
                } elseif ($kw !== null) {
                    $anchor = $kw; $ftype = strlen($kw) > 10 ? 'datetime' : 'date';
                } elseif (isset($frag['windowFrom'])) {
                    $f = preg_match('/\[([A-Za-z0-9_]+)\]$/', $frag['windowFrom'], $mm) ? $mm[1] : '';
                    $anchor = isset($with[$f]) && is_string($with[$f]) ? $with[$f] : '';
                    $ftype = preg_match('/\d \d\d:\d\d:\d\d$/', $anchor) ? 'datetime_seconds' : (preg_match('/\d \d\d:\d\d/', $anchor) ? 'datetime' : 'date');
                }
                $spec = ['lo' => $frag['windowLo'] ?? null, 'hi' => $frag['windowHi'] ?? null, 'unit' => $frag['windowUnit'] ?? 'days',
                         'period' => $frag['windowPeriod'] ?? null, 'offLo' => $frag['windowOffLo'] ?? 0, 'offHi' => $frag['windowOffHi'] ?? 0,
                         'weekStart' => $frag['windowWeekStart'] ?? 'monday', 'notFuture' => !empty($frag['windowNotFuture']),
                         'notPast' => !empty($frag['windowNotPast']), 'type' => $vtype, 'fromType' => $ftype];
                if (($spec['notFuture'] || $spec['notPast']) && $today === null) {
                    throw new \InvalidArgumentException('notFuture/notPast need a today: give --today YYYY-MM-DD');
                }
                // "now" is taken as noon of --today: a whole day either side, so a date-only test
                // never lands on the other side of midnight by accident
                $clock = $today === null ? null : ['today' => $today, 'now' => $today . ' 12:00:00'];
                $r = TemporalLogic::windowVerdict($spec, $input, 'ymd', $anchor, 'ymd', $clock);
                return $r['verdict'];
            }
            throw new \InvalidArgumentException('a ' . ModeRegistry::tag(ModeRegistry::modeOfType($type)) . ' rule has no offline verdict here; test it on a REDCap test project');
        };
        return [$gate, $verdict];
    }

    /**
     * Null when the rule has an offline verdict here, else why not: @UVUNIQUE,
     * @UVCOUNTER, @UVWRITEONCE and @UVJUSTIFY need saved records, and so does
     * a @UVEXISTS rule without "where".
     */
    public static function offlineGap(array $frag)
    {
        $type = $frag['type'] ?? 'single';
        $offline = ['single', 'pooled', 'range', 'delta', 'constraint', 'required', 'confirm', 'choices', 'window'];
        if (in_array($type, $offline, true) || ($type === 'exists' && isset($frag['existsWhere']))) return null;
        return 'no offline verdict for ' . ModeRegistry::tag(ModeRegistry::modeOfType($type)) . ($type === 'exists' ? ' without "where"' : '')
            . '; test on a REDCap test project';
    }

    /** [value, earlier] of a @UVDELTA case "<value> from <earlier>"; either side may be '' or "" (or left out) for a blank. */
    private static function deltaSides($input)
    {
        if (!preg_match('/^(.*?)(?:^|\s)from(?:\s+(.*))?$/is', $input, $mm)) {
            throw new \InvalidArgumentException('a @UVDELTA case is "<value> from <earlier>" (use \'\' for a blank side)');
        }
        $blank = function ($s) { $s = trim((string) $s); return ($s === "''" || $s === '""') ? '' : $s; };
        return [$blank($mm[1]), $blank($mm[2] ?? '')];
    }
}
