<?php
// The console bulk edit can change a monitor's Storage area. A storage change
// is a move, and the single monitor save creates the monitor's Id directory
// and name symlink in the storage area it saves to. The bulk save only wrote
// the new StorageId, so the new area had the numeric directory (once zmc
// recorded there) but no name link, and the monitor was not reachable under
// its name in the area it moved to. Runs the real actions/monitors.php against
// stubbed Monitor and Storage classes and real directories.
//
// php tests/php/test_monitors_bulk_storage_link.php [action-file]

namespace ZM {
  function Warning($s) {}
  function Error($s) {}
  function AuditAction($a, $o, $id, $m) {}

  class Rec {
    public static $paths = array();
    public static $current = array();
    public static $saved = array();
  }

  class Storage {
    private $id;
    public function __construct($id = null) { $this->id = $id; }
    public function Path() { return Rec::$paths[$this->id] ?? ''; }
    public function Name() { return 'Storage'.$this->id; }
  }

  class Monitor {
    private $id;
    private $f = array();
    public function __construct($id) {
      $this->id = $id;
      $this->f = Rec::$current[$id] ?? array();
    }
    public function Id() { return $this->id; }
    public function Deleted() { return false; }
    public function Type() { return $this->f['Type']; }
    public function Capturing() { return $this->f['Capturing']; }
    public function Name() { return $this->f['Name']; }
    public function Storage() { return new Storage($this->f['StorageId']); }
    public function commandFieldChangesNotAllowed($v) { return array(); }
    public function changes($new) {
      $changes = array();
      foreach ($new as $k => $v) {
        if ((string)($this->f[$k] ?? '') !== (string)$v) $changes[$k] = $v;
      }
      return $changes;
    }
    public function save($new) {
      Rec::$saved[] = $this->id;
      foreach ($new as $k => $v) $this->f[$k] = $v;
      return true;
    }
    public function get_last_error() { return ''; }
    public function zmcControl($m) {}
    public function zmtrackControl($m) {}
  }
}

namespace {
  function canEdit($p, $id = null) { return true; }
  function ValidInt($v) { return (int)$v; }

  $action_file = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/includes/actions/monitors.php';

  $tmpd = __DIR__.'/tmp_bulk_storage_'.getmypid();
  mkdir($tmpd.'/old/1', 0755, true);
  mkdir($tmpd.'/new', 0755, true);
  symlink('1', $tmpd.'/old/Garage');
  ZM\Rec::$paths = array(1 => $tmpd.'/old', 2 => $tmpd.'/new');

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  function run($newMonitor) {
    global $action_file, $action, $error_message, $redirect;
    ZM\Rec::$current = array(1 => array(
      'Id' => 1, 'Name' => 'Garage', 'StorageId' => 1, 'Type' => 'Ffmpeg', 'Capturing' => 'Always'));
    ZM\Rec::$saved = array();
    $action = 'save';
    $error_message = '';
    $redirect = null;
    $_REQUEST = array('action' => 'save', 'mids' => array('1'), 'newMonitor' => $newMonitor);
    ob_start();
    include $action_file;
    ob_end_clean();
  }

  // A save that does not change the storage creates nothing in another area.
  run(array('StorageId' => '1'));
  check('an unchanged storage does not create a directory in another area',
    file_exists($tmpd.'/new/1'), false);
  check('an unchanged storage does not create a name link in another area',
    is_link($tmpd.'/new/Garage'), false);

  // Changing the storage area must give the monitor its name there.
  run(array('StorageId' => '2'));
  check('the monitor was saved', ZM\Rec::$saved, array(1));
  check('the new storage gets the monitor Id directory', is_dir($tmpd.'/new/1'), true);
  check('the new storage gets the monitor name link', is_link($tmpd.'/new/Garage'), true);
  check('the name link points at the monitor Id directory',
    @readlink($tmpd.'/new/Garage'), '1');
  check('the old storage keeps its link while its events remain', is_link($tmpd.'/old/Garage'), true);
  check('no error is reported', $error_message, '');

  system('rm -rf '.escapeshellarg($tmpd));
  echo $failures ? "\n$failures failed\n" : "\nall passed\n";
  exit($failures ? 1 : 0);
}
