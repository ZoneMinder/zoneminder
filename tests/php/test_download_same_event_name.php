<?php
// downloadEvents() in web/includes/download_functions.php makes a video for
// every event that has only pictures. The file is named after the event, and an
// existing one is reused. Names can repeat: a user can give two events the same
// one, every event that is still recording is called 'New Event', and each byte
// outside A-Z, a-z, 0-9, '-', '_' and '.' becomes '_'. Whatever the events are
// called, the download has to hold the pictures of each of them.
//
// Runs the real ZM\Event::GenerateVideo() with a stub ffmpeg, whose "video" is
// the name of the event directory it was made from.
//
// Run: php tests/php/test_download_same_event_name.php

namespace ZM {
  function Error($m) { echo "  Error: $m\n"; }
  function Warning($m) { echo "  Warning: $m\n"; }
  function Debug($m) {}
  function Info($m) {}
  function Fatal($m) { throw new \Exception("Fatal: $m"); }

  class Storage {
    public static function find_one($params) { return new Storage(); }
    public function Path() { return $GLOBALS['root'].'/events'; }
    public function Scheme($s = null) { return 'Shallow'; }
  }
  class Monitor {
    public $Id;
    public static function find_one($params) {
      $monitor = new Monitor();
      $monitor->Id = $params['Id'];
      return $monitor;
    }
    public function Name() { return 'Camera'.$this->Id; }
    public function canView($u = null) { return true; }
  }
}

namespace {
  class User {
    public function Id() { return 1; }
    public function canView($what) { return true; }
  }
  $user = new User();
  $rows = [];
  function canView($what) { return true; }
  function to_string($t) { return strval($t); }
  function dbFetchOne($sql, $col = false, $params = []) { return $GLOBALS['rows'][$params[0]] ?? false; }
  function deletePath($path) { exec('rm -rf '.escapeshellarg($path)); }

  $root = sys_get_temp_dir().'/zm_dl_same_name_'.getmypid();
  foreach (['stubs', 'exports', 'events'] as $dir) mkdir("$root/$dir", 0700, true);
  foreach (['database.php', 'Storage.php', 'functions.php', 'Event_Tag.php', 'Tag.php'] as $stub) {
    file_put_contents("$root/stubs/$stub", "<?php\n");
  }
  set_include_path("$root/stubs".PATH_SEPARATOR.__DIR__.'/../../web/includes'.PATH_SEPARATOR.get_include_path());

  // Probe: print a stream line. Merge: join the listed files. Else: write the
  // name of the event directory given with -i.
  file_put_contents("$root/ffmpeg", <<<'SH'
#!/bin/sh
case "$1" in
  -hide_banner) echo "  Stream #0:0: Video: h264 (High), yuv420p, 320x240, 5 fps"; exit 0;;
  -f) merge=1;;
esac
while [ $# -gt 1 ]; do
  [ "$1" = "-i" ] && input="$2"
  shift
done
if [ "$merge" ]; then
  sed "s/^file '\(.*\)'$/\1/" "$input" | while read -r file; do cat "$file"; done > "$1"
else
  basename "$(dirname "$input")" > "$1"
fi
SH
  );
  chmod("$root/ffmpeg", 0755);

  define('ZM_PATH_FFMPEG', "$root/ffmpeg");
  define('ZM_FFMPEG_INPUT_OPTIONS', '');
  define('ZM_FFMPEG_OUTPUT_OPTIONS', '');
  define('ZM_EVENT_IMAGE_DIGITS', 5);
  define('ZM_DIR_EXPORTS', "$root/exports");
  define('DIR_EXPORTS_DOWNLOAD', "$root/exports/download");
  # downloadEvents() defines DOWNLOAD_DIR_EXPORTS on every call.
  set_error_handler(function($no, $str): bool { return str_contains($str, 'already defined'); });

  $src = file_get_contents(__DIR__.'/../../web/includes/functions.php');
  $start = strpos($src, 'function findVideoEventFile');
  $end = strpos($src, "\n}\n", $start) + 3;
  eval(substr($src, $start, $end - $start));
  require_once __DIR__.'/../../web/includes/Event.php';
  require_once __DIR__.'/../../web/includes/download_functions.php';

  $tests = 0;
  $failures = 0;
  function check($label, $got, $want) {
    global $tests, $failures;
    $tests++;
    if ($got === $want) {
      echo "  ok  - $label\n";
    } else {
      $failures++;
      echo "  NOT OK - $label (got ".json_encode($got).", want ".json_encode($want).")\n";
    }
  }

  // Download events given as [Id, MonitorId, Name]; return the event ids whose
  // pictures are in each merged file, keyed by monitor name.
  function footage($events) {
    global $root, $rows;
    $rows = [];
    foreach ($events as [$id, $mid, $name]) {
      $rows[$id] = ['Id'=>$id, 'MonitorId'=>$mid, 'Name'=>$name, 'StorageId'=>1, 'Scheme'=>'Shallow',
        'StartDateTime'=>"2026-01-01 10:0$id:00", 'EndDateTime'=>"2026-01-01 10:0$id:30",
        'Width'=>320, 'Height'=>240, 'Length'=>30, 'Frames'=>150, 'DefaultVideo'=>''];
      @mkdir("$root/events/$mid/$id", 0700, true);
    }
    downloadEvents(array_keys($rows), 'Export', 'noArchive', false);
    $found = [];
    foreach (glob("$root/exports/download/u1_Export/*") as $file) {
      if (is_dir($file)) {
        $found[basename($file)] = 'left behind';
      } else {
        $found[strtok(basename($file), ' ')] = file($file, FILE_IGNORE_NEW_LINES);
      }
    }
    deletePath("$root/exports/download/u1_Export");
    return $found;
  }

  check('different names', footage([[1, 1, 'Event-1'], [2, 1, 'Event-2']]), ['Camera1'=>['1', '2']]);
  check('two events with the same name', footage([[1, 1, 'Theft'], [2, 1, 'Theft']]), ['Camera1'=>['1', '2']]);
  check('two different names in Japanese', footage([[1, 1, '玄関'], [2, 1, '車庫']]), ['Camera1'=>['1', '2']]);
  check('two monitors that are both recording', footage([[1, 1, 'New Event'], [2, 2, 'New Event']]),
    ['Camera1'=>['1'], 'Camera2'=>['2']]);

  deletePath($root);
  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
