#!/usr/bin/perl
# Object::save given a hash of fields must write only those columns, so a
# value changed in the database after the row was loaded is not overwritten.
# Set ZM_TEST_ROOT to the root of the tree to test (default: this repository).
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

our @statements;

BEGIN {
  $INC{$_} = 1 for qw(ZoneMinder/Base.pm ZoneMinder/Config.pm ZoneMinder/Logger.pm
    ZoneMinder/Database.pm ZoneMinder/Object_Type.pm);
  package ZoneMinder::Base;
  our $VERSION = '0';
  sub new { my $c = shift; return bless {}, $c; }
  package ZoneMinder::Config;
  sub import { }
  package ZoneMinder::Logger;
  our $logger = bless {}, 'FakeLog';
  sub import { }
  package FakeLog;
  sub AUTOLOAD { 1 }
  sub DESTROY { }
  package ZoneMinder::Database;
  our $dbh = bless {AutoCommit => 0}, 'FakeDBH';
  sub import { no strict 'refs'; *{caller().'::dbh'} = \$dbh; }
  sub start_transaction { 0 }
  sub end_transaction { 1 }
  package FakeDBH;
  sub prepare { my ($s, $sql) = @_; return bless {sql => $sql}, 'FakeSth'; }
  sub errstr { '' }
  package FakeSth;
  sub execute { my ($s, @v) = @_; push @main::statements, [$s->{sql}, @v]; return 1; }
}

require ZoneMinder::Object;

package Thing;
our @ISA = ('ZoneMinder::Object');
our $table = 'Things';
our $serial = 'Id';
our @identified_by = ('Id');
our %fields = (Id => 'Id', Name => 'Name', Notes => 'Notes', Level => 'Level');
our %defaults = ();

package main;

my $failures = 0;
sub check { my ($n, $ok) = @_; print(($ok ? 'ok' : 'FAIL')." - $n\n"); $failures++ if !$ok; }

# A row loaded earlier; Notes was changed in the database since.
my $thing = bless { Id => 7, Name => 'old', Notes => 'stale', Level => 1 }, 'Thing';

@statements = ();
$thing->save({ Level => 2 });
my ($update) = grep { $_->[0] =~ /^UPDATE/ } @statements;
check('an UPDATE is issued', defined $update);
check('only the given column is written', $update && $update->[0] =~ /^UPDATE `Things` SET `Level` = \? WHERE `Id`= \?$/);
check('the value and the id are bound', $update && join(',', @$update[1..$#$update]) eq '2,7');
check('the object holds the new value', $thing->{Level} == 2);

# Without a hash the whole row is still written.
@statements = ();
$thing->save();
($update) = grep { $_->[0] =~ /^UPDATE/ } @statements;
check('save without a hash writes every column', $update && $update->[0] =~ /`Name`/ && $update->[0] =~ /`Notes`/ && $update->[0] =~ /`Level`/);

exit($failures ? 1 : 0);
