<?php
/**
 * rights_writeonce_sim.php - a small REDCap for the @UVWRITEONCE rights tests.
 *
 * Nothing of the module is overridden here: the user roles come from the real
 * RoleBook SQL and the history from the real ValueHistory SQL, answered from
 * the tables below. Sim::save() does what REDCap 17.0.6 does for a form save:
 * writes the values that changed, writes one log row, runs redcap_save_record.
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

    class AbstractExternalModule {
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) { return []; }
        public function getProjectSetting($k, $pid = null) { return $this->projectSettings[$k] ?? null; }
        public function setProjectSetting($k, $v, $pid = null) { $this->projectSettings[$k] = $v; }
        public function getSystemSetting($k) { return $this->systemSettings[$k] ?? null; }
        public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { \Sim::$moduleLog[] = [$m, $p]; $this->logCalls[] = [$m, $p]; return count(\Sim::$moduleLog); }
        public function queryLogs($sql, $params = []) {
            preg_match('/^select (.*?) where (.*?)( order by .*)?$/', $sql, $q);
            $cols = array_map('trim', explode(',', $q[1]));
            // each condition is "column = ?" or "column in (?, ?)"
            $conds = []; $at = 0;
            foreach (explode(' and ', $q[2]) as $c) {
                $n = substr_count($c, '?');
                $conds[] = [trim(preg_replace('/(= \?|in \([?, ]+\))\s*$/', '', trim($c))), array_map('strval', array_slice($params, $at, $n))];
                $at += $n;
            }
            $rows = [];
            foreach (\Sim::$moduleLog as $i => $c) {
                $entry = ['message' => $c[0], 'log_id' => $i + 1, 'project_id' => $this->projectIdReturn] + $c[1];
                foreach ($conds as $c) if (!isset($entry[$c[0]]) || !in_array((string) $entry[$c[0]], $c[1], true)) continue 2;
                $row = [];
                foreach ($cols as $col) $row[$col] = isset($entry[$col]) ? (string) $entry[$col] : null;
                $rows[] = $row;
            }
            return new class($rows) {
                private $rows;
                public function __construct($rows) { $this->rows = $rows; }
                public function fetch_assoc() { return array_shift($this->rows); }
            };
        }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'ExternalModules.TEST.UniversalValidator'; }
        public function query($sql, $params = []) { return \Sim::sql($sql, $params); }
        public function getUser() {
            if (\Sim::$user === null) throw new \Exception('no user');
            return new TestUser(\Sim::$user);
        }
    }
    class TestUser {
        private $n;
        public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function isSuperUser() { return in_array($this->n, \Sim::$admins, true); }
        public function hasDesignRights($pid = null) { return !empty(\REDCap::$rights[mb_strtolower($this->n, "UTF-8")]['design']) || $this->isSuperUser(); }
        public function getRights($pid = null) {
            if (\Sim::$rightsThrow) throw new \RuntimeException('rights unreadable');
            // the framework hands the levels over as text (tests/support/raw_rights.php)
            return raw_rights(\REDCap::$rights[mb_strtolower($this->n, "UTF-8")] ?? null);
        }
    }
}

namespace {
    require_once __DIR__ . '/support/raw_rights.php';
    /** REDCap's "View project as user" (ScanPageView::viewedAs reads it) */
    class UserRights {
        public static $as = null;
        public static function isImpersonatingUser() { return self::$as !== null; }
        public static function getUsernameImpersonating() { return self::$as; }
    }
}
namespace {
    class REDCap {
        public static $dictionary = [];
        public static $rights = [];
        /** 'throw' | 'null' | 'other' : how a read fails; null = it works */
        public static $fail = null;
        public static $getDataCalls = 0;
        public static function getInstrumentEventMappings($pid = null) { return null; }
        public static function getData($p) {
            self::$getDataCalls++;
            if (self::$fail === 'throw') throw new \RuntimeException('data unreadable');
            if (self::$fail === 'null') return null;
            $data = Sim::$data;
            if (isset($p['records'])) {
                // REDCap finds a record by the database's collation: letter case does not matter
                $want = array_map(function ($r) { return strtolower((string) $r); }, (array) $p['records']);
                foreach (array_keys($data) as $k) if (!in_array(strtolower((string) $k), $want, true)) unset($data[$k]);
            }
            if (!empty($p['exportDataAccessGroups'])) {
                foreach ($data as $rec => $node) foreach ($node as $ev => $row) if ($ev !== 'repeat_instances') $data[$rec][$ev]['redcap_data_access_group'] = Sim::$dagOf[$rec] ?? '';
            }
            return $data;
        }
        public static function getDataDictionary($pid, $f = 'array') { return self::$dictionary; }
        public static function getUserRights($pid = null, $user = null) {
            if (Sim::$rightsThrow) throw new \RuntimeException('rights unreadable');
            return self::$rights;
        }
        public static function getGroupNames($u = false, $g = null) { return Sim::$groups === [] ? false : ($g === null ? Sim::$groups : (Sim::$groups[$g] ?? '')); }
        public static function getRecordIdField() { return 'record_id'; }
    }
    class Project {
        public static $codes = '';
        public static $bySection = null;
        public static $events = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
        public static $repeating = [];
        public $project;
        public $longitudinal = false;
        public $eventInfo;
        public $eventsForms = [];
        public $forms = [];
        public $surveys = [];
        public function __construct($pid) {
            $this->project = ['missing_data_codes' => self::$codes, 'status' => Sim::$status, 'double_data_entry' => Sim::$dde];
            $this->eventInfo = self::$events;
            $this->longitudinal = count(self::$events) > 1;
            $forms = [];
            foreach (REDCap::$dictionary as $m) $forms[$m['form_name']] = true;
            foreach (self::$events as $id => $e) $this->eventsForms[$id] = array_keys($forms);
            if (self::$bySection !== null) {
                $this->forms = [self::$bySection => ['survey_id' => 7]];
                $this->surveys = [7 => ['form_name' => self::$bySection, 'question_by_section' => 1]];
            }
        }
        public function getRepeatingFormsEvents() { return self::$repeating; }
        public function getUniqueEventNames() { return array_map(function ($e) { return $e['unique_event_name']; }, self::$events); }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';
    require_once __DIR__ . '/support/ArrayScanStore.php';
    require_once __DIR__ . '/writeonce_fake_log.php';

    final class Sim
    {
        const PID = 149;
        public static $user = null;
        public static $admins = [];
        public static $rightsThrow = false;
        public static $rolesThrow = false;
        public static $status = 0;
        public static $dde = 0;
        public static $groups = [];
        public static $dagOf = [];
        /** [role_id, role_name, unique_role_name] */
        public static $roles = [];
        /** username => [role_id|null, expiration|null] */
        public static $rightsRows = [];
        /** username => user_suspended_time|null */
        public static $info = [];
        public static $data = [];
        /** @var FakeHistoryLog */
        public static $log = null;
        public static $clock = '2026-10-01 09:00:00';
        public static $nextId = 1;
        public static $moduleLog = [];
        public static $projectSettings = ['log-values' => 'raw'];
        public static $system = [];
        public static $sql = [];

        public static function reset(array $dict, array $projectSettings = [])
        {
            \REDCap::$dictionary = $dict;
            \REDCap::$rights = [];
            \REDCap::$fail = null;
            \Project::$codes = "UNK, Unknown";
            \Project::$bySection = null;
            \Project::$events = [351 => ['unique_event_name' => 'event_1_arm_1', 'arm_num' => 1]];
            \Project::$repeating = [];
            self::$user = null;
            self::$admins = [];
            self::$rightsThrow = self::$rolesThrow = false;
            self::$status = self::$dde = 0;
            self::$groups = self::$dagOf = self::$roles = self::$rightsRows = self::$info = self::$data = self::$moduleLog = self::$system = [];
            self::$log = new FakeHistoryLog();
            self::$clock = '2026-10-01 09:00:00';
            self::$nextId = 1;
            self::$projectSettings = $projectSettings + ['log-values' => 'raw'];
            $_SESSION = [];
            $_GET = [];
        }

        /** The two role reads of RoleBook, the log table's name, the log reads; every other table is empty. */
        public static function sql($sql, array $params)
        {
            self::$sql[] = $sql;
            if (strpos($sql, 'FROM redcap_user_roles r WHERE') !== false) {
                if (self::$rolesThrow) throw new \RuntimeException('roles down');
                $out = [];
                foreach (self::$roles as $r) $out[] = strpos($sql, 'unique_role_name') !== false ? [$r[1], $r[2]] : [$r[1]];
                return $out;
            }
            if (strpos($sql, 'FROM redcap_user_rights u JOIN redcap_user_roles') !== false) {
                if (self::$rolesThrow) throw new \RuntimeException('roles down');
                $out = [];
                foreach (self::$rightsRows as $u => $row) {
                    if ($row[0] === null) continue;
                    if ($row[1] !== null && strcmp($row[1], $params[1]) <= 0) continue;
                    if ((self::$info[$u] ?? null) !== null) continue;
                    foreach (self::$roles as $r) if ($r[0] === $row[0]) $out[] = [(string) $u, $r[1], $r[2]];
                }
                return $out;
            }
            if (strpos($sql, 'redcap_projects') !== false || strpos($sql, 'redcap_log_event') !== false) {
                return self::$log->select($sql, $params);
            }
            return [];
        }

        /** A fresh request: the module as $user sees it. */
        public static function module($user)
        {
            self::$user = $user;
            $m = new \INSPIRE\UniversalValidator\UniversalValidator();
            $m->projectSettings = self::$projectSettings;
            $m->systemSettings = &self::$system;
            $m->projectIdReturn = self::PID;
            $set = function ($v) { $this->clockOverride = $v; };
            $set->bindTo($m, get_class($m))(\INSPIRE\UniversalValidator\UniversalValidator::clockStamp(
                new \DateTimeImmutable(self::$clock, new \DateTimeZone(date_default_timezone_get()))));
            return $m;
        }

        public static function tick($seconds = 60)
        {
            self::$clock = (new \DateTimeImmutable(self::$clock))->modify('+' . $seconds . ' seconds')->format('Y-m-d H:i:s');
        }

        /** One raw log row, as REDCap writes it. */
        public static function logRow($pk, $event, $text, $user, $verb, $descr, $sqlLog = null)
        {
            self::$log->rows[] = [self::$nextId++, self::PID, (string) $pk, $event, str_replace(['-', ' ', ':'], '', self::$clock), $text, 'redcap_data', $verb, $user, $descr, $sqlLog];
        }

        /** The node a save of $form reads and writes. */
        private static function &node($rec, $event, $form, $inst)
        {
            $rep = isset(\Project::$repeating[$event]) ? \Project::$repeating[$event] : null;
            if ($rep === 'WHOLE') {
                if (!isset(self::$data[$rec]['repeat_instances'][$event][''][$inst])) self::$data[$rec]['repeat_instances'][$event][''][$inst] = [];
                return self::$data[$rec]['repeat_instances'][$event][''][$inst];
            }
            if (is_array($rep) && array_key_exists($form, $rep)) {
                if (!isset(self::$data[$rec]['repeat_instances'][$event][$form][$inst])) self::$data[$rec]['repeat_instances'][$event][$form][$inst] = [];
                return self::$data[$rec]['repeat_instances'][$event][$form][$inst];
            }
            if (!isset(self::$data[$rec][$event])) self::$data[$rec][$event] = [];
            return self::$data[$rec][$event];
        }

        /**
         * A save by $user of $values into $form of $rec, as REDCap 17 logs it: only changed
         * values, in the dictionary's order, the form status, the record id last on a row that makes the
         * record. $o: event, inst, via (form|survey|import|api|import-nohook), logUser, hook (false: none).
         * Returns the module of the hook's request, or null when no hook ran.
         */
        public static function save($user, $rec, $form, array $values, array $o = [])
        {
            $o += ['event' => 351, 'inst' => 1, 'via' => 'form', 'logUser' => null, 'hook' => null, 'group' => null];
            $new = !isset(self::$data[$rec]);
            $pk = array_key_first(\REDCap::$dictionary);
            $node = &self::node($rec, $o['event'], $form, $o['inst']);
            $lines = [];
            $status = $form . '_complete';
            foreach (\REDCap::$dictionary as $f => $m) {
                if ($f === $pk || !array_key_exists($f, $values)) continue;
                $v = (string) $values[$f];
                if ($v === (string) ($node[$f] ?? '')) continue;
                $lines[] = $f . " = '" . $v . "'";
                if ($v === '') unset($node[$f]); else $node[$f] = $v;
            }
            $st = (string) ($values[$status] ?? '2');
            if (($node[$status] ?? null) !== $st) { $lines[] = $status . " = '" . $st . "'"; $node[$status] = $st; }
            $node[$pk] = (string) $rec;
            unset($node);
            if ($new) {
                // REDCap 17.0.6, seen live 2026-12-13 (project 177): a form save writes the record id last, a survey save writes it before the status line
                if ($o['via'] === 'survey' && end($lines) === $status . " = '" . $st . "'") array_splice($lines, -1, 0, [$pk . " = '" . $rec . "'"]);
                elseif ($o['via'] === 'form' || $o['via'] === 'survey') $lines[] = $pk . " = '" . $rec . "'";
                else array_unshift($lines, $pk . " = '" . $rec . "'");
                if (!isset(self::$data[$rec][$o['event']])) self::$data[$rec][$o['event']] = [$pk => (string) $rec];
            }
            if ($lines) {
                if ($o['inst'] > 1) array_unshift($lines, '[instance = ' . $o['inst'] . ']');
                $tail = ['form' => '', 'survey' => '', 'import' => ' (import)', 'import-nohook' => ' (import)', 'api' => ' (API)'][$o['via']];
                $descr = $o['via'] === 'survey' ? ($new ? 'Create survey response' : 'Update survey response') : ($new ? 'Create record' : 'Update record') . $tail;
                self::logRow($rec, $o['event'], implode(",\n", $lines), $o['logUser'] ?? ($o['via'] === 'survey' ? '[survey respondent]' : (string) $user), $new ? 'INSERT' : 'UPDATE', $descr);
            }
            $hook = $o['hook'] ?? in_array($o['via'], ['form', 'survey'], true);
            if (!$hook) return null;
            $m = self::module($o['via'] === 'survey' ? ($o['sessionUser'] ?? null) : $user);
            // "View project as user": REDCap 17.0.6 logs the administrator (live, pid 177, 2026-12-20)
            // while the framework answers the viewed person, and UserRights names that person
            \UserRights::$as = ($o['logUser'] !== null && $o['logUser'] !== $user && $o['via'] === 'form') ? (string) $user : null;
            $m->redcap_save_record(self::PID, (string) $rec, $o['via'] === 'api' || $o['via'] === 'import' ? null : $form, $o['event'], $o['group'],
                $o['via'] === 'survey' ? 'HASH' : null, $o['via'] === 'survey' ? 5 : null, $o['inst']);
            \UserRights::$as = null;
            return $m;
        }

        /** The rules the page gets, by field, and the HTML. */
        public static function page($user, $rec, $form, array $o = [])
        {
            $o += ['event' => 351, 'inst' => 1, 'survey' => false];
            $m = self::module($user);
            ob_start();
            if ($o['survey']) $m->redcap_survey_page_top(self::PID, $rec, $form, $o['event'], null, 'HASH', 5, $o['inst']);
            else $m->redcap_data_entry_form_top(self::PID, $rec, $form, $o['event'], null, $o['inst']);
            $html = ob_get_clean();
            preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
            $cfg = json_decode($mm[1] ?? 'null', true);
            $locked = []; $errors = []; $unread = []; $valuesUnread = [];
            foreach ($cfg['rules'] ?? [] as $r) {
                // a rule with a configuration error reaches the page as type "single"
                if (!empty($r['configError']) && strpos($r['configError'], '@UVWRITEONCE') !== false) foreach ($r['fields'] as $f) $errors[$f] = $r['configError'];
                if (($r['type'] ?? '') !== 'writeonce') continue;
                foreach ($r['fields'] as $f) {
                    if (!empty($r['configError'])) $errors[$f] = $r['configError'];
                    elseif (!empty($r['writeonceValuesUnread'])) $valuesUnread[] = $f;
                    else $locked[] = $f;
                    if (!empty($r['writeonceRolesUnread'])) $unread[] = $f;
                }
            }
            sort($locked);
            return ['html' => $html, 'cfg' => $cfg, 'locked' => $locked, 'errors' => $errors, 'rolesUnread' => $unread, 'valuesUnread' => $valuesUnread, 'm' => $m];
        }

        /** The next page's notice. */
        public static function notice($user)
        {
            $m = self::module($user);
            ob_start();
            $m->redcap_every_page_top(self::PID);
            return (string) ob_get_clean();
        }

        /** Module log entries of a kind since $from, as [field => reason] for findings. */
        public static function findings($from = 0)
        {
            $out = [];
            foreach (array_slice(self::$moduleLog, $from) as $c) {
                if ($c[0] === 'invalid-id-saved' && ($c[1]['type'] ?? '') === 'writeonce') $out[$c[1]['field']] = $c[1]['reason'];
            }
            return $out;
        }
        public static function entries($message, $from = 0)
        {
            return array_values(array_map(function ($c) { return $c[1]; }, array_filter(array_slice(self::$moduleLog, $from), function ($c) use ($message) { return $c[0] === $message; })));
        }
        public static function mark() { return count(self::$moduleLog); }
        public static function scan($user, $dag = null)
        {
            $res = self::module($user)->scanProject(self::PID, $dag);
            $v = [];
            foreach ($res['violations'] as $x) if ($x['type'] === 'writeonce') $v[] = $x['record'] . '/' . $x['field'] . '/' . $x['instance'] . '=' . $x['reason'];
            sort($v);
            $p = [];
            foreach ($res['unconfigurable'] as $u) $p[] = implode(',', $u['fields']) . ': ' . $u['why'] . (isset($u['record']) ? ' [' . $u['record'] . ']' : '');
            return ['findings' => $v, 'problems' => $p, 'status' => $res['status'], 'raw' => $res];
        }
    }

    function fld($form, $ann = '', $validation = '', $type = 'text', array $more = []) {
        return $more + ['field_type' => $type, 'form_name' => $form, 'field_annotation' => $ann, 'field_label' => '', 'select_choices_or_calculations' => '',
                'text_validation_type_or_show_slider_number' => $validation];
    }

    /** One row of matrix.csv, and the check. */
    final class Matrix
    {
        public static $rows = [];
        public static $fail = 0;
        public static function row($case, $person, $surface, $expected, $actual, $evidence = '', $ok = null)
        {
            $e = is_string($expected) ? $expected : json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $a = is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $ok = $ok === null ? $e === $a : $ok;
            self::$rows[] = [$case, $person, $surface, $e, $a, $ok ? 'pass' : 'fail', $evidence === '' ? basename($_SERVER['argv'][0]) : $evidence];
            if (!$ok) { self::$fail++; fwrite(STDERR, "FAIL: [$case] $person $surface: expected $e got $a\n"); }
            return $ok;
        }
        public static function done($name)
        {
            $dir = getenv('UV_REPORT');
            if ($dir) {
                $h = fopen($dir . '/matrix_' . $name . '.csv', 'w');
                fputcsv($h, ['case', 'person', 'surface', 'expected', 'actual', 'result', 'evidence'], ',', '"', '');
                foreach (self::$rows as $r) fputcsv($h, $r, ',', '"', '');
                fclose($h);
            }
            echo $name . ': ' . count(self::$rows) . ' checks, ' . self::$fail . " failure(s)\n";
            exit(self::$fail ? 1 : 0);
        }
    }
    if (session_status() === PHP_SESSION_NONE) @session_start();
}
