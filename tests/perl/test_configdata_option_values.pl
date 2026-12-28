#!/usr/bin/perl
use strict;
use warnings;
use FindBin;

my $src = "$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in";
open(my $fh, '<', $src) or die "Can't open $src: $!";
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
my @options = do { no warnings 'once'; @ZoneMinder::ConfigData::options };
die 'no options loaded' unless @options > 100;

my %options = map { ($_->{name}, $_) } @options;
my $passes = 0;
my $failures = 0;

sub ok {
  my ($name, $cond, $detail) = @_;
  if ($cond) {
    $passes++;
  } else {
    $failures++;
    print "FAIL - $name\n";
    print "  $detail\n" if defined $detail;
  }
}

sub accepts {
  my ($option, $value) = @_;
  return $value =~ $option->{type}{pattern} ? 1 : 0;
}

sub format_value {
  my ($option, $value) = @_;
  return undef unless $value =~ $option->{type}{pattern};
  my $result;
  {
    local $SIG{__WARN__} = sub { };
    $result = eval $option->{type}{format};
    return undef if $@;
  }
  return $result;
}

my $filter_source = $options{ZM_WEB_FILTER_SOURCE};
die 'ZM_WEB_FILTER_SOURCE is missing' unless $filter_source;

foreach my $value (qw(None Hostname NoCredentials)) {
  ok("ZM_WEB_FILTER_SOURCE accepts $value", accepts($filter_source, $value));
  my $formatted = format_value($filter_source, $value);
  ok("ZM_WEB_FILTER_SOURCE keeps $value",
      defined($formatted) && $formatted eq $value,
      'formatted as '.(defined($formatted) ? "'$formatted'" : 'undef'));
}

foreach my $case (['none', 'None'], ['HOSTNAME', 'Hostname'], ['nocredentials', 'NoCredentials']) {
  my ($value, $canonical) = @$case;
  my $formatted = format_value($filter_source, $value);
  ok("ZM_WEB_FILTER_SOURCE normalises $value to $canonical",
      defined($formatted) && $formatted eq $canonical,
      'formatted as '.(defined($formatted) ? "'$formatted'" : 'undef'));
}

foreach my $value (qw(Nobody Hostile Nonsense Non Host N H)) {
  ok("ZM_WEB_FILTER_SOURCE rejects $value", !accepts($filter_source, $value));
}


print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
