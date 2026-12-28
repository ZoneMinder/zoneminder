<?php
// web/lang/ro_ro.php calls setlocale() when it is included. setlocale(LC_ALL, 'ro_RO')
// also sets LC_NUMERIC, so PHP formats floats with a comma decimal for the rest of the
// request: sprintf('%f', 0.123456) is "0,123456". Code that writes YOLO training labels
// with sprintf('%f') and reads them back with floatval() then gets 0 for every coordinate,
// and ffmpeg rejects an -r or -ss value like "25,00" or "12,345678". A language file does not
// need to set a locale at all, so none does.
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

// Every language file: a global setlocale() in one of them is run for every user of that language,
// and nothing in the web code reads it. Dates are formatted with IntlDateFormatter and
// ZM_LOCALE_DEFAULT, and the one strftime() left in use has a numeric format.
foreach (glob($root.'/lang/*.php') as $file) {
  if (basename($file) === 'updateLangs.php') continue;
  $categories = active_setlocale_categories($file);
  check(!$categories, basename($file).' does not call setlocale ('.implode(', ', $categories).')');
}

// Loading the files that used to set a locale leaves LC_NUMERIC at C. Each runs in its own
// process because every language file declares the same functions.
foreach (array('ro_ro', 'zh_cn', 'he_il', 'big5_big5') as $lang) {
  $file = $root.'/lang/'.$lang.'.php';
  check(file_exists($file), "$lang.php exists");
  $code = 'ob_start(); include '.var_export($file, true).'; ob_end_clean(); echo setlocale(LC_NUMERIC, 0), "|", sprintf("%.6f", 0.123456);';
  $out = trim((string)shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code).' 2>/dev/null'));
  check($out === 'C|0.123456', "$lang.php leaves the numeric locale at C and floats with a dot (got $out)");
}

echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
