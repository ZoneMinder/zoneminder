<?php
// dbConnect() passed ZM_DB_SSL_CLIENT_KEY and ZM_DB_SSL_CLIENT_CERT to PDO even
// when they were empty. mysqlnd tries to load the empty path and the connection
// fails, so TLS only worked with a client certificate. dbTlsOptions() must leave
// out what is not set.
//
// Run: php tests/php/test_database_tls_options.php

$failures = 0;
$passes = 0;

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

if (!extension_loaded('pdo_mysql')) {
  echo "# skipped, pdo_mysql is not loaded\n";
  exit(0);
}

set_include_path(__DIR__.'/fixtures'.PATH_SEPARATOR.get_include_path());

define('ZM_DB_TYPE', 'mysql');
define('ZM_DB_HOST', '127.0.0.1:1');
define('ZM_DB_NAME', 'zm');
define('ZM_DB_USER', 'zm');
define('ZM_DB_PASS', 'zm');
define('ZM_DB_SSL_CA_CERT', '');
define('ZM_DB_SSL_CLIENT_KEY', '');
define('ZM_DB_SSL_CLIENT_CERT', '');
define('ZM_DB_SSL_VERIFY_SERVER_CERT', '');

require_once(__DIR__.'/../../web/includes/database.php');

check('dbTlsOptions is available', function_exists('dbTlsOptions'), true);
if (function_exists('dbTlsOptions')) {
  $ca = dbMysqlAttr('SSL_CA');
  $key = dbMysqlAttr('SSL_KEY');
  $cert = dbMysqlAttr('SSL_CERT');

  check('no CA certificate means no TLS options',
    dbTlsOptions('', '/key.pem', '/cert.pem'), array());
  check('a CA certificate on its own is enough',
    dbTlsOptions('/ca.pem', '', ''), array($ca => '/ca.pem'));
  check('a client key and certificate are passed on',
    dbTlsOptions('/ca.pem', '/key.pem', '/cert.pem'),
    array($ca => '/ca.pem', $key => '/key.pem', $cert => '/cert.pem'));
  check('a file holding both can be given as the certificate alone',
    dbTlsOptions('/ca.pem', '', '/both.pem'),
    array($ca => '/ca.pem', $cert => '/both.pem'));
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
