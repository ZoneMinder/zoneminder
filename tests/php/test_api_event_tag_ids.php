<?php
// PUT /api/events/N.json with a Tag list saves by replacing the event's tags. An id that is no tag
// was a foreign key error answered as a 500, and a list of entries that are not ids, such as tag
// names, answered Saved and removed every tag of the event. Event::beforeValidate() now refuses
// both with a validation error. Whatever Cake accepted as an id before still works: numeric strings
// with a sign, spaces, a decimal point or an exponent, whole floats, both join row shapes, the Tag
// wrapper, and an empty list, "" or null (all clear the tags).
//
// Event can't be loaded without CakePHP, so beforeValidate() is taken from the source and run
// against stubs.
// Run as: php tests/php/test_api_event_tag_ids.php

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$source = file_get_contents(__DIR__.'/../../web/api/app/Model/Event.php');
$start = strpos($source, 'public function beforeValidate(');
if ($start === false) {
  echo "FAIL - Event::beforeValidate() not found\n";
  exit(1);
}
$open = strpos($source, '{', $start);
$depth = 0;
for ($i = $open; $i < strlen($source); $i++) {
  if ($source[$i] == '{') $depth++;
  else if ($source[$i] == '}' && --$depth == 0) break;
}
$method = substr($source, $start, $i - $start + 1);

// A warning or deprecation from the checks is a failure.
$warnings = 0;
set_error_handler(function ($n, $s) { global $warnings; $warnings++; echo "warning: $s\n"; return true; });

class FakeTag {
  public $existing = array(1, 2, 3);
  public $queries = 0;
  function find($type, $options) {
    $this->queries++;
    return count(array_intersect($options['conditions']['Tag.Id'], $this->existing));
  }
}
class ClassRegistry {
  public static $tag;
  static function init($name) { return self::$tag; }
}
class FakeAppModel {
  public $data = array();
  public $invalid = array();
  function invalidate($field, $message) { $this->invalid[$field][] = $message; }
  function beforeValidate($options = array()) { return true; }
}
eval('class FakeEvent extends FakeAppModel { '.$method.' }');

function run($data) {
  ClassRegistry::$tag = new FakeTag();
  $e = new FakeEvent();
  $e->data = $data;
  $r = $e->beforeValidate();
  return array($r, isset($e->invalid['Tag']), ClassRegistry::$tag->queries);
}

foreach (array(
  'ids' => array(array(1, 2), false),
  'ids as strings' => array(array('1', '3'), false),
  'string ids Cake takes as numbers' => array(array(' 3', '+3', '3.0', '1e0'), false),
  'whole float ids' => array(array(3.0, 1e0), false),
  'join row with a whole float TagId' => array(array(array('TagId' => 3.0)), false),
  'wrapper with an empty string' => array(array('Tag' => ''), false),
  'wrapper with null' => array(array('Tag' => null), false),
  'tag wrapper' => array(array('Tag' => array(1, 2)), false),
  'join rows by TagId' => array(array(array('TagId' => 1), array('TagId' => '2')), false),
  'join rows by EventsTag' => array(array(array('Id' => 1, 'Name' => 'a', 'EventsTag' => array('TagId' => 1, 'EventId' => 5))), false),
  'empty list clears the tags' => array(array(), false),
  'id that is no tag' => array(array(1, 999), true),
  'only an id that is no tag' => array(array(999), true),
  'tag names' => array(array('a', 'b'), true),
  'a name among ids' => array(array(1, 'b'), true),
  'float id with a fraction' => array(array(1.5), true),
  'string id with a fraction' => array(array('1.5'), true),
  'id 0' => array(array(0), true),
  'negative id' => array(array('-1'), true),
  'booleans' => array(array(true), true),
  'huge float' => array(array(1e30), true),
  'huge string' => array(array('99999999999999999999'), true),
  'infinity as a float' => array(array(INF), true),
  'infinity as a string' => array(array('INF'), true),
  'above the column range' => array(array('4294967296'), true),
  'row without TagId' => array(array(array('Name' => 'a')), true),
  'nested list' => array(array(array(1)), true),
  'null entry' => array(array(null), true),
  'wrapper with a name' => array(array('Tag' => array('a')), true),
) as $name => $case) {
  list($r, $invalid) = run(array('Tag' => $case[0]));
  check("Tag $name: validation continues", $r, true);
  check("Tag $name: ".($case[1] ? 'refused' : 'accepted'), $invalid, $case[1]);
}

list($r, $invalid, $queries) = run(array('Event' => array('Name' => 'x')));
check('no Tag: accepted', $invalid, false);
check('no Tag: no query', $queries, 0);
list($r, $invalid, $queries) = run(array('Tag' => array()));
check('empty list: no query', $queries, 0);
list($r, $invalid, $queries) = run(array('Tag' => array(1, 1, 2)));
check('repeated ids: one query', $queries, 1);
check('repeated ids: accepted', $invalid, false);
list($r, $invalid) = run(array('Tag' => 'a'));
check('a Tag that is not a list is left to Cake, which ignores it', $invalid, false);

check('no warnings or deprecations', $warnings, 0);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
?>
