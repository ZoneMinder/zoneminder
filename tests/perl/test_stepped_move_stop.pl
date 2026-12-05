#!/usr/bin/perl
#
# The control modules whose Controls row has continuous move must implement
# moveStop().
#
# Panasonic IP, Neu-Fusion NCS370 and IPCAMIOS use CanMoveCon, so the web UI
# sends moveStop whenever a move button is released and from the centre button.
# Their moves are one-off steps or setting changes, and they had no moveStop, so
# zmcontrol logged "does not implement 'moveStop'" as an error on every release.
# moveStop must exist and must not send anything to the camera.
#
# Run as: perl tests/perl/test_stepped_move_stop.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

use ZoneMinder::Control::PanasonicIP;
use ZoneMinder::Control::Ncs370;
use ZoneMinder::Control::IPCAMIOS;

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
  *ZoneMinder::Control::PanasonicIP::sendCmd = sub { push @sent, $_[1]; return 1; };
  *ZoneMinder::Control::Ncs370::sendCmd = sub { push @sent, $_[1]; return 1; };
  *ZoneMinder::Control::IPCAMIOS::sendCmd = sub { push @sent, $_[1]; return 1; };
  *ZoneMinder::Control::IPCAMIOS::getDisplayAttr = sub { return 0; };
}

foreach my $name (qw(PanasonicIP Ncs370 IPCAMIOS)) {
  my $class = "ZoneMinder::Control::$name";
  my $c = bless {
    Monitor => {ControlAddress => '10.0.0.5:80', ControlDevice => '', AutoStopTimeout => 0},
  }, $class;

  check("$name can run moveStop", $c->can('moveStop') ? 'yes' : 'no', 'yes');
  next if !$c->can('moveStop');
  @sent = ();
  $c->moveStop();
  check("$name moveStop sends nothing to the camera", scalar(@sent), 0);

  # a move and its release, as the web UI sends them
  @sent = ();
  $c->moveConUp();
  my $after_move = scalar(@sent);
  $c->moveStop();
  check("$name moveStop after a move sends nothing more", scalar(@sent), $after_move);
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
