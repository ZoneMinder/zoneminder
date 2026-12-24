#!/usr/bin/perl
#
# Tests who can change the config files after the Ubuntu package's postinst has
# set their permissions.  zmpkg.pl and zmsystemctl.pl read them as root, and they
# name the programs and the user that those use, so the web user may read them but
# not change them.  The postinst reads them as root too, before that, so it must
# take nothing but ZoneMinder's own settings from them.
#
# Runs the postinst's own lines on a copy, and needs root to do so.
#
# Run as: sudo perl tests/perl/test_distro_config_owner.pl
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
my $passes = 0;

sub check {
  my ($name, $ok) = @_;
  if ($ok) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "NOT OK - $name\n";
  }
}

# Runs code as the web user and returns whether it gave a true value.
sub as_web_user {
  my $code = shift;
  my $pid = fork();
  if ( !$pid ) {
    $) = "$web_gid $web_gid";
    $( = $web_gid;
    ($<, $>) = ($web_uid, $web_uid);
    exit 2 if $> != $web_uid;
    exit($code->() ? 0 : 1);
  }
  waitpid($pid, 0);
  die 'could not become the web user' if $? >> 8 == 2;
  return $? == 0;
}

sub can_read { my $file = shift; return as_web_user(sub { open(my $fh, '<', $file) or return 0; return defined <$fh>; }); }
sub can_write { my $file = shift; return as_web_user(sub { open(my $fh, '>>', $file) }); }

my $postinst = "$FindBin::Bin/../../distros/ubuntu2004/zoneminder.postinst";
open(my $in, '<', $postinst) or die "$postinst: $!";
my $text = do { local $/; <$in> };
close($in);
my @lines = grep { m{^\s*(?:chown|chmod|find)\s.*/etc/zm} } split(/^/, $text);
check('the postinst sets permissions on /etc/zm', @lines > 0);

# As dpkg leaves them on a new install, and as earlier versions left them.
foreach my $from ( ['a new install', 0, 0], ['an upgrade', $web_uid, 0] ) {
  my ($name, $uid, $gid) = @$from;
  my $dir = tempdir(CLEANUP => 1);
  chmod 0755, $dir;
  my $etc = "$dir/zm";
  mkdir $etc;
  mkdir "$etc/conf.d";
  my @files = ("$etc/zm.conf", "$etc/conf.d/01-system-paths.conf");
  foreach my $file ( @files, "$dir/other" ) {
    open(my $fh, '>', $file) or die "$file: $!";
    print $fh "ZM_WEB_USER=www-data\n";
    close($fh);
    chmod 0600, $file;
  }
  # The web user could put this here while the directory was its own.
  symlink("$dir/other", "$etc/conf.d/link.conf");
  chown $uid, $gid, $etc, "$etc/conf.d", @files;

  my $script = join('', @lines);
  $script =~ s{/etc/zm}{$etc}g;
  system('/bin/sh', '-c', $script);

  check("$name: the web user can read the files", !grep { !can_read($_) } @files);
  check("$name: but not write to them", !grep { can_write($_) } @files);
  check("$name: nor add or replace one", !grep { can_write("$_/new.conf") } $etc, "$etc/conf.d");
  check("$name: other users can't read them", !grep { (stat($_))[2] & 0007 } @files);
  my ($mode, $owner) = (stat("$dir/other"))[2, 4];
  check("$name: a file that a symlink there leads to is left alone", (($mode & 07777) == 0600 and $owner == 0));
}

{
  my $dir = tempdir(CLEANUP => 1);
  mkdir "$dir/conf.d";
  foreach my $file ( 'zm.conf', 'conf.d/01.conf' ) {
    open(my $fh, '>', "$dir/$file") or die "$file: $!";
    print $fh "ZM_DB_HOST=\"db.example\"\nPATH=$dir/bin\n: > $dir/ran\nZM_DB_PASS=\$(: > $dir/ran)\n";
    close($fh);
  }
  my ($function) = $text =~ /^(zm_load_config \(\) \{\n.*?^\}\n)/ms;
  my ($load) = $text =~ m{^(\s*(?:\.|zm_load_config) /etc/zm/zm\.conf\n.*?^\s*done\n)}ms;
  check('the postinst reads the config files', defined $load);
  my $script = ($function // '').$load.'echo "$ZM_DB_HOST|$PATH"';
  $script =~ s{/etc/zm}{$dir}g;
  open(my $sh, '-|', '/bin/sh', '-c', $script) or die "sh: $!";
  chomp(my $out = <$sh> // '');
  close($sh);
  my ($host, $path) = split(/\|/, $out);
  check('it takes the settings from them', ($host // '') eq 'db.example');
  check('but not PATH', ($path // '') eq $ENV{PATH});
  check('and runs nothing in them', !-e "$dir/ran");
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
