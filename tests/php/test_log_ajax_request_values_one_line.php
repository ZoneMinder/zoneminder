<?php
// The log view's queryRequest() and logFilter() logged offset, limit, sort and
// the advanced search column name as the request sent them, so a value with a
// line break wrote a second, made up line to the file log and syslog. They go
// through logRequestValue() now, as the date warnings do.
//   php tests/php/test_log_ajax_request_values_one_line.php [repo root]

namespace ZM {
  function Error($m) { $GLOBALS['logged'][] = $m; }
  function Warning($m) { $GLOBALS['logged'][] = $m; }
  function Debug($m) {}
}

namespace {
  $root = $argv[1] ?? __DIR__.'/../..';
  $source = file_get_contents($root.'/web/ajax/log.php');
  foreach (array('logColumns', 'logAltColumns', 'logRequestValue', 'logDateTimeTimestamp', 'logFilter', 'queryRequest') as $name) {
    if (!preg_match('/^function '.$name.'\(.*?^}\n/ms', $source, $m)) {
      if ($name == 'logRequestValue' or $name == 'logDateTimeTimestamp') continue;
      echo "not ok - could not find $name in log.php\n";
      exit(1);
    }
    eval($m[0]);
  }
  if (!function_exists('logRequestValue')) {
    function logRequestValue($v) { return is_string($v) ? $v : gettype($v); }
  }

  $passes = 0;
  $failures = 0;
  function check($ok, $what) {
    global $passes, $failures;
    if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "not ok - $what\n"; }
  }
  function one_line($messages) {
    foreach ($messages as $m) if (preg_match('/[\r\n]/', $m)) return false;
    return count($messages) > 0;
  }

  // offset, limit and sort are refused before any query is made
  $GLOBALS['logged'] = array();
  $_REQUEST = array('offset' => "1\nforged offset", 'limit' => "2\nforged limit", 'sort' => "x\nforged sort");
  queryRequest();
  check(count($GLOBALS['logged']) == 3, 'bad offset, limit and sort are each logged');
  check(one_line($GLOBALS['logged']), 'each is logged on one line');

  // an advanced search column name is an array key, which keeps a line break
  $GLOBALS['logged'] = array();
  $_REQUEST = array('filter' => json_encode(array("a\nforged column" => '1')));
  try { logFilter(); } catch (Throwable $e) {}
  check(count($GLOBALS['logged']) >= 1, 'an unknown search column is logged');
  check(one_line($GLOBALS['logged']), 'and logged on one line');

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
