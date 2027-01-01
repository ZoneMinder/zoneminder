Options - System
----------------
This screen allows the admin to configure various core operations of the system. 

A partial screenshot is shown below:

.. image:: images/Options_System.png

SKIN_DEFAULT - ZoneMinder allows the use of many different web interfaces. This option allows you to set the default skin used by the website. Users can change their skin later, this merely sets the default.

CSS_DEFAULT - ZoneMinder allows the use of many different web interfaces, and some skins allow the use of different set of CSS files to control the appearance. This option allows you to set the default set of css files used by the website. Users can change their css later, this merely sets the default.

LANG_DEFAULT - ZoneMinder allows the web interface to use languages other than English if the appropriate language file has been created and is present. This option allows you to change the default language that is used from the shipped language, British English, to another language.

OPT_USE_AUTH - ZoneMinder can run in two modes. The default mode enables user accounts with varying sets of permissions. Users must login or authenticate to access ZoneMinder and are limited by their defined permissions. The other is an entirely unauthenticated mode where anyone who can reach ZoneMinder, including any web page opened in a browser on the same network, can perform all tasks. Only turn this off where access to the web server is limited in other ways. New installs start with this on and ask on their first page whether to keep it; an upgrade keeps the value the install had. Authenticated mode alone should not be relied up for securing Internet connected ZoneMinder.

PASSWORD_MIN_LENGTH - A password set from now on, on the user page, through the API or at login, must have at least this many characters (default 8). Existing passwords keep working. Length does more for a password than rules about character classes, which lead people to predictable variations, so there is no setting for those. 0 turns the check off; the password ``admin`` is refused whatever this says.

AUTH_TYPE - ZoneMinder can use two methods to authenticate users when running in authenticated mode. The first is a builtin method where ZoneMinder provides facilities for users to log in and maintains track of their identity. The second method allows interworking with other methods such as http basic authentication which passes an independently authenticated 'remote' user via http. In this case ZoneMinder would use the supplied user without additional authentication provided such a user is configured in ZoneMinder.

CASE_INSENSITIVE_USERNAMES - This option makes usernames case insensitive when authenticating.

AUTH_RELAY - When ZoneMinder is running in authenticated mode it can pass user details between the web pages and the back end processes. There are two methods for doing this. This first is to use a time limited hashed string which contains no direct username or password details, the second method is to pass the username and passwords around in plaintext. This method is not recommend except where you do not have the md5 libraries available on your system or you have a completely isolated system with no external access. You can also switch off authentication relaying if your system is isolated in other ways.

AUTH_HASH_SECRET - When ZoneMinder is running in hashed authenticated mode it is necessary to generate hashed strings containing encrypted sensitive information such as usernames and passwords. Although these strings are reasonably secure the addition of a random secret increases security substantially. Note that if you are using the new token based APIs, then this field is mandatory with ZM 1.34 and above.

AUTH_HASH_IPS - When ZoneMinder is running in hashed authenticated mode it can optionally include the requesting IP address in the resultant hash. This adds an extra level of security as only requests from that address may use that authentication key. However in some circumstances, such as access over mobile networks, the requesting address can change for each request which will cause most requests to fail. This option allows you to control whether IP addresses are included in the authentication hash on your system. If you experience intermittent problems with authentication, switching this option off may help. It is recommended you keep this off if you use mobile apps like zmNinja over mobile carrier networks - several APNs change the IP very frequently which may result in authentication failures.

AUTH_TRUSTED_PROXIES - A comma or space separated list of the exact IP addresses of reverse proxies in front of ZoneMinder, for example ``127.0.0.1``. The X-Forwarded-For header is only used to determine the client address, as bound into the hash by ``AUTH_HASH_IPS``, when the request comes directly from one of these addresses, and is then read from the right, skipping listed proxies, so values a client adds itself are ignored. When empty (the default) the header is ignored and the connecting address is used. If you enable ``AUTH_HASH_IPS`` behind a reverse proxy, list the proxy here, otherwise every client appears to come from the proxy's address. The same address is what ``AUTH_THROTTLE`` counts failed logins by.

AUTH_THROTTLE - Delays repeated failed password logins in the web interface, the API and zms. It is off by default. After 5 failures for one user name from one address, or 20 for any names from one address, password logins from there are refused for a while, the right password included. The first delay is 30 seconds and it doubles with each further failure, up to 15 minutes. The count starts again after 5 minutes with no failure and no delay running, and a correct login clears it for that name. An IPv6 client is counted by its /64 network, so a whole LAN on IPv6 usually counts as one client, and the log line of a counted failure says so. Token and auth hash logins and the RTSP server are not counted. Logins already running when the limit is reached are still checked, so a burst gets as many guesses as the web server runs at once before the delay starts.

A refused login is told ``Too many logins, try again later`` on the login page, and the API answers ``429`` with ``Retry-After``. The log has the wait: ``Login for user "x" from 192.0.2.1 refused for 30 more seconds: too many failed logins``. Behind a reverse proxy, list the proxy in ``AUTH_TRUSTED_PROXIES`` first, otherwise all its clients count as one address and wrong logins by one of them refuse the others. After changing a password, close open tabs and update the password saved in clients: their retries with the old one count as failures and delay the new one, and 20 or more of them at once refuse every login from that address. With ``AUTH_RELAY`` set to plain, stream addresses carry the password, so a delay also refuses new streams of users who are already logged in; hashed relay is not affected. To get back in at once, set ``ZM_AUTH_THROTTLE=0`` in a ``.conf`` file under ``/etc/zm/conf.d`` or empty the ``Auth_Failures`` table: ``mysql -u zmuser -p zm -e "DELETE FROM Auth_Failures"``.

Behind a reverse proxy (nginx, Apache, Traefik and the like in front of ZoneMinder), set it up in this order before turning ``AUTH_THROTTLE`` on:

1. Have the proxy send the client address, for nginx ``proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;``.
2. Put the address the proxy connects from in ``AUTH_TRUSTED_PROXIES``: ``127.0.0.1`` for a proxy on the same machine, otherwise its address as ZoneMinder's web server sees it.
3. Turn ``AUTH_THROTTLE`` on and check it: log in with a wrong password once, through the proxy, and read the log. The failure writes ``Failed login counted for address ...``, and that address must be your own, not the proxy's. While the proxy sends the header but is not listed, the line adds ``The request has an X-Forwarded-For header and ... is not in ZM_AUTH_TRUSTED_PROXIES``, and so does a refused login. If the address is a gateway or router and nothing sends the header (source NAT), every client behind it counts as one: keep client addresses on that path or leave ``AUTH_THROTTLE`` off. Only exact addresses can be listed. Where the proxy's address changes, as with some container networks, give it a fixed address or leave ``AUTH_THROTTLE`` off, or strangers' wrong logins will refuse your own.

AUTH_HASH_TTL - Time in hours before ZM auth will expire. It is also how long an API access token lasts. The default has traditionally been 2 hours. A new hash will automatically be regenerated at half this value.

AUTH_HASH_LOGINS - The normal process for logging into ZoneMinder is via the login screen with username and password. In some circumstances it may be desirable to allow access directly to one or more pages, for instance from a third party application. If this option is enabled then adding an 'auth' parameter to any request will include a shortcut login bypassing the login screen, if not already logged in. As authentication hashes are time and, optionally, IP limited, this can allow short-term access to ZoneMinder screens from other web pages etc. In order to use this, the calling application will have to generate the authentication hash itself and ensure it is valid. If you use this option you should ensure that you have modified the ZM_AUTH_HASH_SECRET to something unique to your system.

ENABLE_CSRF_MAGIC - CSRF stands for Cross-Site Request Forgery which, under specific circumstances, can allow an attacker to perform any task your ZoneMinder user account has permission to perform. To accomplish this, the attacker must write a very specific web page and get you to navigate to it, while you are logged into the ZoneMinder web console at the same time. Enabling ZM_ENABLE_CSRF_MAGIC will help mitigate these kinds of attacks. If you are using zmNinja and face access issues, you might try turning this off.

OPT_USE_API - A global setting to enable/disable ZoneMinder APIs. If you are using mobile apps like zmNinja, this needs to be enabled

TIMEZONE - The timezone that PHP should use. This should be set equal to the system timezone of the MySQL server.

.. note:: If you are using zmNinja along with authentication, please make sure ``AUTH_HASH_LOGINS`` is enabled, ``OPT_USE_API`` is enabled, ``AUTH_RELAY`` is set to hashed, ``AUTH_HASH_IPS`` is off and a valid ``AUTH_HASH_SECRET`` is specified.

OPT_USE_LEGACY_API_AUTH - Starting version 1.34.0, ZoneMinder uses a more secure Authentication mechanism using JWT tokens. Older versions used a less secure MD5 based auth hash. It is recommended you turn this off after you are sure you don't need it. If you are using a 3rd party app that relies on the older API auth mechanisms, you will have to update that app if you turn this off. Note that zmNinja 1.3.057 onwards supports the new token system.

OPT_USE_EVENTNOTIFICATION - zmeventnotification is a 3rd party event notification server that is used to get notifications for alarms detected by ZoneMinder in real time. zmNinja requires this server for push notifications to mobile phones. This option only enables the server if it is already installed. Please visit the `Event Notification Server project site <https://github.com/pliablepixels/zmeventserver>`__ for installation instructions.

OPT_USE_GOOG_RECAPTCHA - This option allows you to include a google reCaptcha validation at login. This means in addition to providing a valid username and password, you will also have to pass the reCaptcha test. Please note that enabling this option results in the zoneminder login page reaching out to google servers for captcha validation. Also please note that enabling this option may break 3rd party clients if they rely on web based logins (Note that zmNinja now uses the API based token method and will not be affected if reCAPTCHA is enabled). If you enable this, you also need to specify your site and secret key (please refer to context help in the ZoneMinder system screen).

.. note:: With reCAPTCHA on, the login page refuses every login when the reCAPTCHA check can't
   complete: a wrong site key, a browser that can't load the reCAPTCHA script, or a server that can't
   reach ``www.google.com``. To turn reCAPTCHA off without the web UI, on the ZoneMinder server either:

   * add a file to ``/etc/zm/conf.d``, for example ``99-no-recaptcha.conf``, containing
     ``ZM_OPT_USE_GOOG_RECAPTCHA=0``. Values in ``conf.d`` override the database, so the next page
     load shows the login page without reCAPTCHA. Once logged in, open Options > Authentication:
     the box still shows the stored setting (ticked). Untick it, save, then remove the file;
     otherwise reCAPTCHA returns when the file is removed. Or
   * change the stored setting in the database, with the database name and credentials from
     ``/etc/zm/zm.conf`` (``zm`` and ``zmuser`` by default):
     ``mysql -u zmuser -p zm -e "UPDATE Config SET Value='0' WHERE Name='ZM_OPT_USE_GOOG_RECAPTCHA'"``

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

OPT_CONTROL - ZoneMinder includes limited support for controllable cameras. A number of sample protocols are included and others can easily be added. If you wish to control your cameras via ZoneMinder then select this option otherwise if you only have static cameras or use other control methods then leave this option off.

OPT_TRIGGERS - ZoneMinder can interact with external systems which prompt or cancel alarms. This is done via the zmtrigger.pl script. This option indicates whether you want to use these external triggers. Most people will say no here.

CHECK_FOR_UPDATES - To save checking manually for each new version ZoneMinder can check with the zoneminder.com website to determine the most recent release. These checks are infrequent, about once per week, and no personal or system information is transmitted other than your current version number. If you do not wish these checks to take place or your ZoneMinder system has no internet access you can switch these check off with this configuration variable.

TELEMETRY_DATA - Enable collection of usage information of the local system and send it to the ZoneMinder development team. This data will be used to determine things like who and where our customers are, how big their systems are, the underlying hardware and operating system, etc. This is being done for the sole purpose of creating a better product for our target audience. This script is intended to be completely transparent to the end user, and can be disabled from the web console under Options. For more details on what information we collect, please refer to Zoneminder's privacy statement (available in the contextual help of TELEMETRY_DATA on your installation).

UPDATE_CHECK_PROXY - If you use a proxy to access the internet then ZoneMinder needs to know so it can access zoneminder.com to check for updates. If you do use a proxy enter the full proxy url here in the form of ``http://<proxy host>:<proxy port>/``.

SHM_KEY - ZoneMinder uses shared memory to speed up communication between modules. To identify the right area to use shared memory keys are used. This option controls what the base key is, each monitor will have it's Id or'ed with this to get the actual key used. You will not normally need to change this value unless it clashes with another instance of ZoneMinder on the same machine. Only the first four hex digits are used, the lower four will be masked out and ignored.

COOKIE_LIFETIME - This will affect how long a session will be valid for since the last request. Keeping this short helps prevent session hijacking. Keeping it long allows you to stay logged in longer without refreshing the view. We recommend you keep this to the default of ``3600`` if you are not sure.

