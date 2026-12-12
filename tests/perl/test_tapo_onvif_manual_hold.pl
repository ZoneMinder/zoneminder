#!/usr/bin/perl
#
# ZoneMinder::Control::TapoC520WS_ONVIF manual hold.
#
# Presets and the arrow buttons pause motion detection while the camera moves
# (unless the monitor has ModectDuringPTZ), so Track Motion does not chase the
# move.  Detection resumes once the position stops changing, plus one second.
# That wait runs in a child process, so the control server takes the next
# command straight away; a new hold ends a pending wait.  Relative moves
# (Track Motion's own) are left to zmtrack.pl, and so is detection that
# zmtrack.pl paused itself (around its Return to Home).
#
# Run as: perl tests/perl/test_tapo_onvif_manual_hold.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

BEGIN {
  if (!eval { require DateTime; 1 }) {
    $INC{'DateTime.pm'} = 1;
  }
}

use ZoneMinder::Control::TapoC520WS_ONVIF;

my ($failures, $passes) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '') eq (defined $want ? $want : '')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  ".($got // '(undef)')."\n  want: ".($want // '(undef)')."\n";
  }
}

# What happened, in order: suspend, resume, and the ONVIF actions sent.
my @events;
my @positions;  # GetStatus answers, one per call; the last one repeats
my $slept = 0;
my $real_sleep = 0;  # the background cases sleep for real
my $resume_log = "/tmp/test_tapo_hold.$$.log";  # what a child process resumed
my $paused_file = "/tmp/test_tapo_paused.$$";    # detection paused (shared memory stand-in)
END { unlink $resume_log, $paused_file if $resume_log; }
sub set_paused { open(my $fh, '>', $paused_file) or die "$paused_file: $!"; print $fh $_[0]; close $fh; }
{
  package Test::Monitor;
  sub suspendMotionDetection { push @events, 'suspend'; main::set_paused(1); }
  sub resumeMotionDetection {
    push @events, 'resume';
    main::set_paused(0);
    if (open(my $fh, '>>', $resume_log)) { print $fh "resume\n"; close $fh; }
  }
}
{
  no warnings 'redefine';
  *ZoneMinder::Control::TapoC520WS_ONVIF::sendCmd = sub {
    my ($self, $cmd, $body, $type) = @_;
    my ($action) = $type =~ m{/wsdl/(\w+)"};
    if ($action eq 'GetStatus') {
      my $p = @positions > 1 ? shift @positions : $positions[0];
      return 0 if !$p;
      $self->{last_response} = '<tt:Position><tt:PanTilt x="'.$p->[0].'" y="'.$p->[1].'"/></tt:Position>';
      return 1;
    }
    push @events, $action;
    return 1;
  };
  *ZoneMinder::Control::TapoC520WS_ONVIF::_detectionPaused = sub {
    open(my $fh, '<', $paused_file) or return 0;
    my $v = <$fh>;
    return $v ? 1 : 0;
  };
  *ZoneMinder::Control::TapoC520WS_ONVIF::usleep = sub ($) {
    $slept += $_[0];
    Time::HiRes::usleep($_[0]) if $real_sleep;
  };
}
use Time::HiRes ();
use POSIX qw(WNOHANG);
use Fcntl ();

# The cases below check the order of events in one process: run the
# background wait inline.
my $background = \&ZoneMinder::Control::TapoC520WS_ONVIF::_inBackground;
{
  no warnings 'redefine';
  *ZoneMinder::Control::TapoC520WS_ONVIF::_inBackground = sub { my ($self, $code) = @_; $code->(); };
}

sub run {
  my ($command, $params, %monitor) = @_;
  @events = ();
  $slept = 0;
  set_paused($monitor{paused} // 0);
  my $c = bless {Monitor => bless({AutoStopTimeout => 0, %monitor}, 'Test::Monitor')},
    'ZoneMinder::Control::TapoC520WS_ONVIF';
  $c->$command($params // {});
  return join(' ', @events);
}

@positions = ([0.5, 0]);
check('presetGoto holds detection around the move',
  run('presetGoto', {preset => 2}), 'suspend GotoPreset resume');
check('presetGoto resumes after about one second once still', $slept >= 1000000 && $slept < 2000000 ? 1 : 0, 1);
check('presetHome holds detection around the move',
  run('presetHome'), 'suspend GotoHomePosition resume');

@positions = ([0.1, 0], [0.3, 0], [0.5, 0], [0.5, 0]);
run('presetGoto', {preset => 1});
check('waits while the position still changes, then one second', $slept, 3 * 300000 + 1000000);

@positions = (undef);
check('position unreadable: still resumes', run('presetGoto', {preset => 1}), 'suspend GotoPreset resume');

@positions = ([0.5, 0]);
check('ModectDuringPTZ: no hold',
  run('presetGoto', {preset => 2}, ModectDuringPTZ => 1), 'GotoPreset');
check('an arrow with Auto Stop Timeout holds until the stop',
  run('moveConRight', {}, AutoStopTimeout => 500000), 'suspend ContinuousMove Stop resume');
check('an arrow without Auto Stop Timeout keeps holding',
  run('moveConLeft'), 'suspend ContinuousMove');
check('Track Motion relative moves are not held',
  run('moveRelRight', {panstep => 10}), 'RelativeMove');
check('detection paused by something else (zmtrack.pl Return): no hold, no resume',
  run('presetHome', {}, paused => 1), 'GotoHomePosition');

set_paused(0);
my $c = bless {Monitor => bless({AutoStopTimeout => 0}, 'Test::Monitor')}, 'ZoneMinder::Control::TapoC520WS_ONVIF';
@events = ();
$c->moveConUp({});
$c->moveStop({});
check('the release (moveStop) ends the hold', join(' ', @events), 'suspend ContinuousMove Stop resume');
@events = ();
$c->moveStop({});
check('a second moveStop does not resume again', join(' ', @events), 'Stop');

my $plain = bless {Monitor => {AutoStopTimeout => 0}}, 'ZoneMinder::Control::TapoC520WS_ONVIF';
@events = ();
$plain->presetGoto({preset => 1});
check('no monitor object (zmcontrol direct mode): no hold', join(' ', @events), 'GotoPreset');

# The real background wait.
{
  no warnings 'redefine';
  *ZoneMinder::Control::TapoC520WS_ONVIF::_inBackground = $background;
}
sub resumed { open(my $fh, '<', $resume_log) or return 0; my @l = <$fh>; return scalar(@l); }
$real_sleep = 1;
@positions = ([0.5, 0]);
unlink $resume_log;
set_paused(0);
$c = bless {Monitor => bless({AutoStopTimeout => 0}, 'Test::Monitor')}, 'ZoneMinder::Control::TapoC520WS_ONVIF';
@events = ();
my $t0 = Time::HiRes::time();
$c->presetGoto({preset => 1});
my $took = Time::HiRes::time() - $t0;
check('presetGoto returns without waiting for the camera to settle', $took < 0.5 ? 1 : 0, 1);
my $pid = $c->{hold_pid} // 0;
check('the wait runs in a child process', $pid > 0 ? 1 : 0, 1);
waitpid($pid, 0) if $pid > 0;
check('the child exits cleanly', $pid > 0 ? $? : -1, 0);
check('the child resumes detection', resumed(), 1);

unlink $resume_log;
@events = ();
$c->presetGoto({preset => 2});
$pid = $c->{hold_pid} // 0;
$c->moveConUp({});
check('a new hold ends the pending wait first', ($pid > 0 and !kill(0, $pid)) ? 1 : 0, 1);
check('the ended wait did not resume detection', resumed(), 0);
check('the new hold keeps the pause it took over', join(' ', @events), 'suspend GotoPreset ContinuousMove');
$c->moveStop({});
$pid = $c->{hold_pid} // 0;
waitpid($pid, 0) if $pid > 0;
check('the release resumes once', resumed(), 1);

# A finished wait is reaped by the next command, not left a zombie until the
# next hold.
unlink $resume_log;
@events = ();
$c->presetGoto({preset => 1});
$pid = $c->{hold_pid} // 0;
sub zombie {
  open(my $fh, '<', "/proc/$_[0]/stat") or return 0;
  my $stat = <$fh>;
  return $stat =~ /\) Z /;
}
my $deadline = Time::HiRes::time() + 10;
Time::HiRes::usleep(50000) while !zombie($pid) and Time::HiRes::time() < $deadline;
$c->_holdReap;
check('a finished wait is reaped', (!exists $c->{hold_pid} and waitpid($pid, WNOHANG) == -1) ? 1 : 0, 1);

# The wait must not keep zmcontrol's lock: a flock is shared with a child, and
# a restarted control server would be refused until the wait ends.
my $lock_path = "/tmp/zmcontrol-$$.lock";
open(my $lock, '>', $lock_path) or die "$lock_path: $!";
flock($lock, Fcntl::LOCK_EX() | Fcntl::LOCK_NB()) or die "flock: $!";
@positions = ([0.1, 0], [0.2, 0], [0.3, 0], [0.4, 0], [0.4, 0]);
$c->presetGoto({preset => 1});
$pid = $c->{hold_pid} // 0;
close($lock);
open(my $again, '>', $lock_path) or die "$lock_path: $!";
# The child lets go as soon as it starts; it then waits a second or more.
my $got = 0;
$deadline = Time::HiRes::time() + 0.5;
until (($got = flock($again, Fcntl::LOCK_EX() | Fcntl::LOCK_NB()) ? 1 : 0) or Time::HiRes::time() > $deadline) {
  Time::HiRes::usleep(20000);
}
check('the wait does not hold the control server lock', $got, 1);
check('(the wait was still running)', ($pid > 0 and kill(0, $pid) and !zombie($pid)) ? 1 : 0, 1);
close($again);
waitpid($pid, 0) if $pid > 0;
delete $c->{hold_pid};
unlink $lock_path;

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
