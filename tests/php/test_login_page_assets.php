<?php
// The login page is often the first page fetched, over a link that may be slow. It takes its icons from
// fonts/material-icons-login.woff2 instead of the full fonts, and only prefetches the fonts, scripts and
// styles it doesn't use, at the URLs the next page loads them from.
// Run: php tests/php/test_login_page_assets.php [web root]
$root = realpath($argv[1] ?? dirname(__DIR__, 2).'/web');
$fail = 0;
function check($ok, $msg) { global $fail; echo ($ok ? 'ok: ' : 'FAIL: ').$msg."\n"; if (!$ok) $fail++; }

// Load the real functions under test.
$lib = file_get_contents($root.'/includes/functions.php');
$skinSrc = file_get_contents($root.'/skins/classic/includes/functions.php');
foreach ([[$lib, 'langLocale'], [$lib, 'i18n'], [$skinSrc, 'output_link_if_exists'], [$skinSrc, 'output_script'],
          [$skinSrc, 'output_script_if_exists'], [$skinSrc, 'output_cache_busted_stylesheet_links'],
          [$skinSrc, 'bootstrapTableLocaleFile'], [$skinSrc, 'xhtmlHeadersStart'], [$skinSrc, 'xhtmlFooter'],
          [$skinSrc, 'buildSidebarMenu'], [$skinSrc, 'getSidebarTopHTML']] as [$src, $fn]) {
  // xhtmlHeadersStart() has a } at the start of a line inside it, and ends with a comment saying so
  $end = $fn === 'xhtmlHeadersStart' ? '^\} \/\/ end function '.$fn : '^\}';
  if (!preg_match('/^function '.$fn.'\(.*?'.$end.'/ms', $src, $m)) { echo "FAIL: cannot find $fn()\n"; exit(1); }
  eval($m[0]);
}
// getSkinFile as in the web includes, but no skin PHP, which would need the whole web interface
function getSkinFile($file) {
  global $skinBase;
  if (str_ends_with($file, '.php')) return false;
  $found = false;
  foreach ($skinBase as $s) { if (file_exists('skins/'.$s.'/'.$file)) $found = 'skins/'.$s.'/'.$file; }
  return $found;
}
function cache_bust($f) { return 'cache/'.str_replace('/', '_', $f); }
function validHtmlStr($s) { return htmlspecialchars($s, ENT_QUOTES); }
function getSidebarBottomHTML() {}
// The parts of the left navbar that show no icon to someone who isn't logged in
function translate($s) { return $s; }
function runtimeStatus() { return ''; }
function getAccountCircleHTML() { return ''; }
function getStatusBtnHTML() { return ''; }
function getZMVersionHTML() { return ''; }
eval('namespace ZM { function Error($m) {} function Warning($m) {} }');
define('ZM_WEB_TITLE_PREFIX', 'ZM');
define('ZM_LANG_DEFAULT', 'en_gb');
define('ZM_HOME_ABOUT', true);
chdir($root);
$skinBase = ['classic'];
$skin = 'classic'; $css = 'base'; $cspNonce = 'n'; $navbar_type = 'normal'; $user = null;

function page($view) {
  global $basename;
  $basename = $view;
  ob_start();
  xhtmlHeadersStart("skins/classic/views/$view.php", 'Title');
  xhtmlFooter();
  return ob_get_clean();
}
// URLs by how the page fetches them
function fetched($html) {
  $got = ['script' => [], 'stylesheet' => [], 'preload' => [], 'prefetch' => []];
  preg_match_all('/<script[^>]* src="([^"]+)"/', $html, $m);
  $got['script'] = $m[1];
  preg_match_all('/<link rel="([a-z ]+)" href="([^"]+)"/', $html, $m, PREG_SET_ORDER);
  foreach ($m as [, $rel, $href]) {
    $rel = explode(' ', $rel)[0];
    if (isset($got[$rel])) $got[$rel][] = $href;
  }
  return $got;
}

$login = page('login');
$console = page('console');
$l = fetched($login);
$c = fetched($console);

echo "the login page\n";
check($l['preload'] === [], 'preloads no font');
check(str_contains($login, 'url("fonts/material-icons-login.woff2")') && file_exists('fonts/material-icons-login.woff2'),
  'takes its icons from fonts/material-icons-login.woff2');
check(str_contains($login, 'new FontFaceObserver("Material Icons Login"') &&
  str_contains($login, 'font-family: "Material Icons Login"; font-style') &&
  str_contains($login, '.material-icons {font-family: "Material Icons Login";}'),
  'under a family of its own, so the full font is never loaded for it');
foreach (['jquery.min.js', 'bootstrap-4.5.0.min.js', 'auth-helpers.js', 'Server.js', 'luxon', 'views_js_login.js',
          'skin.js'] as $needed) {
  check(count(preg_grep('#'.preg_quote($needed, '#').'#', $l['script'])) === 1, "loads $needed");
}
foreach (['jquery-ui.min.js', 'bootstrap-table.min.js', 'chosen.jquery.js', 'nouislider.min.js'] as $skipped) {
  check(!preg_grep('#'.preg_quote($skipped, '#').'#', $l['script']), "does not load $skipped");
}
check(!preg_grep('#font-awesome|bootstrap-table|chosen|jquery-ui#', $l['stylesheet']), 'does not load the widget styles');

echo "what it leaves out, it prefetches at the URLs the next page uses\n";
$left = array_merge(array_diff($c['script'], $l['script']), array_diff($c['stylesheet'], $l['stylesheet']), $c['preload']);
$left = array_values(preg_grep('#views_#', $left, PREG_GREP_INVERT)); // each view's own script and styles
check(count($left) > 15, count($left).' files left out');
foreach ($left as $url) check(in_array($url, $l['prefetch']), "prefetches $url");
check(count($l['prefetch']) === count($left), 'prefetches nothing else');

echo "other pages\n";
check($c['prefetch'] === [], 'console prefetches nothing');
check($c['preload'] === ['fonts/material-icons.woff2', 'fonts/fontawesome-webfont.woff2?v=4.7.0'], 'console preloads the full fonts');
check(str_contains($console, 'new FontFaceObserver("Material Icons"') && !str_contains($console, 'material-icons-login'),
  'console uses the full Material Icons font');

echo "the login page's icons are in its font\n";
// The names the font was made with, from the pyftsubset command beside the code that loads it
check(preg_match('/pyftsubset material-icons\.woff2 .*?--text="([a-z_0-9\s\/]+)"/s', $skinSrc, $m) === 1,
  'finds the pyftsubset command');
$inFont = preg_split('/[\s\/]+/', $m[1] ?? '', -1, PREG_SPLIT_NO_EMPTY);
function icons($html) {
  // An attribute may hold a PHP block, whose closing > doesn't end the HTML tag
  preg_match_all('/class="[^"]*\bmaterial-icons\b[^"]*"(?:<\?php.*?\?>|[^<>])*>([a-z_0-9]+)</s', $html, $m);
  return $m[1];
}
$user = null;
ob_start();
getSidebarTopHTML();
$leftNavbar = ob_get_clean();
$used = array_unique(array_merge(
  icons(file_get_contents('skins/classic/views/login.php') . file_get_contents('includes/views/login_content.php')),
  ['visibility_off'], // toggle_password_visibility() in skin.js swaps to it
  icons($leftNavbar)));
check(count($used) >= 10, 'the login page and its left navbar use '.implode(' ', $used));
foreach ($used as $icon) check(in_array($icon, $inFont), "$icon is in material-icons-login.woff2");

exit($fail ? 1 : 0);
