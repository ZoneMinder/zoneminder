Ubuntu
======

.. contents::

Ubuntu 22.04, 24.04 and 26.04
-----------------------------
These instructions are for a brand new Ubuntu 22.04, 24.04 or 26.04 LTS system which does not have ZM installed.

**Step 1:** Update system

::

    sudo apt-get update && sudo apt upgrade -y

**Step 2:** Update repositories (Optional)

ZoneMinder is part of the current standard Ubuntu repository, but sometimes the official repository can lag behind.
To find out check our `releases page <https://github.com/ZoneMinder/zoneminder/releases>`_ for the latest release.
    
Alternatively, the ZoneMinder project team maintains a `PPA <https://askubuntu.com/questions/4983/what-are-ppas-and-how-do-i-use-them>`_, which is updated immediately following a new release of ZoneMinder.
To use this repository instead of the official Ubuntu repository, enter the following commands:

::

        sudo apt install -y software-properties-common
        sudo add-apt-repository ppa:iconnor/zoneminder-1.38
        sudo apt update

**Step 3:** Install MySQL or MariaDB

::

        sudo apt install mysql-server

Alternatively

::

        sudo apt install mariadb-server

**Step 4:** Install Zoneminder

::

        sudo apt install -y zoneminder

**Step 5:** Configure the ZoneMinder Database

Skip this step if you use our PPA packages, which create the database and its user for you.

::

        sudo mysql --defaults-file=/etc/mysql/debian.cnf < /usr/share/zoneminder/db/zm_create.sql
        sudo mysql --defaults-file=/etc/mysql/debian.cnf -e "CREATE USER 'zmuser'@localhost IDENTIFIED BY 'zmpass';"
        sudo mysql --defaults-file=/etc/mysql/debian.cnf -e "GRANT LOCK TABLES,ALTER,DROP,SELECT,INSERT,UPDATE,DELETE,CREATE,INDEX,ALTER ROUTINE,CREATE ROUTINE,TRIGGER,EXECUTE,REFERENCES ON zm.* TO 'zmuser'@localhost;"


**Step 6:** Set permissions

If you plan to use local USB or V4L2 cameras (``/dev/video*``), the web server
user must be in the ``video`` group. The package postinst script does this
automatically, but if you installed from source or the group was not added, run:

::

        sudo adduser www-data video

If you plan to use hardware accelerated decoding (``DecoderHWAccelName`` set to
``vaapi`` or ``qsv``), the web server user also needs the ``render`` group. The
render node ``/dev/dri/renderD*`` belongs to ``render`` rather than ``video``,
and without it ZoneMinder logs ``Failed to create hwaccel device``:

::

        sudo adduser www-data render

You will need to restart ZoneMinder (or reboot) for the group change to take effect.

**Step 7:** Configure Apache correctly:

::

        sudo a2enmod rewrite headers cgi
        sudo a2enconf zoneminder
        sudo systemctl restart apache2


**Step 8:** Enable and start zoneminder

::

        sudo systemctl enable zoneminder
        sudo systemctl start zoneminder

**Step 9:** Open Zoneminder

Open up a browser and go to ``http://hostname_or_ip/zm`` to open the ZoneMinder Console.

**Step 10:** Finish the setup

Open the web interface yourself straight away. With ZoneMinder 1.40 or a current master build, the first page asks
you to set the ``admin`` password or to turn logins off (see :ref:`first_run`). With an older
package logins start off, so turn them on under Options. Set your timezone under
Options > System > ``TIMEZONE``.


Harder Way: Build Package From Source (Discouraged)
---------------------------------------------------
Historically, installing ZoneMinder onto your system required building from source code by issuing the traditional configure, make, make install commands. To get ZoneMinder to build, all of its dependencies had to be determined and installed beforehand. Init and logrotate scripts had to be manually copied into place following the build. Optional packages such as jscalendar and Cambozola had to be manually installed. Uninstalls could leave stale files around, which could cause problems during an upgrade. Speaking of upgrades, when it comes time to upgrade all these manual steps must be repeated again.

Better methods exist today that do much of this for you. The current development team, along with other volunteers, have taken great strides in providing the resources necessary to avoid building from source.

(These instructions build ``.deb`` packages on a supported Ubuntu or Debian release.)

**Step 1:** Grab the package installer script

::

	wget https://raw.githubusercontent.com/ZoneMinder/ZoneMinder/master/utils/do_debian_package.sh
	chmod a+x do_debian_package.sh


**Step 2:** Update the system and install the build tools

::

	sudo apt-get update
	sudo apt-get install git devscripts lsb-release


**Step 3** Create the package

To build the latest master snapshot:

::

	./do_debian_package.sh --snapshot=NOW --branch=master --type=local


To build the latest stable release:

::

	./do_debian_package.sh --snapshot=stable --type=local


The script guesses your distribution codename with ``lsb_release``, for example "noble" or
"bookworm". You can set it with ``--distro=<codename>``.

(At the end the script will ask if you want to retain the checked out version of
ZoneMinder. If you are a developer and are making local changes, make sure you
select "y" so that the next time you do the build process mentioned here, it
keeps your changes. Selecting any other value than "y" or "Y" will delete the
checked out code and only retain the package)

This should now create a bunch of .deb files

**Step 4:** Install the package

::

	sudo apt install ./zoneminder_<version>_<arch>.deb


With MySQL or MariaDB already running on the same machine, the package creates the database.

If your system has no ZoneMinder apt source, the package also adds zmrepo's ``master`` repository
in ``/etc/apt/sources.list.d/zoneminder.list``, so a later ``apt upgrade`` installs master
snapshots. Delete that file if you do not want this.

**Step 5:** Post install configuration

Now that you have installed from your own package you can resume following the
standard install guide for your version. On Ubuntu, continue at step 6, because the package has
already created the database.

Hints
-----
Make sure ZoneMinder and APIs work with security
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

1. Enable ``OPT_USE_AUTH`` under Options > Authentication
2. Log out of ZoneMinder in browser
3. Open a new tab in the *same browser* (important) and go to
   ``http://localhost/zm/api/host/getVersion.json`` - should give you "Unauthorized"
   along with a lot more of text
4. Go to another tab in the SAME BROWSER (important) and log into ZM
5. Repeat step 3 and it should give you the ZM and API version

Socket_sendto or no live streaming
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

After you have setup your camera make sure you can view Monitor streams, if not
check some of the common causes:

* Check Apache cgi module is enabled.
* Check Apache /etc/apache2/conf-enabled/zoneminder.conf ScriptAlias matches PATH_ZMS.

        ScriptAlias **/zm/cgi-bin** /usr/lib/zoneminder/cgi-bin

        From console go to ``Options->Path`` and make sure PATH_ZMS is set to **/zm/cgi-bin/**\ nph-zms.


Changed Default DB User
^^^^^^^^^^^^^^^^^^^^^^^

If you have changed your DB login/password from zmuser/zmpass, you need to
update these values in zm.conf.

1. Edit zm.conf to change ZM_DB_USER and ZM_DB_PASS to the values you used.
