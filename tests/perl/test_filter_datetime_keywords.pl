#!/usr/bin/perl
#
# ZoneMinder::Filter::Sql must accept the CURDATE() and NOW() keywords for
# DateTime, StartDateTime, EndDateTime and CurrentDateTime filter values, the
# same way web/includes/FilterTerm.php does. Date::Manip cannot parse them, so
# before this zmfilter rejected the whole filter.
#
use strict;
use warnings;
use FindBin;

use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

BEGIN {
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Object.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  $INC{'ZoneMinder/Database.pm'} = 1;
  $INC{'ZoneMinder/Storage.pm'} = 1;
  $INC{'ZoneMinder/Server.pm'} = 1;
  $INC{'ZoneMinder/General.pm'} = 1;
  package ZoneMinder::Base;
  our $VERSION = '0';
  package ZoneMinder::Object;
  our $VERSION = '0';
  sub import { }
  package ZoneMinder::Config;
  our %Config = ();
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub INFO { 1 } sub logLevel { 0 } sub Debug { 1 } sub Info { 1 }
  sub Warning { 1 } sub Error { 1 } sub Fatal { 1 }
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = \&{$_} for qw(Debug Info Warning Error Fatal INFO);
  }
  package ZoneMinder::Database;
  our $dbh;
  sub import { }
  package ZoneMinder::Storage;
  sub new { my $c = shift; return bless {}, $c; }
  package ZoneMinder::Server;
  sub new { my $c = shift; return bless {}, $c; }
  package ZoneMinder::General;
  sub jsonDecode {
    require JSON::PP;
    return JSON::PP::decode_json($_[0]);
  }
}

require ZoneMinder::Filter;

my @errors;
{
  no warnings qw(redefine once);
  *ZoneMinder::Filter::sql_quote = sub {
    my $v = shift;
    return 'NULL' if !defined $v;
    $v =~ s/'/''/g;
    return "'$v'";
  };
  *ZoneMinder::Filter::Error = sub { push @errors, $_[0]; return 1; };
  *ZoneMinder::Filter::Warning = sub { };
  *ZoneMinder::Filter::Debug = sub { };
  *ZoneMinder::Filter::Info = sub { };
}

my $failures = 0;
sub check {
  my ($name, $ok, $detail) = @_;
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  print "  $detail\n" if !$ok and defined $detail;
  $failures++ if !$ok;
}

sub sql_for {
  my ($attr, $op, $val) = @_;
  @errors = ();
  my $f = bless {
    Id => 1,
    Name => 'test',
    Query_json => qq({"terms":[{"attr":"$attr","op":"$op","val":"$val"}]}),
  }, 'ZoneMinder::Filter';
  return $f->Sql();
}

my $sql = sql_for('DateTime', '<=', 'NOW()');
check('DateTime <= NOW() builds SQL', defined($sql) && $sql =~ /E\.StartDateTime <= NOW\(\)/,
  defined($sql) ? $sql : 'SQL was undef; errors: '.join('; ', @errors));
check('DateTime <= NOW() logs no parse error', scalar(@errors) == 0, join('; ', @errors));

$sql = sql_for('StartDateTime', '>=', 'CURDATE()');
check('StartDateTime >= CURDATE() builds SQL', defined($sql) && $sql =~ /E\.StartDateTime >= CURDATE\(\)/,
  defined($sql) ? $sql : 'SQL was undef; errors: '.join('; ', @errors));
check('StartDateTime >= CURDATE() logs no parse error', scalar(@errors) == 0, join('; ', @errors));

$sql = sql_for('EndDateTime', '<=', 'now()');
check('EndDateTime <= now() keeps the keyword', defined($sql) && $sql =~ /E\.EndDateTime <= now\(\)/,
  defined($sql) ? $sql : 'SQL was undef; errors: '.join('; ', @errors));

$sql = sql_for('DateTime', '>=', 'NOW()');
check('DateTime >= NOW() keeps the lower bound predicate',
  defined($sql) && $sql =~ /E\.EndDateTime >= NOW\(\)/ && $sql =~ /E\.StartDateTime >= DATE_SUB\(NOW\(\), INTERVAL 1 DAY\)/,
  defined($sql) ? $sql : 'SQL was undef; errors: '.join('; ', @errors));

$sql = sql_for('CurrentDateTime', '=', 'CURDATE()');
check('CurrentDateTime = CURDATE() builds SQL', defined($sql) && $sql =~ /NOW\(\) = CURDATE\(\)/,
  defined($sql) ? $sql : 'SQL was undef; errors: '.join('; ', @errors));

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
