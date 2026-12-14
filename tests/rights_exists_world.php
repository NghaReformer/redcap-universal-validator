<?php
/**
 * rights_exists_world.php - a small REDCap for the @UVEXISTS rights tests.
 *
 * Not a suite. It stands in for REDCap and the External Modules framework so
 * the whole module runs as one person would meet it: the page hook, the AJAX
 * endpoint, the save hook, the notice on the next page, the scan.
 *
 * What differs from the stubs of the other suites:
 *   - every hook is given the group of the RECORD, which is what REDCap
 *     documents for its "group_id" ("the data access group to which this
 *     record has been assigned"), never the group of the person;
 *   - reads may be confined to the person's group, with or without the group
 *     column (REDCap documents neither), see W::$confine and W::$column;
 *   - the store is a list of data rows, or a MySQL server (W::useDb), so one
 *     set of checks runs on both.
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        public $PREFIX = 'universal_validator';
        public $logCalls = [];
        public $rateBuckets = [];
        public $lastInsertId = 0;
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        private function pidOr($pid) { return ($pid !== null && $pid !== '') ? (int) $pid : (int) \W::$pid; }
        public function getSubSettings($k, $pid = null) { return \W::$p[$this->pidOr($pid)]['sub'][$k] ?? []; }
        public function getProjectSetting($k, $pid = null) { return \W::$p[$this->pidOr($pid)]['set'][$k] ?? null; }
        public function getSystemSetting($k) { return \W::$system[$k] ?? null; }
        public function setSystemSetting($k, $v) { \W::$system[$k] = $v; }
        public function getProjectId() { return \W::$pid; }
        public function isModuleEnabled($prefix, $pid = null) { return $prefix === $this->PREFIX && !empty(\W::$p[(int) $pid]['module']); }
        public function getProjectStatus($pid = null) { return isset(\W::$p[(int) $pid]) ? (\W::$p[(int) $pid]['status'] ?? 'DEV') : null; }
        public function getUrl($p) { return \W::$base . $p; }
        public function log($m, $p = []) {
            $this->logCalls[] = [$m, $p];
            \W::$log[] = [$m, $p];
            return count($this->logCalls);
        }
        public function initializeJavascriptModuleObject() { return \W::$jsmo; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.UVX.UniversalValidator'; }
        public function query($sql, $params = []) { return \W::query($this, $sql, $params); }
        public function getProjectsWithModuleEnabled() { return array_keys(array_filter(\W::$p, function ($p) { return !empty($p['module']); })); }
        public function getUser() { return \W::$user === null ? null : new TestUser(\W::$user); }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights($pid = null) {
            return $this->isSuperUser() || !empty(\W::rightsRow($this->n, $pid === null ? \W::$pid : $pid)['design']);
        }
        public function isSuperUser() { return in_array($this->n, \W::$admins, true); }
        public function getRights($pid = null) {
            $pid = $pid === null ? \W::$pid : (int) $pid;
            if (!empty(\W::$rightsThrow)) throw new \RuntimeException('the rights table could not be read');
            $r = \W::rightsRow($this->n, $pid);
            if (getenv('UV_RIGHTS') === 'array' || $r === null) return $r;
            // What REDCap 17.0.6 gives here is the stored row: form levels are one text, and a name with a capital finds nobody.
            if (strtolower($this->n) !== $this->n) return null;
            $raw = array_diff_key($r, ['forms' => 1, 'forms_export' => 1]);
            $text = function ($list) { $o = ''; foreach ((array) $list as $f => $l) $o .= "[$f,$l]"; return $o; };
            return $raw + ['data_entry' => $text($r['forms'] ?? []), 'data_export_instruments' => $text($r['forms_export'] ?? []), 'data_export_tool' => '0'];
        }
    }
}

namespace {
    error_reporting(E_ALL);
    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.save_path', sys_get_temp_dir());

    /** The world: projects, people, rows, and what REDCap does with them. */
    final class W {
        /** pid => dict, events (id => unique name), forms (event => forms) or null, repeats, groups (id => unique name), missing, set, sub, module, deleted */
        public static $p = [];
        public static $pid = 149;
        public static $user = null;
        public static $admins = [];
        /** pid => username => rights row */
        public static $rights = [];
        public static $rightsThrow = false;
        public static $system = [];
        /** reads confined to the person's group; the group column given to a person in a group */
        public static $confine = false;
        public static $column = true;
        public static $noTable = false;
        /** 'off' (the field is read from the data table), 'fake' (a stand-in names the records), 'real' (W::useDb) */
        public static $index = 'off';
        public static $locked = [];          // "pid|record|event|form|instance"
        public static $lockedRecords = [];   // "pid|record"
        public static $refused = [];         // field => why REDCap refuses a save that holds it
        public static $completed = [];       // "pid|form|event|record|instance"
        public static $log = [];
        public static $saves = [];
        public static $reads = [];
        public static $fieldRows = null;     // the number of rows a field is said to have, instead of its own
        public static $queries = 0;
        public static $base = '/';
        public static $jsmo = '<script></script>';
        /** pid => record => list of [event, field, value, instance or null] */
        public static $rows = [];
        /** @var mysqli|null */
        public static $db = null;
        public static $logRows = true;
        /** @var bool on a MySQL server: ask the server's own lock tables (useDb with $locks) and not $locked */
        public static $realLocks = false;

        public static function reset() {
            self::$p = self::$rights = self::$admins = self::$system = self::$rows = [];
            self::$locked = self::$lockedRecords = self::$completed = self::$refused = [];
            self::$user = null;
            self::$rightsThrow = self::$confine = self::$noTable = false;
            self::$column = true;
            self::$index = 'off';
            self::forget();
        }
        public static function forget() { self::$log = self::$saves = self::$reads = []; self::$queries = 0; self::$sqlMs = 0.0; }
        /** Work on a MySQL server: $c is a connection whose database is this run's own. */
        public static function useDb($c) {
            self::$db = $c;
            foreach (array_reverse(\INSPIRE\UniversalValidator\Scan\Schema::tables()) as $t) $c->query("DROP TABLE IF EXISTS $t");
            foreach (['redcap_projects', 'redcap_data', 'redcap_log_event', 'redcap_metadata'] as $t) $c->query("DROP TABLE IF EXISTS $t");
            $c->query('CREATE TABLE redcap_projects (project_id INT PRIMARY KEY, log_event_table VARCHAR(64), data_table VARCHAR(64), date_deleted DATETIME NULL) ENGINE=InnoDB');
            // The keys REDCap gives its tables (tests/mysql/support/fixture.php).
            $c->query('CREATE TABLE redcap_data (project_id INT NOT NULL, event_id INT NOT NULL, record VARCHAR(100) NOT NULL, field_name VARCHAR(100) NOT NULL, `value` TEXT NULL, instance INT NULL,
                KEY event_id_instance (event_id, instance), KEY proj_record_field (project_id, record, field_name), KEY project_field (project_id, field_name)) ENGINE=InnoDB');
            $c->query('CREATE TABLE redcap_log_event (log_event_id BIGINT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, ts BIGINT NULL, user VARCHAR(191), event VARCHAR(32), object_type VARCHAR(128),
                pk VARCHAR(191), event_id INT, data_values MEDIUMTEXT, description TEXT, KEY project_log (project_id, log_event_id), KEY ts (ts)) ENGINE=InnoDB');
            $c->query('CREATE TABLE redcap_metadata (project_id INT NOT NULL, field_name VARCHAR(100) NOT NULL, field_order FLOAT NULL, misc TEXT NULL, PRIMARY KEY (project_id, field_name)) ENGINE=InnoDB');
            $mod = new class { public function query($sql, $p = []) { return W::raw($sql, $p); } };
            $r = \INSPIRE\UniversalValidator\Scan\Schema::migrate($mod);
            if ($r['ok'] !== true) throw new \RuntimeException('the module tables could not be made: ' . json_encode($r));
        }
        public static function raw($sql, $p = []) { return self::dbQuery($sql, $p); }
        /** The rows a project needs beside its data: its tables and its fields. */
        public static function addProject($pid) {
            self::$db->query("INSERT INTO redcap_projects VALUES ($pid, 'redcap_log_event', 'redcap_data', NULL)");
            $i = 0;
            foreach (self::$p[$pid]['dict'] as $f => $m) {
                $st = self::$db->prepare('INSERT INTO redcap_metadata VALUES (?, ?, ?, ?)');
                $i++;
                $st->bind_param('isis', $pid, $f, $i, $m['field_annotation']);
                $st->execute();
            }
        }

        public static function rightsRow($user, $pid) {
            return self::$rights[(int) $pid][strtolower((string) $user)] ?? null;
        }
        public static function groupOfUser($pid) {
            if (self::$user === null || in_array(self::$user, self::$admins, true)) return null;
            $r = self::rightsRow(self::$user, $pid);
            return isset($r['group_id']) && $r['group_id'] !== '' ? (int) $r['group_id'] : null;
        }

        // -- the store -----------------------------------------------------------
        public static function put($pid, $rec, $event, array $values, $inst = null) {
            $rec = (string) $rec;
            $inst = ($inst === null || (int) $inst === 1) ? null : (int) $inst;
            if (self::$db) self::$db->begin_transaction();   // one commit a save, as REDCap does it
            foreach ($values as $f => $v) {
                $boxes = is_array($v) ? $v : null;
                self::cut($pid, $rec, $event, $f, $inst);
                foreach ($boxes === null ? [(string) $v] : array_map('strval', array_keys(array_filter($boxes))) as $one) {
                    if ($one === '') continue;
                    if (self::$db) {
                        $st = self::$db->prepare('INSERT INTO redcap_data (project_id, event_id, record, field_name, `value`, instance) VALUES (?, ?, ?, ?, ?, ?)');
                        $st->bind_param('iisssi', $pid, $event, $rec, $f, $one, $inst);
                        $st->execute();
                    } else {
                        self::$rows[(int) $pid][$rec][] = [(int) $event, (string) $f, $one, $inst];
                    }
                }
            }
            if (self::$db && self::$logRows) self::logSave($pid, $rec, $event, $values);
            if (self::$db) self::$db->commit();
        }
        public static function logSave($pid, $rec, $event, array $values, $kind = 'UPDATE') {
            $text = [];
            foreach ($values as $f => $v) $text[] = $f . " = '" . (is_array($v) ? json_encode($v) : $v) . "'";
            $vals = implode(",\n", $text);
            $ts = (int) date('YmdHis');
            $st = self::$db->prepare("INSERT INTO redcap_log_event (project_id, ts, user, event, object_type, pk, event_id, data_values, description)
                VALUES (?, ?, 'x', ?, 'redcap_data', ?, ?, ?, 'Update record')");
            $st->bind_param('iissis', $pid, $ts, $kind, $rec, $event, $vals);
            $st->execute();
        }
        private static function cut($pid, $rec, $event, $f, $inst) {
            if (self::$db) {
                $st = self::$db->prepare('DELETE FROM redcap_data WHERE project_id = ? AND event_id = ? AND record = ? AND field_name = ? AND instance <=> ?');
                $st->bind_param('iissi', $pid, $event, $rec, $f, $inst);
                $st->execute();
                return;
            }
            foreach (self::$rows[(int) $pid][$rec] ?? [] as $i => $r) {
                if ($r[0] === (int) $event && $r[1] === (string) $f && $r[3] === $inst) unset(self::$rows[(int) $pid][$rec][$i]);
            }
        }
        public static function drop($pid, $rec) {
            if (self::$db) {
                $st = self::$db->prepare('DELETE FROM redcap_data WHERE project_id = ? AND record = ?');
                $st->bind_param('is', $pid, $rec);
                $st->execute();
                self::logSave($pid, (string) $rec, 0, [], 'DELETE');
                return;
            }
            unset(self::$rows[(int) $pid][(string) $rec]);
        }
        /** Put $rec in group $gid (null: none). */
        public static function group($pid, $rec, $gid) {
            $events = array_keys(self::$p[$pid]['events']);
            foreach ($events as $e) self::put($pid, $rec, $e, ['__GROUPID__' => $gid === null ? '' : (string) $gid]);
        }
        /** What the record holds in $field now, "" for nothing. */
        public static function val($pid, $rec, $event, $field, $inst = null) {
            $inst = ($inst === null || (int) $inst === 1) ? null : (int) $inst;
            foreach (self::rowsOf($pid, [(string) $rec], [(string) $field]) as $r) {
                if ((int) $r[1] === (int) $event && ($r[4] === null ? null : (int) $r[4]) === $inst) return (string) $r[3];
            }
            return '';
        }
        public static function groupOfRecord($pid, $rec) {
            foreach (self::rowsOf($pid, [(string) $rec], ['__GROUPID__']) as $r) return (int) $r[3];
            return null;
        }
        /** [record, event, field, value, instance] of the records (null: all) and fields named. */
        public static function rowsOf($pid, ?array $records, array $fields) {
            $out = [];
            if (self::$db) {
                $sql = 'SELECT record, event_id, field_name, `value`, instance FROM redcap_data WHERE project_id = ' . (int) $pid;
                if ($records !== null) {
                    if (!$records) return [];
                    $sql .= ' AND record IN (' . implode(',', array_map([self::class, 'quote'], $records)) . ')';
                }
                $sql .= ' AND field_name IN (' . implode(',', array_map([self::class, 'quote'], $fields)) . ')';
                $q = self::$db->query($sql);
                while ($r = $q->fetch_row()) $out[] = $r;
                return $out;
            }
            $want = array_flip(array_map('strval', $fields));
            foreach ($records === null ? array_keys(self::$rows[(int) $pid] ?? []) : $records as $rec) {
                foreach (self::$rows[(int) $pid][(string) $rec] ?? [] as $r) {
                    if (isset($want[$r[1]])) $out[] = [(string) $rec, (string) $r[0], $r[1], $r[2], $r[3]];
                }
            }
            return $out;
        }
        public static function quote($v) { return "'" . self::$db->real_escape_string((string) $v) . "'"; }

        // -- SQL the module writes by hand -----------------------------------------
        public static function query($m, $sql, array $params) {
            self::$queries++;
            if (preg_match('/FROM redcap_(data|log_event)\b/', $sql) && self::$noTable) return false;
            if (!self::$db && strpos($sql, 'SELECT data_table FROM redcap_projects') !== false) return self::$noTable ? [] : [['redcap_data']];
            if (strpos($sql, 'SELECT date_deleted FROM redcap_projects') !== false) {
                return isset(self::$p[(int) $params[0]]) ? [[self::$p[(int) $params[0]]['deleted'] ?? null]] : [];
            }
            if (self::$db && self::$realLocks && strpos($sql, 'redcap_locking_') !== false) return self::dbQuery($sql, $params);
            // Every lock of one record, as the write of returned values asks (entryLocks).
            if (strpos($sql, 'SELECT event_id, form_name, instance FROM redcap_locking_data') !== false) {
                $of = $params[0] . '|' . $params[1] . '|';
                return array_values(array_map(function ($l) use ($of) { return explode('|', substr($l, strlen($of))); },
                    array_filter(self::$locked, function ($l) use ($of) { return strpos($l, $of) === 0; })));
            }
            if (strpos($sql, 'SELECT e.event_id FROM redcap_locking_records') !== false) {
                return in_array($params[0] . '|' . $params[1], self::$lockedRecords, true)
                    ? array_map(function ($e) { return [$e]; }, array_keys(self::$p[(int) $params[0]]['events'])) : [];
            }
            if (strpos($sql, 'FROM redcap_locking_data') !== false) return in_array(implode('|', $params), self::$locked, true) ? [[1]] : [];
            if (strpos($sql, 'FROM redcap_locking_records') !== false) return in_array($params[0] . '|' . $params[1], self::$lockedRecords, true) ? [[1]] : [];
            if (strpos($sql, 'FROM redcap_surveys s') !== false) return in_array(implode('|', $params), self::$completed, true) ? [[1]] : [];
            if (self::$db) return self::dbQuery($sql, $params);
            if (strpos($sql, 'SELECT LAST_INSERT_ID()') !== false) return [[$m->lastInsertId]];
            if (strpos($sql, 'SELECT ROW_COUNT()') !== false) return [[1]];
            if (strpos($sql, 'uv_rate_bucket') !== false && strpos(ltrim($sql), 'INSERT') === 0) {
                $k = 'b' . (int) $params[0] . '|' . (int) $params[1];
                self::$system[$k] = (self::$system[$k] ?? 0) + 1;
                $m->lastInsertId = self::$system[$k];
                return [];
            }
            if (strpos($sql, 'FROM redcap_data') === false) return [];
            if (strpos($sql, 'SELECT COUNT(*) FROM (SELECT 1') !== false) {
                return [[self::$fieldRows !== null ? self::$fieldRows : count(self::rowsOf($params[0], null, [$params[1]]))]];
            }
            if (strpos($sql, 'record IN (') !== false) {
                preg_match('/record IN \(([?, ]*)\) AND field_name IN \(([?, ]*)\)/', $sql, $mm);
                $nr = substr_count($mm[1], '?');
                $nf = substr_count($mm[2], '?');
                // REDCap's data table matches record names by its collation: letter case is ignored.
                $want = array_flip(array_map('strtolower', array_map('strval', array_slice($params, 1, $nr))));
                $recs = [];
                foreach (array_keys(self::$rows[(int) $params[0]] ?? []) as $rec) if (isset($want[strtolower((string) $rec)])) $recs[] = (string) $rec;
                $rows = self::rowsOf($params[0], $recs, array_slice($params, 1 + $nr, $nf));
                if (strpos($sql, 'AND event_id = ?') !== false) {
                    $e = (int) end($params);
                    $rows = array_values(array_filter($rows, function ($r) use ($e) { return (int) $r[1] === $e; }));
                }
                if (strpos($sql, 'SELECT record, event_id') !== false) return $rows;
                return array_map(function ($r) { return [$r[0], $r[2], $r[3]]; }, $rows);
            }
            $rows = self::rowsOf($params[0], null, [$params[1]]);
            if (strpos($sql, 'AND event_id = ?') !== false) {
                $e = (int) $params[2];
                $rows = array_values(array_filter($rows, function ($r) use ($e) { return (int) $r[1] === $e; }));
            }
            $byEvent = strpos($sql, 'SELECT record, event_id') !== false;
            return array_map(function ($r) use ($byEvent) { return $byEvent ? [$r[0], $r[1], $r[3]] : [$r[0], $r[2], $r[3]]; }, $rows);
        }
        /** @var array|null statements kept while a test looks at them */
        public static $sql = null;
        private static function dbQuery($sql, array $params) {
            $t0 = microtime(true);
            try { return self::dbRun($sql, $params); }
            finally {
                $ms = (microtime(true) - $t0) * 1000;
                self::$sqlMs += $ms;
                if (self::$sql !== null) self::$sql[] = [$ms, trim(preg_replace('/\\s+/', ' ', substr($sql, 0, 160)))];
            }
        }
        /** Milliseconds the server took for the statements since the last forget(). */
        public static $sqlMs = 0.0;
        private static function dbRun($sql, array $params) {
            if (!$params) {
                $r = self::$db->query($sql);
                return $r === true ? true : $r;
            }
            $st = self::$db->prepare($sql);
            $t = '';
            $vals = [];
            foreach ($params as $v) { $t .= is_int($v) ? 'i' : 's'; $vals[] = is_bool($v) ? (int) $v : $v; }
            $st->bind_param($t, ...$vals);
            $st->execute();
            $r = $st->get_result();
            return $r === false ? true : $r;
        }

        // -- one request a person makes ---------------------------------------------
        public static function module() {
            $m = new \INSPIRE\UniversalValidator\UniversalValidator();
            if (self::$index === 'fake') uvx_fake_index($m);
            return $m;
        }
        /** The page hook's HTML of a data-entry form (or a survey page when $hash is given). */
        public static function page($rec, $form, $event = 351, $inst = 1, $hash = null) {
            $m = self::module();
            $g = self::groupOfRecord(self::$pid, $rec);
            ob_start();
            if ($hash === null) {
                $m->redcap_every_page_top(self::$pid);
                $m->redcap_data_entry_form_top(self::$pid, $rec, $form, $event, $g, $inst);
            } else {
                $m->redcap_survey_page_top(self::$pid, $rec, $form, $event, $g, $hash, 1, $inst);
            }
            return ob_get_clean();
        }
        public static function config($html) {
            preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
            return json_decode($mm[1] ?? 'null', true);
        }
        /** exists-check as the page sends it. $group: what the framework passes for "group_id". */
        public static function ask($field, array $values, $rec, $form, $event = 351, $inst = 1, $hash = null, array $more = [], $group = 'record') {
            $g = $group === 'record' ? self::groupOfRecord(self::$pid, $rec) : ($group === 'person' ? self::groupOfUser(self::$pid) : $group);
            return self::module()->redcap_module_ajax('exists-check', ['field' => $field, 'values' => $values] + $more,
                self::$pid, $rec, $form, $event, $inst, $hash, null, null, '', '', self::$user, $g);
        }
        /** A form save: REDCap stores the values, then runs the hook with the record's group. Returns the module. */
        public static function save($rec, $form, array $values, $event = 351, $inst = 1, $hash = null) {
            $repeats = self::$p[self::$pid]['repeats'][$event] ?? null;
            $asInst = ($repeats === 'WHOLE' || (is_array($repeats) && isset($repeats[$form]))) ? $inst : null;
            self::put(self::$pid, $rec, $event, $values + [$form . '_complete' => '2'], $asInst);
            $m = self::module();
            // UV_HOOK_GROUP=person: the hook gets the person's group instead, as the
            // other suites pass it, to tell apart what comes from the record's.
            $g = getenv('UV_HOOK_GROUP') === 'person' ? self::groupOfUser(self::$pid) : self::groupOfRecord(self::$pid, $rec);
            $m->redcap_save_record(self::$pid, $rec, $form, $event, $g, $hash, $hash === null ? null : 1, $inst);
            return $m;
        }
        /** What the next page tells the person after a save. */
        public static function notice() {
            ob_start();
            self::module()->redcap_every_page_top(self::$pid);
            return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<li>', ' | ', ob_get_clean())))));
        }
        /** "field reason" of what the scan finds for the person, and "field: why" of what it could not judge. */
        public static function scan(array $opts = []) {
            $m = self::module();
            $scope = \INSPIRE\UniversalValidator\ScanPageView::scanScope($m, self::$pid);
            if (!$scope['ok']) return ['refused' => $scope['why']];
            $r = $m->scanProject(self::$pid, $scope['dag'], 200, null, $opts + ['valueCeiling' => 'raw']);
            $out = ['status' => $r['status'], 'found' => [], 'not judged' => []];
            foreach ($r['violations'] as $v) $out['found'][] = $v['record'] . ' ' . $v['field'] . ' ' . ($v['reason'] ?? '');
            foreach ($r['unconfigurable'] as $u) $out['not judged'][] = implode(',', (array) ($u['fields'] ?? [])) . ': ' . ($u['why'] ?? json_encode($u));
            return $out;
        }
        public static function logged($type) {
            return array_values(array_map(function ($c) { return $c[1]; }, array_filter(self::$log, function ($c) use ($type) { return $c[0] === $type; })));
        }
    }

    class REDCap {
        public static function getData($p) {
            $pid = (int) ($p['project_id'] ?? W::$pid);
            W::$reads[] = $p;
            $proj = W::$p[$pid] ?? null;
            if ($proj === null) throw new \RuntimeException('no such project');
            $dict = $proj['dict'];
            $fields = isset($p['fields']) ? array_map('strval', $p['fields']) : array_keys($dict);
            $recs = !empty($p['records']) ? array_map('strval', $p['records']) : null;
            $rows = W::rowsOf($pid, $recs, array_merge($fields, ['__GROUPID__', array_key_first($dict)]));
            $group = W::groupOfUser($pid);
            $blank = [];
            foreach ($fields as $f) {
                if (!isset($dict[$f]) && !preg_match('/_complete$/', $f)) continue;
                $blank[$f] = '';
                if (($dict[$f]['field_type'] ?? '') === 'checkbox') $blank[$f] = array_fill_keys(self::codes($dict[$f]), '0');
            }
            $node = [];
            $dag = [];
            foreach ($rows as $r) {
                list($rec, $e, $f, $v, $i) = $r;
                if ($recs !== null && !in_array($rec, $recs, true)) continue;   // REDCap finds a record by its exact name
                if ($f === '__GROUPID__') { $dag[$rec] = (int) $v; $node[$rec] = $node[$rec] ?? []; continue; }
                $form = $dict[$f]['form_name'] ?? preg_replace('/_complete$/', '', $f);
                $rep = $proj['repeats'][(int) $e] ?? null;
                $bucket = $rep === 'WHOLE' ? '' : (is_array($rep) && isset($rep[$form]) ? $form : null);
                if ($bucket === null) {
                    if (!isset($node[$rec][$e])) $node[$rec][$e] = $blank;
                    $to = &$node[$rec][$e];
                } else {
                    $n = $i === null ? 1 : (int) $i;
                    if (!isset($node[$rec]['repeat_instances'][$e][$bucket][$n])) $node[$rec]['repeat_instances'][$e][$bucket][$n] = $blank;
                    $to = &$node[$rec]['repeat_instances'][$e][$bucket][$n];
                }
                if (array_key_exists($f, $blank)) {
                    if (is_array($to[$f])) $to[$f][$v] = '1';
                    else $to[$f] = $v;
                }
                unset($to);
            }
            $events = !empty($p['events']) ? array_map('strval', $p['events']) : null;
            $out = [];
            foreach ($node as $rec => $n) {
                $rec = (string) $rec;
                if (W::$confine && $group !== null && ($dag[$rec] ?? null) !== $group) continue;
                if ($events !== null) {
                    $keep = [];
                    foreach ($n as $k => $v) {
                        if ($k === 'repeat_instances') {
                            foreach ($v as $e => $b) if (in_array((string) $e, $events, true)) $keep['repeat_instances'][$e] = $b;
                        } elseif (in_array((string) $k, $events, true)) {
                            $keep[$k] = $v;
                        }
                    }
                    $n = $keep;
                }
                if (!$n) continue;
                if (!empty($p['filterLogic']) && !self::passes($p['filterLogic'], $n)) continue;
                if (!empty($p['exportDataAccessGroups']) && ($group === null || W::$column)) {
                    $name = isset($dag[$rec]) ? ($proj['groups'][$dag[$rec]] ?? '') : '';
                    foreach ($n as $k => $v) {
                        if ($k !== 'repeat_instances') { $n[$k]['redcap_data_access_group'] = $name; continue; }
                        foreach ($v as $e => $b) foreach ($b as $bk => $is) foreach ($is as $ii => $_) $n[$k][$e][$bk][$ii]['redcap_data_access_group'] = $name;
                    }
                }
                $out[$rec] = $n;
            }
            return $out;
        }
        private static function passes($logic, array $node) {
            preg_match_all("/(lower\\()?\\[([a-z0-9_]+)\\]\\)? = (?:'([^']*)'|(-?[0-9.]+))/", $logic, $mm, PREG_SET_ORDER);
            $rows = [];
            foreach ($node as $k => $row) {
                if ($k !== 'repeat_instances') { $rows[] = $row; continue; }
                foreach ($row as $b) foreach ($b as $is) foreach ($is as $r) $rows[] = $r;
            }
            foreach ($rows as $row) {
                $ok = true;
                foreach ($mm as $c) {
                    $s = isset($row[$c[2]]) && !is_array($row[$c[2]]) ? (string) $row[$c[2]] : '';
                    if (isset($c[4]) && $c[4] !== '') $ok = $ok && is_numeric(trim($s)) && (float) $s == (float) $c[4];
                    else $ok = $ok && ($c[1] !== '' ? strtolower($s) === $c[3] : $s === $c[3]);
                }
                if ($ok) return true;
            }
            return false;
        }
        public static function codes(array $meta) {
            $out = [];
            foreach (explode('|', (string) ($meta['select_choices_or_calculations'] ?? '')) as $c) {
                $x = trim(explode(',', $c, 2)[0]);
                if ($x !== '') $out[] = $x;
            }
            return $out;
        }
        public static function saveData($pid, $format = 'array', $data = [], $overwrite = 'normal') {
            W::$saves[] = ['pid' => (int) $pid, 'user' => W::$user, 'data' => $data];
            // REDCap refuses the whole save when one field of it is on a locked form.
            foreach ($data as $rec => $nodes) {
                if (in_array($pid . '|' . $rec, W::$lockedRecords, true)) return ['errors' => ['the record is locked'], 'ids' => [], 'item_count' => 0];
                $cells = [];   // [event, instance, field]
                foreach ($nodes as $evt => $row) {
                    if ($evt === 'repeat_instances') {
                        foreach ($row as $e => $b) foreach ($b as $is) foreach ($is as $i => $vals) foreach ($vals as $f => $_) $cells[] = [$e, $i, $f];
                    } else {
                        foreach ($row as $f => $_) $cells[] = [$evt, 1, $f];
                    }
                }
                foreach ($cells as list($evt, $i, $f)) {
                    $form = W::$p[(int) $pid]['dict'][$f]['form_name'] ?? '';
                    if (isset(W::$refused[$f]) || in_array($pid . '|' . $rec . '|' . $evt . '|' . $form . '|' . $i, W::$locked, true)) {
                        return ['errors' => ['"' . $rec . '","' . $f . '","","' . (W::$refused[$f] ?? 'This field is located on a form that is locked.') . '"'], 'ids' => [], 'item_count' => 0];
                    }
                }
            }
            foreach ($data as $rec => $nodes) {
                foreach ($nodes as $evt => $row) {
                    if ($evt === 'repeat_instances') {
                        foreach ($row as $e => $b) foreach ($b as $is) foreach ($is as $i => $vals) W::put($pid, $rec, $e, $vals, $i);
                        continue;
                    }
                    W::put($pid, $rec, $evt, $row);
                }
            }
            return ['errors' => [], 'warnings' => [], 'ids' => array_keys($data), 'item_count' => 1];
        }
        public static function getDataDictionary($pid = null, $f = 'array') {
            if (!isset(W::$p[(int) $pid])) throw new \RuntimeException('no such project');
            return W::$p[(int) $pid]['dict'];
        }
        public static function getRepeatingFormsEvents($pid = null) { return W::$p[$pid === null ? W::$pid : (int) $pid]['repeats'] ?: null; }
        public static function getEventNames($unique = false, $assoc = false, $id = null) {
            $e = W::$p[W::$pid]['events'];
            return $id === null ? $e : ($e[$id] ?? false);
        }
        public static function getGroupNames($unique = false, $g = null) {
            $n = W::$p[W::$pid]['groups'];
            return $g === null ? $n : ($n[$g] ?? '');
        }
        public static function getInstrumentEventMappings($pid = null) {
            $pr = W::$p[$pid === null ? W::$pid : (int) $pid];
            if (empty($pr['forms'])) return [];
            $out = [];
            foreach ($pr['forms'] as $e => $fs) foreach ($fs as $f) $out[] = ['unique_event_name' => $pr['events'][$e], 'form' => $f];
            return $out;
        }
        public static function getRecordIdField() { return (string) array_key_first(W::$p[W::$pid]['dict']); }
        public static function getUserRights($u = null) {
            if (W::$rightsThrow) throw new \RuntimeException('the rights table could not be read');
            return W::$rights[W::$pid] ?? [];
        }
        public static function isLongitudinal() { return count(W::$p[W::$pid]['events']) > 1; }
    }

    class Project {
        public $longitudinal;
        public $project;
        public $eventsForms;
        public $surveys = [];
        private $pid;
        public function __construct($pid) {
            $this->pid = (int) $pid;
            $p = W::$p[$this->pid] ?? null;
            if ($p === null) throw new \RuntimeException('no such project');
            $this->longitudinal = count($p['events']) > 1;
            $this->project = ['missing_data_codes' => $p['missing'] ?? '', 'status' => $p['state'] ?? 0];
            $this->eventsForms = $p['forms'] ?? null;
            $this->surveys = $p['surveys'] ?? [];
        }
        public function getUniqueEventNames() { return W::$p[$this->pid]['events']; }
        public function getUniqueGroupNames() { return W::$p[$this->pid]['groups']; }
        public function getRepeatingFormsEvents() { return W::$p[$this->pid]['repeats'] ?: null; }
    }

    // UV_MODULE=<folder>: a copy of the module, to try a fix without changing this one.
    require_once (getenv('UV_MODULE') ?: __DIR__ . '/..') . '/UniversalValidator.php';
    if (PHP_SAPI === 'cli') require_once __DIR__ . '/support/scan_facade.php';   // it answers no web request

    /** A lookup index that names the records holding the value, and one that does not. */
    final class UvxIndex {
        /** Questions asked: candidates(), one value each, and candidatesOfEach(), many at once. */
        public static $one = 0;
        public static $each = 0;
        public function candidates($pid, array $marks, $value) {
            self::$one++;
            return $this->named($pid, $marks, $value);
        }
        private function named($pid, array $marks, $value) {
            $hit = [];
            $other = null;
            foreach ($marks as $f => $mark) {
                $key = \INSPIRE\UniversalValidator\Logic::lookupKey((string) $value, true, $mark);
                foreach (W::rowsOf($pid, null, [(string) $f]) as $r) {
                    if (\INSPIRE\UniversalValidator\Logic::lookupKey((string) $r[3], true, $mark) === $key) $hit[(string) $r[0]] = true;
                    else $other = (string) $r[0];
                }
            }
            if ($other !== null) $hit[$other] = true;
            return array_map('strval', array_keys($hit));
        }
        public function candidatesOfEach($pid, $field, $mark, array $values, $most) {
            self::$each++;
            $out = [];
            foreach ($values as $k => $v) { $r = $this->named($pid, [$field => $mark], $v); $out[$k] = count($r) > $most ? null : $r; }
            return $out;
        }
        public function lastProblem() { return null; }
        public function want($pid, array $m, array $d = [], $now = null) { return count($m) + count($d); }
    }
    function uvx_fake_index($m) { (function () { $this->lookupIndexer = new UvxIndex(); })->call($m); }

    /** One dictionary row. */
    function fld($form, $ann = '', $validation = '', $type = 'text', $choices = '', $ident = '') {
        return ['field_name' => '', 'field_type' => $type, 'form_name' => $form, 'section_header' => '', 'field_label' => '', 'field_annotation' => $ann,
                'text_validation_type_or_show_slider_number' => $validation, 'identifier' => $ident, 'select_choices_or_calculations' => $choices,
                'branching_logic' => '', 'required_field' => ''];
    }
    function dict(array $d) { foreach ($d as $k => $_) { $d[$k]['field_name'] = $k; if ($d[$k]['field_label'] === '') $d[$k]['field_label'] = 'Label of ' . $k; } return $d; }
    function project(array $dict, array $more = []) {
        return $more + ['dict' => dict($dict), 'events' => [351 => 'enrolment_arm_1'], 'forms' => null, 'repeats' => [], 'groups' => [7 => 'north', 8 => 'south'],
                        'missing' => '', 'set' => ['log-values' => 'raw'], 'sub' => [], 'module' => true, 'deleted' => null];
    }
}
