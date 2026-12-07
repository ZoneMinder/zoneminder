<?php
// The console thumbnail and the Viewing-tab thumbnail both ask zms for a still
// whose scale is intval(100 * thumb_width / monitor_width). For a high
// resolution monitor intval truncates: 100*48/5120 is 0.94 -> 0, and zms turns
// a scale of 0 into 100 (a full-resolution image); 100*48/2688 is 1.79 -> 1
// (27px stretched to 48, blurry). Round the percentage and keep it at least 1
// so the still is the size the thumbnail asks for. refs #3443
//
// Run as: php tests/php/test_thumbnail_stream_scale.php [repo root]

$root = $argv[1] ?? dirname(__DIR__, 2);
define('ZM_WEB_LIST_THUMB_WIDTH', 48);

class StubMonitor {
  private $width;
  public function __construct($width) { $this->width = $width; }
  public function ViewWidth() { return $this->width; }
}

$failures = 0;

function extract_scale($file, $pattern, $label) {
  $src = file_get_contents($file);
  if (!preg_match($pattern, $src, $m)) {
    echo "FAIL - could not find the $label scale expression in $file\n";
    exit(1);
  }
  return $m[1];
}

$expressions = array(
  'console thumbnail' => extract_scale(
    $root.'/web/ajax/console.php',
    '/^\s*\'scale\'\s*=>\s*(.+?),\s*$/m',
    'console thumbnail'
  ),
  'monitor view thumbnail' => extract_scale(
    $root.'/web/skins/classic/views/monitor.php',
    '/^\s*\$options\[\'scale\'\]\s*=\s*(.+?);\s*$/m',
    'monitor view thumbnail'
  ),
);

function check_scale($name, $expr, $width, $want) {
  global $failures;
  $Monitor = $monitor = new StubMonitor($width);
  $got = eval('return '.$expr.';');
  if ($got === $want) {
    echo "ok - $name (width $width)\n";
  } else {
    $failures++;
    echo "FAIL - $name (width $width): got ".var_export($got, true).", want $want\n";
  }
}

foreach ($expressions as $label => $expr) {
  check_scale($label, $expr, 5120, 1);
  check_scale($label, $expr, 2688, 2);
  check_scale($label, $expr, 480, 10);
  check_scale($label, $expr, 10000, 1);
  check_scale($label, $expr, 0, 100);
}

exit($failures ? 1 : 0);
