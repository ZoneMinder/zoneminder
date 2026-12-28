MQTT Tab
--------

ZoneMinder can publish a Monitor's events to an MQTT broker. It needs ZoneMinder built with Mosquitto support. Set the broker's host name, port, username, password and topic prefix in the MQTT section of :guilabel:`Options`.

.. figure:: images/define-monitor-mqtt.png

    Monitor MQTT Tab

- **MQTT Enabled**: *Enabled* or *Disabled* for this monitor.
- **MQTT Subscriptions**: A comma separated list of topics to subscribe to. ZoneMinder only writes the messages it receives to the debug log; it does not act on them.

Messages are published to ``<topic prefix>/monitor/<monitor id>``. The default prefix is ``ZoneMinder``. They report the start and end of events (``event start: <event id>``, ``event end: <event id>``), the capture frame rate, analysis frame rate and bandwidth at each FPS report, and ``offline``.
