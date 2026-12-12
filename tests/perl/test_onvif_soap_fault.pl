#!/usr/bin/perl
#
# ZoneMinder::Control::ONVIF::sendCmd and SOAP faults.
#
# sendCmd took any HTTP 2xx reply for success.  Some firmware sends its SOAP
# faults with HTTP 200, so a refused command (no RelativeMove on this camera,
# say) looked sent and nothing was logged.
#
# Run as: perl tests/perl/test_onvif_soap_fault.pl
#
use strict;
use warnings;
use FindBin;
use lib (($ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..") . '/scripts/ZoneMinder/lib');

use HTTP::Response;
use ZoneMinder::Control::ONVIF;

my ($failures, $passes) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '(undef)') eq (defined $want ? $want : '(undef)')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  ".($got // '(undef)')."\n  want: ".($want // '(undef)')."\n";
  }
}

my $fault = '<?xml version="1.0"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://www.w3.org/2003/05/soap-envelope">'
  .'<SOAP-ENV:Body><SOAP-ENV:Fault><SOAP-ENV:Code><SOAP-ENV:Value>SOAP-ENV:Receiver</SOAP-ENV:Value>'
  .'<SOAP-ENV:Subcode><SOAP-ENV:Value>ter:ActionNotSupported</SOAP-ENV:Value></SOAP-ENV:Subcode></SOAP-ENV:Code>'
  .'<SOAP-ENV:Reason><SOAP-ENV:Text xml:lang="en">Optional Action Not Implemented</SOAP-ENV:Text></SOAP-ENV:Reason>'
  .'</SOAP-ENV:Fault></SOAP-ENV:Body></SOAP-ENV:Envelope>';
my $ok = '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>'
  .'<tptz:RelativeMoveResponse xmlns:tptz="http://www.onvif.org/ver20/ptz/wsdl"/></s:Body></s:Envelope>';

check('a fault: its reason', ZoneMinder::Control::ONVIF::_soap_fault($fault), 'Optional Action Not Implemented');
check('a fault without a reason', ZoneMinder::Control::ONVIF::_soap_fault('<s:Envelope><s:Body><s:Fault/></s:Body></s:Envelope>'), '');
check('a reply is not a fault', ZoneMinder::Control::ONVIF::_soap_fault($ok), undef);
check('a reply that only mentions Fault is not one',
  ZoneMinder::Control::ONVIF::_soap_fault('<s:Envelope><s:Body><r:Response><r:Fault>none</r:Fault></r:Response></s:Body></s:Envelope>'), undef);
check('an empty body is not a fault', ZoneMinder::Control::ONVIF::_soap_fault(''), undef);

# Through sendCmd, with a user agent that answers HTTP 200 whatever the body.
my ($reply, @errors);
{
  package FakeUA;
  sub new { return bless {}, shift; }
  sub request { return HTTP::Response->new(200, 'OK', undef, $reply); }
}
{
  no warnings qw(redefine once);
  *ZoneMinder::Control::ONVIF::Error = sub { push @errors, $_[0]; };
  *ZoneMinder::Control::ONVIF::printMsg = sub {};
}
my $c = bless {ua => FakeUA->new(), BaseURL => 'http://192.0.2.1', host => '192.0.2.1', port => 80,
  username => 'u', password => 'p'}, 'ZoneMinder::Control::ONVIF';

$reply = $ok;
check('HTTP 200 with a reply: sendCmd returns it', ref($c->sendCmd('/onvif/PTZ', '<s:Body/>', 'urn:x')), 'HTTP::Response');
check('HTTP 200 with a reply: nothing logged', scalar(@errors), 0);
$reply = $fault;
check('HTTP 200 with a fault: sendCmd fails', $c->sendCmd('/onvif/PTZ', '<s:Body/>', 'urn:x'), undef);
check('HTTP 200 with a fault: logged once, with the reason',
  scalar(@errors).' '.(($errors[0] // '') =~ /SOAP fault: Optional Action Not Implemented$/ ? 'reason' : 'no reason'), '1 reason');

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
