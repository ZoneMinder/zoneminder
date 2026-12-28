#!/usr/bin/perl
# Two web requests can both find no X10 server and each fork one. The second
# used to unlink the live socket and bind its own, so the first was left on an
# unlinked inode that no client could reach, while both held the X10 device.
# The server now takes a lock first, and a duplicate exits before touching the
# socket.
use strict;
use warnings;
use FindBin;
use Cwd;
use POSIX qw(WNOHANG);
use Time::HiRes qw(sleep);
require "$FindBin::Bin/zmx10_harness.pl";
our ($Dir, $Pid);

zmx10_start(rows => []);
sleep(1);

my $first_inode = (stat("$Dir/zmx10.sock"))[1];

# Same setup as zmx10_start(), but this server is not reaped by zmx10_stop().
my $second = fork();
die "fork: $!" if !defined $second;
if (!$second) {
  $ENV{ZMX10_DIR} = $Dir;
  open(STDOUT, '>', "$Dir/second.out");
  open(STDERR, '>', "$Dir/second.err");
  exec($^X, '-w', '-I', "$Dir/lib", "$Dir/zmx10.pl", '--command', 'start')
    or die "exec: $!";
}

my $exited = 0;
for (1 .. 50) {
  if (waitpid($second, WNOHANG) == $second) {
    $exited = 1;
    last;
  }
  sleep(0.1);
}

check('a second X10 server exits instead of replacing the first', $exited);
my $inode_after = (stat("$Dir/zmx10.sock"))[1];
check('the first server keeps its socket',
  defined($inode_after) && $inode_after == $first_inode);
check('the first server still answers', defined(zmx10_send("status\n")));
check('the duplicate says it did not start',
  read_file("$Dir/calls.log") =~ /Another X10 server is already running/);

# Stop whichever server owns the socket. If the duplicate won (the bug), this
# stops it and finish() stops the stranded first server.
zmx10_send("shutdown\n");
if (!$exited) {
  waitpid($second, 0);
} else {
  # The first server answered the shutdown, so reap it rather than signalling it.
  for (1 .. 50) {
    if (waitpid($Pid, WNOHANG) == $Pid) {
      $Pid = 0;
      last;
    }
    sleep(0.1);
  }
}
finish();
