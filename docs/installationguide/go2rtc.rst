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
  (zmNinjaNg) need the ``/api``. zmc uses the same address, so its host name must resolve to the
  ZoneMinder host from the ZoneMinder host as well.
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

   # Everything else go2rtc serves: the ZoneMinder host (zmc) only.
   location /go2rtc/ {
       allow 127.0.0.1;
       allow ::1;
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

Other web servers
-----------------

The check works with any web server that can make an authorisation subrequest with the
browser's cookies and the original URI in ``X-Original-URI``. Apache has no built-in
equivalent of nginx's ``auth_request``; with Apache, keep go2rtc on a network you trust, or put
nginx in front for ``/go2rtc/``.

RTSP2Web and Janus have no such check yet: their streams are open to whoever reaches them.
