<?php
// ajax/modals/objdetect.php checked eid with validInt() but echoed the raw
// value, so eid=1"><b>x</b> passed the check and broke out of the img src.
//
// Run as: php tests/php/test_objdetect_modal_eid.php

namespace ZM {
  function Error($m) { $GLOBALS['logged'] = $m; }

  // The modal looks the event up and shows the image only when the event's
  // path holds objdetect.jpg or .gif; any id finds a viewable event whose path
  // has one.
  class Event {
    public static $path;
    public static $eid = 0;
    public static function find_one(array $criteria) {
      self::$eid = $criteria['Id'];
      return new Event();
    }
    public function canView() { return true; }
    public function Path() { return self::$path; }
    public function getThumbnailSrc($args = array(), $querySep = '&') {
      return '?view=image'.$querySep.'eid='.self::$eid.$querySep.'fid=objdetect';
    }
  }
}

namespace {
function validInt($v) { return is_scalar($v) ? preg_replace('/[^\-\d]/', '', $v) : ''; }
function validCardinal($v) { return is_scalar($v) ? preg_replace('/\D/', '', $v) : ''; }
function translate($s) { return $s; }

\ZM\Event::$path = sys_get_temp_dir().'/zm_objdetect_modal_eid_'.getmypid();
@mkdir(\ZM\Event::$path, 0700, true);
file_put_contents(\ZM\Event::$path.'/objdetect.jpg', 'jpg');
register_shutdown_function(function () {
  @unlink(\ZM\Event::$path.'/objdetect.jpg');
  @rmdir(\ZM\Event::$path);
});

function render($eid) {
  $_REQUEST = array('eid' => $eid);
  ob_start();
  include __DIR__.'/../../web/ajax/modals/objdetect.php';
  return ob_get_clean();
}
function img_src($html) {
  return preg_match('/<img src="([^"]*)"/', $html, $m) ? $m[1] : null;
}

$failures = 0;
function check($n, $got, $want) {
  global $failures;
  if ($got === $want) { echo "ok - $n\n"; } else { $failures++; echo "FAIL - $n (got ".var_export($got, true).")\n"; }
}

$html = render('12');
check('a numeric eid renders the image', img_src($html), '?view=image&amp;eid=12&amp;fid=objdetect');

$html = render('1"><b>x</b>');
check('a crafted eid is not echoed', strpos($html, '<b>x</b>'), false);
check('and the src keeps only its digits', img_src($html), '?view=image&amp;eid=1&amp;fid=objdetect');

check('a non-numeric eid renders nothing', render('abc'), '');

exit($failures ? 1 : 0);
}
