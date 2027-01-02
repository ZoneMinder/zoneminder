#!/usr/bin/perl
#
# With AutoEmail (EmailFormat=Summary) and AutoDelete on a filter, checkFilter
# sends the summary before the per-event loop deletes the events. When that
# summary cannot be sent (mail server down, no From address), the events must
# be kept for a later run, as they are when an individual email fails. They
# used to be deleted without the summary ever going out.
#
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
use strict;
use warnings;
use FindBin;

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '') eq (defined $want ? $want : '')) {
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name (got ".(defined $got ? $got : 'undef').", want ".(defined $want ? $want : 'undef').")\n";
  }
}

our %Config;
our (@deleted, @errors);
our $send_ok = 1;
sub Debug {} sub Info {} sub Warning {} sub logDebugging { 0 }
sub Error { push @errors, $_[0]; }
sub zmDbExecute { return 1; }
sub substituteTags { return $_[0]; }
sub sendTheEmail { return $send_ok; }

package ZoneMinder::Event;
sub new {
  my ($class, $id, $row) = @_;
  return bless { %{$row || {}}, Id => $id }, 'FakeEvent';
}
package FakeEvent;
sub delete { push @main::deleted, $_[0]{Id}; }

package main;

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
foreach my $name (qw(sendSummaryEmail checkFilterEvent)) {
  my ($sub) = $src =~ /^(sub $name \{.*?^\}[^\n]*\n)/ms or die "sub $name not found in $file\n";
  eval "$sub; 1" or die "Can't compile $name: $@";
}

%Config = (
  ZM_URL => 'http://zm/index.php',
  ZM_FROM_EMAIL => undef,
  ZM_EMAIL_HOST => 'localhost',
  ZM_OPT_FFMPEG => 0,
  ZM_OPT_EMAIL => 1,
  ZM_OPT_MESSAGE => 0,
  ZM_OPT_UPLOAD => 0,
);
my $filter = {
  Id => 7, Name => 'test', EmailTo => 'a@example.com',
  EmailSubject => 'Summary', EmailBody => "head %SUMMARY%event%SUMMARY%tail",
  AutoDelete => 1,
};

# The summary fails because no From address is set.
my $row = { Id => 1, MonitorId => 1, Emailed => 0, Videoed => 0, Archived => 0,
  Uploaded => 0, Messaged => 0, Executed => 0 };
my $sent = sendSummaryEmail($filter, $row);
check('failed summary reports failure', $sent, 0);
check('failure is reported', scalar(@errors) ? 1 : 0, 1);

# checkFilter builds the Event from the row after the pre-loop summary send.
my $event = ZoneMinder::Event->new($row->{Id}, $row);
checkFilterEvent($filter, $event);
check('AutoDelete keeps the event when its summary email failed', join(',', @deleted), '');

# A different event with no failed summary is still deleted.
my $ok_row = { Id => 2, MonitorId => 1, Emailed => 1, Videoed => 0, Archived => 0,
  Uploaded => 0, Messaged => 0, Executed => 0 };
checkFilterEvent($filter, ZoneMinder::Event->new($ok_row->{Id}, $ok_row));
check('AutoDelete still deletes an event that needed no summary', join(',', @deleted), '2');

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
