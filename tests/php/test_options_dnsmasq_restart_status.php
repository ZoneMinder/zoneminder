<?php
// Saving the dnsmasq configuration restarts the service with exec(), but the
// exit status was discarded. A rejected configuration or an uninstalled unit
// left dnsmasq running the old configuration while the save reported success.
//
// The real web/includes/actions/options.php is included with config_values and
// the dnsmasq text builder stubbed, and a fake sudo on PATH supplies the exit
// status, so the test runs without systemd.
//
// Run as: php tests/php/test_options_dnsmasq_restart_status.php [repo-root]

namespace ZM {
  function Debug($m) { $GLOBALS['zm_debugs'][] = $m; }
  function Warning($m) { $GLOBALS['zm_warnings'][] = $m; }
  function Error($m) {}
  function AuditAction($a, $b, $c, $d) {}
}

namespace {
  $failures = 0;
  $tests = 0;
  function check($label, $cond, $detail = '') {
    global $tests, $failures;
    $tests++;
    if ($cond) {
      echo "ok - $label\n";
    } else {
      $failures++;
      echo "FAIL - $label".($detail === '' ? '' : " ($detail)")."\n";
    }
  }

  $root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);
  $web = $root.'/web';
  if (!is_file($web.'/includes/actions/options.php')) $web = $root;

  $tmp = $root.'/.tmp-m133-'.getmypid();
  mkdir($tmp);
  mkdir($tmp.'/bin');
  $confPath = $tmp.'/dnsmasq.conf';
  define('ZM_PATH_DNSMASQ_CONF', $confPath);

  function fake_sudo() {
    global $tmp;
    $script = "#!/bin/sh\n"
      ."if [ \"\$FAKE_SUDO_STATUS\" != \"0\" ]; then\n"
      ."  echo \"\${FAKE_SUDO_OUTPUT:-failed}\"\n"
      ."  exit \"\$FAKE_SUDO_STATUS\"\n"
      ."fi\n"
      ."exit 0\n";
    file_put_contents($tmp.'/bin/sudo', $script);
    chmod($tmp.'/bin/sudo', 0755);
  }
  fake_sudo();

  function canEdit($area) { return true; }
  function dnsmasqConfText($config) { return 'interface=eth0'.PHP_EOL; }

  $GLOBALS['web'] = $web;
  set_include_path($web.PATH_SEPARATOR.get_include_path());

  function run_save($sudoStatus, $sudoOutput) {
    $GLOBALS['zm_debugs'] = array();
    $GLOBALS['zm_warnings'] = array();
    $GLOBALS['error_message'] = '';
    putenv('FAKE_SUDO_STATUS='.$sudoStatus);
    putenv('FAKE_SUDO_OUTPUT='.$sudoOutput);
    putenv('PATH='.$GLOBALS['tmp'].'/bin'.PATH_SEPARATOR.getenv('PATH'));

    $action = 'save';
    $error_message = '';
    $_REQUEST = array('view' => 'options', 'action' => 'save', 'object' => 'dnsmasq',
      'config' => array());
    include($GLOBALS['web'].'/includes/actions/options.php');

    return array(
      'error' => $GLOBALS['error_message'],
      'warnings' => $GLOBALS['zm_warnings'],
      'debugs' => $GLOBALS['zm_debugs'],
    );
  }

  $GLOBALS['tmp'] = $tmp;

  $r = run_save(5, 'Job for dnsmasq.service failed');
  $warnings = implode("\n", $r['warnings']);
  check('a failed restart is not treated as a successful save', $r['error'] !== '',
    'error was empty');
  check('a failed restart names dnsmasq in the error', stripos($r['error'], 'dnsmasq') !== false,
    $r['error']);
  check('a failed restart reports the systemctl output', strpos($warnings, 'Job for dnsmasq.service failed') !== false,
    'warnings: '.$warnings);
  check('a failed restart does not log success', stripos(implode("\n", $r['debugs']), 'restart dnsmasq.service') === false,
    'debugs: '.implode("\n", $r['debugs']));

  $r = run_save(0, '');
  check('a successful restart leaves no error', $r['error'] === '',
    'error: '.$r['error']);
  check('a successful restart does not warn', count($r['warnings']) === 0,
    'warnings: '.implode("\n", $r['warnings']));
  check('the configuration is written before the restart', file_get_contents(ZM_PATH_DNSMASQ_CONF) === 'interface=eth0'.PHP_EOL,
    'config: '.(string)@file_get_contents(ZM_PATH_DNSMASQ_CONF));

  echo "\n$tests tests, $failures failures\n";
  unlink($tmp.'/bin/sudo');
  @unlink($confPath);
  rmdir($tmp.'/bin');
  rmdir($tmp);
  exit($failures ? 1 : 0);
}
