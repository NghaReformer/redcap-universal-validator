<?php
/**
 * rights_unique_world.php - a small REDCap over a real database, for the
 * @UVUNIQUE tests of 2026-12-12 (tests/rights_unique_db.php, _perf.php).
 *
 * One source of truth: the rows of redcap_data. \REDCap::getData() builds its
 * arrays from them with SQL, the module's own reads (FieldValues, LookupIndex)
 * go to the same tables, and every save writes the log row REDCap writes. So
 * the value index, the data table and the export can never disagree because a
 * stub said so. What REDCap gives a person in a Data Access Group is not
 * documented, so W::$confine and W::$groupColumn choose it.
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

    class AbstractExternalModule {
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $subSettings = [];
        public $PREFIX = 'universal_validator';
        public function getSubSettings($k, $pid = null) { return isset($this->subSettings[$k]) ? $this->subSettings[$k] : []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null; }
        public function getSystemSetting($k) { return isset(\W::$system[$k]) ? \W::$system[$k] : null; }
        public function setSystemSetting($k, $v) { \W::$system[$k] = $v; }
        public function getProjectsWithModuleEnabled() { return [\W::$pid]; }
        public function getProjectId() { return \W::$pid; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) { return \W::q($sql, $params); }
        public function getUser() { return \W::$user === null ? null : new TestUser(\W::$user); }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return \W::$noUsername ? null : $this->n; }
        public function isSuperUser() { return in_array($this->n, \W::$admins, true); }
        public function hasDesignRights() { $r = \W::$rights[$this->n] ?? null; return $this->isSuperUser() || ($r && !empty($r['design'])); }
        public function getRights($pid = null) {
            if (\W::$rightsThrow) throw new \RuntimeException('rights unreadable');
            return \raw_rights(\W::$rights[$this->n] ?? null);
        }
    }
}

namespace {
    ob_start();     // nothing is printed before the session starts
    ini_set('session.use_cookies', '0');
    @ini_set('session.use_only_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.save_path', sys_get_temp_dir());
    ini_set('memory_limit', getenv('UV_MEM') ?: '1024M');
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    /** The state of the stand-in. */
    class W {
        public static $pid = 777;
        public static $db = null;
        public static $schema = null;
        public static $user = null;
        public static $noUsername = false;
        public static $admins = ['admin'];
        public static $rights = [];
        public static $rightsThrow = false;
        public static $system = [];
        public static $dict = [];
        public static $groups = [];            // id => unique name
        public static $events = [351 => 'enrolment_arm_1'];
        public static $eventForms = null;      // event => [forms]; null: every form in every event
        public static $repeating = [];         // as Project::getRepeatingFormsEvents
        public static $longitudinal = false;
        public static $doubleEntry = false;   // the project setting "double data entry"
        public static $codes = '';
        public static $surveys = [];           // form => ['question_by_section' => 0|1]
        public static $confine = false;        // getData gives a person in a group that group's records only
        public static $groupColumn = true;     // getData gives a person in a group the group column
        public static $tableDown = false;      // the module's own reads of redcap_data fail
        public static $queries = [];
        public static $getData = [];
        public static $count = false;
        public static $logId = 0;
        public static $lastInsert = 0;

        public static function connect() {
            $h = getenv('UV_DB_HOST') ?: '127.0.0.1'; $u = getenv('UV_DB_USER') ?: 'root';
            $p = getenv('UV_DB_PASS'); $port = (int) (getenv('UV_DB_PORT') ?: 3306);
            self::$db = new mysqli($h, $u, $p === false ? '' : $p, '', $port);
            self::$db->set_charset('utf8mb4');
            $prefix = getenv('UV_DB_SCHEMA_PREFIX') ?: 'uv_unique';
            self::$schema = getenv('UV_KEEP_SCHEMA') ?: $prefix . getmypid() . '_' . bin2hex(random_bytes(3));
            self::$db->query('CREATE DATABASE IF NOT EXISTS `' . self::$schema . '` DEFAULT CHARACTER SET utf8mb4 DEFAULT COLLATE utf8mb4_unicode_ci');
            self::$db->select_db(self::$schema);
            if (!getenv('UV_KEEP_SCHEMA')) {
                $s = self::$schema;
                register_shutdown_function(function () use ($s) {
                    try { @W::$db->query('ROLLBACK'); W::$db->query('DROP DATABASE IF EXISTS `' . $s . '`'); } catch (\Throwable $e) {}
                });
            }
            return self::$db;
        }

        /** A second connection to the same schema. */
        public static function second() {
            $c = new mysqli(getenv('UV_DB_HOST') ?: '127.0.0.1', getenv('UV_DB_USER') ?: 'root', getenv('UV_DB_PASS') ?: '', self::$schema, (int) (getenv('UV_DB_PORT') ?: 3306));
            $c->set_charset('utf8mb4');
            return $c;
        }

        /** The framework's query(): a mysqli_result, or true for a write. */
        public static function q($sql, $params = []) {
            if (self::$tableDown && preg_match('/\bFROM redcap_data\b/', $sql)) return false;
            if (self::$count) self::$queries[] = preg_replace('/\s+/', ' ', substr($sql, 0, 400));
            if (!$params) return self::$db->query($sql);
            $st = self::$db->prepare($sql);
            $t = ''; $v = array_values($params);
            foreach ($v as $k => $x) { $t .= is_int($x) ? 'i' : (is_float($x) ? 'd' : 's'); }
            $st->bind_param($t, ...$v);
            $st->execute();
            $r = $st->get_result();
            return $r === false ? true : $r;
        }
        public static function rows($sql, $params = []) {
            $r = self::$db;
            if (!$params) { $x = $r->query($sql); return $x === true ? [] : $x->fetch_all(MYSQLI_NUM); }
            $st = $r->prepare($sql); $v = array_values($params);
            $st->bind_param(str_repeat('s', count($v)), ...$v); $st->execute();
            $x = $st->get_result();
            return $x === false ? [] : $x->fetch_all(MYSQLI_NUM);
        }

        public static function schema() {
            foreach (['redcap_data', 'redcap_projects', 'redcap_metadata', 'redcap_log_event', 'redcap_record_list', 'redcap_locking_data', 'redcap_locking_records', 'redcap_events_metadata'] as $t) self::$db->query('DROP TABLE IF EXISTS ' . $t);
            self::$db->query('CREATE TABLE redcap_projects (project_id INT PRIMARY KEY, log_event_table VARCHAR(64) NULL, data_table VARCHAR(64) NULL, date_deleted DATETIME NULL) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_data (project_id INT NOT NULL, event_id INT NOT NULL, record VARCHAR(100) NOT NULL, field_name VARCHAR(100) NOT NULL, `value` TEXT NULL, instance INT NULL,
                KEY event_id_instance (event_id, instance), KEY proj_record_field (project_id, record, field_name), KEY project_field (project_id, field_name)) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_metadata (project_id INT NOT NULL, field_name VARCHAR(100) NOT NULL, field_order FLOAT NULL, misc TEXT NULL, PRIMARY KEY (project_id, field_name), KEY pfo (project_id, field_order)) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_log_event (log_event_id BIGINT PRIMARY KEY, project_id INT NOT NULL, pk VARCHAR(200) NULL, event VARCHAR(32) NULL, ts BIGINT NULL, object_type VARCHAR(128) NULL, data_values TEXT NULL, KEY (project_id, log_event_id), KEY ts (ts)) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_record_list (project_id INT NOT NULL, arm TINYINT NOT NULL DEFAULT 1, record VARCHAR(100) NOT NULL, dag_id INT NULL, KEY project_arm_record (project_id, arm, record), KEY project_record (project_id, record)) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_locking_data (project_id INT, record VARCHAR(100), event_id INT, form_name VARCHAR(100), instance INT) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_locking_records (project_id INT, record VARCHAR(100), arm_id INT) ENGINE=InnoDB');
            self::$db->query('CREATE TABLE redcap_events_metadata (event_id INT, arm_id INT) ENGINE=InnoDB');
            self::$db->query('INSERT INTO redcap_projects (project_id, log_event_table, data_table) VALUES (' . self::$pid . ", 'redcap_log_event', 'redcap_data')");
            $m = new Conn2();
            $r = \INSPIRE\UniversalValidator\Scan\Schema::migrate($m);
            if ($r['ok'] !== true) { fwrite(STDERR, 'schema: ' . json_encode($r) . "\n"); exit(2); }
        }

        /** Empty the project. */
        public static function wipe() {
            foreach (['redcap_data', 'redcap_metadata', 'redcap_log_event', 'redcap_record_list', 'redcap_locking_data', 'redcap_locking_records',
                      'uv_lookup_key', 'uv_lookup_field', 'uv_lookup_sync', 'uv_lookup_record', 'uv_lookup_def', 'uv_rate_bucket'] as $t) self::$db->query('DELETE FROM ' . $t);
            self::$user = null; self::$noUsername = false; self::$rights = []; self::$rightsThrow = false;
            self::$system = ['log-hmac-key' => str_repeat('5d', 32)];
            self::$groups = [7 => 'north', 8 => 'south'];
            self::$events = [351 => 'enrolment_arm_1']; self::$eventForms = null; self::$repeating = []; self::$longitudinal = false; self::$doubleEntry = false;
            self::$codes = ''; self::$surveys = []; self::$confine = false; self::$groupColumn = true; self::$tableDown = false;
            self::$queries = []; self::$getData = []; self::$count = false;
            // a log older than the index's hour, as any project in use has
            self::$logId = 1000;
            self::logRow('0', 'old', time() - 90000);
            $_SESSION = [];
        }

        public static function logRow($rec, $event = 'UPDATE', $ts = null, $type = 'redcap_data', $values = '') {
            self::$logId += 3;
            self::rows('INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type, data_values) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [self::$logId, self::$pid, $rec, $event, date('YmdHis', $ts ?? time()), $type, $values]);
        }

        public static function dict(array $dd) {
            self::$dict = [];
            $o = 0; $v = [];
            self::$db->query('DELETE FROM redcap_metadata WHERE project_id = ' . self::$pid);
            foreach ($dd as $name => $m) {
                $m['field_name'] = $name;
                self::$dict[$name] = $m;
                $v[] = '(' . self::$pid . ", '" . $name . "', " . (++$o) . ", '" . self::$db->real_escape_string($m['field_annotation']) . "')";
            }
            self::$db->query('INSERT INTO redcap_metadata (project_id, field_name, field_order, misc) VALUES ' . implode(',', $v));
        }

        /** Save values the way REDCap does: one row a value, a blank removes it, one log row. */
        public static function put($rec, array $values, $event = 351, $inst = 1, $group = false, $log = true) {
            $rec = (string) $rec;
            $pk = array_key_first(self::$dict) ?: 'record_id';
            $has = self::rows('SELECT 1 FROM redcap_data WHERE project_id = ? AND record = ? AND event_id = ? AND field_name = ? LIMIT 1', [self::$pid, $rec, $event, $pk]);
            if (!$has) $values = [$pk => $rec] + $values;
            foreach ($values as $f => $v) {
                $i = $inst > 1 && $f !== $pk ? $inst : null;
                self::rows('DELETE FROM redcap_data WHERE project_id = ? AND record = ? AND event_id = ? AND field_name = ? AND ' . ($i === null ? 'instance IS NULL' : 'instance = ' . (int) $i),
                    [self::$pid, $rec, $event, $f]);
                foreach ((array) $v as $one) {
                    if ((string) $one === '') continue;
                    self::rows('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES (?, ?, ?, ?, ?, ' . ($i === null ? 'NULL' : (int) $i) . ')',
                        [self::$pid, $event, $rec, $f, (string) $one]);
                }
            }
            if ($group !== false) self::group($rec, $group, $event);
            if ($log) self::logRow($rec);
        }
        /** Many entries in one statement: [[record, event, instance, group or false, [field => value]], ...], one log row a record. */
        public static function bulk(array $entries, $log = true) {
            $pk = array_key_first(self::$dict); $has = []; $v = []; $l = []; $gr = [];
            $e = function ($x) { return $x === null ? 'NULL' : "'" . W::$db->real_escape_string((string) $x) . "'"; };
            foreach ($entries as list($rec, $ev, $inst, $g, $vals)) {
                if (!isset($has["$rec|$ev"])) { $has["$rec|$ev"] = 1; $v[] = '(' . self::$pid . ",$ev," . $e($rec) . ',' . $e($pk) . ',' . $e($rec) . ',NULL)'; }
                if ($g !== false && $g !== null && !isset($gr[(string) $rec])) { $gr[(string) $rec] = 1; $v[] = '(' . self::$pid . ",$ev," . $e($rec) . ",'__GROUPID__'," . $e($g) . ',NULL)'; }
                foreach ($vals as $f => $one) if ((string) $one !== '') $v[] = '(' . self::$pid . ",$ev," . $e($rec) . ',' . $e($f) . ',' . $e($one) . ',' . ($inst > 1 ? (int) $inst : 'NULL') . ')';
                if ($log) { self::$logId += 3; $l[] = '(' . self::$logId . ',' . self::$pid . ',' . $e($rec) . ",'UPDATE'," . date('YmdHis') . ",'redcap_data','')"; }
            }
            foreach (array_chunk($v, 5000) as $c) self::$db->query('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES ' . implode(',', $c));
            foreach (array_chunk($l, 5000) as $c) self::$db->query('INSERT INTO redcap_log_event (log_event_id, project_id, pk, event, ts, object_type, data_values) VALUES ' . implode(',', $c));
        }
        public static function group($rec, $gid, $event = 351) {
            self::rows("DELETE FROM redcap_data WHERE project_id = ? AND record = ? AND field_name = '__GROUPID__'", [self::$pid, (string) $rec]);
            if ($gid !== null && $gid !== '') self::rows("INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`) VALUES (?, ?, ?, '__GROUPID__', ?)", [self::$pid, $event, (string) $rec, (string) $gid]);
            self::logRow($rec, 'UPDATE', null, 'redcap_data', "redcap_data_access_group = ''");
        }
        public static function delete($rec) {
            self::rows('DELETE FROM redcap_data WHERE project_id = ? AND record = ?', [self::$pid, (string) $rec]);
            self::logRow($rec, 'DELETE');
        }
        public static function rename($old, $new) {
            self::rows('UPDATE redcap_data SET record = ? WHERE project_id = ? AND record = ?', [$new, self::$pid, $old]);
            self::rows("UPDATE redcap_data SET `value` = ? WHERE project_id = ? AND record = ? AND field_name = ?", [$new, self::$pid, $new, array_key_first(self::$dict)]);
            self::logRow($new, 'UPDATE', null, 'redcap_data', array_key_first(self::$dict) . " = '" . $new . "'");
        }
        /** The group id of the signed-in person, from their rights. */
        public static function groupOfUser() {
            if (self::$user === null || in_array(self::$user, self::$admins, true)) return null;
            $g = self::$rights[self::$user]['group_id'] ?? null;
            return ($g === '' || $g === null) ? null : (int) $g;
        }
    }
    /** What Schema::migrate() asks of a module. */
    class Conn2 { public function query($sql, $params = []) { return W::q($sql, $params); } public function log($m, $p = []) {} public function getSystemSetting($k) { return null; } public function setSystemSetting($k, $v) {} }

    class REDCap {
        public static function getData($p) {
            if (!is_array($p)) throw new \RuntimeException('array parameters only');
            $pid = (int) $p['project_id'];
            $fields = isset($p['fields']) ? array_values((array) $p['fields']) : array_keys(W::$dict);
            $t0 = microtime(true);
            $g = W::groupOfUser();
            $confine = ($g !== null && W::$confine) ? $g : null;
            $want = (isset($p['records']) && $p['records']) ? array_values(array_map('strval', (array) $p['records'])) : null;
            $chunks = $want === null ? [null] : array_chunk($want, 2000);
            $out = []; $groups = [];
            $ev = !empty($p['events']) ? array_map('intval', (array) $p['events']) : null;
            $forms = [];
            foreach ($fields as $f) $forms[$f] = W::$dict[$f]['form_name'] ?? '';
            $blank = array_fill_keys($fields, '');
            $dag = !empty($p['exportDataAccessGroups']);
            foreach ($chunks as $c) {
                $sql = 'SELECT record, event_id, field_name, `value`, instance FROM redcap_data WHERE project_id = ' . $pid;
                $in = [];
                if ($c !== null) $sql .= ' AND record IN (' . implode(',', array_map(function ($r) { return "'" . W::$db->real_escape_string($r) . "'"; }, $c)) . ')';
                $sql .= " AND field_name IN ('__GROUPID__'," . implode(',', array_map(function ($f) { return "'" . W::$db->real_escape_string($f) . "'"; }, $fields)) . ')';
                $res = W::$db->query($sql, MYSQLI_USE_RESULT);
                while ($r = $res->fetch_row()) {
                    list($rec, $e, $f, $v, $i) = $r;
                    if ($f === '__GROUPID__') { $groups[$rec] = $v; continue; }
                    if ($ev !== null && !in_array((int) $e, $ev, true)) continue;
                    $rep = W::$repeating[(int) $e] ?? null;
                    $bucket = null;
                    if ($rep !== null) $bucket = is_array($rep) ? (isset($rep[$forms[$f]]) ? $forms[$f] : null) : '';
                    $type = W::$dict[$f]['field_type'] ?? 'text';
                    if ($bucket !== null && $f !== array_key_first(W::$dict)) {
                        $inst = $i === null ? 1 : (int) $i;
                        if (!isset($out[$rec]['repeat_instances'][(int) $e][$bucket][$inst])) $out[$rec]['repeat_instances'][(int) $e][$bucket][$inst] = $blank;
                        if ($type === 'checkbox') $out[$rec]['repeat_instances'][(int) $e][$bucket][$inst][$f] = [$v => '1'] + (array) ($out[$rec]['repeat_instances'][(int) $e][$bucket][$inst][$f] ?: []);
                        else $out[$rec]['repeat_instances'][(int) $e][$bucket][$inst][$f] = $v;
                    } else {
                        if (!isset($out[$rec][(int) $e])) $out[$rec][(int) $e] = $blank;
                        if ($type === 'checkbox') $out[$rec][(int) $e][$f] = [$v => '1'] + (array) ($out[$rec][(int) $e][$f] ?: []);
                        else $out[$rec][(int) $e][$f] = $v;
                    }
                }
                $res->free();
            }
            if ($want !== null) $flip = array_flip($want);
            foreach ($out as $rec => $node) {
                // the records asked for are matched as PHP keys, as REDCap does
                if ($want !== null && !isset($flip[$rec])) { unset($out[$rec]); continue; }
                $gid = isset($groups[$rec]) ? (int) $groups[$rec] : null;
                if ($confine !== null && $gid !== $confine) { unset($out[$rec]); continue; }
                if ($dag && ($g === null || W::$groupColumn)) {
                    $name = $gid !== null ? (W::$groups[$gid] ?? '') : '';
                    foreach ($node as $k => $row) {
                        if ($k !== 'repeat_instances') { $out[$rec][$k]['redcap_data_access_group'] = $name; continue; }
                        foreach ($row as $e => $byF) foreach ($byF as $fo => $byI) foreach ($byI as $i => $_) $out[$rec]['repeat_instances'][$e][$fo][$i]['redcap_data_access_group'] = $name;
                    }
                }
            }
            if (!empty($p['filterLogic'])) {
                preg_match_all("/(lower\\()?\\[([a-z0-9_]+)\\]\\)? = (?:'([^']*)'|(-?[0-9.]+))/", $p['filterLogic'], $mm, PREG_SET_ORDER);
                foreach ($out as $rec => $node) {
                    $hit = false;
                    foreach ($node as $k => $row) {
                        if ($k === 'repeat_instances') continue;
                        $ok = true;
                        foreach ($mm as $c) {
                            $s = isset($row[$c[2]]) ? (string) $row[$c[2]] : '';
                            $w = isset($c[4]) && $c[4] !== '' ? $c[4] : $c[3];
                            $ok = $ok && ($c[1] !== '' ? strtolower($s) === $w : (is_numeric($w) && is_numeric($s) ? (float) $s == (float) $w : $s === $w));
                        }
                        if ($ok) { $hit = true; break; }
                    }
                    if (!$hit) unset($out[$rec]);
                }
            }
            W::$getData[] = ['records' => $want === null ? null : count($want), 'fields' => count($fields), 'ms' => (microtime(true) - $t0) * 1000, 'back' => count($out), 'filter' => !empty($p['filterLogic'])];
            return $out;
        }
        public static function saveData($pid, $format = 'array', $data = [], $o = 'normal') { return ['errors' => [], 'ids' => array_keys($data)]; }
        public static function getDataDictionary($pid, $f = 'array') { return W::$dict; }
        public static function getRepeatingFormsEvents($pid = null) { return W::$repeating ?: null; }
        public static function getEventNames($unique = false, $assoc = false, $id = null) {
            if ($id !== null) return W::$events[$id] ?? false;
            return W::$events;
        }
        public static function getInstrumentEventMappings($pid = null) {
            if (W::$eventForms === null) return null;
            $o = [];
            foreach (W::$eventForms as $e => $fs) foreach ($fs as $f) $o[] = ['arm_num' => 1, 'unique_event_name' => W::$events[$e], 'form' => $f];
            return $o;
        }
        public static function getInstrumentNames() { $o = []; foreach (W::$dict as $m) $o[$m['form_name']] = $m['form_name']; return $o; }
        public static function isLongitudinal() { return W::$longitudinal; }
        public static function getGroupNames($unique = false, $g = null) { return $g === null ? W::$groups : (W::$groups[(int) $g] ?? ''); }
        public static function getRecordIdField() { return array_key_first(W::$dict); }
        public static function getUserRights($u = null) {
            if (W::$rightsThrow) throw new \RuntimeException('rights unreadable');
            $o = [];
            foreach (W::$rights as $n => $r) if ($u === null || strtolower($u) === strtolower($n)) $o[strtolower($n)] = $r;
            return $o;
        }
        public static function isRepeatingForm($e, $f) { return isset(W::$repeating[$e][$f]); }
    }
    class Project {
        public $project; public $longitudinal; public $eventsForms; public $forms = []; public $surveys = []; public $eventInfo = [];
        public function __construct($pid = null) {
            $this->project = ['missing_data_codes' => W::$codes, 'double_data_entry' => W::$doubleEntry ? '1' : '0'];
            $this->longitudinal = W::$longitudinal;
            $all = array_values(array_unique(array_map(function ($m) { return $m['form_name']; }, W::$dict)));
            $this->eventsForms = [];
            foreach (W::$events as $e => $_) { $this->eventsForms[$e] = W::$eventForms[$e] ?? $all; $this->eventInfo[$e] = ['arm_num' => 1, 'arm_id' => 1, 'name' => $e, 'day_offset' => 0]; }
            $sid = 40;
            foreach ($all as $f) {
                $this->forms[$f] = ['survey_id' => null];
                if (isset(W::$surveys[$f])) { $sid++; $this->forms[$f]['survey_id'] = $sid; $this->surveys[$sid] = W::$surveys[$f] + ['form_name' => $f]; }
            }
        }
        public function getUniqueEventNames() { return W::$events; }
        public function getUniqueGroupNames() { return W::$groups; }
        public function getRepeatingFormsEvents() { return W::$repeating; }
        public function isRepeatingEvent($e) { return isset(W::$repeating[$e]) && !is_array(W::$repeating[$e]); }
    }

    require_once __DIR__ . '/support/raw_rights.php';
    require_once __DIR__ . '/../UniversalValidator.php';
    foreach (['ModuleDb', 'Schema'] as $c) { $f = __DIR__ . '/../php/Scan/' . $c . '.php'; if (is_file($f)) require_once $f; }
    require_once __DIR__ . '/../php/Scan/ScanDb.php';

    function fld($form, $ann = '', $val = '', $type = 'text', array $more = []) {
        return $more + ['field_name' => '', 'field_type' => $type, 'form_name' => $form, 'field_label' => '', 'field_annotation' => $ann,
            'text_validation_type_or_show_slider_number' => $val, 'identifier' => '', 'select_choices_or_calculations' => '', 'section_header' => '', 'branching_logic' => ''];
    }
    function module(array $settings = []) {
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectSettings = $settings + ['log-values' => 'raw'];
        return $m;
    }
    /** One unique-check as the page or a hand-made request sends it. */
    function ask($m, $field, array $values, $record, $instrument, array $o = []) {
        $auth = !array_key_exists('anon', $o);
        $payload = ['field' => $field, 'values' => $values] + ($o['payload'] ?? []);
        $g = W::groupOfUser();
        return $m->redcap_module_ajax($o['action'] ?? 'unique-check', $payload, W::$pid, $record, $instrument, $o['event'] ?? 351, $o['instance'] ?? 1,
            $o['hash'] ?? null, null, null, '', '', $auth ? W::$user : null, array_key_exists('group', $o) ? $o['group'] : $g);
    }
    /** What REDCap hands a hook as "group_id": the group the RECORD is in (UV_HOOK_GROUP=person: the person's, as the module's own suites do). */
    function hookGroup($record) {
        if (getenv('UV_HOOK_GROUP') === 'person') return W::groupOfUser();
        $g = $record === null ? [] : W::rows("SELECT `value` FROM redcap_data WHERE project_id = ? AND record = ? AND field_name = '__GROUPID__' LIMIT 1", [W::$pid, (string) $record]);
        return $g ? (int) $g[0][0] : null;
    }
    /** The page's configuration, or null when nothing was put on it. */
    function page($m, $record, $instrument, $context = 'form', $event = 351, $instance = 1) {
        ob_start();
        if ($context === 'form') $m->redcap_data_entry_form_top(W::$pid, $record, $instrument, $event, hookGroup($record), $instance);
        else $m->redcap_survey_page_top(W::$pid, $record, $instrument, $event, null, 'HASH', 1, $instance);
        $h = ob_get_clean();
        $GLOBALS['__html'] = $h;
        return preg_match('#id="inspire-validator-config">(.*?)</script>#s', $h, $x) ? json_decode($x[1], true) : null;
    }
    function saved($m, $record, $instrument, $event = 351, $instance = 1, $hash = null) {
        $m->logCalls = [];
        $m->redcap_save_record(W::$pid, (string) $record, $instrument, $event, hookGroup($record), $hash, $hash ? 1 : null, $instance);
        return $m->logCalls;
    }
    /** The findings of one save: field => reason, and the rule problems under '!'. */
    function findings(array $log) {
        $o = [];
        foreach ($log as $c) {
            if ($c[0] === 'invalid-id-saved') $o[$c[1]['field'] ?? '?'] = ($c[1]['reason'] ?? '?');
            elseif (strpos($c[0], 'uv') === 0 && $c[0] !== 'uv-lookup-index') $o['!' . $c[0]][] = $c[1]['problem'] ?? ($c[1]['why'] ?? ($c[1]['detail'] ?? json_encode($c[1])));
        }
        return $o;
    }
}
