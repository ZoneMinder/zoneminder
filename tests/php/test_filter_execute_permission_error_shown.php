<?php
// Pressing Execute as a user who may view Events but not edit the filter adds
// "You do not have permission to execute this filter." to $error_message and
// then follows the normal redirect back to the filter page. index.php sends the
// Location header first, so the message is thrown away and the page reloads as
// though the filter had run. The action must stop before the success redirect
// so the filter view can show the message.
//
// Run as: php tests/php/test_filter_execute_permission_error_shown.php [filter.php]

namespace ZM {
  class Filter {
    public static $execute_calls = 0;

    private $id;

    public function __construct($id = null) { $this->id = $id ? (int)$id : null; }
    public function Id($v = null) {
      if (func_num_args()) $this->id = $v;
      return $this->id;
    }
    public function Name($v = null) { return 'MyFilter'; }
    public function Background() { return 0; }
    public function AutoExecute() { return 0; }
    public function AutoExecuteCmd() { return ''; }
    public function canEdit() { return false; }
    public function canDelete() { return false; }
    public function changes($new) { return array(); }
    public function set($c) {}
    public function save($c) { return true; }
    public function control($c, $s = null) {}
    public function execute() {
      self::$execute_calls++;
      return 0;
    }
    public function delete() {}
    public function get_last_error() { return ''; }
  }
  function Debug($s) {}
  function Warning($s) {}
  function Error($s) {}
  function Info($s) {}
  function AuditAction() {}
}

namespace {
  $failures = 0;
  $passes = 0;

  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "  ok $name\n";
    } else {
      $failures++;
      echo "  FAIL $name\n";
      echo '    got:  '.var_export($got, true)."\n";
      echo '    want: '.var_export($want, true)."\n";
    }
  }

  foreach (array('FFMPEG', 'UPLOAD', 'EMAIL', 'MESSAGE') as $opt) define("ZM_OPT_$opt", 1);
  function canView($a) { return true; }
  function validCardinal($i) { return preg_replace('/\D/', '', (string)$i); }
  function validInt($i) { return preg_replace('/[^\-\d]/', '', (string)$i); }
  function validStr($i) { return is_null($i) ? '' : strip_tags($i); }

  $actionFile = isset($argv[1]) ? $argv[1] : __DIR__.'/../../web/includes/actions/filter.php';

  // The action requires includes/Filter.php; the stub class above stands in.
  $stubdir = __DIR__.'/.filter_execute_permission_stub_'.getmypid();
  @mkdir($stubdir.'/includes', 0700, true);
  file_put_contents($stubdir.'/includes/Filter.php', "<?php\n");
  set_include_path($stubdir.PATH_SEPARATOR.get_include_path());

  $action = 'execute';
  $error_message = '';
  $info_message = '';
  $redirect = null;
  $view = 'filter';
  $_REQUEST = array('object' => 'filter', 'Id' => '5', 'filter' => array(
    'Name' => 'MyFilter',
    'Query' => array('sort_field' => 'Id', 'sort_asc' => '1', 'limit' => '', 'skip_locked' => 0, 'terms' => array()),
    'AutoCopy' => 0, 'AutoCopyTo' => 0, 'AutoMove' => 0, 'AutoMoveTo' => 0,
    'AutoArchive' => 0, 'AutoUnarchive' => 0, 'AutoVideo' => 0, 'AutoUpload' => 0,
    'AutoEmail' => 0, 'AutoMessage' => 0, 'AutoExecute' => 0, 'AutoDelete' => 0,
    'UpdateDiskSpace' => 0, 'Background' => 0, 'Concurrent' => 0, 'LockRows' => 0,
  ));

  include $actionFile;

  echo "execute without edit permission is refused with a visible message\n";
  check('the message explains the refusal', $error_message,
    'You do not have permission to execute this filter.<br/>');
  check('the filter is not executed', ZM\Filter::$execute_calls, 0);
  check('no redirect throws the message away', $redirect, null);
  check('the filter page is rendered so the message can be shown', $view, 'filter');

  @unlink($stubdir.'/includes/Filter.php');
  @rmdir($stubdir.'/includes');
  @rmdir($stubdir);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
