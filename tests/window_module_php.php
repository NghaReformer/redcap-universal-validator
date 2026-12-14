<?php
/**
 * window_module_php.php — @UVWINDOW through the module (2.2.0).
 *
 * window_php.php pins the verdict; this file pins the REDCap glue around it:
 *   - the field and dictionary hooks: a window needs a date field, a "from"
 *     field of the same kind, and a unit the field can hold; the types and
 *     display formats travel on the rule,
 *   - the page fold of the "from" date: a field of this page stays live, an
 *     entitled off-page value is baked in as its saved Y-M-D (a snapshot, so
 *     the rule never blocks), and a value the viewer may not read is never
 *     shipped at all (survey, no rights to its form),
 *   - the server clock reaches the page only when a rule reads it,
 *   - the post-save audit logs window-early / window-late / future, checks
 *     nothing against a blank "from" date, and re-checks a window when only
 *     the form holding its "from" date is saved (reverse dependency),
 *   - "from" of today, now or a written date, periods and notPast (2.7.0):
 *     the dictionary checks, the week start, the time zone refusals, the
 *     saved values the page compares with (windowSaved), and the audit and
 *     the scan judging each value against the day it was saved, read from a
 *     mock of REDCap's log (ValueStamps); an unknown day is not checked.
 *
 * Run:  php tests/window_module_php.php
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        /** The legacy one-request scan (tests/support/scan_facade.php, QUA-3). */
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $subSettings = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            return $e ? $this->subSettings : [];
        }
        public $settingReads = [];   // key => how many times it was read (WIN-5)
        public function getProjectSetting($k, $pid = null) {
            $this->settingReads[$k] = (isset($this->settingReads[$k]) ? $this->settingReads[$k] : 0) + 1;
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function getUser() {
            $u = isset($GLOBALS['__TEST_USER']) ? $GLOBALS['__TEST_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return true; }
        public function getRights($pid = null) {
            $all = \REDCap::$rights;
            return \raw_rights(isset($all[$this->n]) ? $all[$this->n] : null);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $reads = [];   // the "fields" of every getData call
        public static function getData($p) { self::$reads[] = isset($p['fields']) ? $p['fields'] : null; return self::$data; }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getUserRights($pid = null, $user = null) { return self::$rights; }
        public static function getGroupNames($u = false, $g = null) { return $g === null ? [] : ''; }
        public static function getRecordIdField() { return 'record_id'; }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    /** A mock of REDCap's log for ValueStamps: rows [id, pid, pk, event_id, ts, data_values, object_type, event]. */
    final class WinLog implements \INSPIRE\UniversalValidator\Scan\ScanDb
    {
        public $rows = [];
        public $reads = 0;
        public function select($sql, array $params = [])
        {
            if (strpos($sql, 'FROM redcap_projects') !== false) return [['redcap_log_event4']];
            if (strpos($sql, 'FROM information_schema.statistics') !== false) return [];   // no index named: no hint
            $this->reads++;
            preg_match('/LIMIT (\d+)$/', $sql, $m);
            $before = isset($params[2]) ? (int) $params[2] : PHP_INT_MAX;
            $out = [];
            foreach ($this->rows as $r) {
                if ($r[1] !== $params[0] || $r[2] !== $params[1] || $r[0] >= $before) continue;
                if ($r[6] !== 'redcap_data' || !in_array($r[7], ['INSERT', 'UPDATE'], true)) continue;
                $out[] = [(string) $r[0], $r[4], $r[3], $r[5], $r[2]];
            }
            usort($out, function ($a, $b) { return (int) $b[0] - (int) $a[0]; });
            return array_slice($out, 0, (int) $m[1]);
        }
        public function exec($sql, array $params = []) {}
        public function execNoCount($sql, array $params = []) {}
        public function affected() { return 0; }
        public function begin() {}
        public function commit() {}
        public function rollback() {}
    }
    require_once __DIR__ . '/support/ArrayScanStore.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    function f($form, $ann = '', $validation = '', $type = 'text') {
        return ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation];
    }
    // baseline_form holds the anchor; visit_form the windows.
    $DICT = [
        'record_id'     => f('baseline_form'),
        'visit_date_bl' => f('baseline_form', '', 'date_dmy'),
        'dose_at'       => f('baseline_form', '', 'datetime_ymd'),
        'visit_date_2'  => f('visit_form', '@UVWINDOW={"from":"[visit_date_bl]","window":[21,35],"blockSave":"hard"}', 'date_dmy'),
        'collected'     => f('visit_form', '@UVWINDOW={"notFuture":true}', 'date_ymd'),
        'v_start'       => f('visit_form', '', 'date_ymd'),
        'v_end'         => f('visit_form', '@UVWINDOW={"from":"[v_start]","window":[0,7]}', 'date_mdy'),
        'bad_novalid'   => f('visit_form', '@UVWINDOW={"notFuture":true}', ''),
        'bad_number'    => f('visit_form', '@UVWINDOW={"notFuture":true}', 'number'),
        'bad_hours'     => f('visit_form', '@UVWINDOW={"from":"[v_start]","window":[0,2],"unit":"hours"}', 'date_ymd'),
        'bad_nofield'   => f('visit_form', '@UVWINDOW={"from":"[nope]","window":[0,2]}', 'date_ymd'),
        'bad_self'      => f('visit_form', '@UVWINDOW={"from":"[bad_self]","window":[0,2]}', 'date_ymd'),
        'bad_notdate'   => f('visit_form', '@UVWINDOW={"from":"[record_id]","window":[0,2]}', 'date_ymd'),
        'bad_family'    => f('visit_form', '@UVWINDOW={"from":"[dose_at]","window":[0,2]}', 'date_ymd'),
        'bad_notes'     => f('visit_form', '@UVWINDOW={"notFuture":true}', '', 'notes'),
    ];
    $DATA = ['2' => [351 => [
        'record_id' => '2', 'visit_date_bl' => '2026-03-01', 'dose_at' => '',
        'visit_date_2' => '2026-03-15', 'collected' => '2026-10-10',
        'v_start' => '2026-01-01', 'v_end' => '2026-01-05',
    ]]];
    $FULL = ['nurse' => ['forms' => ['baseline_form' => '1', 'visit_form' => '1']]];
    $PART = ['nurse' => ['forms' => ['baseline_form' => '0', 'visit_form' => '1']]];
    $CLOCK = ['today' => '2026-10-09', 'now' => '2026-10-09 14:30:00'];

    function mod($dict, $data, $rights, $user) {
        global $CLOCK;
        $GLOBALS['__TEST_USER'] = $user;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = ['log-values' => 'raw'];
        $m->projectIdReturn = 149;
        \REDCap::$dictionary = $dict;
        \REDCap::$data = $data;
        \REDCap::$rights = $rights;
        // Pin the server clock: the test must not depend on the day it runs.
        $rp = new \ReflectionProperty(\INSPIRE\UniversalValidator\UniversalValidator::class, 'clockOverride');
        $rp->setAccessible(true);
        $rp->setValue($m, $CLOCK);
        return $m;
    }
    function page($m, $ctx, $rec, $form) {
        ob_start();
        if ($ctx === 'survey') $m->redcap_survey_page_top(149, $rec, $form, 351, null, 'hash', null, 1);
        else $m->redcap_data_entry_form_top(149, $rec, $form, 351, null, 1);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode(isset($mm[1]) ? $mm[1] : 'null', true)];
    }
    function ruleFor($p, $f) {
        foreach ((isset($p['cfg']['rules']) ? $p['cfg']['rules'] : []) as $r) {
            if (in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }
    function findings($m, $type = 'invalid-id-saved') {
        return array_values(array_map(function ($c) { return $c[1]; },
            array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; })));
    }

    // ---- 1) the hooks: what a window needs from the dictionary -----------------
    $p = page(mod($DICT, $DATA, $FULL, 'nurse'), 'form', '2', 'visit_form');
    $err = function ($field) use ($p) { $r = ruleFor($p, $field); return $r && isset($r['configError']) ? $r['configError'] : ''; };
    check('no validation: refused, named', strpos($err('bad_novalid'), 'needs a date field') !== false);
    check('number validation: refused, names it', strpos($err('bad_number'), '(it has "number")') !== false);
    check('hours on a date field: refused', strpos($err('bad_hours'), '"unit" "hours" needs a datetime field') !== false);
    check('unknown "from" field: refused', strpos($err('bad_nofield'), '"[nope]", which is not a field') !== false);
    check('"from" itself: refused', strpos($err('bad_self'), 'names this field itself') !== false);
    check('"from" not a date: refused', strpos($err('bad_notdate'), 'is not a date field') !== false);
    check('date counted from a datetime: refused', strpos($err('bad_family'), 'holds dates with a time and this field holds dates') !== false);
    check('notes field: refused by eligibility', strpos($err('bad_notes'), 'does not support "notes" fields') !== false);
    check('every refusal names @UVWINDOW', strpos($err('bad_family'), '@UVWINDOW on "bad_family"') === 0);
    // A "when" with AND, OR, NOT and parentheses gates the post-save audit.
    $DC = $DICT + ['grp' => f('visit_form'), 'adult' => f('visit_form'),
        'fut' => f('visit_form', '@UVWINDOW={"notFuture":true,"when":"([grp]=\'a\' OR [grp]=\'b\') and not [adult]=\'no\'"}', 'date_ymd')];
    foreach ([[['grp' => 'A', 'adult' => 'yes'], true], [['grp' => 'b', 'adult' => ''], true],
              [['grp' => 'c', 'adult' => 'yes'], false], [['grp' => 'a', 'adult' => 'No'], false]] as $case) {
        $V = $DATA; $V['2'][351] = array_merge($V['2'][351], $case[0], ['fut' => '2026-12-31']);
        $m = mod($DC, $V, $FULL, 'nurse');
        $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
        $hit = (bool) array_filter(findings($m), function ($e) { return ($e['field'] ?? '') === 'fut'; });
        check('audit: compound "when" ' . json_encode($case[0]) . ($case[1] ? ' applies' : ' does not apply'), $hit === $case[1]);
    }
    // With event and instance references on, [event-name][f] and [f][current-instance]
    // are this same entry too; [f][previous-instance] is another entry.
    $SELF = $DICT;
    $SELF['self_ev']   = f('visit_form', '@UVWINDOW={"from":"[event-name][self_ev]","window":[0,2]}', 'date_ymd');
    $SELF['self_in']   = f('visit_form', '@UVWINDOW={"from":"[self_in][current-instance]","window":[0,2]}', 'date_ymd');
    $SELF['self_prev'] = f('visit_form', '@UVWINDOW={"from":"[self_prev][previous-instance]","window":[0,2]}', 'date_ymd');
    $ms = mod($SELF, $DATA, $FULL, 'nurse');
    $ms->projectSettings['enable-event-instance-refs'] = true;
    $ps = page($ms, 'form', '2', 'visit_form');
    $serr = function ($field) use ($ps) { $r = ruleFor($ps, $field); return $r && isset($r['configError']) ? $r['configError'] : ''; };
    check('"from" [event-name] of itself: refused', strpos($serr('self_ev'), 'names this field itself') !== false);
    check('"from" itself at [current-instance]: refused', strpos($serr('self_in'), 'names this field itself') !== false);
    check('"from" itself at [previous-instance]: another entry, not refused as itself', strpos($serr('self_prev'), 'names this field itself') === false);

    // A default filled in another zone that runs ahead of the rule's clock
    // would always read as in the future.
    $Z = $DICT;
    $Z['nf_utc']  = f('visit_form', '@NOW-UTC @UVWINDOW={"notFuture":true}', 'datetime_ymd');
    $Z['nf_tday'] = f('visit_form', '@TODAY-UTC @UVWINDOW={"notFuture":true}', 'date_ymd');
    $Z['nf_srv']  = f('visit_form', '@NOW-SERVER @UVWINDOW={"notFuture":true}', 'datetime_ymd');
    $Z['nf_now']  = f('visit_form', '@NOW @UVWINDOW={"notFuture":true}', 'datetime_ymd');
    $Z['win_utc'] = f('visit_form', '@NOW-UTC @UVWINDOW={"from":"[v_start]","window":[0,7]}', 'date_ymd');
    $zoneErr = function ($tz, $field) use ($Z, $DATA, $FULL) {
        $mz = mod($Z, $DATA, $FULL, 'nurse');
        if ($tz !== null) $mz->projectSettings['window-timezone'] = $tz;
        $r = ruleFor(page($mz, 'form', '2', 'visit_form'), $field);
        return $r && isset($r['configError']) ? $r['configError'] : '';
    };
    check('@NOW-UTC with a clock behind UTC: refused, names both zones',
        strpos($zoneErr('America/New_York', 'nf_utc'), 'filled by @NOW-UTC: that value is UTC time') !== false
        && strpos($zoneErr('America/New_York', 'nf_utc'), '(America/New_York)') !== false);
    check('@TODAY-UTC with a clock behind UTC: refused', strpos($zoneErr('America/New_York', 'nf_tday'), '@TODAY-UTC') !== false);
    check('@NOW-UTC with a clock never behind UTC: allowed', $zoneErr('Africa/Lagos', 'nf_utc') === '');
    check('@NOW-UTC with a clock behind UTC for part of the year: refused',
        strpos($zoneErr('Atlantic/Azores', 'nf_utc'), 'runs ahead') !== false);
    check('@NOW-UTC with a clock level with or ahead of UTC all year: allowed', $zoneErr('Europe/London', 'nf_utc') === '');
    check('@NOW (the computer\'s time) is not judged here', $zoneErr('America/New_York', 'nf_now') === '');
    check('a window without notFuture is not refused for it', $zoneErr('America/New_York', 'win_utc') === '');
    $mz = mod($Z, $DATA, $FULL, 'nurse');
    $mz->projectSettings['window-timezone'] = 'America/New_York';
    check('...and gets no note about it', empty(ruleFor(page($mz, 'form', '2', 'visit_form'), 'win_utc')['windowNotFutureOff']));
    $tzWas = date_default_timezone_get();
    date_default_timezone_set('Europe/Paris');
    check('@NOW-SERVER ahead of the rule\'s clock: refused', strpos($zoneErr('UTC', 'nf_srv'), 'Europe/Paris time') !== false);
    check('@NOW-SERVER on the server\'s own clock: allowed', $zoneErr(null, 'nf_srv') === '');
    date_default_timezone_set($tzWas);
    check('the refusal names the time zone setting first', strpos($zoneErr('America/New_York', 'nf_utc'),
        'Set the project setting Time zone for @UVWINDOW "notFuture" to UTC, or fill the field with @NOW if the computers '
        . 'entering data are set to America/New_York time.') !== false);
    // A rule with a window keeps it: only "notFuture" is dropped, with a note.
    $Z['win_nf_utc'] = f('visit_form', '@TODAY-UTC @UVWINDOW={"from":"[v_start]","window":[0,7],"notFuture":true}', 'date_ymd');
    $mz = mod($Z, $DATA, $FULL, 'nurse');
    $mz->projectSettings['window-timezone'] = 'America/New_York';
    $r = ruleFor(page($mz, 'form', '2', 'visit_form'), 'win_nf_utc');
    check('@TODAY-UTC on a rule with a window: the window stays, notFuture is dropped with a note',
        $r && empty($r['configError']) && empty($r['windowNotFuture']) && ($r['windowLo'] ?? null) === 0
        && strpos(implode(' ', $r['windowNotFutureOff'] ?? []), 'filled by @TODAY-UTC') !== false);
    // ...on each branch of a branched rule too.
    $Z['win_nf_br'] = f('visit_form', '@TODAY-UTC @UVWINDOW={"from":"[v_start]","window":[0,7],"notFuture":true,"when":"[v_start]<>\'\'"} '
        . '@UVWINDOW={"from":"[v_start]","window":[0,14],"notFuture":true}', 'date_ymd');
    $mz = mod($Z, $DATA, $FULL, 'nurse');
    $mz->projectSettings['window-timezone'] = 'America/New_York';
    $r = ruleFor(page($mz, 'form', '2', 'visit_form'), 'win_nf_br');
    $notes = array_map(function ($b) { return [empty($b['windowNotFuture']), strpos(implode(' ', $b['windowNotFutureOff'] ?? []), 'filled by @TODAY-UTC') !== false]; },
        array_values($r['branches'] ?? []));
    check('@TODAY-UTC on a branched rule: every branch drops notFuture with the note', $notes === [[true, true], [true, true]]);

    // A branch selector read from another form, when the page was built: every
    // branch, the else branch too, may be the wrong one, so none blocks.
    $G = $DICT;
    $G['gate_br'] = f('visit_form', '@UVWINDOW={"notFuture":true,"blockSave":"hard","when":"[visit_date_bl]<>\'\'"} '
        . '@UVWINDOW={"notFuture":true,"blockSave":"hard"}', 'date_ymd');
    $r = ruleFor(page(mod($G, $DATA, $FULL, 'nurse'), 'form', '2', 'visit_form'), 'gate_br');
    $gates = array_map(function ($b) { return [!empty($b['snapshotGate']), $b['blockSave'] ?? null]; }, array_values($r['branches'] ?? []));
    check('a selector from another form: every branch, the else too, is marked and does not block (got ' . json_encode($gates) . ')',
        count($gates) === 2 && $gates[0][0] && $gates[1][0]);

    // ---- 2) the fold: live, snapshot, and nothing shipped when not entitled ---
    $r = ruleFor($p, 'visit_date_2');
    check('types and formats travel on the rule', $r && $r['dateType'] === 'date' && $r['dateFormat'] === 'dmy'
        && $r['fromType'] === 'date' && $r['fromFormat'] === 'dmy');
    check('entitled off-page "from": its saved Y-M-D is baked in', $r && $r['windowFromOp'] === ['lit', '2026-03-01']);
    check('...as a snapshot, so the rule cannot block', $r && $r['snapshotFields'] === ['visit_date_bl'] && empty($r['deferred']));
    check('...a "from" date read from another form is not a stale condition', $r && empty($r['snapshotGate']));
    $G = $DICT;
    $G['gate_nf'] = f('visit_form', '@UVWINDOW={"notFuture":true,"blockSave":"hard","when":"[visit_date_bl]<>\'\'"}', 'date_ymd');
    $rg = ruleFor(page(mod($G, $DATA, $FULL, 'nurse'), 'form', '2', 'visit_form'), 'gate_nf');
    check('a "when" read from another form: marked as a stale condition, so notFuture does not block either',
        $rg && !empty($rg['snapshotGate']) && $rg['snapshotFields'] === ['visit_date_bl']);
    $r = ruleFor($p, 'v_end');
    check('"from" on this page: a live ref', $r && $r['windowFromOp'] === ['ref', 'v_start', null] && empty($r['snapshotFields']));
    check('the server clock reaches the page', isset($p['cfg']['clock']) && $p['cfg']['clock'] === $CLOCK);
    check('the page lists its day- and month-first date fields', ($p['cfg']['dateFormats'] ?? null)
        === ['visit_date_2' => ['date', 'dmy'], 'v_end' => ['date', 'mdy']]);
    // The real clock carries what the page needs across a daylight-saving change.
    $UV = '\INSPIRE\UniversalValidator\UniversalValidator';
    $st = $UV::clockStamp(new \DateTimeImmutable('2026-10-20 12:00:00.250', new \DateTimeZone('Europe/London')));
    check('clockStamp: wall-clock day and time', $st['today'] === '2026-10-20' && $st['now'] === '2026-10-20 12:00:00');
    check('clockStamp: the moment in UTC milliseconds', $st['utc'] === gmmktime(11, 0, 0, 10, 20, 2026) * 1000 + 250);
    check('clockStamp: the next change and the offsets around it', $st['offset'] === 3600
        && $st['next'] === gmmktime(1, 0, 0, 10, 25, 2026) * 1000 && $st['offsetAfter'] === 0);
    $st = $UV::clockStamp(new \DateTimeImmutable('2026-10-20 12:00:00', new \DateTimeZone('UTC')));
    check('clockStamp: a zone with no change has none', $st['offset'] === 0 && $st['next'] === null && $st['offsetAfter'] === null);
    $st = $UV::clockStamp(new \DateTimeImmutable('2026-10-20 12:00:00+02:00'));
    check('clockStamp: a fixed offset has no change', $st['offset'] === 7200 && $st['next'] === null);
    // WIN-4: the hour a zone shows twice. The fixture holds the stamp of a
    // moment and what the clock is some time later; tests/window_js.cjs
    // advances the same stamp on the page and must reach the same clock.
    $foldFx = json_decode(file_get_contents(__DIR__ . '/window_fold_fixture.json'), true);
    check('fold fixture loads', is_array($foldFx) && !empty($foldFx['cases']));
    foreach ($foldFx['cases'] as $c) {
        $at0 = new \DateTimeImmutable($c['at'], new \DateTimeZone('UTC'));
        $zone = new \DateTimeZone($c['zone']);
        check('fold: ' . $c['name'] . ': the stamp (got ' . json_encode($UV::clockStamp($at0->setTimezone($zone))) . ')',
            $UV::clockStamp($at0->setTimezone($zone)) === $c['base']);
        foreach ($c['steps'] as $s) {
            $st = $UV::clockStamp($at0->modify('+' . intdiv($s['elapsedMs'], 1000) . ' seconds')->setTimezone($zone));
            $sl = \INSPIRE\UniversalValidator\TemporalLogic::clockSlack($st);
            $got = ['elapsedMs' => $s['elapsedMs'], 'now' => $st['now'], 'foldFuture' => $st['foldFuture'] ?? 0, 'foldPast' => $st['foldPast'] ?? 0,
                    'futureNow' => $sl['futureNow'], 'pastNow' => $sl['pastNow']];
            check('fold: ' . $c['name'] . ' +' . $s['elapsedMs'] . ' ms (got ' . json_encode($got) . ')', $got === $s);
            check('fold: ... foldUntil comes with foldFuture only', isset($st['foldUntil']) === isset($st['foldFuture']));
        }
    }
    $mz = mod($DICT, $DATA, $FULL, 'nurse');
    $rp = new \ReflectionProperty($UV, 'clockOverride'); $rp->setAccessible(true); $rp->setValue($mz, null);
    $mz->projectSettings['window-timezone'] = 'Europe/London';
    $pz = page($mz, 'form', '2', 'visit_form');
    check('the page clock carries its UTC moment and zone offsets', isset($pz['cfg']['clock'])
        && is_int($pz['cfg']['clock']['utc']) && is_int($pz['cfg']['clock']['offset'])
        && array_key_exists('next', $pz['cfg']['clock']) && array_key_exists('offsetAfter', $pz['cfg']['clock']));

    $p = page(mod($DICT, $DATA, $PART, 'nurse'), 'form', '2', 'visit_form');
    $r = ruleFor($p, 'visit_date_2');
    check('no rights to the "from" form: withheld, nothing shipped', $r && ($r['windowFromOp'] ?? null) === ['withheld']);
    check('no rights: the rule stays live for notFuture', $r && empty($r['deferred']));
    check('no rights: the saved date is nowhere in the page', strpos($p['html'], '2026-03-01') === false);
    check('no rights: no reason that would name the form', empty($r['deferredWhy']));

    // ---- shared-reference-fields: the project lets every form read the "from" date ----
    foreach (['visit_date_bl', ' other_field, [visit_date_bl] ', "x\nVISIT_DATE_BL"] as $listed) {
        $ms = mod($DICT, $DATA, $PART, 'nurse');
        $ms->projectSettings['shared-reference-fields'] = $listed;
        $p = page($ms, 'form', '2', 'visit_form');
        $r = ruleFor($p, 'visit_date_2');
        check('shared field (' . json_encode($listed) . '), no rights to its form: the saved date is used',
            $r && ($r['windowFromOp'] ?? null) === ['lit', '2026-03-01'] && empty($r['deferred']), json_encode($r['windowFromOp'] ?? null));
    }
    $ms = mod($DICT, $DATA, $PART, 'nurse');
    $ms->projectSettings['shared-reference-fields'] = 'collected, visit date bl, visit_date_bl;drop';
    $p = page($ms, 'form', '2', 'visit_form');
    check('shared field: a name that is not a field name is left out, the rest still count',
        (ruleFor($p, 'visit_date_2')['windowFromOp'] ?? null) === ['lit', '2026-03-01']);
    $ms = mod($DICT, $DATA, $PART, 'nurse');
    $ms->projectSettings['shared-reference-fields'] = 'collected';
    $p = page($ms, 'form', '2', 'visit_form');
    check('shared field: a field that is not listed stays withheld',
        (ruleFor($p, 'visit_date_2')['windowFromOp'] ?? null) === ['withheld'] && strpos($p['html'], '2026-03-01') === false);
    $ms = mod($DICT, $DATA, $PART, 'nurse');
    $ms->projectSettings['shared-reference-fields'] = 'visit_date_bl';
    $p = page($ms, 'survey', '2', 'visit_form');
    check('shared field: never on a survey',
        (ruleFor($p, 'visit_date_2')['windowFromOp'] ?? null) === ['withheld'] && strpos($p['html'], '2026-03-01') === false);
    $ms = mod($DICT, $DATA, [], 'nurse');
    $ms->projectSettings['shared-reference-fields'] = 'visit_date_bl';
    $p = page($ms, 'form', '2', 'visit_form');
    check('shared field: used also when the person\'s rights cannot be read',
        (ruleFor($p, 'visit_date_2')['windowFromOp'] ?? null) === ['lit', '2026-03-01'], json_encode(ruleFor($p, 'visit_date_2')['windowFromOp'] ?? null));

    $p = page(mod($DICT, $DATA, $FULL, 'nurse'), 'survey', '2', 'visit_form');
    $r = ruleFor($p, 'visit_date_2');
    check('survey: withheld, nothing shipped', $r && ($r['windowFromOp'] ?? null) === ['withheld'] && empty($r['deferred']));
    check('survey: the saved date is nowhere in the page', strpos($p['html'], '2026-03-01') === false);
    check('survey: a "from" on the same page stays live', ruleFor($p, 'v_end')['windowFromOp'] === ['ref', 'v_start', null]);

    $p = page(mod($DICT, $DATA, $FULL, 'nurse'), 'form', '', 'visit_form');
    $r = ruleFor($p, 'visit_date_2');
    check('new record: the "from" date is blank, not unknown', $r && $r['windowFromOp'] === ['lit', ''] && empty($r['deferred']));

    $NOWIN = ['record_id' => f('baseline_form'), 'a' => f('visit_form', '@UVASSERT="[a]<>\'x\'"')];
    $p = page(mod($NOWIN, [], $FULL, 'nurse'), 'form', '2', 'visit_form');
    check('no window rule: no clock on the page', is_array($p['cfg']) && !array_key_exists('clock', $p['cfg']));

    // ---- 3) the post-save audit ---------------------------------------------------
    $m = mod($DICT, $DATA, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $by = [];
    foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('audit: early visit logged', isset($by['visit_date_2']) && $by['visit_date_2']['type'] === 'window'
        && $by['visit_date_2']['reason'] === 'window-early' && $by['visit_date_2']['value'] === '2026-03-15');
    check('audit: tomorrow (server clock) is future', isset($by['collected']) && $by['collected']['reason'] === 'future');
    check('audit: a date inside its window is not logged', !isset($by['v_end']));
    check('audit: a misconfigured window logs nothing as data', !isset($by['bad_hours']) && !isset($by['bad_family']));

    $late = $DATA; $late['2'][351]['visit_date_2'] = '2026-04-06';
    $m = mod($DICT, $late, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('audit: late visit logged', isset($by['visit_date_2']) && $by['visit_date_2']['reason'] === 'window-late');

    $blank = $DATA; $blank['2'][351]['visit_date_bl'] = '';
    $m = mod($DICT, $blank, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('audit: a blank "from" date checks nothing', !isset($by['visit_date_2']));

    $junk = $DATA; $junk['2'][351]['v_end'] = '2026-02-30';
    $m = mod($DICT, $junk, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $u = findings($m, 'uvalidate-unconfigurable');
    check('audit: an impossible saved date is reported, not passed',
        (bool) array_filter($u, function ($e) { return $e['fields'] === 'v_end' && strpos($e['why'], 'not a date this rule can read') !== false; }));
    check('audit: ...and never logged as a violation', !array_filter(findings($m), function ($e) { return $e['field'] === 'v_end'; }));

    // An unreadable "from" date stops the window part only: "notFuture" does not
    // need it, so a future date is still a finding.
    $NF = $DICT;
    $NF['nf_end'] = f('visit_form', '@UVWINDOW={"from":"[v_start]","window":[0,7],"notFuture":true}', 'date_ymd');
    $nfData = $DATA; $nfData['2'][351]['v_start'] = '2026-02-30'; $nfData['2'][351]['nf_end'] = '2026-10-10';
    $m = mod($NF, $nfData, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $nf = array_values(array_filter(findings($m), function ($e) { return $e['field'] === 'nf_end'; }));
    check('audit: an unreadable "from" date still lets notFuture flag a future date', count($nf) === 1 && $nf[0]['reason'] === 'future');
    $nfData['2'][351]['nf_end'] = '2026-01-05';
    $m = mod($NF, $nfData, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    check('audit: ...a past date is reported as not checked, not passed',
        !array_filter(findings($m), function ($e) { return $e['field'] === 'nf_end'; })
        && (bool) array_filter(findings($m, 'uvalidate-unconfigurable'), function ($e) {
            return $e['fields'] === 'nf_end' && strpos($e['why'], 'the window was not checked (the date is not in the future)') !== false; }));
    $nfData['2'][351]['nf_end'] = '2026-02-31';
    $m = mod($NF, $nfData, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    check('audit: ...an unreadable value too is skipped, without claiming it is not in the future',
        (bool) array_filter(findings($m, 'uvalidate-unconfigurable'), function ($e) {
            return $e['fields'] === 'nf_end' && strpos($e['why'], 'field skipped') !== false; }));

    // After saving, a date and time gets the most margin the page could have
    // given: its 120 seconds plus 600 for a computer clock that is off.
    $DT = $DICT;
    $DT['dt_nf'] = f('visit_form', '@UVWINDOW={"notFuture":true}', 'datetime_ymd');
    $dtData = $DATA; $dtData['2'][351]['dt_nf'] = '2026-10-09 14:42';
    $m = mod($DT, $dtData, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    check('audit: a date and time within 12 minutes of now is not future',
        !array_filter(findings($m), function ($e) { return $e['field'] === 'dt_nf'; }));
    $dtData['2'][351]['dt_nf'] = '2026-10-09 14:43';
    $m = mod($DT, $dtData, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    check('audit: ...past it, it is', (bool) array_filter(findings($m), function ($e) { return $e['field'] === 'dt_nf' && $e['reason'] === 'future'; }));

    // ---- 4) reverse dependency: saving only the "from" form re-checks the window ---
    $m = mod($DICT, $DATA, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'baseline_form', 351, null, null, null, 1);
    $dep = array_values(array_filter(findings($m), function ($e) { return $e['field'] === 'visit_date_2'; }));
    check('reverse dependency: the window on visit_form is re-checked', count($dep) === 1 && $dep[0]['reason'] === 'window-early');
    check('reverse dependency: reported where the field lives', $dep && $dep[0]['instrument'] === 'visit_form');
    check('reverse dependency: an unrelated window is not re-audited',
        !array_filter(findings($m), function ($e) { return $e['field'] === 'collected'; }));

    // ---- 5) the scan: same verdicts, and one "today" per run --------------------
    $m = mod($DICT, $DATA, $FULL, 'nurse');
    $res = $m->scanProject(149);
    $by = []; foreach ($res['violations'] as $v) $by[$v['field']] = $v['reason'];
    check('scan: early visit and future date found', ($by['visit_date_2'] ?? null) === 'window-early' && ($by['collected'] ?? null) === 'future');
    check('scan: misconfigured windows are reported as rule problems, not data',
        !isset($by['bad_hours']) && (bool) array_filter($res['unconfigurable'], function ($u) { return in_array('bad_hours', $u['fields'], true); }));

    $plan = new \ReflectionMethod($m, 'scanPlan'); $plan->setAccessible(true);
    $record = new \ReflectionMethod($m, 'scanRecord'); $record->setAccessible(true);
    // A durable scan may start only for a reader entitled to every form it
    // reads; the "from" field's form is one of them.
    $own = $plan->invoke($m, 149, [])['ownership'];
    check('scan entitlement: the "from" field is read and owned by its form',
        ($own['visit_date_bl'] ?? null) === 'baseline_form' && ($own['visit_date_2'] ?? null) === 'visit_form');
    // Every scan request judges "today" by the clock when it runs. A durable run
    // used to pin the day it started, and then a record re-scanned on a later
    // day with that day's date was reported as "Date in the future".
    $p = $plan->invoke($m, 149, []);
    check('scan plan: no pinned clock', !array_key_exists('clock', $p));
    $found = [];
    $sink = new \INSPIRE\UniversalValidator\CallbackFindingSink(function (array $v) use (&$found) { $found[$v['field']] = $v['reason']; });
    $seen = []; $unconf = [];
    $record->invokeArgs($m, [$p, 149, '2', $DATA['2'], $sink, &$seen, &$unconf]);
    check('scan record: judged by the current clock', ($found['collected'] ?? null) === 'future');
    $later = mod($DICT, $DATA, $FULL, 'nurse');
    $rp = new \ReflectionProperty($later, 'clockOverride'); $rp->setAccessible(true);
    $rp->setValue($later, ['today' => '2026-10-10', 'now' => '2026-10-10 09:00:00']);
    $found = []; $seen = []; $unconf = [];
    $record->invokeArgs($later, [$plan->invoke($later, 149, []), 149, '2', $DATA['2'], $sink, &$seen, &$unconf]);
    check('scan record on the next day: that date is no longer future', !isset($found['collected']));

    // The project's time zone, when set, decides today and now.
    $clockOf = function ($zone) use ($DICT, $DATA, $FULL) {
        $z = mod($DICT, $DATA, $FULL, 'nurse');
        $rp = new \ReflectionProperty($z, 'clockOverride'); $rp->setAccessible(true);
        $rp->setValue($z, null);
        if ($zone !== null) $z->projectSettings['window-timezone'] = $zone;
        $sc = new \ReflectionMethod($z, 'serverClock'); $sc->setAccessible(true);
        return $sc->invoke($z, 149);
    };
    $kiri = (new \DateTimeImmutable('now', new \DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');
    $here = (new \DateTimeImmutable('now'))->format('Y-m-d');
    check('window-timezone: today is the date in that zone', $clockOf('Pacific/Kiritimati')['today'] === $kiri);
    check('window-timezone blank: the server zone', $clockOf(null)['today'] === $here);
    check('window-timezone unknown: the server zone, never an error', $clockOf('Mars/Olympus')['today'] === $here);
    check('window-timezone: an offset is not a zone name', $clockOf('+14:00')['today'] === $here);
    $vs = mod($DICT, $DATA, $FULL, 'nurse');
    $msg = $vs->validateSettings(['window-timezone' => 'Mars/Olympus']);
    check('window-timezone: an unknown name is refused when saved', is_string($msg) && strpos($msg, 'Mars/Olympus') !== false);
    check('window-timezone: a zone name saves', $vs->validateSettings(['window-timezone' => 'Africa/Douala']) === null);
    check('window-timezone: blank saves', $vs->validateSettings(['window-timezone' => '']) === null);
    // WIN-4: a backward-compatible name (one saved before a tzdata update made
    // it an alias) still sets the clock, and still saves.
    $offsetOf = function ($zone) { return (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->getOffset(); };
    check('WIN-4: Asia/Calcutta still sets the clock', $clockOf('Asia/Calcutta')['offset'] === $offsetOf('Asia/Kolkata'));
    check('WIN-4: US/Eastern still sets the clock', $clockOf('US/Eastern')['offset'] === $offsetOf('America/New_York'));
    check('WIN-4: a backward-compatible name saves', $vs->validateSettings(['window-timezone' => 'Europe/Kiev']) === null);
    // ...also where PHP does not know the old name, as on a server without
    // tzdata-legacy (Debian 13, Ubuntu 26.04): it opens the zone it names now
    // (ClockZones). No PHP knows Test/Calcutta, so it stands for such a name
    // on any server.
    $tzLinks = tempnam(sys_get_temp_dir(), 'uvtz');
    file_put_contents($tzLinks, json_encode(['links' => ['Test/Calcutta' => 'Asia/Kolkata']]));
    \INSPIRE\UniversalValidator\ClockZones::useFile($tzLinks);
    check('WIN-4, an old name PHP does not know: it still sets the clock', $clockOf('Test/Calcutta')['offset'] === $offsetOf('Asia/Kolkata'));
    check('WIN-4, an old name PHP does not know: it saves', $vs->validateSettings(['window-timezone' => 'Test/Calcutta']) === null);
    \INSPIRE\UniversalValidator\ClockZones::useFile(null);
    @unlink($tzLinks);
    // The shipped map, with the old names taken away from what PHP knows.
    \INSPIRE\UniversalValidator\ClockZones::useKnown(array_values(array_diff(
        \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), ['Asia/Calcutta', 'US/Eastern', 'Europe/Kiev'])));
    check('WIN-4 without tzdata-legacy: Asia/Calcutta still sets the clock', $clockOf('Asia/Calcutta')['offset'] === $offsetOf('Asia/Kolkata'));
    check('WIN-4 without tzdata-legacy: US/Eastern still sets the clock', $clockOf('US/Eastern')['offset'] === $offsetOf('America/New_York'));
    check('WIN-4 without tzdata-legacy: an old name saves', $vs->validateSettings(['window-timezone' => 'US/Eastern']) === null);
    check('WIN-4 without tzdata-legacy: an unknown name is still refused', is_string($vs->validateSettings(['window-timezone' => 'Mars/Olympus'])));
    \INSPIRE\UniversalValidator\ClockZones::useKnown(null);
    // WIN-5: the setting is read once per request, however many values are judged.
    $z = mod($DICT, $DATA, $FULL, 'nurse');
    $rp = new \ReflectionProperty($z, 'clockOverride'); $rp->setAccessible(true); $rp->setValue($z, null);
    $z->projectSettings['window-timezone'] = 'Africa/Douala';
    $sc = new \ReflectionMethod($z, 'serverClock'); $sc->setAccessible(true);
    $z->settingReads = [];
    for ($i = 0; $i < 50; $i++) $sc->invoke($z, 149);
    $reads = isset($z->settingReads['window-timezone']) ? $z->settingReads['window-timezone'] : 0;
    check('WIN-5: 50 clock reads read the time zone setting once (got ' . $reads . ')', $reads === 1);
    // WIN-8: a period reads only the day of its "from" date, so it may count
    // from a datetime field on a date field.
    $P8 = $DICT + ['p_field' => f('visit_form', '@UVWINDOW={"from":"[dose_at]","period":"month"}', 'date_ymd')];
    $r = ruleFor(page(mod($P8, $DATA, $FULL, 'nurse'), 'form', '2', 'visit_form'), 'p_field');
    check('WIN-8: a period from a datetime field is accepted on a date field', $r && empty($r['configError']));
    $pHits = function ($m) { return array_values(array_filter(findings($m), function ($e) { return ($e['field'] ?? '') === 'p_field'; })); };
    $V = $DATA; $V['2'][351]['dose_at'] = '2026-01-15 08:00'; $V['2'][351]['p_field'] = '2026-02-03';
    $m = mod($P8, $V, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $h = $pHits($m);
    check('WIN-8: a date after the month of the datetime is logged late', count($h) === 1 && $h[0]['reason'] === 'window-late');
    $V['2'][351]['p_field'] = '2026-01-20';
    $m = mod($P8, $V, $FULL, 'nurse');
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    check('WIN-8: a date in that month passes', $pHits($m) === []);
    // The report: the issue label and the staff detail line come from the registry.
    $dims = \INSPIRE\UniversalValidator\ScanDimensions::build(149, $DICT, [
        ['type' => 'window', 'fields' => ['visit_date_2'], 'windowFrom' => '[visit_date_bl]', 'windowLo' => 21, 'windowHi' => 35, 'windowUnit' => 'days'],
        ['type' => 'window', 'fields' => ['test_date'], 'windowFrom' => '[dob]', 'windowLo' => 0, 'windowUnit' => 'days'],
    ]);
    check('report detail: the window that was missed',
        \INSPIRE\UniversalValidator\MessageCatalog::detail(['type' => 'window', 'reason' => 'window-early'], $dims->rule(1))
        === 'The window opens 21 days after [visit_date_bl].');
    check('report detail: the closing bound',
        \INSPIRE\UniversalValidator\MessageCatalog::detail(['type' => 'window', 'reason' => 'window-late'], $dims->rule(1))
        === 'The window closes 35 days after [visit_date_bl].');
    check('report detail: an open end has no sentence, not half of one',
        \INSPIRE\UniversalValidator\MessageCatalog::detail(['type' => 'window', 'reason' => 'window-late'], $dims->rule(2)) === '');
    check('report detail: future has none',
        \INSPIRE\UniversalValidator\MessageCatalog::detail(['type' => 'window', 'reason' => 'future'], $dims->rule(1)) === '');
    check('report wording: catalog, not fallback',
        \INSPIRE\UniversalValidator\MessageCatalog::explain(['type' => 'window', 'reason' => 'future', 'rule' => 1], $dims->rule(1))
        === ['text' => 'The date is in the future.', 'source' => 'catalog']);


    // ---- 7) today, now, written dates, periods and notPast ------------------------
    $P9 = $DICT + [
        'w_today'     => f('visit_form', '@UVWINDOW={"from":"today","window":[-30,0]}', 'date_ymd'),
        'w_today_nf'  => f('visit_form', '@UVWINDOW={"from":"today","window":[-30,0],"notFuture":true}', 'date_ymd'),
        'w_field_nf'  => f('visit_form', '@UVWINDOW={"from":"[v_start]","window":[0,7],"notFuture":true}', 'date_ymd'),
        'w_now_p'     => f('visit_form', '@UVWINDOW={"from":"now","period":"month"}', 'datetime_ymd'),
        'w_past'      => f('visit_form', '@UVWINDOW={"notPast":true}', 'date_ymd'),
        'w_month'     => f('visit_form', '@UVWINDOW={"period":"month","offset":-1}', 'date_ymd'),
        'w_week'      => f('visit_form', '@UVWINDOW={"period":"week"}', 'date_ymd'),
        'w_week_mon'  => f('visit_form', '@UVWINDOW={"period":"week","weekStart":"monday"}', 'date_ymd'),
        'w_lit'       => f('visit_form', '@UVWINDOW={"from":"2026-01-01","window":[0,null]}', 'date_ymd'),
        'w_now'       => f('visit_form', '@UVWINDOW={"from":"now","window":[-2,0],"unit":"hours"}', 'datetime_ymd'),
        'w_of_field'  => f('visit_form', '@UVWINDOW={"from":"[v_start]","period":"month"}', 'date_ymd'),
        'w_lit_dt_p'  => f('visit_form', '@UVWINDOW={"from":"2026-01-01 08:00","period":"month"}', 'date_ymd'),
        'w_today_dtp' => f('visit_form', '@UVWINDOW={"period":"week"}', 'datetime_ymd'),
        'bad_now_d'   => f('visit_form', '@UVWINDOW={"from":"now","window":[-1,0]}', 'date_ymd'),
        'bad_today_dt'=> f('visit_form', '@UVWINDOW={"from":"today","window":[-1,0]}', 'datetime_ymd'),
        'bad_lit_fam' => f('visit_form', '@UVWINDOW={"from":"2026-01-01 08:00","window":[0,1]}', 'date_ymd'),
    ];
    $D9 = $DATA;
    $D9['2'][351] += ['w_today' => '2026-09-01', 'w_today_nf' => '2026-09-01', 'w_field_nf' => '2026-03-01', 'w_now_p' => '', 'w_past' => '2026-10-01', 'w_month' => '2026-09-15', 'w_week' => '',
        'w_week_mon' => '', 'w_lit' => '2025-12-31', 'w_now' => '2026-10-09 12:27', 'w_of_field' => '2026-01-31',
        'w_lit_dt_p' => '', 'w_today_dtp' => ''];
    $p = page(mod($P9, $D9, $FULL, 'nurse'), 'form', '2', 'visit_form');
    $e9 = function ($field) use ($p) { $r = ruleFor($p, $field); return $r && isset($r['configError']) ? $r['configError'] : ''; };
    check('"from": "now" on a date field: refused', strpos($e9('bad_now_d'), '"from": "now" is a date and time') !== false);
    check('"from": "today" on a datetime field: refused', strpos($e9('bad_today_dt'), '"from": "today" is a date') !== false);
    check('a written date of another kind: refused', strpos($e9('bad_lit_fam'), 'is a date with a time and this field holds dates without a time') !== false);
    foreach (['w_today', 'w_past', 'w_month', 'w_week', 'w_lit', 'w_now', 'w_of_field', 'w_lit_dt_p', 'w_today_dtp'] as $okf) {
        check($okf . ': configures', ruleFor($p, $okf) !== null && $e9($okf) === '');
    }
    $r = ruleFor($p, 'w_today');
    check('"from": "today" travels as windowAnchor, never as a field', ($r['windowAnchor'] ?? null) === 'today' && !isset($r['windowFrom']));
    $r = ruleFor($p, 'w_month');
    check('a period with no "from" is the period holding today', ($r['windowAnchor'] ?? null) === 'today'
        && ($r['windowPeriod'] ?? null) === 'month' && ($r['windowOffLo'] ?? null) === -1 && ($r['windowOffHi'] ?? null) === -1);
    check('a week starts on Monday by default', (ruleFor($p, 'w_week')['windowWeekStart'] ?? null) === 'monday');
    $m9 = mod($P9, $D9, $FULL, 'nurse');
    $m9->projectSettings['window-week-start'] = 'sunday';
    $p9 = page($m9, 'form', '2', 'visit_form');
    check('the project setting moves the week start', (ruleFor($p9, 'w_week')['windowWeekStart'] ?? null) === 'sunday');
    check('...a rule\'s own weekStart wins', (ruleFor($p9, 'w_week_mon')['windowWeekStart'] ?? null) === 'monday');
    // The saved values of the fields a today-relative part judges.
    $ws = isset($p['cfg']['windowSaved']) ? $p['cfg']['windowSaved'] : null;
    check('windowSaved: the saved value of each today-relative field', is_array($ws) && ($ws['w_today'] ?? null) === '2026-09-01'
        && ($ws['w_past'] ?? null) === '2026-10-01' && ($ws['w_month'] ?? null) === '2026-09-15' && array_key_exists('w_now', $ws));
    check('windowSaved: a window counted from a field or a written date is not listed',
        !array_key_exists('w_lit', $ws ?? []) && !array_key_exists('w_of_field', $ws ?? []) && !array_key_exists('visit_date_2', $ws ?? []));
    // WIN-2: notFuture is judged against the save day by the audit, so the
    // page needs the saved value to tell an unchanged value from a new one.
    check('windowSaved: notFuture alone is listed too (WIN-2)', ($ws['collected'] ?? null) === '2026-10-10');
    $pu = page(mod($P9, $D9, $FULL, 'nurse'), 'form', '9', 'visit_form');
    check('windowSaved: a saved value that could not be read is null, so nothing is judged against today',
        is_array($pu['cfg']['windowSaved'] ?? null) && array_key_exists('w_today', $pu['cfg']['windowSaved']) && $pu['cfg']['windowSaved']['w_today'] === null);
    $pn = page(mod($P9, $D9, $FULL, 'nurse'), 'form', null, 'visit_form');
    check('windowSaved: a record not saved yet sends an empty object', strpos($pn['raw'] ?? $pn['html'], '"windowSaved":{}') !== false);
    $pw = page(mod(array_intersect_key($DICT, array_flip(['record_id', 'visit_date_bl', 'visit_date_2', 'v_start', 'v_end'])), $DATA, $FULL, 'nurse'),
        'form', '2', 'visit_form');
    check('windowSaved: no today-relative rule, no windowSaved', is_array($pw['cfg']) && !empty($pw['cfg']['rules'])
        && !array_key_exists('windowSaved', $pw['cfg']));

    // Time zones: notPast reads as in the past where the filling zone runs behind.
    $Z9 = $P9;
    $Z9['np_utc']   = f('visit_form', '@NOW-UTC @UVWINDOW={"notPast":true}', 'datetime_ymd');
    $Z9['td_utc']   = f('visit_form', '@TODAY-UTC @UVWINDOW={"from":"today","window":[-7,0]}', 'date_ymd');
    $Z9['np_win']   = f('visit_form', '@TODAY-UTC @UVWINDOW={"from":"[v_start]","window":[0,7],"notPast":true}', 'date_ymd');
    $z9 = function ($tz, $field) use ($Z9, $D9, $FULL) {
        $mz = mod($Z9, $D9, $FULL, 'nurse');
        if ($tz !== null) $mz->projectSettings['window-timezone'] = $tz;
        return ruleFor(page($mz, 'form', '2', 'visit_form'), $field);
    };
    $r = $z9('Africa/Lagos', 'np_utc');
    check('@NOW-UTC with notPast and a clock ahead of UTC: refused', strpos($r['configError'] ?? '', '"notPast" cannot be judged on a field filled by @NOW-UTC') !== false
        && strpos($r['configError'] ?? '', 'runs behind') !== false);
    check('@NOW-UTC with notPast and a clock behind UTC: allowed', empty($z9('America/New_York', 'np_utc')['configError']));
    check('@TODAY-UTC with "from": "today" in another zone: refused', strpos($z9('America/New_York', 'td_utc')['configError'] ?? '', '"from": "today" cannot be judged') !== false);
    $r = $z9('Africa/Lagos', 'np_win');
    check('@TODAY-UTC with a window from a field and notPast: the window stays, notPast is dropped with a note',
        $r && empty($r['configError']) && empty($r['windowNotPast']) && ($r['windowLo'] ?? null) === 0
        && strpos(implode(' ', $r['windowNotFutureOff'] ?? []), '"notPast" cannot be judged') !== false);

    // The audit and the scan judge each value against the day it was saved.
    $lastLog = null;
    $stamps = function ($m, array $rows) use (&$lastLog) {
        $db = new WinLog();
        $lastLog = $db;
        foreach ($rows as $i => $row) $db->rows[] = array_merge([$i + 1, 149, '2', 351], $row);
        $vs = \INSPIRE\UniversalValidator\ValueStamps::forProject($db, 149, new \DateTimeZone('UTC'), new \DateTimeZone('UTC'));
        $rp = new \ReflectionProperty($m, 'valueStampsOverride'); $rp->setAccessible(true); $rp->setValue($m, $vs);
        return $m;
    };
    $audit = function ($m) {
        $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
        $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
        $un = []; foreach (findings($m, 'uvalidate-unconfigurable') as $e) $un[$e['fields']][] = $e['why'];
        return [$by, $un];
    };
    $row = function ($ts, $dv, $ev = 'UPDATE') { return [$ts, $dv, 'redcap_data', $ev]; };
    // w_today 2026-09-01: inside [-30,0] of a save on 2026-09-02, 38 days before today.
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20260902100000', "w_today = '2026-09-01'")]));
    check('audit: a value saved on 2026-09-02 is judged against that day, not today', !isset($by['w_today']) && !isset($un['w_today']));
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20261009090000', "w_today = '2026-09-01'")]));
    check('audit: saved today, 38 days back is early', ($by['w_today']['reason'] ?? null) === 'window-early'
        && ($by['w_today']['as_of'] ?? null) === '2026-10-09');
    // REDCap logs a save before the hook runs, so a value the log does not show
    // has a gap in its history: not judged against any day, never against today.
    $notKnown = function ($un, $f, $why) { return isset($un[$f]) && (bool) array_filter($un[$f], function ($w) use ($why) {
        return strpos($w, 'the day this value was saved is not known (' . $why . ')') !== false; }); };
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20260902100000', "w_today = '2026-08-30'")]));
    check('audit: a value the log shows another value for is not checked', !isset($by['w_today'])
        && $notKnown($un, 'w_today', 'the project log shows another value for it'));
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20260902100000', "wt = '1'")]));
    check('audit: a field the log never shows for the record is not checked', !isset($by['w_today'])
        && $notKnown($un, 'w_today', 'the project log does not show when it was saved'));
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), []));
    check('audit: a record with no log rows is not checked', !isset($by['w_today'])
        && $notKnown($un, 'w_today', 'the project log holds nothing for this record'));
    // A verdict no save day can change needs no log read.
    $DF = $D9; $DF['2'][351]['w_past'] = '2026-10-20';
    list($by, $un) = $audit($stamps(mod($P9, $DF, $FULL, 'nurse'), []));
    check('audit: notPast alone and a date after today: passed without the log', !isset($by['w_past']) && !isset($un['w_past']));
    // Only notFuture on this dictionary, so the log reads counted are its own.
    $PC = ['record_id' => $DICT['record_id'], 'v_start' => $DICT['v_start'], 'collected' => $DICT['collected']];
    $DF = $D9; $DF['2'][351]['collected'] = '2026-10-20';
    $lastLog = null;
    list($by, $un) = $audit($stamps(mod($PC, $DF, $FULL, 'nurse'), []));
    check('audit: notFuture and a date after today: future without the log', ($by['collected']['reason'] ?? null) === 'future'
        && !isset($by['collected']['as_of']));
    $readsFree = $lastLog->reads;
    $DF['2'][351]['collected'] = '2026-10-01';
    list($by, $un) = $audit($stamps(mod($PC, $DF, $FULL, 'nurse'), []));
    check('audit: ...a date before today does read the log (' . $readsFree . ' then ' . $lastLog->reads . ' reads)',
        $lastLog->reads > $readsFree);
    // notPast and a period, against their save day.
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20260930080000', "w_past = '2026-10-01',\nw_month = '2026-09-15'")]));
    check('audit: notPast judged on the day it was saved', !isset($by['w_past']));
    check('audit: last month judged on the day it was saved (September 30: August)', ($by['w_month']['reason'] ?? null) === 'window-late');
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20261002080000', "w_past = '2026-10-01',\nw_month = '2026-09-15'")]));
    check('audit: saved the day after, notPast finds it', ($by['w_past']['reason'] ?? null) === 'past' && ($by['w_past']['as_of'] ?? null) === '2026-10-02');
    check('audit: last month on October 2 is September', !isset($by['w_month']));
    // notFuture moves to the save day: a date that was in the future when saved.
    $DN = $D9; $DN['2'][351]['collected'] = '2026-10-05';
    list($by, $un) = $audit($stamps(mod($P9, $DN, $FULL, 'nurse'), [$row('20261001080000', "collected = '2026-10-05'")]));
    check('audit: notFuture on the save day finds a date that was in the future then', ($by['collected']['reason'] ?? null) === 'future');
    list($by, $un) = $audit($stamps(mod($P9, $DN, $FULL, 'nurse'), [$row('20261001080000', "wt = '1'")]));
    check('audit: notFuture with no save day falls back to today, never a false finding', !isset($by['collected'])
        && !isset($un['collected']));
    // "now": a span of 120 s either side of the save moment.
    $DW = $D9; $DW['2'][351]['w_now'] = '2026-10-09 12:17';
    list($by, $un) = $audit($stamps(mod($P9, $DW, $FULL, 'nurse'), [$row('20261009143000', "w_now = '2026-10-09 12:17'")]));
    check('audit: now [-2,0] hours, 2 h 13 min before the save is early', ($by['w_now']['reason'] ?? null) === 'window-early'
        && ($by['w_now']['as_of'] ?? null) === '2026-10-09 14:30');
    $DW = $D9; $DW['2'][351]['w_now'] = '2026-10-09 14:42';
    list($by, $un) = $audit($stamps(mod($P9, $DW, $FULL, 'nurse'), [$row('20261009143000', "w_now = '2026-10-09 14:42'")]));
    check('audit: now [-2,0] hours, 12 minutes after the save is inside the margin', !isset($by['w_now']));
    $DW = $D9; $DW['2'][351]['w_now'] = '2026-10-09 14:43';
    list($by, $un) = $audit($stamps(mod($P9, $DW, $FULL, 'nurse'), [$row('20261009143000', "w_now = '2026-10-09 14:43'")]));
    check('audit: ...13 minutes after is late', ($by['w_now']['reason'] ?? null) === 'window-late');
    $DW = $D9; $DW['2'][351]['w_now'] = '2026-10-09 12:19';
    list($by, $un) = $audit($stamps(mod($P9, $DW, $FULL, 'nurse'), [$row('20261009143000', "w_now = '2026-10-09 12:19'")]));
    check('audit: ...2 h 11 min before is inside the margin', !isset($by['w_now']));
    // WIN-4: a save in the hour the clocks show twice. The reviewer's case:
    // a time of 01:50 summer time, saved 15 minutes later at 01:05 winter time.
    $foldAudit = function ($value, $ts, $logZone, $clockZone, $field = 'nf_dt') use ($P9, $D9, $FULL, $row, $audit) {
        $DW = $D9; $DW['2'][351][$field] = $value;
        $m = mod($P9 + ['nf_dt' => f('visit_form', '@UVWINDOW={"notFuture":true}', 'datetime_ymd')], $DW, $FULL, 'nurse');
        $db = new WinLog();
        $db->rows[] = array_merge([1, 149, '2', 351], $row($ts, $field . " = '" . $value . "'"));
        $vs = \INSPIRE\UniversalValidator\ValueStamps::forProject($db, 149, new \DateTimeZone($logZone), new \DateTimeZone($clockZone));
        $rp = new \ReflectionProperty($m, 'valueStampsOverride'); $rp->setAccessible(true); $rp->setValue($m, $vs);
        return $audit($m);
    };
    list($by, $un) = $foldAudit('2025-11-02 01:50', '20251102010500', 'America/New_York', 'America/New_York');
    check('audit: a time from the first showing of a repeated hour, saved in the second, is not in the future (WIN-4)',
        !isset($by['nf_dt']) && !isset($un['nf_dt']));
    list($by, $un) = $foldAudit('2025-11-02 03:20', '20251102010500', 'America/New_York', 'America/New_York');
    check('audit: ... a time past the hour and its margin still is', ($by['nf_dt']['reason'] ?? null) === 'future');
    list($by, $un) = $foldAudit('2025-10-26 01:50', '20251026010500', 'America/New_York', 'America/New_York');
    check('audit: ... and so is the same time a week before, when no hour repeats', ($by['nf_dt']['reason'] ?? null) === 'future');
    // The save's log time is 23:30 in Denver or 00:30 the next day: the day is not known.
    list($by, $un) = $foldAudit('2025-11-01', '20251102013000', 'America/New_York', 'America/Denver', 'w_past');
    check('audit: a save whose repeated hour lies either side of midnight has no known day',
        !isset($by['w_past']) && $notKnown($un, 'w_past', 'the project log gives its time in an hour the clocks showed twice, either side of midnight'));
    // "now" with a period takes the plain now: the month is October, with no margin into September.
    $DW = $D9; $DW['2'][351]['w_now_p'] = '2026-09-30 23:59';
    list($by, $un) = $audit($stamps(mod($P9, $DW, $FULL, 'nurse'), [$row('20261001000100', "w_now_p = '2026-09-30 23:59'")]));
    check('audit: "now" with a period: a minute before the month is early', ($by['w_now_p']['reason'] ?? null) === 'window-early');
    $DW['2'][351]['w_now_p'] = '2026-10-01 00:00';
    list($by, $un) = $audit($stamps(mod($P9, $DW, $FULL, 'nurse'), [$row('20261001000100', "w_now_p = '2026-10-01 00:00'")]));
    check('audit: "now" with a period: the month itself passes', !isset($by['w_now_p']));
    // asOf goes only on a verdict that rests on the save day.
    list($by, $un) = $audit($stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20260902100000', "w_field_nf = '2026-03-01'")]));
    check('audit: a window counted from a field carries no as_of', ($by['w_field_nf']['reason'] ?? null) === 'window-late'
        && !isset($by['w_field_nf']['as_of']));
    // notPast with a "from" this context could not resolve is still judged.
    $fw = new \ReflectionMethod($UV, 'findingsWindow'); $fw->setAccessible(true);
    $npRule = ['type' => 'window', 'fields' => ['np_from'], 'windowFrom' => '[v_start]', 'windowLo' => 0, 'windowHi' => null,
        'windowUnit' => 'days', 'windowNotPast' => true, 'dateType' => 'date', 'fromType' => 'date'];
    $mnp = $stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20261002100000', "np_from = '2026-10-01'")]);
    $res = $fw->invoke($mnp, $npRule, 'window', ['np_from' => '2026-10-01'], [], null, 149, '2', 351, ['v_start' => 'unreadable'], ['instance' => 1]);
    check('audit: notPast is judged when the "from" date cannot be resolved', count($res['invalid']) === 1
        && $res['invalid'][0]['reason'] === 'past' && ($res['invalid'][0]['asOf'] ?? null) === '2026-10-02');
    $mnp = $stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20261002100000', "np_from = '2026-10-02'")]);
    $res = $fw->invoke($mnp, $npRule + ['windowNotFuture' => true], 'window', ['np_from' => '2026-10-02'], [], null, 149, '2', 351, ['v_start' => 'unreadable'], ['instance' => 1]);
    check('audit: ...a date that passes both says so', !$res['invalid'] && (bool) array_filter($res['unconfigurable'], function ($u) {
        return strpos($u['why'], 'the window was not checked (the date is neither in the future nor in the past)') !== false; }));
    // A saved value that is not valid UTF-8 never stops the page config.
    $DU = $D9; $DU['2'][351]['w_today'] = "2026-09-01\xA0";
    $pu8 = page(mod($P9, $DU, $FULL, 'nurse'), 'form', '2', 'visit_form');
    check('windowSaved: a value that is not UTF-8 is null, and the page still gets its rules',
        is_array($pu8['cfg']) && !empty($pu8['cfg']['rules']) && array_key_exists('w_today', $pu8['cfg']['windowSaved'])
        && $pu8['cfg']['windowSaved']['w_today'] === null);
    // WIN-9: a page with a today-relative rule read the record twice, once for
    // the conditions and "from" dates and once for the saved values.
    \REDCap::$reads = [];
    $p1 = page(mod($P9, $D9, $FULL, 'nurse'), 'form', '2', 'visit_form');
    check('page: the record is read once for the conditions and the saved values (WIN-9) (got ' . count(\REDCap::$reads) . ' reads)',
        count(\REDCap::$reads) === 1 && in_array('w_past', \REDCap::$reads[0], true) && in_array('v_start', \REDCap::$reads[0], true));
    check('page: ... and the saved values are those of the record',($p1['cfg']['windowSaved']['w_past'] ?? null) === '2026-10-01'
        && ($p1['cfg']['windowSaved']['w_today'] ?? null) === '2026-09-01' && ($p1['cfg']['windowSaved']['w_now'] ?? null) === '2026-10-09 12:27');
    check('page: ... the rule counted from a field still gets its "from" as a live ref',
        (ruleFor($p1, 'w_field_nf')['windowFromOp'] ?? null) === ['ref', 'v_start', null]);
    $PN = ['record_id' => $DICT['record_id'], 'w_past' => $P9['w_past']];
    \REDCap::$reads = [];
    $p2 = page(mod($PN, $D9, $FULL, 'nurse'), 'form', '2', 'visit_form');
    check('page: with no condition to fold, the saved values are still read, once', count(\REDCap::$reads) === 1
        && ($p2['cfg']['windowSaved']['w_past'] ?? null) === '2026-10-01');
    \REDCap::$reads = [];
    $p3 = page(mod($PN, $D9, $FULL, 'nurse'), 'form', null, 'visit_form');
    check('page: a record not saved yet reads nothing', \REDCap::$reads === []);
    // The scan: no save in progress, so a value the log does not show is not checked.
    $ms = $stamps(mod($P9, $D9, $FULL, 'nurse'), [$row('20260902100000', "w_today = '2026-08-30'"), $row('20261009090000', "w_past = '2026-10-01'")]);
    $res = $ms->scanProject(149);
    // The durable scan keeps that day on its finding row.
    $ctx = $ms->durableScanContext(149, ['valueCeiling' => 'locations', 'generation' => 7, 'runSeq' => 7]);
    $dur = [];
    if (!empty($ctx['ok'])) {
        $er = $ctx['evaluate']('2', \REDCap::$data['2']);
        foreach ($er['findings'] as $f) $dur[$f['field']] = $f;
    }
    check('durable scan: the finding row keeps as_of (' . json_encode(isset($ctx['why']) ? $ctx['why'] : null) . ')',
        ($dur['w_past']['as_of'] ?? null) === '2026-10-09' && array_key_exists('as_of', $dur['collected'] ?? ['as_of' => null]));
    // The run's read names its records to the log reader, which then reads
    // their saves in one query, not one per record (WIN-3).
    if (!empty($ctx['ok'])) {
        $ctx['read'](['8', '9']);
        $rp = new \ReflectionProperty($ms, 'valueStampsOverride'); $rp->setAccessible(true);
        $ex = new \ReflectionProperty(\INSPIRE\UniversalValidator\ValueStamps::class, 'expected'); $ex->setAccessible(true);
        check('durable scan: the records of a read are named to the log reader',
            array_map('strval', array_keys($ex->getValue($rp->getValue($ms)))) === ['8', '9']);
    }
    $sv = []; foreach ($res['violations'] as $v) $sv[$v['field']] = $v;
    check('scan: a value the log shows another value for is not checked', !isset($sv['w_today'])
        && (bool) array_filter($res['unconfigurable'], function ($u) { return in_array('w_today', $u['fields'], true)
            && strpos($u['why'], 'the project log shows another value for it') !== false; }));
    $wtn = array_values(array_filter($res['unconfigurable'], function ($u) { return in_array('w_today_nf', $u['fields'], true); }));
    check('scan: a window from today with an unknown save day is not judged against today, notFuture still is (got ' . json_encode($wtn) . ')',
        !isset($sv['w_today_nf']) && count($wtn) === 1 && strpos($wtn[0]['why'], 'the day this value was saved is not known') !== false);
    check('scan: a value whose save day is not known is not checked, and the report says why', !isset($sv['w_month'])
        && (bool) array_filter($res['unconfigurable'], function ($u) { return in_array('w_month', $u['fields'], true)
            && strpos($u['why'], 'the day this value was saved is not known (the project log does not show when it was saved)') !== false; }));
    check('scan: the day judged against travels with the finding', ($sv['w_past']['reason'] ?? null) === 'past' && ($sv['w_past']['asOf'] ?? null) === '2026-10-09');
    // The report names that day.
    $dims = \INSPIRE\UniversalValidator\ScanDimensions::build(149, $P9, [
        ['type' => 'window', 'fields' => ['w_today'], 'windowAnchor' => 'today', 'windowLo' => -30, 'windowHi' => 0, 'windowUnit' => 'days'],
        ['type' => 'window', 'fields' => ['w_month'], 'windowAnchor' => 'today', 'windowPeriod' => 'month', 'windowOffLo' => -1, 'windowOffHi' => -1],
        ['type' => 'window', 'fields' => ['w_of_field'], 'windowFrom' => '[v_start]', 'windowPeriod' => 'month'],
    ]);
    $MC = \INSPIRE\UniversalValidator\MessageCatalog::class;
    check('report detail: a window from today, with the day it was judged against',
        $MC::detail(['type' => 'window', 'reason' => 'window-early', 'asOf' => '2026-10-09'], $dims->rule(1))
        === 'The window opens 30 days before today. Judged against 2026-10-09, when this value was saved.');
    check('report detail: a snapshot made before the bounds had names keeps its sentence',
        $MC::detail(['type' => 'window', 'reason' => 'window-early'], ['detail' => ['windowLo' => '21', 'windowUnit' => 'days', 'windowFrom' => '[v]']])
        === 'The window opens 21 days from [v].');
    check('report detail: a period with an offset',
        $MC::detail(['type' => 'window', 'reason' => 'window-late'], $dims->rule(2)) === 'The date must be in last month.');
    check('report detail: the period of a field', $MC::detail(['type' => 'window', 'reason' => 'window-early'], $dims->rule(3))
        === 'The date must be in the month of [v_start].');
    check('report detail: past names the day only', $MC::detail(['type' => 'window', 'reason' => 'past', 'asOf' => '2026-10-02'], $dims->rule(1))
        === 'Judged against 2026-10-02, when this value was saved.');
    check('report wording: past', $MC::explain(['type' => 'window', 'reason' => 'past', 'rule' => 1], $dims->rule(1))
        === ['text' => 'The date is in the past.', 'source' => 'catalog']);
    check('report issue label: past', \INSPIRE\UniversalValidator\ModeRegistry::issueLabel('window', 'past') === 'Date in the past');

    // ---- WIN-1: "notPast" alone keeps the rule live when the "from" date cannot be read
    // A window counted from a date on a repeating lab form: "ambiguous" on the visit form.
    $RF = ['nurse' => ['forms' => ['baseline_form' => '1', 'visit_form' => '1', 'lab_form' => '1']]];
    $WD = $DICT + [
        'lab_date' => f('lab_form', '', 'date_ymd'),
        'np_rep'   => f('visit_form', '@UVWINDOW={"from":"[lab_date]","window":[0,7],"notPast":true,"blockSave":"hard"}', 'date_ymd'),
        'np_none'  => f('visit_form', '@UVWINDOW={"from":"[lab_date]","window":[0,7],"blockSave":"hard"}', 'date_ymd'),
        'np_x'     => f('visit_form', '@UVWINDOW={"from":"[lab_date][3]","window":[0,7],"notPast":true,"blockSave":"hard"}', 'date_ymd'),
    ];
    $WDATA = ['2' => [
        351 => $DATA['2'][351] + ['np_rep' => '2026-10-01', 'np_none' => '2026-10-01', 'np_x' => '2026-10-01'],
        'repeat_instances' => [351 => ['lab_form' => [1 => ['lab_date' => '2026-09-28'], 2 => ['lab_date' => '2026-10-02']]]],
    ]];
    $p = page(mod($WD, $WDATA, $RF, 'nurse'), 'form', '2', 'visit_form');
    $r = ruleFor($p, 'np_rep');
    check('WIN-1: with notPast alone only the "from" date is withheld, and the rule stays live (got ' . json_encode($r) . ')',
        $r && ($r['windowFromOp'] ?? null) === ['withheld'] && empty($r['deferred']) && !empty($r['windowFromOpWhy']));
    $r = ruleFor($p, 'np_none');
    check('WIN-1: a window with neither notPast nor notFuture is still deferred whole', $r && !empty($r['deferred']));
    // notPast is judged against the day the value was saved, read from the log.
    $WLOG = [['20261009143000', "np_rep = '2026-10-01',\nnp_x = '2026-10-01'", 'redcap_data', 'UPDATE']];
    $m = $stamps(mod($WD, $WDATA, $RF, 'nurse'), $WLOG);
    $m->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $by = []; foreach (findings($m) as $e) $by[$e['field']] = $e;
    check('WIN-1: the audit logs the past date, as the page now says it does', isset($by['np_rep']) && $by['np_rep']['reason'] === 'past');
    // The extended path: an instance that does not exist cannot be read either.
    $mx = mod($WD, $WDATA, $RF, 'nurse');
    $mx->projectSettings['enable-event-instance-refs'] = true;
    $r = ruleFor(page($mx, 'form', '2', 'visit_form'), 'np_x');
    check('WIN-1 extended: the "from" date is withheld, the rule stays live (got ' . json_encode($r) . ')',
        $r && ($r['windowFromOp'] ?? null) === ['withheld'] && empty($r['deferred']));
    $mx = $stamps(mod($WD, $WDATA, $RF, 'nurse'), $WLOG);
    $mx->projectSettings['enable-event-instance-refs'] = true;
    $mx->redcap_save_record(149, '2', 'visit_form', 351, null, null, null, 1);
    $by = []; foreach (findings($mx) as $e) $by[$e['field']] = $e;
    $notChecked = array_filter(findings($mx, 'uvalidate-unconfigurable'), function ($u) {
        return in_array('np_x', (array) ($u['fields'] ?? []), true) || strpos(json_encode($u), 'np_x') !== false;
    });
    check('WIN-1 extended: the audit judges notPast instead of calling the rule unavailable',
        isset($by['np_x']) && $by['np_x']['reason'] === 'past' && !$notChecked);
    check('WIN-1: the registry withholds for either key, and for neither does not',
        \INSPIRE\UniversalValidator\ModeRegistry::withholds(['withholdIf' => ['windowNotFuture', 'windowNotPast']], ['windowNotPast' => true])
        && !\INSPIRE\UniversalValidator\ModeRegistry::withholds(['withholdIf' => ['windowNotFuture', 'windowNotPast']], ['windowLo' => 0])
        && \INSPIRE\UniversalValidator\ModeRegistry::withholds(['withholdIf' => 'windowNotFuture'], ['windowNotFuture' => true]));

    // W10BF-3: A DURABLE RUN IS JUDGED AS OF THE DAY IT FROZE. notFuture on a
    // value whose saved day the log does not show is judged against today,
    // and a run that read such values either side of midnight held two
    // answers. The context takes the run's clock (asOf) and judges by it; the
    // clock here (CLOCK, 2026-10-09) is the request's.
    $PF = $DICT + ['nf_date' => f('visit_form', '@UVWINDOW={"notFuture":true}', 'date_ymd')];
    $frozen = ['today' => '2026-10-07', 'now' => '2026-10-07 23:00:00'];
    // $settled: the worker found the record unchanged since the run was
    // planned (review rvc2-1), so the value was there by the frozen day.
    $judge = function ($value, $asOf, $settled = true) use ($PF, $DATA, $FULL, $stamps) {
        $d = $DATA;
        $d['2'][351]['nf_date'] = $value;
        $m = $stamps(mod($PF, $d, $FULL, 'nurse'), []);   // the log holds nothing: the saved day is not known
        $opts = ['valueCeiling' => 'locations', 'generation' => 7, 'runSeq' => 7];
        if ($asOf !== null) $opts['asOf'] = $asOf;
        $ctx = $m->durableScanContext(149, $opts);
        $out = ['clock' => isset($ctx['clock']) ? $ctx['clock'] : 'none', 'reason' => null, 'unknown' => []];
        if (!empty($ctx['ok'])) {
            $er = $ctx['evaluate']('2', \REDCap::$data['2'], $settled);
            foreach ($er['findings'] as $f) {
                if ($f['field'] === 'nf_date') $out['reason'] = $f['reason_code'];
            }
            foreach ($er['problems'] as $p) {
                if (strpos(json_encode($p), 'nf_date') !== false) $out['unknown'][] = $p;
            }
        }
        $jc = new \ReflectionProperty($m, 'judgedClock');
        $jc->setAccessible(true);
        $out['after'] = $jc->getValue($m);
        $js = new \ReflectionProperty($m, 'judgedSettled');
        $js->setAccessible(true);
        $out['settledAfter'] = $js->getValue($m);
        return $out;
    };
    $future = \INSPIRE\UniversalValidator\Scan\ReasonCode::code('future');
    $live = $judge('2026-10-08', null);
    $kept = $judge('2026-10-08', $frozen);
    check('W10BF-3: judged by the request\'s clock, a date of yesterday with no saved day is not in the future',
        $live['reason'] === null);
    check('W10BF-3: judged as of the day the run froze, the same value on a record unchanged since is in the future, as it was on that day',
        $kept['reason'] === $future);
    check('W10BF-3: a date after the request\'s clock is in the future either way',
        $judge('2026-10-10', null)['reason'] === $future && $judge('2026-10-10', $frozen)['reason'] === $future);
    check('W10BF-3: and a date before the frozen day is in the future neither way',
        $judge('2026-10-06', $frozen)['reason'] === null);
    check('W10BF-3: the context says the clock it judges by: the run\'s, else the request\'s',
        $kept['clock'] === $frozen && $live['clock'] === ['today' => $CLOCK['today'], 'now' => $CLOCK['now']]);
    check('W10BF-3: the frozen clock lasts for the record and no longer',
        $kept['after'] === null && $live['after'] === null && $kept['settledAfter'] === false);

    // rvc2-1: THE FROZEN DAY INVENTED A FINDING. A value saved after
    // planning (2026-10-08, on 2026-10-08) and read by a later request of the
    // run, with a log that cannot show its day, was judged against the frozen
    // 2026-10-07 and stored as "Date in the future". Not known to be
    // unchanged since planning, it is not checked, and says why.
    $moved = $judge('2026-10-08', $frozen, false);
    $why = json_encode($moved['unknown']);
    check('rvc2-1: a date after the frozen day that today passes, on a record not known unchanged, is no finding',
        $moved['reason'] === null);
    check('rvc2-1: it is not checked, and the report says the day it was saved is not known',
        count($moved['unknown']) === 1 && strpos($why, 'the day this value was saved is not known') !== false
        && strpos($why, 'it was not checked against that day') !== false);
    check('rvc2-1: a date after the request\'s clock is still in the future, changed or not',
        $judge('2026-10-10', $frozen, false)['reason'] === $future);
    $early = $judge('2026-10-06', $frozen, false);
    check('rvc2-1: and a date by the frozen day is checked against it, as before, with nothing said',
        $early['reason'] === null && $early['unknown'] === []);
    // Durable and legacy agree: frozen on the request's own day, every value
    // gets the answer the request's clock gives, and none is "not checked".
    $sameDay = ['today' => $CLOCK['today'], 'now' => $CLOCK['now']];
    $agree = true;
    foreach (['2026-10-08', '2026-10-09', '2026-10-10'] as $val) {
        $d = $judge($val, $sameDay, false);
        $l = $judge($val, null, false);
        $ld = $DATA;
        $ld['2'][351]['nf_date'] = $val;
        $legacy = $stamps(mod($PF, $ld, $FULL, 'nurse'), [])->scanProject(149);
        $lr = null;
        foreach ($legacy['violations'] as $v) if ($v['field'] === 'nf_date') $lr = $v['reason'];
        $lu = array_filter($legacy['unconfigurable'], function ($u) { return in_array('nf_date', $u['fields'], true); });
        if ($d['reason'] !== $l['reason'] || $d['unknown'] !== [] || $l['unknown'] !== [] || $lu
            || ($lr === null) !== ($d['reason'] === null)) {
            $agree = false;
        }
    }
    check('rvc2-1: a run frozen on the day it is read judges as the request\'s clock does, changed or not', $agree);
    $noClock = mod(['record_id' => f('baseline_form'), 'plain' => f('visit_form', '@UVREQUIRED', 'date_ymd')], $DATA, $FULL, 'nurse')
        ->durableScanContext(149, ['valueCeiling' => 'locations', 'generation' => null]);
    check('W10BF-3: a project no live rule of which reads the clock has no clock to freeze',
        !empty($noClock['ok']) && array_key_exists('clock', $noClock) && $noClock['clock'] === null);

    fwrite(STDOUT, "window_module_php: $n checks, $fail failure(s)\n");
    exit($fail ? 1 : 0);
}
