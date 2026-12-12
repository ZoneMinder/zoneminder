#!/usr/bin/perl
#
# ZoneMinder::Control::TapoC520WS_ONVIF relative moves by direction.
#
# zmtrack.pl (Track Motion) on a control without Can Move Map, and the Watch
# view on one with Can Move Relative, send moveRelUp, moveRelDownLeft and so
# on with --panstep/--tiltstep.  The module had none of them, so zmcontrol
# refused every command and the camera never followed motion.  A step of 0
# leaves that axis still; Min/Max Pan/Tilt Range keep moves inside the travel.
#
# Run as: perl tests/perl/test_tapo_onvif_relative_move.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

BEGIN {
  # Only used to timestamp the WS-Security header, which sendCmd is stubbed out of here.
  if (!eval { require DateTime; 1 }) {
    $INC{'DateTime.pm'} = 1;
  }
}

use ZoneMinder::Control::TapoC520WS_ONVIF;

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '') eq (defined $want ? $want : '')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print '  got:  '.(defined $got ? $got : '(undef)')."\n";
    print '  want: '.(defined $want ? $want : '(undef)')."\n";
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
      $self->{last_response} = '<env:Envelope><env:Body><tptz:GetStatusResponse><tptz:PTZStatus><tt:Position>'
        .'<tt:PanTilt space="http://www.onvif.org/ver10/tptz/PanTiltSpaces/PositionGenericSpace" '
        .'x="'.$position->[0].'" y="'.(-$position->[1]).'"/></tt:Position></tptz:PTZStatus></tptz:GetStatusResponse></env:Body></env:Envelope>';
      return 1;
    }
    push @sent, [$body, $type];
    return 1;
  };
  *ZoneMinder::Control::TapoC520WS_ONVIF::Warning = sub { push @warnings, $_[0]; };
}

sub control { return bless {Monitor => {AutoStopTimeout => 0}, @_}, 'ZoneMinder::Control::TapoC520WS_ONVIF'; }

# Sends one command, returns "x,y" of the RelativeMove sent, or what went wrong.
sub rel {
  my ($command, $params, %control) = @_;
  @sent = ();
  my $c = control(%control);
  return "no sub $command" if !$c->can($command);
  $c->$command($params // {});
  return 'nothing sent' if !@sent;
  return 'sent '.scalar(@sent).' requests' if @sent != 1;
  my ($body, $type) = @{$sent[0]};
  return 'not a RelativeMove' if $body !~ m{<RelativeMove } or $type !~ m{/RelativeMove"};
  my ($x, $y) = $body =~ m{<Translation>\s*<PanTilt x="([^"]*)" y="([^"]*)"}s;
  return 'no PanTilt translation' if !defined $y;
  return "$x,".camera_tilt($y);
}

# The C520WS takes relative tilt upside down, as it reports its position: on
# the wire y=-0.2 moves it up.  Results below are given with negative = down.
sub camera_tilt { my $y = shift; return $y == 0 ? $y : sprintf('%.4f', -$y); }

# The raw RelativeMove y sent, as the camera sees it.
sub wire_y {
  my ($command, $params, %control) = @_;
  @sent = ();
  control(%control)->$command($params // {});
  return 'nothing sent' if !@sent;
  my ($y) = $sent[0][0] =~ m{<Translation>\s*<PanTilt x="[^"]*" y="([^"]*)"}s;
  return $y;
}

my %steps = (panstep => 25, tiltstep => 5);
check('moveRelUp tilts up by the tilt step',              rel('moveRelUp', \%steps),        '0,0.0500');
check('moveRelDown tilts down by the tilt step',          rel('moveRelDown', \%steps),      '0,-0.0500');
check('moveRelLeft pans left by the pan step',            rel('moveRelLeft', \%steps),      '-0.2500,0');
check('moveRelRight pans right by the pan step',          rel('moveRelRight', \%steps),     '0.2500,0');
check('moveRelUpLeft',                                    rel('moveRelUpLeft', \%steps),    '-0.2500,0.0500');
check('moveRelUpRight',                                   rel('moveRelUpRight', \%steps),   '0.2500,0.0500');
check('moveRelDownLeft',                                  rel('moveRelDownLeft', \%steps),  '-0.2500,-0.0500');
check('moveRelDownRight',                                 rel('moveRelDownRight', \%steps), '0.2500,-0.0500');

# What zmtrack.pl sends for an alarm right of centre (test_zmtrack_pseudo_map.pl).
check('zmtrack pseudo map options',
  rel('moveRelRight', {panstep => 9, panspeed => 55}), '0.0900,0');

check('no step moves 10%',         rel('moveRelLeft', {}),                 '-0.1000,0');
check('a step of 0 does not move that axis',     rel('moveRelUp', {tiltstep => 0}),      'nothing sent');
check('a diagonal with tilt step 0 only pans',   rel('moveRelDownRight', {panstep => 9, tiltstep => 0}), '0.0900,0');
check('a step over 100 is capped', rel('moveRelRight', {panstep => 400}),  '1.0000,0');
check('a non-numeric step moves 10%', rel('moveRelDown', {tiltstep => '1"/><x'}), '0,-0.1000');

# Range limits, in percent of the position range.  The stub camera is at
# pan 0.5, tilt -0.125 (one of the user's C520WS positions, rounded).  Like the
# C520WS, it reports tilt upside down in GetStatus (y=1 fully down).
$position = [0.5, -0.125];
my %floor = (MinTiltRange => -20);
check('no limit: no GetStatus, full step',
  rel('moveRelDown', {tiltstep => 10}), '0,-0.1000');
check('a tilt down is cut short at Min Tilt Range',
  rel('moveRelDown', {tiltstep => 10}, %floor), '0,-0.0750');
check('a tilt up is not limited by Min Tilt Range',
  rel('moveRelUp', {tiltstep => 10}, %floor), '0,0.1000');
$position = [0.5, -0.2];
check('at the floor a tilt down does not move',
  rel('moveRelDown', {tiltstep => 10}, %floor), 'nothing sent');
check('at the floor a diagonal down only pans',
  rel('moveRelDownLeft', {panstep => 10, tiltstep => 10}, %floor), '-0.1000,0');
$position = [0.5, -0.3];
check('below the floor a tilt up still moves',
  rel('moveRelUp', {tiltstep => 10}, %floor), '0,0.1000');
check('below the floor a tilt down does not move',
  rel('moveRelDown', {tiltstep => 10}, %floor), 'nothing sent');
$position = [0.9, 0];
check('a pan is cut short at Max Pan Range',
  rel('moveRelRight', {panstep => 20}, MaxPanRange => 95), '0.0500,0');
check('a tilt limit does not limit pan',
  rel('moveRelRight', {panstep => 20}, %floor), '0.2000,0');
# The user's C520WS, fully down: GetStatus said x=0.476190 y=1.000000.
$position = [0.476190, -1];
check('C520WS fully down: a tilt down at Min Tilt Range does not move',
  rel('moveRelDown', {tiltstep => 10}, %floor), 'nothing sent');
check('C520WS fully down: a tilt up moves',
  rel('moveRelUp', {tiltstep => 10}, %floor), '0,0.1000');
# Another reading, y=-0.406250: tilted up, so far above a floor of -20.
$position = [0.476190, 0.40625];
check('C520WS tilted up: a tilt down moves the full step',
  rel('moveRelDown', {tiltstep => 10}, %floor), '0,-0.1000');
# The user's C520WS at the top (GetStatus y=-1.000000), Min Tilt Range 1:
# moveRelDown --tiltstep=20 did nothing, because y=-0.2 on the wire tilted it
# further up.  Down must go out as a positive y.
$position = [0.321429, 1];
check('C520WS at the top: a tilt down goes out as a positive y',
  wire_y('moveRelDown', {tiltstep => 20}, MinTiltRange => 1), '0.2000');
check('C520WS at the top: a tilt up is not sent',
  wire_y('moveRelUp', {tiltstep => 20}, MinTiltRange => 1), 'nothing sent');
check('a tilt up goes out as a negative y', wire_y('moveRelUp', {tiltstep => 20}), '-0.2000');
$position = undef;
@warnings = ();
check('position unreadable: the limited axis does not move',
  rel('moveRelDownRight', {panstep => 10, tiltstep => 10}, %floor), '0.1000,0');
check('position unreadable: a warning is logged', scalar(@warnings), 1);
check('position unreadable: an axis without a limit still moves',
  rel('moveRelRight', {panstep => 10}, %floor), '0.1000,0');

@sent = ();
control()->moveRelRight({panstep => 10});
my $body = $sent[0] ? $sent[0][0] : '';
check('no zoom in the translation', ($body =~ m{<Translation>} && $body !~ m{<Zoom}) ? 1 : 0, 1);
check('no position space on a translation', ($body =~ m{<Translation>} && $body !~ m{PositionGenericSpace}) ? 1 : 0, 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
