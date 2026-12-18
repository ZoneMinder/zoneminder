#!/usr/bin/perl
#
# ZoneMinder::General builds Events.Name from the monitor's EventPrefix in
# createEvent and updateEvent. zmc expands the strftime and monitor codes in
# that prefix, so these paths must too instead of writing "Cam-%Y%m%d-41" into
# the row.
#
use strict;
use warnings;
use FindBin;
use POSIX qw(strftime);

my $root = $ENV{ZM_TEST_ROOT} || "$FindBin::Bin/../..";
my $file = "$root/scripts/ZoneMinder/lib/ZoneMinder/General.pm";

open(my $fh, '<', $file) or die "Can't read $file: $!";
my $source = do { local $/; <$fh> };
close($fh);

my $substitute = '';
if ($source =~ /^(sub substituteFormat \{.*?^\})/ms) {
  $substitute = $1;
}
my ($create) = $source =~ /^(sub createEvent \{.*?^\})/ms;
my ($update) = $source =~ /^(sub updateEvent \{.*?^\})/ms;
die "Could not find createEvent in $file\n" unless $create;
die "Could not find updateEvent in $file\n" unless $update;

my $stubs = <<'EOM';

sub Debug {}
sub Info {}
sub Error {}
sub Fatal { die "FATAL: $_[0]\n" }
sub _checkForImageInfo { return 0 }
sub createEventPath { return '/tmp/events' }
sub setFileOwner {}
sub zmDbConnect { return bless({}, 'FakeDBH') }

package FakeDBH;
sub new { return bless({}, $_[0]) }
sub prepare_cached { return FakeSTH->new($_[1]) }
sub last_insert_id { return 41 }
sub errstr { return '' }

package FakeSTH;
sub new { return bless({sql => $_[1]}, $_[0]) }
sub execute {
  my ($sth, @args) = @_;
  if ($sth->{sql} =~ /^update Events set (.*) where Id = \?/i) {
    my @parts = split(/,\s*/, $1);
    for my $i (0..$#parts) {
      $TestGeneral::saved_name = $args[$i] if $parts[$i] =~ /^Name\s*=/;
    }
  }
  return 1;
}
sub finish {}
sub fetchrow_hashref { return undef }
sub errstr { return '' }

package main;
1;
EOM

my $code = "package TestGeneral;\n"
  . "our %Config;\nour \$_hasImageInfo = 0;\nour \$saved_name;\n"
  . $substitute . "\n" . $create . "\n" . $update . "\n" . $stubs;
my $error;
{
  local $@;
  eval $code;
  $error = $@;
}
die "Failed to compile the extracted subs: $error" if $error;

my $start = 1791659945;
my $stamp = strftime('%Y%m%d', localtime($start));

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

{
  $TestGeneral::saved_name = undef;
  my $event = {
    monitor => {Id => 1, Name => 'Front', EventPrefix => 'Cam-%Y%m%d-'},
    frames => [{TimeStamp => $start, Score => 1, Type => 'Alarm', Width => 640, Height => 480}],
    Width => 640, Height => 480, Name => 'New Event', Notes => '',
  };
  TestGeneral::createEvent($event);
  check('createEvent expands strftime codes in EventPrefix',
    $TestGeneral::saved_name, "Cam-$stamp-41");
}

{
  $TestGeneral::saved_name = undef;
  my $event = {
    EventId => 41, Id => 41, MonitorId => 1, Name => 'New Event',
    StartDateTime => $start, Frames => 1,
    monitor => {Id => 1, Name => 'Front', EventPrefix => '%N-%Y-'},
  };
  TestGeneral::updateEvent($event);
  check('updateEvent expands the monitor name and date',
    $TestGeneral::saved_name, "Front-".strftime('%Y', localtime($start))."-41");
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
