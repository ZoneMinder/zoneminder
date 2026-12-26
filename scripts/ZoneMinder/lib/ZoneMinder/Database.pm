# ==========================================================================
#
# ZoneMinder Database Module
# Copyright (C) 2001-2008  Philip Coombes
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
# This module contains the common definitions and functions used by the rest
# of the ZoneMinder scripts
#
package ZoneMinder::Database;

use 5.006;
use strict;
use warnings;
use version;

require Exporter;
require ZoneMinder::Base;

our @ISA = qw(Exporter ZoneMinder::Base);

# Items to export into callers namespace by default. Note: do not export
# names by default without a very good reason. Use EXPORT_OK instead.
# Do not simply export all your public functions/methods/constants.

# This allows declaration   use ZoneMinder ':all';
# If you do not need this, moving things directly into @EXPORT or @EXPORT_OK
# will save memory.
our %EXPORT_TAGS = (
    functions => [ qw(
      zmDbConnect
      zmDbDisconnect
      zmDbGetMonitors
      zmDbGetMonitor
      zmDbGetMonitorAndControl
      zmDbDo
      zmDbExecute
      zmSQLExecute
      zmDbFetchOne
      zmDbSupportsFeature
      zmDbHostAndPort
      ) ]
    );
push( @{$EXPORT_TAGS{all}}, @{$EXPORT_TAGS{$_}} ) foreach keys %EXPORT_TAGS;

our @EXPORT_OK = ( @{ $EXPORT_TAGS{all} } );

our @EXPORT = qw();

our $VERSION = $ZoneMinder::Base::VERSION;

# ==========================================================================
#
# Database Access
#
# ==========================================================================

use ZoneMinder::Logger qw(:all);

require ZoneMinder::Config;

our $dbh = undef;

# Which DBD do we drive the database with? DBD::mysql 5 refuses to connect to a
# MariaDB server, so prefer DBD::MariaDB when it is installed: it drives both
# MySQL and MariaDB. Cached because the answer cannot change within a process.
#
# ZM_DB_TYPE is deliberately not consulted. It also builds the PHP PDO dsn, and
# PDO has no MariaDB driver, so its only working value is mysql whichever server
# is in use.
my $db_driver;
sub zmDbDriver {
  return $db_driver if defined $db_driver;

  $db_driver = eval { require DBD::MariaDB; 1 } ? 'MariaDB' : 'mysql';
  Debug("Using DBD::$db_driver to reach the database");
  return $db_driver;
}

# Split ZM_DB_HOST into a host and an optional port or socket path. A bracketed
# IPv6 literal keeps its colons and loses the brackets, because DBI takes the
# bare address; a bare IPv6 literal (two or more colons) is the host with no
# port.
sub zmDbHostAndPort {
  my $value = shift // '';
  my ($host, $portOrSocket);
  if ( $value =~ /^\[([^\]]+)\](?::(.*))?$/ ) {
    ( $host, $portOrSocket ) = ( $1, $2 );
  } elsif ( $value =~ m{^([^:]+):(/.*)$} ) {
    # A socket path may itself contain colons
    ( $host, $portOrSocket ) = ( $1, $2 );
  } elsif ( ( () = $value =~ /:/g ) > 1 ) {
    $host = $value;
  } else {
    ( $host, $portOrSocket ) = ( $value =~ /^([^:]+)(?::(.*))?$/ );
    $host = $value unless defined $host;
  }
  # An empty port is no port
  undef $portOrSocket if defined($portOrSocket) and $portOrSocket eq '';
  return ( $host, $portOrSocket );
}

# Build the DBI dsn for $driver from a hash of ZM_DB_* values. The two drivers
# differ by more than the scheme: DBD::MariaDB spells DBD::mysql's mysql_*
# parameters mariadb_*, and ignores parameters it does not recognise, so a dsn
# built with the wrong prefix does not fail. It quietly drops the socket path
# and the TLS settings and connects over plain TCP instead.
sub zmDbDsn {
  my ($driver, $config, $options) = @_;
  my $prefix = ($driver eq 'MariaDB') ? 'mariadb' : 'mysql';

  my $dsn = 'DBI:'.$driver.':database='.$$config{ZM_DB_NAME};

  my ( $host, $portOrSocket ) = zmDbHostAndPort($$config{ZM_DB_HOST});
  if ( defined($portOrSocket) ) {
    if ( $portOrSocket =~ /^\// ) {
      $dsn .= ';'.$prefix.'_socket='.$portOrSocket;
    } else {
      $dsn .= ';host='.$host.';port='.$portOrSocket;
    }
  } else {
    $dsn .= ';host='.$host;
  }

  if ( $$config{ZM_DB_SSL_CA_CERT} ) {
    $dsn .= join(';', '',
        $prefix.'_ssl=1',
        $prefix.'_ssl_ca_file='.$$config{ZM_DB_SSL_CA_CERT}
        );
    # Only for mutual TLS. The drivers try to load an empty path and then fail to
    # connect, so leave out what is not set.
    $dsn .= ';'.$prefix.'_ssl_client_key='.$$config{ZM_DB_SSL_CLIENT_KEY}
      if $$config{ZM_DB_SSL_CLIENT_KEY};
    $dsn .= ';'.$prefix.'_ssl_client_cert='.$$config{ZM_DB_SSL_CLIENT_CERT}
      if $$config{ZM_DB_SSL_CLIENT_CERT};
    # Identity-verify the server certificate when ZM_DB_SSL_VERIFY_SERVER_CERT
    # is set: truthy verifies, false-y (0/false/no/off) allows a self-signed or
    # non-matching cert. An empty/unset value leaves the driver default so
    # existing installs are unchanged on upgrade.
    my $verify = $$config{ZM_DB_SSL_VERIFY_SERVER_CERT};
    if ( defined($verify) and ($verify ne '') ) {
      if ( lc($verify) !~ /^(0|false|no|off)$/ ) {
        $dsn .= ';'.$prefix.'_ssl_verify_server_cert=1';
      } elsif ( $driver eq 'MariaDB' ) {
        # With MariaDB's client library, DBD::MariaDB can only insist on TLS by
        # verifying the certificate, and refuses verify_server_cert=0 outright.
        # Making TLS optional is how to skip the check. zmDbTlsAsConfigured then
        # makes sure that we did get TLS.
        $dsn .= ';mariadb_ssl_optional=1';
      } else {
        $dsn .= ';mysql_ssl_verify_server_cert=0';
      }
    }
  }

  # Callers name their driver parameters after DBD::mysql, which is all the code
  # has ever had to talk to. Rename them for DBD::MariaDB rather than let it
  # ignore them. Sorted so a given set of options always produces the same dsn.
  if ( $options ) {
    $dsn .= join(';', '', map {
        (my $key = $_) =~ s/^mysql_/${prefix}_/;
        $key.'='.$$options{$_};
      } sort keys %{$options});
  }

  return $dsn;
}

# DBD::MariaDB is always utf8mb4. DBD::mysql has to be told, or the utf8 alias
# gets us utf8mb3 and 4 byte characters are mangled.
sub zmDbConnectAttributes {
  my $driver = shift;
  return { ($driver eq 'MariaDB') ? () : (mysql_enable_utf8mb4 => 1) };
}

# With mariadb_ssl_optional=1 the client carries on unencrypted if the server
# does not offer TLS. TLS was asked for, so a connection without it is no good.
sub zmDbTlsAsConfigured {
  my ($dsn, $handle) = @_;
  return 1 if $dsn !~ /;mariadb_ssl_optional=1(;|$)/;
  return $$handle{mariadb_ssl_cipher} ? 1 : 0;
}

sub zmDbConnect {
  my $force = shift;
  if ( $force ) {
    zmDbDisconnect();
  }
  my $options = shift;

  if ( ( !defined($dbh) ) or ! $dbh->ping() ) {
    my $driver = zmDbDriver();
    my $dsn = zmDbDsn($driver, \%ZoneMinder::Config::Config, $options);

    eval {
      $dbh = DBI->connect(
        $dsn
        , $ZoneMinder::Config::Config{ZM_DB_USER}
        , $ZoneMinder::Config::Config{ZM_DB_PASS}
        , zmDbConnectAttributes($driver)
        );
    };
    if ( !$dbh or $@ ) {
      Error("Error reconnecting to db: errstr:$DBI::errstr error val:$@");
    } elsif ( !zmDbTlsAsConfigured($dsn, $dbh) ) {
      Error('Not using the database: ZM_DB_SSL_CA_CERT is set but the server did not offer an encrypted connection');
      zmDbDisconnect();
    } else {
      $dbh->{AutoCommit} = 1;
      Error('Can\'t set AutoCommit on in database connection')
        unless $dbh->{AutoCommit};
      $dbh->trace( 0 );
    } # end if success connecting
  } # end if ! connected
  return $dbh;
} # end sub zmDbConnect

sub zmDbDisconnect {
  if ( defined($dbh) ) {
    $dbh->disconnect() or Error('Error disconnecting db? ' . $dbh->errstr());
    $dbh = undef;
  }
}

use constant DB_MON_ALL => 0; # All monitors
use constant DB_MON_CAPT => 1; # All monitors that are capturing
use constant DB_MON_ACTIVE => 2; # All monitors that are active
use constant DB_MON_MOTION => 3; # All monitors that are doing motion detection
use constant DB_MON_RECORD => 4; # All monitors that are doing unconditional recording
use constant DB_MON_PASSIVE => 5; # All monitors that are in nodect state

sub zmDbGetMonitors {
  zmDbConnect();

  my $function = shift || DB_MON_ALL;
  my $sql = 'SELECT * FROM Monitors';

  if ( $function ) {
    if ( $function == DB_MON_CAPT ) {
      $sql .= " WHERE `Function` >= 'Monitor'";
    } elsif ( $function == DB_MON_ACTIVE ) {
      $sql .= " WHERE `Function` > 'Monitor'";
    } elsif ( $function == DB_MON_MOTION ) {
      $sql .= " WHERE `Function` = 'Modect' OR `Function` = 'Mocord'";
    } elsif ( $function == DB_MON_RECORD ) {
      $sql .= " WHERE `Function` = 'Record' OR `Function` = 'Mocord'";
    } elsif ( $function == DB_MON_PASSIVE ) {
      $sql .= " WHERE `Function` = 'Nodect'";
    }
  }
  my $sth = $dbh->prepare_cached( $sql );
  if ( ! $sth ) {
    Error("Can't prepare '$sql': ".$dbh->errstr());
    return undef;
  }
  my $res = $sth->execute();
  if ( ! $res ) {
    Error("Can't execute '$sql': ".$sth->errstr());
    return undef;
  }

  my @monitors;
  while( my $monitor = $sth->fetchrow_hashref() ) {
    push( @monitors, $monitor );
  }
  $sth->finish();
  return \@monitors;
}

sub zmSQLExecute {
  Warning("zmSQLExecute is deprecated. Please update to use zmDbExecute");
  return zmDbExecute(@_) ? 1 : undef;
}

sub zmDbExecute {
  my $sql = shift;

  my $sth = $dbh->prepare_cached($sql);
  if (!$sth) {
    Error("Can't prepare '$sql': ".$dbh->errstr());
    return undef;
  }
  my $res = $sth->execute(@_);
  if (!$res) {
    my ( $caller, undef, $line ) = caller;
    Error("Can't execute '$sql' from $caller:$line: ".$sth->errstr());
    return undef;
  }
  return ($sth, $res) if wantarray();
  return $res;
} 

sub zmDbGetMonitor {
  zmDbConnect();

  my $id = shift;

  if ( !defined($id) ) {
    Error('Undefined id in zmDbgetMonitor');
    return undef ;
  }

  return zmDbFetchOne('SELECT * FROM Monitors WHERE Id = ?', $id);
}

sub zmDbGetMonitorAndControl {
  zmDbConnect();

  my $id = shift;
  return undef if !defined($id);

  my $sql = 'SELECT C.*,M.*,C.Protocol
    FROM Monitors as M
    INNER JOIN Controls as C on (M.ControlId = C.Id)
    WHERE M.Id = ?'
    ;
  return zmDbFetchOne($sql, $id);
}

sub start_transaction {
	my $d = shift;
	$d = $dbh if ! $d;
	my $ac = $d->{AutoCommit};
	$d->{AutoCommit} = 0;
	return $ac;
} # end sub start_transaction

sub end_transaction {
  my ( $d, $ac ) = @_;
  if ( ! defined $ac ) {
    Error("Undefined ac");
  }
	$d = $dbh if ! $d;
	if ( $ac ) {
		$d->commit();
	} # end if
	$d->{AutoCommit} = $ac;
} # end sub end_transaction

# Substitute ? placeholders in $sql with the given bind values for logging.
# Does not rely on sprintf, so it is safe for SQL that contains literal %
# characters (e.g. dynamic filter SQL with disk percent substitution or
# LIKE '%foo%' patterns).
sub _sql_with_bind_values {
  my ($sql, @vals) = @_;
  $sql =~ s{\?}{
    my $v = shift @vals;
    defined $v ? "'$v'" : 'NULL';
  }ge;
  return $sql;
}

# Basic execution of $dbh->do but with some pretty logging of the sql on error.
# Auto-retries on deadlock (MariaDB ER_LOCK_DEADLOCK = 1213) only when
# AutoCommit is on, since inside a caller-managed transaction the caller has
# to rebuild the whole TX.
sub zmDbDo {
  my $sql = shift;
  my @params = @_;
  my $max_attempts = $dbh->{AutoCommit} ? 5 : 1;
  my $rows;
  for ( my $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
    $rows = $dbh->do($sql, undef, @params);
    last if defined $rows;

    # In a caller-managed transaction, never issue ANY logging here that can
    # write to the Logs table: ZoneMinder::Logger->logPrint INSERTs into
    # Logs using the same $dbh, which would clear $dbh->err / $dbh->errstr
    # before the caller reads them for rollback/retry. Bail silently — the
    # caller owns the retry loop and is responsible for logging.
    last if !$dbh->{AutoCommit};

    my $err_code = $dbh->err() // 0;
    if ( $err_code == 1213 and $attempt < $max_attempts ) { # 1213 = ER_LOCK_DEADLOCK
      Debug("Deadlock on '"._sql_with_bind_values($sql, @params)."' attempt $attempt/$max_attempts, retrying");
      select(undef, undef, undef, 0.05 * (1 << $attempt) + rand(0.05));
      next;
    }
    Error('Failed '._sql_with_bind_values($sql, @params).' : '.$dbh->errstr());
    last;
  }
  # Skip the success Debug when we're inside a caller-managed transaction:
  # ZoneMinder::Logger->logPrint INSERTs into Logs on this same $dbh, which
  # would add an extra write to a TX that's trying to be lock-minimal and
  # could change $dbh->err / $dbh->errstr the caller will later inspect.
  if ( defined $rows and $dbh->{AutoCommit} and ZoneMinder::Logger::logLevel() > INFO ) {
    ($rows) = $rows =~ /^(.*)$/; # de-taint
    Debug('Succeeded '._sql_with_bind_values($sql, @params)." : $rows rows affected");
  }
  return $rows;
}

sub zmDbFetchOne {
  my $sql = shift;

  Debug("$sql @_");
  my $sth = $dbh->prepare_cached($sql);
  if (!$sth) {
    Error("Can't prepare '$sql': ".$dbh->errstr());
    return undef;
  }
  my $res = $sth->execute(@_);
  if (!$res) {
    Error("Can't execute '$sql': ".$sth->errstr());
    return undef;
  }
  my $row = $sth->fetchrow_hashref();
  $sth->finish();
  return $row;
}

sub zmDbSupportsFeature {
  my $feature = shift;
  my $row = zmDbFetchOne('SELECT VERSION()');
  my ($version) = $$row{'VERSION()'} =~ /(^[0-9\.]+)/;
  # A bare "10.6" is a decimal version, 10.600, which is above 10.11 and 10.6.12.
  # The leading v makes it dotted.
  if ($feature eq 'skip_locked') {
    if ($$row{'VERSION()'} =~ /MariaDB/) {
      return version->parse('v'.$version) >= version->parse('v10.6');
    } else {
      return version->parse('v'.$version) >= version->parse('v8.0.1');
    }
  } else {
    Warning("Unknown feature requested $feature");
  }
}

1;
__END__

=head1 NAME

ZoneMinder::Database - Perl module containing database functions used in ZM

=head1 SYNOPSIS

use ZoneMinder::Database;

=head1 DESCRIPTION


=head2 EXPORT

zmDbConnect
zmDbDisconnect
zmDbGetMonitors
zmDbGetMonitor
zmDbGetMonitorAndControl
zmDbDo
zmSQLExecute
zmDbFetchOne

=head1 AUTHOR

Philip Coombes, E<lt>philip.coombes@zoneminder.comE<gt>

=cut
