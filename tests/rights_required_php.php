<?php
/**
 * rights_required_php.php - @UVREQUIRED for every kind of person (tag test 2026-12-12).
 *
 * The page configuration, the save audit and the scan, for persons P1 to P20
 * of the brief, in both codings of REDCap's form rights. A check states what
 * the documents promise; one that does not hold is a finding.
 *
 * Run:  php tests/rights_required_php.php [--matrix=<file.csv>]
 */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    class AbstractExternalModule {
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public $queries = [];
        public function getSubSettings($k, $pid = null) { return isset($this->projectSettings['__sub'][$k]) ? $this->projectSettings['__sub'][$k] : []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null; }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) {
            $this->queries[] = $sql;
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) return [[1]];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            return [];
        }
        public function getUser() {
            if (!empty($GLOBALS['__USER_THROWS'])) throw new \Exception('A user was not found');
            $u = isset($GLOBALS['__TEST_USER']) ? $GLOBALS['__TEST_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return in_array($this->n, \REDCap::$administrators, true); }
        public function hasDesignRights() {
            $r = $this->row();
            return $this->isSuperUser() || (is_array($r) && !empty($r['design']));
        }
        private function row() { return isset(\REDCap::$rights[$this->n]) ? \REDCap::$rights[$this->n] : null; }
        public function getRights($pid = null) {
            if (!empty($GLOBALS['__RIGHTS_THROW'])) throw new \Exception('rights could not be read');
            // The shape REDCap 17.0.6 gives (seen live 2026-12-13): the levels are text, "[visit,130][secret,128]",
            // and a username with a capital gives null. UV_RIGHTS=lists runs the older shape.
            if (getenv('UV_RIGHTS') === 'lists') return $this->row();
            $r = $this->n === strtolower($this->n) ? $this->row() : null;
            if (isset($r['data_export_instruments'])) { $r['forms_export'] = $r['data_export_instruments']; unset($r['data_export_instruments']); }
            return \raw_rights($r);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    class REDCap {
        public static $data = [];
        public static $dictionary = [];
        public static $rights = [];
        public static $administrators = [];
        public static $confine = null;       // only records of this group are exported
        public static $getDataThrows = false;
        public static $calls = 0;
        public static $repeats = [];
        public static function getData($p) {
            self::$calls++;
            if (self::$getDataThrows) throw new \RuntimeException('read failed');
            $out = [];
            foreach (self::$data as $rec => $node) {
                if (!empty($p['records']) && !in_array((string) $rec, array_map('strval', (array) $p['records']), true)) continue;
                if (self::$confine !== null && ($node[351]['redcap_data_access_group'] ?? '') !== self::$confine) continue;
                $out[$rec] = $node;
            }
            return $out;
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getEventNames($unique = false, $assoc = false, $id = null) { return [351 => 'enrolment_arm_1']; }
        public static function getUserRights($u = null) {
            if (!empty($GLOBALS['__RIGHTS_THROW'])) throw new \Exception('rights could not be read');
            $o = [];
            foreach (self::$rights as $k => $v) $o[strtolower((string) $k)] = $v;
            return $o;
        }
        public static function getGroupNames($unique = false, $g = null) { return [7 => 'north', 8 => 'south'][$g] ?? ''; }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getRepeatingFormsEvents($pid = null) { return self::$repeats; }
    }
    class Project {
        public static $bySection = 0;
        public static $status = 1;
        public $project;
        public $longitudinal = false;
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) {
            $this->project = ['missing_data_codes' => "UNK, Unknown\n-99, Refused", 'status' => self::$status];
            $this->forms = ['enrol' => ['survey_id' => 7], 'visit' => ['survey_id' => 8], 'secret' => []];
            $this->surveys = [7 => ['form_name' => 'enrol', 'question_by_section' => 0], 8 => ['form_name' => 'visit', 'question_by_section' => self::$bySection]];
        }
        public function getRepeatingFormsEvents() { return REDCap::$repeats; }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    use INSPIRE\UniversalValidator\UniversalValidator;
    use INSPIRE\UniversalValidator\Logic;

    $n = 0; $fail = 0; $rows = [];
    function shown($v) {
        $t = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_SLASHES);
        return strlen($t) > 300 ? substr($t, 0, 297) . '...' : $t;
    }
    /** One check, and one row of matrix.csv. */
    function is($case, $person, $surface, $want, $got, $evidence = '') {
        global $n, $fail, $rows;
        $n++;
        $ok = $want === $got;
        if (!$ok) { $fail++; fwrite(STDERR, "FAIL: $case [$person/$surface]\n   want " . shown($want) . "\n   got  " . shown($got) . "\n"); }
        $rows[] = [$case, $person, $surface, shown($want), shown($got), $ok ? 'pass' : 'fail', $evidence !== '' ? $evidence : 'tests/rights_required_php.php'];
        return $ok;
    }
    function f($form, $ann = '', $branching = '', $type = 'text', $choices = '', $validation = '') {
        return ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'branching_logic' => $branching, 'section_header' => '',
                'text_validation_type_or_show_slider_number' => $validation, 'identifier' => '', 'select_choices_or_calculations' => $choices, 'field_label' => ''];
    }
    $H = '"blockSave":"hard"';
    $DICT = [
        'record_id' => f('enrol'),
        'consent'   => f('enrol', '', '', 'yesno'),
        'sec_hiv'   => f('secret', '', '', 'radio', '1, Positive | 2, Negative'),
        'sec_note'  => f('secret'),
        'v_local'   => f('visit', '', '', 'radio', '1, Positive | 2, Negative'),
        'q_plain'   => f('visit', '@UVREQUIRED={' . $H . '}'),
        'q_sec'     => f('visit', '@UVREQUIRED={"when":"[sec_hiv]=\'1\'",' . $H . '}'),
        'q_secmsg'  => f('visit', '@UVREQUIRED={"when":"[sec_hiv]=\'1\'","message":"Needed here",' . $H . '}'),
        'q_mix'     => f('visit', '@UVREQUIRED={"when":"[v_local]=[sec_hiv]",' . $H . '}'),
        'q_and'     => f('visit', '@UVREQUIRED={"when":"[v_local]=\'1\' and [sec_hiv]=\'1\'",' . $H . '}'),
        'q_two'     => f('visit', '@UVREQUIRED={"when":"[sec_hiv]=\'1\'","message":"A",' . $H . '} @UVREQUIRED={"message":"B",' . $H . '}'),
    ];
    $DATA = [
        '1' => [351 => ['record_id' => '1', 'consent' => '1', 'sec_hiv' => '1', 'sec_note' => 'ZEBRA-NOTE', 'v_local' => '1', 'visit_complete' => '2',
                        'redcap_data_access_group' => 'north']],
        '2' => [351 => ['record_id' => '2', 'consent' => '1', 'sec_hiv' => '2', 'sec_note' => 'ZEBRA-NOTE', 'v_local' => '1', 'visit_complete' => '2',
                        'redcap_data_access_group' => 'south']],
        '3' => [351 => ['record_id' => '3', 'consent' => '1', 'sec_hiv' => '1', 'v_local' => '1', 'visit_complete' => '2', 'redcap_data_access_group' => '']],
    ];
    function mod($user, $rights, ?array $data = null, ?array $dict = null) {
        global $DATA, $DICT;
        $GLOBALS['__TEST_USER'] = $user;
        $GLOBALS['__USER_THROWS'] = $GLOBALS['__RIGHTS_THROW'] = false;
        $m = new UniversalValidator();
        $m->projectSettings = ['log-values' => 'raw'];
        $m->projectIdReturn = 171;
        \REDCap::$dictionary = $dict ?? $DICT;
        \REDCap::$data = $data ?? $DATA;
        \REDCap::$rights = $user !== null && $rights !== null ? [$user => $rights] : [];
        \REDCap::$administrators = ['admin'];
        \REDCap::$confine = null;
        \REDCap::$getDataThrows = false;
        \REDCap::$calls = 0;
        \REDCap::$repeats = [];
        unset($_GET['__page__']);
        return $m;
    }
    function page($m, $record = '1', $form = 'visit', $survey = false) {
        ob_start();
        if ($survey) $m->redcap_survey_page_top(171, $record, $form, 351, null, 'h', null, 1);
        else $m->redcap_data_entry_form_top(171, $record, $form, 351, null, 1);
        $html = ob_get_clean();
        if (!preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm)) return ['raw' => $html, 'cfg' => null];
        return ['raw' => $html, 'cfg' => json_decode($mm[1], true)];
    }
    function ruleOf($cfg, $field) {
        foreach (($cfg['rules'] ?? []) as $r) if (in_array($field, $r['fields'] ?? [], true)) return $r;
        return null;
    }
    /** What the page does with a blank field: required or not, or deferred, and how it can hold the save. */
    function pageSays($p, $field, array $live = []) {
        $r = ruleOf($p['cfg'], $field);
        if ($r === null) return 'no rule';
        if (!empty($r['configError'])) return 'config error';
        $one = function ($b) use ($live, $r) {
            if (!empty($b['deferred']) || (!empty($r['deferred']) && empty($r['deferredOnSave']))) return ['deferred', 'off'];
            $snap = !empty($b['snapshotFields']) || !empty($r['snapshotFields']);
            $on = !isset($b['whenAst']) ? true : Logic::evaluate($b['whenAst'], $live, Logic::BLANK_INERT, false);
            return [$on ? 'required' : 'not required', $snap ? 'off' : ($b['blockSave'] ?? 'off')];
        };
        if (empty($r['branches'])) return implode('/', $one($r));
        $else = null;
        $act = [];
        foreach ($r['branches'] as $b) {
            $x = $one($b);
            $x[] = $b['message'] ?? '';
            if (($b['when'] ?? '') === '') $else = $x;
            elseif ($x[0] !== 'not required') $act[] = $x;
        }
        return implode('/', $act ? $act[0] : $else);
    }
    function logged($m, $type) {
        $o = [];
        foreach ($m->logCalls as $c) if ($c[0] === $type) $o[] = $c[1];
        return $o;
    }
    function blanks($m) {
        $o = [];
        foreach (logged($m, 'invalid-id-saved') as $e) if (($e['type'] ?? '') === 'required') $o[] = $e['field'];
        sort($o);
        return $o;
    }
    function save($m, $record = '1', $form = 'visit', $survey = false, $group = null) {
        $m->redcap_save_record(171, $record, $form, 351, $group, $survey ? 'hash' : null, $survey ? 9 : null, 1);
        return $m;
    }

    // ---- the people --------------------------------------------------------------------------
    $mk = function (array $forms, array $more = []) {
        return $more + ['forms' => $forms, 'design' => 0, 'group_id' => null, 'expiration' => '', 'data_export_tool' => '1', 'lock_record' => '0'];
    };
    $OLD = ['enrol' => '1', 'visit' => '1', 'secret' => '1'];
    $NEW = ['enrol' => '130', 'visit' => '130', 'secret' => '130'];
    $role = ['role_id' => 5, 'role_name' => 'Nurse', 'unique_role_name' => 'U-527D39JXAC'];
    $exp = function ($l) { return ['data_export_tool' => $l, 'data_export_instruments' => ['secret' => $l, 'visit' => $l, 'enrol' => $l]]; };
    // [username, rights, reads the form "secret"]
    $PEOPLE = [
        'P1 administrator'                         => ['admin', null, true],
        'P2 administrator viewing as a clerk'      => ['clerk', $mk(['secret' => '128'] + $NEW), false],
        'P3 designer, no group'                    => ['dora', $mk($NEW, ['design' => 1]), true],
        'P3 designer, no group, old levels'        => ['dora', $mk($OLD, ['design' => 1]), true],
        'P4 designer in a group'                   => ['dora', $mk($NEW, ['design' => 1, 'group_id' => 7]), true],
        'P5 no design rights'                      => ['clerk', $mk($NEW), true],
        'P6 no design rights, in a group'          => ['clerk', $mk($NEW, ['group_id' => 7]), true],
        'P7 role'                                  => ['clerk', $mk($NEW, $role), true],
        'P8 role, in a group'                      => ['clerk', $mk($NEW, $role + ['group_id' => 7]), true],
        'P8 role that takes "secret" away'         => ['clerk', $mk(['secret' => '128'] + $NEW, $role), false],
        'P9 switched to the other group'           => ['clerk', $mk($NEW, ['group_id' => 8]), true],
        'P11a no access to the tagged form'        => ['clerk', $mk(['visit' => '128'] + $NEW), true],
        'P11a read only on the tagged form'        => ['clerk', $mk(['visit' => '129'] + $NEW), true],
        'P11b no access to the form in when'       => ['clerk', $mk(['secret' => '128'] + $NEW), false],
        'P11b no access, old level'                => ['clerk', $mk(['secret' => '0'] + $OLD), false],
        'P11b read only on the form in when'       => ['clerk', $mk(['secret' => '129'] + $NEW), true],
        'P11b read only, old level'                => ['clerk', $mk(['secret' => '2'] + $OLD), true],
        'P11b edit survey responses, old level'    => ['clerk', $mk(['secret' => '3'] + $OLD), true],
        'P12 130+8 (138)'                          => ['clerk', $mk(['secret' => '138'] + $NEW), true],
        'P12 130+16 (146)'                         => ['clerk', $mk(['secret' => '146'] + $NEW), true],
        'P12 130+24 (154)'                         => ['clerk', $mk(['secret' => '154'] + $NEW), true],
        'P12 128+8 (136)'                          => ['clerk', $mk(['secret' => '136'] + $NEW), false],
        'P12 integer 130'                          => ['clerk', $mk(['secret' => 130, 'visit' => 130, 'enrol' => 130]), true],
        'P12 integer 128'                          => ['clerk', $mk(['secret' => 128] + $NEW), false],
        'P12 both codings mixed'                   => ['clerk', $mk(['secret' => '1'] + $NEW), true],
        'P12 unknown code 4'                       => ['clerk', $mk(['secret' => '4'] + $NEW), false],
        'P12 missing form key'                     => ['clerk', $mk(['visit' => '130', 'enrol' => '130']), false],
        'P12 empty form list'                      => ['clerk', $mk([]), false],
        'P13 no export rights'                     => ['clerk', $mk($NEW, $exp('0')), true],
        'P13 de-identified'                        => ['clerk', $mk($NEW, $exp('2')), true],
        'P13 identifiers removed'                  => ['clerk', $mk($NEW, $exp('3')), true],
        'P14 no create, rename or delete'          => ['clerk', $mk($NEW, ['record_create' => '0', 'record_rename' => '0', 'record_delete' => '0']), true],
        'P14 may lock and e-sign'                  => ['clerk', $mk($NEW, ['lock_record' => '2']), true],
        'P15 no rights row (removed)'              => ['clerk', null, false],
        'P20 capitals'                             => ['Clerk.ONE', $mk($NEW), true],
        'P20 e-mail form'                          => ['anna.b@example.org', $mk($NEW), true],
        'P20 accents'                              => ["ng\u{00F6}ran_\u{00E9}", $mk($NEW), true],
        'P20 all digits'                           => ['100234', $mk($NEW), true],
    ];
    $READS = ['q_plain' => 'required/hard', 'q_sec' => 'required/off', 'q_secmsg' => 'required/off', 'q_mix' => 'required/off', 'q_and' => 'required/off', 'q_two' => 'required/off/A'];
    // Without rights: a rule that reads the form is left to the check after the save, also where the
    // field is compared with a fixed value (ASSERT-2; guide, "Fields on other instruments").
    $BARRED = array_merge($READS, array_fill_keys(['q_sec', 'q_secmsg', 'q_mix', 'q_and'], 'deferred/off'), ['q_two' => 'deferred/off/A']);
    // A person in another group than the record, or whose rights cannot be read in a project with
    // groups, gets a page with no rule of the module (2.7.4): REDCap may be refusing that page.
    $NONE = array_fill_keys(array_keys($READS), 'no rule');
    $AUDIT = ['q_and', 'q_mix', 'q_plain', 'q_sec', 'q_secmsg', 'q_two'];
    $says = function ($p) use ($READS) {
        $o = [];
        foreach (array_keys($READS) as $q) $o[$q] = pageSays($p, $q, ['v_local' => '1']);
        return $o;
    };
    foreach ($PEOPLE as $who => list($user, $r, $reads)) {
        $g = $r['group_id'] ?? null;
        $p = page(mod($user, $r));
        $out = $g === 8 || strpos($who, 'P15 no rights row') === 0;
        is('the six required rules on the page, record 1', $who, 'page', $out ? $NONE : ($reads ? $READS : $BARRED), $says($p));
        $baked = json_encode(ruleOf($p['cfg'], 'q_mix')['whenAst'] ?? null);
        is('a live comparison holds the saved value only for somebody who may read that form', $who, 'page', $reads && !$out, strpos($baked, '["lit","1"]') !== false);
        if ($out) is('a page without rules names no field and no condition of the form', $who, 'page', false, strpos($p['raw'], 'sec_hiv') !== false || strpos($p['raw'], 'q_sec') !== false);
        is('no value the rules do not read is in the page', $who, 'page', false, strpos($p['raw'], 'ZEBRA-NOTE') !== false);
        $m = save(mod($user, $r), '1', 'visit', false, $g);
        is('the audit of a save by this person logs every blank required field', $who, 'audit', $AUDIT, blanks($m));
        is('...and no rule problem', $who, 'audit', [], array_map(function ($e) { return $e['why'] ?? $e; }, logged($m, 'uvalidate-unconfigurable')));
        is('the audit where the condition is false', $who, 'audit', ['q_plain', 'q_two'], blanks(save(mod($user, $r), '2', 'visit', false, $g)));
        $a = null;
        $threw = null;
        try {
            $a = mod($user, $r)->redcap_module_ajax('required-check', ['field' => 'q_sec', 'values' => ['q_sec' => '']], 171, '1', 'visit', 351, 1,
                null, null, null, '', '', $user, $g);
        } catch (\Throwable $e) { $threw = get_class($e); }
        is('a made-up AJAX action for this tag answers nothing', $who, 'ajax', true, $threw !== null || $a === null || !empty($a['error']), json_encode([$a, $threw]));
    }

    // ---- what a person without rights is told ---------------------------------------------------
    $states = function ($p) {
        $r = ruleOf($p['cfg'], 'q_sec');
        return strpos((string) ($r['when'] ?? ''), "[sec_hiv]='1'") !== false && ($r['whenAst'] ?? null) === ['const', true];
    };
    $evidence = function ($p) {
        $r = ruleOf($p['cfg'], 'q_sec');
        return 'config of q_sec: ' . json_encode(['when' => $r['when'] ?? null, 'whenAst' => $r['whenAst'] ?? null]);
    };
    $p = page(mod('clerk', $mk(['secret' => '128'] + $NEW)));
    is('no access to "secret": the page does not state that sec_hiv is 1', 'P11b no access to the form in when', 'page', false, $states($p), $evidence($p));
    $p = page(mod(null, null), '1', 'visit', true);
    is('survey: the page source does not state that a staff field is 1', 'P16 public respondent', 'survey', false, $states($p), $evidence($p));

    // ---- P16 surveys -----------------------------------------------------------------------------
    foreach ([['P16 public respondent', null], ['P16 survey in a browser where an administrator is signed in', 'admin']] as list($who, $u)) {
        $p = page(mod($u, null), '1', 'visit', true);
        is('the six required rules on a survey page', $who, 'survey', $BARRED, $says($p));
        is('no value of another form, and no reason text, in the survey page', $who, 'survey', [false, false],
            [strpos($p['raw'], 'ZEBRA-NOTE') !== false, strpos($p['raw'], 'deferredWhy') !== false]);
        is('a finished response is audited', $who, 'audit', $AUDIT, blanks(save(mod($u, null), '1', 'visit', true)));
        $open = $DATA;
        $open['1'][351]['visit_complete'] = '0';
        is('an open response is not audited', $who, 'audit', [], blanks(save(mod($u, null, $open), '1', 'visit', true)));
    }

    // ---- P10 records of other groups, unseen, new -------------------------------------------------
    $g7 = $mk($NEW, ['group_id' => 7]);
    is('record in no group, saved by a person in a group', 'P10 record in no group', 'audit', $AUDIT, blanks(save(mod('clerk', $g7), '3', 'visit', false, 7)));
    $m = mod('clerk', $g7);
    \REDCap::$confine = 'north';
    save($m, '2', 'visit', false, 7);
    is('record moved to another group while the page was open, and REDCap shows it no more: no blank is invented, one entry says nothing was checked',
        'P10 record moved', 'audit', [[], 1], [blanks($m), count(logged($m, 'uvalidate-audit-error'))]);
    $p = page(mod('clerk', $g7), null);
    is('new record: conditions over another form are false, the rest holds', 'P10 new record', 'page',
        ['q_plain' => 'required/hard', 'q_sec' => 'not required/off', 'q_secmsg' => 'not required/off', 'q_mix' => 'not required/off', 'q_and' => 'not required/off', 'q_two' => 'required/off/B'],
        $says($p));

    // ---- P15 ---------------------------------------------------------------------------------------
    $m = mod('clerk', $mk($NEW));
    $GLOBALS['__RIGHTS_THROW'] = true;
    $p = page($m);
    is('rights that cannot be read: no rule on the page, which says so, and one log entry', 'P15 rights throw', 'page', [$NONE, true, 1],
        [$says($p), stripos($p['raw'], 'could not load its checks') !== false, count(logged($m, 'uvalidate-page-error'))]);
    $m = mod('clerk', $mk($NEW));
    $GLOBALS['__RIGHTS_THROW'] = true;
    is('rights that cannot be read, on a new record: the rules are there, nothing saved is', 'P15 rights throw', 'page', 'required/hard', pageSays(page($m, '99'), 'q_plain'));
    $m = mod('clerk', $mk($NEW));
    $GLOBALS['__RIGHTS_THROW'] = true;
    is('rights that cannot be read: the audit still judges', 'P15 rights throw', 'audit', $AUDIT, blanks(save($m)));
    $m = mod('clerk', $mk($NEW));
    $GLOBALS['__USER_THROWS'] = true;
    is('the framework finds no such user: no rule on the page', 'P15 removed while the page is open', 'page', $NONE, $says(page($m)));
    $m = mod('clerk', $mk($NEW));
    $GLOBALS['__USER_THROWS'] = true;
    is('the framework finds no such user: the audit still judges', 'P15 removed while the page is open', 'audit', $AUDIT, blanks(save($m)));
    is('an expired person (REDCap bars the page itself): the audit of a save still judges', 'P15 expired', 'audit', $AUDIT,
        blanks(save(mod('clerk', $mk($NEW, ['expiration' => '2020-01-01'])))));
    $m = mod('clerk', $mk($NEW));
    \REDCap::$getDataThrows = true;
    save($m);
    is('the saved record cannot be read: no blank is reported, an audit error is', 'P15 read fails', 'audit', [[], true], [blanks($m), count(logged($m, 'uvalidate-audit-error')) >= 1]);
    $m = mod('clerk', $mk($NEW));
    \REDCap::$getDataThrows = true;
    $p = page($m);
    is('the saved record cannot be read: the page still holds a plain required field', 'P15 read fails', 'page', 'required/hard', pageSays($p, 'q_plain'));
    is('...and a condition over another form is deferred, not false', 'P15 read fails', 'page', 'deferred/off', pageSays($p, 'q_sec'));

    // ---- P17 no page -------------------------------------------------------------------------------
    is('an import with the instrument named is audited', 'P17 import', 'import', $AUDIT, blanks(save(mod(null, null))));
    is('an import with no instrument leaves required fields to the scan', 'P17 import', 'import', [], blanks(save(mod(null, null), '1', null)));
    foreach ([['P17 scan by a designer who is no administrator', 'dora', $mk($NEW, ['design' => 1]), null], ['P1 administrator', 'admin', null, null],
              ['P4 designer in a group', 'dora', $mk($NEW, ['design' => 1, 'group_id' => 7]), 7]] as list($who, $u, $r, $g)) {
        $res = mod($u, $r)->scanProject(171, $g);
        $got = [];
        foreach ($res['violations'] as $v) $got[] = $v['record'] . ':' . $v['field'];
        sort($got);
        $on = function ($rec, $qs) { return array_map(function ($q) use ($rec) { return "$rec:$q"; }, $qs); };
        $want = $g === null ? array_merge($on('1', $AUDIT), $on('2', ['q_plain', 'q_two']), $on('3', $AUDIT)) : $on('1', $AUDIT);
        is('the scan lists every blank of the records this person may see', $who, 'scan', $want, $got);
    }
    $sc = \INSPIRE\UniversalValidator\ScanPageView::scanScope(mod('clerk', $mk($NEW)), 171);
    is('a person without design rights may not start a scan', 'P5 no design rights', 'scan', false, $sc['ok']);
    $sc = \INSPIRE\UniversalValidator\ScanPageView::scanScope(mod('dora', $mk($NEW, ['design' => 1])), 171);
    is('a designer who is no administrator may', 'P17 scan by a designer who is no administrator', 'scan', true, $sc['ok']);

    // ---- P18 double data entry ----------------------------------------------------------------------
    $dde = ['1--1' => $DATA['1'], '1--2' => $DATA['2'], '1' => $DATA['1']];
    is('double data entry, person 1 saves record 1--1', 'P18 person 1', 'audit', $AUDIT, blanks(save(mod('clerk', $mk($NEW, ['double_data' => '1']), $dde), '1--1')));
    is('double data entry, person 2 saves record 1--2', 'P18 person 2', 'audit', ['q_plain', 'q_two'], blanks(save(mod('clerk', $mk($NEW, ['double_data' => '2']), $dde), '1--2')));
    is('double data entry, the merged record', 'P18 merged record', 'audit', $AUDIT, blanks(save(mod('clerk', $mk($NEW), $dde), '1')));

    // ---- P19 project status ---------------------------------------------------------------------------
    foreach ([0 => 'development', 1 => 'production', 2 => 'analysis'] as $s => $name) {
        \Project::$status = $s;
        is("project in $name: page and audit", "P19 $name", 'page', ['required/hard', $AUDIT],
            [pageSays(page(mod('clerk', $mk($NEW))), 'q_plain'), blanks(save(mod('clerk', $mk($NEW))))]);
    }
    \Project::$status = 1;

    // ---- hidden fields, other action tags, values, field types -------------------------------------------
    // Each case is judged by the audit and by the scan, which must agree.
    $T = function ($case, array $dict, array $values, array $wantBlank, array $wantWhy = [], $survey = false) use ($mk, $NEW) {
        $dict = ['record_id' => f('enrol')] + $dict;
        $data = ['1' => [351 => ['record_id' => '1', 'visit_complete' => '2'] + $values]];
        $m = save(mod('clerk', $mk($NEW), $data, $dict), '1', 'visit', $survey);
        $why = [];
        foreach (logged($m, 'uvalidate-unconfigurable') as $e) foreach (explode(', ', (string) $e['fields']) as $x) $why[$x] = true;
        ksort($why);
        is($case, 'P5 no design rights', 'audit', [$wantBlank, $wantWhy], [blanks($m), array_keys($why)]);
        $res = mod('clerk', $mk($NEW), $data, $dict)->scanProject(171);
        $got = [];
        foreach ($res['violations'] as $v) $got[] = $v['field'];
        sort($got);
        is($case, 'P17 scan', 'scan', $wantBlank, $got);
    };
    $R = '@UVREQUIRED={"blockSave":"hard"}';
    $roleField = f('visit', '', '', 'radio', '1, A | 2, B');
    $T('@IF([role]=\'2\', @HIDDEN, \'\') with role 1: the field is shown, so its blank is a finding',
        ['role' => $roleField, 'q' => f('visit', "@IF([role]='2', @HIDDEN, '') $R")], ['role' => '1'], ['q']);
    $T('@IF([role]=\'2\', @HIDDEN-FORM, \'\') with role 1: shown, a finding',
        ['role' => $roleField, 'q' => f('visit', "@IF([role]='2', @HIDDEN-FORM, '') $R")], ['role' => '1'], ['q']);
    $T('@IF([role]=\'2\', \'\', @HIDDEN) with role 1: the other branch hides it',
        ['role' => $roleField, 'q' => f('visit', "@IF([role]='2', '', @HIDDEN) $R")], ['role' => '1'], []);
    foreach (['3' => [], '4' => ['q']] as $site => $want) {
        $T("an @IF inside an @IF reads a field of another form: site $site",
            ['site_e' => f('enrol'), 'role' => $roleField, 'q' => f('visit', "@IF([role]='1', @IF([site_e]='3', @HIDDEN, ''), '') $R")],
            ['role' => '1', 'site_e' => (string) $site], $want);
    }
    $T('@IF with a condition the module cannot read: a rule problem, never a finding',
        ['role' => $roleField, 'q' => f('visit', "@IF(round([role],0)=2, @HIDDEN, '') $R")], ['role' => '1'], [], ['q']);
    $T('@IF the module cannot read, and both branches hide: hidden, without a word',
        ['role' => $roleField, 'q' => f('visit', "@IF(round([role],0)=2, @HIDDEN, @HIDDEN) $R")], ['role' => '1'], []);
    $T('@IF the module cannot read, about surveys only: the form shows the field, a finding',
        ['role' => $roleField, 'q' => f('visit', "@IF(round([role],0)=2, @HIDDEN-SURVEY, '') $R")], ['role' => '1'], ['q']);
    $T('@IF about another tag hides nothing',
        ['role' => $roleField, 'q' => f('visit', "@IF(round([role],0)=2, @READONLY, '') $R")], ['role' => '1'], ['q']);
    $T('@HIDDEN hides', ['q' => f('visit', "@HIDDEN $R")], [], []);
    $T('@READONLY blank: logged (documented)', ['q' => f('visit', "@READONLY $R")], [], ['q']);
    $T('branching with a REDCap function: a rule problem, never a finding', ['age' => f('visit'), 'q' => f('visit', $R, 'round([age],0) > 3')], ['age' => '9'], [], ['q']);
    $T('branching with && : a rule problem, never a finding', ['a' => f('visit'), 'q' => f('visit', $R, "[a]='1' && [a]<>'2'")], ['a' => '1'], [], ['q']);
    $T('a Missing Data Code answers the field', ['q' => f('visit', $R)], ['q' => 'UNK'], []);
    $T('zero is an answer', ['q' => f('visit', $R, '', 'slider'), 'q2' => f('visit', $R, '', 'yesno'), 'q3' => f('visit', $R)], ['q' => '0', 'q2' => '0', 'q3' => '0'], []);
    $T('rich text: a line break only', ['q' => f('visit', "@RICHTEXT $R", '', 'notes')], ['q' => "<p><br></p>\n<p>&#160;</p>"], ['q']);
    $T('rich text: a picture only is an answer', ['q' => f('visit', "@RICHTEXT $R", '', 'notes')], ['q' => '<p><img src="x" /></p>'], []);
    $T('rich text: a word in bold is an answer', ['q' => f('visit', "@RICHTEXT $R", '', 'notes')], ['q' => '<p><strong>no</strong></p>'], []);
    $T('markup typed into a field with no editor is text, as before', ['q' => f('visit', $R, '', 'notes')], ['q' => '<p></p>'], []);
    $T('rich text: an emptied editor saved as <p></p>', ['q' => f('visit', "@RICHTEXT $R", '', 'notes')], ['q' => '<p></p>'], ['q']);
    $T('rich text: an emptied editor saved as <p>&nbsp;</p>', ['q' => f('visit', "@RICHTEXT $R", '', 'notes')], ['q' => '<p>&nbsp;</p>'], ['q']);
    foreach (['text' => '', 'notes' => '', 'dropdown' => '1, A', 'radio' => '1, A', 'yesno' => '', 'truefalse' => '', 'sql' => 'select 1', 'slider' => ''] as $ty => $ch) {
        $T("field type $ty, blank", ['q' => f('visit', $R, '', $ty, $ch)], ['q' => ''], ['q']);
    }
    foreach (['calc' => '1+1', 'checkbox' => '1, A | 2, B', 'file' => '', 'descriptive' => ''] as $ty => $ch) {
        $p = page(mod('dora', $mk($NEW, ['design' => 1]), null, ['record_id' => f('enrol'), 'q' => f('visit', $R, '', $ty, $ch)]));
        $err = ruleOf($p['cfg'], 'q')['configError'] ?? null;
        is("field type $ty is refused with a message that names the type", 'P3 designer, no group', 'page', true, is_string($err) && strpos($err, $ty) !== false, (string) $err);
    }

    // ---- several records, instances, names ------------------------------------------------------------------
    $rd = ['record_id' => f('enrol'), 'q' => f('visit', $R)];
    $rep = ['1' => [351 => ['record_id' => '1'], 'repeat_instances' => [351 => ['visit' => [1 => ['q' => '', 'visit_complete' => '2'],
        2 => ['q' => '', 'visit_complete' => '0'], 3 => ['q' => 'x', 'visit_complete' => '2']]]]]];
    $m = mod('clerk', $mk($NEW), $rep, $rd);
    \REDCap::$repeats = [351 => ['visit' => '']];
    $m->redcap_save_record(171, '1', 'visit', 351, null, null, null, 2);
    is('repeating form, instance 2 saved: one entry, for instance 2', 'P5 no design rights', 'audit', [['q', '2']],
        array_map(function ($e) { return [$e['field'], (string) ($e['repeat_instance'] ?? $e['instance'] ?? '?')]; }, logged($m, 'invalid-id-saved')));
    $m = mod('clerk', $mk($NEW), $rep, $rd);
    \REDCap::$repeats = [351 => ['visit' => '']];
    $got = [];
    foreach ($m->scanProject(171)['violations'] as $v) $got[] = $v['field'] . '#' . $v['instance'];
    sort($got);
    is('repeating form: the scan lists instances 1 and 2', 'P17 scan', 'scan', ['q#1', 'q#2'], $got);
    foreach (["O'Brien 12", 'a "b" c', str_repeat('R', 100), "\u{00E9}-7", '<img src=x onerror=alert(1)>', '007'] as $name) {
        $m = save(mod('clerk', $mk($NEW), [$name => [351 => ['record_id' => $name] + $DATA['1'][351]]]), $name);
        is('record named ' . substr($name, 0, 30), 'P5 no design rights', 'audit', $AUDIT, blanks($m));
    }

    foreach ($argv as $a) if (strpos($a, '--matrix=') === 0) {
        $fh = fopen(substr($a, 9), 'w');
        foreach ($rows as $row) fputcsv($fh, $row, ',', '"', '');
        fclose($fh);
    }
    echo "rights_required_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
