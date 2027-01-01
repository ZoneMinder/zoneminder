Options - Users
---------------

.. image:: images/Options_Users.png

This tab lists the users of the system with their role and permissions. Press Add New User to add one, click a user to edit it, or mark users and press Delete. Your own account is marked with ``*``. Do not delete the admin user unless another user has full permissions.

The user page has these settings:

Username - Letters, digits, ``_``, space, ``.`` and ``@``.

New Password, Confirm Password - Fill in to set the password. It must meet PASSWORD_MIN_LENGTH and must not be ``admin``.

Full Name, Email Address, Phone - Contact details.

Language - The language of the web interface for this user.

Home View - The page this user sees after login.

Enabled - Turn this off to block the account, for example a guest account between visits.

Role - A :doc:`role <options_roles>` that grants the user permissions.

Max Bandwidth - The highest :doc:`bandwidth profile <options_bw>` the user can choose.

With OPT_USE_API on, the page of an existing user also shows a zmNg Mobile App QR Code that adds this profile to the zmNg app.

With USER_SELF_EDIT on (:doc:`options_auth`), users without System Edit permission can change their own password, language and home view. They click their user name in the navigation bar, then Config.

Permissions
~~~~~~~~~~~

Global Permissions set a level for each area. None gives no access and View gives read access. Edit allows changes. Monitors also has Create, which allows adding monitors.

- Stream: watch live streams (None or View).
- Events: view and manage recorded events.
- Snapshots: view and manage snapshots. Shown only when FEATURES_SNAPSHOTS is on.
- Control: control pan, tilt and zoom.
- Monitors: see and change monitor settings.
- Groups: see and change monitor groups.
- System: see and change options, users and the running state of ZoneMinder.

  .. note:: zmNinja users need View on System, because multi-server information is only available with it.

- Devices: see and change X10 devices, used when OPT_X10 is on.

Groups Permissions give None, View or Edit for the monitors of each group, or Inherit. Monitor Permissions do the same for single monitors. The page shows the Effective Permission for each monitor.

For a monitor, ZoneMinder uses the first of these that is set:

#. the user's monitor permission,
#. the user's group permissions (None wins if the groups disagree),
#. the role's monitor permission,
#. the role's group permissions,
#. the higher of the user's and the role's Monitors permission.

For the other areas, the higher of the user's and the role's permission applies.

Here is an example of a restricted user:

.. image:: images/Options_Users_Example.png
