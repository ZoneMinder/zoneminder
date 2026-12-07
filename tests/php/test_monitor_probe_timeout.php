<?php
// curl() in web/includes/monitor_probe.php is what the Add Monitors probe uses
// against every address on the LAN. It set no CURLOPT_CONNECTTIMEOUT or
// CURLOPT_TIMEOUT, so a camera (or a wrong port that accepts the connection)
// that stops answering left the AJAX request blocked until PHP's execution
// limit, and the rest of the scan never ran.
//
// The function is extracted and its curl_* calls are routed to recorders, so
// the test checks the options every request is built with and that the retry
// without certificate verification still happens for a self signed camera.
//
// php tests/php/test_monitor_probe_timeout.php   (from the repo root)

namespace ZM {
  function Debug($m) {}
  function Warning($m) {}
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
  ) as $name => $value) {
    if (!defined($name)) define($name, $value);
  }

  $GLOBALS['probe_handles'] = 0;
  $GLOBALS['probe_options'] = array();
  $GLOBALS['probe_exec_queue'] = array();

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
    return array_shift($GLOBALS['probe_exec_queue']);
  }
  function probe_curl_error($handle) {
    return 'SSL certificate problem: self signed certificate';
  }
  function probe_curl_errno($handle) {
    return CURLE_SSL_PEER_CERTIFICATE;
  }
  function probe_curl_getinfo($handle, $option = null) {
    return $option === CURLINFO_HEADER_SIZE ? 0 : array('header_size' => 0);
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

  // wget() is the probe's other fetch path; run it with exec() recorded
  $wgetStart = strpos($src, 'function wget(');
  $wgetEnd = strpos($src, "\nfunction ", $wgetStart);
  $wgetFn = substr($src, $wgetStart, $wgetEnd - $wgetStart);
  $wgetFn = preg_replace('/\bexec\s*\(/', 'probe_exec(', $wgetFn);
  function probe_exec($cmd, &$output, &$code) { $GLOBALS['wget_command'] = $cmd; $output = array('x'); $code = 0; }
  eval($wgetFn);

  function reset_probe($exec_results) {
    $GLOBALS['probe_handles'] = 0;
    $GLOBALS['probe_options'] = array();
    $GLOBALS['probe_exec_queue'] = $exec_results;
  }

  function check_bounded(&$opts, $label) {
    check($label.' sets a positive connect timeout', isset($opts[CURLOPT_CONNECTTIMEOUT]) && $opts[CURLOPT_CONNECTTIMEOUT] > 0, true);
    check($label.' caps the connect timeout', isset($opts[CURLOPT_CONNECTTIMEOUT]) && $opts[CURLOPT_CONNECTTIMEOUT] <= 10, true);
    check($label.' sets a positive total timeout', isset($opts[CURLOPT_TIMEOUT]) && $opts[CURLOPT_TIMEOUT] > 0, true);
    check($label.' caps the total timeout', isset($opts[CURLOPT_TIMEOUT]) && $opts[CURLOPT_TIMEOUT] <= 30, true);
  }

  // A camera answers normally: the one request made must be bounded.
  reset_probe(array("HTTP/1.1 200 OK\r\n\r\nok"));
  $body = curl('GET', 'http://192.0.2.1/x', 'u', 'p');
  check('a successful probe returns the body', $body, "HTTP/1.1 200 OK\r\n\r\nok");
  check('a successful probe makes one request', count($GLOBALS['probe_options']), 1);
  check_bounded($GLOBALS['probe_options'][1], 'the request');

  // A self signed camera fails verification: the retry request must be bounded
  // too, and must still skip verification (these cameras commonly use self
  // signed certificates).
  reset_probe(array(false, "HTTP/1.1 200 OK\r\n\r\nok"));
  $body = curl('GET', 'https://192.0.2.2/x', 'u', 'p');
  check('the self signed retry returns the body', $body, "HTTP/1.1 200 OK\r\n\r\nok");
  check('the self signed retry makes two requests', count($GLOBALS['probe_options']), 2);
  check_bounded($GLOBALS['probe_options'][2], 'the retry request');
  check('the retry request still skips verification', $GLOBALS['probe_options'][2][CURLOPT_SSL_VERIFYPEER], false);
  check('the retry request still skips the host check', $GLOBALS['probe_options'][2][CURLOPT_SSL_VERIFYHOST], 0);

  wget('GET', 'http://192.0.2.1/', 'u', 'p');
  check('wget has a timeout', (bool)preg_match('/ --timeout=([1-9]\d?) /', $GLOBALS['wget_command'], $m) && $m[1] <= 30, true);
  check('wget does not retry', strpos($GLOBALS['wget_command'], '--tries=1') !== false, true);

  echo "\n".($failures ? "$failures failed" : 'all passed')."\n";
  exit($failures ? 1 : 0);
}
