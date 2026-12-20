<?php
/**
 * rights_choices_memory_php.php: memory of one page load and one save of a form
 * with NO filtered field, in a project whose other form has filtered fields.
 * Memory does not depend on how busy the machine is. It prints numbers; it
 * fails when a size runs out of 512 MB, REDCap's usual PHP limit for a page.
 *
 *   php tests/rights_choices_memory_php.php
 *   php tests/rights_choices_memory_php.php --fields=10 --choices=5000 --branches=200   (one size)
 */

if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}
$o = getopt('', ['fields:', 'choices:', 'branches:', 'form:']);
if (!isset($o['fields'])) {
    $bad = 0; $k = 0;
    foreach ([[1, 500, 20], [10, 500, 20], [1, 5000, 200], [5, 5000, 200], [10, 5000, 200], [20, 5000, 200]] as $s) foreach (['t_other', 't_main'] as $form) {
        $out = []; $k++;
        exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=512M -d display_errors=1 ' . escapeshellarg(__FILE__) . " --fields=$s[0] --choices=$s[1] --branches=$s[2] --form=$form 2>&1", $out, $code);
        $last = trim(implode(' ', array_filter($out)));
        $died = strpos($last, 'Allowed memory size') !== false;
        if ($died) $bad++;
        echo ($died ? 'FAIL  ' : 'ok    ') . "$s[0] fields x $s[1] choices x $s[2] branches, " . ($form === 't_main' ? 'the form with them' : 'a form without them') . ': ' . ($died ? 'out of 512 MB, the page dies' : $last) . "\n";
    }
    echo "rights_choices_memory_php: $k checks, $bad failure(s)\n";
    exit($bad ? 1 : 0);
}
require __DIR__ . '/rights_choices_mock.php';
$nf = (int) $o['fields']; $nc = (int) $o['choices']; $nb = (int) $o['branches'];
$enum = []; for ($i = 1; $i <= $nc; $i++) $enum[] = "S$i, Site number $i";
$regs = []; for ($i = 1; $i <= $nb; $i++) $regs[] = "$i, Region $i";
$per = (int) ($nc / $nb); $tag = [];
for ($b = 0; $b < $nb; $b++) $tag[] = '@UVCHOICES=' . json_encode(['when' => '[region]=\'' . ($b + 1) . "'", 'show' => array_map(function ($x) { return "S$x"; }, range($b * $per + 1, ($b + 1) * $per))]);
$dd = ['record_id' => fld('t_main'), 'region' => fld('t_main', 'dropdown', implode(' | ', $regs))];
for ($f = 1; $f <= $nf; $f++) $dd["site_$f"] = fld('t_main', 'dropdown', implode(' | ', $enum), implode(' ', $tag));
$dd['note'] = fld('t_other');
$m = module(['user' => 'clerk', 'forms' => ['t_main' => '130', 't_other' => '130']], ['1' => [41 => ['record_id' => '1', 'region' => '1', 'note' => 'x']]]);
REDCap::$dictionary = named($dd);
$base = memory_get_peak_usage();
$t = microtime(true);
$h = html($m, false, '1', $o['form']);
echo 'page peak ' . round(memory_get_peak_usage() / 1048576) . ' MB (' . round($base / 1048576) . ' MB before), ' . round(strlen($h) / 1024) . ' KB sent, ' . round(1000 * (microtime(true) - $t)) . ' ms on a busy machine';
