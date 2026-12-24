#!/usr/bin/perl
#
# Regression test for GHSA-cm32-7xgv-vp5r.
#
# zmdc.pl put whatever ZM_LD_PRELOAD named into LD_PRELOAD, and every daemon it started
# ran the code in it. The setting can be changed from the web, and www-data can write
# files, so that turned a changed setting into running code. It now loads only files that
# belong to root and that only root can write to, or put another file in the place of.
#
# This runs the real block from scripts/zmdc.pl.in with a stubbed config.
# Run as: perl tests/perl/test_zmdc_ld_preload.pl
#
use strict;
use warnings;
use Cwd qw(realpath);
use File::Temp qw(tempdir);
use FindBin;

my ($passes, $failures) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  $_ = defined $_ ? "'$_'" : 'undef' foreach $got, $want;
  if ($got eq $want) { $passes++; print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name (got $got, want $want)\n"; }
}

open(my $fh, '<', "$FindBin::Bin/../../scripts/zmdc.pl.in") or die "zmdc.pl.in: $!";
my $src = do { local $/; <$fh> };
close($fh);
my ($block) = $src =~ /^(if \( \$Config\{ZM_LD_PRELOAD\} \) \{\n.*?^\}\n)/ms;
die "the ZM_LD_PRELOAD block is not in zmdc.pl.in\n" if !$block;

our (%Config, @preload_warnings, $logged);
sub Debug { $logged++ }
sub Warning { $logged++ }
my $run = eval "sub { $block }" or die $@;

sub preload {
  %Config = (ZM_LD_PRELOAD => $_[0]);
  @preload_warnings = ();
  local %ENV = ();
  $run->();
  return $ENV{LD_PRELOAD};
}

# Any file of root's will do, as nothing gets loaded here.
my ($root) = grep { my @st = stat($_); @st and $st[4] == 0 and !($st[2] & 022) and -f _ } '/bin/ls', '/bin/sh', '/etc/passwd';
die "no file of root's to test with\n" if !$root;
$root = realpath($root);

my $dir = tempdir(CLEANUP => 1);
sub file {
  my ($name, $mode) = @_;
  open(my $f, '>', "$dir/$name") or die $!;
  close($f);
  chmod $mode, "$dir/$name";
  return "$dir/$name";
}
my $web = file('web.so', 0644);
chown 1, 1, $web if $> == 0;

check('a file of root\'s is loaded', preload($root), $root);
check('without a warning', scalar(@preload_warnings), 0);
check('a file of the web account\'s is not', preload($web), undef);
check('with a warning', scalar(@preload_warnings), 1);
check('nor one beside a file of root\'s', preload("$root $web"), $root);
check('nor one after a colon, which the loader splits on too', preload("$root:$web"), $root);
symlink($web, "$dir/link.so");
check('nor through a symlink', preload("$dir/link.so"), undef);
# The web account could point its link elsewhere after the check, so load what was checked.
symlink($root, "$dir/good.so");
check('a symlink to a file of root\'s loads the file, not the link', preload("$dir/good.so"), $root);
check('nor a missing file', preload("$dir/none.so"), undef);
check('nor a name for the loader to search for', preload('libevil.so'), undef);
check('nor a directory', preload('/etc'), undef);
if ($> == 0) {
  # Under /root or /etc, as every folder above the file has to be root's too.
  my $safe = realpath(tempdir(DIR => -d '/root' ? '/root' : '/etc', CLEANUP => 1));
  my $put = sub { my ($path, $mode) = @_; open(my $f, '>', $path) or die $!; close($f); chmod $mode, $path; return $path; };
  check('a file in a folder of root\'s is loaded', preload($put->("$safe/a.so", 0644)), "$safe/a.so");
  check('nor a file of root\'s that others can write to', preload($put->("$safe/open.so", 0666)), undef);
  mkdir "$safe/shared"; mkdir "$safe/shared/sub", 0755; chmod 0777, "$safe/shared";
  check('nor one in a folder that others can write to', preload($put->("$safe/shared/b.so", 0644)), undef);
  check('nor one further down in it', preload($put->("$safe/shared/sub/c.so", 0644)), undef);
  mkdir "$safe/web", 0755; $put->("$safe/web/d.so", 0644); chown 1, 1, "$safe/web";
  check('nor one in a folder of the web account\'s', preload("$safe/web/d.so"), undef);
} else {
  print "ok - # skip files of root's in folders that others can write to: needs root\n";
}

# A message logged this early left zmdc.pl closing its own socket and dying at the first
# daemon it started, so the server has to log them after its log is open.
check('nothing is logged before the server has its log', $logged // 0, 0);
my ($server) = $src =~ /^sub run \{\n(.*?)^\} # end sub run/ms;
($server) = $src =~ /^sub run \{\n(.*?)^\}/ms if !$server;
check('the server logs them once it does', ($server =~ /logInit\(\);.*Warning\(\$_\) foreach \@main::preload_warnings;/s) ? 1 : 0, 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
