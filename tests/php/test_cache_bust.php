<?php
// Tests cache_bust(), which creates cache-busted links in ZM_DIR_CACHE.
//
// Vendored assets often reference a sourceMappingURL that does not ship with
// the package, causing 404 warnings in browser DevTools. cache_bust() links
// the .map file when it exists (using the filename from the directive), strips
// the directive into an atomic file copy when the .map is missing or collides,
// and symlinks assets that have no sourceMappingURL without copying them.
//
// Run as: php tests/php/test_cache_bust.php   (from the repo root)

namespace ZM {
  $warnings = array();
  function Warning($msg) {
    global $warnings;
    $warnings[] = $msg;
  }
}

namespace {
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

  // Extract the real cache_bust() definition from web/includes/functions.php
  // so no database or zm.conf is required.
  function loadCacheBust($file) {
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
          if (is_array($next) && $next[0] === T_STRING && $next[1] === 'cache_bust') {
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
      fwrite(STDERR, "Could not locate cache_bust() in $file\n");
      exit(1);
    }
    eval($code);
  }

  function removeDir($dir) {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    foreach ($items as $item) {
      if ($item === '.' || $item === '..') continue;
      $path = $dir.'/'.$item;
      if (is_link($path) || !is_dir($path)) {
        @unlink($path);
      } else {
        removeDir($path);
      }
    }
    @rmdir($dir);
  }

  $sysTmp = realpath(sys_get_temp_dir());
  if ($sysTmp === false) {
    $sysTmp = sys_get_temp_dir();
  }
  $tmpRoot = $sysTmp.'/zm_cache_bust_test_'.getmypid().'_'.mt_rand();
  $webDir = $tmpRoot.'/web';
  $cacheDir = $tmpRoot.'/cache';
  mkdir($webDir.'/js', 0755, true);
  mkdir($webDir.'/skins/classic/css', 0755, true);
  mkdir($webDir.'/vendor/dist', 0755, true);
  mkdir($webDir.'/vendor/dist_dev', 0755, true);
  mkdir($cacheDir, 0755, true);

  register_shutdown_function(function() use ($tmpRoot) {
    removeDir($tmpRoot);
  });

  define('ZM_PATH_WEB', $webDir);
  define('ZM_DIR_CACHE', $cacheDir);
  $css = 'classic';

  loadCacheBust(__DIR__.'/../../web/includes/functions.php');

  // 1. Plain asset without sourceMappingURL -> must be symlinked, not copied.
  $plainRel = 'js/skin.js';
  $plainSrc = $webDir.'/'.$plainRel;
  file_put_contents($plainSrc, "function initSkin() { return true; }\n");
  $res = cache_bust($plainRel);
  $plainDst = $tmpRoot.'/'.$res;
  check('plain asset: returns cache path', strpos($res, 'cache/js_skin-classic-') === 0, true);
  check('plain asset: created as symlink', is_link($plainDst), true);
  check('plain asset: symlink points to source', readlink($plainDst), $plainSrc);

  // 2. Asset with missing .map -> directive stripped, written atomically as regular file.
  $missingMapRel = 'js/bootstrap-4.5.0.min.js';
  $missingMapSrc = $webDir.'/'.$missingMapRel;
  file_put_contents($missingMapSrc, "var bs=1;\n//# sourceMappingURL=bootstrap-4.5.0.min.js.map\n");
  $res = cache_bust($missingMapRel);
  $missingMapDst = $tmpRoot.'/'.$res;
  check('missing map: created as regular file (not symlink)', is_file($missingMapDst) && !is_link($missingMapDst), true);
  check('missing map: directive stripped', file_get_contents($missingMapDst), "var bs=1;\n");
  clearstatcache(true, $missingMapDst);
  check('missing map: readable by web server', (fileperms($missingMapDst) & 0444) === 0444, true);
  check('missing map: no leftover temp files', glob($cacheDir.'/cb_*'), array());

  // 3. Inline single-line minified JS with missing .map and CRLF.
  $inlineRel = 'js/inline.min.js';
  $inlineSrc = $webDir.'/'.$inlineRel;
  file_put_contents($inlineSrc, "var end=1;   //# sourceMappingURL=inline.min.js.map\r\n");
  $res = cache_bust($inlineRel);
  $inlineDst = $tmpRoot.'/'.$res;
  check('inline minified: directive stripped cleanly', file_get_contents($inlineDst), "var end=1;");

  // 4. Asset with existing .map under a different filename (bootstrap-4.5.0.js -> bootstrap.js.map).
  $diffMapRel = 'js/bootstrap-4.5.0.js';
  $diffMapSrc = $webDir.'/'.$diffMapRel;
  $realMapSrc = $webDir.'/js/bootstrap.js.map';
  file_put_contents($realMapSrc, '{"version":3}');
  file_put_contents($diffMapSrc, "var full=1;\n//# sourceMappingURL=bootstrap.js.map\n");
  $res = cache_bust($diffMapRel);
  $diffMapDst = $tmpRoot.'/'.$res;
  $linkedMapDst = $cacheDir.'/bootstrap.js.map';
  check('existing renamed map: asset is symlinked', is_link($diffMapDst), true);
  check('existing renamed map: .map symlink uses directive filename', is_link($linkedMapDst), true);
  check('existing renamed map: .map symlink points to real map', readlink($linkedMapDst), $realMapSrc);

  // 5. Same-named .map collision across directories -> first wins symlink, second strips directive.
  $distCssRel = 'vendor/dist/main.css';
  $distDevCssRel = 'vendor/dist_dev/main.css';
  $distMapSrc = $webDir.'/vendor/dist/main.css.map';
  $distDevMapSrc = $webDir.'/vendor/dist_dev/main.css.map';
  file_put_contents($distMapSrc, '{"dist":1}');
  file_put_contents($distDevMapSrc, '{"dist_dev":1}');
  file_put_contents($webDir.'/'.$distCssRel, "body{color:red}/*# sourceMappingURL= main.css.map */");
  file_put_contents($webDir.'/'.$distDevCssRel, "body{color:blue}/*# sourceMappingURL=main.css.map */");

  $res1 = cache_bust($distCssRel);
  $res2 = cache_bust($distDevCssRel);
  $dst1 = $tmpRoot.'/'.$res1;
  $dst2 = $tmpRoot.'/'.$res2;
  $sharedMapDst = $cacheDir.'/main.css.map';
  check('map collision: first asset symlinked', is_link($dst1), true);
  check('map collision: .map points to first map', readlink($sharedMapDst), $distMapSrc);
  check('map collision: second asset copied without wrong map', is_file($dst2) && !is_link($dst2), true);
  check('map collision: second asset directive stripped', file_get_contents($dst2), "body{color:blue}");

  // 6. Data URI source map -> left intact as symlink.
  $dataRel = 'js/data-uri.js';
  $dataSrc = $webDir.'/'.$dataRel;
  file_put_contents($dataSrc, "var d=1;\n//# sourceMappingURL=data:application/json;base64,eyJ2ZXJzaW9uIjozfQ==\n");
  $res = cache_bust($dataRel);
  check('data URI map: asset stays symlinked', is_link($tmpRoot.'/'.$res), true);

  // 7. Path traversal outside web root -> blocked and stripped.
  $outsideMap = $tmpRoot.'/secret.map';
  file_put_contents($outsideMap, '{"secret":true}');
  $travRel = 'js/traversal.js';
  $travSrc = $webDir.'/'.$travRel;
  file_put_contents($travSrc, "var t=1;\n//# sourceMappingURL=../../secret.map\n");
  $res = cache_bust($travRel);
  $travDst = $tmpRoot.'/'.$res;
  check('path traversal: no secret.map symlink created', file_exists($cacheDir.'/secret.map') || is_link($cacheDir.'/secret.map'), false);
  check('path traversal: directive stripped safely', file_get_contents($travDst), "var t=1;\n");

  // 8. Dangling .map symlink in cache -> replaced cleanly with valid symlink.
  $danglingRel = 'js/dangling.js';
  $danglingSrc = $webDir.'/'.$danglingRel;
  $danglingMapSrc = $webDir.'/js/dangling.js.map';
  $danglingMapDst = $cacheDir.'/dangling.js.map';
  symlink($tmpRoot.'/nonexistent.map', $danglingMapDst);
  file_put_contents($danglingMapSrc, '{"ok":1}');
  file_put_contents($danglingSrc, "var ok=1;\n//# sourceMappingURL=dangling.js.map\n");
  $res = cache_bust($danglingRel);
  check('dangling map link: asset symlinked', is_link($tmpRoot.'/'.$res), true);
  check('dangling map link: replaced with valid symlink', readlink($danglingMapDst), $danglingMapSrc);

  // 9. Non-JS/CSS file -> always symlinked without reading/stripping.
  $binRel = 'js/icon.png';
  $binSrc = $webDir.'/'.$binRel;
  file_put_contents($binSrc, "PNG_DATA\n//# sourceMappingURL=missing.map\n");
  $res = cache_bust($binRel);
  check('non-js/css asset: always symlinked', is_link($tmpRoot.'/'.$res), true);

  // 10. Fast path when destination already exists.
  $resCached = cache_bust($plainRel);
  check('fast path: returns identical cached path', $resCached, 'cache/'.basename($plainDst));

  echo "\n$passes passed, $failures failed\n";
  exit($failures ? 1 : 0);
}
