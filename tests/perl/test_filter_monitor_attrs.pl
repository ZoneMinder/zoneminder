#!/usr/bin/perl
#
# ZoneMinder::Filter's Sql() must map a Monitor* term only to the Monitors columns a
# filter may test. The suffix used to be taken as the column name, so a saved term on
# MonitorPass, MonitorPath or MonitorONVIF_Password compared camera credentials: a filter
# runs with no per-monitor restriction, and its actions told the owner whether a guess
# matched. The web side (FilterTerm.php) knows MonitorName, MonitorServerId and MonitorId.
#
# The real ZoneMinder::Filter is loaded from the source tree (its ZoneMinder::Config,
# Logger and Database come from the installed tree), with a stub database handle and
# the module's logging captured.
#
# Run as: perl tests/perl/test_filter_monitor_attrs.pl
#
use strict;
use warnings;
no warnings 'once';
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

my $failures = 0;
my $passes = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '') eq (defined $want ? $want : '')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print '  got:  '.(defined $got ? $got : '(undef)')."\n";
    print '  want: '.(defined $want ? $want : '(undef)')."\n";
  }
}

package FakeSth;
sub execute { 1 } sub fetchrow_hashref { undef } sub fetchall_arrayref { [] } sub finish { 1 } sub errstr { '' }
package FakeDbh;
sub quote { my ($self, $v) = @_; return defined $v ? "'$v'" : 'NULL'; }
sub selectrow_hashref { undef } sub selectall_arrayref { [] } sub errstr { '' }
sub prepare { bless {}, 'FakeSth' } sub prepare_cached { bless {}, 'FakeSth' }
package main;

require ZoneMinder::Filter;
$ZoneMinder::Database::dbh = bless {}, 'FakeDbh';
my @errors;
{
  no warnings 'redefine';
  *ZoneMinder::Filter::Error = sub { push @errors, $_[0]; };
  *ZoneMinder::Filter::Warning = sub {};
  *ZoneMinder::Filter::Debug = sub {};
}

sub sql_for {
  my ($attr, $val) = @_;
  @errors = ();
  my $f = bless {
    Id => 7, Name => 'test', Query_json => '{"terms":[{"attr":"'.$attr.'","op":"=","val":"'.$val.'"}]}',
  }, 'ZoneMinder::Filter';
  return $f->Sql();
}

my $sql = sql_for('MonitorName', 'front');
check('MonitorName maps to M.Name', (defined $sql and $sql =~ /M\.Name = 'front'/) ? 1 : 0, 1);
check('MonitorName joins Monitors', ($sql =~ /INNER JOIN Monitors as M/) ? 1 : 0, 1);
check('no error for MonitorName', scalar @errors, 0);

$sql = sql_for('MonitorId', '3');
check('MonitorId maps to M.Id', (defined $sql and $sql =~ /M\.Id = 3\b/) ? 1 : 0, 1);
$sql = sql_for('Monitor', '3');
check('Monitor maps to M.Id', (defined $sql and $sql =~ /M\.Id = 3\b/) ? 1 : 0, 1);
$sql = sql_for('MonitorServerId', '1');
check('MonitorServerId maps to M.ServerId', (defined $sql and $sql =~ /M\.ServerId = '?1'?/) ? 1 : 0, 1);

foreach my $attr (qw(MonitorPass MonitorPath MonitorUser MonitorNotes)) {
  $sql = sql_for($attr, 'x');
  check("$attr gives no SQL", defined $sql ? $sql : '', '');
  check("$attr is refused with an error", scalar(grep { /Invalid monitor attr '$attr'/ } @errors), 1);
}
# The underscore already fails the attr character check; either way no SQL.
$sql = sql_for('MonitorONVIF_Password', 'x');
check('MonitorONVIF_Password gives no SQL', defined $sql ? $sql : '', '');
check('MonitorONVIF_Password is refused with an error', scalar(grep { /MonitorONVIF_Password/ } @errors), 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
