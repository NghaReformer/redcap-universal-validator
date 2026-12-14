<?php
/**
 * A row of rights as the framework's User::getRights() hands it over: the
 * columns of redcap_user_rights, with the levels per instrument as text
 * ("[demographics,130][visit,128]"), not as the lists \REDCap::getUserRights
 * gives. Every stub of the framework's user answers through this. Until
 * 2026-12-13 they answered with the lists, and so the suites were green over
 * a validation scan that no designer but an administrator could start.
 *
 * Give it a row written with the lists, or a row keyed by project id. The
 * column of the Data Access Group is in every row, empty for a person in none.
 */
if (PHP_SAPI !== 'cli') {
    // A test or a tool, never a page: answer a web request with 404 and stop.
    http_response_code(404);
    exit;
}

function raw_rights($row)
{
    if (!is_array($row)) return $row;
    if (isset($row['forms'])) $row += ['group_id' => null];
    foreach (['forms' => 'data_entry', 'forms_export' => 'data_export_instruments'] as $list => $column) {
        if (!isset($row[$list]) || !is_array($row[$list])) continue;
        $text = '';
        foreach ($row[$list] as $form => $level) $text .= '[' . $form . ',' . (is_scalar($level) ? $level : '') . ']';
        unset($row[$list]);
        $row[$column] = $text;
    }
    foreach ($row as $k => $v) if (is_int($k) && is_array($v)) $row[$k] = raw_rights($v);
    return $row;
}
