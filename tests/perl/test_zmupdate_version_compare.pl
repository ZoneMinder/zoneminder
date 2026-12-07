#!/usr/bin/perl
# Runs scripts/zmupdate.pl.in against stubbed ZoneMinder modules, a fake DBI
# handle that only records SQL, and a fake mysql that only logs what it is
# given. No real database or mysql binary is touched.
#
# The version checks that order the database against fixed release numbers must
# compare numbered fields, not text: with a lexical compare "1.100.0" sorts
# below "1.26.0", so a database from a future 1.100 release is treated as older
# than 1.26 and every already-applied migration is replayed. These tests pin
# the behaviour for a three-digit minor.
#
# Set ZMUPDATE_SRC to test a different copy of the script.
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $scratch = '/tmp/hms-tests';
make_path($scratch);
my $dir = tempdir('hms-zmupdate-version-XXXXXX', DIR => $scratch, CLEANUP => 1);

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

sub write_file {
  my ($path, $content) = @_;
  open(my $fh, '>', $path) or die "Can't write $path: $!";
  print $fh $content;
  close($fh);
}

sub read_file {
  my ($path) = @_;
  open(my $fh, '<', $path) or return '';
  local $/;
  my $c = <$fh>;
  close($fh);
  return $c;
}

make_path("$dir/lib/ZoneMinder", "$dir/lib/LWP", "$dir/lib/Crypt/Eksblowfish", "$dir/bin", "$dir/web", "$dir/db");
my $user = getpwuid($<);

write_file("$dir/lib/DBI.pm", "package DBI;\n1;\n");
write_file("$dir/lib/LWP/UserAgent.pm", "package LWP::UserAgent;\n1;\n");
write_file("$dir/lib/Crypt/Eksblowfish/Bcrypt.pm", "package Crypt::Eksblowfish::Bcrypt;\n1;\n");
write_file("$dir/lib/ZoneMinder/Base.pm", <<'EOM');
package ZoneMinder::Base;
sub import {
  no strict 'refs';
  my $caller = caller();
  my $v = $ENV{TEST_ZM_VERSION};
  *{$caller.'::ZM_VERSION'} = sub () { $v };
}
1;
EOM
write_file("$dir/lib/ZoneMinder/Config.pm", <<EOM);
package ZoneMinder::Config;
our %Config = (
  ZM_WEB_USER => '$user', ZM_DB_USER => 'zmuser', ZM_DB_PASS => 'pw', ZM_DB_NAME => 'zm',
  ZM_DB_HOST => 'localhost', ZM_PATH_WEB => '$dir/web', ZM_PATH_DATA => '$dir',
  ZM_DIR_EVENTS => 'custom_events', ZM_DIR_IMAGES => 'images', ZM_DIR_SOUNDS => 'sounds',
  ZM_PATH_MAP => '/dev/shm', ZM_PATH_ARP => '',
  ZM_DYN_DB_VERSION => \$ENV{TEST_DB_VERSION},
);
sub import {
  no strict 'refs';
  my \$caller = caller();
  *{\$caller.'::Config'} = \\%Config;
}
require ZoneMinder::Database;
ZoneMinder::Database::zmDbConnect();
sub syncConfigFlags { return 0; }
sub loadConfigFromDB { return 1; }
sub saveConfigToDB { return 1; }
1;
EOM
write_file("$dir/lib/ZoneMinder/Logger.pm", <<'EOM');
package ZoneMinder::Logger;
sub import {
  no strict 'refs';
  my $caller = caller();
  *{$caller.'::'.$_} = sub { 1 } for qw(logInit logSetSignal Debug Info Warning Error logDebugging);
  *{$caller.'::DEBUG'} = sub () { 1 };
  *{$caller.'::NOLOG'} = sub () { 0 };
  *{$caller.'::Fatal'} = sub { die "FATAL: @_\n" };
}
1;
EOM
write_file("$dir/lib/ZoneMinder/General.pm", <<EOM);
package ZoneMinder::General;
sub import {
  no strict 'refs';
  my \$caller = caller();
  *{\$caller.'::systemStatus'} = sub { 'stopped' };
  *{\$caller.'::packageControl'} = sub { 1 };
  *{\$caller.'::makePath'} = sub { 1 };
  *{\$caller.'::jsonEncode'} = sub { '{}' };
  *{\$caller.'::findDbCommand'} = sub { '$dir/bin/mysql' };
}
1;
EOM
write_file("$dir/lib/ZoneMinder/Database.pm", <<'EOM');
package ZoneMinder::Database;
package FakeSth;
sub execute { my $s = shift; open(my $fh, '>>', ($ENV{TEST_SQL_LOG} =~ m{^(.*)$})[0]); print $fh "EXEC $s->{sql} | @_\n"; close $fh; return 1; }
sub fetchrow_hashref { return undef; }
sub fetchrow { return undef; }
sub finish { 1 }
sub errstr { '' }
package FakeDbh;
sub prepare_cached {
  my ($s, $sql) = @_;
  open(my $fh, '>>', ($ENV{TEST_SQL_LOG} =~ m{^(.*)$})[0]);
  print $fh "PREPARE $sql\n";
  close $fh;
  # The pre-1.26 path inspects this to decide which columns to add.
  return bless({sql => $sql, NAME => []}, 'FakeSth');
}
sub do { 1 }
sub errstr { '' }
package ZoneMinder::Database;
our $dbh;
sub zmDbConnect {
  my $force = shift;
  undef $dbh if $force;
  if (!$dbh) {
    $dbh = bless({}, 'FakeDbh');
  }
  return $dbh;
}
sub import {
  no strict 'refs';
  my $caller = caller();
  *{$caller.'::zmDbConnect'} = \&zmDbConnect;
  *{$caller.'::zmDbHostAndPort'} = sub { return split(/:/, $_[0] // '', 2); };
  *{$caller.'::zmDbDisconnect'} = sub { 1 };
  *{$caller.'::zmDbDo'} = sub { 1 };
}
1;
EOM
write_file("$dir/bin/mysql", "#!/bin/sh\necho \"MYSQL \$*\" >> $dir/mysql.log\ncat >> $dir/mysql.log\n");
chmod 0755, "$dir/bin/mysql";

my $src_path = $ENV{ZMUPDATE_SRC} || "$FindBin::Bin/../../scripts/zmupdate.pl.in";
my $source = read_file($src_path);
die "Can't read $src_path\n" if !$source;
$source =~ s/\@PERL_EXECUTABLE\@/$^X/g;
$source =~ s/\@EXTRA_PERL_LIB\@//g;
$source =~ s/\@ZM_SCRIPT_PATH\@/\/usr\/bin:\/bin/g;
$source =~ s/\@ZM_TMPDIR\@/$dir/g;
$source =~ s/\@ZM_CONFIG_SUBDIR\@/$dir/g;
$source =~ s/\@ZM_WEB_GROUP\@/root/g;
$source =~ s/\@ZM_[A-Z_]+\@/x/g;
write_file("$dir/zmupdate.pl", $source);

sub run_zmupdate {
  my ($args, $stdin, %env) = @_;
  unlink("$dir/sql.log", "$dir/mysql.log");
  write_file("$dir/in.txt", $stdin);
  local $ENV{TEST_SQL_LOG} = "$dir/sql.log";
  local @ENV{keys %env} = values %env;
  my $out = qx(timeout 10 $^X -T -I$dir/lib $dir/zmupdate.pl $args <$dir/in.txt 2>&1);
  return ($out, $? >> 8);
}

# A database from a future 1.100 release is newer than 1.26, so the
# already-applied 1.27.0 and 1.31.17 migrations must not run again.
# Only the migration at 1.100.0 itself is due.
write_file("$dir/db/zm_update-1.27.0.sql", "-- patch 1.27.0\n");
write_file("$dir/db/zm_update-1.31.17.sql", "-- patch 1.31.17\n");
write_file("$dir/db/zm_update-1.100.0.sql", "-- patch 1.100.0\n");
my ($out, $status) = run_zmupdate("--nointeractive -v 1.100.0 -d $dir/db", '',
  TEST_ZM_VERSION => '1.100.0', TEST_DB_VERSION => '1.100.0');
my $mysql_log = read_file("$dir/mysql.log");
my @applied = ($mysql_log =~ /^-- patch (\S+)/mg);
check('a 1.100 database does not replay migrations already applied before it',
  join(' ', @applied), '1.100.0');
check('upgrade from a 1.100 database exits 0', $status, 0);

# The same upgrade still applies the migration that is actually due, so the
# check above is not just "nothing ran".
check('the due 1.100.0 migration was applied',
  (grep { $_ eq '1.100.0' } @applied) ? 'applied' : 'not applied', 'applied');

# -f on a 1.100 build with an old database must still save the custom Paths
# values before the Config rows are purged. A lexical ZM_VERSION ge '1.31.0'
# is false for 1.100.0, which used to skip this migration entirely.
my $custom_conf = "$dir/zmcustom.conf";
unlink($custom_conf);
($out, $status) = run_zmupdate('--nointeractive -f', '',
  TEST_ZM_VERSION => '1.100.0', TEST_DB_VERSION => '1.30.5');
check('a 1.100 build still migrates custom paths for an old database',
  -e $custom_conf ? 'written' : 'missing', 'written');
check('the migrated custom event path is saved',
  read_file($custom_conf) =~ /^ZM_DIR_EVENTS=custom_events$/m ? 'saved' : 'not saved', 'saved');
check('freshen with custom paths exits 0', $status, 0);

# A database already past 1.31.1 must not have its paths migrated, even when
# its three-digit minor makes "1.100.0" sort below "1.31.1" as text.
unlink($custom_conf);
($out, $status) = run_zmupdate('--nointeractive -f', '',
  TEST_ZM_VERSION => '1.37.5', TEST_DB_VERSION => '1.100.0');
check('a 1.100 database is not treated as older than 1.31.1',
  -e $custom_conf ? 'written' : 'missing', 'missing');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
