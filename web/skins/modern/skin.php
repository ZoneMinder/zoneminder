<?php
// Inherit classic as base skin: anything missing in modern is resolved from classic
global $skin, $skinBase, $navbar_type, $running, $user, $css,
       $bsTheme, $baseWebPath, $isLeftNavbar, $isStickyHeader, $bandwidth_options;

array_unshift($skinBase, 'classic');

if (!isValidBandwidth($_COOKIE['zmBandwidth'] ?? '')) {
  $_COOKIE['zmBandwidth'] = isValidBandwidth(ZM_BANDWIDTH_DEFAULT) ? ZM_BANDWIDTH_DEFAULT : 'low';
}

if (isset($user)) {
  if ($user->MaxBandwidth()) {
    if ($user->MaxBandwidth() == 'low') {
      $_COOKIE['zmBandwidth'] = 'low';
    } else if ($user->MaxBandwidth() == 'medium' && $_COOKIE['zmBandwidth'] == 'high') {
      $_COOKIE['zmBandwidth'] = 'medium';
    }
  }
}

require_once __DIR__ . '/includes/class/ModernLayout.php';
$skinIncludeFiles = [
  'includes/config.php',
  'includes/functions.php',
  'includes/actions.php',
];
foreach ($skinIncludeFiles as $relFile) {
  foreach (getSkinIncludes($relFile) as $includeFile) {
    require_once $includeFile;
  }
}

$bsTheme = (isset($css) && in_array(strtolower((string)$css), ['light', 'flat', 'classic'], true))
  ? 'light'
  : 'dark';


$baseWebPath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');

$isLeftNavbar = ($navbar_type === 'left');
$isStickyHeader = (defined('ZM_WEB_NAVBAR_STICKY') && ZM_WEB_NAVBAR_STICKY)
  || ($navbar_type === 'sticky')
  || (($_COOKIE['zmNavbarType'] ?? '') === 'sticky');

ModernLayout::init([
  'skin' => $skin ?? 'modern',
  'css' => $css ?? 'base',
  'bsTheme' => $bsTheme,
  'navbarType' => $navbar_type ?? '',
  'baseWebPath' => $baseWebPath,
  'isStickyHeader' => $isStickyHeader,
  'bandwidthOptions' => $bandwidth_options ?? [],
]);
// Only selects header and asset paths for fallback views, ?request= calls, and empty views.
if (!file_exists(__DIR__.'/views/'.$view.'.php')) { $skin = 'classic'; }
?>
