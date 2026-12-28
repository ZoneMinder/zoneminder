<?php
// POST /api/tags took the events to tag from EventIds only as a comma separated string ("1,2"). A JSON list
// ({"Name":"x","EventIds":[1,2]}) was ignored, so the tag was saved with no events and the answer was still
// "Saved"; groups/add takes both forms. add() now reads a list too, and the events in it go through the same
// requireEventsView() check as the string form.
//
// TagsController can't be loaded without CakePHP, so add() and the AppController helpers it calls are taken
// from the source and run against stubs.
// Run as: php tests/php/test_api_tag_add_event_ids_list.php [root]   (root defaults to the repo)

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".json_encode($got).", want ".json_encode($want).")\n"; }
}

$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';

if (!class_exists('BadRequestException')) { class BadRequestException extends Exception {} }
if (!class_exists('UnauthorizedException')) { class UnauthorizedException extends Exception {} }
if (!class_exists('NotFoundException')) { class NotFoundException extends Exception {} }
if (!function_exists('__')) { function __($s) { return $s; } }
eval('namespace ZM; function Error($s) {}');

class FakeResponse { public $status = 200; function statusCode($c = null) { if ($c) $this->status = $c; return $this->status; } }
class FakeRequest {
  public $data;
  function __construct($data) { $this->data = $data; }
  function is($type) { return in_array('post', array_map('strtolower', (array)$type)); }
}
class FakeTag {
  public $id = null, $alias = 'Tag', $primaryKey = 'Id', $validationErrors = array();
  public $hasAndBelongsToMany = array('Event' => array('associationForeignKey' => 'EventId'));
  public $saved = null;
  function create() {}
  function saveAssociated($data = null, $options = array()) { $this->saved = $data; $this->id = 7; return true; }
}

function extract_method($file, $name) {
  $source = file_get_contents($file);
  $start = strpos($source, 'function '.$name.'(');
  if ($start === false) return null;
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  return substr($source, $start, $i - $start + 1);
}

$app = $root.'/web/api/app/Controller/AppController.php';
$helpers = '';
foreach (array('requestField', 'requestAssociatedIds', 'pinRequestId') as $name) {
  $m = extract_method($app, $name);
  if ($m === null) { $failures++; echo "FAIL - no $name() in $app\n"; continue; }
  $helpers .= $m."\n";
}
$add = extract_method($root.'/web/api/app/Controller/TagsController.php', 'add');
if ($add === null) { echo "FAIL - no add() in TagsController\n"; exit(1); }
eval('class TagsHarness { public $request, $response, $Tag, $vars = array(), $viewed = array();
  function set($v, $value = null) { $this->vars = array_merge($this->vars, is_array($v) ? $v : array($v => $value)); }
  function requireEventsView($ids) { $this->viewed[] = $ids; }
  '.$helpers.$add.' }');

function run_add($data) {
  global $user;
  $user = null;
  $h = new TagsHarness();
  $h->request = new FakeRequest($data); $h->response = new FakeResponse;
  $h->Tag = new FakeTag();
  try {
    $h->add();
  } catch (Throwable $e) {
    return array(get_class($e), $h);
  }
  return array('ok', $h);
}
function linked($h) { return isset($h->Tag->saved['Event']) ? $h->Tag->saved['Event'] : 'none'; }

list($r, $h) = run_add(array('Name' => 'x', 'EventIds' => array(1, 2)));
check('a list in EventIds answers Saved', $h->vars['message'], 'Saved');
check('a list in EventIds links its events', linked($h), array('Event' => array(1, 2)));
check('the events in the list are checked for view', $h->viewed, array(array(1, 2)));

list($r, $h) = run_add(array('Tag' => array('Name' => 'x', 'EventIds' => array('3', 4))));
check('a list in Tag[EventIds] links its events as numbers', linked($h), array('Event' => array(3, 4)));
check('EventIds is not saved as a column', isset($h->Tag->saved['Tag']['EventIds']), false);

list($r, $h) = run_add(array('Name' => 'x', 'EventIds' => '1,2'));
check('the string form still links its events', linked($h), array('Event' => array(1, 2)));
check('the string form is checked for view', $h->viewed, array(array(1, 2)));

list($r, $h) = run_add(array('Name' => 'x', 'EventIds' => array(1, 2), 'Event' => array(5)));
check('an Event list in the request wins over EventIds', linked($h), array('Event' => array(5)));

list($r, $h) = run_add(array('Name' => 'x', 'EventIds' => array()));
check('an empty list adds the tag with no links', linked($h), 'none');
check('an empty list checks no event', $h->viewed, array());

foreach (array('an empty string' => '', 'no EventIds' => null) as $label => $value) {
  $data = array('Name' => 'x');
  if ($value !== null) $data['EventIds'] = $value;
  list($r, $h) = run_add($data);
  check("$label adds the tag with no links", linked($h), 'none');
  check("$label answers Saved", $h->vars['message'], 'Saved');
}

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
