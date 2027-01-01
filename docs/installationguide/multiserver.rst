Multi-Server Install
====================

It is possible to run multiple ZoneMinder servers and manage them from a single interface. To achieve this each zoneminder server is connected to a single shared database server and shares file storage for event data.

.. image:: images/zm-multiserver.png

Topology Design Notes
---------------------

1. Device symbols represent separate logical functions, not necessarily separate hardware. For example, the Database Server and a ZoneMinder Server, can reside on the same physical hardware.

2. Configure each ZoneMinder Server to use the same, remote Database Server (Green).

3. The Storage Server (Red) represents shared storage, accessible by all ZoneMinder Servers, mounted under each server’s events folder.

4. Create at least two networks for best performance. Dedicate a Storage LAN for communication with the Storage and Database Servers. Make use of multipath and jumbo frames if possible. Keep all other traffic off the Storage LAN! Dedicate the second LAN, called the Video LAN in the diagram, for all other traffic.

New installs
------------

1. Follow the normal instructions for your distro for installing ZoneMinder onto all the ZoneMinder servers in the normal fashion. Only a single database will be needed either as standalone, or on one of the ZoneMinder Servers.

.. sidebar :: Note

    For systemd based linux distros, inspect the zoneminder service file, typically found under /lib/systemd/system. Changes may be required for multiserver to function correctly. For example, the service file in the RPM packages requires a local MariaDB server (``Requires=`` and ``BindsTo=mariadb.service``). These lines need to be removed. Rather than edit the service file directly, copy the service file to /etc/systemd/system and edit the file in that location.

2. On each ZoneMinder server, do not edit zm.conf. Set your values in a file ending in ``.conf`` under ``/etc/zm/conf.d``, for example ``/etc/zm/conf.d/02-multiserver.conf``. Set ``ZM_DB_HOST`` to the name or IP address of your Database Server. Set ``ZM_SERVER_HOST`` to a name for this ZoneMinder server. Use a name you will recognise. This name is not used by ZoneMinder for DNS or any other form of network connectivity, but it must match the server's name under Options > Servers (step 10).

3. Install MySQL/MariaDB server onto the Database Server, and configure it to accept connections from your ZoneMinder servers. On MySQL 8, also add ``log_bin_trust_function_creators = 1`` to the ``[mysqld]`` section of its configuration and restart it. MySQL 8 has binary logging on by default, and without this setting step 6 fails with ``ERROR 1419`` when it creates the triggers.

4. It is advised to run "mysql_secure_installation" to help secure the server.

5. On the Database Server, create a database account for ZoneMinder to use. Replace ``192.168.1.%`` with a pattern that matches your ZoneMinder servers:

::

  mysql -u root -p -e "CREATE USER 'zmuser'@'192.168.1.%' IDENTIFIED BY 'zmpass';"
  mysql -u root -p -e "GRANT ALL ON zm.* TO 'zmuser'@'192.168.1.%';"

The database account credentials, zmuser/zmpass, are arbitrary. Set them to anything that suits your environment.
Note that these commands are just an example and might not be secure enough for your environment.

6. From one of the ZoneMinder Servers, create the ZoneMinder database on the Database Server. Run it there rather than copying ``zm_create.sql`` across, because that file loads other files from the same directory.

::

  mysql -h <database server> -u zmuser -p < /usr/share/zoneminder/db/zm_create.sql

7. If you have chosen to change the ZoneMinder database account credentials to something other than zmuser/zmpass, set ``ZM_DB_USER`` and ``ZM_DB_PASS`` in your conf.d file on each ZoneMinder Server to the values you created.

8. All ZoneMinders Servers must share a common events folder. This can be done in any manner supported by the underlying operating system. From the Storage Server, share/export a folder to be used for ZoneMinder events.

9. From each ZoneMinder Server, mount the shared events folder on the Storage Server to the events folder on the local ZoneMinder Server.

.. sidebar :: Note

    The location of the ZoneMinder events folder varies by distro. This folder is often found under "/var/lib/zoneminder/events" for RedHat based distros and "/var/cache/zoneminder/events" for Debian based distros. This folder is NOT a Symbolic Link!

10. Open your browser and point it to the web console on any of the ZoneMinder Servers (they will all be the same). Open Options, click the Servers tab,and populate this screen with all of your ZoneMinder Servers. Each server has a field for its name and its hostname. The name is what you used for ``ZM_SERVER_HOST`` in step 2. The hostname is the network name or IP address ZoneMinder should use. If a server is reached on another protocol, port or path, set those fields too.

11. When creating a new Monitor, remember to select the server the camera will be assigned to from the Server drop down box.
