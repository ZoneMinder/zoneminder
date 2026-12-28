Getting Started
===============

The intent of this section is to provide a simplified introduction to some of the basic configuration tasks that most ZoneMinder servers will require. This will include setting your Timezone, enabling Authentication, adding a Monitor (camera), adding a Zone and changing the web display Theme. Detailed explanations about each particular item can be found in their respective sections of the ZoneMinder documentation.

Having followed the :doc:`/installationguide/index` for your distribution you should now be able to load the ZoneMinder web interface which can be found at ``http://hostname-or-ip/zm``. On a new install the first page asks whether to require a login (see `First Run`_). The image below shows an example of the ZoneMinder Console, which is displayed after that. The ZoneMinder Console is the central location from which all ZoneMinder configuration and functionality can be accessed.

.. figure::  images/getting-started-first-screen.png

    ZoneMinder Console

.. note::

    Please note that in this guide the notation of :guilabel:`Link` means that you click on the specified link on the web interface to perform the specified action.

.. _first_run:

First Run
---------

On a new install the first page ZoneMinder shows is :guilabel:`Set up ZoneMinder`, which asks whether ZoneMinder should require a login:

* **Require a login (recommended):** choose a password for the **admin** account (at least 8 characters unless **PASSWORD_MIN_LENGTH** says otherwise) and click :guilabel:`Set password and continue`. ZoneMinder logs you in as admin. You can add users with their own permissions later, see :doc:`/userguide/options/options_users`.
* **Don't require a login:** click :guilabel:`Continue without a login`. Anyone who can reach the server, including any web page opened in a browser on the same network, can then view and control every camera and change every setting. Choose this only where access to the server is limited in other ways. You can turn logins on later, see `Enabling Authentication`_.

Until one of them is chosen, the web interface, the API and camera streams can't be used, and whoever opens the page first makes the choice, so open it yourself right after installing. When ``ZM_OPT_USE_AUTH`` is set in ``zm.conf`` or ``conf.d`` (see :doc:`/userguide/configfiles`), the system owner has already decided: with it on the page only asks for the admin password, with it off the page doesn't appear. The privacy and telemetry page follows.

.. _timezone_config:

Setting Timezone
----------------

ZoneMinder allows you to specify the Timezone in the web interface. Please set up before moving forward so that your saved events, logfiles and timestamp overlays contain correct time information. The Timezone can be changed using the following steps.

* At the top of Console display click on the :guilabel:`Options` menu link.
* The Options window opens. Locate and click the :guilabel:`System` tab link.
* Locate the **TIMEZONE** parameter and use the pulldown menu to locate your Timezone.  

.. image:: images/getting-started-timezone.png

Enabling Authentication
-----------------------

Authentication (**OPT_USE_AUTH**) is set on the first-run page of a new install (see `First Run`_). An install upgraded from an older version keeps the setting it had, and one set up without a login has it off. If yours has authentication off, we strongly recommend turning it on: with it off, anyone who can reach ZoneMinder can do everything, and so can any web page opened in a browser on the same network. To turn it on:

* Click on the :guilabel:`Options` link in the top bar of the web interface.
* You will now be presented with a sidebar full of Option tabs. Click on the :guilabel:`Authentication` tab.

.. figure:: images/getting-started-enable-auth-1.png

    Authentication Parameters in Authentication Tab

* **OPT_USE_AUTH:** Enable by checking the box. This enables user authentication.
* **AUTH_HASH_SECRET:** Installing or upgrading with ``zmupdate.pl -f`` (the packages do this) sets a random secret. If it still reads ``...Change me to something unique...``, enter a random string.
* Remaining items should be left as default.
* Click on :guilabel:`Save` at the top of list and that's it! The next time you refresh that page, you will now be presented with a login screen as shown below.

.. image:: images/getting-started-login.png
    :width: 350px
    :class: no-scaled-link

.. sidebar:: Note

    If the **admin** account still has the password **admin** (installs set up before the first-run page, or set up without a login), log in with it once: ZoneMinder then asks you to choose a new password before it logs you in.

Establish Login Password
------------------------

ZoneMinder creates a user with username **admin** and password **admin**. On a new install the first-run page replaces that password. Where it is still **admin**, ZoneMinder accepts it only to replace it, because everyone knows it: the login page asks you to enter it again and choose a new one, and logs you in with the new one. Until then the API, stream URLs and ``zmu`` refuse it, for every account. The password for the admin user, and any other user, can be changed later by following the steps below.

* Click on the :guilabel:`Options` link in the top bar of the web interface.
* Locate and click on the :guilabel:`Users` tab link.
* Select and click on user :guilabel:`admin` to open the edit window.

.. figure:: images/getting-started-change-password.png

    Changing Password in Users Tab

* Enter new password in :guilabel:`New Password` and :guilabel:`Confirm Password` boxes.
* Click :guilabel:`Save` to update password. 
* Additional users can be created with flexible levels of access. Refer to :doc:`/userguide/options/options_users`.

Understanding the Web Console
-----------------------------

Before we proceed, let's spend a few minutes understanding the key functions of the web Console. At any time you can return to the Console by clicking the :guilabel:`Console` link. For the sake of illustration, we are going to use an existing ZoneMinder server already configured with several Monitors and showing recorded events.

.. figure:: images/getting-started-understand-console.png

    ZoneMinder Console for Existing Configured Server

This is the Console window in ZoneMinder and shows a summary of your Monitors, associated events, Zones, server status and links to other available functionality. A brief description of many of these items is given below. Each section has a much more detailed description contained in the ZoneMinder documentation.

[A] Options
    The Options menu lets you configure many aspects of ZoneMinder. Refer to :doc:`options`.
[B] Log
    This brings up a color coded log window that shows various system and component level logs. This window is useful if you are trying to diagnose issues. Refer to :doc:`logging`.
[C] Groups
    ZoneMinder allows you to group Monitors for logical separation. This option lets you create new groups, associate Monitors to them and edit/delete existing groups.
[D] Filters
    Filters are a powerful mechanism to perform actions when certain conditions are met. ZoneMinder comes with some preset filters that keep a tab of disk space and others. Many users create their own filters for more advanced actions like sending emails when certain events occur and more. Refer to :doc:`filterevents`.
[E] Cycle
    Opens the live view of one Monitor and rotates through your Monitors. See :doc:`viewmonitors`.
[F] Montage
    The Montage option shows a collage of your Monitors. You can customize the placement size and location on the web interface.
[G] Montage Review
    Allows you to simultaneously view past events for different Monitors. Note that this is a very resource intensive page and its performance will vary based on your system capabilities.
[H] Audit Events Report
    This is more of a power user feature. This option looks for recording gaps in events and recording issues in mp4 files.
[I] Current User
    This shows the currently logged in user.
[J] Run State
    ZoneMinder allows you to maintain 'Run States'. A Run State saves the Capturing, Analysing and Recording settings of each Monitor, so you can switch between setups in one step. For example, you might have one Run State where every monitor has Recording set to :guilabel:`None`, and another where some monitors record on motion. You could use the first when you are at home and the second when you are away. You can switch states by hand, or on a schedule with :doc:`scheduledtasks`. An example of a cron job that switches states is in the :ref:`FAQ <runstate_cron_example>`. Click the button that reads :guilabel:`Running` (or :guilabel:`Stopped`, or the name of the current state) to open the :guilabel:`Run State` window. There you can stop, restart or start ZoneMinder, apply a saved state, or save the current settings as a new state. The window also lists any monitors that are down. You need permission to edit System to use it.

.. image:: images/getting-started-runstates.png
    :width: 350px
    :align: left
    :class: no-scaled-link

.. sidebar:: Run States

    The :guilabel:`Change State` list holds :guilabel:`Restart`, :guilabel:`Stop` or :guilabel:`Start`, and your saved states. A new install has one saved state, ``default``. To add one, type a name in :guilabel:`New State` and click :guilabel:`Save`.

[K] System statistics
    The line under the menu shows bandwidth, system load, CPU use, database connections, how full each storage area is and how much space it has free, and memory use. Everything except the bandwidth is shown only to users who may view System.
[L] Function
    This shows what each Monitor is doing: its analysis and recording settings, frame rate and bandwidth. A Monitor that has stopped reporting shows :guilabel:`Offline` and how long ago it last reported.
[M] Source
    The camera's address or device. It and the dot beside the Monitor name are green when the Monitor is running, amber when analysis is on but no frames are being analysed, and red when it is not running or not capturing. Click it to edit the Monitor.
[N] Events
    This is the core of ZoneMinder - recording events. It gives you a count of how many events there are in total, over the last hour, day, week and month, and how many are archived.
[O] Zones
    This indicates number of Zones defined. Click in this link to define Zones for your monitor. Zones are areas within the camera that you mark as 'hotspots' for motion detection. Simply put, when you first configure your Monitors (cameras), by default ZoneMinder uses the entire field of view of the camera to detect motion. You may not want this. You may want to create Zones specifically for detecting motion and ignore others. For example, lets consider a room with a fan that spins. You surely don't want to consider the fan moving continuously a reason for triggering a record? Probably not - in that case, you'd leave the fan out while making your zones. Refer to :doc:`definezone`.
[P] Console Filter
    These fields limit which Monitors the console shows, for example by Group, Name, Capturing, Analysing, Recording, Status or Source. This helps on large systems. Your choice also applies to other views such as Montage.

The buttons above the list act on Monitors. :guilabel:`Add` creates one. Tick one or more Monitors to :guilabel:`Edit`, :guilabel:`Delete`, :guilabel:`Restart` or :guilabel:`Select` them, or tick one to :guilabel:`Clone` it. See :doc:`viewmonitors`.

You can add, reorder, relabel, hide and give icons to menu entries on the :guilabel:`Menu` tab in :guilabel:`Options`, and the :guilabel:`This Session` tab chooses a normal, collapsed or left-hand menu.

Adding Monitors
---------------

Now that we have a basic understanding of the Console web interface, lets go about adding a new Monitor. In ZoneMinder the source of a video stream is called a Monitor and this can come from many types of sources, most commonly from an IP camera.

.. sidebar:: Note

  This is meant to be a simple example. For a more detailed explanation of other options available when creating a monitor, please see :doc:`/userguide/definemonitor`

Prior to adding Monitors in ZoneMinder you will need the following information at minimum: URL to access the video stream, authentication user/password, IP address, video resolution in pixels, frames per second (FPS) and the video stream protocol.

The generic camera we are using as an example here has the following characteristics: URL of ``rtsp://username:password@ipaddress:port/videoMain``, resolution of 1280x960 pixels, 5 frames per second (FPS), RTSP protocol using TCP and an h.264 encoded stream. The specific information for your cameras will be different, of course.

Determining camera characteristics is one of the challenging aspects of ZoneMinder configuration. There are several ways to find camera information. The primary way would be the camera user manual or manufacturer product support website. The ZoneMinder community also has a frequently updated list `here <https://wiki.zoneminder.com/index.php/Hardware_Compatibility_List>`__ that lists information about many cameras. If you don't find your camera there and can't seem to find it elsewhere, feel free to register and ask in the `user forums <https://forums.zoneminder.com/>`__.

* Click on the :guilabel:`Add` button in Console window as shown below:

.. image:: images/getting-started-add-monitor.png

* This brings up an empty Monitor entry window starting on the General tab:

.. figure:: images/getting-started-add-monitor-general-1.png

    Configuring Monitor - General Tab

* **Name**: Anything can be entered here but a description of location or area is generally useful. This camera is located in a garage so let's call this 'Garage'.
* **Source Type:** FFmpeg is the recommended source type for most modern IP cameras and also the default value in ZoneMinder. For this example, FFmpeg is the appropriate choice. There are many choices for Source Type in ZoneMinder. For a detailed description of them please see :doc:`definemonitor`.
* We are done with the General tab. Move to the next tab by clicking on :guilabel:`Source`.

.. figure:: images/getting-started-add-monitor-source-1.png

    Configuring Monitor - Source Tab

* **Source Path**: Enter the URL for the camera stream you identified earlier. Note that if your URL contains camera authentication these may be automatically populated into the Username and Password fields.
* **Capture Resolution:** On a new FFmpeg monitor *Detect automatically* is ticked, so ZoneMinder takes the resolution from the camera and you can leave this empty. A change on the camera is then picked up too, and starts a new event. To downscale on purpose, untick it and choose a resolution from the list or enter the width and height.
* Other options can be left as the default settings.
* We are done with the Source tab. Move to the next tab by clicking on :guilabel:`Recording` tab link.

.. figure:: images/getting-started-add-monitor-recording.png

     Configuring Monitor - Recording Tab

* **Recording:** For this example we want to only record events when motion is detected. Select :guilabel:`On Motion / Trigger / etc` from the dropdown menu.
* **Storage Area:** Select :guilabel:`Default`.
* This completes a very simplified Monitor setup. Click on :guilabel:`Save`. As one can see there are a substantial number of configuration options available. Some additional configuration parameters beyond this simple Getting Started may be needed for your specific camera and hardware setup. Many of these options are discussed in detail later in the Documentation.
* You now have a configured monitor as seen below in the Console. To see if everything works, click on the :guilabel:`Garage` monitor you just added and you should be able to see the live feed. If you don't, inspect your ZoneMinder logs to debug.

.. figure:: images/getting-started-add-monitor-ready.png

    Console with Configured Monitor

Adding Zones
------------

After adding a Monitor the next step is to define Zones which will be used for image analysis. By default each added Monitor has one zone defined which covers the full area captured by the camera. In most cases this is not very useful, especially if you intend to capture specific events such as a door opening or an object entering a specific area. Let's define a new Zone appropriate for this Monitor. This new Zone will help to reduce the number of events captured and space required on your storage system. 

* Referring to the Console image above, click on the :guilabel:`1` on the right side of the Garage Monitor row. This brings up the Zones window for the Garage Monitor shown below.

.. figure:: images/getting-started-zones.png

    Configuring Zones - Zone List

* Click on :guilabel:`Add New Zone` to define a new Zone for this Monitor.

.. figure:: images/getting-started-zones-new.png

    Configuring Zones - Defining Zone Analysis and Zone Area

* **Name:** Enter a descriptive name for this specific Zone. In this example we want to limit the analysis to the driveway so let's use that as its name. Having well defined Zone names can be helpful when filtering events or reviewing logfiles.
* **Preset:** For new users of ZoneMinder it is best to start with the available Presets and make changes from there. Zone definition and proper setting of the available parameters to optimize each unique camera stream takes some time to learn. From the Preset pulldown menu, select :guilabel:`Best, high sensitivity` for this Zone example.
* **Points:** You can either drag the corner vertex points as required or enter the X and Y coordinates directly in the table. Additional points can be added by clicking the :guilabel:`+` on any existing point.
* Click the :guilabel:`Save` button (the disk icon) to complete the definition for the Driveway Zone.

.. figure:: images/getting-started-zones-delete.png

    Configuring Zones - Deleting the Default All Zone

* Delete the initial default 'All' Zone by selecting the :guilabel:`Mark` checkbox in the 'All' Zone row. Click :guilabel:`Delete` to remove the Zone.
* Congratulations! You have now defined a Monitor and appropriate Zone for a typical use case.

.. figure:: images/getting-started-zones-final.png

    A Fully Configured Zone

Selecting Themes
----------------

When you first install ZoneMinder, the web interface uses what is called the Base theme. It is worthwhile to note that ZoneMinder has Base, Classic and Dark themes available. These themes are controlled by the Skin and CSS settings found in the Options menu. 

* Click on the :guilabel:`Options` link on the top of the web interface Console.
* This will bring you to the Options window as shown below. Click on the :guilabel:`Display` tab to access the available CSS themes. Changes applied here will remain after you end the session. Note that the theme for the current session will not change, see the next steps to change the theme immediately for the current session.

.. image:: images/getting-started-options-system.png
    :width: 500px
    :align: center
    :class: no-scaled-link

|

* Click :guilabel:`Save` at the top if you decide to change the default theme.

* Now, switch to the :guilabel:`This Session` tab. Changes applied here apply only to the browser you are using. They are kept in a cookie, not saved on the server, so other users are not affected. This allows you to try out the different CSS themes available.

.. image:: images/getting-started-options-display.png
    :width: 500px
    :align: center
    :class: no-scaled-link

|

* Click :guilabel:`Save` at the top to use the theme in this browser.

.. figure:: images/getting-started-theme-base.png

    Example of Base Theme Console

.. figure:: images/getting-started-theme-dark.png

    Example of Dark Theme Console

.. figure:: images/getting-started-theme-classic.png

    Example of Classic Theme Console

Conclusion
----------

This was a quick Getting Started guide where you were introduced to the very basics of how to set your Timezone, setup Authentication, add a Monitor (camera), define a Zone and change the ZoneMinder display Theme. We've skipped many details to keep this concise. Please refer to :doc:`options` for details about setting the various Options, :doc:`definemonitor` for details about setting up Monitors and finally :doc:`definezone` for details about setting up Zones.
