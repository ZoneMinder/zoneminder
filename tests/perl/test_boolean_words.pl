#!/usr/bin/perl
#
# A boolean option can be stored as a word. Older Config rows and
# utils/zmeditconfigdata.sh defaults may hold no/false/off, and Perl treats any
# non-empty string as true, so those rows counted as on. Config.pm's
# loadConfigFromDB and zmconfgen's cppDefaultValue must read the usual false
# words as false, like ConfigFileValue() in src/zm_config.cpp.
#
# The two subs are taken from the .pm.in and .pl.in sources and run against
# stubs, so this needs no build, database or configured ZoneMinder.
#
# Run as: perl tests/perl/test_boolean_words.pl
use strict;
use warnings;
use FindBin;

my $root = "$FindBin::Bin/../..";

# Load ConfigData so the shared booleanValue() is available to both subs.
my $data_src = "$root/scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in";
open(my $fh, '<', $data_src) or die "Can't read $data_src: $!";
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
  local $SIG{__WARN__} = sub { warn @_ if $_[0] !~ /Too late to run INIT block/ };
  no warnings;
  eval "$code; 1" or die "Can't load ConfigData: $@";
}

my ($passes, $failures) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if (defined($got) and defined($want) and $got eq $want) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print "  got:  ".(defined($got) ? "'$got'" : 'undef')."\n";
    print "  want: ".(defined($want) ? "'$want'" : 'undef')."\n";
  }
}

sub read_sub {
  my ($file, $pattern) = @_;
  open(my $in, '<', $file) or die "Can't read $file: $!";
  my $src = do { local $/; <$in> };
  close($in);
  my ($sub) = $src =~ $pattern;
  die "sub not found in $file\n" if !$sub;
  return $sub;
}

# Config.pm loadConfigFromDB, against a fake Config table.
my $config_src = "$root/scripts/ZoneMinder/lib/ZoneMinder/Config.pm.in";
my $load = read_sub($config_src,
  qr/^(sub loadConfigFromDB \{.*?^\} # end sub loadConfigFromDB)/ms);

our @rows;
{
  package FakeSth;
  sub execute { 1 }
  sub fetchrow_hashref { return shift @main::rows }
  sub finish { 1 }
  sub errstr { '' }
}
{
  package FakeDbh;
  sub prepare_cached { return bless({}, 'FakeSth') }
  sub errstr { '' }
}
{
  package ZoneMinder::Database;
  sub zmDbConnect { return bless({}, 'FakeDbh') }
}
{
  package ZoneMinder::Config;
  use Carp;
  sub loadConfigData { }
}
{
  no warnings 'redefine';
  eval "package ZoneMinder::Config;\nuse Carp;\n$load\n1;"
    or die "Couldn't compile loadConfigFromDB: $@";
}

my @cases = (
  ['no', '0'], ['false', '0'], ['off', '0'],
  ['NO', '0'], ['False', '0'], [' off ', '0'],
  ['0', '0'], ['', '0'],
  ['yes', '1'], ['true', '1'], ['on', '1'],
  ['1', '1'], ['2', '1'],
);

my @options;
foreach my $case (@cases) {
  my $name = 'ZM_TEST_'.scalar(@options);
  push @options, $name;
  $ZoneMinder::ConfigData::options_hash{$name} = {
    name => $name, value => '',
    type => do { no warnings 'once'; $ZoneMinder::ConfigData::types{boolean} },
  };
  push @rows, { Name => $name, Value => $case->[0] };
}
{
  local *STDOUT;
  open(STDOUT, '>', \my $ignored) or die "Can't capture output: $!";
  ZoneMinder::Config::loadConfigFromDB();
}
foreach my $i (0..$#cases) {
  my ($word, $want) = @{$cases[$i]};
  check("loadConfigFromDB reads '$word' as $want",
      $ZoneMinder::ConfigData::options_hash{$options[$i]}{value}, $want);
}

# zmconfgen cppDefaultValue, which writes the compiled-in default.
my $gen_src = "$root/zmconfgen.pl.in";
my $cpp = read_sub($gen_src, qr/^(sub cppDefaultValue \{.*?^\})/ms);
{
  package ZMConf;
  sub cppEscapeString { return shift }
}
{
  no warnings 'redefine';
  eval "package ZMConf;\n$cpp\n1;" or die "Couldn't compile cppDefaultValue: $@";
}
foreach my $case (@cases) {
  my ($word, $want) = @$case;
  my $got = ZMConf::cppDefaultValue({ default => $word, type => { db_type => 'boolean' } });
  check("cppDefaultValue writes '$word' as ".($want ? 'true' : 'false'),
      $got, $want ? 'true' : 'false');
}

# dbValue is what saveConfigToDB and zmconfgen write through, so a false word
# must not be turned back into 1 when the config is saved.
foreach my $case (@cases) {
  my ($word, $want) = @$case;
  check("dbValue stores '$word' as $want",
      ZoneMinder::ConfigData::dbValue('boolean', $word), $want);
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
