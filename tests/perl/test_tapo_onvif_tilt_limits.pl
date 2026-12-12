#!/usr/bin/perl
#
# ZoneMinder::Control::TapoC520WS_ONVIF tilt limits on the arrow buttons.
#
# Min/Max Tilt Range only cut Track Motion's relative moves short; the Up and
# Down arrows (ContinuousMove) still went to the end of the travel.
#
# With a limit set, Up/Down become a RelativeMove that ends at the limit (a
# Stop, on release or Auto Stop Timeout, still ends it early); the diagonals
# toward a limit only pan.  Without a limit the arrows are unchanged.
#
# Run as: perl tests/perl/test_tapo_onvif_tilt_limits.pl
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

my @sent;
my $position;  # [x, y] of the stub camera, tilt -1 fully down; undef: GetStatus fails
my @warnings;
{
  no warnings 'redefine';
  *ZoneMinder::Control::TapoC520WS_ONVIF::sendCmd = sub {
    my ($self, $cmd, $body, $type) = @_;
    if ($body =~ /<GetStatus /) {
      return 0 if !$position;
      $self->{last_response} = '<tt:Position><tt:PanTilt x="'.$position->[0].'" y="'.(-$position->[1]).'"/></tt:Position>';  # tilt upside down, as the C520WS reports it
      return 1;
    }
    push @sent, $body;
    return 1;
  };
  *ZoneMinder::Control::TapoC520WS_ONVIF::Warning = sub { push @warnings, $_[0]; };
}

sub control { return bless {Monitor => {AutoStopTimeout => 0}, @_}, 'ZoneMinder::Control::TapoC520WS_ONVIF'; }

# Sends one command, returns what reached the camera: "Rel x,y", "Con x,y", "nothing".
sub run {
  my ($command, %control) = @_;
  @sent = ();
  my $c = control(%control);
  $c->$command({});
  return 'nothing' if !@sent;
  return join ' ', map {
    my $b = $_;
    # Relative tilt as the C520WS takes it, upside down: shown negative = down.
    $b =~ m{<RelativeMove .*?<PanTilt x="([^"]*)" y="([^"]*)"}s ? "Rel $1,".($2 == 0 ? $2 : sprintf('%.4f', -$2))
      : $b =~ m{<ContinuousMove .*?<PanTilt x="([^"]*)" y="([^"]*)"}s ? "Con $1,$2"
      : $b =~ m{<Stop } ? 'Stop' : 'other';
  } @sent;
}

my %floor = (MinTiltRange => -20);
my %ceiling = (MaxTiltRange => 50);

$position = [0.5, -0.125];
check('no limit: Down arrow unchanged',           run('moveConDown'),                 'Con 0,-0.5');
check('no limit: Down-Left arrow unchanged',      run('moveConDownLeft'),             'Con -0.5,-0.5');
check('floor: Down arrow stops at Min Tilt Range', run('moveConDown', %floor),        'Rel 0,-0.0750');
check('floor: Up arrow unchanged',                run('moveConUp', %floor),           'Con 0,0.5');
check('floor: Down-Left only pans',               run('moveConDownLeft', %floor),     'Con -0.5,0');
check('floor: Down-Right only pans',              run('moveConDownRight', %floor),    'Con 0.5,0');
check('floor: Up-Left unchanged',                 run('moveConUpLeft', %floor),       'Con -0.5,0.5');
check('ceiling: Up arrow stops at Max Tilt Range', run('moveConUp', %ceiling),        'Rel 0,0.6250');
check('ceiling: Up-Right only pans',              run('moveConUpRight', %ceiling),    'Con 0.5,0');
check('ceiling: Down arrow unchanged',            run('moveConDown', %ceiling),       'Con 0,-0.5');

$position = [0.5, -0.2];
check('at the floor: Down arrow does not move',   run('moveConDown', %floor),         'nothing');
$position = [0.5, -0.3];
check('below the floor: Down arrow does not move', run('moveConDown', %floor),        'nothing');
check('below the floor: Up arrow still moves',    run('moveConUp', %floor),           'Con 0,0.5');

$position = undef;
@warnings = ();
check('position unreadable: Down arrow does not tilt', run('moveConDown', %floor),    'nothing');
check('position unreadable: a warning is logged', scalar(@warnings), 1);

check('Left arrow unchanged',                      run('moveConLeft', %floor),         'Con -0.49,0');
check('Right arrow unchanged',                     run('moveConRight', %floor),        'Con 0.49,0');
check('Min above Max: no limit',
  run('moveConDown', MinTiltRange => 50, MaxTiltRange => -50), 'Con 0,-0.5');
@warnings = ();
run('moveConDown', MinTiltRange => 50, MaxTiltRange => -50);
check('Min above Max: a warning is logged', scalar(@warnings), 1);
check('Min above Max: Track Motion not limited either',
  run('moveRelDown', MinTiltRange => 50, MaxTiltRange => -50), 'Rel 0,-0.1000');

# The user's C520WS at its floor: Min Tilt Range 1, camera at the view it was
# set from (GetStatus y=-0.015625, so tilt +0.015625).
$position = [0.476190, 0.015625];
check('C520WS just above Min Tilt Range 1: Down arrow moves only to the floor',
  run('moveConDown', MinTiltRange => 1), 'Rel 0,-0.0056');
$position = [0.476190, 0.5];
check('C520WS above Min Tilt Range 1: Down arrow stops at the floor',
  run('moveConDown', MinTiltRange => 1), 'Rel 0,-0.4900');
$position = [0.476190, -1];
check('C520WS fully down, Min Tilt Range 1: Down arrow does not move',
  run('moveConDown', MinTiltRange => 1), 'nothing');

check('Auto Stop Timeout still stops the move',
  run('moveConLeft', Monitor => {AutoStopTimeout => 1}), 'Con -0.49,0 Stop');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
