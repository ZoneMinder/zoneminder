#!/usr/bin/perl
#
# ZoneMinder::Control::TapoC520WS_ONVIF sendCmd logs what it sends without
# warnings.
#
# sendCmd passed $controlUri to printMsg, but the module never sets it, so
# every command warned "Use of uninitialized value $msg"
# from ZoneMinder::Control::printMsg.  It now logs the address it posts to.
#
# Run as: perl tests/perl/test_tapo_onvif_send_cmd.pl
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
use HTTP::Response;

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

{
  package Test::UA;
  sub new { my $class = shift; return bless {requests => []}, $class; }
  sub request {
    my ($self, $req) = @_;
    push @{$self->{requests}}, $req;
    return HTTP::Response->new(200, 'OK', [], '<ok/>');
  }
}

my @logged;
my @warnings;
# Only printMsg's: $profileToken is set by open(), which this test skips.
local $SIG{__WARN__} = sub { push @warnings, $_[0] if $_[0] =~ /\$msg/; };
{
  no warnings 'redefine';
  my $print = \&ZoneMinder::Control::printMsg;
  *ZoneMinder::Control::printMsg = sub { push @logged, $_[1]; $print->(@_); };
}

my $ua = Test::UA->new();
my $c = bless {
  Monitor => {AutoStopTimeout => 0},
  ua => $ua,
  BaseURL => 'http://192.0.2.10:2020',
  path => '/onvif/service',
  address => '192.0.2.10',
  port => 2020,
}, 'ZoneMinder::Control::TapoC520WS_ONVIF';

$c->moveConLeft({});
check('a command reaches the camera', scalar(@{$ua->{requests}}), 1);
check('no warnings while sending', join('', @warnings), '');
check('the address posted to is logged', $logged[0], 'http://192.0.2.10:2020/onvif/service');

@warnings = ();
$c->presetHome({});
check('no warnings on a second command', join('', @warnings), '');

@warnings = ();
$c->_position();
check('no warnings on GetStatus', join('', @warnings), '');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
