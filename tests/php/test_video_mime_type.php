<?php
// The event video download sent "Content-type: video/mkv" and the video page "video/x-msvideo" for a
// wmv: the short container name is not the media type. Both now use videoMimeType().
//   php tests/php/test_video_mime_type.php

$passes = 0;
$failures = 0;
function check($got, $want, $what) {
  global $passes, $failures;
  if ($got === $want) { $passes++; echo "ok - $what\n"; }
  else { $failures++; echo "not ok - $what (got ".var_export($got, true).", want ".var_export($want, true).")\n"; }
}

$source = file_get_contents(__DIR__.'/../../web/includes/functions.php');
check(preg_match('/function videoMimeType\(.*?\n}\n/s', $source, $m), 1, 'videoMimeType exists');
if (!$m) exit(1);
eval($m[0]);

check(videoMimeType('mkv'), 'video/x-matroska', 'mkv');
check(videoMimeType('wmv'), 'video/x-ms-wmv', 'wmv is not the AVI type');
check(videoMimeType('3gp'), 'video/3gpp', '3gp');
check(videoMimeType('MP4'), 'video/mp4', 'the extension is not case sensitive');
check(videoMimeType('webm'), 'video/webm', 'webm');
check(videoMimeType('avi'), 'video/x-msvideo', 'avi');

$view = file_get_contents(__DIR__.'/../../web/views/view_video.php');
check(strpos($view, "'Content-type: video/'") === false, true, 'the download does not build the type from the extension');
check(strpos($view, 'videoMimeType(') !== false, true, 'the download uses videoMimeType');

echo "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
