# ==========================================================================
#
# ZoneMinder Unified ONVIF Control Protocol Module
# Copyright (C) 2001-2024 ZoneMinder Inc
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either version 2
# of the License, or (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program; if not, write to the Free Software
# Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
#
# ==========================================================================
#
# Unified ONVIF SOAP/PTZ control module. Replaces the four earlier
# per-vendor copies (onvif.pm, Reolink.pm, Netcat.pm, TapoC520WS_ONVIF.pm)
# with a single implementation that:
#   - Keeps all state in instance variables (no package globals)
#   - Uses base-class guess_credentials() as a fallback
#   - Supports SSL with automatic verification fallback
#   - Fixes brightness case-sensitivity bug in imaging commands
#   - Fixes missing sendCmd calls in contrast commands
#   - Sends imaging commands to the correct /onvif/imaging endpoint
#
# Configuration (Monitor -> Control tab):
#   Control Type    : ONVIF
#   Control Device  : profile token, e.g. "prof0" (default "000")
#   Control Address : [scheme://][user:pass@]host[:port][/onvif/path]
#                     Minimum: 192.168.1.1
#                     Full:    https://admin:secret@192.168.1.100:8080/onvif/PTZ
#   AutoStopTimeout : duration in microseconds (1000000 = 1 s)
#
# Control Type (Controls row):
#   Min/Max Pan Step, Min/Max Tilt Step : size of a relative move
#                     (moveRel<Dir>), percent of the position range; the
#                     Watch view and zmtrack.pl pick a step between the two,
#                     and a step of 0 leaves that axis still; all four empty
#                     or 0 (the shipped rows) is not set: the camera moves by
#                     the default step
#   Min/Max Pan Range, Min/Max Tilt Range : keep relative moves and the
#                     Up/Down arrows inside that part of the travel, percent
#                     (-100 fully left/down); read when zmcontrol starts;
#                     needs GetStatus on the camera; empty, or Min equal to
#                     Max (the 0 and 0 of the shipped rows), is not set
#
package ZoneMinder::Control::ONVIF;

use 5.006;
use strict;
use warnings;

require ZoneMinder::Base;
require ZoneMinder::Control;

our @ISA = qw(ZoneMinder::Control);

use ZoneMinder::Logger qw(:all);

use Time::HiRes qw( usleep );
use Scalar::Util qw(blessed);
use POSIX qw(WNOHANG);
use LWP::UserAgent;
use MIME::Base64;
use Digest::SHA;
use DateTime;
use URI;
use URI::Escape;
use IO::Socket::SSL;

# Seconds. The camera answers in milliseconds when it is there at all, so this
# only ever bounds the case where it is not.
use constant HTTP_TIMEOUT => 10;

# =========================================================================
#  Config types — maps category names to ONVIF SOAP endpoints/actions
# =========================================================================

my %config_types = (
  # --- Device service (/onvif/device_service) ---
  'DeviceInformation' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetDeviceInformation',
    body     => '<s:Body><GetDeviceInformation xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
  },
  'DateTime' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetSystemDateAndTime',
    body     => '<s:Body><GetSystemDateAndTime xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
    writable => 1,
  },
  'Hostname' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetHostname',
    body     => '<s:Body><GetHostname xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
  },
  'DNS' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetDNS',
    body     => '<s:Body><GetDNS xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
  },
  'NTP' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetNTP',
    body     => '<s:Body><GetNTP xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
    writable => 1,
  },
  'NetworkInterfaces' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetNetworkInterfaces',
    body     => '<s:Body><GetNetworkInterfaces xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
  },
  'Capabilities' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetCapabilities',
    body     => '<s:Body><GetCapabilities xmlns="http://www.onvif.org/ver10/device/wsdl"><Category>All</Category></GetCapabilities></s:Body>',
  },
  'Scopes' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetScopes',
    body     => '<s:Body><GetScopes xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
  },
  'Services' => {
    endpoint => '/onvif/device_service',
    action   => 'http://www.onvif.org/ver10/device/wsdl/GetServices',
    body     => '<s:Body><GetServices xmlns="http://www.onvif.org/ver10/device/wsdl"><IncludeCapability>true</IncludeCapability></GetServices></s:Body>',
  },
  # --- Media service (/onvif/media_service) ---
  'Profiles' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetProfiles',
    body     => '<s:Body><GetProfiles xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'VideoEncoderConfiguration' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetVideoEncoderConfigurations',
    body     => '<s:Body><GetVideoEncoderConfigurations xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'VideoSources' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetVideoSources',
    body     => '<s:Body><GetVideoSources xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'VideoSourceConfigurations' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetVideoSourceConfigurations',
    body     => '<s:Body><GetVideoSourceConfigurations xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'AudioSources' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetAudioSources',
    body     => '<s:Body><GetAudioSources xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'AudioSourceConfigurations' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetAudioSourceConfigurations',
    body     => '<s:Body><GetAudioSourceConfigurations xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'AudioEncoderConfigurations' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetAudioEncoderConfigurations',
    body     => '<s:Body><GetAudioEncoderConfigurations xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
  },
  'StreamUri' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetStreamUri',
    body     => '<s:Body><GetStreamUri xmlns="http://www.onvif.org/ver10/media/wsdl"><StreamSetup><Stream xmlns="http://www.onvif.org/ver10/schema">RTP-Unicast</Stream><Transport xmlns="http://www.onvif.org/ver10/schema"><Protocol>RTSP</Protocol></Transport></StreamSetup><ProfileToken>__PROFILE_TOKEN__</ProfileToken></GetStreamUri></s:Body>',
  },
  'SnapshotUri' => {
    endpoint => '/onvif/media_service',
    action   => 'http://www.onvif.org/ver10/media/wsdl/GetSnapshotUri',
    body     => '<s:Body><GetSnapshotUri xmlns="http://www.onvif.org/ver10/media/wsdl"><ProfileToken>__PROFILE_TOKEN__</ProfileToken></GetSnapshotUri></s:Body>',
  },
  # --- Imaging service (/onvif/imaging) ---
  'ImagingSettings' => {
    endpoint => '/onvif/imaging',
    action   => 'http://www.onvif.org/ver20/imaging/wsdl/GetImagingSettings',
    body     => '<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema"><GetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl"><VideoSourceToken>__VIDEO_SOURCE_TOKEN__</VideoSourceToken></GetImagingSettings></s:Body>',
    writable => 1,
  },
  'ImagingOptions' => {
    endpoint => '/onvif/imaging',
    action   => 'http://www.onvif.org/ver20/imaging/wsdl/GetOptions',
    body     => '<s:Body><GetOptions xmlns="http://www.onvif.org/ver20/imaging/wsdl"><VideoSourceToken>__VIDEO_SOURCE_TOKEN__</VideoSourceToken></GetOptions></s:Body>',
  },
  # --- PTZ service (/onvif/PTZ) ---
  'PTZConfigurations' => {
    endpoint => '/onvif/PTZ',
    action   => 'http://www.onvif.org/ver20/ptz/wsdl/GetConfigurations',
    body     => '<s:Body><GetConfigurations xmlns="http://www.onvif.org/ver20/ptz/wsdl"/></s:Body>',
  },
  'PTZNodes' => {
    endpoint => '/onvif/PTZ',
    action   => 'http://www.onvif.org/ver20/ptz/wsdl/GetNodes',
    body     => '<s:Body><GetNodes xmlns="http://www.onvif.org/ver20/ptz/wsdl"/></s:Body>',
  },
  'PTZPresets' => {
    endpoint => '/onvif/PTZ',
    action   => 'http://www.onvif.org/ver20/ptz/wsdl/GetPresets',
    body     => '<s:Body><GetPresets xmlns="http://www.onvif.org/ver20/ptz/wsdl"><ProfileToken>__PROFILE_TOKEN__</ProfileToken></GetPresets></s:Body>',
  },
  'PTZStatus' => {
    endpoint => '/onvif/PTZ',
    action   => 'http://www.onvif.org/ver20/ptz/wsdl/GetStatus',
    body     => '<s:Body><GetStatus xmlns="http://www.onvif.org/ver20/ptz/wsdl"><ProfileToken>__PROFILE_TOKEN__</ProfileToken></GetStatus></s:Body>',
  },
);

# =========================================================================
#  open / close
# =========================================================================

# URI hands the host of http://[fe80::1]:80 back without its brackets, which a
# URL and a Host header need around an IPv6 literal.
sub _host_port {
  my ($host, $port) = @_;
  $host = "[$host]" if $host =~ /:/;
  return $host . ':' . $port;
}

sub open {
  my $self = shift;
  $self->loadMonitor();

  # --- UserAgent with SSL verification (will fall back if needed) --------
  $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
  $self->{ua}->agent('ZoneMinder Control Agent/'.ZoneMinder::Base::ZM_VERSION);
  $self->{ua}->ssl_opts(
    verify_hostname => 1,
    SSL_verify_mode => IO::Socket::SSL::SSL_VERIFY_PEER,
  );
  $$self{ssl_verified} = 1;

  # --- Profile token from ControlDevice (default '000') -----------------
  my $cd = $self->{Monitor}->{ControlDevice} // '';
  $$self{profileToken} = ($cd =~ /\S/) ? $cd : '000';
  $$self{realm} = $cd;

  # --- Parse ControlAddress for credentials, host, port, ONVIF path -----
  my $control_address = $self->{Monitor}->{ControlAddress} // '';
  if ($control_address =~ /\S/) {
    $self->_parse_control_address($control_address);
  } else {
    # No ControlAddress — try base-class fallback (extracts creds from Path)
    $$self{onvif_path} = '/onvif/PTZ';
    if ($self->guess_credentials()) {
      # Rebuild BaseURL without any path that guess_credentials may include
      my $scheme = ($$self{uri} && $$self{uri}->scheme()) ? $$self{uri}->scheme() : 'http';
      $scheme = 'http' if $scheme eq 'rtsp';
      $$self{BaseURL} = $scheme . '://' . _host_port($$self{host}, $$self{port});
    } else {
      Warning('Failed to determine camera address from ControlAddress or Path');
    }
  }

  # --- Credential fallback: ONVIF_Username/Password, then User/Pass -----
  if (!$$self{username}) {
    if ($self->{Monitor}->{ONVIF_Username}) {
      $$self{username} = $self->{Monitor}->{ONVIF_Username};
      $$self{password} = $self->{Monitor}->{ONVIF_Password} if $self->{Monitor}->{ONVIF_Password};
      Debug('Using ONVIF_Username/ONVIF_Password from Monitor');
    } elsif ($self->{Monitor}->{User}) {
      $$self{username} = $self->{Monitor}->{User};
      $$self{password} = $self->{Monitor}->{Pass} if $self->{Monitor}->{Pass};
      Debug('Using User/Pass from Monitor');
    }
  }

  # --- Connectivity check (non-fatal) ------------------------------------
  if ($$self{BaseURL}) {
    my $res = $self->sendCmd('/onvif/device_service',
      '<s:Body><GetSystemDateAndTime xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>',
      'http://www.onvif.org/ver10/device/wsdl/GetSystemDateAndTime');
    if ($res) {
      Debug('ONVIF device responded at ' . $$self{BaseURL});
    } else {
      Warning('No response from ONVIF device at ' . $$self{BaseURL}
        . '/onvif/device_service — PTZ commands may still work');
    }
  }

  $self->{state} = 'open';
  return !undef;
}

sub _parse_control_address {
  my ($self, $address) = @_;

  # Ensure a scheme is present so URI can parse correctly
  $address = 'http://' . $address if $address !~ m{^https?://};

  my $uri = URI->new($address);

  $$self{host} = $uri->host();

  # Credentials
  if ($uri->userinfo) {
    my ($user, $pass) = split /:/, $uri->userinfo, 2;
    $$self{username} = $user;
    $$self{password} = URI::Escape::uri_unescape($pass) if defined $pass;
  }

  # Port — URI->port falls back to default_port for the scheme
  $$self{port} = $uri->port || 80;

  # ONVIF service path (default /onvif/PTZ)
  my $path = $uri->path;
  $$self{onvif_path} = ($path && $path ne '/') ? $path : '/onvif/PTZ';

  # Base URL without path
  $$self{BaseURL} = $uri->scheme . '://' . _host_port($$self{host}, $$self{port});

  Debug('ONVIF open: base=' . $$self{BaseURL}
    . ' path=' . $$self{onvif_path}
    . ' user=' . ($$self{username} // '(none)'));
}

# =========================================================================
#  WS-Security PasswordDigest helpers (plain functions, not methods)
# =========================================================================

sub _digest_base64 {
  my ($nonce, $date, $password) = @_;
  my $sha = Digest::SHA->new(1);
  $sha->add($nonce . $date . $password);
  return encode_base64($sha->digest, '');
}

sub _xml_escape {
  my ($text) = @_;
  $text = '' if !defined $text;
  $text =~ s/&/&amp;/g;
  $text =~ s/</&lt;/g;
  $text =~ s/>/&gt;/g;
  $text =~ s/"/&quot;/g;
  $text =~ s/'/&apos;/g;
  return $text;
}

sub _auth_header {
  my ($username, $password) = @_;
  return '' if !$username;

  my @charset = ('0' .. '9', 'A' .. 'Z', 'a' .. 'z');
  my $nonce = join '' => map $charset[rand @charset], 1 .. 20;
  my $nonceBase64 = encode_base64($nonce, '');
  my $date = DateTime->now()->iso8601() . 'Z';

  return '
<s:Header>
  <Security s:mustUnderstand="1" xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">
    <UsernameToken xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">
      <Username>' . _xml_escape($username) . '</Username>
      <Password Type="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordDigest">' . _digest_base64($nonce, $date, $password) . '</Password>
      <Nonce EncodingType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary">' . $nonceBase64 . '</Nonce>
      <Created xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd">' . $date . '</Created>
    </UsernameToken>
  </Security>
</s:Header>';
}

# =========================================================================
#  sendCmd — core SOAP POST
# =========================================================================

sub sendCmd {
  my ($self, $endpoint, $body, $action) = @_;

  my $msg = '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope">'
    . _auth_header($$self{username}, $$self{password})
    . $body
    . '</s:Envelope>';

  my $url = $$self{BaseURL} . $endpoint;
  $self->printMsg($url, 'Tx');
  $self->_holdReap();

  my $req = HTTP::Request->new(POST => $url);
  $req->header('content-type'     => 'application/soap+xml; charset=utf-8; action="' . $action . '"');
  $req->header('Host'             => _host_port($$self{host}, $$self{port}));
  $req->header('content-length'   => length($msg));
  $req->header('accept-encoding'  => 'gzip, deflate');
  $req->header('connection'       => 'Close');
  $req->content($msg);

  my $res = $self->{ua}->request($req);

  # SSL fallback: on certificate errors, retry without verification
  if (!$res->is_success && $$self{ssl_verified}
      && $res->status_line =~ /SSL|certificate|verify/i) {
    Warning("SSL verification failed for $url ("
      . $res->status_line . '), retrying without verification');
    $self->{ua}->ssl_opts(
      verify_hostname => 0,
      SSL_verify_mode => IO::Socket::SSL::SSL_VERIFY_NONE,
      SSL_hostname    => '',
    );
    $$self{ssl_verified} = 0;
    $res = $self->{ua}->request($req);
  }

  if ($res->is_success) {
    # Some firmware sends a SOAP fault with HTTP 200.
    my $fault = _soap_fault($res->decoded_content() // '');
    return $res if !defined $fault;
    Error("ONVIF command to $url failed: SOAP fault".($fault ne '' ? ": $fault" : ''));
    return undef;
  }

  Error("ONVIF command to $url failed: " . $res->status_line());
  return undef;
}

# The reason of the SOAP fault in a reply body ('' when it gives none), or
# undef when the reply is not a fault.  Pure function so it is testable
# without a camera (see tests/perl/test_onvif_soap_fault.pl).
sub _soap_fault {
  my $content = shift;
  return undef if $content !~ m{<(?:[\w.-]+:)?Body\b[^>]*>\s*<(?:[\w.-]+:)?Fault\b}s;
  my ($reason) = $content =~ m{<(?:[\w.-]+:)?Text\b[^>]*>\s*([^<]*?)\s*</}s;
  return $reason // '';
}

# =========================================================================
#  Imaging — Brightness / Contrast
# =========================================================================

# The imaging calls address a VideoSource token, which is a *different*
# namespace from the media ProfileToken held in ControlDevice: on an AMLINK
# AL5M-T5171EW the profiles are 'MediaProfile00000' while the video source is
# '00000'. This used to be hardcoded to '000', which such cameras reject with
# "The requested VideoSource does not exist.", so it is read from
# GetVideoSources instead. Pure function so it is testable without a camera
# (see t/onvif_video_source.t).
sub video_source_token_from_xml {
  my ($xml) = @_;
  return undef if !defined $xml;
  # First VideoSources element wins; multi-sensor devices list one per sensor.
  return $xml =~ m{<(?:\w+:)?VideoSources\b[^>]*\btoken=["']([^"']*)["']} ? $1 : undef;
}

# Discover and cache the video source token, falling back to the conventional
# '000' only for this call so a camera that is briefly unreachable at startup
# gets another chance rather than caching the wrong token for the daemon's life.
sub _video_source_token {
  my $self = shift;
  return $$self{videoSourceToken} if defined $$self{videoSourceToken};

  my $res = $self->sendCmd('/onvif/media',
    '<s:Body><GetVideoSources xmlns="http://www.onvif.org/ver10/media/wsdl"/></s:Body>',
    'http://www.onvif.org/ver10/media/wsdl/GetVideoSources');

  my $token = $res ? video_source_token_from_xml($res->decoded_content) : undef;
  if (defined $token) {
    Debug("ONVIF video source token: $token");
    $$self{videoSourceToken} = $token;
    return $token;
  }
  Debug('Could not discover ONVIF video source token, using 000');
  return '000';
}

sub getCamParams {
  my $self = shift;
  $$self{CamParams} = {} if !$$self{CamParams};

  my $token = $self->_video_source_token();
  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>' . $token . '</VideoSourceToken>
  </GetImagingSettings>
</s:Body>';

  my $res = $self->sendCmd('/onvif/imaging', $body,
    'http://www.onvif.org/ver20/imaging/wsdl/GetImagingSettings');

  if ($res) {
    my $content = $res->decoded_content;
    if ($content =~ /<tt:(Brightness)>(.+?)<\/tt:Brightness>/) {
      $$self{CamParams}{$1} = $2;
    }
    if ($content =~ /<tt:(Contrast)>(.+?)<\/tt:Contrast>/) {
      $$self{CamParams}{$1} = $2;
    }
  } else {
    Error('Unable to retrieve camera imaging settings');
  }
}

sub _setImaging {
  my ($self, $param, $value) = @_;

  my $token = $self->_video_source_token();
  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>' . $token . '</VideoSourceToken>
    <ImagingSettings>
      <' . $param . ' xmlns="http://www.onvif.org/ver10/schema">' . $value . '</' . $param . '>
    </ImagingSettings>
    <ForcePersistence>true</ForcePersistence>
  </SetImagingSettings>
</s:Body>';

  return $self->sendCmd('/onvif/imaging', $body,
    'http://www.onvif.org/ver20/imaging/wsdl/SetImagingSettings');
}

# Increase Brightness (mapped to Iris Open in ZM UI)
sub irisAbsOpen {
  my $self = shift;
  my $params = shift;
  $$self{CamParams} = {} if !$$self{CamParams};
  $self->getCamParams() unless $$self{CamParams}{Brightness};
  my $step = $self->getParam($params, 'step');

  $$self{CamParams}{Brightness} += $step;
  $$self{CamParams}{Brightness} = 100 if $$self{CamParams}{Brightness} > 100;
  Debug("Brightness increase to $$self{CamParams}{Brightness}");
  $self->_setImaging('Brightness', $$self{CamParams}{Brightness});
}

# Decrease Brightness (mapped to Iris Close in ZM UI)
sub irisAbsClose {
  my $self = shift;
  my $params = shift;
  $$self{CamParams} = {} if !$$self{CamParams};
  # BUG FIX: originals checked lowercase 'brightness' — never matched
  $self->getCamParams() unless $$self{CamParams}{Brightness};
  my $step = $self->getParam($params, 'step');

  $$self{CamParams}{Brightness} -= $step;
  $$self{CamParams}{Brightness} = 0 if $$self{CamParams}{Brightness} < 0;
  Debug("Brightness decrease to $$self{CamParams}{Brightness}");
  $self->_setImaging('Brightness', $$self{CamParams}{Brightness});
}

# Increase Contrast (mapped to White In in ZM UI)
sub whiteAbsIn {
  my $self = shift;
  my $params = shift;
  $$self{CamParams} = {} if !$$self{CamParams};
  $self->getCamParams() unless $$self{CamParams}{Contrast};
  my $step = $self->getParam($params, 'step');

  $$self{CamParams}{Contrast} += $step;
  $$self{CamParams}{Contrast} = 100 if $$self{CamParams}{Contrast} > 100;
  Debug("Contrast increase to $$self{CamParams}{Contrast}");
  # BUG FIX: originals (Reolink/Netcat/TapoC520WS) were missing this sendCmd call
  $self->_setImaging('Contrast', $$self{CamParams}{Contrast});
}

# Decrease Contrast (mapped to White Out in ZM UI)
sub whiteAbsOut {
  my $self = shift;
  my $params = shift;
  $$self{CamParams} = {} if !$$self{CamParams};
  $self->getCamParams() unless $$self{CamParams}{Contrast};
  my $step = $self->getParam($params, 'step');

  $$self{CamParams}{Contrast} -= $step;
  $$self{CamParams}{Contrast} = 0 if $$self{CamParams}{Contrast} < 0;
  Debug("Contrast decrease to $$self{CamParams}{Contrast}");
  # BUG FIX: originals (Reolink/Netcat/TapoC520WS) were missing this sendCmd call
  $self->_setImaging('Contrast', $$self{CamParams}{Contrast});
}

# =========================================================================
#  Configuration get/set
# =========================================================================

sub _xml_to_hash {
  my ($xml) = @_;
  my %hash;
  # Match leaf elements: <ns:Name>value</ns:Name> where value has no child elements
  while ($xml =~ /<(?:\w+:)?(\w+)>([^<]+)<\/(?:\w+:)?\1>/g) {
    $hash{$1} = $2;
  }
  return \%hash;
}

sub _deep_merge {
  my ($base, $override) = @_;
  foreach my $key (keys %$override) {
    if (ref $$override{$key} eq 'HASH' and ref $$base{$key} eq 'HASH') {
      _deep_merge($$base{$key}, $$override{$key});
    } else {
      $$base{$key} = $$override{$key};
    }
  }
}

sub get_config {
  my $self = shift;
  my %config;
  foreach my $category ( @_ ? @_ : keys %config_types ) {
    if (!$config_types{$category}) {
      Warning("Unknown config category: $category");
      next;
    }
    my $ct = $config_types{$category};
    my $body = $$ct{body};
    $body =~ s/__PROFILE_TOKEN__/$$self{profileToken}/g;
    if ($body =~ /__VIDEO_SOURCE_TOKEN__/) {
      my $vs_token = $self->_video_source_token();
      $body =~ s/__VIDEO_SOURCE_TOKEN__/$vs_token/g;
    }
    my $res = $self->sendCmd($$ct{endpoint}, $body, $$ct{action});
    if (!$res) {
      Warning("Failed to get config for $category");
      next;
    }
    $config{$category} = _xml_to_hash($res->decoded_content);
  }
  return \%config;
}

sub set_config {
  my $self = shift;
  my $diff = shift;
  foreach my $category ( @_ ? @_ : keys %config_types ) {
    if (!$$diff{$category}) {
      Debug("No changes for category $category");
      next;
    }
    if (!$config_types{$category}) {
      Warning("Unknown config category: $category");
      next;
    }

    if (!$config_types{$category}{writable}) {
      Debug("Category $category is read-only, skipping set");
      next;
    }

    if ($category eq 'ImagingSettings') {
      my $current = $self->get_config($category);
      my $merged = $$current{$category} || {};
      _deep_merge($merged, $$diff{$category});

      my $fields = '';
      for my $f (qw(Brightness Contrast Saturation Sharpness ColorSaturation)) {
        if (defined $$merged{$f}) {
          $fields .= '<' . $f . ' xmlns="http://www.onvif.org/ver10/schema">'
            . $$merged{$f} . '</' . $f . '>';
        }
      }
      my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>' . $self->_video_source_token() . '</VideoSourceToken>
    <ImagingSettings>' . $fields . '</ImagingSettings>
    <ForcePersistence>true</ForcePersistence>
  </SetImagingSettings>
</s:Body>';
      if (!$self->sendCmd('/onvif/imaging', $body,
          'http://www.onvif.org/ver20/imaging/wsdl/SetImagingSettings')) {
        Error("Failed to set ImagingSettings");
        return undef;
      }

    } elsif ($category eq 'DateTime') {
      my $current = $self->get_config($category);
      my $merged = $$current{$category} || {};
      _deep_merge($merged, $$diff{$category});

      my $dt_type = $$merged{DateTimeType} || 'Manual';
      my $dst     = $$merged{DaylightSavings} || 'false';
      my $tz      = $$merged{TimeZone} // '';

      my $time_xml = '';
      if (defined $$merged{Hour} || defined $$merged{Minute} || defined $$merged{Second}
          || defined $$merged{Year} || defined $$merged{Month} || defined $$merged{Day}) {
        $time_xml = '
      <UTCDateTime>
        <Time xmlns="http://www.onvif.org/ver10/schema">
          <Hour>'   . ($$merged{Hour}   // 0) . '</Hour>
          <Minute>' . ($$merged{Minute} // 0) . '</Minute>
          <Second>' . ($$merged{Second} // 0) . '</Second>
        </Time>
        <Date xmlns="http://www.onvif.org/ver10/schema">
          <Year>'  . ($$merged{Year}  // 2000) . '</Year>
          <Month>' . ($$merged{Month} // 1)    . '</Month>
          <Day>'   . ($$merged{Day}   // 1)    . '</Day>
        </Date>
      </UTCDateTime>';
      }

      my $tz_xml = '';
      $tz_xml = '<TimeZone><TZ xmlns="http://www.onvif.org/ver10/schema">' . $tz . '</TZ></TimeZone>' if $tz;

      my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetSystemDateAndTime xmlns="http://www.onvif.org/ver10/device/wsdl">
    <DateTimeType>' . $dt_type . '</DateTimeType>
    <DaylightSavings>' . $dst . '</DaylightSavings>'
    . $tz_xml . $time_xml . '
  </SetSystemDateAndTime>
</s:Body>';
      if (!$self->sendCmd('/onvif/device_service', $body,
          'http://www.onvif.org/ver10/device/wsdl/SetSystemDateAndTime')) {
        Error("Failed to set DateTime");
        return undef;
      }

    } elsif ($category eq 'NTP') {
      my $current = $self->get_config($category);
      my $merged = $$current{$category} || {};
      _deep_merge($merged, $$diff{$category});

      my $from_dhcp = $$merged{FromDHCP} || 'false';
      my $ntp_manual = '';
      if (lc($from_dhcp) ne 'true') {
        my $type = $$merged{Type} || 'IPv4';
        my $addr = $$merged{IPv4Address} // $$merged{IPv6Address} // $$merged{DNSname} // '';
        my $addr_tag;
        if ($type eq 'IPv4') {
          $addr_tag = '<IPv4Address xmlns="http://www.onvif.org/ver10/schema">' . $addr . '</IPv4Address>';
        } elsif ($type eq 'IPv6') {
          $addr_tag = '<IPv6Address xmlns="http://www.onvif.org/ver10/schema">' . $addr . '</IPv6Address>';
        } else {
          $addr_tag = '<DNSname xmlns="http://www.onvif.org/ver10/schema">' . $addr . '</DNSname>';
        }
        $ntp_manual = '
    <NTPManual>
      <Type xmlns="http://www.onvif.org/ver10/schema">' . $type . '</Type>
      ' . $addr_tag . '
    </NTPManual>';
      }

      my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetNTP xmlns="http://www.onvif.org/ver10/device/wsdl">
    <FromDHCP>' . $from_dhcp . '</FromDHCP>' . $ntp_manual . '
  </SetNTP>
</s:Body>';
      if (!$self->sendCmd('/onvif/device_service', $body,
          'http://www.onvif.org/ver10/device/wsdl/SetNTP')) {
        Error("Failed to set NTP");
        return undef;
      }

    } else {
      Debug("Category $category is writable but no set handler implemented, skipping");
    }
  }
  return !undef;
}

# =========================================================================
#  PTZ — ContinuousMove / Stop
# =========================================================================

sub _send_velocity {
  my ($self, $pan_x, $pan_y, $zoom_x) = @_;

  my $velocity = '';
  if (defined $pan_x and defined $pan_y) {
    $velocity .= '<PanTilt x="' . $pan_x . '" y="' . $pan_y
      . '" xmlns="http://www.onvif.org/ver10/schema"/>';
  }
  if (defined $zoom_x) {
    $velocity .= '<Zoom x="' . $zoom_x
      . '" xmlns="http://www.onvif.org/ver10/schema"/>';
  }

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <ContinuousMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <Velocity>' . $velocity . '</Velocity>
  </ContinuousMove>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/ContinuousMove');
}

sub _send_stop {
  my ($self, $pan_tilt, $zoom) = @_;
  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <Stop xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <PanTilt>' . ($pan_tilt ? 'true' : 'false') . '</PanTilt>
    <Zoom>'   . ($zoom ? 'true'  : 'false') . '</Zoom>
  </Stop>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/Stop');
}

sub _continuous_move {
  my ($self, $pan_x, $pan_y, $zoom_x) = @_;
  my $is_zoom = (defined $zoom_x && !defined $pan_x);

  if (!$is_zoom) {
    $self->_holdStart();
    # A continuous move cannot be told where to stop, so toward a Min/Max Tilt
    # Range that is set, Up and Down become a relative move that ends at the
    # limit (a Stop still ends it early) and the diagonals only pan.  Until
    # the tilt direction is known the arrow moves as usual and teaches it.
    if ($pan_y) {
      my ($min, $max) = $self->_ranges('Tilt');
      my $edge = $pan_y < 0 ? $min : $max;
      if (defined $edge and $$self{sense}{Tilt}) {
        my (undef, $py) = $self->_oriented();
        if (defined $py and !$pan_x) {
          my $room = $edge - $py;
          if ($pan_y * $room > 0) {
            # A generic translation is -1..1; a limit further away than that
            # takes another press.
            $room = $room > 1 ? 1 : $room < -1 ? -1 : $room;
            $self->_sendRelative(0, $room);
          } else {
            Debug('Tilt at its range limit: nothing to move');
          }
          $self->_auto_stop(0);
          return;
        }
        Warning('Could not read the camera position, so it is not tilted toward the Tilt Range limit')
          if !defined $py;
        $pan_y = 0;
        if (!$pan_x) {
          $self->_auto_stop(0);
          return;
        }
      }
    }
    $self->_senseStart($pan_x, $pan_y);
  }

  $self->_send_velocity($pan_x, $pan_y, $zoom_x);
  $self->_auto_stop($is_zoom);
}

sub _auto_stop {
  my ($self, $is_zoom) = @_;
  my $timeout = $self->{Monitor}->{AutoStopTimeout};
  return unless $timeout;

  Debug("Auto stop after ${timeout} us");
  usleep($timeout);

  $self->_send_stop(!$is_zoom, $is_zoom);
  return if $is_zoom;
  $self->_senseFinish();
  $self->_holdEnd();
}

# --- Directional continuous moves ----------------------------------------

sub moveConUp        { Debug('Move Up');         $_[0]->_continuous_move( 0,     0.5,  undef) }
sub moveConDown      { Debug('Move Down');       $_[0]->_continuous_move( 0,    -0.5,  undef) }
sub moveConLeft      { Debug('Move Left');       $_[0]->_continuous_move(-0.49,  0,    undef) }
sub moveConRight     { Debug('Move Right');      $_[0]->_continuous_move( 0.49,  0,    undef) }
sub moveConUpRight   { Debug('Move Up-Right');   $_[0]->_continuous_move( 0.5,   0.5,  undef) }
sub moveConUpLeft    { Debug('Move Up-Left');    $_[0]->_continuous_move(-0.5,   0.5,  undef) }
sub moveConDownRight { Debug('Move Down-Right'); $_[0]->_continuous_move( 0.5,  -0.5,  undef) }
sub moveConDownLeft  { Debug('Move Down-Left');  $_[0]->_continuous_move(-0.5,  -0.5,  undef) }

# --- Zoom ----------------------------------------------------------------

sub zoomConTele { Debug('Zoom Tele'); $_[0]->_continuous_move(undef, undef,  0.49) }
sub zoomConWide { Debug('Zoom Wide'); $_[0]->_continuous_move(undef, undef, -0.49) }

# --- Stop ----------------------------------------------------------------

sub moveStop {
  my $self = shift;
  Debug('Move Stop');
  $self->_send_stop(1, 1);
  $self->_senseFinish();
  $self->_holdEnd();
}

sub zoomStop {
  my $self = shift;
  Debug('Zoom Stop');

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <Stop xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <PanTilt>false</PanTilt>
    <Zoom>true</Zoom>
  </Stop>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/Stop');
}

# =========================================================================
#  AbsoluteMove / RelativeMove
# =========================================================================

sub moveMap {
  my $self   = shift;
  my $params = shift;
  my $x = $self->getParam($params, 'xcoord');
  my $y = $self->getParam($params, 'ycoord');
  # ONVIF positions are normalised to -1..1, the click arrives in image pixels
  $x = sprintf('%.4f', 2 * $x / ($self->{Monitor}->{Width} || 1) - 1);
  $y = sprintf('%.4f', 1 - 2 * $y / ($self->{Monitor}->{Height} || 1));
  Debug("AbsoluteMove to $x, $y");

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <AbsoluteMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <Position>
      <PanTilt x="' . $x . '" y="' . $y . '" xmlns="http://www.onvif.org/ver10/schema"/>
    </Position>
    <Speed>
      <Zoom x="1" xmlns="http://www.onvif.org/ver10/schema"/>
    </Speed>
  </AbsoluteMove>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/AbsoluteMove');
}

sub moveRel {
  my $self   = shift;
  my $params = shift;
  my $x = $self->getParam($params, 'xcoord');
  my $y = $self->getParam($params, 'ycoord');
  Debug("RelativeMove by $x, $y");

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <RelativeMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <Translation>
      <PanTilt x="' . $x . '" y="' . $y . '" xmlns="http://www.onvif.org/ver10/schema" space="http://www.onvif.org/ver10/tptz/PanTiltSpaces/PositionGenericSpace"/>
      <Zoom x="1"/>
    </Translation>
  </RelativeMove>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/RelativeMove');
}

# =========================================================================
#  Position and direction
# =========================================================================

# A GetStatus or GetNodes that failed is not asked again at every move, as a
# camera without it fails every time, but it is asked again: the failure can
# be a network fault or a busy camera, and this module lives as long as
# zmcontrol.  The wait doubles with each failure in a row, so it is short after
# a short fault and a minute for a camera that never answers it.
use constant RETRY_FIRST => 5;          # seconds
use constant RETRY_MAX => 60;

sub _retryLater {
  my ($self, $what) = @_;
  my $retry = $$self{retry}{$what} //= {};
  $$retry{wait} = $$retry{wait} ? $$retry{wait} * 2 : RETRY_FIRST;
  $$retry{wait} = RETRY_MAX if $$retry{wait} > RETRY_MAX;
  $$retry{at} = time() + $$retry{wait};
}

# Whether $what failed and the wait for the next try is not over.
sub _retryWaits {
  my ($self, $what) = @_;
  return ($$self{retry}{$what} and time() < $$self{retry}{$what}{at});
}

# The pan/tilt ranges of the camera's position space and of its relative
# translation space, from GetNodes, kept once it answered: { pos => [[min,
# max], [min, max]], rel => [[min, max], [min, max]] }, each absent when the camera does
# not list it.  ONVIF's generic spaces are -1..1, but cameras also report
# position in degrees or in 0..1, and a few take a shorter translation.
sub _spaces {
  my $self = shift;
  return $$self{spaces} if $$self{spaces} and (!$$self{retry}{GetNodes} or $self->_retryWaits('GetNodes'));
  my $res = $self->sendCmd($$self{onvif_path},
    '<s:Body><GetNodes xmlns="http://www.onvif.org/ver20/ptz/wsdl"/></s:Body>',
    'http://www.onvif.org/ver20/ptz/wsdl/GetNodes');
  if (!ref($res)) {
    $self->_retryLater('GetNodes');
    return $$self{spaces} //= {};
  }
  delete $$self{retry}{GetNodes};
  my $spaces = $$self{spaces} = {};
  my $content = $res->decoded_content() // '';
  my %tags = (pos => 'AbsolutePanTiltPositionSpace', rel => 'RelativePanTiltTranslationSpace');
  for my $kind (keys %tags) {
    while ($content =~ m{<(?:\w+:)?$tags{$kind}>(.*?)</(?:\w+:)?$tags{$kind}>}sg) {
      my $space = $1;
      my ($uri) = $space =~ m{<(?:\w+:)?URI>\s*([^<\s]+)};
      my @range = map {
        my ($min, $max) = $space =~ m{<(?:\w+:)?${_}Range>\s*<(?:\w+:)?Min>\s*(-?[\d.]+(?:[eE][-+]?\d+)?)\s*</(?:\w+:)?Min>\s*<(?:\w+:)?Max>\s*(-?[\d.]+(?:[eE][-+]?\d+)?)\s*<}s;
        (defined($max) and $max > $min) ? [$min, $max] : ();
      } qw(X Y);
      next if @range != 2;
      $$spaces{$kind} //= \@range;                    # the first is the default
      $$spaces{$kind.'_uri'}{$uri} = \@range if defined $uri;
    }
  }
  return $spaces;
}

# The camera's pan/tilt position (x, y) from GetStatus, scaled to -1..1 over
# the range the camera counts in (see _spaces), or () if it cannot be read.
sub _position {
  my $self = shift;
  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GetStatus xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
  </GetStatus>
</s:Body>';
  my $res = $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/GetStatus');
  return () if !ref($res);
  my $content = $res->decoded_content() // '';
  my ($attrs) = $content =~ m{<(?:\w+:)?Position>.*?<(?:\w+:)?PanTilt\b([^>]*)>}s;
  return () if !defined $attrs;
  my ($x) = $attrs =~ /\bx="(-?[\d.]+(?:[eE][-+]?\d+)?)"/;
  my ($y) = $attrs =~ /\by="(-?[\d.]+(?:[eE][-+]?\d+)?)"/;
  return () if !defined($x) or !defined($y);
  my ($status) = $content =~ m{<(?:\w+:)?MoveStatus>.*?<(?:\w+:)?PanTilt>\s*(\w+)}s;
  my $spaces = $self->_spaces();
  my ($uri) = $attrs =~ /\bspace="([^"]*)"/;
  my $range = (defined($uri) && $$spaces{pos_uri}{$uri}) || $$spaces{pos};
  if ($range) {
    ($x, $y) = map {
      my ($min, $max) = @{$range->[$_]};
      ($min == -1 and $max == 1) ? ($x, $y)[$_] : (($x, $y)[$_] - $min) / ($max - $min) * 2 - 1;
    } 0 .. 1;
  }
  return ($x, $y, defined($status) ? ($status =~ /^MOVING$/i ? 1 : 0) : undef);
}

# Which way the camera counts its position, per axis.  ONVIF fixes the
# direction of ContinuousMove (positive is right/up) and of the generic
# translation space, but not of the generic position space, and cameras
# differ: a Tapo C520WS (hardware 2.0, firmware 1.2.3 Build 251114, EFlip and
# Reverse off) reports tilt 1 fully down and tilts up on a negative
# RelativeMove, while its ContinuousMove follows the spec.  So the direction is
# taken from the arrows: the first continuous move of an axis that changes the
# reported position tells whether the position grows the same way (1) or the
# other way (-1).  Relative moves and range limits use it from then on; the
# spec says a generic translation is a difference of two generic positions, so
# both run the same way.  Until it is known, a relative move first nudges the
# camera with a short continuous move to find out.  The nudge waits for the
# camera to keep still before and after; an arrow does not wait, so it reads
# the position once each side and teaches nothing if the camera reports
# MOVING as it starts.  A nudge that shows nothing (the end of the travel that
# way, a slow motor, a position in coarse steps) is followed by a longer one
# the other way.  A camera without GetStatus, or whose position does not
# change on a nudge either way, is taken at the spec's word (the first is
# asked for its position again later, see _retryLater).  The camera's own
# Reverse and E-Flip turn every space round together, so they need nothing
# here.
use constant SENSE_NUDGE => 250000;     # microseconds of the finding nudge
use constant SENSE_NUDGE_LONG => 750000; # and of the one the other way, after one that showed nothing
use constant SENSE_NOISE => 0.002;      # a position change this small (a thousandth of the range) is no movement
use constant SENSE_MOVING_READS => 4;   # reads in one place after which MOVING is not believed
use constant SENSE_POLL => 200000;      # microseconds between position reads
use constant SENSE_STILL_MAX => 15;     # reads waiting for the camera to keep still

my @AXES = ('Pan', 'Tilt');

# The position once the camera is still: not MOVING (when it reports that) and
# the same on two reads in a row.  Some cameras wobble in the last digits, so
# the same is within SENSE_NOISE; some report MOVING for ever, so a position
# that holds for SENSE_MOVING_READS more reads is still whatever the status
# says.  () if it cannot be read or does not settle within SENSE_STILL_MAX
# reads.
sub _still {
  my $self = shift;
  my ($same, @last) = (0);
  for (my $read = 0; $read < SENSE_STILL_MAX; $read++) {
    usleep(SENSE_POLL) if $read;
    my @now = $self->_position();
    return () if !@now;
    $same = (@last and abs($now[0] - $last[0]) <= SENSE_NOISE and abs($now[1] - $last[1]) <= SENSE_NOISE) ? $same + 1 : 0;
    @last = @now;
    return @now if $same >= ($now[2] ? SENSE_MOVING_READS : 1);
  }
  Debug('The camera did not keep still, so its direction was not learned this time');
  return ();
}

# Starts watching a continuous move at velocity ($vx, $vy) for an axis whose
# direction is not known yet.  $wait: wait for the camera to keep still (the
# nudge) rather than take one reading (an arrow, which must not stall).
sub _senseStart {
  my ($self, $vx, $vy, $wait) = @_;
  my @v = ($vx // 0, $vy // 0);
  # A sample still open from an arrow whose release has not come (no Auto Stop
  # Timeout) would take this move for that one's.
  delete $$self{sense_sample};
  return if $self->_retryWaits('GetStatus');
  return if !grep { $v[$_] and !$$self{sense}{$AXES[$_]} } 0 .. 1;
  # A camera still on its way somewhere (a preset, the last move) would have
  # that movement taken for this one's, and the direction learned backwards.
  my @from = $self->_position();
  if (!@from) {
    $self->_retryLater('GetStatus');
    Debug('No position from GetStatus; relative moves follow the ONVIF spec');
    return;
  }
  delete $$self{retry}{GetStatus};
  if ($wait) {
    @from = $self->_still() or return;
  } elsif ($from[2]) {
    Debug('The camera is moving, so this arrow does not teach its direction');
    return;
  }
  $$self{sense_sample} = { from => \@from, v => \@v, wait => $wait, spaces => $$self{spaces} };
}

# After the stop: learns the direction of each watched axis that moved.
sub _senseFinish {
  my $self = shift;
  my $sample = delete $$self{sense_sample} or return;
  my @todo = grep { $sample->{v}[$_] and !$$self{sense}{$AXES[$_]} } 0 .. 1;
  return if !@todo;
  # After a nudge, where it stopped, not a reading taken on the way.  After an
  # arrow one reading: a camera still slowing down has moved the right way.
  my @now = $sample->{wait} ? $self->_still() : $self->_position();
  return if !@now;
  # GetNodes answered in between, so the two positions are not in one scale.
  return if $$self{spaces} != $sample->{spaces};
  for (@todo) {
    my $moved = $now[$_] - $sample->{from}[$_];
    if (abs($moved) <= SENSE_NOISE) {
      $self->_senseStuck($_, $sample->{v}[$_]) if $sample->{wait};
      next;
    }
    # Across the end of an endless pan the position jumps the other way.
    next if abs($moved) >= 1;
    my $sense = (($moved > 0) == ($sample->{v}[$_] > 0)) ? 1 : -1;
    $$self{sense}{$AXES[$_]} = $sense;
    if ($sense < 0) {
      Info("The camera counts its $AXES[$_] position the other way round from its"
        .' continuous moves; relative moves and ranges are turned round to match');
    } else {
      Debug("$AXES[$_] position runs the same way as continuous moves");
    }
  }
}

# A nudge of axis $i at velocity $v left the reported position as it was.  At
# the end of its travel that way the camera cannot move, so that alone proves
# nothing; once nudges both ways have shown nothing, the camera does not report
# where it points, and the axis takes the spec direction.
sub _senseStuck {
  my ($self, $i, $v) = @_;
  my $axis = $AXES[$i];
  $$self{sense_stuck}{$axis}{$v > 0 ? 1 : -1} = 1;
  return if keys(%{$$self{sense_stuck}{$axis}}) < 2;
  $$self{sense}{$axis} = 1;
  Info("The camera's $axis position does not change when it moves; relative moves"
    .' on that axis follow the ONVIF spec');
}

# Learns the direction of the axes in ($vx, $vy) that are still unknown with a
# short continuous move that way, of $usec microseconds (SENSE_NUDGE without
# it).  No nudge if the position cannot be read or the camera does not keep
# still.
sub _senseNudge {
  my ($self, $vx, $vy, $usec) = @_;
  $self->_senseStart($vx, $vy, 1);
  return if !$$self{sense_sample};
  Debug('Nudging the camera to learn which way it counts its position');
  $self->_send_velocity($vx, $vy, undef);
  usleep($usec // SENSE_NUDGE);
  $self->_send_stop(1, 0);
  $self->_senseFinish();
}

# =========================================================================
#  Relative moves by direction
# =========================================================================

# moveRel<Dir>, sent by the Watch view on a control with Can Move Relative and
# by zmtrack.pl (Track Motion) on one without Can Move Map.  The pan and tilt
# steps are percent of the position range (-100 to 100), so a step of 10 moves
# a twentieth of the way across.  Without a step the camera moves by 10; a
# step of 0 leaves that axis where it is.  A control with no step set at all
# (_stepsUnset) can only give 0, so there a 0 is no step either.  The speed
# options are not sent.
# Min/Max Pan Range and Min/Max Tilt Range: see the top of this file.
use constant REL_DEFAULT_STEP => 10;

# Whether Min and Max Pan Step and Tilt Step are all empty or 0, as the
# shipped ONVIF Camera and ONVIF rows hold them.  One axis at 0 is a setting
# (track by panning only), and so is a Min equal to a Max above 0 (always that
# step), so those are left alone.
sub _stepsUnset {
  my $self = shift;
  return !grep { $$self{$_} } qw(MinPanStep MaxPanStep MinTiltStep MaxTiltStep);
}

sub _relStep {
  my ($self, $params, $name) = @_;
  my $step = $self->getParam($params, $name, REL_DEFAULT_STEP);
  $step = REL_DEFAULT_STEP if !defined($step) or $step !~ /^\d+(?:\.\d+)?$/
    or ($step == 0 and $self->_stepsUnset());
  $step = 100 if $step > 100;
  return $step / 100;
}

# Min/Max <axis> Range as (min, max) in -1..1, each undef when not set.  A Min
# above the Max is a mistake, so neither is used (and a warning logged once).
# Min equal to Max is no range: the shipped ONVIF Camera and Reolink rows
# hold 0 and 0 there.
sub _ranges {
  my ($self, $axis) = @_;
  my ($min, $max) = map {
    my $v = $self->{$_.$axis.'Range'};
    (defined($v) and $v =~ /^\s*-?\d+(?:\.\d+)?\s*$/) ? $v/100 : undef;
  } qw(Min Max);
  return (undef, undef) if defined($min) and defined($max) and $min == $max;
  if (defined($min) and defined($max) and $min > $max) {
    Warning("Min $axis Range is above Max $axis Range, so neither is used") if !$$self{range_warned}{$axis}++;
    return (undef, undef);
  }
  return ($min, $max);
}

# The limits of one axis as (min, max) in -1..1, or () when neither is set.
sub _relLimits {
  my ($self, $axis) = @_;
  my ($min, $max) = $self->_ranges($axis);
  return () if !defined($min) and !defined($max);
  return ($min // -1, $max // 1);
}

# The position with right and up positive, axes of unknown direction undef;
# () if it cannot be read.
sub _oriented {
  my $self = shift;
  my @raw = $self->_position();
  return () if !@raw;
  return map { $$self{sense}{$AXES[$_]} ? $raw[$_] * $$self{sense}{$AXES[$_]} : undef } 0 .. 1;
}

# Cuts a move of $delta from $pos short at the limits; never moves further out.
sub _relClamp {
  my ($pos, $delta, $min, $max) = @_;
  my $target = $pos + $delta;
  $target = $max if $delta > 0 and $target > $max;
  $target = $min if $delta < 0 and $target < $min;
  my $clamped = $target - $pos;
  return 0 if ($delta > 0 and $clamped <= 0) or ($delta < 0 and $clamped >= 0);
  return $clamped;
}

sub _relMove {
  my ($self, $params, $pan, $tilt) = @_;   # -1, 0 or 1: left/down, none, right/up
  my @d = (
    $pan  ? $pan  * $self->_relStep($params, 'panstep')  : 0,
    $tilt ? $tilt * $self->_relStep($params, 'tiltstep') : 0,
  );
  my @unknown = grep { $d[$_] and !$$self{sense}{$AXES[$_]} } 0 .. 1;
  if (@unknown and !$self->_retryWaits('GetStatus')) {
    my @v = map { $d[$_] && !$$self{sense}{$AXES[$_]} ? ($d[$_] > 0 ? 0.5 : -0.5) : 0 } 0 .. 1;
    $self->_senseNudge(@v);
    # Nothing seen on an axis: at the end of its travel that way, or too small
    # a nudge to see.  The other way and for longer settles it: either the
    # position changes, or the camera does not report where it points.
    my @back = map {
      my $way = $v[$_] > 0 ? 1 : -1;
      ($v[$_] and !$$self{sense}{$AXES[$_]} and $$self{sense_stuck}{$AXES[$_]}{$way}
        and !$$self{sense_stuck}{$AXES[$_]}{-$way}) ? -$v[$_] : 0;
    } 0 .. 1;
    $self->_senseNudge(@back, SENSE_NUDGE_LONG) if !$self->_retryWaits('GetStatus') and grep { $_ } @back;
    for (@unknown) {
      next if $$self{sense}{$AXES[$_]} or $self->_retryWaits('GetStatus');
      # The camera did not keep still long enough to try.
      Debug("$AXES[$_] direction still unknown after the nudge; not moved");
      $d[$_] = 0;
    }
  }

  my @limits = map { $d[$_] ? [$self->_relLimits($AXES[$_])] : [] } 0 .. 1;
  if (grep { @$_ } @limits) {
    my @pos = $self->_retryWaits('GetStatus') ? () : $self->_oriented();
    for (0 .. 1) {
      next if !@{$limits[$_]};
      if (!defined $pos[$_]) {
        Warning("Could not read the camera position, so $AXES[$_] is not moved toward its range limit");
        $d[$_] = 0;
      } else {
        $d[$_] = _relClamp($pos[$_], $d[$_], @{$limits[$_]});
      }
    }
  }

  if (!$d[0] and !$d[1]) {
    Debug('Relative move: nothing to move');
    return;
  }
  $self->_sendRelative(@d);
}

# Sends a RelativeMove by ($dx, $dy), right and up positive, in the camera's
# own direction (see above).
sub _sendRelative {
  my ($self, $dx, $dy) = @_;
  my @t = ($dx * ($$self{sense}{Pan} // 1), $dy * ($$self{sense}{Tilt} // 1));
  # A translation outside the range the camera lists is refused, so a longer
  # step goes as far as the camera takes in one move.
  if (my $range = $self->_spaces()->{rel}) {
    for (0 .. 1) {
      my ($min, $max) = @{$range->[$_]};
      $t[$_] = $max if $t[$_] > $max;
      $t[$_] = $min if $t[$_] < $min;
    }
  }
  my ($x, $y) = map { $_ ? sprintf('%.4f', $_) : 0 } @t;
  Debug("RelativeMove by $x, $y");

  # No space attribute: the default, the generic translation space, is -1..1.
  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <RelativeMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <Translation>
      <PanTilt x="' . $x . '" y="' . $y . '" xmlns="http://www.onvif.org/ver10/schema"/>
    </Translation>
  </RelativeMove>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/RelativeMove');
}

sub moveRelUp        { Debug('Move Rel Up');         $_[0]->_relMove($_[1],  0,  1) }
sub moveRelDown      { Debug('Move Rel Down');       $_[0]->_relMove($_[1],  0, -1) }
sub moveRelLeft      { Debug('Move Rel Left');       $_[0]->_relMove($_[1], -1,  0) }
sub moveRelRight     { Debug('Move Rel Right');      $_[0]->_relMove($_[1],  1,  0) }
sub moveRelUpLeft    { Debug('Move Rel Up-Left');    $_[0]->_relMove($_[1], -1,  1) }
sub moveRelUpRight   { Debug('Move Rel Up-Right');   $_[0]->_relMove($_[1],  1,  1) }
sub moveRelDownLeft  { Debug('Move Rel Down-Left');  $_[0]->_relMove($_[1], -1, -1) }
sub moveRelDownRight { Debug('Move Rel Down-Right'); $_[0]->_relMove($_[1],  1, -1) }

# =========================================================================
#  Manual hold
# =========================================================================

# An arrow or a preset is motion in the picture, which Track Motion (zmtrack.pl)
# would chase.  So they pause motion detection until the camera has stopped
# (GetStatus gives the same position twice in a row and does not report
# MOVING, at most MANUAL_SETTLE_MAX seconds) plus MANUAL_HOLD seconds, unless
# the monitor has "Do motion detection during PTZ motion" (ModectDuringPTZ).
# Relative moves are left to zmtrack.pl, which pauses detection around its own.
# The wait runs in a child process: zmcontrol handles one command at a time,
# so waiting in it would hold up the next arrow, preset or Track Motion move.
# A new hold ends a wait still pending, so it cannot resume detection in the
# middle of the next move.  Detection that something else paused (zmtrack.pl
# around its Return to Home or a preset) is left alone: the hold does not
# resume what it did not pause.
use constant MANUAL_HOLD => 1;
use constant MANUAL_SETTLE_MAX => 10;

sub _holdStart {
  my $self = shift;
  my $pending = $self->_holdCancel();
  my $mon = $self->{Monitor};
  return if !blessed($mon) or !$mon->can('suspendMotionDetection') or $mon->{ModectDuringPTZ};
  if (!$self->_detectionPaused) {
    $mon->suspendMotionDetection();
  } elsif (!$pending) {
    Debug('Motion detection is already paused by something else; no hold');
    return;
  }
  $self->{held} = 1;
}

# Whether the monitor's motion detection is paused, or about to be: zmc acts
# on a suspend request at its next frame, so a request still pending counts.
sub _detectionPaused {
  my $self = shift;
  my $mon = $self->{Monitor};
  return 0 if !ZoneMinder::Memory::zmMemVerify($mon);
  return 1 if (ZoneMinder::Memory::zmMemRead($mon, 'shared_data:action', 1) // 0) & ZoneMinder::Memory::ACTION_SUSPEND();
  return (ZoneMinder::Memory::zmMemRead($mon, 'shared_data:analysing', 1) // 0) == ZoneMinder::Monitor::ANALYSING_NONE();
}

sub _holdEnd {
  my $self = shift;
  return if !$self->{held};
  $self->{held} = 0;
  $self->_inBackground(sub {
    # This only compares positions, so it does not need the spaces.  A child
    # that asked for them would keep the answer, or the failure, to itself.
    local $$self{spaces} = $$self{spaces} // {};
    local $$self{retry};
    my @last = $self->_position();
    for (my $waited = 0; @last and $waited < MANUAL_SETTLE_MAX; $waited += 0.3) {
      usleep(300000);
      my @now = $self->_position();
      last if !@now or (!$now[2] and $now[0] == $last[0] and $now[1] == $last[1]);
      @last = @now;
    }
    usleep(MANUAL_HOLD * 1000000);
    $self->{Monitor}->resumeMotionDetection();
  });
}

# Ends the wait of the last hold if it is still running, and returns true then
# (detection is still paused by that hold).  A wait that already finished is
# reaped here and not signalled.
sub _holdCancel {
  my $self = shift;
  my $pid = delete $self->{hold_pid} or return 0;
  return 0 if waitpid($pid, WNOHANG) != 0;
  kill('TERM', $pid);
  waitpid($pid, 0);
  return 1;
}

# Reaps the wait of the last hold once it has finished, so it does not stay a
# zombie until the next hold.
sub _holdReap {
  my $self = shift;
  my $pid = $self->{hold_pid} or return;
  delete $self->{hold_pid} if waitpid($pid, WNOHANG) != 0;
}

# A flock belongs to the open file, which a child shares, so the child would
# keep zmcontrol's lock until it exits and a restarted control server would be
# refused for up to MANUAL_SETTLE_MAX seconds.  The child closes its copy; the
# lock stays with the server.  Found through /proc, so Linux only: elsewhere the
# lock is only kept as long as the wait.
sub _releaseServerLock {
  opendir(my $dh, '/proc/self/fd') or return;
  for my $fd (grep { /^\d+$/ } readdir($dh)) {
    my $target = readlink("/proc/self/fd/$fd") // next;
    POSIX::close($fd) if $target =~ m{/zmcontrol-\d+\.lock$};
  }
  closedir($dh);
}

# Runs $code in a child process; runs it here if fork fails.
sub _inBackground {
  my ($self, $code) = @_;
  my $pid = fork();
  if (!defined $pid) {
    Warning("Could not start a process to wait for the camera to settle ($!), waiting here");
    $code->();
    return;
  }
  if (!$pid) {
    # zmcontrol's TERM handler only sets a flag; the child must die on TERM.
    $SIG{TERM} = $SIG{INT} = 'DEFAULT';
    _releaseServerLock();
    # The database connection is the parent's: a log line written over it from
    # here would garble the parent's next query.  Leave it to the parent; the
    # logger opens a connection of its own if it needs one.
    {
      no warnings 'once';
      if ($ZoneMinder::Database::dbh) {
        $ZoneMinder::Database::dbh->{InactiveDestroy} = 1;
        $ZoneMinder::Database::dbh = undef;
      }
    }
    eval { $code->(); };
    Error("Waiting for the camera to settle failed: $@") if $@;
    eval { $ZoneMinder::Database::dbh->disconnect() if $ZoneMinder::Database::dbh; };
    # Skip destructors: the sockets belong to the parent.
    POSIX::_exit(0);
  }
  $self->{hold_pid} = $pid;
}

# =========================================================================
#  Presets
# =========================================================================

sub presetSet {
  my $self   = shift;
  my $params = shift;
  my $preset = $self->getParam($params, 'preset');
  Debug("Set Preset $preset");

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetPreset xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <PresetToken>' . $preset . '</PresetToken>
  </SetPreset>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/SetPreset');
}

sub presetGoto {
  my $self   = shift;
  my $params = shift;
  my $preset = $self->getParam($params, 'preset');
  delete $$self{sense_sample};   # not the movement of an arrow still held
  Debug("Goto Preset $preset");
  $self->_holdStart();

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GotoPreset xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
    <PresetToken>' . $preset . '</PresetToken>
  </GotoPreset>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/GotoPreset');
  $self->_holdEnd();
}

sub presetHome {
  my $self = shift;
  delete $$self{sense_sample};   # not the movement of an arrow still held
  Debug('Goto Home Position');
  $self->_holdStart();

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GotoHomePosition xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $$self{profileToken} . '</ProfileToken>
  </GotoHomePosition>
</s:Body>';

  $self->sendCmd($$self{onvif_path}, $body,
    'http://www.onvif.org/ver20/ptz/wsdl/GotoHomePosition');
  $self->_holdEnd();
}

# =========================================================================
#  Reboot
# =========================================================================

sub reboot {
  my $self = shift;
  Debug('ONVIF SystemReboot');

  my $body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SystemReboot xmlns="http://www.onvif.org/ver10/device/wsdl"/>
</s:Body>';

  $self->sendCmd('/onvif/device_service', $body,
    'http://www.onvif.org/ver10/device/wsdl/SystemReboot');
}

sub reset {
  return $_[0]->reboot();
}

# =========================================================================
#  probe / rtsp_url  (called by ZM's network probe infrastructure)
# =========================================================================

sub probe {
  my ($ip, $username, $password) = @_;

  my $self = ZoneMinder::Control::ONVIF->new();
  $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
  $self->{ua}->agent('ZoneMinder Control Agent/'.ZoneMinder::Base::ZM_VERSION);
  $self->{ua}->ssl_opts(
    verify_hostname => 1,
    SSL_verify_mode => IO::Socket::SSL::SSL_VERIFY_PEER,
  );
  $$self{ssl_verified} = 1;
  $$self{username} = $username;
  $$self{password} = $password;
  $$self{onvif_path} = '/onvif/PTZ';

  my $test_body = '<s:Body><GetSystemDateAndTime xmlns="http://www.onvif.org/ver10/device/wsdl"/></s:Body>';
  my $test_action = 'http://www.onvif.org/ver10/device/wsdl/GetSystemDateAndTime';

  foreach my $port ('80', '443') {
    $$self{host} = $ip;
    $$self{port} = $port;

    # Try HTTP
    $$self{BaseURL} = "http://$ip:$port";
    if ($self->sendCmd('/onvif/device_service', $test_body, $test_action)) {
      return { url => "rtsp://$ip/onvif1", realm => '' };
    }

    # Try HTTPS on 443
    if ($port eq '443') {
      $$self{BaseURL} = "https://$ip:$port";
      if ($self->sendCmd('/onvif/device_service', $test_body, $test_action)) {
        return { url => "rtsp://$ip/onvif1", realm => '' };
      }
    }
  }
  return undef;
}

sub rtsp_url {
  my ($self, $ip) = @_;
  return 'rtsp://' . $ip . '/onvif1';
}

1;
__END__
