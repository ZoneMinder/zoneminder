<?php
// Security regression test: the snapshot delete action checked Events edit, while the
// rest of the snapshot UI (the list delete, the snapshot view delete) requires Snapshots
// edit. A user who could edit events but not snapshots could POST the delete action
// directly and remove a snapshot and its Snapshots_Events rows.
//
// Includes the real action file with the web helpers stubbed and records whether the
// snapshot was deleted.
//
// Run as: php tests/php/test_snapshot_delete_requires_snapshots_edit.php [web root]

namespace ZM {
  function Warning($s) { $GLOBALS['log'][] = "warning: $s"; }
  function Error($s) { $GLOBALS['log'][] = "error: $s"; }
  function Debug($s) {}
  function AuditAction($a, $b, $c, $d) { $GLOBALS['audit'][] = "$a $b $c"; }
  class Snapshot {
    private $id;
    public function __construct($id = null) { $this->id = (int)$id; }
    public function Id() { return $this->id; }
    public function delete() { $GLOBALS['deleted'][] = $this->id; return true; }
    public function CreatedBy() { return $GLOBALS['creator']; }
    public function changes($posted) { return $posted; }
    public function save($changes) { $GLOBALS['saved'][] = array_keys($changes); return true; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : __DIR__.'/../../web';

  $stubdir = sys_get_temp_dir().'/zm_snapshot_delete_stubs_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  foreach (array('Snapshot', 'Monitor') as $f) file_put_contents($stubdir.'/includes/'.$f.'.php', "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  class StubUser { public function Id() { return 2; } }
  $user = new StubUser();

  function canView($area) { return in_array($GLOBALS['perms'][$area] ?? 'None', array('View', 'Edit')); }
  function canEdit($area, $mid = false) { return ($GLOBALS['perms'][$area] ?? 'None') === 'Edit'; }
  function validCardinal($v) { return preg_replace('/\D/', '', $v); }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }

  $failures = 0;
  $passes = 0;
  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  function delete_snapshot($perms, $id = '5') {
    global $root;
    $GLOBALS['perms'] = $perms;
    $GLOBALS['deleted'] = array();
    $GLOBALS['audit'] = array();
    $GLOBALS['log'] = array();
    $_REQUEST = array('view' => 'snapshot', 'action' => 'delete', 'id' => $id);
    $action = 'delete';
    $redirect = null;
    include $root.'/includes/actions/snapshot.php';
    return array($GLOBALS['deleted'], $redirect);
  }

  // Events edit must not be enough to delete a snapshot.
  check('Events edit only: snapshot is not deleted',
    delete_snapshot(array('Events' => 'Edit')), array(array(), null));
  check('Snapshots view only: snapshot is not deleted',
    delete_snapshot(array('Snapshots' => 'View', 'Events' => 'Edit')), array(array(), null));
  check('Snapshots edit: snapshot is deleted and the list is shown',
    delete_snapshot(array('Snapshots' => 'Edit')), array(array(5), '?view=snapshots'));
  check('the delete is audited', $GLOBALS['audit'], array('delete snapshot 5'));
  check('Snapshots edit plus Events edit: snapshot is deleted',
    delete_snapshot(array('Snapshots' => 'Edit', 'Events' => 'Edit')), array(array(5), '?view=snapshots'));

  // The save branch had the same wrong permission
  function save_snapshot($perms, $creator, $posted) {
    global $root, $user;
    $GLOBALS['perms'] = $perms;
    $GLOBALS['creator'] = $creator;
    $GLOBALS['saved'] = array();
    $GLOBALS['audit'] = array();
    $GLOBALS['log'] = array();
    $_REQUEST = array('view' => 'snapshot', 'action' => 'save', 'id' => '5', 'snapshot' => $posted);
    $action = 'save';
    $redirect = null;
    include $root.'/includes/actions/snapshot.php';
    return $GLOBALS['saved'];
  }
  check('save: Events edit only is refused',
    save_snapshot(array('Events' => 'Edit'), 9, array('Name' => 'x')), array());
  check('save: Snapshots edit may change a snapshot it did not create',
    save_snapshot(array('Snapshots' => 'Edit'), 9, array('Name' => 'x')), array(array('Name')));
  check('save: a viewer may change their own snapshot',
    save_snapshot(array('Snapshots' => 'View'), 2, array('Description' => 'y')), array(array('Description')));
  check('save: a viewer may not change another user\'s snapshot',
    save_snapshot(array('Snapshots' => 'View'), 9, array('Name' => 'x')), array());
  check('save: the owner and the Id in the form are ignored',
    save_snapshot(array('Snapshots' => 'Edit'), 9, array('Name' => 'x', 'CreatedBy' => 2, 'Id' => 7)), array(array('Name')));

  @unlink($stubdir.'/includes/Snapshot.php');
  @unlink($stubdir.'/includes/Monitor.php');
  @rmdir($stubdir.'/includes');
  @rmdir($stubdir);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
