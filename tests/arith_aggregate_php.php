<?php
/** arith_aggregate_php.php: an aggregate or a binding inside arithmetic, through the module (harness of
 *  tests/temporal_integration_php.php). The page, the save audit and the scan read a Missing Data Code in an
 *  aggregated entry as not entered, and a decimal comma with its comma (red team 2026-11-25, RT-E1 and RT-E7),
 *  and a binding is held to the field kinds a [field] is (RT-E2). VERBOSE=1 prints each case. */
namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }

    class AbstractExternalModule {
        /** The legacy one-request scan (tests/support/scan_facade.php, QUA-3). */
        public function scanProject(...$a) { return \INSPIRE\UniversalValidator\scan_project($this, ...$a); }
        public $logCalls = []; public $subSettings = []; public $projectSettings = [];
        public $systemSettings = []; public $projectIdReturn = null;
        public function getSubSettings($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            return $e ? $this->subSettings : [];
        }
        public function getProjectSetting($k, $pid = null) {
            $e = ($pid !== null && $pid !== '') ? $pid : $this->projectIdReturn;
            if (!$e) return null;
            return isset($this->projectSettings[$k]) ? $this->projectSettings[$k] : null;
        }
        public function getSystemSetting($k) { return $k==='log-hmac-key'?str_repeat('a',64):null; }
        public function setSystemSetting($k, $v) {}
        public function getProjectId() { return $this->projectIdReturn; }
        public function getUrl($p) { return '/x/' . $p; }
        public function log($m, $p = []) { $this->logCalls[] = [$m, $p]; return count($this->logCalls); }
        public function initializeJavascriptModuleObject() { return '<script></script>'; }
        public function getJavascriptModuleObjectName() { return 'EM.T.UV'; }
        public function getUser() {
            $u = isset($GLOBALS['__TEST_USER']) ? $GLOBALS['__TEST_USER'] : null;
            return $u === null ? null : new TestUser($u);
        }
    }
    class TestUser {
        private $n; public function __construct($n) { $this->n = $n; }
        public function getUsername() { return $this->n; }
        public function hasDesignRights() { return true; }
    }
}

namespace {
    class REDCap {
        public static $data = []; public static $dictionary = []; public static $rights = [];

        /**
         * PER-001 instrumentation: every \REDCap::getData() the module makes.
         * A save on an instrument with neither a rule nor a dependant must read
         * NOTHING, so this counter staying at 0 is the assertion.
         */
        public static $getDataCalls = 0; public static $readParams = [];

        /**
         * H-04. 'ok' returns the fixture; the other three are the distinct read
         * failures that used to be indistinguishable from an empty record.
         *   'throw'    the API raised
         *   'nonarray' the API answered something that is not an array
         *   'norecord' the read succeeded but this record is not in the result
         */
        public static $getDataMode = 'ok';

        /**
         * M-01. null models a build/project where the instrument-event mapping
         * cannot be established — the module must then NOT claim 'missing'.
         */
        public static $eventMappings = null;
        public static $repeats = [];
        public static function getRepeatingFormsEvents($pid) { return self::$repeats; }

        public static function getData($p) {
            self::$getDataCalls++; self::$readParams[]=$p;
            if (self::$getDataMode === 'throw') throw new \RuntimeException('simulated getData failure');
            if (self::$getDataMode === 'nonarray') return false;
            if (self::$getDataMode === 'norecord') return ['999' => [1 => ['record_id' => '999']]];
            $data=self::$data;
            if (isset($p['records'])) $data=array_intersect_key($data,array_fill_keys($p['records'],true));
            if (!empty($p['events'])) foreach($data as &$record){
                $keepEvents=array_fill_keys($p['events'],true);
                foreach($record as $event=>$row)if($event!=='repeat_instances'&&!isset($keepEvents[$event]))unset($record[$event]);
                if(isset($record['repeat_instances']))$record['repeat_instances']=array_intersect_key($record['repeat_instances'],$keepEvents);
            }unset($record);
            if (!empty($p['fields'])) {
                $keep=array_fill_keys($p['fields'],true);
                foreach($data as &$record)foreach($record as $event=>&$row){
                    if($event==='repeat_instances'){foreach($row as &$forms)foreach($forms as &$instances)foreach($instances as &$values)$values=array_intersect_key($values,$keep);unset($forms,$instances,$values);}
                    else $row=array_intersect_key($row,$keep);
                }unset($record,$row);
            }
            return $data;
        }
        public static function getDataDictionary($pid, $f = 'array') {
            if (!$pid) throw new \RuntimeException('needs pid');
            return self::$dictionary;
        }
        public static function getUserRights($pid = null, $u = null) { return self::$rights; }
        public static function getGroupNames($a = false, $b = null) { return $b === null ? [] : ''; }
        public static function getRecordIdField() { return 'record_id'; }
        public static function getInstrumentEventMappings($pid = null) { return self::$eventMappings; }
    }
    class Project {
        public static $codes = '';
        public $project; public $forms;
        public function __construct($pid) { $this->project = ['missing_data_codes' => self::$codes]; $this->forms = ['fa' => [], 'fb' => [], 'fc' => []]; }
    }
    require_once __DIR__ . '/../UniversalValidator.php';
    require_once __DIR__ . '/support/scan_facade.php';

    $n = 0; $fail = 0;
    function check($label, $cond) {
        global $n, $fail; $n++;
        if (!$cond) { $fail++; fwrite(STDERR, "FAIL: $label\n"); }
    }

    const PID = 700;
    /** Every form readable, so nothing below is ever refused for RIGHTS reasons
     *  (crossform_php.php owns that axis) — a refusal here is a RESOLUTION one. */
    $RIGHTS = ['nurse' => ['forms' => ['fa' => '1', 'fb' => '1', 'fc' => '1']]];

    /** A text-field dictionary: field => form, plus optional annotations. */
    function dict(array $formOf, array $ann = []) {
        $d = [];
        foreach ($formOf as $f => $form) {
            $d[$f] = ['field_type' => 'text', 'form_name' => $form,
                      'field_annotation' => isset($ann[$f]) ? $ann[$f] : ''];
        }
        return $d;
    }
    /** The cross-form constraint under test, hard-blocking so a false verdict would bite. */
    function tag($expr) {
        return '@UVASSERT={"assert":"' . $expr . '","message":"cross-form","blockSave":"hard"}';
    }
    /** The three-field layout most sections use: host on fa, referenced on fb. */
    function crossDict($hostForm = 'fa', $refForm = 'fb') {
        return dict(['record_id' => 'fa', 'a_val' => $hostForm, 'b_open' => $refForm],
                    ['a_val' => tag('[a_val]=[b_open]')]);
    }

    function mkMod($dict, $rights, $data, $subs = [], $user = 'nurse') {
        $GLOBALS['__TEST_USER'] = $user;
        $m = new \INSPIRE\UniversalValidator\UniversalValidator();
        $m->subSettings = $subs; $m->projectSettings = ['log-values' => ''];
        $m->projectIdReturn = PID;
        \REDCap::$dictionary = $dict; \REDCap::$rights = $rights; \REDCap::$data = $data;
        \REDCap::$getDataCalls = 0; \REDCap::$readParams=[]; \REDCap::$getDataMode = 'ok'; \REDCap::$eventMappings = null;
        return $m;
    }
    function render($m, $form, $rec = '1', $evt = 1, $inst = 1) {
        ob_start();
        $m->redcap_data_entry_form_top(PID, $rec, $form, $evt, null, $inst);
        $html = ob_get_clean();
        preg_match('#application/json" id="inspire-validator-config">(.*?)</script>#s', $html, $mm);
        return ['html' => $html, 'raw' => isset($mm[1]) ? $mm[1] : '',
                'cfg' => json_decode(isset($mm[1]) ? $mm[1] : 'null', true)];
    }
    function ruleOf($p, $f) {
        foreach ((isset($p['cfg']['rules']) ? $p['cfg']['rules'] : []) as $r) {
            if (in_array($f, isset($r['fields']) ? $r['fields'] : [], true)) return $r;
        }
        return null;
    }
    function assertAst($p, $f) {
        $r = ruleOf($p, $f);
        return json_encode(($r && isset($r['assertAst'])) ? $r['assertAst'] : null);
    }
    /** The 'deferredWhy' strings the page carries, flattened for matching. */
    function why($p, $f) {
        $r = ruleOf($p, $f);
        return ($r && isset($r['deferredWhy']) && is_array($r['deferredWhy'])) ? $r['deferredWhy'] : [];
    }
    function logsOf($m, $type) {
        return array_values(array_filter($m->logCalls, function ($c) use ($type) { return $c[0] === $type; }));
    }
    function invalid($m) { return logsOf($m, 'invalid-id-saved'); }
    function unconf($m)  { return logsOf($m, 'uvalidate-unconfigurable'); }
    /**
     * How many entries of $list carry $needle. $list is either a list of arrays
     * (log params, scan rows) read at $key, or a plain list of strings (the
     * deferredWhy notices), in which case $key is ignored.
     */
    function saying(array $list, $key, $needle) {
        return count(array_filter($list, function ($e) use ($key, $needle) {
            $s = is_array($e) ? (isset($e[$key]) ? (string) $e[$key] : '') : (string) $e;
            return $s !== '' && strpos($s, $needle) !== false;
        }));
    }


    function temporal($expression, $references=null, $type='UVASSERT') {
        $rule=$type==='UVUNIQUE'?['scope'=>'record']:['assert'=>$expression];
        if($references!==null)$rule['references']=$references;
        $dd=dict(['record_id'=>'fa','a_val'=>'fa','b_open'=>'fb','key_a'=>'fa','key_b'=>'fb','unrelated'=>'fc'],['a_val'=>'@'.$type.'='.json_encode($rule)]);
        $data=[1=>[1=>['record_id'=>'1'],2=>['record_id'=>'1'],'repeat_instances'=>[
            1=>['fa'=>[1=>['a_val'=>'10','key_a'=>'A','fa_complete'=>'2'],3=>['a_val'=>'12','key_a'=>'B','fa_complete'=>'2']],
                'fb'=>[2=>['b_open'=>'11','key_b'=>'A','fb_complete'=>'2'],4=>['b_open'=>'9','key_b'=>'B','fb_complete'=>'2']]],
            2=>['fa'=>[1=>['a_val'=>'8','key_a'=>'A','fa_complete'=>'2']]]]]];
        $m=mkMod($dd,$GLOBALS['RIGHTS'],$data);$m->projectSettings['enable-event-instance-refs']=true;
        REDCap::$repeats=[1=>['fa'=>'','fb'=>''],2=>['fa'=>'']];
        REDCap::$eventMappings=[['event_id'=>1,'form'=>'fa'],['event_id'=>1,'form'=>'fb'],['event_id'=>2,'form'=>'fa']];
        $GLOBALS['Proj']=(object)['project_id'=>PID,'longitudinal'=>true,
            'eventInfo'=>[1=>['unique_event_name'=>'baseline_arm_1','arm_num'=>1],2=>['unique_event_name'=>'followup_arm_1','arm_num'=>1]],
            'eventsForms'=>[1=>['fa','fb'],2=>['fa']]];
        return $m;
    }

    // ---- red team: an aggregate inside arithmetic ---------------------------------------------
    $arith=function($expr,$refs,$codes,$b4,$validation='integer'){
        Project::$codes=$codes;
        $m=temporal($expr,$refs);
        foreach(['a_val','b_open'] as $f)REDCap::$dictionary[$f]['text_validation_type_or_show_slider_number']=$validation;
        $m->projectSettings['enable-condition-arithmetic']=true;
        REDCap::$data[1]['repeat_instances'][1]['fb'][4]['b_open']=$b4;
        return $m;
    };
    /* The page's verdict: its compiled tree through TemporalLogic::evaluate (the parity twin of
       QRID_temporalEvaluate), the live a_val read as the page reads it. */
    $page=function($p,$aVal){
        $r=ruleOf($p,'a_val');if(!$r||!isset($r['assertAst']))return 'no tree: '.json_encode($r);
        $v=\INSPIRE\UniversalValidator\TemporalLogic::evaluate($r['assertAst'],function($f,$c)use($aVal){return $f==='a_val'?$aVal:'';},true,false);
        return $v;
    };
    $sum=['s'=>['field'=>'b_open','event'=>'baseline_arm_1','aggregate'=>'sum']];
    $avg=['s'=>['field'=>'b_open','event'=>'baseline_arm_1','aggregate'=>'average']];
    foreach([
        ['MDC -99 in a summed entry', '[a_val]+{s}>=15', $sum, "-99, Not done", '-99', 'integer'],
        ['MDC -99 in an averaged entry', '[a_val]+{s}>=15', $avg, "-99, Not done", '-99', 'integer'],
        ['MDC UNK in a summed entry', '[a_val]+{s}>=15', $sum, "UNK, Unknown", 'UNK', 'integer'],
        ['comma decimal in a summed entry', '[a_val]+{s}>=15', $sum, '', '9,5', 'number_comma_decimal'],
        ['control: plain number', '[a_val]+{s}>=15', $sum, "-99, Not done", '9', 'integer'],
        ['MDC 999 in a maximum', '[a_val]+{s}<=30', ['s'=>['field'=>'b_open','event'=>'baseline_arm_1','aggregate'=>'maximum']], "999, Not asked", '999', 'integer'],
        ['MDC -99 in a populated-count', '[a_val]+{s}*0+{s}<=11', ['s'=>['field'=>'b_open','event'=>'baseline_arm_1','aggregate'=>'populated-count']], "-99, Not done", '-99', 'integer'],
        ['direct reference to the same entry: MDC is no answer on both', '[a_val]+[baseline_arm_1][b_open][4]>=15', null, "-99, Not done", '-99', 'integer'],
        // excludeCurrent reads the entries from one pool per record (AddressResolver::pooled, summary)
        ['MDC -99 in a summed entry, read from the pool', '[a_val]+{s}>=15', ['s'=>['field'=>'b_open','event'=>'baseline_arm_1','aggregate'=>'sum','excludeCurrent'=>true]], "-99, Not done", '-99', 'integer'],
        ['comma decimal in a summed entry, read from the pool', '[a_val]+{s}>=15', ['s'=>['field'=>'b_open','event'=>'baseline_arm_1','aggregate'=>'sum','excludeCurrent'=>true]], '', '9,5', 'number_comma_decimal'],
        // with no arithmetic, the page's aggregate is built from the entries baked into its tree
        ['MDC -99 in a sum compared with no arithmetic', '[a_val]<={s}', $sum, "-99, Not done", '-99', 'integer'],
        // < > <= >= read a code as a blank by themselves (ASSERT-6); "=" reads it as written outside arithmetic and sums
        ['MDC -99 in a sum compared by "=", no arithmetic', '[a_val]=10 and {s}=11', $sum, "-99, Not done", '-99', 'integer'],
        ['MDC -99 in a summed entry compared by "="', '[a_val]+{s}=21', $sum, "-99, Not done", '-99', 'integer'],
        ['direct reference compared by "=": MDC is no answer in arithmetic', '[a_val]+[baseline_arm_1][b_open][4]=15', null, "-99, Not done", '-99', 'integer'],
    ] as list($label,$expr,$refs,$codes,$b4,$val)){
        $m=$arith($expr,$refs,$codes,$b4,$val);
        $p=render($m,'fa');
        $pv=$page($p,'10');
        $m->redcap_save_record(PID,'1','fa',1,null,null,null,1);
        $sv=count(invalid($m))?'violation logged':(count(unconf($m))?'unconfigurable: '.json_encode(array_map(function($c){return $c[1]['why']??$c[1];},unconf($m))):'pass');
        $res=$m->scanProject(PID);
        $scan=count($res['violations']).' violation(s), '.count($res['unconfigurable']).' rule problem(s)';
        $tree=ruleOf($p,'a_val');
        if(getenv('VERBOSE'))echo "$label\n  page tree: ".json_encode($tree['assertAst']??null)."\n  page verdict on a_val=10: ".var_export($pv,true)."\n  save audit: $sv\n  scan: $scan\n";
        // both leaving the rule unchecked (the page deferred, the audit a rule problem) is agreement
        $agree=($pv===true&&$sv==='pass')||($pv===false&&$sv==='violation logged')||((is_string($pv)&&strpos($pv,'"deferred":true')!==false)&&strpos($sv,'unconfigurable')===0);
        check($label.': page and save audit agree (page '.var_export($pv,true).', audit '.$sv.')',$agree);
        // a_val is 10 and the other entry 11: every row holds once a code is skipped and a comma read
        check($label.': the save audit finds the rule holds ('.$sv.')',$sv==='pass');
        // the scan reads the saved entries from one pool per record (AddressResolver::summary)
        $saved=count(array_filter($res['violations'],function($v){return (string)$v['record']==='1'&&(int)$v['event_id']===1&&(int)$v['instance']===1&&$v['field']==='a_val';}));
        check($label.': the scan agrees with the save audit on the saved entry ('.$saved.' violation(s), audit '.$sv.')',
            ($sv==='violation logged')===($saved===1)&&$saved<=1&&(strpos($sv,'unconfigurable')===0)===(count($res['unconfigurable'])>0));
    }
    // A field that can hold text is refused inside arithmetic (conditionKindProblem). key_b is a
    // Text field with no validation: as a qref it is refused; as a binding it should be too.
    foreach([
        ['a qref to a text field', '[a_val]+[baseline_arm_1][key_b][2]>0', null],
        ['a binding to a text field', '[a_val]+{k}>0', ['k'=>['field'=>'key_b','event'=>'baseline_arm_1','instance'=>2]]],
        ['a sum binding over a text field', '[a_val]+{k}>0', ['k'=>['field'=>'key_b','event'=>'baseline_arm_1','aggregate'=>'sum']]],
        ['a binding to a date field without "type"', '[a_val]+{k}>0', ['k'=>['field'=>'key_b','event'=>'baseline_arm_1','instance'=>2]], 'date_ymd'],
    ] as $row){
        list($label,$expr,$refs)=$row;
        $m=$arith($expr,$refs,'','9');
        if(isset($row[3]))REDCap::$dictionary['key_b']['text_validation_type_or_show_slider_number']=$row[3];
        $r=ruleOf(render($m,'fa'),'a_val');
        if(getenv('VERBOSE'))echo "$label: configError=".json_encode($r['configError']??null)."\n";
        check($label.' is refused at save time',$r&&!empty($r['configError']));
    }
    // A count of entries is a number whatever the field holds.
    foreach(['count','populated-count','distinct-count'] as $agg){
        $m=$arith('[a_val]+{k}>0',['k'=>['field'=>'key_b','event'=>'baseline_arm_1','aggregate'=>$agg]],'','9');
        $r=ruleOf(render($m,'fa'),'a_val');
        check('a '.$agg.' binding over a text field is a number in arithmetic ('.json_encode($r['configError']??null).')',$r&&empty($r['configError']));
    }
    // A number past the digit limit in a comparison with an event reference: the save audit names
    // the limit, and does so beside an entry not saved yet, where an unresolved reference is skipped (RT-S8).
    $big='1'.str_repeat('0',2100);
    foreach([
        ['alone', '[a_val]*[baseline_arm_1][b_open][4]*[baseline_arm_1][b_open][4]>1'],
        ['beside an entry not saved yet', '[a_val]*[baseline_arm_1][b_open][4]*[baseline_arm_1][b_open][4]>1 or [baseline_arm_1][b_open][9]>1'],
    ] as list($label,$expr)){
        $m=$arith($expr,null,'',$big,'number');
        $m->redcap_save_record(PID,'1','fa',1,null,null,null,1);
        $whys=array_map(function($c){return (string)($c[1]['why']??json_encode($c[1]));},unconf($m));
        if(getenv('VERBOSE'))echo "digit limit $label: ".json_encode($whys)."\n";
        check('digit limit '.$label.': the save audit names it ('.json_encode($whys).')',count(invalid($m))===0&&saying($whys,null,'longer than '.\INSPIRE\UniversalValidator\ExactDecimal::MAX_DIGITS.' digits')===1);
    }
    // An elapsed time is a number of units, so it is an operand of arithmetic; a date is not
    // (integration 10). d2 on fb is 70 days after d1 on fa: 70 / 7 = 10 weeks.
    $elapsed=function($expr,$aVal,$refs){
        $m=temporal($expr,$refs);
        $m->projectSettings['enable-condition-arithmetic']=true;
        REDCap::$dictionary['a_val']['text_validation_type_or_show_slider_number']='integer';
        REDCap::$dictionary['d1']=['field_type'=>'text','form_name'=>'fa','field_annotation'=>'','text_validation_type_or_show_slider_number'=>'date_ymd'];
        REDCap::$dictionary['d2']=['field_type'=>'text','form_name'=>'fb','field_annotation'=>'','text_validation_type_or_show_slider_number'=>'date_ymd'];
        REDCap::$data[1]['repeat_instances'][1]['fa'][1]['d1']='2026-01-01';
        REDCap::$data[1]['repeat_instances'][1]['fa'][1]['a_val']=$aVal;
        REDCap::$data[1]['repeat_instances'][1]['fb'][2]['d2']='2026-03-12';
        return $m;
    };
    $ga=['ga'=>['field'=>'d2','event'=>'baseline_arm_1','instance'=>2,'type'=>'date','elapsedFrom'=>'[d1]','unit'=>'days']];
    foreach([['10','pass'],['12','violation logged']] as list($aVal,$want)){
        $m=$elapsed('abs({ga} / 7 - [a_val]) <= 1',$aVal,$ga);
        $p=render($m,'fa');
        $r=ruleOf($p,'a_val');
        check('elapsed: an elapsed time in arithmetic is accepted ('.json_encode($r['configError']??null).')',$r&&empty($r['configError']));
        $m->redcap_save_record(PID,'1','fa',1,null,null,null,1);
        $sv=count(invalid($m))?'violation logged':(count(unconf($m))?'unconfigurable: '.json_encode(array_map(function($c){return $c[1]['why']??$c[1];},unconf($m))):'pass');
        check('elapsed: 70 days is 10 weeks, against a_val = '.$aVal.': '.$want.' (got '.$sv.')',$sv===$want);
        // the page reads d1 and a_val live, on the form being entered
        $pv=isset($r['assertAst'])?\INSPIRE\UniversalValidator\TemporalLogic::evaluate($r['assertAst'],function($f,$c)use($aVal){return $f==='a_val'?$aVal:($f==='d1'?'2026-01-01':'');},true,false):'no tree';
        if(getenv('VERBOSE'))echo 'elapsed tree: '.json_encode($r['assertAst']??null)."\n";
        check('elapsed: and the page agrees on a_val = '.$aVal.' (got '.var_export($pv,true).', tree '.json_encode($r['assertAst']??null).')',$pv===($want==='pass'));
    }
    $m=$elapsed('{dd} + 1 > 0','10',['dd'=>['field'=>'d2','event'=>'baseline_arm_1','instance'=>2,'type'=>'date']]);
    $r=ruleOf(render($m,'fa'),'a_val');
    check('elapsed: a date binding with no "elapsedFrom" is still refused in arithmetic ('.json_encode($r['configError']??null).')',
        $r&&strpos((string)($r['configError']??''),'is a date')!==false);
    echo "arith_aggregate_php: $n checks, $fail failures\n";exit($fail?1:0);
}
