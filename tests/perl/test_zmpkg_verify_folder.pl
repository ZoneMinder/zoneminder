#!/usr/bin/perl
#
# zmpkg.pl runs as root and makes its temporary folders, some of them inside folders that
# belong to the web user. The web user could swap a new folder for a symlink before the
# chown and be given whatever the link led to. refs GHSA-gvp6-7cp4-p493
#
# Runs the real verifyFolder, with a mkdir that makes the swap and a chown that only records
# what it was asked to change.
# Run as: perl tests/perl/test_zmpkg_verify_folder.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use Fcntl;

my ($swap, @chowned);
BEGIN {
  *CORE::GLOBAL::mkdir = sub {
    my $made = CORE::mkdir($_[0], $_[1]);
    $swap->($_[0]) if $made and $swap;
    return $made;
  };
  *CORE::GLOBAL::chown = sub {
    my ($uid, $gid, @files) = @_;
    push @chowned, join(':', (stat($_))[0, 1]) foreach @files;
    return scalar @files;
  };
}

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  $failures++ if !$ok;
}

my $source = do {
  my $path = "$FindBin::Bin/../../scripts/zmpkg.pl.in";
  open(my $fh, '<', $path) or die "Can't open $path: $!";
  local $/;
  <$fh>;
};
my ($sub) = $source =~ /^(sub verifyFolder \{.*?^\} # end sub verifyFolder)/ms or die 'Could not find verifyFolder';

my ($other) = grep { getpwnam($_) } qw(nobody www-data daemon);
our %Config = (ZM_WEB_USER => $other, ZM_WEB_GROUP => (getgrgid((getpwnam($other))[3]))[0]);
sub Debug {}
sub Warning {}
sub Fatal { die "Fatal: $_[0]\n"; }
eval $sub;
die $@ if $@;

my $dir = tempdir(CLEANUP => 1);
CORE::mkdir("$dir/target");
sub id { return join(':', (stat($_[0]))[0, 1]); }

eval { verifyFolder("$dir/new") };
check('a missing folder is made', (-d "$dir/new" and !$@));
check('and given to the web user', (@chowned == 1 and $chowned[0] eq id("$dir/new")));

@chowned = ();
eval { verifyFolder("$dir/new") };
check('a folder that is there is left alone', (!@chowned and !$@));

$swap = sub { rmdir($_[0]) or die $!; symlink("$dir/target", $_[0]) or die $!; };
eval { verifyFolder("$dir/link") };
check('a symlink put in its place is not followed', !@chowned);
check('and zmpkg.pl stops', $@ =~ /^Fatal: /);

@chowned = ();
$swap = sub { rmdir($_[0]) or die $!; open(my $fh, '>', $_[0]) or die $!; };
eval { verifyFolder("$dir/file") };
check('nor is a file changed', !@chowned);
check('and zmpkg.pl stops for that too', $@ =~ /^Fatal: /);

print "\n", ($failures ? "$failures failed\n" : "all passed\n");
exit($failures ? 1 : 0);
