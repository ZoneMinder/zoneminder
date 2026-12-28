<?php
// views/watch.php rendered #volumeSlider with data-muted="false" when the browser
// had no zmWatchMuted cookie, while the stream started muted (watch.js and
// MonitorStream.js default to muted). The visible control did not describe the
// stream, and the first click acted on the wrong state. The default is muted;
// only a value of exactly 'false' unmutes, as in the JS readers.
//
// Run: php tests/php/test_watch_view_muted_default.php   (from the repo root)

namespace {
  $passed = 0;
  $failed = 0;
  function check($label, $got, $want) {
    global $passed, $failed;
    if ($got === $want) {
      $passed++;
      echo "  ok $label\n";
    } else {
      $failed++;
      echo "  FAIL $label\n";
      echo "       got:  ".var_export($got, true)."\n";
      echo "       want: ".var_export($want, true)."\n";
    }
  }

  function validInt($v) { return intval($v); }

  // Run just the volume/muted block the view renders, so the test does not need
  // the whole web layer. This is the code that feeds data-muted on #volumeSlider.
  $src = file_get_contents(__DIR__.'/../../web/skins/classic/views/watch.php');
  $start = strpos($src, '$volume = isset($_REQUEST[\'volume\'])');
  $end = strpos($src, 'ZM\\Debug("Muted $muted");', $start);
  if ($start === false || $end === false) {
    echo "FAIL could not find the muted block in watch.php\n";
    exit(1);
  }
  $block = substr($src, $start, $end - $start);

  function muted_for($block, $request, $cookie) {
    $_REQUEST = $request;
    $_COOKIE = $cookie;
    $muted = null;
    eval($block);
    return $muted;
  }

  check('no request and no cookie is muted', muted_for($block, array(), array()), true);
  check('cookie true is muted', muted_for($block, array(), array('zmWatchMuted' => 'true')), true);
  check('cookie false is unmuted', muted_for($block, array(), array('zmWatchMuted' => 'false')), false);
  check('an empty cookie is muted', muted_for($block, array(), array('zmWatchMuted' => '')), true);
  check('an unrelated cookie value is muted', muted_for($block, array(), array('zmWatchMuted' => 'yes')), true);
  check('request false is unmuted even with a mute cookie',
      muted_for($block, array('muted' => 'false'), array('zmWatchMuted' => 'true')), false);
  check('request true is muted even with an unmute cookie',
      muted_for($block, array('muted' => 'true'), array('zmWatchMuted' => 'false')), true);

  echo "\n$passed passed, $failed failed\n";
  exit($failed ? 1 : 0);
}
