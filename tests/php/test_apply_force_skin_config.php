<?php
// Tests applyForceSkinConfig(), which maps ZM_FORCE_SKIN_DEFAULT and
// ZM_FORCE_CSS_DEFAULT onto ZM_SKIN_DEFAULT and ZM_CSS_DEFAULT in $fileConfig.
//
// Run as: php tests/php/test_apply_force_skin_config.php   (from the repo root)

$failures = 0;
$passes = 0;

function check($name, $got, $want) {
  global $failures, $passes;
  if ($got === $want) {
    $passes++;
    echo "  ok $name\n";
  } else {
    $failures++;
    echo "  FAIL $name\n";
    echo "    got:  " . var_export($got, true) . "\n";
    echo "    want: " . var_export($want, true) . "\n";
  }
}

// Extract the real applyForceSkinConfig() definition from web/includes/config.php.in
// so no build step, database, or zm.conf is required.
function loadFunctionFromFile($file, $funcName) {
  $src = file_get_contents($file);
  if ($src === false) {
    fwrite(STDERR, "Could not read $file\n");
    exit(1);
  }
  $tokens = token_get_all($src);
  $collecting = false;
  $depth = 0;
  $code = '';

  for ($i = 0, $count = count($tokens); $i < $count; $i++) {
    $tok = $tokens[$i];
    if (!$collecting && is_array($tok) && $tok[0] === T_FUNCTION) {
      for ($j = $i + 1; $j < $count; $j++) {
        $next = $tokens[$j];
        if (is_array($next) && ($next[0] === T_WHITESPACE || $next[0] === T_COMMENT || $next[0] === T_DOC_COMMENT)) {
          continue;
        }
        if ($next === '&') {
          continue;
        }
        if (is_array($next) && $next[0] === T_STRING && $next[1] === $funcName) {
          $collecting = true;
        }
        break;
      }
    }
    if ($collecting) {
      $text = is_array($tok) ? $tok[1] : $tok;
      $code .= $text;
      if ($text === '{') {
        $depth++;
      } elseif ($text === '}') {
        $depth--;
        if ($depth === 0) {
          break;
        }
      }
    }
  }
  if ($code === '') {
    fwrite(STDERR, "Could not locate $funcName() in $file\n");
    exit(1);
  }
  eval($code);
}

$configFile = __DIR__.'/../../web/includes/config.php.in';

// Subprocess mode for isolated PHP define() test
if (getenv('ZM_TEST_DEFINE_SUBPROCESS') === '1') {
  define('ZM_FORCE_SKIN_DEFAULT', 'modern');
  define('ZM_FORCE_CSS_DEFAULT', 'dark');
  loadFunctionFromFile($configFile, 'applyForceSkinConfig');
  $in = ['ZM_SKIN_DEFAULT' => ['Value' => 'classic', 'File' => '/etc/zm/zm.conf']];
  echo json_encode(applyForceSkinConfig($in));
  exit(0);
}

loadFunctionFromFile($configFile, 'applyForceSkinConfig');

// 1. Force key only in config file -> maps onto plain key.
$inputForceOnly = [
  'ZM_FORCE_SKIN_DEFAULT' => ['Value' => 'modern', 'File' => '/etc/zm/conf.d/custom.conf'],
  'ZM_FORCE_CSS_DEFAULT' => ['Value' => 'dark', 'File' => '/etc/zm/conf.d/custom.conf'],
];
$resForceOnly = applyForceSkinConfig($inputForceOnly);
check('force key only: maps ZM_SKIN_DEFAULT', $resForceOnly['ZM_SKIN_DEFAULT'], $inputForceOnly['ZM_FORCE_SKIN_DEFAULT']);
check('force key only: maps ZM_CSS_DEFAULT', $resForceOnly['ZM_CSS_DEFAULT'], $inputForceOnly['ZM_FORCE_CSS_DEFAULT']);

// 2. Force key and plain key in the same file set -> force key wins.
$inputBoth = [
  'ZM_SKIN_DEFAULT' => ['Value' => 'classic', 'File' => '/etc/zm/conf.d/01-base.conf'],
  'ZM_FORCE_SKIN_DEFAULT' => ['Value' => 'modern', 'File' => '/etc/zm/conf.d/02-override.conf'],
  'ZM_CSS_DEFAULT' => ['Value' => 'base', 'File' => '/etc/zm/conf.d/01-base.conf'],
  'ZM_FORCE_CSS_DEFAULT' => ['Value' => 'light', 'File' => '/etc/zm/conf.d/02-override.conf'],
];
$resBoth = applyForceSkinConfig($inputBoth);
check('force + plain key: force skin wins', $resBoth['ZM_SKIN_DEFAULT'], $inputBoth['ZM_FORCE_SKIN_DEFAULT']);
check('force + plain key: force css wins', $resBoth['ZM_CSS_DEFAULT'], $inputBoth['ZM_FORCE_CSS_DEFAULT']);

// 3. Neither force key nor plain key -> leaves $fileConfig untouched.
$inputNeither = [
  'ZM_OPT_USE_AUTH' => ['Value' => '1', 'File' => '/etc/zm/zm.conf'],
];
$resNeither = applyForceSkinConfig($inputNeither);
check('neither key: leaves config untouched', $resNeither, $inputNeither);

// 4. Force key defined in PHP and not in a file (isolated subprocess).
$cmd = 'ZM_TEST_DEFINE_SUBPROCESS=1 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);
$out = shell_exec($cmd);
$resDefine = json_decode((string)$out, true);
check(
  'PHP define only: sets ZM_SKIN_DEFAULT with define notice',
  $resDefine['ZM_SKIN_DEFAULT'] ?? null,
  ['Value' => 'modern', 'File' => 'PHP define(ZM_FORCE_SKIN_DEFAULT)']
);
check(
  'PHP define only: sets ZM_CSS_DEFAULT with define notice',
  $resDefine['ZM_CSS_DEFAULT'] ?? null,
  ['Value' => 'dark', 'File' => 'PHP define(ZM_FORCE_CSS_DEFAULT)']
);

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
?>
