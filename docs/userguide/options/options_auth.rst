Options - Authentication
------------------------

.. image:: images/Options_Auth.png

This tab controls how users log in to ZoneMinder. Users and their permissions are managed on the :doc:`Users <options_users>` and :doc:`Roles <options_roles>` tabs.

OPT_USE_AUTH - ZoneMinder can run in two modes. The default mode enables user accounts with varying sets of permissions. Users must login or authenticate to access ZoneMinder and are limited by their defined permissions. The other is an entirely unauthenticated mode where anyone who can reach ZoneMinder, including any web page opened in a browser on the same network, can perform all tasks. Only turn this off where access to the web server is limited in other ways. New installs start with this on and ask on their first page whether to keep it; an upgrade keeps the value the install had. Authenticated mode alone should not be relied on for securing Internet connected ZoneMinder.

PASSWORD_MIN_LENGTH - A password set from now on, on the user page, through the API or at login, must have at least this many characters (default 8). Existing passwords keep working. Length does more for a password than rules about character classes, which lead people to predictable variations, so there is no setting for those. 0 turns the check off; the password ``admin`` is refused whatever this says.

AUTH_TYPE - ``builtin`` (the default): ZoneMinder shows its own login page and checks passwords. ``remote``: the web server authenticates the user, for example with HTTP basic authentication, and ZoneMinder uses the user name it passes on. That user must exist in ZoneMinder.

CASE_INSENSITIVE_USERNAMES - This option makes usernames case insensitive when authenticating.

AUTH_RELAY - How login details are passed from the web pages to the streaming processes. ``hashed`` (the default) sends a time limited hash that does not contain the user name or password. ``plain`` sends the user name and password themselves, keeps the password in the session and puts it in URLs; it is deprecated. ``none`` passes nothing. A multi-server installation must use ``hashed``.

AUTH_HASH_SECRET - A random secret used to make authentication hashes and API tokens. It must be at least 32 characters long and must not be the shipped default.

AUTH_HASH_IPS - Includes the client's IP address in the authentication hash, so the hash only works from that address. If the address changes, as it often does on mobile networks, logins fail. Off by default.

AUTH_TRUSTED_PROXIES - A comma or space separated list of the exact IP addresses of reverse proxies in front of ZoneMinder, for example ``127.0.0.1``. The X-Forwarded-For header is only used to determine the client address bound into the hash by ``AUTH_HASH_IPS`` when the request comes directly from one of these addresses, and is then read from the right, skipping listed proxies, so values a client adds itself are ignored. When empty (the default) the header is ignored and the connecting address is used. If you enable ``AUTH_HASH_IPS`` behind a reverse proxy, list the proxy here, otherwise every client appears to come from the proxy's address.

AUTH_HASH_TTL - How many hours an authentication hash is valid (default 2, and values below 1 count as 2). It is also how long an API access token lasts. A new hash is generated at half this time.

AUTH_HASH_LOGINS - Lets a request that carries a valid ``auth`` parameter log in without the login page, for example from another application that generates the hash itself. AUTH_RELAY must be ``hashed``. Set your own AUTH_HASH_SECRET if you use this.

OPT_USE_LEGACY_API_AUTH - Keeps the older API authentication working alongside tokens: the API login also returns an authentication hash, and API requests may pass ``user`` and ``pass``. Turn it off once none of your apps need the old method.

OPT_USE_REMEMBER_ME - Controls the "remember me" box on the login page. ``None`` (the default) shows no box, and sessions last as long as COOKIE_LIFETIME. ``Yes`` shows the box ticked. ``No`` shows it unticked. If a user leaves it unticked, the session ends when the browser closes.

OPT_USE_GOOG_RECAPTCHA - Adds a Google reCAPTCHA check to the login page (off by default). The login page then contacts Google's servers, and clients that log in through the web page may stop working. API token logins are not affected. You also need to set the two keys below.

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

OPT_GOOG_RECAPTCHA_SITEKEY - The site key Google gives you for reCAPTCHA.

OPT_GOOG_RECAPTCHA_SECRETKEY - The secret key Google gives you for reCAPTCHA.

USER_SELF_EDIT - Lets users without System Edit permission change their own password, language and home view (off by default).

.. note:: For zmNinja with authentication, turn on ``AUTH_HASH_LOGINS`` and ``OPT_USE_API`` (System tab), set ``AUTH_RELAY`` to hashed, leave ``AUTH_HASH_IPS`` off and set an ``AUTH_HASH_SECRET``.
