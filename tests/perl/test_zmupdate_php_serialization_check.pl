#!/usr/bin/perl
# Regression test for PHP::Serialization availability check during 1.24.3 upgrade
# in scripts/zmupdate.pl.in. It previously died when eval succeeded ($result true)
# and silently continued when eval failed ($result undef).
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $path = "$FindBin::Bin/../../scripts/zmupdate.pl.in";
open(my $fh, '<', $path) or die "Cannot read $path: $!";
my $src = do { local $/; <$fh> };
close($fh);

my ($block) = $src =~ /(^\s*(?:my \$result = )?eval \{\s*require PHP::Serialization;\s*PHP::Serialization->import\(\);\s*\};\s*die\([^\n]+;)/m
  or die "PHP::Serialization eval/die block not found in $path";

my $dir = tempdir(CLEANUP => 1);
make_path("$dir/PHP");
open(my $mfh, '>', "$dir/PHP/Serialization.pm") or die "Cannot write stub: $!";
print $mfh "package PHP::Serialization;\nsub import { return 1; }\n1;\n";
close($mfh);

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  print(($ok ? 'ok' : 'FAIL') . " - $name\n");
  $failures++ if !$ok;
}

# Case 1: module IS present -> must NOT die
{
  local @INC = ($dir, @INC);
  delete $INC{'PHP/Serialization.pm'};
  eval $block;
  check('succeeds when PHP::Serialization is installed', !$@);
}

# Case 2: module is NOT present -> must die with the expected message
{
  local @INC = grep { $_ ne $dir } @INC;
  local $INC{'PHP/Serialization.pm'} = undef;
  delete $INC{'PHP/Serialization.pm'};
  # Block fallback to any system-installed PHP::Serialization
  local @INC = (sub {
    my ($self, $file) = @_;
    die "Can't locate $file in \@INC\n" if $file eq 'PHP/Serialization.pm';
    return undef;
  }, @INC);
  eval $block;
  check('dies when PHP::Serialization is missing',
        $@ && $@ =~ /PHP::Serialization module not found/);
}

exit($failures ? 1 : 0);
