<?php
// The group modal's get_children() followed a ParentId loop until PHP ran out of stack. A database
// upgraded from before validParent() can hold one, so the modal for such a group never opened.
//   php tests/php/test_group_modal_tree_cycle.php

class G {
  public $id;
  public function __construct($id) { $this->id = $id; }
  public function Id() { return $this->id; }
}

$source = file_get_contents(__DIR__.'/../../web/ajax/modals/group.php');
preg_match('/function get_Id\(.*?\n}\n/s', $source, $a);
preg_match('/function get_children\(.*?\n}\n/s', $source, $b);
eval($a[0].$b[0]);

$passes = 0;
$failures = 0;
function check($ok, $what) {
  global $passes, $failures;
  if ($ok) { $passes++; echo "ok - $what\n"; } else { $failures++; echo "not ok - $what\n"; }
}

// Groups 1 and 2 are each other's parent; group 3 is a child of 2.
$g1 = new G(1); $g2 = new G(2); $g3 = new G(3);
$children = array(2 => array($g1, $g3), 1 => array($g2));
$kids = get_children($g1);
sort($kids);
check(array_values(array_unique($kids)) === array(1, 2, 3), 'a looped tree ends and lists each group');

// A plain tree is unchanged.
$children = array(1 => array($g2), 2 => array($g3));
$kids = get_children($g1);
sort($kids);
check($kids === array(2, 3), 'a plain tree lists its descendants');
$children = array();
check(get_children($g1) === array(), 'a group with no children has none');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
