<?php
// Exercise exportEvents() up to archiving, with real sources and staged links.
// Run: php tests/php/test_export_staging_symlinks.php

namespace ZM {
  function Debug($message) {}
  function Warning($message) {}
  function Error($message) { $GLOBALS['errors'][] = $message; }
  function Fatal($message) { throw new \RuntimeException($message); }

  class Event {
    private int $pathCalls = 0;
    public function __construct(private $id) {}
    public function Id() { return $this->id; }
    public function canView() { return true; }
    public function Relative_Path() { return 'event'; }
    public function Path() {
      if (++$this->pathCalls === 2 && $GLOBALS['beforeStaging']) {
        ($GLOBALS['beforeStaging'])();
      }
      return $GLOBALS['eventPath'];
    }
  }
}

namespace {
  function canView($name) { return true; }
  function removeFixture($path) {
    if (is_dir($path) && !is_link($path)) {
      foreach (array_diff(scandir($path), ['.', '..']) as $file) removeFixture("$path/$file");
      rmdir($path);
    } else {
      unlink($path);
    }
  }
  function deletePath($path) {
    ($GLOBALS['inspectStaging'])($path);
    removeFixture($path);
  }
  function check($label, $condition) {
    $GLOBALS['tests']++;
    if (!$condition) $GLOBALS['failures']++;
    echo ($condition ? '  ok  - ' : '  NOT OK - ').$label.PHP_EOL;
  }
  function runExport($structure, $phase = null, $inspect = null) {
    $GLOBALS['beforeStaging'] = $phase;
    $GLOBALS['inspectStaging'] = $inspect ?? function() {};
    $GLOBALS['errors'] = [];
    file_put_contents($GLOBALS['root'].'/commands', '');
    return exportEvents([5], '', false, false, false, false, true, 'zip', false, $structure);
  }

  $root = sys_get_temp_dir().'/zm_export_staging_'.bin2hex(random_bytes(8));
  mkdir($root, 0700);
  $cwd = getcwd();
  $originalPath = getenv('PATH');
  $tests = $failures = 0;
  try {
    mkdir("$root/bin", 0700);
    mkdir("$root/event", 0700);
    mkdir("$root/exports", 0700);
    file_put_contents("$root/bin/cp", <<<'SH'
#!/bin/sh
printf '%s\n' "$3" >> "$ZM_TEST_ROOT/commands"
LC_ALL=C PATH="$ZM_TEST_ORIGINAL_PATH" exec cp "$@"
SH
    );
    file_put_contents("$root/bin/zip", "#!/bin/sh\nexit 0\n");
    chmod("$root/bin/cp", 0700);
    chmod("$root/bin/zip", 0700);
    putenv("PATH=$root/bin:".$originalPath);
    putenv("ZM_TEST_ROOT=$root");
    putenv("ZM_TEST_ORIGINAL_PATH=$originalPath");
    define('ZM_DIR_EXPORTS', "$root/exports");
    define('ZM_PATH_WEB', "$root/web");
    define('ZM_SKIN_PATH', 'skins/classic');
    require_once __DIR__.'/../../web/skins/classic/includes/export_functions.php';

    $eventPath = "$root/event";
    $stage = ZM_DIR_EXPORTS.'/u0_zmExport';
    $file = "frame 'one'.jpg";
    file_put_contents("$eventPath/$file", 'frame bytes');
    symlink($file, "$eventPath/relative.jpg");
    foreach (['nested' => false, 'flat' => 'flat'] as $layout => $structure) {
      $prefix = $structure ? '5_' : '5/';
      $result = runExport($structure, null, function($path) use ($prefix, $file, $eventPath, $layout) {
        check("$layout export stages the original link targets and bytes",
          @readlink("$path/$prefix$file") === "$eventPath/$file" &&
          @readlink("$path/{$prefix}relative.jpg") === "$eventPath/relative.jpg" &&
          file_get_contents("$path/{$prefix}relative.jpg") === 'frame bytes');
      });
      check("$layout export succeeds", is_string($result) && !$errors);
      $commands = file("$root/commands", FILE_IGNORE_NEW_LINES);
      check("$layout export launches no per-file cp commands (observed ".count($commands).')', !$commands);
    }

    $result = runExport('flat', function() use ($stage, $file, $root) {
      symlink("$root/missing", "$stage/5_$file");
    });
    check('an existing dangling destination is handled by cp and aborts the export',
      in_array("$eventPath/$file", file("$root/commands", FILE_IGNORE_NEW_LINES), true) &&
      $result === false && str_contains($errors[0] ?? '', 'File exists') &&
      !is_dir($stage) && !is_link("$root/missing"));

    $result = runExport(false, function() use ($eventPath) { unlink("$eventPath/relative.jpg"); });
    check('a missing source is handled by cp and aborts the export',
      in_array("$eventPath/relative.jpg", file("$root/commands", FILE_IGNORE_NEW_LINES), true) &&
      $result === false && str_contains($errors[0] ?? '', 'No such file') && !is_dir($stage));
  } finally {
    chdir($cwd);
    putenv("PATH=$originalPath");
    removeFixture($root);
  }
  echo "\n$tests checks, $failures failed\n";
  exit($failures ? 1 : 0);
}
