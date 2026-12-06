#!/usr/bin/perl
#
# A trigger message names its monitor by id.  "01" must name the same monitor
# as "1", like the id the web UI and zmx10 send.  Before, %monitors was keyed
# by the numeric id from the database, so "01|on" looked up "01", missed, and
# the message was dropped with "Can't find monitor '01'".
#
# Run as: perl tests/perl/test_zmtrigger_zero_padded_id.pl
# ZMT_SRC=<file> points it at another copy of the template (e.g. the original).
#
use strict;
use warnings;
use FindBin;
require "$FindBin::Bin/zmtrigger_harness.pm";

my $r = run_zmtrigger(<<'EOM');
package ZmtSim;
our $max_ticks = 20;
our %rows = (
  1 => { Id => 1, Name => 'door', Deleted => 0, Capturing => 'Always', Recording => 'None', ServerId => 0 },
);
sub connect_ok { return 1; }
sub mem { my ($id, $f) = @_; return $f eq 'state' ? 1 : 0; }
our @inbox = ([ 4, '01|on|9|door|opened' ]);
1;
EOM

my @acts = grep { /^ACT (on|off|cancel) 1\b/ } @{$r->{lines}};
check('daemon ran to the end', $r->{exit} . '/' . $r->{signal}, '0/0');
check('a zero padded id triggers monitor 1', scalar(grep { /^ACT on 1\b/ } @acts), 1);
check('no monitor-not-found warning for a zero padded id',
  scalar(grep { /Can't find monitor '01'/ } @{$r->{lines}}), 0);
finish();
