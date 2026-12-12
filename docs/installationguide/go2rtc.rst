go2rtc behind the web server
============================

go2rtc gives ZoneMinder's live view WebRTC and MSE playback. go2rtc has no per-stream
permissions of its own: whoever can reach its API can watch every stream, list the streams
(with the cameras' URLs and passwords) and add sources of their own. ZoneMinder's login doesn't
protect it unless the web server asks ZoneMinder first, which this page sets up.

ZoneMinder never sends the ``user:password@`` part of ``ZM_GO2RTC_PATH`` to the browser. zmc uses
those credentials to register streams; the browser gets the URL without them.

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

The check works with any web server that can make an authorisation subrequest with the
browser's cookies and the original URI in ``X-Original-URI``. Apache has no built-in
equivalent of nginx's ``auth_request``; with Apache, keep go2rtc on a network you trust, or put
nginx in front for ``/go2rtc/``.

RTSP2Web and Janus have no such check yet: their streams are open to whoever reaches them.
