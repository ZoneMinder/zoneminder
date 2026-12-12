<?php
// The API's DATABASE_CONFIG split ZM_DB_HOST at its first colon, so an IPv6
// database host was cut inside the literal and the API could not reach the
// server. The constructor must keep the address together, strip the brackets
// a URL would need, and leave the IPv4 and socket forms alone.
//
// Run: php tests/php/test_api_database_config_ipv6.php

$failures = 0;
$passes = 0;
$configFile = realpath(__DIR__.'/../../web/api/app/Config/database.php.default');

function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo 'not ok - '.$name."\n     got:      ".var_export($got, true)."\n     expected: ".var_export($expected, true)."\n";
  }
}

function defaultConfigFor($host) {
  global $configFile;
  $code = 'define("ZM_DB_USER", "zm");'
    .'define("ZM_DB_PASS", "zm");'
    .'define("ZM_DB_NAME", "zm");'
    .'define("ZM_DB_SSL_CA_CERT", "");'
    .'define("ZM_DB_SSL_CLIENT_KEY", "");'
    .'define("ZM_DB_SSL_CLIENT_CERT", "");'
    .'define("ZM_DB_HOST", '.var_export($host, true).');'
    .'require '.var_export($configFile, true).';'
    .'$c = new DATABASE_CONFIG();'
    .'echo json_encode($c->default);';
  $descriptors = array(1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
  $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code), $descriptors, $pipes);
  if (!is_resource($process)) {
    return array('error' => 'could not start php');
  }
  $out = stream_get_contents($pipes[1]);
  $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $status = proc_close($process);
  if ($status !== 0) {
    return array('error' => $err);
  }
  return json_decode($out, true);
}

$config = defaultConfigFor('db.example:3307');
check('IPv4 host and port', array($config['host'], $config['port']),
  array('db.example', '3307'));

$config = defaultConfigFor('localhost:/run/mysqld/mysqld.sock');
check('host and socket', $config['unix_socket'], '/run/mysqld/mysqld.sock');
check('socket form does not set a host', isset($config['host']), false);

$config = defaultConfigFor('2001:db8::5');
check('a bare IPv6 host is one host with no port',
  array($config['host'], isset($config['port']), isset($config['unix_socket'])),
  array('2001:db8::5', false, false));

$config = defaultConfigFor('[2001:db8::5]:3306');
check('a bracketed IPv6 host and port',
  array($config['host'], $config['port']), array('2001:db8::5', '3306'));

$config = defaultConfigFor('[2001:db8::5]');
check('a bracketed IPv6 host without a port', $config['host'], '2001:db8::5');
check('a bracketed IPv6 host sets no port', isset($config['port']), false);

$config = defaultConfigFor('[::1]:/run/mysqld/mysqld.sock');
check('a bracketed IPv6 host with a socket',
  $config['unix_socket'], '/run/mysqld/mysqld.sock');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
