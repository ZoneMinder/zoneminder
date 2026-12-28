#!/usr/bin/perl
#
# ZoneMinder::Filter::Sql: a sort_field whose last part names its own direction
# ("Id DESC") is valid for the web UI, and zmfilter used to append the filter's
# own direction after it, giving "ORDER BY E.Id DESC ASC", which the database
# rejects, so the filter never ran.
#
# ZoneMinder::Filter needs DBI and zm.conf to load, so the ORDER BY / LIMIT
# block is extracted from the module text and evaluated with the same inputs.
# ZM_TEST_ROOT selects the source tree (default: this repo).
use strict;
use warnings;
use FindBin;

my $root = $ENV{ZM_TEST_ROOT} || "$FindBin::Bin/../..";
my $file = "$root/scripts/ZoneMinder/lib/ZoneMinder/Filter.pm";
open(my $fh, '<', $file) or die "Cannot open $file: $!";
my $src = do { local $/; <$fh> };
close $fh;

my ($block) = $src =~ /^(\s*my \$sort_column = '';.*?\$sql \.= ' LIMIT 0,'\.\$filter_expr->\{limit\};\s*\})/ms
  or die "Could not extract sort/limit block from $file";

my $code = <<"CODE";
sub build_sql {
  my (\$filter_expr) = \@_;
  my \$sql = 'SELECT E.Id FROM Events AS E';
$block
  return \$sql;
}
1;
CODE
eval $code or die "eval failed: $@\n$code";

my $failures = 0;
sub check {
  my ($name, $want, $got) = @_;
  my $ok = defined($want) ? (defined($got) && $got eq $want) : !defined($got);
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  print '  want: '.(defined($want) ? $want : 'undef')."\n  got:  ".(defined($got) ? $got : 'undef')."\n" if !$ok;
  $failures++ if !$ok;
}

sub order_by {
  my ($sort_field, $sort_asc) = @_;
  my $sql = build_sql({sort_field => $sort_field, sort_asc => $sort_asc, limit => 0});
  my ($order) = $sql =~ /(ORDER BY.*)$/;
  return $order;
}

# The part names its direction: it is kept, and nothing is added after it.
check('last part DESC with sort_asc 1', 'ORDER BY E.Id DESC', order_by('Id DESC', 1));
check('last part DESC with sort_asc 0', 'ORDER BY E.Id DESC', order_by('Id DESC', 0));
check('last part ASC with sort_asc 0', 'ORDER BY E.StartDateTime ASC', order_by('StartDateTime ASC', 0));
check('direction in lower case', 'ORDER BY E.Name desc', order_by('Name desc', 1));
check('IS NOT NULL then direction', 'ORDER BY E.EndDateTime IS NOT NULL DESC', order_by('EndDateTime IS NOT NULL DESC', 1));
check('mapped column keeps its direction', 'ORDER BY M.Name DESC', order_by('MonitorName DESC', 1));
check('only the last part names a direction', 'ORDER BY E.Id, E.Name DESC', order_by('Id, Name DESC', 1));
check('every part names a direction', 'ORDER BY E.Id DESC, E.Name ASC', order_by('Id DESC, Name ASC', 0));

# Without a direction on the last part the filter's own direction is still used.
check('plain column, ascending', 'ORDER BY E.StartDateTime ASC', order_by('StartDateTime', 1));
check('plain column, descending', 'ORDER BY E.Notes DESC', order_by('Notes', 0));
check('named column, ascending', 'ORDER BY E.Id ASC', order_by('Id', 1));
check('earlier part names a direction', 'ORDER BY E.StartDateTime DESC, E.Id ASC', order_by('StartDateTime DESC, Id', 1));
check('IS NOT NULL idiom', 'ORDER BY E.EndDateTime IS NOT NULL, E.EndDateTime DESC', order_by('EndDateTime IS NOT NULL, EndDateTime', 0));

# An invalid part still drops the whole ORDER BY.
check('invalid part', undef, order_by('Id DESC; DROP TABLE Events', 1));

exit($failures ? 1 : 0);
