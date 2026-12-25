#!/usr/bin/env perl
#
# ZoneMinder ONVIF specification text stripper
#
# Copyright (C) 2026 ZoneMinder Inc
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either version 2
# of the License, or (at your option) any later version.
#
# wsdl2perl.pl and wsdl2h copy the documentation out of the WSDL and XSD files
# they read into the comments of the code they generate. The ONVIF and OASIS
# files may not be modified, so that text cannot be shipped under ZoneMinder's
# license. Run this over onvif/proxy/lib and src/bindings.h after regenerating
# them. It only touches comments and POD.
#
# usage: strip-spec-text.pl [--check] <file or directory>...
#   --check  change nothing, list the files that still have such text, exit 1

use strict;
use warnings;
use File::Find;

# POD written by SOAP::WSDL. The copied text sits between two lines that the
# generator writes itself: after the namespace of a type, after the name of an
# attribute, and between the name of a method and its return type.
sub strip_pod {
  my ($text) = @_;
  # Lines SOAP::WSDL writes in the same places, which are not copied text.
  my $own = qr/=|\s*\$|Note: The name of this property|This clase is derived from|This type class is|This XML Element type class|This attribute is of type/i;
  my $drop = sub { my ($head, $body) = @_; return $head.($body =~ /\S/ ? "\n" : $body) };
  $text =~ s{^(.* from the namespace \S+\.\n)((?:(?!$own).*\n)+)}{$drop->($1, $2)}gme;
  $text =~ s{^(=item \* .*\n)((?:(?!$own).*\n)+)}{$drop->($1, $2)}gme;
  $text =~ s{^(=head3 .*\n)((?:(?!=|Returns an? L<).*\n)+)(?=Returns an? L<)}{$drop->($1, $2)}gme;
  return $text;
}

# The annotated header written by gSOAP's wsdl2h.
sub strip_header {
  my ($text) = @_;
  $text =~ s{^[ \t]*///[ \t]*<PRE><BLOCKQUOTE>.*?</BLOCKQUOTE></PRE>[ \t]*\n(?:[ \t]*///[ \t]*\n)?}{}gms;
  $text =~ s{^(/\*\* Operation "[^\n]*\n)(?:(?!  - SOAP |\*/).*\n)+?(?=  - SOAP )}{$1\n}gm;
  return $text;
}

sub strip_text {
  my ($name, $text) = @_;
  return $name =~ /\.h$/ ? strip_header($text) : strip_pod($text);
}

sub main {
  my $check = (@_ and $_[0] eq '--check') ? shift : 0;
  die "usage: $0 [--check] <file or directory>...\n" if !@_;

  my @files;
  find({ no_chdir => 1, wanted => sub { push @files, $_ if -f $_ and /\.(?:pm|h)$/ } }, @_);

  my $found = 0;
  foreach my $file (sort @files) {
    open(my $in, '<:raw', $file) or die "Can't read $file: $!\n";
    my $text = do { local $/; <$in> };
    close($in);
    my $stripped = strip_text($file, $text // '');
    next if $stripped eq ($text // '');
    $found++;
    print "$file\n";
    next if $check;
    open(my $out, '>:raw', $file) or die "Can't write $file: $!\n";
    print $out $stripped;
    close($out) or die "Can't write $file: $!\n";
  }
  return ($check and $found) ? 1 : 0;
}

exit main(@ARGV) unless caller;
1;
