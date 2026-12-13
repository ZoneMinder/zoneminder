<?php
/*
 * Downloading events with an empty or blank MonitorId[] selection must match no
 * events. The Monitor term was added with an empty value, which FilterTerm
 * treats as no term, so the download exported every event the rest of the
 * filter matched.
 *
 * Run: php tests/php/test_download_empty_monitor_ids.php [root]
 */
namespace {
  $root = isset($argv[1]) ? $argv[1] : dirname(__DIR__, 2);
  class FakeFilter {
    public $terms = array();
    public function addTerm($t) { $this->terms[] = $t; return $this; }
  }
  $tests = 0;
  $failures = 0;
  function check($label, $cond) {
    global $tests, $failures;
    $tests++;
    if ($cond) echo "  ok  - $label\n"; else { $failures++; echo "  NOT OK - $label\n"; }
  }

  $src = file_get_contents($root.'/web/ajax/modals/download.php');
  if (!preg_match('/if \(isset\(\$_REQUEST\[\'MonitorId\'\]\).*?\n  \}\n/s', $src, $m)) {
    echo "MonitorId block not found\n";
    exit(1);
  }
  function run_block($code, $ids) {
    $filter = new FakeFilter();
    $_REQUEST = array('MonitorId' => $ids);
    eval($code);
    return $filter->terms;
  }
  function monitor_val($terms) {
    return count($terms) ? $terms[0]['val'] : null;
  }

  $empty = run_block($m[0], array());
  check('an empty MonitorId list adds a Monitor term', count($empty) === 1);
  check('the empty list term is monitor 0, not empty', count($empty) === 1 and $empty[0]['val'] === '0');

  $blank = run_block($m[0], array(''));
  check('a blank MonitorId entry adds a Monitor term', count($blank) === 1);
  check('the blank entry term is monitor 0, not empty', count($blank) === 1 and $blank[0]['val'] === '0');

  $spaces = run_block($m[0], array('   '));
  check('a whitespace MonitorId entry is monitor 0, not empty', count($spaces) === 1 and $spaces[0]['val'] === '0');

  $mixed = run_block($m[0], array('', '5'));
  check('a blank entry is dropped and the real monitor kept', count($mixed) === 1 and $mixed[0]['val'] === '5');

  $two = run_block($m[0], array('5', '7'));
  check('a non-empty list is unchanged', count($two) === 1 and $two[0]['val'] === '5,7');

  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
