<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require 'D:/SCRIPTS_PATH/redcap-universal-validator/.claude/worktrees/test-tag-counter-0b2706/tests/support/rights_counter_harness.php';
ini_set('session.use_cookies','0'); ini_set('session.save_path', sys_get_temp_dir()); ini_set('session.cache_limiter',''); @session_start();
function notes($m){ ob_start(); $m->redcap_every_page_top(RC::PID); return trim(strip_tags(ob_get_clean())); }
function clerk($forms=[], $g=null, $more=[]) { return ['rights'=>['forms'=>$forms+['screen_form'=>'130','visit_form'=>'130'],'group_id'=>$g,'expiration'=>'']+$more]; }
function outc($m){ $o=[]; foreach(rcLogged($m,'uvalidate-counter') as $e) $o[]=$e['field'].'='.$e['outcome'].':'.($e['value']??''); return implode(' ',$o); }
function j($x){ return json_encode($x, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
