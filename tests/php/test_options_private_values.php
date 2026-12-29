<?php
// The Options page admits System=View. It must not send such a user the value of
// an option flagged Private (ZM_AUTH_HASH_SECRET and other credentials).
//
// Renders the real views/options.php with the web bootstrap stubbed, so it runs
// from a source checkout: php tests/php/test_options_private_values.php

// options.php calls ZM\configValueWithoutCredentials(), which the app loads with
// the logger.
require_once(__DIR__.'/../../web/includes/log_redact.php');

$failures = 0;
$passes = 0;
function check($name, $cond) {
  global $failures, $passes;
  if ($cond) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name\n"; }
}

define('ZM_CONFIG', '/etc/zm/zm.conf');
define('ZM_CONFIG_SUBDIR', '/etc/zm/conf.d');

function row($name, $type, $value, $private, $constant = null) {
  define($name, $constant === null ? $value : $constant);
  return array('Name'=>$name, 'Type'=>$type, 'Value'=>$value, 'Private'=>$private, 'System'=>'0',
    'Category'=>'config', 'Hint'=>'', 'Prompt'=>'Prompt for '.$name);
}
$rows = array(
  row('ZM_AUTH_HASH_SECRET', 'string', 'secret-in-string', '1'),
  row('ZM_TEST_PRIVATE_TEXT', 'text', 'secret-in-text', '1'),
  row('ZM_TEST_PRIVATE_FILE', 'string', 'secret-in-row', '1', 'secret-in-file'),
  row('ZM_TEST_PUBLIC', 'string', 'public-value', '0'),
  row('ZM_TEST_PUBLIC_FILE', 'string', 'public-row', '0', 'public-in-file'),
);

class StubDb {
  public function query($sql) { global $rows; return new ArrayIterator($rows); }
}
function dbFetchNext($result) {
  if (!$result->valid()) return false;
  $row = $result->current();
  $result->next();
  return $row;
}
function canView($area) { global $level; return $area == 'System' and $level != 'None'; }
function canEdit($area) { global $level; return $area == 'System' and $level == 'Edit'; }
function translate($s) { return $s; }
function validHtmlStr($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function makeHelpLink($name) { return ''; }
function xhtmlHeaders($file, $title) {}
function getBodyTopHTML() {}
function getNavBarHTML() { return ''; }
function xhtmlFooter() {}

function render($as) {
  global $level;
  $level = $as;
  $_REQUEST = array('view'=>'options', 'tab'=>'config');
  $view = 'options';
  $skin = 'classic';
  $css = 'base';
  $OLANG = array();
  $dbConn = new StubDb();
  ob_start();
  include(__DIR__.'/../../web/skins/classic/views/options.php');
  return ob_get_clean();
}

$html = render('View');
check('System=View still gets the page', strpos($html, 'name="newConfig[ZM_AUTH_HASH_SECRET]"') !== false);
check('System=View is not sent a private string', strpos($html, 'secret-in-string') === false);
check('System=View is not sent a private text value', strpos($html, 'secret-in-text') === false);
check('System=View is not sent the row behind an overridden private value', strpos($html, 'secret-in-row') === false);
check('System=View is not sent a private value set in a file', strpos($html, 'secret-in-file') === false);
check('System=View is told each private value is hidden', substr_count($html, 'PrivateValueHidden') === 3);
check('System=View still sees a public value', strpos($html, 'value="public-value"') !== false);
check('System=View still sees the note on an overridden public value', strpos($html, 'public-in-file') !== false);

$html = render('Edit');
check('System=Edit still sees a private value', strpos($html, 'value="secret-in-string"') !== false);
check('System=Edit still sees the note on an overridden private value', strpos($html, 'secret-in-file') !== false);
check('System=Edit is not told a value is hidden', strpos($html, 'PrivateValueHidden') === false);

$SLANG = array();
include(__DIR__.'/../../web/lang/en_gb.php');
check('the notice has English text', !empty($SLANG['PrivateValueHidden']));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
