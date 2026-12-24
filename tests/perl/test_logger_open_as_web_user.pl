#!/usr/bin/perl
#
# Tests how ZoneMinder::Logger opens its log file when it runs as root, as it does
# from logrotate and zmsystemctl.pl.  The web user owns the log directory and can
# set ZM_LOG_DEBUG_FILE, so the path is not to be trusted: it was opened as root
# and then given to the web user, whatever it led to.
#
# Needs root, as it is about files the web user may not write to.
#
# Run as: sudo perl tests/perl/test_logger_open_as_web_user.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";
use File::Temp qw(tempdir);

if ( $> != 0 ) {
  print "skipped - needs root\n";
  exit 0;
}

my $web_user = 'nobody';
my ($web_uid, $web_gid) = (getpwnam($web_user))[2, 3];
my $web_group = getgrgid($web_gid);

# Config.pm needs a database, and Logger.pm only reads the hash.
BEGIN {
  package ZoneMinder::Config;
  our %Config;
  $INC{'ZoneMinder/Config.pm'} = 1;
  delete @ENV{grep { /^LOG_/ } keys %ENV};
  # The logger asks for the database before it knows that it logs nothing there.
  $INC{'ZoneMinder/Database.pm'} = 1;
  *ZoneMinder::Database::zmDbConnect = sub { return undef; };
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

my $dir = tempdir(CLEANUP => 1);
chmod 0755, $dir;
my $logs = "$dir/logs";        # the web user's, like /var/log/zm
mkdir $logs;
chown $web_uid, $web_gid, $logs;
my $root_dir = "$dir/root";    # root's, like /etc
mkdir $root_dir, 0755;

sub write_file {
  my ($path, $uid, $gid) = @_;
  open(my $fh, '>', $path) or die "$path: $!";
  print $fh "original\n";
  close($fh);
  chown $uid, $gid, $path;
  chmod 0644, $path;
}

sub read_file {
  my $path = shift;
  open(my $fh, '<', $path) or return '';
  local $/;
  return scalar <$fh>;
}

# Logs one line in a process of its own and returns what that wrote to stderr.
# Dies if the process did, as a file it never got to is untouched too.
sub log_line {
  my ($id, %config) = @_;
  my $out = "$dir/out";
  my $pid = fork();
  if ( !$pid ) {
    open(STDERR, '>', $out);
    require ZoneMinder::Logger;
    %ZoneMinder::Config::Config = (
      ZM_WEB_USER => $web_user, ZM_WEB_GROUP => $web_group, ZM_PATH_LOGS => $logs,
      ZM_LOG_LEVEL_TERM => -5, ZM_LOG_LEVEL_DATABASE => -5, ZM_LOG_LEVEL_SYSLOG => -5,
      ZM_LOG_LEVEL_FILE => 0, ZM_LOG_DEBUG => 0, ZM_LOG_DEBUG_TARGET => '',
      ZM_LOG_DEBUG_LEVEL => 1, ZM_LOG_DEBUG_FILE => '', %config);
    $) = "$( 7 8";
    my $ids = "$> $)";
    ZoneMinder::Logger::logInit(id => $id, logPath => $logs);
    ZoneMinder::Logger::Info("a line from $id");
    print STDERR "ids kept\n" if "$> $)" eq $ids;
    exit 0;
  }
  waitpid($pid, 0);
  die "logging as $id failed: ".read_file($out) if $?;
  return read_file($out);
}

sub untouched {
  my $path = shift;
  my ($uid, $gid) = (stat($path))[4, 5];
  return ($uid == 0 and $gid == 0 and read_file($path) eq "original\n");
}

{
  my $err = log_line('new');
  my ($uid, $gid) = (stat("$logs/new.log"))[4, 5];
  check('a new log file belongs to the web user', (defined $uid and $uid == $web_uid and $gid == $web_gid));
  check('and gets the line', read_file("$logs/new.log") =~ /a line from new/);
  check('the process keeps its user and groups', $err =~ /ids kept/);
}
{
  write_file("$logs/old.log", $web_uid, $web_gid);
  log_line('old');
  check('an existing log file is added to', read_file("$logs/old.log") =~ /\Aoriginal\n.*a line from old/s);
}
{
  write_file("$root_dir/a", 0, 0);
  symlink("$root_dir/a", "$logs/symlink.log");
  my $err = log_line('symlink');
  check('a symlink to a file of root\'s leaves that file alone', untouched("$root_dir/a"));
  check('the process goes on and says why', $err =~ /Can't open log file \S+symlink\.log/);
  check('and keeps its user and groups', $err =~ /ids kept/);
}
{
  write_file("$root_dir/b", 0, 0);
  link("$root_dir/b", "$logs/hardlink.log") or die "link: $!";
  log_line('hardlink');
  check('a hard link to a file of root\'s leaves that file alone', untouched("$root_dir/b"));
}
{
  write_file("$root_dir/c", 0, 0);
  log_line('debug', ZM_LOG_DEBUG => 1, ZM_LOG_DEBUG_FILE => "$root_dir/c");
  check('ZM_LOG_DEBUG_FILE naming a file of root\'s leaves that file alone', untouched("$root_dir/c"));
  log_line('debug', ZM_LOG_DEBUG => 1, ZM_LOG_DEBUG_FILE => "$root_dir/new.sh");
  check('ZM_LOG_DEBUG_FILE makes no file in a directory of root\'s', !-e "$root_dir/new.sh");
  symlink($root_dir, "$logs/sub");
  log_line('debug', ZM_LOG_DEBUG => 1, ZM_LOG_DEBUG_FILE => "$logs/sub/new.sh");
  check('nor through a symlink to that directory', !-e "$root_dir/new.sh");
  log_line('debug', ZM_LOG_DEBUG => 1, ZM_LOG_DEBUG_FILE => "$logs/debug_here.log");
  check('ZM_LOG_DEBUG_FILE still works in the log directory', read_file("$logs/debug_here.log") =~ /a line from debug/);
}
{
  my $err = log_line('nouser', ZM_WEB_USER => 'zm-no-such-user');
  check('with no such web user nothing is opened', !-e "$logs/nouser.log");
  check('and the reason is given', $err =~ /Can't get uid for zm-no-such-user/);
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
