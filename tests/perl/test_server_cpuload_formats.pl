#!/usr/bin/perl
# Server::CpuLoad() reads the three load averages from uptime. Linux separates
# them with ", ", macOS and some other systems with a space, and a locale may
# write the decimal point as a comma. All of them must give the three numbers;
# output that holds no load averages gives undef.
# ZM_TEST_ROOT may point at another copy of the tree.
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

my $root;
BEGIN {
  $root = $ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..";
  unshift @INC, "$root/scripts/ZoneMinder/lib";
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  $INC{'ZoneMinder/Object.pm'} = 1;
  package ZoneMinder::Base;
  our $VERSION = '0';
  package ZoneMinder::Config;
  our %Config;
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = sub { return 1; } for qw(Debug Info Warning Error Fatal);
  }
  package ZoneMinder::Object;
  our $VERSION = '0';
  sub import {}
}

require ZoneMinder::Server;

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

# CpuLoad runs "uptime" from the PATH, so put one in front that prints what the test says.
my $bin = tempdir(CLEANUP => 1);
$ENV{PATH} = "$bin:$ENV{PATH}";
$ENV{ZM_TEST_UPTIME} = '';
open(my $fh, '>', "$bin/uptime") or die "Can't write $bin/uptime: $!";
print $fh "#!/bin/sh\nprintf '%s\\n' \"\$ZM_TEST_UPTIME\"\n";
close($fh);
chmod(0755, "$bin/uptime");

sub loads {
  my ($uptime) = @_;
  $ENV{ZM_TEST_UPTIME} = $uptime;
  my @loads = ZoneMinder::Server::CpuLoad();
  # Whitespace around a number does not change it where the value is stored.
  return join('|', map { defined($_) ? do { (my $n = $_) =~ s/^\s+|\s+$//g; $n } : 'undef' } @loads);
}

check('Linux', loads(' 10:40:01 up 1 day,  2:03,  1 user,  load average: 0.15, 0.20, 0.25'), '0.15|0.20|0.25');
check('Linux, comma decimal point', loads(' 10:40:01 up 1 Tag,  2:03,  1 Benutzer,  Durchschnittslast: 0,15, 0,20, 0,25'), '0.15|0.20|0.25');
check('OpenBSD and FreeBSD', loads('10:40AM  up 3 days, 2:03, 1 user, load averages:  0.52,  0.58,  0.59'), '0.52|0.58|0.59');
check('macOS', loads('14:44  up 2 days, 11:16, 1 user, load averages: 8.41 7.72 5.38'), '8.41|7.72|5.38');
check('macOS, comma decimal point', loads('14:44  up 2 days, 11:16, 1 user, load averages: 8,41 7,72 5,38'), '8.41|7.72|5.38');
check('two numbers only', loads('14:44  up 2 days, load averages: 8.41 7.72'), 'undef|undef|undef');
check('no load averages', loads('uptime: something went wrong'), 'undef|undef|undef');

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
