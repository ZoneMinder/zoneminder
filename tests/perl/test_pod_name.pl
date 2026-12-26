#!/usr/bin/perl
#
# The NAME section of a man page has to read "name - description". whatis and
# apropos index that line, and lintian reports a page without it. Several
# modules had another heading there, or the name of a different module, or the
# text that h2xs leaves for the author to replace.
#
# Run as: perl tests/perl/test_pod_name.pl
#
use strict;
use warnings;
use File::Find;
use FindBin;

my $root = "$FindBin::Bin/../..";
my $lib = "$root/scripts/ZoneMinder/lib";
my $failures = 0;
my $passes = 0;

sub check {
  my ($file, $expected) = @_;
  open(my $fh, '<', $file) or die "$file: $!";
  my $text = do { local $/; <$fh> };
  close($fh);
  return if $text !~ /^=head1/m;

  my @problems;
  my ($heading, $name) = $text =~ /^=head1 ([^\n]*)\n\s*\n([^\n]*)/m;
  if (!defined $heading or $heading ne 'NAME') {
    push @problems, 'the first section is not NAME';
  } elsif ($name !~ /^\Q$expected\E - \S/) {
    push @problems, "NAME is \"$name\", expected \"$expected - description\"";
  }
  push @problems, "has h2xs stub text" if $text =~ /blah blah|created by h2xs|^Mention other useful documentation/mi;

  (my $short = $file) =~ s{^\Q$root\E/}{};
  if (@problems) {
    $failures++;
    print "FAIL - $short\n";
    print "  $_\n" foreach @problems;
  } else {
    $passes++;
    print "ok - $short\n";
  }
}

my @modules;
find(sub { push @modules, $File::Find::name if /\.pm(\.in)?$/ }, $lib);
foreach my $module (sort @modules) {
  (my $name = $module) =~ s{^\Q$lib\E/|\.pm(\.in)?$}{}g;
  $name =~ s{/}{::}g;
  check($module, $name);
}

foreach my $script (sort glob("$root/scripts/*.pl.in")) {
  my ($name) = $script =~ m{([^/]+)\.in$};
  check($script, $name);
}

foreach my $program (qw(zma zmc zmu zm_rtsp_server)) {
  check("$root/src/$program.cpp", $program);
}

# --release takes a value. Without one it took the next option, --stderr, and
# the footer of every page read "--stderr".
{
  open(my $fh, '<', "$root/cmake/Modules/Pod2Man.cmake") or die "Pod2Man.cmake: $!";
  my $text = do { local $/; <$fh> };
  close($fh);
  if ($text =~ /--release[ =]"?\$\{zoneminder_VERSION\}"? --stderr/) {
    $passes++;
    print "ok - Pod2Man.cmake gives pod2man a release\n";
  } else {
    $failures++;
    print "not ok - Pod2Man.cmake gives pod2man a release\n";
  }
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
