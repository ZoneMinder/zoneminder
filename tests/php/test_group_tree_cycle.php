<?php
/*
 * Group tree walks have to stop at a group they have already seen. A database
 * upgraded from before validParent() can hold a ParentId loop, and depth() and
 * MonitorIds() used to follow it until PHP ran out of stack or memory. A lookup
 * guard turns the runaway recursion into a test failure instead of a hang.
 *
 * Run: php tests/php/test_group_tree_cycle.php
 */
namespace ZM {
  class LoopGuard extends \RuntimeException {}

  class ZM_Object {
    public function __construct($p = null) {
      if (is_array($p)) foreach ($p as $k => $v) $this->{$k} = $v;
    }
    public function Id() { return $this->{'Id'} ?? null; }
    public function Name() { return $this->{'Name'} ?? null; }
    public function ParentId() { return $this->{'ParentId'} ?? null; }
    public static function _find($class, $params = null, $options = null) {
      $GLOBALS['find_calls']++;
      if ($GLOBALS['find_calls'] > $GLOBALS['find_limit']) throw new LoopGuard('the group walk did not stop at a loop');
      global $T_groups, $T_monitors;
      $rows = ($class === Group::class) ? $T_groups : $T_monitors;
      $out = array();
      foreach ($rows as $row) {
        $ok = true;
        foreach ((array)$params as $f => $v) {
          if (is_array($v)) { if (!in_array($row[$f], $v)) $ok = false; }
          else if ($v === null) { if ($row[$f] !== null) $ok = false; }
          else if ($row[$f] != $v) $ok = false;
        }
        if ($ok) $out[] = new $class($row);
      }
      return $out;
    }
    public static function _find_one($class, $params = array(), $options = array()) {
      $r = self::_find($class, $params, $options);
      return $r ? $r[0] : null;
    }
  }
  class Monitor extends ZM_Object {
    public static function find($p = array(), $o = array()) { return ZM_Object::_find(self::class, $p, $o); }
    public function canView($u = null) { return true; }
  }
  class Group_Permission extends ZM_Object {}
}
namespace {
  $T_groups = array(
    array('Id'=>1, 'Name'=>'Loop A', 'ParentId'=>2),
    array('Id'=>2, 'Name'=>'Loop B', 'ParentId'=>1),
    array('Id'=>4, 'Name'=>'Root', 'ParentId'=>null),
    array('Id'=>5, 'Name'=>'Child', 'ParentId'=>4),
    array('Id'=>6, 'Name'=>'Grandchild', 'ParentId'=>5),
  );
  $T_monitors = array(
    array('Id'=>10, 'Name'=>'A10', 'Deleted'=>0),
    array('Id'=>11, 'Name'=>'A11', 'Deleted'=>0),
    array('Id'=>40, 'Name'=>'A40', 'Deleted'=>0),
    array('Id'=>50, 'Name'=>'A50', 'Deleted'=>0),
    array('Id'=>60, 'Name'=>'A60', 'Deleted'=>0),
  );
  $T_gm = array(1=>array(10), 2=>array(11), 4=>array(40), 5=>array(50), 6=>array(60));

  function dbFetchAll($sql, $col = null, $params = array()) {
    global $T_groups, $T_gm;
    if (strpos($sql, 'Groups_Monitors') !== false) {
      $ids = array();
      foreach ($params as $id) {
        if (isset($T_gm[$id])) $ids = array_merge($ids, $T_gm[$id]);
      }
      return $ids;
    }
    if (strpos($sql, '`ParentId` IN') !== false) {
      $ids = array();
      foreach ($T_groups as $row) {
        if (in_array($row['ParentId'], $params)) $ids[] = $row['Id'];
      }
      return $ids;
    }
    $ids = array();
    foreach ($params as $id) {
      foreach ($T_groups as $row) {
        if ($row['Id'] == $id) $ids[] = $row['Id'];
      }
    }
    return $ids;
  }
  function dbQuery() {}
  function Warning() {}
  function Error() {}

  $tests = 0; $failures = 0;
  function check($label, $cond) {
    global $tests, $failures;
    $tests++;
    if ($cond) echo "  ok  - $label\n"; else { $failures++; echo "  NOT OK - $label\n"; }
  }
  function guarded($fn) {
    $GLOBALS['find_calls'] = 0;
    try {
      return array($fn(), null);
    } catch (\Throwable $e) {
      return array(null, $e->getMessage());
    }
  }

  $src = file_get_contents(dirname(__DIR__, 2).'/web/includes/Group.php');
  eval('?>'.$src);

  $find_limit = 500;

  list($ids, $error) = guarded(function() { return ZM\Group::get_group_ids(4); });
  check('a group of the subtree keeps every descendant', $error === null and $ids === array(4, 5, 6));

  list($ids, $error) = guarded(function() { return ZM\Group::get_group_ids(1); });
  check('a loop in the group tree is not followed forever', $error === null and $ids === array(1, 2));

  list($depth, $error) = guarded(function() { return (new ZM\Group(array('Id'=>6, 'ParentId'=>5)))->depth(); });
  check('depth counts every ancestor', $error === null and $depth === 2);

  list($depth, $error) = guarded(function() { return (new ZM\Group(array('Id'=>1, 'ParentId'=>2)))->depth(); });
  check('depth stops at a loop', $error === null and is_int($depth) and $depth >= 0 and $depth < 10);

  list($monitors, $error) = guarded(function() { return (new ZM\Group(array('Id'=>4, 'ParentId'=>null)))->MonitorIds(); });
  if (is_array($monitors)) sort($monitors);
  check('MonitorIds includes every descendant', $error === null and $monitors === array(40, 50, 60));

  list($monitors, $error) = guarded(function() { return (new ZM\Group(array('Id'=>1, 'ParentId'=>2)))->MonitorIds(); });
  if (is_array($monitors)) sort($monitors);
  check('MonitorIds stops at a loop', $error === null and $monitors === array(10, 11));

  list($monitors, $error) = guarded(function() {
    return array_map(function($m) { return $m->Id(); }, (new ZM\Group(array('Id'=>4, 'ParentId'=>null)))->Monitors());
  });
  if (is_array($monitors)) sort($monitors);
  check('Monitors includes every descendant', $error === null and $monitors === array(40, 50, 60));

  list($count, $error) = guarded(function() { return count((new ZM\Group(array('Id'=>1, 'ParentId'=>2)))->Monitors()); });
  check('Monitors stops at a loop', $error === null and $count === 2);

  $user = null;
  list($view, $error) = guarded(function() { return (new ZM\Group(array('Id'=>1, 'ParentId'=>2)))->canView(); });
  check('canView returns for a group in a loop', $error === null and $view === true);

  list($options, $error) = guarded(function() { return ZM\Group::get_dropdown_options(); });
  check('the group dropdown is built with a looped pair present', $error === null and is_array($options));

  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
