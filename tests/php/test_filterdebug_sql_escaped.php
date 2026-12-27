<?php
// The filterdebug modal prints the SQL of a filter. The values of its terms are quoted for
// SQL, which leaves HTML as it is, and the page inserts the modal into the document. A term
// value holding markup became part of the page. The SQL is escaped for HTML when shown.
//
// Run: php tests/php/test_filterdebug_sql_escaped.php   (from the repo root)

namespace ZM {
class Filter {
  public function __construct($id = null) {}
  public function set($data) {}
  public function canView() { return true; }
  public function Id() { return 0; }
  public function sql() { return " E.Notes = '<img src=x onerror=alert(1)>'\n"; }
  public function sort_field() { return 'Id'; }
  public function sort_asc() { return 1; }
  public function limit() { return 0; }
  public function skip_locked() { return 0; }
}
}

namespace {
$dir = sys_get_temp_dir().'/zm_filterdebug_esc_'.getmypid();
mkdir($dir.'/includes', 0700, true);
file_put_contents($dir.'/includes/Filter.php', "<?php\n");
set_include_path($dir);
register_shutdown_function(function() use ($dir) { unlink("$dir/includes/Filter.php"); rmdir("$dir/includes"); rmdir($dir); });

function canView($area) { return true; }
function validInt($v) { return (int)$v; }
function validHtmlStr($s) { return htmlspecialchars($s, ENT_QUOTES); }
function translate($s) { return $s; }
function getCSRFinputHTML() { return ''; }
function dbFetchAll($sql) { $GLOBALS['explained'] = $sql; return array(); }

$_REQUEST = array('fid' => 0, 'filter' => array('Name' => 'x'));
$view = 'none';
ob_start();
include(__DIR__.'/../../web/ajax/modals/filterdebug.php');
$html = ob_get_clean();

$failures = 0;
foreach (array(
  array('the modal rendered', $view === 'none' and strpos($html, 'filterdebugModal') !== false),
  array('markup in the SQL is not part of the page', strpos($html, '<img') === false),
  array('the SQL is shown escaped', strpos($html, '&lt;img src=x onerror=alert(1)&gt;') !== false),
  array('the SQL is explained as it is', strpos($GLOBALS['explained'], "'<img src=x onerror=alert(1)>'") !== false),
) as $c) {
  if ($c[1]) echo "ok - $c[0]\n"; else { $failures++; echo "FAIL - $c[0]\n"; }
}
exit($failures ? 1 : 0);
}
