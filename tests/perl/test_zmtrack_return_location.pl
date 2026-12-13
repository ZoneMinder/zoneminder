#!/usr/bin/perl
#
# zmtrack.pl returning to a saved ReturnLocation.
#
# The monitor form keeps a saved return location even when the control no
# longer offers it (587f2bb9a), so a control-type change or a smaller preset
# count can leave ReturnLocation=0 without HasHomePreset, or a preset above
# NumPresets.  zmcontrol does not check those flags and several shipped
# controls under-report them while implementing the command, so Return() sends
# the command anyway and only warns once that the control does not list it.
#
# Run as: perl tests/perl/test_zmtrack_return_location.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

sub write_file {
  my ($path, $content) = @_;
  open(my $fh, '>', $path) or die "Can't write $path: $!";
  print $fh $content;
  close($fh);
}

my $dir = tempdir(CLEANUP => 1);
make_path("$dir/lib/ZoneMinder");

write_file("$dir/lib/ZoneMinder.pm", <<'EOM');
package ZoneMinder;
use strict;
use warnings;

our %Config = (ZM_PATH_BIN => '/bin');

sub import {
  no strict 'refs';
  my $caller = caller();
  *{$caller.'::Config'} = \%Config;
  *{$caller.'::logInit'} = sub { 1 };
  *{$caller.'::logSetSignal'} = sub { 1 };
  *{$caller.'::logDebugging'} = sub { 0 };
  *{$caller.'::Debug'} = sub { 1 };
  *{$caller.'::Info'} = sub { 1 };
  *{$caller.'::Warning'} = sub { print "WARN: $_[0]\n"; 1 };
  *{$caller.'::Fatal'} = sub { die "FATAL: $_[0]\n"; };
  *{$caller.'::zmDbConnect'} = sub { return bless {}, 'MockDBH'; };
  *{$caller.'::zmMemVerify'} = sub { 1 };
  *{$caller.'::zmMonitorSuspend'} = sub { 1 };
  *{$caller.'::zmMonitorResume'} = sub { 1 };
  # No alarms: exercise the startup Return() only.
  *{$caller.'::zmIsAlarmed'} = sub { exit(0) };
  *{$caller.'::zmGetAlarmLocation'} = sub { return (10, 20); };
  *{$caller.'::executeShellCommand'} = sub { print "CMD: $_[0]\n"; 1 };
}

package MockDBH;
sub prepare_cached { return bless {}, 'MockSTH'; }

package MockSTH;
sub execute { 1 }
sub fetchrow_hashref {
  my %row = (
    Id => 1, Controllable => 1, TrackMotion => 1, TrackDelay => 0,
    ReturnLocation => 0, CanMoveMap => 1,
    HasHomePreset => 1, NumPresets => 3,
    Width => 640, Height => 480, Orientation => 'ROTATE_0',
  );
  foreach my $pair (split(/;/, $ENV{TEST_ROW} // '')) {
    my ($k, $v) = split(/=/, $pair, 2);
    $row{$k} = $v;
  }
  return \%row;
}
1;
EOM

write_file("$dir/lib/DBI.pm", "package DBI;\n1;\n");

my $source = do {
  open(my $fh, '<', "$FindBin::Bin/../../scripts/zmtrack.pl.in") or die "Can't open zmtrack.pl.in: $!";
  local $/;
  <$fh>;
};
$source =~ s/\@PERL_EXECUTABLE\@/$^X/g;
$source =~ s/\@EXTRA_PERL_LIB\@//g;
$source =~ s/\@ZM_SCRIPT_PATH\@/\/usr\/bin:\/bin/g;
write_file("$dir/zmtrack.pl", $source);

# Returns the zmcontrol options zmtrack sent at startup, or '' if it sent nothing.
my $last_output = '';
sub run {
  my ($row) = @_;
  local $ENV{TEST_ROW} = $row // '';
  my $out = qx($^X -T -I$dir/lib $dir/zmtrack.pl --monitor=1 2>&1);
  $last_output = $out;
  return 'exit '.($? >> 8).": $out" if $?;
  my ($cmd) = $out =~ m{^CMD: /bin/zmcontrol\.pl -i 1 (.*)$}m;
  return $cmd // '';
}

check('home is used when the control has a home preset',
  run('ReturnLocation=0;HasHomePreset=1'), '--command=presetHome');

check('home is still sent when the control does not list a home preset',
  run('ReturnLocation=0;HasHomePreset=0'), '--command=presetHome');
check('and a hint names the setting, once', scalar(() = $last_output =~ /WARN: ReturnLocation 0 is not listed/g), 1);

check('a preset within NumPresets is used',
  run('ReturnLocation=2;NumPresets=3'), '--command=presetGoto --preset=2');
check('and gives no hint', $last_output =~ /WARN/ ? 'warned' : 'quiet', 'quiet');

check('the last preset within NumPresets is used',
  run('ReturnLocation=3;NumPresets=3'), '--command=presetGoto --preset=3');

check('a preset above NumPresets is still sent',
  run('ReturnLocation=3;NumPresets=2'), '--command=presetGoto --preset=3');
check('with a hint', $last_output =~ /WARN: ReturnLocation 3 is not listed/ ? 'warned' : 'quiet', 'warned');

check('a preset is still sent when the control lists none',
  run('ReturnLocation=1;NumPresets=0'), '--command=presetGoto --preset=1');

check('no command when the return location is none',
  run('ReturnLocation=-1'), '');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
