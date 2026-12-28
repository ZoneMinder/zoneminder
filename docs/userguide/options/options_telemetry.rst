Options - Telemetry
-------------------

ZoneMinder can send usage information to the ZoneMinder developers to help them decide where to put effort. It is off unless you turn it on.

TELEMETRY_DATA - Sends usage data (off by default). After turning it on, restart ZoneMinder.

TELEMETRY_UUID - A random identifier for this installation, created for you.

TELEMETRY_LAST_UPLOAD - When data was last sent. Read only.

TELEMETRY_INTERVAL - Seconds between uploads (14 days by default). It can be written as a product, for example ``14*24*60*60``.

The data includes the identifier, a city level location (looked up from your public address with ipinfo.io or api.ip2location.io), the time and timezone, whether the event notification server is in use, the number of monitors and events, the server's architecture, operating system, memory and CPU count, and the ZoneMinder version. For each monitor it includes its id, name, manufacturer, model, type, capture, analysis and recording modes, its source path with user name, password, host and query string removed, image size and colours, frame rate limits, and whether Janus, Go2RTC, RTSP2Web or the RTSP server is on. No images are sent. Uploads use UPDATE_CHECK_PROXY (:doc:`options_versions`) if one is set.
