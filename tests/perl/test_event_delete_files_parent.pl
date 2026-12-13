#!/usr/bin/perl
# Event::delete_files() prunes empty parents up to the monitor directory.
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
use File::Path qw(make_path remove_tree);
use File::Temp qw(tempdir);

BEGIN {
  $INC{$_} = 1 for qw(ZoneMinder/Base.pm ZoneMinder/Config.pm ZoneMinder/Database.pm
    ZoneMinder/Logger.pm ZoneMinder/Object.pm ZoneMinder/Storage.pm ZoneMinder/Frame.pm
    ZoneMinder/Monitor.pm ZoneMinder/General.pm ZoneMinder/Event_Tag.pm ZoneMinder/Tag.pm);
  package ZoneMinder::Config;
  our %Config;
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  our @parent_messages;
  sub Debug { push @parent_messages, $_[1] if @_ == 2 and $_[1] =~ / is not empty/; }
  sub Warning { die $_[0]; }
  sub Error { die $_[0]; }
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = \&{$_} for qw(Debug Warning Error);
  }
}

use ZoneMinder::Event;

{
  package TestStorage;
  sub Path { $_[0]{Path} }
  sub Type { 'local' }
  sub delete_path { File::Path::remove_tree($_[0]->Path().'/'.$_[1]); }
}

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  $failures++ if !$ok;
}

my $root = tempdir(CLEANUP => 1);
my $storage = bless {Path => $root}, 'TestStorage';
my $day = '1/2024-01-01';

sub delete_event {
  my ($id) = @_;
  my $path = "$day/$id";
  make_path("$root/$path");
  my $event = bless {Id => $id, MonitorId => 1, Scheme => 'Medium', RelativePath => $path}, 'ZoneMinder::Event';
  $event->delete_files($storage);
}

make_path("$root/$day/0");
delete_event(1);
check('deletes the event and keeps its sibling named 0', !-e "$root/$day/1" && -d "$root/$day/0");
check('logs the nonempty parent without listing its children',
  @ZoneMinder::Logger::parent_messages == 1 &&
  $ZoneMinder::Logger::parent_messages[0] eq "Dir $root/$day is not empty");

rmdir("$root/$day/0") or die "Cannot remove sibling: $!";
open(my $hidden, '>', "$root/$day/.keep") or die "Cannot create hidden file: $!";
close($hidden) or die "Cannot close hidden file: $!";
delete_event(2);
check('keeps a parent containing only a hidden file', !-e "$root/$day/2" && -f "$root/$day/.keep");

unlink("$root/$day/.keep") or die "Cannot remove hidden file: $!";
delete_event(3);
check('prunes the empty parent but keeps the monitor directory', !-e "$root/$day" && -d "$root/1");

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
