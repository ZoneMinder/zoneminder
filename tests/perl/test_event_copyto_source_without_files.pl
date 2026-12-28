#!/usr/bin/perl
# Event::CopyTo() must report failure when the source directory exists but
# nothing was copied from it. readdir() always returns . and .., so an empty
# event used to look like a successful copy.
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
  *ZoneMinder::Event::Path = sub { $_[0]{Storage}->Path().'/'.$_[0]{RelativePath} };
}

my $tmp = tempdir(CLEANUP => 1);
my $old = FakeStorage->new(Id => 1, Path => "$tmp/old");
my $new = FakeStorage->new(Id => 2, Path => "$tmp/new", Type => "local");

sub copy_event {
  my ($storage) = @_;
  my $event = bless {Id => 7, MonitorId => 1, StorageId => 1, Scheme => 'Medium',
    EndDateTime => '2024-01-01 00:01:00', RelativePath => '1/2024-01-01/7',
    Storage => $storage}, 'ZoneMinder::Event';
  return $event->CopyTo($new);
}

# A directory that holds only . and .. has no copyable files.
make_path("$tmp/old/1/2024-01-01/7");
my $error = copy_event($old);
check('an empty source directory is reported as a failure', $error);
check('the failure says there were no files', $error =~ /no files/i);

# A directory whose only entry is not a regular file also has nothing to copy.
make_path("$tmp/old2/1/2024-01-01/7/subdir");
my $old2 = FakeStorage->new(Id => 1, Path => "$tmp/old2");
$error = copy_event($old2);
check('a source directory without regular files is reported as a failure', $error);

# A normal event still copies: the guard must not reject real files.
my $tmp3 = tempdir(CLEANUP => 1);
make_path("$tmp3/old/1/2024-01-01/7");
open(my $fh, '>', "$tmp3/old/1/2024-01-01/7/00001-capture.jpg") or die $!;
print $fh 'x' x 100;
close($fh);
my $old3 = FakeStorage->new(Id => 1, Path => "$tmp3/old");
my $new3 = FakeStorage->new(Id => 2, Path => "$tmp3/new", Type => "local");
my $event3 = bless {Id => 7, MonitorId => 1, StorageId => 1, Scheme => 'Medium',
  EndDateTime => '2024-01-01 00:01:00', RelativePath => '1/2024-01-01/7',
  Storage => $old3}, 'ZoneMinder::Event';
$error = $event3->CopyTo($new3);
check('a source with a regular file still copies', !$error);
check('the regular file arrives at the destination',
  -e "$tmp3/new/1/2024-01-01/7/00001-capture.jpg");

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
