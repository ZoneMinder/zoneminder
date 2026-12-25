#!/usr/bin/perl
#
# The Debian and Ubuntu packages change owners as root in folders where the web user, or
# anyone, can put a symlink. The owner of what a link leads to must not change.
# refs GHSA-gvp6-7cp4-p493
#
# Runs the scripts' own lines on a copy, and needs root and GNU coreutils to do so.
# Run as: sudo perl tests/perl/test_distro_chown_links.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

my ($web_uid, $web_gid) = (getpwnam('www-data'))[2, 3];
if ( $> != 0 or !defined $web_uid ) {
  print "skipped - needs root and a www-data user\n";
  exit 0;
}

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  $failures++ if !$ok;
}
sub owner { return (lstat($_[0]))[4]; }
sub lines_with {
  my ($file, $pattern) = @_;
  open(my $fh, '<', $file) or die "$file: $!";
  return join('', grep { /$pattern/ } <$fh>);
}
sub victims {
  my $dir = shift;
  mkdir "$dir/victim" or die $!;
  open(my $fh, '>', "$dir/victim.conf") or die $!;
}

my $distros = "$FindBin::Bin/../../distros";
foreach my $file ( glob("$distros/*/*postinst") ) {
  (my $name = $file) =~ s{^\Q$distros\E/}{};
  my $script = lines_with($file, qr{^\s*(?:chown|find)\s.*/var/cache/zoneminder});
  next if !$script;

  my $dir = tempdir(CLEANUP => 1);
  chmod 0755, $dir;
  victims($dir);
  my $cache = "$dir/cache";
  mkdir $_ foreach $cache, "$cache/events", "$cache/two words";
  symlink("$dir/victim", "$cache/dirlink");
  symlink("$dir/victim.conf", "$cache/filelink");
  symlink("$dir/missing", "$cache/deadlink");

  $script =~ s{/var/cache/zoneminder}{$cache}g;
  my $status = system('/bin/sh', '-ec', "ZM_WEB_USER=www-data; ZM_WEB_GROUP=www-data\n$script");
  check("$name: runs", $status == 0);
  check("$name: gives the folders to the web user",
    3 == grep { owner($_) == $web_uid } $cache, "$cache/events", "$cache/two words");
  check("$name: leaves what the links lead to alone",
    (owner("$dir/victim") == 0 and owner("$dir/victim.conf") == 0));
}

foreach my $file ( glob("$distros/*/*init"), "$distros/debian/init.d" ) {
  (my $name = $file) =~ s{^\Q$distros\E/}{};
  my $script = lines_with($file, qr{^\s*mkdir .*chown .*TMPDIR});
  next if !$script;

  my $dir = tempdir(CLEANUP => 1);
  victims($dir);
  symlink("$dir/victim", "$dir/tmp");
  my $status = system('/bin/sh', '-ec', "RUNDIR=$dir/run; TMPDIR=$dir/tmp\n$script");
  check("$name: runs with a link in the way", $status == 0);
  check("$name: leaves what the link leads to alone", owner("$dir/victim") == 0);

  unlink "$dir/tmp";
  system('/bin/sh', '-ec', "RUNDIR=$dir/run; TMPDIR=$dir/tmp\n$script");
  check("$name: gives a new folder to the web user", owner("$dir/tmp") == $web_uid);
}

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
