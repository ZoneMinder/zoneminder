/*
 * ZoneMinder User Class Interface, $Date$, $Revision$
 * Copyright (C) 2001-2008 Philip Coombes
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
*/



#ifndef ZM_USER_H
#define ZM_USER_H

#include "zm_db.h"
#include "zm_group_permission.h"
#include "zm_monitor_permission.h"

#include <map>
#include <string>
#include <vector>

class User {
 public:
  typedef enum { PERM_NONE = 1, PERM_VIEW, PERM_EDIT } Permission;

 protected:
  int id;
  char username[192+1] = {};
  char password[64+1] = {};
  bool enabled;
  Permission stream;
  Permission events;
  Permission control;
  Permission monitors;
  Permission system;
  int role_id;

  bool group_permissions_loaded;
  std::vector<Group_Permission> group_permissions;

  bool monitor_permissions_loaded;
  std::map<int, Monitor_Permission> monitor_permissions;

  bool role_group_permissions_loaded;
  std::vector<Group_Permission> role_group_permissions;

  bool role_monitor_permissions_loaded;
  std::map<int, Monitor_Permission> role_monitor_permissions;

 public:
  User();
  explicit User(const MYSQL_ROW &dbrow);
  ~User();
  User(const User &u) { Copy(u); }
  static User *find(const std::string &username);
  static User *find(int id);
  void Copy(const User &u);
  User& operator=(const User &u) {
    Copy(u);
    return *this;
  }

  int  Id() const { return id; }
  const char *getUsername() const { return username; }
  const char *getPassword() const { return password; }
  bool isEnabled() const { return enabled; }
  Permission getStream() const { return stream; }
  Permission getEvents() const { return events; }
  Permission getControl() const { return control; }
  Permission getMonitors() const { return monitors; }
  Permission getSystem() const { return system; }
  bool canAccess(int monitor_id);
  std::string getAuthHash();

  void loadMonitorPermissions();
  void loadGroupPermissions();
  void loadRoleBasePermissions();
  void loadRoleMonitorPermissions();
  void loadRoleGroupPermissions();
};

// client_addr is the address the login came from, for the login throttle
// (zm_login_throttle.h); leave it empty for a local caller such as zmu.
User *zmLoadUser(const std::string&username, const std::string &password="", const std::string &client_addr="");
// The client address of a CGI request: REMOTE_ADDR, or the X-Forwarded-For
// address when a trusted proxy sent it; empty when the server gave none.
std::string zmCgiClientAddress();
User *zmLoadAuthUser(const std::string &auth, const std::string &user, bool use_remote_addr);
User *zmLoadTokenUser(const std::string &jwt, bool use_remote_addr);
bool checkUser(const std::string &username);
bool checkPass(const std::string &password);
// True for the password db/zm_create.sql gives the admin account ("admin").
// zmLoadUser() refuses it: the web login asks for a new one first.
bool isDefaultPassword(const std::string &password);

// False for an empty ZM_AUTH_HASH_SECRET or the public shipped default, which prove nothing.
bool isUsableAuthHashSecret(const char *secret);

#endif // ZM_USER_H
