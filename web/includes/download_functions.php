<?php
//
// ZoneMinder web download function library
// Copyright (C) 2023 ZoneMinder Inc
// 
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
// 
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
// 
// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
// 

# Parse what 'ffmpeg -i' prints about a file into ['signature' => 'codec
# WIDTHxHEIGHT' of the first video stream or '', 'duration' => seconds from the
# container's Duration line, or 0 when it is missing or N/A].
function parseVideoProbe($text) {
  $probe = ['signature' => '', 'duration' => 0.0];
  if (preg_match('/Stream #\S+: Video: (\w+)[^\n]*?, (\d+)x(\d+)/', $text, $m)) {
    $probe['signature'] = $m[1].' '.$m[2].'x'.$m[3];
  }
  if (preg_match('/Duration: (\d+):(\d{2}):(\d{2}(?:\.\d+)?)/', $text, $m)) {
    $probe['duration'] = $m[1] * 3600 + $m[2] * 60 + (float)$m[3];
  }
  return $probe;
}

# Probe $path with ffmpeg; see parseVideoProbe(). A missing or empty file gives
# an empty signature without running ffmpeg.
function videoProbe($path) {
  if (!is_file($path) or !filesize($path)) return parseVideoProbe('');
  $output = [];
  exec(ZM_PATH_FFMPEG.' -hide_banner -i '.escapeshellarg($path).' 2>&1', $output);
  return parseVideoProbe(implode("\n", $output));
}

# The container duration of $path in seconds at full precision, from ffprobe
# next to ZM_PATH_FFMPEG, or 0 when ffprobe is missing or reports none. The
# Duration line of 'ffmpeg -i' is rounded to centiseconds, and over many files
# that rounding would move the timestamp cues away from the concatenated video.
function videoFileDuration($path) {
  $ffprobe = preg_replace('/ffmpeg(\.exe)?$/i', 'ffprobe$1', ZM_PATH_FFMPEG);
  if ($ffprobe === ZM_PATH_FFMPEG or !is_executable($ffprobe)) return 0.0;
  $output = [];
  exec(escapeshellarg($ffprobe).' -v error -show_entries format=duration'
    .' -of default=noprint_wrappers=1:nokey=1 '.escapeshellarg($path).' 2>/dev/null', $output);
  $value = trim(implode('', $output));
  return is_numeric($value) ? max(0.0, (float)$value) : 0.0;
}

# Return 'codec WIDTHxHEIGHT' of the first video stream of $path, or '' if the
# file is missing, empty or has no readable video stream.
function videoStreamSignature($path) {
  return videoProbe($path)['signature'];
}

# Exports are named by the user who asked for them, so every export name starts
# with that user's id. download.php, archive.php and the existence check serve
# only names that carry the prefix of the requesting user.
function exportOwnerPrefix() {
  global $user;
  return 'u'.($user ? intval($user->Id()) : 0).'_';
}

function exportNameBelongsToUser($name) {
  return str_starts_with((string)$name, exportOwnerPrefix());
}

# Remove what a failed downloadEvents() call created: its export directory and
# the partial archive. The working directory is left first as it is about to go.
function removeFailedDownload($export_dir, $archive_path) {
  chdir(DIR_EXPORTS_DOWNLOAD);
  if ($export_dir and is_dir($export_dir)) deletePath($export_dir);
  if ($archive_path and file_exists($archive_path)) @unlink($archive_path);
  return false;
}

function downloadEvents(
  $eids,
  $export_root,
  $exportFormat,
  $exportCompressed,
  $exportStructure = false
) {

  if (!(canView('Events') or canView('Snapshots'))) {
    ZM\Error('You do not have permission to view events.');
    return false;
  } else if (empty($eids)) {
    ZM\Error('Attempt to export an empty list of events.');
    return false;
  }

  if (!($exportFormat == 'tar' or $exportFormat == 'zip' or $exportFormat == 'noArchive')) {
    ZM\Error("None or invalid exportFormat specified $exportFormat.");
    return false;
  }

  # Ensure that we are going to be able to do this.
  if (!(@mkdir(ZM_DIR_EXPORTS) or file_exists(ZM_DIR_EXPORTS))) {
    ZM\Fatal('Can\'t create exports dir at \''.ZM_DIR_EXPORTS.'\'');
  }
  chmod(ZM_DIR_EXPORTS, 0700);
  if (!(@mkdir(DIR_EXPORTS_DOWNLOAD) or file_exists(DIR_EXPORTS_DOWNLOAD))) {
    ZM\Fatal('Can\'t create exports dir at \''.DIR_EXPORTS_DOWNLOAD.'\'');
  }
  chmod(DIR_EXPORTS_DOWNLOAD, 0700);

  // $export_root (the download file base name) reaches here straight from the
  // request; the regex that built it kept dots, so '.'/'..' could climb out of
  // DIR_EXPORTS_DOWNLOAD. Refuse a traversal component. refs GHSA-72h2-rvhv-wr5g
  $export_root = safeExportComponent($export_root);
  if ($export_root === '') $export_root = 'Export';
  # Name the export after its owner so another user cannot reuse or fetch it.
  $export_root = exportOwnerPrefix().$export_root;

  $export_dir = DIR_EXPORTS_DOWNLOAD.'/'.$export_root;
  define('DOWNLOAD_DIR_EXPORTS', $export_dir);

  # Ensure that we are going to be able to do this.
  if (!(@mkdir($export_dir) or file_exists($export_dir))) {
    ZM\Error("Can't create exports dir at '$export_dir'");
    return false;
  }
  chmod($export_dir, 0700);
  if (!chdir($export_dir)) {
    ZM\Error("Can't chdir to $export_dir");
    return removeFailedDownload($export_dir, '');
  }

  if (!is_array($eids)) {
    $eids = array($eids);
  }
  $events_by_monitor_id = [];
  $generatedVideos = [];
  $generated_dir = $export_dir.'/generated';
  if (!(@mkdir($generated_dir) or is_dir($generated_dir))) {
    ZM\Error("Can't create directory '$generated_dir' for generated videos");
    return removeFailedDownload($export_dir, '');
  }
  foreach ($eids as $eid) {
    $event = new ZM\Event($eid);
    if (!$event->canView()) {
      global $user;
      ZM\Warning('User '.($user?$user->Username():'').' cannot view event '.$event->Id());
      continue;
    }
    if (!isset($events_by_monitor_id[$event->MonitorId()])) $events_by_monitor_id[$event->MonitorId()] = [];
    $events_by_monitor_id[$event->MonitorId()][] = $event;

    if (!$event->DefaultVideo()) {
      # Only build a video from the images when the event has no usable one.
      $existing = findVideoEventFile($event, '*');
      if ($existing === '' or !filesize($existing)) {
        # Written under the export directory, not the events' storage, which may be nearly full.
        # Each event gets a directory of its own: the file is named after the event, and names can repeat.
        $event_dir = $generated_dir.'/'.$event->Id();
        if (!(@mkdir($event_dir) or is_dir($event_dir))) {
          ZM\Error("Can't create directory '$event_dir' for the generated video");
          return removeFailedDownload($export_dir, '');
        }
        $generated = $event->GenerateVideo(0, 0, 0, 0, false, 'mp4', '', $event_dir);
        if ($generated) $generatedVideos[$event->Id()] = $event_dir.'/'.$generated;
      }
    }
  }

  $exportFileList = [];

  $archive_path = '';
  if ($exportFormat == 'tar' || $exportFormat == 'zip') {
    $archiveFileName = $export_root.'.'.$exportFormat;
    $archive_path = DIR_EXPORTS_DOWNLOAD.'/'.$archiveFileName;
    # tar --append and zip add to an existing archive, so an earlier download
    # of the same name that was never fetched would bring its events along.
    @unlink($archive_path);
  }

  $useTimestampTrack = (defined('ZM_OPT_EXPORT_TIMESTAMP_TRACK') and ZM_OPT_EXPORT_TIMESTAMP_TRACK);

  foreach (array_keys($events_by_monitor_id) as $mid) {
    $monitor = ZM\Monitor::find_one(['Id'=>$mid]);
    if (!$monitor) {
      ZM\Error("No monitor found for id=$mid");
      continue;
    }

    usort($events_by_monitor_id[$mid], function($a, $b): int {
      return strtotime($a->StartDateTime) <=> strtotime($b->StartDateTime);
    });

    # Events whose video streams differ cannot be joined with -c copy, so each
    # set of matching events is merged into a file of its own.
    $groups = [];
    foreach ($events_by_monitor_id[$mid] as $event) {
      $filePath = isset($generatedVideos[$event->Id()]) ? $generatedVideos[$event->Id()] : findVideoEventFile($event, '*');
      if ($filePath ==='') {
        ZM\Warning('The file path for event '.$event->Id().' was not found.');
        continue;
      }
      $videoPath = isset($generatedVideos[$event->Id()]) ? $filePath : $event->Path().'/'.basename($filePath);
      $probe = videoProbe($videoPath);
      $signature = $probe['signature'];
      if ($signature === '') {
        ZM\Warning('The video file '.$filePath.' of event '.$event->Id().' is empty or unreadable, not exporting it.');
        continue;
      }
      $duration = $probe['duration'];
      if ($useTimestampTrack) {
        $precise = videoFileDuration($videoPath);
        if ($precise > 0) $duration = $precise;
      }
      $groups[$signature][] = [$event, $filePath, $duration];
    }

    foreach ($groups as $group) {
      $eventFileList = '';
      $minTimeSecs = -1;
      $minTime = '';
      $maxTimeSecs = -1;
      $maxTime = '';
      # The concat demuxer starts each file where the previous one's container
      # duration ends, so the cues of each event are offset by the probed
      # durations of the files before it in this group.
      $vttCues = '';
      $concatOffset = 0.0;
      # Cleared at the first file whose duration is unknown: the files after it
      # start at an unknown point in the merged video, so they get no cues.
      $offsetKnown = true;
      foreach ($group as [$event, $filePath, $fileDuration]) {
        if ($minTimeSecs == -1 or $minTimeSecs > $event->StartDateTimeSecs()) {
          $minTimeSecs = $event->StartDateTimeSecs();
          $minTime = $event->StartDateTime();
        }

        $endSecs = $event->EndDateTimeSecs();
        if ($endSecs and ($maxTimeSecs == -1 or $maxTimeSecs < $endSecs)) {
          $maxTimeSecs = $endSecs;
          $maxTime = $event->EndDateTime();
        }

        $fileName = basename($filePath);
        if (str_contains($fileName, 'incomplete') && !$endSecs) $maxTime = date('Y-m-d H:i:s'); # Probably incomplete event.
        $eventFileList .= 'file \''.(isset($generatedVideos[$event->Id()]) ? $filePath : $event->Path().'/'.$fileName).'\''.PHP_EOL;

        if ($useTimestampTrack and $offsetKnown) {
          $startSecs = $event->StartDateTimeSecs();
          $duration = $fileDuration;
          if ($duration <= 0) {
            # No Duration in the container; fall back to what the database says.
            $duration = (float)$event->Length();
            if ($duration <= 0 and $endSecs and $startSecs) $duration = $endSecs - $startSecs;
            ZM\Debug('No container duration for event '.$event->Id().', using '.$duration.'s for its timestamp cues');
          }
          if ($duration > 0) {
            if ($startSecs) {
              $vttCues .= vttCuesForEvent($startSecs, $duration, $concatOffset);
            } else {
              # Labels counted from no start time would read as 1970. Its footage
              # still takes its place in the merged file, so the later cues move on.
              ZM\Warning('Event '.$event->Id().' has no start time, so its footage gets no timestamp cues');
            }
            $concatOffset += $duration;
          } else {
            ZM\Warning('Event '.$event->Id().' has no usable duration, so the timestamp track of '
              .$monitor->Name().' stops before it: the place of the later footage in the merged file is unknown');
            $offsetKnown = false;
          }
        }
      }

      if ($eventFileList === '') {
        ZM\Warning('No event files were found for exporting monitor events with ID='.$mid);
        continue;
      }

      if (!$maxTime) $maxTime = date('Y-m-d H:i:s'); # For example, we download a single non-incomlete event, but it's missing EndDateTimeSecs() due to a crash
      # The monitor name is user-editable and must not carry a path into the output file name.
      $monitorName = str_replace(['/', '\\', "\0"], '_', $monitor->Name());
      $mergedFileName = $monitorName.' '.$minTime.' to '.$maxTime.'.mp4';
      for ($n = 2; in_array($mergedFileName, $exportFileList); $n++) {
        $mergedFileName = $monitorName.' '.$minTime.' to '.$maxTime.' ('.$n.').mp4';
      }
      if (($fp = fopen('event_files.txt', 'w'))) {
        fwrite($fp, $eventFileList);
        fclose($fp);
      } else {
        ZM\Error("Can't open event images export file 'event_files.txt'");
      }
      $vttPath = '';
      if ($useTimestampTrack and $vttCues !== '') {
        $vttPath = 'timestamps.vtt';
        if (!writeVttFile($vttPath, $vttCues)) {
          ZM\Warning("Can't write timestamp track '$vttPath'; exporting monitor $mid without it");
          @unlink($vttPath);
          $vttPath = '';
        }
      }
      $cmd = ZM_PATH_FFMPEG.' -f concat -safe 0 -i event_files.txt'
        .exportTimestampTrackOptions($vttPath, $minTimeSecs)
        .' '.escapeshellarg($export_dir.'/'.$mergedFileName). ' 2>&1';
      $output = array();
      exec($cmd, $output, $return);
      ZM\Debug($cmd.' return code: '.$return.' output: '.print_r($output,true));
      @unlink('event_files.txt');
      if ($vttPath) @unlink($vttPath);
      if ($return != 0) {
        ZM\Error('Failed to merge the events of monitor '.$mid.' (status '.$return.'): '.implode('; ', array_slice($output, -3)));
        return removeFailedDownload($export_dir, $archive_path);
      }
      $exportFileList[] = $mergedFileName;

      # We're sending one file at a time to the archive. This will significantly save disk space.
      $command = '';
      if ($exportFormat == 'tar') {
        # We can't just create a tar.gz file and add files to it. We first add everything to the 'tar' file, and then to the 'gz' file.
        $command = 'tar --append --dereference';
        if ($exportStructure == 'flat') {
          $command .= getFlatCommandForTar();
        }
        $command .= ' --file='.escapeshellarg($archive_path);
      } else if ($exportFormat == 'zip') {
        $command .= 'zip ';
        $command .= ($exportStructure == 'flat' ? ' -j ' : '').escapeshellarg($archive_path);
        $command .= $exportCompressed ? ' -9' : ' -0';
      } else if ($exportFormat == 'noArchive') {

      }

      if ($command) {
        $command .= ' -- '.escapeshellarg($mergedFileName); # Name of the file to be added
        if (executeShelCommand($command, $deleteFile = $mergedFileName) === false) return removeFailedDownload($export_dir, $archive_path);
      }
    } # end foreach group
  } # end foreach monitor

  deletePath($generated_dir);

  if (count($exportFileList) === 0) {
   ZM\Warning('No events were found for export.');
   return removeFailedDownload($export_dir, $archive_path);
  }

  if (generateFileList($exportFormat, $exportStructure, $archive_path, $exportCompressed, $export_dir, $export_root, $exportFileList) === false
    and $archive_path) {
    return removeFailedDownload($export_dir, $archive_path);
  }

  chdir(DIR_EXPORTS_DOWNLOAD);

  if ($exportFormat == 'tar') {
    # Create an archive if necessary
    //$exportCompressed = true; // For debugging
    if ($exportCompressed) {
      $command = 'gzip -- '.escapeshellarg($archive_path); # Name of the file to be archived
      if (executeShelCommand($command) === false) return removeFailedDownload($export_dir, $archive_path);
      $archiveFileName .= '.gz';
    }
  } else if ($exportFormat == 'zip') {

  } else if ($exportFormat == 'noArchive') {

  }

  $linkExportFile = [];

  if ($exportFormat == 'noArchive') {
    $returnString = [];
    foreach ($exportFileList as $link) {
      # The merged name carries spaces, colons and whatever the monitor is
      # called, so it has to be escaped to survive as a query parameter.
      $returnString[] = '?view=download&type=mp4&file='.urlencode($link).'&export_root='.urlencode($export_root);
    }
  } else {
    $returnString = '?view=download&type='.$exportFormat.'&file='.urlencode($archiveFileName);
  }
  return $returnString;
} # end function downloadEvents

function generateFileList ($exportFormat, $exportStructure, $archive_path, $exportCompressed, $export_dir, $export_root, $exportFileList) {
  if ($exportFormat != 'tar' && $exportFormat != 'zip') return false;

  $export_listFile = 'FileList.txt';
  $listFile = $export_dir.'/'.$export_listFile;
  if (!($fp = fopen($listFile, 'w'))) {
    ZM\Error("Can't open event export list file '$listFile'");
    return false;
  }
  foreach ($exportFileList as $exportFile) {
    # The download archive is flat: every file is added by its bare name from
    # inside $export_dir, so a listed <export_root>/<file> path would not exist
    # when the archive is extracted.
    fwrite($fp, $exportFile.PHP_EOL);
  }
  fwrite($fp, $export_listFile.PHP_EOL);
  fclose($fp);

  # Let's add a text file to the archive
  if ($exportFormat == 'tar') {
    $command = 'tar --append --dereference';
    $command .= getFlatCommandForTar(); # We add one file, which means FLAT
    $command .= ' --file='.escapeshellarg($archive_path);
  } else if ($exportFormat == 'zip') {
    $command = 'zip -j '.escapeshellarg($archive_path);
    $command .= $exportCompressed ? ' -9' : ' -0';
  }
  $command .= ' '.escapeshellarg($export_listFile); # Name of the file to be added
  if (executeShelCommand($command, $deleteFile = $export_listFile) === false) return false;

  # Let's delete the directory, it should already be empty.
  if (!@rmdir($export_dir)) {  
    ZM\Error("Cannot remove '$export_dir' - directory is not empty");
  }
}

function executeShelCommand($command, $deleteFile = '') {
  if (!$command) return false;

  exec($command, $output, $status);
  ZM\Debug("Executing a command: $command");
  $deleteFile = preg_replace('@[/\\\]@', '', $deleteFile); # Let's allow deletion only in the current directory, clear the paths.
  if ($deleteFile) {
    if (!@unlink($deleteFile)) {;
      ZM\Error("Cannot delete file '".DOWNLOAD_DIR_EXPORTS."/$deleteFile'");
    }
  }
  if ($status) {
    ZM\Error("Command '$command' returned with status $status");
    if (isset($output[0])) {
      ZM\Error('First line of output is \''.$output[0].'\'');
    }
    return false;
  }
  return true;
}

function getFlatCommandForTar() {
  $version = @shell_exec('tar --version');
  ZM\Debug("Version tar=$version");

  if (preg_match('/BSD/i', $version)) {
    $command = ' -s \'#^.*/##\'';
  } else {
    $command = ' --xform=\'s#^.+/##x\'';
  }
  return $command;
}

# Build the value of a Content-Disposition header offering $filename as an
# attachment.
#
# The plain filename= parameter is an RFC 6266 quoted-string of ASCII
# characters. Merged exports are named '<Monitor> <start> to <end>.mp4', so they
# carry spaces and colons: emitted unquoted, browsers that parse the header
# strictly find no usable filename and fall back to naming the download after
# the last path segment of the URL, which is index.php. Characters that are not
# legal in a Windows filename are folded to '_' so the quoted name is usable
# there too, and whenever that folding changed anything the untouched name is
# offered alongside it as RFC 5987 filename*, which takes precedence in browsers
# that understand it and keeps non-ASCII monitor names intact.
function contentDispositionAttachment($filename) {
  $filename = basename($filename);
  # The Windows-illegal set - of which '"' and '\' would also terminate or
  # escape the quoted-string - plus runs of anything outside printable ASCII.
  # Runs, so that one multi-byte character costs one underscore, not one per
  # byte.
  $ascii = preg_replace('/["*\/:<>?\\\\|]|[^\x20-\x7e]+/', '_', $filename);
  $header = 'attachment; filename="'.$ascii.'"';
  if ($ascii !== $filename) {
    $header .= "; filename*=UTF-8''".rawurlencode($filename);
  }
  return $header;
}

# Return $value if it is a single, safe path component, otherwise ''. The export
# file and directory names handled by download.php and archive.php are always
# plain names (e.g. zmExport_<connkey>.zip or a merged '<Monitor> <start> to
# <end>.mp4'); a value with a directory separator, a null byte, or a '.'/'..'
# traversal is a crafted request, not one of ours. Stripping only '/' left '..'
# intact, which let export_root/file climb out of the downloads directory
# (GHSA-fvx4-86xp-9v22).
function safeExportComponent($value) {
  $value = (string)$value;
  if ($value === '' or $value === '.' or $value === '..') return '';
  if (preg_match('@[/\\\\]@', $value) or str_contains($value, "\0")) return '';
  return $value;
}

# Return the canonical path of $path if it exists at or below $base, otherwise
# false. Both are resolved with realpath(), so symlinks cannot be used to reach
# a file outside $base either. A backstop in front of readfile()/unlink() so a
# path that somehow still escapes the export directory is refused.
function pathWithinExportDir($path, $base) {
  $realBase = realpath($base);
  $realPath = realpath($path);
  if ($realBase === false or $realPath === false) return false;
  if ($realPath !== $realBase and !str_starts_with($realPath, $realBase.DIRECTORY_SEPARATOR)) return false;
  return $realPath;
}

# Format $seconds as a WebVTT cue timestamp, HH:MM:SS.mmm.
function formatVttTimestamp($seconds) {
  $totalMs = max(0, (int)round($seconds * 1000));
  $h = (int)floor($totalMs / 3600000);
  $remainder = $totalMs % 3600000;
  $m = (int)floor($remainder / 60000);
  $remainder = $remainder % 60000;
  $s = (int)floor($remainder / 1000);
  $ms = $remainder % 1000;
  return sprintf('%02d:%02d:%02d.%03d', $h, $m, $s, $ms);
}

# Return the WebVTT cues for one event of a merged export: one cue per second
# of its $duration (the last one shorter when $duration is fractional), placed
# $offset seconds into the merged file and labelled with the wall-clock time of
# that second. The label carries the UTC offset, since the time is shown in the
# server's zone while the file's creation_time is UTC.
function vttCuesForEvent($startSecs, $duration, $offset) {
  $out = '';
  for ($s = 0; $s < $duration - 0.001; $s++) {
    $end = min($s + 1, $duration);
    $out .= formatVttTimestamp($offset + $s).' --> '.formatVttTimestamp($offset + $end)."\n";
    $out .= date('Y-m-d H:i:sP', $startSecs + $s)."\n\n";
  }
  return $out;
}

# Write a WebVTT file holding $cues. Returns false on failure.
function writeVttFile($path, $cues) {
  $content = "WEBVTT\n\n".$cues;
  $written = file_put_contents($path, $content);
  return $written === strlen($content);
}

# Return the ffmpeg output options for a merge: a plain stream copy without a
# timestamp track, or, with the WebVTT file $vttPath, a copy of the video and
# audio plus that file as a mov_text subtitle stream and creation_time set to
# $minTimeSecs in UTC.
function exportTimestampTrackOptions($vttPath, $minTimeSecs) {
  if ($vttPath === '') return ' -c copy';
  $options = ' -i '.escapeshellarg($vttPath)
    .' -map 0:v -map 0:a? -map 1'
    .' -c:v copy -c:a copy -c:s mov_text'
    .' -metadata:s:s:0 language=eng -metadata:s:s:0 title=timestamp';
  if ($minTimeSecs > 0) {
    $options .= ' -metadata creation_time='.escapeshellarg(gmdate('Y-m-d\TH:i:s\Z', $minTimeSecs));
  }
  return $options;
}
