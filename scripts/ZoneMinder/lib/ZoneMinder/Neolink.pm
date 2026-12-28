# ==========================================================================
#
# ZoneMinder Neolink Module
# Copyright (C) 2026 ZoneMinder Inc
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
# Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
#
# ==========================================================================
#
# The configuration zmneolink.pl gives each monitor's neolink, built from a
# monitor whose Source Path is
#
#   neolink://[user[:pass]@]host[:port][/main|/sub|/extern][?channel=N]
#
# Nothing here touches the database or the configuration, so the tests can
# load it by itself. parse_neolink_url() and camera_name() must agree with
# NeolinkHelperUrl() in src/zm_utils.cpp: zmc asks neolink for the camera by
# the name written here.
#
package ZoneMinder::Neolink;

use 5.006;
use strict;
use warnings;

require Exporter;
our @ISA = qw(Exporter);
our @EXPORT_OK = qw(is_neolink_url parse_neolink_url camera_name toml_string build_config monitor_port neolink_binary monitor_secrets);

# ZM_PATH_NEOLINK as the program to run, or undef when neolink is not
# installed there: it must be the absolute path of an executable file.
# IsExecutableFile() in src/zm_utils.cpp is zmc's side of the same question.
sub neolink_binary {
  my $path = shift;
  my ($binary) = (defined($path) ? $path : '') =~ m{^(/[\w.+/-]+)$};
  return (defined($binary) and -f $binary and -x _) ? $binary : undef;
}

sub is_neolink_url {
  my $url = shift;
  return (defined($url) and $url =~ m{^neolink://}i) ? 1 : 0;
}

sub uri_decode {
  my $text = shift;
  $text =~ s/%([0-9A-Fa-f]{2})/chr(hex($1))/ge;
  return $text;
}

# { host, port, channel, stream, user, pass } or undef. user and pass are
# undef when the url has no userinfo; they are percent-decoded.
sub parse_neolink_url {
  my $url = shift;
  return undef if !is_neolink_url($url);
  my $rest = substr($url, length('neolink://'));
  $rest =~ s/#.*$//s;

  my ($authority, $path, $query) = $rest =~ m{^([^/?]*)(/[^?]*)?(?:\?(.*))?$}s;
  return undef if !defined($authority);

  my ($user, $pass);
  if ($authority =~ /^(.*)\@([^\@]*)$/s) {
    my $userinfo = $1;
    $authority = $2;
    ($user, $pass) = split(/:/, $userinfo, 2);
    $user = uri_decode($user) if defined($user);
    $pass = uri_decode($pass) if defined($pass);
  }

  my ($host, $port);
  if ($authority =~ /^\[([^\]]*)\](?::(.+))?$/s) {
    ($host, $port) = ($1, $2);
  } elsif ($authority =~ /^([^:]*)(?::(.+))?$/s and $authority !~ /:$/) {
    ($host, $port) = ($1, $2);
  } else {
    return undef;
  }
  return undef if !defined($host) or $host eq '' or $host !~ /^[A-Za-z0-9.:-]+$/;
  if (defined($port)) {
    return undef if $port !~ /^[0-9]{1,5}$/ or $port < 1 or $port > 65535;
    $port += 0;
  } else {
    $port = 9000;
  }

  my $stream;
  if (!defined($path) or $path eq '/' or $path eq '/main') {
    $stream = 'main';
  } elsif ($path eq '/sub') {
    $stream = 'sub';
  } elsif ($path eq '/extern') {
    $stream = 'extern';
  } else {
    return undef;
  }

  my $channel = 0;
  if (defined($query) and $query ne '') {
    return undef if $query !~ /^channel=([0-9]{1,5})$/ or $1 > 255;
    $channel = $1 + 0;
  }

  return {
    host    => $host,
    port    => $port,
    channel => $channel,
    stream  => $stream,
    user    => $user,
    pass    => $pass,
  };
}

# The camera's name in neolink's configuration and in the RTSP path.
sub camera_name {
  my $source = shift;
  my $host = lc($$source{host});
  $host =~ tr/:/_/;
  return $host.'_'.$$source{port}.'_'.$$source{channel};
}

# Each monitor has its own neolink, on ZM_NEOLINK_PORT plus the monitor's Id
# (zm_monitor.cpp adds them the same way). undef when that is not a port.
sub monitor_port {
  my ($base, $id) = @_;
  return undef if !defined($base) or !defined($id) or $base !~ /^[0-9]{1,5}$/ or $id !~ /^[0-9]{1,9}$/;
  return undef if $base < 1 or $id < 1 or $base + $id > 65535;
  return $base + $id;
}

# The passwords to hide in neolink's output: the monitor's Pass, and one given
# in a neolink:// path, as written there and decoded. Longest first, so a
# shorter one never leaves part of a longer one showing. Under 4 characters
# they are left out, as they would mask ordinary words.
sub monitor_secrets {
  my $monitor = shift;
  my @secrets = ($$monitor{Pass});
  foreach my $path ($$monitor{Path}, $$monitor{SecondPath}) {
    my $source = parse_neolink_url($path);
    next if !$source or !defined($$source{pass});
    my ($authority) = $path =~ m{^neolink://([^/?#]*)}i;
    my ($raw) = $authority =~ /^[^:\@]*:(.*)\@[^\@]*$/s;
    push @secrets, $$source{pass}, $raw;
  }
  my %seen;
  return [ sort { length($b) <=> length($a) }
    grep { defined($_) and length($_) >= 4 and !$seen{$_}++ } @secrets ];
}

# A TOML basic string. Bytes above 0x7f are kept as they are (UTF-8 from the
# database stays UTF-8).
sub toml_string {
  my $text = shift;
  $text = '' if !defined($text);
  $text =~ s/\\/\\\\/g;
  $text =~ s/"/\\"/g;
  $text =~ s/([\x00-\x1f\x7f])/sprintf('\\u%04X', ord($1))/ge;
  return '"'.$text.'"';
}

# build_config($rtsp_port, \@monitors) with each monitor a hash of Id, Path,
# SecondPath, User and Pass. Returns the configuration text (undef when no
# monitor needs neolink), the cameras as { name => [monitor ids] } and a list
# of messages about paths that were left out.
#
# Credentials in the url win over the monitor's Username and Password; the
# first monitor to name a camera decides them. An empty password is left out:
# that is how a camera that has not been set up yet logs in.
sub build_config {
  my ($rtsp_port, $monitors) = @_;
  my (@order, %cameras, %ids, @problems);

  foreach my $monitor (@$monitors) {
    foreach my $field (qw(Path SecondPath)) {
      my $url = $$monitor{$field};
      next if !is_neolink_url($url);
      my $source = parse_neolink_url($url);
      if (!$source) {
        push @problems, "Monitor $$monitor{Id}: $field is not a valid neolink:// path";
        next;
      }
      my $name = camera_name($source);
      push @{$ids{$name}}, $$monitor{Id} if !grep { $_ == $$monitor{Id} } @{$ids{$name} || []};
      next if $cameras{$name};
      my $user = defined($$source{user}) ? $$source{user} : $$monitor{User};
      my $pass = defined($$source{user}) ? $$source{pass} : $$monitor{Pass};
      $user = 'admin' if !defined($user) or $user eq '';
      my $address = ($$source{host} =~ /:/ ? '['.$$source{host}.']' : $$source{host}).':'.$$source{port};
      $cameras{$name} = {
        user    => $user,
        pass    => $pass,
        address => $address,
        channel => $$source{channel},
      };
      push @order, $name;
    }
  }
  return (undef, {}, \@problems) if !@order;

  # Loopback only: the streams have no authentication of their own.
  my $text = "bind = \"127.0.0.1\"\nbind_port = ".int($rtsp_port)."\n";
  foreach my $name (@order) {
    my $camera = $cameras{$name};
    $text .= "\n[[cameras]]\n";
    $text .= 'name = '.toml_string($name)."\n";
    $text .= 'username = '.toml_string($$camera{user})."\n";
    $text .= 'password = '.toml_string($$camera{pass})."\n" if defined($$camera{pass}) and $$camera{pass} ne '';
    $text .= 'address = '.toml_string($$camera{address})."\n";
    $text .= 'channel_id = '.$$camera{channel}."\n";
    # neolink otherwise registers with Google's push service every few seconds,
    # drops the camera when nobody is watching, and answers with a test picture
    # under the camera's name until the camera's stream is there, which zmc
    # would record as if it came from the camera.
    $text .= "push_notifications = false\n";
    $text .= "idle_disconnect = false\n";
    $text .= "use_splash = false\n";
  }
  return ($text, \%ids, \@problems);
}

1;
__END__

=head1 NAME

ZoneMinder::Neolink - neolink configuration for neolink:// monitors

=head1 SYNOPSIS

  use ZoneMinder::Neolink qw(build_config);
  my ($text, $cameras, $problems) = build_config(8654, \@monitors);

=head1 DESCRIPTION

See the comments at the top of this file and zmneolink.pl.

=cut
