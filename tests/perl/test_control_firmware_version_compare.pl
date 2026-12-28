#!/usr/bin/perl
#
# HikVision and Amcrest check_firmware() decided whether an update is available
# with a string comparison of the version numbers. "V5.7.9" lt "V5.7.18" is
# false, so a camera on 5.7.9 was told it was current when 5.7.18 is out, and a
# camera on 5.7.10 was told 5.7.9 was an update.
#
# Run as: perl tests/perl/test_control_firmware_version_compare.pl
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
  if (!eval { require URI::Encode; 1 }) {
    $INC{'URI/Encode.pm'} = __FILE__;
    no strict 'refs';
    *{'URI::Encode::uri_encode'} = sub { return $_[0]; };
  }
  if (!eval { require XML::LibXML; 1 }) {
    $INC{'XML/LibXML.pm'} = __FILE__;
  }
  package ZoneMinder::Memory;
  sub zmMemVerify { return 1; }
  sub zmMemKey { return undef; }
  sub zmMemInvalidate { return 1; }
}

use ZoneMinder::Control::HikVision;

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

# DS-2CD2046G2-I is listed with latest_version V5.7.18, DS-2CD2142FWD-I with V5.5.82.
sub update_available {
  my ($firmware, $model) = @_;
  $model //= 'DS-2CD2046G2-I';
  no warnings ('redefine', 'once');
  local *ZoneMinder::Control::HikVision::get_config = sub {
    return { 'ISAPI/System/deviceInfo' => { model => $model, firmwareVersion => $firmware } };
  };
  local *ZoneMinder::Control::HikVision::Dumper = sub { return '' };
  my $control = bless {}, 'ZoneMinder::Control::HikVision';
  open(my $null, '>', '/dev/null');
  my $old = select($null);
  my %result = $control->check_firmware();
  select($old);
  return $result{update_available} ? 1 : 0;
}

check('V5.7.9 is older than V5.7.18', update_available('V5.7.9'), 1);
check('V5.7.18 is current', update_available('V5.7.18'), 0);
check('V5.7.20 is newer, no update', update_available('V5.7.20'), 0);
check('V5.6.30 is older', update_available('V5.6.30'), 1);
check('V5.5.100 is newer than V5.5.82, no update', update_available('V5.5.100', 'DS-2CD2142FWD-I'), 0);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
