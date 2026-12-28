<?php
// Checks that the Debian style packages keep ZoneMinder's temporary files in
// the directory they build ZoneMinder with, and clean that same directory.
//
// The path is written separately in rules, in the tmpfiles.d file and in the
// init script. When rules moved to /var/cache/zoneminder/temp the others kept
// naming /tmp/zm and /var/tmp/zm, so nothing cleaned up abandoned exports.
// See https://github.com/ZoneMinder/zoneminder/issues/2915
//
// Run: php tests/php/test_deb_temp_dir.php   (from the repo root)

$root = realpath(__DIR__.'/../..');

$passed = 0;
$failed = 0;
function check($label, $got, $want) {
  global $passed, $failed;
  if ($got === $want) {
    $passed++;
    echo "  ok $label\n";
  } else {
    $failed++;
    echo "  FAIL $label\n";
    echo "       got:  ".var_export($got, true)."\n";
    echo "       want: ".var_export($want, true)."\n";
  }
}

$system_temp = '#^(/var)?/tmp(/|$)#';

foreach (array('ubuntu2004', 'beowulf') as $distro) {
  echo "$distro\n";
  $dir = $root.'/distros/'.$distro;

  $rules = file_get_contents($dir.'/rules');
  check('rules sets ZM_TMPDIR', preg_match('/-DZM_TMPDIR="?([^"\s\\\\]+)/', $rules, $m), 1);
  $temp = isset($m[1]) ? $m[1] : '';
  check('and it is not in the system temp directory', preg_match($system_temp, $temp), 0);

  $aged = array();
  $created_in_system_temp = array();
  foreach (file($dir.'/zoneminder.tmpfile', FILE_IGNORE_NEW_LINES) as $line) {
    $line = trim($line);
    if ($line === '' or $line[0] === '#') continue;
    $fields = preg_split('/\s+/', $line);
    if (isset($fields[5]) and $fields[5] !== '-') $aged[] = $fields[1];
    // e cleans a directory that is already there and never creates it.
    if ($fields[0] !== 'e' and preg_match($system_temp, $fields[1])) $created_in_system_temp[] = $fields[1];
  }
  check('systemd-tmpfiles cleans ZM_TMPDIR', in_array($temp, $aged, true), true);
  check('and creates nothing in the system temp directory', $created_in_system_temp, array());

  $init = file_get_contents($dir.'/zoneminder.init');
  check('neither does the init script', preg_match('#["\'=\s](/var)?/tmp/#', $init), 0);
}

echo "web code\n";
// ZM_DIR_TEMP is ZM_TMPDIR. sys_get_temp_dir() is shared with every other user.
$users = array();
foreach (array('ajax', 'includes', 'skins', 'views') as $sub) {
  $files = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($root.'/web/'.$sub, FilesystemIterator::SKIP_DOTS));
  foreach ($files as $file) {
    if ($file->getExtension() !== 'php') continue;
    foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
      if (is_array($token) and $token[0] === T_STRING and $token[1] === 'sys_get_temp_dir') {
        $users[] = substr($file->getPathname(), strlen($root) + 1).':'.$token[2];
      }
    }
  }
}
check('does not use the system temp directory', $users, array());

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
