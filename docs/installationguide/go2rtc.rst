go2rtc behind the web server
============================

go2rtc gives ZoneMinder's live view WebRTC and MSE playback. go2rtc has no per-stream
permissions of its own: whoever can reach its API can watch every stream, list the streams
(with the cameras' URLs and passwords) and add sources of their own. ZoneMinder's login doesn't
protect it unless the web server asks ZoneMinder first, which this page sets up.

ZoneMinder never sends the ``user:password@`` part of ``ZM_GO2RTC_PATH`` to the browser. zmc uses
those credentials to register streams; the browser gets the URL without them.

go2rtc's API is also an administrative interface to go2rtc itself, so only ZoneMinder should be able
to reach all of it (go2rtc's README, "Security"). Requests from ``127.0.0.1`` skip go2rtc's password
unless ``local_auth`` is set, and a reverse proxy on the same host is ``127.0.0.1``. Set go2rtc up as
below before putting it behind the web server.

.. note::

   go2rtc plays H.264 and H.265 over both MSE and WebRTC. AV1 currently plays over **WebRTC only**
   -- AV1 for MSE/fMP4 is not yet in a go2rtc release. The Auto player tries go2rtc's WebRTC
   transport before MSE, so Auto can still play an AV1 stream; only the forced **MSE** player fails
   to render AV1. If in doubt, choose a go2rtc WebRTC player for an AV1 camera.

Installing go2rtc
-----------------

go2rtc 1.9.12 or later. It is a single static binary. Download the build for your architecture from
the `go2rtc releases <https://github.com/AlexxIT/go2rtc/releases>`_ page, put it somewhere stable
(for example ``/opt/go2rtc/``) and make it executable -- a release binary fetched with a browser,
``curl`` or ``wget`` is not executable by default, and systemd would fail with ``203/EXEC``::

    sudo chmod +x /opt/go2rtc/go2rtc_linux_arm64

Run go2rtc as an unprivileged user, not root: an ``exec:`` source runs as that user. Create it and
let it own the working directory::

    sudo useradd --system --home-dir /opt/go2rtc go2rtc
    sudo chown -R go2rtc: /opt/go2rtc

Run it under systemd so it starts with the host. ZoneMinder ships an example unit at
``misc/zoneminder.gortc.service``:

.. code-block:: ini

   [Unit]
   Description=go2rtc for use with ZoneMinder
   After=network.target

   [Service]
   # An unprivileged user that owns WorkingDirectory, not root: an exec: source in
   # go2rtc's config runs as this user. Listen addresses, password and allowed API
   # paths go in /etc/zm/go2rtc.yaml (docs/installationguide/go2rtc.rst).
   User=go2rtc
   Type=simple
   #Where ever you put go2rtc
   WorkingDirectory=/opt/go2rtc
   # The first -c file is rewritten as streams are added and can be wiped out;
   # put permanent settings in the second file (/etc/zm/go2rtc.yaml).
   ExecStart=/opt/go2rtc/go2rtc_linux_arm64 -c go2rtc.yaml -c /etc/zm/go2rtc.yaml
   Restart=always
   RestartSec=10
   Environment=TZ=:/etc/localtime
   TimeoutSec=600

   [Install]
   WantedBy=multi-user.target

Change the binary name in ``ExecStart`` to the one you downloaded (for example
``go2rtc_linux_amd64``), install it so systemd can find it, and (after writing the
configuration below) enable it::

    sudo cp misc/zoneminder.gortc.service /etc/systemd/system/go2rtc.service
    sudo systemctl daemon-reload
    sudo systemctl enable --now go2rtc

The unit loads two config files in order. The first (``go2rtc.yaml`` in the working directory) is
where go2rtc writes the per-monitor streams ZoneMinder registers, so it is rewritten at runtime --
keep nothing of your own there. Put durable settings in the second, ``/etc/zm/go2rtc.yaml``:

.. code-block:: yaml

   # /etc/zm/go2rtc.yaml -- durable go2rtc settings for ZoneMinder.

   api:
     listen: "127.0.0.1:1984"   # the web server and zmc only
     username: "zmgo2rtc"
     password: "<a long random password>"
     local_auth: true           # ask for the password from 127.0.0.1 too
     # The paths ZoneMinder uses; go2rtc answers 404 for the rest.
     allow_paths: [/api, /api/streams, /api/ws, /api/webrtc, /api/frame.jpeg]

   rtsp:
     # go2rtc's RTSP server defaults to :8554 on ALL interfaces, and it is NOT
     # covered by the api password -- anyone who can reach :8554 can pull a
     # registered stream by name with no authentication. Browser live view does
     # not use it, so bind it to loopback (or firewall :8554 off the network).
     listen: "127.0.0.1:8554"

   webrtc:
     listen: ":8555"            # WebRTC media; browsers connect to it directly

   exec:
     allow_paths: [ffmpeg]      # zmc's transcoded streams use ffmpeg

   log:
     level: info

   # Do not hand-write a streams: list here -- ZoneMinder adds and removes each
   # monitor's streams through the API at runtime.

WebRTC players (for example for AV1) need browsers to reach ``:8555`` directly. If you use only the
MSE player, which goes through the web server, set ``listen: "127.0.0.1:8555"`` or firewall the port.

Put the same user and password in ``GO2RTC_PATH`` for zmc
(``https://zmgo2rtc:<password>@zm.example.com/go2rtc/api``).

How it fits together
--------------------

* go2rtc's API listens on ``127.0.0.1:1984`` only, and asks everyone for its password, the web
  server included.
* The web server serves it under ``/go2rtc/`` on ZoneMinder's own address. Browsers open the
  websocket ``/go2rtc/api/ws?src=<stream>``; before passing it on, the web server asks
  ZoneMinder (``index.php?view=request&request=go2rtc_auth``) whether the logged-in user may
  view that stream's monitor. ZoneMinder answers 204 (yes), 401 (not logged in) or 403 (no).
* The rest of go2rtc's API (``/go2rtc/api/streams``, its config, its web page) is open to the
  ZoneMinder host only, which is where zmc registers its streams from.
* Options > System > ``GO2RTC_PATH`` is the address browsers use, with ``/api`` at the end, for
  example ``https://zm.example.com/go2rtc/api``. Apps that build the websocket URL themselves
  (zmNinjaNg) need the ``/api``. zmc uses the same address, so its requests come from whatever
  address that host name resolves to on the ZoneMinder host; the allow list below has to include
  it (see `Where zmc's requests come from`_).
* Open ZoneMinder under the same host name as ``GO2RTC_PATH``. The browser only sends the
  ZoneMinder login to the host it logged in to, so under another name go2rtc refuses it, live view
  falls back to another player and the browser console shows a ``go2rtc live view failed`` warning.
* Apps that log in with an API token rather than a session cookie (zmNinjaNg) send it as
  ``token=`` on the websocket URL; ZoneMinder checks it the same way.

nginx
-----

Add to the ``server`` block that serves ZoneMinder. Set ``fastcgi_pass`` and
``SCRIPT_FILENAME`` as in the block's existing PHP location (the PHP-FPM socket and ZoneMinder's
web directory differ between distributions).

.. code-block:: nginx

   # Browsers: the live view websocket, after ZoneMinder has said yes.
   location = /go2rtc/api/ws {
       # An app's API token (zmNinjaNg), for the check below: the check's own
       # request has no query string, so $arg_token is copied here.
       set $zm_go2rtc_token $arg_token;
       auth_request /zm-go2rtc-auth;
       # go2rtc's own password, sent once ZoneMinder said yes:
       # printf %s 'zmgo2rtc:<password>' | base64
       proxy_set_header Authorization "Basic <base64 of user:password>";
       proxy_pass http://127.0.0.1:1984/api/ws;
       proxy_http_version 1.1;
       # The browser's Host: go2rtc answers 403 when Origin and Host differ.
       proxy_set_header Host $http_host;
       proxy_set_header Upgrade $http_upgrade;
       proxy_set_header Connection "upgrade";
       proxy_read_timeout 3600s;
   }

   # Everything else go2rtc serves: the servers that run zmc only.
   location /go2rtc/ {
       allow 127.0.0.0/8;
       allow ::1;
       # zmc connects to the host name in GO2RTC_PATH. If that name resolves to
       # this server's LAN or public address, that is the address nginx sees:
       # allow it here (both its IPv4 and IPv6 address, if it has both).
       # On a multi-server install, allow every server that runs zmc.
       # allow 192.0.2.10;
       deny all;
       proxy_pass http://127.0.0.1:1984/;
   }

   # ZoneMinder's answer for one websocket request.
   location = /zm-go2rtc-auth {
       internal;
       include fastcgi_params;
       fastcgi_param SCRIPT_FILENAME /usr/share/zoneminder/www/index.php;
       # Only the token is passed on from the browser's request, never its other parameters.
       fastcgi_param QUERY_STRING "view=request&request=go2rtc_auth&token=$zm_go2rtc_token";
       fastcgi_param REQUEST_METHOD GET;
       fastcgi_param CONTENT_LENGTH "";
       fastcgi_param CONTENT_TYPE "";
       fastcgi_param HTTP_X_ORIGINAL_URI $request_uri;
       fastcgi_pass unix:/run/php/php-fpm.sock;
   }

Browsers never receive go2rtc's password, so the ``Authorization`` line is what lets an allowed
browser through. zmc's own requests to ``/go2rtc/`` carry the password from ``GO2RTC_PATH``.

go2rtc only accepts a websocket whose ``Origin`` matches the ``Host`` it was asked for, which also
keeps other sites' pages from opening one in a logged-in user's browser. The ``Host`` line passes
the browser's ``Host`` on; leave ``api.origin`` unset in ``go2rtc.yaml``.

Where zmc's requests come from
------------------------------

zmc registers its streams with ``POST /go2rtc/api/streams`` on the host named in ``GO2RTC_PATH``.
nginx checks the allow list against the address that request comes from, which depends on what
that name resolves to on the ZoneMinder host:

* ``localhost``, or a name that resolves to a loopback address: ``127.0.0.0/8`` and ``::1`` cover
  it. This includes Debian's ``127.0.1.1`` for the server's own host name.
* A name that resolves to the server's LAN or public address (``zm.example.com``): the request
  comes from that address, and the block as shown denies it, so no stream gets registered. Either
  uncomment the ``allow`` line and put that address in it, or make the name resolve to loopback on
  the ZoneMinder host, for example with ``127.0.0.1 zm.example.com`` in ``/etc/hosts``.
* If the name only reaches the server through a router (hairpin NAT), nginx may see the router's
  address. Use ``/etc/hosts`` then: allowing the router would let in every client behind it.
* Multi-server: zmc on each server registers its own monitors' streams. Allow the address of every
  server that runs zmc.

Apache
------

Apache has no ``auth_request``, but ``mod_authnz_fcgi`` (Apache 2.4.10 and later) can run
ZoneMinder's check as a FastCGI authorizer through PHP-FPM. ``misc/go2rtc-authz.php`` passes the
browser's request to ``index.php?view=request&request=go2rtc_auth`` the way nginx does and turns
its 204 into the 200 an authorizer must answer. Copy it outside the web root, for example to
``/usr/share/zoneminder/go2rtc-authz/go2rtc-authz.php``, and fix the two ZoneMinder paths at its end
if your web directory differs.

``mod_authnz_fcgi`` only talks TCP, so give the check a PHP-FPM pool of its own (a mod_php install
keeps mod_php for ZoneMinder and adds this pool):

.. code-block:: ini

   [zm-go2rtc-authz]
   user = www-data
   group = www-data
   listen = 127.0.0.1:9002
   listen.allowed_clients = 127.0.0.1
   pm = ondemand
   pm.max_children = 10
   clear_env = no
   security.limit_extensions = .php

Enable the modules once -- a full restart is needed to load them, not a reload::

    sudo a2enmod proxy proxy_http proxy_wstunnel authnz_fcgi rewrite headers
    sudo systemctl restart apache2

Outside any ``<VirtualHost>``:

.. code-block:: apache

   AuthnzFcgiDefineProvider authn zm_go2rtc fcgi://127.0.0.1:9002/

In the ``<VirtualHost>`` that serves ZoneMinder:

.. code-block:: apache

   # Everything else go2rtc serves: the servers that run zmc only (see below).
   ProxyPassMatch "^/go2rtc/api/ws$" "!"
   ProxyPass "/go2rtc/" "http://127.0.0.1:1984/"
   <Location "/go2rtc/">
       Require ip 127.0.0.1 ::1
   </Location>

   # Browsers: the live view websocket, after ZoneMinder has said yes. The
   # AliasMatch gives the authorizer a script to run; the RewriteRule proxies
   # after authorization. Both match the exact path only.
   AliasMatch "^/go2rtc/api/ws$" "/usr/share/zoneminder/go2rtc-authz/go2rtc-authz.php"
   <LocationMatch "^/go2rtc/api/ws$">
       AuthnzFcgiCheckAuthnProvider zm_go2rtc Authoritative On RequireBasicAuth Off UserExpr "%{reqenv:ZM_GO2RTC_USER}"
       Require valid-user
       # go2rtc's own password, sent once ZoneMinder said yes.
       RequestHeader set Authorization "Basic <base64 of user:password>"
       # The browser's Host: go2rtc answers 403 when Origin and Host differ.
       ProxyPreserveHost On
       RewriteEngine On
       RewriteRule ^ "ws://127.0.0.1:1984/api/ws" [P]
   </LocationMatch>

The ``Require ip`` list follows the same rules as nginx's ``allow`` list (see
`Where zmc's requests come from`_).

Other web servers need an authorisation subrequest that carries the browser's cookies and the
original URI in ``X-Original-URI``.

Check it from another computer
------------------------------

From a computer on the same network that isn't the ZoneMinder server:

* ``curl http://<zm host>:1984/api/streams`` and ``curl http://<zm host>:8554``: connection
  refused.
* ``curl https://<zm host>/go2rtc/api/streams``: 403.
* ``curl -i https://<zm host>/go2rtc/api/ws?src=1``, not logged in: 401 or 403.
* Logged in, the live view of a monitor still plays with go2rtc.

RTSP2Web and Janus have no such check yet: their streams are open to whoever reaches them.
