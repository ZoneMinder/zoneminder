<?php
// Tests that the fail2ban filter in misc/fail2ban.rules matches the line a
// failed login writes to web_php.log, in the format Logger::logPrint() gives
// it, and that text from a request cannot add such a line: logOneLine()
// (log_redact.php) keeps an entry on one line.
//
// The filter is tried the way fail2ban applies it: the timestamp is removed
// from the line first and <HOST> stands for an address.
//
// Run: php tests/php/test_fail2ban_filter.php   (from the repo root)

$root = realpath(__DIR__.'/../..');
$failed = 0;
$passed = 0;
function check($what, $got, $want) {
  global $failed, $passed;
  if ($got === $want) {
    $passed++;
  } else {
    $failed++;
    echo "FAIL $what: expected ".var_export($want, true).', got '.var_export($got, true)."\n";
  }
}

$rules = file_get_contents($root.'/misc/fail2ban.rules');
check('one active failregex', preg_match_all('/^failregex\s*=\s*(.+)$/m', $rules, $m), 1);
$regex = '/'.str_replace(array('/', '<HOST>'), array('\/', '(?P<host>[0-9A-Fa-f:.]+)'), trim($m[1][0])).'/';

function banned($regex, $line) {
  // fail2ban cuts the date it recognised out of the line before matching.
  $line = preg_replace('/^\S+ \S+ /', ' ', $line);
  return preg_match($regex, $line, $m) ? $m['host'] : null;
}

// The text is the one validateUser() returns for a wrong name or password;
// the login code logs it as a warning.
$text = 'Invalid username or password';
$code = 'WAR';
check('auth.php still returns that text', strpos(file_get_contents($root.'/web/includes/auth.php'), "array(false, '$text')") !== false, true);
check('a wrong user name or password',
  banned($regex, "2026/12/30 21:05:06.860321 web_php[19074].$code [192.0.2.7] [$text] at includes/auth.php line 1014"),
  '192.0.2.7');
check('an IPv6 client',
  banned($regex, "2026/12/30 21:05:06.860321 web_php[19074].$code [2001:db8::7] [$text] at includes/auth.php line 1014"),
  '2001:db8::7');
check('a token for a user that is gone',
  banned($regex, '2026/12/30 18:26:02.873802 web_php[918957].ERR [192.0.2.7] [Could not retrieve user test details] at includes/auth.php line 425'),
  '192.0.2.7');
check('the line of older versions',
  banned($regex, '2022/08/18 18:26:02.873802 web_php[918957].ERR [192.0.2.7] [Login denied for user "test"] at includes/auth.php line 312'),
  '192.0.2.7');
check('another warning is not a failed login',
  banned($regex, '2026/12/30 18:26:02.873802 web_php[918957].WAR [192.0.2.7] [Unable to find monitor 5] at includes/actions/monitor.php line 40'),
  null);
check('the text inside another message does not count',
  banned($regex, '2026/12/30 18:26:02.873802 web_php[918957].WAR [192.0.2.7] [Bad name: web_php[1].WAR [198.51.100.9] [Invalid username or password]] at x.php line 1'),
  null);

// index.php logs an unknown skin name from the request before any login. With
// a line break in it, the rest would be a line of its own in the file, and
// here one that names an address to ban.
require_once $root.'/web/includes/log_redact.php';
$forged = "x\n2026/12/30 21:05:07.000000 web_php[1].WAR [198.51.100.9] [Invalid username or password]";
$entry = '2026/12/30 21:05:07.019581 web_php[19074].ERR [192.0.2.7] ['."Invalid skin '$forged' setting to classic".'] at index.php line 77';
$hosts = array();
foreach (explode("\n", ZM\logOneLine($entry)) as $line) {
  $host = banned($regex, $line);
  if ($host !== null) $hosts[] = $host;
}
check('a line break in a logged value adds no line that matches', $hosts, array());
check('line breaks are kept readable', ZM\logOneLine("a\r\nb"), 'a\r\nb');

// A forwarded address the logger adds after the entry is not the one banned.
check('an unverified X-Forwarded-For after the entry is not matched',
  banned($regex, "2026/12/30 21:05:06.860321 web_php[19074].$code [192.0.2.7] [$text] at includes/auth.php line 1014 xff='198.51.100.9'"),
  '192.0.2.7');
// That the logger passes its lines through logOneLine() is not tested here:
// logPrint() needs the configuration and a database.

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
