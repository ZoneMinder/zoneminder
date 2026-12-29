#!/usr/bin/perl
#
# Event::GenerateVideo() put the event's DefaultVideo and Name into an ffmpeg command line and
# ran it through a shell. A user with Events=Edit can set both. ffmpeg must get them as plain
# arguments. refs GHSA-pfph-4j9j-7cv7 GHSA-pxq8-5c8j-xf3r
#
# Run: perl tests/perl/test_generate_video_no_shell.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use Cwd qw(getcwd realpath);

my $dir = realpath(tempdir(CLEANUP => 1));

# The real Event.pm with stand-ins for the modules that need a built tree or a database.
BEGIN {
  for my $m (qw(Base Config Logger Database Storage Object Frame Monitor)) {
    $INC{"ZoneMinder/$m.pm"} = __FILE__;
  }
  # Only used elsewhere in Event.pm, and not always installed.
  for my $m (qw(Date/Manip Number/Bytes/Human Date/Parse Date/Format)) { $INC{"$m.pm"} = __FILE__; }
  package Date::Format;
  sub import { no strict 'refs'; *{caller().'::time2str'} = sub {}; }
  package ZoneMinder::Config;
  our %Config;
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub import { no strict 'refs'; my $c = caller(); *{"${c}::$_"} = sub {} for qw(Debug Info Warning Error Fatal); }
  package ZoneMinder::Database;
  our $dbh;
  sub import { no strict 'refs'; *{caller().'::dbh'} = \$dbh; }
  package ZoneMinder::Object;
}
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
{ no warnings; require ZoneMinder::Event; }

my $failures = 0;
sub check {
  my ($name, $cond) = @_;
  if ($cond) { print "ok - $name\n"; } else { $failures++; print "FAIL - $name\n"; }
}

# Stands in for ffmpeg: writes its arguments, one a line, and its last argument as the video.
my $ffmpeg = "$dir/ffmpeg";
open(my $fh, '>', $ffmpeg) or die $!;
print $fh "#!$^X\n", 'open(my $a, ">", "$ENV{ZM_TEST_ARGS}") or die; print $a "$_\n" for @ARGV; close $a;', "\n",
  'print STDERR "from ffmpeg\n"; exit 3 if $ENV{ZM_TEST_FAIL}; open(my $v, ">", $ARGV[-1]) or die; print $v "v";', "\n";
close($fh);
chmod 0755, $ffmpeg;
$ENV{ZM_TEST_ARGS} = "$dir/args";

%ZoneMinder::Config::Config = (
  ZM_PATH_FFMPEG => $ffmpeg,
  ZM_FFMPEG_INPUT_OPTIONS => ' -hwaccel  none ',
  ZM_FFMPEG_OUTPUT_OPTIONS => '-r 25',
  ZM_EVENT_IMAGE_DIGITS => 5,
);
{ no warnings qw(redefine once); *ZoneMinder::Event::Path = sub { return "$dir/event" }; }
mkdir "$dir/event";

sub generate {
  my (%fields) = @_;
  unlink("$dir/args", "$dir/marker", glob("$dir/event/*"));
  my $event = bless {
    Id => 1, Name => 'Event 1', DefaultVideo => '1-video.mp4',
    Frames => 100, FullLength => 10, Width => 640, Height => 480, %fields,
  }, 'ZoneMinder::Event';
  my $cwd = getcwd();
  my $file = $event->GenerateVideo('1.00', undef, '0.50', undef, 0, 'mp4');
  chdir($cwd);
  open(my $a, '<', "$dir/args") or return ($file);
  chomp(my @args = <$a>);
  return ($file, @args);
}

my ($file, @args) = generate();
check('ffmpeg gets the arguments it did before', "@args" eq "-y -r 10.00 -hwaccel none -i 1-video.mp4 -s 320x240 -r 25 Event_1-r1-s0_5.mp4");
check('the video file is returned', (defined $file and $file eq "$dir/event/Event_1-r1-s0_5.mp4" and -s $file));
check("ffmpeg's output goes to ffmpeg.log", -s "$dir/event/ffmpeg.log");

(undef, @args) = generate(DefaultVideo => undef);
check('without a video the captured jpegs are the input', (grep { $_ eq '%05d-capture.jpg' } @args) == 1);

(undef, @args) = generate(DefaultVideo => "x.mp4; touch $dir/marker; echo");
check('a command in DefaultVideo is not run', !-e "$dir/marker");
check('DefaultVideo reaches ffmpeg as one argument', (grep { $_ eq "x.mp4; touch $dir/marker; echo" } @args) == 1);

# The name has its whitespace replaced and is part of a file name, so use ${IFS} and no slash.
(undef, @args) = generate(Name => q(e';cd${IFS}..;touch${IFS}marker;echo'));
check('a command in the event name is not run', !-e "$dir/marker");

{
  local $ENV{ZM_TEST_FAIL} = 1;
  ($file) = generate();
  check('a failed ffmpeg returns no file', !defined $file);
}
{
  local $ZoneMinder::Config::Config{ZM_PATH_FFMPEG} = "$dir/missing";
  ($file) = generate();
  check('a missing ffmpeg returns no file', !defined $file);
}

exit($failures ? 1 : 0);
