#!/usr/bin/perl
# Monitor Activation/AlarmInput/AlarmOutput codes are X10 unit codes.  A code
# written with a leading zero ("05") must name the same unit as "5", otherwise
# the task list is stored under a different key and X10 events for unit 5 never
# reach it.
use strict;
use warnings;
use FindBin;
use Cwd;
require "$FindBin::Bin/zmx10_harness.pl";
our $Dir;

# Run against another copy of the template (e.g. the original from git)
# without changing the harness or the worktree: ZMX10_SRC replaces just the
# template read.
my $harness_read_file = \&read_file;
{
  no warnings 'redefine';
  *read_file = sub {
    my $path = shift;
    return $harness_read_file->($ENV{ZMX10_SRC})
      if $ENV{ZMX10_SRC} && $path =~ m{/scripts/zmx10\.pl\.in$};
    return $harness_read_file->($path);
  };
}

sub call_lines {
  my $pat = shift;
  return grep { /^\Q$pat\E\b/ } split(/\n/, read_file("$Dir/calls.log"));
}

sub restart_with {
  my (%opt) = @_;
  zmx10_stop();
  system('rm', '-rf', $Dir) if $Dir;
  zmx10_start(rows => [ {
    Id=>1, Name=>'m1',
    Activation=>$opt{activation} // '',
    AlarmInput=>$opt{alarm_input} // '',
    AlarmOutput=>$opt{alarm_output} // '',
  } ]);
  sleep(1);
}

# Activation '05': an X10 ON for unit 5 must start the monitor.
restart_with(activation=>'05');
zmx10_event('A 5 ON');
sleep(1);
check("Activation '05' responds to X10 unit 5", zmx10_calls('ENABLE') == 1);

# AlarmInput '05': an X10 ON for unit 5 must trigger the alarm.
restart_with(alarm_input=>'05');
zmx10_event('A 5 ON');
sleep(1);
check("AlarmInput '05' responds to X10 unit 5", zmx10_calls('TRIGGER_ON') == 1);

# AlarmOutput '05': the device is unit 5 and is switched on when the alarm
# starts, not left as a separate unit named "05".
restart_with(alarm_output=>'05');
sleep(1);                 # first poll records the initial state
zmx10_set_state(3);
sleep(1.5);
my @new = call_lines('APPLIANCE_NEW');
check("AlarmOutput '05' constructs unit 5", @new == 1 && $new[0] eq 'APPLIANCE_NEW 5');
my @on = call_lines('APPLIANCE_ON');
check("AlarmOutput '05' switches unit 5 on", @on == 1 && $on[0] eq 'APPLIANCE_ON 5');

finish();
