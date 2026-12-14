<?php
/**
 * rights_assert_channels_php.php - an @UVASSERT rule from the settings dialog, from
 * a tag, and from both on one field; a message per language; the project setting
 * shared-reference-fields, and who it lets see a value of a form they may not open.
 *
 *   php tests/rights_assert_channels_php.php
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
require __DIR__ . '/rights_assert_support.php';
REDCap::$admins = ['admin']; REDCap::$designers = ['designer'];
$J = function (array $r) { return '@UVASSERT=' . json_encode($r); };
$dlg = function (array $fields, $assert, array $more = []) {
    return $more + ['rule-type' => 'constraint', 'fields' => $fields, 'fields-csv' => '', 'when' => '', 'assert' => $assert,
        'message' => '', 'algorithm' => 'iso7064_mod37_36', 'block-save' => 'off'];
};
$spec = ['a' => ['visit', '', 'integer'], 'h' => ['visit', '', 'integer'], 'k' => ['visit', '', 'integer'], 'low' => ['screen', '', 'integer']];
$data = function (array $v) { return ['1' => [351 => $v + ['record_id' => '1', 'low' => '437', 'screen_complete' => '2']]]; };
$mod = function (array $sub, array $spec, array $v, $user = 'admin', $rights = null, array $set = []) use ($data) {
    $m = ra_mod(ra_dict($spec), $data($v), $user, $rights, $set); $m->subSettings = ['rules' => $sub]; return $m;
};
$clerk = ra_person(['visit' => '130', 'screen' => '128', 'enrol' => '130'], 7);
$all = ra_person(['visit' => '130', 'screen' => '130', 'enrol' => '130'], 7);

// ---- 1) the dialog channel gives the same verdict as the tag, page and save --------------------
foreach (['dialog' => [[$dlg(['h'], '[h]>=[a]', ['message' => 'Below a', 'block-save' => 'hard'])], $spec],
          'dialog, fields as text' => [[$dlg([], '[h]>=[a]', ['fields-csv' => 'h', 'message' => 'Below a', 'block-save' => 'hard'])], $spec],
          'tag' => [[], ['h' => ['visit', $J(['assert' => '[h]>=[a]', 'message' => 'Below a', 'blockSave' => 'hard']), 'integer']] + $spec]] as $how => list($sub, $sp)) {
    foreach ([['3', '5', true], ['5', '5', false], ['', '5', false], ['9', '10', true]] as list($h, $a, $bad)) {
        foreach (['P1' => ['admin', null], 'P6' => ['clerk', $all]] as $P => list($u, $r)) {
            $m = $mod($sub, $sp, ['h' => $h, 'a' => $a], $u, $r);
            $st = ra_dom(ra_page($m, 'visit')['cfg'], [['h', $h], ['a', $a]]);
            ra_check("$how: h=$h a=$a, the save is held", $P, 'page', $bad, $st[0]['saveHeld']);
            ra_check("$how: h=$h a=$a, the message", $P, 'page', $bad, strpos((string) $st[0]['fields']['h']['msg'], 'Below a') !== false);
            list($i) = ra_save($mod($sub, $sp, ['h' => $h, 'a' => $a], $u, $r), 'visit');
            ra_check("$how: h=$h a=$a, the audit", $P, 'audit', $bad ? ['h'] : [], ra_fields($i));
        }
    }
}
// one dialog rule on two fields: each is checked on its own
$m = $mod([$dlg(['h', 'k'], '[a]>=5', ['message' => 'a is low'])], $spec, ['h' => '1', 'k' => '2', 'a' => '3']);
$st = ra_dom(ra_page($m, 'visit')['cfg'], [['h', '1'], ['k', '2'], ['a', '3']]);
ra_check('dialog rule on two fields: both show the message', 'P1', 'page', [true, true], [strpos((string) $st[0]['fields']['h']['msg'], 'a is low') !== false, strpos((string) $st[0]['fields']['k']['msg'], 'a is low') !== false]);

// ---- 2) a tag and a dialog rule on one field: neither is lost without a word --------------------
$sp = ['h' => ['visit', $J(['assert' => '[h]>=[a]', 'message' => 'From the tag', 'blockSave' => 'hard']), 'integer']] + $spec;
foreach (['an administrator' => ['P1', 'admin', null], 'a clerk' => ['P6', 'clerk', $all]] as $who => list($P, $u, $r)) {
    $m = $mod([$dlg(['h'], '[h]<=100', ['message' => 'From the dialog', 'block-save' => 'hard'])], $sp, ['h' => '3', 'a' => '5'], $u, $r);
    $p = ra_page($m, 'visit'); $err = [];
    foreach ($p['cfg']['rules'] ?? [] as $x) if (!empty($x['configError'])) $err[] = $x['configError'];
    $st = ra_dom($p['cfg'], [['h', '3'], ['a', '5']]);
    $said = (string) $st[0]['fields']['h']['msg'];
    ra_check("a tag and a dialog rule on one field: $who is shown a verdict or a configuration error", $P, 'page', true,
        $err !== [] || strpos($said, 'From the tag') !== false, $err ? substr($err[0], 0, 200) : $said);
    if (getenv('RA_SHOW')) echo "$who: errors ", json_encode($err), "\n  message: ", ra_text($said), "\n";
}
// two tags of the kind on one field without "when"
$two = ['h' => ['visit', $J(['assert' => '[h]>=[a]', 'message' => 'One']) . ' ' . $J(['assert' => '[h]<=100', 'message' => 'Two']), 'integer']] + $spec;
$p = ra_page($mod([], $two, ['h' => '300', 'a' => '5']), 'visit'); $err = null;
foreach ($p['cfg']['rules'] ?? [] as $x) if (!empty($x['configError'])) $err = $x['configError'];
if (getenv('RA_SHOW')) echo 'two tags without "when": ', $err, "\n";
ra_check('two @UVASSERT on one field without "when": refused with a reason', 'P1', 'page', true, $err !== null && strpos($err, 'when') !== false, (string) $err);

// ---- 3) a message per language ------------------------------------------------------------------
$sp = ['h' => ['visit', $J(['assert' => '[h]>=[a]', 'message' => ['default' => 'Below a', 'fr' => 'Plus petit que a', 'ar' => 'أصغر من a']]), 'integer']] + $spec;
foreach (['form' => ['P6', 'clerk', $all], 'survey' => ['P16', null, null]] as $ctx => list($P, $u, $r)) {
    $p = ra_page($mod([], $sp, ['h' => '3', 'a' => '5'], $u, $r), 'visit', '1', $ctx);
    $rule = ra_rule($p, 'h');
    ra_check("a message per language reaches the page ($ctx)", $P, $ctx === 'form' ? 'page' : 'survey', ['Below a', ['fr' => 'Plus petit que a', 'ar' => 'أصغر من a']], [$rule['message'] ?? null, $rule['i18n']['message'] ?? null]);
}

// ---- 4) shared-reference-fields: the designer's list of fields every form may read ---------------
$sp = ['h' => ['visit', $J(['assert' => '[h]>=[low]', 'message' => 'Below the screening value', 'blockSave' => 'hard']), 'integer']] + $spec;
foreach (['not shared' => [[], false], 'shared' => [['shared-reference-fields' => 'low'], true], 'another field shared' => [['shared-reference-fields' => 'a'], false],
          'shared, with spaces and capitals' => [['shared-reference-fields' => ' LOW , a '], null]] as $how => list($set, $open)) {
    $p = ra_page($mod([], $sp, ['h' => '400'], 'clerk', $clerk, $set), 'visit');
    $has = strpos($p['raw'], '437') !== false;
    if ($open !== null) ra_check("shared-reference-fields, $how: a value of a form the clerk may not open is in the page", 'P11', 'page', $open, $has);
    if (getenv('RA_SHOW')) echo "shared-reference-fields, $how: ", $has ? 'in the page' : 'not in the page', "\n";
    $st = ra_dom($p['cfg'], [['h', '400']]);
    if ($open !== null) ra_check("shared-reference-fields, $how: the rule is checked on the page", 'P11', 'page', $open, strpos((string) $st[0]['fields']['h']['msg'], 'Below the screening value') !== false);
    ra_check("shared-reference-fields, $how: a saved value of another form never holds the save", 'P11', 'save', false, $st[0]['saveHeld']);
    $p = ra_page($mod([], $sp, ['h' => '400'], null, null, $set), 'visit', '1', 'survey');
    ra_check("shared-reference-fields, $how: a survey respondent never gets the value", 'P16', 'survey', false, strpos($p['raw'], '437') !== false);
}
ra_done('rights_assert_channels_php');
