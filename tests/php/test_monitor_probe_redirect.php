<?php
// curl() in web/includes/monitor_probe.php (the Add Monitors probe) let libcurl
// follow every redirect, to any host. A device on the LAN that answers the probe
// could send it on to another host. Redirects are now followed only to the
// camera's own host, over http or https, at most 5 times.
//
// The function is extracted and its curl_* calls are routed to recorders: each
// queued response says what curl_exec() returns and what CURLINFO_REDIRECT_URL
// reports for it.
//
// php tests/php/test_monitor_probe_redirect.php   (from the repo root)

namespace ZM {
  function Debug($m) {}
  function Warning($m) { $GLOBALS['probe_warnings'][] = $m; }
  function Error($m) {}
  function urlForLog($u) { return $u; }
}

namespace {
  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo 'not ok - '.$name.' (got '.var_export($got, true).' want '.var_export($want, true).")\n";
    }
  }

  // Define the constants the function uses even when php-curl is not installed.
  foreach (array(
    'CURLOPT_FOLLOWLOCATION' => 52, 'CURLOPT_HTTPAUTH' => 107,
    'CURLAUTH_DIGEST' => 2, 'CURLOPT_USERPWD' => 10005, 'CURLOPT_URL' => 10002,
    'CURLOPT_RETURNTRANSFER' => 19913, 'CURLOPT_SSL_VERIFYPEER' => 64,
    'CURLOPT_SSL_VERIFYHOST' => 81, 'CURLOPT_HEADER' => 42,
    'CURLOPT_COOKIESESSION' => 96, 'CURLOPT_CONNECTTIMEOUT' => 78,
    'CURLOPT_TIMEOUT' => 13, 'CURLE_SSL_CACERT' => 60,
    'CURLE_SSL_PEER_CERTIFICATE' => 51, 'CURLE_SSL_CACERT_BADFILE' => 77,
    'CURLE_SSL_CERTPROBLEM' => 58, 'CURLINFO_HEADER_SIZE' => 2097163,
    'CURLINFO_REDIRECT_URL' => 1048607,
  ) as $name => $value) {
    if (!defined($name)) define($name, $value);
  }

  function probe_curl_init() {
    $handle = new stdClass();
    $handle->id = ++$GLOBALS['probe_handles'];
    $GLOBALS['probe_options'][$handle->id] = array();
    return $handle;
  }
  function probe_curl_setopt($handle, $option, $value) {
    $GLOBALS['probe_options'][$handle->id][$option] = $value;
    return true;
  }
  function probe_curl_exec($handle) {
    $next = array_shift($GLOBALS['probe_queue']);
    if ($next === null) $next = array(false, null);
    $GLOBALS['probe_redirect'][$handle->id] = $next[1];
    return $next[0];
  }
  function probe_curl_error($handle) { return 'Could not connect'; }
  function probe_curl_errno($handle) { return 7; }
  function probe_curl_getinfo($handle, $option = null) {
    if ($option === CURLINFO_HEADER_SIZE) return 0;
    if ($option === CURLINFO_REDIRECT_URL) return isset($GLOBALS['probe_redirect'][$handle->id]) ? $GLOBALS['probe_redirect'][$handle->id] : false;
    return array('header_size' => 0);
  }

  $src = file_get_contents(__DIR__.'/../../web/includes/monitor_probe.php');
  $start = strpos($src, 'function curl(');
  $end = strpos($src, "\nfunction ", $start);
  if ($start === false || $end === false) {
    echo "not ok - could not find curl()\n";
    exit(1);
  }
  $fn = substr($src, $start, $end - $start);
  foreach (array('curl_init', 'curl_setopt', 'curl_exec', 'curl_error', 'curl_errno', 'curl_getinfo') as $builtin) {
    $fn = preg_replace('/\b'.$builtin.'\s*\(/', 'probe_'.$builtin.'(', $fn);
  }
  eval($fn);

  function probe($url, $queue) {
    $GLOBALS['probe_handles'] = 0;
    $GLOBALS['probe_options'] = array();
    $GLOBALS['probe_redirect'] = array();
    $GLOBALS['probe_warnings'] = array();
    $GLOBALS['probe_queue'] = $queue;
    return curl('GET', $url, 'u', 'p');
  }
  function urls() {
    $urls = array();
    foreach ($GLOBALS['probe_options'] as $opts) $urls[] = $opts[CURLOPT_URL];
    return $urls;
  }

  // No redirect: one request, its body.
  check('no redirect returns the body', probe('http://192.0.2.1/a', array(array('A', false))), 'A');
  check('no redirect makes one request', urls(), array('http://192.0.2.1/a'));
  check('libcurl does not follow redirects itself', $GLOBALS['probe_options'][1][CURLOPT_FOLLOWLOCATION], false);

  // A redirect within the camera's host is followed, to https and another port too.
  $body = probe('http://192.0.2.1/a', array(
    array('moved', 'https://192.0.2.1:8443/b'),
    array('B', false),
  ));
  check('a redirect to the same host is followed', $body, 'B');
  check('the same-host redirect is requested', urls(), array('http://192.0.2.1/a', 'https://192.0.2.1:8443/b'));
  check('the followed request keeps the credentials', isset($GLOBALS['probe_options'][2]) ? $GLOBALS['probe_options'][2][CURLOPT_USERPWD] : null, 'u:p');

  // The host is compared without case.
  probe('http://Camera.lan/a', array(array('moved', 'http://camera.LAN/b'), array('B', false)));
  check('the host is compared without case', count(urls()), 2);

  // A redirect to another host is not followed.
  $body = probe('http://192.0.2.1/a', array(array('moved', 'http://198.51.100.7/internal')));
  check('a redirect to another host is not requested', urls(), array('http://192.0.2.1/a'));
  check('a refused redirect returns the redirect response body', $body, 'moved');
  check('a refused redirect is logged', count($GLOBALS['probe_warnings']), 1);

  // Another scheme on the same host is not followed.
  probe('http://192.0.2.1/a', array(array('moved', 'ftp://192.0.2.1/x')));
  check('a redirect to another scheme is not requested', count(urls()), 1);
  probe('http://192.0.2.1/a', array(array('moved', 'file:///etc/passwd')));
  check('a redirect with no host is not requested', count(urls()), 1);

  // A loop ends after 5 redirects.
  $loop = array();
  for ($i = 0; $i < 20; $i++) $loop[] = array('moved', 'http://192.0.2.1/loop');
  probe('http://192.0.2.1/loop', $loop);
  check('a redirect loop ends after 5 redirects', count(urls()), 6);
  // and the limit is per call, not used up by the one before
  probe('http://192.0.2.1/a', array(array('moved', 'http://192.0.2.1/b'), array('B', false)));
  check('the redirect limit starts again on the next call', count(urls()), 2);

  echo "\n".($failures ? "$failures failed" : 'all passed')."\n";
  exit($failures ? 1 : 0);
}
