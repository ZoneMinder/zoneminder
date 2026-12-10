#!/usr/bin/perl
#
# Monitor::save must not turn an empty EventPrefix back into 'Event-'. The web
# UI accepts an empty prefix (the event is then named by its id alone), and
# zmpkg saves every monitor whose capture settings a run state changes.
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  $INC{'ZoneMinder/Memory.pm'} = 1;
  package ZoneMinder::Base;
  our $VERSION = '0';
  package ZoneMinder::Config;
  our %Config;
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  our $logger = bless {}, 'ZoneMinder::Logger::Null';
  sub Debug {} sub Info {} sub Warning {} sub Error {} sub Fatal {} sub INFO { 1 }
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = \&{$_} for qw(Debug Info Warning Error Fatal INFO);
    *{$caller.'::logger'} = \$logger;
  }
  package ZoneMinder::Logger::Null;
  sub AUTOLOAD { 1 } sub DESTROY {}
  package ZoneMinder::Memory;
  sub zmMemKey { return undef; }
  sub zmMemInvalidate { return 1; }
}

use ZoneMinder::Monitor;

my $failures = 0;
my $passes = 0;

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

my %written;
my $mock_dbh = bless {}, 'MockDBH';
{
  no warnings qw(redefine once);
  *MockDBH::prepare = sub { return bless { sql => $_[1] }, 'MockSTH'; };
  *MockDBH::selectrow_hashref = sub { return undef; };
  *MockDBH::last_insert_id = sub { return 99; };
  *MockSTH::execute = sub {
    my ($sth, @bind) = @_;
    if ($sth->{sql} =~ /^UPDATE `Monitors` SET (.*) WHERE/) {
      my @cols = $1 =~ /`(\w+)` = \?/g;
      @written{@cols} = @bind;
    } elsif ($sth->{sql} =~ /^INSERT INTO `Monitors` \((.*?)\) VALUES/) {
      my @cols = $1 =~ /`(\w+)`/g;
      @written{@cols} = @bind;
    }
    return 1;
  };
  *ZoneMinder::Database::start_transaction = sub { 0 };
  *ZoneMinder::Database::end_transaction = sub { 0 };
}
$ZoneMinder::Database::dbh = $mock_dbh;

# What zmpkg does when it applies a run state: change Capturing, Analysing and
# Recording on a monitor read from the database.
my $next_id = 10;
sub save_state_change {
  my ($prefix) = @_;
  %written = ();
  my $id = $next_id++;
  my $monitor = ZoneMinder::Monitor->new($id, {
      Id => $id, Name => 'cam', EventPrefix => $prefix,
      Capturing => 'Always', Analysing => 'Always', Recording => 'Always',
    });
  my $err = $monitor->save({ Capturing => 'None', Analysing => 'None', Recording => 'None' });
  check('save succeeds', $err, '');
  check('state change is written', $written{Capturing}, 'None');
}

# save() writes only the fields it is given (#8718), so a state change need not
# write EventPrefix at all; if it does, it must write the stored value back.
sub kept { my ($orig) = @_; return exists $written{EventPrefix} ? $written{EventPrefix} : $orig; }

save_state_change('');
check('empty EventPrefix stays empty', kept(''), '');

save_state_change('Door-');
check('a configured EventPrefix is kept', kept('Door-'), 'Door-');

save_state_change('Event-');
check('the default EventPrefix is kept', kept('Event-'), 'Event-');

# A row read without EventPrefix: a partial update must not write a NULL into
# the NOT NULL column; leaving it out keeps the stored value.
%written = ();
my $partial = ZoneMinder::Monitor->new(30, { Id => 30, Name => 'cam' });
check('partial save succeeds', $partial->save({ Capturing => 'None' }), '');
check('a missing EventPrefix is not written as NULL',
  (exists $written{EventPrefix} and !defined $written{EventPrefix}) ? 'NULL' : 'ok', 'ok');

# A monitor that is not in the database yet still starts with the default.
%written = ();
my $new_monitor = bless { Name => 'new' }, 'ZoneMinder::Monitor';
check('insert succeeds', $new_monitor->save(), '');
check('a new monitor gets the default EventPrefix', $written{EventPrefix}, 'Event-');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
