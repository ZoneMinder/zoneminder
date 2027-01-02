<?php
// Regression test for the image proxy in web/views/image.php (view=image&proxy=).
//
// When a camera answers with a Digest challenge, the proxy opens the URL a second
// time with an Authorization header. A camera that refused that connection (out
// of sessions, rebooting) left fopen()'s false in $fp, stream_get_meta_data(false)
// threw a TypeError, and the request ended in a 500 instead of an image.
//
// The first connection was also still open during the second, so a camera that
// still counts it can refuse the retry.
//
// The URL carries the username and password percent-encoded. The Digest login hashed
// them that way, so a password such as p@ss! was refused. It also signed the whole
// proxied URL, user:password@ included, instead of the path the request line has, and
// was done again for each Digest challenge: a picture already received was dropped when
// the camera offered SHA-256 after MD5.
//
// The proxy refuses loopback addresses, so a local stand-in camera can't be used:
// the proxy block is run on its own in a namespace whose fopen() plays the camera.
//
// Run as: php tests/php/test_image_proxy_fopen.php

namespace ProxyTest\ZM {
  function Debug($message) {}
  function Warning($message) { \ProxyTest\Camera::$warnings[] = $message; }
  function urlForLog($url) { return $url; }
  function redactForLog($value) { return $value; }
}

namespace ProxyTest {
  class Camera {
    public static $answers = array();  // one per connection: false, or array(headers, body)
    public static $requests = array(); // the headers sent with each connection
    public static $headers = array();
    public static $fp = null;          // the last connection
    public static $max_open = 0;       // most connections open at the same time
    public static $text = '';          // what was written on the image sent
    public static $warnings = array();
  }

  function canEdit($area) { return true; }
  function header($header) {}
  function set_time_limit($seconds) {}
  function ini_set($name, $value) {}
  function imagecreate($width, $height) { return 'image'; }
  function imagecolorallocate($img, $r, $g, $b) { return 0; }
  function imagestring($img, $font, $x, $y, $text, $color) { Camera::$text .= $text; }
  function imagejpeg($img) {}
  function imagecreatefromstring($data) { return $data !== ''; }

  function fopen($url, $mode, $use_include_path, $context) {
    $options = \stream_context_get_options($context);
    Camera::$requests[] = \implode("\n", $options['http']['header']);
    $answer = \array_shift(Camera::$answers);
    Camera::$max_open = \max(Camera::$max_open, \is_resource(Camera::$fp) ? 2 : 1);
    if (!$answer) return false;
    Camera::$headers = $answer[0];
    $fp = \fopen('php://memory', 'w+');
    \fwrite($fp, $answer[1]);
    \rewind($fp);
    Camera::$fp = $fp;
    return $fp;
  }

  function stream_get_meta_data($fp) {
    $meta_data = \stream_get_meta_data($fp); // throws a TypeError when $fp is false
    $meta_data['wrapper_data'] = Camera::$headers;
    return $meta_data;
  }

  // Runs the proxy block against a camera that gives these answers in turn.
  function proxy($block, $answers, $url = 'http://admin:secret@192.168.1.20/snap.jpg') {
    Camera::$answers = $answers;
    Camera::$requests = Camera::$warnings = array();
    Camera::$fp = null;
    Camera::$max_open = 0;
    Camera::$text = '';
    $_REQUEST = array('proxy' => $url);
    \ob_start();
    try {
      eval('namespace ProxyTest; '.$block);
      $error = '';
    } catch (\Throwable $e) {
      $error = \get_class($e).': '.$e->getMessage();
    }
    return array('error' => $error, 'text' => Camera::$text, 'body' => \ob_get_clean(),
      'connections' => \count(Camera::$requests), 'max_open' => Camera::$max_open,
      'left_open' => \is_resource(Camera::$fp), 'warnings' => Camera::$warnings);
  }

  $failures = 0;
  $passes = 0;

  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".\var_export($got, true).', want '.\var_export($want, true).")\n";
    }
  }

  \define('ZM_ENABLE_CSRF_MAGIC', false);

  $source = \file_get_contents(__DIR__.'/../../web/views/image.php');
  if (!\preg_match('/^if \(!empty\(\$_REQUEST\[\'proxy\'\]\)\) \{\n.*?^}\n/ms', $source, $m)) {
    echo "FAIL - could not find the proxy block in image.php\n";
    exit(1);
  }
  $block = $m[0];

  $challenge = array(array('HTTP/1.1 401 Unauthorized',
    'WWW-Authenticate: Digest realm="cam", nonce="abc", qop="auth"'), '');
  $jpeg = "\xff\xd8 a picture \xff\xd9";
  $picture = array(array('HTTP/1.1 200 OK', 'Content-Type: image/jpeg'), $jpeg);

  $r = proxy($block, array($challenge, false));
  check('refused Digest retry: no error', $r['error'], '');
  check('refused Digest retry: the camera was asked twice', $r['connections'], 2);
  check('refused Digest retry: the retry was authenticated',
    \strpos(Camera::$requests[1], 'Authorization: Digest username="admin"') !== false, true);
  check('refused Digest retry: the image says so', $r['text'], 'Failed to open');

  $r = proxy($block, array(false));
  check('refused first connection: no error', $r['error'], '');
  check('refused first connection: the image says so', $r['text'], 'Failed to open');

  $r = proxy($block, array($challenge, $challenge));
  check('wrong password: no error', $r['error'], '');
  check('wrong password: the image says so', $r['text'], 'Authentication Failed');

  $r = proxy($block, array($challenge, $picture));
  check('accepted Digest retry: no error', $r['error'], '');
  check('accepted Digest retry: the picture is passed on', $r['body'], $jpeg);
  check('accepted Digest retry: no text image', $r['text'], '');
  check('accepted Digest retry: one connection at a time', $r['max_open'], 1);
  check('accepted Digest retry: no connection left open', $r['left_open'], false);
  check('no warnings', $r['warnings'], array());

  // A field of the Authorization header sent with a connection, without its quotes
  function sent($connection, $field) {
    $re = '/^Authorization: Digest .*?\b'.$field.'=(?:"((?:[^"\\\\]|\\\\.)*)"|([^,\s]*))/m';
    if (!\preg_match($re, Camera::$requests[$connection] ?? '', $m)) return null;
    return isset($m[2]) ? $m[2] : \preg_replace('/\\\\(.)/', '$1', $m[1]);
  }

  // The response a camera computes from the login it got
  function expected($user, $password) {
    return \md5(\md5($user.':cam:'.$password).':abc:00000001:'.sent(1, 'cnonce').':auth:'.\md5('GET:'.sent(1, 'uri')));
  }

  foreach (array(array('admin', 'p@ss! w'), array('admin', "p\u{e4}ss"), array('admin', '50%25off'), array('admin', 'a+b'),
      array('admin', '0'), array('admin', ''), array('a"b\\c', 'secret')) as list($user, $password)) {
    proxy($block, array($challenge, $picture), 'http://'.\rawurlencode($user).':'.\rawurlencode($password).'@192.168.1.20/snap.jpg');
    check("user $user, password $password: the username is sent decoded", sent(1, 'username'), $user);
    check("user $user, password $password: the login is right", sent(1, 'response'), expected($user, $password));
  }

  foreach (array(
    'http://admin:secret@192.168.1.20/snap.jpg' => '/snap.jpg',
    'http://admin:secret@192.168.1.20:8080/cgi-bin/snapshot.cgi?channel=1&subtype=0' => '/cgi-bin/snapshot.cgi?channel=1&subtype=0',
    'http://admin:secret@192.168.1.20' => '/',
  ) as $url => $uri) {
    proxy($block, array($challenge, $picture), $url);
    check("$uri: the login names the path it requests", sent(1, 'uri'), $uri);
    check("$uri: and signs it", sent(1, 'response'), expected('admin', 'secret'));
  }
  check('qop, nc and algorithm are not quoted',
    \preg_match('/, qop=auth, nc=00000001, cnonce="\w+", algorithm=MD5$/m', Camera::$requests[1]), 1);

  $digest = 'WWW-Authenticate: Digest realm="cam", qop="auth", ';
  $refused = array(array('HTTP/1.1 401 Unauthorized'), '');
  foreach (array(
    'MD5 first' => array('nonce="yes", algorithm=MD5', 'nonce="no", algorithm=SHA-256'),
    'SHA-256 first' => array('nonce="no", algorithm=SHA-256', 'nonce="yes", algorithm=MD5'),
    'quoted, spaces' => array('algorithm = "SHA-256", nonce="no"', 'algorithm = "md5", nonce="yes"'),
    'no algorithm named' => array('nonce="no", algorithm=SHA-256', 'nonce="yes"'),
    'MD5-sess first' => array('nonce="no", algorithm=MD5-sess', 'nonce="yes", algorithm=MD5'),
    'no MD5' => array('nonce="yes", algorithm=SHA-256', 'nonce="no", algorithm=MD5-sess'),
    'only SHA-256' => array('nonce="yes", algorithm=SHA-256'),
  ) as $name => $offers) {
    $headers = array('HTTP/1.1 401 Unauthorized');
    foreach ($offers as $offer) $headers[] = $digest.$offer;
    $r = proxy($block, array(array($headers, ''), $picture, $refused));
    check("$name: one login", $r['connections'], 2);
    check("$name: for the right challenge", sent(1, 'nonce'), 'yes');
    check("$name: the picture is passed on", $r['body'], $jpeg);
  }

  $r = proxy($block, array($challenge, $picture), 'http://admin%0D%0AX-Injected%3A%201:secret@192.168.1.20/snap.jpg');
  check('a line break in the username: no connection', $r['connections'], 0);
  check('a line break in the username: logged', \count($r['warnings']), 1);

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
