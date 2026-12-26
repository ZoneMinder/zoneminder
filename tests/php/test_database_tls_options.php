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

// Including database.php connects to the database, so take only the function.
$source = file_get_contents(__DIR__.'/../../web/includes/database.php');
if (preg_match('/^function dbTlsOptions\(.*?^}$/ms', $source, $matches)) {
  eval($matches[0]);
}

check('dbTlsOptions is available', function_exists('dbTlsOptions'), true);
if (function_exists('dbTlsOptions')) {
  $ca = PDO::MYSQL_ATTR_SSL_CA;
  $key = PDO::MYSQL_ATTR_SSL_KEY;
  $cert = PDO::MYSQL_ATTR_SSL_CERT;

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
