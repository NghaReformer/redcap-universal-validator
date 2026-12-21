<?php
/**
 * rights_counter_harness.php - a small REDCap for tests/rights_counter_php.php,
 * tests/rights_counter_db.php and tests/rights_counter_perf.php.
 *
 * It keeps the records of one project in memory, or in a real redcap_data
 * table when RC::$conn is a mysqli connection, and answers what the module
 * asks of REDCap the way REDCap documents it:
 *   - getData: only the records, fields and events asked for; blank fields of
 *     an event row come back as ''; repeats under 'repeat_instances'; the group
 *     column in the four ways a person in a group may get it (RC::$groupMode);
 *   - saveData: one error on any value (a locked form, for one) and nothing of
 *     the call is written, as REDCap::saveData documents for removeLockedFields
 *     false; a form written for the first time gets its status 0; the save hook
 *     of the module runs again;
 *   - rights as the framework's user object gives them, in either generation.
 *
 * The ledger is the in-memory one of counter_php.php, or the real tables.
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        public $PREFIX = 'universal_validator';
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null; }
        public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; \RC::$logs[] = [$m, $p]; return count($this->logCalls); }
        public function queryLogs($sql, $params = []) { return null; }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) { return \RC::query($sql, $params); }
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public function getUser() {
            $u = \RC::$user;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return !empty(\RC::$people[$this->n]['super']); }
        public function hasDesignRights() { return $this->isSuperUser() || !empty(\RC::$people[$this->n]['design']); }
        public function getRights($pid = null) {
            if (\RC::$rightsThrow) throw new \RuntimeException('rights could not be read');
            // as the framework hands them over: levels as text (tests/support/raw_rights.php)
            return isset(\RC::$people[$this->n]['rights']) ? \raw_rights(\RC::$people[$this->n]['rights']) : null;
        }
    }
}

namespace {

require_once __DIR__ . '/raw_rights.php';

/** The project, the person and the stores. */
final class RC
{
    const PID = 149;
    /** @var \mysqli|null */
    public static $conn = null;
    /** @var \CounterTest\CounterFakeDb|null */
    public static $ledger = null;
    public static $module = null;
    public static $logs = [];

    // the design
    public static $dict = [];
    public static $events = [351 => ['name' => 'event_1_arm_1', 'arm' => 1, 'forms' => ['screen_form', 'visit_form']]];
    public static $repeat = [];          // event id => 'WHOLE' | [form => label]
    public static $surveys = [];         // form => survey id
    public static $groups = [];          // id => unique name
    public static $codes = '';

    // the person
    public static $user = null;
    public static $people = [];
    public static $rightsThrow = false;
    /** What getData gives a person in a group: 'all+col', 'all', 'own+col', 'own'. */
    public static $groupMode = 'all+col';

    // the records
    public static $data = [];            // record => event => field => value, and 'repeat_instances'
    public static $dag = [];             // record => group id
    public static $locked = [];          // "record|event|form|instance"
    public static $history = [];         // [time, verb, record, event, instance, form]
    public static $clock = null;

    // what to count and what to break
    public static $saves = [];
    public static $reads = 0;
    public static $sql = [];
    public static $refuse = null;        // saveData answers this error
    public static $hidden = [];          // records getData gives nothing for
    public static $hookOnSave = true;

    public static function reset()
    {
        self::$conn = null; self::$ledger = null; self::$module = null; self::$logs = [];
        self::$events = [351 => ['name' => 'event_1_arm_1', 'arm' => 1, 'forms' => ['screen_form', 'visit_form']]];
        self::$repeat = []; self::$surveys = []; self::$groups = []; self::$codes = '';
        self::$user = null; self::$people = []; self::$rightsThrow = false; self::$groupMode = 'all+col';
        self::$data = []; self::$dag = []; self::$locked = []; self::$history = [];
        self::$saves = []; self::$reads = 0; self::$sql = []; self::$refuse = null; self::$hidden = []; self::$hookOnSave = true;
    }

    public static function formOf($field)
    {
        if (substr($field, -9) === '_complete') return substr($field, 0, -9);
        return isset(self::$dict[$field]['form_name']) ? self::$dict[$field]['form_name'] : null;
    }

    /** null: the base row; '': the repeating event; else the repeating form. */
    public static function bucket($event, $form)
    {
        if (!isset(self::$repeat[$event])) return null;
        if (self::$repeat[$event] === 'WHOLE') return '';
        return isset(self::$repeat[$event][$form]) ? $form : null;
    }

    private static function groupOfUser()
    {
        $r = self::$user !== null && isset(self::$people[self::$user]['rights']) ? self::$people[self::$user]['rights'] : null;
        if (self::$user !== null && !empty(self::$people[self::$user]['super'])) return null;
        return isset($r['group_id']) && $r['group_id'] !== null && $r['group_id'] !== '' ? (int) $r['group_id'] : null;
    }

    // -- the store ---------------------------------------------------------------

    /** Write (or, with '', clear) one value. */
    public static function put($rec, $event, $field, $value, $instance = 1)
    {
        $rec = (string) $rec;
        $b = self::bucket($event, self::formOf($field));
        if (self::$conn !== null) {
            $inst = $b === null ? 1 : (int) $instance;
            $where = ' WHERE project_id = ? AND record = ? AND event_id = ? AND field_name = ? AND ' . ($inst === 1 ? 'instance IS NULL' : 'instance = ' . $inst);
            self::run('DELETE FROM redcap_data' . $where, [self::PID, $rec, $event, $field]);
            if ((string) $value !== '') self::run('INSERT INTO redcap_data (project_id, event_id, record, field_name, value, instance) VALUES (?, ?, ?, ?, ?, ' . ($inst === 1 ? 'NULL' : $inst) . ')',
                [self::PID, $event, $rec, $field, $value]);
            return;
        }
        if ($b === null) {
            if ((string) $value === '') unset(self::$data[$rec][$event][$field]); else self::$data[$rec][$event][$field] = (string) $value;
        } else {
            if ((string) $value === '') unset(self::$data[$rec]['repeat_instances'][$event][$b][$instance][$field]);
            else self::$data[$rec]['repeat_instances'][$event][$b][$instance][$field] = (string) $value;
        }
    }

    public static function val($rec, $field, $event = 351, $instance = 1)
    {
        $rec = (string) $rec;
        $b = self::bucket($event, self::formOf($field));
        if (self::$conn !== null) {
            $r = self::run('SELECT value FROM redcap_data WHERE project_id = ? AND record = ? AND event_id = ? AND field_name = ? AND IFNULL(instance, 1) = ?',
                [self::PID, $rec, $event, $field, $b === null ? 1 : $instance]);
            return $r ? (string) $r[0][0] : '';
        }
        if ($b === null) return isset(self::$data[$rec][$event][$field]) ? self::$data[$rec][$event][$field] : '';
        return isset(self::$data[$rec]['repeat_instances'][$event][$b][$instance][$field]) ? self::$data[$rec]['repeat_instances'][$event][$b][$instance][$field] : '';
    }

    /** The raw nodes of the records asked for: only fields that hold something, before blanks are filled in. */
    private static function nodes($records, $fields, $events)
    {
        if (self::$conn !== null) {
            $p = [self::PID];
            $sql = 'SELECT record, event_id, field_name, value, instance FROM redcap_data WHERE project_id = ?';
            foreach (['record' => $records, 'field_name' => $fields, 'event_id' => $events] as $col => $list) {
                if ($list === null) continue;
                $sql .= ' AND ' . $col . ' IN (' . implode(', ', array_fill(0, count($list), '?')) . ')';
                foreach ($list as $x) $p[] = $x;
            }
            $out = [];
            foreach (self::run($sql, $p) as $r) {
                $inst = $r[4] === null ? 1 : (int) $r[4];
                $b = self::bucket((int) $r[1], self::formOf($r[2]));
                if ($b === null) $out[$r[0]][(int) $r[1]][$r[2]] = $r[3];
                else { if (!isset($out[$r[0]][(int) $r[1]])) $out[$r[0]][(int) $r[1]] = []; $out[$r[0]]['repeat_instances'][(int) $r[1]][$b][$inst][$r[2]] = $r[3]; }
            }
            return $out;
        }
        $out = [];
        foreach (self::$data as $rec => $node) {
            if ($records !== null && !in_array((string) $rec, $records, true)) continue;
            $n = [];
            foreach ($node as $evt => $row) {
                if ($evt === 'repeat_instances') {
                    foreach ($row as $e => $byB) foreach ($byB as $b => $byI) foreach ($byI as $i => $vals) {
                        if ($events !== null && !in_array((string) $e, $events, true)) continue;
                        $keep = $fields === null ? $vals : array_intersect_key($vals, array_flip($fields));
                        if ($keep) { if (!isset($n[$e])) $n[$e] = []; $n['repeat_instances'][$e][$b][$i] = $keep; }
                    }
                    continue;
                }
                if ($events !== null && !in_array((string) $evt, $events, true)) continue;
                $keep = $fields === null ? $row : array_intersect_key($row, array_flip($fields));
                if ($keep) $n[$evt] = (isset($n[$evt]) ? $n[$evt] : []) + $keep;
            }
            if ($n) $out[$rec] = $n;
        }
        return $out;
    }

    public static function getData(array $p)
    {
        self::$reads++;
        $strs = function ($k) use ($p) { return isset($p[$k]) && $p[$k] !== null && $p[$k] !== [] ? array_map('strval', array_values((array) $p[$k])) : null; };
        $fields = $strs('fields');
        $mine = self::groupOfUser();
        $own = $mine !== null && strpos(self::$groupMode, 'own') === 0;
        $col = !empty($p['exportDataAccessGroups']) && ($mine === null || strpos(self::$groupMode, '+col') !== false);
        $out = [];
        foreach (self::nodes($strs('records'), $fields, $strs('events')) as $rec => $node) {
            if (in_array((string) $rec, self::$hidden, true)) continue;
            $gid = self::dagOf($rec);
            if ($own && $gid !== $mine) continue;
            $blank = [];
            foreach ($fields === null ? array_keys(self::$dict) : $fields as $f) $blank[$f] = '';
            foreach ($node as $evt => $row) {
                if ($evt === 'repeat_instances') {
                    foreach ($row as $e => $byB) foreach ($byB as $b => $byI) foreach ($byI as $i => $vals) {
                        $node[$evt][$e][$b][$i] = $vals + $blank + ($col ? ['redcap_data_access_group' => self::groupName($gid)] : []);
                    }
                    continue;
                }
                $node[$evt] = $row + $blank + ($col ? ['redcap_data_access_group' => self::groupName($gid)] : []);
            }
            $out[$rec] = $node;
        }
        return $out;
    }

    public static function dagOf($rec)
    {
        if (self::$conn !== null) {
            $r = self::run("SELECT value FROM redcap_data WHERE project_id = ? AND record = ? AND field_name = '__GROUPID__' LIMIT 1", [self::PID, (string) $rec]);
            return $r ? (int) $r[0][0] : null;
        }
        return isset(self::$dag[(string) $rec]) && self::$dag[(string) $rec] !== null ? (int) self::$dag[(string) $rec] : null;
    }
    public static function groupName($gid) { return $gid !== null && isset(self::$groups[$gid]) ? self::$groups[$gid] : ''; }

    public static function setDag($rec, $gid)
    {
        if (self::$conn !== null) {
            self::run("DELETE FROM redcap_data WHERE project_id = ? AND record = ? AND field_name = '__GROUPID__'", [self::PID, (string) $rec]);
            if ($gid !== null) self::run("INSERT INTO redcap_data (project_id, event_id, record, field_name, value, instance) VALUES (?, 351, ?, '__GROUPID__', ?, NULL)", [self::PID, (string) $rec, $gid]);
            return;
        }
        if ($gid === null) unset(self::$dag[(string) $rec]); else self::$dag[(string) $rec] = (int) $gid;
    }

    public static function saveData($pid, $data)
    {
        if (self::$conn !== null && !(self::$conn instanceof \mysqli)) {
            // The module marks its own write with a static, so no other person's Fiber may run meanwhile.
            $was = AsyncConn::$sync; AsyncConn::$sync = true;
            try { return self::write($data); } finally { AsyncConn::$sync = $was; }
        }
        return self::write($data);
    }

    private static function write(array $data)
    {
        self::$saves[] = $data;
        if (self::$refuse !== null) return ['errors' => [self::$refuse], 'ids' => [], 'item_count' => 0];
        $flat = [];
        foreach ($data as $rec => $nodes) foreach ($nodes as $evt => $row) {
            if ($evt === 'repeat_instances') {
                foreach ($row as $e => $byB) foreach ($byB as $b => $byI) foreach ($byI as $i => $vals) foreach ($vals as $f => $v) $flat[] = [$rec, $e, $f, $v, $i];
                continue;
            }
            foreach ($row as $f => $v) $flat[] = [$rec, $evt, $f, $v, 1];
        }
        $errors = [];
        foreach ($flat as $x) {
            $k = implode('|', [$x[0], $x[1], self::formOf($x[2]), $x[4]]);
            if (in_array($k, self::$locked, true)) $errors[] = '"' . $x[0] . '","' . $x[2] . '","' . $x[3] . '","This field is located on a form that is locked. You must first unlock this form for this record."';
        }
        if ($errors) return ['errors' => $errors, 'ids' => [], 'item_count' => 0];
        foreach ($flat as $x) {
            self::put($x[0], $x[1], $x[2], $x[3], $x[4]);
            $st = self::formOf($x[2]) . '_complete';
            if (self::val($x[0], $st, $x[1], $x[4]) === '') self::put($x[0], $x[1], $st, '0', $x[4]);
        }
        if (self::$hookOnSave && self::$module !== null && $flat) {
            self::$module->redcap_save_record(self::PID, $flat[0][0], self::formOf($flat[0][2]), (int) $flat[0][1], self::dagOf($flat[0][0]), null, null, (int) $flat[0][4]);
        }
        return ['errors' => [], 'warnings' => [], 'ids' => array_keys($data), 'item_count' => count($flat)];
    }

    // -- the database ---------------------------------------------------------------

    /** One statement on the real connection, rows as lists. */
    public static function run($sql, array $p = [])
    {
        if (!(self::$conn instanceof \mysqli)) return self::$conn->rows($sql, $p);
        if (!$p) { $r = self::$conn->query($sql); }
        else {
            $st = self::$conn->prepare($sql);
            $refs = [];
            $types = '';
            foreach ($p as $k => $v) { $types .= is_int($v) ? 'i' : 's'; $refs[$k] = &$p[$k]; }
            array_unshift($refs, $types);
            call_user_func_array([$st, 'bind_param'], $refs);
            $st->execute();
            $r = $st->get_result();
        }
        if (!($r instanceof \mysqli_result)) return [];
        $out = [];
        while ($row = $r->fetch_row()) $out[] = $row;
        $r->free();
        return $out;
    }

    /** The framework's query(): the module's own statements. */
    public static function query($sql, array $p = [])
    {
        self::$sql[] = preg_replace('/\s+/', ' ', trim($sql));
        if (self::$conn !== null) return self::run($sql, array_values($p));
        $n = preg_replace('/\s+/', ' ', trim($sql));
        if (strpos($n, 'SELECT DISTINCT value FROM redcap_data ') === 0) {
            $out = [];
            foreach (self::$data as $node) array_walk_recursive($node, function ($v, $k) use (&$out, $p) { if ((string) $k === (string) $p[1] && (string) $v !== '') $out[(string) $v] = [(string) $v]; });
            return array_values($out);
        }
        if (strpos($n, 'SELECT record, event_id, field_name, `value`, instance FROM redcap_data ') === 0) {
            preg_match('/record IN \(([?, ]*)\) AND field_name IN \(([?, ]*)\)/', $n, $m);
            $nr = substr_count($m[1], '?');
            $recs = array_map('strval', array_slice($p, 1, $nr));
            $flds = array_map('strval', array_slice($p, 1 + $nr));
            $out = [];
            foreach ($recs as $rec) {
                if (in_array('__GROUPID__', $flds, true) && self::dagOf($rec) !== null) $out[] = [$rec, '351', '__GROUPID__', (string) self::dagOf($rec), null];
                foreach (isset(self::$data[$rec]) ? self::$data[$rec] : [] as $evt => $row) {
                    if ($evt === 'repeat_instances') continue;
                    foreach ($row as $f => $v) if (in_array($f, $flds, true)) $out[] = [$rec, (string) $evt, $f, $v, null];
                }
            }
            return $out;
        }
        if (strpos($n, 'redcap_locking') !== false || strpos($n, 'redcap_surveys') !== false || strpos($n, 'redcap_projects') !== false) return [];
        return self::$ledger->moduleQuery($sql, $p);
    }
}

class REDCap
{
    public static function getData($p) { return RC::getData($p); }
    public static function saveData($pid, $format = 'array', $data = [], $overwrite = 'normal') { return RC::saveData($pid, $data); }
    public static function getDataDictionary($pid, $f = 'array') { return RC::$dict; }
    public static function getUserRights($u = null)
    {
        if (RC::$rightsThrow) throw new \RuntimeException('rights could not be read');
        $out = [];
        foreach (RC::$people as $name => $x) if (isset($x['rights'])) $out[strtolower($name)] = $x['rights'];
        return $out;
    }
    public static function getGroupNames($unique = false, $g = null)
    {
        if ($g !== null) return isset(RC::$groups[$g]) ? RC::$groups[$g] : '';
        return RC::$groups ? RC::$groups : false;
    }
    public static function getRecordIdField() { return 'record_id'; }
    public static function getDataTable($pid) { return 'redcap_data'; }
    public static function isLongitudinal() { return count(RC::$events) > 1; }
    public static function getEventNames($unique = false, $assoc = false, $id = null)
    {
        if ($id !== null) return isset(RC::$events[$id]) ? RC::$events[$id]['name'] : false;
        return array_map(function ($e) { return $e['name']; }, RC::$events);
    }
    public static function getInstrumentEventMappings($pid = null)
    {
        $out = [];
        foreach (RC::$events as $id => $e) foreach ($e['forms'] as $f) $out[] = ['arm_num' => $e['arm'], 'unique_event_name' => $e['name'], 'form' => $f];
        return $out;
    }
    public static function getRepeatingFormsEvents($pid = null) { return RC::$repeat ?: false; }
}

class Project
{
    public $project, $longitudinal, $eventInfo, $eventsForms, $forms, $surveys = [], $multiple_arms;
    public function __construct($pid)
    {
        $this->project = ['missing_data_codes' => RC::$codes, 'log_event_table' => 'redcap_log_event', 'data_table' => 'redcap_data'];
        $this->longitudinal = count(RC::$events) > 1;
        $arms = [];
        foreach (RC::$events as $id => $e) {
            $arms[$e['arm']] = true;
            $this->eventInfo[$id] = ['unique_event_name' => $e['name'], 'arm_num' => $e['arm'], 'day_offset' => count($this->eventInfo ?: []), 'name' => $e['name']];
            $this->eventsForms[$id] = $e['forms'];
        }
        $this->multiple_arms = count($arms) > 1;
        $this->forms = [];
        foreach (RC::$dict as $f => $m) {
            $form = $m['form_name'];
            $this->forms[$form]['fields'][$f] = $f;
            if (isset(RC::$surveys[$form])) $this->forms[$form]['survey_id'] = RC::$surveys[$form];
        }
    }
    public function getRepeatingFormsEvents() { return RC::$repeat; }
    public function getUniqueEventNames() { return array_map(function ($e) { return $e['name']; }, RC::$events); }
    public function getUniqueGroupNames() { return RC::$groups; }
}

require_once __DIR__ . '/../../UniversalValidator.php';
require_once __DIR__ . '/counter_fake_ledger.php';
require_once __DIR__ . '/scan_facade.php';

/** The project's log as the counters read it (ValueHistory::endedSince), from RC::$history. */
final class RcLog
{
    public function endedSince($record, $since, $event = null, $instance = null, $fields = null)
    {
        foreach (RC::$history as $h) {
            if ($h[0] < $since) continue;
            if ($h[1] === 'ERASE') return 'yes';
            if ($h[2] !== (string) $record) continue;
            if ($h[1] === 'DELETE' || $h[1] === 'MADE') return 'yes';
            // a record started after $since, as ValueHistory reads an INSERT that holds the record's start
            // (the save that numbered it is logged in the same second or earlier)
            if ($h[1] === 'INSERT' && $h[0] > $since) return 'yes';
            if ($h[1] === 'DELETE INSTANCE' && $instance !== null && (int) $h[3] === (int) $event && (int) $h[4] === (int) $instance) return 'yes';
        }
        return 'no';
    }
    /** ValueHistory::deletedSince: a delete or an erase, not a new start of the id. */
    public function deletedSince($record, $since)
    {
        foreach (RC::$history as $h) {
            if ($h[0] < $since) continue;
            if ($h[1] === 'ERASE') return 'yes';
            if ($h[2] === (string) $record && $h[1] === 'DELETE') return 'yes';
        }
        return 'no';
    }
}

/** One dictionary row. */
function rcF($form, $ann = '', $validation = '', $type = 'text', array $more = [])
{
    return $more + ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'field_label' => '', 'identifier' => '', 'required_field' => '',
        'text_validation_type_or_show_slider_number' => $validation, 'select_choices_or_calculations' => '', 'branching_logic' => ''];
}

/** A new request of the same project: a module object with nothing remembered. */
function rcModule(array $settings = [], array $system = [])
{
    $m = new \INSPIRE\UniversalValidator\UniversalValidator();
    $m->projectSettings = $settings + ['log-values' => 'raw'];
    $m->systemSettings = $system + ['log-hmac-key' => str_repeat('ab', 32)];
    $m->projectIdReturn = RC::PID;
    if (RC::$conn === null && RC::$ledger === null) RC::$ledger = new \CounterTest\CounterFakeDb();
    if (RC::$conn === null) RC::$ledger->clock = function () { return RC::$clock === null ? time() : RC::$clock; };
    $p = new \ReflectionProperty(\INSPIRE\UniversalValidator\UniversalValidator::class, 'counterLogOverride');
    $p->setAccessible(true);
    if (RC::$conn === null) $p->setValue($m, new RcLog());
    RC::$module = $m;
    return $m;
}

/** What a page of one form shows: the saved values of its fields. */
function rcOpen($rec, $form, $event = 351, $instance = 1)
{
    $out = [];
    foreach (RC::$dict as $f => $x) if ($x['form_name'] === $form) $out[$f] = RC::val($rec, $f, $event, $instance);
    return $out;
}

/**
 * Save one form as REDCap does: every field of the page is posted (a page
 * opened before saves what it showed then), then the save hook runs in a
 * request of its own. 'page' is an older rcOpen(); 'survey' a survey hash.
 */
function rcSave($rec, $form, array $vals, array $o = [])
{
    $event = isset($o['event']) ? $o['event'] : 351;
    $instance = isset($o['instance']) ? $o['instance'] : 1;
    $page = isset($o['page']) ? $o['page'] : rcOpen($rec, $form, $event, $instance);
    $status = isset($o['status']) ? $o['status'] : '2';
    $isNew = RC::$conn === null && !isset(RC::$data[(string) $rec]);
    if ($isNew) RC::$history[] = [RC::$clock === null ? time() : RC::$clock, 'INSERT', (string) $rec, $event, $instance, $form];
    foreach ($vals + $page + ['record_id' => (string) $rec] as $f => $v) RC::put($rec, $event, $f, $f === 'record_id' ? (string) $rec : $v, $instance);
    if (array_key_exists('dag', $o)) RC::setDag($rec, $o['dag']);
    RC::put($rec, $event, $form . '_complete', $status, $instance);
    if (!empty($o['cut'])) return null;        // the request died before the hook
    $m = rcModule(isset($o['settings']) ? $o['settings'] : [], isset($o['system']) ? $o['system'] : []);
    $survey = isset($o['survey']) ? $o['survey'] : null;
    $m->redcap_save_record(RC::PID, (string) $rec, $form, $event, RC::dagOf($rec), $survey, $survey === null ? null : 3, $instance);
    return $m;
}

function rcDelete($rec, $at = null)
{
    unset(RC::$data[(string) $rec], RC::$dag[(string) $rec]);
    RC::$history[] = [$at === null ? (RC::$clock === null ? time() : RC::$clock) : $at, 'DELETE', (string) $rec, null, null, null];
}
function rcRename($from, $to)
{
    RC::$data[(string) $to] = RC::$data[(string) $from];
    foreach (RC::$data[(string) $to] as $e => $row) if ($e !== 'repeat_instances' && isset($row['record_id'])) RC::$data[(string) $to][$e]['record_id'] = (string) $to;
    if (isset(RC::$dag[(string) $from])) RC::$dag[(string) $to] = RC::$dag[(string) $from];
    unset(RC::$data[(string) $from], RC::$dag[(string) $from]);
}
/** Findings of type counter one save wrote to the module log, as "field:reason". */
function rcFindings($m)
{
    $out = [];
    foreach ($m->logCalls as $c) if ($c[0] === 'invalid-id-saved' && isset($c[1]['type']) && $c[1]['type'] === 'counter') $out[] = $c[1]['field'] . ':' . $c[1]['reason'];
    return $out;
}
function rcLogged($m, $type)
{
    $out = [];
    foreach ($m->logCalls as $c) if ($c[0] === $type) $out[] = $c[1];
    return $out;
}
function rcCall($m, $method, array $args)
{
    $r = new \ReflectionMethod(\INSPIRE\UniversalValidator\UniversalValidator::class, $method);
    $r->setAccessible(true);
    return $r->invokeArgs($m, $args);
}
/** What a Validation scan of the project says of its counters: "record/event/instance field:reason", and the rule problems. */
function rcScan(array $settings = [])
{
    $res = rcModule($settings)->scanProject(RC::PID);
    $out = [];
    foreach ($res['violations'] as $v) $out[] = $v['record'] . '/' . (isset($v['event_id']) ? $v['event_id'] : '') . '/' . (isset($v['instance']) ? $v['instance'] : '') . ' ' . $v['field'] . ':' . (isset($v['reason']) ? $v['reason'] : '?');
    sort($out);
    return ['found' => $out, 'raw' => $res];
}
/** The config error of a field's rule, or ''. */
function rcError($field)
{
    foreach (rcCall(rcModule(), 'getRules', [RC::PID]) as $r) if (in_array($field, isset($r['fields']) ? $r['fields'] : [], true) && !empty($r['configError'])) return (string) $r['configError'];
    return '';
}
}
