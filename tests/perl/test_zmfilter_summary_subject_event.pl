#!/usr/bin/perl
#
# A summary email's subject is filled from one event for tags such as %EI%.
# It was taken from the first matching event before the %EV% wait dropped
# events still recording, so the subject could name an event the email did not
# contain. It must come from an event the summary sends.
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
# Run as: perl tests/perl/test_zmfilter_summary_subject_event.pl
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
  my ($filter, $Event) = @_;
  push @video_calls, $$Event{Id};
  $$Event{Videoed} = 1;
  return 1;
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

# Event 11 is still recording, event 12 has ended; the summary attaches %EV%.
@emails = ();
my @rows = ({ %{ event(11) } }, { %{ event(12, EndDateTime => $ended) } });
sendSummaryEmail({ Id => 7, Name => 'test', EmailTo => 'a@example.com',
  EmailSubject => 'Alarm %EI%', EmailBody => "head %SUMMARY%event %EI% %EV%%SUMMARY% tail" }, @rows);
check('one summary is sent', scalar(@emails), 1);
check('the body covers only the ended event', ($emails[0]{body} // '') =~ /event 12/ && ($emails[0]{body} // '') !~ /event 11/ ? 1 : 0, 1);
check('the subject names an event the summary sends', $emails[0]{subject} // '', 'Alarm 12');

# Without a wait both events are sent and the subject uses the first.
@emails = ();
@rows = ({ %{ event(13, EndDateTime => $ended) } }, { %{ event(14, EndDateTime => $ended) } });
sendSummaryEmail({ Id => 7, Name => 'test', EmailTo => 'a@example.com',
  EmailSubject => 'Alarm %EI%', EmailBody => "head %SUMMARY%event %EI% %EV%%SUMMARY% tail" }, @rows);
check('with no event waiting the subject names the first event', $emails[0]{subject} // '', 'Alarm 13');

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
