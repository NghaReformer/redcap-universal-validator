<?php
/**
 * Values a rule returns to fields: an @UVRANGE rule with a growth reference and
 * "return" works out the z-score of a measurement, the measurements at its
 * limits and the range as text, and the module writes them into Text fields of
 * the same form. The browser fills them as the page is used (QRIDRangeInit,
 * returnValues); this trait is the server's side, run for each save:
 *
 *   - returnsRange() works the values out for one record context, the twin of
 *     the browser's returnValues. ruleFindings() calls it for the modes that
 *     declare "returns" in php/modes.json, and carries the answer on its result
 *     as 'returns' (field => text; "" empties the field; a field that is not
 *     named keeps what it holds);
 *   - auditRule() queues each answer (queueReturns). redcap_save_record
 *     judges the rules that return values first and writes the queue
 *     (applyReturns, saveOwnValues) before it judges the others, in one save
 *     and only where a field differs, so a save the browser already filled
 *     writes nothing;
 *   - the write is itself a save, and redcap_save_record skips it
 *     (self::$returnWriting) rather than audit its own fill a second time.
 *
 * The project scan never writes. For a mode php/modes.json marks "returns"
 * "scanCompare" (@UVRANGE, and @UVEXISTS through existsCopied) it asks for them
 * too and reports a returned field that holds something else as
 * "returned-stale" (returnsStale): an import does not run the save hook.
 */


namespace INSPIRE\UniversalValidator;

require_once __DIR__ . '/Faults.php';

trait ReturnedValues
{
    /**
     * @var array "event|instance" => ['event','instance','values' => [field => text],'fields' => measured fields,
     * 'loose','from' => [field => [rule index, the rule's field]]]
     */
    private $returnQueue = [];

    /**
     * @var array the values auditRule kept out of the queue because they go
     * into a form the person saving may not change (EXS-3): each
     * ['rule','fields','values','event','instance','instrument']
     */
    private $returnBarred = [];

    /** True while this module writes returned values: that save is not audited again. */
    private static $returnWriting = false;

    /**
     * What a growth rule returns in one context, or null when it has nothing to
     * say here (its measured field is not on the form being audited).
     * 'values' is field => text, "" meaning nothing to report: an input is
     * blank or outside the reference, or the value cannot be made (no
     * measurement for the z-score, no limit for a bound). It is null when an
     * input could not be resolved in this context, with the reason in
     * 'problem': the fields keep what they hold. The bounds need no
     * measurement. A rule without a reference or without "return" owns nothing
     * and answers [] (a branch the rule did not pick empties its siblings'
     * fields). Browser twin: returnValues in QRIDRangeInit.
     *
     * @return array|null ['values' => array|null, 'problem' => string|null, 'field' => string|null]
     */
    private function returnsRange(array $rule, array $values, array $dupes, $onForm, $project_id, array $resolution, array $meta)
    {
        $targets = (isset($rule['rangeReturn']) && is_array($rule['rangeReturn'])) ? $rule['rangeReturn'] : [];
        if (!isset($rule['rangeReference']) || !$targets) {
            return ['values' => [], 'problem' => null, 'field' => null];
        }
        $field = null;
        foreach ((isset($rule['fields']) && is_array($rule['fields'])) ? $rule['fields'] : [] as $f) {
            if (isset($dupes[$f])) continue;
            if ($onForm !== null && !isset($onForm[$f])) continue;
            $field = $f;
            break;
        }
        if ($field === null) return null;
        // the parser refuses "return" while the catalog cannot be read; a rule
        // that reached here anyway keeps its fields
        $catalog = GrowthOutputs::problem();
        if ($catalog !== null) return ['values' => null, 'problem' => '"return" cannot be checked: ' . $catalog . '.', 'field' => $field];
        $codes = (isset($meta['missingCodes']) && is_array($meta['missingCodes'])) ? $meta['missingCodes'] : [];
        $raw = (isset($values[$field]) && !is_array($values[$field])) ? (string) $values[$field] : '';
        if ($codes && self::isMissingCode($raw, $codes)) $raw = '';
        $scale = isset($rule['rangeMeasureScale']) ? (string) $rule['rangeMeasureScale'] : null;
        $m = GrowthReference::measure($raw, !empty($rule['decimalComma']), $scale);
        $g = $this->growthInputs($rule, $values, $resolution, $project_id);
        if (isset($g['problem'])) return ['values' => null, 'problem' => $g['problem'], 'field' => $field];
        if ($g['state'] !== 'ok') {
            return ['values' => array_fill_keys(array_values($targets), ''), 'problem' => null, 'field' => $field];
        }
        $tier = (isset($rule['rangeReturnLimits']) && $rule['rangeReturnLimits'] === 'hard') ? 'Hard' : 'Soft';
        $limits = [
            'lo' => isset($rule['range' . $tier . 'Lo']) ? (string) $rule['range' . $tier . 'Lo'] : null,
            'hi' => isset($rule['range' . $tier . 'Hi']) ? (string) $rule['range' . $tier . 'Hi'] : null,
        ];
        $decimals = isset($rule['rangeDecimals']) ? (int) $rule['rangeDecimals'] : 1;
        $pctDecimals = isset($rule['rangePercentileDecimals']) ? (int) $rule['rangePercentileDecimals']
            : GrowthReference::DEFAULT_PERCENTILE_DECIMALS;
        $marks = (isset($rule['rangeReturnComma']) && is_array($rule['rangeReturnComma'])) ? $rule['rangeReturnComma'] : [];
        // the z-score and percentile score the measurement with WHO's correction
        // for how the child was measured (yAdd); the bounds are the reference's
        $y = $m['state'] === 'ok' ? $m['y'] + $g['yAdd'] : null;
        $o = GrowthReference::outputs($g['entry'], $g['table'], $g['sex'], $g['x'], $y,
            $limits, $decimals, !empty($marks['range']), $scale,
            (isset($rule['rangeUnit']) && is_string($rule['rangeUnit']) && $rule['rangeUnit'] !== '') ? $rule['rangeUnit'] : null);
        $out = [];
        foreach ($targets as $k => $t) {
            $k = (string) $k;
            // what the key names, from php/growth_outputs.json, whose every
            // entry GrowthReference computes; the parser refused any other key,
            // and one that is not understood would empty its field
            $known = GrowthOutputs::parse($k);
            $spec = isset($known['of']) ? GrowthOutputs::spec($known['of']) : null;
            $text = null;
            if ($spec !== null && array_key_exists($known['of'], $o)) {
                $text = $o[$known['of']];
            } elseif ($spec !== null) {
                $places = $spec['places'] === 'z' ? 2 : ($spec['places'] === 'percentileDecimals' ? $pctDecimals : $decimals);
                $text = GrowthReference::output($g['entry'], $g['table'], $g['sex'], $g['x'], $y, $known['of'], $known['param'], $places, $scale);
            }
            $text = $text === null ? '' : (string) $text;
            // a text ("range") was made in its field's decimal mark; a number is marked here
            if ($spec !== null && $spec['written'] === 'number' && $text !== '') $text = GrowthReference::markText($text, !empty($marks[$k]));
            $out[$t] = $text;
        }
        return ['values' => $out, 'problem' => null, 'field' => $field];
    }

    /**
     * ruleFindings' result with what the rule returns added: 'returns' (field
     * => text, with every other field the rule owns emptied, see
     * ownedReturns), and a rule problem as an 'unconfigurable' entry unless
     * the evaluator reported the same one for the measurement.
     */
    private function withReturned(array $out, $ret, array $rule, array $meta)
    {
        if ($ret === null) return $out;
        if (isset($ret['values']) && is_array($ret['values'])) {
            $out['returns'] = array_merge(self::ownedReturns($rule, $meta), $ret['values']);
        }
        if (!empty($ret['problem'])) {
            foreach ($out['unconfigurable'] as $u) {
                if ($u['why'] === $ret['problem']) return $out;
            }
            $out['unconfigurable'][] = ['fields' => [(string) $ret['field']], 'why' => $ret['problem']];
        }
        return $out;
    }

    /**
     * Every field the rule returns to, emptied (field => ""), less the fields
     * of the branch groups that keep what they hold: those $held names and
     * those $meta['returnKeep'] names. The rule is $meta['returnOwner'] when
     * given: the event/instance audit judges a copy of the rule that carries
     * only the branches it picked (TemporalIntegration::auditTemporalRules),
     * and a branch it did not pick still owns its fields.
     */
    private static function ownedReturns(array $rule, array $meta, array $held = [])
    {
        $owner = (isset($meta['returnOwner']) && is_array($meta['returnOwner'])) ? $meta['returnOwner'] : $rule;
        $fields = array_fill_keys(ModeRegistry::returnFields($owner), '');
        if (!$fields) return [];
        $keep = array_merge((isset($meta['returnKeep']) && is_array($meta['returnKeep'])) ? $meta['returnKeep'] : [], $held);
        foreach ($keep as $g) {
            foreach (ModeRegistry::returnFields($owner, (string) $g) as $f) unset($fields[$f]);
        }
        return $fields;
    }

    /**
     * Queue what one audited context returned (auditRule). $loose: the
     * returned fields that are not rewritten when they already hold the same
     * number spelled another way, whatever their validation (a mode whose
     * values are all numbers, php/modes.json "returns" "sameNumber":"always").
     * Any other field is compared that way only when it holds numbers
     * (numberMarkOf), so "007" in a Text field is not "7". $ruleIndex is the
     * rule the values come from, for the log of one that is not written.
     */
    private function queueReturns(array $values, array $measured, $event, $instance, array $loose = [], array $started = [], $ruleIndex = 0)
    {
        if (!$values) return;
        $inst = (int) ($instance ?: 1);
        $key = (string) $event . '|' . $inst;
        if (!isset($this->returnQueue[$key])) {
            $this->returnQueue[$key] = ['event' => $event, 'instance' => $inst, 'values' => [], 'fields' => [], 'loose' => [], 'started' => [], 'from' => []];
        }
        foreach ($values as $f => $text) {
            $this->returnQueue[$key]['values'][(string) $f] = (string) $text;
            $this->returnQueue[$key]['from'][(string) $f] = [$ruleIndex, $measured ? (string) reset($measured) : (string) $f];
        }
        foreach ($measured as $f) $this->returnQueue[$key]['fields'][(string) $f] = true;
        foreach ($loose as $f) $this->returnQueue[$key]['loose'][(string) $f] = true;
        foreach ($started as $f) $this->returnQueue[$key]['started'][(string) $f] = true;
    }

    /**
     * Whether the project turned off the write on save for the values this
     * rule's mode returns (php/modes.json "returns" "noSave" names the
     * checkbox setting: "range-return-no-save", "exists-return-no-save"). The
     * page still fills the fields.
     */
    private function returnsOffOnSave(array $rule, $pid)
    {
        $rt = ModeRegistry::returns(ModeRegistry::modeOfType(isset($rule['type']) ? $rule['type'] : ''));
        $key = ($rt !== null && isset($rt['noSave']) && is_string($rt['noSave'])) ? $rt['noSave'] : null;
        if ($key === null) return false;
        $off = $this->getProjectSetting($key, $pid);
        return $off === true || $off === 1 || $off === '1';
    }

    /** @var bool whether the save being audited is a survey respondent's (redcap_save_record) */
    private $surveySave = false;

    /**
     * Whether the save being audited writes the values $rule returns: not for
     * a mode that returns nothing, not when the project turned the write off
     * (returnsOffOnSave), and not on a survey respondent's save for a mode
     * whose values come from other records (php/modes.json "returns"
     * "noSurveySave": a respondent who resumes the survey would see them).
     * The fields are then neither filled nor emptied.
     */
    private function returnsWrittenOnSave(array $rule, $pid)
    {
        $rt = ModeRegistry::returns(ModeRegistry::modeOfType(isset($rule['type']) ? $rule['type'] : ''));
        if ($rt === null) return false;
        if ($this->surveySave && !empty($rt['noSurveySave'])) return false;
        return !$this->returnsOffOnSave($rule, $pid);
    }

    /** The returned fields of $rule queueReturns compares as numbers whatever they hold ("sameNumber":"always"). */
    private static function looseReturns(array $rule, array $returned)
    {
        $rt = ModeRegistry::returns(ModeRegistry::modeOfType(isset($rule['type']) ? $rule['type'] : ''));
        return ($rt !== null && isset($rt['sameNumber']) && $rt['sameNumber'] === 'always') ? array_keys($returned) : [];
    }

    /**
     * The returned fields of $rule that are written only into a form that has
     * data ("startedForm": true, RANGE-3). @UVRANGE works its limits out from
     * the sex and the age alone, so without this, saving the enrolment form
     * put limits into a visit form nobody had opened. A counter's number is
     * given whether or not its form was opened, so its mode does not ask.
     */
    private static function startedReturns(array $rule, array $returned)
    {
        return self::returnsStartedOnly($rule) ? array_keys($returned) : [];
    }

    /** Whether the values $rule returns go only into a form that has data; the scan then compares them only there. */
    private static function returnsStartedOnly(array $rule)
    {
        $rt = ModeRegistry::returns(ModeRegistry::modeOfType(isset($rule['type']) ? $rule['type'] : ''));
        return $rt !== null && !empty($rt['startedForm']);
    }

    /** Whether two texts are the same number: "7.70" and "7.7", "7,7" and "7.7". Twin: QRID_sameNumber. */
    private static function sameReturnedNumber($a, $b)
    {
        $a = preg_replace('/,/', '.', trim((string) $a, " \t\r\n"), 1);
        $b = preg_replace('/,/', '.', trim((string) $b, " \t\r\n"), 1);
        return preg_match(Logic::NUM_RE, $a) && preg_match(Logic::NUM_RE, $b) && Logic::numCompare($a, $b) === 0;
    }

    /**
     * Whether a returned field that holds $cur would be written with $text:
     * the test applyReturns makes before it writes, and the scan makes to
     * report a returned value out of date (returnsStale). $loose: the field
     * compares as a number, so "7.70" is "7.7".
     */
    private static function returnedDiffers($cur, $text, $loose)
    {
        $cur = (string) $cur;
        $text = (string) $text;
        if ($cur === $text) return false;
        return !($loose && $cur !== '' && $text !== '' && self::sameReturnedNumber($cur, $text));
    }

    /**
     * Whether the scan compares what $rule returns with what the record holds
     * (php/modes.json "returns" "scanCompare"): not where the project turned
     * the write on save off (returnsOffOnSave), since the fields are then the
     * project's to fill.
     */
    private function returnsComparedByScan(array $rule, $pid)
    {
        $rt = ModeRegistry::returns(ModeRegistry::modeOfType(isset($rule['type']) ? $rule['type'] : ''));
        return $rt !== null && !empty($rt['scanCompare']) && !$this->returnsOffOnSave($rule, $pid);
    }

    /**
     * The returned fields of one scanned context that hold something other
     * than what the next save would write (RNG-1), as field => the text held.
     * REDCap does not run the save hook for a Data Import Tool import, so a
     * measurement imported or corrected that way leaves the old values. A
     * field the context holds no value for reads as "", as in applyReturns.
     */
    private function returnsStale(array $rule, array $returns, array $values, $pid)
    {
        $dd = $this->dataDictionary($pid);
        $loose = array_flip(self::looseReturns($rule, $returns));
        $out = [];
        foreach ($returns as $f => $text) {
            $f = (string) $f;
            if (isset($values[$f]) && is_array($values[$f])) continue;
            $cur = isset($values[$f]) ? (string) $values[$f] : '';
            $isLoose = isset($loose[$f]) || (is_array($dd) && isset($dd[$f]) && self::numberMarkOf($dd[$f]) !== null);
            if (self::returnedDiffers($cur, $text, $isLoose)) $out[$f] = $cur;
        }
        return $out;
    }

    /**
     * Write the queued values where they differ from what the record holds.
     * Returns whether anything was written (the caller then reads the record
     * again). Never throws: a failure is logged and the audit goes on. A
     * mode's "noSave" project setting keeps its values out of the queue
     * (auditRule, returnsOffOnSave).
     *
     * Where a value goes is read from the record itself (the same contexts the
     * audit uses): the event's own row, the instance of a repeating form, or
     * the instance of a repeating event. A form that has no row yet in that
     * context is left until it has data. A value of a "startedForm" mode also
     * waits when the row is there and the form has nothing in it: the event's
     * own row comes with the first form saved in the event (startedReturns).
     * The form being saved has data. The read asks REDCap to leave the status
     * of a form nobody opened blank, as the scan's does.
     *
     * A rule with event or instance references is audited in every context of
     * the record, so one save can refill the returned fields of other visits
     * too (an input they read changed). All go in one save (saveOwnValues),
     * the saved context ($event, $instance) first. A form that is locked
     * there keeps its values, logged for the record once
     * (uvalidate-not-evaluated); one REDCap refuses is logged on its own. The
     * others are still written.
     */
    private function applyReturns($logMode, $pid, $record, $instrument = null, $event = null, $instance = null)
    {
        $queue = $this->returnQueue;
        $this->returnQueue = [];
        $barred = $this->returnBarred;
        $this->returnBarred = [];
        if (!$queue && !$barred) return false;
        try {
            $dd = $this->dataDictionary($pid);
            if (!$dd) return false;
            $read = [];
            foreach ($queue as $q) {
                foreach ($q['values'] as $f => $_) {
                    $read[$f] = true;
                    if (isset($dd[$f]['form_name']) && $dd[$f]['form_name'] !== '') $read[$dd[$f]['form_name'] . '_complete'] = true;
                }
                foreach ($q['fields'] as $f => $_) $read[$f] = true;
            }
            foreach ($barred as $b) {
                foreach ($b['values'] as $f => $_) {
                    $read[$f] = true;
                    if (isset($dd[$f]['form_name']) && $dd[$f]['form_name'] !== '') $read[$dd[$f]['form_name'] . '_complete'] = true;
                }
                foreach ($b['fields'] as $f) $read[$f] = true;
            }
            $pk = null;
            try {
                if (is_callable(['\REDCap', 'getRecordIdField'])) $pk = \REDCap::getRecordIdField();
            } catch (\Throwable $e) {
                $pk = null;
            }
            if (is_string($pk) && $pk !== '') $read[$pk] = true;
            $whole = \REDCap::getData([
                'project_id' => $pid, 'return_format' => 'array', 'records' => [$record], 'fields' => array_keys($read),
                'returnBlankForGrayFormStatus' => true,
            ]);
            if (!is_array($whole) || !isset($whole[$record]) || !is_array($whole[$record])) return false;
            $contexts = self::recordContexts($whole[$record]);
            $signals = [];   // form => its fields in this read and its status field, without the record id
            foreach (array_keys($read) as $f) {
                $f = (string) $f;
                if ($f === (string) $pk) continue;
                $of = isset($dd[$f]['form_name']) ? (string) $dd[$f]['form_name'] : (substr($f, -9) === '_complete' ? substr($f, 0, -9) : '');
                if ($of !== '') $signals[$of][] = $f;
            }
            $started = function ($form, array $ctx) use ($signals, $instrument, $event, $instance) {
                return ((string) $form === (string) $instrument && (int) $ctx['instance'] === (int) ($instance ?: 1)
                        && ($event === null || (string) $ctx['event_id'] === (string) $event))
                    || self::formStartedIn($ctx, ['fields' => isset($signals[$form]) ? $signals[$form] : []]);
            };
            // A value kept out because its form may not be changed by this
            // person is a rule problem only where it would change the record.
            foreach ($barred as $b) {
                $forms = [];
                foreach ($b['values'] as $f => $text) {
                    if (!isset($dd[$f]['form_name']) || $dd[$f]['form_name'] === '') continue;
                    $ctx = $this->returnContext($contexts, (string) $dd[$f]['form_name'], $b['event'], $b['instance'], $pid);
                    if ($ctx === null || (isset($b['started'][$f]) && !$started($dd[$f]['form_name'], $ctx))) continue;
                    $cur = (isset($ctx['values'][$f]) && !is_array($ctx['values'][$f])) ? (string) $ctx['values'][$f] : '';
                    if (self::returnedDiffers($cur, $text, self::numberMarkOf($dd[$f]) !== null)) $forms[(string) $dd[$f]['form_name']] = true;
                }
                if ($forms) {
                    $this->logUnconfigurable($b['rule'], $b['fields'], 'the person who saved may not edit the form "'
                        . implode('", "', array_keys($forms)) . '", so the fields this rule fills there keep their values'
                        . ' — the next save by someone who may fills them', $b['instrument'], $b['event'], $b['instance']);
                }
            }
            $choiceRules = null;   // field => its @UVCHOICES rules, read once (returnedChoiceText)
            $writes = [];   // "event|repeatKey|instance|form" => one part of saveOwnValues, with the rules it is 'from'
            foreach ($queue as $q) {
                $byForm = [];
                foreach ($q['values'] as $f => $text) {
                    if (!isset($dd[$f]['form_name']) || $dd[$f]['form_name'] === '') continue;
                    $byForm[(string) $dd[$f]['form_name']][$f] = $text;
                }
                foreach ($byForm as $form => $vals) {
                    $ctx = $this->returnContext($contexts, $form, $q['event'], $q['instance'], $pid);
                    if ($ctx === null) continue;
                    $key = (string) $ctx['event_id'] . '|' . (string) $ctx['repeatKey'] . '|' . (int) $ctx['instance'] . '|' . $form;
                    $open = $started($form, $ctx);
                    foreach ($vals as $f => $text) {
                        if (!$open && isset($q['started'][$f])) continue;
                        $text = $this->returnedChoiceText($pid, $record, $f, $text, $ctx, $form, $choiceRules);
                        $cur = (isset($ctx['values'][$f]) && !is_array($ctx['values'][$f])) ? (string) $ctx['values'][$f] : '';
                        if (!self::returnedDiffers($cur, $text, isset($q['loose'][$f]) || self::numberMarkOf($dd[$f]) !== null)) continue;
                        if (!isset($writes[$key])) {
                            $writes[$key] = ['form' => (string) $form, 'event_id' => $ctx['event_id'], 'repeatKey' => $ctx['repeatKey'],
                                             'instance' => (int) $ctx['instance'], 'values' => [], 'from' => []];
                        }
                        $writes[$key]['values'][$f] = $text;
                        $writes[$key]['from'][$q['from'][$f][0]] = $q['from'][$f][1];
                    }
                }
            }
            if (!$writes) return false;
            // The saved context first, the others in the order the record holds them.
            $first = [];
            foreach ($writes as $key => $w) {
                if (($event === null || (string) $w['event_id'] === (string) $event) && $w['instance'] === (int) ($instance ?: 1)) {
                    $first[$key] = $w;
                }
            }
            $failed = $this->saveOwnValues($pid, $record, $first + $writes);
            foreach ($failed as $key => $no) {
                $w = $writes[$key];
                if ($no['locked']) {
                    foreach ($w['from'] as $ri => $rf) {
                        $this->logNotEvaluated($logMode, $pid, $record, $ri, ['field' => $rf, 'why' => 'the form "' . $w['form']
                            . '" is locked, so the values this rule fills there were not written — the next save after it is unlocked fills them'],
                            $w['form'], $w['event_id'], $w['instance']);
                    }
                    continue;
                }
                $this->logAuditError($logMode, $pid, $record, $instrument,
                    new \RuntimeException('the returned values could not be saved in event ' . (string) $w['event_id']
                        . ', instance ' . $w['instance'] . ', form "' . $w['form'] . '": ' . $no['why']), 'return values');
            }
            $wrote = count($failed) < count($writes);
            // This write is not audited (redcap_save_record returns at once),
            // so a read kept for later lookups learns of it here.
            if ($wrote) $this->refreshExistsReads($pid, $record);
            return $wrote;
        } catch (\Throwable $e) {
            $this->logAuditError($logMode, $pid, $record, $instrument, $e, 'return values');
            return false;
        }
    }

    /**
     * Write values the module makes itself into saved entries of $record:
     * what a rule returns (applyReturns), the number a counter gave. $parts is
     * key => ['form', 'event_id', 'repeatKey' (null: the event's own row),
     * 'instance', 'values' => [field => text]], one form of one entry each.
     *
     * All parts go in one REDCap::saveData. REDCap refuses a whole call for
     * one field on a locked form, so one locked form kept the values of every
     * other form from being written (EXISTS-5, COUNTER-1). Parts on a locked
     * form are therefore set aside first, and when REDCap refuses the rest for
     * another reason, the rest is halved until each part refused stands alone.
     * The save audit stays off for these writes ($returnWriting).
     *
     * $overwrite is the one of saveData: 'overwrite' lets "" empty a field,
     * 'normal' does not. Returns the parts NOT written, by their key:
     * ['locked' => bool, 'why' => text]. Never throws.
     *
     * @return array
     */
    private function saveOwnValues($pid, $record, array $parts, $overwrite = 'overwrite')
    {
        $failed = [];
        if (!$parts) return $failed;
        $locks = $this->entryLocks($pid, $record);
        foreach ($parts as $k => $p) {
            if (!$locks['all'] && !isset($locks['events'][(string) $p['event_id']])
                && !isset($locks['forms'][$p['event_id'] . '|' . $p['form'] . '|' . (int) $p['instance']])) continue;
            $failed[$k] = ['locked' => true, 'why' => 'the form is locked'];
            unset($parts[$k]);
        }
        $todo = $parts ? [$parts] : [];
        while ($todo) {
            $set = array_shift($todo);
            $why = $this->saveOwnParts($pid, $record, $set, $overwrite);
            if ($why === null) continue;
            if (count($set) === 1) {
                $failed[key($set)] = ['locked' => false, 'why' => $why];
                continue;
            }
            list($a, $b) = array_chunk($set, (int) ceil(count($set) / 2), true);
            array_unshift($todo, $a, $b);
        }
        return $failed;
    }

    /** One REDCap::saveData of $parts (saveOwnValues): null when REDCap took it, else why it did not. */
    private function saveOwnParts($pid, $record, array $parts, $overwrite)
    {
        $data = [];
        foreach ($parts as $p) {
            foreach ($p['values'] as $f => $text) {
                if ($p['repeatKey'] === null) $data[$record][$p['event_id']][$f] = $text;
                else $data[$record]['repeat_instances'][$p['event_id']][$p['repeatKey']][$p['instance']][$f] = $text;
            }
        }
        $was = self::$returnWriting;
        self::$returnWriting = true;
        try {
            $res = \REDCap::saveData($pid, 'array', $data, $overwrite);
            if (!is_array($res) || empty($res['errors'])) return null;
            $flat = [];
            $errors = (array) $res['errors'];
            array_walk_recursive($errors, function ($v) use (&$flat) { $flat[] = (string) $v; });
            return implode('; ', $flat) ?: 'REDCap refused the save';
        } catch (\Throwable $e) {
            return $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
        } finally {
            self::$returnWriting = $was;
        }
    }

    /**
     * What is locked of $record: 'forms' "event|form|instance" => true, and
     * 'events' event id => true for every event of an arm the whole record is
     * locked in; 'all' where that lock cannot be read by arm (a REDCap whose
     * redcap_locking_records has no arm_id) and the record has one. A lock that
     * cannot be read counts as none, as on the page (formReadOnly): REDCap
     * then refuses the form itself.
     *
     * @return array
     */
    private function entryLocks($pid, $record)
    {
        $out = ['forms' => [], 'events' => [], 'all' => false];
        $db = new Scan\ModuleDb($this);
        $who = [(int) $pid, (string) $record];
        try {
            foreach ($db->select('SELECT event_id, form_name, instance FROM redcap_locking_data WHERE project_id = ? AND record = ?', $who) ?: [] as $r) {
                if (!isset($r[0], $r[1])) continue;
                $out['forms'][$r[0] . '|' . $r[1] . '|' . (int) (empty($r[2]) ? 1 : $r[2])] = true;
            }
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::entryLocks');
        }
        try {
            foreach ($db->select('SELECT e.event_id FROM redcap_locking_records l JOIN redcap_events_metadata e ON e.arm_id = l.arm_id'
                . ' WHERE l.project_id = ? AND l.record = ?', $who) ?: [] as $r) $out['events'][(string) $r[0]] = true;
        } catch (\Throwable $e) {
            Faults::swallow($e, 'UniversalValidator::entryLocks');
            try {
                $out['all'] = (bool) $db->select('SELECT 1 FROM redcap_locking_records WHERE project_id = ? AND record = ? LIMIT 1', $who);
            } catch (\Throwable $e2) {
                Faults::swallow($e2, 'UniversalValidator::entryLocks');
            }
        }
        return $out;
    }

    /**
     * $text, or "" when an @UVCHOICES rule on $f hides that code in the
     * context the value goes to (CHO-2). The page leaves such a field empty
     * and says so; writing the code gave the record a value the module's own
     * filter forbids, which the choices audit then logged. The rule is judged
     * as the audit judges it (ruleFindings), on the context's saved values
     * with $text in $f. A rule that cannot be judged there leaves $text.
     * $byField caches the project's choices rules per field.
     */
    private function returnedChoiceText($pid, $record, $f, $text, array $ctx, $form, &$byField)
    {
        if ((string) $text === '') return $text;
        if ($byField === null) {
            $byField = [];
            foreach ($this->getRules($pid) as $i => $r) {
                if (!is_array($r) || !empty($r['configError'])) continue;
                if (ModeRegistry::modeOfType(isset($r['type']) ? $r['type'] : '') !== 'choices') continue;
                foreach ((isset($r['fields']) && is_array($r['fields'])) ? $r['fields'] : [] as $rf) $byField[(string) $rf][$i] = $r;
            }
        }
        if (empty($byField[$f])) return $text;
        foreach ($byField[$f] as $i => $rule) {
            $need = [$f => true];
            // every condition of the rule and of its branches, each read with its key's options
            foreach (ModeRegistry::refFields($rule) as $rf) $need[(string) $rf] = true;
            $res = [];
            try {
                $vals = $this->readValues($pid, $record, array_keys($need), $ctx['event_id'], $form, $ctx['instance'], true, $res);
            } catch (\Throwable $e) {
                continue;
            }
            $vals[$f] = (string) $text;
            $res[$f] = 'ok';
            $out = $this->ruleFindings($rule, $i, $vals, [], null, $pid, $record, $ctx['event_id'], null, $res, []);
            foreach ($out['invalid'] as $v) {
                if (isset($v['field']) && (string) $v['field'] === (string) $f) return '';
            }
        }
        return $text;
    }

    /**
     * The one context of $form in $event at $instance, or null: the event's
     * base row for a form that does not repeat, the instance of a repeating
     * form, the instance of a repeating event (hostContextsFor decides which
     * rows hold the form). An unknown event is taken only when the form has
     * exactly one such row in the record.
     */
    private function returnContext(array $contexts, $form, $event, $instance, $pid)
    {
        $found = null;
        $n = 0;
        foreach ($this->hostContextsFor($contexts, $form, $pid) as $c) {
            if ($event !== null && $event !== '' && (string) $c['event_id'] !== (string) $event) continue;
            if ((int) $c['instance'] !== (int) $instance) continue;
            $found = $c;
            $n++;
        }
        return $n === 1 ? $found : null;
    }
}
