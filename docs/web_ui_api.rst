
WEB UI API
##########

This document will provide information on interfacing with ZoneMinder's WEB UI ajax components.

Overview
********

The ZoneMinder Web UI is written in PHP and various aspects of the web ui use AJAX calls to perform various tasks.

These AJAX requests go to ``index.php`` with ``view=request`` and a parameter called request. The parameters can be sent in the query string (GET) or as POST data.
In addition, if authentication is turned on, you will need to append either ``username`` and ``password``, an ``auth`` hash or a ``token`` to supply authentication in the request. See the REST API documentation for further information on authentication.

These requests exist for the web interface and can change between releases. Use the :doc:`api` where it can do the job. Each reply is JSON with ``result`` set to ``Ok`` or ``Error``.

Acceptable values for request are:

* :ref:`add_monitors`
* :ref:`alarm`
* :ref:`console`
* :ref:`control`
* :ref:`controlcaps`
* :ref:`device`
* :ref:`devices`
* :ref:`event`
* :ref:`events`
* :ref:`frames`
* :ref:`go2rtc_auth`
* :ref:`log`
* :ref:`modal`
* :ref:`models`
* :ref:`monitor`
* :ref:`reports`
* :ref:`shutdown`
* :ref:`snapshots`
* :ref:`stats`
* :ref:`status`
* :ref:`stream`
* :ref:`tags`
* :ref:`training`
* :ref:`trigger`
* :ref:`v4l2_settings`
* :ref:`watch`
* :ref:`zone`

(In all examples, replace 'server' with IP or hostname & port where ZoneMinder is running)

.. _add_monitors:

add_monitors
============

Needs ``Monitors: Edit``. ``action=probe`` scans the local network for cameras. It
also accepts ``ip``, ``interface``, ``probe_username``, ``probe_password`` and
``probe_Manufacturer``. ``action=import`` reads an uploaded CSV file of name, URL
and group and returns the cameras it lists, for the Add monitors page. It does not
create monitors.


.. _alarm:

alarm
=====

Controls the alarm of one monitor. Parameters are ``id`` and ``command``: ``forceAlarm``, ``cancelForcedAlarm``, ``disableAlarms`` or ``enableAlarms``. Needs edit permission on the monitor.

::

   curl 'http://server/zm/index.php?view=request&request=alarm&id=1&command=forceAlarm&token=<access_token>'


.. _console:

console
=======

``task=query`` returns the Console's monitor list and ``task=export`` exports it as JSON. ``action=sort`` with ``monitor_ids[]``, sent by POST, saves the monitor order (``Monitors: Edit``).


.. _control:

control
=======

Used for sending PTZ commands to monitors. Needs control permission on the monitor, and ``OPT_CONTROL`` must be on. The API offers the same through ``/api/monitors/<id>/control.json``.

Lets assume you have a monitor, with ID=6. Let's further assume you want to pan it left.

You'd need to send a request to ``https://server/zm/index.php`` with the following parameters:

``view=request&request=control&id=6&control=moveConLeft&xge=30&yge=30``

``action=monitorAction`` with ``aid`` runs one of the monitor's manual actions.


.. _controlcaps:

controlcaps
===========

``action=delete`` with ``cids[]`` deletes control definitions. Needs ``Control: Edit``.


.. _device:

device
======

X10 devices. ``action=device`` with ``command`` and ``key`` switches a device, or with ``newDevice[Name]``, ``newDevice[KeyString]`` and optionally ``did`` saves one. Needs ``Devices: Edit``.


.. _devices:

devices
=======

``action=delete`` with ``markDids[]`` deletes X10 devices. Needs ``Devices: Edit``.


.. _event:

event
======

Commands are passed using the "action" query parameter. Available values are: 

* addtag,
* archive,
* delete,
* :ref:`download` 
* eventdetail,
* export, 
* file_existence_check,
* getselectedtags,
* removetag,
* rename,
* unarchive,
* video

``getselectedtags``, ``download``, ``export``, ``video`` and ``file_existence_check`` need ``Events: View`` or ``Snapshots: View``. The others change the event and need ``Events: Edit``. All of them work only on events the user may see.

.. _download:

download
***********

   Parameters are:

   * exportFormat:
     tar, zip or noArchive. Defaults to zip.
   * exportFileName
     Defaults to 'Export'+connkey. Only letters, digits, ``-``, ``.``, ``(`` and
     ``)`` are kept.
   * id or eids[]
     Specify events by single id or an array of events ids.
   * filter:
     A url-encoded representation of a filter to use to get a list of eids.
   * connkey:
     a seimi-unique value to uniquely identify this request from others. Typically ZM uses 6 decimal digits generated randomly.

   The events of each monitor are always merged into a single mp4 for that monitor, or one mp4 per set of events whose video streams match.

   For example, a request could look like:

::

   curl 'http://server/zm/index.php?view=request&request=event&action=download&connkey=198605&eids%5B%5D=15433324&eids%5B%5D=15433318&exportFileName=zmDownload-198605&exportFormat=zip'


On success, the response will look like:

::

  {
    "result": "Ok",
    "exportFile": "?view=download&type=zip&file=u1_zmDownload-198605.zip",
    "exportFormat": "zip",
    "connkey": "198605"
  }

You may then use the value in exportFile as a url to download the generated zip file.
The file name starts with ``u`` and your user id. With ``noArchive``, ``exportFile``
is a list of URLs, one for each file.

.. _events:

events
*******

Commands are passed using the task query parameter.  Available values are: archive, unarchive, delete, query

``archive``, ``unarchive`` and ``delete`` take ``eids[]``. ``query`` returns the event list and accepts ``filter``, ``search``, ``sort``, ``order``, ``offset`` and ``limit``. It needs ``Events: View``; ``unarchive`` and ``delete`` need ``Events: Edit``.

.. _frames:

frames
======

``task=query`` with ``eid`` returns the frames of an event, with ``search``, ``sort``, ``order``, ``offset`` and ``limit``. Needs ``Events: View``.


.. _go2rtc_auth:

go2rtc_auth
===========

For a web server that asks ZoneMinder before it passes a request on to go2rtc. It
answers ``204`` or ``403`` instead of JSON. See :doc:`installationguide/go2rtc`.


.. _log:

log
===

``task=query`` returns log entries (``System: View``). ``task=create`` adds one (``System: Edit``, or ``LOG_INJECT`` on). ``task=delete`` with ``ids[]`` or ``all=1`` deletes entries (``System: Edit``).


.. _modal:

modal
=====

``modal=<name>`` returns the HTML of one of the web interface's dialogs in ``html``.


.. _models:

models
======

``ManufacturerId`` returns that manufacturer's camera models. Needs ``Monitors: View``.


.. _monitor:

monitor
=======

Takes ``mid`` and ``action``: ``validateName`` (with ``monitorName``), ``audioLevel`` or ``onvifStatus``. Needs view permission.

.. _reports:

reports
=======

``task=query`` returns the saved reports and ``task=delete`` with ``ids[]`` deletes them. Needs ``Events: View``; deleting needs ``Events: Edit``.


.. _shutdown:

shutdown
========

``command`` is ``shutdown``, ``restart`` or ``cancel``. It acts on the server machine after one minute, or at once with ``when=now``. Needs ``System: Edit``.


.. _snapshots:

snapshots
=========

``task=query`` returns the snapshots and ``task=delete`` with ``ids[]`` deletes them. Needs ``Snapshots: View``; deleting needs ``Snapshots: Edit``.


.. _stats:

stats
=====

Takes ``eid`` and ``fid`` and returns the zone statistics of that frame. Add ``raw=1`` to get the values as data. Needs ``Events: View``.


.. _status:

status
======

Returns values about one thing. ``entity`` is one of ``navBar``, ``system``, ``monitor``, ``events``, ``event``, ``frames``, ``frame``, ``frameimage``, ``nearframe`` or ``nearevents``, with ``id`` where needed and ``element[]`` to choose fields.

::

   curl 'http://server/zm/index.php?view=request&request=status&entity=monitor&id=1&element[]=Name&element[]=Status&token=<access_token>'


.. _stream:

stream
======

Sends a command to a running ``zms`` stream, identified by the ``connkey`` it was started with. ``command`` is a number, for example 1 (pause), 2 (play), 3 (stop), 8 (zoom in, with ``x`` and ``y``), 9 (zoom out), 10 (pan), 11 (scale), 14 (seek, with ``offset``), 15 (variable speed, with ``rate``), 17 (quit), 18 (max FPS, with ``maxfps``) or 99 (query status).

::

   curl 'http://server/zm/index.php?view=request&request=stream&connkey=123456&command=1&token=<access_token>'


.. _tags:

tags
====

Takes ``action``: ``getavailabletags``, ``gettags``, ``createtag`` (``tname``), ``renametag`` (``tid``, ``tname``) or ``deletetag`` (``tid``). Needs ``Events: View`` or ``Snapshots: View``; changes need ``Events: Edit``. A tag that is still on events cannot be deleted here.


.. _training:

training
========

Used by the object detection training tools. It only works when ``OPT_TRAINING``
is on.

.. _trigger:

trigger
=======

Takes ``mid`` and ``action``: ``on`` (with ``score``, ``cause``, ``text``, ``showtext``), ``off``, ``enable``, ``disable`` or ``show``. ``on`` needs a ``score`` above 0. Needs edit permission on the monitor.

.. _v4l2_settings:

v4l2_settings
=============

Reads or sets the brightness, contrast, hue and colour of a local camera. Takes ``mid`` and optionally ``newBrightness``, ``newContrast``, ``newHue`` or ``newColour``. Needs ``Control: Edit``.

.. _watch:

watch
======

Takes ``mid`` and ``limit`` and returns that monitor's latest events. Needs ``Events: View``.


.. _zone:

zone
====

``command=test`` with ``mid``, ``zid``, ``eid`` and the zone settings in ``newZone`` runs motion detection over a recorded event with those settings, without saving anything. Needs edit permission on the monitor.
