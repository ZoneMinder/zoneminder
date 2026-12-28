<?php
// A saved MontageSort order puts the monitors it lists first in Montage Review.
// A monitor missing from the saved list (one added after the order was saved)
// has to stay in the page, after the listed ones, not drop out of it.
//
// The preference block is cut out of the view by its markers and run with a
// stand-in for the saved preference, so no database or session is needed.
//
// Run: php tests/php/test_montagereview_sort_preference.php   (from the repo root)

namespace ZM {
  class User_Preference {
    public static $value = null;
    public $v;
    public function __construct($v) { $this->v = $v; }
    public static function find_one($args) {
      return self::$value === null ? null : new self(self::$value);
    }
    public function Value() { return $this->v; }
  }
  function Debug($m) {}
}

namespace {
  function array_to_hash_by_key($key, $array) {
    $results = array();
    foreach ($array as $a) $results[$a[$key]] = $a;
    return $results;
  }

  $passed = 0;
  $failed = 0;
  function check($label, $ok, $detail = '') {
    global $passed, $failed;
    if ($ok) {
      $passed++;
      echo "  ok $label\n";
    } else {
      $failed++;
      echo "  FAIL $label $detail\n";
    }
  }

  $source = file_get_contents(__DIR__.'/../../web/skins/classic/views/montagereview.php');
  $start = strpos($source, "\$preference = ZM\\User_Preference::find_one([");
  $end = strpos($source, "\$liveMode = 0;");
  if ($start === false || $end === false) {
    echo "  FAIL could not find the preference block\n";
    exit(1);
  }
  $block = substr($source, $start, $end - $start);

  function order($saved, $ids) {
    global $block;
    ZM\User_Preference::$value = $saved;
    $user = new class { public function Id() { return 1; } };
    $displayMonitors = array_map(function($id) { return array('Id'=>$id, 'Name'=>"m$id"); }, $ids);
    $_SESSION = array();
    eval($block);
    return array_map(function($m) { return (int)$m['Id']; }, $displayMonitors);
  }

  check('no saved order keeps the order given',
    order(null, array(1, 2, 3)) === array(1, 2, 3));
  check('a saved order sorts the monitors',
    order('3,1,2', array(1, 2, 3)) === array(3, 1, 2));
  check('a monitor missing from the saved order stays, after the listed ones',
    order('3,1', array(1, 2, 3)) === array(3, 1, 2), json_encode(order('3,1', array(1, 2, 3))));
  check('several unlisted monitors keep their own order',
    order('4', array(1, 2, 3, 4, 5)) === array(4, 1, 2, 3, 5), json_encode(order('4', array(1, 2, 3, 4, 5))));
  check('a listed monitor that is not shown is skipped',
    order('9,2,1', array(1, 2, 3)) === array(2, 1, 3), json_encode(order('9,2,1', array(1, 2, 3))));
  check('a monitor listed twice is shown once',
    order('2,1,2', array(1, 2)) === array(2, 1), json_encode(order('2,1,2', array(1, 2))));
  check('a saved order that matches nothing keeps the order given',
    order('8,9', array(1, 2, 3)) === array(1, 2, 3), json_encode(order('8,9', array(1, 2, 3))));
  check('an empty saved order keeps the order given',
    order('', array(1, 2, 3)) === array(1, 2, 3), json_encode(order('', array(1, 2, 3))));

  echo "\n$passed passed, $failed failed\n";
  exit($failed ? 1 : 0);
}
