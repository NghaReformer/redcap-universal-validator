<?php
/**
 * rights_confirm_php.php - @UVCONFIRM for every kind of person (P1 to P20 of
 * reports/tag-tests-2026-12-12/BRIEF.md).
 *
 * For each person: the page configuration the module prints, what the AJAX
 * endpoint answers when called by hand for a @UVCONFIRM field, what the save
 * audit writes, and whether the validation scan may be started.
 *
 *   php tests/rights_confirm_php.php                 run the checks
 *   php tests/rights_confirm_php.php --csv FILE      also write one row per check
 *   php tests/rights_confirm_php.php --page FILE     print the page configuration
 *       for a JSON spec {"dd":{field:{...}},"values":{...},"form":"t_main",
 *       "context":"form"|"survey","person":{...}}; the browser suite reads it
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        public $PREFIX = 'universal_validator';
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = 178;
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null; }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            $GLOBALS['__SQL'][] = $sql;
            if (!empty($GLOBALS['__DB_DOWN'])) throw new \RuntimeException('database gone');
            if (strpos($sql, 'FROM redcap_locking_data') !== false) return in_array(implode('|', $params), \REDCap::$locked, true) ? [[1]] : [];
            if (strpos($sql, 'SELECT data_table FROM redcap_projects') !== false) return [['redcap_data']];
            return [];
        }
        public function getUser() {
            $u = isset($GLOBALS['__TEST_USER']) ? $GLOBALS['__TEST_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return in_array($this->n, \REDCap::$administrators, true); }
        public function hasDesignRights() { return $this->isSuperUser() || in_array($this->n, \REDCap::$designers, true); }
        public function getRights($pid = null) {
            if (!empty($GLOBALS['__RIGHTS_THROW'])) throw new \RuntimeException('rights cannot be read');
            return isset(\REDCap::$rights[$this->n]) ? \REDCap::$rights[$this->n] : null;
        }
    }
}

namespace {
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $administrators = [];
        public static $designers = [];
        public static $locked = [];
        public static $saves = [];
        public static $reads = [];
        public static function getInstrumentEventMappings($pid = null) { return null; }
        public static function getData($p) {
            self::$reads[] = $p;
            $data = self::$data;
            if (isset($p['records'])) $data = array_intersect_key($data, array_fill_keys(array_map('strval', (array) $p['records']), true));
            if (empty($p['fields'])) return $data;
            $want = array_fill_keys(array_merge(['record_id', 'redcap_data_access_group'], array_map('strval', (array) $p['fields'])), true);
            foreach ($data as $rec => $node) foreach ($node as $ev => $row) {
                if ($ev === 'repeat_instances') {
                    foreach ($row as $e => $forms) foreach ($forms as $fm => $ins) foreach ($ins as $i => $v) $data[$rec][$ev][$e][$fm][$i] = array_intersect_key($v, $want);
                } elseif (is_array($row)) $data[$rec][$ev] = array_intersect_key($row, $want);
            }
            return $data;
        }
        public static function saveData(...$a) { self::$saves[] = $a; return ['errors' => [], 'warnings' => [], 'ids' => [], 'item_count' => 0]; }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getUserRights($user = null) {
            if (!empty($GLOBALS['__RIGHTS_THROW'])) throw new \RuntimeException('rights cannot be read');
            return self::$rights;
        }
        public static function getGroupNames($u = false, $g = null) { $n = [7 => 'north', 8 => 'south']; return $g === null ? $n : ($n[$g] ?? ''); }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getEventNames($u = false, $a = false, $id = null) { return false; }
    }
    class Project {
        public static $codes = '';
        public static $formsAll = [];
        public static $surveysAll = [];
        public static $status = 0;
        public static $eventInfoAll = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
        public static $eventsFormsAll = [351 => ['t_main', 't_other', 't_secret']];
        public static $isLongitudinal = false;
        public static $repeats = [];
        public static $dde = 0;
        public $forms; public $surveys; public $project; public $longitudinal; public $eventInfo; public $eventsForms;
        public function __construct($pid) {
            $this->project = ['missing_data_codes' => self::$codes, 'status' => self::$status, 'double_data_entry' => self::$dde,
                              'completed_time' => self::$status === 'completed' ? '2026-12-01 00:00:00' : null];
            $this->longitudinal = self::$isLongitudinal;
            $this->eventInfo = self::$eventInfoAll;
            $this->eventsForms = self::$eventsFormsAll;
            $this->forms = self::$formsAll;
            $this->surveys = self::$surveysAll;
        }
        public function getRepeatingFormsEvents() { return self::$repeats; }
        public function getUniqueEventNames() { $o = []; foreach (self::$eventInfoAll as $i => $r) $o[$i] = $r['unique_event_name']; return $o; }
        public function getUniqueGroupNames() { return [7 => 'north', 8 => 'south']; }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    use INSPIRE\UniversalValidator\ScanPageView;
    use INSPIRE\UniversalValidator\Scan\ScanAuthorization;
    use INSPIRE\UniversalValidator\UniversalValidator;

    const PID = 178;
    function f($form, $ann = '', $validation = '', $type = 'text', array $more = []) {
        return $more + ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'field_label' => '',
                'text_validation_type_or_show_slider_number' => $validation, 'select_choices_or_calculations' => '', 'identifier' => ''];
    }
    function mod($user, array $dict, array $data, array $rights, array $settings = []) {
        $GLOBALS['__TEST_USER'] = $user;
        $GLOBALS['__SQL'] = [];
        \REDCap::$dictionary = $dict;
        foreach (\REDCap::$dictionary as $k => $_) \REDCap::$dictionary[$k]['field_name'] = $k;
        \REDCap::$data = $data;
        \REDCap::$rights = $rights;
        \REDCap::$reads = [];
        \REDCap::$saves = [];
        $m = new UniversalValidator();
        $m->projectSettings = $settings;
        return $m;
    }
    function page($m, $rec, $form, $context = 'form', $evt = 351, $inst = 1, $group = null) {
        ob_start();
        if ($context === 'survey') $m->redcap_survey_page_top(PID, $rec, $form, $evt, $group, 'HASH', 5, $inst);
        else $m->redcap_data_entry_form_top(PID, $rec, $form, $evt, $group, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'cfg' => json_decode(isset($mm[1]) ? $mm[1] : 'null', true)];
    }

    // ---- --page: the configuration the module prints, for the browser suite -----------------
    $at = array_search('--page', $argv, true);
    if ($at !== false) {
        $spec = json_decode(file_get_contents($argv[$at + 1]), true);
        $dd = ['record_id' => f($spec['form'] ?? 't_main')];
        foreach ($spec['dd'] as $name => $x) {
            $dd[$name] = f($x['form'] ?? 't_main', $x['ann'] ?? '', $x['val'] ?? '', $x['type'] ?? 'text',
                ['field_label' => $x['label'] ?? $name, 'field_note' => $x['note'] ?? '', 'branching_logic' => $x['branching'] ?? '',
                 'select_choices_or_calculations' => $x['calc'] ?? '', 'section_header' => $x['section'] ?? '', 'identifier' => $x['identifier'] ?? '']);
        }
        \Project::$codes = $spec['codes'] ?? '';
        \REDCap::$administrators = ['admin'];
        $p = $spec['person'] ?? ['user' => 'admin', 'rights' => null];
        $m = mod(($spec['context'] ?? 'form') === 'survey' ? null : $p['user'], $dd,
            ['1' => [351 => ['record_id' => '1'] + ($spec['values'] ?? [])]], $p['rights'] ? [$p['user'] => $p['rights']] : [], $spec['settings'] ?? []);
        $cpu = function () { $u = getrusage(); return ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) * 1000 + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1000; };
        $c0 = $cpu();
        $t = microtime(true);
        $pg = page($m, '1', $spec['form'] ?? 't_main', $spec['context'] ?? 'form');
        $ms = (microtime(true) - $t) * 1000;
        $c1 = $cpu();
        echo json_encode(['cfg' => $pg['cfg'], 'cpu' => $c1 - $c0, 'queries' => count($GLOBALS['__SQL']), 'ms' => $ms, 'bytes' => strlen(json_encode($pg['cfg']))], JSON_UNESCAPED_UNICODE);
        exit(0);
    }

    // ---- the checks -------------------------------------------------------------------------
    $n = 0; $fail = 0; $csv = [];
    function check($case, $person, $surface, $expected, $actual) {
        global $n, $fail, $csv;
        $n++;
        $ok = $expected === $actual;
        $csv[] = [$case, $person, $surface, is_string($expected) ? $expected : json_encode($expected),
                  is_string($actual) ? $actual : json_encode($actual), $ok ? 'pass' : 'fail', 'tests/rights_confirm_php.php'];
        if (!$ok) { $fail++; fwrite(STDERR, "FAIL [$person] $surface: $case: expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n"); }
    }
    function rulesOn($cfg, $f) { return array_values(array_filter($cfg['rules'] ?? [], function ($r) use ($f) { return in_array($f, $r['fields'] ?? [], true); })); }
    function logged($m, $field, $msg = 'invalid-id-saved') {
        $o = [];
        foreach ($m->logCalls as $c) if ($c[0] === $msg && ($c[1]['field'] ?? '') === $field) $o[] = $c[1]['type'] . ':' . $c[1]['reason'];
        return $o;
    }

    // The tag on t_main; "when" of nid2 reads t_main, of sec2 a field of t_secret.
    $DD = [
        'record_id' => f('t_main'),
        'phone'     => f('t_main'),
        'phone2'    => f('t_main', '@UVCONFIRM=[phone]'),
        'has_id'    => f('t_main', '', '', 'yesno'),
        'nid'       => f('t_main'),
        'nid2'      => f('t_main', '@UVCONFIRM={"of":"[nid]","when":"[has_id]=\'1\'"}'),
        'sec'       => f('t_main'),
        'sec2'      => f('t_main', '@UVCONFIRM={"of":"[sec]","when":"[secret_yn]=\'1\'","message":"The two sample numbers differ."}'),
        'bad2'      => f('t_main', '@UVCONFIRM=[secret_txt]'),
        'bad_src'   => f('t_main'),
        'other'     => f('t_other'),
        'secret_yn' => f('t_secret', '', '', 'yesno'),
        'secret_txt' => f('t_secret'),
        't_main_complete' => f('t_main', '', '', 'dropdown'),
    ];
    $V1 = '677555123'; $V2 = '677555132'; $SECRET = 'TOPSECRET9';
    $row = function (array $over = [], $g = '') use ($V1, $V2, $SECRET) {
        return [351 => array_merge(['record_id' => 'x', 'phone' => $V1, 'phone2' => $V2, 'has_id' => '1', 'nid' => 'N-1', 'nid2' => '', 'sec' => 'S-1', 'sec2' => 'S-2',
            'other' => 'o', 'secret_yn' => '1', 'secret_txt' => $SECRET, 't_main_complete' => '2', 'redcap_data_access_group' => $g], $over)];
    };
    $DATA = ['N1' => $row([], 'north'), 'S1' => $row([], 'south'), 'U1' => $row([], ''), '1--1' => $row(), '1--2' => $row(['phone2' => $V1]), '1' => $row(),
             'Reć "O\'Neil" <b>' => $row()];
    $P = function ($level = '130', $group = null, array $more = [], array $forms = []) {
        return $more + ['forms' => $forms + ['t_main' => $level, 't_other' => $level, 't_secret' => $level], 'group_id' => $group, 'expiration' => '',
            'data_export_tool' => '1', 'design' => '0', 'record_create' => '1', 'record_rename' => '1', 'record_delete' => '1', 'lock_record' => '0'];
    };
    $role = ['role_id' => 5, 'role_name' => 'Data entry', 'unique_role_name' => 'U-527D39JXAC'];
    \REDCap::$administrators = ['admin'];
    \REDCap::$designers = ['designer', 'designer_n'];

    // person => [number, username, rights row or null, record, extra]
    $PEOPLE = [
        'administrator'                                => ['P1', 'admin', null, 'U1'],
        'administrator, viewing as a clerk with an account' => ['P2', 'clerk', $P(), 'U1'],
        'designer, no group'                           => ['P3', 'designer', $P('130', null, ['design' => '1']), 'U1'],
        'designer in a group'                          => ['P4', 'designer', $P('130', 7, ['design' => '1']), 'N1'],
        'clerk, no group'                              => ['P5', 'clerk', $P(), 'U1'],
        'clerk in a group'                             => ['P6', 'clerk', $P('130', 7), 'N1'],
        'role, no group'                               => ['P7', 'clerk', $P('130', null, $role), 'U1'],
        'role in a group'                              => ['P8', 'clerk', $P('130', 7, $role), 'N1'],
        'role rights that differ from the direct rights' => ['P8', 'clerk', $P('130', 7, $role, ['t_secret' => '128']), 'N1'],
        'two groups, switched to the other, own record' => ['P9', 'clerk', $P('130', 8), 'S1'],
        'two groups, page of the first group still open' => ['P9', 'clerk', $P('130', 8), 'N1'],
        'group member, record in another group'        => ['P10', 'clerk', $P('130', 7), 'S1'],
        'group member, record in no group'             => ['P10', 'clerk', $P('130', 7), 'U1'],
    ];
    foreach (['0' => 'no access', '1' => 'view and edit', '2' => 'read only', '3' => 'edit survey responses', '128' => 'no access', '129' => 'read only',
              '130' => 'view and edit', '138' => 'edit survey responses', '146' => 'delete', '154' => 'edit responses and delete', '136' => '128+8',
              '144' => '128+16', '152' => '128+8+16', '131' => 'unknown code', '7' => 'unknown code'] as $lv => $what) {
        $PEOPLE["level $lv ($what) on the tag's form"] = ['P11/P12', 'clerk', $P('130', null, [], ['t_main' => (string) $lv]), 'U1'];
        $PEOPLE["level $lv ($what) on the form \"when\" reads"] = ['P11/P12', 'clerk', $P('130', null, [], ['t_secret' => (string) $lv]), 'U1'];
        $PEOPLE["level $lv as a number, both forms"] = ['P12', 'clerk', $P((int) $lv), 'U1'];
    }
    $PEOPLE += [
        'old and new codes mixed'                      => ['P12', 'clerk', $P('1', null, [], ['t_secret' => '130']), 'U1'],
        'the tag\'s form missing from the rights'      => ['P12', 'clerk', ['forms' => ['t_other' => '130', 't_secret' => '130']] + $P(), 'U1'],
        'an empty list of form rights'                 => ['P12', 'clerk', ['forms' => []] + $P(), 'U1'],
        'rights keyed by project'                      => ['P12', 'clerk', [PID => $P()], 'U1'],
        'no export rights'                             => ['P13', 'clerk', ['data_export_tool' => '0'] + $P(), 'U1'],
        'de-identified export'                         => ['P13', 'clerk', ['data_export_tool' => '2'] + $P(), 'U1'],
        'identifiers removed'                          => ['P13', 'clerk', ['data_export_tool' => '3'] + $P(), 'U1'],
        'designer, de-identified export'               => ['P13', 'designer', ['data_export_tool' => '2', 'design' => '1'] + $P(), 'U1'],
        'designer, export rights per instrument, none on the tag\'s form' => ['P13', 'designer', ['data_export_tool' => null, 'forms_export' => ['t_main' => '0', 't_other' => '1', 't_secret' => '1'], 'design' => '1'] + $P(), 'U1'],
        'no create, no rename, no delete'              => ['P14', 'clerk', ['record_create' => '0', 'record_rename' => '0', 'record_delete' => '0'] + $P(), 'U1'],
        'may lock'                                     => ['P14', 'clerk', ['lock_record' => '2'] + $P(), 'U1'],
        'form locked'                                  => ['P14', 'clerk', $P(), 'U1', ['locked' => true]],
        'expired yesterday'                            => ['P15', 'clerk', ['expiration' => '2026-12-11'] + $P(), 'U1'],
        'removed while the page is open'               => ['P15', 'clerk', null, 'U1'],
        'rights that cannot be read'                   => ['P15', 'clerk', $P(), 'U1', ['throw' => true]],
        'username in capitals'                         => ['P20', 'CLERK.A', $P(), 'U1'],
        'username with a dot'                          => ['P20', 'mary.jones', $P(), 'U1'],
        'username that is an e-mail'                   => ['P20', 'mary@example.org', $P(), 'U1'],
        'username with accents'                        => ['P20', 'élodie', $P(), 'U1'],
        'username of digits only'                      => ['P20', '40213', $P(), 'U1'],
    ];
    foreach ([0 => 'development', 1 => 'production', 2 => 'analysis/cleanup', 'completed' => 'completed'] as $st => $what) {
        $PEOPLE["project in $what"] = ['P19', 'clerk', $P(), 'U1', ['status' => $st]];
    }
    $PEOPLE['double data entry person 1'] = ['P18', 'clerk', ['double_data' => '1'] + $P(), '1--1', ['dde' => 1]];
    $PEOPLE['double data entry person 2'] = ['P18', 'clerk', ['double_data' => '2'] + $P(), '1--2', ['dde' => 1]];
    $PEOPLE['double data entry, the merged record'] = ['P18', 'clerk', ['double_data' => '0'] + $P(), '1', ['dde' => 1]];
    $PEOPLE['record name with quotes, accents and tags'] = ['P10', 'clerk', $P(), 'Reć "O\'Neil" <b>'];

    foreach ($PEOPLE as $who => $x) {
        list($no, $user, $rights, $rec) = $x;
        $o = isset($x[4]) ? $x[4] : [];
        $GLOBALS['__RIGHTS_THROW'] = !empty($o['throw']);
        \Project::$status = $o['status'] ?? 0;
        \Project::$dde = $o['dde'] ?? 0;
        \REDCap::$locked = !empty($o['locked']) ? [PID . "|$rec|351|t_main|1"] : [];
        $rr = $rights === null ? [] : [$user => $rights];
        // the framework answers an administrator with design rights and no form or export level
        if ($user === 'admin') $rr = ['admin' => ['design' => true]];
        $g = is_array($rights) && isset($rights['group_id']) ? $rights['group_id'] : null;
        $tag = "$no $who";

        // ---- page: the pair is compared and held for everybody who gets the form
        $pg = page(mod($user, $DD, $DATA, $rr), $rec, 't_main', 'form', 351, 1, $g);
        $live = ($user !== 'admin' && ($rights === null || !empty($o['throw']))) ? 'no rule' : 'confirm hard live';
        $json = json_encode($pg['cfg'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r = rulesOn($pg['cfg'], 'phone2');
        check('the pair is judged and holds the save' . ($live === 'no rule' ? ': no rule at all, as the rights are unknown' : ''), $tag, 'page', $live,
            $r ? $r[0]['type'] . ' ' . ($r[0]['blockSave'] ?? '-') . ' ' . (!empty($r[0]['deferred']) ? 'deferred' : 'live') . (isset($r[0]['configError']) ? ' ' . $r[0]['configError'] : '') : 'no rule');
        $r = rulesOn($pg['cfg'], 'nid2');
        check('a "when" on the same form: judged and holds the save' . ($live === 'no rule' ? ': no rule at all, as the rights are unknown' : ''), $tag, 'page', $live,
            $r ? $r[0]['type'] . ' ' . ($r[0]['blockSave'] ?? '-') . ' ' . (!empty($r[0]['deferred']) || !empty($r[0]['snapshotFields']) ? 'deferred' : 'live') : 'no rule');
        // a "when" on a form the person may not read: never its value, and the page must say the pair is not judged
        $forms = $rights === null ? null : (isset($rights['forms']) ? $rights['forms'] : (isset($rights[PID]['forms']) ? $rights[PID]['forms'] : []));
        // an account past its expiry date reads no other form (REDCap shows it no page at all)
        $expired = is_array($rights) && !empty($rights['expiration']) && $rights['expiration'] < date('Y-m-d');
        $may = $user === 'admin' || ($forms !== null && empty($o['throw']) && !$expired && ScanPageView::formLevelReads($forms['t_secret'] ?? null));
        $r = rulesOn($pg['cfg'], 'sec2');
        // The guide ("The when condition language"): a comparison of another form's field with a literal is settled
        // on the server and sent as true or false to everybody, and the rule turns advisory for everybody.
        // Since 2.7.4 a person whose rights cannot be read, or who was removed, gets no rule of the module; since
        // 2.8.0 a page tells a person nothing about a form they may not open, not even whether a condition on it holds.
        $noRights = $user !== 'admin' && ($rights === null || !empty($o['throw']));
        $whenSaid = function ($r) {
            return $r ? json_encode($r[0]['whenAst'] ?? null) . (!empty($r[0]['snapshotFields']) ? ' snapshot' : '') . (!empty($r[0]['deferred']) ? ' deferred' : '') : 'no rule';
        };
        check('a "when" on another form: ' . ($may ? 'settled on the server, sent as true or false' : 'not judged on the page of a person with no rights to that form'), $tag, 'page',
            $noRights ? 'no rule' : ($may ? '["const",true] snapshot' : '["const",true] deferred'), $whenSaid($r));
        if (!$may && !$noRights) {
            $other = $DATA;
            foreach ($other as $k => $node) $other[$k][351]['secret_yn'] = '0';
            $pf = page(mod($user, $DD, $other, $rr), $rec, 't_main', 'form', 351, 1, $g);
            check('... and the page is the same when that condition is false, so it does not tell the answer', $tag, 'page',
                $whenSaid($r), $whenSaid(rulesOn($pf['cfg'], 'sec2')));
        }
        check('no saved entry and no value of the other form is in the page\'s configuration', $tag, 'page', false,
            strpos($json, $V1) !== false || strpos($json, $V2) !== false || strpos($json, $SECRET) !== false || strpos($json, 'S-1') !== false);

        // ---- ajax: the tag asks the server nothing; a hand-made question learns nothing
        foreach (['unique-check', 'exists-check'] as $act) foreach (['phone2' => $V2, 'phone' => $V1] as $fl => $v) {
            $a = mod($user, $DD, $DATA, $rr)->redcap_module_ajax($act, ['field' => $fl, 'values' => [$fl => $v]], PID, $rec, 't_main', 351, 1, null, null, null, '', '', $user, $g);
            $j = json_encode($a);
            check("$act asked by hand for \"$fl\" tells nothing", $tag, 'ajax', 'nothing',
                (isset($a['used']) || (isset($a['state']) && $a['state'] !== 'unknown') || isset($a['record']) || strpos($j, $V1) !== false) ? $j : 'nothing');
        }

        // ---- save: the audit finds the pair whoever saves, and writes no entry in clear
        $m = mod($user, $DD, $DATA, $rr);
        $m->redcap_save_record(PID, $rec, 't_main', 351, $g, null, null, 1);
        $want = $rec === '1--2' ? [] : ['confirm:differs'];
        check('the save audit finds the difference', $tag, 'audit', $want, logged($m, 'phone2'));
        check('... and the first with no second', $tag, 'audit', ['confirm:missing'], logged($m, 'nid2'));
        check('... and the pair whose "when" is on another form', $tag, 'audit', ['confirm:differs'], logged($m, 'sec2'));
        $lj = json_encode($m->logCalls, JSON_UNESCAPED_UNICODE);
        check('... no entry holds a typed value', $tag, 'audit', false, strpos($lj, $V1) !== false || strpos($lj, $V2) !== false || strpos($lj, $SECRET) !== false);
        check('... and the module wrote nothing into the record', $tag, 'save', 0, count(\REDCap::$saves));

        // ---- scan: who may start one over these rules
        $m = mod($user, $DD, $DATA, $rr);
        $sc = ScanPageView::scanScope($m, PID);
        $ok = $sc['ok'] ? ScanAuthorization::mayStart($sc['rights'], ['t_main', 't_secret'])['ok'] : false;
        $exp = $rights['data_export_tool'] ?? null;
        $isD = $user === 'admin' || (in_array($user, ['designer'], true) && $exp === '1');
        check('the validation scan may be started', $tag, 'scan', $isD, $ok);
    }
    $GLOBALS['__RIGHTS_THROW'] = false;
    \Project::$status = 0; \Project::$dde = 0; \REDCap::$locked = [];

    // ---- P16: a survey respondent ---------------------------------------------------------------
    foreach (['respondent' => null, 'respondent in a browser where an administrator is signed in' => 'admin'] as $who => $u) {
        $tag = 'P16 ' . $who;
        $pg = page(mod($u, $DD, $DATA, []), 'U1', 't_main', 'survey');
        $json = json_encode($pg['cfg'], JSON_UNESCAPED_UNICODE);
        $r = rulesOn($pg['cfg'], 'phone2');
        check('the pair is judged and holds the save', $tag, 'survey', 'confirm hard live', $r ? $r[0]['type'] . ' ' . $r[0]['blockSave'] . ' ' . (!empty($r[0]['deferred']) ? 'deferred' : 'live') : 'no rule');
        check('no saved entry is in the page\'s configuration', $tag, 'survey', false, strpos($json, $V1) !== false || strpos($json, $SECRET) !== false);
        check('the page names no field of another form to the respondent', $tag, 'survey', false, strpos($json, 'secret_txt') !== false || strpos($json, 'secret_yn') !== false);
        $r = rulesOn($pg['cfg'], 'sec2');
        check('a "when" on another form: sent as true or false, its text replaced', $tag, 'survey', '["const",true] (condition)', $r ? json_encode($r[0]['whenAst'] ?? null) . ' ' . ($r[0]['when'] ?? '') : 'no rule');
        // the audit waits for a finished response
        foreach (['0' => [], '2' => ['confirm:differs']] as $complete => $want) {
            $d = $DATA; $d['U1'][351]['t_main_complete'] = (string) $complete;
            $m = mod($u, $DD, $d, []);
            $m->redcap_save_record(PID, 'U1', 't_main', 351, null, 'HASH', 5, 1);
            check('a response saved with status ' . $complete . ' is ' . ($want ? 'audited' : 'left until it is finished'), $tag, 'audit', $want, logged($m, 'phone2'));
        }
    }

    // ---- P17: paths with no page -----------------------------------------------------------------
    // an API import where REDCap runs the save hook with no user and no form
    foreach (['t_main', null, ''] as $form) {
        $m = mod(null, $DD, $DATA, []);
        $m->redcap_save_record(PID, 'U1', $form, 351, null, null, null, 1);
        check('a save hook with no user, form ' . json_encode($form) . ', finds the difference', 'P17 API import', 'import', ['confirm:differs'], logged($m, 'phone2'));
    }
    // what a save can show of a pair that was confirmed, and of one whose second box was taken off the page
    $d = $DATA; $d['U1'][351]['phone2'] = $V1;
    $m = mod('clerk', $DD, $d, ['clerk' => $P()]);
    $m->redcap_save_record(PID, 'U1', 't_main', 351, null, null, null, 1);
    check('a pair that matches leaves no entry: the log cannot show it was typed twice', 'P5 clerk', 'audit', [], logged($m, 'phone2'));
    $d['U1'][351]['phone2'] = '';
    $m = mod('clerk', $DD, $d, ['clerk' => $P()]);
    $m->redcap_save_record(PID, 'U1', 't_main', 351, null, null, null, 1);
    check('a second box removed in the browser (no value sent): "missing" is logged', 'P5 clerk', 'audit', ['confirm:missing'], logged($m, 'phone2'));
    // the scan finds the import
    $m = mod('designer', $DD, $DATA, ['designer' => $P('130', null, ['design' => '1'])]);
    $res = $m->scanProject(PID);
    $got = [];
    foreach ($res['violations'] as $v) if ($v['field'] === 'phone2') $got[(string) $v['record']] = $v['reason'];
    ksort($got);
    check('the scan lists every differing pair', 'P17 scan by a designer', 'scan', ['1', '1--1', 'N1', 'Reć "O\'Neil" <b>', 'S1', 'U1'], array_map('strval', array_keys($got)));
    $m = mod('designer', $DD, $DATA, ['designer' => $P('130', 7, ['design' => '1'])]);
    $res = $m->scanProject(PID, '7');
    $got = [];
    foreach ($res['violations'] as $v) $got[(string) $v['record']] = true;
    check('the scan of a designer in a group lists that group\'s records only', 'P4 designer in a group', 'scan', ['N1'], array_map('strval', array_keys($got)));
    // what the scan says of a pair: the second entry is the field reported; the first entry's value is not repeated
    $d = $DATA; $d['U1'][351]['phone'] = 'FIRST-ENTRY-VALUE';
    $m = mod('designer', $DD, $d, ['designer' => $P('130', null, ['design' => '1'])]);
    $res = $m->scanProject(PID);
    $one = array_values(array_filter($res['violations'], function ($v) { return $v['field'] === 'phone2' && (string) $v['record'] === 'U1'; }));
    check('the scan row of a differing pair does not repeat the first entry', 'P17 scan by a designer', 'scan', false, strpos(json_encode($one), 'FIRST-ENTRY-VALUE') !== false);

    // a "when" that reads a repeating form cannot be read from t_main: said once, and only when the pair's own form is saved
    \Project::$repeats = [351 => ['t_secret' => '']];
    foreach (['t_main' => 1, 't_other' => 0] as $form => $want) {
        $m = mod('clerk', $DD, $DATA, ['clerk' => $P()]);
        $m->redcap_save_record(PID, 'U1', $form, 351, null, null, null, 1);
        $said = count(array_filter($m->logCalls, function ($c) { return $c[0] === 'uvalidate-unconfigurable' && strpos(json_encode($c[1]), 'sec2') !== false; }));
        check("a \"when\" that cannot be read (repeating form), $form saved: times \"not checked\" is logged", 'P5 clerk', 'audit', $want, $said);
    }
    \Project::$repeats = [];

    // repeating form, later instance; classic and longitudinal
    \Project::$repeats = [351 => ['t_main' => '']];
    $RD = ['R1' => [351 => ['record_id' => 'R1'], 'repeat_instances' => [351 => ['t_main' => [1 => ['record_id' => 'R1', 'phone' => '1', 'phone2' => '1'],
        7 => ['record_id' => 'R1', 'phone' => '1', 'phone2' => '2']]]]]];
    foreach ([1 => [], 7 => ['confirm:differs']] as $inst => $want) {
        $m = mod('clerk', $DD, $RD, ['clerk' => $P('130', 7)]);
        $m->redcap_save_record(PID, 'R1', 't_main', 351, 7, null, null, $inst);
        check("repeating form, instance $inst", 'P6 clerk in a group', 'audit', $want, logged($m, 'phone2'));
    }
    \Project::$repeats = [];

    $at = array_search('--csv', $argv, true);
    if ($at !== false) {
        $h = fopen($argv[$at + 1], 'w');
        foreach ($csv as $c) fputcsv($h, $c, ',', '"', '');
        fclose($h);
    }
    echo "rights_confirm_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
