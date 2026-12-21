<?php
/**
 * ModeRegistry — the validation modes, read from php/modes.json.
 *
 * Each action tag configures one MODE (check, constraint, required, unique,
 * choices, ...). Before this class every place that cared about modes kept
 * its own list: the tag map, the field-type gates, the branch keys, the
 * condition keys, the client keys, the dispatcher. A new mode had to be added
 * to about a dozen of them by hand, and the ones that were missed failed
 * quietly. Now the list lives in one JSON file; this class serves it to PHP and
 * tests/gen_mode_registry.cjs writes the browser's copy into js/engine.js.
 *
 * A missing or malformed file throws. getRules() does not memoize a failure, so
 * the next request tries again, and a page never runs with a partial registry.
 *
 * Pure static class with no REDCap dependency; tests/registry_php.php pins it
 * against frozen copies of the maps it replaced.
 */

namespace INSPIRE\UniversalValidator;

require_once __DIR__ . '/Logic.php';

final class ModeRegistry
{
    /** Keys every audit log entry already has (UniversalValidator::logInvalid, auditRule). */
    const RESERVED_LOG_KEYS = ['field', 'type', 'algorithm', 'reason', 'instrument', 'event_id', 'instance', 'record',
        'record_hmac', 'hmac_unavailable', 'value', 'value_hmac', 'as_of', 'z', 'reference', 'vs', 'justified_by', 'reason_stale'];
    /** Keys every scan violation already has (UniversalValidator::scanRecord, FindingRowMapper). */
    const RESERVED_SCAN_KEYS = ['record', 'event_id', 'instance', 'field', 'type', 'reason', 'rule', 'value', 'valueWithheld',
        'valueState', 'locus', 'instrument', 'dag', 'branch', 'z', 'reference', 'ruleSource', 'findingId',
        'justified', 'justifiedBy', 'reasonStale'];
    /** @var array|null the decoded, checked file */
    private static $data = null;
    /** @var array derived maps, built once per request */
    private static $memo = [];
    /** @var string|null test override for the file path */
    private static $path = null;

    /** Point the registry at another file (tests only). null restores the default. */
    public static function useFile($path)
    {
        self::$path = $path;
        self::$data = null;
        self::$memo = [];
    }

    /** The decoded file. Throws \RuntimeException on a missing or malformed file. */
    private static function data()
    {
        if (self::$data !== null) return self::$data;
        $file = self::$path !== null ? self::$path : __DIR__ . '/modes.json';
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException('mode registry ' . basename($file) . ' could not be read');
        }
        $j = json_decode($raw, true);
        if (!is_array($j) || !isset($j['modes']) || !is_array($j['modes']) || !$j['modes']) {
            throw new \RuntimeException('mode registry ' . basename($file) . ' is not valid JSON with a "modes" list');
        }
        $byMode = [];
        $seenTypes = [];
        $seenTags = [];
        foreach ($j['modes'] as $i => $m) {
            foreach (['mode', 'tag', 'defaultType', 'parser', 'evaluator'] as $k) {
                if (!isset($m[$k]) || !is_string($m[$k]) || $m[$k] === '') {
                    throw new \RuntimeException('mode registry entry ' . ($i + 1) . ' has no "' . $k . '"');
                }
            }
            foreach (['types', 'branchKeys', 'clientKeys', 'refKeys', 'needs'] as $k) {
                if (!isset($m[$k]) || !is_array($m[$k])) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has no "' . $k . '" list');
                }
            }
            if (!isset($m['missingCodes']) || !in_array($m['missingCodes'], ['skip', 'answer'], true)) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has no "missingCodes" of skip or answer');
            }
            if (!array_key_exists('justify', $m) || !is_bool($m['justify'])) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has no "justify" of true or false');
            }
            if (isset($m['serverKeys']) && !is_array($m['serverKeys'])) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has a serverKeys that is not a list');
            }
            if (isset($m['surveySave']) && $m['surveySave'] !== 'complete') {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has a surveySave that is not complete');
            }
            if (isset($m['blankInert']) && !is_bool($m['blankInert'])) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has a blankInert that is not true or false');
            }
            if (isset($m['bareValue']) && !in_array($m['bareValue'], ['token', 'condition'], true)) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has a bareValue that is not token or condition');
            }
            if (isset($m['textKeys'])) {
                // A text key's other languages travel under "i18n", so a mode
                // that has one must carry "i18n" to its branches and the page.
                $tk = $m['textKeys'];
                if (!is_array($tk) || array_values($tk) !== $tk || array_filter($tk, function ($k) { return !is_string($k) || $k === ''; })
                        || !in_array('i18n', $m['branchKeys'], true) || !in_array('i18n', $m['clientKeys'], true)) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a textKeys that is not a list of key names, or does not list "i18n" in its branchKeys and clientKeys');
                }
            }
            if (isset($m['staffOnlyKeys'])) {
                // keys the page gets, except on a survey (clientShape)
                $so = $m['staffOnlyKeys'];
                if (!is_array($so) || array_values($so) !== $so
                        || array_filter($so, function ($k) use ($m) { return !is_string($k) || !in_array($k, $m['clientKeys'], true); })) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a staffOnlyKeys that is not a list of its clientKeys');
                }
            }
            if (isset($m['surveyOptInKeys'])) {
                // keys the page gets, except on a survey for a rule not opted into surveys (clientShape)
                $oi = $m['surveyOptInKeys'];
                $sent = array_merge($m['clientKeys'], (isset($m['textKeys']) && is_array($m['textKeys'])) ? $m['textKeys'] : []);
                if (!is_array($oi) || array_values($oi) !== $oi
                        || array_filter($oi, function ($k) use ($sent) { return !is_string($k) || !in_array($k, $sent, true); })) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a surveyOptInKeys that is not a list of its clientKeys and textKeys');
                }
            }
            if (isset($m['scan']['reasonMessages'])) {
                // reason => one of the mode's text keys: the report explains a
                // finding of that reason with it (ScanDimensions, MessageCatalog).
                $rm = $m['scan']['reasonMessages'];
                $tk = isset($m['textKeys']) && is_array($m['textKeys']) ? $m['textKeys'] : [];
                if (!is_array($rm) || !$rm || array_values($rm) === $rm
                        || array_filter($rm, function ($k) use ($tk) { return !is_string($k) || !in_array($k, $tk, true); })) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a scan.reasonMessages that is not reason => one of its textKeys');
                }
            }
            if (isset($m['returns'])) {
                $rt = $m['returns'];
                if (!is_array($rt) || !isset($rt['method'], $rt['targets']) || !is_string($rt['method']) || $rt['method'] === ''
                        || !is_string($rt['targets']) || !in_array($rt['targets'], $m['branchKeys'], true)) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a returns that is not a method name and one of its branchKeys');
                }
                if ((isset($rt['noSave']) && (!is_string($rt['noSave']) || $rt['noSave'] === ''))
                        || (isset($rt['noSurveySave']) && !is_bool($rt['noSurveySave']))
                        || (isset($rt['scanCompare']) && !is_bool($rt['scanCompare']))) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a returns whose noSave is not a setting name, or whose noSurveySave or scanCompare is not true or false');
                }
            }
            if (isset($m['uniformBranchKeys'])) {
                $u = $m['uniformBranchKeys'];
                if (!is_array($u) || array_values($u) === $u && $u) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a uniformBranchKeys that is not a key => option name map');
                }
                foreach ($u as $k => $name) {
                    if (!in_array($k, $m['branchKeys'], true) || !is_string($name) || $name === '') {
                        throw new \RuntimeException('mode "' . $m['mode'] . '" has a uniformBranchKeys entry that is not one of its branchKeys');
                    }
                }
            }
            if (isset($m['branchGroup'])) {
                $g = $m['branchGroup'];
                if (!is_array($g) || !isset($g['key'], $g['name']) || !is_string($g['name']) || $g['name'] === ''
                    || !in_array($g['key'], $m['branchKeys'], true)
                    || (isset($g['surveyOpaque']) && !is_bool($g['surveyOpaque']))
                    || array_diff(array_keys($g), ['key', 'name', 'surveyOpaque'])) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a branchGroup that is not {key: one of its branchKeys, name, surveyOpaque?: bool}');
                }
            }
            if (isset($m['findingKeys'])) {
                // finding key => where it goes: "log" (the audit log entry's key)
                // and/or "scan" (the scan violation's key)
                $fk = $m['findingKeys'];
                if (!is_array($fk) || !$fk || array_values($fk) === $fk) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a findingKeys that is not a finding key => {log, scan} map');
                }
                foreach ($fk as $k => $to) {
                    if (!is_string($k) || $k === '' || !is_array($to) || !$to || array_diff(array_keys($to), ['log', 'scan'])
                            || array_filter($to, function ($v) { return !is_string($v) || !preg_match('/^[a-z][a-zA-Z_]*$/D', $v); })) {
                        throw new \RuntimeException('mode "' . $m['mode'] . '" has a findingKeys entry that is not {log?: key, scan?: key}');
                    }
                    // a key the entry already gives would be overwritten, or would
                    // carry a raw value past the log-values setting ("value")
                    foreach (['log' => self::RESERVED_LOG_KEYS, 'scan' => self::RESERVED_SCAN_KEYS] as $where => $taken) {
                        if (isset($to[$where]) && in_array($to[$where], $taken, true)) {
                            throw new \RuntimeException('mode "' . $m['mode'] . '" maps a finding key to the ' . $where . ' key "' . $to[$where] . '", which the module already writes');
                        }
                    }
                }
            }
            if (array_key_exists('when', $m) && $m['when'] !== false) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has a "when" that is not false (leave it out for a mode that takes a condition)');
            }
            if (isset($m['lock'])) {
                // the page keeps the field's value; returnWhy refuses a lock on a returned field
                $lk = $m['lock'];
                if (!is_array($lk) || array_keys($lk) !== ['returnWhy'] || !is_string($lk['returnWhy'])
                        || strpos($lk['returnWhy'], '{field}') === false || strpos($lk['returnWhy'], '{by}') === false) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a lock that is not {returnWhy: a text naming {field} and {by}}');
                }
            }
            if (!isset($m['eligibility']['fieldTypes']) || !is_array($m['eligibility']['fieldTypes'])) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" has no eligibility.fieldTypes');
            }
            if (isset($byMode[$m['mode']])) throw new \RuntimeException('mode "' . $m['mode'] . '" is listed twice');
            if (isset($seenTags[strtolower($m['tag'])])) throw new \RuntimeException('tag ' . $m['tag'] . ' is listed twice');
            if (!in_array($m['defaultType'], $m['types'], true)) {
                throw new \RuntimeException('mode "' . $m['mode'] . '" default type is not one of its types');
            }
            foreach ($m['types'] as $t) {
                if (isset($seenTypes[$t])) throw new \RuntimeException('type "' . $t . '" belongs to two modes');
                $seenTypes[$t] = true;
            }
            foreach ($m['refKeys'] as $rk) {
                if (!isset($rk['key'], $rk['kind']) || !in_array($rk['kind'], ['cond', 'fieldList', 'operand'], true)
                    || ($rk['kind'] === 'operand' && (!isset($rk['op'], $rk['value'])
                        || !is_string($rk['op']) || !is_string($rk['value'])))
                    || (isset($rk['withholdIf']) && (!self::isKeyList($rk['withholdIf']) || $rk['kind'] !== 'operand'))
                    || (isset($rk['arith']) && ($rk['arith'] !== true || $rk['kind'] !== 'cond'))
                    || (isset($rk['exact']) && ($rk['exact'] !== true || $rk['kind'] !== 'operand'))) {
                    throw new \RuntimeException('mode "' . $m['mode'] . '" has a malformed refKeys entry');
                }
                if (isset($rk['nearest'])) {
                    // {unless: a branch key, found: a client key, staff only}: where the value was found may name an event
                    $nr = $rk['nearest'];
                    if ($rk['kind'] !== 'operand' || !is_array($nr) || array_keys($nr) !== ['unless', 'found']
                            || !is_string($nr['unless']) || !in_array($nr['unless'], $m['branchKeys'], true)
                            || !is_string($nr['found']) || !in_array($nr['found'], $m['clientKeys'], true)
                            || !in_array($nr['found'], isset($m['staffOnlyKeys']) && is_array($m['staffOnlyKeys']) ? $m['staffOnlyKeys'] : [], true)) {
                        throw new \RuntimeException('mode "' . $m['mode'] . '" has a refKeys "nearest" that is not {unless: one of its branchKeys, found: one of its staffOnlyKeys}');
                    }
                }
            }
            $seenTags[strtolower($m['tag'])] = true;
            $byMode[$m['mode']] = $m;
        }
        if (!isset($byMode['check'])) throw new \RuntimeException('mode registry has no "check" mode');
        $j['byMode'] = $byMode;
        if (!isset($j['common']['refKeys']) || !is_array($j['common']['refKeys'])) $j['common']['refKeys'] = [];
        if (isset($j['common']['surveyShape'])) {
            $ss = $j['common']['surveyShape'];
            $isList = function ($v) { return is_array($v) && array_values($v) === $v && !array_filter($v, function ($k) { return !is_string($k) || $k === ''; }); };
            if (!is_array($ss) || (isset($ss['drop']) && !$isList($ss['drop'])) || (isset($ss['presence']) && !$isList($ss['presence']))
                    || (isset($ss['conditionText']) && (!is_string($ss['conditionText']) || $ss['conditionText'] === ''))
                    || (isset($ss['configErrorText']) && (!is_string($ss['configErrorText']) || $ss['configErrorText'] === ''))) {
                throw new \RuntimeException('common.surveyShape is not lists of key names (drop, presence) and texts (conditionText, configErrorText)');
            }
        }
        self::$data = $j;
        return self::$data;
    }

    private static function memo($key, callable $build)
    {
        if (!array_key_exists($key, self::$memo)) self::$memo[$key] = $build();
        return self::$memo[$key];
    }

    /** Every mode entry, in file order. */
    public static function all()
    {
        return self::data()['modes'];
    }

    /** One mode's entry; throws for an unknown mode name. */
    public static function mode($mode)
    {
        $d = self::data();
        if (!isset($d['byMode'][$mode])) throw new \InvalidArgumentException('unknown mode "' . $mode . '"');
        return $d['byMode'][$mode];
    }

    /**
     * The validation MODE a rule's "type" belongs to. Unknown, empty and
     * missing types are the check mode, which then refuses a type it does not
     * know ('"type" must be "single" or "pooled"').
     */
    public static function modeOfType($type)
    {
        $map = self::memo('typeMode', function () {
            $out = [];
            foreach (self::all() as $m) foreach ($m['types'] as $t) $out[$t] = $m['mode'];
            return $out;
        });
        return (is_string($type) && isset($map[$type])) ? $map[$type] : 'check';
    }

    /** The types of one mode. */
    public static function types($mode)
    {
        return self::mode($mode)['types'];
    }

    /** tag => mode, in file order (the order annotations are read). */
    public static function tagMap()
    {
        return self::memo('tagMap', function () {
            $out = [];
            foreach (self::all() as $m) $out[$m['tag']] = $m['mode'];
            return $out;
        });
    }

    /** The action tag of a mode. */
    public static function tag($mode)
    {
        return self::mode($mode)['tag'];
    }

    /** The action tag a rule or fragment of this type came from. */
    public static function tagOfType($type)
    {
        return self::tag(self::modeOfType($type));
    }

    /**
     * Per-rule keys a branch inherits from its source rule: the union of every
     * mode's branchKeys, in file order.
     */
    public static function branchKeys()
    {
        return self::memo('branchKeys', function () {
            $out = [];
            foreach (self::all() as $m) foreach ($m['branchKeys'] as $k) $out[$k] = true;
            return array_keys($out);
        });
    }

    /** Keys the browser engine copies from a rule: the union of every mode's clientKeys. */
    public static function clientKeys()
    {
        return self::memo('clientKeys', function () {
            $out = [];
            foreach (self::all() as $m) foreach ($m['clientKeys'] as $k) $out[$k] = true;
            return array_keys($out);
        });
    }

    /**
     * Rule keys of a mode that an annotation may give as a map of language id
     * to text (modes.json "textKeys"); [] when the mode has none.
     */
    public static function textKeys($mode)
    {
        $m = self::mode($mode);
        return (isset($m['textKeys']) && is_array($m['textKeys'])) ? $m['textKeys'] : [];
    }

    /**
     * Branch keys that every rule sharing one field must give the same value,
     * per mode: mode => [key => the option name a refusal shows]. Branching
     * refuses a field whose sharing rules differ on one (Branching::conflictOf).
     */
    public static function uniformBranchKeys($mode)
    {
        $m = self::mode($mode);
        return (isset($m['uniformBranchKeys']) && is_array($m['uniformBranchKeys'])) ? $m['uniformBranchKeys'] : [];
    }

    /**
     * The branch key whose value splits a mode's rules on one field into
     * groups that each branch on their own (php/Branching.php), or null when
     * the mode has none: @UVRANGE's "reference", so one field can be checked
     * against several growth references at once.
     */
    public static function branchGroup($mode)
    {
        $m = self::mode($mode);
        return isset($m['branchGroup']['key']) ? $m['branchGroup']['key'] : null;
    }

    /** Whether the mode's rules take a condition ("when", "caseSensitive"); php/modes.json "when": false says no. */
    public static function takesWhen($mode)
    {
        $m = self::mode($mode);
        return !(is_array($m) && array_key_exists('when', $m) && $m['when'] === false);
    }

    /** The option name a branch-group refusal shows ("reference"), or null. */
    public static function branchGroupName($mode)
    {
        $m = self::mode($mode);
        return isset($m['branchGroup']['name']) ? $m['branchGroup']['name'] : null;
    }

    /**
     * Keys the server reads and the page must never carry (the union of every
     * mode's optional serverKeys): where an @UVEXISTS lookup searches is
     * re-read from the stored rule by the endpoint, so the page has no use for
     * it and a survey respondent has no business seeing it.
     */
    public static function serverKeys()
    {
        return self::memo('serverKeys', function () {
            $out = [];
            foreach (self::all() as $m) {
                foreach ((isset($m['serverKeys']) && is_array($m['serverKeys'])) ? $m['serverKeys'] : [] as $k) $out[$k] = true;
            }
            return array_keys($out);
        });
    }

    /**
     * Client keys a survey page never shows (each mode's optional
     * staffOnlyKeys): the @UVEXISTS "whereMessage" explains an answer only
     * staff get, and often restates the condition, so a survey page does not
     * carry it, nor its other languages.
     */
    public static function staffOnlyKeys()
    {
        return self::memo('staffOnlyKeys', function () {
            $out = [];
            foreach (self::all() as $m) {
                foreach ((isset($m['staffOnlyKeys']) && is_array($m['staffOnlyKeys'])) ? $m['staffOnlyKeys'] : [] as $k) $out[$k] = true;
            }
            return array_keys($out);
        });
    }

    /**
     * What a survey page's config keeps of a rule (php/modes.json
     * common.surveyShape): the keys dropped, the keys kept only as present,
     * the text that replaces a condition whose AST is sent, and the text of a
     * configuration error.
     *
     * @return array{drop: string[], presence: string[], conditionText: string, closedText: string, configErrorText: string}
     */
    public static function surveyShape()
    {
        return self::memo('surveyShape', function () {
            $s = isset(self::data()['common']['surveyShape']) && is_array(self::data()['common']['surveyShape'])
                ? self::data()['common']['surveyShape'] : [];
            $list = function ($k) use ($s) {
                return (isset($s[$k]) && is_array($s[$k])) ? array_values(array_filter($s[$k], 'is_string')) : [];
            };
            $text = function ($k, $fallback) use ($s) {
                return (isset($s[$k]) && is_string($s[$k]) && $s[$k] !== '') ? $s[$k] : $fallback;
            };
            return [
                'drop' => $list('drop'),
                'presence' => $list('presence'),
                'conditionText' => $text('conditionText', '(condition)'),
                'closedText' => $text('closedText', '(an answer on a form you may not open)'),
                'configErrorText' => $text('configErrorText', 'this check is not set up correctly.'),
            ];
        });
    }

    /**
     * A rule as the page may see it: every server key removed, on the rule and
     * on each branch. On a survey page ($survey) the page is public and shows a
     * respondent no rule detail, so its config carries none either (LIVE-2,
     * AST-5, CHO-6, WIN-3):
     *   - a rule with a configuration error keeps only its type, its fields
     *     and a generic text: the error names fields, codes and conditions;
     *   - the staff-only keys go, with their languages under "i18n", and so do
     *     surveyShape's "drop" keys (the reasons a rule is not checked);
     *   - surveyShape's "presence" keys keep only that they are there: the
     *     fields read when the page was built make a rule advisory, and their
     *     names are shown on staff forms only;
     *   - a condition whose AST is sent loses its text, which next to a
     *     settled ["const", true] states a saved value of another form; a rule
     *     deferred as a whole, whose conditions are never read
     *     (QRID_activeVariants), sends the placeholder with ["const", true]
     *     in place of its AST, a constant no saved value chose;
     *   - a branch group named after what the rule reads (branchGroup
     *     surveyOpaque: @UVDELTA's "vs" and direction) travels as g1, g2, ...
     * On a staff form a condition that reads a form this person may not open
     * ("_closed", set where the conditions are settled) loses its text in the
     * same way, for the words of surveyShape's "closedText" (CHOICES-10).
     */
    public static function clientShape(array $r, $survey = false)
    {
        if ($survey && isset($r['configError']) && is_string($r['configError']) && $r['configError'] !== '') {
            return [
                'type' => isset($r['type']) && is_string($r['type']) ? $r['type'] : 'single',
                'fields' => (isset($r['fields']) && is_array($r['fields'])) ? array_values($r['fields']) : [],
                'configError' => self::surveyShape()['configErrorText'],
            ];
        }
        $drop = $survey ? array_merge(self::serverKeys(), self::staffOnlyKeys(), self::surveyShape()['drop']) : self::serverKeys();
        // A rule that does not answer survey respondents (surveyOptIn) is
        // never checked there: the keys only an opted-in rule's page uses go too.
        if ($survey && !self::surveyOptIn($r)) $drop = array_merge($drop, self::surveyOptInKeys(isset($r['type']) ? $r['type'] : ''));
        $whole = !empty($r['deferred']) && empty($r['deferredOnSave']);
        $strip = function (array $x) use ($drop, $survey, $whole) {
            $closed = !empty($x['_closed']);
            foreach ($drop as $k) unset($x[$k]);
            unset($x['_closed']);
            if (!$survey && !$closed) return $x;
            $shape = self::surveyShape();
            if ($survey && isset($x['i18n']) && is_array($x['i18n'])) {
                foreach (self::staffOnlyKeys() as $k) unset($x['i18n'][$k]);
                if (!$x['i18n']) unset($x['i18n']);
            }
            foreach ($survey ? $shape['presence'] : [] as $k) {
                if (!isset($x[$k]) || !is_array($x[$k]) || !$x[$k]) continue;
                $x[$k] = array_values($x[$k]) === $x[$k] ? [''] : array_fill_keys(array_keys($x[$k]), '');
            }
            $words = $shape[$survey ? 'conditionText' : 'closedText'];
            foreach (self::refKeys('cond') as $rk) {
                if (!isset($rk['ast'])) continue;
                $tk = $rk['key'];
                $ak = $rk['ast'];
                if (!isset($x[$tk]) || !is_string($x[$tk]) || $x[$tk] === '') continue;
                if ($whole) {
                    // never read, so a fixed constant: the page still sees a
                    // condition (a constraint without one is a set-up error)
                    $x[$tk] = $words;
                    $x[$ak] = ['const', true];
                } elseif (isset($x[$ak]) && is_array($x[$ak]) && $x[$ak]) {
                    $x[$tk] = $words;
                }
            }
            return $x;
        };
        $r = $strip($r);
        if (isset($r['branches']) && is_array($r['branches'])) {
            foreach ($r['branches'] as $i => $b) {
                if (is_array($b)) $r['branches'][$i] = $strip($b);
            }
        }
        // A branch group named after what the rule reads (@UVDELTA: the "vs"
        // reference and the direction) only groups the page's variants. On a
        // survey it travels as g1, g2, ... in order of first appearance, so the
        // page source does not name the field or event an answer is compared
        // with (branchGroup surveyOpaque).
        $key = $survey ? self::surveyOpaqueGroup(isset($r['type']) ? $r['type'] : '') : null;
        if ($key !== null) {
            $ids = [];
            $hide = function (array $x) use ($key, &$ids) {
                if (isset($x[$key]) && is_string($x[$key])) {
                    if (!isset($ids[$x[$key]])) $ids[$x[$key]] = 'g' . (count($ids) + 1);
                    $x[$key] = $ids[$x[$key]];
                }
                return $x;
            };
            $r = $hide($r);
            if (isset($r['branches']) && is_array($r['branches'])) {
                foreach ($r['branches'] as $i => $b) if (is_array($b)) $r['branches'][$i] = $hide($b);
            }
        }
        return $r;
    }

    /**
     * $r without surveyShape's "drop" keys, on the rule and on each branch:
     * why a rule is not checked on the page, which a survey page never shows,
     * for a step that runs after clientShape.
     */
    public static function withoutSurveyTexts(array $r)
    {
        $drop = self::surveyShape()['drop'];
        foreach ($drop as $k) unset($r[$k]);
        if (isset($r['branches']) && is_array($r['branches'])) {
            foreach ($r['branches'] as $i => $b) {
                if (is_array($b)) foreach ($drop as $k) unset($r['branches'][$i][$k]);
            }
        }
        return $r;
    }

    /**
     * The keys a survey page's config drops from a rule of $type that does
     * not answer survey respondents (surveyOptIn): modes.json
     * "surveyOptInKeys", the keys only an opted-in rule's page uses. A survey
     * never checks such a rule, so what it would count, and the message
     * that says it, are no business of the page (@UVUNIQUE "max", which
     * {max} writes into the message).
     */
    private static function surveyOptInKeys($type)
    {
        $mode = self::modeOfType($type);
        foreach (self::all() as $m) {
            if ($m['mode'] !== $mode) continue;
            return (isset($m['surveyOptInKeys']) && is_array($m['surveyOptInKeys'])) ? array_values($m['surveyOptInKeys']) : [];
        }
        return [];
    }

    /** The branch-group key of $type's mode when its values are hidden on a survey, or null. */
    private static function surveyOpaqueGroup($type)
    {
        $mode = self::modeOfType($type);
        foreach (self::all() as $m) {
            if ($m['mode'] !== $mode) continue;
            return !empty($m['branchGroup']['surveyOpaque']) ? $m['branchGroup']['key'] : null;
        }
        return null;
    }

    /** Field-type eligibility of a mode: fieldTypes plus the refusal wording. */
    public static function eligibility($mode)
    {
        return self::mode($mode)['eligibility'];
    }

    /**
     * The annotation-channel refusal for a field type the mode does not
     * support, or null when the type is eligible.
     */
    public static function ineligibleWhy($mode, $fieldType)
    {
        $e = self::eligibility($mode);
        if (in_array($fieldType, $e['fieldTypes'], true)) return null;
        if (isset($e['annotationWhyFor'][$fieldType])) return $e['annotationWhyFor'][$fieldType];
        return strtr($e['annotationWhy'], ['{type}' => (string) $fieldType]);
    }

    /**
     * What each mode's findings carry besides the common keys, for the audit
     * log and the scan: finding key => ['log' => log entry key, 'scan' => scan
     * violation key], either optional (php/modes.json findingKeys). A union
     * over the modes; a key two modes name goes where the first one says.
     */
    public static function findingKeys()
    {
        return self::memo('findingKeys', function () {
            $out = [];
            foreach (self::all() as $m) {
                if (!isset($m['findingKeys'])) continue;
                foreach ($m['findingKeys'] as $k => $to) if (!isset($out[$k])) $out[$k] = $to;
            }
            return $out;
        });
    }

    /**
     * The refusal of a rule of a locking mode (php/modes.json "lock") on a
     * field another rule returns a value to, with {field} and {by} still to
     * fill; null for a mode that locks nothing.
     */
    public static function lockReturnWhy($mode)
    {
        $m = self::mode($mode);
        return isset($m['lock']['returnWhy']) ? $m['lock']['returnWhy'] : null;
    }

    /** Whether the mode locks its fields' values (php/modes.json "lock"). */
    public static function locks($mode)
    {
        $m = self::mode($mode);
        return isset($m['lock']);
    }

    /**
     * Whether a rule of this type finds nothing in an entry where every field
     * of it is blank (php/modes.json "blankInert"). The save audit leaves such
     * an entry out when it looks for the entries a save can change (DELTA-1):
     * a blank weight compares with nothing, whatever the earlier one is.
     */
    public static function blankInert($type)
    {
        return self::mode(self::modeOfType($type))['blankInert'] ?? false;
    }

    /**
     * Whether a reason given under @UVJUSTIFY stands for a broken rule of
     * this mode (php/modes.json "justify").
     */
    public static function justifies($mode)
    {
        return self::mode($mode)['justify'] === true;
    }

    /**
     * The reason fields a rule reads for its fields: the values of the
     * "justifyBy" map (field => reason field) that UniversalValidator::applyJustify
     * writes on a rule of a mode a reason stands for.
     *
     * @return string[]
     */
    public static function justifyFields(array $r)
    {
        $out = [];
        if (isset($r['justifyBy']) && is_array($r['justifyBy'])) {
            foreach ($r['justifyBy'] as $f => $reason) if (is_string($reason) && $reason !== '') $out[$reason] = true;
        }
        return array_keys($out);
    }

    /** A per-mode method name from the "hooks" block, or null. */
    public static function hook($mode, $phase)
    {
        $m = self::mode($mode);
        return (isset($m['hooks'][$phase]) && is_string($m['hooks'][$phase])) ? $m['hooks'][$phase] : null;
    }

    /**
     * What a REDCap Missing Data Code in a checked field means to the mode:
     * 'skip' (the value is not an answer to judge; nothing is checked) or
     * 'answer' (it counts as filled in, as for @UVREQUIRED).
     */
    /**
     * How an unquoted, non-JSON tag value ends: 'condition' for the tags whose
     * bare value IS a condition (read whole, see Logic::parsePrefix), else
     * 'token' (the first space ends it).
     */
    public static function bareValue($mode)
    {
        $m = self::mode($mode);
        return isset($m['bareValue']) ? $m['bareValue'] : 'token';
    }

    public static function missingCodes($mode)
    {
        return self::mode($mode)['missingCodes'];
    }

    /**
     * Whether rules of $type judge a survey response only once it is complete
     * (php/modes.json "surveySave": "complete"; REQ-5, REQ-7).
     */
    public static function waitsForCompleteSurvey($type)
    {
        $m = self::mode(self::modeOfType((string) $type));
        return isset($m['surveySave']) && $m['surveySave'] === 'complete';
    }

    /**
     * What a survey page needs to let a save that does not finish the response
     * through (REQ-7): the names of those buttons (common.partialSaveButtons)
     * and the rule types that wait for a complete response. Null when no type
     * waits.
     *
     * @return array{buttons: string[], types: string[]}|null
     */
    public static function partialSave()
    {
        return self::memo('partialSave', function () {
            $c = isset(self::data()['common']['partialSaveButtons']) && is_array(self::data()['common']['partialSaveButtons'])
                ? array_values(array_filter(self::data()['common']['partialSaveButtons'], 'is_string')) : [];
            $types = [];
            foreach (self::data()['modes'] as $m) {
                if (isset($m['surveySave']) && $m['surveySave'] === 'complete') {
                    foreach ($m['types'] as $t) $types[] = $t;
                }
            }
            return ($c && $types) ? ['buttons' => $c, 'types' => $types] : null;
        });
    }

    /** Whether the mode needs a runtime service ('transport', 'clock'). */
    public static function needs($mode, $what)
    {
        return in_array($what, self::mode($mode)['needs'], true);
    }

    /** Whether any live (non-config-error) rule in the list needs $what. */
    public static function rulesNeed(array $rules, $what)
    {
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            if (self::needs(self::modeOfType(isset($r['type']) ? $r['type'] : ''), $what)) return true;
        }
        return false;
    }

    /**
     * Whether a rule answers survey respondents: its mode's opt-in key, named
     * "<mode>Surveys" (uniqueSurveys, existsSurveys), is set on the rule or
     * on one of its branches.
     */
    public static function surveyOptIn(array $rule)
    {
        $key = self::modeOfType(isset($rule['type']) ? $rule['type'] : '') . 'Surveys';
        if (!empty($rule[$key])) return true;
        foreach ((isset($rule['branches']) && is_array($rule['branches'])) ? $rule['branches'] : [] as $b) {
            if (is_array($b) && !empty($b[$key])) return true;
        }
        return false;
    }

    /**
     * rulesNeed() for a survey page: only a live rule that answers survey
     * respondents counts. The page of a rule that does not is inert there
     * (the engine asks nothing), so it needs no transport (FRM-8).
     */
    public static function rulesNeedOnSurvey(array $rules, $what)
    {
        foreach ($rules as $r) {
            if (!is_array($r) || !empty($r['configError'])) continue;
            if (self::needs(self::modeOfType(isset($r['type']) ? $r['type'] : ''), $what) && self::surveyOptIn($r)) return true;
        }
        return false;
    }

    /** The findings method of a mode (a UniversalValidator method name). */
    public static function evaluator($mode)
    {
        return self::mode($mode)['evaluator'];
    }

    /**
     * What a mode's rules write besides judging: ["method" => the
     * UniversalValidator method that works the values out, "targets" => the
     * rule key holding value name => field name, optionally "noSave" => the
     * project setting that turns the write on save off, "noSurveySave" =>
     * true when a survey respondent's save writes nothing, "startedForm" =>
     * true when the values go only into a form that has data, "sameNumber"], or
     * null for a mode that writes nothing (php/modes.json "returns").
     */
    public static function returns($mode)
    {
        $m = self::mode($mode);
        return (isset($m['returns']) && is_array($m['returns'])) ? $m['returns'] : null;
    }

    /**
     * Every field a rule writes to: the fields its "targets" key names, on the
     * rule and on each branch. These are the fields the rule owns, so the ones
     * it clears when no branch applies. Empty for a mode that writes nothing.
     * With $group, only the branches of that branch group (the value of the
     * mode's "branchGroup" key, '' for none): each group owns its own fields.
     *
     * @return string[]
     */
    public static function returnFields(array $r, $group = null)
    {
        $mode = self::modeOfType(isset($r['type']) ? $r['type'] : '');
        $ret = self::returns($mode);
        if ($ret === null) return [];
        $nodes = [$r];
        if (isset($r['branches']) && is_array($r['branches'])) {
            foreach ($r['branches'] as $b) if (is_array($b)) $nodes[] = $b;
        }
        $key = $group === null ? null : self::branchGroup($mode);
        $out = [];
        foreach ($nodes as $n) {
            if ($group !== null && (string) (($key !== null && isset($n[$key]) && is_scalar($n[$key])) ? $n[$key] : '') !== (string) $group) continue;
            if (!isset($n[$ret['targets']]) || !is_array($n[$ret['targets']])) continue;
            foreach ($n[$ret['targets']] as $f) if (is_string($f) && $f !== '') $out[$f] = true;
        }
        return array_keys($out);
    }

    /** Whether a mode's rules carry a check-character algorithm. */
    public static function hasAlgorithm($mode)
    {
        return !empty(self::mode($mode)['hasAlgorithm']);
    }

    /**
     * Whether an operand that cannot be resolved is withheld rather than
     * switching the rule off: its refKeys entry names a rule key
     * ("withholdIf") that is true on $rule (a rule or one branch).
     */
    public static function withholds(array $rk, array $rule)
    {
        if (!isset($rk['withholdIf'])) return false;
        foreach ((array) $rk['withholdIf'] as $k) {
            if (!empty($rule[$k])) return true;
        }
        return false;
    }

    /**
     * Whether an operand's "previous" event or instance is the nearest
     * earlier one that holds a value (AddressResolver::resolveNearest): its
     * refKeys entry says so ("nearest"), unless the rule key it names
     * ("unless") is true on $rule (a rule or one branch). The answer is the
     * key the compiled rule says where the value was found under ("found"),
     * or null for an operand read from the slot right before.
     */
    public static function nearestKey(array $rk, array $rule)
    {
        if (!isset($rk['nearest']['found']) || !empty($rule[$rk['nearest']['unless']])) return null;
        return $rk['nearest']['found'];
    }

    /**
     * A rule key, or a non-empty list of them (withholdIf). @UVWINDOW lists
     * notFuture and notPast: either one is checked without the "from" date,
     * so either keeps the rule live when that date cannot be read (WIN-1).
     */
    private static function isKeyList($v)
    {
        if (is_string($v)) return $v !== '';
        if (!is_array($v) || !$v || array_values($v) !== $v) return false;
        foreach ($v as $k) {
            if (!is_string($k) || $k === '') return false;
        }
        return true;
    }

    /**
     * Whether a mode's page factory turns only the parts of a rule that read a
     * snapshot advisory (modes.json "snapshotAdvisory"), so the extended path
     * need not turn the whole rule's blockSave off.
     */
    public static function snapshotAdvisory($mode)
    {
        return !empty(self::mode($mode)['snapshotAdvisory']);
    }

    /** Whether the module's Configure dialog can set up rules of this mode. */
    public static function inDialog($mode)
    {
        return !empty(self::mode($mode)['dialog']);
    }

    /** The scan report's "Issue" label for a finding of this type and reason. */
    public static function issueLabel($type, $reason = '')
    {
        $labels = self::mode(self::modeOfType($type))['scan']['issueLabels'] ?? [];
        $reason = (string) $reason;
        if ($reason !== '' && isset($labels[$reason])) return $labels[$reason];
        return isset($labels['*']) ? $labels['*'] : 'Wrong value';
    }

    /**
     * reason => rule key: the reasons of this type whose findings a report
     * explains with a text key of their own instead of "message"
     * (scan.reasonMessages of the type's mode; @UVEXISTS "filtered" =>
     * "whereMessage").
     */
    public static function reasonMessageKeys($type)
    {
        $scan = self::mode(self::modeOfType($type))['scan'] ?? [];
        return (isset($scan['reasonMessages']) && is_array($scan['reasonMessages'])) ? $scan['reasonMessages'] : [];
    }

    /**
     * Rule keys the scan report copies into its rule snapshot, for the
     * catalog's "detail" sentence (scan.detailKeys of the type's mode).
     */
    public static function detailKeys($type)
    {
        $scan = self::mode(self::modeOfType($type))['scan'] ?? [];
        return (isset($scan['detailKeys']) && is_array($scan['detailKeys'])) ? $scan['detailKeys'] : [];
    }

    /**
     * Placeholders worked out from $rule for the catalog's "detail" sentence
     * (scan.detailDerive of the type's mode: "Class::method" of a class in
     * this namespace that takes the rule and returns placeholder => text).
     * Empty when the mode names none or the method is not there.
     */
    public static function derivedDetail($type, array $rule)
    {
        $scan = self::mode(self::modeOfType($type))['scan'] ?? [];
        $fn = (isset($scan['detailDerive']) && is_string($scan['detailDerive'])) ? $scan['detailDerive'] : '';
        if (!preg_match('/^([A-Za-z]\w*)::([A-Za-z]\w*)$/D', $fn, $m)) return [];
        $cls = __NAMESPACE__ . '\\' . $m[1];
        // The class is one of this module's, read on first use (php/Autoload.php)
        // when the module loaded this file, and already loaded or absent when
        // a test loaded it alone.
        if (!class_exists($cls, class_exists(__NAMESPACE__ . '\\Autoload', false)) || !is_callable([$cls, $m[2]])) return [];
        $out = call_user_func([$cls, $m[2]], $rule);
        $clean = [];
        if (is_array($out)) foreach ($out as $k => $v) if (is_string($k) && is_scalar($v)) $clean[$k] = (string) $v;
        return $clean;
    }

    /**
     * Every refKeys entry across common and all modes, de-duplicated by key,
     * common first. Optionally only one kind and/or role.
     */
    public static function refKeys($kind = null, $role = null)
    {
        $all = self::memo('refKeys', function () {
            $out = [];
            foreach (self::data()['common']['refKeys'] as $rk) $out[$rk['key']] = $rk;
            foreach (self::all() as $m) foreach ($m['refKeys'] as $rk) {
                if (!isset($out[$rk['key']])) $out[$rk['key']] = $rk;
            }
            return array_values($out);
        });
        $res = [];
        foreach ($all as $rk) {
            if ($kind !== null && $rk['kind'] !== $kind) continue;
            if ($role !== null && (isset($rk['role']) ? $rk['role'] : null) !== $role) continue;
            $res[] = $rk;
        }
        return $res;
    }

    /**
     * The name a designer wrote for condition key $key, for messages: the
     * refKey's "label" when the rule keeps it under another name
     * (@UVCOUNTER "when" is counterWhen), else the key itself.
     */
    public static function condLabel($key)
    {
        foreach (self::refKeys('cond') as $rk) {
            if ($rk['key'] === $key) return isset($rk['label']) && is_string($rk['label']) ? $rk['label'] : (string) $key;
        }
        return (string) $key;
    }

    /**
     * The parse options for the condition key $key: $opts, with 'arith' kept
     * only when $opts asks for it and the key's refKey says "arith": true
     * (modes.json). A caller that checks a rule as the designer saved it
     * passes the project's options (TemporalIntegration::temporalOptions);
     * one that reads a rule the build already allowed asks for arithmetic,
     * since the option only adds syntax. Any other key, @UVEXISTS "where"
     * among them, never takes arithmetic.
     */
    public static function condOptions($key, array $opts = [])
    {
        $arith = false;
        if (!empty($opts['arith'])) {
            foreach (self::refKeys('cond') as $rk) {
                if ($rk['key'] === $key) { $arith = !empty($rk['arith']); break; }
            }
        }
        unset($opts['arith']);
        return $arith ? $opts + ['arith' => true] : $opts;
    }

    /** Condition key names ('when', 'assert', ...), gate first. */
    public static function condKeys($role = null)
    {
        $out = [];
        foreach (self::refKeys('cond', $role) as $rk) $out[] = $rk['key'];
        return $out;
    }

    /**
     * Every non-empty condition string a rule carries (its own, and its
     * branches'), for the condition keys of $role (null = every role).
     */
    public static function conditionTexts(array $r, $role = null)
    {
        $out = [];
        foreach (self::conditionTextsByKey($r, $role) as $kt) $out[] = $kt[1];
        return $out;
    }

    /**
     * conditionTexts() as [key, text] pairs, so each text is parsed with its
     * key's options (condOptions).
     */
    public static function conditionTextsByKey(array $r, $role = null)
    {
        $keys = self::condKeys($role);
        $out = [];
        foreach ($keys as $k) {
            if (isset($r[$k]) && is_string($r[$k]) && $r[$k] !== '') $out[] = [$k, $r[$k]];
        }
        if (isset($r['branches']) && is_array($r['branches'])) {
            foreach ($r['branches'] as $b) {
                if (!is_array($b)) continue;
                foreach ($keys as $k) {
                    if (isset($b[$k]) && is_string($b[$k]) && $b[$k] !== '') $out[] = [$k, $b[$k]];
                }
            }
        }
        return $out;
    }

    /**
     * Every field named in a fieldList key ("with" of @UVUNIQUE, ...), on the
     * rule and on its branches.
     */
    public static function fieldListRefs(array $r, array $skipRoles = [])
    {
        $out = [];
        $nodes = [$r];
        if (isset($r['branches']) && is_array($r['branches'])) {
            foreach ($r['branches'] as $b) if (is_array($b)) $nodes[] = $b;
        }
        foreach (self::refKeys('fieldList') as $rk) {
            if ($skipRoles && in_array(isset($rk['role']) ? $rk['role'] : null, $skipRoles, true)) continue;
            foreach ($nodes as $n) {
                if (!isset($n[$rk['key']]) || !is_array($n[$rk['key']])) continue;
                foreach ($n[$rk['key']] as $w) { if (is_string($w) && $w !== '') $out[] = $w; }
            }
        }
        return $out;
    }

    /**
     * The operand keys ("from" of @UVWINDOW, ...): one field reference whose
     * VALUE the verdict reads, as opposed to a condition. Each entry names the
     * key the browser receives the folded operand under ("op") and the key the
     * server's extended compile writes the resolved value to ("value").
     */
    public static function operandKeys()
    {
        return self::refKeys('operand');
    }

    /**
     * The one reference an operand string names, as a parsed operand node
     * (['ref', field, null], or with $opts['qualified'] also ['qref', ...]),
     * or null when the text is not exactly one scalar field reference. A
     * checkbox code, a binding, a collection and anything with an operator are
     * all null.
     */
    public static function operandRef($text, array $opts = [])
    {
        if (!is_string($text) || trim($text) === '') return null;
        // an operand is one field: never arithmetic
        unset($opts['arith']);
        $p = Logic::parse($text . "=''", $opts);
        if (empty($p['ok'])) return null;
        $ast = $p['ast'];
        if ($ast[0] !== 'cmp' || $ast[1] !== '=' || $ast[3] !== ['lit', '']) return null;
        $op = $ast[2];
        if ($op[0] === 'ref') return $op[2] === null ? $op : null;
        if ($op[0] === 'qref') {
            if ($op[2] !== null || in_array($op[4], ['any-instance', 'all-instances'], true)) return null;
            return $op;
        }
        return null;
    }

    /** Every non-empty operand string a rule carries: its own, and its branches'. */
    public static function operandTexts(array $r)
    {
        $out = [];
        $nodes = [$r];
        if (isset($r['branches']) && is_array($r['branches'])) {
            foreach ($r['branches'] as $b) if (is_array($b)) $nodes[] = $b;
        }
        foreach (self::operandKeys() as $rk) {
            foreach ($nodes as $n) {
                if (isset($n[$rk['key']]) && is_string($n[$rk['key']]) && $n[$rk['key']] !== '') $out[] = $n[$rk['key']];
            }
        }
        return $out;
    }

    /**
     * Every field a rule's own configuration reads besides its validated
     * fields: the operands of all its conditions, its operand keys, its
     * field lists and the reason fields that stand for its findings
     * ("reason", justifyFields). Strings that do not parse contribute nothing
     * (they are config errors already). $kinds narrows the sources: the save
     * hook's reverse dependencies follow conditions and operands only, and a
     * reason field is no field a rule judges by (markLockReads).
     *
     * @return string[] field names, de-duplicated, in discovery order
     */
    public static function refFields(array $r, array $kinds = ['cond', 'operand', 'fieldList', 'reason'], array $skipRoles = [])
    {
        $out = [];
        if (in_array('cond', $kinds, true)) {
            // each with its key's options: a condition with arithmetic that did
            // not parse here dropped its fields from the scan's read set (A1)
            foreach (self::conditionTextsByKey($r) as $kt) {
                $p = Logic::parse($kt[1], self::condOptions($kt[0], ['arith' => true]));
                if (empty($p['ok'])) continue;
                foreach (Logic::referencedFields($p['ast']) as $ref) $out[(string) $ref[0]] = true;
            }
        }
        if (in_array('operand', $kinds, true)) {
            foreach (self::operandTexts($r) as $text) {
                $op = self::operandRef($text);
                if ($op !== null) $out[(string) $op[1]] = true;
            }
        }
        if (in_array('fieldList', $kinds, true)) {
            foreach (self::fieldListRefs($r, $skipRoles) as $w) $out[(string) $w] = true;
        }
        if (in_array('reason', $kinds, true)) {
            foreach (self::justifyFields($r) as $w) $out[$w] = true;
        }
        return array_keys($out);
    }
}
