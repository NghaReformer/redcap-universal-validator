<?php
/**
 * tests/mysql/support/module_stub.php - the module itself over a real
 * connection, for the cases that run its own code against MySQL
 * (tests/mysql/cases/lookup_live.php and the processes it starts,
 * tests/mysql/support/throttle_child.php).
 *
 * The framework's AbstractExternalModule is stood in for by a class whose
 * query() goes to $db, an object with query($sql, $params) as
 * UvFlakyModule has it; log() and the system settings are kept in arrays a
 * case can read. Then UniversalValidator.php is loaded as REDCap loads it.
 */

namespace ExternalModules {
    if (PHP_SAPI !== 'cli') {
        // A test or a tool, never a page: answer a web request with 404 and stop.
        http_response_code(404);
        exit;
    }
    if (!class_exists('ExternalModules\AbstractExternalModule', false)) {
        class AbstractExternalModule {
            /** @var object|null what query() runs on: an object with query($sql, $params) */
            public $db = null;
            /** @var array each [message, parameters] the module logged */
            public $logCalls = array();
            public $systemSettings = array();
            public function query($sql, $params = array()) { return $this->db->query($sql, $params); }
            public function log($m, $p = array()) { $this->logCalls[] = array($m, $p); return count($this->logCalls); }
            public function getSystemSetting($k) { return isset($this->systemSettings[$k]) ? $this->systemSettings[$k] : null; }
            public function setSystemSetting($k, $v) { $this->systemSettings[$k] = $v; }
            public function getProjectSetting($k, $pid = null) { return null; }
            public function getProjectId() { return null; }
        }
    }
}

namespace {
    require_once __DIR__ . '/../../../UniversalValidator.php';

    /** A private method of the module, called with $args. */
    function uv_module_call($module, $name, array $args = array()) {
        $m = new \ReflectionMethod($module, $name);
        $m->setAccessible(true);
        return $m->invokeArgs($module, $args);
    }
}
