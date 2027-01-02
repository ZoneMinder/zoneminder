Logging
=======

.. note::
  Understanding how logging works in ZoneMinder is key to being able to isolate/pinpoint issues well. Please refer to :doc:`/userguide/options/options_logging` to read about how to customize logging.

Most components of ZoneMinder can emit informational, warning, error, debug and audit messages in a standard format. These messages can be logged in one or more locations: files, the database, syslog, the terminal and, for the web interface, the web server's error log. You choose a level for each in ``Options->Logging``. By default messages are logged in <component name>.log files (for example ``zmc_m1.log``, ``zmfilter_1.log`` or ``web_php.log``) which are placed in the directory defined by the ``ZM_PATH_LOGS`` configuration variable. This is initially defined as ``/var/log/zm`` (on debian based systems) though it can be overridden to a custom path (the path is usually defined in ``/etc/zm/conf.d/01-system-paths.conf``, but to override it, you should create your own config file, not overwrite this file). So for example, the ``zmdc.pl`` script will output messages to ``/var/log/zm/zmdc.log``, an example of these messages is::

  10/24/2019 08:01:19.291513 zmdc[6414].INF [ZMServer:408] [Starting pending process, zmc -m 2]
  10/24/2019 08:01:19.296575 zmdc[6414].INF [ZMServer:408] ['zmc -m 2' starting at 19/10/24 08:01:19, pid = 15740]
  10/24/2019 08:01:19.296927 zmdc[15740].INF [ZMServer:408] ['zmc -m 2' started at 19/10/24 08:01:19]

where the first part refers to the date and time of the entry, the next section is the name (or an abbreviated version) of the script, followed by the process id in square brackets, a severity code and the debug text. The codes are INF (information), WAR (warning), ERR (error), FAT (fatal), PNC (panic), DB1 to DB9 (debug levels) and AUD (audit). Audit messages record actions taken in the web interface, such as logging out or changing a monitor, user or run state. If you change the location of the log directory, ensure it refers to an existing directory which the web user has permissions to write to. Also ensure that no logs are present in that directory the web user does not have permission to open. This can happen if you run commands or scripts as the root user for testing at some point. If this occurs then subsequent non-privileged runs will fails due to being unable to open the log files.

As well as specific script logging above, warning and error messages are by default also logged via the system syslog service, and informational messages too if you set ``LOG_LEVEL_SYSLOG`` to Info. This is a standard component on Linux systems and allows logging of all sorts of messages in a standard way and using a standard format. On most systems, unless otherwise configured, messages produced by ZoneMinder will go to the ``/var/log/messages`` or ``/var/log/syslog`` file. On some distributions they may end up in another file, but usually still in /var/log. Messages in this file are similar to those in the script log files but differ slightly. For example the above event in the system log file looks like::
 
  Jan  3 13:46:00 shuttle52 zmpkg[11148]: INF [Command: start]

where you can see that the date is formatted differently (and only to 1 second precision) and there is an additional field for the hostname (as syslog can operate over a network). As well as ZoneMinder entries in this file you may also see entries from various other system components. You should ensure that your syslogd daemon is running for syslog messages to be correctly handled.


The Log view
------------
When database logging is on, the navigation bar has a :guilabel:`Log` link for users with System view permission. Its colour shows the state of recent warnings and errors, as set by the ``LOG_CHECK_PERIOD``, ``LOG_ALERT_*`` and ``LOG_ALARM_*`` options.

The view lists the entries in the database. You can filter them by :guilabel:`Component`, :guilabel:`Monitor`, :guilabel:`Level`, start and end date and time, and in a multi-server setup by :guilabel:`Server`. You can also search and export them. Users with System edit permission can delete entries: :guilabel:`Clear Logs` removes the selected rows, :guilabel:`Clear Filtered Logs` removes everything matching the filters, and :guilabel:`Clear ALL Logs` empties the log.

Old entries are pruned according to ``LOG_DATABASE_LIMIT`` (7 days by default). Audit entries have their own limit, ``LOG_AUDIT_DATABASE_LIMIT`` (1 year by default).


Quick Guide: Enable Debug Logs for a Specific Monitor
--------------------------------------------------------------

If a monitor is failing (for example Monitor 5), enabling debug logs for that monitor usually provides
the most useful detail without enabling debug for everything.

1. Go to ``Options -> Logging`` in the ZoneMinder web UI
2. Enable ``LOG_DEBUG``
3. Set ``LOG_DEBUG_TARGET`` to the monitor capture process name, e.g. ``_zmc_m5``
4. Set ``LOG_DEBUG_LEVEL`` to ``9``
5. Leave ``LOG_DEBUG_FILE`` empty (recommended; produces separate per-component log files)
6. Click **Save**
7. Restart ZoneMinder so the changes take effect:

::

  sudo systemctl restart zoneminder

After restarting, look in your ZoneMinder log directory for a file like ``zmc_m5.log``.

Notes:

* Debug logging is verbose. Disable it when finished.
* Multiple targets can be specified separated by ``|`` (example: ``_zmc_m5|_zmc_m11``).


Other Notes
-------------
A number of users have asked how to suppress or redirect ZoneMinder messages that are written to this file. This most often occurs due to not wanting other system messages to be overwhelmed and obscured by the ZoneMinder produced ones (which can be quite frequent by default). In order to control syslog messages you need to locate and edit the syslog.conf file on your system. This will often be in the /etc directory. This file allows configuration of syslog so that certain classes and categories of messages are routed to different files or highlighted to a console, or just ignored. Full details of the format of this file is outside the scope of this document (typing ‘man syslog.conf’ will give you more information) but the most often requested changes are easy to implement.

The syslog service uses the concept of priorities and facilities where the former refers to the importance of the message and the latter refers to that part of the system from which it originated. Standard priorities include ‘info’, ‘warning’, ‘err’ and ‘debug’ and ZoneMinder uses these priorities when generating the corresponding class of message. Standard facilities include ‘mail’, ‘cron’ and ‘security’ etc but as well this, there are eight ‘local’ facilities that can be used by machine specific message generators. ZoneMinder produces it’s messages via the ‘local1’ facility.

So armed with the knowledge of the priority and facility of a message, the syslog.conf file can be amended to handle messages however you like.

So to ensure that all ZoneMinder messages go to a specific log file you can add the following line near the top of your syslog.conf file:

::

  # Save ZoneMinder messages to zm.log
  local1.*                        /var/log/zm/zm.log

which will ensure that all messages produced with the local1 facility are routed to fhe /var/log/zm/zm.log file. However this does not necessarily prevent them also going into the standard system log. To do this you will need to modify the line that determines which messages are logged to this file. This may look something like:

::

  # Log anything (except mail) of level info or higher.
  # Don't log private authentication messages!
  *.info;mail.none;news.none;authpriv.none;cron.none      /var/log/messages

by default. To remove ZoneMinder messages altogether from this file you can modify this line to look like:

::

  *.info;local1.!*;mail.none;news.none;authpriv.none;cron.none     /var/log/messages

which instructs syslog to ignore any messages from the local1 facility. If however you still want warnings and errors to occur in the system log file, you could change it to:

::


  *.info;local1.!*;local1.warning;mail.none;news.none;authpriv.none;cron.none     /var/log/messages

which follows the ignore instruction with a further one to indicate that any messages with a facility of local1 and a priority of warning or above should still go into the file.

These recipes are just examples of how you can modify the logging to suit your system, there are a lot of other modifications you could make. If you do make any changes to syslog.conf you should ensure you restart the syslogd process or send it a HUP signal to force it to reread its configuration file otherwise your changes will be ignored.

The discussion of logging above began by describing how scripts produce error and debug messages. The binaries work in much the same way and use the same options. Debug messages go to whichever destinations have their level set to Debug, which by default is the log files. Scripts currently only have one level of debug so this will cause any and all debug messages to be generated. Binaries work slightly differently and have several levels of debug.

The simplest way of collecting debug output is to click on the Options link from the main ZoneMinder console view and then go to the Logging tab. There you will find a number of debug options. The first thing you should do is ensure that the LOG_DEBUG setting is switched on. This enables debug generally. The next thing you need to do is select the debug target, level and destination file using the relevant options. Click on the ‘?’ by each option for more information about valid settings. You will need to restart ZoneMinder as a whole or at least the component in question for logging to take effect. When you have finished debugging you should ensure you switch debug off by unchecking the LOG_DEBUG option and restarting ZoneMinder. You can leave the other options as you like as they are ignored if the master debug option is off.

Once you have debug being logged you can modify the level by sending USR1 and USR2 signals to the relevant binary (or binaries) to increase or decrease the level of debug being emitted with immediate effect. This modification will not persist if the binary gets restarted however.

If you wish to run a binary directly from the command line to test specific functionality or scenarios, you can set the LOG_LEVEL and LOG_FILE environment variables to set the level and log file of the debug you wish to see, and the LOG_PRINT environment variable to 1 to output the debug directly to your terminal. LOG_LEVEL_FILE, LOG_LEVEL_SYSLOG, LOG_LEVEL_DATABASE and LOG_LEVEL_TERM set the level of one destination. Adding a component name to the variable, for example ``LOG_LEVEL_zmc_m1``, limits it to that component. The per-destination variables do not raise the overall level, so to get debug output you also need LOG_LEVEL above Info. For binaries, a LOG_LEVEL above Info only takes effect while LOG_DEBUG is on.

All ZoneMinder logs can now be rotated by logrotate. A sample logrotate config file is shown below:

::

  /var/log/zm/*.log {
      missingok
      notifempty
      sharedscripts
      postrotate
          /usr/local/bin/zmpkg.pl logrot 2> /dev/null > /dev/null || true
      endscript
  }


