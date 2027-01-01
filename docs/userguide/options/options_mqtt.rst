Options - MQTT
--------------

.. image:: images/Options_MQTT.png

ZoneMinder can publish monitor messages to an MQTT broker. This needs a ZoneMinder build with MQTT (mosquitto) support. Restart ZoneMinder after changing these settings.

MQTT_HOSTNAME - Host name of the broker.

MQTT_PORT - Port of the broker (1883 by default).

MQTT_USERNAME - User name for the broker, if it needs one.

MQTT_PASSWORD - Password for the broker.

MQTT_TOPIC_PREFIX - The start of every topic (``ZoneMinder`` by default).

Publishing is also set per monitor with MQTT Enabled, see :doc:`/userguide/definemonitor/definemonitor_mqtt`. Messages go to ``<prefix>/monitor/<monitor id>`` and include ``event start: <event id>``, ``event end: <event id>``, capture frame rates and ``offline``.
