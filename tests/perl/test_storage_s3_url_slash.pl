#!/usr/bin/perl
#
# An s3fs Url that ends in a slash after the bucket name,
#   s3fs://id:secret@s3.ca-central-1.amazonaws.com/bucket-name/
# is the same storage as the one without it. Storage::s3() used to refuse it
# ("Failed to parse s3fs url") and no S3 client was built, so every upload and
# delete for the storage area failed.
#
# Net::Amazon::S3 and the ZoneMinder modules Storage.pm loads are stubbed, so
# neither a database nor S3 is needed.
#
# Run as: perl tests/perl/test_storage_s3_url_slash.pl
#
use strict;
use warnings;
use FindBin;
use lib "$FindBin::Bin/../../scripts/ZoneMinder/lib";

my @warnings;
BEGIN {
  $INC{$_} = 1 for qw(ZoneMinder/Base.pm ZoneMinder/Object.pm ZoneMinder/Server.pm
    ZoneMinder/General.pm ZoneMinder/Config.pm ZoneMinder/Logger.pm ZoneMinder/Database.pm
    Net/Amazon/S3.pm Net/Amazon/S3/Vendor/Generic.pm);
  package ZoneMinder::Object; sub new { bless {}, shift }
  package ZoneMinder::Config; our %Config = (); sub import { no strict 'refs'; *{caller().'::Config'} = \%Config; }
  package ZoneMinder::Database; sub import {}
  package ZoneMinder::Logger;
  sub import {
    no strict 'refs';
    my $c = caller();
    *{$c.'::'.$_} = sub { 1 } for qw(Debug Info Error Fatal urlForLog);
    *{$c.'::Warning'} = sub { push @warnings, @_ };
  }
  package Net::Amazon::S3; sub new { my ($class, $args) = @_; bless { %$args }, $class }
  package Net::Amazon::S3::Vendor::Generic; sub new { my ($class, %args) = @_; bless { %args }, $class }
}
use ZoneMinder::Storage;

my $passes = 0;
my $failures = 0;
sub check {
  my ($name, $ok, $detail) = @_;
  if ($ok) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n";
    print "  $detail\n" if defined $detail;
  }
}

sub storage_for {
  my $Storage = bless { Type => 's3fs', Url => shift }, 'ZoneMinder::Storage';
  @warnings = ();
  my $s3 = $Storage->s3();
  return ($Storage, $s3);
}

my $base = 's3fs://id:secret@s3.ca-central-1.amazonaws.com/bucket-name';
for my $case (
  [ $base,            'bucket-name', '' ],
  [ $base.'/',        'bucket-name', '' ],
  [ $base."/ ",       'bucket-name', '' ],
  [ $base."/events ", 'bucket-name', 'events/' ],
  [ $base.'/events',  'bucket-name', 'events/' ],
  [ $base.'/events/', 'bucket-name', 'events/' ],
) {
  my ($url, $bucket, $subpath) = @$case;
  my ($Storage, $s3) = storage_for($url);
  check("$url builds an S3 client", defined $s3 && !@warnings, "warnings: @warnings");
  check("$url uses bucket $bucket", ($Storage->{aws_bucket} // '') eq $bucket, "got '".($Storage->{aws_bucket} // '')."'");
  check("$url has prefix '$subpath'", $Storage->aws_subpath() eq $subpath, "got '".$Storage->aws_subpath()."'");
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
