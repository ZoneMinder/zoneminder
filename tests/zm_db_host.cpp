/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE.  See the GNU General Public License for
 * more details.
 */

#include "zm_catch2.h"

#include "zm_db.h"

TEST_CASE("ZM_DB_HOST keeps host and port forms", "[DbHost]") {
  std::string host;
  std::string port_or_socket;

  REQUIRE_FALSE(zmDbHostAndPort("localhost", host, port_or_socket));
  REQUIRE(host == "localhost");
  REQUIRE(port_or_socket.empty());

  REQUIRE(zmDbHostAndPort("db.example:3307", host, port_or_socket));
  REQUIRE(host == "db.example");
  REQUIRE(port_or_socket == "3307");
}

TEST_CASE("ZM_DB_HOST keeps a socket path in one piece", "[DbHost]") {
  std::string host;
  std::string port_or_socket;

  REQUIRE(zmDbHostAndPort(
        "localhost:/run/mysqld/mysqld.sock", host, port_or_socket));
  REQUIRE(host == "localhost");
  REQUIRE(port_or_socket == "/run/mysqld/mysqld.sock");
}

TEST_CASE("ZM_DB_HOST socket paths with colons and empty ports", "[DbHost]") {
  std::string host;
  std::string port_or_socket;

  REQUIRE(zmDbHostAndPort("localhost:/run/my:sock", host, port_or_socket));
  REQUIRE(host == "localhost");
  REQUIRE(port_or_socket == "/run/my:sock");

  REQUIRE_FALSE(zmDbHostAndPort("[::1]:", host, port_or_socket));
  REQUIRE(host == "::1");
  REQUIRE_FALSE(zmDbHostAndPort("db.example:", host, port_or_socket));
  REQUIRE(host == "db.example");
}

TEST_CASE("ZM_DB_HOST keeps IPv6 literals in one piece", "[DbHost]") {
  std::string host;
  std::string port_or_socket;

  // A bare IPv6 literal has no port; splitting at the first colon gave
  // host "2001" and port "db8::5", which atoi() turned into port 0.
  REQUIRE_FALSE(zmDbHostAndPort("2001:db8::5", host, port_or_socket));
  REQUIRE(host == "2001:db8::5");
  REQUIRE(port_or_socket.empty());

  // The brackets are only delimiters and must not reach the client library.
  REQUIRE_FALSE(zmDbHostAndPort("[2001:db8::5]", host, port_or_socket));
  REQUIRE(host == "2001:db8::5");
  REQUIRE(port_or_socket.empty());

  REQUIRE(zmDbHostAndPort("[2001:db8::5]:3306", host, port_or_socket));
  REQUIRE(host == "2001:db8::5");
  REQUIRE(port_or_socket == "3306");

  REQUIRE(zmDbHostAndPort("[::1]:/run/mysqld/mysqld.sock", host, port_or_socket));
  REQUIRE(host == "::1");
  REQUIRE(port_or_socket == "/run/mysqld/mysqld.sock");
}
