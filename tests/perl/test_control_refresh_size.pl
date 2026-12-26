#!/usr/bin/perl
#
# zmcontrol reads the monitor when it starts and then runs for days. On Auto, zmc
# changes the size meanwhile, and the modules scale map and click positions by it.
#
# Run as: perl tests/perl/test_control_refresh_size.pl
#
use strict;
use warnings;
use FindBin;

# Control.pm needs a generated ZoneMinder::Base and a database driver, so take the
# sub out of the source and compile it on its own.
sub slurp { local (@ARGV, $/) = ("$FindBin::Bin/../../$_[0]"); return scalar <>; }
my ($code) = slurp('scripts/ZoneMinder/lib/ZoneMinder/Control.pm') =~ /^(sub refreshMonitorSize \{.*?^\})/ms;
die 'refreshMonitorSize not found' if !$code;

our ($row, @asked);
sub ZoneMinder::Database::zmDbFetchOne { push @asked, $_[1]; return $row; }
eval "package ZoneMinder::Control; use strict; use warnings; $code; 1" or die $@;

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name\n  got:  $got\n  want: $want\n"; }
}

# The size and the ids asked for, after a refresh of a 640x480 monitor
sub refresh {
  my $auto = shift;
  local $row = shift;
  local @asked = ();
  my $monitor = { Id => 3, Width => 640, Height => 480, AutoResolution => $auto };
  bless({ Monitor => $monitor }, 'ZoneMinder::Control')->refreshMonitorSize();
  return "$monitor->{Width}x$monitor->{Height} asked: @asked";
}

check('a new size is used', refresh(1, { Width => 1920, Height => 1080 }), '1920x1080 asked: 3');
check('a manual size is left alone', refresh(0, { Width => 1920, Height => 1080 }), '640x480 asked: ');
check('an unknown size is not used', refresh(1, { Width => 0, Height => 0 }), '640x480 asked: 3');
check('nor a failed read', refresh(1, undef), '640x480 asked: 3');
check('no monitor is no error', eval { bless({}, 'ZoneMinder::Control')->refreshMonitorSize(); 1 } ? 'lives' : $@, 'lives');

# It has to come before the command that uses the size
my $server = slurp('scripts/zmcontrol.pl.in');
check('zmcontrol refreshes before it runs a command',
  $server =~ /\$control->refreshMonitorSize\(\);\s+my \$result = eval \{ \$control->\$command\(\$params\) \};/ ? 1 : 0, 1);

print $failures ? "FAILED\n" : "all passed\n";
exit($failures ? 1 : 0);
