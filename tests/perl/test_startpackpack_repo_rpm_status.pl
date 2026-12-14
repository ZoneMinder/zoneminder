#!/usr/bin/perl
# utils/packpack/startpackpack.sh tested the exit status of [ -n "$dlurl" ]
# after that test had replaced curl's status, so the error branch was
# unreachable and a failed rpmfusion download did not stop packaging. The
# download block is run in a temporary directory with a fake curl so the test
# needs no network.
#
# Run as: perl tests/perl/test_startpackpack_repo_rpm_status.pl

use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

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
  open(my $fh, '<', $path) or return '<missing>';
  local $/;
  my $c = <$fh>;
  close($fh);
  return $c;
}

my $script = "$FindBin::Bin/../../utils/packpack/startpackpack.sh";
open(my $sfh, '<', $script) or die "Can't open $script: $!";
local $/;
my $src = <$sfh>;
close($sfh);

my ($block) = $src =~ /(\n  reporpm="rpmfusion-free-release"\n.*?\n  fi\n)/s;
die "Can't find the repo rpm download block in $script\n" unless defined $block;

my $dir = tempdir('m133-packpack-XXXXXX', DIR => $FindBin::Bin, CLEANUP => 1);
make_path("$dir/bin");

write_file("$dir/bin/curl", <<'EOM');
#!/bin/sh
out=""
while [ $# -gt 0 ]; do
  case "$1" in
    -o) shift; out="$1" ;;
  esac
  shift
done
if [ "$FAKE_CURL_STATUS" != "0" ]; then
  exit "$FAKE_CURL_STATUS"
fi
if [ -n "$out" ]; then
  printf 'rpm-content' > "$out"
else
  printf 'rpm-content'
fi
exit 0
EOM
chmod(0755, "$dir/bin/curl");

sub run_block {
  my ($status, $name) = @_;
  my $work = "$dir/$name";
  make_path("$work/build");
  write_file("$work/block.sh", $block."echo CONTINUED\n");
  local $ENV{PATH} = "$dir/bin:$ENV{PATH}";
  local $ENV{FAKE_CURL_STATUS} = $status;
  my $out = qx(cd '$work' && bash block.sh 2>&1);
  return ($? >> 8, $out, read_file("$work/build/external-repo.noarch.rpm"));
}

my ($status, $out, $rpm);

($status, $out, $rpm) = run_block(22, 'fail');
check('a failed download gives a non-zero exit', $status != 0 ? 'failed' : 'success', 'failed');
check('a failed download reports the error', $out =~ /Failed to retrieve rpmfusion-free-release repo rpm/ ? 'reported' : 'missing', 'reported');
check('a failed download stops packaging', $out =~ /CONTINUED/ ? 'continued' : 'stopped', 'stopped');

($status, $out, $rpm) = run_block(0, 'ok');
check('a successful download exits 0', $status, 0);
check('a successful download continues packaging', $out =~ /CONTINUED/ ? 'continued' : 'stopped', 'continued');
check('a successful download writes the repo rpm', $rpm, 'rpm-content');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
