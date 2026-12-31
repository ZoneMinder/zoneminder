#!/usr/bin/perl
#
# zmupdate.pl moves old path settings from the database into conf.d/zmcustom.conf, as root.
# A value with a newline wrote extra settings into that file, and the Debian postinst reads
# conf.d as shell. Only plain paths may be written. refs GHSA-56rw-4h2p-pxh3
#
# Runs the real migratePaths from the template.
# Run as: perl tests/perl/test_zmupdate_migrate_paths.pl
#
use strict;
use warnings;
use version;
use FindBin;
use File::Temp qw(tempdir);

my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

my $source = do {
  my $path = "$FindBin::Bin/../../scripts/zmupdate.pl.in";
  open(my $fh, '<', $path) or die "Can't open $path: $!";
  local $/;
  <$fh>;
};
my ($sub) = $source =~ /^(sub migratePaths \{.*?^\}\n)/ms or die 'Could not find migratePaths';

my $dir = tempdir(CLEANUP => 1);
$sub =~ s/\@ZM_CONFIG_SUBDIR\@/$dir/g;
$sub =~ s/\@ZM_WEB_GROUP\@/nogroup/g;
$sub =~ s/\@(ZM_\w+)\@/default-$1/g;

use constant ZM_VERSION => '1.36.38';
our %Config;
my @warnings;
sub Warning { push @warnings, $_[0]; }
eval $sub;
die $@ if $@;

sub migrated {
  my (%values) = @_;
  %Config = (
    ZM_DYN_DB_VERSION => '1.30.4', ZM_DIR_EVENTS => 'events', ZM_DIR_IMAGES => 'images',
    ZM_DIR_SOUNDS => 'sounds', ZM_PATH_ZMS => 'default-ZM_PATH_ZMS', ZM_PATH_MAP => '/dev/shm',
    ZM_PATH_SOCKS => 'default-ZM_SOCKDIR', ZM_PATH_LOGS => 'default-ZM_LOGDIR',
    ZM_PATH_SWAP => 'default-ZM_TMPDIR', ZM_PATH_ARP => '', %values);
  unlink "$dir/zmcustom.conf";
  @warnings = ();
  {
    # migratePaths tells the console what it does
    open(my $null, '>', '/dev/null') or die $!;
    my $old = select($null);
    local $SIG{__WARN__} = sub {}; # no nogroup on some systems
    migratePaths();
    select($old);
  }
  open(my $fh, '<', "$dir/zmcustom.conf") or return 'no file';
  my @lines = grep { /\S/ and !/^#/ } <$fh>;
  chomp @lines;
  return join('|', sort @lines);
}

check('defaults write nothing', migrated(), 'no file');
check('a moved events folder is kept',
  migrated(ZM_DIR_EVENTS => '/mnt/cctv-1/events_2.d'), 'ZM_DIR_EVENTS=/mnt/cctv-1/events_2.d');
check('several values are kept',
  migrated(ZM_PATH_ZMS => '/cgi-bin/nph-zms', ZM_PATH_ARP => '/usr/sbin/arp', ZM_DIR_IMAGES => 'pics'),
  'ZM_DIR_IMAGES=pics|ZM_PATH_ARP=/usr/sbin/arp|ZM_PATH_ZMS=/cgi-bin/nph-zms');
check('without a warning', scalar @warnings, 0);

foreach my $value ("images\nZM_WEB_USER=root", "images\n", "\nZM_WEB_USER=root", "images\rZM_WEB_USER=root",
    '$(id)', '`id`', '/x;id', '/x id', '/x"', "/x'", '/x&id', '/x|id', '/x\\y', '/x#y') {
  (my $name = $value) =~ s/\n/\\n/g;
  $name =~ s/\r/\\r/g;
  check("'$name' is not written", migrated(ZM_DIR_IMAGES => $value), 'no file');
  check('and is warned about', scalar @warnings, 1);
}
check('a bad value does not lose the good one',
  migrated(ZM_DIR_IMAGES => "x\ny=z", ZM_DIR_EVENTS => '/mnt/events'), 'ZM_DIR_EVENTS=/mnt/events');

# Newer installs no longer have these rows, so there is nothing to migrate or warn about.
check('a setting that is not there is not written', migrated(ZM_PATH_LOGS => undef), 'no file');
check('and is not warned about', scalar @warnings, 0);

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
