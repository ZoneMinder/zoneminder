go2rtc behind the web server
============================

go2rtc gives ZoneMinder's live view WebRTC and MSE playback. go2rtc has no per-stream
permissions of its own: whoever can reach its API can watch every stream, list the streams
(with the cameras' URLs and passwords) and add sources of their own. ZoneMinder's login doesn't
protect it unless the web server asks ZoneMinder first, which this page sets up.

ZoneMinder never sends the ``user:password@`` part of ``ZM_GO2RTC_PATH`` to the browser. zmc uses
those credentials to register streams; the browser gets the URL without them.

.. note::

   go2rtc plays H.264 and H.265 over both MSE and WebRTC. AV1 currently plays over **WebRTC only**
   -- AV1 for MSE/fMP4 is not yet in a go2rtc release. The Auto player tries go2rtc's WebRTC
   transport before MSE, so Auto can still play an AV1 stream; only the forced **MSE** player fails
   to render AV1. If in doubt, choose a go2rtc WebRTC player for an AV1 camera.

Installing go2rtc
-----------------

go2rtc is a single static binary. Download the build for your architecture from the
`go2rtc releases <https://github.com/AlexxIT/go2rtc/releases>`_ page, put it somewhere stable
(for example ``/opt/go2rtc/``) and make it executable -- a release binary fetched with a browser,
``curl`` or ``wget`` is not executable by default, and systemd would fail with ``203/EXEC``::

    sudo chmod +x /opt/go2rtc/go2rtc_linux_arm64

Run it under systemd so it starts with the host. ZoneMinder ships an example unit at
``misc/zoneminder.gortc.service``:

.. code-block:: ini

   [Unit]
   Description=go2rtc for use with ZoneMinder
   After=network.target

   [Service]
   # Does not have to be www-data.  Could also be an unprivileged user
   User=root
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
     # Bind to loopback only. Browsers reach go2rtc through the web server (below),
     # and zmc registers streams from the same host, so nothing needs the open port.
     listen: "127.0.0.1:1984"
     # Optional password for any direct, non-loopback access. Loopback is always
     # exempt, so the reverse proxy and zmc do not need it. If you set it, see the
     # password note under nginx / Apache about letting the proxy send it to browsers.
     #username: admin
     #password: change-me

   rtsp:
     # go2rtc's RTSP server defaults to :8554 on ALL interfaces, and it is NOT
     # covered by the api password -- anyone who can reach :8554 can pull a
     # registered stream by name with no authentication. Browser live view does
     # not use it, so bind it to loopback (or firewall :8554 off the network).
     listen: "127.0.0.1:8554"

   log:
     level: info

   # Do not hand-write a streams: list here -- ZoneMinder adds and removes each
   # monitor's streams through the API at runtime.

go2rtc also opens a WebRTC listener on ``:8555`` by default. The MSE-over-websocket path
used here does not need it; if you use a WebRTC player (for example for AV1), expose
``:8555`` deliberately to the clients that need it rather than leaving it open to all.

How it fits together
--------------------

* go2rtc listens on ``127.0.0.1:1984`` only.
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
       proxy_pass http://127.0.0.1:1984/api/ws;
       proxy_http_version 1.1;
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

If go2rtc itself asks for a password (``api: username/password`` in ``go2rtc.yaml``), keep it in
``GO2RTC_PATH`` for zmc (``https://user:password@zm.example.com/go2rtc/api``) and let the web server
send it on the browsers' behalf: add
``proxy_set_header Authorization "Basic <base64 of user:password>";`` to the websocket location.
Without that line, browsers can no longer play a go2rtc behind a password, because they no longer
receive it.

Apache (trusted network)
------------------------

Apache has no built-in equivalent of nginx's ``auth_request``, so it cannot ask ZoneMinder whether
a user may view a stream. The practical setup with Apache is to keep go2rtc on a network you trust
and restrict ``/go2rtc/`` to it: go2rtc is still reached over loopback (so its own password is not
needed), but access is gated by source address rather than per user.

Enable the proxy modules once -- a full restart is needed to load them, not a reload::

    sudo a2enmod proxy proxy_http proxy_wstunnel rewrite headers
    sudo systemctl restart apache2

and add this inside the ``<VirtualHost>`` that serves ZoneMinder:

.. code-block:: apache

   ProxyRequests Off
   ProxyPreserveHost On
   RewriteEngine On
   # WebSocket upgrade first, then plain HTTP, both to go2rtc on loopback.
   RewriteCond %{HTTP:Upgrade} =websocket [NC]
   RewriteRule ^/go2rtc/(.*)$ ws://127.0.0.1:1984/$1  [P,L]
   RewriteCond %{HTTP:Upgrade} !=websocket [NC]
   RewriteRule ^/go2rtc/(.*)$ http://127.0.0.1:1984/$1 [P,L]
   ProxyPassReverse /go2rtc/ http://127.0.0.1:1984/

   <Location /go2rtc/>
       # Restrict to the networks you trust (your LAN / VPN) and loopback.
       Require ip 127.0.0.1 ::1 192.0.2.0/24
   </Location>

Set ``GO2RTC_PATH`` to ``https://zm.example.com/go2rtc/api`` as above. The ``Require ip`` list must
also admit zmc's own requests -- see `Where zmc's requests come from`_ (with Apache the same
addresses go on the ``Require ip`` line instead of nginx's ``allow``). If go2rtc has an
``api: username/password``, keep it in ``GO2RTC_PATH`` for zmc and have Apache send it to browsers
with ``RequestHeader set Authorization "Basic <base64 of user:password>"`` inside the
``<Location>``.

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

Other web servers
-----------------

The per-user check works with any web server that can make an authorisation subrequest with the
browser's cookies and the original URI in ``X-Original-URI``. If yours cannot (Apache), use the
source-address approach in `Apache (trusted network)`_, or put nginx in front of ``/go2rtc/`` for
the per-user check.

RTSP2Web and Janus have no such check yet: their streams are open to whoever reaches them.
