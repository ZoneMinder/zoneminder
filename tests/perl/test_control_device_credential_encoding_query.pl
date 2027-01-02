#!/usr/bin/perl
#
# Floureon, Wanscam, WanscamHW0025 and IPCC7210W append the monitor's ControlDevice
# ("user=admin&pwd=secret") to the camera's CGI query. The values went out as
# typed, so a & + # % or space in the password cut or changed the query and the
# camera saw the wrong credentials. They are encoded now.
#
# Run as: perl tests/perl/test_control_device_credential_encoding_query.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
  # The generated modules are not present in a source checkout.
  $INC{$_} = 1 for qw(ZoneMinder/Base.pm ZoneMinder/Config.pm ZoneMinder/Logger.pm ZoneMinder/Control.pm);
  package ZoneMinder::Base; our $VERSION = '0'; sub ZM_VERSION () { '0' }
  package ZoneMinder::Control;
  sub new { return bless {}, shift; }
  sub printMsg { }
  sub fullUrl {
    my ($self, $url) = @_;
    return $url if !$self->{BaseURL};
    (my $base = $self->{BaseURL}) =~ s{/+$}{};
    $url =~ s{^/+}{};
    return "$base/$url";
  }
  package ZoneMinder::Config; sub import { }
  package ZoneMinder::Logger;
  sub import {
    no strict 'refs';
    my $c = caller();
    *{$c.'::'.$_} = sub { 1 } for qw(Debug Info Warning Error Fatal);
    *{$c.'::urlForLog'} = sub { return $_[0]; };
  }
  package main;
  if (!eval { require URI::Encode; 1 }) {
    delete $INC{'URI/Encode.pm'};
    $INC{'URI/Encode.pm'} = __FILE__;
    no strict 'refs';
    *{'URI::Encode::uri_encode'} = sub { return $_[0]; };
  }
}

use URI;
use ZoneMinder::Control::Floureon;
use ZoneMinder::Control::Wanscam;
use ZoneMinder::Control::WanscamHW0025;
use ZoneMinder::Control::IPCC7210W;

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name\n  got:  $got\n  want: $want\n"; }
}

package FakeResponse;
sub new { return bless {}, $_[0]; }
sub is_success { 1 }
sub status_line { '200 OK' }
sub decoded_content { '' }

package FakeUA;
sub new { return bless {reqs => []}, $_[0]; }
sub request { my ($s, $r) = @_; push @{$s->{reqs}}, $r->uri.''; return FakeResponse->new; }

package main;

sub url_for {
  my ($class, $device, $cmd) = @_;
  my $ua = FakeUA->new;
  my $control = bless {
    ua => $ua, state => 'open', BaseURL => 'http://192.0.2.1:80/',
    Monitor => { Id => 1, ControlAddress => '192.0.2.1:80', ControlDevice => $device, AutoStopTimeout => 0 },
  }, $class;
  open(my $null, '>', '/dev/null');
  my $old = select($null);
  $control->sendCmd($cmd);
  select($old);
  return $ua->{reqs}[0];
}

sub creds {
  my ($url) = @_;
  my %p = URI->new($url)->query_form;
  return join('|', map { defined $p{$_} ? $p{$_} : '' } qw(user usr pwd));
}

foreach my $case (
  ['ZoneMinder::Control::Floureon', 'decoder_control.cgi?command=0'],
  ['ZoneMinder::Control::Wanscam', 'decoder_control.cgi?command=0&'],
  ['ZoneMinder::Control::WanscamHW0025', 'decoder_control.cgi?command=0&'],
  ['ZoneMinder::Control::IPCC7210W', 'decoder_control.cgi?command=0&onestep=1&'],
) {
  my ($class, $cmd) = @$case;
  my $name = $class; $name =~ s/.*:://;
  my $url = url_for($class, 'user=admin&pwd=pa+ss w#rd%41', $cmd);
  check("$name keeps the whole password", creds($url), 'admin||pa+ss w#rdA');
  $url = url_for($class, 'user=admin&pwd=plain', $cmd);
  check("$name leaves a plain password alone", creds($url), 'admin||plain');
  # An & not followed by a name= is part of the password, as in FI9831W
  $url = url_for($class, 'user=admin&pwd=a&b', $cmd);
  check("$name keeps an & in the password", creds($url), 'admin||a&b');
  $url = url_for($class, 'pwd=x&y z&user=admin', $cmd);
  check("$name keeps an & before the next field", creds($url), 'admin||x&y z');
}

exit($failures ? 1 : 0);
