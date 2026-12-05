#!/usr/bin/perl
# zmMemAttach creates the SysV shared-memory segment when it does not exist yet.
# That segment is shared with the C++ daemons and zms, which may run as another
# member of the same group, so it has to be group read/write (0660). It used to
# be 0777, letting any local user shmat the segment and read or steer the
# monitor. This creates a real segment, reads its mode back and removes it.
use strict;
use warnings;
use FindBin;
use IPC::SysV qw(IPC_RMID);
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

BEGIN {
  $INC{'ZoneMinder/Base.pm'} = 1;
  $INC{'ZoneMinder/Config.pm'} = 1;
  $INC{'ZoneMinder/Logger.pm'} = 1;
  package ZoneMinder::Base;
  our $VERSION = '0';
  package ZoneMinder::Config;
  our %Config = (ZM_SHM_KEY => '0x5e5e0000');
  sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Logger;
  sub import {
    no strict 'refs';
    my $caller = caller();
    *{$caller.'::'.$_} = sub { return 1; } for qw(Debug Info Warning Error Fatal);
  }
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

# The mode the kernel recorded for a segment
sub segment_mode {
  my ($id) = @_;
  open(my $fh, '<', '/proc/sysvipc/shm') or return undef;
  while (my $line = <$fh>) {
    my @fields = split(' ', $line);
    return oct($fields[2]) & 0777 if $fields[1] eq $id;
  }
  return undef;
}

if (!-r '/proc/sysvipc/shm') {
  print "skip - needs /proc/sysvipc/shm\n";
  exit(0);
}

# A monitor id from the pid keeps clear of other segments
my $monitor = {Id => 0x8000 | ($$ & 0x7fff)};
my $original_umask = umask(0077);
my $ok = ZoneMinder::Memory::Shared::zmMemAttach($monitor, 4096);
umask($original_umask);

check('zmMemAttach succeeds', $ok ? 1 : 0, 1);
my $id = $monitor->{ShmId};
if (defined $id) {
  my $mode = segment_mode($id);
  shmctl($id, IPC_RMID, 0) or print "could not remove segment $id: $!\n";
  check('segment mode is 0660 even under a restrictive umask',
    defined $mode ? sprintf('%o', $mode) : undef, '660');
}

exit($failures ? 1 : 0);
