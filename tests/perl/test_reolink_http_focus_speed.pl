#!/usr/bin/perl
#
# Reolink_HTTP continuous focus without a speed.
#
# The shipped Reolink HTTP API Controls row has CanFocusCon but no HasFocusSpeed,
# so the web ui sends no --speed with focusConNear or focusConFar.  Both subs fall
# back to speed 32, but asked getParam() for the speed first, and getParam() logs
# an Error for a value that is not there.
#
# Run as: perl tests/perl/test_reolink_http_focus_speed.pl
# Set ZM_CONTROL_LIB to a directory holding ZoneMinder/ to test another copy.
#
use strict;
use warnings;
use FindBin;
use lib ($ENV{ZM_CONTROL_LIB} // "$FindBin::Bin/../../scripts/ZoneMinder/lib");

use ZoneMinder::Control;
use ZoneMinder::Control::Reolink_HTTP;

my ($passes, $failures) = (0, 0);

sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '(undef)') eq (defined $want ? $want : '(undef)')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  ".(defined $got ? $got : '(undef)')."\n  want: ".(defined $want ? $want : '(undef)')."\n";
  }
}

my (@errors, @sent);
{
  no warnings 'redefine';
  *ZoneMinder::Control::Error = sub { push @errors, $_[0]; return; };
  *ZoneMinder::Control::Reolink_HTTP::sendApiCmd = sub {
    my ($self, $cmd) = @_;
    push @sent, join(',', $cmd->{param}{op}, $cmd->{param}{speed} // '');
    return 1;
  };
}

my $control = bless {Monitor => {Id => 1, AutoStopTimeout => 0, ModectDuringPTZ => 1}, channel => 0},
  'ZoneMinder::Control::Reolink_HTTP';

sub run {
  my ($cmd, $params) = @_;
  @errors = ();
  @sent = ();
  $control->$cmd($params);
  return join('|', @sent);
}

check('focusConNear without a speed uses 32', run('focusConNear', {}), 'FocusDec,32');
check('focusConNear without a speed logs nothing', scalar(@errors), 0);
check('focusConFar without a speed uses 32', run('focusConFar', {}), 'FocusInc,32');
check('focusConFar without a speed logs nothing', scalar(@errors), 0);

check('focusConNear with a speed keeps it', run('focusConNear', {speed => 10}), 'FocusDec,10');
check('focusConFar with a speed keeps it', run('focusConFar', {speed => 10}), 'FocusInc,10');
check('focusConNear with speed 0 uses 32', run('focusConNear', {speed => 0}), 'FocusDec,32');
check('focusConFar with speed 0 uses 32', run('focusConFar', {speed => 0}), 'FocusInc,32');
check('a speed that is sent logs nothing', scalar(@errors), 0);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
