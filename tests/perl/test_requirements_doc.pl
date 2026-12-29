#!/usr/bin/env perl
# Checks parts of docs/installationguide/requirements.rst: the five enforced
# versions against the build files, that its two oldest distros are still in the
# package builds, and that it lists every non-core Perl module that a use or
# require line names. It does not check the PHP extensions, libraries, programs
# or recommended versions.
#
# Run: perl tests/perl/test_requirements_doc.pl
use strict;
use warnings;
use File::Find;
use FindBin;
use Module::CoreList;
use Test::More;

my $root = "$FindBin::Bin/../..";

sub slurp {
  my $path = shift;
  open(my $fh, '<', "$root/$path") or die "$path: $!";
  local $/;
  return scalar <$fh>;
}

my $doc = slurp('docs/installationguide/requirements.rst');
my $cmake = slurp('CMakeLists.txt');

sub enforced {
  my $component = shift;
  return $doc =~ /^\Q$component\E {2,}(.+?) {2,}/m ? $1 : undef;
}

my ($php) = slurp('web/composer.json') =~ /"php":\s*">=([\d.]+)"/;
is(enforced('PHP'), $php, 'PHP version matches web/composer.json');
my ($cmake_min) = $cmake =~ /^cmake_minimum_required\(VERSION (\d+(?:\.\d+)+)/m;
is(enforced('CMake'), $cmake_min, 'CMake version matches CMakeLists.txt');
my ($cxx) = $cmake =~ /^set\(CMAKE_CXX_STANDARD (\d+)\)/m;
is(enforced('C++ compiler'), "C++$cxx", 'C++ standard matches CMakeLists.txt');
my ($avutil) = $cmake =~ /^find_package\(FFMPEG (\d+\.\d+)/m;
is(enforced('FFmpeg'), "libavutil $avutil", 'FFmpeg version matches CMakeLists.txt');
my ($gsoap) = $cmake =~ /^find_package\(GSOAP ([\d.]+)/m;
is(enforced('gSOAP (optional)'), $gsoap, 'gSOAP version matches CMakeLists.txt');

my $page = 'docs/installationguide/requirements.rst';
ok(slurp('.github/workflows/build-deb-packages.yml') =~ /"ubuntu:22\.04"/, "Ubuntu 22.04 is still built, or update $page");
ok(slurp('.github/workflows/build-rpm-packages.yml') =~ /"rockylinux:8"/, "Enterprise Linux 8 is still built, or update $page");

my %used;
find({ no_chdir => 1, wanted => sub {
  return unless /\.(?:pl|pm)(?:\.in)?$/;
  open(my $fh, '<', $_) or die "$_: $!";
  while (my $line = <$fh>) {
    last if $line =~ /^__END__/;
    $used{$1} = 1 if $line =~ /^\s*(?:use|require)\s+([A-Z]\w*(?:::\w+)*)/;
  }
} }, "$root/scripts", "$root/onvif");

my %seen;
foreach my $module (sort keys %used) {
  next if $module =~ /^(?:ZoneMinder|ONVIF|WSDiscovery\w*|WSNotification\w*|WSSecurity\w*)(?:::|$)/;
  # Class::Std::Fast::Storable and SOAP::WSDL::* come with these two.
  $module =~ s/^(Class::Std::Fast|SOAP::WSDL)::.*/$1/;
  next if Module::CoreList::is_core($module);
  next if $seen{$module}++;
  ok($doc =~ /``\Q$module\E``/, "$module is listed in $page");
}

done_testing();
