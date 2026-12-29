#!/usr/bin/perl
#
# ZoneMinder::Filter rebuilds SQL from the JSON the web tier stores, and put each term's
# attribute, operator and value into the statement as written.
# Values must be quoted, and a filter with anything else out of place must be refused.
# refs GHSA-p8h3-4x5c-cv7p
#
# Run: perl tests/perl/test_filter_sql_terms.pl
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
  my ($term, %query) = @_;
  my $f = bless {
    Id => 1, Name => 'test',
    Query_json => encode_json({ terms => ($term ? [ $term ] : []), %query }),
  }, 'ZoneMinder::Filter';
  return $f->Sql(undef);
}
# The WHERE clause, with whitespace runs reduced to one space.
sub where {
  my $sql = sql(@_);
  return if !defined $sql;
  $sql =~ s/\s+/ /g;
  return $sql =~ /WHERE \( ?(.*?) ?\)(?: ORDER BY.*| LIMIT.*)?$/ ? $1 : $sql;
}
sub term { return { attr => $_[0], op => $_[1], val => $_[2] }; }

# What each kind of value turns into.
for my $c (
  [ 'a quote in a name stays inside the literal', term('Name', '=', "x' OR 1=1 -- "), "E.Name = 'x\\' OR 1=1 -- '" ],
  [ 'a quote in a LIKE stays inside the literal', term('Notes', 'LIKE', "a'b"), "E.Notes LIKE '%a\\'b%'" ],
  [ 'text for a numeric column is quoted', term('Id', '=', '1 OR 1=1'), "E.Id = '1 OR 1=1'" ],
  [ 'text for a zone id becomes a number', term('AlarmedZoneId', '=', '4) OR (1=1'), 'EXISTS (SELECT * FROM Stats WHERE EventId=E.Id AND Score > 0 AND ZoneId=4)' ],
  [ 'a regular expression is quoted', term('Cause', '=~', "x' OR '1"), "E.Cause REGEXP 'x\\' OR \\'1'" ],
  # Unchanged from before.
  [ 'a number is left bare', term('Archived', '=', '0'), 'E.Archived = 0' ],
  [ 'a decimal is left bare', term('AvgScore', '>=', '1.5'), 'E.AvgScore >= 1.5' ],
  [ 'a list of ids is left bare', term('MonitorId', 'IN', '1,2'), 'M.Id IN (1,2)' ],
  [ 'NULL stays a keyword', term('EndDateTime', 'IS', 'NULL'), 'E.EndDateTime IS NULL' ],
  [ 'IS Odd stays a modulus', term('Id', 'IS', 'Odd'), 'E.Id % 2 = 1' ],
  [ 'IS Even stays a modulus', term('Id', 'IS', 'Even'), 'E.Id % 2 = 0' ],
  [ 'a monitor name', term('MonitorName', '=', 'Front'), "M.Name = 'Front'" ],
  [ 'this server', term('ServerId', '=', 'ZM_SERVER_ID'), "M.ServerId = '3'" ],
  [ 'the monitor server', term('MonitorServerId', '=', '2'), "M.ServerId = '2'" ],
  [ 'disk percent', term('DiskPercent', '>=', '95'), 'zmDiskPercent >= 95' ],
) {
  my ($name, $term, $want) = @$c;
  my $got = where($term);
  check($name, (defined $got and $got eq $want), $got);
}

# What is refused.
for my $c (
  [ 'an attribute carrying SQL', term('Id=1 OR 1=1 -- ', '=', '1') ],
  [ 'a monitor attribute carrying SQL', term('MonitorId) UNION SELECT 1 -- ', '=', '1') ],
  [ 'a trailing newline in an attribute', term("Id\n", '=', '1') ],
  [ 'an operator carrying SQL', term('Id', '= 1 OR 1=1 -- ', '1') ],
) {
  my $got = sql($c->[1]);
  check("refused: $c->[0]", !defined $got, $got);
}
my $t = term('Archived', '=', '0');
for my $c (
  [ 'a sort carrying SQL', { sort_field => 'Id,(SELECT 1)' } ],
  [ 'a second sort part carrying SQL', { sort_field => 'Id IS NULL, SLEEP(1)' } ],
  [ 'an empty sort part', { sort_field => 'Id,' } ],
  [ 'a limit carrying SQL', { limit => '1 UNION SELECT 1' } ],
  [ 'a negative limit', { limit => '-1' } ],
) {
  my $got = sql($t, %{$c->[1]});
  check("refused: $c->[0]", !defined $got, $got);
}
for my $c (
  [ 'no sort', { sort_field => '' }, qr/\)$/ ],
  [ 'a sort with its own direction', { sort_field => 'Id IS NOT NULL DESC, Id' }, qr/ORDER BY E\.Id IS NOT NULL DESC, E\.Id DESC$/ ],
  [ 'a sort by length', { sort_field => 'Secs', sort_asc => 1 }, qr/ORDER BY E\.Length ASC$/ ],
  [ 'a plain sort', { sort_field => 'StartDateTime', sort_asc => 1 }, qr/ORDER BY E\.StartDateTime ASC$/ ],
  [ 'a sort with IS NULL', { sort_field => 'EndDateTime IS NULL, EndDateTime' }, qr/ORDER BY E\.EndDateTime IS NULL, E\.EndDateTime DESC$/ ],
  [ 'a limit', { limit => '100' }, qr/LIMIT 0,100$/ ],
  [ 'a numeric limit', { limit => 100 }, qr/LIMIT 0,100$/ ],
  [ 'no limit', { limit => '' }, qr/\)$/ ],
) {
  my $got = sql($t, %{$c->[1]});
  check("kept: $c->[0]", scalar(defined $got and $got =~ $c->[2]), $got);
}

exit($failures ? 1 : 0);
