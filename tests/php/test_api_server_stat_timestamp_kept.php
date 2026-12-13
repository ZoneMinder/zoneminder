<?php
// Server_Stats.TimeStamp is ON UPDATE CURRENT_TIMESTAMP. An API edit that did not name TimeStamp
// moved the row to now, so an old row was never pruned and Server::ReadStats() read it as current.
// ServerStat::beforeSave() now writes the stored value back when an edit leaves it out.
// The method is taken from the source and run against a stand-in for the Cake model.
// Run as: php tests/php/test_api_server_stat_timestamp_kept.php [repo root]
$root = isset($argv[1]) ? $argv[1] : __DIR__.'/../..';
$failures = 0;
function check($name, $got, $want) {
  global $failures;
  if ($got === $want) echo "ok - $name\n";
  else { $failures++; echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$source = file_get_contents($root.'/web/api/app/Model/ServerStat.php');
$start = strpos($source, 'public function beforeSave(');
// Without the method the model keeps Cake's default, which changes nothing.
$method = 'public function beforeSave($options = array()) { return true; }';
if ($start !== false) {
  $depth = 0;
  for ($i = strpos($source, '{', $start); $i < strlen($source); $i++) {
    if ($source[$i] == '{') $depth++;
    else if ($source[$i] == '}' && --$depth == 0) break;
  }
  $method = substr($source, $start, $i - $start + 1);
}
eval('class FakeServerStat { public $alias = "ServerStat", $primaryKey = "Id", $id = false, $data = array(), $finds = 0;
  public $stored = array("ServerStat" => array("TimeStamp" => "2020-01-01 00:00:00"));
  function find($type, $options = array()) { $this->finds++; return $this->stored; }
  '.$method.' }');

function save($id, $data, $stored = null) {
  $m = new FakeServerStat();
  $m->id = $id;
  $m->data = $data;
  if ($stored !== null) $m->stored = $stored;
  $result = $m->beforeSave();
  return array($result, $m->data, $m->finds);
}

list($ok, $data) = save(7, array('ServerStat' => array('CpuLoad' => 5)));
check('an edit without TimeStamp keeps the stored one', $data['ServerStat'], array('CpuLoad' => 5, 'TimeStamp' => '2020-01-01 00:00:00'));
check('beforeSave lets the save go on', $ok, true);

list($ok, $data) = save(7, array('ServerStat' => array('CpuLoad' => 5, 'TimeStamp' => null)));
check('a null TimeStamp is replaced by the stored one', $data['ServerStat']['TimeStamp'], '2020-01-01 00:00:00');

list($ok, $data, $finds) = save(7, array('ServerStat' => array('CpuLoad' => 5, 'TimeStamp' => '2021-02-03 04:05:06')));
check('a TimeStamp in the edit is kept as sent', $data['ServerStat']['TimeStamp'], '2021-02-03 04:05:06');
check('and the row is not read', $finds, 0);

list($ok, $data, $finds) = save(false, array('ServerStat' => array('CpuLoad' => 5)));
check('an add leaves TimeStamp to the column default', isset($data['ServerStat']['TimeStamp']), false);
check('and does not read a row', $finds, 0);

list($ok, $data) = save(7, array('ServerStat' => array('CpuLoad' => 5)), array());
check('a row that is not found is left alone', isset($data['ServerStat']['TimeStamp']), false);

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
