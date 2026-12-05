<?php
/**
 * temporal_ocr_spike.php - OCR plan, phase O0 spike (reports/ocr-scan-feasibility-2026-12-05.md,
 * section 11; 2026-12-05).
 *
 * TEMPORARY. It never ships: tools/package_rules.json refuses every "temporal_" file from the
 * release archive. Copy it to the server by hand with the rest of the spike overlay
 * (docs/testbed/OCR_SCAN_PHASE0_SPIKE.md), delete it afterwards.
 *
 * A bare page, without REDCap's header, so the camera view can fill a phone screen. It reads no
 * record, writes nothing and posts nothing. It prints the URLs of the vendored OCR files and of
 * the harness scripts, the sha256 each file must have (from the vendor record), and the module's
 * own js/engine.js, whose check algorithms the reader uses; js/temporal_ocr_spike.js does the rest
 * in the browser.
 *
 * Open it from a project: the address of the Validation scan page with page=pages%2Fscan replaced
 * by page=pages%2Ftemporal_ocr_spike.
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

$base = dirname(__DIR__);
$stamp = function ($rel) use ($module, $base) {
    $url = $module->getUrl($rel);
    $file = $base . '/' . $rel;
    $v = (int) @filemtime($file) . '.' . (int) @filesize($file);
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'v=' . rawurlencode($v);
};
$readJson = function ($rel) use ($base) {
    $f = $base . '/' . $rel;
    return is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
};

$vdir = 'js/vendor/temporal_ocr/';
$vendor = $readJson($vdir . 'VENDOR.json');
$q = $readJson('js/temporal_ocr_q/temporal_q.json');
$sha = function ($record, $name) {
    return (is_array($record) && isset($record['files'][$name]['sha256'])) ? $record['files'][$name]['sha256'] : null;
};
$files = [
    'ort' => 'temporal_ort.wasm.min.js',
    'mjs' => 'temporal_ort-wasm-simd-threaded.js',
    'wasm' => 'temporal_ort-wasm-simd-threaded.wasm.bin',
    'det' => 'temporal_ppocrv5_mobile_det.onnx.bin',
    'rec' => 'temporal_en_ppocrv5_mobile_rec.onnx.bin',
    'dict' => 'temporal_en_ppocrv5_mobile_rec_yml.txt',
];
$urls = [];
$hashes = [];
$missing = [];
foreach ($files as $k => $name) {
    if (!is_file($base . '/' . $vdir . $name)) $missing[] = $vdir . $name;
    $urls[$k] = $stamp($vdir . $name);
    $hashes[$k] = $sha($vendor, $name);
}
// Detector variants: the pinned float model, and the INT8 one the spike built (static,
// per-channel, calibrated on synthetic labels) when its folder was copied too.
$variants = ['float' => ['det' => $urls['det'], 'detSha' => $hashes['det'], 'rec' => $urls['rec'], 'recSha' => $hashes['rec']]];
if (is_array($q) && isset($q['files']) && is_array($q['files'])) {
    foreach ($q['files'] as $name => $meta) {
        if (!is_array($meta) || empty($meta['variant']) || empty($meta['model']) || !preg_match('/^temporal_[A-Za-z0-9_.-]+$/', (string) $name)) continue;
        if (!is_file($base . '/js/temporal_ocr_q/' . $name)) continue;
        $vk = (string) $meta['variant'];
        if (!isset($variants[$vk])) $variants[$vk] = $variants['float'];
        $variants[$vk][$meta['model'] === 'rec' ? 'rec' : 'det'] = $stamp('js/temporal_ocr_q/' . $name);
        $variants[$vk][$meta['model'] === 'rec' ? 'recSha' : 'detSha'] = isset($meta['sha256']) ? (string) $meta['sha256'] : null;
    }
}

$config = [
    'urls' => $urls + [
        'engine' => $stamp('js/engine.js'),
        'pipeline' => $stamp('js/temporal_ocr_pipeline.js'),
        'worker' => $stamp('js/temporal_ocr_worker.js'),
        'labels' => $stamp('js/temporal_ocr_labels.json'),
    ],
    'sha256' => $hashes,
    'variants' => $variants,
    'missing' => $missing,
    'vendorVersion' => is_array($vendor) && isset($vendor['version']) ? $vendor['version'] : null,
    'server' => [
        'redcapVersion' => defined('REDCAP_VERSION') ? REDCAP_VERSION : null,
        'phpVersion' => PHP_VERSION,
        'serverSoftware' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : null,
        'moduleFolder' => basename($base),
    ],
];
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>OCR scan spike</title>
<style>
  :root { --ink: #141b22; --muted: #5b6670; --line: #d9dee2; --accent: #0b6e69; --bad: #b3261e; --warn: #8a5a00; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 15px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: #fff; }
  main { max-width: 760px; margin: 0 auto; padding: 16px; }
  h1 { font-size: 20px; margin: 0 0 4px; }
  h2 { font-size: 16px; margin: 24px 0 8px; padding-top: 12px; border-top: 1px solid var(--line); }
  p.note { color: var(--muted); margin: 0 0 12px; }
  button, .filebtn, select { font: inherit; min-height: 44px; padding: 8px 14px; margin: 4px 6px 4px 0; border: 1px solid var(--accent); border-radius: 6px; background: #fff; color: var(--accent); cursor: pointer; }
  button.primary { background: var(--accent); color: #fff; }
  button[aria-pressed="true"] { background: var(--accent); color: #fff; }
  button:disabled { opacity: .45; cursor: default; }
  button.big { min-height: 64px; min-width: 50%; font-size: 18px; }
  input[type=file] { position: absolute; width: 1px; height: 1px; opacity: 0; }
  input[type=text] { font: inherit; min-height: 40px; padding: 4px 8px; }
  pre, textarea { font: 12px/1.4 ui-monospace, Menlo, Consolas, monospace; }
  pre { white-space: pre-wrap; word-break: break-word; margin: 0; }
  textarea { width: 100%; min-height: 160px; }
  .stage { position: relative; width: 100%; max-height: 60vh; aspect-ratio: 4 / 3; overflow: hidden; background: #000; border-radius: 6px; touch-action: none; }
  .stage video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
  .stage .aim { position: absolute; left: 18%; right: 18%; top: 22%; bottom: 22%; border: 2px solid rgba(255,255,255,.9); border-radius: 8px; pointer-events: none; }
  .stage .aim.auto { border-color: #4cd964; border-width: 4px; }
  .stage .aim.confirm, .stage .aim.choose { border-color: #ffb020; border-width: 4px; }
  .stage.whole .aim { display: none; }
  .row { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; }
  .row label { display: flex; align-items: center; gap: 8px; }
  #outcome { font-size: 20px; font-weight: 700; min-height: 1.6em; margin: 8px 0 2px; word-break: break-all; }
  #outcome.auto { color: var(--accent); } #outcome.confirm, #outcome.choose { color: var(--warn); } #outcome.refuse, #outcome.wrong { color: var(--bad); }
  #detail { color: var(--muted); min-height: 1.4em; }
  .bad { color: var(--bad); }
  table { border-collapse: collapse; width: 100%; font-size: 13px; }
  td, th { text-align: left; border-bottom: 1px solid var(--line); padding: 4px 6px; vertical-align: top; }
  td.mono { font-family: ui-monospace, Menlo, Consolas, monospace; }
</style>
</head>
<body>
<main>
  <h1>OCR scan spike</h1>
  <p class="note">Phase O0 of the OCR plan. Nothing here is saved to REDCap. Load the reader, read the printed test labels, then press Copy results and paste them back.</p>

  <h2>1. This device and server</h2>
  <pre id="envOut">Checking...</pre>

  <h2>2. Reader</h2>
  <div class="row">
    <label>Detector <select id="variant"></select></label>
    <button id="loadBtn" class="primary">Load reader</button>
  </div>
  <pre id="loadOut"></pre>

  <h2>3. Rule and settings</h2>
  <div class="row">
    <label>Rule <select id="rule"></select></label>
    <label>Detector size <select id="detLimit"><option value="960">960 px</option><option value="640">640 px</option><option value="1280">1280 px</option></select></label>
  </div>
  <div class="row" id="customRow" hidden>
    <label>Pattern <input id="cPattern" type="text" size="28" placeholder="[A-Z]{2}[0-9]-[0-9]{4}[0-9A-Z]"></label>
    <label>Check <input id="cAlg" type="text" size="18" placeholder="iso7064_mod37_36 or none"></label>
  </div>
  <p class="note" id="ruleNote"></p>

  <h2>4. Live camera</h2>
  <div class="row">
    <button id="camBtn" class="primary">Start camera</button>
    <button id="stopBtn" disabled>Stop</button>
    <button id="switchBtn" disabled>Switch camera</button>
    <button id="torchBtn" aria-pressed="false" disabled>Light</button>
    <label>Zoom <input id="zoom" type="range" min="1" max="4" step="0.1" value="1" disabled></label>
  </div>
  <div class="stage" id="stage"><video id="video" playsinline muted autoplay></video><div class="aim" id="aim"></div></div>
  <div class="row">
    <button id="readBtn" class="primary big" disabled>Read label</button>
    <button id="rackBtn" disabled>Read rack</button>
    <button id="loopBtn" aria-pressed="false" disabled>Keep reading</button>
  </div>
  <div id="outcome" role="status" aria-live="polite"></div>
  <div id="detail"></div>

  <h2>5. Photo instead of live camera</h2>
  <label class="filebtn" for="photoCam">Take a photo</label><input id="photoCam" type="file" accept="image/*" capture="environment">
  <label class="filebtn" for="photoPick">Choose a picture</label><input id="photoPick" type="file" accept="image/*">
  <label><input id="photoRack" type="checkbox"> read the photo as a rack</label>
  <pre id="photoOut"></pre>

  <h2>6. Reads</h2>
  <pre id="summary"></pre>
  <table><thead><tr><th>#</th><th>Outcome</th><th>ID</th><th>Truth</th><th>Frames</th><th>ms/frame</th></tr></thead><tbody id="reads"></tbody></table>

  <h2>7. Your own labels (optional)</h2>
  <p class="note">The page knows the IDs on the printed test sheet. To score your own labels too, paste their IDs here, one per line, and pick "Custom" as the rule.</p>
  <textarea id="ownTruth" aria-label="IDs of your own labels" style="min-height:90px"></textarea>

  <h2>8. Results</h2>
  <button id="copyBtn" class="primary">Copy results</button>
  <textarea id="results" readonly aria-label="Results to paste back"></textarea>
</main>
<script type="application/json" id="ocr-spike-config"><?php echo json_encode($config, $flags); ?></script>
<script src="<?php echo htmlspecialchars($stamp('js/temporal_ocr_spike.js'), ENT_QUOTES); ?>"></script>
</body>
</html>
