#!/usr/bin/perl
#
# Shipped Controls rows must not advertise a command mode the selected
# control module cannot run. The web ui picks the mode from the flags alone:
# CanMoveRel makes the Watch view send moveRel*, CanMoveCon makes it send
# moveCon*, and CanAutoWhite adds the white balance Auto and Man buttons that
# send whiteAuto and whiteMan. zmcontrol answers "does not implement" for a
# command with no sub, so an overstated flag gives a button that does nothing.
#
# The same holds for the other Auto/Man buttons and for presets. Every row of
# controls.sql that names a shipped module is checked.
#
# The test reads the seed rows and the module source, so it needs no DBI or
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
  my ($module, $seen) = @_;
  $seen //= {};
  return {} if $seen->{$module}++;
  my $source = read_file("$module_dir/$module.pm");
  my %methods;
  foreach my $line (split(/\n/, $source)) {
    $methods{$1} = 1 if $line =~ /^sub\s+(\w+)/;
  }
  # and those inherited from another control module
  while ($source =~ /^(?:our \@ISA\s*=|use (?:base|parent))\s*(.*?);/mg) {
    foreach my $base ($1 =~ /ZoneMinder::Control::(\w+)/g) {
      %methods = (%{module_methods($base, $seen)}, %methods) if -e "$module_dir/$base.pm";
    }
  }
  return \%methods;
}

sub flag {
  my ($row, $name) = @_;
  return '' if !$row or !defined $row->{$name};
  # The seed values are split on commas, so some keep a leading space, and the string " 0" is true.
  my $value = $row->{$name};
  $value =~ s/^\s+|\s+$//g;
  return $value =~ /^-?\d+$/ ? $value + 0 : $value;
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

# Every seeded row, so a new preset cannot bring the same defect back.
sub control_rows {
  my @columns = control_columns();
  my @rows;
  foreach my $line (split(/\n/, read_file($controls_sql))) {
    next unless $line =~ /^INSERT INTO `Controls` VALUES\s*\((.*)\);/;
    my @values = $1 =~ /'[^']*'|NULL|[^,]+/g;
    my %row;
    @row{@columns} = @values;
    $row{$_} = unquote($row{$_} // '') foreach qw(Name Protocol);
    push @rows, \%row;
  }
  return @rows;
}

my %buttons = (
  CanAutoZoom  => [qw(zoomAuto zoomMan)],
  CanAutoFocus => [qw(focusAuto focusMan)],
  CanAutoIris  => [qw(irisAuto irisMan)],
  CanAutoWhite => [qw(whiteAuto whiteMan)],
  HasPresets   => [qw(presetGoto)],
);

# Rows that cannot be judged from the module source, as 'Name/Flag'
my %allowed = ();

my @rows = control_rows();
check('the seed rows are read', @rows > 20 ? 1 : 0, 1);

foreach my $row (@rows) {
  my ($name, $protocol) = @$row{qw(Name Protocol)};
  next if !-e "$module_dir/$protocol.pm";
  my $methods = module_methods($protocol);
  check_move_mode($name, $row, $methods, 'CanMoveRel', 'moveRel') if !$allowed{"$name/CanMoveRel"};
  check_move_mode($name, $row, $methods, 'CanMoveCon', 'moveCon') if !$allowed{"$name/CanMoveCon"};
  # The mode the web ui picks for the direction buttons: Con, then Rel, then Abs (Control::commands()).
  if (flag($row, 'CanMove')) {
    my ($mode, $prefix) = flag($row, 'CanMoveCon') ? ('CanMoveCon', 'moveCon')
      : flag($row, 'CanMoveRel') ? ('CanMoveRel', 'moveRel')
      : flag($row, 'CanMoveAbs') ? ('CanMoveAbs', 'moveAbs') : ();
    if ($mode and !$allowed{"$name/move"}) {
      my @wanted = map { $prefix.$_ } @move_directions;
      check("$name direction buttons use $prefix and the module implements it",
        missing_methods($methods, @wanted), '');
    }
  }
  foreach my $capability (sort keys %buttons) {
    next if !flag($row, $capability) or $allowed{"$name/$capability"};
    check("$name $capability commands are implemented",
      missing_methods($methods, @{$buttons{$capability}}), '');
  }
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
