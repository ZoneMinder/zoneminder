#!/usr/bin/perl
#
# ZoneMinder::Control and the monitor's Verify TLS setting (Monitors.VerifyTLS).
#
# When a request to an https camera fails on its certificate, the control
# modules send it again without the check and keep the check off. The retry
# carries the camera's credentials. That stays the default, because cameras
# usually ship a self-signed certificate. A monitor with Verify TLS on is not
# retried: the request fails and the agent keeps verifying.
#
# Run as: perl tests/perl/test_control_verify_tls.pl
# ZM_CONTROL_LIB may name another scripts/ZoneMinder/lib to test instead.
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
use lib ($ENV{ZM_CONTROL_LIB} // ());

BEGIN {
  # Optional CPAN modules that are only used by the config helpers.
  if (!eval { require URI::Encode; 1 }) {
    delete $INC{'URI/Encode.pm'};
    $INC{'URI/Encode.pm'} = __FILE__;
    no strict 'refs';
    *{'URI::Encode::uri_encode'} = sub { return $_[0]; };
  }
}

use LWP::UserAgent;
use HTTP::Request;
use ZoneMinder::Control;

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
sub new { return bless {status => $_[1]}, $_[0]; }
sub is_success { $_[0]->{status} =~ /^2/ ? 1 : 0 }
sub status_line { $_[0]->{status} }
sub content { '' }
sub decoded_content { '' }

# A camera with a self-signed certificate: refused until the agent has been
# told not to verify. Counts what it was asked.
package FakeUserAgent;
sub new { return bless {verify => 1, requests => 0}, $_[0]; }
sub answer {
  my $self = shift;
  $self->{requests}++;
  return FakeResponse->new('500 SSL certificate verify failed') if $self->{verify};
  return FakeResponse->new('200 OK');
}
sub get { return $_[0]->answer(); }
sub request { return $_[0]->answer(); }
sub ssl_opts {
  my ($self, %opts) = @_;
  $self->{verify} = 0 if exists $opts{verify_hostname} and !$opts{verify_hostname};
}

package main;

sub control {
  my $verify_tls = shift;
  my $monitor = {Id => 7, ControlAddress => 'https://192.0.2.1'};
  $monitor->{VerifyTLS} = $verify_tls if defined $verify_tls;
  return bless {
    Monitor => $monitor,
    BaseURL => 'https://192.0.2.1/',
    ua => FakeUserAgent->new(),
  }, 'ZoneMinder::Control';
}

my %calls = (
  get => sub { $_[0]->get('cgi-bin/ptz.cgi?move=up') },
  put => sub { $_[0]->put('cgi-bin/ptz.cgi', 'move=up') },
  post => sub { $_[0]->post('cgi-bin/ptz.cgi', {move => 'up'}) },
);

foreach my $method (sort keys %calls) {
  foreach my $off (undef, 0) {
    my $c = control($off);
    my $res = $calls{$method}->($c);
    my $label = "$method, Verify TLS ".(defined $off ? 'off' : 'not set');
    check("$label: retried without the check and answered", $res->status_line, '200 OK');
    check("$label: two requests", $c->{ua}->{requests}, 2);
    check("$label: the check stays off", $c->{ssl_verify_disabled}, 1);
  }

  my $c = control(1);
  my $res = $calls{$method}->($c);
  check("$method, Verify TLS on: the certificate failure is the answer", $res->status_line, '500 SSL certificate verify failed');
  check("$method, Verify TLS on: one request, no retry", $c->{ua}->{requests}, 1);
  check("$method, Verify TLS on: the agent still verifies", $c->{ua}->{verify}, 1);
  check("$method, Verify TLS on: the check is not marked off", $c->{ssl_verify_disabled} ? 1 : 0, 0);
}

# A failure that is not about the certificate is not retried either way.
check('another error is not a certificate failure', control(0)->tlsRetryAllowed('500 Can\'t connect to 192.0.2.1:443'), 0);
check('a module without a monitor (probe) may retry', (bless {}, 'ZoneMinder::Control')->tlsRetryAllowed('500 SSL certificate verify failed'), 1);

# The modules with a fallback or a switch of their own follow the same setting.
my $lib = ($ENV{ZM_CONTROL_LIB} // "$FindBin::Bin/../../scripts/ZoneMinder/lib").'/ZoneMinder/Control';
sub source { my $f = shift; local $/; open(my $fh, '<', "$lib/$f") or die "$lib/$f: $!"; return <$fh>; }
check('ONVIF asks before its retry', scalar(() = source('ONVIF.pm') =~ /tlsRetryAllowed\(/g), 1);
check('Dahua asks before both retries', scalar(() = source('Dahua.pm') =~ /tlsRetryAllowed\(/g), 2);
check('Grandstream keeps the check on when asked', scalar(() = source('Grandstream.pm') =~ /SSL_verify_mode => 0x00\) unless \$self->verifyTLS\(\);/g), 1);
check('Reolink_HTTP keeps the check on when asked (both places)', scalar(() = source('Reolink_HTTP.pm') =~ /eq 'https' and !\$self->verifyTLS\(\)\) \{/g), 2);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
