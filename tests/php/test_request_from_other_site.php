<?php
// Tests which requests requestFromOtherSite() (Network.php) says a web page on
// another site may have sent. AppController refuses those when they would change
// something and carry no credentials of their own: with authentication off,
// nothing else tells them from the user's own requests.
//
// Network.php touches neither ZM's config nor its database, so this runs from
// a source checkout: php tests/php/test_request_from_other_site.php

require_once __DIR__.'/../../web/includes/Network.php';

// Stands in for ZM\Server: corsAllowedOrigin() reads only Hostname() and Name().
class FakeServer {
  private $name;
  function __construct($name) { $this->name = $name; }
  function Hostname() { return $this->name; }
  function Name() { return $this->name; }
}

$failures = 0;
$passes = 0;

function check($name, $headers, $expected, $servers=array()) {
  global $failures, $passes;
  $_SERVER = $headers + array('REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'zm.example.com', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11)');
  $got = requestFromOtherSite($servers);
  if ($got === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "not ok - $name (got ".var_export($got, true)." expected ".var_export($expected, true).")\n";
  }
}

// POST: browsers send Origin
check('a form on another site', array('HTTP_ORIGIN' => 'http://evil.example'), true);
check('a page with an opaque origin', array('HTTP_ORIGIN' => 'null'), true);
check('a host that only starts like ours', array('HTTP_ORIGIN' => 'http://zm.example.com.evil.example'), true);
check('a host that only ends like ours', array('HTTP_ORIGIN' => 'http://evilzm.example.com'), true);
check('our name as the user part', array('HTTP_ORIGIN' => 'http://zm.example.com@evil.example'), true);
check('the evil Origin wins over a good Referer', array('HTTP_ORIGIN' => 'http://evil.example', 'HTTP_REFERER' => 'http://zm.example.com/zm/'), true);
check('our own page', array('HTTP_ORIGIN' => 'http://zm.example.com'), false);
check('our own page, other case', array('HTTP_ORIGIN' => 'http://ZM.Example.com'), false);
check('our own page behind a proxy that drops the port', array('HTTP_ORIGIN' => 'https://zm.example.com:8443'), false);
check('our own page on a port', array('HTTP_ORIGIN' => 'http://zm.example.com:81', 'HTTP_HOST' => 'zm.example.com:81'), false);
check('our own page by IPv6 address', array('HTTP_ORIGIN' => 'http://[2001:db8::1]:81', 'HTTP_HOST' => '[2001:db8::1]:81'), false);
check('our own page behind a proxy that changes Host',
  array('HTTP_ORIGIN' => 'https://cctv.example.com', 'HTTP_HOST' => '127.0.0.1:8080', 'HTTP_X_FORWARDED_HOST' => 'cctv.example.com'), false);
check('the first of several forwarded hosts',
  array('HTTP_ORIGIN' => 'https://cctv.example.com', 'HTTP_HOST' => '127.0.0.1', 'HTTP_X_FORWARDED_HOST' => 'cctv.example.com, inner.lan'), false);
check('a page on another of our servers', array('HTTP_ORIGIN' => 'http://zm2.example.com'), false, array(new FakeServer('zm.example.com'), new FakeServer('zm2.example.com')));
check('a page on none of our servers', array('HTTP_ORIGIN' => 'http://evil.example'), true, array(new FakeServer('zm.example.com'), new FakeServer('zm2.example.com')));
check('a script that sends no Origin', array('HTTP_USER_AGENT' => 'python-requests/2.32'), false);
check('a POST with no Origin', array(), false);

// GET: no Origin, and no Sec-Fetch-Site over plain http
$get = array('REQUEST_METHOD' => 'GET');
check('GET: a browser that says it came from another site', $get + array('HTTP_SEC_FETCH_SITE' => 'cross-site'), true);
check('GET: a browser that says it came from a sibling host', $get + array('HTTP_SEC_FETCH_SITE' => 'same-site'), true);
check('GET: a browser that says it came from our own page', $get + array('HTTP_SEC_FETCH_SITE' => 'same-origin'), false);
check('GET: an address the user typed', $get + array('HTTP_SEC_FETCH_SITE' => 'none'), false);
check('GET: a browser that says nothing', $get, true);
check('GET: a browser, from another page', $get + array('HTTP_REFERER' => 'http://evil.example/zm.example.com'), true);
check('GET: a browser, from our own page', $get + array('HTTP_REFERER' => 'http://zm.example.com/zm/index.php?view=console'), false);
check('GET: HEAD is the same', array('REQUEST_METHOD' => 'HEAD'), true);
// zmNinja's desktop app calls from Electron, which looks like a browser. A page can't change the User-Agent.
$electron = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) %s Chrome/156.0.0.0 Electron/45.8.2 Safari/537.36';
check('GET: zmNinjaNG on the desktop', $get + array('HTTP_USER_AGENT' => sprintf($electron, 'zmNinjaNg/2.11.0')), false);
check('GET: the old zmNinja on the desktop', $get + array('HTTP_USER_AGENT' => sprintf($electron, 'zmninja/1.8.0')), false);
// Over https it also sends Sec-Fetch-Site, and with a POST its own Origin.
check('GET: zmNinjaNG on the desktop, over https',
  $get + array('HTTP_USER_AGENT' => sprintf($electron, 'zmNinjaNg/2.11.0'), 'HTTP_SEC_FETCH_SITE' => 'cross-site'), false);
check('POST: zmNinjaNG on the desktop',
  array('HTTP_ORIGIN' => 'file://', 'HTTP_USER_AGENT' => sprintf($electron, 'zmNinjaNg/2.11.0')), false);
check('POST: another Electron app', array('HTTP_ORIGIN' => 'file://', 'HTTP_USER_AGENT' => sprintf($electron, 'other/1.0')), true);
check('GET: another Electron app', $get + array('HTTP_USER_AGENT' => sprintf($electron, 'other/1.0')), true);
check('GET: a browser that names zmNinja in the Referer only', $get + array('HTTP_REFERER' => 'http://evil.example/zmNinja'), true);
// jQuery adds this header to our pages' requests. Browsers ask us before they send it from another site.
check('GET: ajax from our page, when a proxy hides the Referer', $get + array('HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'), false);
check('POST: ajax from our page behind a proxy that changes Host',
  array('HTTP_ORIGIN' => 'http://cctv.example.com', 'HTTP_HOST' => '127.0.0.1:8080', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'), false);
// Android's WebView adds the app's name to every request, also those of a foreign page.
check('GET: a foreign page inside an Android app', $get + array('HTTP_X_REQUESTED_WITH' => 'com.example.browser'), true);
check('POST: a foreign page inside an Android app', array('HTTP_ORIGIN' => 'http://evil.example', 'HTTP_X_REQUESTED_WITH' => 'com.example.browser'), true);
check('POST: our page over https behind a proxy that changes Host',
  array('HTTP_ORIGIN' => 'https://cctv.example.com', 'HTTP_HOST' => '127.0.0.1:8080', 'HTTP_SEC_FETCH_SITE' => 'same-origin'), false);
check('POST: another site, both headers', array('HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site'), true);
// Home Assistant, pyzm, and the other servers of a multi-server install use GET
check('GET: a python client', $get + array('HTTP_USER_AGENT' => 'python-requests/2.32'), false);
check('GET: a browser with a name of its own, from another site',
  $get + array('HTTP_USER_AGENT' => 'MyBrowser/1.0', 'HTTP_SEC_FETCH_SITE' => 'cross-site'), true);
check('GET: curl', $get + array('HTTP_USER_AGENT' => 'curl/8.5.0'), false);
$_SERVER = array('REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'zm.example.com');
$none = requestFromOtherSite(array());
if ($none === false) { $passes++; echo "ok - GET: another ZoneMinder server, which sends no User-Agent\n"; }
else { $failures++; echo "not ok - GET: another ZoneMinder server, which sends no User-Agent\n"; }

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
