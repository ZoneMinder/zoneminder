#!/usr/bin/perl
# utils/resample_event_video.sh gated only the mv on ffmpeg's status and then
# exited 0 unconditionally, so zmfilter recorded a failed resample as Executed.
# A fake ffmpeg supplies the status, so the test needs no real video.
#
# Run as: perl tests/perl/test_resample_event_video_exit_status.pl

use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

sub write_file {
  my ($path, $content) = @_;
  open(my $fh, '>', $path) or die "Can't write $path: $!";
  print $fh $content;
  close($fh);
}

sub read_file {
  my ($path) = @_;
  open(my $fh, '<', $path) or return '';
  local $/;
  my $c = <$fh>;
  close($fh);
  return $c;
}

my $script = "$FindBin::Bin/../../utils/resample_event_video.sh";
my $dir = tempdir('m133-resample-XXXXXX', DIR => $FindBin::Bin, CLEANUP => 1);
make_path("$dir/bin");

write_file("$dir/bin/ffmpeg", <<'EOM');
#!/bin/sh
if [ "$FAKE_FFMPEG_STATUS" != "0" ]; then
  exit "$FAKE_FFMPEG_STATUS"
fi
for last; do :; done
printf 'resampled' > "$last"
exit 0
EOM
chmod(0755, "$dir/bin/ffmpeg");

sub event {
  my ($name) = @_;
  my $event = "$dir/$name";
  make_path($event);
  write_file("$event/video.mp4", 'original');
  return $event;
}

sub run {
  my ($event, $video, $status) = @_;
  local $ENV{PATH} = "$dir/bin:$ENV{PATH}";
  local $ENV{FAKE_FFMPEG_STATUS} = $status;
  my $out = qx(sh '$script' -f='$video' -r=5 '$event' 2>&1);
  return ($? >> 8, $out);
}

my ($status, $out);

my $ok = event('ok');
($status, $out) = run($ok, 'video.mp4', 0);
check('a successful resample exits 0', $status, 0);
check('a successful resample replaces the video', read_file("$ok/video.mp4"), 'resampled');

my $bad = event('bad');
($status, $out) = run($bad, 'video.mp4', 7);
check('ffmpeg failure gives a non-zero exit', $status != 0 ? 'failed' : 'success', 'failed');
check('ffmpeg failure leaves the original video', read_file("$bad/video.mp4"), 'original');

my $nomv = event('nomv');
($status, $out) = run($nomv, 'missing/video.mp4', 0);
check('mv failure gives a non-zero exit', $status != 0 ? 'failed' : 'success', 'failed');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
