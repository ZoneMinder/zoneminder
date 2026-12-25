#!/usr/bin/perl
#
# zmpkg.pl builds the alarm server command as root from ZM_OPT_ALS_PORT, which anyone with
# System=Edit can set. Only a port number may go in. refs GHSA-4vc8-vqpw-ffjm
#
# Runs the block from the template with runCommand stubbed.
# Run as: perl tests/perl/test_zmpkg_alarmserver_port.pl
#
use strict;
use warnings;
use FindBin;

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

my $source = do {
  my $path = "$FindBin::Bin/../../scripts/zmpkg.pl.in";
  open(my $fh, '<', $path) or die "Can't open $path: $!";
  local $/;
  <$fh>;
};
my ($block) = $source =~ /^(    if \(\$Config\{ZM_OPT_USE_ALARMSERVER\} *\) \{.*?^    \}\n)/ms
  or die 'Could not find the alarm server block in zmpkg.pl.in';

our %Config;
my (@commands, @errors);
sub runCommand { push @commands, $_[0]; }
sub Error { push @errors, $_[0]; }

sub started {
  my ($port) = @_;
  @commands = @errors = ();
  %Config = (ZM_OPT_USE_ALARMSERVER => 1, ZM_OPT_ALS_PORT => $port,
    ZM_OPT_ALS_LOGENTRY => 1, ZM_OPT_ALS_TRIGGEREVENT => 0, ZM_OPT_ALS_ALARM => 0);
  eval $block;
  die $@ if $@;
  return join('|', @commands);
}

check('a port number starts it', started('5555'),
  'zmdc.pl start zmalarm-server.py 5555 --log=y --event=n --alarm=n');
check('without an error', scalar @errors, 0);

foreach my $port ('5555; id', "5555\nid", "5555\n", '$(id)', '`id`', '5555 --log=n', '-1', '123456', '') {
  (my $name = $port) =~ s/\n/\\n/g;
  check("port '$name' does not start it", started($port), '');
  check('and logs an error', scalar @errors, 1);
}

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
