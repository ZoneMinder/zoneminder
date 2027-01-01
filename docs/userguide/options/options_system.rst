Options - System
----------------
This screen allows the admin to configure various core operations of the system. Login and password settings are on the :doc:`Authentication tab <options_auth>`, and the default language and skin are on the :doc:`Display tab <options_web>`.

A partial screenshot is shown below:

.. image:: images/Options_System.png

RTSP2WEB_PATH - The URL of your RTSP2Web server, including any user name and password, for example ``http://user:password@127.0.0.1:8083``. Set this to use RTSP2Web for live view.

GO2RTC_PATH - The URL of your Go2RTC server, for example ``http://localhost:1984``. The ``/api`` ending is optional. A user name and password in the URL are not passed on to browsers. See :doc:`/installationguide/go2rtc`.

JANUS_SECRET - The ``admin_key`` of the Janus streaming plugin (``janus.plugin.streaming``).

JANUS_PATH - Host, port and path of your Janus server. If left empty, ``127.0.0.1:8088/janus`` is used.

ENABLE_CSRF_MAGIC - CSRF stands for Cross-Site Request Forgery which, under specific circumstances, can allow an attacker to perform any task your ZoneMinder user account has permission to perform. To accomplish this, the attacker must write a very specific web page and get you to navigate to it, while you are logged into the ZoneMinder web console at the same time. Enabling ZM_ENABLE_CSRF_MAGIC will help mitigate these kinds of attacks. It is on by default.

OPT_USE_API - Turns the ZoneMinder API on or off (on by default). Mobile apps such as zmNinja and zmNg need it.

TIMEZONE - The timezone that PHP should use. This should be set equal to the system timezone of the MySQL server.

OPT_USE_EVENTNOTIFICATION - zmeventnotification is a 3rd party event notification server that is used to get notifications for alarms detected by ZoneMinder in real time. zmNinja requires this server for push notifications to mobile phones. This option only enables the server if it is already installed. Please visit the `Event Notification Server project site <https://github.com/pliablepixels/zmeventserver>`__ for installation instructions.

OPT_USE_GEOLOCATION - Turns on location features (off by default): Latitude and Longitude on monitors, the Map view and the map on events.

OPT_GEOLOCATION_TILE_PROVIDER - The URL template of the map tile server used to draw the maps.

OPT_GEOLOCATION_ACCESS_TOKEN - The access token for the map tile server, if it needs one.

SYSTEM_SHUTDOWN - this option puts a poweroff icon in the header of the ZM UI for users with System privilege access. This icon will allow the user to shutdown the full system via the ZM UI. The system will need to have sudo installed and the following added to /etc/sudoers:

:: 
  
  www-data ALL=NOPASSWD: /sbin/shutdown

to perform the shutdown or reboot

FILTER_RELOAD_DELAY - ZoneMinder allows you to save filters to the database which allow events that match certain criteria to be emailed, deleted or uploaded to a remote machine etc. The zmfilter daemon loads these and does the actual operation. This option determines how often in seconds the filters are reloaded from the database to get the latest versions or new filters. If you don't change filters very often this value can be set to a large value. As of 1.34.0 filters should be automatically reloaded when saving a filter so this setting should have little effect.

MAX_RESTART_DELAY - The zmdc (zm daemon control) process controls when processeses are started or stopped and will attempt to restart any that fail. If a daemon fails frequently then a delay is introduced between each restart attempt. If the daemon stills fails then this delay is increased to prevent extra load being placed on the system by continual restarts. This option controls what this maximum delay is.

STATS_UPDATE_INTERVAL - The zmstats daemon performs various db queries related to collecting system statistics that may take a long time in the background. This option decides how often this update is scheduled.

FILTER_LOCK_TIMEOUT - Filters with Lock Rows set claim each event before working on it, so that two filters do not act on the same event at the same time. A filter that is killed part way through cannot release its claims, so claims also expire. This is how long, in seconds, a filter may hold an event before other filters may take it. It needs to be comfortably longer than the slowest thing a filter does to a single event, such as generating a video or uploading a large event.

WATCH_CHECK_INTERVAL - The zmwatch daemon checks the image capture performance of the capture daemons to ensure that they have not locked up (rarely a sync error may occur which blocks indefinitely). This option determines how often the daemons are checked.

WATCH_MAX_DELAY - The zmwatch daemon checks the image capture performance of the capture daemons to ensure that they have not locked up (rarely a sync error may occur which blocks indefinitely). This option determines the maximum delay to allow since the last captured frame. The daemon will be restarted if it has not captured any images after this period though the actual restart may take slightly longer in conjunction with the check interval value above.  Please note that some cameras can take up to 30 seconds to get a valid image, so this setting should be larger than that.

RUN_AUDIT - The zmaudit daemon exists to check that the saved information in the database and on the filesystem match and are consistent with each other. If an error occurs it may be that database records are deleted but files remain. In this case, and similar, zmaudit will remove redundant information to synchronise the two data stores. This option controls whether zmaudit is run in the background and performs these checks and fixes continuously. It is recommended you keep this **OFF** in most systems and run it manually if needed after a system crash.

AUDIT_CHECK_INTERVAL - The zmaudit daemon exists to check that the saved information in the database and on the filesystem match and are consistent with each other. If an error occurs it may be that database records are deleted but files remain. In this case, and similar, zmaudit will remove redundant information to synchronise the two data stores. The default check interval of 900 seconds (15 minutes) is fine for most systems however if you have a very large number of events the process of scanning the database and filesystem may take a long time and impact performance. In this case you may prefer to make this interval much larger to reduce the impact on your system. This option determines how often these checks are performed.

AUDIT_MIN_AGE - The zmaudit daemon exists to check that the saved information in the database and on the filesystem match and are consistent with each other. Event files or db records that are younger than this setting will not be deleted and a warning will be given

ALLOWED_COMMANDS - Limits which programs may be run by filter execute commands and scheduled tasks. Give a comma separated list of the programs, written exactly as the command calls them. With a list in place, only the first word of a command is matched against it, and the command may not contain ``;``, ``|``, ``&``, backticks, ``$( )``, ``<( )``, ``>( )`` or line breaks. Empty (the default) means no restriction.

OPT_CONTROL - ZoneMinder includes limited support for controllable cameras. A number of sample protocols are included and others can easily be added. If you wish to control your cameras via ZoneMinder then select this option (on by default) otherwise if you only have static cameras or use other control methods then leave this option off. Turning it on adds the :doc:`Control tab <options_control>`.

OPT_TRIGGERS - ZoneMinder can interact with external systems which prompt or cancel alarms. This is done via the zmtrigger.pl script. This option indicates whether you want to use these external triggers. Most people will say no here.

CHECK_FOR_UPDATES - ZoneMinder can check with the zoneminder.com website to find the most recent release (on by default). These checks are infrequent. Switch this off if you do not want them or the server has no internet access. A proxy for the check is set on the :doc:`Versions tab <options_versions>`.

CSP_REPORT_URI - A URL to which browsers send reports when the page's content security policy blocks a script. Leave empty if you do not collect these reports.

SHM_KEY - ZoneMinder uses shared memory to speed up communication between modules. To identify the right area to use shared memory keys are used. This option controls what the base key is, each monitor will have it's Id or'ed with this to get the actual key used. You will not normally need to change this value unless it clashes with another instance of ZoneMinder on the same machine. Only the first four hex digits are used, the lower four will be masked out and ignored.

COOKIE_LIFETIME - This will affect how long a session will be valid for since the last request. Keeping this short helps prevent session hijacking. Keeping it long allows you to stay logged in longer without refreshing the view. We recommend you keep this to the default of ``3600`` if you are not sure.

Alarm server
~~~~~~~~~~~~

The alarm server receives alarm messages from NETSurveillance cameras that have an "Alarm Server" feature, and acts on their human detection alarms. It needs the Python package ``pyzm`` and a file ``/etc/zm/secrets.ini`` that sets ``ZM_API_PORTAL``, ``ZM_PORTAL`` and ``ZM_USER``. It only accepts alarms from addresses that belong to a monitor: the address in the monitor's source path, or one given as ``monitor_<id> = address`` in an ``[alarmserver]`` section of ``secrets.ini``.

OPT_USE_ALARMSERVER - Runs the alarm server with ZoneMinder (off by default).

OPT_ALS_LOGENTRY - Writes a log entry for each human detection alarm received.

OPT_ALS_ALARM - Forces an alarm on the monitor for 60 seconds.

OPT_ALS_TRIGGEREVENT - Triggers a 60 second event through zmtrigger, so OPT_TRIGGERS must be on. It is ignored when OPT_ALS_ALARM is on.

OPT_ALS_PORT - The port the alarm server listens on (15002 by default).
