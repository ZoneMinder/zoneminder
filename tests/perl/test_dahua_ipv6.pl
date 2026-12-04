#!/usr/bin/perl
#
# ZoneMinder::Control::Dahua open() with an IPv6 camera address.
#
# A bracketed IPv6 address has colons of its own, so open() took it for one that
# already names a port and left the default port off. The credentials were then
# registered under '[addr]' while LWP looks them up under '[addr]:80', so a
# camera that wants a login was never given one. The request is captured with a
# fake user agent, so nothing connects to a camera.
#
# Run as: perl tests/perl/test_dahua_ipv6.pl
# ZM_CONTROL_LIB may name another scripts/ZoneMinder/lib to test instead.
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
use lib ($ENV{ZM_CONTROL_LIB} // ());

use URI;
use ZoneMinder::Control::Dahua;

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

package FakeResponse;
sub new { return bless {}, $_[0]; }
sub is_success { 1 }
sub status_line { '200 OK' }

package FakeUA;
sub new { return bless {reqs => [], creds => []}, $_[0]; }
sub request {
  my ($self, $req) = @_;
  push @{$self->{reqs}}, $req;
  return FakeResponse->new();
}
sub credentials {
  my $self = shift;
  push @{$self->{creds}}, [@_];
}
sub agent {}
sub ssl_opts {}

package main;

sub open_camera {
  my ($addr) = @_;
  my $ua = FakeUA->new();
  no warnings 'redefine';
  local *LWP::UserAgent::new = sub { return $ua; };
  $ZoneMinder::Control::Dahua::PROTOCOL = 'http://';
  $ZoneMinder::Control::Dahua::ADDRESS = '';
  $ZoneMinder::Control::Dahua::USERNAME = '';
  $ZoneMinder::Control::Dahua::PASSWORD = '';
  my $c = bless {
    Monitor => { Id => 1, ControlAddress => $addr, Path => '' },
  }, 'ZoneMinder::Control::Dahua';
  $c->open();
  my $url = $ua->{reqs}[0] ? $ua->{reqs}[0]->uri()->as_string() : '';
  my $key = $ua->{creds}[0] ? $ua->{creds}[0][0] : undef;
  return ($url, $key);
}

my $cgi = '/cgi-bin/configManager.cgi?action=getConfig&name=Ptz';
my @cases = (
  ['[2001:db8::1]',                    "http://[2001:db8::1]:80$cgi",   '[2001:db8::1]:80'],
  ['user:pass@[2001:db8::1]',          "http://[2001:db8::1]:80$cgi",   '[2001:db8::1]:80'],
  ['http://user:pass@[2001:db8::1]',   "http://[2001:db8::1]:80$cgi",   '[2001:db8::1]:80'],
  ['https://user:pass@[2001:db8::1]',  "https://[2001:db8::1]:443$cgi", '[2001:db8::1]:443'],
  ['user:pass@[2001:db8::1]:8080',     "http://[2001:db8::1]:8080$cgi", '[2001:db8::1]:8080'],
  ['https://[2001:db8::1]:8443',       "https://[2001:db8::1]:8443$cgi", '[2001:db8::1]:8443'],
  ['user:pass@cam',                    "http://cam:80$cgi",             'cam:80'],
  ['user:pass@cam:8080',               "http://cam:8080$cgi",           'cam:8080'],
  ['user:pass@192.0.2.7',              "http://192.0.2.7:80$cgi",       '192.0.2.7:80'],
);
foreach my $case (@cases) {
  my ($url, $key) = open_camera($case->[0]);
  check("url for $case->[0]", $url, $case->[1]);
  check("credentials key for $case->[0]", $key, $case->[2]);
  check("credentials key for $case->[0] is the key LWP looks up", $key, URI->new($url)->host_port());
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
