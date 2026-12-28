#!/usr/bin/perl
#
# %EVM% attaches a phone video made from the event's recording. While the event
# is still recording (no EndDateTime, DefaultVideo incomplete.<container>) the
# video stops at the moment of the run, and the email marked the event emailed
# so it was never sent again. %EVM% must wait for the event to end as %EV% does,
# for an individual email and for a summary.
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
# Run as: perl tests/perl/test_zmfilter_evm_recording.pl
#
use strict;
use warnings;
use FindBin;
use File::Basename;

# substituteTags loads this only for image tags, but the %EV% block also needs
# the module to be loadable.
$INC{'URI/Encode.pm'} = 1;

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '') eq $want) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name (got ".(defined $got ? $got : 'undef').", want $want)\n"; }
}

package ZoneMinder::Event;
sub new {
  my ($class, $id, $row) = @_;
  return bless { %{$row||{}}, Id => $id }, 'FakeEvent';
}
package FakeEvent;
sub Monitor { return bless { Name => 'Cam', DefaultRate => 100, DefaultScale => 100 }, 'FakeMonitor'; }
sub Path { return $_[0]{Path}; }
sub DefaultVideo { return $_[0]{DefaultVideo}; }
sub delete { push @main::deleted, $_[0]{Id}; }
package FakeMonitor;
sub Name { return $_[0]{Name}; }
package main;

our %Config = (
  ZM_URL => 'http://zm/index.php',
  ZM_FROM_EMAIL => 'zm@example.com',
  ZM_OPT_FFMPEG => 1,
  ZM_FFMPEG_FORMATS => 'mp4*',
);
our %rows;
our @video_calls;
our @emails;
our @deleted;

sub Debug {} sub Info {} sub Warning {} sub Error {} sub logDebugging { 0 }
sub generateVideo {
  my ($filter, $Event, $phone) = @_;
  push @video_calls, $$Event{Id};
  $$Event{Videoed} = 1;
  # As the real one: (format, path) in list context, true in scalar context.
  return wantarray ? ('mp4', "$$Event{Path}/Event-$$Event{Id}-phone.mp4") : 1;
}
sub sendTheEmail {
  my ($filter, $subject, $body, @attachments) = @_;
  push @emails, { subject => $subject, body => $body, attachments => \@attachments };
  return 1;
}
sub zmDbExecute {
  my ($sql, @values) = @_;
  if ($sql =~ /^UPDATE `Events` SET `(\w+)`=1 WHERE `Id`=\?$/) {
    my $id = shift @values;
    $rows{$id}{$1} = 1 if $rows{$id};
  }
  return 1;
}

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
foreach my $name (qw(videoMimeType is_in_attachments substituteTags sendEmail sendSummaryEmail checkFilterEvent)) {
  my ($sub) = $src =~ /^(sub $name \{.*?^\}[^\n]*\n)/ms or die "sub $name not found in $file\n";
  eval "$sub; 1" or die "Can't compile $name: $@";
}

my $ended = '2026-12-01 10:00:00';

sub event {
  my ($id, %extra) = @_;
  my $row = { Id => $id, MonitorId => 1, Path => "/nonexistent/events/$id",
    DefaultVideo => 'incomplete.h264.mp4', EndDateTime => undef,
    Videoed => 0, Emailed => 0, Archived => 0, Name => "event $id", %extra };
  $rows{$id} = { %$row };
  return bless { %$row }, 'FakeEvent';
}

sub filter {
  return { Id => 7, Name => 'test', EmailTo => 'a@example.com',
    EmailSubject => 'S', EmailBody => 'phone %EVM%', @_ };
}

# Individual email with %EVM% for a recording event.
@video_calls = (); @emails = ();
my $event = event(1);
sendEmail(filter(), $event);
check('recording event gets no phone video', join(',', @video_calls), '');
check('recording event is not emailed', scalar(@emails), 0);
check('recording event stays Emailed=0', $rows{1}{Emailed} // 0, 0);

# The same event once it has ended.
@video_calls = (); @emails = ();
$event = event(2, EndDateTime => $ended);
sendEmail(filter(), $event);
check('ended event gets a phone video', join(',', @video_calls), '2');
check('ended event is emailed', scalar(@emails), 1);
check('ended event email has the phone video attached',
  join(',', map { "$$_{type} $$_{path}" } @{ $emails[0]{attachments} || [] }),
  'video/mp4 /nonexistent/events/2/Event-2-phone.mp4');

# Summary with %EVM%: the recording event waits, the ended one is sent.
@video_calls = (); @emails = ();
my @summary_rows = ({ %{ event(3) } }, { %{ event(4, EndDateTime => $ended) } });
sendSummaryEmail(filter(EmailBody => "head %SUMMARY%phone %EVM%%SUMMARY% tail"), @summary_rows);
check('summary makes a phone video only for the ended event', join(',', @video_calls), '4');
check('summary is sent once', scalar(@emails), 1);
check('recording event in the summary stays Emailed=0', $rows{3}{Emailed} // 0, 0);
check('recording event in the summary waits for a later summary', $summary_rows[0]{AwaitingSummary} // 0, 1);
check('ended event in the summary is marked emailed', $rows{4}{Emailed} // 0, 1);

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
