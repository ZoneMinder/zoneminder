#!/usr/bin/perl
#
# Credential encoding tests for the control modules that paste the ControlDevice
# field into the camera URL.
#
# FOSCAMR2C and SPP1802SWPTZ append a documented "user=xxx&pwd=yyy" (FOSCAMR2C
# uses "usr") ControlDevice, and FI9831W appends "usr=xxx&pwd=yyy". All three
# used to paste the values verbatim, so a password with & + # % or a space cut
# or changed the query and the camera saw the wrong credentials.
#
# Run as: perl tests/perl/test_control_device_credential_encoding.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

use URI;
use ZoneMinder::Control::FOSCAMR2C;
use ZoneMinder::Control::SPP1802SWPTZ;
use ZoneMinder::Control::FI9831W;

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
sub new { return bless {reqs => []}, $_[0]; }
sub agent {}
sub request {
  my ($self, $req) = @_;
  push @{$self->{reqs}}, $req->uri->as_string;
  return FakeResponse->new;
}

package main;

sub query_pairs {
  my ($url) = @_;
  my %params;
  my @pairs = URI->new($url)->query_form;
  while (@pairs) {
    my ($name, $value) = splice(@pairs, 0, 2);
    $params{$name} = $value;
  }
  return \%params;
}

# Build a control object with a fake UserAgent so sendCmd records the request
# instead of touching the network.
sub control_for {
  my ($class, $device) = @_;
  my $ua = FakeUA->new;
  my $control = bless {
    ua => $ua,
    state => 'open',
    Monitor => {
      Id => 1,
      ControlAddress => '192.0.2.1:80',
      ControlDevice => $device,
      AutoStopTimeout => 0,
    },
  }, $class;
  return ($control, $ua);
}

sub url_for {
  my ($class, $device, $method) = @_;
  my ($control, $ua) = control_for($class, $device);
  if ($method eq 'sendCmd') {
    $control->sendCmd('ptzMoveUp');
  } else {
    $control->$method();
  }
  return $ua->{reqs}[0] // '';
}

sub check_credentials {
  my ($label, $class, $device, $user_key, $user, $password) = @_;
  my $url = url_for($class, $device, 'moveConUp');
  my $params = query_pairs($url);
  check("$label keeps the username", $params->{$user_key}, $user);
  check("$label keeps the whole password", $params->{pwd}, $password);
  check("$label does not split a parameter out of the password",
    exists $params->{ss} ? 1 : 0, 0);
}

# FOSCAMR2C documents usr=...&pwd=...
check_credentials('FOSCAMR2C encodes a raw ampersand in the password',
  'ZoneMinder::Control::FOSCAMR2C', 'usr=admin&pwd=pa&ss', 'usr', 'admin', 'pa&ss');
check_credentials('FOSCAMR2C encodes punctuation and a space in the password',
  'ZoneMinder::Control::FOSCAMR2C', 'usr=a+b#c&pwd=p+w %zz #1', 'usr', 'a+b#c', 'p+w %zz #1');
{
  my $params = query_pairs(url_for('ZoneMinder::Control::FOSCAMR2C',
    'usr=admin&pwd=a%26b', 'moveConUp'));
  check('FOSCAMR2C does not double-encode an already encoded password',
    $params->{pwd}, 'a&b');
}

# SPP1802SWPTZ documents user=...&pwd=...
check_credentials('SPP1802SWPTZ encodes a raw ampersand in the password',
  'ZoneMinder::Control::SPP1802SWPTZ', 'user=admin&pwd=pa&ss', 'user', 'admin', 'pa&ss');
check_credentials('SPP1802SWPTZ encodes punctuation and a space in the password',
  'ZoneMinder::Control::SPP1802SWPTZ', 'user=a+b#c&pwd=p+w %zz #1', 'user', 'a+b#c', 'p+w %zz #1');
{
  my $params = query_pairs(url_for('ZoneMinder::Control::SPP1802SWPTZ',
    'user=admin&pwd=a%26b', 'moveConUp'));
  check('SPP1802SWPTZ does not double-encode an already encoded password',
    $params->{pwd}, 'a&b');
}

# FI9831W documents usr=...&pwd=...
{
  my $params = query_pairs(url_for('ZoneMinder::Control::FI9831W',
    'usr=admin&pwd=pa&ss', 'sendCmd'));
  check('FI9831W keeps the username', $params->{usr}, 'admin');
  check('FI9831W keeps the whole password', $params->{pwd}, 'pa&ss');
  check('FI9831W does not split a parameter out of the password',
    exists $params->{ss} ? 1 : 0, 0);
}
{
  my $params = query_pairs(url_for('ZoneMinder::Control::FI9831W',
    'usr=a+b#c&pwd=p+w %zz #1', 'sendCmd'));
  check('FI9831W encodes punctuation and a space in the password',
    $params->{pwd}, 'p+w %zz #1');
}
{
  my $params = query_pairs(url_for('ZoneMinder::Control::FI9831W',
    'usr=admin&pwd=a%26b', 'sendCmd'));
  check('FI9831W does not double-encode an already encoded password',
    $params->{pwd}, 'a&b');
}

# ControlDevice comes from the database as a character string, so a password
# outside ASCII must go out as UTF-8 and must not stop the command.
foreach my $case (["p\x{20AC}ss", 'p%E2%82%ACss'], ["p\x{E9}ss", 'p%C3%A9ss']) {
  my ($password, $encoded) = @$case;
  foreach my $module (
    ['FOSCAMR2C', "usr=admin&pwd=$password", 'moveConUp'],
    ['SPP1802SWPTZ', "user=admin&pwd=$password", 'moveConUp'],
    ['FI9831W', "usr=admin&pwd=$password", 'sendCmd'],
  ) {
    my ($name, $device, $method) = @$module;
    my $url = eval { url_for("ZoneMinder::Control::$name", $device, $method) } // '';
    check("$name sends a non ASCII password as UTF-8 ($encoded)",
      index($url, "pwd=$encoded") >= 0 ? 1 : 0, 1);
  }
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
