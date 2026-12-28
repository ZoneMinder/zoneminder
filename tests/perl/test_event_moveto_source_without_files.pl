#!/usr/bin/perl
# Event::MoveTo() deletes the source directory after a successful CopyTo().
# When CopyTo() copied no files it must return an error, so MoveTo() does not
# update the event record and then delete the only copy of the event.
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
  sub Type { 'local' }
  sub DoDelete { 1 }
  sub delete_path { File::Path::remove_tree($_[0]{Path}.'/'.$_[1]) }
  sub adjust_diskspace { 1 }
}

{
  no warnings qw(redefine once);
  *ZoneMinder::Event::canEdit = sub { 1 };
  *ZoneMinder::Event::lock_and_load = sub { 1 };
  *ZoneMinder::Event::save = sub { $_[0]{saved} = {%{$_[0]}}; return ''; };
  *Number::Bytes::Human::format_bytes = sub { $_[0] };
  *ZoneMinder::Event::Storage = sub {
    my $self = shift;
    if (@_ and $_[0]) {
      $self->{Storage} = $_[0];
      $self->{StorageId} = $_[0]->Id();
      $self->{Path} = undef;
    }
    return $self->{Storage};
  };
}

sub make_event {
  my ($old, $tmp) = @_;
  return bless {Id => 7, MonitorId => 1, StorageId => 1, Scheme => 'Medium',
    EndDateTime => '2024-01-01 00:01:00', RelativePath => '1/2024-01-01/7',
    Storage => $old}, 'ZoneMinder::Event';
}

# The source directory exists but holds no files: copying it does nothing, so
# moving it would delete the event for good.
my $tmp = tempdir(CLEANUP => 1);
make_path("$tmp/old/1/2024-01-01/7", "$tmp/new");
my $old = FakeStorage->new(Id => 1, Path => "$tmp/old");
my $new = FakeStorage->new(Id => 2, Path => "$tmp/new", Type => "local");
my $event = make_event($old, $tmp);
my $error = $event->MoveTo($new);
check('MoveTo reports a failure when nothing was copied', $error);
check('the source event directory is left in place', -d "$tmp/old/1/2024-01-01/7");
check('the event record is not moved', !$event->{saved});

# A real event still moves.
my $tmp2 = tempdir(CLEANUP => 1);
make_path("$tmp2/old/1/2024-01-01/7", "$tmp2/new");
open(my $fh, '>', "$tmp2/old/1/2024-01-01/7/00001-capture.jpg") or die $!;
print $fh 'x' x 100;
close($fh);
my $old2 = FakeStorage->new(Id => 1, Path => "$tmp2/old");
my $new2 = FakeStorage->new(Id => 2, Path => "$tmp2/new", Type => "local");
my $event2 = make_event($old2, $tmp2);
$error = $event2->MoveTo($new2);
check('a real event still moves without an error', !$error);
check('the real event arrives at the new storage',
  -e "$tmp2/new/1/2024-01-01/7/00001-capture.jpg");
check('the real event record now points at the new storage',
  ($event2->{saved} and $event2->{saved}{StorageId} == 2));

# Storage paths from the database are character strings, file names from
# readdir() are bytes. Every file has to arrive before the source is deleted.
{
  my $tmp = tempdir(CLEANUP => 1);
  my $dir = "$tmp/old\xc3\xa9/1/2024-01-01/7";
  make_path($dir);
  for my $name ('00001-capture.jpg', "Vid\xc3\xa9.mp4") {
    open(my $fh, '>', "$dir/$name") or die;
    print $fh 'x' x 100;
    close($fh);
  }
  my ($old_path, $new_path) = ("$tmp/old\xc3\xa9", "$tmp/new\xc3\xa9");
  utf8::decode($_) foreach ($old_path, $new_path);
  no warnings 'redefine';
  local *ZoneMinder::Event::Path = sub { $_[0]{Storage}->Path().'/'.$_[0]{RelativePath} };
  local *ZoneMinder::Event::DiskSpace = sub { 200 };
  my $old = FakeStorage->new(Id => 1, Path => $old_path);
  my $new = FakeStorage->new(Id => 2, Path => $new_path);
  my $error = make_event($old, $tmp)->MoveTo($new);
  check('non-ASCII: no error', !$error);
  check('non-ASCII: every file arrives under its name',
    -f "$tmp/new\xc3\xa9/1/2024-01-01/7/00001-capture.jpg" && -f "$tmp/new\xc3\xa9/1/2024-01-01/7/Vid\xc3\xa9.mp4");
}

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
