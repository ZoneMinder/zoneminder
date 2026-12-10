<?php
// The group modal with a gid that is not a Groups row (clicking Edit on a group
// deleted in another tab) built an empty ZM\Group and rendered the add-a-new
// group form under the normal modal: blank Name, no monitors, Save disabled.
// The edit action silently became a new-group form. It now returns nothing for
// a gid that names no row, as the server and cronjob modals do, and still
// renders an existing group and the new-group form.
//
// group.php declares functions, so each scenario runs in a child php process.
//
// Run as: php tests/php/test_group_modal_missing_group.php

namespace ZM {
  class Group {
    public static $known = array();
    private $row = array();
    public function __construct($id = null) {
      if ($id !== null and isset(self::$known[(int)$id])) $this->row = self::$known[(int)$id];
    }
    public function Id() { return isset($this->row['Id']) ? $this->row['Id'] : null; }
    public function Name() { return isset($this->row['Name']) ? $this->row['Name'] : null; }
    public function ParentId() { return isset($this->row['ParentId']) ? $this->row['ParentId'] : null; }
    public static function find($p = array(), $o = array()) { return array(); }
  }
}

namespace {
  if (!isset($argv[1])) {
    $failures = 0;
    foreach (array('missing', 'existing', 'new') as $scenario) {
      passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$scenario, $rc);
      if ($rc) $failures++;
    }
    exit($failures ? 1 : 0);
  }

  $passed = 0;
  $failed = 0;
  function check($label, $got, $want) {
    global $passed, $failed;
    if ($got === $want) {
      $passed++;
      echo "  ok $label\n";
    } else {
      $failed++;
      echo "  FAIL $label\n";
      echo "       got:  ".var_export($got, true)."\n";
      echo "       want: ".var_export($want, true)."\n";
    }
  }

  function canEdit($a) { return true; }
  // Same behaviour as web/includes/functions.php.
  function validCardinal($input) {
    if (!is_scalar($input)) return '';
    return preg_replace('/\D/', '', $input);
  }
  function translate($s) { return $s; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }
  function getCSRFinputHTML() { return ''; }
  function htmlSelect($name, $values, $selected = null, $attrs = array()) { return ''; }
  function dbFetchAll($sql, $col = null, $params = array()) { return array(); }
  function visibleMonitor($mid) { return true; }

  ZM\Group::$known = array(5 => array('Id' => 5, 'Name' => 'Front', 'ParentId' => null));
  $gid = array('missing' => '99', 'existing' => '5', 'new' => null);
  $_REQUEST = $gid[$argv[1]] === null ? array() : array('gid' => $gid[$argv[1]]);

  ob_start();
  $result = include __DIR__.'/../../web/ajax/modals/group.php';
  $html = ob_get_clean();

  if ($argv[1] === 'missing') {
    check('a gid that is not a group returns no modal', (bool)$result, false);
    check('a gid that is not a group renders no modal html', strpos($html, 'groupModal'), false);
  } else if ($argv[1] === 'existing') {
    check('an existing group renders the modal', (bool)$result, true);
    check('an existing group shows its name', strpos($html, 'value="Front"') !== false, true);
    check('an existing group can be saved', strpos($html, 'id="groupModalSaveBtn" disabled') === false, true);
  } else {
    check('no gid renders the new-group form', (bool)$result, true);
    check('a new group has Save disabled', strpos($html, 'id="groupModalSaveBtn" disabled="disabled"') !== false, true);
  }

  echo "\n$passed passed, $failed failed\n";
  exit($failed ? 1 : 0);
}
