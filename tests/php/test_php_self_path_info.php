<?php
// Nothing after '.php' in PHP_SELF may reach the page. refs GHSA-4w4g-m64j-x985
//
// PHP_SELF carries whatever follows index.php in the path. It was cut at '.php' with a
// pattern whose '.' stops at a newline, so /index.php/%0A'... kept the text after the
// newline, and skin.js.php printed it inside a script.
//
// Run as: php tests/php/test_php_self_path_info.php

namespace ZM;

$failures = 0;
function check($name, $ok, $detail = '') {
  global $failures;
  if ($ok) {
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name".($detail === '' ? '' : " ($detail)")."\n";
  }
}

$stubdir = sys_get_temp_dir().'/zm_php_self_stubs_'.getmypid();
@mkdir($stubdir, 0700, true);
file_put_contents($stubdir.'/database.php', "<?php\n");
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

define('ZM_PATH_ZMS', '/cgi-bin/nph-zms');
define('ZM_PATH_API', '/zm/api');
define('ZM_BASE_URL', '');

function Warning($s) {}
function Error($s) {}
function Debug($s) {}

require_once 'Server.php';

$skin = file_get_contents(__DIR__.'/../../web/skins/classic/js/skin.js.php');
if (!preg_match('/^(?:const|var) thisUrl = (.*);$/m', $skin, $m)) {
  echo "FAIL - could not find thisUrl in skin.js.php\n";
  exit(1);
}
$template = $m[1];

function this_url($template) {
  ob_start();
  eval('?>'.$template);
  return ob_get_clean();
}

$paths = array(
  'plain' => '',
  'path info' => "/x';alert(1);'",
  'path info after a newline' => "/\n';alert(1);//",
  'path info after a carriage return' => "/\r\n';alert(1);//",
  'path info after several newlines' => "/\n\n</script><script>alert(1)</script>",
);
foreach ($paths as $name => $path_info) {
  $_SERVER = array('PHP_SELF' => '/zm/index.php'.$path_info);
  $s = new Server();
  check("PathToIndex with $name", $s->PathToIndex() === '/zm/index.php', var_export($s->PathToIndex(), true));
  $js = this_url($template);
  check("thisUrl with $name", json_decode($js) === '/zm/index.php', $js);
}

// The directory is not under a visitor's control, but it must not end the script either.
$_SERVER = array('PHP_SELF' => "/it's</script>/index.php");
$js = this_url($template);
check('thisUrl is quoted for a script',
  json_decode($js) === "/it's</script>/index.php" and strpos($js, '<') === false, $js);

array_map('unlink', glob($stubdir.'/*'));
@rmdir($stubdir);

exit($failures ? 1 : 0);
