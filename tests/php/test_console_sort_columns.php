<?php
// The console table sorted by any monitor column the request named, so sort=Pass or
// sort=Path let a user who can't see another monitor's credentials read them from
// where its row landed. Only the columns the table offers may be sorted by; any
// other name gets the default order.
//
// Run as: php tests/php/test_console_sort_columns.php [root]

$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$root = $argv[1] ?? __DIR__.'/../..';
$src = file_get_contents($root.'/web/ajax/console.php');
// Run the line that reads the sort column, with the function it calls when there is one.
if (preg_match('/^function consoleSortColumn\(.*?^\}/ms', $src, $m)) eval($m[0]);
if (!preg_match('/^  \$sort = .*;$/m', $src, $m)) {
  echo "FAIL - could not find where queryRequest() reads the sort column\n";
  exit(1);
}
$line = $m[0];
function sort_for($request) {
  global $line;
  $_REQUEST = $request;
  eval($line);
  return $sort;
}

// The sortable columns come from the table itself, so a new one can't be forgotten here.
$view = file_get_contents($root.'/web/skins/classic/views/console.php');
preg_match_all('/<th data-sortable="true"[^>]*? data-field="(\w+)"/', $view, $m);
$columns = $m[1];
check('the table offers sortable columns', count($columns) > 0, true);
foreach (array('Total', 'Hour', 'Day', 'Week', 'Month', 'Archived') as $period) $columns[] = $period.'Events';
foreach ($columns as $column) check("sort=$column", sort_for(array('sort' => $column)), $column);

check('no sort in the request', sort_for(array()), 'Sequence');
foreach (array('Pass', 'pass', 'User', 'Host', 'Path', 'SecondPath', 'ONVIF_URL', 'ONVIF_Username', 'ONVIF_Password',
    'ControlDevice', 'ControlAddress', 'JanusProfileOverride', 'NoSuchColumn', '') as $column) {
  check("sort=$column gets the default order", sort_for(array('sort' => $column)), 'Sequence');
}
check('sort[]=Pass gets the default order', sort_for(array('sort' => array('Pass'))), 'Sequence');

exit($failures ? 1 : 0);
