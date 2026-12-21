<?php
/**
 * registry_php.php — the mode registry (php/modes.json, php/ModeRegistry.php).
 *
 * Three groups of checks:
 *
 *   1. FROZEN MAPS. The registry replaced a dozen hand-kept lists. Each of
 *      them is copied here as it stood before (v2.1.0-rc.2), and the registry
 *      must reproduce it exactly, order included where order mattered. A
 *      change to these is a behaviour change and has to be made on purpose.
 *   2. COVERAGE. A few places stay hand-written on purpose (config.json
 *      action-tags, the site's page list, the message catalog, the engine's
 *      public namespace and factory table, the per-mode test samples). Every
 *      mode in the registry must appear in each, so a new mode cannot ship
 *      half-wired.
 *   3. FAILURE. A missing or malformed registry throws instead of running
 *      with a partial list.
 *
 * Run:  php tests/registry_php.php
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../php/ModeRegistry.php';
require_once __DIR__ . '/../php/AnnotationRules.php';
require_once __DIR__ . '/../php/Branching.php';

use INSPIRE\UniversalValidator\ModeRegistry;
use INSPIRE\UniversalValidator\AnnotationRules;
use INSPIRE\UniversalValidator\Branching;

$n = 0;
$fails = 0;
function check($label, $ok)
{
    global $n, $fails;
    $n++;
    if (!$ok) { $fails++; echo "FAIL: $label\n"; }
}

$root = dirname(__DIR__);

// ---- 1. frozen maps ---------------------------------------------------------

// AnnotationRules::TAGS (tag => mode), in reading order.
// Modes added since then are appended, so the old entries keep their order.
check('tag map equals the old AnnotationRules::TAGS, in order, then the new tags', ModeRegistry::tagMap() === [
    '@UVALIDATE'  => 'check',
    '@UVASSERT'   => 'constraint',
    '@UVREQUIRED' => 'required',
    '@UVUNIQUE'   => 'unique',
    '@UVCHOICES'  => 'choices',
    '@UVWINDOW'   => 'window',      // 2.2.0
    '@UVEXISTS'   => 'exists',      // 2.3.0
    '@UVRANGE'    => 'range',       // 2.5.0
    '@UVDELTA'    => 'delta',
    '@UVWRITEONCE' => 'writeonce',
    '@UVJUSTIFY'  => 'justify',
    '@UVCOUNTER'  => 'counter',
    '@UVCONFIRM'  => 'confirm',     // 2.6.0
]);
foreach (['TAG' => 'check', 'TAG_ASSERT' => 'constraint', 'TAG_REQUIRED' => 'required',
          'TAG_UNIQUE' => 'unique', 'TAG_CHOICES' => 'choices', 'TAG_WINDOW' => 'window',
          'TAG_EXISTS' => 'exists', 'TAG_RANGE' => 'range', 'TAG_DELTA' => 'delta',
          'TAG_WRITEONCE' => 'writeonce', 'TAG_JUSTIFY' => 'justify', 'TAG_CONFIRM' => 'confirm'] as $const => $mode) {
    check('AnnotationRules::' . $const . ' is the ' . $mode . ' tag',
        constant(AnnotationRules::class . '::' . $const) === ModeRegistry::tag($mode));
}

// Branching::BRANCH_KEYS, in order (branchOf copies in this order).
check('branch keys equal the old Branching::BRANCH_KEYS, in order, then the new modes keys', ModeRegistry::branchKeys() === [
    'algorithm', 'idPattern', 'alternates', 'source', 'strip', 'keepChars',
    'idLengths', 'idMinLen', 'idMaxLen', 'expectedIds',
    'blockSave', 'suggestFix', 'note',
    // the camera scan button and Enter in a pooled box (php/CodeScanner.php): a branch keeps its vote
    'scan', 'enter',
    'assert', 'caseSensitive',
    // @UVASSERT "exact" (AST-2 of the 2026-10-21 review)
    'exact',
    'message', 'references',
    // a rule message's other languages (modes.json textKeys)
    'i18n',
    'uniqueWith', 'uniqueScope', 'uniqueSurveys',
    // @UVUNIQUE "also" (must be the same on every branch: uniformBranchKeys)
    'uniqueAlso',
    // @UVUNIQUE "max": how many records may share the value
    'uniqueMax',
    'choicesShow', 'choicesHide', 'choicesAll',
    // 2.2.0 @UVWINDOW
    'windowFrom', 'windowLo', 'windowHi', 'windowUnit', 'windowNotFuture',
    'dateType', 'dateFormat', 'fromType', 'fromFormat',
    // today, now and written dates, periods, notPast; notFuture dropped for its time zone
    'windowAnchor', 'windowPeriod', 'windowOffLo', 'windowOffHi', 'windowWeekStart', 'windowNotPast', 'windowNotFutureOff',
    // 2.3.0 @UVEXISTS
    'existsIn', 'existsEvent', 'existsScope', 'existsMatch', 'existsSurveys', 'existsLocal', 'existsSelfIn', 'existsTargets',
    // 2.4.0 @UVEXISTS in another project
    'existsProject', 'existsPid', 'existsRemoteTargets',
    // @UVEXISTS "return": the map, the fields it writes, the ones that hold numbers
    'existsReturn', 'existsReturnFields', 'existsReturnNumbers',
    // @UVEXISTS "where": the condition, the fields it tests, the message when it fails
    'existsWhere', 'existsWhereFields', 'whereMessage',
    // 2.5.0 @UVRANGE
    'rangeSoftLo', 'rangeSoftHi', 'rangeHardLo', 'rangeHardHi', 'rangeSoftBlock', 'rangeHardBlock',
    'rangeUnit', 'rangeSoftText', 'rangeHardText', 'decimalComma', 'rangeComputed',
    // 2.6.0 @UVRANGE growth references
    'rangeReference', 'rangeSex', 'rangeMale', 'rangeFemale', 'rangeAgeDob', 'rangeAgeAt',
    'rangeAgeDays', 'rangeAgeMonths', 'rangeBy',
    // @UVRANGE "measured": the field, and its codes for lying and standing (RNG-3)
    'rangeMeasured', 'rangeLying', 'rangeStanding',
    'rangeDobType', 'rangeDobFormat',
    'rangeAtType', 'rangeAtFormat', 'rangeAxisComma',
    // @UVRANGE "plausible" and "measureScale"
    'rangePlausibleLo', 'rangePlausibleHi', 'rangePlausibleText', 'rangeMeasureScale',
    // @UVRANGE return values (written to fields, with the bounds' limits and decimals)
    'rangeReturn', 'rangeReturnLimits', 'rangeDecimals', 'rangePercentileDecimals', 'rangeReturnComma',
    // @UVRANGE "show": the growth chart and the page table
    'rangeShow',
    // @UVDELTA: what it compares with (as written, its shorthand, its name,
    // that field's decimal comma), the limits, their words, the branch group
    'deltaVs', 'deltaVsName', 'deltaVsLabel', 'deltaVsComma', 'deltaMax', 'deltaMaxPct', 'deltaDirection',
    'deltaUnit', 'deltaText', 'deltaGroup', 'deltaComputed', 'deltaUnvalidated',
    // "previous":"adjacent": only the event or instance right before (DLT-1)
    'deltaAdjacent',
    // @UVWRITEONCE: the roles that may still change the value, the day the lock starts;
    // what the page hook adds: the roles could not be read, a dropdown's saved code,
    // the saved values could not be read
    'writeonceRoles', 'writeonceSince', 'writeonceRolesMissing', 'writeonceRolesUnread', 'writeonceRoleGone', 'writeonceSaved', 'writeonceValuesUnread',
    // @UVJUSTIFY: the field that holds the reason; what the page hook adds: the
    // fields whose saved reason is older than their saved value (JUS-1)
    'justifyReason', 'justifyStale',
    // @UVCOUNTER: who is counted, the person key, the ledger's split and
    // context, the first number and the text written (never on the page)
    'counterWhen', 'counterKey', 'counterDistinct', 'counterRepeat', 'counterCase', 'counterScope',
    'counterWith', 'counterEach', 'counterFrom', 'counterFormat',
    // @UVCONFIRM: the first entry, the compare and paste settings, and the
    // number mark and the fields worked out from the first entry, which the
    // dictionary hook writes
    'confirmOf', 'confirmCompare', 'confirmPaste', 'confirmMark', 'confirmEcho', 'confirmEchoSecond', 'confirmHint',
]);

// The engine's DEFAULT_KEYS, in order.
check('client keys equal the old engine DEFAULT_KEYS, in order, then the new modes keys', ModeRegistry::clientKeys() === [
    'algorithm', 'idPattern', 'alternates', 'source', 'strip', 'suggestFix',
    'keepChars', 'idLengths', 'idMinLen', 'idMaxLen', 'expectedIds',
    'blockSave', 'when', 'whenAst',
    'assert', 'assertAst', 'caseSensitive',
    // @UVASSERT "exact" (AST-2 of the 2026-10-21 review)
    'exact',
    'message', 'deferred', 'deferredWhy',
    // a deferral only this viewer meets: the save checks the rule
    'deferredChecked', 'snapshotFields',
    // a rule message's other languages (modes.json textKeys)
    'i18n',
    'uniqueWith', 'uniqueScope', 'uniqueSurveys', 'uniqueRecordAsts',
    // @UVUNIQUE "max": how many records may share the value
    'uniqueMax',
    'choicesShow', 'choicesHide', 'choicesAll',
    // 2.2.0 @UVWINDOW
    'windowFrom', 'windowFromOp', 'windowFromOpWhy', 'windowLo', 'windowHi', 'windowUnit', 'windowNotFuture',
    'dateType', 'dateFormat', 'fromType', 'fromFormat',
    // today, now and written dates, periods, notPast
    'windowAnchor', 'windowPeriod', 'windowOffLo', 'windowOffHi', 'windowWeekStart', 'windowNotPast',
    // a condition read when the page opened; notFuture dropped for its time zone
    'snapshotGate', 'windowNotFutureOff',
    // 2.3.0 @UVEXISTS (where it looks stays on the server)
    'existsLocal', 'existsSelfIn', 'existsSurveys',
    // @UVEXISTS "return": the page learns the fields it fills, never where the values come from
    'existsReturnFields', 'existsReturnNumbers',
    // @UVEXISTS "where": the page gets only the message, never the condition
    'whereMessage',
    // 2.5.0 @UVRANGE
    'rangeSoftLo', 'rangeSoftHi', 'rangeHardLo', 'rangeHardHi', 'rangeSoftBlock', 'rangeHardBlock',
    'rangeUnit', 'rangeSoftText', 'rangeHardText', 'decimalComma', 'rangeComputed',
    // 2.6.0 @UVRANGE growth references (the inputs travel folded, as ops;
    // deferredOnSave marks a rule the page could not carry but the save checks)
    'rangeReference', 'rangeSexOp', 'rangeMale', 'rangeFemale', 'rangeAgeDobOp', 'rangeAgeAtOp',
    'rangeAgeDaysOp', 'rangeAgeMonthsOp', 'rangeByOp',
    // @UVRANGE "measured" (RNG-3)
    'rangeMeasuredOp', 'rangeLying', 'rangeStanding',
    'rangeDobType', 'rangeDobFormat',
    'rangeAtType', 'rangeAtFormat', 'rangeAxisComma',
    // "plausible" (its text in the reference's unit) and "measureScale"
    'rangePlausibleLo', 'rangePlausibleHi', 'rangePlausibleText', 'rangeMeasureScale',
    // @UVRANGE return values travel as the field names and the numbers to write them with
    'rangeReturn', 'rangeReturnLimits', 'rangeDecimals', 'rangePercentileDecimals', 'rangeReturnComma',
    'deferredOnSave', 'extendedAdvisory',
    // a branch settled false that the page has no table for; a branch group
    // whose selector the server could not resolve
    'growthIdle', 'selectorBlocked',
    // @UVRANGE "show", and what the server adds for it: the curve set the
    // chart draws, the page table's rows, why the chart is left off, and the
    // reference's source line
    'rangeShow', 'growthCurveKey', 'growthTableKey', 'growthChartWhy', 'growthChartSource',
    // @UVDELTA (the earlier value travels folded, as deltaVsOp)
    // deltaVsFound: where a value further back than the entry right before was found (DLT-1)
    'deltaVs', 'deltaVsOp', 'deltaVsLabel', 'deltaVsFound', 'deltaVsComma', 'deltaMax', 'deltaMaxPct',
    'deltaDirection', 'deltaUnit', 'deltaText', 'deltaGroup', 'deltaComputed', 'deltaUnvalidated',
    // from the page hook: the "vs" field is hidden from respondents on this survey (DELTA-6)
    'deltaVsHidden',
    // @UVWRITEONCE, from the page hook: the roles could not be read, a dropdown's saved code,
    // the saved values could not be read
    'writeonceRolesUnread', 'writeonceRoleGone', 'writeonceSaved', 'writeonceValuesUnread',
    // @UVJUSTIFY: the field that holds the reason; from the page hook: the
    // fields whose saved reason is older than their saved value (JUS-1)
    'justifyReason', 'justifyStale',
    // @UVCONFIRM: the first entry, the compare and paste settings, the number
    // mark, the fields worked out from the first entry
    'confirmOf', 'confirmCompare', 'confirmPaste', 'confirmMark', 'confirmEcho', 'confirmEchoSecond', 'confirmHint',
]);
// Which modes a reason (@UVJUSTIFY) stands for (php/modes.json "justify"). A
// duplicate is about two records, a lock does not give a role, a reason does
// not make two entries agree, and a reason does not stand for itself.
$covers = [];
foreach (ModeRegistry::all() as $m) $covers[$m['mode']] = ModeRegistry::justifies($m['mode']);
check('a reason stands for the ID checks, assert, required, choices, window, exists, range and delta, not for unique, writeonce, justify, counter or confirm (got ' . json_encode($covers) . ')',
    $covers === ['check' => true, 'constraint' => true, 'required' => true, 'unique' => false, 'choices' => true, 'window' => true,
        'exists' => true, 'range' => true, 'delta' => true, 'writeonce' => false, 'justify' => false, 'counter' => false, 'confirm' => false]);
// justifyBy, the server's map of field => reason field, never reaches the page.
check('justifyBy is a server key', in_array('justifyBy', ModeRegistry::serverKeys(), true)
    && !in_array('justifyBy', ModeRegistry::clientKeys(), true));
check('the reason fields of a rule are fields it reads, except for the lock (refFields kinds)',
    ModeRegistry::refFields(['type' => 'range', 'fields' => ['w'], 'justifyBy' => ['w' => 'w_why']]) === ['w_why']
    && ModeRegistry::refFields(['type' => 'range', 'fields' => ['w'], 'justifyBy' => ['w' => 'w_why']], ['cond', 'operand', 'fieldList']) === []);

// Branching::modeOfType.
foreach (['constraint' => 'constraint', 'required' => 'required', 'unique' => 'unique',
          'choices' => 'choices', 'single' => 'check', 'pooled' => 'check', '' => 'check',
          'nonsense' => 'check', 'constructor' => 'check', '__proto__' => 'check'] as $t => $want) {
    check('modeOfType(' . json_encode($t) . ') = ' . $want, ModeRegistry::modeOfType($t) === $want
        && Branching::modeOfType($t) === $want);
}
check('modeOfType(null) = check', ModeRegistry::modeOfType(null) === 'check');
check('modeOfType of an array = check', ModeRegistry::modeOfType(['x']) === 'check');

// AnnotationRules::*_FIELD_TYPES and the check mode's text/notes gate.
check('check field types', ModeRegistry::eligibility('check')['fieldTypes'] === ['text', 'notes']);
check('constraint field types (old CONSTRAINT_FIELD_TYPES)', ModeRegistry::eligibility('constraint')['fieldTypes']
    === ['text', 'notes', 'dropdown', 'radio', 'yesno', 'truefalse', 'calc', 'sql', 'slider']);
check('required field types (old REQUIRED_FIELD_TYPES)', ModeRegistry::eligibility('required')['fieldTypes']
    === ['text', 'notes', 'dropdown', 'radio', 'yesno', 'truefalse', 'sql', 'slider']);
check('unique field types (old UNIQUE_FIELD_TYPES)', ModeRegistry::eligibility('unique')['fieldTypes']
    === ['text', 'notes', 'dropdown', 'radio', 'yesno', 'truefalse', 'sql', 'slider']);
check('choices field types (old CHOICES_FIELD_TYPES)', ModeRegistry::eligibility('choices')['fieldTypes']
    === ['radio', 'dropdown', 'checkbox']);

// The annotation channel's refusal wording, byte for byte.
check('check refusal wording', ModeRegistry::ineligibleWhy('check', 'radio')
    === 'this tag only works on Text or Notes fields (this field is "radio").');
check('constraint refusal wording', ModeRegistry::ineligibleWhy('constraint', 'file')
    === '@UVASSERT does not support "file" fields — it checks one scalar field\'s value against a condition.');
check('required refusal wording', ModeRegistry::ineligibleWhy('required', 'file')
    === '@UVREQUIRED does not support "file" fields — it requires a scalar input the person can fill in.');
check('required refusal wording for calc', ModeRegistry::ineligibleWhy('required', 'calc')
    === '@UVREQUIRED does not support "calc" fields — a calc value is computed, the person entering data cannot fill it in.');
check('unique refusal wording', ModeRegistry::ineligibleWhy('unique', 'checkbox')
    === '@UVUNIQUE does not support "checkbox" fields — it compares one scalar field\'s value across records.');
check('choices refusal wording', ModeRegistry::ineligibleWhy('choices', 'text')
    === '@UVCHOICES does not support "text" fields — it filters the options of a radio, dropdown or checkbox field.');
check('an eligible type has no refusal', ModeRegistry::ineligibleWhy('constraint', 'calc') === null);
check('a type value cannot inject a second placeholder pass',
    ModeRegistry::ineligibleWhy('check', '{type}') === 'this tag only works on Text or Notes fields (this field is "{type}").');

// The settings dialog's wording.
check('dialog wording, check', ModeRegistry::eligibility('check')['dialogWhy'] === 'only Text and Notes fields can be validated');
check('dialog wording, constraint', ModeRegistry::eligibility('constraint')['dialogWhy']
    === 'a Constraint rule supports Text, Notes, dropdown, radio, yes/no, true/false, calc, SQL and slider fields');
check('dialog wording, required', ModeRegistry::eligibility('required')['dialogWhy']
    === 'a Required rule supports Text, Notes, dropdown, radio, yes/no, true/false, SQL and slider fields (not calc — the person entering data cannot fill it)');
check('dialog wording, unique', ModeRegistry::eligibility('unique')['dialogWhy']
    === 'a Unique rule supports Text, Notes, dropdown, radio, yes/no, true/false, SQL and slider fields (not calc — the person entering data cannot fix a calc collision)');

// The ruleFindings algorithm gate: only the check mode carries an algorithm.
foreach (['check' => true, 'constraint' => false, 'required' => false, 'unique' => false, 'choices' => false] as $m => $want) {
    check('hasAlgorithm(' . $m . ')', ModeRegistry::hasAlgorithm($m) === $want);
}
// Which modes the Configure dialog has boxes for.
foreach (['check' => true, 'constraint' => true, 'required' => true, 'unique' => true, 'choices' => false] as $m => $want) {
    check('inDialog(' . $m . ')', ModeRegistry::inDialog($m) === $want);
}
// The old hasUniqueRules(): only unique rules need the AJAX transport.
check('unique needs transport', ModeRegistry::needs('unique', 'transport'));
check('no other mode needs transport', !ModeRegistry::needs('check', 'transport') && !ModeRegistry::needs('choices', 'transport'));
check('rulesNeed ignores config-error rules', !ModeRegistry::rulesNeed([['type' => 'unique', 'configError' => 'x']], 'transport'));
check('rulesNeed finds a live unique rule', ModeRegistry::rulesNeed([['type' => 'single'], ['type' => 'unique']], 'transport'));

// ScanColumns' old issue map.
foreach (['required' => 'Missing value', 'unique' => 'Duplicate value', 'choices' => 'No longer an allowed choice',
          'constraint' => 'Wrong value', 'single' => 'Wrong value', 'pooled' => 'Wrong value', '' => 'Wrong value',
          'nonsense' => 'Wrong value'] as $t => $want) {
    check('issueLabel(' . json_encode($t) . ')', ModeRegistry::issueLabel($t, 'any-reason') === $want);
}

// Condition keys: the six ['when','assert'] lists of TemporalRules, and
// ruleWhens()/ruleAsserts()/ruleUniqueWith() of the module, then who a
// counter counts (@UVCOUNTER "when", checked against the dictionary too).
check('condition keys, gate first', ModeRegistry::condKeys() === ['when', 'assert', 'counterWhen']);
check('the counter condition is neither gate nor test', ModeRegistry::condKeys('gate') === ['when'] && ModeRegistry::condKeys('test') === ['assert']);
check('test condition keys', ModeRegistry::condKeys('test') === ['assert']);
check('gate condition keys', ModeRegistry::condKeys('gate') === ['when']);
$r = ['type' => 'constraint', 'fields' => ['f'], 'when' => "[g]='1'", 'assert' => '[f]>[h]',
      'branches' => [['when' => "[k]='2'", 'assert' => '[f]<[m]'], ['when' => null, 'uniqueWith' => ['w2']]],
      'uniqueWith' => ['w1', '', 5]];
check('conditionTexts: own then branches, every role', ModeRegistry::conditionTexts($r)
    === ["[g]='1'", '[f]>[h]', "[k]='2'", '[f]<[m]']);
check('conditionTexts: gate only', ModeRegistry::conditionTexts($r, 'gate') === ["[g]='1'", "[k]='2'"]);
check('conditionTexts: test only', ModeRegistry::conditionTexts($r, 'test') === ['[f]>[h]', '[f]<[m]']);
check('fieldListRefs: own and branches, strings only', ModeRegistry::fieldListRefs($r) === ['w1', 'w2']);
check('refFields: every operand and field list, once', ModeRegistry::refFields($r)
    === ['g', 'f', 'h', 'k', 'm', 'w1', 'w2']);
check('refFields skips a condition that does not parse',
    ModeRegistry::refFields(['when' => '[a]=', 'assert' => '[b]=1']) === ['b']);
// @UVUNIQUE "also": a field list read only to look values up (role lookup),
// kept off the page (serverKeys), the same on every branch (uniformBranchKeys).
$ua = ['type' => 'unique', 'fields' => ['f'], 'uniqueWith' => ['w'],
       'branches' => [['when' => "[k]='1'", 'uniqueAlso' => ['a1', 'a2']], ['when' => null, 'uniqueAlso' => ['a2', 'a1']]]];
check('refFields: "also" fields are field lists', ModeRegistry::refFields($ua, ['fieldList']) === ['w', 'a1', 'a2']);
check('fieldListRefs: the lookup role leaves "also" out', ModeRegistry::fieldListRefs($ua, ['lookup']) === ['w']);
check('serverKeys holds uniqueAlso', in_array('uniqueAlso', ModeRegistry::serverKeys(), true));
// "scan" decides the field's camera button on the server (CodeScanner::fields);
// the page gets scanFields, never the rules' votes, and a branch keeps its own.
check('scan is a check-mode branch key', in_array('scan', ModeRegistry::mode('check')['branchKeys'], true));
check('scan is a server key, not a client key',
    in_array('scan', ModeRegistry::serverKeys(), true) && !in_array('scan', ModeRegistry::clientKeys(), true));
check('enter is a check-mode branch key and a server key, not a client or uniform key (review P3-5)',
    in_array('enter', ModeRegistry::mode('check')['branchKeys'], true) && in_array('enter', ModeRegistry::serverKeys(), true)
    && !in_array('enter', ModeRegistry::clientKeys(), true) && !isset(ModeRegistry::uniformBranchKeys('check')['enter']));
check('scan is not a uniform branch key (a difference would switch the checks off)',
    !isset(ModeRegistry::uniformBranchKeys('check')['scan']));
$shapedScan = ModeRegistry::clientShape(['type' => 'single', 'fields' => ['f'], 'scan' => false,
    'branches' => [['when' => "[k]='1'", 'scan' => false], ['when' => null, 'scan' => true]]]);
check('clientShape drops scan from the rule and every branch',
    !isset($shapedScan['scan']) && !isset($shapedScan['branches'][0]['scan']) && !isset($shapedScan['branches'][1]['scan']));
check('uniqueAlso is not a client key', !in_array('uniqueAlso', ModeRegistry::clientKeys(), true));
// Every mode whose page shows a rule message takes that message as a language
// map; the ID check has no message of its own.
foreach (['constraint', 'required', 'unique', 'choices', 'window'] as $m) {
    check($m . ' takes "message" as a language map', ModeRegistry::textKeys($m) === ['message']);
}
check('exists takes "message" and "whereMessage" as language maps', ModeRegistry::textKeys('exists') === ['message', 'whereMessage']);
// The "where" condition and its fields say where the lookup reads: server only.
foreach (['existsWhere', 'existsWhereFields'] as $k) {
    check($k . ' is a server key', in_array($k, ModeRegistry::serverKeys(), true));
    check($k . ' is not a client key', !in_array($k, ModeRegistry::clientKeys(), true));
}
$shapedWhere = ModeRegistry::clientShape(['type' => 'exists', 'existsIn' => 'sid', 'existsWhere' => "[c]='1'",
    'existsWhereFields' => ['c'], 'whereMessage' => 'not eligible', 'existsTargets' => ['sid', 'c']]);
check('clientShape keeps whereMessage and drops the condition and its fields',
    $shapedWhere['whereMessage'] === 'not eligible' && !isset($shapedWhere['existsWhere'])
    && !isset($shapedWhere['existsWhereFields']) && !isset($shapedWhere['existsTargets']));
// @UVRANGE also takes the chart's and the page table's labels, by path
check('range takes "message" and the "show" labels as language maps',
    ModeRegistry::textKeys('range') === ['message', 'show.chart.labels.*', 'show.table.labels.*']);
check('the ID check has no text keys', ModeRegistry::textKeys('check') === []);
$shaped = ModeRegistry::clientShape($ua);
check('clientShape removes "also" from every branch', !isset($shaped['branches'][0]['uniqueAlso'])
    && !isset($shaped['branches'][1]['uniqueAlso']) && $shaped['uniqueWith'] === ['w']);
check('uniform branch keys of unique', ModeRegistry::uniformBranchKeys('unique') === ['uniqueAlso' => 'also']);
check('no uniform branch keys elsewhere', ModeRegistry::uniformBranchKeys('check') === []
    && ModeRegistry::uniformBranchKeys('exists') === []);

// @UVRANGE "return" (2.7.0): a mode that writes values names the method that
// works them out, the rule key holding value name => field name, the project
// setting that turns the write on save off, and whether every returned field
// is compared as a number ("7.80" is "7.8") whatever its validation, and
// whether the scan compares them with what the record holds (RNG-1), and
// whether they go only into a form that has data (RANGE-3).
check('range returns values through returnsRange, from rangeReturn',
    ModeRegistry::returns('range') === ['method' => 'returnsRange', 'targets' => 'rangeReturn',
                                        'noSave' => 'range-return-no-save', 'sameNumber' => 'always', 'scanCompare' => true,
                                        'startedForm' => true]);
// @UVEXISTS "return": values of the entry found. A Text field holding "007"
// is not "7", so only fields that hold numbers compare as numbers. They come
// from other records, so a survey respondent's save writes none.
check('exists returns values through returnsExists, from existsReturn, never on a survey save',
    ModeRegistry::returns('exists') === ['method' => 'returnsExists', 'targets' => 'existsReturn', 'noSave' => 'exists-return-no-save',
                                         'noSurveySave' => true, 'scanCompare' => true]);
check('...while @UVRANGE values, made from the form itself, are', empty(ModeRegistry::returns('range')['noSurveySave']));
// A bare value that IS a condition is read whole (@UVREQUIRED=[a]='1' and
// [b]='2'); every other tag's bare value ends at the first space.
$bare = [];
foreach (ModeRegistry::all() as $m) $bare[$m['mode']] = ModeRegistry::bareValue($m['mode']);
check('only @UVASSERT and @UVREQUIRED read a bare value as a condition',
    array_keys(array_filter($bare, function ($b) { return $b === 'condition'; })) === ['constraint', 'required']
    && count(array_filter($bare, function ($b) { return $b === 'token'; })) === count($bare) - 2);
$cfgKeys = [];
foreach (json_decode(file_get_contents($root . '/config.json'), true)['project-settings'] as $s) $cfgKeys[$s['key']] = $s['type'];
foreach (['range', 'exists'] as $rm) {
    $ns = ModeRegistry::returns($rm)['noSave'];
    check($rm . ': its "noSave" is a checkbox project setting', isset($cfgKeys[$ns]) && $cfgKeys[$ns] === 'checkbox');
}
check('no other mode returns values', ModeRegistry::returns('check') === null && ModeRegistry::returns('unique') === null
    && ModeRegistry::returns('window') === null && ModeRegistry::returns('choices') === null);
check('rangeReturn is a branch key and a client key, not a server-only one',
    in_array('rangeReturn', ModeRegistry::branchKeys('range'), true) && in_array('rangeReturn', ModeRegistry::clientKeys(), true)
    && !in_array('rangeReturn', ModeRegistry::serverKeys(), true));
check('existsReturn (where the values come from) stays on the server; the page gets the fields it fills',
    in_array('existsReturn', ModeRegistry::serverKeys(), true) && !in_array('existsReturn', ModeRegistry::clientKeys(), true)
    && in_array('existsReturnFields', ModeRegistry::clientKeys(), true) && in_array('existsReturnNumbers', ModeRegistry::clientKeys(), true)
    && in_array('existsReturn', ModeRegistry::branchKeys('exists'), true));
check('returnFields: an exists rule owns the fields here, not the fields searched',
    ModeRegistry::returnFields(['type' => 'exists', 'fields' => ['x'], 'existsReturn' => ['lab_site' => 'site_here', 'record' => 'rec_here']])
    === ['site_here', 'rec_here']);
$rr = ['type' => 'range', 'fields' => ['w'], 'rangeReturn' => ['z' => 'a_z', 'range' => 'a_rng'],
       'branches' => [['when' => "[s]='1'", 'rangeReturn' => ['z' => 'a_z', 'lower' => 'a_lo']], ['when' => null, 'rangeReturn' => ['upper' => 'a_hi']]]];
check('returnFields: the fields of the rule and of every branch, once', ModeRegistry::returnFields($rr) === ['a_z', 'a_rng', 'a_lo', 'a_hi']);
check('returnFields: a rule without "return" owns none', ModeRegistry::returnFields(['type' => 'range', 'fields' => ['w']]) === []);
check('returnFields: another mode owns none', ModeRegistry::returnFields(['type' => 'single', 'fields' => ['w'], 'rangeReturn' => ['z' => 'a']]) === []);
check('returnFields: only strings count', ModeRegistry::returnFields(['type' => 'range', 'fields' => ['w'], 'rangeReturn' => ['z' => '', 'lower' => 5, 'upper' => 'u']]) === ['u']);

// Operand keys (2.2.0): one field reference whose VALUE the verdict reads.
check('operand keys', array_map(function ($rk) { return [$rk['key'], $rk['op'], $rk['value']]; }, ModeRegistry::operandKeys())
    === [['windowFrom', 'windowFromOp', 'windowFromValue'],
         ['rangeSex', 'rangeSexOp', 'rangeSexValue'], ['rangeAgeDob', 'rangeAgeDobOp', 'rangeAgeDobValue'],
         ['rangeAgeAt', 'rangeAgeAtOp', 'rangeAgeAtValue'], ['rangeAgeDays', 'rangeAgeDaysOp', 'rangeAgeDaysValue'],
         ['rangeAgeMonths', 'rangeAgeMonthsOp', 'rangeAgeMonthsValue'], ['rangeBy', 'rangeByOp', 'rangeByValue'],
         ['rangeMeasured', 'rangeMeasuredOp', 'rangeMeasuredValue'],
         ['deltaVs', 'deltaVsOp', 'deltaVsValue']]);
check('an operand is not a condition key', !in_array('windowFrom', ModeRegistry::condKeys(), true));
foreach ([
    '[visit_date]' => ['ref', 'visit_date', null],
    ' [visit_date] ' => ['ref', 'visit_date', null],
    '[v(1)]' => null,                       // a checkbox code is not a date
    "[v]='x'" => null,
    '[v] or [w]' => null,
    "'2026-01-01'" => null,
    '' => null,
    '[ev_arm_1][v]' => null,               // qualified needs the option
] as $text => $want) {
    check('operandRef(' . json_encode($text) . ')', ModeRegistry::operandRef($text) === $want);
}
check('operandRef of a non-string', ModeRegistry::operandRef(['[v]']) === null && ModeRegistry::operandRef(null) === null);
check('operandRef qualified: another event', ModeRegistry::operandRef('[ev_arm_1][v]', ['qualified' => true])
    === ['qref', 'v', null, 'ev_arm_1', null]);
check('operandRef qualified: a list of instances is refused',
    ModeRegistry::operandRef('[v][any-instance]', ['qualified' => true]) === null
    && ModeRegistry::operandRef('[ev_arm_1][v][all-instances]', ['qualified' => true]) === null);
check('operandRef qualified: a binding is refused', ModeRegistry::operandRef('{b}', ['qualified' => true]) === null);
$w = ['type' => 'window', 'fields' => ['f'], 'when' => "[g]='1'", 'windowFrom' => '[a]',
      'branches' => [['when' => "[k]='2'", 'windowFrom' => '[b]'], ['windowFrom' => '[v(1)]']]];
check('operandTexts: own then branches', ModeRegistry::operandTexts($w) === ['[a]', '[b]', '[v(1)]']);
check('refFields follows operands', ModeRegistry::refFields($w) === ['g', 'k', 'a', 'b']);
check('refFields narrowed to conditions', ModeRegistry::refFields($w, ['cond']) === ['g', 'k']);
check('refFields narrowed to operands', ModeRegistry::refFields($w, ['operand']) === ['a', 'b']);
check('refFields narrowed to conditions and operands leaves field lists out',
    ModeRegistry::refFields($r, ['cond', 'operand']) === ['g', 'f', 'h', 'k', 'm']);

// The window mode (2.2.0).
check('window type is the window mode', ModeRegistry::modeOfType('window') === 'window');
check('window field types', ModeRegistry::eligibility('window')['fieldTypes'] === ['text']);
check('window needs the clock, not the transport', ModeRegistry::needs('window', 'clock') && !ModeRegistry::needs('window', 'transport'));
check('only window needs the clock', !ModeRegistry::needs('constraint', 'clock') && !ModeRegistry::needs('unique', 'clock'));
check('window has no algorithm', !ModeRegistry::hasAlgorithm('window'));
check('window is annotation-only', !ModeRegistry::inDialog('window'));
check('window issue label: future', ModeRegistry::issueLabel('window', 'future') === 'Date in the future');
check('window issue label: outside the window', ModeRegistry::issueLabel('window', 'window-early') === 'Date outside allowed window'
    && ModeRegistry::issueLabel('window', 'window-late') === 'Date outside allowed window');
check('window refusal wording', ModeRegistry::ineligibleWhy('window', 'notes')
    === '@UVWINDOW does not support "notes" fields — it checks a date typed into a Text field with date or datetime validation.');

// The range mode (2.5.0).
check('range type is the range mode', ModeRegistry::modeOfType('range') === 'range');
check('range field types', ModeRegistry::eligibility('range')['fieldTypes'] === ['text', 'calc', 'slider']);
check('range needs neither clock nor transport', !ModeRegistry::needs('range', 'clock') && !ModeRegistry::needs('range', 'transport'));
check('range has no algorithm', !ModeRegistry::hasAlgorithm('range'));
check('range is annotation-only', !ModeRegistry::inDialog('range'));
check('range issue labels', ModeRegistry::issueLabel('range', 'soft-low') === 'Unusual value'
    && ModeRegistry::issueLabel('range', 'soft-high') === 'Unusual value'
    && ModeRegistry::issueLabel('range', 'hard-low') === 'Implausible value'
    && ModeRegistry::issueLabel('range', 'hard-high') === 'Implausible value'
    && ModeRegistry::issueLabel('range', 'not-a-number') === 'Not a number'
    && ModeRegistry::issueLabel('range', 'plausible-low') === 'Implausible value'
    && ModeRegistry::issueLabel('range', 'plausible-high') === 'Implausible value');
check('range detail keys', ModeRegistry::detailKeys('range') === ['rangeSoftText', 'rangeHardText', 'rangePlausibleText']);
check('kept off survey pages: the window diagnostics, the @UVEXISTS "whereMessage", and what @UVDELTA compares with',
    ModeRegistry::staffOnlyKeys() === ['windowFromOpWhy', 'windowNotFutureOff', 'whereMessage', 'deltaVs', 'deltaVsLabel', 'deltaVsFound']);
// DLT-7: the shorthand's name and the "previous" option are the server's
check('the @UVDELTA shorthand name and "previous" option never reach a page',
    in_array('deltaVsName', ModeRegistry::serverKeys(), true) && in_array('deltaAdjacent', ModeRegistry::serverKeys(), true)
    && !isset(ModeRegistry::clientShape(['type' => 'delta', 'fields' => ['w'], 'deltaVsName' => 'previous-event', 'deltaAdjacent' => true])['deltaVsName'])
    && !isset(ModeRegistry::clientShape(['type' => 'delta', 'fields' => ['w'], 'deltaVsName' => 'previous-event', 'deltaAdjacent' => true])['deltaAdjacent']));
// DLT-1: the @UVDELTA "vs" walks back to the nearest value unless the rule says "previous":"adjacent"
$dvs = null;
foreach (ModeRegistry::operandKeys() as $rk) if ($rk['key'] === 'deltaVs') $dvs = $rk;
check('the @UVDELTA operand walks back to the nearest value, and says where under deltaVsFound',
    $dvs !== null && ModeRegistry::nearestKey($dvs, ['type' => 'delta']) === 'deltaVsFound');
check('... unless the rule is "previous":"adjacent"', $dvs !== null && ModeRegistry::nearestKey($dvs, ['type' => 'delta', 'deltaAdjacent' => true]) === null);
$wfrom = null;
foreach (ModeRegistry::operandKeys() as $rk) if ($rk['key'] === 'windowFrom') $wfrom = $rk;
check('an operand that does not say so reads the slot right before (@UVWINDOW "from")', $wfrom !== null && ModeRegistry::nearestKey($wfrom, []) === null);
check('a delta finding says where the value was found: the log as vs_found, the scan as asOf',
    (ModeRegistry::findingKeys()['vsFound'] ?? null) === ['log' => 'vs_found'] && (ModeRegistry::findingKeys()['vsFoundAt'] ?? null) === ['scan' => 'asOf']);
check('survey shape: reasons dropped, snapshot and chart reasons kept as present',
    ModeRegistry::surveyShape()['drop'] === ['deferredWhy'] && ModeRegistry::surveyShape()['presence'] === ['snapshotFields', 'growthChartWhy']
    && ModeRegistry::surveyShape()['conditionText'] === '(condition)');
// Every mode that may defer a rule says when the save still checks it, and
// every mode with branch groups carries the server's "selector blocked" mark.
foreach (ModeRegistry::all() as $m) {
    if (in_array('deferred', $m['clientKeys'], true)) {
        check($m['mode'] . ': a deferred rule carries deferredChecked', in_array('deferredChecked', $m['clientKeys'], true));
    }
    if (isset($m['branchGroup'])) {
        check($m['mode'] . ': a branch group carries selectorBlocked', in_array('selectorBlocked', $m['clientKeys'], true));
    }
}
// On a survey a delta group is g1, g2, ...: the page source does not name the "vs" field.
$sv = ModeRegistry::clientShape(['type' => 'delta', 'fields' => ['w'], 'deltaVs' => '[enrol_arm_1][w0]', 'deltaVsLabel' => '[enrol_arm_1][w0]',
    'branches' => [['deltaGroup' => '[enrol_arm_1][w0] both', 'when' => null], ['deltaGroup' => '[visit_arm_1][w] up', 'when' => null],
                   ['deltaGroup' => '[enrol_arm_1][w0] both', 'when' => '[x]=1']]], true);
check('survey: delta groups are opaque, in order, the same group the same id', !isset($sv['deltaVs']) && !isset($sv['deltaVsLabel'])
    && array_column($sv['branches'], 'deltaGroup') === ['g1', 'g2', 'g1'] && strpos(json_encode($sv), 'enrol_arm_1') === false);
$se = ModeRegistry::clientShape(['type' => 'delta', 'fields' => ['w'], 'configError' => '"vs" field "zz_src" is not a number field.'], true);
check('survey: a @UVDELTA configuration error is told in general words, naming no field (round 2)',
    strpos($se['configError'], 'zz_src') === false && strpos($se['configError'], 'not set up correctly') !== false);
$sr = ModeRegistry::clientShape(['type' => 'single', 'fields' => ['w'], 'configError' => '@UVDELTA on "w": "vs" names "[zz_missing]".'], true);
check('survey: a refused @UVDELTA tag (type single) too', strpos($sr['configError'], 'zz_missing') === false);
$sd = ModeRegistry::clientShape(['type' => 'constraint', 'fields' => ['w'], 'deferred' => true,
    'deferredWhy' => ['references "[w_enrol]", which is not collected in this event'],
    'branches' => [['deferred' => true, 'deferredWhy' => ['references "[w_enrol]"'], 'when' => null]]], true);
check('survey: no deferral text, on the rule or a branch, in any mode (a survey page never shows one)',
    !isset($sd['deferredWhy']) && !isset($sd['branches'][0]['deferredWhy']) && $sd['deferred'] === true && strpos(json_encode($sd), 'w_enrol') === false);
$sk = ModeRegistry::clientShape(['type' => 'constraint', 'fields' => ['w'], 'deferred' => true, 'deferredWhy' => ['x']], false);
check('staff: the deferral text stays', $sk['deferredWhy'] === ['x']);
$st = ModeRegistry::clientShape(['type' => 'delta', 'fields' => ['w'], 'deltaVs' => '[w0]', 'deltaGroup' => '[w0] both'], false);
check('staff: the group and the "vs" travel as written', $st['deltaGroup'] === '[w0] both' && $st['deltaVs'] === '[w0]');
$rg = ModeRegistry::clientShape(['type' => 'range', 'fields' => ['w'], 'branches' => [['rangeReference' => 'who-weight', 'when' => null]]], true);
check('survey: a range reference keeps its name (the page reads its table by it)', $rg['branches'][0]['rangeReference'] === 'who-weight');
check('exists explains a filtered finding with "whereMessage"', ModeRegistry::reasonMessageKeys('exists') === ['filtered' => 'whereMessage']
    && ModeRegistry::reasonMessageKeys('range') === []);
check('exists issue labels', ModeRegistry::issueLabel('exists', 'filtered') === 'Saved, but not where its conditions hold'
    && ModeRegistry::issueLabel('exists', 'not-found') === 'Not found in its source');
$tv = ModeRegistry::eligibility('range')['textValidations'];
foreach (['' => true, 'integer' => true, 'int' => true, 'float' => true, 'number' => true, 'number_2dp' => true,
          'number_comma_decimal' => true, 'number_1dp_comma_decimal' => true, 'date_ymd' => false, 'email' => false,
          'number_10dp' => false, 'integer_comma_decimal' => false, 'xnumber' => false, 'numberx' => false] as $v => $ok) {
    check('range text validation ' . json_encode($v) . ($ok ? ' allowed' : ' refused'), (bool) preg_match('~' . $tv . '~', $v) === $ok);
}
check('range refusal wording', ModeRegistry::ineligibleWhy('range', 'notes')
    === '@UVRANGE does not support "notes" fields — it checks a number typed into a Text field, a calc or a slider.');

// ---- 2. coverage ------------------------------------------------------------

$config = json_decode(file_get_contents($root . '/config.json'), true);
$configTags = [];
foreach ($config['action-tags'] as $t) $configTags[] = $t['tag'];
$pages = file_get_contents($root . '/site/pages.py');
preg_match('/^TAG_SLUGS = \(([^)]*)\)/m', $pages, $m);
$slugs = $m ? array_map(function ($s) { return trim($s, " \t\r\n\"'"); }, explode(',', $m[1])) : [];
$catalog = json_decode(file_get_contents($root . '/php/messages/catalog.json'), true);
$engine = file_get_contents($root . '/js/engine.js');
$nsAt = strpos($engine, 'window.INSPIREUniversalValidator = {');
$namespace = $nsAt === false ? '' : substr($engine, $nsAt, strpos($engine, '};', $nsAt) - $nsAt);
$samples = json_decode(file_get_contents(__DIR__ . '/mode_samples.json'), true)['modes'];
$ann = new ReflectionClass(AnnotationRules::class);
$uvSource = file_get_contents($root . '/UniversalValidator.php');

foreach (ModeRegistry::all() as $mode) {
    $name = $mode['mode'];
    $tag = $mode['tag'];
    check($tag . ' is declared in config.json action-tags', in_array($tag, $configTags, true));
    check($tag . ' has a site page in site/pages.py TAG_SLUGS', in_array(strtolower(ltrim($tag, '@')), $slugs, true));
    check($tag . ' has a site content file', is_file($root . '/site/content/' . strtolower(ltrim($tag, '@')) . '.html'));
    check($name . ' has a sample in tests/mode_samples.json', isset($samples[$name]['tagForm'], $samples[$name]['fragment'], $samples[$name]['client']));
    check($name . ' parser AnnotationRules::' . $mode['parser'] . ' exists', $ann->hasMethod($mode['parser']));
    if ($mode['checker'] !== null) {
        check($name . ' checker AnnotationRules::' . $mode['checker'] . ' exists', $ann->hasMethod($mode['checker']));
    }
    check($name . ' evaluator ' . $mode['evaluator'] . ' exists in UniversalValidator',
        (bool) preg_match('/private function ' . preg_quote($mode['evaluator'], '/') . '\(/', $uvSource));
    foreach ($mode['hooks'] as $phase => $hook) {
        check($name . ' ' . $phase . ' hook ' . $hook . ' exists in UniversalValidator',
            in_array($phase, ['field', 'dictionary', 'page'], true)
            && (bool) preg_match('/private function ' . preg_quote($hook, '/') . '\(/', $uvSource));
    }
    foreach ($mode['types'] as $type) {
        $hasCatalog = false;
        foreach (array_keys($catalog) as $k) if (strpos($k, $type . '/') === 0) $hasCatalog = true;
        check('type ' . $type . ' has wording in php/messages/catalog.json', $hasCatalog);
        $factory = $mode['js']['factories'][$type] ?? '';
        check('type ' . $type . ' factory ' . $factory . ' is published in the engine namespace',
            $factory !== '' && (bool) preg_match('/:\s*' . preg_quote($factory, '/') . '\b/', $namespace));
    }
}
check('config.json declares no tag the registry lacks', array_diff($configTags, array_keys(ModeRegistry::tagMap())) === []);

// ---- 3. failure -------------------------------------------------------------

$tmp = sys_get_temp_dir() . '/uv_registry_' . getmypid() . '.json';
$good = json_decode(file_get_contents($root . '/php/modes.json'), true);
$cases = [
    'missing file'        => null,
    'not JSON'            => '{"modes": [',
    'no modes'            => json_encode(['modes' => []]),
    'type in two modes'   => (function ($g) { $g['modes'][1]['types'][] = 'single'; return json_encode($g); })($good),
    'tag twice'           => (function ($g) { $g['modes'][1]['tag'] = '@uvalidate'; return json_encode($g); })($good),
    'no check mode'       => (function ($g) { array_shift($g['modes']); return json_encode($g); })($good),
    'default not a type'  => (function ($g) { $g['modes'][2]['defaultType'] = 'x'; return json_encode($g); })($good),
    'bad refKeys kind'    => (function ($g) { $g['modes'][1]['refKeys'][0]['kind'] = 'operand?'; return json_encode($g); })($good),
    'operand without op'  => (function ($g) { $g['modes'][1]['refKeys'][0] = ['key' => 'x', 'kind' => 'operand', 'value' => 'xValue']; return json_encode($g); })($good),
    'operand without value' => (function ($g) { $g['modes'][1]['refKeys'][0] = ['key' => 'x', 'kind' => 'operand', 'op' => 'xOp']; return json_encode($g); })($good),
    'no field types'      => (function ($g) { unset($g['modes'][3]['eligibility']['fieldTypes']); return json_encode($g); })($good),
    'uniform key not a branch key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'unique') $g['modes'][$i]['uniformBranchKeys'] = ['nope' => 'nope'];
        return json_encode($g); })($good),
    'uniform keys as a list' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'unique') $g['modes'][$i]['uniformBranchKeys'] = ['uniqueAlso'];
        return json_encode($g); })($good),
    'returns without a method' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'range') $g['modes'][$i]['returns'] = ['targets' => 'rangeReturn'];
        return json_encode($g); })($good),
    'returns targets not a branch key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'range') $g['modes'][$i]['returns'] = ['method' => 'returnsRange', 'targets' => 'nope'];
        return json_encode($g); })($good),
    'returns noSave not a setting name' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'exists') $g['modes'][$i]['returns']['noSave'] = '';
        return json_encode($g); })($good),
    'returns noSurveySave not true or false' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'exists') $g['modes'][$i]['returns']['noSurveySave'] = 'yes';
        return json_encode($g); })($good),
    'bareValue not token or condition' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'required') $g['modes'][$i]['bareValue'] = 'line';
        return json_encode($g); })($good),
    'uniform key without a name' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'unique') $g['modes'][$i]['uniformBranchKeys'] = ['uniqueAlso' => ''];
        return json_encode($g); })($good),
    'textKeys not a list' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'required') $g['modes'][$i]['textKeys'] = 'message';
        return json_encode($g); })($good),
    'textKeys without i18n as a client key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'required') $g['modes'][$i]['clientKeys'] = array_values(array_diff($m['clientKeys'], ['i18n']));
        return json_encode($g); })($good),
    'textKeys without i18n as a branch key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'required') $g['modes'][$i]['branchKeys'] = array_values(array_diff($m['branchKeys'], ['i18n']));
        return json_encode($g); })($good),
    'reasonMessages naming a key that is not a text key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'exists') $g['modes'][$i]['scan']['reasonMessages'] = ['filtered' => 'existsWhere'];
        return json_encode($g); })($good),
    'staffOnlyKeys naming a key the page does not get' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'exists') $g['modes'][$i]['staffOnlyKeys'] = ['existsWhere'];
        return json_encode($g); })($good),
    'staffOnlyKeys not a list' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'exists') $g['modes'][$i]['staffOnlyKeys'] = 'whereMessage';
        return json_encode($g); })($good),
    'reasonMessages as a list' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'exists') $g['modes'][$i]['scan']['reasonMessages'] = ['whereMessage'];
        return json_encode($g); })($good),
    'a "when" that is not false' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'writeonce') $g['modes'][$i]['when'] = true;
        return json_encode($g); })($good),
    'a lock whose text names no {by}' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'writeonce') $g['modes'][$i]['lock'] = ['returnWhy' => 'cannot lock "[{field}]"'];
        return json_encode($g); })($good),
    'a finding key mapped to a log key the module writes' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'writeonce') $g['modes'][$i]['findingKeys']['lockedAt'] = ['log' => 'value'];
        return json_encode($g); })($good),
    'a finding key mapped to a scan key the module writes' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'writeonce') $g['modes'][$i]['findingKeys']['lockedAt'] = ['scan' => 'rule'];
        return json_encode($g); })($good),
    'a finding key mapped to the scan key a reason writes' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'writeonce') $g['modes'][$i]['findingKeys']['lockedAt'] = ['scan' => 'justifiedBy'];
        return json_encode($g); })($good),
    'a finding key mapped to the log key a reason writes' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'writeonce') $g['modes'][$i]['findingKeys']['lockedAt'] = ['log' => 'justified_by'];
        return json_encode($g); })($good),
    'a "nearest" whose found key the survey page would be sent' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'delta') $g['modes'][$i]['staffOnlyKeys'] = ['deltaVs', 'deltaVsLabel'];
        return json_encode($g); })($good),
    'a "nearest" whose "unless" is no branch key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'delta') $g['modes'][$i]['refKeys'][0]['nearest']['unless'] = 'nope';
        return json_encode($g); })($good),
    'a "nearest" on a condition key' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'delta') $g['modes'][$i]['refKeys'][] = ['key' => 'x', 'kind' => 'cond', 'nearest' => ['unless' => 'deltaAdjacent', 'found' => 'deltaVsFound']];
        return json_encode($g); })($good),
    'a mode with no "justify"' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'range') unset($g['modes'][$i]['justify']);
        return json_encode($g); })($good),
    'a "justify" that is not true or false' => (function ($g) {
        foreach ($g['modes'] as $i => $m) if ($m['mode'] === 'range') $g['modes'][$i]['justify'] = 'yes';
        return json_encode($g); })($good),
];
foreach ($cases as $label => $content) {
    @unlink($tmp);
    if ($content !== null) file_put_contents($tmp, $content);
    ModeRegistry::useFile($tmp);
    $threw = false;
    try { ModeRegistry::modeOfType('single'); } catch (\RuntimeException $e) { $threw = true; }
    check('a malformed registry throws: ' . $label, $threw);
}
@unlink($tmp);
ModeRegistry::useFile(null);
check('the real registry loads again after a failure', ModeRegistry::modeOfType('unique') === 'unique');
$threw = false;
try { ModeRegistry::mode('nope'); } catch (\InvalidArgumentException $e) { $threw = true; }
check('an unknown mode name throws', $threw);

// REQ-5, REQ-7: the modes that judge a survey response only once it is complete
check('surveySave: @UVREQUIRED waits for a complete survey response', ModeRegistry::waitsForCompleteSurvey('required') === true);
$allTypes = []; foreach (ModeRegistry::all() as $m) foreach ($m['types'] as $t) $allTypes[] = $t;
$waiting = array_values(array_filter($allTypes, function ($t) { return ModeRegistry::waitsForCompleteSurvey($t); }));
check('surveySave: @UVCOUNTER numbers a survey response only once it is complete', ModeRegistry::waitsForCompleteSurvey('counter') === true);
check('surveySave: @UVCONFIRM holds a survey save only once it is complete', ModeRegistry::waitsForCompleteSurvey('confirm') === true);
check('surveySave: no other mode waits (got ' . json_encode($waiting) . ')', $waiting === ['required', 'counter', 'confirm']);
check('surveySave: an unknown type does not wait', ModeRegistry::waitsForCompleteSurvey('nope') === false);
check('partialSave: the two survey buttons and the waiting types',
    ModeRegistry::partialSave() === ['buttons' => ['submit-btn-saveprevpage', 'submit-btn-savereturnlater'], 'types' => ['required', 'counter', 'confirm']]);

echo "registry_php: $n checks, $fails failure(s)\n";
exit($fails ? 1 : 0);
