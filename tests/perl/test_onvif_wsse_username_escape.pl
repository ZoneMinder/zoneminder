#!/usr/bin/perl
#
# The WS-Security UsernameToken is hand-built in ZoneMinder::Control::ONVIF.
# A user name containing an XML metacharacter must be escaped, or the SOAP
# message is not well-formed and the camera rejects every request.
#
# Run as: perl tests/perl/test_onvif_wsse_username_escape.pl
#
use strict;
use warnings;
use FindBin;
use Digest::SHA;
use MIME::Base64;

{
  package DateTime;
  sub now { return bless {}, 'DateTime' }
  sub iso8601 { return '2026-12-05T00:00:00' }
}

my $file = "$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/Control/ONVIF.pm";
open(my $fh, '<', $file) or die "Can't open $file: $!";
my $src = do { local $/; <$fh> };
close($fh);

sub extract {
  my ($name) = @_;
  $src =~ /^(sub \Q$name\E \{.*?^\})/ms or die "sub $name not found";
  return $1;
}

eval join("\n", map { extract($_) } grep { $src =~ /^sub \Q$_\E \{/m } qw(_xml_escape _digest_base64 _auth_header)) . "\n1;"
  or die $@;

my $passes = 0;
my $failures = 0;
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '<undef>') eq (defined $want ? $want : '<undef>')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "NOT OK - $name: got '".(defined $got ? $got : '<undef>')."' want '".(defined $want ? $want : '<undef>')."'\n";
  }
}

sub username_from_header {
  my ($header) = @_;
  my $xml = '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope">'
    . $header . '</s:Envelope>';

  if (eval { require XML::LibXML; 1 }) {
    my $doc = eval { XML::LibXML->load_xml(string => $xml) };
    return (0, '') if !$doc;
    my ($node) = $doc->findnodes('//*[local-name()="Username"]');
    return (1, $node ? $node->textContent : '');
  }

  if (eval { require XML::Parser; 1 }) {
    my ($inside, $text) = (0, '');
    my $parser = XML::Parser->new(Handlers => {
      Start => sub { $inside = 1 if $_[1] eq 'Username' },
      End => sub { $inside = 0 if $_[1] eq 'Username' },
      Char => sub { $text .= $_[1] if $inside },
    });
    my $ok = eval { $parser->parse($xml); 1 };
    return ($ok ? 1 : 0, $text);
  }

  return (undef, '');
}

my $username = q{front&door<admin>"quote'};
my $header = _auth_header($username, 'secret');
my ($well_formed, $parsed) = username_from_header($header);

if (defined $well_formed) {
  check('auth header is well-formed XML', $well_formed, 1);
  check('Username round-trips through the XML parser', $parsed, $username);
} else {
  check('Username is escaped', $header =~ /<Username>front&amp;door&lt;admin&gt;&quot;quote&apos;<\/Username>/ ? 1 : 0, 1);
}
check('Username has no raw XML metacharacter',
  $header =~ /<Username>[^<]*&(?![a-z]+;)[^<]*<\/Username>/ ? 0 : 1, 1);

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
