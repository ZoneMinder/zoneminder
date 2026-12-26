#!/usr/bin/perl
#
# zmc can't map shared memory until it knows the size of the picture, and a
# monitor on Auto gets that from its camera. While a new camera is offline there
# is no shared memory, and zmwatch restarted zmc for it every ZM_WATCH_MAX_DELAY.
#
# The check pass over one monitor is extracted from scripts/zmwatch.pl.in and
# WaitingForResolution from ZoneMinder/Monitor.pm. Both run with stubbed shared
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

slurp("$root/scripts/ZoneMinder/lib/ZoneMinder/Monitor.pm") =~ /^(sub WaitingForResolution \{.*?^\})/ms
  or die 'Cannot find WaitingForResolution in Monitor.pm';
my $method = $1;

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
eval "$method; 1" or die "Cannot compile WaitingForResolution: $@";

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

check('an Auto monitor whose size is not known is left alone',
  restarts(AutoResolution => 1, Width => 0, Height => 0), 0);

# The camera has just come online: zmc now knows the size and is about to connect.
$monitors[0]{Width} = 640; $monitors[0]{Height} = 480;
run_pass();
check('and gets the usual time to start once its size is known', scalar @restarts, 0);

check('an Auto monitor with a size is restarted',
  restarts(AutoResolution => 1, Width => 640, Height => 480), 1);
check('a manual monitor is restarted whatever its size',
  restarts(AutoResolution => 0, Width => 0, Height => 0), 1);
check('Auto counts as off for a type that does not support it',
  restarts(AutoResolution => 1, Width => 0, Height => 0, Type => 'Remote'), 1);
check('a monitor from before the column was added is restarted',
  restarts(Width => 0, Height => 0), 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
