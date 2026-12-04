#!/usr/bin/perl
#
# Shipped Controls rows must not advertise a command mode the selected
# control module cannot run. The web ui picks the mode from the flags alone:
# CanMoveRel makes the Watch view send moveRel*, CanMoveCon makes it send
# moveCon*, and CanAutoWhite adds the white balance Auto and Man buttons that
# send whiteAuto and whiteMan. zmcontrol answers "does not implement" for a
# command with no sub, so an overstated flag gives a button that does nothing.
#
# These two rows were caught by that rule:
#   Maginon Supra IPC sets CanMoveRel, but MaginonIPC.pm defines only moveCon*.
#   Netcat ONVIF sets CanAutoWhite, but ONVIF.pm defines only whiteAbs*.
#
# The test reads the seed row and the module source, so it needs no DBI or
# camera. A row is allowed to advertise a mode only if the module implements
# every command the mode produces.
#
# Run as: perl tests/perl/test_controls_advertised_commands.pl
#
use strict;
use warnings;
use FindBin;

my $root = $ENV{ZM_TEST_ROOT} || "$FindBin::Bin/../..";
my $controls_sql = "$root/db/controls.sql";
my $create_sql = "$root/db/zm_create.sql.in";
my $module_dir = "$root/scripts/ZoneMinder/lib/ZoneMinder/Control";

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

sub read_file {
  my ($path) = @_;
  open(my $fh, '<', $path) or die "Cannot read $path: $!\n";
  local $/;
  my $text = <$fh>;
  close($fh);
  return $text;
}

sub unquote {
  my ($value) = @_;
  $value =~ s/^'//;
  $value =~ s/'$//;
  return $value;
}

sub control_columns {
  my $create = read_file($create_sql);
  $create =~ /CREATE TABLE `Controls` \((.*?)\n\) ENGINE=/s
    or die "Cannot find the Controls table in $create_sql\n";
  my $body = $1;
  return map { /^\s*`(\w+)`/ ? $1 : () } split(/\n/, $body);
}

sub control_row {
  my ($name) = @_;
  my @columns = control_columns();
  foreach my $line (split(/\n/, read_file($controls_sql))) {
    next unless $line =~ /^INSERT INTO `Controls` VALUES/;
    next unless index($line, "'$name'") >= 0;
    $line =~ /VALUES \((.*)\);/ or next;
    my @values = $1 =~ /'[^']*'|NULL|[^,]+/g;
    my %row;
    @row{@columns} = @values;
    return \%row if unquote($row{Name}) eq $name;
  }
  return undef;
}

sub module_methods {
  my ($module) = @_;
  my $source = read_file("$module_dir/$module.pm");
  my %methods;
  foreach my $line (split(/\n/, $source)) {
    $methods{$1} = 1 if $line =~ /^sub\s+(\w+)/;
  }
  return \%methods;
}

sub flag {
  my ($row, $name) = @_;
  return '' if !$row or !defined $row->{$name};
  return $row->{$name};
}

sub missing_methods {
  my ($methods, @wanted) = @_;
  return join(',', grep { !$methods->{$_} } @wanted);
}

my @move_directions = qw(Up Down Left Right);
my @move_diagonals = qw(UpLeft UpRight DownLeft DownRight);

sub check_move_mode {
  my ($row_name, $row, $methods, $capability, $prefix) = @_;
  return if !flag($row, $capability);
  my @wanted = map { $prefix.$_ } @move_directions;
  push @wanted, map { $prefix.$_ } @move_diagonals if flag($row, 'CanMoveDiag');
  check("$row_name $capability commands are implemented",
    missing_methods($methods, @wanted), '');
}

my $maginon = control_row('Maginon Supra IPC');
my $netcat = control_row('Netcat ONVIF');

check('the Maginon Supra IPC row exists', $maginon ? 1 : 0, 1);
check('the Netcat ONVIF row exists', $netcat ? 1 : 0, 1);

if ($maginon) {
  my $methods = module_methods('MaginonIPC');
  check_move_mode('Maginon Supra IPC', $maginon, $methods, 'CanMoveRel', 'moveRel');
  check_move_mode('Maginon Supra IPC', $maginon, $methods, 'CanMoveCon', 'moveCon');
  check('Maginon Supra IPC still offers the continuous move it implements',
    flag($maginon, 'CanMoveCon'), '1');
}

if ($netcat) {
  my $methods = module_methods('ONVIF');
  if (flag($netcat, 'CanAutoWhite')) {
    check('Netcat ONVIF CanAutoWhite commands are implemented',
      missing_methods($methods, qw(whiteAuto whiteMan)), '');
  }
  if (flag($netcat, 'CanWhiteAbs')) {
    check('Netcat ONVIF CanWhiteAbs commands are implemented',
      missing_methods($methods, qw(whiteAbsIn whiteAbsOut)), '');
  }
  check('Netcat ONVIF still offers the white balance it implements',
    flag($netcat, 'CanWhiteAbs'), '1');
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
