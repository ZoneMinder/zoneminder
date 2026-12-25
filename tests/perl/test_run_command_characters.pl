#!/usr/bin/perl
#
# ZoneMinder::General::runCommand puts its command through a shell, and zmpkg.pl calls it
# as root. Values from the database (ids, a local camera's device) are in that command, so
# it must refuse anything a shell would act on. refs GHSA-4vc8-vqpw-ffjm
#
# Runs the real sub from General.pm against a stand-in zmdc.pl.
# Run as: perl tests/perl/test_run_command_characters.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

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
  my $path = "$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/General.pm";
  open(my $fh, '<', $path) or die "Can't open $path: $!";
  local $/;
  <$fh>;
};
my ($sub) = $source =~ /^(sub runCommand \{.*?^\} # end sub runCommand)/ms
  or die 'Could not find runCommand in General.pm';

my $dir = tempdir(CLEANUP => 1);
open(my $fh, '>', "$dir/zmdc.pl") or die $!;
print $fh qq{#!/bin/sh\nfor a in "\$@"; do printf '[%s]' "\$a"; done\n};
close($fh);
chmod(0755, "$dir/zmdc.pl");

our %Config = (ZM_PATH_BIN => $dir);
our ($testedShellSyntax, $cmdPrefix, $cmdSuffix) = (0, '', '');
my @errors;
sub getCmdFormat { return ('', ''); }
sub Debug {}
sub Error { push @errors, $_[0]; }
sub logDebugging { return 0; }
eval $sub;
die $@ if $@;

# Every form the callers build
foreach (
  ['zmdc.pl check', '[check]'],
  ['zmdc.pl start zmc -m 12', '[start][zmc][-m][12]'],
  ['zmdc.pl start zmcontrol.pl --id 3', '[start][zmcontrol.pl][--id][3]'],
  ['zmdc.pl start zmfilter.pl --filter_id=4 --daemon', '[start][zmfilter.pl][--filter_id=4][--daemon]'],
  ['zmdc.pl start zmalarm-server.py 5555 --log=y --event=n', '[start][zmalarm-server.py][5555][--log=y][--event=n]'],
  [q{zmdc.pl start zmc -d '/dev/video0'}, '[start][zmc][-d][/dev/video0]'],
  [q{zmdc.pl start zmc -d '/dev/v4l/by-path/pci-0000:00:14.0-usb-0:1:1.0-video-index0'},
    '[start][zmc][-d][/dev/v4l/by-path/pci-0000:00:14.0-usb-0:1:1.0-video-index0]'],
) {
  check("runs $$_[0]", runCommand($$_[0]), $$_[1]);
}
check('no errors for those', scalar @errors, 0);

my $proof = "$dir/proof";
foreach my $command (
  "zmdc.pl start zmc -m 1; touch $proof",
  "zmdc.pl start zmc -m 1\ntouch $proof",
  "zmdc.pl start zmc -m 1 && touch $proof",
  "zmdc.pl start zmc -m 1 | touch $proof",
  "zmdc.pl start zmc -m \$(touch $proof)",
  "zmdc.pl start zmc -m `touch $proof`",
  "zmdc.pl start zmc -m 1 > $proof",
  "zmdc.pl start zmc -d 'x'; touch $proof; echo ''",
  "zmdc.pl start zmc -m 1\n",
) {
  (my $name = $command) =~ s/\Q$dir\E\///g;
  $name =~ s/\n/\\n/g;
  @errors = ();
  my $output = runCommand($command);
  check("does not run $name", (-e $proof ? 'side effect ' : '').($output // 'undef'), '');
  check('and logs an error', scalar @errors, 1);
  unlink $proof;
}

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
