Adding Monitors
---------------

There are several methods for adding Monitors in ZoneMinder. Most commonly one will use Manual entry in which each tab is completed with the appropriate information. There are several ways to identify and add Monitors through network scanning, ONVIF probing and available presets that can enter partial Monitor information. However, even with these aids, one will still need to review the appropriate Monitor tabs and enter or confirm the required information.

- **Manual Entry**: Use the :guilabel:`Add` button on the Console and enter the Monitor information manually into each tab. The tabs are described in the sections below.
- **Scan Network**: Use the :guilabel:`Scan Network` button on the Console. See :ref:`add_monitors_scan` below.
- **Clone**: Select one monitor on the Console and use the :guilabel:`Clone` button. See :ref:`add_monitors_clone` below.
- **Monitor Probe**: In the Monitor editor, use the :guilabel:`Probe` button at the top of the page. It lists local video devices and network cameras that ZoneMinder can detect. Select one and save, or enter a camera address under :guilabel:`Camera IP / URL` and click :guilabel:`Connect ONVIF`.
- **ONVIF Probe**: In the Monitor editor, use the :guilabel:`ONVIF` button at the top of the page. Pick a detected camera or enter its address, give the username and password, then pick one of the camera's video profiles. The button is disabled if ZoneMinder was built without ONVIF support.
- **Presets**: In the Monitor editor, use the :guilabel:`Presets` button at the top of the page. ZoneMinder has a small list of known cameras and fills in some of the settings for the one you pick. This can overwrite values you have already entered.

Whichever method you use, review all the Monitor tabs before saving. A new *Ffmpeg* monitor filled in by a probe or preset takes its resolution from the camera (see **Capture Resolution** on the :ref:`Source tab <source_tab>`).

ZoneMinder Monitor setup includes not only the basic stream settings such as the source path and resolution but also settings related to analysis, recording, PTZ control, time stamping, RTSP re-streaming, and much more. The Monitor options are divided into a set of tabs for each category. You do not need to save each tab separately: :guilabel:`Save` or :guilabel:`Save and Close` on any tab saves all of them. :guilabel:`Cancel` discards your changes. Start with the General tab, then work through the others. They are explained in the sections below.

For an *Ffmpeg* monitor, the Source Path must be a URL such as ``rtsp://...``, a file path starting with ``/``, or a ``v4l2:`` address. ZoneMinder does not save the monitor otherwise.

.. _add_monitors_scan:

Scan Network
^^^^^^^^^^^^

The :guilabel:`Scan Network` button appears on the Console when you may edit monitors and ZoneMinder has the ``arp`` or ``arp-scan`` program available. It opens the **Add Monitors** page, which lists the devices found on your network. You can filter by manufacturer, enter the camera's IP address, username and password, and then add or edit each device from the list. A device ZoneMinder does not recognise is offered with a bare ``rtsp://`` address, which you will need to complete.

.. figure:: images/define-monitor-add-scan.png

    Add Monitors Page

The same page has an :guilabel:`Import CSV` button. It needs permission to create monitors and to edit System settings. The file has the columns ``Name``, ``URL`` and, optionally, ``Group``, with or without a header line. A group must already exist, or the monitor is added without one. Imported monitors are *Ffmpeg* monitors. A line whose URL already belongs to a monitor offers to edit that monitor.

.. _add_monitors_clone:

Cloning a monitor
^^^^^^^^^^^^^^^^^

:guilabel:`Clone` opens a new monitor with the settings of the selected one. It is named "Clone of" followed by the original name, gets its own web colour and has an empty RTSP Stream Name. **Also clone the zones** is ticked by default. Untick it to start with a single zone covering the whole picture. Nothing is created until you save.
