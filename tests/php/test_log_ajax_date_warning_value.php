<?php
// The log view's StartDateTime and EndDateTime warnings printed the request value with print_r(), so an
// array or a string with line breaks could add lines to the log. They go through logRequestValue() now.
//   php tests/php/test_log_ajax_date_warning_value.php

$source = file_get_contents(__DIR__.'/../../web/ajax/log.php');
$passes = 0;
$failures = 0;
function check($ok, $what) {
  global $passes, $failures;
  if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "not ok - $what\n"; }
}

check(strpos($source, 'print_r($_REQUEST[') === false, 'the request value is not dumped with print_r');
check(preg_match('/function logRequestValue\(.*?\n}\n/s', $source, $m) === 1, 'logRequestValue exists');
if (!$m) { echo "\n$passes passed, $failures failed\n"; exit(1); }
eval($m[0]);

check(logRequestValue("2026-01-01\n2026-01-01 00:00:00 zma Error forged") === '2026-01-01?2026-01-01 00:00:00 zma Error forged', 'line breaks are replaced');
check(logRequestValue(array('a' => "x\ny")) === 'array', 'an array is named by its type');
check(strlen(logRequestValue(str_repeat('a', 500))) === 64, 'a long value is cut');
check(logRequestValue('not a date') === 'not a date', 'a plain value is kept');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
