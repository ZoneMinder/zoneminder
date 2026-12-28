#!/usr/bin/perl
#
# zmc can't map shared memory until it knows the size of the picture, and an Ffmpeg
# monitor without a Width and Height gets that from its camera. While a new camera is offline there
# is no shared memory, and zmwatch restarted zmc for it every ZM_WATCH_MAX_DELAY.
#
# The check pass over one monitor is extracted from scripts/zmwatch.pl.in and
# WaitingForResolution and CaptureSize from ZoneMinder/Monitor.pm. They run with stubbed shared
# memory. Set ZMWATCH_SOURCE to test another copy.
#
use strict;
use warnings;
use FindBin;

sub slurp {
  open(my $fh, '<', $_[0]) or die "Cannot open $_[0]: $!";
  local $/;
  return <$fh>;
}

my $root = "$FindBin::Bin/../..";
my $src = $ENV{ZMWATCH_SOURCE} // "$root/scripts/zmwatch.pl.in";
slurp($src) =~ /(foreach my \$monitor \(.*?\) \{\n.*?\} # end foreach monitor)/s
  or die "Cannot find the monitor loop in $src";
my $loop = $1;
$loop =~ s/^foreach my \$monitor \(.*?\) \{/foreach my \$monitor (\@main::monitors) {/;

slurp("$root/scripts/ZoneMinder/lib/ZoneMinder/Monitor.pm") =~ /^(sub CaptureSize \{.*?^\}).*?^(sub WaitingForResolution \{.*?^\})/ms
  or die 'Cannot find CaptureSize and WaitingForResolution in Monitor.pm';
my $method = "$1\n$2";

our ($stall_grace, %Config, $start_time, %seen_healthy, %no_shared_data_since, %recovered_before);
our (@monitors, @restarts);
sub Debug {} sub Info {} sub Warning {} sub Error {}
sub WarningImportance {}
sub zmMemVerify { return 0; }
sub zmMemRead { die 'read shared memory that is not there'; }
sub zmGetLastWriteTime { return 0; }
sub zmGetLastReadTime { return 0; }
sub zmGetStartupTime { return 0; }
sub close_abandoned_events {}

package FakeMonitor;
sub new { my ($c, %a) = @_; return bless {Id => 1, Name => 'cam', Type => 'Ffmpeg', Capturing => 'Always', %a}, $c; }
sub control { push @main::restarts, $_[1]; }
eval "$method; 1" or die "Cannot compile the methods: $@";

package main;
eval "sub run_pass { $loop\n}\n; 1" or die "Cannot compile extracted loop: $@";

my ($failures, $passes) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) { $passes++; print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name\n  got:  $got\n  want: $want\n"; }
}

# Restarts of a monitor that has had no shared data for 10 minutes.
sub restarts {
  %Config = (ZM_WATCH_MAX_DELAY => 45, ZM_WATCH_CHECK_INTERVAL => 10);
  $start_time = time() - 3600;   # zmwatch has been running a long time
  %seen_healthy = (); %recovered_before = ();
  %no_shared_data_since = (1 => time() - 600);
  $stall_grace = 0;
  @restarts = ();
  @monitors = (FakeMonitor->new(@_));
  run_pass();
  return scalar @restarts;
}

my %unseen = (Width => 0, Height => 0, LastWidth => 0, LastHeight => 0);
check('a monitor whose size is not known yet is left alone', restarts(%unseen), 0);

# The camera has just come online: zmc now knows the size and has connected.
@{$monitors[0]}{'LastWidth', 'LastHeight'} = (640, 480);
run_pass();
check('and gets the usual time to start once it is', scalar @restarts, 0);

check('a monitor whose camera was seen before is restarted',
  restarts(%unseen, LastWidth => 640, LastHeight => 480), 1);
check('so is one with a typed size', restarts(%unseen, Width => 640, Height => 480), 1);
check('and one of a type that needs a typed size', restarts(%unseen, Type => 'Remote'), 1);
check('but not a Local one, which takes its device\'s size', restarts(%unseen, Type => 'Local'), 0);

sub size { return join('x', FakeMonitor->new(@_)->CaptureSize()); }
my %last = (LastWidth => 1920, LastHeight => 1080);
check('a typed size is the capture size', size(%last, Width => 640, Height => 480), '640x480');
check('without one it is the last size seen', size(%unseen, %last), '1920x1080');
check('half a size counts as none', size(%unseen, %last, Width => 640), '1920x1080');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
