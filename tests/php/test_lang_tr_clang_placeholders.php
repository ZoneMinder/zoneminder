<?php
// Every $CLANG template in tr_tr.php must take the same sprintf arguments as
// en_gb.php. The Turkish file used '%1 $s' with a space before the '$', which
// PHP rejects with "Unknown format specifier", so sprintf() calls such as the
// logout view showed nothing or raised a ValueError.
// Run: php tests/php/test_lang_tr_clang_placeholders.php

$root = dirname(__DIR__, 2);

function load_clang($file) {
  // Both language files define the same zmVlang() helpers, so including both
  // in one process is a fatal redeclaration. Read just the CLANG array.
  $source = file_get_contents($file);
  if (!preg_match('/\$CLANG\s*=\s*array\((.*?)^\);/ms', $source, $match)) {
    fwrite(STDERR, "FAIL: cannot find \$CLANG in $file\n");
    exit(1);
  }
  return eval('return array('.$match[1].');');
}

function clang_placeholders($format) {
  preg_match_all('/%(?:(\d+)\$)?[-+ 0]*\d*(?:\.\d+)?([bcdeEfFgGosuxX])/', $format, $matches, PREG_SET_ORDER);
  $found = array();
  $auto = 1;
  foreach ($matches as $match) {
    $position = $match[1] === '' ? $auto++ : (int)$match[1];
    $found[$position] = $match[2];
  }
  ksort($found);
  return $found;
}

function clang_args($placeholders) {
  if (!$placeholders) return array();
  $args = array();
  for ($position = 1; $position <= max(array_keys($placeholders)); $position++) {
    $specifier = $placeholders[$position] ?? 's';
    if (strpos('diu', $specifier) !== false) {
      $args[] = 100 + $position;
    } else if (strpos('eEfFgG', $specifier) !== false) {
      $args[] = 1.5 * $position;
    } else if ($specifier === 'c') {
      $args[] = 65 + $position;
    } else {
      $args[] = 'ARG'.$position;
    }
  }
  return $args;
}

function clang_describe($placeholders) {
  $parts = array();
  foreach ($placeholders as $position => $specifier) {
    $parts[] = '%'.$position.'$'.$specifier;
  }
  return $parts ? implode(' ', $parts) : 'no arguments';
}

$fail = 0;
function check($ok, $message) {
  global $fail;
  echo ($ok ? 'ok' : 'FAIL').' - '.$message."\n";
  if (!$ok) $fail++;
}

$en = load_clang($root.'/web/lang/en_gb.php');
$tr = load_clang($root.'/web/lang/tr_tr.php');

foreach ($tr as $key => $format) {
  check(isset($en[$key]), "$key exists in en_gb.php");
  if (!isset($en[$key])) continue;

  $want = clang_placeholders($en[$key]);
  $got = clang_placeholders($format);
  check($want === $got, "$key takes ".clang_describe($want).', got '.clang_describe($got));

  $args = clang_args($want);
  $values = array_map('strval', $args);
  set_error_handler(function ($number, $message) {
    throw new ErrorException($message, 0, $number);
  });
  try {
    $output = sprintf($format, ...$args);
  } catch (Throwable $error) {
    $output = null;
    check(false, "$key sprintf failed: ".$error->getMessage().' in '.var_export($format, true));
  } finally {
    restore_error_handler();
  }
  if ($output !== null) {
    foreach ($values as $value) {
      check(strpos($output, $value) !== false, "$key output contains $value: ".var_export($output, true));
    }
  }
}

echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
