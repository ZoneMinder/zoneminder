<?php
// ZM_OPT_EXPORT_TIMESTAMP_TRACK in web/includes/download_functions.php.
//
//  1. parseVideoProbe() reads the stream signature and container duration
//  2. vttCuesForEvent() writes one cue per second, a short last cue, the
//     offset into the merged file, and a label carrying the UTC offset
//  3. downloadEvents() gives each group of matching events (one ffmpeg run)
//     its own track, with cue offsets restarting at 0 per group and advancing
//     by the file's full-precision ffprobe duration (the centisecond 'ffmpeg -i'
//     one when ffprobe has none), not the event's DB Length
//  4. a file whose duration is unknown ends its group's cues, since the later
//     files start at an unknown point in the merged video
//  5. an event with no start time gets no cues (they would read as 1970) but
//     its duration still moves the later events' cues along
//
// With the option off the merge is a plain stream copy (checked through
// exportTimestampTrackOptions('') here; test_download_events.php runs
// downloadEvents() with the option undefined).
//
// Fake event storage in a temp dir, stub ffmpeg/ffprobe/zip first on PATH.
//
// Run: php tests/php/test_download_timestamp_track.php

namespace ZM {
  function Error($m) {}
  function Warning($m) {}
  function Debug($m) {}
  function Info($m) {}
  function Fatal($m) { throw new \Exception("Fatal: $m"); }

  class Event {
    public static $fixtures = [];
    public $f;
    public $StartDateTime;
    public function __construct($id) {
      $this->f = self::$fixtures[$id] ?? ['Id'=>null];
      $this->StartDateTime = $this->f['Start'] ?? '';
    }
    public function Id() { return $this->f['Id']; }
    public function canView() { return !empty($this->f['Id']); }
    public function MonitorId() { return 1; }
    public function DefaultVideo() { return $this->f['Video'] ?? ''; }
    public function Path() { return $this->f['Path'] ?? ''; }
    public function Length() { return $this->f['Length'] ?? 0; }
    public function StartDateTime() { return $this->StartDateTime; }
    public function StartDateTimeSecs() { return strtotime($this->StartDateTime); }
    public function EndDateTime() { return $this->f['End'] ?? ''; }
    public function EndDateTimeSecs() { return strtotime($this->f['End'] ?? '') ?: 0; }
    public function GenerateVideo() { return null; }
  }
  class Monitor {
    public static function find_one($p) { return new Monitor(); }
    public function Name() { return 'Front'; }
  }
}

namespace {
  date_default_timezone_set('UTC');
  $user = null;
  function canView($a) { return true; }
  function to_string($t) { return empty($t) ? '' : (is_array($t) ? implode(', ', $t) : strval($t)); }
  function deletePath($p) {
    if (is_dir($p) and !is_link($p)) {
      foreach (scandir($p) as $e) if ($e != '.' and $e != '..') deletePath("$p/$e");
      rmdir($p);
    } else {
      @unlink($p);
    }
  }

  $tests = 0;
  $failures = 0;
  function check($label, $got, $want) {
    global $tests, $failures;
    $tests++;
    if ($got === $want) {
      echo "  ok  - $label\n";
    } else {
      $failures++;
      echo "  NOT OK - $label\n    got:  ".var_export($got, true)."\n    want: ".var_export($want, true)."\n";
    }
  }

  $root = sys_get_temp_dir().'/zm_dl_vtt_'.getmypid();
  foreach (['bin', 'exports', 'ev1', 'ev2', 'ev3', 'ev5', 'ev6', 'ev7', 'ev8', 'ev9'] as $d) mkdir("$root/$d", 0700, true);

  // ffmpeg: a -hide_banner probe prints the stream and centisecond duration
  // stored in the fake video file ("codec WxH duration [precise]"); a merge logs
  // its arguments and the VTT file it was given, one numbered set per run.
  // ffprobe prints the file's precise duration, or N/A when it has none.
  file_put_contents("$root/bin/ffmpeg", <<<'SH'
#!/bin/sh
for last; do :; done
if [ "$1" = "-hide_banner" ]; then
  read codec size dur < "$3"
  echo "  Duration: $dur, start: 0.000000, bitrate: 100 kb/s"
  echo "  Stream #0:0: Video: $codec (Main), yuv420p, $size, 5 fps"
  exit 0
fi
n=$(ls "$ZM_TEST_ROOT"/run*.args 2>/dev/null | wc -l)
echo "$*" > "$ZM_TEST_ROOT/run$n.args"
[ -f timestamps.vtt ] && cp timestamps.vtt "$ZM_TEST_ROOT/run$n.vtt"
echo merged > "$last"
SH
  );
  file_put_contents("$root/bin/ffprobe", <<<'SH'
#!/bin/sh
for last; do :; done
read codec size dur precise < "$last"
echo "${precise:-N/A}"
SH
  );
  file_put_contents("$root/bin/zip", "#!/bin/sh\nexit 0\n");
  foreach (['ffmpeg', 'ffprobe', 'zip'] as $p) chmod("$root/bin/$p", 0755);
  putenv("PATH=$root/bin:/usr/bin:/bin");
  putenv("ZM_TEST_ROOT=$root");

  define('ZM_PATH_FFMPEG', "$root/bin/ffmpeg");
  define('ZM_DIR_EXPORTS', "$root/exports");
  define('DIR_EXPORTS_DOWNLOAD', "$root/exports/download");

  $src = file_get_contents(__DIR__.'/../../web/includes/functions.php');
  $start = strpos($src, 'function findVideoEventFile');
  $end = strpos($src, "\n}\n", $start) + 3;
  eval(substr($src, $start, $end - $start));
  require_once __DIR__.'/../../web/includes/download_functions.php';

  // 1. probe parsing
  $p = parseVideoProbe("  Duration: 01:02:03.50, start: 0.0\n  Stream #0:0: Video: h264 (High), yuv420p, 320x240, 5 fps");
  check('probe signature', $p['signature'], 'h264 320x240');
  check('probe duration', $p['duration'], 3723.5);
  check('N/A duration is 0', parseVideoProbe('  Duration: N/A, bitrate: N/A')['duration'], 0.0);

  // 2. cue generation
  $t0 = strtotime('2026-01-01 10:00:00');
  check('whole seconds give one cue each',
    vttCuesForEvent($t0, 2, 0),
    "00:00:00.000 --> 00:00:01.000\n2026-01-01 10:00:00+00:00\n\n".
    "00:00:01.000 --> 00:00:02.000\n2026-01-01 10:00:01+00:00\n\n");
  check('fractional duration gives a short last cue, offset applied',
    vttCuesForEvent($t0, 1.5, 3600),
    "01:00:00.000 --> 01:00:01.000\n2026-01-01 10:00:00+00:00\n\n".
    "01:00:01.000 --> 01:00:01.500\n2026-01-01 10:00:01+00:00\n\n");
  check('zero duration gives no cues', vttCuesForEvent($t0, 0, 5), '');
  check('timestamp carries into minutes', formatVttTimestamp(59.9996), '00:01:00.000');
  check('plain copy without a track', exportTimestampTrackOptions('', $t0), ' -c copy');
  check('track options map the subtitle and set creation_time in UTC',
    exportTimestampTrackOptions('timestamps.vtt', $t0),
    " -i 'timestamps.vtt' -map 0:v -map 0:a? -map 1 -c:v copy -c:a copy -c:s mov_text".
    " -metadata:s:s:0 language=eng -metadata:s:s:0 title=timestamp -metadata creation_time='2026-01-01T10:00:00Z'");

  // 3. per-group tracks. ev1 and ev2 share a stream and merge together; ev1's
  // file runs 2.504s (ffmpeg -i rounds it to 2.50) though the DB says 3s, so
  // ev2's cues start at 2.504s. ev3 has a different stream and goes in a second
  // run whose cues start at 0; ffprobe has no duration for it, so the 'ffmpeg
  // -i' one is used.
  file_put_contents("$root/ev1/1-video.mp4", "h264 320x240 00:00:02.50 2.504\n");
  file_put_contents("$root/ev2/2-video.mp4", "h264 320x240 00:00:01.00 1.000\n");
  file_put_contents("$root/ev3/3-video.mp4", "hevc 640x480 00:00:02.00 N/A\n");
  check('ffprobe duration keeps the milliseconds', videoFileDuration("$root/ev1/1-video.mp4"), 2.504);
  check('ffprobe N/A is no duration', videoFileDuration("$root/ev3/3-video.mp4"), 0.0);
  ZM\Event::$fixtures = [
    1 => ['Id'=>1, 'Path'=>"$root/ev1", 'Video'=>'1-video.mp4', 'Length'=>3, 'Start'=>'2026-01-01 10:00:00', 'End'=>'2026-01-01 10:00:03'],
    2 => ['Id'=>2, 'Path'=>"$root/ev2", 'Video'=>'2-video.mp4', 'Length'=>1, 'Start'=>'2026-01-01 10:05:00', 'End'=>'2026-01-01 10:05:01'],
    3 => ['Id'=>3, 'Path'=>"$root/ev3", 'Video'=>'3-video.mp4', 'Length'=>2, 'Start'=>'2026-01-01 10:10:00', 'End'=>'2026-01-01 10:10:02'],
  ];

  define('ZM_OPT_EXPORT_TIMESTAMP_TRACK', true);
  $r = downloadEvents([1, 2, 3], 'Export', 'zip', false);
  check('export succeeds', $r, '?view=download&type=zip&file=u0_Export.zip');
  check('first group track: ev1 then ev2 at the precise 2.504s',
    @file_get_contents("$root/run0.vtt"),
    "WEBVTT\n\n".
    "00:00:00.000 --> 00:00:01.000\n2026-01-01 10:00:00+00:00\n\n".
    "00:00:01.000 --> 00:00:02.000\n2026-01-01 10:00:01+00:00\n\n".
    "00:00:02.000 --> 00:00:02.504\n2026-01-01 10:00:02+00:00\n\n".
    "00:00:02.504 --> 00:00:03.504\n2026-01-01 10:05:00+00:00\n\n");
  check('second group track restarts at 0',
    @file_get_contents("$root/run1.vtt"),
    "WEBVTT\n\n".
    "00:00:00.000 --> 00:00:01.000\n2026-01-01 10:10:00+00:00\n\n".
    "00:00:01.000 --> 00:00:02.000\n2026-01-01 10:10:01+00:00\n\n");
  $args1 = (string)@file_get_contents("$root/run1.args");
  check('second run maps the subtitle track', strpos($args1, '-map 1 -c:v copy -c:a copy -c:s mov_text') !== false, true);
  check('second run creation_time is its own group start', strpos($args1, 'creation_time=2026-01-01T10:10:00Z') !== false, true);
  check('VTT file is removed after the runs', file_exists(DIR_EXPORTS_DOWNLOAD.'/u0_Export/timestamps.vtt'), false);

  // 4. ev6 has no duration anywhere (no container duration, no DB Length, no
  // end time), so ev5 gets its cues and the track stops there: ev7 still goes
  // into the merge but is not labelled with times from ev6's footage.
  file_put_contents("$root/ev5/5-video.mp4", "h264 320x240 00:00:01.00 1.000\n");
  file_put_contents("$root/ev6/6-video.mp4", "h264 320x240 N/A\n");
  file_put_contents("$root/ev7/7-video.mp4", "h264 320x240 00:00:01.00 1.000\n");
  ZM\Event::$fixtures = [
    5 => ['Id'=>5, 'Path'=>"$root/ev5", 'Video'=>'5-video.mp4', 'Length'=>1, 'Start'=>'2026-01-02 10:00:00', 'End'=>'2026-01-02 10:00:01'],
    6 => ['Id'=>6, 'Path'=>"$root/ev6", 'Video'=>'6-video.mp4', 'Length'=>0, 'Start'=>'2026-01-02 10:05:00'],
    7 => ['Id'=>7, 'Path'=>"$root/ev7", 'Video'=>'7-video.mp4', 'Length'=>1, 'Start'=>'2026-01-02 10:10:00', 'End'=>'2026-01-02 10:10:01'],
  ];
  $r = downloadEvents([5, 6, 7], 'Export2', 'zip', false);
  check('export with an unknown duration succeeds', $r, '?view=download&type=zip&file=u0_Export2.zip');
  check('the track stops before the event with no duration',
    @file_get_contents("$root/run2.vtt"),
    "WEBVTT\n\n".
    "00:00:00.000 --> 00:00:01.000\n2026-01-02 10:00:00+00:00\n\n");

  // 5. ev8 has a video and a duration but no StartDateTime. It sorts first;
  // its second of footage gets no cues, and ev9's start one second in.
  file_put_contents("$root/ev8/8-video.mp4", "h264 320x240 00:00:01.00 1.000\n");
  file_put_contents("$root/ev9/9-video.mp4", "h264 320x240 00:00:01.00 1.000\n");
  ZM\Event::$fixtures = [
    8 => ['Id'=>8, 'Path'=>"$root/ev8", 'Video'=>'8-video.mp4', 'Length'=>1, 'Start'=>''],
    9 => ['Id'=>9, 'Path'=>"$root/ev9", 'Video'=>'9-video.mp4', 'Length'=>1, 'Start'=>'2026-01-03 10:00:00', 'End'=>'2026-01-03 10:00:01'],
  ];
  $r = downloadEvents([8, 9], 'Export3', 'zip', false);
  check('export with an event lacking a start time succeeds', $r, '?view=download&type=zip&file=u0_Export3.zip');
  check('no 1970 cues; the next event starts after the unlabelled footage',
    @file_get_contents("$root/run3.vtt"),
    "WEBVTT\n\n".
    "00:00:01.000 --> 00:00:02.000\n2026-01-03 10:00:00+00:00\n\n");

  deletePath($root);
  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
