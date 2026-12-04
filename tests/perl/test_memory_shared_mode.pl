#!/usr/bin/perl
# zmMemAttach creates the SysV shared-memory segment when it does not exist yet.
# That segment is shared with the C++ daemons and zms, which may run as another
# member of the same group, so it has to be group read/write (0660). It used to
# be 0777, letting any local user shmat the segment and read or steer the
# monitor. The caller's umask must not strip the group bits and must be put back
# afterwards, the same way OpenMonitorMapFile handles the mmap file. shmget is
# stubbed so the test never creates a kernel segment.
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  package ZoneMinder::Base;
  our $VERSION = '0';
  package ZoneMinder::Config;
  our %Config = (ZM_SHM_KEY => '0x7a0000');
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = sub { return 1; } for qw(Debug Info Warning Error Fatal);
  }
  $main::shmget_calls = [];
  $main::shmget_umask = undef;
  *CORE::GLOBAL::shmget = sub {
    my ($key, $size, $mode) = @_;
    push @{$main::shmget_calls}, [$key, $size, $mode];
    $main::shmget_umask = umask();
    return 4242;
  };
}

require ZoneMinder::Memory::Shared;

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '') eq (defined $want ? $want : '')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print '  got:  '.(defined $got ? $got : '(undef)')."\n";
    print '  want: '.(defined $want ? $want : '(undef)')."\n";
  }
}

my $original_umask = umask(0022);
my $monitor = {Id => 7};
my $ok = ZoneMinder::Memory::Shared::zmMemAttach($monitor, 4096);
my $umask_after = umask();
umask($original_umask);

check('zmMemAttach succeeds', $ok ? 1 : 0, 1);
check('zmMemAttach records the segment id', $monitor->{ShmId}, 4242);
check('zmMemAttach records the key', $monitor->{ShmKey}, 0x7a0007);
check('shmget was called once', scalar(@{$main::shmget_calls}), 1);

my ($key, $size, $mode) = @{ $main::shmget_calls->[0] || [] };
check('shmget uses the monitor key', $key, 0x7a0007);
check('shmget uses the requested size', $size, 4096);
check('shmget sets IPC_CREAT', $mode & 01000, 01000);
check('segment mode is 0660, not owner-only or world-writable', $mode & 0777, 0660);
check('segment has no world permissions', $mode & 0007, 0);
check('umask is zeroed while creating the segment', $main::shmget_umask, 0);
check('umask is restored after creating the segment', $umask_after, 0022);

$main::shmget_calls = [];
ZoneMinder::Memory::Shared::zmMemAttach($monitor, 4096);
check('an already attached monitor does not shmget again',
  scalar(@{$main::shmget_calls}), 0);

exit($failures ? 1 : 0);
