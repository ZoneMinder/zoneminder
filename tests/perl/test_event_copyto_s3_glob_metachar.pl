#!/usr/bin/perl
# Event::CopyTo() to an S3 storage area must not let glob metacharacters in the
# source path hide the event's files, and must report a source directory that
# contains no files instead of pretending the upload succeeded.
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
use File::Temp qw(tempdir);
use File::Path qw(make_path);

BEGIN {
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  $INC{'ZoneMinder/Database.pm'} = 1;
  $INC{'ZoneMinder/Memory.pm'} = 1;
  $INC{$_} = 1 for qw(ZoneMinder/Object.pm ZoneMinder/Frame.pm ZoneMinder/Monitor.pm
    ZoneMinder/Event_Tag.pm ZoneMinder/Tag.pm Number/Bytes/Human.pm Date/Manip.pm Date/Parse.pm);
  package ZoneMinder::Object;
  sub new { my $c = shift; return bless {}, $c; }
  package ZoneMinder::Base;
  our $VERSION = '0';
  package ZoneMinder::Config;
  our %Config = (ZM_EVENT_IMAGE_DIGITS => 5);
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Database;
  our $dbh = bless {AutoCommit => 1}, 'FakeDbh';
  sub import {}
  package FakeDbh;
  sub begin_work { $_[0]{AutoCommit} = 0 } sub commit { $_[0]{AutoCommit} = 1 } sub rollback { $_[0]{AutoCommit} = 1 }
  package ZoneMinder::Logger;
  sub INFO { 1 } sub logLevel { 0 } sub Debug { 1 } sub Info { 1 } sub Warning { 1 } sub Error { 1 } sub Fatal { 1 }
  sub import {
    no strict 'refs';
    my $c = caller();
    *{$c.'::'.$_} = \&{$_} for qw(Debug Info Warning Error Fatal INFO);
  }
}
use ZoneMinder::Event;

my $failures = 0;
sub check { my ($n, $ok) = @_; print(($ok ? 'ok' : 'FAIL')." - $n\n"); $failures++ if !$ok; }

{
  package FakeStorage;
  sub new { my ($c, %a) = @_; return bless {%a}, $c; }
  sub Id { $_[0]{Id} }
  sub Path { $_[0]{Path} }
  sub Type { $_[0]{Type} }
  sub s3 { 1 }
  sub bucket { bless {}, 'FakeBucket' }
  sub aws_subpath { 'zm/' }
  package FakeBucket;
  our %uploaded;
  sub add_key_filename { my ($self, $key, $file) = @_; return 0 if !-f $file; $uploaded{$key} = $file; return 1; }
}

{
  no warnings qw(redefine once);
  *ZoneMinder::Event::canEdit = sub { 1 };
  *Number::Bytes::Human::format_bytes = sub { $_[0] };
  *ZoneMinder::Event::Storage = sub { $_[0]{Storage} };
  *ZoneMinder::Event::Path = sub { $_[0]{Storage}->Path().'/'.$_[0]{RelativePath} };
}

my $tmp = tempdir(CLEANUP => 1);
my $new = FakeStorage->new(Id => 2, Path => '/s3', Type => 's3fs');

sub copy_event {
  my ($old) = @_;
  my $event = bless {Id => 7, MonitorId => 1, StorageId => 1, Scheme => 'Medium',
    EndDateTime => '2024-01-01 00:01:00', RelativePath => '1/2024-01-01/7',
    Storage => $old}, 'ZoneMinder::Event';
  return $event->CopyTo($new);
}

# [ and ] are glob character-class metacharacters: the old bsd_glob pattern
# matched nothing and the upload silently copied no files.
my $old = FakeStorage->new(Id => 1, Path => "$tmp/events[1]", Type => 'local');
make_path("$tmp/events[1]/1/2024-01-01/7");
open(my $fh, '>', "$tmp/events[1]/1/2024-01-01/7/00001-capture.jpg") or die $!;
print $fh 'x' x 100;
close($fh);
%FakeBucket::uploaded = ();
my $error = copy_event($old);
check('a source path with glob metacharacters copies without an error', !$error);
check('the file under the metacharacter path is uploaded',
  join(',', sort keys %FakeBucket::uploaded) eq 'zm/1/2024-01-01/7/00001-capture.jpg');

# An existing but empty source directory must not be reported as uploaded.
my $empty = FakeStorage->new(Id => 1, Path => "$tmp/empty", Type => 'local');
make_path("$tmp/empty/1/2024-01-01/7");
%FakeBucket::uploaded = ();
$error = copy_event($empty);
check('an empty source directory is reported as a failure', $error);
check('nothing is uploaded from the empty source directory', !%FakeBucket::uploaded);

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
