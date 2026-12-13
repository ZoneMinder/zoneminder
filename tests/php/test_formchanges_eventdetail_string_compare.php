<?php
/*
 * getFormChanges() and the event detail modal must compare posted text as
 * strings, so "010" vs "10" and "1e1" vs "10" are real edits. PHP's loose !=
 * compares numeric strings as numbers and drops those edits.
 *
 * This extracts getFormChanges() and scalar_values_differ() from functions.php
 * and includes the real modal, so it runs against the original code (where the
 * helper is absent) and fails on behaviour rather than fataling.
 *
 * argv[1] is the REPO root; it defaults to dirname(__DIR__, 2).
 *
 * Run: php tests/php/test_formchanges_eventdetail_string_compare.php [repo-root]
 */
namespace ZM {
  function Warning($m) {}
  class Event {
    private $id;
    public function __construct($id) { $this->id = $id; }
    public function Id() { return $this->id; }
    public function canEdit() { return true; }
  }
}

namespace {
  $root = isset($argv[1]) ? rtrim($argv[1], '/') : dirname(__DIR__, 2);

  $tests = 0;
  $failures = 0;
  function check($label, $cond) {
    global $tests, $failures;
    $tests++;
    if ($cond) { echo "  ok  - $label\n"; } else { $failures++; echo "  NOT OK - $label\n"; }
  }
  function extract_function($src, $name) {
    $sig = strpos($src, 'function '.$name.'(');
    if ($sig === false) return null;
    $start = strrpos(substr($src, 0, $sig), "\n") + 1;
    $brace = strpos($src, '{', $sig);
    $depth = 0;
    for ($i = $brace; $i < strlen($src); $i++) {
      if ($src[$i] === '{') $depth++;
      elseif ($src[$i] === '}') { $depth--; if ($depth === 0) return substr($src, $start, $i - $start + 1); }
    }
    return null;
  }

  function dbEscape($s) { return "'".str_replace("'", "''", (string)$s)."'"; }

  $fnSrc = file_get_contents($root.'/web/includes/functions.php');
  $svd = extract_function($fnSrc, 'scalar_values_differ');
  if ($svd !== null) eval($svd);

  $gfc = extract_function($fnSrc, 'getFormChanges');
  check('getFormChanges() found in functions.php', $gfc !== null);
  if ($gfc !== null) eval($gfc);

  /* ---- getFormChanges(): raw type ---- */
  $changes = getFormChanges(array('Name' => '010'), array('Name' => '10'), array('Name' => 'raw'));
  check('raw "010" edited to "10" is a change', isset($changes['Name']));

  $changes = getFormChanges(array('Name' => '1e1'), array('Name' => '10'), array('Name' => 'raw'));
  check('raw "1e1" edited to "10" is a change', isset($changes['Name']));

  /* ---- getFormChanges(): default type ---- */
  $changes = getFormChanges(array('Name' => '010'), array('Name' => '10'));
  check('default "010" edited to "10" is a change', isset($changes['Name']));
  check('default change keeps the posted text', isset($changes['Name']) && strpos($changes['Name'], "'10'") !== false);

  $changes = getFormChanges(array('Name' => '1e1'), array('Name' => '10'));
  check('default "1e1" edited to "10" is a change', isset($changes['Name']));

  /* ---- getFormChanges(): no spurious null/0/'' changes ---- */
  $changes = getFormChanges(array('Name' => null), array('Name' => ''));
  check('null old value edited to "" is not a change', !isset($changes['Name']));

  $changes = getFormChanges(array('Name' => 'same'), array('Name' => 'same'));
  check('unchanged text is not a change', !isset($changes['Name']));

  $changes = getFormChanges(array('Name' => '0'), array('Name' => '0'));
  check('unchanged "0" is not a change', !isset($changes['Name']));

  /* ---- event detail modal: differing values must not be pre-filled ---- */
  function canEdit($area) { return true; }
  function validCardinal($v) { return preg_match('/^\d+$/', (string)$v) ? (int)$v : ''; }
  function validInt($v) { return (int)$v; }
  function validHtmlStr($s) { return htmlspecialchars((string)$s); }
  function translate($s) { return $s; }
  function getCSRFinputHTML() { return ''; }
  function dbFetchOne($sql, $params = null, $values = array()) { return null; }
  function dbFetchAll($sql, $params = null, $values = array()) {
    return array(
      array('Id' => 1, 'Name' => '010', 'Cause' => '1e1', 'Notes' => 'same'),
      array('Id' => 2, 'Name' => '10', 'Cause' => '10', 'Notes' => 'same'),
    );
  }

  $_REQUEST = array('eids' => array(1, 2));
  ob_start();
  include $root.'/web/ajax/modals/eventdetail.php';
  $html = ob_get_clean();

  function modal_value($html, $name) {
    if (preg_match('/name="newEvent\['.preg_quote($name, '/').'\]" value="([^"]*)"/', $html, $m)) return $m[1];
    if (preg_match('/<textarea name="newEvent\['.preg_quote($name, '/').'\]"[^>]*>(.*?)<\/textarea>/s', $html, $m)) return $m[1];
    return null;
  }
  check('modal clears Name when "010" and "10" differ', modal_value($html, 'Name') === '');
  check('modal clears Cause when "1e1" and "10" differ', modal_value($html, 'Cause') === '');
  check('modal keeps Notes when values are equal', modal_value($html, 'Notes') === 'same');

  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
