ONVIF Tab
---------

    The ONVIF tab contains settings related to the ONVIF communications protocol. ONVIF provides a common protocol for network IP cameras and associated equipment to facilitate device discovery and various control features.

.. figure:: images/define-monitor-onvif.png

    Monitor ONVIF Tab

- **ONVIF URL**: Enter URL for ONVIF controlled device. Typical URL format is ``http://username:password@hostname:port/onvif/device_service``
- **ONVIF Events Path**: Path added to the ONVIF URL to reach the camera's event service. Leave it empty to use ``/Events``.
- **Username**: The username of ONVIF access for camera. Note that if your URL contains authentication this may be automatically populated into the Username field.
- **Password**: The password of ONVIF access for camera. Note that if your URL contains authentication this may be automatically populated into the Password field.
- **ONVIF Options**: Advanced ONVIF options. This is an optional field used to fine-tune the ONVIF event listener behaviour.

  **Format**: A comma-separated list of ``key=value`` pairs, for example::

      pull_timeout=5,subscription_timeout=120,max_retries=5

  **Supported options**:

  - ``pull_timeout=<seconds>`` — How long (in seconds) to wait for the camera to return ONVIF events on each poll request. Default is ``1``. Must be a positive integer. Increasing this value reduces network overhead but also slows down alarm detection. The value must be less than the subscription renewal advance window (60 s by default), so values of 59 or below are safe.

  - ``subscription_timeout=<seconds>`` — How long (in seconds) the ONVIF event subscription should remain valid before ZoneMinder renews it. Default is ``300`` (5 minutes). Must be a positive integer. Increase for cameras that struggle to keep up with frequent renewal requests.

  - ``max_retries=<count>`` — Maximum number of consecutive retry attempts before ZoneMinder enters a longer cool-down wait. Default is ``10``. Accepted range is ``0``–``100``. Set to ``0`` to disable retries (not recommended for production use).

  - ``timestamp_validity=<seconds>`` — Lifetime of the WS-Security timestamp included in each ONVIF request, in seconds. Default is ``60``. Accepted range is ``10``–``600``. Increase this value if ZoneMinder logs authentication errors caused by clock drift between the ZoneMinder server and the camera.

  - ``soap_log`` (or ``soap_log=1``) — Write all raw SOAP request and response messages to ``zmc_m<MonitorId>_soap.log`` in the ZoneMinder log directory. Useful for diagnosing camera compatibility problems. ``soap_log=0`` (or ``false`` or ``no``) turns it off. The file contains the WS-Security headers sent to the camera, so only enable it while diagnosing a camera and leave it unset in normal operation. A file path given here by older configurations still turns logging on, but the path is ignored and a warning says where the log is written.

  - ``renewal_enabled=<true|false>`` — Whether ZoneMinder should automatically renew the ONVIF event subscription before it expires. Default is ``true``. Set to ``false`` (or ``0`` or ``no``) to disable automatic renewal; ZoneMinder will re-subscribe from scratch each time the subscription expires instead. Try this if a camera rejects renewal requests.

  - ``expire_alarms=<true|false>`` — Whether ZoneMinder should automatically clear alarms that have not been explicitly cancelled by the camera after their per-topic timeout elapses. Default is ``true``. Disable (``false``, ``0``, or ``no``) only if your camera reliably sends an explicit alarm-off notification and you are seeing spurious alarm clearances.

  - ``max_alarm_duration=<seconds>`` — Clear an alarm that has been active for longer than this many seconds. Use it with cameras that send the alarm-on notification but never the alarm-off (some Hikvision intrusion detection rules), which otherwise leave the monitor alarmed and recording indefinitely. Default is ``0``, which means no limit. If the camera is still reporting the alarm it will raise it again, starting a new alarm period.

  - ``closes_event`` (or ``closes_event=true``) — Force ZoneMinder to immediately treat the camera as one that sends explicit alarm-off notifications (``PropertyOperation="Changed"`` or ``PropertyOperation="Deleted"``). By default this is auto-detected from the first event message received. Setting this option skips the auto-detection step and is normally not required. ``closes_event=false`` (or ``0`` or ``no``) leaves the auto-detection on.

- **ONVIF Alarm Text**: Which camera events raise an alarm. Give a comma separated list of up to 30 characters; an event whose topic matches any entry counts. An entry matches as part of the topic name or as a topic path with wildcards. The default is ``MotionAlarm``. Leave it empty to accept every event.
- **SOAP WSA Compliance**: WS-Addressing headers in the SOAP requests. Turn it off if enabling ONVIF fails with ``Couldnt do Renew Error 12 ActionNotSupported`` or ``The device do NOT support this feature``, as seen on cameras that do not implement ONVIF fully.
- **ONVIF Event Listener**: *Enabled* or *Disabled*. It must be enabled for camera events to alarm the monitor. Such alarms have the cause *ONVIF*.
- **Tag Events From ONVIF**: Tag the events the ONVIF listener raises with what the camera detected. Object detections become the same tags object detection uses (person, vehicle, animal, package, face, and doorbell for a doorbell press). An alarm that names no object, such as plain motion or tampering, is tagged with the name of its topic, for example ``MotionAlarm``. What a camera calls each object is set in Options, AI Classes, as the class aliases. With this on, the event note just says ONVIF.
- **ONVIF Subscription**: Shown for an existing monitor. The state of the event subscription with the camera: *Not in use*, *Not subscribed (connecting or failing, see the logs)*, *Subscribed* or *Unavailable (capture is not running)*.
