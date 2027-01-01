#!/usr/bin/perl
#
# ZoneMinder::Control::{DericamP2,IPCAMIOS,IPCC7210W} parse credentials via
# Control->guess_credentials() and build URLs with Control->fullUrl().
#
# Run as: perl tests/perl/test_control_dericam_ipcam_credentials.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
  # Stub Config/Logger/Base/Database/Memory so this test runs without zm.conf or DB.
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  $INC{'ZoneMinder/Database.pm'} = 1;
  $INC{'ZoneMinder/Memory.pm'} = 1;

  package ZoneMinder::Base;
  use constant ZM_VERSION => '1.39.0';
  our $VERSION = '1.39.0';

  package ZoneMinder::Config;
  our %Config = ();
  sub import {
    my $caller = caller;
    no strict 'refs';
    *{"${caller}::Config"} = \%Config;
  }

  package ZoneMinder::Logger;
  our @EXPORT_OK = qw(Debug Info Warning Error Fatal logPrint urlForLog);
  our %EXPORT_TAGS = (all => \@EXPORT_OK);
  sub import {
    my $caller = caller;
    no strict 'refs';
    for my $fn (@EXPORT_OK) {
      *{"${caller}::$fn"} = ($fn eq 'urlForLog') ? sub { $_[0] // '' } : sub {};
    }
  }
  sub Debug {}
  sub Info {}
  sub Warning {}
  sub Error {}
  sub Fatal { die "@_"; }

  package ZoneMinder::Database;
  sub import {
    my $caller = caller;
    no strict 'refs';
    for my $fn (qw(zmDbConnect zmDbGetMonitorAndControl)) { *{"${caller}::$fn"} = sub {}; }
  }

  package ZoneMinder::Memory;
  sub import {}
}

use HTTP::Response;
use ZoneMinder::Control::DericamP2;
use ZoneMinder::Control::IPCAMIOS;
use ZoneMinder::Control::IPCC7210W;

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '(undef)') eq (defined $want ? $want : '(undef)')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print '  got:  '.(defined $got ? $got : '(undef)')."\n";
    print '  want: '.(defined $want ? $want : '(undef)')."\n";
  }
}

package FakeControlUA;
sub new { return bless {reqs => [], creds => []}, shift; }
sub credentials { my $self = shift; push @{$self->{creds}}, [@_]; }
sub request {
  my ($self, $req) = @_;
  push @{$self->{reqs}}, $req;
  my $res = HTTP::Response->new(200);
  $res->content('var brightness="50";');
  return $res;
}

package main;

sub make_driver {
  my ($class, $monitor) = @_;
  return bless {
    Monitor => $monitor,
    ua      => FakeControlUA->new(),
    realm   => '',
  }, $class;
}

# DericamP2: sendCmd and getCamParams with special chars in ControlAddress password
{
  my $c = make_driver('ZoneMinder::Control::DericamP2', {
    ControlAddress => 'admin:p@ss:w#rd@10.0.100.1:40000',
    ControlDevice => '',
    Path => '',
  });
  check('DericamP2 guess_credentials succeeds', $c->guess_credentials(), 1);
  $c->sendCmd('cgi-bin/hi3510/ptzctrl.cgi?-step=0&-act=left');
  check('DericamP2 sendCmd builds encoded URL',
    $c->{ua}{reqs}[-1]->uri->as_string,
    'http://admin:p%40ss%3Aw%23rd@10.0.100.1:40000/cgi-bin/hi3510/ptzctrl.cgi?-step=0&-act=left');
  $c->getCamParams();
  check('DericamP2 getCamParams builds encoded URL',
    $c->{ua}{reqs}[-1]->uri->as_string,
    'http://admin:p%40ss%3Aw%23rd@10.0.100.1:40000/cgi-bin/hi3510/param.cgi?cmd=getimageattr');
}

# IPCAMIOS: placeholder ControlAddress falls back to Path + User/Pass
{
  my $c = make_driver('ZoneMinder::Control::IPCAMIOS', {
    ControlAddress => 'user:pass@ip',
    Path => 'http://192.168.1.50:8080/live',
    User => 'ios',
    Pass => 's@cret',
  });
  check('IPCAMIOS falls back to Path + User/Pass', $c->guess_credentials(), 1);
  $c->sendCmd('/parameters?');
  check('IPCAMIOS builds clean URL without double slash',
    $c->{ua}{reqs}[-1]->uri->as_string,
    'http://ios:s%40cret@192.168.1.50:8080/parameters?');
}

# IPCC7210W: keeps ControlDevice query credentials while using guess_credentials/fullUrl
{
  my $c = make_driver('ZoneMinder::Control::IPCC7210W', {
    ControlAddress => 'admin:p@ss@192.0.2.5:81',
    ControlDevice => 'user=cam&pwd=pw1',
    Path => '',
  });
  check('IPCC7210W guess_credentials succeeds', $c->guess_credentials(), 1);
  $c->sendCmd('reboot.cgi?');
  check('IPCC7210W keeps ControlDevice query and encodes ControlAddress password',
    $c->{ua}{reqs}[-1]->uri->as_string,
    'http://admin:p%40ss@192.0.2.5:81/reboot.cgi?user=cam&pwd=pw1');
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
