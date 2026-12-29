#!/usr/bin/perl
#
# Sorting a filter by MonitorName rebuilt the SELECT to join Monitors after the
# conditions had been added to it, so they were lost: the filter matched every
# event, and one that deletes events deleted all of them.
#
# Run: perl tests/perl/test_filter_sort_monitor_name.pl
#
use strict;
use warnings;
use FindBin;
use JSON::PP;

# The real Filter.pm with stand-ins for the modules that need a built tree or a database.
BEGIN {
  for my $m (qw(Base Config Logger Database Storage Server Object General)) {
    $INC{"ZoneMinder/$m.pm"} = __FILE__;
  }
  package FakeDbh;
  sub quote { my $v = $_[1]; $v =~ s/([\\'])/\\$1/g; return "'$v'"; }
  package ZoneMinder::Config;
  our %Config = (ZM_SERVER_ID => 3);
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub import { no strict 'refs'; my $c = caller(); *{"${c}::$_"} = sub {} for qw(Debug Info Warning Error Fatal); }
  package ZoneMinder::Database;
  our $dbh = bless {}, 'FakeDbh';
  sub import { no strict 'refs'; *{caller().'::dbh'} = \$dbh; }
  package ZoneMinder::Object;
  sub new { return bless { Id => $_[1] }, $_[0]; }
  package ZoneMinder::Storage; our @ISA = ('ZoneMinder::Object');
  package ZoneMinder::Server; our @ISA = ('ZoneMinder::Object');
  package ZoneMinder::General;
  sub jsonDecode { return JSON::PP->new->allow_nonref->decode($_[0]); }
}
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
require ZoneMinder::Filter;

my $failures = 0;
sub check {
  my ($name, $cond, $got) = @_;
  if ($cond) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name (got ".(defined $got ? $got : 'undef').")\n"; }
}

sub sql {
  my ($sort_field, $terms, %columns) = @_;
  my $f = bless {
    Id => 1, Name => 'test', %columns,
    Query_json => encode_json({ terms => $terms, sort_field => $sort_field, sort_asc => 1 }),
  }, 'ZoneMinder::Filter';
  my $sql = $f->Sql(undef);
  $sql = '' if !defined $sql;
  $sql =~ s/\s+/ /g;
  return $sql;
}

my $join = qr/FROM Events as E INNER JOIN Monitors as M on M\.Id = E\.MonitorId/;
my $unarchived = { attr => 'Archived', op => '=', val => '0' };
my $front = { attr => 'MonitorName', op => '=', val => 'Front' };

my $got = sql('MonitorName', [ $unarchived ], AutoDelete => 1);
check('a delete filter keeps its condition', scalar($got =~ /$join WHERE \( E\.Archived = 0 \) ORDER BY M\.Name ASC$/), $got);

$got = sql('MonitorName', [ $front, { %$unarchived, cnj => 'and' } ]);
check('a filter on the monitor keeps its conditions', scalar($got =~ /$join WHERE \( M\.Name = '?Front'? and E\.Archived = 0 \) ORDER BY M\.Name ASC$/), $got);

$got = sql('MonitorName', [ $unarchived ], AutoEmail => 1);
check('events already emailed are left out', scalar($got =~ /$join WHERE \( E\.Archived = 0 \) AND \( E\.Emailed = 0 \) ORDER BY M\.Name ASC$/), $got);

$got = sql('MonitorName', [], AutoEmail => 1);
check('a filter with no conditions is valid SQL', scalar($got =~ /$join WHERE \( E\.Emailed = 0 \) ORDER BY M\.Name ASC$/), $got);

$got = sql('StartDateTime', [ $unarchived ]);
check('another sort is unchanged', scalar($got =~ /FROM Events as E WHERE \( E\.Archived = 0 \) ORDER BY E\.StartDateTime ASC$/), $got);

exit($failures ? 1 : 0);
