<?php
/**
 * rights_required_shared_php.php - the same @UVREQUIRED tag on two forms
 * (tag test 2026-12-12). "A condition that reads another form is judged when
 * that form is saved too, on the form the required field lives on" (README).
 * Identical tags become one rule; the audit must still judge the field of the
 * other form.
 *
 * Run:  php tests/rights_required_shared_php.php [--matrix=<file>]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$src = file_get_contents(__DIR__ . '/rights_required_php.php');
$src = substr($src, 0, strpos($src, '    // ---- the people ---')) . <<<'CASES'

    $clerk = ['forms' => ['enrol' => '130', 'visit' => '130', 'secret' => '130'], 'design' => 0, 'group_id' => null, 'expiration' => ''];
    $ann = function ($msg) { return '@UVREQUIRED={"when":"[had_ae]=\'1\'","blockSave":"hard"' . ($msg ? ',"message":"' . $msg . '"' : '') . '}'; };
    $data = ['1' => [351 => ['record_id' => '1', 'had_ae' => '1', 'ae_site' => 'arm', 'ae_term' => '', 'enrol_complete' => '2', 'visit_complete' => '0']]];
    foreach (['other words on each' => ['a', 'b'], 'the same tag on both' => ['', '']] as $what => $msgs) {
        $dict = ['record_id' => f('enrol'), 'had_ae' => f('enrol', '', '', 'yesno'),
                 'ae_site' => f('enrol', $ann($msgs[0])), 'ae_term' => f('visit', $ann($msgs[1]))];
        is("two required fields on two forms, $what: saving \"enrol\" logs the blank on \"visit\"", 'P5 no design rights', 'audit', ['ae_term'],
            blanks(save(mod('clerk', $clerk, $data, $dict), '1', 'enrol')), 'tests/rights_required_shared_php.php');
        $got = [];
        foreach (mod('clerk', $clerk, $data, $dict)->scanProject(171)['violations'] as $v) $got[] = $v['field'];
        is("two required fields on two forms, $what: the scan lists it", 'P17 scan', 'scan', ['ae_term'], $got, 'tests/rights_required_shared_php.php');
    }
    foreach ($argv as $a) if (strpos($a, '--matrix=') === 0) {
        $fh = fopen(substr($a, 9), 'w');
        foreach ($rows as $row) fputcsv($fh, $row, ',', '"', '');
        fclose($fh);
    }
    echo "rights_required_shared_php: $n checks, $fail failure(s)\n";
    exit($fail ? 1 : 0);
}
CASES;
$src = str_replace('__DIR__', var_export(__DIR__, true), $src);
$tmp = sys_get_temp_dir() . '/uvrs-' . getmypid() . '.php';
file_put_contents($tmp, $src);
register_shutdown_function(function () use ($tmp) { @unlink($tmp); });
require $tmp;
