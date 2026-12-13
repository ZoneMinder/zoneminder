# ==========================================================================
#
# ZoneMinder HikVision Control Protocol Module
# Copyright (C) 2016 Terry Sanders
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either version 2
# of the License, or (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program; if not, write to the Free Software
# Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
#
# ==========================================================================
#
# This module contains an implementation of the HikVision ISAPI camera control
# protocol
#
package ZoneMinder::Control::HikVision;

use 5.006;
use strict;
use warnings;

require ZoneMinder::Base;
require ZoneMinder::Control;

our @ISA = qw(ZoneMinder::Control);

# Seconds. The camera answers in milliseconds when it is there at all, so this
# only ever bounds the case where it is not.
use constant HTTP_TIMEOUT => 10;

# ==========================================================================
#
# HiKVision ISAPI Control Protocol
#
# Set the following:
# ControlAddress: username:password@camera_webaddress:port
# ControlDevice: IP Camera Model or Device 1
#
# ==========================================================================

use ZoneMinder::Logger qw(:all);

use Time::HiRes qw( usleep );

use LWP::UserAgent;
use HTTP::Cookies;
use URI;
use URI::Encode qw(uri_encode);
use URI::Escape qw(uri_unescape);
use Data::Dumper;
use XML::LibXML;
#use Crypt::Mode::CBC;
#use Crypt::Cipher::AES;

my $ChannelID = 1;              # Usually...
my $DefaultFocusSpeed = 50;     # Should be between 1 and 100
my $DefaultIrisSpeed = 50;      # Should be between 1 and 100
my $uri;


sub open {
  my $self = shift;
  $self->loadMonitor();
  $$self{port} = 80;

  # Create a UserAgent for the requests
  $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
  $self->{ua}->cookie_jar( {} );

  # Extract the username/password host/port from ControlAddress
  if ($self->{Monitor}{ControlAddress} 
      and
    $self->{Monitor}{ControlAddress} ne 'user:pass@ip'
      and
    $self->{Monitor}{ControlAddress} ne 'user:port@ip'
  ) {
    Debug('Using ControlAddress for credentials: '.urlForLog($self->{Monitor}{ControlAddress}));
    $uri = URI->new($self->{Monitor}->{ControlAddress});
    $uri = URI->new('http://'.$self->{Monitor}->{ControlAddress}) if !$uri->can('host');
    $$self{host} = $uri->host();
    $$self{port} = $uri->port() if $uri->port();
    if ( $uri->userinfo()) {
      # userinfo is percent-encoded when the password holds @ or :
      # split on the first colon only, so a raw colon in the password is kept
      my ( $user, $pass ) = split( /:/, $uri->userinfo(), 2 );
      @$self{'username','password'} = ( uri_unescape($user), defined($pass) ? uri_unescape($pass) : undef );
    } else {
      $$self{username} = $self->{Monitor}->{User};
      $$self{password} = $self->{Monitor}->{Pass};
    }
    # Check if it is a host and port or just a host
    if ( $$self{host} !~ /:.*:/ and $$self{host} =~ /([^:]+):(.+)/ ) {
      $$self{host} = $1;
      $$self{port} = $2 ? $2 : $$self{port};
    }
  } elsif ($self->{Monitor}{Path}) {
    Debug('Using Path for credentials: '.urlForLog($self->{Monitor}{Path}));
    if (($self->{Monitor}->{Path} =~ /^(?<PROTOCOL>(https?|rtsp):\/\/)?(?<USERNAME>[^:@]+)?:?(?<PASSWORD>[^\/@]+)?@(?<ADDRESS>[^:\/]+)/)) {
Debug("Have " . $+{USERNAME});
      my ($user, $pass) = ($+{USERNAME}, $+{PASSWORD});
      $$self{username} = uri_unescape($user) if $user and !$$self{username};
      $$self{password} = uri_unescape($pass) if $pass and !$$self{password};
      $$self{host} = $+{ADDRESS} if $+{ADDRESS};
    } elsif (($self->{Monitor}->{Path} =~ /^(?<PROTOCOL>(https?|rtsp):\/\/)?(?<ADDRESS>[^:\/]+)/)) {
      $$self{host} = $+{ADDRESS} if $+{ADDRESS};
      $$self{username} = $self->{Monitor}->{User} if $self->{Monitor}->{User} and !$$self{username};
      $$self{password} = $self->{Monitor}->{Pass} if $self->{Monitor}->{Pass} and !$$self{password};
    } else {
      $$self{username}= $self->{Monitor}->{User} if $self->{Monitor}->{User} and !$$self{username};
      $$self{password} = $self->{Monitor}->{Pass} if $self->{Monitor}->{Pass} and !$$self{password};
    }
    $uri = URI->new($self->{Monitor}->{Path});
    $uri->scheme('http');
    $uri->port(80);
    $uri->path('');
    $$self{host} = $uri->host();
  } else {
    Debug('Not using credentials');
  }
  # Save the base url
  $self->{BaseURL} = 'http://'.$self->_host_port();
  $ChannelID = $self->{Monitor}{ControlDevice} if $self->{Monitor}{ControlDevice} and ($self->{Monitor}{ControlDevice} =~ /^\d+$/);
  $$self{realm} = defined($self->{Monitor}->{ControlDevice}) ? $self->{Monitor}->{ControlDevice} : '';

  # Save and test the credentials
  if (defined($$self{username})) {
    Debug("Credentials: $$self{host}:$$self{port}, realm:$$self{realm}, user $$self{username}");
    $self->{ua}->credentials($self->_host_port(), $$self{realm}, $$self{username}, $$self{password});
  } # end if defined user

  my $url = '/ISAPI/System/deviceInfo';
  if ($self->get_realm($url)) {
    $self->{state} = 'open';
    return !undef;
  }
  return undef;
} # end sub open

# URI returns an IPv6 host without the brackets a URL needs.
sub _host_port {
  my $self = shift;
  my $host = $$self{host} =~ /:/ ? '['.$$self{host}.']' : $$self{host};
  return $host.':'.$$self{port};
}

sub get {
  my $self = shift;
  my $url = $self->{BaseURL}.shift;
  Debug("Getting $url");
  my $response = $self->{ua}->get($url);
  #Debug('Response: '. $response->status_line . ' ' . $response->content);
  return $response;
}

sub PutCmd {
  my $self = shift;
  my $cmd = shift;
  my $content = shift;
  if (!$cmd) {
    Error('No cmd specified in PutCmd');
    return;
  }
  my $req = HTTP::Request->new(PUT => $self->{BaseURL}.'/'.$cmd);
  if ( defined($content) ) {
    $req->content_type('application/x-www-form-urlencoded; charset=UTF-8');
    $req->content('<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $content);
  }
  my $res = $self->{ua}->request($req);
  if (!$res->is_success) {
    # The camera timeouts connections at short intervals. When this
    # happens the user agent connects again and uses the same auth tokens.
    # The camera rejects this and asks for another token but the UserAgent
    # just gives up. Because of this I try the request again and it should
    # succeed the second time if the credentials are correct.
    #
    # Apparently it is necessary to create a new ua
    
    if ( $res->code == 401 ) {
      $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
      $self->{ua}->cookie_jar( {} );
      $self->{ua}->credentials($self->_host_port(), $$self{realm}, $$self{username}, $$self{password});

      $res = $self->{ua}->request($req);
      if (!$res->is_success) {
        # Check for username/password
        if ( $self->{Monitor}{ControlAddress} =~ /.+:(.+)@.+/ ) {
          Info('Check username/password is correct');
        } elsif ( $self->{Monitor}{ControlAddress} =~ /^[^:]+@.+/ ) {
          Info('No password in Control Address. Should there be one?');
        } elsif ( $self->{Monitor}{ControlAddress} =~ /^:.+@.+/ ) {
          Info('Password but no username in Control Address.');
        } else {
          Info('Missing username and password in Control Address.');
        }
        Error($res->status_line);
      }
    } else {
      Error($res->status_line);
    }
  } else {
    Debug("Success sending $cmd: ".$res->content);
  } # end unless res->is_success
  Debug($res->content);
} # end sub putCmd
#
# The move continuous functions all call moveVector
# with the direction to move in. This includes zoom
#
sub moveVector {
  my $self = shift;
  my $pandirection  = shift;
  my $tiltdirection = shift;
  my $zoomdirection = shift;
  my $params = shift;
  my $command;                    # The ISAPI/PTZ command

  my $duration = $self->duration($params);

  my $momentxml;
  if( $duration ) {
    $momentxml = "<Momentary><duration>$duration</duration></Momentary>";
    $command = "ISAPI/PTZCtrl/channels/$ChannelID/momentary";
  } else {
    $momentxml = '';
    $command = "ISAPI/PTZCtrl/channels/$ChannelID/continuous";
  }
  # Calculate movement speeds
  my $x = $pandirection  * $self->getParam( $params, 'panspeed', 0 );
  my $y = $tiltdirection * $self->getParam( $params, 'tiltspeed', 0 );
  my $z = $zoomdirection * $self->getParam( $params, 'speed', 0 );
  # Create the XML
  my $xml = '<PTZData>';
  if ($x or $y or $z) {
    $xml .= "<pan>$x</pan>" if $x;
    $xml .= "<tilt>$y</tilt>" if $y;
    $xml .= "<zoom>$z</zoom>" if $z;
  } else {
    # A stop must say so explicitly. An empty PTZData is ignored by some
    # cameras, which then keep moving.
    $xml .= '<pan>0</pan><tilt>0</tilt><zoom>0</zoom>';
  }
  $xml .= $momentxml.'</PTZData>';
  # Send it to the camera
  $self->PutCmd($command, $xml);
}
sub zoomStop         { $_[0]->moveVector(  0,  0, 0, splice(@_,1)); }
sub moveStop         { $_[0]->moveVector(  0,  0, 0, splice(@_,1)); }
sub moveConUp        { $_[0]->moveVector(  0,  1, 0, splice(@_,1)); }
sub moveConUpRight   { $_[0]->moveVector(  1,  1, 0, splice(@_,1)); }
sub moveConRight     { $_[0]->moveVector(  1,  0, 0, splice(@_,1)); }
sub moveConDownRight { $_[0]->moveVector(  1, -1, 0, splice(@_,1)); }
sub moveConDown      { $_[0]->moveVector(  0, -1, 0, splice(@_,1)); }
sub moveConDownLeft  { $_[0]->moveVector( -1, -1, 0, splice(@_,1)); }
sub moveConLeft      { $_[0]->moveVector( -1,  0, 0, splice(@_,1)); }
sub moveConUpLeft    { $_[0]->moveVector( -1,  1, 0, splice(@_,1)); }
sub zoomConTele      { $_[0]->moveVector(  0,  0, 1, splice(@_,1)); }
sub zoomConWide      { $_[0]->moveVector(  0,  0,-1, splice(@_,1)); }
#
# Presets including Home set and clear
#
sub presetGoto {
  my $self = shift;
  my $params = shift;
  my $preset = $self->getParam($params,'preset');
  $self->PutCmd("ISAPI/PTZCtrl/channels/$ChannelID/presets/$preset/goto");
}
sub presetSet {
  my $self = shift;
  my $params = shift;
  my $preset = $self->getParam($params,'preset');
  my $xml = "<PTZPreset><id>$preset</id></PTZPreset>";
  $self->PutCmd("ISAPI/PTZCtrl/channels/$ChannelID/presets/$preset",$xml);
}
sub presetHome {
  my $self = shift;
  my $params = shift;
  $self->PutCmd("ISAPI/PTZCtrl/channels/$ChannelID/homeposition/goto");
}

sub duration() {
  my $self = shift;
  my $params = shift;
  my $autostop = $self->getParam($params, 'autostop', 0);
  my $duration = $autostop * $self->{Monitor}{AutoStopTimeout};
  $duration = ($duration < 1000) ? $duration * 1000 : int($duration/1000);
  # Change from microseconds to milliseconds or seconds to milliseconds
  Debug("Calculate duration $duration from autostop($autostop) and AutoStopTimeout ".$self->{Monitor}{AutoStopTimeout});
  return $duration;
}
#
# Focus controls all call Focus with a +/- speed
#
sub Focus {
  my $self = shift;
  my $speed = shift;
  my $xml = "<FocusData><focus>$speed</focus></FocusData>";
  $self->PutCmd("ISAPI/System/Video/inputs/channels/$ChannelID/focus",$xml);
}
sub focusConNear {
  my $self = shift;
  my $params = shift;

  my $duration = $self->duration($params);
  # Get the focus speed
  my $speed = $self->getParam( $params, 'speed', $DefaultFocusSpeed );
  $self->Focus(-$speed);
  if ($duration) {
    usleep($duration * 1000);
    $self->Focus(0);
  }
}
sub Near {
  my $self = shift;
  my $params = shift;
  $self->Focus(-$DefaultFocusSpeed);
}
sub focusAbsNear {
  my $self = shift;
  my $params = shift;

  # Get the focus speed
  my $speed = $self->getParam( $params, 'speed', $DefaultFocusSpeed );
  $self->Focus(-$speed);
}
sub focusRelNear {
  my $self = shift;
  my $params = shift;
  # Get the focus speed
  my $speed = $self->getParam( $params, 'speed', $DefaultFocusSpeed );
  $self->Focus(-$speed);
}
sub focusConFar {
  my $self = shift;
  my $params = shift;

  my $duration = $self->duration($params);
  # Get the focus speed
  my $speed = $self->getParam( $params, 'speed', $DefaultFocusSpeed );
  $self->Focus($speed);
  if($duration) {
    usleep($duration * 1000);
    $self->Focus(0);
  }
}
sub Far {
  my $self = shift;
  my $params = shift;
  $self->Focus($DefaultFocusSpeed);
}
sub focusAbsFar {
  my $self = shift;
  my $params = shift;

  # Get the focus speed
  my $speed = $self->getParam( $params, 'speed', $DefaultFocusSpeed );
  $self->Focus($speed);
}
sub focusRelFar {
  my $self = shift;
  my $params = shift;

  # Get the focus speed
  my $speed = $self->getParam( $params, 'speed', $DefaultFocusSpeed );
  $self->Focus($speed);
}
#
# Iris controls all call Iris with a +/- speed
#
sub Iris {
  my $self = shift;
  my $speed = shift;

  my $xml = "<IrisData><iris>$speed</iris></IrisData>";
  $self->PutCmd("ISAPI/System/Video/inputs/channels/$ChannelID/iris",$xml);
}
sub irisConClose {
  my $self = shift;
  my $params = shift;

  my $duration = $self->duration($params);
  # Get the iris speed
  my $speed = $self->getParam( $params, 'speed', $DefaultIrisSpeed );
  $self->Iris(-$speed);
  if($duration) {
    usleep($duration * 1000);
    $self->Iris(0);
  }
}
sub Close {
  my $self = shift;
  my $params = shift;

  $self->Iris(-$DefaultIrisSpeed);
}
sub irisAbsClose {
  my $self = shift;
  my $params = shift;

  # Get the iris speed
  my $speed = $self->getParam( $params, 'speed', $DefaultIrisSpeed );
  $self->Iris(-$speed);
}
sub irisRelClose {
  my $self = shift;
  my $params = shift;

  # Get the iris speed
  my $speed = $self->getParam( $params, 'speed', $DefaultIrisSpeed );
  $self->Iris(-$speed);
}
sub irisConOpen {
  my $self = shift;
  my $params = shift;

  my $duration = $self->duration($params);
  # Get the iris speed
  my $speed = $self->getParam( $params, 'speed', $DefaultIrisSpeed );
  $self->Iris($speed);
  if($duration) {
    usleep($duration * 1000);
    $self->Iris(0);
  }
}
sub Open {
  my $self = shift;
  my $params = shift;

  $self->Iris($DefaultIrisSpeed);
}
sub irisAbsOpen {
  my $self = shift;
  my $params = shift;

  # Get the iris speed
  my $speed = $self->getParam( $params, 'speed', $DefaultIrisSpeed );
  $self->Iris($speed);
}
sub irisRelOpen {
  my $self = shift;
  my $params = shift;

  # Get the iris speed
  my $speed = $self->getParam( $params, 'speed', $DefaultIrisSpeed );
  $self->Iris($speed);
}
#
# reset and reboot the device
#
# ISAPI has no "reset PTZ to defaults" command. The Controls row advertises
# CanReset, so map it to the reboot endpoint.
sub reset {
  my $self = shift;

  Debug('Camera reset (reboot)');
  $self->reboot();
}

sub reboot {
  my $self = shift;

  $self->PutCmd('ISAPI/System/reboot');
}
#
# Supplement / white light control.
#
# Hik/LTS models expose their illuminators via
# ISAPI/Image/channels/<n>/supplementLight. ColorVu models (e.g. the LTS
# CMIP1342WE-28MDA) advertise a colorVuWhiteLight mode; IR-only models advertise
# only irLight/close. The set of modes a given camera supports is read from the
# .../supplementLight/capabilities document.
#
# We GET the current supplementLight document, rewrite only <supplementLightMode>,
# and PUT the whole document back. Sending the full document (rather than a
# minimal one-field PUT) preserves the std-cgi namespace and the sibling
# brightness/EventIntelligence fields the firmware rejects PUTs without.
#
# The helpers below take/return plain strings and lists so they are unit-testable
# without a camera (see t/hikvision_light.t).
#
# Pick the mode for "light on": prefer a white light, fall back to IR.
sub light_on_mode {
  my %has = map { $_ => 1 } @_;
  return 'colorVuWhiteLight' if $has{colorVuWhiteLight};
  return 'whiteLight'        if $has{whiteLight};
  return 'irLight'           if $has{irLight};
  return undef;
}
# Pick the mode for "light off": restore the camera's smart/auto default where it
# has one so night IR keeps working, else plain IR, else fully close.
sub light_off_mode {
  my %has = map { $_ => 1 } @_;
  return 'eventIntelligence' if $has{eventIntelligence};
  return 'irLight'           if $has{irLight};
  return 'close';
}
# Current <supplementLightMode> value from a supplementLight document.
sub light_mode_from_xml {
  my ($xml) = @_;
  return undef if !defined $xml;
  return $xml =~ m{<supplementLightMode\b[^>]*>\s*([^<\s]+)} ? $1 : undef;
}
# The opt="a,b,c" mode list from a supplementLight capabilities document.
sub light_modes_from_caps {
  my ($xml) = @_;
  return () if !defined $xml;
  return $xml =~ m{<supplementLightMode\b[^>]*\bopt="([^"]*)"} ? split(/,/, $1) : ();
}
# Rewrite <supplementLightMode> to $mode, leaving namespace and siblings intact.
sub light_apply_mode {
  my ($xml, $mode) = @_;
  $xml =~ s{(<supplementLightMode\b[^>]*>)\s*[^<]*(</supplementLightMode>)}{$1$mode$2};
  return $xml;
}
# Map the active mode to the toggle button state: "On" iff it is the on-mode.
sub light_status_from {
  my ($current, @modes) = @_;
  return undef if !defined $current;
  my $on = light_on_mode(@modes);
  return (defined $on and $current eq $on) ? 'On' : 'Off';
}

# GET with a one-shot re-auth retry. The control daemon calls open() once at
# startup and then issues requests much later; by then the camera has often
# dropped the kept-alive connection and the UserAgent gives up on the stale
# digest token with a 401. Rebuilding the ua and retrying re-authenticates
# (same workaround PutCmd/PutXML use for writes).
sub GetWithRetry {
  my ($self, $url) = @_;
  my $r = $self->get($url);
  if ($r and !$r->is_success and $r->code == 401) {
    $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
    $self->{ua}->cookie_jar({});
    $self->{ua}->credentials($self->_host_port(), $$self{realm}, $$self{username}, $$self{password});
    $r = $self->get($url);
  }
  return $r;
}

sub supplementLightModes {
  my $self = shift;
  my $r = $self->GetWithRetry("/ISAPI/Image/channels/$ChannelID/supplementLight/capabilities");
  return () if !$r or !$r->is_success;
  return light_modes_from_caps($r->content);
}

sub supplementLightDoc {
  my $self = shift;
  my $r = $self->GetWithRetry("/ISAPI/Image/channels/$ChannelID/supplementLight");
  if (!$r or !$r->is_success) {
    Error('HikVision: supplementLight GET failed: '.($r ? $r->status_line : 'no response'));
    return undef;
  }
  return $r->content;
}

# PUT a complete XML document (one that already carries its own <?xml?> prolog
# and namespace), retrying once on the 401 the camera throws after dropping a
# kept-alive connection (same workaround as PutCmd).
sub PutXML {
  my ($self, $cmd, $content) = @_;
  if (!$cmd) {
    Error('No cmd specified in PutXML');
    return;
  }
  my $req = HTTP::Request->new(PUT => $self->{BaseURL}.'/'.$cmd);
  $req->content_type('application/xml; charset=UTF-8');
  $req->content($content);
  my $res = $self->{ua}->request($req);
  if (!$res->is_success and $res->code == 401) {
    $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
    $self->{ua}->cookie_jar({});
    $self->{ua}->credentials($self->_host_port(), $$self{realm}, $$self{username}, $$self{password});
    $res = $self->{ua}->request($req);
  }
  if (!$res->is_success) {
    Error('supplementLight PUT failed: '.$res->status_line.' '.$res->content);
  } else {
    Debug('supplementLight set: '.$res->content);
  }
  return $res;
}

sub Light {
  my ($self, $on) = @_;
  my $doc = $self->supplementLightDoc();
  if (!defined $doc) {
    Error('HikVision: supplementLight not available on this model');
    return;
  }
  my @modes = $self->supplementLightModes();
  # If the capabilities document was unavailable, fall back to whatever the
  # current document reveals plus close, so we can still toggle.
  @modes = ((light_mode_from_xml($doc) // ()), 'close') if !@modes;
  my $mode = $on ? light_on_mode(@modes) : light_off_mode(@modes);
  if (!defined $mode) {
    Error('HikVision: no supplementLight mode available for '.($on ? 'on' : 'off'));
    return;
  }
  $self->PutXML("ISAPI/Image/channels/$ChannelID/supplementLight", light_apply_mode($doc, $mode));
}
sub lightOn  { $_[0]->Light(1); }
sub lightOff { $_[0]->Light(0); }

# Status-aware toggle support: returns { WhiteLight => 'On'|'Off'|undef } in the
# same shape the web UI's updateLightButton() already consumes.
sub lightStatus {
  my $self = shift;
  my $doc = $self->supplementLightDoc();
  return { WhiteLight => undef } if !defined $doc;
  my @modes = $self->supplementLightModes();
  @modes = (light_mode_from_xml($doc) // ()) if !@modes;
  return { WhiteLight => light_status_from(light_mode_from_xml($doc), @modes) };
}

my %config_types = (
    'ISAPI/System/deviceInfo' => {
    },
    'ISAPI/System/time' => {
    },
    'ISAPI/System/time/ntpServers' => {
    },
    'ISAPI/System/Network/interfaces' => {
    },
    'ISAPI/System/logServer' => {
    },
    'ISAPI/Streaming/channels/1' => {
      Video => {
        videoResolutionWidth => { value=>1920 },
        videoResolutionHeight => { value=>1080 },
        maxFrameRate => { value=>1000}, # appears to be fps * 100
        keyframeInterval => {value=>5000},
      }
    },
    'ISAPI/Streaming/channels/101' => {
      Video => {
        videoResolutionWidth => { value=>1920 },
        videoResolutionHeight => { value=>1080 },
        maxFrameRate => { value=>1000}, # appears to be fps * 100
        keyframeInterval => {value=>5000},
      }
    },
    'ISAPI/Streaming/channels/102' => {
      Video => {
        videoResolutionWidth => { value=>1920 },
        videoResolutionHeight => { value=>1080 },
        maxFrameRate => { value=>1000}, # appears to be fps * 100
        keyframeInterval => {value=>5000},
      }
    },
    'ISAPI/System/Video/inputs/channels/1/overlays' => {
    },
    'ISAPI/System/Video/inputs/channels/101/overlays' => {
    },
    'ISAPI/System/Video/inputs/channels/1/motionDetectionExt' => {
    },
    'ISAPI/System/Network/Integrate' => {
    },
    'ISAPI/Security/ONVIF/users' => {
    },
    'ISAPI/Security/users' => {
    },
  );

sub xml_apply_updates {
  my ( $dom, $updates ) = @_;
  foreach my $cat ( keys %{$updates} ) {
    Debug("Applying update for cat $cat");
    foreach my $key ( split('/', $cat) ) {
      Debug("Applying update for key $key");
      my @tags =  $dom->getElementsByTagName($key);
      if (!@tags) {
        if (defined($$updates{$key})) {
          Debug("Found no tags matching $key in " . $dom->toString());
          my $e = XML::LibXML::Element->new($key);
          $dom->addChild($e);
          push @tags, $e;
        }
      }
      foreach my $tag ( @tags ) {
        if (! defined($$updates{$key})) {
          Debug("Removing $key from " . $tag->toString());
          $tag->getParentNode()->removeChild($tag);
        } elsif ( ! ref $$updates{$key} ) {
          $tag->removeChildNodes();
          $tag->appendText($$updates{$key});
          Debug( "Applying $key => $$updates{$key} " . $tag->toString());
        } else {
          Debug("Descending for $tag $$updates{$key}");
          xml_apply_updates($tag, $$updates{$key});
        }
      } # end foreach tag
    } # end foreach key
  } # end foreach category

} # end sub

sub xml_to_hash {
  my ($self, $xml) = @_;
  if (! $xml) {
    Warning("No xml passed to xml_to_hash $self $xml");
    return 
  }
  my %updates;

  foreach my $node ($xml->childNodes()) {
    next if $node->nodeName eq '#text';
    my @children = $node->childNodes();
    if (@children == 1 and $children[0]->nodeName eq '#text') {
      #print "Have a value for ".$node->nodeName."\n";
      $updates{$node->nodeName} = $node->textContent;
    } else {
      #print "Recursing for ".$node->nodeName."\n";
      #recurse
      my %u = $self->xml_to_hash($node);
      if ( %u ) {
        $updates{$node->nodeName} = \%u;
      }
    }
  }
  return %updates;
}

sub get_config {
  my $self = shift;
  my %config;
  foreach my $category ( @_ ? @_ : keys %config_types ) {
    my $response = $self->get('/'.$category);
    Debug($response->content);
    my $dom = XML::LibXML->load_xml(string => $response->content);
    if (!$dom) {
      Error('No document from :'.$response->content());
      return;
    }
    my $xml = $dom->documentElement();
    my %c = $self->xml_to_hash($xml);
    if (%c) {
      $config{$category} = \%c;
    }
  } # end foreach category
  return \%config;
}

sub set_config {
  my $self = shift;
  my $diff = shift;
  foreach my $category ( @_ ? @_ : keys %config_types ) {
    if (! $$diff{$category}) {
      Debug("No changes for category $category");
      next;
    }
    Debug("Applying $category");

    my $response = $self->get('/'.$category);
    my $dom = XML::LibXML->load_xml(string => $response->content);
    if (!$dom) {
      Error('No document from :'.$response->content());
      return undef;
    }
    my $xml = $dom->documentElement();
    xml_apply_updates($xml, $$diff{$category});
    my $req = HTTP::Request->new(PUT=>$self->{BaseURL}.'/'.$category);
    Debug($xml->toString());
    $req->content($xml->toString());

    $response = $self->{ua}->request($req);
    if (!$response->is_success()) {
	    Error('status:'.$response->status_line);
	    Debug($response->content);
	    return undef;
    } else {
	    Debug('status:'.$response->status_line);
	    Debug($response->content);
    }
  }
  return !undef;
}


sub probe {
  my ($ip, $username, $password) = @_;

  my $self = new ZoneMinder::Control::HikVision();
  $self->set_credentials($username, $password);
  # Create a UserAgent for the requests
  $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
  $self->{ua}->cookie_jar( {} );

  foreach ( '80','443' ) {
    $$self{port} = $_;
    if ($self->get_realm('/ISAPI/Streaming/channels/101')) {
      return {
        url => 'http://'.$$self{username}.':'.$$self{password}.'@'.$ip.':'.$$self{port}.'/h264',
        realm => $$self{realm},
      };
    }
  } # end foreach port
  return undef;
}

sub profiles {
}

sub rtsp_url {
  my ($self, $ip) = @_;
  return 'rtsp://'.$ip.'/Streaming/Channels/101';
}

my %latest_firmware = (
  'I918L' => {
    latest_version=>'V5.7.1',
    build=>20211130,
    url=>'https://download.annke.com/firmware/4K_IPC/C800_5.7.1_211130.zip'
  },
  'DS-2CD2126G2-I' => {
    'latest_version'=>'V5.7.0',
    build=>240507,
    url=>'https://assets.hikvision.com/prd/public/all/files/202405/1715716961127/Firmware__V5.7.0_240507_S3000573675.zip',
    file=>'Firmware__V5.7.0_240507_S3000573675.zip',
  },
  'DS-2CD2046G2-I' => {
    'latest_version'=>'V5.7.18',
    build=>240826,
    url=>'https://assets.hikvision.com/prd/public/all/files/202409/Firmware__V5.7.18_240826_S3000597013.zip',
    file=>'Firmware__V5.7.18_240826_S3000597013.zip',
  },
  'DS-2CD2146G2-I' => {
    'latest_version'=>'V5.7.18',
    build=>240826,
    url=>'https://assets.hikvision.com/prd/public/all/files/202409/Firmware__V5.7.18_240826_S3000597013.zip',
    file=>'Firmware__V5.7.18_240826_S3000597013.zip',
  },
  'DS-2CD2142FWD-I' => {
    latest_version=>'V5.5.82',
    build=>190909,
    file=>'IPC_R6_EN_STD_5.5.82_190909.zip',
    url=>'https://www.hikvisioneurope.com/eu/portal/portal/Technical%20Materials/00%20%20Network%20Camera/00%20%20Product%20Firmware/R6%20platform%20%282X22FWD%2C%202X42FWD%2C%202X52%2C64X4FWD%2C1X31%2C1X41%29/V5.5.82_Build190909/IPC_R6_EN_STD_5.5.82_190909.zip',
  },
);

sub check_firmware {
  my $self = shift;
  my $config = $self->get_config('ISAPI/System/deviceInfo');
  print Dumper($config);
  my $model = $$config{'ISAPI/System/deviceInfo'}{model};
  if (!$model) {
    print "No model\n";
    return;
  }
  my $firmware = $$config{'ISAPI/System/deviceInfo'}{firmwareVersion};
  if ($latest_firmware{$model}) {
    my %result = %{$latest_firmware{$model}};
    $result{current_version} = $firmware;
    $result{current_build} = $$config{'ISAPI/System/deviceInfo'}{firmwareReleasedDate};
    $result{update_available} = $self->firmware_older($firmware, $result{latest_version});
    return %result;
  } else {
    Debug("We don't have a listing for latest firmware for ($model)");
  }
  return;
}

sub update_firmware {
  my $self = shift;
  my $firmware = shift;
  my $response = $self->put('/ISAPI/System/updateFirmware', $firmware);
}

1;
__END__
