#!/usr/bin/perl
# When the zmdc.pl server cannot write its pid file it dies before the log is
# set up, so the message on stderr is all an admin gets. It has to say why.
#
# Runs zmdc.pl from the template with stub ZoneMinder modules and a pid file in
# a directory that does not exist. Takes about 10 seconds: the client waits for
# the server that never starts.
use strict;
use warnings;
use FindBin;
use Cwd qw(abs_path);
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
  my ($path, $content, $mode) = @_;
  open(my $fh, '>', $path) or die "Can't write $path: $!";
  print $fh $content;
  close($fh);
  chmod($mode, $path) if $mode;
}

my $dir = tempdir(CLEANUP => 1);
($dir) = abs_path($dir) =~ /^(.*)$/;
make_path("$dir/lib/ZoneMinder", "$dir/lib/Sys", "$dir/bin", "$dir/path", "$dir/socks");

write_file("$dir/lib/ZoneMinder.pm", <<"EOM");
package ZoneMinder::Base;
use constant ZM_VERSION => '0';
package ZoneMinder::Logger;
use constant { DEBUG=>1, INFO=>0, WARNING=>-1, ERROR=>-2, FATAL=>-3 };
package ZoneMinder::Server;
sub new { return bless({}, \$_[0]); }
sub Id { return undef; }
BEGIN { \$INC{'ZoneMinder/Server.pm'} = 1; }
package ZoneMinder;
our %Config = (ZM_PATH_SOCKS => '$dir/socks', ZM_PATH_BIN => '$dir/bin', ZM_SERVER_ID => '', ZM_MAX_RESTART_DELAY => 600);
sub import {
  no strict 'refs';
  my \$caller = caller();
  *{\$caller.'::Config'} = \\%Config;
  *{\$caller.'::ZM_PID'} = sub () { '$dir/missing/zm.pid' };
  *{\$caller.'::'.\$_} = sub { 1 } for qw(Debug Info Warning Error logInit logReinit logTerm zmDbConnect zmDbDisconnect);
  *{\$caller.'::Fatal'} = sub { exit(1) };
}
1;
EOM
write_file("$dir/lib/Sys/MemInfo.pm", "package Sys::MemInfo;\nuse Exporter 'import';\nour \@EXPORT_OK = qw(totalmem freemem totalswap freeswap);\n1;\n");
# zmdc kills every ZoneMinder daemon by name when its server starts; keep that
# away from any real ones.
write_file("$dir/path/$_", "#!/bin/sh\nexit 0\n", 0755) for qw(killall pkill);

my $src = do {
  open(my $fh, '<', "$FindBin::Bin/../../scripts/zmdc.pl.in") or die "Can't open zmdc.pl.in: $!";
  local $/;
  <$fh>;
};
$src =~ s/\@PERL_EXECUTABLE\@/$^X/g;
$src =~ s/\@EXTRA_PERL_LIB\@//g;
$src =~ s/\@ZM_SCRIPT_PATH\@/$dir\/path/g;
$src =~ s/\@HOST_OS\@/Linux/g;
write_file("$dir/zmdc.pl", $src);

my $out = qx($^X -T -I$dir/lib $dir/zmdc.pl startup 2>&1);
$out = '' if !defined $out;
my ($line) = grep { /^Can't open pid file/ } split(/\n/, $out);
$line = '' if !defined $line;
check('the server names the pid file it could not open',
  $line =~ m{\Q$dir\E/missing/zm\.pid} ? 'yes' : "no ($line)", 'yes');
check('the server gives the reason',
  $line =~ /No such file or directory/ ? 'yes' : "no ($line)", 'yes');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
