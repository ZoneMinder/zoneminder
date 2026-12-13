#!/usr/bin/perl
#
# The RPM spec changes option defaults with utils/zmeditconfigdata.sh before the
# build. A boolean option is stored as 1 or 0 and any other text counts as true
# (ZoneMinder::ConfigData::dbValue, zmconfgen.pl.in), so writing "no" there
# leaves the option switched on. This applies the spec's edits to a copy of
# ConfigData.pm.in and checks that each boolean ends up with the value the spec
# asked for.
#
# The script needs GNU sed (sed -i without a suffix); the test is skipped where
# sed is not GNU.
#
# Run as: perl tests/perl/test_spec_configdata_booleans.pl
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Copy qw(copy);

my $root = $ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..";
my $spec = "$root/distros/redhat/zoneminder.spec";
my $script = "$root/utils/zmeditconfigdata.sh";
my $src = "$root/scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in";

if (system('sed --version >/dev/null 2>&1') != 0) {
  print "ok - skipped, sed is not GNU sed\n";
  exit 0;
}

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

open(my $fh, '<', $spec) or die "Can't read $spec: $!";
my @edits;
while (my $line = <$fh>) {
  push @edits, [$1, $2] if $line =~ m{^\s*\./utils/zmeditconfigdata\.sh\s+(\w+)\s+(\S+)\s*$};
}
close($fh);
check('the spec edits some defaults', scalar(@edits) > 0 ? 'yes' : 'no', 'yes');

my $dir = tempdir(CLEANUP => 1);
copy($src, "$dir/ConfigData.pm.in") or die "Can't copy $src: $!";
foreach my $edit (@edits) {
  my $status = system('bash', $script, $edit->[0], $edit->[1], $dir);
  check("zmeditconfigdata.sh $edit->[0] $edit->[1] runs", $status, 0);
}

open($fh, '<', "$dir/ConfigData.pm.in") or die "Can't read $dir/ConfigData.pm.in: $!";
my $code = do { local $/; <$fh> };
close($fh);
$code =~ s/\@OPT_FFMPEG\@/1/g;
$code =~ s/\@[A-Z_]+\@/x/g;

BEGIN { $INC{'ZoneMinder/Base.pm'} = 1; }
{
  package ZoneMinder::Base;
  our $VERSION = '0';
}
{
  # ConfigData has an INIT block, which cannot run from a string eval.
  local $SIG{__WARN__} = sub { warn @_ if $_[0] !~ /Too late to run INIT block/ };
  no warnings;
  eval "$code; 1" or die "Can't load ConfigData: $@";
}
my %options = do { no warnings 'once'; %ZoneMinder::ConfigData::options_hash };

my %word = (yes => '1', true => '1', on => '1', no => '0', false => '0', off => '0');
foreach my $edit (@edits) {
  my ($name, $value) = @$edit;
  my $option = $options{$name};
  if (!$option) {
    check("$name is a ConfigData option", 'missing', 'found');
    next;
  }
  next if $option->{type}{db_type} ne 'boolean';
  my $want = exists $word{lc $value} ? $word{lc $value} : $value;
  my $stored = ZoneMinder::ConfigData::dbValue('boolean', $option->{default});
  check("$name set to $value is stored as $want", $stored, $want);
  check("$name default is written as 1 or 0", ($option->{default} =~ /^[01]$/ ? 'yes' : "no ($option->{default})"), 'yes');
}

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
