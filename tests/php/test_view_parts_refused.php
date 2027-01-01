<?php
// views/_options_users.php and the other files starting with _ are parts of a view.
// options.php checks canView('System') and then includes one, but index.php opened
// ?view=_options_users too, so any user could read the user list. ?view=js/monitor.js
// showed the name of every monitor in the same way.
// Run as: php tests/php/test_view_parts_refused.php

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$web = __DIR__.'/../../web';
preg_match('/^function detaintPath\(.*?^}/ms', file_get_contents($web.'/includes/functions.php'), $m);
eval($m[0]);
preg_match("/^if \(.*\) \\\$view = 'error';$/m", file_get_contents($web.'/index.php'), $m);
$guard = $m[0] ?? '';

function opened($request) {
  global $guard;
  $view = detaintPath($request);
  eval($guard);
  return $view;
}

$parts = glob($web.'/skins/classic/views/_*.php');
check('there are parts to test', count($parts) > 0, true);
foreach ($parts as $file) {
  $part = basename($file, '.php');
  check("$part is refused", opened($part), 'error');
}
foreach (array('js/monitor.js', './_options_users', '../_options_users') as $path)
  check("$path is refused", opened($path), 'error');
foreach (array('options', 'console', 'report_event_audit', 'none') as $view)
  check("$view is opened", opened($view), $view);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
