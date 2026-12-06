#!/usr/bin/perl
# ZM_WATCH_CHECK_INTERVAL accepts 0 on the Options page, in the API and in the
# config files. zmwatch used it raw for the database reconnect pause and the
# main check sleep, so sleep(0) made both loops run back to back, hammering the
# database and burning CPU. The script must read the option through
# check_interval(), which falls back to 10 seconds below 1.
# Set ZMWATCH_SOURCE to test another copy of zmwatch.pl.in.
use strict;
use warnings;
use FindBin;

my $path = $ENV{ZMWATCH_SOURCE} // "$FindBin::Bin/../../scripts/zmwatch.pl.in";
open(my $fh, '<', $path) or die "Can't open $path: $!";
my $source = do { local $/; <$fh> };
close($fh);

my ($pass, $fail) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) { $pass++; print "ok - $name\n"; }
  else { $fail++; print "FAIL - $name\n  got:  $got\n  want: $want\n"; }
}

my @warnings;
{
  no strict 'refs';
  *{'main::Warning'} = sub { push @warnings, join('', @_) };
}

my ($sub) = $source =~ /^(sub check_interval\b.*?^\})/ms;
check('zmwatch defines sub check_interval', defined($sub) ? 1 : 0, 1);
if ($sub) {
  eval "$sub; 1" or die "Cannot compile check_interval: $@";

  my @cases = (
    [0,      10],
    [undef,  10],
    ['',     10],
    [-3,     10],
    ['abc',  10],
    [0.5,    10],
    [1,       1],
    ['15',   15],
    [3600, 3600],
  );
  for my $case (@cases) {
    my ($value, $want) = @$case;
    my $label = defined($value) ? "'$value'" : 'undef';
    @warnings = ();
    my $got = check_interval($value);
    check("check_interval($label) is $want", $got, $want);
    if (defined($value) and $value =~ /^\d+$/ and $value >= 1) {
      check("check_interval($label) does not warn", scalar(@warnings), 0);
    } else {
      check("check_interval($label) warns naming the option and 10",
        (@warnings == 1 && $warnings[0] =~ /ZM_WATCH_CHECK_INTERVAL/ && $warnings[0] =~ /\b10\b/) ? 1 : 0, 1);
    }
  }
}

# Every sleep in the daemon must use the clamped interval, not the raw option.
my @sleeps = $source =~ /^\s*sleep\s*\(([^;]*)\);/mg;
check('zmwatch has two sleeps', scalar(@sleeps), 2);
for my $arg (@sleeps) {
  check("sleep argument '$arg' is not the raw option",
    $arg =~ /\$Config\{ZM_WATCH_CHECK_INTERVAL\}/ ? 0 : 1, 1);
}
my @reads = grep { /\$Config\{ZM_WATCH_CHECK_INTERVAL\}/ } split /\n/, $source;
check('the option is read exactly once', scalar(@reads), 1);

print "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
