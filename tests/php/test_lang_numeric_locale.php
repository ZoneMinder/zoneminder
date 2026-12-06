<?php
// web/lang/ro_ro.php calls setlocale() when it is included. setlocale(LC_ALL, 'ro_RO')
// also sets LC_NUMERIC, so PHP formats floats with a comma decimal for the rest of the
// request: sprintf('%f', 0.123456) is "0,123456". Code that writes YOLO training labels
// with sprintf('%f') and reads them back with floatval() then gets 0 for every coordinate,
// and ffmpeg rejects an -r or -ss value like "25,00" or "12,345678". A language file only
// needs LC_CTYPE and LC_TIME; LC_NUMERIC must stay C.
//
// Run: php tests/php/test_lang_numeric_locale.php <web root>
$root = $argv[1] ?? dirname(__DIR__, 2).'/web';

function active_setlocale_categories($file) {
  $categories = array();
  $tokens = token_get_all(file_get_contents($file));
  $n = count($tokens);
  for ($i = 0; $i < $n; $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || strtolower($tokens[$i][1]) !== 'setlocale') continue;
    $j = $i + 1;
    while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) $j++;
    if ($j >= $n || $tokens[$j] !== '(') continue;
    $j++;
    while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) $j++;
    if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) $categories[] = $tokens[$j][1];
  }
  return $categories;
}

$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? 'ok' : 'FAIL')." - $msg\n"; if (!$ok) $fail++; }

$file = $root.'/lang/ro_ro.php';
check(file_exists($file), 'ro_ro.php exists');
$categories = active_setlocale_categories($file);
$bad = array_diff($categories, array('LC_CTYPE', 'LC_TIME'));
check(!$bad, 'ro_ro.php does not set numeric locale categories ('.implode(', ', $categories).')');
check((bool)array_intersect($categories, array('LC_CTYPE', 'LC_TIME')),
  'ro_ro.php still sets the character and time locale');

$before = setlocale(LC_NUMERIC, 0);
ob_start();
include $file;
ob_end_clean();
$after = setlocale(LC_NUMERIC, 0);
check($after === $before, "ro_ro.php leaves LC_NUMERIC at $before (got $after)");
check(strpos(sprintf('%.6f', 0.123456), ',') === false, 'a float formats with a dot after ro_ro.php');

echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
