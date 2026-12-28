#!/usr/bin/perl
#
# Tests for scripts/zmonvif-trigger.pl.in: xs_duration for day-long values,
# notification handling (State instead of IsMotion, missing Rule, unknown
# monitor), a failed subscription or renewal not killing the daemon, and
# -v being a plain flag.
#
# Run as: perl tests/perl/test_onvif_trigger.pl
#
use strict;
use warnings;
use FindBin;
use Getopt::Long qw(:config no_auto_abbrev no_ignore_case bundling);

my $root = $ENV{ZM_TEST_ROOT} || "$FindBin::Bin/../..";
my $file = "$root/scripts/zmonvif-trigger.pl.in";
open(my $fh, '<', $file) or die "Can't open $file: $!";
my $src = do { local $/; <$fh> };
close($fh);

sub extract {
  my ($name) = @_;
  $src =~ /^(sub \Q$name\E \{.*?^\})/ms or die "sub $name not found";
  return $1;
}

my @warnings;
use constant SUBSCRIPTION_RENEW_INTERVAL => 60;
use constant SUBSCRIPTION_RENEW_EARLY => 5;
sub Debug {}
sub Info {}
sub Warning { push @warnings, $_[0]; }

my $handler_called = 0;
$SIG{__DIE__} = sub { $handler_called++; };   # stands in for the daemon's exit handler

my $sub_calls = 0;
my $fail_subscribe = 0;
my $fail_renew = 0;
my $renew_error = "renew fault\n";
my $renew_calls = 0;
sub subscribe { $sub_calls++; die "no events service\n" if $fail_subscribe; return 'svc'.$sub_calls; }
sub renew { $renew_calls++; die $renew_error if $fail_renew; }

# The helpers and the $zm argument to renew_monitor are part of the fix these
# checks guard. Extract and call them only when the script has them, so the
# same test shows the old behaviour as failures instead of dying.
my $has_state_helpers = $src =~ /^sub onvif_value_is_inactive \{/m;
my $renew_has_zm = $src =~ /^sub renew_monitor \{\s*my \(\$zm,/m;

my @subs = qw(xs_duration handle_notification subscribe_monitor renew_monitor);
unshift @subs, qw(onvif_value_is_inactive onvif_state_item_name) if $has_state_helpers;

eval join("\n", map { extract($_) } @subs) . "\n1;"
  or die $@;

sub call_renew {
  my ($zm, $monitor, $localaddr, $transport) = @_;
  return $renew_has_zm ? renew_monitor($zm, $monitor, $localaddr, $transport)
                       : renew_monitor($monitor, $localaddr, $transport);
}

my ($passes, $failures) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '<undef>') eq (defined $want ? $want : '<undef>')) {
    $passes++; print "ok - $name\n";
  } else {
    $failures++; print "NOT OK - $name: got '".(defined $got ? $got : '<undef>')."' want '".(defined $want ? $want : '<undef>')."'\n";
  }
}

# xs_duration
check('duration 65s', xs_duration(65), 'PT1M5S');
check('duration 1h', xs_duration(3600), 'PT1H');
check('duration 1 day', xs_duration(86400), 'P1DT');
check('duration 2 days 3h', xs_duration(2*86400+3*3600), 'P2DT3H');

# notifications
package FakeZM;
sub new { return bless { calls => [] }, shift; }
sub monitors { return (1 => { Id => 1 }); }
sub eventOn { my $s = shift; push @{$s->{calls}}, join('/', 'on', @_); }
sub eventOff { my $s = shift; push @{$s->{calls}}, join('/', 'off', @_); }
sub raised { return $_[0]{raised}; }
package main;

sub notify {
  my ($id, $source, $data, $operation) = @_;
  my $zm = FakeZM->new();
  handle_notification($zm, $id, 'tns1:RuleEngine/x', 't', $source, $data, $operation);
  return join(',', @{$zm->{calls}});
}
check('IsMotion true', notify(1, {Rule => 'r'}, {IsMotion => 'true'}), 'on/1/100/r/t');
check('IsMotion false', notify(1, {Rule => 'r'}, {IsMotion => 'false'}), 'off/1/100/r/t');
check('State true', notify(1, {Rule => 'r'}, {State => 'true'}), 'on/1/100/r/t');
check('State false', notify(1, {Rule => 'r'}, {State => 'false'}), 'off/1/100/r/t');
check('no Rule uses topic', notify(1, {}, {IsMotion => 'true'}), 'on/1/100/tns1:RuleEngine/x/t');
check('no state ignored', notify(1, {Rule => 'r'}, {}), '');
check('Deleted ends the alarm without data', notify(1, {Rule => 'r'}, {}, 'Deleted'), 'off/1/100/r/t');
check('unknown monitor ignored', notify(7, {Rule => 'r'}, {IsMotion => 'true'}), '');

# subscribe / renew failures
my $transport = 'tr';
my $client = FakeClient->new();
package FakeClient;
sub new { return bless {}, shift; }
sub get_endpoint { return $_[0]; }
sub set_transport { }
package main;

my $m = { Id => 3, onvif_client => $client };
@warnings = ();
$fail_subscribe = 1;
$handler_called = 0;
my $ok = eval { subscribe_monitor($m, 'a:1', $transport); 1 };
check('failed subscription survives', $ok ? 1 : 0, 1);
check('die handler not triggered', $handler_called, 0);
check('failed subscription warns', scalar(@warnings), 1);
check('no submgr after failure', defined $m->{submgr_svc} ? 'set' : 'unset', 'unset');

$fail_subscribe = 0;
subscribe_monitor($m, 'a:1', $transport);
check('subscription stored', $m->{submgr_svc}, 'svc'.$sub_calls);

$fail_renew = 1;
my $before = $sub_calls;
$handler_called = 0;
my $zm = FakeZM->new();
$zm->{raised} = 1;
$ok = eval { call_renew($zm, $m, 'a:1', $transport); 1 };
check('failed renewal survives', $ok ? 1 : 0, 1);
check('die handler not triggered by renewal', $handler_called, 0);
check('failed renewal resubscribes', $sub_calls, $before + 1);
check('failed renewal clears the alarm', join(',', @{$zm->{calls}}),
  'off/3/100/ONVIF subscription lost/');

# Without an alarm of ours, eventOff would end whatever else is running
$zm = FakeZM->new();
$zm->{raised} = 0;
call_renew($zm, $m, 'a:1', $transport);
check('failed renewal with no alarm raised makes no call', join(',', @{$zm->{calls}}), '');

# The record of a raised alarm is visible to the other process
{
  require File::Temp;
  local $ZoneMinder::Config::Config{ZM_PATH_SOCKS} = File::Temp::tempdir(CLEANUP => 1);
  eval join("\n", map { $src =~ /^  (sub \Q$_\E \{.*?^  \})/ms ? $1 : die "sub $_ not found" }
    qw(alarm_marker raised mark_raised)) . "\n1;" or die $@;
  check('nothing raised at first', raised(undef, 3), 0);
  mark_raised(3, 1);
  check('a raised alarm is recorded', raised(undef, 3), 1);
  check('only for its monitor', raised(undef, 4), 0);
  mark_raised(3, 0);
  check('and cleared when it ends', raised(undef, 3), 0);
}
$src =~ /sub eventOn \{.*?mark_raised\(\$monitorId, 1\);.*?sub eventOff \{.*?mark_raised\(\$monitorId, 0\);/s
  ? check('eventOn and eventOff keep the record', 1, 1) : check('eventOn and eventOff keep the record', 0, 1);

$fail_renew = 1;
$renew_error = "ActionNotSupported\n";
$before = $sub_calls;
$zm = FakeZM->new();
call_renew($zm, $m, 'a:1', $transport);
check('renewal not supported keeps the alarm', join(',', @{$zm->{calls}}), '');
check('renewal not supported still resubscribes', $sub_calls, $before + 1);

$fail_renew = 0;
$renew_error = "renew fault\n";
$before = $sub_calls;
$zm = FakeZM->new();
call_renew($zm, $m, 'a:1', $transport);
check('successful renewal keeps the alarm', join(',', @{$zm->{calls}}), '');

delete $m->{submgr_svc};
$before = $sub_calls;
call_renew($zm, $m, 'a:1', $transport);
check('missing subscription retried', $sub_calls, $before + 1);

# -v is a flag
my ($verbose, $localaddr) = (0);
@ARGV = ('-v', '-l', '1.2.3.4:5');
GetOptions('local-addr|l=s' => \$localaddr, 'verbose|v+' => \$verbose);
check('-v does not eat next option', $localaddr, '1.2.3.4:5');
check('-v counted', $verbose, 1);
$src =~ /'verbose\|v\+'/ ? check('script declares -v as flag', 1, 1) : check('script declares -v as flag', 0, 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
