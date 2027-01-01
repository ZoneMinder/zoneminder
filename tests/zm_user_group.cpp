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
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program. If not, see <http://www.gnu.org/licenses/>.
 */

#include "zm_catch2.h"

#include "zm_group_permission.h"
#include "zm_user.h"

namespace {

class TestUser : public User {
 public:
  using User::monitor_permissions_loaded;
  using User::group_permissions_loaded;
  using User::role_monitor_permissions_loaded;
  using User::role_group_permissions_loaded;
  using User::group_permissions;
  using User::monitor_permissions;
  using User::role_id;
  using User::role_group_permissions;
};

class TestGroupPermission : public Group_Permission {
 public:
  TestGroupPermission(Group_Permission::Permission p, int monitor_id) {
    id = 0;
    group_id = 1;
    user_id = 1;
    permission = p;
    monitor_ids = {monitor_id};
    monitor_ids_loaded = true;
  }
};

}  // namespace

TEST_CASE("User canAccess denies when any group says None, whatever the order") {
  {
    TestUser user;
    user.monitor_permissions_loaded = true;
    user.group_permissions_loaded = true;
    user.role_id = 0;
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_VIEW, 5));
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_NONE, 5));

    REQUIRE_FALSE(user.canAccess(5));
  }

  {
    TestUser user;
    user.monitor_permissions_loaded = true;
    user.group_permissions_loaded = true;
    user.role_id = 0;
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_NONE, 5));
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_VIEW, 5));

    REQUIRE_FALSE(user.canAccess(5));
  }

  {
    TestUser user;
    user.monitor_permissions_loaded = true;
    user.group_permissions_loaded = true;
    user.role_id = 0;
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_VIEW, 5));

    REQUIRE(user.canAccess(5));
  }

  {
    TestUser user;
    user.monitor_permissions_loaded = true;
    user.group_permissions_loaded = true;
    user.role_id = 0;
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_NONE, 6));
    user.group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_VIEW, 5));

    REQUIRE(user.canAccess(5));
  }

  {
    TestUser user;
    user.monitor_permissions_loaded = true;
    user.group_permissions_loaded = true;
    user.role_id = 1;
    user.role_monitor_permissions_loaded = true;
    user.role_group_permissions_loaded = true;
    user.group_permissions.clear();
    user.role_group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_VIEW, 5));
    user.role_group_permissions.push_back(TestGroupPermission(Group_Permission::PERM_NONE, 5));

    REQUIRE_FALSE(user.canAccess(5));
  }
}
