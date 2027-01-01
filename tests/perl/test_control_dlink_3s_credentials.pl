#!/usr/bin/perl
#
# ZoneMinder::Control::{3S,DCS3415,DCS5020L} parse credentials via
# Control->guess_credentials() instead of concatenating ControlAddress raw.
#
# Run as: perl tests/perl/test_control_dlink_3s_credentials.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
  # Stub Config/Logger/Base so this test runs without a configured zm.conf or DB.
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
use ZoneMinder::Control::3S;
use ZoneMinder::Control::DCS3415;
use ZoneMinder::Control::DCS5020L;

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
  return HTTP::Response->new(200);
}

package main;

sub make_driver {
  my ($class, $monitor) = @_;
  my $c = bless {
    Monitor => $monitor,
    ua      => FakeControlUA->new(),
    realm   => '',
  }, $class;
  return $c;
}

# 3S: special chars in ControlAddress password and no double slash on leading /
{
  my $c = make_driver('ZoneMinder::Control::3S', {
    ControlAddress => 'admin:p@ss:w#rd@192.168.1.10:8080',
    Path => '',
  });
  check('3S guess_credentials succeeds for special-char password', $c->guess_credentials(), 1);
  $c->sendCmd('/restart.cgi');
  my $req = $c->{ua}{reqs}[0];
  check('3S sends percent-encoded credentials and no double slash',
    $req->uri->as_string, 'http://admin:p%40ss%3Aw%23rd@192.168.1.10:8080/restart.cgi');
  check('3S decoded password stored cleanly', $c->{password}, 'p@ss:w#rd');
}

# 3S: falls back to Path + User/Pass when ControlAddress is placeholder
{
  my $c = make_driver('ZoneMinder::Control::3S', {
    ControlAddress => 'user:pass@ip',
    Path => 'rtsp://192.168.1.11:554/stream1',
    User => 'cam',
    Pass => 's@cret',
  });
  check('3S falls back to Path when ControlAddress is placeholder', $c->guess_credentials(), 1);
  $c->sendCmd('ptz.cgi?move=up');
  my $req = $c->{ua}{reqs}[0];
  check('3S uses http scheme and User/Pass fallback',
    $req->uri->as_string, 'http://cam:s%40cret@192.168.1.11/ptz.cgi?move=up');
}

# DCS3415: special chars in ControlAddress password
{
  my $c = make_driver('ZoneMinder::Control::DCS3415', {
    ControlAddress => 'admin:p@ss@10.1.2.1:40000',
    Path => '',
  });
  check('DCS3415 guess_credentials succeeds', $c->guess_credentials(), 1);
  $c->sendCmd('camctrl.cgi?channel=0&camid=1&zoom=tele');
  my $req = $c->{ua}{reqs}[0];
  check('DCS3415 builds clean encoded URL',
    $req->uri->as_string, 'http://admin:p%40ss@10.1.2.1:40000/cgi-bin/viewer/camctrl.cgi?channel=0&camid=1&zoom=tele');
}

# DCS5020L: special chars in ControlAddress password and POST endpoint
{
  my $c = make_driver('ZoneMinder::Control::DCS5020L', {
    ControlAddress => 'admin:p@ss@10.1.2.2:80',
    Path => '',
  });
  check('DCS5020L guess_credentials succeeds', $c->guess_credentials(), 1);
  $c->sendCmd('PanSingleMoveDegree=1', 'pantiltcontrol');
  my $req = $c->{ua}{reqs}[0];
  check('DCS5020L builds clean encoded POST URL',
    $req->uri->as_string, 'http://admin:p%40ss@10.1.2.2/pantiltcontrol.cgi');
  check('DCS5020L keeps POST method', $req->method, 'POST');
  check('DCS5020L keeps body', $req->content, 'PanSingleMoveDegree=1');
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
