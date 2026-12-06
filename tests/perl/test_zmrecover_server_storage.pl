#!/usr/bin/perl
# zmrecover without --storage_id or --server_id used to recover every storage
# area, including those owned by another server. If the other server uses the
# same default path string this host scans its own directory and files events
# under the other server's StorageId; otherwise it only logs a chdir failure.
# With ZM_SERVER_ID set the default must be this server's areas plus unassigned
# ones, as zmaudit does.
#
# Runs the generated zmrecover.pl against a stubbed database and fake storage
# trees. A storage area's Path() prints its name when the script walks it.
#
# perl tests/perl/test_zmrecover_server_storage.pl

use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);
use File::Path qw(make_path);

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ($got eq $want) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  $got\n  want: $want\n";
  }
}

sub write_file {
  my ($path, $content) = @_;
  open(my $fh, '>', $path) or die "Can't write $path: $!";
  print $fh $content;
  close($fh);
}

my $dir = tempdir(CLEANUP => 1);
make_path("$dir/lib/ZoneMinder", "$dir/run", "$dir/storage/local", "$dir/storage/unassigned", "$dir/storage/remote");

write_file("$dir/lib/ZoneMinder.pm", <<'EOM');
package ZoneMinder;
use ZoneMinder::Base;
our %Config = (ZM_SERVER_ID => 2);
sub import {
  no strict 'refs';
  my $caller = caller();
  *{$caller.'::'.$_} = sub { 1 } for qw(logInit Debug Info Warning Error Fatal);
  *{$caller.'::zmDbConnect'} = sub { 1 };
  *{$caller.'::ZM_PID'} = sub () { '/nonexistent/zm.pid' };
  *{$caller.'::Config'} = \%Config;
}
1;
EOM
write_file("$dir/lib/DBI.pm", "package DBI;\n1;\n");
write_file("$dir/lib/ZoneMinder/Base.pm", "package ZoneMinder::Base;\nuse constant ZM_VERSION => '0';\n1;\n");
write_file("$dir/lib/ZoneMinder/Monitor.pm", <<'EOM');
package ZoneMinder::Monitor;
sub find { return (); }
1;
EOM
write_file("$dir/lib/ZoneMinder/Event.pm", <<'EOM');
package ZoneMinder::Event;
sub FALLBACK_ID_MIN () { 1000000000000000 }
sub is_fallback_id { 0 }
sub find_one { return 0; }
sub new { return bless({}, 'ZoneMinder::Event'); }
sub DESTROY { }
1;
EOM
write_file("$dir/lib/ZoneMinder/Storage.pm", <<EOM);
package ZoneMinder::Storage;
sub find {
  shift; my %a = \@_;
  my \@s = (
    bless({ Id => 1, Name => 'local', Path => '$dir/storage/local', ServerId => 2 }, 'ZoneMinder::Storage'),
    bless({ Id => 2, Name => 'unassigned', Path => '$dir/storage/unassigned', ServerId => 0 }, 'ZoneMinder::Storage'),
    bless({ Id => 3, Name => 'remote', Path => '$dir/storage/remote', ServerId => 3 }, 'ZoneMinder::Storage'),
  );
  \@s = grep { \$_->{ServerId} == \$a{ServerId} } \@s if defined \$a{ServerId};
  return \@s;
}
sub Id { return \$_[0]{Id}; }
sub Name { return \$_[0]{Name}; }
sub Path { print "path \$_[0]{Name}\\n"; return \$_[0]{Path}; }
sub ServerId { return \$_[0]{ServerId}; }
sub Server { return bless({Name => 'srv'}, 'ZoneMinder::Server'); }
package ZoneMinder::Server;
sub Name { return \$_[0]{Name}; }
1;
EOM

my $source = do {
  open(my $fh, '<', "$FindBin::Bin/../../scripts/zmrecover.pl.in") or die "Can't open zmrecover.pl.in: $!";
  local $/;
  <$fh>;
};
$source =~ s/\@PERL_EXECUTABLE\@/$^X/g;
$source =~ s/\@EXTRA_PERL_LIB\@//g;
$source =~ s/\@ZM_RUNDIR\@/$dir\/run/g;
$source =~ s/\@ZM_SCRIPT_PATH\@/\/usr\/bin:\/bin/g;
write_file("$dir/zmrecover.pl", $source);

my $out = qx($^X -T -I$dir/lib $dir/zmrecover.pl --report 2>&1 </dev/null);

check('default visits this server storage area', $out =~ /^path local$/m ? 'visited' : 'skipped', 'visited');
check('default visits unassigned storage area', $out =~ /^path unassigned$/m ? 'visited' : 'skipped', 'visited');
check('default skips another server storage area', $out =~ /^path remote$/m ? 'visited' : 'skipped', 'skipped');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);