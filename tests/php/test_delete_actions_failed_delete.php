<?php
// The zone preset, snapshot and montage layout delete actions ignored the
// result of delete(). When the DELETE failed they still wrote an audit entry
// and answered as if the row were gone: the zone editor dropped the preset
// from its list, the snapshot page went back to the list with no message and
// the montage page forgot the layout. Each now reports the failure instead.
//
// Includes the real action files with the model classes and web helpers
// stubbed. The actions pull their classes in with relative require_once
// calls, so the script chdirs into a directory of empty stub files first.
//
//   php tests/php/test_delete_actions_failed_delete.php [repo root]

namespace ZM {
  class Rec {
    public static $deleteResult = true;
    public static $deleted = array();
    public static $audits = array();
  }
  function Warning($s) {}
  function Error($s) {}
  function Debug($s) {}
  function AuditAction($what, $type, $id, $note) { Rec::$audits[] = "$what $type"; }

  class ZonePreset {
    public static function find_one($terms) { return new ZonePreset(); }
    public function isBuiltIn() { return false; }
    public function Name() { return 'Mine'; }
    public function delete() { Rec::$deleted[] = 'preset'; return Rec::$deleteResult; }
  }
  class Snapshot {
    public function __construct($id = null) {}
    public function Id() { return 5; }
    public function CreatedBy() { return 1; }
    public function delete() { Rec::$deleted[] = 'snapshot'; return Rec::$deleteResult; }
  }
  class MontageLayout {
    public function __construct($id = null) {}
    public function Id() { return 3; }
    public function Name() { return 'My layout'; }
    public function UserId() { return 1; }
    public function delete() { Rec::$deleted[] = 'layout'; return Rec::$deleteResult; }
  }
}

namespace {
  // Made absolute here because the includes below run after chdir() into the stub directory.
  $root = realpath(isset($argv[1]) ? $argv[1] : __DIR__.'/../..');

  $dir = sys_get_temp_dir().'/zm_test_delete_actions_'.getmypid();
  @mkdir($dir.'/includes', 0755, true);
  foreach (array('Zone', 'ZonePreset', 'Snapshot', 'Monitor', 'MontageLayout') as $f) {
    file_put_contents("$dir/includes/$f.php", "<?php\n");
  }
  chdir($dir);
  set_include_path(get_include_path().PATH_SEPARATOR.$dir);

  class AjaxDone extends Exception {
    public $result;
    public function __construct($result) { parent::__construct(); $this->result = $result; }
  }
  function ajaxError($message) { throw new AjaxDone(array('result' => 'Error', 'message' => $message)); }
  function ajaxResponse($data) { throw new AjaxDone(array('result' => 'Ok') + $data); }
  function canEdit($area, $id = null) { return true; }
  function validInt($v) { return (int)$v; }
  function validCardinal($v) { return preg_replace('/\D/', '', $v); }
  function validHtmlStr($s) { return htmlspecialchars($s, ENT_QUOTES); }
  function translate($s) { return $s; }
  function zm_session_start() { return true; }
  function zm_setcookie($name, $value, $options = array()) { return true; }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) echo "ok - $name\n";
    else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
  }

  // Runs one action file; returns [ajax result, redirect, error message, audits].
  function run_action($file, $action, $request, $deleteResult) {
    global $root, $error_message, $redirect;
    ZM\Rec::$deleteResult = $deleteResult;
    ZM\Rec::$deleted = ZM\Rec::$audits = array();
    $_REQUEST = $request;
    $_SESSION = array('zmMontageLayout' => '3');
    $_COOKIE = array('zmMontageLayout' => '3');
    $error_message = '';
    $redirect = null;
    $result = null;
    $user = null;
    try {
      include $root.'/web/includes/actions/'.$file;
    } catch (AjaxDone $e) {
      $result = $e->result['result'];
    }
    return array($result, $redirect, $error_message !== '', ZM\Rec::$audits);
  }

  echo "zone preset delete\n";
  $zone = array('mid' => '1', 'presetId' => '4');
  check('a failed delete answers with an error and no audit entry',
    run_action('zone.php', 'delete_preset', $zone, false), array('Error', null, false, array()));
  check('a delete that works answers ok and is audited',
    run_action('zone.php', 'delete_preset', $zone, true), array('Ok', null, false, array('delete zone_preset')));

  echo "snapshot delete\n";
  $snapshot = array('id' => '5');
  check('a failed delete stays on the page with a message and no audit entry',
    run_action('snapshot.php', 'delete', $snapshot, false), array(null, null, true, array()));
  check('a delete that works goes back to the list and is audited',
    run_action('snapshot.php', 'delete', $snapshot, true), array(null, '?view=snapshots', false, array('delete snapshot')));

  echo "montage layout delete\n";
  $layout = array('object' => 'MontageLayout', 'zmMontageLayout' => '3');
  check('a failed delete shows a message and keeps the selected layout',
    array_slice(run_action('montage.php', 'Delete', $layout, false), 0, 3), array(null, null, true));
  check('the selected layout is kept after a failed delete', $_SESSION['zmMontageLayout'], '3');
  check('a delete that works goes back to montage and clears the selection',
    array_slice(run_action('montage.php', 'Delete', $layout, true), 0, 3), array(null, '?view=montage', false));
  check('the selection is cleared after a delete that works', $_SESSION['zmMontageLayout'], '');

  foreach (glob("$dir/includes/*.php") as $f) unlink($f);
  @rmdir("$dir/includes");
  chdir(sys_get_temp_dir());
  @rmdir($dir);
  exit($failures ? 1 : 0);
}
