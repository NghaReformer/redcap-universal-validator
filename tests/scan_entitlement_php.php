<?php
/**
 * scan_entitlement_php.php — the gate is asked about what the run actually READS.
 *
 * COMPLIANCE-5. `durableScanContext()` built its ownership map by walking
 * `$plan['hostFields']`, which `ruleHostForms()` fills from `$rule['fields']`
 * alone. ScanService turns that map into the entitlement set
 * `ScanAuthorization::mayStart()` is asked about. But the READ is
 * `$plan['readSet']`: rule fields PLUS every field a `when` or `assert` operand
 * references PLUS every unique-composite `with` field.
 *
 * So the gate was asked where the RULES LIVE while getData was asked for the
 * OPERANDS, and a designer with explicit No Access to an instrument could start
 * a scan that read it — and whose findings differed by its values. It reproduced
 * on every rule kind, on branch operands, and on both configuration channels.
 * mayStart()'s own docblock already said the entitlement is "every form the run
 * will read"; the caller was the half that was wrong.
 *
 * WHY A SUITE OF ITS OWN. Nothing in the existing 29 could see this: every one
 * of them drives a module whose fixture user has access to everything, so the
 * entitlement set is never compared against a rights row that says no. Applying
 * the whole fix to a scratch tree left all 29 green, which is the finding
 * restated rather than a verification.
 *
 * EVERY SET HERE IS OBTAINED FROM PRODUCTION, NEVER WRITTEN DOWN. The asked-for
 * fields come from the REDCap mock's recorded getData parameters; the entitled
 * forms come from durableScanContext()'s own ownership map through the same loop
 * ScanService runs. A test that built either by hand would be asserting that two
 * copies of one idea agree.
 *
 * Run:  php tests/scan_entitlement_php.php
 */

namespace {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }
    require_once __DIR__ . '/support/raw_rights.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    /**
     * Files that are there and will not open (review rvc2-3), which no
     * portable chmod gives: a folder under uvfiles:// whose paths stat as
     * readable files, and whose `$files` entry false fails to open. The
     * difference between "not there" and "there, but would not open" is the
     * one this exists to show.
     */
    class UvFilesWrapper
    {
        /** @var array path => contents, or false for a file that will not open */
        public static $files = [];
        public $context;
        private $buf = '';
        private $pos = 0;

        private static function key($path) { return str_replace('\\', '/', $path); }

        public function url_stat($path, $flags)
        {
            $k = self::key($path);
            if (!array_key_exists($k, self::$files)) return false;
            $size = is_string(self::$files[$k]) ? strlen(self::$files[$k]) : 10;
            return ['dev' => 0, 'ino' => 0, 'mode' => 0100444, 'nlink' => 1, 'uid' => 0, 'gid' => 0,
                    'rdev' => 0, 'size' => $size, 'atime' => 0, 'mtime' => 0, 'ctime' => 0,
                    'blksize' => -1, 'blocks' => -1];
        }
        public function stream_open($path, $mode, $options, &$opened)
        {
            $k = self::key($path);
            if (!isset(self::$files[$k]) || !is_string(self::$files[$k])) return false;
            $this->buf = self::$files[$k];
            $this->pos = 0;
            return true;
        }
        public function stream_read($count)
        {
            $out = (string) substr($this->buf, $this->pos, $count);
            $this->pos += strlen($out);
            return $out;
        }
        public function stream_eof() { return $this->pos >= strlen($this->buf); }
        public function stream_stat() { return ['size' => strlen($this->buf), 'mode' => 0100444]; }
        public function stream_set_option($option, $arg1, $arg2) { return false; }
    }
}

namespace ExternalModules {
    abstract class AbstractExternalModule {
        public $subSettings = [];
        public $projectSettings = [];
        public $systemSettings = [];
        public $projectIdReturn = 149;
        public $userReturn = null;
        public $logCalls = [];
        public function getSubSettings($k, $pid = null) { return isset($this->subSettings[$k]) ? $this->subSettings[$k] : []; }
        public function getProjectSetting($k, $pid = null) { return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null; }
        /** @var array key => true: reading that system setting throws (W10BF-4) */
        public $systemThrowFor = [];
        public function getSystemSetting($k) {
            if (isset($this->systemThrowFor[$k])) throw new \RuntimeException('system settings unavailable');
            return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null;
        }
        public function setProjectSetting($k, $v, $pid = null) { $this->projectSettings[$k] = $v; }
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function getUser() { return $this->userReturn; }
        public function initializeJavascriptModuleObject() { return ''; }
        public function getJavascriptModuleObjectName() { return 'UV.mod'; }
    }

    /**
     * A user whose rights are handed in whole.
     *
     * hasDesignRights() and getRights() are what ScanPageView::scanScope() calls
     * through is_callable, so this has to be an object with both — an array
     * would exercise the refusal path and prove nothing about the entitlement.
     */
    class RightsUser {
        private $r;
        public function __construct(array $r) { $this->r = $r; }
        public function hasDesignRights() { return !empty($this->r['design']); }
        public function getRights($pid = null) { return \raw_rights($this->r); }
        public function isSuperUser() { return false; }
    }
}

namespace {
    class REDCap {
        public static $dictionary = [];
        public static $data = [];
        public static $lastGetDataParams = null;
        public static $groupNames = [];
        public static function getDataDictionary($pid = null, $fmt = 'array', $x = true, $f = null, $forms = null, $c = false) {
            return self::$dictionary;
        }
        public static function getData($params = []) {
            self::$lastGetDataParams = $params;
            return self::$data;
        }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getGroupNames($u = false, $g = null) {
            if ($g === null) return self::$groupNames;
            return isset(self::$groupNames[(int) $g]) ? self::$groupNames[(int) $g] : '';
        }
        public static function getEventNames($u = false, $x = false, $e = null) { return 'event_' . $e . '_arm_1'; }
        public static function getInstrumentEventMappings($pid = null) { return []; }
        public static function getRepeatingFormsEvents($pid = null) { return []; }
        public static function isRepeatingForm($e = null, $f = null) { return false; }
        public static function getUserRights($pid = null, $u = null) { return []; }
    }

    /**
     * REDCap's \Project, for the M8 block. It refuses to be built until a case
     * hands it a design, so every other block sees what it saw before this
     * stub existed: no project object.
     */
    class Project {
        public static $design = null;
        public $longitudinal;
        public $eventsForms;
        public $project = [];
        private $repeating;
        public function __construct($pid) {
            if (self::$design === null) throw new \RuntimeException('no project in this block');
            $this->longitudinal = self::$design['longitudinal'];
            $this->eventsForms = self::$design['eventsForms'];
            $this->repeating = self::$design['repeating'];
            $this->project = ['missing_data_codes' => self::$design['missing']];
            // R5-4: Missing Data Codes whose read fails, the project otherwise read.
            if (self::$design['missing'] === 'throw') unset($this->project);
        }
        public function __isset($name) {
            if ($name === 'project') throw new \RuntimeException('project settings unavailable');
            return false;
        }
        public function getRepeatingFormsEvents() {
            if ($this->repeating === 'throw') throw new \RuntimeException('repeating setup unavailable');
            return $this->repeating;
        }
    }

    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/scan_run_row.php';

    /** Enough of a result for ModuleDb, which reads through fetch_row(). */
    class UvRes {
        private $r; private $i = 0;
        public function __construct($r) { $this->r = $r; }
        public function fetch_row() { return isset($this->r[$this->i]) ? $this->r[$this->i++] : null; }
    }

    /**
     * The module the ScanService block drives.
     *
     * IT NEEDS A query(), and that is the point of the block. available() gates
     * on the flags, on Schema::health() and on the record-enumeration
     * capability, all of which read the database - so a module without one is
     * refused before the entitlement loop is ever reached, and a test that
     * stopped there would assert nothing about the loop. Every answer below is
     * the minimum that lets start() get as far as mayStart(); no run exists, so
     * the slot is free and the gate is the next thing it meets.
     */
    class UvEntModule extends \ExternalModules\AbstractExternalModule
    {
        /** A run row for cancel() to find, when a case wants one. */
        public $runRow = null;
        public function query($sql, $params = []) {
            if (strpos($sql, 'FROM ' . \INSPIRE\UniversalValidator\Scan\Schema::table('scan_run')) !== false
                    && strpos($sql, 'WHERE run_id = ?') !== false) {
                return new \UvRes($this->runRow === null ? [] : [$this->runRow]);
            }
            // ModuleDb::exec() asks for the row count straight after every
            // write, and treats a missing one as a store failure rather than as
            // zero - so a fake that answered only the write would throw out of
            // cancel() before the assertion could see it.
            if (strpos($sql, 'ROW_COUNT()') !== false) return new \UvRes([['1']]);
            if (strncasecmp(ltrim($sql), 'UPDATE', 6) === 0) return new \UvRes([]);
            if (strpos($sql, 'MAX(version)') !== false) {
                return new \UvRes([[(string) \INSPIRE\UniversalValidator\Scan\Schema::VERSION]]);
            }
            // Schema::health()'s one read (M11) is answered with every name it
            // asked about; a capability probe still asks COUNT(*) of one table.
            if (strpos($sql, 'SELECT table_name FROM information_schema.tables') === 0) {
                return new \UvRes(array_map(function ($t) { return [$t]; }, $params));
            }
            if (strpos($sql, 'information_schema.tables') !== false) return new \UvRes([['1']]);
            if (strpos($sql, 'SHOW TABLES') !== false)     return new \UvRes([['redcap_record_list']]);
            if (strpos($sql, 'SHOW GRANTS') !== false)     return new \UvRes([['GRANT ALL PRIVILEGES ON `rc`.* TO `u`@`h`']]);
            if (strpos($sql, 'log_event_table') !== false) return new \UvRes([['redcap_log_event']]);
            if (strpos($sql, 'FROM redcap_record_list') !== false) return new \UvRes([['1']]);
            if (strpos($sql, 'FROM redcap_data') !== false)        return new \UvRes([['1']]);
            return new \UvRes([]);
        }
        public function durableScanContext($pid, array $opts = [], $dagFilter = null) {
            $v = new \INSPIRE\UniversalValidator\UniversalValidator();
            $v->projectIdReturn = $pid;
            $v->projectSettings = $this->projectSettings;
            $v->subSettings = $this->subSettings;
            return $v->durableScanContext($pid, $opts, $dagFilter);
        }
    }

    // Defined once, because it is the only literal here that has to carry both
    // an escaped quote and a JSON body.
    define('ASSERT_ANNOT', '@UVASSERT={"assert":"[b_secret] = ' . chr(39) . 'x' . chr(39) . '"}');
    define('CHOICES_ANNOT', '@UVCHOICES={"when":"[b_secret] = ' . chr(39) . '1' . chr(39)
        . '","hide":["1"]}');

    /** A dictionary row, in the shape REDCap returns. */
    function fld($form, $annotation = '', $type = 'text') {
        return ['field_type' => $type, 'form_name' => $form, 'identifier' => '',
                'field_annotation' => $annotation, 'select_choices_or_calculations' => '',
                'branching_logic' => '', 'text_validation_type_or_show_slider_number' => ''];
    }

    /**
     * The plan for one dictionary, and the two things the gate is decided from.
     *
     * `asked` is what getData was told to fetch — read back off the mock rather
     * than predicted. `entitled` runs ScanService's own null-is-unknown loop over
     * durableScanContext()'s ownership map. Both come from production code.
     */
    function planOf(array $dict, array $opts = []) {
        \REDCap::$dictionary = $dict;
        \REDCap::$data = ['1' => [1 => ['record_id' => '1']]];
        \REDCap::$lastGetDataParams = null;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->projectIdReturn = 149;
        $m->projectSettings = ['log-values' => '']
            + (isset($opts['settings']) ? $opts['settings'] : []);
        $m->systemSettings = isset($opts['system']) ? $opts['system'] : [];
        $m->systemThrowFor = isset($opts['systemThrows']) ? $opts['systemThrows'] : [];
        $m->subSettings = isset($opts['subs']) ? $opts['subs'] : [];
        $ctx = $m->durableScanContext(149, ['generation' => 1, 'runSeq' => 1], null);
        $asked = [];
        if (!empty($ctx['ok']) && is_callable($ctx['read'])) {
            $ctx['read'](['1']);
            $p = \REDCap::$lastGetDataParams;
            $asked = (is_array($p) && isset($p['fields'])) ? $p['fields'] : [];
        }
        $forms = [];
        $unknown = [];
        foreach ((isset($ctx['ownership']) ? $ctx['ownership'] : []) as $f => $form) {
            if ($form === null || $form === '') { $unknown[] = (string) $f; continue; }
            $forms[$form] = true;
        }
        sort($asked, SORT_STRING);
        return ['ctx' => $ctx, 'asked' => $asked, 'forms' => array_keys($forms),
                'unknown' => $unknown, 'module' => $m];
    }

    /**
     * A rights row as ScanPageView::scanScope() would hand it over.
     *
     * BUILT THROUGH normalizeRights(), not by hand. That function always sets
     * `superUser`, and barredForms() short-circuits to [] on a truthy one — so a
     * hand-made row without the key tests a value production never produces, and
     * a hand-made row WITH it set true tests nothing at all.
     */
    function rights(array $over = []) {
        $r = array_merge(['design' => true, 'data_export_tool' => '1',
                          'group_id' => null, 'forms' => ['fa' => '1', 'fb' => '1']], $over);
        return \INSPIRE\UniversalValidator\ScanPageView::normalizeRights(
            $r, new \ExternalModules\RightsUser($r));
    }

    function mayStart($rightsRow, $plan) {
        return \INSPIRE\UniversalValidator\Scan\ScanAuthorization::mayStart(
            $rightsRow, $plan['forms'], $plan['unknown']);
    }

    /* =====================================================================
     * THE HOLE, ONE RULE KIND AT A TIME
     *
     * Each block is the same shape: a rule on instrument `fa`, an operand on
     * instrument `fb`, and a designer with explicit No Access to `fb`. The pair
     * of checks is the whole finding — getData IS asked for the operand, and
     * the gate MUST be asked about its instrument.
     * ===================================================================== */
    {
        $bar = rights(['forms' => ['fa' => '1', 'fb' => '0']]);

        // 1. @UVASSERT — the operand is in the assertion.
        $p = planOf(['record_id' => fld('fa'),
                     'a_val' => fld('fa', '@UVASSERT={"assert":"[b_secret] = \'x\'"}'),
                     'b_secret' => fld('fb')]);
        check('C5 assert: the operand IS read — getData is asked for it',
            in_array('b_secret', $p['asked'], true));
        check('C5 assert: so the instrument that owns it is in the entitlement',
            in_array('fb', $p['forms'], true));
        check('C5 assert: and a designer barred from it cannot start the scan',
            mayStart($bar, $p)['ok'] === false);

        // 2. @UVREQUIRED with a `when`.
        $p = planOf(['record_id' => fld('fa'),
                     'a_val' => fld('fa', '@UVREQUIRED={"when":"[b_secret] = \'1\'"}'),
                     'b_secret' => fld('fb')]);
        check('C5 required-when: the operand is read',
            in_array('b_secret', $p['asked'], true));
        check('C5 required-when: and its instrument is entitled',
            in_array('fb', $p['forms'], true));
        check('C5 required-when: and a barred designer is refused',
            mayStart($bar, $p)['ok'] === false);

        // 3. @UVUNIQUE with a composite partner on the barred instrument.
        $p = planOf(['record_id' => fld('fa'),
                     'sid' => fld('fa', '@UVUNIQUE={"with":["b_secret"]}'),
                     'b_secret' => fld('fb')]);
        check('C5 unique-with: the composite partner is read',
            in_array('b_secret', $p['asked'], true));
        check('C5 unique-with: and its instrument is entitled',
            in_array('fb', $p['forms'], true));
        check('C5 unique-with: and a barred designer is refused',
            mayStart($bar, $p)['ok'] === false);

        // 4. @UVCHOICES IS THE OTHER DIRECTION, and it belongs here because the
        //    obvious wrong fix is "entitle every instrument any annotation
        //    mentions". @UVCHOICES is a browser-side display rule; the scan does
        //    not evaluate it, so its operand is never read and its instrument
        //    must NOT be entitled. Measured: the plan holds zero live rules for
        //    this dictionary.
        $p = planOf(['record_id' => fld('fa'),
                     'c_val' => fld('fa', CHOICES_ANNOT, 'dropdown'),
                     'b_secret' => fld('fb')]);
        check('C5 choices: a display-only rule contributes no live scan rule',
            count($p['ctx']['rules']) === 0);
        check('C5 choices: so its operand is not read',
            !in_array('b_secret', $p['asked'], true));
        check('C5 choices: and its instrument is not entitled',
            !in_array('fb', $p['forms'], true));

        // 5. A BRANCH operand — the shape a fix that read only a rule's top-level
        //    `when`/`assert` keys would miss. Branches are not written down:
        //    Branching::resolve() SYNTHESISES them from two conditional rules
        //    that share a field, so the operand ends up one level deeper than
        //    any annotation puts it.
        $p = planOf(['record_id' => fld('fa'), 'a_val' => fld('fa'), 'b_secret' => fld('fb')],
            ['subs' => ['rules' => [
                ['rule-type' => 'constraint', 'fields' => ['a_val'],
                 'when' => "[a_val] <> ''", 'assert' => "[a_val] <> 'z'"],
                ['rule-type' => 'constraint', 'fields' => ['a_val'],
                 'when' => "[b_secret] = '1'", 'assert' => "[a_val] <> 'y'"],
            ]]]);
        check('C5 branch: the fixture really did produce a branched rule',
            count($p['ctx']['rules']) === 1
            && isset($p['ctx']['rules'][0]['branches'])
            && count($p['ctx']['rules'][0]['branches']) === 2);
        check('C5 branch: a branch condition operand is read',
            in_array('b_secret', $p['asked'], true));
        check('C5 branch: and its instrument is entitled',
            in_array('fb', $p['forms'], true));
        check('C5 branch: and a barred designer is refused',
            mayStart($bar, $p)['ok'] === false);

        // 6. THE SETTINGS CHANNEL, not the annotation one. A rule configured
        //    through the module dialog reaches the same planner by a different
        //    road, and a fix that special-cased annotations would miss it.
        $p = planOf(['record_id' => fld('fa'), 'a_val' => fld('fa'), 'b_secret' => fld('fb')],
            ['subs' => ['rules' => [[
                'rule-type' => 'constraint', 'fields' => ['a_val'],
                'assert' => "[b_secret] = 'x'"]]]]);
        check('C5 settings channel: an operand configured through the dialog is read',
            in_array('b_secret', $p['asked'], true));
        check('C5 settings channel: and its instrument is entitled',
            in_array('fb', $p['forms'], true));
        check('C5 settings channel: and a barred designer is refused',
            mayStart($bar, $p)['ok'] === false);
    }

    /* =====================================================================
     * THE PROPERTY, RATHER THAN SIX INSTANCES OF IT
     * ===================================================================== */
    {
        $p = planOf(['record_id' => fld('fa'),
                     'a_val' => fld('fa', '@UVASSERT={"assert":"[b_secret] = \'x\'"}'),
                     'b_secret' => fld('fb'), 'c_idle' => fld('fc')]);

        // THE EXACT SET, both directions. This is the check that catches a
        // future column enricher reading a field it never added to the read set,
        // and equally a derivation that entitles more than the run reads.
        //
        // ONE STATED EXCEPTION: the record-id field (EE-2). It is read so that a
        // record whose every field is blank still comes back from getData, and
        // it is not entitled because its value is the record's name, which the
        // run already holds for every record it lists. Entitling it would refuse
        // the scan to anyone barred from the first instrument for no disclosure.
        //
        // AND A SECOND: each gated host instrument's status field (R2O-2), read
        // so the scan checks a form only where it was started. It is not
        // entitled as a field because it is not one any rule reads; what it
        // discloses is about its own instrument, so that instrument must
        // ALREADY be entitled - which is checked, so the exception cannot widen
        // what the run may read. This rule reads fb, so its host is not gated
        // (R3G-1) and no status field is read; the gated case follows.
        $statusRead = array_values(array_map('strval', $p['ctx']['plan']['formStatusFields']));
        $ownKeys = array_keys($p['ctx']['ownership']);
        $askedData = array_values(array_diff($p['asked'], array_merge(['record_id'], $statusRead)));
        sort($ownKeys, SORT_STRING);
        check('C5: the entitlement is derived from exactly the fields getData is asked for',
            $ownKeys === $askedData);
        check('C5: and the record-id field is read alongside them (EE-2)',
            in_array('record_id', $p['asked'], true));
        check('C5: a host whose rule reads another form reads no status field (R3G-1)',
            $statusRead === []
            && !array_filter($p['asked'], function ($f) { return substr($f, -9) === '_complete'; }));
        $pg = planOf(['record_id' => fld('fa'),
                      'a_val' => fld('fa', '@UVASSERT={"assert":"[a_min] < \'5\'"}'),
                      'a_min' => fld('fa'), 'c_idle' => fld('fc')]);
        $statusGated = array_values(array_map('strval', $pg['ctx']['plan']['formStatusFields']));
        $ownGated = array_keys($pg['ctx']['ownership']);
        sort($ownGated, SORT_STRING);
        check('C5: a gated host\'s status field is read too (R2O-2), and only that one',
            $statusGated === ['fa_complete'] && in_array('fa_complete', $pg['asked'], true)
            && array_values(array_diff($pg['asked'], ['record_id', 'fa_complete'])) === $ownGated);
        check('C5: each one belongs to an instrument the run is already entitled to',
            $statusGated && !array_diff(array_map(function ($sf) { return substr($sf, 0, -9); }, $statusGated),
                                        $pg['forms']));
        // THE UPPER BOUND, and it is the check standing between this fix and a
        // module that refuses every scan on every project.
        check('C5: an instrument no rule reads is NOT in the entitlement set',
            !in_array('fc', $p['forms'], true));
        check('C5: and the rule host is still in it — the fix widens, it does not replace',
            in_array('fa', $p['forms'], true));

        // THE CONTROL. Without it every refusal above is satisfied by a gate
        // that refuses everybody.
        check('C5 control: a designer who CAN read the operand instrument still starts',
            mayStart(rights(), $p)['ok'] === true);
    }

    /* =====================================================================
     * WHICH REFUSAL, AND WHAT IT SAYS
     * ===================================================================== */
    {
        $p = planOf(['record_id' => fld('fa'),
                     'a_val' => fld('fa', '@UVASSERT={"assert":"[b_secret] = \'x\'"}'),
                     'b_secret' => fld('fb')]);
        $why = mayStart(rights(['forms' => ['fa' => '1', 'fb' => '0']]), $p)['why'];
        check('C5: it is refused as an ACCESS problem, not as unknown ownership',
            strpos($why, 'do not have access') !== false
            && strpos($why, 'could not be located') === false);
        // NAMED. Without this, the message change ships with no assertion at all
        // and the suite cannot tell which variant is live.
        check('C5: and the refusal names the instrument, so it is actionable',
            strpos($why, 'fb') !== false);
        check('C5: and does not name an instrument the user CAN read',
            strpos($why, 'fa') === false);

        // A RIGHTS ROW THAT COULD NOT BE READ IS NOT A STATEMENT ABOUT
        // INSTRUMENTS. barredForms() returns the whole entitlement in that case,
        // and now that the entitlement is the read set, printing it would
        // enumerate every instrument the run touches for a failure that has
        // nothing to do with any of them.
        $noForms = mayStart(rights(['forms' => 'not-an-array']), $p);
        check('C5: an unreadable rights row refuses',
            $noForms['ok'] === false);
        check('C5: and says so, rather than enumerating every instrument',
            strpos($noForms['why'], 'could not be read') !== false
            && strpos($noForms['why'], 'fb') === false);
    }

    /* =====================================================================
     * A FIELD THAT CANNOT BE PLACED
     *
     * The fail-closed arm, and it is newly REACHABLE: hostFields only ever held
     * forms that were determined, so nothing could set this flag before.
     *
     * The counter-argument was that the module already refuses such a rule
     * (`n|unlocatable`), so its instrument is never read. That is false —
     * scanPlan() builds $readSet from every live rule's `fields`
     * unconditionally, the unlocatable note does not remove the rule from
     * $live, and durableScanContext hands array_keys($plan['readSet']) to
     * getData. The value IS read, so refusing is the only answer consistent
     * with the rest of the file.
     * ===================================================================== */
    {
        $p = planOf(['record_id' => fld('fa'),
                     'ghost' => fld('', '@UVREQUIRED')]);
        check('C5 unplaceable: the field is still read, which is why it must be gated',
            in_array('ghost', $p['asked'], true));
        check('C5 unplaceable: it is recorded as NULL, not dropped from the map',
            array_key_exists('ghost', $p['ctx']['ownership'])
            && $p['ctx']['ownership']['ghost'] === null);
        $u = mayStart(rights(), $p);
        check('C5 unplaceable: and the scan is refused even with every right granted',
            $u['ok'] === false);
        check('C5 unplaceable: as unknown ownership, not as an access problem',
            strpos($u['why'], 'could not be located') !== false
            && strpos($u['why'], 'do not have access') === false);
        // NAMED, for the same reason the barred arm names instruments. This is
        // a fixable dictionary problem — the field exists, its form_name does
        // not — and a refusal saying only "at least one field" sends an
        // administrator through the whole dictionary.
        check('C5 unplaceable: and the refusal names the field',
            strpos($u['why'], 'ghost') !== false);
    }

    /* =====================================================================
     * CANCEL IS NOT READ, AND THIS IS THE ONE THAT KEEPS THE SLOT FREE
     *
     * Widening the entitlement would otherwise make a run that was legitimately
     * started before the deploy simultaneously unworkable, unreadable AND
     * uncancellable — while it holds active_slot = 1, so the whole project
     * answers busy. Short of switching the module off, the paths that release
     * a slot are finish() from a worker pass (gated by mayWork),
     * reapCancelled() (needs a successful cancel), and
     * ScanStore::expireAbandoned(), which the reap cron and Start run only
     * once the run has gone staleHours without progress. Until then nobody
     * could stop the run.
     *
     * mayCancel's own docblock forbids this shape — "Ownership would only add a
     * way for a wedged run to become unstoppable" — and keying it on instrument
     * entitlement rather than creator identity does not make it a different
     * shape. So cancel keeps the narrower host-only set.
     * ===================================================================== */
    {
        $A = 'INSPIRE\\UniversalValidator\\Scan\\ScanAuthorization';
        $p = planOf(['record_id' => fld('fa'),
                     'a_val' => fld('fa', '@UVASSERT={"assert":"[b_secret] = \'x\'"}'),
                     'b_secret' => fld('fb')]);
        $bar = rights(['forms' => ['fa' => '1', 'fb' => '0']]);

        // The host-only set, built the way ScanService::entitlement() builds
        // cancelForms — from the plan's hostFields, which is still populated.
        $cancelForms = [];
        foreach ($p['ctx']['plan']['hostFields'] as $hosts) {
            foreach ($hosts as $form => $_) $cancelForms[$form] = true;
        }
        $cancelForms = array_keys($cancelForms);
        check('C5 cancel: the two sets are genuinely different, or this proves nothing',
            $p['forms'] !== $cancelForms && in_array('fb', $p['forms'], true)
            && !in_array('fb', $cancelForms, true));
        check('C5 cancel: the barred designer may NOT work that run',
            $A::mayWork($bar, $p['forms'], null, $p['unknown'])['ok'] === false);
        check('C5 cancel: but they may still STOP it, so it cannot wedge the project',
            $A::mayCancel($bar, $cancelForms, null)['ok'] === true);

        // AND THROUGH ScanService ITSELF, not through a second copy of its loop.
        // The two checks above compute cancelForms here; mutating the real
        // entitlement() to feed cancel the WIDENED set would leave them green,
        // which is the exact weakness this suite exists to close elsewhere.
        // cancel() is the verb to drive: status() gates on mayRead first, so a
        // barred designer never reaches its mayCancel at all.
        $cm = new \UvEntModule();
        $cm->systemSettings = [\INSPIRE\UniversalValidator\Scan\ScanService::SYS_FLAG => '1'];
        $cm->projectSettings = [\INSPIRE\UniversalValidator\Scan\ScanService::PROJ_FLAG => '1',
                                'log-values' => ''];
        $cm->userReturn = new \ExternalModules\RightsUser(
            ['design' => true, 'data_export_tool' => '1', 'group_id' => null,
             'forms' => ['fa' => '1', 'fb' => '0']]);
        $cm->runRow = uv_run_row(['run_id' => '77', 'project_id' => '149',
            'phase' => 'scanning', 'fingerprint' => 'fp', 'manifest_total' => '10',
            'manifest_done' => '3', 'cursor_ordinal' => '3', 'lease_epoch' => '1',
            'detail_rows' => '2', 'detail_bytes' => '400', 'fence_open' => '9',
            'fence_target' => '9']);
        \REDCap::$dictionary = ['record_id' => fld('fa'),
                                'a_val' => fld('fa', ASSERT_ANNOT),
                                'b_secret' => fld('fb')];
        $stopped = (new \INSPIRE\UniversalValidator\Scan\ScanService($cm))->cancel(149, 77);
        // The store cannot serve the UPDATE, so the cancel does not SUCCEED -
        // what is asserted is that it was not refused as an ENTITLEMENT
        // question, which is the arm that would wedge the project.
        check('C5 cancel: ScanService does not refuse the stop on instrument access',
            $stopped['why'] === null || strpos((string) $stopped['why'], 'do not have access') === false);
        check('C5 cancel: and the same actor IS refused a read of the same run',
            strpos((string) (new \INSPIRE\UniversalValidator\Scan\ScanService($cm))
                ->status(149, 77)['why'], 'do not have access') !== false);
        // AND CANCEL IS STILL A GATE. It is narrower, not absent.
        check('C5 cancel: a user without design rights still cannot stop it',
            $A::mayCancel(rights(['design' => false]), $cancelForms, null)['ok'] === false);
        check('C5 cancel: nor one without full export rights',
            $A::mayCancel(rights(['data_export_tool' => '2']), $cancelForms, null)['ok'] === false);
        check('C5 cancel: nor one barred from the instrument the RULE lives on',
            $A::mayCancel(rights(['forms' => ['fa' => '0', 'fb' => '1']]),
                          $cancelForms, null)['ok'] === false);
    }

    /* =====================================================================
     * THE NULL ENCODING, DRIVEN THROUGH ScanService ITSELF
     *
     * The whole fail-closed property rests on one loop in ScanService turning
     * null and '' into a denial rather than into an omission. A test that copies
     * that loop asserts the copy; this one asks the real class, so mutating the
     * real loop reddens it.
     * ===================================================================== */
    {
        require_once __DIR__ . '/../php/ScanCapabilities.php';
        require_once __DIR__ . '/../php/Scan/Schema.php';
        require_once __DIR__ . '/../php/Scan/ScanDb.php';
        require_once __DIR__ . '/../php/Scan/DbError.php';
        require_once __DIR__ . '/../php/Scan/ScanStore.php';
        require_once __DIR__ . '/../php/Scan/ScanOutcome.php';
        require_once __DIR__ . '/../php/Scan/ScanPhase.php';
        require_once __DIR__ . '/../php/Scan/ScanPolicy.php';
        require_once __DIR__ . '/../php/Scan/Hmac.php';
        require_once __DIR__ . '/../php/Scan/ReasonCode.php';
        require_once __DIR__ . '/../php/Scan/SqlScanStore.php';
        require_once __DIR__ . '/../php/Scan/WorkerSlots.php';
        require_once __DIR__ . '/../php/Scan/ScanRetention.php';
        require_once __DIR__ . '/../php/Scan/RecordManifestSource.php';
        require_once __DIR__ . '/../php/Scan/SourceFence.php';
        require_once __DIR__ . '/../php/Scan/ScanPlanner.php';
        require_once __DIR__ . '/../php/Scan/WorkBudget.php';
        require_once __DIR__ . '/../php/Scan/UniqueFinalizer.php';
        require_once __DIR__ . '/../php/Scan/CatchUp.php';
        require_once __DIR__ . '/../php/Scan/RollupBuilder.php';
        require_once __DIR__ . '/../php/Scan/ScanPromotion.php';
        require_once __DIR__ . '/../php/Scan/ScanWorker.php';
        require_once __DIR__ . '/../php/Scan/ScanStoreUnavailable.php';
        require_once __DIR__ . '/../php/Scan/ScanService.php';

        // A module whose user is barred from fb and whose db answers nothing,
        // so start() reaches the entitlement gate and refuses there. What is
        // asserted is WHICH sentence comes back, which is only reachable if the
        // real loop turned the ownership map into the real set.
        $mod = new \UvEntModule();
        $mod->systemSettings = [\INSPIRE\UniversalValidator\Scan\ScanService::SYS_FLAG => '1'];
        $mod->projectSettings = [\INSPIRE\UniversalValidator\Scan\ScanService::PROJ_FLAG => '1',
                                 'log-values' => ''];
        \REDCap::$dictionary = ['record_id' => fld('fa'),
                                'a_val' => fld('fa', '@UVASSERT={"assert":"[b_secret] = \'x\'"}'),
                                'b_secret' => fld('fb')];
        $mod->userReturn = new \ExternalModules\RightsUser(
            ['design' => true, 'data_export_tool' => '1', 'group_id' => null,
             'forms' => ['fa' => '1', 'fb' => '0']]);
        $svc = new \INSPIRE\UniversalValidator\Scan\ScanService($mod);
        $started = $svc->start(149);
        check('C5 service: start() refuses the barred designer through the real loop',
            $started['ok'] === false);
        check('C5 service: and it is the access refusal, naming the instrument',
            strpos($started['why'], 'do not have access') !== false
            && strpos($started['why'], 'fb') !== false);

        // THE SAME PATH, unplaceable instead of barred: this is the null arm.
        \REDCap::$dictionary = ['record_id' => fld('fa'), 'ghost' => fld('', '@UVREQUIRED')];
        $mod2 = new \UvEntModule();
        $mod2->systemSettings = $mod->systemSettings;
        $mod2->projectSettings = $mod->projectSettings;
        $mod2->userReturn = new \ExternalModules\RightsUser(
            ['design' => true, 'data_export_tool' => '1', 'group_id' => null,
             'forms' => ['fa' => '1', 'fb' => '1']]);
        $svc2 = new \INSPIRE\UniversalValidator\Scan\ScanService($mod2);
        $s2 = $svc2->start(149);
        check('C5 service: a field that cannot be placed refuses through the real loop too',
            $s2['ok'] === false && strpos($s2['why'], 'could not be located') !== false);
    }

    /* =====================================================================
     * M12  THE PLAN IS BUILT ONCE PER REQUEST, AND ONLY FOR ITS READER
     *
     * A work request rebuilt the whole plan twice. scanPlan() now keeps what it
     * built in the memo its CALLER hands over (ScanService makes one per
     * request), keyed on everything that changes the answer. Proved by
     * marking the stored plan: a call served from the memo hands the mark
     * back, and one that rebuilt cannot.
     * ===================================================================== */
    {
        if (!class_exists('UvNamedUser', false)) {
            class UvNamedUser extends \ExternalModules\RightsUser {
                public $name;
                public function __construct(array $r, $name) { parent::__construct($r); $this->name = $name; }
                public function getUsername() { return $this->name; }
            }
        }
        \REDCap::$dictionary = ['record_id' => fld('fa'), 'a_val' => fld('fa', '@UVREQUIRED')];
        $full = ['design' => true, 'data_export_tool' => '1', 'group_id' => null, 'forms' => ['fa' => '1']];
        $v = new \INSPIRE\UniversalValidator\UniversalValidator();
        $v->projectIdReturn = 149;
        $v->projectSettings = ['log-values' => ''];
        $v->userReturn = new \UvNamedUser($full, 'alice');
        $memo = new \ArrayObject();
        $ask = function (array $over = [], $dag = null) use ($v, $memo) {
            return $v->durableScanContext(149, array_merge(['generation' => 1, 'runSeq' => 1,
                'valueCeiling' => 'locations', 'memo' => $memo], $over), $dag);
        };
        $first = $ask();
        check('M12 plan: the first ask builds a plan and keeps it in the memo it was handed',
            $first['ok'] === true && count($memo) === 1);
        // Mark what is kept. A rebuilt plan cannot carry this.
        foreach ($memo as $k => $p) { $p['fatal'] = 'SERVED FROM THE MEMO'; $memo[$k] = $p; }
        check('M12 plan: a second ask in the same request is served from the memo',
            $ask()['why'] === 'SERVED FROM THE MEMO');
        check('M12 plan: whatever generation it binds the evaluator to - the plan does not depend on it',
            $ask(['generation' => 9, 'runSeq' => 9])['why'] === 'SERVED FROM THE MEMO');
        $v->userReturn = new \UvNamedUser($full, 'bob');
        check('M12 plan: another reader gets a plan of their own - crossRefused and the rights are theirs',
            $ask()['ok'] === true && count($memo) === 2);
        check('M12 plan: so does another value ceiling',
            $ask(['valueCeiling' => 'raw'])['ok'] === true && count($memo) === 3);
        check('M12 plan: and another rights gate',
            $ask(['enforceFormRights' => true])['ok'] === true && count($memo) === 4);
        $ask([], '7');
        check('M12 plan: and another DAG filter', count($memo) === 5);
        check('M12 plan: with no memo handed over, nothing is kept and every ask builds',
            $v->durableScanContext(149, ['generation' => 1, 'runSeq' => 1, 'valueCeiling' => 'locations'])['ok']
            === true && count($memo) === 5);
        // THE CAPABILITY CENSUS a caller already took is the one the plan uses.
        $given = ['recordEnumeration' => ['state' => 'unavailable', 'via' => null, 'why' => 'GIVEN']];
        $capped = $v->durableScanContext(149, ['generation' => 1, 'runSeq' => 1, 'valueCeiling' => 'locations',
            'capabilities' => $given]);
        check('P1 plan: a capability answer the caller already has is used, not probed again',
            $capped['ok'] === true && $capped['plan']['policy']['mayScan'] === false
            && strpos(implode(' ', $capped['plan']['policy']['limits']), 'GIVEN') !== false);
    }

    /* =====================================================================
     * M8  THE FINGERPRINT GUARD COMPARES THE PROJECT'S DESIGN
     *
     * durableScanContext() handed the guard a structure that was [] on every
     * project without an event/instance rule, and no choice sets at all, so a
     * work request rebuilt the same two empty arrays whatever had changed.
     * Each case changes one thing about the project between two contexts and
     * asks whether the fingerprint ScanService::configurationNow() builds from
     * them moved: it must for what decides a finding, and must not for
     * anything else.
     * ===================================================================== */
    {
        $design = ['longitudinal' => true,
                   'eventsForms' => [41 => ['fa', 'fb'], 42 => ['fa']],
                   'repeating' => [42 => ['fa' => null]],
                   'missing' => 'UNK, Unknown'];
        $radio = function ($choices) {
            return array_merge(fld('fb', '', 'radio'), ['select_choices_or_calculations' => $choices]);
        };
        $dict = ['record_id' => fld('fa'),
                 'a_val' => fld('fa', '@UVREQUIRED={"when":"[b_pick] = \'1\'"}'),
                 'b_pick' => $radio('1, Yes | 2, No'),
                 'c_other' => fld('fc')];
        $fpOf = function ($d, array $dict) {
            \Project::$design = $d;
            $p = planOf($dict);
            \Project::$design = null;
            $ctx = $p['ctx'];
            return ['ctx' => $ctx, 'fp' => \INSPIRE\UniversalValidator\Scan\ScanPlanner::requestFingerprint([
                'rules' => $ctx['rules'], 'ownership' => $ctx['ownership'],
                'structure' => isset($ctx['structure']) ? $ctx['structure'] : [],
                'choices' => isset($ctx['choices']) ? $ctx['choices'] : [],
                'policy' => [], 'engine' => 'e'])];
        };
        $was = $fpOf($design, $dict);
        $moved = function ($d, array $dict) use ($fpOf, $was) { return $fpOf($d, $dict)['fp'] !== $was['fp']; };
        $s = $was['ctx']['structure'];
        $c = $was['ctx']['choices'];
        check('M8: the context carries the design of the fields the run reads',
            $was['ctx']['ok'] === true && $s['fields']['a_val'] === ['form' => 'fa', 'type' => 'text', 'validation' => '']
            && $s['fields']['b_pick']['type'] === 'radio' && !isset($s['fields']['c_other']));
        check('M8: and the project\'s events, their instruments and what repeats',
            $s['longitudinal'] === true && $s['events'] === ['41' => ['fa', 'fb'], '42' => ['fa']]
            && $s['repeating'] === ['42' => ['fa']]);
        check('M8: and the codes of the choice fields it reads, and the Missing Data Codes',
            $c === ['fields' => ['b_pick' => ['1', '2']], 'missing' => ['UNK']]);
        check('M8: an unchanged project builds the same fingerprint', !$moved($design, $dict));

        $d2 = $dict;
        $d2['a_val']['text_validation_type_or_show_slider_number'] = 'integer';
        check('M8: a read field given a validation moves it', $moved($design, $d2));
        $d2 = $dict;
        $d2['a_val']['field_type'] = 'notes';
        check('M8: so does a read field changing type', $moved($design, $d2));
        $d2 = $dict;
        $d2['b_pick'] = $radio('1, Yes | 2, No | 3, Maybe');
        check('M8: so does a code added to a choice field the run reads', $moved($design, $d2));
        check('M8: so does an instrument added to an event',
            $moved(array_merge($design, ['eventsForms' => [41 => ['fa', 'fb'], 42 => ['fa', 'fb']]]), $dict));
        check('M8: so does an event made to repeat whole',
            $moved(array_merge($design, ['repeating' => [42 => 'WHOLE']]), $dict));
        check('M8: so does an instrument that stops repeating',
            $moved(array_merge($design, ['repeating' => []]), $dict));
        check('M8: so does a Missing Data Code added',
            $moved(array_merge($design, ['missing' => "UNK, Unknown\nNA, Not applicable"]), $dict));
        check('M8: so does a project that could not be read at one end',
            $moved(null, $dict) && $fpOf(null, $dict)['fp'] === $fpOf(null, $dict)['fp']);
        check('M8: and a repeating setup that could not be read is not one where nothing repeats',
            $fpOf(array_merge($design, ['repeating' => []]), $dict)['fp']
            !== $fpOf(array_merge($design, ['repeating' => 'throw']), $dict)['fp']);

        $d2 = $dict;
        $d2['c_other']['text_validation_type_or_show_slider_number'] = 'date_ymd';
        $d2['d_new'] = fld('fc');
        check('M8: a field the run never reads can be edited, or added, without moving it',
            !$moved($design, $d2));
        $d2 = $dict;
        $d2['b_pick'] = $radio('2, No | 1, Yes, please');
        check('M8: nor do a choice field\'s labels, or the order its codes are shown in',
            !$moved($design, $d2));
        check('M8: nor the order REDCap lists an event\'s instruments in',
            !$moved(array_merge($design, ['eventsForms' => [42 => ['fa'], 41 => ['fb', 'fa']]]), $dict));

        // R5-4: THE FINGERPRINT MOVES ON A READ THAT FAILED, SO THE CONTEXT SAYS
        // WHICH. The two M8 checks above are why: a project that could not be
        // read, and a repeating setup that could not be read, build fingerprints
        // of their own, and ScanService would end a run on an unchanged project
        // for either. Each now comes back named in `unread`, and a project read
        // in full has none.
        check('R5-4: a project read in full has no configuration read that failed',
            $was['ctx']['unread'] === []);
        $blip = $fpOf(null, $dict);
        check('R5-4: a project that could not be built is named, design and codes both resting on it',
            $blip['fp'] !== $was['fp'] && $blip['ctx']['unread'] === ['the project\'s design']);
        $blip = $fpOf(array_merge($design, ['repeating' => 'throw']), $dict);
        check('R5-4: a repeating setup that could not be read is named',
            $blip['fp'] !== $was['fp'] && $blip['ctx']['unread'] === ['the repeating instruments and events']);
        $blip = $fpOf(array_merge($design, ['missing' => 'throw']), $dict);
        check('R5-4: Missing Data Codes that could not be read are named, not taken for none',
            $blip['fp'] !== $was['fp'] && $blip['ctx']['unread'] === ['the missing data codes']);
        // The event metadata the event/instance rules are checked against.
        \Project::$design = null;
        \INSPIRE\UniversalValidator\TemporalMetadata::load(149, $dict, $tmUnread);
        check('R5-4: event metadata that could not be read says so', $tmUnread === true);
        \Project::$design = $design;
        \INSPIRE\UniversalValidator\TemporalMetadata::load(149, $dict, $tmUnread);
        \Project::$design = null;
        check('R5-4: and event metadata read in full does not', $tmUnread === false);
    }

    /* =====================================================================
     * rv10b1-7  every setting that decides a verdict is a fingerprint input
     *
     * Each pair below is the same project with one setting changed between
     * the request that started a run and one that works it: the fingerprint
     * the run is held to must move, and must not move for a setting that
     * decides nothing the rules read.
     * ===================================================================== */
    {
        $fpWith = function (array $dict, array $settings = [], array $system = []) {
            $p = planOf($dict, ['settings' => $settings, 'system' => $system]);
            $ctx = $p['ctx'];
            return ['ok' => $ctx['ok'], 'structure' => isset($ctx['structure']) ? $ctx['structure'] : [],
                    'fp' => \INSPIRE\UniversalValidator\Scan\ScanPlanner::requestFingerprint([
                        'rules' => $ctx['rules'], 'ownership' => $ctx['ownership'],
                        'structure' => isset($ctx['structure']) ? $ctx['structure'] : [],
                        'choices' => isset($ctx['choices']) ? $ctx['choices'] : [],
                        'policy' => [], 'engine' => 'e'])];
        };
        $dateFld = function ($form, $ann) {
            return array_merge(fld($form, $ann), ['text_validation_type_or_show_slider_number' => 'date_ymd']);
        };

        // window-timezone: the day "notFuture" compares with.
        $win = ['record_id' => fld('fa'), 'seen' => $dateFld('fa', '@UVWINDOW={"notFuture":true}')];
        $utc = $fpWith($win, ['window-timezone' => 'UTC']);
        $tok = $fpWith($win, ['window-timezone' => 'Asia/Tokyo']);
        check('rv10b1-7: a project with a @UVWINDOW rule plans', $utc['ok'] === true && $tok['ok'] === true);
        check('rv10b1-7: its clock zone is in the structure',
            isset($utc['structure']['clockZone']['compare']) && $utc['structure']['clockZone']['compare'] === 'UTC'
            && $tok['structure']['clockZone']['compare'] === 'Asia/Tokyo');
        check('rv10b1-7: "window-timezone" changed mid-run moves the fingerprint', $utc['fp'] !== $tok['fp']);
        check('rv10b1-7: and the same zone twice does not', $utc['fp'] === $fpWith($win, ['window-timezone' => 'UTC'])['fp']);
        $plain = ['record_id' => fld('fa'), 'a_val' => fld('fa', '@UVREQUIRED')];
        check('rv10b1-7: a project no rule of which reads the clock may change the zone freely',
            $fpWith($plain, ['window-timezone' => 'UTC'])['fp'] === $fpWith($plain, ['window-timezone' => 'Asia/Tokyo'])['fp']
            && !isset($fpWith($plain)['structure']['clockZone']));

        // window-week-start: written on the rule, so its revision moves.
        $week = ['record_id' => fld('fa'), 'seen' => $dateFld('fa', '@UVWINDOW={"period":"week"}')];
        $mon = $fpWith($week, ['window-week-start' => 'monday']);
        $sun = $fpWith($week, ['window-week-start' => 'sunday']);
        check('rv10b1-7: "window-week-start" changed mid-run moves the fingerprint',
            $mon['ok'] === true && $mon['fp'] !== $sun['fp']);

        // reference-data-dir: the table a z-score is read from.
        $refDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'uv_fpref_' . bin2hex(random_bytes(6));
        mkdir($refDir);
        $rows = array_fill(0, 1827, [1, 6.6, 0.1]);
        $table = json_encode(['format' => 'uv-lms-1', 'scale' => 1, 'first' => 0, 'male' => $rows, 'female' => $rows]);
        file_put_contents($refDir . DIRECTORY_SEPARATOR . 'flat.json', $table);
        file_put_contents($refDir . DIRECTORY_SEPARATOR . 'index.json', json_encode(['format' => 'uv-references-1',
            'references' => ['who-wfa' => ['title' => 'A flat test table', 'file' => 'flat.json',
                'sha256' => hash('sha256', $table), 'measure' => 'weight', 'unit' => 'kg', 'axis' => 'age',
                'axisUnit' => 'days', 'lookup' => 'round', 'valid' => ['min' => '0', 'below' => '1826.25'],
                'adjust' => 'none']]]));
        $SEX = array_merge(fld('fa', '', 'radio'), ['select_choices_or_calculations' => '1, Male | 2, Female']);
        $rng = ['record_id' => fld('fa'), 'sex' => $SEX,
                'age_days' => array_merge(fld('fa'), ['text_validation_type_or_show_slider_number' => 'integer']),
                'weight' => array_merge(fld('fa', '@UVRANGE={"reference":"who-wfa","sex":"[sex]","male":"1",'
                    . '"female":"2","age":{"days":"[age_days]"},"soft":[-2,2],"hard":[-5,5]}'),
                    ['text_validation_type_or_show_slider_number' => 'number_1dp'])];
        $bundled = $fpWith($rng);
        $extra = $fpWith($rng, [], ['reference-data-dir' => $refDir]);
        check('rv10b1-7: a project with a @UVRANGE rule plans under either folder',
            $bundled['ok'] === true && $extra['ok'] === true);
        check('rv10b1-7: the reference it reads is in the structure, without its folder\'s path',
            isset($bundled['structure']['references']['who-wfa']['sha256'])
            && $bundled['structure']['references']['who-wfa']['dir'] === 'bundled'
            && $extra['structure']['references']['who-wfa']['dir'] === 'extra'
            && strpos(json_encode($extra['structure']), basename($refDir)) === false);
        check('rv10b1-7: "reference-data-dir" changed mid-run, replacing the table, moves the fingerprint',
            $bundled['fp'] !== $extra['fp']);
        check('rv10b1-7: the same folder twice does not',
            $extra['fp'] === $fpWith($rng, [], ['reference-data-dir' => $refDir])['fp']);
        $twin = $refDir . '_twin';
        mkdir($twin);
        foreach (['flat.json', 'index.json'] as $f) copy($refDir . DIRECTORY_SEPARATOR . $f, $twin . DIRECTORY_SEPARATOR . $f);
        check('rv10b1-7: nor does a second folder holding the same tables',
            $extra['fp'] === $fpWith($rng, [], ['reference-data-dir' => $twin])['fp']);
        check('rv10b1-7: and a project no rule of which names a reference may move the folder freely',
            $fpWith($plain)['fp'] === $fpWith($plain, [], ['reference-data-dir' => $refDir])['fp']);

        // W10BF-4: A FOLDER THAT COULD NOT BE READ IS AN UNREAD CONFIGURATION,
        // NOT A RULE PROBLEM (review R5-4). It made every @UVRANGE rule a
        // configuration error, and a scan went on reporting rules the next
        // read could check. The refusal stays (the rule cannot be checked);
        // the context names the read, and ScanService asks again.
        $unreadOf = function (array $system, array $throws = []) use ($rng) {
            // A project read in full, so the folder is the only read in question.
            \Project::$design = ['longitudinal' => false, 'eventsForms' => [41 => ['fa']],
                                 'repeating' => [], 'missing' => ''];
            $c = planOf($rng, ['system' => $system, 'systemThrows' => $throws])['ctx'];
            \Project::$design = null;
            return ['unread' => isset($c['unread']) ? $c['unread'] : null,
                    'problems' => json_encode(isset($c['problems']) ? $c['problems'] : [])];
        };
        $read = $unreadOf(['reference-data-dir' => $refDir]);
        check('W10BF-4: a reference folder read in full leaves nothing unread', $read['unread'] === []);
        // rvc2-3: A FOLDER THAT IS NOT THERE IS THE CONFIGURATION. W10BF-4
        // read it as unread, so while the setting named a folder that does
        // not exist every such project was refused Start and every work
        // request did nothing; a rule problem, as before W10BF-4.
        $gone = $unreadOf(['reference-data-dir' => $refDir . '_gone']);
        check('rvc2-3: a folder that does not exist is no unread configuration',
            $gone['unread'] === []);
        check('rvc2-3: the rule is a rule problem, saying the folder has no index.json',
            strpos($gone['problems'], 'the folder has no index.json') !== false);
        $empty = $refDir . '_empty';
        mkdir($empty);
        $noIndex = $unreadOf(['reference-data-dir' => $empty]);
        check('rvc2-3: nor is a folder with no index.json in it',
            $noIndex['unread'] === [] && strpos($noIndex['problems'], 'the folder has no index.json') !== false);
        check('W10BF-4: a "reference-data-dir" setting that could not be read is named as unread',
            $unreadOf([], ['reference-data-dir' => true])['unread'] === ['the growth reference folder']);
        $noTable = $refDir . '_notable';
        mkdir($noTable);
        copy($refDir . DIRECTORY_SEPARATOR . 'index.json', $noTable . DIRECTORY_SEPARATOR . 'index.json');
        $nt = $unreadOf(['reference-data-dir' => $noTable]);
        check('rvc2-3: a table its index names that is not in the folder is no unread configuration either',
            $nt['unread'] === [] && strpos($nt['problems'], 'is not in its folder') !== false);
        // Only a file that is there and will not open is a read that failed.
        stream_wrapper_register('uvfiles', 'UvFilesWrapper');
        // a stream is refused as a reference folder (RNG-3) unless a test names it
        \INSPIRE\UniversalValidator\GrowthReference::streamForTests('uvfiles');
        \UvFilesWrapper::$files = ['uvfiles://shut/index.json' => false];
        $shut = $unreadOf(['reference-data-dir' => 'uvfiles://shut']);
        check('W10BF-4: an index.json that is there and will not open is named as unread',
            $shut['unread'] === ['the growth reference folder']);
        check('W10BF-4: and the rule is still refused, saying why',
            strpos($shut['problems'], 'index.json could not be opened') !== false);
        \UvFilesWrapper::$files = [
            'uvfiles://tbl/index.json' => file_get_contents($refDir . DIRECTORY_SEPARATOR . 'index.json'),
            'uvfiles://tbl/flat.json' => false,
        ];
        check('W10BF-4: a table its index names that is there and will not open is named as unread',
            $unreadOf(['reference-data-dir' => 'uvfiles://tbl'])['unread'] === ['the growth reference folder']);
        stream_wrapper_unregister('uvfiles');
        \INSPIRE\UniversalValidator\GrowthReference::streamForTests(null);
        @rmdir($empty);
        $badJson = $refDir . '_badjson';
        mkdir($badJson);
        file_put_contents($badJson . DIRECTORY_SEPARATOR . 'index.json', '{"format": ');
        $bad = $unreadOf(['reference-data-dir' => $badJson]);
        check('W10BF-4: an index that was read and is not JSON is a decision, a rule problem and not unread',
            $bad['unread'] === [] && strpos($bad['problems'], 'not valid JSON') !== false);
        // Read once per request: a second read that fails between compiling
        // the rules and judging a record must not judge it by the bundled tables.
        $rm = new \INSPIRE\UniversalValidator\UniversalValidator();
        $rm->systemSettings = ['reference-data-dir' => $refDir];
        $rd = new \ReflectionMethod($rm, 'referenceDir');
        $rd->setAccessible(true);
        $first = $rd->invoke($rm, 149);
        $rm->systemThrowFor = ['reference-data-dir' => true];
        $second = $rd->invoke($rm, 149);
        $cu = new \ReflectionProperty($rm, 'configUnread');
        $cu->setAccessible(true);
        check('W10BF-4: the folder read once is the folder for the rest of the request, though a later read fails',
            $first === $refDir && $second === $refDir && $cu->getValue($rm) === []);
        foreach ([$refDir, $twin, $noTable, $badJson] as $d) {
            foreach (['flat.json', 'index.json'] as $f) @unlink($d . DIRECTORY_SEPARATOR . $f);
            @rmdir($d);
        }
    }

    // rvc2-3: EVERY INSTRUMENT OF THE PROJECT, for a Stop whose rules cannot
    // be read. From the dictionary only, and nothing when any row of it is
    // not one an instrument can be named from: a Stop that asked a shorter
    // list than the project has would let a barred reader stop the run.
    $instrumentsOf = function ($dict) {
        \REDCap::$dictionary = $dict;
        $im = new \INSPIRE\UniversalValidator\UniversalValidator();
        $im->projectIdReturn = 149;
        return $im->scanProjectInstruments(149);
    };
    check('rvc2-3: the project\'s instruments are every form the dictionary names, once each',
        $instrumentsOf(['record_id' => fld('fa'), 'b' => fld('fb'), 'c' => fld('fa')]) === ['fa', 'fb']);
    check('rvc2-3: a dictionary row with no form names no list at all',
        $instrumentsOf(['record_id' => fld('fa'), 'b' => fld('')]) === null
        && $instrumentsOf(['record_id' => fld('fa'), 'b' => ['field_type' => 'text']]) === null);
    check('rvc2-3: nor does a dictionary that cannot be read',
        $instrumentsOf([]) === null && $instrumentsOf(null) === null);

    echo "scan_entitlement_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
