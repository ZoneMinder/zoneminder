use strict;
use warnings;
use Test::More tests => 9;

# Load the umbrella first. ZoneMinder::Config connects on include, so requiring
# ZoneMinder::Database on its own re-enters it before its subs are defined.
use ZoneMinder;
require_ok('ZoneMinder::Database');

my $dsn = ZoneMinder::Database->can('zmDbDsn');

# The client key and certificate are only for mutual TLS. Both drivers try to
# load an empty path and then fail to connect, so what is not set is left out.
my %ca = (ZM_DB_NAME => 'zm', ZM_DB_HOST => 'localhost', ZM_DB_SSL_CA_CERT => '/ca.pem');

foreach my $driver ( 'mysql', 'MariaDB' ) {
  my $prefix = lc $driver;
  my $base = "DBI:$driver:database=zm;host=localhost;${prefix}_ssl=1;${prefix}_ssl_ca_file=/ca.pem";

  is($dsn->($driver, {%ca, ZM_DB_SSL_CLIENT_KEY => '', ZM_DB_SSL_CLIENT_CERT => ''}),
    $base, "$driver: empty client settings are left out");
  is($dsn->($driver, \%ca), $base, "$driver: so are missing ones");
  is($dsn->($driver, {%ca, ZM_DB_SSL_CLIENT_KEY => '/key.pem', ZM_DB_SSL_CLIENT_CERT => '/cert.pem'}),
    "$base;${prefix}_ssl_client_key=/key.pem;${prefix}_ssl_client_cert=/cert.pem",
    "$driver: both are passed on when set");
  is($dsn->($driver, {%ca, ZM_DB_SSL_CLIENT_KEY => '', ZM_DB_SSL_CLIENT_CERT => '/both.pem'}),
    "$base;${prefix}_ssl_client_cert=/both.pem",
    "$driver: a file holding both can be given as the certificate alone");
}
