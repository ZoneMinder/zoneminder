#!/usr/bin/env perl
# The ONVIF and OASIS specification files may be copied but not modified, so
# they can't be part of a GPL source tree, and neither can the documentation
# that the code generators copy out of them. Check that neither comes back when
# the ONVIF code is regenerated, and that the script which strips that text
# leaves everything else alone.
# See https://github.com/ZoneMinder/zoneminder/issues/1272
use strict;
use warnings;
use Test::More;
use FindBin;

my $root = "$FindBin::Bin/../..";
my $script = "$root/onvif/strip-spec-text.pl";
require $script;

# Compare with what is committed: a developer may have downloaded the files.
my @files = split /\n/, `git -C "$root" ls-files onvif 2>/dev/null`;
SKIP: {
  skip 'not a git checkout', 1 if !@files;
  is_deeply([ grep { /\.(?:wsdl|xsd)$/i } @files ], [], 'no specification files are committed');
}

my $left = `"$^X" "$script" --check "$root/onvif/proxy/lib" "$root/src/bindings.h"`;
is($?, 0, 'no specification text in the generated ONVIF code') or diag($left);

my $pod = <<'POD';
sub code { return 'from the namespace http://example.com.' }
=pod

=head1 DESCRIPTION

Perl data type class for the XML Schema defined complexType
Thing from the namespace http://example.com.

Copied description.
On two lines.

=head2 PROPERTIES

=item * Width

Copied attribute text.

This attribute is of type L<integer|integer>.

=item * Token

 $element->set_Token($data);

=head3 GetThing

Copied operation text.

Returns a L<Response|Response> object.

=head3 START

Kept, this is not an operation.

=cut
sub more { 1 }
POD
my $stripped = strip_text('Thing.pm', $pod);
unlike($stripped, qr/Copied|two lines/, 'copied text is removed from POD');
(my $expected = $pod) =~ s/^(?:Copied|On two).*\n//gm;
is($stripped =~ s/\n+/\n/gr, $expected =~ s/\n+/\n/gr, 'everything else in the module is kept');
is(strip_text('Thing.pm', $stripped), $stripped, 'stripping twice changes nothing');

my $header = <<'HEADER';
class tev__Thing {
/// <PRE><BLOCKQUOTE>
///   Copied element text.
/// </BLOCKQUOTE></PRE>
///
/// Element "Address" of type xs:anyURI.
  xsd__anyURI Address 1;	///< Required element.
};
/** Operation "__tev__Seek" of service binding "Binding".
				Copied operation text.

  - SOAP document/literal style messaging
*/
//gsoap tev  service method-style:	Seek document
HEADER
$stripped = strip_text('bindings.h', $header);
unlike($stripped, qr/Copied|BLOCKQUOTE/, 'copied text is removed from bindings.h');
like($stripped, qr/^\Q$_\E/m, "kept: $_") foreach (
  '/// Element "Address"', '  xsd__anyURI Address 1;', '/** Operation "__tev__Seek"',
  '  - SOAP document', '//gsoap tev  service',
);

done_testing();
