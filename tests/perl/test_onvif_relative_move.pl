#!/usr/bin/perl
#
# ZoneMinder::Control::ONVIF relative moves by direction.
#
# zmtrack.pl (Track Motion) on a control without Can Move Map, and the Watch
# view on one with Can Move Relative, send moveRelUp, moveRelDownLeft and so
# on with --panstep/--tiltstep.  The module had none of them, so zmcontrol
# refused every command and the camera never followed motion.
#
# ONVIF fixes which way ContinuousMove goes (positive right/up) but not which
# way a camera counts its position, and a Tapo C520WS counts tilt upside down
# (GetStatus y=1 fully down, RelativeMove y<0 tilts up).  The module learns
# the direction from a continuous move, so the simulated camera here comes in
# both kinds and the checks are on where it physically ends up.
#
# Run as: perl tests/perl/test_onvif_relative_move.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

# Seconds the module's clock is ahead: it asks a camera again some time after a failure.
my $later = 0;
BEGIN { *CORE::GLOBAL::time = sub { return CORE::time() + ($later // 0); }; }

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

# The simulated camera.  pos is where it really points, right and up
# positive; sense is how it counts that in GetStatus and RelativeMove.
my %cam;
my @sent;      # actions sent, GetStatus left out
my @warnings;
my @infos;
sub camera {
  my (%opt) = @_;
  %cam = (pos => [0, 0], sense => [1, 1], status => 1, preset => [0, 0], reads => 0, vel => [0, 0], drift => [0, 0], drift_reads => 0, %opt);
  @sent = @warnings = @infos = ();
}
sub _clamp { my $v = shift; return $v > 1 ? 1 : $v < -1 ? -1 : $v; }
# One position or translation space as GetNodes lists it.
sub _space {
  my ($tag, $kind, $x, $y) = @_;
  return "<tt:$tag><tt:URI>http://www.onvif.org/ver10/tptz/PanTiltSpaces/$kind</tt:URI>"
    ."<tt:XRange><tt:Min>$x->[0]</tt:Min><tt:Max>$x->[1]</tt:Max></tt:XRange>"
    ."<tt:YRange><tt:Min>$y->[0]</tt:Min><tt:Max>$y->[1]</tt:Max></tt:YRange></tt:$tag>";
}
sub _drive {
  my @d = @_;
  $cam{pos}[$_] = _clamp($cam{pos}[$_] + $d[$_]) for 0 .. 1;
}
{
  no warnings 'redefine';
  *ZoneMinder::Control::ONVIF::sendCmd = sub {
    my ($self, $path, $body, $action) = @_;
    my ($op) = $action =~ m{/(\w+)$};
    $cam{asked}{$op}++;
    # fails: requests of one kind that fail for now, as in a network fault.
    return undef if $cam{fails}{$op};
    if ($op eq 'GetStatus') {
      return undef if !$cam{status};
      $cam{reads}++;
      # Still on its way somewhere (a preset, an earlier move): each read
      # finds it further along, and MOVING if the camera reports it.
      my $moving = $cam{drift_reads} > 0;
      if ($moving) { _drive(@{$cam{drift}}); $cam{drift_reads}--; }
      # A fixed camera reports 0,0 wherever it points.
      my @at = map { $cam{fixed} ? 0 : $cam{pos}[$_] * $cam{sense}[$_] } 0 .. 1;
      # range: the camera counts min..max, not -1..1.  coarse: in steps that
      # big.  noise: the last digits wobble from read to read.
      @at = map { $cam{range}[$_][0] + ($at[$_] + 1) / 2 * ($cam{range}[$_][1] - $cam{range}[$_][0]) } 0 .. 1 if $cam{range};
      @at = map { sprintf('%.0f', $_ / $cam{coarse}) * $cam{coarse} } @at if $cam{coarse};
      @at = map { $_ + ($cam{reads} % 2 ? 1 : -1) * $cam{noise} } @at if $cam{noise};
      my ($x, $y) = map { sprintf('%.6f', $_) } @at;
      $moving = 1 if $cam{moving_always};
      my $ms = $cam{movestatus} ? '<tt:MoveStatus><tt:PanTilt>'.($moving ? 'MOVING' : 'IDLE').'</tt:PanTilt></tt:MoveStatus>' : '';
      return HTTP::Response->new(200, 'OK', undef,
        '<env:Envelope><env:Body><tptz:GetStatusResponse><tptz:PTZStatus><tt:Position>'
        .'<tt:PanTilt space="http://www.onvif.org/ver10/tptz/PanTiltSpaces/PositionGenericSpace" '
        ."x=\"$x\" y=\"$y\"/></tt:Position>$ms</tptz:PTZStatus></tptz:GetStatusResponse></env:Body></env:Envelope>");
    }
    if ($op eq 'GetNodes') {
      return undef if !$cam{range} and !$cam{relmax};
      my @pos = $cam{range} ? @{$cam{range}} : ([-1, 1], [-1, 1]);
      my $rel = $cam{relmax} // 1;
      return HTTP::Response->new(200, 'OK', undef,
        '<env:Envelope><env:Body><tptz:GetNodesResponse><tptz:PTZNode token="n"><tt:SupportedPTZSpaces>'
        ._space('AbsolutePanTiltPositionSpace', 'PositionGenericSpace', @pos)
        ._space('RelativePanTiltTranslationSpace', 'TranslationGenericSpace', [-$rel, $rel], [-$rel, $rel])
        .'</tt:SupportedPTZSpaces></tptz:PTZNode></tptz:GetNodesResponse></env:Body></env:Envelope>');
    }
    push @sent, [$op, $body];
    if ($op eq 'ContinuousMove') {
      $cam{slept} = 0;
      $cam{reads_at_move} //= $cam{reads};
      my ($x, $y) = $body =~ /<PanTilt x="([^"]*)" y="([^"]*)"/;
      $cam{vel} = [$x // 0, $y // 0];
    } elsif ($op eq 'Stop') {
      # Velocity follows the spec on every camera: it moves a fifth of it.
      # speed: a slow motor, which gets as far as the move lasted.
      _drive(map { $cam{speed} ? $cam{vel}[$_] * $cam{speed} * $cam{slept} / 1e6 : $cam{vel}[$_] / 5 } 0 .. 1);
      $cam{vel} = [0, 0];
    } elsif ($op eq 'RelativeMove') {
      my ($x, $y) = $body =~ /<Translation>\s*<PanTilt x="([^"]*)" y="([^"]*)"/s;
      # relmax: a translation over what the camera lists is refused.
      return undef if $cam{relmax} and grep { abs($_) > $cam{relmax} } $x, $y;
      _drive($x * $cam{sense}[0], $y * $cam{sense}[1]);
    } elsif ($op eq 'GotoPreset') {
      $cam{pos} = [@{$cam{preset}}];
    }
    return HTTP::Response->new(200, 'OK', undef, '<ok/>');
  };
  *ZoneMinder::Control::ONVIF::usleep = sub ($) { $cam{slept} = $_[0]; };
  *ZoneMinder::Control::ONVIF::Warning = sub { push @warnings, $_[0]; };
  *ZoneMinder::Control::ONVIF::Info = sub { push @infos, $_[0]; };
}

sub control {
  return bless {Monitor => {AutoStopTimeout => 0}, profileToken => '000',
    onvif_path => '/onvif/PTZ', @_}, 'ZoneMinder::Control::ONVIF';
}
sub at { return join(',', map { sprintf('%.4f', $_) } @{$cam{pos}}); }
sub ops { return join(' ', map { $_->[0] } @sent); }
sub wire {
  my @rel = grep { $_->[0] eq 'RelativeMove' } @sent;
  return 'no RelativeMove' if !@rel;
  my ($x, $y) = $rel[-1][1] =~ /<Translation>\s*<PanTilt x="([^"]*)" y="([^"]*)"/s;
  return "$x,$y";
}

# --- learning the direction ----------------------------------------------

camera();
my $c = control();
$c->moveRelUp({tiltstep => 10});
check('spec camera: the first move nudges up, then moves up by the step', ops(), 'ContinuousMove Stop RelativeMove');
check('spec camera: it ends up higher by the nudge and the step', at(), '0.0000,0.2000');
check('spec camera: tilt up goes out as a positive y', wire(), '0,0.1000');
check('spec camera: nothing logged at Info', scalar(@infos), 0);
@sent = ();
$c->moveRelUp({tiltstep => 10});
check('spec camera: the second move sends no nudge', ops(), 'RelativeMove');

# The C520WS: hardware 2.0, firmware 1.2.3 Build 251114.
camera(sense => [1, -1]);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('upside-down tilt: the camera ends up higher', at(), '0.0000,0.2000');
check('upside-down tilt: tilt up goes out as a negative y', wire(), '0,-0.1000');
check('upside-down tilt: logged once at Info', scalar(@infos), 1);
@sent = ();
$c->moveRelDown({tiltstep => 10});
check('upside-down tilt: down after learning moves down, no nudge', ops().' '.at(), 'RelativeMove 0.0000,0.1000');

camera(sense => [1, -1]);
$c = control();
$c->moveConDown();
$c->moveStop();
@sent = ();
$c->moveRelDown({tiltstep => 10});
check('an arrow press teaches the direction: no nudge after it', ops(), 'RelativeMove');
check('an arrow press teaches the direction: tilt down goes out positive', wire(), '0,0.1000');

camera(sense => [-1, 1]);
$c = control();
$c->moveRelRight({panstep => 10});
check('upside-down pan is learned too', at(), '0.2000,0.0000');

camera(sense => [1, -1], pos => [0, -1]);
$c = control();
$c->moveRelDown({tiltstep => 10});
check('fully down, direction unknown: the nudge down shows nothing, the one back up teaches it', ops().' '.($$c{sense}{Tilt} // 0), 'ContinuousMove Stop ContinuousMove Stop RelativeMove -1');
check('fully down, direction unknown: the step takes it down again', at(), '0.0000,-1.0000');

# Still travelling down and left (to a preset, say) when Track Motion asks for
# up and right: what the camera does on its own must not be taken for the
# nudge, or every later move goes the wrong way and it runs off to an end.
for my $ms (0, 1) {
  my $how = $ms ? 'reports MOVING' : 'no MoveStatus';
  camera(sense => [1, -1], drift => [-0.15, -0.15], drift_reads => 3, movestatus => $ms);
  $c = control();
  $c->moveRelUpRight({panstep => 10, tiltstep => 10});
  check("still moving ($how): pan direction not learned backwards", $$c{sense}{Pan} // 0, 1);
  check("still moving ($how): tilt direction not learned backwards", $$c{sense}{Tilt} // 0, -1);
  check("still moving ($how): the step goes right and up", wire(), '0.1000,-0.1000');
}

# An arrow without Auto Stop Timeout is watched until its release.  Another
# move sent before the release is not the arrow's, and must not teach the
# direction backwards.
camera(sense => [1, -1]);
$c = control();
$c->moveConDown();
$c->moveRelUp({tiltstep => 10});
$c->moveStop();
check('a relative move during an arrow press: tilt direction not learned backwards', $$c{sense}{Tilt} // 0, -1);
check('a relative move during an arrow press: the step goes up', wire(), '0,-0.1000');
camera(sense => [1, -1], preset => [0, -0.5]);
$c = control();
$c->moveConUp();
$c->presetGoto({preset => 1});
$c->moveStop();
check('a preset during an arrow press: tilt direction not learned from it', $$c{sense}{Tilt} // 0, 0);

# An arrow does not wait for the camera to keep still: one GetStatus, and no
# learning from it while the camera says it is moving.
camera(sense => [1, -1], drift => [0, -0.05], drift_reads => 20, movestatus => 1);
$c = control();
$c->moveConUp();
check('an arrow while the camera is moving: ContinuousMove after at most one GetStatus', $cam{reads_at_move} <= 1 ? 1 : 0, 1);
$cam{reads} = 0;
$c->moveStop();
check('an arrow while the camera is moving: the release reads no position', $cam{reads}, 0);
check('an arrow while the camera is moving: no direction learned', $$c{sense}{Tilt} // 0, 0);
camera(sense => [1, -1]);
$c = control();
$c->moveConUp();
check('an arrow on a still camera: one GetStatus before it moves', $cam{reads_at_move}, 1);
$cam{reads} = 0;
$c->moveStop();
check('an arrow on a still camera: one GetStatus after the release', $cam{reads}, 1);
check('an arrow on a still camera: the direction is learned', $$c{sense}{Tilt} // 0, -1);

# A camera whose GetStatus position never changes: a nudge each way shows
# nothing, so the axis takes the spec direction and the first press moves.
camera(fixed => 1);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('fixed position: a nudge each way, then the spec direction', ops().' '.wire(), 'ContinuousMove Stop ContinuousMove Stop RelativeMove 0,0.1000');
check('fixed position: the nudges cancel out', at(), '0.0000,0.1000');
check('fixed position: said once at Info', scalar(@infos), 1);
@sent = ();
$c->moveRelUp({tiltstep => 10});
check('fixed position: no more nudges', ops(), 'RelativeMove');

# Pinned fully down, Track Motion asking down again and again: not mistaken
# for a fixed position, the upside-down tilt is learned from the nudge back up.
camera(sense => [1, -1], pos => [0, -1]);
$c = control();
$c->moveRelDown({tiltstep => 10}) for 1 .. 3;
check('pinned at an end: not taken for a fixed position', ($$c{sense}{Tilt} // 0).' '.at(), '-1 0.0000,-1.0000');
check('pinned at an end: one nudge each way, no more', scalar(grep { $_->[0] eq 'ContinuousMove' } @sent), 2);
$c->moveRelUp({tiltstep => 10});
check('pinned at an end: up moves up', at(), '0.0000,-0.9000');

camera(sense => [1, -1], status => 0);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('no GetStatus: no nudge, the spec direction', ops().' '.wire(), 'RelativeMove 0,0.1000');
@sent = ();
$c->moveRelUp({tiltstep => 10});
check('no GetStatus: asked once', ops(), 'RelativeMove');

# One failed GetStatus is not a camera without it.  The move made then follows
# the spec; once the camera answers again the direction is learned.
camera(sense => [1, -1], fails => {GetStatus => 1});
$c = control();
$c->moveRelUp({tiltstep => 10});
check('GetStatus fails once: the spec direction for now', wire(), '0,0.1000');
$cam{fails} = {};
@sent = ();
$later += 6;
$c->moveRelUp({tiltstep => 10});
check('GetStatus answers again: the direction is learned and the step goes up', ops().' '.wire(), 'ContinuousMove Stop RelativeMove 0,-0.1000');

camera(sense => [1, -1], fails => {GetStatus => 1});
$c = control();
$c->moveConDown();
$c->moveStop();
$cam{fails} = {};
$later += 6;
$c->moveConDown();
$c->moveStop();
check('GetStatus fails at an arrow press: a later press teaches the direction', $$c{sense}{Tilt} // 0, -1);

# A camera that never answers it is asked less and less, once a minute at most.
camera(status => 0);
$c = control();
for (1 .. 600) { $c->moveRelUp({tiltstep => 10}); $later++; }
check('no GetStatus: ten minutes of moves ask for it a dozen times', $cam{asked}{GetStatus}, 13);
check('no GetStatus: every one of them moved', scalar(grep { $_->[0] eq 'RelativeMove' } @sent), 600);

# --- steps ----------------------------------------------------------------

sub rel {
  my ($command, $params, %control) = @_;
  my $c = control(sense => {Pan => 1, Tilt => 1}, %control);
  @sent = ();
  return "no sub $command" if !$c->can($command);
  $c->$command($params // {});
  return ops() eq 'RelativeMove' ? wire() : (ops() || 'nothing sent');
}
camera();
my %steps = (panstep => 25, tiltstep => 5);
check('moveRelUp',        rel('moveRelUp', \%steps),        '0,0.0500');
check('moveRelDown',      rel('moveRelDown', \%steps),      '0,-0.0500');
check('moveRelLeft',      rel('moveRelLeft', \%steps),      '-0.2500,0');
check('moveRelRight',     rel('moveRelRight', \%steps),     '0.2500,0');
check('moveRelUpLeft',    rel('moveRelUpLeft', \%steps),    '-0.2500,0.0500');
check('moveRelUpRight',   rel('moveRelUpRight', \%steps),   '0.2500,0.0500');
check('moveRelDownLeft',  rel('moveRelDownLeft', \%steps),  '-0.2500,-0.0500');
check('moveRelDownRight', rel('moveRelDownRight', \%steps), '0.2500,-0.0500');
check('zmtrack pseudo map options', rel('moveRelRight', {panstep => 9, panspeed => 55}), '0.0900,0');
check('no step moves 10%', rel('moveRelLeft', {}), '-0.1000,0');
check('a step of 0 does not move that axis', rel('moveRelUp', {tiltstep => 0}, MaxPanStep => 10), 'nothing sent');
check('a diagonal with tilt step 0 only pans', rel('moveRelDownRight', {panstep => 9, tiltstep => 0}, MaxPanStep => 10), '0.0900,0');
check('a step over 100 is capped', rel('moveRelRight', {panstep => 400}), '1.0000,0');
check('a non-numeric step moves 10%', rel('moveRelDown', {tiltstep => '1"/><x'}), '0,-0.1000');

# The step the Watch view and zmtrack.pl send comes from the control's Min and
# Max Step: always 0 with the shipped ONVIF Camera (0) and ONVIF (empty) rows.
for my $kind (['0', 0], ['empty', undef]) {
  my ($label, $v) = @$kind;
  my %shipped = map { $_ => $v } qw(MinPanStep MaxPanStep MinTiltStep MaxTiltStep);
  check("no step set ($label): a step of 0 is the default 10%", rel('moveRelUp', {tiltstep => 0}, %shipped), '0,0.1000');
  check("no step set ($label): a diagonal moves both axes", rel('moveRelDownLeft', {panstep => 0, tiltstep => 0}, %shipped), '-0.1000,-0.1000');
  check("no step set ($label): a step given by hand is used", rel('moveRelRight', {panstep => 25}, %shipped), '0.2500,0');
  check("only Pan Step set (Tilt Step $label): a diagonal only pans",
    rel('moveRelDownRight', {panstep => 9, tiltstep => 0}, %shipped, MinPanStep => 1, MaxPanStep => 20), '0.0900,0');
}
check('Min Step 0 with a Max: a step of 0 does not move that axis',
  rel('moveRelUp', {tiltstep => 0}, MinPanStep => 0, MaxPanStep => 10, MinTiltStep => 0, MaxTiltStep => 10), 'nothing sent');

@sent = ();
control(sense => {Pan => 1, Tilt => 1})->moveRelRight({panstep => 10});
my $body = $sent[0] ? $sent[0][1] : '';
check('no zoom in the translation', ($body =~ m{<Translation>} && $body !~ m{<Zoom}) ? 1 : 0, 1);
check('no position space on a translation', ($body =~ m{<Translation>} && $body !~ m{PositionGenericSpace}) ? 1 : 0, 1);

# --- range limits ---------------------------------------------------------

# Both kinds of camera, direction already known.  -20 = a fifth of the way down.
for my $kind ([' (spec)', [1, 1]], [' (upside-down tilt)', [1, -1]]) {
  my ($label, $sense) = @$kind;
  my %known = (sense => {Pan => $sense->[0], Tilt => $sense->[1]}, MinTiltRange => -20);
  camera(sense => $sense, pos => [0.5, -0.125]);
  control(%known)->moveRelDown({tiltstep => 10});
  check("a tilt down stops at Min Tilt Range$label", at(), '0.5000,-0.2000');
  @sent = ();
  control(%known)->moveRelDown({tiltstep => 10});
  check("at the floor a tilt down does not move$label", ops(), '');
  control(%known)->moveRelDownLeft({panstep => 10, tiltstep => 10});
  check("at the floor a diagonal down only pans$label", at(), '0.4000,-0.2000');
  control(%known)->moveRelUp({tiltstep => 10});
  check("Min Tilt Range does not hold back a tilt up$label", at(), '0.4000,-0.1000');
  camera(sense => $sense, pos => [0.5, -0.3]);
  control(%known)->moveRelUp({tiltstep => 10});
  check("below the floor a tilt up still moves$label", at(), '0.5000,-0.2000');

  # The arrows: toward a set limit Down becomes a move that ends at it.
  camera(sense => $sense, pos => [0, 0.3]);
  control(%known)->moveConDown();
  check("the Down arrow ends at Min Tilt Range$label", ops().' '.at(), 'RelativeMove 0.0000,-0.2000');
  camera(sense => $sense, pos => [0, 0.3]);
  control(%known)->moveConDownLeft();
  check("a diagonal arrow toward the limit only pans$label", ops().' '.($sent[0][1] =~ /y="([^"]*)"/)[0], 'ContinuousMove 0');
  camera(sense => $sense, pos => [0, 0.3]);
  control(%known)->moveConUp();
  check("the Up arrow is a continuous move$label", ops(), 'ContinuousMove');
}

# The generic translation space is -1..1: a move to a limit further away than
# that goes as far as it can.
camera(pos => [0, -0.9]);
control(sense => {Pan => 1, Tilt => 1}, MaxTiltRange => 80)->moveConUp();
check('the Up arrow toward a far limit sends at most a translation of 1', wire(), '0,1.0000');

camera(pos => [0.9, 0]);
control(sense => {Pan => 1, Tilt => 1}, MaxPanRange => 95)->moveRelRight({panstep => 20});
check('a pan stops at Max Pan Range', at(), '0.9500,0.0000');
camera(pos => [0.5, 0]);
control(sense => {Pan => 1, Tilt => 1}, MinTiltRange => -20)->moveRelRight({panstep => 20});
check('a tilt limit does not hold back a pan', at(), '0.7000,0.0000');

camera(status => 0);
control(sense => {Pan => 1, Tilt => 1}, MinTiltRange => -20)->moveRelDownRight({panstep => 10, tiltstep => 10});
check('position unreadable: the limited axis does not move', at(), '0.1000,0.0000');
check('position unreadable: a warning', scalar(@warnings), 1);

camera();
control(sense => {Pan => 1, Tilt => 1}, MinTiltRange => 20, MaxTiltRange => -20)->moveRelDown({tiltstep => 10});
check('Min above Max: neither is used', at(), '0.0000,-0.1000');
check('Min above Max: a warning', scalar(@warnings), 1);

# Min and Max both 0, as the shipped ONVIF Camera and Reolink rows hold them:
# no range, not a range of nothing.
for my $kind ([' (spec)', [1, 1]], [' (upside-down tilt)', [1, -1]]) {
  my ($label, $sense) = @$kind;
  my %zero = (sense => {Pan => $sense->[0], Tilt => $sense->[1]},
    MinPanRange => 0, MaxPanRange => 0, MinTiltRange => 0, MaxTiltRange => 0);
  camera(sense => $sense, pos => [0.5, 0.5]);
  control(%zero)->moveRelUpRight({panstep => 10, tiltstep => 10});
  check("ranges of 0 and 0 do not hold back a move$label", at(), '0.6000,0.6000');
  @warnings = ();
  camera(sense => $sense, pos => [0, 0.3]);
  control(%zero)->moveConDown();
  check("ranges of 0 and 0: the Down arrow is a continuous move$label", ops(), 'ContinuousMove');
  check("ranges of 0 and 0: no warning$label", scalar(@warnings), 0);
}

# The direction is not known yet: the arrow moves as usual and teaches it.
camera(sense => [1, -1], pos => [0, 0.3]);
$c = control(MinTiltRange => -20);
$c->moveConDown();
$c->moveStop();
check('direction unknown: the Down arrow is a continuous move', ops(), 'ContinuousMove Stop');
@sent = ();
$c->moveConDown();
check('after it the Down arrow ends at Min Tilt Range', ops().' '.at(), 'RelativeMove 0.0000,-0.2000');

# --- other firmware --------------------------------------------------------

# Some cameras report MOVING for ever.  A position that holds over several
# reads is still, whatever the status says.
camera(sense => [1, -1], movestatus => 1, moving_always => 1);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('always MOVING: the direction is learned and the step goes up', ops().' '.wire(), 'ContinuousMove Stop RelativeMove 0,-0.1000');

# The last digits of the position wobble on some cameras: not movement.
camera(sense => [1, -1], noise => 0.0005);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('a position that wobbles: the direction is learned and the step goes up', ops().' '.wire(), 'ContinuousMove Stop RelativeMove 0,-0.1000');
camera(fixed => 1, noise => 0.0005);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('a fixed position that wobbles: the wobble is not taken for a direction', ($$c{sense}{Tilt} // 0).' '.wire(), '1 0,0.1000');

# Position in degrees (GetNodes says -180..180 and -90..90): a nudge is a few
# degrees, not the jump at the end of an endless pan.
camera(sense => [-1, 1], range => [[-180, 180], [-90, 90]]);
$c = control();
$c->moveRelRight({panstep => 10});
check('position in degrees: the pan direction is learned', ($$c{sense}{Pan} // 0).' '.ops(), '-1 ContinuousMove Stop RelativeMove');
check('position in degrees: the step goes right', at(), '0.2000,0.0000');
# The same camera with GetNodes failing at first: degrees look like a jump, so
# nothing is learned and nothing moves until it answers.
camera(sense => [-1, 1], range => [[-180, 180], [-90, 90]], fails => {GetNodes => 1});
$c = control();
$c->moveRelRight({panstep => 10});
check('position in degrees, GetNodes fails: not moved on a guess', ops().' '.($$c{sense}{Pan} // 0), 'ContinuousMove Stop 0');
$cam{fails} = {};
@sent = ();
$later += 6;
$c->moveRelRight({panstep => 10});
check('position in degrees, GetNodes answers again: the step goes right', ($$c{sense}{Pan} // 0).' '.wire(), '-1 -0.1000,0');
# Read in degrees before an arrow and scaled to -1..1 after it: the difference is no movement.
camera(range => [[-180, 180], [-90, 90]], pos => [0.004, 0], fails => {GetNodes => 1});
$c = control();
$c->moveConRight();
$cam{fails} = {};
$later += 6;
$c->moveStop();
check('position in degrees, GetNodes answers during an arrow: no direction learned from it', $$c{sense}{Pan} // 0, 0);
$c->moveConRight();
$c->moveStop();
check('position in degrees: the next arrow teaches it', $$c{sense}{Pan} // 0, 1);
# Min/Max Tilt Range are percent of the range the camera counts in.
camera(range => [[0, 1], [0, 1]], pos => [0, 0.15]);
$c = control(sense => {Pan => 1, Tilt => 1}, MinTiltRange => -20, MaxTiltRange => 20);
$c->moveRelUp({tiltstep => 10});
check('position 0..1: a tilt up stops at Max Tilt Range', at(), '0.0000,0.2000');
$cam{pos} = [0, -0.15];
$c->moveRelDown({tiltstep => 10});
check('position 0..1: a tilt down stops at Min Tilt Range', at(), '0.0000,-0.2000');

# A slow motor and a position in steps of 0.1: the quarter-second nudge does
# not show.  A longer one the other way does, and the first press moves.
camera(sense => [1, -1], speed => 0.24, coarse => 0.1);
$c = control();
$c->moveRelUp({tiltstep => 10});
check('nudge too small to see: a longer one the other way, then the step', ops(), 'ContinuousMove Stop ContinuousMove Stop RelativeMove');
check('nudge too small to see: the upside-down tilt is learned', ($$c{sense}{Tilt} // 0).' '.wire(), '-1 0,-0.1000');

# A camera that lists a smaller translation range than -1..1 refuses a longer
# move: the step is cut to what it takes.
camera(relmax => 0.05);
$c = control(sense => {Pan => 1, Tilt => 1});
$c->moveRelUpRight({panstep => 10, tiltstep => 10});
check('translation range 0.05: the step is cut to it', wire().' '.at(), '0.0500,0.0500 0.0500,0.0500');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
