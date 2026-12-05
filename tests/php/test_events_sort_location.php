<?php
// The events list Location column is built by events.js from Latitude and Longitude. Sorting on it
// sent sort=Location, which matched no column, so ORDER BY was dropped altogether.
//
// Runs the sort block of web/ajax/events.php with the real ZM\Filter::buildSortSql().
//
// Run as: php tests/php/test_events_sort_location.php [repo root]

namespace ZM {
  function Warning($s) {}
}

namespace {
  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  $src = file_get_contents($root.'/web/ajax/events.php');
  $lib = file_get_contents($root.'/web/includes/Filter.php');
  if (!preg_match('/^  \$columns = array\(.*?(?=^  \$values = array\(\);)/ms', $src, $block)
    or !preg_match('/^\s*const SORT_PART_RE = .*?;$/ms', $lib, $re)
    or !preg_match('/^  public static function buildSortSql\(.*?^  }$/ms', $lib, $fn)) {
    echo "FAIL could not extract the sort code\n";
    exit(1);
  }
  eval('namespace ZM; class Filter { '.$re[0].' '.$fn[0].' }');

  function order_by($sort, $order) {
    global $block;
    eval($block[0]);
    return $sort;
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  check('Location ascending', order_by('Location', 'asc'), 'E.Latitude ASC, E.Longitude ASC');
  check('Location descending', order_by('Location', 'desc'), 'E.Latitude DESC, E.Longitude DESC');
  check('Location with its own direction', order_by('Location DESC', 'asc'), 'E.Latitude DESC, E.Longitude DESC');
  check('Location after another column', order_by('Name,Location', 'asc'), 'E.Name ASC, E.Latitude ASC, E.Longitude ASC');
  check('another column is unchanged', order_by('Name', 'desc'), 'E.Name DESC');
  check('an unknown column is still refused', order_by('Nope', 'asc'), '');

  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
