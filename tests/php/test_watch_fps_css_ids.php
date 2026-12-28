<?php
// The status block in getMonitorStateHTML() renders per-monitor ids such as
// #viewingFPSValue7, but watch.css sized the shared #viewingFPSValue. The rules
// therefore matched nothing: the FPS values were not right-aligned and the line
// shifted sideways each time a value grew from one digit to two.
//
// Run: php tests/php/test_watch_fps_css_ids.php   (from the repo root)

$root = realpath(__DIR__.'/../..');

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

$monitorPhp = file_get_contents($root.'/web/includes/Monitor.php');
$start = strpos($monitorPhp, 'function getMonitorStateHTML()');
$end = strpos($monitorPhp, 'function getStreamHTML', $start);
$stateHtml = substr($monitorPhp, $start, $end - $start);

// Turn the PHP id template id="viewingFPS'.$this->Id().'" into the id the
// browser sees for monitor 7.
$elements = array();
preg_match_all('/<span((?:->|[^>])*)>/', $stateHtml, $tags);
foreach ($tags[1] as $attrs) {
  if (!preg_match('/id="([^"]+)"/', $attrs, $idMatch)) continue;
  $id = str_replace('\'.$this->Id().\'', '7', $idMatch[1]);
  $classes = array();
  if (preg_match('/class="([^"]+)"/', $attrs, $classMatch)) {
    $classes = preg_split('/\s+/', trim($classMatch[1]));
  }
  $elements[] = array('id' => $id, 'classes' => $classes);
}

// Minimal watch.css parser: selector list plus declarations. Later rules win.
$css = file_get_contents($root.'/web/skins/classic/css/base/views/watch.css');
$css = preg_replace('!/\*.*?\*/!s', '', $css);
$rules = array();
preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
foreach ($blocks as $block) {
  $decls = array();
  foreach (explode(';', $block[2]) as $decl) {
    if (strpos($decl, ':') === false) continue;
    list($prop, $value) = explode(':', $decl, 2);
    $decls[trim($prop)] = trim($value);
  }
  foreach (explode(',', $block[1]) as $selector) {
    $rules[] = array('selector' => trim($selector), 'decls' => $decls);
  }
}

function selector_matches($selector, $element) {
  if (preg_match('/^#([\w-]+)$/', $selector, $m)) {
    return $element['id'] === $m[1];
  }
  if (preg_match('/^\.([\w-]+)$/', $selector, $m)) {
    return in_array($m[1], $element['classes'], true);
  }
  if (preg_match('/^\[id\^="([^"]*)"\]$/', $selector, $m)) {
    return strpos($element['id'], $m[1]) === 0;
  }
  return false;
}

function style_of($id, $elements, $rules) {
  $element = null;
  foreach ($elements as $candidate) {
    if ($candidate['id'] === $id) $element = $candidate;
  }
  if (!$element) return null;
  $style = array();
  foreach ($rules as $rule) {
    if (selector_matches($rule['selector'], $element)) {
      $style = array_merge($style, $rule['decls']);
    }
  }
  return $style;
}

foreach (array('viewingFPS7', 'captureFPS7', 'analysisFPS7') as $id) {
  $style = style_of($id, $elements, $rules);
  check("$id exists in the status markup", $style !== null, true);
  check("$id is inline-block", isset($style['display']) ? $style['display'] : null, 'inline-block');
}

foreach (array('stateValue7', 'viewingFPSValue7', 'captureFPSValue7', 'analysisFPSValue7') as $id) {
  $style = style_of($id, $elements, $rules);
  check("$id exists in the status markup", $style !== null, true);
  check("$id is inline-block", isset($style['display']) ? $style['display'] : null, 'inline-block');
  check("$id reserves its width", isset($style['min-width']) ? $style['min-width'] : null, '40px');
  check("$id is right-aligned", isset($style['text-align']) ? $style['text-align'] : null, 'right');
}

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
