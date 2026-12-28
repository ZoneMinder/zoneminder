#!/usr/bin/perl
#
# zmtrack.pl on an alarm in the pseudo map blind spot.
#
# Track() sends nothing when the alarm maps to no relative move, but the main
# loop used to Suspend() before it and Resume() afterwards.  Resume() sleeps
# TrackDelay first, so motion detection stayed suspended for the whole delay
# for a camera move that never happened, missing alarms in that window.
#
# Run as: perl tests/perl/test_zmtrack_blind_spot.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);
use Time::HiRes qw(time);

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

my $dir = tempdir(CLEANUP => 1);
make_path("$dir/lib/ZoneMinder");

write_file("$dir/lib/ZoneMinder.pm", <<'EOM');
package ZoneMinder;
use strict;
use warnings;

our %Config = (ZM_PATH_BIN => '/bin');
our $iter = 0;

sub import {
  no strict 'refs';
  my $caller = caller();
  *{$caller.'::Config'} = \%Config;
  *{$caller.'::logInit'} = sub { 1 };
  *{$caller.'::logSetSignal'} = sub { 1 };
  *{$caller.'::logDebugging'} = sub { 0 };
  *{$caller.'::Debug'} = sub { 1 };
  *{$caller.'::Info'} = sub { 1 };
  *{$caller.'::Warning'} = sub { 1 };
  *{$caller.'::Fatal'} = sub { die "FATAL: $_[0]\n"; };
  *{$caller.'::zmDbConnect'} = sub { return bless {}, 'MockDBH'; };
  *{$caller.'::zmMemVerify'} = sub { 1 };
  *{$caller.'::zmMonitorSuspend'} = sub { print "SUSPEND\n"; 1 };
  *{$caller.'::zmMonitorResume'} = sub { print "RESUME\n"; 1 };
  *{$caller.'::zmIsAlarmed'} = sub { exit(0) if $iter++; return 1; };
  *{$caller.'::zmGetAlarmLocation'} = sub { return ($ENV{TEST_X}, $ENV{TEST_Y}); };
  *{$caller.'::executeShellCommand'} = sub { print "CMD: $_[0]\n"; 1 };
}

package MockDBH;
sub prepare_cached { return bless {}, 'MockSTH'; }

package MockSTH;
sub execute { 1 }
sub finish { 1 }
sub fetchrow_array { return (640, 480, 0, 0); } # Width, Height, LastWidth, LastHeight
sub fetchrow_hashref {
  my %row = (
    Id => 1, Controllable => 1, TrackMotion => 1, TrackDelay => 0,
    ReturnLocation => -1, CanMoveMap => 0, CanMoveRel => 1,
    Width => 640, Height => 480, Orientation => 'ROTATE_0',
    MinPanStep => 1, MaxPanStep => 10, MinTiltStep => 1, MaxTiltStep => 10,
    HasPanSpeed => 1, MinPanSpeed => 1, MaxPanSpeed => 63, HasTurboPan => 0, TurboPanSpeed => undef,
    HasTiltSpeed => 1, MinTiltSpeed => 1, MaxTiltSpeed => 63, HasTurboTilt => 0, TurboTiltSpeed => undef,
  );
  foreach my $pair (split(/;/, $ENV{TEST_ROW} // '')) {
    my ($k, $v) = split(/=/, $pair, 2);
    $row{$k} = $v;
  }
  return \%row;
}
1;
EOM

write_file("$dir/lib/DBI.pm", "package DBI;\n1;\n");

my $source = do {
  open(my $fh, '<', "$FindBin::Bin/../../scripts/zmtrack.pl.in") or die "Can't open zmtrack.pl.in: $!";
  local $/;
  <$fh>;
};
$source =~ s/\@PERL_EXECUTABLE\@/$^X/g;
$source =~ s/\@EXTRA_PERL_LIB\@//g;
$source =~ s/\@ZM_SCRIPT_PATH\@/\/usr\/bin:\/bin/g;
write_file("$dir/zmtrack.pl", $source);

# Runs one alarm at x,y and returns (output, elapsed seconds).
sub run {
  my ($x, $y, $row) = @_;
  local $ENV{TEST_X} = $x;
  local $ENV{TEST_Y} = $y;
  local $ENV{TEST_ROW} = $row // '';
  my $start = time();
  my $out = qx($^X -T -I$dir/lib $dir/zmtrack.pl --monitor=1 2>&1);
  my $elapsed = time() - $start;
  die "zmtrack exited ".($? >> 8).": $out" if $?;
  return ($out, $elapsed);
}

# 330,250 is in the middle 10% blind spot on 640x480, so no relative move.
my ($out, $elapsed) = run(330, 250, 'TrackDelay=1');
check('blind spot alarm sends no command', $out =~ /CMD:/ ? 'sent' : 'none', 'none');
check('blind spot alarm does not suspend motion detection',
  $out =~ /SUSPEND/ ? 'suspended' : 'untouched', 'untouched');
check('blind spot alarm does not resume (and sleep TrackDelay) motion detection',
  $out =~ /RESUME/ ? 'resumed' : 'untouched', 'untouched');
check('blind spot alarm does not wait TrackDelay',
  $elapsed < 0.8 ? 'fast' : 'waited', 'fast');

# A real relative move still suspends and resumes around the command.
($out, $elapsed) = run(600, 240, 'TrackDelay=0');
check('an alarm outside the blind spot still moves the camera',
  $out =~ /CMD: .*--command=moveRelRight/ ? 'moved' : 'none', 'moved');
check('the move is bracketed by suspend and resume',
  $out =~ /SUSPEND.*CMD:.*RESUME/s ? 'bracketed' : 'not bracketed', 'bracketed');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
