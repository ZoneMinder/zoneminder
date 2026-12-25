<?php
// ajax/snapshots.php and ajax/reports.php answered an unrecognised task with
// ZM\Fatal(), which exits with an empty body, so the page got no JSON error.
// They must answer through ajaxError() like ajax/events.php does.
// Run: php tests/php/test_ajax_unknown_task_json.php   (from the repo root)

namespace ZM {
  class FatalCalled extends \Exception {}
  function Debug($m) {}
  function Error($m) {}
  function Warning($m) {}
  function Fatal($m) { throw new FatalCalled($m); }
  class Filter {}
  class Snapshot {}
  class Report {}
}

namespace {
  if (!isset($argv[1])) {
    $fail = 0;
    foreach (array('snapshots', 'reports') as $name) {
      passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$name, $rc);
      if ($rc) $fail++;
    }
    exit($fail ? 1 : 0);
  }

  $stub = sys_get_temp_dir().'/zm_unk_task_'.getmypid();
  mkdir($stub.'/includes', 0777, true);
  foreach (array('Snapshot', 'Filter', 'Report') as $f) file_put_contents($stub.'/includes/'.$f.'.php', "<?php\n");
  set_include_path($stub.PATH_SEPARATOR.get_include_path());

  class StubUser { public function Username() { return 'u'; } }
  $user = new StubUser();
  function canView($a) { return true; }
  function ajaxError($m) { $GLOBALS['err'] = $m; throw new \Exception('ajaxError'); }
  function ajaxResponse($d) { $GLOBALS['resp'] = $d; }
  function validHtmlStr($s) { return htmlspecialchars($s); }

  $name = $argv[1];
  $_REQUEST = array('task' => 'bogus<b>', 'ids' => array('1'));
  $GLOBALS['err'] = null;
  $outcome = 'returned without an error';
  try {
    include __DIR__.'/../../web/ajax/'.$name.'.php';
  } catch (\ZM\FatalCalled $e) {
    $outcome = 'ZM\\Fatal (empty response)';
  } catch (\Exception $e) {
  }
  system('rm -rf '.escapeshellarg($stub));
  $ok = ($GLOBALS['err'] !== null and strpos($GLOBALS['err'], 'bogus&lt;b&gt;') !== false);
  echo ($ok ? 'ok - ' : 'NOT OK - ')."$name answers an unknown task with a JSON error".($ok ? '' : " ($outcome)")."\n";
  exit($ok ? 0 : 1);
}
