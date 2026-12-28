FAQ
=====

.. todo:: needs to be reviewed - some entries may be old/invalid. I've done one round, but icOn needs to review.

This is the FAQ page. Feel free to contribute any FAQs that you think are missing.

.. note:: It is always a good idea to refer to the `ZoneMinder forums <https://forums.zoneminder.com/viewforum.php?f=26&sid=fc93f65726d3a29fbf6f610b21f52b16>`__ for tips and tricks. While we try and make sure this FAQ is pruned/adjusted to align with the latest stable release, some of the entries may no longer be accurate (or there may be better suggestions in the forums).

How can I stop ZoneMinder filling up my disk?
---------------------------------------------

Recent versions of ZoneMinder come with a filter you can use for this purpose already included. 
The filter is called **PurgeWhenFull** and to find it, click on the word **Filters** in the header.
**Note** that this filter is automatically enabled if you do a fresh install of ZoneMinder including creating a new database. If you already have an existing database and are upgrading ZoneMinder, it will retain the settings of the filter (which in earlier releases was disabled by default). So you may want to check if PurgeWhenFull is enabled and if not, enable it.

To enable it, go to Web Console, click on the word **Filters** in the UI header.

In the filter window there is a drop down select box labeled 'Use Filter', that lets you select a saved filter. Select 'PurgeWhenFull' and it will load that filter.

Make any modifications you might want, such as the percentage full you want it to kick in, or how many events to delete at a time (it will repeat the filter as many times as needed to clear the space, but will only delete this many events each time to get there).

Ensure that the Run filter in background checkbox is checked.
Ensure that the Delete all matches checkbox is checked.

Then click on 'Save'.  The filter will immediately begin executing in the background to keep your disk within those limits.

``DiskPercent`` is measured on one storage area only. Without a ``Storage Area`` condition that is the first storage area, and the filter may delete matching events from any area. If you have more than one storage area, create one PurgeWhenFull filter for each, and add its Storage Area as a condition. You can duplicate the existing PurgeWhenFull filter by using Save As instead of Save.

Check the filter's log, ``zmfilter_<filter id>.log``, to make sure it is running, as sometimes missing perl modules mean that it never runs but people don't always realize.

**Purge By Age**
To delete events that are older than 7 days, create a new filter with "End Date/Time" set to "less than" and a value of "-7 days", sort by "Start Date/Time" in ascending order, then enable the checkbox "Delete all matches". You can also use a value of week or week and days: "-2 week"  or "-2 week 4 day"

Save with 'Run filter in background' enabled to have it run automatically.
To skip archived events, click on the plus sign next to -7 days to add another condition: "and" "Archive Status" equal to "Unarchived Only".

Optional slow delete: set "Limit to first" to a number, say ``10``. If you have a large backlog of events that would be deleted, deleting them all at once can spike the CPU usage for a long time. Deleting only the first 10 each time the filter runs spreads the work over time and lowers the load.


.. warning:: We no longer recommend enabling ``RUN_AUDIT``, unless you are using an old or low powered system to run Zoneminder. Please consider the remaining tips in this answer to be 'generally deprecated, use only if you must'.

zmaudit can remove files left behind by deleted events. It is controlled by ZM_RUN_AUDIT in Options under the System tab, and is off by default.


ZM_RUN_AUDIT:

The zmaudit daemon exists to check that the saved information in the database and on the file system match and are consistent with each other. If an error occurs it may be that database records are deleted but files remain. In this case, and similar, zmaudit will remove redundant information to synchronize the two data stores. This option controls whether zmaudit is run in the background and performs these checks and fixes continuously. This is not recommended for most systems, as zmaudit.pl is very resource intensive.

ZM_AUDIT_CHECK_INTERVAL:

The zmaudit daemon exists to check that the saved information in the database and on the files system match and are consistent with each other. If an error occurs it may be that database records are deleted but files remain. In this case, and similar, zmaudit will remove redundant information to synchronize the two data stores. The default check interval of 900 seconds (15 minutes) is fine for most systems however if you have a very large number of events the process of scanning the database and file system may take a long time and impact performance. In this case you may prefer to make this interval much larger to reduce the impact on your system. This option determines how often these checks are performed.


Math for Memory: Making sure you have enough memory to handle your cameras
---------------------------------------------------------------------------
One of the most common issues for erratic ZoneMinder behavior is you don't have enough memory to handle all your cameras. Many users often configure multiple HD cameras at full resolution and 15FPS or more and then face various issues about processes failing, blank screens and other completely erratic behavior. The core reason for all of this is you either don't have enough memory or horsepower to handle all your cameras. The solution often is to reduce FPS, reduce cameras or bump up your server capabilities.

ZoneMinder keeps the most recent frames of each monitor in shared memory, as files under ``/dev/shm`` (``ZM_PATH_MAP``). Each monitor needs about::

	image width * image height * 4 bytes * Image Buffer Size (frames) * 2

The factor of 2 is there because capture and analysis images each have their own ring of buffers. Each pixel takes 4 bytes whatever the :guilabel:`Target colorspace` setting is. :guilabel:`Image Buffer Size (frames)` is on the monitor's Buffers tab and defaults to 3.

For example, a 1280x960 camera with 3 buffers needs 1280 * 960 * 4 * 3 * 2 = 29,491,200 bytes, about 28 MiB. Four of them need about 113 MiB.

Shared memory is only part of the total. The frames held for pre-event recording, up to :guilabel:`Maximum Image Buffer Size (frames)`, live in the ordinary memory of the capture process. The Buffers tab shows an :guilabel:`Estimated Ram Use` for the monitor. You also need memory for decoding and encoding, the database, and everything else on the machine, and you should leave a generous margin.

Also check your CPU load with tools like top and iotop. ZoneMinder shows the load at the top of the Console. If you run short of memory or CPU, processes fail and streams go blank. Reduce the resolution or frame rate, run fewer cameras, or add hardware.

If there is not enough shared memory, the capture process for the monitor fails. It may log an error, or be killed without a clear message when it first writes past the free space. When an Ffmpeg monitor takes its resolution from the camera, ZoneMinder checks the free space first and logs how much it needs. The web interface shows how full ``/dev/shm`` is in the top bar. You can also check with ``df -h``::

	df -h /dev/shm
	Filesystem      Size  Used Avail Use% Mounted on
	tmpfs           3.9G  923M  3.0G  23% /dev/shm

Linux limits ``/dev/shm`` to half of the physical memory by default. To raise the limit, for example to 70%, add this to ``/etc/fstab``::

	tmpfs /dev/shm tmpfs defaults,noexec,nosuid,size=70% 0 0

and apply it with ``sudo mount -o remount /dev/shm``.


I have enabled motion detection but it is not always being triggered when things happen in the camera view
---------------------------------------------------------------------------------------------------------------

ZoneMinder uses zones to examine images for motion detection. When you create the initial zones you can choose from a number of preset values for sensitivity etc. Whilst these are usually a good starting point they are not always suitable for all situations and you will probably need to tweak the values for your specific circumstances. The meanings of the various settings are described in the documentation (`here <https://zoneminder.readthedocs.io/en/latest/userguide/definezone.html>`__). Another user contributed illustrated Zone definition guide can be found here: `An illustrated guide to Zones <https://wiki.zoneminder.com/index.php/Understanding_ZoneMinder%27s_Zoning_system_for_Dummies>`__

However if you believe you have sensible settings configured then there are diagnostic approaches you can use. 


Event Statistics
^^^^^^^^^^^^^^^^^
The first technique is to use event statistics. Firstly you should ensure they are switched on in ``Options->Logging->RECORD_EVENT_STATS``. This will then cause the raw motion detection statistics for any subsequently generated events to be written to the DB. These can then be accessed by first clicking on the Frames or Alarm Frames values of the event from any event list view in the web gui. Then click on the score value to see the actual values that caused the event. Alternatively the stats can be accessed by clicking on the 'Stats' button when viewing any individual frame. The values displayed there correspond with the values that are used in the zone configuration and give you an idea of what 'real world' values are being generated. 

Note that if you are investigating why events 'do not' happen then these will not be saved and so won't be accessible. The best thing to do in that circumstance is to make your zone more sensitive so that it captures all events (perhaps even ones you don't want) so you can get an idea of what values are being generated and then start to adjust back to less sensitive settings if necessary. You should make sure you test your settings under a variety of lighting conditions (e.g. day and night, sunny or dull) to get the best feel for that works and what doesn't.

Using statistics will slow your system down to a small degree and use a little extra disk space in the DB so once you are happy you can switch them off again. However it is perfectly feasible to keep them permanently on if your system is able to cope which will allow you to review your setting periodically.

Diagnostic Images along with FIFO
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
The second approach is to use diagnostic images which are saved copies of the intermediate images that ZM uses when determining motion detection. These are switched on and off using ``Options->Logging->RECORD_DIAG_IMAGES``.

.. note:: In addition to the detailed explanation below, a recently added ``RECORD_DIAG_IMAGES_FIFO`` option, also available in ``Options->Logging`` can be an invaluable tool to see how your current motion settings are affecting motion detection. The ``delta`` stream along with the ``raw`` (json output) stream can be invaluable to see the effect in real time. Please refer to the explanation of this feature in :doc:`/userguide/options/options_logging`

There are two kinds of diagnostic images. They are JPEG files that ZoneMinder continuously overwrites in the monitor's storage area.

The first set is produced by the monitor on the image as a whole, in the monitor's folder (``<storage path>/<monitor id>/``). The ``diag-r.jpg`` image is the current reference image against which all individual frames are compared and the ``diag-d.jpg`` image is the delta image highlighting the difference between the reference image and the last analysed image. In this image identical pixels will be black and the more different a pixel is the whiter it will be. Viewing this image and determining the colour of the pixels is a good way of getting a feel for the pixel differences you might expect (often more than you think).

The second set is one file per zone, ``diag-<zoneid>-poly.jpg``, at the top of the storage area. ZoneMinder writes it at each stage of the zone's alarm check, so it shows the last stage the latest frame reached. The stages are:

* Alarmed pixels: all pixels in the zone that are considered alarmed are white and all others black.
* Filtered pixels: as above, but pixels removed by the filters are now black.
* Raw blobs: the alarmed pixels aggregated into blobs. Each blob has a different greyscale value (between 1 and 254), so they can be hard to tell apart without a colour picker.
* Filtered blobs: blobs that are too small or too large have been removed. ZoneMinder counts these blobs to decide whether there is an alarm, and outlines alarmed images from them.

Using the above images you should be able to tell at all stages what ZM is doing to determine if an event should happen or not. They are useful diagnostic tools but as is mentioned elsewhere they will massively slow your system down and take up a great deal more space. You should never leave ZM running for any length of time with diagnostic images on.


Why can't ZoneMinder capture images (either at all or just particularly fast) when I can see my camera just fine in xawtv or similar?
----------------------------------------------------------------------------------------------------------------------------------------------

With capture cards ZoneMinder will pull images as fast as it possibly can unless limited by configuration. ZoneMinder (and any similar application) uses the frame grabber interface to copy frames from video memory into user memory. This takes some time, plus if you have several inputs sharing one capture chip it has to switch between inputs between captures which further slows things down.

On average a card that can capture at 25fps per chip PAL for one input will do maybe 6-10fps for two, 1-4fps for three and 1-2 for four. For a 30fps NTSC chip the figures will be correspondingly higher. However sometimes it is necessary to slow down capture even further as after an input switch it may take a short while for the new image to settle before it can be captured without corruption.

When using xawtv etc to view the stream you are not looking at an image captured using the frame grabber but the card's video memory mapped onto your screen. This requires no capture or processing unless you do an explicit capture via the J or ctrl-J keys for instance. Some cards or drivers do not support the frame grabber interface at all so may not work with ZoneMinder even though you can view the stream in xawtv. If you can grab a still using the grab functionality of xawtv then in general your card will work with ZoneMinder.

Why can't I see streamed images when I can see stills in the zone window etc?
-------------------------------------------------------------------------------------

The most common cause is that the ZoneMinder cgi binaries (zms and nph-zms) are not where your web server, or ZoneMinder, expects them.

``ZM_PATH_ZMS`` in ``conf.d`` (see :doc:`/userguide/configfiles`) is the URL the web interface uses for zms, ``/cgi-bin/nph-zms`` by default. Your distribution's package may use a different one. Your web server configuration must map that URL to the directory the binaries are installed in, for Apache with a ``ScriptAlias`` line such as ``ScriptAlias /cgi-bin/ "/usr/lib/cgi-bin/"``. If you build from source, the ``ZM_CGIDIR`` CMake option sets that directory. Restart the web server after changing its configuration, and check its error log. If streams are still unreliable, try ``zms`` in place of ``nph-zms`` in ``ZM_PATH_ZMS``, or the other way round.

Lastly, please look for errors from the zmc processes. If zmc isn't running, then zms will not be able to get an image from it and will exit.

I have several monitors configured but when I load the Montage view why can I only see two? or, Why don't all my cameras display when I use the Montage view?
--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------

By default most browsers only support a small number of simultaneous connections to any given server. Using the montage view usually requires one persistent connection for each camera plus intermittent connections for other information such as statuses.

In firefox you can increase the limit, but other browsers are not configurable in this way.

A solution for all browsers is something we call multi-port.  We reconfigure apache to operate on ports other than the default of 80(http) or 443(https).  You need to pick a range, let's say 30000 to 30010 in order to support 10 cameras.  We add lines to your zoneminder apache config file as follows: 

Listen 30000
Listen 30001
Listen 30002
Listen 30003
etc
Listen 30010

If you are using virtualhosts, you will have to add these to the VirtualHost directive as well.

Then in ZoneMinder config, Go Options -> Network and set MIN_STREAMING_PORT to 30000.  Now when generating urls to stream images from ZoneMinder a port will be appended that is 30000 + MonitorId, so Monitor 1 will stream from 30001 and so on.  This will allow Montage to stream from all monitors.

Alternatively, if you only use Firefox, you can raise its limit. Enter ``about:config`` in the address bar and set ``network.http.max-persistent-connections-per-server`` to a larger value such as 100.


I can't see more than 6 monitors in montage on my browser
---------------------------------------------------------
Browsers such a Chrome and Safari only support up to 6 streams from the same domain. To work around that, take a look at the multi-port configuration discussed in  the ``MIN_STREAMING_PORT`` configuration in :doc:`/userguide/options/options_network`

Why is ZoneMinder using so much CPU?
---------------------------------------

The various elements of ZoneMinder can be involved in some pretty intensive activity, especially while analysing images for motion. However generally this should not overwhelm your machine unless it is very old or underpowered.

There are a number of specific reasons why processor loads can be high either by design or by accident. To figure out exactly what is causing it in your circumstances requires a bit of experimentation.

The main causes are.

	* Decoding. Decoding video is often the largest cost. The monitor's ``Decoding`` setting chooses between ``Always``, ``On Demand``, ``KeyFrames Only``, ``Keyframes + Ondemand`` and ``None``. With a camera that provides a second low resolution stream, set ``Source Second Path`` and set ``Analysis Source`` to ``Secondary``, so that motion detection runs on the small stream. ``Decoder HW Accel Name`` and ``Decoder HW Accel Device`` let a GPU do the decoding.
	* Big image sizes. A image of 640x480 requires at least four times the processing of a 320x240 image. Experiment with different sizes to see what effect it may have. Sometimes a large image is just two interlaced smaller frames so has no real benefit anyway. This is especially true for analog cameras/cards as image height over 320 (NTSC) or 352 PAL) are invariably interlaced.
	* Capture frame rates. Unless there's a compelling reason in your case there is often little benefit in running cameras at 25fps when 5-10fps would often get you results just as good. For network cameras set the frame rate in the camera itself. Do not use the monitor's maximum FPS setting to throttle a streaming IP camera.
	* Recording and motion detection. Obviously setting ``Recording`` to ``Always``, or having ``Motion Detection`` on with lots of events, generates a lot of DB and file activity and so CPU and load will increase. Recording with passthrough writes the camera's video without re-encoding it.
	*  Basic default detection zones. By default when a camera is added one detection zone is added which covers the whole image with a default set of parameters. If your camera covers a view in which various regions are unlikely to generate a valid alarm (ie the sky) then I would experiment with reducing the zone sizes or adding inactive zones to blank out areas you don't want to monitor. Additionally the actual settings of the zone themselves may not be optimal. When doing motion detection the number of changed pixels above a threshold is examined, then this is filter, then contiguous regions are calculated to see if an alarm is generated. If any maximum or minimum threshold is exceeded according to your zone settings at any time the calculation stops. If your settings always result in the calculations going through to the last stage before being failed then additional CPU time is used unnecessarily. Make sure your maximum and minimumzone thresholds are set to sensible values and experiment by switching ``RECORD_EVENT_STATS`` on and seeing what the actual values of alarmed pixels etc are during sample events.
	* Optimise your settings. After you've got some settings you're happy with then switching off ``RECORD_EVENT_STATS`` will prevent the statistics being written to the database which saves some time. Other settings which might make a difference are the ``JPEG_xxx_QUALITY`` ones.

I'm sure there are other things which might make a difference such as what else you have running on the box and memory sizes (make sure there's no swapping going on). Also speed of disk etc will make some difference during event capture and also if you are watching the whole time then you may have a bunch of zms processes running also.

Why is the timeline view all messed up?
-----------------------------------------

The timeline view shows a graph of alarm activity over time so you can find events of interest. Open it with the :guilabel:`Show Timeline` button on the events list. With a very large number of events it can become slow or hard to read; narrow the filter, or use :guilabel:`Montage Review` instead.

.. _disk_bw_faq:

How much Hard Disk Space / Bandwidth do I need for ZM?
---------------------------------------------------------------
Please see `this online excel sheet <https://docs.google.com/spreadsheets/d/1iPMCGwlXiW8WnQuewgFhUqBs7ZaPKqXDkBtCQVHR6H0/edit?usp=sharing>`__. Note that this is just an estimate

Or go to `this link <http://www.axis.com/products/video/design_tool/v2/>`__ for the Axis bandwidth calculator. Although this is aimed at Axis cameras it still produces valid results for any kind of IP camera.

As a quick guide I have 4 cameras at 320x240 storing 1 fps except during alarm events. After 1 week 60GB of space in the volume where the events are stored has been used.

When I try and run ZoneMinder I get lots of audit permission errors in the logs and it won't start
-------------------------------------------------------------------------------------------------------
Many Linux distributions nowadays are built with security in mind. One of the latest methods of achieving this is via SELinux (Secure Linux) which controls who is able to run what in a more precise way then traditional accounting and file based permissions (`link <https://en.wikipedia.org/wiki/Selinux>`__).
If you are seeing entries in your system log like:

   Jun 11 20:44:02 kernel: audit(1150033442.443:226): avc: denied { read } for pid=5068
   comm="uptime" name="utmp" dev=dm-0 ino=16908345 scontext=user_u:system_r:httpd_sys_script_t
   tcontext=user_u:object_r:initrc_var_run_t tclass=file

then it is likely that your system has SELinux enabled and it is preventing ZoneMinder from performing certain activities. You then have two choices. You can either tune SELinux to permit the required operations or you can disable SELinux entirely which will permit ZoneMinder to run unhindered. Disabling SELinux is usually performed by editing its configuration file (e.g., ``/etc/selinux/config``) and then rebooting. However if you run a public server you should read up on the risks associated with disabled Secure Linux before disabling it.

Note that SELinux may cause errors other than those listed above. If you are in any doubt then it can be worth disabling SELinux experimentally to see if it fixes your problem before trying other solutions.

How do I enable ZoneMinder's security?
-------------------------------------------
A new install asks on its first page whether to require a login, and if so sets the admin password (see :ref:`first_run`). An install upgraded from an older version, or one set up without a login, keeps its setting; to turn it on, in the console click on ``Options->Authentication`` and check the box next to ``ZM_OPT_USE_AUTH``. You will immediately be asked to login. The username is 'admin'; if its password is still 'admin', ZoneMinder asks you to choose a new one before it logs you in. The password ``admin`` is refused everywhere else (the API, stream URLs, ``zmu``) for every account.

To Manage Users:
In main console, go to ``Options->Users``.

How do I turn authentication on, or set the admin password, without the web interface?
-------------------------------------------------------------------------------------------
For scripted installs, containers, or a forgotten password. Both are stored in the database; ``ZM_OPT_USE_AUTH`` can also be set in ``conf.d`` (below).

* **Turn authentication on:** ``UPDATE Config SET Value='1' WHERE Name='ZM_OPT_USE_AUTH';``
  then restart ZoneMinder so the daemons pick it up.
* **Set a password:** make a bcrypt hash and store it, for example
  ``php -r 'echo password_hash("your new password", PASSWORD_BCRYPT), "\n";'`` and then
  ``UPDATE Users SET Password='<the hash>' WHERE Username='admin';``. The password ``admin`` is
  refused however it is set, so choose another one.
* **Through the API:** once an account can log in with a real password, ``PUT api/users/<id>.json``
  with ``User[Password]`` changes a password. The API can't be used to get past the password
  ``admin``; log in to the web interface for that.
* **Skip the first-run page:** it appears only while authentication is on, the privacy page hasn't
  been answered and ``admin`` still has the password ``admin``. Setting the password as above, or
  ``ZM_OPT_USE_AUTH=0`` in ``conf.d``, skips it. Containers and packages that want to decide for
  their users can do that; prefer leaving the choice to them.

To force authentication on so it can't be turned off from the Options page, set
``ZM_OPT_USE_AUTH=1`` in a file in ``conf.d`` (for example ``/etc/zm/conf.d/99-auth.conf``) and
restart ZoneMinder. A value set in ``zm.conf`` or ``conf.d`` wins over the database for the web
interface, the API, the scripts and the daemons alike.

You may also consider to use the web server security, for example, htaccess files under Apache scope; You may even use this as an additional/redundant security on top of Zoneminders built-in security features. Note that if you choose to enable webserver auth, zmNinja may have issues. Please read the `zmNinja FAQ on basic authentication <https://zmninja.readthedocs.io/en/latest/guides/FAQ.html#i-can-t-see-streams-i-use-basic-auth>`__ for more information. Also please note that zmNinja does not support digest authentication.


Managing system load (with IP Cameras in mind)
----------------------------------------------------

Introduction
^^^^^^^^^^^^^^^
Zoneminder is a superb application in every way, but it does a job that needs a lot of horsepower especially when using multiple IP cameras. IP cameras require an extra level of processing compared to analogue cards, as their video (usually H.264 or H.265, sometimes JPEG) needs to be decoded before analysing. This needs grunt. If you have lots of cameras, you need lots of grunt.

Why do ZM need so much grunt?
Think what Zoneminder is actually doing. With ``Motion Detection`` on, ZM is:
1. Fetching video from the camera.
2. Decoding it into images.
3. Comparing the zoned selections to the previous image or images and applying rules.
4. If in alarm state, writing the event to the disk and updating the mysql database.

If you're capturing at five frames per second, the above is repeated five times every second, multiplied by the number of cameras. Decoding the images is what takes the real power from the processor and this is the main reason why analogue cameras which present an image ready-decoded in memory take less work.

How do I know if my computer is overloaded?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
If your CPU is running at 100% all the time, it's probably overloaded (or running at exact optimisation). If the load is consistently high (well above the number of processor cores) then Bad Things happen - like lost frames, unrecorded events etc. Occasional peaks are fine, normal and nothing to worry about.

Zoneminder runs on Linux, Linux measures system load using "load", which is complicated but gives a rough guide on what the computer is doing at any given time. Zoneminder shows Load on the main page (top right) as well as disk space. Typing "uptime" on the command line will give a similar guide, but with three figures to give a fuller measure of what's happening over a period of time but for the best guide to see what's happening, install "htop" - which gives easy to read graphs for load, memory and cpu usage.

A load of 1.0 means the processor has "just enough to do right now". Also worth noting that a load of 4.0 means exactly the same for a quad processor machine - each number equals a single processor's workload. A very high load can be fine on a computer that has a stacked workload - such as a machine sending out bulk emails, or working its way through a knotty problem; it'll just keep churning away until it's done. However - Zoneminder needs to process information in real time so it can't afford to stack its jobs, it needs to deal with them right away.

For a better and full explanation of Load: `Please read this <https://en.wikipedia.org/wiki/Load_%28computing%29>`__

My load is too high, how can I reduce it?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

(The previous documentation explained how to use turbo jpeg libraries as an optimization technique. These libraries have long been part of standard linux distros since that article was authored and hence that section has been removed)

Zoneminder is *very* tweakable and it's possible to tune it to compromise. The following are good things to try, in no particular order;

	* If your camera allows you to change image size, think whether you can get away with smaller images. Smaller pics = less load. 320x240 is usually ok for close-up corridor shots.

	* Go Black and White. Setting :guilabel:`Target colorspace` to 8 bit greyscale lowers the cost of processing each frame. It does not reduce the shared memory a monitor uses.

	* Check the monitor's ``Decoding`` setting and use a second, smaller stream for analysis (see "Why is ZoneMinder using so much CPU?").

	* Reduce frames per second. Halve the fps, halve the workload. If your camera supports fps throttling (Axis do), try that - saves ZM having to drop frames from a stream. 2-5 fps seems to be widely used.

	* Tweak the zones. Keep them as small and as few as possible. Stick to one zone unless you really need more. Read `this <https://wiki.zoneminder.com/index.php/Understanding_ZoneMinder%27s_Zoning_system_for_Dummies>`__ for an easy to understand explanation along with the official Zone guide.

	* Schedule. If you are running a linux system at near capacity, you'll need to think carefully about things like backups and scheduled tasks. updatedb - the process which maintains a file database so that 'locate' works quickly, is normally scheduled to run once a day and if on a busy system can create a heavy increase on the load. The same is true for scheduled backups, especially those which compress the files. Re-schedule these tasks to a time when the cpu is less likely to be busy, if possible - and also use the "nice" command to reduce their priority. (crontab and /etc/cron.daily/ are good places to start)

	* Reduce clutter on your PC. Don't run X unless you really need it, the GUI is a huge overhead in both memory and cpu.

More expensive options:

	* Increase RAM. If your system is having to use disk swap it will HUGELY impact performance in all areas. Again, htop is a good monitor - but first you need to understand that because Linux is using all the memory, it doesn't mean it needs it all - linux handles ram very differently to Windows/DOS and caches stuff. htop will show cached ram as a different colour in the memory graph.

	* Faster CPU. Simple but effective. Zoneminder also works very well with multiple processor systems out of the box (if SMP is enabled in your kernel). The load of different cameras is spread across the processors.


	* Try building Zoneminder with processor specific instructions that are optimised to the system it will be running on, also increasing the optimisation level of GCC beyond -O2 will help.  This topic is beyond the scope of this document.

Processor specific commands can be found in the `GCC manual <https://gcc.gnu.org/onlinedocs/gcc/>`__ along with some more options that may increase performance. 


What about disks and bandwidth?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
A typical 100mbit LAN will cope with most setups easily. If you're feeding from cameras over smaller or internet links, obviously fps will be much lower.

Disk and Bandwidth calculators are referenced in :ref:`disk_bw_faq`.

How do I build for X10 support?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

You do not need to rebuild ZM for X10 support. Install the perl module, turn on ``OPT_X10`` in the options, then restart. To install the module::

	perl -MCPAN -eshell
	install X10::ActiveHome
	quit

Extending Zoneminder
------------------------
.. _runstate_cron_example:

How can I get ZM to do different things at different times of day or week?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

If you want to configure ZoneMinder to do motion detection during the day and just record at night, for example, you will need to use ZoneMinder 'run states'. A run state is a particular configuration of monitor settings that you want to use at any time.

To save a run state you should first set each monitor's ``Capturing``, ``Motion Detection`` and ``Recording`` options as you would want them during one of the times of day. Then click on the running state link at the top of the Console view. This will usually say 'Running' or 'Stopped'. You will then be able to save the current state and give it a name, 'Daytime' for example. Now configure your monitors how you would want them during other times of day and save that, for instance as 'Nighttime'.

Now you can switch between these two states by selecting them from the same dialog you saved them, or from the command line with ``zmpkg.pl <run state>``, for example ``zmpkg.pl Daytime``.

The final step you need to take, is scheduling the time the changes take effect. For this you can use `cron <https://en.wikipedia.org/wiki/Cron>`__. A simple entry to change to the Daylight state at 8am and to the nighttime state at 8pm would be as follows,

::

	0 8 * * * root /usr/local/bin/zmpkg.pl Daytime
	0 20 * * * root /usr/local/bin/zmpkg.pl Nighttime

Packaged installs usually have zmpkg.pl in ``/usr/bin``, so adjust the path to match.

Although the example above describes changing states at different times of day, the same principle can equally be applied to days of the week or other more arbitrary periods.


How can I use ZoneMinder to trigger something else when there is an alarm?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
ZoneMinder includes a perl API which means you can create a script to interact with the ZM shared memory data and use it in your own scripts to react to ZM alarms or to trigger ZM to generate new alarms. Full details are available with ``perldoc ZoneMinder``. To raise alarms from another system without writing code against shared memory, see zmtrigger.pl in :doc:`/userguide/components`.

ZoneMinder provides a sample alarm script called `zm-alarm.pl <https://github.com/ZoneMinder/zoneminder/blob/master/utils/zm-alarm.pl>`__ that you can refer to as a starting point.


Trouble Shooting
-------------------
Here are some things that will help you track down what's wrong.
This is also how to obtain the info that we need to help you on the forums.

What logs should I check for errors?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
ZoneMinder writes its own logs, usually to ``/var/log/zm/``, and stores them in the database, where the :guilabel:`Log` view shows them. See :doc:`/userguide/logging` for where logs are stored and how to set log levels.

Since ZM is dependent on other components to work, you might not find errors in ZM but in the other components.

* ``/var/log/messages`` or ``/var/log/syslog``
* ``/var/log/dmesg``
* ``/var/log/httpd/error_log`` (RedHat/Fedora) or ``/var/log/apache2/error.log`` (Debian/Ubuntu)
* ``/var/log/mysqld.log`` (errors here don't happen very often)

On systemd systems ``journalctl`` also shows them, for example ``journalctl -u zoneminder``.

If ZM is not functioning, you should always be able to find an error in at least one of these places. Use ``tail`` to follow the logs, for example::

	tail -f /var/log/syslog /var/log/apache2/error.log /var/log/zm/*.log

To exit, hit ctrl-c.


How can I trouble shoot the hardware and/or software?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Here are some commands to get information about your hardware. Some commands are distribution dependent.

* ``lspci -vv`` returns detailed information about PCI devices. Check for conflicting interrupts or port assignments. You can sometimes alter these in the BIOS, or try a different PCI slot. (pciutils package)
* ``scanpci -v`` gives you information from your hardware EPROM.
* ``lsusb -vv`` returns detail about USB devices. (usbutils package)
* ``dmesg`` shows how your hardware initialized (or didn't) on boot. You will get the most use of this.
* ``v4l2-ctl --all`` shows how the driver is talking to a video device. Look for unusual values. (v4l-utils package)
* ``modinfo bttv`` shows bttv driver details.
* ``zmu -m 1 -q -v`` returns information about a monitor (use the monitor ID you want).
* ``cat /proc/interrupts`` shows what interrupts your hardware is using.

Why am I getting a 403 access error with my web browser when trying to access http //localhost/zm?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The apache web server needs to have the right permissions and configuration to be able to read the Zoneminder files. Check the forums for solution, and edit the apache configuration and change directory permissions to give apache the right to read the Zoneminder files. Depending on your Zoneminder configuration, you would use the zm user and group that Zoneminder was built with, such as wwwuser and www.

Why am I getting broken images when trying to view events?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Zoneminder and the Apache web server need to have the right permissions. Check `this forum topic <https://forums.zoneminder.com/viewtopic.php?p=48754>`__ and similar ones:



I can review events for the current day, but ones from yesterday and beyond error out
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

If you've checked that the ``www-data`` user has permissions to the storage folders, perhaps your php.ini's timezone setting is incorrect. They _must_ match for certain playback functions. 

If you're using Linux, this can be found using the following command: 

::

  timedatectl | grep "Time zone"

If using FreeBSD, you can use this one-liner: 

::

  cd /usr/share/zoneinfo/ && find * -type f -exec cmp -s {} /etc/localtime \; -print;
  
Once you know what timezone your system is set to make sure you set the right time zone in ZM (Available in ``Options->System->TIMEZONE``)


Why is the image from my color camera appearing in black and white?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
First check that the monitor's :guilabel:`Target colorspace` on the Source tab is not set to 8 bit greyscale.

This may also occur if you have a NTSC analog camera but have set :guilabel:`Device Format` on the Source tab to PAL. You may also be misled because zmu can report the video port as being PAL when the camera is actually NTSC. Confirm the format of your camera from its technical specifications. Change :guilabel:`Device Format` to NTSC and start with a low resolution of 320 x 240. Once you have a picture, experiment with raising the resolution.

Why do I only see blue screens with a timestamp when monitoring my camera?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
If this camera is attached to a capture card, then you may have selected the wrong :guilabel:`Device Path` or :guilabel:`Device Channel` when configuring the monitor in the ZoneMinder console.  If you have a capture card with 2 D-sub style inputs(looks like a VGA port) to which you attach a provided splitter that splits off multiple cables, then the splitter may be attached to the wrong port.  For example, PV-149 capture cards have two D-sub style ports labeled as DB1 and DB2, and come packaged with a connector for one of these ports that splits into 4 BNC connecters.  The initial four video ports are available with the splitter attached to DB1.

Why do I only see black screens with a timestamp when monitoring my camera?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
On the watch view of the monitor, click the :guilabel:`Settings` button (available for local monitors) and enter the Brightness, Contrast, Hue, and Color settings reported for the device by ``zmu -d <device_path> -q -v``.  32768 may be appropriate values to try for these settings.  After saving the settings, open Settings again to confirm they saved successfully.


How do I repair the MySQL/MariaDB Database?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
ZoneMinder's tables use InnoDB by default, which recovers from most crashes by itself when the database server restarts. Check the database server's log if it does not. To check all tables, run::

	mysqlcheck --all-databases -u your_database_user -p

For MyISAM tables only, ``mysqlcheck --auto-repair`` can repair them. If that does not work, stop ZoneMinder and the database server, then run the following, adjusting the path if yours is different::

	myisamchk --silent --force --fast --update-state -O key_buffer=64M -O sort_buffer=64M -O read_buffer=1M -O write_buffer=1M /var/lib/mysql/*/*.MYI


How do I repair the MySQL/MariaDB Database when the cli fails?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
In Ubuntu, the commands listed above do not seem to work.  However, actually doing it by hand from within MySQL/MariaDB does.  (But that is beyond the scope of this document)  But that got me thinking...  And phpmyadmin does work.  Bring up a terminal.
``sudo apt-get install phpmyadmin``

Now go to ``http://zoneminder_IP/`` and stop the ZM service.  Continue to ``http://zoneminder_IP/phpmyadmin`` and select the zoneminder database.  Select and tables marked 'in use' and pick the action 'repair' to fix.  Restart the zoneminder service from the web browser.  Remove or disable the phpmyadmin tool, as it is not always the most secure thing around, and opens your database wide to any skilled hacker.
``sudo apt-get remove phpmyadmin``

I upgraded by distribution and ZM stopped working
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
If you installed from packages, update ZoneMinder for your new distribution release, adding the right package repository if you use one. If you built from source, rebuild and reinstall ZoneMinder, because a major upgrade changes the libraries it links to. Then run ``sudo zmupdate.pl`` to update the database, and check the logs for errors.

Zoneminder doesn't start automatically on boot
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
Make sure the service is enabled::

	sudo systemctl enable zoneminder

Then check ``systemctl status zoneminder``, ``journalctl -u zoneminder`` and the logs in ``/var/log/zm/``. A common cause is that the database server is not ready, or not running, when ZoneMinder starts. Check that the database service is enabled. If it is on the same machine, you can add ``After=`` and ``Wants=`` lines for it with ``sudo systemctl edit zoneminder``.

Remote Path setup for Panasonic and other Camera
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
In the monitor editor, click the :guilabel:`Presets` button, choose a preset for your camera and click Save. ZoneMinder fills in the source settings, which you can then adjust. Many network and local camera presets are included. For ONVIF cameras, probing is usually easier.

Why do I get repeated/ mixed/unstable/ blank monitors on bt878-like cards (a.k.a. PICO 2000)
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Please search the `ZoneMinder wiki <https://wiki.zoneminder.com>`__ for Pico2000.

What causes "Invalid JPEG file structure: two SOI markers" from zmc (1.24.x)
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Some settings that used to be global only are now per camera.  On the Monitor Source tab, if you are using :guilabel:`Protocol` "HTTP" and :guilabel:`Method` "Simple", try changing :guilabel:`Method` to "Regexp".



Miscellaneous
-------------------
I see ZoneMinder is licensed under the GPL. What does that allow or restrict me in doing with ZoneMinder?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The ZoneMinder license is described at the end of the documentation and consists of the following section

 This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as
 published by the Free Software Foundation; either version 2 of the License, or (at your option) any later version.
 
 This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty
 of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.

This means that ZoneMinder is licensed under the terms described `here <https://www.gnu.org/licenses/old-licenses/gpl-2.0.html>`__. There is a comprehensive FAQ covering the GPL at https://www.gnu.org/licenses/gpl-faq.html but in essence you are allowed to redistribute or modify GPL licensed software provided that you release your distribution or modifications freely under the same terms. You are allowed to sell systems based on GPL software. You are not allowed to restrict or reduce the rights of GPL software in your distribution however. Of course if you are just making modifications for your system locally you are not releasing changes so you have no obligations in this case. I recommend reading the GPL FAQ for more in-depth coverage of this issue.

Can I use ZoneMinder as part of my commercial product?
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The GPL license allows you produce systems based on GPL software provided your systems also adhere to that license and any modifications you make are also released under the same terms.  The GPL does not permit you to include ZoneMinder in proprietary systems (see https://www.gnu.org/licenses/gpl-faq.html#GPLInProprietarySystem for details). If you wish to include ZoneMinder in this kind of system then you will need to license ZoneMinder under different terms. This is sometimes possible and you will need to contact me for further details in these circumstances.

I am having issues with zmNinja and/or Event Notification Server
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
zmNinja and the Event Notification Server are 3rd party solutions. The developer maintains exhaustive `documentation and FAQs <https://zmninja.readthedocs.io/en/latest/>`__. Please direct your questions there.
