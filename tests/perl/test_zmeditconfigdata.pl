#!/usr/bin/perl
#
# utils/zmeditconfigdata.sh changes the default of one option in ConfigData.pm.in.
# It must change that option's default line and nothing else. The name of an
# option also appears in the "requires" entries of other options, and those
# must keep their value.
# Set ZMEDITCONFIGDATA to test another copy of the script.
#
# Run as: perl tests/perl/test_zmeditconfigdata.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  if ($ok) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name\n"; }
}

sub slurp_lines {
  my $path = shift;
  open(my $fh, '<', $path) or die "Can't read $path: $!";
  my @lines = <$fh>;
  close($fh);
  return @lines;
}

my $script = $ENV{ZMEDITCONFIGDATA} || "$FindBin::Bin/../../utils/zmeditconfigdata.sh";
my $source = "$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in";
my $dir = tempdir(CLEANUP => 1);
my $file = "$dir/ConfigData.pm.in";

my @original = slurp_lines($source);

sub run_script {
  my ($variable, $value) = @_;
  system("cp '$source' '$file'");
  my $rc = system("bash '$script' '$variable' '$value' '$dir' >'$dir/stdout' 2>&1");
  return ($rc >> 8, [slurp_lines($file)]);
}

# Lines that differ from the original, as "number: new text"
sub changed_lines {
  my $now = shift;
  my @changed;
  for my $i (0 .. $#original) {
    push(@changed, ($i + 1).': '.$now->[$i]) if $now->[$i] ne $original[$i];
  }
  push(@changed, 'length changed') if @$now != @original;
  return @changed;
}

# An option that other options require
my ($rc, $now) = run_script('ZM_OPT_USE_AUTH', '0');
my @changed = changed_lines($now);
check('ZM_OPT_USE_AUTH: exits 0', $rc == 0);
check('ZM_OPT_USE_AUTH: only one line changes', @changed == 1);
check('ZM_OPT_USE_AUTH: the default is the line that changes',
  @changed == 1 && $changed[0] =~ /^\d+:\s+default\s+=> '0',$/);

($rc, $now) = run_script('ZM_OPT_CONTROL', '0');
@changed = changed_lines($now);
check('ZM_OPT_CONTROL: only its default changes', @changed == 1 && $changed[0] =~ /default\s+=> '0',$/);

# Every option: its default changes and nothing else does
# The script rewrites a quoted default, so options with a bare number are not covered.
my @names;
for my $i (0 .. $#original) {
  next unless $original[$i] =~ /^\s*name\s*=>\s*'(ZM_[A-Z0-9_]+)'/;
  my $name = $1;
  push(@names, $name) if ($original[$i + 1] // '') =~ /^\s*default\s*=>\s*'/;
}
my @bad;
for my $name (@names) {
  ($rc, $now) = run_script($name, 'x9');
  @changed = changed_lines($now);
  push(@bad, $name) if $rc != 0 or @changed != 1;
}
check('every option: exactly one line changes ('.scalar(@names).' options)', !@bad);
print '  options that changed more or fewer lines: '.join(' ', @bad)."\n" if @bad;

# A name that only appears in "requires" entries is not defined
($rc, $now) = run_script('ZM_NO_SUCH_OPTION', '1');
check('unknown option: refused and file unchanged', $rc != 0 && !changed_lines($now));

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
