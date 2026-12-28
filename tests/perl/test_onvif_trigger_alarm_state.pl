#!/usr/bin/perl
#
# zmonvif-trigger must read the ONVIF alarm-state vocabulary and every state
# item, not only IsMotion/State with true/1 and false/0. Tapo reports a
# detection as IsPeople=true next to IsVehicle=false, Axis/Hikvision use
# State=active/on/yes/001 to start an event and inactive/off/no to end one,
# and PropertyOperation=Deleted ends a topic even without a Data item.
#
# Run as: perl tests/perl/test_onvif_trigger_alarm_state.pl
#
use strict;
use warnings;
use FindBin;

my $root = $ENV{ZM_TEST_ROOT} || "$FindBin::Bin/../..";
my $file = "$root/scripts/zmonvif-trigger.pl.in";
open(my $fh, '<', $file) or die "Can't open $file: $!";
my $src = do { local $/; <$fh> };
close($fh);

sub extract {
  my ($name) = @_;
  $src =~ /^(sub \Q$name\E \{.*?^\})/ms or die "sub $name not found";
  return $1;
}

sub Debug {}
sub Warning {}

# The helpers do not exist in the version this test guards against. Extract
# them when present; the old handler does not call them, so the checks then
# show the behaviour difference instead of dying on a missing sub.
my $helpers = '';
if ( $src =~ /^sub onvif_value_is_inactive \{/m ) {
  $helpers = join("\n", map { extract($_) }
    qw(onvif_value_is_inactive onvif_state_item_name));
}

eval join("\n", $helpers, extract('handle_notification')) . "\n1;"
  or die $@;

package FakeZm;
sub new { return bless { calls => [] }, shift; }
sub monitors { return (4 => { Id => 4 }); }
sub eventOn { my $s = shift; push @{$s->{calls}}, join('/', 'on', @_); }
sub eventOff { my $s = shift; push @{$s->{calls}}, join('/', 'off', @_); }
package main;

my ($passes, $failures) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '<undef>') eq (defined $want ? $want : '<undef>')) {
    $passes++; print "ok - $name\n";
  } else {
    $failures++; print "NOT OK - $name: got '".(defined $got ? $got : '<undef>')
      ."' want '".(defined $want ? $want : '<undef>')."'\n";
  }
}

sub notify {
  my ($data, $operation) = @_;
  my $zm = FakeZm->new();
  handle_notification($zm, 4, 'tns1:RuleEngine/TPSmartEventDetector/TPSmartEvent',
    'T', { Rule => 'R' }, $data, $operation);
  return join(',', @{$zm->{calls}});
}

# The active words and a non-zero padded number start an event.
check('State active', notify({ State => 'active' }), 'on/4/100/R/T');
check('State on', notify({ State => 'on' }), 'on/4/100/R/T');
check('State yes', notify({ State => 'yes' }), 'on/4/100/R/T');
check('State 001', notify({ State => '001' }), 'on/4/100/R/T');

# The inactive words end it.
check('State inactive', notify({ State => 'inactive' }), 'off/4/100/R/T');
check('State off', notify({ State => 'off' }), 'off/4/100/R/T');
check('State no', notify({ State => 'no' }), 'off/4/100/R/T');

# A detection named in another state item, including next to an inactive one.
check('IsPeople', notify({ IsPeople => 'true' }), 'on/4/100/R/T');
check('IsVehicle false and IsPeople true',
  notify({ IsVehicle => 'false', IsPeople => 'true' }), 'on/4/100/R/T');
check('IsMotion false and IsPeople true',
  notify({ IsMotion => 'false', IsPeople => 'true' }), 'on/4/100/R/T');

# Items that describe the object are not the alarm state.
check('ObjectId only ignored', notify({ ObjectId => '17' }), '');
check('Count only ignored', notify({ Count => '3' }), '');
check('Direction only ignored', notify({ Direction => 'LeftToRight' }), '');

# A Deleted message ends the topic even when its data does not name a state.
check('Deleted without data', notify({}, 'Deleted'), 'off/4/100/R/T');
check('Deleted with unrelated data', notify({ Count => '0' }, 'Deleted'), 'off/4/100/R/T');
check('Changed true still starts', notify({ IsMotion => 'true' }, 'Changed'), 'on/4/100/R/T');
check('Initialized true still starts', notify({ IsMotion => 'true' }, 'Initialized'), 'on/4/100/R/T');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
