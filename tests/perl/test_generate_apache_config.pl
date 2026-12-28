#!/usr/bin/perl
#
# utils/generate_apache_config.pl writes an Apache virtual host. Without a port
# range it must not emit an empty Listen line or an empty port, and the API
# rewrite rules must keep the $1 that passes the request path on.
# Set GENERATE_APACHE_CONFIG to test another copy of the script.
#
# Run as: perl tests/perl/test_generate_apache_config.pl
#
use strict;
use warnings;
use FindBin;
use File::Temp qw(tempdir);

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  if ($ok) { print "ok - $name\n"; }
  else { $failures++; print "FAIL - $name\n"; }
}

my $script = $ENV{GENERATE_APACHE_CONFIG} || "$FindBin::Bin/../../utils/generate_apache_config.pl";
my $dir = tempdir(CLEANUP => 1);

sub generate {
  my @args = @_;
  my $out = "$dir/out.conf";
  unlink($out);
  my $rc = system("'$^X' '$script' --output='$out' @args >'$dir/stdout' 2>'$dir/stderr'");
  my ($conf, $err) = ('', '');
  if (open(my $fh, '<', $out)) { local $/; $conf = <$fh>; close($fh); }
  if (open(my $fh, '<', "$dir/stderr")) { local $/; $err = <$fh>; close($fh); }
  return ($rc >> 8, $conf, $err);
}

my ($rc, $conf, $err) = generate();
check('no ports: exits 0', $rc == 0);
check('no ports: no warnings', $err eq '');
check('no ports: no Listen line', $conf !~ /^Listen\b/m);
check('no ports: virtual host listens on 80 only', $conf =~ /^<VirtualHost \*:80>$/m);

($rc, $conf, $err) = generate('--min_port=9000', '--max_port=9002');
check('port range: Listen line for each port', join(',', $conf =~ /^Listen (\d+) http$/mg) eq '9000,9001,9002');
check('port range: virtual host lists every port', $conf =~ /^<VirtualHost \*:80 \*:9000 \*:9001 \*:9002>$/m);

($rc, $conf, $err) = generate('--min_port=9000');
check('only min_port: refused', $rc != 0 && $conf eq '');
($rc, $conf, $err) = generate('--max_port=9000');
check('only max_port: refused', $rc != 0 && $conf eq '');

($rc, $conf, $err) = generate();
check('api rewrite keeps the request path', $conf =~ m{^\s*RewriteRule \(\.\*\) app/webroot/\$1 \[L\]$}m);
check('api/app rewrite keeps the request path', $conf =~ m{^\s*RewriteRule \(\.\*\) webroot/\$1 \[L\]$}m);

($rc, $conf, $err) = generate('--protocol=https', '--server_name=zm.example.com');
check('https: virtual host listens on 443', $conf =~ /^<VirtualHost \*:443>$/m);
check('https: certificate paths use the server name', $conf =~ m{/etc/letsencrypt/live/zm\.example\.com/fullchain\.pem});

print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
