<?php
// The export view lists events that may still be recording. Their Frames,
// AlarmFrames and MaxScore are NULL then, and the table showed empty cells.
// The view has to print 0, and a real count must still print unchanged.
//
// Run as: php tests/php/test_export_null_counters.php   (from the repo root)

namespace ZM {
  function Error($m) {}
  function Warning($m) {}
  function Debug($m) {}

  class Event {
    private $row;
    public function __construct($row) { $this->row = $row; }
    private function value($key, $default = null) {
      return array_key_exists($key, $this->row) ? $this->row[$key] : $default;
    }
    public function Id() { return $this->value('Id'); }
    public function Archived() { return $this->value('Archived', 0); }
    public function Name() { return $this->value('Name', ''); }
    public function MonitorId() { return $this->value('MonitorId'); }
    public function MonitorName() { return $this->value('MonitorName', ''); }
    public function Cause() { return $this->value('Cause', ''); }
    public function Notes() { return $this->value('Notes', ''); }
    public function StartDateTime() { return $this->value('StartDateTime'); }
    public function EndDateTime() { return $this->value('EndDateTime'); }
    public function Length() { return $this->value('Length', 0); }
    public function Frames() { return $this->value('Frames'); }
    public function AlarmFrames() { return $this->value('AlarmFrames'); }
    public function TotScore() { return $this->value('TotScore', 0); }
    public function AvgScore() { return $this->value('AvgScore', 0); }
    public function MaxScore() { return $this->value('MaxScore'); }
    public function DiskSpace($new = '') { return $this->value('DiskSpace', 0); }
  }
}

namespace {
  $failures = 0;
  $passes = 0;
  function check($name, $got, $want) {
    global $failures, $passes;
    if ($got === $want) {
      $passes++;
      echo "  ok $name\n";
    } else {
      $failures++;
      echo "  FAIL $name\n";
      echo "    got:  ".var_export($got, true)."\n";
      echo "    want: ".var_export($want, true)."\n";
    }
  }

  class FakeResult {
    public $index = 0;
    public function rowCount() { return count($GLOBALS['export_rows']); }
  }
  class FakeFormatter {
    public function format($t) { return 'formatted'; }
  }
  class FakeUser {
    public function unviewableMonitorIds() { return array(); }
    public function viewableMonitorIds() { return array(1); }
  }

  function canView($area, $mid = false) { return true; }
  function canEdit($area, $mid = false) { return true; }
  function validInt($v) { return preg_replace('/[^\-\d]/', '', (string)$v); }
  function validCardinal($v) { return preg_replace('/\D/', '', (string)$v); }
  function validHtmlStr($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
  function generateConnKey() { return 1234; }
  function xhtmlHeaders($file, $title) {}
  function xhtmlFooter() {}
  function getBodyTopHTML() {}
  function getNavBarHTML() {}
  function translate($s) { return $s; }
  function makeLink($url, $label, $condition = 1, $options = '') {
    $string = '';
    if ($condition) $string .= '<a href="'.$url.'">';
    $string .= $label;
    if ($condition) $string .= '</a>';
    return $string;
  }
  function human_filesize($v) { return (string)$v; }
  function html_radio($name, $options, $value, $attrs = array(), $extra = array()) { return ''; }
  function sortHeader($field, $sep = '&amp;', $extra = '') { return '?view=export'; }
  function sortTag($field) { return ''; }
  function parseSort($save = false, $sep = '&amp;') {
    global $sortColumn, $sortOrder, $limitQuery;
    $sortColumn = 'E.StartDateTime';
    $sortOrder = 'desc';
    $limitQuery = '';
  }
  function dbQuery($sql, $values = array()) { return new FakeResult(); }
  function dbFetchNext($result, $col = false) {
    if ($result->index >= count($GLOBALS['export_rows'])) return false;
    return $GLOBALS['export_rows'][$result->index++];
  }

  define('ZM_WEB_EVENT_DISK_SPACE', 0);

  // Render the view for one event row and return the output.
  function renderExport($row) {
    global $view, $user, $dateTimeFormatter;
    $view = 'export';
    $user = new FakeUser();
    $dateTimeFormatter = new FakeFormatter();
    $_SESSION = array();
    $_REQUEST = array('view' => 'export', 'eid' => '7');
    $GLOBALS['export_rows'] = array($row);
    ob_start();
    require __DIR__.'/../../web/skins/classic/views/export.php';
    return ob_get_clean();
  }

  // The text of the three counter cells of the first event row.
  function counterCells($html) {
    $out = array();
    foreach (array('colFrames', 'colAlarmFrames', 'colMaxScore') as $class) {
      if (!preg_match('/<td class="'.$class.'">(.*?)<\/td>/s', $html, $m)) return null;
      $out[$class] = trim(strip_tags($m[1]));
    }
    return $out;
  }

  $base = array(
    'Id' => 7, 'Archived' => 0, 'Name' => 'Event 7', 'MonitorId' => 1,
    'MonitorName' => 'Front', 'Cause' => 'Motion', 'Notes' => '',
    'StartDateTime' => '2026-01-01 00:00:00', 'EndDateTime' => null,
    'Length' => 0, 'TotScore' => 0, 'AvgScore' => 0, 'DiskSpace' => null,
  );

  $fresh = counterCells(renderExport($base + array(
    'Frames' => null, 'AlarmFrames' => null, 'MaxScore' => null)));
  check('NULL Frames is shown as 0', $fresh['colFrames'], '0');
  check('NULL AlarmFrames is shown as 0', $fresh['colAlarmFrames'], '0');
  check('NULL MaxScore is shown as 0', $fresh['colMaxScore'], '0');

  $done = counterCells(renderExport($base + array(
    'Frames' => 12, 'AlarmFrames' => 3, 'MaxScore' => 40)));
  check('a real Frames count is kept', $done['colFrames'], '12');
  check('a real AlarmFrames count is kept', $done['colAlarmFrames'], '3');
  check('a real MaxScore is kept', $done['colMaxScore'], '40');

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
