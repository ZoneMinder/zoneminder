<?php
// dbConnect() split ZM_DB_HOST at its first colon, so an IPv6 database host
// was cut inside the literal and the web UI tried a socket named after the
// rest of the address. dbDsn() must keep the address together, strip the
// brackets a URL would need, and leave the IPv4 and socket forms alone.
//
// Run: php tests/php/test_database_dsn.php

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

set_include_path(__DIR__.'/fixtures'.PATH_SEPARATOR.get_include_path());

define('ZM_DB_TYPE', 'mysql');
define('ZM_DB_HOST', 'localhost');
define('ZM_DB_NAME', 'zm');
define('ZM_DB_USER', 'zm');
define('ZM_DB_PASS', 'zm');
define('ZM_DB_SSL_CA_CERT', '');
define('ZM_DB_SSL_CLIENT_KEY', '');
define('ZM_DB_SSL_CLIENT_CERT', '');
define('ZM_DB_SSL_VERIFY_SERVER_CERT', '');

require_once(__DIR__.'/../../web/includes/database.php');

check('dbDsn is available', function_exists('dbDsn'), true);
check('a host only', dbDsn('mysql', 'db.example', 'zm'),
  'mysql:host=db.example;dbname=zm;charset=utf8mb4');
check('a host and port', dbDsn('mysql', 'db.example:3307', 'zm'),
  'mysql:host=db.example;port=3307;dbname=zm;charset=utf8mb4');
check('a host and socket', dbDsn('mysql', 'localhost:/run/mysqld/mysqld.sock', 'zm'),
  'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=zm;charset=utf8mb4');
check('an empty host uses localhost', dbDsn('mysql', '', 'zm'),
  'mysql:host=localhost;dbname=zm;charset=utf8mb4');

check('a bare IPv6 host is one host with no port', dbDsn('mysql', '2001:db8::5', 'zm'),
  'mysql:host=2001:db8::5;dbname=zm;charset=utf8mb4');
check('a bracketed IPv6 host and port', dbDsn('mysql', '[2001:db8::5]:3306', 'zm'),
  'mysql:host=2001:db8::5;port=3306;dbname=zm;charset=utf8mb4');
check('a bracketed IPv6 host without a port', dbDsn('mysql', '[2001:db8::5]', 'zm'),
  'mysql:host=2001:db8::5;dbname=zm;charset=utf8mb4');
check('a bracketed IPv6 host with a socket', dbDsn('mysql', '[::1]:/run/mysqld/mysqld.sock', 'zm'),
  'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=zm;charset=utf8mb4');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
