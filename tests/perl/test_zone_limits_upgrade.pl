#!/usr/bin/perl
# Upgrades 1.38 zones with zm_update-1.39.2.sql and zm_update-1.39.3.sql and checks
# that every limit still means the same number of pixels. 1.39.3 used to convert only
# limits above 100, so a limit of 50 pixels became 50% of the zone. refs #9279
#
# The conversion is a stored procedure, so this needs a real server. It starts a
# private mysqld or mariadbd in a temporary directory, with a socket and no network
# port, and never connects to an installed database. Without a server binary it skips,
# except in CI, where that is a failure: a skip there would go unnoticed.
#
# Set ZM_DB_DIR to test the update files in another directory.
#
# Run as: perl tests/perl/test_zone_limits_upgrade.pl
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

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

sub find_binary {
  foreach my $name (@_) {
    foreach my $path (split(/:/, $ENV{PATH}), '/usr/sbin', '/usr/libexec', '/usr/local/sbin') {
      return "$path/$name" if -x "$path/$name" and ! -d _;
    }
  }
  return;
}

my $db_dir = $ENV{ZM_DB_DIR} || "$FindBin::Bin/../../db";
my $server = find_binary('mariadbd', 'mysqld');
my $client = find_binary('mariadb', 'mysql');
if (!$server or !$client) {
  print "No mysqld or mariadbd and client found, ".($ENV{CI} ? "but CI must run this test\n" : "skipping\n");
  exit($ENV{CI} ? 1 : 0);
}

my $dir = tempdir('zmlimXXXXXX', TMPDIR => 1, CLEANUP => 1);
my $server_pid;
my $test_pid = $$;
END {
  if ($server_pid and $$ == $test_pid) {
    my $status = $?;
    kill('TERM', $server_pid);
    waitpid($server_pid, 0);
    $? = $status;
  }
}

sub start_server {
  my @user = $> == 0 ? ('--user='.getpwuid(0)) : ();
  my $installer = find_binary('mariadb-install-db');
  my $is_maria = `"$server" --no-defaults --version 2>&1` =~ /mariadb/i;
  my @init = $is_maria
    ? ($installer || 'mariadb-install-db', '--no-defaults', "--datadir=$dir/data",
      '--auth-root-authentication-method=normal', '--skip-test-db', @user)
    : ($server, '--no-defaults', '--initialize-insecure', "--datadir=$dir/data", @user);
  my $pid = fork();
  die "Can't fork: $!" if !defined($pid);
  if (!$pid) {
    open(STDOUT, '>', "$dir/init.log");
    open(STDERR, '>&', \*STDOUT);
    exec(@init) or exit(127);
  }
  waitpid($pid, 0);
  die "Can't create a database directory:\n".`cat "$dir/init.log"` if $?;

  $server_pid = fork();
  die "Can't fork: $!" if !defined($server_pid);
  if (!$server_pid) {
    open(STDOUT, '>', "$dir/server.log");
    open(STDERR, '>&', \*STDOUT);
    # The data is thrown away, so don't wait for the disk
    exec($server, '--no-defaults', "--datadir=$dir/data", "--socket=$dir/s", "--pid-file=$dir/pid",
      '--skip-networking', '--skip-log-bin', '--innodb-flush-log-at-trx-commit=0',
      ($is_maria ? () : '--mysqlx=OFF'), @user) or exit(127);
  }
  for (1..300) {
    return if system("\"$client\" --no-defaults -uroot -S\"$dir/s\" -e 'SELECT 1' >/dev/null 2>&1") == 0;
    last if waitpid($server_pid, 1) == $server_pid; # WNOHANG
    select(undef, undef, undef, 0.2);
  }
  die "The database server did not start:\n".`cat "$dir/server.log"`;
}

# Feed SQL to the command line client, as zmupdate.pl does. Returns the rows.
sub run_sql {
  my ($sql, $db) = @_;
  open(my $fh, '>', "$dir/in.sql") or die "Can't write $dir/in.sql: $!";
  print $fh $sql;
  close($fh);
  return run_file("$dir/in.sql", $db);
}

sub run_file {
  my ($file, $db) = @_;
  $db = 'zmtest' if !defined($db);
  my $out = `"$client" --no-defaults -uroot -S"$dir/s" -N -B $db < "$file" 2>&1`;
  die "$file failed: $out" if $?;
  return $out;
}

# The tables the two files touch, with the columns they use as 1.38.6 declares them
sub create_1_38 {
  my $limits = join(', ', map { "`$_` int(10) unsigned default NULL" }
    qw(MinAlarmPixels MaxAlarmPixels MinFilterPixels MaxFilterPixels MinBlobPixels MaxBlobPixels));
  run_sql(<<"EOS", '');
DROP DATABASE IF EXISTS zmtest;
CREATE DATABASE zmtest;
USE zmtest;
CREATE TABLE Users (`Id` int(10) unsigned NOT NULL auto_increment, PRIMARY KEY (`Id`)) ENGINE=InnoDB;
CREATE TABLE Monitors (`Id` int(10) unsigned NOT NULL auto_increment,
  `Width` smallint(5) unsigned NOT NULL default '0', `Height` smallint(5) unsigned NOT NULL default '0',
  `Orientation` enum('ROTATE_0','ROTATE_90','ROTATE_180','ROTATE_270','FLIP_HORI','FLIP_VERT') NOT NULL default 'ROTATE_0',
  PRIMARY KEY (`Id`)) ENGINE=InnoDB;
CREATE TABLE Zones (`Id` int(10) unsigned NOT NULL auto_increment, `MonitorId` int(10) unsigned NOT NULL default '0',
  `Units` enum('Pixels','Percent') NOT NULL default 'Pixels', `Coords` tinytext NOT NULL,
  `Area` int(10) unsigned NOT NULL default '0', $limits, PRIMARY KEY (`Id`)) ENGINE=InnoDB;
CREATE TABLE ZonePresets (`Id` int(10) unsigned NOT NULL auto_increment, $limits, PRIMARY KEY (`Id`)) ENGINE=InnoDB;
INSERT INTO Monitors (Id, Width, Height) VALUES (1, 1920, 1080), (2, 640, 360), (3, 3840, 2160), (4, 0, 0), (5, 352, 240);
INSERT INTO Monitors VALUES (6, 640, 360, 'ROTATE_90'), (7, 640, 360, 'ROTATE_270'), (8, 640, 360, 'ROTATE_180');
EOS
}

sub add_zone {
  my ($id, $monitor, $coords, @limits) = @_;
  run_sql("INSERT INTO Zones VALUES ($id, $monitor, 'Pixels', '$coords', 0, ".join(', ', map { defined($_) ? $_ : 'NULL' } @limits).')');
}

sub limits {
  my ($id) = @_;
  my $row = run_sql("SELECT MinAlarmPixels, MaxAlarmPixels, MinFilterPixels, MaxFilterPixels, MinBlobPixels, MaxBlobPixels FROM Zones WHERE Id=$id");
  chomp($row);
  return join(' ', split(/\t/, $row));
}

sub zones { return run_sql('SELECT * FROM Zones ORDER BY Id'); }

sub upgrade { run_file("$db_dir/zm_update-1.39.$_.sql") foreach @_; }

start_server();
print 'Using '.run_sql('SELECT VERSION()', '');

my $fhd = '0,0 1919,0 1919,1079 0,1079';
my $small = '0,0 639,0 639,359 0,359';
my $uhd = '0,0 3839,0 3839,2159 0,2159';
my $box = '100,100 199,100 199,199 100,199';
my $triangle = '100,50 500,50 100,300';

# What a limit is as a percentage of the zone. The area is the number of pixels zmc's
# Zone::RasterArea gives, because that is what it multiplies the percentage by. 0 means
# no limit, so a limit that was set stays at 0.01 or more.
my @cases = (
  # name, monitor, coords, area, limits
  ['limits above and below 100 in one zone', 1, $fhd, 2073600, 5000, 1500000, 2000, 1400000, 50, undef],
  ['every limit below 100', 2, $small, 230400, 90, undef, 75, undef, 40, undef],
  ['limits of exactly 100 and 101', 2, $small, 230400, 101, undef, 100, undef, 100, undef],
  ['limits below 0.01% stay set', 1, $fhd, 2073600, 150, undef, 103, undef, 20, undef],
  ['limits below 0.01% of a 4K zone stay set', 3, $uhd, 8294400, 20000, undef, 400, undef, 300, undef],
  ['NULL and 0 stay as they are', 1, $fhd, 2073600, 5000, 0, 0, undef, undef, 0],
  ['maximums below 100', 2, $small, 230400, 60, 100, 50, 90, 40, 80],
  ['a small zone', 2, $box, 10000, 90, 9000, 70, 2000, 50, 100],
  # On slanted edges the SQL is within 0.2% of the area zmc counts
  ['a triangle', 2, $triangle, 50551, 1000, undef, 100, undef, 50, undef],
  ['the 1.38 default zone on a 352x240 camera', 5, '0,0 351,0 351,239 0,239', 84480, 42, 63360, 42, 63360, 42, undef],
  ['the full frame of a monitor rotated 90 degrees', 6, '0,0 359,0 359,639 0,639', 230400, 2300, undef, 1000, undef, 50, undef],
  ['a limit larger than the zone', 2, $box, 10000, 90, 20000, 70, undef, 50, undef],
);

sub expected {
  my ($area, @limits) = @_;
  return join(' ', map {
    my $pct = defined($_) ? $_ * 100 / $area : undef;
    !defined($pct) ? 'NULL' : $pct == 0 ? '0.00' : $pct > 100 ? '100.00' : $pct < 0.01 ? '0.01' : sprintf('%.2f', $pct)
  } @limits);
}

# From 1.36 or 1.38: both files run
create_1_38();
my $id = 0;
foreach my $case (@cases) {
  my ($name, $monitor, $coords, $area, @limits) = @$case;
  add_zone(++$id, $monitor, $coords, @limits);
}
add_zone(50, 4, $small, 90, undef, 75, undef, 40, undef);
upgrade(2, 3);
$id = 0;
foreach my $case (@cases) {
  my ($name, $monitor, $coords, $area, @limits) = @$case;
  check($name, limits(++$id), expected($area, @limits));
}
my $coords = run_sql('SELECT Coords FROM Zones WHERE Id=8');
chomp($coords);
check('Coords become percentages', $coords, '15.63,27.78 31.09,27.78 31.09,55.28 15.63,55.28');
# zmc reads pixel limits on a zone that still has pixel Coords
check('a zone whose monitor has no size keeps pixels in both',
  run_sql('SELECT Coords FROM Zones WHERE Id=50').limits(50), "$small\n90.00 NULL 75.00 NULL 40.00 NULL");

# Width and Height are what the camera sends. The zone is drawn on the rotated picture.
run_sql(<<'EOS');
INSERT INTO Zones (Id, MonitorId, Coords, Area) VALUES (60, 6, '0,0 359,0 359,639 0,639', 230400),
  (61, 7, '36,64 180,64 180,320 36,320', 0), (62, 8, '64,36 320,36 320,180 64,180', 0);
EOS
upgrade(2, 3);
sub coords { my $c = run_sql("SELECT Coords FROM Zones WHERE Id=$_[0]"); chomp($c); return $c; }
check('Coords on a monitor rotated 90 degrees', coords(60), '0.00,0.00 99.72,0.00 99.72,99.84 0.00,99.84');
check('Coords on a monitor rotated 270 degrees', coords(61), '10.00,10.00 50.00,10.00 50.00,50.00 10.00,50.00');
check('Coords on a monitor rotated 180 degrees', coords(62), '10.00,10.00 50.00,10.00 50.00,50.00 10.00,50.00');

my $before = zones();
upgrade(2, 3);
check('a second run of both changes nothing', zones(), $before);
upgrade(3);
check('a second run of 1.39.3 changes nothing', zones(), $before);

# Zones a 1.39 development build saved, with DECIMAL columns: 50 is 50%
run_sql(<<'EOS');
DELETE FROM Zones;
INSERT INTO Zones VALUES (1, 1, 'Percent', '0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00', 10000, 50, 100, 20.5, 75, 0.35, NULL);
EOS
$before = zones();
upgrade(2, 3);
check('percentages are not converted again', zones(), $before);

# More points than fit in 255 bytes, on a database already converted
my $many = join(' ', map { sprintf('%.2f,10.00', $_ * 3) } 1..30).' 50.00,90.00';
run_sql("DELETE FROM Zones; INSERT INTO Zones VALUES (1, 1, 'Percent', '$many', 10000, 50, NULL, 20, NULL, 10, NULL)");
$before = zones();
upgrade(2, 3);
check('a percentage zone with many points is not touched', zones(), $before);

# Stopped between the two files: Coords are percentages, but the columns are still
# integers, and nothing ever stored a percentage in those.
create_1_38();
run_sql("ALTER TABLE Zones MODIFY `Coords` text NOT NULL; INSERT INTO Zones VALUES (1, 2, 'Percent', '0.00,0.00 99.84,0.00 99.84,99.72 0.00,99.72', 10000, 2300, NULL, 100, NULL, 50, NULL)");
upgrade(2, 3);
check('percentage Coords with integer limit columns', limits(1), expected(230400, 2300, undef, 100, undef, 50, undef));

# A pixel count 1.39.3 finds on a zone it can't have been converted for
run_sql("DELETE FROM Zones; INSERT INTO Zones VALUES (1, 1, 'Percent', '0.00,0.00 100.00,0.00 100.00,100.00 0.00,100.00', 10000, 5000, NULL, 103, NULL, 50, NULL)");
upgrade(3);
check('1.39.3 does not round a limit above 100 to 0', limits(1), '0.24 NULL 0.01 NULL 50.00 NULL');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
