#!/usr/bin/perl
#
# zmfilter.pl builds its SQL from the filter as the web page stored it, so every part that
# goes into the statement as written has to be checked here.
#
# Run: perl tests/perl/test_filter_stored_query.pl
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
sub term { return { attr => $_[0], op => $_[1], val => $_[2] }; }

# A Monitor term may only test the monitor's id, name and server. Any other column, such as
# the camera's password, could be guessed from which events the filter matched.
for my $c (
  [ 'MonitorId', '1', 'M.Id = 1' ],
  [ 'Monitor', '1', 'M.Id = 1' ],
  [ 'MonitorName', 'Front', "M.Name = 'Front'" ],
  [ 'MonitorServerId', '2', "M.ServerId = '2'" ],
) {
  my $got = sql(term($c->[0], '=', $c->[1]));
  check("$c->[0] is allowed", (defined $got and index($got, $c->[2]) > 0), $got);
}
for my $attr (qw(MonitorPass MonitorUser MonitorPath MonitorIdx), 'MonitorId) UNION SELECT 1 -- ') {
  my $got = sql(term($attr, 'LIKE', 'a%'));
  check("refused: $attr", !defined $got, $got);
}

# The sort takes what Filter::isValidSortExpression() in web/includes/Filter.php takes. A bad
# sort or limit refuses the filter: running it without them would act on other events.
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
  [ 'no sort and no limit', { sort_field => '', limit => '' }, qr/\)$/ ],
  [ 'a plain sort', { sort_field => 'StartDateTime', sort_asc => 1 }, qr/ORDER BY E\.StartDateTime ASC$/ ],
  [ 'a sort by length', { sort_field => 'Secs', sort_asc => 1 }, qr/ORDER BY E\.Length ASC$/ ],
  [ 'a sort by monitor name', { sort_field => 'MonitorName' }, qr/ORDER BY M\.Name DESC$/ ],
  [ 'a sort with IS NULL', { sort_field => 'EndDateTime IS NULL, EndDateTime' }, qr/ORDER BY E\.EndDateTime IS NULL, E\.EndDateTime DESC$/ ],
  [ 'a limit', { limit => '100' }, qr/LIMIT 0,100$/ ],
  [ 'a numeric limit', { limit => 100 }, qr/LIMIT 0,100$/ ],
) {
  my $got = sql($t, %{$c->[1]});
  check("kept: $c->[0]", scalar(defined $got and $got =~ $c->[2]), $got);
}

# Every sort part must name an Events column. A later part without a table could match a
# column of the joined Monitors table and order the events by a camera's password.
for my $c (
  [ 'Archived,Pass', qr/ORDER BY E\.Archived, ?E\.Pass DESC$/ ],
  [ 'Archived, Pass IS NULL', qr/ORDER BY E\.Archived, ?E\.Pass IS NULL DESC$/ ],
  [ 'Archived,StartTime,Secs', qr/ORDER BY E\.Archived, ?E\.StartDateTime, ?E\.Length DESC$/ ],
) {
  my $got = sql(term('MonitorName', '!=', 'x'), sort_field => $c->[0]);
  check("every part is an Events column: $c->[0]", scalar(defined $got and $got =~ $c->[1]), $got);
}

exit($failures ? 1 : 0);
