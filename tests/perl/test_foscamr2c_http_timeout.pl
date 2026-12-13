#!/usr/bin/perl
#
# ZoneMinder::Control::FOSCAMR2C created its own user agent and
# never set a timeout, so a camera that accepts the TCP connection but stops
# answering made sendCmd's request wait LWP's 180 second default, while its
# parent FoscamHD and the other control modules cap requests at HTTP_TIMEOUT.
#
# The test replaces LWP::UserAgent->new to record how open() builds the agent.
#
# Run as: perl tests/perl/test_foscamr2c_http_timeout.pl
#
use strict;
use warnings;
use FindBin;
use lib ($ENV{ZM_LIB_DIR} // "$FindBin::Bin/../../scripts/ZoneMinder/lib");

BEGIN {
  # The control module chain reads zm.conf and the Config table as it loads.
  # Stub those modules so this test runs without an installed ZoneMinder.
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  $INC{'ZoneMinder/Memory.pm'} = 1;
  package ZoneMinder::Base;
  our $VERSION = '0';
  use constant ZM_VERSION => '0';
  package ZoneMinder::Config;
  our %Config;
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub Debug { 1 }
  sub Info { 1 }
  sub Warning { 1 }
  sub Error { 1 }
  sub Fatal { 1 }
  sub INFO { 1 }
  sub urlForLog { return $_[0]; }
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = \&{$_} for qw(Debug Info Warning Error Fatal INFO urlForLog);
  }
  package ZoneMinder::Memory;
  sub zmMemVerify { return 1; }
  sub zmMemKey { return undef; }
  sub zmMemInvalidate { return 1; }
}

use ZoneMinder::Control::FOSCAMR2C;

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

package FakeUA;
sub agent { return 1 }

package main;

require LWP::UserAgent;
my @new_args;
{
  no warnings ('redefine', 'once');
  local *LWP::UserAgent::new = sub {
    my ($class, %args) = @_;
    push @new_args, { %args };
    return bless { args => { %args } }, 'FakeUA';
  };
  local *ZoneMinder::Control::FOSCAMR2C::loadMonitor = sub { return 1 };

  my $control = bless {}, 'ZoneMinder::Control::FOSCAMR2C';
  $control->open();
}

check('open builds one user agent', scalar(@new_args), 1);
my $args = $new_args[0] || {};
check('open gives the user agent a timeout', defined $args->{timeout} ? 1 : 0, 1);
check('the timeout is positive', ($args->{timeout} // 0) > 0 ? 1 : 0, 1);
check('the timeout matches the parent FoscamHD HTTP_TIMEOUT',
  $args->{timeout}, ZoneMinder::Control::FoscamHD::HTTP_TIMEOUT());

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
