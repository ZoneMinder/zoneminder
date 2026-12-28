#!/usr/bin/perl
#
# ZoneMinder::Control::Reolink must keep an IPv6 Control Address in one piece.
#
# open() split the host at its first colon. A bare IPv6 literal was then
# rebuilt without brackets, so http://2001:db8::5/... was unparseable and the
# Host header was invalid. A bracketed address without a port was handed the
# closing bracket as its port instead of 80. A bracketed address with a port
# happened to be rejoined unchanged.
#
# Run as: perl tests/perl/test_reolink_ipv6.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

use ZoneMinder::Control::Reolink;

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

package FakeResponse;
sub new { return bless {}, shift; }
sub is_success { 1 }
sub status_line { '200 OK' }

package main;

my @requests;
{
  no warnings qw(redefine once);
  *ZoneMinder::Control::Reolink::loadMonitor = sub { };
  *LWP::UserAgent::request = sub {
    push @requests, [ $_[1]->uri.'', $_[1]->header('Host') ];
    return FakeResponse->new();
  };
}

sub request_for {
  my ($address) = @_;
  @requests = ();
  my $c = bless {Monitor => {ControlAddress => $address}},
    'ZoneMinder::Control::Reolink';
  $c->open();
  $c->sendCmd('onvif/PTZ', 'body', 'application/soap+xml');
  return @{$requests[0]};
}

my ($url, $host) = request_for('admin:pass@[2001:db8::5]:8000');
check('IPv6 url keeps the brackets and port', $url,
  'http://[2001:db8::5]:8000/onvif/PTZ');
check('IPv6 Host header keeps the brackets and port', $host,
  '[2001:db8::5]:8000');

($url, $host) = request_for('admin:pass@[2001:db8::5]');
check('IPv6 address without a port uses 80', $url,
  'http://[2001:db8::5]:80/onvif/PTZ');
check('IPv6 Host header without a port uses 80', $host,
  '[2001:db8::5]:80');

($url, $host) = request_for('admin:pass@2001:db8::5');
check('a bare IPv6 address is bracketed', $url,
  'http://[2001:db8::5]:80/onvif/PTZ');
check('a bare IPv6 Host header is bracketed', $host,
  '[2001:db8::5]:80');

($url, $host) = request_for('admin:pass@10.1.2.1:8899');
check('IPv4 url is unchanged', $url, 'http://10.1.2.1:8899/onvif/PTZ');
check('IPv4 Host header is unchanged', $host, '10.1.2.1:8899');

($url, $host) = request_for('admin:pass@10.1.2.1');
check('IPv4 address without a port uses 80', $url,
  'http://10.1.2.1:80/onvif/PTZ');
check('IPv4 Host header without a port uses 80', $host, '10.1.2.1:80');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
