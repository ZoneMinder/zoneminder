#!/usr/bin/perl
#
# ZoneMinder::Control::FoscamCGI zoomStop() used $self->{stop_command}, which
# holds a pan/tilt stop code (or an arrayref after a diagonal move, sending
# command=ARRAY(0x...)). It should always send the zoom stop codes (19 and 17).
#
# Run as: perl tests/perl/test_foscamcgi_zoomstop.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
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
use ZoneMinder::Control::FoscamCGI;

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

package FakeUA;
sub new { return bless {cmds => []}, shift; }
sub request {
  my ($self, $req) = @_;
  if ($req->uri->query =~ /command=([^&]+)/) {
    push @{$self->{cmds}}, $1;
  }
  return HTTP::Response->new(200);
}

package main;

sub zoom_stops_after {
  my ($stop_command) = @_;
  my $ua = FakeUA->new();
  my $c = bless {
    ua => $ua,
    stop_command => $stop_command,
    Monitor => { ControlAddress => '192.0.2.1', ControlDevice => '', AutoStopTimeout => 0 },
  }, 'ZoneMinder::Control::FoscamCGI';
  $c->zoomStop();
  return join(',', @{$ua->{cmds}});
}

check('zoomStop with unset stop_command sends 19,17', zoom_stops_after(undef), '19,17');
check('zoomStop after cardinal move (stop=1) still sends 19,17', zoom_stops_after('1'), '19,17');
check('zoomStop after diagonal move (arrayref) sends 19,17 not ARRAY(...)', zoom_stops_after(['1', '5']), '19,17');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
