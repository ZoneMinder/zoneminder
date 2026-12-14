<?php
// downloadEvents() builds a flat archive: the merged videos and FileList.txt
// are added by their bare names from inside $export_dir. generateFileList()
// wrote every entry as <export_root>/<file> (e.g. "u0_Export/Front ... .mp4"),
// a directory the archive does not contain, so every path in the extracted
// FileList.txt pointed at a file that was not there.
//
// Run: php tests/php/test_download_filelist_paths.php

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
    public function MonitorId() { return $this->f['MonitorId'] ?? 1; }
    public function DefaultVideo() { return $this->f['Video'] ?? ''; }
    public function Path() { return $this->f['Path'] ?? ''; }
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
  class User { function __call($n, $a) { return 'admin'; } }
  $user = new User();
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

  $root = sys_get_temp_dir().'/zm_dl_filelist_'.getmypid();
  mkdir("$root/bin", 0700, true);
  mkdir("$root/exports", 0700);
  mkdir("$root/ev", 0700);

  // ffmpeg: the probe prints a stream line; the merge creates its output.
  file_put_contents("$root/bin/ffmpeg", <<<'SH'
#!/bin/sh
for last; do :; done
if [ "$1" = "-hide_banner" ]; then
  echo "  Stream #0:0: Video: h264 (High), yuv420p, 320x240, 5 fps"
  exit 0
fi
echo merged > "$last"
SH
  );
  // tar/zip: record each entry ("entry <name>") in the archive and keep a copy
  // of FileList.txt before downloadEvents() deletes it.
  file_put_contents("$root/bin/tar", <<<'SH'
#!/bin/sh
for a; do
  case "$a" in
    --version) echo "tar (GNU tar) 1.34"; exit 0;;
    --file=*) arc="${a#--file=}";;
  esac
  last="$a"
done
echo "entry $last" >> "$arc"
[ "$(basename "$last")" = "FileList.txt" ] && cp "$last" "$ZM_TEST_ROOT/list.txt"
exit 0
SH
  );
  file_put_contents("$root/bin/zip", <<<'SH'
#!/bin/sh
for a; do
  case "$a" in -*) ;; *) [ -z "$arc" ] && arc="$a";; esac
  last="$a"
done
echo "entry $last" >> "$arc"
[ "$(basename "$last")" = "FileList.txt" ] && cp "$last" "$ZM_TEST_ROOT/list.txt"
exit 0
SH
  );
  file_put_contents("$root/bin/gzip", "#!/bin/sh\nexit 0\n");
  foreach (['ffmpeg', 'tar', 'zip', 'gzip'] as $p) chmod("$root/bin/$p", 0755);
  putenv("PATH=$root/bin:/usr/bin:/bin");
  putenv("ZM_TEST_ROOT=$root");

  define('ZM_PATH_FFMPEG', "$root/bin/ffmpeg");
  define('ZM_DIR_EXPORTS', "$root/exports");
  define('DIR_EXPORTS_DOWNLOAD', "$root/exports/download");
  set_error_handler(function($no, $str) { return strpos($str, 'already defined') !== false; });

  $src = file_get_contents(__DIR__.'/../../web/includes/functions.php');
  $start = strpos($src, 'function findVideoEventFile');
  $end = strpos($src, "\n}\n", $start) + 3;
  eval(substr($src, $start, $end - $start));
  require_once __DIR__.'/../../web/includes/download_functions.php';

  $tests = 0;
  $failures = 0;
  function check($label, $cond) {
    global $tests, $failures;
    $tests++;
    if ($cond) { echo "  ok  - $label\n"; } else { $failures++; echo "  NOT OK - $label\n"; }
  }

  file_put_contents("$root/ev/1-video.mp4", 'mp4 data');
  ZM\Event::$fixtures = [
    1 => ['Id'=>1, 'Path'=>"$root/ev", 'Video'=>'1-video.mp4', 'Start'=>'2026-01-01 10:00:00', 'End'=>'2026-01-01 10:01:00'],
  ];

  function run($format) {
    $archive = DIR_EXPORTS_DOWNLOAD.'/u0_Export.'.$format;
    @unlink($archive);
    @unlink("$GLOBALS[root]/list.txt");
    chdir($GLOBALS['root']); # downloadEvents() leaves the cwd in the download dir
    if (is_dir(DIR_EXPORTS_DOWNLOAD)) deletePath(DIR_EXPORTS_DOWNLOAD);
    try {
      $r = downloadEvents([1], 'Export', $format, false);
    } catch (\Throwable $e) {
      return 'threw: '.$e->getMessage();
    }
    return [$r, $archive];
  }

  foreach (['zip', 'tar'] as $format) {
    list($r, $archive) = run($format);
    check("$format download succeeds (".var_export($r, true).')', is_string($r) and strpos($r, '?view=download') === 0);
    $list = is_file("$root/list.txt") ? file("$root/list.txt", FILE_IGNORE_NEW_LINES) : null;
    check("$format FileList.txt was captured", is_array($list));
    $entries = [];
    foreach (is_file($archive) ? file($archive, FILE_IGNORE_NEW_LINES) : [] as $line) {
      if (strpos($line, 'entry ') === 0) $entries[] = substr($line, 6);
    }
    $listed = array_values(array_filter((array)$list, function($l) { return $l !== 'FileList.txt'; }));
    check("$format FileList.txt lists the merged video (".json_encode($listed).')', count($listed) > 0);
    $missing = array_diff($listed, $entries);
    check("$format every listed path exists in the archive (missing: ".json_encode(array_values($missing)).')', !$missing);
  }

  deletePath($root);
  echo "\n$tests tests, $failures failures\n";
  exit($failures ? 1 : 0);
}
