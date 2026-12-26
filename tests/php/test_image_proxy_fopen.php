<?php
// Regression test for the image proxy in web/views/image.php (view=image&proxy=).
//
// When a camera answers with a Digest challenge, the proxy opens the URL a second
// time with an Authorization header. That second fopen() was not checked: a
// camera that refused the second connection (out of sessions, rebooting) made
// stream_get_meta_data(false) throw a TypeError, and the request ended in a PHP
// fatal error and a 500 instead of the "Authentication Failed" image.
//
// image.php can't be included without the rest of the web bootstrap and a camera
// to talk to, so this checks the proxy block of the source: every stream it opens
// is tested before it is used.
//
// Run as: php tests/php/test_image_proxy_fopen.php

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

$source = file_get_contents(__DIR__.'/../../web/views/image.php');
if (!preg_match('/^if \(!empty\(\$_REQUEST\[\'proxy\'\]\)\) \{\n.*?^}\n/ms', $source, $m)) {
  echo "FAIL - could not find the proxy block in image.php\n";
  exit(1);
}
$lines = explode("\n", $m[0]);

// Code lines only: comments and blank lines dropped, trimmed.
$code = array();
foreach ($lines as $line) {
  $t = trim($line);
  if ($t === '' or preg_match('#^(//|\#|/?\*)#', $t)) continue;
  $code[] = $t;
}

$opens = 0;
$unchecked = array();
foreach ($code as $i => $line) {
  if (!preg_match('/^\$fp = @?fopen\(/', $line)) continue;
  $opens++;
  $next = isset($code[$i + 1]) ? $code[$i + 1] : '';
  if (!preg_match('/^if \((!\$fp|\$fp)\)/', $next)) $unchecked[] = $line.'  ->  '.$next;
}
check('the proxy opens the camera url twice (first try, Digest retry)', $opens, 2);
check('each fopen() result is tested on the next line', $unchecked, array());

// After the Digest retry, $fp can be false when the loop ends: the read loop and
// fclose() must not assume a stream.
$read_loop = array_values(array_filter($code, function($l) { return strpos($l, 'while (') === 0 and strpos($l, 'Content-Length') !== false; }));
check('the read loop tests $fp', count($read_loop) == 1 and (bool)preg_match('/^while \(\$fp (and|&&) /', $read_loop[0]), true);
$closes = array_values(array_filter($code, function($l) { return strpos($l, 'fclose($fp)') !== false; }));
check('fclose($fp) is guarded', count($closes) == 1 and strpos($closes[0], 'if ($fp) fclose($fp);') === 0, true);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
