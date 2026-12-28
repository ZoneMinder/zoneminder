#!/usr/bin/perl
#
# Credential encoding tests for the Foscam control modules.
#
# FI8908W and FI9821W_Y2k take "user:password" from ControlDevice and put the
# halves in the query string. FI8918W appends the documented
# "user=xxx&pwd=yyy" ControlDevice value to the query string. In all three the
# values used to go out as typed, so & + # or a space cut or changed the query
# and the camera saw the wrong credentials.
#
# Run as: perl tests/perl/test_foscam_credential_encoding.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

use URI;
use URI::Escape qw( uri_unescape );
use ZoneMinder::Control::FI8908W;
use ZoneMinder::Control::FI9821W_Y2k;
use ZoneMinder::Control::FI8918W;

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

sub fi8908w_url {
  my ($device) = @_;
  my $ua = FakeUA->new;
  my $control = bless {
    ua => $ua,
    Monitor => {
      Id => 1,
      ControlAddress => '192.0.2.1:80',
      ControlDevice => $device,
    },
  }, 'ZoneMinder::Control::FI8908W';
  $control->moveConUp();
  return $ua->{reqs}[0];
}

sub fi9821w_credentials {
  my ($device) = @_;
  my $ua = FakeUA->new;
  my $control = bless {
    ua => $ua,
    Monitor => {
      Id => 1,
      ControlAddress => '192.0.2.1',
      ControlDevice => $device,
    },
  }, 'ZoneMinder::Control::FI9821W_Y2k';
  $control->sendCmd('ptzStopRun');
  my $url = $ua->{reqs}[0] // '';
  my ($user) = $url =~ /[?&]usr=([^&]*)/;
  my ($password) = $url =~ /[?&]pwd=([^&]*)$/;
  $password =~ s/%26\d+$// if defined $password;
  return (uri_unescape($user // ''), uri_unescape($password // ''));
}

sub fi8918w_url {
  my ($device) = @_;
  my $ua = FakeUA->new;
  my $control = bless {
    ua => $ua,
    Monitor => {
      Id => 1,
      ControlAddress => '192.0.2.1:80',
      ControlDevice => $device,
      AutoStopTimeout => 0,
    },
  }, 'ZoneMinder::Control::FI8918W';
  $control->moveConUp();
  return $ua->{reqs}[0];
}

my $user = 'a&b#c';
my $password = 'p+w 100% &x=1';

{
  my $params = query_pairs(fi8908w_url("$user:$password"));
  check('FI8908W encodes username', $params->{user}, $user);
  check('FI8908W encodes password', $params->{pwd}, $password);
  check('FI8908W does not leak a parameter from the password',
    exists $params->{x} ? 1 : 0, 0);
}

{
  my ($got_user, $got_password) = fi9821w_credentials("$user:$password");
  check('FI9821W_Y2k encodes username', $got_user, $user);
  check('FI9821W_Y2k encodes password', $got_password, $password);
}

# A setting already percent-encoded by hand keeps working
{
  my $params = query_pairs(fi8908w_url('admin:pa%26ss'));
  check('FI8908W keeps an encoded password', $params->{pwd}, 'pa&ss');
  my (undef, $got_password) = fi9821w_credentials('admin:pa%26ss');
  check('FI9821W_Y2k keeps an encoded password', $got_password, 'pa&ss');
}

{
  my $params = query_pairs(fi8918w_url('user=a+b&pwd=p+w #1'));
  check('FI8918W encodes plus in username', $params->{user}, 'a+b');
  check('FI8918W encodes plus, space and hash in password',
    $params->{pwd}, 'p+w #1');
}

{
  my $params = query_pairs(fi8918w_url('user=admin&pwd=s e#r&channel=2'));
  check('FI8918W encodes a password with a space and a hash',
    $params->{pwd}, 's e#r');
  check('FI8918W keeps the parameters after the password',
    $params->{channel}, '2');
}

{
  my $params = query_pairs(fi8918w_url('user=admin&pwd=secret'));
  check('FI8918W leaves an ordinary username unchanged', $params->{user}, 'admin');
  check('FI8918W leaves an ordinary password unchanged', $params->{pwd}, 'secret');
}

{
  my $params = query_pairs(fi8918w_url('user=admin&pwd=a%26b'));
  check('FI8918W does not double-encode an already encoded password',
    $params->{pwd}, 'a&b');
}

# ControlDevice comes from the database as a character string, so a password
# outside ASCII must go out as UTF-8 and must not stop the command.
foreach my $case (["p\x{20AC}ss", 'p%E2%82%ACss'], ["p\x{E9}ss", 'p%C3%A9ss']) {
  my ($password, $encoded) = @$case;
  foreach my $module (
    ['FI8908W', sub { fi8908w_url("admin:$password") }],
    ['FI8918W', sub { fi8918w_url("user=admin&pwd=$password") }],
    ['FI9821W_Y2k', sub {
      my $ua = FakeUA->new;
      my $control = bless { ua => $ua, Monitor => { Id => 1,
        ControlAddress => '192.0.2.1', ControlDevice => "admin:$password" } },
        'ZoneMinder::Control::FI9821W_Y2k';
      $control->sendCmd('ptzStopRun');
      return $ua->{reqs}[0];
    }],
  ) {
    my ($name, $url_for) = @$module;
    my $url = eval { $url_for->() } // '';
    check("$name sends a non ASCII password as UTF-8 ($encoded)",
      index($url, "pwd=$encoded") >= 0 ? 1 : 0, 1);
  }
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
