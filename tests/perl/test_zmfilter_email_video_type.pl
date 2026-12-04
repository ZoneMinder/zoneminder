#!/usr/bin/perl
#
# The %EV% email tag attaches the event's recording. The monitor can record
# mp4, mkv or webm, so the attachment's content type follows the file.
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
# Run as: perl tests/perl/test_zmfilter_email_video_type.pl
#
use strict;
use warnings;
use FindBin;
use File::Basename;

package FakeEvent;
sub Path { return '/events/1'; }
sub DefaultVideo { return $_[0]{DefaultVideo}; }
package main;

our %Config;
sub Debug {} sub Info {} sub Warning {} sub Error {}
# substituteTags loads this only to name image attachments
$INC{'URI/Encode.pm'} = 1;

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
my ($sub) = $src =~ /^(sub substituteTags \{.*?^\}[^\n]*\n)/ms or die "substituteTags not found\n";
{
  no strict;
  no warnings;
  eval "$sub; 1" or die "Can't compile: $@";
}

my $failures = 0;
foreach my $case (
  [ '1-video.h264.mp4', 'video/mp4' ],
  [ '1-video.h264.mkv', 'video/x-matroska' ],
  [ '1-video.av1.webm', 'video/webm' ],
) {
  my ($name, $want) = @$case;
  my @attachments;
  {
    no warnings;
    substituteTags('%EV%', {}, bless({ Id => 1, DefaultVideo => $name }, 'FakeEvent'), \@attachments);
  }
  my $got = @attachments ? "$attachments[0]{type} $attachments[0]{path}" : 'nothing attached';
  if ($got eq "$want /events/1/$name") { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name (got $got)\n"; }
}

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
