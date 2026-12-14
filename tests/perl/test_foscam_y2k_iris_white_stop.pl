#!/usr/bin/perl
#
# The Foscam Y2k control modules must implement every stop the web UI sends for
# the continuous controls their Controls row turns on.
#
# FI8620, FI8608W and FI9821W have continuous iris and white balance. Releasing
# an iris button sends irisStop and the centre White button sends whiteStop.
# FI8620 had no irisStop, and none of the three had whiteStop, so zmcontrol logged
# "does not implement" and the OSD text the button had put on the picture (for
# example "Saturation 255") stayed there.
#
# Run as: perl tests/perl/test_foscam_y2k_iris_white_stop.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

use ZoneMinder::Control::FI8620_Y2k;
use ZoneMinder::Control::FI8608W_Y2k;
use ZoneMinder::Control::FI9821W_Y2k;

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
{
  no warnings qw(redefine once);
  *ZoneMinder::Control::FI8620_Y2k::sendCmd = sub { push @sent, $_[1]; return 1; };
  *ZoneMinder::Control::FI8608W_Y2k::sendCmd = sub { push @sent, $_[1]; return 1; };
  *ZoneMinder::Control::FI9821W_Y2k::sendCmd = sub { push @sent, $_[1]; return 1; };
}

# what each module's Controls row offers, the stops the web UI sends for it, and
# the commands that stop the camera and clear the OSD text
my @modules = (
  ['FI8620_Y2k',  [qw(zoomStop focusStop irisStop whiteStop)],
    ['ptzctrl.cgi?-step=0&-act=stop', 'param.cgi?cmd=setoverlayattr&-region=1&-show=0&-name=.']],
  ['FI8608W_Y2k', [qw(zoomStop irisStop whiteStop)],
    ['ptzctrl.cgi?-step=0&-act=stop', 'param.cgi?cmd=setoverlayattr&-region=1&-show=0&-name=.']],
  ['FI9821W_Y2k', [qw(zoomStop focusStop irisStop whiteStop)],
    ['ptzStopRun', 'setDevName%26devName%3D.']],
);

foreach my $m (@modules) {
  my ($name, $stops, $want_cmds) = @$m;
  my $class = "ZoneMinder::Control::$name";
  my $c = bless {
    Monitor => {ControlAddress => '10.0.0.5:88', ControlDevice => 'admin:pw', AutoStopTimeout => 0},
  }, $class;

  foreach my $cmd (@$stops) {
    check("$name can run $cmd", $c->can($cmd) ? 'yes' : 'no', 'yes');
    next if !$c->can($cmd);
    @sent = ();
    $c->$cmd();
    foreach my $want (@$want_cmds) {
      check("$name $cmd sends $want", scalar(grep { $_ eq $want } @sent), 1);
    }
    check("$name $cmd does not start a change", scalar(grep { /act=(zoomin|zoomout|focusin|focusout|up|down|left|right)|setimageattr|setBrightness|setContrast|setSaturation|setHue|InfraLed|ptzMove/ } @sent), 0);
  }
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
