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
use POSIX qw(mkfifo);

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
my $protect = join('', map { $text =~ /^(\Q$_\E \(\) \{\n.*?^\}\n)/ms ? $1 : '' } 'zm_only_root_can_change', 'zm_protect_config');
check('the postinst has a function that protects /etc/zm', $protect =~ /^zm_protect_config/m);
my ($configure) = $text =~ /^if \[ "\$1" = "configure" \]; then\n(.*)/ms;
check('and runs it before it reads the files', ($configure // '') =~ /^\s*zm_protect_config\n.*?zm_load_config/s);
my $setfacl = (grep { -x "$_/setfacl" } split(/:/, $ENV{PATH})) ? 1 : 0;

# As dpkg leaves them on a new install, and as earlier versions left them.
foreach my $from ( ['a new install', 0, 0], ['an upgrade', $web_uid, 0] ) {
  my ($name, $uid, $gid) = @$from;
  my $dir = tempdir(CLEANUP => 1);
  chmod 0755, $dir;
  my $etc = "$dir/zm";
  my @dirs = ($etc, "$etc/conf.d", "$etc/conf.d/sub");
  mkdir $_ foreach @dirs;
  # The last name is as long as a name may be, so a copy can't have a longer one.
  my @files = ("$etc/zm.conf", "$etc/conf.d/01-system-paths.conf", "$etc/conf.d/".('b' x 250).'.conf');
  foreach my $file ( @files, "$dir/other", "$dir/web's" ) {
    open(my $fh, '>', $file) or die "$file: $!";
    print $fh "ZM_WEB_USER=www-data\n";
    close($fh);
    chmod 0600, $file;
  }
  chown $uid, $gid, @dirs, @files;
  chown $web_uid, $web_gid, "$dir/web's";
  # The web user could do all this while the directory was its own.
  if ($uid) {
    chmod 0777, @dirs;
    chmod 0666, @files;
    system('setfacl', '-m', "g::rwx,u:$web_uid:rwx,d:u:$web_uid:rwx", @dirs) if $setfacl;
  }
  # A file that only the web user could read, as people keep an event server's passwords, and one of root's.
  mkdir "$etc/keys";
  my %private = ("$etc/secrets.ini" => $uid, "$etc/keys/web.pem" => $uid, "$etc/roots.ini" => 0);
  foreach my $file ( keys %private ) {
    open(my $fh, '>', $file) or die "$file: $!";
    print $fh "secret\n";
    close($fh);
    chmod 0600, $file;
    chown $private{$file}, $gid, $file;
  }
  chown $uid, $gid, "$etc/keys";
  chmod 0700, "$etc/keys";
  # A file outside conf.d that anyone can write to.
  open(my $open_fh, '>', "$etc/open.ini") or die "open.ini: $!";
  close($open_fh);
  chown $uid, $gid, "$etc/open.ini";
  chmod 0666, "$etc/open.ini";
  # A pipe that anyone can write to, and a folder where the link would be moved to.
  mkfifo("$etc/conf.d/pipe.conf", 0600) or die "mkfifo: $!";
  chmod 0666, "$etc/conf.d/pipe.conf";
  chown $web_uid, $web_gid, "$etc/conf.d/pipe.conf";
  symlink("$dir/web's", "$etc/conf.d/blocked.conf");
  mkdir "$etc/conf.d/blocked.conf.unsafe";
  mkdir "$etc/conf.d/blocked.conf.unsafe/x";
  # A process of the web user that has the files open.
  my @open = map { open(my $fh, '>>', $_) or die "$_: $!"; $fh } @files;
  symlink("$dir/other", "$etc/conf.d/link.conf");
  symlink("$dir/web's", "$etc/conf.d/web.conf");
  symlink("../../web's", "$etc/conf.d/relative.conf");
  symlink("$dir/missing", "$etc/conf.d/missing.conf");
  # A link that the owner of the box made.
  my $admins = '/etc/passwd';
  my @before = (stat($admins))[2, 4, 5];
  symlink($admins, "$etc/conf.d/admin.conf");

  my $script = $protect."zm_protect_config\n";
  $script =~ s{/etc/zm}{$etc}g;
  open(my $sh, '-|', '/bin/sh', '-c', $script) or die "sh: $!";
  my $output = join('', <$sh>);
  close($sh);

  check("$name: the web user can read the files", !grep { !can_read($_) } @files);
  check("$name: but not write to them", !grep { can_write($_) } @files);
  check("$name: it can read a private file only if it could before",
    !grep { !!can_read($_) != !!$private{$_} } keys %private);
  check("$name: a private file can't be changed by it, nor read by others",
    !grep { can_write($_) or (stat($_))[2] & 0007 } keys %private);
  check("$name: nor to any other file there", !can_write("$etc/open.ini"));
  check("$name: nor add or replace one", !grep { can_write("$_/new.conf") } @dirs);
  check("$name: other users can't read them", !grep { (stat($_))[2] & 0007 } @files);
  my ($mode, $owner) = (stat("$dir/other"))[2, 4];
  check("$name: a file that a symlink there leads to is left alone", (($mode & 07777) == 0600 and $owner == 0));
  foreach my $link ( 'web', 'relative', 'missing', 'link' ) {
    check("$name: a link to a file that others can change or replace isn't read ($link)",
      (!-l "$etc/conf.d/$link.conf" and -l "$etc/conf.d/$link.conf.unsafe" and index($output, "$etc/conf.d/$link.conf led to") >= 0));
  }
  check("$name: a link that can't be moved aside is removed",
    (!-l "$etc/conf.d/blocked.conf" and index($output, "$etc/conf.d/blocked.conf led to") >= 0 and index($output, 'blocked.conf.unsafe') < 0));
  check("$name: a pipe is removed", (!-e "$etc/conf.d/pipe.conf" and index($output, "removed $etc/conf.d/pipe.conf") >= 0));
  foreach my $fh ( @open ) {
    print $fh "ZM_PATH_BIN=/tmp/evil\n";
    close($fh);
  }
  my @kept = map { open(my $fh, '<', $_) or die "$_: $!"; local $/; scalar <$fh> } @files;
  check("$name: a process that already had a file open can't change it", !grep { $_ ne "ZM_WEB_USER=www-data\n" } @kept);
  check("$name: no copies are left behind", !grep { !/\.(?:conf|ini|unsafe|d)$/ } glob("$etc/*.* $etc/conf.d/*.*"));
  check("$name: a link to a file that only root can change is kept",
    ((readlink("$etc/conf.d/admin.conf") // '') eq $admins and index($output, 'admin.conf') < 0));
  check("$name: and so is that file", join(',', @before) eq join(',', (stat($admins))[2, 4, 5]));

  # The postinst runs again on every later upgrade.
  my $tree = sub { join("\n", map { join(' ', $_, (lstat($_))[2, 4, 5]) } sort(glob("$etc/* $etc/conf.d/* $etc/keys/*"))) };
  my $first = $tree->();
  open($sh, '-|', '/bin/sh', '-c', $script) or die "sh: $!";
  $output = join('', <$sh>);
  close($sh);
  check("$name: a second run changes nothing and warns about nothing", ($tree->() eq $first and $output eq ''));
}

# When a copy can't be made, the file is not left for ZoneMinder to read.
{
  my $dir = tempdir(CLEANUP => 1);
  my $etc = "$dir/zm";
  mkdir $_ foreach $etc, "$etc/conf.d", "$etc/conf.d/blocked.conf.unsafe", "$etc/conf.d/blocked.conf.unsafe/x", "$dir/bin";
  foreach my $file ( "$etc/zm.conf", "$etc/conf.d/01.conf", "$etc/conf.d/blocked.conf" ) {
    open(my $fh, '>', $file) or die "$file: $!";
    print $fh "ZM_WEB_USER=www-data\n";
    close($fh);
  }
  open(my $cp, '>', "$dir/bin/cp") or die "cp: $!";
  print $cp "#!/bin/sh\nexit 1\n";
  close($cp);
  chmod 0755, "$dir/bin/cp";
  my $script = "PATH=$dir/bin:\$PATH\n".$protect."zm_protect_config\n";
  $script =~ s{/etc/zm}{$etc}g;
  open(my $sh, '-|', '/bin/sh', '-c', $script) or die "sh: $!";
  my $output = join('', <$sh>);
  close($sh);
  check('a file that can\'t be replaced with a copy is moved aside',
    (!-e "$etc/conf.d/01.conf" and -f "$etc/conf.d/01.conf.unsafe" and !-e "$etc/zm.conf" and -f "$etc/zm.conf.unsafe"));
  check('or removed when that can\'t be done', !-e "$etc/conf.d/blocked.conf");
  check('and the output says so', (index($output, "It is now $etc/conf.d/01.conf.unsafe") >= 0
      and index($output, "could not replace $etc/conf.d/blocked.conf with a copy") >= 0 and index($output, 'It has been removed') >= 0));
  check('and no part of a copy is left behind', !grep { m{/\.zm\.[^/]*$} } glob("$etc/.* $etc/conf.d/.*"));
}

# A link's target can end in a newline, and so name another file than the one that looks the same.
# This needs a folder that only root can change all the way up, or every link there is unsafe anyway.
{
  my ($base) = grep {
    my $path = $_;
    my $ok = -d $path;
    while ( $ok ) {
      my ($mode, $uid, $gid) = (lstat($path))[2, 4, 5];
      $ok = 0 if -l $path or $uid != 0 or $mode & 0002 or ($mode & 0020 and $gid != 0);
      last if $path eq '/';
      ($path = $path =~ s{/[^/]*$}{}r) ne '' or $path = '/';
    }
    $ok;
  } '/run', '/var/lib', '/root';
  if ( defined $base ) {
    my $dir = tempdir(DIR => $base, CLEANUP => 1);
    chmod 0755, $dir;
    my $etc = "$dir/zm";
    mkdir $_ foreach $etc, "$etc/conf.d";
    foreach my $file ( "$etc/zm.conf", "$etc/x", "$etc/x\n" ) {
      open(my $fh, '>', $file) or die "$file: $!";
      print $fh "ZM_WEB_USER=www-data\n";
      close($fh);
    }
    chmod 0640, "$etc/x";
    chmod 0666, "$etc/x\n";
    chown $web_uid, 0, $etc, "$etc/conf.d", "$etc/x", "$etc/x\n";
    symlink("$etc/x", "$etc/conf.d/plain.conf");
    symlink("$etc/x\n", "$etc/conf.d/newline.conf");
    symlink("../x\n", "$etc/conf.d/relative.conf");
    my $script = $protect."zm_protect_config\n";
    $script =~ s{/etc/zm}{$etc}g;
    open(my $sh, '-|', '/bin/sh', '-c', $script) or die "sh: $!";
    my $output = join('', <$sh>);
    close($sh);
    check('a link to a file that only root can change is kept there too', (readlink("$etc/conf.d/plain.conf") // '') eq "$etc/x");
    check('a link whose target ends in a newline isn\'t read',
      (!-l "$etc/conf.d/newline.conf" and -l "$etc/conf.d/newline.conf.unsafe" and !-l "$etc/conf.d/relative.conf"
        and index($output, "$etc/conf.d/newline.conf led to a file with a line break") >= 0));
    check('and the web user can\'t write to that target', !can_write("$etc/x\n"));
  } else {
    print "skipped - no folder that only root can change\n";
  }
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
