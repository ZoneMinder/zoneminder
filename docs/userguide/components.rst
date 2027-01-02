Components
==========

ZoneMinder is not a single monolithic application but is formed from several components. These components primarily include executable compiled binaries which do the main video processing work, perl scripts which usually perform helper and/or external interface tasks and php web scripts which are used for the web interface.

System Overview
----------------
Depicted below is a high level diagram of the ZoneMinder system with key components 

.. image:: images/zm-system-overview.png

A brief description of each of the principle components follows.

Binaries
--------
**zmc**
  This is the ZoneMinder Capture daemon. It captures video from a network camera or local video capture device, then optionally performs motion detection and records events to disk. There is one zmc process per network monitor, and one per capture device for local cameras. You can also run it by hand with ``zmc -m <monitor id>`` or ``zmc -d <device>``.

**zms**
  This is the ZoneMinder Streaming server. The web interface connects with this to get real-time or historical streamed images. It runs only when a live monitor stream or event stream is actually being viewed and dies when the event finishes or the associate web page is closed. If you find you have several zms processes running when nothing is being viewed then it is likely you need a patch for apache (see the Troubleshooting section). A non-parsed header version of zms, called nph-zms, is also installed and may be used instead depending on your web server configuration.

**zmu**
  This is the ZoneMinder Utility, a command line interface to monitor functions. For example, ``zmu -l`` lists active monitors with their state and name (add ``-v`` for all monitors), and ``zmu -m <monitor id> -a`` forces an alarm until you cancel it with ``zmu -m <monitor id> -c``. Add ``--cause <text>`` to ``-a`` to set the cause recorded on the event. Run ``zmu -h`` for the full list.

**zma**
  This is the ZoneMinder Event Re-Analysis utility. It re-analyses a previously recorded event using the current zone settings for a monitor, running the full motion detection pipeline on each frame from the stored video or JPEG files. This allows you to tune zone settings and re-run analysis on existing footage without needing live cameras. See :doc:`zma` for full usage details.

**zm_rtsp_server**
  This serves monitors as RTSP streams. ZoneMinder starts it when ``MIN_RTSP_PORT`` is set in ``Options->Network``.

PHP
---
As well as this there are the web PHP files in the web directory. This UI was designed to be easily themeable, allowing either entirely different UIs (skins) or merely changing colours and layout by altering CSS styles.

Perl
----
Finally some perl scripts in the scripts directory. You normally do not run most of them yourself: ``zmpkg.pl`` and ``zmdc.pl`` start the background scripts according to your options. Most accept ``--help`` or are documented with ``perldoc``.

**zmpkg.pl**
  This is the ZoneMinder Package Control script. The web interface and service scripts use it to control the system as a whole: ``zmpkg.pl {start|stop|restart|status|logrot|version}``. Giving it the name of a run state, for example ``zmpkg.pl Daytime``, applies that state and restarts ZoneMinder.
**zmdc.pl**
  This is the ZoneMinder Daemon Control script. This is used by the web interface and the zmpkg.pl script to control and maintain the execution of the various capture, filters and other background daemons. You should not need to run this script yourself, although you can use it to start/stop individual ZM processes.
**zmfilter.pl**
  This script runs saved filters. ZoneMinder starts one zmfilter.pl process for each filter that has :guilabel:`Run filter in background` checked, so that the processing time of one filter doesn't delay another. It is also responsible for the automatic uploading of events to a 3rd party server.
**zmaudit.pl**
  This script is used to check the consistency of the event file system and database. It can delete orphaned events, i.e. ones that appear in one location and not the other as well as checking that all the various event related tables are in line. It can be run interactively or in batch mode either from the command line or a cron job or similar. ``--report`` shows what it would do without changing anything. It runs in the background only if ``RUN_AUDIT`` is enabled, which we do not recommend: it is a very ram, cpu and disk io intensive program, constantly scanning every event. Please run it manually or from a cron job on weekends or something.
**zmwatch.pl**
  This script keeps an eye on the capture daemons and restarts them if they lock up. It also closes events left open by a capture daemon that died.
**zmstats.pl**
  This script runs in the background and keeps statistics up to date, such as server load and event counts and disk space. It also prunes old log entries and expired web sessions.
**zmupdate.pl**
  This script upgrades your database after a new version of ZoneMinder is installed. With ``CHECK_FOR_UPDATES`` enabled it also runs in the background and checks whether a new version is available.
**zmvideo.pl**
  This script is used from the web interface to generate video files in various formats in a common way. You can also use it from the command line in certain circumstances but this is not usually necessary.
**zmx10.pl**
  This is an optional script that can be used to initiate and monitor X10 Home Automation style events and interface with an alarm system either by the generation of X10 signals on ZoneMinder events or by initiating ZoneMinder monitoring and capture on receipt of X10 signals from elsewhere, for instance the triggering of an X10 PIR. For example I have several cameras that don’t do motion detection until I arm my alarm system whereupon they switch to active mode when an X10 signal is generated by the alarm system and received by ZoneMinder. It runs when ``OPT_X10`` is enabled.
**zmtrigger.pl**
  This is an optional script that is a more generic solution to external triggering of alarms. It runs when ``OPT_TRIGGERS`` is enabled, and listens on TCP port 6802 and on the unix socket ``zmtrigger.sock`` in ZoneMinder's socket folder. You can either use it ‘as is’ if you can interface with the existing format, or override connections and channels to customise it to your needs. The format of triggers used by zmtrigger.pl is as follows "<id>|<action>|<score>|<cause>|<text>|<showtext>" where

  * 'id' is the id number of the ZM monitor.
  * 'action' is 'on', 'off', 'cancel' or ‘show’ where 'on' forces an alarm condition on, 'off' forces an alarm condition off and 'cancel' negates the previous 'on' or 'off'. The ‘show’ action merely updates some auxiliary text which can optionally be displayed in the images captured by the monitor, using ``%Q`` in the timestamp label format. Ordinarily you would use 'on' and 'cancel', 'off' would tend to be used to suppress motion based events. Additionally 'on' and 'off' can take an additional time offset, e.g. on+20 which automatically 'cancel's the previous action after that number of seconds.
  * 'score' is the score given to the alarm, usually to indicate it's importance. For 'on' triggers it should be non-zero, otherwise it should be zero.
  * 'cause' is a 32 char max string indicating the reason for, or source of the alarm e.g. 'Relay 1 open'. This is saved in the ‘Cause’ field of the event. Ignored for 'off' or 'cancel' messages.
  * 'text' is a 256 char max additional info field, which is saved in the ‘Description’ field of an event. Ignored for 'off' or 'cancel' messages.
  * 'showtext' is up to 32 characters of text that can be displayed in the timestamp that is added to images. The ‘show’ action is designed to update this text without affecting alarms but the text is updated, if present, for any of the actions. This is designed to allow external input to appear on the images captured, for instance temperature or personnel identity etc.

  Note that multiple messages can be sent at once and should be LF or CRLF delimited. This script is not necessarily intended to be a solution in itself, but is intended to be used as ‘glue’ to help ZoneMinder interface with other systems. It will almost certainly require some customisation before you can make any use of it. If all you want to do is generate alarms from external sources then using the ZoneMinder::Memory perl module is likely to be easier.
**zmcamtool.pl**
  This script imports new PTZ control capabilities and camera presets, turns an existing monitor into a preset (``--topreset <monitor id>``), and exports your own controls and presets. It is run from the command line; type ``zmcamtool.pl --help`` for the arguments.
**zmcontrol.pl**
  This script is used to control Pan/Tilt/Zoom class cameras. It runs as a server for each controllable monitor and passes a set of standard parameters used for camera control to the monitor's control protocol module, one of the ZoneMinder/Control/\*.pm modules described below, which converts them into the actual protocol commands sent to the camera. If you are using a camera control protocol that is not in the shipped list then you will have to create a similar module. Although the script is used to action commands originated from the web interface it can also be used directly or from other programs or scripts, for instance to implement periodic scanning to different presets with ``zmcontrol.pl --id <monitor id> --command=presetGoto --preset=<preset>``. See :doc:`cameracontrol`.
**zmtrack.pl**
  This script is used to manage the experimental motion tracking feature. It is responsible for detecting that an alarm is taking place and moving the camera to point to the alarmed location, and then subsequently returning it to a defined standby location. As well as moving the camera it also controls when motion detection is suspended and restored so that the action of the camera tracking does not trigger endless further alarms which are not justified.
**zmneolink.pl**
  This script runs `neolink <https://github.com/QuantumEntangledAndy/neolink>`__ for monitors whose source is a ``neolink://`` path, which are Reolink cameras that only speak the Baichuan protocol. ZoneMinder starts it when neolink is installed at ``ZM_PATH_NEOLINK``.
**zmtelemetry.pl**
  This script sends usage information to the ZoneMinder developers. It runs only if you enable telemetry. ``zmtelemetry.pl --show --dry_run`` prints the data without sending it.
**zmalarm-server.py**
  An optional Python server that receives alarms from cameras with NETSurveillance web firmware, and runs when ``OPT_USE_ALARMSERVER`` is enabled. It requires `pyzm <https://pyzm.readthedocs.io/en/latest/>`__. The build and the packages do not install it, so copy ``scripts/zmalarm-server.py`` from the source into the directory that holds the other ZoneMinder programs (``/usr/bin`` in the packages) and make it executable.
**zmsystemctl.pl**
  A wrapper that lets the web server user start, stop and restart the ZoneMinder service on systemd systems. ``zmpkg.pl`` uses it for you.
**zmrecover.pl**
  This script recreates database records for event recordings that are on disk but missing from the database. ``--report`` only reports, and it asks before each change unless you give ``--nointeractive``.
**zmeventtool.pl**
  Performs actions on a list of events, such as ``close`` to update the record after a crash and ``deleteanalysisjpegs``.
**zmonvif-probe.pl**
  Finds ONVIF cameras on the network and queries them. Its commands include ``probe``, ``profiles``, ``metadata``, ``move`` and ``events``, which checks whether a camera supports ONVIF events.
**zmonvif-trigger.pl**
  A standalone listener that subscribes to ONVIF notifications from cameras and raises alarms, or runs a script of yours with ``--script``. ZoneMinder does not start it.
**zm**
  This is the (optional) ZoneMinder init script, used on systems without systemd.

**zmeventnotification.pl**
  This is an optional 3rd party real time event notification server that also provides push notifications for zmNinja as well as machine learning powered object/face-detection. Please see `Event Notification Server Documentation <https://zmeventnotification.readthedocs.io/en/latest/index.html>`__ for more details (Note that the machine learning components are optional, and are developed in Python3)

Finally, there are also a number of ZoneMinder perl modules included. These are used by the scripts above, but can also be used by your own or 3rd party scripts. Full documentation for most modules is available in ‘pod’ form via ‘perldoc’ but the general purpose of each module is as follows.

**ZoneMinder.pm**
  This is a general ZoneMinder container module. It includes the Base.pm, Config.pm, Logger.pm, General.pm, Database.pm and Memory.pm modules. It also exports all of their symbols by default. If you use the other modules directly you have to request which symbol tags to import.
**ZoneMinder/Base.pm**
  This is the base ZoneMinder perl module. It contains only simple data such as version information. It is included by all other ZoneMinder perl modules
**ZoneMinder/Config.pm**
  This module imports the ZoneMinder configuration from the configuration files and the database.
**ZoneMinder/Logger.pm**
  This module contains the defined Debug and Error functions etc, that are used by scripts to produce diagnostic information in a standard format.
**ZoneMinder/Database.pm**
  This module contains the database connection and access functions.
**ZoneMinder/Event.pm**
  This module contains functions to load, manipulate, delete, copy, move events.
**ZoneMinder/Filter.pm**
  This module contains functions to load, execute etc filters.
**ZoneMinder/Memory.pm**
  This module contains standard shared memory access functions. These can be used to access the current state of monitors etc as well as issuing commands to the monitors to switch things on and off. This module effectively provides a ZoneMinder API.
**ZoneMinder/ConfigData.pm**
  This module is a specialised module that contains the definition, and other information, about the various configuration options. It is not intended for use by 3rd parties.
**ZoneMinder/Control/\*.pm**
  These modules contain implementations of the various PTZ protocols.
**ZoneMinder/Trigger/\*.pm**
  These modules contain definitions of trigger channels and connections used by the zmtrigger.pl script. Although they can be used ‘as is’, they are really intended as examples that can be customised or specialised for different interfaces. Contributed modules for new channels or connections will be welcomed and included in future versions of ZoneMinder.
