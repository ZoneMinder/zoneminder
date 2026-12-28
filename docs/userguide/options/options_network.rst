Options - Network
-----------------

.. image:: images/Options_Network.png

HTTP_VERSION - ZoneMinder can communicate with network cameras using either of the HTTP/1.1 or HTTP/1.0 standard. A server will normally fall back to the version it supports with no problem so this should usually by left at the default. However it can be changed to HTTP/1.0 if necessary to resolve particular issues.

HTTP_UA - When ZoneMinder communicates with remote cameras it will identify itself using this string and it's version number. This is normally sufficient, however if a particular cameras expects only to communicate with certain browsers then this can be changed to a different string identifying ZoneMinder as Internet Explorer or Netscape etc.

HTTP_TIMEOUT - When retrieving images from a remote HTTP camera, ZoneMinder waits this long (in milliseconds, 2500 by default) before deciding that the image is not going to arrive and retrying. It applies to each part of an image if it is not sent in one chunk.

MIN_STREAMING_PORT - ZoneMinder supports a concept called multi-port streaming. The core concept is that modern browsers like Chrome limit the number of simultaneous connections allowed from a specific domain (host name+port). In the case of Chrome this value is 6, which means you can't see more than 6 simultaneous streams from your server at one time. However, if the streams originated from different ports (or sub domains), this limitation would not apply. When you enable this option with a value (in this case, ``30000``), the streams from the monitors will originate from ``30000`` plus the monitor ID, effectively overcoming this limitation. **Note that this also needs additional setup your webserver configuration before this can start to work**. Please refer to `this article <https://medium.com/zmninja/multi-port-storage-areas-and-more-d5836a336c93>`__ on how to setup multi port streaming on Apache. 

MIN_RTP_PORT, MAX_RTP_PORT - These settings are still listed but have no effect.

MIN_RTSP_PORT - The port that will be used to offer RTSP streaming of live captured video. Each monitor to be streamed must have its RTSP Server option enabled on its Viewing tab. If this is left blank the RTSP server does not run. The Go2RTC restream also needs it.

NEOLINK_PORT - The base port for neolink (8654 by default). Neolink serves each Reolink camera on this server only, at port NEOLINK_PORT plus the monitor id. See PATH_NEOLINK in :doc:`options_images`.
