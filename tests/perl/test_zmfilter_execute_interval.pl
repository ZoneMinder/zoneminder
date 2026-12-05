#!/usr/bin/perl
# The filter editor accepts an Execute Interval of 0, and zmfilter slept for
# that long between passes, so a background filter ran again and again without
# pausing. The main loop must take the interval through execute_interval(),
# which waits at least 1 second, and loading such a filter logs a warning.
use strict;
use warnings;
use FindBin;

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

eval 'sub Warning {} sub Debug {} '.($sub // '').'
sub delay_for {
  my $filter = { Name => "f", ExecuteInterval => shift, last_ran => time };
  my ($now, $delay);
'.$block.'
  return $delay;
}
1' or die $@;

# last_ran is the current second, so elapsed is 0, or 1 across a second boundary
foreach my $case ([0, 1], [1, 1], [3600, 3600]) {
  my ($interval, $want) = @$case;
  my $delay = delay_for($interval);
  check("ExecuteInterval $interval sleeps about $want seconds (got $delay)", ($delay <= $want and $delay >= ($want > 1 ? $want - 1 : 1)));
}

check("loading a filter with an interval below 1 logs a warning",
  $src =~ /^sub getFilters .*?Warning\([^;]*below the minimum of 1.*?^\} # end sub getFilters/ms);

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
