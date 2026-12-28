Debian
======

.. contents::

Debian 12 and 13
----------------

This procedure installs ZoneMinder on Debian 12 (Bookworm) or Debian 13 (Trixie).

**Step 1:** Setup Sudo (optional but recommended)

By default Debian does not come with sudo, so you have to install it and configure it manually.
This step is optional but recommended and the following instructions assume that you have setup sudo.
If you prefer to setup ZoneMinder as root, do it at your own risk and adapt the following instructions accordingly.

::

    apt install sudo
    usermod -a -G sudo <username>
    exit

Now your terminal session is back under your normal user. You can check that 
you are now part of the sudo group with the command ``groups``, "sudo" should
appear in the list. If not, run ``newgrp sudo`` and check again with ``groups``.

**Step 2:** Update system

Run the following commands.

::

    sudo apt update
    sudo apt upgrade

**Step 3:** Install Apache and MariaDB

::

    sudo apt install apache2 mariadb-server

By default MariaDB uses `unix socket authentication`_, so no root user password is required (root MariaDB user access only available to local root Linux user). If you wish, you can set a root MariaDB password (and apply other security tweaks) by running `mariadb-secure-installation`_.

**Step 4:** Install ZoneMinder

There are two sources of packages. Debian's own archive holds an older release (1.36.33 in
Bookworm, 1.36.35 in Trixie). The ZoneMinder project's repository, zmrepo, holds the 1.38
release. Pick one.

*Option A: ZoneMinder's repository (1.38)*

Add the repository and its signing key, then install. On Debian 13 write ``trixie`` instead of
``bookworm``.

::

    sudo apt install wget
    sudo wget -O /etc/apt/trusted.gpg.d/zmrepo.asc https://zmrepo.zoneminder.com/debian/archive-keyring.gpg
    echo "deb https://zmrepo.zoneminder.com/debian/release-1.38 bookworm/" | sudo tee /etc/apt/sources.list.d/zoneminder.list
    sudo apt update
    sudo apt install zoneminder

With MariaDB on the same machine, the package creates the ``zm`` database and its user for you
and sets the file permissions. Go to step 6.

*Option B: Debian's archive*

Create the database and the database user first.

::

    sudo su
    mariadb
    CREATE DATABASE zm;
    CREATE USER zmuser@localhost IDENTIFIED BY 'zmpass';
    GRANT ALL ON zm.* TO zmuser@localhost;
    FLUSH PRIVILEGES;
    exit;
    exit

To install the version in Debian's archive, run:

::

    sudo apt install zoneminder

**Step 5:** Configure database (Option B only)

:: 

    mariadb -u zmuser -p zm < /usr/share/zoneminder/db/zm_create.sql

Then make sure ZoneMinder can read its configuration file:

::

    sudo chgrp -c www-data /etc/zm/zm.conf

**Step 6:** Setup permissions for local cameras and hardware decoding

If you plan to use local USB or V4L2 cameras (``/dev/video*``), add the web server
user to the ``video`` group. The package postinst script does this automatically,
but if you installed from source or the group was not added, run:

::

    sudo adduser www-data video

If you plan to use hardware accelerated decoding (``DecoderHWAccelName`` set to
``vaapi`` or ``qsv``), the web server user also needs the ``render`` group. The
render node ``/dev/dri/renderD*`` belongs to ``render`` rather than ``video``,
and without it ZoneMinder logs ``Failed to create hwaccel device``:

::

    sudo adduser www-data render

**Step 7:** Tweak Apache configuration

::

    sudo a2enconf zoneminder
    sudo a2enmod rewrite headers cgi
    sudo systemctl reload apache2.service
    sudo systemctl restart zoneminder.service
    sudo systemctl status zoneminder.service
    sudo systemctl enable zoneminder.service    # start zoneminder automatically at boot

If the zoneminder.service show to be active and without any errors, you should be able to access zoneminder at ``http://yourhostname/zm``

**Step 8:** Finish the setup in the browser

Open the web interface yourself straight away. With ZoneMinder 1.40 or a current master build, the first page asks
you to set the ``admin`` password or to turn logins off (see :ref:`first_run`). With an older
package logins start off, so turn them on under Options. Set your timezone under
Options > System > ``TIMEZONE``.

.. _unix socket authentication: https://mariadb.com/kb/en/authentication-plugin-unix-socket/
.. _mariadb-secure-installation: https://mariadb.com/kb/en/mysql_secure_installation/
