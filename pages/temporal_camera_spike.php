<?php
/**
 * temporal_camera_spike.php - camera scan plan, phase 0 spike (2026-12-04).
 *
 * TEMPORARY. It never ships: tools/package_rules.json refuses every
 * "temporal_" file from the release archive, and .gitattributes keeps it out
 * of `git archive`. Copy it to the server by hand for the spike, delete it
 * afterwards (reports/camera-scan-plan-2026-12-04.md, section 7, phase 0).
 *
 * A bare page, without REDCap's header, so the camera view can fill a phone
 * screen. The page itself reads no record, writes nothing and posts nothing.
 * It prints the URLs of the vendored decoder and of the harness script, the
 * sha256 the decoder's .wasm must have, what this server reports about upload
 * limits, and the project's File Upload fields and events; the harness
 * (js/temporal_camera_spike.js) does the rest in the browser. Its upload test
 * (phase B0) opens a record's REDCap form in a frame of this page and uploads
 * a test file through REDCap's own dialog there, so REDCap, not this page,
 * stores that file, with the tester's rights.
 *
 * Open it from a project: the address of the Validation scan page with
 * page=pages%2Fscan replaced by page=pages%2Ftemporal_camera_spike.
 */

namespace INSPIRE\UniversalValidator;

/** @var UniversalValidator $module */

// Asked for by its own address, not through the framework: 404 and nothing else (FRM-14).
if (!isset($module) || !($module instanceof UniversalValidator)) {
    http_response_code(404);
    return;
}

$pid = (int) $module->getProjectId();
if (!$pid) { echo 'This page only works inside a project.'; return; }

// Design rights or an administrator: the people who would set the feature up.
$allowed = false;
try {
    $user = $module->getUser();
    $allowed = $user && ((is_callable([$user, 'isSuperUser']) && $user->isSuperUser())
        || (is_callable([$user, 'hasDesignRights']) && $user->hasDesignRights()));
} catch (\Throwable $e) {
    $allowed = false;
}
if (!$allowed) {
    header('Content-Type: text/plain; charset=UTF-8', true, 403);
    echo 'This spike page needs design rights in the project.';
    return;
}

$stamp = function ($rel) use ($module) {
    $url = $module->getUrl($rel);
    $file = dirname(__DIR__) . '/' . $rel;
    $v = (int) @filemtime($file) . '.' . (int) @filesize($file);
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'v=' . rawurlencode($v);
};

$vendorDir = dirname(__DIR__) . '/js/vendor/zxing-wasm';
$record = is_file($vendorDir . '/VENDOR.json') ? json_decode((string) file_get_contents($vendorDir . '/VENDOR.json'), true) : null;
$wasmSha = (is_array($record) && isset($record['files']['zxing_reader.wasm']['sha256'])) ? $record['files']['zxing_reader.wasm']['sha256'] : null;

$global = function ($name) {
    return array_key_exists($name, $GLOBALS) && is_scalar($GLOBALS[$name]) ? (string) $GLOBALS[$name] : null;
};

// Part B, phase B0: the File Upload fields and events the upload test may
// open. Read from REDCap's own dictionary and event list; a field with the
// signature validation is left out (REDCap draws its own pad there).
$fileFields = [];
$events = [];
$longitudinal = false;
try {
    $dd = \REDCap::getDataDictionary($pid, 'array');
    foreach (is_array($dd) ? $dd : [] as $name => $f) {
        if (!is_array($f) || ($f['field_type'] ?? '') !== 'file') continue;
        if (($f['text_validation_type_or_show_slider_number'] ?? '') === 'signature') continue;
        $fileFields[] = [
            'field' => (string) $name,
            'form' => (string) ($f['form_name'] ?? ''),
            'label' => mb_substr(trim(strip_tags((string) ($f['field_label'] ?? ''))), 0, 60),
        ];
    }
    if (is_callable(['\REDCap', 'isLongitudinal'])) $longitudinal = (bool) \REDCap::isLongitudinal();
    if ($longitudinal && is_callable(['\REDCap', 'getEventNames'])) {
        $unique = \REDCap::getEventNames(true, false);
        foreach (is_array($unique) ? $unique : [] as $id => $u) $events[] = ['id' => (int) $id, 'name' => (string) $u];
    }
} catch (\Throwable $e) {
    $fileFields = [];
}

$config = [
    'upload' => [
        'pid' => $pid,
        'dataEntry' => (defined('APP_PATH_WEBROOT') ? APP_PATH_WEBROOT : '') . 'DataEntry/index.php',
        'fileFields' => $fileFields,
        'longitudinal' => $longitudinal,
        'events' => $events,
    ],
    'readerUrl' => $stamp('js/vendor/zxing-wasm/zxing-reader.js'),
    'wasmUrl' => $stamp('js/vendor/zxing-wasm/zxing_reader.wasm'),
    'wasmSha256' => $wasmSha,
    'decoderVersion' => is_array($record) && isset($record['version']) ? $record['version'] : null,
    // Same-origin pages whose response headers the harness reads (CSP, Permissions-Policy).
    'headerPages' => [
        'this spike page' => '',
        'record status dashboard' => (defined('APP_PATH_WEBROOT') ? APP_PATH_WEBROOT : '') . 'DataEntry/record_status_dashboard.php?pid=' . $pid,
    ],
    'server' => [
        'redcapVersion' => defined('REDCAP_VERSION') ? REDCAP_VERSION : null,
        'phpVersion' => PHP_VERSION,
        'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
        'post_max_size' => (string) ini_get('post_max_size'),
        // REDCap's own names, read only where this version defines them (phase B0 compares them with the dialog's text).
        'edoc_upload_max' => $global('edoc_upload_max'),
        'restricted_upload_file_types' => $global('restricted_upload_file_types'),
        'serverSoftware' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : null,
    ],
];
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Camera scan spike</title>
<style>
  :root { --ink: #141b22; --muted: #5b6670; --line: #d9dee2; --accent: #0b6e69; --bad: #b3261e; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 15px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: #fff; }
  main { max-width: 760px; margin: 0 auto; padding: 16px; }
  h1 { font-size: 20px; margin: 0 0 4px; }
  h2 { font-size: 16px; margin: 24px 0 8px; padding-top: 12px; border-top: 1px solid var(--line); }
  p.note { color: var(--muted); margin: 0 0 12px; }
  button, .filebtn { font: inherit; min-height: 44px; padding: 8px 14px; margin: 4px 6px 4px 0; border: 1px solid var(--accent); border-radius: 6px; background: #fff; color: var(--accent); cursor: pointer; }
  button.primary { background: var(--accent); color: #fff; }
  button[aria-pressed="true"] { background: var(--accent); color: #fff; }
  button:disabled { opacity: .45; cursor: default; }
  input[type=file] { position: absolute; width: 1px; height: 1px; opacity: 0; }
  pre, textarea { font: 12px/1.4 ui-monospace, Menlo, Consolas, monospace; }
  pre { white-space: pre-wrap; word-break: break-word; margin: 0; }
  textarea { width: 100%; min-height: 220px; }
  .stage { position: relative; width: 100%; max-height: 60vh; aspect-ratio: 4 / 3; overflow: hidden; background: #000; border-radius: 6px; touch-action: none; }
  .stage video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; transform-origin: center; }
  .stage .frame { position: absolute; inset: 22% 15%; border: 2px solid rgba(255,255,255,.85); border-radius: 8px; pointer-events: none; transition: border-color .15s; }
  .stage .frame.hit { border-color: #4cd964; }
  .row { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; }
  .row label { display: flex; align-items: center; gap: 8px; }
  #zoom { width: 180px; min-height: 44px; }
  #status { font-weight: 600; min-height: 1.5em; }
  .bad { color: var(--bad); }
  table { border-collapse: collapse; width: 100%; font-size: 13px; }
  td, th { text-align: left; border-bottom: 1px solid var(--line); padding: 4px 6px; vertical-align: top; }
</style>
</head>
<body>
<main>
  <h1>Camera scan spike</h1>
  <p class="note">Phase 0 of the camera scan plan. Nothing here is saved to REDCap. Run each section, then press Copy results and paste them back.</p>

  <h2>1. This device and server</h2>
  <pre id="envOut">Checking...</pre>

  <h2>2. Response headers</h2>
  <div class="row"><label>Survey link (optional, same server): <input id="surveyUrl" type="url" size="34" placeholder="https://.../surveys/?s=..."></label>
  <button id="headersBtn">Check headers</button></div>
  <pre id="headersOut"></pre>

  <h2>3. Decoder</h2>
  <button id="decoderBtn" class="primary">Load decoder</button>
  <pre id="decoderOut"></pre>

  <h2>4. Live camera</h2>
  <div class="row">
    <button id="camBtn" class="primary">Start camera</button>
    <button id="stopBtn" disabled>Stop</button>
    <button id="switchBtn" disabled>Switch camera</button>
    <button id="torchBtn" aria-pressed="false" disabled>Light</button>
  </div>
  <div class="row">
    <label for="zoom">Zoom <input id="zoom" type="range" min="1" max="4" step="0.1" value="1" disabled></label>
    <button data-zoom="1" disabled>1&times;</button><button data-zoom="2" disabled>2&times;</button><button data-zoom="4" disabled>4&times;</button>
    <span id="zoomInfo"></span>
  </div>
  <div class="stage" id="stage"><video id="video" playsinline muted autoplay></video><div class="frame" id="frame"></div></div>
  <div id="status" role="status" aria-live="polite"></div>
  <pre id="camOut"></pre>

  <h2>5. Photo instead of live camera</h2>
  <label class="filebtn" for="photoCam">Take a photo</label><input id="photoCam" type="file" accept="image/*" capture="environment">
  <label class="filebtn" for="photoPick">Choose a picture</label><input id="photoPick" type="file" accept="image/*">
  <pre id="photoOut"></pre>

  <h2>6. Reads</h2>
  <table><thead><tr><th>#</th><th>Text</th><th>Format</th><th>How</th><th>ms</th></tr></thead><tbody id="reads"></tbody></table>

  <h2>7. Upload into a File Upload field (document capture test)</h2>
  <p class="note">Opens a record's form below and uploads a test file through REDCap's own "Upload file" dialog, as document capture will. The file is stored in the record you name. Use a test record.</p>
  <div class="row">
    <label>Field <select id="upField"></select></label>
    <label>Record <input id="upRecord" type="text" size="10" placeholder="e.g. 1"></label>
    <label id="upEventWrap" hidden>Event <select id="upEvent"></select></label>
    <label>Instance <input id="upInstance" type="number" min="1" value="1" style="width:5em"></label>
  </div>
  <div class="row">
    <label>File name <input id="upName" type="text" size="28"></label>
    <button id="upOpen">Open form</button>
    <button id="upPdf" class="primary" disabled>Upload test PDF</button>
    <button id="upJpg" disabled>Upload test JPEG</button>
    <button id="upReload" disabled>Reload form without saving</button>
  </div>
  <iframe id="upFrame" title="REDCap form for the upload test" style="width:100%;height:60vh;border:1px solid var(--line);border-radius:6px;display:none"></iframe>
  <pre id="upOut"></pre>

  <h2>8. Results</h2>
  <button id="copyBtn" class="primary">Copy results</button>
  <textarea id="results" readonly aria-label="Results to paste back"></textarea>
</main>
<script type="application/json" id="spike-config"><?php echo json_encode($config, $flags); ?></script>
<script src="<?php echo htmlspecialchars($stamp('js/temporal_camera_spike.js'), ENT_QUOTES); ?>"></script>
</body>
</html>
