<?php
// ajax/frames.php put an unrecognised task into its error message unescaped,
// and raised "Array to string conversion" when task was a list. It also had a
// second check in the switch that ended in ZM\Fatal(), which sends no body.
// It must answer once, through ajaxError(), like ajax/events.php does.
// Run: php tests/php/test_ajax_frames_unknown_task.php   (from the repo root)

namespace ZM {
  class FatalCalled extends \Exception {}
  function Debug($m) {}
  function Error($m) {}
  function Warning($m) {}
  function Fatal($m) { throw new FatalCalled($m); }
  class Event {
    public function __construct($id) {}
    public function canView() { return true; }
  }
}

namespace {
  class AjaxErrorThrown extends \Exception {}

  $cases = array(
    'text' => array('bogus<b>', "Unrecognised task 'bogus&lt;b&gt;'"),
    'list' => array(array('query'), "Unrecognised task ''"),
    'missing' => array(null, 'This request requires a task to be set'),
  );

  // frames.php declares functions, so each case needs its own process.
  if (!isset($argv[1])) {
    $fail = 0;
    foreach (array_keys($cases) as $case) {
      passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$case, $rc);
      if ($rc) $fail++;
    }
    exit($fail ? 1 : 0);
  }

  $warnings = array();
  set_error_handler(function($no, $str) { $GLOBALS['warnings'][] = $str; return true; });

  class StubUser { public function Username() { return 'u'; } }
  $user = new StubUser();
  function canView($a) { return true; }
  function validInt($v) { return (int)$v; }
  function validHtmlStr($v) {
    if (is_null($v) or is_array($v)) return '';
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
  }
  function ajaxError($m) { throw new AjaxErrorThrown($m); }
  function ajaxResponse($d) { throw new \Exception('answered with data'); }

  list($task, $expected) = $cases[$argv[1]];
  $_REQUEST = array('eid' => '1');
  if ($task !== null) $_REQUEST['task'] = $task;

  $got = 'no error';
  try {
    include __DIR__.'/../../web/ajax/frames.php';
  } catch (AjaxErrorThrown $e) {
    $got = $e->getMessage();
  } catch (\ZM\FatalCalled $e) {
    $got = 'ZM\\Fatal (empty response)';
  } catch (\Exception $e) {
    $got = $e->getMessage();
  }

  $ok = ($got === $expected and !$warnings);
  echo ($ok ? 'ok - ' : 'NOT OK - ').$argv[1].' task: '.$got.($warnings ? ' ['.implode('; ', $warnings).']' : '')."\n";
  exit($ok ? 0 : 1);
}
