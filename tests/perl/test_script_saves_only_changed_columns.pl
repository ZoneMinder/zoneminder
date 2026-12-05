#!/usr/bin/perl
#
# zmaudit and zmpkg load a row, then change one or a few of its columns. They
# must write only those columns: Object::save writes every column and would put
# back anything another process changed after the row was loaded.
#
# Run as: perl tests/perl/test_script_saves_only_changed_columns.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $passes = 0;
my $failures = 0;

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

sub read_source {
  my ($path) = @_;
  open(my $fh, '<', $path) or die "Can't read $path: $!";
  my $source = do { local $/; <$fh> };
  close($fh);
  return $source;
}

my $zmpkg_source = read_source($ENV{ZMPKG_IN} || "$FindBin::Bin/../../scripts/zmpkg.pl.in");
my $zmaudit_source = read_source($ENV{ZMAUDIT_IN} || "$FindBin::Bin/../../scripts/zmaudit.pl.in");

my ($state_block) = $zmpkg_source =~ /(if \( \$command eq 'state' \) \{.*?\n\} # end if command = state)/s
  or die "state block not found in zmpkg.pl.in\n";
my ($storage_block) = $zmaudit_source =~ /(# Check storage id\n.*?\n\t*\} # end if valid storage id)/s
  or die "storage id block not found in zmaudit.pl.in\n";
my ($missing_block) = $zmaudit_source =~ /(foreach my \$Storage \( \$relative_path \? \@all_Storage_Areas : \(\) \) \{.*?\n\s*\} # end foreach Storage)/s
  or die "missing event block not found in zmaudit.pl.in\n";

package main;

our (%Config, %db_monitors, %db_events);
our $rename_after_load = 0;
our @monitor_order;
our $event_storage_id = 0;

# Stubs for the code read out of the scripts
sub Info { }
sub confirm { return 1; }
sub resetStates { }

sub findStateDefinition {
  my ($definitions, $monitor_id) = @_;
  foreach my $definition (@$definitions) {
    return $definition if defined $definition->{Id} and $monitor_id eq $definition->{Id};
  }
  return undef;
}

sub zmDbExecute {
  my ($sql, @values) = @_;
  if ($sql =~ /^UPDATE `Monitors` SET (.*) WHERE `Id`=\?$/) {
    my @columns = $1 =~ /`(\w+)`=\?/g;
    my $id = pop @values;
    @{$db_monitors{$id}}{@columns} = @values if $db_monitors{$id};
    return 1;
  }
  if ($sql =~ /^UPDATE `Events` SET (`\w+`=\?(?:, `\w+`=\?)*) WHERE `Id`=\?$/) {
    my @columns = $1 =~ /`(\w+)`=\?/g;
    my $id = pop @values;
    @{$db_events{$id}}{@columns} = @values if $db_events{$id};
    return 1;
  }
  die "unexpected statement: $sql";
}

sub apply_zmpkg_state {
  my ($command, $state, $store_state) = @_;
  eval $state_block;
  die "zmpkg state block failed: $@" if $@;
}

sub apply_storage_check {
  my ($Event, $Storage, $full_path, $event_path, $report) = @_;
  eval $storage_block;
  die "zmaudit storage id block failed: $@" if $@;
}

sub apply_missing_check {
  my ($Event, $relative_path, $storages) = @_;
  my @all_Storage_Areas = @$storages;
  local $SIG{__WARN__} = sub { warn @_ unless $_[0] =~ /^Exiting eval via next/ };
  EVENT: {
    eval $missing_block;
    die "zmaudit missing event block failed: $@" if $@;
  }
}

our (%fs_events);
my ($jpeg_block) = $zmaudit_source =~ /(if \( ! \$Event->SaveJPEGs\(\) \) \{.*?\n\t*\}\n\t*\}\n)/s
  or die "SaveJPEGs block not found in zmaudit.pl.in\n";
my ($recover_block) = $zmaudit_source =~ /(\$\$Event\{Scheme\} = '' if.*?)\n\s*\} # end if Event exists in db and not in filesystem/s
  or die "recover block not found in zmaudit.pl.in\n";

sub Warning { }

sub apply_jpeg_check {
  my ($Event, $report) = @_;
  eval $jpeg_block;
  die "zmaudit SaveJPEGs block failed: $@" if $@;
}

sub apply_recover {
  my ($Event, $db_event, $report) = @_;
  my $fs_events = \%fs_events;
  eval $recover_block;
  die "zmaudit recover block failed: $@" if $@;
}

package FakeState;
sub save { return 1; }

package ZoneMinder::Monitor;
sub find {
  my ($class, %args) = @_;
  my @monitors;
  foreach my $entry (@main::monitor_order) {
    my $row = $main::db_monitors{$entry->{Id}};
    my $monitor = bless { %$row }, 'FakeMonitor';
    # Another process changes a column after find() loaded the row.
    $row->{Name} = 'renamed-by-web' if $main::rename_after_load;
    push @monitors, $monitor;
  }
  return @monitors;
}

package FakeMonitor;
# As ZoneMinder::Object::save: write every defined field back to the row.
sub save {
  my ($self, $data) = @_;
  @$self{keys %$data} = values %$data if $data;
  my $row = $main::db_monitors{$$self{Id}};
  foreach my $key (keys %$self) {
    $row->{$key} = $self->{$key} if defined $self->{$key};
  }
  return '';
}

package FakeStorage;
sub Id { return $_[0]{Id}; }
sub Path { return $_[0]{Path}; }

package FakeEvent;
sub SaveJPEGs {
  my $self = shift;
  $self->{SaveJPEGs} = shift if @_;
  return $self->{SaveJPEGs};
}
sub has_capture_jpegs { return 1; }
sub has_analyse_jpegs { return 0; }
sub Scheme {
  my $self = shift;
  $self->{Scheme} = shift if @_;
  return $self->{Scheme};
}
sub StartDateTime {
  my $self = shift;
  $self->{StartDateTime} = shift if @_;
  return $self->{StartDateTime};
}
sub StorageId {
  my $self = shift;
  $self->{StorageId} = shift if @_;
  return $self->{StorageId};
}
sub Storage {
  return bless { Id => $main::event_storage_id }, 'FakeStorage';
}
sub Path {
  my $self = shift;
  $self->{Path} = shift if @_;
  return $self->{Path};
}
# As ZoneMinder::Object::save: write every defined field back to the row.
sub save {
  my ($self, $data) = @_;
  @$self{keys %$data} = values %$data if $data;
  my $row = $main::db_events{$$self{Id}};
  foreach my $key (keys %$self) {
    $row->{$key} = $self->{$key} if defined $self->{$key};
  }
  return '';
}

package main;

# zmpkg applies a run state to a monitor loaded earlier. Another process
# renames the monitor while the state is applied.
$rename_after_load = 1;
%db_monitors = (
  1 => { Id => 1, Name => 'stale-name', Capturing => 'Always',
    Analysing => 'Always', Recording => 'Always' },
);
@monitor_order = ({ Id => 1 });
my $state = bless {
  Name => 'night',
  Definitions => [{ Id => '1', Capturing => 'None', Analysing => 'None', Recording => 'None' }],
}, 'FakeState';
apply_zmpkg_state('state', $state, 'night');
check('zmpkg run state: Capturing is written', $db_monitors{1}{Capturing}, 'None');
check('zmpkg run state: Analysing is written', $db_monitors{1}{Analysing}, 'None');
check('zmpkg run state: Recording is written', $db_monitors{1}{Recording}, 'None');
check('zmpkg run state: a Name changed after loading is kept', $db_monitors{1}{Name}, 'renamed-by-web');
$rename_after_load = 0;

# zmaudit corrects an event whose StorageId points at no storage area. The
# event was loaded earlier, so its Name and EndDateTime must not be written back.
$event_storage_id = 0;
%db_events = (
  5 => { Id => 5, StorageId => 99, Path => '/old/path', Name => 'renamed-by-web',
    EndDateTime => '2026-01-01 00:00:00' },
);
my $event = bless { Id => 5, StorageId => 99, Path => '/old/path', Name => 'stale-name' }, 'FakeEvent';
my $storage = bless { Id => 2, Path => '/storage2' }, 'FakeStorage';
apply_storage_check($event, $storage, '/storage2/1/26/01/01/10/00/00', '10/00/00', 0);
check('zmaudit storage correction: StorageId is written', $db_events{5}{StorageId}, 2);
check('zmaudit storage correction: a Name changed after loading is kept', $db_events{5}{Name}, 'renamed-by-web');
check('zmaudit storage correction: EndDateTime is kept', $db_events{5}{EndDateTime}, '2026-01-01 00:00:00');

# zmaudit finds an event missing from its own storage area in another one. The
# event was loaded earlier, so its Name and EndDateTime must not be written back.
my $tmp = tempdir('save-columns-XXXXXX', CLEANUP => 1);
make_path("$tmp/storage2/1/2026-01-01/5");
%db_events = (
  5 => { Id => 5, StorageId => 1, RelativePath => '1/2026-01-01/5',
    Path => '/old/path', Name => 'renamed-by-web', EndDateTime => '2026-01-01 00:00:00' },
);
my $missing = bless { Id => 5, StorageId => 1, RelativePath => '1/2026-01-01/5',
  Path => '/old/path', Name => 'stale-name' }, 'FakeEvent';
my @storages = (
  bless({ Id => 1, Path => "$tmp/storage1" }, 'FakeStorage'),
  bless({ Id => 2, Path => "$tmp/storage2" }, 'FakeStorage'),
);
apply_missing_check($missing, '1/2026-01-01/5', \@storages);
check('zmaudit event found in another storage: StorageId is written', $db_events{5}{StorageId}, 2);
check('zmaudit event found in another storage: a Name changed after loading is kept', $db_events{5}{Name}, 'renamed-by-web');
check('zmaudit event found in another storage: EndDateTime is kept', $db_events{5}{EndDateTime}, '2026-01-01 00:00:00');

# zmaudit records that an event saves JPEGs.
%db_events = ( 6 => { Id => 6, SaveJPEGs => 0, Name => 'renamed-by-web' } );
apply_jpeg_check(bless({ Id => 6, SaveJPEGs => 0, Name => 'stale-name' }, 'FakeEvent'), 0);
check('zmaudit SaveJPEGs: SaveJPEGs is written', $db_events{6}{SaveJPEGs}, 1);
check('zmaudit SaveJPEGs: a Name changed after loading is kept', $db_events{6}{Name}, 'renamed-by-web');

# zmaudit repairs an event found on disk under another scheme.
%db_events = ( 7 => { Id => 7, Scheme => 'Deep', StorageId => 1,
  StartDateTime => '2026-01-01 00:00:00', Name => 'renamed-by-web' } );
$fs_events{7} = bless { Scheme => 'Medium', StorageId => 1 }, 'FakeEvent';
apply_recover(bless({ Id => 7, Scheme => 'Deep', StorageId => 1,
  StartDateTime => '2026-01-01 00:00:00', Name => 'stale-name' }, 'FakeEvent'), 7, 0);
check('zmaudit repair: Scheme is written', $db_events{7}{Scheme}, 'Medium');
check('zmaudit repair: a Name changed after loading is kept', $db_events{7}{Name}, 'renamed-by-web');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
