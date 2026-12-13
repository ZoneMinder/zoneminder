#!/usr/bin/perl
# Copying a monitor to a camera preset dropped its ModelId: toPreset selected
# every MonitorPresets field except ModelId and insertQuery hardcoded NULL for
# the second column. The API counts a preset against its model, so the copy was
# not associated with the camera model it came from.
# tests/perl/test_zmcamtool_preset_modelid.pl
use strict;
use warnings;
use FindBin;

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

sub slurp {
  open(my $fh, '<', $_[0]) or die "Can't open $_[0]: $!";
  local $/;
  return scalar <$fh>;
}

our ($noregex, $overwrite);
our $sql;
our @bind;

{
  package FakeSth;
  sub execute { @main::bind = @_; 1 }
  sub finish { 1 }
}
{
  package FakeDbh;
  sub prepare_cached { $main::sql = $_[1]; return bless {}, 'FakeSth'; }
}

sub zmDbConnect { return bless {}, 'FakeDbh'; }
# The monitor's row as toPreset selects it: Name first, ModelId last.
sub selectQuery {
  return ('Preset A', 'Ffmpeg', '/dev/video0', 0, 0, 'http', 'simple',
    'host', 80, '/path', '', 640, 480, 3, undef, 0, undef, undef, undef,
    100, 100, 7);
}
sub checkExists { return 0 }
sub deleteQuery { return 1 }

my $tool = slurp("$FindBin::Bin/../../scripts/zmcamtool.pl.in");

my ($insert) = $tool =~ /^(sub insertQuery \{.*?^\})/ms;
my ($preset) = $tool =~ /^(sub toPreset \{.*?^\})/ms;
die "insertQuery not found\n" unless $insert;
die "toPreset not found\n" unless $preset;
eval $insert;
die $@ if $@;
eval $preset;
die $@ if $@;

$noregex = 1;
$overwrite = 0;
@ARGV = (3);
toPreset();

check('the preset insert binds ModelId in the second column',
  ($sql =~ /^INSERT INTO MonitorPresets VALUES \(NULL, \?/) ? 'yes' : 'no',
  'yes');
check('the bound ModelId is the monitor\'s model',
  defined $bind[1] ? $bind[1] : 'undef', '7');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
