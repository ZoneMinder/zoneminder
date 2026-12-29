<?php
// The Config API blanks the value of an option flagged Private. An option set in
// zm.conf or conf.d is listed a second time from the file, without its flag, so
// that copy must be blanked as well.
//
// Runs the real ConfigsController with Cake stubbed, from a source checkout:
// php tests/php/test_api_configs_private_file_values.php

class App { public static function uses($class, $package) {} }
function __($s) { return $s; }
class NotFoundException extends Exception {}
class UnauthorizedException extends Exception {}
class ForbiddenException extends Exception {}

class StubConfigModel {
  public $recursive;
  public $primaryKey = 'Name';
  public function rows() {
    return array(
      array('Config'=>array('Name'=>'ZM_AUTH_HASH_SECRET', 'Value'=>'secret-in-row', 'Private'=>'1')),
      array('Config'=>array('Name'=>'ZM_TEST_PUBLIC', 'Value'=>'public-in-row', 'Private'=>'0')),
    );
  }
  public function find($type, $options = array()) { return $this->rows(); }
  public function findByName($name, $fields = null) {
    foreach ($this->rows() as $row) if ($row['Config']['Name'] == $name) return $row;
    return array();
  }
}
class AppController {
  public $Config;
  public $out = array();
  public function __construct() { $this->Config = new StubConfigModel(); }
  public function set($vars) { $this->out = $vars; }
}
// ConfigsController calls ZM\configValueWithoutCredentials(), which the app loads
// with the logger.
require_once(__DIR__.'/../../web/includes/log_redact.php');
require_once(__DIR__.'/../../web/api/app/Controller/ConfigsController.php');

$failures = 0;
$passes = 0;
function check($name, $cond) {
  global $failures, $passes;
  if ($cond) { $passes++; echo "ok - $name\n"; }
  else { $failures++; echo "not ok - $name\n"; }
}

$configvals = array(
  'ZM_AUTH_HASH_SECRET' => 'secret-in-file',
  'ZM_TEST_PUBLIC' => 'public-in-file',
  'ZM_PATH_WEB' => '/usr/share/zoneminder/www',
  'ZM_DB_PASS' => 'db-password',
);
$user = array('System' => 'View');

$c = new ConfigsController();
$c->index();
$json = json_encode($c->out['configs']);
check('the list does not hold the row of a private option', strpos($json, 'secret-in-row') === false);
check('the list does not hold a private option set in a file', strpos($json, 'secret-in-file') === false);
check('the list does not hold the database password', strpos($json, 'db-password') === false);
check('the list still holds a public option set in a file', strpos($json, 'public-in-file') !== false);
check('the list still holds a setting that is only in the file', strpos($json, 'zoneminder') !== false);
check('the list keeps every entry', count($c->out['configs']) === 6);

$c->viewByName('ZM_AUTH_HASH_SECRET');
check('a private option looked up by name is blank', $c->out['config'] === array('Value' => ''));

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
