<?php
// views/js/snapshot.js.php wrote the whole snapshot object into the page:
// json_encode($snapshot) carried its loaded Events, and each event the Storage
// row cached on it by getThumbnailSrc(), whose Url can hold an s3fs key and
// secret. snapshot.js uses only snapshot.Id, snapshot.EventIds and, to enable Save
// for the snapshot's creator, snapshot.CreatedBy, so only those are written now,
// and EventIds lists the events the user can view.
// refs GHSA-qjmp-m572-hp2c
//
// Run as: php tests/php/test_snapshot_js_no_storage_secret.php

$root = $argv[1] ?? __DIR__.'/../..';
$failures = 0;
function check($name, $ok) {
  global $failures;
  if (!$ok) $failures++;
  echo ($ok ? 'ok' : 'FAIL').' - '.$name."\n";
}

function translate($s) { return $s; }
function validJsStr($s) { return addslashes($s); }
define('ZM_WEB_LIST_THUMB_WIDTH', 48);
define('ZM_WEB_LIST_THUMB_HEIGHT', 0);

class FakeStorage {
  public $Id = 1;
  public $Name = 's3';
  public $Type = 's3fs';
  public $Url = 's3fs://AKIAEXAMPLE:SECRETKEY@minio.local/bucket/events';
}
class FakeEvent {
  public $Id;
  public $Storage;
  function __construct($id) { $this->Id = $id; $this->Storage = new FakeStorage(); }
  function Id() { return $this->Id; }
}
class FakeSnapshot {
  public $Id = 5;
  public $Name = 'snap';
  public $CreatedBy = 7;
  public $EventIds = array(100, 101, 102);
  // Events() returns the viewable ones; 101 is on a monitor the user cannot view.
  public $Events;
  function __construct() { $this->Events = array(new FakeEvent(100), new FakeEvent(102)); }
  function Id() { return $this->Id; }
  function CreatedBy() { return $this->CreatedBy; }
  function EventIds() { return $this->EventIds; }
  function Events() { return $this->Events; }
}

$snapshot = new FakeSnapshot();
ob_start();
include $root.'/web/skins/classic/views/js/snapshot.js.php';
$js = ob_get_clean();

check('no storage Url in the page', strpos($js, 'Url') === false);
check('no s3fs credentials in the page', strpos($js, 'SECRETKEY') === false and strpos($js, 'AKIAEXAMPLE') === false);
check('no loaded events in the page', strpos($js, '"Events"') === false and strpos($js, '"Storage"') === false);
check('snapshot keeps its Id, creator and the viewable EventIds',
  preg_match('/var snapshot = (\{.*\});/', $js, $m) and json_decode($m[1], true) == array('Id' => 5, 'CreatedBy' => 7, 'EventIds' => array(100, 102)));

exit($failures ? 1 : 0);
