#!/usr/bin/perl
#
# uploadArchFile must not create and upload an archive when the event has no
# files on disk. The glob pattern's last alternatives have no wildcard, so
# bsd_glob returns the snapshot.jpg path even when it does not exist, and an
# empty zip or tar was written, uploaded and the event marked Uploaded.
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
# Run as: perl tests/perl/test_zmfilter_upload_no_files.pl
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

my ($written, @archived, @errors, @marked);
package Archive::Tar;
sub create_archive { my ($class, $file, $compress, @files) = @_; $written++; @archived = @files; return 1; }
sub error { return ''; }
package Archive::Zip;
sub new { return bless {}, shift; }
sub addFile { my ($self, $file) = @_; push @archived, $file; return bless {}, 'Archive::Zip::Member'; }
sub writeToFileNamed { $written++; return 0; }
package Archive::Zip::Member;
sub desiredCompressionMethod {}
package Net::FTP;
sub new { return undef; }
package FakeMonitor;
sub Name { return 'Front'; }
package FakeEvent;
sub Monitor { return bless {}, 'FakeMonitor'; }
sub Path { return $_[0]{Path}; }
package main;

our %Config;
sub Debug {} sub Info {} sub Warning {}
sub Error { push @errors, $_[0]; }
sub zmDbExecute { push @marked, $_[0]; }
sub AZ_OK { 0 }
sub COMPRESSION_DEFLATED { 8 }
sub COMPRESSION_STORED { 0 }

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
my ($sub) = $src =~ /^(sub uploadArchFile \{.*?^\}[^\n]*\n)/ms or die "uploadArchFile not found\n";
eval "$sub; 1" or die "Can't compile: $@";

my $root = tempdir(CLEANUP => 1);

sub run {
  my ($format, @names) = @_;
  %Config = (
    ZM_UPLOAD_HOST => 'example.invalid',
    ZM_UPLOAD_LOC_DIR => "$root/upload",
    ZM_UPLOAD_ARCH_FORMAT => $format,
    ZM_UPLOAD_ARCH_COMPRESS => 0,
    ZM_UPLOAD_PROTOCOL => 'ftp',
  );
  my $path = "$root/$format-".scalar(@names)."/1/2026-11-30/7";
  make_path($path);
  foreach my $name (@names) {
    open(my $out, '>', "$path/$name") or die "Can't create $path/$name: $!";
    close($out);
  }
  ($written, @archived, @errors, @marked) = (0);
  my $result = uploadArchFile({}, bless({ Id => 7, Path => $path }, 'FakeEvent'));
  return $result;
}

for my $format ('zip', 'tar') {
  my $result = run($format);
  check("$format, no files: no archive is written", $written, 0);
  check("$format, no files: the upload is reported as failed", $result, 0);
  check("$format, no files: the reason is logged", scalar(grep { /No files to upload for event 7/ } @errors), 1);
  check("$format, no files: the event is not marked uploaded", scalar(@marked), 0);

  run($format, qw(00001-capture.jpg 7-video.mp4));
  check("$format, with files: the archive is written", $written, 1);
  check("$format, with files: both files are archived", join(',', sort map { basename($_) } @archived), '00001-capture.jpg,7-video.mp4');
  check("$format, with files: no error about missing files", scalar(grep { /No files to upload/ } @errors), 0);

  run($format, 'snapshot.jpg');
  check("$format, only snapshot.jpg: the archive is written with it", join(',', map { basename($_) } @archived), 'snapshot.jpg');
}

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
