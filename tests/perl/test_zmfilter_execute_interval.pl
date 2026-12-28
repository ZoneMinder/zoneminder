#!/usr/bin/perl
# The filter editor accepts an Execute Interval of 0, and zmfilter slept for
# that long between passes, so a background filter ran again and again without
# pausing. The main loop must take the interval through execute_interval(),
# which waits at least 1 second, and loading such a filter logs a warning.
# A Concurrent filter's child must not be started again while the last one runs.
use strict;
use warnings;
use FindBin;
use File::Temp ();

my $failures = 0;
sub check { my ($n, $ok) = @_; print(($ok ? 'ok' : 'FAIL')." - $n\n"); $failures++ if !$ok; }

open(my $fh, '<', "$FindBin::Bin/../../scripts/zmfilter.pl.in") or die "Can't read zmfilter.pl.in: $!";
my $src = do { local $/; <$fh> };
close($fh);

# Run the statements of the main loop that turn the filter's interval into a delay
my ($sub) = $src =~ /^(sub execute_interval\b.*?^\})/ms;
my ($block) = $src =~ /(^    \$now = time;\n    my \$elapsed .*?^  \} # end foreach filter)/ms;
die "Can't find the delay statements in zmfilter.pl.in" if !$block;
$block =~ s/^  \} # end foreach filter\z//m;

# time() is frozen for the block, so elapsed is exactly 0 and the delay is the interval
our $fake_time = 1_000_000;
BEGIN { *CORE::GLOBAL::time = sub () { $main::fake_time // CORE::time() }; }
eval 'sub Warning {} sub Debug {} sub Error {} '.($sub // '').'
sub delay_for {
  my $filter = { Name => "f", ExecuteInterval => shift, last_ran => time };
  my ($now, $delay);
'.$block.'
  return $delay;
}
1' or die $@;

foreach my $case ([0, 1], [1, 1], [3600, 3600]) {
  my ($interval, $want) = @$case;
  my $delay = delay_for($interval);
  check("ExecuteInterval $interval sleeps $want seconds (got $delay)", $delay == $want);
}
$fake_time = undef;

# A Concurrent filter starts a child on every pass. A child still running from
# the last pass must not get a second one beside it.
my ($concurrent) = $src =~ /^(my %concurrent_child;.*?^sub start_concurrent_filter\b.*?^\})/ms;
if ($concurrent) {
  eval "use POSIX; $concurrent; 1" or die $@;
  my $dir = File::Temp::tempdir(CLEANUP => 1);
  my $log = "$dir/started";
  # Stands in for zmfilter.pl: records that it started, then runs for 2 seconds
  open(my $sh, '>', "$dir/child") or die $!;
  print $sh "#!/bin/sh\necho \$\$ >> $log\nsleep 2\n";
  close($sh);
  chmod(0755, "$dir/child");
  my $count = sub { open(my $f, '<', $log) or return 0; my @l = <$f>; return scalar @l; };

  my $first = start_concurrent_filter("$dir/child", 7);
  check('the first pass starts the concurrent filter', $first > 0);
  select(undef, undef, undef, 0.5);
  my $second = start_concurrent_filter("$dir/child", 7);
  check('a pass while it still runs starts no second one', $second == 0 && $count->() == 1);
  check('another filter is started independently', start_concurrent_filter("$dir/child", 8) > 0);
  sleep(3);
  check('once it has finished the next pass starts it again', start_concurrent_filter("$dir/child", 7) > 0);
  sleep(3);
  concurrent_child_running($_) foreach (7, 8);
} else {
  check('concurrent filters are started through start_concurrent_filter', 0);
}

check("loading a filter with an interval below 1 logs a warning",
  $src =~ /^sub getFilters .*?Warning\([^;]*below the minimum of 1.*?^\} # end sub getFilters/ms);

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
