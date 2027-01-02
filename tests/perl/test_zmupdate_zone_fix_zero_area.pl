#!/usr/bin/perl
# Regression test for --zone-fix in scripts/zmupdate.pl.in: zones with zero
# area (e.g. auto-resolution monitors with 0x0 dimensions or degenerate bounds)
# must be skipped instead of crashing with illegal division by zero.
use strict;
use warnings;
use FindBin;

my $path = "$FindBin::Bin/../../scripts/zmupdate.pl.in";
open(my $fh, '<', $path) or die "Cannot read $path: $!";
my $src = do { local $/; <$fh> };
close($fh);

my ($loop) = $src =~ /(foreach my \$zone \( \@zones \) \{.*?\n  \})/s
  or die "zoneFix foreach loop not found in $path";

my @warnings;
sub Warning { push @warnings, $_[0]; }

my @executed;
package FakeSth {
  sub new { return bless {}, shift; }
  sub execute {
    my ($self, @args) = @_;
    push @executed, \@args;
    return 1;
  }
}

my $sth = FakeSth->new();
my @zones = (
  {
    Id => 1, MonitorWidth => 0, MonitorHeight => 0,
    LoX => 0, HiX => 100, LoY => 0, HiY => 100,
    MinAlarmPixels => 5, MaxAlarmPixels => 50,
    MinFilterPixels => 5, MaxFilterPixels => 50,
    MinBlobPixels => 5, MaxBlobPixels => 50,
  },
  {
    Id => 2, MonitorWidth => 640, MonitorHeight => 480,
    LoX => 50, HiX => 50, LoY => 0, HiY => 100,
    MinAlarmPixels => 5, MaxAlarmPixels => 50,
    MinFilterPixels => 5, MaxFilterPixels => 50,
    MinBlobPixels => 5, MaxBlobPixels => 50,
  },
  {
    Id => 3, MonitorWidth => 640, MonitorHeight => 480,
    LoX => 0, HiX => 50, LoY => 0, HiY => 100,
    MinAlarmPixels => 5, MaxAlarmPixels => 50,
    MinFilterPixels => 5, MaxFilterPixels => 50,
    MinBlobPixels => 5, MaxBlobPixels => 50,
  },
);

eval $loop;
die "zoneFix loop died: $@" if $@;

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  print(($ok ? 'ok' : 'FAIL') . " - $name\n");
  $failures++ if !$ok;
}

check('only non-zero area zone updated', @executed == 1 && $executed[0][6] == 3);
check('valid zone scaled by monitor_area/zone_area', @executed == 1 && $executed[0][0] == 10);
check('warnings logged for both zero-area zones', @warnings == 2);
exit($failures ? 1 : 0);
