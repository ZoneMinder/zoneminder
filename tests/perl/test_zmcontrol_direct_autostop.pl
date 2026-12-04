#!/usr/bin/perl
#
# zmcontrol.pl --protocol (direct mode) put the --autostop flag straight into
# Monitor->{AutoStopTimeout}. Control modules read that value as microseconds,
# because loadMonitor() converts the monitor's decimal-second setting. With the
# flag the module therefore saw 1 microsecond (and Uniview's int(1/1000) made
# it 0), so autostop stopped the camera immediately instead of after 1 second.
#
# Run as: perl tests/perl/test_zmcontrol_direct_autostop.pl
# ZMCONTROL_SRC may point at another copy of zmcontrol.pl.in to run it instead.
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '(undef)') eq (defined $want ? $want : '(undef)')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print '  got:  '.(defined $got ? $got : '(undef)')."\n";
    print '  want: '.(defined $want ? $want : '(undef)')."\n";
  }
}

my $dir = tempdir(CLEANUP => 1);
make_path("$dir/lib/ZoneMinder/Control", "$dir/lib/JSON");
my $seen = "$dir/seen.log";

# Just enough of ZoneMinder for direct mode: no database, no socket.
open(my $fh, '>', "$dir/lib/ZoneMinder.pm") or die $!;
print $fh <<"EOS";
package ZoneMinder;
use strict;
use warnings;
use Exporter 'import';
our \@EXPORT = qw(\%Config logInit Debug Info Warning Error Fatal runCommand jsonEncode);
our \%Config = ();
sub logInit {}
sub Debug {}
sub Info {}
sub Warning {}
sub Error {}
sub Fatal { die \@_; }
sub runCommand { return ''; }
sub jsonEncode { return ''; }
1;
EOS
close($fh);

# JSON::MaybeXS is imported at the top of the script but is not used in direct
# mode, so provide it only where it is not installed.
if (!eval { require JSON::MaybeXS; 1 }) {
  open($fh, '>', "$dir/lib/JSON/MaybeXS.pm") or die $!;
  print $fh <<'EOS';
package JSON::MaybeXS;
use strict;
use warnings;
sub import { no strict 'refs'; my $c = caller; *{"${c}::decode_json"} = sub { die 'not used' }; *{"${c}::encode_json"} = sub { die 'not used' }; }
1;
EOS
  close($fh);
}

# A module that uses the timeout the way the real control modules do: the
# autostop parameter is a flag multiplied by the monitor timeout in
# microseconds (Uniview and HikVision do exactly this).
open($fh, '>', "$dir/lib/ZoneMinder/Control/Fake.pm") or die $!;
print $fh <<"EOS";
package ZoneMinder::Control::Fake;
use strict;
use warnings;
sub open { return 1; }
sub close {}
sub moveConUp {
  my (\$self, \$params) = \@_;
  my \$flag = defined \$params->{autostop} ? \$params->{autostop} : 0;
  my \$timeout = \$self->{Monitor}{AutoStopTimeout};
  my \$duration = \$flag * \$timeout;
  open(my \$o, '>', '$seen') or die \$!;
  print \$o "flag=\$flag timeout=\$timeout ms=".int(\$duration/1000)."\\n";
  close(\$o);
  return 1;
}
1;
EOS
close($fh);

my $src = $ENV{ZMCONTROL_SRC} // "$FindBin::Bin/../../scripts/zmcontrol.pl.in";
open(my $in, '<', $src) or die "$src: $!";
my $script = do { local $/; <$in> };
close($in);
$script =~ s/\@PERL_EXECUTABLE\@/$^X/;
$script =~ s/\@EXTRA_PERL_LIB\@/use lib '$dir\/lib';/;
$script =~ s/\@ZM_SCRIPT_PATH\@/\/usr\/bin:\/bin/;
open(my $out, '>', "$dir/zmcontrol.pl") or die $!;
print $out $script;
close($out);

my @inc = map { ('-I', $_) } @INC;
my $output = `$^X -T @inc $dir/zmcontrol.pl --protocol Fake --command moveConUp --autostop 2>&1`;
my $status = $? >> 8;
check('direct mode runs the command', $status, 0);
check('direct mode reports no error', $output =~ /Fatal|Failed|error/i ? 0 : 1, 1);

my $got = -e $seen ? do { local (@ARGV, $/) = ($seen); <> } : '';
chomp $got if defined $got;
check('the autostop flag is still passed to the module', $got =~ /flag=1 / ? 1 : 0, 1);
check('the module sees a one second timeout in microseconds',
  $got =~ /timeout=1000000 / ? 1 : 0, 1);
check('the module calculates a one second (1000 ms) autostop delay',
  $got =~ /ms=1000$/ ? 1 : 0, 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
