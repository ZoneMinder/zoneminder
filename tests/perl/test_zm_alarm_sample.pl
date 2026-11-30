#!/usr/bin/perl
#
# utils/zm-alarm.pl is the sample alarm watcher the FAQ points to. It has to
# compile without modules ZoneMinder does not depend on, pick its monitors with
# the Capturing column that the Monitors form maintains, and bind the server id
# its query asks for. A monitor with Analysing None still alarms (triggers,
# ONVIF, Amcrest and audio score it), so it stays in the list. It runs here against stand-ins for the
# ZoneMinder module and an SQLite copy of the Monitors table.
# Set ZM_ALARM_SCRIPT to test another copy of the script.
#
# Run as: perl tests/perl/test_zm_alarm_sample.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

if ( !eval { require DBD::SQLite; 1 } ) {
  print "skipped - DBD::SQLite is not installed\n";
  exit 0;
}

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if (defined($got) && $got eq $want) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name (got ".(defined $got ? "'$got'" : 'undef').", want '$want')\n"; }
}

my $script = $ENV{ZM_ALARM_SCRIPT} || "$FindBin::Bin/../../utils/zm-alarm.pl";
my $create = "$FindBin::Bin/../../db/zm_create.sql.in";

# The column names of Monitors as the schema defines them
open(my $cfh, '<', $create) or die "Can't read $create: $!";
my @columns;
my $in_table = 0;
while ( my $line = <$cfh> ) {
  if ( $line =~ /^CREATE TABLE `Monitors` \(/ ) { $in_table = 1; next; }
  last if $in_table and $line =~ /^\)/;
  push @columns, $1 if $in_table and $line =~ /^\s+`(\w+)`\s/;
}
close($cfh);
die "No Monitors columns found in $create\n" if !grep { $_ eq 'Analysing' } @columns;

my $dir = tempdir(CLEANUP => 1);
my $db = "$dir/zm.sqlite";
{
  my $dbh = DBI->connect("dbi:SQLite:dbname=$db", '', '', { RaiseError => 1 });
  $dbh->do('CREATE TABLE Monitors ('.join(',', map { "`$_`" } @columns).')');
  my $insert = $dbh->prepare('INSERT INTO Monitors (Id, Name, Capturing, Analysing, ServerId) VALUES (?,?,?,?,?)');
  # Id, Name, Capturing, Analysing, ServerId
  $insert->execute(@$_) for (
    [1, 'Front', 'Always', 'Always', 1],
    [2, 'Nodect', 'Always', 'None', 1],   # a migrated Nodect row: Always, None
    [3, 'Off', 'None', 'Always', 1],      # capturing off
    [4, 'Garage', 'Ondemand', 'Always', 2],
    [5, 'Shed', 'Always', 'None', 2],
  );
  $dbh->disconnect;
}

# A stand-in ZoneMinder module and a sleep that ends the run after one pass
mkdir("$dir/lib");
open(my $mfh, '>', "$dir/lib/ZoneMinder.pm") or die $!;
print $mfh <<'PM';
package ZoneMinder;
use strict;
use DBI;
BEGIN { *CORE::GLOBAL::sleep = sub { exit 0 }; }
our %Config = ( ZM_SERVER_ID => $ENV{TEST_SERVER_ID} );
our @EXPORT = qw(%Config zmDbConnect zmMemVerify zmMemInvalidate zmGetMonitorState);
use parent 'Exporter';
sub zmDbConnect { return DBI->connect("dbi:SQLite:dbname=$ENV{TEST_DB}", '', '', { RaiseError => 0, PrintError => 0 }); }
sub zmMemVerify { return 1; }
sub zmMemInvalidate { }
sub zmGetMonitorState { return $_[0]{Id} % 4; }
1;
PM
close($mfh);

sub run_script {
  my $server_id = shift;
  local $ENV{TEST_DB} = $db;
  local $ENV{TEST_SERVER_ID} = $server_id;
  my $out = `'$^X' -I'$dir/lib' '$script' 2>'$dir/stderr'`;
  my $err = do { open(my $e, '<', "$dir/stderr"); local $/; <$e> };
  return ($out, $err);
}

sub summary {
  my $out = shift;
  return join(',', map { /- (\w+):\t (\w+)!$/ ? "$1=$2" : () } split(/\n/, $out));
}

my ($out, $err) = run_script(undef);
check('compiles and runs', $err, '');
check('watches every monitor that captures, whatever Analysing is', summary($out), 'Front=Prealarm,Nodect=Alarm,Garage=Idle,Shed=Prealarm');

($out, $err) = run_script(2);
check('with a server id: runs without a bind error', $err, '');
check('with a server id: only that server\'s monitors', summary($out), 'Garage=Idle,Shed=Prealarm');

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
