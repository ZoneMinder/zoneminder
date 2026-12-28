<?php
// REST API FilterComponent::buildFilter(): a REGEXP, NOT REGEXP or RLIKE filter whose pattern the
// database cannot compile (Name REGEXP:[ or Name NOT REGEXP:\() reached MySQL, which refused the
// query with a PDOException, and the client got a 500. The pattern is now tried against the
// database first and an invalid one is a 400. A valid pattern and every other operator build the
// same condition as before, and an unrelated database error is not turned into a 400.
//   php tests/php/test_api_filter_invalid_regexp.php

class App {
  public static function uses($class, $package) {}
}
class Component {}
class BadRequestException extends Exception {}

// The datasource: invalid patterns fail with the MariaDB error (1139) or a MySQL 8 style error (3693,
// whose message names a regular expression).
class FakeDataSource {
  public $probes = array();
  public $failWith = null;
  public function fetchAll($sql, $params = array()) {
    $this->probes[] = array($sql, $params);
    if ($this->failWith !== null) throw $this->failWith;
    if (in_array($params[1], array('[', '('), true)) {
      $e = new PDOException("SQLSTATE[42000]: Syntax error or access violation: 1139 Regex error 'missing terminating ]'");
      $e->errorInfo = array('42000', 1139, 'Regex error');
      throw $e;
    }
    if ($params[1] == '(mysql8') {
      $e = new PDOException('SQLSTATE[HY000]: General error: 3693 Mismatched parenthesis in regular expression.');
      $e->errorInfo = array('HY000', 3693, 'Mismatched parenthesis in regular expression.');
      throw $e;
    }
    return array(array(array('' => 0)));
  }
}
class ConnectionManager {
  public static $source;
  public static function getDataSource($name) { return self::$source; }
}

require_once __DIR__.'/../../web/api/app/Controller/Component/FilterComponent.php';

$failures = 0;
$passes = 0;

function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n";
  }
}

function build($named) {
  ConnectionManager::$source = new FakeDataSource();
  try {
    return (new FilterComponent())->buildFilter($named);
  } catch (Throwable $e) {
    return get_class($e).': '.$e->getMessage();
  }
}

check('REGEXP with a pattern that does not compile is a 400', build(array('Name REGEXP' => '[')), 'BadRequestException: Invalid regular expression: [');
check('NOT REGEXP with a pattern that does not compile is a 400', build(array('Name NOT REGEXP' => '(')), 'BadRequestException: Invalid regular expression: (');
check('RLIKE with a pattern that does not compile is a 400', build(array('Name RLIKE' => '[')), 'BadRequestException: Invalid regular expression: [');
check('a MySQL 8 regexp error is a 400', build(array('Name REGEXP' => '(mysql8')), 'BadRequestException: Invalid regular expression: (mysql8');

check('REGEXP with a valid pattern is unchanged', build(array('Name REGEXP' => '^m')), array('Name REGEXP' => '^m'));
check('NOT REGEXP with a valid pattern is unchanged', build(array('Name NOT REGEXP' => '^m')), array('Name NOT REGEXP' => '^m'));
check('REGEXP with an empty pattern is unchanged', build(array('Name REGEXP' => '')), array('Name REGEXP' => ''));
check('REGEXP with 0 is unchanged', build(array('Name REGEXP' => '0')), array('Name REGEXP' => '0'));

ConnectionManager::$source = new FakeDataSource();
(new FilterComponent())->buildFilter(array('Name REGEXP' => '^m'));
check('the pattern is passed to the database as a parameter, not in the SQL',
  ConnectionManager::$source->probes, array(array('SELECT ? REGEXP ?', array('', '^m'))));

foreach (array('Name LIKE' => 'a', 'Name =' => '[', 'Name' => '[', 'Name !=' => '(', 'Name IN' => '[') as $lhs => $value) {
  ConnectionManager::$source = new FakeDataSource();
  try { (new FilterComponent())->buildFilter(array($lhs => $value)); } catch (Throwable $e) {}
  check("$lhs does not ask the database about a pattern", ConnectionManager::$source->probes, array());
}

// A list given to REGEXP is refused before the database is asked, as before.
ConnectionManager::$source = new FakeDataSource();
check('REGEXP with a list is refused without asking the database', build(array('Name REGEXP' => array('a', 'b'))), 'BadRequestException: Invalid value for REGEXP: array');
check('no database question for the list', ConnectionManager::$source->probes, array());

// An error that is not about the pattern stays an error.
ConnectionManager::$source = new FakeDataSource();
$gone = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
$gone->errorInfo = array('HY000', 2006, 'MySQL server has gone away');
ConnectionManager::$source->failWith = $gone;
try {
  (new FilterComponent())->buildFilter(array('Name REGEXP' => '^m'));
  $got = 'no exception';
} catch (Throwable $e) {
  $got = get_class($e);
}
check('a database error unrelated to the pattern is not a 400', $got, 'PDOException');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
