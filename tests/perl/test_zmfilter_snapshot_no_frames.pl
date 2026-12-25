#!/usr/bin/perl
#
# zmfilter.pl.in: substituteTags only reads the alarm frames of an event when
# the template has a tag that is built from them. Snapshot and object
# detection tags use fixed files, so they must not cost a Frames query.
# The subs are cut out of the template and run against stubs.
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Basename;

my $file = "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);

my $failures = 0;
sub check {
  my ($name, $ok, $detail) = @_;
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  print "  $detail\n" if !$ok and defined $detail;
  $failures++ if !$ok;
}

package ZF;
use strict;
our (%Config, @frames);
our ($lookups, $rows_read) = (0, 0);
sub Debug {} sub Info {} sub Warning {} sub Error {}
sub zmDbExecute {
  $lookups++;
  my @rows = @frames;
  $rows_read += @rows;
  return (bless({rows=>\@rows}, 'ZF::Sth'), 1);
}
sub ZF::Sth::fetchrow_hashref { my $s = shift; return shift @{$s->{rows}}; }
sub generateImage { my ($event, $frame, $mode) = @_; return $event->Path().'/frame'.$frame->{FrameId}.($mode ? "-$mode" : '').'.jpg'; }

package ZF::Event;
sub new { my ($class, $id, $row) = @_; return bless { %{$row||{}}, Id=>$id }, $class; }
sub Id { $_[0]{Id} }
sub Path { $_[0]{Path} }

package main;

foreach my $name (qw(is_in_attachments substituteTags)) {
  $src =~ /^(sub \Q$name\E \{.*?^\})/ms or die "Cannot find sub $name";
  eval "package ZF; no warnings; $1; 1" or die $@;
}
{ no warnings 'once'; *ZF::fileparse = \&File::Basename::fileparse; *ZF::basename = \&File::Basename::basename; }
$ZF::Config{ZM_URL} = 'http://zm/index.php';
$INC{'URI/Encode.pm'} = 1;
{ no warnings 'once'; *URI::Encode::uri_encode = sub { return $_[0] }; }

my $filter = { Id=>7, Name=>'f' };
my $dir = File::Temp::tempdir(CLEANUP=>1);
sub event {
  my ($id) = @_;
  mkdir "$dir/$id";
  for my $f (qw(snapshot.jpg objdetect.jpg objdetect.gif frame3.jpg frame4.jpg frame3-analyse.jpg frame4-analyse.jpg)) {
    open(my $o, '>', "$dir/$id/$f") or die $!; close($o);
  }
  return ZF::Event->new($id, { MonitorId=>1, Path=>"$dir/$id" });
}

my @alarm = ({FrameId=>3, Score=>10}, {FrameId=>4, Score=>50}, {FrameId=>5, Score=>20});
my %templates = (
  snapshot => '<html>%EPISNAP% %EISNAP% %EIMOD% %EIMODG% %EPIMOD% %EPFMOD%</html>',
  frame    => '<html>%EPF1% %EPFM% %EPI1% %EPIM% %EI1% %EIM% %EI1A% %EIMA%</html>',
  mixed    => '<html>%EPISNAP% %EISNAP% %EIMOD% %EPF1% %EIM% %EIMA%</html>',
);
my %wants_lookup = (snapshot=>0, frame=>1, mixed=>1);

foreach my $name (sort keys %templates) {
  foreach my $has_alarm (1, 0) {
    @ZF::frames = $has_alarm ? @alarm : ();
    ($ZF::lookups, $ZF::rows_read) = (0, 0);
    my @attachments;
    my $text = ZF::substituteTags($templates{$name}, $filter, event(1), \@attachments);
    my $label = "$name template, ".($has_alarm ? 'with' : 'without').' alarm rows';
    check("$label: Frames lookups", $ZF::lookups == $wants_lookup{$name}, "lookups=$ZF::lookups");
    check("$label: rows read", $ZF::rows_read == ($wants_lookup{$name} && $has_alarm ? 3 : 0), "rows=$ZF::rows_read");
    check("$label: no tag is left", $text !~ /%[A-Z0-9]+%/, $text);
    # Output recorded from the unmodified script
    my $key = join('|', $name, $has_alarm);
    my $got = $text.' #'.join(',', map { basename($_->{path}).':'.$_->{type} } @attachments);
    $got =~ s/\Q$dir\E//g;
    my %expect = (
      'snapshot|1' => '<html>http://zm/index.php?view=image&mid=1&eid=1&fid=snapshot <img src="cid:1_snapshot.jpg"/> <img src="cid:1_objdetect.jpg"/> <img src="cid:1_objdetect.gif"/> http://zm/index.php?view=image&mid=1&eid=1&fid=objdetect http://zm/index.php?view=frame&mid=1&eid=1&fid=objdetect</html> #snapshot.jpg:image/jpeg,objdetect.jpg:image/jpeg,objdetect.gif:image/gif',
      'frame|1' => '<html>http://zm/index.php?view=frame&mid=1&eid=1&fid=3 http://zm/index.php?view=frame&mid=1&eid=1&fid=4 http://zm/index.php?view=image&mid=1&eid=1&fid=3 http://zm/index.php?view=image&mid=1&eid=1&fid=4 <img src="cid:1_frame3.jpg"/> <img src="cid:1_frame4.jpg"/> <img src="cid:1_frame3-analyse.jpg"/> <img src="cid:1_frame4-analyse.jpg"/></html> #frame3.jpg:image/jpeg,frame4.jpg:image/jpeg,frame3-analyse.jpg:image/jpeg,frame4-analyse.jpg:image/jpeg',
      'mixed|1' => '<html>http://zm/index.php?view=image&mid=1&eid=1&fid=snapshot <img src="cid:1_snapshot.jpg"/> <img src="cid:1_objdetect.jpg"/> http://zm/index.php?view=frame&mid=1&eid=1&fid=3 <img src="cid:1_frame4.jpg"/> <img src="cid:1_frame4-analyse.jpg"/></html> #snapshot.jpg:image/jpeg,objdetect.jpg:image/jpeg,frame4.jpg:image/jpeg,frame4-analyse.jpg:image/jpeg',
      'frame|0' => '<html>    There is no image for EI1 There is no image for EIM There is no image for EI1A There is no image for EIMA</html> #',
      'mixed|0' => '<html>http://zm/index.php?view=image&mid=1&eid=1&fid=snapshot <img src="cid:1_snapshot.jpg"/> <img src="cid:1_objdetect.jpg"/>  There is no image for EIM There is no image for EIMA</html> #snapshot.jpg:image/jpeg,objdetect.jpg:image/jpeg',
    );
    $expect{'snapshot|0'} = $expect{'snapshot|1'};
    check("$label: body and attachments unchanged", $got eq $expect{$key}, "got:  $got\nwant: $expect{$key}");
  }
}

# A summary of many events does one lookup per event only for frame tags
{
  @ZF::frames = @alarm;
  ($ZF::lookups, $ZF::rows_read) = (0, 0);
  ZF::substituteTags($templates{snapshot}, $filter, event($_), []) for 1..20;
  check('snapshot-only summary of 20 events does no Frames lookup', $ZF::lookups == 0, $ZF::lookups);
  ZF::substituteTags($templates{mixed}, $filter, event($_), []) for 1..20;
  check('mixed summary of 20 events looks up each event once', $ZF::lookups == 20, $ZF::lookups);
}

print $failures ? "$failures FAILED\n" : "all passed\n";
exit($failures ? 1 : 0);
