# ==========================================================================
#
# Zoneminder Tapo C520WS Control Protocol Module
#
# Based on ZoneMinder ONVIF Control Protocol Module
# Based on the Netcat onvif script by Andrew Bauer (knnniggett@users.sourceforge.net)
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
# There are perl modules required for this script
# Perl modules can be installed using cpan
# To install perl modules using cpan requires the make package so (as root)
#	apt install make
#	cpan
#		o conf make /usr/bin/make
#		o conf commit
# Make sure you have the current cpan version by running (as root)
#	cpan CPAN
# And make sure your changes will be persistent by running
#	cpan YAML
#
# When you run cpan, you will see a recommendation 
# to install a better logging module
# which is recommended but not required (your call)
#	Log::Log4perl
#		cpan Log::Log4perl
#
# This script requires the following perl modules
# If the modules are already installed 
# there is no problem running the cpan installer
# It will tell you when you run the cpan command if it already exists
#	MIME::Base64
#		cpan MIME::Base64
#	Digest::SHA
#		cpan Digest::SHA
#	Data::Dumper
#		cpan Data::Dumper
#	URI
#		cpan URI
#	DateTime
#		cpan DateTime
#	Time::HiRes
#		cpan Time::HiRes
#	LWP::UserAgent
#		cpan LWP::UserAgent
#
# This script is placed into (as of 2023 with Zoneminder 1.36 on Debian 11
#    /usr/share/perl5/ZoneMinder/Control
# after which you restart Zoneminder to initialize (load) this new script
#
# For debugging new scripts, view the log in the Zoneminder GUI
# or (since the Zoneminder log goes off screen quickly)
# Look in /var/log/zm at the control log in file zmcontrol_{monitorID}.log
#
# ==========================================================================
#
# This module contains the implementation of onvif protocol
#
package ZoneMinder::Control::TapoC520WS_ONVIF;

use 5.006;
use strict;
use warnings;
use MIME::Base64;
use Digest::SHA;
use DateTime;
use URI;
use URI::Escape;
use Data::Dumper;

require ZoneMinder::Base;
require ZoneMinder::Control;

our @ISA = qw(ZoneMinder::Control);

# Seconds. The camera answers in milliseconds when it is there at all, so this
# only ever bounds the case where it is not.
use constant HTTP_TIMEOUT => 10;

our %CamParams = ();

my ( $controlUri, $scheme );

# ==========================================================================
#
# This script sends ONVIF compliant commands and may work with other cameras
#
# Configuration options (Source->Control tab)
# - Control Type: ONVIF
# - Control Device: prof0 - this is dependant on camera. It maybe required to sniff the traffic using Wireshark to find this out. If left empty value of "000" will be used.
# - Control Address: <scheme>://[<user>:<password>@]<ip_or_host_of_onvif_enabled_camera>[:port][control_uri]
# - Auto Stop Timeout: 1.00 - how long shold the camera move for when move command is issued. Value of 1.00 means 1s.
# - Track Motion: moves the camera towards motion with relative moves. Tick Can Move Relative in the
#   control type and leave Can Move Map off: moveMap sends an absolute position, not a step.
#   Min/Max Pan Step and Tilt Step are in the same units as the ranges below, percent of the
#   position range (-100 to 100), so a step of 10 is a twentieth of the travel (default 10);
#   a step of 0 leaves that axis still, so Min/Max Tilt Step 0 tracks by pan only.
#   Min/Max Pan Range and Tilt Range, if set, keep tracking inside that part of the travel
#   (percent of the position range, -100 to 100; tilt -100 is fully down).  Min/Max Tilt
#   Range also stop the Up/Down arrows there.  The control server reads them when it starts,
#   so restart it (zmcontrol, or ZoneMinder) after changing them.
# - Track Delay: seconds motion detection stays paused after each tracking move
# - Return Location: Home|Preset 1 - where the camera goes after Return Delay without motion
#
# Absolute minimum required supported "Control Address" would be:
#   - 192.168.1.199
# This will use the following defaults:
#   - port: 80
#   - Control Device: 000
#   - Control URI: /onvif/PTZ
#   - No authentication
#   - No Auto Stop Timeout (on movement command the camera will keep moving until it reaches it's edge)
#
# Example Control Address values:
#   - http://user:password@192.168.1.199:888/onvif/device_control :Connect to camera at IP: 192.168.1.199 on port 888 with "username" and "password" credentials using /onvif/device_control URI
#   - user:password@192.168.1.199                                 :Connect to camera at IP: 192.168.1.199 on default port 80 with "username" and "password" credentials using default /onvif/PTZ URI
#   - 192.168.1.199                                               :Connect to camera at IP: 192.168.1.199 without any authentication and use the default /onvif/PTZ URI over HTTP.
#
# ==========================================================================

use ZoneMinder::Logger qw(:all);
use ZoneMinder::Config qw(:all);

use Time::HiRes qw( usleep );
use LWP::UserAgent;
use Scalar::Util qw(blessed);
use POSIX qw(WNOHANG);
use IO::Socket::SSL;

my $profileToken;

sub open {
  my $self = shift;

  $self->loadMonitor();

  $profileToken = $self->{Monitor}->{ControlDevice};
  if (!$profileToken) { $profileToken = '000'; }

  $self->parseControlAddress($self->{Monitor}->{ControlAddress});

  $self->{ua} = LWP::UserAgent->new(timeout => HTTP_TIMEOUT);
  # Try with SSL verification enabled first
  $self->{ua}->ssl_opts(
      verify_hostname => 1,
      SSL_verify_mode => IO::Socket::SSL::SSL_VERIFY_PEER,
    );
  $self->{ua}->agent('ZoneMinder Control Agent/'.ZoneMinder::Base::ZM_VERSION);

  $self->{state} = 'open';
  $self->{ssl_verified} = 1;  # Track if we're using SSL verification
}

sub parseControlAddress {
  my $self = shift;
  my $controlAddress = shift;

  #make sure url start with a scheme
  if ( $controlAddress !~ m'^https?://') {
    $controlAddress = 'http://'.$controlAddress;
  }

  my $url = URI->new($controlAddress);
  $$self{scheme} = $url->scheme;
  @$self{'username','password'} = split /:/, $url->userinfo, 2 if $url->userinfo;
  $$self{password} = URI::Escape::uri_unescape($$self{password});

  #If we have no explicitly defined port
  $$self{port} = $url->port ? $url->port : $url->default_port;
  $$self{path} = $url->path ? $url->path : '/onvif/PTZ';

  # URI returns an IPv6 host without the brackets a URL and a Host header need.
  $$self{address} = $url->host;
  $$self{address} = '['.$$self{address}.']' if $$self{address} =~ /:/;
  $$self{BaseURL} = $$self{scheme}.'://'.$$self{address}.':'.$$self{port};
  Debug("Using address $$self{BaseURL}$$self{path}, username $$self{username}");
}

sub digestBase64 {
  my ($nonce, $date, $password) = @_;
  my $shaGenerator = Digest::SHA->new(1);
  $shaGenerator->add($nonce . $date . $password);
  return encode_base64($shaGenerator->digest, '');
}

sub authentificationHeader {
  my ($username, $password) = @_;
  my @set = ('0' ..'9', 'A' .. 'Z', 'a' .. 'z');
  my $nonce = join '' => map $set[rand @set], 1 .. 20;

  my $nonceBase64 = encode_base64($nonce, '');
  my $currentDate = DateTime->now()->iso8601().'Z';

  return '
<s:Header>
  <Security s:mustUnderstand="1" xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">
    <UsernameToken xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">
      <Username>' . $username . '</Username>
      <Password Type="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordDigest">' . digestBase64($nonce, $currentDate, $password) . '</Password>
      <Nonce EncodingType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary">' . $nonceBase64 . '</Nonce>
      <Created xmlns="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd">' . $currentDate . '</Created>
    </UsernameToken>
  </Security>
</s:Header>';
}

sub sendCmd {
  my $self = shift;
  my $cmd = shift;
  my $msg_body = shift;
  my $content_type = shift;
  my $result = undef;

  my $msg = '
    <s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope">'.
        ($$self{username} ? authentificationHeader(@$self{'username','password'}) : '') .
    $msg_body . '
    </s:Envelope>';

  # $cmd ($controlUri) is never set; the request goes to the Control Address.
  my $server_endpoint = $$self{BaseURL}.$$self{path};
  $self->printMsg($server_endpoint, 'Tx');
  $self->_holdReap;
  my $req = HTTP::Request->new(POST => $server_endpoint);
  $req->header('content-type' => $content_type);
  $req->header('Host' => $$self{address} . ':' . $$self{port});
  $req->header('content-length' => length($msg));
  $req->header('accept-encoding' => 'gzip, deflate');
  $req->header('connection' => 'Close');
  $req->content($msg);

  my $res = $self->{ua}->request($req);
  
  # If SSL verification failed, retry without verification
  if (!$res->is_success && $self->{ssl_verified} && $res->status_line =~ /SSL|certificate|verify/i) {
    Warning("SSL certificate verification failed for $server_endpoint (" . $res->status_line . "), retrying without verification");
    $self->{ua}->ssl_opts(
      verify_hostname => 0,
      SSL_verify_mode => IO::Socket::SSL::SSL_VERIFY_NONE,
      SSL_hostname => ''
    );
    $self->{ssl_verified} = 0;
    $res = $self->{ua}->request($req);
  }
  
  if ( $res->is_success ) {
    $self->{last_response} = $res->content;
    Debug("Success sending PTZ command, :".$res->content);
    $result = !undef;
  } else {
    Error("After sending PTZ command, camera returned the following error:'".$res->status_line()."'\nMSG:$msg\nResponse:".$res->content);
  }
  return $result;
}

sub getCamParams {
  my $self = shift;
  my $msg = '
<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope">
  <s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
    <GetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
      <VideoSourceToken>000</VideoSourceToken>
    </GetImagingSettings>
  </s:Body>
</s:Envelope>';

  my $server_endpoint = $$self{BaseURL}.'/onvif/imaging';
  my $req = HTTP::Request->new(POST => $server_endpoint);
  $req->header('content-type' => 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/imaging/wsdl/GetImagingSettings"');
  $req->header('Host' => $$self{address} . ':' . $$self{port});
  $req->header('content-length' => length($msg));
  $req->header('accept-encoding' => 'gzip, deflate');
  $req->header('connection' => 'Close');
  $req->content($msg);

  my $res = $self->{ua}->request($req);

  # If SSL verification failed, retry without verification
  if (!$res->is_success && $self->{ssl_verified} && $res->status_line =~ /SSL|certificate|verify/i) {
    Warning("SSL certificate verification failed for $server_endpoint (" . $res->status_line . "), retrying without verification");
    $self->{ua}->ssl_opts(
      verify_hostname => 0,
      SSL_verify_mode => IO::Socket::SSL::SSL_VERIFY_NONE,
      SSL_hostname => ''
    );
    $self->{ssl_verified} = 0;
    $res = $self->{ua}->request($req);
  }

  if ( $res->is_success ) {
    # We should really use an xml or soap library to parse the xml tags
    my $content = $res->decoded_content;

    if ( $content =~ /.*<tt:(Brightness)>(.+)<\/tt:Brightness>.*/ ) {
      $CamParams{$1} = $2;
    }
    if ( $content =~ /.*<tt:(Contrast)>(.+)<\/tt:Contrast>.*/ ) {
      $CamParams{$1} = $2;
    }
  } else {
    Error("Unable to retrieve camera image settings:'".$res->status_line()."'");
  }
}

#autoStop
#This makes use of the ZoneMinder Auto Stop Timeout on the Control Tab
sub autoStop {
  my $self = shift;
  my $autostop = shift;
  my $iszoom = shift;

  if ( $autostop ) {
    # Control::loadMonitor already turned AutoStopTimeout into microseconds,
    # which is what usleep takes.  A bare flag value (zmcontrol --autostop
    # in direct mode gives 1) is a number of seconds.
    my $duration = ($autostop < 1000) ? $autostop * 1000000 : int($autostop);
    Debug("Calculate duration $duration from autostop($autostop) and AutoStopTimeout ".$self->{Monitor}{AutoStopTimeout});

    my $cmd = $controlUri;
    my $msg_body;
    if ( $iszoom) {
      $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <Stop xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
    <PanTilt>false</PanTilt>
    <Zoom>true</Zoom>
  </Stop>
</s:Body>';
    } else {
      $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <Stop xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
    <PanTilt>true</PanTilt>
    <Zoom>false</Zoom>
  </Stop>
</s:Body>';
    }

    my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/Stop"';
    usleep($duration);
    $self->sendCmd($cmd, $msg_body, $content_type);
    $self->_holdEnd;
  }
}

# Reboot
sub reboot {
  my $self = shift;
  my $cmd = '';
  my $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SystemReboot xmlns="http://www.onvif.org/ver10/device/wsdl"/>
</s:Body>
';

  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver10/device/wsdl/SystemReboot"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

# Reset(Reboot) the Camera
sub reset {
  my $self = shift;
  my $cmd = '';
  my $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SystemReboot xmlns="http://www.onvif.org/ver10/device/wsdl"/>
</s:Body>
';

  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver10/device/wsdl/SystemReboot"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

sub moveMap {
  my $self = shift;
  my $params = shift;
  my $x = $self->getParam($params,'xcoord');
  my $y = $self->getParam($params,'ycoord');
  # ONVIF positions are normalised to -1..1, the click arrives in image pixels
  $x = sprintf('%.4f', 2 * $x / ($self->{Monitor}->{Width} || 1) - 1);
  $y = sprintf('%.4f', 1 - 2 * $y / ($self->{Monitor}->{Height} || 1));
  Debug("Move map to $x x $y");

  my $cmd = $controlUri;
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <AbsoluteMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $profileToken . '</ProfileToken>
    <Position>
      <PanTilt x="'.$x.'" y="'.$y.'" xmlns="http://www.onvif.org/ver10/schema"/>
    </Position>
    <Speed>
      <Zoom x="1" xmlns="http://www.onvif.org/ver10/schema"/>
    </Speed>
  </AbsoluteMove>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/AbsoluteMove"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

sub moveRel {
  my $self = shift;
  my $params = shift;
  my $x = $self->getParam($params,'xcoord');
  my $speed = $self->getParam($params,'speed');
  my $y = $self->getParam($params,'ycoord');
  Debug("Move rel to $x x $y");

  my $cmd = $controlUri;
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <RelativeMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $profileToken . '</ProfileToken>
    <Translation>
      <PanTilt x="'.$x.'" y="'.$y.'" xmlns="http://www.onvif.org/ver10/schema" space="http://www.onvif.org/ver10/tptz/PanTiltSpaces/PositionGenericSpace"/>
      <Zoom x="1"/>
    </Translation>
  </RelativeMove>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/RelativeMove"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

# Manual hold: presets and the arrow buttons pause motion detection while the
# camera moves, unless the monitor has "Do motion detection during PTZ motion",
# so the move is not seen as motion and Track Motion does not chase it.
# Detection resumes once the camera has stopped (its position no longer
# changes, at most MANUAL_SETTLE_MAX seconds) plus MANUAL_HOLD seconds.  That
# wait runs in a child process: the control server handles one command at a
# time, so waiting in it would hold up the next arrow, preset or Track Motion
# move.  A new hold ends a wait still pending, so it cannot resume detection
# in the middle of the next move.  Detection that something else paused (zmtrack.pl
# around its Return to Home or a preset) is left alone: the hold does not resume
# what it did not pause.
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
    my @last = $self->_position();
    for (my $waited = 0; @last and $waited < MANUAL_SETTLE_MAX; $waited += 0.3) {
      usleep(300000);
      my @now = $self->_position();
      last if !@now or ($now[0] == $last[0] and $now[1] == $last[1]);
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

# Relative moves by direction, sent by the Watch view on a control with
# Can Move Relative and by zmtrack.pl (Track Motion) on one without Can Move Map.
# The pan and tilt steps are in the same units as the ranges below: percent of
# the position range, -100 to 100, so a step of 10 moves a twentieth of the way
# across.  Without a step the camera moves by 10; a step of 0 leaves that axis where it is, so Min/Max Tilt Step 0 tracks by pan only.
# The speed options are not sent; the camera moves at its own speed.
#
# Min/Max Pan Range and Min/Max Tilt Range, when set, keep relative moves
# inside that part of the camera's travel, as a percentage of its position
# range (-100 to 100; tilt -100 is fully down).  The position is read from the
# camera (GetStatus) before each move; a move is cut short at the limit, and an
# axis with a limit is not moved when the position cannot be read.
use constant REL_DEFAULT_STEP => 10;

sub _relStep {
  my $self = shift;
  my $params = shift;
  my $name = shift;
  my $step = $self->getParam($params, $name, REL_DEFAULT_STEP);
  $step = REL_DEFAULT_STEP if !defined($step) or $step !~ /^\d+(?:\.\d+)?$/;
  $step = 100 if $step > 100;
  return $step / 100;
}

# Min/Max <axis> Range as (min, max) in -1..1, each undef when not set.  A
# Min above the Max is a mistake, so neither is used (and a warning logged).
sub _ranges {
  my $self = shift;
  my $axis = shift;  # Pan or Tilt
  my ($min, $max) = map {
    my $v = $self->{$_.$axis.'Range'};
    (defined($v) and $v =~ /^\s*-?\d+(?:\.\d+)?\s*$/) ? $v/100 : undef;
  } qw(Min Max);
  if (defined($min) and defined($max) and $min > $max) {
    Warning("Min $axis Range is above Max $axis Range, so neither is used") if !$self->{range_warned}{$axis}++;
    return (undef, undef);
  }
  return ($min, $max);
}

# The limits of one axis as (min, max) in -1..1, or () when neither is set.
sub _relLimits {
  my $self = shift;
  my $axis = shift;
  my ($min, $max) = $self->_ranges($axis);
  return () if !defined($min) and !defined($max);
  return ($min // -1, $max // 1);
}

# The camera's pan/tilt position (x, y) from GetStatus, or () if not readable,
# with tilt -1 fully down.  The C520WS has tilt upside down in GetStatus and
# RelativeMove (y=1 is fully down, a relative y of -0.2 tilts up), though not
# in ContinuousMove; this module turns it round both ways, so its own tilt
# values have negative = down throughout.  Measured on hardware 2.0, firmware
# 1.2.3 Build 251114, with EFlip and Reverse off: it is the firmware, not a
# flipped image.
sub _position {
  my $self = shift;
  my $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GetStatus xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
  </GetStatus>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/GetStatus"';
  $self->{last_response} = undef;
  return () if !$self->sendCmd($controlUri, $msg_body, $content_type);
  my ($attrs) = ($self->{last_response} // '') =~ m{<(?:\w+:)?Position>.*?<(?:\w+:)?PanTilt\b([^>]*)>}s;
  return () if !defined $attrs;
  my ($x) = $attrs =~ /\bx="(-?[\d.]+(?:[eE][-+]?\d+)?)"/;
  my ($y) = $attrs =~ /\by="(-?[\d.]+(?:[eE][-+]?\d+)?)"/;
  return () if !defined($x) or !defined($y);
  return ($x, -$y);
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
  my $self = shift;
  my $params = shift;
  my $pan = shift;   # -1 left, 1 right, 0 none
  my $tilt = shift;  # -1 down, 1 up, 0 none
  my $dx = $pan ? $pan * $self->_relStep($params, 'panstep') : 0;
  my $dy = $tilt ? $tilt * $self->_relStep($params, 'tiltstep') : 0;

  my @pan_limits = $dx ? $self->_relLimits('Pan') : ();
  my @tilt_limits = $dy ? $self->_relLimits('Tilt') : ();
  if (@pan_limits or @tilt_limits) {
    my ($px, $py) = $self->_position();
    if (!defined $py) {
      Warning('Could not read the camera position, so the axes with a range limit are not moved');
      $dx = 0 if @pan_limits;
      $dy = 0 if @tilt_limits;
    } else {
      $dx = _relClamp($px, $dx, @pan_limits) if @pan_limits;
      $dy = _relClamp($py, $dy, @tilt_limits) if @tilt_limits;
    }
  }

  if (!$dx and !$dy) {
    Debug('Relative move: nothing to move');
    return;
  }
  $self->_sendRelative($dx, $dy);
}

# Sends a RelativeMove by ($dx, $dy), tilt negative = down (see _position).
sub _sendRelative {
  my ($self, $dx, $dy) = @_;
  my $x = $dx ? sprintf('%.4f', $dx) : 0;
  my $y = $dy ? sprintf('%.4f', -$dy) : 0;
  Debug("Relative move by $x, ".($dy ? sprintf('%.4f', $dy) : 0).' (tilt sent upside down)');

  # No space attribute: the default, the generic translation space, is -1..1.
  my $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <RelativeMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
    <Translation>
      <PanTilt x="'.$x.'" y="'.$y.'" xmlns="http://www.onvif.org/ver10/schema"/>
    </Translation>
  </RelativeMove>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/RelativeMove"';
  $self->sendCmd($controlUri, $msg_body, $content_type);
}

# The arrow buttons, as a continuous move at velocity ($x, $y).  Toward a
# Min/Max Tilt Range that is set, Up and Down become a relative move that ends
# at the limit (a Stop, on release or after Auto Stop Timeout, still ends it
# early) and the diagonals only pan: a continuous move cannot be told where to
# stop.  Moves away from a limit, and pans, cost no GetStatus.
sub _conMove {
  my ($self, $x, $y) = @_;
  if ($y) {
    my ($min, $max) = $self->_ranges('Tilt');
    my $edge = $y < 0 ? $min : $max;
    if (defined $edge) {
      my (undef, $py) = $self->_position();
      if (!defined $py) {
        Warning('Could not read the camera position, so it is not tilted toward the Tilt Range limit');
        $y = 0;
      } elsif ($x) {
        $y = 0;
      } else {
        my $room = $edge - $py;
        if ($y * $room > 0) {
          $self->_sendRelative(0, $room);
        } else {
          Debug('Tilt at its range limit: nothing to move');
        }
        return;
      }
      return if !$x;
    }
  }
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/ContinuousMove"';
  $self->sendCmd($controlUri, moveCamera('move', $x, $y), $content_type);
}

sub moveRelUp        { Debug('Move Rel Up');         $_[0]->_relMove($_[1],  0,  1) }
sub moveRelDown      { Debug('Move Rel Down');       $_[0]->_relMove($_[1],  0, -1) }
sub moveRelLeft      { Debug('Move Rel Left');       $_[0]->_relMove($_[1], -1,  0) }
sub moveRelRight     { Debug('Move Rel Right');      $_[0]->_relMove($_[1],  1,  0) }
sub moveRelUpLeft    { Debug('Move Rel Up-Left');    $_[0]->_relMove($_[1], -1,  1) }
sub moveRelUpRight   { Debug('Move Rel Up-Right');   $_[0]->_relMove($_[1],  1,  1) }
sub moveRelDownLeft  { Debug('Move Rel Down-Left');  $_[0]->_relMove($_[1], -1, -1) }
sub moveRelDownRight { Debug('Move Rel Down-Right'); $_[0]->_relMove($_[1],  1, -1) }

sub moveCamera {
  my $type = shift;
  my $x = shift;
  my $y = shift;
  my $msg_move_body = '';

  if ( $type eq 'move' ) {
    $msg_move_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <ContinuousMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
      <Velocity>
        <PanTilt x="'.$x.'" y="'.$y.'" xmlns="http://www.onvif.org/ver10/schema"/>
      </Velocity>
  </ContinuousMove>
</s:Body>';
  } elsif ( $type eq 'zoom' ) {
    $msg_move_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <ContinuousMove xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
    <Velocity>
      <Zoom x="'.$x.'" xmlns="http://www.onvif.org/ver10/schema"/>
    </Velocity>
  </ContinuousMove>
</s:Body>';
  }

  return $msg_move_body;
}

#Up Arrow
sub moveConUp {
  Debug('Move Up');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(0, 0.5);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout}, 0);
}

#Down Arrow
sub moveConDown {
  Debug('Move Down');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(0, -0.5);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout}, 0);
}

#Left Arrow
sub moveConLeft {
  Debug('Move Left');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(-0.49, 0);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout}, 0);
}

#Right Arrow
sub moveConRight {
  Debug('Move Right');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(0.49, 0);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},0);
}

#Zoom In
sub zoomConTele {
  Debug('Zoom Tele');
  my $self = shift;
  my $cmd = $controlUri;
  my $msg_body = moveCamera("zoom","0.49","0");
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/ContinuousMove"';
  $self->sendCmd($cmd, $msg_body, $content_type);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},1);
}

#Zoom Out
sub zoomConWide {
  Debug('Zoom Wide');
  my $self = shift;
  my $cmd = $controlUri;
  my $msg_body = moveCamera("zoom","-0.49","0");
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/ContinuousMove"';
  $self->sendCmd($cmd, $msg_body, $content_type);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},1);
}

sub zoomStop {
  Debug('Zoom Stop');
  my $self = shift;
  my $cmd = $controlUri;
  my $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <Stop xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
    <PanTilt>false</PanTilt>
    <Zoom>true</Zoom>
  </Stop>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/Stop"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

#Diagonally Up Right Arrow
#This camera does not have builtin diagonal commands so we emulate them
sub moveConUpRight {
  Debug('Move Diagonally Up Right');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(0.5, 0.5);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},0);
}

#Diagonally Down Right Arrow
#This camera does not have builtin diagonal commands so we emulate them
sub moveConDownRight {
  Debug('Move Diagonally Down Right');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(0.5, -0.5);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},0);
}

#Diagonally Up Left Arrow
#This camera does not have builtin diagonal commands so we emulate them
sub moveConUpLeft {
  Debug('Move Diagonally Up Left');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(-0.5, 0.5);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},0);
}

#Diagonally Down Left Arrow
#This camera does not have builtin diagonal commands so we emulate them
sub moveConDownLeft {
  Debug('Move Diagonally Down Left');
  my $self = shift;
  $self->_holdStart;
  $self->_conMove(-0.5, -0.5);
  $self->autoStop($self->{Monitor}->{AutoStopTimeout},0);
}

#Stop
sub moveStop {
  Debug('Move Stop');
  my $self = shift;
  my $cmd = $controlUri;
  my $msg_body = '
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <Stop xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>'.$profileToken.'</ProfileToken>
    <PanTilt>true</PanTilt>
    <Zoom>true</Zoom>
  </Stop>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/Stop"';
  $self->sendCmd($cmd, $msg_body, $content_type);
  $self->_holdEnd;
}

#Set Camera Preset
sub presetSet {
  my $self = shift;
  my $params = shift;
  my $preset = $self->getParam($params, 'preset');
  Debug("Set Preset $preset");
  my $cmd = $controlUri;
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetPreset xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $profileToken . '</ProfileToken>
    <PresetToken>'.$preset.'</PresetToken>
  </SetPreset>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/SetPreset"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

#Recall Camera Preset
sub presetGoto {
  my $self = shift;
  my $params = shift;
  my $preset = $self->getParam($params, 'preset');

  Debug("Goto Preset $preset");
  my $cmd = $controlUri;
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GotoPreset xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $profileToken . '</ProfileToken>
    <PresetToken>'.$preset.'</PresetToken>
  </GotoPreset>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/GotoPreset"';
  $self->_holdStart;
  $self->sendCmd( $cmd, $msg_body, $content_type );
  $self->_holdEnd;
}

#Recall Camera Preset
sub presetHome {
  my $self = shift;
  my $params = shift;

  Debug("Goto Home preset");
  my $cmd = $controlUri;
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <GotoHomePosition xmlns="http://www.onvif.org/ver20/ptz/wsdl">
    <ProfileToken>' . $profileToken . '</ProfileToken>
  </GotoHomePosition>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/ptz/wsdl/GotoHomePosition"';
  $self->_holdStart;
  $self->sendCmd( $cmd, $msg_body, $content_type );
  $self->_holdEnd;
}

#Horizontal Patrol
#To be determined if this camera supports this feature
sub horizontalPatrol {
  Debug('Horizontal Patrol');
  my $self = shift;
  my $cmd = '';
  my $msg ='';
  my $content_type = '';
  # $self->sendCmd( $cmd, $msg, $content_type );
  Error('PTZ Command not implemented in control script.');
}

#Horizontal Patrol Stop
#To be determined if this camera supports this feature
sub horizontalPatrolStop {
  Debug('Horizontal Patrol Stop');
  my $self = shift;
  my $cmd = '';
  my $msg ='';
  my $content_type = '';
  #    $self->sendCmd( $cmd, $msg, $content_type );
  Error('PTZ Command not implemented in control script.');
}

# Increase Brightness
sub irisAbsOpen {
  Debug("Iris $CamParams{Brightness}");
  my $self = shift;
  my $params = shift;
  $self->getCamParams() unless($CamParams{Brightness});
  my $step = $self->getParam($params, 'step');
  my $max = 100;

  $CamParams{Brightness} += $step;
  $CamParams{Brightness} = $max if ($CamParams{Brightness} > $max);

  my $cmd = 'onvif/imaging';
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>000</VideoSourceToken>
    <ImagingSettings>
      <Brightness xmlns="http://www.onvif.org/ver10/schema">'.$CamParams{Brightness}.'</Brightness>
    </ImagingSettings>
    <ForcePersistence>true</ForcePersistence>
  </SetImagingSettings>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/imaging/wsdl/SetImagingSettings"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

# Decrease Brightness
sub irisAbsClose {
  Debug("Iris $CamParams{Brightness}");
  my $self = shift;
  my $params = shift;
  $self->getCamParams() unless($CamParams{Brightness});
  my $step = $self->getParam($params, 'step');
  my $min = 0;

  $CamParams{Brightness} -= $step;
  $CamParams{Brightness} = $min if ($CamParams{Brightness} < $min);

  my $cmd = 'onvif/imaging';
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>000</VideoSourceToken>
    <ImagingSettings>
      <Brightness xmlns="http://www.onvif.org/ver10/schema">'.$CamParams{Brightness}.'</Brightness>
    </ImagingSettings>
    <ForcePersistence>true</ForcePersistence>
  </SetImagingSettings>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/imaging/wsdl/SetImagingSettings"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

# Increase Contrast
sub whiteAbsIn {
  Debug("Iris $CamParams{Contrast}");
  my $self = shift;
  my $params = shift;
  $self->getCamParams() unless($CamParams{Contrast});
  my $step = $self->getParam($params, 'step');
  my $max = 100;

  $CamParams{Contrast} += $step;
  $CamParams{Contrast} = $max if ($CamParams{Contrast} > $max);

  my $cmd = 'onvif/imaging';
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>000</VideoSourceToken>
    <ImagingSettings>
      <Contrast xmlns="http://www.onvif.org/ver10/schema">'.$CamParams{Contrast}.'</Contrast>
    </ImagingSettings>
    <ForcePersistence>true</ForcePersistence>
  </SetImagingSettings>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/imaging/wsdl/SetImagingSettings"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

# Decrease Contrast
sub whiteAbsOut {
  Debug("Iris $CamParams{Contrast}");
  my $self = shift;
  my $params = shift;
  $self->getCamParams() unless($CamParams{Contrast});
  my $step = $self->getParam($params, 'step');
  my $min = 0;

  $CamParams{Contrast} -= $step;
  $CamParams{Contrast} = $min if ($CamParams{Contrast} < $min);

  my $cmd = 'onvif/imaging';
  my $msg_body ='
<s:Body xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <SetImagingSettings xmlns="http://www.onvif.org/ver20/imaging/wsdl">
    <VideoSourceToken>000</VideoSourceToken>
    <ImagingSettings>
      <Contrast xmlns="http://www.onvif.org/ver10/schema">'.$CamParams{Contrast}.'</Contrast>
    </ImagingSettings>
    <ForcePersistence>true</ForcePersistence>
  </SetImagingSettings>
</s:Body>';
  my $content_type = 'application/soap+xml; charset=utf-8; action="http://www.onvif.org/ver20/imaging/wsdl/SetImagingSettings"';
  $self->sendCmd($cmd, $msg_body, $content_type);
}

1;
__END__
