<?php
// With ZM_OPT_CONTROL off, POST /api/controls/command must send nothing, as
// web/ajax/control.php does.
//
// Run as: php tests/php/test_api_control_command_disabled.php [root]

namespace {
  define('ZM_OPT_CONTROL', 0);
  class AppController {
    public $request;
  }
  class App { public static function uses($a, $b) {} }
  function __($s) { return $s; }
  class BadRequestException extends Exception {}
  class MethodNotAllowedException extends Exception {}

  $root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
  require $root.'/web/api/app/Controller/ControlsController.php';

  $controller = new ControlsController();
  $controller->request = new class { function is($type) { return true; } };
  $message = null;
  try {
    // Without the check this goes on to load the monitor.
    $controller->command(1);
  } catch (Throwable $e) {
    $message = $e->getMessage();
  }
  if ($message === 'Control is disabled') {
    echo "ok - a command is refused with control off\n";
    exit(0);
  }
  echo 'FAIL - a command is refused with control off (got '.var_export($message, true).")\n";
  exit(1);
}
