<?php
// Tests web/includes/LoginThrottle.php: the address and key a failed login is
// counted under, and what validateUser() gets back from the throttle, with the
// database replaced by a stub that records each statement.
//
// The expected digests are the ones tests/zm_login_throttle.cpp holds for
// zms: both sides must count on the same Auth_Failures rows.
//
// Run: php tests/php/test_login_throttle.php

$GLOBALS['addr'] = '203.0.113.9';
$GLOBALS['queries'] = array();
$GLOBALS['wait'] = null;       // what the gate's SELECT returns

function getRemoteAddr() { return $GLOBALS['addr']; }
// ZM\Warning() collects what would be logged; this file has no namespace blocks.
$GLOBALS['warnings'] = array();
eval('namespace ZM; function Warning($m) { $GLOBALS["warnings"][] = $m; }');
function dbQuery($sql, $params = null) {
  $GLOBALS['queries'][] = array($sql, $params);
  return true;
}
function dbFetchOne($sql, $col = false, $params = null) {
  $GLOBALS['queries'][] = array($sql, $params);
  return $GLOBALS['wait'];
}

define('ZM_AUTH_THROTTLE', '1');
define('ZM_AUTH_HASH_SECRET', 'test-secret');
require_once __DIR__.'/../../web/includes/LoginThrottle.php';

$failures = 0;
$passes = 0;
function check($name, $got, $expected) {
  global $failures, $passes;
  if ($got === $expected) {
    $passes++;
    echo "ok   $name\n";
  } else {
    $failures++;
    echo "FAIL $name: expected ".var_export($expected, true).', got '.var_export($got, true)."\n";
  }
}
function statements($needle) {
  return count(array_filter($GLOBALS['queries'], function ($q) use ($needle) { return strpos($q[0], $needle) !== false; }));
}

echo "address\n";
check('IPv4 as it is', loginThrottleAddress('203.0.113.9'), '203.0.113.9');
check('IPv6 is its /64', loginThrottleAddress('2001:db8:1:2::10'), '20010db800010002/64');
check('same /64, same address', loginThrottleAddress('2001:db8:1:2:ffff::99'), '20010db800010002/64');
check('another /64', loginThrottleAddress('2001:db8:1:3::10'), '20010db800010003/64');
check('IPv4-mapped is the IPv4 address', loginThrottleAddress('::ffff:203.0.113.9'), '203.0.113.9');
check('no address', loginThrottleAddress(''), '');
check('not an address: kept, cut to 64', loginThrottleAddress(str_repeat('x', 100)), str_repeat('x', 64));

echo "keys\n";
$keys = loginThrottleKeys('admin', '203.0.113.9');
check('addr key', $keys['addr'], 'bbf8ace5a78071fd9d289b291b1cfd3800ced7ebc167c158f4d919f68b0c660e');
check('name_addr key', $keys['name_addr'], 'bce401540a261021d0610d079b2f63dbbad496a9663b9297baf68f9996836ced');
check('IPv6 addr key', loginThrottleKeys('x', '2001:db8:1:2::10')['addr'], '8c098095095af588e041b5c0bcc93e6611c6d4e19a4110da5d489980a0b1c898');
check('a name counts without its ASCII case', loginThrottleKeys('AdMiN', '203.0.113.9'), $keys);
check('name and address do not run together',
  loginThrottleKeys('ab', 'c')['name_addr'] === loginThrottleKeys('a', 'bc')['name_addr'], false);
check('trailing spaces, which the account lookup ignores, do not make another counter',
  loginThrottleKeys('admin  ', '203.0.113.9')['name_addr'], $keys['name_addr']);
check('no client address: no throttle', loginThrottleKeys('admin', ''), null);

echo "gate and counters\n";
$GLOBALS['wait'] = false;
check('no row: no wait', loginThrottleWait('alice'), 0);
check('nothing to retry after', loginThrottleRetryAfter(), 0);
check('the gate is asked once per name and request', [loginThrottleWait('alice'), statements('TIMESTAMPDIFF')], [0, 1]);
loginThrottleFailure('alice');
loginThrottleFailure('alice');
check('a failure is counted once per request: one row per scope', statements('INSERT INTO `Auth_Failures`'), 2);
$inserts = array_values(array_filter($GLOBALS['queries'], function ($q) { return strpos($q[0], 'INSERT INTO') !== false; }));
check('name_addr row: limit 5', [$inserts[0][1][0], strpos($inserts[0][0], '`Failures` >= 5,') !== false], ['name_addr', true]);
check('addr row: limit 20', [$inserts[1][1][0], strpos($inserts[1][0], '`Failures` >= 20,') !== false], ['addr', true]);
check('delay from 30 s to 900 s', strpos($inserts[0][0], 'LEAST(900, 30 * POW(2,') !== false, true);
check('old rows are dropped on a failure', statements('DELETE FROM `Auth_Failures` WHERE `LastAt`'), 1);
// A request can carry two passwords for one name (query string and POST body
// of the API login): each is an attempt.
loginThrottleAttempt('another guess');
loginThrottleFailure('alice');
check('another password for the same name is counted too', statements('INSERT INTO `Auth_Failures`'), 4);
loginThrottleAttempt('');

$GLOBALS['queries'] = array();
$GLOBALS['wait'] = '17';
check('a blocked name waits', loginThrottleWait('bob'), 17);
check('and the API learns for how long', loginThrottleRetryAfter(), 17);

$GLOBALS['queries'] = array();
$GLOBALS['wait'] = false;
loginThrottleWait('carol');
$GLOBALS['queries'] = array();
loginThrottleSuccess('carol');
check('a success forgives the name, not the address',
  [statements("DELETE FROM `Auth_Failures` WHERE `Scope`='name_addr'"), statements("'addr'")], [1, 0]);

echo "proxy hint\n";
$was = $GLOBALS['addr'];
$_SERVER['REMOTE_ADDR'] = $GLOBALS['addr'] = '203.0.113.9';
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
check('no X-Forwarded-For: no hint', loginThrottleProxyHint(), '');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
check('X-Forwarded-For from an unlisted address: the hint names it',
  strpos(loginThrottleProxyHint(), '203.0.113.9 is not in ZM_AUTH_TRUSTED_PROXIES') !== false, true);
$GLOBALS['warnings'] = array();
loginThrottleAttempt('hint guess');
loginThrottleFailure('erin');
check('a counted failure names its address in the log, and an unlisted proxy',
  [count($GLOBALS['warnings']), strpos($GLOBALS['warnings'][0] ?? '', 'Failed login counted for address 203.0.113.9. The request has an X-Forwarded-For') === 0], [1, true]);
$GLOBALS['addr'] = '2001:db8:1:2:aaaa::9';
$GLOBALS['warnings'] = array();
loginThrottleAttempt('v6 guess');
loginThrottleFailure('erin');
check('an IPv6 failure says the /64 is what is counted',
  strpos($GLOBALS['warnings'][0] ?? '', 'Failed login counted for address 2001:db8:1:2:aaaa::9 (IPv6: its whole /64 counts as one client).') === 0, true);
loginThrottleAttempt('');
$GLOBALS['addr'] = '198.51.100.7';
check('the proxy is listed: no hint', loginThrottleProxyHint(), '');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
$GLOBALS['addr'] = $was;

$GLOBALS['addr'] = '';
$GLOBALS['queries'] = array();
loginThrottleFailure('dave');
check('no client address: nothing is counted', [loginThrottleWait('dave'), count($GLOBALS['queries'])], [0, 0]);
$GLOBALS['addr'] = '203.0.113.9';

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
