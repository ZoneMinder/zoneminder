#!/usr/bin/perl
#
# uploadArchFile archives the event's images and video. A storage area whose
# path has a space in it must still put the event's files in the archive.
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
# Run as: perl tests/perl/test_zmfilter_upload_files.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);
use File::Basename;

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if (defined($got) && $got eq $want) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name (got ".(defined $got ? $got : 'undef').", want $want)\n"; }
}

my @archived;
package Archive::Tar;
sub create_archive { my ($class, $file, $compress, @files) = @_; @archived = @files; return 1; }
sub error { return ''; }
package Net::FTP;
sub new { return undef; }
package FakeMonitor;
sub Name { return 'Front'; }
package FakeEvent;
sub Monitor { return bless {}, 'FakeMonitor'; }
sub Path { return $_[0]{Path}; }
package main;

our %Config;
sub Debug {} sub Info {} sub Warning {} sub Error {}
sub zmDbExecute {}

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
my ($sub) = $src =~ /^(sub uploadArchFile \{.*?^\}[^\n]*\n)/ms or die "uploadArchFile not found\n";
eval "$sub; 1" or die "Can't compile: $@";

my $root = tempdir(CLEANUP => 1);
%Config = (
  ZM_UPLOAD_HOST => 'example.invalid',
  ZM_UPLOAD_LOC_DIR => "$root/upload",
  ZM_UPLOAD_ARCH_FORMAT => 'tar',
  ZM_UPLOAD_ARCH_COMPRESS => 0,
  ZM_UPLOAD_PROTOCOL => 'ftp',
);

sub archived_files {
  my $storage = shift;
  my $path = "$root/$storage/1/2026-11-23/7";
  make_path($path);
  foreach my $name (qw(00001-capture.jpg 00002-capture.jpg snapshot.jpg 7-video.mp4)) {
    open(my $out, '>', "$path/$name") or die "Can't create $path/$name: $!";
    close($out);
  }
  @archived = ();
  uploadArchFile({}, bless({ Id => 7, Path => $path }, 'FakeEvent'));
  return join(',', sort map { basename($_) } grep { -f $_ } @archived).' of '.scalar(@archived);
}

my $all = '00001-capture.jpg,00002-capture.jpg,7-video.mp4,snapshot.jpg of 4';
check('storage path without a space: every file is archived', archived_files('events'), $all);
check('storage path with a space: every file is archived', archived_files('my events'), $all);
check('storage path with brackets: every file is archived', archived_files('my [events]'), $all);
check('storage path with braces, a star and a question mark: every file is archived', archived_files('my {a,b} ev*nts?'), $all);

# The files that end up in the archive of an event holding only @names
my $case = 0;
sub archived_with {
  my @names = @_;
  my $path = "$root/case-".(++$case)."/1/2026-11-30/8";
  make_path($path);
  foreach my $name (@names) {
    open(my $out, '>', "$path/$name") or die "Can't create $path/$name: $!";
    close($out);
  }
  @archived = ();
  uploadArchFile({}, bless({ Id => 8, Path => $path }, 'FakeEvent'));
  return join(',', sort map { basename($_) } grep { -f $_ } @archived);
}

# Finished names zmc writes: <id>-video.<codec>.<container>, and
# <id>-video.<container> from older versions.
foreach my $video (qw(8-video.mp4 8-video.mkv 8-video.h264.mkv 8-video.hevc.mkv
    8-video.webm 8-video.vp9.webm)) {
  check("event with only $video is archived", archived_with($video), $video);
}
check('jpgs and a finished mkv are all archived',
  archived_with(qw(00001-capture.jpg 8-video.h264.mkv)), '00001-capture.jpg,8-video.h264.mkv');

# A recording still being written is named incomplete.<codec>.<container> (or
# incomplete.<container> before the codec is known). It is not a finished file:
# the upload is held back so the recording is not lost from the archive.
foreach my $partial (qw(incomplete.mkv incomplete.h264.mkv incomplete.webm incomplete.vp9.webm)) {
  check("event with only $partial has nothing to archive", archived_with($partial), '');
  check("jpgs and $partial: the upload is held back until the video is finished",
    archived_with('00001-capture.jpg', $partial), '');
}

# The same for mp4, whose name the glob matches whatever it is, so the recording is held back by its name.
# An event with no EndDateTime is still being recorded and is tried again on the next run; a finished one
# can keep incomplete.<codec>.mp4 as its video. Other mp4 files in the folder, such as a generated video,
# are archived whatever the state of the event.
sub archived_event {
  my ($end, @names) = @_;
  my $path = "$root/case-".(++$case)."/1/2026-11-30/9";
  make_path($path);
  foreach my $name (@names) {
    open(my $out, '>', "$path/$name") or die "Can't create $path/$name: $!";
    close($out);
  }
  @archived = ();
  uploadArchFile({}, bless({ Id => 9, Path => $path, EndDateTime => $end }, 'FakeEvent'));
  return join(',', sort map { basename($_) } grep { -f $_ } @archived);
}
my $ended = '2026-11-30 10:00:00';
foreach my $video (qw(9-video.mp4 9-video.h264.mp4 9-video.hevc.mp4 Event-9.mp4 Event-9-r2-s0_5.mp4)) {
  foreach my $end ($ended, undef) {
    check("event ".(defined $end ? 'ended' : 'recording')." with $video is archived", archived_event($end, $video), $video);
  }
}
foreach my $partial (qw(incomplete.mp4 incomplete.h264.mp4 incomplete.hevc.mp4)) {
  check("recording event with only $partial is not archived yet", archived_event(undef, $partial), '');
  check("recording event with jpgs and $partial is not archived yet",
    archived_event(undef, '00001-capture.jpg', $partial), '');
  check("recording event with a final video and $partial is not archived yet",
    archived_event(undef, '9-video.h264.mp4', $partial), '');
  check("ended event with only $partial archives it as its video", archived_event($ended, $partial), $partial);
  check("ended event with jpgs and $partial archives both",
    archived_event($ended, '00001-capture.jpg', $partial), "00001-capture.jpg,$partial");
}
# mkv and webm recordings are written under the same incomplete.* names, so a
# finished event that kept that name must still have its video archived.
foreach my $partial (qw(incomplete.mkv incomplete.h264.mkv incomplete.webm incomplete.vp9.webm)) {
  check("ended event with only $partial archives it as its video", archived_event($ended, $partial), $partial);
  check("ended event with jpgs and $partial archives both",
    archived_event($ended, '00001-capture.jpg', $partial), "00001-capture.jpg,$partial");
}
check('recording event with jpgs and a generated mp4 is archived',
  archived_event(undef, '00001-capture.jpg', 'Event-9-r2.mp4'), '00001-capture.jpg,Event-9-r2.mp4');
check('recording event with a video named for an event called incomplete-clip is archived',
  archived_event(undef, 'incomplete-clip.mp4'), 'incomplete-clip.mp4');

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
