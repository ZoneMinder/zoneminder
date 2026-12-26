<?php
// A web/lang file named for its country (dk_dk, se_se, ba_ba, no_nb, es_la, big5_big5) is not a locale ICU or
// bootstrap-table know under that name: the language lists showed "Dk (Denmark)", Bashkir and Northern Sami,
// and the tables of a Danish, Swedish or Norwegian user fell back to English.
// Run: php tests/php/test_language_locale.php <web root>
$root = $argv[1] ?? dirname(__DIR__, 2).'/web';
$src = file_get_contents($root.'/includes/functions.php');
foreach (array('langLocale', 'getLanguages', 'i18n') as $fn) {
  if (!preg_match('/^function '.$fn.'\(\$?\w*\) ?\{.*?^\}/ms', $src, $m)) {
    if ($fn === 'langLocale') { function langLocale($lang) { return $lang; } continue; } // every code is its own locale
    fwrite(STDERR, "FAIL: cannot find $fn()\n");
    exit(1);
  }
  eval($m[0]);
}
chdir($root);
define('ZM_LANG_DEFAULT', 'en_gb');
if (!function_exists('mb_ucfirst')) {
  function mb_ucfirst($s) { return mb_strtoupper(mb_substr($s, 0, 1)).mb_substr($s, 1); }
}
function translate($k) { return $k; }
class FakeUser { function __construct($l) { $this->l = $l; } function Language() { return $this->l; } }

$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? 'ok' : 'FAIL').' - '.$msg."\n"; if (!$ok) $fail++; }

$expect = array(
  'dk_dk' => 'da-DK', 'no_nb' => 'nb-NO', 'se_se' => 'sv-SE', 'ba_ba' => 'bs-BA', 'big5_big5' => 'zh-TW',
  'es_la' => 'es-419', 'de_de' => 'de-DE', 'en_gb' => 'en-GB', 'zh_cn' => 'zh-CN', 'es_es' => 'es-ES',
);
foreach ($expect as $lang => $tag) {
  $user = new FakeUser($lang);
  check(i18n() === $tag, "table locale of $lang is $tag, got ".i18n());
}
$user = null;
check(i18n() === 'en-GB', 'no user: the system language en_gb gives en-GB');

$tableLocales = array();
foreach (glob($root.'/skins/classic/assets/bootstrap-table-1.28.0/locale/bootstrap-table-*.js') as $f) {
  if (substr($f, -7) !== '.min.js') $tableLocales[] = substr(basename($f, '.js'), strlen('bootstrap-table-'));
}
foreach (array('dk_dk', 'no_nb', 'se_se', 'big5_big5') as $lang) {
  $user = new FakeUser($lang);
  check(in_array(i18n(), $tableLocales, true), "bootstrap-table has a locale for $lang (".i18n().')');
}

$langs = getLanguages();
check(count($langs) === count(glob($root.'/lang/*_*.php')), 'every lang file is listed');
check(count(array_unique($langs)) === count($langs), 'no two languages share a label');
if (!class_exists('Locale')) {
  echo "skip - intl is not installed, language labels not checked\n";
} else {
  foreach ($langs as $lang => $label) {
    $locale = langLocale($lang);
    $name = mb_ucfirst(Locale::getDisplayName($locale, $locale));
    check(strpos($label, $name) === 0, "$lang is labelled $name, got $label");
    if (langLocale($lang) === $lang) check($label === $name, "$lang keeps the label $name, got $label");
  }
  check(strpos($langs['dk_dk'], 'Dansk') === 0, 'dk_dk is Danish: '.$langs['dk_dk']);
  check(strpos($langs['se_se'], 'Svenska') === 0, 'se_se is Swedish: '.$langs['se_se']);
  check(strpos($langs['ba_ba'], 'Bosanski') === 0, 'ba_ba is Bosnian: '.$langs['ba_ba']);
  check(strpos($langs['no_nb'], 'Norsk bokm') === 0, 'no_nb is Norwegian Bokmal: '.$langs['no_nb']);
  check(strpos($langs['es_la'], 'Latino') !== false, 'es_la is Latin American Spanish: '.$langs['es_la']);
  check($langs['de_de'] === 'Deutsch (Deutschland)', 'de_de is unchanged: '.$langs['de_de']);
  check($langs['zh_tw'] !== $langs['big5_big5'], 'zh_tw and big5_big5 differ');
}

echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
