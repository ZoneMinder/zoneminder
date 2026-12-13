<?php
// Filter::tree() builds the timeline's filter expression. For a DiskPercent or
// DiskBlocks term it asks getDiskPercent()/getDiskBlocks() for the storage
// area's figure, and those take a filesystem path, not the Storage object.
// Passing the object made PHP 8 throw a TypeError, so the timeline failed
// instead of opening the filtered events.
//
// Run as: php tests/php/test_filter_tree_disk_path.php

namespace ZM;

if (!defined('STRF_FMT_DATETIME_DB')) define('STRF_FMT_DATETIME_DB', 'Y-m-d H:i:s');
if (!defined('ZM_SERVER_ID')) define('ZM_SERVER_ID', 1);

function translate($s) { return $s; }
function dbEscape($s) { return "'".addslashes($s)."'"; }
function Warning($s) { /* noop */ }
function Error($s)   { /* noop */ }
function Info($s)    { /* noop */ }
function Debug($s)   { /* noop */ }
function Fatal($s)   { throw new \RuntimeException($s); }
function jsonEncode($v) { return json_encode($v); }
function jsonDecode($v) { return json_decode($v, true); }

// getDiskPercent() and getDiskBlocks() in web/includes/functions.php end up in
// disk_total_space()/escapeshellarg(), which only accept a string. These stubs
// keep that requirement and record the path so the test can tell the object
// apart from the storage's Path().
function getDiskPercent($path = null) {
  if (!is_string($path)) throw new \TypeError('getDiskPercent() expects a path string');
  $GLOBALS['disk_percent_path'] = $path;
  return 42;
}
function getDiskBlocks($path = null) {
  if (!is_string($path)) throw new \TypeError('getDiskBlocks() expects a path string');
  $GLOBALS['disk_blocks_path'] = $path;
  return 12345;
}

class Storage {
  public $Id;
  public function __construct($IdOrRow = null) {
    $this->Id = is_array($IdOrRow) ? ($IdOrRow['Id'] ?? null) : $IdOrRow;
  }
  public function Id() { return $this->Id; }
  public function Path($new = null) {
    if ($new) $this->path = $new;
    return $this->path ?? '/tmp/zm-fake-storage-area';
  }
}

// database.php and Monitor.php need a database; empty stubs keep Filter.php
// loadable in a plain CLI test.
$stubdir = __DIR__.'/.stubs_filter_tree_disk_'.getmypid();
@mkdir($stubdir, 0700, true);
foreach (array('database.php', 'Monitor.php') as $stub) {
  file_put_contents($stubdir.'/'.$stub, "<?php\n");
}
set_include_path($stubdir.PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

require_once __DIR__.'/../../web/includes/Filter.php';

register_shutdown_function(function() use ($stubdir) {
  foreach (array('database.php', 'Monitor.php') as $stub) @unlink($stubdir.'/'.$stub);
  @rmdir($stubdir);
});

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "ok - $name\n";
  } else {
    $failures++;
    echo "FAIL - $name (got ".var_export($got, true).", want ".var_export($want, true).")\n";
  }
}

function find_attr($node, $attr) {
  if (!is_array($node)) return null;
  if (isset($node['data'])
    and ($node['data']['type'] ?? '') === 'attr'
    and ($node['data']['value'] ?? '') === $attr) {
    return $node['data']['sqlValue'] ?? null;
  }
  foreach (array('left', 'right') as $side) {
    if (isset($node[$side])) {
      $found = find_attr($node[$side], $attr);
      if ($found !== null) return $found;
    }
  }
  return null;
}

function tree_for($attr) {
  $filter = new Filter();
  $filter->Query(array('terms' => array(
    array('attr' => 'StorageId', 'op' => '=', 'val' => '7'),
    array('cnj' => 'and', 'attr' => $attr, 'op' => '>=', 'val' => '95'),
  )));
  try {
    return array($filter->tree(), null);
  } catch (\Throwable $e) {
    return array(null, $e);
  }
}

$GLOBALS['disk_percent_path'] = $GLOBALS['disk_blocks_path'] = null;

list($tree, $error) = tree_for('DiskPercent');
check('DiskPercent term does not throw', $error, null);
check('DiskPercent is read from the storage Path', $GLOBALS['disk_percent_path'], '/tmp/zm-fake-storage-area');
check('DiskPercent tree keeps the area figure', find_attr($tree, 'DiskPercent'), 42);

list($tree, $error) = tree_for('DiskBlocks');
check('DiskBlocks term does not throw', $error, null);
check('DiskBlocks is read from the storage Path', $GLOBALS['disk_blocks_path'], '/tmp/zm-fake-storage-area');
check('DiskBlocks tree keeps the area figure', find_attr($tree, 'DiskBlocks'), 12345);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
