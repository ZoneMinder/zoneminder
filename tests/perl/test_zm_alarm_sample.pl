#!/usr/bin/perl
#
# utils/zm-alarm.pl is the sample alarm watcher the FAQ points to. It has to
# compile without modules ZoneMinder does not depend on, pick its monitors with
# the Capturing column that the Monitors form maintains, and bind the server id
# its query asks for. A monitor with Analysing None still alarms (triggers,
# ONVIF, Amcrest and audio score it), so it stays in the list. The state it
# prints has to follow the STATE_* values ZoneMinder::Memory exports, which are
# the Monitor::State enum of zmc (UNKNOWN is 0, IDLE 1). It runs here against stand-ins for the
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
    [6, 'Fresh', 'Always', 'Always', 1],
    [7, 'Odd', 'Always', 'Always', 1],
    [8, 'Dead', 'Always', 'Always', 1],
  );
  $dbh->disconnect;
}

# The state values, from the module that exports them and from zmc's enum
sub slurp {
  my $file = shift;
  open(my $fh, '<', $file) or die "Can't read $file: $!";
  local $/;
  my $text = <$fh>;
  close($fh);
  return $text;
}
my $memory = slurp("$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/Memory.pm.in");
my %state = $memory =~ /^use constant (STATE_(?:UNKNOWN|IDLE|PREALARM|ALARM|ALERT))\s*=>\s*(\d+);/mg;
check('Memory.pm exports five states', scalar(keys %state), 5);
my ($enum) = slurp("$FindBin::Bin/../../src/zm_monitor.h") =~ /typedef enum \{\s*UNKNOWN = 0,(.*?)\} State;/s;
my @enum_names = ('UNKNOWN', $enum =~ /(\w+)/g);
my $enum_matches = 1;
for my $value (0 .. $#enum_names) {
  $enum_matches = 0 if ($state{"STATE_$enum_names[$value]"} // -1) != $value;
}
check('STATE_* in Memory.pm are the values of the C++ Monitor::State enum', $enum_matches && @enum_names == 5, 1);
check('IDLE is 1 and ALARM is 3', "$state{STATE_IDLE},$state{STATE_ALARM}", '1,3');

# A stand-in ZoneMinder module and a sleep that ends the run after one pass.
# TEST_STATES gives each monitor's shared_data:state by Id; "undef" is a state
# that cannot be read, which zmMemRead reports as undef.
mkdir("$dir/lib");
open(my $mfh, '>', "$dir/lib/ZoneMinder.pm") or die $!;
my $exports = join(' ', sort keys %state);
my $constants = join("\n", map { "use constant $_ => $state{$_};" } sort keys %state);
print $mfh <<"PM";
package ZoneMinder;
use strict;
use DBI;
BEGIN { *CORE::GLOBAL::sleep = sub { exit 0 }; }
our %Config = ( ZM_SERVER_ID => \$ENV{TEST_SERVER_ID} );
$constants
our \@EXPORT = qw(\%Config zmDbConnect zmMemVerify zmMemInvalidate zmGetMonitorState $exports);
use parent 'Exporter';
sub zmDbConnect { return DBI->connect("dbi:SQLite:dbname=\$ENV{TEST_DB}", '', '', { RaiseError => 0, PrintError => 0 }); }
sub zmMemVerify { return 1; }
sub zmMemInvalidate { }
sub zmGetMonitorState {
  my \%by_id = map { split(/=/, \$_) } split(/,/, \$ENV{TEST_STATES});
  my \$value = \$by_id{\$_[0]{Id}};
  return (\$value eq 'undef') ? undef : \$value;
}
1;
PM
close($mfh);

sub run_script {
  my $server_id = shift;
  local $ENV{TEST_DB} = $db;
  local $ENV{TEST_SERVER_ID} = $server_id;
  # Front idle, Nodect alarm, Off alarm, Garage alert, Shed prealarm, Fresh
  # unknown, Odd a value that is no state, Dead unreadable
  local $ENV{TEST_STATES} = '1=1,2=3,3=3,4=4,5=2,6=0,7=9,8=undef';
  my $out = `'$^X' -I'$dir/lib' '$script' 2>'$dir/stderr'`;
  my $err = do { open(my $e, '<', "$dir/stderr"); local $/; <$e> };
  return ($out, $err);
}

sub summary {
  my $out = shift;
  return join(',', map { /- (\w+):\t (\w+)!$/ ? "$1=$2" : () } split(/\n/, $out));
}

my ($out, $err) = run_script(undef);
check('compiles and runs without warnings', $err, '');
check('watches every monitor that captures, whatever Analysing is, and names its state',
  summary($out), 'Front=Idle,Nodect=Alarm,Garage=Alert,Shed=Prealarm,Fresh=Unknown');

($out, $err) = run_script(2);
check('with a server id: runs without a bind error', $err, '');
check('with a server id: only that server\'s monitors', summary($out), 'Garage=Alert,Shed=Prealarm');

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
