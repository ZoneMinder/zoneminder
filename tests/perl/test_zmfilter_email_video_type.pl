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
our $generated_format;
sub Debug {} sub Info {} sub Warning {} sub Error {}
sub generateVideo {
  return ($generated_format, "/events/1/1-video.$generated_format");
}
# substituteTags loads this only to name image attachments
$INC{'URI/Encode.pm'} = 1;

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
my $helper = '';
# Older templates build the type inline, so the helper may not be there yet
$helper = $1 if $src =~ /^(sub videoMimeType \{.*?^\}[^\n]*\n)/ms;
my ($sub) = $src =~ /^(sub substituteTags \{.*?^\}[^\n]*\n)/ms or die "substituteTags not found\n";
{
  no strict;
  no warnings;
  eval "$helper$sub; 1" or die "Can't compile: $@";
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

# %EV% without a DefaultVideo and %EVM% both attach a generated recording.
# Like the monitor's own recordings, the part type must be the container's
# real media type, not "video/" plus the configured format string.
$Config{ZM_OPT_FFMPEG} = 1;
foreach my $case (
  [ 'mkv',  'video/x-matroska' ],
  [ 'webm', 'video/webm' ],
  [ '3gp',  'video/3gpp' ],
  [ 'mpg',  'video/mpeg' ],
  [ 'mpeg', 'video/mpeg' ],
  [ 'avi',  'video/x-msvideo' ],
  [ 'wmv',  'video/x-msvideo' ],
  [ 'mov',  'video/quicktime' ],
  [ 'asf',  'video/x-ms-asf' ],
  [ 'mp4',  'video/mp4' ],
) {
  my ($format, $want) = @$case;
  $generated_format = $format;
  foreach my $tag (qw(%EV% %EVM%)) {
    my @attachments;
    {
      no warnings;
      substituteTags($tag, {}, bless({ Id => 1, DefaultVideo => undef }, 'FakeEvent'), \@attachments);
    }
    my $got = @attachments ? "$attachments[0]{type} $attachments[0]{path}" : 'nothing attached';
    my $path = "/events/1/1-video.$format";
    if ($got eq "$want $path") { print "ok - $tag $format\n"; }
    else { $failures++; print "FAIL - $tag $format (got $got)\n"; }
  }
}

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
