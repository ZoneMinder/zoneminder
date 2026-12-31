<?php
// The Classic footer loaded the Bootstrap Table bundle that registers every locale on every page.
// It now loads only the locale file of the language the page is translated into (the one i18n()
// puts in data-locale). English and languages with no vendor file keep the core English strings.
// Run: php tests/php/test_footer_table_locale.php [web root]
$root = realpath($argv[1] ?? dirname(__DIR__, 2).'/web');
$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? 'ok: ' : 'FAIL: ').$msg."\n"; if (!$ok) $fail++; }

// Load the real functions under test.
$lib = file_get_contents($root.'/includes/functions.php');
$skinSrc = file_get_contents($root.'/skins/classic/includes/functions.php');
foreach ([[$lib, 'langLocale'], [$lib, 'i18n'], [$skinSrc, 'output_script'], [$skinSrc, 'output_script_if_exists'],
          [$skinSrc, 'bootstrapTableLocaleFile'], [$skinSrc, 'xhtmlFooter']] as [$src, $fn]) {
  if (!preg_match('/^function '.$fn.'\(.*?^\}/ms', $src, $m)) {
    if ($fn === 'bootstrapTableLocaleFile') continue; // absent before the fix
    echo "FAIL: cannot find $fn()\n"; exit(1);
  }
  eval($m[0]);
}
// getSkinFile as in the web includes, relative to the web root.
function detaintPath($p) { return $p; }
function getSkinFile($file) {
  global $skinBase;
  $found = false;
  foreach ($skinBase as $s) { if (file_exists('skins/'.$s.'/'.$file)) $found = 'skins/'.$s.'/'.$file; }
  return $found;
}
function cache_bust($f) { return $f; }
function getSidebarBottomHTML() {}
namespace_stubs();
function namespace_stubs() { eval('namespace ZM { function Error($m) {} }'); }
define('ZM_LANG_DEFAULT', 'en_gb');
class FakeUser { function __construct($l) { $this->l = $l; } function Language() { return $this->l; } }

// A throwaway web root that holds only the real assets, so no skin PHP gets required.
$tmp = sys_get_temp_dir().'/zm_footer_locale_'.getmypid();
mkdir($tmp.'/skins/t', 0777, true);
symlink($root.'/skins/classic/assets', $tmp.'/skins/t/assets');
symlink($root.'/lang', $tmp.'/lang');
register_shutdown_function(function() use ($tmp) { system('rm -rf '.escapeshellarg($tmp)); });
chdir($tmp);
$skinBase = ['t'];
$skin = 't'; $css = 'x'; $cspNonce = 'n'; $view = 'console'; $basename = 'console'; $navbar_type = 'top';

// The script files the footer asks the browser to load for a user language.
function footerScripts($lang) {
  global $user;
  $user = $lang === null ? null : new FakeUser($lang);
  ob_start();
  xhtmlFooter();
  $html = ob_get_clean();
  preg_match_all('/<script src="([^"]+)"/', $html, $m);
  return array_values(array_filter($m[1], function($s) { return (strpos($s, 'bootstrap-table-') !== false || strpos($s, 'bootstrap-table.min.js') !== false) && strpos($s, 'extensions/') === false; }));
}
function bytes($files) { $n = 0; foreach ($files as $f) $n += filesize($f); return $n; }

$all = 'skins/t/assets/bootstrap-table/bootstrap-table-locale-all.min.js';
$core = 'skins/t/assets/bootstrap-table/bootstrap-table.min.js';

// German page: the bundle of all locales must not be requested; only the German file is.
$de = footerScripts('de_de');
check(!in_array($all, $de), 'German page does not load the all-locales bundle');
check(in_array('skins/t/assets/bootstrap-table/locale/bootstrap-table-de-DE.min.js', $de), 'German page loads the de-DE locale file');
check(count($de) === 2 && $de[0] === $core && strpos($de[1], '/locale/') !== false, 'German page loads core then one locale file');
// Alias codes map through langLocale().
check(in_array('skins/t/assets/bootstrap-table/locale/bootstrap-table-da-DK.min.js', footerScripts('dk_dk')), 'dk_dk loads da-DK');
check(in_array('skins/t/assets/bootstrap-table/locale/bootstrap-table-zh-TW.min.js', footerScripts('big5_big5')), 'big5_big5 loads zh-TW');
check(in_array('skins/t/assets/bootstrap-table/locale/bootstrap-table-es-ES.min.js', footerScripts('es_la')), 'es_la falls back to the es-ES file the bundle used for "es"');
// English and unmatched languages: core English only, no locale file.
foreach ([null, 'en_gb', 'en_us', 'ba_ba', 'default'] as $l) {
  $s = footerScripts($l);
  check($s === [$core], 'English behaviour (core only) for '.var_export($l, true));
}
// The footer still resets the table defaults to English.
$user = new FakeUser('de_de'); ob_start(); xhtmlFooter(); $html = ob_get_clean();
check(strpos($html, "locales['en-US']") !== false, 'footer still restores English defaults');

// Every language file maps to a real vendor locale file or to English, and the locale file
// registers the key the page asks for (exact, or the bare language the table falls back to).
foreach (glob($root.'/lang/*.php') as $f) {
  $code = basename($f, '.php');
  if ($code === 'updateLangs') continue;
  $s = footerScripts($code);
  if ($s === [$core]) { check(true, "$code maps to English"); continue; }
  $ok = count($s) === 2 && file_exists($s[1]);
  $tag = i18n_for($code);
  $ok = $ok && preg_match('/bootstrap-table-([A-Za-z-]+)\.min\.js$/', $s[1], $mm)
    && ($mm[1] === $tag || strtolower(explode('-', $tag)[0]) === strtolower(explode('-', $mm[1])[0]));
  check($ok, "$code maps to ".($s[1] ?? '?'));
}
function i18n_for($code) { global $user; $user = new FakeUser($code); return i18n(); }

// Bytes the footer asks the browser to load for the table scripts on a German page.
echo 'German page table-locale bytes: '.bytes(array_diff($de, [$core]))."\n";
exit($fail ? 1 : 0);
