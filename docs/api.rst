
API
====

This document will provide an overview of ZoneMinder's API. 

Overview
^^^^^^^^

In an effort to further 'open up' ZoneMinder, an API was needed.  This will
allow quick integration with and development of ZoneMinder.

The API is built in CakePHP and lives under the ``/api`` directory.  It
provides a RESTful service and supports CRUD (create, retrieve, update, delete)
functions for monitors, events, frames, zones, configuration and most other
ZoneMinder records.

Every API call runs with the permissions of the user who authenticated it. This
page names the permission each call needs, using the names on the user and role
forms, for example ``Events: Edit``. A user who is limited to some monitors or
groups only sees and changes what belongs to those monitors. With
authentication turned off, every call is allowed.

API Wrappers
^^^^^^^^^^^^^
- pyzm is a python wrapper for the ZoneMinder APIs. It supports both the legacy and new token based API, as well as ZM logs/ZM shared memory support. See `its project site <https://github.com/pliablepixels/pyzm/>`__ for more details. Documentation is `here <https://pyzm.readthedocs.io/en/latest/>`__.

API evolution
^^^^^^^^^^^^^^^

The ZoneMinder API has evolved over time. Broadly speaking the iterations were as follows:

* Prior to version 1.29, there really was no API layer. Users had to use the same URLs that the web console used to 'mimic' operations, or use an XML skin
* Starting version 1.29, a v1.0 CakePHP based API was released which continues to evolve over time. From a security perspective, it still tied into ZM auth and required client cookies for many operations. Primarily, two authentication modes were offered: 

  * You use cookies to maintain session state (``ZMSESSID``)
  * You use an authentication hash to validate yourself, which included encoding personal information and time stamps which at times caused timing validation issues, especially for mobile consumers

* Starting version 1.34, ZoneMinder has introduced a new "token" based system which is based JWT. We have given it a '2.0' version ID. These tokens don't encode any personal data and can be statelessly passed around per request. It introduces concepts like access tokens, refresh tokens and per user level API revocation to manage security better. The internal components of ZoneMinder all support this new scheme now and if you are using the APIs we strongly recommend you migrate to 1.34 and use this new token system (as a side note, 1.34 also moves from MYSQL PASSWORD to Bcrypt for passwords, which is also a good reason why you should migrate).
* Note that as of 1.34, both versions of API access will work (tokens and the older auth hash mechanism), however we no longer use sessions by default.  You will have to add a ``stateful=1`` query parameter during login to tell ZM to set a COOKIE and store the required info in the session. This option is only available if ``OPT_USE_LEGACY_API_AUTH`` is set to ON.

.. note::
	For the rest of the document, we will specifically highlight v2.0 only features. If you don't see a special mention, assume it applies for both API versions.



Enabling API
^^^^^^^^^^^^^

ZoneMinder comes with APIs enabled. To check if APIs are enabled, visit ``Options->System``. If ``OPT_USE_API`` is enabled, your APIs are active. 
For v2.0 APIs, you have an additional option right below it:

 * ``OPT_USE_LEGACY_API_AUTH`` (in ``Options->Authentication``) which is enabled by default. When enabled, the `login.json` API (discussed later) will return both the old style (``auth=``) and new style (``token=``) credentials. The reason this is enabled by default is because any existing apps that use the API would break if they were not updated to use v2.0. (Note that zmNinja 1.3.057 and beyond will support tokens)

Enabling secret key
^^^^^^^^^^^^^^^^^^^

* Tokens and auth hashes are signed with the secret key in ``AUTH_HASH_SECRET`` (``Options->Authentication``). ZoneMinder generates one for you when it is installed or upgraded if you have not set your own.
* If you set your own, use at least 32 hard to guess characters that only you know. ZoneMinder refuses a shorter value, and token and auth hash logins fail while the key is empty, too short or still the shipped placeholder.


Getting an API key
^^^^^^^^^^^^^^^^^^^^^^^

To get an API key:

::

    curl -XPOST -d "user=yourusername&pass=yourpassword" https://yourserver/zm/api/host/login.json

An account whose password is ``admin`` gets ``401 Unauthorized`` with the message "This account uses the password admin, which ZoneMinder does not accept. Log in to the web interface to set a new one." ZoneMinder refuses that password for every account, because it is the one the admin account is created with. Log in to the web interface once to choose a new password, then use that one here.


If you want to use a stateful connection, so you don't have to pass auth credentials with each query, you can use the following:

::

    curl -XPOST -c cookies.txt -d "user=yourusername&pass=yourpassword&stateful=1" https://yourserver/zm/api/host/login.json

This returns a payload like this:

::

  {
      "version": "1.39.0",
      "apiversion": "2.0",
      "access_token": "eyJ0eXAiOiJK<deleted>HE",
      "access_token_expires": 7200,
      "refresh_token": "eyJ0eXAiOi<deleted>mPs",
      "refresh_token_expires": 86400,
      "credentials": "auth=05f3a50e8f7<deleted>063",
      "append_password": 0
  }

``credentials`` and ``append_password`` are only present if ``OPT_USE_LEGACY_API_AUTH`` is enabled. With authentication turned off, the reply holds only the two version fields.

To end a session, call ``logout``:

::

    curl -b cookies.txt https://yourserver/zm/api/host/logout.json


Using these keys with subsequent requests
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

Once you have the keys (a.k.a credentials (v1.0, v2.0) or token (v2.0)) you should now supply that key to subsequent API calls like this:

::

  # v1.0 or 2.0 based API access (auth= only works if AUTH_HASH_LOGINS is enabled)

  # RECOMMENDED: v2.0 token based 
    curl -XGET  https://yourserver/zm/api/monitors.json?token=<access_token>

  # or, for legacy mode:

  curl -XGET  https://yourserver/zm/api/monitors.json?auth=<hex digits from 'credentials'>

  # or, if you specified -c cookies.txt in the original login request

  curl -b cookies.txt -XGET   https://yourserver/zm/api/monitors.json


.. NOTE::

	If you are using an ``HTTP GET`` request, the token/auth needs to be passed as a query parameter in the URL. If you are using an ``HTTP POST`` (like when you use the API to modify a monitor, for example), you can choose to pass the token as a data payload instead. The API layer discards data payloads for ``HTTP GET``. Finally, If you don't pass keys, you could also use cookies (not recommended as a general approach).

Key lifetime (v1.0)
^^^^^^^^^^^^^^^^^^^^^

If you are using the old credentials mechanism present in v1.0, then the credentials will time out based on PHP session timeout (if you are using cookies), or the value of ``AUTH_HASH_TTL`` (if you are using ``auth=`` and have enabled ``AUTH_HASH_LOGINS``) which defaults to 2 hours.  Note that there is no way to look at the hash and decipher how much time is remaining. So it is your responsibility to record the time you got the hash and assume it was generated at the time you got it and re-login before that time expires.

Key lifetime (v2.0)
^^^^^^^^^^^^^^^^^^^^^^

In version 2.0, it is easy to know when a key will expire before you use it. The login reply gives ``access_token_expires`` and ``refresh_token_expires`` in seconds, and each token also carries its expiry time in the ``exp`` claim if you decode it (there are JWT decode libraries for every language you want). You should refresh the keys before the timeout occurs, or you will not be able to use the APIs. 

Understanding access/refresh tokens (v2.0)
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

If you are using V2.0, then you need to know how to use these tokens effectively:

* Access tokens are short lived. ZoneMinder issues access tokens that live for ``AUTH_HASH_TTL`` hours, 2 hours (7200 seconds) by default.
* Access tokens should be used for all subsequent API accesses. 
* Refresh tokens should ONLY be used to generate new access tokens. For example, if an access token lives for 2 hours, before it expires, invoke the ``login.json`` API above with the refresh token (as ``token=<refresh_token>``, with no user name or password) to get a new access token. ZoneMinder issues refresh tokens that live for 24 hours.
* To generate a new refresh token before 24 hours are up, you will need to pass your user login and password to ``login.json``

**To Summarize:**

* Pass your ``username`` and ``password`` to ``login.json`` only once in 24 hours to renew your tokens
* Pass your "refresh token" to ``login.json`` once in two hours (or whatever you have set the value of ``AUTH_HASH_TTL`` to) to renew your ``access token``
* Use your ``access token`` for all API invocations.

In fact, V2.0 will reject your request (if it is not to ``login.json``) if it comes with a refresh token instead of an access token to discourage usage of this token when it should not be used.

This minimizes the amount of sensitive data that is sent over the wire and the lifetime durations are made so that if they get compromised, you can regenerate or invalidate them (more on this later)

Understanding key security
^^^^^^^^^^^^^^^^^^^^^^^^^^^^

* Version 1.0 uses an MD5 hash to generate the credentials. The hash is computed over your secret key (if available), username, password and some time parameters (along with remote IP if enabled). This is not a secure/recommended hashing mechanism. If your auth hash is compromised, an attacker will be able to use your hash till it expires. To avoid this, you could disable the user in ZoneMinder. Furthermore, enabling remote IP (``ZM_AUTH_HASH_IPS``) requires that you issue future requests from the same IP that generated the auth hash. It does not apply to tokens. While this may be considered an additional layer for security, this can cause issues with mobile devices.

* Version 2.0 uses a different approach. The hash is a simple base64 encoded form of "claims", but signed with your secret key. Consider for example, the following access key:

::

  eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJpc3MiOiJab25lTWluZGVyIiwiaWF0IjoxNTU3OTQwNzUyLCJleHAiOjE1NTc5NDQzNTIsInVzZXIiOiJhZG1pbiIsInR5cGUiOiJhY2Nlc3MifQ.-5VOcpw3cFHiSTN5zfGDSrrPyVya1M8_2Anh5u6eNlI

If you were to use any `JWT token verifier <https://jwt.io>`__ it can easily decode that token and will show:

::

  {
  "iss": "ZoneMinder",
  "iat": 1557940752,
  "exp": 1557944352,
  "user": "admin",
  "type": "access"
  }
  Invalid Signature


Don't be surprised. JWT tokens, by default, are `not meant to be encrypted <https://softwareengineering.stackexchange.com/questions/280257/json-web-token-why-is-the-payload-public>`__. It is just an assertion of a claim. It states that the issuer of this token was ZoneMinder,
It was issued at (iat) Wednesday, 2019-05-15 17:19:12 UTC and will expire on (exp) Wednesday, 2019-05-15 18:19:12 UTC. This token claims to be owned by an admin and is an access token. If your token were to be stolen, this information is available to the person who stole it. Note that there are no sensitive details like passwords in this claim.

However, that person will **not** have your secret key as part of this token and therefore, will NOT be able to create a new JWT token to get, say, a refresh token. They will however, be able to use your access token to access resources just like the auth hash above, till the access token expires (2 hrs). To revoke this token, you don't need to disable the user. Go to ``Options->API`` and click "Revoke All Tokens", which invalidates the tokens of all users at once. To revoke one user's tokens, tick the box next to the user under "Revoke Token" and click "Update". Both need ``System: Edit``. Changing a user's password also revokes that user's tokens.

**Summarizing good practices:** 

* Use HTTPS, not HTTP
* If possible, use free services like `LetsEncrypt <https://letsencrypt.org>`__ instead of self-signed certificates (sometimes this is not possible)
* Keep your tokens as private as possible, and use them as recommended above
* If you believe your tokens are compromised, revoke them, but also check if your attacker has compromised more than you think (example, they may also have your username/password or access to your system via other exploits, in which case they can regenerate as many tokens/credentials as they want).


.. NOTE::
	Subsequent sections don't explicitly callout the key addition to APIs. We assume that you will append the correct keys as per our explanation above.


Examples 
^^^^^^^^^

(In all examples, replace 'server' with IP or hostname & port where ZoneMinder is running)

API Version
^^^^^^^^^^^
To retrieve the API version:

::

  curl http://server/zm/api/host/getVersion.json

Any logged in user may call it.


Filtering lists
^^^^^^^^^^^^^^^
Most list calls can be filtered on the fields of the records they return. Put
``Field:value`` after ``index`` in the path, one path segment per term:

::

  curl "http://server/zm/api/monitors/index/Type:Ffmpeg.json"

A term may carry an operator: ``=``, ``!=``, ``<>``, ``<``, ``<=``, ``>``,
``>=``, ``<=>``, ``IN``, ``LIKE``, ``NOT LIKE``, ``REGEXP``, ``NOT REGEXP``,
``RLIKE``, ``IS`` or ``IS NOT`` (the last two only with ``NULL``). Write it
between the field and the colon, and escape spaces:

::

  curl "http://server/zm/api/events/index/AlarmFrames%20>=:10.json"
  curl "http://server/zm/api/events/index/Cause%20LIKE:Motion.json"
  curl "http://server/zm/api/events/index/MonitorId%20IN:1,2.json"

``LIKE`` without a ``%`` matches anywhere in the field. A field or operator that
is not accepted gives ``400 Bad Request``.


Return a list of all monitors
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

::
  
	curl http://server/zm/api/monitors.json

The list holds the monitors you may view (``Monitors: View``). Deleted monitors
are left out. You can filter it with plain query string parameters, and sort it
on any monitor field with ``sort`` and ``direction`` (``asc`` or ``desc``):

::

  curl "http://server/zm/api/monitors.json?Capturing=Always&sort=Name&direction=desc"

``GroupId`` filters on group membership. Operators only work in the
``/monitors/index/...`` form described above.

It is worthwhile to note that starting ZM 1.32.3 and beyond, this API also returns a ``Monitor_Status`` object per monitor. It looks like this:

::

        "Monitor_Status": {
                "MonitorId": "2",
                "Status": "Connected",
                "CaptureFPS": "1.67",
                "AnalysisFPS": "1.67",
                "CaptureBandwidth": "52095",
                "UpdatedOn": "2026-01-15 10:12:01"
            }


If you don't see this in your API, you are running an older version of ZM. This gives you a very convenient way to check monitor status without calling the ``daemonCheck`` API described later.


Retrieve monitor 1
^^^^^^^^^^^^^^^^^^^

::
  
  	curl http://server/zm/api/monitors/1.json

Needs view permission on the monitor.

Users who cannot edit a monitor do not get its camera credentials, in this call
or anywhere else a monitor is returned. ``User``, ``Pass``, ``ONVIF_Username``,
``ONVIF_Password`` and ``ControlDevice`` come back empty, and the user name and
password are removed from the URLs in ``Host``, ``Path``, ``SecondPath``,
``ONVIF_URL`` and ``ControlAddress``. Such users cannot filter or sort on these
fields either.


Change State of Monitor 1
^^^^^^^^^^^^^^^^^^^^^^^^^^

This API changes monitor 1 to enable motion detection and recording on motion detection (similar to old Modect function)

::

  curl -XPOST http://server/zm/api/monitors/1.json -d "Monitor[Analysing]=Always&Monitor[Recording]=OnMotion"

Needs edit permission on the monitor. ZoneMinder restarts the capture process
after any monitor edit.

Get Daemon Status of Monitor 1
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

::

  	curl http://server/zm/api/monitors/daemonStatus/id:1/daemon:zmc.json

Needs view permission on the monitor. To start, stop or restart one of its
daemons you need edit permission. The path is monitor id, command, daemon:

::

  curl -XPOST http://server/zm/api/monitors/daemonControl/1/restart/zmc.json

The list of source types a monitor can have (any logged in user):

::

  curl http://server/zm/api/monitors/sourceTypes.json

Add a monitor
^^^^^^^^^^^^^^

This command will add a new http monitor. It needs the ``Monitors: Create``
permission or ``System: Edit``. ZoneMinder also adds a zone named ``All`` that
covers the whole picture and starts capturing. Setting ``EventStartCommand`` or
``EventEndCommand``, here or in an edit, needs ``System: Edit``.

::

  curl -XPOST http://server/zm/api/monitors.json -d "Monitor[Name]=Cliff-Burton\
  &Monitor[Type]=Remote\
  &Monitor[Capturing]=Always\
  &Monitor[Analysing]=Always\
  &Monitor[Recording]=Always\
  &Monitor[Protocol]=http\
  &Monitor[Method]=simple\
  &Monitor[Host]=usr:pass@192.168.11.20\
  &Monitor[Port]=80\
  &Monitor[Path]=/mjpg/video.mjpg\
  &Monitor[Width]=704\
  &Monitor[Height]=480\
  &Monitor[Colours]=4"

Edit monitor 1
^^^^^^^^^^^^^^^

This command will change the 'Name' field of Monitor 1 to 'test1'

::

  curl -XPUT http://server/zm/api/monitors/1.json -d "Monitor[Name]=test1"

Needs edit permission on the monitor. If you change ``Width`` or ``Height``, the
monitor's zones are rescaled as they are in the console.


Delete monitor 1
^^^^^^^^^^^^^^^^^

This command will delete Monitor 1 as the console does: capture stops and the
monitor is marked deleted. Its events are not deleted. Needs ``System: Edit``.

::

  curl -XDELETE http://server/zm/api/monitors/1.json


Arm/Disarm monitors
^^^^^^^^^^^^^^^^^^^^

This command will force an alarm on Monitor 1. ``on``, ``off`` and ``disable``
need edit permission on the monitor, ``status`` needs view permission. In a
multi-server setup, send these to the server that records the monitor.

::

  curl http://server/zm/api/monitors/alarm/id:1/command:on.json

An event that the alarm opens records "Forced Web" as its cause. If the alarm does
not start a new event, the event already recording keeps its own cause. To record
another cause, pass it as ``cause``.
ZoneMinder keeps letters, digits, spaces and plain punctuation (``_ . , : ; ! ? ( ) [ ] / + # @ % = -``),
drops anything else, and keeps the first 31 bytes:

::

  curl "http://server/zm/api/monitors/alarm/id:1/command:on.json?cause=Doorbell"

This command will cancel the forced alarm on Monitor 1:

::

  curl http://server/zm/api/monitors/alarm/id:1/command:off.json

This command will prevent alarms on Monitor 1 until you send ``command:off``.
``command:on`` also ends it, and forces an alarm:

::

  curl http://server/zm/api/monitors/alarm/id:1/command:disable.json

This command will report the status of the alarm  Monitor 1:

::

  curl http://server/zm/api/monitors/alarm/id:1/command:status.json


Return a list of all events
^^^^^^^^^^^^^^^^^^^^^^^^^^^^

::

  curl http://server/zm/api/events.json

Needs ``Events: View``.

Note that the events list can be quite large. Without ``page`` or ``limit`` this API
returns every matching event in one response. Add ``?limit=N`` and/or ``?page=N`` to
paginate; supplying either enables pagination and each page then returns a specific
set of entries, 20 by default and at most 100. The WEB_EVENTS_PER_PAGE option only
affects the web event list, not the API.

So the logic to iterate through all events should be something like this (pseudocode):
(unfortunately there is no way to get pageCount without getting the first page)

::

  data = http://server/zm/api/events.json?limit=100&page=1 # this returns the first page
  # The json object returned now has a property called data.pagination.pageCount
  count = data.pagination.pageCount;
  for (i=1; i<=count; i++)
  {
    data = http://server/zm/api/events.json?limit=100&page=i;
     doStuff(data);
  }


Retrieve event Id 1000
^^^^^^^^^^^^^^^^^^^^^^

::

  curl -XGET http://server/zm/api/events/1000.json

The reply includes the event's frames. Add ``?noframes=true`` to leave them out.
Needs ``Events: View``.


Edit event 1
^^^^^^^^^^^^^

This command will change the 'Name' field of Event 1 to 'Seek and Destroy'

::

  curl -XPUT http://server/zm/api/events/1.json -d "Event[Name]=Seek and Destroy"

Needs ``Events: Edit`` and access to the event's monitor.

Delete event 1
^^^^^^^^^^^^^^
This command will delete Event 1, and any Frames which depend on it.

::

  curl -XDELETE http://server/zm/api/events/1.json

Needs ``Events: Edit`` and access to the event's monitor. An archived event is
refused. Unarchive it first.

Create an event record
^^^^^^^^^^^^^^^^^^^^^^
This adds a database record only. It does not record any video. Needs
``Events: Edit`` and view permission on the monitor.

::

  curl -XPOST http://server/zm/api/events.json -d "Event[MonitorId]=1&Event[Name]=Test&Event[StartDateTime]=2026-01-15 10:00:00"


Archive events
^^^^^^^^^^^^^^
Archive or unarchive one event. Each call flips the current setting and returns
the new value in ``archived``:

::

  curl -XPOST http://server/zm/api/events/archive/1000.json

To set many events one way or the other, post their ids with ``archived=1`` or
``archived=0``:

::

  curl -XPOST http://server/zm/api/events/archiveBulk.json -d "ids[]=1000&ids[]=1001&archived=1"

The reply lists the ids that were set in ``changed`` and the rest in
``refused``. Archiving needs view permission on the event, unarchiving needs
edit permission.


Generate an event video
^^^^^^^^^^^^^^^^^^^^^^^
Make a video file of an event, like the Video page of an event in the console.
Needs view permission on the event, and ``OPT_FFMPEG`` must be on.

::

  curl -XPOST http://server/zm/api/events/video/1000.json -d "videoFormat=mp4&rate=100&scale=100"

* ``videoFormat``: one of the formats in ``FFMPEG_FORMATS``
* ``rate``: playback speed in percent, 100 is normal
* ``scale``: size in percent, or ``WIDTHxHEIGHT``
* ``transform``: optional, a transform understood by ``zmvideo.pl``
* ``overwrite``: optional, set to 1 to make the file again

The call returns when the file is ready, with the file's path on the server in
``video``. Pass that value as ``file`` to download it:

::

  curl -o event.mp4 "http://server/zm/index.php?view=view_video&eid=1000&file=<video>&token=<access_token>"


Return a list of events for a specific monitor Id =5
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
::

  curl -XGET http://server/zm/api/events/index/MonitorId:5.json


Note that the same pagination logic applies if the list is too long


Return a list of events for a specific monitor within a specific date/time range
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

::

  http://server/zm/api/events/index/MonitorId:5/StartDateTime >=:2015-05-15 18:43:56/EndDateTime <=:2015-05-16 18:43:56.json

``DateTime`` is an extra filter field that matches events that were running at
the time, so ``DateTime >=`` and ``DateTime <=`` also find events that only
partly fall in the range.


To try this in CuRL, you need to URL escape the spaces like so:

::

  curl -XGET  "http://server/zm/api/events/index/MonitorId:5/StartDateTime%20>=:2015-05-15%2018:43:56/EndDateTime%20<=:2015-05-16%2018:43:56.json"


Return a list of events for all monitors within a specified date/time range
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

::

  curl -XGET "http://server/zm/api/events/index/StartDateTime%20>=:2015-05-15%2018:43:56/EndDateTime%20<=:2015-05-16%2018:43:56.json"


Return event count based on times and conditions
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^

The API also supports a handy mechanism to return a count of events for a period of time.

This returns number of events per monitor that were recorded in the last one hour

::

  curl "http://server/zm/api/events/consoleEvents/1%20hour.json"

This returns number of events per monitor that were recorded in the last day where there were at least 10 frames that were alarms"

::

  curl "http://server/zm/api/events/consoleEvents/1%20day/AlarmFrames%20>=:%2010.json"




Return sorted events
^^^^^^^^^^^^^^^^^^^^^^

This returns a list of events within a time range and also sorts it by descending order. ``sort`` takes an event field and ``direction`` is ``asc`` or ``desc``. Without ``sort``, events come back oldest id first. ``limit`` and ``page`` must be positive whole numbers.

::

  curl -XGET "http://server/zm/api/events/index/StartDateTime%20>=:2015-05-15%2018:43:56/EndDateTime%20<=:2015-05-16%2018:43:56.json?sort=StartDateTime&direction=desc&page=1"


Filter events by tag or group
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
``Tags:name`` returns events with that tag, ``TagId:1,2`` events with any of
those tag ids, and ``GroupId:1`` events from the monitors in a group:

::

  curl "http://server/zm/api/events/index/Tags:person.json"
  curl "http://server/zm/api/events/index/GroupId:1.json"


Search events
^^^^^^^^^^^^^

``events/search`` takes the same field terms as the event list. A value that
starts with ``interval`` means "within this long ago". This returns events that
started in the last day (needs ``Events: View``):

::

  curl "http://server/zm/api/events/search/StartDateTime:interval%201%20DAY.json"


Configuration Apis
^^^^^^^^^^^^^^^^^^^

The APIs allow you to access all the configuration parameters of ZM that you typically set inside the web console.
Reading them needs ``System: View``. This returns the full list of configuration parameters:

::

  curl -XGET http://server/zm/api/configs.json


Each configuration parameter has an Id, Name, Value and other fields. Chances are you are likely only going to focus on these 3. Passwords and other secret values come back empty.

The edit function of the Configs API is a little quirky at the moment. Its format deviates from the usual edit flow of other APIs. This will be fixed, eventually. For now, to change the "Value" of ZM_X10_HOUSE_CODE from A to B (needs ``System: Edit``):

::

    curl -XPUT http://server/zm/api/configs/edit/ZM_X10_HOUSE_CODE.json  -d "Config[Value]=B"

Entries that are set in ``zm.conf``, or marked read only, cannot be changed.

To validate changes have been made:

::

    curl -XGET http://server/zm/api/configs/view/ZM_X10_HOUSE_CODE.json 

To read one entry by name (``viewByName``), or delete an entry that is not read only and not set in ``zm.conf`` (``System: Edit``):

::

    curl -XGET http://server/zm/api/configs/viewByName/ZM_X10_HOUSE_CODE.json
    curl -XDELETE http://server/zm/api/configs/delete/<name>.json

To list the configuration categories:

::

    curl -XGET http://server/zm/api/configs/categories.json

Run State Apis
^^^^^^^^^^^^^^^

ZM API can be used to start/stop/restart/list states of  ZM as well. Listing needs ``System: View``, changing needs ``System: Edit``.
Examples:

::

  curl -XGET  http://server/zm/api/states.json # returns list of run states
  curl -XPOST  http://server/zm/api/states/change/restart.json #restarts ZM
  curl -XPOST  http://server/zm/api/states/change/stop.json #Stops ZM
  curl -XPOST  http://server/zm/api/states/change/start.json #Starts ZM
  curl -XPOST  http://server/zm/api/states/change/Home.json #Applies the run state named Home

Run states can also be viewed, added, edited and deleted (``System: Edit`` for
changes). The ``Definition`` field uses the same format as the states the
console saves:

::

  curl http://server/zm/api/states/1.json
  curl -XPOST http://server/zm/api/states.json -d "State[Name]=Night&State[Definition]="
  curl -XPUT http://server/zm/api/states/2.json -d "State[Name]=Evening"
  curl -XDELETE http://server/zm/api/states/2.json



Create a Zone
^^^^^^^^^^^^^
::

  curl -XPOST http://server/zm/api/zones.json -d "Zone[Name]=Jason-Newsted\
  &Zone[MonitorId]=3\
  &Zone[Type]=Active\
  &Zone[Units]=Percent\
  &Zone[Coords]=0,0 50,0 50,100 0,100\
  &Zone[CheckMethod]=Blobs\
  &Zone[MinPixelThreshold]=25\
  &Zone[MinAlarmPixels]=3\
  &Zone[MaxAlarmPixels]=75\
  &Zone[FilterX]=3\
  &Zone[FilterY]=3\
  &Zone[MinFilterPixels]=3\
  &Zone[MaxFilterPixels]=75\
  &Zone[MinBlobPixels]=2\
  &Zone[MinBlobs]=1"

With ``Percent`` units, ``Coords`` are percentages of the picture, and the
``AlarmPixels``, ``FilterPixels`` and ``BlobPixels`` limits are percentages of the
zone. A zone needs at least 3 points and its edges must
not cross. ZoneMinder works out ``NumCoords`` and ``Area`` for you. Adding,
editing and deleting zones needs edit permission on the monitor, and capture is
restarted or reloaded to apply the change.


Read, edit and delete zones
^^^^^^^^^^^^^^^^^^^^^^^^^^^
Needs ``Monitors: View`` to read:

::

  curl http://server/zm/api/zones.json
  curl http://server/zm/api/zones/forMonitor/3.json
  curl http://server/zm/api/zones/5.json
  curl -XPUT http://server/zm/api/zones/5.json -d "Zone[Name]=Driveway"
  curl -XDELETE http://server/zm/api/zones/5.json


Zone presets
^^^^^^^^^^^^
Zone presets are the templates offered in the zone editor. Any logged in user can
read them. Changing them needs ``System: Edit``.

::

  curl http://server/zm/api/zone_presets.json
  curl http://server/zm/api/zone_presets/1.json
  curl -XPOST http://server/zm/api/zone_presets.json -d "ZonePreset[Name]=Porch&ZonePreset[Type]=Active&ZonePreset[CheckMethod]=Blobs"
  curl -XPUT http://server/zm/api/zone_presets/1.json -d "ZonePreset[Name]=Porch night"
  curl -XDELETE http://server/zm/api/zone_presets/1.json


PTZ Control Meta-Data APIs
^^^^^^^^^^^^^^^^^^^^^^^^^^^
PTZ controls associated with a monitor are stored in the Controls table and not the Monitors table inside ZM. What that means is when you get the details of a Monitor, you will only know if it is controllable (isControllable:true) and the control ID.
To be able to retrieve PTZ information related to that Control ID, you need to use the controls API

Note that these APIs only retrieve control data related to PTZ. They don't actually move the camera. See "Send a PTZ command" below to move the camera.
They need ``System: View`` or ``Control: View``.

This returns all the control definitions:
::

  curl http://server/zm/api/controls.json

This returns control definitions for a specific control ID=5
::
  
  curl http://server/zm/api/controls/5.json

Send a PTZ command
^^^^^^^^^^^^^^^^^^
Send a command to a controllable monitor. This must be a ``POST``. It needs
control permission on the monitor, and ``OPT_CONTROL`` must be on.

::

  curl -XPOST http://server/zm/api/monitors/6/control.json -d "control=moveConLeft&xge=30&yge=30"

``/controls/command/6.json`` does the same. ``control`` is one of the commands
the monitor's control definition offers, such as ``moveConLeft``,
``moveStop``, ``zoomConTele``, ``presetHome`` or ``presetGoto1``. Depending on
the command you can also send ``xge`` and ``yge``, ``x`` and ``y``, ``scale``,
``preset`` or ``newLabel``. The reply's ``message`` is ``Success`` or
``Failed``.


Host APIs
^^^^^^^^^^

ZM APIs have various APIs that help you in determining host (aka ZM) daemon status, load etc. ``getLoad`` and ``daemonCheck`` need ``System: View``. ``getDiskPercent`` reports on the monitors you may view. ``getTimeZone`` and ``getVersion`` work for any logged in user. Some examples:

::

  curl -XGET  http://server/zm/api/host/getLoad.json # returns current load of ZM

  # Note that ZM 1.32.3 onwards has the same information in Monitors.json which is more reliable and works for multi-server too.
  curl -XGET  http://server/zm/api/host/daemonCheck.json # 1 = ZM running 0=not running

  # The API below uses "du" to calculate disk space. We no longer recommend you use it if you have many events. Use the Storage APIs instead, described later
  curl -XGET  http://server/zm/api/host/getDiskPercent.json # returns in GB (not percentage), disk usage per monitor (that is,space taken to store various event related information,images etc. per monitor)

  curl -XGET  http://server/zm/api/host/getTimeZone.json

To control a daemon, give the daemon and the command. ``check`` and ``status``
need ``System: View``, everything else needs ``System: Edit``:

::

  curl -XPOST http://server/zm/api/host/daemonControl/zmfilter.pl/status.json


Storage and Server APIs
^^^^^^^^^^^^^^^^^^^^^^^

ZoneMinder introduced many new options that allowed you to configure multiserver/multistorage configurations. While a part of this was available in previous versions, a lot of rework was done as part of ZM 1.31 and 1.32. As part of that work, a lot of new and useful APIs were added. Some of these are part of ZM 1.32 and others will be part of ZM 1.32.3 (of course, if you build from master, you can access them right away, or wait till a stable release is out.



Reading storage areas needs ``System: View``, changing them needs ``System: Edit``. This returns storage data for my single server install. If you are using multi-storage, you'll see many such "Storage" entries, one for each storage defined:

::

        curl http://server/zm/api/storage.json

Returns:

::

        {
            "storage": [
                {
                    "Storage": {
                        "Id": 1,
                        "Path": "\/var\/cache\/zoneminder\/events",
                        "Name": "Default",
                        "Type": "local",
                        "Url": null,
                        "DiskSpace": 364705447651,
                        "Scheme": "Medium",
                        "ServerId": 0,
                        "DoDelete": true,
                        "Enabled": true,
                        "DiskTotalSpace": 211281219584,
                        "DiskUsedSpace": 194858852352
                    }
                 }
               ]
        }



"DiskSpace" is the disk used by events in bytes, while "DiskTotalSpace" and "DiskUsedSpace" are the size and used space of the filesystem in bytes. While this doesn't return disk space data as rich as  ``/host/getDiskPercent``, it is much more efficient. In a multi-server setup the two filesystem figures are empty for areas that belong to another server. Users without ``System: Edit`` do not see credentials in ``Url``.

A single area can be read, added, changed and deleted. An area that events,
monitors or filters still use cannot be deleted.

::

  curl http://server/zm/api/storage/1.json
  curl -XPOST http://server/zm/api/storage.json -d "Storage[Name]=Archive&Storage[Path]=/mnt/archive/events"
  curl -XPUT http://server/zm/api/storage/2.json -d "Storage[Name]=Archive disk"
  curl -XDELETE http://server/zm/api/storage/2.json

Similarly, 

::

        curl http://server/zm/api/servers.json 

Returns:

::

      {
            "servers": [
                {
                    "Server": {
                        "Id": 1,
                        "Protocol": "http",
                        "Hostname": "server1.mydomain.com",
                        "Port": 80,
                        "PathToIndex": null,
                        "PathToZMS": null,
                        "PathToApi": null,
                        "Name": "server1",
                        "State_Id": null,
                        "Status": "Running",
                        "CpuLoad": 0.9,
                        "CpuUserPercent": null,
                        "CpuNicePercent": null,
                        "CpuSystemPercent": null,
                        "CpuIdlePercent": null,
                        "CpuUsagePercent": null,
                        "TotalMem": 6186237952,
                        "FreeMem": 156102656,
                        "TotalSwap": 536866816,
                        "FreeSwap": 525697024,
                        "zmstats": false,
                        "zmaudit": false,
                        "zmtrigger": false,
                        "zmeventnotification": false,
                        "Latitude": null,
                        "Longitude": null
                    }
                }
            ]
        }

This only works if you have a multiserver setup in place. If you don't it will return an empty array.

Any logged in user can read servers. Changing them needs ``System: Edit``, and a
server that is still in use cannot be deleted.

::

  curl http://server/zm/api/servers/1.json
  curl -XPOST http://server/zm/api/servers.json -d "Server[Name]=server2&Server[Hostname]=server2.mydomain.com"
  curl -XPUT http://server/zm/api/servers/2.json -d "Server[Name]=recorder2"
  curl -XDELETE http://server/zm/api/servers/2.json

Server statistics
^^^^^^^^^^^^^^^^^
Load and memory history for each server, oldest first. Any logged in user can
read them. Adding, editing and deleting need ``System: Edit``.

::

  curl "http://server/zm/api/server_stats/index/ServerId:1.json"
  curl http://server/zm/api/server_stats/100.json
  curl -XPOST http://server/zm/api/server_stats.json -d "ServerStat[ServerId]=1&ServerStat[CpuLoad]=0.5"
  curl -XPUT http://server/zm/api/server_stats/100.json -d "ServerStat[CpuLoad]=0.6"
  curl -XDELETE http://server/zm/api/server_stats/100.json


Frames
^^^^^^
Reading needs ``Events: View``. Adding, editing and deleting need ``Events: Edit``
and access to the event's monitor. A frame is identified by its event id and
frame id together.

::

  curl "http://server/zm/api/frames/index/EventId:1000.json"
  curl http://server/zm/api/frames/view/1000/1.json
  curl -XPOST http://server/zm/api/frames.json -d "Frame[EventId]=1000&Frame[FrameId]=500&Frame[Type]=Normal"
  curl -XPUT http://server/zm/api/frames/edit/1000/1.json -d "Frame[Score]=20"
  curl -XDELETE http://server/zm/api/frames/delete/1000/1.json


Event data
^^^^^^^^^^
Extra data attached to events. Reading needs ``Events: View``, changing needs
``Events: Edit`` and access to the event.

::

  curl "http://server/zm/api/event_data/index/EventId:1000.json"
  curl http://server/zm/api/event_data/1.json
  curl -XPOST http://server/zm/api/event_data.json -d "EventData[EventId]=1000&EventData[MonitorId]=1&EventData[Data]=test"
  curl -XPUT http://server/zm/api/event_data/1.json -d "EventData[Data]=changed"
  curl -XDELETE http://server/zm/api/event_data/1.json


Tags
^^^^
Reading needs ``Events: View``, changing needs ``Events: Edit``. Each tag in the
list has an ``Events`` field with the number of events carrying it that you can
see.

::

  curl http://server/zm/api/tags.json
  curl "http://server/zm/api/tags/index/Events.Id:1000.json"   # tags on event 1000
  curl http://server/zm/api/tags/1.json
  curl http://server/zm/api/tags/associations.json             # tags with their events
  curl -XPOST http://server/zm/api/tags.json -d "Tag[Name]=person"
  curl -XPUT http://server/zm/api/tags/1.json -d "Tag[Name]=people"
  curl -XDELETE http://server/zm/api/tags/1.json

Add a tag to events, or remove it. You need ``Events: Edit`` and access to every
event listed:

::

  curl -XPOST http://server/zm/api/tags/assign.json -d "TagId=1&EventIds=1000,1001"
  curl -XPOST http://server/zm/api/tags/unassign.json -d "TagId=1&EventIds=1000,1001"

A tag that a filter assigns cannot be deleted. Renaming or deleting a tag needs
access to all the monitors whose events carry it.


Groups
^^^^^^
Reading needs ``Groups: View``. Changing needs ``Groups: Edit``, and edit
permission on each monitor you add to or take out of a group.

::

  curl http://server/zm/api/groups.json
  curl http://server/zm/api/groups/1.json
  curl http://server/zm/api/groups/associations.json
  curl -XPOST http://server/zm/api/groups.json -d "Group[Name]=Outside&Group[MonitorIds]=1,2"
  curl -XPUT http://server/zm/api/groups/1.json -d "Group[Name]=Garden"
  curl -XDELETE http://server/zm/api/groups/1.json

``Group[ParentId]`` nests a group under another. Deleting a group moves its
child groups up a level.


Snapshots
^^^^^^^^^
Reading needs ``Snapshots: View``, changing needs ``Snapshots: Edit``. Posting
monitor ids takes a snapshot: ZoneMinder forces an alarm on each monitor,
collects the events that result and archives them. Only monitors you can edit
are included.

::

  curl -XPOST http://server/zm/api/snapshots.json -d "Snapshot[MonitorIds]=1,2"
  curl http://server/zm/api/snapshots.json
  curl http://server/zm/api/snapshots/1.json
  curl http://server/zm/api/snapshots/associations.json
  curl -XPUT http://server/zm/api/snapshots/1.json -d "Snapshot[Name]=Delivery"
  curl -XDELETE http://server/zm/api/snapshots/1.json


Users and roles
^^^^^^^^^^^^^^^
Listing users and reading roles need ``System: View``. Changing them needs
``System: Edit``. If ``USER_SELF_EDIT`` is on, users can also view themselves and
change their own ``Password``, ``Language`` and ``HomeView``. Both lists return
20 entries per page; add ``/index/page:2`` for the next one. Passwords are never
returned.

::

  curl http://server/zm/api/users.json
  curl http://server/zm/api/users/index/page:2.json
  curl http://server/zm/api/users/1.json
  curl -XPOST http://server/zm/api/users.json -d "User[Username]=guard&User[Password]=<password>&User[Events]=View"
  curl -XPUT http://server/zm/api/users/2.json -d "User[Enabled]=0"
  curl -XDELETE http://server/zm/api/users/2.json

  curl http://server/zm/api/roles.json
  curl http://server/zm/api/roles/1.json
  curl -XPOST http://server/zm/api/roles.json -d "Role[Name]=Viewer&Role[Events]=View&Role[Monitors]=View"
  curl -XPUT http://server/zm/api/roles/1.json -d "Role[Stream]=View"
  curl -XDELETE http://server/zm/api/roles/1.json

You cannot delete your own account.


User preferences
^^^^^^^^^^^^^^^^
Named values that ZoneMinder or your application stores for a user, such as a
saved Montage layout. Any logged in user can manage their own.
``System: Edit`` gives access to everyone's. Posting a name that already exists
for the user replaces its value.

::

  curl http://server/zm/api/user_preference.json
  curl http://server/zm/api/user_preference/1.json
  curl -XPOST http://server/zm/api/user_preference.json -d "UserId=1&Name=layout&Value=3"
  curl -XPUT http://server/zm/api/user_preference/1.json -d "UserPreference[Value]=4"
  curl -XDELETE http://server/zm/api/user_preference/1.json


Notifications
^^^^^^^^^^^^^
Registrations for push notifications, for use by mobile apps and notification
services. ZoneMinder stores them but does not send notifications itself. Any
logged in user manages their own, and ``System: Edit`` gives access to all.
``Token`` and ``Platform`` (``android``, ``ios`` or ``web``) are required.
Posting a token that is already registered updates it. Other fields are
``MonitorList``, ``Interval``, ``PushState`` (``enabled`` or ``disabled``),
``AppVersion``, ``Profile`` and ``BadgeCount``.

::

  curl http://server/zm/api/notifications.json
  curl http://server/zm/api/notifications/1.json
  curl -XPOST http://server/zm/api/notifications.json -d "Notification[Token]=abc123&Notification[Platform]=android"
  curl -XPUT http://server/zm/api/notifications/1.json -d "Notification[PushState]=disabled"
  curl -XDELETE http://server/zm/api/notifications/1.json


Logs
^^^^
Reading needs ``System: View``. Lists are paged 100 at a time, oldest first, and
accept ``page``, ``limit``, ``sort`` and ``direction``. Adding an entry needs
``System: Edit``, or ``System: View`` with ``LOG_INJECT`` on. Editing and
deleting need ``System: Edit``.

::

  curl "http://server/zm/api/logs.json?sort=TimeKey&direction=desc&limit=20"
  curl http://server/zm/api/logs/1.json
  curl -XPOST http://server/zm/api/logs.json -d "Log[TimeKey]=1768471200&Log[Component]=myscript&Log[Level]=0&Log[Code]=INF&Log[Message]=hello"
  curl -XPUT http://server/zm/api/logs/1.json -d "Log[Message]=corrected"
  curl -XDELETE http://server/zm/api/logs/1.json


Manufacturers and camera models
^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^
Any logged in user can read them. Changing them needs ``System: Edit``. A
manufacturer or model that monitors or presets use cannot be deleted. Deleting a
manufacturer also deletes its models.

::

  curl http://server/zm/api/manufacturers.json
  curl http://server/zm/api/manufacturers/1.json
  curl -XPOST http://server/zm/api/manufacturers.json -d "Manufacturer[Name]=Acme"
  curl -XPUT http://server/zm/api/manufacturers/1.json -d "Manufacturer[Name]=Acme Inc"
  curl -XDELETE http://server/zm/api/manufacturers/1.json

  curl "http://server/zm/api/camera_models/index/ManufacturerId:1.json"
  curl http://server/zm/api/camera_models/1.json
  curl -XPOST http://server/zm/api/camera_models.json -d "CameraModel[Name]=X100&CameraModel[ManufacturerId]=1"
  curl -XPUT http://server/zm/api/camera_models/1.json -d "CameraModel[Name]=X200"
  curl -XDELETE http://server/zm/api/camera_models/1.json


Encoder templates
^^^^^^^^^^^^^^^^^
Named sets of encoder parameters offered on the monitor's recording settings.
Any logged in user can read them. Changing them needs ``System: Edit``.

::

  curl "http://server/zm/api/encoder_templates.json?Encoder=libx264"
  curl http://server/zm/api/encoder_templates/1.json
  curl -XPOST http://server/zm/api/encoder_templates.json -d "EncoderTemplate[Encoder]=libx264&EncoderTemplate[Name]=Small&EncoderTemplate[Params]=crf=28"
  curl -XPUT http://server/zm/api/encoder_templates/1.json -d "EncoderTemplate[Name]=Smaller"
  curl -XDELETE http://server/zm/api/encoder_templates/1.json


Other APIs
^^^^^^^^^^
This is not a complete list. ZM supports more parameters/APIs. A good way to dive in is to look at the `API code <https://github.com/ZoneMinder/zoneminder/tree/master/web/api/app/Controller>`__ directly. 

Streaming Interface
^^^^^^^^^^^^^^^^^^^
Developers working on their application often ask if there is an "API" to receive live streams, or recorded event streams.
It is possible to stream both live and recorded streams. This isn't strictly an "API" per-se (that is, it is not integrated
into the Cake PHP based API layer discussed here) and also why we've used the term "Interface" instead of an "API".

Live Streams
~~~~~~~~~~~~~~
What you need to know is that if you want to display "live streams", ZoneMinder sends you streaming JPEG images (MJPEG)
which can easily be rendered in a browser using an ``img src`` tag.

For example:

::

    <img src="https://yourserver/zm/cgi-bin/nph-zms?scale=50&mode=jpeg&maxfps=5&buffer=1000&monitor=1&token=eW<deleted>03&connkey=36139" />

    # or 

    <img src="https://yourserver/zm/cgi-bin/nph-zms?scale=50&mode=jpeg&maxfps=5&buffer=1000&monitor=1&auth=b5<deleted>03&connkey=36139" />
    



will display a live feed from monitor id 1, scaled down to 50% of its size, at no more than 5 frames per second. 

* This assumes ``/zm/cgi-bin`` is your CGI_BIN path. Change it to what is correct in your system
* The "auth" token you see above is required if you use ZoneMinder authentication. To understand how to get the auth token, please read the "Getting an API key" section above.
* The "connkey" parameter is essentially a random number which uniquely identifies a stream. If you don't specify a connkey, ZM will generate its own. It is recommended to generate a connkey because you can then use it to "control" the stream (pause/resume etc.)
* The user needs permission to view the live stream (``Stream: View``) and access to the monitor. A refused request gets ``403 Forbidden``.
* Instead of dealing with the "auth" token, you can also use ``&user=username&pass=password`` where "username" and "password" are your ZoneMinder username and password respectively. Note that this is not recommended because you are transmitting them in a URL and even if you use HTTPS, they may show up in web server logs.


Stream parameters
-----------------

These are the parameters ``nph-zms`` takes for both live and event streams.

* ``mode``: ``jpeg`` (MJPEG stream, the default) or ``single`` (one JPEG image).
  ``single`` is a simple way to fetch a snapshot of a monitor
* ``scale``: size in percent
* ``maxfps``: highest frame rate to send
* ``quality``: JPEG quality from 1 to 100 for this stream. Otherwise
  ``JPEG_STREAM_QUALITY`` applies
* ``frames``: stop after this many frames
* ``buffer``: number of frames kept for pause and rewind on live streams, up to
  the monitor's **Stream Replay Image Buffer**. It needs a ``connkey``
* ``ttl``: stop a live stream after this many seconds
* ``analysis=true``: show the analysis images

For example, to save one image from monitor 1:

::

  curl -o snapshot.jpg "https://yourserver/zm/cgi-bin/nph-zms?mode=single&monitor=1&token=<access_token>"

To move a camera while you watch it, see "Send a PTZ command" above. The web
interface has its own ``control`` request for this, described in
:doc:`web_ui_api`.


Pre-recorded (past event) streams
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

Similar to live playback, if you have chosen to store events in JPEG mode, you can play it back using:

::

    <img src="https://yourserver/zm/cgi-bin/nph-zms?mode=jpeg&frame=1&replay=none&source=event&event=293820&connkey=77493&token=ew<deleted>" />

    # or 

    <img src="https://yourserver/zm/cgi-bin/nph-zms?mode=jpeg&frame=1&replay=none&source=event&event=293820&connkey=77493&auth=b5<deleted>" />



* This assumes ``/zm/cgi-bin`` is your CGI_BIN path. Change it to what is correct in your system
* This will playback event 293820, starting from frame 1 as an MJPEG stream
* The user needs ``Events: View`` and access to the event's monitor
* ``replay`` sets what happens at the end of the event: ``none`` stops at the end of the event, ``single`` starts it again, ``all`` goes on to the next event, ``gapless`` goes on without the gaps between events
* ``rate`` is the playback speed in percent, 100 is normal
* Instead of ``event``, you can give ``source=event&monitor=1&time=<seconds since 1970>`` to start playback at a point in time
* Like before, you can add more parameters like ``scale`` etc. 
* auth and connkey have the same meaning as before, and yes, you can replace auth by ``&user=usename&pass=password`` as before and the same security concerns cited above apply.

If instead, you have chosen to use the MP4 (Video) storage mode for events, you can directly play back the saved video file:

::

   
    <video src="https://yourserver/zm/index.php?view=view_video&eid=294690&token=eW<deleted>" type="video/mp4"></video>

    # or 

    <video src="https://yourserver/zm/index.php?view=view_video&eid=294690&auth=33<deleted>" type="video/mp4"></video>
   

This above will play back the video recording for event 294690

What other parameters are supported?
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
The best way to answer this question is to play with ZoneMinder console. Open a browser, play back live or recorded feed, and do an "Inspect Source" to see what parameters 
are generated. Change and observe.



Further Reading
^^^^^^^^^^^^^^^^

As described earlier, treat this document as an "introduction" to the important parts of the API and streaming interfaces.
There are several details that haven't yet been documented. Till they are, here are some resources:

* zmNinja, the open source mobile app for ZoneMinder is 100% based on ZM APIs. Explore its `source code <https://github.com/pliablepixels/zmNinja>`__ to see how things work.
* Launch up ZM console in a browser, and do an "Inspect source". See how images are being rendered. Go to the networks tab of the inspect source console and look at network requests that are made when you pause/play/forward streams.
* If you still can't find an answer, post your question in the `forums <https://forums.zoneminder.com/index.php>`__ (not the github repo).



