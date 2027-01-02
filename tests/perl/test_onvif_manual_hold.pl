#!/usr/bin/perl
#
# ZoneMinder::Control::ONVIF manual hold.
#
# Presets and the arrow buttons pause motion detection while the camera moves
# (unless the monitor has ModectDuringPTZ), so Track Motion does not chase the
# move.  Detection resumes once the position stops changing, plus one second.
# That wait runs in a child process, so the control server takes the next
# command straight away; a new hold ends a pending wait.  Relative moves
# (Track Motion's own) are left to zmtrack.pl, and so is detection that
# zmtrack.pl paused itself (around its Return to Home).
#
# Run as: perl tests/perl/test_onvif_manual_hold.pl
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

use HTTP::Response;
use ZoneMinder::Control::ONVIF;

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
my $resume_log = "/tmp/test_onvif_hold.$$.log";  # what a child process resumed
my $paused_file = "/tmp/test_onvif_paused.$$";    # detection paused (shared memory stand-in)
my $nodes_log = "/tmp/test_onvif_nodes.$$.log";    # GetNodes requests, from a child process too
END { unlink $resume_log, $paused_file, $nodes_log if $resume_log; }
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
  *ZoneMinder::Control::ONVIF::sendCmd = sub {
    my ($self, $path, $body, $soap_action) = @_;
    my ($action) = $soap_action =~ m{/(\w+)$};
    if ($action eq 'GetStatus') {
      my $p = @positions > 1 ? shift @positions : $positions[0];
      return undef if !$p;
      # A third element: the camera reports MoveStatus, MOVING if true.
      my $ms = @$p > 2 ? '<tt:MoveStatus><tt:PanTilt>'.($p->[2] ? 'MOVING' : 'IDLE').'</tt:PanTilt></tt:MoveStatus>' : '';
      return HTTP::Response->new(200, 'OK', undef,
        '<tt:Position><tt:PanTilt x="'.$p->[0].'" y="'.$p->[1].'"/></tt:Position>'.$ms);
    }
    # A read, like GetStatus; this camera does not list its spaces.
    if ($action eq 'GetNodes') {
      if (open(my $fh, '>>', $nodes_log)) { print $fh "GetNodes\n"; close $fh; }
      return undef;
    }
    push @events, $action;
    return HTTP::Response->new(200, 'OK', undef, '<ok/>');
  };
  *ZoneMinder::Control::ONVIF::_detectionPaused = sub {
    open(my $fh, '<', $paused_file) or return 0;
    my $v = <$fh>;
    return $v ? 1 : 0;
  };
  *ZoneMinder::Control::ONVIF::usleep = sub ($) {
    $slept += $_[0];
    Time::HiRes::usleep($_[0]) if $real_sleep;
  };
}
use Time::HiRes ();
use POSIX qw(WNOHANG);
use Fcntl ();

# The cases below check the order of events in one process: run the
# background wait inline.
my $background = \&ZoneMinder::Control::ONVIF::_inBackground;
{
  no warnings 'redefine';
  *ZoneMinder::Control::ONVIF::_inBackground = sub { my ($self, $code) = @_; $code->(); };
}

# Which way the camera counts its position is known, as after the first move.
my %known = (profileToken => '000', onvif_path => '/onvif/PTZ', sense => {Pan => 1, Tilt => 1});

sub run {
  my ($command, $params, %monitor) = @_;
  @events = ();
  $slept = 0;
  set_paused($monitor{paused} // 0);
  my $c = bless {Monitor => bless({AutoStopTimeout => 0, %monitor}, 'Test::Monitor'), %known},
    'ZoneMinder::Control::ONVIF';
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

# Slow to get going: the same position twice, but the camera says it is moving.
@positions = ([0.1, 0, 1], [0.1, 0, 1], [0.1, 0, 1], [0.3, 0, 1], [0.5, 0, 0], [0.5, 0, 0]);
run('presetGoto', {preset => 1});
check('waits while the camera reports MOVING, then one second', $slept, 5 * 300000 + 1000000);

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
my $c = bless {Monitor => bless({AutoStopTimeout => 0}, 'Test::Monitor'), %known}, 'ZoneMinder::Control::ONVIF';
@events = ();
$c->moveConUp({});
$c->moveStop({});
check('the release (moveStop) ends the hold', join(' ', @events), 'suspend ContinuousMove Stop resume');
@events = ();
$c->moveStop({});
check('a second moveStop does not resume again', join(' ', @events), 'Stop');

my $plain = bless {Monitor => {AutoStopTimeout => 0}, %known}, 'ZoneMinder::Control::ONVIF';
@events = ();
$plain->presetGoto({preset => 1});
check('no monitor object (zmcontrol direct mode): no hold', join(' ', @events), 'GotoPreset');

# The real background wait.
{
  no warnings 'redefine';
  *ZoneMinder::Control::ONVIF::_inBackground = $background;
}
sub resumed { open(my $fh, '<', $resume_log) or return 0; my @l = <$fh>; return scalar(@l); }
$real_sleep = 1;
@positions = ([0.5, 0]);
unlink $resume_log;
set_paused(0);
$c = bless {Monitor => bless({AutoStopTimeout => 0}, 'Test::Monitor'), %known}, 'ZoneMinder::Control::ONVIF';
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

# The background wait compares two positions, so it needs no scale.  It is a
# child, so a GetNodes that failed there would never count as asked, and a
# camera that hangs on it would keep detection paused longer after each arrow.
$real_sleep = 0;
@positions = ([0.5, 0]);
unlink $nodes_log;
set_paused(0);
sub nodes_asked { open(my $fh, '<', $nodes_log) or return 0; my @l = <$fh>; return scalar(@l); }
$c = bless {Monitor => bless({AutoStopTimeout => 0}, 'Test::Monitor'), profileToken => '000', onvif_path => '/onvif/PTZ'},
  'ZoneMinder::Control::ONVIF';
$c->presetGoto({preset => 1});
waitpid($c->{hold_pid}, 0);
delete $c->{hold_pid};
check('the wait after a preset does not ask for the spaces', nodes_asked(), 0);
unlink $nodes_log;
set_paused(0);
$$c{sense}{Pan} = 1;
$c->moveConUp({});  # the direction of tilt is not known, so this one asks
check('GetNodes fails at an arrow press', nodes_asked(), 1);
for (1 .. 3) {
  $c->moveStop({});
  waitpid($c->{hold_pid}, 0);
  delete $c->{hold_pid};
  set_paused(0);  # the child resumed detection
  $$c{sense}{Tilt} = 1;
  $$c{retry}{GetNodes}{at} = 0;  # the wait for the next try is over
  $c->moveConUp({});
}
check('later arrows do not ask again from the background wait', nodes_asked(), 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
