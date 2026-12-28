#!/usr/bin/perl
#
# A TERM/HUP to zmonvif-trigger must stop the subscription child and exit.
# The shutdown handler used to call confess(); that die ran the $SIG{__DIE__}
# hook, which called the handler again, so a signal re-entered shutdown
# instead of reaching exit(0).
#
# The handler is extracted from the script and run in a forked child with
# kill/waitpid stubbed out, so the test never signals or reaps a real process.
# A second confess ends the child with status 3, reporting the re-entry before
# it can recurse without bound.
#
# Run as: perl tests/perl/test_onvif_trigger_shutdown.pl
#
use strict;
use warnings;
use FindBin;
use POSIX ();

my $file = $ARGV[0] // "$FindBin::Bin/../../scripts/zmonvif-trigger.pl.in";
open(my $fh, '<', $file) or die "Can't open $file: $!";
my $src = do { local $/; <$fh> };
close($fh);

$src =~ /^(sub handler \{.*?^\})/ms or die 'sub handler not found';
my $handler_src = $1;
$src =~ /^(\$SIG\{__DIE__\} = .*?;)\s*$/m or die '__DIE__ handler not found';
my $die_src = $1;

my ($passes, $failures) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '<undef>') eq (defined $want ? $want : '<undef>')) {
    $passes++; print "ok - $name\n";
  } else {
    $failures++; print "NOT OK - $name: got '".(defined $got ? $got : '<undef>')."' want '".(defined $want ? $want : '<undef>')."'\n";
  }
}

our $daemon_pid;

my $pid = fork();
die "fork: $!" unless defined $pid;

if (!$pid) {
  open(STDOUT, '>', '/dev/null') or POSIX::_exit(4);
  open(STDERR, '>', '/dev/null') or POSIX::_exit(4);
  $SIG{ALRM} = sub { POSIX::_exit(3) };
  alarm(5);

  my $confess_calls = 0;
  sub confess {
    $confess_calls++;
    POSIX::_exit(3) if $confess_calls > 1;
    die "shutdown handler re-entered itself\n";
  }

  no warnings qw(once redefine);
  *CORE::GLOBAL::kill = sub { return 1; };
  *CORE::GLOBAL::waitpid = sub { return $_[0]; };

  sub Info {}
  $daemon_pid = 424242;
  eval "no strict;\n$handler_src\n$die_src\n1;" or POSIX::_exit(4);
  handler('TERM');
  POSIX::_exit(5);
}

my $reaped = 0;
for (1 .. 100) {
  my $r = waitpid($pid, POSIX::WNOHANG());
  if ($r == $pid) { $reaped = 1; last; }
  select undef, undef, undef, 0.05;
}
if (!$reaped) {
  kill 'KILL', $pid;
  waitpid($pid, 0);
}

my $exit = $? >> 8;
my $sig = $? & 127;
check('shutdown handler exits instead of recursing', "$exit/$sig", '0/0');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
