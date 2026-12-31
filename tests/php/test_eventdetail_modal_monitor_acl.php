<?php
// The event detail dialog checked only the global Events edit permission, so a
// user limited to some monitors got the cause and notes of any event by its id,
// alone (eid) or in a list (eids[]).
// refs GHSA-269x-6q95-gqp5
//
// Runs the real web/ajax/modals/eventdetail.php. Each case is a process of its
// own, because the dialog declares a function.
//
// Run as: php tests/php/test_eventdetail_modal_monitor_acl.php

namespace ZM {
  // Event 1 is on a monitor the user may see, event 2 is not. No other exists.
  class Event {
    private $id;
    public function __construct($id = null) { $this->id = in_array((string)$id, array('1', '2'), true) ? (int)$id : null; }
    public function Id() { return $this->id; }
    public function canEdit() { return $this->id === 1; }
  }
}

namespace {
  function canEdit($area, $mid = null) { return true; }
  function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
  function validHtmlStr($v) { return htmlspecialchars((string)$v); }
  function translate($s) { return $s; }
  function getCSRFinputHTML() { return ''; }
  function row($id) { return array('Id' => $id, 'Cause' => "cause-of-$id", 'Notes' => "notes-of-$id"); }
  function dbFetchOne($sql, $col = false, $params = null) { return row($params[0]); }
  function dbFetchAll($sql, $col = false, $params = null) { return array_map('row', $params); }

  if (isset($argv[1]) and $argv[1] === 'render') {
    $_REQUEST = json_decode($argv[2], true);
    include __DIR__.'/../../web/ajax/modals/eventdetail.php';
    exit(0);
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

  function render($request) {
    return (string)shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' render '
      .escapeshellarg(json_encode($request)).' 2>&1');
  }

  $out = render(array('eid' => '1'));
  check('an event the user may edit is shown', strpos($out, 'cause-of-1') !== false, true);
  check('its form names the event', strpos($out, 'name="markEids[]" value="1"') !== false, true);

  check("an event on a monitor the user can't see gives nothing", render(array('eid' => '2')), '');
  check('an event that does not exist gives nothing', render(array('eid' => '9')), '');

  $out = render(array('eids' => array('1', '2')));
  check('a list still shows the event the user may edit', strpos($out, 'cause-of-1') !== false, true);
  check('a list leaves the other event out', preg_match('/of-2|value="2"/', $out), 0);
  check('a list with no event the user may edit gives nothing', render(array('eids' => array('2'))), '');

  exit($failures ? 1 : 0);
}
