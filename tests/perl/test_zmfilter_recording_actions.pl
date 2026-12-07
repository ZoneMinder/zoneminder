#!/usr/bin/perl
#
# An event still recording its video has DefaultVideo incomplete.<container>.
# AutoVideo must not run zmvideo on that partial file, and %EV% must not attach it
# or mark the event emailed. Both wait for the next run once the event has ended.
# Set ZMFILTER_IN to another zmfilter.pl.in to test it.
#
# Run as: perl tests/perl/test_zmfilter_recording_actions.pl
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

sub filter {
  return { Id => 7, Name => 'test', EmailTo => 'a@example.com',
    EmailSubject => 'S', EmailBody => 'video %EV%', @_ };
}

# AutoVideo waits while the event has no EndDateTime and its video is incomplete.*.
@video_calls = ();
my $event = event(1);
checkFilterEvent({ Name => 'test', AutoVideo => 1 }, $event);
check('recording event with incomplete video is not videoed', join(',', @video_calls), '');
check('recording event with incomplete video stays Videoed=0', $event->{Videoed}, 0);

@video_calls = ();
$event = event(2, EndDateTime => $ended);
checkFilterEvent({ Name => 'test', AutoVideo => 1 }, $event);
check('ended event with incomplete video is videoed', join(',', @video_calls), '2');
check('ended event with incomplete video sets Videoed', $event->{Videoed}, 1);

@video_calls = ();
$event = event(3, DefaultVideo => '3-video.h264.mp4');
checkFilterEvent({ Name => 'test', AutoVideo => 1 }, $event);
check('recording event with a final video name is videoed', join(',', @video_calls), '3');

@video_calls = ();
$event = event(4, DefaultVideo => 'incomplete-clip.mp4');
checkFilterEvent({ Name => 'test', AutoVideo => 1 }, $event);
check('recording event whose video merely starts with incomplete is videoed', join(',', @video_calls), '4');

# An individual email with %EV% waits the same way, leaving Emailed at 0.
@emails = ();
$event = event(5);
my $sent = sendEmail(filter(), $event);
check('recording event with incomplete video is not emailed', $sent, 0);
check('recording event with incomplete video sends no email', scalar @emails, 0);
check('recording event with incomplete video stays Emailed=0', $event->{Emailed}, 0);

@emails = ();
$event = event(6, EndDateTime => $ended);
$sent = sendEmail(filter(), $event);
check('ended event with incomplete video is emailed', $sent, 1);
check('ended event with incomplete video attaches it',
  @emails ? $emails[0]{attachments}[0]{path} : '', '/nonexistent/events/6/incomplete.h264.mp4');
check('ended event with incomplete video sets Emailed', $event->{Emailed}, 1);

@emails = ();
$event = event(7, DefaultVideo => '7-video.h264.mp4');
$sent = sendEmail(filter(), $event);
check('recording event with a final video name is emailed', $sent, 1);
check('recording event with a final video name attaches it',
  @emails ? $emails[0]{attachments}[0]{path} : '', '/nonexistent/events/7/7-video.h264.mp4');
check('recording event with a final video name sets Emailed', $event->{Emailed}, 1);

# A summary that attaches %EV% leaves a recording event for a later run.
%rows = ();
event(11, Name => 'recording');
event(12, Name => 'finished', EndDateTime => $ended);
@emails = ();
my $summary = { Id => 7, Name => 'test', EmailTo => 'a@example.com', EmailSubject => 'S',
  EmailBody => "head\n%SUMMARY%event %EN% %EV%\n%SUMMARY%tail" };
my $res = sendSummaryEmail($summary, $rows{11}, $rows{12});
check('summary with %EV% is sent for the finished event', $res, 1);
check('summary with %EV% sends one email', scalar @emails, 1);
check('summary with %EV% leaves the recording event out',
  @emails && $emails[0]{body} =~ /finished/ && $emails[0]{body} !~ /recording/ ? 1 : 0, 1);
check('summary with %EV% leaves Emailed=0 on the recording event', $rows{11}{Emailed}, 0);
check('summary with %EV% sets Emailed=1 on the finished event', $rows{12}{Emailed}, 1);

# Without %EV% a summary still reports an event that is recording.
%rows = ();
event(13, Name => 'recording');
event(14, Name => 'finished', EndDateTime => $ended);
@emails = ();
my $plain = { Id => 7, Name => 'test', EmailTo => 'a@example.com', EmailSubject => 'S',
  EmailBody => "head\n%SUMMARY%event %EN%\n%SUMMARY%tail" };
$res = sendSummaryEmail($plain, $rows{13}, $rows{14});
check('summary without %EV% is sent for a recording event', $res, 1);
check('summary without %EV% includes the recording event',
  @emails && $emails[0]{body} =~ /recording/ ? 1 : 0, 1);
check('summary without %EV% sets Emailed=1 on the recording event', $rows{13}{Emailed}, 1);

# AutoDelete keeps a recording event whose video was not made on this run.
@video_calls = ();
@deleted = ();
checkFilterEvent({ Name => 'test', AutoVideo => 1, AutoDelete => 1 }, event(20));
check('AutoDelete keeps a recording event that was not videoed', join(',', @deleted), '');
checkFilterEvent({ Name => 'test', AutoVideo => 1, AutoDelete => 1 }, event(21, EndDateTime => $ended));
check('AutoDelete still deletes a finished, videoed event', join(',', @deleted), '21');

# AutoDelete keeps an event the summary left out, and deletes the ones it reported.
%rows = ();
@deleted = ();
event(22, Name => 'recording');
event(23, Name => 'finished', EndDateTime => $ended);
sendSummaryEmail($summary, $rows{22}, $rows{23});
checkFilterEvent({ Name => 'test', AutoDelete => 1 }, ZoneMinder::Event->new($_, $rows{$_})) foreach (22, 23);
check('AutoDelete keeps the event left out of the summary', join(',', @deleted), '23');

# With nothing else to report, the recording event is still kept.
%rows = ();
@deleted = ();
event(24, Name => 'recording');
sendSummaryEmail($summary, $rows{24});
checkFilterEvent({ Name => 'test', AutoDelete => 1 }, ZoneMinder::Event->new(24, $rows{24}));
check('AutoDelete keeps a lone recording event awaiting a summary', join(',', @deleted), '');

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
