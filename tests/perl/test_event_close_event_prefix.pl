#!/usr/bin/perl
#
# An event left open by a capture daemon and closed by zmaudit or zmeventtool
# gets its name from the monitor's EventPrefix. zmc expands the strftime and
# monitor codes in that prefix when it closes an event itself, so the recovery
# path has to expand them too: a prefix of "Cam-%Y%m%d-" must not leave the
# codes in Events.Name.
#
use strict;
use warnings;
use FindBin;

my $root = $ENV{ZM_TEST_ROOT} || "$FindBin::Bin/../..";
my $event_file = "$root/scripts/ZoneMinder/lib/ZoneMinder/Event.pm";
my $general_file = "$root/scripts/ZoneMinder/lib/ZoneMinder/General.pm";

sub read_file {
  my ($path) = @_;
  open(my $fh, '<', $path) or die "Can't read $path: $!";
  my $text = do { local $/; <$fh> };
  close($fh);
  return $text;
}

my $event_source = read_file($event_file);
my $general_source = read_file($general_file);

my ($close) = $event_source =~ /^(sub Close \{.*?^\} # end sub Close)/ms;
die "Could not find sub Close in $event_file\n" unless $close;
my ($substitute) = $general_source =~ /^(sub substituteFormat \{.*?^\})/ms;
$substitute //= '';

my $code = <<"EOM";
package ZoneMinder::General;
$substitute

package TestEvent;
use Date::Format qw(time2str);
use List::Util ();
$close

sub Debug {}
sub Error {}
sub Notes { return \$_[0]{Notes} }
sub fix_DefaultVideo {}
sub Time { return \$_[0]{StartEpoch} }
sub Monitor { return \$_[0]{Monitor} }
sub save {
  my (\$self, \$changes) = \@_;
  \$TestEvent::saved = \$changes;
  return '';
}

package ZoneMinder::Database;
sub zmDbFetchOne {
  return {EndDateTime => undef, EndTimeStamp => undef, Frames => undef,
          AlarmFrames => 0, TotScore => undef, MaxScore => undef};
}

package TestMonitor;
sub EventPrefix { return \$_[0]{EventPrefix} }

package main;
1;
EOM

my $error;
{
  local $@;
  eval $code;
  $error = $@;
}
die "Failed to compile the extracted subs: $error" if $error;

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

use POSIX qw(strftime);
my $start = 1791659945;
my $stamp = strftime('%Y%m%d', localtime($start));

sub event {
  my (%fields) = @_;
  return bless {
    Id => 41, Name => 'New Event', StartEpoch => $start,
    Length => 4, Frames => 1, AlarmFrames => 0, TotScore => 0, MaxScore => 0,
    Notes => '', Monitor => bless({Name => 'Front', EventPrefix => 'Event-'}, 'TestMonitor'),
    %fields,
  }, 'TestEvent';
}

{
  $TestEvent::saved = undef;
  my $event = event(Monitor => bless({Name => 'Front', EventPrefix => 'Cam-%Y%m%d-'}, 'TestMonitor'));
  $event->Close();
  check('strftime codes in EventPrefix are expanded',
    $TestEvent::saved->{Name}, "Cam-$stamp-41(r)");
}

{
  $TestEvent::saved = undef;
  my $event = event(Monitor => bless({Name => 'Front', EventPrefix => '%N-'}, 'TestMonitor'));
  $event->Close();
  check('a %N in EventPrefix is the monitor name', $TestEvent::saved->{Name}, 'Front-41(r)');
}

{
  $TestEvent::saved = undef;
  my $event = event(Monitor => bless({Name => 'Front', EventPrefix => 'Event-'}, 'TestMonitor'));
  $event->Close();
  check('a plain EventPrefix is unchanged', $TestEvent::saved->{Name}, 'Event-41(r)');
}

{
  $TestEvent::saved = undef;
  my $name = 'N' x 60;
  my $event = event(Monitor => bless({Name => $name, EventPrefix => '%N-'}, 'TestMonitor'));
  $event->Close();
  check('a long expanded prefix leaves room for the Id and tag in 64 characters',
    $TestEvent::saved->{Name}, ('N' x 59).'41(r)');
}

{
  $TestEvent::saved = undef;
  my $event = event(Monitor => bless({Name => 'Front', EventPrefix => 'Cam-%F-%u-'}, 'TestMonitor'));
  $event->Close();
  require POSIX;
  check('conversions are expanded as strftime does, like zmc',
    $TestEvent::saved->{Name}, POSIX::strftime('Cam-%F-%u-', localtime($start)).'41(r)');
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
