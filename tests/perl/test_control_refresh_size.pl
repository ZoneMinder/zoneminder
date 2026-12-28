#!/usr/bin/perl
#
# The control modules scale map and click positions by the monitor's Width and Height.
# Those are 0 when zmc takes the size from the camera, which can change while zmcontrol
# runs, so they are set to the size in use before each command.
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
  local $row = shift;
  local @asked = ();
  my $monitor = { Id => 3, Width => 640, Height => 480 };
  bless({ Monitor => $monitor }, 'ZoneMinder::Control')->refreshMonitorSize();
  return "$monitor->{Width}x$monitor->{Height} asked: @asked";
}

my %last = (LastWidth => 1920, LastHeight => 1080);
check('the last size seen is used when none is set', refresh({ Width => 0, Height => 0, %last }), '1920x1080 asked: 3');
check('a typed size wins', refresh({ Width => 800, Height => 600, %last }), '800x600 asked: 3');
check('an unknown size is not used', refresh({ Width => 0, Height => 0, LastWidth => 0, LastHeight => 0 }), '640x480 asked: 3');
check('nor a failed read', refresh(undef), '640x480 asked: 3');
check('no monitor is no error', eval { bless({}, 'ZoneMinder::Control')->refreshMonitorSize(); 1 } ? 'lives' : $@, 'lives');

# It has to come before the command that uses the size
my $server = slurp('scripts/zmcontrol.pl.in');
check('zmcontrol refreshes before it runs a command',
  $server =~ /\$control->refreshMonitorSize\(\);\s+my \$result = eval \{ \$control->\$command\(\$params\) \};/ ? 1 : 0, 1);

print $failures ? "FAILED\n" : "all passed\n";
exit($failures ? 1 : 0);
