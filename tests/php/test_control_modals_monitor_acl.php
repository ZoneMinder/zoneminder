<?php
// The PTZ preset and camera settings dialogs checked only the user's global
// permissions, so a user denied a monitor still got its preset labels, name and
// picture settings by asking for its id. The settings dialog also ran zmu on it.
// refs GHSA-q3p6-4jqx-r5x2
//
// Run as: php tests/php/test_control_modals_monitor_acl.php

namespace ZM {
  function Warning($s) {}
  function Debug($s) {}
  class Monitor {
    private $id;
    public static function find_one($p) {
      if (!in_array((int)$p['Id'], array(1, 2), true)) return null;
      $m = new Monitor();
      $m->id = (int)$p['Id'];
      return $m;
    }
    public function Id() { return $this->id; }
    public function Name() { return 'name-of-'.$this->id; }
    public function __call($name, $args) { return ''; }
  }
}

namespace {
  // The user has every permission, but may not see monitor 2. As in auth.php the
  // deny is looked up by the number, so "02" as a string would not find it.
  function canView($area, $mid = null) { return $mid !== 2 and $mid !== '2'; }
  function canEdit($area, $mid = null) { return canView($area, $mid); }
  function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
  function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
  function validHtmlStr($v) { return htmlspecialchars((string)$v); }
  function translate($s) { return $s; }
  function getCSRFinputHTML() { return ''; }
  function buildSelect($name, $contents, $behaviours = false) { return implode(' ', $contents); }
  function htmlSelect($name, $contents, $values = null, $behaviours = false) { return implode(' ', $contents); }
  function dbFetchOne($sql, $col = false, $params = null) {
    return in_array((int)$params[0], array(1, 2), true) ? array('Id' => (int)$params[0], 'NumPresets' => 1) : null;
  }
  function dbFetchAll($sql, $col = false, $params = null) {
    return array(array('Preset' => 1, 'Label' => 'label-of-'.$params[0]));
  }
  function getZmuCommand($args) {
    $GLOBALS['zmu'][] = $args;
    return 'true';
  }

  $failures = 0;
  function check($name, $got, $want) {
    global $failures;
    if ($got === $want) {
      echo "ok - $name\n";
    } else {
      $failures++;
      echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
    }
  }

  function modal($name, $request) {
    $GLOBALS['zmu'] = array();
    $_REQUEST = $request;
    ob_start();
    include __DIR__."/../../web/ajax/modals/$name.php";
    return ob_get_clean();
  }

  $out = modal('controlpreset', array('mid' => '1'));
  check('the preset dialog opens for a monitor the user may see', strpos($out, 'label-of-1') !== false, true);
  $out = modal('settings', array('mid' => '1'));
  check('the settings dialog opens for a monitor the user may see', strpos($out, 'name-of-1') !== false, true);
  check('and reads its settings with zmu', count($zmu), 1);

  foreach (array('2' => 'a denied monitor', '02' => 'a zero padded id of a denied monitor', '' => 'no monitor') as $mid => $what) {
    check("the preset dialog gives nothing for $what", modal('controlpreset', array('mid' => (string)$mid)), '');
    check("the settings dialog gives nothing for $what", modal('settings', array('mid' => (string)$mid)), '');
    check("zmu is not run for $what", count($zmu), 0);
  }

  exit($failures ? 1 : 0);
}
